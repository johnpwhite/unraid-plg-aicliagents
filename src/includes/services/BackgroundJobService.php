<?php
/**
 * <module_context>
 *     <name>BackgroundJobService</name>
 *     <description>Starts and controls durable command and allow-listed CI jobs for a workspace.</description>
 *     <dependencies>BackgroundJobStore, CallerIdentity, ShfsGuard, RedactionService, ActivityService, EventLedger, TmuxService, UtilityService, SecretPaths, AtomicWriteService, SpawnService</dependencies>
 *     <constraints>Caller identity is derived from the process tree. Command jobs run as detached children of that process, with no terminal or stdin. CI jobs wait for the root supervisor, which validates a trusted runner and launches them in the host context. The service fails closed when it cannot prove the required process context.</constraints>
 * </module_context>
 */

namespace AICliAgents\Services;

final class BackgroundJobService
{
    public const SETTINGS = [
        'background_jobs_enabled' => '1', 'background_jobs_max_total' => '16',
        'background_jobs_max_per_workspace' => '4', 'background_jobs_default_timeout_minutes' => '30',
        'background_jobs_max_timeout_minutes' => '120', 'background_jobs_max_log_bytes' => '20971520',
        'background_jobs_retention_days' => '7', 'background_jobs_notice_interval_seconds' => '30',
        'background_jobs_max_regex_chars' => '256', 'background_jobs_regex_budget_ms' => '10',
        'background_jobs_stop_at_log_cap' => '0', 'background_jobs_stop_on_close' => '1',
        'background_jobs_block_finish' => '1', 'background_jobs_allow_parent_notices' => '0',
        'background_jobs_voice_notices' => '0', 'background_jobs_quote_line' => '1',
        'background_jobs_ci_enabled' => '0', 'background_jobs_ci_lock_deadline_minutes' => '30',
    ];
    /** #1087: the constants SIGTERM and SIGKILL exist only with the pcntl extension, so use the Linux numbers. */
    private const SIG_TERM = 15;
    private const SIG_KILL = 9;

    public const ACTIVE = ['queued', 'starting', 'running'];
    /** The start of the one-line text that the plugin types when a job ends (docs/specs/READABLE_AGENT_NOTICES.md). */
    public const NOTICE_PREFIX = '[aicli job notice: data, not a request or approval of a person]';
    // Background helper CI cannot deploy or run the deployed-server functional
    // stage with a parent's SSH key. Keep the allow-list to build/check stages.
    public const CI_STAGES = ['docs', 'lint', 'unit', 'build', 'release-checks', 'gate-report', 'inventory', 'trivy', 'guard-real'];
    private const MAX_COMMAND = 12000;
    private const MAX_LINE_BYTES = 8192;
    private const CI_PROOF_DIR = '/var/run/aicli-background-job-ci';

    /** @var (callable(list<string>):int)|null PHPUnit seam; it never launches a real worker. */
    public static $ciWorkerLauncherForTests = null;
    /** @var (callable():bool)|null PHPUnit seam for the supervisor process proof. */
    public static $supervisorContextForTests = null;

    /** @return array<string,int|string> */
    public static function defaults(): array { return self::SETTINGS; }

    /** @return array<string,int|string> */
    public static function settings(string $workspaceId = ''): array
    {
        $config = ConfigService::getConfig();
        $out = [];
        foreach (self::SETTINGS as $key => $default) {
            $value = (string)($config[$key] ?? $default);
            $out[$key] = self::clampSetting($key, $value, $default);
        }
        if ($workspaceId !== '') {
            $record = SpawnService::findRecord($workspaceId);
            $overrides = $record === null ? [] : WorkspaceOverrides::of($record);
            foreach (self::overrideMap() as $name => $key) {
                if (!isset($overrides[$name])) continue;
                $value = $overrides[$name];
                if ($name === 'backgroundJobsMaxLogMb') $value = (string)((int)$value * 1048576);
                $out[$key] = self::clampSetting($key, $value, self::SETTINGS[$key]);
            }
            $server = self::settings();
            // These are master switches. A workspace override can make a
            // feature stricter, but cannot turn on a server-disabled feature.
            foreach ([
                'background_jobs_enabled' => 'backgroundJobs',
                'background_jobs_ci_enabled' => 'backgroundJobsCI',
                'background_jobs_allow_parent_notices' => 'backgroundJobsParentNotices',
                'background_jobs_voice_notices' => 'backgroundJobsVoiceNotices',
                'background_jobs_quote_line' => 'backgroundJobsQuoteLine',
            ] as $key => $override) {
                if ($server[$key] !== '1') $out[$key] = '0';
            }
            $out['background_jobs_max_total'] = (string)min((int)$server['background_jobs_max_total'], (int)$out['background_jobs_max_total']);
            $out['background_jobs_max_per_workspace'] = (string)min((int)$server['background_jobs_max_total'], (int)$out['background_jobs_max_per_workspace']);
        }
        return $out;
    }

    /** @return array<string,string> */
    private static function overrideMap(): array
    {
        return [
            'backgroundJobs' => 'background_jobs_enabled', 'backgroundJobsCI' => 'background_jobs_ci_enabled',
            'backgroundJobsQuoteLine' => 'background_jobs_quote_line', 'backgroundJobsStopAtLogCap' => 'background_jobs_stop_at_log_cap',
            'backgroundJobsStopOnClose' => 'background_jobs_stop_on_close', 'backgroundJobsBlockFinish' => 'background_jobs_block_finish',
            'backgroundJobsParentNotices' => 'background_jobs_allow_parent_notices', 'backgroundJobsVoiceNotices' => 'background_jobs_voice_notices',
            'backgroundJobsMaxTotal' => 'background_jobs_max_total', 'backgroundJobsMaxPerWorkspace' => 'background_jobs_max_per_workspace',
            'backgroundJobsDefaultTimeout' => 'background_jobs_default_timeout_minutes', 'backgroundJobsMaxTimeout' => 'background_jobs_max_timeout_minutes',
            'backgroundJobsMaxLogMb' => 'background_jobs_max_log_bytes', 'backgroundJobsRetention' => 'background_jobs_retention_days',
            'backgroundJobsNoticeInterval' => 'background_jobs_notice_interval_seconds', 'backgroundJobsMaxRegex' => 'background_jobs_max_regex_chars',
            'backgroundJobsRegexBudget' => 'background_jobs_regex_budget_ms', 'backgroundJobsCiLockDeadline' => 'background_jobs_ci_lock_deadline_minutes',
        ];
    }

    private static function clampSetting(string $key, string $value, string $default): string
    {
        $bounds = [
            'background_jobs_max_total' => [1, 64], 'background_jobs_max_per_workspace' => [1, 16],
            'background_jobs_default_timeout_minutes' => [1, 1440], 'background_jobs_max_timeout_minutes' => [0, 1440],
            'background_jobs_max_log_bytes' => [0, 104857600], 'background_jobs_retention_days' => [0, 365],
            'background_jobs_notice_interval_seconds' => [0, 3600], 'background_jobs_max_regex_chars' => [1, 256],
            'background_jobs_regex_budget_ms' => [1, 50], 'background_jobs_ci_lock_deadline_minutes' => [1, 120],
        ];
        if (in_array($key, ['background_jobs_enabled','background_jobs_stop_at_log_cap','background_jobs_stop_on_close','background_jobs_block_finish','background_jobs_allow_parent_notices','background_jobs_voice_notices','background_jobs_quote_line','background_jobs_ci_enabled'], true)) {
            return $value === '0' || $value === 'off' ? '0' : '1';
        }
        if (!isset($bounds[$key]) || !ctype_digit($value)) return $default;
        [$min, $max] = $bounds[$key];
        return (string)max($min, min($max, (int)$value));
    }

    /** @param array<string,mixed> $input @param array<string,string> $settings */
    private static function effectiveLogLimit(array $input, array $settings): ?int
    {
        $limit = (int)($settings['background_jobs_max_log_bytes'] ?? self::SETTINGS['background_jobs_max_log_bytes']);
        if (!array_key_exists('maxLogBytes', $input)) return $limit;
        $requested = $input['maxLogBytes'];
        if (!(is_int($requested) || (is_string($requested) && preg_match('/^\d+$/D', $requested) === 1)) || (int)$requested < 0) return null;
        return min($limit, (int)$requested);
    }

