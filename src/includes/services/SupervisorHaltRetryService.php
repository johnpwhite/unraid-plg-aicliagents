<?php

/**
 * <module_context>
 *     <name>SupervisorHaltRetryService</name>
 *     <description>Lists supervisor layer halts. Queues and runs the person-only "Check layers again" job that clears a corrupt_layers halt only when every saved layer passes a fresh check.</description>
 *     <dependencies>HumanIdentity, ActivityService, SupervisorService, LayerManifestService, StoragePathResolver</dependencies>
 *     <constraints>Only a signed-in person can queue a retry. The web request only queues the job (op haltretry). The supervisor starts scripts/storage/halt-retry.php, which calls runJob(). runJob() holds the shared entity lock and clears the halt only after every layer passes. This is the only caller of SupervisorService::clearHalt. State files live in AICLI_HALT_RETRY_STATE_DIR (default under the plugin state root).</constraints>
 * </module_context>
 */

namespace AICliAgents\Services;

/**
 * Human retry path for the supervisor's durable layer-integrity halt (#1131).
 * A halt is removed only after every manifest layer passes a fresh check.
 */
final class SupervisorHaltRetryService
{
    public const KIND = 'corrupt_layers';
    /** The supervisor op name. Lower-case letters only: SupervisorService::enqueue() removes every other character. */
    public const OP = 'haltretry';
    /** The queue reason that lets the supervisor run the op on a halted entity. */
    public const REASON = 'user_halt_retry';

    public static function isOp(string $op): bool
    {
        return $op === self::OP;
    }

    /** True for a home or agent id that is safe to use in a file name. '.' and '..' are not ids. */
    public static function validTarget(string $type, string $id): bool
    {
        return in_array($type, ['home', 'agent'], true)
            && $id !== '.' && $id !== '..'
            && preg_match('/^[A-Za-z0-9._-]{1,64}$/D', $id) === 1;
    }

    public static function stateDir(): string
    {
        $env = getenv('AICLI_HALT_RETRY_STATE_DIR');
        return ($env !== false && $env !== '') ? rtrim($env, '/') : SecretPaths::stateRoot() . '/halt-retry';
    }

    /** @return array<int,array<string,mixed>> */
    public static function listCorruptLayerHalts(): array
    {
        $dir = SupervisorService::haltsDir();
        $rows = [];
        foreach (@glob(rtrim($dir, '/') . '/*:' . self::KIND) ?: [] as $path) {
            if (!is_file($path)
                || !preg_match('/^(home|agent)_([A-Za-z0-9._-]{1,64}):' . self::KIND . '$/D', basename($path), $m)
                || !self::validTarget($m[1], $m[2])) {
                continue;
            }
            $mtime = @filemtime($path);
            $rows[] = [
                'type' => $m[1],
                'id' => $m[2],
                'state' => self::KIND,
                'halted_at' => $mtime ? gmdate('Y-m-d\TH:i:s\Z', $mtime) : '',
                'details' => [],
                'recommended_action' => 'review_manifest',
                'supervisor_kind' => self::KIND,
            ];
        }
        usort($rows, static fn(array $a, array $b): int => [$a['type'], $a['id']] <=> [$b['type'], $b['id']]);
        return $rows;
    }

    // ------------------------------------------------------------------
    // Web request side: queue the job. Nothing here reads a layer.
    // ------------------------------------------------------------------

