<?php
/**
 * <module_context>
 *     <name>TrayVisibility</name>
 *     <description>Decides which Activity tray rows a person sees. Each row belongs to at most one group (agent changes, Notebook updates,
 *     background jobs, continues, usage-limit holds, Relay messages waiting, helpers, routine guard records, workspace starts,
 *     maintenance, phone and linked boxes). A server setting for each group, and a per-workspace override for the groups that an agent
 *     workspace causes, decide: show, only problems, or hide. Spec: docs/specs/NOTICE_TRAY_SETTINGS.md (#1311).</description>
 *     <dependencies>ConfigService (server settings, workspace records), WorkspaceOverrides (the override rows), ActivityService (the daily summary row).</dependencies>
 *     <constraints>Hide never means "do not record": the row stays in the Activity store and the event ledger; only the list and the live push leave it out.
 *     Approvals, notices, data-loss rows and security rows are never hidden (the review, section C2). Only a person changes the settings: no key
 *     is on the agent allow-list. Never throws: on any fault the row is shown.</constraints>
 * </module_context>
 */

namespace AICliAgents\Services;

final class TrayVisibility
{
    /**
     * group => [server key, override name or null, values, default].
     * Values are the words stored. The first value of "problems" groups that lists 'problems' shows only a failed, stalled or problem row.
     * @var array<string,array{key:string,override:?string,values:list<string>,default:string}>
     */
    public const GROUPS = [
        'agent_changes'    => ['key' => 'tray_agent_changes',    'override' => 'trayAgentChanges', 'values' => ['show', 'settings', 'hide'],            'default' => 'show'],
        'notebook_updates' => ['key' => 'tray_notebook_updates', 'override' => 'trayNotebook',     'values' => ['follow', 'all', 'needs_you', 'none'],    'default' => 'follow'],
        'background_jobs'  => ['key' => 'tray_background_jobs',  'override' => 'trayJobs',         'values' => ['show', 'problems', 'hide'],              'default' => 'show'],
        'continues'        => ['key' => 'tray_continues',        'override' => 'trayContinues',    'values' => ['show', 'problems', 'hide'],              'default' => 'problems'],
        'quota_holds'      => ['key' => 'tray_quota_holds',      'override' => 'trayQuota',        'values' => ['show', 'problems', 'hide'],              'default' => 'show'],
        'relay_waiting'    => ['key' => 'tray_relay_waiting',    'override' => 'trayRelay',        'values' => ['show', 'hide'],                          'default' => 'show'],
        'helpers'          => ['key' => 'tray_helpers',          'override' => 'trayHelpers',      'values' => ['show', 'problems', 'hide'],              'default' => 'show'],
        'guard_routine'    => ['key' => 'tray_guard_routine',    'override' => 'trayGuard',        'values' => ['show', 'daily', 'hide'],                 'default' => 'show'],
        'starts'           => ['key' => 'tray_starts',           'override' => null,               'values' => ['slow', 'failures'],                      'default' => 'slow'],
        'maintenance'      => ['key' => 'tray_maintenance',      'override' => null,               'values' => ['show', 'problems'],                      'default' => 'show'],
        'remote'           => ['key' => 'tray_remote',           'override' => null,               'values' => ['show', 'problems', 'hide'],              'default' => 'show'],
    ];

    /** Tools of the Activity rows that are never hidden: they are the audit of who loosened a protection or shared a secret. */
    private const NEVER_TOOLS = ['shfs_guard_protection', 'helper_secret_grant', 'workspace_override', 'aicli_set_workspace_credentials_protection'];

    /**
     * May the records of this agent tool be counted into one row (TrayGrouping, #1313)? Never a protection, a secret, a credential or an
     * environment tool, and never a tool that is on the never-hidden list: each of those calls keeps its own row, as the audit of who loosened what.
     */
    public static function mayGroup(string $tool): bool
    {
        if (in_array($tool, self::NEVER_TOOLS, true)) return false;
        return preg_match('/protection|secret|credential|dm_mode|_env$|guard/', $tool) !== 1;
    }

