<?php
/**
 * <module_context>
 *     <name>StorageMountService</name>
 *     <description>Mounting and lifecycle management for AICliAgents storage.</description>
 *     <dependencies>LogService, ConfigService, TraceContext</dependencies>
 *     <constraints>Under 150 lines. Manages SquashFS + OverlayFS stacks.</constraints>
 * </module_context>
 *
 * @internal Storage-component internal (Epic #1310). Consumers must express intent
 *           via the FileStorage facade (ensureReady / persist / release / status) —
 *           never call ensureHomeMounted / ensureAgentMounted / commitChanges
 *           directly. Enforced by RegressionGuardsTest::testEpic1310ConsumersUseFacadeNotOwnerMethods.
 */

namespace AICliAgents\Services;

require_once __DIR__ . '/PerfTrace.php';

class StorageMountService {
    // SIDE_BY_SIDE_AGENT_INSTALLS.md Phase 1 (2026-09-09): AGENT_MNT_BASE used to
    // duplicate AgentRegistry::AGENT_BASE's literal value under a different name.
    // Removed in favour of AgentRegistry::agentPath() at both call sites below —
    // one fewer place that would have needed updating for a version-aware path.
    /** Tests only: a mount table text that isMounted() and isHomeMountHealthy() read instead of /proc/mounts. Production never sets it. */
    public static ?string $mountTableForTests = null;

    /** The migration lock file in RAM (the state root under test is the sandbox). */
    public static function migrationLock(): string { return SecretPaths::stateRoot() . "/migration.lock"; }
    /** The emergency-mode flag in RAM (the state root under test is the sandbox). */
    public static function emergencyFlag(): string { return SecretPaths::stateRoot() . "/.emergency_mode"; }
    /** The emergency home folder in RAM (the state root under test is the sandbox). */
    public static function emergencyHome(): string { return SecretPaths::stateRoot() . "/emergency_home"; }

    /** @phpstan-impure The marker and migration status can change between checks. */
    public static function isMigrationInProgress() {
        require_once __DIR__ . '/FileStorage.php';
        if (FileStorage::isMigrationInProgress()) return true;
        return self::isBackendMigrationInProgress();
    }

    /**
     * The engine migration has a separate lock and marker from a path move.
     * @phpstan-impure The lock and marker state can change between checks.
     */
    public static function isBackendMigrationInProgress(): bool {
        if (file_exists(self::migrationLock())) return true;
        require_once __DIR__ . '/FileStorage.php';
        return class_exists(StorageBackendMigrationService::class)
            ? StorageBackendMigrationService::isMigrationInProgress()
            : FileStorage::isBackendMigrationInProgress();
    }

    /**
     * #880: does an engine change of the HOMES kind (or the older one-engine path) own the storage now?
     * A change of the agents kind does not. This blocks only a NEW home mount: a home that is already
     * mounted and healthy keeps working (see homeMountBlockedResult()).
     * @phpstan-impure The lock and status can change between checks.
     */
    public static function homeMountBlockedByBackendMigration(): bool {
        if (file_exists(self::migrationLock())) return true;
        require_once __DIR__ . '/FileStorage.php';
        return class_exists(StorageBackendMigrationService::class)
            ? StorageBackendMigrationService::isMigrationInProgress(StorageBackendPolicyService::KIND_HOMES)
            : FileStorage::isBackendMigrationInProgress();
    }

    /** #880: the same for the AGENTS kind. @phpstan-impure */
    public static function agentMountBlockedByBackendMigration(): bool {
        if (file_exists(self::migrationLock())) return true;
        require_once __DIR__ . '/FileStorage.php';
        return class_exists(StorageBackendMigrationService::class)
            ? StorageBackendMigrationService::isMigrationInProgress(StorageBackendPolicyService::KIND_AGENTS)
            : FileStorage::isBackendMigrationInProgress();
    }

    /**
     * #1213: is a storage PATH move queued or running? True from the moment the request takes its claim (before it closes
     * the workspaces) to the end of the job, so it covers the time before the crash-safe marker exists. The browser opened
     * the closed workspaces again in that time, and the move then failed at the home lock. Every launch and every mount
     * asks this. A path move that is only a marker (a crashed one that boot resumes) is covered by the marker check.
     * @phpstan-impure The claim file can appear or go between two checks.
     */
    public static function pathMoveActive(): bool {
        require_once __DIR__ . '/FileStorage.php';
        require_once __DIR__ . '/StoragePathMoveJobService.php';
        return StoragePathMoveJobService::hasPending() || FileStorage::isMigrationInProgress();
    }

    /**
     * #1213: the processes that hold the home mount lock of a user, for the log line of a lock timeout.
     * Reads /proc/<pid>/fd only. Empty when nobody holds the file open.
     * @return list<array{pid:int,cmd:string}>
     */
    public static function homeLockHolders(string $user): array {
        $safeUser = preg_replace('/[^a-zA-Z0-9_.-]/', '_', $user) ?: 'unknown';
        $lockFile = rtrim(SecretPaths::stateRoot(), '/') . "/home_mount_{$safeUser}.lock";
        $real = @realpath($lockFile);
        if ($real === false) return [];
        $out = [];
        foreach (@glob('/proc/[0-9]*/fd/*') ?: [] as $fd) {
            if (@readlink($fd) !== $real) continue;
            $pid = (int)explode('/', $fd)[2];
            if (isset($out[$pid])) continue;
            $cmd = trim(str_replace("\0", ' ', (string)@file_get_contents("/proc/$pid/cmdline")));
            $out[$pid] = ['pid' => $pid, 'cmd' => substr($cmd !== '' ? $cmd : 'unknown', 0, 120)];
        }
        return array_values($out);
    }

    /**
     * Return a transient exit-2 result when a path move owns the marker or the claim.
     * @phpstan-impure A move can start while a home mount waits for its lock.
     */
    private static function deferForPathMoveIfActive($user, int &$exit): bool {
        require_once __DIR__ . '/FileStorage.php';
        if (!self::pathMoveActive()) return false;
        $exit = 2;
        $safeUser = preg_replace('/[^a-zA-Z0-9_-]/', '_', (string)$user);
        $marker = SecretPaths::stateRoot() . "/.bake_defer_reason_home_{$safeUser}";
        @mkdir(dirname($marker), 0755, true);
        @file_put_contents($marker, 'storage_move_active');
        return true;
    }

    /**
     * Acquire the same per-user lock that serializes home mounts.
     * A caller that changes the home path must stop if it cannot acquire this lock.
     *
     * @return resource|false
     */
    public static function acquireHomeMountLock(string $user, ?float $waitS = null) {
        $safeUser = preg_replace('/[^a-zA-Z0-9_.-]/', '_', $user) ?: 'unknown';
        $lockFile = rtrim(SecretPaths::stateRoot(), '/') . "/home_mount_{$safeUser}.lock";
        $lock = @fopen($lockFile, 'c');
        if ($lock === false) return false;

        $waitS = $waitS ?? self::HOME_MOUNT_LOCK_WAIT_S;
        $deadline = microtime(true) + max(0.0, $waitS);
        while (!flock($lock, LOCK_EX | LOCK_NB)) {
            if (microtime(true) >= $deadline) {
                fclose($lock);
                return false;
            }
            usleep(100000);
        }
        return $lock;
    }

    /** Release a lock returned by acquireHomeMountLock(). */
    public static function releaseHomeMountLock($lock): void {
        if (!is_resource($lock)) return;
        flock($lock, LOCK_UN);
        fclose($lock);
    }

    public static function isEmergencyMode() {
        return file_exists(self::emergencyFlag());
    }

    /**
     * S-05 (#1352): the durable degraded flag — written by degraded_state.sh as
     * the reboot-surviving counterpart of the tmpfs EMERGENCY_FLAG. Lets the UI /
     * boot-time consumers see that the PREVIOUS session ended degraded even after
     * the reboot wiped /tmp.
     *
     * @return array{active: bool, reason: string|null, set_at: string|null}
     */
    public static function degradedState(): array {
        $path = StoragePathResolver::degradedStatePath();
        if (!is_file($path)) {
            return ['active' => false, 'reason' => null, 'set_at' => null];
        }
        $decoded = json_decode((string)@file_get_contents($path), true);
        if (!is_array($decoded)) {
            return ['active' => true, 'reason' => 'unknown', 'set_at' => null];
        }
        return [
            'active' => true,
            'reason' => isset($decoded['reason']) ? (string)$decoded['reason'] : 'unknown',
            'set_at' => isset($decoded['set_at']) ? (string)$decoded['set_at'] : null,
        ];
    }

    /**
     * Is the filesystem that owns $path mounted and safe to write to?
     *
     * /mnt/user and /mnt/user0 are ordinary directories on rootfs until shfs
     * mounts them. Treating those stubs as usable can make a boot-time
     * auto-launch create files beneath them, which then prevents Unraid from
     * mounting the user-share filesystem at all. Match mount-table targets
     * exactly: the former substring check let a /mnt/user0 entry incorrectly
     * satisfy a /mnt/user check.
     *
     * $mounts is an explicit test seam; production callers read /proc/mounts.
     */
    public static function isBackingMountAvailable(string $path, ?string $mounts = null): bool {
        if ($path === '') return false;

        $target = null;
        if (preg_match('#^/mnt/(user0?)(/|$)#', $path, $m)) {
            $target = '/mnt/' . $m[1];
        } elseif (preg_match('#^/mnt/(disk\d+)(/|$)#', $path, $m)) {
            $target = '/mnt/' . $m[1];
        }

        if ($target === null) return true;
        $mounts = $mounts ?? (@file_get_contents('/proc/mounts') ?: '');
        return self::mountTableHasTarget($mounts, $target);
    }

    /** Pure parser for /proc/mounts-style rows. */
    public static function mountTableHasTarget(string $mounts, string $target): bool {
        foreach (preg_split('/\r?\n/', $mounts) ?: [] as $line) {
            $fields = preg_split('/\s+/', trim($line));
            if (!isset($fields[1])) continue;
            if (self::decodeMountField($fields[1]) === $target) return true;
        }
        return false;
    }

    /**
     * R-128 (#662): /proc/mounts writes a space, a tab, a newline and a backslash in a field
     * as the octal escapes \040, \011, \012 and \134. Decode them. Pure.
     */
    public static function decodeMountField(string $field): string {
        return str_replace(['\\040', '\\011', '\\012', '\\134'], [' ', "\t", "\n", '\\'], $field);
    }

    /** R-128 (#662): is an overlay mounted at exactly $mnt in a /proc/mounts-style table? Pure. */
    public static function overlayMountedAt(string $mounts, string $mnt): bool {
        foreach (preg_split('/\r?\n/', $mounts) ?: [] as $line) {
            $fields = preg_split('/\s+/', trim($line));
            if (!isset($fields[2]) || $fields[0] !== 'overlay' || $fields[2] !== 'overlay') continue;
            if (self::decodeMountField($fields[1]) === $mnt) return true;
        }
        return false;
    }

    /** Runtime check: does this path exist and is its backing storage usable? */
    public static function isPathAvailable(string $path): bool {
        if (!self::isBackingMountAvailable($path)) return false;
        return is_dir($path) && is_readable($path);
    }

