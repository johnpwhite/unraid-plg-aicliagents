<?php
declare(strict_types=1);

/**
 * <module_context>
 *     <name>AcpJournal</name>
 *     <description>The bridge journal of a workspace in chat mode (ACP): <state root>/acp/<workspace hash>/journal.jsonl (docs/specs/WEB_CHAT_VIEW.md, W2-8,
 *     "Event mapping"). One JSON line for each record. The first line is a header with the conversation id and the generation. The chat page
 *     reads it through readPage(). A position is the generation and the byte offset of the next line, so a position of an older journal is refused.</description>
 *     <dependencies>ChatEngineService (the private folder and the private write).</dependencies>
 *     <constraints>The file is mode 0600 in a 0700 folder. A link is refused. The file never passes 8 MiB: when it is full the oldest half goes and the
 *     generation grows. It holds conversation text, like the queue files, and never goes to a log. A page keeps the text of one message whole.</constraints>
 * </module_context>
 */

namespace AICliAgents\Services;

final class AcpJournal
{
    public const MAX_BYTES = 8388608;
    /** The generation lives in the bits above the offset, so one integer is the cursor position. */
    private const GENERATION_SHIFT = 40;
    private const OFFSET_MASK = (1 << 40) - 1;
    private const MAX_RECORD_BYTES = 1048576;

    public static function path(string $workspaceId): string
    {
        return ChatEngineService::workspaceDir($workspaceId) . '/journal.jsonl';
    }

    /**
     * Start a new journal for one conversation. The old file moves to journal.jsonl.prev (the one before it is replaced).
     * The generation grows, so every old position becomes stale.
     */
    public static function begin(string $workspaceId, string $conversationId): bool
    {
        if (ChatEngineService::ensureWorkspaceDir($workspaceId) === null) return false;
        $path = self::path($workspaceId);
        if (is_link($path)) return false;
        $generation = 1;
        $old = self::readHeader($path);
        if ($old !== null) $generation = $old['gen'] + 1;
        if (is_file($path)) @rename($path, $path . '.prev');
        foreach (['tasks', 'commands'] as $kind) {
            $side = self::sidePath($workspaceId, $kind);
            if (is_file($side) && !is_link($side)) @unlink($side);
        }
        return self::writeFile($path, self::header($conversationId, $generation) . "\n");
    }

