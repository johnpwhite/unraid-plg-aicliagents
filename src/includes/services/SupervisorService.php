<?php
/**
 * <module_context>
 *     <name>SupervisorService</name>
 *     <description>PHP wrapper for the Storage Durability Supervisor daemon (Phase 3.2).
 *     Provides isRunning, start, stop, getStatus, getTickAge, getWorkState, enqueue, isHalted,
 *     clearHalt, consolidateFailureCount, resetConsolidateFailures -- all silent on failure.</description>
 *     <dependencies>TraceContext (only — tiny, static, dependency-free; R-06 trace propagation. Still no dep on LogService so it is safe to call before init)</dependencies>
 *     <constraints>All public methods return null/false on failure -- no error_log, no exceptions.
 *     Pidfile is canonical; pgrep is fallback only. Path-anchored process checks (feedback_kill_patterns_vm_safety).</constraints>
 * </module_context>
 */

namespace AICliAgents\Services;

require_once __DIR__ . '/TraceContext.php';
require_once __DIR__ . '/StorageJobProgressService.php';

class SupervisorService {

    public const PIDFILE    = '/var/run/aicli-supervisor.pid';
    public const LOCKFILE   = '/var/run/aicli-supervisor.lock';
    public const TICKFILE   = '/var/run/aicli-supervisor.tick';
    public const WORKFILE   = '/var/run/aicli-supervisor.work.json';
    /**
     * The state files and folders below are live defaults under the state root. A test sandbox
     * (AICLI_STATE_ROOT) redirects them, so they are functions, not constants.
     */
    public static function statusFile(): string { return SecretPaths::stateRoot() . '/supervisor.status.json'; }

    /** Fresh exact marker temporarily suppresses auto-start in health smoke A181. */
    public static function suppressStartFile(): string { return SecretPaths::stateRoot() . '/supervisor/.health-test-suppress-start'; }
    private const SUPPRESS_START_MAGIC = 'aicli-health-smoke-v1';
    private const SUPPRESS_START_MAX_AGE = 120;

    /** Supervisor runtime directories. */
    public static function supervisorDir(): string { return SecretPaths::stateRoot() . '/supervisor'; }
    public static function haltsDir(): string { return SecretPaths::stateRoot() . '/supervisor/halts'; }
    public static function consolidateFailsDir(): string { return SecretPaths::stateRoot() . '/supervisor/consolidate-fails'; }

    /** Absolute path to the supervisor script on the deployed plugin tree. */
    private const SCRIPT_PATH =
        '/usr/local/emhttp/plugins/unraid-aicliagents/src/scripts/supervisor/aicli-supervisor.sh';

    /** Absolute path to the queue_helpers.sh script. */
    private const QUEUE_HELPERS =
        '/usr/local/emhttp/plugins/unraid-aicliagents/src/scripts/supervisor/queue_helpers.sh';

    // -------------------------------------------------------------------------
    // Public API — lifecycle
    // -------------------------------------------------------------------------

    /**
     * Returns true if a live supervisor process is running.
     */
    public static function isRunning(): bool {
        $pid = self::readPidfile();
        if ($pid === null) {
            return false;
        }
        return self::pidOwnsScript($pid);
    }

    /**
     * Issue #761: true while the array is stopping and the plugin storage is on the
     * array or a pool.
     */
    private static function blockedByArrayStop(): bool {
        require_once __DIR__ . '/StorageMountService.php';
        return StorageMountService::storageBlockedByArrayStop();
    }

    /**
     * Spawn the supervisor daemon in the background, fully detached through
     * the shared spawn helper (#337): a new session (setsid is required when
     * the parent has a controlling TTY, e.g. an SSH session during plugin
     * install), stdin from /dev/null, and every inherited descriptor above 2
     * closed — not only fd 4 — so the daemon never holds the installer's
     * output pipe or lock open.
     */
    public static function start(): bool {
        if (!file_exists(self::SCRIPT_PATH)) {
            return false;
        }

        if (self::startSuppressed()) {
            return false;
        }

        // Issue #761 (GitHub #10): event/stopping stops the supervisor. Every page load
        // reaches start() through ensureHealthy(). A supervisor that starts while the
        // array stops would bake, remount and auto-launch from the pool. Storage on
        // flash keeps its supervisor. aicli-supervisor.sh _do_start refuses the same case.
        if (self::blockedByArrayStop()) {
            return false;
        }

        if (self::isRunning()) {
            return true;
        }

        UtilityService::spawnDetached(['bash', self::SCRIPT_PATH, 'start']);

        usleep(200000);
        return self::isRunning();
    }

    /**
     * Stop the running supervisor daemon.
     */
    public static function stop(int $timeoutSec = 10): bool {
        $pid = self::readPidfile();
        if ($pid === null) {
            return true;
        }

        if (!self::pidOwnsScript($pid)) {
            @unlink(self::pidfilePath());
            return true;
        }

        @posix_kill($pid, SIGTERM);

        $deadline = time() + $timeoutSec;
        while (time() < $deadline) {
            if (!self::pidAlive($pid)) {
                break;
            }
            usleep(200000);
        }

        if (self::pidAlive($pid)) {
            @posix_kill($pid, SIGKILL);
            usleep(500000);
        }

        if (!self::pidAlive($pid)) {
            @unlink(self::pidfilePath());
            return true;
        }

        return false;
    }

    /**
     * Wake the supervisor NOW (SIGUSR1) so its inter-tick sleep breaks early and
     * the next work tick — including the deferred-consolidate resume check —
     * runs within ≤1 s instead of up to a full tick (5 s) later. Sent from the
     * session-close path so a deferred consolidate resumes the moment the user
     * closes the workspace, rather than feeling like "nothing happened". Sent to
     * the MAIN pid only (the supervisor traps USR1; the heartbeat subshell does
     * not and must never receive it). No-op if the supervisor isn't running.
     * Returns true if the signal was delivered.
     */
    public static function wake(): bool {
        $pid = self::readPidfile();
        if ($pid === null || $pid <= 0) {
            return false;
        }
        if (!self::pidOwnsScript($pid)) {
            return false; // stale/foreign pid — don't signal an unrelated process
        }
        if (!function_exists('posix_kill')) {
            return false;
        }
        $sig = defined('SIGUSR1') ? SIGUSR1 : 10; // Linux SIGUSR1 = 10
        return @posix_kill($pid, $sig);
    }

    /**
     * OP#1381 — supervisor self-heal. Detect a DEAD or WEDGED supervisor and
     * restore exactly one healthy instance. Cheap (one pgrep + a stat); safe to
     * call from the page-load / health-poll backstop on every request.
     *
     * The plain `if (!isRunning()) start()` backstop only covers a cleanly-dead
     * supervisor. It does NOT cover the wedged states observed on .4:
     *   (a) >1 live supervisor main process (single-instance race lost),
     *   (b) procs alive but the pidfile is EMPTY/stale (isRunning() false while
     *       a wedged proc still holds the flock — a fresh start() would just
     *       flock-wait 10s and exit, never displacing the wedge),
     *   (c) a supervisor that owns the pidfile but stopped ticking (stale tick
     *       beyond the budget — wedged main loop / dead-and-unrespawned heartbeat).
     *
     * Heal = SIGTERM→SIGKILL every supervisor main process (releasing the flock),
     * clear the pidfile, then start() one clean instance.
     *
     * SAFETY: a healthy supervisor mid-bake/consolidate keeps ticking (the
     * heartbeat is a separate process), so a FRESH tick (within budget) means
     * healthy even during a long op — we never kill it. We only heal on a
     * structural fault (wrong instance count / empty-pidfile-with-procs) or a
     * genuinely STALE tick. $tickBudgetSec defaults to max(30, 6×tick).
     *
     * @return string one of: 'ok' (nothing to do), 'started' (was down, started
     *                one), 'healed' (was wedged, killed strays + restarted),
     *                'suppressed' (fresh health-smoke gate),
     *                'noop' (script missing / could not act).
     */
    public static function ensureHealthy(?int $tickBudgetSec = null): string {
        if (!file_exists(self::SCRIPT_PATH)) {
            return 'noop';
        }

        // Deterministic smoke isolation: do not race A181's deliberate dead
        // observation. The exact marker is short-lived; stale/invalid markers
        // are deleted by startSuppressed() and production healing proceeds.
        if (self::startSuppressed()) {
            return 'suppressed';
        }

        $pids    = self::livePids();              // every live supervisor proc (path-anchored)
        $running = self::isRunning();

        if ($tickBudgetSec === null) {
            // Defensive: keep the "safe before init" property — only consult
            // ConfigService if it is loaded; otherwise assume the default tick.
            $tick = 5;
            if (class_exists('\\AICliAgents\\Services\\ConfigService')) {
                $tick = (int) (ConfigService::getConfig()['supervisor_tick_seconds'] ?? 5);
            }
            $tickBudgetSec = max(30, 6 * max(1, $tick));
        }
        $tickAge   = self::getTickAge();
        $tickFresh = ($tickAge !== null && $tickAge <= $tickBudgetSec);

        // (1) Clean down: no procs at all -> start one (clear a stale pidfile first).
        if ($pids === []) {
            if ($running) {
                @unlink(self::pidfilePath()); // pidfile names a dead owner — stale
            }
            return self::start() ? 'started' : 'noop';
        }

        // (2) Healthy: the pidfile names a LIVE supervisor that owns the script
        //     (isRunning) AND the heartbeat tick is fresh. This is the normal case,
        //     INCLUDING (a) a long bake/consolidate in flight — the work child is a
        //     non-root tree member and the heartbeat keeps ticking — and (b) a
        //     TRANSIENT extra root: a racing `start` from a concurrent page-load
        //     backstop that has not yet lost the flock and exited (it drains within
        //     `flock -w 10`). The flock guarantees only ONE active supervisor; a
        //     transient loser is harmless, so we must NOT kill the healthy owner
        //     over it (that would turn a benign race into a real restart storm —
        //     every poll healing the box the previous poll just healed).
        if ($running && $tickFresh) {
            return 'ok';
        }

        // (3) Wedged: the pidfile names no live owner (empty/stale pidfile while
        //     procs run — a wedged proc holds the flock so a plain start() can't
        //     displace it), OR a stale tick (wedged main loop / dead-unrespawned
        //     heartbeat), OR genuinely >1 root with NO healthy owner. Kill every
        //     supervisor proc (releasing the flock), clear the pidfile, start one.
        //     A single transient extra root with a healthy owner never reaches here
        //     (covered by (2) above).
        self::reapAllSupervisors($pids);
        @unlink(self::pidfilePath());
        return self::start() ? 'healed' : 'noop';
    }

