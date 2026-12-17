<?php
declare(strict_types=1);

namespace AICliAgents\Services;

use Closure;

/** Reads bounded, plain-text chat data for one checked workspace binding. */
final class WebChatService
{
    public const MAX_MESSAGES = 50;
    private const MAX_CURSOR_BYTES = 2048;
    private const MAX_MESSAGE_BYTES = 16384;
    private const MAX_PAGE_BYTES = 262144;
    private const MAX_CLAUDE_ROW_BYTES = 131072;
    private const MAX_CLAUDE_READ_BYTES = 1048576;
    private const MAX_CLAUDE_ROWS = 5000;
    private const CLAUDE_LONG_ROW_NOTICE = 'A very long message was skipped.';

    private WorkspaceBindingService $bindings;
    /** @var Closure(array<string,mixed>):(?string) */
    private Closure $claudePathResolver;
    /** @var Closure(string,string,string,mixed,int):array<string,mixed> */
    private Closure $codexReader;
    /** @var Closure(string):array<string,mixed> */
    private Closure $screenReader;
    private int $pageLimit;

    /** The callbacks keep tests on fixture files and away from live workspace state. */
    public function __construct(
        ?WorkspaceBindingService $bindings = null,
        ?callable $claudePathResolver = null,
        ?callable $codexReader = null,
        ?callable $screenReader = null,
        int $pageLimit = self::MAX_MESSAGES
    ) {
        $this->bindings = $bindings ?? new WorkspaceBindingService();
        $this->claudePathResolver = $claudePathResolver !== null
            ? Closure::fromCallable($claudePathResolver)
            : static fn(array $binding): ?string => self::claudeTranscriptPath($binding);
        $this->codexReader = $codexReader !== null
            ? Closure::fromCallable($codexReader)
            : static fn(string $workspaceId, string $threadId, string $workspacePath, $cursor, int $limit): array =>
                self::readCodexPage($workspaceId, $threadId, $workspacePath, $cursor, $limit);
        $this->screenReader = $screenReader !== null
            ? Closure::fromCallable($screenReader)
            : static fn(string $workspaceId): array => WorkspaceScreenService::read(
                $workspaceId, WorkspaceScreenService::MAX_LINES, 'Web chat', true, false
            );
        $this->pageLimit = max(1, min(self::MAX_MESSAGES, $pageLimit));
    }

    /**
     * Read one page after the supplied cursor. The binding check runs before any history or screen reader.
     *
     * @return array<string,mixed>
     */
    public function read(
        string $routeWorkspaceId,
        string $requestedWorkspaceId,
        ?string $expectedConversationId = null,
        ?int $expectedBindingRevision = null,
        ?int $expectedRuntimeEpoch = null,
        ?string $cursor = null
    ): array {
        $binding = $this->bindings->read(
            $routeWorkspaceId,
            $requestedWorkspaceId,
            $expectedConversationId,
            $expectedBindingRevision,
            $expectedRuntimeEpoch
        );
        if (($binding['status'] ?? '') !== 'ok') {
            return self::emptyResult($binding, 'refused', true);
        }
        if (($binding['state'] ?? '') === 'bound'
            && ($expectedConversationId !== ($binding['conversationId'] ?? null)
                || $expectedBindingRevision !== ($binding['bindingRevision'] ?? null)
                || $expectedRuntimeEpoch !== ($binding['runtimeEpoch'] ?? null))) {
            return self::changedResult($binding, 'The chat view is out of date. Refresh it before reading history.');
        }
        if (($binding['state'] ?? '') !== 'bound') {
            return self::emptyResult($binding, 'ok', false);
        }

        $agent = (string)($binding['agent'] ?? '');
        $source = $agent === 'claude-code' ? 'claude' : ($agent === 'codex-cli' ? 'codex' : 'screen');
        $decoded = self::decodeCursor($cursor, $source, $binding);
        if ($decoded === false) {
            return self::changedResult($binding, 'The chat history changed. Refresh the chat before reading it.');
        }

        if ($source === 'claude') {
            $file = ($this->claudePathResolver)($binding);
            if (!is_string($file) || $file === '') {
                return self::unavailableResult($binding, 'Claude history is not available because its file path is unsafe or missing.');
            }
            return $this->readClaude($binding, $file, is_array($decoded) ? $decoded : null);
        }

        if ($source === 'codex') {
            return $this->readCodex($binding, is_array($decoded) ? $decoded : null);
        }

        return $this->readScreen($binding, is_array($decoded) ? $decoded : null);
    }

