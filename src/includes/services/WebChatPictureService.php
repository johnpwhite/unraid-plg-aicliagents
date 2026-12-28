<?php
declare(strict_types=1);

namespace AICliAgents\Services;

/**
 * Pictures in the chat (docs/specs/WEB_CHAT_PICTURES.md, issue #1444).
 *
 * Two jobs share one list of "entries" per message or tool step, so an index means the same picture in both:
 * 1. describe(): the small facts that a history reply carries (index, hint, size, state). No picture byte is read or sent.
 * 2. open() and send(): find one picture again from the record, check it, and stream it. The browser sends only a
 *    message id, an index and a hint. The hint is never trusted: the server reads the row it points to and checks that
 *    the row is a visible row with that message id. The browser never names a path, and a remote address is never fetched.
 *
 * Failure codes: gone, changed, refused, too_large, type, off.
 */
final class WebChatPictureService
{
    public const MAX_LISTED = 20;
    public const SEND_SECONDS = 20;
    public const FAIL_HTTP = ['gone' => 404, 'changed' => 409, 'refused' => 403, 'too_large' => 413, 'type' => 415, 'off' => 403];
    /** Part types that count as a picture. Claude Code and Codex content blocks. */
    private const BLOCK_TYPES = ['image', 'localImage', 'image_url', 'input_image'];
    /** Characters of base64 that are read at once (a multiple of 4). */
    private const PIECE_CHARS = 65536;
    /** Characters of base64 that give the first 64 KiB of bytes (a multiple of 4). */
    private const HEAD_CHARS = 87380;
    private const ROW_KEEP_BYTES = 524288;
    private const ROW_SKIP_BUDGET = 67108864;
    private const CODEX_FILE_GRACE_SECONDS = 5;

    /** @var (callable():void)|null Test seam: runs right after a Codex file is opened, to swap the file in a test. */
    public static $afterOpenForTests = null;

    /** @var (callable(string):array<string,bool>)|null Test seam: the effective picture settings of one workspace. */
    public static $settingsForTests = null;

    private WorkspaceBindingService $bindings;
    /** @var callable(array<string,mixed>):?string */
    private $claudePath;
    /** @var callable(array<string,mixed>,string,string):?array<int,mixed> */
    private $codexItems;
    /** @var callable(array<string,mixed>):?string */
    private $opencode2Db;

    /**
     * @param ?callable $claudePathResolver fn(binding): ?string, the transcript file
     * @param ?callable $codexItems fn(binding, turnId): ?list of items of that turn, with their pictures kept
     */
    public function __construct(?WorkspaceBindingService $bindings = null, ?callable $claudePathResolver = null, ?callable $codexItems = null, ?callable $opencode2Db = null)
    {
        $this->opencode2Db = $opencode2Db ?? static fn(array $binding): ?string => WebChatService::opencode2DatabasePath($binding);
        $this->bindings = $bindings ?? new WorkspaceBindingService();
        $this->claudePath = $claudePathResolver ?? static fn(array $binding): ?string => WebChatService::claudeTranscriptPath($binding);
        $this->codexItems = $codexItems ?? static fn(array $binding, string $turnId, string $itemId = ""): ?array => WebChatService::codexTurnItems($binding, $turnId, $itemId);
    }

    /** Test seam: the list of uploads. */
    public static ?WebChatFileService $filesForTests = null;

    // ------------------------------------------------------------------ settings

    /**
     * The effective settings of one workspace. Any failure reads as Off.
     *
     * @return array{pictures:bool,files:bool,agent:bool}
     */
    public static function settingsFor(string $workspaceId): array
    {
        try {
            if (self::$settingsForTests !== null) {
                $on = (self::$settingsForTests)($workspaceId);
            } else {
                $record = SpawnService::findRecord($workspaceId) ?? ['id' => $workspaceId];
                $on = GuardPolicy::effectiveForLaunch($record, ConfigService::getConfig());
            }
            return [
                'pictures' => !empty($on['chatPictures']) || !empty($on['pictures']),
                'files' => !empty($on['chatPictureFiles']) || !empty($on['files']),
                'agent' => !empty($on['chatAgentPictures']) || !empty($on['agent']),
            ];
        } catch (\Throwable $e) {
            return ['pictures' => false, 'files' => false, 'agent' => false];
        }
    }

    // ------------------------------------------------------------------ entries and description

    /** The picture parts of one content list, in order. */
    public static function pictureBlocks($content): array
    {
        if (!is_array($content) || LongValueSkipper::isMarker($content)) return [];
        $blocks = [];
        foreach ($content as $part) {
            if (is_array($part) && in_array((string)($part['type'] ?? ''), self::BLOCK_TYPES, true)) $blocks[] = $part;
        }
        return $blocks;
    }

    /**
     * What each picture of one content list is: inline bytes, a file, or a remote address.
     *
     * @return list<array{origin:string,data?:mixed,path?:string}>
     */
    public static function contentEntries($content): array
    {
        $entries = [];
        foreach (self::pictureBlocks($content) as $part) $entries[] = self::classify($part);
        return $entries;
    }

    /**
     * The time of a Codex item in milliseconds, or null. A made picture uses its completion time, so the file that was written
     * when the item ended is not a change. The history and the route use this one function (security review S6).
     *
     * @param array<string,mixed> $item
     */
    public static function itemTimeMs(array $item): ?int
    {
        // A made picture has no start time to fall back on: without a completion time the file shows as the current version (T5).
        $keys = (string)($item['type'] ?? '') === 'imageGeneration' ? ['completedAtMs', 'completed_at_ms'] : ['completedAtMs', 'completed_at_ms', 'startedAtMs'];
        foreach ($keys as $key) {
            if (is_int($item[$key] ?? null) && $item[$key] > 0) return (int)$item[$key];
        }
        return null;
    }

