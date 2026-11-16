<?php
/**
 * <module_context>
 *     <name>CodexRemoteProcess</name>
 *     <description>The process manager for the Codex app-server that the ChatGPT iPhone app uses (docs/specs/CODEX_REMOTE_APP.md R1, R2, R9, R10, R11, #974). It starts ONE `codex app-server --listen unix://` process with the plugin HOME and CODEX_HOME, records it in a pidfile with its start identity, and stops it with a bounded graceful stop. A signal goes only to a process whose recorded process id AND start time still match and whose command line still names the app-server. It never matches processes by the word codex and never uses pkill.</description>
 *     <dependencies>FileLock, SecretPaths, StorageMountService (array-stop flag).</dependencies>
 *     <constraints>Control folder (mode 0700): codex-remote under the RAM state root. Files: app-server.pid (JSON), app-server.log, blocked (JSON, a start block with an expiry), ctl.lock, proxy-N.pid (one per proxy of the forced command). A start refuses while the array stops or the block marker is fresh, and it re-checks both after it takes the lock, so a start that races with a stop or an upgrade loses. Time-based waits use bounded loops with a deadline. No shell.</constraints>
 * </module_context>
 */

namespace AICliAgents\Services;

final class CodexRemoteProcess {

    /** Seconds that a stop waits for a graceful exit before it signals again, and then before it gives up. */
    public const STOP_BUDGET_SECONDS = 15;
    /** Readiness poll of the start: 50 tries at 0.1 seconds. */
    public const READY_TRIES = 50;
    public const READY_SLEEP_US = 100000;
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
    public static ?string $controlDirForTests = null;

    // ---- places ----------------------------------------------------------------------

    public static function controlDir(): string {
        if (self::$controlDirForTests !== null) return rtrim(self::$controlDirForTests, '/');
        return rtrim(SecretPaths::stateRoot(), '/') . '/codex-remote';
    }

