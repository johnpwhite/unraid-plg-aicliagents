<?php
declare(strict_types=1);

namespace AICliAgents\Services;

use Closure;

/** Reads bounded, plain-text chat data for one checked workspace binding. */
final class WebChatService
{
    public const MAX_MESSAGES = 50;
    /** The effective picture settings of the workspace of the read that runs now (set in read()). */
    private static array $pictureSettings = ['pictures' => false, 'files' => false, 'agent' => false];
    /** The folder of the workspace of the read that runs now: the block of sent files counts only for this folder. */
    private static string $sentFolder = '';
    private const MAX_CURSOR_BYTES = 2048;
    private const MAX_MESSAGE_BYTES = 16384;
    private const MAX_PAGE_BYTES = 262144;
    /** Real text of one row (what stays after the very long values are skipped). */
    private const MAX_CLAUDE_ROW_BYTES = 524288;
    /** Real text of one forward read. */
    private const MAX_CLAUDE_READ_BYTES = 1048576;
    /** Skipped data (pictures) of one read: the budget that is separate from the real text. */
    private const MAX_CLAUDE_SKIP_BYTES = 67108864;
    /** Real text of the first read, over all its steps back. */
    private const CLAUDE_BACK_REAL_BYTES = 4194304;
    private const CLAUDE_BACK_MAX_SPAN = 16777216;
    /** One part of the first read keeps at most this many of its newest messages and tool rows (twice that while it reads). */
    private const CLAUDE_BACK_KEEP_MESSAGES = 300;
    private const CLAUDE_BACK_KEEP_TOOLS = 1000;
    /** The first read goes further back while its newest part holds fewer messages than this (or the page size). */
    private const CLAUDE_MIN_FIRST_MESSAGES = 10;
    /** The largest reply frame that the Codex reader accepts (a message can hold an inline picture). */
    public const CODEX_FRAME_BYTES = 16777216;
    /** The time for one read of a page, with all its smaller asks together. */
    public const CODEX_TOTAL_SECONDS = 8.0;
    /** A read from the newest end goes on to older native pages up to this many pages, and starts no new page after this many seconds (#1446). */
    private const CODEX_FILL_PAGES = 8;
    private const CODEX_FILL_SECONDS = 4.0;
    /** @var (callable():float)|null Test seam: the clock of the page fill. */
    public static $fillClockForTests = null;
    private const CODEX_LARGE_NOTICE = 'A message is too large to show here. Open the terminal to see it.';
    private const MAX_CLAUDE_ROWS = 5000;
    /** The first read of a transcript reads only its last part (#1386); it fits in one read. */
    private const CLAUDE_TAIL_BYTES = 786432;
    private const FILE_ATTACHED_NOTE = 'A file was attached (not shown here).';
    private const CLAUDE_LONG_ROW_NOTICE = 'A very long message was skipped.';
    /** A page holds at most this many tool rows; they count against MAX_PAGE_BYTES. */
    private const MAX_TOOL_ROWS = 300;
    private const MAX_OPENCODE2_ROWS = 5000;
    private const OPENCODE2_ERROR_NOTICE = 'The agent reply ended with an error. Open the terminal to see it.';

