<?php
/**
 * <module_context>
 *     <name>ProcessManager</name>
 *     <description>Session and process management for the AICliAgents plugin.</description>
 *     <dependencies>LogService</dependencies>
 *     <constraints>Under 150 lines. Manages session status and clean termination.</constraints>
 * </module_context>
 */

namespace AICliAgents\Services;

class ProcessManager {
    /**
     * R-B2 (CLAUDE_RELAUNCH_SURVIVAL) test seam. When non-null, this callable is
     * used INSTEAD of the real tmux `has-session` probe to decide whether a
     * detached agent session named aicli-agent-<agent>-<sid> is alive. Lets unit
     * tests assert the liveness/sweep logic without a real tmux server.
     * Signature: fn(string $safeId): bool
     * @var (callable(string):bool)|null
     */
    public static $tmuxLivenessProbe = null;

    /**
     * R-B2 test seam — overrides findTtydPidForSock. fn(string $sock): ?int
     * @var (callable(string):?int)|null
     */
    public static $ttydPidProbe = null;

    /**
     * R-B2 test seam — overrides ttydHasChildren. fn(int $pid): bool
     * @var (callable(int):bool)|null
     */
    public static $ttydChildrenProbe = null;

    /**
     * CRITICAL-1 (zombie-session leak) test seam — overrides paneHasLiveAgent.
     * Given the resolved [sessionName, tmuxBin] for a sid, returns whether the
     * detached pane currently has a LIVE AGENT (true) or is PARKED on the
     * run-loop shell with the agent dead (false). Lets unit tests assert the
     * keep/reap decision without a real tmux server.
     * Signature: fn(string $sessName, string $tmuxBin): bool
     * @var (callable(string,string):bool)|null
     */
    public static $paneLivenessProbe = null;

    /** @var callable|null fn(string $socket, list<string> $args, int $seconds): ?string  Test seam for bounded tmux clients. */
    public static $tmuxCommandRunnerForTests = null;

    /** @var (callable(string):array<int,int>)|null Test seam for exact session-environment process discovery. */
    public static $sessionPidProbe = null;

    /** @var (callable(int,int):bool)|null Test seam for process signalling. */
    public static $sessionSignalProbe = null;

    /** @var (callable(int):bool)|null Bug #141 test seam — is this pid a tmux SERVER? */
    public static $tmuxServerProbe = null;

    /** @var (callable(int):?array{ppid:int,cmdline:string})|null Bug #141 test seam — /proc reader. */
    public static $processInfoProbe = null;

    /** @var (callable(int):?string)|null Bug #141 test seam — overrides resolveOwningSessionId. */
    public static $owningSessionProbe = null;

    /** @var (callable(int):?array{exe:string,sid:int})|null Test seam — a pid's executable path and session id (system-service exemption). */
    public static $processIdentityProbe = null;

    /**
     * Where the operating system's own programs live. A process that daemonised
     * (it leads its own process session) AND runs one of these is a system
     * service, never an agent child — even when its environment still carries a
     * workspace's AICLI_SESSION_ID because an agent's shell started it.
     * 2026-10-07 on the test server: the host syslog daemon had been restarted
     * from a workspace shell five days earlier; closing that workspace reaped it,
     * and the box ran without syslog for three hours
     * (docs/specs/AGENT_UPGRADE_ORPHAN_REAP.md, "System services are left alone").
     */
    public const SYSTEM_PROGRAM_ROOTS = ['/usr/sbin/', '/sbin/', '/usr/local/sbin/', '/usr/bin/', '/bin/', '/usr/local/bin/'];

    /**
     * Programs that only RUN something else. A shell or interpreter that leads
     * its own session is a workspace wrapper (`aicli-run-<sid>.sh`, a detached
     * node or python helper), never a service in its own right, so it is reaped.
     * The first release of the exemption (v2026.10.07.01) spared six `/bin/bash`
     * wrappers of closed test workspaces; this list is the correction.
     */
    public const INTERPRETER_NAMES = ['bash', 'sh', 'dash', 'zsh', 'ksh', 'fish', 'busybox', 'env', 'nohup', 'setsid', 'timeout',
        'runuser', 'su', 'sudo', 'script', 'expect', 'node', 'nodejs', 'bun', 'deno', 'python', 'python3', 'perl', 'php', 'ruby',
        'tmux', 'screen', 'ttyd', 'npm', 'npx', 'pnpm', 'yarn', 'uv', 'uvx'];

    /** @var (callable(string):string)|null #142 test seam — overrides sessionLaunchGeneration. */
    public static $sessionGenerationProbe = null;

    /** @var (callable(string):bool)|null test seam — stubs restartTerminalBridge's ttyd kill (AUTO_RECONNECT_ALL_ON_DEPLOY). */
    public static $bridgeRestartProbe = null;

    /**
     * Forgejo #364 test seam — the directory that holds one folder per
     * generation (`<root>/<gen>/src/...`). Null = PLUGIN_ROOT/.generations.
     * @var string|null
     */
    public static $generationsRoot = null;

    /** @var array<string,string> Forgejo #364: bridge fingerprint per generation (generations are immutable). */
    private static $bridgeFingerprintCache = [];

    /**
     * @var (callable():array<int,array{name:string,sock:string,created?:int,path?:string}>)|null
     * Forgejo #315 test seam — replaces the raw tmux listing behind
     * listAgentTmuxSessions() (every aicli-agent-* session on every plugin tmux
     * server). The parse into {id, agentId} still runs, so tests cover it.
     */
    public static $tmuxSessionListProbe = null;

    /**
     * Bug #297: the `pgrep -f` alternation for THIS PLUGIN'S OWN ttyd
     * processes only. A bare `ttyd` alternative also matches Unraid's own
     * web terminal (`ttyd -R -o -i /var/run/ttyd.sock bash --login`) and any
     * other plugin's ttyd — killing those breaks the terminal for the whole
     * host, not just this plugin's sessions.
     *
     * This plugin always launches ttyd with `-i` pointed at a socket named
     * `aicliterm-<id>.sock` or `temp-terminal-<id>.sock` (TerminalService),
     * or the legacy `geminiterm-<id>.sock`. Matching on those socket-name
     * substrings — never on the bare word `ttyd` — identifies only this
     * plugin's own ttyd processes. This mirrors the proven pattern already
     * used by the uninstaller sweep (`cleanup.sh`) and
     * `InitService::bootCleanup`, kept here as ONE named constant so
     * `evictAll()` (and any future caller) can never drift from it or fall
     * back to an unscoped match.
     */
    public const EVICT_TTYD_PATTERN = 'ttyd.*(aicliterm|temp-terminal|geminiterm)-';

    /** Bug #297: the tmux half — this plugin's own detached agent sessions only, never a bare `tmux`. */
    public const EVICT_TMUX_PATTERN = 'tmux.*aicli-agent-';

    /**
     * The full `pgrep -f` pattern evictAll() kills: this plugin's own ttyd
     * instances OR its own tmux agent sessions. Extracted to its own method
     * (Bug #297) so a unit test can assert, without running a real kill,
     * that it matches this plugin's process lines and never a bare Unraid
     * ttyd line such as `ttyd -R -o -i /var/run/ttyd.sock bash --login`.
     */
    public static function evictKillPattern(): string {
        return '(' . self::EVICT_TTYD_PATTERN . '|' . self::EVICT_TMUX_PATTERN . ')';
    }

    /** Plugin root holding the `src` symlink and the .active-generation marker. */
    public const PLUGIN_ROOT = '/usr/local/emhttp/plugins/unraid-aicliagents';

    /** Root holding every tmux server socket the plugin owns (the state root under test is the sandbox). */
    /**
     * #1130: the folder of the real ttyd sockets. A hidden view covers this whole folder with an empty tmpfs, so a view can reach
     * no web-terminal socket, also one that a workspace makes later. The path `/var/run/aicliterm-<id>.sock` stays as a
     * symbolic link to the real socket (nginx, the probes and an older ttyd process keep working).
     */
    public static function ttydSocketDir(): string
    {
        return (defined('AICLI_TEST_TMP') && self::$ttydSocketDirForTests !== null) ? self::$ttydSocketDirForTests : '/var/run/aicliterm';
    }
    /** @var string|null test seam (PHPUnit only) */
    public static ?string $ttydSocketDirForTests = null;

    /** The real socket of a session: <folder>/aicliterm-<id>.sock (the file name is the same as the link's, so every match on the name still works). */
    public static function ttydRealSocket(string $id): string
    {
        $safe = preg_replace('/[^a-zA-Z0-9_-]/', '', $id);
        return self::ttydSocketDir() . '/aicliterm-' . $safe . '.sock';
    }

    // Use the WebGUI's authenticated terminal proxy only when both the
    // restricted webterminal rule and the matching socket convention exist.
    public static function terminalBase(): string
    {
        static $base;
        if ($base !== null) return $base;
        $rules = (string)@file_get_contents('/etc/nginx/conf.d/locations.conf');
        $marker = 'location ~ "^/logterminal/([A-Za-z0-9][A-Za-z0-9_.-]{0,127})/(ws|token)?$" {';
        $block = explode("\n}", explode($marker, $rules, 2)[1] ?? '', 2)[0];
        $native = str_contains($rules, 'location ~ ^/webterminal/(ttyd|syslog)/(ws|token)?$')
            && str_contains($rules, 'location /webterminal/ { return 404; }')
            && str_contains($block, 'auth_request /auth-request.php;')
            && str_contains($block, 'if ($terminal_origin_allowed = 0) { return 403; }')
            && str_contains($block, 'proxy_pass http://unix:/var/tmp/webgui-terminal-$1.sock:/$2;');
        return $base = $native ? '/logterminal/aicliterm-' : '/webterminal/aicliterm-';
    }

    private static function terminalAlias(string $id, bool $remove = false): void
    {
        if (!preg_match('/^[A-Za-z0-9_-]{1,64}$/D', $id)) {
            throw new \RuntimeException('Invalid workspace terminal identifier');
        }
        $alias = "/var/tmp/webgui-terminal-aicliterm-$id.sock";
        $target = self::ttydRealSocket($id);
        clearstatcache(true, $alias);
        if (!$remove && @symlink($target, $alias)) return;
        clearstatcache(true, $alias);
        if (is_link($alias) && @readlink($alias) === $target && @fileowner(dirname($alias)) === 0
            && (@lstat($alias)['uid'] ?? -1) === 0) {
            if ($remove) @unlink($alias);
            return;
        }
        if (!$remove) throw new \RuntimeException('Cannot reserve WebGUI terminal alias for ' . $id);
    }

    public static function terminalPageBase(): string
    {
        $base = self::terminalBase();
        if ($base === '/logterminal/aicliterm-') {
            // Already running workspaces do not pass through the start path again.
            foreach (glob(self::ttydSocketDir() . '/aicliterm-*.sock') ?: [] as $socket) {
                if (@filetype($socket) === 'socket' && preg_match('/^aicliterm-([A-Za-z0-9_-]{1,64})\.sock$/D', basename($socket), $m)) {
                    self::terminalAlias($m[1]);
                }
            }
        }
        return $base;
    }

    /** Make the folder (root, mode 0755: nginx must reach the socket through the link). Returns true when it is a real folder. */
    public static function ensureTtydSocketDir(): bool
    {
        $d = self::ttydSocketDir();
        if (is_link($d)) return false;
        if (!is_dir($d)) { $old = umask(0022); @mkdir($d, 0755, true); umask($old); }
        return is_dir($d);
    }

    /** Prepare a start: remove an old socket and link, make the folder and the link `<link>` -> the real socket. */
    public static function prepareTtydSocket(string $link, string $id): string
    {
        $native = self::terminalBase() === '/logterminal/aicliterm-';
        if (!self::ensureTtydSocketDir()) {
            if ($native) throw new \RuntimeException('Terminal socket directory unavailable');
            return $link;
        }
        if ($native) self::terminalAlias($id);
        $real = self::ttydRealSocket($id);
        @unlink($real);
        if (is_link($link) || file_exists($link)) @unlink($link);
        if (@symlink($real, $link)) return $real;
        if ($native) {
            self::terminalAlias($id, true);
            throw new \RuntimeException('Could not link terminal socket');
        }
        return $link;
    }

    /** The file with the start command of a session whose command is too long for ttyd (TerminalService::bridgeCommand). */
    public static function bridgeFile(string $id): string
    {
        return '/var/run/unraid-aicliagents-' . preg_replace('/[^a-zA-Z0-9_-]/', '', $id) . '.bridge';
    }

    /** Remove the socket of a session: the real file and the link. */
    public static function removeTtydSocket(string $id): void
    {
        $safe = preg_replace('/[^a-zA-Z0-9_-]/', '', $id);
        @unlink(self::ttydRealSocket($safe));
        if (self::terminalBase() === '/logterminal/aicliterm-' && preg_match('/^[A-Za-z0-9_-]{1,64}$/D', $safe)) {
            self::terminalAlias($safe, true);
        }
        @unlink("/var/run/aicliterm-{$safe}.sock");
    }

    /**
     * #1177: remove EVERY run file of a session: the socket (the link, also a dangling one, and the real file), the pid file
     * and the chat, agent, workdir and user id files. One list, used by each close path, so none leaves a file behind.
     */
    public static function removeSessionRunFiles(string $id): void
    {
        $safe = preg_replace('/[^a-zA-Z0-9_-]/', '', $id);
        if ($safe === '') return;
        self::removeTtydSocket($safe);
        foreach (['pid', 'chatid', 'agentid', 'workdir', 'user', 'bridge'] as $ext) {
            @unlink("/var/run/unraid-aicliagents-{$safe}.{$ext}");
        }
        @unlink(self::deadSocketSeenFile($safe));
    }

    /** @var (callable(string):array{0:bool,1:int})|null #1194 test seam (PHPUnit only): fn($sock): [connected, errno]. */
    public static $socketProbeForTests = null;
    /** @var (callable(string):bool)|null #1194 test seam (PHPUnit only): does a tmux session of this id exist. */
    public static $tmuxSessionExistsForTests = null;

    /**
     * #1194: one connect to a unix socket. Returns [connected, errno]. The errno is what the kernel said:
     * 111 (ECONNREFUSED) and 2 (ENOENT) are the only answers that mean "no process listens".
     *
     * @return array{0:bool,1:int}
     */
    public static function probeSocket(string $sock): array
    {
        if (defined('AICLI_TEST_TMP') && is_callable(self::$socketProbeForTests)) {
            $r = call_user_func(self::$socketProbeForTests, $sock);
            return [(bool)($r[0] ?? false), (int)($r[1] ?? 0)];
        }
        $errno = 0;
        $c = @stream_socket_client("unix://$sock", $errno, $errstr, 0.25);
        if ($c === false) return [false, (int)$errno];
        @fclose($c);
        return [true, 0];
    }

    /**
     * #1194: pure rule. 'listening' = it connected. 'none' = ECONNREFUSED or ENOENT, a definite "no listener".
     * 'unknown' = anything else (a timeout, EAGAIN when ttyd's backlog is full, no errno): the session may be
     * live and busy, so the caller must keep everything.
     */
    public static function classifySocketProbe(bool $connected, int $errno): string
    {
        if ($connected) return 'listening';
        return ($errno === 111 || $errno === 2) ? 'none' : 'unknown';
    }

    /**
     * #1202: the deadline in seconds of a tmux command on a socket. A server that answered the connect gets the long ask (it may be
     * slow). A server whose connect only timed out gets a short ask: one busy server must not cost 8 s on every hot path (the
     * supervisor pass, the drawer poll, the start under its launch lock).
     */
    public static function askDeadline(string $socketState): int
    {
        return $socketState === 'listening' ? 8 : 2;
    }

