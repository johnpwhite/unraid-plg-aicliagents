<?php
declare(strict_types=1);

namespace AICliAgents\Services;

/**
 * Reads the conversation file that Codex itself saves, for the chat page (#1497).
 *
 * A protected workspace (each helper) and a stopped workspace have no shared app-server, so the chat had no source for
 * them. Codex writes each finished item of a conversation as a row `item_completed` in
 * `~/.codex/sessions/Y/M/D/rollout-<time>-<thread id>.jsonl`. This reader gives those items in the shape that
 * `thread/items/list` of the app-server has. It only reads: it starts no process and changes no protection.
 *
 * A cursor is `file:<offset>`, always at the start of a row. A file can be tens of MB, so a page reads the file from its
 * end, row by row, inside a byte budget. Long values go through TranscriptRowReader, which never keeps a picture.
 */
final class CodexRolloutReader
{
    public const CURSOR_PREFIX = 'file:';
    /** The largest piece of the file that one page looks at. One row that is longer is still read whole. */
    public const SCAN_BYTES = 8388608;
    private const PIECE_BYTES = 262144;
    /** The type, the ids and the item type stand in the first bytes of a row. */
    private const HEAD_BYTES = 700;
    private const KEEP_BYTES = 2097152;
    private const SKIP_BYTES = 67108864;

    /** The offset in a cursor of this reader, or null for any other cursor. */
    public static function offsetOf($cursor): ?int
    {
        return is_string($cursor) && preg_match('/^file:(\d{1,15})$/D', $cursor, $m) === 1 ? (int)$m[1] : null;
    }

    /** The saved file of this conversation in the home of the agents, or null. A link is refused at every step. */
    public static function path(string $threadId, string $workspacePath): ?string
    {
        if ($workspacePath === '' || preg_match('/^[0-9a-fA-F]{8}(?:-[0-9a-fA-F]{4}){3}-[0-9a-fA-F]{12}$/D', $threadId) !== 1) return null;
        try {
            $home = realpath((string)ConversationListService::context($workspacePath)[0]);
        } catch (\Throwable) {
            return null;
        }
        if ($home === false) return null;
        $store = $home . '/.codex/sessions';
        if (is_link($home . '/.codex') || is_link($store) || !is_dir($store)) return null;
        $found = null;
        $newest = -1;
        foreach (glob($store . '/[0-9]*/[0-9]*/[0-9]*/rollout-*-' . $threadId . '.jsonl') ?: [] as $file) {
            $real = realpath($file);
            // A link anywhere on the way gives another real path.
            if ($real !== $file || !is_file($file)) continue;
            $time = (int)@filemtime($file);
            if ($time > $newest) { $newest = $time; $found = $file; }
        }
        return $found;
    }

    /**
     * One page of items, with the keys of a reply of the app-server reader (`items` oldest first, `nextCursor`, `olderCursor`,
     * `idle`). $cursor: null reads the newest items, `file:N` reads on from there, ['type' => 'before', 'cursor' => 'file:N']
     * reads the items before it. A cursor of the app-server reads the newest items again; the page drops what it has.
     *
     * @return array<string,mixed> status `ok`, `refused` (another conversation or folder) or `unavailable`
     */
    public static function page(string $threadId, string $workspacePath, $cursor, int $limit, int $scanBytes = self::SCAN_BYTES, int $skipBytes = self::SKIP_BYTES): array
    {
        $before = is_array($cursor) && ($cursor['type'] ?? '') === 'before';
        $offset = self::offsetOf($before ? ($cursor['cursor'] ?? null) : $cursor);
        if ($before && $offset === null) return ['status' => 'unavailable'];
        $handle = self::open($threadId, $workspacePath, $status);
        if ($handle === null) return ['status' => $status];
        try {
            $size = (int)(fstat($handle)['size'] ?? 0);
            $base = ['status' => 'ok', 'threadId' => $threadId, 'cwd' => $workspacePath];
            $limit = max(1, min(WebChatService::MAX_MESSAGES, $limit));
            // A file that got shorter is another file: read its newest items.
            if ($offset !== null && ($offset > $size || !self::isRowStart($handle, $offset))) {
                if ($before) return ['status' => 'unavailable'];
                $offset = null;
            }
            if ($offset !== null && !$before) {
                if ($offset === $size) return $base + ['items' => [], 'nextCursor' => null, 'idle' => true];
                return $base + self::forward($handle, $offset, $limit, $scanBytes, $skipBytes);
            }
            $end = $before ? (int)$offset : self::lastRowEnd($handle, $size);
            return array_merge($base, self::backward($handle, $end, $limit, $scanBytes));
        } catch (\Throwable) {
            return ['status' => 'unavailable'];
        } finally {
            fclose($handle);
        }
    }

