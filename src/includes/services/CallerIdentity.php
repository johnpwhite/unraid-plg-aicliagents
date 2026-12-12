<?php
/**
 * <module_context>
 *     <name>CallerIdentity</name>
 *     <description>Finds the workspace that a tool call comes from, from facts that the calling agent cannot set
 *     with one environment variable (docs/specs/CALLER_IDENTITY.md, issue #991). The plugin used to trust the
 *     variable AICLI_SESSION_ID of the calling process. The agent controls that variable, so any agent could act as
 *     its parent or as another workspace. This class walks up the parent chain of the calling process in /proc (it
 *     never reads the environment of the caller) to the first tmux server. The process just below that server is the
 *     pane process. The workspace id comes from two kernel facts: the listening socket of that tmux server (it must be
 *     the plugin socket <state>/tmux/s-&lt;id&gt;/tmux-&lt;uid&gt;/default, read from /proc/&lt;pid&gt;/net/unix), and the
 *     pane process, which must be the launcher script aicli-run-&lt;id&gt;.sh of the same id. Only one server can
 *     listen on a socket path, so a tmux server that an agent starts itself cannot take the path of a running
 *     workspace.</description>
 *     <dependencies>SecretPaths (the live state root), SpawnService::findRecord (is a claimed id a real workspace),
 *     LogService and EventLedger (the audit of a refusal).</dependencies>
 *     <constraints>Read only, except the audit line of a refusal. sessionId() throws on a refused identity (fail
 *     closed); attributedId() never throws. A process that escapes the tree of its workspace (setsid, a double fork)
 *     AND clears the variable looks like a person's shell: this class cannot tell them apart (see the spec, "Limits").
 *     A root process that can open the tmux socket of another workspace can already type into it; this class does
 *     not try to defend against that. The /proc and tmux roots are test seams that work only under PHPUnit.</constraints>
 * </module_context>
 */

namespace AICliAgents\Services;

require_once __DIR__ . '/SecretPaths.php';

final class CallerIdentity
{
    /** The most levels of the parent chain that the walk looks at. */
    public const MAX_LEVELS = 24;

    /** The kind of the ledger event that records a refused identity. */
    public const EVENT_KIND = 'identity.refused';

    /** __SO_ACCEPTCON: the flag of a listening socket in /proc/net/unix. */
    private const SO_ACCEPTCON = 0x10000;

    private const ID_RE = '[A-Za-z0-9_-]{1,64}';

    // ---- Test seams (honoured only when AICLI_TEST_TMP is defined, i.e. under PHPUnit) ----

    /**
     * Null: under PHPUnit the variable is trusted (the old behaviour, which the rest of the suite relies on).
     * false: a test asks for the real check against the fake /proc tree below.
     */
    public static ?bool $trustEnvironment = null;
    /** Root of the fake proc tree. */
    public static ?string $procRoot = null;
    /** The tmux root that the plugin sockets live under (production: <live state root>/tmux). */
    public static ?string $tmuxRoot = null;
    /** The pid where the walk starts (production: this process). */
    public static ?int $startPid = null;
    /** @var callable|null fn(string $id): bool — true when the id names a saved workspace. */
    public static $knownWorkspace = null;
    /** @var callable|null fn(string $kind, array $subject, string $summary, array $data): void — the audit writer. */
    public static $auditWriter = null;

    /** @var array<string,array<string,mixed>> resolve() result, keyed by the claimed id. */
    private static array $cache = [];
    private static ?string $derivedCache = null;
    /** @var array<string,bool> claimed ids whose refusal was already written to the audit in this process. */
    private static array $audited = [];

    public static function reset(): void
    {
        self::$trustEnvironment = null;
        self::$procRoot = null;
        self::$tmuxRoot = null;
        self::$startPid = null;
        self::$knownWorkspace = null;
        self::$auditWriter = null;
        self::$cache = [];
        self::$derivedCache = null;
        self::$audited = [];
    }

    private static function testing(): bool
    {
        return defined('AICLI_TEST_TMP');
    }