    /** Add one record. False when the file cannot be written. */
    public static function append(string $workspaceId, array $record): bool
    {
        if (ChatEngineService::ensureWorkspaceDir($workspaceId) === null) return false;
        $path = self::path($workspaceId);
        if (is_link($path)) return false;
        $line = json_encode($record, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        if (!is_string($line) || strlen($line) > self::MAX_RECORD_BYTES) return false;
        $line .= "\n";
        if (!is_file($path)) {
            if (!self::writeFile($path, self::header('', 1) . "\n")) return false;
        }
        clearstatcache(true, $path);
        $size = (int)@filesize($path);
        if ($size + strlen($line) > self::MAX_BYTES && !self::dropOldestHalf($path)) return false;
        $handle = @fopen($path, 'ab');
        if ($handle === false) return false;
        $ok = @fwrite($handle, $line) === strlen($line);
        @fclose($handle);
        // The newest task list and command list also go to a side file, so a page never scans the journal for them.
        $kind = (string)($record['t'] ?? '');
        if ($ok && ($kind === 'tasks' || $kind === 'commands')) ChatEngineService::writePrivate(self::sidePath($workspaceId, $kind), $line);
        return $ok;
    }

    /** The newest command names of the agent (for the palette). A side file holds them, so no page of the journal is read. @return list<string> */
    public static function latestCommands(string $workspaceId): array
    {
        $record = self::readSide($workspaceId, 'commands');
        $names = is_array($record['names'] ?? null) ? array_values(array_filter($record['names'], 'is_string')) : [];
        return $names;
    }

    /**
     * One page for the chat page (the seam of WebChatService::readAcp). It reads the tail of the file (or the part after a cursor), never the whole file.
     *
     * @param array<string,mixed> $binding workspaceId, conversationId, ...
     * @param ?int $offset a position of this journal (generation and offset), or null for the newest page
     * @return array{status:string,position?:int,messages?:list<array<string,mixed>>,tools?:list<array<string,mixed>>,tasks?:?array,beforePosition?:?int}
     */
    public static function readPage(array $binding, ?int $offset, int $limit, int $maxBytes, bool $older = false): array
    {
        $workspaceId = (string)($binding['workspaceId'] ?? '');
        $path = self::path($workspaceId);
        if (is_link($path) || is_link(dirname($path))) return ['status' => 'refused'];
        if (!is_file($path)) return ['status' => 'unavailable'];
        $header = self::readHeader($path);
        if ($header === null) return ['status' => 'unavailable'];
        if ($header['conv'] !== '' && $header['conv'] !== (string)($binding['conversationId'] ?? '')) return ['status' => 'refused'];
        clearstatcache(true, $path);
        $size = (int)@filesize($path);
        $limit = max(1, min($limit, 500));

        $startOffset = null;
        if ($offset !== null) {
            if ($offset < 0 || ($offset >> self::GENERATION_SHIFT) !== $header['gen']) return ['status' => 'refused'];
            $startOffset = $offset & self::OFFSET_MASK;
            if ($startOffset > $size || $startOffset < $header['end']) return ['status' => 'refused'];
            if ($startOffset > $header['end'] && !self::endsLineAt($path, $startOffset)) return ['status' => 'refused'];
        }

        $encode = static fn(int $at): int => ($header['gen'] << self::GENERATION_SHIFT) | $at;

        if ($startOffset !== null && !$older) {
            $rows = self::forwardRows($path, $startOffset, $size, $limit);
            $selected = [];
            $messages = 0;
            $position = $startOffset;
            foreach ($rows as $row) {
                $isMessage = ($row['rec']['t'] ?? '') === 'message';
                if ($isMessage && $messages >= $limit) break;
                $selected[] = $row['rec'];
                $messages += $isMessage ? 1 : 0;
                $position = $row['end'];
            }
            return self::page($workspaceId, $selected, $encode($position), null);
        }

        // The newest page, or an older page that ends at $startOffset: walk back from the end until $limit messages or $maxBytes.
        $endAt = $older && $startOffset !== null ? $startOffset : $size;
        $rows = self::tailRows($path, $endAt, $header['end'], $limit, $maxBytes);
        $selected = [];
        $messages = 0;
        $bytes = 0;
        $first = null;
        for ($i = count($rows) - 1; $i >= 0; $i--) {
            $row = $rows[$i];
            if ($row['end'] > $endAt) continue;
            $isMessage = ($row['rec']['t'] ?? '') === 'message';
            if ($isMessage && ($messages >= $limit || ($messages > 0 && $bytes + strlen((string)($row['rec']['text'] ?? '')) > $maxBytes))) break;
            array_unshift($selected, $row['rec']);
            $messages += $isMessage ? 1 : 0;
            $bytes += $isMessage ? strlen((string)($row['rec']['text'] ?? '')) : 0;
            $first = $row['start'];
        }
        $before = $first !== null && $first > $header['end'] ? $encode($first) : null;
        return self::page($workspaceId, $selected, $encode($size), $before);
    }

    /**
     * @param list<array<string,mixed>> $records
     * @return array<string,mixed>
     */
    private static function page(string $workspaceId, array $records, int $position, ?int $before): array
    {
        $messages = [];
        $tools = [];
        $tasks = null;
        foreach ($records as $rec) {
            switch ($rec['t'] ?? '') {
                case 'message':
                    $messages[] = ['id' => (string)$rec['id'], 'role' => (string)$rec['role'], 'text' => (string)$rec['text'], 'timestamp' => $rec['ts'] ?? null];
                    break;
                case 'tool':
                    $tools[] = ['id' => (string)$rec['id'], 'tool' => (string)($rec['tool'] ?? 'other'), 'title' => (string)($rec['title'] ?? ''),
                        'state' => $rec['state'] ?? null, 'files' => is_array($rec['files'] ?? null) ? $rec['files'] : [], 'time' => isset($rec['ts']) ? (string)$rec['ts'] : null];
                    break;
                case 'tasks':
                    $tasks = ['source' => 'acp', 'items' => is_array($rec['items'] ?? null) ? $rec['items'] : []];
                    break;
            }
        }
        // The task list is the newest one of the whole journal, also on a page that holds none of its own. A side file keeps it.
        if ($tasks === null) {
            $side = self::readSide($workspaceId, 'tasks');
            if (is_array($side)) $tasks = ['source' => 'acp', 'items' => is_array($side['items'] ?? null) ? $side['items'] : []];
        }
        return ['status' => 'ok', 'position' => $position, 'messages' => $messages, 'tools' => $tools, 'tasks' => $tasks, 'beforePosition' => $before];
    }

    // ---- side files: the newest task list and command list ----

    private static function sidePath(string $workspaceId, string $kind): string
    {
        return ChatEngineService::workspaceDir($workspaceId) . '/journal.' . $kind . '.json';
    }

    /** @return ?array<string,mixed> */
    private static function readSide(string $workspaceId, string $kind): ?array
    {
        $path = self::sidePath($workspaceId, $kind);
        if (!ChatEngineService::safeFile($path)) return null;
        $raw = @file_get_contents($path, false, null, 0, self::MAX_RECORD_BYTES);
        if (!is_string($raw)) return null;
        self::$bytesReadForTests += strlen($raw);
        $data = json_decode($raw, true);
        return is_array($data) ? $data : null;
    }

    // ---- reading parts of the file ----

    /** Bytes that the readers took from the file. Tests read it to prove that a page does not read the whole journal. */
    public static int $bytesReadForTests = 0;

    private static function readSlice(string $path, int $from, int $to): string
    {
        if ($to <= $from) return '';
        $handle = @fopen($path, 'rb');
        if ($handle === false) return '';
        $raw = @stream_get_contents($handle, $to - $from, $from);
        fclose($handle);
        if (!is_string($raw)) return '';
        self::$bytesReadForTests += strlen($raw);
        return $raw;
    }

    /**
     * The records in a text that starts at a line start. A half-written last line is not read yet.
     *
     * @return list<array{rec:array<string,mixed>,start:int,end:int}>
     */
    private static function parseRows(string $raw, int $base): array
    {
        $rows = [];
        $offset = 0;
        $length = strlen($raw);
        while ($offset < $length) {
            $newline = strpos($raw, "\n", $offset);
            if ($newline === false) break;
            $line = substr($raw, $offset, $newline - $offset);
            $start = $base + $offset;
            $offset = $newline + 1;
            $rec = json_decode($line, true);
            if (is_array($rec) && ($rec['t'] ?? '') !== 'meta') $rows[] = ['rec' => $rec, 'start' => $start, 'end' => $base + $offset];
        }
        return $rows;
    }

    /**
     * The newest records that end at $endAt: read a window from the end and double it until it holds more than $limit messages,
     * more than $maxBytes of message text, or reaches the header.
     *
     * @return list<array{rec:array<string,mixed>,start:int,end:int}>
     */
    private static function tailRows(string $path, int $endAt, int $headerEnd, int $limit, int $maxBytes): array
    {
        $window = 262144;
        while (true) {
            $from = max($headerEnd, $endAt - $window);
            $raw = self::readSlice($path, $from, $endAt);
            $base = $from;
            if ($from > $headerEnd) {
                // The window may start inside a line: the first whole line starts after the first newline.
                $newline = strpos($raw, "\n");
                if ($newline === false) {
                    if ($window >= self::MAX_BYTES) return [];
                    $window *= 2;
                    continue;
                }
                $raw = substr($raw, $newline + 1);
                $base = $from + $newline + 1;
            }
            $rows = self::parseRows($raw, $base);
            $messages = 0;
            $bytes = 0;
            foreach ($rows as $row) {
                if (($row['rec']['t'] ?? '') !== 'message') continue;
                $messages++;
                $bytes += strlen((string)($row['rec']['text'] ?? ''));
            }
            if ($from <= $headerEnd || $messages > $limit || $bytes > $maxBytes || $window >= self::MAX_BYTES) return $rows;
            $window *= 2;
        }
    }

    /**
     * The records from $startOffset on, read in blocks until there are more than $limit messages or the file ends.
     *
     * @return list<array{rec:array<string,mixed>,start:int,end:int}>
     */
    private static function forwardRows(string $path, int $startOffset, int $size, int $limit): array
    {
        $rows = [];
        $position = $startOffset;
        $block = 262144;
        $messages = 0;
        while ($position < $size) {
            $raw = self::readSlice($path, $position, min($size, $position + $block));
            $lastNewline = strrpos($raw, "\n");
            if ($lastNewline === false) {
                if ($position + $block >= $size || $block >= self::MAX_RECORD_BYTES * 2) break;
                $block *= 2;
                continue;
            }
            $piece = substr($raw, 0, $lastNewline + 1);
            foreach (self::parseRows($piece, $position) as $row) {
                $rows[] = $row;
                if (($row['rec']['t'] ?? '') === 'message') $messages++;
            }
            $position += strlen($piece);
            if ($messages > $limit) break;
        }
        return $rows;
    }
    /** @return ?array{conv:string,gen:int,end:int} */
    private static function readHeader(string $path): ?array
    {
        if (is_link($path) || !is_file($path)) return null;
        $handle = @fopen($path, 'rb');
        if ($handle === false) return null;
        $line = fgets($handle, 4096);
        fclose($handle);
        if (!is_string($line) || !str_ends_with($line, "\n")) return null;
        $data = json_decode($line, true);
        if (!is_array($data) || ($data['t'] ?? '') !== 'meta') return null;
        return ['conv' => (string)($data['conv'] ?? ''), 'gen' => max(1, (int)($data['gen'] ?? 1)), 'end' => strlen($line)];
    }

    private static function header(string $conversationId, int $generation): string
    {
        return (string)json_encode(['t' => 'meta', 'conv' => $conversationId, 'gen' => $generation], JSON_UNESCAPED_SLASHES);
    }

    private static function endsLineAt(string $path, int $offset): bool
    {
        $handle = @fopen($path, 'rb');
        if ($handle === false) return false;
        $ok = fseek($handle, $offset - 1) === 0 && fread($handle, 1) === "\n";
        fclose($handle);
        return $ok;
    }

    private static function writeFile(string $path, string $content): bool
    {
        return ChatEngineService::writePrivate($path, $content);
    }

    /** Drop the oldest half at a line boundary, keep the header with a new generation. */
    private static function dropOldestHalf(string $path): bool
    {
        $header = self::readHeader($path);
        $raw = @file_get_contents($path);
        if ($header === null || !is_string($raw)) return false;
        $cut = (int)(strlen($raw) / 2);
        $newline = strpos($raw, "\n", max($cut, $header['end']));
        $keep = $newline === false ? '' : substr($raw, $newline + 1);
        return self::writeFile($path, self::header($header['conv'], $header['gen'] + 1) . "\n" . $keep);
    }
}
