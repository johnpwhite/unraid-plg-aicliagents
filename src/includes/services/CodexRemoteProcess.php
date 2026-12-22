<?php
/**
 * <module_context>
 *     <name>CodexRemoteProcess</name>
 *     <description>The process manager for the Codex history and per-workspace app-servers and the PHP phone router. It owns their process identities, readiness, restart and bounded stop.</description>
 *     <dependencies>FileLock, SecretPaths, StorageMountService (array-stop flag).</dependencies>
 *     <constraints>Control folder (mode 0700): <CODEX_HOME>/app-server-control. It holds the history socket, per-workspace sockets, the router control socket, one-use phone sockets, process records, logs, the start block and the lock. Process records include PID and process start time. A signal goes only to a matching recorded identity. A start refuses while the array stops or the block marker is fresh, and it checks again after it takes the lock. No shell.</constraints>
 * </module_context>
 */

namespace AICliAgents\Services;

final class CodexRemoteProcess {

    /** Seconds that a stop waits for a graceful exit before it signals again, and then before it gives up. */
    public const STOP_BUDGET_SECONDS = 15;
    public const ORPHAN_WORKSPACE_GRACE_SECONDS = 120;
    public const MAX_UNIX_SOCKET_ENDPOINT_BYTES = 104;
    public const MAX_UNIX_SOCKET_PATH_BYTES = 107;
    /** Readiness poll of the start: 50 tries at 0.1 seconds. */
    public const READY_TRIES = 50;
    public const READY_SLEEP_US = 100000;
    public const WORKSPACE_READY_TIMEOUT_SECONDS = 5.0;
    /** How long a block marker from an upgrade or an array stop keeps starts out, in seconds. */
    public const BLOCK_TTL_UPGRADE = 300;
    public const BLOCK_TTL_ARRAY_STOP = 600;

    /** Test seams. */
    public static string $procRoot = '/proc';
    /** @var (callable(int,int):bool)|null replaces the signal call: fn(pid, signal): bool */
    public static $signalForTests = null;
    /** @var (callable(string,array<string,string>):bool)|null replaces the readiness probe: fn(codexBinary, env): bool */
    public static $readyProbeForTests = null;
    /** @var (callable(string,array<string,string>,string):?int)|null replaces the spawn: fn(binary, env, logFile): ?pid */
    public static $spawnForTests = null;
    /** @var (callable(string,array<string,string>,string):?int)|null */
    public static $routerSpawnForTests = null;
    /** @var (callable(string,array<string,string>,string,string,string,string,string):?int)|null fn(binary, env, log, cwd, socket, sandbox, approval): ?pid */
    public static $workspaceSpawnForTests = null;
    /** @var (callable(string,array<string,string>,string):bool)|null */
    public static $workspaceReadyProbeForTests = null;
    /** @var string|null test seam: a script in place of scripts/agent-tmp.sh */
    public static ?string $agentTmpHelperForTests = null;
    /** @var float|null test seam: the time limit of the helper in seconds */
    public static ?float $agentTmpSecondsForTests = null;
    /** The time limit of agent-tmp.sh codex. Its own boot probe stops after 3 seconds. */
    public const AGENT_TMP_SECONDS = 5.0;
    public static ?string $controlDirForTests = null;
    public static ?string $workspaceSocketDirForTests = null;
    /** Test seam for the Codex daemon folder (production: /tmp/codex-daemon-<euid>). */
    public static ?string $codexDaemonDirForTests = null;
    public static ?string $workspaceSocketProcRootForTests = null;
    /** Test seam: fn(): float replaces microtime(true) in ensureWorkspace. */
    public static $clockForTests = null;
    /** Test seam: fn(): string replaces the installed Codex version. */
    public static $installedCodexVersionForTests = null;

    // ---- places ----------------------------------------------------------------------

    public static function controlDir(): string {
        if (self::$controlDirForTests !== null) return rtrim(self::$controlDirForTests, '/');
        $user = (string)(ConfigService::getConfig()['user'] ?? 'root');
        return self::codexHome($user === '' ? 'root' : $user) . '/app-server-control';
    }

    public static function ensureControlDir(): string {
        $dir = self::controlDir();
        if (!is_dir($dir)) @mkdir($dir, 0700, true);
        @chmod($dir, 0700);
        return $dir;
    }

    /**
     * #1079: the one-use phone sockets live in a SHORT private folder. In the control folder under root's real home
     * (<state root>/work/root/home/.codex/app-server-control/phone-<uuid>.sock) the path is 111 bytes, over
     * PHONE_SOCKET_MAX (a unix socket path holds at most 108 bytes), so every phone connection was refused.
     */
    public const PHONE_SOCKET_MAX = 100;

    public static function phoneSocketDir(): string {
        if (self::$controlDirForTests !== null) return rtrim(self::$controlDirForTests, '/');
        // #1087: from SecretPaths, never a spelled-out live path. The live form is 43 bytes, as before.
        return rtrim(SecretPaths::stateRoot(), '/') . '/codex-remote/phones';
    }

    public static function ensurePhoneSocketDir(): string {
        $dir = self::phoneSocketDir();
        if (!is_dir($dir)) @mkdir($dir, 0700, true);
        @chmod(dirname($dir), 0700);
        @chmod($dir, 0700);
        return $dir;
    }

    /** The phone socket of one connection; the marker is a validated upper-case UUID. */
    public static function phoneSocketPath(string $marker): string {
        return self::phoneSocketDir() . '/phone-' . $marker . '.sock';
    }

    /** The plugin home of the session user, the HOME of the workspaces and of the app-server. */
    public static function pluginHome(string $user): string {
        $user = preg_match('/^[A-Za-z0-9_][A-Za-z0-9._-]{0,63}$/D', $user) === 1 ? $user : 'root';
        return rtrim(SecretPaths::stateRoot(), '/') . '/work/' . $user . '/home';
    }

    public static function codexHome(string $user): string {
        return self::pluginHome($user) . '/.codex';
    }

    public static function codexBinary(): string {
        $e = getenv('AICLI_CODEX_REMOTE_BIN');
        if ($e !== false && $e !== '') return $e;
        return '/usr/local/emhttp/plugins/unraid-aicliagents/bin/codex';
    }

    /** The fixed environment of the app-server and of the proxy. No other variable crosses over from the caller. */
    public static function serverEnv(string $user): array {
        $env = [
            'HOME' => self::pluginHome($user),
            'CODEX_HOME' => self::codexHome($user),
            'PATH' => '/usr/local/emhttp/plugins/unraid-aicliagents/bin:/usr/local/bin:/usr/bin:/bin',
            'LANG' => 'en_US.utf8',
            // AGENT_TIMEZONE.md: the history server, the router and the probes share one zone.
            'TZ' => TimezoneService::effective(),
        ];
        // #1433: the private temporary folder is set here once. The proxy bin/codex then finds a TMPDIR that is not /tmp
        // and runs no helper of its own: the readiness probe (2 seconds) cannot wait for it.
        $tmp = self::agentTmpFolder();
        if ($tmp !== null) $env['TMPDIR'] = $tmp;
        return $env;
    }

    // ---- process identity ------------------------------------------------------------

    /**
     * Parse the text of /proc/<pid>/stat. The command name sits in brackets and may hold spaces and brackets, so the
     * parse starts after the LAST closing bracket.
     * @return array{pid:int,state:string,ppid:int,start:string}|null
     */
    public static function parseStat(string $stat): ?array {
        $close = strrpos($stat, ')');
        $open = strpos($stat, '(');
        if ($close === false || $open === false || $open > $close) return null;
        $pid = (int)trim(substr($stat, 0, $open));
        $rest = preg_split('/\s+/', trim(substr($stat, $close + 1)));
        // $rest[0] = state (field 3), [1] = ppid (4), ... start time is field 22 = index 19.
        if (!is_array($rest) || count($rest) < 20 || $pid <= 0) return null;
        if (!preg_match('/^\d+$/D', (string)$rest[19])) return null;
        return ['pid' => $pid, 'state' => (string)$rest[0], 'ppid' => (int)$rest[1], 'start' => (string)$rest[19]];
    }

    /**
     * The identity of a live process: its start time and its command line (words joined by a space). Null when the
     * process does not exist or is a zombie.
     * @return array{start:string,cmdline:string}|null
     */
    public static function identity(int $pid): ?array {
        if ($pid <= 1) return null;
        $stat = @file_get_contents(self::$procRoot . '/' . $pid . '/stat');
        if (!is_string($stat)) return null;
        $p = self::parseStat($stat);
        if ($p === null || $p['pid'] !== $pid || $p['state'] === 'Z' || $p['state'] === 'X') return null;
        $cmd = @file_get_contents(self::$procRoot . '/' . $pid . '/cmdline');
        $cmd = is_string($cmd) ? trim(str_replace("\0", ' ', $cmd)) : '';
        return ['start' => $p['start'], 'cmdline' => $cmd];
    }

    /** The NUL-separated argument vector of a process. */
    private static function processArguments(int $pid): ?array {
        $raw = @file_get_contents(self::$procRoot . '/' . $pid . '/cmdline');
        if (!is_string($raw) || $raw === '') return null;
        $args = explode("\0", $raw);
        if (end($args) === '') array_pop($args);
        return $args;
    }

    /** Read one value from the NUL-separated environment of a process. */
    private static function processEnvironmentValue(int $pid, string $name): ?string {
        $raw = @file_get_contents(self::$procRoot . '/' . $pid . '/environ');
        if (!is_string($raw)) return null;
        foreach (explode("\0", $raw) as $entry) {
            $equals = strpos($entry, '=');
            if ($equals !== false && substr($entry, 0, $equals) === $name) return substr($entry, $equals + 1);
        }
        return null;
    }

    /** Match the plugin's Codex binary, CODEX_HOME and exact history socket argument. */
    private static function isPluginCodexBinary(string $binary): bool {
        if (basename($binary) !== 'codex') return false;
        $pluginRoot = rtrim(dirname(self::codexBinary(), 2), '/');
        foreach ([$pluginRoot . '/bin/', $pluginRoot . '/agents/.versions/'] as $prefix) {
            if (str_starts_with($binary, $prefix)) return true;
        }
        return false;
    }

    /**
     * Match what the history server shows in its life (#1433, review 2.1): the proxy bin/codex replaces itself, so the
     * command line is first the Bash wrapper, then the plugin's own node with the plugin's Codex entry, then (after the
     * Codex launcher runs execve) the versioned executable. This check decides what the plugin may signal: nothing wider.
     */
    private static function isPluginCodexProcess(array $args): bool {
        // spawn() starts the server through setsid, which keeps the PID and then execs the proxy. Until that exec the command
        // line starts with setsid. Only the exact setsid paths of spawn() are skipped, and the next word must be the proxy itself.
        if (in_array($args[0] ?? '', ['/usr/bin/setsid', '/bin/setsid'], true)) {
            return ($args[1] ?? '') === self::codexBinary() && self::isPluginCodexBinary((string)$args[1]);
        }
        $binary = (string)($args[0] ?? '');
        if (self::isPluginCodexBinary($binary)) return true;
        $wrapper = (string)($args[1] ?? '');
        if (basename($binary) === 'bash'
            && $wrapper === self::codexBinary()
            && self::isPluginCodexBinary($wrapper)
            && str_starts_with($wrapper, rtrim(dirname(self::codexBinary(), 2), '/') . '/bin/')) return true;
        // node [flags] entry: the flags must be exactly the flags that the proxy read from the first line of the entry.
        for ($i = 1; $i < min(count($args), 10); $i++) {
            if (self::isPluginNodeEntry($binary, (string)$args[$i])) {
                $flags = self::entryNodeFlags((string)$args[$i]);
                return $flags !== null && array_slice($args, 1, $i - 1) === $flags;
            }
        }
        return false;
    }