    /** #1194: 'listening' | 'none' | 'unknown' for one unix socket. */
    public static function socketState(string $sock): string
    {
        [$ok, $errno] = self::probeSocket($sock);
        return self::classifySocketProbe($ok, $errno);
    }

    /**
     * #1177: true when a process accepts connections on this unix socket. A socket FILE proves nothing: a ttyd that was
     * killed leaves it behind. A connect to a local unix socket answers at once (a refused or missing one fails in
     * microseconds), so it is cheap enough for the drawer's 5 s poll. #1194: false for "no listener" AND for "unknown".
     */
    public static function isSocketListening(string $sock): bool
    {
        return self::socketState($sock) === 'listening';
    }

    /** #1194: true when the pid in the session's pid file is a live process. A missing or bad file is "not alive". */
    public static function ttydPidAlive(string $id): bool
    {
        $safe = preg_replace('/[^a-zA-Z0-9_-]/', '', $id);
        $raw = $safe === '' ? '' : trim((string)@file_get_contents("/var/run/unraid-aicliagents-{$safe}.pid"));
        if ($raw === '' || !ctype_digit($raw)) return false;
        $pid = (int)$raw;
        return $pid > 0 && file_exists("/proc/$pid");
    }

    /** #1194: true when a tmux session of this workspace id may exist: found OR unknown. Only a definite "none" is false. */
    public static function tmuxSessionExists(string $id): bool
    {
        return self::tmuxSessionState($id) !== 'none';
    }

    /**
     * #1194: three-state tmux lookup for the stale-socket removal. 'found' = a session of the id exists.
     * 'none' = every socket of the id is definitely dead (connect refused or missing) or its server has no such session.
     * 'unknown' = a probe failed with another errno (a timeout under load) or tmux gave no answer: the caller keeps everything.
     * Cheap: only the id's own per-session servers (root and restricted) and the old shared servers, 2 s deadline, and
     * no tmux command at all when the id's own server still listens.
     */
    public static function tmuxSessionState(string $id, ?string $root = null): string
    {
        $safe = preg_replace('/[^a-zA-Z0-9_-]/', '', $id);
        if ($safe === '') return 'none';
        if ($root === null && defined('AICLI_TEST_TMP') && is_callable(self::$tmuxSessionExistsForTests)) {
            $r = call_user_func(self::$tmuxSessionExistsForTests, $safe);
            return is_string($r) ? $r : ($r ? 'found' : 'none');
        }
        $root = rtrim($root ?? self::tmuxRoot(), '/');
        $own = [];
        foreach ([$root, self::restrictedTmuxRoot($root)] as $r) {
            if ($r === '') continue;
            foreach (glob($r . '/s-' . $safe . '/tmux-*/default') ?: [] as $s) $own[] = $s;
        }
        $shared = glob($root . '/tmux-*/default') ?: [];
        $unknown = false;
        foreach ($own as $sock) {
            $st = self::socketState($sock);
            if ($st === 'listening') return 'found';   // its own server still runs: keep, no tmux command
            if ($st === 'unknown') $unknown = true;
        }
        foreach ($shared as $sock) {
            $st = self::socketState($sock);
            if ($st === 'none') continue;
            if ($st === 'unknown') { $unknown = true; continue; }
            $raw = self::runTmuxForSocket($sock, ['list-sessions', '-F', '#S'], 2);
            if (!is_string($raw)) { $unknown = true; continue; }
            foreach (explode("\n", trim($raw)) as $name) {
                $name = trim($name, "' \t\r\n");
                if ($name !== '' && preg_match('/^aicli-agent-[A-Za-z0-9_-]+-' . preg_quote($safe, '/') . '$/D', $name) === 1) return 'found';
            }
        }
        return $unknown ? 'unknown' : 'none';
    }

    /**
     * #1202: does the OWN tmux server of the workspace (<root>/s-<id>/tmux-<uid>/default, also the restricted root) hold the agent session?
     * 'listed' = a listening own server lists a session aicli-agent-*-<id>. 'absent' = a listening own server lists none (for example the
     * helper made another session on its socket): the workspace is not running, whatever the socket says. 'unknown' = an own socket only
     * timed out, or tmux gave no answer (no command is run on a busy socket). 'none' = no own socket listens. The long ask (8 s) is used
     * only here, for a socket that answered the connect.
     */
    public static function ownSessionState(string $id, ?string $root = null): string
    {
        $safe = preg_replace('/[^a-zA-Z0-9_-]/', '', $id);
        if ($safe === '') return 'none';
        $root = rtrim($root ?? self::tmuxRoot(), '/');
        $socks = [];
        foreach ([$root, self::restrictedTmuxRoot($root)] as $r) {
            if ($r === '') continue;
            foreach (glob($r . '/s-' . $safe . '/tmux-*/default') ?: [] as $s) $socks[] = $s;
        }
        $listening = false;
        $unknown = false;
        foreach ($socks as $sock) {
            $st = self::socketState($sock);
            if ($st === 'none') continue;
            if ($st === 'unknown') { $unknown = true; continue; }
            $listening = true;
            $raw = self::runTmuxForSocket($sock, ['list-sessions', '-F', '#S'], self::askDeadline($st));
            if (!is_string($raw)) { $unknown = true; continue; }
            foreach (explode("\n", trim($raw)) as $name) {
                $name = trim($name, "' \t\r\n");
                if ($name !== '' && preg_match('/^aicli-agent-[A-Za-z0-9_-]+-' . preg_quote($safe, '/') . '$/D', $name) === 1) return 'listed';
            }
        }
        if ($unknown) return 'unknown';
        return $listening ? 'absent' : 'none';
    }

    /** #1194: the file that holds the time of the first "no listener" sighting of a session. */
    public static function deadSocketSeenFile(string $id): string
    {
        return SecretPaths::stateRoot() . '/dead-socket-seen/' . preg_replace('/[^a-zA-Z0-9_-]/', '', $id);
    }

    /**
     * #1194: record that the poll removed the socket and id files of a session. WARN in the log and one
     * workspace.socket_removed event, so a wrong removal always leaves a trace.
     */
    public static function recordSocketRemoved(string $id, string $reason): void
    {
        LogService::log("#1194: removed the socket and id files of session $id: $reason", LogService::LOG_WARN, 'ProcessManager');
        if (class_exists('\\AICliAgents\\Services\\NchanService')) {
            EventBus::publish('workspace', [], ['event' => 'socket_removed', 'id' => $id, 'reason' => $reason]);
        }
    }

    public static function tmuxRoot(): string { return SecretPaths::stateRoot() . '/tmux'; }

    /**
     * #916 test seam: the command runner for the shell commands that find and stop a
     * session (the ttyd and agent search in stopTerminal(), the tmux session lookup and
     * kill). Null in production: the commands run in a real shell.
     * Signature: fn(string $command): string, the text the command prints.
     * A test sets it to record the commands and answer for them, so no real tmux, ttyd
     * or process is touched. It works only while PHPUnit is loaded. Set in any other
     * process, the next command throws and runs nothing.
     * @var (callable(string):string)|null
     */
    public static $commandRunner = null;

    /**
     * Run a shell command and return what it prints (the shell_exec contract).
     * Production: a real shell. With the test seam set: the seam, and only under PHPUnit.
     */
    public static function runCommand(string $command): string {
        if (self::$commandRunner !== null) {
            if (!class_exists('PHPUnit\\Framework\\TestCase', false)) {
                self::$commandRunner = null;
                throw new \RuntimeException('ProcessManager::$commandRunner is a test seam: it is refused outside a unit run, and the command was not run.');
            }
            return (string) call_user_func(self::$commandRunner, $command);
        }
        // nosemgrep: php.lang.security.exec-use.exec-use
        return (string) @shell_exec($command);
    }

    /**
     * Run a shell command and return its output lines (the exec contract: one entry for
     * each line, no line ends). With the test seam set, the seam answers.
     *
     * @return list<string>
     */
    public static function runCommandLines(string $command): array {
        if (self::$commandRunner !== null) {
            $out = rtrim(self::runCommand($command), "\n");
            return $out === '' ? [] : explode("\n", $out);
        }
        $lines = [];
        // nosemgrep: php.lang.security.exec-use.exec-use
        exec($command, $lines);
        return array_values($lines);
    }

    /**
     * Reset all test seams to their live-probe defaults. Call in tearDown.
     */
    public static function resetProbes(): void {
        self::$commandRunner = null;
        self::$tmuxCommandRunnerForTests = null;
        self::$tmuxLivenessProbe = null;
        self::$ttydPidProbe = null;
        self::$ttydChildrenProbe = null;
        self::$paneLivenessProbe = null;
        self::$sessionPidProbe = null;
        self::$sessionSignalProbe = null;
        self::$processArgvProbe = null;
        self::$tmuxServerProbe = null;
        self::$processInfoProbe = null;
        self::$owningSessionProbe = null;
        self::$processIdentityProbe = null;
        self::$sessionGenerationProbe = null;
        self::$bridgeRestartProbe = null;
        self::$tmuxSessionListProbe = null;
        self::$generationsRoot = null;
        self::$snapshot = null;
        self::$bridgeFingerprintCache = [];
    }

    // ---------- One-pass liveness snapshot (#1002) ----------
    //
    // The 5-second supervisor pass and the drawer status request ask "is workspace X
    // running" for EVERY saved workspace. Each answer used to start 3 tmux programs, a
    // shell and pgrep (and read the whole process table), and a STOPPED workspace probed
    // every other tmux socket. Inside a snapshot the answers come from two reads that are
    // made once: one `tmux list-panes -a` per live tmux server, and one scan of
    // /proc/<pid>/cmdline. A snapshot is valid for ONE pass: the caller ends it in `finally`
    // and never holds it across a launch or a stop.

    /**
     * @var array{panes:?array<string,list<array{name:string,active:int,pid:string,dead:string,cmd:string}>>,ttyd:?array<int,string>,socks:?list<string>}|null
     */
    private static $snapshot = null;

    /** Start a snapshot. Reads happen lazily, on the first question that needs them. */
    public static function beginSnapshot(): void
    {
        self::$snapshot = ['panes' => null, 'ttyd' => null, 'socks' => null];
    }

    /** End the snapshot. Later questions run live again. */
    public static function endSnapshot(): void
    {
        self::$snapshot = null;
    }

    public static function snapshotActive(): bool
    {
        return self::$snapshot !== null;
    }

    /**
     * Pane rows of every live tmux server, read once per snapshot.
     * One program per live server: `list-panes -a` names the session and the pane in one answer,
     * where the old path ran `list-sessions` (twice) and `list-panes` for each workspace.
     *
     * @return array<string,list<array{name:string,active:int,pid:string,dead:string,cmd:string}>>
     */
    private static function snapshotPanes(): array
    {
        if (self::$snapshot === null) return [];
        if (self::$snapshot['panes'] !== null) return self::$snapshot['panes'];
        $panes = [];
        $format = '#{session_name} #{window_active} #{pane_pid} #{pane_dead} #{pane_current_command}';
        foreach (self::tmuxSocketPaths() as $sock) {
            // #1202: only a refused or missing socket is dead; a connect that times out under load is busy (tmux is asked).
            $st = self::socketState($sock);
            if ($st === 'none') continue;
            $raw = self::runTmuxForSocket($sock, ['list-panes', '-a', '-F', $format], self::askDeadline($st));
            if (!is_string($raw)) continue;
            $rows = [];
            foreach (explode("\n", trim($raw)) as $line) {
                $line = trim($line, "' \t\r\n");
                if ($line === '') continue;
                $p = preg_split('/\s+/', $line, 5);
                if (!is_array($p) || count($p) < 4) continue;
                $rows[] = ['name' => $p[0], 'active' => (int)$p[1], 'pid' => $p[2], 'dead' => $p[3], 'cmd' => $p[4] ?? ''];
            }
            $panes[$sock] = $rows;
        }
        self::$snapshot['panes'] = $panes;
        return $panes;
    }

    /**
     * The socket and session name for a workspace id, from the snapshot. Same match rule and same
     * socket order as findTmuxSessionForId() (own socket first), with no probe of any other socket.
     *
     * @return array{0:string,1:string,2:string} [sessionName, socketPath, tmuxBin]
     */
    private static function findTmuxSessionInSnapshot(string $safeId): array
    {
        $panes = self::snapshotPanes();
        $re = '/^aicli-agent-[A-Za-z0-9_-]+-' . preg_quote($safeId, '/') . '$/D';
        foreach (self::orderSocketsForSession(array_keys($panes), $safeId, self::tmuxRoot()) as $sock) {
            foreach ($panes[$sock] as $row) {
                if (preg_match($re, $row['name']) === 1) return [$row['name'], $sock, self::tmuxPrefixForSocket($sock)];
            }
        }
        return ['', '', 'tmux'];
    }

    /**
     * "<pid> <dead> <cmd>" of the pane that `list-panes -t =<session>` would print first (the active
     * window), from the snapshot. Null when the snapshot has no such session on that socket.
     */
    private static function snapshotPaneLine(string $sock, string $sessName): ?string
    {
        if (self::$snapshot === null) return null;
        $first = null;
        foreach (self::snapshotPanes()[$sock] ?? [] as $row) {
            if ($row['name'] !== $sessName) continue;
            if ($row['active'] === 1) return $row['pid'] . ' ' . $row['dead'] . ' ' . $row['cmd'];
            $first ??= $row;
        }
        return $first === null ? null : $first['pid'] . ' ' . $first['dead'] . ' ' . $first['cmd'];
    }

    /**
     * Raw command lines (NUL separated) of every process whose command line holds "ttyd", in glob
     * order, read once per snapshot. Null outside a snapshot.
     *
     * @return array<int,string>|null
     */
    private static function snapshotTtydCmdlines(): ?array
    {
        if (self::$snapshot === null) return null;
        if (self::$snapshot['ttyd'] !== null) return self::$snapshot['ttyd'];
        $out = [];
        foreach (glob('/proc/[0-9]*/cmdline') ?: [] as $file) {
            $cmdline = @file_get_contents($file);
            if (!is_string($cmdline) || strpos($cmdline, 'ttyd') === false) continue;
            $out[(int)substr($file, 6)] = $cmdline;
        }
        self::$snapshot['ttyd'] = $out;
        return $out;
    }
    // ---------- Generation drift (#142) ----------
    //
    // A running ttyd holds its generation path in argv, so every reconnect
    // re-executes the shell script from the generation that workspace launched
    // with. Publishing a fix to aicli-shell.sh therefore does nothing for an
    // already-open workspace — on 2026-08-11 a verified fix was reported as
    // shipped while every live workspace kept running the old code, because
    // nothing anywhere compared the two. These three helpers make that
    // difference visible so the UI can offer to close it.

    /** The generation embedded in a process command line, or '' if there is none. */
    public static function parseGenerationFromCommandLine(string $cmdline): string {
        if ($cmdline === '') return '';
        return preg_match('#/\.generations/([^/\0]+)/#', $cmdline, $m) === 1 ? $m[1] : '';
    }

    /** The generation the plugin's `src` symlink currently resolves to ('' if unknown). */
    public static function activeGeneration(string $root = self::PLUGIN_ROOT): string {
        $marker = @file_get_contents($root . '/.active-generation');
        return is_string($marker) ? trim($marker) : '';
    }

