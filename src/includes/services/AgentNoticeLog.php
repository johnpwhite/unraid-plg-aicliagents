<?php
/**
 * <module_context>
 *     <name>AgentNoticeLog</name>
 *     <description>The small record of each message that the plugin types into an agent terminal (docs/specs/READABLE_AGENT_NOTICES.md, "The record", package 1).
 *     After a paste, the plugin writes one JSON line to `agent-notices/&lt;workspace id&gt;.jsonl` in the user state folder, next to the Relay store.
 *     A row holds the time, the kind, the length and the SHA-256 of the typed text, the cleaned sender names, the Relay message ids with their threads,
 *     the topic and item of a topic notice, and a few checked facts. The chat page reads the rows to tell a notice from a message of the person.
 *     When a second notice is skipped because the first is unread, addMessages() adds its message ids to the open row.
 *     After each announced write the class publishes one small event (`event`, `id`, `noticeId`, `seq`) on the workspaces channel. `seq` is the number of messages in the row, so a page sees that a known notice changed.</description>
 *     <dependencies>ConfigService (the state folder and the run user), ChatEventLog (the workspace id rule), EventBus (the event).</dependencies>
 *     <constraints>No text of a message or of a notice is ever stored: only a hash and a length. The folder is 0700 and the file is 0600. A link or a file that
 *     is not a regular file is refused. The file is capped at 256 KiB, and the oldest half goes first. A write never waits for a lock and never throws: a busy
 *     or unwritable file gives null, so a delivery is never stopped. Facts are limited to a closed list of keys with short values. Rows are only appended,
 *     except when the oldest half goes. Two announced writes within 2 seconds publish one event.</constraints>
 * </module_context>
 */

namespace AICliAgents\Services;

final class AgentNoticeLog
{
    /** The size cap of one file. */
    public const MAX_BYTES = 262144;
    /** The kinds of notice (the inventory of the spec). */
    public const KINDS = ['relay_direct', 'secret_answer', 'helper_report', 'helper_task', 'helper_overdue', 'helper_closed', 'parent_changed', 'command_answer',
        'helper_job', 'notebook_shared', 'topic_event', 'topic_request', 'continue', 'continue_error', 'planned_person', 'planned_agent', 'first_task',
        'parent_text', 'agent_text', 'script_text', 'run_limit', 'run_more_time', 'job', 'notebook_answer', 'notebook_comment', 'notebook_refresh'];
    /** The keys that `facts` may hold. */
    public const FACT_KEYS = ['status', 'secret', 'helper', 'title', 'reason', 'change', 'cause', 'minutes', 'exit', 'counts', 'script'];
    /** The values that the fact `cause` may hold. */
    public const CAUSES = ['button', 'restart', 'upgrade', 'backup', 'limit', 'unknown'];
    /** The longest fact value, in characters. */
    public const FACT_MAX = 120;
    /** The most Relay messages that one row names. */
    public const MAX_MESSAGES = 20;
    /** Two announced writes closer than this many seconds publish one event. */
    public const PUBLISH_GAP = 2;
    private const FOLDER = 'agent-notices';
    /** How much of the end of the file the publish check reads. */
    private const TAIL_BYTES = 8192;

    /** Test seam: the folder of the record files. Null uses the user state folder. */
    public static ?string $dir = null;
    /** Test seam: fn(): int, the clock in seconds. Null uses time(). */
    public static $clock = null;

    /** The SHA-256 of a text. White space is joined to single spaces and the ends are trimmed, so a wrapped text has the same hash. */
    public static function hashOf(string $text): string
    {
        return hash('sha256', self::normalise($text));
    }

