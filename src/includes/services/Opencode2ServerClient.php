<?php
/**
 * <module_context>
 *     <name>Opencode2ServerClient</name>
 *     <description>The one place that finds the loopback server of an OpenCode 2 workspace and talks to it (docs/specs/WEB_CHAT_VIEW.md,
 *     package W2-4, Forgejo #1405). Each OpenCode 2 workspace runs its own `serve` process since #1263. find() reads /proc for the
 *     process whose environment holds this workspace's AICLI_SESSION_ID, its listening port and its login. get() and post() send one
 *     request with that login and a 5 second limit. routeVerified() says whether a write route was proven on this box.</description>
 *     <dependencies>RunUserService (procRoot), SecretPaths (state root), ProcessManager (tmux pane, process children), AgentRegistry (installed program folder).
 *     A server counts only when it is below the tmux pane process of the workspace, has the owner of that process, and runs the installed OpenCode 2 program; two matches give none.</dependencies>
 *     <constraints>Host side only. It never starts a server and never writes the OpenCode 2 database. The login is read from the process
 *     environment, goes only into the request header, and is never returned by get() or post(), logged or put in an error. A write route
 *     is used only when the flag file in the state folder names it (a person or the live check writes it after the proof).</constraints>
 * </module_context>
 */

namespace AICliAgents\Services;

final class Opencode2ServerClient
{
    public const TIMEOUT = 5;

    /** Routes that need a live proof before the plugin writes to them. */
    public const ROUTES = ['interrupt', 'prompt', 'model_queue'];

    /** @var ?callable test seam: fn(string $sid): ?array{pid:int,port:int,password:string,logFile:string} */
    public static $finder = null;
    /** @var ?callable test seam: fn(int $pid): ?int */
    public static $portLookup = null;
    /** @var ?callable test seam: fn(string $method, int $port, string $password, string $path, ?string $body): ?array{status:int,body:string} */
    public static $transport = null;
    /** @var ?string test seam: the verified-route flag file */
    public static ?string $flagFileForTests = null;

    /** @var ?callable test seam: fn(string $sid): ?int, the host pid of the tmux pane process of the workspace */
    public static $paneRootLookup = null;
    /** @var ?string test seam: the folder that holds the installed OpenCode 2 program */
    public static ?string $exeRootForTests = null;
    /** @var ?callable test seam: fn(int $pid): ?int, the owner of a process */
    public static $uidLookup = null;

    private const MAX_TREE = 300;

    /**
     * The `opencode serve` process of this workspace, its listening port, its login, its log file and its cache folder.
     * @return ?array{pid:int,port:int,password:string,logFile:string,cacheDir?:string}
     */
    public static function find(string $sid): ?array
    {
        return self::lookup($sid)['server'];
    }

