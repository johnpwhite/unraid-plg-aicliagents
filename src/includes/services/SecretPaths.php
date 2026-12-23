<?php
/**
 * <module_context>
 *     <name>SecretPaths</name>
 *     <description>docs/specs/FILE_VIEWER_SECRET_DROP.md — the rules for a
 *     workspace user's `.claude/secrets/` directory: where it lives, how to
 *     detect a path inside it, and how to keep its modes tight (0700 dir,
 *     0600 files). Used by UtilityHandler so the generic file-viewer save/list
 *     actions never loosen a secret path to 0777 and never leave a stale 0775
 *     token file lying around.</description>
 *     <dependencies>StoragePathResolver</dependencies>
 *     <constraints>No secret VALUE ever passes through this class — paths and
 *     byte/file counts only.</constraints>
 * </module_context>
 */

namespace AICliAgents\Services;

class SecretPaths {

    /** The directory name segment, relative to a user's home. */
    private const REL_DIR = '.claude/secrets';

    /** The production roots of the plugin state (#646). A test must never resolve to a path under one of these. */
    public const LIVE_FLASH_ROOT = '/boot/config/plugins/unraid-aicliagents';
    public const LIVE_STATE_ROOT = '/tmp/unraid-aicliagents';

    /**
     * The flash root of the plugin (vault, workspace secrets, SSH sidecar). Production:
     * LIVE_FLASH_ROOT. The env AICLI_FLASH_ROOT redirects it; tests/bootstrap.php sets it
     * to a temp folder so a test never reads or writes the real flash files (#646).
     */
    public static function flashRoot(): string {
        // #1009: the env redirect is honoured in test mode only. A process of a helper must never move the flash root.
        // #1295: the folder is compared by its REAL path: a dot path, a double slash or a link to the live folder is the live folder.
        if (self::testMode()) {
            $e = getenv('AICLI_FLASH_ROOT');
            if ($e !== false && self::redirectUsable($e, self::liveFlashRoot())) return rtrim($e, '/');
        }
        return self::liveFlashRoot();
    }

    /** @var array{flash?:string,state?:string}|null test seam: other live roots (honoured under PHPUnit only) */
    public static ?array $liveRootsForTests = null;
    /** @var bool|null test seam for liveHost() (honoured under PHPUnit only) */
    public static ?bool $liveHostForTests = null;
    /** @var bool|null the verdict of the environment test mode for this process */
    private static ?bool $envModeVerdict = null;

    public static function liveFlashRoot(): string {
        return (defined('AICLI_TEST_TMP') && isset(self::$liveRootsForTests['flash'])) ? self::$liveRootsForTests['flash'] : self::LIVE_FLASH_ROOT;
    }

    public static function liveStateRoot(): string {
        return (defined('AICLI_TEST_TMP') && isset(self::$liveRootsForTests['state'])) ? self::$liveRootsForTests['state'] : self::LIVE_STATE_ROOT;
    }

    /**
     * #1295: is this a real Unraid host with the plugin installed? The live plugin folders exist there and are not made by an
     * agent's environment variables. The CI test container has neither.
     */
    public static function liveHost(): bool {
        if (defined('AICLI_TEST_TMP') && self::$liveHostForTests !== null) return self::$liveHostForTests;
        return is_dir(self::liveFlashRoot()) || is_dir('/usr/local/emhttp/plugins/unraid-aicliagents');
    }

    /** True when $path, really resolved (dot path, double slash, link), is the live root or inside it. */
    public static function pathIsLive(string $path, string $live): bool {
        $real = self::resolveReal($path);
        $liveReal = self::resolveReal($live);
        foreach ([$live, $liveReal] as $root) {
            $root = rtrim($root, '/');
            if ($root !== '' && ($real === $root || strpos($real, $root . '/') === 0)) return true;
        }
        return false;
    }

    /** The environment names a folder that is NOT the live one (compared by real path). */
    public static function stateRedirected(): bool {
        $e = getenv('AICLI_STATE_ROOT');
        return $e !== false && self::redirectUsable($e, self::liveStateRoot());
    }

    public static function flashRedirected(): bool {
        $e = getenv('AICLI_FLASH_ROOT');
        return $e !== false && self::redirectUsable($e, self::liveFlashRoot());
    }

    /**
     * #1295: may an environment variable move a root to $path? It must be set, hold no `..` step, and not be the live folder (by real
     * path). A `..` step is refused outright: folding it as text before the links are followed would hide a live folder
     * (`/x/link/..` with link pointing into the live folder looks like `/x`).
     */
    public static function redirectUsable(string $path, string $live): bool {
        if ($path === '' || preg_match('#(^|/)\.\.(/|$)#', $path) === 1) return false;
        return !self::pathIsLive($path, $live);
    }

