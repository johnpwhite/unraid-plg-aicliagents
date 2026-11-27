<?php
/**
 * <module_context>
 *     <name>ContinueHold</name>
 *     <description>Tmpfs markers that stop an automatic Continue after an
 *     operator switch or a deliberate close of an idle workspace.
 *     (/tmp/unraid-aicliagents/continue-hold/&lt;safeId&gt;) Forgejo #349 and
 *     #1101: see docs/specs/CONTINUE_ON_RESTART.md.</description>
 *     <dependencies>None.</dependencies>
 *     <constraints>Static methods only. Never throws: marker bookkeeping must
 *     not break a restart or a Continue. Markers end by age, so a later crash
 *     relaunch continues again as usual. Tmpfs only: a reboot clears every marker.</constraints>
 * </module_context>
 */

namespace AICliAgents\Services;

class ContinueHold
{
    /**
     * How long a hold lasts. It must cover every open page: the `started` push
     * arrives in a second or two, the page's retry ladder runs for 8 x 4 s, and a
     * page that missed the push sees the restart at its next 30 s poll. Three
     * minutes covers all of these with margin, and is short enough that a crash
     * relaunch later in the day still continues by itself.
     */
    public const HOLD_SECONDS = 180;

    /** Five minutes after the START covers delayed restart polls and lets a later crash continue. */
    public const IDLE_STOP_SECONDS = 300;

    /**
     * An idle-stop marker waits up to seven days for the next start of the workspace: a person can
     * close a finished workspace and open it again much later, and it must still get no Continue.
     * Tmpfs only, so a reboot clears it earlier.
     */
    public const IDLE_STOP_PENDING_SECONDS = 604800;

    /** Marker base dir. AICLI_TMP_BASE redirects it for tests (PHPUnit isolation). */
    private static function dir(): string
    {
        $env = getenv('AICLI_TMP_BASE');
        $base = ($env !== false && $env !== '') ? $env : SecretPaths::stateRoot();
        return $base . '/continue-hold';
    }

    /** Same charset every other session-id sanitiser in this plugin uses. */
    private static function safeId(string $id): string
    {
        return (string)preg_replace('/[^a-zA-Z0-9_-]/', '', $id);
    }

    private static function markerPath(string $id): ?string
    {
        $safe = self::safeId($id);
        return $safe === '' ? null : self::dir() . '/' . $safe;
    }

    /** Marker written before a deliberate close of an idle workspace. */
    private static function idleStopMarkerPath(string $id, bool $used = false): ?string
    {
        $safe = self::safeId($id);
        if ($safe === '') return null;
        return self::dir() . '/' . $safe . ($used ? '.idle-stop-used' : '.idle-stop');
    }

    /** Write a timestamp by rename, so readers never see a partial marker. */
    private static function writeTimestamp(string $path, int $at): bool
    {
        $dir = dirname($path);
        @mkdir($dir, 0777, true);
        $tmp = @tempnam($dir, '.idle-stop-');
        if (!is_string($tmp)) return false;
        $written = @file_put_contents($tmp, (string)$at, LOCK_EX);
        if ($written === false || !@rename($tmp, $path)) {
            @unlink($tmp);
            return false;
        }
        return true;
    }

    /** Read a marker timestamp, or 0 when it is missing or invalid. */
    private static function timestampAt(string $path): int
    {
        clearstatcache(true, $path);
        if (!is_file($path)) return 0;
        $at = (int)trim((string)@file_get_contents($path));
        return $at > 0 ? $at : 0;
    }

    /** True only while a marker is inside its age limit and its clock is valid. */
    private static function timestampIsFresh(int $at, int $now, int $limit = self::IDLE_STOP_SECONDS): bool
    {
        $age = $now - $at;
        return $at > 0 && $age >= 0 && $age < $limit;
    }

    /**
     * Call after a real start of the workspace (TerminalService::startTerminal). A pending idle-stop
     * marker becomes the all-pages guard, stamped with the start time, so the auto_restart Continue
     * of every page is refused for IDLE_STOP_SECONDS after THIS start. A crash later than that
     * continues as usual. Returns true when a guard was armed.
     */
    public static function armIdleStopGuardAtStart(string $id, ?int $now = null): bool
    {
        $now ??= time();
        $pending = self::idleStopMarkerPath($id);
        $used = self::idleStopMarkerPath($id, true);
        if ($pending === null || $used === null) return false;
        $pendingAt = self::timestampAt($pending);
        if (!self::timestampIsFresh($pendingAt, $now, self::IDLE_STOP_PENDING_SECONDS)) {
            if ($pendingAt > 0 || is_file($pending)) @unlink($pending);
            return false;
        }
        if (!self::writeTimestamp($used, $now)) return false;
        @unlink($pending);
        return true;
    }

