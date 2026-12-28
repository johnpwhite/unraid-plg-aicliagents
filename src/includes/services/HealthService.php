<?php
/**
 * <module_context>
 *     <name>HealthService</name>
 *     <description>Proactive health surface (R-09/R-14, Feature #1372). Runs ten CHEAP checks
 *     (supervisor heartbeat, manifest sanity, mount/manifest drift, defer-marker age, /boot + /tmp
 *     space, boot-integrity cached sweep, debug.log rotation bound, client-error budget, storage
 *     job ledger, Nchan push failures — R3 of EVENT_PUBLISH_OBSERVABILITY.md), each returning
 *     ok|warn|fail + message, PLUS CONDITIONAL checks present only while their
 *     feature is configured: `voice` (AGENT_VOICE.md R11, a text-to-speech engine
 *     URL) and `voice_input` (VOICE_INPUT.md R7, a transcription engine URL).
 *     Overall = worst-of. Result cached at
 *     /tmp/unraid-aicliagents/health.json (TTL 60s — recompute only when stale). Degradation
 *     notify is deduped via a fingerprint file, cleared on recovery (healthcheck.php cron).</description>
 *     <dependencies>ConfigService, SupervisorService, BootIntegrityService, LayerManifestService, StoragePathResolver, StorageMountService, AtomicWriteService, VoiceService</dependencies>
 *     <constraints>Checks reuse cached sweeps/ledgers/tick files — no heavy scans (the 60s cache is
 *     the budget guard). compute() never throws (per-check fault isolation -> warn). Pure eval*
 *     methods carry the decision logic so PHPUnit needs no real daemon/mounts. Test hooks:
 *     AICLI_RUNTIME_DIR (cache + notify fingerprint + defer markers), AICLI_HEALTH_TTL_S,
 *     (a test replaces the notify program as NoticeRouter says), plus the existing AICLI_DEBUG_LOG_DIR / AICLI_DEBUG_LOG_MAX_BYTES /
 *     AICLI_MANIFEST_PATH / AICLI_JOBS_DIR hooks. See docs/specs/HEALTH_MONITORING.md.</constraints>
 * </module_context>
 */

namespace AICliAgents\Services;

require_once __DIR__ . '/FavouritesService.php';

class HealthService {

    public const SCHEMA_VERSION = 1;

    public const STATUS_OK   = 'ok';
    public const STATUS_WARN = 'warn';
    public const STATUS_FAIL = 'fail';

    /** Cache TTL (seconds) — the cost budget guard for every consumer. */
    private const CACHE_TTL_S = 60;
    /** Defer markers older than this are a warn (R-09 table: > 6h). */
    private const DEFER_WARN_AGE_S = 21600;
    /** Client-error budget (R-14): warn above this many entries in the last hour. */
    private const CLIENT_ERROR_BUDGET_PER_H = 10;
    /** Push (Nchan) failure budget (EVENT_PUBLISH_OBSERVABILITY.md R3): warn above this many in the last hour. */
    private const PUSH_FAILURE_BUDGET_PER_H = 5;
    /** debug.log tail window scanned for client errors (bytes — bounded read). */
    private const CLIENT_ERROR_TAIL_BYTES = 262144;
    /** Name of the "test run active" marker in the runtime dir (#892). Only the smoke harness writes it. */
    public const TEST_RUN_MARKER = 'test-run-active';
    /** Longest time a marker can lie in the future and still count (seconds). Caps how long a bad marker can soften a mounts drift. */
    public const TEST_RUN_MAX_S = 7200;

    // ==================================================================
    // Public surface
    // ==================================================================

    /**
     * Cached health result; recomputes only when the cache is stale (TTL 60s)
     * or $forceRefresh. Never throws.
     *
     * @return array{schema:int,overall:string,checks:array<string,array{status:string,message:string}>,generated_at:string,generated_at_epoch:int}
     */
    public static function get(bool $forceRefresh = false): array {
        $cachePath = self::cachePath();
        if (!$forceRefresh && is_file($cachePath)) {
            $age = time() - (int)(@filemtime($cachePath) ?: 0);
            if ($age >= 0 && $age < self::ttl()) {
                $cached = json_decode((string)@file_get_contents($cachePath), true);
                if (is_array($cached) && isset($cached['overall'], $cached['checks'])) {
                    if (!isset($cached['cards']) || !is_array($cached['cards'])) {
                        $cached['cards'] = self::cardsForResult($cached);
                        AtomicWriteService::writeJson($cachePath, $cached);
                    }
                    if (FeatureSwitches::enabled('health')) self::syncCardLifecycle($cached['cards']);
                    return $cached;
                }
            }
        }
        $result = self::compute();
        AtomicWriteService::writeJson($cachePath, $result);
        if (FeatureSwitches::enabled('health')) self::syncCardLifecycle($result['cards'] ?? []);
        return $result;
    }

    /**
     * Run all checks now (no cache read). Each collector is fault-isolated:
     * a throwing collector yields a warn entry, never an exception.
     */
    public static function compute(): array {
        $collectors = [
            'supervisor'     => function () { return self::collectSupervisor(); },
            'manifest'       => function () { return self::collectManifest(); },
            'mounts'         => function () { return self::collectMounts(); },
            'defer_markers'  => function () { return self::collectDeferMarkers(); },
            'disk_space'     => function () { return self::collectDiskSpace(); },
            'boot_integrity' => function () { return self::evalBootIntegrity(BootIntegrityService::readCachedSweep()); },
            'debug_log'      => function () { return self::collectDebugLog(); },
            'client_errors'  => function () { return self::collectClientErrors(); },
            'storage_jobs'   => function () { return self::collectStorageJobs(); },
            'push'           => function () { return self::collectPush(); },
            'pinned_layers'  => function () { return self::collectPinnedLayers(); },
            'home_upper'     => function () { return self::collectHomeUpper(); },
            'agent_versions' => function () { return self::collectAgentVersions(); },
        ];
        $checks = [];
        foreach ($collectors as $name => $fn) {
            try {
                $checks[$name] = $fn();
            } catch (\Throwable $e) {
                $checks[$name] = self::result(self::STATUS_WARN, 'check errored: ' . $e->getMessage());
            }
        }
        // AGENT_VOICE.md R11: `voice` is CONDITIONAL, not one of the fixed
        // collectors above — it must be ABSENT (not merely 'ok') while
        // tts_url is empty (browser mode), so it is added only when
        // collectVoice() decides the engine is actually in play.
        try {
            $voiceCheck = self::collectVoice();
            if ($voiceCheck !== null) {
                $checks['voice'] = $voiceCheck;
            }
        } catch (\Throwable $e) {
            $checks['voice'] = self::result(self::STATUS_WARN, 'check errored: ' . $e->getMessage());
        }
        // VOICE_INPUT.md R7: `voice_input` is CONDITIONAL, like `voice` above —
        // absent (not merely 'ok') while stt_url is empty (browser recognition
        // has no engine to be unhealthy).
        try {
            $voiceInputCheck = self::collectVoiceInput();
            if ($voiceInputCheck !== null) {
                $checks['voice_input'] = $voiceInputCheck;
            }
        } catch (\Throwable $e) {
            $checks['voice_input'] = self::result(self::STATUS_WARN, 'check errored: ' . $e->getMessage());
        }
        // HOME_BACKUP.md R10: `backup` is CONDITIONAL, like `voice` — absent
        // (not merely 'ok') while no home has a backup folder (#287: per home).
        try {
            $backupCheck = self::collectBackup();
            if ($backupCheck !== null) {
                $checks['backup'] = $backupCheck;
            }
        } catch (\Throwable $e) {
            $checks['backup'] = self::result(self::STATUS_WARN, 'check errored: ' . $e->getMessage());
        }
        // WORKSPACE_FAVOURITES.md R1: `favourites` is CONDITIONAL, like `voice`
        // and `backup` — absent while favourites.json has never been set aside
        // as corrupt (the common case).
        try {
            $favouritesCheck = self::collectFavourites();
            if ($favouritesCheck !== null) {
                $checks['favourites'] = $favouritesCheck;
            }
        } catch (\Throwable $e) {
            $checks['favourites'] = self::result(self::STATUS_WARN, 'check errored: ' . $e->getMessage());
        }
        // STORAGE_OUTSIDE_BOOT_CONFIG.md R4 (#1090): `storage_location` is CONDITIONAL - absent while the home and
        // agent storage are outside /boot/config.
        try {
            $cfg = ConfigService::getConfig();
            $locationCheck = self::evalStorageLocation(
                StoragePathResolver::homePersistPathFromConfig($cfg), StoragePathResolver::agentPersistPathFromConfig($cfg));
            if ($locationCheck !== null) {
                $checks['storage_location'] = $locationCheck;
            }
        } catch (\Throwable $e) {
            $checks['storage_location'] = self::result(self::STATUS_WARN, 'check errored: ' . $e->getMessage());
        }
        // BOOT_DISK_SPACE.md R5: `home_cache_ram` is CONDITIONAL, like `favourites` -
        // absent while no plain-folder home keeps its caches in RAM.
        try {
            $caps = HomeCacheService::ramCaps();
            if ($caps !== []) {
                $checks['home_cache_ram'] = HomeCacheService::evalRamCaps($caps, HomeCacheService::totalRamBytes());
            }
        } catch (\Throwable $e) {
            $checks['home_cache_ram'] = self::result(self::STATUS_WARN, 'check errored: ' . $e->getMessage());
        }
        foreach ($checks as $name => &$check) {
            if (!is_array($check)) continue;
            if (empty($check['code'])) $check['code'] = (string)$name . '_' . (string)($check['status'] ?? self::STATUS_WARN);
            if (!isset($check['data']) || !is_array($check['data'])) $check['data'] = [];
        }
        unset($check);
        $result = [
            'schema'             => self::SCHEMA_VERSION,
            'overall'            => self::aggregate($checks),
            'checks'             => $checks,
            'generated_at'       => gmdate('Y-m-d\TH:i:s\Z'),
            'generated_at_epoch' => time(),
        ];
        $result['cards'] = self::cardsForResult($result);
        return $result;
    }

    /** Worst-of aggregation: any fail -> fail, else any warn -> warn, else ok. Pure. */
    public static function aggregate(array $checks): string {
        $overall = self::STATUS_OK;
        foreach ($checks as $c) {
            $s = is_array($c) ? ($c['status'] ?? self::STATUS_WARN) : self::STATUS_WARN;
            if (self::rank($s) > self::rank($overall)) {
                $overall = $s;
            }
        }
        return $overall;
    }