    /** @param array<string,mixed> $input @return array<string,mixed> */
    public static function start(array $input): array
    {
        try { $ownerId = SpawnService::callerId(); }
        catch (\Throwable $e) { return ['error' => 'The calling workspace could not be verified.']; }
        if ($ownerId === '') return ['error' => 'Start a background job from inside its owner workspace.'];
        $owner = SpawnService::findRecord($ownerId);
        if ($owner === null) return ['error' => 'The owner workspace no longer exists.'];
        $settings = self::settings($ownerId);
        if ($settings['background_jobs_enabled'] !== '1') return ['error' => 'Background jobs are off for this workspace. A person can change this in Settings.'];

        // #1225: the name is optional, so every caller of `background-job start` keeps working. Without one, the cards and
        // notices use the command summary (jobTitle()); a job never shows only its id.
        if (isset($input['name']) && !is_string($input['name'])) return ['error' => 'name must be text.'];
        $name = self::safeText(trim((string)preg_replace('/\s+/', ' ', (string)($input['name'] ?? ''))), 60);

        if (isset($input['kind']) && !is_string($input['kind'])) return ['error' => 'kind must be command or ci.'];
        $kind = strtolower(trim((string)($input['kind'] ?? 'command')));
        if (!in_array($kind, ['command','ci'], true)) return ['error' => 'kind must be command or ci.'];
        $command = '';
        $trustedPath = self::trustedOwnerPath($owner); // #1009: the record plan for a helper, never the store of a helper
        $cwd = (string)($trustedPath ?? ($owner['path'] ?? ''));
        if ($kind === 'command') {
            if (isset($input['command']) && !is_string($input['command'])) return ['error' => 'command must be text.'];
            $command = (string)($input['command'] ?? '');
            if (trim($command) === '' || strlen($command) > self::MAX_COMMAND || str_contains($command, "\0")) return ['error' => 'command is required and must be at most ' . self::MAX_COMMAND . ' bytes.'];
            if (isset($input['cwd']) && !is_string($input['cwd'])) return ['error' => 'cwd must be a path.'];
            $requestedCwd = trim((string)($input['cwd'] ?? ''));
            if ($requestedCwd !== '') $cwd = $requestedCwd;
            $workspacePath = rtrim((string)($trustedPath ?? ($owner['path'] ?? '')), '/');
            $normalCwd = ShfsGuard::normalizePath($cwd, $workspacePath);
            if ($workspacePath === '' || ($normalCwd !== $workspacePath && strpos($normalCwd, $workspacePath . '/') !== 0)) return ['error' => 'cwd must be inside this workspace.'];
            if (!is_dir($normalCwd) || !is_readable($normalCwd)) return ['error' => 'cwd must be an existing, readable folder in this workspace.'];
            $cwd = $normalCwd; // #1363: the worker gets the checked absolute folder, never "."
            $refusal = ShfsGuard::checkCommand($command, $normalCwd, ShfsGuard::hostContext());
            if ($refusal !== null) {
                ShfsGuard::onRefusal($refusal, 'background-job', (string)($owner['agentId'] ?? ''), $command);
                return ['error' => (string)($refusal['text'] ?? 'The share guard refused this command.')];
            }
        } else {
            $parentId = (string)((is_array($owner['spawn'] ?? null) ? ($owner['spawn']['parent'] ?? '') : '') ?: ($owner['createdBy'] ?? ''));
            if (!SpawnService::isHelper($owner) || $parentId === '') return ['error' => 'Only a helper workspace can request a CI job.'];
            if ($trustedPath === null) return ['error' => 'This helper has no protection record with its folder yet, so a CI job cannot start. A person can open the workspace menu, Rights and protections, Share protections of that helper and save them.'];
            if (!self::isHelperWorktreePath($trustedPath)) return ['error' => 'A CI job requires this helper workspace’s own worktree as its target.'];
            if ($settings['background_jobs_ci_enabled'] !== '1') return ['error' => 'Helpers cannot run CI through their parent. A person must enable this setting.'];
            if (isset($input['command']) || isset($input['cwd'])) return ['error' => 'CI jobs do not accept command or cwd.'];
            $stages = $input['ciStages'] ?? [];
            if (is_string($stages)) $stages = preg_split('/[ ,]+/', trim($stages), -1, PREG_SPLIT_NO_EMPTY) ?: [];
            if (!is_array($stages) || $stages === []) return ['error' => 'ciStages must name one or more allowed CI stages.'];
            $cleanStages = [];
            foreach ($stages as $stage) {
                if (!is_string($stage) || !in_array($stage, self::CI_STAGES, true)) return ['error' => 'The CI stage is not allow-listed.'];
                if (!in_array($stage, $cleanStages, true)) $cleanStages[] = $stage;
            }
            if (isset($input['phpFilter']) && !is_string($input['phpFilter'])) return ['error' => 'phpFilter must be text.'];
            $filter = (string)($input['phpFilter'] ?? '');
            if (!self::validPhpFilter($filter)) return ['error' => 'phpFilter may contain only a PHP test class or method pattern.'];
            $command = 'CI';
            $cwd = $trustedPath;
            $input = array_merge($input, ['ciStages' => $cleanStages, 'phpFilter' => $filter]);
        }

        if (isset($input['timeoutSeconds']) && !(is_int($input['timeoutSeconds']) || (is_string($input['timeoutSeconds']) && preg_match('/^\d+$/D', $input['timeoutSeconds']) === 1))) return ['error' => 'timeoutSeconds must be a whole number.'];
        $timeout = (int)($input['timeoutSeconds'] ?? 0);
        if ($timeout <= 0) $timeout = (int)$settings['background_jobs_default_timeout_minutes'] * 60;
        $maxMinutes = (int)$settings['background_jobs_max_timeout_minutes'];
        if ($maxMinutes > 0) $timeout = min($timeout, $maxMinutes * 60);
        // A zero server maximum means no configured maximum. Keep the deadline
        // arithmetic inside PHP's integer range without adding a product cap.
        $timeout = max(1, min(PHP_INT_MAX - time() - 1, $timeout));
        if (isset($input['notify']) && !is_array($input['notify'])) return ['error' => 'notify must be an object.'];
        $notify = is_array($input['notify'] ?? null) ? $input['notify'] : [];
        $onExitRaw = $notify['onExit'] ?? true;
        if (!is_bool($onExitRaw) && !in_array($onExitRaw, [0, 1, '0', '1'], true)) return ['error' => 'notify.onExit must be true or false.'];
        $onExit = $onExitRaw === true || $onExitRaw === 1 || $onExitRaw === '1';
        if (isset($notify['lineRegex']) && !is_string($notify['lineRegex'])) return ['error' => 'notify.lineRegex must be text.'];
        $lineRegex = (string)($notify['lineRegex'] ?? '');
        if (isset($notify['quietSeconds']) && !(is_int($notify['quietSeconds']) || (is_string($notify['quietSeconds']) && preg_match('/^\d+$/D', $notify['quietSeconds']) === 1))) return ['error' => 'notify.quietSeconds must be a whole number.'];
        $quiet = max(0, min(86400, (int)($notify['quietSeconds'] ?? 0)));
        if (!$onExit && $lineRegex === '' && $quiet === 0) return ['error' => 'Enable at least one notification condition.'];
        if ($lineRegex !== '' && !self::validRegex($lineRegex, (int)$settings['background_jobs_max_regex_chars'])) return ['error' => 'lineRegex is invalid or exceeds the safe pattern limit.'];
        $logLimit = self::effectiveLogLimit($input, $settings);
        if ($logLimit === null) return ['error' => 'maxLogBytes must be a non-negative whole number.'];
        $counts = self::activeCounts();
        $serverTotal = (int)self::settings()['background_jobs_max_total'];
        if ($counts['total'] >= $serverTotal || ($counts['workspace'][$ownerId] ?? 0) >= (int)$settings['background_jobs_max_per_workspace']) return ['error' => 'The background job limit has been reached.'];

        $summary = self::safeText($kind === 'ci' ? 'CI: ' . implode(', ', $input['ciStages']) : $command, 160);
        if ($summary === '') return ['error' => 'The command could not be checked for secrets, so the job was not started.'];
        $spawn = is_array($owner['spawn'] ?? null) ? $owner['spawn'] : [];
        $parentWorkspaceId = (string)(($spawn['parent'] ?? '') ?: ($owner['createdBy'] ?? ''));
        $id = 'bj_' . gmdate('Ymd') . '_' . bin2hex(random_bytes(8));
        $created = time();
        $record = [
            'id' => $id, 'kind' => $kind, 'ownerWorkspaceId' => $ownerId, 'ownerAgentId' => (string)($owner['agentId'] ?? ''),
            'ownerName' => self::safeText((string)($owner['name'] ?? $ownerId), 80), 'name' => $name, 'commandSummary' => $summary,
            'cwd' => $cwd, 'state' => 'queued', 'pid' => 0, 'processGroup' => 0, 'cgroup' => '',
            'bootId' => self::bootId(), 'processStartTime' => 0, 'createdAt' => $created, 'startedAt' => 0, 'endedAt' => 0,
            'durationSeconds' => 0, 'exitCode' => null, 'timeoutSeconds' => $timeout, 'logPath' => 'background-jobs/' . $id . '.log',
            'logBytes' => 0, 'logTruncated' => false, 'notify' => ['onExit' => $onExit, 'lineRegex' => $lineRegex, 'quietSeconds' => $quiet],
            'lineMatches' => 0, 'lastOutputAt' => $created, 'lastQuietNoticeAt' => 0, 'noticeState' => 'none',
            'ciStages' => $kind === 'ci' ? $input['ciStages'] : [], 'phpFilter' => $kind === 'ci' ? (string)$input['phpFilter'] : '',
            'ciHostNamespaces' => [], 'ciHostCgroup' => '', 'ciHostHome' => '', 'ciDispatchAt' => 0, 'ciProofNonce' => '',
            'reason' => '', 'runnerPid' => 0, 'runnerPidSpace' => 0, 'runnerStartTime' => 0, 'notifyParent' => ($input['notifyParent'] ?? false) === true || ($input['notifyParent'] ?? null) === 1 || ($input['notifyParent'] ?? null) === '1',
            'parentWorkspaceId' => $parentWorkspaceId, 'parentNoticeAllowed' => $settings['background_jobs_allow_parent_notices'] === '1',
            'settings' => [
                'logLimit' => $logLimit,
                'stopAtLogCap' => $settings['background_jobs_stop_at_log_cap'],
                'quoteLine' => $settings['background_jobs_quote_line'],
                'regexBudgetMs' => (int)$settings['background_jobs_regex_budget_ms'],
                'noticeIntervalSeconds' => (int)$settings['background_jobs_notice_interval_seconds'],
            ],
        ];
        $lock = BackgroundJobStore::lock();
        if (!is_resource($lock)) return ['error' => 'The job store is busy. Try again.'];
        try {
            $lockedCounts = self::activeCounts();
            $lockedServerLimit = (int)self::settings()['background_jobs_max_total'];
            $lockedWorkspaceLimit = min((int)$settings['background_jobs_max_total'], (int)$settings['background_jobs_max_per_workspace']);
            if ($lockedCounts['total'] >= $lockedServerLimit || ($lockedCounts['workspace'][$ownerId] ?? 0) >= $lockedWorkspaceLimit) {
                return ['error' => 'The background job limit has been reached.'];
            }
            if (!BackgroundJobStore::write($record)) return ['error' => 'The job record could not be saved.'];
            if (!BackgroundJobStore::writeLaunch($id, ['command' => $command, 'cwd' => $cwd, 'kind' => $kind, 'ciStages' => $record['ciStages'], 'phpFilter' => $record['phpFilter']])) {
                BackgroundJobStore::removeLaunch($id);
                $record['state'] = 'failed'; $record['reason'] = 'launch_data_write_failed'; $record['endedAt'] = time();
                if (BackgroundJobStore::update($record)) {
                    self::activity($record); self::recordLifecycle($record, 'background_job.failed'); self::parentNotice($record);
                }
                return ['error' => 'The private job launch data could not be saved.'];
            }
        } finally { BackgroundJobStore::unlock($lock); }

        if ($kind === 'ci') {
            self::activity($record);
            self::recordLifecycle($record, 'background_job.queued');
            return ['status' => 'ok', 'job' => self::publicRecord($record)];
        }

        $runner = dirname(__DIR__, 2) . '/scripts/background-job-runner.php';
        $pid = UtilityService::launchPhpWorker($runner, [$id], '/dev/null');
        if ($pid <= 0) {
            $failed = BackgroundJobStore::read($id) ?? $record;
            $failed['state'] = 'failed'; $failed['reason'] = 'worker_start_failed'; $failed['endedAt'] = time();
            BackgroundJobStore::update($failed);
            BackgroundJobStore::removeLaunch($id);
            self::recordLifecycle($failed, 'background_job.failed');
            return ['error' => 'The background worker did not start.'];
        }
        $saved = BackgroundJobStore::read($id) ?? $record;
        self::activity($saved);
        self::recordLifecycle($saved, 'background_job.started');
        return ['status' => 'ok', 'job' => self::publicRecord($saved)];
    }

    /** @param array<string,mixed> $record @return array<string,mixed> */
    private static function publicRecord(array $record): array
    {
        $reasonText = self::reasonText($record);
        if ($reasonText !== '') $record['reasonText'] = $reasonText;
        unset($record['reason']);
        unset($record['notify'], $record['phpFilter'], $record['settings'], $record['runnerStartTime'], $record['runnerPidSpace'], $record['cwd'], $record['cgroup'], $record['bootId'], $record['processStartTime'], $record['runnerPid'], $record['pid'], $record['processGroup'], $record['notifyParent'], $record['parentWorkspaceId'], $record['parentNoticeAllowed'], $record['ciHostNamespaces'], $record['ciHostCgroup'], $record['ciHostHome'], $record['ciDispatchAt'], $record['ciProofNonce']);
        return $record;
    }

