<?php
/**
 * <module_context>
 *     <name>ChatSubAgents</name>
 *     <description>The sub-agents that an agent started inside its own conversation and that work now, for the line above the message field of the
 *     chat (docs/specs/WEB_CHAT_BACKGROUND_EVENTS.md, R9, #1509). Each agent keeps its own record: OpenCode 2 in its database, Codex in its
 *     index and conversation files, Claude Code in one small file for each sub-agent.</description>
 *     <dependencies>Opencode2ModelCatalogReader (the database path), ClaudeChatChannel, UtilityService (the home folder).</dependencies>
 *     <constraints>Reads only. Best effort: a problem gives an empty list. It never guesses: a record of an earlier start does not count.
 *     A helper workspace is not a sub-agent; the chat counts those by themselves.</constraints>
 * </module_context>
 */

declare(strict_types=1);

namespace AICliAgents\Services;

final class ChatSubAgents
{
    public const MAX = 20;
    /** A sub-agent of an earlier start counts only when its record changed this short a time ago (the shared server of the agent went on). */
    private const FRESH = 600;
    /** Claude Code has no end mark after a stop by a person. A sub-agent that wrote nothing for this long does not count. */
    private const CLAUDE_SILENT = 3600;
    /** The end of a Codex conversation file that is read for its last start or end mark. */
    private const CODEX_TAIL = 1048576;

    /** @var ?string The home folder for tests. */
    public static ?string $homeForTests = null;

    /**
     * @param array<string,mixed> $binding a checked binding
     * @return list<array{type:string,name:string,since:int,last:string}>
     */
    public static function running(array $binding, ?int $now = null): array
    {
        try {
            $now = $now ?? time();
            $conversation = (string)($binding['conversationId'] ?? '');
            $epoch = $binding['runtimeEpoch'] ?? null;
            if ($conversation === '' || !is_int($epoch) || $epoch < 1) return [];
            $home = self::$homeForTests ?? UtilityService::getWorkDir((string)(ConfigService::getConfig()['user'] ?? '') ?: 'root') . '/home';
            $rows = match ((string)($binding['agent'] ?? '')) {
                'opencode2' => self::opencode2((string)Opencode2ModelCatalogReader::databasePathForHome($home), $conversation, $epoch, $now),
                'codex-cli' => self::codex($home . '/.codex', $conversation, $epoch, $now),
                'claude-code' => self::claude((string)ClaudeChatChannel::conversationFile($binding), $epoch, $now),
                default => [],
            };
            usort($rows, static fn(array $a, array $b): int => $a['since'] <=> $b['since']);
            return array_map(static fn(array $r): array => ['type' => 'agent', 'name' => self::line($r['name']), 'since' => $r['since'], 'last' => ''], array_slice($rows, 0, self::MAX));
        } catch (\Throwable $e) {
            return [];
        }
    }

