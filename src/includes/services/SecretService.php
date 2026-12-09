<?php
/**
 * <module_context>
 *     <name>SecretService</name>
 *     <description>Two-tier secrets store: agent-wide (legacy flat secrets.cfg) and per-(workspace,agent). 600-perms files on Flash. Reads come in two flavours: raw (server-side only, for env injection) and UI (returns has_value bool, never the value). Placeholder resolution like {GOOSE_PROVIDER}_API_KEY stays in the handler/UI layer — this service handles literal KEY=value maps only.</description>
 *     <dependencies>AtomicWriteService</dependencies>
 *     <constraints>Static methods only. File perms enforced 600, directory 700. Never logs values.</constraints>
 * </module_context>
 */

namespace AICliAgents\Services;

require_once __DIR__ . '/FileLock.php';

class SecretService {

    /**
     * #993: vault keys that the plugin itself owns. They live in the same flat file as the agent keys, but no
     * agent process may read them: they never enter a launch environment, a restricted run's env.sh or a
     * placeholder in a projected agent file. A person still sees and edits them in the UI.
     * Every vault key that the code names with a literal must be listed here or in AGENT_FACING_KEYS
     * (a guard test enforces it). The names are fixed: a rename would break installs that hold a stored value.
     */
    public const INTERNAL_KEYS = [
        'HUB_GIT_TOKEN', // git token of the agent-home repository (GitHomeService::TOKEN_KEY)
        'TTS_API_KEY',   // speech output engine key (VoiceService::TOKEN_KEY)
        'STT_API_KEY',   // speech input engine key (VoiceService::STT_TOKEN_KEY)
    ];

    /** Vault keys with one of these prefixes are plugin-internal too (Relay credentials, RELAY_LINKED_BOXES.md §7). */
    public const INTERNAL_PREFIXES = ['AICLI_RELAY_'];

    /** Literal vault keys that the code names and that an agent may receive. Empty today. */
    public const AGENT_FACING_KEYS = [];

    /** True when the vault key belongs to the plugin and must never reach an agent. */
    public static function isInternalKey(string $key): bool {
        if (in_array($key, self::INTERNAL_KEYS, true)) return true;
        foreach (self::INTERNAL_PREFIXES as $p) {
            if (strpos($key, $p) === 0) return true;
        }
        return false;
    }

    /**
     * The vault as an agent may see it: no internal key. $allow = null keeps every other key; an array keeps only
     * the named keys (a restricted run: empty list = no vault key at all).
     *
     * @param list<string>|null $allow
     * @return array<string,string>
     */
    public static function getAgentFacingSecrets(?array $allow = null): array {
        $out = [];
        foreach (self::getAgentSecrets() as $k => $v) {
            $k = (string)$k;
            if (self::isInternalKey($k)) continue;
            if ($allow !== null && !in_array($k, $allow, true)) continue;
            $out[$k] = $v;
        }
        return $out;
    }

    // ---------- Paths ----------
    // All flash locations hang off SecretPaths::flashRoot() (#646): the live
    // /boot/config/plugins/unraid-aicliagents in production, a temp folder in
    // tests (AICLI_FLASH_ROOT, set by tests/bootstrap.php).

    public static function getAgentSecretsPath(): string {
        // Test seam (RELAY_LINKED_BOXES.md, twin harness and unit tests): a
        // second Relay instance needs its own vault. Unset in production.
        $e = getenv('AICLI_SECRET_VAULT_FILE');
        return ($e !== false && $e !== '') ? $e : SecretPaths::flashRoot() . '/secrets.cfg';
    }

    /**
     * #1171: the root-only folder for copies of a damaged vault. A copy holds every value, so it never lies next to
     * the vault in the flash folder: every protected view masks this whole folder (ShfsView::addSecretBinds).
     */
    public static function damagedCopyDir(): string {
        return dirname(self::getAgentSecretsPath()) . '/secrets-damaged';
    }

    /** #1171: where the damaged copy of $file goes: the vault into damagedCopyDir(); a workspace file stays in its own (viewed-as-a-copy) folder. */
    private static function corruptCopyDir(string $file): ?string {
        return $file === self::getAgentSecretsPath() ? self::damagedCopyDir() : null;
    }

    public static function getWorkspaceSecretsDir(): string {
        return SecretPaths::flashRoot() . '/secrets';
    }

    public static function getWorkspaceSecretsPath(string $path, string $agentId): string {
        $hash = md5($path);
        return self::getWorkspaceSecretsDir() . "/ws_{$hash}_{$agentId}.cfg";
    }