    private WorkspaceBindingService $bindings;
    /** @var Closure(array<string,mixed>):(?string) */
    private Closure $claudePathResolver;
    /** @var Closure(string,string,string,mixed,int,?string):array<string,mixed> */
    private Closure $codexReader;
    /** @var Closure(string):array<string,mixed> */
    private Closure $screenReader;
    /** @var Closure(array<string,mixed>):(?string) */
    private Closure $opencode2DbResolver;
    /** @var Closure(string,string):?int */
    private Closure $contextSizeResolver;
    private int $pageLimit;
    /** @var Closure(array):array{0:string,1:list<string>} */
    private Closure $savedPlace;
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
        ?callable $acpReader = null,
        ?callable $contextSizeResolver = null,
        ?callable $savedPlace = null
    ) {
        $this->savedPlace = $savedPlace !== null ? Closure::fromCallable($savedPlace) : static fn(array $binding): array => self::savedPlaceOf($binding);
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
            : static fn(string $workspaceId, string $threadId, string $workspacePath, $cursor, int $limit, ?string $lastSeen = null): array =>
                self::readCodexPage($workspaceId, $threadId, $workspacePath, $cursor, $limit, $lastSeen);
        $this->screenReader = $screenReader !== null
            ? Closure::fromCallable($screenReader)
            : static fn(string $workspaceId): array => WorkspaceScreenService::read(
                $workspaceId, WorkspaceScreenService::MAX_LINES, 'Web chat', true, false
            );
        $this->pageLimit = max(1, min(self::MAX_MESSAGES, $pageLimit));
        $this->opencode2DbResolver = $opencode2DbResolver !== null
            ? Closure::fromCallable($opencode2DbResolver)
            : static fn(array $binding): ?string => self::opencode2DatabasePath($binding);
        $this->contextSizeResolver = $contextSizeResolver !== null
            ? Closure::fromCallable($contextSizeResolver)
            : static function (string $databasePath, string $modelKey): ?int {
                $class = __NAMESPACE__ . '\\Opencode2ModelCatalogReader';
                if ($databasePath === '' || $modelKey === '' || !class_exists($class)) return null;
                try {
                    $catalog = $class::read($databasePath, '');
                    $size = $class::contextSize($catalog, $modelKey);
                    return is_int($size) && $size > 0 ? $size : null;
                } catch (\Throwable) { return null; }
            };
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
        $result = $this->readPage($routeWorkspaceId, $requestedWorkspaceId, $expectedConversationId, $expectedBindingRevision, $expectedRuntimeEpoch, $cursor);
        if (($result['status'] ?? '') === 'ok' && ($result['state'] ?? '') === 'bound') {
            $settings = WebChatFullActivityService::settingsFor((string)($result['workspaceId'] ?? $requestedWorkspaceId));
            $result['showOutput'] = $settings['output'];
            $result['showThoughts'] = $settings['thoughts'];
            if (!$settings['thoughts'] && is_array($result['tools'] ?? null)) {
                $result['tools'] = array_values(array_filter($result['tools'], static fn(array $row): bool => ($row['tool'] ?? '') !== 'thought'));
            }
        }
        // READABLE_AGENT_NOTICES.md, package 3: one rule for every source marks the messages that the plugin typed. Only `messages` can change.
        return AgentNoticeReader::decorate($result, (string)($result['workspaceId'] ?? ''));
    }

    /**
     * The body of read(): one page for the source of the agent, before the notices are marked.
     *
     * @return array<string,mixed>
     */
    private function readPage(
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
        self::$pictureSettings = WebChatPictureService::settingsFor((string)($binding['workspaceId'] ?? $requestedWorkspaceId));
        self::$sentFolder = (string)($binding['workspacePath'] ?? '');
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
            $empty = self::emptyResult($binding, 'ok', false);
            // WEB_CHAT_FIRST_MESSAGE.md R2-R5 (#1539): a running agent with no conversation says whether it is ready for its first message.
            if (($binding['state'] ?? '') === 'not_linked' && ($binding['runtimeEpoch'] ?? null) !== null) {
                $empty += ChatFirstMessageService::readiness($agent, (string)($binding['workspaceId'] ?? ''));
            }
            return $empty;
        }

        // W2-8: a workspace in chat mode (ACP) keeps its conversation in the bridge journal, whatever the agent kind.
        if (($this->acpChecker)((string)($binding['workspaceId'] ?? '')) === true) $source = 'acp';

        $decoded = self::decodeCursor($cursor, $source, $binding);
        // WEB_CHAT_MORE_AGENTS.md (#1543): Kilo Code and OpenCode have a reader for their saved conversation. When the reader cannot give the
        // conversation of this workspace, the page shows the screen, and its cursor is one of the screen.
        if ($source === 'screen' && $decoded === false && SavedConversationReaders::supports($agent)) {
            $decoded = self::decodeCursor($cursor, 'reader', $binding);
            if ($decoded === false) return self::changedResult($binding, 'The chat history changed. Refresh the chat before reading it.');
        } elseif ($source === 'screen' && $decoded !== null) {
            // The page shows the screen. When the agent has saved the conversation by now, the page starts again with the messages.
            if (SavedConversationReaders::supports($agent) && ($this->readSaved($binding, $agent, null)['status'] ?? '') === 'ok') {
                return self::changedResult($binding, 'The conversation can be read now. Refresh the chat.');
            }
            return $this->readScreen($binding, is_array($decoded) ? $decoded : null);
        }
        if ($decoded === false) {
            return self::changedResult($binding, 'The chat history changed. Refresh the chat before reading it.');
        }
        if ($source === 'screen' && SavedConversationReaders::supports($agent)) {
            $page = $this->readSaved($binding, $agent, is_array($decoded) ? $decoded : null);
            if ($page !== null) return $page;
            if (is_array($decoded)) return self::changedResult($binding, 'The chat history changed. Refresh the chat before reading it.');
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

    /**
     * Open a Claude transcript for reading. Returns the handle, the size and the file signature, or an unavailable result.
     *
     * @return array{0:?resource,1:int,2:string,3:?array<string,mixed>}
     */
    private static function openClaudeTranscript(array $binding, string $file): array
    {
        if (is_link($file) || ($resolvedFile = realpath($file)) === false || $resolvedFile !== $file) {
            return [null, 0, '', self::unavailableResult($binding, 'Claude history is not available because its file path changed.')];
        }
        // Non-blocking, and a regular file only: a pipe in place of the transcript cannot hold the request (T8).
        $handle = @fopen($resolvedFile, 'rbn');
        if (!is_resource($handle)) return [null, 0, '', self::unavailableResult($binding, 'Claude history is not available for this workspace.')];
        $stat = @fstat($handle);
        if (!is_array($stat) || ((int)$stat['mode'] & 0170000) !== 0100000) {
            fclose($handle);
            return [null, 0, '', self::unavailableResult($binding, 'Claude history is not available for this workspace.')];
        }
        return [$handle, (int)($stat['size'] ?? 0), (string)($stat['dev'] ?? '') . ':' . (string)($stat['ino'] ?? ''), null];
    }

    /**
     * The index of the first line end in the bytes [from, to) of a file, or null when there is none.
     *
     * @param resource $handle
     */
    private static function findLineEnd($handle, int $from, int $to): ?int
    {
        if ($from >= $to || @fseek($handle, $from) !== 0) return null;
        $position = $from;
        while ($position < $to) {
            $chunk = fread($handle, min(TranscriptRowReader::PIECE_BYTES, $to - $position));
            if ($chunk === false || $chunk === '') return null;
            $found = strpos($chunk, "\n");
            if ($found !== false) return $position + $found;
            $position += strlen($chunk);
        }
        return null;
    }

    /**
     * The start of the last unfinished row: the byte after the last line end. 0 when the file has no line end.
     * When the search runs out of budget first, the size is returned and `$gaveUp` is true.
     *
     * @param resource $handle
     */
    private static function claudeEndOfWholeRows($handle, int $size, bool &$gaveUp): int
    {
        $gaveUp = false;
        $position = $size;
        $budget = self::MAX_CLAUDE_SKIP_BYTES;
        while ($position > 0) {
            if ($budget <= 0) { $gaveUp = true; return $size; }
            $from = max(0, $position - TranscriptRowReader::PIECE_BYTES);
            if (@fseek($handle, $from) !== 0) { $gaveUp = true; return $size; }
            $chunk = fread($handle, $position - $from);
            if ($chunk === false || $chunk === '') { $gaveUp = true; return $size; }
            $found = strrpos($chunk, "\n");
            if ($found !== false) return $from + $found + 1;
            $budget -= strlen($chunk);
            $position = $from;
        }
        return 0;
    }

    /**
     * Read the whole rows in [from, to) of a transcript. `from` is a row start and `to` is a row start (or the end of
     * the whole rows). The part is read to its end: nothing is left out. A very long part keeps only its newest
     * messages (the page shows the newest, and the older ones come with "Show earlier messages").
     *
     * @param resource $handle
     * @param int $budget The budget of skipped data that is left. It goes down by what this part skipped.
     * @return array{messages:list<array<string,mixed>>,positions:list<int>,tools:array<string,mixed>,real:int}
     */
    private function readClaudeRows($handle, int $from, int $to, string $workspacePath, int &$budget): array
    {
        $messages = [];
        $positions = [];
        $tools = self::emptyTools();
        $real = 0;
        $lastMessageId = null;
        if (@fseek($handle, $from) !== 0) return ['messages' => [], 'positions' => [], 'tools' => $tools, 'real' => 0];
        while (true) {
            $lineStart = ftell($handle);
            if (!is_int($lineStart) || $lineStart >= $to) break;
            $r = TranscriptRowReader::read($handle, self::MAX_CLAUDE_ROW_BYTES, max(1, $budget));
            if ($r['status'] === 'eof' || $r['status'] === 'partial') break;
            $budget -= $r['skipped'];
            $real += $r['kept'];
            if ($r['status'] === 'budget') {
                // The row is bigger than what is left of the budget: pass its end without reading it (a plain search for the line end).
                // The search for the line end goes at most to the end of this part, and what it reads is charged.
                $here = ftell($handle);
                $rest = TranscriptRowReader::skipLine($handle, max(1, $to - (is_int($here) ? $here : $lineStart)));
                $budget -= $rest['consumed'];
                if (!$rest['complete']) break;
                $r['status'] = 'long';
            }
            if ($r['status'] === 'long') {
                $positions[] = $lineStart;
                $messages[] = self::claudeNoticeMessage($lineStart);
                continue;
            }
            if (!is_array($r['row'])) continue;
            $message = self::claudeMessage($r['row'], $lineStart);
            if ($message !== null) {
                $positions[] = $lineStart;
                $messages[] = $message;
                $lastMessageId = (string)$message['id'];
                if (count($messages) > self::CLAUDE_BACK_KEEP_MESSAGES * 2) {
                    $messages = array_slice($messages, -self::CLAUDE_BACK_KEEP_MESSAGES);
                    $positions = array_slice($positions, -self::CLAUDE_BACK_KEEP_MESSAGES);
                }
            }
            if ($message !== null) self::collectClaudeTurnRow($r['row'], $lineStart, $message, $tools);
            self::collectClaudeTools($r['row'], $lineStart, $workspacePath, $lastMessageId, $tools);
            if (count($tools['rows']) > self::CLAUDE_BACK_KEEP_TOOLS * 2) {
                $tools['rows'] = array_slice($tools['rows'], -self::CLAUDE_BACK_KEEP_TOOLS, null, true);
            }
        }
        return ['messages' => $messages, 'positions' => $positions, 'tools' => $tools, 'real' => $real];
    }

    /** The system message for a row whose text is too long to show. */
    private static function claudeNoticeMessage(int $position): array
    {
        return ['id' => 'claude-skipped-' . $position, 'role' => 'system', 'format' => 'text', 'text' => self::CLAUDE_LONG_ROW_NOTICE, 'timestamp' => null];
    }

    /**
     * Read the newest rows that end at `$end` (a row start), going back in steps. A step reads the whole rows of the
     * next older part of the file. It goes on while the rows hold too few messages, until the start of the file, the
     * budget of examined data or the limit of real text. The parts join at row starts, so no row is lost or read twice.
     *
     * @param resource $handle
     * @param int $scanHint bytes from here up to `$end` are known to hold no line end that matters (a huge row)
     * @return array{messages:list<array<string,mixed>>,positions:list<int>,tools:array<string,mixed>,oldestStart:int,scanLow:int}
     */
    private function readClaudeBackward($handle, array $binding, int $end, int $scanHint): array
    {
        $workspacePath = (string)($binding['workspacePath'] ?? '');
        $wanted = min($this->pageLimit, self::CLAUDE_MIN_FIRST_MESSAGES);
        $messages = [];
        $positions = [];
        $tools = self::emptyTools();
        $limit = $end;
        $oldestStart = $end;
        $scanned = max(0, min($scanHint, $end));
        $span = self::CLAUDE_TAIL_BYTES;
        // Two budgets, each charged only for what it reads: the bytes that the search for line ends reads, and the data
        // that the row reader skips. A step that a budget cannot cover is not started (the scan cursor goes to the page).
        $examineLeft = self::MAX_CLAUDE_SKIP_BYTES;
        $skipLeft = self::MAX_CLAUDE_SKIP_BYTES;
        $real = 0;
        while (true) {
            $low = max(0, $scanned - $span);
            if ($low <= 1) {
                $rowStart = 0;
                $scanned = 0;
            } else {
                $found = self::findLineEnd($handle, $low - 1, $scanned);
                $examineLeft -= $scanned - ($low - 1);
                $scanned = $low - 1;
                $rowStart = $found === null ? null : $found + 1;
            }
            if ($rowStart !== null && $rowStart < $limit) {
                $part = $this->readClaudeRows($handle, $rowStart, $limit, $workspacePath, $skipLeft);
                $real += $part['real'];
                // Steps of the newer part that follow no message of their own follow the last older message.
                if ($part['messages'] !== []) {
                    $lastOlder = (string)$part['messages'][count($part['messages']) - 1]['id'];
                    foreach ($tools['rows'] as $id => $row) {
                        if (($row['after'] ?? null) === null) $tools['rows'][$id]['after'] = $lastOlder;
                    }
                }
                $messages = array_merge($part['messages'], $messages);
                $positions = array_merge($part['positions'], $positions);
                $tools = self::mergeTools($part['tools'], $tools);
                $limit = $rowStart;
                $oldestStart = $rowStart;
            } elseif ($rowStart !== null && $rowStart === $limit) {
                $oldestStart = $rowStart;
            }
            if ($rowStart === 0 || $scanned === 0) break;
            if (count($messages) >= $wanted || $real >= self::CLAUDE_BACK_REAL_BYTES) break;
            $span = min($span * 4, self::CLAUDE_BACK_MAX_SPAN);
            if ($examineLeft < min($span, $scanned) || $skipLeft <= 0) break;
        }
        return ['messages' => $messages, 'positions' => $positions, 'tools' => $tools, 'oldestStart' => $oldestStart, 'scanLow' => $scanned];
    }

    /**
     * Cut a backward read to one page (at most pageLimit messages and MAX_PAGE_BYTES of text) and build the result.
     *
     * @param array<string,mixed> $back
     */
    private function claudePageFromBackward(array $binding, array $back, string $signature, int $nextPosition, bool $skippingLongRow): array
    {
        $messages = $back['messages'];
        $positions = $back['positions'];
        $tools = $back['tools'];
        $keptFrom = count($messages);
        $bytes = 0;
        for ($i = count($messages) - 1; $i >= 0; $i--) {
            if (count($messages) - $i > $this->pageLimit) break;
            $bytes += self::messageBytes($messages[$i]);
            if ($bytes > self::MAX_PAGE_BYTES && $keptFrom < count($messages)) break;
            $keptFrom = $i;
        }
        $kept = array_slice($messages, $keptFrom);
        $firstStart = $positions[$keptFrom] ?? null;
        $beforeCursor = null;
        if ($kept !== [] && is_int($firstStart)) {
            if ($firstStart > 0) {
                $beforeCursor = self::encodeCursor('claude', $binding, ['before' => $firstStart, 'position' => $firstStart, 'signature' => $signature]);
            }
        } elseif ((int)$back['oldestStart'] > 0) {
            // No message was found in the part that was read: the next click goes on from where the search stopped.
            $oldest = (int)$back['oldestStart'];
            $beforeCursor = self::encodeCursor('claude', $binding, [
                'before' => $oldest, 'position' => $oldest, 'signature' => $signature, 'scan' => (int)$back['scanLow'],
            ]);
        }
        $next = ['position' => $nextPosition, 'signature' => $signature];
        if ($skippingLongRow) $next['skippingLongRow'] = true;
        $result = self::historyResult($binding, 'history', $kept, self::encodeCursor('claude', $binding, $next), null, $beforeCursor);
        // Tool steps older than the first kept message belong to the older page.
        if ($kept !== [] && is_int($firstStart)) $tools = self::toolsFrom($tools, $firstStart);
        return self::attachToolData($result, $tools, 'claude');
    }

    /**
     * The first read of a Claude transcript (#1386, #1437): the newest page, with the cursor at the end of the whole
     * rows. A row that is still being written is left for the next read.
     */
    private function readClaudeNewest(array $binding, string $file): array
    {
        [$handle, $size, $signature, $error] = self::openClaudeTranscript($binding, $file);
        if ($error !== null) return $error;
        try {
            $gaveUp = false;
            $endPos = self::claudeEndOfWholeRows($handle, $size, $gaveUp);
            $back = $this->readClaudeBackward($handle, $binding, $endPos, $endPos);
            return $this->claudePageFromBackward($binding, $back, $signature, $endPos, $gaveUp);
        } finally {
            fclose($handle);
        }
    }

    /** Read older Claude messages before a cursor position (U13). */
    private function readClaudeBefore(array $binding, string $file, array $cursor): array
    {
        [$handle, $size, $signature, $error] = self::openClaudeTranscript($binding, $file);
        if ($error !== null) return $error;
        try {
            $before = $cursor['before'] ?? null;
            if (!is_int($before) || $before < 0 || $before > $size || (string)($cursor['signature'] ?? '') !== $signature) {
                return self::changedResult($binding, 'The chat history changed. Refresh the chat before reading it.');
            }
            if ($before === 0) {
                return self::historyResult($binding, 'history', [], self::encodeCursor('claude', $binding, ['position' => 0, 'signature' => $signature]), null, null);
            }
            $scan = $before;
            if (array_key_exists('scan', $cursor)) {
                // A search hint is a position inside the file, above 0 and not above the cursor. Any other value is refused.
                $hint = $cursor['scan'];
                if (!is_int($hint) || $hint < 1 || $hint > $before) {
                    return self::changedResult($binding, 'The chat history changed. Refresh the chat before reading it.');
                }
                $scan = $hint;
            }
            $back = $this->readClaudeBackward($handle, $binding, $before, $scan);
            return $this->claudePageFromBackward($binding, $back, $signature, $before, false);
        } finally {
            fclose($handle);
        }
    }

    /**
     * Read forward from a cursor: only the new bytes. Rows are read in pieces; a very long text value (a picture) is
     * skipped and never held in memory (TranscriptRowReader).
     */
    private function readClaude(array $binding, string $file, array $cursor): array
    {
        [$handle, $size, $signature, $error] = self::openClaudeTranscript($binding, $file);
        if ($error !== null) return $error;
        try {
            $position = $cursor['position'] ?? 0;
            if (!is_int($position) || $position < 0
                || (string)($cursor['signature'] ?? '') !== $signature
                || $position > $size) {
                return self::changedResult($binding, 'The chat history changed. Refresh the chat before reading it.');
            }
            if (@fseek($handle, $position) !== 0) {
                return self::unavailableResult($binding, 'Claude history is not available for this workspace.');
            }
            if (array_key_exists('skippingLongRow', $cursor) && !is_bool($cursor['skippingLongRow'])) {
                return self::changedResult($binding, 'The chat history changed. Refresh the chat before reading it.');
            }
            $skippingLongRow = ($cursor['skippingLongRow'] ?? false) === true;

            /** @var list<array<string,mixed>> $messages */
            $messages = [];
            $pageBytes = 0;
            $readBytes = 0;
            $skipLeft = self::MAX_CLAUDE_SKIP_BYTES;
            $rows = 0;
            $tools = self::emptyTools();
            $lastMessageId = null;
            while ($readBytes < self::MAX_CLAUDE_READ_BYTES && $rows < self::MAX_CLAUDE_ROWS && $skipLeft > 0) {
                $lineStart = ftell($handle);
                if (!is_int($lineStart)) break;

                if ($skippingLongRow) {
                    $skip = TranscriptRowReader::skipLine($handle, $skipLeft);
                    $skipLeft -= max(1, $skip['consumed']);
                    if (!$skip['complete']) break;
                    $skippingLongRow = false;
                    $rows++;
                    continue;
                }

                $r = TranscriptRowReader::read($handle, self::MAX_CLAUDE_ROW_BYTES, $skipLeft);
                if ($r['status'] === 'eof' || $r['status'] === 'partial') {
                    // Keep the cursor before a partial final row. A later poll can read it after append completes the row.
                    @fseek($handle, $lineStart);
                    break;
                }
                $skipLeft -= $r['skipped'];
                $readBytes += $r['kept'];
                $rows++;

                if ($r['status'] === 'long' || $r['status'] === 'budget') {
                    if (count($messages) >= $this->pageLimit) {
                        @fseek($handle, $lineStart);
                        break;
                    }
                    if ($r['status'] === 'budget' && $lineStart !== $position) {
                        // Start this row again in the next read, with a whole budget.
                        @fseek($handle, $lineStart);
                        break;
                    }
                    $messages[] = self::claudeNoticeMessage($lineStart);
                    $pageBytes += strlen(self::CLAUDE_LONG_ROW_NOTICE);
                    // The reader stopped before the line end: the next read skips on to it.
                    if (!$r['complete']) $skippingLongRow = true;
                    break;
                }

                if (!is_array($r['row'])) continue;
                $row = $r['row'];
                $message = self::claudeMessage($row, $lineStart);
                if ($message !== null) {
                    if (count($messages) >= $this->pageLimit) {
                        @fseek($handle, $lineStart);
                        break;
                    }
                    $messageBytes = self::messageBytes($message);
                    if ($messages !== [] && $pageBytes + $messageBytes > self::MAX_PAGE_BYTES - strlen(self::CLAUDE_LONG_ROW_NOTICE)) {
                        @fseek($handle, $lineStart);
                        break;
                    }
                    $messages[] = $message;
                    $pageBytes += $messageBytes;
                    $lastMessageId = (string)$message['id'];
                }
                if ($message !== null) self::collectClaudeTurnRow($row, $lineStart, $message, $tools);
                // The tool steps of the same row follow its text. A row that is read again is not collected twice.
                self::collectClaudeTools($row, $lineStart, (string)($binding['workspacePath'] ?? ''), $lastMessageId, $tools);
            }
            $nextPosition = ftell($handle);
            if (!is_int($nextPosition)) $nextPosition = $position;
            $nextCursor = ['position' => $nextPosition, 'signature' => $signature];
            if ($skippingLongRow) $nextCursor['skippingLongRow'] = true;
            $result = self::historyResult($binding, 'history', $messages, self::encodeCursor('claude', $binding, $nextCursor));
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
        $startedAt = self::$fillClockForTests !== null ? (self::$fillClockForTests)() : microtime(true);
        $readBefore = is_array($cursor) && array_key_exists('before', $cursor);
        $nativeCursor = null;
        if (is_array($cursor)) {
            $nativeCursor = $readBefore ? ['type' => 'before', 'cursor' => $cursor['before']] : ($cursor['position'] ?? null);
        }
        // The newest item that an earlier poll saw. A poll at the end of the items asks first whether the newest item is
        // still that one: then nothing is new and the reply is small, whatever the earlier items hold (#1437).
        $lastSeen = is_array($cursor) && !$readBefore && is_string($cursor['last'] ?? null) && $cursor['last'] !== '' ? (string)$cursor['last'] : null;
        $result = ($this->codexReader)($workspaceId, $threadId, $workspacePath, $nativeCursor, $this->pageLimit, $lastSeen);
        $refused = static function (array $result) use ($binding, $threadId, $workspacePath): ?array {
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
            return null;
        };
        if (($error = $refused($result)) !== null) return $error;

        // A page that is read from the newest end (the first read, an older page, or a read that found a changed item)
        // is cut on its OLD side when it is over the byte limit: the newest items stay. The native cursors of the page
        // are exact only for the items that it holds, so the service asks again for just the newest items that fit
        // (#1437). A refresh page that is too large is read again forward from the cursor.
        $newestFirst = $readBefore || $nativeCursor === null || !empty($result['refresh']);
        if ($newestFirst && empty($result['idle'])) {
            $keep = self::codexKeepCount($result['items']);
            if ($keep < count($result['items'])) {
                $wasRefresh = !empty($result['refresh']);
                $result = ($this->codexReader)($workspaceId, $threadId, $workspacePath, $nativeCursor, $wasRefresh ? $this->pageLimit : $keep, null);
                if (($error = $refused($result)) !== null) return $error;
                $newestFirst = $readBefore || $nativeCursor === null || !empty($result['refresh']);
            }
        }

        // Most items of a long Codex conversation are steps. A page from the newest end goes on to older native pages until it
        // holds enough messages (#1446).
        if ($newestFirst && empty($result['idle']) && empty($result['refresh']) && empty($result['tooLarge'])) {
            $result = $this->fillCodexPage($result, $workspaceId, $threadId, $workspacePath, $refused, $startedAt);
        }

        $messages = [];
        $pageBytes = 0;
        $lastItemId = '';
        $lastTurnId = '';
        $lastPrint = null;
        $lastAssistantByTurn = [];
        $stoppedForPageBytes = false;
        $cutShort = false;
        $tools = self::emptyTools();
        foreach ($result['items'] as $entryIndex => $entry) {
            if (!is_array($entry)) continue;
            $item = is_array($entry['item'] ?? null) ? $entry['item'] : $entry;
            $id = is_string($item['id'] ?? null) ? (string)$item['id'] : '';
            $turnId = is_string($entry['turnId'] ?? null) ? (string)$entry['turnId']
                : (is_string($item['turnId'] ?? null) ? (string)$item['turnId'] : '');
            $message = self::codexMessage($item, $turnId);
            $activityMessageId = is_array($message) && ($message['role'] ?? '') === 'assistant'
                ? (string)$message['id'] : (string)($lastAssistantByTurn[$turnId] ?? '');
            $usageFact = self::codexActivityUsage($entry, $item, $activityMessageId, $entryIndex);
            if ($usageFact !== null) {
                $usageFact['pos'] = $entryIndex;
                $tools['usageRows'][] = $usageFact;
            }
            if (count($messages) >= $this->pageLimit && $message !== null) { $cutShort = true; break; }
            if (!$newestFirst && $message !== null && $pageBytes + self::messageBytes($message) > self::MAX_PAGE_BYTES) {
                $stoppedForPageBytes = true;
                break;
            }
            if ($id !== '') {
                $lastItemId = $id;
                $lastTurnId = $turnId;
                $lastPrint = self::codexItemFingerprint($item);
            }
            if ($message === null) {
                if (in_array((string)($item['type'] ?? ''), ['reasoning', 'contextCompaction'], true) && $id !== '' && $turnId !== '') {
                    $kind = (string)$item['type'] === 'reasoning' ? 'thought' : 'compaction';
                    $detailId = self::codexActivityId($turnId, $id);
                    $tools['rows'][$detailId] = [
                        'kind' => 'tool', 'id' => $detailId, 'tool' => $kind,
                        'title' => $kind === 'thought' ? 'Thought' : 'The conversation was compacted',
                        'state' => 'done', 'detailId' => $detailId,
                        'time' => $item['startedAtMs'] ?? $item['createdAtMs'] ?? $item['time']['created'] ?? null,
                        'after' => $messages !== [] ? (string)$messages[count($messages) - 1]['id'] : null,
                        '_pos' => $entryIndex,
                    ];
                }
                // Not a message: a tool step or a plan (item type names from the codex app-server schema).
                if (($item['type'] ?? '') === 'plan') {
                    $plan = ChatToolSummary::tasks('codex', ChatToolSummary::codexPlanItems($item));
                    if ($plan !== null) $tools['tasks'] = $plan;
                    continue;
                }
                $tool = ChatToolSummary::codexItem($item, $turnId !== '' ? $turnId : null, $workspacePath);
                if ($tool !== null) {
                    $tool['after'] = $messages !== [] ? (string)$messages[count($messages) - 1]['id'] : null;
                    $tool['detailId'] = self::codexActivityId($turnId, $id);
                    $tool['time'] = $item['startedAtMs'] ?? $item['createdAtMs'] ?? $item['time']['created'] ?? null;
                    if (is_int($item['exitCode'] ?? null)) $tool['exitCode'] = (int)$item['exitCode'];
                    if (is_int($item['durationMs'] ?? null)) $tool['durationMs'] = max(0, (int)$item['durationMs']);
                    $tool['_pos'] = $entryIndex;
                    $entries = WebChatPictureService::codexToolEntries($item);
                    if ($entries !== []) {
                        $tool['pictureCount'] = count($entries);
                        $tool['pictures'] = WebChatPictureService::describe($entries, 'tool', $turnId, self::$pictureSettings, WebChatPictureService::itemTimeMs($item));
                    }
                    $tools['rows'][$tool['id']] = $tool;
                }
                continue;
            }
            $messages[] = $message;
            if (($message['role'] ?? '') === 'assistant' && $turnId !== '') $lastAssistantByTurn[$turnId] = (string)$message['id'];
            $pageBytes += self::messageBytes($message);
        }

        $tooLarge = !empty($result['tooLarge']);
        if ($tooLarge && $messages === []) {
            // One item is too large to read (a picture inside it). The page shows that, so it is not empty of any sign.
            $messages[] = [
                'id' => 'codex-large-' . substr(md5((string)json_encode($nativeCursor)), 0, 12),
                'role' => 'system', 'format' => 'text', 'text' => self::CODEX_LARGE_NOTICE, 'timestamp' => null,
            ];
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
        } elseif ($tooLarge) {
            // The reader cannot step past an item that it cannot read. The next poll reads the newest items again and the
            // page merge drops what it has. The older cursor of the first read stays with the page.
            $nextNativeCursor = null;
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
        $position = ['position' => $nextNativeCursor];
        // At the end of the items the cursor stays the same opaque one: it also names the newest item seen, for the cheap idle check.
        // The mark of the newest item (its id, its state and the length of its text): a later poll sees a change of it.
        $last = !empty($result['idle']) ? $lastSeen : ($lastItemId !== '' && !$cutShort ? $lastPrint : null);
        if (is_string($nextNativeCursor) && $last !== null && strlen($last) <= 200) $position['last'] = $last;
        $history = self::attachToolData(self::historyResult($binding, 'history', $messages, self::encodeCursor('codex', $binding, $position), null, $beforeCursor), $tools, 'codex');
        return $history;
    }

    /**
     * Add older native pages in front of a page that was read from the newest end, until it holds at least 10 messages (or the page
     * size, if that is smaller). It stops at the start of the conversation, after 8 native pages, when no new page can start inside the
     * time limit (a reserve stays for the slow read), or when a page would break the message limit or the 256 KiB text limit. A page
     * that fails, is too large or is refused is not used. What is there stays, and `olderCursor` is the exact native cursor after the
     * last page that was used, so no message is lost, doubled or out of order.
     *
     * @param array<string,mixed> $result
     * @return array<string,mixed>
     */
    private function fillCodexPage(array $result, string $workspaceId, string $threadId, string $workspacePath, callable $accept, float $startedAt): array
    {
        $wanted = min($this->pageLimit, self::CLAUDE_MIN_FIRST_MESSAGES);
        $measure = static function (array $items): array {
            $count = 0;
            $bytes = 0;
            foreach ($items as $entry) {
                $message = is_array($entry) ? self::codexMessage(is_array($entry['item'] ?? null) ? $entry['item'] : $entry) : null;
                if ($message === null) continue;
                $count++;
                $bytes += self::messageBytes($message);
            }
            return [$count, $bytes];
        };
        [$count, $bytes] = $measure($result['items']);
        for ($pages = 1; $pages < self::CODEX_FILL_PAGES && $count < $wanted; $pages++) {
            $older = $result['olderCursor'] ?? null;
            if (!is_string($older) || $older === '') break;
            $now = self::$fillClockForTests !== null ? (self::$fillClockForTests)() : microtime(true);
            if ($now - $startedAt >= self::CODEX_FILL_SECONDS) break;
            $next = ($this->codexReader)($workspaceId, $threadId, $workspacePath, ['type' => 'before', 'cursor' => $older], $this->pageLimit, null);
            if (!is_array($next) || $accept($next) !== null || !empty($next['tooLarge']) || !empty($next['refresh']) || !empty($next['idle'])) break;
            [$addCount, $addBytes] = $measure($next['items']);
            if ($next['items'] === [] || $count + $addCount > $this->pageLimit || $bytes + $addBytes > self::MAX_PAGE_BYTES) break;
            $result['items'] = array_merge($next['items'], $result['items']);
            $result['olderCursor'] = $next['olderCursor'] ?? null;
            $count += $addCount;
            $bytes += $addBytes;
        }
        return $result;
    }

    /** @return array<string,mixed> */
    /**
     * One page from the saved conversation of Kilo Code or OpenCode, or null when there is none for this workspace. A database that is busy
     * says "unavailable", so the page keeps what it shows and asks again.
     *
     * @param ?array<string,mixed> $cursor
     * @return ?array<string,mixed>
     */
    private function readSaved(array $binding, string $agent, ?array $cursor): ?array
    {
        $older = is_array($cursor) && isset($cursor['before']);
        $at = is_array($cursor) ? ($older ? ['before' => $cursor['before']] : ($cursor['position'] === '' ? null : ['after' => $cursor['position']])) : null;
        [$home, $folders] = ($this->savedPlace)($binding);
        $page = SavedConversationReaders::page($home, $agent, (string)$binding['conversationId'], $folders, (string)($binding['workspacePath'] ?? ''), $at, $this->pageLimit, self::MAX_PAGE_BYTES);
        if ($page['state'] === 'busy') return self::unavailableResult($binding, 'The saved conversation is busy. The chat tries again.');
        if ($page['state'] !== 'ok') return null;
        $messages = $anchors = [];
        foreach ($page['messages'] as $message) {
            $anchors[] = ['id' => $message['id'], 'seq' => $message['_seq']];
            unset($message['_seq']);
            $message['text'] = self::limitText($message['text']);
            $messages[] = $message;
        }
        $tools = self::emptyTools();
        foreach ($page['rows'] as $row) $tools['rows'][$row['id']] = $row;
        $position = $older ? ($cursor['position'] ?? $cursor['before']) : ($page['last'] ?? ($cursor['position'] ?? ''));
        $before = $page['older'] ? self::encodeCursor('reader', $binding, ['before' => $page['first'], 'position' => $position]) : null;
        $result = self::historyResult($binding, 'reader', $messages, self::encodeCursor('reader', $binding, ['position' => $position]), null, $before);
        return self::attachToolData($result, self::anchorToolsBySeq($tools, $anchors), 'reader');
    }

    /** The home and the accepted folder forms of a workspace, for the readers of saved conversations. @return array{0:string,1:list<string>} */
    public static function savedPlaceOf(array $binding): array
    {
        $path = (string)($binding['workspacePath'] ?? '');
        try {
            [$home] = ConversationListService::context($path);
        } catch (\Throwable) {
            $home = '';
        }
        return [(string)$home, array_values(TerminalService::opencodeFolderForms($path))];
    }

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

    /** Read one Claude activity block from the transcript selected by this binding. */
    public static function claudeActivityRecord(array $binding, int $position, string $toolId = ''): ?array
    {
        $file = self::claudeTranscriptPath($binding);
        if ($file === null || $position < 0) return null;
        [$handle, $size] = self::openClaudeTranscript($binding, $file);
        if (!is_resource($handle) || $position >= $size || @fseek($handle, $position) !== 0) return null;
        try {
            $use = null;
            $useTime = null;
            $result = null;
            $first = true;
            $skip = self::MAX_CLAUDE_SKIP_BYTES;
            for ($index = 0; $index < 64 && $skip > 0; $index++) {
                $read = TranscriptRowReader::read($handle, self::MAX_CLAUDE_ROW_BYTES, $skip);
                $skip -= max(1, (int)($read['skipped'] ?? 0));
                if (($read['status'] ?? '') === 'eof' || ($read['status'] ?? '') === 'partial') break;
                if (($read['status'] ?? '') === 'long' || ($read['status'] ?? '') === 'budget') {
                    $rest = TranscriptRowReader::skipLine($handle, max(1, $skip));
                    $skip -= max(1, (int)$rest['consumed']);
                    if (!$rest['complete']) break;
                    continue;
                }
                $row = is_array($read['row'] ?? null) ? $read['row'] : null;
                if ($row === null) continue;
                if ($first && $toolId === '') return $row;
                $first = false;
                $type = (string)($row['type'] ?? '');
                $content = is_array($row['message'] ?? null) ? ($row['message']['content'] ?? null) : null;
                if (!is_array($content)) continue;
                foreach ($content as $block) {
                    if (!is_array($block)) continue;
                    if ($type === 'assistant' && ($block['type'] ?? '') === 'tool_use' && ($block['id'] ?? '') === $toolId) {
                        $use = $block;
                        $useTime = is_string($row['timestamp'] ?? null) ? (string)$row['timestamp'] : null;
                    }
                    if ($type === 'user' && ($block['type'] ?? '') === 'tool_result' && ($block['tool_use_id'] ?? '') === $toolId) $result = $block;
                }
                if ($use !== null && $result !== null) return ['tool' => $use, 'result' => $result, 'time' => $useTime];
            }
            return $use !== null ? ['tool' => $use, 'result' => $result, 'time' => $useTime] : null;
        } finally {
            fclose($handle);
        }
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
            $rows = self::opencode2RowStatement($handle, true);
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
            $consumedFloor = null;
            $collected = [];
            $messageLimitReached = false;
            $lastWasGoalContinue = false;
            while (is_array($row = $result->fetchArray(SQLITE3_ASSOC))) {
                $seq = $row['seq'] ?? null;
                if (!is_int($seq)) continue;
                $scanFloor = $seq;
                if ($messageLimitReached) {
                    // This is an older row. Leave its tools to the next before page.
                    $scanFloor = $consumedFloor;
                    break;
                }
                $data = json_decode((string)($row['data'] ?? ''), true);
                if (!is_array($data)) { $consumedFloor = $seq; continue; }
                $type = (string)($row['type'] ?? '');
                $text = '';
                $role = '';
                $pictures = null;
                $sent = null;
                $goalRow = self::opencode2GoalNotice($type, $data);
                if ($goalRow !== null && ($goalRow['hidden'] ?? false) === true) { $consumedFloor = $seq; continue; }
                $planned = $goalRow ?? self::opencode2Notice($type, $data);
                // Many continue rows in a row make one line on an older page too.
                if ($planned !== null && ($planned['notice']['kind'] ?? '') === 'goal' && ($planned['notice']['line'] ?? '') === self::GOAL_CONTINUE_LINE) {
                    if ($lastWasGoalContinue) { $consumedFloor = $seq; continue; }
                    $lastWasGoalContinue = true;
                } elseif ($planned !== null || $type === 'user' || $type === 'assistant') {
                    $lastWasGoalContinue = false;
                }
                $this->collectOpencode2Facts($toolParts, $handle, $sessionId, $row, $type, $data, (string)($binding['workspacePath'] ?? ''), $tools);
                if ($planned !== null) {
                    $role = 'notice';
                    $text = $planned['text'];
                } elseif ($type === 'user') {
                    $role = 'user';
                    $text = is_string($data['text'] ?? null) ? trim((string)$data['text']) : '';
                    $pictures = self::opencode2UserPictures($handle, $sessionId, (string)($row['id'] ?? ''), $seq);
                    $sent = self::sentFilesIn($text, self::$sentFolder, self::$pictureSettings, (string)$seq);
                    if ($sent !== null) $text = $sent['text'];
                    // Files that are no picture: the message is not dropped (T6).
                    if ($sent === null && $text === '' && $pictures === null && (int)($row['file_count'] ?? 0) > 0) $text = 'A file was attached (not shown here).';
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
                        $text = self::opencode2ErrorText($data['error'] ?? null);
                    }
                    // Skip in-progress replies in before reads too.
                    if ((!is_string($finish) || $finish === '') && !$failed && $text === '') { $consumedFloor = $seq; continue; }
                }
                $text = $text === '' ? '' : self::limitText($text);
                $hasMessage = $planned !== null || $text !== '' || $pictures !== null || $sent !== null;
                if (!$hasMessage) { $consumedFloor = $seq; continue; }
                $entry = ['id' => 'opencode2-' . (string)($row['id'] ?? $seq), 'role' => $role, 'format' => 'text', 'text' => $text, 'timestamp' => is_int($row['time_created'] ?? null) ? $row['time_created'] : null, '_seq' => $seq];
                if ($planned !== null) {
                    $entry['notice'] = $planned['notice'];
                    if ($type === 'compaction') $entry['notice']['detailId'] = 'ocm:' . (string)($row['id'] ?? '');
                }
                if ($pictures !== null) $entry += $pictures;
                if ($sent !== null) $entry['files'] = $sent['files'];
                $entrySize = self::messageBytes($entry);
                if ($collected !== [] && $pageBytes + $entrySize > self::MAX_PAGE_BYTES) { $scanFloor = null; break; }
                $pageBytes += $entrySize;
                $collected[] = $entry;
                $firstSeq = min($firstSeq, $seq);
                $consumedFloor = $seq;
                if (count($collected) >= $this->pageLimit) $messageLimitReached = true;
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
            $beforePosition = $messageLimitReached && $consumedFloor !== null ? $consumedFloor : $firstSeq;
            if ($out !== [] || $scanFloor !== null) {
                $visible = self::opencode2VisibleRowPredicate('m');
                $older = @$handle->prepare("SELECT 1 FROM session_message m WHERE m.session_id = :id AND m.seq < :seq AND {$visible} LIMIT 1");
                if ($older !== false) {
                    $older->bindValue(':id', $sessionId, SQLITE3_TEXT);
                    $older->bindValue(':seq', $beforePosition, SQLITE3_INTEGER);
                    $olderRows = @$older->execute();
                    $hasOlder = $olderRows !== false && is_array($olderRows->fetchArray(SQLITE3_NUM));
                }
            }
            $beforeCursor = $hasOlder ? self::encodeCursor('opencode2', $binding, ['before' => $beforePosition, 'position' => $beforePosition]) : null;
            $nextCursor = self::encodeCursor('opencode2', $binding, ['position' => $before]);
            $history = self::historyResult($binding, 'opencode2', $out, $nextCursor, null, $beforeCursor);
            $history['usage'] = $this->opencode2Usage($handle, $sessionId, (string)$db);
            return self::attachToolData($history, $tools, 'opencode2');
        } finally {
            $handle->close();
        }
    }

    /**
     * Read the bound OpenCode 2 session from its own database, read-only (WEB_CHAT_VIEW.md "OpenCode 2 history").
     * The cursor is the seq of the last row consumed. A reply that is still being written stops the page.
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
                $visible = self::opencode2VisibleRowPredicate('m');
                $tail = @$handle->prepare("SELECT m.seq FROM session_message m WHERE m.session_id = :id AND {$visible} ORDER BY m.seq DESC LIMIT 1 OFFSET :skip");
                if ($tail === false) return self::unavailableResult($binding, $unavailable);
                $tail->bindValue(':id', $sessionId, SQLITE3_TEXT);
                $tail->bindValue(':skip', $this->pageLimit - 1, SQLITE3_INTEGER);
                $tailRows = @$tail->execute();
                $tailRow = $tailRows === false ? false : $tailRows->fetchArray(SQLITE3_NUM);
                $after = is_array($tailRow) && is_int($tailRow[0] ?? null) ? max(0, $tailRow[0] - 1) : 0;
                // The older page ends before the first message of this page, and only when older messages exist.
                if (is_array($tailRow) && is_int($tailRow[0] ?? null) && $tailRow[0] > 1) {
                    $visible = self::opencode2VisibleRowPredicate('m');
                    $olderQuery = @$handle->prepare("SELECT 1 FROM session_message m WHERE m.session_id = :id AND m.seq < :seq AND {$visible} LIMIT 1");
                    if ($olderQuery !== false) {
                        $olderQuery->bindValue(':id', $sessionId, SQLITE3_TEXT);
                        $olderQuery->bindValue(':seq', $tailRow[0], SQLITE3_INTEGER);
                        $olderResult = @$olderQuery->execute();
                        if ($olderResult !== false && is_array($olderResult->fetchArray(SQLITE3_NUM))) $beforeStart = $tailRow[0];
                    }
                }
            }

            $rows = self::opencode2RowStatement($handle, false);
            $parts = @$handle->prepare("SELECT data FROM session_part WHERE message_id = :message AND type = 'text' ORDER BY ordinal");
            $later = @$handle->prepare("SELECT 1 FROM session_message WHERE session_id = :id AND seq > :seq AND (type = 'user' OR type = 'assistant') LIMIT 1");
            if ($rows === false || $parts === false || $later === false) return self::unavailableResult($binding, $unavailable);
            $toolParts = $this->opencode2ToolStatement($handle);
            $tools = self::emptyTools();
            $anchors = [];
            $lastWasGoalContinue = false;
            $rows->bindValue(':id', $sessionId, SQLITE3_TEXT);
            $rows->bindValue(':after', $after, SQLITE3_INTEGER);
            $rows->bindValue(':limit', self::MAX_OPENCODE2_ROWS, SQLITE3_INTEGER);
            $result = @$rows->execute();
            if ($result === false) return self::unavailableResult($binding, $unavailable);

            /** @var list<array<string,mixed>> $messages */
            $messages = [];
            $pageBytes = 0;
            $position = $after;
            $messageLimitReached = false;
            while (is_array($row = $result->fetchArray(SQLITE3_ASSOC))) {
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
                $pictures = null;
                $sent = null;
                // WEB_CHAT_GOAL.md R7: the rows that the goal of OpenCode 2 writes. An unknown goal row is hidden, never shown as a message.
                $goalRow = self::opencode2GoalNotice($type, $data);
                if ($goalRow !== null && ($goalRow['hidden'] ?? false) === true) {
                    $position = $seq;
                    continue;
                }
                $planned = $goalRow ?? self::opencode2Notice($type, $data);
                if ($planned !== null && ($planned['notice']['kind'] ?? '') === 'goal' && ($planned['notice']['line'] ?? '') === self::GOAL_CONTINUE_LINE) {
                    // Many continue rows in a row make one line.
                    if ($lastWasGoalContinue) { $position = $seq; continue; }
                    $lastWasGoalContinue = true;
                } elseif ($planned !== null || $type === 'user' || $type === 'assistant') {
                    $lastWasGoalContinue = false;
                }
                // A compaction that still runs: the page stops here, so its line comes when it is finished.
                if ($type === 'compaction' && in_array((string)($data['status'] ?? ''), ['', 'pending', 'running'], true)) {
                    $later->reset();
                    $later->bindValue(':id', $sessionId, SQLITE3_TEXT);
                    $later->bindValue(':seq', $seq, SQLITE3_INTEGER);
                    $laterRows = @$later->execute();
                    if ($laterRows === false || !is_array($laterRows->fetchArray(SQLITE3_NUM))) break;
                }
                $this->collectOpencode2Facts($toolParts, $handle, $sessionId, $row, $type, $data, (string)($binding['workspacePath'] ?? ''), $tools);
                if ($planned !== null) {
                    $role = 'notice';
                    $text = $planned['text'];
                } elseif ($type === 'user') {
                    $role = 'user';
                    $text = is_string($data['text'] ?? null) ? trim((string)$data['text']) : '';
                    $pictures = self::opencode2UserPictures($handle, $sessionId, (string)($row['id'] ?? ''), $seq);
                    $sent = self::sentFilesIn($text, self::$sentFolder, self::$pictureSettings, (string)$seq);
                    if ($sent !== null) $text = $sent['text'];
                    // Files that are no picture: the message is not dropped (T6).
                    if ($sent === null && $text === '' && $pictures === null && (int)($row['file_count'] ?? 0) > 0) $text = 'A file was attached (not shown here).';
                } elseif ($type === 'assistant') {
                    $finish = $data['finish'] ?? null;
                    $failed = !empty($data['error']);
                    if ((!is_string($finish) || $finish === '') && !$failed) {
                        // Still being written, unless a later message of the person or a later reply shows that it was stopped and left. A
                        // planned message is no proof: it can wait in the conversation while the agent still writes.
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
                        $text = self::opencode2ErrorText($data['error'] ?? null);
                    }
                }
                $text = $text === '' ? '' : self::limitText($text);
                $hasMessage = $planned !== null || $text !== '' || $pictures !== null || $sent !== null;
                if ($messageLimitReached && $hasMessage) break;
                $entrySize = strlen($text) + ($pictures === null ? 0 : self::messageBytes($pictures)) + ($sent === null ? 0 : strlen((string)json_encode($sent['files'])));
                if ($hasMessage && $pageBytes + $entrySize > self::MAX_PAGE_BYTES && $messages !== []) break;
                $position = $seq;
                if (!$hasMessage) continue;
                $messages[] = [
                    'id' => 'opencode2-' . (string)($row['id'] ?? $seq),
                    'role' => $role,
                    'format' => 'text',
                    'text' => $text,
                    'timestamp' => is_int($row['time_created'] ?? null) ? $row['time_created'] : null,
                ] + ($planned !== null ? ['notice' => $planned['notice'] + ($type === 'compaction' ? ['detailId' => 'ocm:' . (string)($row['id'] ?? '')] : [])] : []) + ($pictures ?? []) + ($sent !== null ? ['files' => $sent['files']] : []);
                $anchors[] = ['id' => 'opencode2-' . (string)($row['id'] ?? $seq), 'seq' => $seq];
                $pageBytes += $entrySize;
                if (count($messages) >= $this->pageLimit) $messageLimitReached = true;
            }
            $beforeCursor = null;
            if (!is_array($cursor) && $beforeStart > 0) {
                $beforeCursor = self::encodeCursor('opencode2', $binding, ['before' => $beforeStart, 'position' => $beforeStart]);
            }
            $history = self::historyResult($binding, 'opencode2', $messages, self::encodeCursor('opencode2', $binding, [
                'position' => $position,
            ]), null, $beforeCursor);
            $history['usage'] = $this->opencode2Usage($handle, $sessionId, (string)$db);
            return self::attachToolData($history, self::anchorToolsBySeq($tools, $anchors), 'opencode2');
        } finally {
            $handle->close();
        }
    }

    /** The notice for a reply that ended with an error: the cause in the words of the agent program when it gives one, else a plain line. */
    private static function opencode2ErrorText(mixed $error): string
    {
        // A stop (the Stop button, or the workspace was closed) is not an error. OpenCode 2.6.7 marks it with this type.
        if (is_array($error) && ($error['type'] ?? '') === 'aborted') return 'The agent was stopped before it finished.';
        $cause = is_array($error) ? ($error['message'] ?? ($error['data']['message'] ?? '')) : '';
        $cause = is_string($cause) ? trim((string)preg_replace('/[\s\p{Cc}\p{Cf}]+/u', ' ', $cause)) : '';
        if ($cause === '') return self::OPENCODE2_ERROR_NOTICE;
        $cause = ChatToolSummary::mask($cause);
        if (mb_strlen($cause) > 300) $cause = rtrim(mb_substr($cause, 0, 299)) . '…';
        return 'The agent reply ended with an error: ' . $cause;
    }

    /** The grey line of a row that makes the agent go on with its goal. */
    public const GOAL_CONTINUE_LINE = 'The agent goes on with its goal';

    /**
     * WEB_CHAT_GOAL.md R7: a `synthetic` row of OpenCode 2 with `metadata.source` "goal". A row that carries the objective in <untrusted_objective> is the grey line "Goal set: ..." with the objective. A row that
     * starts "Continue working toward the active goal" is the line GOAL_CONTINUE_LINE. Any other goal row is hidden. The mark in the row decides,
     * never the text alone, so a message of the person stays one. Null: this is no goal row. UNPROVEN names (to check in the live trial): the
     * id field `metadata.goalID` (also read as `goalId`) and the two texts above.
     *
     * @param array<string,mixed> $data
     * @return ?array<string,mixed> a notice (role, text, notice), `['hidden' => true]`, or null
     */
    private static function opencode2GoalNotice(string $type, array $data): ?array
    {
        if ($type !== 'synthetic') return null;
        $meta = is_array($data['metadata'] ?? null) ? $data['metadata'] : [];
        if (($meta['source'] ?? null) !== 'goal') return null;
        $text = is_string($data['text'] ?? null) ? trim((string)$data['text']) : '';
        $objective = preg_match('~<untrusted_objective>\s*(.*?)\s*</untrusted_objective>~s', $text, $m) === 1 ? trim($m[1]) : '';
        $continues = stripos($text, 'Continue working toward the active goal') !== false;
        if ($objective !== '' && !$continues) return AgentNoticeReader::goal(ChatGoalCommand::setLine($objective), self::limitText($objective));
        if ($continues) return AgentNoticeReader::goal(self::GOAL_CONTINUE_LINE, '');
        return ['hidden' => true];
    }

    /**
     * A row of OpenCode 2 that shows as a grey line, or null: a finished compaction, or a planned message ("automation"). Older versions store it as a message of the person, newer ones as
     * a `synthetic` row. The mark in the row decides, never the text, so a message of the person stays one.
     *
     * @param array<string,mixed> $data
     * @return ?array{role:string,text:string,notice:array<string,mixed>}
     */
    private static function opencode2Notice(string $type, array $data): ?array
    {
        if ($type === 'compaction') return ($data['status'] ?? '') === 'completed' ? AgentNoticeReader::compaction(($data['reason'] ?? '') === 'manual') : null;
        if ($type !== 'user' && $type !== 'synthetic') return null;
        $meta = is_array($data['metadata'] ?? null) ? $data['metadata'] : [];
        $automation = $meta['automation'] ?? null;
        $text = is_string($data['text'] ?? null) ? trim((string)$data['text']) : '';
        if (!is_array($automation) || !is_string($automation['id'] ?? null) || $automation['id'] === '' || $text === '') return null;
        return AgentNoticeReader::automation(is_string($automation['name'] ?? null) ? $automation['name'] : '', self::limitText($text));
    }

    /** The query for the tool parts of one message, or null while the part shape is not proven. */
    private function opencode2ToolStatement(\SQLite3 $db): ?\SQLite3Stmt
    {
        if (!$this->opencode2ToolRows) return null;
        $statement = @$db->prepare("SELECT ordinal, type,
            CASE WHEN type='tool' AND json_valid(data) THEN json_remove(data, '\$.state.content') ELSE '{}' END AS data,
            CASE WHEN json_valid(data) THEN json_extract(data, '\$.time.created') END AS created_at,
            CASE WHEN json_valid(data) THEN json_extract(data, '\$.time.completed') END AS completed_at
            , EXISTS (SELECT 1 FROM session_part t WHERE t.message_id = session_part.message_id AND t.type = 'text' AND t.ordinal < session_part.ordinal) AS after_text
            FROM session_part WHERE message_id = :message AND type IN ('reasoning','tool') ORDER BY ordinal LIMIT 100");
        return $statement === false ? null : $statement;
    }

    /** Add the activity rows that belong to one OpenCode 2 record. `_seq` keeps the source order until page anchors exist. */
    private function collectOpencode2Facts(?\SQLite3Stmt $statement, \SQLite3 $db, string $sessionId, array $record, string $type, array $data, string $workspacePath, array &$tools): void
    {
        $messageId = is_string($record['id'] ?? null) ? (string)$record['id'] : '';
        $seq = is_int($record['seq'] ?? null) ? (int)$record['seq'] : 0;
        $time = is_int($record['time_created'] ?? null) ? (int)$record['time_created'] : null;
        if ($type === 'system') {
            $description = is_string($data['description'] ?? null) ? ChatToolSummary::mask((string)$data['description']) : '';
            if ($description !== '') $tools['instructions'][] = $description;
            return;
        }
        if ($type === 'synthetic') {
            $meta = is_array($data['metadata'] ?? null) ? $data['metadata'] : [];
            $source = (string)($meta['source'] ?? '');
            $id = 'ocm:' . $messageId;
            if ($source === 'shell') {
                $state = (string)($meta['state'] ?? $meta['status'] ?? 'done');
                $exitCode = is_numeric($meta['exit'] ?? null) ? (int)$meta['exit'] : null;
                $failed = in_array($state, ['failed', 'error'], true) || ($exitCode !== null && $exitCode !== 0)
                    || (is_string($meta['signal'] ?? null) && $meta['signal'] !== '');
                $title = $failed ? 'A background command failed' : 'A background command finished';
                if ($failed && $exitCode !== null) $title .= ' (exit code ' . $exitCode . ')';
                $tools['rows'][$id] = [
                    'kind' => 'tool', 'id' => $id, 'tool' => 'background', 'title' => $title,
                    'state' => $failed ? 'failed' : 'done', 'detailId' => $id, 'time' => $time,
                    'exitCode' => $exitCode, '_seq' => $seq, '_pos' => $seq,
                ];
            } elseif ($source === 'subagent') {
                $description = is_string($data['description'] ?? null) ? trim((string)$data['description']) : '';
                $title = $description === '' ? 'The helper finished' : 'The helper finished: ' . $description;
                $tools['rows'][$id] = [
                    'kind' => 'tool', 'id' => $id, 'tool' => 'helper', 'title' => ChatToolSummary::mask($title),
                    'state' => in_array((string)($meta['state'] ?? ''), ['failed', 'error'], true) ? 'failed' : 'done',
                    'detailId' => $id, 'time' => $time, '_seq' => $seq, '_pos' => $seq,
                ];
            } elseif (($meta['notice'] ?? null) === 'restart') {
                $tools['rows'][$id] = ['kind' => 'tool', 'id' => $id, 'tool' => 'restart', 'title' => 'The agent goes on after a restart', 'state' => 'done', 'detailId' => $id, 'time' => $time, '_seq' => $seq, '_pos' => $seq];
            }
            return;
        }
        if ($type === 'model-switched') {
            $model = is_string($data['model']['id'] ?? null) ? ChatToolSummary::mask((string)$data['model']['id']) : '';
            $id = 'ocm:' . $messageId;
            $tools['rows'][$id] = ['kind' => 'tool', 'id' => $id, 'tool' => 'model', 'title' => $model !== '' ? 'The model changed to ' . $model : 'The model changed', 'state' => 'done', 'detailId' => $id, 'time' => $time, '_seq' => $seq, '_pos' => $seq];
            return;
        }
        if ($type === 'idle' && in_array((string)($data['outcome'] ?? ''), ['failed', 'interrupted'], true)) {
            $failed = (string)$data['outcome'] === 'failed';
            $id = 'ocm:' . $messageId;
            $tools['rows'][$id] = ['kind' => 'tool', 'id' => $id, 'tool' => $failed ? 'turn_failed' : 'turn_interrupted', 'title' => $failed ? 'The turn failed' : 'The turn was stopped', 'state' => $failed ? 'failed' : 'done', 'detailId' => $id, 'time' => $time, '_seq' => $seq, '_pos' => $seq];
            return;
        }
        if ($type === 'idle') {
            $turn = self::opencode2TurnAtIdle($db, $sessionId, $seq);
            if ($turn !== null) $tools['turns'][] = $turn;
            return;
        }
        if ($type !== 'assistant' || $statement === null || $messageId === '') return;
        $statement->reset();
        $statement->bindValue(':message', $messageId, SQLITE3_TEXT);
        $result = @$statement->execute();
        while ($result !== false && is_array($part = $result->fetchArray(SQLITE3_ASSOC))) {
            $data = json_decode((string)($part['data'] ?? ''), true);
            if (!is_array($data)) continue;
            $ordinal = (int)($part['ordinal'] ?? 0);
            $partType = (string)($part['type'] ?? '');
            $detailId = 'ocp:' . $messageId . ':' . $ordinal;
            $created = self::timeMs($part['created_at'] ?? $data['time']['created'] ?? null);
            $completed = self::timeMs($part['completed_at'] ?? $data['time']['completed'] ?? null);
            $partTime = $created ?? $time;
            if ($partType === 'reasoning') {
                $seconds = $created !== null && $completed !== null ? (int)round(max(0, $completed - $created) / 1000) : 0;
                $title = $seconds > 0 ? 'Thought for ' . $seconds . ' s' : 'Thought';
                $tools['rows'][$detailId] = ['kind' => 'tool', 'id' => $detailId, 'tool' => 'thought', 'title' => $title, 'state' => 'done', 'detailId' => $detailId, 'time' => $partTime, 'durationMs' => $created !== null && $completed !== null ? max(0, $completed - $created) : null, '_seq' => $seq, '_pos' => $seq, '_own' => !empty($part['after_text'])];
                continue;
            }
            $tool = ChatToolSummary::opencode2Part($data, 'opencode2-tool-' . $messageId . '-' . (string)($part['ordinal'] ?? '0'), $workspacePath);
            if ($tool === null) continue;
            $tool['after'] = null;
            $tool['detailId'] = $detailId;
            $tool['time'] = $partTime;
            $tool['_pos'] = $seq;
            $tool['_seq'] = $seq;
            $tool['_own'] = !empty($part['after_text']);
            // The pictures that this tool read: counted here once, not again from the copy in the assistant row.
            $entries = WebChatPictureService::opencode2Entries($db, 'tool', $sessionId, $messageId, (int)($part['ordinal'] ?? 0));
            if ($entries !== []) {
                $tool['pictureCount'] = count($entries);
                $tool['pictures'] = WebChatPictureService::describe($entries, 'tool', $messageId . ':' . (string)($part['ordinal'] ?? 0), self::$pictureSettings, null);
            }
            $tools['rows'][$tool['id']] = $tool;
            $name = strtolower((string)($data['tool'] ?? $data['name'] ?? ''));
            if ($name === 'todowrite' && is_array($data['state']['input'] ?? null)) {
                $plan = ChatToolSummary::tasks('opencode2', ChatToolSummary::claudeTodos($data['state']['input']));
                if ($plan !== null) $tools['tasks'] = $plan;
            }
        }
    }

    /** Find one finished turn from the last idle boundary to this idle row, using session-scoped indexes. */
    private static function opencode2TurnAtIdle(\SQLite3 $db, string $sessionId, int $idleSeq): ?array
    {
        $query = @$db->prepare("SELECT
            (SELECT time_created FROM session_message WHERE session_id=:session AND type IN ('user','synthetic','assistant') AND seq > COALESCE((SELECT MAX(seq) FROM session_message WHERE session_id=:session AND type='idle' AND seq < :idle),0) AND seq <= :idle ORDER BY seq LIMIT 1) AS turn_start,
            (SELECT m.id FROM session_message m WHERE m.session_id=:session AND m.type='assistant' AND m.seq > COALESCE((SELECT MAX(seq) FROM session_message WHERE session_id=:session AND type='idle' AND seq < :idle),0) AND m.seq < :idle AND EXISTS (SELECT 1 FROM session_part p WHERE p.session_id=m.session_id AND p.message_id=m.id AND p.type='text' AND length(trim(COALESCE(json_extract(p.data,'$.text'),''))) > 0) ORDER BY m.seq DESC LIMIT 1) AS reply_id,
            (SELECT data FROM session_message WHERE session_id=:session AND type='assistant' AND seq > COALESCE((SELECT MAX(seq) FROM session_message WHERE session_id=:session AND type='idle' AND seq < :idle),0) AND seq < :idle AND (json_extract(data,'$.tokens.input') IS NOT NULL OR json_extract(data,'$.tokens.output') IS NOT NULL OR json_extract(data,'$.tokens.reasoning') IS NOT NULL) ORDER BY seq DESC LIMIT 1) AS assistant_data,
            (SELECT time_created FROM session_message WHERE session_id=:session AND seq=:idle AND type='idle' LIMIT 1) AS turn_end");
        if ($query === false) return null;
        $query->bindValue(':session', $sessionId, SQLITE3_TEXT);
        $query->bindValue(':idle', $idleSeq, SQLITE3_INTEGER);
        $rows = @$query->execute();
        $row = $rows === false ? false : $rows->fetchArray(SQLITE3_ASSOC);
        $query->close();
        if (!is_array($row) || !is_string($row['reply_id'] ?? null) || $row['reply_id'] === '') return null;
        $start = is_numeric($row['turn_start'] ?? null) ? (int)$row['turn_start'] : null;
        $end = is_numeric($row['turn_end'] ?? null) ? (int)$row['turn_end'] : null;
        $assistant = is_string($row['assistant_data'] ?? null) ? json_decode((string)$row['assistant_data'], true) : null;
        if (!is_array($assistant)) $assistant = [];
        $model = is_string($assistant['model']['id'] ?? null) ? (string)$assistant['model']['id'] : '';
        $provider = is_string($assistant['model']['providerID'] ?? null) ? (string)$assistant['model']['providerID'] : '';
        $tokens = 0;
        foreach (['input', 'output', 'reasoning', 'cache.read', 'cache.write'] as $path) {
            $value = $assistant['tokens'] ?? [];
            foreach (explode('.', $path) as $part) $value = is_array($value) ? ($value[$part] ?? null) : null;
            if (is_numeric($value)) $tokens += max(0, (int)$value);
        }
        return [
            'messageId' => 'opencode2-' . (string)$row['reply_id'],
            'durationMs' => $start !== null && $end !== null ? max(0, $end - $start) : null,
            'model' => $model, 'provider' => $provider,
            'effort' => is_string($assistant['model']['variant'] ?? null) ? (string)$assistant['model']['variant'] : '',
            'tokens' => $tokens,
        ];
    }

    /** The newest assistant usage after the last completed compaction. This query is also used on an empty history poll. */
    private function opencode2Usage(\SQLite3 $db, string $sessionId, string $databasePath): ?array
    {
        $query = @$db->prepare("SELECT json_extract(data,'$.model.id') AS model_id,
            json_extract(data,'$.model.providerID') AS provider_id,
            json_extract(data,'$.model.variant') AS effort,
            json_extract(data,'$.tokens.input') AS token_input,
            json_extract(data,'$.tokens.output') AS token_output,
            json_extract(data,'$.tokens.reasoning') AS token_reasoning,
            json_extract(data,'$.tokens.cache.read') AS token_cache_read,
            json_extract(data,'$.tokens.cache.write') AS token_cache_write
            FROM session_message WHERE session_id=:session AND type='assistant'
            AND seq > COALESCE((SELECT MAX(seq) FROM session_message WHERE session_id=:session AND type='compaction' AND json_extract(data,'$.status')='completed'),0)
            AND (COALESCE(json_extract(data,'$.tokens.input'),0) > 0 OR COALESCE(json_extract(data,'$.tokens.output'),0) > 0 OR COALESCE(json_extract(data,'$.tokens.reasoning'),0) > 0 OR COALESCE(json_extract(data,'$.tokens.cache.read'),0) > 0 OR COALESCE(json_extract(data,'$.tokens.cache.write'),0) > 0)
            ORDER BY seq DESC LIMIT 1");
        if ($query === false) return null;
        $query->bindValue(':session', $sessionId, SQLITE3_TEXT);
        $rows = @$query->execute();
        $row = $rows === false ? false : $rows->fetchArray(SQLITE3_ASSOC);
        $query->close();
        if (!is_array($row)) return null;
        $tokens = 0;
        foreach (['token_input', 'token_output', 'token_reasoning', 'token_cache_read', 'token_cache_write'] as $key) {
            if (is_numeric($row[$key] ?? null)) $tokens += max(0, (int)$row[$key]);
        }
        $model = is_string($row['model_id'] ?? null) ? (string)$row['model_id'] : '';
        $provider = is_string($row['provider_id'] ?? null) ? (string)$row['provider_id'] : '';
        $contextSize = $model !== '' && $provider !== '' ? ($this->contextSizeResolver)($databasePath, $provider . '/' . $model) : null;
        $contextSize = is_int($contextSize) && $contextSize > 0 ? $contextSize : null;
        return [
            'tokens' => $tokens, 'contextSize' => $contextSize,
            'percentUsed' => $contextSize !== null ? (int)round($tokens / $contextSize * 100) : null,
            'model' => $model, 'provider' => $provider,
            'effort' => is_string($row['effort'] ?? null) ? (string)$row['effort'] : '',
        ];
    }

    /**
     * A step follows the last message of the page that has a lower seq. One message can hold a text and then its commands:
     * such a step (`_own`) follows the text of its own message.
     *
     * @param list<array{id:string,seq:int}> $anchors the messages of the page, oldest first
     */
    private static function anchorToolsBySeq(array $tools, array $anchors): array
    {
        foreach ($tools['rows'] as $id => $row) {
            $after = null;
            foreach ($anchors as $anchor) {
                if ($anchor['seq'] < (int)($row['_seq'] ?? 0) + (empty($row['_own']) ? 0 : 1)) $after = $anchor['id'];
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

    /**
     * The row query of OpenCode 2 messages. The pictures of a person (`files`) and the copy of the tool content in an assistant
     * row leave the row inside SQLite, so PHP never loads a picture for a history page (WEB_CHAT_PICTURES.md).
     */
    private static function opencode2RowStatement(\SQLite3 $db, bool $backward): \SQLite3Stmt|false
    {
        $statement = @$db->prepare(self::opencode2RowSql($backward, true));
        return $statement !== false ? $statement : @$db->prepare(self::opencode2RowSql($backward, false));
    }

    /**
     * The row query of OpenCode 2. The inner query picks the seq values from the index (session_id, seq) and limits them. Only
     * then does the outer query read `data` of those rows, so the JSON of older rows is never parsed (security review T7).
     * `file_count` is the number of `files` of a user row (T6).
     */
    public static function opencode2RowSql(bool $backward, bool $withJson): string
    {
        $data = $withJson
            ? "CASE WHEN NOT json_valid(m.data) THEN m.data WHEN m.type = 'user' THEN json_remove(m.data, '\$.files') WHEN m.type = 'assistant' THEN json_remove(m.data, '\$.content') ELSE m.data END"
            : 'm.data';
        $count = $withJson ? "CASE WHEN m.type = 'user' AND json_valid(m.data) THEN json_array_length(m.data, '\$.files') END" : 'NULL';
        $where = $backward ? 'seq < :before' : 'seq > :after';
        $order = $backward ? 'DESC' : 'ASC';
        return "SELECT m.id, m.type, m.seq, m.time_created, {$data} AS data, {$count} AS file_count"
            . " FROM (SELECT id, seq FROM session_message WHERE session_id = :id AND {$where} ORDER BY seq {$order} LIMIT :limit) s"
            . " JOIN session_message m ON m.id = s.id ORDER BY s.seq {$order}";
    }

    /** The OpenCode 2 rows that the chat reader can show as messages or grey notices. */
    private static function opencode2VisibleRowPredicate(string $alias): string
    {
        $type = $alias . '.type';
        $id = $alias . '.id';
        $data = $alias . '.data';
        $valid = "json_valid({$data})";
        $extract = static fn(string $path): string => "CASE WHEN {$valid} THEN json_extract({$data}, '{$path}') END";
        $text = $extract('$.text');
        $automationId = $extract('$.metadata.automation.id');
        $metadataSource = $extract('$.metadata.source');
        $finish = $extract('$.finish');
        $error = $extract('$.error');
        $errorType = "CASE WHEN {$valid} THEN json_type({$data}, '$.error') END";
        $goalStartTag = '<untrusted_objective>';
        $goalEndTag = '</untrusted_objective>';
        $goalStart = "instr({$text}, '{$goalStartTag}')";
        $goalEnd = "instr({$text}, '{$goalEndTag}')";
        $contentStart = '(' . $goalStart . ' + ' . strlen($goalStartTag) . ')';
        $contentLength = '(' . $goalEnd . ' - ' . $contentStart . ')';
        $goalObjective = "({$goalStart} > 0 AND {$goalEnd} > {$contentStart} AND length(trim(substr({$text}, {$contentStart}, {$contentLength}))) > 0)";
        $goalContinue = "instr(lower({$text}), 'continue working toward the active goal') > 0";
        $automation = "(({$type} = 'user' OR {$type} = 'synthetic') AND {$valid}"
            . " AND typeof({$automationId}) = 'text' AND length({$automationId}) > 0"
            . " AND typeof({$text}) = 'text' AND length(trim({$text})) > 0)";
        $goal = "({$type} = 'synthetic' AND {$valid} AND {$metadataSource} = 'goal' AND ({$goalContinue} OR {$goalObjective}))";
        $files = "CASE WHEN {$valid} THEN json_array_length({$data}, '$.files') END";
        $user = "({$type} = 'user' AND {$valid} AND ((typeof({$text}) = 'text' AND length(trim({$text})) > 0) OR {$files} > 0))";
        $assistantText = "EXISTS (SELECT 1 FROM session_part p WHERE p.message_id = {$id} AND p.type = 'text' AND json_valid(p.data)"
            . " AND typeof(json_extract(p.data, '$.text')) = 'text' AND length(trim(json_extract(p.data, '$.text'))) > 0)";
        $assistantError = "({$finish} = 'error' OR ({$errorType} = 'text' AND {$error} <> '') OR ({$errorType} IN ('integer', 'real') AND {$error} <> 0)"
            . " OR {$errorType} = 'true' OR ({$errorType} IN ('object', 'array') AND {$error} NOT IN ('{}', '[]')))";
        $assistant = "({$type} = 'assistant' AND {$valid} AND ({$assistantText} OR {$assistantError}))";
        $synthetic = "({$automation} OR {$goal})";
        $compactionStatus = $extract('$.status');
        $compaction = "({$type} = 'compaction' AND {$valid} AND {$compactionStatus} = 'completed')";
        return "({$user} OR {$assistant} OR {$synthetic} OR {$compaction})";
    }

    /**
     * The picture fields of one OpenCode 2 user message, or null when it has none.
     *
     * @return ?array{pictureCount:int,pictures:list<array<string,mixed>>}
     */
    private static function opencode2UserPictures(\SQLite3 $db, string $sessionId, string $rowId, int $seq): ?array
    {
        if ($rowId === '') return null;
        try {
            $entries = WebChatPictureService::opencode2Entries($db, 'message', $sessionId, $rowId, 0);
        } catch (\Throwable) {
            return null;
        }
        if ($entries === []) return null;
        return ['pictureCount' => count($entries), 'pictures' => WebChatPictureService::describe($entries, 'message', (string)$seq, self::$pictureSettings, null)];
    }

    /**
     * True when the OpenCode 2 session of the binding is the session of this workspace: it exists, its folder is the folder
     * of the workspace, and it is no sub-agent session. The picture route uses the same rule as the readers.
     *
     * @param array<string,mixed> $binding
     */
    public static function opencode2SessionMatches(\SQLite3 $db, array $binding): bool
    {
        $sessionId = (string)($binding['conversationId'] ?? '');
        if ($sessionId === '') return false;
        $statement = @$db->prepare('SELECT directory, parent_id FROM session_v2 WHERE id = :id LIMIT 1');
        if ($statement === false) return false;
        $statement->bindValue(':id', $sessionId, SQLITE3_TEXT);
        $result = @$statement->execute();
        $row = $result === false ? false : $result->fetchArray(SQLITE3_ASSOC);
        if (!is_array($row)) return false;
        $folders = array_map([self::class, 'normalisePath'], TerminalService::opencodeFolderForms((string)($binding['workspacePath'] ?? '')));
        $parent = $row['parent_id'] ?? null;
        return in_array(self::normalisePath((string)($row['directory'] ?? '')), $folders, true) && !(is_string($parent) && $parent !== '');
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
     * @return array<string,mixed>
     */
    private static function emptyTools(): array
    {
        return ['rows' => [], 'states' => [], 'tasks' => null, 'usageRows' => [], 'turns' => [], 'instructions' => [], 'turnRows' => []];
    }

    /** @return array<string,mixed> */
    private static function takeTools(array &$result): array
    {
        $tools = is_array($result['_tools'] ?? null) ? $result['_tools'] : self::emptyTools();
        unset($result['_tools']);
        return $tools;
    }

    /**
     * Take the block of sent files off the end of the words of a person (WEB_CHAT_ADD_MENU.md, "What the person sees afterwards").
     * The block counts only in the exact form that WebChatFileService::block() writes, only for files in `chat-files` of this
     * workspace folder. Any other text gives null and stays as it is. A file row has a name, never a path of the server.
     *
     * @param array{pictures:bool,files:bool,agent:bool} $settings
     * @return ?array{text:string,files:list<array{index:int,hint:string,name:string,picture:bool,where:string,state:string}>}
     */
    public static function sentFilesIn(string $text, string $folder, array $settings, string $hint = ''): ?array
    {
        if ($folder === '' || $text === '' || !str_contains($text, WebChatFileService::BLOCK_HEADER)) return null;
        $forms = [rtrim($folder, '/')];
        try {
            $pool = PoolPathService::resolvePoolPath($folder);
            if (is_string($pool) && $pool !== '' && !in_array(rtrim($pool, '/'), $forms, true)) $forms[] = rtrim($pool, '/');
        } catch (\Throwable $e) {
            // The other form of the folder is optional.
        }
        $service = new WebChatFileService();
        foreach ($forms as $form) {
            $parsed = $service->parseBlock($text, $form);
            if ($parsed === null) continue;
            $files = [];
            foreach ($parsed['files'] as $index => $file) {
                $stored = (string)$file['stored'];
                $info = @lstat($form . '/' . WebChatFileService::FOLDER . '/' . $stored);
                $there = is_array($info) && ($info['mode'] & 0170000) === 0100000;
                $state = !$there ? 'gone' : ((!empty($file['picture']) && (empty($settings['pictures']) || empty($settings['files']))) ? 'off' : 'ok');
                $files[] = [
                    'index' => (int)$index,
                    // The place of the message for the picture route: the same hint as for a picture of the same message.
                    'hint' => $hint,
                    'name' => (string)preg_replace('/^\d{8}-\d{6}-[0-9a-f]{4}-/', '', $stored),
                    'picture' => !empty($file['picture']),
                    'where' => WebChatFileService::FOLDER . '/' . $stored,
                    'state' => $state,
                ];
            }
            return ['text' => trim((string)$parsed['text']), 'files' => $files];
        }
        return null;
    }

    /** A message time as milliseconds: a number is taken as it is, an ISO text is read. Null when there is no usable time. */
    private static function timeMs($value): ?int
    {
        if (is_int($value)) return $value > 0 ? $value : null;
        if (!is_string($value) || $value === '') return null;
        $seconds = strtotime($value);
        return $seconds === false ? null : $seconds * 1000;
    }

    /**
     * The sent files of one Claude row, for the picture route: the message id, its file rows and its time. Null when the row is
     * no visible message of a person with a block. It uses the same function as the history, so a hint reaches only what the chat shows.
     *
     * @param array<string,mixed> $row
     * @return ?array{id:string,files:list<array<string,mixed>>,timeMs:?int}
     */
    public static function claudeSentFiles(array $row, int $offset, string $folder): ?array
    {
        $message = self::claudeMessage($row, $offset, $folder);
        if ($message === null || $message['role'] !== 'user' || empty($message['files'])) return null;
        return ['id' => $message['id'], 'files' => $message['files'], 'timeMs' => self::timeMs($message['timestamp'] ?? null)];
    }

    /**
     * The sent files of one Codex item, for the picture route.
     *
     * @param array<string,mixed> $item
     * @return ?array{id:string,files:list<array<string,mixed>>,timeMs:?int}
     */
    public static function codexSentFiles(array $item, string $folder): ?array
    {
        $message = self::codexMessage($item, '', $folder);
        if ($message === null || $message['role'] !== 'user' || empty($message['files'])) return null;
        return ['id' => $message['id'], 'files' => $message['files'], 'timeMs' => self::timeMs($message['timestamp'] ?? null)];
    }

    /**
     * The sent files of one OpenCode 2 user message, for the picture route.
     *
     * @return ?array{id:string,files:list<array<string,mixed>>,timeMs:?int}
     */
    public static function opencode2SentFiles(\SQLite3 $db, string $sessionId, string $rowId, string $folder): ?array
    {
        $statement = @$db->prepare("SELECT json_extract(data, '\$.text'), time_created FROM session_message WHERE id = :id AND session_id = :sid AND type = 'user'");
        if ($statement === false) return null;
        $statement->bindValue(':id', $rowId, SQLITE3_TEXT);
        $statement->bindValue(':sid', $sessionId, SQLITE3_TEXT);
        $result = @$statement->execute();
        $row = $result === false ? false : $result->fetchArray(SQLITE3_NUM);
        if (!is_array($row) || !is_string($row[0])) return null;
        $sent = self::sentFilesIn(trim($row[0]), $folder, self::$pictureSettings);
        return $sent === null ? null : ['id' => 'opencode2-' . $rowId, 'files' => $sent['files'], 'timeMs' => self::timeMs($row[1] ?? null)];
    }
    /** The size of a message on a page: its text and its picture entries (security review S10). @param array<string,mixed> $message */
    private static function messageBytes(array $message): int
    {
        $bytes = strlen((string)($message['text'] ?? ''));
        if (isset($message['pictures']) && is_array($message['pictures'])) $bytes += strlen((string)json_encode($message['pictures']));
        if (isset($message['files']) && is_array($message['files'])) $bytes += strlen((string)json_encode($message['files']));
        return $bytes;
    }

    /** The newer read wins for every id and for the plan. */
    private static function mergeTools(array $a, array $b): array
    {
        foreach ($b['rows'] as $id => $row) $a['rows'][$id] = $row;
        foreach ($b['states'] as $id => $state) $a['states'][$id] = $state;
        if ($b['tasks'] !== null) $a['tasks'] = $b['tasks'];
        foreach (['usageRows', 'turns', 'instructions', 'turnRows'] as $key) $a[$key] = array_merge($a[$key] ?? [], $b[$key] ?? []);
        return $a;
    }

    /** Drop the steps that sit before a position (they belong to an older page). */
    private static function toolsFrom(array $tools, int $position): array
    {
        $tools['rows'] = array_filter($tools['rows'], static fn(array $row): bool => (int)($row['_pos'] ?? $position) >= $position);
        $tools['states'] = array_filter($tools['states'], static fn(array $state): bool => (int)($state['pos'] ?? $position) >= $position);
        $tools['usageRows'] = array_values(array_filter($tools['usageRows'] ?? [], static fn(array $fact): bool => (int)($fact['pos'] ?? $position) >= $position));
        $tools['turnRows'] = array_values(array_filter($tools['turnRows'] ?? [], static fn(array $fact): bool => (int)($fact['pos'] ?? $position) >= $position));
        return $tools;
    }

    /** Keep the prompt and assistant times needed for Claude turn duration. Tool-result rows never reach this method.
     * @param array<string,mixed> $row @param array<string,mixed> $message
     */
    private static function collectClaudeTurnRow(array $row, int $position, array $message, array &$tools): void
    {
        $role = (string)($message['role'] ?? '');
        if (!in_array($role, ['user', 'assistant'], true)) return;
        $tools['turnRows'][] = [
            'role' => $role, 'messageId' => (string)($message['id'] ?? ''),
            'time' => is_string($row['timestamp'] ?? null) ? (string)$row['timestamp'] : null,
            'pos' => $position,
        ];
    }

    /**
     * Claude Code writes the time of a finished turn in a `turn_duration` row. Its parent is the last reply, or the row of a
     * stop hook whose parent is the last reply.
     *
     * @param array<string,mixed> $row
     */
    private static function collectClaudeTurnEnd(array $row, int $position, array &$tools): void
    {
        $subtype = (string)($row['subtype'] ?? '');
        $parent = is_string($row['parentUuid'] ?? null) ? $row['parentUuid'] : '';
        if ($subtype === 'stop_hook_summary' && is_string($row['uuid'] ?? null)) {
            $tools['turnRows'][] = ['role' => 'link', 'uuid' => $row['uuid'], 'parent' => $parent, 'pos' => $position];
        } elseif ($subtype === 'turn_duration' && is_numeric($row['durationMs'] ?? null)) {
            $tools['turnRows'][] = ['role' => 'end', 'parent' => $parent, 'durationMs' => max(0, (int)$row['durationMs']), 'pos' => $position];
        }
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
        if ($type === 'system' && (string)($row['subtype'] ?? '') === 'compact_boundary') return;
        if ($type === 'system') self::collectClaudeTurnEnd($row, $position, $tools);
        $content = is_array($row['message'] ?? null) ? ($row['message']['content'] ?? null) : null;
        if ($type === 'assistant') {
            $usageMessageId = is_string($row['uuid'] ?? null) && $row['uuid'] !== '' ? (string)$row['uuid'] : 'claude-' . $position;
            $usage = self::claudeActivityUsage($row, $usageMessageId, $position);
            if ($usage !== null) $tools['usageRows'][] = $usage;
        }
        if (!is_array($content) || !in_array($type, ['assistant', 'user'], true)) return;
        $time = is_string($row['timestamp'] ?? null) ? substr((string)$row['timestamp'], 0, 64) : null;
        $grouped = null;
        foreach ($content as $ordinal => $block) {
            if (!is_array($block)) continue;
            $blockType = (string)($block['type'] ?? '');
            if ($type === 'assistant' && $blockType === 'thinking' && is_int($ordinal) && !self::claudeIsUpdate($row, $block)) {
                $id = 'cla-th:' . $position . ':' . $ordinal;
                $tools['rows'][$id] = ['kind' => 'tool', 'id' => $id, 'tool' => 'thought', 'title' => 'Thought', 'state' => 'done', 'detailId' => $id, 'time' => $time, 'after' => $after, '_pos' => $position];
            }
            if ($type === 'assistant' && $blockType === 'tool_use') {
                $tool = ChatToolSummary::claudeToolUse($block, $workspacePath);
                if ($tool === null) continue;
                $tool['after'] = $after;
                $tool['time'] = $time;
                $tool['detailId'] = 'cla:' . $position . ':' . (string)$tool['id'];
                $tool['_pos'] = $position;
                $tools['rows'][$tool['id']] = $tool;
                if (($block['name'] ?? '') === 'TodoWrite' && is_array($block['input'] ?? null)) {
                    $plan = ChatToolSummary::tasks('claude', ChatToolSummary::claudeTodos($block['input']));
                    if ($plan !== null) $tools['tasks'] = $plan;
                }
            } elseif ($type === 'user' && $blockType === 'tool_result') {
                $state = ChatToolSummary::claudeToolResult($block);
                if ($state !== null) {
                    $earlier = $tools['states'][$state['id']] ?? null;
                    $tools['states'][$state['id']] = ['state' => $state['state'], 'pos' => $position];
                    // The pictures of the row for this tool id. The list and the count come from the same function as the route uses,
                    // so an index means the same picture (never the copy in `toolUseResult`). A later result without a picture keeps
                    // the pictures of an earlier result (security review S7).
                    $grouped ??= WebChatPictureService::claudeToolEntriesById($row);
                    $entries = $grouped[$state['id']] ?? [];
                    if ($entries !== []) {
                        $tools['states'][$state['id']]['pictureCount'] = count($entries);
                        $tools['states'][$state['id']]['pictures'] = WebChatPictureService::describe($entries, 'tool', (string)$position, self::$pictureSettings, null);
                    } elseif (is_array($earlier) && isset($earlier['pictures'])) {
                        $tools['states'][$state['id']]['pictureCount'] = $earlier['pictureCount'];
                        $tools['states'][$state['id']]['pictures'] = $earlier['pictures'];
                    }
                }
            }
        }
    }

    /** @param array<string,mixed> $row @return ?array<string,mixed> */
    private static function claudeActivityUsage(array $row, ?string $messageId, int $position): ?array
    {
        $message = is_array($row['message'] ?? null) ? $row['message'] : [];
        $usage = is_array($message['usage'] ?? null) ? $message['usage'] : [];
        $asInt = static fn(mixed $value): ?int => is_numeric($value) ? max(0, (int)$value) : null;
        $tokens = 0;
        foreach (['input_tokens', 'output_tokens', 'reasoning_tokens', 'cache_read_input_tokens', 'cache_creation_input_tokens'] as $key) {
            $tokens += $asInt($usage[$key] ?? null) ?? 0;
        }
        $contextSize = $asInt($message['modelContextWindow'] ?? $row['modelContextWindow'] ?? $usage['modelContextWindow'] ?? null);
        $durationMs = $asInt($row['durationMs'] ?? $message['durationMs'] ?? $usage['durationMs'] ?? $row['duration'] ?? $message['duration'] ?? $usage['duration'] ?? null);
        if ($tokens === 0 && ($contextSize === null || $contextSize === 0) && $durationMs === null) return null;
        $model = $message['model'] ?? $row['model'] ?? '';
        return [
            'id' => 'cla-use:' . $position, 'kind' => 'usage', 'messageId' => $messageId ?? '',
            'model' => is_string($model) ? $model : '', 'provider' => '',
            'effort' => is_string($row['effort'] ?? $message['effort'] ?? null) ? (string)($row['effort'] ?? $message['effort']) : '',
            'tokens' => $tokens, 'contextSize' => $contextSize !== null && $contextSize > 0 ? $contextSize : null,
            'durationMs' => $durationMs,
        ];
    }

    /**
     * Put the collected tool rows and the plan on a history page. A state for a step that is not on this page goes out
     * as an update row (an id, an empty title and a state), so the page can finish a step that it showed earlier. At
     * most 300 rows go out (the newest), and the text and the rows together stay inside the page size limit.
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
            if ($source === 'claude' && is_int($row['_pos'] ?? null)) {
                if (!is_string($row['detailId'] ?? null)) $row['detailId'] = 'cla:' . $row['_pos'] . ':' . (string)$id;
            }
            unset($row['_pos'], $row['_seq'], $row['_own']);
            if (isset($states[$id])) {
                $row['state'] = $states[$id]['state'];
                if (isset($states[$id]['pictures'])) {
                    $row['pictureCount'] = $states[$id]['pictureCount'];
                    $row['pictures'] = $states[$id]['pictures'];
                }
                unset($states[$id]);
            }
            $rows[] = $row;
        }
        foreach ($states as $id => $state) {
            $update = ['kind' => 'tool', 'id' => (string)$id, 'title' => '', 'state' => $state['state']];
            if (isset($state['pictures'])) {
                $update['pictureCount'] = $state['pictureCount'];
                $update['pictures'] = $state['pictures'];
            }
            $rows[] = $update;
        }
        if (count($rows) > self::MAX_TOOL_ROWS) $rows = array_slice($rows, -self::MAX_TOOL_ROWS);
        $bytes = 0;
        foreach ($result['messages'] ?? [] as $message) $bytes += self::messageBytes($message);
        foreach ($rows as $row) $bytes += ChatToolSummary::rowBytes($row);
        while ($rows !== [] && $bytes > self::MAX_PAGE_BYTES) {
            $bytes -= ChatToolSummary::rowBytes((array)array_shift($rows));
        }
        if ($rows !== []) $result['tools'] = $rows;
        if (is_array($tools['tasks'] ?? null)) $result['tasks'] = $tools['tasks'];
        if (is_array($tools['turns'] ?? null) && $tools['turns'] !== []) $result['turns'] = array_values($tools['turns']);
        if (is_array($tools['instructions'] ?? null) && $tools['instructions'] !== []) $result['instructions'] = array_values(array_unique($tools['instructions']));
        if ($source === 'claude') {
            $claudeTurns = self::claudeTurns($tools['turnRows'] ?? [], $tools['usageRows'] ?? []);
            if ($claudeTurns !== []) $result['turns'] = $claudeTurns;
        } elseif ($source === 'codex') {
            $codexTurns = self::codexTurns($tools['usageRows'] ?? []);
            if ($codexTurns !== []) $result['turns'] = $codexTurns;
        }
        if (in_array($source, ['claude', 'codex'], true)) {
            $usage = self::lastUsage($tools['usageRows'] ?? []);
            if ($usage !== null) $result['usage'] = $usage;
        }
        return $result;
    }

    /** @param list<array<string,mixed>> $rows @param list<array<string,mixed>> $usageRows @return list<array<string,mixed>> */
    private static function claudeTurns(array $rows, array $usageRows): array
    {
        usort($rows, static fn(array $a, array $b): int => (int)($a['pos'] ?? 0) <=> (int)($b['pos'] ?? 0));
        $usageByMessage = [];
        foreach ($usageRows as $usage) if (is_string($usage['messageId'] ?? null)) $usageByMessage[(string)$usage['messageId']] = $usage;
        $turns = [];
        $start = null;
        $lastReply = null;
        $lastUsage = null;
        $links = [];
        $ended = false;
        foreach ($rows as $row) {
            if (($row['role'] ?? '') === 'link') {
                $links[(string)$row['uuid']] = (string)$row['parent'];
            } elseif (($row['role'] ?? '') === 'end') {
                $ended = true;
                $parent = (string)$row['parent'];
                if ($lastReply !== null) $turns[] = ['durationMs' => (int)$row['durationMs']] + self::claudeTurn($start, $lastReply, $lastUsage);
                // The reply came in an earlier answer to the page: only the time is new.
                elseif (($links[$parent] ?? $parent) !== '') $turns[] = ['messageId' => $links[$parent] ?? $parent, 'durationMs' => (int)$row['durationMs']];
                $lastReply = null;
                $lastUsage = null;
                $start = null;
            } elseif (($row['role'] ?? '') === 'user') {
                if ($lastReply !== null) $turns[] = self::claudeTurn($start, $lastReply, $lastUsage);
                $lastReply = null;
                $lastUsage = null;
                $start = is_string($row['time'] ?? null) ? (string)$row['time'] : null;
            } elseif (($row['role'] ?? '') === 'assistant' && is_string($row['messageId'] ?? null) && $row['messageId'] !== '') {
                $lastReply = $row;
                $lastUsage = $usageByMessage[(string)($row['messageId'] ?? '')] ?? null;
            }
        }
        // This Claude Code writes the end of each turn, and the last turn has no end yet: it still runs, so it has no time.
        if ($lastReply !== null && !$ended) $turns[] = self::claudeTurn($start, $lastReply, $lastUsage);
        return $turns;
    }

    /** @param array<string,mixed> $reply @param ?array<string,mixed> $usage @return array<string,mixed> */
    private static function claudeTurn(?string $start, array $reply, ?array $usage): array
    {
        $startMs = $start !== null ? self::timeMs($start) : null;
        $endMs = is_string($reply['time'] ?? null) ? self::timeMs($reply['time']) : null;
        return [
            'messageId' => (string)($reply['messageId'] ?? ''),
            'durationMs' => $startMs !== null && $endMs !== null ? max(0, $endMs - $startMs) : null,
            'model' => is_string($usage['model'] ?? null) ? $usage['model'] : '',
            'effort' => is_string($usage['effort'] ?? null) ? $usage['effort'] : '',
            'tokens' => max(0, (int)($usage['tokens'] ?? 0)),
        ];
    }

    /** @param list<array<string,mixed>> $usageRows @return ?array<string,mixed> */
    private static function lastUsage(array $usageRows): ?array
    {
        if ($usageRows === []) return null;
        $usage = $usageRows[count($usageRows) - 1];
        $context = is_int($usage['contextSize'] ?? null) && $usage['contextSize'] > 0 ? (int)$usage['contextSize'] : null;
        $tokens = max(0, (int)($usage['tokens'] ?? 0));
        return [
            'tokens' => $tokens, 'contextSize' => $context,
            'percentUsed' => $context !== null ? (int)round($tokens / $context * 100) : null,
            'model' => is_string($usage['model'] ?? null) ? (string)$usage['model'] : '',
            'provider' => is_string($usage['provider'] ?? null) ? (string)$usage['provider'] : '',
            'effort' => is_string($usage['effort'] ?? null) ? (string)$usage['effort'] : '',
        ];
    }

    /** @param list<array<string,mixed>> $usageRows @return list<array<string,mixed>> */
    private static function codexTurns(array $usageRows): array
    {
        $byMessage = [];
        foreach ($usageRows as $usage) {
            $messageId = is_string($usage['messageId'] ?? null) ? (string)$usage['messageId'] : '';
            if ($messageId === '' || !is_int($usage['durationMs'] ?? null)) continue;
            $byMessage[$messageId] = [
                'messageId' => $messageId, 'durationMs' => max(0, (int)$usage['durationMs']),
                'model' => is_string($usage['model'] ?? null) ? (string)$usage['model'] : '',
                'effort' => is_string($usage['effort'] ?? null) ? (string)$usage['effort'] : '',
                'tokens' => max(0, (int)($usage['tokens'] ?? 0)),
            ];
        }
        return array_values($byMessage);
    }

    /**
     * The prompt of a message that a person sent while the agent worked (#1443). Claude Code stores it as an
     * `attachment` row of type `queued_command`. It counts as a message of the person only when all three marks are
     * there: command mode `prompt`, origin kind `human` and `humanTurn` true. Any other row gives null.
     *
     * @param array<string,mixed> $row
     * @return array{0:bool,1:mixed} Whether it is a queued message of a person, and its prompt (text or blocks).
     */
    private static function queuedPersonPrompt(array $row): array
    {
        $attachment = $row['attachment'] ?? null;
        if (!is_array($attachment) || ($attachment['type'] ?? null) !== 'queued_command') return [false, null];
        if (($attachment['commandMode'] ?? null) !== 'prompt') return [false, null];
        $origin = $attachment['origin'] ?? null;
        if (!is_array($origin) || ($origin['kind'] ?? null) !== 'human') return [false, null];
        if (($attachment['humanTurn'] ?? null) !== true) return [false, null];
        return [true, $attachment['prompt'] ?? null];
    }

    /**
     * WEB_CHAT_GOAL.md R7: the grey line for a row of Claude Code that belongs to /goal, or null when it does not, or false for a row of /goal
     * that shows nothing. A row `<command-name>/goal</command-name>` with `<command-args>`: "Goal set: ..." for a goal text; for `clear` the
     * answer row decides. A row `<local-command-stdout>` that starts "Goal cleared" gives "Goal cleared", "No goal" gives "There is no goal set",
     * and any other answer of the command is hidden. UNPROVEN (live trial): the exact words of the answers.
     *
     * @param array<string,mixed> $row
     * @return array<string,mixed>|false|null
     */
    private static function claudeGoalNotice(array $row)
    {
        $message = is_array($row['message'] ?? null) ? $row['message'] : [];
        $content = $message['content'] ?? null;
        $raw = self::firstText($content);
        // The end of the tag is looked for in the whole text; only what is shown is cut (a goal can be longer than 4000 bytes).
        $raw = ltrim($raw);
        if (preg_match('~^<command-name>\s*/goal\s*</command-name>~', substr($raw, 0, 4000)) === 1) {
            $args = preg_match('~<command-args>(.*?)</command-args>~s', $raw, $m) === 1 ? trim($m[1]) : '';
            $parsed = ChatGoalCommand::parse('/goal ' . $args);
            if ($parsed['sub'] === 'set') return AgentNoticeReader::goal(ChatGoalCommand::setLine($parsed['objective']), self::limitText($parsed['objective']));
            return false;
        }
        $raw = substr($raw, 0, 4000);
        if (preg_match('~^<local-command-stdout>\s*(.{0,200})~s', $raw, $m) === 1) {
            $out = trim($m[1]);
            if (preg_match('~^Goal cleared~i', $out) === 1) return AgentNoticeReader::goal(ChatGoalCommand::actionLine('clear'));
            if (preg_match('~^No goal\b~i', $out) === 1) return AgentNoticeReader::goal('There is no goal set');
            if (preg_match('~^Goal (set|updated|paused|resumed)\b~i', $out) === 1) return false;
        }
        return null;
    }

    /** The first text of the content of a row, or ''. @param mixed $content */
    private static function firstText($content): string
    {
        if (is_string($content)) return $content;
        foreach (is_array($content) ? $content : [] as $part) {
            if (is_array($part) && ($part['type'] ?? '') === 'text' && is_string($part['text'] ?? null)) return (string)$part['text'];
            if (is_string($part)) return $part;
        }
        return '';
    }

    /**
     * Claude Code saves many of its short messages to the person as a "thinking" block, in a row with thinkingDisplay "updates" (seen in 2.1.357).
     * The Claude app shows them as text, so the chat does too. True for such a block with words in it.
     *
     * @param array<string,mixed> $row
     * @param mixed $block
     */
    private static function claudeIsUpdate(array $row, $block): bool
    {
        return ($row['thinkingDisplay'] ?? '') === 'updates' && is_array($block) && ($block['type'] ?? '') === 'thinking'
            && is_string($block['thinking'] ?? null) && trim($block['thinking']) !== '';
    }

    /** Convert one Claude user or assistant row (or a queued message of a person) to plain text. */
    private static function claudeMessage(array $row, int $offset, ?string $folder = null): ?array
    {
        $role = (string)($row['type'] ?? '');
        if ($role === 'system' && ($row['subtype'] ?? '') === 'compact_boundary' && empty($row['isSidechain'])) {
            $note = AgentNoticeReader::compaction(($row['compactMetadata']['trigger'] ?? '') === 'manual');
            if (is_array($note['notice'] ?? null)) $note['notice']['detailId'] = 'cla:' . $offset . ':compact';
            return ['id' => is_string($row['uuid'] ?? null) && $row['uuid'] !== '' ? (string)$row['uuid'] : 'claude-' . $offset, 'format' => 'text',
                'timestamp' => is_string($row['timestamp'] ?? null) ? substr((string)$row['timestamp'], 0, 64) : null] + $note;
        }
        // WEB_CHAT_GOAL.md R7: the rows of the command /goal become one grey line. They are internal rows, so this runs before the filter below.
        if ($role === 'user' && empty($row['isSidechain'])) {
            $goal = self::claudeGoalNotice($row);
            if ($goal === false) return null;
            // #1556: an event of background work is a grey line, too.
            if ($goal === null) {
                $events = ChatBackgroundEvents::parse(self::firstText($row['message']['content'] ?? null));
                if ($events !== []) $goal = AgentNoticeReader::background($events);
            }
            if ($goal !== null) {
                return ['id' => is_string($row['uuid'] ?? null) && $row['uuid'] !== '' ? (string)$row['uuid'] : 'claude-' . $offset, 'format' => 'text',
                    'timestamp' => is_string($row['timestamp'] ?? null) ? substr((string)$row['timestamp'], 0, 64) : null] + $goal;
            }
        }
        $queuedPrompt = null;
        if ($role === 'attachment') {
            [$isQueued, $queuedPrompt] = self::queuedPersonPrompt($row);
            if (!$isQueued) return null;
            $role = 'user';
        }
        if (!in_array($role, ['user', 'assistant'], true)) return null;
        // #1397: internal Claude rows are not real person messages.
        if (!empty($row['isMeta']) || !empty($row['isSidechain']) || !empty($row['isCompactSummary'])) return null;

        $message = is_array($row['message'] ?? null) ? $row['message'] : [];
        $content = $queuedPrompt ?? ($message['content'] ?? null);
        if ($role === 'assistant' && is_array($content)) {
            $content = array_map(static fn($block) => self::claudeIsUpdate($row, $block) ? ['type' => 'text', 'text' => $block['thinking']] : $block, $content);
        }
        // Each text block of a user row is checked alone: only the internal blocks are dropped, and a block that a person
        // typed stays (#1437). A skipped value gives its first bytes to the check, so internal text of any size is dropped.
        $text = self::textContent($content, false, $role === 'user');
        $pictures = $role === 'user' ? self::countPictures($content) : 0;
        // The block that the plugin wrote for the files of this workspace leaves the text and becomes `files`.
        $sent = $role === 'user' ? self::sentFilesIn($text, $folder ?? self::$sentFolder, self::$pictureSettings, (string)$offset) : null;
        if ($sent !== null) $text = $sent['text'];

        if ($role === 'user' && $sent === null) {
            // #1397: tool-result rows are not person messages.
            if ($text === '' && self::contentHasToolResult($content)) return null;
            // A file that is not a picture keeps a plain note. A picture is counted (pictureCount) and the page draws it.
            if ($text === '' && $pictures === 0 && self::contentHasAttachment($content)) {
                $text = self::FILE_ATTACHED_NOTE;
            }
        }

        if ($text === '' && $pictures === 0 && $sent === null) return null;
        $message = [
            'id' => is_string($row['uuid'] ?? null) && $row['uuid'] !== '' ? (string)$row['uuid'] : 'claude-' . $offset,
            'role' => $role,
            'format' => 'text',
            'text' => self::limitText($text),
            'timestamp' => is_string($row['timestamp'] ?? null) ? substr((string)$row['timestamp'], 0, 64) : null,
        ];
        if ($sent !== null) $message['files'] = $sent['files'];
        if ($pictures > 0) {
            $message['pictureCount'] = $pictures;
            // A picture beside a tool result is a picture of the agent, whatever its place in the row (security review S3).
            $kind = self::contentHasToolResult($content) ? 'tool' : 'message';
            $message['pictures'] = WebChatPictureService::describe(WebChatPictureService::contentEntries($content), $kind, (string)$offset, self::$pictureSettings, null);
        }
        return $message;
    }

    /**
     * The id and the content of a visible Claude row that can hold a picture of a person, for the picture route. Null for
     * any other row. It follows the same rules as claudeMessage(), so a hint can only reach a message that the chat shows.
     *
     * @param array<string,mixed> $row
     * @return ?array{id:string,content:mixed,agent:bool}
     */
    public static function claudePictureContent(array $row, int $offset): ?array
    {
        // The same function that builds the message of the history decides whether the row is one (security review S3).
        $message = self::claudeMessage($row, $offset);
        if ($message === null || $message['role'] !== 'user' || !isset($message['pictureCount'])) return null;
        [$isQueued, $queued] = (string)($row['type'] ?? '') === 'attachment' ? self::queuedPersonPrompt($row) : [false, null];
        $content = $isQueued ? $queued : (is_array($row['message'] ?? null) ? ($row['message']['content'] ?? null) : null);
        return ['id' => $message['id'], 'content' => $content, 'agent' => self::contentHasToolResult($content)];
    }

    /** Convert only Codex user and assistant message items. Tool and reasoning items stay out of chat text. */
    private static function codexMessage(array $item, string $turn = '', ?string $folder = null): ?array
    {
        $type = (string)($item['type'] ?? '');
        $pictures = 0;
        $sent = null;
        if ($type === 'userMessage') {
            $role = 'user';
            $text = self::textContent($item['content'] ?? null, false, true);
            $pictures = self::countPictures($item['content'] ?? null);
            $sent = self::sentFilesIn($text, $folder ?? self::$sentFolder, self::$pictureSettings, $turn);
            if ($sent !== null) $text = $sent['text'];
            if ($sent === null && $text === '' && $pictures === 0 && self::contentHasAttachment($item['content'] ?? null)) {
                $text = self::FILE_ATTACHED_NOTE;
            }
        } elseif ($type === 'agentMessage') {
            $role = 'assistant';
            $text = is_string($item['text'] ?? null) ? (string)$item['text']
                : (LongValueSkipper::isMarker($item['text'] ?? null) ? self::CLAUDE_LONG_ROW_NOTICE : self::textContent($item['content'] ?? null));
        } else {
            return null;
        }
        $id = is_string($item['id'] ?? null) ? (string)$item['id'] : '';
        if ($id === '' || ($text === '' && $pictures === 0 && $sent === null)) return null;
        $message = [
            'id' => $id,
            'role' => $role,
            'format' => 'text',
            'text' => self::limitText($text),
            'timestamp' => is_int($item['startedAtMs'] ?? null) ? $item['startedAtMs'] : null,
        ];
        if ($sent !== null) $message['files'] = $sent['files'];
        if ($pictures > 0) {
            $message['pictureCount'] = $pictures;
            $message['pictures'] = WebChatPictureService::describe(WebChatPictureService::contentEntries($item['content'] ?? null), 'message', $turn, self::$pictureSettings, WebChatPictureService::itemTimeMs($item));
        }
        return $message;
    }

    /** True when a Claude user row is system text, not a person message. */
    private static function isClaudeInternalUserText(string $text): bool
    {
        $trimmed = ltrim($text);
        if ($trimmed === '') return false;
        // The exact caveat that Claude adds after a local command. A person's own "Caveat:" message stays.
        if (str_starts_with($trimmed, 'Caveat: The messages below were generated by the user while running local commands')) return true;
        foreach (['<command-name', '<command-message', '<local-command-stdout', '<local-command-stderr', '<bash-input', '<bash-stdout', '<bash-stderr', '<system-reminder', '<task-notification', '[Request interrupted by user'] as $prefix) {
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

    /** How many pictures a message holds: image blocks (Claude Code, Codex `image`) and local pictures (Codex `localImage`). */
    private static function countPictures($content): int
    {
        return count(WebChatPictureService::pictureBlocks($content));
    }

    /** True when the content contains a file that is not a picture (a document, a file, an attachment). */
    private static function contentHasAttachment($content): bool
    {
        if (!is_array($content)) return false;
        foreach ($content as $part) {
            if (!is_array($part)) continue;
            $type = (string)($part['type'] ?? '');
            if (in_array($type, ['file', 'document', 'attachment'], true)) return true;
            if ($type !== 'text' && isset($part['source']) && is_array($part['source']) && ($part['source']['type'] ?? '') === 'base64') return true;
        }
        return false;
    }

    /**
     * Keep only plain text blocks. A text value that was skipped for its length (a marker object) gives the notice
     * words, or with $heads its first bytes (for the check of internal text).
     */
    private static function textContent($content, bool $heads = false, bool $dropInternal = false): string
    {
        $internal = static fn(string $text): bool => $dropInternal && self::isClaudeInternalUserText($text);
        if (LongValueSkipper::isMarker($content)) {
            if ($internal(LongValueSkipper::markerHead($content))) return '';
            return $heads ? LongValueSkipper::markerHead($content) : self::CLAUDE_LONG_ROW_NOTICE;
        }
        if (is_string($content)) return $internal($content) ? '' : trim($content);
        if (!is_array($content)) return '';
        $parts = [];
        foreach ($content as $part) {
            if (is_string($part)) {
                if (!$internal($part)) $parts[] = $part;
            } elseif (is_array($part) && ($part['type'] ?? '') === 'text') {
                if (is_string($part['text'] ?? null)) {
                    if (!$internal((string)$part['text'])) $parts[] = (string)$part['text'];
                } elseif (LongValueSkipper::isMarker($part['text'] ?? null)) {
                    if ($internal(LongValueSkipper::markerHead($part['text']))) continue;
                    $parts[] = $heads ? LongValueSkipper::markerHead($part['text']) : self::CLAUDE_LONG_ROW_NOTICE;
                }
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

    /**
     * Ask for a page of items. A reply frame that is too large (an inline picture) is asked again for fewer items:
     * the page size, then 10, then 1. When one item is still too large, the result is an empty page with `tooLarge`,
     * and the caller shows a placeholder, so the page is not empty of any sign.
     *
     * @param callable(int,float):array<string,mixed> $once Gives status `frame` when the reply frame was too large. It gets
     *        the number of items and the seconds that are left for ALL attempts together (CODEX_TOTAL_SECONDS).
     * @return array<string,mixed>
     */
    public static function codexReadWithSmallerPages(callable $once, int $limit, float $totalSeconds = self::CODEX_TOTAL_SECONDS, ?callable $clock = null): array
    {
        $limit = max(1, $limit);
        $clock ??= static fn(): float => microtime(true);
        $end = $clock() + $totalSeconds;
        foreach (array_values(array_unique([$limit, min($limit, 10), 1])) as $count) {
            $left = $end - $clock();
            if ($left <= 0.05) return ['status' => 'unavailable'];
            $page = $once($count, $left);
            if (($page['status'] ?? '') !== 'frame') return $page;
        }
        return ['status' => 'ok', 'items' => [], 'nextCursor' => null, 'olderCursor' => null, 'tooLarge' => true];
    }

    /**
     * The items of one turn of the bound thread that hold the wanted item, with its pictures kept whole, for the picture route.
     * Null when the thread cannot be read or the item is not found. See findCodexTurnItem() for the way it reads.
     *
     * @param array<string,mixed> $binding
     * @return ?list<mixed>
     */
    public static function codexTurnItems(array $binding, string $turnId, string $itemId = ''): ?array
    {
        $workspaceId = (string)($binding['workspaceId'] ?? '');
        $threadId = (string)($binding['conversationId'] ?? '');
        $path = (string)($binding['workspacePath'] ?? '');
        return self::findCodexTurnItem(
            static fn($cursor, int $limit, float $seconds, bool $keep): array => self::readCodexPageOnce($workspaceId, $threadId, $path, $cursor, $limit, null, $seconds, $keep),
            $turnId,
            $itemId
        ) ?? CodexRolloutReader::item($threadId, $path, $turnId, $itemId);
    }

    /**
     * Find one item of a turn. The turn is read page by page, in the order of `nextCursor`, inside one time limit (security
     * review S2). The first pass keeps no picture (a long value becomes a marker), so a page of large pictures costs no memory
     * and a reply that is too large is asked again for fewer items. When the item is found, its page is read once more,
     * only up to that item, and this second read keeps whole pictures.
     *
     * @param callable(mixed,int,float,bool):array<string,mixed> $read fn(native cursor, limit, seconds, keep pictures)
     * @return ?list<mixed>
     */
    public static function findCodexTurnItem(callable $read, string $turnId, string $itemId, float $totalSeconds = self::CODEX_TOTAL_SECONDS, ?callable $clock = null): ?array
    {
        if ($turnId === '' || $itemId === '') return null;
        $clock ??= static fn(): float => microtime(true);
        $end = $clock() + $totalSeconds;
        $cursor = null;
        $native = null;
        $index = null;
        for ($pages = 0; $pages < 200 && $index === null; $pages++) {
            $left = $end - $clock();
            if ($left <= 0.05) return null;
            $native = ['type' => 'turn', 'turnId' => $turnId] + ($cursor !== null ? ['cursor' => $cursor] : []);
            $page = self::codexReadWithSmallerPages(static fn(int $count, float $seconds): array => $read($native, $count, $seconds, false), 50, $left, $clock);
            if (($page['status'] ?? '') !== 'ok' || !is_array($page['items'] ?? null)) return null;
            foreach (array_values($page['items']) as $position => $entry) {
                $item = is_array($entry) ? (is_array($entry['item'] ?? null) ? $entry['item'] : $entry) : [];
                if (($item['id'] ?? null) === $itemId) { $index = $position; break; }
            }
            if ($index !== null) break;
            $next = $page['nextCursor'] ?? null;
            if (!is_string($next) || $next === '' || $next === $cursor) return null;
            $cursor = $next;
        }
        if ($index === null) return null;
        // The items before the wanted one are read with no picture, and the cursor after them is kept. Then ONE item is read, with
        // its picture whole, so a page of large pictures never decides the answer (security review T3).
        $before = $index;
        $at = $native;
        while ($before > 0) {
            $left = $end - $clock();
            if ($left <= 0.05) return null;
            $skip = self::codexReadWithSmallerPages(static fn(int $count, float $seconds): array => $read($at, $count, $seconds, false), $before, $left, $clock);
            $taken = is_array($skip['items'] ?? null) ? count($skip['items']) : 0;
            $next = $skip['nextCursor'] ?? null;
            if (($skip['status'] ?? '') !== 'ok' || $taken < 1 || !is_string($next) || $next === '') return null;
            $before -= $taken;
            $at = ['type' => 'turn', 'turnId' => $turnId, 'cursor' => $next];
        }
        $left = $end - $clock();
        if ($left <= 0.05) return null;
        $page = self::codexReadWithSmallerPages(static fn(int $count, float $seconds): array => $read($at, $count, $seconds, true), 1, $left, $clock);
        return ($page['status'] ?? '') === 'ok' && is_array($page['items'] ?? null) && empty($page['tooLarge']) && count($page['items']) >= 1 ? array_values($page['items']) : null;
    }
    private static function readCodexPage(string $workspaceId, string $threadId, string $workspacePath, $cursor, int $limit, ?string $lastSeen = null): array
    {
        $older = is_array($cursor) && ($cursor['type'] ?? '') === 'before' && CodexRolloutReader::offsetOf($cursor['cursor'] ?? null) !== null;
        if ($older) return CodexRolloutReader::page($threadId, $workspacePath, $cursor, $limit);
        // A cursor of the saved file means nothing to the server: it gives its newest items, and the page drops what it has.
        $fromFile = CodexRolloutReader::offsetOf($cursor) !== null;
        $page = self::codexReadWithSmallerPages(
            static fn(int $count, float $seconds = 4.0): array => self::readCodexPageOnce($workspaceId, $threadId, $workspacePath, $fromFile ? null : $cursor, $count, $fromFile ? null : $lastSeen, $seconds),
            $limit
        );
        // A protected workspace (each helper) and a stopped one have no server: read the file that Codex saves (#1497).
        if (($page['status'] ?? '') === 'unavailable') return CodexRolloutReader::page($threadId, $workspacePath, $cursor, $limit);
        if (($page['status'] ?? '') === 'ok' && !isset($page['threadId'])) {
            $page += ['threadId' => $threadId, 'cwd' => $workspacePath];
        }
        return $page;
    }

    /**
     * The number of the newest items of an oldest-first list that fit in one page of text (at least 1). Items that are
     * not messages cost nothing.
     *
     * @param list<mixed> $items
     */
    public static function codexKeepCount(array $items): int
    {
        $bytes = 0;
        $count = 0;
        for ($i = count($items) - 1; $i >= 0; $i--) {
            $entry = $items[$i];
            $item = is_array($entry) ? (is_array($entry['item'] ?? null) ? $entry['item'] : $entry) : [];
            $message = self::codexMessage($item);
            if ($message !== null) {
                $size = self::messageBytes($message);
                if ($count > 0 && $bytes + $size > self::MAX_PAGE_BYTES) break;
                $bytes += $size;
            }
            $count++;
        }
        return max(1, $count);
    }

    /**
     * A short mark of one item: its id, its state and the length of its text. An item that goes from running to done, or
     * a reply that grows, gets another mark. Null when the item has no id or the mark is too long for a cursor.
     *
     * @param array<string,mixed> $item
     */
    public static function codexItemFingerprint(array $item): ?string
    {
        $id = is_string($item['id'] ?? null) ? (string)$item['id'] : '';
        if ($id === '') return null;
        $status = is_string($item['status'] ?? null) ? (string)$item['status'] : '';
        $length = 0;
        $text = $item['text'] ?? null;
        if (is_string($text)) $length += strlen($text);
        elseif (LongValueSkipper::isMarker($text)) $length += LongValueSkipper::markerLength($text);
        if (is_string($item['aggregatedOutput'] ?? null)) $length += strlen((string)$item['aggregatedOutput']);
        $print = $id . '|' . $status . '|' . $length;
        return strlen($print) <= 200 ? $print : null;
    }

    /** The mark of the newest item in one `thread/items/list` page that was asked newest first, or null. */
    public static function codexNewestFingerprint(array $page): ?string
    {
        $first = $page['data'][0] ?? null;
        if (!is_array($first)) return null;
        return self::codexItemFingerprint(is_array($first['item'] ?? null) ? $first['item'] : $first);
    }

    /**
     * What the check of the newest item says about the item that the last poll saw: `idle` (the same mark), `changed` (the
     * same item with another state or text) or `newer` (another item, or none could be read).
     */
    public static function codexProbeVerdict(string $lastSeen, ?string $newest): string
    {
        if ($newest === null) return 'newer';
        if ($newest === $lastSeen) return 'idle';
        return self::codexPrintId($newest) === self::codexPrintId($lastSeen) ? 'changed' : 'newer';
    }

    /** The id inside a mark of an item (the id may hold a bar, so the two last parts are cut off). */
    public static function codexPrintId(string $print): string
    {
        $parts = explode('|', $print);
        array_pop($parts);
        array_pop($parts);
        return implode('|', $parts);
    }

    /** The id of the newest item in one `thread/items/list` page that was asked newest first, or null. */
    public static function codexNewestItemId(array $page): ?string
    {
        $first = $page['data'][0] ?? null;
        if (!is_array($first)) return null;
        $item = is_array($first['item'] ?? null) ? $first['item'] : $first;
        return is_string($item['id'] ?? null) && $item['id'] !== '' ? (string)$item['id'] : null;
    }

    /** An opaque, bounded id for one Codex item. */
    private static function codexActivityId(string $turnId, string $itemId): string
    {
        $encode = static fn(string $value): string => rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
        return 'cdx:' . $encode($turnId) . ':' . $encode($itemId);
    }

    /** @param array<string,mixed> $entry @param array<string,mixed> $item @return ?array<string,mixed> */
    private static function codexActivityUsage(array $entry, array $item, string $messageId, int $position): ?array
    {
        $turn = is_array($entry['turn'] ?? null) ? $entry['turn'] : [];
        $usage = is_array($item['tokenUsage'] ?? null) ? $item['tokenUsage']
            : (is_array($entry['tokenUsage'] ?? null) ? $entry['tokenUsage']
                : (is_array($turn['tokenUsage'] ?? null) ? $turn['tokenUsage']
                    : (is_array($item['usage'] ?? null) ? $item['usage'] : (is_array($entry['usage'] ?? null) ? $entry['usage'] : []))));
        $asInt = static fn(mixed $value): ?int => is_numeric($value) ? max(0, (int)$value) : null;
        $tokens = $asInt($usage['total'] ?? $usage['totalTokens'] ?? $usage['total_tokens'] ?? null);
        if ($tokens === null) {
            $tokens = 0;
            foreach ([
                $usage['input'] ?? $usage['inputTokens'] ?? $usage['input_tokens'] ?? null,
                $usage['output'] ?? $usage['outputTokens'] ?? $usage['output_tokens'] ?? null,
                $usage['reasoning'] ?? $usage['reasoningTokens'] ?? $usage['reasoning_tokens'] ?? null,
                $usage['cachedInput'] ?? $usage['cachedInputTokens'] ?? $usage['cached_input_tokens'] ?? null,
                $usage['cache']['read'] ?? null, $usage['cache']['write'] ?? null,
            ] as $value) $tokens += $asInt($value) ?? 0;
        }
        $contextSize = $asInt($item['modelContextWindow'] ?? $entry['modelContextWindow'] ?? $turn['modelContextWindow'] ?? null);
        $createdAt = $asInt($item['startedAtMs'] ?? $item['createdAtMs'] ?? $item['time']['created'] ?? $entry['startedAtMs'] ?? $entry['createdAtMs'] ?? $turn['startedAtMs'] ?? $turn['createdAtMs'] ?? null);
        $completedAt = $asInt($item['completedAtMs'] ?? $item['time']['completed'] ?? $entry['completedAtMs'] ?? $turn['completedAtMs'] ?? null);
        $durationMs = $asInt($item['durationMs'] ?? $entry['durationMs'] ?? $turn['durationMs'] ?? $item['duration'] ?? $entry['duration'] ?? $turn['duration'] ?? null);
        if ($durationMs === null && $createdAt !== null && $completedAt !== null) $durationMs = max(0, $completedAt - $createdAt);
        $model = $item['model'] ?? $entry['model'] ?? $turn['model'] ?? '';
        if (is_array($model)) $model = $model['id'] ?? '';
        $model = is_string($model) ? $model : '';
        if ($tokens === 0 && ($contextSize === null || $contextSize === 0) && $durationMs === null) return null;
        return [
            'kind' => 'usage', 'messageId' => $messageId, 'model' => $model,
            'provider' => is_string($item['provider'] ?? $turn['provider'] ?? null) ? (string)($item['provider'] ?? $turn['provider']) : '',
            'effort' => is_string($item['effort'] ?? $turn['effort'] ?? null) ? (string)($item['effort'] ?? $turn['effort']) : '',
            'tokens' => $tokens, 'contextSize' => $contextSize !== null && $contextSize > 0 ? $contextSize : null,
            'durationMs' => $durationMs,
        ];
    }

    private static function readCodexPageOnce(string $workspaceId, string $threadId, string $workspacePath, $cursor, int $limit, ?string $lastSeen = null, float $seconds = 4.0, bool $keepPictures = false): array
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

        $deadline = microtime(true) + max(0.2, min(4.0, $seconds));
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

            // The reply frames go through a reader that skips pictures, so a large reply costs no memory (#1437).
            // The picture route reads one turn and keeps each picture whole (up to the size limit), so it can be served.
            $reader = new CodexReplyReader(self::CODEX_FRAME_BYTES, self::MAX_CLAUDE_SKIP_BYTES, $keepPictures ? intdiv(PictureTypeCheck::MAX_BYTES * 4, 3) + 1024 : LongValueSkipper::PICTURE_VALUE_BYTES);
            $nextId = 1;
            $rpc = static function (string $method, array $params) use (
                $client, &$buffer, $reader, &$nextId, $deadline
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
                    if ($buffer !== '') {
                        $reader->feed($buffer);
                        $buffer = '';
                    }
                    // A reply over the limit of its length, or one that holds no readable JSON object, is asked again for
                    // fewer items. A broken frame is not.
                    if ($reader->failure() !== null) {
                        return ['ok' => false, 'frame' => in_array($reader->failure(), [CodexReplyReader::TOO_LARGE, CodexReplyReader::UNDECODABLE], true)];
                    }
                    foreach ($reader->takeMessages() as $frame) {
                        $decoded = $frame['json'];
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
                // The time ended while a frame was partly read: the reply is too big to read in time, so ask for fewer items.
                return ['ok' => false, 'frame' => $reader->partial()];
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

            $refreshFrom = null;
            if ($lastSeen !== null && is_string($cursor) && $cursor !== '') {
                $probe = $rpc('thread/items/list', ['threadId' => $threadId, 'limit' => 1, 'sortDirection' => 'desc']);
                if (!empty($probe['ok'])) {
                    $verdict = self::codexProbeVerdict($lastSeen, self::codexNewestFingerprint(is_array($probe['result'] ?? null) ? $probe['result'] : []));
                    if ($verdict === 'idle') {
                        return ['status' => 'ok', 'threadId' => $threadId, 'cwd' => $workspacePath, 'items' => [], 'nextCursor' => null, 'idle' => true];
                    }
                    // The item that the last poll saw may have changed (it ended, or its reply grew), and a read forward from
                    // the cursor would not show it again. Read the newest items; they are used when they hold that item.
                    $refreshFrom = $lastSeen;
                }
            }
            if ($refreshFrom !== null) {
                $fresh = $rpc('thread/items/list', self::codexItemsListParams($threadId, $limit, null));
                if (empty($fresh['ok'])) return !empty($fresh['frame']) ? ['status' => 'frame'] : ['status' => 'unavailable'];
                $freshPage = is_array($fresh['result'] ?? null) ? $fresh['result'] : [];
                $wanted = self::codexPrintId($refreshFrom);
                $holds = false;
                foreach (is_array($freshPage['data'] ?? null) ? $freshPage['data'] : [] as $entry) {
                    $one = is_array($entry) ? (is_array($entry['item'] ?? null) ? $entry['item'] : $entry) : [];
                    if (($one['id'] ?? null) === $wanted) { $holds = true; break; }
                }
                if ($holds) {
                    return ['status' => 'ok', 'threadId' => $threadId, 'cwd' => $workspacePath, 'refresh' => true, 'olderCursor' => null]
                        + self::codexPageFromList($freshPage, true);
                }
            }
            $before = is_array($cursor) && ($cursor['type'] ?? '') === 'before' && is_string($cursor['cursor'] ?? null) && $cursor['cursor'] !== '';
            $params = self::codexItemsListParams($threadId, $limit, ($before || $cursor === null) ? null : $cursor);
            if ($before) {
                $params['sortDirection'] = 'desc';
                $params['cursor'] = $cursor['cursor'];
            } elseif (is_array($cursor) && ($cursor['type'] ?? '') === 'turn' && is_string($cursor['turnId'] ?? null) && $cursor['turnId'] !== '') {
                // The picture route: the items of one turn, oldest first, and the cursor of the page when there is one.
                $params['turnId'] = $cursor['turnId'];
                if (is_string($cursor['cursor'] ?? null) && $cursor['cursor'] !== '') $params['cursor'] = $cursor['cursor'];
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
            if (empty($itemsRead['ok'])) return !empty($itemsRead['frame']) ? ['status' => 'frame'] : ['status' => 'unavailable'];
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
            $last = $value['last'] ?? null;
            if ($last !== null && (!is_string($last) || strlen($last) > 200)) return false;
        }
        if ($source === 'opencode2') {
            $position = $value['position'] ?? null;
            if ($position !== null && (!is_int($position) || $position < 0)) return false;
            $before = $value['before'] ?? null;
            if ($before !== null && (!is_int($before) || $before < 0)) return false;
        }
        if ($source === 'reader') {
            $position = $value['position'] ?? null;
            if ($position !== '' && !SavedConversationReaders::isKey($position)) return false;
            if (array_key_exists('before', $value) && !SavedConversationReaders::isKey($value['before'])) return false;
        }
        if ($source === 'claude') {
            $before = $value['before'] ?? null;
            if ($before !== null && (!is_int($before) || $before < 0)) return false;
            $scan = $value['scan'] ?? null;
            if ($scan !== null && (!is_int($scan) || $scan < 0)) return false;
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