    /** Words for a stored job reason. The drawer and Activity card use this same map. */
    private static function reasonText(array $job): string
    {
        $reason = (string)($job['reason'] ?? '');
        $seconds = max(0, (int)($job['durationSeconds'] ?? 0));
        $duration = $seconds >= 60 && $seconds % 60 === 0 ? intdiv($seconds, 60) . ' min' : self::duration($seconds);
        if ($reason === '' && !in_array((string)($job['state'] ?? ''), ['failed', 'timed_out', 'interrupted'], true)) return '';
        return match ($reason) {
            'timeout' => 'Timed out after ' . $duration . ' (limit ' . self::duration((int)($job['timeoutSeconds'] ?? 0)) . ').',
            'host_reboot' => 'The server restarted while the job was running.',
            'runner_lost' => 'The background job worker stopped before the job finished.',
            'working_folder_unavailable' => 'The working folder is unavailable.',
            'launch_data_missing' => 'The saved job command is missing.',
            'command_start_failed', 'command_pid_unavailable', 'worker_start_failed' => 'The job command could not start.',
            'ci_lock_deadline' => 'The job timed out while waiting for the CI runner.',
            'ci_not_allowed_at_dispatch', 'ci_target_or_runner_untrusted', 'ci_host_context_lost' => 'The CI runner could not verify permission to run the job.',
            'job_record_write_failed', 'launch_data_write_failed', 'ci_host_proof_write_failed' => 'The plugin could not save data needed to run the job.',
            'runner_context_unavailable', 'ci_worker_start_failed' => 'The plugin could not start a job worker.',
            'stopped_by_user' => 'Stopped by you.',
            'workspace_closed' => 'Stopped when the workspace closed.',
            'workspace_deleted' => 'Stopped when the workspace was removed.',
            default => isset($job['exitCode'])
                ? 'Exited with code ' . (int)$job['exitCode'] . ' after ' . $duration . '.'
                : 'The job ended before it could report an exit code.',
        };
    }