    /**
     * Like find(), with the reason in plain words when there is no server.
     *
     * A process counts only when ALL of these hold: it is a descendant of the tmux pane process of this workspace, its owner is the
     * owner of that pane process, its program is the installed OpenCode 2 program, its environment names this workspace and holds a
     * login, and it listens on a port. A process that an agent started somewhere else, or that spoofs the id, is ignored. When more
     * than one process qualifies, none is used.
     * @return array{server:?array{pid:int,port:int,password:string,logFile:string,cacheDir?:string},reason:string}
     */
    public static function lookup(string $sid): array
    {
        $none = static fn(string $reason): array => ['server' => null, 'reason' => $reason];
        if ($sid === '') return $none('No workspace was named.');
        if (is_callable(self::$finder)) {
            $r = call_user_func(self::$finder, $sid);
            return is_array($r) ? ['server' => $r, 'reason' => ''] : $none('No OpenCode 2 server was found for this workspace.');
        }
        $proc = RunUserService::procRoot();
        $root = self::paneRoot($sid);
        if ($root === null) return $none('The terminal of this workspace was not found.');
        $uid = self::ownerOf($proc, $root);
        $exeRoot = self::exeRoot();
        $hits = [];
        foreach (self::descendants($root, $proc) as $pid) {
            $p = $proc . '/' . $pid;
            $cmd = (string)@file_get_contents($p . '/cmdline');
            if (strpos($cmd, 'opencode') === false || strpos($cmd, "\0serve\0") === false) continue;
            if ($uid === null || self::ownerOf($proc, $pid) !== $uid) continue;
            $exe = @readlink($p . '/exe');
            if (!is_string($exe) || $exeRoot === '') continue;
            if (!self::isInstalledProgram(preg_replace('/ \(deleted\)$/', '', $exe) ?? '', $exeRoot)) continue;
            $env = [];
            foreach (explode("\0", (string)@file_get_contents($p . '/environ')) as $kv) {
                $i = strpos($kv, '=');
                if ($i !== false) $env[substr($kv, 0, $i)] = substr($kv, $i + 1);
            }
            if (($env['AICLI_SESSION_ID'] ?? '') !== $sid || ($env['OPENCODE_PASSWORD'] ?? '') === '') continue;
            $port = self::listenPort($pid);
            if ($port === null) continue;
            $data = (string)($env['XDG_DATA_HOME'] ?? '');
            $log = $data !== '' ? self::safeLogFile($p . '/root' . rtrim($data, '/') . '/opencode/log/opencode.log') : '';
            $cache = (string)($env['XDG_CACHE_HOME'] ?? '');
            $cache = (preg_match('#^/[^\x00]*/\.cache/opencode2-xdg$#D', $cache) === 1 && strpos($cache, '..') === false) ? $cache : '';
            $hits[] = ['pid' => $pid, 'port' => $port, 'password' => (string)$env['OPENCODE_PASSWORD'], 'logFile' => $log, 'cacheDir' => $cache];
        }
        if (count($hits) > 1) return $none('More than one OpenCode 2 server runs in this workspace, so the plugin does not use any of them.');
        if ($hits === []) return $none('No OpenCode 2 server was found for this workspace.');
        return ['server' => $hits[0], 'reason' => ''];
    }

    /**
     * The server log, only when it has the expected place and name inside the OpenCode 2 data folder and neither the file nor its
     * folder is a link. A path that the process chose by itself gives ''.
     */
    public static function safeLogFile(string $path): string
    {
        $tail = '/.local/share/opencode2-xdg/data/opencode/log/opencode.log';
        if ($path === '' || strpos($path, "\0") !== false || strpos($path, '/../') !== false) return '';
        if (strlen($path) <= strlen($tail) || substr($path, -strlen($tail)) !== $tail) return '';
        if (is_link($path) || is_link(dirname($path))) return '';
        return $path;
    }

    /** The host pid of the tmux pane process of the workspace, or null. */
    private static function paneRoot(string $sid): ?int
    {
        if (is_callable(self::$paneRootLookup)) {
            $r = call_user_func(self::$paneRootLookup, $sid);
            return is_int($r) && $r > 0 ? $r : null;
        }
        try {
            [$name, $sock] = ProcessManager::findTmuxSessionForId($sid);
            if ($name === '') return null;
            $raw = ProcessManager::runTmuxForSocket($sock, ['list-panes', '-t', '=' . $name, '-F', '#{pane_pid}']);
            $first = trim((string)strtok((string)$raw, "\n"));
            if (preg_match('/^[0-9]{1,9}$/D', $first) !== 1) return null;
            return ProcessManager::localPidForPane($sid, (int)$first);
        } catch (\Throwable $e) {
            return null;
        }
    }

    /** @return list<int> the pids below $root (not $root itself), breadth first, with a size limit */
    private static function descendants(int $root, string $proc): array
    {
        $out = [];
        $queue = [$root];
        while ($queue !== [] && count($out) < self::MAX_TREE) {
            $pid = array_shift($queue);
            foreach (ProcessManager::childPidsOf($pid, $proc) as $child) {
                if ($child === $root || in_array($child, $out, true)) continue;
                $out[] = $child;
                $queue[] = $child;
            }
        }
        return $out;
    }

