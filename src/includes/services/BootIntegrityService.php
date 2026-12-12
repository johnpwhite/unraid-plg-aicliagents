<?php
/**
 * <module_context>
 *     <name>BootIntegrityService</name>
 *     <description>Phase 4a boot-time integrity classification and warn-mode sweep. Classifies each
 *     entity against the manifest and active layers, emits lifecycle log lines, and fires Unraid
 *     notifications for non-healthy states. Does NOT halt or block mounts in Phase 4a -- strict
 *     mode (halt-and-ask) is a Phase 4b config flip.</description>
 *     <dependencies>StoragePathResolver, LayerManifestService, LifecycleLogService, AgentRegistry, ConfigService</dependencies>
 *     <constraints>No mutations to manifest or layer files. Sibling discovery is read-only. Rate-limits
 *     notifications to once per (entity, state) per boot via /tmp/unraid-aicliagents/.boot_integrity_notified.
 *     Never calls exit() or throws exceptions -- returns classification arrays only.</constraints>
 * </module_context>
 *
 * @internal Storage-component internal (Epic #1310). The boot-integrity
 *           classification + recovery is a PRIVATE concern of the storage component;
 *           consumers read health/state via FileStorage::status(), not by calling
 *           classifyEntity / runBootSweep directly.
 */

namespace AICliAgents\Services;

class BootIntegrityService {

    // --- Classification states -------------------------------------------------

    public const STATE_GENUINE_FRESH    = 'genuine_fresh';
    public const STATE_HEALTHY          = 'healthy';
    public const STATE_LEGACY_UNMANAGED = 'legacy_unmanaged';
    public const STATE_PARTIAL_LOSS     = 'partial_loss';
    public const STATE_PATH_DRIFT       = 'path_drift';
    public const STATE_TOTAL_LOSS       = 'total_loss';
    public const STATE_UNTRACKED        = 'untracked';
    public const STATE_CORRUPT_LAYERS   = 'corrupt_layers';
    public const STATE_HOST_MISMATCH    = 'host_mismatch';
    /** #1317: persist path not yet on a mounted durable fs — TRANSIENT, never a halt. */
    public const STATE_UNAVAILABLE      = 'unavailable';

    private const COMPONENT      = 'BootIntegrityService';

    /** States that map to Unraid "critical" severity. */
    private const CRITICAL_STATES = [
        self::STATE_TOTAL_LOSS,
        self::STATE_PARTIAL_LOSS,
        self::STATE_HOST_MISMATCH,
        self::STATE_CORRUPT_LAYERS,
    ];

    /** States that trigger a halt in strict mode (boot_integrity_strict=1). */
    private const HALT_STATES = [
        self::STATE_LEGACY_UNMANAGED,
        self::STATE_PATH_DRIFT,
        self::STATE_PARTIAL_LOSS,
        self::STATE_TOTAL_LOSS,
        self::STATE_CORRUPT_LAYERS,
        self::STATE_HOST_MISMATCH,
    ];

    private static function notifiedFile(): string {
        return rtrim(SecretPaths::stateRoot(), '/') . '/.boot_integrity_notified';
    }

    /**
     * Map each halt state to its recommended recovery action.
     * path_drift is dynamic: restore_from_sibling if siblings present, else configure_path.
     */
    private const RECOMMENDED_ACTIONS = [
        self::STATE_LEGACY_UNMANAGED => 'restore_from_sibling',
        self::STATE_PATH_DRIFT       => 'restore_from_sibling',  // overridden per evidence
        self::STATE_PARTIAL_LOSS     => 'review_manifest',
        self::STATE_TOTAL_LOSS       => 'use_emergency_mode',
        self::STATE_CORRUPT_LAYERS   => 'review_manifest',
        self::STATE_HOST_MISMATCH    => 'review_manifest',
    ];

    // --- Public API ------------------------------------------------------------

