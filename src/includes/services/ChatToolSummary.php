<?php
declare(strict_types=1);

namespace AICliAgents\Services;

/**
 * Builds the short, safe line for one tool step of an agent turn (WEB_CHAT_VIEW.md, "Tool and task rows").
 *
 * A title holds the tool name and a few input fields only: a command line, a file path, a search pattern or a tool
 * name. It never holds tool output, file content, a diff or a prompt. Every title is masked with
 * WorkspaceScreenService::mask() and holds at most 120 characters. A path outside the workspace folder shows as its
 * file name only.
 */
final class ChatToolSummary
{
    public const MAX_TITLE = 120;
    public const MAX_FILES = 20;
    public const MAX_TASKS = 50;
    private const MAX_TASK_TEXT = 200;
    private const ID_PATTERN = '/^[A-Za-z0-9_\-:.]{1,200}$/D';

    /**
     * The OpenCode 2 `tool` part shape is proven on two hosts: `session_part.type='tool'`, data keys `executed`, `id`, `name`,
     * `native` (optional), `state`, `time`, `type`; state keys `content`, `input`, `metadata`, `status`. Tool names seen: read,
     * shell, webfetch. The history reader turns these parts into rows.
     */
    public static function opencode2ToolShapeVerified(): bool
    {
        return true;
    }

    /**
     * @param array<string,mixed> $block one `tool_use` block of a Claude transcript row
     * @return ?array<string,mixed>
     */
    public static function claudeToolUse(array $block, string $workspacePath, ?string $turn = null): ?array
    {
        $id = $block['id'] ?? null;
        $name = $block['name'] ?? null;
        if (!is_string($id) || preg_match(self::ID_PATTERN, $id) !== 1 || !is_string($name) || $name === '') return null;
        $input = is_array($block['input'] ?? null) ? $block['input'] : [];

        switch ($name) {
            case 'Bash':
            case 'BashOutput':
                $command = is_string($input['command'] ?? null) ? (string)$input['command'] : '';
                return self::row($id, 'command', self::commandTitle($command, $input['description'] ?? null), [], null, $turn);
            case 'Edit':
            case 'Write':
            case 'MultiEdit':
            case 'NotebookEdit':
                $paths = self::pathsOf($input, $workspacePath);
                if (is_array($input['edits'] ?? null)) {
                    foreach ($input['edits'] as $edit) {
                        if (is_array($edit)) $paths = array_merge($paths, self::pathsOf($edit, $workspacePath));
                    }
                }
                $paths = array_slice(array_values(array_unique($paths)), 0, self::MAX_FILES);
                return self::row($id, 'edit', self::pathTitle('Edited', $paths), $paths, null, $turn);
            case 'Read':
            case 'NotebookRead':
            case 'LS':
                $paths = array_slice(self::pathsOf($input, $workspacePath), 0, self::MAX_FILES);
                return self::row($id, 'read', self::pathTitle($name === 'LS' ? 'Looked at' : 'Read', $paths), $name === 'LS' ? [] : $paths, null, $turn);
            case 'Grep':
            case 'Glob':
                $pattern = is_string($input['pattern'] ?? null) ? (string)$input['pattern'] : '';
                return self::row($id, 'search', $pattern === '' ? 'Searched the files' : self::fit('Searched for ', $pattern, ''), [], null, $turn);
            case 'WebSearch':
                return self::row($id, 'web', 'Searched the web', [], null, $turn);
            case 'WebFetch':
                return self::row($id, 'web', 'Fetched a web page', [], null, $turn);
            case 'TodoWrite':
                return self::row($id, 'task', 'Updated the plan', [], null, $turn);
            case 'Task':
            case 'Agent':
                return self::row($id, 'task', 'Started a helper', [], null, $turn);
        }
        if (str_starts_with($name, 'mcp__')) {
            $parts = explode('__', $name, 3);
            $server = $parts[1] ?? '';
            $tool = $parts[2] ?? '';
            if ($server !== '' && $tool !== '') {
                return self::row($id, 'mcp', self::fit('Used tool ', self::safeName($server) . ': ' . str_replace('_', ' ', self::safeName($tool)), ''), [], null, $turn);
            }
        }
        return self::row($id, 'other', self::fit('Used tool ', self::safeName($name), ''), [], null, $turn);
    }

