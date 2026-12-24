<?php
/**
 * <module_context>
 *     <name>RelayNoticeLedger</name>
 *     <description>One Relay notice per unread batch. When the plugin types a Relay notice into a
 *     workspace it records the time here. Until the workspace reads its inbox (which calls clear()),
 *     or until the resend time passes, no second notice is typed for the same workspace.
 *     Spec: docs/specs/RELAY_TOKEN_SAVINGS.md (R9-R13, R15).</description>
 *     <dependencies>AgentRelayService::baseDir (relay folder), AtomicWriteService, ConfigService.</dependencies>
 *     <constraints>A bad workspace id is a no-op and never blocks a notice. A forced delivery
 *     does not call shouldSend (that rule lives in TmuxService).</constraints>
 * </module_context>
 */

namespace AICliAgents\Services;

final class RelayNoticeLedger
{
    public const DEFAULT_MINUTES = 10;
    public const MIN_MINUTES = 1;
    public const MAX_MINUTES = 240;
    /** A record in the state "sending" that is older than this has no answer: the next drain treats the notice as not sent. */
    public const SENDING_STALE_SECONDS = 60;

    /** Test seam: the folder that holds the ledger files. Null means the Relay folder. */
    public static ?string $dir = null;
    /** Test seam: the resend time in minutes. Null means read the setting. */
    public static ?int $minutesOverride = null;

    /** The resend time in minutes, from the setting, kept inside 1..240. */
    public static function resendMinutes(): int
    {
        if (self::$minutesOverride !== null) return self::clampMinutes(self::$minutesOverride);
        $cfg = ConfigService::getConfig();
        $raw = $cfg['relay_notice_resend_minutes'] ?? self::DEFAULT_MINUTES;
        return self::clampMinutes(is_numeric($raw) ? (int)$raw : self::DEFAULT_MINUTES);
    }

    public static function clampMinutes(int $m): int
    {
        return max(self::MIN_MINUTES, min(self::MAX_MINUTES, $m));
    }

    /**
     * May a new notice be typed for this workspace? False only when a notice was sent
     * less than the resend time ago and the inbox was not read since.
     */
    public static function shouldSend(string $sid, ?int $now = null): bool
    {
        $file = self::file($sid);
        if ($file === null || !is_file($file)) return true;
        $rec = json_decode((string)@file_get_contents($file), true);
        $sentAt = is_array($rec) ? ($rec['sent_at'] ?? null) : null;
        if (!is_int($sentAt) && !(is_string($sentAt) && ctype_digit($sentAt))) return true;   // unreadable record: do not block
        $now = $now ?? time();
        // A record that still says "sending" a minute after it was made: the post never got an answer (a crash). It counts as not sent.
        if (is_array($rec) && (($rec['state'] ?? '') === 'sending') && ($now - (int)$sentAt) >= self::SENDING_STALE_SECONDS) return true;
        return ($now - (int)$sentAt) >= self::resendMinutes() * 60;
    }

    /** Write the record for a notice that was typed (or is queued) now. */
    public static function recordSent(string $sid, array $ids = [], ?int $now = null, ?string $notice = null, bool $sending = false): void
    {
        $file = self::file($sid);
        if ($file === null) return;
        $dir = dirname($file);
        if (!is_dir($dir)) @mkdir($dir, 0775, true);
        $clean = [];
        foreach ($ids as $id) { if (is_string($id) || is_int($id)) $clean[] = (string)$id; }
        // Without a new notice id, the open notice of the record stays the open notice.
        $open = $notice ?? self::openNotice($sid);
        $rec = ['sent_at' => $now ?? time(), 'ids' => array_values($clean), 'notice' => $open];
        // "sending" lasts until the channel has answered (finishSending); see shouldSend().
        if ($sending) $rec['state'] = 'sending';
        AtomicWriteService::writeJson($file, $rec);
    }

    /** True while the record says that a post is on its way and has no answer yet. */
    public static function isSending(string $sid): bool
    {
        $file = self::file($sid);
        if ($file === null || !is_file($file)) return false;
        $rec = json_decode((string)@file_get_contents($file), true);
        return is_array($rec) && (($rec['state'] ?? '') === 'sending');
    }

    /** The channel answered: the notice counts as sent. The record keeps its time and its ids. */
    public static function finishSending(string $sid): void
    {
        $file = self::file($sid);
        if ($file === null || !is_file($file)) return;
        $rec = json_decode((string)@file_get_contents($file), true);
        if (!is_array($rec) || !isset($rec['state'])) return;
        unset($rec['state']);
        AtomicWriteService::writeJson($file, $rec);
    }

    /**
     * The id of the notice row (AgentNoticeLog) that is typed and not yet read, or ''. A skipped second notice adds its messages to it.
     * The id stays until the workspace reads its inbox (clear()) or a newer notice is typed.
     */
    public static function openNotice(string $sid): string
    {
        $file = self::file($sid);
        if ($file === null || !is_file($file)) return '';
        $rec = json_decode((string)@file_get_contents($file), true);
        $id = is_array($rec) ? ($rec['notice'] ?? '') : '';
        return is_string($id) && preg_match('/^[a-f0-9]{32}$/D', $id) === 1 ? $id : '';
    }

    /**
     * Keep the id of the notice row that was typed now ('' when no row was written). The record gets no send time from this call, so
     * it never holds back a notice: shouldSend() reads only `sent_at`.
     */
    public static function noteNotice(string $sid, string $notice): void
    {
        $file = self::file($sid);
        if ($file === null) return;
        $rec = is_file($file) ? json_decode((string)@file_get_contents($file), true) : null;
        $rec = is_array($rec) ? $rec : [];
        $rec['notice'] = $notice;
        $dir = dirname($file);
        if (!is_dir($dir)) @mkdir($dir, 0775, true);
        AtomicWriteService::writeJson($file, $rec);
    }

    /** The raw record of one workspace (or null), so a send that did not go out can put it back with restoreSnapshot(). */
    public static function snapshot(string $sid): ?string
    {
        $file = self::file($sid);
        if ($file === null || !is_file($file)) return null;
        $raw = @file_get_contents($file);
        return is_string($raw) ? $raw : null;
    }

    /** Put back a record that snapshot() took. Null (there was no record) removes the record. */
    public static function restoreSnapshot(string $sid, ?string $raw): void
    {
        $file = self::file($sid);
        if ($file === null) return;
        if ($raw === null) { if (is_file($file)) @unlink($file); return; }
        AtomicWriteService::write($file, $raw, 0600);
    }

    /** The workspace read its inbox: forget the record. */
    public static function clear(string $sid): void
    {
        $file = self::file($sid);
        if ($file !== null && is_file($file)) @unlink($file);
    }

    private static function file(string $sid): ?string
    {
        if (!preg_match('/^[A-Za-z0-9_-]{1,128}$/D', $sid)) return null;
        $base = self::$dir ?? (AgentRelayService::baseDir() . '/system/notice-ledger');
        return rtrim($base, '/') . '/' . $sid . '.json';
    }
}
