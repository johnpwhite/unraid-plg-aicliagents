<?php
/**
 * <module_context>
 *     <name>ProtectionChangeRecorder</name>
 *     <description>One diff-and-record step for the server-wide protections and limits (docs/specs/
 *     ACTIVITY_TRAY.md, 2026-11-16 note, issue #999). ConfigService::saveConfig() calls it after each
 *     successful write. For each key of KEYS whose value really changed, it writes one `setting.changed`
 *     ledger event and one finished Activity tray record that says old and new value and who changed it.</description>
 *     <dependencies>EventLedger, ActivityService, EventActor, LogService (all optional and guarded).</dependencies>
 *     <constraints>Best effort: never throws, never fails a save. A key whose name looks like a secret shows
 *     no value, old or new. An unchanged value or a key that is not in KEYS writes nothing.</constraints>
 * </module_context>
 */

namespace AICliAgents\Services;

final class ProtectionChangeRecorder {

    /**
     * The protections and limits that a change records. key => label for the sentence in the tray.
     * A new protection or limit key in the plugin config is added here (guard test:
     * ProtectionChangeRecorderTest::testEveryKeyIsAConfigKeyWithALabel).
     */
    public const KEYS = [
        // Share guard (SHFS_RECURSIVE_READ_GUARD.md).
        'shfs_guard'                    => 'Share guard',
        'guard_shell'                   => 'Share guard: shell wrappers',
        'guard_hooks'                   => 'Share guard: agent hooks',
        'guard_view_helpers'            => 'Share guard: view helpers',
        'guard_view_parents'            => 'Share guard: parent folders',
        'guard_view_ssh'                => 'Share guard: ssh',
        'guard_view_docker'             => 'Share guard: docker',
        'guard_view_caps'               => 'Share guard: capabilities',
        'guard_view_pidns'              => 'Share guard: separate process list',
        'guard_view_parent_checkout'             => 'Share guard: parent checkout read-only',
        'guard_hide_credentials_helpers' => 'Hide credentials from sub-agents',
        'guard_helper_secrets'          => 'Keep shared secrets from helpers',
        'chat_permission_answers'       => 'Allow permission answers from chat',
        'chat_allow_stop'               => 'Allow Stop from chat',
        'chat_confirm_stop'             => 'Confirm Stop in chat',
        'chat_allow_model'              => 'Allow model change from chat',
        'chat_command_level'            => 'Slash commands from chat',
        'chat_hide_level'             => 'Hide passwords and keys in the chat',
        'chat_send_mode'                => 'When the agent works',
        'relay_send_mode'               => 'Relay messages when the agent works',
        'relay_message_text'            => 'Relay messages in the terminal',
        'relay_notify_all'              => 'Notices to all workspaces',
        'chat_confirm_commands'         => 'Confirm commands that clear or end a conversation',
        'chat_claude_events'            => 'Live activity from Claude Code hooks',
        'chat_pictures'                 => 'Show pictures in chat',
        'chat_picture_files'            => 'Show picture files from the workspace folder',
        'chat_agent_pictures'           => 'Show pictures that the agent read or made',
        'chat_activity_output'          => 'Show the output of commands',
        'chat_activity_thoughts'        => 'Show thoughts',
        'chat_question_answers'         => 'Answer questions of the agent from chat',
        'chat_allow_files'              => 'Add pictures and files from chat',
        'chat_files_keep_days'          => 'Remove files sent from chat after',
        'chat_engine_default'           => 'Chat engine',
        'hub_secret_launcher'           => 'Keep Config Hub secrets out of shared agent files',
        'guard_allow_git_index'         => 'Allow git index reads through the guard',
        // BOOT_DISK_SPACE.md R8 (#1203).
        'boot_write_limit_pct'          => 'Boot disk write limit (percent)',
        // APPROVAL_LIMITS.md (#1321).
        'approval_max_open_per_workspace' => 'Open approval requests for each workspace',
        'approval_expiry_days'          => 'Days before an unanswered approval request expires',
        'oc2_model_wait_minutes'        => 'Warn when a model gives no answer (minutes)',
        'oc2_failed_runs_notice'        => 'Notice after this many failed scheduled runs',
        // RELAY_NOTICE_WORDING.md (#1082): a direct message mode and custom typed notice.
        'relay_dm_mode'                 => 'Relay direct-message handling',
        'relay_dm_act_custom'           => 'Relay direct-message notice text',
        // SECRET_GUARD.md (#1017).
        'secret_mcp_only'               => 'Vault secrets stay out of agent shells',
        'secret_snapshot_redaction'     => 'Remove secrets from saved agent files',
        'secret_live_sweep'             => 'Sweep live homes for secrets',
        'secret_sweep_interval_minutes' => 'Secret sweep interval (minutes)',
        'secret_sweep_limit_seconds'    => 'Secret sweep time limit (seconds)',
        // SECRET_GUARD.md "Sweep speed" (#1214).
        'secret_sweep_speed'            => 'Secret sweep speed',
        'secret_sweep_file_budget'      => 'Secret sweep files per run',
        'secret_sweep_offpeak_start'    => 'Secret sweep off-peak start (hour)',
        'secret_sweep_offpeak_end'      => 'Secret sweep off-peak end (hour)',
        'secret_snapshot_limit_seconds' => 'Secret check time limit (saves and backups)',
        // Confirmations (UX_SAFETY_AND_RECOVERY.md).
        'confirm_close_busy'           => 'Ask before closing a busy workspace',
        // Agent installers (NON_NPM_INSTALLER.md, #996).
        'auto_update_script_agents'    => 'Automatic updates for script-installed agents',
        // Agent tools and agent write rights.
        'admin_tools_enabled'           => 'Plugin management tools for agents',
        'codex_tool_questions'          => 'Codex questions before plugin tools',
        // Sub-agent workspaces (AGENT_SPAWN_WORKSPACE.md).
        'move_enabled'                  => 'Moving workspaces to another server',
        'move_carry_history'             => 'Carry chat history when a workspace moves',
        'move_keep_days'                 => 'Days to keep the source copy of a moved workspace',
        'move_bandwidth_mbps'            => 'Move bandwidth limit (MB per second)',
        'spawn_enabled'                 => 'Sub-agent workspaces',
        'spawn_max_children'            => 'Sub-agent limit for each parent',
        'spawn_max_total'               => 'Sub-agent limit for the server',
        'low_memory_protect'            => 'Protect the server when memory is low',
        'low_memory_keep_pct'           => 'Free memory to keep (percent)',
        'spawn_max_per_agent'           => 'Sub-agent limit for each agent kind',
        'spawn_close_wait_minutes'      => 'Wait before a sub-agent workspace closes (minutes)',
        'spawn_close_force_minutes'     => 'Hard limit before a reported sub-agent workspace is closed (minutes)',
        'spawn_allow_unattended'        => 'Unattended launch of sub-agents',
        // AGENT_BACKGROUND_JOBS.md (#1076).
        'background_jobs_enabled'                => 'Background jobs',
        'background_jobs_max_total'               => 'Background job limit for the server',
        'background_jobs_max_per_workspace'       => 'Background job limit for a workspace',
        'background_jobs_default_timeout_minutes' => 'Default background job time limit (minutes)',
        'background_jobs_max_timeout_minutes'     => 'Maximum background job time limit (minutes)',
        'background_jobs_max_log_bytes'           => 'Background job log limit (bytes)',
        'background_jobs_retention_days'          => 'Background job retention (days)',
        'background_jobs_notice_interval_seconds' => 'Minimum background job notice interval (seconds)',
        'background_jobs_max_regex_chars'         => 'Maximum background job line pattern length',
        'background_jobs_regex_budget_ms'         => 'Background job line pattern time budget (ms)',
        'background_jobs_stop_at_log_cap'         => 'Stop a background job at the log limit',
        'background_jobs_stop_on_close'           => 'Stop jobs when a workspace closes',
        'background_jobs_block_finish'            => 'Block helper completion while jobs run',
        'background_jobs_allow_parent_notices'    => 'Allow background job notices to a parent',
        'background_jobs_voice_notices'           => 'Speak background job notices',
        'background_jobs_quote_line'              => 'Quote matched output in background job notices',
        'background_jobs_ci_enabled'              => 'Helpers can run CI through their parent',
        'background_jobs_ci_lock_deadline_minutes'=> 'Background job CI lock deadline (minutes)',
        // ChatGPT Remote for Codex (CODEX_REMOTE_APP.md, #974).
        'codex_remote_enabled'          => 'ChatGPT Remote for Codex',
        'codex_remote_show_default'     => 'Show Codex workspaces in ChatGPT Remote',
        'codex_remote_conversations_default' => 'Conversations shown in ChatGPT Remote',
        // This key is also consumed as a list value; LABEL_OVERRIDES keeps the tray text person-friendly.
        'codex_remote_share_default'    => 'codex_remote_share_default',
        'codex_remote_restrict_default' => 'Block extra SSH channels for Remote keys',
        'codex_remote_ip_pin_default'   => 'Restrict Remote keys to an address',
        'codex_remote_ip_pin_addr'      => 'Address list for Remote keys',
        'codex_remote_max_message_bytes' => 'Maximum Remote message size',
        'codex_remote_max_buffer_bytes' => 'Maximum Remote output buffer',
        'codex_remote_stalled_timeout'  => 'Remote stalled-client timeout',
        'codex_remote_setup_timeout'    => 'Remote connection setup timeout',
        'codex_remote_max_connections' => 'Maximum concurrent ChatGPT Remote connections',
        'codex_remote_max_connections_per_device' => 'Maximum concurrent connections for one ChatGPT Remote device',
        'codex_remote_upgrade_stop_default' => 'Upgrade stops Codex workspace servers',
        'codex_remote_upgrade_block_seconds' => 'Block new Codex server starts after an upgrade (seconds)',
        // Script runs (AGENT_RUN_ENTRY_POINT.md).
        'run_enabled'                   => 'Script runs',
        'run_max_concurrent'            => 'Script runs open at one time',
        'run_daily_budget'              => 'Script runs in 24 hours',
        'run_cooldown_hours'            => 'Wait before one key runs again (hours)',
        'run_approval_hours'            => 'Time to approve a script run (hours)',
        'run_max_minutes'               => 'Script run time limit (minutes)',
        'run_keep_open'                 => 'Keep script run workspace open after report',
        'run_keep_open_hours'           => 'Close a script run after its report or time limit (hours)',
        'run_notify_routine'            => 'Notices for script runs',
        'run_stray_sweep'               => 'Stop run-user processes outside a view',
        'run_temp_root'                 => 'Folder for temporary run folders',
        'run_temp_keep_hours'           => 'Time a temporary run folder stays (hours)',
        // SYSLOG_COPY_SETTINGS.md (GitHub #37): where the copy of the system log goes, and how often.
        'syslog_keep_location'          => 'Copy of the system log',
        'syslog_keep_path'              => 'Folder for the system log copy',
        'syslog_keep_interval_s'        => 'Copy the system log every (seconds)',
        // Upload and backups.
        // AGENT_TIMEZONE.md: the zone that every agent process gets as TZ.
        'agent_timezone'                => 'Time zone for agents',
        'upload_max_bytes'              => 'Upload size limit (bytes)',
        'backup_target'                 => 'Backup target',
        'backup_quiesce'                => 'Backup mode',
        'backup_keep'                   => 'Backups to keep',
        'backup_schedule'               => 'Backup schedule',
        'keep_previous_version'         => 'Keep the previous agent version',
        // Automatic continue.
        'auto_continue_on_restart'      => 'Continue after a restart',
        'transient_error_continue'      => 'Continue after a temporary error',
        'transient_error_backoff_minutes' => 'Wait before an automatic continue (minutes)',
        'transient_error_max_continues' => 'Automatic continues for each incident',
        // Voice, Relay, Notebook.
        'voice_enabled'                 => 'Voice',
        'voicemail_max_per_workspace'   => 'Voice mail kept for each workspace',
        'voicemail_max_age_days'        => 'Voice mail age limit (days)',
        'relay_gate_sampling_enabled'   => 'Relay pane samples',
        'quota_injection_hold'          => 'Hold automatic input at a usage limit',
        'notebook_enabled'              => 'Notebook',
        'notebook_allow_prod_secrets'   => 'Production secrets in the Notebook',
        'notebook_change_notices'       => 'Notices about Notebook changes',
        // NOTICE_ROUTING.md (#1310): which notices also go to Unraid. Hiding a notice weakens oversight, so a change is recorded.
        'notice_push_level'             => 'Unraid notifications from this plugin',
        'notice_push_approvals'         => 'Unraid notification when something waits for my approval',
        // NOTICE_TRAY_SETTINGS.md (#1311): what the Activity tray shows. Hiding a row weakens oversight, so a change is recorded.
        'tray_scope'                    => 'Activity tray: what it shows',
        'tray_agent_changes'            => 'Activity tray: changes made by agents',
        'tray_agent_cross_workspace'    => 'Activity tray: agent actions on other workspaces',
        'tray_notebook_updates'         => 'Activity tray: Notebook updates by agents',
        'tray_background_jobs'          => 'Activity tray: background jobs',
        'tray_continues'                => 'Activity tray: continues and schedules',
        'tray_quota_holds'              => 'Activity tray: usage-limit holds',
        'tray_relay_waiting'            => 'Activity tray: Relay messages waiting',
        'tray_helpers'                  => 'Activity tray: helper workspaces',
        'tray_guard_routine'            => 'Activity tray: routine protection records',
        'tray_starts'                   => 'Activity tray: workspace starts',
        'tray_maintenance'              => 'Activity tray: storage and maintenance',
        'tray_remote'                   => 'Activity tray: phone and linked boxes',
        // SETTINGS_2026_11.md (#1005).
        'run_cpu_cores'                 => 'CPU cores of a restricted run',
        'run_memory_gb'                 => 'Memory of a restricted run (GB)',
        'run_max_pids'                  => 'Processes of a restricted run',
        'run_network'                   => 'Network of a restricted run',
        'run_network_allow'             => 'Local addresses a restricted run may reach',
        'spawn_max_minutes'             => 'Time limit for a sub-agent (minutes)',
        'spawn_on_timeout'              => 'When a sub-agent passes its time limit',
        'screen_read_default'           => 'Other agents may read a workspace screen',
        'screen_type_default'           => 'Other agents may type into a workspace',
        'speech_quiet_hours'            => 'Quiet hours for all speech',
        'speech_max_chars'              => 'Longest spoken message (characters)',
        'archive_rule_when'             => 'Archive old conversations',
        'archive_rule_days'             => 'Archive conversations not used for (days)',
        'when_stopped_ask'              => 'Restart workspaces for waiting tasks',
        'when_stopped_first'            => 'Do waiting tasks before the workspaces start',
        'relay_retention_days'          => 'Keep Relay messages for (days)',
        'graduated_retention_days'      => 'Keep old layers after a conversion for (days)',
        'spawn_allowed_agents'          => 'Agents that may run as sub-agents',
        'spawn_allow_nested'            => 'Let a sub-agent start its own sub-agents',
        'spawn_command_level'           => 'Commands a parent may send its sub-agents',
        'guard_extra_folders'           => 'Extra folders for the share guard',
        'extra_allowed_paths'           => 'Extra allowed folders for workspaces',
        'guard_ignore_folders'          => 'Folders the share guard leaves alone',
        'notebook_draft_expiry_enabled' => 'Draft expiry in the Notebook',
        'notebook_saved_searches_enabled' => 'Saved searches in the Notebook',
        'notebook_share_enabled'        => 'Sharing Notebook pages between workspaces',
        'notebook_history_diff_enabled' => 'Revision diff in the Notebook',
        'notebook_draft_expiry_days'    => 'Days before an idle working draft moves to the archive',
        'notebook_preview_mode'         => 'Web previews in the Notebook',
        'notebook_preview_allow'        => 'Web-preview allow-list',
        // FEATURE_SWITCHES.md (#1010): one switch for each non-core feature.
        'relay_enabled'                 => 'Agent Relay',
        'hub_enabled'                   => 'Config Hub',
        'hub_git_enabled'               => 'Config Hub backup in git',
        'wiki_page_enabled'             => 'Wiki page',
        'dictation_enabled'             => 'Dictation',
        'voicemail_enabled'             => 'Voice mail',
        'autocontinue_patterns_enabled' => 'Own continue patterns',
        'scheduled_continue_enabled'    => 'Scheduled wake-ups',
        'quota_detection_enabled'       => 'Usage limit detection',
        'ssh_links_enabled'             => 'Ssh launch links',
        'file_editor_enabled'           => 'File editor',
        'upload_enabled'                => 'Upload',
        'webchat_enabled'               => 'Chat view',
        'phone_full_screen'             => 'Full screen on a phone',
        'favourites_enabled'            => 'Favourites',
        'workspace_bundle_enabled'      => 'Workspace export and import',
        'backup_enabled'                => 'Home backup',
        'boot_cleanup_enabled'          => 'Boot disk clean-up',
        'health_checks_enabled'         => 'Health checks',
        'version_checks_enabled'        => 'Agent version checks',
        'welcome_guide_enabled'         => 'Welcome guide',
        // SECRET_REQUEST.md (#1284).
        'secret_request_enabled'         => 'Agents asking for secrets',
        // STAY_LOGGED_IN.md (#1506).
        'stay_login_days'                => 'Stay logged in',
    ];