    private static function proc(): string
    {
        return (self::testing() && self::$procRoot !== null) ? rtrim(self::$procRoot, '/') : '/proc';
    }

    private static function tmuxRoot(): string
    {
        if (self::testing() && self::$tmuxRoot !== null) return rtrim(self::$tmuxRoot, '/');
        // Never SecretPaths::stateRoot(): that reads AICLI_STATE_ROOT, which the caller can set.
        return SecretPaths::LIVE_STATE_ROOT . '/tmux';
    }

    /**
     * True when the variable is trusted as it is. Under PHPUnit unless a test asks for the real check. Outside PHPUnit
     * only for a process of the test harness that works wholly in a sandbox: test mode (AICLI_TEST_MODE=1) AND a state
     * folder that is not the live one AND a flash folder that is not the live one. Before #1284 a redirected state folder
     * alone was enough, but the caller sets that variable itself: an agent could redirect the state root, keep the live
     * flash folder (the secrets), and claim the id of another workspace. A process with a live flash folder is never
     * trusted: the process tree decides (resolve()).
     */
    private static function trusted(): bool
    {
        if (self::testing()) return self::$trustEnvironment ?? true;
        return self::sandboxTrust();
    }

    /**
     * #1295: the trust of a process outside PHPUnit. Only inside the CI test container (no live plugin folder on the machine,
     * which an environment variable cannot create), in test mode, with BOTH the state and the flash folder really somewhere else
     * (compared by real path: a dot path, a double slash or a link to the live folder is the live folder), and with no workspace
     * above the process in the process tree. Everything else is decided by the process tree (resolve()).
     */
    public static function sandboxTrust(): bool
    {
        if (SecretPaths::liveHost()) return false;
        if (!SecretPaths::testMode()) return false;
        if (!SecretPaths::stateRedirected() || !SecretPaths::flashRedirected()) return false;
        return self::derivedId() === '';
    }

    /** The id that the process says it has: the variable AICLI_SESSION_ID, trimmed. '' when it is not set. */
    public static function claimedId(): string
    {
        return trim((string)(getenv('AICLI_SESSION_ID') ?: ''));
    }

    /**
     * The workspace that the process tree says the caller runs in. '' when no plugin workspace is above it.
     * Cached for the process (the parent chain of a process does not change while it runs), except in tests.
     */
    public static function derivedId(): string
    {
        if (self::$derivedCache !== null && !(self::testing() && self::$procRoot !== null)) return self::$derivedCache;
        $start = (self::testing() && self::$startPid !== null) ? self::$startPid : (int)getmypid();
        $id = '';
        try {
            $id = self::deriveFrom($start);
        } catch (\Throwable $e) {
            $id = '';
        }
        self::$derivedCache = $id;
        return $id;
    }

    /**
     * Walk up from $pid to the first tmux server. The level just below the server is the pane process.
     * The walk never reads the environment of any process.
     */
    public static function deriveFrom(int $pid): string
    {
        $cur = $pid;
        for ($level = 0; $level < self::MAX_LEVELS && $cur > 0; $level++) {
            $parent = self::parentPid($cur);
            if ($parent <= 0 || $parent === $cur) return '';
            if (self::isTmuxServer($parent)) return self::workspaceOfPane($parent, $cur);
            $codexWorkspace = self::codexWorkspaceOfServer($parent);
            if ($codexWorkspace !== '') return $codexWorkspace;
            $cur = $parent;
        }
        return '';
    }

    /** The plugin's own install folder: the only place where the Codex binary of the shared server may live (#1322). */
    public const PLUGIN_ROOT = '/usr/local/emhttp/plugins/unraid-aicliagents';
    /** @var string|null test seam: another plugin folder (honoured under PHPUnit only) */
    public static ?string $codexPluginRootForTests = null;