    /**
     * Classify the boot integrity for a single entity.
     *
     * @param string $entity  'home/<user>' or 'agent/<id>'
     * @return array{state: string, evidence: array<string, mixed>}
     */
    public static function classifyEntity(string $entity): array {
        [$type, $id] = self::parseEntity($entity);
        if ($type === null || $id === null) {
            return [
                'state'    => self::STATE_GENUINE_FRESH,
                'evidence' => ['error' => 'Unparseable entity string'],
            ];
        }

        $persistPath = ($type === 'home')
            ? StoragePathResolver::homePersistPath($id)
            : StoragePathResolver::agentPersistPath();

        $manifestEntry  = LayerManifestService::getEntity($entity);
        $expectedLayers = $manifestEntry['expected_layers'] ?? [];
        $manifestPath   = $manifestEntry['current_persistence_path'] ?? null;

        $activeFiles = self::globLayers($persistPath, $type, $id);

        [$siblingFiles, $siblingPaths] = self::discoverSiblings($type, $id);

        $manifestHostId = self::readManifestHostId();
        $currentHostId  = self::currentHostId();
        $hostMismatch   = (
            $manifestHostId !== null
            && $currentHostId !== ''
            && $manifestHostId !== $currentHostId
        );

        $evidence = [
            'expected_count'      => count($expectedLayers),
            'active_count'        => count($activeFiles),
            'siblings_count'      => count($siblingFiles),
            'siblings_paths'      => array_slice($siblingPaths, 0, 5),
            'entity_persist_path' => $persistPath,
            'manifest_host_id'    => $manifestHostId,
            'current_host_id'     => $currentHostId,
        ];

        // Path drift: expected layers exist but manifest records a different path.
        $pathDrift = (
            !empty($expectedLayers)
            && $manifestPath !== null
            && rtrim($manifestPath, '/') !== rtrim($persistPath, '/')
        );

        if ($hostMismatch) {
            // R-139: a USB flash moved to another machine halts for review only when this
            // entity has something to review (layers the manifest expects, layers on disk,
            // sibling layers, or legacy data). An entity with none of these is genuine_fresh
            // on any host, and halting it helped nobody.
            $hasLegacy = empty($expectedLayers) && empty($activeFiles) && empty($siblingFiles)
                && self::hasLegacyData($persistPath, $type, $id);
            if (self::hostMismatchHalts($expectedLayers, $activeFiles, $siblingFiles, $hasLegacy)) {
                return ['state' => self::STATE_HOST_MISMATCH, 'evidence' => $evidence];
            }
            $evidence['host_mismatch_ignored'] = true;
        }

        if (empty($expectedLayers)) {
            if (empty($activeFiles) && empty($siblingFiles)) {
                // Follow-on 1b: fold op_mount's LEGACY_FOUND probe into the single
                // classifier. Legacy .img / raw-folder data with no managed layers
                // must HALT (legacy_unmanaged → recovery card) rather than be read as
                // genuine_fresh and mount an empty stack over the unmigrated data.
                if (self::hasLegacyData($persistPath, $type, $id)) {
                    $evidence['legacy_data'] = true;
                    return ['state' => self::STATE_LEGACY_UNMANAGED, 'evidence' => $evidence];
                }
                return ['state' => self::STATE_GENUINE_FRESH, 'evidence' => $evidence];
            }
            if (empty($activeFiles)) {
                return ['state' => self::STATE_LEGACY_UNMANAGED, 'evidence' => $evidence];
            }
            return ['state' => self::STATE_UNTRACKED, 'evidence' => $evidence];
        }

        // expected non-empty
        if (!empty($activeFiles)) {
            $activeBasenames = array_map('basename', $activeFiles);
            $missing = [];
            foreach ($expectedLayers as $layer) {
                $fn = $layer['filename'] ?? '';
                if ($fn !== '' && !in_array($fn, $activeBasenames, true)) {
                    $missing[] = $fn;
                }
            }
            $missingCount = count($missing);
            if ($missingCount === 0) {
                // Phase 4a: sha256 verify deferred to Phase 4b strict mode.
                return ['state' => self::STATE_HEALTHY, 'evidence' => $evidence];
            }
            // Follow-on 4: consult the write-ahead INTENT log FIRST. A surviving
            // intent (only present after an interrupted consolidate) that lists every
            // missing layer in its delete plan means those are INTENTIONAL prunes —
            // benign, the kept consolidated layer holds their data. This is the
            // primary, unambiguous recovery signal; the #1314/#1319 chain heuristics
            // below are now the BACKSTOP for missing layers the intent doesn't explain.
            $intent = self::readIntent($persistPath, $type, $id);
            if (self::missingLayersAllIntentionallyPruned($missing, $intent)) {
                $evidence['intent_pruned_count'] = $missingCount;
                return ['state' => self::STATE_HEALTHY, 'evidence' => $evidence];
            }
            // BACKSTOP (#1314): a missing EXPECTED layer is benign ONLY when (a) the on-disk layers
            // already form a complete, self-consistent chain AND (b) every missing layer sits
            // BELOW/outside that chain — a superseded base orphaned by a fresh chain or replaced by a
            // consolidate. A missing layer whose seq is ABOVE the on-disk chain head is a LOST HEAD
            // (the newest baked layer is gone); chain-completeness alone can't see that, but the
            // manifest is the only record it ever existed — so it must still flag as real loss.
            // (Pruning the stale superseded entries is #1315.)
            if (self::isActiveChainComplete($activeBasenames)
                && !self::missingLayersAboveChainHead($activeBasenames, $missing)) {
                $evidence['superseded_count'] = $missingCount;
                return ['state' => self::STATE_HEALTHY, 'evidence' => $evidence];
            }
            $evidence['missing_count'] = $missingCount;
            return ['state' => self::STATE_PARTIAL_LOSS, 'evidence' => $evidence];
        }

        // expected non-empty, active empty.
        // #1317: if the persist path is NOT on a mounted durable fs (e.g. ZFS-backed
        // /boot mounts LATE in boot), the empty active set is an artefact of the
        // pre-mount window, NOT data loss — return the transient STATE_UNAVAILABLE
        // (never a halt). A later sweep, once the path is mounted, re-classifies for
        // real. This distinguishes "parent not mounted yet" (findmnt finds no durable
        // mount) from "mounted-but-empty" (a genuine total_loss, which still halts).
        if (!self::isPersistDurablyMounted($persistPath)) {
            $evidence['persist_unmounted'] = true;
            return ['state' => self::STATE_UNAVAILABLE, 'evidence' => $evidence];
        }
        if ($pathDrift || !empty($siblingFiles)) {
            if ($pathDrift) {
                $evidence['manifest_path'] = $manifestPath;
            }
            return ['state' => self::STATE_PATH_DRIFT, 'evidence' => $evidence];
        }
        return ['state' => self::STATE_TOTAL_LOSS, 'evidence' => $evidence];
    }

    /**
     * R-139: pure. After a host change, does this entity have anything to review?
     * False means it is empty on every side (no expected layers, no layer files,
     * no sibling layers, no legacy data) and so it is genuine_fresh.
     *
     * @param array<int,mixed> $expectedLayers
     * @param array<int,mixed> $activeFiles
     * @param array<int,mixed> $siblingFiles
     */
    public static function hostMismatchHalts(array $expectedLayers, array $activeFiles, array $siblingFiles, bool $hasLegacy): bool
    {
        return !empty($expectedLayers) || !empty($activeFiles) || !empty($siblingFiles) || $hasLegacy;
    }

    /**
     * Follow-on 1b: pure predicate — does this persist dir hold UNMIGRATED legacy
     * data (pre-squashfs `*.img` images or raw legacy home folders) with no managed
     * `.sqsh` layers? Folds op_mount's old standalone LEGACY_FOUND probe
     * (storage_ops.sh D-298 / D-342) into the single classifier so the central
     * component is the one owner of "is it safe to mount an empty stack here?".
     * The raw-folder signals are home-only — an agent persist dir legitimately
     * contains subdirs.
     */
    /**
     * #1317: PURE — is this fstype a DURABLE backing store (survives reboot)? Mirrors
     * bash common.sh _durable_fstype_ok: VOLATILE (RAM/overlay) → false; EMPTY (path
     * not on any mount yet) → false; everything else incl. zfs AND an unknown real
     * disk → true (so a genuine loss on an exotic-but-mounted fs is never masked as
     * "transient", only a truly-unmounted path is).
     */
    public static function durableFstypeOk(string $fstype): bool
    {
        switch ($fstype) {
            case 'tmpfs': case 'ramfs': case 'devtmpfs': case 'overlay': case 'zram': case 'squashfs':
                return false; // volatile
            case '':
                return false; // not on any mount yet
            default:
                return true;  // durable (zfs/ext4/xfs/btrfs/… + unknown real disks)
        }
    }

    /**
     * #1317: is the persist path on a mounted DURABLE filesystem RIGHT NOW? On ZFS-
     * backed /boot the persistence dir mounts LATE in boot, so a sweep in the pre-mount
     * window must NOT classify loss against an unmounted/empty path — classifyEntity
     * returns the transient STATE_UNAVAILABLE instead.
     */
    private static function isPersistDurablyMounted(string $path): bool
    {
        if ($path === '') {
            return false;
        }
        $fstype = trim((string) @shell_exec(
            'findmnt --noheadings --output FSTYPE --target ' . escapeshellarg($path) . ' 2>/dev/null'
        ));
        return self::durableFstypeOk($fstype);
    }

    public static function hasLegacyData(string $persistPath, string $type, string $id): bool
    {
        if ($persistPath === '') {
            return false;
        }
        if (is_file("$persistPath/aicli-agents.img")
            || is_file("$persistPath/persistence/home_$id.img")
            || is_file("$persistPath/home_$id.img")) {
            return true;
        }
        if ($type === 'home'
            && (is_dir("$persistPath/persistence/$id") || is_dir("$persistPath/$id"))) {
            return true;
        }
        return false;
    }