    /**
     * FEATURE_SWITCHES.md (#1010): the switches that live in the Relay settings file (settings.json), not in the plugin config.
     * AgentRelayService writes each change through recordChange(). key => label for the tray sentence.
     */
    public const RELAY_FILE_KEYS = [
        'relay_tools_enabled'           => 'Relay tools for agents',
        'relay_http_listener_enabled'   => 'Relay HTTPS listener',
        'relay_peer_links_enabled'      => 'Relay linked boxes',
        'relay_notifications_mirrored'  => 'Relay notification mirror',
    ];

    /** Plain words for the values of a key. key => [value => words]. A flag key reads On or Off. */
    private const WORDS = [
        'notebook_preview_mode' => ['lan' => 'Own network only', 'list' => 'Allow-list only', 'off' => 'Off'],
        'relay_notifications_mirrored' => ['0' => 'Off', '1' => 'On'],
        'relay_dm_mode' => ['act' => 'Act if it fits', 'data' => 'Information only'],
        'quota_injection_hold' => ['0' => 'Off', '1' => 'On'],
        'spawn_command_level' => HelperCommandLevel::WORDS,
        'chat_command_level' => ['all' => 'All', 'safe' => 'Safe commands only', 'none' => 'None'],
        'chat_hide_level' => ChatSecretPolicy::WORDS,
        'chat_send_mode' => ['now' => 'Send at once', 'wait' => 'Wait until the agent is ready'],
        'relay_send_mode' => ['now' => 'Send at once', 'wait' => 'Wait until the agent is ready'],
        'relay_message_text' => ['text' => 'The text of the message', 'notice' => 'Only a notice'],
        'relay_notify_all' => ['1' => 'Every main workspace may send one', '0' => 'Off'],
        'chat_files_keep_days' => ['0' => 'Never', '30' => '30 days', '90' => '90 days', '365' => '1 year'],
        'chat_engine_default' => ['terminal' => 'Terminal', 'acp' => 'Chat mode (ACP)'],
        'codex_tool_questions' => ['changes' => 'For changes only', 'always' => 'Always', 'never' => 'Never'],
        'approval_max_open_per_workspace' => ['0' => 'No limit'],
        'approval_expiry_days' => ['0' => 'Never expires'],
        'oc2_model_wait_minutes' => ['0' => 'Off'],
        'oc2_failed_runs_notice' => ['0' => 'Off'],
        'notebook_change_notices' => ['all' => 'All changes', 'needs_you' => 'Only items that need me', 'none' => 'None'],
        'notice_push_level' => ['urgent_and_needs_me' => 'Urgent and items that need me', 'urgent_only' => 'Urgent only', 'everything' => 'Everything', 'none' => 'None'],
        'tray_scope' => ['needs_me' => 'Only what needs me', 'all' => 'All activity'],
        'tray_agent_changes' => ['auto' => 'As chosen above', 'show' => 'Show', 'settings' => 'Only settings and protections', 'hide' => 'Hide'],
        'tray_agent_cross_workspace' => ['auto' => 'As chosen above', 'show' => 'Show', 'follow' => 'Same as Changes made by agents'],
        'tray_notebook_updates' => ['auto' => 'As chosen above', 'follow' => 'Follow the Notebook setting', 'all' => 'All changes', 'needs_you' => 'Only items that need me', 'none' => 'None'],
        'tray_background_jobs' => ['auto' => 'As chosen above', 'show' => 'Show', 'problems' => 'Only problems', 'hide' => 'Hide'],
        'tray_continues' => ['auto' => 'As chosen above', 'show' => 'Show', 'problems' => 'Only problems', 'hide' => 'Hide'],
        'tray_quota_holds' => ['auto' => 'As chosen above', 'show' => 'Show', 'problems' => 'Only problems', 'hide' => 'Hide'],
        'tray_relay_waiting' => ['auto' => 'As chosen above', 'show' => 'Show', 'hide' => 'Hide'],
        'tray_helpers' => ['auto' => 'As chosen above', 'show' => 'Show', 'problems' => 'Only problems', 'hide' => 'Hide'],
        'tray_guard_routine' => ['auto' => 'As chosen above', 'show' => 'Show', 'daily' => 'Daily summary', 'hide' => 'Hide'],
        'tray_starts' => ['auto' => 'As chosen above', 'slow' => 'Slow or unattended starts', 'failures' => 'Only failures'],
        'tray_maintenance' => ['auto' => 'As chosen above', 'show' => 'Show', 'problems' => 'Only problems'],
        'tray_remote' => ['auto' => 'As chosen above', 'show' => 'Show', 'problems' => 'Only problems', 'hide' => 'Hide'],
        'transient_error_continue' => ['recommended' => 'Recommended agents', 'all' => 'All agents', 'off' => 'Off'],
        'backup_quiesce' => ['cold' => 'Cold (sessions close first)', 'warm' => 'Warm (live copy)'],
        'secret_sweep_speed' => ['low' => 'Low priority, any hour', 'offpeak' => 'Off-peak hours only'],
        'syslog_keep_location' => ['auto' => 'Automatic', 'flash' => 'On the boot disk', 'pool' => 'In a folder on a pool', 'off' => 'No copy'],
    ];

