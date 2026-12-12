<?php
declare(strict_types=1);

namespace AICliAgents\Services;

/**
 * The Relay delivery journal (#1109, next-gen phase 0): one JSON line for each delivery attempt of a Relay notice,
 * with no content, so the next-gen work can measure today's delivery before it sets targets.
 *
 * A row holds only: ts, ws (workspace id), agent, adapter, path (actor|direct|drain), result
 * (typed|typed-unconfirmed|deferred|queued|error), reason (a plugin reason code), ms (time of the attempt) and wait_s
 * (for a queued notice typed later). Never the notice text, the sender, a message id or a secret.
 *
 * The file is bounded (rotates to `.1` at the cap). A write failure never stops a delivery.
 * Spec: docs/specs/RELAY_DELIVERY_JOURNAL.md.
 */
final class RelayDeliveryJournal
{
    public static ?string $dirForTests = null;
    public static ?int $maxBytesForTests = null;

    private const MAX_BYTES = 2097152;
    private const FIELDS = ['ts', 'ws', 'agent', 'adapter', 'path', 'result', 'reason', 'ms', 'wait_s'];
    private const PATHS = ['actor', 'direct', 'drain'];
    private const RESULTS = ['typed', 'typed-unconfirmed', 'deferred', 'queued', 'error'];

    /** Reason codes in words for the summary. A code that is not listed is shown as it is. */
    private const REASON_WORDS = [
        'menu-open' => 'a menu was open',
        'permission-prompt' => 'a permission question was open',
        'delivery-in-progress' => 'another delivery was running',
        'own-notice-unsent' => 'our earlier notice was typed but not sent',
        'own-notice-stuck' => 'our earlier notice was stuck in the input box',
        'own-notice-queued' => 'our notice was in the agent\'s own queue',
        'foreign-text' => 'the person was typing',
        'busy' => 'the agent was working',
        'not-ready' => 'the agent was not ready',
        'no-session' => 'the workspace was not running',
        'recipient-not-running' => 'the workspace was not running',
        'queued-for-delivery' => 'queued by the sender',
        'server-busy' => 'the agent server ran a turn',
    ];

    /** @var array{path:string,first_at:int}|null the path of the notice being typed now (set by TmuxService). */
    private static ?array $context = null;

    public static function file(): string
    {
        $dir = self::$dirForTests ?? SecretPaths::stateRoot();
        return rtrim($dir, '/') . '/relay-delivery-journal.jsonl';
    }

    private static function stateFile(): string
    {
        return self::file() . '.last.json';
    }

    /** @param array<string,mixed> $row */
    public static function record(array $row): void
    {
        try {
            $path = (string)($row['path'] ?? '');
            $result = (string)($row['result'] ?? '');
            if (!in_array($path, self::PATHS, true) || !in_array($result, self::RESULTS, true)) return;
            $clean = [];
            foreach (self::FIELDS as $f) {
                if (!array_key_exists($f, $row)) continue;
                $v = $row[$f];
                if (in_array($f, ['ts', 'ms', 'wait_s'], true)) { $clean[$f] = max(0, (int)$v); continue; }
                $clean[$f] = substr(preg_replace('/[^A-Za-z0-9_.:-]/', '', (string)$v) ?? '', 0, 64);
            }
            foreach (['ts', 'ws', 'agent', 'adapter', 'path', 'result', 'reason', 'ms'] as $f) {
                if (!array_key_exists($f, $clean)) $clean[$f] = in_array($f, ['ts', 'ms'], true) ? ($f === 'ts' ? time() : 0) : '';
            }
            $ordered = [];
            foreach (self::FIELDS as $f) if (array_key_exists($f, $clean)) $ordered[$f] = $clean[$f];
            $line = json_encode($ordered, JSON_UNESCAPED_SLASHES) . "\n";
            $file = self::file();
            $dir = dirname($file);
            if (!is_dir($dir)) @mkdir($dir, 0700, true);
            $max = self::$maxBytesForTests ?? self::MAX_BYTES;
            clearstatcache(true, $file);
            if (is_file($file) && (int)@filesize($file) + strlen($line) > $max) @rename($file, $file . '.1');
            @file_put_contents($file, $line, FILE_APPEND | LOCK_EX);
            if ($result === 'typed' || $result === 'typed-unconfirmed') self::forgetDeferral((string)$ordered['ws']);
        } catch (\Throwable $e) { /* never stop a delivery */ }
    }

    /** Write a deferral only when its reason differs from the last one written for this workspace. */
    public static function recordDeferralOnce(string $ws, string $agent, string $path, string $reason, int $now): void
    {
        try {
            $state = self::readState();
            if (($state[$ws] ?? null) === $reason) return;
            $state[$ws] = $reason;
            self::writeState($state);
            self::record(['ts' => $now, 'ws' => $ws, 'agent' => $agent, 'adapter' => 'paste-notice', 'path' => $path, 'result' => 'deferred', 'reason' => $reason, 'ms' => 0]);
        } catch (\Throwable $e) { /* never stop a delivery */ }
    }

    /** TmuxService: the path of the notice it types next, and for a drain the time its queue began. */
    public static function setContext(string $path, int $firstAt = 0): void
    {
        self::$context = ['path' => $path, 'first_at' => $firstAt];
    }

    public static function clearContext(): void
    {
        self::$context = null;
    }

