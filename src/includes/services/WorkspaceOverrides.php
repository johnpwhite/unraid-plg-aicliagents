<?php
/**
 * <module_context>
 *     <name>WorkspaceOverrides</name>
 *     <description>The per-workspace overrides of the settings of #1005 (docs/specs/SETTINGS_2026_11.md S4, S7, V4). One
 *     workspace record field, `overrides`, holds name => value for each override that is not "use the server default". This class
 *     is the one place that knows the names, the allowed values, the server default behind each one, and the resolved value.</description>
 *     <dependencies>ConfigService (getConfig, getWorkspaces, setWorkspaceOverrides), EventLedger and ActivityService through ProtectionChangeRecorder-style recording.</dependencies>
 *     <constraints>Only a person writes the field: the Settings dialog calls ConfigService::setWorkspaceOverrides(); no agent tool reaches it, and every other
 *     save of a workspace record keeps the stored value (see the merge in ConfigService). An unknown name or value is ignored
 *     (never read as "on"). An override can only restrict further for a sub-agent whose parent has a stricter value:
 *     resolveForParent() takes the stricter of the two for the cross-workspace rights.</constraints>
 * </module_context>
 */

namespace AICliAgents\Services;

final class WorkspaceOverrides {

    /** Admin tool levels, from the loosest to the strictest. */
    public const ADMIN_LEVELS = ['full', 'read', 'off'];
    /** The rights of other agents over this workspace, from the loosest to the strictest. `parent` = only the workspace that started it. */
    public const RIGHT_VALUES = ['on', 'parent', 'off'];

