<?php
/**
 * <module_context>
 *     <name>InstallerService</name>
 *     <description>Agent installation and uninstallation logic for AICliAgents.</description>
 *     <dependencies>LogService, ConfigService, StorageService, AgentRegistry</dependencies>
 *     <constraints>Under 200 lines. Handles NPM installations and space reservations.</constraints>
 * </module_context>
 */

namespace AICliAgents\Services;

use AICliAgents\Services\Sources\SourceResolver;

class InstallerService {
    /** Record the version once the newly installed layer is confirmed live. */
    public static function recordLiveInstalledVersion(string $agentId, bool $layerLive, array $result): bool
    {
        $version = (string)($result['installedVersion'] ?? '');
        if (!$layerLive || $version === '' || !AgentRegistry::isSafeVersionString($version)) return false;
        AgentRegistry::saveVersion($agentId, $version, null, true);
        return true;
    }

    /**
     * #443: the install-status line while the upgrade closes the open workspaces of the
     * agent. $done workspaces are closed; the next one is number $done + 1 of $total.
     * The bar stays at 5 while the workspaces close and goes to 6 when the last one is closed.
     * Pure: no I/O.
     *
     * @return array{text:string,progress:int}
     */
    public static function upgradeClosingStatus(int $done, int $total): array {
        $total = max(1, $total);
        $done = max(0, min($total, $done));
        if ($done >= $total) {
            return ['text' => "Closed $total of $total workspaces.", 'progress' => 6];
        }
        $text = $total === 1
            ? 'Closing 1 workspace...'
            : 'Closing workspace ' . ($done + 1) . " of $total...";
        return ['text' => $text, 'progress' => 5];
    }

    /**
     * #821: true only when this upgrade closed sessions of the agent AND the home is
     * layered, so a home save before the binary swap has something to save. Pure.
     *
     * @param list<mixed> $closedSessions sessions closed by this upgrade
     * @param string $homeBackend "flash" (layers) or "passthrough" (plain folders)
     */
    public static function preInstallHomeBakeNeeded(array $closedSessions, string $homeBackend): bool {
        // #821: a bake saves RAM state of the home. With no closed session there is
        // nothing new to save, and a plain-folder home keeps nothing in RAM.
        if (empty($closedSessions)) return false;
        return StorageBackendPolicyService::engineOfBackend($homeBackend) !== StorageBackendPolicyService::PASSTHROUGH;
    }

    /**
     * #821: the backend of one user's home ("flash" = layers, "passthrough" = plain
     * folders), read from the storage status. When it cannot be read, answer "flash":
     * a wrong "layers" costs one wait, a wrong "plain folders" could skip a needed save.
     */
    public static function homeBackendOf(string $user): string {
        try {
            $homes = (array)(StorageMetricsService::getStatus()['homes'] ?? []);
            $row = $homes[$user] ?? null;
            return is_array($row) ? (string)($row['backend'] ?? 'flash') : 'flash';
        } catch (\Throwable $e) {
            return 'flash';
        }
    }

    /**
     * #443: the install-status line while the upgrade waits for the save of the home.
     * It replaces the old fixed line "Upgrade queued, saving workspace data first" at 5 %.
     * The bar goes from 6 to 9 with the percentage that mksquashfs reports. The line
     * says what the save does now, how long it runs, and, when the percentage did not
     * move for $stalledSec seconds (120 or more), that it is slow. Pure: no I/O.
     *
     * @param string  $state      'waiting' (the save has not started) or 'running'
     * @param string  $user       the home that is saved
     * @param ?int    $pct       the percentage of the layer write, null when none is known
     * @param int     $elapsedSec seconds since the save started
     * @param int     $stalledSec seconds for which $pct did not change
     * @return array{text:string,progress:int}
     */
    public static function upgradeSaveStatus(string $state, string $user, ?int $pct, int $elapsedSec, int $stalledSec = 0, ?int $totalBytes = null, ?int $previousSec = null): array {
        if ($state !== 'running') {
            return ['text' => 'Saving workspace data (home ' . $user . '): waiting for the save to start...', 'progress' => 6];
        }
        // #443: one builder for the upgrade card, the Activity tray and the home card.
        require_once __DIR__ . '/StorageJobProgressService.php';
        return StorageJobProgressService::saveRunningStatus($user, $pct, $elapsedSec, $stalledSec, $totalBytes, $previousSec);
    }

    /**
     * #867: the command that makes an installed agent tree readable by every user.
     * The tree is an overlay over the agent's current layer. On an overlay, a mode
     * change copies the WHOLE file up into the writable layer and syncs it, so the
     * old recursive chmod to 755 copied all ~27,000 files of a Nanocoder install
     * (14 min on prod02) where npm had changed ~1,800. GNU chmod calls chmod(2) even
     * when the mode is already right, so `find -perm` selects only the entries that
     * lack a read bit for all (or, for a folder or an executable, an execute bit for
     * all), and only those get `chmod a+rX`. Symlinks are never followed.
     * Pure, so it is unit-testable without a real install.
     */
    public static function agentTreePermissionCommand(string $dir): string {
        $words = array_map('escapeshellarg', explode(' ', self::AGENT_TREE_PERMISSION_FIND));
        return 'find ' . escapeshellarg($dir) . ' ' . implode(' ', $words);
    }

    /** The find expression of agentTreePermissionCommand; tests/unit/agent_tree_permission_test.sh reads this line. */
    public const AGENT_TREE_PERMISSION_FIND = '! -type l ( ( -type d ! -perm -0555 ) -o ( -type f ! -perm -0444 ) -o ( -type f -perm /0111 ! -perm -0111 ) ) -exec chmod a+rX {} +';

    /**
     * #35: decide which version string to record after a successful install.
     * The on-disk probe is ground truth; but when it can't read a version and the
     * install was for an explicit target, that target IS what was installed — record
     * it instead of the useless literal 'installed' that used to leave the UI showing
     * a stale version. Returns null only when we have neither (caller falls back).
     * Pure, so it is unit-testable without a real install.
     */
    public static function versionToRecord(?string $probed, ?string $targetVersion): ?string {
        if ($probed !== null && trim($probed) !== '') return $probed;
        if ($targetVersion !== null && trim($targetVersion) !== '') return $targetVersion;
        return null;
    }

    /**
     * Installs an agent via NPM.
     * @param string $agentId The ID of the agent to install.
     */

    /**
     * The status text of the step that saves a finished install (#979).
     *
     * The text follows the storage engine that is really in effect for agents on
     * this server (the saved Agent storage setting, read through
     * StorageBackendPolicyService), not a field of the agent registry entry.
     * Compressed layers bake a SquashFS layer, so the step says so. Plain folders
     * write no layer, so the step names no SquashFS.
     *
     * @param array<string,mixed> $config the resolved plugin config (ConfigService::getConfig())
     */
    public static function saveStepText(array $config): string {
        $mode = StorageBackendPolicyService::kindMode($config, StorageBackendPolicyService::KIND_AGENTS);
        return $mode === StorageBackendPolicyService::PASSTHROUGH
            ? 'Saving the new version...'
            : 'Baking SquashFS delta...';
    }

    /**
     * #1084: run the staged bake, and run it again while it reports busy
     * (exit 2). On the staged path exit 2 means the staging mount could not be
     * released yet (a process the install or the version probe started still
     * holds it); nothing was moved, so a retry is safe. The caller must treat
     * a final 2 as a failed install: unstaging after it throws the new
     * version away.
     *
     * @param callable():int $bake
     * @param callable(int):void $sleep
     */
    public static function bakeStagedWithRetry(callable $bake, callable $sleep, int $tries = 4, int $waitSeconds = 5): int {
        $res = (int)$bake();
        for ($i = 1; $i < $tries && $res === 2; $i++) {
            $sleep($waitSeconds);
            $res = (int)$bake();
        }
        return $res;
    }

    /**
     * End a staged install: clear the install-root override and release the
     * staging overlay.
     *
     * docs/specs/SIDE_BY_SIDE_AGENT_INSTALLS.md Phase 3. Every exit path out of
     * installAgent between staging and completion calls this, success or not.
     * The override is process-scoped, so leaving it set would point the NEXT
     * install in this process at a mount that no longer exists — which is why
     * clearing it comes first here and is not conditional on the unstage
     * succeeding.
     */
    private static function endStagedInstall(string $agentId, ?string $stagedRoot): void {
        if ($stagedRoot === null) return;
        AgentRegistry::setInstallRoot(null);
        StorageMountService::unstageAgentInstall($agentId);
    }

    /**
     * #618: run the source's stage() step. Returns null when it placed the
     * program, or the error result installAgent must return when it did not
     * (stage() returns '' for "no executable found"). Records nothing and
     * touches no status file, so installAgent decides how to report it.
     *
     * @return array{status:string,message:string}|null
     */
    /**
     * The plain reason of an install that the boot disk space check refused (#1203). With the figures it names
     * the limit, the space needed and the space free. Without them it keeps the older sentence. Pure.
     * @param array{need_mb:int,free_mb:int,limit_pct:int}|null $detail
     */
    public static function noSpaceReason(?array $detail): string {
        if ($detail !== null && (int)$detail['limit_pct'] <= 0) {
            // The boot limit did not set the figure (pool storage, or a plain shortage of space): do not blame it.
            return 'This upgrade needs about ' . (int)$detail['need_mb'] . ' MB of free space, and only '
                . (int)$detail['free_mb'] . ' MB is free. Remove old versions, or restart workspaces that still use an old version.';
        }
        if ($detail !== null) {
            return 'This upgrade would fill the boot disk past the ' . (int)$detail['limit_pct'] . ' % limit: about '
                . (int)$detail['need_mb'] . ' MB needed, ' . (int)$detail['free_mb'] . ' MB free. '
                . 'Remove old versions, or restart workspaces that still use an old version.';
        }
        return 'No space on the boot disk for the new version. The version in use is kept. '
            . 'Open Storage, Boot disk space, or set Agent storage to Compressed layers. Then try again.';
    }

    public static function stageFailure(Sources\AgentSource $source, string $agentId, array $agent): ?array {
        $staged = $source->stage($agentId, $agent);
        if (trim((string)$staged) !== '') return null;
        $reason = 'The install finished but the agent program was not found.';
        LogService::log("Install of $agentId failed: stage() found no executable after a successful fetch.", LogService::LOG_ERROR, "InstallerService");
        return ['status' => 'error', 'message' => $reason];
    }

    /**
     * #150: put the install worker at idle IO priority and the lowest CPU priority, so a
     * slow USB flash is not starved of interactive IO. Children started after this inherit it.
     * install-bg.php calls it once at the start.
     *
     * @param callable|null $run seam: fn(string $command): void. Production runs the command.
     * @return string[] the commands, in the order they ran
     */
    public static function lowerInstallPriority(int $pid, ?callable $run = null): array {
        $commands = ['ionice -c3 -p ' . $pid . ' 2>/dev/null', 'renice -n 19 -p ' . $pid . ' 2>/dev/null'];
        foreach ($commands as $cmd) {
            if ($run !== null) { $run($cmd); } else { @exec($cmd); }
        }
        return $commands;
    }