    /**
     * The generation a live session's ttyd was launched from ('' if unknown —
     * no live ttyd, or a pre-generation layout).
     */
    public static function sessionLaunchGeneration(string $id): string {
        $safeId = preg_replace('/[^a-zA-Z0-9_-]/', '', $id);
        if ($safeId === '') return '';
        if (is_callable(self::$sessionGenerationProbe)) {
            return (string) call_user_func(self::$sessionGenerationProbe, $safeId);
        }
        $needle = "aicliterm-$safeId.sock";
        // #1002: inside a snapshot the process table is read once for every workspace, not once for each.
        $snap = self::snapshotTtydCmdlines();
        $source = $snap !== null ? $snap : (static function (): \Generator {
            foreach (glob('/proc/[0-9]*/cmdline') ?: [] as $file) {
                $c = @file_get_contents($file);
                if (is_string($c)) yield $c;
            }
        })();
        foreach ($source as $cmdline) {
            if (!is_string($cmdline) || strpos($cmdline, $needle) === false) continue;
            if (strpos($cmdline, 'ttyd') === false) continue;
            $gen = self::parseGenerationFromCommandLine($cmdline);
            if ($gen !== '') return $gen;
        }
        return '';
    }

    /**
     * Is a session running superseded code?
     *
     * UNKNOWN IS NEVER STALE. A session we cannot attribute — or an unreadable
     * marker — would otherwise wear a permanent "update me" badge that no
     * action can clear, which trains the user to ignore the badge entirely.
     */
    public static function generationIsStale(string $launched, string $active): bool {
        if ($launched === '' || $active === '') return false;
        return $launched !== $active;
    }

    // ---------- Bridge equivalence (Forgejo #364) ----------
    //
    // A new generation is not always new BRIDGE code. On 2026-09-29 eleven
    // generations in a row carried a byte-identical aicli-shell.sh, yet each
    // activation (every release-gate dev overlay and every promote) SIGTERMed
    // the ttyd of every open workspace. The owner's terminals dropped at each
    // one, and nginx logged `connect() to unix:/var/run/aicliterm-<id>.sock
    // failed` until the warm-up started a new ttyd. Renewing a bridge whose
    // code did not change gives nothing and costs a visible drop.

    /**
     * The files a live ttyd executes, from ITS OWN generation, each time a
     * browser connects to a workspace whose agent already runs (the attach
     * path of aicli-shell.sh). Paths are relative to `<generation>/src`.
     *
     * - aicli-shell.sh: ttyd runs it on every connection.
     * - log-bridge.php, storage/resolve_paths.sh, terminfo/tmux.terminfo:
     *   the `$PLUGIN_SRC/...` references OUTSIDE the new-session block.
     * - user/apply-tmux-json.php + services/TmuxService.php: the tmux option
     *   pass; its output comes from TmuxService::ALLOWED_KEYS / APPEND_KEYS
     *   only, so for TmuxService just those two declarations are digested
     *   (BRIDGE_ATTACH_CONSTS) — the rest of that class changes often and is
     *   not run by the bridge.
     *
     * The `$PLUGIN_SRC/...` files INSIDE the new-session block run only when
     * the agent's tmux session does not exist (a launch, not an attach), so
     * they are listed in BRIDGE_LAUNCH_ONLY_FILES and do not make a bridge
     * stale. BridgeEquivalenceTest pins both lists against the script text:
     * a new reference must be put in one list or the other.
     */
    public const BRIDGE_ATTACH_FILES = [
        'scripts/aicli-shell.sh',
        'scripts/log-bridge.php',
        'scripts/storage/resolve_paths.sh',
        'terminfo/tmux.terminfo',
        'scripts/user/apply-tmux-json.php',
        'includes/services/TmuxService.php',
        // #972: named by _aicli_guard_setup, which is defined above the new-session block (the test reads text).
        'scripts/guard/aicli-guard-shim',
        'scripts/guard/aicli-guard-render.sh',
        'scripts/guard/aicli-guard-docker',
        // #1324: named by _aicli_open_link_setup, which is defined above the new-session block (the test reads text).
        'scripts/open-link/aicli-open-link',
        // #961: the saved-flags check that _load_id_args_with_capabilities runs (defined above the new-session block, so the test reads it as an attach file).
        'scripts/launch-capability-check.php',
    ];

    /** Forgejo #364: for these attach files only the named `const` declarations are digested. */
    public const BRIDGE_ATTACH_CONSTS = [
        'includes/services/TmuxService.php' => ['ALLOWED_KEYS', 'APPEND_KEYS'],
    ];

    /** Forgejo #364: `$PLUGIN_SRC/...` references that run only when a new tmux session is made. */
    public const BRIDGE_LAUNCH_ONLY_FILES = [
        'scripts/relay-agent.php',
        'scripts/opencode2-tabs.php',   // #1228: writes the OpenCode 2 session tabs switch at an OpenCode 2 start
        'scripts/admin-agent.php',
        'scripts/user/effective-env-export.php',
        'includes/AICliAgentsManager.php',
        'scripts/user/agent-exit-recorder.sh',
        'scripts/user/agent-restart-policy.sh', // #888: sourced after each agent exit; a missing file means auto
        'scripts/agent-state-preflight.sh',
        'scripts/tmux-session-closed.sh',
        'scripts/priority.sh',      // RESPONSIVE_PRIORITY.md: runs after a tmux server starts
        'scripts/agent-tmp.sh',     // AGENT_TEMP_FOLDER.md: runs while the run script is written
        'scripts/ensure-command-env.php', // AGENT_SPAWN_WORKSPACE.md R21: runs before each agent launch
        'scripts/codex-remote-ctl.php',   // CODEX_REMOTE_APP.md R38/R39: the run loop maps the policy and marks local or joined
        'scripts/user/resume-id-discover.php', // #1127: the run loop asks it for the conversation id after each agent exit
    ];

    /**
     * A digest of a generation's BRIDGE_ATTACH_FILES, or '' when it cannot be
     * read (no such generation folder, or no aicli-shell.sh in it). A missing
     * optional file hashes as "missing", so adding or removing one changes the
     * digest.
     */
    public static function bridgeFingerprint(string $generation): string {
        if (preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]*$/D', $generation) !== 1) return '';
        if (isset(self::$bridgeFingerprintCache[$generation])) return self::$bridgeFingerprintCache[$generation];
        $root = (self::$generationsRoot ?? self::PLUGIN_ROOT . '/.generations') . '/' . $generation . '/src';
        if (!is_file($root . '/scripts/aicli-shell.sh')) return '';
        $parts = [];
        foreach (self::BRIDGE_ATTACH_FILES as $rel) {
            $file = $root . '/' . $rel;
            if (!is_file($file)) {
                $digest = 'missing';
            } elseif (isset(self::BRIDGE_ATTACH_CONSTS[$rel])) {
                $digest = self::constDeclarationsDigest((string) @file_get_contents($file), self::BRIDGE_ATTACH_CONSTS[$rel]);
            } else {
                $digest = (string) @hash_file('sha256', $file);
            }
            $parts[] = $rel . "\0" . ($digest !== '' ? $digest : 'unreadable');
        }
        return self::$bridgeFingerprintCache[$generation] = hash('sha256', implode("\n", $parts));
    }

    /**
     * sha256 of the text of the named `const NAME = ...;` declarations, in the
     * given order; a declaration that is not found counts as "missing:NAME".
     *
     * @param string[] $names
     */
    public static function constDeclarationsDigest(string $php, array $names): string {
        $parts = [];
        foreach ($names as $name) {
            $parts[] = preg_match('/\bconst\s+' . preg_quote($name, '/') . '\s*=\s*[^;]*;/', $php, $m) === 1
                ? $m[0] : 'missing:' . $name;
        }
        return hash('sha256', implode("\n", $parts));
    }

    /**
     * Must this session's web bridge be renewed to run current code?
     *
     * Only when the generations differ (generationIsStale — unknown is never
     * stale) AND the bridge code differs. When either digest cannot be read
     * the answer is "stale": that keeps the #142 behaviour, and a bridge whose
     * generation folder is gone cannot serve a new connection anyway.
     */
    public static function bridgeIsStale(string $launched, string $active): bool {
        if (!self::generationIsStale($launched, $active)) return false;
        $old = self::bridgeFingerprint($launched);
        $new = self::bridgeFingerprint($active);
        if ($old === '' || $new === '') return true;
        return $old !== $new;
    }

    /**
     * Restart ONLY the web bridge for a session: kill its ttyd, leave the
     * detached tmux session and the agent inside it running.
     *
     * This is how a workspace moves onto the current generation without
     * restarting its agent — the page re-fires `start`, and TerminalService
     * resolves the shell path from the live `src` symlink at launch, so the new
     * ttyd runs current code. Safe against the orphan sweep: a socket with no
     * ttyd classifies as `no_ttyd`, which only unlinks artefacts and never
     * touches the tmux session (sweepOrphanSessions).
     *
     * @return bool whether a ttyd was found and signalled.
     */
    public static function restartTerminalBridge(string $id): bool {
        $safeId = preg_replace('/[^a-zA-Z0-9_-]/', '', $id);
        if ($safeId === '') return false;
        if (is_callable(self::$bridgeRestartProbe)) {
            return (bool) call_user_func(self::$bridgeRestartProbe, $safeId);
        }
        $sock = "/var/run/aicliterm-$safeId.sock";
        $pid = self::findTtydPidForSock($sock);
        if (!$pid) return false;
        LogService::log("Bridge refresh (#142): terminating ttyd pid=$pid for $safeId; agent + tmux session left running", LogService::LOG_INFO, 'ProcessManager');
        if (is_callable(self::$sessionSignalProbe)) {
            call_user_func(self::$sessionSignalProbe, (int)$pid, defined('SIGTERM') ? SIGTERM : 15);
        } else {
            @posix_kill($pid, defined('SIGTERM') ? SIGTERM : 15);
        }
        self::publishBridgeEvent($safeId);
        return true;
    }

    /**
     * WORKSPACE_LIFECYCLE_EVENTS.md: tell every open tab a session's web
     * bridge identity may have changed, so a device that missed the change
     * does not wait out the 30 s status poll before it replaces a dead
     * iframe. Reads the exact value `get_session_status` already reports
     * (TerminalGenerationService::current()), so the push and the poll can
     * never disagree. Best-effort: a bridge mid-restart with no live
     * identity yet publishes nothing — the next poll (or the session's next
     * start) reports the real one once it exists.
     */
    private static function publishBridgeEvent(string $safeId): void {
        if ($safeId === '' || !class_exists('\\AICliAgents\\Services\\TerminalGenerationService')) return;
        $generation = TerminalGenerationService::current($safeId);
        if ($generation === null || $generation === '') return;
        if (!class_exists('\\AICliAgents\\Services\\NchanService')) return;
        EventBus::publish('workspace', [], ['event' => 'bridge', 'id' => $safeId, 'generation' => $generation]);
    }

    /**
     * AUTO_RECONNECT_ALL_ON_DEPLOY.md: restart the web bridge of every session
     * running superseded code, so a deploy moves the WHOLE fleet onto the new
     * generation in one shot instead of the user clicking "Reconnect terminal"
     * per tile. Non-destructive — each restart is a ttyd SIGTERM only; agents
     * and their tmux sessions keep running.
     *
     * Restarts EXACTLY the stale sessions: a session on the current generation,
     * or one we cannot attribute (unknown generation is never stale), is left
     * untouched. Idempotent — a bridge already gone returns false and is not
     * counted, so a second pass or a second open tab firing the same reconnect
     * never double-restarts.
     *
     * @param string[]     $sessionIds ids to consider (typically the running ones).
     * @param string|null  $active     active generation; defaults to activeGeneration().
     * @return array{reconnected:int,ids:string[]}
     */
    public static function restartAllStaleBridges(array $sessionIds, ?string $active = null): array {
        $active = $active ?? self::activeGeneration();
        $ids = [];
        foreach ($sessionIds as $id) {
            $id = (string) $id;
            if ($id === '') continue;
            $launched = self::sessionLaunchGeneration($id);
            // Forgejo #364: a bridge whose code is the same in both generations
            // is left alone — no drop for an open terminal.
            if (!self::bridgeIsStale($launched, $active)) continue;
            if (self::restartTerminalBridge($id)) {
                $ids[] = $id;
            }
        }
        return ['reconnected' => count($ids), 'ids' => $ids];
    }

    /**
     * Bug #141: the session a process ACTUALLY belongs to, or null if unknown.
     *
     * AICLI_SESSION_ID cannot be trusted for this on its own. The shared tmux
     * server exported the id of whichever session forked it, and tmux copies
     * that environment into every session created afterwards — so on a legacy
     * shared socket, `aicli-run-sn3ic0.sh` reports AICLI_SESSION_ID=sw3w1s.
     * Reaping on the env alone therefore killed live sibling workspaces.
     *
     * Launch identity is trustworthy: TerminalService writes each session a
     * uniquely-named `aicli-run-<sid>.sh`, and every process in that session
     * has it in its ancestry. Walk up from $pid and take the first one found.
     *
     * Returns null when no run script appears in the ancestry (a ttyd wrapper,
     * or a genuinely detached child) — callers then fall back to the env match,
     * preserving the original reap behaviour for those.
     */
    /** Executable path and process-session id of a pid, or null when it is gone. */
    private static function processIdentity(int $pid): ?array {
        if (is_callable(self::$processIdentityProbe)) {
            $v = call_user_func(self::$processIdentityProbe, $pid);
            return is_array($v) && isset($v['exe'], $v['sid']) ? ['exe' => (string)$v['exe'], 'sid' => (int)$v['sid']] : null;
        }
        $stat = @file_get_contents("/proc/$pid/stat");
        if (!is_string($stat) || $stat === '') return null;
        $close = strrpos($stat, ')');
        if ($close === false) return null;
        $fields = preg_split('/\s+/', trim(substr($stat, $close + 1)));
        // after the comm: state(0) ppid(1) pgrp(2) session(3)
        $sid = isset($fields[3]) ? (int)$fields[3] : 0;
        $exe = @readlink("/proc/$pid/exe");
        $exe = is_string($exe) ? preg_replace('/ \(deleted\)$/', '', $exe) : '';
        return ['exe' => (string)$exe, 'sid' => $sid];
    }

    /**
     * The executable of a SYSTEM SERVICE that inherited a workspace environment,
     * or null when the pid is an ordinary agent child. A service is a process that
     * leads its own session (it called setsid, as every daemon does) and runs a
     * program from SYSTEM_PROGRAM_ROOTS. An agent's own binaries live under the
     * plugin's agent tree or the home, so they never match; a child that did not
     * daemonise (an MCP server run from /usr/bin/python3) is still reaped.
     */
    public static function systemServiceExe(int $pid): ?string {
        $id = self::processIdentity($pid);
        if ($id === null || $id['exe'] === '' || $id['sid'] !== $pid) return null;
        $name = basename($id['exe']);
        $name = (string)preg_replace('/\d+(\.\d+)*$/', '', $name); // python3.11 -> python
        if (in_array($name, self::INTERPRETER_NAMES, true)) return null;
        foreach (self::SYSTEM_PROGRAM_ROOTS as $root) {
            if (strpos($id['exe'], $root) === 0) return $id['exe'];
        }
        return null;
    }

    public static function resolveOwningSessionId(int $pid): ?string {
        if (is_callable(self::$owningSessionProbe)) {
            $v = call_user_func(self::$owningSessionProbe, $pid);
            return is_string($v) && $v !== '' ? $v : null;
        }
        $seen = [];
        // Bounded: deep enough for agent → shell → wrapper chains, cheap enough
        // to run per candidate, and immune to a malformed /proc parent cycle.
        for ($i = 0; $i < 12 && $pid > 1 && !isset($seen[$pid]); $i++) {
            $seen[$pid] = true;
            $info = self::processInfo($pid);
            if ($info === null) return null;
            if (preg_match('#/aicli-run-([A-Za-z0-9_-]+)\.sh#', $info['cmdline'], $m) === 1) {
                return $m[1];
            }
            $pid = $info['ppid'];
        }
        return null;
    }

