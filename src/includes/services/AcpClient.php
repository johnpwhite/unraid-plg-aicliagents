<?php
declare(strict_types=1);

/**
 * <module_context>
 *     <name>AcpClient</name>
 *     <description>A JSON-RPC 2.0 client for the ACP stdio transport (docs/specs/WEB_CHAT_VIEW.md, W2-8, "The ACP client"). One JSON object for
 *     each line, in both directions. It reads from the agent's stdout and writes to the agent's stdin. It sends requests and notifications,
 *     answers requests of the agent, and reads without blocking (poll) or until one answer comes (call).</description>
 *     <dependencies>None. The streams come from the caller (proc_open pipes, or a socket pair in a test).</dependencies>
 *     <constraints>It offers no file system and no terminal: initializeParams() says false for both. It sends only the methods in ALLOWED_OUT,
 *     so it can never start a new conversation. A line over 1 MiB is dropped and reported. A message over 16 MiB is never sent. It never
 *     logs message text.</constraints>
 * </module_context>
 */

namespace AICliAgents\Services;

final class AcpClient
{
    public const MAX_LINE_BYTES = 1048576;
    public const MAX_MESSAGE_BYTES = 16777216;
    /** The only methods that the plugin sends to an agent. */
    public const ALLOWED_OUT = ['initialize', 'session/load', 'session/resume', 'session/prompt', 'session/cancel'];

    /** @var resource */
    private $in;
    /** @var resource */
    private $out;
    private string $buffer = '';
    private bool $skipping = false;
    private bool $eof = false;
    private int $nextId = 1;
    /** @var list<array<string,mixed>> messages that arrived while call() waited for its answer */
    private array $queue = [];
    /** The most messages that call() keeps for drain() when it has no handler: more than this are dropped. */
    public const MAX_QUEUE = 2000;
    /** @var ?callable():bool true when the caller wants every wait to end now (a stop request) */
    private $abort = null;

    /** @param callable():bool $check */
    public function setAbortCheck(callable $check): void
    {
        $this->abort = $check;
    }

    /**
     * @param resource $in stream to read from (the agent's stdout)
     * @param resource $out stream to write to (the agent's stdin)
     */
    public function __construct($in, $out)
    {
        $this->in = $in;
        $this->out = $out;
        @stream_set_blocking($in, false);
    }

    /** The `initialize` parameters: protocol 1, and NO file system and NO terminal for the agent to ask for. */
    public static function initializeParams(): array
    {
        return [
            'protocolVersion' => 1,
            'clientCapabilities' => [
                'fs' => ['readTextFile' => false, 'writeTextFile' => false],
                'terminal' => false,
            ],
            'clientInfo' => ['name' => 'aicliagents', 'title' => 'AI Cli Agents', 'version' => '1'],
        ];
    }

    /** Send a request. Returns its id. @throws \InvalidArgumentException a method that is not allowed. @throws \LengthException a message over 16 MiB. */
    public function request(string $method, array $params = []): int
    {
        $this->assertAllowed($method);
        $id = $this->nextId++;
        $this->write(['jsonrpc' => '2.0', 'id' => $id, 'method' => $method, 'params' => (object)$params]);
        return $id;
    }

    /** Send a notification (no answer comes). */
    public function notify(string $method, array $params = []): void
    {
        $this->assertAllowed($method);
        $this->write(['jsonrpc' => '2.0', 'method' => $method, 'params' => (object)$params]);
    }

    /** @param int|string $id the id of a request of the agent */
    public function respond($id, $result): void
    {
        $this->write(['jsonrpc' => '2.0', 'id' => $id, 'result' => $result]);
    }

    /** @param int|string $id */
    public function respondError($id, int $code, string $message): void
    {
        $this->write(['jsonrpc' => '2.0', 'id' => $id, 'error' => ['code' => $code, 'message' => $message]]);
    }

    /** True when the agent closed its output. */
    public function eof(): bool
    {
        return $this->eof;
    }