    /**
     * Cron entrypoint body (healthcheck.php): force-refresh the cache, then
     * fire ONE deduped Unraid notify per distinct degradation; recovery clears
     * the fingerprint so the next degradation notifies again.
     */
    public static function checkAndNotify(): array {
        $result = self::get(true);
        // FEATURE_SWITCHES.md (#1010): with the Health checks switch off, nothing is announced (no notice, no Relay event).
        if (!FeatureSwitches::enabled('health')) return $result;
        self::maybeNotify($result);
        try { AgentRelayService::publishHostHealth($result); } catch (\Throwable $e) { /* Relay must never affect health checks. */ }
        return $result;
    }

    /**
     * #1470: the health check starts a supervisor that is missing. A supervisor that did not start
     * after a plugin update stayed down until a person opened the plugin page, and nothing was saved
     * meanwhile. With supervisor_enabled on, this calls SupervisorService::ensureHealthy(). That
     * method keeps its own guards: no start during an array stop, a shutdown or the smoke-test
     * suppress marker, and no second supervisor while a healthy one runs. It does nothing while an
     * uninstall or a full teardown runs. After a start it waits (at most 20 s) for the heartbeat, so
     * the check that follows does not warn about a service that is just starting. Never throws.
     *
     * @param callable|null $ensure      fn(): string (test seam; default SupervisorService::ensureHealthy)
     * @param bool|null     $enabled     test seam; default is the supervisor_enabled setting
     * @param callable|null $ready       fn(): bool (test seam; default waits for the heartbeat)
     * @param bool|null     $maintenance test seam; default is maintenanceRunning()
     * @return string 'disabled', 'maintenance', the ensureHealthy() verdict ('ok', 'started', 'healed',
     *                'suppressed', 'noop') or 'error'
     */
    public static function healSupervisor(?callable $ensure = null, ?bool $enabled = null, ?callable $ready = null, ?bool $maintenance = null): string {
        try {
            if ($enabled === null) {
                $enabled = (string)(ConfigService::getConfig()['supervisor_enabled'] ?? '1') === '1';
            }
            if (!$enabled) {
                return 'disabled';
            }
            if ($maintenance ?? self::maintenanceRunning()) {
                return 'maintenance';
            }
            // A supervisor that the installer started a moment ago gets time; only then a repair.
            $ensure = $ensure ?? static function (): string {
                SupervisorService::waitWhileStarting();
                return SupervisorService::ensureHealthy();
            };
            $ready = $ready ?? static fn(): bool => SupervisorService::ensureReady(20000, static fn() => null);
            $verdict = (string)$ensure();
            // ensureHealthy() looks only 0.2 s after the start, so a normal start reads as 'noop'.
            if (in_array($verdict, ['started', 'healed', 'noop'], true) && $ready() && $verdict === 'noop') {
                return 'started';
            }
            return $verdict;
        } catch (\Throwable $e) {
            return 'error';
        }
    }

    /**
     * #1470: true while an uninstall or a full-teardown update runs. uninstall-engine.sh and
     * installer/cleanup.sh write the marker. A marker older than 15 minutes is left over and does not count.
     */
    public static function maintenanceRunning(string $marker = '/var/run/aicli-maintenance.mark'): bool {
        clearstatcache(true, $marker);
        $mtime = is_file($marker) ? @filemtime($marker) : false;
        return $mtime !== false && (time() - $mtime) < 900;
    }

    /**
     * Dedup seam (unit-testable with crafted results): notify only when the
     * degradation fingerprint differs from the recorded one; clear on recovery.
     * Returns true if a notification was fired.
     */
    public static function maybeNotify(array $result): bool {
        $path = self::notifiedPath();
        // #892: a check flagged test_run is not a degradation. Judge the rest.
        $hadSoftened = self::hasSoftenedCheck($result);
        $result = self::withoutSoftenedChecks($result);
        $overall = (string)($result['overall'] ?? self::STATUS_OK);
        if ($overall === self::STATUS_OK && $hadSoftened) {
            return false; // only a softened check: no notify, no fingerprint change
        }
        if ($overall === self::STATUS_OK) {
            if (is_file($path)) {
                @unlink($path); // recovery: re-arm the notifier
            }
            return false;
        }
        $fingerprint = self::fingerprint($result);
        $existing = is_file($path) ? trim((string)@file_get_contents($path)) : null;
        if ($existing === $fingerprint) {
            return false; // this exact degradation was already notified
        }
        $cards = self::cardsForResult($result);
        foreach ($cards as $card) {
            $cardSeverity = ($card['risk'] ?? 1) >= 2 ? 'alert' : ((($card['tone'] ?? '') === 'suggestion') ? 'normal' : 'warning');
            self::notify((string)$card['title'], (string)$card['text'], $cardSeverity, (string)$card['id']);
        }
        AtomicWriteService::write($path, $fingerprint);
        return true;
    }

    /** True when any check carries the test_run flag (#892). Pure. */
    private static function hasSoftenedCheck(array $result): bool {
        foreach (($result['checks'] ?? []) as $c) {
            if (is_array($c) && !empty($c['test_run'])) return true;
        }
        return false;
    }

    /** The result without test_run checks; overall is worked out again from the rest (#892). Pure. */
    private static function withoutSoftenedChecks(array $result): array {
        if (!self::hasSoftenedCheck($result)) return $result;
        $checks = array_filter($result['checks'] ?? [], function ($c) { return !(is_array($c) && !empty($c['test_run'])); });
        $result['checks'] = $checks;
        $result['overall'] = self::aggregate($checks);
        return $result;
    }

    /** Stable id of a degradation: overall + sorted non-ok check names/statuses. Pure. A test_run check does not count (#892). */
    public static function fingerprint(array $result): string {
        $result = self::withoutSoftenedChecks($result);
        $parts = [];
        foreach (($result['checks'] ?? []) as $name => $c) {
            $s = is_array($c) ? ($c['status'] ?? '') : '';
            if ($s !== self::STATUS_OK) {
                $parts[] = "$name=$s";
            }
        }
        sort($parts);
        return md5(($result['overall'] ?? '') . '|' . implode(',', $parts));
    }

    // ==================================================================
    // Pure evaluators (decision logic — unit-tested without real state)
    // ==================================================================

    /** Supervisor: pidfile-verified process alive + heartbeat tick < 3× tick interval. */
    public static function evalSupervisor(bool $enabled, bool $running, ?int $tickAge, int $tickSeconds, bool $testRunActive = false): array {
        if (!$enabled) {
            return self::result(self::STATUS_OK, 'supervisor disabled by config');
        }
        // #892: the smoke run stops and starts the supervisor on purpose. test_run = true: the notifier ignores this check.
        $fault = static function (string $why) use ($testRunActive): array {
            return $testRunActive
                ? self::result(self::STATUS_WARN, 'test run active, so this is not counted as a fault: ' . $why) + ['test_run' => true]
                : self::result(self::STATUS_FAIL, $why);
        };
        if (!$running) {
            return $fault('supervisor not running (pidfile dead/stale)');
        }
        $budget = 3 * max(1, $tickSeconds);
        if ($tickAge === null) {
            return $fault('supervisor running but no heartbeat tick file');
        }
        if ($tickAge > $budget) {
            return $fault("supervisor heartbeat stale ({$tickAge}s > {$budget}s)");
        }
        return self::result(self::STATUS_OK, "running, tick {$tickAge}s ago");
    }

    /**
     * Manifest: parses, schema sane, and no entity classified total_loss /
     * legacy_unmanaged by the cached boot-integrity sweep.
     *
     * @param array<string,string> $sweepStates entity => state (cached sweep)
     */
    public static function evalManifest(bool $exists, ?array $decoded, array $sweepStates): array {
        if (!$exists) {
            return self::result(self::STATUS_OK, 'no manifest yet (no baked entities)');
        }
        if (!is_array($decoded)) {
            return self::result(self::STATUS_FAIL, 'manifest exists but does not parse');
        }
        $schema = $decoded['schema_version'] ?? null;
        if (!is_int($schema) && !ctype_digit((string)$schema)) {
            return self::result(self::STATUS_FAIL, 'manifest schema_version missing/non-numeric');
        }
        if ((int)$schema > LayerManifestService::SCHEMA_VERSION) {
            return self::result(self::STATUS_WARN, "manifest schema v$schema newer than supported v" . LayerManifestService::SCHEMA_VERSION);
        }
        if (!is_array($decoded['entities'] ?? null)) {
            return self::result(self::STATUS_FAIL, 'manifest entities map missing');
        }
        $bad = [];
        foreach ($sweepStates as $entity => $state) {
            if (in_array($state, [BootIntegrityService::STATE_TOTAL_LOSS, BootIntegrityService::STATE_LEGACY_UNMANAGED], true)) {
                $bad[] = "$entity=$state";
            }
        }
        if ($bad !== []) {
            return self::result(self::STATUS_FAIL, 'entities need recovery: ' . implode(', ', $bad));
        }
        return self::result(self::STATUS_OK, count($decoded['entities']) . ' entities tracked');
    }

    /**
     * Mounts: every ACTIVE (mounted) entity that has persisted layers on disk
     * must be manifest-tracked — a layered-but-untracked mount is drift.
     *
     * @param array<string,bool> $mounted   entity => has persisted layer files
     * @param string[]           $manifestEntities manifest entity keys
     * @param bool               $testRunActive true while a valid test-run marker exists (#892):
     *                           a drift then gives WARN (labelled), never FAIL. Nothing else changes.
     */
    public static function evalMounts(array $mounted, array $manifestEntities, bool $testRunActive = false): array {
        if ($mounted === []) {
            return self::result(self::STATUS_OK, 'no active entity mounts');
        }
        $drift = [];
        foreach ($mounted as $entity => $hasLayers) {
            if ($hasLayers && !in_array($entity, $manifestEntities, true)) {
                $drift[] = $entity;
            }
        }
        if ($drift !== [] && $testRunActive) {
            // test_run = true: the notifier ignores this check (#892). health.json still shows it.
            return self::result(self::STATUS_WARN, 'test run active, so this is not counted as a fault: mounted with layers but not in manifest: ' . implode(', ', $drift)) + ['test_run' => true];
        }
        if ($drift !== []) {
            return self::result(self::STATUS_FAIL, 'mounted with layers but not in manifest: ' . implode(', ', $drift));
        }
        return self::result(self::STATUS_OK, count($mounted) . ' active mounts consistent with manifest');
    }