    /** A key whose name looks like a secret never shows a value. */
    private const SECRET_NAME = '/token|secret|password|passwd|credential|api_?key|_key$/i';

    /** Person-facing labels where KEYS also serves a consumer that lists canonical key values. */
    private const LABEL_OVERRIDES = [
        'codex_remote_share_default' => 'Share Codex workspaces with ChatGPT Remote',
    ];

    /** Set by a test: replaces EventActor::current(). */
    public static ?array $actorForTests = null;

    /** Set around a bulk change that has a known source (for example a restore from the Config Hub backup). Named in each record. */
    public static ?string $sourceNote = null;

    /**
     * Record each real change between $old and $new (both are full config arrays; $new holds the stored values).
     * @param array<string,mixed> $old
     * @param array<string,mixed> $new
     * @return list<string> the keys that were recorded
     */
    public static function record(array $old, array $new): array {
        $done = [];
        try {
            foreach (self::KEYS as $key => $label) {
                if (!array_key_exists($key, $new)) continue;
                $from = self::text($old[$key] ?? '');
                $to = self::text($new[$key]);
                if ($from === $to) continue;
                self::recordOne($key, self::LABEL_OVERRIDES[$key] ?? $label, $from, $to);
                $done[] = $key;
            }
        } catch (\Throwable $e) {
            if (class_exists(LogService::class)) {
                LogService::log('protection change record failed: ' . $e->getMessage(), LogService::LOG_WARN, 'ProtectionChangeRecorder');
            }
        }
        return $done;
    }