    /**
     * #757: is the storage that holds this path mounted? Use it after
     * isPathAvailable() fails, to tell "the array or pool is not mounted"
     * from "the storage is mounted but the folder is gone".
     *
     * An array path (/mnt/user, /mnt/diskN) needs its mount row. A pool path
     * (classification pool:<name>) needs the row for /mnt/<name>. Every other
     * class (flash, ram, unassigned, unknown) has no mount we can check, so
     * the answer is true.
     *
     * $mounts is an explicit test seam; production reads /proc/mounts.
     */
    public static function isBackingStorageMounted(string $path, string $classification, ?string $mounts = null): bool {
        $mounts = $mounts ?? (@file_get_contents('/proc/mounts') ?: '');
        if (!self::isBackingMountAvailable($path, $mounts)) return false;
        if (strpos($classification, 'pool:') === 0) {
            $pool = substr($classification, 5);
            if ($pool === '') return true;
            return self::mountTableHasTarget($mounts, '/mnt/' . $pool);
        }
        // An unassigned disk or a remote share mounts at /mnt/disks/<name> or
        // /mnt/remotes/<name>. When that share is down, the folder is not "gone".
        if (preg_match('#^/mnt/(disks|remotes)/([^/]+)#', $path, $m)) {
            return self::mountTableHasTarget($mounts, '/mnt/' . $m[1] . '/' . $m[2]);
        }
        return true;
    }

    /** Forgejo #558: written by event/stopping, removed by event/disks_mounted. */
    private static function arrayStoppingFlagPath(): string {
        return rtrim(SecretPaths::stateRoot(), '/') . '/.array_stopping';
    }

    /**
     * Forgejo #558: is the array stopping?
     *
     * A pool (for example /mnt/datapool) stays mounted until the very end of an
     * array stop, so isPathAvailable() still says yes. On 2026-10-17 an open
     * browser tab started three workspaces again on prod02 seconds after the
     * stop hook closed them, and the pool could not be exported for 80+ minutes.
     * True when var.ini says fsState="Stopping", or when the stop hook wrote its
     * flag (the hook can run before emhttpd writes var.ini).
     * R-129 (#662): an aborted array stop leaves the flag, and nothing removes it until the
     * next array start. The flag counts for at most 3 hours, and not at all when var.ini says
     * the array is Started and the flag is older than 2 minutes (the hook can run before
     * emhttpd writes var.ini, so a young flag is still trusted).
     * $varIni, $flag and $now are test seams; production reads the live files.
     */
    public static function isArrayStopping(?string $varIni = null, ?string $flag = null, ?int $now = null): bool {
        $ini = $varIni ?? (string)@file_get_contents('/var/local/emhttp/var.ini');
        if (preg_match('/^fsState="Stopping"/m', $ini)) return true;
        $f = $flag ?? self::arrayStoppingFlagPath();
        clearstatcache(true, $f);
        if (!file_exists($f)) return false;
        $age = ($now ?? time()) - (int)@filemtime($f);
        if ($age > self::ARRAY_STOPPING_FLAG_MAX_AGE) return false;
        if ($age > self::ARRAY_STOPPING_FLAG_GRACE && preg_match('/^fsState="Started"/m', $ini)) return false;
        return true;
    }

    /**
     * Forgejo #1016: is Unraid starting the array during this boot?
     * fsState=Starting is direct evidence. Otherwise, an enabled array
     * autostart counts only until disks_mounted writes its RAM marker.
     * Optional paths are test seams; tests never read live host files.
     */
    public static function isArrayStarting(
        ?string $varIniPath = null,
        ?string $diskCfgPath = null,
        ?string $mountedMarkerPath = null
    ): bool {
        $ini = @file_get_contents($varIniPath ?? '/var/local/emhttp/var.ini');
        if (is_string($ini) && preg_match('/^\s*fsState="Starting"\s*$/m', $ini) === 1) return true;

        $diskCfg = @file_get_contents($diskCfgPath ?? '/boot/config/disk.cfg');
        if (!is_string($diskCfg) || preg_match('/^\s*startArray="yes"\s*$/m', $diskCfg) !== 1) return false;

        $marker = $mountedMarkerPath
            ?? rtrim(SecretPaths::stateRoot(), '/') . '/.array_mounted_this_boot';
        clearstatcache(true, $marker);
        return !file_exists($marker);
    }

    /** #910: written by event/stopping on a reboot or power-off, removed by event/disks_mounted. */
    private static function hostShutdownFlagPath(): string {
        return rtrim(SecretPaths::stateRoot(), '/') . '/.system_shutdown';
    }

    /** #910: the message a start returns while the server shuts down. */
    const HOST_SHUTDOWN_MESSAGE = 'The server is shutting down.';

    /** #910: the flag counts for at most this long (seconds). A shutdown ends in minutes. */
    const HOST_SHUTDOWN_FLAG_MAX_AGE = 10800;
    /** #910: a flag older than this is stale when var.ini says the array is Started (seconds). */
    const HOST_SHUTDOWN_FLAG_GRACE = 300;

    /**
     * #910: is this host going down (reboot or power-off)?
     *
     * On 2026-11-05 the UPS shut prod02 down. The stop hook closed every session at
     * 12:53:30. Storage is on flash there, so the array-stop guards (#558, #761) let a
     * web request mount the home again at 12:53:38, and an open tab sent `start` every
     * 10 seconds until 12:55:03. A plain array stop must keep letting a flash
     * workspace run, so this is a separate predicate: it is true only for a host going down.
     *
     * The signal is the flag `.system_shutdown` that event/stopping writes (the flag of
     * #853; the supervisor reads it too) when pgrep, the runlevel (0 or 6) or systemd say
     * the host goes down. Unraid gives PHP no shutdown signal: var.ini says only that the
     * array stops, and /var/run/utmp is binary. The flag lives on tmpfs, so a reboot
     * clears it. event/disks_mounted removes it, so an aborted shutdown ends with the next
     * array start. Safety net: the flag is ignored after 3 hours, and after 5 minutes when
     * var.ini says the array is Started.
     * $varIni, $flag and $now are test seams.
     */
    public static function isHostShuttingDown(?string $varIni = null, ?string $flag = null, ?int $now = null): bool {
        $f = $flag ?? self::hostShutdownFlagPath();
        clearstatcache(true, $f);
        if (!file_exists($f)) return false;
        $age = ($now ?? time()) - (int)@filemtime($f);
        if ($age > self::HOST_SHUTDOWN_FLAG_MAX_AGE) return false;
        $ini = $varIni ?? (string)@file_get_contents('/var/local/emhttp/var.ini');
        if ($age > self::HOST_SHUTDOWN_FLAG_GRACE && preg_match('/^fsState="Started"/m', $ini)) return false;
        return true;
    }

    /**
     * #910: true while the host goes down. Writes ONE log line per shutdown, not one per
     * request: the marker `.system_shutdown.logged` is created exclusively, so only one
     * of many concurrent requests logs. event/stopping removes the marker before it
     * writes the flag, and event/disks_mounted removes both.
     * $what names the step that was refused. $flag, $varIni and $now are test seams.
     */
    public static function refuseWhileHostShutsDown(string $what, ?string $flag = null, ?string $varIni = null, ?int $now = null): bool {
        if (!self::isHostShuttingDown($varIni, $flag, $now)) return false;
        $marker = ($flag ?? self::hostShutdownFlagPath()) . '.logged';
        $fp = @fopen($marker, 'x');
        if ($fp !== false) {
            fclose($fp);
            LogService::log("The server is shutting down: $what is refused. The plugin starts and mounts nothing until the server is back.", LogService::LOG_INFO, "StorageMountService");
        }
        return true;
    }

    /** R-129 (#662): the stop flag is ignored when it is older than this (seconds). */
    const ARRAY_STOPPING_FLAG_MAX_AGE = 10800;
    /** R-129 (#662): a flag older than this is stale when var.ini says the array is Started (seconds). */
    const ARRAY_STOPPING_FLAG_GRACE = 120;

    /**
     * Forgejo #558: must a start of a workspace in $path wait for the array?
     * Only a folder on the array or a pool waits; a folder on flash, RAM or an
     * unassigned disk does not keep the array from stopping.
     * $class, $varIni and $flag are test seams.
     */
    public static function startBlockedByArrayStop(string $path, ?string $class = null, ?string $varIni = null, ?string $flag = null): bool {
        if ($path === '') return false;
        $class = $class ?? self::classifyPath($path);
        if ($class !== 'array' && strpos($class, 'pool:') !== 0) return false;
        return self::isArrayStopping($varIni, $flag);
    }

    /**
     * Issue #761 (GitHub #10): is the array stopping while the plugin's own storage
     * (the agent images or the homes) is on the array or a pool?
     *
     * A workspace folder on flash or RAM passes startBlockedByArrayStop(). But a start
     * still mounts the agent and the home from their persist paths, and that mount
     * holds the pool. This is the one predicate for the mount refusals: "the array
     * is stopping AND the storage is on the array or a pool". Storage on flash or
     * RAM is never blocked. The shell twin is aicli_blocked_by_array_stop().
     * $varIni, $flag, $agentClass and $homeClass are test seams.
     */
    public static function storageBlockedByArrayStop(?string $varIni = null, ?string $flag = null, ?string $agentClass = null, ?string $homeClass = null): bool {
        if (!self::isArrayStopping($varIni, $flag)) return false;
        require_once __DIR__ . '/StoragePathResolver.php';
        $agentClass = $agentClass ?? self::classifyPath(StoragePathResolver::agentPersistPath());
        if ($agentClass === 'array' || strpos($agentClass, 'pool:') === 0) return true;
        $homeClass = $homeClass ?? self::classifyPath(StoragePathResolver::homePersistPath('root'));
        return $homeClass === 'array' || strpos($homeClass, 'pool:') === 0;
    }

    /**
     * Issue #761 (GitHub #10): is $path on the array or a pool while the array is not
     * started? Its storage is then missing by design, and event/stopping records that
     * once as the degraded state array_stopped_storage_on_array. The polled mount
     * paths use this to skip a warning that would reach syslog on every request.
     * A pool that is missing while the array is Started still logs.
     * $varIni and $class are test seams.
     */
    public static function storageDownWithArray(string $path, ?string $varIni = null, ?string $class = null): bool {
        if ($path === '') return false;
        $ini = $varIni ?? (string)@file_get_contents('/var/local/emhttp/var.ini');
        if (!preg_match('/^fsState="([^"]*)"/m', $ini, $m) || $m[1] === 'Started') return false;
        $class = $class ?? self::classifyPath($path);
        return $class === 'array' || strpos($class, 'pool:') === 0;
    }

    /** Forgejo #558: the message the start request returns while the array stops. */
    const ARRAY_STOPPING_MESSAGE = 'The array is stopping. This workspace starts again after the array is started.';

    /** @var (callable(string):string)|null test seam: replaces the classify-path.sh call in classifyPath(). */
    public static $classifyProbe = null;

    /**
     * Classify a path by storage type. Delegates to classify-path.sh (single source of truth).
     * Returns: 'flash' | 'array' | 'pool:<name>' | 'unassigned' | 'ram' | 'unknown'
     */
    public static function classifyPath(string $path): string {
        if (self::$classifyProbe !== null) return (string)(self::$classifyProbe)($path);
        if (empty($path)) return 'unknown';
        $script = "/usr/local/emhttp/plugins/unraid-aicliagents/src/scripts/storage/classify-path.sh";
        if (!file_exists($script)) {
            // Fallback: basic classification without disks.ini pool detection
            if (strpos($path, '/boot/') === 0 || $path === '/boot') return 'flash';
            if (strpos($path, '/tmp/') === 0 || $path === '/tmp') return 'ram';
            if (preg_match('#^/mnt/(user0?|disk\d+)(/|$)#', $path)) return 'array';
            if (preg_match('#^/mnt/(disks|remotes)(/|$)#', $path)) return 'unassigned';
            return 'unknown';
        }
        $result = trim((string)shell_exec("bash " . escapeshellarg($script) . " " . escapeshellarg($path) . " 2>/dev/null"));
        return !empty($result) ? $result : 'unknown';
    }