    /**
     * The flags that the proxy bin/codex passes to node for this entry (runtime.sh reads the same first line): [] when there is
     * no #! line, the words after node or nodejs (also after env [-S]), and null when another interpreter is named (the proxy then
     * runs the entry itself, not through node).
     * @return list<string>|null
     */
    private static function entryNodeFlags(string $entry): ?array {
        $real = @realpath($entry);
        $h = $real !== false ? @fopen($real, 'rb') : false;
        if ($h === false) return null;
        $line = (string)fgets($h, 1024);
        fclose($h);
        $line = rtrim($line, "\r\n");
        if (!str_starts_with($line, '#!')) return [];
        $words = preg_split('/\s+/', trim(substr($line, 2)), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        if ($words === []) return [];
        $interp = basename($words[0]);
        $rest = array_slice($words, 1);
        if ($interp === 'env') {
            $interp = ''; $rest = [];
            for ($i = 1; $i < count($words); $i++) {
                $w = $words[$i];
                if (in_array($w, ['-u', '-C', '--unset', '--chdir'], true)) { $i++; continue; }
                if ($w[0] === '-' || str_contains($w, '=')) continue;
                $interp = basename($w); $rest = array_slice($words, $i + 1); break;
            }
        }
        return in_array($interp, ['node', 'nodejs'], true) ? array_values($rest) : null;
    }

    /**
     * The plugin's own node (absolute path, same real path as <plugin>/bin/node) with the plugin's own Codex entry
     * (absolute path whose real path is a codex.js below <plugin>/agents/ inside a codex-cli folder). Both by real path:
     * a link out of the plugin, a foreign script, another agent's script or a relative word never matches.
     */
    private static function isPluginNodeEntry(string $node, string $entry): bool {
        if ($node === '' || $entry === '' || $node[0] !== '/' || $entry[0] !== '/' || str_contains($node . $entry, "\0")) return false;
        $pluginRoot = rtrim(dirname(self::codexBinary(), 2), '/');
        $pluginNode = @realpath($pluginRoot . '/bin/node');
        $realNode = @realpath($node);
        if ($pluginNode === false || $realNode === false || $realNode !== $pluginNode) return false;
        $agents = @realpath($pluginRoot . '/agents');
        $realEntry = @realpath($entry);
        if ($agents === false || $realEntry === false || !str_starts_with($realEntry, $agents . '/')) return false;
        return basename($realEntry) === 'codex.js' && str_contains(substr($realEntry, strlen($agents)), '/codex-cli/');
    }

    /** The control path and any real path named by its symlink. Keep the control path even when it is a symlink. */
    private static function historySocketPathAliases(): array {
        $socket = self::historySocket();
        $euid = self::effectiveUserId();
        $paths = [$socket, '/tmp/codex-daemon-' . $euid . '/' . hash('sha256', $socket)];
        $target = @readlink($socket);
        if (is_string($target) && $target !== '') {
            $targetPath = str_starts_with($target, '/') ? $target : dirname($socket) . '/' . $target;
            $paths[] = $targetPath;
            $resolvedTarget = realpath($targetPath);
            if (is_string($resolvedTarget)) $paths[] = $resolvedTarget;
        }
        $resolvedSocket = realpath($socket);
        if (is_string($resolvedSocket)) $paths[] = $resolvedSocket;
        return array_values(array_unique($paths));
    }

    private static function effectiveUserId(): int {
        if (function_exists('posix_geteuid')) return (int)posix_geteuid();
        $status = @file_get_contents('/proc/self/status');
        if (is_string($status) && preg_match('/^Uid:\s+\d+\s+(\d+)/m', $status, $matches)) {
            return (int)$matches[1];
        }
        return 0;
    }

    /** True only when one of this process's file descriptors holds the named Unix socket. */
    private static function processHoldsUnixSocket(int $pid, array $socketPaths): bool {
        $inodes = [];
        foreach (glob(self::$procRoot . '/' . $pid . '/fd/*') ?: [] as $fd) {
            $target = @readlink($fd);
            if (is_string($target) && preg_match('/^socket:\[(\d+)\]$/D', $target, $matches)) {
                $inodes[$matches[1]] = true;
            }
        }
        if ($inodes === []) return false;

        $rows = @file(self::$procRoot . '/' . $pid . '/net/unix', FILE_IGNORE_NEW_LINES);
        if (!is_array($rows)) return false;
        foreach ($rows as $row) {
            $parts = preg_split('/\s+/', trim($row), 8);
            if (is_array($parts) && count($parts) >= 8
                && (string)$parts[4] === '0001' && (string)$parts[5] === '01'
                && isset($inodes[(string)$parts[6]]) && in_array((string)$parts[7], $socketPaths, true)) {
                return true;
            }
        }
        return false;
    }

    /** Process ids that hold the live history listener socket, regardless of command identity. */
    private static function historySocketListenerPids(): array {
        $paths = self::historySocketPathAliases();
        $pids = [];
        foreach (glob(self::$procRoot . '/*', GLOB_ONLYDIR) ?: [] as $path) {
            $pidText = basename($path);
            if (!preg_match('/^[0-9]+$/D', $pidText)) continue;
            $pid = (int)$pidText;
            if (self::processHoldsUnixSocket($pid, $paths)) $pids[] = $pid;
        }
        return $pids;
    }

    /** Match one live history server; orphan discovery also verifies that it holds the history socket. */
    private static function historyServerIdentity(int $pid, string $codeHome, bool $requireSocket = false): ?array {
        $identity = self::identity($pid);
        if ($identity === null) return null;
        $args = self::processArguments($pid);
        if ($args === null || !self::isPluginCodexProcess($args)) return null;
        if (self::processEnvironmentValue($pid, 'CODEX_HOME') !== $codeHome) return null;

        $appServerAt = array_search('app-server', $args, true);
        if ($appServerAt === false) return null;
        $listenPaths = array_map(static fn(string $path): string => 'unix://' . $path, self::historySocketPathAliases());
        $listensOnHistorySocket = false;
        for ($i = $appServerAt + 1; $i < count($args); $i++) {
            $listen = $args[$i] === '--listen' ? (string)($args[$i + 1] ?? '')
                : (str_starts_with($args[$i], '--listen=') ? substr($args[$i], strlen('--listen=')) : '');
            if (in_array($listen, $listenPaths, true)) {
                $listensOnHistorySocket = true;
                break;
            }
        }
        if (!$listensOnHistorySocket) return null;
        if ($requireSocket && !self::processHoldsUnixSocket($pid, self::historySocketPathAliases())) return null;
        return ['pid' => $pid, 'start' => $identity['start'], 'cmdline' => $identity['cmdline']];
    }

    /** Find the plugin's history server without matching by a broad process-name search. */
    private static function findHistoryServer(string $codeHome): ?array {
        $wrapperMatch = null;
        foreach (glob(self::$procRoot . '/*', GLOB_ONLYDIR) ?: [] as $path) {
            $pidText = basename($path);
            if (!preg_match('/^[0-9]+$/D', $pidText)) continue;
            $pid = (int)$pidText;
            $match = self::historyServerIdentity($pid, $codeHome, true);
            if ($match === null) continue;
            $args = self::processArguments($pid);
            if ($args !== null && self::isPluginCodexBinary((string)($args[0] ?? ''))) return $match;
            $wrapperMatch ??= $match;
        }
        return $wrapperMatch;
    }

    /** True while the same PID and process-start identity still exist, even if its command line changed. */
    private static function sameProcessStart(array $record): bool {
        $pid = (int)($record['pid'] ?? 0);
        $start = (string)($record['start'] ?? '');
        if ($pid <= 1 || $start === '') return false;
        $identity = self::identity($pid);
        return $identity !== null && $identity['start'] === $start;
    }

    /**
     * True when the recorded process is the one that is alive now: same process id, same start time, and a command line
     * that still names the app-server. $needle is the word that the command line must hold (app-server by default).
     * @param array{pid?:int,start?:string} $record
     * @phpstan-impure it reads /proc, so two calls can differ
     */
    public static function recordMatches(array $record, ?string $needle = 'app-server'): bool {
        $pid = (int)($record['pid'] ?? 0);
        $start = (string)($record['start'] ?? '');
        if ($pid <= 1 || $start === '') return false;
        $id = self::identity($pid);
        if ($id === null || $id['start'] !== $start) return false;
        if ($needle === 'app-server' && isset($record['codex_home'], $record['listen'])) {
            if ((string)$record['listen'] !== 'unix://' . self::historySocket()) return false;
            $exact = self::historyServerIdentity($pid, (string)$record['codex_home']);
            return $exact !== null && $exact['start'] === $start;
        }
        return $needle === null || str_contains($id['cmdline'], $needle);
    }

    // ---- records ---------------------------------------------------------------------

    public static function pidfile(): string { return self::controlDir() . '/app-server.pid'; }
    public static function routerPidfile(): string { return self::controlDir() . '/router.pid'; }
    public static function historySocket(): string { return self::controlDir() . '/history.sock'; }
    public static function workspaceHash(string $workspaceId): string { return substr(hash('sha256', $workspaceId), 0, 24); }
    public static function workspaceSocketDir(): string { return self::$workspaceSocketDirForTests ?? '/run/aicli-codex-remote'; }
    /** @throws \LengthException when the path cannot fit in sockaddr_un.sun_path. */
    public static function workspaceSocket(string $workspaceId): string {
        $socket = rtrim(self::workspaceSocketDir(), '/') . '/workspace-' . self::workspaceHash($workspaceId) . '.sock';
        if (strlen($socket) > self::MAX_UNIX_SOCKET_PATH_BYTES || str_contains($socket, "\0")) {
            throw new \LengthException('Workspace Unix socket path must be shorter than 108 bytes.');
        }
        return $socket;
    }
    public static function workspacePidfile(string $workspaceId): string { return self::controlDir() . '/workspace-' . self::workspaceHash($workspaceId) . '.pid'; }
    public static function workspaceLaunchFile(string $workspaceId): string { return self::controlDir() . '/workspace-' . self::workspaceHash($workspaceId) . '.launch.json'; }
    public static function routerScript(): string { return dirname(__DIR__, 2) . '/scripts/codex-remote-router.php'; }

    /** Make the short socket directory private to this plugin process. */
    public static function ensureWorkspaceSocketDir(): bool {
        $dir = self::workspaceSocketDir();
        if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) return false;
        $stat = @lstat($dir);
        if (!is_array($stat) || !isset($stat['mode']) || (($stat['mode'] & 0170000) !== 0040000)) return false;
        @chmod($dir, 0700);
        $stat = @lstat($dir);
        return is_array($stat) && isset($stat['mode']) && (($stat['mode'] & 0170000) === 0040000) && (($stat['mode'] & 0777) === 0700);
    }

    /** lstat checks the socket itself and does not mistake a regular file or symlink for a listener. */
    public static function isUnixSocketPath(string $path): bool {
        $stat = @lstat($path);
        return is_array($stat) && (($stat['mode'] & 0170000) === 0140000);
    }

    /**
     * The workspace socket the router may connect to (#1105). Codex makes the path $socket a symlink to
     * /tmp/codex-daemon-<euid>/<sha256 of $socket>, as it does for history.sock. A real socket at the path, or a link
     * with exactly that target that is itself a real socket, is accepted. Any other link is refused.
     */
    public static function isWorkspaceSocketEndpoint(string $socket): bool {
        if (!is_link($socket)) return self::isUnixSocketPath($socket);
        $target = @readlink($socket);
        $expected = (self::$codexDaemonDirForTests ?? '/tmp/codex-daemon-' . self::effectiveUserId()) . '/' . hash('sha256', $socket);
        return is_string($target) && $target === $expected && !is_link($target) && self::isUnixSocketPath($target);
    }

    /** @return array<string,mixed>|null */
    public static function readRecord(): ?array {
        $raw = @file_get_contents(self::pidfile());
        $d = is_string($raw) ? json_decode($raw, true) : null;
        return (is_array($d) && (int)($d['pid'] ?? 0) > 1) ? $d : null;
    }

    /** @return array<string,mixed>|null */
    public static function readWorkspaceRecord(string $workspaceId): ?array {
        if (!preg_match('/^[A-Za-z0-9_.-]{1,128}$/D', $workspaceId)) return null;
        $path = self::workspacePidfile($workspaceId);
        if (is_link($path)) return null;
        $raw = @file_get_contents($path);
        $record = is_string($raw) ? json_decode($raw, true) : null;
        return is_array($record) && (string)($record['workspace_id'] ?? '') === $workspaceId
            && (int)($record['pid'] ?? 0) > 1 ? $record : null;
    }

    /**
     * A workspace record can signal only the matching app-server at its fixed socket.
     * @phpstan-impure it reads /proc, so two calls can differ
     */
    public static function workspaceRecordMatches(array $record): bool {
        $workspaceId = (string)($record['workspace_id'] ?? '');
        $socket = (string)($record['socket'] ?? '');
        $binary = (string)($record['binary'] ?? '');
        if (!preg_match('/^[A-Za-z0-9_.-]{1,128}$/D', $workspaceId) || $socket !== self::workspaceSocket($workspaceId)) return false;
        if ($binary === '' || str_contains($binary, "\0")) return false;
        $pid = (int)($record['pid'] ?? 0);
        $id = self::identity($pid);
        return $id !== null && $id['start'] === (string)($record['start'] ?? '')
            && self::workspaceCommandMatches(self::processArguments($pid) ?? [], $binary, $socket);
    }

    /** The server executable and endpoint are exact argv entries, not command-line substrings. */
    private static function workspaceCommandMatches(array $args, string $binary, string $socket): bool {
        // spawnWorkspace() starts the server through setsid, which keeps the PID and then execs the server. Until
        // that exec, the argv still starts with setsid. The ready loop read it in that moment, took it for a foreign
        // process and gave up, so the terminal started its own Codex and the phone found the thread in use (25 Nov
        // 2026, prod02). Only the exact setsid paths that spawnWorkspace() uses are skipped; any other prefix fails.
        if (in_array($args[0] ?? '', ['/usr/bin/setsid', '/bin/setsid'], true)) array_shift($args);
        $listen = array_search('--listen', $args, true);
        return ($args[0] ?? '') === $binary && in_array('app-server', $args, true)
            && $listen !== false && (string)($args[$listen + 1] ?? '') === 'unix://' . $socket;
    }

    /** True when the recorded PID still has the recorded start identity, even if its command line changed. */
    private static function workspaceRecordIdentityAlive(array $record): bool {
        $pid = (int)($record['pid'] ?? 0);
        $start = (string)($record['start'] ?? '');
        if ($pid <= 1 || $start === '') return false;
        $identity = self::identity($pid);
        return $identity !== null && $identity['start'] === $start;
    }