    /** Defer markers: any marker older than 6h -> warn (S-03 TTL reaping should have cleared it). @param array<string,int> $ages name => age seconds */
    public static function evalDeferMarkers(array $ages): array {
        $old = [];
        foreach ($ages as $name => $age) {
            if ($age >= self::DEFER_WARN_AGE_S) {
                $old[] = $name . ' (' . round($age / 3600, 1) . 'h)';
            }
        }
        if ($old !== []) {
            return self::result(self::STATUS_WARN, 'stale defer markers: ' . implode(', ', $old));
        }
        return self::result(self::STATUS_OK, $ages === [] ? 'no defer markers' : count($ages) . ' fresh marker(s)');
    }

    /** /boot free <10% warn, <5% fail; /tmp tmpfs >80% used warn. Null = not measurable (ok). */
    public static function evalDiskSpace(?float $bootFreePct, ?float $tmpUsedPct): array {
        if ($bootFreePct !== null && $bootFreePct < 5.0) {
            return self::result(self::STATUS_FAIL, sprintf('/boot only %.1f%% free (< 5%%)', $bootFreePct));
        }
        $warns = [];
        if ($bootFreePct !== null && $bootFreePct < 10.0) {
            $warns[] = sprintf('/boot %.1f%% free (< 10%%)', $bootFreePct);
        }
        if ($tmpUsedPct !== null && $tmpUsedPct > 80.0) {
            $warns[] = sprintf('/tmp %.1f%% used (> 80%%)', $tmpUsedPct);
        }
        if ($warns !== []) {
            return self::result(self::STATUS_WARN, implode('; ', $warns));
        }
        return self::result(self::STATUS_OK, sprintf(
            '/boot %s free, /tmp %s used',
            $bootFreePct === null ? '?' : sprintf('%.0f%%', $bootFreePct),
            $tmpUsedPct === null ? '?' : sprintf('%.0f%%', $tmpUsedPct)
        ));
    }

    /**
     * #455 (docs/specs/STORAGE_PINNED_LAYERS.md): deleted layers whose space is still in use.
     * Pure. $holders is session id => number of files on an old home mount.
     */
    public static function evalPinnedLayers(int $mb, int $loops, array $holders): array {
        if ($mb < 512) {
            return self::result(self::STATUS_OK, $loops === 0 ? 'No old layers pin space' : "Old layers pin only $mb MB");
        }
        $who = $holders === []
            ? 'No workspace or mount was found that holds it. The space is expected to free at the next server restart (#455).'
            : count($holders) . ' workspace' . (count($holders) === 1 ? '' : 's') . ' (' . implode(', ', array_slice(array_keys($holders), 0, 6))
                . ') still use an old copy of the home. Restart ' . (count($holders) === 1 ? 'it' : 'them') . ' to free the space.';
        return self::result(self::STATUS_WARN, "Deleted layers still pin $mb MB of the boot drive ($loops loop devices). $who");
    }

    /** Boot-integrity cached sweep: any_critical -> fail, any_warning -> warn, none yet -> ok. */
    public static function evalBootIntegrity(?array $sweep): array {
        if ($sweep === null) {
            return self::result(self::STATUS_OK, 'no sweep cached yet (pre-first-sweep)');
        }
        if (!empty($sweep['any_critical'])) {
            return self::result(self::STATUS_FAIL, 'boot-integrity sweep reports critical entity state');
        }
        if (!empty($sweep['any_warning'])) {
            return self::result(self::STATUS_WARN, 'boot-integrity sweep reports warning entity state');
        }
        $h = (int)($sweep['summary']['healthy'] ?? 0);
        $f = (int)($sweep['summary']['fresh'] ?? 0);
        return self::result(self::STATUS_OK, "sweep clean ($h healthy, $f fresh)");
    }

    /** debug.log > 2× rotation cap -> warn (rotation broken). */
    public static function evalDebugLog(int $sizeBytes, int $maxBytes): array {
        $cap = 2 * max(1, $maxBytes);
        if ($sizeBytes > $cap) {
            return self::result(self::STATUS_WARN, sprintf(
                'debug.log %.1f MB exceeds 2x rotation cap (%.1f MB) — rotation broken?',
                $sizeBytes / 1048576, $cap / 1048576
            ));
        }
        return self::result(self::STATUS_OK, sprintf('debug.log %.1f MB within bounds', $sizeBytes / 1048576));
    }

    /** Client-error budget (R-14): > 10 entries in the last hour -> warn. */
    public static function evalClientErrors(int $countLastHour): array {
        if ($countLastHour > self::CLIENT_ERROR_BUDGET_PER_H) {
            return self::result(self::STATUS_WARN, "$countLastHour client JS errors in the last hour (budget " . self::CLIENT_ERROR_BUDGET_PER_H . '/h)');
        }
        return self::result(self::STATUS_OK, "$countLastHour client error(s) in the last hour");
    }

    /**
     * Push (Nchan) failures (EVENT_PUBLISH_OBSERVABILITY.md R3): the socket
     * missing is worse than any failure count, so it fails first. No status
     * file yet means no publisher has ever failed — ok. More than 5 failures
     * in the last hour is a warn, with the last recorded error attached.
     */
    public static function evalPush(?array $status, bool $socketPresent): array {
        if (!$socketPresent) {
            return self::result(self::STATUS_FAIL, 'nchan unix socket is absent — every publish is failing');
        }
        if ($status === null) {
            return self::result(self::STATUS_OK, 'no push failures recorded');
        }
        $failures = (int) ($status['failures_1h'] ?? 0);
        if ($failures > self::PUSH_FAILURE_BUDGET_PER_H) {
            $lastError = (string) ($status['last_error'] ?? 'unknown');
            return self::result(self::STATUS_WARN, "$failures push failures in the last hour (last: $lastError)");
        }
        return self::result(self::STATUS_OK, "$failures push failure(s) in the last hour");
    }

    /**
     * AGENT_VOICE.md R11: only ever called while tts_url is set (collectVoice()
     * is the gate — see its own doc comment for why the check is ABSENT
     * entirely in browser mode, not merely 'ok'). $status is VoiceService's
     * last-synthesis record (null = engine mode just turned on, nothing
     * attempted yet).
     */
    public static function evalVoice(?array $status): array {
        if ($status === null) {
            return self::result(self::STATUS_OK, 'no synthesis attempted yet');
        }
        if (($status['ok'] ?? false) === true) {
            return self::result(self::STATUS_OK, 'last synthesis succeeded');
        }
        return self::result(self::STATUS_WARN, (string)($status['message'] ?? 'last synthesis failed'));
    }

    /**
     * VOICE_INPUT.md R7: only ever called while stt_url is set (collectVoiceInput()
     * is the gate — the input-side mirror of evalVoice() above). $status is
     * VoiceService's last-transcription record (null = engine mode just turned
     * on, nothing attempted yet).
     */
    public static function evalVoiceInput(?array $status): array {
        if ($status === null) {
            return self::result(self::STATUS_OK, 'no transcription attempted yet');
        }
        if (($status['ok'] ?? false) === true) {
            return self::result(self::STATUS_OK, 'last transcription succeeded');
        }
        return self::result(self::STATUS_WARN, (string)($status['message'] ?? 'last transcription failed'));
    }

    /**
     * HOME_BACKUP.md R10: never FAIL — a stale or missing backup is a warning
     * to act on, not a plugin malfunction. $worstAgeS is the age (seconds) of
     * the OLDEST "last successful snapshot" across every user with one; -1
     * when no user has a last_backup yet (target configured, nothing ran).
     * Threshold: 2x the schedule interval, or 7 days when the schedule is 'off'.
     */
    public static function evalBackup(bool $anyBackup, int $worstAgeS, int $intervalS, string $worstUser): array {
        if (!$anyBackup) {
            return self::result(self::STATUS_WARN, 'no good backup has finished yet', 'backup_never_completed');
        }
        $thresholdS = $intervalS > 0 ? ($intervalS * 2) : (7 * 86400);
        if ($worstAgeS > $thresholdS) {
            $days = round($worstAgeS / 86400, 1);
            $who  = $worstUser !== '' ? "$worstUser's" : 'the';
            return self::result(self::STATUS_WARN, "$who last home backup was $days day(s) ago", 'backup_stale');
        }
        return self::result(self::STATUS_OK, 'the newest home backup is within the expected window', 'backup_recent');
    }

    /**
     * HOME_RESTORE.md R7: pure, unit-testable — given each user's
     * `last_restore` object (or null, as StorageHandler::restoreStatusFor()
     * returns it), the first user whose restore record says `ok:false`, or
     * '' when none failed. A missing/never-run record (null) is never a
     * failure.
     *
     * @param array<string,array|null> $lastRestoreByUser
     */
    public static function firstFailedRestoreUser(array $lastRestoreByUser): string {
        foreach ($lastRestoreByUser as $user => $lastRestore) {
            if (is_array($lastRestore) && ($lastRestore['ok'] ?? true) === false) {
                return (string)$user;
            }
        }
        return '';
    }

    /** Failed non-backup jobs need attention. Backup failures belong on their home card. */
    public static function evalStorageJobs(array $states): array {
        $failedJobs = [];
        $total = 0;
        foreach ($states as $job) {
            if (is_array($job)) {
                if (($job['op'] ?? '') === 'backup') continue;
                $total++;
                if (($job['state'] ?? '') === 'failed') $failedJobs[] = $job;
                continue;
            }
            $total++;
            if ($job === 'failed') $failedJobs[] = ['state' => 'failed'];
        }
        $failed = count($failedJobs);
        if ($failed > 0) {
            return array_merge(self::result(self::STATUS_WARN, "$failed storage job(s) did not finish", 'storage_jobs_failed'), [
                'data' => ['failed_count' => $failed, 'failed_jobs' => $failedJobs],
            ]);
        }
        return self::result(self::STATUS_OK, "$total storage job(s), none failed", 'storage_jobs_ok', ['failed_count' => 0]);
    }