    /** Does this path depend on the Unraid array or a pool? */
    public static function isArrayDependent(string $path): bool {
        $class = self::classifyPath($path);
        return ($class === 'array' || strpos($class, 'pool:') === 0);
    }

    /** Legacy stubs. OverlayFS is always writable via ZRAM. */
    public static function lock() { return true; }
    public static function unlock() { return true; }

    /**
     * WP #1309: classify a storagectl `mount` exit code as "the entity's
     * storage is usable right now". After op_mount became busy-safe, a mount
     * can DEFER (exit 2) when the overlay is busy — it keeps the LIVE mount
     * (the upper holds all data; only the lower refresh waits for idle), so
     * exit 2 is a usable mount, not a failure. Pure predicate so the launch
     * callers (ensureHomeMounted / ensureAgentMounted) share one definition.
     *   0 → true (mounted/refreshed) · 2 → true (deferred, live mount kept)
     *   1 / other non-zero → false (hard failure)
     */
    public static function mountResultIsUsable(int $res): bool {
        return $res === 0 || $res === 2;
    }

    /**
     * 2026-09-25 (docs/specs/SIDE_BY_SIDE_AGENT_INSTALLS.md "a mount waits out
     * a short storage-lock hold"): mount deferrals that end by themselves within
     * seconds. bake_lock_held = another operation holds the entity lock;
     * storage_move_active = an exclusive move owns the home path. Other deferrals
     * such as target_not_mounted are not retried.
     */
    public const TRANSIENT_MOUNT_DEFER_REASONS = ['bake_lock_held', 'storage_move_active'];

    /** Total time a mount call may spend on transient deferrals, retries included. */
    public const MOUNT_DEFER_BUDGET_S = 30;

    /** Pause between two attempts after a transient deferral. */
    public const MOUNT_DEFER_RETRY_PAUSE_S = 2;

    /** The defer_reason of a storagectl result (its JSON line in the output), or null. */
    public static function mountDeferReason(array $out): ?string {
        for ($i = count($out) - 1; $i >= 0; $i--) {
            $line = trim((string)$out[$i]);
            if ($line === '' || $line[0] !== '{') continue;
            $j = json_decode($line, true);
            if (is_array($j) && array_key_exists('defer_reason', $j)) {
                $r = $j['defer_reason'];
                return is_string($r) && $r !== '' ? $r : null;
            }
        }
        return null;
    }

    /**
     * Run one storagectl mount, and retry it within a bounded budget when it
     * DEFERS for a transient reason and left no live overlay. Before, a single
     * such deferral made ensureReady report the agent as unavailable, and the
     * workspace showed "[Agent Binary Missing]" for an agent that was installed.
     * A real failure (any exit other than 2) and a non-transient deferral return
     * at once, with no retry.
     *
     * @param callable(int):array{0:int,1:array} $attempt runs storagectl mount;
     *        its argument is the lock wait (seconds) storagectl may spend.
     * @param callable():bool $isMounted whether the target is mounted now.
     * @param string $label "agent <id>" / "home <user>" for the log line.
     * @param callable|null $sleep  test seam: fn(int $seconds).
     * @param callable|null $now    test seam: fn(): float seconds.
     * @return array{res:int, out:array, usable:bool, attempts:int, defer_reason:?string}
     */
    public static function runMountWithTransientRetry(
        callable $attempt, callable $isMounted, string $label,
        ?callable $sleep = null, ?callable $now = null
    ): array {
        $sleep = $sleep ?? static function (int $s): void { sleep($s); };
        $now = $now ?? static function (): float { return microtime(true); };
        $deadline = $now() + self::MOUNT_DEFER_BUDGET_S;
        $attempts = 0;
        while (true) {
            $remaining = (int)floor($deadline - $now());
            // storagectl waits for the lock itself; never past this call's budget.
            [$res, $out] = $attempt(max(0, min(20, $remaining)));
            $attempts++;
            $res = (int)$res;
            $reason = ($res === 2) ? self::mountDeferReason($out) : null;
            if ($res === 2 && $reason === 'storage_move_active') {
                // The move owns the global lock and will wait for this user's
                // mount lock. Return now so the caller releases that lock.
                return ['res' => $res, 'out' => $out, 'usable' => false, 'attempts' => $attempts, 'defer_reason' => $reason];
            }
            $usable = self::mountResultIsUsable($res) && !($res === 2 && !$isMounted());
            if ($usable || $res !== 2 || !in_array($reason, self::TRANSIENT_MOUNT_DEFER_REASONS, true)) {
                return ['res' => $res, 'out' => $out, 'usable' => $usable, 'attempts' => $attempts, 'defer_reason' => $reason];
            }
            $remaining = $deadline - $now();
            if ($remaining < self::MOUNT_DEFER_RETRY_PAUSE_S) {
                LogService::log("Mount of $label still deferred ($reason) after $attempts attempt(s) within " . self::MOUNT_DEFER_BUDGET_S . "s — giving up for now.", LogService::LOG_WARN, "StorageMountService");
                return ['res' => $res, 'out' => $out, 'usable' => false, 'attempts' => $attempts, 'defer_reason' => $reason];
            }
            LogService::log("Mount of $label deferred ($reason: another storage operation holds its lock) with no live overlay — retrying in " . self::MOUNT_DEFER_RETRY_PAUSE_S . "s (attempt " . ($attempts + 1) . ").", LogService::LOG_INFO, "StorageMountService");
            $sleep(self::MOUNT_DEFER_RETRY_PAUSE_S);
        }
    }

    private const STORAGECTL = '/usr/local/emhttp/plugins/unraid-aicliagents/src/scripts/storage/storagectl.sh';

    /**
     * The storagectl dispatcher every call here shells out to. AICLI_STORAGECTL is the
     * test-only script-path override (the same hook FileStorage honours); production
     * never sets it, so the deployed script runs.
     */
    private static function storagectlScript(): string {
        $e = getenv('AICLI_STORAGECTL');
        return ($e !== false && $e !== '') ? $e : self::STORAGECTL;
    }

    /** exec one `storagectl mount` with the given lock wait; returns [exit, output lines]. */
    private static function execStoragectlMount(string $args, int $lockWaitS): array {
        if (is_callable(self::$storagectlMountProbe)) {
            return (self::$storagectlMountProbe)($args, $lockWaitS);
        }
        $script = self::storagectlScript();
        $out = [];
        $res = 1;
        // nosemgrep: php.lang.security.exec-use.exec-use
        exec(TraceContext::shellPrefix() . "AICLI_MOUNT_LOCK_WAIT_S=" . (int)$lockWaitS . " bash " . escapeshellarg($script) . " mount " . $args . " 2>&1", $out, $res);
        return [(int)$res, $out];
    }

    /** @var (callable(string,int):array)|null Test seam for the storagectl mount command. */
    public static $storagectlMountProbe = null;

    /**
     * Ensures the agent binary storage is mounted for a specific agent.
     *
     * Mounts are only considered healthy if the registered binary path is actually
     * readable through the mount. Overlay mounts can end up in a "phantom" state
     * where /proc/mounts shows them as active but the SquashFS lowerdir has been
     * unmounted/replaced (e.g., after an agent upgrade swaps in a new .sqsh). In
     * that state only the ZRAM upper-layer files are visible — the binary is
     * gone and launches fail with MODULE_NOT_FOUND. We detect this, lazy-unmount
     * the phantom, and fall through to rebuild the stack cleanly.
     */

    /**
     * Bug #1065: mount every installed agent's overlay. Called from
     * events/disks_mounted (at array start) and InitService boot-marker so
     * the agent binaries are available to ANY shell on the host immediately
     * after reboot — not just to terminals opened through the plugin's UI.
     *
     * Without this, the forum-reported failure is:
     *   bash: <agentBase>/<id>/node_modules/.bin/<cli>: No such file or directory
     *   (<agentBase> is AgentRegistry::agentBase() — see that method for the literal it returns)
     * because agent overlays were previously lazy-mounted only from
     * TerminalService::startTerminal — the Unraid host terminal never
     * triggered a mount, so the agent appeared "gone" until the user
     * opened a webterm.
     *
     * Idempotent — ensureAgentMounted short-circuits on healthy mounts via
     * its fast-path check, so calling on every boot is cheap.
     *
     * Returns ['mounted' => [...ids...], 'failed' => [...ids...]].
     */
    public static function mountAllInstalledAgents(): array {
        $mounted = [];
        $failed = [];
        $registry = [];
        try {
            $registry = AgentRegistry::getRegistry();
        } catch (\Throwable $e) {
            LogService::log("mountAllInstalledAgents: registry load failed: " . $e->getMessage(), LogService::LOG_WARN, "StorageMountService");
            return ['mounted' => [], 'failed' => []];
        }
        foreach ($registry as $id => $agent) {
            if ($id === 'terminal') continue;
            if (empty($agent['is_installed'])) continue;
            try {
                if (self::ensureAgentMounted($id)) {
                    $mounted[] = $id;
                } else {
                    $failed[] = $id;
                }
            } catch (\Throwable $e) {
                $failed[] = $id;
                LogService::log("mountAllInstalledAgents: $id failed: " . $e->getMessage(), LogService::LOG_WARN, "StorageMountService");
            }
        }
        LogService::log("Boot agent-mount sweep (Bug #1065): mounted=" . count($mounted) . " [" . implode(",", $mounted) . "] failed=" . count($failed) . " [" . implode(",", $failed) . "]", LogService::LOG_INFO, "StorageMountService");
        return ['mounted' => $mounted, 'failed' => $failed];
    }