    /**
     * Pure. May the environment variable AICLI_TEST_MODE turn on test mode in this process? Never on a real host, unless the
     * process tree finds no workspace above the process (the smoke tests of the gate run on the host from a shell). An agent
     * that sets the variable inside its own workspace is refused.
     */
    public static function envTestModeAllowed(bool $liveHost, string $derivedWorkspace): bool {
        return !$liveHost || $derivedWorkspace === '';
    }

    /** @var bool|null test seam for testMode() */
    public static ?bool $testModeForTests = null;

    /**
     * #1009: test mode. True inside PHPUnit (the constant AICLI_TEST_TMP of tests/bootstrap.php) and for a script that the
     * test harness starts with AICLI_TEST_MODE=1 (smoke and integration tests that point the flash root at a temp folder).
     * Production sets neither.
     */
    public static function testMode(): bool {
        if (self::$testModeForTests !== null) return self::$testModeForTests;
        if (defined('AICLI_TEST_TMP')) return true;
        if (getenv('AICLI_TEST_MODE') !== '1') return false;
        // #1295: the variable is the agent's to set. On a real host it counts only for a process with no workspace above it.
        if (self::$envModeVerdict === null) {
            $derived = '';
            self::$envModeVerdict = false;   // while the walk runs, a nested question gets the strict answer
            try { $derived = CallerIdentity::derivedId(); } catch (\Throwable $e) { $derived = 'unknown'; }
            self::$envModeVerdict = self::envTestModeAllowed(self::liveHost(), $derived);
        }
        return self::$envModeVerdict;
    }

    /** @var bool|null test seam for flashTopWritable() */
    public static ?bool $topWritableForTests = null;

    /**
     * #1009: can this process write at the top of the flash folder? False inside a hidden view (the top is a read-only
     * bind mount; access() reports it even for root). The host-only steps (the move, the protection records) check it.
     */
    public static function flashTopWritable(): bool {
        if (self::$topWritableForTests !== null) return self::$topWritableForTests;
        return is_writable(self::flashRoot());
    }

    /**
     * #1009 (docs/specs/SHFS_RECURSIVE_READ_GUARD.md, "Flash data folder"): the sub-folder of the flash folder that holds
     * the state which the plugin tools write INSIDE a helper's hidden view. The view binds the top flash folder read-only
     * and binds only this folder (DATA_DIR) back read-write, so a helper cannot create a new `*.cron`, `*.sh` or `*.page`
     * file at the top of the flash folder.
     */
    public const DATA_DIR = 'data';

    /**
     * #1009: the folder of the protection records (GuardRecordStore). The view keeps it read-only. Only the host side
     * (the Manager save and the spawn by a parent outside a view) writes it.
     */
    public const GUARD_DIR = 'guard';

    /**
     * #1009: the names that moved from the top of the flash folder to DATA_DIR. Each is written by a tool that runs inside
     * a helper's view (voice mail, favourites, Relay peers, the Notebook, background jobs, auto-continue rules, the agent
     * channel in versions.json, the lifecycle log). A name that is not here stays at the top and is read-only in the view.
     * The secrets (`secrets.cfg`, `secrets/`, `secrets_freeform_keys.json`) stay at the top on purpose: data/ is writable by
     * a helper, and a secret is injected into every launch on the host. A sibling such as `<name>.bak`, `<name>.lock` or
     * `lifecycle.log.1` moves with its name; a writer's temporary file does not.
     */
    public const DATA_NAMES = ['voicemail.json', 'favourites.json', 'relay-peers.json', 'notebook', 'notebook-state',
        'background-jobs', 'auto-continue-rules.json', 'versions.json', 'lifecycle.log', 'secret-requests'];

    /**
     * #1454: host-only files at the top whose name looks like a sibling of a moved name. `secret-requests` is the folder of the
     * signed submissions and moves; `secret-requests.json` is the request store of the host (#1323) and must stay at the top.
     */
    public const TOP_ONLY_NAMES = ['secret-requests.json'];

    /**
     * #1009: folders at the top of the flash folder that the tools in a view write at their old paths: the captive agent
     * state (an absolute link of a generation layer points to it) and the agent temporary folder (TMPDIR on the boot disk).
     * The view binds each one read-write on itself; the host creates them, because a view cannot create them.
     */
    public const RW_DIRS = ['agent-state', 'agent-tmp'];