    /**
     * #150, #619: take the global install lock for install-bg.php, or stop this install.
     *
     * The heavy install phase runs one at a time. A queued install shows "Queued" in the
     * Store card and parks its tray row while it waits (the stall and 20-minute watchdog skip
     * a parked row). When the deadline passes before the lock is free, this install must not
     * write to flash beside the holder: it marks itself failed with a plain message, reopens
     * the sessions it closed for the upgrade, releases its lock handle, and returns ok=false.
     * The caller then exits.
     *
     * @param array{lockFile?:string,deadlineSec?:int,pollUs?:int,repeatSec?:int,onQueued?:callable,relaunch?:callable} $seams
     *        Test seams. Production passes none. onQueued runs at the end of each queue wait
     *        callback. relaunch replaces UpgradeRelaunchService::relaunchClosedSet.
     * @return array{ok:bool,lock:array}
     */
    public static function takeInstallSlot(string $agentId, array $seams = []): array {
        require_once __DIR__ . '/InstallLock.php';
        $opId = "install_$agentId";
        $lock = InstallLock::acquire(
            function () use ($agentId, $opId, $seams) {
                // InstallLock calls this every 30 s while we queue. The status write keeps
                // the Store card text. ActivityService::wait parks the tray row.
                UtilityService::setInstallStatus("Queued — waiting for another agent upgrade to finish...", 5, $agentId);
                ActivityService::wait($opId, "Queued — waiting for another agent upgrade to finish", 5);
                if (isset($seams['onQueued'])) $seams['onQueued']();
            },
            (int)($seams['deadlineSec'] ?? 1500),
            $seams['lockFile'] ?? null,
            (int)($seams['pollUs'] ?? 400000),
            (int)($seams['repeatSec'] ?? 30)
        );
        if ($lock['queued'] ?? false) {
            // The row was parked while we queued. This progress write revives it to running.
            UtilityService::setInstallStatus("Starting install...", 5, $agentId);
        }
        if (InstallLock::timedOutWaiting($lock)) {
            $message = 'Another agent upgrade is still running. Try again after it finishes.';
            LogService::log("Install lock deadline reached for $agentId — this install stopped to protect agent storage", LogService::LOG_WARN, "InstallBG");
            UtilityService::setInstallStatus("Install queue timed out", 0, $agentId, $message);
            ActivityService::fail($opId, $message, 'Try the install again after the other agent upgrade finishes.');
            UpgradeRelaunchService::reopenAfterFailedInstall($agentId, $seams['relaunch'] ?? null);
            InstallLock::release($lock);
            return ['ok' => false, 'lock' => $lock];
        }
        if ($lock['queued'] ?? false) {
            LogService::log("Install for $agentId queued behind another install; lock acquired, proceeding", LogService::LOG_INFO, "InstallBG");
        }
        return ['ok' => true, 'lock' => $lock];
    }

    public static function installAgent($agentId, $targetVersion = null) {
        @set_time_limit(900);
        $migrationRefusal = StorageBackendMigrationService::migrationRefusal();
        if ($migrationRefusal !== null) return $migrationRefusal;
        if (empty($agentId)) return ['status' => 'error', 'message' => 'No Agent ID'];

        $config = ConfigService::getConfig();
        $persistPath = StoragePathResolver::agentPersistPathFromConfig($config);
        $mnt = AgentRegistry::agentPath($agentId);
        
        $oldSize = 0;
        foreach (glob("$persistPath/agent_{$agentId}_*.sqsh") as $f) $oldSize += filesize($f);
        $oldSizeMB = round($oldSize / 1024 / 1024, 2);

        LogService::log("Initiating agent installation/update sequence for: $agentId...", LogService::LOG_INFO, "InstallerService");
        setInstallStatus("Preparing storage...", 10, $agentId);
        
        // 1. D-321: Ensure storage is mounted before install so changes go to ZRAM upperdir
        // If already mounted, this is a no-op. If not, it sets up the OverlayFS stack.
        if (!FileStorage::ensureReady("agent/$agentId")->ok) {   // Epic #1310: facade intent
            LogService::log("Failed to mount storage stack for $agentId", LogService::LOG_ERROR, "InstallerService");
            setInstallStatus("Storage error", 0, $agentId, "Mount failure");
            return ['status' => 'error', 'message' => 'Could not mount agent storage'];
        }
        
        setInstallStatus("Storage ready...", 15, $agentId);
        
        // 2. Perform NPM install
        $registry = AgentRegistry::getRegistry();
        $agent = $registry[$agentId] ?? null;
        if (!$agent) {
            LogService::log("Installation aborted: Agent $agentId not found in registry.", LogService::LOG_ERROR, "InstallerService");
            return ['status' => 'error', 'message' => 'Agent not found in registry'];
        }

        // An omitted version means "use my selected release channel", not
        // npm's moving `latest` tag. Resolve it once, before any binary fetch or
        // replacement, so immediate, queued, forced, repair and reinstall paths
        // all obey the same Stable/Beta/Pinned contract.
        $resolution = VersionCheckService::resolveInstallTarget($agentId, $targetVersion);
        if ($resolution['target'] === null || $resolution['error'] !== null) {
            $reason = $resolution['error'] ?? 'unresolved_channel_target';
            LogService::log("Install target resolution failed for $agentId: $reason", LogService::LOG_ERROR, "InstallerService");
            setInstallStatus("Release channel error", 0, $agentId, $reason);
            return ['status' => 'error', 'message' => $reason];
        }
        $targetVersion = $resolution['target'];
        LogService::log(
            "Resolved install target for $agentId: channel={$resolution['channel']} tag="
            . ($resolution['resolved_tag'] ?? 'explicit') . " version=$targetVersion fallback="
            . ($resolution['fallback'] ? 'yes' : 'no'),
            $resolution['fallback'] ? LogService::LOG_WARN : LogService::LOG_INFO,
            "InstallerService"
        );
        LifecycleLogService::log(LifecycleLogService::LEVEL_INFO, 'installer', 'agent_install_target_resolved', [
            'agent' => $agentId,
            'channel' => $resolution['channel'],
            'resolved_tag' => $resolution['resolved_tag'],
            'version' => $targetVersion,
            'fallback' => $resolution['fallback'],
            'explicit' => $resolution['explicit'],
        ]);

        // Do NOT pre-remove the saved version. Keeping the old version while
        // the install is in-flight prevents the "v?" badge UX glitch when the
        // Store page renders during an upgrade (e.g. a parallel agent's
        // upgrade completes and refreshes the page while claude-code is still
        // baking). saveVersion at the end of the success path atomically
        // replaces the old version with the new one. Bonus: a failed install
        // also preserves the prior saved version so the user can keep using
        // the previous install — the install-status panel already surfaces the
        // failure, no need to also nuke the version metadata.
        // D-400 (#54): Dispatch on source type. NPM is handled by NpmSource; non-NPM agents
        // go through GithubReleaseSource / CurlInstallSource / TarballSource. SourceResolver
        // synthesises a {type:npm} source when the legacy top-level npm_package field is the
        // only thing set, so existing default-agent entries and user agents.json keep working.
        $source = SourceResolver::resolve($agent);
        if ($source === null) {
            LogService::log("Installation aborted: agent $agentId has no resolvable install source.", LogService::LOG_ERROR, "InstallerService");
            setInstallStatus("No install source", 0, $agentId, "Agent entry missing source or npm_package");
            return ['status' => 'error', 'message' => 'No install source'];
        }

        $desc = SourceResolver::descriptor($agent);
        LogService::log("Using source type '" . ($desc['type'] ?? '?') . "' for $agentId (target=$targetVersion)", LogService::LOG_INFO, "InstallerService");
        setInstallStatus("Starting install...", 20, $agentId);

        // docs/specs/SIDE_BY_SIDE_AGENT_INSTALLS.md Phase 3 (2026-09-15): install
        // into a layer of this install's own, over the same read-only layers the
        // running version is serving from, so nothing that is running sees the
        // new version until its workspace is reloaded.
        //
        // Until now the install wrote straight into the live mount's writable
        // layer, which is why an upgrade had to wait for every session of the
        // agent to close: by the time the mount swap was even considered, the
        // running sessions were already on the new binary.
        //
        // Staging is attempted only for source types whose install output is
        // entirely reconstructible (SourceResolver::supportsSideBySideInstall).
        // If it is unavailable for any reason the install proceeds exactly as
        // before — a degraded install is better than a refused one, and the
        // pre-install session queue is still in place behind it.
        $stagedRoot = null;
        if (SourceResolver::supportsSideBySideInstall($agent)) {
            $stagedRoot = StorageMountService::stageAgentInstall($agentId);
            if ($stagedRoot !== null) {
                AgentRegistry::setInstallRoot($stagedRoot);
                LifecycleLogService::log(LifecycleLogService::LEVEL_INFO, 'installer', 'agent_install_side_by_side', [
                    'agent' => $agentId,
                    'version' => $targetVersion,
                    'staged_at' => $stagedRoot,
                ]);
            } elseif (StorageMountService::lastStageRefusal() === 'no_space') {
                // 2026-09-26: the drive that holds the agents has no room for the
                // new version. Installing into the live tree instead would fill
                // it half way (on .4 that failed the vendor's extraction and the
                // settings saves too). Fail clearly; the version in use stays.
                $reason = self::noSpaceReason(StorageMountService::lastStageDetail());
                LogService::log("Install of $agentId not started: $reason", LogService::LOG_ERROR, "InstallerService");
                setInstallStatus("Install failed", 0, $agentId, $reason);
                return ['status' => 'error', 'message' => $reason];
            } else {
                LogService::log(
                    "Side-by-side staging unavailable for $agentId — installing into the live layer (sessions of this agent must close before the new version is active).",
                    LogService::LOG_WARN, "InstallerService"
                );
            }
        }

        $ok = $source->fetch($agentId, $agent, $targetVersion, function(string $msg, int $pct) use ($agentId) {
            setInstallStatus($msg, $pct, $agentId);
        });
        if (!$ok) {
            // Surface the source's own reason when it has one (e.g. "Install script
            // timed out after 900s while: ==> Downloading …") instead of the bare
            // "Check logs for details" — that is what the activity tray shows.
            $reason = (method_exists($source, 'lastError')) ? trim((string)$source->lastError()) : '';
            LogService::log("Fetch failed for $agentId (source=" . ($desc['type'] ?? '?') . ")" . ($reason !== '' ? ": $reason" : ''), LogService::LOG_ERROR, "InstallerService");
            setInstallStatus("Install failed", 0, $agentId, $reason !== '' ? $reason : "Check logs for details");
            // A failed install leaves nothing behind: the staging layer is torn
            // down with its half-written tree, and the version in service was
            // never touched, so there is nothing to roll back.
            self::endStagedInstall($agentId, $stagedRoot);
            return ['status' => 'error', 'message' => $reason !== '' ? "Fetch failed: $reason" : 'Fetch failed'];
        }

        // #618: a stage() that returns '' found no program. Recording a version and
        // baking the layer would end as "Installation complete" with no binary.
        $stageError = self::stageFailure($source, $agentId, $agent);
        if ($stageError !== null) {
            setInstallStatus("Install failed", 0, $agentId, $stageError['message']);
            self::endStagedInstall($agentId, $stagedRoot);
            return $stageError;
        }

        // 3. Set version and permissions
        setInstallStatus("Finalizing permissions...", 80, $agentId);

        // D-323: Discover version via source-specific probe (package.json / --version / VERSION file).
        // #35: if the probe can't read a version off disk but the install was for an
        // EXPLICIT target, that target is what npm installed — record it rather than the
        // useless literal 'installed' (which is what left the UI showing a stale version
        // after a successful upgrade). Always log what got recorded so a future
        // "still shows old version" is diagnosable from the log alone.
        // Probe NOW, while a staged install root is still in force (it names the
        // tree that was just installed). The record is written only after the
        // bake below succeeded (2026-09-24): a bake that failed or captured
        // nothing must not leave versions.json naming a version that never
        // reached a layer (.4: goose 1.51.0 recorded, 1.52.0 still running).
        $probed = $source->discoverVersion($agentId, $agent);
        $recordableTarget = AgentCapabilityVersions::releaseVersion($targetVersion) !== null ? $targetVersion : null;
        $installedVer = self::versionToRecord($probed, $recordableTarget);

        PermissionService::enforcePluginPermissions();
        // The tree that was just installed — the staging mount during a
        // side-by-side install, the live mount otherwise. chmod'ing the live
        // mount here would both miss the new files and touch a version that is
        // running.
        @exec(self::agentTreePermissionCommand(AgentRegistry::agentInstallPath($agentId)));

        setInstallStatus(self::saveStepText(ConfigService::getConfig()), 90, $agentId);

        // 5. Commit changes from ZRAM to SquashFS to persist on Flash.
        // No install-time consolidate — supervisor handles consolidation on its
        // own schedule via the post-bake threshold trigger in commitChanges
        // (StorageMountService) once layer count crosses the configured ceiling.
        // Bug #512: previously a sync StorageMigrationService::consolidateEntity
        // call ran here (D-332 phase 6), redundant with the post-bake trigger
        // and a source of install-time mount races.
        if ($stagedRoot !== null) {
            // Capture what the install wrote into its own layer as the agent's
            // new layer, then release the staging mount. The mount refresh that
            // op_bake runs afterwards is what binds the new version beside the
            // running one and moves the stable name onto it.
            $res = self::bakeStagedWithRetry(
                static fn(): int => StorageMountService::bakeStagedInstall($agentId),
                static function (int $s): void { sleep($s); }
            );
            self::endStagedInstall($agentId, $stagedRoot);
            if ($res === 2) {
                // #1084: the staged files could not be saved, and the unstage
                // above removed them. Report a failure and record no version.
                LogService::log("Installer: the staged install of $agentId could not be saved: its staging folder stayed in use.", LogService::LOG_ERROR, "InstallerService");
                setInstallStatus("Install Failed (files still in use)", 0, $agentId);
                return ['status' => 'error', 'message' => 'The install could not be saved because a program still used its files. Try the install again.'];
            }
        } else {
            // Forgejo #296 (2026-09-23): the install wrote into the LIVE
            // generation's writable layer. Tell the storage ops which file is
            // the agent binary, so the consolidate can refuse a layer that
            // would drop it. The consolidate also never switches generation
            // here; it defers, and persist() then runs a delta bake.
            $binary = (string)($agent['binary'] ?? '');
            if ($binary !== '') putenv('AICLI_AGENT_BINARY=' . $binary);
            try {
                $res = FileStorage::persist("agent/$agentId")->exit;   // Epic #1310: facade intent (delegates to commitChanges)
            } finally {
                if ($binary !== '') putenv('AICLI_AGENT_BINARY');
            }
        }
        if ($res === 1) {
            LogService::log("Installer: Critical error during persistence bake for $agentId.", LogService::LOG_ERROR, "InstallerService");
            setInstallStatus("Install Failed (Bake Error)", 0, $agentId);
            return ['status' => 'error', 'message' => 'Persistence bake failed'];
        }
        if ($res === 2) {
            // Pre-install layer compaction was busy — not fatal. A delta bake preserved the
            // data to Flash; the next install will compact all layers back to one.
            LogService::log("Installer: Layer compaction busy for $agentId — install proceeded with delta bake fallback.", LogService::LOG_WARN, "InstallerService");
        }

        $deferCompletion = getenv('AICLI_DEFER_INSTALL_COMPLETION') === '1';
        $versionToSave = $installedVer ?? 'installed';
        if (!$deferCompletion) {
            AgentRegistry::saveVersion($agentId, $versionToSave, null, true);
        }
        if ($installedVer) {
            LogService::log(
                "Resolved install version for $agentId: $installedVer (probed=" . ($probed ?? 'none') . ", target=$targetVersion)",
                LogService::LOG_INFO, "InstallerService"
            );
        } else {
            LogService::log("Warning: Could not discover version for $agentId after install (no explicit target either).", LogService::LOG_WARN, "InstallerService");
        }

        // install-bg owns agent-layer activation + closed-session relaunch. Do
        // not publish 100% before that state machine finishes: the terminal UI
        // treats completion as permission to reopen the retired ttyd id.
        if ($deferCompletion) {
            setInstallStatus("Activating upgraded version...", 95, $agentId);
        } else {
            setInstallStatus("Installation complete", 100, $agentId);
        }

        // Post-install: invalidate version cache and clear update notifications
        VersionCheckService::invalidateAgent($agentId);
        VersionCheckService::clearNotification($agentId);

        // Seed manifest-declared `default_envs` into the user's agent-env file
        // (additive; never overwrites a user value; sidecar-tracks seeded keys
        // so the next plugin upgrade doesn't resurrect a key the user deleted).
        // Per WP #736 ENV_AND_SECRETS_TIERS — runs on every successful install /
        // reinstall; the PLG-INLINE upgrade hook handles already-installed
        // agents picking up newly-declared defaults across plugin versions.
        try {
            $seed = EnvService::seedAgentDefaults($agentId);
            if (!empty($seed['seeded'])) {
                LogService::log("Installer: seeded default_envs for $agentId — " . implode(',', $seed['seeded']),
                    LogService::LOG_INFO, "InstallerService");
            }
        } catch (\Throwable $e) {
            // Seeding must never fail an install — log and continue.
            LogService::log("Installer: default_envs seed failed for $agentId: " . $e->getMessage(),
                LogService::LOG_WARN, "InstallerService");
        }

        // Seed manifest-declared `default_settings` into the agent's OWN JSON
        // config file, for a setting with no env var or CLI flag equivalent
        // (gemini-cli / qwen-code turn their self-updater off only through
        // settings.json). Same additive, sidecar-tracked contract as above.
        // AGENT_SELF_UPDATE_SUPPRESSION.md.
        try {
            $seedSettings = AgentSettingsSeedService::seedAgent($agentId);
            if (!empty($seedSettings['seeded'])) {
                LogService::log("Installer: seeded default_settings for $agentId — " . implode(',', $seedSettings['seeded']),
                    LogService::LOG_INFO, "InstallerService");
            }
            foreach ($seedSettings['errors'] as $err) {
                LogService::log("Installer: default_settings seed for $agentId reported '$err' — the plugin-upgrade sweep will retry",
                    LogService::LOG_WARN, "InstallerService");
            }
        } catch (\Throwable $e) {
            LogService::log("Installer: default_settings seed failed for $agentId: " . $e->getMessage(),
                LogService::LOG_WARN, "InstallerService");
        }

        // File-path-convention policy block (docs/specs/AGENT_FILE_PATH_CONVENTION.md):
        // best-effort, immediate injection so a freshly installed/upgraded agent has
        // the block without waiting for a full hub "Apply to agents" pass. Never
        // fails the install — same try/catch discipline as the env seed above.
        try {
            require_once __DIR__ . '/hub/HubProjector.php';
            \AICliAgents\Services\Hub\HubProjector::projectPolicy([$agentId]);
        } catch (\Throwable $e) {
            LogService::log("Installer: file-path policy projection failed for $agentId: " . $e->getMessage(),
                LogService::LOG_WARN, "InstallerService");
        }

        return ['status' => 'ok', 'installedVersion' => $versionToSave];
    }