    /**
     * Read one process's parent pid + cmdline from /proc.
     *
     * @return array{ppid:int,cmdline:string}|null
     */
    private static function processInfo(int $pid): ?array {
        if (is_callable(self::$processInfoProbe)) {
            $v = call_user_func(self::$processInfoProbe, $pid);
            return is_array($v) ? $v : null;
        }
        $stat = @file_get_contents("/proc/$pid/stat");
        if (!is_string($stat) || $stat === '') return null;
        $close = strrpos($stat, ')');
        if ($close === false) return null;
        $fields = preg_split('/\s+/', trim(substr($stat, $close + 1)));
        $ppid = isset($fields[1]) ? (int) $fields[1] : 0;
        $cmdline = (string) @file_get_contents("/proc/$pid/cmdline");
        return ['ppid' => $ppid, 'cmdline' => $cmdline];
    }

    /**
     * Bug #141: the private TMUX_TMPDIR for ONE session.
     *
     * Every session used to share a single tmux server, which meant a single
     * point of failure the reap could reach: the server inherits the
     * AICLI_SESSION_ID of whichever session forked it, tmux copies that
     * environment into every session created later, and closing the owning
     * workspace therefore SIGKILLed the server out from under every other
     * workspace. Giving each session its own TMUX_TMPDIR gives it its own
     * server, so a close can only ever reach its own processes.
     *
     * The id is sanitised to the session-id alphabet, so a hostile value can
     * never escape TMUX_ROOT.
     */
    public static function sessionTmuxTmpdir(string $sessionId): string {
        $safeId = preg_replace('/[^a-zA-Z0-9_-]/', '', $sessionId);
        if ($safeId === '') $safeId = 'unknown';
        return self::tmuxRoot() . '/s-' . $safeId;
    }

    /**
     * Remove a closed session's private tmux folder (sessionTmuxTmpdir()) once
     * no tmux server answers on any socket in it. A server can take a moment
     * to exit after its last session is killed, so liveness is re-checked for
     * up to ~1 s; a folder whose server is still up is kept. Only the folder
     * of THIS session id is ever touched (the id is sanitised by
     * sessionTmuxTmpdir(), so it cannot escape $root).
     *
     * @param callable|null $serverAlive fn(string $socket): bool — test seam;
     *        defaults to `tmux -S <socket> list-sessions` exiting 0.
     * @return bool true when the folder is gone (or never existed).
     */
    public static function removeDeadSessionTmuxDir(string $sessionId, ?string $root = null, ?callable $serverAlive = null, int $waitMs = 1000): bool {
        $root ??= self::tmuxRoot();
        $dir = $root . substr(self::sessionTmuxTmpdir($sessionId), strlen(self::tmuxRoot()));
        // #929: the root-only folder of a restricted workspace is removed too, after its server is gone.
        $restrictedRoot = self::restrictedTmuxRoot($root);
        $restrictedDir = $restrictedRoot === '' ? '' : $restrictedRoot . substr(self::sessionTmuxTmpdir($sessionId), strlen(self::tmuxRoot()));
        if ($restrictedDir !== '' && is_dir($restrictedDir) && !is_link($restrictedDir)) {
            // The folder is the bind source of the live view: while the view of this workspace exists it stays.
            $restrictedId = substr(basename($restrictedDir), 2);
            if ($restrictedId !== '' && RunUserService::existingView($restrictedId) !== '') return false;
            $serverAlive ??= static fn(string $sock): bool => self::runTmuxForSocket($sock, ['list-sessions'], 8) !== null;
            $alive = false;
            foreach (glob($restrictedDir . '/tmux-*/default') ?: [] as $sock) if ($serverAlive($sock)) { $alive = true; break; }
            if ($alive) return false;
            $rst = @lstat($restrictedDir);
            if (is_array($rst)) RunUserService::removeOwnedTree($restrictedDir, (int)$rst['uid']);
            if (file_exists($restrictedDir)) return false;
        }
        if (!is_dir($dir) || is_link($dir)) return !file_exists($dir);
        $serverAlive ??= static fn(string $sock): bool => self::runTmuxForSocket($sock, ['list-sessions'], 8) !== null;
        $deadline = microtime(true) + max(0, $waitMs) / 1000;
        do {
            $alive = false;
            foreach (glob($dir . '/tmux-*/default') ?: [] as $sock) {
                if ($serverAlive($sock)) { $alive = true; break; }
            }
            if (!$alive) break;
            if (microtime(true) >= $deadline) return false;
            usleep(100000);
        } while (true);
        // Finding 12: root does not walk a folder the run user owns (the walk can be steered by a swapped link). It uses the removal
        // that never follows a link.
        $st = @lstat($dir);
        if (is_array($st) && (int)$st['uid'] !== 0) {
            return \AICliAgents\Services\RunUserService::removeOwnedTree($dir, (int)$st['uid']) && !file_exists($dir);
        }
        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($it as $f) {
            $path = $f->getPathname();
            if ($f->isDir() && !$f->isLink()) @rmdir($path); else @unlink($path);
        }
        @rmdir($dir);
        return !file_exists($dir);
    }

    /**
     * The tmux command prefix root may use for a socket. Root never runs a tmux client against a socket the run user can write: a
     * fake server there can order the client to start a program as root (second review, finding 1). For such a socket the client
     * runs AS the run user inside the view of the workspace (RunUserService::viewTmuxCommand). '' means: do not talk to it.
     */
    public static function tmuxPrefixForSocket(string $sock): string {
        if (!\AICliAgents\Services\RunUserService::socketIsRunUserControlled($sock)) return 'tmux -S ' . escapeshellarg($sock);
        return '';
    }

    /** Build a direct argv for a bounded client. A restricted socket uses its own PID, mount and network spaces. */
    public static function tmuxArgvForSocket(string $sock, array $args, int $deadlineSeconds = 8): ?array
    {
        if (RunUserService::socketIsRunUserControlled($sock)) {
            $id = self::workspaceIdForSocket($sock);
            return $id === '' ? null : RunUserService::restrictedTmuxArgv($id, $args, $deadlineSeconds);
        }
        return array_merge(['tmux'], $sock !== '' ? ['-S', $sock] : [], array_values(array_map('strval', $args)));
    }

    /** Run one direct tmux argv and enforce a deadline for root and restricted sockets. */
    public static function runTmuxForSocket(string $sock, array $args, int $deadlineSeconds = 8): ?string
    {
        if (defined('AICLI_TEST_TMP') && is_callable(self::$tmuxCommandRunnerForTests)) {
            return call_user_func(self::$tmuxCommandRunnerForTests, $sock, array_values(array_map('strval', $args)), $deadlineSeconds);
        }
        $argv = self::tmuxArgvForSocket($sock, $args, $deadlineSeconds);
        return $argv === null ? null : RunUserService::runChild($argv, $deadlineSeconds);
    }

    /** Workspace id encoded in a per-session tmux socket path. */
    private static function workspaceIdForSocket(string $sock): string
    {
        return preg_match('#/s-([A-Za-z0-9_-]+)/#', $sock, $m) === 1 ? $m[1] : '';
    }

    /**
     * Every tmux server socket the plugin can talk to, newest layout first.
     *
     * Two layouts coexist during migration:
     *   - per-session (Bug #141): <root>/s-<sid>/tmux-<uid>/default
     *   - legacy shared:          <root>/tmux-<uid>/default
     * Sessions launched before the upgrade keep running on the legacy socket,
     * so discovery must cover both or a live workspace becomes unreachable.
     *
     * @return array<int,string>
     */
    public static function tmuxSocketPaths(?string $root = null): array {
        $root ??= self::tmuxRoot();
        $socks = [];
        foreach (glob($root . '/s-*/tmux-*', GLOB_ONLYDIR) ?: [] as $dir) {
            if (file_exists($dir . '/default')) $socks[] = $dir . '/default';
        }
        foreach (glob($root . '/tmux-*', GLOB_ONLYDIR) ?: [] as $dir) {
            if (file_exists($dir . '/default')) $socks[] = $dir . '/default';
        }
        // #929: a restricted workspace keeps its sockets in the root-only parent <state>/run-tmux (a sibling of the tmux root). Root
        // finds them there, and never talks to them directly: the client runs inside the view (socketIsRunUserControlled).
        $restricted = self::restrictedTmuxRoot($root);
        if ($restricted !== '') {
            foreach (glob($restricted . '/s-*/tmux-*', GLOB_ONLYDIR) ?: [] as $dir) {
                if (file_exists($dir . '/default')) $socks[] = $dir . '/default';
            }
        }
        return $socks;
    }

    /** The root-only parent of the sockets of restricted workspaces that belongs to a tmux root, or '' when the root is not the tmux folder. */
    public static function restrictedTmuxRoot(?string $root = null): string {
        $root = rtrim($root ?? self::tmuxRoot(), '/');
        if ($root === self::tmuxRoot()) return RunUserService::runTmuxRoot();
        return basename($root) === 'tmux' ? dirname($root) . '/run-tmux' : '';
    }

    /**
     * Forgejo #315: every RUNNING agent session, read from tmux — the source of
     * truth for "a session of agent X is running".
     *
     * The ttyd socket /var/run/aicliterm-<id>.sock only says that a browser
     * terminal is attached. The terminal page mounts a terminal only for the
     * workspaces opened in that browser, and a ttyd can be gone after a restart
     * while tmux (and the agent in it) keeps running. So a ttyd scan can count
     * zero sessions for an agent that is in use.
     *
     * Cost, per call: one glob, one in-process connect() per socket file (a dead
     * server's socket file refuses at once, with no process spawn), and ONE
     * shell spawn that runs `tmux ls` on the live servers only. No spawn at all
     * when no server is live.
     *
     * @return array<int,array{id:string,agentId:string,name:string,sock:string,created:int,path:string}>
     *         One row per aicli-agent-<agentId>-<id> session, in socket order.
     */
    public static function listAgentTmuxSessions(): array {
        $raw = is_callable(self::$tmuxSessionListProbe)
            ? (array) call_user_func(self::$tmuxSessionListProbe)
            : self::rawAgentTmuxSessions();
        $out = [];
        $seen = [];
        foreach ($raw as $row) {
            if (!is_array($row)) continue;
            $name = trim((string)($row['name'] ?? ''));
            $sock = (string)($row['sock'] ?? '');
            [$id, $agentId] = self::parseAgentSessionName($name, $sock);
            if ($id === '' || $agentId === '' || isset($seen[$id])) continue;
            $seen[$id] = true;
            $out[] = [
                'id'      => $id,
                'agentId' => $agentId,
                'name'    => $name,
                'sock'    => $sock,
                'created' => (int)($row['created'] ?? 0),
                'path'    => (string)($row['path'] ?? ''),
            ];
        }
        return $out;
    }

    /**
     * Split a tmux session name `aicli-agent-<agentId>-<id>` into [id, agentId].
     *
     * Agent ids contain dashes (claude-code), so the split point is the session
     * id. On the per-session layout (<root>/s-<id>/tmux-<uid>/default) the id is
     * the socket directory name, which is exact. On the legacy shared socket the
     * id is the last dash-delimited token (the plugin mints ids with no dash).
     *
     * @return array{0:string,1:string} ['', ''] when the name is not an agent session.
     */
    public static function parseAgentSessionName(string $name, string $sock = ''): array {
        $prefix = 'aicli-agent-';
        if (strncmp($name, $prefix, strlen($prefix)) !== 0) return ['', ''];
        $rest = substr($name, strlen($prefix));
        $id = '';
        if ($sock !== '' && preg_match('#/s-([A-Za-z0-9_-]+)/tmux-[^/]+/default$#', $sock, $m)) {
            $id = $m[1];
            $suffix = '-' . $id;
            if (strlen($rest) <= strlen($suffix) || substr($rest, -strlen($suffix)) !== $suffix) {
                return ['', ''];
            }
        } else {
            $dash = strrpos($rest, '-');
            if ($dash === false) return ['', ''];
            $id = substr($rest, $dash + 1);
        }
        if ($id === '' || !preg_match('/^[A-Za-z0-9_-]+$/D', $id)) return ['', ''];
        $agentId = substr($rest, 0, -(strlen($id) + 1));
        if ($agentId === '') return ['', ''];
        return [$id, $agentId];
    }

    /**
     * The live half of listAgentTmuxSessions(): raw {name, sock, created, path}
     * rows from every plugin tmux server that answers.
     *
     * @return array<int,array{name:string,sock:string,created:int,path:string}>
     */
    private static function rawAgentTmuxSessions(): array {
        $live = [];
        foreach (self::tmuxSocketPaths() as $sock) {
            // A socket file outlives its server (e2e runs leave dozens). connect()
            // refuses at once on a dead one, so only live servers cost a tmux call.
            // #1202: only a refused or missing socket is dead; a connect that times out under load is busy (tmux is asked).
            $st = self::socketState($sock);
            if ($st === 'none') continue;
            $live[$sock] = $st;
        }
        if ($live === []) return [];

        $rows = [];
        foreach ($live as $sock => $st) {
            $raw = self::runTmuxForSocket($sock, ['list-sessions', '-F', '#{session_name}|#{session_created}|#{session_path}'], self::askDeadline($st));
            if (!is_string($raw)) continue;
            foreach (explode("\n", $raw) as $line) {
                if (strncmp($line, 'aicli-agent-', 12) !== 0) continue;
                $parts = explode('|', $line, 3);
                $rows[] = ['name' => $parts[0], 'sock' => $sock, 'created' => (int)($parts[1] ?? 0), 'path' => (string)($parts[2] ?? '')];
            }
        }
        return $rows;
    }

    /**
     * Bug #141 guard: is this pid a tmux SERVER?
     *
     * A tmux server must never be signalled by a workspace close. Sessions are
     * torn down with `kill-session`; killing the server itself is never
     * required and, on the legacy shared socket, drops every other workspace.
     * The server keeps its original `tmux …` argv and is reparented to init
     * once it daemonises, which is what we match on.
     */
    public static function isTmuxServerProcess(int $pid): bool {
        if (is_callable(self::$tmuxServerProbe)) {
            return (bool) call_user_func(self::$tmuxServerProbe, $pid);
        }
        $procRoot = RunUserService::procRoot();
        $cmdline = @file_get_contents("$procRoot/$pid/cmdline");
        if (!is_string($cmdline) || $cmdline === '') return false;
        $argv0 = strtok($cmdline, "\0");
        if (!is_string($argv0) || basename($argv0) !== 'tmux') return false;
        // Only the daemonised server survives reparented to init; a transient
        // client still owned by its caller is safe (and pointless) to signal.
        $stat = @file_get_contents("$procRoot/$pid/stat");
        if (!is_string($stat) || $stat === '') return true; // argv says tmux — stay safe
        $tail = substr($stat, (int) strrpos($stat, ')'));
        $fields = preg_split('/\s+/', trim($tail));
        if (!isset($fields[2])) return false;
        $ppid = (int) $fields[2];
        if ($ppid === 1) return true;
        // #1202: seen from the host, the tmux server of a view with its own process space has the init script of that space as its
        // parent (host pid), not pid 1. It is still a daemonised server and the #141 guard must protect it.
        if ($ppid > 1) {
            $parent = @file_get_contents("$procRoot/$ppid/cmdline");
            if (is_string($parent) && strpos($parent, 'aicli-view-init.sh') !== false) return true;
        }
        return false;
    }

