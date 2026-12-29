<?php
declare(strict_types=1);

namespace AICliAgents\Services;

use Closure;

/** Reads one masked activity detail after a person opens its history row (#1502). */
final class WebChatFullActivityService
{
    private WorkspaceBindingService $bindings;
    /** @var Closure(array<string,mixed>):?string */
    private Closure $databasePath;

    public function __construct(?WorkspaceBindingService $bindings = null, ?callable $databasePath = null)
    {
        $this->bindings = $bindings ?? new WorkspaceBindingService();
        $this->databasePath = $databasePath !== null ? Closure::fromCallable($databasePath)
            : static fn(array $binding): ?string => WebChatService::opencode2DatabasePath($binding);
    }

    /**
     * Read one row from the source named by its opaque id. The client never supplies a path or session id.
     *
     * @return array<string,mixed>
     */
    public function detail(string $routeWorkspaceId, string $workspaceId, string $conversationId, int $revision, int $epoch, string $rowId): array
    {
        $binding = $this->bindings->read($routeWorkspaceId, $workspaceId, $conversationId, $revision, $epoch);
        if (($binding['status'] ?? '') !== 'ok' || ($binding['state'] ?? '') !== 'bound') return ['status' => 'changed'];
        if (preg_match('/^cla:([0-9]{1,15}):([A-Za-z0-9_.:-]{1,200})$/D', $rowId, $m) === 1) {
            if ($m[2] === 'compact') return $this->claudeCompactionDetail($binding, (int)$m[1], self::settingsFor($workspaceId));
            return $this->claudeToolDetail($binding, (int)$m[1], $m[2], self::settingsFor($workspaceId));
        }
        if (preg_match('/^cla-th:([0-9]{1,15}):([0-9]{1,8})$/D', $rowId, $m) === 1) {
            return $this->claudeThoughtDetail($binding, (int)$m[1], (int)$m[2], self::settingsFor($workspaceId));
        }
        if (preg_match('/^cdx:([A-Za-z0-9_-]{1,180}):([A-Za-z0-9_-]{1,180})$/D', $rowId, $m) === 1) {
            return $this->codexDetail($binding, $m[1], $m[2], self::settingsFor($workspaceId));
        }
        if (preg_match('/^ocm:([A-Za-z0-9_-]{1,120})$/D', $rowId, $m) === 1) {
            return $this->openCodeMessageDetail($binding, $m[1], self::settingsFor($workspaceId));
        }
        if (preg_match('/^ocp:([A-Za-z0-9_-]{1,120}):([0-9]{1,8})$/D', $rowId, $m) === 1) {
            return $this->openCodePartDetail($binding, $m[1], (int)$m[2], self::settingsFor($workspaceId));
        }
        // WEB_CHAT_MORE_AGENTS.md (#1543): a row of an agent with a reader for its saved conversation.
        if (SavedConversationReaders::isRowId($rowId)) {
            [$home, $folders] = WebChatService::savedPlaceOf($binding);
            $data = SavedConversationReaders::part($home, (string)$binding['agent'], (string)$binding['conversationId'], $folders, $rowId);
            return $data === null ? ['status' => 'gone'] : self::partAnswer((string)($data['type'] ?? ''), self::savedPart($data), self::settingsFor($workspaceId));
        }
        return ['status' => 'gone'];
    }

    /** Kilo Code and OpenCode save the output and the error of a tool as text and the time in its state. @param array<string,mixed> $data @return array<string,mixed> */
    private static function savedPart(array $data): array
    {
        $state = is_array($data['state'] ?? null) ? $data['state'] : [];
        if (is_string($state['output'] ?? null)) $state['content'] = [['text' => $state['output']]];
        if (is_string($state['error'] ?? null)) $state['error'] = ['message' => $state['error']];
        $time = is_array($state['time'] ?? null) ? $state['time'] : (is_array($data['time'] ?? null) ? $data['time'] : []);
        return ['state' => $state, 'time' => ['created' => $time['start'] ?? null, 'completed' => $time['end'] ?? null]] + $data;
    }

