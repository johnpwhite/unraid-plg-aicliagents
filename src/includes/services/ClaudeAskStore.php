<?php
/**
 * <module_context>
 *     <name>ClaudeAskStore</name>
 *     <description>The questions of Claude Code that wait for a person (docs/specs/WEB_CHAT_CLAUDE_QUESTIONS.md, #1559). The hook
 *     aicli-chat-ask-hook.sh saves each one as its own file and waits for an answer file with the same id. This class reads the questions,
 *     removes those that the terminal answered, and writes an answer.</description>
 *     <dependencies>SecretPaths, ChatEventLog (the rule for a workspace id), AtomicWriteService.</dependencies>
 *     <constraints>It never decides who may answer: the caller checks the person, the setting and the conversation. One answer belongs to one id.</constraints>
 * </module_context>
 */

declare(strict_types=1);

namespace AICliAgents\Services;

final class ClaudeAskStore
{
    public const MAX_AGE = 600;
    private const MAX_ASKS = 10;
    private const TAIL_BYTES = 1048576;

    public static ?string $rootForTests = null;
    /** @var ?callable(int):bool */
    public static $alive = null;

    private static function dir(string $workspaceId): ?string
    {
        if (!ChatEventLog::validWorkspaceId($workspaceId)) return null;
        $root = rtrim(self::$rootForTests ?? SecretPaths::stateRoot(), '/') . '/web-chat-claude-asks';
        $dir = $root . '/' . $workspaceId;
        return is_link($root) || is_link($dir) || !is_dir($dir) ? null : $dir;
    }

    /**
     * The questions of one conversation that still wait, the oldest first.
     * @return list<array{id:string,tool:string,input:array<string,mixed>,at:int}>
     */
    public static function pending(string $workspaceId, string $conversationId, string $transcript = '', ?int $now = null): array
    {
        $dir = self::dir($workspaceId);
        if ($dir === null || $conversationId === '') return [];
        $now = $now ?? time();
        $out = [];
        foreach (glob($dir . '/*.json') ?: [] as $file) {
            $id = basename($file, '.json');
            if (preg_match('/^[a-f0-9]{32}$/D', $id) !== 1 || is_link($file) || !is_file($file)) continue;
            clearstatcache(true, $file);
            $at = (int)@filemtime($file);
            $pid = (int)trim((string)@file_get_contents("$dir/$id.pid"));
            // The hook ended (killed, time limit): nobody reads an answer any more.
            if ($now - $at > self::MAX_AGE || $pid < 2 || !self::isAlive($pid)) { self::drop($dir, $id); continue; }
            if (is_file("$dir/$id.answer")) continue;   // answered a moment ago
            $data = json_decode((string)@file_get_contents($file), true);
            if (!is_array($data) || ($data['session_id'] ?? '') !== $conversationId || !is_string($data['tool_name'] ?? null)) continue;
            $input = is_array($data['tool_input'] ?? null) ? $data['tool_input'] : [];
            $out[] = ['id' => $id, 'tool' => $data['tool_name'], 'input' => $input, 'at' => $at];
        }
        usort($out, static fn(array $a, array $b): int => $a['at'] <=> $b['at'] ?: strcmp($a['id'], $b['id']));
        if ($out !== [] && $transcript !== '') {
            $tail = self::tail($transcript);
            $out = array_values(array_filter($out, static function (array $ask) use ($dir, $tail): bool {
                if (!self::answeredInTerminal($ask, $tail)) return true;
                self::drop($dir, $ask['id']);
                return false;
            }));
        }
        return array_slice($out, 0, self::MAX_ASKS);
    }

    /**
     * Give the hook its answer. False when the question does not wait any more.
     * @param array<string,mixed> $decision the `decision` object of the PermissionRequest hook
     */
    public static function answer(string $workspaceId, string $id, array $decision): bool
    {
        $dir = self::dir($workspaceId);
        if ($dir === null || preg_match('/^[a-f0-9]{32}$/D', $id) !== 1 || !is_file("$dir/$id.json") || file_exists("$dir/$id.answer")) return false;
        $json = json_encode(['hookSpecificOutput' => ['hookEventName' => 'PermissionRequest', 'decision' => $decision]], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        return is_string($json) && AtomicWriteService::write("$dir/$id.answer", $json . "\n", 0600) !== false;
    }

    /** The hook ends when its question is gone. */
    private static function drop(string $dir, string $id): void
    {
        foreach (['json', 'pid', 'answer', 'tmp'] as $end) @unlink("$dir/$id.$end");
    }

    /**
     * Has the conversation a result for exactly this tool call? Then a person answered in the terminal, or Claude Code blocked it by itself.
     * The hook gets no id of the tool call, so the newest call with the same tool and the same input counts.
     * @param array{id:string,tool:string,input:array<string,mixed>,at:int} $ask
     * @param list<array<string,mixed>> $rows
     */
    private static function answeredInTerminal(array $ask, array $rows): bool
    {
        $call = null;
        $results = [];
        foreach ($rows as $row) {
            foreach (is_array($row['message']['content'] ?? null) ? $row['message']['content'] : [] as $part) {
                if (!is_array($part)) continue;
                if (($part['type'] ?? '') === 'tool_use' && ($part['name'] ?? '') === $ask['tool'] && ($part['input'] ?? null) == $ask['input']) $call = (string)($part['id'] ?? '');
                if (($part['type'] ?? '') === 'tool_result') $results[(string)($part['tool_use_id'] ?? '')] = true;
            }
        }
        return $call !== null && $call !== '' && isset($results[$call]);
    }

    /** @return list<array<string,mixed>> the rows at the end of the conversation file */
    private static function tail(string $file): array
    {
        $handle = @fopen($file, 'rb');
        if (!is_resource($handle)) return [];
        $size = (int)(fstat($handle)['size'] ?? 0);
        if ($size > self::TAIL_BYTES) { fseek($handle, $size - self::TAIL_BYTES); fgets($handle); }
        $rows = [];
        while (($line = fgets($handle)) !== false) {
            if (!str_contains($line, '"tool_use"') && !str_contains($line, '"tool_result"')) continue;
            $row = json_decode($line, true);
            if (is_array($row) && empty($row['isSidechain'])) $rows[] = $row;
        }
        fclose($handle);
        return $rows;
    }

    private static function isAlive(int $pid): bool
    {
        return self::$alive !== null ? (bool)(self::$alive)($pid) : is_dir('/proc/' . $pid);
    }
}
