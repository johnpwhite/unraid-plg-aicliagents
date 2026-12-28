<?php
/**
 * <module_context>
 *     <name>CodexAppServerClient</name>
 *     <description>One bounded JSON-RPC client over the Unix socket of a workspace's own Codex app-server (docs/specs/WEB_CHAT_VIEW.md,
 *     "Channel per agent" and "Structured send and live activity", Forgejo #1405). open() does the WebSocket upgrade and the
 *     initialize handshake. request() sends one call and waits for its answer. A single deadline covers the whole connection. It copies
 *     the pattern of WebChatService::readCodexPage() and does not change that file.</description>
 *     <dependencies>CodexRemoteRouter (WebSocket frames), CodexRemoteProcess (socket check). Tests inject the stream opener and the key.</dependencies>
 *     <constraints>It never starts a server and never connects to anything but the socket it is given. Only the methods in ALLOWED_METHODS
 *     can be sent: turn/steer (a chat message while a turn runs) and thread/goal/get|set|clear (the /goal command of the chat) but never thread/queue/*. It never logs or returns message text. Every failure is a plain result array;
 *     nothing throws. The result says whether the call went out (sent), so a caller can tell "nothing happened" from "the answer is lost".</constraints>
 * </module_context>
 */

namespace AICliAgents\Services;

use Closure;

class CodexAppServerClient
{
    /** The only requests this client sends. thread/queue/* is not here on purpose. */
    public const ALLOWED_METHODS = [
        'initialize', 'thread/read', 'thread/turns/list', 'thread/items/list', 'model/list', 'turn/start', 'turn/steer', 'turn/interrupt',
        // WEB_CHAT_GOAL.md R5: the goal of a thread, for the plugin's own connection only. The phone router (CodexRemoteRouter) does not allow them.
        'thread/goal/get', 'thread/goal/set', 'thread/goal/clear',
        // WEB_CHAT_SIDE_QUESTION.md: a copy of a thread in memory, for a side question.
        'thread/fork',
    ];

    private const MAX_MESSAGE_BYTES = 1048576;

    /** @var Closure(string):mixed */
    private Closure $opener;
    /** @var Closure():string */
    private Closure $keyGenerator;
    private float $budget;
    /** @var resource|null */
    private $stream = null;
    private string $buffer = '';
    private string $fragment = '';
    private int $fragmentOpcode = 0;
    /** @var list<array<string,mixed>> answers that arrived before their request asked for them */
    private array $answers = [];
    /** @var list<array{method:string,params:array<string,mixed>}> notices of the server that came while a request waited */
    private array $notices = [];
    private bool $keepNotices = false;
    private int $nextId = 1;
    private float $deadline = 0.0;

    public function __construct(?callable $opener = null, ?callable $keyGenerator = null, float $budgetSeconds = 4.0)
    {
        $this->opener = $opener !== null
            ? Closure::fromCallable($opener)
            : static function (string $socket) {
                $errno = 0;
                $error = '';
                return @stream_socket_client('unix://' . $socket, $errno, $error, 0.5, STREAM_CLIENT_CONNECT);
            };
        $this->keyGenerator = $keyGenerator !== null
            ? Closure::fromCallable($keyGenerator)
            : static fn(): string => base64_encode(random_bytes(16));
        $this->budget = max(0.2, min(10.0, $budgetSeconds));
    }

    /** Connect, upgrade and initialize. False on any failure; nothing stays open then. */
    public function open(string $socket): bool
    {
        $this->close();
        if ($socket === '' || $socket[0] !== '/' || str_contains($socket, "\0")) return false;
        try {
            $stream = ($this->opener)($socket);
            if (!is_resource($stream)) return false;
            $this->stream = $stream;
            $this->deadline = microtime(true) + $this->budget;
            stream_set_blocking($stream, false);
            $key = ($this->keyGenerator)();
            $upgrade = CodexRemoteRouter::websocketUpgradeRequest($key);
            if ($upgrade === '' || !$this->write($upgrade)) return $this->fail();
            $buffer = '';
            while (!str_contains($buffer, "\r\n\r\n")) {
                if (microtime(true) >= $this->deadline || strlen($buffer) > 16384) return $this->fail();
                $chunk = @fread($stream, 4096);
                if (is_string($chunk) && $chunk !== '') $buffer .= $chunk;
                else usleep(10000);
            }
            $split = strpos($buffer, "\r\n\r\n") + 4;
            $headers = substr($buffer, 0, $split);
            $this->buffer = substr($buffer, $split);
            if (!CodexRemoteRouter::websocketUpgradeAccepted($headers, $key)) return $this->fail();
            $init = $this->request('initialize', [
                'clientInfo' => ['name' => 'aicli-web-chat', 'title' => 'Web chat', 'version' => '1'],
                'capabilities' => ['experimentalApi' => true],
            ]);
            if (empty($init['ok'])) return $this->fail();
            $frame = CodexRemoteRouter::websocketClientFrame('{"jsonrpc":"2.0","method":"initialized"}', 1);
            if ($frame === '' || !$this->write($frame)) return $this->fail();
            return true;
        } catch (\Throwable) {
            return $this->fail();
        }
    }