    /** @param array<string,mixed> $binding @return array<string,mixed> */
    private function claudeToolDetail(array $binding, int $position, string $toolId, array $settings): array
    {
        $record = WebChatService::claudeActivityRecord($binding, $position, $toolId);
        $tool = is_array($record['tool'] ?? null) ? $record['tool'] : null;
        if ($tool === null) return ['status' => 'gone'];
        $input = is_array($tool['input'] ?? null) ? $tool['input'] : [];
        $result = is_array($record['result'] ?? null) ? $record['result'] : [];
        $name = is_string($tool['name'] ?? null) ? (string)$tool['name'] : 'tool';
        $out = ['status' => 'ok', 'kind' => 'tool', 'title' => $name . ' detail'];
        $time = is_string($record['time'] ?? null) ? strtotime((string)$record['time']) : false;
        if (is_int($time) && $time >= 0) $out['createdAt'] = $time * 1000;
        if (!$settings['output']) $out['outputOff'] = true;
        $output = self::claudeText($result['content'] ?? '');
        $path = $input['file_path'] ?? $input['filePath'] ?? $input['path'] ?? null;
        if (is_string($path) && $path !== '') $out['path'] = self::safeField($path);
        if (in_array($name, ['Bash', 'BashOutput'], true) && is_string($input['command'] ?? null)) $out['command'] = self::safeField((string)$input['command']);
        if (in_array($name, ['Read', 'NotebookRead'], true)) {
            $range = [];
            if (is_numeric($input['offset'] ?? null)) $range[] = 'from line ' . max(1, (int)$input['offset']);
            if (is_numeric($input['limit'] ?? null)) $range[] = 'up to ' . max(1, (int)$input['limit'] + (int)($input['offset'] ?? 0)) . ' lines';
            if ($range !== []) $out['range'] = self::safeField(implode(', ', $range));
        }
        if (in_array($name, ['Grep', 'Glob'], true) && is_string($input['pattern'] ?? null)) $out['pattern'] = self::safeField((string)$input['pattern']);
        if (in_array(strtolower($name), ['execute', 'execute_code', 'run_code', 'python'], true)) {
            $code = $input['code'] ?? $input['script'] ?? '';
            if (is_string($code)) $out['code'] = self::safeField($code);
        }
        if (in_array($name, ['Edit', 'Write', 'MultiEdit', 'NotebookEdit'], true)) {
            foreach (['old_string' => 'oldString', 'new_string' => 'newString', 'content' => 'content'] as $source => $target) {
                if (is_string($input[$source] ?? null)) $out[$target] = self::safeField((string)$input[$source]);
            }
        }
        if (array_intersect(['command', 'path', 'range', 'pattern', 'code', 'oldString', 'newString', 'content'], array_keys($out)) === [] && $input !== []) {
            $encoded = json_encode($input, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            if (is_string($encoded)) $out['input'] = self::safeField($encoded);
        }
        if ($settings['output'] && $output !== '') $out['output'] = self::safeField($output);
        if (($result['is_error'] ?? false) === true) { $out['state'] = 'failed'; if ($settings['output'] && $output !== '') $out['error'] = self::safeField($output); }
        elseif ($result !== []) $out['state'] = 'done';
        return $out;
    }

    /** @param array<string,mixed> $binding @return array<string,mixed> */
    private function claudeThoughtDetail(array $binding, int $position, int $ordinal, array $settings): array
    {
        $row = WebChatService::claudeActivityRecord($binding, $position);
        $content = is_array($row['message']['content'] ?? null) ? $row['message']['content'] : [];
        $block = $content[$ordinal] ?? null;
        if (!is_array($block) || ($block['type'] ?? '') !== 'thinking' || !is_string($block['thinking'] ?? null)) return ['status' => 'gone'];
        $time = is_string($row['timestamp'] ?? null) ? strtotime((string)$row['timestamp']) : false;
        return ['status' => 'ok', 'kind' => 'thought', 'title' => 'Thought', 'thought' => self::safeField((string)$block['thinking']),
            'createdAt' => is_int($time) && $time >= 0 ? $time * 1000 : null];
    }

    /** @param array<string,mixed> $binding @return array<string,mixed> */
    private function claudeCompactionDetail(array $binding, int $position, array $settings): array
    {
        $row = WebChatService::claudeActivityRecord($binding, $position);
        if (!is_array($row) || (string)($row['subtype'] ?? '') !== 'compact_boundary') return ['status' => 'gone'];
        $summary = is_string($row['summary'] ?? null) ? (string)$row['summary'] : self::claudeText($row['message']['content'] ?? '');
        $time = is_string($row['timestamp'] ?? null) ? strtotime((string)$row['timestamp']) : false;
        return ['status' => 'ok', 'kind' => 'compaction', 'title' => 'The conversation was compacted', 'summary' => self::safeField($summary),
            'createdAt' => is_int($time) && $time >= 0 ? $time * 1000 : null];
    }

    /** @param array<string,mixed> $binding @return array<string,mixed> */
    private function codexDetail(array $binding, string $encodedTurn, string $encodedItem, array $settings): array
    {
        $decode = static function (string $value): ?string {
            $decoded = base64_decode(strtr($value . str_repeat('=', (4 - strlen($value) % 4) % 4), '-_', '+/'), true);
            return is_string($decoded) && $decoded !== '' && strlen($decoded) <= 128 ? $decoded : null;
        };
        $turnId = $decode($encodedTurn);
        $itemId = $decode($encodedItem);
        if ($turnId === null || $itemId === null) return ['status' => 'gone'];
        $items = WebChatService::codexTurnItems($binding, $turnId, $itemId);
        $entry = is_array($items[0] ?? null) ? $items[0] : null;
        $item = is_array($entry['item'] ?? null) ? $entry['item'] : $entry;
        if (!is_array($item) || ($item['id'] ?? '') !== $itemId) return ['status' => 'gone'];
        $type = (string)($item['type'] ?? '');
        $createdAt = self::integer($item['startedAtMs'] ?? $item['createdAtMs'] ?? $item['time']['created'] ?? null);
        $completedAt = self::integer($item['completedAtMs'] ?? $item['time']['completed'] ?? null);
        $durationMs = self::integer($item['durationMs'] ?? $item['duration'] ?? null);
        $timing = ['createdAt' => $createdAt, 'completedAt' => $completedAt, 'durationMs' => $durationMs];
        if ($type === 'reasoning') {
            if (!$settings['thoughts']) return ['status' => 'ok', 'thoughtsOff' => true];
            $thought = is_string($item['text'] ?? null) ? (string)$item['text'] : (is_string($item['summary'] ?? null) ? (string)$item['summary'] : '');
            return ['status' => 'ok', 'kind' => 'thought', 'title' => 'Thought', 'thought' => self::safeField($thought)] + $timing;
        }
        if ($type === 'contextCompaction') {
            $summary = is_string($item['summary'] ?? null) ? (string)$item['summary'] : (is_string($item['text'] ?? null) ? (string)$item['text'] : '');
            return ['status' => 'ok', 'kind' => 'compaction', 'title' => 'The conversation was compacted', 'summary' => self::safeField($summary)] + $timing;
        }
        $out = ['status' => 'ok', 'kind' => 'tool', 'title' => 'Tool detail', 'state' => (string)($item['status'] ?? ''), 'outputOff' => !$settings['output']] + $timing;
        if ($type === 'commandExecution') {
            $out['title'] = 'Command detail';
            if (is_string($item['command'] ?? null)) $out['command'] = self::safeField((string)$item['command']);
            if ($settings['output'] && is_string($item['aggregatedOutput'] ?? null) && $item['aggregatedOutput'] !== '') $out['output'] = self::safeField((string)$item['aggregatedOutput']);
            $out['exitCode'] = self::integer($item['exitCode'] ?? null);
        } elseif ($type === 'fileChange') {
            $changes = is_array($item['changes'] ?? null) ? $item['changes'] : [];
            $paths = [];
            $diffs = [];
            foreach ($changes as $change) {
                if (!is_array($change)) continue;
                if (is_string($change['path'] ?? null)) $paths[] = (string)$change['path'];
                foreach (['diff', 'content', 'newContent'] as $key) if (is_string($change[$key] ?? null)) $diffs[] = (string)$change[$key];
            }
            if ($paths !== []) $out['path'] = self::safeField(implode("\n", $paths));
            if ($diffs !== []) $out['content'] = self::safeField(implode("\n", $diffs));
        } elseif (in_array($type, ['mcpToolCall', 'dynamicToolCall'], true)) {
            $out['title'] = 'Tool detail';
            $name = trim((string)($item['server'] ?? '') . ': ' . (string)($item['tool'] ?? ''));
            if ($name !== ':') $out['path'] = self::safeField($name);
            $input = $item['arguments'] ?? $item['input'] ?? $item['params'] ?? null;
            if ($input !== null) {
                $encoded = is_string($input) ? $input : json_encode($input, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
                if (is_string($encoded)) $out['input'] = self::safeField($encoded);
            }
            $resultText = $item['result'] ?? $item['aggregatedOutput'] ?? null;
            if ($settings['output'] && is_string($resultText) && $resultText !== '') $out['output'] = self::safeField($resultText);
            if (is_string($item['error'] ?? null) && $item['error'] !== '') $out['error'] = self::safeField((string)$item['error']);
        } else {
            $encoded = json_encode($item, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            if (is_string($encoded)) $out['input'] = self::safeField($encoded);
        }
        return $out;
    }

    private static function claudeText(mixed $value): string
    {
        if (is_string($value)) return $value;
        if (!is_array($value)) return '';
        $parts = [];
        foreach ($value as $entry) {
            if (is_string($entry)) $parts[] = $entry;
            elseif (is_array($entry) && is_string($entry['text'] ?? null)) $parts[] = (string)$entry['text'];
        }
        return implode("\n", $parts);
    }

    /** @param array<string,mixed> $binding @param array{output:bool,thoughts:bool} $settings @return array<string,mixed> */
    private function openCodeMessageDetail(array $binding, string $id, array $settings): array
    {
        $db = $this->openCodeDatabase($binding);
        if ($db === null || !WebChatService::opencode2SessionMatches($db, $binding)) return ['status' => 'gone'];
        try {
            $stmt = $db->prepare('SELECT type,data,time_created FROM session_message WHERE session_id=:session AND id=:id');
            if ($stmt === false) return ['status' => 'gone'];
            $stmt->bindValue(':session', (string)$binding['conversationId'], SQLITE3_TEXT);
            $stmt->bindValue(':id', $id, SQLITE3_TEXT);
            $rows = $stmt->execute();
            $row = $rows === false ? false : $rows->fetchArray(SQLITE3_ASSOC);
            if (!is_array($row)) return ['status' => 'gone'];
            $data = json_decode((string)($row['data'] ?? ''), true);
            if (!is_array($data)) return ['status' => 'gone'];
            $type = (string)($row['type'] ?? '');
            $out = ['status' => 'ok', 'kind' => $type, 'title' => 'Conversation detail', 'createdAt' => self::integer($row['time_created'] ?? null)];
            if ($type === 'compaction') {
                $out['title'] = 'The conversation was compacted';
                $out['summary'] = self::safeField(is_string($data['summary'] ?? null) ? $data['summary'] : '');
            } elseif ($type === 'synthetic') {
                $source = (string)($data['metadata']['source'] ?? '');
                $out['title'] = $source === 'subagent' ? 'The helper finished' : ($source === 'shell' ? 'Background command' : 'Conversation detail');
                if ($source === 'shell') {
                    $out['command'] = self::safeField(is_string($data['description'] ?? null) ? $data['description'] : '');
                    $out['output'] = $settings['output'] ? self::safeField(self::backgroundOutput($data)) : '';
                    $out['outputOff'] = !$settings['output'];
                    $out['exitCode'] = self::integer($data['metadata']['exit'] ?? null);
                    if (is_string($data['metadata']['error'] ?? null) && $data['metadata']['error'] !== '') $out['error'] = self::safeField((string)$data['metadata']['error']);
                } elseif ($source === 'subagent') {
                    $out['summary'] = self::safeField(is_string($data['description'] ?? null) ? $data['description'] : '');
                } elseif (($data['metadata']['notice'] ?? null) === 'restart') {
                    $out['summary'] = self::safeField(is_string($data['description'] ?? null) ? $data['description'] : 'The agent continued after a restart.');
                }
            } elseif ($type === 'model-switched') {
                $out['title'] = 'The model changed';
                $out['summary'] = self::safeField((string)($data['previous']['id'] ?? '') . ' → ' . (string)($data['model']['id'] ?? ''));
            } elseif ($type === 'idle') {
                $out['title'] = 'Turn result';
                $out['summary'] = self::safeField((string)($data['outcome'] ?? ''));
                if (is_array($data['error'] ?? null) && is_string($data['error']['message'] ?? null)) $out['error'] = self::safeField((string)$data['error']['message']);
            } else {
                return ['status' => 'gone'];
            }
            return $out;
        } finally { $db->close(); }
    }

    /** @param array<string,mixed> $binding @param array{output:bool,thoughts:bool} $settings @return array<string,mixed> */
    private function openCodePartDetail(array $binding, string $messageId, int $ordinal, array $settings): array
    {
        $db = $this->openCodeDatabase($binding);
        if ($db === null || !WebChatService::opencode2SessionMatches($db, $binding)) return ['status' => 'gone'];
        try {
            $stmt = $db->prepare('SELECT type,data FROM session_part WHERE session_id=:session AND message_id=:message AND ordinal=:ordinal');
            if ($stmt === false) return ['status' => 'gone'];
            $stmt->bindValue(':session', (string)$binding['conversationId'], SQLITE3_TEXT);
            $stmt->bindValue(':message', $messageId, SQLITE3_TEXT);
            $stmt->bindValue(':ordinal', $ordinal, SQLITE3_INTEGER);
            $rows = $stmt->execute();
            $row = $rows === false ? false : $rows->fetchArray(SQLITE3_ASSOC);
            if (!is_array($row)) return ['status' => 'gone'];
            $data = json_decode((string)($row['data'] ?? ''), true);
            if (!is_array($data)) return ['status' => 'gone'];
            return self::partAnswer((string)($row['type'] ?? ''), $data, $settings);
        } finally { $db->close(); }
    }

    /**
     * The details of one saved part, for OpenCode 2, OpenCode and Kilo Code.
     *
     * @param array<string,mixed> $data
     * @param array{output:bool,thoughts:bool} $settings
     * @return array<string,mixed>
     */
    private static function partAnswer(string $type, array $data, array $settings): array
    {
        if ($type === 'reasoning') {
            if (!$settings['thoughts']) return ['status' => 'ok', 'thoughtsOff' => true];
            return ['status' => 'ok', 'kind' => 'thought', 'title' => 'Thought', 'thought' => self::safeField((string)($data['text'] ?? '')),
                'createdAt' => self::integer($data['time']['created'] ?? null), 'completedAt' => self::integer($data['time']['completed'] ?? null)];
        }
        if ($type !== 'tool') return ['status' => 'gone'];
        $input = is_array($data['state']['input'] ?? null) ? $data['state']['input'] : [];
        $content = is_array($data['state']['content'] ?? null) ? $data['state']['content'] : [];
        $output = [];
        foreach ($content as $item) if (is_array($item) && is_string($item['text'] ?? null)) $output[] = (string)$item['text'];
        $name = is_string($data['tool'] ?? null) ? (string)$data['tool'] : (is_string($data['name'] ?? null) ? (string)$data['name'] : 'Tool');
        $created = self::integer($data['time']['created'] ?? null);
        $completed = self::integer($data['time']['completed'] ?? null);
        $out = ['status' => 'ok', 'kind' => 'tool', 'title' => $name . ' detail',
            'outputOff' => !$settings['output'], 'state' => (string)($data['state']['status'] ?? ''),
            'createdAt' => $created, 'completedAt' => $completed,
            'durationMs' => $created !== null && $completed !== null ? max(0, $completed - $created) : null];
        $lower = strtolower($name);
        $path = $input['filePath'] ?? $input['file_path'] ?? $input['path'] ?? null;
        if (is_string($path) && $path !== '') $out['path'] = self::safeField($path);
        if (in_array($lower, ['bash', 'shell', 'command'], true)) {
            $command = $input['command'] ?? $data['description'] ?? '';
            if (is_string($command) && $command !== '') $out['command'] = self::safeField($command);
        } elseif (in_array($lower, ['read', 'list'], true)) {
            $range = [];
            if (is_numeric($input['offset'] ?? null)) $range[] = 'from line ' . max(1, (int)$input['offset']);
            if (is_numeric($input['limit'] ?? null)) $range[] = 'up to ' . max(1, (int)$input['limit'] + (int)($input['offset'] ?? 0)) . ' lines';
            if ($range !== []) $out['range'] = self::safeField(implode(', ', $range));
        } elseif (in_array($lower, ['grep', 'glob'], true)) {
            if (is_string($input['pattern'] ?? null)) $out['pattern'] = self::safeField((string)$input['pattern']);
        } elseif (in_array($lower, ['edit', 'write', 'patch', 'multiedit'], true)) {
            foreach (['oldString' => 'oldString', 'old_string' => 'oldString', 'newString' => 'newString', 'new_string' => 'newString', 'content' => 'content'] as $source => $target) {
                if (is_string($input[$source] ?? null)) $out[$target] = self::safeField((string)$input[$source]);
            }
        } elseif (in_array($lower, ['execute', 'execute_code', 'run_code', 'python'], true)) {
            $code = $input['code'] ?? $input['script'] ?? null;
            if (is_string($code)) $out['code'] = self::safeField($code);
        } else {
            $encoded = json_encode($input, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            if (is_string($encoded)) $out['input'] = self::safeField($encoded);
        }
        if ($settings['output'] && $output !== []) $out['output'] = self::safeField(implode("\n", $output));
        $error = is_array($data['state']['error'] ?? null) ? ($data['state']['error']['message'] ?? '') : '';
        if (is_string($error) && $error !== '') $out['error'] = self::safeField($error);
        $exitCode = self::integer($data['state']['exitCode'] ?? $data['state']['metadata']['exit'] ?? null);
        if ($exitCode !== null) $out['exitCode'] = $exitCode;
        return $out;
    }

    /** @param array<string,mixed> $binding */
    private function openCodeDatabase(array $binding): ?\SQLite3
    {
        if (!class_exists('SQLite3')) return null;
        $path = ($this->databasePath)($binding);
        if ($path === null || !is_file($path)) return null;
        try { return new \SQLite3($path, SQLITE3_OPEN_READONLY); } catch (\Throwable) { return null; }
    }

    /** @return array{output:bool,thoughts:bool} */
    public static function settingsFor(string $workspaceId): array
    {
        try {
            $record = SpawnService::findRecord($workspaceId) ?? ['id' => $workspaceId];
            return WorkspaceOverrides::chatActivitySettings($record, ConfigService::getConfig());
        } catch (\Throwable) { return ['output' => false, 'thoughts' => false]; }
    }

    private static function integer(mixed $value): ?int
    {
        return is_numeric($value) ? (int)$value : null;
    }

    /** @param array<string,mixed> $data */
    private static function backgroundOutput(array $data): string
    {
        $text = is_string($data['text'] ?? null) ? (string)$data['text'] : '';
        $text = preg_replace('/^<background-result\\b[^>]*>\\s*/s', '', $text) ?? $text;
        return preg_replace('/\\s*<\\/background-result>\\s*$/s', '', $text) ?? $text;
    }

    /** @return array{text:string,omittedBytes:int,binary:bool} */
    private static function safeField(string $text): array
    {
        return ChatActivitySummary::safeText($text);
    }
}