    /**
     * The setting for agent actions on a workspace that is NOT the agent's own helper (typing into it or stopping it). A workspace that the agent created (`createdBy`) counts as its own, as in closeOwn.
     * `show` (default) shows such a row even when "Changes made by agents" hides it; `follow` uses the choice of "Changes made by agents".
     * An action on the agent's own helper (a child or a descendant) is an ordinary change and follows "Changes made by agents".
     * @var array{key:string,override:string,values:list<string>,default:string}
     */
    public const CROSS = ['key' => 'tray_agent_cross_workspace', 'override' => 'trayCross', 'values' => ['show', 'follow'], 'default' => 'show'];

    /** The agent tools whose record counts as "a setting or a protection" for the mode "Only settings and protections". */
    private const SETTINGS_TOOLS = ['aicli_update_workspace', 'aicli_propose_autocontinue_pattern'];

    /** Test seam: a list of workspace records that replaces the stored list. @var list<array<string,mixed>>|null */
    public static ?array $recordsForTests = null;

    /** Test seam: a config array that replaces the stored config. @var array<string,mixed>|null */
    public static ?array $configForTests = null;

    /** Test seams: a function that replaces the read of the stored config, or of the workspace list (a test counts the reads). @var callable|null */
    public static $configLoaderForTests = null;
    /** @var callable|null */
    public static $recordsLoaderForTests = null;

    /** How long the daily lock is polled before the write goes on without it, in seconds. Public so that a test can shorten it. */
    public static float $dailyLockSeconds = 10.0;

    /** The server settings keys of the card, in the order of the card. @return list<string> */
    public static function keys(): array
    {
        return array_merge(array_column(self::GROUPS, 'key'), [self::CROSS['key']]);
    }

    /** The definition of each group, with the cross-workspace setting as the pseudo group agent_cross. @return array<string,array{key:string,override:?string,values:list<string>,default:string}> */
    private static function defs(): array
    {
        return self::GROUPS + ['agent_cross' => self::CROSS];
    }

    /** The value words a server setting may hold (a clean value is one of them). @return list<string> */
    public static function allowed(string $key): array
    {
        foreach (self::defs() as $g) {
            if ($g['key'] === $key) return $g['values'];
        }
        return [];
    }

    /** The default of a server setting, '' when the key is not one of the card. */
    public static function defaultFor(string $key): string
    {
        foreach (self::defs() as $g) {
            if ($g['key'] === $key) return $g['default'];
        }
        return '';
    }

    /** A clean value for a server setting: one of the allowed words, else the default. @param mixed $value */
    public static function cleanValue(string $key, $value): string
    {
        $v = is_scalar($value) ? strtolower(trim((string)$value)) : '';
        return in_array($v, self::allowed($key), true) ? $v : self::defaultFor($key);
    }