    /**
     * A `tool_result` block gives a state only. The content of the result is never read.
     *
     * @param array<string,mixed> $block
     * @return ?array{id:string,state:string}
     */
    public static function claudeToolResult(array $block): ?array
    {
        $id = $block['tool_use_id'] ?? null;
        if (!is_string($id) || preg_match(self::ID_PATTERN, $id) !== 1) return null;
        return ['id' => $id, 'state' => ($block['is_error'] ?? false) === true ? 'failed' : 'done'];
    }

    /**
     * The `TodoWrite` input as a task list.
     *
     * @param array<string,mixed> $input
     * @return list<array{text:string,state:string}>
     */
    public static function claudeTodos(array $input): array
    {
        $todos = $input['todos'] ?? null;
        if (!is_array($todos)) return [];
        $states = ['completed' => 'done', 'in_progress' => 'doing', 'pending' => 'todo'];
        $items = [];
        foreach ($todos as $todo) {
            if (!is_array($todo)) continue;
            $text = is_string($todo['content'] ?? null) ? self::taskText((string)$todo['content']) : '';
            if ($text === '') continue;
            $items[] = ['text' => $text, 'state' => $states[(string)($todo['status'] ?? '')] ?? 'todo'];
            if (count($items) >= self::MAX_TASKS) break;
        }
        return $items;
    }

    /**
     * One Codex thread item (type names from the codex app-server schema). Messages and reasoning give no row.
     *
     * @param array<string,mixed> $item
     * @return ?array<string,mixed>
     */
    public static function codexItem(array $item, ?string $turn, string $workspacePath): ?array
    {
        $id = $item['id'] ?? null;
        if (!is_string($id) || preg_match(self::ID_PATTERN, $id) !== 1) return null;
        $state = self::codexState($item['status'] ?? null);
        switch ((string)($item['type'] ?? '')) {
            case 'commandExecution':
                $command = is_string($item['command'] ?? null) ? (string)$item['command'] : '';
                $row = self::row($id, 'command', $command === '' ? 'Ran a command' : self::fit('Ran `', $command, '`'), [], $state, $turn);
                if (is_int($item['exitCode'] ?? null)) $row['exitCode'] = (int)$item['exitCode'];
                if (is_int($item['durationMs'] ?? null)) $row['durationMs'] = max(0, (int)$item['durationMs']);
                return $row;
            case 'fileChange':
                $paths = [];
                foreach (is_array($item['changes'] ?? null) ? $item['changes'] : [] as $change) {
                    if (is_array($change) && is_string($change['path'] ?? null) && $change['path'] !== '') {
                        $paths[] = self::displayPath((string)$change['path'], $workspacePath);
                    }
                }
                $paths = array_slice(array_values(array_unique($paths)), 0, self::MAX_FILES);
                return self::row($id, 'edit', self::pathTitle('Edited', $paths), $paths, $state, $turn);
            case 'mcpToolCall':
                $server = is_string($item['server'] ?? null) ? self::safeName((string)$item['server']) : '';
                $tool = is_string($item['tool'] ?? null) ? str_replace('_', ' ', self::safeName((string)$item['tool'])) : '';
                $label = $server !== '' && $tool !== '' ? "$server: $tool" : ($tool !== '' ? $tool : $server);
                return self::row($id, 'mcp', $label === '' ? 'Used a tool' : self::fit('Used tool ', $label, ''), [], $state, $turn);
            case 'dynamicToolCall':
                $tool = is_string($item['tool'] ?? null) ? self::safeName((string)$item['tool']) : '';
                return self::row($id, 'other', $tool === '' ? 'Used a tool' : self::fit('Used tool ', $tool, ''), [], $state, $turn);
            case 'webSearch':
                return self::row($id, 'web', 'Searched the web', [], $state, $turn);
            case 'collabAgentToolCall':
                return self::row($id, 'task', 'Started a helper', [], $state, $turn);
            // WEB_CHAT_PICTURES.md: a picture that the agent looked at or made. The picture itself is described by WebChatPictureService.
            case 'imageView':
                return self::row($id, 'read', 'Looked at a picture', array_slice(self::pathsOf($item, $workspacePath), 0, self::MAX_FILES), $state, $turn);
            case 'imageGeneration':
                return self::row($id, 'other', 'Made a picture', [], $state, $turn);
        }
        return null;
    }

