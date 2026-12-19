<?php
/**
 * <module_context>
 *     <name>McpCurlMulti</name>
 *     <description>The real HTTP client of McpHttpBridge: curl_multi with one handle for each request, so a long tool call does not block a cancel
 *     notification or a second request. Answers arrive through three callbacks (headers, data, done).</description>
 *     <dependencies>The PHP curl extension.</dependencies>
 *     <constraints>http and https only. No redirect is followed here (the bridge decides, inside one origin). TLS is verified. A header name or
 *     value has its line breaks removed. No overall time limit (a tool call can run long); 10 s to connect. Proxy variables of the process are used by curl as usual.</constraints>
 * </module_context>
 */
namespace AICliAgents\Services\Hub;

class McpCurlMulti {

    /** @var \CurlMultiHandle|resource */
    private $multi;
    /** @var array<int,array{h:\CurlHandle|resource,done:callable,state:array{status:int,headers:array<string,string>,sent:bool},onHead:callable}> */
    private array $active = [];

    public function __construct() {
        $this->multi = curl_multi_init();
    }

    /**
     * The curl options of one request, without the callbacks. Public so a test can pin them (TLS check on, no redirect followed, no header
     * injection, a stall limit, the proxy rules) without a network call.
     *
     * Proxy rule: curl uses http_proxy and https_proxy of the environment. An https address goes through a proxy by a CONNECT tunnel, and
     * TLS is checked to the remote host, so the proxy sees no header. CURLHEADER_SEPARATE keeps the custom headers out of the CONNECT request.
     * A plain http address is refused by the launcher for a secret, except to the machine itself, which is never sent to a proxy (NOPROXY).
     * Stall rule: `stall` seconds without one received byte end a request (LOW_SPEED_LIMIT 1 byte/s). There is no overall time limit, so
     * a long tool call that sends data still runs. The long event stream has no stall limit: a server may keep it quiet.
     * @param array{method:string,url:string,headers:array<string,string>,body:?string,stall?:?int,resolve?:list<string>} $req
     * @return array<int,mixed>
     */
    public static function options(array $req): array {
        $lines = [];
        foreach ($req['headers'] as $k => $v) $lines[] = str_replace(["\r", "\n"], '', $k . ': ' . $v);
        $o = [
            CURLOPT_CUSTOMREQUEST => $req['method'],
            CURLOPT_HTTPHEADER => $lines,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT => 0,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_MAXREDIRS => 0,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_HEADEROPT => CURLHEADER_SEPARATE,
            CURLOPT_NOPROXY => 'localhost,127.0.0.1,::1',
        ];
        $stall = (int)($req['stall'] ?? 0);
        if ($stall > 0) {
            $o[CURLOPT_LOW_SPEED_LIMIT] = 1;
            $o[CURLOPT_LOW_SPEED_TIME] = $stall;
        }
        if ($req['body'] !== null) $o[CURLOPT_POSTFIELDS] = $req['body'];
        // Plain http is allowed only to the machine itself or, by the person's choice, to a host on the local network. That host never goes
        // through a proxy (a proxy would see the secret and could lead it elsewhere), whether it is a name or a typed address.
        // Pin: a name is held to the addresses that the launcher checked ("host:port:address,address"), so a changed DNS answer between
        // the check and the connection cannot lead the request to another host.
        $noProxy = [];
        $uh = parse_url((string)$req["url"]);
        if (is_array($uh) && strtolower((string)($uh["scheme"] ?? "")) === "http" && ($uh["host"] ?? "") !== "") $noProxy[] = trim((string)$uh["host"], "[]");
        if (!empty($req["resolve"]) && is_array($req["resolve"])) {
            $o[CURLOPT_RESOLVE] = array_values(array_map("strval", $req["resolve"]));
            foreach ($req["resolve"] as $entry) $noProxy[] = explode(":", (string)$entry, 2)[0];
        }
        if ($noProxy !== []) $o[CURLOPT_NOPROXY] = "localhost,127.0.0.1,::1," . implode(",", array_unique($noProxy));
        return $o;
    }

    /**
     * @param array{method:string,url:string,headers:array<string,string>,body:?string,stall?:?int,resolve?:list<string>} $req
     * @param callable $onData fn(string): ?bool; false ends the transfer (curl error 23 reaches $onDone)
     */
    public function start(array $req, callable $onHead, callable $onData, callable $onDone): void {
        $ch = curl_init($req['url']);
        $state = ['status' => 0, 'headers' => [], 'sent' => false];
        curl_setopt_array($ch, self::options($req) + [
            CURLOPT_HEADERFUNCTION => function ($c, string $line) use (&$state, $onHead): int {
                $t = trim($line);
                if (preg_match('#^HTTP/\S+\s+(\d{3})#', $t, $m) === 1) {
                    $state = ['status' => (int)$m[1], 'headers' => [], 'sent' => false];
                } elseif ($t === '') {
                    if (!$state['sent'] && $state['status'] >= 200) { $state['sent'] = true; $onHead($state['status'], $state['headers']); }
                } elseif (($p = strpos($t, ':')) !== false) {
                    $state['headers'][strtolower(trim(substr($t, 0, $p)))] = trim(substr($t, $p + 1));
                }
                return strlen($line);
            },
            CURLOPT_WRITEFUNCTION => function ($c, string $chunk) use (&$state, $onHead, $onData): int {
                if (!$state['sent']) { $state['sent'] = true; $onHead($state['status'], $state['headers']); }
                return $onData($chunk) === false ? 0 : strlen($chunk);
            },
        ]);
        curl_multi_add_handle($this->multi, $ch);
        $this->active[(int)(is_object($ch) ? spl_object_id($ch) : $ch)] = ['h' => $ch, 'done' => $onDone, 'state' => &$state, 'onHead' => $onHead];
        $this->drive();
    }

    public function busy(): int {
        return count($this->active);
    }

    /** Move the transfers on. Waits up to $ms for activity. */
    public function poll(int $ms): void {
        $this->drive();
        if ($ms > 0 && $this->active !== []) curl_multi_select($this->multi, $ms / 1000);
        $this->drive();
    }

    private function drive(): void {
        do {
            $mrc = curl_multi_exec($this->multi, $running);
        } while ($mrc === CURLM_CALL_MULTI_PERFORM);
        while (($info = curl_multi_info_read($this->multi)) !== false) {
            if (($info['msg'] ?? 0) !== CURLMSG_DONE) continue;
            $ch = $info['handle'];
            $key = (int)(is_object($ch) ? spl_object_id($ch) : $ch);
            $entry = $this->active[$key] ?? null;
            unset($this->active[$key]);
            $errno = (int)($info['result'] ?? 0);
            if ($entry !== null) {
                // A reply without a body (202, 204) sends no data: tell the status now.
                $st = $entry['state'];
                if ($errno === 0 && !$st['sent']) { $entry['onHead']((int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE), $st['headers']); }
            }
            curl_multi_remove_handle($this->multi, $ch);
            curl_close($ch);
            if ($entry !== null) ($entry['done'])($errno === 0 ? null : $errno);
        }
    }
}