    // L5 (WP#1333): optional by-ref $exit surfaces the op_mount exit code (0 ok /
    // 2 deferred-busy-but-usable / else fail) so FileStorage::ensureReady can report
    // the 'deferred' state. Default-valued, so existing bool-context callers are
    // unaffected.
    public static function ensureAgentMounted($agentId, int &$exit = 0) {
        $exit = 1;
        require_once __DIR__ . '/FileStorage.php';
        if (FileStorage::isMigrationInProgress() || self::pathMoveActive()) return false;

        $mnt = AgentRegistry::agentPath($agentId);
        if (self::agentMountBlockedByBackendMigration()) {
            // #880: an engine change of the agents kind blocks only a NEW agent mount. A mounted, healthy agent keeps working.
            if (self::isMounted($mnt) && self::isAgentMountHealthy($agentId)) { $exit = 0; return true; }
            return false;
        }

        if (self::isMounted($mnt)) {
            if (self::isAgentMountHealthy($agentId)) {
                // 2026-09-24 (SIDE_BY_SIDE_AGENT_INSTALLS.md "plain-directory
                // activation"): a plain-directory agent's bind can be healthy AND
                // show the previous version — an upgrade moved the stable name to a
                // new generation, but this mount still binds the old directory.
                // Route it through storagectl: _pt_mount rebinds it when nothing
                // holds it, and keeps it (exit 2, usable) while a session does.
                // #317: an agent still on the old one-mount layout is converted to the
                // side-by-side layout at the first launch nothing holds it (a busy
                // bind stays in place and is usable: storagectl exits 2).
                if (!self::passthroughBindStale($agentId) && !self::passthroughLayoutNeedsConversion($agentId)) { $exit = 0; return true; }
                LogService::log("Agent '$agentId': the plain-directory mount still shows the previous version (installed: " . (self::passthroughStableGeneration($agentId) ?? '?') . "). Rebinding it; a mount that a running session holds is kept.", LogService::LOG_INFO, "StorageMountService");
                return self::runAgentMount($agentId, $mnt, $exit);
            }
            // Forgejo #303: the binary is missing, but the storage engine holds
            // NOTHING for this agent (no layer, an empty writable layer, no usable
            // plain directory). A teardown and remount can only assemble the same
            // empty stack again, and it re-binds the same writable layer (the
            // kernel logged "upperdir is in-use" on each such remount). Keep the
            // mount and stop. The workspace shell then prints its existing
            // "reinstall via the Store card" message, and the Store card shows
            // Install (AgentRegistry::healPhantomInstallRecord).
            if (self::agentRemountCannotHelp($agentId)) {
                LogService::log("Agent '$agentId' binary is missing and storage holds no content for it (no layer, empty writable layer, no usable plain directory). Remount skipped: it cannot restore the binary. Reinstall the agent from its Store card.", LogService::LOG_WARN, "StorageMountService");
                $exit = 0;
                return true;
            }
            // F5 (WP#1328): the THIRD copy-up-poison site WP#1309 missed (homes were
            // fixed at the ensureHomeMounted comment below). A PHP `umount -l` of a
            // stale/phantom agent overlay (agent uppers ARE writable) followed by an
            // op_mount rebind on the SAME upper double-binds it → copy-up poison
            // (new-file create → ENOENT). REMOVED: op_mount's busy-arbiter adjudicates
            // by construction (idle phantom → real umount + rebuild; busy overlay →
            // exit 2 kept live & usable; busy phantom → exit 1 surfaced). Never lazy-
            // detach-then-rebind in PHP.
            LogService::log("Stale agent mount detected for '$agentId' (binary missing under healthy-looking overlay). Routing teardown through op_mount's busy-arbiter (no PHP lazy detach).", LogService::LOG_WARN, "StorageMountService");
            // fall through to op_mount below — the arbiter handles the stale mount.
        }

        return self::runAgentMount($agentId, $mnt, $exit);
    }

    /**
     * The storagectl `mount` half of ensureAgentMounted: dispatch op_mount (or the
     * plain-directory _pt_mount) and map its exit code. Split out 2026-09-24 so
     * the stale plain-directory bind can take the same path.
     */
    private static function runAgentMount(string $agentId, string $mnt, int &$exit): bool {
        $exit = 1;
        // #910: the host goes down: mount nothing, whatever the storage class.
        if (self::refuseWhileHostShutsDown("the agent mount of $agentId")) {
            if (self::isMounted($mnt) && self::isAgentMountHealthy($agentId)) { $exit = 0; return true; }
            return false;
        }
        // Issue #761: while the array stops, storagectl refuses this mount. Return before
        // it starts, so a polling page does not retry and log every refusal to flash.
        // A mount that is already healthy stays usable; only a new mount waits.
        if (self::storageBlockedByArrayStop()) {
            if (self::isMounted($mnt) && self::isAgentMountHealthy($agentId)) { $exit = 0; return true; }
            return false;
        }
        $persistPath = StoragePathResolver::agentPersistPath();

        if (!self::isPathAvailable($persistPath)) {
            if (!self::storageDownWithArray($persistPath)) {
                LogService::log("Agent mount skipped: storage path $persistPath is not accessible.", LogService::LOG_WARN, "StorageMountService");
            }
            return false;
        }

        LogService::log("Mounting Agent Stack: $agentId", LogService::LOG_INFO, "StorageMountService");

        // Phase 5: route through the storagectl dispatcher (op_mount) instead of
        // the mount_stack.sh shim. Exit code is unchanged (0 ok / non-0 fail).
        // R-06: execStoragectlMount prepends TraceContext::shellPrefix()
        // (AICLI_TRACE_ID=<id>, validated [a-z0-9]{4,16} at setId) — joins this
        // exec's shell log lines to the originating AJAX request.
        $args = "--type agent --id " . escapeshellarg($agentId) . " --persist " . escapeshellarg($persistPath);

        // WP #1309: exit 2 = deferred-busy (the live overlay is kept) → usable.
        // S-02 (#1352): that contract assumes a LIVE overlay was kept (mount_busy).
        // A target_not_mounted defer (UD device / pool not yet mounted) exits 2
        // BEFORE any overlay exists — verify the mount is actually present before
        // treating the defer as usable.
        // 2026-09-25: a TRANSIENT deferral with no overlay (bake_lock_held) is
        // retried within a bounded budget instead of failing at once.
        $r = self::runMountWithTransientRetry(
            static function (int $wait) use ($args): array { return self::execStoragectlMount($args, $wait); },
            static function () use ($mnt): bool { return self::isMounted($mnt); },
            "agent $agentId"
        );
        $res = $r['res'];
        $out = $r['out'];
        $exit = (int)$res;
        $usable = $r['usable'];
        if (!$usable && (int)$res === 2) {
            LogService::log("Agent mount for $agentId deferred with NO live overlay (" . ($r['defer_reason'] ?? 'no reason') . ") — treating as unavailable.", LogService::LOG_WARN, "StorageMountService");
        }
        if (!$usable) {
            LogService::log("Mount script FAILED for agent $agentId: " . implode("\n", $out), LogService::LOG_ERROR, "StorageMountService");
        }

        return $usable;
    }

    /**
     * The generation a plain-directory agent's stable name points at
     * (persistence/passthrough/agents/<id> -> .versions/<id>/<generation>), or
     * null when the agent is not a versioned plain directory.
     */
    public static function passthroughStableGeneration(string $agentId, ?string $persistPath = null): ?string {
        if (!preg_match('/^[a-z0-9][a-z0-9._-]{0,63}$/D', $agentId)) return null;
        $persistPath = $persistPath ?? StoragePathResolver::agentPersistPath();
        $stable = rtrim($persistPath, '/') . "/passthrough/agents/$agentId";
        if (!is_link($stable)) return null;
        $target = (string)@readlink($stable);
        return $target === '' ? null : basename($target);
    }

    /**
     * 2026-09-24 (docs/specs/SIDE_BY_SIDE_AGENT_INSTALLS.md "plain-directory
     * activation"): true when the plain-directory agent's mount shows a different
     * directory than the one its stable name points at: an upgrade promoted a new
     * generation, but the bind at agents/<id> still shows the previous one.
     *
     * Evidence (.4, 2026-09-24): grok-build 1.0.13 -> 1.0.41 and kimi-code
     * 0.42.0 -> 2.1.0 promoted a new generation, versions.json recorded the new
     * version, and every new workspace kept running the old binary until a
     * remount, because the healthy-mount fast path never looked at the bind.
     *
     * Compares device + inode, the same test storagectl _pt_mount uses. Pure
     * stat: it does not check that $mountPoint IS mounted (callers do).
     */
    public static function passthroughBindStale(string $agentId, ?string $persistPath = null, ?string $mountPoint = null): bool {
        if (self::passthroughStableGeneration($agentId, $persistPath) === null) return false;
        $persistPath = $persistPath ?? StoragePathResolver::agentPersistPath();
        $stable = rtrim($persistPath, '/') . "/passthrough/agents/$agentId";
        $mnt = $mountPoint ?? AgentRegistry::agentPath($agentId);
        if (is_link($mnt)) {
            // #317: the side-by-side layout. agents/<id> is a symlink to
            // .versions/<id>/<gen>. It is stale when it names a plain-directory
            // generation that is not the active one. A layered (overlay)
            // generation name has no plain-directory twin: never stale here.
            $linkGen = self::versionLinkGeneration($agentId, (string)@readlink($mnt));
            if ($linkGen === null) return false;
            $persistVersions = rtrim($persistPath, '/') . "/passthrough/agents/.versions/$agentId";
            if (!is_dir("$persistVersions/$linkGen")) return false;
            return $linkGen !== self::passthroughStableGeneration($agentId, $persistPath);
        }
        $want = @stat($stable);                   // follows the symlink
        $have = @stat($mnt);
        if ($want === false || $have === false) return false;
        return !($want['dev'] === $have['dev'] && $want['ino'] === $have['ino']);
    }

    /** The <gen> of a ".versions/<id>/<gen>" link target, or null. */
    private static function versionLinkGeneration(string $agentId, string $target): ?string {
        $prefix = ".versions/$agentId/";
        if (strncmp($target, $prefix, strlen($prefix)) !== 0) return null;
        $gen = substr($target, strlen($prefix));
        return ($gen === '' || strpos($gen, '/') !== false || $gen[0] === '.') ? null : $gen;
    }

    /**
     * #317 (docs/specs/SIDE_BY_SIDE_AGENT_INSTALLS.md "2026-09-24 (#317, #318)"):
     * true when a versioned plain-directory agent is still on the old layout,
     * where agents/<id> is a real directory with ONE bind. On that layout a
     * session holding the bind keeps every new workspace on its version too.
     * storagectl mount converts it (one bind per version, agents/<id> a
     * symlink) when nothing holds the bind. Pure stat/readlink.
     */
    public static function passthroughLayoutNeedsConversion(string $agentId, ?string $persistPath = null, ?string $mountPoint = null): bool {
        if (self::passthroughStableGeneration($agentId, $persistPath) === null) return false;
        try {
            $mnt = $mountPoint ?? AgentRegistry::agentPath($agentId);
        } catch (\InvalidArgumentException $e) {
            return false;
        }
        return !is_link($mnt) && is_dir($mnt);
    }

    /**
     * True while a plain-directory agent has a promoted generation that its live
     * mount does not show yet: the activation is still to do. False when the
     * agent is not mounted (the next mount binds the new generation anyway).
     */
    public static function passthroughActivationPending(string $agentId): bool {
        try {
            $mnt = AgentRegistry::agentPath($agentId);
        } catch (\InvalidArgumentException $e) {
            return false;
        }
        return self::isMounted($mnt) && self::passthroughBindStale($agentId);
    }

    /**
     * Ensures the user home storage is mounted.
     *
     * Mirrors the agent-mount health-check pattern: verifies the path is
     * genuinely an overlay mount (not a phantom proc entry), and serializes
     * concurrent callers with a per-user flock so two simultaneous PHP
     * requests cannot both invoke mount_stack.sh.
     */
    // L5 (WP#1333): optional by-ref $exit (see ensureAgentMounted) surfaces the
    // op_mount exit code so ensureReady can report the 'deferred' state.
    public static function ensureHomeMounted($user, int &$exit = 0) {
        // NOTEBOOK_HANG_OBSERVABILITY R6: time every exit; path = fast|lock|mount.
        $t0 = PerfTrace::start();
        $path = 'fast';
        try {
            return self::ensureHomeMountedTraced($user, $exit, $path);
        } finally {
            PerfTrace::point('storage.ensure_ready', $t0, 200, "user=$user path=$path");
        }
    }

    /** Seconds ensureHomeMounted waits for the per-user mount lock before it goes on without it. */
    public const HOME_MOUNT_LOCK_WAIT_S = 10.0;

