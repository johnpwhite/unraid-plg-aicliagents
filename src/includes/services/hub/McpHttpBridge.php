<?php
/**
 * <module_context>
 *     <name>McpHttpBridge</name>
 *     <description>A stdio-to-HTTP bridge for a remote Config Hub MCP server that needs a secret in a header or in its URL
 *     (docs/specs/HUB_SECRET_LAUNCHER.md section 6, #1126). The agent talks JSON-RPC lines on STDIN and STDOUT. The bridge sends each
 *     line to the remote server with the resolved headers, and writes each answer as one line. Streamable HTTP (MCP 2025-03-26 and
 *     later) and the older HTTP+SSE transport are supported. The secret stays in this process: the agent file holds no value.</description>
 *     <dependencies>McpCurlMulti (the real HTTP client). The HTTP client is injected, so a test feeds fixed answers.</dependencies>
 *     <constraints>Nothing but JSON-RPC lines goes to STDOUT. A failure of a request with an id becomes a JSON-RPC error with that id: code -32000,
 *     a fixed text ("remote server: HTTP 401"), never a header, a body or any text that the remote server sent. STDERR gets the plain reason from the
 *     HTTP status or the curl error NUMBER, and the key name of a dropped secret. Every request with an id gets exactly one answer: the remote
 *     answer, or one error (a status that is not 2xx, an answer for no id, a stream that ends first, a stall, an answer that is too large).
 *     TLS is verified. A redirect is followed only inside the same origin, so a header never goes to another host; a 303 is followed as GET without
 *     a body. One message, one event and one long event stream are each limited to 16 MiB (maxMessage); a larger one ends the transfer. A request that
 *     receives no byte for STALL_SECONDS ends (the client option). The launcher refuses a secret over plain http except to the machine itself
 *     (McpLaunchService), so the bridge does not decide that. The legacy transport uses the endpoint as the server named it: the query of the
 *     event stream URL is not copied to it (the legacy transport treats the endpoint as opaque). OAuth is not handled.</constraints>
 * </module_context>
 */
namespace AICliAgents\Services\Hub;

class McpHttpBridge {

    public const MAX_MESSAGE = 16777216;
    /** Seconds without one received byte after which a POST ends (CURLOPT_LOW_SPEED_TIME). Ten minutes: a tool call may think long, but not for ever. */
    public const STALL_SECONDS = 600;
    private const MAX_HOPS = 3;
    private const WAIT_AT_END_SECONDS = 30;

    /** @var int the size limit; a test seam (default MAX_MESSAGE) */
    public int $maxMessage = self::MAX_MESSAGE;

    private string $transport;
    private string $url;
    /** @var array<string,string> */
    private array $headers;
    private object $http;
    /** @var callable */
    private $out;
    /** @var callable */
    private $err;
    /** @var list<string> */
    private array $dropped;

    private string $session = '';
    /** @var int counts the sessions: a new initialize adds one. An answer of an older one does not set the session id. */
    private int $generation = 0;
    /** @var array{host:string,port:int,addresses:list<string>}|array{} the checked addresses of the server's host name */
    private array $pin = [];
    private string $version = '';
    private bool $getStarted = false;
    private ?string $fatal = null;
    /** @var ?string the POST endpoint of the legacy transport, once the endpoint event came */
    private ?string $endpoint = null;
    /** @var list<string> lines that wait for the legacy endpoint */
    private array $queued = [];
    private int $pending = 0;
    /** @var array<string,bool> json id => true: a request id that has its one answer (a result, an error of the server, or our error) */
    private array $answered = [];
    /** @var array<string,mixed> json id => id: legacy transport, a request that waits for an answer on the event stream */
    private array $waiting = [];
    private bool $streamEnded = false;

