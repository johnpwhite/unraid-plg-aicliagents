<?php
declare(strict_types=1);

namespace AICliAgents\Services;

/** Safe detail text for Web Chat activity (docs/specs/WEB_CHAT_FULL_ACTIVITY.md, #1502). */
final class ChatActivitySummary
{
    public const MAX_DETAIL_BYTES = 65536;

    /**
     * Mask detail text and cap it at 64 KiB. Invalid UTF-8 or NUL bytes are binary output.
     *
     * @return array{text:string,omittedBytes:int,binary:bool}
     */
    public static function safeText(string $text): array
    {
        if (str_contains($text, "\0") || preg_match('//u', $text) !== 1) {
            return ['text' => 'Binary output is not shown.', 'omittedBytes' => 0, 'binary' => true];
        }
        $masked = ChatToolSummary::mask($text);
        $size = strlen($masked);
        if ($size <= self::MAX_DETAIL_BYTES) return ['text' => $masked, 'omittedBytes' => 0, 'binary' => false];
        $marker = "\n… $size bytes total; some text is left out …\n";
        $keep = max(0, self::MAX_DETAIL_BYTES - strlen($marker));
        $headBytes = intdiv($keep, 2);
        $tailBytes = $keep - $headBytes;
        $head = substr($masked, 0, $headBytes);
        $tail = substr($masked, -$tailBytes);
        // Keep valid UTF-8 when a byte limit cuts through a code point.
        while ($head !== '' && preg_match('//u', $head) !== 1) $head = substr($head, 0, -1);
        while ($tail !== '' && preg_match('//u', $tail) !== 1) $tail = substr($tail, 1);
        $omitted = max(0, $size - strlen($head) - strlen($tail));
        $marker = "\n$omitted bytes left out\n";
        return ['text' => $head . $marker . $tail, 'omittedBytes' => $omitted, 'binary' => false];
    }
}