    /** @return array<string,mixed> */
    private function readClaude(array $binding, string $file, ?array $cursor): array
    {
        if (is_link($file) || ($resolvedFile = realpath($file)) === false || $resolvedFile !== $file) {
            return self::unavailableResult($binding, 'Claude history is not available because its file path changed.');
        }
        $handle = @fopen($resolvedFile, 'rb');
        if (!is_resource($handle)) return self::unavailableResult($binding, 'Claude history is not available for this workspace.');
        try {
            $stat = @fstat($handle);
            if (!is_array($stat)) return self::unavailableResult($binding, 'Claude history is not available for this workspace.');
            $signature = (string)($stat['dev'] ?? '') . ':' . (string)($stat['ino'] ?? '');
            $position = is_array($cursor) ? ($cursor['position'] ?? 0) : 0;
            if (!is_int($position) || $position < 0
                || (is_array($cursor) && (string)($cursor['signature'] ?? '') !== $signature)
                || $position > (int)($stat['size'] ?? 0)) {
                return self::changedResult($binding, 'The chat history changed. Refresh the chat before reading it.');
            }
            if (@fseek($handle, $position) !== 0) {
                return self::unavailableResult($binding, 'Claude history is not available for this workspace.');
            }

            /** @var list<array<string,mixed>> $messages */
            $messages = [];
            $pageBytes = 0;
            $readBytes = 0;
            $rows = 0;
            $skippingLongRow = is_array($cursor) && ($cursor['skippingLongRow'] ?? false) === true;
            if (is_array($cursor) && array_key_exists('skippingLongRow', $cursor)
                && !is_bool($cursor['skippingLongRow'])) {
                return self::changedResult($binding, 'The chat history changed. Refresh the chat before reading it.');
            }
            while (count($messages) < $this->pageLimit && $readBytes < self::MAX_CLAUDE_READ_BYTES && $rows < self::MAX_CLAUDE_ROWS) {
                $lineStart = ftell($handle);
                if (!is_int($lineStart)) break;

                if ($skippingLongRow) {
                    $complete = false;
                    while ($readBytes < self::MAX_CLAUDE_READ_BYTES) {
                        $remaining = self::MAX_CLAUDE_READ_BYTES - $readBytes;
                        $tail = fgets($handle, min(65536, $remaining + 1));
                        if ($tail === false) break;
                        $readBytes += strlen($tail);
                        if (str_ends_with($tail, "\n")) {
                            $complete = true;
                            break;
                        }
                    }
                    if (!$complete) break;
                    $skippingLongRow = false;
                    $rows++;
                    continue;
                }

                $remaining = self::MAX_CLAUDE_READ_BYTES - $readBytes;
                if ($remaining < self::MAX_CLAUDE_ROW_BYTES + 1) break;
                $line = fgets($handle, min(self::MAX_CLAUDE_ROW_BYTES + 2, $remaining + 1));
                if ($line === false) break;
                $lineBytes = strlen($line);
                $readBytes += $lineBytes;
                $complete = str_ends_with($line, "\n");
                $tooLong = $lineBytes > self::MAX_CLAUDE_ROW_BYTES;

                if ($tooLong) {
                    $noticeBytes = strlen(self::CLAUDE_LONG_ROW_NOTICE);
                    $messages[] = [
                        'id' => 'claude-skipped-' . $lineStart,
                        'role' => 'system',
                        'format' => 'text',
                        'text' => self::CLAUDE_LONG_ROW_NOTICE,
                        'timestamp' => null,
                    ];
                    $pageBytes += $noticeBytes;
                    if (!$complete) {
                        while ($readBytes < self::MAX_CLAUDE_READ_BYTES) {
                            $remaining = self::MAX_CLAUDE_READ_BYTES - $readBytes;
                            $tail = fgets($handle, min(65536, $remaining + 1));
                            if ($tail === false) break;
                            $readBytes += strlen($tail);
                            if (str_ends_with($tail, "\n")) {
                                $complete = true;
                                break;
                            }
                        }
                    }
                    if (!$complete) {
                        $skippingLongRow = true;
                        break;
                    }
                    $rows++;
                    break;
                }

                if (!$complete) {
                    // Keep the cursor before a partial final row. A later poll can read it after append completes the row.
                    @fseek($handle, $lineStart);
                    break;
                }
                $rows++;

                $row = json_decode(rtrim($line, "\r\n"), true);
                if (!is_array($row)) continue;
                $message = self::claudeMessage($row, $lineStart);
                if ($message === null) continue;
                $size = strlen($message['text']);
                if ($messages !== [] && $pageBytes + $size > self::MAX_PAGE_BYTES - strlen(self::CLAUDE_LONG_ROW_NOTICE)) {
                    @fseek($handle, $lineStart);
                    break;
                }
                $messages[] = $message;
                $pageBytes += $size;
            }
            $nextPosition = ftell($handle);
            if (!is_int($nextPosition)) $nextPosition = $position;
            $nextCursor = [
                'position' => $nextPosition,
                'signature' => $signature,
            ];
            if ($skippingLongRow) $nextCursor['skippingLongRow'] = true;
            return self::historyResult($binding, 'history', $messages, self::encodeCursor('claude', $binding, $nextCursor));
        } finally {
            fclose($handle);
        }
    }

