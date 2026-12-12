<?php
/**
 * <module_context>
 *     <name>AgentLinkService</name>
 *     <description>Checks links from an agent and stores one short lived link per workspace. The live event carries
 *     only the workspace id and a random request id. A browser reads the link once through a CSRF checked action
 *     (docs/specs/AGENT_OPEN_LINK.md, Forgejo #1324).</description>
 *     <dependencies>CallerIdentity, SecretPaths, AtomicWriteService, EventBus, SpawnService, LogService.</dependencies>
 *     <constraints>Only the caller's workspace can publish. The URL stays in a private state file for at most two
 *     minutes. A browser must name the matching workspace and request id to read it. A workspace can publish one
 *     link every two seconds. The Activity tray and event ledger get no link data.</constraints>
 * </module_context>
 */

namespace AICliAgents\Services;

require_once __DIR__ . '/CallerIdentity.php';
require_once __DIR__ . '/SecretPaths.php';
require_once __DIR__ . '/AtomicWriteService.php';

final class AgentLinkService
{
    public const MAX_BYTES = 2048;
    public const PENDING_TTL_SECONDS = 120;
    public const WORKSPACE_COOLDOWN_SECONDS = 2;

    /** @var callable|null fn(string $id): bool. Test seam: true when the id names a saved workspace. */
    public static $workspaceExists = null;
    /** Test seam for a temporary state folder. Used only when AICLI_TEST_TMP is defined. */
    public static ?string $stateDirOverride = null;
    /** @var callable|null Test clock. Used only when AICLI_TEST_TMP is defined. */
    public static $clock = null;

    /** @return array{reason:?string,parts:?array} */
    private static function inspectUrl(string $url): array
    {
        if (strlen($url) > self::MAX_BYTES) return ['reason' => 'The link is too long (more than 2048 bytes).', 'parts' => null];
        if (preg_match('/[\x00-\x20\x7f]/', $url) === 1) return ['reason' => 'The link has a space or a control character.', 'parts' => null];
        try {
            $parts = parse_url($url);
        } catch (\Throwable $e) {
            $parts = false;
        }
        if (!is_array($parts)
            || !in_array(strtolower((string)($parts['scheme'] ?? '')), ['http', 'https'], true)
            || (string)($parts['host'] ?? '') === '') {
            return ['reason' => 'Only http and https links with a host name can be opened.', 'parts' => null];
        }
        $port = $parts['port'] ?? null;
        if ($port !== null && ($port < 0 || $port > 65535)) {
            return ['reason' => 'The link has an invalid port number.', 'parts' => null];
        }
        if (array_key_exists('user', $parts) || array_key_exists('pass', $parts)) {
            return ['reason' => 'Links with a user name or password cannot be opened.', 'parts' => null];
        }
        // Reject an empty user name too. PHP can omit the user key for this form.
        if (preg_match('~^https?://([^/?#]*)~i', $url, $authority) === 1 && str_contains($authority[1], '@')) {
            return ['reason' => 'Links with a user name or password cannot be opened.', 'parts' => null];
        }
        return ['reason' => null, 'parts' => $parts];
    }

    /** Why the URL is refused, in plain words, or null when it passes. */
    public static function refusal(string $url): ?string
    {
        return self::inspectUrl($url)['reason'];
    }

    /** @return array<string,mixed> */
    public static function push(string $url): array
    {
        $checked = self::inspectUrl($url);
        if ($checked['reason'] !== null) return ['status' => 'error', 'message' => $checked['reason']];
        try {
            $id = CallerIdentity::sessionId();
        } catch (\Throwable $e) {
            return ['status' => 'error', 'message' => 'The caller is not a known workspace, so no browser terminal can be told.'];
        }
        if (!self::workspaceExists($id)) {
            return ['status' => 'error', 'message' => 'The caller is not a known workspace, so no browser terminal can be told.'];
        }

        $now = self::now();
        $result = self::withWorkspaceLock($id, static function (string $statePath) use ($id, $url, $now): array {
            $state = self::loadState($statePath, $id);
            if ($state === null) return ['status' => 'error', 'message' => 'The link could not be stored safely.'];
            $lastIssuedAt = (int)($state['lastIssuedAt'] ?? 0);
            if ($lastIssuedAt > 0 && $now < $lastIssuedAt + self::WORKSPACE_COOLDOWN_SECONDS) {
                return ['status' => 'error', 'message' => 'Wait before asking to open another link.'];
            }
            try {
                $requestId = bin2hex(random_bytes(16));
            } catch (\Throwable $e) {
                return ['status' => 'error', 'message' => 'The link could not be stored safely.'];
            }
            $state['workspaceId'] = $id;
            $state['lastIssuedAt'] = $now;
            $state['pending'] = ['requestId' => $requestId, 'url' => $url, 'createdAt' => $now];
            if (!self::saveState($statePath, $state)) {
                return ['status' => 'error', 'message' => 'The link could not be stored safely.'];
            }
            EventBus::publish('workspace', [], ['event' => 'open_link', 'id' => $id, 'requestId' => $requestId]);
            return ['status' => 'ok', 'requestId' => $requestId];
        });
        if (($result['status'] ?? '') !== 'ok') return $result;

        $host = (string)($checked['parts']['host'] ?? '');
        LogService::log("A link of workspace $id was sent to the browser terminal (host $host).", LogService::LOG_DEBUG, 'AgentLinkService');
        return ['status' => 'ok', 'message' => 'The link was sent to the browser terminal of this workspace.'];
    }

