<?php
declare(strict_types=1);

/**
 * <module_context>
 *     <name>AcpEventMapper</name>
 *     <description>Turns `session/update` notices of an ACP agent into journal records (docs/specs/WEB_CHAT_VIEW.md, W2-8, "Event mapping").
 *     Message chunks of one role are joined into one message record. A tool call and its updates give tool rows, a plan gives the task list, and
 *     the command list gives the agent's command names. Reasoning is dropped.</description>
 *     <dependencies>WorkspaceScreenService::mask (for the text of a tool title).</dependencies>
 *     <constraints>Pure but for the clock. It reads only the fields it knows. It writes no file and logs nothing. Agent text is data: the page
 *     escapes it.</constraints>
 * </module_context>
 */

namespace AICliAgents\Services;

final class AcpEventMapper
{
    public const COMMAND_PATTERN = '/^[a-z0-9:_-]{1,40}$/D';
    private const MAX_MESSAGE_BYTES = 262144;
    private const MAX_TITLE = 120;
    private const MAX_FILES = 20;
    private const MAX_TASKS = 50;
    private const MAX_COMMANDS = 100;
    private const KIND_MAP = ['read' => 'read', 'edit' => 'edit', 'delete' => 'edit', 'move' => 'edit', 'search' => 'search', 'execute' => 'command', 'fetch' => 'web'];
    private const STATE_MAP = ['pending' => 'running', 'in_progress' => 'running', 'completed' => 'done', 'failed' => 'failed'];
    private const PLAN_MAP = ['completed' => 'done', 'in_progress' => 'doing', 'pending' => 'todo'];

    private string $workspacePath;
    /** @var callable():int */
    private $clock;
    private string $role = '';
    private string $text = '';
    private int $seq = 0;

    /** @param ?callable():int $clock */
    public function __construct(string $workspacePath, ?callable $clock = null)
    {
        $this->workspacePath = rtrim($workspacePath, '/');
        $this->clock = $clock ?? static fn(): int => time();
    }

    /**
     * Map the params of one `session/update`.
     *
     * @param array<string,mixed> $params {sessionId, update}
     * @return list<array<string,mixed>> journal records, in order
     */
    public function map(array $params): array
    {
        $update = $params['update'] ?? null;
        if (!is_array($update) || !is_string($update['sessionUpdate'] ?? null)) return [];
        $kind = (string)$update['sessionUpdate'];

        if ($kind === 'user_message_chunk' || $kind === 'agent_message_chunk') {
            $role = $kind === 'user_message_chunk' ? 'user' : 'assistant';
            $text = self::textOf($update['content'] ?? null);
            if ($text === null) return [];
            $out = $this->role !== '' && $this->role !== $role ? $this->flush() : [];
            $this->role = $role;
            // The text of one message stops growing at the cap: more is never shown (flush() cuts it), so it need not stay in memory.
            if (strlen($this->text) < self::MAX_MESSAGE_BYTES) $this->text .= $text;
            return $out;
        }
        if ($kind === 'agent_thought_chunk') return [];

        $out = $this->flush();
        switch ($kind) {
            case 'tool_call':
            case 'tool_call_update':
                $row = $this->toolRow($update, $kind === 'tool_call');
                if ($row !== null) $out[] = $row;
                break;
            case 'plan':
                $items = [];
                foreach (is_array($update['entries'] ?? null) ? $update['entries'] : [] as $entry) {
                    if (!is_array($entry) || !is_string($entry['content'] ?? null)) continue;
                    $text = self::clean((string)$entry['content'], 200);
                    if ($text === '') continue;
                    $items[] = ['text' => $text, 'state' => self::PLAN_MAP[(string)($entry['status'] ?? '')] ?? 'todo'];
                    if (count($items) >= self::MAX_TASKS) break;
                }
                $out[] = ['t' => 'tasks', 'items' => $items, 'ts' => ($this->clock)()];
                break;
            case 'available_commands_update':
                $names = [];
                foreach (is_array($update['availableCommands'] ?? null) ? $update['availableCommands'] : [] as $command) {
                    $name = is_array($command) && is_string($command['name'] ?? null) ? (string)$command['name'] : '';
                    if (preg_match(self::COMMAND_PATTERN, $name) === 1 && !in_array($name, $names, true)) $names[] = $name;
                    if (count($names) >= self::MAX_COMMANDS) break;
                }
                $out[] = ['t' => 'commands', 'names' => $names, 'ts' => ($this->clock)()];
                break;
            case 'current_mode_update':
                $mode = is_string($update['currentModeId'] ?? null) ? self::clean((string)$update['currentModeId'], 60) : '';
                if ($mode !== '') $out[] = ['t' => 'mode', 'value' => $mode, 'ts' => ($this->clock)()];
                break;
        }
        return $out;
    }