    /**
     * Emergency install: npm install directly to RAM (AGENT_BASE), bypassing SquashFS.
     * Used when agent storage is unavailable (e.g., array stopped).
     * The installed agent is volatile — lost on reboot or when real storage returns.
     */
    public static function emergencyInstallAgent($agentId, array $seams = []) {
        @set_time_limit(600);
        $migrationRefusal = StorageBackendMigrationService::migrationRefusal();
        if ($migrationRefusal !== null) return $migrationRefusal;
        if (empty($agentId)) return ['status' => 'error', 'message' => 'No Agent ID'];

        $registry = $seams['registry'] ?? AgentRegistry::getRegistry();
        $agent = $registry[$agentId] ?? null;
        if (!$agent) return ['status' => 'error', 'message' => 'Agent not found in registry'];

        // Emergency install bypasses the storage stack; only NPM agents are supported here
        // because GitHub/curl-based agents typically need a staging layout we'd then lose
        // on reboot anyway. Non-NPM agents should wait for array-start and do a normal install.
        if (empty($agent['npm_package'])) {
            LogService::log("Emergency install refused for $agentId: non-NPM agents are not supported in emergency mode.", LogService::LOG_ERROR, "InstallerService");
            setInstallStatus("Emergency install not available", 0, $agentId, "Non-NPM agent — start the array and try again");
            return ['status' => 'error', 'message' => 'Non-NPM agents cannot be emergency-installed'];
        }

        $package = $agent['npm_package'];
        $agentDir = $seams['agent_dir'] ?? AgentRegistry::agentPath($agentId);
        $pluginDir = $seams['plugin_dir'] ?? "/usr/local/emhttp/plugins/unraid-aicliagents";
        $flagFile = $seams['flag_file'] ?? SecretPaths::stateRoot() . "/.emergency_agent_$agentId";

        LogService::log("EMERGENCY INSTALL: Starting RAM-only install for $agentId ($package)", LogService::LOG_WARN, "InstallerService");
        setInstallStatus("Preparing emergency install...", 10, $agentId);

        // Create agent directory directly in RAM (AGENT_BASE is on tmpfs)
        if (!is_dir($agentDir)) {
            @mkdir($agentDir, 0755, true);
        }

        $resolution = isset($seams['resolve_target'])
            ? $seams['resolve_target']($agentId)
            : VersionCheckService::resolveInstallTarget($agentId, null);
        if ($resolution['target'] === null || $resolution['error'] !== null) {
            $reason = $resolution['error'] ?? 'unresolved_channel_target';
            LogService::log("Emergency install target resolution failed for $agentId: $reason", LogService::LOG_ERROR, "InstallerService");
            setInstallStatus("Release channel error", 0, $agentId, $reason);
            return ['status' => 'error', 'message' => $reason];
        }
        $targetVersion = $resolution['target'];
        $packageResolution = AgentCapabilityVersions::npmPackageForTarget($agentId, (string)$targetVersion, $agent);
        if ($packageResolution['error'] !== null) {
            $reason = $packageResolution['error'];
            LogService::log("Emergency install package resolution failed for $agentId: $reason", LogService::LOG_ERROR, "InstallerService");
            setInstallStatus("Package version error", 0, $agentId, $reason);
            return ['status' => 'error', 'message' => $reason];
        }
        $package = $packageResolution['package'];
        setInstallStatus("Installing $package to RAM...", 20, $agentId);

        LogService::log(
            "EMERGENCY INSTALL target: channel={$resolution['channel']} tag="
            . ($resolution['resolved_tag'] ?? 'explicit') . " version=$targetVersion fallback="
            . ($resolution['fallback'] ? 'yes' : 'no'),
            $resolution['fallback'] ? LogService::LOG_WARN : LogService::LOG_INFO,
            "InstallerService"
        );

        // Direct npm install — no SquashFS, no ZRAM overlay
        // #549: a cache folder of its own, removed after the install (not ~/.npm in RAM).
        $npmCache = isset($seams['npm_cache_dir'])
            ? $seams['npm_cache_dir']($agentId)
            : UtilityService::npmCacheDir("emergency-$agentId");
        $cmd = "export PATH=$pluginDir/bin:\$PATH; cd " . escapeshellarg($agentDir) . " && npm install " . escapeshellarg($package . "@$targetVersion") . " --no-audit --no-fund --loglevel info --cache " . escapeshellarg($npmCache) . " 2>&1";

        $currentProgress = 20;
        $onLine = function($line, $isError) use ($agentId, &$currentProgress) {
            LogService::log("[NPM-Emergency] $line", LogService::LOG_DEBUG, "InstallerService");
            if ($currentProgress < 85) {
                $currentProgress += 0.5;
                $msg = "Installing: $line";
                if (strlen($msg) > 60) $msg = substr($msg, 0, 57) . "...";
                setInstallStatus($msg, (int)$currentProgress, $agentId);
                usleep(100000);
            }
        };
        $res = isset($seams['exec_streaming'])
            ? $seams['exec_streaming']($cmd, $onLine)
            : UtilityService::execStreaming($cmd, $onLine);
        if (isset($seams['remove_npm_cache'])) $seams['remove_npm_cache']($npmCache);
        else UtilityService::removeNpmCacheDir($npmCache);

        if ($res !== 0) {
            LogService::log("EMERGENCY INSTALL FAILED for $agentId (Exit: $res)", LogService::LOG_ERROR, "InstallerService");
            setInstallStatus("Emergency install failed", 0, $agentId, "NPM install error");
            return ['status' => 'error', 'message' => 'NPM install failed'];
        }

        // Set permissions
        setInstallStatus("Setting permissions...", 90, $agentId);
        if (isset($seams['chmod'])) $seams['chmod']($agentDir);
        else exec(self::agentTreePermissionCommand($agentDir));

        // Mark as emergency-installed (so cleanup knows to remove it later)
        @touch($flagFile);

        // A channel can resolve to a dist-tag while the version cache is empty.
        // Probe the package just installed; never record a moving tag as a release.
        $probedVersion = isset($seams['discover_version'])
            ? $seams['discover_version']($agentDir, $package)
            : Sources\NpmPackageLayout::installedVersion($agentDir, $agent, $package);
        $recordableTarget = AgentCapabilityVersions::releaseVersion((string)$targetVersion) !== null
            ? (string)$targetVersion
            : null;
        $installedVersion = self::versionToRecord(is_string($probedVersion) ? $probedVersion : null, $recordableTarget);
        $versionToSave = $installedVersion ?? 'installed';
        if (isset($seams['save_version'])) $seams['save_version']($agentId, $versionToSave);
        else AgentRegistry::saveVersion($agentId, $versionToSave, null, true);

        setInstallStatus("Emergency install complete", 100, $agentId);
        LogService::log("EMERGENCY INSTALL COMPLETE: $agentId installed to RAM at $agentDir", LogService::LOG_WARN, "InstallerService");

        return ['status' => 'ok', 'emergency' => true];
    }

