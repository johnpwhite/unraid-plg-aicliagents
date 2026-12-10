<?php
declare(strict_types=1);

namespace AICliAgents\Services;

/**
 * OPENCODE_V2_AGENT.md "Stall evidence for the upstream report" (#1265; John, 2026-12-09).
 *
 * OpenCode closed anomalyco/opencode#69272 (a queued compaction or prompt never runs) as not reproduced. Its maintainers ask
 * for the session inbox, the active-session list and the server log, taken WHILE a session is stuck. This class watches the
 * screens that the limit poll already read: when an OpenCode 2 workspace shows a queued item for STALL_AFTER seconds, it
 * saves ONE bundle per stall into a root-only folder and writes one plain log line. Text fields in the API answers are
 * replaced by their length, so the bundle holds the shape of the queue, not the conversation. Nothing is sent anywhere; a
 * person decides what to post.
 *
 * Host side only (it reads other processes through /proc). It never throws into the poll and never types into a pane.
 */
final class Opencode2StallCapture
{
    public const STALL_AFTER = 600;
    public const MAX_BUNDLES = 20;
    public const LOG_LINES = 200;
    /** Keys whose string values are conversation text, replaced by their length before the bundle is written. */
    private const TEXT_KEYS = '/^(text|content|prompt|message|body|title|summary|input|output|parts?|raw|description)$/iD';

    /** @var ?string test seam: the state and bundle folder */
    public static ?string $dirForTests = null;
    /** @var ?callable test seam: fn(string $sid): ?array{pid:int,port:int,password:string,logFile:string} */
    public static $serverFinder = null;
    /** @var ?callable test seam: fn(int $port, string $password, string $path): ?string */
    public static $httpGet = null;

    /**
     * #1270: does the OpenCode 2 server of this workspace run a turn now? true = a session is in /api/session/active,
     * false = none is, null = no answer (no server, no port, a bad reply): the caller keeps its own verdict.
     */
    public static function serverBusy(string $sid): ?bool
    {
        $server = is_callable(self::$serverFinder) ? call_user_func(self::$serverFinder, $sid) : self::findServer($sid);
        if (!is_array($server)) return null;
        $body = is_callable(self::$httpGet)
            ? call_user_func(self::$httpGet, (int)$server['port'], (string)$server['password'], '/api/session/active')
            : self::httpGet((int)$server['port'], (string)$server['password'], '/api/session/active');
        $json = is_string($body) ? json_decode($body, true) : null;
        if (!is_array($json) || !array_key_exists('data', $json) || !is_array($json['data'])) return null;
        return $json['data'] !== [];
    }

    public static function dir(): string
    {
        return self::$dirForTests ?? (SecretPaths::stateRoot() . '/opencode2-stalls');
    }

    /**
     * PURE. The stall state after one look at a pane.
     * @param array<string,array{since:int,captured?:bool}> $state
     * @return array{state:array<string,array{since:int,captured?:bool}>,capture:bool}
     */
    public static function decide(array $state, string $sid, bool $queued, int $now): array
    {
        if (!$queued) { unset($state[$sid]); return ['state' => $state, 'capture' => false]; }
        $row = $state[$sid] ?? ['since' => $now];
        $due = empty($row['captured']) && ($now - (int)$row['since']) >= self::STALL_AFTER;
        if ($due) $row['captured'] = true;
        $state[$sid] = $row;
        return ['state' => $state, 'capture' => $due];
    }

    /**
     * PURE. Replace conversation text by its length, keep ids, states, counts and times.
     * @param mixed $value
     * @return mixed
     */
    public static function redact($value, string $key = '')
    {
        if (is_array($value)) {
            $out = [];
            foreach ($value as $k => $v) $out[$k] = self::redact($v, is_string($k) ? $k : $key);
            return $out;
        }
        if (is_string($value) && $key !== '' && preg_match(self::TEXT_KEYS, $key) === 1) {
            return '[' . strlen($value) . ' characters removed]';
        }
        return $value;
    }