    /** The writable data folder of the flash folder (`<flash>/data`). */
    public static function flashDataRoot(): string {
        return self::flashRoot() . '/' . self::DATA_DIR;
    }

    /**
     * #1009: is this path inside the flash data folder (a folder a helper can write)? Plain prefix test on the normalised path.
     */
    public static function isUnderFlashData(string $path): bool {
        $root = rtrim(self::flashDataRoot(), '/');
        $p = preg_replace('#/+#', '/', $path) ?? $path;
        return $p === $root || strncmp($p, $root . '/', strlen($root) + 1) === 0;
    }

    /**
     * #1009: a host-side write into the flash data folder must not follow a link that a helper planted. True when the data
     * folder itself, a folder between it and the target, or the target is a link. Call it before the write, and again after
     * the temporary file exists. A path outside the data folder gives false.
     */
    public static function linkInFlashDataPath(string $path): bool {
        if (!self::isUnderFlashData($path)) return false;
        $root = rtrim(self::flashDataRoot(), '/');
        $p = preg_replace('#/+#', '/', $path) ?? $path;
        if (is_link($root)) return true;
        $rel = substr($p, strlen($root));
        $cur = $root;
        foreach (explode('/', trim($rel, '/')) as $seg) {
            if ($seg === '' || $seg === '.') continue;
            if ($seg === '..') return true;
            $cur .= '/' . $seg;
            if (is_link($cur)) return true;
        }
        return false;
    }

    /**
     * #1009: where a moved flash name lives. The data folder when the name is there, the old top-level path when only that
     * exists (the install is not migrated yet, so the reader still finds the data), and the data folder for a new name.
     * A name that is not in DATA_NAMES (by its first path segment) keeps its old top-level path. The caller adds any
     * sub-path (`flashData('notebook') . '/global'`).
     */
    public static function flashData(string $name): string {
        $name = ltrim($name, '/');
        $first = explode('/', $name, 2)[0];
        $root = self::flashRoot();
        if (!in_array($first, self::DATA_NAMES, true)) return $root . '/' . $name;
        $new = $root . '/' . self::DATA_DIR . '/' . $name;
        if (file_exists($new) || is_link($new)) return $new;
        $old = $root . '/' . $name;
        if (file_exists($old) || is_link($old)) return $old;
        // A new name: make sure the data folder exists (the host creates it; a view cannot, and does not need to).
        $dir = $root . '/' . self::DATA_DIR;
        if (!is_dir($dir) && !is_link($dir)) @mkdir($dir, 0755, true);
        return $new;
    }

    /**
     * #1009: the host-side move of the DATA_NAMES (and their siblings `<name>.*`, not a writer's temporary file) from the top
     * of the flash folder into DATA_DIR, and the reconcile of a name that an old long-running process writes at the top
     * again. It runs on the host, outside any view: at the plugin init and before each hidden view starts, under a
     * non-blocking lock, and it skips the work when the host-only marker `guard/.migrated` holds this boot id and nothing is
     * left at the top. See FlashDataMigration for the rules (never deletes, never follows a link, sha256 for a copy).
     * Until a name is moved, flashData() gives the old path, so a reader finds it.
     * @param ?callable $log fn(string $message): void
     * @return array{moved:list<string>,kept:list<string>,reconciled:list<string>,failed:list<string>,skipped:string}
     */
    public static function migrateFlashData(?callable $log = null): array {
        return FlashDataMigration::run($log);
    }

    /**
     * docs/specs/STORAGE_OUTSIDE_BOOT_CONFIG.md (#1090): the boot disk's config folder (`/boot/config`). The Unraid API
     * polls every folder under it, so bulk storage must not live there. Derived from flashRoot(), so a test that
     * moves the flash root moves this too.
     */
    public static function bootConfigRoot(): string {
        $e = self::testMode() ? getenv('AICLI_BOOT_CONFIG_ROOT') : false; // #1009: test mode only
        if ($e !== false && $e !== '') return rtrim($e, '/');
        $base = self::bootBase();
        // A test flash root (tests/bootstrap.php: <tmp>/flash) has no /config/plugins shape: use a sandbox
        // folder that matches no real path, so a temp path is never taken for /boot/config.
        return $base !== null ? $base . '/config' : self::flashRoot() . '/.boot-config';
    }