    /** @param array<string,mixed> $seams */
    public static function uninstallAgent($agentId, array $seams = []) {
        $migrationRefusal = StorageBackendMigrationService::migrationRefusal();
        if ($migrationRefusal !== null) return $migrationRefusal;
        if (empty($agentId)) return ['status' => 'error', 'message' => 'No Agent ID'];
        // #591: refuse a bad id here, before any path or shell string. This no
        // longer relies on agentPath() throwing a few lines below.
        if (!preg_match('/^[a-z0-9][a-z0-9-]{0,63}$/D', (string)$agentId)) {
            return ['status' => 'error', 'message' => 'Invalid agent id'];
        }
        // #906: hold the agent's exclusive lock from before the version scan to the end, so no
        // workspace of this agent starts in between (every start takes the same lock shared and
        // refuses with 'agent_uninstalling'). The kernel frees the lock if this process ends,
        // so a crash leaves no mark behind.
        $uninstallLock = AgentUninstallLock::acquireForUninstall((string)$agentId);
        if ($uninstallLock === false) {
            return ['status' => 'error', 'reason' => 'agent_busy', 'message' => "A workspace of the $agentId agent is starting, or it is being uninstalled. Nothing was deleted. Try again in a moment."];
        }
        try {
            return self::uninstallAgentLocked((string)$agentId, $seams);
        } finally {
            AgentUninstallLock::release($uninstallLock);
        }
    }

    /** @param array<string,mixed> $seams */
    private static function uninstallAgentLocked(string $agentId, array $seams): array {
        $config = $seams['config'] ?? ConfigService::getConfig();
        $persistPath = StoragePathResolver::agentPersistPathFromConfig($config);
        $mnt = $seams['agent_path'] ?? AgentRegistry::agentPath($agentId);

        $oldSize = 0;
        foreach (glob("$persistPath/agent_{$agentId}_*.sqsh") as $f) $oldSize += filesize($f);
        $oldSizeMB = round($oldSize / 1024 / 1024, 2);

        LogService::log("Initiating complete uninstallation sequence for agent $agentId...", LogService::LOG_INFO, "InstallerService");

        // 1. Find the sessions of this agent (tmux + ttyd). #904: nothing is killed yet.
        // Non-root audit: iterate every per-uid tmux server so non-root
        // user sessions for this agent get found too.
        $socketPaths = isset($seams['tmux_socket_paths'])
            ? $seams['tmux_socket_paths']()
            : \AICliAgents\Services\ProcessManager::tmuxSocketPaths();
        $runCommand = $seams['exec'] ?? static function (string $command): void { exec($command); };
        // #745: each tmux client has an argv and a deadline. Agent uninstall leaves a restricted workspace open and refuses
        // to remove a version that it uses; it never stops that workspace as a side effect.
        $listPanes = $seams['tmux_panes'] ?? static function (string $sock): array {
            if (\AICliAgents\Services\RunUserService::socketIsRunUserControlled($sock)) return [];
            $raw = \AICliAgents\Services\ProcessManager::runTmuxForSocket($sock,
                ['list-panes', '-a', '-F', '#{session_name} #{pane_pid}'], 8);
            return is_string($raw) && trim($raw) !== '' ? explode("\n", trim($raw)) : [];
        };
        $ttydPids = $seams['ttyd_pids'] ?? static function (string $sessionId): array {
            $pids = [];
            // The pattern names the exact socket of one session: aicliterm-<sid>.sock.
            exec('pgrep -f ' . escapeshellarg('ttyd.*aicliterm-' . $sessionId . '\\.sock') . ' 2>/dev/null', $pids);
            return array_map('intval', $pids);
        };
        $sessions = [];   // socket => [session name, ...]
        $ownRoots = [];   // pane pids and ttyd pids of this agent's own sessions
        $ttyds = [];
        foreach ($socketPaths as $sock) {
            foreach ($listPanes($sock) as $line) {
                $line = trim((string)$line);
                $space = strrpos($line, ' ');
                if ($space === false) continue;
                $name = substr($line, 0, $space);
                // The agent id must match exactly: opencode never owns an opencode2 session.
                [$sessionId, $owner] = \AICliAgents\Services\ProcessManager::parseAgentSessionName($name, $sock);
                if ($owner !== $agentId) continue;
                $sessions[$sock][$name] = true;
                // #1130: the pane pid is a pid of the tmux server's PID space; the scan below reads host /proc.
                $panePid = \AICliAgents\Services\ProcessManager::localPidForPane($sessionId, (int)substr($line, $space + 1)) ?? 0;
                if ($panePid > 1) $ownRoots[$panePid] = true;
                foreach ($ttydPids($sessionId) as $tp) if ($tp > 1) { $ownRoots[$tp] = true; $ttyds[$tp] = true; }
            }
        }
        $ownRoots = array_keys($ownRoots);

        // 1b. #904: a version that a process uses stays. The process can have no
        //     workspace (a service with parent 1). Only the processes under this
        //     agent's own sessions are ignored: they end with the sessions. The scan
        //     runs BEFORE the kill, so a refusal leaves every session running.
        $scanHolders = $seams['version_holders'] ?? static fn(string $id, string $path, array $roots): array => self::versionHolders($id, $path, ['exclude_roots' => $roots]);
        $holders = $scanHolders($agentId, $persistPath, $ownRoots);
        if ($holders !== []) return self::versionsInUseReply($agentId, $holders);

        // 1c. Close the sessions and wait until their processes are gone, so the
        //     unmount below does not meet a session that is still exiting.
        foreach ($sessions as $sock => $names) {
            foreach (array_keys($names) as $name) {
                // "=" asks tmux for this exact session name, never a prefix.
                if (\AICliAgents\Services\RunUserService::socketIsRunUserControlled($sock)) continue;
                \AICliAgents\Services\ProcessManager::runTmuxForSocket($sock, ['kill-session', '-t', '=' . $name], 8);
            }
        }
        foreach (array_keys($ttyds) as $tp) $runCommand('kill -15 ' . (int)$tp . ' > /dev/null 2>&1');
        $pause = $seams['pause'] ?? static function (int $us): void { usleep($us); };
        $alive = $seams['pids_alive'] ?? static fn(array $pids): array => array_values(array_filter($pids, static fn(int $p): bool => is_dir("/proc/$p")));
        for ($try = 0; $try < 20 && $ownRoots !== [] && $alive($ownRoots) !== []; $try++) $pause(500000);

        // 2. Unmount the stack: the stable name AND every side-by-side
        //    generation mounted under agents/.versions/<id>/ (Forgejo #441).
        // #512: a real unmount only. A busy agent mount stops the uninstall:
        // deleting its layers would leave their space held until a reboot.
        $unmount = $seams['unmount_real'] ?? [StorageMountService::class, 'unmountReal'];
        if (!$unmount($mnt, 10)) {
            return ['status' => 'error', 'message' => "The $agentId agent is still in use. Close its sessions, then try again."];
        }
        $stillMounted = isset($seams['unmount_generations'])
            ? $seams['unmount_generations']($agentId)
            : self::unmountAgentGenerations($agentId);
        // #904: a version bind that stays mounted keeps its source folder. Deleting the
        // source would leave the bind with a deleted source ("//deleted").
        if (is_array($stillMounted) && $stillMounted !== []) {
            $busyVersions = [];
            foreach ($stillMounted as $target) $busyVersions[(string)$target] = 'its mount is still in use';
            return self::versionsInUseReply($agentId, $busyVersions);
        }

        // 2b. #901: unmount the loop mount of every layer file of the agent, and
        //     remove its folder, BEFORE the layer files go. A layer file that is
        //     deleted while its mount stays keeps its disk space until a reboot.
        //     A busy layer mount stops the uninstall: nothing is deleted yet.
        $layerMounts = isset($seams['unmount_layers'])
            ? $seams['unmount_layers']($agentId)
            : self::unmountAgentLayerMounts($agentId);
        if ($layerMounts['busy'] !== []) {
            LogService::log("Uninstall of $agentId stopped: layer mount(s) still in use: " . implode(', ', $layerMounts['busy']), LogService::LOG_WARN, "InstallerService");
            return ['status' => 'error', 'message' => "The $agentId agent still has " . count($layerMounts['busy']) . " layer mount(s) in use. Nothing was deleted. Close its sessions, then try again.", 'busy' => $layerMounts['busy']];
        }

        // 2c. #906: check again, just before the purge. A path that takes no uninstall lock (the
        //     emergency mount, Repair, a version probe, an install job) can bind a version after
        //     the unmount above. A bind that is back, or a process that uses a version again,
        //     stops the uninstall with the same refusal, and nothing is deleted.
        $reboundBinds = isset($seams['unmount_generations'])
            ? $seams['unmount_generations']($agentId)
            : self::unmountAgentGenerations($agentId);
        $reboundMount = $seams['is_mounted'] ?? [StorageMountService::class, 'isMounted'];
        $busyAgain = [];
        if (is_array($reboundBinds)) foreach ($reboundBinds as $target) $busyAgain[(string)$target] = 'its mount came back before the purge';
        if ($reboundMount($mnt)) $busyAgain[(string)$mnt] = 'its mount came back before the purge';
        if ($busyAgain !== []) return self::versionsInUseReply($agentId, $busyAgain);
        $holdersAgain = $scanHolders($agentId, $persistPath, $ownRoots);
        if ($holdersAgain !== []) return self::versionsInUseReply($agentId, $holdersAgain);

        // 3 + 4. Delete every version of the agent from the storage location
        //    (Forgejo #441, John 2026-10-07: "when an agent is uninstalled all
        //    versions of the agent are deleted from the storage location"):
        //    the SquashFS layers, the disk and RAM writable layers of every
        //    generation, the passthrough version folders and stable folder,
        //    and the rollback copies under the storage location.
        $purge = isset($seams['purge'])
            ? $seams['purge']($agentId, $persistPath)
            : self::purgeAgentStorage($agentId, $persistPath);
        $oldSizeMB = round(($oldSize + $purge['bytes']) / 1024 / 1024, 2);
        if ($purge['removed'] !== []) {
            LogService::log("Removed " . count($purge['removed']) . " storage item(s) of $agentId: " . implode(', ', array_slice($purge['removed'], 0, 8)) . (count($purge['removed']) > 8 ? ', …' : ''), LogService::LOG_INFO, "InstallerService");
        }
        foreach ($purge['failed'] as $f) {
            LogService::log("Could not remove $f during the uninstall of $agentId — remove it by hand.", LogService::LOG_WARN, "InstallerService");
        }

        // 5. Remove empty mount point directory (will be recreated on reinstall)
        $isMounted = $seams['is_mounted'] ?? [StorageMountService::class, 'isMounted'];
        if (is_dir($mnt) && !$isMounted($mnt)) {
            @rmdir($mnt);
        }

        // 6. Clean up runtime files
        @unlink(SecretPaths::stateRoot() . "/install-status-$agentId");
        @unlink(SecretPaths::stateRoot() . "/task-status-agents");

        // 7. Remove workspace sessions that used this agent (keep home data intact)
        try {
            $ws = isset($seams['workspaces']) ? $seams['workspaces']() : ConfigService::getWorkspaces();
            $removedIds = array_values(array_map(
                static fn($s) => (string)($s['id'] ?? ''),
                array_filter($ws['sessions'] ?? [], static fn($s) => ($s['agentId'] ?? '') === $agentId)
            ));
            $before = count($ws['sessions'] ?? []);
            $ws['sessions'] = array_values(array_filter($ws['sessions'] ?? [], function($s) use ($agentId) {
                return ($s['agentId'] ?? '') !== $agentId;
            }));
            $removed = $before - count($ws['sessions']);
            if ($removed > 0) {
                // If active session was for this agent, clear it
                if (!empty($ws['activeId'])) {
                    $activeStillExists = false;
                    foreach ($ws['sessions'] as $s) {
                        if (($s['id'] ?? '') === $ws['activeId']) { $activeStillExists = true; break; }
                    }
                    if (!$activeStillExists) $ws['activeId'] = !empty($ws['sessions']) ? $ws['sessions'][0]['id'] : null;
                }
                if (isset($seams['save_workspaces'])) $seams['save_workspaces']($ws, $removedIds);
                else ConfigService::saveWorkspaces($ws, $removedIds);
                LogService::log("Removed $removed workspace session(s) for $agentId.", LogService::LOG_INFO, "InstallerService");
            }
        } catch (\Throwable $e) {
            LogService::log("Warning: Could not clean workspace sessions: " . $e->getMessage(), LogService::LOG_WARN, "InstallerService");
        }

        // 8. Remove version registration (R4: clearVersion also purges passthrough-only entries)
        if (isset($seams['clear_version'])) $seams['clear_version']($agentId);
        else AgentRegistry::clearVersion($agentId);

        // 9. Remove the agent's manifest entry (WP #916). Without this, the
        // boot-integrity sweep on the next reboot finds `expected_layers > 0,
        // active_count == 0` and creates a total_loss halt for an agent the
        // user just deliberately uninstalled — surfacing a scary "Storage
        // Unavailable / drive may be disconnected" overlay for a ghost.
        if (isset($seams['drop_manifest_entry'])) $seams['drop_manifest_entry']("agent/$agentId");
        else @\AICliAgents\Services\FileStorage::dropManifestEntry("agent/$agentId");   // Epic #1310 facade intent

        // 10. Clear any pending halt for the agent. If uninstall is happening
        // BECAUSE the agent was halted, the halt sentinel survives the
        // uninstall and would gate the next page load.
        if (isset($seams['clear_halt'])) $seams['clear_halt']('agent', $agentId, 'agent_uninstalled');
        else @\AICliAgents\Services\HaltService::clearHalt('agent', $agentId, 'agent_uninstalled');

        LogService::log("Successfully uninstalled $agentId and purged $oldSizeMB MB of associated storage.", LogService::LOG_INFO, "InstallerService");
        LifecycleLogService::log(LifecycleLogService::LEVEL_INFO, 'installer', 'agent_uninstalled', ['agent' => $agentId, 'purged_mb' => $oldSizeMB, 'removed' => count($purge['removed']), 'failed' => count($purge['failed'])]);
        return ['status' => 'ok', 'purged_mb' => $oldSizeMB, 'removed' => $purge['removed'], 'failed' => $purge['failed']];
    }