    /**
     * Establish a live supervisor and wait for its heartbeat within a bounded
     * readiness window. Installer finalization uses this instead of relying on
     * a later WebUI request to call ensureHealthy(). Callables are test seams.
     *
     * @param callable|null $ensure  fn(): mixed
     * @param callable|null $healthy fn(): bool
     * @param callable|null $pause   fn(int $microseconds): void
     */
    public static function ensureReady(
        int $timeoutMs = 10000,
        ?callable $ensure = null,
        ?callable $healthy = null,
        ?callable $pause = null
    ): bool {
        $timeoutMs = max(0, $timeoutMs);
        $ensure = $ensure ?? static fn() => self::ensureHealthy();
        $healthy = $healthy ?? static function (): bool {
            if (!self::isRunning()) return false;
            return self::singleInstanceHealth()['healthy'];
        };
        $pause = $pause ?? static function (int $microseconds): void {
            usleep($microseconds);
        };

        $ensure();
        $deadline = microtime(true) + ($timeoutMs / 1000);
        do {
            if ($healthy()) return true;
            if (microtime(true) >= $deadline) break;
            $pause(200000);
        } while (true);
        return false;
    }

    /**
     * #1470: like ensureReady(), but a supervisor that is still starting gets time first
     * (waitWhileStarting). After that, ensureReady() repairs or starts one. Callables are test seams.
     *
     * @param callable|null $starting fn(): bool
     */
    public static function ensureReadyAfterStart(
        int $graceMs = 20000,
        int $timeoutMs = 10000,
        ?callable $starting = null,
        ?callable $ensure = null,
        ?callable $healthy = null,
        ?callable $pause = null
    ): bool {
        self::waitWhileStarting($graceMs, $starting, $pause);
        return self::ensureReady($timeoutMs, $ensure, $healthy, $pause);
    }

    /**
     * A new supervisor has no pidfile until it has the lock (up to 10 s), and its first heartbeat
     * comes after that. ensureHealthy() would take it for a stuck one and kill it. So while a
     * supervisor process runs that is not healthy yet, only watch, for at most $graceMs. A stuck
     * one is still repaired after that time. Callables are test seams.
     */
    public static function waitWhileStarting(int $graceMs = 20000, ?callable $starting = null, ?callable $pause = null): void {
        $starting = $starting ?? static function (): bool {
            $h = self::singleInstanceHealth();
            return $h['procs'] > 0 && !$h['healthy'];
        };
        $pause = $pause ?? static function (int $microseconds): void {
            usleep($microseconds);
        };
        $deadline = microtime(true) + (max(0, $graceMs) / 1000);
        while ($starting() && microtime(true) < $deadline) {
            $pause(200000);
        }
    }

    /**
     * Public READ-ONLY view of the supervisor process footprint — the same set
     * livePids() enumerates for the self-heal reaper, exposed (non-mutating) so
     * the state-invariant auditor (StorageStateAuditService, Feature #1382) can
     * assert single-instance from ONE source of truth rather than re-deriving a
     * pgrep. Returns every live PID path-anchored to `<SCRIPT_PATH> ... start`
     * (main daemon + forked heartbeat subshell + work children).
     *
     * @return int[]
     */
    public static function daemonPids(): array {
        return self::livePids();
    }

    /**
     * READ-ONLY single-instance health verdict for the state-invariant auditor
     * (Feature #1382). Uses the SAME definition ensureHealthy() acts on so the
     * audit and the self-heal agree on what "single, healthy instance" means:
     * the flock guarantees only ONE active supervisor, so a LIVE pidfile owner
     * (isRunning) with a FRESH heartbeat is single-instance — EVEN with extra
     * path-matching procs (the forked heartbeat subshell, an in-flight work
     * child, or a transient losing `start` still draining its flock wait). A
     * genuine wedge is procs present with NO healthy owner OR a stale tick.
     *
     * @return array{healthy:bool, procs:int, running:bool, tick_age:?int, reason:string}
     */
    public static function singleInstanceHealth(?int $tickBudgetSec = null): array {
        $pids    = self::livePids();
        $running = self::isRunning();
        if ($tickBudgetSec === null) {
            $tick = 5;
            if (class_exists('\\AICliAgents\\Services\\ConfigService')) {
                $tick = (int) (ConfigService::getConfig()['supervisor_tick_seconds'] ?? 5);
            }
            $tickBudgetSec = max(30, 6 * max(1, $tick));
        }
        $tickAge   = self::getTickAge();
        $tickFresh = ($tickAge !== null && $tickAge <= $tickBudgetSec);

        if ($pids === []) {
            // No supervisor running at all — not a multi-instance fault. Whether
            // that is "should be running" is HealthService::evalSupervisor's call.
            return ['healthy' => true, 'procs' => 0, 'running' => $running, 'tick_age' => $tickAge, 'reason' => 'no daemon procs'];
        }
        if ($running && $tickFresh) {
            return ['healthy' => true, 'procs' => count($pids), 'running' => true, 'tick_age' => $tickAge, 'reason' => 'live owner, fresh heartbeat'];
        }
        $reason = !$running
            ? 'daemon proc(s) present but pidfile names no live owner (wedged — holds the flock)'
            : "heartbeat stale (tick {$tickAge}s > budget {$tickBudgetSec}s)";
        return ['healthy' => false, 'procs' => count($pids), 'running' => $running, 'tick_age' => $tickAge, 'reason' => $reason];
    }

    /**
     * Every live supervisor PID whose cmdline is path-anchored to
     * `<SCRIPT_PATH> ... start` (VM-safety — never a bare name match). Matches the
     * main supervisor AND its forked heartbeat subshell (inherits the cmdline) AND
     * any spawned work child still showing the script path. Used by the self-heal
     * reaper to release the flock by killing the whole supervisor footprint.
     *
     * @return int[]
     */
    private static function livePids(): array {
        $needle = self::SCRIPT_PATH;
        $out = [];
        $glob = @glob('/proc/[0-9]*/cmdline') ?: [];
        foreach ($glob as $f) {
            $raw = @file_get_contents($f);
            if ($raw === false || $raw === '') {
                continue;
            }
            $cmd = str_replace("\0", ' ', $raw);
            if (strpos($cmd, $needle) === false || strpos($cmd, ' start') === false) {
                continue;
            }
            if (preg_match('#/proc/(\d+)/cmdline#', $f, $m)) {
                $out[] = (int) $m[1];
            }
        }
        return $out;
    }

    /**
     * SIGTERM (grace) then SIGKILL every supervisor main/heartbeat PID. Specific
     * PIDs only — never a process-group kill (the #4b EXIT-trap-self-SIGTERM
     * lesson, plus VM safety). Releases the single-instance flock so a fresh
     * start() can take over.
     *
     * @param int[] $pids
     */
    private static function reapAllSupervisors(array $pids): void {
        foreach ($pids as $pid) {
            if ($pid > 1) {
                @posix_kill($pid, SIGTERM);
            }
        }
        // Brief grace for clean TERM handlers, then force survivors.
        $deadline = microtime(true) + 3.0;
        do {
            usleep(150000);
            $alive = false;
            foreach ($pids as $pid) {
                if ($pid > 1 && @posix_kill($pid, 0) === true) {
                    $alive = true;
                    break;
                }
            }
        } while ($alive && microtime(true) < $deadline);

        foreach ($pids as $pid) {
            if ($pid > 1 && @posix_kill($pid, 0) === true) {
                @posix_kill($pid, SIGKILL);
            }
        }
        usleep(200000);
    }

    // -------------------------------------------------------------------------
    // Public API — status inspection
    // -------------------------------------------------------------------------

    /**
     * Reads /tmp/unraid-aicliagents/supervisor.status.json.
     *
     * @return array<string, mixed>|null
     */
    public static function getStatus(): ?array {
        return self::readJsonFile(self::statusFile());
    }

    /**
     * Returns the age in seconds of the last heartbeat tick, or null.
     */
    public static function getTickAge(): ?int {
        if (!file_exists(self::TICKFILE)) {
            return null;
        }
        $mtime = @filemtime(self::TICKFILE);
        if ($mtime === false) {
            return null;
        }
        return max(0, time() - $mtime);
    }

    /**
     * Reads /var/run/aicli-supervisor.work.json.
     *
     * @return array<string, mixed>|null
     */
    public static function getWorkState(): ?array {
        return self::readJsonFile(self::WORKFILE);
    }

    // -------------------------------------------------------------------------
    // Public API — queue
    // -------------------------------------------------------------------------

    /**
     * Enqueue an op for the supervisor to process.
     *
     * Priority legend:
     *   0  = agent install (highest)
     *   5  = user-clicked (Persist Now, user consolidate)
     *   10 = event-driven (workspace_close, stopping_array)
     *   50 = dirty-pressure
     *   99 = schedule safety-net
     *
     * Delegates to queue_helpers.sh via shell for atomic write safety.
     *
     * @param string  $type     'home' or 'agent'
     * @param string  $id       entity id (username or agent key)
     * @param string  $op       'bake', 'consolidate' or 'mount' (S-08)
     * @param string  $reason   human-readable trigger reason
     * @param int     $priority 0-99
     * @param ?string $jobId    S-08 (#1353): optional job-ledger key. When set,
     *                          queue_enqueue writes a `queued` ledger entry at
     *                          JOBS_DIR/<jobId>.json and the supervisor records
     *                          running/done/failed/deferred transitions there.
     */
    public static function enqueue(
        string $type,
        string $id,
        string $op,
        string $reason,
        int $priority,
        ?string $jobId = null,
        bool $coalesce = false,
        ?string $consolidateEpoch = null
    ): bool {
        $helpersPath = self::queueHelpersPath();
        if (!file_exists($helpersPath)) {
            return false;
        }

        // Sanitize inputs for shell safety
        $type     = preg_replace('/[^a-z]/', '', $type);
        $id       = preg_replace('/[^A-Za-z0-9._\-]/', '_', $id);
        $op       = preg_replace('/[^a-z]/', '', $op);
        $reason   = preg_replace('/[^A-Za-z0-9_\-]/', '_', $reason);
        $priority = max(0, min(99, $priority));
        $jobArg   = '';
        if ($jobId !== null && preg_match('/^[A-Za-z0-9][A-Za-z0-9._\-]{0,127}$/D', $jobId)) {
            // positional arg 6 (trace) passed as '' so queue_enqueue keeps its
            // AICLI_TRACE_ID env default (the ${6:-default} fallback fires on '').
            $jobArg = " '' $jobId";
        }
        $epochArg = '';
        if ($consolidateEpoch !== null && preg_match('/^[A-Za-z0-9._\-]{1,128}$/D', $consolidateEpoch)) {
            // Passed as 8th positional to queue_enqueue (after job_id at position 7).
            // $jobArg already has a leading space + '' + space + job_id, so only append
            // when jobArg is non-empty (an untracked consolidate won't carry an epoch).
            if ($jobArg !== '') {
                $epochArg = ' ' . escapeshellarg($consolidateEpoch);
            }
        }

        $safeIdFs = preg_replace('/[^A-Za-z0-9._\-]/', '_', $id);
        $guard    = '';
        if ($coalesce) {
            // Mirror _check_consolidate_policy's filename-based skip: if a bake for
            // this entity is already queued, a second pre-install bake is redundant
            // (both just flush dirty home ZRAM). Keeps concurrent installs from
            // stacking N home deltas -> layers_near_max -> consolidation storm.
            // Check runs inside the same bash -c as queue_enqueue so check+enqueue
            // is one process — shrinks (not eliminates) the race window.
            $guard = 'ls "$QUEUE_DIR"/*_' . $type . '_' . $safeIdFs . '_' . $op
                   . '.req >/dev/null 2>&1 && exit 0; ';
        }

        $helpers  = escapeshellarg($helpersPath);
        // R-06: AICLI_TRACE_ID env prefix — queue_enqueue reads it and records an
        // additive "trace" key in the queue-entry JSON, so the supervisor's later
        // execution of this op joins the originating AJAX request end-to-end.
        // S-08: QUEUE_DIR/JOBS_DIR are pinned explicitly so the bash side always
        // writes where this class reads (and the AICLI_*_DIR test hooks redirect
        // both sides together).
        $cmd = TraceContext::shellPrefix()
            . 'QUEUE_DIR=' . escapeshellarg(self::queueDir())
            . ' JOBS_DIR=' . escapeshellarg(self::jobsDir())
            . ' ' . sprintf(
                'bash -c %s',
                escapeshellarg(
                    $guard . "source $helpers 2>/dev/null && queue_enqueue $priority $type $id $op $reason$jobArg$epochArg"
                )
            );

        $output = [];
        $ret    = 0;
        @exec($cmd, $output, $ret);
        return $ret === 0;
    }

