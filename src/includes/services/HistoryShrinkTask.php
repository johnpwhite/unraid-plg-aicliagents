<?php
declare(strict_types=1);

/**
 * <module_context>
 *     <name>HistoryShrinkTask</name>
 *     <description>Makes the conversation database of OpenCode 2 or Codex smaller after old conversations went to the archive. The step needs the file for itself,
 *     so it is a task of WhenStoppedQueue (docs/specs/WORK_WHEN_STOPPED.md A5, Forgejo #1599 #1600).</description>
 *     <dependencies>WhenStoppedQueue, HistoryArchiveOpencode2 and HistoryArchiveCodex (the place of the file), UtilityService</dependencies>
 *     <constraints>OpenCode 2: SQLite writes a second copy first, so there must be room for it beside the file, never on the memory disk. Codex: its file can shrink
 *     in small steps. A stop in the middle of either leaves a good file.</constraints>
 * </module_context>
 */

namespace AICliAgents\Services;

final class HistoryShrinkTask
{
    public const KIND = 'opencode2_shrink';
    public const KIND_CODEX = 'codex_shrink';
    /** Pages in one step for Codex: about a tenth of a second. */
    private const STEP_PAGES = 2000;
    /** Less free room inside the file than this is not worth a stop. */
    public const WORTH_BYTES = 20971520;
    /** @var ?string test seam: the home folder */
    public static ?string $homeForTests = null;

    /** Queue the step when the file has enough free room inside. */
    public static function offer(string $home, string $user, string $kind = self::KIND): bool
    {
        if (self::freeInside(self::file($kind, $home)) < self::WORTH_BYTES) return false;
        $codex = $kind === self::KIND_CODEX;
        return WhenStoppedQueue::add($kind, $user, 'Free the disk space of the archived ' . ($codex ? 'Codex' : 'OpenCode 2') . ' conversations',
            ['type' => 'agent', 'id' => $codex ? HistoryArchiveCodex::AGENT : HistoryArchiveOpencode2::AGENT],
            ['user' => $user], 'the archive rule')['status'] === 'ok';
    }

    /** @param array<string,mixed> $task @return array{result:string,message:string} */
    public static function run(array $task, int $deadline): array
    {
        $user = (string)($task['payload']['user'] ?? '');
        $home = self::$homeForTests ?? ($user === '' ? '' : UtilityService::getWorkDir($user) . '/home');
        $kind = (string)($task['kind'] ?? self::KIND);
        $file = self::file($kind, $home);
        // The home is not open: then the task waits. A file that is really gone needs no work.
        if ($home === '' || !is_dir(dirname($file))) return ['result' => 'again', 'message' => 'The home is not open.'];
        if (!is_file($file) || self::freeInside($file) < self::WORTH_BYTES) return ['result' => 'done', 'message' => 'There is nothing to free.'];
        if ($kind === self::KIND_CODEX) return self::steps($file, $deadline, $task);
        $size = (int)filesize($file); $dir = dirname($file);
        $free = (int)@disk_free_space($dir);
        if ($free > 0 && $free < $size * 2 + 67108864) return ['result' => 'failed', 'message' => 'There is not enough free space for the second copy of the database.'];
        // About 20 MB each second on prod02. A step that cannot end in time does not start.
        if ($size / 10485760 > $deadline - time()) return ['result' => 'failed', 'message' => 'The database is too large for the time that the workspaces may wait.'];
        $before = getenv('SQLITE_TMPDIR');
        putenv("SQLITE_TMPDIR=$dir");
        try {
            $db = new \SQLite3($file, SQLITE3_OPEN_READWRITE);
            $db->enableExceptions(true);
            $db->busyTimeout(2000);
            try {
                if ($db->querySingle('PRAGMA quick_check(1)') !== 'ok') return ['result' => 'failed', 'message' => 'The check of the database found a fault. Nothing was changed.'];
                $db->exec('VACUUM');
                $db->exec('PRAGMA wal_checkpoint(TRUNCATE)');
            } finally {
                $db->close();
            }
        } catch (\Throwable $e) {
            return self::fault($e);
        } finally {
            putenv($before === false ? 'SQLITE_TMPDIR' : "SQLITE_TMPDIR=$before");
        }
        clearstatcache(true, $file);
        LogService::log('The database of OpenCode 2 is smaller: ' . BootSpaceService::human($size) . ' to ' . BootSpaceService::human((int)filesize($file)), LogService::LOG_INFO, 'HistoryShrinkTask');
        return ['result' => 'done', 'message' => ''];
    }

    private static function file(string $kind, string $home): string
    {
        return $kind === self::KIND_CODEX ? HistoryArchiveCodex::database($home) : HistoryArchiveOpencode2::database($home);
    }

    /** Codex makes its file with a list of free pages that can be given back step by step. @param array<string,mixed> $task @return array{result:string,message:string} */
    private static function steps(string $file, int $deadline, array $task): array
    {
        try {
            $db = new \SQLite3($file, SQLITE3_OPEN_READWRITE);
            $db->enableExceptions(true);
            $db->busyTimeout(2000);
            try {
                if ((int)$db->querySingle('PRAGMA auto_vacuum') !== 2) return ['result' => 'failed', 'message' => 'This version of Codex has another form of database.'];
                $left = (int)$db->querySingle('PRAGMA freelist_count');
                while ($left > 0) {
                    if (time() >= $deadline) return ['result' => 'again', 'message' => 'The time was over. The next run goes on.'];
                    if (WhenStoppedQueue::stopAsked($task)) return ['result' => 'again', 'message' => 'A person started a workspace. A later run goes on.'];
                    $db->exec('PRAGMA incremental_vacuum(' . self::STEP_PAGES . ')');
                    $now = (int)$db->querySingle('PRAGMA freelist_count');
                    if ($now >= $left) return ['result' => 'failed', 'message' => 'The database did not get smaller.'];
                    $left = $now;
                }
                $db->exec('PRAGMA wal_checkpoint(TRUNCATE)');
            } finally {
                $db->close();
            }
        } catch (\Throwable $e) {
            return self::fault($e);
        }
        return ['result' => 'done', 'message' => ''];
    }

    /** @return array{result:string,message:string} */
    private static function fault(\Throwable $e): array
    {
        $busy = str_contains($e->getMessage(), 'locked') || str_contains($e->getMessage(), 'busy');
        return ['result' => $busy ? 'again' : 'failed', 'message' => $e->getMessage()];
    }

    private static function freeInside(string $file): int
    {
        if (!is_file($file) || !class_exists('SQLite3')) return 0;
        try {
            $db = new \SQLite3($file, SQLITE3_OPEN_READONLY);
            $db->busyTimeout(2000);
            $n = (int)$db->querySingle('PRAGMA freelist_count') * (int)$db->querySingle('PRAGMA page_size');
            $db->close();
            return $n;
        } catch (\Throwable $e) {
            return 0;
        }
    }
}