    /**
     * name => ['label', 'values' (a list; 'int:1-10' means a whole number in that range), 'server' (the config key or null)].
     * @var array<string,array{label:string,values:list<string>,server:?string,text:string}>
     */
    public const SPEC = [
        'adminTools'      => ['label' => 'Plugin management tools', 'values' => ['full', 'read', 'off'], 'server' => 'admin_tools_enabled',
            'text' => 'What this workspace may do with the plugin management tools. Read only: it reads state and cannot change anything. Off: it gets no tools.'],
        'codexToolQuestions' => ['label' => 'Codex asks before the plugin\'s own tools', 'values' => ['changes', 'always', 'never'], 'server' => 'codex_tool_questions',
            'text' => 'When Codex asks before this workspace uses the plugin tools. This setting applies the next time Codex starts.'],
        'screenRead'      => ['label' => 'Other agents may read this workspace screen', 'values' => ['on', 'parent', 'off'], 'server' => 'screen_read_default',
            'text' => 'Whether an agent in another workspace may read the screen of this workspace. "Only the workspace that started it" lets the parent read it.'],
        'screenType'      => ['label' => 'Other agents may type into this workspace', 'values' => ['on', 'parent', 'off'], 'server' => 'screen_type_default',
            'text' => 'Whether an agent in another workspace may type into this workspace. "Only the workspace that started it" lets the parent type.'],
        'spawn'           => ['label' => 'Start sub-agent workspaces', 'values' => ['on', 'off'], 'server' => 'spawn_enabled',
            'text' => 'Whether this workspace may start sub-agent workspaces. On allows it for this workspace even when the server default is off; Off stops it here.'],
        // HELPER_COMMAND_APPROVAL_LEVEL.md (#1393): set on the PARENT; it covers every helper that the workspace starts.
        'commandLevel'    => ['label' => 'Commands this workspace may send its sub-agents', 'values' => ['all', 'safe', 'ask', 'none'], 'server' => 'spawn_command_level',
            'text' => 'What this workspace may send its own helpers as a command (for example /models, or an answer to a question on the helper screen) without asking you. All: every command. Safe commands only: a model switch, a read-only view, or the trust answer for a folder that the plugin made; every other command asks you. Ask every time: every command asks you. None: every command is refused. Normal messages never ask.'],
        // WEB_CHAT_VIEW.md wave 2 (#1405): the chat command level follows the pattern of the helper command level.
        'chatCommandLevel' => ['label' => 'Slash commands from chat', 'values' => ['all', 'safe', 'none'], 'server' => 'chat_command_level',
            'text' => 'Which commands that start with a slash a person may send from the chat of this workspace. All: every command. Safe commands only: a model switch or a read-only view. None: no command. A command that clears or ends a conversation asks you first unless the server setting turns that off.'],
        // WEB_CHAT_HIDE_SECRETS.md (#1551): what the chat of this workspace hides.
        'chatHideSecrets' => ['label' => 'Hide passwords and keys in the chat', 'values' => ['nothing', 'known', 'all'], 'server' => 'chat_hide_level',
            'text' => 'What the chat of this workspace replaces by [hidden]. Nothing: the chat shows the same as the terminal. Saved secrets and known key formats: the values that you saved in the plugin, and keys of known providers. Everything that looks like a key: also long random text, for example a check sum.'],
        // WEB_CHAT_SEND_WHILE_WORKING.md: when a chat message goes to the agent. Person-only; an agent may only choose wait.
        // WEB_CHAT_SEND_WHILE_WORKING.md R9-R12: when a Relay notice goes to a working agent. Person-only; an agent may only choose wait.
        'relaySendMode'   => ['label' => 'Relay messages when the agent works', 'values' => ['now', 'wait'], 'server' => 'relay_send_mode',
            'text' => 'Whether the short notice about a Relay message goes to the agent at once, also while it works, or waits until the agent is ready. It works for Claude Code, Codex and OpenCode 2. Any other agent, and a question or a menu on the screen, always make it wait.'],
        // RELAY_MESSAGE_TEXT.md (#1570): the text of a message in the terminal. Person-only; an agent may only choose the notice.
        'relayMessageText' => ['label' => 'Relay messages in the terminal', 'values' => ['text', 'notice'], 'server' => 'relay_message_text',
            'text' => 'What the agent of this workspace gets for a Relay message. The text of the message: the agent reads it at once, with the name of the sender and the rules about the content. This saves one step for each message. Only a notice: the agent reads the text in its inbox. Choose this for a workspace that must not get the words of other agents as input. A message of a phone app always gives only a notice.'],
        // RELAY_NOTICE_TO_ALL.md (#1578): Person-only; an agent may only choose Off.
        'relayNotifyAll' => ['label' => 'Notices to all workspaces', 'values' => ['on', 'off'], 'server' => 'relay_notify_all',
            'text' => 'Whether the agent of this workspace may send one short notice to all running workspaces on your servers, for example before a restart. At most one in 10 minutes. A sub-agent may do this only when you choose On here.'],
        // WORK_WHEN_STOPPED.md S2 (#1600): Person-only; an agent may only choose Never.
        'waitingTasks' => ['label' => 'Restart for waiting tasks', 'values' => ['never', 'ask', 'night'], 'server' => 'when_stopped_ask',
            'text' => 'Some tasks wait until all workspaces of one agent have stopped. Never: the plugin does not close this workspace for them. Ask me: it asks in the Activity tray first. At night, when idle: between 3 and 6 it closes this workspace, does the tasks and opens it again with the same conversation. The strictest choice of the workspaces of that agent counts.'],
        // READABLE_AGENT_NOTICES.md (#1514): a choice of what the page shows. It is not a protection.
        'terminalNoticeLine' => ['label' => 'Notice line above the terminal', 'values' => ['on', 'off'], 'server' => 'terminal_notice_line',
            'text' => 'Whether a short line over the top of the terminal names a new Relay message, wake-up or job notice for a few seconds. Off hides only this line. The agent still gets the message, and the chat still shows its small grey line.'],
        'chatSendMode'    => ['label' => 'When the agent works', 'values' => ['now', 'wait'], 'server' => 'chat_send_mode',
            'text' => 'Whether a chat message goes to the agent at once, also while it works, or waits until the agent is ready. Send at once: the agent reads the message at its next step. It works for Claude Code, Codex and OpenCode 2. A message that starts with a slash, and any other agent, always waits.'],
        // WEB_CHAT_THEMES.md R5: one visual choice per workspace; this is not a protection and never asks for confirmation.
        'chatTheme'       => ['label' => 'Chat theme', 'values' => ['unraid'], 'server' => 'chat_theme',
            'text' => 'The colours of the chat page for this workspace. Use the server setting to use the choice on the Settings page.'],
        'spawnMax'        => ['label' => 'Sub-agents this workspace may run at once', 'values' => ['int:1-10'], 'server' => 'spawn_max_children',
            'text' => 'The most sub-agents that this workspace may run at the same time. It can never be more than the server limit for the whole server.'],
        'continueRestart' => ['label' => 'Continue after a restart', 'values' => ['off'], 'server' => 'auto_continue_on_restart',
            'text' => 'Choose Never to stop the plugin from typing Continue into this workspace after a restart. The server setting applies to every other workspace.'],
        'continueError'   => ['label' => 'Continue after a model error', 'values' => ['off'], 'server' => 'transient_error_continue',
            'text' => 'Choose Never to stop the plugin from typing Continue into this workspace after a temporary model error. The server setting applies to every other workspace.'],
        // QUOTA_INJECTION_HOLD.md (#1210): a person-only protection. On or Off for this workspace; the server default decides without an override.
        'quotaHold'       => ['label' => 'Hold automatic input at a usage limit', 'values' => ['on', 'off'], 'server' => 'quota_injection_hold',
            'text' => 'While this agent is at its usage limit, the plugin types nothing on its own: no Relay notice, job notice, Notebook notice, wake-up or message from another agent. They are kept and delivered after the limit clears. What a person types, and the check at the reset time, are never held. Off lets everything through.'],
        // WORKSPACE_MOVE_BETWEEN_SERVERS.md (#982) slice 5. The server switch move_enabled stays the master: an override of On never moves a workspace on a server where moving is off.
        'move'            => ['label' => 'Allow moving this workspace', 'values' => ['on', 'off'], 'server' => 'move_enabled',
            'text' => 'Whether this workspace may move to another server. Off removes Move to another server from its menu and refuses an agent\'s proposal. The server switch (Settings, Move workspaces) must be on for On to work.'],
        // SECRET_REQUEST.md (#1284): whether the agent of this workspace may ask the person for a secret. The override decides; without one the server default secret_request_enabled does.
        'secretRequest'   => ['label' => 'Ask the person for secrets', 'values' => ['on', 'off'], 'server' => 'secret_request_enabled',
            'text' => 'Whether the agent in this workspace may ask you for a token or password. You always decide. Off: the agent gets a refusal.'],
        // AGENT_BACKGROUND_JOBS.md (#1076). These settings affect only jobs of this workspace.
        'backgroundJobs' => ['label' => 'Background jobs', 'values' => ['on', 'off'], 'server' => 'background_jobs_enabled',
            'text' => 'Whether this workspace may start and control background jobs. The server switch must be on for On to work.'],
        'backgroundJobsCI' => ['label' => 'Helpers can run CI through their parent', 'values' => ['on', 'off'], 'server' => 'background_jobs_ci_enabled',
            'text' => 'Whether a helper may request allow-listed CI stages through its parent. The server setting must be on for On to work.'],
        'backgroundJobsQuoteLine' => ['label' => 'Quote matched output in notices', 'values' => ['on', 'off'], 'server' => 'background_jobs_quote_line',
            'text' => 'Whether a line-match notice can include one masked output line as data.'],
        'backgroundJobsStopAtLogCap' => ['label' => 'Stop jobs at the log cap', 'values' => ['on', 'off'], 'server' => 'background_jobs_stop_at_log_cap',
            'text' => 'Whether a job stops when its bounded log reaches the configured cap.'],
        'backgroundJobsStopOnClose' => ['label' => 'Stop jobs when a workspace closes', 'values' => ['on', 'off'], 'server' => 'background_jobs_stop_on_close',
            'text' => 'Whether jobs stop when this workspace closes. A pane restart does not count as a close.'],
        'backgroundJobsBlockFinish' => ['label' => 'Block helper completion while jobs run', 'values' => ['on', 'off'], 'server' => 'background_jobs_block_finish',
            'text' => 'Whether a helper must stop or wait for its jobs before it reports its task complete.'],
        'backgroundJobsParentNotices' => ['label' => 'Allow job notices to the parent', 'values' => ['on', 'off'], 'server' => 'background_jobs_allow_parent_notices',
            'text' => 'Whether a helper may request a safe Relay status notice for its parent.'],
        'backgroundJobsVoiceNotices' => ['label' => 'Speak job notices', 'values' => ['on', 'off'], 'server' => 'background_jobs_voice_notices',
            'text' => 'Whether a coalesced completion notice may be spoken.'],
        'backgroundJobsMaxTotal' => ['label' => 'Maximum jobs for this workspace', 'values' => ['int:1-64'], 'server' => 'background_jobs_max_total',
            'text' => 'Caps active jobs owned by this workspace. It cannot raise the server-wide total limit.'],
        'backgroundJobsMaxPerWorkspace' => ['label' => 'Running jobs for this workspace', 'values' => ['int:1-16'], 'server' => 'background_jobs_max_per_workspace',
            'text' => 'Maximum jobs running for this workspace.'],
        'backgroundJobsDefaultTimeout' => ['label' => 'Default job time limit (minutes)', 'values' => ['int:1-1440'], 'server' => 'background_jobs_default_timeout_minutes',
            'text' => 'Default timeout used when a job does not request one.'],
        'backgroundJobsMaxTimeout' => ['label' => 'Maximum job time limit (minutes)', 'values' => ['int:0-1440'], 'server' => 'background_jobs_max_timeout_minutes',
            'text' => 'Maximum time limit. Zero means no maximum.'],
        'backgroundJobsMaxLogMb' => ['label' => 'Maximum job log size (MB)', 'values' => ['int:0-100'], 'server' => 'background_jobs_max_log_bytes',
            'text' => 'Maximum bytes kept in one job log. Zero keeps no output.'],
        'backgroundJobsRetention' => ['label' => 'Job retention (days)', 'values' => ['int:0-365'], 'server' => 'background_jobs_retention_days',
            'text' => 'Days to keep finished job records and logs. Zero keeps them.'],
        'backgroundJobsNoticeInterval' => ['label' => 'Minimum notice interval (seconds)', 'values' => ['int:0-3600'], 'server' => 'background_jobs_notice_interval_seconds',
            'text' => 'Minimum seconds between notices for this workspace. Zero removes the interval.'],
        'backgroundJobsMaxRegex' => ['label' => 'Maximum line pattern length', 'values' => ['int:1-256'], 'server' => 'background_jobs_max_regex_chars',
            'text' => 'Maximum length of a line trigger pattern.'],
        'backgroundJobsRegexBudget' => ['label' => 'Line pattern time budget (ms)', 'values' => ['int:1-50'], 'server' => 'background_jobs_regex_budget_ms',
            'text' => 'Maximum matching time for one output line.'],
        // OPENCODE2_SESSION_TABS.md (#1228). Shown only for an OpenCode 2 workspace (rows()).
        'opencode2SessionTabs' => ['label' => 'Session tabs', 'values' => ['on', 'off'], 'server' => 'opencode2_session_tabs',
            'text' => 'One conversation per workspace is easier to follow. Applies at the next start.'],
        'backgroundJobsCiLockDeadline' => ['label' => 'CI lock wait limit (minutes)', 'values' => ['int:1-120'], 'server' => 'background_jobs_ci_lock_deadline_minutes',
            'text' => 'Maximum time a helper CI job waits for another CI run on this plugin.'],
        // APPROVAL_LIMITS.md (#1321). Person-only: 0 turns the rule off for this workspace.
        'approvalMax'     => ['label' => 'Open approval requests', 'values' => ['int:0-50'], 'server' => 'approval_max_open_per_workspace',
            'text' => 'The most requests that an agent in this workspace may leave waiting for your answer. The next one is refused. No limit turns the rule off for this workspace.'],
        'approvalExpiry'  => ['label' => 'Days before a request expires', 'values' => ['int:0-365'], 'server' => 'approval_expiry_days',
            'text' => 'A request that nobody answers for this many days ends as Expired and nothing is done. Zero means it never expires.'],
        // OPENCODE_V2_AGENT.md (#1406). Shown only for an OpenCode 2 workspace (rows()). 0 turns the notice off for this workspace.
        'modelWaitWarn'   => ['label' => 'Warn when a model gives no answer', 'values' => ['int:0-240'], 'server' => 'oc2_model_wait_minutes',
            'text' => 'How many minutes an OpenCode 2 model may give no answer before the Activity tray shows a notice. Off turns the notice off for this workspace.'],
        // NOTICE_TRAY_SETTINGS.md (#1311): what the Activity tray shows for this workspace. Person-only. They form the section "Activity tray" of the dialog.
        // A hidden row is still stored and in the event ledger. A helper follows the workspace that started it unless it has its own value.
        'trayScope'       => ['label' => 'The Activity tray shows', 'values' => ['needs_me', 'all'], 'server' => 'tray_scope',
            'text' => 'Only what needs me shows approvals, secret requests, urgent warnings and the tasks that you start in the page, until they end well. Everything else of this workspace goes to the event list only. A choice in a line below is an exception.'],
        'trayAgentChanges' => ['label' => 'Changes made by agents', 'values' => ['show', 'settings', 'hide'], 'server' => 'tray_agent_changes',
            'text' => 'A line each time an agent in this workspace changes something through the plugin tools. The full list is always in the record of agent actions. What an agent does to a workspace that is not its own helper has its own choice.'],
        'trayCross'       => ['label' => 'Agent actions on other workspaces', 'values' => ['show', 'follow'], 'server' => 'tray_agent_cross_workspace',
            'text' => 'An agent in this workspace typed into or stopped a workspace that is not its own helper. These stay in the event history in every case. Show always draws the line. Same as Changes made by agents uses that choice.'],
        'trayNotebook'    => ['label' => 'Notebook updates by agents', 'values' => ['all', 'needs_you', 'none'], 'server' => 'tray_notebook_updates',
            'text' => 'A line with an Open note button when an agent in this workspace creates or changes a note. Only items that need me shows questions and requests addressed to you.'],
        'trayJobs'        => ['label' => 'Background jobs', 'values' => ['show', 'problems', 'hide'], 'server' => 'tray_background_jobs',
            'text' => 'One line for each background job of this workspace. Only problems shows a job that failed, timed out or was interrupted.'],
        'trayContinues'   => ['label' => 'Continues and wake-ups', 'values' => ['show', 'problems', 'hide'], 'server' => 'tray_continues',
            'text' => 'A line when the plugin types Continue into this workspace. Only problems shows a missed or dropped wake-up and a workspace that stopped again.'],
        'trayQuota'       => ['label' => 'Usage-limit holds', 'values' => ['show', 'problems', 'hide'], 'server' => 'tray_quota_holds',
            'text' => 'A line when messages for this workspace wait because the agent reached its usage limit, and when they are delivered or dropped.'],
        'trayRelay'       => ['label' => 'Relay messages waiting', 'values' => ['show', 'hide'], 'server' => 'tray_relay_waiting',
            'text' => 'A line when a Relay message waits for this busy workspace. Hide keeps the message in the queue; it is delivered as before. A message that waits behind an open menu, and a Continue that you must send with Enter, always show.'],
        'trayHelpers'     => ['label' => 'Helper workspaces', 'values' => ['show', 'problems', 'hide'], 'server' => 'tray_helpers',
            'text' => 'A line when a sub-agent that this workspace started is closed or passes its time limit.'],
        'trayGuard'       => ['label' => 'Routine protection records', 'values' => ['show', 'daily', 'hide'], 'server' => 'tray_guard_routine',
            'text' => 'A line when a protection did its job in this workspace. Daily summary shows one line a day with the count.'],
    ];

