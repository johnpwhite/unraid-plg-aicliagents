<?php
declare(strict_types=1);

namespace AICliAgents\Services;

/**
 * Copies JSON text into a small buffer and replaces each very long text value by a marker object (#1437).
 *
 * A pasted picture is a text value of hundreds of KiB. The skipper never keeps such a value: it passes the bytes
 * over and keeps the length and the first 256 bytes. The marker is an OBJECT, `{"@aicli_skipped":N,"head":"..."}`,
 * so it can never be mistaken for text that a person typed (a code that reads text sees an array, not a string).
 * A value of a picture key (`data`, `url`, ...) has a lower limit than other text. Feed the bytes in pieces; the
 * state (inside a string, after a backslash) is kept between pieces.
 */
final class LongValueSkipper
{
    /** A text value longer than this many bytes becomes a marker. */
    public const LONG_VALUE_BYTES = 131072;
    /** The same for the value of a picture key (`data` of a base64 picture, a data URL). */
    public const PICTURE_VALUE_BYTES = 8192;
    public const HEAD_BYTES = 256;
    public const MARKER_KEY = '@aicli_skipped';
    private const PICTURE_KEYS = ['data' => true, 'url' => true, 'base64' => true, 'result' => true, 'image_url' => true, 'b64_json' => true];

    private string $out = '';
    private bool $inString = false;
    private bool $escape = false;
    private bool $skipping = false;
    private int $stringLength = 0;
    private int $stringStart = 0;
    private int $skipLength = 0;
    private int $threshold = self::LONG_VALUE_BYTES;
    private string $headJson = '""';
    private int $skipped = 0;
    private bool $discard = false;
    private string $lastSignificant = '';
    private string $lastClosed = '';
    private string $currentKey = '';

    public function __construct(private int $keepLimit)
    {
    }

    /** Bytes of values that were skipped, and of everything after the real text went over its limit. */
    public function skipped(): int
    {
        return $this->skipped;
    }

    /** Real bytes that are kept. A text value that is still open does not count: it may still be skipped. */
    public function kept(): int
    {
        return $this->inString && !$this->skipping ? $this->stringStart : strlen($this->out);
    }

    /** True when the real text went over its limit. The rest of the input is only counted. */
    public function overflowed(): bool
    {
        return $this->discard;
    }

    /** The JSON text with the markers. Valid JSON only when the input was complete and not over its limit. */
    public function finish(): string
    {
        return $this->out;
    }

    /** True when the value is a marker that this class made. */
    public static function isMarker($value): bool
    {
        return is_array($value) && array_key_exists(self::MARKER_KEY, $value);
    }

    /** The first bytes of a skipped value (at most 256, valid text), or an empty string. */
    public static function markerHead($value): string
    {
        return self::isMarker($value) && is_string($value['head'] ?? null) ? (string)$value['head'] : '';
    }

    public function feed(string $data): void
    {
        if ($this->discard) {
            $this->skipped += strlen($data);
            return;
        }
        $i = 0;
        $n = strlen($data);
        while ($i < $n) {
            if (!$this->inString) {
                $quote = strpos($data, '"', $i);
                $segment = $quote === false ? substr($data, $i) : substr($data, $i, $quote - $i);
                $this->outside($segment);
                if ($quote === false) {
                    $this->out .= $segment;
                    break;
                }
                $this->out .= $segment . '"';
                $i = $quote + 1;
                $this->inString = true;
                $this->escape = false;
                $this->skipping = false;
                $this->stringLength = 0;
                $this->skipLength = 0;
                $this->stringStart = strlen($this->out);
                $isValue = $this->lastSignificant === ':';
                $key = $isValue ? $this->currentKey : '';
                $this->threshold = isset(self::PICTURE_KEYS[$key]) ? self::PICTURE_VALUE_BYTES : self::LONG_VALUE_BYTES;
                continue;
            }
            if ($this->escape) {
                // The byte after a backslash never ends the value, whatever it is.
                if ($this->skipping) {
                    $this->skipLength++;
                    $this->skipped++;
                } else {
                    $this->out .= $data[$i];
                    $this->stringLength++;
                }
                $i++;
                $this->escape = false;
                continue;
            }
            $length = strcspn($data, "\"\\", $i);
            if ($length > 0) {
                if ($this->skipping) {
                    $this->skipLength += $length;
                    $this->skipped += $length;
                } else {
                    $this->out .= substr($data, $i, $length);
                    $this->stringLength += $length;
                }
                $i += $length;
                // Checked before the closing quote is handled, so a value that starts and ends in one piece is skipped too.
                if (!$this->skipping && $this->stringLength > $this->threshold) $this->startSkipping();
            }
            if ($i < $n) {
                if ($data[$i] === '\\') {
                    $this->escape = true;
                    if ($this->skipping) {
                        $this->skipLength++;
                        $this->skipped++;
                    } else {
                        $this->out .= '\\';
                        $this->stringLength++;
                    }
                } else {
                    $this->closeString();
                }
                $i++;
            }
            if ($this->inString && !$this->skipping && $this->stringLength > $this->threshold) {
                $this->startSkipping();
            }
        }
        if ($this->kept() > $this->keepLimit) {
            $this->discard = true;
            $this->skipped += strlen($this->out);
            $this->out = '';
        }
    }

    /** Learn from the text between strings which string is a key, so the next value gets the right limit. */
    private function outside(string $segment): void
    {
        $trimmed = trim($segment);
        if ($trimmed === '') return;
        if ($trimmed[0] === ':' && $this->lastSignificant === '"') $this->currentKey = $this->lastClosed;
        $this->lastSignificant = $trimmed[strlen($trimmed) - 1];
    }

    private function startSkipping(): void
    {
        $this->skipping = true;
        $this->skipLength = $this->stringLength;
        $this->skipped += $this->stringLength;
        $this->headJson = self::safeHead(substr($this->out, $this->stringStart, self::HEAD_BYTES));
        $this->out = substr($this->out, 0, $this->stringStart);
    }

    private function closeString(): void
    {
        if ($this->skipping) {
            // The opening quote is already in the buffer: the marker object replaces the whole string.
            $this->out = substr($this->out, 0, -1)
                . '{"' . self::MARKER_KEY . '":' . $this->skipLength . ',"head":' . $this->headJson . '}';
            $this->lastClosed = '';
        } else {
            $this->out .= '"';
            $this->lastClosed = $this->stringLength <= 64 ? substr($this->out, $this->stringStart, $this->stringLength) : '';
        }
        $this->inString = false;
        $this->skipping = false;
        $this->lastSignificant = '"';
    }

    /** A JSON string literal for the first bytes of a value. The cut never splits an escape or a character. */
    private static function safeHead(string $raw): string
    {
        $cut = $raw;
        for ($attempt = 0; $attempt < 16 && $cut !== ''; $attempt++) {
            $decoded = json_decode('"' . $cut . '"');
            if (is_string($decoded)) return (string)json_encode($decoded);
            $cut = substr($cut, 0, -1);
        }
        return '""';
    }
}