    private static function ownerOf(string $proc, int $pid): ?int
    {
        if (is_callable(self::$uidLookup)) {
            $r = call_user_func(self::$uidLookup, $pid);
            return is_int($r) ? $r : null;
        }
        $u = @fileowner($proc . '/' . $pid);
        return is_int($u) ? $u : null;
    }

    /** The folder that holds the installed OpenCode 2 program ('' when unknown). */
    private static function exeRoot(): string
    {
        if (self::$exeRootForTests !== null) return rtrim(self::$exeRootForTests, '/');
        $dir = AgentRegistry::agentBase() . '/opencode2/node_modules/@opencode';
        $real = @realpath($dir);
        return is_string($real) ? rtrim($real, '/') : '';
    }

    /**
     * Is $exe the OpenCode 2 program of this installation: the version that is live now, or another version beside it? After an
     * update a workspace keeps the version that it started with until it restarts (#1456).
     */
    private static function isInstalledProgram(string $exe, string $exeRoot): bool
    {
        if (strpos($exe, '/../') !== false) return false;
        if (strncmp($exe, $exeRoot . '/', strlen($exeRoot) + 1) === 0) return true;
        if (preg_match('#^(/.+/\.versions/opencode2)/[^/]+/node_modules/@opencode$#D', $exeRoot, $m) !== 1) return false;
        return preg_match('#^' . preg_quote($m[1], '#') . '/[A-Za-z0-9][A-Za-z0-9._-]*/node_modules/@opencode/#', $exe) === 1;
    }

    /**
     * One GET. Null when the server gave no answer.
     * @param array{port:int,password:string} $server
     * @return ?array{status:int,body:string,json:?array}
     */
    public static function get(array $server, string $path, ?int $timeout = null): ?array
    {
        return self::request('GET', $server, $path, null, $timeout);
    }

    /**
     * One POST with a JSON body. Null when the server gave no answer.
     * @param array{port:int,password:string} $server
     * @param array<string,mixed> $body
     * @param ?int $timeout seconds; null is the short limit of every other call
     * @return ?array{status:int,body:string,json:?array}
     */
    public static function post(array $server, string $path, array $body, ?int $timeout = null): ?array
    {
        $json = json_encode($body, JSON_UNESCAPED_SLASHES);
        return self::request('POST', $server, $path, $json === false ? '{}' : $json, $timeout);
    }

    /**
     * One DELETE with no body. Null when the server gave no answer.
     * @param array{port:int,password:string} $server
     * @return ?array{status:int,body:string,json:?array}
     */
    public static function delete(array $server, string $path): ?array
    {
        return self::request('DELETE', $server, $path, null);
    }

    /**
     * The raw transport: one request on the loopback port with the basic login. Returns the status and the body, or null.
     * @return ?array{status:int,body:string}
     */
    public static function fetch(string $method, int $port, string $password, string $path, ?string $body, ?int $timeout = null): ?array
    {
        if (is_callable(self::$transport)) {
            $r = call_user_func(self::$transport, $method, $port, $password, $path, $body);
            return is_array($r) ? ['status' => (int)($r['status'] ?? 0), 'body' => (string)($r['body'] ?? '')] : null;
        }
        $header = 'Authorization: Basic ' . base64_encode('opencode:' . $password);
        if ($body !== null) $header .= "\r\nContent-Type: application/json";
        $opts = ['method' => $method, 'timeout' => $timeout ?? self::TIMEOUT, 'ignore_errors' => true, 'header' => $header];
        if ($body !== null) $opts['content'] = $body;
        $ctx = stream_context_create(['http' => $opts]);
        // A stream keeps the answer headers in its metadata, so no magic variable is needed.
        $stream = @fopen('http://127.0.0.1:' . $port . $path, 'rb', false, $ctx);
        if (!is_resource($stream)) return null;
        $text = @stream_get_contents($stream);
        $meta = stream_get_meta_data($stream);
        fclose($stream);
        if (!is_string($text)) return null;
        $status = 0;
        $headers = $meta['wrapper_data'] ?? [];
        foreach (is_array($headers) ? $headers : [] as $line) {
            if (preg_match('#^HTTP/\S+\s+(\d{3})#', (string)$line, $m) === 1) $status = (int)$m[1];
        }
        return ['status' => $status, 'body' => $text];
    }