    /**
     * One tick: called by the limit poll with the screens it already captured.
     * @param array<int,array{id:string,agentId:string}> $sessions
     * @param array<string,string> $captures raw pane captures by workspace id
     * @return list<string> the bundle files written in this tick
     */
    public static function tick(array $sessions, array $captures, int $now): array
    {
        $written = [];
        try {
            $dir = self::dir();
            if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) return [];
            if (is_link($dir)) return [];
            $stateFile = $dir . '/state.json';
            $state = json_decode((string)@file_get_contents($stateFile), true);
            $state = is_array($state) ? $state : [];
            $seen = [];
            foreach ($sessions as $s) {
                $sid = (string)($s['id'] ?? '');
                if ($sid === '' || (string)($s['agentId'] ?? '') !== 'opencode2' || !isset($captures[$sid])) continue;
                $seen[$sid] = true;
                $raw = (string)$captures[$sid];
                $plain = (string)preg_replace('/\x1b\[[0-9;?]*[A-Za-z]/', '', $raw);
                $queued = TmuxService::opencode2NotReady($raw, $plain) === 'agent-queue';
                $d = self::decide($state, $sid, $queued, $now);
                $state = $d['state'];
                if ($d['capture']) {
                    $file = self::capture($sid, (int)$state[$sid]['since'], $now);
                    if ($file !== null) $written[] = $file;
                }
            }
            foreach (array_keys($state) as $sid) if (!isset($seen[$sid])) unset($state[$sid]);
            @file_put_contents($stateFile, (string)json_encode($state));
            @chmod($stateFile, 0600);
        } catch (\Throwable $e) {
            // Advisory only: the poll result never depends on this.
        }
        return $written;
    }

    /** Save one bundle for a stalled workspace. Returns its path, or null. */
    public static function capture(string $sid, int $since, int $now): ?string
    {
        $server = is_callable(self::$serverFinder) ? call_user_func(self::$serverFinder, $sid) : self::findServer($sid);
        $name = ConfigService::workspaceName($sid) ?: $sid;
        $bundle = [
            'workspace' => $name, 'workspaceId' => $sid,
            'queuedSince' => gmdate('c', $since), 'capturedAt' => gmdate('c', $now),
            'minutesQueued' => intdiv(max(0, $now - $since), 60),
            'note' => 'Text fields are replaced by their length. Nothing was sent anywhere.',
        ];
        if ($server === null) {
            $bundle['error'] = 'The OpenCode 2 server of this workspace was not found.';
        } else {
            $get = function (string $path) use ($server) {
                $body = is_callable(self::$httpGet)
                    ? call_user_func(self::$httpGet, (int)$server['port'], (string)$server['password'], $path)
                    : self::httpGet((int)$server['port'], (string)$server['password'], $path);
                $json = is_string($body) ? json_decode($body, true) : null;
                return $json === null ? ['error' => 'no answer'] : self::redact($json);
            };
            $bundle['active'] = $get('/api/session/active');
            $sessions = $get('/api/session');
            $bundle['inbox'] = [];
            $bundle['session'] = [];
            // #1266: the session list is shared by every workspace (one OpenCode data store); pick this workspace's own.
            foreach (self::pickSessionIds($bundle['active'], $sessions, self::workspacePath($sid)) as $id) {
                $bundle['session'][$id] = $get('/api/session/' . $id);
                $bundle['inbox'][$id] = $get('/api/session/' . $id . '/inbox');
            }
            $bundle['serverLogTail'] = self::tail((string)$server['logFile'], self::LOG_LINES);
            // #1266 follow-up: every OpenCode 2 server writes the same log file (one data store), so the tail holds other
            // workspaces' lines. These are the lines that name a session of this workspace, from a longer tail.
            $bundle['sessionLogLines'] = self::linesNaming(self::tail((string)$server['logFile'], 5000), array_keys($bundle['session']), self::LOG_LINES);
        }
        $dir = self::dir();
        $file = $dir . '/' . preg_replace('/[^A-Za-z0-9_-]/', '', $sid) . '-' . gmdate('Ymd\THis\Z', $now) . '.json';
        if (@file_put_contents($file, (string)json_encode($bundle, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)) === false) return null;
        @chmod($file, 0600);
        self::prune($dir);
        LogService::log(self::stallNotice($name, (int)$bundle['minutesQueued'])
            . " Details for the OpenCode report (no conversation text): $file",
            LogService::LOG_WARN, 'Opencode2Stall');
        return $file;
    }

    /**
     * PURE (#1266). The sessions to look into: the active ones; else the sessions of the workspace folder (the list is
     * newest first; up to 3); else the first 3 of the list. The list is shared by all workspaces, so the folder matters.
     * @param mixed $active the redacted answer of /api/session/active
     * @param mixed $sessions the redacted answer of /api/session
     * @return list<string>
     */
    public static function pickSessionIds($active, $sessions, string $folder): array
    {
        $ids = [];
        $activeData = is_array($active) && is_array($active['data'] ?? null) ? $active['data'] : [];
        foreach ($activeData as $k => $v) {
            $ids[] = is_array($v) ? (string)($v['id'] ?? $v['sessionID'] ?? $k) : (string)$k;
        }
        $rows = is_array($sessions) && is_array($sessions['data'] ?? null) ? array_values(array_filter($sessions['data'], 'is_array')) : [];
        $folder = rtrim($folder, '/');
        if ($ids === [] && $folder !== '') {
            foreach ($rows as $row) {
                $dir = rtrim((string)($row['location']['directory'] ?? $row['directory'] ?? ''), '/');
                if ($dir === $folder && isset($row['id'])) $ids[] = (string)$row['id'];
                if (count($ids) >= 3) break;
            }
        }
        if ($ids === []) {
            foreach (array_slice($rows, 0, 3) as $row) if (isset($row['id'])) $ids[] = (string)$row['id'];
        }
        $out = [];
        foreach (array_unique(array_filter($ids)) as $id) {
            if (preg_match('/^[A-Za-z0-9_-]{1,80}$/D', $id) === 1) $out[] = $id;
        }
        return $out;
    }

    /** The folder of a workspace, from the workspace list ('' when unknown). */
    private static function workspacePath(string $sid): string
    {
        foreach (ConfigService::getWorkspaces()['sessions'] ?? [] as $w) {
            if (is_array($w) && (string)($w['id'] ?? '') === $sid) return (string)($w['path'] ?? '');
        }
        return '';
    }

    /**
     * The plain-English stall notice (#1272): the cause and the next step. OpenCode 2 cannot move or delete a stuck
     * "Pending steer" (both give 409); a Restart of the workspace clears it and OpenCode 2 comes back in its last chat.
     */
    public static function stallNotice(string $name, int $minutes): string
    {
        return "OpenCode 2 in $name: a message has waited $minutes minutes and cannot be sent or deleted. "
            . "Restart the workspace from its menu: the chat comes back and the stuck message goes away. "
            . "Type it again if you still need it.";
    }

    /** Keep the newest MAX_BUNDLES bundles. */
    private static function prune(string $dir): void
    {
        $files = glob($dir . '/*-*.json') ?: [];
        rsort($files);
        foreach (array_slice($files, self::MAX_BUNDLES) as $old) @unlink($old);
    }

    /**
     * The last $max lines of $text that name one of the session ids, or a note when none does.
     * @param list<int|string> $ids
     */
    public static function linesNaming(string $text, array $ids, int $max): string
    {
        $ids = array_values(array_filter(array_map('strval', $ids), static fn(string $id): bool => $id !== ''));
        if ($ids === []) return '(no session of this workspace was picked)';
        $hit = [];
        foreach (explode("\n", $text) as $line) {
            foreach ($ids as $id) {
                if (strpos($line, $id) !== false) { $hit[] = $line; break; }
            }
        }
        return $hit === [] ? '(no log line names a session of this workspace)' : implode("\n", array_slice($hit, -$max));
    }

    /** The last $n lines of a file, or a note. */
    private static function tail(string $file, int $n): string
    {
        if ($file === '' || !is_file($file)) return '(no server log found)';
        $size = (int)@filesize($file);
        $fh = @fopen($file, 'rb');
        if ($fh === false) return '(the server log could not be read)';
        @fseek($fh, max(0, $size - 200000));
        $data = (string)stream_get_contents($fh);
        fclose($fh);
        $lines = explode("\n", rtrim($data, "\n"));
        return implode("\n", array_slice($lines, -$n));
    }

    /**
     * The `opencode.exe serve` process of this workspace (its environment holds AICLI_SESSION_ID; each workspace has its
     * own server since #1263), its listening port, its OPENCODE_PASSWORD and its log file.
     * @return ?array{pid:int,port:int,password:string,logFile:string}
     */
    private static function findServer(string $sid): ?array
    {
        $proc = RunUserService::procRoot();
        foreach (glob($proc . '/[0-9]*', GLOB_ONLYDIR) ?: [] as $p) {
            $cmd = (string)@file_get_contents($p . '/cmdline');
            if (strpos($cmd, 'opencode') === false || strpos($cmd, "\0serve\0") === false) continue;
            $env = [];
            foreach (explode("\0", (string)@file_get_contents($p . '/environ')) as $kv) {
                $i = strpos($kv, '=');
                if ($i !== false) $env[substr($kv, 0, $i)] = substr($kv, $i + 1);
            }
            if (($env['AICLI_SESSION_ID'] ?? '') !== $sid || ($env['OPENCODE_PASSWORD'] ?? '') === '') continue;
            $pid = (int)basename($p);
            $port = self::listenPort($pid);
            if ($port === null) continue;
            $data = (string)($env['XDG_DATA_HOME'] ?? '');
            $log = $data !== '' ? $p . '/root' . rtrim($data, '/') . '/opencode/log/opencode.log' : '';
            return ['pid' => $pid, 'port' => $port, 'password' => (string)$env['OPENCODE_PASSWORD'], 'logFile' => $log];
        }
        return null;
    }

    /** The loopback TCP port that $pid listens on (ss names the pid). */
    private static function listenPort(int $pid): ?int
    {
        $out = [];
        @exec('ss -ltnpH 2>/dev/null', $out);
        foreach ($out as $line) {
            if (strpos($line, 'pid=' . $pid . ',') === false) continue;
            if (preg_match('/127\.0\.0\.1:(\d+)\s/', $line, $m) === 1) return (int)$m[1];
        }
        return null;
    }

    /** A GET on the loopback server with its basic login. */
    private static function httpGet(int $port, string $password, string $path): ?string
    {
        $ctx = stream_context_create(['http' => [
            'method' => 'GET', 'timeout' => 5, 'ignore_errors' => true,
            'header' => 'Authorization: Basic ' . base64_encode('opencode:' . $password),
        ]]);
        $body = @file_get_contents('http://127.0.0.1:' . $port . $path, false, $ctx);
        return is_string($body) ? $body : null;
    }
}
