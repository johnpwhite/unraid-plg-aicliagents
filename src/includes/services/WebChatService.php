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
    /** A page holds at most this many tool rows; they count against MAX_PAGE_BYTES. */
    private const MAX_TOOL_ROWS = 100;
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
    /** Tool rows from OpenCode 2 `tool` parts: off until the part shape is proven live (ChatToolSummary). */
    private bool $opencode2ToolRows;
    /** @var Closure(string):bool */
    private Closure $acpChecker;
    /** @var Closure(array<string,mixed>,?int,int,int,bool):array<string,mixed> */
    private Closure $acpReader;

    /**
     * The callbacks keep tests on fixture files and away from live workspace state.
     * The last two read the chat engine of W2-8: acpChecker says whether the workspace runs in chat mode (ACP), and
     * acpReader reads its journal page (ChatEngineService::isAcp() and AcpJournal::readPage() when those classes exist).
     */
    public function __construct(
        ?WorkspaceBindingService $bindings = null,
        ?callable $claudePathResolver = null,
        ?callable $codexReader = null,
        ?callable $screenReader = null,
        int $pageLimit = self::MAX_MESSAGES,
        ?callable $opencode2DbResolver = null,
        ?bool $opencode2ToolRows = null,
        ?callable $acpChecker = null,
        ?callable $acpReader = null
    ) {
        $this->opencode2ToolRows = $opencode2ToolRows ?? ChatToolSummary::opencode2ToolShapeVerified();
        $this->acpChecker = $acpChecker !== null
            ? Closure::fromCallable($acpChecker)
            : static fn(string $workspaceId): bool => class_exists(__NAMESPACE__ . '\\ChatEngineService')
                && call_user_func([__NAMESPACE__ . '\\ChatEngineService', 'isAcp'], $workspaceId) === true;
        $this->acpReader = $acpReader !== null
            ? Closure::fromCallable($acpReader)
            : static fn(array $binding, ?int $offset, int $limit, int $maxBytes, bool $older = false): array => class_exists(__NAMESPACE__ . '\\AcpJournal')
                ? (array)call_user_func([__NAMESPACE__ . '\\AcpJournal', 'readPage'], $binding, $offset, $limit, $maxBytes, $older)
                : ['status' => 'unavailable'];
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
        // The synthetic screen id is not a saved conversation: the binding check must not see it (checked below).
        $screenExpected = $expectedConversationId !== null && str_starts_with($expectedConversationId, 'screen:');
        $binding = $this->bindings->read(
            $routeWorkspaceId,
            $requestedWorkspaceId,
            $screenExpected ? null : $expectedConversationId,
            $screenExpected ? null : $expectedBindingRevision,
            $expectedRuntimeEpoch
        );
        if (($binding['status'] ?? '') !== 'ok') {
            return self::emptyResult($binding, 'refused', true);
        }
        $agent = (string)($binding['agent'] ?? '');
        $source = $agent === 'claude-code' ? 'claude' : ($agent === 'codex-cli' ? 'codex' : ($agent === 'opencode2' ? 'opencode2' : 'screen'));
        if (($binding['state'] ?? '') === 'bound'
            && ($expectedConversationId !== ($binding['conversationId'] ?? null)
                || $expectedBindingRevision !== ($binding['bindingRevision'] ?? null)
                || $expectedRuntimeEpoch !== ($binding['runtimeEpoch'] ?? null))) {
            return self::changedResult($binding, 'The chat view is out of date. Refresh it before reading history.');
        }
        if (($binding['state'] ?? '') !== 'bound') {
            // #1395: a screen-source agent shows the current screen at once, before any binding exists.
            if ($source === 'screen' && ($binding['state'] ?? '') === 'not_linked') {
                $screenBinding = $binding;
                $screenBinding['conversationId'] = 'screen:' . (string)($binding['workspaceId'] ?? '');
                $screenBinding['bindingRevision'] = 1;
                $screenBinding['state'] = 'bound';
                $screenBinding['reason'] = '';
                if ($expectedConversationId !== null || $expectedBindingRevision !== null) {
                    if ($expectedConversationId !== $screenBinding['conversationId']
                        || $expectedBindingRevision !== $screenBinding['bindingRevision']
                        || $expectedRuntimeEpoch !== ($screenBinding['runtimeEpoch'] ?? null)) {
                        return self::changedResult($binding, 'The chat view is out of date. Refresh it before reading history.');
                    }
                }
                $decoded = self::decodeCursor($cursor, 'screen', $screenBinding);
                if ($decoded === false) {
                    return self::changedResult($screenBinding, 'The chat history changed. Refresh the chat before reading it.');
                }
                return $this->readScreen($screenBinding, is_array($decoded) ? $decoded : null);
            }
            return self::emptyResult($binding, 'ok', false);
        }

        // W2-8: a workspace in chat mode (ACP) keeps its conversation in the bridge journal, whatever the agent kind.
        if (($this->acpChecker)((string)($binding['workspaceId'] ?? '')) === true) $source = 'acp';

        $decoded = self::decodeCursor($cursor, $source, $binding);
        if ($decoded === false) {
            return self::changedResult($binding, 'The chat history changed. Refresh the chat before reading it.');
        }

        if ($source === 'acp') return $this->readAcp($binding, is_array($decoded) ? $decoded : null);

        if ($source === 'claude') {
            $file = ($this->claudePathResolver)($binding);
            if (!is_string($file) || $file === '') {
                return self::unavailableResult($binding, 'Claude history is not available because its file path is unsafe or missing.');
            }
            if (!is_array($decoded)) return $this->readClaudeNewest($binding, $file);
            if (isset($decoded['before'])) return $this->readClaudeBefore($binding, $file, $decoded);
            $r = $this->readClaude($binding, $file, $decoded);
            unset($r['messagePositions']);
            $tools = self::takeTools($r);
            return self::attachToolData($r, $tools, 'claude');
        }

        if ($source === 'opencode2') {
            if (is_array($decoded) && isset($decoded['before'])) return $this->readOpencode2Before($binding, $decoded);
            return $this->readOpencode2($binding, is_array($decoded) ? $decoded : null);
        }

        if ($source === 'codex') {
            if (is_array($decoded) && isset($decoded['before'])) return $this->readCodex($binding, $decoded);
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
        $positions = $result['messagePositions'] ?? [];
        $tools = self::takeTools($result);
        // The first window may stop at a row boundary before the end of the file; keep reading until the end.
        for ($round = 0; $round < 64 && ($result['status'] ?? '') === 'ok' && is_string($result['nextCursor'] ?? null); $round++) {
            $decoded = self::decodeCursor($result['nextCursor'], 'claude', $binding);
            if (!is_array($decoded) || isset($decoded['before'])) break;
            $next = $this->readClaude($binding, $file, $decoded);
            if (($next['status'] ?? '') !== 'ok') break;
            $result = $next;
            $tools = self::mergeTools($tools, self::takeTools($result));
            $advanced = self::decodeCursor($next['nextCursor'] ?? null, 'claude', $binding);
            // A window of rows that hold no message (only tool steps) still moves the cursor on: read on until it stops.
            $moved = is_array($advanced) && ($advanced['position'] ?? null) !== ($decoded['position'] ?? null);
            if (($next['messages'] ?? []) === [] && !$moved) break;
            $messages = array_merge($messages, $next['messages']);
            $positions = array_merge($positions, $next['messagePositions'] ?? []);
            if (count($messages) > $this->pageLimit) {
                $messages = array_slice($messages, -$this->pageLimit);
                $positions = array_slice($positions, -$this->pageLimit);
            }
        }
        if (($result['status'] ?? '') !== 'ok') {
            unset($result['messagePositions']);
            return $result;
        }
        // Keep the newest messages that fit the page, with the file position of each one.
        $bytes = 0;
        $keptFrom = count($messages);
        for ($i = count($messages) - 1; $i >= 0; $i--) {
            $bytes += strlen((string)($messages[$i]['text'] ?? ''));
            if ($bytes > self::MAX_PAGE_BYTES && $keptFrom < count($messages)) break;
            $keptFrom = $i;
        }
        $kept = array_slice($messages, $keptFrom);
        $firstStart = $positions[$keptFrom] ?? null;
        $result['messages'] = $kept;
        // #U13: give a cursor for loading older messages when the first kept message is not at the file start.
        $beforeCursor = null;
        $decodedEnd = is_string($result['nextCursor'] ?? null) ? self::decodeCursor($result['nextCursor'], 'claude', $binding) : null;
        $signature = is_array($decodedEnd) ? (string)($decodedEnd['signature'] ?? '') : '';
        if (is_int($firstStart) && $firstStart > 0 && $signature !== '') {
            $beforeCursor = self::encodeCursor('claude', $binding, ['before' => $firstStart, 'position' => $firstStart, 'signature' => $signature]);
        }
        $result['beforeCursor'] = $beforeCursor;
        unset($result['messagePositions']);
        // Tool steps older than the first kept message belong to the older page.
        if ($kept !== [] && is_int($firstStart)) $tools = self::toolsFrom($tools, $firstStart);
        return self::attachToolData($result, $tools, 'claude');
    }

    /** Read older Claude messages before a cursor position (U13). */
    private function readClaudeBefore(array $binding, string $file, array $cursor): array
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
            $before = $cursor['before'] ?? null;
            $size = (int)($stat['size'] ?? 0);
            if (!is_int($before) || $before < 0 || $before > $size
                || (string)($cursor['signature'] ?? '') !== $signature) {
                return self::changedResult($binding, 'The chat history changed. Refresh the chat before reading it.');
            }
            if ($before === 0) {
                return self::historyResult($binding, 'history', [], self::encodeCursor('claude', $binding, ['position' => 0, 'signature' => $signature]), null, null);
            }
            $start = 0;
            if ($before > self::CLAUDE_TAIL_BYTES) {
                $start = $before - self::CLAUDE_TAIL_BYTES;
                if (@fseek($handle, max(0, $start - 1)) !== 0) {
                    return self::unavailableResult($binding, 'Claude history is not available for this workspace.');
                }
                // Here $before is above the tail size, so $start is at least 1: skip to the next whole line.
                while (true) {
                    $part = fgets($handle, 65536);
                    if ($part === false) { $start = $before; break; }
                    if (str_ends_with($part, "\n")) break;
                }
                $pos = ftell($handle);
                if (is_int($pos)) $start = min($pos, $before);
            }
            if (@fseek($handle, $start) !== 0) {
                return self::unavailableResult($binding, 'Claude history is not available for this workspace.');
            }
            $messages = [];
            $readBytes = 0;
            $rows = 0;
            $tools = self::emptyTools();
            $lastMessageId = null;
            while (count($messages) < self::MAX_CLAUDE_ROWS && $readBytes < self::MAX_CLAUDE_READ_BYTES) {
                $lineStart = ftell($handle);
                if (!is_int($lineStart) || $lineStart >= $before) break;
                $remaining = self::MAX_CLAUDE_READ_BYTES - $readBytes;
                if ($remaining < self::MAX_CLAUDE_ROW_BYTES + 1) break;
                $line = fgets($handle, min(self::MAX_CLAUDE_ROW_BYTES + 2, $remaining + 1));
                if ($line === false) break;
                $lineBytes = strlen($line);
                $readBytes += $lineBytes;
                $complete = str_ends_with($line, "\n");
                $tooLong = $lineBytes > self::MAX_CLAUDE_ROW_BYTES;
                if ($tooLong) {
                    if (!$complete) {
                        while ($readBytes < self::MAX_CLAUDE_READ_BYTES) {
                            $tail = fgets($handle, min(65536, self::MAX_CLAUDE_READ_BYTES - $readBytes + 1));
                            if ($tail === false) break;
                            $readBytes += strlen($tail);
                            if (str_ends_with($tail, "\n")) { $complete = true; break; }
                        }
                    }
                    if (!$complete) break;
                    $rows++;
                    $messages[] = ['id' => 'claude-skipped-' . $lineStart, 'role' => 'system', 'format' => 'text', 'text' => self::CLAUDE_LONG_ROW_NOTICE, 'timestamp' => null, '_pos' => $lineStart];
                    continue;
                }
                if (!$complete) break;
                $rows++;
                $row = json_decode(rtrim($line, "\r\n"), true);
                if (!is_array($row)) continue;
                $message = self::claudeMessage($row, $lineStart);
                if ($message !== null) {
                    $message['_pos'] = $lineStart;
                    $messages[] = $message;
                    $lastMessageId = (string)$message['id'];
                }
                self::collectClaudeTools($row, $lineStart, (string)($binding['workspacePath'] ?? ''), $lastMessageId, $tools);
            }
            $kept = $messages;
            while (count($kept) > $this->pageLimit) array_shift($kept);
            $bytes = 0;
            $trimmed = [];
            foreach (array_reverse($kept) as $message) {
                $bytes += strlen((string)($message['text'] ?? ''));
                if ($bytes > self::MAX_PAGE_BYTES && $trimmed !== []) break;
                array_unshift($trimmed, $message);
            }
            $kept = $trimmed;
            $firstPos = $start;
            if ($kept !== []) $firstPos = (int)($kept[0]['_pos'] ?? $start);
            $out = [];
            foreach ($kept as $m) { unset($m['_pos']); $out[] = $m; }
            $beforeCursor = $firstPos > 0 ? self::encodeCursor('claude', $binding, ['before' => $firstPos, 'position' => $firstPos, 'signature' => $signature]) : null;
            $nextCursor = self::encodeCursor('claude', $binding, ['position' => $before, 'signature' => $signature]);
            // Tool steps older than the first kept message belong to a page that is still older.
            if ($kept !== []) $tools = self::toolsFrom($tools, $firstPos);
            return self::attachToolData(self::historyResult($binding, 'history', $out, $nextCursor, null, $beforeCursor), $tools, 'claude');
        } finally {
            fclose($handle);
        }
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
            $positions = [];
            $tools = self::emptyTools();
            $lastMessageId = null;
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
                    $positions[] = $lineStart;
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
                if ($message !== null) {
                    $size = strlen($message['text']);
                    if ($messages !== [] && $pageBytes + $size > self::MAX_PAGE_BYTES - strlen(self::CLAUDE_LONG_ROW_NOTICE)) {
                        @fseek($handle, $lineStart);
                        break;
                    }
                    $positions[] = $lineStart;
                    $messages[] = $message;
                    $pageBytes += $size;
                    $lastMessageId = (string)$message['id'];
                }
                // The tool steps of the same row follow its text. A row that is read again is not collected twice.
                self::collectClaudeTools($row, $lineStart, (string)($binding['workspacePath'] ?? ''), $lastMessageId, $tools);
            }
            $nextPosition = ftell($handle);
            if (!is_int($nextPosition)) $nextPosition = $position;
            $nextCursor = [
                'position' => $nextPosition,
                'signature' => $signature,
            ];
            if ($skippingLongRow) $nextCursor['skippingLongRow'] = true;
            $result = self::historyResult($binding, 'history', $messages, self::encodeCursor('claude', $binding, $nextCursor));
            $result['messagePositions'] = $positions;
            $result['_tools'] = $tools;
            return $result;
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
        $readBefore = is_array($cursor) && array_key_exists('before', $cursor);
        $nativeCursor = null;
        if (is_array($cursor)) {
            $nativeCursor = $readBefore ? ['type' => 'before', 'cursor' => $cursor['before']] : ($cursor['position'] ?? null);
        }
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
        $tools = self::emptyTools();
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
            if ($message === null) {
                // Not a message: a tool step or a plan (item type names from the codex app-server schema).
                if (($item['type'] ?? '') === 'plan') {
                    $plan = ChatToolSummary::tasks('codex', ChatToolSummary::codexPlanItems($item));
                    if ($plan !== null) $tools['tasks'] = $plan;
                    continue;
                }
                $tool = ChatToolSummary::codexItem($item, $turnId !== '' ? $turnId : null, $workspacePath);
                if ($tool !== null) {
                    $tool['after'] = $messages !== [] ? (string)$messages[count($messages) - 1]['id'] : null;
                    $tools['rows'][$tool['id']] = $tool;
                }
                continue;
            }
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
        $beforeCursor = null;
        $olderNative = $result['olderCursor'] ?? null;
        if (is_string($olderNative) && $olderNative !== '') {
            $beforeCursor = self::encodeCursor('codex', $binding, ['before' => $olderNative, 'position' => $nextNativeCursor]);
        }
        return self::attachToolData(self::historyResult($binding, 'history', $messages, self::encodeCursor('codex', $binding, [
            'position' => $nextNativeCursor,
        ]), null, $beforeCursor), $tools, 'codex');
    }

    /** @return array<string,mixed> */
    private function readScreen(array $binding, ?array $cursor): array
    {
        $result = ($this->screenReader)((string)($binding['workspaceId'] ?? ''));
        if (!is_array($result) || !is_string($result['text'] ?? null) || isset($result['error'])) {
            $error = is_array($result) && is_string($result['error'] ?? null) ? (string)$result['error'] : '';
            if (($binding['runtimeEpoch'] ?? null) === null || str_contains($error, 'not running')) {
                return self::unavailableResult($binding, 'This workspace is stopped. Start it to see its terminal screen.');
            }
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
    public static function claudeTranscriptPath(array $binding): ?string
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
    public static function opencode2DatabasePath(array $binding): ?string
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

    /** Read older OpenCode 2 messages before a cursor seq (U13). */
    private function readOpencode2Before(array $binding, array $cursor): array
    {
        $unavailable = 'OpenCode 2 history is not available for this workspace.';
        $sessionId = (string)($binding['conversationId'] ?? '');
        $db = ($this->opencode2DbResolver)($binding);
        $before = $cursor['before'] ?? null;
        if (!is_string($db) || $db === '' || $sessionId === '' || !class_exists('SQLite3') || !is_int($before) || $before < 0) {
            if (is_int($before) && $before < 0) {
                return self::changedResult($binding, 'The chat history changed. Refresh the chat before reading it.');
            }
            return self::unavailableResult($binding, $unavailable);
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
            $folders = array_map([self::class, 'normalisePath'], TerminalService::opencodeFolderForms((string)($binding['workspacePath'] ?? '')));
            $parent = $sessionRow['parent_id'] ?? null;
            if (!in_array($directory, $folders, true) || (is_string($parent) && $parent !== '')) {
                return self::changedResult($binding, 'The saved conversation does not match this workspace. Refresh the chat before reading it.');
            }
            $rows = @$handle->prepare('SELECT id, type, seq, time_created, data FROM session_message'
                . ' WHERE session_id = :id AND seq < :before ORDER BY seq DESC LIMIT :limit');
            $parts = @$handle->prepare("SELECT data FROM session_part WHERE message_id = :message AND type = 'text' ORDER BY ordinal");
            if ($rows === false || $parts === false) return self::unavailableResult($binding, $unavailable);
            $toolParts = $this->opencode2ToolStatement($handle);
            $tools = self::emptyTools();
            $rows->bindValue(':id', $sessionId, SQLITE3_TEXT);
            $rows->bindValue(':before', $before, SQLITE3_INTEGER);
            $rows->bindValue(':limit', self::MAX_OPENCODE2_ROWS, SQLITE3_INTEGER);
            $result = @$rows->execute();
            if ($result === false) return self::unavailableResult($binding, $unavailable);
            $messages = [];
            $pageBytes = 0;
            $firstSeq = $before;
            $scanFloor = null;
            $collected = [];
            while (is_array($row = $result->fetchArray(SQLITE3_ASSOC))) {
                $seq = $row['seq'] ?? null;
                if (!is_int($seq)) continue;
                $scanFloor = $seq;
                $data = json_decode((string)($row['data'] ?? ''), true);
                if (!is_array($data)) continue;
                $type = (string)($row['type'] ?? '');
                $text = '';
                $role = '';
                if ($type === 'user') {
                    $role = 'user';
                    $text = is_string($data['text'] ?? null) ? trim((string)$data['text']) : '';
                    if ($text === '' && self::opencode2HasAttachment($handle, (string)($row['id'] ?? ''))) {
                        $text = 'An image was attached (not shown here).';
                    }
                } elseif ($type === 'assistant') {
                    $finish = $data['finish'] ?? null;
                    $failed = !empty($data['error']);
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
                    // Skip in-progress replies in before reads too.
                    if ((!is_string($finish) || $finish === '') && !$failed && $text === '') continue;
                    if ($toolParts !== null) {
                        $this->collectOpencode2Tools($toolParts, (string)($row['id'] ?? ''), $seq, (string)($binding['workspacePath'] ?? ''), $tools);
                    }
                }
                $text = $text === '' ? '' : self::limitText($text);
                if ($text === '') continue;
                if ($collected !== [] && $pageBytes + strlen($text) > self::MAX_PAGE_BYTES) { $scanFloor = null; break; }
                $pageBytes += strlen($text);
                $collected[] = ['id' => 'opencode2-' . (string)($row['id'] ?? $seq), 'role' => $role, 'format' => 'text', 'text' => $text, 'timestamp' => is_int($row['time_created'] ?? null) ? $row['time_created'] : null, '_seq' => $seq];
                $firstSeq = min($firstSeq, $seq);
                if (count($collected) >= $this->pageLimit) break;
            }
            $collected = array_reverse($collected);
            $anchors = [];
            $out = [];
            foreach ($collected as $m) { $anchors[] = ['id' => $m['id'], 'seq' => $m['_seq']]; unset($m['_seq']); $out[] = $m; }
            // Steps of messages that are older than the first kept message belong to a page that is still older.
            if ($collected !== []) $tools = self::toolsFrom($tools, (int)$collected[0]['_seq']);
            $tools = self::anchorToolsBySeq($tools, $anchors);
            // Find if there are older rows before firstSeq.
            $hasOlder = false;
            // A page with no text rows still points on past the rows it read.
            if ($collected === [] && $scanFloor !== null) $firstSeq = $scanFloor;
            if ($out !== [] || $scanFloor !== null) {
                $older = @$handle->prepare("SELECT 1 FROM session_message WHERE session_id = :id AND seq < :seq AND (type = 'user' OR type = 'assistant') LIMIT 1");
                if ($older !== false) {
                    $older->bindValue(':id', $sessionId, SQLITE3_TEXT);
                    $older->bindValue(':seq', $firstSeq, SQLITE3_INTEGER);
                    $olderRows = @$older->execute();
                    $hasOlder = $olderRows !== false && is_array($olderRows->fetchArray(SQLITE3_NUM));
                }
            }
            $beforeCursor = $hasOlder ? self::encodeCursor('opencode2', $binding, ['before' => $firstSeq, 'position' => $firstSeq]) : null;
            $nextCursor = self::encodeCursor('opencode2', $binding, ['position' => $before]);
            return self::attachToolData(self::historyResult($binding, 'opencode2', $out, $nextCursor, null, $beforeCursor), $tools, 'opencode2');
        } finally {
            $handle->close();
        }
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

            $beforeStart = 0;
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
                // The older page ends before the first message of this page, and only when older messages exist.
                if (is_array($tailRow) && is_int($tailRow[0] ?? null) && $tailRow[0] > 1) {
                    $olderQuery = @$handle->prepare("SELECT 1 FROM session_message WHERE session_id = :id AND seq < :seq AND (type = 'user' OR type = 'assistant') LIMIT 1");
                    if ($olderQuery !== false) {
                        $olderQuery->bindValue(':id', $sessionId, SQLITE3_TEXT);
                        $olderQuery->bindValue(':seq', $tailRow[0], SQLITE3_INTEGER);
                        $olderResult = @$olderQuery->execute();
                        if ($olderResult !== false && is_array($olderResult->fetchArray(SQLITE3_NUM))) $beforeStart = $tailRow[0];
                    }
                }
            }

            $rows = @$handle->prepare('SELECT id, type, seq, time_created, data FROM session_message'
                . ' WHERE session_id = :id AND seq > :after ORDER BY seq LIMIT :limit');
            $parts = @$handle->prepare("SELECT data FROM session_part WHERE message_id = :message AND type = 'text' ORDER BY ordinal");
            $later = @$handle->prepare("SELECT 1 FROM session_message WHERE session_id = :id AND seq > :seq AND type = 'user' LIMIT 1");
            if ($rows === false || $parts === false || $later === false) return self::unavailableResult($binding, $unavailable);
            $toolParts = $this->opencode2ToolStatement($handle);
            $tools = self::emptyTools();
            $anchors = [];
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
                    if ($text === '' && self::opencode2HasAttachment($handle, (string)($row['id'] ?? ''))) {
                        $text = 'An image was attached (not shown here).';
                    }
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
                if ($toolParts !== null && $type === 'assistant') {
                    $this->collectOpencode2Tools($toolParts, (string)($row['id'] ?? ''), $seq, (string)($binding['workspacePath'] ?? ''), $tools);
                }
                if ($text === '') continue;
                $messages[] = [
                    'id' => 'opencode2-' . (string)($row['id'] ?? $seq),
                    'role' => $role,
                    'format' => 'text',
                    'text' => $text,
                    'timestamp' => is_int($row['time_created'] ?? null) ? $row['time_created'] : null,
                ];
                $anchors[] = ['id' => 'opencode2-' . (string)($row['id'] ?? $seq), 'seq' => $seq];
                $pageBytes += strlen($text);
            }
            $beforeCursor = null;
            if (!is_array($cursor) && $beforeStart > 0) {
                $beforeCursor = self::encodeCursor('opencode2', $binding, ['before' => $beforeStart, 'position' => $beforeStart]);
            }
            return self::attachToolData(self::historyResult($binding, 'opencode2', $messages, self::encodeCursor('opencode2', $binding, [
                'position' => $position,
            ]), null, $beforeCursor), self::anchorToolsBySeq($tools, $anchors), 'opencode2');
        } finally {
            $handle->close();
        }
    }

    /** The query for the tool parts of one message, or null while the part shape is not proven. */
    private function opencode2ToolStatement(\SQLite3 $db): ?\SQLite3Stmt
    {
        if (!$this->opencode2ToolRows) return null;
        $statement = @$db->prepare("SELECT ordinal, data FROM session_part WHERE message_id = :message AND type = 'tool' ORDER BY ordinal LIMIT 100");
        return $statement === false ? null : $statement;
    }

    /** Add the tool steps of one OpenCode 2 assistant message. `_pos` and `_seq` hold the message seq. */
    private function collectOpencode2Tools(\SQLite3Stmt $statement, string $messageId, int $seq, string $workspacePath, array &$tools): void
    {
        if ($messageId === '') return;
        $statement->reset();
        $statement->bindValue(':message', $messageId, SQLITE3_TEXT);
        $result = @$statement->execute();
        while ($result !== false && is_array($part = $result->fetchArray(SQLITE3_ASSOC))) {
            $data = json_decode((string)($part['data'] ?? ''), true);
            if (!is_array($data)) continue;
            $tool = ChatToolSummary::opencode2Part($data, 'opencode2-tool-' . $messageId . '-' . (string)($part['ordinal'] ?? '0'), $workspacePath);
            if ($tool === null) continue;
            $tool['after'] = null;
            $tool['_pos'] = $seq;
            $tool['_seq'] = $seq;
            $tools['rows'][$tool['id']] = $tool;
            $name = strtolower((string)($data['tool'] ?? $data['name'] ?? ''));
            if ($name === 'todowrite' && is_array($data['state']['input'] ?? null)) {
                $plan = ChatToolSummary::tasks('opencode2', ChatToolSummary::claudeTodos($data['state']['input']));
                if ($plan !== null) $tools['tasks'] = $plan;
            }
        }
    }

    /**
     * A step follows the last message of the page that has a lower seq.
     *
     * @param list<array{id:string,seq:int}> $anchors the messages of the page, oldest first
     */
    private static function anchorToolsBySeq(array $tools, array $anchors): array
    {
        foreach ($tools['rows'] as $id => $row) {
            $after = null;
            foreach ($anchors as $anchor) {
                if ($anchor['seq'] < (int)($row['_seq'] ?? 0)) $after = $anchor['id'];
            }
            $tools['rows'][$id]['after'] = $after;
        }
        return $tools;
    }

    /**
     * Read a page of the bridge journal of a workspace in chat mode (ACP, W2-8). The reader answers with the same
     * kinds of rows as the other sources, and a byte position that is the next cursor.
     *
     * @return array<string,mixed>
     */
    private function readAcp(array $binding, ?array $cursor): array
    {
        // A "before" cursor asks for the page that ends at that byte offset; any other cursor reads on from its position.
        $older = is_array($cursor) && is_int($cursor['before'] ?? null);
        $offset = is_array($cursor)
            ? ($older ? $cursor['before'] : (is_int($cursor['position'] ?? null) ? $cursor['position'] : null))
            : null;
        $page = ($this->acpReader)($binding, $offset, $this->pageLimit, self::MAX_PAGE_BYTES, $older);
        $status = is_array($page) ? (string)($page['status'] ?? '') : '';
        if ($status === 'refused') {
            return self::changedResult($binding, 'The chat history changed. Refresh the chat before reading it.');
        }
        if ($status !== 'ok' || !is_int($page['position'] ?? null) || $page['position'] < 0) {
            return self::unavailableResult($binding, 'The chat history of chat mode is not available for this workspace.');
        }
        $messages = [];
        $bytes = 0;
        foreach (is_array($page['messages'] ?? null) ? $page['messages'] : [] as $message) {
            if (!is_array($message) || !is_string($message['id'] ?? null) || !is_string($message['text'] ?? null)) continue;
            $text = self::limitText((string)$message['text']);
            if ($text === '' || count($messages) >= $this->pageLimit) continue;
            if ($messages !== [] && $bytes + strlen($text) > self::MAX_PAGE_BYTES) break;
            $bytes += strlen($text);
            $messages[] = [
                'id' => (string)$message['id'],
                'role' => in_array($message['role'] ?? '', ['user', 'assistant', 'system'], true) ? (string)$message['role'] : 'assistant',
                'format' => 'text',
                'text' => $text,
                'timestamp' => is_string($message['timestamp'] ?? null) || is_int($message['timestamp'] ?? null) ? $message['timestamp'] : null,
            ];
        }
        $tools = self::emptyTools();
        // The journal is the bridge's own data, but its rows follow the same field list and masking as every other source.
        foreach (is_array($page['tools'] ?? null) ? $page['tools'] : [] as $row) {
            $clean = is_array($row) ? ChatToolSummary::cleanRow($row) : null;
            if ($clean === null) continue;
            if ($clean['title'] === '') {
                if ($clean['state'] !== null) $tools['states'][$clean['id']] = ['state' => (string)$clean['state'], 'pos' => 0];
                continue;
            }
            $tools['rows'][$clean['id']] = $clean;
        }
        if (is_array($page['tasks'] ?? null)) $tools['tasks'] = ChatToolSummary::cleanTasks($page['tasks']);
        $before = $page['beforePosition'] ?? null;
        $beforeCursor = is_int($before) && $before > 0
            ? self::encodeCursor('acp', $binding, ['before' => $before, 'position' => $before]) : null;
        $result = self::historyResult($binding, 'acp', $messages, self::encodeCursor('acp', $binding, ['position' => $page['position']]), null, $beforeCursor);
        return self::attachToolData($result, $tools, 'acp');
    }

    /** True when an OpenCode 2 message has an image or file part. */
    private static function opencode2HasAttachment(\SQLite3 $db, string $messageId): bool
    {
        $q = @$db->prepare("SELECT 1 FROM session_part WHERE message_id = :message AND type IN ('image', 'file', 'attachment', 'input_image') LIMIT 1");
        if ($q === false) return false;
        $q->bindValue(':message', $messageId, SQLITE3_TEXT);
        $r = @$q->execute();
        return $r !== false && is_array($r->fetchArray(SQLITE3_NUM));
    }

    private static function pathIsWithin(string $path, string $directory): bool
    {
        $path = rtrim(str_replace('\\', '/', $path), '/');
        $directory = rtrim(str_replace('\\', '/', $directory), '/');
        return $path === $directory || str_starts_with($path, $directory . '/');
    }

    /**
     * The tool steps and the plan that one read collects. Rows are keyed by their source id; `_pos` is the file
     * position (or message seq) of the row and is removed before the page leaves.
     *
     * @return array{rows:array<string,array<string,mixed>>,states:array<string,array{state:string,pos:int}>,tasks:?array<string,mixed>}
     */
    private static function emptyTools(): array
    {
        return ['rows' => [], 'states' => [], 'tasks' => null];
    }

    /** @return array{rows:array<string,array<string,mixed>>,states:array<string,array{state:string,pos:int}>,tasks:?array<string,mixed>} */
    private static function takeTools(array &$result): array
    {
        $tools = is_array($result['_tools'] ?? null) ? $result['_tools'] : self::emptyTools();
        unset($result['_tools']);
        return $tools;
    }

    /** The newer read wins for every id and for the plan. */
    private static function mergeTools(array $a, array $b): array
    {
        foreach ($b['rows'] as $id => $row) $a['rows'][$id] = $row;
        foreach ($b['states'] as $id => $state) $a['states'][$id] = $state;
        if ($b['tasks'] !== null) $a['tasks'] = $b['tasks'];
        return $a;
    }

    /** Drop the steps that sit before a position (they belong to an older page). */
    private static function toolsFrom(array $tools, int $position): array
    {
        $tools['rows'] = array_filter($tools['rows'], static fn(array $row): bool => (int)($row['_pos'] ?? $position) >= $position);
        $tools['states'] = array_filter($tools['states'], static fn(array $state): bool => (int)($state['pos'] ?? $position) >= $position);
        return $tools;
    }

    /**
     * Collect the tool steps of one Claude transcript row. A `tool_use` block gives a row, a `tool_result` block gives
     * a state only (never its content), and a `TodoWrite` input gives the plan.
     *
     * @param array<string,mixed> $row
     */
    private static function collectClaudeTools(array $row, int $position, string $workspacePath, ?string $after, array &$tools): void
    {
        if (!empty($row['isMeta']) || !empty($row['isSidechain']) || !empty($row['isCompactSummary'])) return;
        $type = (string)($row['type'] ?? '');
        $content = is_array($row['message'] ?? null) ? ($row['message']['content'] ?? null) : null;
        if (!is_array($content) || !in_array($type, ['assistant', 'user'], true)) return;
        $time = is_string($row['timestamp'] ?? null) ? substr((string)$row['timestamp'], 0, 64) : null;
        foreach ($content as $block) {
            if (!is_array($block)) continue;
            $blockType = (string)($block['type'] ?? '');
            if ($type === 'assistant' && $blockType === 'tool_use') {
                $tool = ChatToolSummary::claudeToolUse($block, $workspacePath);
                if ($tool === null) continue;
                $tool['after'] = $after;
                $tool['time'] = $time;
                $tool['_pos'] = $position;
                $tools['rows'][$tool['id']] = $tool;
                if (($block['name'] ?? '') === 'TodoWrite' && is_array($block['input'] ?? null)) {
                    $plan = ChatToolSummary::tasks('claude', ChatToolSummary::claudeTodos($block['input']));
                    if ($plan !== null) $tools['tasks'] = $plan;
                }
            } elseif ($type === 'user' && $blockType === 'tool_result') {
                $state = ChatToolSummary::claudeToolResult($block);
                if ($state !== null) $tools['states'][$state['id']] = ['state' => $state['state'], 'pos' => $position];
            }
        }
    }

    /**
     * Put the collected tool rows and the plan on a history page. A state for a step that is not on this page goes out
     * as an update row (an id, an empty title and a state), so the page can finish a step that it showed earlier. At
     * most 100 rows go out (the newest), and the text and the rows together stay inside the page size limit.
     *
     * @param array<string,mixed> $result
     * @return array<string,mixed>
     */
    private static function attachToolData(array $result, array $tools, string $source): array
    {
        if (($result['status'] ?? '') !== 'ok') return $result;
        $rows = [];
        $states = $tools['states'];
        foreach ($tools['rows'] as $id => $row) {
            unset($row['_pos'], $row['_seq']);
            if (isset($states[$id])) {
                $row['state'] = $states[$id]['state'];
                unset($states[$id]);
            }
            $rows[] = $row;
        }
        foreach ($states as $id => $state) {
            $rows[] = ['kind' => 'tool', 'id' => (string)$id, 'title' => '', 'state' => $state['state']];
        }
        if (count($rows) > self::MAX_TOOL_ROWS) $rows = array_slice($rows, -self::MAX_TOOL_ROWS);
        $bytes = 0;
        foreach ($result['messages'] ?? [] as $message) $bytes += strlen((string)($message['text'] ?? ''));
        foreach ($rows as $row) $bytes += ChatToolSummary::rowBytes($row);
        while ($rows !== [] && $bytes > self::MAX_PAGE_BYTES) {
            $bytes -= ChatToolSummary::rowBytes((array)array_shift($rows));
        }
        if ($rows !== []) $result['tools'] = $rows;
        if (is_array($tools['tasks'] ?? null)) $result['tasks'] = $tools['tasks'];
        return $result;
    }

    /** Convert one Claude user or assistant row to plain text. */
    private static function claudeMessage(array $row, int $offset): ?array
    {
        $role = (string)($row['type'] ?? '');
        if (!in_array($role, ['user', 'assistant'], true)) return null;
        // #1397: internal Claude rows are not real person messages.
        if (!empty($row['isMeta']) || !empty($row['isSidechain']) || !empty($row['isCompactSummary'])) return null;

        $message = is_array($row['message'] ?? null) ? $row['message'] : [];
        $content = $message['content'] ?? null;
        $text = self::textContent($content);

        if ($role === 'user') {
            // Slash-command echoes and local command output are system text, not a person message.
            if (self::isClaudeInternalUserText($text)) return null;
            // #1397: tool-result rows are not person messages.
            if ($text === '' && self::contentHasToolResult($content)) return null;
            // U23: keep a clear placeholder when the person attached an image or file but no text.
            if ($text === '' && self::contentHasAttachment($content)) {
                $text = 'An image was attached (not shown here).';
            }
        }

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
            // U23: keep a clear placeholder when the person attached an image or file but no text.
            if ($text === '' && self::contentHasAttachment($item['content'] ?? null)) {
                $text = 'An image was attached (not shown here).';
            }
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

    /** True when a Claude user row is system text, not a person message. */
    private static function isClaudeInternalUserText(string $text): bool
    {
        $trimmed = ltrim($text);
        if ($trimmed === '') return false;
        // The exact caveat that Claude adds after a local command. A person's own "Caveat:" message stays.
        if (str_starts_with($trimmed, 'Caveat: The messages below were generated by the user while running local commands')) return true;
        foreach (['<command-name', '<command-message', '<local-command-stdout', '<local-command-stderr', '<bash-input', '<bash-stdout', '<bash-stderr', '<system-reminder', '[Request interrupted by user'] as $prefix) {
            if (str_starts_with($trimmed, $prefix)) return true;
        }
        // A full command echo wrapped in tags.
        if (str_starts_with($trimmed, '<command-') || str_starts_with($trimmed, '<local-command-')) return true;
        return false;
    }

    /** True when the content contains a tool result block (not a person message). */
    private static function contentHasToolResult($content): bool
    {
        if (!is_array($content)) return false;
        foreach ($content as $part) {
            if (is_array($part) && (($part['type'] ?? '') === 'tool_result' || ($part['type'] ?? '') === 'tool_use')) return true;
        }
        return false;
    }

    /** True when the content contains an image or file attachment. */
    private static function contentHasAttachment($content): bool
    {
        if (!is_array($content)) return false;
        foreach ($content as $part) {
            if (!is_array($part)) continue;
            $type = (string)($part['type'] ?? '');
            if (in_array($type, ['image', 'image_url', 'file', 'document', 'attachment', 'input_image'], true)) return true;
            // Anthropic-style image: {type:"image", source:{type:"base64",...}}
            if ($type === 'image' || (isset($part['source']) && is_array($part['source']) && ($part['source']['type'] ?? '') === 'base64')) return true;
        }
        return false;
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

            $before = is_array($cursor) && ($cursor['type'] ?? '') === 'before' && is_string($cursor['cursor'] ?? null) && $cursor['cursor'] !== '';
            $params = self::codexItemsListParams($threadId, $limit, ($before || $cursor === null) ? null : $cursor);
            if ($before) {
                $params['sortDirection'] = 'desc';
                $params['cursor'] = $cursor['cursor'];
            } elseif (is_array($cursor)) {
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
            $newestFirst = $cursor === null || $before;
            $list = self::codexPageFromList($page, $newestFirst);
            if ($newestFirst) {
                $older = $page['nextCursor'] ?? null;
                $list['olderCursor'] = is_string($older) && $older !== '' ? $older : null;
            }
            return [
                'status' => 'ok',
                'threadId' => $threadId,
                'cwd' => $workspacePath,
            ] + $list;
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
            || (!array_key_exists('position', $value) && !array_key_exists('before', $value))) return false;
        if ($source === 'codex') {
            $position = $value['position'] ?? null;
            if ($position !== null && !is_string($position) && !is_array($position)) return false;
            if (is_string($position) && strlen($position) > 1500) return false;
            if (is_array($position) && (($position['type'] ?? '') !== 'item'
                || !is_string($position['itemId'] ?? null) || $position['itemId'] === ''
                || !is_string($position['turnId'] ?? null) || $position['turnId'] === '')) return false;
            $before = $value['before'] ?? null;
            if ($before !== null && !is_string($before)) return false;
            if (is_string($before) && strlen($before) > 1500) return false;
        }
        if ($source === 'opencode2') {
            $position = $value['position'] ?? null;
            if ($position !== null && (!is_int($position) || $position < 0)) return false;
            $before = $value['before'] ?? null;
            if ($before !== null && (!is_int($before) || $before < 0)) return false;
        }
        if ($source === 'claude') {
            $before = $value['before'] ?? null;
            if ($before !== null && (!is_int($before) || $before < 0)) return false;
        }
        if ($source === 'acp') {
            $position = $value['position'] ?? null;
            if ($position !== null && (!is_int($position) || $position < 0)) return false;
            $before = $value['before'] ?? null;
            if ($before !== null && (!is_int($before) || $before < 0)) return false;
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
    private static function historyResult(array $binding, string $source, array $messages, ?string $cursor, ?string $label = null, ?string $beforeCursor = null): array
    {
        return [
            'status' => $cursor === null ? 'unavailable' : 'ok',
            'messages' => $cursor === null ? [] : $messages,
            'nextCursor' => $cursor,
            'beforeCursor' => $beforeCursor,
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