    /** Prove a path is absent by checking its parent entry; a failed stat alone is unknown. */
    private static function workspacePathDefinitelyAbsent(string $path): bool {
        if ($path === '' || str_contains($path, "\0") || basename($path) === '' || basename($path) === '.' || basename($path) === '..') {
            return false;
        }
        $parent = dirname($path);
        clearstatcache(true, $parent);
        $parentStat = @lstat($parent);
        // A missing parent folder (ChatGPT Remote never ran, #1192) holds no socket. A parent that exists but is a
        // link or an odd type stays unprovable. lstat fails with ENOENT for a missing entry; any other failure is unknown.
        if (!is_array($parentStat)) {
            clearstatcache(true, $parent);
            return !file_exists($parent) && !is_link($parent) && self::workspacePathDefinitelyAbsent($parent);
        }
        if (!isset($parentStat['mode']) || (($parentStat['mode'] & 0170000) !== 0040000) || is_link($parent)) return false;
        $entries = @scandir($parent);
        return is_array($entries) && !in_array(basename($path), $entries, true);
    }

    /** Remove a socket only when it is a stale Unix socket with no listener. */
    public static function canRemoveStaleWorkspaceSocket(string $socket, ?callable $connectProbe = null): bool {
        if ($socket === '' || strlen($socket) > self::MAX_UNIX_SOCKET_PATH_BYTES || str_contains($socket, "\0")) return false;
        if (is_link($socket)) return self::daemonLinkIsDead($socket, $connectProbe);
        clearstatcache(true, $socket);
        $stat = @lstat($socket);
        if (!is_array($stat)) {
            return self::workspacePathDefinitelyAbsent($socket) && self::workspaceSocketHasLiveOwner($socket) === false;
        }
        if (!isset($stat['mode']) || (($stat['mode'] & 0170000) !== 0140000)) return false;
        $probe = $connectProbe;
        if ($probe !== null) {
            try {
                if ((bool)$probe($socket)) return false;
            } catch (\Throwable $e) {
                return false;
            }
        } else {
            $errno = 0;
            $error = '';
            $connection = @stream_socket_client('unix://' . $socket, $errno, $error, 0.2, STREAM_CLIENT_CONNECT);
            if (is_resource($connection)) { @fclose($connection); return false; }
            if ((int)$errno === 0) return false;
        }
        if (self::workspaceSocketHasLiveOwner($socket) !== false) return false;
        clearstatcache(true, $socket);
        $after = @lstat($socket);
        return is_array($after) && isset($after['mode'], $after['dev'], $after['ino'])
            && (($after['mode'] & 0170000) === 0140000)
            && (string)$after['dev'] === (string)($stat['dev'] ?? '')
            && (string)$after['ino'] === (string)($stat['ino'] ?? '');
    }

    /**
     * #1197: Codex makes the workspace socket path a link to /tmp/codex-daemon-<euid>/<sha256 of the path>. Such a link is dead
     * only when it has exactly that target and the target refuses a connection (ECONNREFUSED) or is gone (ENOENT), and no
     * process holds the target in the kernel socket table. A timeout or any other error counts as live. Any other link is foreign.
     */
    private static function daemonLinkIsDead(string $socket, ?callable $connectProbe = null): bool {
        $target = @readlink($socket);
        $expected = (self::$codexDaemonDirForTests ?? '/tmp/codex-daemon-' . self::effectiveUserId()) . '/' . hash('sha256', $socket);
        if (!is_string($target) || $target !== $expected) return false;
        clearstatcache(true, $target);
        $targetStat = @lstat($target);
        if (is_array($targetStat) && (($targetStat['mode'] & 0170000) !== 0140000)) return false;
        if ($connectProbe !== null) {
            try { if ((bool)$connectProbe($target)) return false; } catch (\Throwable $e) { return false; }
        } elseif (is_array($targetStat)) {
            $errno = 0;
            $error = '';
            $connection = @stream_socket_client('unix://' . $target, $errno, $error, 0.2, STREAM_CLIENT_CONNECT);
            if (is_resource($connection)) { @fclose($connection); return false; }
            if (!in_array((int)$errno, [111, 2], true)) return false;
        }
        if (self::workspaceSocketHasLiveOwner($target) !== false) return false;
        return @readlink($socket) === $target;
    }

    /** Return null when the kernel socket table is unavailable, true for a live owner, and false only for a dead path. */
    private static function workspaceSocketHasLiveOwner(string $socket): ?bool {
        $procRoot = self::$workspaceSocketProcRootForTests ?? '/proc';
        $raw = @file_get_contents(rtrim($procRoot, '/') . '/net/unix');
        if (!is_string($raw)) return null;
        $lines = explode("\n", $raw);
        $header = preg_split('/\s+/', trim((string)array_shift($lines)));
        if ($header !== ['Num', 'RefCount', 'Protocol', 'Flags', 'Type', 'St', 'Inode', 'Path']) return null;
        foreach ($lines as $line) {
            $line = trim($line);
            if ($line === '') continue;
            if (str_ends_with($line, ' ' . $socket) || str_ends_with($line, ' ' . $socket . ' (deleted)')) return true;
            $fields = preg_split('/\s+/', $line, 8);
            if (!is_array($fields) || count($fields) < 7
                || !preg_match('/^[0-9a-fA-F]{16}:$/D', (string)($fields[0] ?? ''))
                || !preg_match('/^[0-9a-fA-F]+$/D', (string)($fields[1] ?? ''))
                || !preg_match('/^[0-9a-fA-F]+$/D', (string)($fields[2] ?? ''))
                || !preg_match('/^[0-9a-fA-F]+$/D', (string)($fields[3] ?? ''))
                || !preg_match('/^[0-9a-fA-F]+$/D', (string)($fields[4] ?? ''))
                || !preg_match('/^[0-9a-fA-F]+$/D', (string)($fields[5] ?? ''))
                || !preg_match('/^[0-9]+$/D', (string)($fields[6] ?? ''))) return null;
        }
        return false;
    }

    /** Archive damaged state and recover a server only when its exact binary, socket and process identity match. */
    public static function recoverWorkspaceState(string $workspaceId, string $binary, string $home): array {
        if (!preg_match('/^[A-Za-z0-9_.-]{1,128}$/D', $workspaceId) || $binary === '' || str_contains($binary, "\0")) {
            return ['ok' => false, 'record' => null];
        }
        $pidfile = self::workspacePidfile($workspaceId);
        $socket = self::workspaceSocket($workspaceId);
        $record = self::readWorkspaceRecord($workspaceId);
        if ($record !== null && self::workspaceRecordMatches($record)) return ['ok' => true, 'record' => $record];

        $matches = self::findWorkspaceProcesses($workspaceId, $binary);
        if (count($matches) > 1) return ['ok' => false, 'record' => null];
        if (count($matches) === 1) {
            $process = $matches[0];
            if ((file_exists($pidfile) || is_link($pidfile)) && !self::archiveWorkspaceArtifact($pidfile, 'corrupt')) {
                return ['ok' => false, 'record' => null];
            }
            $record = ['workspace_id' => $workspaceId, 'pid' => $process['pid'], 'start' => $process['start'], 'home' => $home,
                'codex_home' => rtrim($home, '/') . '/.codex', 'cwd' => $process['cwd'], 'binary' => $binary,
                'socket' => $socket, 'started' => time()];
            self::writeWorkspaceRecord($workspaceId, $record);
            return ['ok' => true, 'record' => $record];
        }

        if (!self::archiveStaleWorkspaceSocket($socket)) return ['ok' => false, 'record' => null];
        if ((file_exists($pidfile) || is_link($pidfile)) && !self::archiveWorkspaceArtifact($pidfile, 'corrupt')) {
            return ['ok' => false, 'record' => null];
        }
        return ['ok' => true, 'record' => null];
    }

    /** @return list<array{pid:int,start:string,cwd:string}> */
    private static function findWorkspaceProcesses(string $workspaceId, string $binary): array {
        $socket = self::workspaceSocket($workspaceId);
        $found = [];
        foreach ((array)glob(rtrim(self::$procRoot, '/') . '/[0-9]*') as $procDir) {
            $pid = (int)basename($procDir);
            if ($pid <= 1 || !is_dir($procDir)) continue;
            $identity = self::identity($pid);
            if ($identity === null) continue;
            $args = self::processArguments($pid);
            // A process can exit, or hide its command line, between the scan and the read: skip it.
            if (!is_array($args) || !self::workspaceCommandMatches($args, $binary, $socket)) continue;
            $cwd = @readlink($procDir . '/cwd');
            $found[] = ['pid' => $pid, 'start' => $identity['start'], 'cwd' => is_string($cwd) ? $cwd : ''];
        }
        return $found;
    }

    private static function archiveStaleWorkspaceSocket(string $socket): bool {
        clearstatcache(true, $socket);
        $stat = @lstat($socket);
        if (!is_array($stat)) return self::canRemoveStaleWorkspaceSocket($socket);
        if (!isset($stat['mode'])) return false;
        $type = $stat['mode'] & 0170000;
        if ($type === 0120000) {
            // #1197: the link to a dead Codex daemon socket is moved aside; a link to a live or foreign target stays.
            return self::canRemoveStaleWorkspaceSocket($socket) && self::renameAside($socket, 'stale');
        }
        if ($type === 0140000) {
            if (!self::canRemoveStaleWorkspaceSocket($socket)) return false;
        } elseif ($type !== 0100000 || self::workspaceSocketHasLiveOwner($socket) !== false) return false;
        return self::archiveWorkspaceArtifact($socket, 'stale');
    }

    /** Keep an unreadable record or stale socket for review instead of deleting it. */
    private static function archiveWorkspaceArtifact(string $path, string $label): bool {
        clearstatcache(true, $path);
        $stat = @lstat($path);
        if (!is_array($stat)) return self::workspacePathDefinitelyAbsent($path);
        if (!isset($stat['mode'])) return false;
        $type = $stat['mode'] & 0170000;
        if ($type === 0120000) return false;
        if ($type === 0140000 && !self::canRemoveStaleWorkspaceSocket($path)) return false;
        return self::renameAside($path, $label);
    }

    private static function renameAside(string $path, string $label): bool {
        try { $suffix = bin2hex(random_bytes(4)); }
        catch (\Throwable $e) { $suffix = (string)getmypid(); }
        $archive = $path . '.' . $label . '-' . time() . '-' . $suffix;
        if (file_exists($archive) || is_link($archive) || !@rename($path, $archive)) return false;
        @chmod($archive, 0600);
        return true;
    }

    /** The Settings card can report whether a workspace server is available without exposing its pid. */
    public static function workspaceStatus(string $workspaceId): array {
        if (!preg_match('/^[A-Za-z0-9_.-]{1,128}$/D', $workspaceId)) return ['running' => false, 'available' => false];
        $record = self::readWorkspaceRecord($workspaceId);
        $running = $record !== null && self::workspaceRecordMatches($record);
        return ['running' => $running, 'available' => $running && self::workspaceSocketReady(self::workspaceSocket($workspaceId))];
    }

    /** Servers younger than this are not judged: a policy change or a recovery may still be restarting the terminal. */
    public const STALE_CLIENT_MIN_SERVER_AGE_SECONDS = 15;
    /** The terminal must have joined at least this long before the server started for the two to count as apart. */
    public const STALE_CLIENT_SLACK_SECONDS = 5;

    /**
     * #1201: true when a shared terminal joined an EARLIER server than the one that runs now. The terminal then points at a dead
     * server and Codex does not reconnect by itself. The launch record holds the join time of the terminal and the server record
     * holds the start of the server. A workspace whose launch is not shared, or already needs a restart, is not stale.
     */
    public static function workspaceTerminalStale(string $workspaceId, ?int $now = null): bool {
        $now ??= time();
        $launch = self::readWorkspaceLaunchRecord($workspaceId);
        if ($launch === null || empty($launch['requested']) || empty($launch['shared']) || !empty($launch['needs_restart']) || !empty($launch['phone_disconnected'])) return false;
        $record = self::readWorkspaceRecord($workspaceId);
        if ($record === null || !self::workspaceRecordMatches($record)) return false;
        $serverStart = (int)($record['started'] ?? 0);
        $joined = (int)($launch['started'] ?? 0);
        if ($serverStart <= 0 || $joined <= 0) return false;
        return $now - $serverStart >= self::STALE_CLIENT_MIN_SERVER_AGE_SECONDS && $serverStart > $joined + self::STALE_CLIENT_SLACK_SECONDS;
    }

    /** Take back the failure that a deferred attempt counted before it began. */
    public static function forgiveRecoveryFailure(string $workspaceId): void {
        $s = self::recoveryState($workspaceId);
        if ($s['failures'] <= 1) { self::clearRecoveryState($workspaceId); return; }
        self::ensureControlDir();
        AtomicWriteService::writeJson(self::recoveryFile($workspaceId), ['workspace_id' => $workspaceId, 'failures' => $s['failures'] - 1,
            'message' => $s['message'], 'gave_up' => false, 'at' => time()]);
        @chmod(self::recoveryFile($workspaceId), 0600);
    }