    public static function getFreeformKeysPath(): string {
        return SecretPaths::flashRoot() . '/secrets_freeform_keys.json';
    }

    // ---------- Free-form-keys sidecar (tracks which agent-vault keys came from
    //            the new free-form Secrets sub-section vs the legacy schema/vault
    //            save path — lets save_agent_secrets manage only its own keys
    //            without touching schema-managed entries). ----------

    public static function getFreeformKeys(): array {
        $file = self::getFreeformKeysPath();
        if (!file_exists($file)) return [];
        $decoded = json_decode((string)@file_get_contents($file), true);
        return is_array($decoded) ? array_values(array_filter(array_map('strval', $decoded))) : [];
    }

    public static function setFreeformKeys(array $keys): bool {
        $unique = array_values(array_unique(array_map('strval', $keys)));
        $file = self::getFreeformKeysPath();
        ConfigService::refuseLiveStateInTests($file);
        $dir = dirname($file);
        if (!is_dir($dir)) @mkdir($dir, 0755, true);
        $ok = false;
        $busy = false;
        self::withLock(static function () use ($file, $unique, &$ok) {
            $ok = \AICliAgents\Services\AtomicWriteService::writeJson($file, $unique);
            if ($ok) @chmod($file, 0600);
        }, $busy);
        return !$busy && $ok;
    }

    // ---------- Raw reads (server-side only — for launch-time env injection) ----------

    public static function getAgentSecrets(): array {
        return self::readIni(self::getAgentSecretsPath());
    }

    public static function getWorkspaceSecrets(string $path, string $agentId): array {
        return self::readIni(self::getWorkspaceSecretsPath($path, $agentId));
    }

    // ---------- UI reads (mask values — only return has_value flag) ----------

    public static function getAgentSecretsForUI(): array {
        return self::maskMap(self::getAgentSecrets());
    }

    public static function getWorkspaceSecretsForUI(string $path, string $agentId): array {
        return self::maskMap(self::getWorkspaceSecrets($path, $agentId));
    }

    // ---------- Writes ----------

    /**
     * Replace the agent-level secrets vault wholesale with $map. Caller is
     * responsible for any merge-with-existing semantics (the legacy
     * UtilityHandler::saveVault path merges via placeholder resolution before
     * calling here).
     *
     * #890: this REPLACES the vault with no read. A caller that starts from the
     * stored map (read, change, write back) must use updateAgentSecrets() instead,
     * or two saves at once can lose a key. A guard test pins that.
     *
     * Map shape: ['UPPER_SNAKE_KEY' => 'value', ...]. Keys not matching the
     * shape are silently dropped — defence in depth against a corrupt POST.
     */
    public static function saveAgentSecrets(array $map): bool {
        $ok = false;
        $busy = false;
        self::withLock(static function () use ($map, &$ok) { $ok = self::writeVault(self::getAgentSecretsPath(), $map); }, $busy);
        return !$busy && $ok;
    }

    /**
     * Workspace secrets: empty $map unlinks the file (no zero-key artefacts).
     * Otherwise writes 600 in the secrets/ subdir (created 700 if missing).
     */
    public static function saveWorkspaceSecrets(string $path, string $agentId, array $map): bool {
        $file = self::getWorkspaceSecretsPath($path, $agentId);
        $ok = false;
        $busy = false;
        self::withLock(static function () use ($file, $map, &$ok) {
            if (empty($map)) {
                if (file_exists($file)) @unlink($file);
                $ok = true;
                return;
            }
            $ok = self::writeVault($file, $map);
        }, $busy);
        return !$busy && $ok;
    }

    // ---------- Locked read-modify-write (#890) ----------
    // Every writer that starts from the stored map goes through updateAgentSecrets(),
    // updateWorkspaceSecrets() or updateFreeformKeys(). One lock covers the vault, the
    // workspace secret files and the free-form key list, so two saves at once cannot lose a key.

    /** Seconds an update waits for the secret lock before it gives up. Tests shorten it. */
    public static float $lockWaitSeconds = 10.0;
    private static ?string $lastUpdateMessage = null;
    private static ?string $lastUpdateNotice = null;

    /** Lock file for the secret store. In the RAM state root, never on flash or /mnt/user. */
    public static function lockPath(): string {
        return rtrim(SecretPaths::stateRoot(), '/') . '/secrets.lock';
    }