    /**
     * Mark that a deliberate stop began while the pane was idle.
     * The caller must read the pane first and must not call this for a busy pane.
     */
    public static function markStoppedWhileIdle(string $id, ?int $now = null): bool
    {
        $pending = self::idleStopMarkerPath($id);
        $used = self::idleStopMarkerPath($id, true);
        if ($pending === null || $used === null) return false;
        self::clearStoppedWhileIdle($id);
        return self::writeTimestamp($pending, $now ?? time());
    }

    /** Clear both the unconsumed marker and its all-pages guard. */
    public static function clearStoppedWhileIdle(string $id): void
    {
        foreach ([self::idleStopMarkerPath($id), self::idleStopMarkerPath($id, true)] as $path) {
            if ($path !== null) @unlink($path);
        }
    }

    /**
     * Block auto_restart requests after an idle stop.
     * The first request moves the pending marker to an all-pages guard. That guard
     * keeps later tabs from typing after the pending marker has been used.
     */
    public static function blockAutoRestartAfterIdleStop(string $id, ?int $now = null): bool
    {
        $now ??= time();
        $pending = self::idleStopMarkerPath($id);
        $used = self::idleStopMarkerPath($id, true);
        if ($pending === null || $used === null) return false;

        $usedAt = self::timestampAt($used);
        if (self::timestampIsFresh($usedAt, $now)) return true;
        if ($usedAt > 0 || is_file($used)) @unlink($used);

        // Normally the start already turned the pending marker into the guard. This path covers a
        // start that did not go through startTerminal: the same pending age limit applies.
        $pendingAt = self::timestampAt($pending);
        if (!self::timestampIsFresh($pendingAt, $now, self::IDLE_STOP_PENDING_SECONDS)) {
            if ($pendingAt > 0 || is_file($pending)) @unlink($pending);
            return false;
        }

        // Stamp the guard with the decision time. Keep the pending marker if this
        // write fails, so another page can still block its own Continue request.
        if (self::writeTimestamp($used, $now)) @unlink($pending);
        return true;
    }

    /**
     * Hold the automatic Continue for the next launch of this workspace. Call it
     * BEFORE the restart: an open page can see the workspace run again, and ask
     * for a Continue, before the restart request itself returns.
     */
    public static function hold(string $id, ?int $now = null): void
    {
        $marker = self::markerPath($id);
        if ($marker === null) return;
        @mkdir(self::dir(), 0777, true);
        @file_put_contents($marker, (string)($now ?? time()));
    }

    /**
     * Settle the hold once restart() has returned (R-101). The first stamp was made
     * BEFORE the restart and a slow restart can use most of HOLD_SECONDS, so a good
     * restart stamps again: the hold then covers the window after the launch, when a
     * page asks for its Continue. A failed restart clears the hold: no launch follows.
     *
     * @param array<string,mixed> $restartResult the array restart() returned
     */
    public static function afterRestart(string $id, array $restartResult, ?int $now = null): void
    {
        if (($restartResult['status'] ?? '') === 'ok') {
            self::hold($id, $now);
        } else {
            self::clear($id);
        }
    }

    /** Remove the hold (the restart failed, so no launch follows). */
    public static function clear(string $id): void
    {
        $marker = self::markerPath($id);
        if ($marker === null) return;
        @unlink($marker);
    }

    /** True while a hold set less than HOLD_SECONDS ago exists for this workspace. */
    public static function isHeld(string $id, ?int $now = null): bool
    {
        $marker = self::markerPath($id);
        if ($marker === null || !is_file($marker)) return false;
        $at = (int)trim((string)@file_get_contents($marker));
        if ($at <= 0) return false;
        $age = ($now ?? time()) - $at;
        return $age >= 0 && $age < self::HOLD_SECONDS;
    }

    /**
     * The held workspaces among $ids, as id => true. The drawer poll
     * (get_sessions_running) sends this map, so every open page can skip the
     * automatic Continue by itself too.
     *
     * @param array<int,string> $ids
     * @return array<string,bool>
     */
    public static function heldMap(array $ids, ?int $now = null): array
    {
        $held = [];
        foreach ($ids as $id) {
            if (self::isHeld((string)$id, $now)) $held[(string)$id] = true;
        }
        return $held;
    }
}