    /** Exact NUL-delimited environment match; never a command-line substring match. */
    public static function environmentBelongsToSession(string $environment, string $sessionId): bool
    {
        $safeId = preg_replace('/[^a-zA-Z0-9_-]/', '', $sessionId);
        if ($safeId === '') return false;
        return strpos("\0" . $environment . "\0", "\0AICLI_SESSION_ID={$safeId}\0") !== false;
    }

    /**
     * Reap every remaining process that inherited this workspace's exact session
     * environment. Agent extensions can detach a child from tmux, in which case
     * killing the pane or matching argv alone leaves it reparented to PID 1.
     *
     * The narrow environment key is injected only by TerminalService for a
     * workspace process tree. This is therefore safe for normal close, unlike a
     * broad agent-name or workspace-path pkill.
     *
     * @return array<int,int> PIDs signalled (unique, in discovery order).
     */
    /** @var array<int,bool> pids already reported as spared system services (one log line each per request). */
    private static array $sparedServices = [];

    /** @var (callable():array<int,array{pid:int,argv:array<int,string>}>)|null #905 test seam: the process list behind opencode2ServePids(). */
    public static $processArgvProbe = null;

    /**
     * #905: the pids of OpenCode 2 background services. OpenCode 2 starts one `serve --service`
     * process for each user when a command runs without `--standalone`. The process keeps the
     * AICLI_SESSION_ID of the shell that started it (maybe a parent workspace), so the
     * environment reap in terminateSessionDescendants() does not find it for the workspace
     * that closed. A match is exact: argv[0] is the OpenCode 2 binary (package folder
     * `@opencode/cli`) and one argument is `serve`. Never a substring match on the command line.
     *
     * @return array<int,int>
     */
    public static function opencode2ServePids(): array {
        $rows = [];
        if (is_callable(self::$processArgvProbe)) {
            $rows = (array) call_user_func(self::$processArgvProbe);
        } else {
            foreach (glob('/proc/[0-9]*/cmdline') ?: [] as $file) {
                $raw = @file_get_contents($file);
                if (!is_string($raw) || strpos($raw, '@opencode/cli') === false) continue;
                $rows[] = ['pid' => (int)basename(dirname($file)), 'argv' => explode("\0", rtrim($raw, "\0"))];
            }
        }
        $pids = [];
        foreach ($rows as $row) {
            $argv = $row['argv'] ?? [];
            $pid = (int)($row['pid'] ?? 0);
            if ($pid <= 1 || $pid === getmypid() || !is_array($argv) || $argv === []) continue;
            if (strpos((string)$argv[0], '/@opencode/cli/bin/opencode.exe') === false) continue;
            if (!in_array('serve', array_slice($argv, 1), true)) continue;
            $pids[] = $pid;
        }
        return $pids;
    }

    /**
     * #905: after an OpenCode 2 workspace closes, stop the shared OpenCode 2 background
     * service when no other OpenCode 2 workspace is running. The service is one process for
     * all workspaces of a user, so it stays while another OpenCode 2 workspace is live and
     * stops when the last one closes. Returns the pids signalled (empty when kept).
     *
     * @return array<int,int>
     */
    public static function stopUnusedOpencode2Service(string $closingSessionId, int $graceMilliseconds = 2000): array {
        $closing = preg_replace('/[^a-zA-Z0-9_-]/', '', $closingSessionId);
        foreach (self::listAgentTmuxSessions() as $s) {
            if ($s['agentId'] === 'opencode2' && $s['id'] !== $closing) return [];
        }
        $pids = self::opencode2ServePids();
        if ($pids === []) return [];
        self::terminatePidListWithGrace($pids, $graceMilliseconds);
        return $pids;
    }

    /** Send TERM to a group, wait for the full grace period, then kill only survivors. */
    private static function terminatePidListWithGrace(array $rawPids, int $graceMilliseconds): void
    {
        $pids = [];
        foreach ($rawPids as $rawPid) {
            $pid = trim((string)$rawPid);
            if (ctype_digit($pid) && (int)$pid > 1) $pids[(int)$pid] = true;
        }
        if ($pids === []) return;
        $signal = static function (int $pid, int $signal): void {
            if (is_callable(self::$sessionSignalProbe)) {
                call_user_func(self::$sessionSignalProbe, $pid, $signal);
            } elseif (function_exists('posix_kill')) {
                @posix_kill($pid, $signal);
            } else {
                @shell_exec('kill -' . (int)$signal . ' ' . (int)$pid . ' 2>/dev/null');
            }
        };
        $alive = static function (int $pid): bool {
            if (function_exists('posix_kill')) return @posix_kill($pid, 0);
            $out = []; $status = 0;
            @exec('kill -0 ' . (int)$pid . ' 2>/dev/null', $out, $status);
            return $status === 0;
        };
        foreach (array_keys($pids) as $pid) $signal((int)$pid, defined('SIGTERM') ? SIGTERM : 15);
        $deadline = microtime(true) + max(0, $graceMilliseconds) / 1000;
        do {
            $remaining = array_filter(array_keys($pids), static fn(int $pid): bool => $alive($pid));
            if ($remaining === [] || microtime(true) >= $deadline) break;
            usleep(100000);
        } while (true);
        foreach (array_keys($pids) as $pid) {
            if ($alive((int)$pid)) $signal((int)$pid, defined('SIGKILL') ? SIGKILL : 9);
        }
    }

    public static function terminateSessionDescendants(string $sessionId, int $graceMilliseconds = 250): array
    {
        $safeId = preg_replace('/[^a-zA-Z0-9_-]/', '', $sessionId);
        if ($safeId === '') return [];
        $discover = static function () use ($safeId): array {
            if (is_callable(self::$sessionPidProbe)) {
                return array_values(array_filter(call_user_func(self::$sessionPidProbe, $safeId), 'is_int'));
            }
            $pids = [];
            foreach (glob('/proc/[0-9]*/environ') ?: [] as $file) {
                $pid = (int)basename(dirname($file));
                if ($pid <= 1 || $pid === getmypid()) continue;
                $environment = @file_get_contents($file);
                if (is_string($environment) && self::environmentBelongsToSession($environment, $safeId)) {
                    $pids[] = $pid;
                }
            }
            return $pids;
        };
        $signal = static function (int $pid, int $signal): bool {
            if (is_callable(self::$sessionSignalProbe)) {
                return (bool)call_user_func(self::$sessionSignalProbe, $pid, $signal);
            }
            return function_exists('posix_kill') ? @posix_kill($pid, $signal) : @shell_exec('kill -' . (int)$signal . ' ' . (int)$pid . ' 2>/dev/null') === null;
        };

        // Bug #141: never signal a tmux SERVER, even when its environment
        // matches. On the legacy shared socket the server carries the
        // AICLI_SESSION_ID of whichever session forked it, so signalling it
        // took down every OTHER workspace too. The session's own pane is
        // already gone by here (kill-session), so skipping the server costs
        // nothing and removes the cross-workspace blast radius.
        // A second, wider leak from the same shared server: every sibling
        // session's `aicli-run-<sid>.sh` (and its agent) also inherited this
        // id, so the env match alone killed live sibling workspaces too. Trust
        // launch identity over the inherited variable — when a process's
        // ancestry names a DIFFERENT session's run script, it is not ours.
        $victims = static function () use ($discover, $safeId): array {
            return array_values(array_filter(
                $discover(),
                static function (int $pid) use ($safeId): bool {
                    if (self::isTmuxServerProcess($pid)) return false;
                    // A daemon an agent started (the host syslog daemon, a docker
                    // helper) is not ours to stop: leave it, and say so once.
                    $service = self::systemServiceExe($pid);
                    if ($service !== null) {
                        if (empty(self::$sparedServices[$pid])) {
                            self::$sparedServices[$pid] = true;
                            LogService::log("terminateSessionDescendants: left alone pid $pid ($service) — a system service that inherited the workspace environment of $safeId, not an agent child", LogService::LOG_WARN, "ProcessManager");
                        }
                        return false;
                    }
                    $owner = self::resolveOwningSessionId($pid);
                    return $owner === null || $owner === $safeId;
                }
            ));
        };

        $seen = [];
        foreach ($victims() as $pid) {
            $seen[$pid] = true;
            $signal($pid, defined('SIGTERM') ? SIGTERM : 15);
        }
        // Give cooperative agent/plugin children time to flush. Re-discover on
        // every pass so an exiting child is not sent SIGKILL after it is gone.
        $deadline = microtime(true) + max(0, $graceMilliseconds) / 1000;
        do {
            $alive = $victims();
            if ($alive === [] || microtime(true) >= $deadline) break;
            usleep(100000);
        } while (true);
        $alive = $victims();
        foreach ($alive as $pid) {
            $seen[$pid] = true;
            $signal($pid, defined('SIGKILL') ? SIGKILL : 9);
        }
        return array_map('intval', array_keys($seen));
    }

    /**
     * R-B2: true when a LIVE detached tmux session exists for this session id on
     * any of the plugin's per-uid tmux sockets. This is the browser-independent
     * liveness signal: the agent runs inside this detached session whether or not
     * a ttyd/browser is attached. Sessions are named aicli-agent-<agentId>-<sid>;
     * findTmuxSessionForId already matches the trailing -<sid> across every
     * per-uid socket (PHP runs as root; non-root agent sessions live in
     * tmux-<other-uid>/default), so we reuse it.
     *
     * @phpstan-impure Live tmux probe — result changes as sessions start/stop.
     */
    public static function hasLiveTmuxSession(string $id): bool {
        $safeId = preg_replace('/[^a-zA-Z0-9_-]/', '', $id);
        if ($safeId === '') return false;
        if (is_callable(self::$tmuxLivenessProbe)) {
            return (bool) call_user_func(self::$tmuxLivenessProbe, $safeId);
        }
        [$sessName] = self::findTmuxSessionForId($safeId);
        return $sessName !== '';
    }

    /**
     * CRITICAL-1 (zombie-session leak): a tmux session merely EXISTING is not
     * proof the agent is alive. When the agent dies, aicli-shell.sh's run-loop
     * parks FOREVER on a `read`, so the tmux session survives with the pane sitting
     * on the bare run-loop shell. The old hasLiveTmuxSession()-only test then
     * reported such a zombie as "running"/"keep" forever — never reaped, blocking
     * relaunch.
     *
     * This is the real liveness signal: the detached session exists AND its pane
     * has a LIVE AGENT (the pane's foreground command is the agent, not the parked
     * shell, OR the pane process has an agent child). The 'terminal' agent is
     * excluded — its pane IS a shell by design, so a shell pane is alive for it.
     *
     * @phpstan-impure Live tmux/pane probe.
     */
    public static function tmuxSessionHasLiveAgent(string $id): bool {
        $safeId = preg_replace('/[^a-zA-Z0-9_-]/', '', $id);
        if ($safeId === '') return false;
        // #1002: ONE lookup answers both "does a session exist" and "which one". The old code asked
        // twice (two `tmux list-sessions`). A test probe still decides existence when it is set.
        $probed = is_callable(self::$tmuxLivenessProbe);
        if ($probed && !self::hasLiveTmuxSession($safeId)) return false;

        [$sessName, $sock, $tmuxBin] = self::findTmuxSessionForId($safeId);
        if (!$probed && $sessName === '') return false;
        if ($sessName === '') {
            // Test seam path (tmuxLivenessProbe forced true with no real session):
            // fall back to the pane probe with the synthetic name so injected
            // probes still drive the decision deterministically.
            $sessName = "aicli-agent-$safeId";
        }

        // The 'terminal' agent's pane is a login shell on purpose — a shell pane
        // IS the live agent. Session name is aicli-agent-<agentId>-<sid>; detect
        // the terminal agent from the name prefix.
        if (self::isTerminalAgentSession($sessName)) {
            return true;
        }

        return self::paneHasLiveAgent($sessName, $tmuxBin, $safeId, $sock);
    }

    /**
     * True when the session name belongs to the raw 'terminal' agent
     * (aicli-agent-terminal-<sid>), whose pane is legitimately a bare shell.
     */
    public static function isTerminalAgentSession(string $sessName): bool {
        return (bool) preg_match('/^aicli-agent-terminal-/', $sessName);
    }

    /**
     * Probe the detached pane: does it host a LIVE AGENT, or is it PARKED on the
     * run-loop shell (agent dead)?
     *
     * Signal (robust against the brief agent-restart window):
     *   - tmux reports the pane pid + foreground command + dead flag.
     *   - ALIVE if the pane's foreground command is NOT a bare shell
     *     (it's the agent binary, node, or the `bash -c "<agent>"` wrapper that is
     *     mid-exec), OR the pane pid has at least one child process (the agent /
     *     its subtree). Either means an agent is on the pane.
     *   - PARKED (agent dead) only when the pane command IS a bare shell AND the
     *     pane pid has no children — exactly the run-loop blocked on `read`.
     *   - pane_dead=1 (the command exited and remain-on-exit kept the pane) is
     *     unambiguously dead.
     *
     * @phpstan-impure
     */
    public static function paneHasLiveAgent(string $sessName, string $tmuxBin = 'tmux', string $workspaceId = '', string $sock = ''): bool {
        if (is_callable(self::$paneLivenessProbe)) {
            return (bool) call_user_func(self::$paneLivenessProbe, $sessName, $tmuxBin);
        }
        $format = '#{pane_pid} #{pane_dead} #{pane_current_command}';
        $snapLine = $sock !== '' ? self::snapshotPaneLine($sock, $sessName) : null;
        $raw = $snapLine ?? self::runTmuxForSocket($sock, ['list-panes', '-t', '=' . $sessName, '-F', $format], 8);
        $out = trim((string)$raw);
        if (strpos($out, "\n") !== false) $out = strstr($out, "\n", true) ?: '';
        if ($out === '') {
            // Could not read the pane (session vanished mid-probe). Treat as not
            // alive — the session-existence gate already ran; a race here favours
            // re-launch over a phantom keep.
            return false;
        }
        $parts = preg_split('/\s+/', $out, 3);
        $panePid = isset($parts[0]) ? (int) $parts[0] : 0;
        $paneDead = isset($parts[1]) ? (int) $parts[1] : 0;
        $paneCmd = $parts[2] ?? '';

        if ($paneDead === 1) {
            return false;
        }

        // The foreground command says what is on the pane without any pid: it is not a bare shell, so an agent (or its
        // bash -c wrapper mid-exec) is there. #1130: the pid is needed only for the bare-shell case below.
        if ($paneCmd !== '' && !self::isBareShellCommand($paneCmd)) {
            return true;
        }

        // Bare shell on the pane: alive only if it has a live child (the agent / its subtree). The parked run-loop blocked
        // on `read` has none. A pane pid is a pid of the tmux server's PID space. Every caller names the workspace; when one
        // does not, the workspace id comes from the session name. localPidForPane() never falls back to the raw pid.
        if ($workspaceId === '') $workspaceId = self::parseAgentSessionName($sessName, $sock)[0];
        if ($workspaceId === '') return false;
        $restricted = RunUserService::isMarkedRestricted($workspaceId);
        $hostPid = self::localPidForPane($workspaceId, $panePid) ?? 0;
        if ($hostPid < 1) {
            // A pid that cannot be translated is "cannot tell", not "gone": calling a live agent dead would relaunch it (#1130).
            // A restricted run keeps its old answer (its namespace file is the only source and it is trusted).
            return !$restricted;
        }
        if ($restricted) return RunUserService::hostChildrenOfRunUserProcess($hostPid) !== [];
        return self::childPidsOf($hostPid, RunUserService::procRoot()) !== [];   // #935: the 6.18 kernel has no children file
    }