    /** Plain-words reason the last update failed in this process, or null. Show it to the person. */
    public static function lastUpdateMessage(): ?string {
        return self::$lastUpdateMessage;
    }

    /**
     * Run $fn while holding the secret lock. LOCK_EX|LOCK_NB in a poll loop with a deadline,
     * never a blocking flock. Re-entrant in one process. At the deadline, or when no lock file
     * can be opened, $fn is NOT run and $busy is true: the caller must report the lost save.
     * (The vault differs from the workspace list here: with no lock we do not write.)
     *
     * @param bool|null $busy set to true when the lock was not taken
     * @return mixed
     */
    public static function withLock(callable $fn, ?bool &$busy = null, string $what = 'secret store') {
        $busy = false;
        $path = self::lockPath();
        if (!FileLock::isHeld($path)) {
            self::$lastUpdateMessage = null;
            self::$lastUpdateNotice = null;
        }
        $result = FileLock::run($path, self::$lockWaitSeconds, $fn, $busy);
        if ($busy) self::busyMessage($what);
        return $result;
    }

    /** A message for the person after a save that WORKED but needs their attention (a damaged file was set aside), or null. */
    public static function lastUpdateNotice(): ?string {
        return self::$lastUpdateNotice;
    }

    /**
     * Change the agent vault under the lock. $fn gets the current map and returns the new
     * map to write, or null for "no change" (nothing is written, the result is true).
     * False means nothing was written: the lock stayed busy, the vault cannot be read, or the
     * write failed. lastUpdateMessage() then says why. A damaged file is copied to <file>.corrupt-* (#636) and the update goes on with an empty map; lastUpdateNotice() then tells the person.
     *
     * @param callable(array):(?array) $fn
     */
    public static function updateAgentSecrets(callable $fn): bool {
        return self::updateFile(self::getAgentSecretsPath(), $fn, 'secret vault');
    }

    /** Same as updateAgentSecrets for the secrets of one workspace and agent. An empty new map removes the file. */
    public static function updateWorkspaceSecrets(string $path, string $agentId, callable $fn): bool {
        return self::updateFile(self::getWorkspaceSecretsPath($path, $agentId), $fn, 'workspace secrets', true);
    }

    /** Change the free-form key list under the lock. $fn gets the list and returns the new list, or null for no change. */
    public static function updateFreeformKeys(callable $fn): bool {
        if (!SecretPaths::flashTopWritable()) { self::$lastUpdateMessage = self::VIEW_REFUSAL; return false; }
        $ok = false;
        $busy = false;
        self::withLock(static function () use ($fn, &$ok) {
            $next = $fn(self::getFreeformKeys());
            $ok = $next === null ? true : self::setFreeformKeys($next);
        }, $busy, 'free-form key list');
        if ($busy) return false;
        if (!$ok) self::$lastUpdateMessage = 'The list of free-form secret names could not be saved.';
        return $ok;
    }

    private static function busyMessage(string $what): void {
        self::$lastUpdateMessage = 'The ' . $what . ' is busy with another save, so this change was not saved. Retry in a moment.';
        LogService::log('Secret store: NOT SAVED: the lock stayed busy for ' . self::$lockWaitSeconds . 's (' . $what . ')', LogService::LOG_ERROR, 'SecretService');
    }

    /** #1009: the message when a secret is saved from inside a hidden view (the flash folder is read-only there). */
    public const VIEW_REFUSAL = 'A secret cannot be saved from inside a hidden view. A person (in the Manager) or a parent without a view must set secrets.';