    /**
     * #1322: the control folder of the shared Codex server, built from the LIVE state root and never from AICLI_STATE_ROOT,
     * which the caller sets. (Under PHPUnit the test seam of CodexRemoteProcess names it.)
     */
    public static function codexControlDir(): string
    {
        if (self::testing() && CodexRemoteProcess::$controlDirForTests !== null) return rtrim(CodexRemoteProcess::$controlDirForTests, '/');
        $user = 'root';
        try {
            $u = (string)(ConfigService::getConfig()['user'] ?? 'root');
            if (preg_match('/^[A-Za-z0-9_][A-Za-z0-9._-]{0,63}$/D', $u) === 1) $user = $u;
        } catch (\Throwable $e) { /* root */ }
        return rtrim(SecretPaths::liveStateRoot(), '/') . '/work/' . $user . '/home/.codex/app-server-control';
    }

    /** @var int|null test seam: the trusted owner (honoured under PHPUnit only; the default there is the uid of the test) */
    public static ?int $trustedUidForTests = null;

    /**
     * #1322: the uid that owns the plugin's own folders: the owner of the LIVE state root (root on a normal install). It is never
     * the uid of the caller: a plugin user that is not root also runs the agents, so the caller could build every folder itself.
     * -1 when the live root cannot be read (nothing is trusted then).
     */
    public static function trustedUid(): int
    {
        if (self::testing()) return self::$trustedUidForTests ?? (function_exists('posix_geteuid') ? (int)posix_geteuid() : 0);
        $st = @lstat(SecretPaths::LIVE_STATE_ROOT);
        return ($st !== false && ($st['mode'] & 0170000) === 0040000) ? (int)$st['uid'] : -1;
    }

    /** The folder where Codex puts the real socket of a workspace server: /tmp/codex-daemon-<trusted uid>. */
    private static function codexDaemonDir(): string
    {
        if (self::testing() && CodexRemoteProcess::$codexDaemonDirForTests !== null) return rtrim(CodexRemoteProcess::$codexDaemonDirForTests, '/');
        return '/tmp/codex-daemon-' . self::trustedUid();
    }

    /** #1322: a real folder (no link), owned by the trusted uid, no access for group or others. */
    public static function daemonDirTrusted(string $dir): bool
    {
        $st = @lstat($dir);
        if ($st === false || ($st['mode'] & 0170000) !== 0040000) return false;
        return (int)$st['uid'] === self::trustedUid() && ($st['mode'] & 0077) === 0;
    }

    /** #1322: a real file (no link), owned by the trusted uid, that group and others cannot write. */
    public static function recordFileTrusted(string $file): bool
    {
        $st = @lstat($file);
        if ($st === false || ($st['mode'] & 0170000) !== 0100000) return false;
        return (int)$st['uid'] === self::trustedUid() && ($st['mode'] & 0022) === 0;
    }

    /** #1322: the program of the process is the plugin's own installed Codex (the real path of its exe), never a copy that an agent made. */
    public static function exeIsPluginCodex(int $pid): bool
    {
        $target = @readlink(self::proc() . "/$pid/exe");
        if (!is_string($target) || $target === '' || str_ends_with($target, ' (deleted)') || preg_match('#(^|/)\.\.(/|$)#', $target) === 1) return false;
        $root = rtrim((self::testing() && self::$codexPluginRootForTests !== null) ? self::$codexPluginRootForTests : self::PLUGIN_ROOT, '/');
        if (basename($target) !== 'codex') return false;
        return str_starts_with($target, $root . '/bin/') || str_starts_with($target, $root . '/agents/.versions/');
    }