    /** @return array<string,mixed> */
    private function readCodex(array $binding, ?array $cursor): array
    {
        $threadId = (string)($binding['conversationId'] ?? '');
        $workspaceId = (string)($binding['workspaceId'] ?? '');
        $workspacePath = (string)($binding['workspacePath'] ?? '');
        $nativeCursor = is_array($cursor) ? ($cursor['position'] ?? null) : null;
        $result = ($this->codexReader)($workspaceId, $threadId, $workspacePath, $nativeCursor, $this->pageLimit);
        if (($result['status'] ?? '') === 'refused') {
            return self::changedResult($binding, 'The saved conversation does not match this workspace. Refresh the chat before reading it.');
        }
        if (($result['status'] ?? '') !== 'ok' || !is_array($result['items'] ?? null)) {
            return self::unavailableResult($binding, 'Codex history is not available from the running workspace.');
        }
        if (!is_string($result['threadId'] ?? null) || (string)$result['threadId'] !== $threadId) {
            return self::changedResult($binding, 'The saved conversation does not match this workspace. Refresh the chat before reading it.');
        }
        $actualPath = (string)($result['workspacePath'] ?? $result['cwd'] ?? '');
        if ($actualPath === '' || self::normalisePath($actualPath) !== self::normalisePath($workspacePath)) {
            return self::changedResult($binding, 'The saved conversation does not match this workspace. Refresh the chat before reading it.');
        }

        $messages = [];
        $pageBytes = 0;
        $lastItemId = '';
        $lastTurnId = '';
        $stoppedForPageBytes = false;
        foreach ($result['items'] as $entry) {
            if (count($messages) >= $this->pageLimit) break;
            if (!is_array($entry)) continue;
            $item = is_array($entry['item'] ?? null) ? $entry['item'] : $entry;
            $id = is_string($item['id'] ?? null) ? (string)$item['id'] : '';
            $turnId = is_string($entry['turnId'] ?? null) ? (string)$entry['turnId']
                : (is_string($item['turnId'] ?? null) ? (string)$item['turnId'] : '');
            $message = self::codexMessage($item);
            if ($message !== null && $pageBytes + strlen($message['text']) > self::MAX_PAGE_BYTES) {
                $stoppedForPageBytes = true;
                break;
            }
            if ($id !== '') {
                $lastItemId = $id;
                $lastTurnId = $turnId;
            }
            if ($message === null) continue;
            $messages[] = $message;
            $pageBytes += strlen($message['text']);
        }

        $nextNativeCursor = $stoppedForPageBytes ? null : ($result['nextCursor'] ?? null);
        if ($nextNativeCursor !== null && !is_string($nextNativeCursor)) {
            return self::unavailableResult($binding, 'Codex history is not available from the running workspace.');
        }
        if ($nextNativeCursor === null && $lastItemId !== '' && $lastTurnId !== '') {
            $nextNativeCursor = ['type' => 'item', 'itemId' => $lastItemId, 'turnId' => $lastTurnId];
        } elseif ($nextNativeCursor === null && $lastItemId !== '') {
            return self::unavailableResult($binding, 'Codex history does not provide a safe page cursor.');
        }
        if ($nextNativeCursor === null && $stoppedForPageBytes && $nativeCursor !== null) {
            $nextNativeCursor = $nativeCursor;
        }
        if ($nextNativeCursor === null && is_array($cursor)) {
            $nextNativeCursor = $nativeCursor;
        }
        return self::historyResult($binding, 'history', $messages, self::encodeCursor('codex', $binding, [
            'position' => $nextNativeCursor,
        ]));
    }