    /** The names of the rows of the dialog section "Activity tray". */
    public const TRAY_NAMES = ['trayScope', 'trayAgentChanges', 'trayCross', 'trayNotebook', 'trayJobs', 'trayContinues', 'trayQuota', 'trayRelay', 'trayHelpers', 'trayGuard'];

    /** @return list<string> */
    public static function names(): array { return array_keys(self::SPEC); }

    /** True when $value is allowed for $name (not the word default). @param mixed $value */
    public static function valueAllowed(string $name, $value): bool {
        if (!isset(self::SPEC[$name]) || !is_scalar($value)) return false;
        $v = strtolower(trim((string)$value));
        if ($name === 'chatTheme') return $v === 'unraid' || (ChatThemesService::normaliseChoice($v) === $v && $v !== 'unraid');
        foreach (self::SPEC[$name]['values'] as $allowed) {
            if (strpos($allowed, 'int:') === 0) {
                [$lo, $hi] = array_map('intval', explode('-', substr($allowed, 4)));
                if (preg_match('/^\d{1,5}$/D', $v) === 1 && (int)$v >= $lo && (int)$v <= $hi) return true;
            } elseif ($v === $allowed) {
                return true;
            }
        }
        return false;
    }

    /** The clean stored value of an allowed value. @param mixed $value */
    private static function clean(string $name, $value): string {
        $v = strtolower(trim((string)$value));
        return preg_match('/^\d+$/D', $v) === 1 ? (string)(int)$v : $v;
    }