    /**
     * One item of the conversation by its id, for the picture route. Null when it is not there. Long values stay markers.
     *
     * @return ?list<array<string,mixed>>
     */
    public static function item(string $threadId, string $workspacePath, string $turnId, string $itemId): ?array
    {
        if ($turnId === '' || $itemId === '') return null;
        $handle = self::open($threadId, $workspacePath, $status);
        if ($handle === null) return null;
        try {
            $found = null;
            self::rowsBackward($handle, self::lastRowEnd($handle, (int)(fstat($handle)['size'] ?? 0)), self::SKIP_BYTES,
                static function (int $start) use ($handle, $turnId, $itemId, &$found): bool {
                    $head = self::head($handle, $start);
                    if (!self::isItemRow($head) || !str_contains($head, $itemId)) return true;
                    $entry = self::entry($handle, $start);
                    if ($entry === null || $entry['item']['id'] !== $itemId || $entry['turnId'] !== $turnId) return true;
                    $found = [$entry];
                    return false;
                });
            return $found;
        } finally {
            fclose($handle);
        }
    }

    /**
     * Open the file and check its first row: it names the conversation and the folder that it belongs to.
     *
     * @return resource|null
     */
    private static function open(string $threadId, string $workspacePath, ?string &$status)
    {
        $status = 'unavailable';
        $path = self::path($threadId, $workspacePath);
        $handle = $path !== null ? @fopen($path, 'rb') : false;
        if (!is_resource($handle)) return null;
        $first = TranscriptRowReader::read($handle, self::KEEP_BYTES, self::SKIP_BYTES)['row'];
        $meta = is_array($first) && ($first['type'] ?? '') === 'session_meta' && is_array($first['payload'] ?? null) ? $first['payload'] : null;
        if ($meta !== null) {
            $cwd = CodexRemoteService::canonicalWorkspaceCwd(self::plainPath($meta['cwd'] ?? null));
            if (($meta['id'] ?? null) === $threadId && $cwd !== '' && $cwd === CodexRemoteService::canonicalWorkspaceCwd($workspacePath)) return $handle;
            $status = 'refused';
        }
        fclose($handle);
        return null;
    }

    /** @return array<string,mixed> */
    private static function backward($handle, int $end, int $limit, int $scanBytes): array
    {
        $items = [];
        $oldFormat = false;
        $stop = self::rowsBackward($handle, $end, $scanBytes, static function (int $start) use ($handle, $limit, &$items, &$oldFormat): bool {
            $head = self::head($handle, $start);
            if (str_contains($head, '"type":"user_message"')) $oldFormat = true;
            if (!self::isItemRow($head)) return true;
            $entry = self::entry($handle, $start);
            if ($entry !== null) $items[] = $entry;
            return count($items) < $limit;
        });
        // A file of an older Codex holds the messages in another form. Say that it cannot be read, not that it is empty.
        if ($items === [] && $oldFormat) return ['status' => 'unavailable'];
        return ['items' => array_reverse($items), 'nextCursor' => self::CURSOR_PREFIX . $end, 'olderCursor' => $stop > 0 ? self::CURSOR_PREFIX . $stop : null];
    }

    /** @return array<string,mixed> */
    private static function forward($handle, int $offset, int $limit, int $scanBytes, int $skipBytes): array
    {
        $items = [];
        $at = $offset;
        while (count($items) < $limit && ($at - $offset < $scanBytes)) {
            $isItem = self::isItemRow(self::head($handle, $at));
            fseek($handle, $at);
            $read = $isItem ? TranscriptRowReader::read($handle, self::KEEP_BYTES, $skipBytes) : null;
            if ($read === null || !$read['complete']) {
                // Not an item, or a row that is too large to read: go to its end. A row that is half written has no end yet, and
                // the next poll reads it again.
                $end = self::rowEnd($handle, $at);
                if ($end === null) break;
                $at = $end;
                continue;
            }
            $entry = self::entryOf($read['row']);
            if ($entry !== null) {
                // The page has a limit for its text. The item that breaks it starts the next page.
                if ($items !== [] && WebChatService::codexKeepCount([...$items, $entry]) <= count($items)) break;
                $items[] = $entry;
            }
            $at += $read['consumed'];
        }
        return ['items' => $items, 'nextCursor' => self::CURSOR_PREFIX . $at];
    }

    /**
     * Give the start of each row before $end, the newest first, until $row returns false, the budget is used or the file starts.
     *
     * @param callable(int):bool $row
     * @return int the start of the last row that was given (0 = the start of the file)
     */
    private static function rowsBackward($handle, int $end, int $scanBytes, callable $row): int
    {
        $rowStart = $end;
        // The search skips the line end that closes the row itself.
        $from = $end - 1;
        while ($from > 0) {
            $pieceStart = max(0, $from - self::PIECE_BYTES);
            fseek($handle, $pieceStart);
            $piece = (string)fread($handle, $from - $pieceStart);
            // A short read would shift every offset below.
            if (strlen($piece) !== $from - $pieceStart) return $rowStart;
            while (($at = strrpos($piece, "\n")) !== false) {
                $rowStart = $pieceStart + $at + 1;
                if (!$row($rowStart) || $end - $rowStart >= $scanBytes) return $rowStart;
                $piece = substr($piece, 0, $at);
            }
            $from = $pieceStart;
        }
        if ($end > 0) $row(0);
        return 0;
    }