    /**
     * The pictures of one Codex tool item (imageView, imageGeneration). The field names of imageGeneration are not
     * confirmed on a live server: `result` (inline) and `savedPath` or `saved_path` are read.
     *
     * @param array<string,mixed> $item
     * @return list<array{origin:string,data?:mixed,path?:string}>
     */
    public static function codexToolEntries(array $item): array
    {
        $type = (string)($item['type'] ?? '');
        if ($type === 'imageView') {
            return [['origin' => 'file', 'path' => is_string($item['path'] ?? null) ? (string)$item['path'] : '']];
        }
        if ($type === 'imageGeneration') {
            $result = $item['result'] ?? null;
            if (is_string($result) && $result !== '' || LongValueSkipper::isMarker($result)) return [['origin' => 'inline', 'data' => $result]];
            $path = $item['savedPath'] ?? $item['saved_path'] ?? null;
            if (is_string($path) && $path !== '') return [['origin' => 'file', 'path' => $path]];
        }
        return [];
    }

    /** @param array<string,mixed> $part @return array{origin:string,data?:mixed,path?:string} */
    private static function classify(array $part): array
    {
        if ((string)($part['type'] ?? '') === 'localImage') {
            return ['origin' => 'file', 'path' => is_string($part['path'] ?? null) ? (string)$part['path'] : ''];
        }
        $source = $part['source'] ?? null;
        if (is_array($source) && !LongValueSkipper::isMarker($source)) {
            return (string)($source['type'] ?? '') === 'base64' ? ['origin' => 'inline', 'data' => $source['data'] ?? null] : ['origin' => 'remote'];
        }
        foreach (['url', 'image_url'] as $key) {
            $value = $part[$key] ?? null;
            if (is_array($value) && !LongValueSkipper::isMarker($value)) $value = $value['url'] ?? null;
            if (LongValueSkipper::isMarker($value)) {
                return str_starts_with(LongValueSkipper::markerHead($value), 'data:') ? ['origin' => 'inline', 'data' => $value] : ['origin' => 'remote'];
            }
            if (is_string($value)) {
                return str_starts_with($value, 'data:') ? ['origin' => 'inline', 'data' => $value] : ['origin' => 'remote'];
            }
        }
        return ['origin' => 'remote'];
    }

    /**
     * The list of a history reply: one small record for each picture (at most 20).
     *
     * @param list<array{origin:string,data?:mixed,path?:string}> $entries
     * @param array{pictures:bool,files:bool,agent:bool} $settings
     * @return list<array<string,mixed>>
     */
    public static function describe(array $entries, string $kind, string $hint, array $settings, ?int $messageTimeMs): array
    {
        $list = [];
        foreach (array_slice($entries, 0, self::MAX_LISTED) as $index => $entry) {
            $info = ['state' => 'ok', 'width' => null, 'height' => null];
            if ($entry['origin'] === 'inline') {
                // A row that cannot be read gives a failure state for its picture. It never breaks the history page.
                try {
                    $info = self::inlineInfo($entry['data'] ?? null);
                } catch (\Throwable $e) {
                    $info = ['state' => 'gone', 'width' => null, 'height' => null];
                }
            } elseif ($entry['origin'] === 'db') {
                $info = self::infoFromHead((string)($entry['head'] ?? ''), (int)($entry['chars'] ?? 0));
            } elseif ($entry['origin'] === 'remote') $info['state'] = 'refused';
            elseif (($entry['path'] ?? '') === '') $info['state'] = 'gone';
            if (!self::allowed($entry['origin'], $kind, $settings)) $info['state'] = 'off';
            $row = ['index' => $index, 'hint' => $hint, 'width' => $info['width'], 'height' => $info['height'], 'state' => $info['state']];
            // A file of Codex that has no message time cannot be checked for a change: the page says it is the current file.
            if ($entry['origin'] === 'file' && $messageTimeMs === null && $info['state'] === 'ok') $row['caption'] = 'current';
            $list[] = $row;
        }
        return $list;
    }

    /** @param array{pictures:bool,files:bool,agent:bool} $settings */
    private static function allowed(string $origin, string $kind, array $settings): bool
    {
        if (empty($settings['pictures'])) return false;
        if ($kind === 'tool' && empty($settings['agent'])) return false;
        if ($origin === 'file' && empty($settings['files'])) return false;
        return true;
    }

    /** @return array{state:string,width:?int,height:?int} */
    private static function inlineInfo($data): array
    {
        if (is_string($data)) {
            $head = $data;
            $encoded = strlen($data);
        } elseif (LongValueSkipper::isMarker($data)) {
            $head = LongValueSkipper::markerHead($data);
            $encoded = LongValueSkipper::markerLength($data);
        } else {
            return ['state' => 'gone', 'width' => null, 'height' => null];
        }
        return self::infoFromHead($head, $encoded);
    }

    /** @return array{state:string,width:?int,height:?int} */
    private static function infoFromHead(string $head, int $encoded): array
    {
        $prefix = strlen($head) - strlen(PictureTypeCheck::stripDataUrl($head));
        $found = PictureTypeCheck::inspectBase64Head($head);
        if ($found === null) return ['state' => 'type', 'width' => null, 'height' => null];
        $decoded = intdiv(max(0, $encoded - $prefix) * 3, 4);
        $state = 'ok';
        if ($decoded > PictureTypeCheck::MAX_BYTES) $state = 'too_large';
        elseif ($found['width'] !== null && !PictureTypeCheck::sizeAllowed($found['width'], $found['height'])) $state = 'too_large';
        return ['state' => $state, 'width' => $found['width'], 'height' => $found['height']];
    }