    /**
     * The overrides of one record: name => value. A name or a value that is not allowed is left out.
     * @param array<string,mixed> $record
     * @return array<string,string>
     */
    public static function of(array $record): array {
        $out = [];
        if (!is_array($record['overrides'] ?? null)) return $out;
        foreach ($record['overrides'] as $name => $value) {
            if (is_string($name) && self::valueAllowed($name, $value)) $out[$name] = self::clean($name, $value);
        }
        return $out;
    }

    /**
     * Check a map that a person sent. 'default' or an empty value removes an override. Returns [clean map, error or null].
     * @param mixed $raw
     * @return array{0:array<string,string>,1:?string}
     */
    public static function validate($raw): array {
        if (!is_array($raw)) return [[], 'overrides must be an object of name => value.'];
        $out = [];
        foreach ($raw as $name => $value) {
            if (!is_string($name) || !isset(self::SPEC[$name])) return [[], 'Unknown setting: ' . (is_string($name) ? substr($name, 0, 40) : '?') . '.'];
            $v = is_scalar($value) ? strtolower(trim((string)$value)) : '';
            if ($v === '' || $v === 'default') continue;
            if (!self::valueAllowed($name, $v)) return [[], 'The value of ' . self::SPEC[$name]['label'] . ' is not allowed.'];
            $out[$name] = self::clean($name, $v);
        }
        return [$out, null];
    }

