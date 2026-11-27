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
     * True when the variable is trusted as it is. Under PHPUnit unless a test asks for the real check. Outside
     * PHPUnit only when the process does not use the live state store (AICLI_STATE_ROOT points somewhere else, as
     * in a CI sandbox): such a process reads and writes a different store, so the identity of a live workspace means
     * nothing to it.
     */
    private static function trusted(): bool
    {
        if (self::testing()) return self::$trustEnvironment ?? true;
        return SecretPaths::stateRoot() !== SecretPaths::LIVE_STATE_ROOT;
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

    /**
     * The workspace of a shared Codex app-server, or '' (#1103). In a workspace that shares the Codex server, the
     * agent's shell commands and MCP servers run under that workspace's own app-server, which the plugin starts
     * outside tmux. The plugin's process records in the control folder name the candidate workspaces; the kernel
     * fact is the listening socket: the process must listen on the fixed socket of that workspace (or the
     * /tmp/codex-daemon-<uid>/<sha256> path that the socket links to). Only one process can listen on a path.
     */
    private static function codexWorkspaceOfServer(int $pid): string
    {
        $comm = @file_get_contents(self::proc() . "/$pid/comm");
        if (!is_string($comm) || trim($comm) !== 'codex') return '';
        $paths = self::listeningPaths($pid);
        if ($paths === []) return '';
        try {
            if (!class_exists(CodexRemoteProcess::class)) return '';
            $files = glob(CodexRemoteProcess::controlDir() . '/workspace-*.pid') ?: [];
        } catch (\Throwable $e) {
            return '';
        }
        $found = [];
        foreach ($files as $file) {
            if (is_link($file)) continue;
            $raw = @file_get_contents($file);
            $record = is_string($raw) ? json_decode($raw, true) : null;
            $id = is_array($record) ? (string)($record['workspace_id'] ?? '') : '';
            if (!preg_match('/^' . self::ID_RE . '$/D', $id)) continue;
            try {
                if (CodexRemoteProcess::workspacePidfile($id) !== $file) continue;
                $socket = CodexRemoteProcess::workspaceSocket($id);
            } catch (\Throwable $e) {
                continue;
            }
            $aliases = [$socket];
            $target = @readlink($socket);
            if (is_string($target) && $target !== '') $aliases[] = str_starts_with($target, '/') ? $target : dirname($socket) . '/' . $target;
            $daemon = '#^/tmp/codex-daemon-\d+/' . hash('sha256', $socket) . '$#D';
            foreach ($paths as $path) {
                if (in_array($path, $aliases, true) || preg_match($daemon, $path)) { $found[$id] = true; break; }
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