    /**
     * The group of a row, or null when the row belongs to no group (it is always shown). A group that the writer named in meta.group
     * wins; the others are read from the kind of the row (its tool, its id and its type).
     * @param array<string,mixed> $entry
     */
    public static function groupOf(array $entry): ?string
    {
        $meta = is_array($entry['meta'] ?? null) ? $entry['meta'] : [];
        $kind = (string)($meta['kind'] ?? '');
        // A notice is never hidden, whatever group a writer named (this includes the daily summary of the guard records).
        if ($kind === 'notice') return null;
        $named = is_string($meta['group'] ?? null) ? $meta['group'] : '';
        if ($named !== '' && isset(self::GROUPS[$named])) return $named;
        $id = (string)($entry['opId'] ?? '');
        $type = (string)($entry['type'] ?? '');
        $tool = (string)($meta['tool'] ?? '');
        if ($type === 'relay_waiting') {
            // A row that needs the person is never grouped: a continue that stays unsent (press Enter) and a notice held past its
            // maximum wait ("waits behind an open menu"). The last sender decides the reason code, so look at every sender.
            if ((string)($entry['reasonCode'] ?? '') === 'own-notice-unsent') return null;
            foreach ((array)($meta['senders'] ?? []) as $s) {
                if (is_array($s) && (!empty($s['wait_notified']) || (string)($s['reason'] ?? '') === 'own-notice-unsent')) return null;
            }
            return 'relay_waiting';
        }
        if ($type === 'relay_peer_queue') return 'remote';
        if ($type === 'background_job' || $tool === 'background_job') return 'background_jobs';
        if ($type === 'start') return 'starts';
        if ($tool === 'codex_remote' || strpos($id, 'relay_setup_') === 0) return 'remote';
        // #1314: an agent that arms or clears its scheduled continue (the hourly heartbeat) is a continue, not "a change by an agent".
        if (in_array($tool, ['aicli_set_scheduled_continue', 'aicli_clear_scheduled_continue'], true) && strpos($id, 'admin_') === 0 && $kind === 'record') return 'continues';
        if (strpos($id, 'sched_cont_') === 0 || strpos($id, 'transient_') === 0 || $tool === 'transient_error') return 'continues';
        if (strpos($id, 'quota_hold_') === 0) return 'quota_holds';
        if (strpos($id, 'spawn_notice_') === 0) return 'helpers';
        if (in_array($tool, ['shfs_guard', 'credential_view'], true) || ($tool === 'secret_guard' && $kind === 'record')) return 'guard_routine';
        if ($id === 'version_check' || strpos($id, 'home_cache_') === 0 || strpos($id, StorageReclaimNoticeService::OP_PREFIX) === 0) return 'maintenance';
        if (strpos($id, 'admin_artefacts_') === 0 || isset($meta['artefactId'])) return 'notebook_updates';
        if (strpos($id, 'admin_') === 0 && strpos($tool, 'aicli_') === 0 && $kind === 'record') return 'agent_changes';
        return null;
    }

    /**
     * Is $target the caller itself, or a helper that the caller made (a child or a descendant)? The walk goes up from the target by the
     * parent that the spawn record names (else `createdBy`). A target with no record is not an own helper.
     * @param list<array<string,mixed>>|null $records
     */
    public static function isOwnHelper(string $caller, string $target, ?array $records = null): bool
    {
        if ($caller === '' || $target === '') return false;
        if ($caller === $target) return true;
        $byId = [];
        foreach (self::records($records) as $w) { $byId[(string)($w['id'] ?? '')] = $w; }
        $id = $target;
        for ($depth = 0; $depth < 8 && isset($byId[$id]); $depth++) {
            $w = $byId[$id];
            $parent = (string)(is_array($w['spawn'] ?? null) ? ($w['spawn']['parent'] ?? '') : '');
            if ($parent === '') $parent = (string)($w['createdBy'] ?? '');
            if ($parent === $caller) return true;
            if ($parent === '' || $parent === $id) return false;
            $id = $parent;
        }
        return false;
    }

    /** True when the row is a problem: it failed, stalled, or the writer marked it (meta.problem). @param array<string,mixed> $entry */
    public static function isProblem(array $entry): bool
    {
        $meta = is_array($entry['meta'] ?? null) ? $entry['meta'] : [];
        if (!empty($meta['problem'])) return true;
        if (in_array((string)($entry['status'] ?? ''), ['failed', 'stalled'], true)) return true;
        return trim((string)($entry['error'] ?? '')) !== '';
    }

    /** @param array<string,mixed>|null $config @return array<string,mixed> */
    private static function config(?array $config): array
    {
        if ($config !== null) return $config;
        if (self::$configForTests !== null) return self::$configForTests;
        if (self::$configLoaderForTests !== null) return (self::$configLoaderForTests)();
        try { return ConfigService::getConfig(); } catch (\Throwable $e) { return []; }
    }

    /** @return list<array<string,mixed>> */
    private static function records(?array $records): array
    {
        if ($records !== null) return $records;
        if (self::$recordsForTests !== null) return self::$recordsForTests;
        if (self::$recordsLoaderForTests !== null) return (self::$recordsLoaderForTests)();
        try {
            $s = ConfigService::getWorkspaces()['sessions'] ?? [];
            return is_array($s) ? array_values(array_filter($s, 'is_array')) : [];
        } catch (\Throwable $e) {
            return [];
        }
    }