    /**
     * One tray record and one ledger event for ONE changed override of a workspace (value: default or a value). A person made
     * the change in the dialog "Rights and protections". Best effort: never throws.
     */
    public static function recordChange(string $workspaceId, string $name, string $from, string $to): void {
        try {
            $spec = self::SPEC[$name] ?? null;
            if ($spec === null) return;
            $ws = SpawnService::findRecord($workspaceId);
            $wsName = $ws !== null ? trim((string)($ws['name'] ?? '')) : '';
            if ($wsName === '') $wsName = $workspaceId;
            $words = static fn(string $v): string => $v === 'default' ? 'the server default' : (self::VALUE_WORDS[$name][$v] ?? $v);
            $title = $spec['label'] . ' changed for a workspace';
            $detail = $spec['label'] . ' is now ' . $words($to) . ' for this workspace (was ' . $words($from) . '). Changed by a person in the workspace menu, Rights and protections.';
            if (class_exists(EventLedger::class)) {
                EventLedger::append('setting.changed', ['workspaceId' => $workspaceId], "$title: $wsName", ['setting' => 'workspace.' . $name, 'workspaceId' => $workspaceId, 'from' => $words($from), 'to' => $words($to), 'by' => 'a person on the Settings page']);
            }
            if (class_exists(ActivityService::class)) {
                $opId = 'wsover_' . preg_replace('/[^A-Za-z0-9]/', '', $workspaceId) . '_' . bin2hex(random_bytes(3));
                ActivityService::register($opId, 'admin', $title, ['meta' => [
                    'tool' => 'workspace_override', 'kind' => 'record', 'workspaceId' => $workspaceId,
                    'by' => ['agentName' => 'You', 'workspaceName' => $wsName],
                ]]);
                ActivityService::finish($opId, $detail);
            }
        } catch (\Throwable $e) {
            if (class_exists(LogService::class)) LogService::log('workspace override record failed: ' . $e->getMessage(), LogService::LOG_WARN, 'WorkspaceOverrides');
        }
    }

    /** @return array<string,mixed> the plugin config, [] when it cannot be read */
    private static function config(?array $config): array {
        if ($config !== null) return $config;
        try { return ConfigService::getConfig(); } catch (\Throwable $e) { return []; }
    }

    /**
     * The level of the plugin management tools for one record. The server switch `admin_tools_enabled` off gives `off`
     * whatever the override says (an override never turns the tools on when the server switch is off). A workspace
     * with no override gets the server value: `full` when the switch is on.
     * @param array<string,mixed> $record
     */
    public static function adminLevel(array $record, ?array $config = null): string {
        $config = self::config($config);
        if ((string)($config['admin_tools_enabled'] ?? '0') !== '1') return 'off';
        $o = self::of($record)['adminTools'] ?? 'full';
        return in_array($o, self::ADMIN_LEVELS, true) ? $o : 'full';
    }

    /**
     * Who may use a cross-workspace right on a record. `$right` is screenRead or screenType.
     * Returns on, parent or off. The server default is `screen_*_default` (default on, today's behaviour).
     * @param array<string,mixed> $record
     */
    public static function right(array $record, string $right, ?array $config = null): string {
        $config = self::config($config);
        $key = $right === 'screenType' ? 'screen_type_default' : 'screen_read_default';
        $server = (string)($config[$key] ?? '1') === '0' ? 'off' : 'on';
        $o = self::of($record)[$right] ?? null;
        if ($o === null) return $server;
        return $o;
    }

    /**
     * May the workspace $callerId use $right on $record? A person (empty caller) always may. The workspace itself always may.
     * "parent" lets the workspace named in `spawn.parent` or `createdBy`.
     * @param array<string,mixed> $record
     */
    public static function mayReach(array $record, string $callerId, string $right, ?array $config = null): bool {
        if ($callerId === '' || $callerId === (string)($record['id'] ?? '')) return true;
        $mode = self::right($record, $right, $config);
        if ($mode === 'on') return true;
        if ($mode === 'off') return false;
        $parent = (string)(is_array($record['spawn'] ?? null) ? ($record['spawn']['parent'] ?? '') : '');
        if ($parent === '') $parent = (string)($record['createdBy'] ?? '');
        return $parent !== '' && $parent === $callerId;
    }

    /**
     * May this record start sub-agents? Without an override the server switch decides. An override of Off turns it off for this
     * workspace. An override of On turns it on for this workspace when the server switch is off: only a person writes it,
     * and the person chose it for this one workspace (V4 of the review: one orchestrator, many helpers).
     * @param array<string,mixed> $record
     */
    public static function mayStartSubAgents(array $record, bool $serverOn): bool {
        $o = self::of($record)['spawn'] ?? 'default';
        if ($o === 'off') return false;
        if ($o === 'on') return true;
        return $serverOn;
    }

    /**
     * The limit of running sub-agents for one record: the override, never more than the server limit for the whole server
     * ($serverTotal) and, when it is lower than the per-workspace server value, the override.
     * @param array<string,mixed> $record
     */
    public static function spawnMaxChildren(array $record, int $serverChildren, int $serverTotal): int {
        $o = self::of($record)['spawnMax'] ?? null;
        $n = $o !== null ? (int)$o : $serverChildren;
        return max(1, min($n, $serverTotal));
    }

    /**
     * Does automatic continue apply to this record? $kind is continueRestart or continueError. The only override is Never (off);
     * the server setting still has to allow it. (Forcing it On for one workspace is not built: see the spec.)
     * @param array<string,mixed> $record
     */
    public static function continueAllowed(array $record, string $kind): bool {
        return (self::of($record)[$kind] ?? 'default') !== 'off';
    }

    /**
     * The nudger that the restart paths use instead of TmuxService::submitContinueNudge (S7): it types nothing into a workspace
     * whose override continueRestart is off. The call shape is the same as the nudger's: agent id, session id.
     * @return array<string,mixed>
     */
    public static function restartContinueNudge(string $agentId, string $sessionId, string $cause = 'restart'): array {
        try {
            foreach ((ConfigService::getWorkspaces()['sessions'] ?? []) as $w) {
                if (is_array($w) && (string)($w['id'] ?? '') === $sessionId) {
                    if (!self::continueAllowed($w, 'continueRestart')) {
                        return ['status' => 'skipped', 'reason' => 'override-off', 'message' => 'A person turned off Continue after a restart for this workspace.'];
                    }
                    break;
                }
            }
        } catch (\Throwable $e) { /* the server setting decided already */ }
        // QUOTA_INJECTION_HOLD.md: the supervisor and the home backup call this after they relaunch workspaces. That is automatic input,
        // so it waits at a usage limit. (Restart and resume of a person goes through TerminalHandler::nudgeWithRetryLadder.)
        return TmuxService::submitContinueNudge($agentId, $sessionId, $cause);
    }
    /**
     * May this workspace move to another server? The server switch `move_enabled` is the master: off gives false whatever the
     * override says. An override of off turns it off for this workspace. Only a person writes the override.
     * @param array<string,mixed> $record
     */
    /** #1228: 'on' or 'off' for the OpenCode 2 session tabs of one workspace: its override, else the server default (Off). @param array<string,mixed> $record */
    public static function opencode2TabsMode(array $record, ?array $config = null): string {
        $over = self::of($record)['opencode2SessionTabs'] ?? '';
        if ($over === 'on' || $over === 'off') return $over;
        $config = self::config($config);
        return (string)($config['opencode2_session_tabs'] ?? 'off') === 'on' ? 'on' : 'off';
    }