    /**
     * #1130 (HELPER_SECRET_GUARD.md I5): the ONE place that turns a pid that tmux reports (`pane_pid`, the server `pid`) into a
     * pid that this caller may use with /proc or a signal. Every use of a tmux pid goes through here (a source guard pins it).
     * A tmux server inside a private PID space reports pids of that space, and a small number such as 5 is a different process
     * in each space, so a raw pid is never used on a guess.
     *
     *  - The caller runs INSIDE a view (its /proc/1 is the view init script): only the caller's own workspace
     *    (AICLI_SESSION_ID) has pids that mean something here, and they are used as they are. Any other workspace gives null.
     *  - A restricted run: the translation of RunUserService (the NSpid line of the process, the run user's namespace file).
     *  - Otherwise the PID space is read from the tmux SERVER itself: its listening socket (/proc/net/unix) gives its host pid, and
     *    /proc/<pid>/ns/pid its namespace. The same namespace as the host: the pid as it is. Another one: the host process whose
     *    namespace inode is that one and whose last NSpid level is $panePid. The pid file of the view is only a hint, used when the
     *    server cannot be found.
     *  - No server found and no pid file: a workspace with a view (its mount-space file exists) gives null; any other keeps the pid.
     * Null means "not found": the caller treats the process as gone or unknown. It never falls back to the raw pid of a view.
     */
    public static function localPidForPane(string $workspaceId, int $panePid): ?int {
        if ($panePid < 1) return null;
        $safe = preg_replace('/[^a-zA-Z0-9_-]/', '', $workspaceId);
        if ($safe === '' || $safe !== $workspaceId) return null;
        $proc = RunUserService::procRoot();
        if (self::runsInsideView($proc)) {
            $own = (string)(getenv('AICLI_SESSION_ID') ?: '');
            return ($own !== '' && $own === $safe) ? $panePid : null;
        }
        if (RunUserService::isMarkedRestricted($safe)) return RunUserService::hostPidForRunUserNamespacePid($safe, $panePid);
        $serverNs = self::tmuxServerPidNsInode($safe, $proc);
        if ($serverNs !== null) {
            $hostNs = @stat($proc . '/1/ns/pid');
            if (is_array($hostNs) && (int)$hostNs['ino'] === $serverNs) return $panePid;
            return self::hostPidInNamespaceInode($serverNs, $panePid, null, $proc);
        }
        // The server could not be found: the pid file of the view is a hint.
        $viewPid = ShfsView::pidNsFile($safe);
        if ($viewPid !== '' && is_file($viewPid) && !is_link($viewPid)) return self::hostPidInPidNamespace($viewPid, $panePid, null, $proc);
        $viewMount = ShfsView::nsFile($safe);
        if ($viewMount !== '' && (is_file($viewMount) || is_link($viewMount))) return null;
        return $panePid;
    }

    /** @var callable|null test seam (PHPUnit only): fn(string $workspaceId): ?int, the PID-namespace inode of the tmux server */
    public static $tmuxServerNsForTests = null;
    /** @var array<string,array{t:float,ino:?int}> */
    private static array $serverNsCache = [];

    /**
     * #1130: the PID-namespace inode of the tmux server of a workspace, read from the kernel and not from a file that the
     * workspace can reach: the listening socket `<state>/tmux/s-<id>/tmux-<uid>/default` (/proc/net/unix) -> the process that
     * holds that socket -> /proc/<pid>/ns/pid. Null when no server is found.
     */
    public static function tmuxServerPidNsInode(string $id, string $proc = '/proc'): ?int {
        if (defined('AICLI_TEST_TMP') && is_callable(self::$tmuxServerNsForTests)) return (self::$tmuxServerNsForTests)($id);
        $key = $proc . '|' . $id;
        $ttl = defined('AICLI_TEST_TMP') ? (self::$nsPidCacheTtlForTests ?? 0.0) : self::NS_PID_CACHE_SECONDS;
        $hit = self::$serverNsCache[$key] ?? null;
        if ($hit !== null && microtime(true) - $hit['t'] <= $ttl) return $hit['ino'];
        $ino = null;
        foreach (glob(self::tmuxRoot() . '/s-' . $id . '/tmux-*/default') ?: [] as $sock) {
            $inode = null;
            foreach (@file($proc . '/net/unix', FILE_IGNORE_NEW_LINES) ?: [] as $line) {
                // Num RefCount Protocol Flags Type St Inode Path
                $f = preg_split('/\s+/', trim($line));
                if (count($f) >= 8 && $f[7] === $sock && (hexdec($f[3]) & 0x10000) !== 0) { $inode = $f[6]; break; }
            }
            if ($inode === null) continue;
            foreach (@scandir($proc) ?: [] as $pid) {
                if (!ctype_digit($pid)) continue;
                $comm = @file_get_contents($proc . '/' . $pid . '/comm');
                if (!is_string($comm) || strncmp(trim($comm), 'tmux', 4) !== 0) continue;
                foreach (@scandir($proc . '/' . $pid . '/fd') ?: [] as $fd) {
                    if ($fd === '.' || $fd === '..') continue;
                    if (@readlink($proc . '/' . $pid . '/fd/' . $fd) !== 'socket:[' . $inode . ']') continue;
                    $st = @stat($proc . '/' . $pid . '/ns/pid');
                    if (is_array($st)) { $ino = (int)$st['ino']; break 3; }
                }
            }
        }
        if (count(self::$serverNsCache) > 64) self::$serverNsCache = [];
        self::$serverNsCache[$key] = ['t' => microtime(true), 'ino' => $ino];
        return $ino;
    }

    /**
     * #1130: is the workspace running, as far as THIS caller can tell? Inside a hidden view the caller sees only its own processes,
     * so for any other workspace the answer is null ("unknown"), never false. A caller must treat null as "do not start it".
     */
    public static function isRunningFromHere(string $id): ?bool {
        $safe = preg_replace('/[^a-zA-Z0-9_-]/', '', $id);
        if (self::runsInsideView(RunUserService::procRoot())) {
            $own = '';
            try { $own = CallerIdentity::attributedId(); } catch (\Throwable $e) { /* not known: not own */ }
            if ($own === '' || $own !== $safe) return null;
        }
        return self::isRunning($safe);
    }

    /** True when this process runs inside the private process space of a hidden view: its PID 1 is the view init script. */
    public static function runsInsideView(string $procRoot = '/proc'): bool {
        $cmd = @file_get_contents($procRoot . '/1/cmdline');
        return is_string($cmd) && strpos($cmd, 'aicli-view-init.sh') !== false;
    }

    /**
     * The host pid of the live process that has the pid $namespacePid inside the PID namespace that $nsFile pins (the file
     * that `unshare --pid=<file>` bound). See hostPidInNamespaceInode().
     */
    public static function hostPidInPidNamespace(string $nsFile, int $namespacePid, ?int $uid = null, string $procRoot = '/proc'): ?int {
        if ($namespacePid < 1) return null;
        $wantedNs = @stat($nsFile);
        if (!is_file($nsFile) || !is_array($wantedNs) || !isset($wantedNs['ino'])) return null;
        return self::hostPidInNamespaceInode((int)$wantedNs['ino'], $namespacePid, $uid, $procRoot);
    }

    /** @var array<string,array{t:float,map:array<int,int>}> #1130: namespace pid -> host pid, by namespace inode */
    private static array $nsPidCache = [];
    /** Test seams (PHPUnit only): the cache time, and how many scans of /proc were made. */
    public static ?float $nsPidCacheTtlForTests = null;
    public static int $nsPidScans = 0;
    public static function flushNsPidCache(): void { self::$nsPidCache = []; self::$serverNsCache = []; }
    /** Seconds that a namespace pid map is kept (the pids of a view change slowly; each answer is checked again). */
    private const NS_PID_CACHE_SECONDS = 2.0;

    /**
     * The host pid of the live process that has the pid $namespacePid inside the PID namespace with the inode $wantedIno. The
     * kernel lists one pid for each level in the `NSpid:` line (tab separated, the host first); the last level is the pid inside
     * the namespace. A zombie is skipped. With $uid, only a process whose real, effective, saved and file-system user id is $uid
     * counts (the restricted run). Null when none matches.
     */
    public static function hostPidInNamespaceInode(int $wantedIno, int $namespacePid, ?int $uid = null, string $procRoot = '/proc'): ?int {
        if ($namespacePid < 1 || $wantedIno < 1) return null;
        $stillThere = static function (int $pid) use ($procRoot, $wantedIno): bool {
            $st = @stat($procRoot . '/' . $pid . '/ns/pid');
            return is_array($st) && (int)$st['ino'] === $wantedIno;
        };
        if ($uid === null) {
            // #1130: the pids of one namespace are read from /proc once for a short time, not once for each pane and poll.
            $key = $procRoot . '|' . $wantedIno;
            $ttl = defined('AICLI_TEST_TMP') ? (self::$nsPidCacheTtlForTests ?? 0.0) : self::NS_PID_CACHE_SECONDS;
            $fresh = false;
            for ($pass = 0; $pass < 2; $pass++) {
                $hit = self::$nsPidCache[$key] ?? null;
                if ($hit === null || microtime(true) - $hit['t'] > $ttl) {
                    $map = [];
                    self::$nsPidScans++;
                    foreach (@scandir($procRoot) ?: [] as $name) {
                        if (!ctype_digit($name)) continue;
                        $status = @file_get_contents($procRoot . '/' . $name . '/status');
                        if (!is_string($status) || preg_match('/^State:\s+Z/m', $status) === 1) continue;
                        if (preg_match('/^NSpid:[\t ]+([0-9][0-9\t ]*)$/m', $status, $ns) !== 1) continue;
                        $pids = preg_split('/\s+/', trim($ns[1])) ?: [];
                        if (!$stillThere((int)$name)) continue;
                        $map[(int)end($pids)] ??= (int)$name;
                    }
                    if (count(self::$nsPidCache) > 64) self::$nsPidCache = [];
                    $hit = self::$nsPidCache[$key] = ['t' => microtime(true), 'map' => $map];
                    $fresh = true;
                }
                $found = $hit['map'][$namespacePid] ?? null;
                // A cached answer is checked again: the process must still be there AND still in this namespace (the pid may be reused).
                if ($found !== null && $stillThere($found)) return $found;
                // A miss, or a stale hit: read /proc once more, unless this pass just did.
                if ($fresh) return null;
                unset(self::$nsPidCache[$key]);
            }
            return null;
        }
        foreach (@scandir($procRoot) ?: [] as $name) {
            if (!ctype_digit($name)) continue;
            $status = @file_get_contents($procRoot . '/' . $name . '/status');
            if (!is_string($status) || preg_match('/^State:\s+Z/m', $status) === 1) continue;
            if (preg_match('/^Uid:\s+(\d+)\s+(\d+)\s+(\d+)\s+(\d+)/m', $status, $u) !== 1
                || array_map('intval', array_slice($u, 1, 4)) !== [$uid, $uid, $uid, $uid]) continue;
            if (preg_match('/^NSpid:[\t ]+([0-9][0-9\t ]*)$/m', $status, $ns) !== 1) continue;
            $pids = preg_split('/\s+/', trim($ns[1])) ?: [];
            if ((int)end($pids) !== $namespacePid) continue;
            if (!$stillThere((int)$name)) continue;
            return (int)$name;
        }
        return null;
    }

    /**
     * #935: the direct child pids of one process. The kernel file
     * /proc/<pid>/task/<pid>/children exists only with CONFIG_PROC_CHILDREN,
     * and the Unraid 6.18 kernel does not have it. Without the file, every
     * process in $procRoot is read once and kept when field 4 of its stat
     * line (the parent pid) is $pid. The command name in the stat line can
     * hold spaces and ")", so the fields are read after the LAST ")".
     *
     * @return list<int>
     * @phpstan-impure
     */
    public static function childPidsOf(int $pid, string $procRoot = '/proc'): array {
        if ($pid < 1) return [];
        $raw = @file_get_contents($procRoot . '/' . $pid . '/task/' . $pid . '/children');
        if (is_string($raw)) {
            $out = [];
            foreach (preg_split('/\s+/', trim($raw), -1, PREG_SPLIT_NO_EMPTY) ?: [] as $child) {
                if (ctype_digit($child) && (int)$child > 0) $out[] = (int)$child;
            }
            return $out;
        }
        $out = [];
        foreach (@scandir($procRoot) ?: [] as $entry) {
            if (!ctype_digit($entry) || (int)$entry === $pid) continue;
            $stat = @file_get_contents($procRoot . '/' . $entry . '/stat');
            if (!is_string($stat)) continue;
            $close = strrpos($stat, ')');
            if ($close === false) continue;
            $fields = preg_split('/\s+/', trim(substr($stat, $close + 1)), -1, PREG_SPLIT_NO_EMPTY) ?: [];
            if (isset($fields[1]) && ctype_digit($fields[1]) && (int)$fields[1] === $pid) $out[] = (int)$entry;
        }
        sort($out);
        return $out;
    }

    /**
     * True for the bare interactive/run-loop shells the pane parks on when the
     * agent has exited (bash/sh/zsh/dash). The agent foreground command is never
     * one of these (it's node/claude/the agent binary basename).
     */
    private static function isBareShellCommand(string $cmd): bool {
        return in_array($cmd, ['bash', 'sh', 'zsh', 'dash', '-bash', '-sh', '-zsh'], true);
    }

    /**
     * Checks if a specific terminal session is currently running.
     *
     * R-B3: "running" now means the AGENT is up — i.e. a live detached tmux
     * session exists for this id (the browser-independent signal) OR a ttyd is
     * bound to the session's socket. A headless auto-launch/relaunch holds the
     * agent in a detached tmux session with no browser/ttyd children, so the old
     * "ttyd exists" test falsely reported failure (AutoLaunch) and let the
     * orphan-sweep reap it. Either signal alive => running.
     *
     * @param string $id The session ID.
     * @return bool True if running.
     * @phpstan-impure Live process probe — the result legitimately changes
     *                 between calls (e.g. before/after startTerminal), so
     *                 phpstan must not narrow repeated calls to one value.
     */
    public static function isRunning($id = 'default') {
        $id = preg_replace('/[^a-zA-Z0-9_-]/', '', $id);

        // R-B2/B3 + CRITICAL-1: a detached tmux session means the agent is up
        // regardless of any browser/ttyd — but ONLY if the pane actually hosts a
        // live agent. A zombie session (agent dead, run-loop parked on the shell)
        // must NOT report running, or it leaks forever and blocks relaunch.
        if (self::tmuxSessionHasLiveAgent($id)) {
            return true;
        }

        $sock = "/var/run/aicliterm-$id.sock";
        if (!file_exists($sock)) {
            return false;
        }

        // #607: use the shared probe (correct quoting, test seam); the old double-quoted
        // escapeshellarg pattern held literal quote characters and never matched.
        return self::findTtydPidForSock($sock) !== null;
    }

    /**
     * IMPORTANT-1 (startTerminal early-return regression): true only when a REAL
     * ttyd is actually bound to this session's socket. isRunning() now reports true
     * for a detached tmux session with NO ttyd (the relaunch-survival state), so
     * startTerminal must NOT early-return on isRunning — if ttyd died but tmux
     * survived, the browser has no socket and we must (re)launch ttyd against the
     * existing detached session (ensure-session is idempotent → it attaches, never
     * double-spawns the agent).
     *
     * @phpstan-impure Live ttyd probe.
     */
    public static function isTtydBound($id = 'default'): bool {
        $id = preg_replace('/[^a-zA-Z0-9_-]/', '', $id);
        $sock = "/var/run/aicliterm-$id.sock";
        if (!file_exists($sock)) {
            return false;
        }
        return self::findTtydPidForSock($sock) !== null;
    }