    /** @return array<string,mixed> */
    private function readScreen(array $binding, ?array $cursor): array
    {
        $result = ($this->screenReader)((string)($binding['workspaceId'] ?? ''));
        if (!is_array($result) || !is_string($result['text'] ?? null) || isset($result['error'])) {
            return self::unavailableResult($binding, 'The current terminal screen is not available.');
        }
        $text = self::limitText($result['text']);
        $hash = hash('sha256', $text);
        $sameScreen = is_array($cursor) && is_string($cursor['position'] ?? null)
            && hash_equals((string)$cursor['position'], $hash);
        $messages = $sameScreen || $text === '' ? [] : [[
            'id' => 'screen-' . $hash,
            'role' => 'screen',
            'format' => 'text',
            'text' => $text,
            'timestamp' => null,
        ]];
        return self::historyResult($binding, 'screen', $messages, self::encodeCursor('screen', $binding, [
            'position' => $hash,
        ]), 'Current terminal screen');
    }

    /** Find only the transcript named by the binding and the selected workspace folder. */
    private static function claudeTranscriptPath(array $binding): ?string
    {
        $conversationId = (string)($binding['conversationId'] ?? '');
        $workspacePath = (string)($binding['workspacePath'] ?? '');
        if (preg_match('/^[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}$/D', $conversationId) !== 1
            || $workspacePath === '') return null;
        try {
            [$home, $folders] = ConversationListService::context($workspacePath);
            $home = rtrim($home, '/') ?: '/';
            if (is_link($home) || ($homeReal = realpath($home)) === false) return null;
            $claudeRoot = rtrim($homeReal, '/') . '/.claude';
            $projectStore = $claudeRoot . '/projects';
            if (is_link($claudeRoot) || is_link($projectStore)) return null;
            $claudeReal = realpath($claudeRoot);
            $projectStoreReal = realpath($projectStore);
            if ($claudeReal === false || $projectStoreReal === false
                || !is_dir($claudeReal) || !is_dir($projectStoreReal)
                || !self::pathIsWithin($claudeReal, $homeReal)
                || !self::pathIsWithin($projectStoreReal, $claudeReal)) {
                return null;
            }
            foreach ($folders as $folder) {
                foreach (ClaudeSessionNameResolver::projectKeys((string)$folder) as $key) {
                    if (preg_match('/^[A-Za-z0-9-]+$/D', $key) !== 1) continue;
                    $directory = $projectStoreReal . '/' . $key;
                    if (is_link($directory)) continue;
                    $candidate = $directory . '/' . $conversationId . '.jsonl';
                    if (is_link($candidate)) continue;
                    if (!is_dir($directory) || !is_file($candidate)) continue;
                    $directoryReal = realpath($directory);
                    $candidateReal = realpath($candidate);
                    if ($directoryReal === false || $candidateReal === false
                        || !self::pathIsWithin($directoryReal, $projectStoreReal)
                        || !self::pathIsWithin($candidateReal, $directoryReal)) {
                        continue;
                    }
                    return $candidateReal;
                }
            }
        } catch (\Throwable) {
            return null;
        }
        return null;
    }