    /**
     * Count ClientError log entries newer than $sinceEpoch in a debug.log tail.
     * Handles both text ("[ts] [ERR!] [ClientError] ...") and JSONL formats. Pure.
     */
    public static function countClientErrors(string $tail, int $sinceEpoch): int {
        $count = 0;
        foreach (explode("\n", $tail) as $line) {
            if (strpos($line, '[ClientError]') === false && strpos($line, '"ctx":"ClientError"') === false) {
                continue;
            }
            $ts = null;
            if (preg_match('/^\[(\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2})\]/', $line, $m)) {
                $ts = strtotime($m[1]);
            } elseif (preg_match('/"ts":"([^"]+)"/', $line, $m)) {
                $ts = strtotime($m[1]);
            }
            if ($ts !== false && $ts !== null && $ts >= $sinceEpoch) {
                $count++;
            }
        }
        return $count;
    }

    // ==================================================================
    // Collectors (cheap I/O — cached files, /proc/mounts, statvfs, globs)
    // ==================================================================

    private static function collectSupervisor(): array {
        $config = ConfigService::getConfig();
        $enabled = (string)($config['supervisor_enabled'] ?? '1') === '1';
        $tick = (int)($config['supervisor_tick_seconds'] ?? 5);
        return self::evalSupervisor($enabled, SupervisorService::isRunning(), SupervisorService::getTickAge(), max(1, $tick), self::testRunActive());
    }

    private static function collectManifest(): array {
        $path = StoragePathResolver::manifestPath();
        $exists = file_exists($path);
        $decoded = null;
        if ($exists) {
            // Mirror readManifest()'s torn-read tolerance (vfat transient zero-byte
            // window) so a concurrent atomic write can't show up as a false FAIL.
            for ($i = 0; $i < 3; $i++) {
                if ($i > 0) usleep(50000);
                $raw = @file_get_contents($path);
                if ($raw === false || $raw === '') continue;
                $decoded = json_decode($raw, true);
                if (is_array($decoded)) break;
            }
        }
        $sweepStates = [];
        $sweep = BootIntegrityService::readCachedSweep();
        foreach (($sweep['sweep'] ?? []) as $entry) {
            if (is_array($entry) && isset($entry['entity'], $entry['state'])) {
                $sweepStates[(string)$entry['entity']] = (string)$entry['state'];
            }
        }
        return self::evalManifest($exists, is_array($decoded) ? $decoded : null, $sweepStates);
    }

    private static function collectMounts(): array {
        // One /proc/mounts read (the cheap findmnt equivalent StorageMountService::
        // isMounted uses) -> active overlay entities; per-entity a single glob
        // answers "has persisted layers".
        $mounts = self::procMounts();
        $mounted = [];
        foreach (self::activeOverlayEntities($mounts, SecretPaths::stateRoot(), AgentRegistry::agentBase()) as $entity) {
            [$type, $user] = explode('/', $entity, 2); // $user is the home user or the agent id
            if ($type === 'home') {
                $mounted[$entity] = self::hasLayers('home', (string)$user, StoragePathResolver::homePersistPath((string)$user));
            } else {
                $mounted[$entity] = self::hasLayers('agent', (string)$user, StoragePathResolver::agentPersistPath());
            }
        }
        return self::evalMounts($mounted, array_keys(LayerManifestService::getAllEntities()), self::testRunActive());
    }

    /**
     * True when a valid test-run marker exists (#892). The file holds one number: the
     * Unix time at which the marker expires. Pure: the file content and the clock are inputs.
     * A missing, empty, non-numeric, past or too-far-future value counts as no marker.
     */
    public static function evalTestRunMarker(?string $content, int $now): bool {
        if ($content === null) return false;
        $v = trim($content);
        if ($v === '' || !ctype_digit($v)) return false;
        $expires = (int)$v;
        return $expires > $now && $expires <= $now + self::TEST_RUN_MAX_S;
    }

    /** Reads the marker file. An unreadable file counts as no marker. */
    public static function testRunActive(): bool {
        $raw = @file_get_contents(self::runtimeDir() . '/' . self::TEST_RUN_MARKER);
        return self::evalTestRunMarker($raw === false ? null : $raw, time());
    }

    /** Path of the kernel mount table. AICLI_PROC_MOUNTS is a test-only hook (a fixture file). */
    private static function procMountsPath(): string {
        $e = getenv('AICLI_PROC_MOUNTS');
        return ($e !== false && $e !== '') ? $e : '/proc/mounts';
    }

    /** The mount table text, or '' when it cannot be read. */
    private static function procMounts(): string {
        $path = self::procMountsPath();
        return is_readable($path) ? (string)@file_get_contents($path) : '';
    }

    /**
     * The entities ("home/<user>", "agent/<id>") that have an overlay mounted, read from
     * mount table text. Pure.
     *
     * A home overlay mounts at <stateRoot>/work/<user>/home.
     *
     * SIDE_BY_SIDE_AGENT_INSTALLS.md Phase 2 (2026-09-09): a migrated agent's overlay
     * mounts at <agentBase>/.versions/<id>/<generation>, not <agentBase>/<id>. Both
     * shapes match (the versioned alternative first, so it never falls through and gets
     * misread as a legacy id) or the audit reports a correctly-mounted, migrated agent
     * as unmounted. Group 1 = versioned id, group 2 = legacy id.
     *
     * @return string[] entity names, homes first, no duplicates
     */
    public static function activeOverlayEntities(string $mounts, string $stateRoot, string $agentBase): array {
        $entities = [];
        $workRoot = preg_quote(rtrim($stateRoot, '/') . '/work', '#');
        if (preg_match_all('#^\S+\s+' . $workRoot . '/([^/\s]+)/home\s+overlay\b#m', $mounts, $m)) {
            foreach ($m[1] as $user) {
                $entities["home/$user"] = true;
            }
        }
        $base = preg_quote($agentBase, '#');
        if (preg_match_all(
            '#^\S+\s+' . $base . '/(?:\.versions/([^/\s]+)/[^/\s]+|([^/\s]+))\s+overlay\b#m',
            $mounts,
            $m,
            PREG_SET_ORDER
        )) {
            foreach ($m as $row) {
                $id = ($row[1] ?? '') !== '' ? $row[1] : ($row[2] ?? '');
                if ($id === '') continue;
                $entities["agent/$id"] = true;
            }
        }
        return array_map('strval', array_keys($entities));
    }

    private static function hasLayers(string $type, string $id, string $persistPath): bool {
        $files = @glob("$persistPath/{$type}_{$id}_*.sqsh");
        return is_array($files) && $files !== [];
    }

    private static function collectDeferMarkers(): array {
        $ages = [];
        $now = time();
        foreach (@glob(self::runtimeDir() . '/.bake_defer_reason_*') ?: [] as $f) {
            $mtime = @filemtime($f);
            if ($mtime !== false) {
                $ages[basename($f)] = max(0, $now - $mtime);
            }
        }
        return self::evalDeferMarkers($ages);
    }

    /**
     * #435 (docs/specs/STORAGE_PINNED_LAYERS.md addendum): the writable layer of a home that lives on
     * the boot drive, when that drive is filling. Pure. $uppers is home id => MB on the boot drive.
     */
    public static function evalHomeUpper(float $bootUsedPct, array $uppers): array {
        $mb = (int)array_sum($uppers);
        if ($bootUsedPct < 70.0 || $mb < 512) {
            return self::result(self::STATUS_OK, sprintf('Boot drive %.0f%% used; home writable layers on it hold %d MB', $bootUsedPct, $mb));
        }
        $names = implode(', ', array_slice(array_keys($uppers), 0, 6));
        return self::result(self::STATUS_WARN, sprintf(
            'The boot drive is %.0f%% used and the writable layer of %s holds %d MB on it. Merge the home to free most of it (Storage tab, Consolidate; this closes open workspaces), or move the writable layer to RAM or move homes off the boot drive.',
            $bootUsedPct, $names, $mb));
    }

    private static function collectHomeUpper(): array {
        $free = self::freePct('/boot');
        $used = $free === null ? 0.0 : 100.0 - $free;
        $mounts = '';
        $homes = [];
        if ($used >= 70.0) {
            $mounts = self::procMounts();
            $homes = @glob(rtrim(SecretPaths::stateRoot(), '/') . '/work/*/home') ?: [];
        }
        return self::homeUpperCheck($used, $mounts, $homes, [self::class, 'duMegabytes']);
    }

    /**
     * #435: the home-upper decision on given facts. Pure except for $sizeMb. Only a home whose
     * overlay writable layer (upperdir) sits on the boot drive (/boot/) is measured, and only
     * while the boot drive is at least 70% used (a measure is a du, so it is skipped below that).
     *
     * @param string[]            $homes  home mount folders, <stateRoot>/work/<user>/home
     * @param callable(string):int $sizeMb size of a folder in MB
     */
    public static function homeUpperCheck(float $bootUsedPct, string $mounts, array $homes, callable $sizeMb): array {
        $uppers = [];
        if ($bootUsedPct >= 70.0) {
            foreach ($homes as $home) {
                $upper = StorageMountService::overlayOptionAt($mounts, $home, 'upperdir');
                if ($upper === null || strpos($upper, '/boot/') !== 0) continue;
                $uppers[basename(dirname($home))] = (int)$sizeMb($upper);
            }
        }
        return self::evalHomeUpper($bootUsedPct, $uppers);
    }

    /** Size of a folder in whole MB (du -sm); 0 when du fails. */
    public static function duMegabytes(string $path): int {
        return (int)trim((string)@shell_exec('du -sm ' . escapeshellarg($path) . ' 2>/dev/null | cut -f1'));
    }

    /**
     * #860 (docs/specs/AGENT_VERSION_HEALTH.md): an agent whose running version differs from
     * the recorded version. $mismatches is a list of {name, recorded, running}. Pure.
     * ONE plain line: the agent, both versions, the way out.
     *
     * @param array<int,array{name:string,recorded:string,running:string}> $mismatches
     */
    public static function evalAgentVersions(array $mismatches): array {
        if ($mismatches === []) {
            return self::result(self::STATUS_OK, 'Every installed agent runs the version that is recorded for it');
        }
        $parts = [];
        foreach (array_slice($mismatches, 0, 3) as $m) {
            $parts[] = sprintf('%s runs version %s, which is older than version %s that the Agent Store shows',$m['name'], $m['running'], $m['recorded']);
        }
        $more = count($mismatches) - count($parts);
        $line = implode('; ', $parts) . ($more > 0 ? sprintf(' (and %d more)', $more) : '');
        return self::result(self::STATUS_WARN, $line
            . '. An old writable layer can hide the new version. Choose Reinstall for the agent in the Agent Store. When the agent mounts the new version, the plugin sets the old writable layer aside and removes it after seven days.');
    }