    /**
     * R-100: the `pgrep -f` pattern that finds the wrappers naming this session on their
     * command line. It is anchored: the id must end at a character that cannot be part of an id, or at the end of the line, so
     * "ws1" never matches "ws10". An empty id returns null (an empty id would match all).
     */
    public static function sessionArgvPattern(string $id): ?string {
        $id = (string)preg_replace('/[^a-zA-Z0-9_-]/', '', $id);
        if ($id === '') return null;
        return "AICLI_SESSION_ID=" . $id . "([^a-zA-Z0-9_-]|$)";
    }

    /**
     * Stops a terminal session and cleans up its artifacts.
     * @param string $id The session ID.
     * @param bool $killTmux Whether to also kill the associated tmux session.
     * @param string $reason WORKSPACE_LIFECYCLE_EVENTS.md `stopped` reason:
     *   graceful_close|stop|evict|upgrade. Every stop/evict/orphan-reap path
     *   funnels through this one method, so the publish lives here once
     *   rather than at every call site.
     */
    public static function stopTerminal($id = 'default', $killTmux = false, string $reason = 'stop', int $graceMilliseconds = 200) {
        $id = preg_replace('/[^a-zA-Z0-9_-]/', '', $id);
        // R-100: an id that sanitises to nothing names no session. Going on would build
        // an "AICLI_SESSION_ID=" pattern that matches every session on the host.
        if ($id === '') {
            LogService::log("stopTerminal refused: empty session id.", LogService::LOG_WARN, "ProcessManager");
            return;
        }
        LogService::log("Initiating termination sequence for session: $id...", LogService::LOG_INFO, "ProcessManager");
        
        $sock = "/var/run/aicliterm-$id.sock";
        $pidFile = "/var/run/unraid-aicliagents-$id.pid";
        
        // 1. Kill ttyd
        $pids = self::runCommandLines("pgrep -x ttyd | xargs -I {} ps -p {} -o pid=,args= | grep " . escapeshellarg($sock) . " | awk '{print $1}'");
        self::terminatePidListWithGrace($pids, $graceMilliseconds);
        
        // 2. Kill agent processes (Node)
        $escapedId = escapeshellarg((string)self::sessionArgvPattern($id));
        $nodePids = self::runCommandLines("pgrep -f $escapedId 2>/dev/null");
        self::terminatePidListWithGrace($nodePids, $graceMilliseconds);

        // #159: the pgrep -f above matches the ARGV, which only the runuser/ttyd/
        // tmux wrappers carry (they name AICLI_SESSION_ID=<id> on their command
        // line). A detached agent binary that reparented to PID 1 has a bare
        // binary path for argv, so it slips through — and this teardown is the
        // periodic orphan sweep's reaper (sweepOrphanSessions), so such a process
        // would never be reaped. terminateSessionDescendants reads the actual
        // ENVIRONMENT (/proc/<pid>/environ), reaping the reparented binary too.
        // Env-scoped => safe (it skips tmux servers and respects launch identity).
        self::terminateSessionDescendants($id, $graceMilliseconds);

        // D-319: Introduce brief delay before socket removal to allow processes to finish writes
        usleep(500000); // 0.5s

        // 3. Artifact Cleanup
        // UPGRADE_ACTIVATION_WITHOUT_CLOSED_SET.md §Event: remember which agent this
        // session ran BEFORE the runfile goes, so the close can nudge a pending
        // layer activation for it (below) instead of waiting out the retry backoff.
        $closedAgentId = trim((string)@file_get_contents("/var/run/unraid-aicliagents-$id.agentid"));
        // #1177: one helper removes the socket link (a dangling one too: file_exists() follows the link and missed it),
        // the real socket, the pid file and every id file.
        self::removeSessionRunFiles((string)$id);

        if ($killTmux) {
            // Non-root audit: iterate per-uid tmux sockets so non-root
            // sessions get killed too. findTmuxSessionForId returns plain
            // 'tmux' tmuxBin when nothing matches — falls through harmlessly.
            [$sessName, $tmuxSock, $tmuxBin] = self::findTmuxSessionForId($id);
            if ($sessName !== '') {
                self::runTmuxForSocket($tmuxSock, ['kill-session', '-t', $sessName], 8);
            }
            if (RunUserService::isMarkedRestricted($id)) {
                $workspaceRecord = SpawnService::findRecord((string)$id);
                $spawn = is_array($workspaceRecord['spawn'] ?? null) ? $workspaceRecord['spawn'] : [];
                RunUserService::releaseWorkspace($id, is_array($spawn['runUserSignIn'] ?? null));
            }
            // The session's own tmux server exits with its last session, but
            // its s-<id> socket folder stayed behind: 97 of them had piled up
            // on .4 by 2026-09-24. Remove it once no server answers there.
            self::removeDeadSessionTmuxDir((string)$id);
            // The shared Codex app-server outlives an individual TUI process. Stop it only after this workspace's
            // terminal and tmux session have ended, and verify its recorded PID/start identity before signalling.
            if (class_exists(CodexRemoteProcess::class)) {
                $remote = CodexRemoteProcess::stopWorkspace((string)$id);
                if (empty($remote['ok'])) {
                    LogService::log("Workspace Codex app-server did not stop cleanly for $id: " . (string)$remote['message'], LogService::LOG_ERROR, 'ProcessManager');
                }
            }
        }
        
        // #218: the close is over — drop the intent mark on every path that
        // ends one, not only the graceful handler, so a mark can never outlive
        // the close that set it.
        \AICliAgents\Services\TerminalService::clearClosing((string)$id);
        LogService::log("Successfully closed terminal session and purged associated runfiles for $id.", LogService::LOG_INFO, "ProcessManager");

        // WORKSPACE_LIFECYCLE_EVENTS.md: the session is actually down now —
        // announce it once, from the one place every stop/evict/orphan-reap
        // path funnels through.
        self::publishStoppedEvent($id, $reason);

        // DRAWER_RESTART_AS_NEW.md: a closed session's "fresh context" marker no
        // longer describes anything — the next launch resumes (or restart-fresh
        // re-marks it after this close). Best-effort.
        if (class_exists('\AICliAgents\Services\AgentRelayService')) {
            try { AgentRelayService::clearConversationRestart($id); } catch (\Throwable $e) { /* never break the close */ }
        }

        // Close event → immediate activation attempt (the supervisor tick's idle
        // probe and the backoff pen stay as the fallback). Best-effort, never
        // lets a nudge failure break the close.
        if ($closedAgentId !== '' && preg_match('/^[a-z0-9][a-z0-9-]{0,63}$/D', $closedAgentId)) {
            try {
                require_once __DIR__ . '/UpgradeRelaunchService.php';
                if (UpgradeRelaunchService::nudgeActivation($closedAgentId)) {
                    LogService::log("Session $id closed — nudged pending layer activation for $closedAgentId.", LogService::LOG_INFO, "ProcessManager");
                }
            } catch (\Throwable $e) {
                LogService::log("Activation nudge for $closedAgentId skipped: " . $e->getMessage(), LogService::LOG_WARN, "ProcessManager");
            }
        }

        // STORAGE_RECLAIM_NOTICE.md R4: a storage tidy-up that waits on open workspaces
        // must start the moment the last one closes, not at the next 5 s supervisor tick
        // plus the time to notice. A close with a wait marker present wakes the supervisor,
        // whose tick sees the home idle and queues the tidy-up. Best effort.
        try {
            if (self::storageReclaimWaiting()) SupervisorService::wake();
        } catch (\Throwable $e) {
            // never break the close
        }
    }

    /** True while the supervisor holds a "storage tidy-up is waiting" marker for any home. */
    public static function storageReclaimWaiting(?string $dir = null): bool
    {
        $dir = $dir ?? (SupervisorService::supervisorDir() . '/escalation');
        return (glob($dir . '/home_*.json') ?: []) !== [];
    }

    /**
     * Terminates all AI-related processes (Aggressive).
     */
    public static function evictAll() {
        self::evictAllWithSuppression(true);
    }

    /** Stop the recorded sessions without suppressing their planned relaunch. */
    public static function evictAllForStorageMigration(array $sessionIds = []): void
    {
        $sessionIds = $sessionIds !== [] ? $sessionIds : self::runningSessionIdsForStorageMigration();
        foreach (array_values(array_unique($sessionIds)) as $id) {
            $id = preg_replace('/[^A-Za-z0-9_-]/', '', (string)$id);
            if ($id === '') continue;
            self::captureFallbackBeforeKill($id);
            self::stopTerminal($id, true, 'evict', 5000);
        }
    }

    /** Return the saved workspace ids that are live before a storage conversion closes them. */
    public static function runningSessionIdsForStorageMigration(): array
    {
        if (!class_exists(ConfigService::class)) return [];
        try {
            $sessions = ConfigService::getWorkspaces()['sessions'] ?? [];
        } catch (\Throwable $e) {
            return [];
        }
        $ids = [];
        foreach ($sessions as $session) {
            if (!is_array($session)) continue;
            $id = (string)($session['id'] ?? '');
            if ($id === '' || preg_match('/^[A-Za-z0-9_-]{1,128}$/D', $id) !== 1 || !self::isRunning($id)) continue;
            $ids[] = $id;
        }
        return array_values(array_unique($ids));
    }

    /** Wait for every saved session to stop before storage files move. */
    public static function waitForSessionsStopped(array $sessionIds, int $timeoutSeconds = 30, ?callable $runningProbe = null, ?callable $wait = null): bool
    {
        $sessionIds = array_values(array_unique(array_filter(array_map(
            static fn($id): string => preg_replace('/[^A-Za-z0-9_-]/', '', (string)$id),
            $sessionIds
        ), static fn(string $id): bool => $id !== '')));
        if ($sessionIds === []) return true;
        $runningProbe = $runningProbe ?? static fn(string $id): bool => self::isRunning($id);
        $wait = $wait ?? static function (int $microseconds): void { usleep($microseconds); };
        $deadline = microtime(true) + max(0, $timeoutSeconds);
        do {
            $running = array_filter($sessionIds, static fn(string $id): bool => $runningProbe($id));
            if ($running === []) return true;
            if (microtime(true) >= $deadline) return false;
            $wait(100000);
        } while (true);
    }

    private static function evictAllWithSuppression(bool $suppressAutoLaunch) {
        LogService::log("EVICTOR: Terminating ALL AI sessions...", LogService::LOG_WARN, "ProcessManager");
        // WORKSPACE_LIFECYCLE_EVENTS.md: a global evict has no per-id capture
        // path like evictTargeted's stopTerminal loop, so read the ids about
        // to die from the registry BEFORE the raw kill, then announce each
        // as stopped once the kill has actually run. Best-effort — a
        // registry read failure must not block the evict itself.
        $ids = [];
        if (class_exists('\\AICliAgents\\Services\\ConfigService')) {
            try {
                foreach ((ConfigService::getWorkspaces()['sessions'] ?? []) as $s) {
                    if (is_array($s) && !empty($s['id'])) $ids[] = (string)$s['id'];
                }
            } catch (\Throwable $e) {
                // Best-effort — proceed with the evict even with no ids to announce.
            }
        }
        // Bug #297: this used to be a bare `pgrep -f '(ttyd|...)'`, which
        // matched (and killed) EVERY ttyd on the host, including Unraid's own
        // web terminal. evictKillPattern() matches only this plugin's own
        // ttyd/tmux processes — see EVICT_TTYD_PATTERN above.
        exec("pgrep -f '" . self::evictKillPattern() . "' | xargs kill -9 > /dev/null 2>&1");
        foreach ($ids as $id) {
            self::publishStoppedEvent($id, 'evict');
            // Fix 2026-09-12: a global evict is an operator/tool decision to
            // close everything. Auto-launch must not bring these workspaces
            // straight back on the next page load. See
            // docs/specs/2026-04-27-auto-launch-workspaces-design.md.
            if ($suppressAutoLaunch) AutoLaunchSuppression::suppress($id);
        }
    }

    /**
     * Terminates specific AI sessions by ID.
     */
    public static function evictTargeted($ids) {
        if (empty($ids)) {
            return;
        }
        $idArray = explode(',', $ids);
        foreach ($idArray as $id) {
            $id = trim($id);
            if (empty($id)) {
                continue;
            }
            // R5 (CAPTURE_RESUME_ALL_CLOSE_PATHS): harden this latent path so a
            // future caller wiring it onto a LIVE session can't lose resume.
            // Fast disk-fallback capture (discoverLatestSessionId -> saveResumeId)
            // BEFORE the destructive stopTerminal. Best-effort, never throws.
            self::captureFallbackBeforeKill($id);
            LogService::log("EVICTOR: Terminating specific session: $id", LogService::LOG_INFO, "ProcessManager");
            self::stopTerminal($id, true, 'evict');
            // Fix 2026-09-12: a targeted evict is an operator/tool decision to
            // close this workspace. Auto-launch must not bring it straight back
            // on the next page load. See
            // docs/specs/2026-04-27-auto-launch-workspaces-design.md.
            AutoLaunchSuppression::suppress($id);
        }
    }

    /**
     * WORKSPACE_LIFECYCLE_EVENTS.md: announce a workspace going down. Shared
     * by stopTerminal() (every stop/evict/orphan-reap path) and evictAll()
     * (which has no single id to hand stopTerminal). Best-effort — never
     * blocks or throws.
     */
    private static function publishStoppedEvent(string $id, string $reason): void {
        if ($id === '' || !class_exists('\\AICliAgents\\Services\\NchanService')) return;
        EventBus::publish('workspace', [], ['event' => 'stopped', 'id' => $id, 'reason' => $reason]);
    }

    /**
     * R5 helper: fast disk-fallback resume capture for ONE session id, read from
     * the session's /var/run metadata (agent id + workspace path). Used by the
     * latent hard-kill paths (evictTargeted) so resume survives even if they are
     * ever invoked on a live session. Best-effort: never throws.
     */
    public static function captureFallbackBeforeKill(string $id): void
    {
        $safeId = preg_replace('/[^a-zA-Z0-9_-]/', '', $id);
        if ($safeId === '') return;
        try {
            $agentFile   = UtilityService::getAgentIdPath($safeId);
            $workdirFile = UtilityService::getWorkDirFilePath($safeId);
            $agentId = is_file($agentFile)   ? trim((string)@file_get_contents($agentFile))   : '';
            $path    = is_file($workdirFile) ? trim((string)@file_get_contents($workdirFile)) : '';
            if ($agentId === '' || $path === '') return;
            if (!class_exists('\\AICliAgents\\Handlers\\TerminalHandler', false)) {
                require_once __DIR__ . '/../handlers/TerminalHandler.php';
            }
            $diskId = \AICliAgents\Handlers\TerminalHandler::discoverLatestSessionId($agentId, $path);
            // Disk-only (newest on disk): guarded on a shared folder (RESUME_IDENTITY_PER_WORKSPACE.md V3).
            if ($diskId !== null && $diskId !== '' && ConfigService::saveDiskFallbackResumeId($path, $agentId, $diskId, $safeId)) {
                LogService::log(
                    "captureFallbackBeforeKill: saved resume_id=$diskId for (workspace=$path, agent=$agentId) before evict (R5)",
                    LogService::LOG_INFO, "ProcessManager"
                );
            }
        } catch (\Throwable $e) {
            LogService::log(
                "captureFallbackBeforeKill: failed for session=$safeId — " . $e->getMessage(),
                LogService::LOG_WARN, "ProcessManager"
            );
        }
    }