    private static function pathIsWithin(string $path, string $directory): bool
    {
        $path = rtrim(str_replace('\\', '/', $path), '/');
        $directory = rtrim(str_replace('\\', '/', $directory), '/');
        return $path === $directory || str_starts_with($path, $directory . '/');
    }

    /** Convert one Claude user or assistant row to plain text. */
    private static function claudeMessage(array $row, int $offset): ?array
    {
        $role = (string)($row['type'] ?? '');
        if (!in_array($role, ['user', 'assistant'], true)) return null;
        $message = is_array($row['message'] ?? null) ? $row['message'] : [];
        $text = self::textContent($message['content'] ?? null);
        if ($text === '') return null;
        return [
            'id' => is_string($row['uuid'] ?? null) && $row['uuid'] !== '' ? (string)$row['uuid'] : 'claude-' . $offset,
            'role' => $role,
            'format' => 'text',
            'text' => self::limitText($text),
            'timestamp' => is_string($row['timestamp'] ?? null) ? substr((string)$row['timestamp'], 0, 64) : null,
        ];
    }

    /** Convert only Codex user and assistant message items. Tool and reasoning items stay out of chat text. */
    private static function codexMessage(array $item): ?array
    {
        $type = (string)($item['type'] ?? '');
        if ($type === 'userMessage') {
            $role = 'user';
            $text = self::textContent($item['content'] ?? null);
        } elseif ($type === 'agentMessage') {
            $role = 'assistant';
            $text = is_string($item['text'] ?? null) ? (string)$item['text'] : self::textContent($item['content'] ?? null);
        } else {
            return null;
        }
        $id = is_string($item['id'] ?? null) ? (string)$item['id'] : '';
        if ($id === '' || $text === '') return null;
        return [
            'id' => $id,
            'role' => $role,
            'format' => 'text',
            'text' => self::limitText($text),
            'timestamp' => is_int($item['startedAtMs'] ?? null) ? $item['startedAtMs'] : null,
        ];
    }

    /** Keep only plain text blocks. */
    private static function textContent($content): string
    {
        if (is_string($content)) return trim($content);
        if (!is_array($content)) return '';
        $parts = [];
        foreach ($content as $part) {
            if (is_string($part)) {
                $parts[] = $part;
            } elseif (is_array($part) && ($part['type'] ?? '') === 'text' && is_string($part['text'] ?? null)) {
                $parts[] = (string)$part['text'];
            }
        }
        return trim(implode("\n", $parts));
    }