    /**
     * Write one row for a text that was typed. Returns the notice id (32 hex), or null when nothing was written.
     * Publishes the event when `announce` is not false. Never throws.
     * @param array<string,mixed> $about the `$about` array of the contract
     */
    public static function write(string $ws, string $text, array $about): ?string
    {
        try {
            $path = self::path($ws);
            $kind = $about['kind'] ?? null;
            $normal = self::normalise($text);
            if ($path === null || !is_string($kind) || !in_array($kind, self::KINDS, true) || $normal === '') return null;
            $announce = ($about['announce'] ?? true) !== false;
            $id = bin2hex(random_bytes(16));
            $row = [
                'id' => $id,
                't' => self::now(),
                'kind' => $kind,
                'len' => strlen($normal),
                'hash' => hash('sha256', $normal),
                'announce' => $announce,
                'from' => self::cleanFrom($about['from'] ?? []),
                'messages' => self::cleanMessages($about['messages'] ?? []),
                'topic' => self::cleanToken($about['topic'] ?? ''),
                'item' => self::cleanToken($about['item'] ?? ''),
                'facts' => self::cleanFacts($about['facts'] ?? []),
            ];
            $gap = ['publish' => true];
            if (!self::append($path, $row, $announce, $gap)) return null;
            if ($announce && $gap['publish']) self::publish($ws, $id, max(1, count($row['messages'])));
            return $id;
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * Add message ids to the open notice row $noticeId (typed and not yet read). Used when a second notice is skipped.
     * Returns the id of that row, or null when the id names no row or the file cannot be written. Publishes again, with the same gap as write(). Never throws.
     * @param array<string,string> $messages Relay message id => thread id
     * @param list<array<string,mixed>> $from the sender names, as in `$about`
     */
    public static function addMessages(string $ws, array $messages, array $from, string $noticeId = ''): ?string
    {
        try {
            $path = self::path($ws);
            if ($path === null || preg_match('/^[a-f0-9]{32}$/D', $noticeId) !== 1) return null;
            $target = null;
            foreach (self::rows($ws) as $row) {
                if ($row['id'] === $noticeId) { $target = $row; break; }
            }
            if ($target === null) return null;
            $clean = self::cleanMessages($messages);
            // Nothing new: the row stays as it is and no event goes out.
            if (array_diff_key($clean, $target['messages']) === []) return $noticeId;
            $line = ['add' => $noticeId, 't' => self::now(), 'messages' => $clean, 'from' => self::cleanFrom($from)];
            $gap = ['publish' => true];
            if (!self::append($path, $line, false, $gap)) return null;
            $count = 1;
            foreach (self::rows($ws) as $row) {
                if ($row['id'] === $noticeId) { $count = max(1, count($row['messages'])); break; }
            }
            if ($gap['publish']) self::publish($ws, $noticeId, $count);
            return $noticeId;
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * Take back a row that was written before a send and the send did not go out (docs/specs/WEB_CHAT_SEND_WHILE_WORKING.md, R12). The
     * row stays in the file; a later line hides it. Returns false when nothing could be written. Never throws.
     */
    public static function retract(string $ws, string $noticeId): bool
    {
        try {
            $path = self::path($ws);
            if ($path === null || preg_match('/^[a-f0-9]{32}$/D', $noticeId) !== 1) return false;
            $gap = ['publish' => true];
            // announce:false, so the line does not count as a recent publish.
            return self::append($path, ['drop' => $noticeId, 't' => self::now(), 'announce' => false], false, $gap);
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * The rows of one workspace, oldest first, with the additions merged in. A row holds no text.
     * @return list<array{id:string,t:int,kind:string,len:int,hash:string,announce:bool,from:list<array{name:string,server:string,remote:bool}>,messages:array<string,string>,topic:string,item:string,facts:array<string,string>}>
     */
    public static function rows(string $ws): array
    {
        try {
            $path = self::path($ws);
            if ($path === null || is_link(dirname($path)) || is_link($path) || !is_file($path)) return [];
            $text = (string)@file_get_contents($path, false, null, 0, self::MAX_BYTES + 65536);
            $rows = [];
            $index = [];
            $dropped = [];
            foreach (explode("\n", $text) as $line) {
                if ($line === '') continue;
                $r = json_decode($line, true);
                if (!is_array($r)) continue;
                // A retracted row: the notice was recorded, then nothing went out (retract()).
                if (isset($r['drop']) && is_string($r['drop'])) { $dropped[$r['drop']] = true; continue; }
                if (isset($r['add']) && is_string($r['add'])) {
                    if (!isset($index[$r['add']])) continue;
                    $i = $index[$r['add']];
                    $rows[$i]['messages'] = $rows[$i]['messages'] + self::cleanMessages($r['messages'] ?? []);
                    $rows[$i]['messages'] = array_slice($rows[$i]['messages'], 0, self::MAX_MESSAGES, true);
                    foreach (self::cleanFrom($r['from'] ?? []) as $f) {
                        if (!in_array($f, $rows[$i]['from'], true)) $rows[$i]['from'][] = $f;
                    }
                    continue;
                }
                if (!is_string($r['id'] ?? null) || preg_match('/^[a-f0-9]{32}$/D', $r['id']) !== 1
                    || !is_int($r['t'] ?? null) || !in_array($r['kind'] ?? null, self::KINDS, true)
                    || !is_int($r['len'] ?? null) || !is_string($r['hash'] ?? null)) continue;
                $index[$r['id']] = count($rows);
                $rows[] = [
                    'id' => $r['id'], 't' => $r['t'], 'kind' => (string)$r['kind'], 'len' => $r['len'], 'hash' => $r['hash'],
                    'announce' => ($r['announce'] ?? true) !== false,
                    'from' => self::cleanFrom($r['from'] ?? []),
                    'messages' => self::cleanMessages($r['messages'] ?? []),
                    'topic' => self::cleanToken($r['topic'] ?? ''), 'item' => self::cleanToken($r['item'] ?? ''),
                    'facts' => self::cleanFacts($r['facts'] ?? []),
                ];
            }
            if ($dropped !== []) $rows = array_values(array_filter($rows, static fn(array $row): bool => !isset($dropped[$row['id']])));
            return $rows;
        } catch (\Throwable $e) {
            return [];
        }
    }

    /** The record file of one workspace, or null for an id that is not plain. */
    public static function path(string $ws): ?string
    {
        if (!ChatEventLog::validWorkspaceId($ws)) return null;
        return rtrim(self::$dir ?? (ConfigService::getUserStatePath() . '/' . self::FOLDER), '/') . '/' . $ws . '.jsonl';
    }

    /** The clock of the record in seconds (the test seam, or time()). */
    public static function clockNow(): int
    {
        return self::now();
    }

    private static function now(): int
    {
        return self::$clock !== null ? (int)(self::$clock)() : time();
    }

    private static function normalise(string $text): string
    {
        $joined = preg_replace('/\s+/u', ' ', $text);
        if ($joined === null) $joined = preg_replace('/\s+/', ' ', $text) ?? $text;
        return trim($joined);
    }

    /** @phpstan-impure */
    private static function isLinkNow(string $path): bool
    {
        clearstatcache(true, $path);
        return is_link($path);
    }

    /**
     * Append one line under a lock that never waits. Rotates when the file is full.
     * $gap['publish'] is set to false when an announced row was written less than PUBLISH_GAP seconds before.
     * @param array<string,mixed> $line
     * @param array{publish:bool} $gap
     */
    private static function append(string $file, array $line, bool $announce, array &$gap): bool
    {
        $json = json_encode($line, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
        if (!is_string($json)) return false;
        $json .= "\n";
        $dir = dirname($file);
        if (is_link($dir)) return false;
        if (!is_dir($dir)) {
            ConfigService::makeStateDir($dir);
            if (!is_dir($dir)) return false;
        }
        if (self::isLinkNow($dir)) return false;
        @chmod($dir, 0700);
        // Look at the name first, without following it: only a missing path or a regular file may be opened.
        $first = @lstat($file);
        if ($first !== false && ((int)$first['mode'] & 0170000) !== 0100000) return false;
        $old = umask(0077);
        $handle = @fopen($file, 'a+b');
        umask($old);
        if (!is_resource($handle)) return false;
        try {
            // Never wait: a busy file means this one row is lost, and the delivery goes on.
            if (!@flock($handle, LOCK_EX | LOCK_NB)) return false;
            // Check the opened file, not the name: a link planted after the first check is refused here.
            $stat = @fstat($handle);
            $named = @lstat($file);
            if (!is_array($stat) || !is_array($named) || ($stat['ino'] ?? 0) !== ($named['ino'] ?? -1) || ($stat['dev'] ?? 0) !== ($named['dev'] ?? -1)) return false;
            $size = (int)($stat['size'] ?? 0);
            $gap['publish'] = !self::publishedRecently($handle, $size);
            if ($size + strlen($json) > self::MAX_BYTES) {
                if (!self::dropOldestHalf($handle, $size)) return false;
            }
            ConfigService::setStateFileMode($file, 0600);
            return @fwrite($handle, $json) === strlen($json);
        } finally {
            @flock($handle, LOCK_UN);
            @fclose($handle);
        }
    }

    /**
     * Was an announced row (or an addition) written less than PUBLISH_GAP seconds ago? Reads the end of the open file.
     * @param resource $handle
     */
    private static function publishedRecently($handle, int $size): bool
    {
        if ($size <= 0) return false;
        $start = max(0, $size - self::TAIL_BYTES);
        @fseek($handle, $start);
        $text = (string)@stream_get_contents($handle);
        $lines = explode("\n", $text);
        if ($start > 0) array_shift($lines);
        for ($i = count($lines) - 1; $i >= 0; $i--) {
            $r = json_decode($lines[$i], true);
            if (!is_array($r) || !is_int($r['t'] ?? null)) continue;
            if (isset($r['add']) || ($r['announce'] ?? true) !== false) {
                return abs(self::now() - $r['t']) < self::PUBLISH_GAP;
            }
        }
        return false;
    }

    /**
     * Keep the newer half of the lines. The cut is at a line end.
     * @param resource $handle
     */
    private static function dropOldestHalf($handle, int $size): bool
    {
        @rewind($handle);
        $text = (string)@stream_get_contents($handle);
        $cut = strpos($text, "\n", intdiv(strlen($text), 2));
        $keep = $cut === false ? '' : substr($text, $cut + 1);
        if (!@ftruncate($handle, 0)) return false;
        @rewind($handle);
        return $keep === '' || @fwrite($handle, $keep) === strlen($keep);
    }

    private static function publish(string $ws, string $id, int $seq): void
    {
        try {
            EventBus::publish('workspace', [], ['event' => 'agent_notice', 'id' => $ws, 'noticeId' => $id, 'seq' => $seq]);
        } catch (\Throwable $e) {
            // A lost event never matters: the page reads the rows when it opens.
        }
    }

    /** One short plain token (an id, a topic, an item), or ''. */
    private static function cleanToken(mixed $v): string
    {
        return (is_string($v) && preg_match('/^[A-Za-z0-9_.:@-]{1,128}$/D', $v) === 1) ? $v : '';
    }

    /** @return array<string,string> */
    private static function cleanMessages(mixed $m): array
    {
        $out = [];
        if (!is_array($m)) return $out;
        foreach ($m as $id => $thread) {
            $id = (string)$id;
            $thread = is_string($thread) ? $thread : '';
            if (self::cleanToken($id) === '' || ($thread !== '' && self::cleanToken($thread) === '')) continue;
            $out[$id] = $thread;
            if (count($out) >= self::MAX_MESSAGES) break;
        }
        return $out;
    }

    /** @return list<array{name:string,server:string,remote:bool}> */
    private static function cleanFrom(mixed $f): array
    {
        $out = [];
        if (!is_array($f)) return $out;
        foreach ($f as $one) {
            if (!is_array($one) || !is_string($one['name'] ?? null)) continue;
            $name = self::shortText($one['name'], 64);
            if ($name === '') continue;
            $server = is_string($one['server'] ?? null) ? self::shortText($one['server'], 64) : '';
            $out[] = ['name' => $name, 'server' => $server, 'remote' => ($one['remote'] ?? false) === true];
            if (count($out) >= self::MAX_MESSAGES) break;
        }
        return $out;
    }

    /** @return array<string,string> */
    private static function cleanFacts(mixed $f): array
    {
        $out = [];
        if (!is_array($f)) return $out;
        foreach (self::FACT_KEYS as $key) {
            if (!isset($f[$key]) || !(is_string($f[$key]) || is_int($f[$key]))) continue;
            $v = self::shortText((string)$f[$key], self::FACT_MAX);
            if ($v === '') continue;
            if ($key === 'cause' && !in_array($v, self::CAUSES, true)) continue;
            $out[$key] = $v;
        }
        return $out;
    }

    /** A text without control and direction characters, cut to $max characters. */
    private static function shortText(string $s, int $max): string
    {
        $s = preg_replace('/[\x00-\x1F\x7F\x{80}-\x{9F}\x{200B}-\x{200F}\x{202A}-\x{202E}\x{2066}-\x{2069}\x{FEFF}]+/u', ' ', $s) ?? '';
        $s = trim($s);
        return function_exists('mb_substr') ? mb_substr($s, 0, $max) : substr($s, 0, $max);
    }
}
