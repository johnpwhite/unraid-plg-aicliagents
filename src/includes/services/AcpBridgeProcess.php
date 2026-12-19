<?php
declare(strict_types=1);

/**
 * <module_context>
 *     <name>AcpBridgeProcess</name>
 *     <description>The record, the socket and the stop of the ACP bridge of one workspace (docs/specs/WEB_CHAT_VIEW.md, W2-8, "Process ownership" and
 *     "Crash recovery"). The record <state root>/acp/<workspace hash>/bridge.json holds the bridge and the agent child (pid and start time),
 *     the status (loading, ready, failed, down) and the restart times. The socket is /run/aicli-acp/<workspace hash>.sock. The plugin's PHP
 *     talks to the bridge through that socket and never through a network port.</description>
 *     <dependencies>ChatEngineService (the private folder and file write), CodexRemoteProcess (identity of a process from /proc).</dependencies>
 *     <constraints>stopChild() sends SIGTERM to the recorded child only, and only when pid, start time and command line still match. It never
 *     signals a process by name. A link in the folder or at the record is refused. The restart rule is 3 restarts in 10 minutes, then down.</constraints>
 * </module_context>
 */

namespace AICliAgents\Services;

final class AcpBridgeProcess
{
    public const MAX_RESTARTS = 3;
    public const WINDOW_SECONDS = 600;
    public const STATUSES = ['loading', 'ready', 'failed', 'down'];

    /** Tests point the socket folder at a scratch folder. */
    public static ?string $socketDirForTests = null;

    public static function recordPath(string $workspaceId): string
    {
        return ChatEngineService::workspaceDir($workspaceId) . '/bridge.json';
    }

    /** @return array<string,mixed>|null */
    public static function readRecord(string $workspaceId): ?array
    {
        $path = self::recordPath($workspaceId);
        if (!ChatEngineService::safeFile($path)) return null;
        $raw = @file_get_contents($path, false, null, 0, 65536);
        $data = is_string($raw) ? json_decode($raw, true) : null;
        return is_array($data) ? $data : null;
    }

    /** @param array<string,mixed> $record */
    public static function writeRecord(string $workspaceId, array $record): bool
    {
        if (ChatEngineService::ensureWorkspaceDir($workspaceId) === null) return false;
        $json = json_encode($record, JSON_UNESCAPED_SLASHES);
        return is_string($json) && ChatEngineService::writePrivate(self::recordPath($workspaceId), $json);
    }

    /** Change some fields of the record. @param array<string,mixed> $fields */
    public static function updateRecord(string $workspaceId, array $fields): bool
    {
        $record = self::readRecord($workspaceId) ?? [];
        return self::writeRecord($workspaceId, array_merge($record, $fields));
    }

    /** True while the recorded agent child is the process that is alive now: same pid, same start time, and an agent command line. */
    public static function childMatches(array $record): bool
    {
        return self::partMatches($record, 'child');
    }

    public static function bridgeMatches(array $record): bool
    {
        return self::partMatches($record, 'bridge');
    }

    private static function partMatches(array $record, string $part): bool
    {
        $entry = $record[$part] ?? null;
        if (!is_array($entry)) return false;
        $needle = $part === 'bridge' ? 'acp-bridge' : 'acp';
        return CodexRemoteProcess::recordMatches(['pid' => (int)($entry['pid'] ?? 0), 'start' => (string)($entry['start'] ?? '')], $needle);
    }

    /**
     * Send SIGTERM to the recorded agent child of one workspace.
     *
     * @param ?callable(int,int):bool $signal the signal sender (tests pass their own)
     * @return string signalled | no_record | identity_mismatch
     */
    public static function stopChild(string $workspaceId, ?callable $signal = null): string
    {
        $record = self::readRecord($workspaceId);
        if ($record === null || !is_array($record['child'] ?? null)) return 'no_record';
        if (!self::childMatches($record)) return 'identity_mismatch';
        $pid = (int)$record['child']['pid'];
        $send = $signal ?? static fn(int $p, int $s): bool => function_exists('posix_kill') && posix_kill($p, $s);
        return $send($pid, defined("SIGTERM") ? SIGTERM : 15) ? 'signalled' : 'identity_mismatch';
    }

    /**
     * The restart times that still count (the last 10 minutes). The bridge record keeps them, so a new bridge keeps the count.
     *
     * @param array<int,mixed> $times
     * @return list<int>
     */
    public static function recentRestarts(array $times, int $now): array
    {
        return array_values(array_filter(array_map('intval', $times), static fn(int $t): bool => $t > $now - self::WINDOW_SECONDS));
    }