    /**
     * A Codex `plan` item holds text. List lines (bullets or numbers, with an optional [ ] or [x]) become the tasks.
     *
     * @param array<string,mixed> $item
     * @return list<array{text:string,state:string}>
     */
    public static function codexPlanItems(array $item): array
    {
        $text = is_string($item['text'] ?? null) ? (string)$item['text'] : '';
        $items = [];
        foreach (preg_split('/\R/', $text) ?: [] as $line) {
            if (preg_match('/^\s*(?:[-*]|\d+[.)])\s+(?:\[( |x|X)\]\s+)?(.+)$/u', $line, $m) !== 1) continue;
            $label = self::taskText($m[2]);
            if ($label === '') continue;
            $items[] = ['text' => $label, 'state' => ($m[1] === 'x' || $m[1] === 'X') ? 'done' : 'todo'];
            if (count($items) >= self::MAX_TASKS) break;
        }
        return $items;
    }

    /**
     * The data of one OpenCode 2 `tool` part. The shape is not verified live yet (see opencode2ToolShapeVerified()),
     * so the reader uses this only when that check says so.
     *
     * @param array<string,mixed> $data
     * @return ?array<string,mixed>
     */
    public static function opencode2Part(array $data, string $partId, string $workspacePath): ?array
    {
        $name = is_string($data['tool'] ?? null) ? (string)$data['tool'] : (is_string($data['name'] ?? null) ? (string)$data['name'] : '');
        if ($name === '' || preg_match(self::ID_PATTERN, $partId) !== 1) return null;
        $state = is_array($data['state'] ?? null) ? $data['state'] : [];
        $input = is_array($state['input'] ?? null) ? $state['input'] : [];
        $status = ['pending' => 'running', 'running' => 'running', 'completed' => 'done', 'error' => 'failed'][(string)($state['status'] ?? '')] ?? null;
        $lower = strtolower($name);
        if ($lower === 'bash' || $lower === 'shell') {
            $command = is_string($input['command'] ?? null) ? (string)$input['command'] : '';
            $row = self::row($partId, 'command', self::commandTitle($command, $input['description'] ?? null), [], $status);
            $exit = $state['exitCode'] ?? $state['metadata']['exit'] ?? null;
            if (is_numeric($exit)) $row['exitCode'] = (int)$exit;
            $created = is_numeric($data['time']['created'] ?? null) ? (int)$data['time']['created'] : null;
            $completed = is_numeric($data['time']['completed'] ?? null) ? (int)$data['time']['completed'] : null;
            if ($created !== null && $completed !== null) $row['durationMs'] = max(0, $completed - $created);
            return $row;
        }
        if (in_array($lower, ['edit', 'write', 'patch', 'multiedit'], true)) {
            $paths = array_slice(self::pathsOf($input, $workspacePath), 0, self::MAX_FILES);
            return self::row($partId, 'edit', self::pathTitle('Edited', $paths), $paths, $status);
        }
        if (in_array($lower, ['read', 'list'], true)) {
            $paths = array_slice(self::pathsOf($input, $workspacePath), 0, self::MAX_FILES);
            return self::row($partId, 'read', self::pathTitle('Read', $paths), $paths, $status);
        }
        if (in_array($lower, ['grep', 'glob'], true)) {
            $pattern = is_string($input['pattern'] ?? null) ? (string)$input['pattern'] : '';
            return self::row($partId, 'search', $pattern === '' ? 'Searched the files' : self::fit('Searched for ', $pattern, ''), [], $status);
        }
        if (in_array($lower, ['webfetch', 'websearch'], true)) {
            return self::row($partId, 'web', 'Searched the web', [], $status);
        }
        if ($lower === 'todowrite') {
            return self::row($partId, 'task', 'Updated the plan', [], $status);
        }
        return self::row($partId, 'other', self::fit('Used tool ', self::safeName($name), ''), [], $status);
    }