    /**
     * OpenCode 2: a child session that is busy. The database holds the start and the end of its last turn.
     *
     * @return list<array{name:string,since:int}>
     */
    public static function opencode2(string $file, string $conversation, int $epoch, int $now): array
    {
        if ($file === '' || !is_file($file)) return [];
        $db = new \SQLite3($file, SQLITE3_OPEN_READONLY);
        try {
            $db->busyTimeout(300);
            // The depth is limited, so a damaged record cannot loop.
            $q = @$db->prepare("WITH RECURSIVE kin(id, depth) AS (SELECT id, 1 FROM session_v2 WHERE parent_id = :c UNION SELECT s.id, kin.depth + 1 FROM session_v2 s JOIN kin ON s.parent_id = kin.id WHERE kin.depth < 5)
                SELECT s.title AS title, s.time_busy AS busy, s.time_updated AS updated FROM session_v2 s JOIN kin ON kin.id = s.id
                WHERE s.time_busy IS NOT NULL AND (s.time_idle IS NULL OR s.time_idle < s.time_busy) AND s.time_archived IS NULL ORDER BY s.time_busy DESC LIMIT 50");
            if ($q === false) return [];
            $q->bindValue(':c', $conversation, SQLITE3_TEXT);
            $r = @$q->execute();
            $out = [];
            while ($r !== false && is_array($row = $r->fetchArray(SQLITE3_ASSOC))) {
                $since = intdiv((int)$row['busy'], 1000);
                if ($since < $epoch && intdiv((int)$row['updated'], 1000) < $now - self::FRESH) continue;
                $out[] = ['name' => (string)$row['title'], 'since' => $since];
            }
            return $out;
        } finally {
            $db->close();
        }
    }

    /**
     * Codex: the index names the children; the conversation file of a child ends with a start mark while it works.
     *
     * @return list<array{name:string,since:int}>
     */
    public static function codex(string $codexHome, string $conversation, int $epoch, int $now): array
    {
        $file = $codexHome . '/state_5.sqlite';
        $root = realpath($codexHome);
        if ($root === false || !is_file($file) || is_link($file)) return [];
        $db = new \SQLite3($file, SQLITE3_OPEN_READONLY);
        $rows = [];
        try {
            $db->busyTimeout(300);
            $q = @$db->prepare("WITH RECURSIVE kin(id, depth) AS (SELECT child_thread_id, 1 FROM thread_spawn_edges WHERE parent_thread_id = :c UNION SELECT e.child_thread_id, kin.depth + 1 FROM thread_spawn_edges e JOIN kin ON e.parent_thread_id = kin.id WHERE kin.depth < 5)
                SELECT t.rollout_path AS path, t.agent_path AS agent, t.agent_nickname AS nick, t.created_at AS created FROM threads t JOIN kin ON kin.id = t.id WHERE t.archived = 0 ORDER BY t.updated_at DESC LIMIT 30");
            if ($q === false) return [];
            $q->bindValue(':c', $conversation, SQLITE3_TEXT);
            $r = @$q->execute();
            while ($r !== false && is_array($row = $r->fetchArray(SQLITE3_ASSOC))) $rows[] = $row;
        } finally {
            $db->close();
        }
        $out = [];
        foreach ($rows as $row) {
            $path = realpath((string)$row['path']);
            // The path comes from a database that the agent can write: only a conversation file of this Codex folder is read.
            if ($path === false || !str_starts_with($path, $root . '/sessions/') || !str_ends_with($path, '.jsonl') || (int)@filemtime($path) < $epoch) continue;
            $since = self::codexStart($path, (int)$row['created']);
            if ($since === null || ($since < $epoch && (int)filemtime($path) < $now - self::FRESH)) continue;
            $name = str_replace('_', ' ', basename((string)$row['agent']));
            $out[] = ['name' => $name !== '' && $name !== 'root' ? $name : (string)$row['nick'], 'since' => $since];
        }
        return $out;
    }

    /** The start of the turn that runs now, or null when the last mark is an end. $created: the answer when the tail that is read has no mark. */
    private static function codexStart(string $path, int $created): ?int
    {
        $h = @fopen($path, 'rb');
        if (!is_resource($h)) return null;
        $size = (int)fstat($h)['size'];
        fseek($h, max(0, $size - self::CODEX_TAIL));
        if ($size > self::CODEX_TAIL) fgets($h);
        $since = $size > self::CODEX_TAIL ? $created : null;
        while (($line = fgets($h)) !== false) {
            if (!str_contains($line, '"task_') && !str_contains($line, '"turn_aborted"')) continue;
            $row = json_decode($line, true);
            if (!is_array($row) || ($row['type'] ?? '') !== 'event_msg') continue;
            $kind = (string)($row['payload']['type'] ?? '');
            if ($kind === 'task_started') $since = (int)strtotime((string)($row['timestamp'] ?? ''));
            elseif ($kind === 'task_complete' || $kind === 'turn_aborted') $since = null;
        }
        fclose($h);
        return $since;
    }

    /**
     * Claude Code: `<conversation>/subagents/agent-<id>.meta.json` holds the task, and `finished` at the end.
     *
     * @return list<array{name:string,since:int}>
     */
    public static function claude(string $transcript, int $epoch, int $now): array
    {
        if ($transcript === '' || !str_ends_with($transcript, '.jsonl')) return [];
        $dir = substr($transcript, 0, -6) . '/subagents';
        if (!is_dir($dir) || is_link($dir)) return [];
        $out = [];
        foreach (glob($dir . '/agent-*.meta.json') ?: [] as $file) {
            $log = substr($file, 0, -10) . '.jsonl';
            $changed = max((int)@filemtime($file), (int)@filemtime($log));
            if ($changed < $epoch || $changed < $now - self::CLAUDE_SILENT || is_link($file) || (int)@filesize($file) > 65536) continue;
            $meta = json_decode((string)@file_get_contents($file), true);
            if (!is_array($meta) || !empty($meta['finished'])) continue;
            $out[] = ['name' => (string)($meta['description'] ?? $meta['agentType'] ?? ''), 'since' => self::firstTime($log) ?? $changed];
        }
        return $out;
    }

    private static function firstTime(string $log): ?int
    {
        $h = is_link($log) ? false : @fopen($log, 'rb');
        if (!is_resource($h)) return null;
        $head = (string)fread($h, 262144);
        fclose($h);
        return preg_match('/"timestamp":"([0-9T:.Z-]{20,30})"/', $head, $m) === 1 && ($at = strtotime($m[1])) !== false ? $at : null;
    }

    private static function line(string $s): string
    {
        $s = mb_substr(trim((string)preg_replace('/[\x00-\x1F\x7F\s]+/', ' ', $s)), 0, 160);
        return $s === '' ? 'A sub-agent with no name' : $s;
    }
}