    /**
     * #1314 refinement: of the manifest-expected layers that are MISSING from disk, is any one of
     * them ABOVE the on-disk chain's head (a lost newest/head layer)? A complete-looking on-disk
     * chain (e.g. delta_1..8) can still have lost its head (delta_9) — chain-completeness alone
     * cannot see that, but the manifest can. Returns true if a lost head is detected (=> real loss);
     * false if every missing layer sits at/below the on-disk head (superseded base -> benign).
     * Missing layers with no seq (legacy unseq-keyed names) are treated as below the chain. Pure.
     *
     * @param array<int,string> $activeBasenames
     * @param array<int,string> $missingBasenames
     */
    /**
     * Follow-on 4: read the write-ahead consolidate INTENT for an entity, if a
     * crashed op left one on the persist path. A surviving intent only exists after
     * an interrupted destructive op (op_consolidate writes it before the deletes and
     * clears it on success). Returns the raw JSON or null. Mirrors common.sh
     * read_intent / _intent_path.
     */
    public static function readIntent(string $persistPath, string $type, string $id): ?string
    {
        if ($persistPath === '') {
            return null;
        }
        $p = rtrim($persistPath, '/') . "/.aicli-intent-$type-$id.json";
        if (!is_file($p)) {
            return null;
        }
        $raw = @file_get_contents($p);
        return ($raw === false || $raw === '') ? null : $raw;
    }

    /**
     * Follow-on 4: PURE — are ALL the manifest-expected-but-missing layers accounted
     * for as INTENTIONAL prunes in a surviving intent's delete plan? An interrupted
     * consolidate's planned-delete layers are benign: the kept consolidated layer
     * holds their data. Returns false on no/empty intent or empty missing-set, so the
     * caller falls through to the #1314/#1319 chain-heuristic BACKSTOP. Mirrors bash
     * intent_layer_is_intentional_prune: membership is anchored to the intent's
     * "delete" array. F1 (WP#1325): a substring match over the whole JSON would also
     * match the "keep" field, so the loss of the kept consolidated layer itself would
     * be masked as an intentional prune — decode and test the delete plan only.
     *
     * @param array<int,string> $missingBasenames
     */
    public static function missingLayersAllIntentionallyPruned(array $missingBasenames, ?string $intentJson): bool
    {
        if ($intentJson === null || $intentJson === '' || empty($missingBasenames)) {
            return false;
        }
        $decoded = json_decode($intentJson, true);
        if (!is_array($decoded) || !isset($decoded['delete']) || !is_array($decoded['delete'])) {
            return false; // malformed / no delete plan → fall through to the backstop
        }
        $deletePlan = $decoded['delete'];
        foreach ($missingBasenames as $bn) {
            if (!in_array($bn, $deletePlan, true)) {
                return false;
            }
        }
        return true;
    }

    public static function missingLayersAboveChainHead(array $activeBasenames, array $missingBasenames): bool {
        $activeMax = -1;
        foreach ($activeBasenames as $fn) {
            if (preg_match('/_(?:consolidated|delta)_0*(\d+)_/', (string)$fn, $m)) {
                $activeMax = max($activeMax, (int)$m[1]);
            }
        }
        if ($activeMax < 0) {
            return false; // no seq-keyed layers on disk to compare against
        }
        foreach ($missingBasenames as $fn) {
            if (preg_match('/_(?:consolidated|delta)_0*(\d+)_/', (string)$fn, $m)
                && (int)$m[1] > $activeMax) {
                return true; // a missing layer sits above the on-disk head -> lost head
            }
        }
        return false;
    }

    /**
     * #1314: Do the on-disk active layer basenames form a complete, self-consistent chain?
     *
     * A complete chain has a self-contained BASE -- either a `consolidated` layer (any seq) or a
     * `delta` at seq 1 (built on the empty base) -- followed by CONTIGUOUS seqs with no holes.
     * When the on-disk layers satisfy this, any EXPECTED layer the manifest still references but
     * that is absent on disk is a SUPERSEDED/stale reference (e.g. an old consolidated orphaned by
     * a fresh delta chain, or deltas replaced by a consolidate) -- benign, not data loss. A broken
     * on-disk chain (no base, or a seq gap) is a genuine in-chain loss.
     *
     * Pure (operates on filenames only) so the policy is unit-testable without a real overlay.
     *
     * @param array<int, string> $activeBasenames on-disk layer basenames for one entity
     */
    public static function isActiveChainComplete(array $activeBasenames): bool {
        $layers = [];
        foreach ($activeBasenames as $fn) {
            if (preg_match('/_(consolidated|delta)_0*(\d+)_/', (string) $fn, $m)) {
                $layers[] = ['kind' => $m[1], 'seq' => (int) $m[2]];
            }
        }
        if (empty($layers)) {
            return false; // nothing parseable -> cannot vouch for a complete chain
        }
        usort($layers, static function ($a, $b) { return $a['seq'] <=> $b['seq']; });

        // Base must be self-contained: a consolidated (any seq) OR a delta at seq 1 (empty base).
        // kind is necessarily 'consolidated'|'delta' (the only regex alternatives), so when the
        // base is not consolidated it IS a delta — the seq===1 test alone covers the delta case.
        $base = $layers[0];
        if (!($base['kind'] === 'consolidated' || $base['seq'] === 1)) {
            return false; // lowest layer is a mid-chain delta with no base beneath -> genuine gap
        }
        // Seqs must be contiguous from the base (no holes).
        $count = count($layers);
        for ($i = 1; $i < $count; $i++) {
            if ($layers[$i]['seq'] !== $layers[$i - 1]['seq'] + 1) {
                return false; // hole in the chain -> genuine in-chain loss
            }
        }
        return true;
    }

    /**
     * Run the full boot integrity sweep across all known entities.
     *
     * Entities swept: configured user home + all manifest entities + all installed agents.
     * Emits one lifecycle log line per entity plus a summary line.
     * Fires Unraid notifications for non-healthy states (rate-limited per boot).
     * Does NOT block mounts in Phase 4a warn mode.
     *
     * @return array<int, array{entity: string, state: string, evidence: array<string, mixed>}>
     */
    /**
     * Folder for throwaway test data: /mnt/<pool>/appdata/_tmp/ on any pool (cache, datapool,
     * a named pool) or on the user share. An entry that lives only here is never real user data.
     * R-049 (#627): the old fixed /mnt/cache spelling missed the test server, where appdata is on datapool.
     */
    public const TEMP_ROOT_PATTERN = '#^/mnt/[A-Za-z0-9_.-]+/appdata/_tmp/#';