    /** Record which mode this terminal launch uses so Settings can explain when a restart applies a new choice. A new launch also resets the recovery backoff. */
    public static function recordWorkspaceLaunch(string $workspaceId, bool $requested, bool $shared, bool $unavailable = false): void {
        if (!preg_match('/^[A-Za-z0-9_.-]{1,128}$/D', $workspaceId)) return;
        self::withLaunchLock(static function () use ($workspaceId, $requested, $shared, $unavailable): bool {
            return self::writeWorkspaceLaunchRecord($workspaceId, ['workspace_id' => $workspaceId, 'requested' => $requested,
                'shared' => $shared, 'unavailable' => $unavailable, 'needs_restart' => false, 'phone_disconnected' => false, 'started' => time(),
                'launch_id' => bin2hex(random_bytes(8))]);
        }, false);
        self::clearRecoveryState($workspaceId);
        self::clearDeferrals($workspaceId);
    }

    /** The id of the newest launch record of a workspace, or an empty string. */
    public static function workspaceLaunchId(string $workspaceId): string {
        $record = self::readWorkspaceLaunchRecord($workspaceId);
        return $record === null ? '' : (string)($record['launch_id'] ?? '');
    }

    /**
     * Mark a recovered server as ready while the existing terminal still needs a restart to join it.
     * $expectedLaunchId is the launch id that the caller read before it started the server. When a newer launch has
     * written its record since then, that record is the truth and is left alone (the call returns true: nothing to fix).
     */
    public static function markWorkspaceRestartRequired(string $workspaceId, ?string $expectedLaunchId = null): bool {
        return (bool)self::withLaunchLock(static function () use ($workspaceId, $expectedLaunchId): bool {
            $record = self::readWorkspaceLaunchRecord($workspaceId);
            if ($expectedLaunchId !== null && $record !== null && (string)($record['launch_id'] ?? '') !== $expectedLaunchId) return true;
            $record ??= ['workspace_id' => $workspaceId, 'started' => time(), 'phone_disconnected' => false];
            $record['requested'] = true;
            $record['shared'] = false;
            $record['unavailable'] = false;
            $record['needs_restart'] = true;
            $record['phone_disconnected'] = !empty($record['phone_disconnected']);
            return self::writeWorkspaceLaunchRecord($workspaceId, $record);
        }, false);
    }

    /** Mark the terminal's local fallback after its fixed Remote socket is missing or its remote client failed at start. */
    public static function markWorkspacePhoneDisconnected(string $workspaceId): bool {
        return (bool)self::withLaunchLock(static function () use ($workspaceId): bool {
            $record = self::readWorkspaceLaunchRecord($workspaceId);
            if ($record === null || empty($record['requested'])) return false;
            $record['shared'] = false;
            $record['unavailable'] = false;
            $record['needs_restart'] = true;
            $record['phone_disconnected'] = true;
            return self::writeWorkspaceLaunchRecord($workspaceId, $record);
        }, false);
    }

    /**
     * The terminal went local because its arguments no longer map to the policy of the running server (or cannot be mapped).
     * The server keeps its old policy, so the phone must not be routed to it until the workspace restarts (review round 3, item 1).
     */
    public static function markWorkspacePolicyBlocked(string $workspaceId): bool {
        return (bool)self::withLaunchLock(static function () use ($workspaceId): bool {
            $record = self::readWorkspaceLaunchRecord($workspaceId);
            if ($record === null || empty($record['requested'])) return false;
            $record['shared'] = false;
            $record['unavailable'] = false;
            $record['needs_restart'] = true;
            $record['phone_disconnected'] = true;
            $record['policy_blocked'] = true;
            return self::writeWorkspaceLaunchRecord($workspaceId, $record);
        }, false);
    }

    /** True while the phone must not use this workspace's server because the terminal's policy no longer matches it. */
    public static function workspacePolicyBlocked(string $workspaceId): bool {
        $record = self::readWorkspaceLaunchRecord($workspaceId);
        return $record !== null && !empty($record['policy_blocked']);
    }

    /** A terminal launch joined the shared server: it is shared again and needs no restart. */
    public static function markWorkspaceJoined(string $workspaceId): bool {
        return (bool)self::withLaunchLock(static function () use ($workspaceId): bool {
            $record = self::readWorkspaceLaunchRecord($workspaceId);
            if ($record === null || empty($record['requested'])) return false;
            $record['policy_blocked'] = false;
            $record['shared'] = true;
            $record['unavailable'] = false;
            $record['needs_restart'] = false;
            $record['phone_disconnected'] = false;
            return self::writeWorkspaceLaunchRecord($workspaceId, $record);
        }, false);
    }

    /** @return mixed what $fn returns, or $busyValue when the small launch lock stays busy */
    private static function withLaunchLock(callable $fn, mixed $busyValue = null): mixed {
        $dir = self::ensureControlDir();
        $busy = false;
        $result = FileLock::run($dir . '/launch.lock', 3.0, $fn, $busy);
        return $busy ? $busyValue : $result;
    }

    // ---- deferred recovery tries (#1201 review) -----------------------------------------

    private static function deferralFile(string $workspaceId): string { return self::controlDir() . '/workspace-' . self::workspaceHash($workspaceId) . '.deferred.json'; }

    public static function deferralCount(string $workspaceId): int {
        $raw = @file_get_contents(self::deferralFile($workspaceId));
        $d = is_string($raw) ? json_decode($raw, true) : null;
        return is_array($d) ? max(0, (int)($d['count'] ?? 0)) : 0;
    }

    /** Count one try that the pass budget pushed to the next pass. Returns the number of consecutive deferrals. */
    public static function recordDeferral(string $workspaceId): int {
        if (!preg_match('/^[A-Za-z0-9_.-]{1,128}$/D', $workspaceId)) return 0;
        $count = self::deferralCount($workspaceId) + 1;
        self::ensureControlDir();
        AtomicWriteService::writeJson(self::deferralFile($workspaceId), ['workspace_id' => $workspaceId, 'count' => $count, 'at' => time()]);
        @chmod(self::deferralFile($workspaceId), 0600);
        return $count;
    }

    public static function clearDeferrals(string $workspaceId): void {
        if (!preg_match('/^[A-Za-z0-9_.-]{1,128}$/D', $workspaceId)) return;
        @unlink(self::deferralFile($workspaceId));
    }

    // ---- recovery backoff ---------------------------------------------------------------

    public const RECOVERY_MAX_FAILURES = 3;

    private static function recoveryFile(string $workspaceId): string { return self::controlDir() . '/workspace-' . self::workspaceHash($workspaceId) . '.recovery.json'; }

    /** @return array{failures:int,message:string,gave_up:bool} */
    public static function recoveryState(string $workspaceId): array {
        $raw = @file_get_contents(self::recoveryFile($workspaceId));
        $d = is_string($raw) ? json_decode($raw, true) : null;
        return ['failures' => is_array($d) ? max(0, (int)($d['failures'] ?? 0)) : 0, 'message' => is_array($d) ? (string)($d['message'] ?? '') : '',
            'gave_up' => is_array($d) && !empty($d['gave_up'])];
    }

    /**
     * Count one failed recovery. After RECOVERY_MAX_FAILURES the workspace is given up until its terminal starts again.
     * @return array{failures:int,message:string,gave_up:bool,changed:bool} changed = the first failure or the give-up: one log line each
     */
    public static function recordRecoveryFailure(string $workspaceId, string $message): array {
        $before = self::recoveryState($workspaceId);
        $failures = $before['failures'] + 1;
        $gaveUp = $failures >= self::RECOVERY_MAX_FAILURES;
        $changed = $failures === 1 || ($gaveUp && !$before['gave_up']);
        self::ensureControlDir();
        AtomicWriteService::writeJson(self::recoveryFile($workspaceId), ['workspace_id' => $workspaceId, 'failures' => $failures, 'message' => $message, 'gave_up' => $gaveUp, 'at' => time()]);
        @chmod(self::recoveryFile($workspaceId), 0600);
        return ['failures' => $failures, 'message' => $message, 'gave_up' => $gaveUp, 'changed' => $changed];
    }

    /** Keep the failure count; replace the last message. */
    public static function setRecoveryMessage(string $workspaceId, string $message): void {
        $s = self::recoveryState($workspaceId);
        self::ensureControlDir();
        AtomicWriteService::writeJson(self::recoveryFile($workspaceId), ['workspace_id' => $workspaceId, 'failures' => $s['failures'], 'message' => $message,
            'gave_up' => $s['gave_up'], 'at' => time()]);
        @chmod(self::recoveryFile($workspaceId), 0600);
    }

    public static function clearRecoveryState(string $workspaceId): void {
        if (!preg_match('/^[A-Za-z0-9_.-]{1,128}$/D', $workspaceId)) return;
        @unlink(self::recoveryFile($workspaceId));
    }

    /** @return array<string,mixed>|null */
    private static function readWorkspaceLaunchRecord(string $workspaceId): ?array {
        if (!preg_match('/^[A-Za-z0-9_.-]{1,128}$/D', $workspaceId)) return null;
        $raw = @file_get_contents(self::workspaceLaunchFile($workspaceId));
        $record = is_string($raw) ? json_decode($raw, true) : null;
        if (!is_array($record) || (string)($record['workspace_id'] ?? '') !== $workspaceId) return null;
        return $record;
    }

    /** @param array<string,mixed> $record */
    private static function writeWorkspaceLaunchRecord(string $workspaceId, array $record): bool {
        if (!preg_match('/^[A-Za-z0-9_.-]{1,128}$/D', $workspaceId)) return false;
        self::ensureControlDir();
        $record['workspace_id'] = $workspaceId;
        $record['requested'] = !empty($record['requested']);
        $record['shared'] = !empty($record['shared']);
        $record['unavailable'] = !empty($record['unavailable']);
        $record['needs_restart'] = !empty($record['needs_restart']);
        $record['phone_disconnected'] = !empty($record['phone_disconnected']);
        $record['policy_blocked'] = !empty($record['policy_blocked']);
        $record['started'] = (int)($record['started'] ?? time());
        $path = self::workspaceLaunchFile($workspaceId);
        if (!AtomicWriteService::writeJson($path, $record)) return false;
        @chmod($path, 0600);
        return true;
    }

    /** @return array{requested:bool,shared:bool,unavailable:bool,needs_restart:bool,phone_disconnected:bool}|null */
    public static function workspaceLaunchStatus(string $workspaceId): ?array {
        $record = self::readWorkspaceLaunchRecord($workspaceId);
        if ($record === null) return null;
        return ['requested' => !empty($record['requested']), 'shared' => !empty($record['shared']), 'unavailable' => !empty($record['unavailable']),
            'needs_restart' => !empty($record['needs_restart']), 'phone_disconnected' => !empty($record['phone_disconnected'])];
    }

    private static function writeRecord(array $record): void {
        self::ensureControlDir();
        AtomicWriteService::writeJson(self::pidfile(), $record);
        @chmod(self::pidfile(), 0600);
    }

    public static function isRunning(): bool {
        $r = self::readRecord();
        $router = self::readRouterRecord();
        return $r !== null && self::recordMatches($r) && $router !== null && self::recordMatches($router, 'codex-remote-router.php')
            && file_exists(self::historySocket()) && file_exists(self::controlDir() . '/router-control.sock');
    }

    // ---- start block -----------------------------------------------------------------

    public static function blockFile(): string { return self::controlDir() . '/blocked'; }

    /** The reason that a start is refused now, or null when a start may go on. */
    public static function blockedReason(?int $now = null, ?string $workspaceId = null): ?string {
        $now ??= time();
        if (self::$controlDirForTests === null && StorageMountService::isArrayStopping()) return 'The array is stopping.';
        $raw = @file_get_contents(self::blockFile());
        $d = is_string($raw) ? json_decode($raw, true) : null;
        // #1212: a workspace with its own upgrade block length is held from the start of the upgrade for that long, not for the server value.
        if (is_array($d) && (string)($d['reason'] ?? '') === 'upgrade' && $workspaceId !== null && $workspaceId !== '' && isset($d['at'])) {
            $own = CodexRemoteService::workspaceUpgradeBlockOverrides();
            if (array_key_exists($workspaceId, $own)) return ((int)$d['at'] + $own[$workspaceId] > $now) ? 'The plugin is upgrading.' : null;
        }
        if (is_array($d) && (int)($d['until'] ?? 0) > $now) {
            return 'The plugin is ' . ((string)($d['reason'] ?? '') === 'upgrade' ? 'upgrading.' : 'stopping the array.');
        }
        return null;
    }

    public static function block(string $reason): void {
        self::ensureControlDir();
        // #1201: the length of the upgrade block is a setting (default BLOCK_TTL_UPGRADE seconds).
        $ttl = $reason === 'upgrade' ? CodexRemoteService::upgradeBlockSeconds() : self::BLOCK_TTL_ARRAY_STOP;
        AtomicWriteService::writeJson(self::blockFile(), ['reason' => $reason === 'upgrade' ? 'upgrade' : 'array-stop', 'at' => time(), 'until' => time() + $ttl]);
    }

    /** The clock of the start path (a seam for the tests). */
    private static function now(): float {
        return self::$clockForTests !== null ? (float)(self::$clockForTests)() : microtime(true);
    }