    /** "v1.2.3" and "1.2.3" are the same version. */
    private static function plainVersion(string $v): string {
        $v = trim($v);
        return ($v !== '' && ($v[0] === 'v' || $v[0] === 'V')) ? substr($v, 1) : $v;
    }

    /**
     * #860: true when the activation of a newer layer is still to come, so a different running
     * version is expected: the active generation does not start with the newest layer's name.
     * An empty name (no versioned layout, or no layer) says nothing is pending. Pure.
     */
    public static function activationPending(string $activeGen, string $newestLayerStem): bool {
        if ($activeGen === '' || $newestLayerStem === '') return false;
        return strncmp($activeGen, $newestLayerStem, strlen($newestLayerStem)) !== 0;
    }

    /**
     * #860: the agents whose mounted program folder holds an OLDER version than versions.json
     * records. Only an npm agent has a cheap and reliable source: the package.json that the
     * install itself reads for the record (a single-binary agent has none, so it is not checked).
     * Reads one small file per agent. Changes nothing.
     *
     * @param array<string,array{name:string,package:string}> $agents id => name and npm package
     * @param array<string,mixed> $versions  the content of versions.json
     * @param string $base                   the folder with one folder per agent (agents/)
     * @param array<int,string> $skip        agent ids whose activation or install is still to come
     * @return array<int,array{name:string,recorded:string,running:string}>
     */
    public static function agentVersionMismatches(array $agents, array $versions, string $base, array $skip = []): array {
        $out = [];
        foreach ($agents as $id => $a) {
            $pkg = (string)($a['package'] ?? '');
            if ($pkg === '' || in_array($id, $skip, true)) continue;
            $entry = $versions[$id] ?? null;
            $recorded = is_array($entry) ? (string)($entry['installed'] ?? '') : (is_string($entry) ? $entry : '');
            if (in_array($recorded, ['', '0.0.0', 'unknown', 'installed'], true)) continue;
            $json = @file_get_contents(rtrim($base, '/') . "/$id/node_modules/$pkg/package.json");
            $d = is_string($json) ? json_decode($json, true) : null;
            $running = is_array($d) ? (string)($d['version'] ?? '') : '';
            if ($running === '' || !AgentRegistry::isSafeVersionString($running)) continue;
            // Only an OLDER running version is a fault. A newer one is an agent that updated itself
            // (the version drift self-heal records it), and a staged install binds the new
            // generation before it records the version.
            if (version_compare(self::plainVersion($running), self::plainVersion($recorded), '>=')) continue;
            $out[] = ['name' => (string)($a['name'] ?? $id), 'recorded' => $recorded, 'running' => $running];
        }
        return $out;
    }

    private static function collectAgentVersions(): array {
        $agents = [];
        foreach (AgentRegistry::getDefaultAgents() as $id => $agent) {
            $pkg = VersionCheckService::npmPackageOf($agent);
            if ($pkg !== '') $agents[(string)$id] = ['name' => (string)($agent['name'] ?? $id), 'package' => $pkg];
        }
        $persist = rtrim(StoragePathResolver::agentPersistPath(), '/');
        $skip = [];
        $installing = PendingAgentUpgradeService::runningInstallIds();
        foreach (array_keys($agents) as $id) {
            // An install or upgrade for this agent runs now (install-bg worker): the mount and the record move in steps.
            if (in_array($id, $installing, true)) {
                $skip[] = $id;
                continue;
            }
            if (is_file(UpgradeRelaunchService::pendingActivationPath($id)) || PendingAgentUpgradeService::read($id) !== []) {
                $skip[] = $id;
                continue;
            }
            // A newer layer that is baked but not active yet: the running version is the older one on purpose.
            $layers = glob($persist . '/agent_' . $id . '_*.sqsh') ?: [];
            if ($layers === []) continue;
            usort($layers, static fn($a, $b) => (@filemtime($b) ?: 0) <=> (@filemtime($a) ?: 0));
            if (self::activationPending(AgentRegistry::activeGenerationOf($id), basename($layers[0], '.sqsh'))) $skip[] = $id;
        }
        return self::evalAgentVersions(self::agentVersionMismatches(
            $agents, AgentRegistry::getVersions(), AgentRegistry::agentBase(), $skip));
    }

    private static function collectPinnedLayers(): array {
        $p = PinnedLayersService::pinned();
        // Look for holders only when the pinned size is worth a warning: it scans /proc.
        $holders = $p['mb'] >= 512 ? PinnedLayersService::staleHomeHolders() : [];
        return self::evalPinnedLayers($p['mb'], $p['loops'], $holders);
    }

    private static function collectDiskSpace(): array {
        return self::evalDiskSpace(self::freePct('/boot'), self::usedPct('/tmp'));
    }

    private static function freePct(string $path): ?float {
        $total = @disk_total_space($path);
        $free  = @disk_free_space($path);
        if ($total === false || $free === false || $total <= 0) return null;
        return ($free / $total) * 100.0;
    }

    private static function usedPct(string $path): ?float {
        $free = self::freePct($path);
        return $free === null ? null : (100.0 - $free);
    }

    private static function collectDebugLog(): array {
        $logFile = (getenv('AICLI_DEBUG_LOG_DIR') ?: SecretPaths::stateRoot()) . '/debug.log';
        $size = is_file($logFile) ? (int)(@filesize($logFile) ?: 0) : 0;
        return self::evalDebugLog($size, self::debugLogMaxBytes());
    }

    private static function debugLogMaxBytes(): int {
        $env = getenv('AICLI_DEBUG_LOG_MAX_BYTES');
        if ($env !== false && is_numeric($env) && (int)$env > 0) {
            return (int)$env;
        }
        $raw = ConfigService::getConfig()['debug_log_max_bytes'] ?? LogService::DEFAULT_MAX_BYTES;
        return (is_numeric($raw) && (int)$raw > 0) ? (int)$raw : LogService::DEFAULT_MAX_BYTES;
    }

    private static function collectClientErrors(): array {
        $logFile = (getenv('AICLI_DEBUG_LOG_DIR') ?: SecretPaths::stateRoot()) . '/debug.log';
        $tail = self::tailBytes($logFile, self::CLIENT_ERROR_TAIL_BYTES);
        return self::evalClientErrors(self::countClientErrors($tail, time() - 3600));
    }

    /** Last $bytes of a file via fseek — never loads the full log. */
    private static function tailBytes(string $path, int $bytes): string {
        if (!is_file($path) || !is_readable($path)) return '';
        $size = (int)(@filesize($path) ?: 0);
        if ($size === 0) return '';
        $fh = @fopen($path, 'r');
        if ($fh === false) return '';
        if ($size > $bytes) {
            @fseek($fh, $size - $bytes);
        }
        $data = (string)@stream_get_contents($fh);
        @fclose($fh);
        return $data;
    }

    private static function collectStorageJobs(): array {
        return self::evalStorageJobs(SupervisorService::listJobs(false));
    }

    /** Reads NchanService's shared push.status.json (its own path/socket test hooks apply here too). */
    private static function collectPush(): array {
        $path = NchanService::statusPath();
        $status = null;
        if (is_file($path)) {
            $decoded = json_decode((string) @file_get_contents($path), true);
            $status = is_array($decoded) ? $decoded : null;
        }
        return self::evalPush($status, file_exists(NchanService::socketPath()));
    }

    /**
     * AGENT_VOICE.md R11: null (never a check entry, not even 'ok') while
     * tts_url is empty — browser-speech mode has no engine to be unhealthy.
     * Reads VoiceService's own status.json, the same tmpfs status file
     * VoiceService::speak() writes after every engine attempt.
     */
    private static function collectVoice(): ?array {
        $config = ConfigService::getConfig();
        $ttsUrl = trim((string)($config['tts_url'] ?? ''));
        if ($ttsUrl === '') {
            return null;
        }
        $path = VoiceService::statusPath();
        $status = null;
        if (is_file($path)) {
            $decoded = json_decode((string) @file_get_contents($path), true);
            $status = is_array($decoded) ? $decoded : null;
        }
        return self::evalVoice($status);
    }

    /**
     * VOICE_INPUT.md R7: null (never a check entry, not even 'ok') while
     * stt_url is empty — browser-recognition mode has no engine to be
     * unhealthy. Reads VoiceService's own sttStatusPath(), the tmpfs status
     * file VoiceService::transcribe() writes after every engine attempt.
     */
    private static function collectVoiceInput(): ?array {
        $config = ConfigService::getConfig();
        $sttUrl = trim((string)($config['stt_url'] ?? ''));
        $streamUrl = trim((string)($config['stt_stream_url'] ?? ''));
        if ($sttUrl === '' && $streamUrl === '') {
            return null;
        }
        // VOICE_LIVE_ENGINE.md R7 (#731): with a live engine set, the newest of the two
        // records (live session, piece transcription) says how dictation went last.
        $status = null;
        $paths = [];
        if ($sttUrl !== '') $paths[] = VoiceService::sttStatusPath();
        if ($streamUrl !== '') $paths[] = VoiceService::sttLiveStatusPath();
        foreach ($paths as $path) {
            if (!is_file($path)) continue;
            $decoded = json_decode((string) @file_get_contents($path), true);
            if (is_array($decoded) && ($status === null || (int)($decoded['at'] ?? 0) > (int)($status['at'] ?? 0))) {
                $status = $decoded;
            }
        }
        return self::evalVoiceInput($status);
    }