    /**
     * #1090: the default bulk storage folder of a new install: on the boot disk, outside /boot/config
     * (`/boot/aicliagents/persistence`). The env AICLI_BOOT_STORAGE_ROOT redirects it; the bash twin is
     * aicli_boot_storage_root in scripts/installer/storage_location.sh.
     */
    public static function bootStorageRoot(): string {
        $e = self::testMode() ? getenv('AICLI_BOOT_STORAGE_ROOT') : false; // #1009: test mode only
        if ($e !== false && $e !== '') return rtrim($e, '/');
        $base = self::bootBase();
        return ($base !== null ? $base : dirname(self::flashRoot()) . '/boot') . '/aicliagents/persistence';
    }

    /** The boot disk root (`/boot`) when the flash root has the live `<boot>/config/plugins/unraid-aicliagents` shape. */
    private static function bootBase(): ?string {
        $root = self::flashRoot();
        $suffix = '/config/plugins/unraid-aicliagents';
        if (strlen($root) > strlen($suffix) && substr($root, -strlen($suffix)) === $suffix) {
            return substr($root, 0, -strlen($suffix));
        }
        return null;
    }

    /** #1090: is this path /boot/config or a folder below it? A plain prefix test on the normalised path. */
    public static function isUnderBootConfig(string $path): bool {
        $p = rtrim(preg_replace('#/+#', '/', trim($path)) ?? '', '/');
        if ($p === '') return false;
        $root = rtrim(self::bootConfigRoot(), '/');
        return $p === $root || strncmp($p, $root . '/', strlen($root) + 1) === 0;
    }

    /** The RAM state root (the work folders of the session users). The env AICLI_STATE_ROOT redirects it (#646). */
    public static function stateRoot(): string {
        $e = getenv('AICLI_STATE_ROOT');
        // #1295: a dot path, a double slash or a link to the live folder is the live folder.
        return ($e !== false && self::redirectUsable($e, self::liveStateRoot())) ? rtrim($e, '/') : self::liveStateRoot();
    }

    /** The lock shared by home persistence and Config Hub git saves. */
    public static function homePersistLockPath(string $user): string {
        $safeUser = preg_replace('/[^a-zA-Z0-9_-]/', '_', $user);
        return rtrim(self::stateRoot(), '/') . "/init_{$safeUser}.lock";
    }

    /**
     * Resolve $path as far as the file system allows: the deepest existing ancestor goes
     * through realpath (so a symlink or a ".." cannot hide a live path), and the rest is
     * appended as written.
     */
    public static function resolveReal(string $path): string {
        // Collapse "." and ".." first: realpath cannot do it for a part that does not exist yet.
        $parts = [];
        foreach (explode('/', $path) as $seg) {
            if ($seg === '' || $seg === '.') continue;
            if ($seg === '..') { array_pop($parts); continue; }
            $parts[] = $seg;
        }
        $path = ($path !== '' && $path[0] === '/' ? '/' : '') . implode('/', $parts);
        $tail = '';
        $probe = $path;
        while ($probe !== '' && $probe !== '/' && ($real = @realpath($probe)) === false) {
            $tail = '/' . basename($probe) . $tail;
            $probe = dirname($probe);
        }
        $base = ($probe === '' || $probe === '/') ? '' : (string)@realpath($probe);
        return $base . $tail;
    }

    /** True when $path (really resolved) is the live root or inside it. */
    public static function isUnderLiveRoot(string $path): bool {
        $real = self::resolveReal($path);
        foreach ([self::LIVE_FLASH_ROOT, self::LIVE_STATE_ROOT] as $live) {
            $liveReal = self::resolveReal($live);
            foreach ([$live, $liveReal] as $root) {
                if ($root !== '' && ($real === $root || strpos($real, $root . '/') === 0)) return true;
            }
        }
        return false;
    }

    /**
     * Pure decision for the test guard: a test run (a PHPUnit TestCase class is loaded) must
     * not use any of $paths when it is under a live root. Checks the real path, not a
     * constant, so a stand-in runner that only defines AICLI_TEST_TMP is still refused (#646).
     *
     * @param string[] $paths resolved plugin state paths in use
     * @return string|null the first offending path, or null when all are safe
     */
    public static function livePathInTests(bool $phpunitLoaded, array $paths): ?string {
        if (!$phpunitLoaded) return null;
        foreach ($paths as $p) {
            if ($p !== '' && self::isUnderLiveRoot($p)) return $p;
        }
        return null;
    }

    /**
     * True when $canonicalPath IS the secrets directory, or is anything
     * inside it (a file directly in it, or in a nested sub-directory).
     * A sibling that merely starts with the same characters — e.g.
     * `/foo/.claude/secretsX` — is NOT a match: the check anchors on the
     * full `/.claude/secrets` path segment, not a string prefix.
     */
    public static function isSecretDir(string $canonicalPath): bool {
        $p = rtrim($canonicalPath, '/');
        if ($p === '') return false;
        $suffix = '/' . self::REL_DIR; // "/.claude/secrets"
        if (substr($p, -strlen($suffix)) === $suffix) return true;
        return strpos($p, $suffix . '/') !== false;
    }