    /** The installed Codex version, or an empty string when it is not known. */
    public static function installedCodexVersion(): string {
        if (self::$installedCodexVersionForTests !== null) return (string)(self::$installedCodexVersionForTests)();
        try { $v = AgentRegistry::getInstalledVersion(CodexRemoteService::AGENT_ID); }
        catch (\Throwable $e) { return ''; }
        return $v === '0.0.0' ? '' : $v;
    }

    /**
     * #1201: true when the Codex of a running workspace server is no longer the installed one, or when that cannot be proven.
     * A record that holds the version is compared with the installed version when both are known. Otherwise the identity of
     * the running binary decides (never file times: npm and squashfs keep old ones): the server's /proc/<pid>/exe must be the
     * same file (device and inode) as the installed binary. A deleted or unreadable exe, or any unknown, counts as changed.
     */
    public static function codexChangedSince(array $record): bool {
        $recorded = (string)($record['codex_version'] ?? '');
        if ($recorded !== '' && $recorded !== '0.0.0') {
            $current = self::installedCodexVersion();
            if ($current !== '') return $current !== $recorded;
        }
        return !self::runningBinaryIsInstalled($record);
    }

    /** @phpstan-impure it reads /proc */
    private static function runningBinaryIsInstalled(array $record): bool {
        $pid = (int)($record['pid'] ?? 0);
        $binary = (string)($record['binary'] ?? '');
        if ($pid <= 1 || $binary === '') return false;
        $exe = rtrim(self::$procRoot, '/') . '/' . $pid . '/exe';
        $target = @readlink($exe);
        if (!is_string($target) || $target === '' || str_ends_with($target, ' (deleted)')) return false;
        clearstatcache(true, $exe);
        clearstatcache(true, $binary);
        $running = @stat($exe);
        $installed = @stat($binary);
        return is_array($running) && is_array($installed) && $running['dev'] === $installed['dev'] && $running['ino'] === $installed['ino'];
    }

    /**
     * #1201: an install keeps a workspace app-server whose terminal runs. It stops the server when the setting says so for this
     * workspace, when the installed Codex changed, or when no terminal runs.
     */
    private static function upgradeKeepsWorkspaceServer(array $record): bool {
        $id = (string)($record['workspace_id'] ?? '');
        if (CodexRemoteService::upgradeStopsWorkspace($id)) return false;
        if (!self::workspaceRecordMatches($record) || self::codexChangedSince($record)) return false;
        // A terminal that cannot be proven running does not keep its server (the layer must not stay held).
        try { $running = (bool)ProcessManager::isRunning($id); }
        catch (\Throwable $e) { return false; }
        if ($running) self::markKeptForUpgrade($record);
        return $running;
    }

    /** Note in the record that an install kept this server on purpose; the gate smoke check reads the note. */
    private static function markKeptForUpgrade(array $record): void {
        $id = (string)($record['workspace_id'] ?? '');
        $record['kept_for_upgrade'] = time();
        self::writeWorkspaceRecord($id, $record);
    }

    public static function unblock(): void {
        @unlink(self::blockFile());
    }

    // ---- start -----------------------------------------------------------------------

    /**
     * Make sure that the managed app-server runs. Refuses while a stop or an upgrade is under way. The block is read
     * again after the lock is taken, so a start that began before a stop cannot start a server behind it.
     * @return array{ok:bool,started:bool,message:string,pid?:int}
     */
    public static function ensure(string $user): array {
        $why = self::blockedReason();
        if ($why !== null) return ['ok' => false, 'started' => false, 'message' => $why];
        $dir = self::ensureControlDir();
        self::agentTmpFolder(); // #1433: before the lock, see ensureWorkspace()
        $busy = false;
        $result = FileLock::run($dir . '/ctl.lock', 5.0, static function () use ($user): array {
            $again = self::blockedReason();
            if ($again !== null) return ['ok' => false, 'started' => false, 'message' => $again];
            self::pruneProxyRecords();
            $env = self::serverEnv($user);
            $record = self::readRecord();
            if ($record !== null && self::recordMatches($record)) {
                if (!self::probeReady(self::codexBinary(), $env)) {
                    $stopped = self::stopSharedServiceOnly();
                    if (!$stopped['ok']) return ['ok' => false, 'started' => false, 'message' => $stopped['message']];
                    $bin = self::codexBinary();
                    if (self::$spawnForTests === null && !is_executable($bin)) {
                        return ['ok' => false, 'started' => false, 'message' => 'Codex is not installed.'];
                    }
                    return self::startLocked($user, $bin);
                }
                $serverPid = self::recordListeningServer($env, (int)$record['pid']);
                return self::ensureRouterLocked($user, $serverPid, false);
            }
            if ($record !== null && self::sameProcessStart($record)) {
                return ['ok' => false, 'started' => false, 'message' => 'A recorded process is alive but its identity no longer matches.'];
            }
            if ($record !== null) @unlink(self::pidfile());
            $orphan = self::findHistoryServer($env['CODEX_HOME']);
            if ($orphan !== null) {
                $orphanRecord = self::historyServerRecord($orphan, $env);
                self::writeRecord($orphanRecord);
                $bin = self::codexBinary();
                if (self::probeReady($bin, $env)) {
                    return self::ensureRouterLocked($user, (int)$orphan['pid'], false);
                }
                $stopped = self::stopSharedServiceOnly();
                if (!$stopped['ok']) return ['ok' => false, 'started' => false, 'message' => $stopped['message']];
            }
            // #1080: a process that still holds the history socket is not ours (ours was adopted or stopped above).
            // A second server would fail with "control socket is already in use". Never signal it: report it.
            $foreign = self::historySocketListenerPids();
            if ($foreign !== []) {
                return ['ok' => false, 'started' => false,
                    'message' => 'Another process holds the Codex history socket and it is not the plugin\'s server. It was not stopped. Process ids: ' . implode(',', $foreign) . '.'];
            }
            $bin = self::codexBinary();
            if (self::$spawnForTests === null && !is_executable($bin)) {
                return ['ok' => false, 'started' => false, 'message' => 'Codex is not installed.'];
            }
            return self::startLocked($user, $bin);
        }, $busy);
        if ($busy || !is_array($result)) return ['ok' => false, 'started' => false, 'message' => 'Another start or stop is busy. Try again.'];
        return $result;
    }

    /** Start or reuse the private app-server owned by one shared workspace. */
    public static function ensureWorkspace(string $workspaceId, string $binary, string $user, string $cwd, array $runtimeEnv = [], ?string $envPath = null, ?array $policy = null, ?float $deadline = null): array {
        if (!preg_match('/^[A-Za-z0-9_.-]{1,128}$/D', $workspaceId) || $cwd === '' || !is_dir($cwd)) {
            return ['ok' => false, 'started' => false, 'message' => 'The workspace app-server inputs are not valid.'];
        }
        // The server owns the policy of a shared terminal. The caller passes the policy that CodexRemotePolicy mapped from the
        // terminal's own arguments; no caller means the plugin defaults.
        $sandbox = (string)($policy['sandbox'] ?? self::DEFAULT_SANDBOX);
        $approval = (string)($policy['approval'] ?? self::DEFAULT_APPROVAL);
        if (!in_array($sandbox, CodexRemotePolicy::SANDBOXES, true) || !in_array($approval, CodexRemotePolicy::APPROVALS, true)) {
            return ['ok' => false, 'started' => false, 'message' => 'The workspace app-server policy is not valid.'];
        }
        $why = self::blockedReason(null, $workspaceId);
        if ($why !== null) return ['ok' => false, 'started' => false, 'message' => $why];
        $dir = self::ensureControlDir();
        $envPath = $envPath !== null && $envPath !== '' ? $envPath : $cwd;
        // #1433: look up the private temporary folder before the lock. The helper can take up to 5 seconds; inside the lock
        // it would hold every other start. $deadline is an absolute time that the caller set, so this call still counts
        // against it. The recovery pass (CodexRemoteService::recoverMissingWorkspaceServers) therefore asks once BEFORE it
        // sets its deadline; this call then finds the answer in the cache and costs nothing.
        self::agentTmpFolder();
        $busy = false;
        // $deadline (microtime) bounds the whole call: the lock wait, the stop of an old server, the readiness wait and the cleanup stop.
        $lockWait = $deadline === null ? 5.0 : max(0.0, min(5.0, $deadline - self::now()));
        $result = FileLock::run($dir . '/ctl.lock', $lockWait, static function () use ($workspaceId, $binary, $user, $cwd, $runtimeEnv, $envPath, $sandbox, $approval, $deadline): array {
            $again = self::blockedReason(null, $workspaceId);
            if ($again !== null) return ['ok' => false, 'started' => false, 'message' => $again];
            if (!CodexRemoteService::enabled()) return ['ok' => false, 'started' => false, 'message' => 'ChatGPT Remote is off.'];
            if (!self::ensureWorkspaceSocketDir()) return ['ok' => false, 'started' => false, 'message' => 'The private workspace socket directory is unavailable.'];
            try { $socket = self::workspaceSocket($workspaceId); }
            catch (\LengthException) { return ['ok' => false, 'started' => false, 'message' => 'The workspace socket path is too long.']; }
            if (strlen('unix://' . $socket) > self::MAX_UNIX_SOCKET_ENDPOINT_BYTES) return ['ok' => false, 'started' => false, 'message' => 'The workspace socket path is too long.'];
            $home = self::pluginHome($user === '' ? 'root' : $user);
            // Match the terminal's effective environment without putting secrets in argv or logs.
            // proc_open receives this map as the child environment; the shell RUN_SCRIPT remains the TUI injector.
            $launchEnv = EnvService::buildLaunchEnv($envPath, CodexRemoteService::AGENT_ID, null, $workspaceId);
            $env = array_merge(self::serverEnv($user), $launchEnv, $runtimeEnv);
            $env['HOME'] = $home;
            $env['CODEX_HOME'] = $home . '/.codex';
            $env['PATH'] = rtrim($home, '/') . '/.local/bin:' . dirname($binary)
                . ':/usr/local/emhttp/plugins/unraid-aicliagents/bin:/usr/local/bin:/usr/bin:/bin';
            $env['LANG'] = (string)($runtimeEnv['LANG'] ?? 'en_US.utf8');
            foreach ($env as $key => $value) {
                if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D', (string)$key) || !is_scalar($value)) unset($env[$key]);
                else $env[$key] = (string)$value;
            }
            $pidfile = self::workspacePidfile($workspaceId);
            $recovery = self::recoverWorkspaceState($workspaceId, $binary, $home);
            if (empty($recovery['ok'])) return ['ok' => false, 'started' => false, 'message' => 'The previous workspace app-server state cannot be verified.'];
            $record = $recovery['record'];
            if ($record !== null && self::workspaceRecordMatches($record)) {
                $samePolicy = (string)($record['sandbox'] ?? self::DEFAULT_SANDBOX) === $sandbox && (string)($record['approval'] ?? self::DEFAULT_APPROVAL) === $approval;
                if ((string)($record['cwd'] ?? '') === $cwd && (string)($record['binary'] ?? '') === $binary && $samePolicy && self::probeWorkspaceReady($binary, $env, $socket)) {
                    return ['ok' => true, 'started' => false, 'message' => 'running', 'socket' => $socket];
                }
                if (!self::stopWorkspaceRecord($record, $pidfile, 3)) {
                    return ['ok' => false, 'started' => false, 'message' => 'The previous workspace app-server did not stop.'];
                }
            } elseif ($record !== null) {
                if (self::workspaceRecordIdentityAlive($record) || !self::archiveStaleWorkspaceSocket($socket)) {
                    return ['ok' => false, 'started' => false, 'message' => 'The previous workspace app-server identity cannot be verified.'];
                }
                if (!self::archiveWorkspaceArtifact($pidfile, 'stale')) return ['ok' => false, 'started' => false, 'message' => 'The previous workspace app-server record cannot be archived.'];
            }
            if (!is_executable($binary) && self::$workspaceSpawnForTests === null) {
                return ['ok' => false, 'started' => false, 'message' => 'The installed Codex binary is not available.'];
            }
            // #1201: the readiness wait needs its own window. When the pass budget cannot hold it, defer to the next pass.
            if ($deadline !== null && ($deadline - self::now()) < self::WORKSPACE_READY_TIMEOUT_SECONDS + 1.0) {
                return ['ok' => false, 'started' => false, 'deferred' => true, 'message' => 'Too little time is left in this pass to start the workspace app-server. It is tried again in the next pass.'];
            }
            @mkdir($env['CODEX_HOME'], 0700, true);
            @chmod(self::ensureControlDir(), 0700);
            $log = self::controlDir() . '/workspace-' . self::workspaceHash($workspaceId) . '.log';
            $pid = self::$workspaceSpawnForTests !== null
                ? (self::$workspaceSpawnForTests)($binary, $env, $log, $cwd, $socket, $sandbox, $approval)
                : self::spawnWorkspace($binary, $env, $log, $cwd, $socket, $sandbox, $approval);
            if ($pid === null || $pid <= 1) return ['ok' => false, 'started' => false, 'message' => 'The workspace app-server did not start.'];
            $identity = null;
            for ($i = 0; $i < 20 && $identity === null; $i++) {
                $identity = self::identity($pid);
                if ($identity === null) usleep(self::READY_SLEEP_US / 2);
            }
            if ($identity === null) return ['ok' => false, 'started' => false, 'message' => 'The workspace app-server exited at once.'];
            $record = ['workspace_id' => $workspaceId, 'pid' => $pid, 'start' => $identity['start'], 'home' => $env['HOME'],
                'codex_home' => $env['CODEX_HOME'], 'cwd' => $cwd, 'binary' => $binary, 'socket' => $socket, 'started' => time(),
                'sandbox' => $sandbox, 'approval' => $approval, 'codex_version' => self::installedCodexVersion()];
            self::writeWorkspaceRecord($workspaceId, $record);
            // #1201: the readiness wait keeps its own full window. The pass deadline no longer shortens it.
            $readyDeadline = self::now() + self::WORKSPACE_READY_TIMEOUT_SECONDS;
            for ($i = 0; $i < self::READY_TRIES && self::now() < $readyDeadline; $i++) {
                if (self::workspaceRecordMatches($record) && self::probeWorkspaceReady($binary, $env, $socket)) {
                    @chmod($socket, 0600);
                    return ['ok' => true, 'started' => true, 'message' => 'started', 'socket' => $socket];
                }
                if (!self::workspaceRecordMatches($record)) break;
                usleep(self::READY_SLEEP_US);
            }
            $cleanup = $deadline === null ? self::STOP_BUDGET_SECONDS : max(3, min(self::STOP_BUDGET_SECONDS, (int)ceil($deadline - self::now())));
            // #1201: this call started the process, so its pid and start time prove it even before the exec shows the server command.
            self::stopWorkspaceRecord($record, self::workspacePidfile($workspaceId), $cleanup, true);
            return ['ok' => false, 'started' => false, 'message' => 'The workspace app-server did not become ready.'];
        }, $busy);
        if ($busy || !is_array($result)) return ['ok' => false, 'started' => false, 'message' => 'Another start or stop is busy. Try again.'];
        return $result;
    }