    // -------------------------------------------------------------------------
    // Public API — job ledger (S-08, Feature #1353; see docs/specs/STORAGE_ASYNC_JOBS.md)
    // -------------------------------------------------------------------------

    /**
     * Enqueue a TRACKED op: generates a job id, enqueues with it, returns the
     * id (or null on enqueue failure). The ledger entry is written by
     * queue_enqueue (state=queued); the supervisor drives it to
     * running/done/failed/deferred.
     */
    public static function enqueueJob(
        string $type,
        string $id,
        string $op,
        string $reason,
        int $priority,
        ?string $consolidateEpoch = null
    ): ?string {
        $jobId = self::generateJobId($op, $type, $id);
        if (!self::enqueue($type, $id, $op, $reason, $priority, $jobId, false, $consolidateEpoch)) {
            return null;
        }
        return $jobId;
    }

    /**
     * The same job-id shape enqueueJob() mints, exposed so a caller that must
     * write job-keyed side data BEFORE the queue file can possibly be popped
     * (HOME_BACKUP.md's per-job options sidecar — target/quiesce/keep/excludes)
     * can generate the id first, write its sidecar, then enqueue with THIS id
     * via enqueue() directly instead of enqueueJob() (which would mint a
     * different one).
     */
    public static function generateJobId(string $op, string $type, string $id): string {
        $safeId = preg_replace('/[^A-Za-z0-9._\-]/', '_', $id);
        try {
            $rand = substr(bin2hex(random_bytes(4)), 0, 6);
        } catch (\Throwable $e) {
            $rand = substr((string)mt_rand(100000, 999999), 0, 6);
        }
        return sprintf('%s-%s-%s-%d-%s', preg_replace('/[^a-z]/', '', $op), $type, $safeId, time(), $rand);
    }

    /**
     * HOME_BACKUP.md: per-job backup options sidecar (target/quiesce/keep/
     * excludes/nudge_working), written by StorageHandler::backupHome() BEFORE
     * the job is enqueued so `op_backup_home` always finds it. Lives next to
     * the job ledger so the AICLI_JOBS_DIR test hook redirects both together.
     */
    public static function backupOptionsPath(string $jobId): string {
        $safe = preg_replace('/[^A-Za-z0-9._\-]/', '_', $jobId);
        return dirname(self::jobsDir()) . "/backup-opts/$safe.json";
    }