    /** Read the exact bound thread through its already-running workspace app-server. */
    private static function readCodexPage(string $workspaceId, string $threadId, string $workspacePath, $cursor, int $limit): array
    {
        if ($workspaceId === '' || $threadId === '' || $workspacePath === ''
            || !CodexRemoteRouter::allowed('thread/read', 'client_request')
            || !CodexRemoteRouter::allowed('thread/items/list', 'client_request')) {
            return ['status' => 'unavailable'];
        }
        $status = CodexRemoteProcess::workspaceStatus($workspaceId);
        if (empty($status['running']) || empty($status['available'])) return ['status' => 'unavailable'];
        $record = CodexRemoteProcess::readWorkspaceRecord($workspaceId);
        if ($record === null || !CodexRemoteProcess::workspaceRecordMatches($record)) return ['status' => 'unavailable'];
        $expectedCwd = CodexRemoteService::canonicalWorkspaceCwd($workspacePath);
        $recordCwd = CodexRemoteService::canonicalWorkspaceCwd((string)($record['cwd'] ?? ''));
        if ($expectedCwd === '' || $recordCwd === '' || $expectedCwd !== $recordCwd) return ['status' => 'refused'];

        try {
            $socket = CodexRemoteProcess::workspaceSocket($workspaceId);
        } catch (\Throwable) {
            return ['status' => 'unavailable'];
        }
        if (!CodexRemoteProcess::isWorkspaceSocketEndpoint($socket)) return ['status' => 'unavailable'];
        $errno = 0;
        $error = '';
        $client = @stream_socket_client('unix://' . $socket, $errno, $error, 0.5, STREAM_CLIENT_CONNECT);
        if (!is_resource($client)) return ['status' => 'unavailable'];

        $deadline = microtime(true) + 4.0;
        try {
            stream_set_blocking($client, false);
            $key = base64_encode(random_bytes(16));
            if (!self::writeSocketBytes($client, CodexRemoteRouter::websocketUpgradeRequest($key), $deadline)) return ['status' => 'unavailable'];
            $buffer = '';
            while (!str_contains($buffer, "\r\n\r\n")) {
                if (microtime(true) >= $deadline || strlen($buffer) > 16384) return ['status' => 'unavailable'];
                $chunk = @fread($client, 4096);
                if (is_string($chunk) && $chunk !== '') $buffer .= $chunk;
                else usleep(20000);
            }
            $split = strpos($buffer, "\r\n\r\n") + 4;
            $headers = substr($buffer, 0, $split);
            $buffer = substr($buffer, $split);
            if (!CodexRemoteRouter::websocketUpgradeAccepted($headers, $key)) return ['status' => 'unavailable'];

            $fragment = '';
            $fragmentOpcode = 0;
            $nextId = 1;
            $rpc = static function (string $method, array $params) use (
                $client, &$buffer, &$fragment, &$fragmentOpcode, &$nextId, $deadline
            ): array {
                $requestId = 'aicli-chat-' . $nextId++;
                $json = json_encode([
                    'jsonrpc' => '2.0',
                    'id' => $requestId,
                    'method' => $method,
                    'params' => $params,
                ], JSON_UNESCAPED_SLASHES);
                if (!is_string($json) || !self::writeSocketBytes(
                    $client,
                    CodexRemoteRouter::websocketClientFrame($json, 1),
                    $deadline
                )) return ['ok' => false];
                while (microtime(true) < $deadline) {
                    $frames = CodexRemoteRouter::decodeWebSocketServerFrames($buffer, $fragment, $fragmentOpcode, 1048576);
                    if ($frames === null) return ['ok' => false];
                    foreach ($frames as $frame) {
                        $decoded = json_decode((string)($frame['payload'] ?? ''), true);
                        if (!is_array($decoded) || ($decoded['id'] ?? null) !== $requestId) continue;
                        if (isset($decoded['error']) && is_array($decoded['error'])) {
                            return ['ok' => false, 'error' => $decoded['error']];
                        }
                        return is_array($decoded['result'] ?? null)
                            ? ['ok' => true, 'result' => $decoded['result']]
                            : ['ok' => false];
                    }
                    $chunk = @fread($client, 65536);
                    if (is_string($chunk) && $chunk !== '') $buffer .= $chunk;
                    else usleep(20000);
                }
                return ['ok' => false];
            };

            $initialized = $rpc('initialize', [
                'clientInfo' => ['name' => 'aicli-web-chat', 'title' => 'Web chat', 'version' => '1'],
                'capabilities' => ['experimentalApi' => true],
            ]);
            if (empty($initialized['ok'])) return ['status' => 'unavailable'];
            if (!self::writeSocketBytes($client,
                CodexRemoteRouter::websocketClientFrame('{"jsonrpc":"2.0","method":"initialized"}', 1), $deadline)) {
                return ['status' => 'unavailable'];
            }

            $threadRead = $rpc('thread/read', ['threadId' => $threadId, 'includeTurns' => false]);
            if (empty($threadRead['ok'])) return ['status' => 'unavailable'];
            $thread = is_array($threadRead['result']['thread'] ?? null) ? $threadRead['result']['thread'] : [];
            $actualThreadId = (string)($thread['id'] ?? '');
            $actualCwd = CodexRemoteService::canonicalWorkspaceCwd((string)($thread['cwd'] ?? ''));
            if ($actualThreadId !== $threadId || $actualCwd === '' || $actualCwd !== $expectedCwd) {
                return ['status' => 'refused'];
            }

            $params = [
                'threadId' => $threadId,
                'limit' => max(1, min(self::MAX_MESSAGES, $limit)),
                'sortDirection' => 'asc',
            ];
            if (is_array($cursor)) {
                if (($cursor['type'] ?? '') !== 'item'
                    || !is_string($cursor['itemId'] ?? null) || $cursor['itemId'] === ''
                    || !is_string($cursor['turnId'] ?? null) || $cursor['turnId'] === '') {
                    return ['status' => 'unavailable'];
                }
                $params['turnId'] = $cursor['turnId'];
                $params['cursor'] = ['type' => 'item', 'itemId' => $cursor['itemId']];
            } elseif ($cursor !== null) {
                $params['cursor'] = $cursor;
            }
            $itemsRead = $rpc('thread/items/list', $params);
            if (empty($itemsRead['ok'])) return ['status' => 'unavailable'];
            $page = $itemsRead['result'];
            return [
                'status' => 'ok',
                'threadId' => $threadId,
                'cwd' => $workspacePath,
                'items' => is_array($page['data'] ?? null) ? $page['data'] : [],
                'nextCursor' => $page['nextCursor'] ?? null,
            ];
        } catch (\Throwable) {
            return ['status' => 'unavailable'];
        } finally {
            @fclose($client);
        }
    }