    /**
     * The workspace of a shared Codex app-server, or '' (#1103, hardened in #1322). In a workspace that shares the Codex server,
     * the agent's shell commands and MCP servers run under that workspace's own app-server, which the plugin starts outside
     * tmux. The plugin's process records in the LIVE control folder name the candidate workspaces. Kernel facts decide: the
     * process runs the plugin's own installed Codex (real path of its exe), the record names exactly this process id, and the
     * process listens on the fixed socket of that workspace (or on the path in the plugin's own, root-only
     * /tmp/codex-daemon-<uid> folder that the socket links to). Only one process can listen on a path.
     */
    private static function codexWorkspaceOfServer(int $pid): string
    {
        $comm = @file_get_contents(self::proc() . "/$pid/comm");
        if (!is_string($comm) || trim($comm) !== 'codex') return '';
        if (!self::exeIsPluginCodex($pid)) return '';
        $paths = self::listeningPaths($pid);
        if ($paths === []) return '';
        try {
            if (!class_exists(CodexRemoteProcess::class)) return '';
            $dir = self::codexControlDir();
            // The control folder is the plugin's own: a real folder of the trusted owner that group and others cannot enter.
            if (!self::daemonDirTrusted($dir)) return '';
            $files = glob($dir . '/workspace-*.pid') ?: [];
        } catch (\Throwable $e) {
            return '';
        }
        $daemon = self::codexDaemonDir();
        $daemonOk = self::daemonDirTrusted($daemon);
        $found = [];
        foreach ($files as $file) {
            if (!self::recordFileTrusted($file)) continue;
            $raw = @file_get_contents($file);
            $record = is_string($raw) ? json_decode($raw, true) : null;
            $id = is_array($record) ? (string)($record['workspace_id'] ?? '') : '';
            if (!preg_match('/^' . self::ID_RE . '$/D', $id)) continue;
            // The record names exactly this process.
            if ((int)($record['pid'] ?? 0) !== $pid) continue;
            try {
                if ($dir . '/workspace-' . CodexRemoteProcess::workspaceHash($id) . '.pid' !== $file) continue;
                $socket = CodexRemoteProcess::workspaceSocket($id);
            } catch (\Throwable $e) {
                continue;
            }
            // The server listens on the fixed socket itself, or (as Codex does, #1197) on the path that the fixed socket links to
            // in the plugin's own socket folder. A link target is not trusted by itself: only the exact path in a trusted folder.
            $aliases = [$socket];
            $expected = $daemon . '/' . hash('sha256', $socket);
            $target = @readlink($socket);
            if ($daemonOk && (!is_string($target) || $target === '' || $target === $expected)) $aliases[] = $expected;
            foreach ($paths as $path) {
                if (in_array($path, $aliases, true)) { $found[$id] = true; break; }
            }
        }
        return count($found) === 1 ? (string)array_key_first($found) : '';
    }

    /** @return list<string> The paths of the Unix sockets that $pid listens on (its own fds, read from /proc/<pid>/net/unix). */
    private static function listeningPaths(int $pid): array
    {
        $proc = self::proc();
        $inodes = [];
        foreach (@scandir("$proc/$pid/fd") ?: [] as $fd) {
            if (!ctype_digit((string)$fd)) continue;
            $link = @readlink("$proc/$pid/fd/$fd");
            if (is_string($link) && preg_match('/^socket:\[(\d+)\]$/D', $link, $m)) $inodes[$m[1]] = true;
        }
        if ($inodes === []) return [];
        $table = @file_get_contents("$proc/$pid/net/unix");
        if (!is_string($table)) return [];
        $paths = [];
        foreach (explode("\n", $table) as $line) {
            $f = preg_split('/\s+/', trim($line));
            if (!is_array($f) || count($f) < 8 || !ctype_digit($f[6])) continue;
            if (!isset($inodes[$f[6]])) continue;
            if ((hexdec($f[3]) & self::SO_ACCEPTCON) === 0) continue;
            $paths[$f[7]] = true;
        }
        return array_keys($paths);
    }

    /** PPid from /proc/<pid>/stat. The name field is in brackets and may hold spaces, so the fields after the LAST ')' count. */
    private static function parentPid(int $pid): int
    {
        $stat = @file_get_contents(self::proc() . "/$pid/stat");
        if (!is_string($stat)) return 0;
        $close = strrpos($stat, ')');
        if ($close === false) return 0;
        $fields = preg_split('/\s+/', trim(substr($stat, $close + 1)));
        return is_array($fields) && isset($fields[1]) ? (int)$fields[1] : 0;
    }

    private static function isTmuxServer(int $pid): bool
    {
        $comm = @file_get_contents(self::proc() . "/$pid/comm");
        return is_string($comm) && trim($comm) === 'tmux: server';
    }