    /**
     * Write the backup options sidecar for $jobId. Never throws; returns false
     * on any I/O failure so the caller can refuse the request cleanly.
     *
     * @param array{target:string,quiesce:string,keep:int,excludes:array<int,string>,nudge_working:bool} $opts
     */
    public static function writeBackupOptions(string $jobId, array $opts): bool {
        $path = self::backupOptionsPath($jobId);
        $dir = dirname($path);
        if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
            return false;
        }
        return @file_put_contents($path, json_encode($opts)) !== false;
    }

    /** Read back a backup options sidecar (or [] if absent/corrupt). */
    public static function readBackupOptions(string $jobId): array {
        $path = self::backupOptionsPath($jobId);
        if (!is_file($path)) return [];
        $data = json_decode((string)@file_get_contents($path), true);
        return is_array($data) ? $data : [];
    }

    /** Best-effort cleanup of a job's backup-options sidecar once the job is terminal. */
    public static function deleteBackupOptions(string $jobId): void {
        @unlink(self::backupOptionsPath($jobId));
    }

    /**
     * HOME_RESTORE.md: per-job restore options sidecar (snapshot/mode/
     * safety_snapshot/target/keep/excludes), written by
     * StorageHandler::restoreHome() BEFORE the job is enqueued, mirroring the
     * backup options sidecar above. A separate directory (restore-opts/, not
     * backup-opts/) so a backup job id and a restore job id can never collide.
     */
    public static function restoreOptionsPath(string $jobId): string {
        $safe = preg_replace('/[^A-Za-z0-9._\-]/', '_', $jobId);
        return dirname(self::jobsDir()) . "/restore-opts/$safe.json";
    }

    /**
     * Write the restore options sidecar for $jobId. Never throws; returns
     * false on any I/O failure so the caller can refuse the request cleanly.
     *
     * @param array{snapshot:string,mode:string,safety_snapshot:bool,target:string,keep?:int,excludes?:array<int,string>} $opts
     */
    public static function writeRestoreOptions(string $jobId, array $opts): bool {
        $path = self::restoreOptionsPath($jobId);
        $dir = dirname($path);
        if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
            return false;
        }
        return @file_put_contents($path, json_encode($opts)) !== false;
    }

    /** Read back a restore options sidecar (or [] if absent/corrupt). */
    public static function readRestoreOptions(string $jobId): array {
        $path = self::restoreOptionsPath($jobId);
        if (!is_file($path)) return [];
        $data = json_decode((string)@file_get_contents($path), true);
        return is_array($data) ? $data : [];
    }

    /** Best-effort cleanup of a job's restore-options sidecar once the job is terminal. */
    public static function deleteRestoreOptions(string $jobId): void {
        @unlink(self::restoreOptionsPath($jobId));
    }

    /**
     * Read one job-ledger entry. Returns the decoded array or null.
     * @return array<string,mixed>|null
     */
    public static function getJob(string $jobId): ?array {
        if (!preg_match('/^[A-Za-z0-9][A-Za-z0-9._\-]{0,127}$/D', $jobId)) {
            return null;
        }
        return self::readJsonFile(self::jobsDir() . "/$jobId.json");
    }

    /**
     * All ledger entries, newest first. $activeOnly keeps only
     * queued|running|deferred states (the set a UI poll cares about).
     * @return array<int,array<string,mixed>>
     */
    /**
     * The ONE rule for "this ledger entry is active" (Forgejo #586). The Storage card
     * (activeJobFor) and the consolidate start guard (ConsolidateState) both call it.
     * Active = queued or running, or deferred WHILE the supervisor holds a retry for it.
     * Forgejo #454: a deferral that parks no retry (no_space: nothing is queued, the
     * person must press the button again) is a finished attempt, not a wait. Counting it
     * kept the card locked, and every workspace start refused, for the 24 h the ledger
     * keeps the entry.
     *
     * @param array<string,mixed> $j
     */
    public static function isJobActive(array $j): bool {
        $state = (string)($j['state'] ?? '');
        if ($state === 'queued' || $state === 'running') return true;
        if ($state !== 'deferred') return false;
        $id = (string)($j['job_id'] ?? '');
        if ($id === '') return false;
        return is_file(dirname(self::jobsDir()) . '/jobs-retry/' . $id . '.retry');
    }

    /**
     * docs/specs/HOME_STORAGE_CARD_JOB_STATE.md (Forgejo #247): the ONE active
     * job of an entity, in the small shape the storage card renders, or null.
     * "Active" = queued, running or deferred (a deferred job will retry, so the
     * card must stay locked). Newest first when several exist, which only
     * happens for a moment between a finished job and its record's reap.
     *
     * @return array{jobId:string,op:string,state:string,reason:?string,defer_reason:?string,attempt:int,queued_at:int,started_at:?int}|null
     */
    public static function activeJobFor(string $entity, ?array $jobs = null): ?array {
        foreach ($jobs ?? self::listJobs(true) as $j) {
            if ((string)($j['entity'] ?? '') !== $entity) continue;
            if (!self::isJobActive($j)) continue;
            return [
                'jobId'        => (string)$j['job_id'],
                'op'           => (string)($j['op'] ?? ''),
                'state'        => (string)($j['state'] ?? ''),
                'reason'       => isset($j['reason']) ? (string)$j['reason'] : null,
                'defer_reason' => isset($j['defer_reason']) ? (string)$j['defer_reason'] : null,
                'attempt'      => (int)($j['attempt'] ?? 0),
                'queued_at'    => (int)($j['queued_at'] ?? 0),
                'started_at'   => isset($j['started_at']) ? (int)$j['started_at'] : null,
            ];
        }
        return null;
    }

    public static function listJobs(bool $activeOnly = true): array {
        $out = [];
        foreach (@glob(self::jobsDir() . '/*.json') ?: [] as $f) {
            $j = self::readJsonFile($f);
            if ($j === null || empty($j['job_id'])) {
                continue;
            }
            if ($activeOnly && !in_array($j['state'] ?? '', ['queued', 'running', 'deferred'], true)) {
                continue;
            }
            $out[] = $j;
        }
        usort($out, function ($a, $b) {
            return ($b['queued_at'] ?? 0) <=> ($a['queued_at'] ?? 0);
        });
        return $out;
    }

    /**
     * Newest ACTIVE (queued|running|deferred) job for an entity+op — the
     * dedup seam FileStorage::ensureReadyAsync rides so a poll/retry loop can
     * never pile mount jobs onto the queue.
     * @return array<string,mixed>|null
     */
    public static function findActiveJob(string $type, string $id, string $op): ?array {
        $entity = $type . '/' . $id;
        foreach (self::listJobs(true) as $j) {
            if (($j['entity'] ?? '') === $entity && ($j['op'] ?? '') === $op) {
                return $j;
            }
        }
        return null;
    }

    /**
     * HOME_BACKUP.md R10: the tray step label for a backup job's ledger
     * "phase" field. An unrecognised or empty phase (job just started, or an
     * older supervisor build that never set one) falls back to the generic
     * "running" pill every other tracked op shows.
     */
    private static function backupPhaseStep(string $phase): string {
        $labels = [
            'pre-flight'  => 'Checking target',
            'closing'     => 'Closing sessions',
            'baking'      => 'Baking the home layer',
            'copying'     => 'Copying files',
            'verifying'   => 'Verifying the copy',
            'relaunching' => 'Resuming sessions',
        ];
        return $labels[$phase] ?? 'Running';
    }

    /** Rough tray progress for a backup step label (see backupPhaseStep). */
    private static function backupPhaseProgress(string $step): int {
        $progress = [
            'Checking target'       => 10,
            'Closing sessions'      => 25,
            'Baking the home layer' => 40,
            'Copying files'         => 60,
            'Verifying the copy'    => 80,
            'Resuming sessions'     => 90,
        ];
        return $progress[$step] ?? 50;
    }

    /**
     * Forgejo #454: the tray step label for a merge (consolidate) job's ledger
     * "phase". In the write phase the label also shows the percentage when it
     * is known. An unknown phase gives the generic "running" label.
     */
    public static function consolidatePhaseStep(string $phase, ?int $pct = null, ?int $leftSec = null): string {
        $labels = [
            'closing'     => 'Closing sessions',
            'pre-flight'  => 'Checking the home',
            'backing-up'  => 'Backing up databases',
            'writing'     => 'Writing the new layer (can take several minutes)',
            'finalizing'  => 'Checking the new layer',
            'cleaning'    => 'Removing old layers',
            'relaunching' => 'Resuming sessions',
        ];
        $label = $labels[$phase] ?? 'Running';
        if ($phase === 'writing' && $pct !== null) {
            // #443: with an estimate from the last merge the line says the time left.
            $label = 'Writing the new layer, ' . max(0, min(100, $pct)) . ' %'
                . ($leftSec !== null ? ', ' . StorageJobProgressService::leftText($leftSec) : ' (can take several minutes)');
        }
        return $label;
    }

    /** Tray progress for a merge phase. The write phase covers 40 to 78 and follows the percentage. */
    public static function consolidatePhaseProgress(string $phase, ?int $pct = null): int {
        if ($phase === 'writing' && $pct !== null) {
            return 40 + (int)floor(max(0, min(100, $pct)) * 38 / 100);
        }
        $progress = [
            'closing' => 10, 'pre-flight' => 15, 'backing-up' => 35, 'writing' => 40,
            'finalizing' => 80, 'cleaning' => 90, 'relaunching' => 95,
        ];
        return $progress[$phase] ?? 50;
    }

    /**
     * #496 (docs/specs/CONVERT_LAYERED_TO_PLAIN_FOLDERS.md): the tray step label for
     * a conversion to plain folders (supervisor op `graduate`). The bash side writes
     * the phase with job_ledger_set_phase. An unknown or empty phase gives "Running".
     * R14: a copy step shows the rsync progress when it is known ($copy, from
     * graduateCopyProgress); the steps without a percentage say they take time.
     *
     * @param array{done:int,total:int,pct:int,rate:string,eta_s:int}|null $copy
     */
    public static function graduatePhaseStep(string $phase, ?array $copy = null, string $entity = ''): string {
        $labels = [
            'closing'      => 'Closing workspaces',
            'checking'     => 'Finding databases and measuring the home (can take several minutes)',
            'copying'      => 'Copying the home',
            'freeing'      => 'Freeing the boot disk: moving the old layers (can take several minutes)',
            'copying-back' => 'Copying the home back',
            'switching'    => 'Switching to plain folders',
            'relaunching'  => 'Opening workspaces again',
        ];
        if (strpos($entity, 'agent/') === 0) {
            // BOOT_DISK_SPACE.md R3: the same steps for one agent, in agent words.
            $labels['closing']  = 'Closing the workspaces of this agent';
            $labels['checking'] = 'Measuring the agent';
            $labels['copying']  = 'Copying the agent to a plain folder';
            $labels['freeing']  = 'Moving the old layers aside';
            $labels['switching'] = 'Switching the agent to plain folders';
        }
        $label = $labels[$phase] ?? 'Running';
        if (($phase === 'copying' || $phase === 'copying-back') && $copy !== null) {
            $gb = static fn(int $b): string => number_format($b / 1073741824, 1);
            // rsync's percentage is of ITS file list (the databases are copied
            // separately and the caches are skipped), so the total is done / pct,
            // not the measured size of the whole home (prod02: 9 of 13.1 GB at
            // 100 %). The time column of a file-complete line is the ELAPSED time,
            // so the time left comes from the rate, not from rsync.
            $total = $copy['pct'] >= 2 ? (int)round($copy['done'] * 100 / $copy['pct']) : $copy['total'];
            $label .= ': ' . $gb($copy['done']) . ' of ' . ($total > 0 ? 'about ' . $gb($total) . ' GB' : '? GB')
                . ' (' . $copy['pct'] . ' %)';
            if ($copy['rate'] !== '') $label .= ', ' . $copy['rate'];
            $bps = self::rateBytesPerSecond($copy['rate']);
            if ($bps > 0 && $total > $copy['done']) {
                $min = (int)ceil(($total - $copy['done']) / $bps / 60);
                $label .= ', about ' . $min . ' min left';
            }
        } elseif ($phase === 'copying' || $phase === 'copying-back') {
            $label .= strpos($entity, 'agent/') === 0
                ? ' (can take a few minutes)'
                : ' (can take a long time for a large home)';
        }
        return $label;
    }

    /**
     * Tray progress for a conversion phase (see graduatePhaseStep). The two copies
     * are most of the run: `copying` covers 20 to 50, `copying-back` 60 to 85.
     */
    public static function graduatePhaseProgress(string $phase, ?int $pct = null): int {
        if ($pct !== null && $phase === 'copying') {
            return 20 + (int)floor(max(0, min(100, $pct)) * 30 / 100);
        }
        if ($pct !== null && $phase === 'copying-back') {
            return 60 + (int)floor(max(0, min(100, $pct)) * 25 / 100);
        }
        $progress = [
            'closing' => 10, 'checking' => 15, 'copying' => 20, 'freeing' => 55,
            'copying-back' => 60, 'switching' => 88, 'relaunching' => 95,
        ];
        return $progress[$phase] ?? 50;
    }

    /**
     * #496: the one-sentence reason a conversion (op graduate) wrote when it
     * stopped (/tmp/unraid-aicliagents/.convert_reason_<type>_<id>). '' when none.
     */
    public static function convertFailureReason(string $op, string $entity, ?string $dir = null): string {
        $dir ??= SecretPaths::stateRoot();
        if ($op !== 'graduate') return '';
        if (!preg_match('#^(home|agent)/([A-Za-z0-9._-]+)$#D', $entity, $m)) return '';
        $safe = preg_replace('/[^a-zA-Z0-9_-]/', '_', $m[2]);
        $raw = @file_get_contents("$dir/.convert_reason_{$m[1]}_{$safe}");
        if ($raw === false) return '';
        $line = trim((string)strtok($raw, "\n"));
        return mb_substr($line, 0, 200);
    }

    /** R14: "13.40MB/s" → bytes per second (rsync uses kB, MB, GB with 1024 steps). 0 when odd. */
    public static function rateBytesPerSecond(string $rate): float {
        if (!preg_match('/^([\d.]+)([kMG]?)B\/s$/D', $rate, $m)) return 0.0;
        $mult = ['' => 1, 'k' => 1024, 'M' => 1048576, 'G' => 1073741824][$m[2]];
        return (float)$m[1] * $mult;
    }

    /**
     * R14: parse rsync --info=progress2 output (the bar is redrawn with carriage
     * returns). Pure. Null when no progress line is there yet.
     * A line: "  3,217,031,168  23%   13.41MB/s    0:13:57 (xfr#…)".
     *
     * @return array{done:int,pct:int,rate:string,eta_s:int}|null
     */
    public static function parseRsyncProgress(string $raw): ?array {
        $lines = preg_split('/[\r\n]+/', $raw) ?: [];
        for ($i = count($lines) - 1; $i >= 0; $i--) {
            if (preg_match('/^\s*([\d,]+)\s+(\d{1,3})%\s+(\S+\/s)\s+(\d+):(\d{2}):(\d{2})/', $lines[$i], $m)) {
                return [
                    'done'  => (int)str_replace(',', '', $m[1]),
                    'pct'   => max(0, min(100, (int)$m[2])),
                    'rate'  => $m[3],
                    'eta_s' => (int)$m[4] * 3600 + (int)$m[5] * 60 + (int)$m[6],
                ];
            }
        }
        return null;
    }

    /**
     * R14: the copy progress of a conversion, from the files op_graduate writes:
     * /tmp/unraid-aicliagents/.convert_progress_<type>_<id>.log (rsync output) and
     * .convert_total_<type>_<id> (the measured size). Null when missing or older
     * than 2 minutes (a stalled or finished copy shows the plain label).
     *
     * @return array{done:int,total:int,pct:int,rate:string,eta_s:int}|null
     */
    private static function graduateCopyProgress(string $entity, ?string $dir = null): ?array {
        $dir ??= SecretPaths::stateRoot();
        if (!preg_match('#^(home|agent)/([A-Za-z0-9._-]+)$#D', $entity, $m)) return null;
        $safe = preg_replace('/[^a-zA-Z0-9_-]/', '_', $m[2]);
        $log = "$dir/.convert_progress_{$m[1]}_{$safe}.log";
        $mt = @filemtime($log);
        if ($mt === false || time() - $mt > 120) return null;
        $size = @filesize($log) ?: 0;
        $fh = @fopen($log, 'rb');
        if ($fh === false) return null;
        if ($size > 4096) fseek($fh, -4096, SEEK_END);
        $raw = (string)stream_get_contents($fh);
        fclose($fh);
        $p = self::parseRsyncProgress($raw);
        if ($p === null) return null;
        $total = (int)trim((string)@file_get_contents("$dir/.convert_total_{$m[1]}_{$safe}"));
        return $p + ['total' => $total];
    }
    /**

    /**
     * Forgejo #454: the write percentage that the merge script keeps in the
     * task status file of the home. Null when the file is missing, stale
     * (older than 10 minutes) or not in the write step.
     */
    public static function consolidateWritePercent(string $entity): ?int {
        if (strpos($entity, 'home/') !== 0) return null;
        $id = substr($entity, 5);
        if ($id === '' || preg_match('/^[A-Za-z0-9._-]+$/D', $id) !== 1) return null;
        $raw = @file_get_contents(SecretPaths::stateRoot() . "/task-status-$id");
        $d = is_string($raw) ? json_decode($raw, true) : null;
        if (!is_array($d) || strpos((string)($d['step'] ?? ''), 'Writing the new layer') !== 0) return null;
        if (time() - (int)($d['timestamp'] ?? 0) > 600) return null;
        $p = (int)($d['progress'] ?? 0);
        return max(0, min(100, (int)round(($p - 40) * 100 / 38)));
    }

    /**
     * HOME_RESTORE.md R4: the tray step label for a restore job's ledger
     * "phase" field (pre-flight/closing/safety-snapshot/restoring/verifying/
     * baking/relaunching), mirroring backupPhaseStep().
     */
    private static function restorePhaseStep(string $phase): string {
        $labels = [
            'pre-flight'      => 'Checking the snapshot',
            'closing'         => 'Closing sessions',
            'safety-snapshot' => 'Taking a safety snapshot',
            'restoring'       => 'Restoring files',
            'verifying'       => 'Verifying the copy',
            'baking'          => 'Baking the home layer',
            'relaunching'     => 'Resuming sessions',
        ];
        return $labels[$phase] ?? 'Running';
    }

    /** Rough tray progress for a restore step label (see restorePhaseStep). */
    private static function restorePhaseProgress(string $step): int {
        $progress = [
            'Checking the snapshot'    => 10,
            'Closing sessions'         => 20,
            'Taking a safety snapshot' => 35,
            'Restoring files'          => 55,
            'Verifying the copy'       => 75,
            'Baking the home layer'    => 85,
            'Resuming sessions'        => 92,
        ];
        return $progress[$step] ?? 50;
    }

    /** BOOT_DISK_SPACE.md R4 (#552): op removeold (Remove old versions). */
    private static function isRemoveOldOp(string $op): bool {
        require_once __DIR__ . '/OldVersionsJobService.php';
        return OldVersionsJobService::isOp($op);
    }

    /** AGENT_TEMP_FOLDER.md R5: op cleantmp (Clean up temporary files of closed sessions). */
    private static function isCleanTmpOp(string $op): bool {
        require_once __DIR__ . '/TempCleanupJobService.php';
        return TempCleanupJobService::isOp($op);
    }

    /** #1131: op haltretry (a person checks the saved layers again to clear a corrupt_layers halt). */
    private static function isHaltRetryOp(string $op): bool {
        return SupervisorHaltRetryService::isOp($op);
    }

    /** BOOT_DISK_SPACE.md R6: ops historymove and historyback. */
    private static function isHistoryOp(string $op): bool {
        require_once __DIR__ . '/HistoryJobService.php';
        return HistoryJobService::isHistoryOp($op);
    }

    /**
     * The tray opId a ledger job mirrors into. Every op except `backup`/
     * `restore` uses the generic `storage_job_<jobId>` id
     * StorageHandler::trackJobActivity() registers. HOME_BACKUP.md and
     * HOME_RESTORE.md name their tray entries `user_backup_home_<user>_<jobId>`
     * and `user_restore_home_<user>_<jobId>` instead (StorageHandler's
     * backupHome()/restoreHome() register under those same ids) — kept
     * distinct from each other and from the generic id so neither can ever
     * collide for the same user/jobId shape.
     */
    private static function trayOpIdForJob(array $job, string $jobId): string {
        $op = (string)($job['op'] ?? '');
        $entity = (string)($job['entity'] ?? '');
        if ($op === 'backup' && strpos($entity, 'home/') === 0) {
            $user = substr($entity, 5);
            return "user_backup_home_{$user}_{$jobId}";
        }
        if ($op === 'restore' && strpos($entity, 'home/') === 0) {
            $user = substr($entity, 5);
            return "user_restore_home_{$user}_{$jobId}";
        }
        return 'storage_job_' . $jobId;
    }

    /**
     * S-08 bridge to the activity tray: the bash supervisor cannot call PHP
     * cheaply, so PHP polling paths (list_activities, storage_job_status,
     * storage_jobs_active) call this to mirror tracked-job state into any
     * `storage_job_<id>` activity entry that a user-initiated handler
     * registered. Entries the handlers never registered are left alone
     * (supervisor-internal jobs don't surface in the tray).
     */
    /**
     * HOME_BACKUP.md 2026-09-29: the plain-words cause of a failed backup job,
     * from the durable last-run record the job wrote before it exited
     * (backup_home.sh _backup_write_last_record). Only a record of THIS job
     * counts (data.job_id). '' when there is none.
     */
    public static function backupFailureReason(string $entity, string $jobId): string {
        if (strpos($entity, 'home/') !== 0 || $jobId === '') {
            return '';
        }
        $user = preg_replace('/[^A-Za-z0-9._-]/', '', substr($entity, 5));
        if ($user === '') {
            return '';
        }
        $dir = getenv('AICLI_BACKUP_LAST_DIR') ?: SecretPaths::flashRoot();
        $path = rtrim($dir, '/') . "/backup-last-$user.json";
        if (!is_file($path)) {
            return '';
        }
        $rec = json_decode((string)@file_get_contents($path), true);
        if (!is_array($rec) || !empty($rec['ok'])) {
            return '';
        }
        $data = is_array($rec['data'] ?? null) ? $rec['data'] : [];
        if ((string)($data['job_id'] ?? '') !== $jobId) {
            return '';
        }
        $reason = trim((string)($data['reason'] ?? ''));
        // Our own text (counts and fixed words); cap it for the tray all the same.
        return substr((string)preg_replace('/[\x00-\x1f]+/', ' ', $reason), 0, 200);
    }

    /**
     * #1198: the file that holds the stderr of a storage runner. The supervisor writes it
     * (_history_stderr_path in aicli-supervisor.sh uses the same name rule).
     */
    public static function runnerStderrPath(string $jobId): string {
        $env = getenv('AICLI_HISTORY_STATE_DIR');
        $dir = ($env !== false && $env !== '') ? rtrim($env, '/') : SecretPaths::stateRoot() . '/history';
        return $dir . '/' . preg_replace('/[^A-Za-z0-9._\-]/', '_', $jobId) . '.stderr';
    }

    /** #1198: the reason line of a storage runner stderr (the PHP fatal error line, else the last non-empty line), redacted and capped. '' when there is none. */
    public static function runnerStderrReason(string $jobId): string {
        $path = self::runnerStderrPath($jobId);
        if (!is_file($path)) {
            return '';
        }
        $text = (string)@file_get_contents($path, false, null, 0, 65536);
        // A PHP fatal error spans several lines (message, stack trace, "thrown in"): the first line that
        // names the error is the reason. Without such a line, the last non-empty line.
        $line = '';
        $fatal = '';
        foreach (preg_split('/\R/', $text) ?: [] as $l) {
            if (trim($l) === '') {
                continue;
            }
            $line = trim($l);
            if ($fatal === '' && preg_match('/(Fatal|Parse) error|Uncaught /', $l) === 1) {
                $fatal = $line;
            }
        }
        if ($fatal !== '') {
            $line = $fatal;
        }
        if ($line === '') {
            return '';
        }
        try {
            require_once __DIR__ . '/RedactionService.php';
            $line = RedactionService::redact($line);
        } catch (\Throwable $e) {
            return '';   // never show an unredacted line
        }
        return substr((string)preg_replace('/[\x00-\x1f]+/', ' ', $line), 0, 400);
    }

    public static function runnerStderrCleanup(string $jobId): void {
        @unlink(self::runnerStderrPath($jobId));
    }

    /**
     * ACTIVITY_TRAY_PLAIN_NOTICES.md R5: the technical detail of a failed storage
     * job (exit code, op, entity, reason) goes to the Debug Console log, not the tray.
     */
    private static function logJobFailure(string $opId, array $job, string $sentence, string $jobId = ''): void {
        try {
            require_once __DIR__ . '/LogService.php';
            // #1198: the last line the runner wrote to stderr (a PHP fatal error, for example).
            $runnerReason = $jobId !== '' ? self::runnerStderrReason($jobId) : '';
            if ($jobId !== '') {
                self::runnerStderrCleanup($jobId);
            }
            LogService::log(
                "Storage job failed: $sentence op=" . (string)($job['op'] ?? '?')
                . ($runnerReason !== '' ? " runner_error=$runnerReason" : '')
                . ' entity=' . (string)($job['entity'] ?? '?')
                . ' exit=' . (string)($job['exit'] ?? '?')
                . ' defer_reason=' . (string)($job['defer_reason'] ?? '')
                . " tray=$opId",
                LogService::LOG_ERROR, 'SupervisorService'
            );
        } catch (\Throwable $e) {
            // best effort
        }
    }

    /**
     * R-048 (#626): path of the per-job lock file. It sits in the tray folder next to
     * the entry (the folder the tests redirect with AICLI_ACTIVITY_DIR). The tray
     * folder only lists *.json files, so a .lock file is never taken for an entry.
     */
    public static function jobSyncLockPath(string $opId): string {
        $env = getenv('AICLI_ACTIVITY_DIR');
        $dir = ($env !== false && $env !== '') ? $env : ActivityService::defaultDir();
        return $dir . '/' . preg_replace('/[^A-Za-z0-9_.-]/', '_', $opId) . '.sync.lock';
    }

    /**
     * Take the per-job lock without blocking (LOCK_NB in a short poll with a deadline).
     * Null when another poll holds it: that poll is finishing the job, so this one skips it.
     *
     * @return resource|null
     */
    private static function takeJobSyncLock(string $opId) {
        $path = self::jobSyncLockPath($opId);
        if (!is_dir(dirname($path))) @mkdir(dirname($path), 0755, true);
        $fh = @fopen($path, 'c');
        if ($fh === false) {
            return null;
        }
        $deadline = microtime(true) + 0.5;
        while (!@flock($fh, LOCK_EX | LOCK_NB)) {
            if (microtime(true) >= $deadline) {
                @fclose($fh);
                return null;
            }
            usleep(10000);
        }
        return $fh;
    }

    /** @param resource $fh */
    private static function releaseJobSyncLock($fh): void {
        @flock($fh, LOCK_UN);
        @fclose($fh);
    }

    public static function syncJobActivities(): void {
        require_once __DIR__ . '/ActivityService.php';
        foreach (self::listJobs(false) as $job) {
            $jobId = (string)($job['job_id'] ?? '');
            if ($jobId === '') {
                continue;
            }
            $opId  = self::trayOpIdForJob($job, $jobId);
            $entry = ActivityService::get($opId);
            if ($entry === null) {
                continue; // not user-initiated — no tray entry to mirror into
            }
            $state = (string)($job['state'] ?? '');
            $defer = isset($job['defer_reason']) && $job['defer_reason'] !== null ? (string)$job['defer_reason'] : '';
            // R-048 (#626): finishing a job reads its result file and deletes it. Two
            // polls (two browser tabs) that both read the entry as unfinished must not
            // both finish it: the second one has no result file left and would
            // overwrite "Moved 140 files (3.0 GB)" with an empty or generic line. The
            // read of the entry, the step text and the write are ONE step under a
            // per-job lock; the entry is read again once the lock is held.
            $jobLock = null;
            if ($state === 'done' || $state === 'failed') {
                if (($entry['status'] ?? '') === $state) {
                    continue;
                }
                $jobLock = self::takeJobSyncLock($opId);
                if ($jobLock === null) {
                    continue; // another poll is finishing this job now
                }
                $entry = ActivityService::get($opId);
                if ($entry === null || ($entry['status'] ?? '') === $state) {
                    self::releaseJobSyncLock($jobLock);
                    continue; // the other poll already finished it
                }
            }
            try {
            switch ($state) {
                case 'done':
                    if (($entry['status'] ?? '') !== 'done') {
                        // R3 (HOME_PERSIST_PILL_AND_FEEDBACK): for home bake/consolidate
                        // jobs, check whether the ZRAM upper is still dirty because active
                        // sessions are holding the mount open; if so, finish with an
                        // explanatory message instead of a bare "Done".
                        $op     = (string)($job['op'] ?? '');
                        $entity = (string)($job['entity'] ?? '');
                        // ACTIVITY_TRAY_PLAIN_NOTICES.md R2/R8: the DONE pill already says
                        // "done", so a plain finish has no grey line. Only a sentence that
                        // carries information is written.
                        $step   = '';
                        $noopStep = ($op === 'bake')
                            ? self::bakeNoopStep($entity, max((int)($job['started_at'] ?? 0), (int)($job['queued_at'] ?? 0)))
                            : '';
                        if ($noopStep !== '') {
                            // #567: the save found no change. Neutral wording, not a success line.
                            $step = $noopStep;
                        } elseif ($op === 'bake' && ($defer === 'busy_cooldown' || $defer === 'mount_busy')) {
                            // Forgejo #248: the supervisor ends a user Persist that kept
                            // deferring for these reasons as DONE, because the data was
                            // already on disk. Say exactly that, from the ONE plain-English
                            // source (#231), never a raw token.
                            require_once __DIR__ . '/TaskService.php';
                            $step = 'Already saved. ' . TaskService::deferReasonHuman($defer, 'bake');
                        } elseif (self::isRemoveOldOp($op)) {
                            // BOOT_DISK_SPACE.md R4 (#552): say how much the removal freed.
                            $step = OldVersionsJobService::doneStep($jobId);
                            OldVersionsJobService::cleanup($jobId);
                        } elseif (self::isCleanTmpOp($op)) {
                            // AGENT_TEMP_FOLDER.md R5: say how much the clean-up freed.
                            $step = TempCleanupJobService::doneStep($jobId);
                            TempCleanupJobService::cleanup($jobId);
                        } elseif (self::isHaltRetryOp($op)) {
                            // #1131: the result sentence of the check (the halt is cleared when it says so).
                            $step = SupervisorHaltRetryService::doneStep($jobId);
                            SupervisorHaltRetryService::cleanup($jobId);
                        } elseif (self::isHistoryOp($op)) {
                            // BOOT_DISK_SPACE.md R6: say how many files moved and how many stayed.
                            $step = HistoryJobService::doneStep($jobId);
                            HistoryJobService::cleanup($jobId);
                        } elseif ($op === 'graduate' && strpos($entity, 'home/') === 0) {
                            // #496: say what changed; the home needs no tidy-ups from now on.
                            $step = 'The home now uses plain folders. It needs no more tidy-ups.';
                        } elseif ($op === 'graduate' && strpos($entity, 'agent/') === 0) {
                            // BOOT_DISK_SPACE.md R3: the agent now starts from a plain folder.
                            $step = 'This agent now uses a plain folder. The old layers stay for a while and can be removed in Storage.';
                        } elseif (
                            ($op === 'bake' || $op === 'consolidate') &&
                            strpos($entity, 'home/') === 0
                        ) {
                            $homeId = substr($entity, 5); // "home/root" → "root"
                            require_once __DIR__ . '/TerminalService.php';
                            // #617: this runs from list_activities and storage_job_status (read
                            // endpoints) too. It only counts the open sessions, so it does not sweep.
                            $sessions = \AICliAgents\Services\TerminalService::listActiveSessionsForHome($homeId, false);
                            $dirtyMb  = self::zramUpperDirtyMb($homeId);
                            $step     = self::homeDoneStep($sessions, $dirtyMb);
                        }
                        ActivityService::finish($opId, $step);
                    }
                    break;
                case 'failed':
                    if (($entry['status'] ?? '') !== 'failed') {
                        // Forgejo #248: the tray used to print "storage job failed (exit 2),
                        // reason: busy_cooldown" — internal tokens that mean nothing to a
                        // user. A job that gave up while deferring gets the plain "why";
                        // a real error points at the log, with its code at the end.
                        $backupReason = ((string)($job['op'] ?? '') === 'backup')
                            ? self::backupFailureReason((string)($job['entity'] ?? ''), $jobId) : '';
                        // #1131: the state files of a layer check go away with the row, also when the job wrote no result.
                        $haltReason = '';
                        if (self::isHaltRetryOp((string)($job['op'] ?? ''))) {
                            $haltReason = SupervisorHaltRetryService::failureReason($jobId);
                            SupervisorHaltRetryService::cleanup($jobId);
                        }
                        if ($defer !== '') {
                            require_once __DIR__ . '/TaskService.php';
                            // #577: a refused move to plain folders names the folder and the file in the way.
                            $refusal = ($defer === 'graduate_precondition')
                                ? TaskService::graduateRefusalText((string)($job['entity'] ?? '')) : '';
                            $err = 'Could not finish. ' . ($refusal !== ''
                                ? $refusal
                                : TaskService::deferReasonHuman($defer, (string)($job['op'] ?? '')));
                        } elseif (self::isRemoveOldOp((string)($job['op'] ?? '')) && ($oldReason = OldVersionsJobService::failureReason($jobId)) !== '') {
                            $err = $oldReason;
                            OldVersionsJobService::cleanup($jobId);
                        } elseif (self::isCleanTmpOp((string)($job['op'] ?? '')) && ($tmpReason = TempCleanupJobService::failureReason($jobId)) !== '') {
                            $err = $tmpReason;
                            TempCleanupJobService::cleanup($jobId);
                        } elseif ($haltReason !== '') {
                            // #1131: the check wrote why the halt remains.
                            $err = $haltReason;
                        } elseif (self::isHistoryOp((string)($job['op'] ?? '')) && ($historyReason = HistoryJobService::failureReason($jobId)) !== '') {
                            // BOOT_DISK_SPACE.md R6: the job wrote its reason ("The array is stopped...").
                            $err = $historyReason;
                            HistoryJobService::cleanup($jobId);
                        } elseif (($convertReason = self::convertFailureReason((string)($job['op'] ?? ''), (string)($job['entity'] ?? ''))) !== '') {
                            // #496 (John, 2026-10-14): "The storage job stopped with an
                            // error" told him nothing. The conversion writes its reason.
                            $err = $convertReason;
                        } elseif ($backupReason !== '') {
                            // HOME_BACKUP.md 2026-09-29: name the cause in plain
                            // words; the Debug Console log lists the files.
                            $err = 'The backup stopped: ' . $backupReason . '.';
                        } else {
                            $err = 'The storage job stopped with an error.';
                        }
                        // ACTIVITY_TRAY_PLAIN_NOTICES.md R5: one sentence in the red line;
                        // the exit code goes to the log; the grey line points at the log.
                        self::logJobFailure($opId, $job, $err, $jobId);
                        ActivityService::fail($opId, $err, $defer !== '' ? null : 'Details are in the Debug Console.');
                    }
                    break;
                case 'running':
                    // HOME_BACKUP.md R10 / HOME_RESTORE.md R4: a backup or
                    // restore job reports its OWN step via the ledger's
                    // additive "phase" field (job_ledger_set_phase in
                    // queue_helpers.sh), instead of the generic "running" pill
                    // every other tracked op shows.
                    $jobOp = (string)($job['op'] ?? '');
                    if ($jobOp === 'backup') {
                        $step = self::backupPhaseStep((string)($job['phase'] ?? ''));
                        $progress = self::backupPhaseProgress($step);
                    } elseif ($jobOp === 'restore') {
                        $step = self::restorePhaseStep((string)($job['phase'] ?? ''));
                        $progress = self::restorePhaseProgress($step);
                    } elseif (self::isRemoveOldOp($jobOp)) {
                        // BOOT_DISK_SPACE.md R4 (#552): the step from the progress file of the job.
                        $step = OldVersionsJobService::runningStep($jobId);
                        $progress = OldVersionsJobService::runningProgress($jobId);
                    } elseif (self::isCleanTmpOp($jobOp)) {
                        // AGENT_TEMP_FOLDER.md R5: the step from the progress file of the job.
                        $step = TempCleanupJobService::runningStep($jobId);
                        $progress = TempCleanupJobService::runningProgress($jobId);
                    } elseif (self::isHaltRetryOp($jobOp)) {
                        // #1131: which layer the check is on.
                        $step = SupervisorHaltRetryService::runningStep($jobId);
                        $progress = SupervisorHaltRetryService::runningProgress($jobId);
                    } elseif (self::isHistoryOp($jobOp)) {
                        // BOOT_DISK_SPACE.md R6: counts from the progress file of the job.
                        $step = HistoryJobService::runningStep($jobOp, $jobId);
                        $progress = HistoryJobService::runningProgress($jobId);
                    } elseif ($jobOp === 'consolidate' && (string)($job['phase'] ?? '') !== '') {
                        // Forgejo #454: a home merge names its phase and moves its bar.
                        // #443: the same figures as the home card (percent, estimate from the last merge).
                        $prog = StorageJobProgressService::forJob($job, (string)($job['entity'] ?? ''));
                        $step = $prog['text'] ?? self::consolidatePhaseStep((string)$job['phase']);
                        $progress = $prog['progress'] ?? self::consolidatePhaseProgress((string)$job['phase']);
                    } elseif ($jobOp === 'bake' && strpos((string)($job['entity'] ?? ''), 'home/') === 0) {
                        // #443: a Persist names what it does, with the percent, the bytes and the estimate.
                        $prog = StorageJobProgressService::forJob($job, (string)$job['entity']);
                        $step = $prog['text'] ?? 'Running';
                        $progress = $prog['progress'] ?? 50;
                    } elseif ($jobOp === 'graduate' && (string)($job['phase'] ?? '') !== '') {
                        // #496: a conversion to plain folders names each step.
                        $phase = (string)$job['phase'];
                        // R14: the copies show rsync's own progress.
                        $copy = ($phase === 'copying' || $phase === 'copying-back')
                            ? self::graduateCopyProgress((string)($job['entity'] ?? '')) : null;
                        $step = self::graduatePhaseStep($phase, $copy, (string)($job['entity'] ?? ''));
                        $progress = self::graduatePhaseProgress($phase, $copy['pct'] ?? null);
                    } else {
                        $step = 'Running';
                        $progress = 50;
                    }
                    if (($entry['status'] ?? '') === ActivityService::STATUS_WAITING) {
                        // Forgejo #451: the wait does not count against the hard cap of
                        // the run that starts now.
                        ActivityService::update($opId, ['step' => $step, 'progress' => $progress, 'startedAt' => time()]);
                    } elseif (($entry['step'] ?? '') !== $step) {
                        ActivityService::update($opId, ['step' => $step, 'progress' => $progress]);
                    } else {
                        ActivityService::heartbeat($opId);
                    }
                    break;
                case 'deferred':
                    // #1381 UX: render the human "why" verbatim in the tray
                    // (single source: TaskService::deferReasonHuman) instead of
                    // leaking the jargon token "deferred (mount_busy)".
                    require_once __DIR__ . '/TaskService.php';
                    $op   = isset($job['op']) ? (string)$job['op'] : '';
                    $step = TaskService::deferReasonHuman($defer, $op);
                    // Forgejo #451: a deferred job is not at work. It waits for room or
                    // for a session to close. Park the tray entry as `waiting`, so the
                    // one-hour cap does not turn it into a false timeout. The next
                    // progress update (job running again) moves it back to `running`.
                    if (($entry['status'] ?? '') !== ActivityService::STATUS_WAITING
                        || ($entry['step'] ?? '') !== $step) {
                        ActivityService::wait($opId, $step, 25);
                    } else {
                        ActivityService::heartbeat($opId);
                    }
                    break;
                default: // queued
                    if (($entry['step'] ?? '') === 'queued') {
                        // An entry written before the plain wording: show the word, not the code.
                        ActivityService::update($opId, ['step' => 'Queued']);
                    } else {
                        ActivityService::heartbeat($opId);
                    }
                    break;
            }
            } finally {
                if ($jobLock !== null) {
                    self::releaseJobSyncLock($jobLock);
                }
            }
        }

        // Orphan safety net: a user job that completed and was reaped from the
        // ledger (or whose terminal transition was missed across a supervisor
        // restart) would otherwise leave a stuck 'running'/'queued' tray entry.
        // Finish any storage_job_* activity still marked active that has no live
        // ledger job. With the supervisor's real-time push this is rare; this
        // guarantees the pill never freezes mid-flight.
        $liveOpIds = [];
        foreach (self::listJobs(false) as $job) {
            $jid = (string)($job['job_id'] ?? '');
            if ($jid !== '') $liveOpIds[self::trayOpIdForJob($job, $jid)] = true;
        }
        foreach (ActivityService::listAll() as $a) {
            $opId = (string)($a['opId'] ?? '');
            if (strpos($opId, 'storage_job_') !== 0
                && strpos($opId, 'user_backup_home_') !== 0
                && strpos($opId, 'user_restore_home_') !== 0) continue;
            if (isset($liveOpIds[$opId])) continue;
            $st = (string)($a['status'] ?? '');
            if ($st === 'running' || $st === 'stalled' || $st === ActivityService::STATUS_WAITING) {   // R-137: a waiting row of a reaped job too
                ActivityService::finish($opId, '');
            }
        }
    }

    /**
     * R3: Resolve the finish step for a home bake/consolidate job.
     * Pure function — takes the sessions array (from listActiveSessionsForHome)
     * and the ZRAM upper dirty-MB count; returns the step string.
     *
     * Public so unit tests can invoke it directly without needing live tmux
     * sessions or a mounted ZRAM device (see HomePersistDirtyUpperTest).
     */
    /**
     * #567: the tray line for a bake that found nothing to write. commit_stack
     * (storage_ops.sh) writes /tmp/unraid-aicliagents/.bake_noop_<type>_<id> when
     * the writable layer is empty. A marker made since the job was queued counts;
     * an older one is stale. The marker is removed when read. Returns '' when the
     * bake wrote something.
     */
    public static function bakeNoopStep(string $entity, int $since): string
    {
        $parts = explode('/', $entity, 2);
        if (count($parts) !== 2) return '';
        $safe = preg_replace('/[^a-zA-Z0-9_-]/', '_', $parts[1]);
        $marker = SecretPaths::stateRoot() . '/.bake_noop_' . $parts[0] . '_' . $safe;
        if (!is_file($marker)) return '';
        $mtime = (int)@filemtime($marker);
        @unlink($marker);
        if ($mtime < $since) return '';
        return 'Nothing to save: there were no changes to write.';
    }

    public static function homeDoneStep(array $sessions, int $dirtyMb): string
    {
        if (!empty($sessions) && $dirtyMb > 8) {
            return "Saved — about {$dirtyMb} MB stays in RAM until the open sessions close.";
        }
        return '';
    }

    /**
     * R3: Returns approximate ZRAM upper-dir dirty data in MB (0 on any error
     * or missing dir). Called ONCE at done-transition, guarded by the active-
     * session check so du is not invoked on every poll.
     */
    private static function zramUpperDirtyMb(string $id): int
    {
        // #372: measure the upper the home's mount REALLY uses. Only an upper in
        // zram stays "in RAM"; a disk upper is not RAM, so it reports 0 here.
        require_once __DIR__ . '/StoragePathResolver.php';
        require_once __DIR__ . '/StorageMountService.php';
        $upper = StorageMountService::resolveHomeUpperPath($id) ?? '';
        if (strpos($upper, StoragePathResolver::zramBase() . '/') !== 0 || !is_dir($upper)) {
            return 0;
        }
        $out = shell_exec('du -sm ' . escapeshellarg($upper) . ' 2>/dev/null');
        if ($out === null || $out === '') {
            return 0;
        }
        return (int)$out;
    }

    /**
     * Ledger dir — AICLI_JOBS_DIR redirects for tests (PHPUnit / smoke isolation).
     * S-08 (#1353): job ledger — one <job_id>.json per tracked supervisor job.
     */
    public static function jobsDir(): string {
        $env = getenv('AICLI_JOBS_DIR');
        return ($env !== false && $env !== '') ? $env : SecretPaths::stateRoot() . '/supervisor/jobs';
    }

    /** Pidfile path — AICLI_SUPERVISOR_PIDFILE redirects for tests (a fake supervisor process). */
    public static function pidfilePath(): string {
        $env = getenv('AICLI_SUPERVISOR_PIDFILE');
        return ($env !== false && $env !== '') ? $env : self::PIDFILE;
    }

    /** Queue dir — AICLI_QUEUE_DIR redirects for tests. */
    public static function queueDir(): string {
        $env = getenv('AICLI_QUEUE_DIR');
        return ($env !== false && $env !== '') ? $env : SecretPaths::stateRoot() . '/supervisor/queue';
    }

    /** queue_helpers.sh path — AICLI_QUEUE_HELPERS redirects for tests (CI has no deployed tree). */
    private static function queueHelpersPath(): string {
        $env = getenv('AICLI_QUEUE_HELPERS');
        return ($env !== false && $env !== '') ? $env : self::QUEUE_HELPERS;
    }

    /**
     * Wait until any in-flight supervisor op for $type/$id has drained and the
     * queue holds no further work for that entity. Used by install-bg.php to
     * gate the agent binary swap on completion of a pre-install home bake
     * (WP #859 / AGENT_UPGRADE_HOME_BAKE_SYNC).
     *
     * Returns an array with:
     *   status      : 'completed' | 'no_pending_work' | 'timeout'
     *   waited_s    : seconds spent waiting (0 if no_pending_work returned fast)
     *
     * 'completed' means we observed a queued or running op for this entity
     * and watched it drain. 'no_pending_work' means we waited at least
     * $heartbeatGraceSec without ever seeing one queued or running (the normal
     * case when no sessions were close-required, or the supervisor is down).
     * 'timeout' means we hit $timeoutSec while an op for our entity was still
     * running — caller should proceed; commit_stack.sh's marker-timestamp
     * guard still protects against data loss.
     *
     * Polls at 500 ms; bounded by $timeoutSec. Heartbeat grace must be less
     * than the timeout; default 6 s covers the worst-case supervisor pickup
     * latency (5 s heartbeat + 1 s slack).
     */
    public static function waitForOpsToDrain(
        string $type,
        string $id,
        int $timeoutSec = 30,
        int $heartbeatGraceSec = 6,
        ?callable $onWait = null,
        float $onWaitEverySec = 15.0
    ): array {
        $startedAt = microtime(true);
        $deadline = $startedAt + max(1, $timeoutSec);
        $entity = $type . '/' . $id;
        $sawAction = false;
        $lastOnWait = 0.0;

        while (microtime(true) < $deadline) {
            $work = self::getWorkState();
            $busyForOurs = is_array($work)
                && ($work['state'] ?? '') === 'running'
                && ($work['entity'] ?? '') === $entity;

            $queuedForOurs = self::isQueuedFor($type, $id);

            if ($busyForOurs || $queuedForOurs) {
                $sawAction = true;
                // Caller-visible wait feedback (and activity-heartbeat refresh):
                // fire immediately on the first busy observation, then at most
                // every ~15 s. Never let a callback fault break the wait.
                // #443: the callback gets the live state of the save (see
                // saveSnapshot), so a caller can show the real phase and percentage.
                if ($onWait !== null && (microtime(true) - $lastOnWait) >= $onWaitEverySec) {
                    $lastOnWait = microtime(true);
                    try {
                        $onWait(self::saveSnapshot($work, $queuedForOurs, self::bakePercent($type, $id), time(), $entity));
                    } catch (\Throwable $e) { /* best-effort */ }
                }
            } else {
                $elapsed = microtime(true) - $startedAt;
                if ($sawAction) {
                    return ['status' => 'completed', 'waited_s' => (int) round($elapsed)];
                }
                if ($elapsed >= $heartbeatGraceSec) {
                    return ['status' => 'no_pending_work', 'waited_s' => (int) round($elapsed)];
                }
            }

            usleep(500000);
        }

        return ['status' => 'timeout', 'waited_s' => $timeoutSec];
    }

    /**
     * #443: the file in which the running bake of an entity keeps its mksquashfs
     * percentage. The supervisor sets AICLI_BAKE_PCT_FILE to this path for the
     * bake it starts (aicli-supervisor.sh, _op_bake). KEEP IN SYNC with that script.
     */
    public static function bakePercentPath(string $type, string $id): string {
        $safeType = preg_replace('/[^a-z]/', '', $type);
        $safeId   = preg_replace('/[^A-Za-z0-9._-]/', '_', $id);
        return SecretPaths::stateRoot() . '/bake-pct-' . $safeType . '-' . $safeId;
    }

    /**
     * #443: the percentage (0 to 100) of the bake that runs now for $type/$id.
     * Null when no bake writes one: the file is missing, is not a number, or was
     * last written more than 120 seconds ago (the writer repeats the number every
     * 5 seconds, so an old file belongs to a bake that ended).
     */
    public static function bakePercent(string $type, string $id, ?int $now = null): ?int {
        $path = self::bakePercentPath($type, $id);
        $mtime = @filemtime($path);
        if ($mtime === false || ($now ?? time()) - $mtime > 120) return null;
        $raw = trim((string)@file_get_contents($path));
        if ($raw === '' || preg_match('/^\d{1,3}$/D', $raw) !== 1) return null;
        $pct = (int)$raw;
        return $pct > 100 ? null : $pct;
    }

    /**
     * #443: what a save of $entity is doing now. Pure: the caller reads the inputs.
     *
     * @param ?array<string,mixed> $work   the supervisor work state (getWorkState)
     * @param bool                 $queued a request for the entity waits in the queue
     * @param ?int                 $pct    the bake percentage (bakePercent)
     * @return array{state:string,pct:?int,elapsed_s:int} state is 'running', 'waiting' or 'idle'
     */
    public static function saveSnapshot(?array $work, bool $queued, ?int $pct, int $now, string $entity): array {
        $running = is_array($work)
            && ($work['state'] ?? '') === 'running'
            && ($work['entity'] ?? '') === $entity;
        if ($running) {
            $since = (int)($work['op_started_at'] ?? 0);
            return [
                'state'     => 'running',
                'pct'       => $pct,
                'elapsed_s' => $since > 0 ? max(0, $now - $since) : 0,
            ];
        }
        return ['state' => $queued ? 'waiting' : 'idle', 'pct' => null, 'elapsed_s' => 0];
    }

    /**
     * Returns true if at least one queue request file targets $type/$id.
     * Filename convention (queue_helpers.sh): <prio>_<epoch>_<type>_<id>_<op>.req
     */
    private static function isQueuedFor(string $type, string $id): bool {
        if (!is_dir(self::queueDir())) {
            return false;
        }
        $safeType = preg_replace('/[^a-z]/', '', $type);
        $safeId   = preg_replace('/[^A-Za-z0-9._\-]/', '_', $id);
        $pattern  = self::queueDir() . '/*_*_' . $safeType . '_' . $safeId . '_*.req';
        $matches  = @glob($pattern);
        return is_array($matches) && !empty($matches);
    }

    // -------------------------------------------------------------------------
    // Public API — halts
    // -------------------------------------------------------------------------

    /**
     * Returns true if the entity (or a specific halt kind) has an active halt.
     *
     * @param string      $entity  'home/root' or 'agent/claude-code'
     * @param string|null $kind    optional sub-kind, e.g. 'consolidate-disabled', 'corrupt_layers'
     */
    public static function isHalted(string $entity, ?string $kind = null): bool {
        if ($kind !== null && $kind !== '') {
            return file_exists(self::haltPath($entity, $kind));
        }
        return self::anyHaltFor($entity);
    }

    /** The halt kinds that mean "the saved layers of this entity are not trusted". */
    public const DATA_HALT_KINDS = ['corrupt_layers', 'path_drift'];

    /**
     * #1131: the kind of halt that must stop a backup or a restore of the entity, or null.
     * Only corrupt_layers and path_drift count: a copy of untrusted layers is not a backup, and a restore
     * on top of them hides the fault. consolidate-disabled (a stopped merge) and the other boot-integrity
     * states do not stop either. The supervisor's halt files and the boot-integrity halt (HaltService) are both read.
     */
    public static function haltBlockingData(string $entity): ?string {
        foreach (self::DATA_HALT_KINDS as $kind) {
            if (file_exists(self::haltPath($entity, $kind))) return $kind;
        }
        if (strpos($entity, '/') !== false) {
            [$type, $id] = explode('/', $entity, 2);
            if (in_array($type, ['home', 'agent'], true) && $id !== '') {
                $state = (string)(HaltService::getHalt($type, $id)['state'] ?? '');
                if ($state === '' && HaltService::isHalted($type, $id)) {
                    // A state-only halt file with no sidecar: the file holds the state word.
                    $state = trim((string)@file_get_contents(HaltService::directory() . '/' . $type . '/' . $id));
                }
                if (in_array($state, self::DATA_HALT_KINDS, true)) return $state;
            }
        }
        return null;
    }

    /**
     * #1131: no kind means "any halt for this entity". The supervisor script always writes
     * <entity>:<kind>, so a check of the bare name alone found nothing. This looks for the bare
     * name, every <entity>:<kind> file, and the boot-integrity halt of HaltService.
     */
    private static function anyHaltFor(string $entity): bool {
        $safe = basename(self::haltPath($entity));
        $dir = self::haltsDir();
        foreach (@scandir($dir) ?: [] as $name) {
            if ($name === '.' || $name === '..') continue;
            if (($name === $safe || strpos($name, $safe . ':') === 0) && is_file($dir . '/' . $name)) {
                return true;
            }
        }
        if (strpos($entity, '/') !== false) {
            [$type, $id] = explode('/', $entity, 2);
            if (in_array($type, ['home', 'agent'], true) && $id !== '' && HaltService::isHalted($type, $id)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Clears a halt for the entity (or a specific halt kind).
     *
     * @param string      $entity
     * @param string|null $kind
     */
    public static function clearHalt(string $entity, ?string $kind = null): bool {
        $path = self::haltPath($entity, $kind);
        if (!file_exists($path)) {
            return true;
        }
        return @unlink($path) !== false;
    }

    // -------------------------------------------------------------------------
    // Public API — consolidate failure tracking
    // -------------------------------------------------------------------------

    /**
     * Returns the current consecutive consolidate failure count for the entity.
     */
    public static function consolidateFailureCount(string $entity): int {
        $path = self::consolidateFailPath($entity);
        if (!file_exists($path)) {
            return 0;
        }
        $raw = @file_get_contents($path);
        if ($raw === false) {
            return 0;
        }
        return max(0, (int)trim($raw));
    }

    /**
     * Resets the consolidate failure counter for the entity.
     * Called when a user-clicked consolidate succeeds.
     */
    public static function resetConsolidateFailures(string $entity): bool {
        $path = self::consolidateFailPath($entity);
        if (!file_exists($path)) {
            return true;
        }
        return @unlink($path) !== false;
    }

    // -------------------------------------------------------------------------
    // Private helpers
    // -------------------------------------------------------------------------

    /**
     * True only for the fresh, exact A181 smoke marker. The optional environment
     * path keeps unit coverage isolated from a live host. Invalid, future-dated,
     * or stale markers are removed so a failed smoke can suppress production
     * healing for at most two minutes.
     */
    private static function startSuppressed(): bool {
        $override = getenv('AICLI_SUPERVISOR_START_SUPPRESS_FILE');
        $path = ($override !== false && $override !== '')
            ? $override
            : self::suppressStartFile();
        if (!is_file($path)) {
            return false;
        }

        $raw = @file_get_contents($path);
        $mtime = @filemtime($path);
        $age = ($mtime === false) ? PHP_INT_MAX : time() - $mtime;
        if (trim((string)$raw) === self::SUPPRESS_START_MAGIC
            && $age >= 0
            && $age <= self::SUPPRESS_START_MAX_AGE) {
            return true;
        }

        @unlink($path);
        return false;
    }

    /**
     * Builds the halt file path for an entity (and optional kind).
     */
    private static function haltPath(string $entity, ?string $kind = null): string {
        // Keep this name aligned with _halt_path() in aicli-supervisor.sh.
        $safeEntity = str_replace(['/', ' '], ['_', '_'], $entity);
        $base = self::haltsDir() . '/' . $safeEntity;
        if ($kind !== null && $kind !== '') {
            return $base . ':' . $kind;
        }
        return $base;
    }

    /**
     * Builds the consolidate-fails file path for an entity.
     */
    private static function consolidateFailPath(string $entity): string {
        $safeEntity = str_replace(['/', ' '], ['__', '__'], $entity);
        return self::consolidateFailsDir() . '/' . $safeEntity;
    }

    /**
     * Read and return the integer PID from the pidfile, or null.
     */
    private static function readPidfile(): ?int {
        if (!file_exists(self::pidfilePath())) {
            return null;
        }
        $raw = @file_get_contents(self::pidfilePath());
        if ($raw === false) {
            return null;
        }
        $pid = (int) trim($raw);
        return ($pid > 0) ? $pid : null;
    }

    /**
     * Returns true if the given PID is alive (signal 0 succeeds).
     */
    private static function pidAlive(int $pid): bool {
        return @posix_kill($pid, 0) === true;
    }

    /**
     * Returns true if $pid is alive AND its cmdline carries our script path.
     */
    private static function pidOwnsScript(int $pid): bool {
        if (!self::pidAlive($pid)) {
            return false;
        }
        $cmdline = @file_get_contents("/proc/{$pid}/cmdline");
        if ($cmdline === false) {
            return false;
        }
        $cmdline = str_replace("\0", ' ', $cmdline);
        return strpos($cmdline, self::SCRIPT_PATH) !== false;
    }

    /**
     * Reads and JSON-decodes a file. Returns the decoded array or null on any failure.
     *
     * @return array<string, mixed>|null
     */
    private static function readJsonFile(string $path): ?array {
        if (!file_exists($path) || !is_readable($path)) {
            return null;
        }
        $raw = @file_get_contents($path);
        if ($raw === false || $raw === '') {
            return null;
        }
        $decoded = @json_decode($raw, true);
        if (!is_array($decoded)) {
            return null;
        }
        return $decoded;
    }
}
