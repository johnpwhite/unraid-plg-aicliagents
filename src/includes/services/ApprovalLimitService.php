<?php
/**
 * <module_context>
 *     <name>ApprovalLimitService</name>
 *     <description>The flood rules for approval proposals of an agent workspace (docs/specs/APPROVAL_LIMITS.md, issue #1321).
 *     A workspace may hold at most N open proposals (setting approval_max_open_per_workspace, default 5). An identical open
 *     proposal from the same workspace is joined, not written again. A proposal that nobody answered for
 *     approval_expiry_days (default 7) ends as "Expired" and nothing runs. Both numbers have a server default and a
 *     per-workspace override (WorkspaceOverrides approvalMax and approvalExpiry). 0 turns a rule off.</description>
 *     <dependencies>ActivityService, ConfigService, WorkspaceOverrides, CommandApprovalService (its own join and 30 minute
 *     expiry stay), EventLedger (the ledger event approval.expired), SpawnService (names).</dependencies>
 *     <constraints>Static methods only. Only a person loosens a limit: this class reads the numbers and never writes them.
 *     A call with no workspace id (a person at the admin CLI, a script run, the installer check) is never limited and never
 *     joined. An expired row is ended with ActivityService::transitionIf, so an Approve and an expiry cannot both win.
 *     Best effort on the ledger: a failed write never blocks the expiry. The clock has a test seam ($now).</constraints>
 * </module_context>
 */

namespace AICliAgents\Services;

final class ApprovalLimitService
{
    /** Server default of approval_max_open_per_workspace. */
    public const DEFAULT_MAX_OPEN = 5;
    /** Server default of approval_expiry_days. */
    public const DEFAULT_EXPIRY_DAYS = 7;
    /** Highest value of approval_max_open_per_workspace. 0 is "no limit". */
    public const MAX_OPEN_CEILING = 50;
    /** Highest value of approval_expiry_days. 0 is "never expires". */
    public const EXPIRY_DAYS_CEILING = 365;
    /** Seconds that a proposal waits for the cross-process lock before it is refused. */
    public const LOCK_WAIT_SECONDS = 10;
    /** The meta key that holds the start of the expiry window of an open row (Unix seconds). */
    public const CLOCK_KEY = 'approvalClock';

    /** @var callable|null fn(): int. Replaces time() (tests). */
    public static $now = null;

    private static function now(): int
    {
        return self::$now !== null ? (int)(self::$now)() : time();
    }

    /**
     * One whole number: the workspace override, else the server value, else the default. A bad value reads as the default.
     */
    private static function number(string $workspaceId, string $overrideName, string $configKey, int $default, int $ceiling): int
    {
        $ok = static fn($v): bool => is_scalar($v) && preg_match('/^\d{1,5}$/D', trim((string)$v)) === 1 && (int)trim((string)$v) <= $ceiling;
        try {
            if ($workspaceId !== '') {
                foreach ((ConfigService::getWorkspaces()['sessions'] ?? []) as $w) {
                    if (is_array($w) && (string)($w['id'] ?? '') === $workspaceId) {
                        $over = WorkspaceOverrides::of($w)[$overrideName] ?? null;
                        if ($over !== null && $ok($over)) return (int)$over;
                        break;
                    }
                }
            }
            $server = ConfigService::getConfig()[$configKey] ?? null;
            if ($server !== null && $ok($server)) return (int)trim((string)$server);
        } catch (\Throwable $e) {
            // A config that cannot be read gives the safe default.
        }
        return $default;
    }

    /** The most open proposals that $workspaceId may hold. 0 means no limit. */
    public static function maxOpen(string $workspaceId): int
    {
        return self::number($workspaceId, 'approvalMax', 'approval_max_open_per_workspace', self::DEFAULT_MAX_OPEN, self::MAX_OPEN_CEILING);
    }

    /** The days after which an unanswered proposal of $workspaceId expires. 0 means never. */
    public static function expiryDays(string $workspaceId): int
    {
        return self::number($workspaceId, 'approvalExpiry', 'approval_expiry_days', self::DEFAULT_EXPIRY_DAYS, self::EXPIRY_DAYS_CEILING);
    }