    /**
     * #904: the error reply when a version of the agent is in use. Nothing is
     * deleted. `busy` lists each kept path. `kept` gives each kept path with the reason.
     *
     * @param array<string,string> $busy path => reason
     * @return array<string,mixed>
     */
    private static function versionsInUseReply(string $agentId, array $busy): array {
        $parts = [];
        foreach ($busy as $path => $why) $parts[] = "$path ($why)";
        LogService::log("Uninstall of $agentId stopped: version(s) in use: " . implode('; ', $parts), LogService::LOG_WARN, "InstallerService");
        return [
            'status' => 'error',
            'message' => "The $agentId agent still has " . count($busy) . " version(s) in use. Nothing was deleted. Stop the process that uses it, then try again. " . implode(' ', $parts),
            'busy' => array_keys($busy),
            'kept' => $busy,
        ];
    }

    /**
     * #904: the versions of a plain-folder agent that a running process uses. A
     * process uses a version when its program (exe), its working folder (cwd), an
     * open file (fd), a mapped file (maps) or its command line lies in the version
     * folder, under the mount path (agents/.versions/<id>/<gen>) or under the source
     * on flash (passthrough/agents/.versions/<id>/<gen>). The command line matters
     * for a Node program: its exe is the system node, and it closes the script file
     * after it loads it (pi-coder, gh-copilot, gemini-cli). The environment is not
     * scanned: the Secret Service daemons keep the environment of an agent session
     * and would stay false holders until a reboot (#827). A path through the stable
     * name (agents/<id>/..., or the old folder passthrough/agents/<id>/...) names no
     * version, so it holds the whole agent. A process with no workspace and parent 1
     * counts the same as a workspace process. The own process is skipped, and so is
     * every process that descends from a pid in the seam `exclude_roots` (the panes
     * and the ttyd of this agent's own sessions).
     *
     * Seams: `proc` (the /proc folder), `base` (the mount base), `self_pid`,
     * `exclude_roots` (list of pids).
     *
     * @param array<string,mixed> $seams
     * @return array<string,string> source path of the version => reason
     */
    public static function versionHolders(string $agentId, string $persistPath, array $seams = []): array {
        if (!preg_match('/^[a-z0-9][a-z0-9-]{0,63}$/D', $agentId)) return [];
        $proc = rtrim((string)($seams['proc'] ?? '/proc'), '/');
        $base = rtrim((string)($seams['base'] ?? AgentRegistry::agentBase()), '/');
        $selfPid = (int)($seams['self_pid'] ?? getmypid());
        $roots = array_flip(array_map('intval', (array)($seams['exclude_roots'] ?? [])));
        $persist = rtrim($persistPath, '/');
        $source = "$persist/passthrough/agents/.versions/$agentId";
        $stable = "$persist/passthrough/agents/$agentId";
        // [prefix, true when the next path part names a generation]
        $prefixes = [["$base/.versions/$agentId/", true], ["$source/", true], ["$base/$agentId/", false], ["$stable/", false]];
        $realBase = @realpath($base);
        if ($realBase !== false && $realBase !== $base) {
            $prefixes[] = ["$realBase/.versions/$agentId/", true];
            $prefixes[] = ["$realBase/$agentId/", false];
        }
        $realSource = @realpath($source);
        if ($realSource !== false && $realSource !== $source) $prefixes[] = ["$realSource/", true];
        $realStable = @realpath($stable);
        if ($realStable !== false && $realStable !== $stable) $prefixes[] = ["$realStable/", false];
        $generationOf = static function (string $text) use ($prefixes, $source): ?string {
            foreach ($prefixes as [$prefix, $versioned]) {
                $pos = strpos($text, $prefix);
                if ($pos === false) continue;
                if (!$versioned) return $source;
                $rest = substr($text, $pos + strlen($prefix));
                $gen = strstr($rest, '/', true);
                $gen = $gen === false ? $rest : $gen;
                $gen = trim((string)preg_replace('/ \(deleted\)$/', '', $gen));
                if ($gen !== '' && $gen[0] !== '.') return "$source/$gen";
            }
            return null;
        };
        // The parent of every process, to find the descendants of the excluded roots.
        $parentOf = [];
        $dirs = glob("$proc/[0-9]*", GLOB_ONLYDIR) ?: [];
        if ($roots !== []) {
            foreach ($dirs as $dir) {
                $stat = @file_get_contents("$dir/stat");
                if (is_string($stat) && ($p = strrpos($stat, ')')) !== false && preg_match('/^\s+\S+\s+(\d+)/', substr($stat, $p + 1), $m) === 1) {
                    $parentOf[(int)basename($dir)] = (int)$m[1];
                }
            }
        }
        $isExcluded = static function (int $pid) use ($roots, $parentOf): bool {
            for ($i = 0; $i < 64 && $pid > 1; $i++) {
                if (isset($roots[$pid])) return true;
                $pid = $parentOf[$pid] ?? 0;
            }
            return false;
        };
        $found = [];
        foreach ($dirs as $dir) {
            $pid = (int)basename($dir);
            if ($pid === $selfPid || $isExcluded($pid)) continue;
            $texts = [];
            foreach (['exe', 'cwd'] as $name) {
                $t = @readlink("$dir/$name");
                if (is_string($t)) $texts[] = $t;
            }
            foreach (glob("$dir/fd/*") ?: [] as $fd) {
                $t = @readlink($fd);
                if (is_string($t)) $texts[] = $t;
            }
            $maps = @file_get_contents("$dir/maps");
            if (is_string($maps) && $maps !== '') {
                foreach (explode("\n", $maps) as $line) {
                    $p = strpos($line, '/');
                    if ($p !== false) $texts[] = substr($line, $p);
                }
            }
            $cmd = @file_get_contents("$dir/cmdline");
            if (is_string($cmd) && $cmd !== '') {
                foreach (explode("\0", $cmd) as $arg) $texts[] = $arg;
            }
            foreach ($texts as $t) {
                $key = $generationOf($t);
                if ($key === null) continue;
                $name = trim((string)@file_get_contents("$dir/comm"));
                $found[$key][$pid] = $name === '' ? "process $pid" : "process $pid ($name)";
                break;
            }
        }
        ksort($found);
        $out = [];
        foreach ($found as $path => $who) $out[$path] = 'in use by ' . implode(', ', $who);
        return $out;
    }

    /**
     * Forgejo #441: unmount every side-by-side generation of an agent
     * (agents/.versions/<id>/<generation>, overlay or bind) and remove the
     * now-empty generation directories and the stable symlink. A mount that
     * refuses a real umount stays mounted (#512, never lazy). Best-effort; never throws.
     * Returns the mount paths that stay mounted (#904): the caller keeps their source folders.
     *
     * Seams: `base` (the mount base), `targets` (the mounted paths; findmnt when absent),
     * `unmount` (fn(string):bool; a real unmount when absent), `is_mounted` (fn(string):bool).
     *
     * @param array<string,mixed> $seams
     * @return string[]
     */
    public static function unmountAgentGenerations(string $agentId, array $seams = []): array {
        if (!preg_match('/^[a-z0-9][a-z0-9-]{0,63}$/D', $agentId)) return [];
        $stillMounted = [];
        $base = rtrim((string)($seams['base'] ?? AgentRegistry::agentBase()), '/');
        $versions = "$base/.versions/$agentId";
        $unmount = $seams['unmount'] ?? static fn(string $p): bool => StorageMountService::unmountReal($p, 10);
        $mountedCheck = $seams['is_mounted'] ?? [StorageMountService::class, 'isMounted'];
        $out = [];
        if (isset($seams['targets'])) $out = $seams['targets'];
        else exec("findmnt -rn -o TARGET 2>/dev/null", $out);
        foreach ($out as $target) {
            $target = trim((string)$target);
            if ($target === '') continue;
            if (strncmp($target, "$versions/", strlen($versions) + 1) !== 0 && $target !== $versions) continue;
            // #512: a real unmount only; a busy generation stays mounted, and the
            // isMounted() check below then keeps its folder.
            if (!$unmount($target)) $stillMounted[] = $target;
        }
        if ($stillMounted !== []) return $stillMounted;
        if (is_dir($versions) && !$mountedCheck($versions)) {
            self::rmdirContents($versions);
            @rmdir($versions);
        }
        $stable = "$base/$agentId";
        if (is_link($stable)) @unlink($stable);
        return [];
    }

    /**
     * #901: the loop mounts of an agent's layer files. The plugin mounts each
     * `agent_<id>_<kind>_<n>_<stamp>.sqsh` as a squashfs at
     * `<state root>/mnt/<layer name>`. The mount keeps the file's disk space after
     * the file is deleted. This unmounts each one (a real umount, never lazy, #512)
     * and removes the empty folder. A busy mount is kept and listed in `busy`.
     * The pattern is anchored on `agent_<id>_`, so `grok-build` never matches
     * `grok-build-pro`.
     *
     * Seams: `root` (the mount folder), `unmount` (fn(string):bool), `mounted`
     * (fn(string):bool).
     *
     * @param array<string,mixed> $seams
     * @return array{unmounted:string[], removed:string[], busy:string[]}
     */
    public static function unmountAgentLayerMounts(string $agentId, array $seams = []): array {
        $res = ['unmounted' => [], 'removed' => [], 'busy' => []];
        if (!preg_match('/^[a-z0-9][a-z0-9-]{0,63}$/D', $agentId)) return $res;
        $root = rtrim((string)($seams['root'] ?? (SecretPaths::stateRoot() . '/mnt')), '/');
        $unmount = $seams['unmount'] ?? [StorageMountService::class, 'unmountReal'];
        $mounted = $seams['mounted'] ?? [StorageMountService::class, 'isMounted'];
        foreach (glob("$root/agent_{$agentId}_*") ?: [] as $dir) {
            if (!is_dir($dir) || is_link($dir)) continue;
            if ($mounted($dir)) {
                if (!$unmount($dir)) { $res['busy'][] = $dir; continue; }
                $res['unmounted'][] = $dir;
            }
            if (!$mounted($dir) && @rmdir($dir)) $res['removed'][] = $dir;
        }
        return $res;
    }