    /** The server value of "Relay messages when the agent works": 'now' (the default) or 'wait'. @param array<string,mixed> $config */
    public static function serverRelaySendMode(array $config): string {
        return array_key_exists('relay_send_mode', $config) ? ((string)$config['relay_send_mode'] === 'now' ? 'now' : 'wait') : 'now';
    }

    /** 'now' or 'wait' for the Relay notices of one workspace: its override, else the server default. @param array<string,mixed> $record */
    public static function relaySendMode(array $record, ?array $config = null): string {
        $over = self::of($record)['relaySendMode'] ?? '';
        if ($over === 'now' || $over === 'wait') return $over;
        return self::serverRelaySendMode(self::config($config));
    }

    /** The server value of "Relay messages in the terminal": 'text' (the default) or 'notice'. @param array<string,mixed> $config */
    public static function serverRelayMessageText(array $config): string {
        return (string)($config['relay_message_text'] ?? 'text') === 'text' ? 'text' : 'notice';
    }

    /** 'text' or 'notice' for the Relay messages of one workspace: its override, else the server value. @param array<string,mixed> $record */
    public static function relayMessageText(array $record, ?array $config = null): string {
        $over = self::of($record)['relayMessageText'] ?? '';
        if ($over === 'text' || $over === 'notice') return $over;
        return self::serverRelayMessageText(self::config($config));
    }

    /** The server value of "Notices to all workspaces". @param array<string,mixed> $config */
    public static function serverRelayNotifyAll(array $config): bool {
        return (string)($config['relay_notify_all'] ?? '1') === '1';
    }

    /** The own choice of one workspace for "Notices to all workspaces": 'on', 'off' or ''. @param array<string,mixed> $record */
    public static function relayNotifyAllOverride(array $record): string {
        $over = self::of($record)['relayNotifyAll'] ?? '';
        return $over === 'on' || $over === 'off' ? $over : '';
    }

    /** #1514: whether the page shows the short line above the terminal of one workspace: its own choice, else the server value (Off). @param array<string,mixed> $record */
    public static function terminalNoticeLine(array $record, ?array $config = null): bool {
        $over = self::of($record)['terminalNoticeLine'] ?? '';
        if ($over === 'on' || $over === 'off') return $over === 'on';
        return (string)(self::config($config)['terminal_notice_line'] ?? '0') === '1';
    }

    /** The server value of "When the agent works": 'now' (the default) or 'wait'. A bad value reads as 'wait'. @param array<string,mixed> $config */
    public static function serverChatSendMode(array $config): string {
        return array_key_exists('chat_send_mode', $config) ? ((string)$config['chat_send_mode'] === 'now' ? 'now' : 'wait') : 'now';
    }

    /** WEB_CHAT_SEND_WHILE_WORKING.md: 'now' or 'wait' for one workspace: its override, else the server default. @param array<string,mixed> $record */
    public static function chatSendMode(array $record, ?array $config = null): string {
        $over = self::of($record)['chatSendMode'] ?? '';
        if ($over === 'now' || $over === 'wait') return $over;
        return self::serverChatSendMode(self::config($config));
    }

    public static function moveAllowed(array $record, ?array $config = null): bool {
        $config = self::config($config);
        if ((string)($config['move_enabled'] ?? '1') === '0') return false;
        return (self::of($record)['move'] ?? 'default') !== 'off';
    }

    /** Words for the values, for the dialog. name => value => words. */
    private const VALUE_WORDS = [
        'adminTools'      => ['full' => 'Read and change', 'read' => 'Read only', 'off' => 'Off'],
        'codexToolQuestions' => ['changes' => 'For changes only', 'always' => 'Always', 'never' => 'Never'],
        'screenRead'      => ['on' => 'On', 'parent' => 'Only the workspace that started it', 'off' => 'Off'],
        'screenType'      => ['on' => 'On', 'parent' => 'Only the workspace that started it', 'off' => 'Off'],
        'spawn'           => ['on' => 'On', 'off' => 'Off'],
        'commandLevel'    => HelperCommandLevel::WORDS,
        'chatCommandLevel' => ChatCommandPolicy::WORDS,
        'chatHideSecrets' => ChatSecretPolicy::WORDS,
        'chatSendMode'    => ['now' => 'Send at once', 'wait' => 'Wait until the agent is ready'],
        'relaySendMode'   => ['now' => 'Send at once', 'wait' => 'Wait until the agent is ready'],
        'relayMessageText' => ['text' => 'The text of the message', 'notice' => 'Only a notice'],
        'relayNotifyAll' => ['on' => 'On', 'off' => 'Off'],
        'waitingTasks' => ['never' => 'Never', 'ask' => 'Ask me', 'night' => 'At night, when idle'],
        'terminalNoticeLine' => ['on' => 'On', 'off' => 'Off'],
        'opencode2SessionTabs' => ['on' => 'On', 'off' => 'Off'],
        'continueRestart' => ['off' => 'Never'],
        'continueError'   => ['off' => 'Never'],
        'move'            => ['on' => 'On', 'off' => 'Off'],
        'secretRequest'   => ['on' => 'On', 'off' => 'Off'],
        'quotaHold'       => ['on' => 'On', 'off' => 'Off'],
        'approvalMax'     => ['0' => 'No limit'],
        'approvalExpiry'  => ['0' => 'Never expires'],
        'modelWaitWarn'   => ['0' => 'Off'],
        'trayScope'       => ['needs_me' => 'Only what needs me', 'all' => 'All activity'],
        'trayAgentChanges' => ['show' => 'Show', 'settings' => 'Only settings and protections', 'hide' => 'Hide'],
        'trayCross'       => ['show' => 'Show', 'follow' => 'Same as Changes made by agents'],
        'trayNotebook'    => ['all' => 'All changes', 'needs_you' => 'Only items that need me', 'none' => 'None'],
        'trayJobs'        => ['show' => 'Show', 'problems' => 'Only problems', 'hide' => 'Hide'],
        'trayContinues'   => ['show' => 'Show', 'problems' => 'Only problems', 'hide' => 'Hide'],
        'trayQuota'       => ['show' => 'Show', 'problems' => 'Only problems', 'hide' => 'Hide'],
        'trayRelay'       => ['show' => 'Show', 'hide' => 'Hide'],
        'trayHelpers'     => ['show' => 'Show', 'problems' => 'Only problems', 'hide' => 'Hide'],
        'trayGuard'       => ['show' => 'Show', 'daily' => 'Daily summary', 'hide' => 'Hide'],
    ];