    // ------------------------------------------------------------------ find one picture

    /**
     * Find one picture and check it. On success the answer holds an open picture (call send() with it, then it closes).
     *
     * @return array{ok:true,picture:array<string,mixed>}|array{ok:false,reason:string}
     */
    public function open(
        string $routeWorkspaceId,
        string $workspaceId,
        ?string $expectedConversationId,
        ?int $expectedBindingRevision,
        ?int $expectedRuntimeEpoch,
        string $kind,
        string $messageId,
        $index,
        string $hint
    ): array {
        try {
            return $this->openChecked($routeWorkspaceId, $workspaceId, $expectedConversationId, $expectedBindingRevision, $expectedRuntimeEpoch, $kind, $messageId, $index, $hint);
        } catch (\Throwable $e) {
            // Any failure of a row, a file or a value is one reason code. No exception text leaves the route.
            return self::fail('gone');
        }
    }

    /** @return array{ok:true,picture:array<string,mixed>}|array{ok:false,reason:string} */
    private function openChecked(
        string $routeWorkspaceId,
        string $workspaceId,
        ?string $expectedConversationId,
        ?int $expectedBindingRevision,
        ?int $expectedRuntimeEpoch,
        string $kind,
        string $messageId,
        $index,
        string $hint
    ): array {
        // 1. The binding. The page must hold the current conversation, binding and run.
        // The service is asked with no expectation, so a workspace that is not this one is `refused` and a page that is out of
        // date is `changed` (the service answers both with the same status). The page's three values are compared here.
        $binding = $this->bindings->read($routeWorkspaceId, $workspaceId);
        if (($binding['status'] ?? '') !== 'ok') return self::fail('refused');
        if (($binding['state'] ?? '') !== 'bound') return self::fail('changed');
        if ($expectedConversationId !== ($binding['conversationId'] ?? null)
            || $expectedBindingRevision !== ($binding['bindingRevision'] ?? null)
            || $expectedRuntimeEpoch !== ($binding['runtimeEpoch'] ?? null)) {
            return self::fail('changed');
        }
        if (!in_array($kind, ['message', 'tool', 'sent', 'queued'], true)) return self::fail('refused');

        // 2. The settings that do not depend on the picture.
        $settings = self::settingsFor((string)($binding['workspaceId'] ?? $workspaceId));
        if (empty($settings['pictures']) || ($kind === 'tool' && empty($settings['agent']))) return self::fail('off');
        // A picture that a person sent from the workspace folder is a file of the folder: it needs the folder setting too.
        if (in_array($kind, ['sent', 'queued'], true) && empty($settings['files'])) return self::fail('off');

        // 3. The message and the picture.
        if (!is_int($index) || $index < 0 || $index >= self::MAX_LISTED) return self::fail('gone');
        if ($messageId === '' || strlen($messageId) > 200) return self::fail('gone');
        $agent = (string)($binding['agent'] ?? '');
        $folder = (string)($binding['workspacePath'] ?? '');
        if ($kind === 'queued') {
            // #1573: a picture of a message that still waits. The id is the one of the upload; the list of uploads names the file.
            $path = $folder === '' ? null : (self::$filesForTests ?? new WebChatFileService())->sentPicture((string)($binding['workspaceId'] ?? $workspaceId), $messageId, $folder);
            $found = $path === null ? ['reason' => 'gone'] : $this->openWorkspaceFile($path, $folder, null);
        } elseif ($agent === 'claude-code') $found = $this->findClaude($binding, $kind, $messageId, $index, $hint);
        elseif ($agent === 'codex-cli') $found = $this->findCodex($binding, $kind, $messageId, $index, $hint, $settings);
        elseif ($agent === 'opencode2') $found = $this->findOpencode2($binding, $kind, $messageId, $index, $hint);
        else return self::fail('refused');
        if (isset($found['reason'])) return self::fail((string)$found['reason']);
        if (!empty($found['agent']) && empty($settings['agent'])) {
            // A picture of a row that also holds a tool result is a picture of the agent (security review S3).
            self::closeSource($found);
            return self::fail('off');
        }

        // 4. The type and the size, from the first bytes only.
        $picture = $this->prepare($found);
        return isset($picture['reason']) ? self::fail((string)$picture['reason']) : ['ok' => true, 'picture' => $picture];
    }

    /** @return array{ok:false,reason:string} */
    private static function fail(string $reason): array
    {
        return ['ok' => false, 'reason' => $reason];
    }