    /** @var array<string,bool> the answer of promptRoute() for each server process (pid and port), kept for this PHP process */
    private static array $promptRouteCache = [];

    /** Forget the kept answers (tests, and a server that was replaced). */
    public static function resetPromptRouteCache(): void
    {
        self::$promptRouteCache = [];
        if (self::$promptRouteFileForTests !== null && is_file(self::$promptRouteFileForTests)) @unlink(self::$promptRouteFileForTests);
    }

    /**
     * Does THIS server describe the prompt route and both delivery values that the plugin sends? The description of the server itself
     * (DOC_PATHS, an OpenAPI document) decides: no flag file is needed. The answer is kept for each server process. No answer from the
     * server is not kept, so the next call asks again.
     * @param array{pid?:int,port:int,password:string} $server
     */
    public static function promptRoute(array $server): bool
    {
        $key = (int)($server['pid'] ?? 0) . ':' . (int)$server['port'];
        if (isset(self::$promptRouteCache[$key])) return self::$promptRouteCache[$key];
        // Each web request is a new PHP process, so the answer is also kept in the state folder (one row for each server pid and port).
        $file = self::promptRouteFile();
        $kept = self::readPromptRouteFile($file);
        if (isset($kept[$key])) return self::$promptRouteCache[$key] = $kept[$key];
        $doc = null;
        foreach (self::DOC_PATHS as $path) {
            $r = self::get($server, $path, self::DOC_TIMEOUT);
            if ($r !== null && $r['status'] === 200 && is_array($r['json'])) { $doc = $r['json']; break; }
        }
        if ($doc === null) return false;
        $answer = self::docHasPromptRoute($doc);
        self::$promptRouteCache[$key] = $answer;
        if ($file !== null) {
            $kept[$key] = $answer;
            // Newest rows last; the file never grows past MAX_ROUTE_ROWS rows (a server that restarts gets a new pid).
            $kept = array_slice($kept, -self::MAX_ROUTE_ROWS, null, true);
            try { AtomicWriteService::write($file, (string)json_encode($kept), 0600); } catch (\Throwable) { /* the answer is kept in memory */ }
        }
        return $answer;
    }

    /** The time limit of the description request. A server that does not answer in 2 seconds has no route for this request. */
    public const DOC_TIMEOUT = 2;
    /** OpenCode 2.6.7 gives its description at /openapi.json (measured); its /doc is a web page for people. Older versions gave the description at /doc. */
    private const DOC_PATHS = ['/openapi.json', '/doc'];
    private const MAX_ROUTE_ROWS = 20;
    private const MAX_ROUTE_BYTES = 4096;
    /** @var ?string test seam: the file of the kept answers */
    public static ?string $promptRouteFileForTests = null;

    private static function promptRouteFile(): ?string
    {
        if (self::$promptRouteFileForTests !== null) return self::$promptRouteFileForTests;
        // A test that replaces the transport talks to no real server and must write no real state.
        if (self::$transport !== null) return null;
        try {
            $root = rtrim(SecretPaths::stateRoot(), '/');
        } catch (\Throwable) {
            return null;
        }
        return $root === '' ? null : $root . '/opencode2-prompt-route.json';
    }

    /** @return array<string,bool> */
    private static function readPromptRouteFile(?string $file): array
    {
        if ($file === null || is_link($file) || !is_file($file) || (int)@filesize($file) > self::MAX_ROUTE_BYTES) return [];
        $data = json_decode((string)@file_get_contents($file), true);
        if (!is_array($data)) return [];
        $out = [];
        foreach ($data as $k => $v) {
            if (is_string($k) && preg_match('/^\d{1,10}:\d{1,5}$/D', $k) === 1 && is_bool($v)) $out[$k] = $v;
        }
        return $out;
    }