    /**
     * The list of everything Uninstall deletes for one agent (docs/specs/AGENT_STORE_CARD_HEADER.md,
     * "Where the two numbers come from"). Pure: it reads folder names and links, never file sizes.
     * purgeAgentStorage() deletes exactly this list, and BootSpaceService measures exactly this
     * list, so the "frees N MB" figure and the deletion cannot differ.
     *
     * Each entry: path, kind ('file' for a layer file or a link, 'dir' for a folder) and ram
     * (true for the RAM folder: it frees memory, not disk, so the size figure leaves it out).
     * Every pattern is anchored on the exact agent id.
     *
     * @return list<array{path:string, kind:string, ram:bool}>
     */
    public static function uninstallPlan(string $agentId, string $persistPath): array {
        if (!preg_match('/^[a-z0-9][a-z0-9-]{0,63}$/D', $agentId)) return [];
        $persist = rtrim($persistPath, '/');
        $q = preg_quote($agentId, '/');
        $plan = [];
        // The SquashFS layers (delta and consolidated).
        foreach (glob("$persist/agent_{$agentId}_*.sqsh") ?: [] as $f) $plan[] = ['path' => $f, 'kind' => 'file', 'ram' => false];
        // Disk and RAM writable layers and work dirs: <id>, <id>@<generation> and <id>.stale-<time> (#859).
        $ramParent = StoragePathResolver::zramBase() . "/agents";
        foreach (["$persist/_upper/agents", "$persist/_work/agents", $ramParent] as $parent) {
            foreach (glob("$parent/" . $agentId . "*") ?: [] as $d) {
                $name = basename($d);
                if ($name === $agentId || preg_match('/^' . $q . '[@.]/', $name)) {
                    $plan[] = ['path' => $d, 'kind' => 'dir', 'ram' => $parent === $ramParent];
                }
            }
        }
        // Passthrough: the stable folder (dir or symlink) and the version folders.
        $ptStable = "$persist/passthrough/agents/$agentId";
        if (is_link($ptStable)) $plan[] = ['path' => $ptStable, 'kind' => 'file', 'ram' => false];
        elseif (is_dir($ptStable)) $plan[] = ['path' => $ptStable, 'kind' => 'dir', 'ram' => false];
        $versions = "$persist/passthrough/agents/.versions/$agentId";
        if (is_dir($versions)) $plan[] = ['path' => $versions, 'kind' => 'dir', 'ram' => false];
        // Rollback copies kept under the storage location.
        $rollback = "$persist/aicli-rollback/$agentId";
        if (is_dir($rollback)) $plan[] = ['path' => $rollback, 'kind' => 'dir', 'ram' => false];
        return $plan;
    }

    /**
     * Forgejo #441: every item of ONE agent under the storage location and the
     * RAM writable layers, removed. Public so a test can run it against a
     * temporary storage path. Items of other agents are never touched: every
     * pattern is anchored on the exact agent id (`agent_<id>_`, `<id>`,
     * `<id>@<generation>`).
     *
     * @return array{bytes:int, removed:string[], failed:string[]}
     */
    public static function purgeAgentStorage(string $agentId, string $persistPath): array {
        $bytes = 0; $removed = []; $failed = [];
        if (!preg_match('/^[a-z0-9][a-z0-9-]{0,63}$/D', $agentId)) return ['bytes' => 0, 'removed' => [], 'failed' => ["invalid id"]];
        // The deletion walks the same list that the Agent Store card measures (uninstallPlan).
        $files = [];
        $dirs = [];
        foreach (self::uninstallPlan($agentId, $persistPath) as $entry) {
            if ($entry['kind'] === 'file') $files[] = $entry['path']; else $dirs[] = $entry['path'];
        }
        foreach ($files as $f) {
            $b = is_link($f) ? 0 : (int)@filesize($f);
            if (@unlink($f)) { $bytes += $b; $removed[] = $f; } else { $failed[] = $f; }
        }
        foreach ($dirs as $d) {
            if (StorageMountService::isMounted($d)) { $failed[] = "$d (still mounted)"; continue; }
            $b = self::directorySize($d);
            self::rmdirContents($d);
            if (@rmdir($d) || !file_exists($d)) { $bytes += $b; $removed[] = $d; } else { $failed[] = $d; }
        }
        return ['bytes' => $bytes, 'removed' => $removed, 'failed' => $failed];
    }

    /**
     * WP #964 (slice): resolve a destination path to its nearest existing
     * ancestor so disk_free_space() can be queried for the right volume even
     * when the user-typed backup directory doesn't exist yet.
     */
    private static function resolveExistingAncestor(string $path): string {
        $path = $path !== '' ? $path : '/';
        $guard = 0;
        while ($path !== '' && $path !== '/' && !is_dir($path) && $guard++ < 64) {
            $path = dirname($path);
        }
        return is_dir($path) ? $path : '/';
    }

    /** Inspect either storage backend without assuming every agent uses SquashFS. */
    public static function inspectUpgradeBackupSource(string $agentId, string $persistPath): array {
        $safe = preg_replace('/[^A-Za-z0-9._-]/', '', $agentId);
        $layers = glob(rtrim($persistPath, '/') . "/agent_{$safe}_*.sqsh") ?: [];
        // #338: the current version is the newest layer's STACK (down to its
        // base), not every layer file on flash — a retained previous version
        // below the base is not part of it, so the kept copy holds one version.
        $layers = LayerManifestService::agentStack($layers);
        if ($layers !== []) {
            $bytes = 0;
            foreach ($layers as $layer) $bytes += (int)@filesize($layer);
            return ['format' => 'squashfs', 'bytes' => $bytes, 'layers' => $layers, 'path' => null];
        }

        $path = rtrim($persistPath, '/') . "/passthrough/agents/$safe";
        if (!is_dir($path)) {
            return ['format' => 'unavailable', 'bytes' => 0, 'layers' => [], 'path' => null];
        }
        return ['format' => 'passthrough', 'bytes' => self::directorySize($path), 'layers' => [], 'path' => $path];
    }