    /**
     * @param array<string,string> $headers resolved headers from the Config Hub store
     * @param object $http client with start(array $req, callable $onHead, callable $onData, callable $onDone), poll(int $ms), busy(): int.
     *        $onData may return false to end the transfer (the client then calls $onDone with an error number).
     * @param callable $out fn(string $line): void, one JSON line for STDOUT
     * @param callable $err fn(string $line): void, one plain line for STDERR
     * @param list<string> $dropped keys of secrets that this workspace does not have
     */
    public function __construct(string $transport, string $url, array $headers, object $http, callable $out, callable $err, array $dropped = [], array $pin = []) {
        $this->pin = $pin;
        $this->transport = $transport === 'sse' ? 'sse' : 'http';
        $this->url = $url;
        $this->headers = $headers;
        $this->http = $http;
        $this->out = $out;
        $this->err = $err;
        $this->dropped = $dropped;
    }

    /** Set when the bridge must stop (exit 78): a plain reason. */
    public function fatal(): ?string {
        return $this->fatal;
    }

    // ---------- lines from the agent ----------

    /** Legacy HTTP+SSE: open the event stream. Streamable HTTP needs no open. */
    public function open(): void {
        if ($this->transport !== 'sse') return;
        $this->stream($this->url, 0);
    }

    public function handleLine(string $line): void {
        $line = trim($line);
        if ($line === '' || $this->fatal !== null) return;
        if (strlen($line) > $this->maxMessage) {
            $id = preg_match('/"id"\s*:\s*(-?\d{1,18}|"[^"\\\\]{0,64}")/', substr($line, 0, 4096), $m) === 1 ? json_decode($m[1]) : null;
            $this->fail($id, 'remote server: the message is too large');
            $this->note('a message of more than ' . (int)($this->maxMessage / 1048576) . ' MiB was refused');
            return;
        }
        if ($this->transport === 'sse') {
            if ($this->endpoint === null) { $this->queued[] = $line; return; }
            $this->postTo($this->endpoint, $line);
            return;
        }
        $this->postTo($this->url, $line);
    }

    /** STDIN ended: let the open requests finish, then close the session. Best effort. */
    public function finish(): void {
        $deadline = microtime(true) + self::WAIT_AT_END_SECONDS;
        while ($this->pending > 0 && microtime(true) < $deadline) $this->http->poll(50);
        if ($this->transport === 'http' && $this->session !== '') {
            $this->http->start($this->pinned(['method' => 'DELETE', 'url' => $this->url, 'headers' => $this->requestHeaders(false), 'body' => null]),
                static function (int $s, array $h): void {}, static function (string $c): void {}, static function (?int $e): void {});
            $until = microtime(true) + 3;
            while ($this->http->busy() > 0 && microtime(true) < $until) $this->http->poll(50);
        }
    }

    // ---------- requests ----------

    /**
     * Hold a request to the checked addresses of a pinned host name (plain http to a name on the local network).
     * @param array<string,mixed> $req
     * @return array<string,mixed>
     */
    private function pinned(array $req): array {
        if ($this->pin === []) return $req;
        $p = parse_url((string)$req['url']);
        if (!is_array($p) || strtolower((string)($p['host'] ?? '')) !== strtolower((string)$this->pin['host'])) return $req;
        $port = (int)($p['port'] ?? (strtolower((string)($p['scheme'] ?? '')) === 'https' ? 443 : 80));
        $req['resolve'] = [$this->pin['host'] . ':' . $port . ':' . implode(',', $this->pin['addresses'])];
        return $req;
    }

    /** @return array<string,string> */
    private function requestHeaders(bool $json): array {
        $h = $this->headers;
        $h['Accept'] = $json ? 'application/json, text/event-stream' : 'text/event-stream';
        if ($json) $h['Content-Type'] = 'application/json';
        if ($this->version !== '') $h['MCP-Protocol-Version'] = $this->version;
        if ($this->session !== '') $h['Mcp-Session-Id'] = $this->session;
        return $h;
    }