    /**
     * The workspace id of a pane, or ''. Both facts must name the same id: the pane process is the launcher script
     * aicli-run-<id>.sh, and the tmux server listens on the plugin socket of <id>.
     */
    private static function workspaceOfPane(int $server, int $pane): string
    {
        $cmdline = @file_get_contents(self::proc() . "/$pane/cmdline");
        if (!is_string($cmdline) || !preg_match('#(?:^|/)aicli-run-(' . self::ID_RE . ')\.sh(?:\x00|$)#', $cmdline, $m)) return '';
        $paneId = $m[1];
        $ids = self::listeningWorkspaceIds($server);
        return (count($ids) === 1 && $ids[0] === $paneId) ? $paneId : '';
    }

    /** @return list<string> The workspace ids of the plugin sockets that this tmux server listens on. */
    private static function listeningWorkspaceIds(int $server): array
    {
        $proc = self::proc();
        $inodes = [];
        foreach (@scandir("$proc/$server/fd") ?: [] as $fd) {
            if (!ctype_digit((string)$fd)) continue;
            $link = @readlink("$proc/$server/fd/$fd");
            if (is_string($link) && preg_match('/^socket:\[(\d+)\]$/D', $link, $m)) $inodes[$m[1]] = true;
        }
        if ($inodes === []) return [];
        $table = @file_get_contents("$proc/$server/net/unix");
        if (!is_string($table)) return [];
        $re = '#^' . preg_quote(self::tmuxRoot(), '#') . '/s-(' . self::ID_RE . ')/tmux-\d+/default$#D';
        $ids = [];
        foreach (explode("\n", $table) as $line) {
            $f = preg_split('/\s+/', trim($line));
            if (!is_array($f) || count($f) < 8 || !ctype_digit($f[6])) continue;
            if (!isset($inodes[$f[6]])) continue;
            if ((hexdec($f[3]) & self::SO_ACCEPTCON) === 0) continue;
            if (preg_match($re, $f[7], $m)) $ids[$m[1]] = true;
        }
        return array_keys($ids);
    }

    private static function isKnownWorkspace(string $id): bool
    {
        if (self::testing() && is_callable(self::$knownWorkspace)) return (bool)(self::$knownWorkspace)($id);
        try {
            return SpawnService::findRecord($id) !== null;
        } catch (\Throwable $e) {
            return true; // fail closed: an unreadable store never lets a claimed id pass unchecked
        }
    }

    /**
     * The verdict for this process.
     *
     * - No claimed id: the derived id (a workspace, or '' for a person's shell or a script).
     * - The claimed id equals the derived id: that id.
     * - The process runs in workspace B and claims A: refused.
     * - The process runs in no workspace and claims the id of a saved workspace: refused.
     * - The process runs in no workspace and claims an id that is no saved workspace (a test fixture): that id. It
     *   owns no workspace, so it cannot act on one; the spawn tool also refuses it.
     *
     * @return array{ok:bool,id:string,claimed:string,derived:string,reason:string}
     */
    public static function resolve(): array
    {
        $claimed = self::claimedId();
        if (self::trusted()) {
            return ['ok' => true, 'id' => $claimed, 'claimed' => $claimed, 'derived' => $claimed, 'reason' => 'trusted'];
        }
        if (isset(self::$cache[$claimed]) && !(self::testing() && self::$procRoot !== null)) return self::$cache[$claimed];
        // A web request never runs in a tmux pane: no walk is needed when it claims nothing.
        if ($claimed === '' && PHP_SAPI !== 'cli') {
            return self::$cache[$claimed] = ['ok' => true, 'id' => '', 'claimed' => '', 'derived' => '', 'reason' => 'web'];
        }
        $derived = self::derivedId();
        if ($claimed === '') {
            $r = ['ok' => true, 'id' => $derived, 'claimed' => '', 'derived' => $derived, 'reason' => $derived === '' ? 'no_workspace' : 'derived'];
        } elseif ($claimed === $derived) {
            $r = ['ok' => true, 'id' => $derived, 'claimed' => $claimed, 'derived' => $derived, 'reason' => 'verified'];
        } elseif ($derived !== '') {
            $r = ['ok' => false, 'id' => '', 'claimed' => $claimed, 'derived' => $derived, 'reason' => 'mismatch'];
        } elseif (self::isKnownWorkspace($claimed)) {
            $r = ['ok' => false, 'id' => '', 'claimed' => $claimed, 'derived' => '', 'reason' => 'outside_workspace'];
        } else {
            $r = ['ok' => true, 'id' => $claimed, 'claimed' => $claimed, 'derived' => '', 'reason' => 'not_a_workspace'];
        }
        if (!$r['ok']) self::audit($r);
        self::$cache[$claimed] = $r;
        return $r;
    }