    private static function directorySize(string $dir): int {
        if (!is_dir($dir)) return 0;
        $bytes = 0;
        try {
            $it = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS)
            );
            foreach ($it as $item) {
                if ($item->isFile() && !$item->isLink()) $bytes += (int)$item->getSize();
            }
        } catch (\UnexpectedValueException $e) {
            return 0;
        }
        return $bytes;
    }

    private static function copyDirectory(string $source, string $dest): bool {
        if (!is_dir($source)) return false;
        $sourceReal = realpath($source);
        $destAncestor = realpath(self::resolveExistingAncestor($dest));
        if ($sourceReal !== false && $destAncestor !== false
            && ($destAncestor === $sourceReal || strpos($destAncestor, $sourceReal . DIRECTORY_SEPARATOR) === 0)) {
            return false; // Never recursively copy a directory into itself.
        }
        if (!is_dir($dest) && !@mkdir($dest, 0755, true) && !is_dir($dest)) return false;
        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($source, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::SELF_FIRST
        );
        foreach ($it as $item) {
            $relative = substr($item->getPathname(), strlen(rtrim($source, '/')) + 1);
            $target = rtrim($dest, '/') . '/' . $relative;
            if ($item->isLink()) {
                if (!@symlink((string)readlink($item->getPathname()), $target)) return false;
            } elseif ($item->isDir()) {
                if (!is_dir($target) && !@mkdir($target, $item->getPerms() & 0777, true) && !is_dir($target)) return false;
            } elseif (!@copy($item->getPathname(), $target)) {
                return false;
            }
        }
        return true;
    }

    /**
     * WP #964 (slice): estimate the disk cost of backing up an agent's current
     * version before an upgrade, and check the destination has room.
     *
     * The check covers BOTH the backup copy AND the upcoming upgrade's own
     * footprint (the new version is guesstimated at ~the current version's
     * size, since the vendor rarely publishes a size up front), plus a 10%
     * headroom. Returns sizes in bytes for the overlay to render.
     */
    public static function estimateUpgradeBackup(string $agentId, string $destPath = ''): array {
        if (empty($agentId)) return ['status' => 'error', 'message' => 'No Agent ID'];
        $config = ConfigService::getConfig();
        $persistPath = StoragePathResolver::agentPersistPathFromConfig($config);
        $destPath = trim($destPath) !== '' ? trim($destPath) : $persistPath;

        $source = self::inspectUpgradeBackupSource($agentId, $persistPath);
        $layers = $source['layers'];
        $currentSize = (int)$source['bytes'];

        // Guesstimate the new version's footprint as ~the current version's.
        $estimatedNewSize = $currentSize;
        // Need room for: the backup copy + the upgrade install, +10% headroom.
        $required = (int)ceil(($currentSize + $estimatedNewSize) * 1.10);

        $free = @disk_free_space(self::resolveExistingAncestor($destPath));
        $free = ($free === false) ? 0 : (int)$free;

        return [
            'status'             => 'ok',
            'agent'              => $agentId,
            'current_version'    => AgentRegistry::getInstalledVersion($agentId),
            'dest'               => $destPath,
            'current_size'       => $currentSize,
            'estimated_new_size' => $estimatedNewSize,
            'required'           => $required,
            'free'               => $free,
            'sufficient'         => ($currentSize > 0 && $free >= $required),
            'layer_count'        => count($layers),
            'storage_format'     => $source['format'],
        ];
    }

    /**
     * WP #964 (slice): copy an agent's current SquashFS layers to a rollback
     * directory under $destPath BEFORE an upgrade replaces them. The layout
     * (aicli-rollback/<agentId>/<version>_<dt>/ + meta.json) is what the
     * future full rollback feature (WP #964) will enumerate and restore from.
     * Returns ['status'=>'ok','dir'=>...] or ['status'=>'error','message'=>...].
     */
    public static function backupAgentVersion(string $agentId, string $destPath): array {
        if (empty($agentId)) return ['status' => 'error', 'message' => 'No Agent ID'];
        if (strpos($destPath, '/') !== 0) {
            return ['status' => 'error', 'message' => 'Backup destination must be an absolute path'];
        }
        $config = ConfigService::getConfig();
        $persistPath = StoragePathResolver::agentPersistPathFromConfig($config);

        $source = self::inspectUpgradeBackupSource($agentId, $persistPath);
        $layers = $source['layers'];
        if ($source['format'] === 'unavailable' || (int)$source['bytes'] <= 0) {
            return ['status' => 'error', 'message' => "No persisted agent installation found for $agentId — nothing to back up"];
        }

        $version = AgentRegistry::getInstalledVersion($agentId);
        $versionTag = preg_replace('/[^A-Za-z0-9._-]/', '_', $version !== '' ? $version : 'unknown');

        // Skip if this exact version is already retained. Agent layers ARE the
        // version, so a second copy is redundant — it only clutters the
        // rollback picker (a restore round-trip would otherwise re-snapshot
        // each version it passes through).
        $rollbackRoot = rtrim($destPath, '/') . "/aicli-rollback/$agentId";
        foreach (glob("$rollbackRoot/*/meta.json") ?: [] as $existingMeta) {
            $em = json_decode((string)@file_get_contents($existingMeta), true);
            if (is_array($em) && ($em['version'] ?? '') === $version) {
                $existingDir = dirname($existingMeta);
                LogService::log("Backup of $agentId v$version already retained at $existingDir — skipping duplicate",
                    LogService::LOG_INFO, "InstallerService");
                return ['status' => 'ok', 'dir' => $existingDir, 'version' => $version,
                        'layers' => (array)($em['layers'] ?? []), 'bytes' => 0, 'skipped' => true];
            }
        }

        $dt = gmdate('Ymd\THis\Z');
        $backupDir = rtrim($destPath, '/') . "/aicli-rollback/$agentId/{$versionTag}_{$dt}";

        if (!is_dir($backupDir) && !@mkdir($backupDir, 0755, true) && !is_dir($backupDir)) {
            return ['status' => 'error', 'message' => "Cannot create backup directory: $backupDir"];
        }

        $copied = [];
        $payload = null;
        if ($source['format'] === 'passthrough') {
            $payload = 'passthrough';
            if (!self::copyDirectory((string)$source['path'], "$backupDir/$payload")) {
                self::rmdirContents($backupDir);
                @rmdir($backupDir);
                return ['status' => 'error', 'message' => "Failed to copy the passthrough installation to $backupDir"];
            }
        } else {
            foreach ($layers as $layer) {
                $base = basename($layer);
                if (!@copy($layer, "$backupDir/$base")) {
                    self::rmdirContents($backupDir);
                    @rmdir($backupDir);
                    return ['status' => 'error', 'message' => "Failed to copy layer $base to $backupDir"];
                }
                $copied[] = $base;
            }
        }

        @file_put_contents("$backupDir/meta.json", json_encode([
            'agent'      => $agentId,
            'version'    => $version,
            'created_at' => $dt,
            'layers'     => $copied,
            'storage_format' => $source['format'],
            'payload'    => $payload,
        ], JSON_PRETTY_PRINT));

        $bytes = 0;
        foreach ($copied as $c) $bytes += (int)@filesize("$backupDir/$c");
        if ($payload !== null) $bytes = self::directorySize("$backupDir/$payload");
        LogService::log("Backed up $agentId v$version (" . count($copied) . " layer(s), "
            . round($bytes / 1048576, 1) . " MB) to $backupDir", LogService::LOG_INFO, "InstallerService");
        LifecycleLogService::log(LifecycleLogService::LEVEL_INFO, 'installer', 'agent_version_backed_up',
            ['agent' => $agentId, 'version' => $version, 'dir' => $backupDir, 'bytes' => $bytes]);

        // WP #964: enforce the retention cap NOW that a new version is retained, so the
        // aicli-rollback tree can't grow unbounded on Flash across many upgrades.
        self::pruneRetainedBackups($agentId, $destPath, self::rollbackRetainMax());

        return ['status' => 'ok', 'dir' => $backupDir, 'version' => $version, 'layers' => $copied, 'bytes' => $bytes];
    }

    /**
     * WP #964: list the locally-retained version backups for an agent — the
     * snapshots backupAgentVersion writes under
     * <persist>/aicli-rollback/<agent>/<version>_<dt>/. Newest first.
     */
    public static function listRetainedBackups(string $agentId): array {
        if (empty($agentId)) return [];
        $config = ConfigService::getConfig();
        $persistPath = StoragePathResolver::agentPersistPathFromConfig($config);
        $base = rtrim($persistPath, '/') . "/aicli-rollback/$agentId";
        if (!is_dir($base)) return [];

        $out = [];
        foreach (glob("$base/*/meta.json") ?: [] as $metaFile) {
            $dir  = dirname($metaFile);
            $meta = json_decode((string)@file_get_contents($metaFile), true);
            if (!is_array($meta) || empty($meta['version'])) continue;
            $bytes = 0;
            foreach ((array)($meta['layers'] ?? []) as $l) $bytes += (int)@filesize("$dir/$l");
            if (($meta['storage_format'] ?? '') === 'passthrough' && !empty($meta['payload'])) {
                $bytes = self::directorySize("$dir/" . basename((string)$meta['payload']));
            }
            $out[] = [
                'version'     => (string)$meta['version'],
                'created_at'  => (string)($meta['created_at'] ?? ''),
                'dir'         => $dir,
                'bytes'       => $bytes,
                'layer_count' => count((array)($meta['layers'] ?? [])),
                'storage_format' => (string)($meta['storage_format'] ?? 'squashfs'),
            ];
        }
        // Newest first — the meta created_at is the YYYYMMDDTHHMMSSZ stamp.
        usort($out, fn($a, $b) => strcmp($b['created_at'], $a['created_at']));

        // De-dup by version: several on-disk backups of the same version are
        // equivalent (agent layers ARE the version). Keep only the newest of
        // each so the picker shows one entry per version. New duplicates are
        // already prevented at capture time by backupAgentVersion; this also
        // collapses any duplicates left by an earlier plugin version.
        $seen = [];
        $deduped = [];
        foreach ($out as $entry) {
            if (isset($seen[$entry['version']])) continue;
            $seen[$entry['version']] = true;
            $deduped[] = $entry;
        }
        return $deduped;
    }

    /** Configured rollback retention cap — how many DISTINCT versions to keep per
     *  agent. Default 2 (the previous + one older); clamped to [1, 10]. WP #964. */
    public static function rollbackRetainMax(): int {
        $raw = (int)(ConfigService::getConfig()['rollback_retain_max'] ?? 2);
        if ($raw < 1)  $raw = 1;
        if ($raw > 10) $raw = 10;
        return $raw;
    }

    /**
     * WP #964: enforce the rollback retention cap. Keeps only the newest $keep
     * DISTINCT versions under <dest>/aicli-rollback/<agent>, deleting older versions
     * AND any same-version duplicate dirs — so retained backups can't grow unbounded
     * on Flash (an agent layer is ~100 MB). The surviving set is exactly what the
     * picker / listRetainedBackups show. Returns the directories pruned.
     */
    public static function pruneRetainedBackups(string $agentId, string $destPath, int $keep): array {
        if (empty($agentId) || $destPath === '') return [];
        if ($keep < 1) $keep = 1;
        $base = rtrim($destPath, '/') . "/aicli-rollback/$agentId";
        if (!is_dir($base)) return [];

        // (version, created_at, dir), newest-first — same ordering as listRetainedBackups.
        $entries = [];
        foreach (glob("$base/*/meta.json") ?: [] as $metaFile) {
            $meta = json_decode((string)@file_get_contents($metaFile), true);
            if (!is_array($meta) || empty($meta['version'])) continue;
            $entries[] = [
                'version'    => (string)$meta['version'],
                'created_at' => (string)($meta['created_at'] ?? ''),
                'dir'        => dirname($metaFile),
            ];
        }
        usort($entries, fn($a, $b) => strcmp($b['created_at'], $a['created_at']));

        $keptVersions = [];
        $pruned = [];
        foreach ($entries as $e) {
            $known = isset($keptVersions[$e['version']]);
            if (!$known && count($keptVersions) < $keep) {
                $keptVersions[$e['version']] = true; // newest of a new version, within cap → keep
                continue;
            }
            // an older duplicate of a kept version, or a version beyond the cap → prune
            self::rmdirContents($e['dir']);
            @rmdir($e['dir']);
            $pruned[] = $e['dir'];
        }
        if (!empty($pruned)) {
            LogService::log("Pruned " . count($pruned) . " retained backup(s) for $agentId (cap=$keep): "
                . implode(', ', array_map('basename', $pruned)), LogService::LOG_INFO, "InstallerService");
        }
        return $pruned;
    }

    /** PHP-native recursive delete of a directory's contents (leaves the dir). */
    /**
     * #317/#318 (docs/specs/SIDE_BY_SIDE_AGENT_INSTALLS.md "2026-09-24 (#317,
     * #318)"): make a staged restore copy the active version of a versioned
     * plain-directory agent. Moves $staged to .versions/<id>/restore-<stamp>
     * (same filesystem, one rename) and points the $stableLink symlink at it
     * with a temporary link and one rename, so the name is never missing.
     * Never deletes anything: the previous version stays for the sessions that
     * use it and for the version cleanup to decide. Returns the new generation
     * id, or null (nothing changed) on failure.
     */
    public static function activatePassthroughRestoreGeneration(string $agentId, string $stableLink, string $staged, string $stamp): ?string {
        if (!preg_match('/^[a-z0-9][a-z0-9._-]{0,63}$/D', $agentId)) return null;
        if (!is_link($stableLink) || !is_dir($staged)) return null;
        if (!preg_match('/^[A-Za-z0-9._-]+$/D', $stamp)) return null;
        $gen = "restore-$stamp";
        $versions = dirname($stableLink) . "/.versions/$agentId";
        if (!is_dir($versions) && !@mkdir($versions, 0755, true)) return null;
        if (file_exists("$versions/$gen")) return null;
        if (!@rename($staged, "$versions/$gen")) return null;
        $tmp = "$stableLink.next." . getmypid();
        @unlink($tmp);
        if (!@symlink(".versions/$agentId/$gen", $tmp) || !@rename($tmp, $stableLink)) {
            @unlink($tmp);
            @rename("$versions/$gen", $staged);   // put the copy back: nothing changed
            return null;
        }
        return $gen;
    }

    private static function rmdirContents(string $dir): void {
        if (!is_dir($dir)) return;
        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($it as $f) {
            if ($f->isDir()) { @rmdir($f->getPathname()); } else { @unlink($f->getPathname()); }
        }
    }

    /**
     * WP #964: restore an agent to a locally-retained version backup. The
     * current version is snapshotted first (roll-forward safety), then the
     * retained layer becomes the active layer. Runs under the per-entity
     * storage lock (WP #966) so it cannot race a bake / consolidate / reconcile.
     */
    public static function restoreAgentVersion(string $agentId, string $backupDir, ?string $lockFile = null): array {
        $migrationRefusal = StorageBackendMigrationService::migrationRefusal();
        if ($migrationRefusal !== null) return $migrationRefusal;
        if (empty($agentId)) return ['status' => 'error', 'message' => 'No Agent ID'];
        // A NUL byte in either value makes realpath() throw; refuse it as a bad backup.
        if (ValidationService::containsNulByte($agentId) || ValidationService::containsNulByte($backupDir)) {
            return ['status' => 'error', 'message' => 'Not a retained backup for this agent'];
        }
        $config = ConfigService::getConfig();
        $persistPath = StoragePathResolver::agentPersistPathFromConfig($config);

        // Validate $backupDir is genuinely one of THIS agent's retained
        // backups — never restore from an arbitrary caller-supplied path.
        $rollbackBase = realpath(rtrim($persistPath, '/') . "/aicli-rollback/$agentId");
        $realBackup   = realpath($backupDir);
        if ($rollbackBase === false || $realBackup === false
            || strpos($realBackup, $rollbackBase . DIRECTORY_SEPARATOR) !== 0) {
            return ['status' => 'error', 'message' => 'Not a retained backup for this agent'];
        }
        $meta = json_decode((string)@file_get_contents("$realBackup/meta.json"), true);
        $storageFormat = (string)($meta['storage_format'] ?? 'squashfs');
        $hasLayerPayload = !empty($meta['layers']);
        $hasDirectoryPayload = $storageFormat === 'passthrough' && !empty($meta['payload'])
            && is_dir("$realBackup/" . basename((string)$meta['payload']));
        if (!is_array($meta) || empty($meta['version']) || (!$hasLayerPayload && !$hasDirectoryPayload)) {
            return ['status' => 'error', 'message' => 'Retained backup is missing or has no meta.json'];
        }
        $restoreVersion = (string)$meta['version'];
        $retainedLayers = (array)$meta['layers'];

        // Per-entity storage lock (WP #966) — non-blocking: if a bake or
        // consolidate is in flight, ask the user to retry rather than hang.
        $lockId = preg_replace('/[^a-zA-Z0-9_-]/', '_', $agentId);
        $lockFh = @fopen($lockFile ?? "/var/run/aicli-bake-agent-$lockId.lock", 'c');
        if (!$lockFh || !flock($lockFh, LOCK_EX | LOCK_NB)) {
            if ($lockFh) fclose($lockFh);
            return ['status' => 'error', 'message' => 'A storage operation is in progress — try the restore again in a moment'];
        }

        try {
            // 1. Snapshot the current version so the user can roll forward.
            $cur = self::backupAgentVersion($agentId, $persistPath);
            if (($cur['status'] ?? '') !== 'ok'
                && strpos((string)($cur['message'] ?? ''), 'nothing to back up') === false) {
                return ['status' => 'error', 'message' => 'Could not snapshot the current version before restore: ' . ($cur['message'] ?? '?')];
            }

            // Passthrough backends have no SquashFS layers. Restore their
            // retained directory snapshot with an off-to-the-side copy and a
            // same-filesystem rename, then let FileStorage remount the bind.
            if ($storageFormat === 'passthrough') {
                $payload = "$realBackup/" . basename((string)$meta['payload']);
                $current = rtrim($persistPath, '/') . "/passthrough/agents/$agentId";
                $parent = dirname($current);
                $stamp = gmdate('Ymd\THis\Z') . '-' . getmypid();
                $staged = "$parent/.{$agentId}.restore-new-$stamp";
                $retired = "$parent/.{$agentId}.restore-old-$stamp";

                if (!self::copyDirectory($payload, $staged)) {
                    self::rmdirContents($staged); @rmdir($staged);
                    return ['status' => 'error', 'message' => 'Could not stage the retained passthrough installation'];
                }
                // #317/#318: on the versioned layout the stable name is a symlink
                // to .versions/<id>/<gen>. The rename-and-empty below would follow
                // that symlink and delete the files of a version a running session
                // may use. Add the restored copy as a new version instead; the
                // remount binds it beside the one in service.
                if (is_link($current)) {
                    $activated = self::activatePassthroughRestoreGeneration($agentId, $current, $staged, $stamp);
                    if ($activated === null) {
                        self::rmdirContents($staged); @rmdir($staged);
                        return ['status' => 'error', 'message' => 'Could not activate the retained passthrough installation'];
                    }
                    if (!FileStorage::ensureReady("agent/$agentId")->ok) {
                        return ['status' => 'error', 'message' => 'Retained installation restored, but the agent mount could not be reactivated'];
                    }
                    AgentRegistry::saveVersion($agentId, $restoreVersion, null, true);
                    VersionCheckService::invalidateAgent($agentId);
                    LifecycleLogService::log(LifecycleLogService::LEVEL_INFO, 'installer', 'agent_version_restored',
                        ['agent' => $agentId, 'version' => $restoreVersion, 'from' => $realBackup, 'storage_format' => 'passthrough', 'generation' => $activated]);
                    return ['status' => 'ok', 'version' => $restoreVersion];
                }
                $released = FileStorage::release("agent/$agentId");
                if (!$released->ok || $released->deferred) {
                    self::rmdirContents($staged); @rmdir($staged);
                    return ['status' => 'error', 'message' => 'Agent storage is still in use — close its sessions and retry'];
                }

                if (is_dir($current) && !@rename($current, $retired)) {
                    self::rmdirContents($staged); @rmdir($staged);
                    return ['status' => 'error', 'message' => 'Could not retire the current passthrough installation'];
                }
                if (!@rename($staged, $current)) {
                    if (is_dir($retired)) @rename($retired, $current);
                    self::rmdirContents($staged); @rmdir($staged);
                    FileStorage::ensureReady("agent/$agentId");
                    return ['status' => 'error', 'message' => 'Could not activate the retained passthrough installation'];
                }
                self::rmdirContents($retired); @rmdir($retired);

                $remounted = FileStorage::ensureReady("agent/$agentId")->ok;
                if (!$remounted) {
                    return ['status' => 'error', 'message' => 'Retained installation restored, but the agent mount could not be reactivated'];
                }
                AgentRegistry::saveVersion($agentId, $restoreVersion, null, true);
                VersionCheckService::invalidateAgent($agentId);
                LifecycleLogService::log(LifecycleLogService::LEVEL_INFO, 'installer', 'agent_version_restored',
                    ['agent' => $agentId, 'version' => $restoreVersion, 'from' => $realBackup, 'storage_format' => 'passthrough']);
                return ['status' => 'ok', 'version' => $restoreVersion];
            }

            // 2. Copy the retained layer(s) into the persistence directory.
            $manifestLayers = [];
            foreach ($retainedLayers as $layerFile) {
                $srcFile = "$realBackup/$layerFile";
                $dstFile = rtrim($persistPath, '/') . "/$layerFile";
                if (!is_file($srcFile)) {
                    return ['status' => 'error', 'message' => "Retained layer missing from backup: $layerFile"];
                }
                if (!@copy($srcFile, $dstFile)) {
                    return ['status' => 'error', 'message' => "Failed to copy retained layer into place: $layerFile"];
                }
                $manifestLayers[] = [
                    'filename'   => $layerFile,
                    'sha256'     => hash_file('sha256', $dstFile) ?: '',
                    'bytes'      => (int)@filesize($dstFile),
                    'kind'       => \AICliAgents\Services\LayerManifestService::classifyLayerKind($layerFile),
                    'created_at' => gmdate('Y-m-d\TH:i:s\Z'),
                ];
            }

            // 3. Point the manifest at the restored layer set.
            \AICliAgents\Services\FileStorage::pointManifestAtLayers("agent/$agentId", $manifestLayers, $persistPath);   // Epic #1310 facade intent

            // 4. Remove the superseded current-version layers (preserved in
            //    aicli-rollback by step 1). Under the lock — race-free.
            foreach (glob(rtrim($persistPath, '/') . "/agent_{$agentId}_*.sqsh") ?: [] as $f) {
                if (!in_array(basename($f), $retainedLayers, true)) @unlink($f);
            }

            // 5. Wipe the agent's ZRAM upper so the merged view is exactly the
            //    restored layer (the agent overlay upper is not user data).
            self::rmdirContents(StoragePathResolver::zramBase() . "/agents/$agentId/upper");

            // 6. Remount the agent stack to pick up the restored lower layer.
            $mnt = AgentRegistry::agentPath($agentId);
            if (StorageMountService::isMounted($mnt)) {
                StorageMountService::unmount($mnt);
            }
            $remounted = FileStorage::ensureReady("agent/$agentId")->ok;   // Epic #1310: facade intent

            // 7. Record the restored version.
            AgentRegistry::saveVersion($agentId, $restoreVersion, null, true);
            VersionCheckService::invalidateAgent($agentId);

            LogService::log("Restored $agentId to v$restoreVersion from $realBackup (remounted=" . ($remounted ? 'yes' : 'no') . ")", LogService::LOG_INFO, "InstallerService");
            LifecycleLogService::log(LifecycleLogService::LEVEL_INFO, 'installer', 'agent_version_restored',
                ['agent' => $agentId, 'version' => $restoreVersion, 'from' => $realBackup]);

            return ['status' => 'ok', 'version' => $restoreVersion];
        } finally {
            flock($lockFh, LOCK_UN);
            fclose($lockFh);
        }
    }

    /**
     * Cleans up legacy files from previous monolithic architectures.
     */
    public static function cleanupLegacy() {
        LogService::log("Cleaning up legacy installer artifacts...", LogService::LOG_DEBUG, "InstallerService");
        
        $legacyFiles = [
            "/tmp/aicliagent_install.log",
            "/tmp/aicliagents_post_install.sh",
            "/usr/local/emhttp/plugins/unraid-aicliagents/scripts/install-agents.sh"
        ];
        foreach ($legacyFiles as $f) {
            if (file_exists($f)) @unlink($f);
        }
    }

    // -------------------------------------------------------------------------
    // Verify-live gate helpers (R3)
    // -------------------------------------------------------------------------

    /**
     * Pure: extract the agent overlay's lowerdir from /proc/mounts text.
     * Returns null when the agent is not currently overlay-mounted.
     */
    public static function liveAgentLowerdir(string $agentId, string $mountsText): ?string
    {
        $safe   = preg_replace('/[^A-Za-z0-9._-]/', '', $agentId);
        // SIDE_BY_SIDE_AGENT_INSTALLS.md Phase 2 (2026-09-09): the needle must be
        // the REAL current mount target, not always agentBase()/$safe — once an
        // agent is migrated, /proc/mounts records the version-qualified directory
        // agentPath()'s stable symlink points at, never the symlink's own name.
        // agentLiveMountTarget() resolves that (falling back to the stable path
        // itself for a not-yet-migrated agent, byte-identical to Phase 1 there).
        //
        // It uses agentPath()'s STRICT id validator internally, which this
        // function's own $safe deliberately does not (Phase 1's permissive
        // matcher design, kept below) — so a malformed id that
        // agentLiveMountTarget() would reject falls back to the old permissive
        // concatenation, which can never match a real mount line anyway (no
        // real agent id looks like that).
        try {
            $target = AgentRegistry::agentLiveMountTarget($agentId);
        } catch (\InvalidArgumentException $e) {
            $target = AgentRegistry::agentBase() . '/' . $safe;
        }
        $needle = $target . ' ';
        foreach (explode("\n", $mountsText) as $line) {
            if (strpos($line, $needle) === false) continue;
            if (preg_match('/lowerdir=([^,\s]+)/', $line, $m)) return $m[1];
        }
        return null;
    }

    /**
     * True iff the live overlay lowerdir references the newest baked layer.
     * $newestLayerBasename is the basename of the highest-numbered .sqsh file
     * (e.g. "agent_claude-code_consolidated_0000000010_X.sqsh").
     *
     * Security fix: empty basename → false (no fail-open via empty strpos).
     * Correctness fix: exact leaf match (not substring) guards against prefix
     * collisions between layers. Multi-layer lowerdir (colon-joined A:B:C) is
     * split and each component's basename is checked individually.
     */
    public static function isAgentLayerLive(string $agentId, string $newestLayerBasename, string $mountsText): bool
    {
        if ($newestLayerBasename === '') return false;
        $stem = (string)preg_replace('/\.sqsh$/', '', $newestLayerBasename);
        if ($stem === '') return false;
        $ld = self::liveAgentLowerdir($agentId, $mountsText);
        if ($ld === null) return false;
        foreach (explode(':', $ld) as $component) {
            if (basename($component) === $stem) return true;
        }
        return false;
    }

    /**
     * Newest agent layer basename across both layer kinds (the persisted bake
     * outputs), or null if none. Globs the persistence dir and delegates the
     * chronological selection to newestAgentLayerBasename(). Layer filenames
     * share {type}_{id}_{kind}_{seq10}_{dt}.sqsh, so a lexical sort is
     * chronological across both the post-bake and delta-fallback kinds.
     */
    public static function newestAgentLayer(string $agentId, string $persistDir): ?string
    {
        $safe = preg_replace('/[^A-Za-z0-9._-]/', '', $agentId);
        $glob = array_merge(
            glob("$persistDir/agent_{$safe}_consolidated_*.sqsh") ?: [],
            glob("$persistDir/agent_{$safe}_delta_*.sqsh") ?: []
        );
        return self::newestAgentLayerBasename($glob);
    }

    /**
     * Returns the basename of the newest agent layer file across all layer kinds
     * (post-bake and delta-fallback), or null if none found.
     *
     * Layer filenames share the format {type}_{id}_{kind}_{seq10}_{dt}.sqsh
     * where seq10 is a zero-padded 10-digit monotonic sequence number
     * (primary sort key) and dt is a UTC ISO 8601 basic timestamp (secondary
     * tiebreak). Lexical sort is therefore chronological; newest wins.
     *
     * @param array<string> $globResults Absolute or relative paths from glob().
     */
    public static function newestAgentLayerBasename(array $globResults): ?string
    {
        if (empty($globResults)) {
            return null;
        }
        // #338: order by the sequence number, then the time stamp. A plain
        // sort of names put an older "_delta_" after a newer "_consolidated_"
        // base, so a fresh base was never seen as the newest layer.
        usort($globResults, static fn($a, $b) => strcmp(
            LayerManifestService::layerSortKey((string)$a),
            LayerManifestService::layerSortKey((string)$b)
        ));
        return basename(end($globResults));
    }

    /**
     * Force a deferred agent overlay refresh now that sessions are closed.
     * Routes through FileStorage::forceRemount (the force-remount facade) so
     * storagectl is invoked via the canonical path — never called directly
     * (Epic #1310). Unlike ensureReady, forceRemount bypasses the
     * isAgentMountHealthy fast-path that would silently keep a stale lowerdir;
     * it unconditionally dispatches op_mount to swap in the newest baked layer.
     * Returns true when storagectl exits usably (exit 0 or 2).
     */
    public static function forceAgentRefresh(string $agentId): bool
    {
        return FileStorage::forceRemount("agent/$agentId");
    }

    // -------------------------------------------------------------------------

    /**
     * Updates the Unraid Tasks menu visibility.
     */
    public static function updateMenuVisibility($enable) {
        $pageFile = "/usr/local/emhttp/plugins/unraid-aicliagents/AICliAgents.page";
        if (!file_exists($pageFile)) return;
        
        $content = file_get_contents($pageFile);
        if ($enable == '1') {
            $content = str_replace('Menu="none"', 'Menu="Tasks"', $content);
        } else {
            $content = str_replace('Menu="Tasks"', 'Menu="none"', $content);
        }
        file_put_contents($pageFile, $content);
    }
}