    /** TmuxService: the result of one attempt to type a notice. @param array<string,mixed> $res */
    public static function noteAttempt(string $agentId, string $sessionId, array $res, float $startedAt): void
    {
        $status = (string)($res['status'] ?? '');
        $result = $status === 'ok' ? (($res['confirmed'] ?? null) === false ? 'typed-unconfirmed' : 'typed')
            : ($status === 'deferred' ? 'deferred' : 'error');
        $ctx = self::$context ?? ['path' => 'direct', 'first_at' => 0];
        $row = ['ts' => time(), 'ws' => $sessionId, 'agent' => $agentId, 'adapter' => 'paste-notice', 'path' => $ctx['path'],
            'result' => $result, 'reason' => (string)($res['reason'] ?? ''), 'ms' => (int)round((microtime(true) - $startedAt) * 1000)];
        if ($result !== 'deferred' && $ctx['first_at'] > 0) $row['wait_s'] = max(0, time() - $ctx['first_at']);
        if ($result === 'deferred' && $ctx['path'] === 'drain') {
            self::recordDeferralOnce($sessionId, $agentId, 'drain', (string)$row['reason'], (int)$row['ts']);
            return;
        }
        self::record($row);
    }

    /** TmuxService: a notice could not be typed at once and waits in the queue. */
    public static function noteQueued(string $agentId, string $sessionId, string $reason): void
    {
        $ctx = self::$context ?? ['path' => 'direct', 'first_at' => 0];
        self::record(['ts' => time(), 'ws' => $sessionId, 'agent' => $agentId, 'adapter' => 'paste-notice',
            'path' => $ctx['path'] === 'drain' ? 'direct' : $ctx['path'], 'result' => 'queued', 'reason' => $reason, 'ms' => 0]);
    }

    /** @return list<array<string,mixed>> rows with ts >= $sinceTs, oldest first */
    public static function read(int $sinceTs): array
    {
        $rows = [];
        foreach ([self::file() . '.1', self::file()] as $f) {
            $lines = @file($f, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
            if (!is_array($lines)) continue;
            foreach ($lines as $l) {
                $r = json_decode($l, true);
                if (is_array($r) && (int)($r['ts'] ?? 0) >= $sinceTs) $rows[] = $r;
            }
        }
        return $rows;
    }

    /** @return array<string,mixed> */
    public static function summary(int $days, int $now): array
    {
        $rows = self::read($now - $days * 86400);
        $count = static fn(string $r): int => count(array_filter($rows, static fn($x) => ($x['result'] ?? '') === $r));
        $waits = [];
        foreach ($rows as $r) {
            if (in_array($r['result'] ?? '', ['typed', 'typed-unconfirmed'], true) && isset($r['wait_s'])) $waits[] = (int)$r['wait_s'];
        }
        sort($waits);
        $rank = static function (array $v, float $p): ?int {
            if ($v === []) return null;
            return $v[max(0, (int)ceil($p * count($v)) - 1)];
        };
        $reasons = [];
        foreach ($rows as $r) {
            $why = (string)($r['reason'] ?? '');
            if ($why !== '' && in_array($r['result'] ?? '', ['deferred', 'queued', 'error'], true)) $reasons[$why] = ($reasons[$why] ?? 0) + 1;
        }
        arsort($reasons);
        return [
            'attempts' => count($rows),
            'typed' => $count('typed') + $count('typed-unconfirmed'),
            'deferred' => $count('deferred'),
            'queued' => $count('queued'),
            'errors' => $count('error'),
            'typed_within_60s_pct' => $waits === [] ? null : (int)round(100 * count(array_filter($waits, static fn($w) => $w <= 60)) / count($waits)),
            'wait_p50_s' => $rank($waits, 0.5),
            'wait_p95_s' => $rank($waits, 0.95),
            'reasons' => $reasons,
        ];
    }

    /** The diagnostics summary section, in plain words. */
    public static function summaryText(int $days, int $now): string
    {
        $s = self::summary($days, $now);
        $out = "Relay delivery (last $days days)\n";
        if ($s['attempts'] === 0) return $out . "- No Relay notice was delivered or queued.\n";
        $out .= "- Attempts: {$s['attempts']} (typed {$s['typed']}, waited {$s['deferred']}, queued {$s['queued']}, failed {$s['errors']})\n";
        if ($s['typed_within_60s_pct'] !== null) {
            $out .= "- A queued notice was typed within 60 s in {$s['typed_within_60s_pct']} % of cases; the wait was {$s['wait_p50_s']} s at the median and {$s['wait_p95_s']} s at the 95th percentile.\n";
        }
        $top = array_slice($s['reasons'], 0, 5, true);
        if ($top !== []) {
            $parts = [];
            foreach ($top as $code => $n) $parts[] = (self::REASON_WORDS[$code] ?? $code) . " ($n)";
            $out .= '- Why a notice waited: ' . implode(', ', $parts) . "\n";
        }
        return $out;
    }

    /** @return array<string,string> */
    private static function readState(): array
    {
        $raw = @file_get_contents(self::stateFile());
        $d = is_string($raw) ? json_decode($raw, true) : null;
        return is_array($d) ? $d : [];
    }

    /** @param array<string,string> $state */
    private static function writeState(array $state): void
    {
        if (count($state) > 500) $state = array_slice($state, -500, null, true);
        $f = self::stateFile();
        if (!is_dir(dirname($f))) @mkdir(dirname($f), 0700, true);
        $tmp = $f . '.' . getmypid() . '.tmp';
        if (@file_put_contents($tmp, (string)json_encode($state)) !== false) @rename($tmp, $f); else @unlink($tmp);
    }

    private static function forgetDeferral(string $ws): void
    {
        $state = self::readState();
        if (!array_key_exists($ws, $state)) return;
        unset($state[$ws]);
        self::writeState($state);
    }
}