    /**
     * HOME_BACKUP.md R10, per home since #287: null (never a check entry)
     * while NO home has a backup folder. Otherwise each home with a folder is
     * judged against its OWN schedule and the worst verdict wins, so one
     * neglected home's stale backup is never hidden by a healthy one. Reads
     * StorageHandler::backupStatusFor() — the SAME per-user object
     * `get_storage_status`'s `last_backup` field carries.
     */
    private static function collectBackup(?array $users = null): ?array {
        $config = ConfigService::getConfig();

        require_once __DIR__ . '/../handlers/StorageHandler.php';
        require_once __DIR__ . '/UtilityService.php';
        require_once __DIR__ . '/HomeBackupSettingsService.php';
        // $users is a test seam: null reads the Unraid users from /etc/passwd.
        if ($users === null) {
            $users = UtilityService::getUnraidUsers();
        }
        if (empty($users)) {
            $users = [(string)($config['user'] ?? 'root')];
        }

        $perHome = [];
        $lastRestoreByUser = [];
        $failedBackupJobs = self::failedBackupJobsByHome();
        $secretChecks = self::backupSecretFailuresByHome();
        $backupFailures = self::backupFailureEventsByHome();
        foreach ($users as $u) {
            $u = (string)$u;
            if (!HomeBackupSettingsService::validUser($u)) continue;
            $settings = HomeBackupSettingsService::peek($u); // never writes
            if (trim((string)$settings['target']) === '') continue;
            $status = \AICliAgents\Handlers\StorageHandler::backupStatusFor($u);
            $last = $status['last_backup'] ?? null;
            $ageS = -1;
            $lastAt = null;
            if (is_array($last)) {
                $at = strtotime((string)($last['at'] ?? ''));
                if ($at !== false) {
                    $ageS = max(0, time() - $at);
                    $lastAt = (string)($last['at'] ?? '');
                }
            }
            $schedule = (string)($settings['schedule'] ?? 'off');
            $lastRun = is_array($status['last_run'] ?? null) ? $status['last_run'] : null;
            $failedJob = $failedBackupJobs[$u] ?? null;
            $failureEvent = $backupFailures[$u] ?? null;
            if ($failedJob === null) {
                $failedJob = $failureEvent;
            } elseif (is_array($failedJob) && is_array($failureEvent)) {
                if (trim((string)($failedJob['reason'] ?? '')) === '' && trim((string)($failureEvent['reason'] ?? '')) !== '') {
                    $failedJob['reason'] = $failureEvent['reason'];
                }
                if (empty($failedJob['at'])) $failedJob['at'] = $failureEvent['at'] ?? '';
            }
            if (is_array($failedJob) && $lastAt !== null) {
                $lastGoodEpoch = strtotime($lastAt);
                $failedEpoch = self::timestampEpoch($failedJob['at'] ?? null);
                if ($lastGoodEpoch !== false && $failedEpoch > 0 && $failedEpoch <= $lastGoodEpoch) $failedJob = null;
            }
            if ($failedJob === null && is_array($lastRun) && empty($lastRun['ok'])) {
                $failedJob = ['reason' => (string)($lastRun['cause'] ?? 'unknown'), 'at' => (string)($lastRun['at'] ?? '')];
            }
            $secretCheck = $secretChecks[$u] ?? null;
            if (is_array($secretCheck) && $lastAt !== null) {
                $lastGoodEpoch = strtotime($lastAt);
                $secretEpoch = self::timestampEpoch($secretCheck['at'] ?? null);
                if ($lastGoodEpoch !== false && $secretEpoch > 0 && $secretEpoch <= $lastGoodEpoch) $secretCheck = null;
            }
            $perHome[$u] = [
                'ageS' => $ageS,
                'intervalS' => self::backupScheduleIntervalSeconds($schedule),
                'lastBackupAt' => $lastAt,
                'schedule' => $schedule,
                'nextTry' => self::nextBackupTry($schedule),
                'lastRun' => $lastRun,
                'running' => is_array($status['running'] ?? null),
                'failedJob' => $failedJob,
                'secretCheck' => $secretCheck,
                'backupPath' => (string)($last['path'] ?? ''),
            ];
            $restoreStatus = \AICliAgents\Handlers\StorageHandler::restoreStatusFor($u);
            $lastRestoreByUser[$u] = $restoreStatus['last_restore'] ?? null;
        }
        if (empty($perHome)) {
            return null;
        }

        // HOME_RESTORE.md R7: a failed restore is a warn cause of its own,
        // independent of the backup-age check below.
        $restoreFailedUser = self::firstFailedRestoreUser($lastRestoreByUser);
        if ($restoreFailedUser !== '') {
            $backupCheck = self::evalBackupPerHome($perHome);
            $backupCheck['data']['restore_failed_user'] = $restoreFailedUser;
            if (($backupCheck['status'] ?? '') === self::STATUS_OK) {
                $backupCheck['status'] = self::STATUS_WARN;
                $backupCheck['code'] = 'restore_failed';
                $backupCheck['message'] = 'a home restore did not finish';
            }
            return $backupCheck;
        }
        return self::evalBackupPerHome($perHome);
    }

    /**
     * #287: pure — each home judged by evalBackup() against its own schedule
     * interval. Each stale home stays in the returned data for its own card.
     *
     * @param array<string,array{ageS:int,intervalS:int}> $perHome ageS -1 = never backed up
     */
    public static function evalBackupPerHome(array $perHome): array {
        $homes = [];
        foreach ($perHome as $user => $h) {
            $ageS = (int)($h['ageS'] ?? -1);
            $intervalS = (int)($h['intervalS'] ?? 0);
            $thresholdS = $intervalS > 0 ? $intervalS * 2 : 7 * 86400;
            $never = $ageS < 0;
            // A home with no schedule and no backup is the person's choice: no card.
            $stale = $never ? (string)($h['schedule'] ?? '') !== 'off' : $ageS > $thresholdS;
            $homes[(string)$user] = array_merge($h, [
                'ageS' => $ageS,
                'intervalS' => $intervalS,
                'stale' => $stale,
                'code' => $never ? 'backup_never_completed' : ($stale ? 'backup_stale' : 'backup_recent'),
            ]);
        }
        $staleHomes = array_filter($homes, static function ($home) { return !empty($home['stale']); });
        $firstStaleUser = $staleHomes === [] ? '' : (string)array_key_first($staleHomes);
        $code = $staleHomes === [] ? 'backup_recent' : (($staleHomes[$firstStaleUser]['ageS'] ?? -1) < 0
            ? 'backup_never_completed' : 'backup_stale');
        if ($staleHomes === []) {
            $message = 'the newest home backup is within the expected window';
        } elseif (($staleHomes[$firstStaleUser]['ageS'] ?? -1) < 0) {
            $message = 'backup for ' . $firstStaleUser . ' needs attention';
        } else {
            $days = round((int)$staleHomes[$firstStaleUser]['ageS'] / 86400, 1);
            $message = $firstStaleUser !== '' ? "$firstStaleUser's last home backup was $days day(s) ago" : "the last home backup was $days day(s) ago";
        }
        return array_merge(self::result($staleHomes === [] ? self::STATUS_OK : self::STATUS_WARN,
            $message, $code),
            ['data' => ['homes' => $homes]]);
    }

    /**
     * WORKSPACE_FAVOURITES.md R1: null (never a check entry) while
     * favourites.json has never been renamed aside as corrupt. A cheap glob
     * (FavouritesService::corruptFileExists()) — no read of the file itself.
     */
    /**
     * STORAGE_OUTSIDE_BOOT_CONFIG.md R4 (#1090): warn while home or agent storage is under /boot/config. The Unraid
     * API polls every folder there; after a reboot it can take so long to start that the array waits for it.
     * Pure. Returns null (no check) when both paths are outside /boot/config.
     */
    public static function evalStorageLocation(string $homePath, string $agentPath, ?array $notice = null): ?array {
        $kinds = [];
        if (SecretPaths::isUnderBootConfig($homePath)) $kinds[] = 'homes';
        if (SecretPaths::isUnderBootConfig($agentPath)) $kinds[] = 'agents';
        if ($kinds === []) return null;
        // R7 (#1549): the same words as the Storage tab. Data in plain folders is renamed by itself at the next server start.
        $notice = $notice ?? StorageRenameNotice::forConfig(['home_storage_path' => $homePath, 'agent_storage_path' => $agentPath]);
        $text = is_array($notice) && $notice['auto'] ? $notice['text'] : (is_array($notice) && str_contains($notice['text'], 'could not rename') ? $notice['text']
            : 'Plugin storage (' . implode(' and ', $kinds) . ') is in '
            . SecretPaths::bootConfigRoot() . '. After a reboot the Unraid API can take very long to start, and the array waits for it. '
            . 'Move it to ' . SecretPaths::bootStorageRoot() . ' on the Storage tab.');
        return array_merge(self::result(self::STATUS_WARN, $text, 'storage_location'), [
            'data' => ['home_path' => $homePath, 'agent_path' => $agentPath, 'kinds' => $kinds,
                'recommended_path' => SecretPaths::bootStorageRoot()],
        ]);
    }

    private static function collectFavourites(): ?array {
        if (!FavouritesService::corruptFileExists()) {
            return null;
        }
        return self::result(self::STATUS_WARN, 'favourites file was corrupt and set aside');
    }

    /** 'daily:HH:MM' -> a day; 'weekly:D:HH:MM' -> a week; 'off'/anything else -> 0 (no schedule). */
    private static function backupScheduleIntervalSeconds(string $schedule): int {
        if (strncmp($schedule, 'daily:', 6) === 0) return 86400;
        if (strncmp($schedule, 'weekly:', 7) === 0) return 7 * 86400;
        return 0;
    }

    /** The next local scheduled backup, or an empty string when the schedule is off or invalid. */
    public static function nextBackupTry(string $schedule, ?int $now = null): string {
        $now ??= time();
        $zone = new \DateTimeZone(date_default_timezone_get());
        $current = (new \DateTimeImmutable('@' . $now))->setTimezone($zone);
        if (preg_match('/^daily:([01]\d|2[0-3]):([0-5]\d)$/D', $schedule, $m) === 1) {
            $next = $current->setTime((int)$m[1], (int)$m[2]);
            if ($next <= $current) $next = $next->modify('+1 day');
            if ($next->format('Y-m-d') === $current->format('Y-m-d')) $when = 'today';
            elseif ($next->format('Y-m-d') === $current->modify('+1 day')->format('Y-m-d')) $when = 'tomorrow';
            else $when = $next->format('l');
            return $when . ' at ' . $next->format('H:i');
        }
        if (preg_match('/^weekly:([0-6]):([01]\d|2[0-3]):([0-5]\d)$/D', $schedule, $m) === 1) {
            $targetDay = (int)$m[1];
            $days = ($targetDay - (int)$current->format('w') + 7) % 7;
            $next = $current->setTime((int)$m[2], (int)$m[3])->modify('+' . $days . ' days');
            if ($next <= $current) $next = $next->modify('+7 days');
            if ($next->format('Y-m-d') === $current->format('Y-m-d')) $when = 'today';
            elseif ($next->format('Y-m-d') === $current->modify('+1 day')->format('Y-m-d')) $when = 'tomorrow';
            else $when = $next->format('l');
            return $when . ' at ' . $next->format('H:i');
        }
        return '';
    }

