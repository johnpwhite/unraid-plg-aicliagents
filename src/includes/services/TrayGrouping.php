<?php
/**
 * <module_context>
 *     <name>TrayGrouping</name>
 *     <description>Helper for the writers of Activity tray records that repeat (agent change records, helper notices, Codex Remote records,
 *     credentials hidden in a view, dropped held messages). A writer picks a fixed row id for its kind and source instead of a random id, asks
 *     this class for the next count, and registers the row again with the count. The tray then shows one row, for example "Changed a setting
 *     30 times". Spec: docs/specs/ACTIVITY_TRAY.md (#1313, review rule C4.1).</description>
 *     <dependencies>ActivityService (the stored row).</dependencies>
 *     <constraints>Only the tray row is merged: every register and finish call still publishes its own event to the event ledger. A writer must not
 *     use this class for an approval, a notice or a protection or security record. A row that is quiet for longer than the window starts
 *     a new count. The count is read and written without a lock (best effort, as the Notebook batch row): two calls in the same instant may count once.</constraints>
 * </module_context>
 */

namespace AICliAgents\Services;

final class TrayGrouping
{
    /** A call within this many seconds of the last call of the same row joins that row. */
    public const WINDOW_SECONDS = 300;

    /** Test seam: a fixed clock in Unix seconds. @var int|null */
    public static ?int $nowForTests = null;

    public static function now(): int
    {
        return self::$nowForTests ?? time();
    }

    /** A piece of a row id: lower-case letters and digits only, at most 24 characters. */
    public static function part(string $text): string
    {
        $p = (string)preg_replace('/[^a-z0-9]/', '', strtolower($text));
        return $p === '' ? 'none' : substr($p, 0, 24);
    }

    /** How long a writer polls for the row lock before it goes on without it, in seconds. Public so that a test can shorten it. */
    public static float $lockSeconds = 3.0;

    /** How many times within() got the lock (a test counts it to prove that a writer is under the lock). */
    public static int $lockedRuns = 0;

    /**
     * Run $fn($g) under a cross-process lock, where $g is next($opId, $window). The read of the count, the register and the finish of the
     * row all happen inside $fn, so parallel tool calls lose no count and no needsYou or problem flag. The lock is non-blocking
     * (LOCK_EX | LOCK_NB in a poll loop with a short deadline). When it is not free in time, $fn still runs: a count that is one too low is
     * better than a lost record. The lock is one of 16 files in the Activity folder, chosen by the row id.
     * @template T
     * @param callable(array{count:int,prior:?array<string,mixed>,now:int}):T $fn
     * @return T
     */
    public static function within(string $opId, int $window, callable $fn)
    {
        $h = null;
        try {
            $dir = ActivityService::storeDir();
            if (!is_dir($dir)) @mkdir($dir, 0755, true);
            $h = @fopen($dir . '/.group_' . (crc32($opId) % 16) . '.lock', 'c');
            if ($h !== false && $h !== null) {
                $deadline = microtime(true) + self::$lockSeconds;
                $got = false;
                while (!($got = @flock($h, LOCK_EX | LOCK_NB))) {
                    if (microtime(true) >= $deadline) break;
                    usleep(5000);
                }
                if (!$got) { @fclose($h); $h = null; } else { self::$lockedRuns++; }
            } else {
                $h = null;
            }
        } catch (\Throwable $e) {
            $h = null;
        }
        // The lock covers only the read of the count and the write of the stored row. The pushes to the tray (curl to the Nchan
        // socket, which may be slow) are held back and sent after the lock is free, so a slow nginx never makes another writer wait.
        $held = [];
        try {
            [$result, $held] = ActivityService::deferPublishes(fn() => $fn(self::next($opId, $window)));
        } finally {
            if (is_resource($h)) { @flock($h, LOCK_UN); @fclose($h); }
        }
        ActivityService::flushPublishes($held);
        return $result;
    }

    /**
     * The next count of the row $opId. Call it inside within(), not alone.
     * @return array{count:int,prior:?array<string,mixed>,now:int} prior is the stored row while it is inside the window, else null
     */
    public static function next(string $opId, int $window = self::WINDOW_SECONDS): array
    {
        $now = self::now();
        $prior = ActivityService::get($opId);
        $meta = is_array($prior['meta'] ?? null) ? $prior['meta'] : [];
        $last = (int)($meta['lastAt'] ?? 0);
        if ($prior !== null && $last > 0 && $now - $last <= $window) {
            return ['count' => 1 + max(1, (int)($meta['count'] ?? 1)), 'prior' => $prior, 'now' => $now];
        }
        return ['count' => 1, 'prior' => null, 'now' => $now];
    }

    /** "2 times", "30 times". */
    public static function times(int $n): string
    {
        return $n . ' times';
    }

    /** The fields that every grouped row carries in its meta. @return array{count:int,lastAt:int,groupWindow:int} */
    public static function stamp(int $count, int $now, int $window = self::WINDOW_SECONDS): array
    {
        return ['count' => $count, 'lastAt' => $now, 'groupWindow' => $window];
    }
}