    /**
     * What the dialog "Rights and protections" needs for the rows of #1005: for each override the label, the help text, the
     * choices, the stored choice and the words for "use the server default" with the value the server has now.
     * @param array<string,mixed> $record
     * @return list<array<string,mixed>>
     */
    public static function rows(array $record, ?array $config = null): array {
        $config = self::config($config);
        $stored = self::of($record);
        $cfgNum = static fn(string $k, string $d): string => (string)($config[$k] ?? $d);
        /** @var array<string,string> $server */
        $server = [
            'adminTools' => (string)($config['admin_tools_enabled'] ?? '0') === '1' ? 'Read and change' : 'Off (the server switch is off)',
            'codexToolQuestions' => ['changes' => 'For changes only', 'always' => 'Always', 'never' => 'Never'][CodexToolQuestions::serverChoice($config)],
            'screenRead' => $cfgNum('screen_read_default', '1') === '0' ? 'Off' : 'On',
            'screenType' => $cfgNum('screen_type_default', '1') === '0' ? 'Off' : 'On',
            'spawn' => $cfgNum('spawn_enabled', '0') === '1' ? 'On' : 'Off',
            'spawnMax' => $cfgNum('spawn_max_children', '8'),
            'commandLevel' => HelperCommandLevel::WORDS[HelperCommandLevel::serverLevel($config)],
            'chatCommandLevel' => ChatCommandPolicy::WORDS[ChatCommandPolicy::serverLevel($config)],
            'chatHideSecrets' => ChatSecretPolicy::WORDS[ChatSecretPolicy::serverLevel($config)],
            'chatSendMode' => self::VALUE_WORDS['chatSendMode'][self::serverChatSendMode($config)],
            'chatTheme' => self::themeLabel((string)($config['chat_theme'] ?? 'unraid')),
            'relaySendMode' => self::VALUE_WORDS['relaySendMode'][self::serverRelaySendMode($config)],
            'relayMessageText' => self::VALUE_WORDS['relayMessageText'][self::serverRelayMessageText($config)],
            'relayNotifyAll' => self::serverRelayNotifyAll($config) ? 'On' : 'Off',
            'waitingTasks' => ['never' => 'Never', 'ask' => 'Ask me', 'night' => 'At night, when idle'][$cfgNum('when_stopped_ask', 'ask')] ?? 'Ask me',
            'terminalNoticeLine' => $cfgNum('terminal_notice_line', '0') === '1' ? 'On' : 'Off',
            'continueRestart' => $cfgNum('auto_continue_on_restart', '1') === '0' ? 'Off' : 'On',
            'move' => $cfgNum('move_enabled', '1') === '0' ? 'Off' : 'On',
            'secretRequest' => $cfgNum('secret_request_enabled', '1') === '0' ? 'Off' : 'On',
            'quotaHold' => $cfgNum('quota_injection_hold', '1') === '0' ? 'Off' : 'On',
            'continueError' => ucfirst(str_replace('recommended', 'recommended agents', $cfgNum('transient_error_continue', 'recommended'))),
            'backgroundJobs' => $cfgNum('background_jobs_enabled', '1') === '1' ? 'On' : 'Off',
            'backgroundJobsCI' => $cfgNum('background_jobs_ci_enabled', '0') === '1' ? 'On' : 'Off',
            'backgroundJobsQuoteLine' => $cfgNum('background_jobs_quote_line', '1') === '1' ? 'On' : 'Off',
            'backgroundJobsStopAtLogCap' => $cfgNum('background_jobs_stop_at_log_cap', '0') === '1' ? 'On' : 'Off',
            'backgroundJobsStopOnClose' => $cfgNum('background_jobs_stop_on_close', '1') === '1' ? 'On' : 'Off',
            'backgroundJobsBlockFinish' => $cfgNum('background_jobs_block_finish', '1') === '1' ? 'On' : 'Off',
            'backgroundJobsParentNotices' => $cfgNum('background_jobs_allow_parent_notices', '0') === '1' ? 'On' : 'Off',
            'backgroundJobsVoiceNotices' => $cfgNum('background_jobs_voice_notices', '0') === '1' ? 'On' : 'Off',
            'backgroundJobsMaxTotal' => $cfgNum('background_jobs_max_total', '16'),
            'backgroundJobsMaxPerWorkspace' => $cfgNum('background_jobs_max_per_workspace', '4'),
            'backgroundJobsDefaultTimeout' => $cfgNum('background_jobs_default_timeout_minutes', '30'),
            'backgroundJobsMaxTimeout' => $cfgNum('background_jobs_max_timeout_minutes', '120'),
            'backgroundJobsMaxLogMb' => (string)intdiv((int)$cfgNum('background_jobs_max_log_bytes', '20971520'), 1048576),
            'backgroundJobsRetention' => $cfgNum('background_jobs_retention_days', '7'),
            'backgroundJobsNoticeInterval' => $cfgNum('background_jobs_notice_interval_seconds', '30'),
            'backgroundJobsMaxRegex' => $cfgNum('background_jobs_max_regex_chars', '256'),
            'backgroundJobsRegexBudget' => $cfgNum('background_jobs_regex_budget_ms', '10'),
            'backgroundJobsCiLockDeadline' => $cfgNum('background_jobs_ci_lock_deadline_minutes', '30'),
            'opencode2SessionTabs' => $cfgNum('opencode2_session_tabs', 'off') === 'on' ? 'On' : 'Off',
            'approvalMax' => $cfgNum('approval_max_open_per_workspace', '5') === '0' ? 'No limit' : $cfgNum('approval_max_open_per_workspace', '5'),
            'modelWaitWarn' => $cfgNum('oc2_model_wait_minutes', '5') === '0' ? 'Off' : $cfgNum('oc2_model_wait_minutes', '5') . ' minutes',
            'approvalExpiry' => $cfgNum('approval_expiry_days', '7') === '0' ? 'Never expires' : $cfgNum('approval_expiry_days', '7') . ' days',
        ];
        // NOTICE_TRAY_SETTINGS.md (#1311): the words of the server default of each Activity tray row, and, for a helper, of the value
        // that it takes from the workspace that started it.
        $groupOf = [];
        foreach (TrayVisibility::GROUPS as $g => $def) { if ($def['override'] !== null) $groupOf[$def['override']] = $g; }
        $groupOf[TrayVisibility::CROSS['override']] = 'agent_cross';
        $groupOf[TrayVisibility::SCOPE['override']] = 'scope';
        foreach ($groupOf as $name => $g) {
            $words = static fn(string $v): string => self::VALUE_WORDS[$name][$v] ?? $v;
            // `auto` follows the choice above; the words say what that means now.
            $follows = $g !== 'scope' && TrayVisibility::serverMode($g, $config, true) === 'auto' && TrayVisibility::onlyNeedsMe($config);
            $server[$name] = $follows ? 'Only what needs me' : $words(TrayVisibility::serverMode($g, $config));
        }
        $rows = [];
        foreach (self::SPEC as $name => $spec) {
            if (in_array($name, ['opencode2SessionTabs', 'modelWaitWarn'], true) && (string)($record['agentId'] ?? '') !== 'opencode2') continue;
            if ($name === 'codexToolQuestions' && (string)($record['agentId'] ?? '') !== 'codex-cli') continue;
            $options = []; $range = null;
            $values = $spec['values'];
            if ($name === 'chatTheme') {
                $values = array_map(static fn(array $profile): string => strncmp($profile['id'], 't', 1) === 0 ? 'own:' . $profile['id'] : $profile['id'], ChatThemesService::allProfiles());
                $options[] = ['value' => 'unraid', 'label' => 'Follow Unraid'];
            }
            foreach ($values as $v) {
                if ($name === 'chatTheme') {
                    $profile = ChatThemesService::getProfile($v);
                    if ($profile !== null) $options[] = ['value' => $v, 'label' => $profile['name']];
                    continue;
                }
                if (strpos($v, 'int:') === 0) {
                    [$lo, $hi] = array_map('intval', explode('-', substr($v, 4)));
                    if ($hi - $lo <= 100) {
                        for ($i = $lo; $i <= $hi; $i++) $options[] = ['value' => (string)$i, 'label' => $i === 0 && isset(self::VALUE_WORDS[$name]['0']) ? self::VALUE_WORDS[$name]['0'] : (string)$i];
                    } else $range = ['min' => $lo, 'max' => $hi, 'inputType' => 'number'];
                } else {
                    $options[] = ['value' => $v, 'label' => self::VALUE_WORDS[$name][$v] ?? $v];
                }
            }
            $row = ['name' => $name, 'label' => $spec['label'], 'text' => $spec['text'], 'current' => $stored[$name] ?? 'default',
                'defaultLabel' => 'Use the server default (' . $server[$name] . ')', 'options' => $options];
            if ($name === 'chatTheme') $row['defaultLabel'] = 'Use the server setting (' . $server[$name] . ')';
            if ($range !== null) $row += $range;
            if (in_array($name, self::TRAY_NAMES, true)) {
                $row['section'] = 'Activity tray';
                $id = (string)($record['id'] ?? '');
                if (!isset($stored[$name]) && $id !== '' && isset($groupOf[$name])) {
                    $eff = TrayVisibility::modeFor($groupOf[$name], $id, $config);
                    if ($eff !== TrayVisibility::serverMode($groupOf[$name], $config)) {
                        $row['defaultLabel'] = 'Use the setting of the workspace that started it (' . (self::VALUE_WORDS[$name][$eff] ?? $eff) . ')';
                    }
                }
            }
            $rows[] = $row;
        }
        return $rows;
    }

    /** Name shown beside "Use the server setting" for a saved chat theme. */
    private static function themeLabel(string $choice): string {
        if ($choice === 'unraid') return 'Follow Unraid';
        return ChatThemesService::getProfile($choice)['name'] ?? 'Follow Unraid';
    }

    /** The two chat activity protections use the same trusted per-workspace guard record as other chat allowances. */
    public static function chatActivitySettings(array $record, ?array $config = null): array
    {
        $effective = GuardPolicy::effectiveForLaunch($record, $config);
        return [
            'output' => ($effective['chatActivityOutput'] ?? false) === true,
            'thoughts' => ($effective['chatActivityThoughts'] ?? false) === true,
        ];
    }
}
