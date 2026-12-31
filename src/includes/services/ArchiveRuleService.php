<?php
declare(strict_types=1);

/**
 * <module_context>
 *     <name>ArchiveRuleService</name>
 *     <description>The archive rule for old conversations (docs/specs/WORK_WHEN_STOPPED.md A1 to A8, Forgejo #1599). A person makes the rule on the
 *     Settings page. Inside it, an agent, a script or the clock starts a run with no new approval.</description>
 *     <dependencies>ConfigService (the rule), HistoryStoreService (what is old), AdminService (the job), AtomicWriteService, SecretPaths, StorageBackendMigrationService</dependencies>
 *     <constraints>A caller can only say "run" or "try": no folder, age or agent comes from the caller. The files move with the same job as a move that a person approves.</constraints>
 * </module_context>
 */

namespace AICliAgents\Services;

final class ArchiveRuleService
{
    public const WHEN = ['off', 'asked', 'weekly', 'daily'];
    public const DAYS = ['14', '30', '90', '180'];
    /** The clock starts a run from this hour of the night, local time. */
    private const HOUR = 3;
    private const HOUR_END = 6;
    private const CLOCK = 'the clock';

    /** @var ?callable(string,int,string):array<string,mixed> test seam: queue the job (home user, days, folder) */
    public static $queueForTests = null;
    /** @var ?callable(string):?string test seam: what is wrong with this folder */
    public static $folderCheckForTests = null;
    public static ?string $folderForTests = null;
    public static ?string $homeForTests = null;
    public static ?string $stampForTests = null;

    /** @return array{when:string,days:int,folder:string,user:string} */
    public static function rule(): array
    {
        $c = ConfigService::getConfig();
        $when = (string)($c['archive_rule_when'] ?? 'off');
        $days = (string)($c['archive_rule_days'] ?? '30');
        $user = (string)($c['user'] ?? '');
        return [
            'when' => in_array($when, self::WHEN, true) ? $when : 'off',
            'days' => (int)(in_array($days, self::DAYS, true) ? $days : '30'),
            'folder' => self::$folderForTests ?? (string)($c['history_move_path'] ?? ''),
            'user' => $user === '' || $user === '0' ? 'root' : $user,
        ];
    }

    /** A rule stands: an agent may not change the folder then (AdminService::setSetting). */
    public static function active(): bool
    {
        return self::rule()['when'] !== 'off';
    }

    /**
     * Do the rule now, or say what it would do.
     * @return array<string,mixed> status ok|error, message, and for a trial run the figures per agent
     */
    public static function run(bool $dryRun, string $by = 'asked'): array
    {
        $rule = self::rule();
        if ($rule['when'] === 'off') return self::error('no_rule', 'There is no archive rule. A person makes one in Settings: Archive old conversations.');
        if ($rule['folder'] === '') return self::error('no_folder', 'The rule has no folder. A person chooses one in Settings: Folder for moved sessions.');
        $wrong = self::$folderCheckForTests !== null ? (self::$folderCheckForTests)($rule['folder']) : AdminService::historyFolderProblem($rule['folder']);
        if ($wrong !== null) return self::error('folder', $wrong);
        if (StorageBackendMigrationService::isMigrationInProgress()) return self::error('busy', 'Storage is being migrated. Try again when it has finished.');

        if ($by === self::CLOCK) {
            // The supervisor waits for this call only a few seconds: the job itself looks for the files.
            $q = self::queue($rule);
            return isset($q['error']) ? self::error('queue', (string)$q['error']) : ['status' => 'ok', 'message' => 'The archive run started.', 'job_id' => (string)($q['job_id'] ?? '')];
        }
        $files = array_keys(array_filter(HistoryStoreService::stores(), static fn(array $s): bool => $s['kind'] === 'files'));
        $sum = HistoryStoreService::summarize(self::home($rule['user']), $files, $rule['days']);
        $db = HistoryArchiveOpencode2::summarize(self::home($rule['user']), $rule['days']);
        $sum['agents'][HistoryArchiveOpencode2::AGENT] = $db;
        foreach (['files', 'bytes', 'sessions'] as $k) $sum[$k] += $db[$k];
        $agents = [];
        foreach ($sum['agents'] as $id => $row) if ($row['files'] > 0) $agents[$id] = $row;
        $out = ['status' => 'ok', 'dry_run' => $dryRun, 'days' => $rule['days'], 'folder' => $rule['folder'],
            'sessions' => $sum['sessions'], 'files' => $sum['files'], 'bytes' => $sum['bytes'], 'agents' => $agents];
        $what = $sum['sessions'] . ($sum['sessions'] === 1 ? ' conversation' : ' conversations') . ' (' . BootSpaceService::human($sum['bytes']) . ')';
        if ($sum['files'] === 0) return $out + ['message' => "Nothing to do: no conversation is older than {$rule['days']} days."];
        if ($dryRun) return $out + ['message' => "A run would move $what to {$rule['folder']}. Nothing was changed."];
        $q = self::queue($rule);
        if (isset($q['error'])) return self::error('queue', (string)$q['error']);
        LogService::log("Archive rule: a run started ($by), {$sum['files']} files", LogService::LOG_INFO, 'ArchiveRuleService');
        return $out + ['message' => "$what will move to {$rule['folder']}. The Activity tray shows the progress.", 'job_id' => (string)($q['job_id'] ?? '')];
    }

    /** The supervisor calls this often. The clock starts one run in a night, or one in a week. @return ?array<string,mixed> null: not now */
    public static function tick(?int $now = null): ?array
    {
        $now = $now ?? time();
        $when = self::rule()['when'];
        if (!in_array($when, ['daily', 'weekly'], true)) return null;
        $hour = (int)date('G', $now);
        if ($hour < self::HOUR || $hour >= self::HOUR_END) return null;
        $last = (int)(json_decode((string)@file_get_contents(self::stamp()), true)['at'] ?? 0);
        // Half a day of slack: a run at 05:50 does not move the next one to a later night.
        if ($now - $last < ($when === 'daily' ? 86400 : 604800) - 43200) return null;
        if (!is_dir(dirname(self::stamp()))) @mkdir(dirname(self::stamp()), 0755, true);
        // The stamp first: a run that ends in an error does not start again each minute.
        if (!AtomicWriteService::writeJson(self::stamp(), ['at' => $now])) return null;
        $r = self::run(false, self::CLOCK);
        if ($r['status'] !== 'ok') {
            ActivityService::fail('archive_rule', $r['message'], null, ['type' => 'storage', 'label' => 'Archive old conversations']);
        }
        return $r;
    }

    /** @param array{when:string,days:int,folder:string,user:string} $rule @return array<string,mixed> */
    private static function queue(array $rule): array
    {
        if (self::$queueForTests !== null) return (self::$queueForTests)($rule['user'], $rule['days'], $rule['folder']);
        return AdminService::queueArchiveRule($rule['user'], $rule['days'], $rule['folder']);
    }

    private static function stamp(): string
    {
        return self::$stampForTests ?? SecretPaths::flashRoot() . '/state/archive-rule.json';
    }

    private static function home(string $user): string
    {
        return self::$homeForTests ?? UtilityService::getWorkDir($user) . '/home';
    }

    /** @return array{status:string,reason:string,message:string} */
    private static function error(string $reason, string $message): array
    {
        return ['status' => 'error', 'reason' => $reason, 'message' => $message];
    }
}