    /**
     * BOOT_INTEGRITY_STALE_TEMP_ENTITY.md (#462): true when a manifest entry records only paths under
     * TEMP_ROOT_PATTERN and none of those folders exists any more. Pure: `$dirExists` is the test seam.
     *
     * @param array<string,mixed>|null $manifestEntry
     */
    public static function isStaleTemporaryEntity(?array $manifestEntry, ?callable $dirExists = null): bool
    {
        if (!is_array($manifestEntry)) return false;
        $dirExists = $dirExists ?? 'is_dir';
        $paths = [];
        $cur = (string)($manifestEntry['current_persistence_path'] ?? '');
        if ($cur !== '') $paths[] = $cur;
        foreach (($manifestEntry['expected_layers'] ?? []) as $l) {
            $pp = is_array($l) ? (string)($l['persist_path'] ?? '') : '';
            if ($pp !== '') $paths[] = $pp;
        }
        if ($paths === []) return false;
        foreach ($paths as $p) {
            if (preg_match(self::TEMP_ROOT_PATTERN, $p) !== 1 || strpos($p, '..') !== false) return false;
            if ($dirExists($p)) return false;
        }
        return true;
    }

    public static function runBootSweep(): array {
        $entities = self::collectEntities();

        $results        = [];
        $healthyCount   = 0;
        $freshCount     = 0;
        $attentionCount = 0;
        $anyCritical    = false;
        $anyWarning     = false;

        foreach ($entities as $entity) {
            [$entityType, $entityId] = self::parseEntity($entity) + [null, null];
            $entityType = $entityType ?? 'unknown';
            $entityId   = $entityId   ?? 'unknown';

            // #462: a leftover entry of a deleted throwaway home is removed, not halted.
            if ($entityType !== 'unknown' && self::isStaleTemporaryEntity(LayerManifestService::getEntity($entity))) {
                LayerManifestService::removeEntity($entity);
                @HaltService::clearHalt($entityType, $entityId, 'stale_temporary_entity');
                LifecycleLogService::log(
                    LifecycleLogService::LEVEL_INFO,
                    self::COMPONENT,
                    'boot_integrity_stale_temp_entity_pruned',
                    ['entity' => $entity]
                );
                continue;
            }

            $classification = self::classifyEntity($entity);
            $state          = $classification['state'];
            $evidence       = $classification['evidence'];

            $results[] = [
                'entity'   => $entity,
                'state'    => $state,
                'evidence' => $evidence,
            ];

            LifecycleLogService::log(
                self::lifecycleLevel($state),
                self::COMPONENT,
                'boot_integrity_entity',
                array_merge(['entity' => $entity, 'state' => $state], $evidence)
            );

            if ($state === self::STATE_UNAVAILABLE) {
                // #1317: persist path not yet on a mounted durable fs (ZFS /boot mounts
                // LATE in boot). Transient — recorded + logged above, but NO attention/
                // notify/halt/clear; a later sweep (once mounted) classifies for real.
                continue;
            }

            if ($state !== self::STATE_HEALTHY && $state !== self::STATE_GENUINE_FRESH) {
                $attentionCount++;
                if (in_array($state, self::CRITICAL_STATES, true)) {
                    $anyCritical = true;
                } else {
                    $anyWarning = true;
                }
                self::notifyIfNotAlreadyFired($entity, $state, $evidence);

                // Phase 4b: set halt record when strict mode is active
                if (in_array($state, self::HALT_STATES, true)) {
                    self::maybeSetHalt($entityType, $entityId, $state, $evidence);
                }
            } elseif ($state === self::STATE_HEALTHY) {
                $healthyCount++;
                self::clearHaltOnRecovery($entityType, $entityId, $state); // #1318
            } else {
                $freshCount++;
                self::clearHaltOnRecovery($entityType, $entityId, $state); // #1318
            }
        }

        LifecycleLogService::log(
            LifecycleLogService::LEVEL_INFO,
            self::COMPONENT,
            'integrity_sweep_complete',
            [
                'entities_checked' => count($results),
                'healthy'          => $healthyCount,
                'fresh'            => $freshCount,
                'needs_attention'  => $attentionCount,
                'any_critical'     => $anyCritical,
                'any_warning'      => $anyWarning,
            ]
        );

        self::writeSweepCache($results, $healthyCount, $freshCount, $attentionCount, $anyCritical, $anyWarning);

        return $results;
    }

    /**
     * Returns the most-recently cached sweep result from tmpfs, or null if no sweep ran since boot.
     *
     * @return array<string, mixed>|null
     */
    public static function readCachedSweep(): ?array {
        $cachePath = rtrim(SecretPaths::stateRoot(), '/') . '/.boot_integrity_cache.json';
        if (!file_exists($cachePath)) {
            return null;
        }
        $raw     = @file_get_contents($cachePath);
        $decoded = ($raw !== false && $raw !== '') ? json_decode($raw, true) : null;
        return is_array($decoded) ? $decoded : null;
    }

    // --- Entity collection -----------------------------------------------------

    /** @return string[] */
    private static function collectEntities(): array {
        $entities = [];

        $config = ConfigService::getConfig();
        $user   = $config['user'] ?? 'root';
        if (empty($user)) {
            $user = 'root';
        }
        $entities["home/$user"] = true;

        foreach (array_keys(LayerManifestService::getAllEntities()) as $me) {
            $entities[$me] = true;
        }

        try {
            foreach (AgentRegistry::getRegistry() as $agentId => $agent) {
                if (!empty($agent['is_installed'])) {
                    $entities["agent/$agentId"] = true;
                }
            }
        } catch (\Throwable $e) {
            LifecycleLogService::log(
                LifecycleLogService::LEVEL_WARN,
                self::COMPONENT,
                'agent_registry_unavailable',
                ['error' => $e->getMessage()]
            );
        }

        return array_keys($entities);
    }

    // --- Layer discovery -------------------------------------------------------

    /** @return string[] */
    private static function globLayers(string $persistPath, string $type, string $id): array {
        if (!is_dir($persistPath)) {
            return [];
        }
        $files = glob($persistPath . '/' . $type . '_' . $id . '_*.sqsh');
        return is_array($files) ? array_values(array_filter($files, 'is_file')) : [];
    }

    /**
     * Scan sibling directories under the plugin base for matching layer files.
     * Read-only -- never modifies or moves files.
     *
     * Sibling patterns (slashes elided in this comment to avoid closing the docblock):
     *   <plugin_base> / *backup* , *BACKUP* , migrated_legacy_data , *_old , *.bak , *.backup
     *   <parent_of_plugin_base> / unraid-aicliagents*
     *
     * @return array{0: string[], 1: string[]}
     */
    private static function discoverSiblings(string $type, string $id): array {
        [$candidateDirs] = self::buildSiblingCandidateDirs();

        $allFiles     = [];
        $siblingPaths = [];
        foreach ($candidateDirs as $dir) {
            $found = @glob($dir . '/' . $type . '_' . $id . '_*.sqsh');
            if (is_array($found)) {
                foreach ($found as $f) {
                    if (is_file($f)) {
                        $allFiles[]     = $f;
                        $siblingPaths[] = $f;
                    }
                }
            }
        }

        return [$allFiles, $siblingPaths];
    }