    /** The end of the last whole row: the bytes after it are a row that Codex writes at this moment. */
    private static function lastRowEnd($handle, int $size): int
    {
        for ($end = $size; $end > 0; $end = $start) {
            $start = max(0, $end - self::PIECE_BYTES);
            fseek($handle, $start);
            $at = strrpos((string)fread($handle, $end - $start), "\n");
            if ($at !== false) return $start + $at + 1;
        }
        return 0;
    }

    /** The offset after the line end of the row at $start, or null while Codex still writes the row. */
    private static function rowEnd($handle, int $start): ?int
    {
        fseek($handle, $start);
        do {
            $skip = TranscriptRowReader::skipLine($handle, self::SCAN_BYTES);
            $start += $skip['consumed'];
        } while (!$skip['complete'] && $skip['consumed'] > 0);
        return $skip['complete'] ? $start : null;
    }

    private static function isRowStart($handle, int $offset): bool
    {
        if ($offset === 0) return true;
        fseek($handle, $offset - 1);
        return fread($handle, 1) === "\n";
    }

    private static function head($handle, int $start): string
    {
        fseek($handle, $start);
        $head = (string)fread($handle, self::HEAD_BYTES);
        $end = strpos($head, "\n");
        return $end === false ? $head : substr($head, 0, $end);
    }

    /** A cheap look at the first bytes. The reasoning items are most of a file and never show in the chat. */
    private static function isItemRow(string $head): bool
    {
        return str_contains($head, '"type":"item_completed"') && !str_contains($head, '"item":{"type":"Reasoning"');
    }

    /** @return ?array{turnId:string,item:array<string,mixed>} */
    private static function entry($handle, int $start): ?array
    {
        fseek($handle, $start);
        return self::entryOf(TranscriptRowReader::read($handle, self::KEEP_BYTES, self::SKIP_BYTES)['row']);
    }

    /**
     * One row in the shape of the app-server: the type starts with a small letter and the keys are written in camel case.
     *
     * @param ?array<string,mixed> $row
     * @return ?array{turnId:string,item:array<string,mixed>}
     */
    public static function entryOf(?array $row): ?array
    {
        $payload = is_array($row['payload'] ?? null) ? $row['payload'] : [];
        $item = is_array($payload['item'] ?? null) ? $payload['item'] : [];
        if (($payload['type'] ?? '') !== 'item_completed' || !is_string($item['type'] ?? null) || !is_string($item['id'] ?? null) || $item['id'] === '') return null;
        $item['type'] = lcfirst($item['type']);
        $item['startedAtMs'] = is_int($payload['started_at_ms'] ?? null) ? $payload['started_at_ms'] : null;
        if (($item['status'] ?? null) === 'in_progress') $item['status'] = 'inProgress';
        if ($item['type'] === 'userMessage' || $item['type'] === 'agentMessage') {
            $item['content'] = self::content($item['content'] ?? null);
        } elseif ($item['type'] === 'commandExecution') {
            $item['command'] = self::command($item['command'] ?? null);
            if (isset($item['aggregated_output'])) $item['aggregatedOutput'] = $item['aggregated_output'];
            unset($item['aggregated_output'], $item['parsed_cmd']);
        } elseif ($item['type'] === 'fileChange') {
            // The file holds a map from the path to the change.
            $changes = is_array($item['changes'] ?? null) && !LongValueSkipper::isMarker($item['changes']) ? $item['changes'] : [];
            $item['changes'] = array_map(static fn($path): array => ['path' => (string)$path], array_keys($changes));
        } elseif ($item['type'] === 'imageView') {
            $item['path'] = self::plainPath($item['path'] ?? null);
        }
        return ['turnId' => is_string($payload['turn_id'] ?? null) ? $payload['turn_id'] : '', 'item' => $item];
    }

    /** The parts of a message with the type names of the app-server (`Text` is `text`, `local_image` is `localImage`). */
    private static function content($content)
    {
        if (!is_array($content) || LongValueSkipper::isMarker($content)) return $content;
        foreach ($content as &$part) {
            if (!is_array($part) || !is_string($part['type'] ?? null)) continue;
            $part['type'] = lcfirst(str_replace('_', '', ucwords($part['type'], '_')));
        }
        return $content;
    }

    /** The command as a person reads it: without the shell that Codex puts around it. */
    private static function command($command): string
    {
        if (is_string($command)) return $command;
        if (!is_array($command)) return '';
        $words = array_values(array_filter($command, 'is_string'));
        if (count($words) === 3 && preg_match('#(?:^|/)(?:ba|z)?sh$#D', $words[0]) === 1 && in_array($words[1], ['-c', '-lc'], true)) return $words[2];
        return implode(' ', $words);
    }

    /** A path that may be written as a file address (`file:///mnt/…`). */
    private static function plainPath($path): string
    {
        if (!is_string($path)) return '';
        return str_starts_with($path, 'file:///') ? rawurldecode(substr($path, 7)) : $path;
    }
}