    /**
     * @param array<string,mixed> $binding
     * @return array<string,mixed> A source (`b64`, `range` or `file`), or `reason`.
     */
    private function findClaude(array $binding, string $kind, string $messageId, int $index, string $hint): array
    {
        if ($hint === '' || preg_match('/^[0-9]{1,15}$/D', $hint) !== 1) return ['reason' => 'gone'];
        $offset = (int)$hint;
        $file = ($this->claudePath)($binding);
        if (!is_string($file) || $file === '' || is_link($file)) return ['reason' => 'gone'];
        // Non-blocking, and a regular file only (security review S4).
        $handle = @fopen($file, 'rbn');
        if ($handle === false) return ['reason' => 'gone'];
        $keep = false;
        try {
            $stat = @fstat($handle);
            if (!is_array($stat) || ($stat['mode'] & 0170000) !== 0100000 || $offset >= (int)$stat['size']) return ['reason' => 'gone'];
            // The hint must be the start of a row: the byte before it is a line end.
            if ($offset > 0) {
                if (@fseek($handle, $offset - 1) !== 0 || fread($handle, 1) !== "\n") return ['reason' => 'gone'];
            }
            if (@fseek($handle, $offset) !== 0) return ['reason' => 'gone'];
            $r = TranscriptRowReader::read($handle, self::ROW_KEEP_BYTES, self::ROW_SKIP_BUDGET);
            if ($r['status'] !== 'row' || !is_array($r['row'])) return ['reason' => 'gone'];
            $row = $r['row'];
            $rowBytes = (int)$r['consumed'];

            if ($kind === 'sent') {
                return $this->sentFile(WebChatService::claudeSentFiles($row, $offset, (string)($binding['workspacePath'] ?? '')), $messageId, $index, (string)($binding['workspacePath'] ?? ''));
            }
            if ($kind === 'message') {
                $unit = WebChatService::claudePictureContent($row, $offset);
                if ($unit === null || $unit['id'] !== $messageId) return ['reason' => 'gone'];
                $entries = self::contentEntries($unit['content']);
                $agent = !empty($unit['agent']);
            } else {
                $agent = false;
                $entries = self::claudeToolEntries($row, $messageId);
                if ($entries === null) return ['reason' => 'gone'];
            }
            if (!isset($entries[$index])) return ['reason' => 'gone'];
            $entry = $entries[$index];
            if ($entry['origin'] !== 'inline') return ['reason' => $entry['origin'] === 'remote' ? 'refused' : 'gone'];
            $data = $entry['data'] ?? null;
            if (is_string($data)) return ['source' => 'b64', 'data' => PictureTypeCheck::stripDataUrl($data), 'agent' => $agent];
            // A value that the reader skipped is read again from the file, from the place that the marker names. The marker
            // is checked first: a whole length, a place inside the row, and a head that is not empty (security review S1).
            $length = LongValueSkipper::markerLength($data);
            $place = LongValueSkipper::markerAt($data);
            $head = LongValueSkipper::markerHead($data);
            if ($place < 0 || $head === '' || $length < 4 || $place + $length > $rowBytes) return ['reason' => 'gone'];
            if ($length > intdiv(PictureTypeCheck::MAX_BYTES * 4, 3) + 8) return ['reason' => 'too_large'];
            $at = $offset + $place;
            if (@fseek($handle, $at) !== 0) return ['reason' => 'gone'];
            $first = (string)fread($handle, min(strlen($head), $length));
            if ($first !== $head) return ['reason' => 'changed'];
            $keep = true;
            return ['source' => 'range', 'handle' => $handle, 'at' => $at, 'chars' => $length, 'agent' => $agent];
        } finally {
            if (!$keep) @fclose($handle);
        }
    }

    /**
     * The picture entries of the `tool_result` block with one tool id in a Claude row. Null when the row has none.
     *
     * @param array<string,mixed> $row
     * @return ?list<array{origin:string,data?:mixed,path?:string}>
     */
    public static function claudeToolEntries(array $row, string $toolId): ?array
    {
        if (!empty($row['isMeta']) || !empty($row['isSidechain']) || !empty($row['isCompactSummary'])) return null;
        if ((string)($row['type'] ?? '') !== 'user') return null;
        $content = is_array($row['message'] ?? null) ? ($row['message']['content'] ?? null) : null;
        if (!is_array($content)) return null;
        $found = false;
        $entries = [];
        foreach ($content as $block) {
            if (!is_array($block) || ($block['type'] ?? '') !== 'tool_result' || ($block['tool_use_id'] ?? null) !== $toolId) continue;
            $found = true;
            foreach (self::contentEntries($block['content'] ?? null) as $entry) $entries[] = $entry;
        }
        return $found ? $entries : null;
    }

    /**
     * The picture entries of every `tool_result` block of a Claude row, grouped by tool id, in one pass over the row. The same
     * entries as claudeToolEntries() gives for each id (security review T4).
     *
     * @param array<string,mixed> $row
     * @return array<string,list<array{origin:string,data?:mixed,path?:string}>>
     */
    public static function claudeToolEntriesById(array $row): array
    {
        if (!empty($row['isMeta']) || !empty($row['isSidechain']) || !empty($row['isCompactSummary'])) return [];
        if ((string)($row['type'] ?? '') !== 'user') return [];
        $content = is_array($row['message'] ?? null) ? ($row['message']['content'] ?? null) : null;
        if (!is_array($content)) return [];
        $grouped = [];
        foreach ($content as $block) {
            if (!is_array($block) || ($block['type'] ?? '') !== 'tool_result' || !is_string($block['tool_use_id'] ?? null)) continue;
            $id = (string)$block['tool_use_id'];
            $grouped[$id] ??= [];
            foreach (self::contentEntries($block['content'] ?? null) as $entry) $grouped[$id][] = $entry;
        }
        return $grouped;
    }