    /** @param list<array{text:string,state:string}> $items @return ?array{source:string,items:list<array{text:string,state:string}>} */
    public static function tasks(string $source, array $items): ?array
    {
        return $items === [] ? null : ['source' => $source, 'items' => array_slice($items, 0, self::MAX_TASKS)];
    }

    /** What the chat hides in this request (ChatSecretPolicy). The full mask, until the chat request of a person says something else. */
    private static string $level = 'all';

    public static function useLevel(string $level): void
    {
        self::$level = ChatSecretPolicy::normalise($level);
    }

    /** @var ?array<string,string> the known secrets, loaded once for the request */
    private static ?array $secretCache = null;
    private static int $secretLoads = 0;

    /**
     * WorkspaceScreenService::mask() with the list of known secrets loaded once for the request. A page holds up to
     * 300 rows and each title, file name and plan text is masked; the vault is read once, not for every one.
     */
    public static function mask(string $text): string
    {
        if ($text === '' || self::$level === 'nothing') return $text;
        $own = WorkspaceScreenService::$knownSecrets === null;
        if ($own) {
            if (self::$secretCache === null) {
                self::$secretLoads++;
                try {
                    self::$secretCache = RedactionService::loadKnownSecrets();
                } catch (\Throwable $e) {
                    self::$secretCache = [];
                }
            }
            WorkspaceScreenService::$knownSecrets = self::$secretCache;
        }
        try {
            return self::$level === 'known' ? WorkspaceScreenService::maskKnown($text) : WorkspaceScreenService::mask($text);
        } finally {
            if ($own) WorkspaceScreenService::$knownSecrets = null;
        }
    }

    /** How many times this request read the known secrets (a test checks that it is at most one). */
    public static function secretLoadCount(): int
    {
        return self::$secretLoads;
    }

    public static function resetMaskCacheForTests(): void
    {
        self::$level = 'all';
        self::$secretCache = null;
        self::$secretLoads = 0;
    }