    /** The server mode of a group: the stored word if it is allowed, else the default. @param array<string,mixed> $config */
    public static function serverMode(string $group, array $config): string
    {
        $g = self::defs()[$group] ?? null;
        if ($g === null) return 'show';
        $v = is_scalar($config[$g['key']] ?? null) ? strtolower(trim((string)$config[$g['key']])) : '';
        $mode = in_array($v, $g['values'], true) ? $v : $g['default'];
        if ($group === 'notebook_updates' && $mode === 'follow') {
            // Follow the older Notebook setting: all, needs_you or none.
            $n = is_scalar($config['notebook_change_notices'] ?? null) ? (string)$config['notebook_change_notices'] : 'all';
            return in_array($n, ['all', 'needs_you', 'none'], true) ? $n : 'all';
        }
        // The old run_notify_routine key has no meaning here; the router maps it (docs/specs/NOTICE_TRAY_SETTINGS.md).
        return $mode;
    }

    /**
     * The mode of a group for one workspace: the override of the workspace, else the override of its parent (a helper follows the
     * parent unless it has its own), else the server mode.
     * @param array<string,mixed>|null $config
     * @param list<array<string,mixed>>|null $records
     */
    public static function modeFor(string $group, string $workspaceId = '', ?array $config = null, ?array $records = null): string
    {
        $g = self::defs()[$group] ?? null;
        if ($g === null) return 'show';
        $config = self::config($config);
        if ($g['override'] !== null && $workspaceId !== '') {
            $list = self::records($records);
            $byId = [];
            foreach ($list as $w) { $byId[(string)($w['id'] ?? '')] = $w; }
            $id = $workspaceId;
            for ($depth = 0; $depth < 4 && $id !== '' && isset($byId[$id]); $depth++) {
                $w = $byId[$id];
                $over = WorkspaceOverrides::of($w)[$g['override']] ?? null;
                if ($over !== null && in_array($over, $g['values'], true)) return $over;
                $parent = (string)(is_array($w['spawn'] ?? null) ? ($w['spawn']['parent'] ?? '') : '');
                if ($parent === '') $parent = (string)($w['createdBy'] ?? '');
                if ($parent === $id) break;
                $id = $parent;
            }
        }
        return self::serverMode($group, $config);
    }

    /**
     * Is the row shown? Approvals, notices and the rows of no group are always shown. Never throws: a fault shows the row.
     * @param array<string,mixed> $entry
     * @param array<string,mixed>|null $config
     * @param list<array<string,mixed>>|null $records
     */
    public static function isVisible(array $entry, ?array $config = null, ?array $records = null): bool
    {
        try {
            if ((string)($entry['status'] ?? '') === 'pending_approval') return true;
            $meta = is_array($entry['meta'] ?? null) ? $entry['meta'] : [];
            if (!empty($meta['never']) || in_array((string)($meta['tool'] ?? ''), self::NEVER_TOOLS, true)) return true;
            $group = self::groupOf($entry);
            if ($group === null) return true;
            // The config and the workspace list are read ONCE for this row (the live push path calls this for every publish).
            $config = self::config($config);
            $records = self::records($records);
            $ws = (string)($meta['workspaceId'] ?? ($meta['sessionId'] ?? ''));
            // A closed helper's record names a workspace that has no record any more: follow the parent that the writer stamped.
            $parent = (string)($meta['parentWorkspaceId'] ?? '');
            if ($ws !== '' && $parent !== '') {
                $known = false;
                foreach ($records as $w) { if ((string)($w['id'] ?? '') === $ws) { $known = true; break; } }
                if (!$known) $ws = $parent;
            }
            // An agent action on a workspace that is not its own helper (typing into it, stopping it): the setting
            // "Agent actions on other workspaces" decides. `show` (default) shows it whatever "Changes made by agents" says.
            // An action on its own helper is an ordinary change and follows "Changes made by agents". The writer stored the
            // decision (`meta.crossWorkspace`) when the action happened, so a helper that closes later does not change the row.
            // An old row with no stored decision uses the walk over the workspace list.
            $target = (string)($meta['targetWorkspaceId'] ?? '');
            if ($group === 'agent_changes' && $target !== '') {
                $cross = array_key_exists('crossWorkspace', $meta) ? (bool)$meta['crossWorkspace'] : !self::isOwnHelper($ws, $target, $records);
                if ($cross && self::modeFor('agent_cross', $ws, $config, $records) === 'show') return true;
            }
            $mode = self::modeFor($group, $ws, $config, $records);
            switch ($mode) {
                case 'hide': case 'none': return false;
                case 'daily': return !empty($meta['daily']);
                case 'problems': return self::isProblem($entry);
                case 'failures': return self::isProblem($entry);
                case 'settings':
                    $tool = (string)($meta['tool'] ?? '');
                    return strpos($tool, 'aicli_set_') === 0 || in_array($tool, self::SETTINGS_TOOLS, true);
                case 'needs_you': return !empty($meta['needsYou']);
                default: return true;
            }
        } catch (\Throwable $e) {
            return true;
        }
    }