    /**
     * Pure: the OpenAPI document has `POST /api/session/{id}/prompt` and its body names a field `delivery` with the values steer and queue.
     * @param array<string,mixed> $doc
     */
    public static function docHasPromptRoute(array $doc): bool
    {
        $paths = is_array($doc['paths'] ?? null) ? $doc['paths'] : [];
        foreach ($paths as $path => $methods) {
            if (!is_string($path) || preg_match('#^/api/session/\{[^}/]+\}/prompt$#D', $path) !== 1) continue;
            $post = is_array($methods) && is_array($methods['post'] ?? null) ? $methods['post'] : null;
            if ($post === null) continue;
            $body = $post['requestBody']['content']['application/json']['schema'] ?? null;
            if (!is_array($body)) continue;
            $delivery = self::findField(self::resolveRefs($body, $doc, 0), 'delivery', 0);
            if ($delivery === null) continue;
            $text = (string)json_encode(self::resolveRefs($delivery, $doc, 0));
            if (strpos($text, '"steer"') !== false && strpos($text, '"queue"') !== false) return true;
        }
        return false;
    }

    /** @param mixed $node @param array<string,mixed> $doc @return mixed */
    private static function resolveRefs($node, array $doc, int $depth)
    {
        if (!is_array($node) || $depth > 8) return $node;
        if (isset($node['$ref']) && is_string($node['$ref']) && strpos($node['$ref'], '#/') === 0) {
            $target = $doc;
            foreach (explode('/', substr($node['$ref'], 2)) as $part) {
                $part = str_replace(['~1', '~0'], ['/', '~'], $part);
                if (!is_array($target) || !array_key_exists($part, $target)) return [];
                $target = $target[$part];
            }
            return self::resolveRefs($target, $doc, $depth + 1);
        }
        $out = [];
        foreach ($node as $k => $v) $out[$k] = self::resolveRefs($v, $doc, $depth + 1);
        return $out;
    }

    /** @param mixed $node @return ?array<string,mixed> the schema of the property $name, found in properties, allOf, anyOf or oneOf */
    private static function findField($node, string $name, int $depth): ?array
    {
        if (!is_array($node) || $depth > 8) return null;
        if (is_array($node['properties'][$name] ?? null)) return $node['properties'][$name];
        foreach (['allOf', 'anyOf', 'oneOf'] as $group) {
            foreach (is_array($node[$group] ?? null) ? $node[$group] : [] as $part) {
                $found = self::findField($part, $name, $depth + 1);
                if ($found !== null) return $found;
            }
        }
        return null;
    }

    /** Whether the write route was proven on this box (flag file in the state folder). False for a missing or broken file. */
    public static function routeVerified(string $route): bool
    {
        if (!in_array($route, self::ROUTES, true)) return false;
        try {
            $file = self::$flagFileForTests ?? (SecretPaths::stateRoot() . '/opencode2-chat-routes.json');
            if (is_link($file) || !is_file($file)) return false;
            $data = json_decode((string)@file_get_contents($file), true);
            return is_array($data) && ($data[$route] ?? false) === true;
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * @param array{port:int,password:string} $server
     * @return ?array{status:int,body:string,json:?array}
     */
    private static function request(string $method, array $server, string $path, ?string $body, ?int $timeout = null): ?array
    {
        $r = self::fetch($method, (int)$server['port'], (string)$server['password'], $path, $body, $timeout);
        if ($r === null) return null;
        $json = json_decode($r['body'], true);
        return ['status' => $r['status'], 'body' => $r['body'], 'json' => is_array($json) ? $json : null];
    }

    /** The loopback TCP port that $pid listens on (ss names the pid). */
    private static function listenPort(int $pid): ?int
    {
        if (is_callable(self::$portLookup)) {
            $p = call_user_func(self::$portLookup, $pid);
            return is_int($p) ? $p : null;
        }
        $out = [];
        @exec('ss -ltnpH 2>/dev/null', $out);
        foreach ($out as $line) {
            if (strpos($line, 'pid=' . $pid . ',') === false) continue;
            if (preg_match('/127\.0\.0\.1:(\d+)\s/', $line, $m) === 1) return (int)$m[1];
        }
        return null;
    }
}