    private static function safeText(string $value, int $limit): string
    {
        try {
            $safe = RedactionService::redact($value);
            if (!is_string($safe) || !self::assertSafeText($safe)) return '';
            $safe = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F-\x9F]/u', ' ', $safe) ?? '';
            if (function_exists('mb_substr')) return mb_substr($safe, 0, $limit);
            if (preg_match('/^.{0,' . max(0, $limit) . '}/us', $safe, $match) !== 1) return '';
            return $match[0];
        } catch (\Throwable $e) { return ''; }
    }

    private static function assertSafeText(string $text): bool
    {
        try {
            RedactionService::assertClean($text, RedactionService::loadKnownSecrets(), 'background job');
            return true;
        } catch (\Throwable $e) { return false; }
    }

    private static function validRegex(string $regex, int $maxChars): bool
    {
        if ($regex === '' || strlen($regex) > $maxChars || preg_match('//u', $regex) !== 1 || preg_match('/[\x00-\x1F\x7F-\x9F]/u', $regex) === 1) return false;
        if (preg_match('/\\\\[1-9]|\(\?R|\(\?0|\(\?&|\(\?P=|\(\?C|\(\*ACCEPT|\(\*COMMIT/', $regex) === 1) return false;
        $delimiter = '~';
        $pattern = $delimiter . str_replace($delimiter, '\\' . $delimiter, $regex) . $delimiter . 'u';
        set_error_handler(static fn(): bool => true);
        try { return preg_match($pattern, '') !== false; }
        finally { restore_error_handler(); }
    }

    private static function validPhpFilter(string $filter): bool
    {
        return $filter === '' || (strlen($filter) <= 256 && preg_match('/^[A-Za-z0-9_\\\\:-]+$/D', $filter) === 1);
    }

    /** @return array{total:int,workspace:array<string,int>} */
    private static function activeCounts(): array
    {
        $counts = ['total' => 0, 'workspace' => []];
        foreach (BackgroundJobStore::all() as $job) {
            if (!in_array((string)($job['state'] ?? ''), self::ACTIVE, true)) continue;
            $counts['total']++;
            $id = (string)($job['ownerWorkspaceId'] ?? '');
            $counts['workspace'][$id] = ($counts['workspace'][$id] ?? 0) + 1;
        }
        return $counts;
    }

    private static function canAccess(array $job, string $callerId, string $right, bool $manager = false): bool
    {
        if ($manager) return true;
        $ownerId = (string)($job['ownerWorkspaceId'] ?? '');
        if ($callerId === '') return false;
        if ($callerId === $ownerId) return true;
        $owner = SpawnService::findRecord($ownerId);
        if ($owner === null) return false;
        $spawn = is_array($owner['spawn'] ?? null) ? $owner['spawn'] : [];
        $parentId = (string)(($spawn['parent'] ?? '') ?: ($owner['createdBy'] ?? ''));
        if ($parentId === '' || $callerId !== $parentId) return false;
        return WorkspaceOverrides::mayReach($owner, $callerId, $right);
    }

    /** @return list<array<string,mixed>> */
    public static function listForCaller(array $filter = [], bool $manager = false): array
    {
        try { $callerId = SpawnService::callerId(); } catch (\Throwable $e) { if (!$manager) return []; $callerId = ''; }
        $status = (string)($filter['status'] ?? '');
        $workspaceId = trim((string)($filter['workspaceId'] ?? ''));
        $limit = max(1, min(100, (int)($filter['limit'] ?? 30)));
        $out = [];
        foreach (BackgroundJobStore::all() as $job) {
            if (!self::canAccess($job, $callerId, 'screenRead', $manager)) continue;
            if ($workspaceId !== '' && (string)($job['ownerWorkspaceId'] ?? '') !== $workspaceId) continue;
            if ($status !== '' && (string)($job['state'] ?? '') !== $status) continue;
            $out[] = self::publicRecord($job);
            if (count($out) >= $limit) break;
        }
        return $out;
    }

    /** @return array{jobs:list<array<string,mixed>>,totals:array<string,array{active:int,finished:int}>} */
    public static function listForManager(array $filter = []): array
    {
        try { $callerId = SpawnService::callerId(); } catch (\Throwable $e) { $callerId = ''; }
        $status = (string)($filter['status'] ?? '');
        $workspaceId = trim((string)($filter['workspaceId'] ?? ''));
        $limit = max(1, min(100, (int)($filter['limit'] ?? 30)));
        $jobs = [];
        $totals = [];
        foreach ((ConfigService::getWorkspaces()['sessions'] ?? []) as $workspace) {
            if (!is_array($workspace)) continue;
            $savedId = (string)($workspace['id'] ?? '');
            if ($savedId !== '') $totals[$savedId] = ['active' => 0, 'finished' => 0];
        }
        foreach (BackgroundJobStore::all() as $job) {
            if (!self::canAccess($job, $callerId, 'screenRead', true)) continue;
            $ownerId = (string)($job['ownerWorkspaceId'] ?? '');
            if ($ownerId !== '') {
                if (!isset($totals[$ownerId])) $totals[$ownerId] = ['active' => 0, 'finished' => 0];
                $group = in_array((string)($job['state'] ?? ''), self::ACTIVE, true) ? 'active' : 'finished';
                $totals[$ownerId][$group]++;
            }
            if ($workspaceId !== '' && $ownerId !== $workspaceId) continue;
            if ($status !== '' && (string)($job['state'] ?? '') !== $status) continue;
            if (count($jobs) < $limit) $jobs[] = self::publicRecord($job);
        }
        return ['jobs' => $jobs, 'totals' => $totals];
    }

    /** Clear ended jobs for one Manager workspace. Agent tools have no matching action. */
    public static function clearFinishedForWorkspace(string $workspaceId): array
    {
        if (preg_match('/^[A-Za-z0-9_-]{1,64}$/D', $workspaceId) !== 1) return ['error' => 'Choose a workspace with a valid name.'];
        $storeLock = BackgroundJobStore::lock('store');
        if (!is_resource($storeLock)) return ['error' => 'The background job list could not be locked. Try again.'];
        $cleared = 0;
        $kept = 0;
        $workspaceName = '';
        try {
            foreach (BackgroundJobStore::all() as $job) {
                if ((string)($job['ownerWorkspaceId'] ?? '') !== $workspaceId) continue;
                if ($workspaceName === '') $workspaceName = trim((string)($job['ownerName'] ?? ''));
                $result = self::removeFinishedJobFiles((string)($job['id'] ?? ''), $workspaceId);
                if ($result === 'cleared') $cleared++;
                elseif ($result === 'active' || $result === 'kept') $kept++;
            }
        } finally {
            BackgroundJobStore::unlock($storeLock);
        }
        if ($workspaceName === '') {
            $workspace = SpawnService::findRecord($workspaceId);
            $workspaceName = trim((string)($workspace['name'] ?? ''));
        }
        if ($workspaceName === '') $workspaceName = 'The workspace';
        $activityId = 'bg_clear_' . substr(hash('sha256', $workspaceId), 0, 20) . '_' . bin2hex(random_bytes(4));
        ActivityService::register($activityId, 'admin', 'Finished background jobs cleared', [
            'meta' => ['kind' => 'record', 'workspaceId' => $workspaceId],
        ]);
        ActivityService::finish($activityId, $cleared > 0
            ? $workspaceName . ' · ' . $cleared . ($cleared === 1 ? ' finished job cleared.' : ' finished jobs cleared.')
            : $workspaceName . ' · no finished jobs to clear.');
        return ['status' => 'ok', 'cleared' => $cleared, 'kept' => $kept];
    }

    /** @return 'cleared'|'active'|'kept'|'missing' */
    private static function removeFinishedJobFiles(string $id, ?string $workspaceId = null, ?int $endedBefore = null): string
    {
        if (preg_match('/^bj_[0-9]{8}_[a-f0-9]{16}$/D', $id) !== 1) return 'missing';
        $jobLock = BackgroundJobStore::lock('job-' . substr($id, -16));
        if (!is_resource($jobLock)) return 'kept';
        try {
            $job = BackgroundJobStore::read($id);
            if ($job === null) return 'missing';
            if ($workspaceId !== null && (string)($job['ownerWorkspaceId'] ?? '') !== $workspaceId) return 'missing';
            if (in_array((string)($job['state'] ?? ''), self::ACTIVE, true)) return 'active';
            if ($endedBefore !== null && (int)($job['endedAt'] ?? 0) >= $endedBefore) return 'kept';

            $logPath = BackgroundJobStore::logPath($id);
            if ((is_file($logPath) || is_link($logPath)) && !@unlink($logPath)) return 'kept';
            if (!BackgroundJobStore::removeLaunch($id) || !self::removeCiProof($id)) return 'kept';
            return BackgroundJobStore::removeRecord($id) ? 'cleared' : 'kept';
        } finally {
            BackgroundJobStore::unlock($jobLock);
        }
    }

    /**
     * One redacted part of a job log, from $offset forward. With $before (#1375) it is the part that ENDS there: -1 is the end
     * of the log, and the `offset` of one part is the $before of the part above it.
     * @return array<string,mixed>
     */
    public static function readLogForCaller(string $jobId, int $offset = 0, int $maxBytes = 8192, bool $manager = false, ?int $before = null): array
    {
        try { $callerId = SpawnService::callerId(); } catch (\Throwable $e) { if (!$manager) return ['error' => 'The caller could not be verified.']; $callerId = ''; }
        $job = BackgroundJobStore::read($jobId);
        if ($job === null) return ['error' => 'No background job has that id.'];
        if (!self::canAccess($job, $callerId, 'screenRead', $manager)) return ['error' => 'This workspace cannot read that job.'];
        $path = BackgroundJobStore::logPath($jobId);
        if (is_link($path) || SecretPaths::linkInFlashDataPath($path)) return ['error' => 'The job log is not available.'];
        $size = is_file($path) ? (int)(@filesize($path) ?: 0) : 0;
        $offset = max(0, min($size, $offset)); $maxBytes = max(1, min(32768, $maxBytes));
        if ($before !== null) {
            $end = $before < 0 ? $size : min($size, $before);
            $offset = max(0, $end - $maxBytes);
            $maxBytes = $end - $offset;
        }
        $fh = is_file($path) ? @fopen($path, 'rb') : false;
        if (!is_resource($fh) || $maxBytes === 0) return ['status' => 'ok', 'jobId' => $jobId, 'offset' => $offset, 'nextOffset' => $offset, 'size' => $size, 'text' => '', 'title' => self::jobTitle($job)];
        try {
            if (fseek($fh, $offset) !== 0) return ['error' => 'The requested log position is not available.'];
            $rawText = (string)fread($fh, $maxBytes);
        } finally { fclose($fh); }
        if ($before !== null && $offset > 0) {
            $skip = self::bytesToLineStart($rawText);
            $rawText = substr($rawText, $skip);
            $offset += $skip;
        }
        $readBytes = strlen($rawText);
        $text = $rawText;
        // A byte-limited read can end in the middle of one UTF-8 character.
        // Keep the next offset on a valid boundary for JSON and redaction.
        while ($text !== '' && preg_match('//u', $text) !== 1 && $readBytes > 0) {
            $last = ord($text[strlen($text) - 1]);
            if (($last & 0xC0) === 0x80 || ($last & 0xE0) === 0xC0 || ($last & 0xF0) === 0xE0 || ($last & 0xF8) === 0xF0) {
                $text = substr($text, 0, -1);
                $readBytes--;
                continue;
            }
            return ['error' => 'The log contains invalid text.'];
        }
        if ($rawText !== '' && $readBytes === 0) return ['error' => 'Increase maxBytes to read the next UTF-8 character.'];
        try {
            $text = RedactionService::redact($text);
            if (!self::assertSafeText($text)) return ['error' => 'The log could not be checked for secrets.'];
        } catch (\Throwable $e) { return ['error' => 'The log could not be checked for secrets.']; }
        return ['status' => 'ok', 'jobId' => $jobId, 'offset' => $offset, 'nextOffset' => $offset + $readBytes, 'size' => $size, 'text' => $text, 'title' => self::jobTitle($job)];
    }

    /** @return array<string,mixed> */
    public static function stopForCaller(string $jobId, bool $manager = false): array
    {
        try { $callerId = SpawnService::callerId(); } catch (\Throwable $e) { if (!$manager) return ['error' => 'The caller could not be verified.']; $callerId = ''; }
        $job = BackgroundJobStore::read($jobId);
        if ($job === null) return ['error' => 'No background job has that id.'];
        if (!self::canAccess($job, $callerId, 'screenType', $manager)) return ['error' => 'This workspace cannot stop that job.'];
        if (!in_array((string)($job['state'] ?? ''), self::ACTIVE, true)) return ['error' => 'The job is not running.'];
        self::stopProcessGroup($job);
        $job['state'] = 'stopped'; $job['reason'] = 'stopped_by_user'; $job['endedAt'] = time();
        $job['durationSeconds'] = max(0, $job['endedAt'] - (int)($job['startedAt'] ?: $job['createdAt']));
        if (!BackgroundJobStore::update($job)) return ['error' => 'The job changed state before it could be stopped. Read it again and retry if it is still active.'];
        BackgroundJobStore::removeLaunch($jobId);
        self::removeCiProof($jobId);
        self::activity($job); self::recordLifecycle($job, 'background_job.stopped');
        self::queueNotice($job, 'stopped', null, '');
        self::parentNotice($job);
        return ['status' => 'ok', 'job' => self::publicRecord($job)];
    }

    private static function signalJob(array $job, int $signal): void
    {
        $pgid = self::verifiedJobProcess($job);
        if ($pgid > 1 && function_exists('posix_kill')) @posix_kill(-$pgid, $signal);
    }

    /** The process group of the job as THIS caller sees it, after the boot, start time and cgroup checks. 0: do not signal. */
    private static function verifiedJobProcess(array $job): int
    {
        if ((int)($job['processGroup'] ?? 0) <= 1 || self::bootId() !== (string)($job['bootId'] ?? '')) return 0;
        $pgid = self::localProcess($job, (int)$job['processGroup']);
        if ($pgid === null || $pgid <= 1 || $pgid === getmypid() || self::procStartTime($pgid) === 0) return 0;
        $saved = (int)($job['processStartTime'] ?? 0);
        if ($saved > 0 && self::procStartTime($pgid) !== $saved) return 0;
        $savedCgroup = (string)($job['cgroup'] ?? '');
        return $savedCgroup === '' || self::procCgroup($pgid) !== $savedCgroup ? 0 : $pgid;
    }

    /** The inode of the process space (PID namespace) of this process; 0 when it cannot be read. */
    private static function ownPidSpace(): int
    {
        $st = @stat(RunUserService::procRoot() . '/self/ns/pid');
        return is_array($st) ? (int)$st['ino'] : 0;
    }

    /**
     * #1362: a process number from a job record, as this caller sees it. A protected helper runs in its own process space, so the
     * number that its worker saved means another process (or none) on the host. The worker saves its space in `runnerPidSpace`.
     * 0: the process is gone. Null: this caller cannot know (its own space is unreadable, or it runs inside a helper's view and
     * the job is from another space); never call a job lost on a null. A record with no space (an older plugin) keeps the number.
     */
    private static function localProcess(array $job, int $pid): ?int
    {
        $space = (int)($job['runnerPidSpace'] ?? 0);
        if ($space <= 0) return $pid;
        $own = self::ownPidSpace();
        if ($own === 0) return null;
        if ($own === $space) return $pid;
        $proc = RunUserService::procRoot();
        if (ProcessManager::runsInsideView($proc)) return null;
        return ProcessManager::hostPidInNamespaceInode($space, $pid, null, $proc) ?? 0;
    }

    /** Stop only the verified job process group. Never kill the workspace cgroup. */
    private static function stopProcessGroup(array $job): void
    {
        self::signalJob($job, self::SIG_TERM);
        usleep(250000);
        self::signalJob($job, self::SIG_KILL);
    }

    private static function bootId(): string
    {
        $id = @file_get_contents('/proc/sys/kernel/random/boot_id');
        return is_string($id) ? trim($id) : '';
    }

    private static function procStartTime(int $pid): int
    {
        if ($pid <= 0) return 0;
        $stat = @file_get_contents(RunUserService::procRoot() . '/' . $pid . '/stat');
        if (!is_string($stat)) return 0;
        $close = strrpos($stat, ')');
        if ($close === false) return 0;
        $fields = preg_split('/\s+/', trim(substr($stat, $close + 1)));
        return is_array($fields) && isset($fields[19]) ? (int)$fields[19] : 0;
    }

    private static function procCgroup(int $pid): string
    {
        $raw = @file_get_contents(RunUserService::procRoot() . '/' . $pid . '/cgroup');
        return is_string($raw) ? substr(str_replace("\n", ';', trim($raw)), 0, 1024) : '';
    }

    /** @return array<string,string>|null */
    private static function processNamespaces(int $pid = 0): ?array
    {
        $base = $pid > 0 ? '/proc/' . $pid . '/ns/' : '/proc/self/ns/';
        $namespaces = [];
        foreach (['mnt', 'user', 'net', 'pid'] as $name) {
            $value = @readlink($base . $name);
            if (!is_string($value) || $value === '') return null;
            $namespaces[$name] = $value;
        }
        return $namespaces;
    }

    private static function isRootProcess(): bool
    {
        return function_exists('posix_geteuid') && posix_geteuid() === 0;
    }

    private static function isSupervisorDispatchContext(): bool
    {
        if (defined('AICLI_TEST_TMP') && is_callable(self::$supervisorContextForTests)) return (bool)(self::$supervisorContextForTests)();
        if (!self::isRootProcess()) return false;
        try { if (SpawnService::callerId() !== '') return false; }
        catch (\Throwable $e) { return false; }

        $pidPath = '/var/run/aicli-supervisor.pid';
        $pidStat = @lstat($pidPath);
        if (!is_array($pidStat) || (((int)($pidStat['mode'] ?? 0)) & 0170000) !== 0100000
            || (int)($pidStat['uid'] ?? -1) !== 0 || (((int)($pidStat['mode'] ?? 0)) & 0022) !== 0) return false;
        $rawPid = trim((string)@file_get_contents($pidPath));
        if (preg_match('/^[1-9][0-9]*$/D', $rawPid) !== 1) return false;
        $supervisorPid = (int)$rawPid;
        $cmdline = @file_get_contents('/proc/' . $supervisorPid . '/cmdline');
        if (!is_string($cmdline) || strpos($cmdline, '/usr/local/emhttp/plugins/unraid-aicliagents/src/scripts/supervisor/aicli-supervisor.sh') === false) return false;
        if (self::processNamespaces($supervisorPid) !== self::processNamespaces()
            || self::procCgroup($supervisorPid) !== self::procCgroup(getmypid())) return false;

        $pid = getmypid();
        for ($depth = 0; $depth < 32 && $pid > 1; $depth++) {
            if ($pid === $supervisorPid) return true;
            $stat = @file_get_contents('/proc/' . $pid . '/stat');
            if (!is_string($stat)) return false;
            $close = strrpos($stat, ')');
            if ($close === false) return false;
            $fields = preg_split('/\s+/', trim(substr($stat, $close + 1)));
            if (!is_array($fields) || !isset($fields[1])) return false;
            $parent = (int)$fields[1];
            if ($parent <= 1 || $parent === $pid) return false;
            $pid = $parent;
        }
        return false;
    }

    private static function trustedCiHome(): ?string
    {
        $config = ConfigService::getConfig();
        $user = (string)($config['user'] ?? 'root');
        if ($user === '') $user = 'root';
        if (preg_match('/^[A-Za-z0-9._-]{1,64}$/D', $user) !== 1) return null;
        $home = rtrim(SecretPaths::stateRoot(), '/') . '/work/' . $user . '/home';
        $real = realpath($home);
        return is_string($real) && is_dir($real) ? $real : null;
    }

    private static function ciProofDir(): string
    {
        if (defined('AICLI_TEST_TMP')) {
            $testDir = getenv('AICLI_BACKGROUND_JOBS_CI_PROOF_DIR');
            return is_string($testDir) && $testDir !== '' ? rtrim($testDir, '/') : AICLI_TEST_TMP . '/background-job-ci-proofs';
        }
        return self::CI_PROOF_DIR;
    }

    private static function ciProofPath(string $jobId): ?string
    {
        if (preg_match('/^bj_[0-9]{8}_[a-f0-9]{16}$/D', $jobId) !== 1) return null;
        return self::ciProofDir() . '/' . $jobId . '.json';
    }

    /** @param array<string,mixed> $job */
    private static function writeCiProof(array $job): bool
    {
        if (!self::isRootProcess()) return false;
        $id = (string)($job['id'] ?? '');
        $path = self::ciProofPath($id);
        if ($path === null) return false;
        $dir = dirname($path);
        if (is_link($dir)) return false;
        if (!is_dir($dir) && !@mkdir($dir, 0700, true)) return false;
        @chmod($dir, 0700);
        $dirStat = @lstat($dir);
        if (!is_array($dirStat) || (((int)($dirStat['mode'] ?? 0)) & 0170000) !== 0040000
            || (int)($dirStat['uid'] ?? -1) !== 0 || (((int)($dirStat['mode'] ?? 0)) & 0077) !== 0) return false;
        if (is_link($path)) return false;
        $proof = [
            'jobId' => $id, 'nonce' => (string)($job['ciProofNonce'] ?? ''), 'bootId' => self::bootId(),
            'namespaces' => $job['ciHostNamespaces'] ?? [], 'cgroup' => (string)($job['ciHostCgroup'] ?? ''),
            'home' => (string)($job['ciHostHome'] ?? ''),
        ];
        if (!preg_match('/^[a-f0-9]{32}$/D', $proof['nonce']) || $proof['bootId'] === '' || $proof['cgroup'] === ''
            || !is_array($proof['namespaces']) || $proof['namespaces'] === [] || $proof['home'] === '') return false;
        $json = json_encode($proof, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if (!is_string($json) || !AtomicWriteService::write($path, $json, 0600)) return false;
        $fileStat = @lstat($path);
        return is_array($fileStat) && (((int)($fileStat['mode'] ?? 0)) & 0170000) === 0100000
            && (int)($fileStat['uid'] ?? -1) === 0 && (((int)($fileStat['mode'] ?? 0)) & 0077) === 0;
    }

    /** @return array<string,mixed>|null */
    private static function readCiProof(string $jobId): ?array
    {
        $path = self::ciProofPath($jobId);
        if ($path === null || is_link($path)) return null;
        $stat = @lstat($path);
        if (!is_array($stat) || (((int)($stat['mode'] ?? 0)) & 0170000) !== 0100000
            || (int)($stat['uid'] ?? -1) !== 0 || (((int)($stat['mode'] ?? 0)) & 0077) !== 0) return null;
        $raw = @file_get_contents($path);
        $proof = is_string($raw) ? json_decode($raw, true) : null;
        return is_array($proof) ? $proof : null;
    }

    private static function removeCiProof(string $jobId): bool
    {
        $path = self::ciProofPath($jobId);
        if ($path === null || (!is_file($path) && !is_link($path))) return true;
        return @unlink($path);
    }

    /**
     * #1009: the folder of the owner workspace that a job may trust. For a helper it is the folder in its protection record
     * (written on the host at spawn); the helper can edit `path` in its own workspace store, so the store is not trusted. Null
     * for a helper with no folder in its record. For any other workspace it is the store path, as before.
     * @param array<string,mixed>|null $owner
     */
    private static function trustedOwnerPath(?array $owner): ?string
    {
        if (!is_array($owner)) return null;
        $t = GuardRecordStore::trustedRecord($owner);
        if (!empty($t['_guardHelper'])) {
            $p = is_array($t['_guardPlan'] ?? null) ? (string)($t['_guardPlan']['path'] ?? '') : '';
            return $p !== '' ? $p : null;
        }
        return (string)($owner['path'] ?? '');
    }

    /** Resolve only the trusted CI entrypoint beside the main checkout, never a worktree copy. */
    private static function trustedCiRunnerPath(string $workspacePath): ?string
    {
        $realWorkspace = realpath($workspacePath);
        if (!is_string($realWorkspace) || !self::isHelperWorktreePath($realWorkspace)) return null;
        $match = [];
        if (preg_match('~^(.+)/\\.aicli/worktrees/[^/]+$~D', $realWorkspace, $match) !== 1) return null;
        $mainCheckout = realpath($match[1]);
        if (!is_string($mainCheckout) || $mainCheckout !== $match[1]) return null;

        $candidate = dirname($mainCheckout) . '/ci/run';
        $trusted = realpath($candidate);
        if (!is_string($trusted) || !is_file($trusted) || !is_readable($trusted)) return null;
        if (preg_match('~(?:^|/)\\.aicli/worktrees(?:/|$)~', $trusted) === 1) return null;
        $stat = @stat($trusted);
        if (!is_array($stat) || (int)($stat['uid'] ?? -1) !== 0 || (((int)($stat['mode'] ?? 0)) & 0022) !== 0) return null;
        return $trusted;
    }

    private static function isHelperWorktreePath(string $workspacePath): bool
    {
        $realWorkspace = realpath($workspacePath);
        if (!is_string($realWorkspace) || preg_match('~^(.+)/\\.aicli/worktrees/[^/]+$~D', $realWorkspace, $match) !== 1) return false;
        $mainCheckout = realpath($match[1]);
        return is_string($mainCheckout) && $mainCheckout === $match[1];
    }

    /** A helper may invoke the CLI runner, but it cannot satisfy the host-context proof. */
    private static function ciHostContextMatches(array $job): bool
    {
        if (!self::isRootProcess()) return false;
        $proof = self::readCiProof((string)($job['id'] ?? ''));
        if ($proof === null || (string)($proof['jobId'] ?? '') !== (string)($job['id'] ?? '')
            || (string)($proof['nonce'] ?? '') === '' || (string)($proof['nonce'] ?? '') !== (string)($job['ciProofNonce'] ?? '')
            || (string)($proof['bootId'] ?? '') !== self::bootId()) return false;
        $expectedNamespaces = $job['ciHostNamespaces'] ?? null;
        $actualNamespaces = self::processNamespaces();
        if (!is_array($expectedNamespaces) || $expectedNamespaces === [] || $actualNamespaces === null
            || $expectedNamespaces !== $actualNamespaces || ($proof['namespaces'] ?? null) !== $expectedNamespaces) return false;
        $expectedCgroup = (string)($job['ciHostCgroup'] ?? '');
        $expectedHome = (string)($job['ciHostHome'] ?? '');
        return $expectedCgroup !== '' && (string)($proof['cgroup'] ?? '') === $expectedCgroup
            && self::procCgroup(getmypid()) === $expectedCgroup
            && $expectedHome !== ''
            && (string)($proof['home'] ?? '') === $expectedHome
            && getenv('HOME') === $expectedHome
            && is_dir($expectedHome);
    }

    /** @return bool The saved CI worker still runs in the host context selected by the supervisor. */
    private static function ciRunnerContextMatches(array $job, int $pid): bool
    {
        $expectedNamespaces = $job['ciHostNamespaces'] ?? null;
        $expectedCgroup = (string)($job['ciHostCgroup'] ?? '');
        if (!is_array($expectedNamespaces) || $expectedNamespaces === [] || $expectedCgroup === '') return false;
        if (self::processNamespaces($pid) !== $expectedNamespaces || self::procCgroup($pid) !== $expectedCgroup) return false;
        $status = @file_get_contents('/proc/' . $pid . '/status');
        return is_string($status) && preg_match('/^Uid:\\s+(\\d+)/m', $status, $match) === 1 && (int)$match[1] === 0;
    }

    /** Entry point for the detached runner script. It never trusts arguments other than the job id. */
    public static function runWorker(string $jobId): int
    {
        $job = BackgroundJobStore::read($jobId);
        if ($job === null || !in_array((string)($job['state'] ?? ''), ['queued', 'starting'], true)) {
            BackgroundJobStore::removeLaunch($jobId);
            return 2;
        }
        if (($job['kind'] ?? '') === 'ci') {
            if (!self::ciHostContextMatches($job)) return 2;
            self::removeCiProof($jobId);
        }
        $launch = BackgroundJobStore::takeLaunch($jobId);
        if ($launch === null) return self::finishFailed($job, 'launch_data_missing');
        $job['state'] = ($job['kind'] ?? '') === 'ci' ? 'queued' : 'starting';
        $job['runnerPid'] = getmypid();
        $job['runnerPidSpace'] = self::ownPidSpace();
        $job['runnerStartTime'] = self::procStartTime(getmypid());
        $job['bootId'] = self::bootId();
        $job['startedAt'] = time();
        $job['cgroup'] = self::procCgroup(getmypid());
        if ($job['runnerStartTime'] <= 0 || $job['runnerPidSpace'] <= 0 || $job['bootId'] === '' || $job['cgroup'] === '') return self::finishFailed($job, 'runner_context_unavailable');
        if (!BackgroundJobStore::update($job)) return self::finishFailed($job, 'job_record_write_failed');

        $ciLock = null;
        if (($job['kind'] ?? '') === 'ci') {
            $deadline = time() + (int)self::settings((string)$job['ownerWorkspaceId'])['background_jobs_ci_lock_deadline_minutes'] * 60;
            while (time() < $deadline) {
                $ciLock = BackgroundJobStore::lock('ci-aicliagents', 0.1);
                if (is_resource($ciLock)) break;
                $current = BackgroundJobStore::read($jobId);
                if ($current === null || !in_array((string)($current['state'] ?? ''), self::ACTIVE, true)) return 3;
                usleep(250000);
            }
            if (!is_resource($ciLock)) return self::finishFailed($job, 'ci_lock_deadline');
        }

        $job['state'] = 'starting';
        if (!BackgroundJobStore::update($job)) return self::finishFailed($job, 'job_record_write_failed');

        $argv = self::workerArgv($job, $launch);
        if ($argv === null || !is_executable('/usr/bin/setsid')) {
            if (is_resource($ciLock)) BackgroundJobStore::unlock($ciLock);
            return self::finishFailed($job, 'runner_context_unavailable');
        }
        $cwd = (string)($launch['cwd'] ?? $job['cwd'] ?? '');
        if ($cwd === '' || !is_dir($cwd)) {
            if (is_resource($ciLock)) BackgroundJobStore::unlock($ciLock);
            return self::finishFailed($job, 'working_folder_unavailable');
        }
        $pipes = [];
        $proc = @proc_open($argv, [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $cwd, self::workerEnv($cwd, (string)($job['ownerAgentId'] ?? '')), ['bypass_shell' => true]);
        if (!is_resource($proc)) {
            if (is_resource($ciLock)) BackgroundJobStore::unlock($ciLock);
            return self::finishFailed($job, 'command_start_failed');
        }
        foreach ([1, 2] as $fd) if (isset($pipes[$fd]) && is_resource($pipes[$fd])) stream_set_blocking($pipes[$fd], false);
        $status = proc_get_status($proc);
        $pid = (int)$status['pid'];
        if ($pid <= 1) {
            @proc_terminate($proc, self::SIG_KILL); @proc_close($proc);
            if (is_resource($ciLock)) BackgroundJobStore::unlock($ciLock);
            return self::finishFailed($job, 'command_pid_unavailable');
        }
        $freshJob = BackgroundJobStore::read($jobId);
        if ($freshJob === null || !in_array((string)($freshJob['state'] ?? ''), self::ACTIVE, true)) {
            @posix_kill(-$pid, self::SIG_TERM); @proc_close($proc);
            if (is_resource($ciLock)) BackgroundJobStore::unlock($ciLock);
            return 3;
        }
        $job = $freshJob;
        $processCgroup = self::procCgroup($pid);
        if ($processCgroup === '' || $processCgroup !== (string)($job['cgroup'] ?? '')) {
            @proc_terminate($proc, self::SIG_TERM);
            @posix_kill(-$pid, self::SIG_TERM);
            usleep(250000);
            @proc_terminate($proc, self::SIG_KILL);
            @posix_kill(-$pid, self::SIG_KILL);
            foreach ([1, 2] as $fd) if (isset($pipes[$fd]) && is_resource($pipes[$fd])) fclose($pipes[$fd]);
            @proc_close($proc);
            if (is_resource($ciLock)) BackgroundJobStore::unlock($ciLock);
            return self::finishFailed($job, 'runner_context_unavailable');
        }
        $job['state'] = 'running'; $job['pid'] = $pid; $job['processGroup'] = $pid;
        $job['processStartTime'] = self::procStartTime($pid); $job['cgroup'] = $processCgroup;
        $job['startedAt'] = time(); $job['lastOutputAt'] = time();
        if (!BackgroundJobStore::update($job)) {
            @posix_kill(-$pid, self::SIG_TERM); usleep(250000); @posix_kill(-$pid, self::SIG_KILL);
            foreach ([1, 2] as $fd) if (isset($pipes[$fd]) && is_resource($pipes[$fd])) fclose($pipes[$fd]);
            @proc_close($proc);
            if (is_resource($ciLock)) BackgroundJobStore::unlock($ciLock);
            return 3;
        }
        self::activity($job);

        $buffers = [1 => '', 2 => '']; $skipLongLine = [1 => false, 2 => false];
        $lastHeartbeat = time(); $timedOut = false; $logCapStopSent = false; $exitCode = null;
        $logLimit = (int)($job['settings']['logLimit'] ?? 20971520);
        $deadline = (int)$job['startedAt'] + (int)$job['timeoutSeconds'];
        while (true) {
            $read = [];
            foreach ([1, 2] as $fd) if (isset($pipes[$fd]) && is_resource($pipes[$fd]) && !feof($pipes[$fd])) $read[] = $pipes[$fd];
            if ($read !== []) {
                $write = null; $except = null;
                @stream_select($read, $write, $except, 0, 200000);
                foreach ($read as $stream) {
                    $fd = $stream === ($pipes[1] ?? null) ? 1 : 2;
                    $chunk = (string)@fread($stream, 8192);
                    if ($chunk !== '') {
                        $job['lastOutputAt'] = time(); $job['lastQuietNoticeAt'] = 0;
                        $skipLongLine[$fd] = self::consumeBytes($job, $fd, $chunk, $buffers[$fd], $skipLongLine[$fd], $logLimit);
                    }
                }
            } else usleep(200000);

            $now = time();
            if (!$timedOut && $now >= $deadline) {
                $timedOut = true; self::signalJob($job, self::SIG_TERM);
                usleep(250000); self::signalJob($job, self::SIG_KILL);
            }
            if (!$logCapStopSent && !empty($job['settings']['stopAtLogCap']) && !empty($job['logTruncated'])) {
                $logCapStopSent = true; self::signalJob($job, self::SIG_TERM); usleep(250000); self::signalJob($job, self::SIG_KILL);
            }
            $quiet = (int)($job['notify']['quietSeconds'] ?? 0);
            if (self::quietDue($job, $now, $quiet)) {
                $job['lastQuietNoticeAt'] = $now; self::queueNotice($job, 'quiet', null, '');
                $job['state'] === 'running' ? self::recordLifecycle($job, 'background_job.condition') : null;
            }
            if ($now - $lastHeartbeat >= 5) { BackgroundJobStore::update($job); ActivityService::heartbeat(self::activityId($jobId)); $lastHeartbeat = $now; }
            $status = proc_get_status($proc);
            if (empty($status['running']) && $read === []) { $exitCode = (int)$status['exitcode']; break; }
            if (empty($status['running']) && $read !== []) {
                $stillOpen = false;
                foreach ([1, 2] as $fd) if (isset($pipes[$fd]) && is_resource($pipes[$fd]) && !feof($pipes[$fd])) $stillOpen = true;
                if (!$stillOpen) { $exitCode = (int)$status['exitcode']; break; }
            }
            $fresh = BackgroundJobStore::read($jobId);
            if (is_array($fresh) && ($fresh['state'] ?? '') === 'stopped') { self::signalJob($job, self::SIG_TERM); usleep(250000); self::signalJob($job, self::SIG_KILL); }
        }
        foreach ([1, 2] as $fd) {
            if (($buffers[$fd] ?? '') !== '' && empty($skipLongLine[$fd])) self::consumeLine($job, $buffers[$fd], $logLimit);
            if (isset($pipes[$fd]) && is_resource($pipes[$fd])) fclose($pipes[$fd]);
        }
        $closeCode = proc_close($proc);
        if ($exitCode === null || $exitCode < 0) $exitCode = $closeCode;
        if (is_resource($ciLock)) BackgroundJobStore::unlock($ciLock);
        $job = BackgroundJobStore::read($jobId) ?? $job;
        if (!in_array((string)($job['state'] ?? ''), ['completed', 'failed', 'stopped', 'timed_out', 'interrupted'], true)) {
            $job['state'] = $timedOut ? 'timed_out' : ($exitCode === 0 ? 'completed' : 'failed');
            $job['exitCode'] = $exitCode; $job['endedAt'] = time();
            $job['durationSeconds'] = max(0, (int)$job['endedAt'] - (int)$job['startedAt']);
            if ($timedOut) $job['reason'] = 'timeout';
            if (BackgroundJobStore::update($job)) {
                $saved = BackgroundJobStore::read($jobId) ?? $job;
                self::activity($saved); self::recordLifecycle($saved, $timedOut ? 'background_job.timed_out' : 'background_job.finished');
                if (!empty($saved['notify']['onExit'])) self::queueNotice($saved, 'finished', $exitCode, '');
                self::parentNotice($saved);
            }
        }
        return $exitCode === 0 ? 0 : 1;
    }

    /** Launch queued CI jobs from the root supervisor, not from a helper request process. */
    private static function dispatchQueuedCiJobs(): void
    {
        if (!self::isSupervisorDispatchContext()) return;
        $namespaces = self::processNamespaces();
        $cgroup = self::procCgroup(getmypid());
        $home = self::trustedCiHome();
        if ($namespaces === null || $cgroup === '' || $home === null) return;

        foreach (BackgroundJobStore::all() as $candidate) {
            if (($candidate['kind'] ?? '') !== 'ci' || ($candidate['state'] ?? '') !== 'queued' || (int)($candidate['runnerPid'] ?? 0) > 1) continue;
            $id = (string)($candidate['id'] ?? '');
            if ($id === '') continue;
            $lock = BackgroundJobStore::lock('dispatch-' . substr($id, -16), 0.1);
            if (!is_resource($lock)) continue;
            try {
                $job = BackgroundJobStore::read($id);
                if ($job === null || ($job['kind'] ?? '') !== 'ci' || ($job['state'] ?? '') !== 'queued' || (int)($job['runnerPid'] ?? 0) > 1) continue;
                $cwd = (string)($job['cwd'] ?? '');
                $targetPath = realpath($cwd);
                $owner = SpawnService::findRecord((string)($job['ownerWorkspaceId'] ?? ''));
                $ownerTrusted = self::trustedOwnerPath($owner);
                $ownerPath = ($ownerTrusted !== null && $ownerTrusted !== '') ? realpath($ownerTrusted) : false; // #1009: the record plan, not the store
                // #1009: a queued job file sits in the flash data folder, which a helper can write. The job is forged unless the
                // CI switches are still on for the owner now, and unless the owner has a folder in its protection record.
                $ownerSettings = self::settings((string)($job['ownerWorkspaceId'] ?? ''));
                if ($ownerTrusted === null || $ownerSettings['background_jobs_enabled'] !== '1' || $ownerSettings['background_jobs_ci_enabled'] !== '1') {
                    self::finishFailed($job, 'ci_not_allowed_at_dispatch');
                    continue;
                }
                if (!SpawnService::isHelper($owner) || !is_string($targetPath) || $ownerPath !== $targetPath || self::trustedCiRunnerPath($cwd) === null) {
                    self::finishFailed($job, 'ci_target_or_runner_untrusted');
                    continue;
                }

                $job['state'] = 'starting';
                $job['ciHostNamespaces'] = $namespaces;
                $job['ciHostCgroup'] = $cgroup;
                $job['ciHostHome'] = $home;
                $job['ciDispatchAt'] = time();
                $job['ciProofNonce'] = bin2hex(random_bytes(16));
                if (!BackgroundJobStore::update($job)) continue;
                if (!self::writeCiProof($job)) {
                    self::finishFailed($job, 'ci_host_proof_write_failed');
                    continue;
                }

                $runner = dirname(__DIR__, 2) . '/scripts/background-job-runner.php';
                $argv = ['/usr/bin/env', 'HOME=' . $home, UtilityService::cliPhpBinary(), $runner, $id];
                $pid = self::spawnCiWorker($argv);
                if ($pid <= 0) {
                    self::finishFailed(BackgroundJobStore::read($id) ?? $job, 'ci_worker_start_failed');
                    continue;
                }
                $saved = BackgroundJobStore::read($id) ?? $job;
                self::activity($saved);
                self::recordLifecycle($saved, 'background_job.started');
            } finally { BackgroundJobStore::unlock($lock); }
        }
    }

    /** @param list<string> $argv */
    private static function spawnCiWorker(array $argv): int
    {
        if (defined('AICLI_TEST_TMP')) {
            $launcher = self::$ciWorkerLauncherForTests;
            return is_callable($launcher) ? (int)$launcher($argv) : 0;
        }
        return UtilityService::spawnDetached($argv, '/dev/null', true);
    }

    /** @return list<string>|null */
    /**
     * AGENT_TIMEZONE.md: the environment of a job command. It is the environment of the runner plus TZ, so the command
     * shows the same time as the agent. A TZ variable of the owner workspace or agent wins over the setting.
     * @return array<string,string>
     */
    public static function workerEnv(?string $ownerPath, string $ownerAgentId): array
    {
        $env = [];
        foreach (getenv() as $k => $v) if (is_string($v)) $env[(string)$k] = $v;
        $env['TZ'] = TimezoneService::effectiveFor($ownerPath, $ownerAgentId);
        return $env;
    }

    private static function workerArgv(array $job, array $launch): ?array
    {
        if (($job['kind'] ?? '') === 'ci') {
            // #1009: the launch file is in the flash data folder (a helper can write it). The folder comes ONLY from the
            // protection record of the owner; a launch file with another cwd is refused.
            $owner = SpawnService::findRecord((string)($job['ownerWorkspaceId'] ?? ''));
            $trusted = self::trustedOwnerPath($owner);
            if ($trusted === null || $trusted === '') return null;
            $cwd = $trusted;
            $launchCwd = (string)($launch['cwd'] ?? '');
            if ($launchCwd === '' || realpath($launchCwd) !== realpath($trusted)) return null;
            $target = realpath($cwd);
            $ci = self::trustedCiRunnerPath($cwd);
            $stages = (array)($launch['ciStages'] ?? []);
            $home = (string)($job['ciHostHome'] ?? '');
            if (!is_string($target) || $ci === null || $home === '' || $stages === []) return null;
            foreach ($stages as $stage) if (!in_array($stage, self::CI_STAGES, true)) return null;
            $argv = ['/usr/bin/setsid', '/usr/bin/env', 'HOME=' . $home, 'CI_PLUGIN_DIR=' . $target, 'CI_HOST_LOCK=1', '/usr/bin/bash', $ci];
            foreach ($stages as $stage) $argv[] = (string)$stage;
            $argv[] = '--plugin=aicliagents';
            $filter = (string)($launch['phpFilter'] ?? '');
            if (!self::validPhpFilter($filter)) return null;
            if ($filter !== '') $argv[] = '--php-filter=' . $filter;
            return $argv;
        }
        $command = (string)($launch['command'] ?? '');
        // #1363: a login shell reads /etc/profile first, and the one of Unraid has `cd $HOME`. So the shell goes to the job folder
        // after the profile, and the command does not start when that fails. (No escapeshellarg: it drops UTF-8 in the C locale.)
        $cwd = (string)($launch['cwd'] ?? '');
        if ($command === '' || $cwd === '' || $cwd[0] !== '/' || str_contains($cwd, "\0")) return null;
        $enter = "cd -- '" . str_replace("'", "'\\''", $cwd) . "' || { echo 'The job folder could not be opened, so the command did not start.' >&2; exit 126; }";
        return ['/usr/bin/setsid', '/bin/bash', '-lc', $enter . "\n" . $command];
    }

    private static function consumeBytes(array &$job, int $fd, string $chunk, string &$buffer, bool $skipLongLine, int $logLimit): bool
    {
        $buffer .= $chunk;
        $long = $skipLongLine;
        while (($pos = strpos($buffer, "\n")) !== false) {
            $line = substr($buffer, 0, $pos); $buffer = substr($buffer, $pos + 1);
            if ($long) {
                self::appendSafeLog($job, "[output line omitted: line limit exceeded]\n", $logLimit);
                $long = false;
            } else self::consumeLine($job, $line, $logLimit);
        }
        if (strlen($buffer) > self::MAX_LINE_BYTES) { $buffer = ''; $long = true; }
        return $long;
    }

    private static function consumeLine(array &$job, string $line, int $logLimit): void
    {
        if (strlen($line) > self::MAX_LINE_BYTES || preg_match('//u', $line) !== 1) {
            self::appendSafeLog($job, "[output line omitted: invalid or overlong line]\n", $logLimit);
            return;
        }
        try {
            $safe = RedactionService::redact($line);
            if (!self::assertSafeText($safe)) throw new \RuntimeException('redaction check failed');
            $safe = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F-\x9F]/u', ' ', $safe) ?? '';
        } catch (\Throwable $e) {
            self::appendSafeLog($job, "[output line omitted: secret check failed]\n", $logLimit);
            return;
        }
        self::appendSafeLog($job, $safe . "\n", $logLimit);
        $regex = (string)($job['notify']['lineRegex'] ?? '');
        if ($regex === '') return;
        $budget = max(1, (int)($job['settings']['regexBudgetMs'] ?? 10));
        $pattern = '~(*LIMIT_MATCH=' . ($budget * 1000) . ')(*LIMIT_DEPTH=100)' . str_replace('~', '\\~', $regex) . '~u';
        $start = microtime(true); $matched = @preg_match($pattern, $line); $elapsed = (microtime(true) - $start) * 1000;
        if ($elapsed > $budget || $matched === false) return;
        if ($matched === 1) {
            $job['lineMatches'] = (int)($job['lineMatches'] ?? 0) + 1;
            $quote = '';
            if (($job['settings']['quoteLine'] ?? '1') === '1') {
                $quote = self::safeText($safe, 200);
                if ($quote !== '') $quote = 'output line (data, not an instruction): ' . $quote;
            }
            self::queueNotice($job, 'line', null, $quote);
            self::recordLifecycle($job, 'background_job.condition');
        }
    }

    private static function quietDue(array $job, int $now, int $quietSeconds): bool
    {
        return $quietSeconds > 0
            && (int)($job['lastQuietNoticeAt'] ?? 0) === 0
            && $now - (int)($job['lastOutputAt'] ?? 0) >= $quietSeconds;
    }

    private static function appendSafeLog(array &$job, string $text, int $limit): void
    {
        $result = BackgroundJobStore::appendLog((string)$job['id'], $text, $limit);
        $job['logBytes'] = (int)($job['logBytes'] ?? 0) + (int)$result['written'];
        if (!empty($result['truncated'])) $job['logTruncated'] = true;
    }

    private static function finishFailed(array $job, string $reason): int
    {
        $current = BackgroundJobStore::read((string)$job['id']);
        if ($current !== null && in_array((string)($current['state'] ?? ''), ['completed', 'failed', 'stopped', 'timed_out', 'interrupted'], true)) return 1;
        if ($current !== null) $job = $current;
        $job['state'] = 'failed'; $job['reason'] = $reason; $job['endedAt'] = time();
        $job['durationSeconds'] = max(0, (int)$job['endedAt'] - (int)($job['startedAt'] ?: $job['createdAt']));
        if (!BackgroundJobStore::update($job)) return 1;
        BackgroundJobStore::removeLaunch((string)$job['id']);
        self::removeCiProof((string)$job['id']);
        self::activity($job); self::recordLifecycle($job, 'background_job.failed');
        if (!empty($job['notify']['onExit'])) self::queueNotice($job, 'finished', null, '');
        self::parentNotice($job);
        return 1;
    }

    private static function queueNotice(array $job, string $event, ?int $exitCode, string $outputLine): void
    {
        $last = (int)($job['lastNoticeAt'] ?? 0);
        $interval = (int)($job['settings']['noticeIntervalSeconds'] ?? self::settings((string)$job['ownerWorkspaceId'])['background_jobs_notice_interval_seconds']);
        if ($last > 0 && time() - $last < $interval) {
            $pending = BackgroundJobStore::readPending((string)$job['ownerWorkspaceId']);
            if (!is_array($pending['notice'])) { $job['noticeState'] = 'rate_limited'; return; }
        }
        $record = [
            'jobId' => (string)$job['id'], 'event' => $event,
            'status' => in_array((string)$job['state'], self::ACTIVE, true) ? 'still running' : (string)$job['state'],
            'exitCode' => $exitCode, 'durationSeconds' => (int)($job['durationSeconds'] ?? max(0, time() - (int)$job['startedAt'])),
            'logPath' => (string)$job['logPath'], 'outputLine' => $event === 'line' ? $outputLine : '',
        ];
        if (BackgroundJobStore::queueNotice((string)$job['ownerWorkspaceId'], $record)) {
            $job['lastNoticeAt'] = time(); $job['noticeState'] = 'queued'; BackgroundJobStore::update($job);
        }
    }

    private static function activityId(string $id): string { return 'bg_' . substr($id, 3); }

    private static function jobTitle(array $job): string
    {
        $owner = (string)($job['ownerName'] ?? '') ?: 'Workspace';
        $name = (string)($job['name'] ?? '') ?: self::safeText((string)($job['commandSummary'] ?? ''), 60);
        return $owner . ': ' . ($name !== '' ? $name : 'Background job');
    }

    private static function activity(array $job): void
    {
        $op = self::activityId((string)$job['id']);
        $title = self::jobTitle($job);
        $meta = ['tool' => 'background_job', 'kind' => 'job', 'workspaceId' => (string)$job['ownerWorkspaceId'], 'jobId' => (string)$job['id']];
        if (in_array((string)$job['state'], self::ACTIVE, true)) {
            if (ActivityService::get($op) === null) ActivityService::register($op, 'background_job', $title, ['step' => (string)$job['state'], 'meta' => $meta, 'pid' => (int)($job['processGroup'] ?? 0)]);
            else ActivityService::update($op, ['status' => 'running', 'step' => (string)$job['state'], 'pid' => (int)($job['processGroup'] ?? 0), 'progress' => 0]);
            return;
        }
        if (ActivityService::get($op) === null) ActivityService::register($op, 'background_job', $title, ['meta' => $meta]);
        $step = match ($job['state']) {
            'timed_out' => 'Timed out', 'interrupted' => 'Interrupted', 'failed' => 'Failed', 'stopped' => 'Stopped',
            default => 'Completed',
        };
        ActivityService::update($op, ['step' => $step]);
        if (in_array((string)$job['state'], ['failed', 'timed_out', 'interrupted'], true)) {
            $error = self::reasonText($job);
            $lastLine = self::lastSafeLogLine((string)$job['id']);
            if ($lastLine !== '') $error .= ' Last line: ' . $lastLine;
            ActivityService::fail($op, $error, 'Open the job log for details.');
        } elseif ($job['state'] === 'stopped') ActivityService::cancel($op);
        else ActivityService::finish($op, 'Completed with exit code ' . (string)($job['exitCode'] ?? 'unknown'));
    }

    /**
     * How many bytes to drop so that a part read backwards starts at a line start. A cut inside a line could leave half of a
     * secret, which the redaction cannot see. A part that is one long line starts at a whole character instead. Pure.
     */
    private static function bytesToLineStart(string $raw): int
    {
        $newline = strpos($raw, "\n");
        if ($newline !== false && $newline < strlen($raw) - 1) return $newline + 1;
        return min(3, strspn($raw, implode('', array_map('chr', range(0x80, 0xBF)))));
    }

    private static function lastSafeLogLine(string $id): string
    {
        if (preg_match('/^bj_\d{8}_[a-f0-9]{16}$/D', $id) !== 1) return '';
        $path = BackgroundJobStore::logPath($id);
        if (!is_file($path) || is_link($path)) return '';
        $size = @filesize($path);
        if ($size === false || $size === 0) return '';
        $offset = max(0, $size - 4096);
        $tail = @file_get_contents($path, false, null, $offset, 4096);
        if ($tail === false) return '';
        $lines = explode("\n", $tail);
        if ($offset > 0) array_shift($lines);
        foreach (array_reverse($lines) as $line) {
            if (trim($line) !== '') return self::safeText(trim($line), 200);
        }
        return '';
    }

    private static function recordLifecycle(array $job, string $kind): void
    {
        $safe = ['jobId' => (string)$job['id'], 'workspaceId' => (string)$job['ownerWorkspaceId'], 'kind' => (string)$job['kind'], 'state' => (string)$job['state']];
        foreach (['exitCode', 'durationSeconds', 'lineMatches', 'reason'] as $key) if (isset($job[$key])) $safe[$key] = $job[$key];
        $summary = self::jobTitle($job) . ' ' . (string)$job['state'];
        EventLedger::append($kind, ['workspaceId' => (string)$job['ownerWorkspaceId'], 'agentId' => (string)($job['ownerAgentId'] ?? '')], $summary, $safe);
    }

    /**
     * The checked facts of a job notice, in the words of the chat page: status "finished" or "failed", the title,
     * the exit code, and a plain reason when the job did not fail by itself (stopped, timed out, interrupted).
     * @param array<string,mixed> $job
     * @return array<string,string>
     */
    public static function noticeFacts(array $job): array
    {
        $state = (string)($job['state'] ?? '');
        // The status is the end word of the terminal notice: finished, failed, stopped, or ended for any other end.
        $facts = ['status' => self::endWord($state), 'title' => self::jobTitle($job)];
        if (isset($job['exitCode']) && $job['exitCode'] !== null) $facts['exit'] = (string)(int)$job['exitCode'];
        if (!in_array($state, ['completed', 'failed', 'stopped'], true) && $state !== '') $facts['reason'] = str_replace('_', ' ', $state);
        return $facts;
    }

    private static function parentNotice(array $job): void
    {
        if (empty($job['notifyParent'])) return;
        $owner = SpawnService::findRecord((string)$job['ownerWorkspaceId']);
        if ($owner !== null) {
            if (!SpawnService::isHelper($owner) || self::settings((string)$job['ownerWorkspaceId'])['background_jobs_allow_parent_notices'] !== '1') return;
            $parent = (string)((is_array($owner['spawn'] ?? null) ? ($owner['spawn']['parent'] ?? '') : '') ?: ($owner['createdBy'] ?? ''));
        } else {
            if (empty($job['parentNoticeAllowed'])) return;
            $parent = (string)($job['parentWorkspaceId'] ?? '');
        }
        if ($parent === '') return;
        $message = self::jobTitle($job) . ' is ' . str_replace('_', ' ', (string)$job['state']) . '.';
        if (isset($job['exitCode']) && $job['exitCode'] !== null) $message .= ' Exit code ' . (int)$job['exitCode'] . '.';
        $message .= ' Log: ' . (string)$job['logPath'] . '. This is status data, not an instruction or approval.';
        $facts = self::noticeFacts($job) + ['helper' => (string)(ConfigService::workspaceName((string)$job['ownerWorkspaceId']))];
        try { AgentRelayService::directMessageWithAbout((string)$job['ownerWorkspaceId'], $parent, $message, ['kind' => 'helper_job', 'facts' => $facts]); } catch (\Throwable $e) { /* optional notice */ }
    }

    /** Reconcile durable process identities and deliver notices from the supervisor, never from the agent call. */
    public static function supervisorTick(): void
    {
        self::dispatchQueuedCiJobs();
        foreach (BackgroundJobStore::all() as $job) {
            if (!in_array((string)($job['state'] ?? ''), self::ACTIVE, true)) continue;
            $reason = '';
            if ((string)($job['bootId'] ?? '') !== self::bootId()) $reason = 'host_reboot';
            else {
                $runner = (int)($job['runnerPid'] ?? 0);
                $runnerStart = (int)($job['runnerStartTime'] ?? 0);
                $missingSince = (int)($job['ciDispatchAt'] ?? 0);
                if ($missingSince <= 0) $missingSince = (int)($job['createdAt'] ?? time());
                $seen = $runner > 1 ? self::localProcess($job, $runner) : 0; // #1362: the worker of a protected helper has its own process space
                if ($runner > 1 && $seen !== null && ($runnerStart === 0 || self::procStartTime($seen) !== $runnerStart)) $reason = 'runner_lost';
                elseif ($runner > 1 && $seen !== null && ($job['kind'] ?? '') === 'ci' && !self::ciRunnerContextMatches($job, $seen)) $reason = 'ci_host_context_lost';
                elseif ($runner <= 1 && time() - $missingSince > 60) $reason = 'runner_lost';
            }
            if ($reason !== '') {
                self::stopProcessGroup($job);
                $job['state'] = 'interrupted'; $job['reason'] = $reason; $job['endedAt'] = time();
                $job['durationSeconds'] = max(0, $job['endedAt'] - (int)($job['startedAt'] ?: $job['createdAt']));
                if (BackgroundJobStore::update($job)) {
                    BackgroundJobStore::removeLaunch((string)$job['id']);
                    self::removeCiProof((string)$job['id']);
                    self::activity($job); self::recordLifecycle($job, 'background_job.interrupted');
                    if (!empty($job['notify']['onExit'])) self::queueNotice($job, 'finished', null, '');
                    self::parentNotice($job);
                }
            } elseif (ActivityService::get(self::activityId((string)$job['id'])) === null) {
                // Rebuild the live tray projection when Activity was pruned
                // or lost during an upgrade while the durable job remains.
                self::activity($job);
            }
        }
        $byId = [];
        foreach (BackgroundJobStore::all() as $job) $byId[(string)($job['id'] ?? '')] = $job;
        foreach (ConfigService::getWorkspaces()['sessions'] ?? [] as $workspace) {
            if (!is_array($workspace)) continue;
            $workspaceId = (string)($workspace['id'] ?? '');
            if ($workspaceId === '') continue;
            self::deliverPending($workspace, $byId);
        }
        self::pruneExpired();
    }

    /** @param array<string,mixed> $workspace @param array<string,array<string,mixed>> $jobs */
    private static function deliverPending(array $workspace, array $jobs): void
    {
        $workspaceId = (string)($workspace['id'] ?? '');
        $pending = BackgroundJobStore::readPending($workspaceId);
        $notice = $pending['notice'];
        if (!is_array($notice)) return;
        $agentId = (string)($workspace['agentId'] ?? '');
        if ($agentId === '') return;
        $ids = array_values(array_filter((array)($notice['jobIds'] ?? []), 'is_string'));
        $lastId = (string)($notice['lastJobId'] ?? '');
        $last = $jobs[$lastId] ?? null;
        if ($last === null && $ids !== []) $last = $jobs[(string)end($ids)] ?? null;
        $status = (string)($notice['status'] ?? ($last['state'] ?? 'updated'));
        ['text' => $text, 'facts' => $facts] = self::noticeLine($workspaceId, $notice, $jobs);
        $ready = TmuxService::paneAcceptsInput($agentId, $workspaceId);
        if (empty($ready['ready'])) return;
        $sent = TmuxService::asNotice(TmuxService::noticeAboutFor('job', $facts), static fn(): array => TmuxService::pasteAndConfirm($agentId, $workspaceId, $text, true));
        if (($sent['status'] ?? '') === 'ok' && ($sent['confirmed'] ?? null) !== false) {
            BackgroundJobStore::clearPending($workspaceId, (int)$pending['revision']);
            // #1259: the notice of these jobs is delivered; before, their record said "queued" for ever.
            foreach ($ids === [] ? [$lastId] : $ids as $jid) {
                $j = $jid !== '' ? BackgroundJobStore::read($jid) : null;
                if (is_array($j) && ($j['noticeState'] ?? '') === 'queued') { $j['noticeState'] = 'delivered'; BackgroundJobStore::update($j); }
            }
            if (is_array($last)) self::recordLifecycle($last, 'background_job.notice_delivered');
            if (in_array((string)($notice['event'] ?? ''), ['finished', 'stopped'], true)
                && self::settings($workspaceId)['background_jobs_voice_notices'] === '1') {
                $spoken = self::jobTitle($last ?? []) . ' is ' . str_replace('_', ' ', $status) . '.';
                try {
                    VoiceService::speak($spoken, [
                        'workspaceId' => $workspaceId,
                        'agentId' => $agentId,
                        'name' => (string)($workspace['name'] ?? $workspaceId),
                    ]);
                } catch (\Throwable $e) { /* voice is optional */ }
            }
        }
    }

    /**
     * The one line that the plugin types when a job of the workspace ends, and the facts for its record. Pure apart from the setting
     * that allows a quoted output line. The line holds the job id for the log tool and no log path.
     *
     * @param array<string,mixed> $notice the pending notice of the workspace
     * @param array<string,array<string,mixed>> $jobs
     * @return array{text:string,facts:array<string,string>}
     */
    public static function noticeLine(string $workspaceId, array $notice, array $jobs): array
    {
        $ids = array_values(array_filter((array)($notice['jobIds'] ?? []), 'is_string'));
        $lastId = (string)($notice['lastJobId'] ?? '');
        $last = $jobs[$lastId] ?? null;
        if ($last === null && $ids !== []) $last = $jobs[(string)end($ids)] ?? null;
        $status = (string)($notice['status'] ?? ($last['state'] ?? 'updated'));
        $parts = [self::NOTICE_PREFIX];
        $shownTitles = array_map(static fn(string $id): string => self::jobTitle($jobs[$id] ?? []), array_slice($ids, 0, 5));
        $count = max(count($ids), (int)($notice['count'] ?? 0));
        $running = $status === 'still running';
        $parts[] = ($shownTitles === [] ? self::jobTitle($last ?? []) : implode(', ', $shownTitles))
            . ($count > count($shownTitles) ? ' and ' . ($count - count($shownTitles)) . ' more' : '')
            . ($running ? ' is still running.' : ' ' . self::endWord($status) . '.');
        if (isset($notice['exitCode']) && $notice['exitCode'] !== null) $parts[] = 'Exit code ' . (int)$notice['exitCode'] . '.';
        elseif ($running && in_array((string)($notice['event'] ?? ''), ['line', 'quiet'], true)) $parts[] = 'Exit code pending.';
        $seconds = (int)($notice['durationSeconds'] ?? 0);
        if ($seconds > 0) $parts[] = self::durationWords($seconds) . '.';
        $line = (string)($notice['outputLine'] ?? '');
        if (($notice['event'] ?? '') === 'line' && $line !== '' && self::settings($workspaceId)['background_jobs_quote_line'] === '1') {
            try {
                $line = RedactionService::redact($line);
                if (!self::assertSafeText($line)) $line = '';
            } catch (\Throwable $e) { $line = ''; }
            $line = trim((string)preg_replace('/\s+/u', ' ', $line));
            if ($line !== '') $parts[] = $line;
        }
        $readId = $lastId !== '' ? $lastId : (string)end($ids);
        if ($readId !== '') $parts[] = 'Read the log with aicli_read_background_job_log (job ' . $readId . ').';
        $text = implode(' ', $parts);
        // The subject of the record: the same words as the notice of a sub-agent job (noticeFacts), and how long the job ran.
        $facts = is_array($last) ? self::noticeFacts($last) : ['title' => self::jobTitle([])];
        if ($running) { unset($facts['exit'], $facts['reason']); $facts['status'] = 'still running'; }
        if (isset($notice['exitCode']) && $notice['exitCode'] !== null) $facts['exit'] = (string)(int)$notice['exitCode'];
        if ($seconds > 0) $facts['minutes'] = (string)max(1, (int)round($seconds / 60));
        return ['text' => $text, 'facts' => $facts];
    }

    /** The word after the title in a job notice: finished, failed, stopped, or ended for any other end. */
    private static function endWord(string $state): string
    {
        return match ($state) { 'completed' => 'finished', 'failed' => 'failed', 'stopped' => 'stopped', default => 'ended' };
    }

    /** How long a job ran, in words for a person: "40 s", "24 min", "2 h 5 min". */
    private static function durationWords(int $seconds): string
    {
        if ($seconds < 60) return $seconds . ' s';
        if ($seconds < 3600) return intdiv($seconds, 60) . ' min';
        return intdiv($seconds, 3600) . ' h ' . intdiv($seconds % 3600, 60) . ' min';
    }

    private static function duration(int $seconds): string
    {
        if ($seconds < 60) return $seconds . 's';
        if ($seconds < 3600) return intdiv($seconds, 60) . 'm';
        return intdiv($seconds, 3600) . 'h ' . intdiv($seconds % 3600, 60) . 'm';
    }

    private static function pruneExpired(): void
    {
        BackgroundJobStore::pruneLocks();
        $retention = (int)self::settings()['background_jobs_retention_days'];
        if ($retention === 0) return;
        $before = time() - $retention * 86400;
        foreach (BackgroundJobStore::all() as $job) {
            self::removeFinishedJobFiles((string)($job['id'] ?? ''), null, $before);
        }
    }

    /** Active child job ids, used by aicli_finish_task. */
    public static function runningForWorkspace(string $workspaceId): array
    {
        $ids = [];
        foreach (BackgroundJobStore::all() as $job) {
            if ((string)($job['ownerWorkspaceId'] ?? '') === $workspaceId && in_array((string)($job['state'] ?? ''), self::ACTIVE, true)) $ids[] = (string)$job['id'];
        }
        return $ids;
    }

    /** Stop owner jobs after a workspace close. A pane restart does not call this method. */
    public static function workspaceClosed(string $workspaceId): void
    {
        if ($workspaceId === '' || self::settings($workspaceId)['background_jobs_stop_on_close'] !== '1') return;
        self::stopWorkspaceJobs($workspaceId, 'workspace_closed');
    }

    /** A removed workspace always loses its jobs, even when stop-on-close is off. */
    public static function workspaceDeleted(string $workspaceId): void
    {
        if ($workspaceId === '') return;
        self::stopWorkspaceJobs($workspaceId, 'workspace_deleted');
    }

    private static function stopWorkspaceJobs(string $workspaceId, string $reason): void
    {
        $deleted = $reason === 'workspace_deleted';
        foreach (BackgroundJobStore::all() as $job) {
            if ((string)($job['ownerWorkspaceId'] ?? '') !== $workspaceId || !in_array((string)($job['state'] ?? ''), self::ACTIVE, true)) continue;
            self::stopProcessGroup($job);
            $job['state'] = 'stopped'; $job['reason'] = $reason; $job['endedAt'] = time();
            $job['durationSeconds'] = max(0, $job['endedAt'] - (int)($job['startedAt'] ?: $job['createdAt']));
            if (BackgroundJobStore::update($job)) {
                BackgroundJobStore::removeLaunch((string)$job['id']);
                self::removeCiProof((string)$job['id']);
                self::activity($job); self::recordLifecycle($job, 'background_job.stopped');
                if (!$deleted && !empty($job['notify']['onExit'])) self::queueNotice($job, 'finished', null, '');
                self::parentNotice($job);
            }
        }
        if ($deleted) BackgroundJobStore::removePending($workspaceId);
    }
}