    /**
     * @param array<string,mixed> $binding
     * @param array{pictures:bool,files:bool,agent:bool} $settings
     * @return array<string,mixed>
     */
    private function findCodex(array $binding, string $kind, string $messageId, int $index, string $hint, array $settings): array
    {
        if ($hint === '' || strlen($hint) > 200 || preg_match('/^[A-Za-z0-9_\-:.]+$/D', $hint) !== 1) return ['reason' => 'gone'];
        $items = ($this->codexItems)($binding, $hint, $messageId);
        if (!is_array($items)) return ['reason' => 'gone'];
        $item = null;
        foreach ($items as $entry) {
            $candidate = is_array($entry) ? (is_array($entry['item'] ?? null) ? $entry['item'] : $entry) : [];
            if (($candidate['id'] ?? null) === $messageId) { $item = $candidate; break; }
        }
        if ($item === null) return ['reason' => 'gone'];
        $type = (string)($item['type'] ?? '');
        if ($kind === 'sent') {
            if ($type !== 'userMessage') return ['reason' => 'gone'];
            $folder = (string)($binding['workspacePath'] ?? '');
            return $this->sentFile(WebChatService::codexSentFiles($item, $folder), $messageId, $index, $folder);
        }
        if ($kind === 'message') {
            if ($type !== 'userMessage') return ['reason' => 'gone'];
            $entries = self::contentEntries($item['content'] ?? null);
        } else {
            if (!in_array($type, ['imageView', 'imageGeneration'], true)) return ['reason' => 'gone'];
            $entries = self::codexToolEntries($item);
        }
        if (!isset($entries[$index])) return ['reason' => 'gone'];
        $entry = $entries[$index];
        if ($entry['origin'] === 'remote') return ['reason' => 'refused'];
        if (!self::allowed($entry['origin'], $kind, $settings)) return ['reason' => 'off'];
        if ($entry['origin'] === 'inline') {
            $data = $entry['data'] ?? null;
            if (!is_string($data)) return ['reason' => LongValueSkipper::isMarker($data) ? 'too_large' : 'gone'];
            return ['source' => 'b64', 'data' => PictureTypeCheck::stripDataUrl($data)];
        }
        return $this->openWorkspaceFile((string)($entry['path'] ?? ''), (string)($binding['workspacePath'] ?? ''), self::itemTimeMs($item));
    }

    /**
     * One picture of the files that a person sent. The message was read again from the record, so the path comes from the block
     * that the plugin wrote, never from the browser. The file then follows the same rules as a file of Codex.
     *
     * @param ?array{id:string,files:list<array<string,mixed>>,timeMs:?int} $unit
     * @return array<string,mixed>
     */
    private function sentFile(?array $unit, string $messageId, int $index, string $workspacePath): array
    {
        if ($unit === null || $unit['id'] !== $messageId || $workspacePath === '') return ['reason' => 'gone'];
        $file = $unit['files'][$index] ?? null;
        if (!is_array($file) || empty($file['picture']) || !is_string($file['where'] ?? null)) return ['reason' => 'gone'];
        return $this->openWorkspaceFile(rtrim($workspacePath, '/') . '/' . $file['where'], $workspacePath, $unit['timeMs']);
    }

    /**
     * The file rule for a picture file inside the workspace folder (WEB_CHAT_PICTURES.md, "The Codex file exception"). Nothing here reads a path that the browser
     * named: the path comes from the record of the thread. A file outside the folder and a missing file both give `gone`.
     *
     * @return array<string,mixed>
     */
    private function openWorkspaceFile(string $recorded, string $workspacePath, ?int $messageTimeMs): array
    {
        if ($recorded === '' || strlen($recorded) > 4096 || str_contains($recorded, "\0") || $recorded[0] !== '/' || $workspacePath === '') {
            return ['reason' => 'gone'];
        }
        foreach (explode('/', substr($recorded, 1)) as $segment) {
            if ($segment === '' || $segment === '.' || $segment === '..') return ['reason' => 'gone'];
        }
        $checked = self::checkedPath($recorded, $workspacePath);
        if ($checked === null) return ['reason' => 'gone'];
        [$real, $canonicalRoot, $canonicalReal] = $checked;
        $before = @lstat($real);
        // A pipe, a device or a folder is refused before it is opened. A file with other hard links is refused too: a hard
        // link is no link for the walk above, and an agent can make one to a file of its own user (security review).
        if (!is_array($before) || ($before['mode'] & 0170000) !== 0100000 || (int)$before['nlink'] > 1) return ['reason' => 'gone'];
        if ((int)$before['size'] > PictureTypeCheck::MAX_BYTES) return ['reason' => 'too_large'];
        if ((int)$before['size'] < 1) return ['reason' => 'gone'];
        // Non-blocking: a pipe that replaced the file after the check cannot hold the request (security review S4).
        $handle = @fopen($real, 'rbn');
        if ($handle === false) return ['reason' => 'gone'];
        $reason = null;
        $caption = false;
        if (self::$afterOpenForTests !== null) (self::$afterOpenForTests)();
        try {
            // Everything is checked again after the open (security review S5): the path, the links and the file itself.
            clearstatcache(true);
            $after = @fstat($handle);
            $again = self::checkedPath($recorded, $workspacePath);
            $now = @lstat($real);
            if (!is_array($after) || $again === null || $again[0] !== $real || !is_array($now)
                || ($after['mode'] & 0170000) !== 0100000 || (int)$after['nlink'] > 1
                || $after['dev'] !== $before['dev'] || $after['ino'] !== $before['ino']
                || $now['dev'] !== $after['dev'] || $now['ino'] !== $after['ino']) {
                $reason = 'changed';
            } elseif ($messageTimeMs !== null) {
                // A file that was written after the message is `changed`. A change time alone (the Unraid mover, chmod, a
                // restore) is not a write: then the file shows as the current version (security review S6).
                $limit = intdiv($messageTimeMs, 1000) + self::CODEX_FILE_GRACE_SECONDS;
                if ((int)$after['mtime'] > $limit) $reason = 'changed';
                elseif ((int)$after['ctime'] > $limit) $caption = true;
            }
        } finally {
            if ($reason !== null) @fclose($handle);
        }
        if ($reason !== null) return ['reason' => $reason];
        return ['source' => 'file', 'handle' => $handle, 'bytes' => (int)$after['size'], 'caption' => $caption];
    }