    /** Build the plain-language cards for the health report and Activity tray. Pure. */
    public static function cardsForResult(array $result): array {
        $cards = [];
        $checks = is_array($result['checks'] ?? null) ? $result['checks'] : [];
        foreach ($checks as $name => $check) {
            if (!is_array($check) || ($check['status'] ?? self::STATUS_WARN) === self::STATUS_OK || !empty($check['test_run'])) continue;
            $data = is_array($check['data'] ?? null) ? $check['data'] : [];
            if ($name === 'backup' && is_array($data['homes'] ?? null)) {
                $multiHome = count($data['homes']) > 1;
                foreach ($data['homes'] as $user => $home) {
                    if (!is_array($home) || empty($home['stale'])) continue;
                    $cards[] = self::backupCard((string)$user, $home, $multiHome);
                }
                if (!empty($data['restore_failed_user'])) {
                    $user = (string)$data['restore_failed_user'];
                    $cards[] = [
                        'id' => 'health_restore_' . self::safeCardPart($user), 'tone' => 'attention',
                        'title' => 'The restore of ' . ($user === 'root' ? 'your home' : 'the home of ' . $user) . ' did not finish',
                        'text' => 'The home could not be restored. Check the restore details before you try again.',
                        'details' => [['label' => 'Home', 'value' => $user]], 'action' => '', 'user' => $user,
                        'status' => self::STATUS_WARN, 'risk' => 1, 'code' => 'restore_failed',
                    ];
                }
                continue;
            }
            if ($name === 'backup') continue; // an older cache has no per-home evidence; do not invent a card
            $cards[] = self::checkCard((string)$name, $check);
        }
        return $cards;
    }

    /** Dismissal policy is pure so the seven-day and risk-growth rules stay explicit. */
    public static function cardMayReappear(array $card, array $state, int $now): bool {
        $dismissedAt = (int)($state['dismissed_at'] ?? 0);
        if ($dismissedAt <= 0) return true;
        if (strpos((string)($card['id'] ?? ''), 'health_backup_') === 0) {
            return $now - $dismissedAt >= 7 * 86400;
        }
        return (int)($card['risk'] ?? 1) > (int)($state['dismissed_risk'] ?? 0);
    }

    public static function toneLabel(string $tone): string {
        return $tone === 'suggestion' ? 'Suggestion' : ($tone === 'attention' ? 'Needs attention' : '');
    }

    private static function backupCard(string $user, array $home, bool $multiHome): array {
        $ageS = (int)($home['ageS'] ?? -1);
        $never = $ageS < 0;
        $days = max(1, (int)floor(max(0, $ageS) / 86400));
        $homeName = (!$multiHome && $user === 'root') ? 'your home' : 'the home of ' . $user;
        $title = $never
            ? ((!$multiHome && $user === 'root') ? 'Your home has no backup yet' : 'The home of ' . $user . ' has no backup yet')
            : 'No backup of ' . $homeName . ' for ' . $days . ' day' . ($days === 1 ? '' : 's');
        $sentences = [];
        if ($never) {
            $sentences[] = 'If the disk fails, you lose your chats and settings.';
        } else {
            $at = strtotime((string)($home['lastBackupAt'] ?? ''));
            if ($at !== false) {
                $last = self::localTimeText($at);
                $sentences[] = 'The last good backup is from ' . $last . '.';
            }
            $sentences[] = 'If the disk fails, you lose the changes since then.';
        }
        $failedJob = is_array($home['failedJob'] ?? null) ? $home['failedJob'] : null;
        $secretCheck = is_array($home['secretCheck'] ?? null) ? $home['secretCheck'] : null;
        // One cause in the text: the secret check when it stopped this try, else the failed job. Both are in the details.
        if ($failedJob !== null || $secretCheck !== null) {
            $checkAt = self::timestampEpoch($secretCheck['at'] ?? null);
            $jobAt = self::timestampEpoch($failedJob['at'] ?? null);
            $useCheck = $secretCheck !== null && ($failedJob === null || $checkAt <= 0 || $jobAt <= 0 || $jobAt - $checkAt < 6 * 3600);
            $cause = $useCheck ? self::causeText((string)($secretCheck['error'] ?? ''))
                : self::causeText((string)($failedJob['reason'] ?? $failedJob['cause'] ?? ''));
            $sentences[] = $cause === self::causeText('') ? 'The last try did not finish. ' . $cause
                : 'The last try did not finish: ' . lcfirst($cause);
        }
        if (!empty($home['running'])) {
            $sentences[] = 'A backup is running now.';
        } elseif (($nextTry = trim((string)($home['nextTry'] ?? ''))) !== '') {
            $sentences[] = 'The next try is ' . $nextTry . '.';
        }
        $details = [
            ['label' => 'Home', 'value' => $user],
            ['label' => 'Last good backup', 'value' => $never ? 'None' : (self::localTimeText($home['lastBackupAt'] ?? null) ?: 'Time not recorded')],
        ];
        if ($failedJob !== null) {
            $details[] = ['label' => 'Last try', 'value' => self::localTimeText($failedJob['at'] ?? null) ?: 'Time not recorded'];
            $details[] = ['label' => 'Result', 'value' => 'The backup did not finish'];
            $causeCode = (string)($failedJob['reason'] ?? $failedJob['cause'] ?? '');
            $details[] = ['label' => 'Cause', 'value' => self::causeText($causeCode)];
            $details[] = ['label' => 'Cause code', 'value' => $causeCode !== '' ? $causeCode : 'unknown'];
        }
        if ($secretCheck !== null) {
            $secretCode = (string)($secretCheck['error'] ?? '');
            $details[] = ['label' => 'Secret check time', 'value' => self::localTimeText($secretCheck['at'] ?? null) ?: 'Time not recorded'];
            $details[] = ['label' => 'Secret check result', 'value' => 'The check did not finish'];
            $details[] = ['label' => 'Secret check cause', 'value' => self::causeText($secretCode)];
            $details[] = ['label' => 'Secret check code', 'value' => $secretCode !== '' ? $secretCode : 'unknown'];
            if (!empty($secretCheck['file'])) $details[] = ['label' => 'File', 'value' => (string)$secretCheck['file'], 'mono' => true];
        }
        if (!empty($home['backupPath'])) $details[] = ['label' => 'Backup folder', 'value' => (string)$home['backupPath'], 'mono' => true];
        return [
            'id' => 'health_backup_' . self::safeCardPart($user), 'tone' => 'attention', 'title' => $title,
            'text' => implode(' ', array_slice($sentences, 0, 4)), 'details' => $details,
            'action' => !empty($home['running']) ? '' : 'backup_now', 'user' => $user,
            'status' => self::STATUS_WARN, 'risk' => 1, 'code' => (string)($home['code'] ?? ($never ? 'backup_never_completed' : 'backup_stale')),
        ];
    }

    public static function causeText(string $cause): string {
        return [
            'supervisor_restart' => 'The plugin restarted before the backup finished.',
            'scrub_deadline_exceeded' => 'The check for saved secrets took too long.',
            'secret_guard_failed' => 'The check for saved secrets did not finish.',
            'secret_guard_sqlite_copy_failed' => 'A saved database could not be checked.',
            'target_not_ready' => 'The backup drive was not ready.',
            'target_unavailable' => 'The backup drive was not available.',
            'rsync_failed' => 'The home could not be copied to the backup drive.',
            'verify_failed' => 'The copied files did not pass the check.',
            'bake_failed' => 'The home could not be prepared for backup.',
            'secret_found' => 'The check found saved secrets in the home.',
            'unknown' => 'The cause is not known.',
            '' => 'The cause is not known.',
        ][$cause] ?? 'The cause is not known.';
    }