    /**
     * Non-root audit: locate a tmux session whose name ends in '-<safeId>'
     * across every per-uid tmux socket under the plugin's TMUX_TMPDIR.
     * PHP runs as root; non-root agent sessions live in tmux-<other-uid>/
     * default and are invisible from root's default tmux client.
     *
     * Returns [sessionName, socketPath, tmuxBin]. tmuxBin is the prefix
     * to use for all subsequent tmux invocations on the resolved session
     * (e.g. 'tmux -S /tmp/.../tmux-1003/default send-keys ...'). Empty
     * values + plain 'tmux' when no session matches anywhere.
     *
     * Cost (2026-09-24): the session's OWN per-session socket is asked first,
     * and a socket whose server is gone is skipped with an in-process
     * connect() instead of a shell + tmux spawn. The orphan sweep calls this
     * three times per open browser terminal on every list_sessions_for_agent,
     * and with 8 terminals and the dead socket files e2e runs leave behind a
     * full scan cost 2-5 s per call (the Store's install dialogs wait on it).
     */
    public static function findTmuxSessionForId(string $safeId): array {
        $safeId = preg_replace('/[^a-zA-Z0-9_-]/', '', $safeId);
        if ($safeId === '') return ['', '', 'tmux'];
        if (self::$snapshot !== null) return self::findTmuxSessionInSnapshot($safeId);
        foreach (self::sessionSocketCandidates($safeId) as $sock) {
            // #1202: only a refused or missing socket is dead (the #1194 rule). A connect that times out under load (0.2 s) or meets a
            // full backlog is busy, not dead: tmux itself is asked, with its own 8 s deadline. The old check (isLiveUnixSocket) skipped a
            // busy server, so a live helper looked closed and its start ended its process space.
            $st = self::socketState($sock);
            if ($st === 'none') continue;
            $prefix = self::tmuxPrefixForSocket($sock);
            $raw = self::runTmuxForSocket($sock, ['list-sessions', '-F', '#S'], self::askDeadline($st));
            if (!is_string($raw)) continue;
            foreach (explode("\n", trim($raw)) as $name) {
                $name = trim($name, "' \t\r\n");
                if ($name !== '' && preg_match('/^aicli-agent-[A-Za-z0-9_-]+-' . preg_quote($safeId, '/') . '$/D', $name) === 1) {
                    return [$name, $sock, $prefix];
                }
            }
        }
        return ['', '', 'tmux'];
    }

    /**
     * The tmux sockets to search for session $safeId, in search order: its
     * own per-session server(s) (<root>/s-<id>/tmux-<uid>/default) first,
     * then every other socket (other per-session servers and the legacy
     * shared ones), each once.
     *
     * @return list<string>
     */
    public static function sessionSocketCandidates(string $safeId, ?string $root = null): array {
        $root ??= self::tmuxRoot();
        $safeId = preg_replace('/[^a-zA-Z0-9_-]/', '', $safeId);
        return self::orderSocketsForSession(self::tmuxSocketPaths($root), $safeId, $root);
    }

    /**
     * Pure order rule of sessionSocketCandidates(): the sockets of session $safeId first, then the rest, each once.
     *
     * @param list<string> $all
     * @return list<string>
     */
    public static function orderSocketsForSession(array $all, string $safeId, string $root): array
    {
        $safeId = preg_replace('/[^a-zA-Z0-9_-]/', '', $safeId);
        if ($safeId === '') return array_values($all);
        $ownPrefix = $root . '/s-' . $safeId . '/';
        $restrictedRoot = self::restrictedTmuxRoot($root);
        $ownRestricted = $restrictedRoot === '' ? '' : $restrictedRoot . '/s-' . $safeId . '/';
        $own = [];
        $rest = [];
        foreach ($all as $sock) {
            if (strncmp($sock, $ownPrefix, strlen($ownPrefix)) === 0 || ($ownRestricted !== '' && strncmp($sock, $ownRestricted, strlen($ownRestricted)) === 0)) $own[] = $sock;
            else $rest[] = $sock;
        }
        return array_merge($own, $rest);
    }

    /**
     * True when a server listens on the unix socket $path. A socket file
     * outlives its tmux server; connect() on it refuses at once, so a dead
     * server costs no process spawn.
     */
    public static function isLiveUnixSocket(string $path): bool {
        $c = @stream_socket_client('unix://' . $path, $errno, $errstr, 0.2);
        if ($c === false) return false;
        @fclose($c);
        return true;
    }

    /**
     * Non-root audit: kill every aicli-agent-* tmux session across every
     * per-uid tmux server. Used by stop-plugin / uninstall / boot-cleanup
     * paths that need a clean slate regardless of which user owns the
     * sessions.
     */
    public static function killAllAgentSessions(): void {
        foreach (self::tmuxSocketPaths() as $sock) {
            $raw = self::runTmuxForSocket($sock, ['list-sessions', '-F', '#S'], 8);
            if (!is_string($raw)) continue;
            foreach (explode("\n", trim($raw)) as $name) {
                if (preg_match('/^aicli-agent-[A-Za-z0-9_-]+$/D', $name) !== 1) continue;
                self::runTmuxForSocket($sock, ['kill-session', '-t', $name], 8);
            }
        }
    }

    /**
     * Bug #1067: reconcile /var/run/aicliterm-*.sock against live ttyd processes.
     * Orphan classes detected and cleaned:
     *   - no_ttyd       : sock file exists but no ttyd process for it -> unlink artefacts.
     *   - no_children   : ttyd alive but pgrep -P <pid> empty (session child exited) -> stopTerminal.
     *
     * Skips very-fresh sock files (default 30s grace) -- a ttyd that just launched
     * but hasn't been attached to yet legitimately has no children.
     *
     * Returns ['killed' => [...{id,reason}], 'kept' => [...{id,reason}]].
     */
    public static function sweepOrphanSessions(int $minAgeSeconds = 30): array {
        $killed = [];
        $kept = [];
        $socks = glob('/var/run/aicliterm-*.sock') ?: [];
        foreach ($socks as $sock) {
            if (!preg_match('/aicliterm-(.*)\.sock$/', $sock, $m)) continue;
            $id = $m[1];

            $sockAge = time() - ((int)@filemtime($sock) ?: time());
            $verdict = self::classifyOrphanSession($id, $sock, $sockAge, $minAgeSeconds);

            if ($verdict['action'] === 'keep') {
                $kept[] = $verdict['record'];
                continue;
            }

            // #617: a start or restart of this workspace holds its launch lock while its
            // pane is briefly at the run-loop prompt, which classifies as a zombie. Reap
            // only when the lock is free (never wait), and classify again under the lock.
            if (!SessionLaunchLock::acquire($id, 0.0)) {
                $kept[] = ['id' => $id, 'reason' => 'launch_in_progress'];
                continue;
            }
            try {
                $sockAge = time() - ((int)@filemtime($sock) ?: time());
                $verdict = self::classifyOrphanSession($id, $sock, $sockAge, $minAgeSeconds);
                if ($verdict['action'] === 'keep') {
                    $kept[] = $verdict['record'];
                    continue;
                }
                self::reapOrphanSession($id, $verdict);
                $killed[] = $verdict['record'];
            } finally {
                SessionLaunchLock::release($id);
            }
        }
        if (!empty($killed) || !empty($kept)) {
            LogService::log('Bug #1067 sweep: killed=' . count($killed) . ' kept=' . count($kept), LogService::LOG_INFO, 'ProcessManager');
        }
        return ['killed' => $killed, 'kept' => $kept];
    }

    /** The side effects of one orphan-sweep reap. The caller holds the session's launch lock. */
    private static function reapOrphanSession(string $id, array $verdict): void {
        {
            // action === 'reap' — perform the side effects the classification dictates.
            $reason = $verdict['record']['reason'];
            if ($reason === 'no_ttyd') {
                LogService::log("Bug #1067: sock without live ttyd (sid=$id) -- unlinking artefacts", LogService::LOG_INFO, 'ProcessManager');
                self::cleanupArtifacts($id);
                // WORKSPACE_LIFECYCLE_EVENTS.md: this unlinks the session's web
                // bridge artefacts with no relaunch pending. Best-effort — the
                // bridge is already gone by this point, so this ordinarily
                // publishes nothing (see publishBridgeEvent); it exists so a
                // future artefact ordering change still gets the announcement.
                self::publishBridgeEvent($id);
            } elseif ($reason === 'tmux_zombie') {
                // CRITICAL-1: detached tmux session whose pane is parked on the
                // dead-agent run-loop shell. stopTerminal(killTmux=true) kills the
                // zombie session + purges artefacts so relaunch is unblocked.
                LogService::log("CRITICAL-1: zombie tmux session (sid=$id) -- pane parked, agent dead -- killing session + artefacts", LogService::LOG_INFO, 'ProcessManager');
                self::stopTerminal($id, true);
            } else { // no_children
                $pid = $verdict['record']['ttyd_pid'] ?? '?';
                LogService::log("Bug #1067: orphan ttyd (pid=$pid sid=$id) has no children AND no tmux session -- terminating", LogService::LOG_INFO, 'ProcessManager');
                self::recordSessionLost($id, 'its terminal session is gone');
                self::stopTerminal($id, true);
            }
        }
    }

    /**
     * #1191: a session that disappeared while the plugin did not stop it. Log it at WARN (the default log level keeps
     * it), keep it in the exit record and publish `workspace.session_lost` once, so a person and the event ledger can
     * see when and how it ended. Best effort: the sweep must go on.
     */
    private static function recordSessionLost(string $id, string $what): void {
        try {
            if (!WorkspaceExitRecord::recordLost($id, time())) return;
            $name = ConfigService::workspaceName($id);
            $label = $name !== '' ? "$name ($id)" : $id;
            LogService::log("Workspace $label lost its agent: $what, and the plugin did not stop it.", LogService::LOG_WARN, 'ProcessManager');
            EventBus::publish('workspace', [], ['event' => 'session_lost', 'id' => $id, 'name' => $name]);
        } catch (\Throwable $e) { /* best effort */ }
    }

    /**
     * PURE decision (no side effects) for one session in the orphan sweep — the
     * TDD seam for R-B2. Returns ['action' => 'keep'|'reap', 'record' => [...]].
     * The caller performs the actual cleanup/teardown for a 'reap'.
     *
     * Decision order:
     *   1. Grace period — a freshly-created sock (mid-launch race before ttyd
     *      forks, or ensure-session still doing synchronous birth work) is not yet
     *      stale; keep. The within-grace keep also covers the brief agent-restart
     *      window where the pane is momentarily the shell.
     *   2. CRITICAL-1: a detached tmux session for this sid is the headless
     *      auto-launch/relaunch state — but it only counts as ALIVE when its pane
     *      hosts a LIVE AGENT (tmuxSessionHasLiveAgent). A tmux session whose pane
     *      is PARKED on the run-loop shell (agent dead) past grace is a ZOMBIE and
     *      MUST be reaped — otherwise it leaks forever and blocks relaunch.
     *      (The 'terminal' agent's shell pane is excluded from the parked-shell
     *      reap inside tmuxSessionHasLiveAgent, so it stays alive.)
     *   3. ttyd present + live agent in pane — keep (tmux_alive).
     *   4. ttyd has children — a live attached client; keep.
     *   5. No live agent, no live ttyd, past grace — dead; reap.
     *
     * Reap reasons:
     *   - no_ttyd          : sock, no ttyd, no live agent.
     *   - tmux_zombie      : detached tmux session whose pane is parked (agent dead).
     *   - no_children      : ttyd alive but childless, no live agent.
     *
     * @return array{action:string, record:array<string,mixed>}
     */
    public static function classifyOrphanSession(string $id, string $sock, int $sockAge, int $minAgeSeconds = 30): array {
        if ($sockAge < $minAgeSeconds) {
            return ['action' => 'keep', 'record' => ['id' => $id, 'reason' => 'too_young', 'age_seconds' => $sockAge]];
        }

        $tmuxExists = self::hasLiveTmuxSession($id);
        $agentAlive = $tmuxExists && self::tmuxSessionHasLiveAgent($id);
        $ttydPid = self::findTtydPidForSock($sock);

        if ($ttydPid === null) {
            if ($agentAlive) {
                return ['action' => 'keep', 'record' => ['id' => $id, 'reason' => 'tmux_detached']];
            }
            if ($tmuxExists) {
                // Session exists but pane is parked on the dead-agent shell — zombie.
                return ['action' => 'reap', 'record' => ['id' => $id, 'reason' => 'tmux_zombie']];
            }
            return ['action' => 'reap', 'record' => ['id' => $id, 'reason' => 'no_ttyd']];
        }

        if ($agentAlive) {
            return ['action' => 'keep', 'record' => ['id' => $id, 'reason' => 'tmux_alive', 'ttyd_pid' => $ttydPid]];
        }

        if (self::ttydHasChildren($ttydPid)) {
            return ['action' => 'keep', 'record' => ['id' => $id, 'reason' => 'live', 'ttyd_pid' => $ttydPid]];
        }

        // ttyd childless AND no live agent. If a (zombie) tmux session is still
        // hanging around, tear it down too via stopTerminal(killTmux=true).
        $reason = $tmuxExists ? 'tmux_zombie' : 'no_children';
        return ['action' => 'reap', 'record' => ['id' => $id, 'reason' => $reason, 'ttyd_pid' => $ttydPid]];
    }

    /**
     * Find the ttyd PID owning a given UNIX socket path. Returns null when no
     * ttyd process has that sock on its cmdline.
     */
    private static function findTtydPidForSock(string $sock): ?int {
        if (is_callable(self::$ttydPidProbe)) {
            $v = call_user_func(self::$ttydPidProbe, $sock);
            return $v === null ? null : (int) $v;
        }
        // #1002: inside a snapshot the command lines are read once (same match as `pgrep -f 'ttyd.*<sock>'`:
        // NULs read as spaces, the lowest pid wins, this process is skipped), with no shell and no pgrep.
        $snap = self::snapshotTtydCmdlines();
        if ($snap !== null) {
            // #1130: ttyd listens in the socket folder, and an older ttyd at the old path: the file name is the same, so the match is
            // on `/<file name>`, which both paths hold.
            $re = '#ttyd.*/' . preg_quote(basename($sock), '#') . '(?:\\s|$)#';
            $me = getmypid();
            $best = null;
            foreach ($snap as $pid => $cmdline) {
                if ($pid === $me) continue;
                if (preg_match($re, str_replace("\0", ' ', $cmdline)) === 1 && ($best === null || $pid < $best)) $best = $pid;
            }
            return $best;
        }
        // nosemgrep: php.lang.security.exec-use.exec-use
        $out = trim((string) @shell_exec('pgrep -f ' . escapeshellarg('ttyd.*/' . basename($sock))));
        if ($out === '') return null;
        foreach (explode("\n", $out) as $line) {
            $pid = (int) trim($line);
            if ($pid > 0) return $pid;
        }
        return null;
    }

    /**
     * pgrep -P -- returns true if the given PID has at least one child.
     */
    private static function ttydHasChildren(int $ttydPid): bool {
        if (is_callable(self::$ttydChildrenProbe)) {
            return (bool) call_user_func(self::$ttydChildrenProbe, $ttydPid);
        }
        // nosemgrep: php.lang.security.exec-use.exec-use
        $out = trim((string) @shell_exec('pgrep -P ' . (int)$ttydPid));
        return $out !== '';
    }

    /**
     * Unlink the /var/run/* metadata files for a given session id. Used when
     * ttyd is already dead so stopTerminal would have nothing to kill.
     */
    private static function cleanupArtifacts(string $id): void {
        self::removeSessionRunFiles($id);
    }
}