    /**
     * The whole proposal step under ONE cross-process lock: check, join, write, stamp. Two callers at the same moment
     * cannot both pass the limit, and two identical callers cannot both write a row. The lock is a file in the Activity
     * folder (state folder, never /mnt/user), taken with LOCK_EX | LOCK_NB in a poll loop with a deadline.
     *
     * A call with no workspace id (a person at the admin CLI, a script run) is never limited: $write runs at once.
     * When the check itself fails (the lock is not free in time, an unreadable folder), an agent caller is REFUSED
     * (fail closed) with a plain sentence and a WARN line goes to the log.
     *
     * @param array<string,mixed> $params What the proposal records.
     * @param callable():array<string,mixed> $write Writes the row and returns the tool reply (with `opId`), or ['error' => ...].
     * @return array<string,mixed> The reply of $write; or ['error' => sentence]; or the join reply (`joined` true, `opId`).
     */
    public static function guarded(string $workspaceId, string $tool, array $params, string $description, callable $write): array
    {
        if ($workspaceId === '') return $write();
        $fh = null;
        try {
            $dir = self::lockDir();
            if (!is_dir($dir)) @mkdir($dir, 0755, true);
            $fh = @fopen($dir . '/approval.lock', 'c');
            if ($fh === false) throw new \RuntimeException('the lock file could not be opened');
            $deadline = microtime(true) + self::LOCK_WAIT_SECONDS;
            while (!@flock($fh, LOCK_EX | LOCK_NB)) {
                if (microtime(true) >= $deadline) throw new \RuntimeException('the lock was busy for ' . self::LOCK_WAIT_SECONDS . ' seconds');
                usleep(10000);
            }
            $gate = self::gate($workspaceId, $tool, $params);
        } catch (\Throwable $e) {
            if (is_resource($fh)) { @flock($fh, LOCK_UN); @fclose($fh); }
            if (class_exists(LogService::class)) {
                LogService::log('approval limit check failed, the proposal was refused: ' . $e->getMessage(), LogService::LOG_WARN, 'ApprovalLimitService');
            }
            return ['error' => 'Refused. The plugin could not check how many of your requests already wait for a person, so it wrote nothing. Wait a moment and try again.'];
        }
        try {
            if (isset($gate['refuse'])) return ['error' => (string)$gate['refuse']];
            if (isset($gate['join']) && is_array($gate['join'])) {
                return ['opId' => (string)($gate['join']['opId'] ?? ''), 'description' => $description, 'joined' => true,
                    'message' => 'An identical request already waits for a person. Nothing new was written. Do not send it again and do not poll for the answer.'];
            }
            $r = $write();
            if (!isset($r['error']) && isset($r['opId'])) self::stamp((string)$r['opId']);
            return $r;
        } finally {
            @flock($fh, LOCK_UN);
            @fclose($fh);
        }
    }

    /** The folder of the lock file: the Activity folder (a test seam through AICLI_ACTIVITY_DIR, as in ActivityService). */
    private static function lockDir(): string
    {
        $env = getenv('AICLI_ACTIVITY_DIR');
        return ($env !== false && $env !== '') ? $env : ActivityService::defaultDir();
    }

    /** Record the start of the expiry window on an open row (R3 and the "no expiry at once on upgrade" rule). */
    private static function stamp(string $opId): void
    {
        ActivityService::transitionIf($opId, [ActivityService::STATUS_PENDING_APPROVAL], ['meta' => [self::CLOCK_KEY => self::now()]]);
    }

    /**
     * Decide what a new proposal may do. Order: end the stale rows of the workspace, look for an identical open one (join),
     * then compare the count with the limit (refuse). Call it only through guarded(): it needs the lock. It throws when
     * the Activity folder cannot be read.
     *
     * @param array<string,mixed> $params What the proposal would record.
     * @return array<string,mixed>  Key `join` (the open entry) or key `refuse` (a sentence); [] means go on and write the row.
     */
    public static function gate(string $workspaceId, string $tool, array $params): array
    {
        if ($workspaceId === '') return [];
        $want = self::canonical($params);
        $open = 0;
        $same = null;
        foreach (ActivityService::listAll() as $e) {
            if ((string)($e['status'] ?? '') !== ActivityService::STATUS_PENDING_APPROVAL) continue;
            if ((string)($e['meta']['workspaceId'] ?? '') !== $workspaceId) continue;
            $t = (string)($e['meta']['tool'] ?? '');
            if ($t === CommandApprovalService::TOOL) {
                if (CommandApprovalService::isExpired($e)) { CommandApprovalService::expire($e); continue; }
            } elseif (self::isExpired($e)) {
                self::expire($e);
                continue;
            }
            $open++;
            if ($same === null && $t === $tool && self::canonical(is_array($e['meta']['params'] ?? null) ? $e['meta']['params'] : []) === $want) $same = $e;
        }
        if ($same !== null) return ['join' => $same];
        $max = self::maxOpen($workspaceId);
        if ($max > 0 && $open >= $max) return ['refuse' => self::refusal($workspaceId, $max)];
        return [];
    }

