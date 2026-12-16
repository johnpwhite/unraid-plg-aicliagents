<?php
/**
 * <module_context>
 *     <name>BackgroundJobStore</name>
 *     <description>Durable, atomic storage for background job records, logs, and pending notices.</description>
 *     <dependencies>SecretPaths, AtomicWriteService</dependencies>
 *     <constraints>All mutations take a non-blocking lock. Job data is kept outside tmpfs and /mnt/user.</constraints>
 * </module_context>
 */

namespace AICliAgents\Services;

final class BackgroundJobStore
{
    private static function dir(): string
    {
        $testDir = getenv('AICLI_BACKGROUND_JOBS_DIR');
        if (defined('AICLI_TEST_TMP') && is_string($testDir) && $testDir !== '') return rtrim($testDir, '/');
        return SecretPaths::flashData('background-jobs');
    }

    private static function ensureDir(string $path): bool
    {
        if (is_link($path)) return false;
        if (!is_dir($path) && !@mkdir($path, 0700, true) && !is_dir($path)) return false;
        @chmod($path, 0700);
        return true;
    }

    private static function validId(string $id): bool
    {
        return preg_match('/^bj_[0-9]{8}_[a-f0-9]{16}$/D', $id) === 1;
    }

    private static function recordPath(string $id): string
    {
        return self::dir() . '/jobs/' . $id . '.json';
    }

    /** @return resource|false */
    public static function lock(string $name = 'store', float $deadlineSeconds = 3.0)
    {
        $base = self::dir();
        if (!self::ensureDir($base)) return false;
        $safe = preg_match('/^[a-z0-9_-]{1,48}$/D', $name) === 1 ? $name : 'store';
        // #1009: the folder is in the flash data folder, which a helper can write: never open a lock through a link there.
        $path = $base . '/' . $safe . '.lock';
        $handle = self::openLock($path);
        if (!is_resource($handle)) return false;
        $deadline = microtime(true) + max(0.1, min(10.0, $deadlineSeconds));
        do {
            if (@flock($handle, LOCK_EX | LOCK_NB)) {
                if (self::isCurrentLock($handle, $path)) return $handle;
                // #1370: pruneLocks() removed this file while we waited. Take the file that has the name now.
                fclose($handle);
                $handle = self::openLock($path);
                if (!is_resource($handle)) return false;
                if (microtime(true) < $deadline) continue;
            }
            if (microtime(true) >= $deadline) break;
            usleep(50000);
        } while (true);
        fclose($handle);
        return false;
    }

    /** Open a lock file, never through a link. The folder can change between two calls. @phpstan-impure @return resource|false */
    private static function openLock(string $path)
    {
        return SecretPaths::linkInFlashDataPath($path) ? false : @fopen($path, 'c');
    }

    /** #1370: is the open lock file still the one in the folder? @param resource $handle */
    public static function isCurrentLock($handle, string $path): bool
    {
        clearstatcache(true, $path);
        $open = @fstat($handle);
        $named = @stat($path);
        return is_array($open) && is_array($named) && $open['ino'] === $named['ino'] && $open['dev'] === $named['dev'];
    }

    /**
     * #1370: remove the lock files that nothing needs: older than one day, held by nobody, and their job record or waiting
     * notice is gone. Returns the number removed (at most $limit in one pass).
     */
    public static function pruneLocks(int $limit = 500): int
    {
        $base = self::dir();
        if (!is_dir($base) || is_link($base)) return 0;
        $keep = [];
        foreach (glob($base . '/jobs/bj_*.json') ?: [] as $path) $keep[substr(basename($path, '.json'), -16)] = true;
        foreach (glob($base . '/pending/*.json') ?: [] as $path) $keep[substr(hash('sha256', basename($path, '.json')), 0, 20)] = true;
        $removed = 0;
        foreach (glob($base . '/*.lock') ?: [] as $path) {
            if ($removed >= $limit) break;
            if (preg_match('/^(?:(?:job|launch|log|dispatch)-([a-f0-9]{16})|pending-([a-f0-9]{20}))\.lock$/D', basename($path), $m) !== 1) continue;
            if (isset($keep[$m[2] ?? $m[1]]) || is_link($path) || (int)@filemtime($path) > time() - 86400) continue;
            $handle = @fopen($path, 'c');
            if (!is_resource($handle)) continue;
            if (@flock($handle, LOCK_EX | LOCK_NB) && self::isCurrentLock($handle, $path) && @unlink($path)) $removed++;
            fclose($handle);
        }
        return $removed;
    }

    /** @param resource $handle */
    public static function unlock($handle): void
    {
        if (is_resource($handle)) { @flock($handle, LOCK_UN); @fclose($handle); }
    }

    /** @return array<string,mixed>|null */
    public static function read(string $id): ?array
    {
        if (!self::validId($id)) return null;
        $path = self::recordPath($id);
        if (is_link($path) || !is_file($path)) return null;
        $raw = @file_get_contents($path);
        $row = is_string($raw) ? json_decode($raw, true) : null;
        return is_array($row) && (string)($row['id'] ?? '') === $id ? $row : null;
    }

