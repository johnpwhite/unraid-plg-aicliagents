<?php
declare(strict_types=1);

namespace AICliAgents\Services;

/**
 * Reads the reply frames of a Codex app-server WebSocket in pieces, with bounded memory (#1437).
 *
 * An item can hold an inline picture of many MiB. The reader feeds the payload of each data message through
 * LongValueSkipper, so a picture never sits in memory: only the small JSON with markers is decoded. It has two
 * separate limits: the real text of one message, and the skipped data of one message. A message over either limit
 * gives the failure `too_large`; a broken frame gives `invalid`; a message that holds no JSON object gives
 * `undecodable`. The caller asks again for fewer items for `too_large` and `undecodable`.
 */
final class CodexReplyReader
{
    public const TOO_LARGE = 'too_large';
    public const INVALID = 'invalid';
    /** A complete data message that is not a JSON object (for example one that is nested too deep). */
    public const UNDECODABLE = 'undecodable';
    private const JSON_DEPTH = 512;

    private string $header = '';
    private int $remaining = 0;
    private int $opcode = 0;
    private bool $final = false;
    private int $messageOpcode = 0;
    private ?LongValueSkipper $skipper = null;
    private string $control = '';
    private ?string $failure = null;
    /** @var list<array{type:string,json:?array<string,mixed>}> */
    private array $messages = [];

    public function __construct(private int $keepLimit, private int $skipBudget, private int $pictureLimit = LongValueSkipper::PICTURE_VALUE_BYTES)
    {
    }

    /** `too_large`, `invalid` or null. After a failure the reader takes no more bytes. */
    public function failure(): ?string
    {
        return $this->failure;
    }

    /** True while a frame or a message is partly read (the time can end then; the caller asks for fewer items). */
    public function partial(): bool
    {
        return $this->header !== '' || $this->open || $this->skipper !== null;
    }

    /**
     * The messages that are complete since the last call. A data message has type `text` and its decoded JSON (null
     * when the JSON is broken). Other types are `close`, `ping` and `pong`.
     *
     * @return list<array{type:string,json:?array<string,mixed>}>
     */
    public function takeMessages(): array
    {
        $messages = $this->messages;
        $this->messages = [];
        return $messages;
    }

    public function feed(string $bytes): void
    {
        $offset = 0;
        $length = strlen($bytes);
        while ($offset < $length && $this->failure === null) {
            if ($this->remaining === 0 && !$this->frameOpen()) {
                $offset += $this->takeHeader($bytes, $offset);
                continue;
            }
            $take = min($this->remaining, $length - $offset);
            $this->payload(substr($bytes, $offset, $take));
            $offset += $take;
            $this->remaining -= $take;
            if ($this->remaining === 0 && $this->failure === null) $this->endFrame();
        }
    }

    private bool $open = false;

    private function frameOpen(): bool
    {
        return $this->open;
    }

    /** Collect header bytes. Returns how many bytes of the input it took. */
    private function takeHeader(string $bytes, int $offset): int
    {
        $took = 0;
        $need = $this->headerNeed();
        while ($took < strlen($bytes) - $offset && strlen($this->header) < $need) {
            $this->header .= $bytes[$offset + $took];
            $took++;
            $need = $this->headerNeed();
        }
        if (strlen($this->header) < $need || $need === 0) return $took;
        $this->startFrame();
        return $took;
    }

    private function headerNeed(): int
    {
        if (strlen($this->header) < 2) return 2;
        $code = ord($this->header[1]) & 0x7f;
        return $code < 126 ? 2 : ($code === 126 ? 4 : 10);
    }

    private function startFrame(): void
    {
        $first = ord($this->header[0]);
        $second = ord($this->header[1]);
        $code = $second & 0x7f;
        $this->final = ($first & 0x80) !== 0;
        $this->opcode = $first & 0x0f;
        $length = $code;
        if ($code === 126) {
            $length = (int)unpack('nlength', substr($this->header, 2, 2))['length'];
            if ($length < 126) { $this->fail(self::INVALID); return; }
        } elseif ($code === 127) {
            $parts = unpack('Nhigh/Nlow', substr($this->header, 2, 8));
            if ($parts['high'] !== 0) { $this->fail(self::TOO_LARGE); return; }
            $length = (int)$parts['low'];
            if ($length < 65536) { $this->fail(self::INVALID); return; }
        }
        $this->header = '';
        // A server frame is never masked and never uses a reserved bit or an unknown opcode.
        if (($first & 0x70) !== 0 || ($second & 0x80) !== 0 || !in_array($this->opcode, [0, 1, 2, 8, 9, 10], true)) {
            $this->fail(self::INVALID);
            return;
        }
        $control = $this->opcode >= 8;
        if ($control && (!$this->final || $length > 125 || ($this->opcode === 8 && $length === 1))) {
            $this->fail(self::INVALID);
            return;
        }
        if (!$control) {
            if ($this->opcode === 0 ? $this->messageOpcode === 0 : $this->messageOpcode !== 0) {
                $this->fail(self::INVALID);
                return;
            }
            if ($this->opcode !== 0) {
                $this->messageOpcode = $this->opcode;
                $this->skipper = new LongValueSkipper($this->keepLimit, $this->pictureLimit);
            }
        } else {
            $this->control = '';
        }
        $this->open = true;
        $this->remaining = $length;
        if ($length === 0) $this->endFrame();
    }

    private function payload(string $piece): void
    {
        if ($this->opcode >= 8) {
            $this->control .= $piece;
            return;
        }
        if ($this->skipper === null) return;
        $this->skipper->feed($piece);
        if ($this->skipper->overflowed() || $this->skipper->skipped() > $this->skipBudget) $this->fail(self::TOO_LARGE);
    }

    private function endFrame(): void
    {
        $this->open = false;
        if ($this->opcode >= 8) {
            $this->messages[] = ['type' => $this->opcode === 8 ? 'close' : ($this->opcode === 9 ? 'ping' : 'pong'), 'json' => null];
            $this->control = '';
            return;
        }
        if (!$this->final || $this->skipper === null) return;
        $json = json_decode($this->skipper->finish(), true, self::JSON_DEPTH);
        $this->skipper = null;
        $this->messageOpcode = 0;
        if (!is_array($json)) {
            // One message that cannot be decoded would otherwise be ignored for ever: the caller asks for fewer items.
            $this->fail(self::UNDECODABLE);
            return;
        }
        $this->messages[] = ['type' => 'text', 'json' => $json];
    }

    private function fail(string $reason): void
    {
        $this->failure = $reason;
        $this->open = false;
        $this->remaining = 0;
        $this->skipper = null;
    }
}