    /**
     * One request and its answer.
     * @param array<string,mixed> $params
     * @return array{ok:bool,sent:bool,result?:array<string,mixed>,error?:array<string,mixed>}
     */
    public function request(string $method, array $params): array
    {
        if (!is_resource($this->stream) || !in_array($method, self::ALLOWED_METHODS, true)) return ['ok' => false, 'sent' => false];
        try {
            $id = 'aicli-chat-' . $this->nextId++;
            $json = json_encode([
                'jsonrpc' => '2.0', 'id' => $id, 'method' => $method,
                'params' => $params === [] ? new \stdClass() : $params,
            ], JSON_UNESCAPED_SLASHES);
            $frame = is_string($json) ? CodexRemoteRouter::websocketClientFrame($json, 1) : '';
            if ($frame === '') return ['ok' => false, 'sent' => false];
            if (!$this->write($frame)) return ['ok' => false, 'sent' => true];
            while (microtime(true) < $this->deadline) {
                $frames = CodexRemoteRouter::decodeWebSocketServerFrames($this->buffer, $this->fragment, $this->fragmentOpcode, self::MAX_MESSAGE_BYTES);
                if ($frames === null) return ['ok' => false, 'sent' => true];
                // One read can hold several frames. Keep the answers (they have an id and no method) for the next request.
                foreach ($frames as $frame) {
                    $decoded = json_decode((string)($frame['payload'] ?? ''), true);
                    if (is_array($decoded) && array_key_exists('id', $decoded) && !array_key_exists('method', $decoded)) {
                        $this->answers[] = $decoded;
                    } else {
                        $this->keepNotice($decoded);
                    }
                }
                if (count($this->answers) > 64) $this->answers = array_slice($this->answers, -64);
                foreach ($this->answers as $i => $decoded) {
                    if (($decoded['id'] ?? null) !== $id) continue;
                    unset($this->answers[$i]);
                    if (isset($decoded['error']) && is_array($decoded['error'])) {
                        return ['ok' => false, 'sent' => true, 'error' => $decoded['error']];
                    }
                    return is_array($decoded['result'] ?? null)
                        ? ['ok' => true, 'sent' => true, 'result' => $decoded['result']]
                        : ['ok' => false, 'sent' => true];
                }
                $chunk = @fread($this->stream, 65536);
                if (is_string($chunk) && $chunk !== '') $this->buffer .= $chunk;
                else usleep(10000);
            }
        } catch (\Throwable) {
            // fall through: the answer did not arrive
        }
        return ['ok' => false, 'sent' => true];
    }

    /** A side question waits for a whole turn: the time limit starts again and is longer, and the notices of the server are kept from now on. */
    public function extend(float $seconds): void
    {
        $this->deadline = microtime(true) + max(1.0, min(300.0, $seconds));
        $this->keepNotices = true;
    }

    /** Read the notices of the server until $done(method, params) says true, or the time limit. */
    public function listen(callable $done): bool
    {
        try {
            while (is_resource($this->stream) && microtime(true) < $this->deadline) {
                while ($this->notices !== []) {
                    $n = array_shift($this->notices);
                    if ($done($n['method'], $n['params']) === true) return true;
                }
                $chunk = @fread($this->stream, 65536);
                if (is_string($chunk) && $chunk !== '') $this->buffer .= $chunk;
                elseif (feof($this->stream)) return false;
                else { usleep(50000); continue; }
                $frames = CodexRemoteRouter::decodeWebSocketServerFrames($this->buffer, $this->fragment, $this->fragmentOpcode, self::MAX_MESSAGE_BYTES);
                if ($frames === null) return false;
                foreach ($frames as $frame) $this->keepNotice(json_decode((string)($frame['payload'] ?? ''), true));
            }
        } catch (\Throwable) {
            // The caller has what came until now.
        }
        return false;
    }

    private function keepNotice(mixed $decoded): void
    {
        if (!$this->keepNotices || !is_array($decoded) || !is_string($decoded['method'] ?? null) || array_key_exists('id', $decoded)) return;
        $this->notices[] = ['method' => $decoded['method'], 'params' => is_array($decoded['params'] ?? null) ? $decoded['params'] : []];
        if (count($this->notices) > 2000) array_shift($this->notices);
    }

    public function close(): void
    {
        $this->notices = [];
        $this->keepNotices = false;
        if (is_resource($this->stream)) @fclose($this->stream);
        $this->stream = null;
        $this->buffer = '';
        $this->fragment = '';
        $this->fragmentOpcode = 0;
        $this->answers = [];
        $this->nextId = 1;
    }

    public function __destruct()
    {
        $this->close();
    }

    private function fail(): bool
    {
        $this->close();
        return false;
    }

    private function write(string $bytes): bool
    {
        if (!is_resource($this->stream)) return false;
        $offset = 0;
        $length = strlen($bytes);
        while ($offset < $length && microtime(true) < $this->deadline) {
            $written = @fwrite($this->stream, substr($bytes, $offset));
            if ($written === false) return false;
            if ($written === 0) {
                usleep(10000);
                continue;
            }
            $offset += $written;
        }
        return $offset === $length;
    }
}