    private static function checkCard(string $name, array $check): array {
        $status = (string)($check['status'] ?? self::STATUS_WARN);
        $data = is_array($check['data'] ?? null) ? $check['data'] : [];
        $labels = [
            'supervisor' => ['The background service needs attention', 'The service that runs background work may have stopped. Check the Debug Console.'],
            'manifest' => ['The workspace list needs attention', 'The plugin could not confirm the saved workspace list. Check the Debug Console.'],
            'mounts' => ['Workspace storage needs attention', 'The plugin found a difference between saved and mounted workspace storage. Review the Storage page.'],
            'defer_markers' => ['A storage task is waiting', 'A storage task has waited longer than expected. Read its Activity card.'],
            'disk_space' => ['Server storage is running low', 'The boot drive or temporary storage has little free space. Free space before you start more work.'],
            'boot_integrity' => ['Saved workspace data needs attention', 'A check found a problem with saved workspace data. Review the health details before you start it.'],
            'debug_log' => ['The plugin log needs attention', 'The plugin log has grown beyond its normal size. Open the Debug Console and review it.'],
            'client_errors' => ['The page has reported errors', 'Reload the page. If the errors return, open the Debug Console.'],
            'storage_jobs' => ['A storage task did not finish', 'Read the failed task in the Activity tray before you try it again.'],
            'push' => ['Live updates are not reaching this page', 'Reload the page and check the connection to the server.'],
            'pinned_layers' => ['Old workspace files use boot drive space', 'Review Boot disk space and remove old versions that no workspace uses.'],
            'home_upper' => ['Home storage uses boot drive space', 'Review the Storage page and move the home storage if needed.'],
            'agent_versions' => ['An agent update is available', 'Open the Agent Store and update the agent.'],
            'voice' => ['Speech is not available', 'Check the speech settings and the service connection.'],
            'voice_input' => ['Voice input is not available', 'Check the voice input settings and the service connection.'],
            'favourites' => ['Workspace favourites need attention', 'The plugin set aside a damaged favourites file. Review the workspace list.'],
            'home_cache_ram' => ['A home cache uses server memory', 'Review the Storage settings and free memory if workspaces slow down.'],
        ];
        [$title, $text] = $labels[$name] ?? ['A health check needs attention', 'The check found something that needs attention. Open the Debug Console and review its details.'];
        if ($name === 'storage_location') {
            $title = 'Your server can start slowly after a reboot';
            $text = 'The plugin keeps its files in a folder that Unraid reads at each start. Move them to the recommended folder on the same drive.';
        }
        $details = [['label' => 'Check', 'value' => $name], ['label' => 'Result', 'value' => (string)($check['message'] ?? '')]];
        if (isset($check['code']) && (string)$check['code'] !== '') $details[] = ['label' => 'Cause code', 'value' => (string)$check['code']];
        foreach ($data as $key => $value) {
            if (is_scalar($value) || $value === null) $shown = (string)($value ?? '');
            elseif (is_array($value) && array_filter($value, 'is_scalar') === $value && array_is_list($value)) $shown = implode(', ', $value);
            else $shown = (string)json_encode($value, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
            $label = ['home_path' => 'Homes folder', 'agent_path' => 'Agents folder', 'recommended_path' => 'Recommended folder', 'kinds' => 'Files to move'][$key]
                ?? ucfirst(str_replace('_', ' ', (string)$key));
            if ($shown !== '') $details[] = ['label' => $label, 'value' => $shown, 'mono' => strpos($shown, '/') !== false];
        }
        return [
            'id' => 'health_' . self::safeCardPart($name), 'tone' => $name === 'storage_location' ? 'suggestion' : 'attention',
            'title' => $title, 'text' => $text, 'details' => $details,
            'action' => $name === 'storage_location' ? 'open_storage' : '', 'status' => $status,
            'risk' => $status === self::STATUS_FAIL ? 2 : ($name === 'storage_location' ? 0 : 1),
            'code' => (string)($check['code'] ?? $name),
        ];
    }

    private static function safeCardPart(string $value): string {
        $safe = preg_replace('/[^A-Za-z0-9_-]/', '_', $value) ?? '';
        return trim(substr($safe, 0, 64), '_') ?: 'unknown';
    }

    private static function timestampEpoch($value): int {
        if (is_numeric($value)) {
            $number = (int)$value;
            return $number > 20000000000 ? (int)floor($number / 1000) : $number;
        }
        $parsed = strtotime((string)$value);
        return $parsed === false ? 0 : $parsed;
    }

    private static function localTimeText($value): string {
        $epoch = self::timestampEpoch($value);
        if ($epoch <= 0) return '';
        return (new \DateTimeImmutable('@' . $epoch))->setTimezone(new \DateTimeZone(date_default_timezone_get()))->format('D j M, H:i');
    }

    /** Failed supervisor backup jobs, newest per home. */
    private static function failedBackupJobsByHome(): array {
        $out = [];
        foreach (SupervisorService::listJobs(false) as $job) {
            if (!is_array($job) || ($job['op'] ?? '') !== 'backup' || ($job['state'] ?? '') !== 'failed') continue;
            $user = '';
            if (preg_match('#^home/([^/]+)$#D', (string)($job['entity'] ?? ''), $m) === 1) $user = $m[1];
            if ($user === '') $user = (string)($job['id'] ?? '');
            if ($user === '') continue;
            if (!isset($out[$user])) {
                $out[$user] = [
                    'reason' => (string)($job['reason'] ?? ''),
                    'at' => (string)($job['finished_at'] ?? $job['updated_at'] ?? $job['queued_at'] ?? ''),
                ];
            }
        }
        return $out;
    }

    /** How many events back the cause of a failed backup is looked for (a busy server writes hundreds a day). */
    private const CAUSE_EVENTS = 5000;

    /** Latest failed backup event per home; its data holds the recorded cause. */
    private static function backupFailureEventsByHome(): array {
        if (!class_exists(EventLedger::class)) return [];
        try {
            $head = EventLedger::committedHeadSeq();
            $read = EventLedger::read(max(0, $head - self::CAUSE_EVENTS), 500, static function ($event) {
                return is_array($event) && ($event['kind'] ?? '') === 'storage.backup.failed';
            });
            $out = [];
            foreach (($read['events'] ?? []) as $event) {
                $subject = is_array($event['subject'] ?? null) ? $event['subject'] : [];
                $user = (string)($subject['user'] ?? '');
                if ($user === '' && ($subject['type'] ?? '') === 'home') $user = (string)($subject['id'] ?? '');
                if ($user === '') continue;
                $data = is_array($event['data'] ?? null) ? $event['data'] : [];
                $out[$user] = ['reason' => (string)($data['cause'] ?? ''), 'at' => (string)($event['ts'] ?? '')];
            }
            return $out;
        } catch (\Throwable $e) {
            return [];
        }
    }

    /** Latest failed backup secret check per home. It creates no Activity row of its own. */
    private static function backupSecretFailuresByHome(): array {
        if (!class_exists(EventLedger::class)) return [];
        try {
            $head = EventLedger::committedHeadSeq();
            $read = EventLedger::read(max(0, $head - self::CAUSE_EVENTS), 500, static function ($event) {
                if (!is_array($event) || ($event['kind'] ?? '') !== 'secret_guard.scrubbed') return false;
                $data = is_array($event['data'] ?? null) ? $event['data'] : [];
                return ($data['scope'] ?? '') === 'backup' && empty($data['ok']);
            });
            $out = [];
            foreach (($read['events'] ?? []) as $event) {
                $data = is_array($event['data'] ?? null) ? $event['data'] : [];
                $user = (string)($data['user'] ?? '');
                if ($user === '') continue;
                $skipped = is_array($data['skipped'] ?? null) ? $data['skipped'] : [];
                $out[$user] = ['error' => (string)($data['error'] ?? ''), 'file' => (string)($skipped[0] ?? ''), 'at' => (string)($event['ts'] ?? '')];
            }
            return $out;
        } catch (\Throwable $e) {
            return [];
        }
    }

    /** Reconcile sticky Activity rows with the current health conditions and dismissals. */
    private static function syncCardLifecycle(array $cards): void {
        if (!class_exists(ActivityService::class)) return;
        $dir = self::runtimeDir();
        if (!is_dir($dir) && !@mkdir($dir, 0700, true)) return;
        $lock = @fopen($dir . '/health.cards.lock', 'c');
        if ($lock === false) return;
        $deadline = microtime(true) + 0.5;
        while (!@flock($lock, LOCK_EX | LOCK_NB)) {
            if (microtime(true) >= $deadline) { fclose($lock); return; }
            usleep(10000);
        }
        try {
            $statePath = $dir . '/health.cards.json';
            $decoded = json_decode((string)@file_get_contents($statePath), true);
            $state = is_array($decoded) ? $decoded : [];
            $byId = [];
            foreach ($cards as $card) {
                if (!is_array($card) || empty($card['id'])) continue;
                $byId[(string)$card['id']] = $card;
            }
            // Remove the former single, generic health notice after the first new health check.
            foreach (ActivityService::listAll() as $entry) {
                $meta = is_array($entry['meta'] ?? null) ? $entry['meta'] : [];
                if (!empty($meta['healthCard'])) continue;
                if (SecretGuardService::dropOldSaveCard((string)($entry['opId'] ?? ''))) continue;
                if (!in_array((string)($meta['noticeKey'] ?? ''), ['health_warning', 'health_fail'], true)) continue;
                ActivityService::dismiss((string)($entry['opId'] ?? ''));
            }
            $now = time();
            foreach ($state as $id => &$saved) {
                if (!is_array($saved)) { unset($state[$id]); continue; }
                $entry = ActivityService::get((string)$id);
                if (isset($byId[$id])) continue;
                if ($entry !== null) ActivityService::dismiss((string)$id);
                unset($state[$id]);
            }
            unset($saved);
            foreach ($byId as $id => $card) {
                $saved = is_array($state[$id] ?? null) ? $state[$id] : [];
                $entry = ActivityService::get($id);
                if ($entry === null && !empty($saved['active'])) {
                    $saved = ['dismissed_at' => $now, 'dismissed_risk' => (int)($saved['risk'] ?? 0)];
                }
                if (isset($saved['dismissed_at']) && !self::cardMayReappear($card, $saved, $now)) {
                    $state[$id] = $saved;
                    continue;
                }
                $meta = [
                    'kind' => 'notice', 'healthCard' => true, 'tone' => (string)($card['tone'] ?? 'attention'),
                    'text' => (string)($card['text'] ?? ''), 'details' => is_array($card['details'] ?? null) ? $card['details'] : [],
                    'action' => in_array((string)($card['action'] ?? ''), ['backup_now', 'open_storage'], true) ? (string)$card['action'] : '',
                    'user' => (string)($card['user'] ?? ''), 'healthSig' => hash('sha256', (string)json_encode($card)),
                ];
                if ($entry === null || isset($saved['dismissed_at'])) {
                    ActivityService::register($id, 'system', (string)$card['title'], [
                        'status' => 'failed', 'progress' => 100, 'step' => '', 'error' => null, 'recovery' => null, 'meta' => $meta,
                    ]);
                } elseif (($entry['meta']['healthSig'] ?? '') !== $meta['healthSig']) {
                    ActivityService::register($id, 'system', (string)$card['title'], [
                        'status' => 'failed', 'progress' => 100, 'step' => '', 'error' => null, 'recovery' => null, 'meta' => $meta,
                    ]);
                }
                $state[$id] = ['active' => true, 'risk' => (int)($card['risk'] ?? 1)];
            }
            AtomicWriteService::writeJson($statePath, $state);
        } catch (\Throwable $e) {
            // A tray or state-file fault must not break the health report.
        } finally {
            @flock($lock, LOCK_UN);
            @fclose($lock);
        }
    }

    // ==================================================================
    // Paths / notify / helpers
    // ==================================================================

    /** Runtime dir for cache + fingerprint + defer markers. AICLI_RUNTIME_DIR test hook. */
    public static function runtimeDir(): string {
        $e = getenv('AICLI_RUNTIME_DIR');
        return ($e !== false && $e !== '') ? rtrim($e, '/') : SecretPaths::stateRoot();
    }

    public static function cachePath(): string {
        return self::runtimeDir() . '/health.json';
    }

    public static function notifiedPath(): string {
        return self::runtimeDir() . '/health.notified';
    }

    private static function ttl(): int {
        $e = getenv('AICLI_HEALTH_TTL_S');
        return ($e !== false && is_numeric($e) && (int)$e >= 0) ? (int)$e : self::CACHE_TTL_S;
    }

    /** #1310: the notice goes through the router. A failed check is urgent (health_fail); a warning is routine (health_warning). */
    private static function notify(string $subject, string $description, string $severity, string $identity = ''): void {
        NoticeRouter::send($severity === 'alert' ? 'health_fail' : 'health_warning', $subject, $description,
            ['severity' => $severity, 'tray' => false, 'identity' => $identity]);
    }

    private static function result(string $status, string $message, string $code = '', array $data = []): array {
        $result = ['status' => $status, 'message' => $message];
        if ($code !== '') $result['code'] = $code;
        if ($data !== []) $result['data'] = $data;
        return $result;
    }

    private static function rank(string $status): int {
        switch ($status) {
            case self::STATUS_FAIL: return 2;
            case self::STATUS_WARN: return 1;
            default:                return 0;
        }
    }
}
