<?php
/**
 * <module_context>
 *     <name>ClaudeBackgroundWork</name>
 *     <description>What a conversation of Claude Code runs in the background now: its watches and its commands (docs/specs/WEB_CHAT_BACKGROUND_EVENTS.md, R5,
 *     #1556). The conversation file has the start and the end of each. This class reads only the new part of the file at each call and keeps a
 *     small list in the state folder (memory).</description>
 *     <dependencies>SecretPaths, ChatEventLog (the rule for a workspace id), AtomicWriteService, ChatBackgroundEvents.</dependencies>
 *     <constraints>Best effort: a problem gives an empty list. It starts no program.</constraints>
 * </module_context>
 */

declare(strict_types=1);

namespace AICliAgents\Services;

final class ClaudeBackgroundWork
{
    /** The first look at a long conversation reads at most this much of its end. */
    public const FIRST_BYTES = 33554432;
    private const MAX_CALLS = 60;
    private const MAX_WORK = 30;
    /** A watch leaves the list this long after its own time limit. */
    private const LATE = 120;

    public static ?string $rootForTests = null;

    /**
     * @param int $since the start of the agent (epoch seconds): work of an earlier start is gone
     * @return list<array{type:string,name:string,since:int,last:string}>
     */
    public static function running(string $workspaceId, string $transcript, int $since, ?int $now = null): array
    {
        try {
            if ($transcript === '' || !ChatEventLog::validWorkspaceId($workspaceId) || !is_file($transcript)) return [];
            $now = $now ?? time();
            $file = rtrim(self::$rootForTests ?? SecretPaths::stateRoot(), '/') . '/web-chat-claude-work/' . $workspaceId . '.json';
            $state = json_decode((string)@file_get_contents($file), true);
            $size = (int)filesize($transcript);
            if (!is_array($state) || ($state['file'] ?? '') !== $transcript || (int)($state['offset'] ?? 0) > $size) {
                $state = ['file' => $transcript, 'offset' => max(0, $size - self::FIRST_BYTES), 'cut' => $size > self::FIRST_BYTES, 'calls' => [], 'work' => []];
            }
            if ($size > (int)$state['offset']) {
                $state = self::readOn($state, $transcript);
                if (is_dir(dirname($file)) || @mkdir(dirname($file), 0700, true)) AtomicWriteService::write($file, (string)json_encode($state, JSON_UNESCAPED_SLASHES), 0600);
            }
            $out = [];
            foreach ($state['work'] as $w) {
                if ($w['since'] < $since) continue;
                if ($w['limit'] > 0 && $w['since'] + $w['limit'] + self::LATE < $now) continue;
                $out[] = ['type' => $w['type'], 'name' => $w['name'], 'since' => $w['since'], 'last' => $w['last']];
            }
            return $out;
        } catch (\Throwable $e) {
            return [];
        }
    }

    /** @param array<string,mixed> $state @return array<string,mixed> */
    private static function readOn(array $state, string $transcript): array
    {
        $handle = @fopen($transcript, 'rb');
        if (!is_resource($handle)) return $state;
        fseek($handle, (int)$state['offset']);
        if (!empty($state['cut'])) { fgets($handle); $state['cut'] = false; }
        while (true) {
            $start = ftell($handle);
            $line = fgets($handle);
            if ($line === false) break;
            // A line that is still being written has no end yet. The next call reads it.
            if (!str_ends_with($line, "\n")) { fseek($handle, (int)$start); break; }
            if (!str_contains($line, '"tool_use"') && !str_contains($line, 'ackgroundTaskId"') && !str_contains($line, '"taskId"') && !str_contains($line, '<task-notification>')) continue;
            $row = json_decode($line, true);
            if (is_array($row) && empty($row['isSidechain'])) $state = self::row($state, $row);
        }
        $state['offset'] = (int)ftell($handle);
        fclose($handle);
        return $state;
    }

    /** @param array<string,mixed> $state @param array<string,mixed> $row @return array<string,mixed> */
    private static function row(array $state, array $row): array
    {
        $at = is_string($row['timestamp'] ?? null) ? (int)strtotime($row['timestamp']) : 0;
        $content = $row['message']['content'] ?? null;
        if (($row['type'] ?? '') === 'assistant') {
            foreach (is_array($content) ? $content : [] as $part) {
                if (!is_array($part) || ($part['type'] ?? '') !== 'tool_use') continue;
                $input = is_array($part['input'] ?? null) ? $part['input'] : [];
                $name = (string)($part['name'] ?? '');
                if ($name === 'Bash' || $name === 'Monitor') {
                    $words = is_string($input['description'] ?? null) && trim($input['description']) !== '' ? $input['description'] : (is_string($input['command'] ?? null) ? $input['command'] : '');
                    $state['calls'][(string)($part['id'] ?? '')] = ['type' => $name === 'Monitor' ? 'watch' : 'job', 'name' => self::line($words)];
                    $state['calls'] = array_slice($state['calls'], -self::MAX_CALLS, null, true);
                } elseif ($name === 'TaskStop' || $name === 'KillShell') {
                    foreach (['task_id', 'shell_id'] as $key) if (is_string($input[$key] ?? null)) unset($state['work'][$input[$key]]);
                }
            }
            return $state;
        }
        if (($row['type'] ?? '') !== 'user') return $state;
        $result = is_array($row['toolUseResult'] ?? null) ? $row['toolUseResult'] : [];
        $task = $result['backgroundTaskId'] ?? $result['taskId'] ?? null;
        if (is_string($task) && $task !== '' && is_array($content)) {
            foreach ($content as $part) {
                $call = is_array($part) && ($part['type'] ?? '') === 'tool_result' ? ($state['calls'][(string)($part['tool_use_id'] ?? '')] ?? null) : null;
                if ($call === null) continue;
                $limit = $call['type'] === 'watch' && empty($result['persistent']) && is_numeric($result['timeoutMs'] ?? null) ? intdiv((int)$result['timeoutMs'], 1000) : 0;
                $state['work'][$task] = $call + ['since' => $at, 'last' => '', 'limit' => $limit];
                $state['work'] = array_slice($state['work'], -self::MAX_WORK, null, true);
            }
            return $state;
        }
        $text = is_string($content) ? $content : (is_array($content) && is_string($content[0]['text'] ?? null) ? $content[0]['text'] : '');
        if (!str_starts_with(ltrim($text), '<task-notification>')) return $state;
        preg_match_all('~<task-notification>(.*?)</task-notification>~s', $text, $notes);
        foreach ($notes[1] as $note) {
            if (preg_match('~<task-id>([^<]+)</task-id>~', $note, $m) !== 1 || !isset($state['work'][trim($m[1])])) continue;
            $id = trim($m[1]);
            $events = ChatBackgroundEvents::parse('<task-notification>' . $note . '</task-notification>');
            $last = $events === [] ? null : $events[count($events) - 1];
            if (str_contains($note, '<status>') || ($last !== null && $last['state'] !== 'event')) unset($state['work'][$id]);
            elseif ($last !== null) $state['work'][$id]['last'] = self::line($last['text']);
        }
        return $state;
    }

    private static function line(string $s): string
    {
        return mb_substr(trim((string)preg_replace('/[\x00-\x1F\x7F\s]+/', ' ', $s)), 0, 160);
    }
}
