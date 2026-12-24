<?php
declare(strict_types=1);

namespace AICliAgents\Services;

/**
 * The real type and the size of a picture, read from its first bytes only (WEB_CHAT_PICTURES.md, section 4).
 *
 * The chat serves PNG, JPEG, GIF and WebP and nothing else. The declared type and the file extension are never used.
 * SVG, AVIF, HEIC and every other type give null. The size comes from the header, so a picture with a huge pixel count
 * is refused before any byte goes out.
 */
final class PictureTypeCheck
{
    public const MAX_BYTES = 10485760;
    public const MAX_PIXELS = 40000000;
    public const MAX_SIDE = 16384;
    /** How many bytes of a picture the check may need (a JPEG can hold a long block before its size). */
    public const HEAD_BYTES = 65536;

    /**
     * @return array{mime:string,ext:string,width:?int,height:?int}|null null when the bytes are not an allowed picture
     */
    public static function inspect(string $head): ?array
    {
        if (strlen($head) >= 24 && str_starts_with($head, "\x89PNG\r\n\x1a\n") && substr($head, 12, 4) === 'IHDR') {
            $size = unpack('Nw/Nh', substr($head, 16, 8));
            return self::result('image/png', 'png', (int)$size['w'], (int)$size['h']);
        }
        if (strlen($head) >= 10 && (str_starts_with($head, 'GIF87a') || str_starts_with($head, 'GIF89a'))) {
            [$w, $h] = self::gifSize($head);
            return self::result('image/gif', 'gif', $w, $h);
        }
        if (strlen($head) >= 3 && str_starts_with($head, "\xFF\xD8\xFF")) {
            [$w, $h] = self::jpegSize($head);
            return self::result('image/jpeg', 'jpg', $w, $h);
        }
        if (strlen($head) >= 16 && str_starts_with($head, 'RIFF') && substr($head, 8, 4) === 'WEBP') {
            [$w, $h] = self::webpSize($head);
            return self::result('image/webp', 'webp', $w, $h);
        }
        return null;
    }

    /**
     * The same check for the start of a base64 value (or a data URL). Only the start is decoded.
     *
     * @return array{mime:string,ext:string,width:?int,height:?int}|null
     */
    public static function inspectBase64Head(string $text): ?array
    {
        $text = self::stripDataUrl($text);
        $text = substr($text, 0, 5464);
        $text = substr($text, 0, intdiv(strlen($text), 4) * 4);
        if ($text === '') return null;
        $bytes = base64_decode($text, true);
        return is_string($bytes) ? self::inspect($bytes) : null;
    }

    /** The base64 part of a `data:image/...;base64,` value, or the text itself when it has no such prefix. */
    public static function stripDataUrl(string $text): string
    {
        if (str_starts_with($text, 'data:')) {
            $comma = strpos(substr($text, 0, 128), ',');
            return $comma === false ? '' : substr($text, $comma + 1);
        }
        return $text;
    }

    /** True when the size is inside the limits. A size that is not known is not allowed. */
    public static function sizeAllowed(?int $width, ?int $height): bool
    {
        if ($width === null || $height === null || $width < 1 || $height < 1) return false;
        return $width <= self::MAX_SIDE && $height <= self::MAX_SIDE && $width * $height <= self::MAX_PIXELS;
    }

    /** @return array{mime:string,ext:string,width:?int,height:?int} */
    private static function result(string $mime, string $ext, ?int $width, ?int $height): array
    {
        if ($width !== null && $height !== null && ($width < 1 || $height < 1)) { $width = null; $height = null; }
        return ['mime' => $mime, 'ext' => $ext, 'width' => $width, 'height' => $height];
    }

    /**
     * The size of a GIF. The limits must hold for the screen and for the first image, so the answer is the larger of each side.
     * The first image descriptor must lie in the bytes that were read; if it does not, the size is not known (null).
     *
     * @return array{0:?int,1:?int}
     */
    private static function gifSize(string $head): array
    {
        if (strlen($head) < 13) return [null, null];
        $screen = unpack('vw/vh/Cflags', substr($head, 6, 5));
        $i = 13;
        if (($screen['flags'] & 0x80) !== 0) $i += 3 * (1 << (($screen['flags'] & 7) + 1));
        $length = strlen($head);
        while ($i < $length) {
            $mark = ord($head[$i]);
            if ($mark === 0x2C) {
                if ($i + 10 > $length) return [null, null];
                $image = unpack('vx/vy/vw/vh', substr($head, $i + 1, 8));
                return [max((int)$screen['w'], (int)$image['w'] + (int)$image['x']), max((int)$screen['h'], (int)$image['h'] + (int)$image['y'])];
            }
            if ($mark !== 0x21 || $i + 2 >= $length) return [null, null];
            $i += 2;
            while ($i < $length) {
                $block = ord($head[$i]);
                $i += 1 + $block;
                if ($block === 0) break;
            }
        }
        return [null, null];
    }

    /** @return array{0:?int,1:?int} */
    private static function jpegSize(string $head): array
    {
        $length = strlen($head);
        $i = 2;
        while ($i + 4 <= $length) {
            if ($head[$i] !== "\xFF") return [null, null];
            $marker = ord($head[$i + 1]);
            if ($marker === 0xFF) { $i++; continue; }
            if ($marker === 0xD8 || ($marker >= 0xD0 && $marker <= 0xD7) || $marker === 0x01) { $i += 2; continue; }
            $segment = (int)unpack('n', substr($head, $i + 2, 2))[1];
            if ($segment < 2) return [null, null];
            $isFrame = $marker >= 0xC0 && $marker <= 0xCF && !in_array($marker, [0xC4, 0xC8, 0xCC], true);
            if ($isFrame) {
                if ($i + 9 > $length) return [null, null];
                $size = unpack('nh/nw', substr($head, $i + 5, 4));
                return [(int)$size['w'], (int)$size['h']];
            }
            $i += 2 + $segment;
        }
        return [null, null];
    }

    /** @return array{0:?int,1:?int} */
    private static function webpSize(string $head): array
    {
        $kind = substr($head, 12, 4);
        if ($kind === 'VP8X' && strlen($head) >= 30) {
            $w = (int)unpack('V', substr($head, 24, 3) . "\0")[1] + 1;
            $h = (int)unpack('V', substr($head, 27, 3) . "\0")[1] + 1;
            return [$w, $h];
        }
        if ($kind === 'VP8L' && strlen($head) >= 25 && $head[20] === "\x2F") {
            $bits = (int)unpack('V', substr($head, 21, 4))[1];
            return [($bits & 0x3FFF) + 1, (($bits >> 14) & 0x3FFF) + 1];
        }
        if ($kind === 'VP8 ' && strlen($head) >= 30 && substr($head, 23, 3) === "\x9D\x01\x2A") {
            $size = unpack('vw/vh', substr($head, 26, 4));
            return [(int)$size['w'] & 0x3FFF, (int)$size['h'] & 0x3FFF];
        }
        return [null, null];
    }
}