    private static function updateFile(string $file, callable $fn, string $what, bool $emptyRemoves = false): bool {
        if (!SecretPaths::flashTopWritable()) { self::$lastUpdateMessage = self::VIEW_REFUSAL; return false; }
        ConfigService::refuseLiveStateInTests($file);
        $ok = false;
        $busy = false;
        self::withLock(static function () use ($file, $fn, $what, $emptyRemoves, &$ok) {
            // Read INSIDE the lock, strictly.
            $current = self::readIniStrict($file);
            $damaged = $current === null;
            if ($damaged) $current = [];
            $next = $fn($current);
            if ($next === null) {
                $ok = true;
                if ($damaged) self::$lastUpdateNotice = 'The ' . $what . ' file is damaged and could not be read. Nothing was changed. The next save sets it aside as a copy and starts a new file.';
                return;
            }
            // #636: a file that exists but cannot be parsed is never replaced or removed unseen.
            // Keep a copy first, then go on, so one damaged file never blocks every save.
            if ($damaged) {
                $copy = FileLock::keepCorruptCopy($file, self::corruptCopyDir($file));
                if ($copy === null) {
                    self::$lastUpdateMessage = 'The ' . $what . ' file is damaged and a copy of it could not be made, so nothing was saved. Check the disk, then retry.';
                    LogService::log('Secret store: the damaged file ' . basename($file) . ' could not be copied; nothing was saved.', LogService::LOG_ERROR, 'SecretService');
                    return;
                }
                self::$lastUpdateNotice = 'The ' . $what . ' file was damaged and could not be read. It is kept as ' . $copy . (self::corruptCopyDir($file) !== null ? ' in the folder secrets-damaged next to it (only root can open it).' : ' next to it.') . ' Your change is saved in a new file. To get back an older value, open the copy in an editor and enter the value again.';
                FileLock::notifyDamagedFile(self::$lastUpdateNotice);
                LogService::log('Secret store: the existing file could not be parsed; a copy was kept at ' . $copy, LogService::LOG_WARN, 'SecretService');
            }
            if ($emptyRemoves && empty($next)) {
                if (file_exists($file)) @unlink($file);
                $ok = true;
                return;
            }
            $ok = self::writeVault($file, $next, $damaged);
            if (!$ok) self::$lastUpdateMessage = 'The ' . $what . ' could not be written.';
        }, $busy, $what);
        if ($busy) return false;
        return $ok;
    }

    // ---------- Internal ----------

    private static function readIni(string $file): array {
        return self::readIniStrict($file) ?? [];
    }

    /** @var float seconds a reader waits for the shared lock of the vault before it reads without it (test seam) */
    public static float $readLockWaitSeconds = 2.0;

    /**
     * #1148: read the key map of a secret file with the same key-shape gate as getAgentSecrets(). Every code path that reads
     * the vault (the redaction service, the Agent Store card) goes through here, because the vault is written in place:
     * the reader takes a SHARED lock, so it never reads a file that the writer holds half-way. [] when the file is missing
     * or damaged.
     * @return array<string,string>
     */
    public static function readIniFile(string $file): array {
        return self::readIni($file);
    }

    /**
     * #1126: like readIniFile(), but null when the file exists and cannot be parsed. The launcher uses the difference to say "damaged".
     * @return array<string,string>|null
     */
    public static function readIniFileOrNull(string $file): ?array {
        return self::readIniStrict($file);
    }

    /**
     * parse_ini_file for the vault, under a shared lock (never a blocking one: poll until a deadline, then read anyway).
     * Another file is parsed as before: it is replaced by a rename, so a reader never sees it half-written.
     * @return array<string,mixed>|false
     */
    private static function parseIniShared(string $file) {
        if ($file !== self::getAgentSecretsPath()) return @parse_ini_file($file);
        $fh = @fopen($file, 'rb');
        if ($fh === false) return @parse_ini_file($file);
        $deadline = microtime(true) + self::$readLockWaitSeconds;
        $locked = false;
        while (!($locked = @flock($fh, LOCK_SH | LOCK_NB)) && microtime(true) < $deadline) usleep(10000);
        $text = (string)stream_get_contents($fh);
        if ($locked) @flock($fh, LOCK_UN);
        fclose($fh);
        return @parse_ini_string($text);
    }

    /**
     * Like readIni, but null when the file EXISTS and cannot be parsed (a damaged
     * or hand-edited vault). [] still means "no file" or "no keys". The writer uses
     * the difference to keep a copy of a vault it cannot read (#636).
     */
    private static function readIniStrict(string $file): ?array {
        if (!file_exists($file)) return [];
        $parsed = self::parseIniShared($file);
        // #1148: the vault is written in place, so a reader can still meet a file that is not whole (the writer holds an
        // exclusive lock and pads a shorter text, but a reader that gave up the lock wait reads anyway). Read again a few
        // times before the file counts as damaged (a damaged vault costs about 60 ms more).
        for ($try = 0; !is_array($parsed) && $try < 3 && $file === self::getAgentSecretsPath(); $try++) {
            usleep(20000);
            clearstatcache(true, $file);
            $parsed = self::parseIniShared($file);
        }
        if (!is_array($parsed)) return null;
        $out = [];
        foreach ($parsed as $k => $v) {
            // Defence: strip anything that doesn't look like a legitimate env name.
            // The vault was written with the same shape constraint; this just
            // protects against external edits.
            if (preg_match('/^[A-Z][A-Z0-9_]{1,127}$/D', (string)$k)) {
                $out[$k] = (string)$v;
            }
        }
        return $out;
    }