    /**
     * The rows that are shown.
     * @param list<array<string,mixed>> $entries
     * @param array<string,mixed>|null $config
     * @return list<array<string,mixed>>
     */
    public static function filter(array $entries, ?array $config = null, ?array $records = null): array
    {
        $config = self::config($config);
        $records = self::records($records);
        $out = [];
        foreach ($entries as $e) {
            if (is_array($e) && self::isVisible($e, $config, $records)) $out[] = $e;
        }
        return $out;
    }

    /** True when the entry about to be registered is a routine guard record whose mode is daily (reads no store). @param array<string,mixed> $entry */
    public static function isDailyFold(array $entry, ?array $config = null, ?array $records = null): bool
    {
        try {
            $meta = is_array($entry['meta'] ?? null) ? $entry['meta'] : [];
            return empty($meta['daily']) && self::groupOf($entry) === 'guard_routine'
                && self::modeFor('guard_routine', (string)($meta['workspaceId'] ?? ''), $config, $records) === 'daily';
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * Run $fn under a cross-process lock, so the read-raise-write of the daily count is exact. The lock is non-blocking
     * (LOCK_EX | LOCK_NB in a poll loop with a short deadline). When the lock is not free in time, $fn still runs: a count that is
     * one too low is better than a lost record.
     * @template T
     * @param callable():T $fn
     * @return T
     */
    public static function withDailyLock(string $dir, callable $fn)
    {
        $h = null;
        try {
            if (!is_dir($dir)) @mkdir($dir, 0755, true);
            $h = @fopen($dir . '/guard_daily.lock', 'c');
            if ($h !== false && $h !== null) {
                $deadline = microtime(true) + self::$dailyLockSeconds;
                $got = false;
                while (!($got = @flock($h, LOCK_EX | LOCK_NB))) {
                    if (microtime(true) >= $deadline) break;
                    usleep(10000);
                }
                if (!$got) { @fclose($h); $h = null; }
            } else {
                $h = null;
            }
        } catch (\Throwable $e) {
            $h = null;
        }
        try {
            return $fn();
        } finally {
            if (is_resource($h)) { @flock($h, LOCK_UN); @fclose($h); }
        }
    }

    /**
     * The daily summary of the routine guard records (mode "Daily summary"). When the row that a writer is about to register is a routine guard
     * record and its mode is daily, this returns the id and the fields of one summary row for the day with the new count; else null.
     * The summary stays until the person dismisses it (a notice), and it is shown whatever the mode says.
     * @param array<string,mixed> $entry the entry about to be registered
     * @return array{opId:string,label:string,count:int}|null
     */
    public static function dailySummaryFor(array $entry, ?array $config = null, ?array $records = null, ?int $now = null): ?array
    {
        try {
            $meta = is_array($entry['meta'] ?? null) ? $entry['meta'] : [];
            if (!empty($meta['daily']) || self::groupOf($entry) !== 'guard_routine') return null;
            if (self::modeFor('guard_routine', (string)($meta['workspaceId'] ?? ''), $config, $records) !== 'daily') return null;
            $opId = 'guard_daily_' . date('Ymd', $now ?? time());
            $prior = ActivityService::get($opId);
            $count = 1 + (int)($prior['meta']['count'] ?? 0);
            return ['opId' => $opId, 'count' => $count,
                'label' => 'Protections did their job ' . $count . ($count === 1 ? ' time' : ' times') . ' today'];
        } catch (\Throwable $e) {
            return null;
        }
    }
}