    private function postTo(string $url, string $line): void {
        $msgs = json_decode($line, true);
        // A new initialize starts a new session: the old Mcp-Session-Id must not go with it. The old session is closed
        // (best effort), and an answer to a request of the old session cannot set the id any more (generation).
        if (is_array($msgs) && ($msgs['method'] ?? null) === 'initialize') {
            if ($this->transport === 'http' && $this->session !== '') {
                try {
                    $this->http->start($this->pinned(['method' => 'DELETE', 'url' => $url, 'headers' => $this->requestHeaders(false), 'body' => null]),
                        static function (int $s, array $h): void {}, static function (string $c): void {}, static function (?int $e): void {});
                } catch (\Throwable $e) {
                    // Best effort: a failed close of the old session changes nothing.
                }
            }
            $this->session = '';
            $this->generation++;
        }
        $ids = [];
        if (is_array($msgs)) {
            $list = array_keys($msgs) === range(0, count($msgs) - 1) ? $msgs : [$msgs];
            foreach ($list as $m) if (is_array($m) && array_key_exists('id', $m) && isset($m['method'])) $ids[] = $m['id'];
        }
        $this->send(['method' => 'POST', 'url' => $url, 'headers' => $this->requestHeaders(true), 'body' => $line, 'stall' => self::STALL_SECONDS], $ids, 0);
    }

    /**
     * @param array<string,mixed> $req
     * @param list<mixed> $ids JSON-RPC ids that wait for an answer to this request
     */
    private function send(array $req, array $ids, int $hops, ?int $gen = null): void {
        $gen = $gen ?? $this->generation;
        $st = ['status' => 0, 'ct' => '', 'buf' => '', 'sse' => ['buf' => '', 'event' => '', 'data' => [], 'size' => 0], 'loc' => '', 'handled' => false];
        $this->pending++;
        $this->http->start($this->pinned($req),
            function (int $status, array $h) use (&$st, $gen): void {
                $st['status'] = $status;
                $st['ct'] = strtolower((string)($h['content-type'] ?? ''));
                $st['loc'] = (string)($h['location'] ?? '');
                $sid = (string)($h['mcp-session-id'] ?? '');
                if ($sid !== '' && $gen === $this->generation && $status >= 200 && $status < 300 && preg_match('/^[\x21-\x7E]{1,256}$/D', $sid) === 1) $this->session = $sid;
            },
            function (string $chunk) use (&$st, $ids): bool {
                if ($st['status'] < 200 || $st['status'] >= 300) return true;
                if (strpos($st['ct'], 'text/event-stream') !== false) {
                    $ok = $this->feedSse($st['sse'], $chunk, false);
                } else {
                    $st['buf'] .= $chunk;
                    $ok = strlen($st['buf']) <= $this->maxMessage;
                }
                if ($ok) return true;
                // Too large: end the transfer. The request gets one error and the memory is freed.
                $st['handled'] = true;
                $st['buf'] = '';
                $this->failAll($ids, 'remote server: the answer is too large');
                $this->note('an answer of more than ' . (int)($this->maxMessage / 1048576) . ' MiB was refused');
                return false;
            },
            function (?int $errno) use (&$st, $req, $ids, $hops, $gen): void {
                $this->pending--;
                if ($st['handled']) return;
                $this->done($st, $errno, $req, $ids, $hops, $gen);
            });
    }