    /**
     * Record one change of a protection or limit that is NOT a server-wide config key (for example a per-linked-box
     * permission or one device's transport limits). Same ledger event and tray record as record(). Best effort: never throws.
     * Keep $from and $to short, non-secret and safe to show to a person.
     */
    public static function recordChangeLabelled(string $key, string $label, string $from, string $to): void {
        if ($from === $to) return;
        try {
            self::recordOne($key, $label, $from, $to);
        } catch (\Throwable $e) {
            if (class_exists(LogService::class)) {
                LogService::log('protection change record failed: ' . $e->getMessage(), LogService::LOG_WARN, 'ProtectionChangeRecorder');
            }
        }
    }

    /**
     * Record one change of a switch that is not in the plugin config (the Relay settings file). It writes the same tray
     * record as record(). An unchanged value, and a key that is in neither list, write nothing. Best effort: never throws.
     * @param string $from '0' or '1'
     * @param string $to   '0' or '1'
     */
    public static function recordChange(string $key, string $from, string $to): bool {
        $label = self::LABEL_OVERRIDES[$key] ?? self::KEYS[$key] ?? self::RELAY_FILE_KEYS[$key] ?? null;
        if ($label === null || $from === $to) return false;
        try {
            self::recordOne($key, $label, $from, $to);
            return true;
        } catch (\Throwable $e) {
            if (class_exists(LogService::class)) {
                LogService::log('protection change record failed: ' . $e->getMessage(), LogService::LOG_WARN, 'ProtectionChangeRecorder');
            }
            return false;
        }
    }