    /** End the message that is being joined. Call it at the end of a replay and at the end of a turn. @return list<array<string,mixed>> */
    public function flush(): array
    {
        if ($this->role === '') return [];
        $record = null;
        $text = trim($this->text);
        // The journal holds one record in 1 MiB: a longer message is cut here, at a character boundary.
        if (strlen($text) > self::MAX_MESSAGE_BYTES) $text = rtrim(mb_strcut($text, 0, self::MAX_MESSAGE_BYTES));
        if ($text !== '') {
            $record = ['t' => 'message', 'id' => 'm' . (++$this->seq), 'role' => $this->role, 'text' => $text, 'ts' => ($this->clock)()];
        }
        $this->role = '';
        $this->text = '';
        return $record === null ? [] : [$record];
    }

    /** @param array<string,mixed> $update @return ?array<string,mixed> */
    private function toolRow(array $update, bool $isCall): ?array
    {
        $id = $update['toolCallId'] ?? null;
        if (!is_string($id) || preg_match('/^[A-Za-z0-9_\-:.]{1,200}$/D', $id) !== 1) return null;
        $state = self::STATE_MAP[(string)($update['status'] ?? '')] ?? ($isCall ? 'running' : null);
        $title = is_string($update['title'] ?? null) ? self::clean((string)$update['title'], self::MAX_TITLE) : '';
        $files = [];
        foreach (is_array($update['locations'] ?? null) ? $update['locations'] : [] as $location) {
            if (!is_array($location) || !is_string($location['path'] ?? null) || $location['path'] === '') continue;
            $files[] = $this->displayPath((string)$location['path']);
            if (count($files) >= self::MAX_FILES) break;
        }
        $kind = is_string($update['kind'] ?? null) ? (string)$update['kind'] : '';
        if ($title === '' && !$isCall) {
            return ['t' => 'tool', 'id' => $id, 'tool' => 'other', 'title' => '', 'state' => $state, 'files' => [], 'ts' => ($this->clock)()];
        }
        return ['t' => 'tool', 'id' => $id, 'tool' => self::KIND_MAP[$kind] ?? 'other', 'title' => $title, 'state' => $state, 'files' => $files, 'ts' => ($this->clock)()];
    }

    /** A path inside the workspace shows relative to it. Any other path shows as its file name only. */
    private function displayPath(string $path): string
    {
        $path = str_replace("\0", '', $path);
        if ($this->workspacePath !== '' && str_starts_with($path, $this->workspacePath . '/')) {
            return self::clean(substr($path, strlen($this->workspacePath) + 1), 200);
        }
        return self::clean(basename($path), 200);
    }

    /** @param mixed $content */
    private static function textOf($content): ?string
    {
        if (!is_array($content) || ($content['type'] ?? '') !== 'text' || !is_string($content['text'] ?? null)) return null;
        return (string)$content['text'];
    }

    /** One line of text: control characters become spaces, secrets are masked, and the length is cut. */
    private static function clean(string $text, int $max): string
    {
        $text = trim((string)preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $text));
        if ($text === '') return '';
        try {
            $text = WorkspaceScreenService::mask($text);
        } catch (\Throwable $e) {
            // Masking is a second guard. The text is still plain data.
        }
        return mb_strlen($text) > $max ? mb_substr($text, 0, $max - 1) . "\u{2026}" : $text;
    }
}