    /**
     * #1318: Does this re-classified state mean a previously-halted entity has RECOVERED, so any
     * existing halt marker should be cleared? runBootSweep historically only SET halt markers and
     * never removed them, so after a fix (e.g. a manifest reconcile) the entity classified healthy
     * yet the UI stayed "HALTED" — even pressing Retry (which re-runs runBootSweep) left the marker.
     * Pure predicate → unit-testable.
     */
    public static function clearsHaltOnRecovery(string $state): bool {
        return $state === self::STATE_HEALTHY || $state === self::STATE_GENUINE_FRESH;
    }

    /**
     * Remove a stale halt marker for an entity that has recovered. No-op for non-recovery states;
     * HaltService::clearHalt is itself silent/idempotent when no halt record exists.
     */
    private static function clearHaltOnRecovery(string $type, string $id, string $state): void {
        if (!self::clearsHaltOnRecovery($state)) {
            return;
        }
        @HaltService::clearHalt($type, $id, 'recovered_' . $state);
    }

    // --- Phase 4b: Halt gate ---------------------------------------------------

    /**
     * If boot_integrity_strict=1 is configured, write a halt record via HaltService.
     * Idempotent: re-writing an existing halt is harmless.
     */
    private static function maybeSetHalt(
        string $type,
        string $id,
        string $state,
        array  $evidence
    ): void {
        $config = ConfigService::getConfig();
        $strict = (string)($config['boot_integrity_strict'] ?? '1');
        if ($strict !== '1') {
            return;
        }

        // Determine recommended action — path_drift without siblings → configure_path
        $recommendedAction = self::RECOMMENDED_ACTIONS[$state] ?? 'review_manifest';
        if ($state === self::STATE_PATH_DRIFT) {
            $siblingsCount = (int)($evidence['siblings_count'] ?? 0);
            if ($siblingsCount === 0) {
                $recommendedAction = 'configure_path';
            }
        }

        HaltService::setHalt($type, $id, $state, $evidence, $recommendedAction);
    }

    // --- Notification ----------------------------------------------------------