    private static function text($v): string {
        return is_scalar($v) ? (string)$v : '';
    }

    /** The words that the tray and the ledger show for a value. Never a secret value. */
    public static function show(string $key, string $value): string {
        // The person's custom typed notice is recorded as a change, never copied into the Activity tray.
        if ($key === 'relay_dm_act_custom') return $value === '' ? 'empty' : 'custom wording';
        // A 0/1 switch ABOUT secrets (notebook_allow_prod_secrets) holds no secret: show On or Off.
        $secretGuardSetting = in_array($key, [
            'secret_mcp_only', 'secret_snapshot_redaction', 'secret_live_sweep', 'secret_sweep_interval_minutes',
            'secret_request_enabled', 'secret_sweep_limit_seconds', 'secret_snapshot_limit_seconds',
            'secret_sweep_speed', 'secret_sweep_file_budget', 'secret_sweep_offpeak_start', 'secret_sweep_offpeak_end',
            // #1032: a switch about credentials, not a credential. It showed "(hidden)" in the Activity tray.
            'guard_hide_credentials_helpers', 'guard_helper_secrets', 'hub_secret_launcher',
        ], true);
        if (!$secretGuardSetting && $key !== 'notebook_allow_prod_secrets' && preg_match(self::SECRET_NAME, $key) === 1) return '(hidden)';
        if (isset(self::WORDS[$key][$value])) return self::WORDS[$key][$value];
        if ($value === '') return 'empty';
        if (($value === '0' || $value === '1') && self::isFlag($key)) return $value === '1' ? 'On' : 'Off';
        return strlen($value) > 120 ? substr($value, 0, 117) . '...' : $value;
    }