    /** Remove one durable record. The caller holds the per-job lock and checks the latest state first. */
    public static function removeRecord(string $id): bool
    {
        if (!self::validId($id)) return false;
        $path = self::recordPath($id);
        if (is_link($path)) return false;
        if (!is_file($path)) return true;
        return @unlink($path);
    }

    /**
     * Change a record that exists. A record that a person cleared stays gone: a writer that read it earlier gets false.
     * @param array<string,mixed> $record
     */
    public static function update(array $record): bool
    {
        return self::write($record, true);
    }

    /** @param array<string,mixed> $record */
    public static function write(array $record, bool $mustExist = false): bool
    {
        $id = (string)($record['id'] ?? '');
        if (!self::validId($id)) return false;
        $dir = self::dir() . '/jobs';
        if (!self::ensureDir(self::dir()) || !self::ensureDir($dir)) return false;
        $lock = self::lock('job-' . substr($id, -16));
        if (!is_resource($lock)) return false;
        try {
            if ($mustExist && !is_file(self::recordPath($id))) return false;
            $current = self::read($id);
            $currentState = (string)($current['state'] ?? '');
            $nextState = (string)($record['state'] ?? '');
            $terminal = ['completed', 'failed', 'stopped', 'timed_out', 'interrupted'];
            // A delayed heartbeat must never replace a stop or recovery result.
            if (in_array($currentState, $terminal, true) && $nextState !== $currentState) return false;
            $json = json_encode($record, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            return is_string($json) && AtomicWriteService::write(self::recordPath($id), $json . "\n", 0600);
        } finally { self::unlock($lock); }
    }

    /** @return list<array<string,mixed>> */
    public static function all(): array
    {
        $dir = self::dir() . '/jobs';
        if (!self::ensureDir(self::dir()) || !self::ensureDir($dir)) return [];
        $rows = [];
        foreach (glob($dir . '/bj_*.json') ?: [] as $path) {
            if (is_link($path)) continue;
            $id = basename($path, '.json');
            $row = self::read($id);
            if ($row !== null) $rows[] = $row;
        }
        usort($rows, static fn(array $a, array $b): int => ((int)($b['createdAt'] ?? 0)) <=> ((int)($a['createdAt'] ?? 0)));
        return $rows;
    }

    public static function commandPath(string $id): string
    {
        return self::dir() . '/launch-' . $id . '.json';
    }

    /** @param array<string,mixed> $payload */
    public static function writeLaunch(string $id, array $payload): bool
    {
        if (!self::validId($id) || !self::ensureDir(self::dir())) return false;
        $json = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if (!is_string($json)) return false;
        $lock = self::lock('launch-' . substr($id, -16));
        if (!is_resource($lock)) return false;
        try { return AtomicWriteService::write(self::commandPath($id), $json, 0600); }
        finally { self::unlock($lock); }
    }

    /** @return array<string,mixed>|null */
    public static function takeLaunch(string $id): ?array
    {
        if (!self::validId($id)) return null;
        $lock = self::lock('launch-' . substr($id, -16));
        if (!is_resource($lock)) return null;
        try {
        $path = self::commandPath($id);
        if (is_link($path) || !is_file($path)) return null;
        $raw = @file_get_contents($path);
        @unlink($path);
        $data = is_string($raw) ? json_decode($raw, true) : null;
        return is_array($data) ? $data : null;
        } finally { self::unlock($lock); }
    }

    public static function removeLaunch(string $id): bool
    {
        if (!self::validId($id)) return false;
        $lock = self::lock('launch-' . substr($id, -16));
        if (!is_resource($lock)) return false;
        try {
            $path = self::commandPath($id);
            if (!is_file($path) && !is_link($path)) return true;
            return @unlink($path);
        } finally { self::unlock($lock); }
    }

    public static function appendLog(string $id, string $bytes, int $limit): array
    {
        if (!self::validId($id)) return ['written' => 0, 'truncated' => false];
        $dir = self::dir() . '/logs';
        if (!self::ensureDir(self::dir()) || !self::ensureDir($dir)) return ['written' => 0, 'truncated' => true];
        $path = $dir . '/' . $id . '.log';
        if (is_link($path) || SecretPaths::linkInFlashDataPath($path)) return ['written' => 0, 'truncated' => true]; // #1009
        $lock = self::lock('log-' . substr($id, -16));
        if (!is_resource($lock)) return ['written' => 0, 'truncated' => true];
        try {
            $fh = @fopen($path, 'ab');
            if (!is_resource($fh)) return ['written' => 0, 'truncated' => true];
            @chmod($path, 0600);
            $current = (int)(@filesize($path) ?: 0);
            // A zero cap means keep no output. It must never become an
            // accidental unlimited log.
            $room = max(0, $limit - $current);
            $piece = $room > 0 ? substr($bytes, 0, $room) : '';
            // The runner appends complete UTF-8 lines. Keep the durable log
            // valid when the byte cap falls inside a multi-byte character.
            while ($piece !== '' && preg_match('//u', $piece) !== 1) $piece = substr($piece, 0, -1);
            $written = $piece === '' ? 0 : (int)@fwrite($fh, $piece);
            if ($written < strlen($piece)) {
                $saved = substr($piece, 0, $written);
                while ($saved !== '' && preg_match('//u', $saved) !== 1) $saved = substr($saved, 0, -1);
                if (strlen($saved) < $written) @ftruncate($fh, $current + strlen($saved));
                $written = strlen($saved);
            }
            @fflush($fh);
            fclose($fh);
            return ['written' => $written, 'truncated' => $written < strlen($bytes)];
        } finally { self::unlock($lock); }
    }

    public static function logPath(string $id): string
    {
        return self::dir() . '/logs/' . $id . '.log';
    }

    /** @return array{notice:array<string,mixed>|null,revision:int} */
    public static function readPending(string $workspaceId): array
    {
        if (preg_match('/^[A-Za-z0-9_-]{1,64}$/D', $workspaceId) !== 1) return ['notice' => null, 'revision' => 0];
        $path = self::dir() . '/pending/' . $workspaceId . '.json';
        if (is_link($path) || !is_file($path)) return ['notice' => null, 'revision' => 0];
        $data = json_decode((string)@file_get_contents($path), true);
        return is_array($data) ? ['notice' => (is_array($data['notice'] ?? null) ? $data['notice'] : null), 'revision' => (int)($data['revision'] ?? 0)] : ['notice' => null, 'revision' => 0];
    }

    /** @param array<string,mixed> $notice */
    public static function queueNotice(string $workspaceId, array $notice): bool
    {
        if (preg_match('/^[A-Za-z0-9_-]{1,64}$/D', $workspaceId) !== 1) return false;
        $dir = self::dir() . '/pending';
        if (!self::ensureDir(self::dir()) || !self::ensureDir($dir)) return false;
        $path = $dir . '/' . $workspaceId . '.json';
        $lock = self::lock('pending-' . substr(hash('sha256', $workspaceId), 0, 20));
        if (!is_resource($lock)) return false;
        try {
            $old = self::readPending($workspaceId);
            $pending = $old['notice'] ?? [];
            $jobId = (string)($notice['jobId'] ?? '');
            $priorSeen = array_values(array_unique(array_merge((array)($pending['seenJobIds'] ?? []), (array)($pending['jobIds'] ?? []))));
            $newJob = $jobId !== '' && !in_array($jobId, $priorSeen, true);
            $seen = $priorSeen;
            if ($newJob) $seen[] = $jobId;
            $seen = array_values(array_filter($seen, static fn(string $id): bool => self::validId($id)));
            $ids = array_values(array_unique(array_merge((array)($pending['jobIds'] ?? []), [$jobId])));
            $ids = array_values(array_filter($ids, static fn(string $id): bool => self::validId($id)));
            $event = (string)($notice['event'] ?? 'finished');
            $count = max((int)($pending['count'] ?? 0), count($priorSeen)) + ($newJob ? 1 : 0);
            $combined = [
                'jobIds' => array_slice($ids, 0, 5), 'seenJobIds' => array_slice($seen, -128), 'count' => max($count, count($ids)),
                'lastJobId' => (string)($notice['jobId'] ?? ''), 'event' => $event,
                'status' => (string)($notice['status'] ?? 'running'), 'exitCode' => $notice['exitCode'] ?? null,
                'durationSeconds' => max(0, (int)($notice['durationSeconds'] ?? 0)),
                // #1087: only a line notice may carry job output; the store enforces it for every caller.
                'logPath' => (string)($notice['logPath'] ?? ''), 'outputLine' => $event === 'line' ? (string)($notice['outputLine'] ?? '') : '',
                'updatedAt' => time(),
            ];
            $payload = ['revision' => (int)$old['revision'] + 1, 'notice' => $combined];
            $json = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            return is_string($json) && AtomicWriteService::write($path, $json, 0600);
        } finally { self::unlock($lock); }
    }

    public static function clearPending(string $workspaceId, int $revision): bool
    {
        if (preg_match('/^[A-Za-z0-9_-]{1,64}$/D', $workspaceId) !== 1) return false;
        $path = self::dir() . '/pending/' . $workspaceId . '.json';
        $lock = self::lock('pending-' . substr(hash('sha256', $workspaceId), 0, 20));
        if (!is_resource($lock)) return false;
        try {
            $current = self::readPending($workspaceId);
            return $current['revision'] === $revision ? (!is_file($path) || @unlink($path)) : false;
        } finally { self::unlock($lock); }
    }

    public static function removePending(string $workspaceId): bool
    {
        if (preg_match('/^[A-Za-z0-9_-]{1,64}$/D', $workspaceId) !== 1) return false;
        $path = self::dir() . '/pending/' . $workspaceId . '.json';
        if (!is_file($path) && !is_link($path)) return true; // #1370: nothing waits, so make no lock file
        $lock = self::lock('pending-' . substr(hash('sha256', $workspaceId), 0, 20));
        if (!is_resource($lock)) return false;
        try {
            if (!is_file($path) && !is_link($path)) return true;
            return !is_link($path) && @unlink($path);
        } finally { self::unlock($lock); }
    }
}