    /**
     * The limit as the plugin reads it from a raw value (a bad or out-of-range value reads as the default). 0 means no limit.
     * AdminService::agentSettingRefusal() compares these effective values, not the raw text (as boot_write_limit_pct does).
     */
    public static function effectiveMaxOpen(string $raw): int
    {
        $raw = trim($raw);
        return (preg_match('/^\d{1,5}$/D', $raw) === 1 && (int)$raw <= self::MAX_OPEN_CEILING) ? (int)$raw : self::DEFAULT_MAX_OPEN;
    }
    /** The sentence an agent reads when a proposal is refused. */
    public static function refusal(string $workspaceId, int $max): string
    {
        $days = self::expiryDays($workspaceId);
        return "Refused. $max of your requests already wait for a person to Approve or Reject. $max is the limit for one workspace. Do not send more. "
            . ($days > 0 ? 'A request ends by itself after ' . $days . ($days === 1 ? ' day' : ' days') . '. ' : '')
            . 'Only a person can raise the limit (Settings, or the workspace menu, Rights and protections).';
    }

    /** Sorted JSON of $params, so that two proposals with the same content compare equal. @param array<mixed> $params */
    private static function canonical(array $params): string
    {
        $sort = static function ($v) use (&$sort) {
            if (!is_array($v)) return $v;
            $isList = array_keys($v) === range(0, count($v) - 1);
            if (!$isList) ksort($v);
            return array_map($sort, $v);
        };
        return (string)json_encode($sort($params));
    }

    /** True when an open proposal (not a command request) is older than the expiry of its workspace. @param array<string,mixed> $entry */
    public static function isExpired(array $entry): bool
    {
        $ws = (string)($entry['meta']['workspaceId'] ?? '');
        // A row with no workspace (a script run, the installer check) has its own rule and is never ended here.
        if ($ws === '') return false;
        $days = self::expiryDays($ws);
        if ($days <= 0) return false;
        // A row with no recorded start (it was written before this rule existed) is not expired: the sweep stamps it
        // first, and the window counts from that stamp, so an upgrade never ends old rows at once.
        $at = (int)($entry['meta'][self::CLOCK_KEY] ?? 0);
        return $at > 0 && (self::now() - $at) > $days * 86400;
    }

    /**
     * End one open proposal as "Expired". Nothing runs. Returns true when this call ended it.
     *
     * @param array<string,mixed> $entry
     */
    public static function expire(array $entry): bool
    {
        $opId = (string)($entry['opId'] ?? '');
        if ($opId === '') return false;
        $ws = (string)($entry['meta']['workspaceId'] ?? '');
        $days = self::expiryDays($ws);
        $step = 'Expired: nobody answered in ' . $days . ($days === 1 ? ' day' : ' days') . '. Nothing was done.';
        $done = ActivityService::transitionIf($opId, [ActivityService::STATUS_PENDING_APPROVAL],
            ['status' => 'done', 'error' => null, 'step' => $step, 'meta' => ['kind' => 'record']]);
        if ($done === null) return false;
        try {
            if (class_exists(EventLedger::class)) {
                $rec = $ws !== '' ? SpawnService::findRecord($ws) : null;
                $name = $rec !== null ? trim((string)($rec['name'] ?? '')) : '';
                if ($name === '') $name = $ws;
                $what = trim((string)($entry['label'] ?? 'a request'));
                EventLedger::append('approval.expired', ['workspaceId' => $ws], "A request from $name expired after $days " . ($days === 1 ? 'day' : 'days') . ': ' . $what,
                    ['tool' => (string)($entry['meta']['tool'] ?? ''), 'opId' => $opId, 'days' => $days]);
            }
        } catch (\Throwable $e) {
            // The row is the record. A ledger fault never undoes the expiry.
        }
        return true;
    }

    /**
     * End every open proposal that is past its expiry. A command request is skipped: CommandApprovalService has its own
     * 30 minute rule. Called by ActivityService::sweep(). Never throws.
     */
    public static function sweepExpired(): int
    {
        $n = 0;
        try {
            foreach (ActivityService::listAll() as $e) {
                if ((string)($e['status'] ?? '') !== ActivityService::STATUS_PENDING_APPROVAL) continue;
                if ((string)($e['meta']['tool'] ?? '') === CommandApprovalService::TOOL) continue;
                if ((string)($e['meta']['workspaceId'] ?? '') === '') continue;
                if ((int)($e['meta'][self::CLOCK_KEY] ?? 0) <= 0) { self::stamp((string)($e['opId'] ?? '')); continue; }
                if (self::isExpired($e) && self::expire($e)) $n++;
            }
        } catch (\Throwable $e) {
            // The next sweep tries again.
        }
        return $n;
    }
}