    /** @param array<string,mixed> $st */
    private function done(array $st, ?int $errno, array $req, array $ids, int $hops, int $gen = 0): void {
        if ($errno !== null) {
            $why = self::curlReason($errno);
            $this->failAll($ids, 'remote server: ' . $why);
            $this->note($why);
            return;
        }
        $status = (int)$st['status'];
        if (in_array($status, [301, 302, 303, 307, 308], true) && $st['loc'] !== '') {
            $target = self::resolveUrl((string)$req['url'], (string)$st['loc']);
            if ($hops >= self::MAX_HOPS || $target === null || self::origin($target) !== self::origin((string)$req['url'])) {
                $this->failAll($ids, 'remote server: redirect to another host refused');
                $this->note('a redirect to another host was refused');
                return;
            }
            $req['url'] = $target;
            if ($status === 303) {
                // 303 See Other: fetch the other address with GET and no body.
                $req['method'] = 'GET';
                $req['body'] = null;
                unset($req['headers']['Content-Type']);
            }
            $this->send($req, $ids, $hops + 1, $gen);
            return;
        }
        if ($status < 200 || $status >= 300) {
            // A 1xx, a 3xx that is not followed (300, 304, a redirect without Location), a 4xx, a 5xx, or no status at all.
            $this->failAll($ids, 'remote server: HTTP ' . $status);
            $this->note('the remote server answered HTTP ' . $status);
            if (($status === 401 || $status === 403) && $this->dropped !== []) {
                $this->note('check the secret ' . implode(', ', $this->dropped));
            }
            return;
        }
        if (strpos((string)$st['ct'], 'text/event-stream') !== false) {
            $sse = $st['sse'];
            $this->feedSse($sse, '', true);
        } elseif ($status !== 202 && $status !== 204 && trim((string)$st['buf']) !== '') {
            $list = self::decodeMessages((string)$st['buf']);
            if ($list === null) {
                $this->failAll($ids, 'remote server: the answer is not JSON');
                return;
            }
            foreach ($list as $m) $this->emit($m);
        }
        // Every request id gets an answer. The legacy transport answers on the event stream, later.
        if ($this->transport === 'sse') {
            foreach ($ids as $id) $this->waiting[(string)json_encode($id)] = $id;
            if ($this->streamEnded) $this->failWaiting();
            return;
        }
        $this->failAll($ids, 'remote server: no answer');
    }

    /**
     * Decode one JSON-RPC body (one message or a batch) WITHOUT turning an empty object into an empty list: an answer is passed on as it came.
     * @return list<object>|null
     */
    private static function decodeMessages(string $json): ?array {
        $data = json_decode($json);
        if (is_object($data)) return [$data];
        if (!is_array($data)) return null;
        return array_values(array_filter($data, 'is_object'));
    }

    /** The optional event stream of Streamable HTTP, or the event stream of the legacy transport. */
    private function stream(string $url, int $hops): void {
        $st = ['status' => 0, 'ok' => false, 'sse' => ['buf' => '', 'event' => '', 'data' => [], 'size' => 0], 'loc' => '', 'over' => false];
        $req = ['method' => 'GET', 'url' => $url, 'headers' => $this->requestHeaders(false), 'body' => null];
        $legacy = $this->transport === 'sse';
        $this->http->start($this->pinned($req),
            function (int $status, array $h) use (&$st): void {
                $st['status'] = $status;
                $st['ok'] = $status >= 200 && $status < 300 && strpos(strtolower((string)($h['content-type'] ?? '')), 'text/event-stream') !== false;
                $st['loc'] = (string)($h['location'] ?? '');
            },
            function (string $chunk) use (&$st): bool {
                if (!$st['ok']) return true;
                if ($this->feedSse($st['sse'], $chunk, false)) return true;
                // A long stream that grows past the limit without a complete event: end it.
                $st['over'] = true;
                $this->note('the event stream sent more than ' . (int)($this->maxMessage / 1048576) . ' MiB without a complete event; it was ended');
                return false;
            },
            function (?int $errno) use (&$st, $legacy, $url, $hops): void {
                if ($legacy && $this->endpoint === null && $this->fatal === null) {
                    if (in_array($st['status'], [301, 302, 307, 308], true) && $st['loc'] !== '' && $hops < self::MAX_HOPS) {
                        $target = self::resolveUrl($url, (string)$st['loc']);
                        if ($target !== null && self::origin($target) === self::origin($url)) { $this->stream($target, $hops + 1); return; }
                    }
                    $this->fatal = $errno !== null && !$st['over'] ? self::curlReason($errno)
                        : ($st['over'] ? 'the event stream was too large' : 'the remote server did not send an endpoint event (HTTP ' . $st['status'] . ')');
                    $this->note($this->fatal);
                }
                if ($legacy) {
                    // The answers come on this stream: when it ends, each request that still waits gets one error.
                    $this->streamEnded = true;
                    $this->failWaiting();
                }
            });
    }

    /** The legacy event stream has ended: a request that waits for its answer will never get it. */
    private function failWaiting(): void {
        $ids = array_values($this->waiting);
        $this->waiting = [];
        $this->failAll($ids, 'remote server: the event stream ended before the answer');
    }