    /**
     * The lock wait in seconds. AICLI_HOME_MOUNT_LOCK_WAIT_S is a test-only override
     * (a test must not wait the full ten seconds); production never sets it.
     */
    private static function homeMountLockWaitS(): float {
        $e = getenv('AICLI_HOME_MOUNT_LOCK_WAIT_S');
        if ($e !== false && $e !== '' && is_numeric($e) && (float)$e >= 0.0) return (float)$e;
        return self::HOME_MOUNT_LOCK_WAIT_S;
    }

    /** The body of ensureHomeMounted. Sets $path to the route taken (fast, lock or mount). */
    private static function ensureHomeMountedTraced($user, int &$exit, string &$path) {
        $exit = 1;
        if (self::deferForPathMoveIfActive($user, $exit)) return false;

        $workDir = UtilityService::getWorkDir($user);
        $mnt = "$workDir/home";
        // #880: an engine change of the homes kind blocks only a NEW home mount. A home that is already mounted and
        // healthy stays available: it must never look unavailable (state would go to state_unmounted) because a job is queued.
        if (self::homeMountBlockedByBackendMigration()) {
            if (self::isMounted($mnt) && self::isHomeMountHealthy($user) && !self::hasHomeWriteFault($user)) { $exit = 0; return true; }
            return false;
        }

        // Bug #1054 self-heal: when the OverlayFS upperdir has the wrong
        // owner (mounted by an older plugin version, or pre-upgrade state),
        // OverlayFS caches the upper's metadata at mount time -- chowning
        // the underlying upper does NOT propagate to the merged view, so
        // writes from the agent user keep failing with EACCES even though
        // the underlying inode now shows the correct owner. The helper
        // chowns the upper + work (covers root-owned subdirs from copy_up,
        // e.g. .aicli/ written by PHP-as-root) and FORCES an unmount when
        // a wrong-owner upper is detected, so the mount step below rebuilds
        // the kernel overlay state with mount_stack.sh's OWNER chown intact.
        $forcedUnmount = self::ensureHomeUpperOwnership($user, $mnt);

        // Emergency mode: home is a symlink to the temp RAM dir — treat as mounted
        if (is_link($mnt) && self::isEmergencyMode()) { $exit = 0; return true; }

        // A state write may have observed ESTALE while this mount still looked
        // healthy in /proc. Do not keep such an overlay on the fast path: route
        // it through op_mount's busy arbiter. Busy homes are deliberately kept
        // live (no unsafe remount); the next idle request repairs them.
        $writeFault = self::hasHomeWriteFault($user);
        if (!$forcedUnmount && self::isMounted($mnt) && self::isHomeMountHealthy($user) && !$writeFault) { $exit = 0; return true; }
        if ($writeFault) {
            LogService::log("Home $user has a queued write-fault repair; requesting a safe overlay refresh.", LogService::LOG_WARN, "StorageMountService");
        }

        // #910: the host goes down: mount nothing, whatever the storage class. The healthy
        // fast path above already returned.
        if (self::refuseWhileHostShutsDown("the home mount of $user")) {
            if (self::isMounted($mnt) && self::isHomeMountHealthy($user)) { $exit = 0; return true; }
            return false;
        }

        // Issue #761: while the array stops, storagectl refuses this mount. Return before
        // it starts, so a polling page does not retry and log every refusal to flash.
        // The healthy fast path above already returned; a home that is mounted but needs
        // a repair stays usable, and the repair waits for the next idle request.
        if (self::storageBlockedByArrayStop()) {
            if (self::isMounted($mnt) && self::isHomeMountHealthy($user)) { $exit = 0; return true; }
            return false;
        }

        // Serialize concurrent mounts for the same user with an advisory lock.
        // Losers block until the winner finishes, then re-check before mounting.
        $safeUser = preg_replace('/[^a-zA-Z0-9_.-]/', '_', $user) ?: 'unknown';
        // The state root is /tmp/unraid-aicliagents unless a test redirects it (AICLI_STATE_ROOT).
        $lockFile = rtrim(SecretPaths::stateRoot(), '/') . "/home_mount_{$safeUser}.lock";
        $path = 'lock';
        $lock = @fopen($lockFile, 'c');
        if ($lock !== false) {
            // Bounded wait: a wedged winner must NOT block this PHP-FPM worker
            // forever. FPM runs with max_execution_time=0, so AICliAjax's
            // set_time_limit() is a no-op and a bare blocking LOCK_EX could hang the
            // request permanently and starve the worker pool (a stuck mount then
            // makes unrelated requests — e.g. a workspace export — hang too). Poll
            // LOCK_NB up to ~10s; on timeout proceed anyway: the actual mount
            // (storagectl op_mount) holds its OWN mount-op lock so we never
            // double-mount, and the isMounted re-check below short-circuits when the
            // winner already finished.
            $lockWaitS = self::homeMountLockWaitS();
            $lockDeadline = microtime(true) + $lockWaitS;
            while (!flock($lock, LOCK_EX | LOCK_NB)) {
                if (microtime(true) >= $lockDeadline) {
                    LogService::log("Home mount lock wait timed out for $safeUser after {$lockWaitS}s — proceeding (winner may be wedged); op_mount lock still serializes.", LogService::LOG_WARN, "StorageMountService");
                    PerfTrace::record('storage.mount_lock_timeout', (int)round($lockWaitS * 1000), "user=$safeUser");
                    break;
                }
                usleep(100000); // 100ms
            }
            if (self::deferForPathMoveIfActive($user, $exit)) {
                self::releaseHomeMountLock($lock);
                return false;
            }
            if (self::homeMountBlockedByBackendMigration()) {
                $keep = self::isMounted($mnt) && self::isHomeMountHealthy($user) && !self::hasHomeWriteFault($user);
                self::releaseHomeMountLock($lock);
                if ($keep) { $exit = 0; return true; }
                return false;
            }
            if (!$writeFault && self::isMounted($mnt) && self::isHomeMountHealthy($user)) {
                self::releaseHomeMountLock($lock);
                $exit = 0;
                return true;
            }
        }

        // The migration marker can appear after this request's first check while
        // it waits for the per-user lock. Refuse before the mount command starts.
        if (self::deferForPathMoveIfActive($user, $exit)) {
            self::releaseHomeMountLock($lock);
            return false;
        }
        if (self::homeMountBlockedByBackendMigration()) {
            $keep = self::isMounted($mnt) && self::isHomeMountHealthy($user) && !self::hasHomeWriteFault($user);
            self::releaseHomeMountLock($lock);
            if ($keep) { $exit = 0; return true; }
            return false;
        }

        $persistPath = StoragePathResolver::homePersistPath($user);

        if (!self::isPathAvailable($persistPath)) {
            if (!self::storageDownWithArray($persistPath)) {
                LogService::log("Home mount skipped: storage path $persistPath is not accessible.", LogService::LOG_WARN, "StorageMountService");
            }
            self::releaseHomeMountLock($lock);
            return false;
        }
        $path = 'mount';

        // WP #1309: the second copy-up-poison site (a PHP `umount -l` of a
        // phantom home mount, immediately followed by an op_mount rebind) is
        // REMOVED. op_mount's busy-arbiter now handles a phantom safely by
        // construction: an idle phantom is sync-umounted and rebuilt; a busy
        // phantom (a non-overlay mount that won't release) surfaces as exit 1
        // rather than an unsafe lazy-remount. Lazy-umount-then-rebind on the
        // same upper is exactly what poisons copy-up, so PHP must never do it.

        LogService::log("Mounting Home Stack for $user", LogService::LOG_INFO, "StorageMountService");

        // Phase 5: route through the storagectl dispatcher (op_mount) instead of
        // the mount_stack.sh shim. Exit code unchanged.
        // Bug #1054: pass $user as --owner so op_mount chowns the OverlayFS
        // upperdir to the agent user -- otherwise the home overlay mounts but is
        // effectively read-only for non-root agents.
        // R-06: trace env prefix (see ensureAgentMounted).
        $args = "--type home --id " . escapeshellarg($user) . " --persist " . escapeshellarg($persistPath) . " --owner " . escapeshellarg($user);
        $r = self::runMountWithTransientRetry(
            static function (int $wait) use ($args): array { return self::execStoragectlMount($args, $wait); },
            static function () use ($mnt): bool { return self::isMounted($mnt); },
            "home $user"
        );
        $res = $r['res'];
        $out = $r['out'];

        // WP #1309: exit 2 = deferred-busy. op_mount kept the LIVE overlay (the
        // upper holds all data; only the lower refresh waits for idle) — that is
        // a usable, writable home, NOT a failure. Treat it as success so the
        // user never sees a spurious "Mount script FAILED" for a working mount.
        // S-02 (#1352): that contract assumes a LIVE overlay was kept. A
        // target_not_mounted defer (UD device / pool not yet mounted) exits 2
        // BEFORE any overlay exists — verify the mount is actually present
        // before treating the defer as usable, or a workspace would open over
        // an unmounted (tmpfs) home dir.
        $exit = (int)$res;
        $usable = self::mountResultIsUsable((int)$res);
        $deferReason = ((int)$res === 2) ? self::mountDeferReason($out) : null;
        if ($usable && (int)$res === 2 && !self::isMounted($mnt)) {
            $usable = false;
            LogService::log("Home mount for $user deferred with NO live overlay (target not mounted yet?) — treating as unavailable.", LogService::LOG_WARN, "StorageMountService");
        }
        if (!$usable) {
            if ((int)$res === 2 && $deferReason === 'storage_move_active') {
                LogService::log("Home mount for $user is deferred while a storage move owns the path; it will retry.", LogService::LOG_INFO, "StorageMountService");
            } else {
                LogService::log("Mount script FAILED for home $user: " . implode("\n", $out), LogService::LOG_ERROR, "StorageMountService");
            }
        } elseif ((int)$res === 2) {
            LogService::log("Home mount for $user deferred (busy) — live mount kept; lower refresh deferred to idle.", LogService::LOG_INFO, "StorageMountService");
        } elseif ($writeFault) {
            self::clearHomeWriteFault($user);
            LogService::log("Home $user write-fault repair completed after a safe overlay refresh.", LogService::LOG_INFO, "StorageMountService");
        }

        self::releaseHomeMountLock($lock);
        return $usable;
    }

    /**
     * Bug #1054: detect an OverlayFS home upperdir whose owner does NOT
     * match the agent user, chown it recursively (covers root-owned subdirs
     * like .aicli/ that PHP-as-root copy_up'd into the upper), and FORCE
     * an unmount so the next mount step rebuilds the kernel overlay state
     * via mount_stack.sh -- which then applies the OWNER chown at the
     * correct moment for OverlayFS to honour the new owner on the merged
     * view. Chowning alone is insufficient because OverlayFS caches upper
     * metadata at mount time and ignores subsequent owner changes.
     *
     * Returns true if an unmount was forced (caller must skip the fast-path
     * mount check and let the mount step below rebuild). Returns false when
     * no action was needed (correct owner already, or user is root).
     */
    private static function ensureHomeUpperOwnership(string $user, string $mnt): bool {
        if ($user === '' || $user === 'root') return false;
        if (!function_exists('posix_getpwnam')) return false;
        $pw = @posix_getpwnam($user);
        if (!is_array($pw)) return false;
        $upper = self::resolveHomeUpperPath($user);
        if ($upper === null || !is_dir($upper)) return false;
        $stat = @stat($upper);
        if (!is_array($stat) || (int)$stat['uid'] === (int)$pw['uid']) return false;

        LogService::log("Home upper for $user owned by uid={$stat['uid']} (expected {$pw['uid']}) -- chowning + forcing unmount per Bug #1054; mount_stack.sh will rebuild with correct owner", LogService::LOG_INFO, "StorageMountService");
        // nosemgrep: php.lang.security.exec-use.exec-use
        @shell_exec("chown -R " . escapeshellarg($user) . " " . escapeshellarg($upper));
        $work = preg_replace('#/upper$#', '/work', $upper);
        if (is_string($work) && is_dir($work)) {
            // nosemgrep: php.lang.security.exec-use.exec-use
            @shell_exec("chown -R " . escapeshellarg($user) . " " . escapeshellarg($work));
        }

        // #512: a real unmount only. A busy home stays mounted; the next idle
        // remount rebuilds it with the right owner.
        self::unmountReal($mnt);
        return true;
    }