    private static function maskMap(array $raw): array {
        $out = [];
        foreach ($raw as $k => $v) {
            $out[$k] = ((string)$v !== '');
        }
        return $out;
    }

    /**
     * Write the INI vault. Ensures the parent directory exists with 0700,
     * writes via AtomicWriteService for crash/race safety, then chmods 0600.
     * Format: KEY="value" per line, double-quoted, with the INI escapes
     * (backslash, double quote, dollar) from ValidationService::buildIni, which
     * also proves the text reads back (#636). addslashes is wrong here: the INI
     * reader does not undo it, so an apostrophe was corrupted.
     *
     * Refused (returns false, nothing written): a key that is an INI reserved word
     * (NO, ON, OFF, YES, NONE, NULL, TRUE, FALSE), because one such line makes the
     * whole file unreadable. A vault that exists but cannot be parsed is copied to
     * <file>.corrupt-<time> first, so the replacement never destroys it unseen.
     */
    private static function writeVault(string $file, array $map, bool $copyKept = false): bool {
        // #646: a test never writes a vault under a live root.
        ConfigService::refuseLiveStateInTests($file);
        // Pre-create parent 0700. AtomicWriteService::write would create it 0755
        // which is wrong for the secrets/ subdir.
        $dir = dirname($file);
        if (!is_dir($dir)) {
            @mkdir($dir, 0700, true);
        } else {
            @chmod($dir, 0700);
        }

        $clean = [];
        foreach ($map as $k => $v) {
            // Final shape gate at write time.
            if (!preg_match('/^[A-Z][A-Z0-9_]{1,127}$/D', (string)$k)) continue;
            if (ValidationService::isReservedIniKey($k)) {
                LogService::log("Secret store: refused the key '$k': it is an INI reserved word.", LogService::LOG_WARN, 'SecretService');
                return false;
            }
            $clean[$k] = (string)$v;
        }
        $content = ValidationService::buildIni($clean);
        if ($content === false) {
            LogService::log('Secret store: refused to write: a value does not survive the INI round trip.', LogService::LOG_ERROR, 'SecretService');
            return false;
        }

        if (!$copyKept && file_exists($file) && self::readIniStrict($file) === null) {
            $copy = FileLock::keepCorruptCopy($file, self::corruptCopyDir($file));
            LogService::log('Secret store: the existing file could not be parsed; a copy was kept at ' . ($copy ?? '(no copy could be made)'), LogService::LOG_WARN, 'SecretService');
        }

        // 0600 from the first byte: the temp file is never group- or world-readable.
        // #1148: the vault file is bound as a single file over the view of a protected helper. A rename onto it would remove
        // that bind in the helper's mount space, so the vault is written in place (same inode). The workspace secret files
        // sit in a folder that the view binds as a folder; a rename inside the real folder does not touch that bind.
        $ok = ($file === self::getAgentSecretsPath())
            ? \AICliAgents\Services\AtomicWriteService::writeInPlace($file, $content, 0600)
            : \AICliAgents\Services\AtomicWriteService::write($file, $content, 0600);
        if ($ok) {
            $problem = self::modeProblem($file);
            if ($problem !== null && !self::$modeWarned) {
                self::$modeWarned = true;
                LogService::log('Secret store: ' . $problem, LogService::LOG_WARN, 'SecretService');
            }
        }
        return $ok;
    }

    /** Log the loose-mode warning once per process, not on every save. */
    private static bool $modeWarned = false;

    /**
     * #666 R-167: why the file is not private, or null when it is. On a FAT drive (the Unraid
     * flash at /boot is one) chmod does nothing: the mode that stat shows comes from the mount
     * options, so a vault written there can be readable by other local users whatever this
     * code asks for. See docs/specs/ENV_AND_SECRETS_TIERS.md (Secret file mode on a FAT flash drive).
     */
    public static function modeProblem(string $file): ?string {
        clearstatcache(true, $file);
        $perm = @fileperms($file);
        if ($perm === false) return null;
        $perm &= 0777;
        if (($perm & 0077) === 0) return null;
        return sprintf('%s has mode %04o, not 0600. On a FAT drive such as /boot, chmod has no effect and the mount options decide who can read the file.', basename($file), $perm);
    }
}