    private static function writeSocketBytes($client, string $bytes, float $deadline): bool
    {
        $offset = 0;
        $length = strlen($bytes);
        while ($offset < $length && microtime(true) < $deadline) {
            $written = @fwrite($client, substr($bytes, $offset));
            if ($written === false) return false;
            if ($written === 0) {
                usleep(20000);
                continue;
            }
            $offset += $written;
        }
        return $offset === $length;
    }

    /** @return array<string,mixed>|false|null (null: no cursor, read from the start) */
    private static function decodeCursor(?string $cursor, string $source, array $binding)
    {
        if ($cursor === null || $cursor === '') return null;
        if (strlen($cursor) > self::MAX_CURSOR_BYTES) return false;
        $encoded = strtr($cursor, '-_', '+/');
        $decoded = base64_decode($encoded, true);
        if (!is_string($decoded)) return false;
        $value = json_decode($decoded, true);
        if (!is_array($value) || ($value['v'] ?? null) !== 1
            || (string)($value['workspaceId'] ?? '') !== (string)($binding['workspaceId'] ?? '')
            || (string)($value['agent'] ?? '') !== (string)($binding['agent'] ?? '')
            || (string)($value['source'] ?? '') !== $source
            || (string)($value['conversationId'] ?? '') !== (string)($binding['conversationId'] ?? '')
            || ($value['bindingRevision'] ?? null) !== ($binding['bindingRevision'] ?? null)
            || ($value['runtimeEpoch'] ?? null) !== ($binding['runtimeEpoch'] ?? null)
            || !array_key_exists('position', $value)) return false;
        if ($source === 'codex') {
            $position = $value['position'];
            if ($position !== null && !is_string($position) && !is_array($position)) return false;
            if (is_string($position) && strlen($position) > 1500) return false;
            if (is_array($position) && (($position['type'] ?? '') !== 'item'
                || !is_string($position['itemId'] ?? null) || $position['itemId'] === ''
                || !is_string($position['turnId'] ?? null) || $position['turnId'] === '')) return false;
        }
        return $value;
    }