    /**
     * Queue the layer check for one halt, for the signed-in person.
     * The status is "queued" (the job id is in the answer), "not_halted" (no saved-layer halt exists
     * any more) or "error". The halt is never changed here.
     *
     * @param array<string,callable> $seams test seams: enqueue (fn(type,id,op,reason,prio,jobId): bool), wake (fn(): void),
     *        find_active_job (fn(type,id,op): ?array)
     * @return array<string,mixed>
     */
    public static function queue(string $type, string $id, array $seams = []): array
    {
        self::purgeStaleState();
        if (!self::validTarget($type, $id)) {
            return ['status' => 'error', 'message' => 'Choose valid home or agent storage, then try again.'];
        }
        if (HumanIdentity::current() === null) {
            return ['status' => 'error', 'message' => 'Only a signed-in person can check saved layers. The storage halt remains.'];
        }
        $entity = $type . '/' . $id;
        if (!is_file(self::markerPath($entity))) {
            return ['status' => 'not_halted', 'message' => 'There is no saved-layer halt to check for ' . $entity . '. It may be cleared already.'];
        }

        // Two clicks at once must queue one job: the check of "is a job queued" and the enqueue happen
        // under one per-entity request lock (taken without blocking, with a short retry).
        $reqLock = self::takeRequestLock($type, $id);
        if ($reqLock === null) {
            return ['status' => 'error', 'message' => 'Another check of ' . $entity . ' is starting. Wait a moment, then look in the Activity tray.'];
        }
        try {
            return self::queueLocked($type, $id, $entity, $seams);
        } finally {
            @flock($reqLock, LOCK_UN);
            @fclose($reqLock);
        }
    }

    /** @param array<string,callable> $seams @return array<string,mixed> */
    private static function queueLocked(string $type, string $id, string $entity, array $seams): array
    {
        $find = $seams['find_active_job'] ?? static function (string $t, string $i, string $op): ?array {
            return SupervisorService::findActiveJob($t, $i, $op);
        };
        if ($find($type, $id, self::OP) !== null) {
            return ['status' => 'error', 'reason' => 'already_queued',
                'message' => 'A layer check of ' . $entity . ' is already waiting or running. Watch the Activity tray for progress.'];
        }
        $jobId = SupervisorService::generateJobId(self::OP, $type, $id);
        $actor = HumanIdentity::name();
        if (!self::writeJson(self::path($jobId, 'opts.json'), ['type' => $type, 'id' => $id, 'actor' => $actor])) {
            return ['status' => 'error', 'message' => 'The plugin could not prepare the check. The storage halt remains. Try again.'];
        }
        $activityId = 'storage_job_' . $jobId;
        $activity = ActivityService::register($activityId, 'storage', 'Check saved layers for ' . $type . ' ' . $id, [
            'step' => 'Queued', 'progress' => 5,
            'meta' => ['jobId' => $jobId, 'cancel' => 'none', 'tool' => 'supervisor_halt_retry', 'entity' => $entity],
        ]);
        if ($activity === null) {
            self::cleanup($jobId);
            return ['status' => 'error', 'message' => 'The Activity tray could not record this check. The storage halt remains.'];
        }
        $enqueue = $seams['enqueue'] ?? static function (string $t, string $i, string $op, string $reason, int $prio, string $job): bool {
            return SupervisorService::enqueue($t, $i, $op, $reason, $prio, $job);
        };
        if (!$enqueue($type, $id, self::OP, self::REASON, 5, $jobId)) {
            self::cleanup($jobId);
            ActivityService::fail($activityId, 'The plugin could not queue the check. The storage halt remains.', 'Press Check layers again to try once more.');
            return ['status' => 'error', 'message' => 'The plugin could not queue the check. The storage halt remains. Try again.'];
        }
        if (isset($seams['wake'])) { ($seams['wake'])(); } else { SupervisorService::wake(); }
        return [
            'status' => 'queued', 'job_id' => $jobId, 'activity_id' => $activityId,
            'message' => 'Checking the saved layers. Watch the Activity tray for progress.',
        ];
    }