    /**
     * The resolved path of a recorded path, when it passes the rules of the folder: it is the recorded path, it is inside the
     * workspace folder, no part is a link, no part below the folder starts with a dot, no folder is called `secrets`, and it is
     * not a secret folder. Null otherwise.
     *
     * @return ?array{0:string,1:string,2:string} the real path, the folder and the path in pool form
     */
    private static function checkedPath(string $recorded, string $workspacePath): ?array
    {
        $root = @realpath($workspacePath);
        $real = @realpath($recorded);
        if (!is_string($root) || $root === '/' || !is_string($real)) return null;
        // The resolved path must be the recorded path (a link anywhere changes it), after the /mnt/user and pool forms match.
        if (self::canonicalForm($real) !== self::canonicalForm($recorded)) return null;
        $canonicalRoot = (PoolPathService::resolvePoolPath($root) ?? $root);
        $canonicalReal = self::canonicalForm($real);
        if (!str_starts_with($canonicalReal, $canonicalRoot . '/')) return null;
        $parts = explode('/', substr($canonicalReal, strlen($canonicalRoot) + 1));
        $walk = $canonicalRoot;
        foreach ($parts as $position => $segment) {
            if ($segment === '' || $segment[0] === '.') return null;
            // A folder called `secrets` at any level, in any letter case (security review S11).
            if ($position < count($parts) - 1 && strcasecmp($segment, 'secrets') === 0) return null;
            $walk .= '/' . $segment;
            if (is_link($walk)) return null;
        }
        if (SecretPaths::isSecretDir($real) || SecretPaths::isSecretDir($canonicalReal)) return null;
        return [$real, $canonicalRoot, $canonicalReal];
    }
    /** The path with its folder in the pool form when the share is on one pool only, so /mnt/user and the pool path compare equal. */
    private static function canonicalForm(string $path): string
    {
        $directory = dirname($path);
        $mapped = PoolPathService::resolvePoolPath($directory);
        return rtrim($mapped ?? $directory, '/') . '/' . basename($path);
    }

    // ------------------------------------------------------------------ check and send

    /**
     * Check the type and the size of a found source, from the first bytes only, and give it its final shape. The bytes that
     * were checked stay in the picture (`head`) and are the first bytes that go out (security review S8).
     *
     * @param array<string,mixed> $found
     * @return array<string,mixed> The picture (`mime`, `ext`, `bytes`, and its source), or `reason`.
     */
    private function prepare(array $found): array
    {
        $source = (string)$found['source'];
        $close = static function () use ($found): void {
            self::closeSource($found);
        };
        $headChars = 0;
        if ($source === 'file') {
            $bytes = (int)$found['bytes'];
            $head = (string)fread($found['handle'], min($bytes, PictureTypeCheck::HEAD_BYTES));
            $info = PictureTypeCheck::inspect($head);
        } elseif ($source === 'range') {
            $chars = (int)$found['chars'];
            @fseek($found['handle'], (int)$found['at']);
            $text = (string)fread($found['handle'], min($chars, self::HEAD_CHARS));
            $headChars = intdiv(strlen($text), 4) * 4;
            $head = $headChars > 0 ? base64_decode(substr($text, 0, $headChars), true) : false;
            $head = is_string($head) ? $head : '';
            $info = $head === '' ? null : PictureTypeCheck::inspect($head);
            $bytes = self::decodedLength($found['handle'], (int)$found['at'], $chars);
            if ($bytes === null) { $close(); return ['reason' => 'changed']; }
        } else {
            $text = (string)$found['data'];
            $bytes = self::b64Length($text);
            if ($bytes === null) return ['reason' => 'changed'];
            $headChars = min(intdiv(strlen($text), 4) * 4, self::HEAD_CHARS);
            $head = base64_decode(substr($text, 0, $headChars), true);
            $head = is_string($head) ? $head : '';
            $info = $head === '' ? null : PictureTypeCheck::inspect($head);
        }
        if ($info === null) { $close(); return ['reason' => 'type']; }
        // A header that gives no size is refused too: the pixel limit cannot be checked.
        if ($bytes > PictureTypeCheck::MAX_BYTES || !PictureTypeCheck::sizeAllowed($info['width'], $info['height'])) {
            $close();
            return ['reason' => 'too_large'];
        }
        return $found + ['mime' => $info['mime'], 'ext' => $info['ext'], 'length' => $bytes, 'head' => substr($head, 0, $bytes), 'headChars' => $headChars];
    }