    private static function isFlag(string $key): bool {
        return (bool)preg_match('/(_enabled|_notify_routine|_allow_unattended|_allow_prod_secrets|_on_restart|_sampling_enabled)$|^(run_stray_sweep|shfs_guard|guard_.*|hub_secret_launcher|chat_permission_answers|chat_(allow_stop|confirm_stop|allow_model|confirm_commands|claude_events|pictures|picture_files|agent_pictures|activity_output|activity_thoughts|question_answers|allow_files)|secret_(mcp_only|snapshot_redaction|live_sweep)|keep_previous_version|screen_read_default|screen_type_default|spawn_allow_nested|confirm_close_busy|auto_update_script_agents|notice_push_approvals|codex_remote_(show|share|restrict|ip_pin))$/D', $key);
    }

    /** @return array{who:string,by:array<string,string>} */
    private static function who(): array {
        try {
            $actor = self::$actorForTests ?? (class_exists(EventActor::class) ? EventActor::current() : ['type' => 'system']);
        } catch (\Throwable $e) {
            $actor = ['type' => 'system'];
        }
        $type = (string)($actor['type'] ?? 'system');
        if ($type === 'agent') {
            $name = (string)($actor['agentId'] ?? '') !== '' ? 'agent ' . $actor['agentId'] : 'an agent';
            return ['who' => $name . ' (agent tool)', 'by' => ['agentName' => $name]];
        }
        if ($type === 'human') return ['who' => 'a person on the Settings page', 'by' => ['agentName' => 'You']];
        return ['who' => 'the plugin', 'by' => ['agentName' => 'Plugin']];
    }

    private static function recordOne(string $key, string $label, string $from, string $to): void {
        $fromShown = self::show($key, $from);
        $toShown = self::show($key, $to);
        $who = self::who();
        $title = $label . ' changed';
        $detail = $label . ' is now ' . $toShown . ' (was ' . $fromShown . '). Changed by ' . $who['who'] . '.';
        $source = self::$sourceNote !== null && self::$sourceNote !== '' ? self::$sourceNote : null;
        if ($source !== null) $detail .= ' Source: ' . $source . '.';
        if (class_exists(EventLedger::class)) {
            EventLedger::append('setting.changed', [], $title, [
                'setting' => $key, 'from' => $fromShown, 'to' => $toShown, 'by' => $who['who'],
            ] + ($source !== null ? ['source' => $source] : []));
        }
        if (class_exists(ActivityService::class)) {
            $opId = 'setting_' . preg_replace('/[^A-Za-z0-9_]/', '', $key) . '_' . bin2hex(random_bytes(3));
            ActivityService::register($opId, 'admin', $title, ['title' => $title, 'meta' => [
                'tool' => $key, 'kind' => 'record', 'by' => $who['by'],
            ]]);
            ActivityService::finish($opId, $detail);
        }
    }
}