    /** @return array<string,mixed> */
    public static function read(string $workspaceId, string $requestId): array
    {
        if (!self::validWorkspaceId($workspaceId) || preg_match('/^[a-f0-9]{32}$/D', $requestId) !== 1) {
            return ['status' => 'error', 'message' => 'This link request is no longer available.'];
        }
        if (!self::workspaceExists($workspaceId)) {
            return ['status' => 'error', 'message' => 'This link request is no longer available.'];
        }
        $now = self::now();
        return self::withWorkspaceLock($workspaceId, static function (string $statePath) use ($workspaceId, $requestId, $now): array {
            $state = self::loadState($statePath, $workspaceId);
            if ($state === null || (string)($state['workspaceId'] ?? '') !== $workspaceId) {
                return ['status' => 'error', 'message' => 'This link request is no longer available.'];
            }
            $pending = $state['pending'] ?? null;
            if (!is_array($pending) || !hash_equals((string)($pending['requestId'] ?? ''), $requestId)) {
                return ['status' => 'error', 'message' => 'This link request is no longer available.'];
            }
            $createdAt = (int)($pending['createdAt'] ?? 0);
            if ($createdAt <= 0 || $now > $createdAt + self::PENDING_TTL_SECONDS) {
                $state['pending'] = null;
                if (!self::saveState($statePath, $state)) {
                    return ['status' => 'error', 'message' => 'This link request is no longer available.'];
                }
                return ['status' => 'error', 'message' => 'This link request is no longer available.'];
            }
            $url = (string)($pending['url'] ?? '');
            if (self::refusal($url) !== null) {
                $state['pending'] = null;
                self::saveState($statePath, $state);
                return ['status' => 'error', 'message' => 'This link request is no longer available.'];
            }
            $state['pending'] = null;
            if (!self::saveState($statePath, $state)) {
                return ['status' => 'error', 'message' => 'This link request is no longer available.'];
            }
            return ['status' => 'ok', 'url' => $url];
        });
    }

    private static function workspaceExists(string $id): bool
    {
        if (!self::validWorkspaceId($id)) return false;
        return self::$workspaceExists !== null
            ? (bool)(self::$workspaceExists)($id)
            : SpawnService::findRecord($id) !== null;
    }

    private static function validWorkspaceId(string $id): bool
    {
        return preg_match('/^[A-Za-z0-9_-]{1,64}$/D', $id) === 1;
    }

    private static function stateDir(): string
    {
        if (defined('AICLI_TEST_TMP') && self::$stateDirOverride !== null) return rtrim(self::$stateDirOverride, '/');
        return SecretPaths::LIVE_STATE_ROOT . '/open-links';
    }

    private static function now(): int
    {
        if (defined('AICLI_TEST_TMP') && is_callable(self::$clock)) return (int)(self::$clock)();
        return time();
    }

    /** @return array<string,mixed> */
    private static function withWorkspaceLock(string $id, callable $callback): array
    {
        $dir = self::stateDir();
        if (!is_dir($dir)) {
            $oldUmask = umask(0077);
            $made = @mkdir($dir, 0700, true);
            umask($oldUmask);
            if (!$made && !is_dir($dir)) return ['status' => 'error', 'message' => 'The link could not be stored safely.'];
        }
        $dirStat = @lstat($dir);
        if (is_link($dir) || !is_array($dirStat) || ($dirStat['mode'] & 0170000) !== 0040000) {
            return ['status' => 'error', 'message' => 'The link could not be stored safely.'];
        }
        @chmod($dir, 0700);
        $key = hash('sha256', $id);
        $lockPath = $dir . '/' . $key . '.lock';
        $statePath = $dir . '/' . $key . '.json';
        if (is_link($lockPath)) return ['status' => 'error', 'message' => 'The link could not be stored safely.'];
        $lock = @fopen($lockPath, 'c');
        if (!is_resource($lock)) return ['status' => 'error', 'message' => 'The link could not be stored safely.'];
        @chmod($lockPath, 0600);
        $deadline = microtime(true) + 1.0;
        while (!@flock($lock, LOCK_EX | LOCK_NB)) {
            if (microtime(true) >= $deadline) {
                fclose($lock);
                return ['status' => 'error', 'message' => 'The link could not be stored safely.'];
            }
            usleep(10000);
        }
        try {
            return $callback($statePath);
        } finally {
            @flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /** @return array<string,mixed>|null */
    private static function loadState(string $path, string $id): ?array
    {
        if (!file_exists($path)) return ['workspaceId' => $id, 'lastIssuedAt' => 0, 'pending' => null];
        if (is_link($path) || !is_file($path)) return null;
        $state = json_decode((string)@file_get_contents($path), true);
        if (!is_array($state) || (string)($state['workspaceId'] ?? '') !== $id) return null;
        return $state;
    }

    /** @param array<string,mixed> $state */
    private static function saveState(string $path, array $state): bool
    {
        $json = json_encode($state, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        return $json !== false && AtomicWriteService::write($path, $json, 0600);
    }
}
