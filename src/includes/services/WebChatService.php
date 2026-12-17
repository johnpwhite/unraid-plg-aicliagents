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
    /** The first read of a transcript reads only its last part (#1386); it fits in one read. */
    private const CLAUDE_TAIL_BYTES = 786432;
    private const CLAUDE_LONG_ROW_NOTICE = 'A very long message was skipped.';
    private const MAX_OPENCODE2_ROWS = 5000;
    private const OPENCODE2_ERROR_NOTICE = 'The agent reply ended with an error. Open the terminal to see it.';

    private WorkspaceBindingService $bindings;
    /** @var Closure(array<string,mixed>):(?string) */
    private Closure $claudePathResolver;
    /** @var Closure(string,string,string,mixed,int):array<string,mixed> */
    private Closure $codexReader;
    /** @var Closure(string):array<string,mixed> */
    private Closure $screenReader;
    /** @var Closure(array<string,mixed>):(?string) */
    private Closure $opencode2DbResolver;
    private int $pageLimit;

    /** The callbacks keep tests on fixture files and away from live workspace state. */
    public function __construct(
        ?WorkspaceBindingService $bindings = null,
        ?callable $claudePathResolver = null,
        ?callable $codexReader = null,
        ?callable $screenReader = null,
        int $pageLimit = self::MAX_MESSAGES,
        ?callable $opencode2DbResolver = null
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
        $this->opencode2DbResolver = $opencode2DbResolver !== null
            ? Closure::fromCallable($opencode2DbResolver)
            : static fn(array $binding): ?string => self::opencode2DatabasePath($binding);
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
        $source = $agent === 'claude-code' ? 'claude' : ($agent === 'codex-cli' ? 'codex' : ($agent === 'opencode2' ? 'opencode2' : 'screen'));
        $decoded = self::decodeCursor($cursor, $source, $binding);
        if ($decoded === false) {
            return self::changedResult($binding, 'The chat history changed. Refresh the chat before reading it.');
        }

        if ($source === 'claude') {
            $file = ($this->claudePathResolver)($binding);
            if (!is_string($file) || $file === '') {
                return self::unavailableResult($binding, 'Claude history is not available because its file path is unsafe or missing.');
            }
            if (!is_array($decoded)) return $this->readClaudeNewest($binding, $file);
            return $this->readClaude($binding, $file, $decoded);
        }

        if ($source === 'opencode2') {
            return $this->readOpencode2($binding, is_array($decoded) ? $decoded : null);
        }

        if ($source === 'codex') {
            return $this->readCodex($binding, is_array($decoded) ? $decoded : null);
        }

        return $this->readScreen($binding, is_array($decoded) ? $decoded : null);
    }

    /** @return array<string,mixed> */
    /**
     * The byte position of the first whole row in the last CLAUDE_TAIL_BYTES of a transcript, or null when the file
     * cannot be read. A position at the end of the file means the last part has no whole row.
     *
     * @param resource $handle
     */
    private static function claudeTailStart($handle, int $size): ?int
    {
        $start = $size - self::CLAUDE_TAIL_BYTES;
        if (@fseek($handle, $start - 1) !== 0) return null;
        // Read on to the end of the row that the start falls in (the byte before the start is checked, so a start
        // that is already at a row start is kept).
        while (true) {
            $part = fgets($handle, 65536);
            if ($part === false) return $size;
            if (str_ends_with($part, "\n")) break;
        }
        $position = ftell($handle);
        return is_int($position) ? $position : null;
    }

    /**
     * The first read of a Claude transcript (#1386): read forward from the last part of the file to its end, and
     * return only the newest page (at most pageLimit messages and MAX_PAGE_BYTES of text) with the cursor at the end.
     */
    private function readClaudeNewest(array $binding, string $file): array
    {
        $result = $this->readClaude($binding, $file, null);
        $messages = $result['messages'] ?? [];
        for ($round = 0; $round < 64 && ($result['status'] ?? '') === 'ok' && is_string($result['nextCursor'] ?? null); $round++) {
            $decoded = self::decodeCursor($result['nextCursor'], 'claude', $binding);
            if (!is_array($decoded)) break;
            $next = $this->readClaude($binding, $file, $decoded);
            if (($next['status'] ?? '') !== 'ok') break;
            $result = $next;
            if (($next['messages'] ?? []) === []) break;
            $messages = array_merge($messages, $next['messages']);
            if (count($messages) > $this->pageLimit) $messages = array_slice($messages, -$this->pageLimit);
        }
        if (($result['status'] ?? '') !== 'ok') return $result;
        $bytes = 0;
        $kept = [];
        foreach (array_reverse($messages) as $message) {
            $bytes += strlen((string)($message['text'] ?? ''));
            if ($bytes > self::MAX_PAGE_BYTES && $kept !== []) break;
            array_unshift($kept, $message);
        }
        $result['messages'] = $kept;
        return $result;
    }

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
            $size = (int)($stat['size'] ?? 0);
            if (!is_array($cursor) && $size > self::CLAUDE_TAIL_BYTES) {
                // #1386: the first read starts at the first whole row of the last part of the transcript, so a long
                // conversation opens at its newest messages. Later reads go forward from the cursor as before.
                $position = self::claudeTailStart($handle, $size);
                if ($position === null) return self::unavailableResult($binding, 'Claude history is not available for this workspace.');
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
        if ($stoppedForPageBytes) {
            // The page was cut: go on after the last item returned (an item anchor in its turn).
            if ($lastItemId !== '' && $lastTurnId !== '') {
                $nextNativeCursor = ['type' => 'item', 'itemId' => $lastItemId, 'turnId' => $lastTurnId];
            } elseif ($lastItemId !== '') {
                return self::unavailableResult($binding, 'Codex history does not provide a safe page cursor.');
            } else {
                $nextNativeCursor = $nativeCursor;
            }
        } elseif ($nextNativeCursor === null) {
            // #1387: at the end of the items, never scope the next read to one turn (a turn anchor reads only that
            // turn). Read the same opaque cursor again, or the newest items when there is none; the page merge drops
            // the items that it has already.
            $nextNativeCursor = is_string($nativeCursor) ? $nativeCursor : null;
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

    /** The OpenCode 2 database of the workspace's plugin home, or null when it is missing or a path part is a symlink. */
    private static function opencode2DatabasePath(array $binding): ?string
    {
        $workspacePath = (string)($binding['workspacePath'] ?? '');
        if ($workspacePath === '') return null;
        try {
            [$home] = ConversationListService::context($workspacePath);
        } catch (\Throwable) {
            return null;
        }
        $home = rtrim((string)$home, '/');
        if ($home === '' || is_link($home) || ($homeReal = realpath($home)) === false) return null;
        $path = rtrim($homeReal, '/');
        foreach (['.local', 'share', 'opencode2-xdg', 'data', 'opencode', 'opencode.db'] as $part) {
            $path .= '/' . $part;
            if (is_link($path)) return null;
        }
        if (!is_file($path) || ($real = realpath($path)) === false || !self::pathIsWithin($real, $homeReal)) return null;
        return $real;
    }

    /**
     * Read the bound OpenCode 2 session from its own database, read-only (WEB_CHAT_VIEW.md "OpenCode 2 history").
     * The cursor is the seq of the last message read. A reply that is still being written stops the page.
     *
     * @return array<string,mixed>
     */
    private function readOpencode2(array $binding, ?array $cursor): array
    {
        $unavailable = 'OpenCode 2 history is not available for this workspace.';
        $sessionId = (string)($binding['conversationId'] ?? '');
        $db = ($this->opencode2DbResolver)($binding);
        if (!is_string($db) || $db === '' || $sessionId === '' || !class_exists('SQLite3')) {
            return self::unavailableResult($binding, $unavailable);
        }
        $after = is_array($cursor) ? ($cursor['position'] ?? 0) : 0;
        if (!is_int($after) || $after < 0) {
            return self::changedResult($binding, 'The chat history changed. Refresh the chat before reading it.');
        }
        try {
            $handle = new \SQLite3($db, SQLITE3_OPEN_READONLY);
        } catch (\Throwable) {
            return self::unavailableResult($binding, $unavailable);
        }
        try {
            $handle->busyTimeout(500);
            $session = @$handle->prepare('SELECT directory, parent_id FROM session_v2 WHERE id = :id LIMIT 1');
            if ($session === false) return self::unavailableResult($binding, $unavailable);
            $session->bindValue(':id', $sessionId, SQLITE3_TEXT);
            $sessionRows = @$session->execute();
            $sessionRow = $sessionRows === false ? false : $sessionRows->fetchArray(SQLITE3_ASSOC);
            if (!is_array($sessionRow)) return self::unavailableResult($binding, $unavailable);
            $directory = self::normalisePath((string)($sessionRow['directory'] ?? ''));
            $folders = array_map([self::class, 'normalisePath'],
                TerminalService::opencodeFolderForms((string)($binding['workspacePath'] ?? '')));
            $parent = $sessionRow['parent_id'] ?? null;
            if (!in_array($directory, $folders, true) || (is_string($parent) && $parent !== '')) {
                return self::changedResult($binding, 'The saved conversation does not match this workspace. Refresh the chat before reading it.');
            }

            if (!is_array($cursor)) {
                // #1386: the first read starts before the newest messages that have text, so a long conversation opens at its end.
                $tail = @$handle->prepare("SELECT m.seq FROM session_message m WHERE m.session_id = :id AND (m.type = 'user'"
                    . " OR (m.type = 'assistant' AND EXISTS (SELECT 1 FROM session_part p WHERE p.message_id = m.id AND p.type = 'text')))"
                    . " ORDER BY m.seq DESC LIMIT 1 OFFSET :skip");
                if ($tail === false) return self::unavailableResult($binding, $unavailable);
                $tail->bindValue(':id', $sessionId, SQLITE3_TEXT);
                $tail->bindValue(':skip', $this->pageLimit - 1, SQLITE3_INTEGER);
                $tailRows = @$tail->execute();
                $tailRow = $tailRows === false ? false : $tailRows->fetchArray(SQLITE3_NUM);
                $after = is_array($tailRow) && is_int($tailRow[0] ?? null) ? max(0, $tailRow[0] - 1) : 0;
            }

            $rows = @$handle->prepare('SELECT id, type, seq, time_created, data FROM session_message'
                . ' WHERE session_id = :id AND seq > :after ORDER BY seq LIMIT :limit');
            $parts = @$handle->prepare("SELECT data FROM session_part WHERE message_id = :message AND type = 'text' ORDER BY ordinal");
            $later = @$handle->prepare("SELECT 1 FROM session_message WHERE session_id = :id AND seq > :seq AND type = 'user' LIMIT 1");
            if ($rows === false || $parts === false || $later === false) return self::unavailableResult($binding, $unavailable);
            $rows->bindValue(':id', $sessionId, SQLITE3_TEXT);
            $rows->bindValue(':after', $after, SQLITE3_INTEGER);
            $rows->bindValue(':limit', self::MAX_OPENCODE2_ROWS, SQLITE3_INTEGER);
            $result = @$rows->execute();
            if ($result === false) return self::unavailableResult($binding, $unavailable);

            /** @var list<array<string,mixed>> $messages */
            $messages = [];
            $pageBytes = 0;
            $position = $after;
            while (count($messages) < $this->pageLimit && is_array($row = $result->fetchArray(SQLITE3_ASSOC))) {
                $seq = $row['seq'] ?? null;
                if (!is_int($seq)) continue;
                $data = json_decode((string)($row['data'] ?? ''), true);
                if (!is_array($data)) {
                    $position = $seq;
                    continue;
                }
                $type = (string)($row['type'] ?? '');
                $text = '';
                $role = '';
                if ($type === 'user') {
                    $role = 'user';
                    $text = is_string($data['text'] ?? null) ? trim((string)$data['text']) : '';
                } elseif ($type === 'assistant') {
                    $finish = $data['finish'] ?? null;
                    $failed = !empty($data['error']);
                    if ((!is_string($finish) || $finish === '') && !$failed) {
                        // Still being written, unless a later question shows that it was stopped and left.
                        $later->reset();
                        $later->bindValue(':id', $sessionId, SQLITE3_TEXT);
                        $later->bindValue(':seq', $seq, SQLITE3_INTEGER);
                        $laterRows = @$later->execute();
                        if ($laterRows === false || !is_array($laterRows->fetchArray(SQLITE3_NUM))) break;
                    }
                    $role = 'assistant';
                    $parts->reset();
                    $parts->bindValue(':message', (string)($row['id'] ?? ''), SQLITE3_TEXT);
                    $partRows = @$parts->execute();
                    $chunks = [];
                    while ($partRows !== false && is_array($part = $partRows->fetchArray(SQLITE3_ASSOC))) {
                        $partData = json_decode((string)($part['data'] ?? ''), true);
                        if (is_array($partData) && is_string($partData['text'] ?? null) && trim((string)$partData['text']) !== '') {
                            $chunks[] = trim((string)$partData['text']);
                        }
                    }
                    $text = implode("\n", $chunks);
                    if ($text === '' && ($finish === 'error' || $failed)) {
                        $role = 'system';
                        $text = self::OPENCODE2_ERROR_NOTICE;
                    }
                }
                $text = $text === '' ? '' : self::limitText($text);
                if ($text !== '' && $pageBytes + strlen($text) > self::MAX_PAGE_BYTES && $messages !== []) break;
                $position = $seq;
                if ($text === '') continue;
                $messages[] = [
                    'id' => 'opencode2-' . (string)($row['id'] ?? $seq),
                    'role' => $role,
                    'format' => 'text',
                    'text' => $text,
                    'timestamp' => is_int($row['time_created'] ?? null) ? $row['time_created'] : null,
                ];
                $pageBytes += strlen($text);
            }
            return self::historyResult($binding, 'opencode2', $messages, self::encodeCursor('opencode2', $binding, [
                'position' => $position,
            ]));
        } finally {
            $handle->close();
        }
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
    /**
     * The thread/items/list parameters (#1386): the first read of a conversation (no cursor) asks for the newest items
     * first, so the chat opens at the end of a long conversation. Later reads go forward.
     *
     * @return array<string,mixed>
     */
    public static function codexItemsListParams(string $threadId, int $limit, $cursor): array
    {
        return [
            'threadId' => $threadId,
            'limit' => max(1, min(self::MAX_MESSAGES, $limit)),
            'sortDirection' => $cursor === null ? 'desc' : 'asc',
        ];
    }

    /**
     * One thread/items/list reply as oldest-first items and the cursor to read on with. A newest-first page is turned
     * round, and its backwardsCursor (the cursor to read on in the other direction) continues after its newest item.
     *
     * @param array<string,mixed> $page
     * @return array{items:list<mixed>,nextCursor:mixed}
     */
    public static function codexPageFromList(array $page, bool $newestFirst): array
    {
        $items = is_array($page['data'] ?? null) ? array_values($page['data']) : [];
        if (!$newestFirst) return ['items' => $items, 'nextCursor' => $page['nextCursor'] ?? null];
        $back = $page['backwardsCursor'] ?? null;
        return ['items' => array_reverse($items), 'nextCursor' => is_string($back) && $back !== '' ? $back : null];
    }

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

            $params = self::codexItemsListParams($threadId, $limit, $cursor);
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
            $page = is_array($itemsRead['result'] ?? null) ? $itemsRead['result'] : [];
            return [
                'status' => 'ok',
                'threadId' => $threadId,
                'cwd' => $workspacePath,
            ] + self::codexPageFromList($page, $cursor === null);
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
        if ($source === 'opencode2') {
            $position = $value['position'];
            if ($position !== null && (!is_int($position) || $position < 0)) return false;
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