    /** The policy that a workspace server runs with when the caller gives none: the plugin defaults of a Codex terminal. */
    public const DEFAULT_SANDBOX = 'danger-full-access';
    public const DEFAULT_APPROVAL = 'on-request';

    /** The root options pin approval and sandbox to the policy of the terminal's own arguments, and pin self-update off. */
    public static function workspaceServerCommand(string $binary, string $socket, string $sandbox = self::DEFAULT_SANDBOX, string $approval = self::DEFAULT_APPROVAL): array {
        return [$binary, '-c', 'sandbox_mode=' . $sandbox, '-c', 'approval_policy=' . $approval, '-c', 'check_for_update_on_startup=false',
            'app-server', '--listen', 'unix://' . $socket];
    }

    /** The sandbox and approval that the recorded workspace server runs with, or null when no live record exists. */
    public static function workspacePolicy(string $workspaceId): ?array {
        $record = self::readWorkspaceRecord($workspaceId);
        if ($record === null || !self::workspaceRecordMatches($record)) return null;
        // A record without its own pair (a server from before the pair was recorded) has an unknown policy: null, so the router
        // refuses and the workspace gets no phone route until its terminal starts again. Nothing is filled in with defaults.
        $sandbox = (string)($record['sandbox'] ?? '');
        $approval = (string)($record['approval'] ?? '');
        if (!in_array($sandbox, CodexRemotePolicy::SANDBOXES, true) || !in_array($approval, CodexRemotePolicy::APPROVALS, true)) return null;
        return ['sandbox' => $sandbox, 'approval' => $approval];
    }

    /** @var array{key:string,at:float,dir:?string}|null the last answer of the helper (one run serves a minute) */
    private static ?array $agentTmpCache = null;
    /** How long one answer of agent-tmp.sh codex is used again, in seconds. */
    public const AGENT_TMP_CACHE_SECONDS = 60.0;

    /**
     * #1433: set only for the two starts that go through the proxy bin/codex (the readiness probe and the history server). The proxy
     * then runs no helper of its own, also when the lookup here failed: the probe allows 2 seconds and the helper up to 5. The
     * proxy unsets it before it runs Codex, so no agent tool sees it. Never part of serverEnv, which also reaches the native binary.
     */
    public const AGENT_TMP_MARKER = 'AICLI_AGENT_TMP_CHECKED';

    /** @var list<resource> helpers that did not end after the kill; PHP closes them (and waits) only at the end of the process */
    // @phpstan-ignore-next-line Only written on purpose: keeping the handle is what stops PHP from waiting for the child.
    private static array $unreapedHelpers = [];

    public static function resetAgentTmpCache(): void { self::$agentTmpCache = null; }

    /**
     * #1433 (GitHub PR #56 by Joly0): the private temporary folder of scripts/agent-tmp.sh codex for the account that runs
     * PHP, or null. Codex warns when its home lies under the temporary folder of the host, and every agent home is under /tmp.
     * One run of the helper serves a minute (a failure too, so a hung helper costs its limit once, not at each call). A
     * folder that is gone is looked up again. The callers that hold the control lock call this before they take it.
     */
    public static function agentTmpFolder(): ?string {
        $helper = self::$agentTmpHelperForTests ?? dirname(__DIR__, 2) . '/scripts/agent-tmp.sh';
        $key = $helper . '|' . (string)getenv('AICLI_STATE_ROOT') . '|' . (string)getenv('AICLI_FLASH_ROOT');
        $now = microtime(true);
        $c = self::$agentTmpCache;
        if ($c !== null && $c['key'] === $key && ($now - $c['at']) < self::AGENT_TMP_CACHE_SECONDS && ($c['dir'] === null || is_dir($c['dir']))) {
            return $c['dir'];
        }
        $dir = is_file($helper) ? self::runAgentTmpHelper($helper) : null;
        self::$agentTmpCache = ['key' => $key, 'at' => microtime(true), 'dir' => $dir];
        return $dir;
    }