    /**
     * The caller's workspace id for an authorisation decision. '' = a person's shell, a script, or the browser.
     *
     * @throws \RuntimeException when the claimed id is refused (fail closed).
     */
    public static function sessionId(): string
    {
        $r = self::resolve();
        if (!$r['ok']) throw new \RuntimeException(self::refusalMessage($r), 991);
        return $r['id'];
    }

    /** The caller's workspace id for a record of who did something. Never throws; a refused claim gives the derived id. */
    public static function attributedId(): string
    {
        try {
            $r = self::resolve();
            return $r['ok'] ? $r['id'] : $r['derived'];
        } catch (\Throwable $e) {
            return '';
        }
    }

    /**
     * For an entry point (the admin CLI, the admin and Relay MCP servers, the Relay CLI). Resolves once and, when the
     * identity is accepted, sets AICLI_SESSION_ID to the accepted id, so this process and every child it starts carry
     * the checked id (an MCP host that forwards no environment gets it too). A refused identity is written to the
     * audit by resolve(); the caller prints the message and stops.
     *
     * @return array{ok:bool,id:string,claimed:string,derived:string,reason:string}
     */
    public static function enforce(): array
    {
        $r = self::resolve();
        if ($r['ok']) {
            if ($r['id'] !== '') putenv('AICLI_SESSION_ID=' . $r['id']);
            else putenv('AICLI_SESSION_ID');
        }
        return $r;
    }

    /** @param array{claimed:string,derived:string} $r */
    public static function refusalMessage(array $r): string
    {
        $claimed = self::safe($r['claimed']);
        $where = $r['derived'] !== ''
            ? "it runs in workspace '" . self::safe($r['derived']) . "'"
            : 'it does not run in any workspace';
        return "Refused: this process says that it is workspace '$claimed', but $where. "
            . 'An agent cannot act as another workspace. Call the tool from your own workspace without changing AICLI_SESSION_ID. '
            . 'The refusal is recorded in the plugin log.';
    }

    private static function safe(string $s): string
    {
        $s = (string)preg_replace('/[^A-Za-z0-9_.-]/', '', $s);
        return substr($s, 0, 64);
    }

    /** @param array{claimed:string,derived:string,reason:string} $r */
    private static function audit(array $r): void
    {
        $key = $r['claimed'] . '|' . $r['derived'];
        if (isset(self::$audited[$key])) return;
        self::$audited[$key] = true;
        $claimed = self::safe($r['claimed']);
        $derived = self::safe($r['derived']);
        $summary = $derived !== ''
            ? "A process in workspace '$derived' tried to act as workspace '$claimed'. The call was refused."
            : "A process outside every workspace tried to act as workspace '$claimed'. The call was refused.";
        $data = ['claimed' => $claimed, 'derived' => $derived, 'reason' => $r['reason'], 'pid' => (int)getmypid()];
        $subject = ['workspaceId' => $derived !== '' ? $derived : $claimed];
        try {
            if (self::testing() && is_callable(self::$auditWriter)) {
                (self::$auditWriter)(self::EVENT_KIND, $subject, $summary, $data);
                return;
            }
            LogService::log('Caller identity refused (' . $r['reason'] . "): claimed '$claimed', derived '" . ($derived !== '' ? $derived : '-') . "', pid " . getmypid(), LogService::LOG_WARN, 'CallerIdentity');
            EventLedger::append(self::EVENT_KIND, $subject, $summary, $data, ['type' => 'system', 'user' => 'caller-identity']);
        } catch (\Throwable $e) {
            // The refusal stands even when the audit cannot be written.
        }
    }
}