    /**
     * Rebuild a tool row from a source that this plugin does not control the shape of (the chat bridge journal):
     * only the known fields, each bounded and masked. An update row (an empty title) keeps its id and state only.
     *
     * @param array<string,mixed> $row
     * @return ?array<string,mixed>
     */
    public static function cleanRow(array $row): ?array
    {
        $id = $row['id'] ?? null;
        if (!is_string($id) || preg_match(self::ID_PATTERN, $id) !== 1) return null;
        $state = in_array($row['state'] ?? null, ['running', 'done', 'failed'], true) ? (string)$row['state'] : null;
        $title = is_string($row['title'] ?? null) ? trim((string)$row['title']) : '';
        if ($title === '') return ['kind' => 'tool', 'id' => $id, 'title' => '', 'state' => $state];
        $title = self::mask((string)preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $title));
        if (mb_strlen($title) > self::MAX_TITLE) $title = mb_substr($title, 0, self::MAX_TITLE - 1) . "\u{2026}";
        $allowedTools = ['command', 'edit', 'read', 'search', 'web', 'mcp', 'task', 'other', 'thought', 'background', 'helper', 'restart', 'model', 'turn_failed', 'turn_interrupted', 'compaction'];
        $tool = in_array($row['tool'] ?? null, $allowedTools, true) ? (string)$row['tool'] : 'other';
        $text = static fn($value, int $max): ?string => is_string($value) && $value !== '' ? substr($value, 0, $max) : null;
        return [
            'kind' => 'tool',
            'id' => $id,
            'turn' => $text($row['turn'] ?? null, 200),
            'tool' => $tool,
            'title' => $title,
            'state' => $state,
            'files' => self::cleanFiles(is_array($row['files'] ?? null) ? $row['files'] : []),
            'time' => is_int($row['time'] ?? null) ? (int)$row['time'] : $text($row['time'] ?? null, 64),
            'after' => $text($row['after'] ?? null, 200),
            'detailId' => $text($row['detailId'] ?? null, 400),
            'exitCode' => is_int($row['exitCode'] ?? null) ? (int)$row['exitCode'] : null,
            'durationMs' => is_int($row['durationMs'] ?? null) ? max(0, (int)$row['durationMs']) : null,
        ];
    }

    /**
     * @param array<string,mixed> $tasks
     * @return ?array{source:string,items:list<array{text:string,state:string}>}
     */
    public static function cleanTasks(array $tasks): ?array
    {
        $items = [];
        foreach (is_array($tasks['items'] ?? null) ? $tasks['items'] : [] as $item) {
            if (!is_array($item) || !is_string($item['text'] ?? null)) continue;
            $text = self::taskText((string)$item['text']);
            if ($text === '') continue;
            $items[] = ['text' => $text, 'state' => in_array($item['state'] ?? null, ['todo', 'doing', 'done'], true) ? (string)$item['state'] : 'todo'];
            if (count($items) >= self::MAX_TASKS) break;
        }
        $source = is_string($tasks['source'] ?? null) && preg_match('/^[a-z0-9_-]{1,20}$/D', (string)$tasks['source']) === 1 ? (string)$tasks['source'] : 'acp';
        return self::tasks($source, $items);
    }

    /** At most 20 file names, each masked and cut to 200 characters. @param array<int,mixed> $files @return list<string> */
    private static function cleanFiles(array $files): array
    {
        $out = [];
        foreach ($files as $file) {
            if (!is_string($file) || $file === '') continue;
            $file = self::mask(str_replace("\0", '', $file));
            $out[] = mb_strlen($file) > 200 ? mb_substr($file, 0, 199) . "\u{2026}" : $file;
            if (count($out) >= self::MAX_FILES) break;
        }
        return $out;
    }

    /** The bytes that a row adds to a page. The reader counts them against the page limit. */
    public static function rowBytes(array $row): int
    {
        $bytes = strlen((string)($row['title'] ?? '')) + strlen((string)($row['detailId'] ?? ''));
        foreach (is_array($row['files'] ?? null) ? $row['files'] : [] as $file) $bytes += strlen((string)$file);
        foreach (['input', 'path', 'range', 'pattern', 'code', 'oldString', 'newString', 'content', 'error'] as $key) {
            if (is_string($row[$key] ?? null)) $bytes += strlen((string)$row[$key]);
        }
        // The picture entries of a row count too (security review S10).
        if (isset($row['pictures']) && is_array($row['pictures'])) $bytes += strlen((string)json_encode($row['pictures']));
        return $bytes;
    }

    /** @param list<string> $files @return array<string,mixed> */
    private static function row(string $id, string $tool, string $title, array $files, ?string $state, ?string $turn = null): array
    {
        return [
            'kind' => 'tool',
            'id' => $id,
            'turn' => $turn !== null && $turn !== '' ? substr($turn, 0, 200) : null,
            'tool' => $tool,
            'title' => $title,
            'state' => $state,
            'files' => self::cleanFiles($files),
            'time' => null,
        ];
    }

    private static function codexState($status): ?string
    {
        return ['inProgress' => 'running', 'completed' => 'done', 'failed' => 'failed', 'declined' => 'failed'][(string)$status] ?? null;
    }

    /** "Edited a.php", "Edited a.php and 2 more", or "Edited a file" with no path. @param list<string> $paths */
    private static function pathTitle(string $verb, array $paths): string
    {
        if ($paths === []) return $verb . ' a file';
        $more = count($paths) - 1;
        return self::fit($verb . ' ', $paths[0], $more > 0 ? " and $more more" : '');
    }

    /** @param array<string,mixed> $input @return list<string> */
    private static function pathsOf(array $input, string $workspacePath): array
    {
        $paths = [];
        foreach (['file_path', 'filePath', 'notebook_path', 'path'] as $key) {
            if (is_string($input[$key] ?? null) && $input[$key] !== '') {
                $paths[] = self::displayPath((string)$input[$key], $workspacePath);
                break;
            }
        }
        return array_values(array_filter($paths, static fn(string $p): bool => $p !== ''));
    }

    /** A path inside the folder shows relative to it. Any other path shows as its file name only. */
    private static function displayPath(string $path, string $workspacePath): string
    {
        $path = str_replace(["\0", '\\'], ['', '/'], $path);
        $isAbsolute = str_starts_with($path, '/');
        $parts = [];
        foreach (explode('/', $path) as $segment) {
            if ($segment === '' || $segment === '.') continue;
            if ($segment === '..') {
                if ($parts === []) return basename($path);
                array_pop($parts);
                continue;
            }
            $parts[] = $segment;
        }
        $normal = ($isAbsolute ? '/' : '') . implode('/', $parts);
        $root = rtrim(str_replace('\\', '/', $workspacePath), '/');
        if ($isAbsolute) {
            if ($root !== '' && str_starts_with($normal, $root . '/')) return substr($normal, strlen($root) + 1);
            return $parts === [] ? '' : (string)end($parts);
        }
        return $normal;
    }

    /** Mask first, then cut, so the prefix and the suffix always stay and the whole title has at most 120 characters. */
    /**
     * #1560: the agent says in plain words what a command does (Claude Code and OpenCode 2 save it with the command). That is the title;
     * the command itself is in the details. Without such words the title is the start of the command.
     * @param mixed $description
     */
    private static function commandTitle(string $command, $description): string
    {
        $words = is_string($description) ? trim((string)preg_replace('/[\x00-\x1F\x7F\s]+/u', ' ', $description)) : '';
        if ($words !== '') return self::fit('', $words, '');
        return $command === '' ? 'Ran a command' : self::fit('Ran `', $command, '`');
    }

    private static function fit(string $prefix, string $piece, string $suffix): string
    {
        $piece = trim((string)preg_replace('/[\x00-\x1F\x7F\s]+/u', ' ', $piece));
        $piece = self::mask($piece);
        $room = max(1, self::MAX_TITLE - mb_strlen($prefix . $suffix));
        if (mb_strlen($piece) > $room) $piece = mb_substr($piece, 0, max(0, $room - 1)) . "\u{2026}";
        return $prefix . $piece . $suffix;
    }

    private static function taskText(string $text): string
    {
        $text = trim((string)preg_replace('/[\x00-\x1F\x7F\s]+/u', ' ', $text));
        if ($text === '') return '';
        $text = self::mask($text);
        return mb_strlen($text) > self::MAX_TASK_TEXT ? mb_substr($text, 0, self::MAX_TASK_TEXT - 1) . "\u{2026}" : $text;
    }

    /** Keep the characters that a tool or server name has; drop anything else. */
    private static function safeName(string $name): string
    {
        return (string)preg_replace('/[^A-Za-z0-9_.:\- ]/', '', $name);
    }
}