    // ---------- SSE ----------

    /**
     * Feed text to the parser of one event stream. Each complete event is handled at once. Returns false when the held text (a line
     * without end, or the data lines of one event) is larger than the limit: the caller ends the transfer.
     * @param array{buf:string,event:string,data:list<string>,size:int} $s
     */
    private function feedSse(array &$s, string $chunk, bool $final): bool {
        $s['buf'] .= $chunk;
        while (preg_match('/\r\n|\n|\r/', $s['buf'], $m, PREG_OFFSET_CAPTURE) === 1) {
            $line = substr($s['buf'], 0, $m[0][1]);
            $s['buf'] = substr($s['buf'], $m[0][1] + strlen($m[0][0]));
            if ($line === '') { $this->dispatchEvent($s); continue; }
            if ($line[0] === ':') continue;
            $p = strpos($line, ':');
            $field = $p === false ? $line : substr($line, 0, $p);
            $val = $p === false ? '' : ltrim(substr($line, $p + 1), ' ');
            if ($field === 'event') $s['event'] = $val;
            elseif ($field === 'data') { $s['data'][] = $val; $s['size'] += strlen($val) + 1; }
            if ($s['size'] + strlen($s['buf']) > $this->maxMessage) return false;
        }
        if ($s['size'] + strlen($s['buf']) > $this->maxMessage) return false;
        if ($final) {
            if ($s['buf'] !== '') { $s['data'][] = $s['buf']; $s['buf'] = ''; }
            $this->dispatchEvent($s);
        }
        return true;
    }

    /** @param array{buf:string,event:string,data:list<string>,size:int} $s */
    private function dispatchEvent(array &$s): void {
        $event = $s['event'] === '' ? 'message' : $s['event'];
        $data = implode("\n", $s['data']);
        $s['event'] = '';
        $s['data'] = [];
        $s['size'] = 0;
        if ($data === '') return;
        if ($event === 'endpoint' && $this->transport === 'sse') {
            $target = self::resolveUrl($this->url, trim($data));
            if ($target === null || self::origin($target) !== self::origin($this->url)) {
                $this->fatal = 'the remote server named an endpoint on another host; refused';
                $this->note($this->fatal);
                return;
            }
            $this->endpoint = $target;
            $queued = $this->queued;
            $this->queued = [];
            foreach ($queued as $line) $this->postTo($target, $line);
            return;
        }
        if ($event !== 'message') return;
        $list = self::decodeMessages($data);
        if ($list === null) { $this->note('an event that is not JSON was dropped'); return; }
        foreach ($list as $m) $this->emit($m);
    }

    // ---------- output ----------

    private function emit(object $msg): void {
        $line = (string)json_encode($msg, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);
        if (property_exists($msg, 'id') && (property_exists($msg, 'result') || property_exists($msg, 'error'))) {
            $key = (string)json_encode($msg->id);
            $this->answered[$key] = true;
            unset($this->waiting[$key]);
        }
        $pv = (isset($msg->result) && is_object($msg->result) && isset($msg->result->protocolVersion)) ? $msg->result->protocolVersion : null;
        if ($this->transport === 'http' && !$this->getStarted && is_string($pv)) {
            if (preg_match('/^\d{4}-\d{2}-\d{2}$/D', $pv) === 1) $this->version = $pv;
            ($this->out)($line);
            $this->getStarted = true;
            $this->stream($this->url, 0);
            return;
        }
        ($this->out)($line);
    }

    /** One error for each id that has no answer yet. An id never gets two answers. @param list<mixed> $ids */
    private function failAll(array $ids, string $text): void {
        foreach ($ids as $id) {
            $key = (string)json_encode($id);
            if (isset($this->answered[$key])) continue;
            $this->answered[$key] = true;
            unset($this->waiting[$key]);
            $this->fail($id, $text);
        }
    }

    /** @param mixed $id */
    private function fail($id, string $text): void {
        if ($id === null) return;
        ($this->out)((string)json_encode(['jsonrpc' => '2.0', 'id' => $id, 'error' => ['code' => -32000, 'message' => $text]], JSON_UNESCAPED_SLASHES));
    }