    /** The request with the time at which its caller stops waiting. @param array<string,mixed> $request @return array<string,mixed> */
    public static function withDeadline(array $request, float $timeout, ?float $now = null): array
    {
        $request['deadline'] = ($now ?? microtime(true)) + $timeout;
        return $request;
    }

    /** True when the caller of a request has stopped waiting. A request with no usable deadline never expires. @param array<string,mixed> $request */
    public static function expired(array $request, float $now): bool
    {
        $deadline = $request['deadline'] ?? null;
        return (is_int($deadline) || is_float($deadline)) && $now > (float)$deadline;
    }

    /**
     * The restart rule: at most 3 restarts in 10 minutes.
     *
     * @param list<int> $times the times of earlier restarts
     * @return array{allowed:bool,times:list<int>} the times that still count, with this one when it is allowed
     */
    public static function restartDecision(array $times, int $now): array
    {
        $recent = self::recentRestarts($times, $now);
        if (count($recent) >= self::MAX_RESTARTS) return ['allowed' => false, 'times' => $recent];
        $recent[] = $now;
        return ['allowed' => true, 'times' => $recent];
    }

    /**
     * Agent processes of this workspace that are not the bridge or its recorded child: an `acp` or `serve` process that
     * inherited this workspace's AICLI_SESSION_ID. The bridge starts nothing while one runs, so a workspace never has two agents.
     *
     * @param list<int> $except process ids that belong to the bridge
     * @return list<int>
     */
    public static function strayAgents(string $workspaceId, array $except = []): array
    {
        $found = [];
        foreach (glob(CodexRemoteProcess::$procRoot . '/[0-9]*', GLOB_ONLYDIR) ?: [] as $dir) {
            $pid = (int)basename($dir);
            if ($pid <= 1 || in_array($pid, $except, true)) continue;
            $environ = @file_get_contents($dir . '/environ');
            if (!is_string($environ) || !in_array('AICLI_SESSION_ID=' . $workspaceId, explode("\0", $environ), true)) continue;
            $identity = CodexRemoteProcess::identity($pid);
            if ($identity === null) continue;
            $words = preg_split('/\s+/', $identity['cmdline']) ?: [];
            if (in_array('acp', $words, true) || in_array('serve', $words, true)) {
                if (str_contains($identity['cmdline'], 'acp-bridge')) continue;
                $found[] = $pid;
            }
        }
        sort($found);
        return $found;
    }

    // ---- the socket ----

    public static function socketDir(): string
    {
        return self::$socketDirForTests !== null ? rtrim(self::$socketDirForTests, '/') : '/run/aicli-acp';
    }

    public static function socketPath(string $workspaceId): string
    {
        return self::socketDir() . '/' . CodexRemoteProcess::workspaceHash($workspaceId) . '.sock';
    }

    /** The private socket folder (0700). False when it is a link or cannot be made. */
    public static function ensureSocketDir(): bool
    {
        $dir = self::socketDir();
        if (is_link($dir)) return false;
        if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) return false;
        if (self::isLinkNow($dir)) return false;
        @chmod($dir, 0700);
        return true;
    }

    /**
     * Is the path a symbolic link now? The re-check after a mkdir must see the disk, not the stat cache or an earlier answer.
     * @phpstan-impure
     */
    private static function isLinkNow(string $path): bool
    {
        clearstatcache(true, $path);
        return is_link($path);
    }

    /**
     * One request to the bridge and its answer.
     *
     * @param array<string,mixed> $request
     * @return array{connected:bool,reply:?array<string,mixed>}
     */
    public static function request(string $workspaceId, array $request, float $timeout = 5.0): array
    {
        $path = self::socketPath($workspaceId);
        if (is_link($path) || !file_exists($path)) return ['connected' => false, 'reply' => null];
        $socket = @stream_socket_client('unix://' . $path, $errno, $error, 1.0);
        if (!is_resource($socket)) return ['connected' => false, 'reply' => null];
        // The bridge drops a request whose caller has stopped waiting, so a prompt that was answered "uncertain" is never sent later.
        $json = json_encode(self::withDeadline($request, $timeout), JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
        if (!is_string($json) || @fwrite($socket, $json . "\n") === false) {
            @fclose($socket);
            return ['connected' => true, 'reply' => null];
        }
        $seconds = (int)floor($timeout);
        stream_set_timeout($socket, $seconds, (int)(($timeout - $seconds) * 1000000));
        $line = @fgets($socket, 4 * 1048576);
        @fclose($socket);
        $reply = is_string($line) ? json_decode($line, true) : null;
        return ['connected' => true, 'reply' => is_array($reply) ? $reply : null];
    }
}