    private static function encodeCursor(string $source, array $binding, array $position): ?string
    {
        $payload = [
            'v' => 1,
            'workspaceId' => (string)($binding['workspaceId'] ?? ''),
            'agent' => (string)($binding['agent'] ?? ''),
            'source' => $source,
            'conversationId' => (string)($binding['conversationId'] ?? ''),
            'bindingRevision' => $binding['bindingRevision'] ?? null,
            'runtimeEpoch' => $binding['runtimeEpoch'] ?? null,
        ] + $position;
        try {
            $json = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return null;
        }
        $cursor = rtrim(strtr(base64_encode($json), '+/', '-_'), '=');
        return strlen($cursor) <= self::MAX_CURSOR_BYTES ? $cursor : null;
    }

    /** @return array<string,mixed> */
    private static function historyResult(array $binding, string $source, array $messages, ?string $cursor, ?string $label = null): array
    {
        return [
            'status' => $cursor === null ? 'unavailable' : 'ok',
            'messages' => $cursor === null ? [] : $messages,
            'nextCursor' => $cursor,
            'source' => $source,
            'displayLabel' => $label,
        ] + self::bindingFields($binding);
    }

    /** @return array<string,mixed> */
    private static function emptyResult(array $binding, string $status, bool $refreshRequired): array
    {
        return [
            'status' => $status,
            'messages' => [],
            'nextCursor' => null,
            'refreshRequired' => $refreshRequired,
        ] + self::bindingFields($binding);
    }

    /** @return array<string,mixed> */
    private static function changedResult(array $binding, string $reason): array
    {
        $binding['state'] = 'changed';
        $binding['reason'] = $reason;
        return self::emptyResult($binding, 'refused', true);
    }

    /** @return array<string,mixed> */
    private static function unavailableResult(array $binding, string $reason): array
    {
        $binding['reason'] = $reason;
        return [
            'status' => 'unavailable',
            'messages' => [],
            'nextCursor' => null,
            'refreshRequired' => false,
        ] + self::bindingFields($binding);
    }

    /** @return array<string,mixed> */
    private static function bindingFields(array $binding): array
    {
        return [
            'workspaceId' => (string)($binding['workspaceId'] ?? ''),
            'conversationId' => $binding['conversationId'] ?? null,
            'bindingRevision' => $binding['bindingRevision'] ?? null,
            'runtimeEpoch' => $binding['runtimeEpoch'] ?? null,
            'state' => (string)($binding['state'] ?? 'changed'),
            'reason' => (string)($binding['reason'] ?? ''),
            'refreshRequired' => false,
        ];
    }

    private static function normalisePath(string $path): string
    {
        $path = str_replace('\\', '/', $path);
        $path = rtrim($path, '/');
        return $path === '' ? '/' : $path;
    }

    private static function limitText(string $text): string
    {
        $text = str_replace("\0", '', $text);
        if (strlen($text) <= self::MAX_MESSAGE_BYTES) return $text;
        $text = substr($text, 0, self::MAX_MESSAGE_BYTES);
        while ($text !== '' && preg_match('//u', $text) !== 1) $text = substr($text, 0, -1);
        return $text;
    }
}