    private function note(string $text): void {
        ($this->err)($text);
    }

    // ---------- helpers ----------

    /** Plain words for a curl error number. Never a text from the remote server. */
    public static function curlReason(int $errno): string {
        $map = [6 => 'host not found', 7 => 'connection refused', 28 => 'timeout', 35 => 'TLS handshake failed', 51 => 'TLS certificate not accepted',
            58 => 'TLS certificate problem', 60 => 'TLS certificate not trusted', 52 => 'empty reply', 56 => 'connection lost'];
        return $map[$errno] ?? "transport error (curl $errno)";
    }

    /** scheme://host:port with the default port made explicit, lower case; '' when the URL has no host. */
    public static function origin(string $url): string {
        $p = parse_url($url);
        if (!is_array($p) || empty($p['scheme']) || empty($p['host'])) return '';
        $scheme = strtolower((string)$p['scheme']);
        $port = (int)($p['port'] ?? ($scheme === 'https' ? 443 : 80));
        return $scheme . '://' . strtolower((string)$p['host']) . ':' . $port;
    }

    /** An absolute URL for a reference (absolute, root-relative or relative), or null. */
    public static function resolveUrl(string $base, string $ref): ?string {
        if ($ref === '') return null;
        if (preg_match('#^[a-z][a-z0-9+.-]*://#i', $ref) === 1) return $ref;
        $p = parse_url($base);
        if (!is_array($p) || empty($p['scheme']) || empty($p['host'])) return null;
        $root = $p['scheme'] . '://' . $p['host'] . (isset($p['port']) ? ':' . $p['port'] : '');
        if ($ref[0] === '/') return strncmp($ref, '//', 2) === 0 ? null : $root . $ref;
        $dir = rtrim(substr((string)($p['path'] ?? '/'), 0, (int)strrpos((string)($p['path'] ?? '/'), '/') + 1), '/');
        return $root . $dir . '/' . $ref;
    }

    // ---------- the process ----------

    /**
     * Run the bridge on STDIN and STDOUT until STDIN ends. Returns the exit code.
     * @param array<string,mixed> $plan from McpLaunchService::plan() (kind http or sse)
     */
    public static function runProcess(array $plan, callable $say): int {
        if (!function_exists('curl_multi_init')) {
            $say('PHP has no curl, so a remote server cannot be bridged');
            return McpLaunchService::EXIT_CONFIG;
        }
        $http = new McpCurlMulti();
        $bridge = new self((string)$plan['kind'], (string)$plan['url'], (array)$plan['headers'], $http,
            static function (string $line): void { fwrite(STDOUT, $line . "\n"); },
            $say, array_values((array)($plan['dropped'] ?? [])), (array)($plan['pin'] ?? []));
        $bridge->open();
        stream_set_blocking(STDIN, false);
        $buf = '';
        $eof = false;
        while (!$eof && $bridge->fatal() === null) {
            $read = [STDIN];
            $w = null;
            $e = null;
            $ready = @stream_select($read, $w, $e, 0, $http->busy() > 0 ? 20000 : 300000);
            if ($ready) {
                $chunk = fread(STDIN, 262144);
                if ($chunk === false || ($chunk === '' && feof(STDIN))) {
                    $eof = true;
                } else {
                    $buf .= $chunk;
                    while (($nl = strpos($buf, "\n")) !== false) {
                        $line = substr($buf, 0, $nl);
                        $buf = substr($buf, $nl + 1);
                        $bridge->handleLine($line);
                    }
                    // A line that grows without an end: refuse it at the limit instead of holding it in memory.
                    if (strlen($buf) > self::MAX_MESSAGE) { $bridge->handleLine($buf); $buf = ''; }
                }
            }
            $http->poll(0);
        }
        if ($buf !== '') $bridge->handleLine($buf);
        if ($bridge->fatal() !== null) return McpLaunchService::EXIT_CONFIG;
        $bridge->finish();
        return $bridge->fatal() !== null ? McpLaunchService::EXIT_CONFIG : 0;
    }
}