    /**
     * Resolves the OverlayFS upperdir path for a home overlay. #372: the live
     * mount wins (its own upperdir); when not mounted, the policy mode from
     * bash entity_upper_mode, or the other-mode upper when only that one holds
     * data — the same rules as bash common.sh _entity_paths_live. The optional
     * arguments are test seams (mount table, persist path, mode, zram base).
     * Public: StorageMetricsService reads this to find the REAL upper to
     * measure for dirty-RAM reporting (Forgejo #232) — it previously
     * hardcoded the ZRAM path unconditionally and silently read 0 for any
     * home whose persist path resolves to the disk-upper branch here.
     */
    public static function resolveHomeUpperPath(
        string $user,
        ?string $mounts = null,
        ?string $persistPath = null,
        ?string $policyMode = null,
        ?string $zramBase = null
    ): ?string {
        // #372 (docs/specs/HOME_STORAGE_LIFECYCLE.md "2026-09-30 — the live mount
        // wins"): the SAME three rules as bash common.sh _entity_paths_live.
        // 1. Mounted: the kernel's own upperdir, whatever the policy says now.
        //    The old code recalculated the mode and, after a policy change, named
        //    an empty upper while the real changes sat in the live one.
        $mnt = rtrim(UtilityService::getWorkDir($user) . '/home', '/');
        $zramBase ??= StoragePathResolver::zramBase();
        if ($mounts === null) {
            $mounts = is_readable('/proc/mounts') ? (string)@file_get_contents('/proc/mounts') : '';
        }
        $live = self::overlayOptionAt($mounts, $mnt, 'upperdir');
        if ($live !== null) return $live;

        $persistPath = $persistPath ?? StoragePathResolver::homePersistPath($user);
        if (empty($persistPath)) return null;
        $safeUser = preg_replace('/[^a-zA-Z0-9_.-]/', '_', $user) ?: 'unknown';
        // 2. Not mounted: the mode a NEW mount gets — policy, then the device test —
        //    decided by bash entity_upper_mode (FileStorage::upperModeForPath).
        if ($policyMode !== 'zram' && $policyMode !== 'disk') {
            require_once __DIR__ . '/FileStorage.php';
            $policyMode = FileStorage::upperModeForPath($persistPath, 'home');
        }
        $otherMode = ($policyMode === 'zram') ? 'disk' : 'zram';
        $policyUpper = self::homeUpperForMode($safeUser, $persistPath, $policyMode, $zramBase);
        $otherUpper  = self::homeUpperForMode($safeUser, $persistPath, $otherMode, $zramBase);
        // 3. The policy upper holds no data and the other-mode upper does: that is
        //    where the changes are (op_mount adopts it on the next mount).
        if (!self::upperHoldsData($policyUpper) && self::upperHoldsData($otherUpper)) {
            return $otherUpper;
        }
        return $policyUpper;
    }

    /** #372: the home upper path for one mode — mirrors bash _entity_upper_for_mode. */
    public static function homeUpperForMode(string $safeUser, string $persistPath, string $mode, ?string $zramBase = null): string {
        $zramBase ??= StoragePathResolver::zramBase();
        if ($mode === 'zram') {
            return rtrim($zramBase, '/') . "/homes/$safeUser/upper";
        }
        return rtrim($persistPath, '/') . "/_upper/homes/$safeUser";
    }

    /**
     * #372: the value of one option (upperdir, workdir) of the overlay mounted at
     * exactly $target in a /proc/mounts-style table; the last row wins (the top
     * of a stack). Null when no overlay is mounted there. Mirrors bash
     * common.sh _overlay_opt_at.
     */
    public static function overlayOptionAt(string $mounts, string $target, string $option): ?string {
        $found = null;
        foreach (preg_split('/\r?\n/', $mounts) ?: [] as $line) {
            $fields = preg_split('/\s+/', trim($line));
            if (!isset($fields[3]) || $fields[2] !== 'overlay') continue;
            if (self::decodeMountField($fields[1]) !== $target) continue;
            $value = null;
            foreach (explode(',', $fields[3]) as $opt) {
                if (strpos($opt, $option . '=') === 0) $value = self::decodeMountField(substr($opt, strlen($option) + 1));
            }
            $found = ($value !== null && $value !== '') ? $value : null;
        }
        return $found;
    }