    /** The decoded length of a whole base64 text, or null when it is not valid base64. */
    private static function b64Length(string $text): ?int
    {
        $length = strlen($text);
        if ($length < 4 || $length % 4 !== 0) return null;
        $body = rtrim($text, '=');
        $padding = $length - strlen($body);
        if ($padding > 2 || strspn($body, 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789+/') !== strlen($body)) return null;
        return intdiv($length, 4) * 3 - $padding;
    }

    /**
     * Check a range of base64 characters in a file, piece by piece, and give its decoded length. Null when a byte is not
     * base64 or the length is not a whole number of groups. Memory stays at one piece.
     *
     * @param resource $handle
     */
    private static function decodedLength($handle, int $at, int $chars): ?int
    {
        if ($chars < 4 || $chars % 4 !== 0 || @fseek($handle, $at) !== 0) return null;
        $left = $chars;
        $padding = 0;
        while ($left > 0) {
            $piece = fread($handle, min(self::PIECE_CHARS, $left));
            if (!is_string($piece) || $piece === '') return null;
            $left -= strlen($piece);
            $body = $piece;
            if ($left === 0) {
                $trimmed = rtrim($piece, '=');
                $padding = strlen($piece) - strlen($trimmed);
                if ($padding > 2) return null;
                $body = $trimmed;
            }
            if (strspn($body, 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789+/') !== strlen($body)) return null;
        }
        return intdiv($chars, 4) * 3 - $padding;
    }

    /**
     * Send the picture with its headers, in pieces, and close it. The caller has not sent any byte yet.
     *
     * @param array<string,mixed> $picture
     */
    public function send(array $picture): void
    {
        $deadline = microtime(true) + self::SEND_SECONDS;
        header('Content-Type: ' . $picture['mime']);
        header('Content-Length: ' . (int)$picture['length']);
        header('Cache-Control: no-store');
        header('X-Content-Type-Options: nosniff');
        header("Content-Security-Policy: default-src 'none'; sandbox");
        header('Cross-Origin-Resource-Policy: same-origin');
        header('Content-Disposition: inline; filename="picture.' . $picture['ext'] . '"');
        // A file that is only known from its present state: the page shows the caption "Current version of the file".
        if (!empty($picture['caption'])) header('X-Aicli-Picture-Caption: current');
        foreach (self::pieces($picture) as $piece) {
            echo $piece;
            if (function_exists('flush')) @flush();
            if (microtime(true) > $deadline) break;
        }
        self::closeSource($picture);
    }

    /** Close the file or the database of a picture. @param array<string,mixed> $source */
    public static function closeSource(array $source): void
    {
        if (isset($source['handle']) && is_resource($source['handle'])) @fclose($source['handle']);
        if (isset($source['db']) && $source['db'] instanceof \SQLite3) @$source['db']->close();
    }

    /**
     * The decoded bytes of a picture in pieces of at most 48 KiB, up to the checked length and no further. The first piece
     * is the head that was checked. Memory stays at one piece.
     *
     * @param array<string,mixed> $picture
     * @return \Generator<int,string>
     */
    public static function pieces(array $picture): \Generator
    {
        $source = (string)$picture['source'];
        $length = (int)$picture['length'];
        $head = (string)($picture['head'] ?? '');
        $sent = 0;
        if ($head !== '') {
            $sent = strlen($head);
            yield $head;
        }
        if ($source === 'b64') {
            $text = (string)$picture['data'];
            for ($i = (int)($picture['headChars'] ?? 0); $i < strlen($text) && $sent < $length; $i += self::PIECE_CHARS) {
                $piece = base64_decode(substr($text, $i, self::PIECE_CHARS), true);
                if ($piece === false) return;
                $piece = substr($piece, 0, $length - $sent);
                $sent += strlen($piece);
                yield $piece;
            }
            return;
        }
        $handle = $picture['handle'];
        if ($source === 'file') {
            @fseek($handle, $sent);
            while ($sent < $length) {
                $piece = fread($handle, min(49152, $length - $sent));
                if (!is_string($piece) || $piece === '') return;
                $sent += strlen($piece);
                yield $piece;
            }
            return;
        }
        $consumed = (int)($picture['headChars'] ?? 0);
        @fseek($handle, (int)$picture['at'] + $consumed);
        $left = (int)$picture['chars'] - $consumed;
        while ($left > 0 && $sent < $length) {
            $piece = fread($handle, min(self::PIECE_CHARS, $left));
            if (!is_string($piece) || $piece === '') return;
            $left -= strlen($piece);
            $decoded = base64_decode($piece, true);
            if ($decoded === false) return;
            $decoded = substr($decoded, 0, $length - $sent);
            $sent += strlen($decoded);
            yield $decoded;
        }
    }
    // ------------------------------------------------------------------ OpenCode 2

    /**
     * The message of a tool step is a reply of the agent. A scalar subquery on purpose: a newer SQLite (seen with 3.54) turns `EXISTS (…)` into a
     * join and can then scan every reply of the conversation for each step (#1476: 107 ms for one step, 12 s for one page).
     */
    public const ASSISTANT_ROW = "(SELECT mm.type FROM session_message mm WHERE mm.id = t.message_id AND mm.session_id = t.session_id) = 'assistant'";

    private const DB_FILES = ['message' => ['table' => 'session_message', 'array' => '$.files', 'field' => 'data'],
        'tool' => ['table' => 'session_part', 'array' => '$.state.content', 'field' => 'uri']];

    /**
     * The pictures of one OpenCode 2 message (`message`: the `files` of a user message) or tool part (`tool`: the `file` items of
     * its content whose `uri` is a data: address). A path, a file:, http: or media: address is never read or followed. Only the
     * length and the first characters of each value leave the database. The history and the route both use this function, so
     * an index means the same picture. At most 100 pictures are listed.
     *
     * @return list<array{origin:string,key:int,chars:int,head:string,ordinal:int,messageId:string}>
     */
    public static function opencode2Entries(\SQLite3 $db, string $kind, string $sessionId, string $messageId, int $ordinal): array
    {
        if (!isset(self::DB_FILES[$kind]) || $sessionId === '' || $messageId === '') return [];
        $spec = self::DB_FILES[$kind];
        // The rows of one page ask this once per step, so the check of the message must be a lookup by its id (ASSISTANT_ROW).
        $array = $spec['array'];
        $value = "json_extract(t.data, '{$array}[' || j.key || '].{$spec['field']}')";
        if ($kind === 'message') {
            $sql = "SELECT j.key AS k, length({$value}) AS n, substr({$value}, 1, CASE WHEN j.key < " . self::MAX_LISTED . " THEN :head ELSE 0 END) AS h"
                . " FROM session_message t, json_each(t.data, '{$array}') j"
                . " WHERE t.id = :id AND t.session_id = :sid AND t.type = 'user'"
                . " AND json_extract(t.data, '{$array}[' || j.key || '].mime') LIKE 'image/%' AND typeof({$value}) = 'text' ORDER BY j.key LIMIT 100";
        } else {
            $sql = "SELECT j.key AS k, length({$value}) AS n, substr({$value}, 1, CASE WHEN j.key < " . self::MAX_LISTED . " THEN :head ELSE 0 END) AS h"
                . " FROM session_part t, json_each(t.data, '{$array}') j"
                . " WHERE t.message_id = :id AND t.session_id = :sid AND t.ordinal = :ordinal AND t.type = 'tool'"
                . ' AND ' . self::ASSISTANT_ROW
                . " AND json_extract(t.data, '{$array}[' || j.key || '].type') = 'file' AND substr({$value}, 1, 11) = 'data:image/' ORDER BY j.key LIMIT 100";
        }
        $statement = @$db->prepare($sql);
        if ($statement === false) return [];
        $statement->bindValue(':head', 100 + self::HEAD_CHARS, SQLITE3_INTEGER);
        $statement->bindValue(':id', $messageId, SQLITE3_TEXT);
        $statement->bindValue(':sid', $sessionId, SQLITE3_TEXT);
        if ($kind === 'tool') $statement->bindValue(':ordinal', $ordinal, SQLITE3_INTEGER);
        $result = @$statement->execute();
        $entries = [];
        while ($result !== false && is_array($row = $result->fetchArray(SQLITE3_ASSOC))) {
            if (!is_int($row['k'] ?? null) || !is_int($row['n'] ?? null) || $row['n'] < 1) continue;
            $entries[] = ['origin' => 'db', 'key' => $row['k'], 'chars' => $row['n'], 'head' => (string)($row['h'] ?? ''), 'ordinal' => $ordinal, 'messageId' => $messageId];
        }
        return $entries;
    }

    /**
     * Find one OpenCode 2 picture. The id and the hint of the page name the row; the row must belong to the bound session, whose
     * folder and sub-agent rule are the rule of the history reader.
     *
     * @param array<string,mixed> $binding
     * @return array<string,mixed> A `db` source, or `reason`.
     */
    private function findOpencode2(array $binding, string $kind, string $messageId, int $index, string $hint): array
    {
        $rowId = '';
        $ordinal = 0;
        if ($kind === 'message' || $kind === 'sent') {
            if (preg_match('/^opencode2-([A-Za-z0-9_\-]{1,120})$/D', $messageId, $m) !== 1) return ['reason' => 'gone'];
            $rowId = $m[1];
        } else {
            if (preg_match('/^opencode2-tool-([A-Za-z0-9_\-]{1,120})-(\d{1,6})$/D', $messageId, $m) !== 1) return ['reason' => 'gone'];
            $rowId = $m[1];
            $ordinal = (int)$m[2];
            if ($hint !== $rowId . ':' . $ordinal) return ['reason' => 'gone'];
        }
        $path = ($this->opencode2Db)($binding);
        if (!is_string($path) || $path === '' || !class_exists('SQLite3')) return ['reason' => 'gone'];
        try {
            $db = new \SQLite3($path, SQLITE3_OPEN_READONLY);
        } catch (\Throwable $e) {
            return ['reason' => 'gone'];
        }
        try {
            $db->busyTimeout(500);
            if (!WebChatService::opencode2SessionMatches($db, $binding)) return ['reason' => 'gone'];
            $sessionId = (string)$binding['conversationId'];
            if ($kind === 'message' || $kind === 'sent') {
                $seq = @$db->prepare("SELECT seq FROM session_message WHERE id = :id AND session_id = :sid AND type = 'user'");
                if ($seq === false) return ['reason' => 'gone'];
                $seq->bindValue(':id', $rowId, SQLITE3_TEXT);
                $seq->bindValue(':sid', $sessionId, SQLITE3_TEXT);
                $r = @$seq->execute();
                $row = $r === false ? false : $r->fetchArray(SQLITE3_NUM);
                if (!is_array($row) || (string)$row[0] !== $hint) return ['reason' => 'gone'];
            }
            if ($kind === 'sent') {
                $folder = (string)($binding['workspacePath'] ?? '');
                return $this->sentFile(WebChatService::opencode2SentFiles($db, $sessionId, $rowId, $folder), $messageId, $index, $folder);
            }
            $entries = self::opencode2Entries($db, $kind, $sessionId, $rowId, $ordinal);
            if (!isset($entries[$index])) return ['reason' => 'gone'];
            $entry = $entries[$index];
            $spec = self::DB_FILES[$kind];
            $path = $spec['array'] . '[' . (int)$entry['key'] . '].' . $spec['field'];
            if ($kind === 'message') {
                $where = "t.id = :id AND t.session_id = :sid AND t.type = 'user'";
            } else {
                $where = "t.message_id = :id AND t.session_id = :sid AND t.ordinal = :ordinal AND t.type = 'tool'";
            }
            // The length is checked first. The value is read once, with one query, and goes on through the same base64 path as
            // the Codex pictures, so nothing is sent before the whole value is checked (security review T2).
            $limit = intdiv(PictureTypeCheck::MAX_BYTES * 4, 3) + 100;
            if ((int)$entry['chars'] > $limit) return ['reason' => 'too_large'];
            $value = @$db->prepare("SELECT CASE WHEN length(json_extract(t.data, '{$path}')) <= :max THEN json_extract(t.data, '{$path}') END FROM {$spec['table']} t WHERE {$where}");
            if ($value === false) return ['reason' => 'gone'];
            $value->bindValue(':max', $limit, SQLITE3_INTEGER);
            $value->bindValue(':id', $rowId, SQLITE3_TEXT);
            $value->bindValue(':sid', $sessionId, SQLITE3_TEXT);
            if ($kind === 'tool') $value->bindValue(':ordinal', $ordinal, SQLITE3_INTEGER);
            $result = @$value->execute();
            $row = $result === false ? false : $result->fetchArray(SQLITE3_NUM);
            if (!is_array($row) || !is_string($row[0]) || strlen($row[0]) !== (int)$entry['chars']) return ['reason' => 'changed'];
            return ['source' => 'b64', 'data' => PictureTypeCheck::stripDataUrl($row[0]), 'agent' => $kind === 'tool'];
        } finally {
            @$db->close();
        }
    }
}