    private static function notifyIfNotAlreadyFired(string $entity, string $state, array $evidence): void {
        $key = $entity . ':' . $state;

        $notifiedFile = self::notifiedFile();
        if (file_exists($notifiedFile)) {
            $lines = @file($notifiedFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
            if (is_array($lines) && in_array($key, $lines, true)) {
                return;
            }
        }

        $severity = in_array($state, self::CRITICAL_STATES, true) ? 'critical' : 'warning';
        $subject  = self::noticeSubject($entity, $state);
        $desc     = self::noticeText($entity, $state, $evidence);

        $strict = (string)(ConfigService::getConfig()['boot_integrity_strict'] ?? '1') === '1';
        self::fireNotification($subject, $desc, $severity, self::noticeKeyForState($state, $strict), $key);

        $notifiedFile = self::notifiedFile();
        $dir = dirname($notifiedFile);
        if (!is_dir($dir)) {
            @mkdir($dir, 0755, true);
        }
        @file_put_contents($notifiedFile, $key . "\n", FILE_APPEND | LOCK_EX);
    }

    /** #1315: a plain name for a notice text. home/root -> "the home of root"; agent/x -> "the agent x". */
    public static function entityLabel(string $entity): string {
        if ($entity === '') return 'a home or agent';
        if (strpos($entity, 'home/') === 0) return 'the home of ' . substr($entity, 5);
        if (strpos($entity, 'agent/') === 0) return 'the agent ' . substr($entity, 6);
        return $entity;
    }

    /** #1315: the subject of a boot check notice. Plain words; no state code and no id. Pure. */
    public static function noticeSubject(string $entity, string $state): string {
        $who = self::entityLabel($entity);
        switch ($state) {
            case self::STATE_TOTAL_LOSS:       return "AICliAgents: the saved storage of $who is gone";
            case self::STATE_PARTIAL_LOSS:     return "AICliAgents: some saved layers of $who are missing";
            case self::STATE_PATH_DRIFT:       return "AICliAgents: the saved storage of $who is in a different place";
            case self::STATE_LEGACY_UNMANAGED:
            case self::STATE_UNTRACKED:        return "AICliAgents: found saved layers of $who that the plugin had not recorded";
            case self::STATE_HOST_MISMATCH:    return "AICliAgents: the saved storage of $who came from another server";
            case self::STATE_CORRUPT_LAYERS:   return "AICliAgents: the saved layers of $who are damaged";
            default:                           return "AICliAgents: the start-up check found a problem with $who";
        }
    }

    /** #1315: the text of a boot check notice: what happened, why it matters, the next step. No path, id or code. Pure. */
    public static function noticeText(string $entity, string $state, array $evidence): string {
        $who      = self::entityLabel($entity);
        $expected = (int)($evidence['expected_count'] ?? 0);
        $active   = (int)($evidence['active_count'] ?? 0);
        $siblings = (int)($evidence['siblings_count'] ?? 0);
        switch ($state) {
            case self::STATE_TOTAL_LOSS:
                return "The start-up check found none of the $expected saved layers of $who. Changes you saved earlier may be lost. "
                     . ($siblings > 0 ? "$siblings copies were found in other folders. " : "No copies were found in other folders. ")
                     . "Open the Storage tab to recover it from a copy or a backup. Do not start workspaces for it until you have checked.";
            case self::STATE_PARTIAL_LOSS:
                $missing = (int)($evidence['missing_count'] ?? ($expected - $active));
                return "The plugin expected $expected saved layers for $who and found $active. $missing are missing, so some changes may be lost. "
                     . "Open the Storage tab to see what is left and restore from a backup.";
            case self::STATE_PATH_DRIFT:
                return "The saved layers of $who are not where the plugin settings point. "
                     . ($siblings > 0 ? "$siblings copies were found in another folder. " : "No copies were found in either place. ")
                     . "The plugin stopped saving it, so that it does not overwrite anything, until you decide. Open the Storage tab to move the storage back, or change the setting back.";
            case self::STATE_LEGACY_UNMANAGED:
            case self::STATE_UNTRACKED:
                return "The plugin found saved layers of $who that it had not recorded. It will try to recover them by itself. "
                     . "No action is needed. If this notice comes again, open the Storage tab.";
            case self::STATE_HOST_MISMATCH:
                return "The saved layers of $who were made on a different server. The boot USB drive may have moved between servers. "
                     . "Check that this is the right server. Open the Storage tab before you start workspaces.";
            case self::STATE_CORRUPT_LAYERS:
                return "The check of the saved layers of $who failed, so they may be damaged. "
                     . "Open the Storage tab and restore it from a backup before you rely on it.";
            default:
                return "The start-up check found a problem with $who. Open the Storage tab to see the details.";
        }
    }

    /**
     * #1310: the notice goes through the router. A lost, partly lost, moved or foreign layer set is urgent
     * (boot_integrity_loss); a set that the supervisor recovers by itself is routine (boot_integrity_recovery).
     */
    private static function fireNotification(string $subject, string $description, string $severity, string $key = 'boot_integrity_loss', string $identity = ''): void {
        NoticeRouter::send($key, $subject, $description, ['severity' => $severity, 'identity' => $identity]);
    }

    /**
     * #1310: the notice key of a state. A critical state, path drift, and any state that halts the home in strict
     * mode (HALT_STATES) is urgent (boot_integrity_loss). A state that the supervisor recovers by itself is routine.
     */
    public static function noticeKeyForState(string $state, bool $strict): string {
        if (in_array($state, self::CRITICAL_STATES, true) || $state === self::STATE_PATH_DRIFT) return 'boot_integrity_loss';
        if ($strict && in_array($state, self::HALT_STATES, true)) return 'boot_integrity_loss';
        return 'boot_integrity_recovery';
    }

    // --- Sweep cache (tmpfs) ---------------------------------------------------

    private static function writeSweepCache(
        array $results, int $healthyCount, int $freshCount,
        int $attentionCount, bool $anyCritical, bool $anyWarning
    ): void {
        $cache = [
            'sweep'        => $results,
            'summary'      => ['healthy' => $healthyCount, 'needs_attention' => $attentionCount, 'fresh' => $freshCount],
            'any_critical' => $anyCritical,
            'any_warning'  => $anyWarning,
            'swept_at'     => date('Y-m-d\TH:i:s\Z', time()),
        ];
        $cachePath = rtrim(SecretPaths::stateRoot(), '/') . '/.boot_integrity_cache.json';
        $tmpPath   = $cachePath . '.tmp.' . getmypid() . '.' . time();
        $json      = json_encode($cache, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if ($json === false) {
            return;
        }
        if (@file_put_contents($tmpPath, $json) !== false) {
            @rename($tmpPath, $cachePath);
        } else {
            @unlink($tmpPath);
        }
    }

    // --- Phase 0: Sibling-restore API -----------------------------------------

    /**
     * Find all sibling layer files matching a given entity's naming pattern.
     *
     * Mirrors the bash discovery logic in boot_integrity.sh lines ~90-124.
     * Read-only — never moves or modifies files.
     *
     * Returns an array of records:
     *   ['source_path' => string, 'basename' => string, 'sibling_dir' => string,
     *    'sha256' => string|null, 'bytes' => int]
     *
     * @return array<int, array{source_path: string, basename: string, sibling_dir: string, sha256: string|null, bytes: int}>
     */
    public static function findSiblingLayers(string $type, string $id): array {
        [$candidateDirs] = self::buildSiblingCandidateDirs();

        $results = [];
        foreach ($candidateDirs as $dir) {
            $found = @glob($dir . '/' . $type . '_' . $id . '_*.sqsh');
            if (!is_array($found)) {
                continue;
            }
            foreach ($found as $f) {
                if (!is_file($f)) {
                    continue;
                }
                $sha256 = LayerManifestService::computeFileSha256($f);
                $bytes  = (int)(@filesize($f) ?: 0);
                $mtime  = (int)(@filemtime($f) ?: 0);
                $results[] = [
                    'source_path' => $f,
                    'basename'    => basename($f),
                    'sibling_dir' => $dir,
                    'sha256'      => $sha256,
                    'bytes'       => $bytes,
                    'mtime'       => $mtime,
                ];
            }
        }

        // Bug #540: deterministic ordering. Without this, restoreFromSibling
        // picked whichever candidate the filesystem returned first, which
        // could be an older or corrupt sibling when multiple backups exist.
        // Sort by mtime DESC (newest first), then by basename DESC as a
        // tiebreaker so canonical YYYYMMDD timestamps in filenames also
        // produce newest-first ordering when mtimes match.
        usort($results, function ($a, $b) {
            if ($a['mtime'] !== $b['mtime']) {
                return $b['mtime'] <=> $a['mtime'];
            }
            return strcmp($b['basename'], $a['basename']);
        });

        return $results;
    }

    /**
     * Restore sibling layer files into the active persist path for the given
     * entity, then register each in the manifest.
     *
     * R-116 (#662): a backup is COPIED, never moved. Each copy is verified
     * against the sha256 of the source before it gets its final name, and the
     * source stays where it is, so a second attempt still has the backup. Only
     * the layers of ONE sibling folder (the folder of the newest layer) are
     * restored, so two backup generations are never merged into one chain.
     * `ok` is true only when at least one layer came back and no layer failed.
     * Never overwrites an existing target file (collision guard).
     *
     * The three optional arguments are test seams: the active folder, the
     * candidate list (same shape as findSiblingLayers) and the manifest writer.
     *
     * Returns:
     *   ['ok' => bool, 'restored' => int, 'skipped' => int, 'errors' => string[]]
     *
     * @param array<int, array<string, mixed>>|null $candidates
     * @return array{ok: bool, restored: int, skipped: int, errors: string[]}
     */
    public static function restoreFromSibling(string $type, string $id, ?string $activePath = null, ?array $candidates = null, ?callable $register = null): array {
        $entity      = $type . '/' . $id;
        if ($activePath === null) {
            $activePath = ($type === 'home')
                ? StoragePathResolver::homePersistPath($id)
                : StoragePathResolver::agentPersistPath();
        }

        // Ensure the destination directory exists
        if (!is_dir($activePath)) {
            @mkdir($activePath, 0755, true);
        }

        $candidates = $candidates ?? self::findSiblingLayers($type, $id);
        // The list is newest first: keep only the folder of the newest layer.
        if ($candidates !== []) {
            $firstDir   = $candidates[0]['sibling_dir'] ?? null;
            $candidates = array_values(array_filter(
                $candidates,
                static fn($c) => ($c['sibling_dir'] ?? null) === $firstDir
            ));
        }
        $register   = $register ?? static fn(string $e, array $l): bool => self::addRecoveredLayer($e, $l);
        $restored   = 0;
        $skipped    = 0;
        $errors     = [];

        foreach ($candidates as $candidate) {
            $src      = $candidate['source_path'];
            $basename = $candidate['basename'];
            $target   = $activePath . '/' . $basename;

            // Collision guard: never overwrite existing target
            if (file_exists($target)) {
                LifecycleLogService::log(
                    LifecycleLogService::LEVEL_WARN,
                    self::COMPONENT,
                    'sibling_layer_restore_skipped',
                    ['entity' => $entity, 'basename' => $basename, 'reason' => 'target_exists']
                );
                $skipped++;
                continue;
            }

            $srcSha256 = $candidate['sha256'];
            $bytes     = $candidate['bytes'];

            // Copy under a temporary name, verify, then give the final name.
            // The source is never touched.
            $tmp = $target . '.restore-' . getmypid();
            $msg = null;
            if (!@copy($src, $tmp)) {
                $msg = "copy failed for $basename";
            } elseif ($srcSha256 === null || LayerManifestService::computeFileSha256($tmp) !== $srcSha256) {
                $msg = "sha256 mismatch after copy for $basename";
            } elseif (!@rename($tmp, $target)) {
                $msg = "could not place $basename in the persist folder";
            }
            if ($msg !== null) {
                @unlink($tmp);
                $errors[] = $msg;
                LifecycleLogService::log(
                    LifecycleLogService::LEVEL_ERROR,
                    self::COMPONENT,
                    'sibling_layer_restore_error',
                    ['entity' => $entity, 'basename' => $basename, 'error' => $msg]
                );
                continue;
            }

            // Re-verify sha256 of the file now at its target location
            $finalSha256 = LayerManifestService::computeFileSha256($target);
            if ($finalSha256 === null) {
                // Could not read the placed file — treat as error
                $msg = "could not read target after copy for $basename";
                $errors[] = $msg;
                LifecycleLogService::log(
                    LifecycleLogService::LEVEL_ERROR,
                    self::COMPONENT,
                    'sibling_layer_restore_error',
                    ['entity' => $entity, 'basename' => $basename, 'error' => $msg]
                );
                continue;
            }

            // Register in manifest
            $layerEntry = [
                'filename'   => $basename,
                'sha256'     => $finalSha256,
                'bytes'      => $bytes,
                'kind'       => 'recovered',
                'created_at' => date('c'),
                'persist_path' => $activePath,
            ];
            $register($entity, $layerEntry);

            LifecycleLogService::log(
                LifecycleLogService::LEVEL_INFO,
                self::COMPONENT,
                'sibling_layer_restored',
                [
                    'entity'      => $entity,
                    'basename'    => $basename,
                    'sha256'      => $finalSha256,
                    'bytes'       => $bytes,
                    'target_path' => $target,
                ]
            );

            $restored++;
        }

        $ok = (count($errors) === 0 && $restored > 0);

        if ($restored > 0 || $errors !== []) {
            LifecycleLogService::log(
                $errors === [] ? LifecycleLogService::LEVEL_INFO : LifecycleLogService::LEVEL_WARN,
                self::COMPONENT,
                'legacy_unmanaged_recovery_complete',
                [
                    'entity'   => $entity,
                    'restored' => $restored,
                    'skipped'  => $skipped,
                    'errors'   => $errors,
                ]
            );
        }

        return [
            'ok'       => $ok,
            'restored' => $restored,
            'skipped'  => $skipped,
            'errors'   => $errors,
        ];
    }

    // --- Internal helpers ------------------------------------------------------

    /**
     * Build the list of candidate sibling directories to scan.
     * Extracted for reuse by both discoverSiblings() and findSiblingLayers().
     *
     * @return array{0: string[]}
     */
    private static function buildSiblingCandidateDirs(): array {
        $pluginBase    = StoragePathResolver::pluginBase();
        $parentDir     = dirname($pluginBase);
        $candidateDirs = [];

        $subDirs = @glob($pluginBase . '/*', GLOB_ONLYDIR);
        if (is_array($subDirs)) {
            foreach ($subDirs as $dir) {
                $base = basename($dir);
                if (
                    stripos($base, 'backup') !== false
                    || $base === 'migrated_legacy_data'
                    || substr($base, -4) === '_old'
                    || substr($base, -4) === '.bak'
                    || substr($base, -7) === '.backup'
                ) {
                    $candidateDirs[] = $dir;
                }
            }
        }

        $parentSiblings = @glob($parentDir . '/unraid-aicliagents*', GLOB_ONLYDIR);
        if (is_array($parentSiblings)) {
            foreach ($parentSiblings as $dir) {
                if ($dir !== $pluginBase) {
                    $candidateDirs[] = $dir;
                }
            }
        }

        return [$candidateDirs];
    }

    // --- R7: a newer recovered layer replaces the older rolling busy snapshot ---

    /** Folder of the busy-snapshot marker files. Tests may override it. */
    private static function busySnapshotDir(): string {
        $e = getenv('AICLI_BUSY_SNAPSHOT_DIR');
        return ($e !== false && $e !== '') ? rtrim($e, '/') : SecretPaths::stateRoot();
    }

    /** Folder of the mount-operation lock files. Tests may override it. */
    private static function mountOpLockDir(): string {
        $e = getenv('AICLI_MOUNT_OP_LOCK_DIR');
        return ($e !== false && $e !== '') ? rtrim($e, '/') : '/var/run';
    }

    /** Sequence number of a delta layer name of this home, or null if the name does not fit. */
    private static function homeDeltaSeq(string $id, string $name): ?int {
        if ($name === '' || basename($name) !== $name) {
            return null;
        }
        $prefix = 'home_' . $id . '_delta_';
        if (strpos($name, $prefix) !== 0) {
            return null;
        }
        if (!preg_match('/^(\d{10})_\d{8}T\d{6}Z\.sqsh$/D', substr($name, strlen($prefix)), $m)) {
            return null;
        }
        return (int)$m[1];
    }

    /**
     * True when the file looks like a complete squashfs: not empty, starts with
     * the magic 'hsqs', and the size the header claims (bytes_used, offset 40)
     * is above zero and not larger than the file. A layer that is still being
     * written has no valid bytes_used yet.
     */
    private static function looksLikeCompleteSquashfs(string $path): bool {
        return LayerManifestService::looksLikeCompleteSquashfs($path);
    }

    private static function logRecoveredKept(string $entity, string $name, string $reason): void {
        LifecycleLogService::log(
            LifecycleLogService::LEVEL_INFO,
            self::COMPONENT,
            'recovered_layer_kept_as_layer',
            ['entity' => $entity, 'basename' => $name, 'reason' => $reason]
        );
    }

    /**
     * Add a recovered layer to the manifest.
     *
     * Normal case: add it as a layer (kind 'recovered'), as always.
     * R7 case: the entity is a HOME, the layer is a delta, the busy-snapshot
     * marker of that home names an older delta that the manifest lists, the
     * recovered layer has a higher sequence number and is a complete squashfs.
     * Then the older snapshot is fully contained in the recovered layer (a busy
     * home never trims its upper), so the recovered layer REPLACES it:
     * manifest write first, then the old file is removed, then the marker is
     * rewritten. Same rule as _replace_busy_snapshot in common.sh.
     *
     * Never throws. Any doubt means the normal add.
     *
     * @param array<string, mixed> $layerEntry
     */
    public static function addRecoveredLayer(string $entity, array $layerEntry): bool {
        $name = (string)($layerEntry['filename'] ?? '');
        try {
            $reason = self::tryReplaceBusySnapshot($entity, $layerEntry);
            if ($reason === null) {
                return true; // replaced; already logged
            }
            self::logRecoveredKept($entity, $name, $reason);
        } catch (\Throwable $e) {
            self::logRecoveredKept($entity, $name, 'exception');
        }
        return LayerManifestService::addLayer($entity, $layerEntry, true);
    }

    /**
     * Try the R7 replace. Returns null when it replaced the old snapshot, or a
     * short reason string when the rule did not apply (nothing was changed).
     *
     * @param array<string, mixed> $layerEntry
     */
    private static function tryReplaceBusySnapshot(string $entity, array $layerEntry): ?string {
        [$type, $id] = self::parseEntity($entity);
        if ($type !== 'home' || $id === null) {
            return 'not_a_home';
        }
        $new    = (string)($layerEntry['filename'] ?? '');
        $newSeq = self::homeDeltaSeq($id, $new);
        if ($newSeq === null) {
            return 'not_a_home_delta_layer';
        }
        $safe   = preg_replace('/[^a-zA-Z0-9_-]/', '_', $id);
        $marker = self::busySnapshotDir() . '/.bake_busy_snapshot_home_' . $safe;
        if (!is_file($marker)) {
            return 'no_marker';
        }

        // Where the layers live.
        $dir = (string)($layerEntry['persist_path'] ?? '');
        if ($dir === '') {
            $ent = LayerManifestService::getEntity($entity);
            $dir = (string)($ent['current_persistence_path'] ?? '');
        }
        if ($dir === '' || !is_file($dir . '/' . $new)) {
            return 'layer_file_not_found';
        }
        // The recovered layer must be complete and readable.
        if (!self::looksLikeCompleteSquashfs($dir . '/' . $new)) {
            return 'recovered_layer_not_verified';
        }
        $size = (int)@filesize($dir . '/' . $new);
        if (isset($layerEntry['bytes']) && (int)$layerEntry['bytes'] > 0 && (int)$layerEntry['bytes'] !== $size) {
            return 'recovered_layer_size_mismatch';
        }
        if (LayerManifestService::computeFileSha256($dir . '/' . $new) === null) {
            return 'recovered_layer_unreadable';
        }

        // Take the same mount-operation lock the bake and op_mount take. Non-blocking poll.
        $lockPath = self::mountOpLockDir() . '/aicli-mount-op-home-' . $safe . '.lock';
        $lockFd   = @fopen($lockPath, 'c');
        if ($lockFd === false) {
            return 'mount_lock_unavailable';
        }
        try {
            $got      = false;
            $deadline = microtime(true) + 5.0;
            do {
                if (@flock($lockFd, LOCK_EX | LOCK_NB)) {
                    $got = true;
                    break;
                }
                usleep(100000);
            } while (microtime(true) < $deadline);
            if (!$got) {
                return 'mount_lock_busy';
            }

            // Read the marker UNDER the lock. A missing marker means op_mount cleared it:
            // the old snapshot may now be mounted, so keep everything.
            $old = @file_get_contents($marker);
            if (!is_string($old) || $old === '') {
                return 'no_marker';
            }
            $old = trim($old);
            if ($old === '__none__') {
                return 'marker_has_no_snapshot';
            }
            $oldSeq = self::homeDeltaSeq($id, $old);
            if ($oldSeq === null) {
                return 'marker_name_invalid';
            }
            if ($old === $new) {
                return 'marker_names_this_layer';
            }
            if ($newSeq <= $oldSeq) {
                return 'recovered_layer_not_newer';
            }
            $oldPath = $dir . '/' . $old;
            if (!is_file($oldPath) || is_link($oldPath)) {
                return 'old_snapshot_file_missing';
            }
            // The old snapshot must be listed in the manifest.
            $ent    = LayerManifestService::getEntity($entity);
            $listed = false;
            foreach (($ent['expected_layers'] ?? []) as $l) {
                if ((string)($l['filename'] ?? '') === $old) {
                    $listed = true;
                    break;
                }
            }
            if (!$listed) {
                return 'marker_layer_not_in_manifest';
            }

            // Record the new layer and drop the old one in one atomic manifest write.
            $entry = $layerEntry;
            $entry['sha256']       = LayerManifestService::computeFileSha256($dir . '/' . $new);
            $entry['bytes']        = $size;
            $entry['persist_path'] = $dir;
            if (!LayerManifestService::replaceLayer($entity, $entry, $old)) {
                return 'manifest_replace_failed';
            }

            // The manifest no longer lists the old file. Only now remove it.
            $removed = @unlink($oldPath);

            // Marker names the new layer. Write a temp file and rename it.
            $tmp = $marker . '.tmp.' . getmypid();
            if (@file_put_contents($tmp, $new) === false || !@rename($tmp, $marker)) {
                @unlink($tmp);
                // A stale marker would name a deleted file. No marker is safe (bake keeps all layers).
                @unlink($marker);
            }

            LifecycleLogService::log(
                LifecycleLogService::LEVEL_INFO,
                self::COMPONENT,
                'recovered_layer_replaced_busy_snapshot',
                ['entity' => $entity, 'previous' => $old, 'current' => $new, 'old_file_removed' => $removed]
            );
            return null;
        } finally {
            @flock($lockFd, LOCK_UN);
            @fclose($lockFd);
        }
    }

    /** @return array{0: string|null, 1: string|null} */
    private static function parseEntity(string $entity): array {
        $parts = explode('/', $entity, 2);
        if (count($parts) !== 2 || $parts[0] === '' || $parts[1] === '') {
            return [null, null];
        }
        if ($parts[0] !== 'home' && $parts[0] !== 'agent') {
            return [null, null];
        }
        return [$parts[0], $parts[1]];
    }

    private static function lifecycleLevel(string $state): string {
        if (in_array($state, self::CRITICAL_STATES, true)) {
            return LifecycleLogService::LEVEL_CRITICAL;
        }
        if (in_array($state, [self::STATE_LEGACY_UNMANAGED, self::STATE_PATH_DRIFT, self::STATE_UNTRACKED], true)) {
            return LifecycleLogService::LEVEL_WARN;
        }
        return LifecycleLogService::LEVEL_INFO;
    }

    private static function readManifestHostId(): ?string {
        $path = StoragePathResolver::manifestPath();
        if (!file_exists($path)) {
            return null;
        }
        $raw     = @file_get_contents($path);
        $decoded = ($raw !== false && $raw !== '') ? json_decode($raw, true) : null;
        if (!is_array($decoded)) {
            return null;
        }
        $id = $decoded['host_id'] ?? null;
        return is_string($id) ? trim($id) : null;
    }

    private static function currentHostId(): string {
        $raw = @file_get_contents('/etc/machine-id');
        return ($raw !== false) ? trim($raw) : '';
    }
}