    /**
     * Send a request and wait for its answer. Other messages that arrive meanwhile are kept for drain().
     *
     * @return array{ok:bool,result?:mixed,error?:array<string,mixed>,reason?:string}
     */
    public function call(string $method, array $params, float $timeout, ?callable $onMessage = null): array
    {
        $id = $this->request($method, $params);
        $deadline = microtime(true) + $timeout;
        while (true) {
            if ($this->abort !== null && ($this->abort)()) return ['ok' => false, 'reason' => 'stopped'];
            $left = $deadline - microtime(true);
            if ($left <= 0) return ['ok' => false, 'reason' => 'timeout'];
            foreach ($this->poll(min($left, 0.2)) as $message) {
                if (($message['id'] ?? null) === $id && !isset($message['method'])) {
                    if (isset($message['error']) && is_array($message['error'])) return ['ok' => false, 'error' => $message['error']];
                    return ['ok' => true, 'result' => $message['result'] ?? null];
                }
                // Other messages go to the handler at once (a long replay is not kept in memory). Without a handler the queue is capped.
                if ($onMessage !== null) $onMessage($message);
                elseif (count($this->queue) < self::MAX_QUEUE) $this->queue[] = $message;
            }
            if ($this->eof) return ['ok' => false, 'reason' => 'closed'];
        }
    }

    /** The messages that call() set aside. */
    public function drain(): array
    {
        $out = $this->queue;
        $this->queue = [];
        return $out;
    }

    /**
     * Read what is there, waiting at most $timeout seconds for the first bytes.
     *
     * @return list<array<string,mixed>> messages; a line over the limit gives ['_error' => 'line_too_long'], a bad line ['_error' => 'bad_json']
     */
    public function poll(float $timeout = 0.0): array
    {
        $messages = [];
        if (!$this->eof && is_resource($this->in)) {
            $read = [$this->in];
            $write = $except = [];
            $sec = (int)floor($timeout);
            $usec = (int)(($timeout - $sec) * 1000000);
            $ready = @stream_select($read, $write, $except, $sec, $usec);
            if ($ready !== false && $ready > 0) {
                // A stream read returns one chunk of 8 KiB at most, so read until the pipe is empty or 512 KiB came in.
                $got = 0;
                while ($got < 524288) {
                    $chunk = @fread($this->in, 65536);
                    if ($chunk === '' || $chunk === false) {
                        if (feof($this->in)) $this->eof = true;
                        break;
                    }
                    $this->buffer .= $chunk;
                    $got += strlen($chunk);
                }
            }
        } elseif (!is_resource($this->in)) {
            $this->eof = true;
        }
        while (true) {
            $newline = strpos($this->buffer, "\n");
            if ($newline === false) {
                // A line that grows past the limit without an end is dropped now, and the rest of it is skipped.
                if (strlen($this->buffer) > self::MAX_LINE_BYTES) {
                    $this->buffer = '';
                    if (!$this->skipping) $messages[] = ['_error' => 'line_too_long'];
                    $this->skipping = true;
                }
                break;
            }
            $line = substr($this->buffer, 0, $newline);
            $this->buffer = (string)substr($this->buffer, $newline + 1);
            if ($this->skipping) {
                $this->skipping = false;
                continue;
            }
            if (strlen($line) > self::MAX_LINE_BYTES) {
                $messages[] = ['_error' => 'line_too_long'];
                continue;
            }
            $line = trim($line);
            if ($line === '') continue;
            $decoded = json_decode($line, true);
            if (!is_array($decoded)) {
                $messages[] = ['_error' => 'bad_json'];
                continue;
            }
            $messages[] = $decoded;
        }
        return $messages;
    }

    private function assertAllowed(string $method): void
    {
        if (!in_array($method, self::ALLOWED_OUT, true)) {
            throw new \InvalidArgumentException('The method ' . $method . ' is not allowed.');
        }
    }

    private function write(array $message): void
    {
        $line = json_encode($message, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        if (!is_string($line)) throw new \RuntimeException('The message cannot be encoded.');
        if (strlen($line) > self::MAX_MESSAGE_BYTES) throw new \LengthException('The message is over the 16 MiB limit.');
        $line .= "\n";
        $length = strlen($line);
        $offset = 0;
        $deadline = microtime(true) + 10.0;
        while ($offset < $length) {
            $written = @fwrite($this->out, substr($line, $offset));
            if ($written === false) throw new \RuntimeException('The agent closed its input.');
            if ($written === 0) {
                if (microtime(true) > $deadline) throw new \RuntimeException('The agent does not read its input.');
                usleep(5000);
                continue;
            }
            $offset += $written;
        }
    }
}