    public static function ensureControlDir(): string {
        $dir = self::controlDir();
        if (!is_dir($dir)) @mkdir($dir, 0700, true);
        @chmod($dir, 0700);
        return $dir;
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
        return [
            'HOME' => self::pluginHome($user),
            'CODEX_HOME' => self::codexHome($user),
            'PATH' => '/usr/local/emhttp/plugins/unraid-aicliagents/bin:/usr/local/bin:/usr/bin:/bin',
            'LANG' => 'en_US.utf8',
        ];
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

    /**
     * True when the recorded process is the one that is alive now: same process id, same start time, and a command line
     * that still names the app-server. $needle is the word that the command line must hold (app-server by default).
     * @param array{pid?:int,start?:string} $record
     */
    public static function recordMatches(array $record, ?string $needle = 'app-server'): bool {
        $pid = (int)($record['pid'] ?? 0);
        $start = (string)($record['start'] ?? '');
        if ($pid <= 1 || $start === '') return false;
        $id = self::identity($pid);
        if ($id === null || $id['start'] !== $start) return false;
        return $needle === null || str_contains($id['cmdline'], $needle);
    }

    // ---- records ---------------------------------------------------------------------

    public static function pidfile(): string { return self::controlDir() . '/app-server.pid'; }

    /** @return array<string,mixed>|null */
    public static function readRecord(): ?array {
        $raw = @file_get_contents(self::pidfile());
        $d = is_string($raw) ? json_decode($raw, true) : null;
        return (is_array($d) && (int)($d['pid'] ?? 0) > 1) ? $d : null;
    }

    private static function writeRecord(array $record): void {
        self::ensureControlDir();
        AtomicWriteService::writeJson(self::pidfile(), $record);
        @chmod(self::pidfile(), 0600);
    }

    public static function isRunning(): bool {
        $r = self::readRecord();
        return $r !== null && self::recordMatches($r);
    }

    // ---- start block -----------------------------------------------------------------

    public static function blockFile(): string { return self::controlDir() . '/blocked'; }

    /** The reason that a start is refused now, or null when a start may go on. */
    public static function blockedReason(?int $now = null): ?string {
        $now ??= time();
        if (self::$controlDirForTests === null && StorageMountService::isArrayStopping()) return 'The array is stopping.';
        $raw = @file_get_contents(self::blockFile());
        $d = is_string($raw) ? json_decode($raw, true) : null;
        if (is_array($d) && (int)($d['until'] ?? 0) > $now) {
            return 'The plugin is ' . ((string)($d['reason'] ?? '') === 'upgrade' ? 'upgrading.' : 'stopping the array.');
        }
        return null;
    }

    public static function block(string $reason): void {
        self::ensureControlDir();
        $ttl = $reason === 'upgrade' ? self::BLOCK_TTL_UPGRADE : self::BLOCK_TTL_ARRAY_STOP;
        AtomicWriteService::writeJson(self::blockFile(), ['reason' => $reason === 'upgrade' ? 'upgrade' : 'array-stop', 'until' => time() + $ttl]);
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
        $busy = false;
        $result = FileLock::run($dir . '/ctl.lock', 5.0, static function () use ($user): array {
            $again = self::blockedReason();
            if ($again !== null) return ['ok' => false, 'started' => false, 'message' => $again];
            self::pruneProxyRecords();
            $record = self::readRecord();
            if ($record !== null && self::recordMatches($record)) {
                return ['ok' => true, 'started' => false, 'message' => 'running', 'pid' => (int)$record['pid']];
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
        self::writeRecord(['pid' => $pid, 'start' => $id['start'], 'codex_home' => $env['CODEX_HOME'], 'home' => $env['HOME'], 'started' => time()]);
        for ($i = 0; $i < self::READY_TRIES; $i++) {
            if (self::probeReady($bin, $env)) return ['ok' => true, 'started' => true, 'message' => 'started', 'pid' => $pid];
            if (!self::recordMatches(['pid' => $pid, 'start' => $id['start']])) break;
            usleep(self::READY_SLEEP_US);
        }
        // Never leave a server that is not ready: stop what we just started.
        self::stopRecorded(self::STOP_BUDGET_SECONDS);
        return ['ok' => false, 'started' => false, 'message' => 'The Codex app-server did not become ready.'];
    }

    /** One readiness check: the app's own check, `codex app-server proxy` with stdin from /dev/null, must exit 0. */
    private static function probeReady(string $bin, array $env): bool {
        if (self::$readyProbeForTests !== null) return (bool)(self::$readyProbeForTests)($bin, $env);
        $pipes = [];
        $proc = @proc_open([$bin, 'app-server', 'proxy'], [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes, '/', $env);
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
        array_push($cmd, $bin, '-c', 'check_for_update_on_startup=false', 'app-server', '--listen', 'unix://');
        $old = umask(077);
        $pipes = [];
        $proc = @proc_open($cmd, [0 => ['file', '/dev/null', 'r'], 1 => ['file', $log, 'a'], 2 => ['file', $log, 'a']], $pipes, self::pluginHomeFromEnv($env), $env);
        umask($old);
        if (!is_resource($proc)) return null;
        $st = proc_get_status($proc);
        // Do not proc_close: it waits for the child. The child lives on after this process ends.
        return (int)($st['pid'] ?? 0) ?: null;
    }

    private static function pluginHomeFromEnv(array $env): string {
        $h = (string)($env['HOME'] ?? '/');
        return is_dir($h) ? $h : '/';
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
        $r = FileLock::run(self::ensureControlDir() . '/ctl.lock', 5.0, static fn(): array => self::stopRecorded($budgetSeconds), $busy);
        if ($busy || !is_array($r)) {
            // The lock is held by a start. The block marker is set, so that start ends at its next check. Stop without the lock.
            $r = self::stopRecorded($budgetSeconds);
        }
        return $r;
    }

    /** @return array{ok:bool,stopped:list<int>,left:list<int>,message:string} */
    private static function stopRecorded(int $budgetSeconds): array {
        $targets = [];
        foreach (self::proxyRecords() as $file => $rec) {
            $targets[] = ['rec' => $rec, 'needle' => null, 'file' => $file];
        }
        $server = self::readRecord();
        if ($server !== null) $targets[] = ['rec' => $server, 'needle' => 'app-server', 'file' => self::pidfile()];
        $stopped = [];
        $live = [];
        foreach ($targets as $t) {
            if (self::recordMatches($t['rec'], $t['needle'])) $live[] = $t; else @unlink($t['file']);
        }
        foreach ($live as $t) self::signal((int)$t['rec']['pid'], 15);
        $deadline = microtime(true) + max(1, $budgetSeconds);
        $left = $live;
        while ($left !== [] && microtime(true) < $deadline) {
            $left = array_values(array_filter($left, static fn(array $t): bool => self::recordMatches($t['rec'], $t['needle'])));
            if ($left !== []) usleep(100000);
        }
        // Still alive after the budget: one hard signal, only for a process whose identity still matches.
        foreach ($left as $t) {
            if (self::recordMatches($t['rec'], $t['needle'])) self::signal((int)$t['rec']['pid'], 9);
        }
        $deadline = microtime(true) + 3;
        while ($left !== [] && microtime(true) < $deadline) {
            $left = array_values(array_filter($left, static fn(array $t): bool => self::recordMatches($t['rec'], $t['needle'])));
            if ($left !== []) usleep(100000);
        }
        $leftPids = [];
        foreach ($live as $t) {
            $pid = (int)$t['rec']['pid'];
            if (self::recordMatches($t['rec'], $t['needle'])) $leftPids[] = $pid; else { $stopped[] = $pid; @unlink($t['file']); }
        }
        $ok = $leftPids === [];
        return ['ok' => $ok, 'stopped' => $stopped, 'left' => $leftPids,
            'message' => $ok ? 'stopped' : 'The Codex app-server or a proxy did not exit. Process ids: ' . implode(',', $leftPids) . '.'];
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