    /**
     * #372: true when $dir holds any entry that is not a directory (a file, a
     * symlink, a whiteout). Mirrors bash common.sh _upper_holds_data. An
     * unreadable tree counts as holding data (fail safe).
     */
    public static function upperHoldsData(string $dir): bool {
        if (!is_dir($dir)) return false;
        try {
            $it = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::SELF_FIRST
            );
            foreach ($it as $entry) {
                /** @var \SplFileInfo $entry */
                if ($entry->isLink() || !$entry->isDir()) return true;
            }
        } catch (\Throwable $e) {
            return true;
        }
        return false;
    }

    /**
     * Verifies the home overlay mount is genuinely an OverlayFS, not a phantom
     * proc entry. A healthy home mount reads "overlay <mnt> overlay ..." in /proc/mounts.
     */
    public static function isHomeMountHealthy(
        string $user,
        ?string $mountsText = null,
        ?string $mountPath = null,
        ?string $persistPath = null
    ): bool {
        $mnt = rtrim($mountPath ?? (UtilityService::getWorkDir($user) . "/home"), '/');
        $mounts = $mountsText ?? self::$mountTableForTests ?? (file_exists('/proc/mounts') ? (string)file_get_contents('/proc/mounts') : '');
        if (self::overlayMountedAt($mounts, $mnt)) {
            return true;
        }
        // #506: a home in plain folders (passthrough, #496) is a bind mount of
        // <persist>/passthrough/homes/<user>, not an overlay. Only overlays counted, so
        // the page re-ran the home mount twice a second and never loaded (prod02,
        // 2026-10-14, the first home ever converted).
        $persist = rtrim($persistPath ?? StoragePathResolver::homePersistPath($user), '/');
        return $persist !== '' && self::isPlainHomeBound($mnt, $persist . '/passthrough/homes/' . $user);
    }

    /**
     * #506: true when $mnt shows the plain-folder home $ptDir — a bind mount, so both
     * paths report the same device and inode. Pure apart from stat (testable).
     */
    public static function isPlainHomeBound(string $mnt, string $ptDir): bool {
        if (!is_dir($ptDir) || !is_dir($mnt)) return false;
        clearstatcache(true, $mnt);
        clearstatcache(true, $ptDir);
        $a = @stat($mnt);
        $b = @stat($ptDir);
        return is_array($a) && is_array($b) && $a['dev'] === $b['dev'] && $a['ino'] === $b['ino'];
    }

    /** Stable per-home marker path; public for diagnostics and unit coverage. */
    public static function homeWriteFaultMarkerPath(string $user): string {
        $safeUser = preg_replace('/[^a-zA-Z0-9_.-]/', '_', $user) ?: 'unknown';
        return SecretPaths::stateRoot() . "/home_write_fault_{$safeUser}.json";
    }

    public static function hasHomeWriteFault(string $user): bool {
        return is_file(self::homeWriteFaultMarkerPath($user));
    }

    /**
     * Queue (do not perform) a repair after a confirmed OverlayFS write fault.
     * Mounting code consumes this marker through its existing busy-safe arbiter.
     */
    public static function markHomeWriteFault(string $user, array $failure = []): void {
        $marker = self::homeWriteFaultMarkerPath($user);
        @mkdir(dirname($marker), 0755, true);
        $payload = json_encode(['user' => $user, 'at' => gmdate('c'), 'failure' => $failure]);
        if (@file_put_contents($marker, $payload === false ? '{}' : $payload, LOCK_EX) === false) {
            LogService::log("Could not queue home write-fault repair for $user.", LogService::LOG_ERROR, "StorageMountService");
            return;
        }
        LogService::log("Queued safe home write-fault repair for $user.", LogService::LOG_WARN, "StorageMountService");
    }

    private static function clearHomeWriteFault(string $user): void {
        @unlink(self::homeWriteFaultMarkerPath($user));
    }

    /**
     * Unmounts a path with a real unmount only (see unmountReal). False when the
     * path is still busy and stays mounted.
     */
    public static function unmount($path) {
        if (empty($path)) return false;
        LogService::log("Unmounting $path...", LogService::LOG_DEBUG, "StorageMountService");
        return self::unmountReal((string)$path);
    }

    /**
     * #512: a REAL umount only, tried $tries times, 0.5 s apart. Never
     * `umount -l`: a lazy unmount returns success while the kernel still holds
     * the mount, so its loop device keeps a deleted layer's space on the flash
     * until a reboot. True when the path is no longer mounted; false when it is
     * still busy, in which case it stays mounted and the caller must not delete
     * anything under it.
     */
    public static function unmountReal(string $path, int $tries = 3, ?callable $umount = null, ?callable $isMounted = null, ?callable $pause = null): bool {
        // $umount (fn(string):int exit code), $isMounted (fn(string):bool) and $pause
        // (fn(int microseconds)) are test seams; production runs the real umount, reads
        // /proc/mounts and sleeps 0.5 s.
        $umount = $umount ?? static function (string $p): int {
            $out = [];
            // nosemgrep: php.lang.security.exec-use.exec-use
            exec("umount " . escapeshellarg($p) . " 2>/dev/null", $out, $rc);
            return (int)$rc;
        };
        $isMounted = $isMounted ?? static function (string $p): bool { return self::isMounted($p); };
        $pause = $pause ?? static function (int $us): void { usleep($us); };
        $path = rtrim($path, '/');
        if ($path === '') return true;
        // The first probe is kept in a variable: PHPStan treats an identical later call as the same
        // value and flags the re-check below as always false. Both probes still run, as before.
        $wasMounted = $isMounted($path);
        if (!$wasMounted) return true;
        $tries = max(1, $tries);
        for ($i = 1; $i <= $tries; $i++) {
            $rc = $umount($path);
            if ($rc === 0 || !$isMounted($path)) return true;
            if ($i < $tries) $pause(500000);
        }
        LogService::log("Kept busy mount $path: a real unmount failed $tries times (never lazy-unmounted, #512).", LogService::LOG_WARN, "StorageMountService");
        return false;
    }

    /**
     * Checks if a generic path is mounted.
     *
     * @phpstan-impure Live /proc/mounts probe — an umount between two calls changes it.
     */
    public static function isMounted($path) {
        if (empty($path)) return false;
        $path = rtrim($path, '/');
        // SIDE_BY_SIDE_AGENT_INSTALLS.md Phase 2 (2026-09-09): a caller may pass a
        // path that is now a symlink (agents/<id> once that agent is migrated to
        // the versioned layout) — /proc/mounts records the kernel's literal mount
        // target, which is the REAL directory a symlink points at, never the
        // symlink's own name. Resolve first so this stays a byte-identical no-op
        // for every existing non-symlink caller (home paths, a not-yet-migrated
        // agent — realpath() of a real directory returns itself) and starts
        // matching correctly for a migrated one. realpath() returns false for a
        // dangling/absent path — keep the original $path then, matching today's
        // "not mounted" outcome.
        $resolved = @realpath($path);
        if ($resolved !== false) {
            $path = $resolved;
        }
        $mounts = self::$mountTableForTests ?? (file_exists('/proc/mounts') ? file_get_contents('/proc/mounts') : '');
        // D-324: Exact path match to prevent matching /agents when checking /agents/gh-copilot.
        // R-128 (#662): the table's octal escapes (\040 for a space) are decoded first.
        return self::mountTableHasTarget((string)$mounts, $path);
    }

    /**
     * Verifies an agent's overlay mount actually exposes the registered binary.
     * Used by ensureAgentMounted() to detect "phantom mount" states where the
     * overlay is present but its SquashFS lowerdir has been unmounted — only
     * ZRAM upper-layer files are visible and the binary is missing.
     */
    public static function isAgentMountHealthy(string $agentId): bool {
        $registry = function_exists('getAICliAgentsRegistry') ? getAICliAgentsRegistry() : [];
        $bin = $registry[$agentId]['binary'] ?? '';
        $fallback = $registry[$agentId]['binary_fallback'] ?? '';
        if (empty($bin) && empty($fallback)) return true; // nothing to check
        if ($bin && is_file($bin)) return true;
        if ($fallback && is_file($fallback)) return true;
        return false;
    }

    /**
     * Forgejo #303: true when a remount of this agent cannot show a binary,
     * because the storage engine holds no content for it. Uses the same
     * predicate as the install-record heal (AgentRegistry::agentHasStoredContent),
     * so "not installed" and "do not remount" can never disagree. The stale-mount
     * repair still runs whenever content exists (the case it was built for: an
     * overlay that HAS lower layers but lost its view).
     */
    public static function agentRemountCannotHelp(string $agentId, ?string $persistPath = null, ?string $policy = null, ?string $zramBase = null): bool {
        $persistPath = $persistPath ?? StoragePathResolver::agentPersistPath();
        // Cannot trust what storage shows: keep the old behaviour (remount).
        if (!self::isPathAvailable($persistPath) || !AgentRegistry::persistRootMounted($persistPath)) return false;
        $policy = $policy ?? AgentRegistry::rawStorageBackendPolicy();
        return !AgentRegistry::agentHasStoredContent($agentId, $persistPath, $policy, $zramBase);
    }

    /**
     * Unconditionally remount the agent overlay via op_mount, bypassing the
     * isAgentMountHealthy fast-path. Used by forceAgentRefresh (R3 verify-live)
     * to swap a stale lowerdir for the newest baked layer after a deferred
     * refresh — ensureAgentMounted's healthy-mount short-circuit would silently
     * keep the old overlay, so a dedicated method is required.
     *
     * Delegates entirely to the existing storagectl op_mount dispatch so the
     * Epic #1310 facade rule stays green: storagectl is never called outside
     * FileStorage / StorageMountService.
     *
     * NOTE: a true return means the remount was DISPATCHED usably (exit 0 or
     * deferred exit 2), NOT a guarantee the new layer is now live — callers
     * must re-verify liveness after this call (install-bg.php does via
     * InstallerService::isAgentLayerLive).
     */
    public static function remountAgent(string $agentId): bool
    {
        $persistPath = StoragePathResolver::agentPersistPath();
        if (!self::isPathAvailable($persistPath)) {
            LogService::log("remountAgent($agentId): storage path $persistPath is not accessible.", LogService::LOG_WARN, "StorageMountService");
            return false;
        }
        $args = "--type agent --id " . escapeshellarg($agentId) . " --persist " . escapeshellarg($persistPath);
        $mnt = AgentRegistry::agentPath($agentId);
        $r = self::runMountWithTransientRetry(
            static function (int $wait) use ($args): array { return self::execStoragectlMount($args, $wait); },
            static function () use ($mnt): bool { return self::isMounted($mnt); },
            "agent $agentId"
        );
        $res = $r['res'];
        $out = $r['out'];
        $usable = $r['usable'];
        if (!$usable && (int)$res === 2) {
            LogService::log("Agent mount for $agentId deferred with NO live overlay (" . ($r['defer_reason'] ?? 'no reason') . ") — treating as unavailable.", LogService::LOG_WARN, "StorageMountService");
        }
        if (!$usable) {
            LogService::log("remountAgent($agentId): storagectl mount failed (exit $res): " . implode("\n", $out), LogService::LOG_ERROR, "StorageMountService");
        }
        return $usable;
    }

    // ---- Side-by-side install staging ---------------------------------------
    // docs/specs/SIDE_BY_SIDE_AGENT_INSTALLS.md Phase 3 (2026-09-15).
    //
    // Three calls, used in this order by InstallerService::installAgent:
    //   stageAgentInstall()  -> bind an install-only overlay, get its path
    //   bakeStagedInstall()  -> capture what the install wrote as a new layer
    //   unstageAgentInstall()-> tear the overlay (and its layer) down
    //
    // The last one is unconditional: the failure path calls it too, and calling
    // it with nothing staged is a clean no-op by design.

    /**
     * Bind an install-only overlay for this agent and return the path to write
     * into, or null when staging is unavailable.
     *
     * The mount stacks a fresh writable layer over the SAME read-only layers the
     * running version is serving from, so the install sees exactly what a normal
     * install would see and writes somewhere nothing is reading. A null return
     * is not an error the caller has to handle specially — it means "install the
     * old way", and installAgent treats it as such.
     */
    public static function stageAgentInstall(string $agentId, ?string $agentBase = null): ?string
    {
        // $agentBase is a test seam: the agents root a staging mount must lie under.
        self::$lastStageRefusal = '';
        self::$lastStageDetail = null;
        $persistPath = StoragePathResolver::agentPersistPath();
        if (!self::isPathAvailable($persistPath)) {
            LogService::log("stageAgentInstall($agentId): storage path $persistPath is not accessible.", LogService::LOG_WARN, "StorageMountService");
            return null;
        }
        $script = self::storagectlScript();
        $out = [];
        // nosemgrep: php.lang.security.exec-use.exec-use
        exec(TraceContext::shellPrefix() . "bash " . escapeshellarg($script)
            . " stage --type agent --id " . escapeshellarg($agentId)
            . " --persist " . escapeshellarg($persistPath) . " 2>/dev/null", $out, $res);
        if ((int)$res !== 0) {
            self::$lastStageRefusal = self::stageRefusalFromJson(implode("\n", $out));
            self::$lastStageDetail = self::stageRefusalDetailFromJson(implode("\n", $out));
            LogService::log("stageAgentInstall($agentId): staging failed (exit $res"
                . (self::$lastStageRefusal !== '' ? ', reason ' . self::$lastStageRefusal : '') . ')', LogService::LOG_WARN, "StorageMountService");
            return null;
        }
        $mount = self::stagedMountFromJson(implode("\n", $out), $agentBase);
        if ($mount === null || !is_dir($mount)) {
            LogService::log("stageAgentInstall($agentId): storagectl reported success but no usable staging mount.", LogService::LOG_WARN, "StorageMountService");
            return null;
        }
        LogService::log("Staged install for $agentId at $mount", LogService::LOG_INFO, "StorageMountService");
        return $mount;
    }

    /** Why the last stageAgentInstall() refused ('' = no refusal, or no reason given). */
    private static string $lastStageRefusal = '';

    public static function lastStageRefusal(): string
    {
        return self::$lastStageRefusal;
    }

    /** The figures of the last no_space refusal ({need_mb, free_mb, limit_pct}), or null (#1203). */
    private static ?array $lastStageDetail = null;

    public static function lastStageDetail(): ?array
    {
        return self::$lastStageDetail;
    }

    /**
     * The figures of a no_space refusal in a failed storagectl `stage` response (#1203): need_mb, free_mb and
     * limit_pct, all whole numbers. Null when the response has none. Pure.
     * @return array{need_mb:int,free_mb:int,limit_pct:int}|null
     */
    public static function stageRefusalDetailFromJson(string $json): ?array
    {
        $data = json_decode(trim($json), true);
        $p = is_array($data) ? ($data['payload'] ?? null) : null;
        if (!is_array($p)) return null;
        $out = [];
        foreach (['need_mb', 'free_mb', 'limit_pct'] as $k) {
            if (!isset($p[$k]) || !is_int($p[$k]) || $p[$k] < 0) return null;
            $out[$k] = $p[$k];
        }
        return $out;
    }

    /**
     * The defer reason of a failed storagectl `stage` response ('' when none).
     * 'no_space': the persist drive has no room for the new version — the
     * installer then fails the install instead of writing into the live tree.
     * Pure.
     */
    public static function stageRefusalFromJson(string $json): string
    {
        $data = json_decode(trim($json), true);
        if (!is_array($data)) return '';
        $r = $data['defer_reason'] ?? '';
        return (is_string($r) && preg_match('/^[a-z_]{1,40}$/D', $r)) ? $r : '';
    }

    /**
     * Pull the staging mount path out of a storagectl `stage` response.
     *
     * Pure (no I/O) so the contract between the two languages is unit-testable
     * rather than only observable on a live box. storagectl prints one JSON
     * object; anything else — an empty body, a shell error, a response without
     * the payload — must return null rather than a half-path the installer would
     * then write into.
     */
    public static function stagedMountFromJson(string $json, ?string $agentBase = null): ?string
    {
        $data = json_decode(trim($json), true);
        if (!is_array($data)) return null;
        if ((int)($data['exit'] ?? 1) !== 0) return null;
        $mount = $data['payload']['mount'] ?? null;
        if (!is_string($mount) || $mount === '') return null;
        // A staging mount is always under the agents root. Refusing anything else
        // keeps a malformed or hostile response from steering an install — and an
        // install writes hundreds of megabytes wherever it is pointed.
        $expected = ($agentBase ?? AgentRegistry::agentBase()) . '/.staging/';
        return strncmp($mount, $expected, strlen($expected)) === 0 ? $mount : null;
    }

    /**
     * Capture what the install wrote into the staging layer as a new agent layer.
     *
     * Returns the storagectl exit code: 0 captured, 2 captured but the follow-on
     * refresh deferred (both mean the bytes reached durable storage), anything
     * else a real failure.
     */
    public static function bakeStagedInstall(string $agentId): int
    {
        $persistPath = StoragePathResolver::agentPersistPath();
        $script = self::storagectlScript();
        $out = [];
        // nosemgrep: php.lang.security.exec-use.exec-use
        // #571: the bake can run for minutes. Keep the install's tray entry alive
        // (and show the percent) while the bake process lives.
        // #825: a person waits for this bake, so it uses the interactive CPU profile
        // (all threads but one, nice 10) instead of the background one (1 of 4 on prod01).
        [$res, $out] = ActivityService::runWatched(TraceContext::shellPrefix() . "AICLI_BATCH_PROFILE=interactive bash " . escapeshellarg($script)
            . " bake --type agent --id " . escapeshellarg($agentId)
            . " --persist " . escapeshellarg($persistPath)
            . " --staged 2>&1", "install_$agentId", 15, 'Baking SquashFS delta');
        if ((int)$res !== 0 && (int)$res !== 2) {
            LogService::log("bakeStagedInstall($agentId): failed (exit $res): " . implode("\n", $out), LogService::LOG_ERROR, "StorageMountService");
        }
        return (int)$res;
    }

    /**
     * Tear down the staging overlay. Safe to call when nothing is staged.
     *
     * $keepUpper leaves the writable layer on disk — used only between a failed
     * bake and a diagnostic, never on the success path, where the layer has
     * already been captured and is pure duplication on a flash device.
     */
    public static function unstageAgentInstall(string $agentId, bool $keepUpper = false): void
    {
        $persistPath = StoragePathResolver::agentPersistPath();
        $script = self::storagectlScript();
        $out = [];
        // nosemgrep: php.lang.security.exec-use.exec-use
        exec(TraceContext::shellPrefix() . "bash " . escapeshellarg($script)
            . " unstage --type agent --id " . escapeshellarg($agentId)
            . " --persist " . escapeshellarg($persistPath)
            . ($keepUpper ? " --keep-upper" : "") . " 2>&1", $out, $res);
        if ((int)$res !== 0) {
            LogService::log("unstageAgentInstall($agentId): exit $res: " . implode("\n", $out), LogService::LOG_WARN, "StorageMountService");
        }
    }

    /**
     * Commits changes from ZRAM to SquashFS.
     *
     * For $type === 'home': delta bake via commit_stack.sh + post-bake threshold
     * auto-consolidate (the historic behaviour — home is a delta-stack).
     *
     * For $type === 'agent' (WP #748 J, 2026-05-13): routes directly to
     * consolidate(), which bakes the merged mount view (the just-installed
     * package) as a single fresh `_consolidated_` layer, atomically replaces
     * the layer set, and remounts with a single lowerdir. One layer per agent,
     * no delta accumulation, no later consolidate. See
     * docs/specs/STORAGE_DURABILITY_SUPERVISOR.md §"Agent storage — single
     * layer, always persisted".
     *
     * Returns the exit code: 0=Success, 1=Fail, 2=Busy(Baked but RAM not cleared).
     */
    /**
     * Map an agent commit outcome to the commitChanges() exit code.
     * Pure decision (no I/O) so the #1304 data-safety contract is unit-testable:
     *   consolidated            -> 0  (success)
     *   not deferred (real fail)-> 1  (fatal)
     *   deferred + bake 0 or 2  -> 2  (non-fatal; data reached Flash)
     *   deferred + bake failed  -> 1  (fatal; data NOT on Flash)
     *   deferred + bake 2 with a NOT-saved reason (#357: bake_lock_held,
     *   sqlite_backup_deferred) -> 1 (fatal; no layer was written)
     */
    public static function mapAgentCommitResult(bool $consolidated, bool $deferred, int $bakeRc, ?string $bakeDeferReason = null): int {
        if ($consolidated) return 0;
        if (!$deferred)     return 1;          // genuine consolidation failure
        // storagectl bake exit 2 means the delta reached durable storage but the
        // busy live mount could not be refreshed/reclaimed yet. Both 0 and 2 are
        // therefore safe, non-fatal install outcomes — EXCEPT an exit 2 whose
        // reason says no layer was written (#357): then the data is NOT on Flash.
        require_once __DIR__ . '/FileStorage.php';
        return FileStorage::bakeResultSaved($bakeRc, $bakeDeferReason) ? 2 : 1;
    }

    // L5 (WP#1333): commitChanges() was DELETED — its persist consumer-policy (the
    // agent consolidate→delta-bake-fallback and the home bake + logging) moved into
    // the facade (FileStorage::persist), which now routes through the storagectl seam
    // directly (op_bake records the manifest under the lock — F6), collapsing the
    // persist verb to the same depth as release/status. consolidate() /
    // mapAgentCommitResult() / isPathAvailable() remain here as the helpers the facade
    // composes; the data-safety contract is still guarded (RegressionGuardsTest now
    // asserts the agent fallback in FileStorage::persist) + unit-tested
    // (AgentCommitResultTest::mapAgentCommitResult).


    /**
     * #129: does storagectl recommend consolidating this user's home right now?
     * Mirrors the supervisor's own signal (`_check_consolidate_policy`): run the
     * status verb and test for the homes-only `"recommended":true` verdict, which
     * appears nowhere else in the JSON so the substring test is unambiguous. Used
     * by the boot sweep to decide which homes to consolidate while guaranteed idle,
     * before their sessions relaunch. Returns false on any error (never blocks boot).
     */
    public static function homeConsolidationRecommended(string $user): bool {
        if ($user === '') return false;
        $persistPath = StoragePathResolver::homePersistPath($user);
        $script = self::storagectlScript();
        if (!is_file($script)) return false;
        // nosemgrep: php.lang.security.exec-use.exec-use
        $json = @shell_exec("bash " . escapeshellarg($script) . " status --type home --id " . escapeshellarg($user) . " --persist " . escapeshellarg($persistPath) . " 2>/dev/null");
        return is_string($json) && strpos($json, '"recommended":true') !== false;
    }

    /**
     * Consolidates layers into a single base volume.
     */
    public static function consolidate($type, $id, bool &$deferred = false) {
        $persistPath = ($type === 'home')
            ? StoragePathResolver::homePersistPath($id)
            : StoragePathResolver::agentPersistPath();
        // Phase 5: route through the storagectl dispatcher (op_consolidate) instead
        // of the consolidate_layers.sh shim. Exit code unchanged (0 ok / 1 / 2).
        $script = self::storagectlScript();

        $oldSize = 0;
        foreach (glob("$persistPath/{$type}_{$id}_*.sqsh") as $f) {
            $oldSize += (int)filesize($f);
        }
        $oldSizeMB = round($oldSize / 1024 / 1024, 2);

        LogService::log("Initiating layer consolidation for $type $id (Current footprint: $oldSizeMB MB)...", LogService::LOG_INFO, "StorageMountService");
        LifecycleLogService::log(LifecycleLogService::LEVEL_INFO, 'StorageMountService', 'consolidate_start', ['type' => $type, 'id' => $id, 'old_size_mb' => $oldSizeMB]);
        // R-06: trace env prefix (see ensureAgentMounted).
        // nosemgrep: php.lang.security.exec-use.exec-use
        // #571: keep the tray entry of an agent install alive while the merge runs.
        [$res, $out] = ActivityService::runWatched(TraceContext::shellPrefix() . "bash " . escapeshellarg($script) . " consolidate --type " . escapeshellarg($type) . " --id " . escapeshellarg($id) . " --persist " . escapeshellarg($persistPath),
            $type === 'agent' ? "install_$id" : null, 15, 'Merging layers');

        if ($res === 0) {
            $newSize = 0;
            $sqshAfter = glob("$persistPath/{$type}_{$id}_*.sqsh") ?: [];
            foreach ($sqshAfter as $f) {
                $newSize += (int)filesize($f);
            }
            $newSizeMB = round($newSize / 1024 / 1024, 2);
            LogService::log("Successfully consolidated storage layers for $id. Footprint changed from $oldSizeMB MB to $newSizeMB MB on Flash.", LogService::LOG_INFO, "StorageMountService");
            LifecycleLogService::log(LifecycleLogService::LEVEL_INFO, 'StorageMountService', 'consolidate_ok', ['type' => $type, 'id' => $id, 'old_mb' => $oldSizeMB, 'new_mb' => $newSizeMB]);

            // R-047 (#625): storagectl already replaced the manifest entries with the
            // consolidated layer, under the manifest lock (manifest_replace_layers in
            // storage_ops.sh). PHP does not write the manifest a second time: the old
            // block took the first glob match, which is the wrong file when a second
            // layer exists.
        } elseif ($res === 2) {
            $deferred = true;
            LogService::log("Consolidation deferred for $type $id (overlay busy) — supervisor will retry.", LogService::LOG_WARN, "StorageMountService");
            LifecycleLogService::log(LifecycleLogService::LEVEL_WARN, 'StorageMountService', 'consolidate_deferred', ['type' => $type, 'id' => $id]);
        } else {
            LogService::log("FAILED consolidation for $type $id. Check consolidate_layers.sh output.", LogService::LOG_ERROR, "StorageMountService");
            LifecycleLogService::log(LifecycleLogService::LEVEL_ERROR, 'StorageMountService', 'consolidate_failed', ['type' => $type, 'id' => $id, 'result' => $res]);
        }

        return ($res === 0);
    }

    public static function repairHomeStorage($user) {
        if (empty($user)) return false;
        LogService::log("Initiating mount repair sequence for home $user...", LogService::LOG_WARN, "StorageMountService");
        
        // For SquashFS, repair means remounting or consolidating.
        $res = self::ensureHomeMounted($user);
        if ($res) {
            LogService::log("Successfully verified and remounted storage stack for $user.", LogService::LOG_INFO, "StorageMountService");
        }
        return $res;
    }

    // -----------------------------------------------------------------------
    // Pending-consolidation marker — read-only remnant after Phase 5
    //
    // The producer (markConsolidatePending, fired by the old count>=5
    // auto-consolidate) was removed in Phase 5: consolidation is now policy- and
    // manual-driven. getConsolidatePendingSince remains only because
    // StorageMetricsService still reads it for the UI "Awaiting idle" badge — with
    // no producer it returns null, so the badge simply never lights. isMountBusy is
    // kept as a public helper for the manual / Phase-6 "consolidate now" path.
    // -----------------------------------------------------------------------

    /** The folder of the pending consolidate markers (the state root under test is the sandbox). */
    private static function pendingDir(): string { return SecretPaths::stateRoot(); }

    /**
     * Returns true if any process holds an open fd on the mount.
     * Uses `fuser -sm` (silent, mount-points only) — same check commit_stack.sh
     * uses. A return code of 0 means at least one process is using the mount.
     * Argument is shell-escaped via escapeshellarg.
     */
    public static function isMountBusy(string $mnt): bool
    {
        if (empty($mnt) || !is_dir($mnt)) return false;
        // Append `; echo __RC=$?` so we can read the rc through shell_exec
        // (sandbox-friendly — no exec/system).
        $cmd = 'fuser -sm ' . escapeshellarg($mnt) . ' 2>/dev/null; echo __RC=$?';
        $out = (string)@shell_exec($cmd);
        if (preg_match('/__RC=(\d+)/', $out, $m)) {
            return ((int)$m[1] === 0);
        }
        return false;
    }

    public static function clearConsolidatePending(string $type, string $id): void
    {
        @unlink(self::pendingMarkerPath($type, $id));
        LifecycleLogService::log(LifecycleLogService::LEVEL_INFO, 'StorageMountService', 'consolidate_marker_cleared', ['type' => $type, 'id' => $id]);
    }

    /**
     * Returns the unix timestamp the consolidate was first deferred, or null
     * if no pending marker exists. The UI uses this to render a "since" hint.
     */
    public static function getConsolidatePendingSince(string $type, string $id): ?int
    {
        $f = self::pendingMarkerPath($type, $id);
        if (!file_exists($f)) return null;
        $contents = trim((string)@file_get_contents($f));
        return ctype_digit($contents) ? (int)$contents : null;
    }

    private static function pendingMarkerPath(string $type, string $id): string
    {
        // Sanitise id so it can't escape the marker directory.
        $safeId = preg_replace('/[^a-zA-Z0-9_.-]/', '_', $id) ?: 'unknown';
        return self::pendingDir() . "/.consolidate_pending_{$type}_{$safeId}";
    }

}