    /** Run the helper with a time limit and read one absolute, existing folder from it. */
    private static function runAgentTmpHelper(string $helper): ?string {
        $limit = self::$agentTmpSecondsForTests ?? self::AGENT_TMP_SECONDS;
        $proc = @proc_open(['/bin/bash', $helper, 'codex'], [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'a']], $io);
        if (!is_resource($proc)) return null;
        stream_set_blocking($io[1], false);
        $out = '';
        $deadline = microtime(true) + $limit;
        $done = false;
        while (microtime(true) < $deadline) {
            $chunk = fread($io[1], 4096);
            if (is_string($chunk) && $chunk !== '') $out .= $chunk;
            if (strlen($out) > 4096) break;
            if (feof($io[1])) { $done = true; break; }
            $r = [$io[1]]; $w = null; $x = null;
            @stream_select($r, $w, $x, 0, 50000);
        }
        fclose($io[1]);
        if (!$done) {
            @proc_terminate($proc, 9);
            // proc_close waits for the child; a helper that hangs on a mount can stay in the kernel after the kill. Wait 0.5 second at
            // most, then keep the handle (PHP closes it at the end of the process) so this call returns in time.
            $end = microtime(true) + 0.5;
            while (microtime(true) < $end && proc_get_status($proc)['running']) usleep(20000);
            if (proc_get_status($proc)['running']) self::$unreapedHelpers[] = $proc; else proc_close($proc);
            return null;
        }
        if (proc_close($proc) !== 0) return null;
        $tmp = rtrim($out, "\n");
        if ($tmp === '' || $tmp[0] !== '/' || str_contains($tmp, "\n") || str_contains($tmp, "\0") || !is_dir($tmp)) return null;
        return $tmp;
    }

    /**
     * A TMPDIR of '', unset or /tmp gets the private folder; a TMPDIR that the person set stays. On any problem the
     * environment is returned as it was, so a start never fails or waits long because of this. Only TMPDIR can change.
     * @param array<string,string> $env
     * @return array<string,string>
     */
    public static function withAgentTmp(array $env): array {
        $current = rtrim((string)($env['TMPDIR'] ?? ''), '/');
        if ($current !== '' && $current !== '/tmp') return $env;
        $dir = self::agentTmpFolder();
        if ($dir !== null) $env['TMPDIR'] = $dir;
        return $env;
    }

    private static function spawnWorkspace(string $binary, array $env, string $log, string $cwd, string $socket, string $sandbox = self::DEFAULT_SANDBOX, string $approval = self::DEFAULT_APPROVAL): ?int {
        $setsid = is_executable('/usr/bin/setsid') ? '/usr/bin/setsid' : (is_executable('/bin/setsid') ? '/bin/setsid' : null);
        $cmd = $setsid !== null ? [$setsid] : [];
        array_push($cmd, ...self::workspaceServerCommand($binary, $socket, $sandbox, $approval));
        // The server does not start from the run script. Resolve the folder before the spawn, so the command, the
        // tracked pid and every other variable stay as they are.
        $env = self::withAgentTmp($env);
        $old = umask(077);
        $pipes = [];
        $proc = @proc_open($cmd, [0 => ['file', '/dev/null', 'r'], 1 => ['file', $log, 'a'], 2 => ['file', $log, 'a']], $pipes, $cwd, $env);
        umask($old);
        if (!is_resource($proc)) return null;
        return (int)proc_get_status($proc)['pid'] ?: null;
    }

    private static function probeWorkspaceReady(string $binary, array $env, string $socket): bool {
        if (self::$workspaceReadyProbeForTests !== null) return (bool)(self::$workspaceReadyProbeForTests)($binary, $env, $socket);
        return self::workspaceSocketReady($socket);
    }

    /** Test whether the app-server accepts a Unix socket connection without starting a proxy client. */
    public static function workspaceSocketReady(string $socket, float $timeoutSeconds = 0.2): bool {
        if ($socket === '' || $socket[0] !== '/' || str_contains($socket, "\0")) return false;
        $timeoutSeconds = max(0.01, min(1.0, $timeoutSeconds));
        $errno = 0;
        $error = '';
        $client = @stream_socket_client('unix://' . $socket, $errno, $error, $timeoutSeconds, STREAM_CLIENT_CONNECT);
        if (!is_resource($client)) return false;
        fclose($client);
        return true;
    }

    /** @var (callable(string):?bool)|null test seam: fn(workspaceId): true when a turn runs, false when idle, null when unknown */
    public static $workspaceTurnActiveForTests = null;

    /**
     * #1175: does a turn run on the shared server of this workspace? The probe opens its own connection, lists the loaded
     * threads and reads each one's status without turns. It subscribes to nothing and starts nothing.
     * True: some thread is active (a turn, an approval or an input request is open). False: every loaded thread is idle or
     * not loaded. Null: it could not be told (no server, no answer in time, an unexpected answer): the caller treats that as busy.
     */
    public static function workspaceTurnActive(string $workspaceId, float $timeoutSeconds = 4.0): ?bool {
        if (self::$workspaceTurnActiveForTests !== null) return (self::$workspaceTurnActiveForTests)($workspaceId);
        try { $socket = self::workspaceSocket($workspaceId); } catch (\Throwable) { return null; }
        if (!self::isWorkspaceSocketEndpoint($socket)) return null;
        $deadline = microtime(true) + max(0.5, $timeoutSeconds);
        $errno = 0; $error = '';
        $client = @stream_socket_client('unix://' . $socket, $errno, $error, 1.0, STREAM_CLIENT_CONNECT);
        if (!is_resource($client)) return null;
        try {
            stream_set_blocking($client, false);
            $key = base64_encode(random_bytes(16));
            if (@fwrite($client, CodexRemoteRouter::websocketUpgradeRequest($key)) === false) return null;
            $buffer = '';
            while (!str_contains($buffer, "\r\n\r\n")) {
                if (microtime(true) > $deadline || strlen($buffer) > 16384) return null;
                $chunk = @fread($client, 4096);
                if (is_string($chunk) && $chunk !== '') $buffer .= $chunk; else usleep(20000);
            }
            $split = strpos($buffer, "\r\n\r\n") + 4;
            $headers = substr($buffer, 0, $split);
            $buffer = substr($buffer, $split);
            if (!CodexRemoteRouter::websocketUpgradeAccepted($headers, $key)) return null;
            $fragment = ''; $fragmentOpcode = 0; $nextId = 1;
            $send = static function (array $message) use ($client): bool {
                $frame = CodexRemoteRouter::websocketClientFrame((string)json_encode($message, JSON_UNESCAPED_SLASHES), 1);
                return $frame !== '' && @fwrite($client, $frame) !== false;
            };
            $call = static function (string $method, array $params) use (&$buffer, &$fragment, &$fragmentOpcode, &$nextId, $client, $deadline, $send): ?array {
                $id = 'aicli-idle-' . $nextId++;
                if (!$send(['jsonrpc' => '2.0', 'id' => $id, 'method' => $method, 'params' => $params === [] ? new \stdClass() : $params])) return null;
                while (microtime(true) < $deadline) {
                    $messages = CodexRemoteRouter::decodeWebSocketServerFrames($buffer, $fragment, $fragmentOpcode, 1048576);
                    if ($messages === null) return null;
                    foreach ($messages as $m) {
                        $d = json_decode($m['payload'], true);
                        if (is_array($d) && ($d['id'] ?? null) === $id) return array_key_exists('error', $d) ? null : (array)($d['result'] ?? []);
                    }
                    $chunk = @fread($client, 65536);
                    if (is_string($chunk) && $chunk !== '') $buffer .= $chunk; else usleep(20000);
                }
                return null;
            };
            if ($call('initialize', ['clientInfo' => ['name' => 'aicli-policy-probe', 'title' => null, 'version' => '1']]) === null) return null;
            $send(['jsonrpc' => '2.0', 'method' => 'initialized']);
            $loaded = $call('thread/loaded/list', []);
            if ($loaded === null || !is_array($loaded['data'] ?? null)) return null;
            foreach ($loaded['data'] as $threadId) {
                if (!is_string($threadId) || $threadId === '') return null;
                $read = $call('thread/read', ['threadId' => $threadId, 'includeTurns' => false]);
                $type = is_array($read) ? ($read['thread']['status']['type'] ?? null) : null;
                if (!is_string($type)) return null;
                if ($type === 'active') return true;
            }
            return false;
        } catch (\Throwable) {
            return null;
        } finally {
            @fclose($client);
        }
    }

    private static function writeWorkspaceRecord(string $workspaceId, array $record): void {
        AtomicWriteService::writeJson(self::workspacePidfile($workspaceId), $record);
        @chmod(self::workspacePidfile($workspaceId), 0600);
    }

    public static function stopWorkspace(string $workspaceId, int $budgetSeconds = self::STOP_BUDGET_SECONDS): array {
        $record = self::readWorkspaceRecord($workspaceId);
        if ($record === null) {
            if (file_exists(self::workspacePidfile($workspaceId))) {
                return ['ok' => false, 'stopped' => [], 'left' => [], 'message' => 'The workspace app-server record cannot be verified.'];
            }
            $socket = self::workspaceSocket($workspaceId);
            // #1202: with no socket folder the socket is definitely absent. (Without this the check below could not tell "absent" from
            // "cannot look", and a plain stop of a workspace with no app-server logged that an unrecorded server still owned the socket.)
            $dir = dirname($socket);
            clearstatcache(true, $dir);
            $dirGone = @lstat($dir) === false && self::workspacePathDefinitelyAbsent($dir);
            if ($dirGone && self::workspaceSocketHasLiveOwner($socket) === false) {
                @unlink(self::workspaceLaunchFile($workspaceId));
                return ['ok' => true, 'stopped' => [], 'left' => [], 'message' => 'stopped'];
            }
            if (!self::canRemoveStaleWorkspaceSocket($socket)) {
                return ['ok' => false, 'stopped' => [], 'left' => [], 'message' => 'An unrecorded workspace app-server still owns the socket.'];
            }
            if (is_link($socket) || file_exists($socket)) @unlink($socket);
            @unlink(self::workspaceLaunchFile($workspaceId));
            return ['ok' => true, 'stopped' => [], 'left' => [], 'message' => 'stopped'];
        }
        $result = self::stopWorkspaceRecord($record, self::workspacePidfile($workspaceId), $budgetSeconds);
        if (!empty($result['ok'])) @unlink(self::workspaceLaunchFile($workspaceId));
        return $result;
    }

    /** Stop recorded workspace servers whose terminal session is gone, after a brief launch grace period. */
    public static function stopOrphanedWorkspaceServers(?callable $runningCheck = null, ?int $now = null): array {
        $now ??= time();
        $stopped = [];
        $failed = [];
        $busy = false;
        $result = FileLock::run(self::ensureControlDir() . '/ctl.lock', 5.0, static function () use ($runningCheck, $now, &$stopped, &$failed): bool {
            foreach ((array)glob(self::controlDir() . '/workspace-*.pid') as $file) {
                $raw = @file_get_contents($file);
                $record = is_string($raw) ? json_decode($raw, true) : null;
                $workspaceId = is_array($record) ? (string)($record['workspace_id'] ?? '') : '';
                if (!is_array($record) || !preg_match('/^[A-Za-z0-9_.-]{1,128}$/D', $workspaceId)
                    || self::workspacePidfile($workspaceId) !== $file || (string)($record['socket'] ?? '') !== self::workspaceSocket($workspaceId)) {
                    continue;
                }
                $started = (int)($record['started'] ?? 0);
                if ($started <= 0 || $now - $started < self::ORPHAN_WORKSPACE_GRACE_SECONDS) continue;
                try {
                    $running = $runningCheck !== null ? (bool)$runningCheck($workspaceId) : ProcessManager::isRunning($workspaceId);
                } catch (\Throwable $e) {
                    continue;
                }
                if ($running) continue;
                $stop = self::stopWorkspaceRecord($record, $file, 3);
                if (!empty($stop['ok'])) {
                    @unlink(self::workspaceLaunchFile($workspaceId));
                    $stopped[] = $workspaceId;
                } else $failed[$workspaceId] = (string)($stop['message'] ?? 'The workspace app-server did not stop.');
            }
            return true;
        }, $busy);
        if ($busy || $result !== true) return ['ok' => false, 'stopped' => [], 'failed' => ['lock' => 'Workspace app-server cleanup is busy.']];
        foreach ($failed as $workspaceId => $message) {
            LogService::log("Orphaned Codex app-server did not stop for workspace $workspaceId: $message", LogService::LOG_ERROR, 'CodexRemoteProcess');
        }
        return ['ok' => $failed === [], 'stopped' => $stopped, 'failed' => $failed];
    }

    /**
     * The process of a workspace record still runs. $justSpawned also accepts a process that shows only the pid and start time.
     * @phpstan-impure it reads /proc, so two calls can differ
     */
    private static function workspaceStopTargetAlive(array $record, bool $justSpawned): bool {
        return self::workspaceRecordMatches($record) || ($justSpawned && self::workspaceRecordIdentityAlive($record));
    }

    private static function stopWorkspaceRecord(array $record, string $file, int $budgetSeconds, bool $justSpawned = false): array {
        $pid = (int)($record['pid'] ?? 0);
        // $justSpawned (#1201): the caller started this process in the same call. Its pid and start time are the proof, so the
        // stop works before the exec shows the server command line.
        if (!self::workspaceStopTargetAlive($record, $justSpawned)) {
            if (self::workspaceRecordIdentityAlive($record) || !self::archiveStaleWorkspaceSocket((string)($record['socket'] ?? ''))) {
                return ['ok' => false, 'stopped' => [], 'left' => [$pid], 'message' => 'The workspace app-server identity cannot be verified. Process id: ' . $pid . '.'];
            }
            @unlink($file);
            return ['ok' => true, 'stopped' => [], 'left' => [], 'message' => 'stopped'];
        }
        self::signal($pid, 15);
        $deadline = microtime(true) + max(1, $budgetSeconds);
        while (self::workspaceStopTargetAlive($record, $justSpawned) && microtime(true) < $deadline) usleep(100000);
        if (self::workspaceStopTargetAlive($record, $justSpawned)) self::signal($pid, 9);
        $deadline = microtime(true) + 3.0;
        while (self::workspaceStopTargetAlive($record, $justSpawned) && microtime(true) < $deadline) usleep(100000);
        if (self::workspaceStopTargetAlive($record, $justSpawned)) return ['ok' => false, 'stopped' => [], 'left' => [$pid], 'message' => 'The workspace app-server did not exit. Process id: ' . $pid . '.'];
        if (!self::archiveStaleWorkspaceSocket((string)($record['socket'] ?? ''))) {
            return ['ok' => false, 'stopped' => [$pid], 'left' => [], 'message' => 'The workspace app-server stopped, but its socket owner cannot be proven dead.'];
        }
        @unlink($file);
        return ['ok' => true, 'stopped' => [$pid], 'left' => [], 'message' => 'stopped'];
    }

    /** @return array{ok:bool,started:bool,message:string,pid?:int} */
    private static function startLocked(string $user, string $bin): array {
        $env = self::serverEnv($user);
        @mkdir($env['CODEX_HOME'], 0700, true);
        $log = self::controlDir() . '/app-server.log';
        $pid = self::$spawnForTests !== null ? (self::$spawnForTests)($bin, $env, $log) : self::spawn($bin, $env, $log);
        if ($pid === null || $pid <= 1) return ['ok' => false, 'started' => false, 'message' => 'The Codex app-server did not start.'];
        // The start time can be read a moment after the spawn. Poll briefly: the process exists already.
        $id = null;
        for ($i = 0; $i < 20 && $id === null; $i++) {
            $id = self::identity($pid);
            if ($id === null) usleep(self::READY_SLEEP_US / 2);
        }
        if ($id === null) return ['ok' => false, 'started' => false, 'message' => 'The Codex app-server exited at once.'];
        self::writeRecord(self::historyServerRecord(
            ['pid' => $pid, 'start' => $id['start'], 'cmdline' => $id['cmdline']],
            $env
        ));
        for ($i = 0; $i < self::READY_TRIES; $i++) {
            if (self::probeReady($bin, $env)) {
                $serverPid = self::recordListeningServer($env, $pid);
                return self::ensureRouterLocked($user, $serverPid, true);
            }
            if (!self::recordMatches(['pid' => $pid, 'start' => $id['start'], 'codex_home' => $env['CODEX_HOME'], 'listen' => 'unix://' . self::historySocket()])) break;
            usleep(self::READY_SLEEP_US);
        }
        // Never leave a server that is not ready: stop what we just started.
        self::stopSharedServiceOnly();
        return ['ok' => false, 'started' => false, 'message' => 'The Codex app-server did not become ready.'];
    }

    /** One readiness check through the history socket. */
    private static function probeReady(string $bin, array $env): bool {
        if (self::$readyProbeForTests !== null) return (bool)(self::$readyProbeForTests)($bin, $env);
        $pipes = [];
        $env[self::AGENT_TMP_MARKER] = '1';
        $proc = @proc_open([$bin, 'app-server', 'proxy', '--sock', self::historySocket()], [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes, '/', $env);
        if (!is_resource($proc)) return false;
        $deadline = microtime(true) + 2.0;
        while (microtime(true) < $deadline) {
            $st = proc_get_status($proc);
            if (!$st['running']) {
                $code = (int)$st['exitcode'];
                proc_close($proc);
                return $code === 0;
            }
            usleep(50000);
        }
        proc_terminate($proc);
        proc_close($proc);
        return false;
    }

    /** Start the server with fixed arguments, in its own session, with stdin, stdout and stderr off the SSH channel. */
    private static function spawn(string $bin, array $env, string $log): ?int {
        $setsid = is_executable('/usr/bin/setsid') ? '/usr/bin/setsid' : (is_executable('/bin/setsid') ? '/bin/setsid' : null);
        $cmd = ($setsid !== null ? [$setsid] : []);
        // Self-update is off (the plugin owns the Codex version): the same -c override that the workspaces use.
        array_push($cmd, $bin, '-c', 'check_for_update_on_startup=false', 'app-server', '--listen', 'unix://' . self::historySocket());
        $env[self::AGENT_TMP_MARKER] = '1';
        $old = umask(077);
        $pipes = [];
        $proc = @proc_open($cmd, [0 => ['file', '/dev/null', 'r'], 1 => ['file', $log, 'a'], 2 => ['file', $log, 'a']], $pipes, self::pluginHomeFromEnv($env), $env);
        umask($old);
        if (!is_resource($proc)) return null;
        $st = proc_get_status($proc);
        // Do not proc_close: it waits for the child. The child lives on after this process ends.
        return (int)$st['pid'] ?: null;
    }

    private static function pluginHomeFromEnv(array $env): string {
        $h = (string)($env['HOME'] ?? '/');
        return is_dir($h) ? $h : '/';
    }

    /** @param array{pid:int,start:string,cmdline:string} $identity */
    private static function historyServerRecord(array $identity, array $env): array {
        return [
            'pid' => $identity['pid'], 'start' => $identity['start'],
            'codex_home' => $env['CODEX_HOME'], 'home' => $env['HOME'],
            'listen' => 'unix://' . self::historySocket(), 'started' => time(),
        ];
    }

    /** Prefer the process that owns the ready listener over its Bash launcher. */
    private static function recordListeningServer(array $env, int $fallbackPid): int {
        $listener = self::findHistoryServer((string)$env['CODEX_HOME']);
        if ($listener === null) return $fallbackPid;
        $pid = (int)$listener['pid'];
        if ($pid !== $fallbackPid) self::writeRecord(self::historyServerRecord($listener, $env));
        return $pid;
    }

    /** Start the phone router after the history server is ready. */
    private static function ensureRouterLocked(string $user, int $serverPid, bool $serverStarted): array {
        $record = self::readRouterRecord();
        if ($record !== null && self::recordMatches($record, 'codex-remote-router.php')) {
            if (file_exists(self::controlDir() . '/router-control.sock')) {
                return ['ok' => true, 'started' => $serverStarted, 'message' => 'running', 'pid' => $serverPid, 'router_pid' => (int)$record['pid']];
            }
            if (!self::stopRouterForReplacement($record)) {
                return ['ok' => false, 'started' => false, 'message' => 'The phone router is running but not ready to accept connections.'];
            }
        }
        if ($record !== null && !self::recordMatches($record, 'codex-remote-router.php')) @unlink(self::routerPidfile());
        @unlink(self::controlDir() . '/router-control.sock');
        $env = self::serverEnv($user);
        // #1075: the command-line PHP; the web server's own binary is php-fpm, which cannot run the router (#880).
        $php = UtilityService::cliPhpBinary();
        $log = self::controlDir() . '/router.log';
        $pid = self::$routerSpawnForTests !== null
            ? (self::$routerSpawnForTests)($php, $env, $log)
            : self::spawnRouter($php, self::routerScript(), $user, $env, $log);
        if ($pid === null || $pid <= 1) {
            self::stopSharedServiceOnly();
            return ['ok' => false, 'started' => false, 'message' => 'The phone router did not start.'];
        }
        $id = null;
        for ($i = 0; $i < 20 && $id === null; $i++) {
            $id = self::identity($pid);
            if ($id === null) usleep(self::READY_SLEEP_US / 2);
        }
        if ($id === null) {
            self::stopSharedServiceOnly();
            return ['ok' => false, 'started' => false, 'message' => 'The phone router exited at once.'];
        }
        self::writeRouterRecord(['pid' => $pid, 'start' => $id['start'], 'started' => time()]);
        for ($i = 0; $i < self::READY_TRIES; $i++) {
            if (file_exists(self::controlDir() . '/router-control.sock') && self::recordMatches(['pid' => $pid, 'start' => $id['start']], 'codex-remote-router.php')) {
                return ['ok' => true, 'started' => $serverStarted, 'message' => 'started', 'pid' => $serverPid, 'router_pid' => $pid];
            }
            if (!self::recordMatches(['pid' => $pid, 'start' => $id['start']], 'codex-remote-router.php')) break;
            usleep(self::READY_SLEEP_US);
        }
        self::stopSharedServiceOnly();
        return ['ok' => false, 'started' => false, 'message' => 'The phone router did not become ready.'];
    }

    /** Stop only a recorded router whose process identity still matches before replacing its missing socket. */
    private static function stopRouterForReplacement(array $record): bool {
        if (!self::recordMatches($record, 'codex-remote-router.php')) {
            @unlink(self::routerPidfile());
            return true;
        }
        $pid = (int)$record['pid'];
        self::signal($pid, 15);
        $deadline = microtime(true) + 3.0;
        while (self::recordMatches($record, 'codex-remote-router.php') && microtime(true) < $deadline) usleep(100000);
        if (self::recordMatches($record, 'codex-remote-router.php')) self::signal($pid, 9);
        $deadline = microtime(true) + 2.0;
        while (self::recordMatches($record, 'codex-remote-router.php') && microtime(true) < $deadline) usleep(100000);
        if (self::recordMatches($record, 'codex-remote-router.php')) return false;
        @unlink(self::routerPidfile());
        @unlink(self::controlDir() . '/router-control.sock');
        return true;
    }

    private static function spawnRouter(string $php, string $script, string $user, array $env, string $log): ?int {
        if (!is_file($script) || !is_executable($php)) return null;
        $setsid = is_executable('/usr/bin/setsid') ? '/usr/bin/setsid' : (is_executable('/bin/setsid') ? '/bin/setsid' : null);
        $cmd = $setsid !== null ? [$setsid] : [];
        array_push($cmd, $php, '-d', 'display_errors=0', $script, 'run', $user);
        $old = umask(077);
        $pipes = [];
        $proc = @proc_open($cmd, [0 => ['file', '/dev/null', 'r'], 1 => ['file', $log, 'a'], 2 => ['file', $log, 'a']], $pipes, self::pluginHomeFromEnv($env), $env);
        umask($old);
        if (!is_resource($proc)) return null;
        return (int)proc_get_status($proc)['pid'] ?: null;
    }

    private static function writeRouterRecord(array $record): void {
        self::ensureControlDir();
        AtomicWriteService::writeJson(self::routerPidfile(), $record);
        @chmod(self::routerPidfile(), 0600);
    }

    /** @return array<string,mixed>|null */
    private static function readRouterRecord(): ?array {
        $raw = @file_get_contents(self::routerPidfile());
        $record = is_string($raw) ? json_decode($raw, true) : null;
        return is_array($record) && (int)($record['pid'] ?? 0) > 1 ? $record : null;
    }

    // ---- stop ------------------------------------------------------------------------

    /**
     * R9, R10, R11: the bounded stop. It first writes the start block, then takes the lock, so a start that runs at the
     * same time loses. It stops the proxies and the server. Returns what is left.
     * @return array{ok:bool,stopped:list<int>,left:list<int>,message:string}
     */
    public static function stop(string $reason, int $budgetSeconds = self::STOP_BUDGET_SECONDS): array {
        // The reason 'disabled' (the master switch went off) writes no block: the switch itself refuses a start, and a person who
        // turns it on again must not wait for a block to expire.
        if ($reason !== 'disabled') self::block($reason);
        $busy = false;
        $r = FileLock::run(self::ensureControlDir() . '/ctl.lock', 5.0,
            static fn(): array => self::stopRecorded($budgetSeconds, true, $reason), $busy);
        if ($busy || !is_array($r)) {
            // The lock is held by a start. The block marker is set, so that start ends at its next check. Stop without the lock.
            $r = self::stopRecorded($budgetSeconds, false, $reason);
        }
        return $r;
    }

    /** @return array{ok:bool,stopped:list<int>,left:list<int>,message:string} */
    /**
     * #1108: stop the history server, the router and the phone proxies after a failed start or check. Workspace servers
     * and their launch records stay: a workspace keeps its own server while the shared service restarts.
     */
    private static function stopSharedServiceOnly(): array {
        LogService::log('Codex Remote restarts the shared service only; workspace servers keep running (#1108).', LogService::LOG_INFO, 'CodexRemoteProcess');
        return self::stopRecorded(self::STOP_BUDGET_SECONDS, false, '', false);
    }

    private static function stopRecorded(int $budgetSeconds, bool $removeHistorySocket = true, string $reason = '', bool $workspaces = true): array {
        $targets = [];
        $unverifiedWorkspaceRecords = [];
        $router = self::readRouterRecord();
        if ($router !== null) $targets[] = ['rec' => $router, 'needle' => 'codex-remote-router.php', 'file' => self::routerPidfile()];
        foreach (self::proxyRecords() as $file => $rec) {
            $targets[] = ['rec' => $rec, 'needle' => null, 'file' => $file];
        }
        // #1108: a repair of the shared service (history server, router) never stops a workspace server.
        if ($workspaces) foreach ((array)glob(self::controlDir() . '/workspace-*.pid') as $file) {
            $raw = @file_get_contents($file);
            $record = is_string($raw) ? json_decode($raw, true) : null;
            if (!is_array($record) || !preg_match('/^[A-Za-z0-9_.-]{1,128}$/D', (string)($record['workspace_id'] ?? ''))
                || self::workspacePidfile((string)$record['workspace_id']) !== $file
                || (string)($record['socket'] ?? '') !== self::workspaceSocket((string)$record['workspace_id'])) {
                // Keep an unparseable record and socket for operator review. Do not guess which process they describe.
                $unverifiedWorkspaceRecords[] = basename($file);
                continue;
            }
            if ($reason === 'upgrade' && self::upgradeKeepsWorkspaceServer($record)) {
                LogService::log('An install keeps the Codex app-server of workspace ' . (string)$record['workspace_id'] . ': its terminal runs and Codex did not change (#1201).', LogService::LOG_INFO, 'CodexRemoteProcess');
                continue;
            }
            $targets[] = ['rec' => $record, 'needle' => null, 'file' => $file, 'workspace' => true, 'socket' => (string)$record['socket']];
        }
        $server = self::readRecord();
        if ($server !== null && !self::sameProcessStart($server)) {
            @unlink(self::pidfile());
            $server = null;
        }
        if ($server === null) {
            $user = (string)(ConfigService::getConfig()['user'] ?? 'root');
            $env = self::serverEnv($user === '' ? 'root' : $user);
            $orphan = self::findHistoryServer($env['CODEX_HOME']);
            if ($orphan !== null) {
                $server = self::historyServerRecord($orphan, $env);
                self::writeRecord($server);
            }
        }
        if ($server !== null) $targets[] = ['rec' => $server, 'needle' => 'app-server', 'file' => self::pidfile()];
        $stopped = [];
        $live = [];
        $unverified = [];
        foreach ($targets as $t) {
            if (self::targetMatches($t)) {
                $live[] = $t;
            } elseif (!empty($t['workspace']) && (self::workspaceRecordIdentityAlive((array)$t['rec'])
                || !self::archiveStaleWorkspaceSocket((string)$t['socket']))) {
                // A live but mismatched PID or a listening socket needs operator review. Do not unlink either.
                $unverifiedWorkspaceRecords[] = basename((string)$t['file']);
            } elseif (self::sameProcessStart((array)$t['rec'])) {
                $unverified[] = $t;
            } else {
                @unlink($t['file']);
            }
        }
        foreach ($live as $t) self::signal((int)$t['rec']['pid'], 15);
        $deadline = microtime(true) + max(1, $budgetSeconds);
        $left = $live;
        while ($left !== [] && microtime(true) < $deadline) {
            $left = array_values(array_filter($left, static fn(array $t): bool => self::targetMatches($t)));
            if ($left !== []) usleep(100000);
        }
        // Still alive after the budget: one hard signal, only for a process whose identity still matches.
        foreach ($left as $t) {
            if (self::targetMatches($t)) self::signal((int)$t['rec']['pid'], 9);
        }
        $deadline = microtime(true) + 3;
        while ($left !== [] && microtime(true) < $deadline) {
            $left = array_values(array_filter($left, static fn(array $t): bool => self::targetMatches($t)));
            if ($left !== []) usleep(100000);
        }
        $leftPids = [];
        foreach ($unverified as $t) {
            $pid = (int)$t['rec']['pid'];
            if (self::sameProcessStart($t['rec'])) $leftPids[] = $pid;
            else { $stopped[] = $pid; @unlink($t['file']); }
        }
        foreach ($live as $t) {
            $pid = (int)$t['rec']['pid'];
            if (self::targetMatches($t)) $leftPids[] = $pid; else {
                $stopped[] = $pid;
                if (!empty($t['workspace']) && !self::archiveStaleWorkspaceSocket((string)$t['socket'])) {
                    $unverifiedWorkspaceRecords[] = basename((string)$t['file']);
                    continue;
                }
                @unlink($t['file']);
            }
        }
        $leftPids = array_values(array_unique(array_merge($leftPids, self::historySocketListenerPids())));
        $ok = $leftPids === [] && $unverifiedWorkspaceRecords === [];
        if ($ok) {
            @unlink(self::controlDir() . '/router-control.sock');
            foreach ((array)glob(self::phoneSocketDir() . '/phone-*.sock') as $socket) @unlink($socket);
            if ($removeHistorySocket) @unlink(self::historySocket());
            if ($workspaces) foreach ((array)glob(self::controlDir() . '/workspace-*.launch.json') as $launchFile) {
                if ($reason === 'upgrade' && self::launchRecordHasRunningTerminal($launchFile)) continue;
                @unlink($launchFile);
            }
        }
        return ['ok' => $ok, 'stopped' => $stopped, 'left' => $leftPids,
            'message' => $ok ? 'stopped' : ($unverifiedWorkspaceRecords !== []
                ? 'Unverified workspace app-server records remain: ' . implode(',', $unverifiedWorkspaceRecords) . '.'
                : 'The history server, workspace app-server, phone router or a proxy did not exit. Process ids: ' . implode(',', $leftPids) . '.')];
    }

    /** Keep an upgrade's launch record only while its terminal still runs. */
    private static function launchRecordHasRunningTerminal(string $file): bool {
        if (is_link($file)) return false;
        $raw = @file_get_contents($file);
        $record = is_string($raw) ? json_decode($raw, true) : null;
        $workspaceId = is_array($record) ? (string)($record['workspace_id'] ?? '') : '';
        if (!preg_match('/^[A-Za-z0-9_.-]{1,128}$/D', $workspaceId) || self::workspaceLaunchFile($workspaceId) !== $file) return false;
        try {
            return ProcessManager::isRunning($workspaceId);
        } catch (\Throwable $e) {
            return true;
        }
    }

    /** @param array<string,mixed> $target */
    private static function targetMatches(array $target): bool {
        if (!empty($target['workspace'])) return self::workspaceRecordMatches((array)$target['rec']);
        return self::recordMatches((array)$target['rec'], $target['needle'] ?? null);
    }

    /** @return array<string,array{pid:int,start:string}> proxy-N.pid file => record */
    public static function proxyRecords(): array {
        $out = [];
        foreach ((array)glob(self::controlDir() . '/proxy-*.pid') as $file) {
            $raw = trim((string)@file_get_contents($file));
            if (!preg_match('/^(\d+) (\d+)$/D', $raw, $m)) { @unlink($file); continue; }
            $out[$file] = ['pid' => (int)$m[1], 'start' => $m[2]];
        }
        return $out;
    }

    /** Remove the record of a proxy that has ended (its process id and start time no longer match a live process). */
    public static function pruneProxyRecords(): void {
        foreach (self::proxyRecords() as $file => $rec) {
            if (!self::recordMatches($rec, null)) @unlink($file);
        }
    }

    private static function signal(int $pid, int $sig): bool {
        if ($pid <= 1) return false;
        if (self::$signalForTests !== null) return (bool)(self::$signalForTests)($pid, $sig);
        if (function_exists('posix_kill')) return @posix_kill($pid, $sig);
        $p = [];
        $proc = @proc_open(['kill', '-' . $sig, (string)$pid], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $p);
        return is_resource($proc) && proc_close($proc) === 0;
    }
}