    /** @return resource|null the held lock, or null when another request holds it */
    private static function takeRequestLock(string $type, string $id)
    {
        $dir = self::stateDir();
        if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) return null;
        $fp = @fopen($dir . '/request-' . $type . '-' . preg_replace('/[^A-Za-z0-9_-]/', '_', $id) . '.lock', 'c');
        if ($fp === false) return null;
        for ($try = 0; $try < 20; $try++) {
            if (@flock($fp, LOCK_EX | LOCK_NB)) return $fp;
            usleep(50000);
        }
        @fclose($fp);
        return null;
    }

    /** Remove state files that no tray sync took away (a job that never ran, or a supervisor that stopped). */
    private static function purgeStaleState(): void
    {
        $limit = time() - 2 * 86400;
        foreach (@glob(self::stateDir() . '/haltretry-*') ?: [] as $file) {
            if (is_file($file) && (int)@filemtime($file) < $limit) @unlink($file);
        }
    }

    /**
     * Read-only state of a queued check, for the overlay poll. It reads the Activity row that
     * SupervisorService::syncJobActivities() keeps in step with the supervisor job.
     *
     * @param (callable():void)|null $sync test seam: replaces the sync of the tray rows with the job ledger
     * @return array{status:string,state:string,message:string}
     */
    public static function statusFor(string $jobId, ?callable $sync = null): array
    {
        if (preg_match('/^[A-Za-z0-9][A-Za-z0-9._\-]{0,127}$/D', $jobId) !== 1 || strpos($jobId, self::OP . '-') !== 0) {
            return ['status' => 'error', 'state' => 'unknown', 'message' => 'job_id is not a layer check.'];
        }
        if ($sync !== null) { $sync(); } else { SupervisorService::syncJobActivities(); }
        $entry = ActivityService::get('storage_job_' . $jobId);
        if (!is_array($entry)) {
            return ['status' => 'ok', 'state' => 'unknown', 'message' => 'The check is not in the Activity tray any more.'];
        }
        $s = (string)($entry['status'] ?? '');
        if ($s === 'done') {
            return ['status' => 'ok', 'state' => 'done', 'message' => (string)($entry['step'] ?? '')];
        }
        if ($s === 'failed' || $s === 'cancelled') {
            return ['status' => 'ok', 'state' => 'failed', 'message' => (string)($entry['error'] ?? 'The check did not finish. The storage halt remains.')];
        }
        return ['status' => 'ok', 'state' => 'running', 'message' => (string)($entry['step'] ?? '')];
    }

    // ------------------------------------------------------------------
    // Supervisor side: the job itself (scripts/storage/halt-retry.php).
    // ------------------------------------------------------------------

    /** Tray step text for a running job. */
    public static function runningStep(string $jobId): string
    {
        $p = self::readJson(self::path($jobId, 'progress.json'));
        $n = (int)($p['index'] ?? 0);
        $of = (int)($p['total'] ?? 0);
        if (($p['phase'] ?? '') === 'layers' && $n > 0 && $of > 0) {
            return 'Checking saved layer ' . $n . ' of ' . $of;
        }
        return 'Looking at the saved layers';
    }

    /** Tray percentage for a running job. */
    public static function runningProgress(string $jobId): int
    {
        $p = self::readJson(self::path($jobId, 'progress.json'));
        $n = (int)($p['index'] ?? 0);
        $of = (int)($p['total'] ?? 0);
        if (($p['phase'] ?? '') === 'layers' && $n > 0 && $of > 0) {
            return 10 + (int)floor(80 * ($n - 1) / $of);
        }
        return 10;
    }

    /** One plain sentence for the finished job ('' when the result is missing). */
    public static function doneStep(string $jobId): string
    {
        $r = self::readJson(self::path($jobId, 'result.json'));
        return mb_substr(trim((string)($r['message'] ?? '')), 0, 300);
    }

    /** The reason a failed job wrote; '' when none. */
    public static function failureReason(string $jobId): string
    {
        $r = self::readJson(self::path($jobId, 'result.json'));
        return mb_substr(trim((string)($r['message'] ?? '')), 0, 300);
    }

    /** Remove the state files of a finished job after the tray has read them. */
    public static function cleanup(string $jobId): void
    {
        foreach (['opts.json', 'progress.json', 'result.json'] as $s) @unlink(self::path($jobId, $s));
    }

    /**
     * Run a queued check. Returns the process exit code: 0 done, 1 failed.
     * The halt is cleared only when every saved layer passes.
     *
     * @param array<string,callable> $seams test seams: during_check (fn(string $phase): void), called after the layers pass and before the final comparison
     */
    public static function runJob(string $jobId, array $seams = []): int
    {
        $o = self::readJson(self::path($jobId, 'opts.json'));
        $type = (string)($o['type'] ?? '');
        $id = (string)($o['id'] ?? '');
        if (!self::validTarget($type, $id)) {
            self::writeJson(self::path($jobId, 'result.json'), ['status' => 'error', 'message' => 'The job has no valid home or agent. The storage halt remains.']);
            return 1;
        }
        self::writeJson(self::path($jobId, 'progress.json'), ['phase' => 'start', 'ts' => time()]);

        $lockDir = rtrim((string)(getenv('AICLI_BAKE_LOCK_DIR') ?: '/var/run'), '/');
        $lockId = preg_replace('/[^A-Za-z0-9_-]/', '_', $id);
        $lockPath = $lockDir . '/aicli-bake-' . $type . '-' . $lockId . '.lock';
        $lock = @fopen($lockPath, 'c');
        if ($lock === false || !@flock($lock, LOCK_EX | LOCK_NB)) {
            if (is_resource($lock)) @fclose($lock);
            return self::finishJob($jobId, [
                'status' => 'error',
                'message' => 'Storage is busy. The check did not run, and the halt remains. Try again when storage is idle.',
            ]);
        }
        // Say who holds the lock (like the supervisor's reconcile): a bake that meets it waits for this short check.
        $ownerPath = $lockPath . '.owner';
        @file_put_contents($ownerPath, sprintf("op=halt_retry pid=%d since=%d\n", getmypid(), time()));
        try {
            $result = self::checkAndClear($jobId, $type, $id, $seams);
        } catch (\Throwable $e) {
            LogService::log('Layer check ' . $jobId . ' stopped: ' . $e->getMessage(), LogService::LOG_ERROR, 'SupervisorHaltRetry');
            $result = ['status' => 'error', 'message' => 'The plugin could not check the saved layers. The halt remains. Try again.'];
        } finally {
            @unlink($ownerPath);
            @flock($lock, LOCK_UN);
            @fclose($lock);
        }
        return self::finishJob($jobId, $result);
    }

    /**
     * End a job that cannot run (for example a job id that is not valid): write the reason where the tray
     * reads it and answer exit code 1. Exit code 2 would mean "deferred" to the supervisor, with no requeue.
     */
    public static function failJob(string $jobId, string $message): int
    {
        return self::finishJob($jobId, ['status' => 'error', 'message' => $message]);
    }

    /** @param array{status:string,message:string} $result */
    private static function finishJob(string $jobId, array $result): int
    {
        self::writeJson(self::path($jobId, 'result.json'), $result + ['ts' => time()]);
        return $result['status'] === 'ok' ? 0 : 1;
    }

    /** @param array<string,callable> $seams @return array{status:string,message:string} */
    private static function checkAndClear(string $jobId, string $type, string $id, array $seams): array
    {
        $entity = $type . '/' . $id;
        $marker = self::markerPath($entity);
        if (!is_file($marker)) {
            return ['status' => 'ok', 'message' => 'The storage halt was already gone. Nothing was changed.'];
        }
        $markerIdentity = self::identity($marker);
        $markerReason = trim((string)@file_get_contents($marker));
        if ($markerIdentity === null || $markerReason === '') {
            return ['status' => 'error', 'message' => 'The storage halt could not be read. It remains in place.'];
        }

        $entry = LayerManifestService::getEntity($entity);
        if (!is_array($entry)) {
            return ['status' => 'error', 'message' => 'The plugin cannot find the saved layer list. The storage halt remains.'];
        }
        $layers = $entry['expected_layers'] ?? null;
        if (!is_array($layers)) {
            return ['status' => 'error', 'message' => 'The plugin cannot read the saved layer list. The storage halt remains.'];
        }
        if ($layers === []) {
            // Nothing can be corrupt: the supervisor raises this halt only for a listed layer.
            // The clear still needs the unchanged-halt and unchanged-list checks of every other path.
            if (isset($seams['during_check'])) { ($seams['during_check'])('after_layers'); }
            return self::finishCheck($entity, $layers, (string)($entry['current_persistence_path'] ?? ''), [], $marker, $markerIdentity, $markerReason,
                'This storage has no saved layers to check, so the halt is cleared.');
        }

        $persist = $type === 'home'
            ? StoragePathResolver::homePersistPath($id)
            : StoragePathResolver::agentPersistPath();
        $manifestPath = (string)($entry['current_persistence_path'] ?? '');
        if ($manifestPath !== '' && rtrim($manifestPath, '/') !== rtrim($persist, '/')) {
            return ['status' => 'error', 'message' => 'The storage folder changed after this halt. Check the storage settings, then try again. The halt remains.'];
        }

        $identities = [];
        $verified = 0;
        $total = count($layers);
        $index = 0;
        foreach ($layers as $layer) {
            $index++;
            self::writeJson(self::path($jobId, 'progress.json'), ['phase' => 'layers', 'index' => $index, 'total' => $total, 'ts' => time()]);
            $name = is_array($layer) ? (string)($layer['filename'] ?? '') : '';
            $expected = is_array($layer) ? strtolower((string)($layer['sha256'] ?? '')) : '';
            if ($name === '' || $name === '.' || $name === '..'
                || basename($name) !== $name || str_contains($name, '\\')) {
                return ['status' => 'error', 'message' => 'The plugin cannot verify every saved layer. The storage halt remains.'];
            }
            $path = rtrim($persist, '/') . '/' . $name;
            // A listed layer must exist as a regular file, whatever its checksum is. The supervisor's
            // reconcile raises its own halt for a missing layer, so a missing file never clears a halt.
            if (is_link($path) || !is_file($path)) {
                return ['status' => 'error', 'message' => 'The saved layer ' . $name . ' is missing. The storage halt remains.'];
            }
            // The supervisor's reconcile skips the checksum test of a placeholder or short checksum. The same rule here.
            if ($expected === '' || $expected === 'smoke' || strlen($expected) < 32) {
                $kept = self::identity($path);
                if ($kept === null) {
                    return ['status' => 'error', 'message' => 'The saved layer ' . $name . ' is missing. The storage halt remains.'];
                }
                $identities[$path] = $kept;
                continue;
            }
            if (!preg_match('/^[a-f0-9]{64}$/D', $expected)) {
                return ['status' => 'error', 'message' => 'The saved layer ' . $name . ' has a checksum that the plugin cannot read. The storage halt remains.'];
            }
            $check = self::verifyLayer($path, $expected, $name);
            if (!$check['ok']) return ['status' => 'error', 'message' => $check['message']];
            $identities[$path] = $check['identity'];
            $verified++;
        }

        if (isset($seams['during_check'])) { ($seams['during_check'])('after_layers'); }
        $message = $verified === 0
            ? 'No saved layer has a checksum to verify, so the halt is cleared.'
            : 'All saved layers passed the integrity check. The storage halt is cleared.';
        return self::finishCheck($entity, $layers, $manifestPath, $identities, $marker, $markerIdentity, $markerReason, $message);
    }

    /**
     * The last step of a check: nothing changed while the layers were read (files, layer list, halt file),
     * then the halt is cleared. Every path that clears a halt goes through here.
     *
     * @param array<int,mixed> $layers
     * @param array<string,string> $identities
     * @return array{status:string,message:string}
     */
    private static function finishCheck(string $entity, array $layers, string $manifestPath, array $identities, string $marker, ?string $markerIdentity, string $markerReason, string $okMessage): array
    {
        foreach ($identities as $path => $identity) {
            if (self::identity($path) !== $identity) {
                return ['status' => 'error', 'message' => 'A saved layer changed during the check. The storage halt remains. Try again.'];
            }
        }
        $latest = LayerManifestService::getEntity($entity);
        if (!is_array($latest)
            || ($latest['expected_layers'] ?? null) !== $layers
            || (string)($latest['current_persistence_path'] ?? '') !== $manifestPath) {
            return ['status' => 'error', 'message' => 'The saved layer list changed during the check. The storage halt remains. Try again.'];
        }
        if (self::identity($marker) !== $markerIdentity || trim((string)@file_get_contents($marker)) !== $markerReason) {
            return ['status' => 'error', 'message' => 'The storage state changed during the check. The halt remains. Try again.'];
        }
        return self::clearAfterCheck($entity, $okMessage);
    }

    /** @return array{status:string,message:string} */
    private static function clearAfterCheck(string $entity, string $okMessage): array
    {
        if (!SupervisorService::clearHalt($entity, self::KIND)) {
            return ['status' => 'error', 'message' => 'All saved layers passed the check, but the plugin could not clear the halt. Try again.'];
        }
        return ['status' => 'ok', 'message' => $okMessage];
    }

    /** @return array{ok:bool,message:string,identity?:string} */
    private static function verifyLayer(string $path, string $expected, string $name): array
    {
        if (!is_file($path)) {
            return ['ok' => false, 'message' => 'The saved layer ' . $name . ' is missing. The storage halt remains.'];
        }
        $before = self::identity($path);
        $first = @hash_file('sha256', $path);
        $after = self::identity($path);
        if ($before === null || $first === false || $after === null || $before !== $after) {
            return ['ok' => false, 'message' => 'The saved layer ' . $name . ' changed during the check. The storage halt remains. Try again.'];
        }
        if (hash_equals($expected, strtolower($first))) {
            return ['ok' => true, 'message' => '', 'identity' => $after];
        }
        $second = @hash_file('sha256', $path);
        $final = self::identity($path);
        if ($second === false || $final === null || $after !== $final || !hash_equals(strtolower($first), strtolower($second))) {
            return ['ok' => false, 'message' => 'The saved layer ' . $name . ' changed during the check. The storage halt remains. Try again.'];
        }
        return ['ok' => false, 'message' => 'The saved layer ' . $name . ' still fails its integrity check. The storage halt remains.'];
    }

    private static function identity(string $path): ?string
    {
        clearstatcache(true, $path);
        $stat = @stat($path);
        if (!is_array($stat)) return null;
        return implode(':', [(string)$stat['dev'], (string)$stat['ino'], (string)$stat['size'], (string)$stat['mtime'], (string)$stat['ctime']]);
    }

    private static function markerPath(string $entity): string
    {
        // Keep this name aligned with _halt_path() in aicli-supervisor.sh.
        return rtrim(SupervisorService::haltsDir(), '/') . '/' . str_replace(['/', ' '], '_', $entity) . ':' . self::KIND;
    }

    private static function path(string $jobId, string $suffix): string
    {
        return self::stateDir() . '/' . preg_replace('/[^A-Za-z0-9._\-]/', '_', $jobId) . '.' . $suffix;
    }

    /** @param array<string,mixed> $data */
    private static function writeJson(string $path, array $data): bool
    {
        $dir = dirname($path);
        if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) return false;
        $tmp = $path . '.tmp.' . getmypid();
        if (@file_put_contents($tmp, json_encode($data)) === false) return false;
        return @rename($tmp, $path);
    }

    /** @return array<string,mixed> */
    private static function readJson(string $path): array
    {
        $raw = @file_get_contents($path);
        $d = is_string($raw) ? json_decode($raw, true) : null;
        return is_array($d) ? $d : [];
    }
}