    /**
     * The secrets directory path for a given workspace user, under the same
     * OverlayFS home mount ConfigService::getUserStatePath() reads/writes.
     */
    public static function secretsDirForUser(string $user): string {
        return rtrim(StoragePathResolver::homeMount($user), '/') . '/' . self::REL_DIR;
    }

    /**
     * Create (if missing) and return the secrets directory for $user, mode
     * 0700, chowned to $user like the rest of the home (ConfigService's
     * .aicli state-dir pattern). Returns '' when the user's home mount isn't
     * present yet (array stopped / emergency session) — callers must treat
     * that as "do nothing", never fabricate a path under a phantom mount.
     */
    public static function ensureSecretsDir(string $user): string {
        $user = $user === '' ? 'root' : $user;
        $home = StoragePathResolver::homeMount($user);
        if (!is_dir($home)) {
            return '';
        }
        $dir = self::secretsDirForUser($user);
        if (!is_dir($dir)) {
            @mkdir($dir, 0700, true);
        }
        @chmod($dir, 0700);
        self::chownLikeHome($dir, $user);
        return is_dir($dir) ? $dir : '';
    }

    /** #764: most file names that one secrets listing returns. */
    public const LIST_FILES_MAX = 200;

    /**
     * #764: the regular files directly inside a secrets folder, so the folder
     * picker can show them and open one. Returns the name and the size of each
     * file, sorted by name. It never reads a file's content. A link, a folder
     * and a special file are left out.
     *
     * @return array<int,array{name:string,size:int}>
     */
    public static function listFiles(string $dir, ?bool &$truncated = null): array {
        $truncated = false;
        if (!is_dir($dir)) return [];
        $entries = @scandir($dir);
        if (!is_array($entries)) return [];
        $files = [];
        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') continue;
            $full = rtrim($dir, '/') . '/' . $entry;
            if (is_link($full) || !is_file($full)) continue;
            if (count($files) >= self::LIST_FILES_MAX) {
                // A file beyond the limit exists: say so, so the picker can tell the person.
                $truncated = true;
                break;
            }
            $size = @filesize($full);
            $files[] = ['name' => (string)$entry, 'size' => $size === false ? 0 : (int)$size];
        }
        return $files;
    }

    /**
     * Sets 0600 on every regular file directly inside $dir (loose modes —
     * e.g. the 0775 token files found on the test server predate this
     * feature). Also re-tightens the directory itself to 0700. Returns the
     * number of FILES it changed (the directory mode fix is not counted) so
     * callers can report "normalised: N" without ever touching a value.
     */
    public static function normaliseModes(string $dir): int {
        if (!is_dir($dir)) return 0;
        $fixed = 0;
        $entries = @scandir($dir);
        if (is_array($entries)) {
            foreach ($entries as $entry) {
                if ($entry === '.' || $entry === '..') continue;
                $full = rtrim($dir, '/') . '/' . $entry;
                if (is_link($full) || !is_file($full)) continue;
                $mode = @fileperms($full);
                if ($mode === false) continue;
                if (($mode & 0777) !== 0600) {
                    if (@chmod($full, 0600)) $fixed++;
                }
            }
        }
        $dmode = @fileperms($dir);
        if ($dmode !== false && ($dmode & 0777) !== 0700) {
            @chmod($dir, 0700);
        }
        return $fixed;
    }

    /**
     * Same ownership rule as ConfigService::ensureStateDirOwnedBy: root owns
     * everything already (no-op); a non-root session user gets the dir
     * chowned to them so both the web process and the agent's own writes can
     * use it.
     */
    private static function chownLikeHome(string $dir, string $user): void {
        if ($user === '' || $user === 'root') return;
        if (!function_exists('posix_getpwnam')) return;
        $pw = @posix_getpwnam($user);
        $targetUid = is_array($pw) ? (int)$pw['uid'] : null;
        if ($targetUid === null) return;
        $stat = @stat($dir);
        $currentUid = is_array($stat) ? (int)$stat['uid'] : null;
        if ($currentUid === $targetUid) return;
        // nosemgrep: php.lang.security.exec-use.exec-use
        @shell_exec('chown ' . escapeshellarg($user) . ' ' . escapeshellarg($dir));
    }
}
