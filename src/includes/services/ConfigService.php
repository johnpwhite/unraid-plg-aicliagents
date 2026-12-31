<?php
/**
 * <module_context>
 *     <name>ConfigService</name>
 *     <description>Configuration management for the AICliAgents plugin.</description>
 *     <dependencies>LogService</dependencies>
 *     <constraints>Under 150 lines. Manages plugin settings and Nginx configuration.</constraints>
 * </module_context>
 */

namespace AICliAgents\Services;

require_once __DIR__ . '/HomeCacheService.php';
require_once __DIR__ . '/AgentTempService.php';
require_once __DIR__ . '/StorageBackendPolicyService.php';
require_once __DIR__ . '/HumanIdentity.php';

class ConfigService {
    private static ?string $lastWorkspaceSaveMessage = null;

    /** @var array<string,array{0:string,1:string}> Old default => current default. */
    /** #978: set once the old sub-agent limit defaults were raised, so the migration never runs again. */
    private const SPAWN_CAP_MIGRATION_MARKER = 'spawn_caps_migrated';
    /** #1346: set once a stored old sweep interval default (15) became the new default (60). */
    private const SWEEP_INTERVAL_MIGRATION_MARKER = 'sweep_interval_migrated';

    /**
     * #1000: stored keys that no code reads. They sat in the defaults, on the agent allow-list and in the
     * agent-facing descriptions, so a change "worked" and did nothing, and two of them (write_protect_agents,
     * verify_sha256_on_boot) sounded like protections that were on. They are dropped from an existing config
     * file. The migration is idempotent: it writes only when it removes a key.
     *
     * @var string[]
     */
    public const DEAD_KEYS = [
        'history', 'debug_logging', 'write_protect_agents', 'storage_opt_last_run',
        'consolidate_layer_threshold_flash', 'consolidate_layer_threshold_array',
        'verify_sha256_on_boot', 'lifecycle_log_max_bytes', 'event_stopping_flush_timeout_seconds',
    ];

    private const SPAWN_CAP_DEFAULT_MIGRATIONS = [
        'spawn_max_children' => ['3', '8'],
        'spawn_max_total' => ['6', '16'],
        'spawn_max_per_agent' => ['2', '8'],
    ];


    /**
     * The folders of the stored value of extra_allowed_paths. Stored form: one line, folders joined by a comma. A comma ends a
     * folder only when a "/" follows it, so a comma inside a folder name stays in the name (checkExtraAllowedPaths() refuses a name
     * that has a comma followed by a slash).
     * @return list<string>
     */
    public static function splitExtraAllowedPaths(string $stored): array {
        $out = [];
        foreach (preg_split('/,(?=\/)|[\r\n]+/', $stored) ?: [] as $part) {
            $part = trim($part);
            if ($part !== '') $out[] = $part;
        }
        return $out;
    }

    /**
     * Check what a person typed in "Extra allowed folders": one folder on each line (only a line break ends a folder). Returns the
     * folders to keep, one plain message for each entry that was not added (notes), and one warning for each entry that was added
     * inside /boot/config or the webGUI plugin folder (warnings). A warning says "was added"; a refusal says "was not added".
     * @param mixed $raw
     * @param list<string>|null $stored The folders of the stored list now. A warning comes only for a folder that is not in it.
     * @return array{kept:list<string>,notes:list<string>,warnings:list<string>}
     */
    public static function checkExtraAllowedPaths($raw, ?array $stored = null): array {
        $storedSet = array_flip(array_map(static fn(string $p): string => rtrim($p, '/'), $stored ?? []));
        $kept = [];
        $notes = [];
        $warnings = [];
        foreach (preg_split('/\r\n|\r|\n/', is_scalar($raw) ? (string)$raw : '') ?: [] as $line) {
            $entry = rtrim(trim($line), '/');
            if (trim($line) === '') continue;
            $shown = (string)preg_replace('/[\x00-\x1F\x7F]/', '?', strlen(trim($line)) > 80 ? substr(trim($line), 0, 77) . '...' : trim($line));
            if ($entry === '') {
                $notes[] = "$shown was not added: it is the root folder of the server.";
            } elseif ($entry[0] !== '/') {
                $notes[] = "$shown was not added: it is not a full path. A full path starts with /.";
            } elseif (strlen($entry) > 300) {
                $notes[] = "$shown was not added: the path is too long.";
            } elseif (preg_match('/[\x00-\x1F\x7F]/', $entry) === 1) {
                $notes[] = "$shown was not added: the path has a control character.";
            } elseif (preg_match('#(^|/)\.\.(/|$)#', $entry) === 1) {
                $notes[] = "$shown was not added: a path may not use \"..\".";
            } elseif (strpos($entry, ',/') !== false) {
                $notes[] = "$shown was not added: a comma followed by a slash cannot be part of a folder name.";
            } elseif (ValidationService::isRefusedExtraBase($entry)) {
                $notes[] = "$shown was not added: it is a system folder, a folder above one, or a folder of this plugin.";
            } else {
                $kept[$entry] = $entry;
                $real = SecretPaths::resolveReal($entry);
                $kind = ValidationService::extraBaseWarningKind($entry) ?? ($real !== '' ? ValidationService::extraBaseWarningKind($real) : null);
                // A warning only for a folder that is not in the stored list yet: a second save of the same list is quiet.
                if ($kind !== null && !isset($storedSet[$entry])) {
                    $warnings[$entry] = $kind === 'settings'
                        ? "$shown was added. It holds the settings of Unraid and of all plugins, also passwords and keys. An agent that works there can read and change them, also the commands that run when the server starts."
                        : "$shown was added. It holds the program files of the plugins. An agent that works there can change them. The changes are lost when the server restarts.";
                }
            }
        }
        return ['kept' => array_values($kept), 'notes' => $notes, 'warnings' => array_values($warnings)];
    }

    /**
     * The plugin config file. Production: flash root plus unraid-aicliagents.cfg. The env AICLI_FLASH_ROOT redirects the
     * flash folder (SecretPaths::flashRoot); tests/bootstrap.php points it at a temp folder,
     * so a test never reads or writes the real file (#646, F19).
     */
    public static function configPath(): string {
        self::refuseLiveStateInTests();
        return SecretPaths::flashRoot() . '/unraid-aicliagents.cfg';
    }

    /**
     * Retrieves the plugin configuration.
     * @return array The configuration array.
     */
    public static function getConfig() {
        // #1002: the file is read once for each call (one small read in RAM); the defaults, the parse, the
        // migrations and the storage kinds are built only when its text changed. The key holds every other
        // input of the build, so a test that moves the flash or state root gets its own entry.
        $path = self::configPath();
        $raw = is_file($path) ? @file_get_contents($path) : null;
        if ($raw === false) return self::buildConfig();
        return FileMemo::get($path . "\0" . SecretPaths::stateRoot(), $raw ?? "\0absent", static fn(string $_): array => self::buildConfig());
    }

    /** The shipped default of every setting (no config file read). A restore uses it to put back a key that a backup does not hold. */
    public static function defaultSettings(): array {
        $defaults = [
            'root_path' => '/mnt/user',
            'user' => 'root',
            'theme' => 'dark',
            'font_size' => '14',
            // Issue #471: the Logging Level select showed its first choice (Errors Only) when no level was stored,
            // and the next save then stored 0. LogService already uses 2 (Normal, Info) when nothing is stored.
            'log_level' => '2',
            'home_storage_path' => SecretPaths::flashRoot() . '/persistence',
            'agent_storage_path' => SecretPaths::flashRoot() . '/persistence',
            // GLOBAL_STORAGE_BACKEND_MIGRATION.md: two storage settings, one for homes
            // (storage_backend_homes) and one for agents (storage_backend_agents). Each is
            // 'layering' (Compressed layers) or 'passthrough' (plain folders). getConfig() adds
            // both keys. It reads the old keys storage_backend_mode and keep_agents_compressed
            // as a fallback for one more release. A change runs a migration for that kind only.
            // #456: where a home's writable layer lives under the layering engine:
            // 'zram' (RAM, lost on a crash until saved) or 'disk' (durable, uses
            // space on the persistence drive). Changing it runs UpperPlacementService.
            'storage_upper_mode' => 'zram',
            // STORAGE_AGENT_TOOLS.md A6: Part B wires these defaults into the page and warning logic.
            'boot_space_early_pct' => '80',
            'boot_space_warn_pct' => '85',
            'boot_space_critical_pct' => '95',
            'boot_fill_warn_hours' => '12',
            // #1203 (BOOT_DISK_SPACE.md R8): a large write to the boot disk keeps the use at or below this percent. 80 to 99.
            'boot_write_limit_pct' => '95',
            // APPROVAL_LIMITS.md (#1321): an agent workspace holds at most this many open approval proposals (0 = no limit),
            // and an unanswered proposal ends "Expired" after this many days (0 = never). Person-only to loosen.
            'approval_max_open_per_workspace' => '5',
            'approval_expiry_days' => '7',
            // OPENCODE_V2_AGENT.md (#1406, #1407): minutes without an answer from a model before a notice (0 = off), and failed scheduled runs in a row before a notice (0 = off). Person-only.
            'oc2_model_wait_minutes' => '5',
            'oc2_failed_runs_notice' => '3',
            // BOOT_DISK_SPACE.md R4: 1 = each agent keeps its previous version for rollback;
            // 0 = only the version in use stays (saves space on the boot disk).
            'keep_previous_version' => '1',
            // #461 (RELAY_NOTICE_WORDING.md): the wording of the notices the plugin types into an
            // agent for the Relay: full | short | minimal | custom. The custom text is validated
            // by RelayNoticeWording::validateCustom (an invalid one falls back to short).
            'relay_notice_style' => 'short',
            // RELAY_TOKEN_SAVINGS.md R15: minutes before a second notice may be typed when the inbox is still unread (1..240).
            'relay_notice_resend_minutes' => '10',
            'relay_notice_custom' => '',
            // RELAY_NOTICE_WORDING.md (#1082): DMs from colleague workspaces are requests by default.
            // `data` keeps the previous information-only behaviour. The custom act notice uses the
            // same fixed-placeholder validation as relay_notice_custom.
            'relay_dm_mode' => 'act',
            'relay_dm_act_custom' => \AICliAgents\Services\RelayNoticeWording::DEFAULT_DM_ACT_CUSTOM,
            // #153: the former sync_interval_hours/mins keys were removed — no
            // scheduler ever read them. The automatic-save cadence is
            // bake_schedule_minutes (below), which the Configuration tab now exposes.
            // #1000: nine more stored keys that no code read were removed (see DEAD_KEYS).
            // #272/#110: automatic safe launch. The workspace identity remains
            // the configured /mnt/user path, but cache-only shares launch from
            // their direct pool path so agent I/O never needs shfs. The old
            // 'share' and 'pool' values remain accepted by PoolPathService.
            'workspace_cwd' => 'auto',
            'enable_tab' => '1',
            'version_check_schedule' => '0 6 * * *',
            'version_check_months' => '3',
            // R-09 (Feature #1372): plugin health check cron — empty disables.
            'health_check_schedule' => '*/30 * * * *',
            // CRON_JOB_REPORTING.md: optional command that reports each plugin cron job. Empty = no reporting.
            'job_report_command' => '',
            // T-08 follow-on (ACTIVITY_TRAY.md): per-session graceful-close poll
            // budget in seconds. Default matches the historical hardcoded 3s.
            'graceful_close_timeout' => '3',
            // Storage Durability Supervisor (Phase 3)
            'supervisor_enabled'                => '1',
            'supervisor_tick_seconds'           => '5',
            // WP #748 Phase 1 (A/B/C): raised cadence defaults to reduce Flash wear.
            // OLD defaults: bake_schedule_minutes=30, dirty_threshold_soft_mb=512,
            // dirty_threshold_hard_mb=1024, dirty_threshold_critical_mb=2048,
            // consolidate_layer_threshold_flash=15 (that key is gone since #1000).
            // Migration: PLG INLINE upgrade block rewrites these keys in existing
            // .cfg files when the stored value matches the OLD default exactly
            // (meaning the user never customised it). Customised values are left alone.
            'bake_schedule_minutes'             => '120',
            'dirty_threshold_soft_mb'           => '1024',
            'dirty_threshold_soft_pct'          => '12.5',
            'dirty_threshold_hard_mb'           => '2048',
            'dirty_threshold_hard_pct'          => '25',
            'dirty_threshold_critical_mb'       => '4096',
            'dirty_threshold_critical_pct'      => '50',
            // Phase 5: homes-only consolidate policy — overlay layer ceiling.
            // Consolidation is recommended at this value MINUS 2. Read-time clamp to
            // [4, 40] via getConsolidateMaxLayers() (mirrors bash _consolidate_max_layers).
            // Default + bounds measured Phase 0.2 — see PHASE5_STORAGECTL_DISPATCHER.md.
            'consolidate_max_layers'            => '30',
            'emergency_bake_compression'        => 'lz4',
            // S-08 (#1353, STORAGE_ASYNC_JOBS.md): total wall-clock budget for a
            // deferred mount job's supervisor requeue-with-backoff (10→30→60 s)
            // before it fails + notifies. Covers UD devices mounting up to ~2 min
            // after array start.
            'storage_target_wait_s'             => '300',
            // Boot Integrity (Phase 4b)
            'boot_integrity_strict'             => '1',
            // R-05/R-07 (Feature #1370): debug.log rotation bound (tmpfs RAM
            // pressure, 1 kept generation) + structured format (text | jsonl).
            'debug_log_max_bytes'               => '5242880',
            'debug_log_format'                  => 'text',
            // NOTEBOOK_HANG_OBSERVABILITY.md R12: timing traces (perf.log and the "slow:" lines in
            // debug.log) are OFF unless this is '1'. Switch: Debug Console tab, "Performance trace".
            'perf_trace'                        => '0',
            // GitHub #37: the copy of the system log that syslog-keep.sh keeps (Forgejo #392).
            // auto (default): off when Unraid already keeps the syslog, else flash. flash keeps it in /boot/logs, pool keeps it in
            // syslog_keep_path (a folder under /mnt/<pool>), off keeps no copy.
            // syslog_keep_interval_s is the time between two copies, 60 to 86400 seconds.
            'syslog_keep_location'              => 'auto',
            'syslog_keep_path'                  => '',
            'syslog_keep_interval_s'            => '300',
            // T-12 (FIRST_RUN_WIZARD.md): empty = wizard not yet completed.
            // Set to 'yes' by the React wizard via the `save` action on completion.
            // No UI toggle — the wizard is deliberately one-shot.
            'first_run_done'                       => '',
            // PLUGIN_MANAGEMENT_TOOLS.md: read-only "plugin management" tool
            // catalogue for agents (AdminMcpTools). Off on a fresh install —
            // '0' here makes that explicit instead of relying on the service's
            // own fallback. Settings > Configuration > Plugin management.
            'admin_tools_enabled'                  => '0',
            // CODEX_TOOL_QUESTIONS.md (#1343): only a person changes this server default.
            'codex_tool_questions'                  => 'changes',
            // SHFS_RECURSIVE_READ_GUARD.md R13 (#972): the share-filesystem guard (the shell wrappers and the agent
            // pre-tool hooks refuse a recursive read over /mnt/user, /mnt/remotes and network mounts). On by default.
            // A person changes it on Settings only: it is not on the Tier 2 allow-list. A real change projects the
            // Config Hub hooks again (saveConfig). aicli-shell.sh reads the same key from the config file.
            'shfs_guard'                           => '1',
            // SHFS_RECURSIVE_READ_GUARD.md R18: one server default for each protection. A workspace overrides each one
            // (`protections` in its record). The master switch above turns all of them off. None is on the Tier 2 allow-list.
            'guard_shell'                          => '1',
            'guard_hooks'                          => '1',
            'guard_view_helpers'                   => '1',
            'guard_view_parents'                   => '0',
            'guard_view_ssh'                       => '1',
            'guard_view_docker'                    => '1',
            'guard_view_caps'                      => '1',
            // HELPER_SECRET_GUARD.md I5 (#1130): each hidden view has its own process list. A person turns it off.
            'guard_view_pidns'                     => '1',
            'guard_view_parent_checkout'                    => '1',
            // GitHub #46: let git ls-files and git grep through the guard (they read the git index). On by default; a person turns it off.
            'guard_allow_git_index'                         => '1',
            // SUBAGENT_CREDENTIAL_HIDING.md (#1032): hide inherited-home credentials in helper workspace views by default.
            'guard_hide_credentials_helpers'       => '1',
            // HELPER_SECRET_GUARD.md (#1106): a new helper gets no shared secret unless its parent names it.
            'guard_helper_secrets'                 => '1',
            // WEB_CHAT_CLAUDE_QUESTIONS.md (#1559): On for everyone (John, 28 Dec 2026). It stays an allowance: no agent setting tool may change it.
            'chat_permission_answers'              => '1',
            // WEB_CHAT_VIEW.md wave 2 (#1405): John's defaults are On with confirms. Only a person changes them, on Settings.
            'chat_allow_stop'                      => '1',
            'chat_confirm_stop'                    => '1',
            'chat_allow_model'                     => '1',
            'chat_command_level'                   => 'all',
            // WEB_CHAT_HIDE_SECRETS.md (#1551): 'nothing' (default), 'known' or 'all'.
            'chat_hide_level'                    => 'nothing',
            // WEB_CHAT_SEND_WHILE_WORKING.md: a chat message goes to the agent at once ('now') or waits until it is ready ('wait').
            'chat_send_mode'                       => 'now',
            // WEB_CHAT_THEMES.md (#1500): Follow Unraid until a person chooses a palette.
            'chat_theme'                           => 'unraid',
            // STAY_LOGGED_IN.md (#1506): days that a device can stay logged in: 0 (Off), 1, 7 or 30. Only a person changes it.
            'stay_login_days'                      => '7',
            // WEB_CHAT_SEND_WHILE_WORKING.md R9-R12: a Relay notice goes to a working agent at once ('now') or waits until it is ready ('wait').
            'relay_send_mode'                      => 'now',
            'relay_message_text'                   => 'text',   // text | notice (#1570)
            'relay_notify_all'                     => '1',      // may a main workspace send a notice to all workspaces (#1578)
            // READABLE_AGENT_NOTICES.md (#1514): the short line above the terminal that names a new Relay message or notice. Off by default.
            'terminal_notice_line'                 => '0',
            // WEB_CHAT_DEFAULT_VIEW.md (#1542): the page opens in the 'terminal', in the 'chat', or in the chat on a 'phone' only.
            'workspace_default_view'               => 'terminal',
            // NEW_WORKSPACE_LAYOUTS.md (#1516): the New workspace window asks step by step ('wizard') or shows all choices at once ('onepage').
            'new_workspace_layout'                 => 'wizard',
            // PHONE_HOME_SCREEN_LAYOUT.md (#1587): the free space at the bottom of an iPhone screen, when the page starts from the Home Screen.
            'phone_bottom_space'                   => 'standard',
            // WORK_WHEN_STOPPED.md S1, S2 (#1600). Only a person changes them.
            'when_stopped_first'                   => '1',
            // WORK_WHEN_STOPPED.md A1 (#1599): the archive rule. Only a person changes it.
            'archive_rule_when'                    => 'off',
            'archive_rule_days'                    => '30',
            'when_stopped_ask'                     => 'ask',
            'chat_confirm_commands'                => '1',
            'chat_claude_events'                   => '1',
            'chat_pictures'                        => '1',
            'chat_picture_files'                   => '1',
            'chat_agent_pictures'                  => '1',
            'chat_activity_output'                 => '1',
            'chat_activity_thoughts'               => '1',
            // WEB_CHAT_QUESTIONS.md and WEB_CHAT_ADD_MENU.md: answers to questions and files from the chat are On by default.
            // Files sent from the chat stay until a person removes them: 0 = never, or 30, 90 or 365 days.
            'chat_question_answers'                => '1',
            'chat_allow_files'                     => '1',
            'chat_files_keep_days'                 => '0',
            'chat_engine_default'                  => 'terminal',
            // HUB_SECRET_LAUNCHER.md (#1126): a Config Hub server that uses a vault secret starts through the plugin launcher, so the
            // secret is not written into the shared agent files. A person turns it off on Settings only.
            'hub_secret_launcher'                  => '1',
            // SECRET_GUARD.md (#1017): route vault values to MCP server entries, scrub durable snapshots,
            // and sweep live homes. All protections default on; only the Settings UI can change them.
            'secret_mcp_only'                      => '1',
            'secret_snapshot_redaction'            => '1',
            'secret_live_sweep'                    => '1',
            'secret_sweep_interval_minutes'        => '60', // #1346: was 15
            'secret_sweep_limit_seconds'           => '300',
            // SECRET_GUARD.md "Sweep speed" (#1214): low priority at any hour (default) or only in the off-peak hours; files per run; the hours.
            'secret_sweep_speed'                   => 'low',
            'secret_sweep_file_budget'             => '500',
            'secret_sweep_offpeak_start'           => '1',
            'secret_sweep_offpeak_end'             => '5',
            'secret_snapshot_limit_seconds'         => '1800',
            // UX_SAFETY_AND_RECOVERY.md R1: ask before Close stops an agent that is working. A person changes it on
            // Settings only (not on the Tier 2 allow-list). 1 = ask (default), 0 = close at once.
            'confirm_close_busy'                    => '1',
            // NON_NPM_INSTALLER.md, #996 follow-up: whether an AUTOMATIC install (today the silent self-heal of a lost
            // agent) may run a vendor install script for a script-installed agent. Off on a fresh install: a person
            // installs or upgrades that agent in the Store. A person changes it on Settings only (Protections card,
            // not on the Tier 2 allow-list). 1 = allowed, 0 = off (default).
            'auto_update_script_agents'             => '0',
            // AGENT_SPAWN_WORKSPACE.md: an agent starts a helper workspace (aicli_spawn_workspace and its
            // three companion tools). A person changes these on Settings only: none is on the Tier 2
            // allow-list, so an agent cannot raise its own limits. Off on a fresh install.
            // spawn_max_children: running helpers for each parent. spawn_max_total: running helpers on
            // the box. spawn_max_per_agent: running helpers of one agent kind. spawn_allow_unattended:
            // the launch profile's unattended flags (for example the Codex sandbox bypass) may be used,
            // and only for a worktree that the tool made.
            // docs/specs/WORKSPACE_MOVE_BETWEEN_SERVERS.md (#982, #1010): the server switch for moving workspaces to another
            // server. On by default; a person sets it on Settings (not on the agent allow-list). Off refuses the move calls.
            'move_enabled'                         => '1',
            // #982 "Carry chat history": server default on. Off: a moved workspace gets no history, only the hand-over note.
            'move_carry_history'                    => '1',
            // #982 slice 5: "Keep the source copy for" (days, 1 to 90) and "Move bandwidth limit" (MB per second, 0 = no limit). A person sets both on Settings.
            'move_keep_days'                        => '14',
            'move_bandwidth_mbps'                   => '0',
            'spawn_enabled'                        => '0',
            'spawn_max_children'                   => '8',
            'spawn_max_total'                      => '16',
            // LOW_MEMORY_PROTECTION.md (#1465, #1554): no new helper and no automatic wake-up below this part of the memory (at least 1 GB).
            'low_memory_protect'                   => '1',
            'low_memory_keep_pct'                  => '10',
            'spawn_max_per_agent'                  => '8',
            'spawn_close_wait_minutes'             => '10',
            'spawn_close_force_minutes'            => '15',
            'spawn_allow_unattended'               => '0',
            // AGENT_BACKGROUND_JOBS.md (#1076): durable jobs inherit the calling workspace's process controls.
            // Only a person changes these values; agents may choose lower limits for an individual job.
            'background_jobs_enabled'                  => '1',
            'background_jobs_max_total'                 => '16',
            'background_jobs_max_per_workspace'         => '4',
            'background_jobs_default_timeout_minutes'   => '30',
            'background_jobs_max_timeout_minutes'       => '120',
            'background_jobs_max_log_bytes'             => '20971520',
            'background_jobs_retention_days'            => '7',
            'background_jobs_notice_interval_seconds'   => '30',
            'background_jobs_max_regex_chars'           => '256',
            'background_jobs_regex_budget_ms'           => '10',
            'background_jobs_stop_at_log_cap'            => '0',
            'background_jobs_stop_on_close'              => '1',
            'background_jobs_block_finish'               => '1',
            'background_jobs_allow_parent_notices'       => '0',
            'background_jobs_voice_notices'               => '0',
            'background_jobs_quote_line'                  => '1',
            'background_jobs_ci_enabled'                  => '0',
            'background_jobs_ci_lock_deadline_minutes'    => '30',
            // CODEX_REMOTE_APP.md (#974): ChatGPT Remote for Codex workspaces. A person changes these on Settings, SSH keys,
            // section Codex Remote, only: none is on the agent allow-list. show_default: Codex workspaces appear in the phone app
            // unless a workspace says Off. restrict_default: the key blocks PTY, agent, X11 and port forwarding. ip_pin_default and
            // ip_pin_addr: the key only works from this address list (off by default).
            // codex_remote_enabled: the master switch of the whole feature (#1010). Off on a fresh install. Off stops the app-server,
            // refuses the forced command and hides the device key controls.
            'codex_remote_enabled'                 => '0',
            'codex_remote_show_default'            => '1',
            'codex_remote_conversations_default'   => 'running',
            'codex_remote_share_default'           => '1',
            'codex_remote_restrict_default'        => '1',
            'codex_remote_ip_pin_default'          => '0',
            'codex_remote_ip_pin_addr'             => '',
            'codex_remote_max_message_bytes'       => '16777216',
            'codex_remote_max_buffer_bytes'        => '33554432',
            'codex_remote_stalled_timeout'          => '30',
            'codex_remote_setup_timeout'            => '10',
            'codex_remote_max_connections'          => '16',
            'codex_remote_max_connections_per_device' => '4',
            // #1201: Off = a plugin install keeps a Codex workspace server whose terminal runs (stops it only when Codex changes).
            // upgrade_block_seconds: how long an install blocks new server starts (0 = no block).
            'codex_remote_upgrade_stop_default'    => '0',
            'codex_remote_upgrade_block_seconds'   => '300',
            // AGENT_RUN_ENTRY_POINT.md (#745): a script on the server starts an agent run through
            // `aicli-run`. A person changes these on Settings, Script runs only: none is on the agent allow-list.
            // run_enabled is the master switch (off on a fresh install). run_max_concurrent: runs open at one time.
            // run_daily_budget: runs started in 24 hours. run_cooldown_hours: wait before one key runs again.
            // run_approval_hours: time to approve a run. run_max_minutes: run time limit.
            // run_notify_routine: notify at the start and end of a run.
            'run_enabled'                          => '0',
            'run_max_concurrent'                   => '2',
            'run_daily_budget'                     => '6',
            'run_cooldown_hours'                   => '24',
            'run_approval_hours'                   => '24',
            'run_max_minutes'                      => '60',
            'run_keep_open'                        => '1',
            'run_keep_open_hours'                  => '24',
            'run_notify_routine'                   => '1',
            // run_stray_sweep (#930): stop a process of the run user that runs outside every restricted view. 1 on (default), 0 off.
            'run_stray_sweep'                      => '1',
            // run_temp_root: folder for the temporary run folders of aicli-run --temp ('' = the appdata pool path + /_tmp/aicliagents-runs).
            // run_temp_keep_hours: hours that a temporary run folder stays after its run closed.
            'run_temp_root'                        => '',
            'run_temp_keep_hours'                  => '24',
            // SETTINGS_2026_11.md S1, S2: limits and network of a restricted run. Each authorised script entry may override them.
            // run_cpu_cores: CPU cores. run_memory_gb: memory in GB. run_max_pids: processes. run_network: internet, list or none.
            // run_network_allow: the local addresses (address:port, one on each line) that run_network=list allows.
            'run_cpu_cores'                        => '2',
            'run_memory_gb'                        => '8',
            'run_max_pids'                         => '256',
            'run_network'                          => 'internet',
            'run_network_allow'                    => '',
            // SETTINGS_2026_11.md S3: a time limit for sub-agents. spawn_max_minutes: 0 = none (today's behaviour), 1 to 1440.
            // spawn_on_timeout: notify (tell the parent), stop (close it gracefully, keep the worktree) or close.
            'spawn_max_minutes'                    => '0',
            'spawn_on_timeout'                     => 'notify',
            // SETTINGS_2026_11.md S4: the server default of the
            // two cross-workspace rights. A workspace may override each of them (record field `overrides`).
            'screen_read_default'                  => '1',
            'screen_type_default'                  => '1',
            // SETTINGS_2026_11.md S5: quiet hours for all agent speech (HH:MM-HH:MM, empty = none) and the longest spoken message.
            'speech_quiet_hours'                   => '',
            'speech_max_chars'                     => '500',
            // SETTINGS_2026_11.md S6, S9: how long Relay messages and old layers are kept (days; 0 = for ever / remove at once).
            'relay_retention_days'                 => '60',
            'graduated_retention_days'             => '14',
            // SETTINGS_2026_11.md S7: automatic continue for a workspace, S11: sub-agent kinds, S12: extra guard folders.
            'spawn_allowed_agents'                 => '',
            'spawn_allow_nested'                   => '0',
            // HELPER_COMMAND_APPROVAL_LEVEL.md (#1393): all, safe, ask or none.
            'spawn_command_level'                  => 'safe',
            'guard_extra_folders'                  => '',
            // Extra folders (outside /mnt, /home, /root) that workspaces and the folder picker may use. Empty = none.
            // A person sets it on the Config tab only; no agent tool may change it (AdminService::SETTING_DIRECTION).
            'extra_allowed_paths'                  => '',
            'guard_ignore_folders'                 => '',
            // HUMAN_ACTOR_IDENTITY.md: the name shown after the Unraid login in the records of who acted,
            // for example "root (John)". Empty shows the login only. Attribution only, never a right.
            'human_display_name'                   => '',
            // ARTEFACTS.md (Notebook): humans change these on Settings > Notebook
            // only. An agent may not: none of them is on AdminService::SETTINGS_ALLOWLIST.
            // notebook_folder is the folder name in each project root
            // (^[A-Za-z0-9._-]{1,40}$, no leading dot, never 'assets').
            'notebook_enabled'                     => '1',
            // NOTEBOOK_WIKI_PAGE.md R1: show the Wiki as its own Unraid page (Tasks menu). Off by default.
            'wiki_page_enabled'                    => '0',
            'notebook_auto_open'                   => '0',
            'notebook_folder'                      => 'notebook',
            'notebook_allow_prod_secrets'          => '0',
            'notebook_spoken_notice'               => '0',
            // ARTEFACTS_CONTRACT.md section 10: the agent journal (1 = on) and the quiet
            // hours for spoken notices ("HH:MM-HH:MM", may wrap midnight, empty = none).
            'notebook_journal'                     => '0',
            // NOTEBOOK_ANSWER_NOTIFY.md: tell the agent when a person answers in the Notebook (1 = on).
            'notebook_notify_agent'                => '1',
            // NOTICE_ROUTING.md (#1310): which notices of the plugin also go to Unraid (a pop-up and a bell entry).
            // notice_push_level: urgent_and_needs_me (default) | urgent_only | everything | none. notice_push_approvals: 1 sends a
            // notice when an approval waits, 0 does not. Every notice is in the Activity tray whatever these say. Only a person changes them.
            'notice_push_level'                     => 'urgent_and_needs_me',
            'notice_push_approvals'                 => '1',
            // NOTICE_TRAY_SETTINGS.md (#1311): what the Activity tray shows. Each key is a server default; eight of them have a
            // per-workspace override (WorkspaceOverrides, "Activity tray"). A hidden row is still stored and in the event ledger. Only a person changes them.
            'tray_scope'                            => 'needs_me',   // needs_me | all (#1566). The keys below: auto = this choice decides
            'tray_agent_changes'                    => 'auto',       // auto | show | settings | hide
            'tray_agent_cross_workspace'            => 'auto',       // auto | show | follow ("Changes made by agents"); actions on a workspace that is not the agent's own helper
            'tray_notebook_updates'                 => 'auto',    // auto | follow (notebook_change_notices) | all | needs_you | none
            'tray_background_jobs'                  => 'auto',       // auto | show | problems | hide
            'tray_continues'                        => 'auto',   // auto | show | problems | hide (John, 12 Dec 2026: only problems)
            'tray_quota_holds'                      => 'auto',       // auto | show | problems | hide
            'tray_relay_waiting'                    => 'auto',       // auto | show | hide
            'tray_helpers'                          => 'auto',       // auto | show | problems | hide
            'tray_guard_routine'                    => 'auto',       // auto | show | daily | hide
            'tray_starts'                           => 'auto',       // auto | slow | failures
            'tray_maintenance'                      => 'auto',       // auto | show | problems
            'tray_remote'                           => 'auto',       // auto | show | problems | hide
            // NOTEBOOK_CHANGE_NOTICES.md: which Notebook changes tell the person (all | needs_you | none).
            'notebook_change_notices'               => 'all',
            'notebook_quiet_hours'                 => '',
            // NOTEBOOK_BACKEND_2026_11.md: working drafts idle for this many days move to the archive (0 = off); web-preview mode (lan|list|off) and extra allowed hosts.
            'notebook_draft_expiry_enabled'        => '1',
            'notebook_saved_searches_enabled'      => '1',
            'notebook_share_enabled'               => '1',
            'notebook_history_diff_enabled'        => '1',
            'notebook_draft_expiry_days'           => '14',
            'notebook_preview_mode'                => 'lan',
            'notebook_preview_allow'               => '',
            // BOOT_DISK_SPACE.md R6: "Folder for moved sessions". Empty, or a folder under
            // /mnt/<pool>. Old conversation sessions move there from the home (Storage tab,
            // Boot disk space, Move old sessions).
            'history_move_path'                    => '',
            // RESPONSIVE_PRIORITY.md: "Keep the terminal responsive" (1 = on). Off by default: a public plugin
            // must not change the priority of Unraid's own programs unless the user asks.
            'responsive_priority'                  => '0',
            'opencode2_session_tabs'               => 'off',   // #1228: OpenCode 2 session tabs, Off by default
            // AGENT_TEMP_FOLDER.md (#554): "Agent temporary folder". ram (default) = /tmp as today; pool = the folder
            // agent_tmp_path on a mounted pool or disk; boot = a folder next to the persistence data (internal boot disk only).
            // agent_tmp_warn_mb: the Boot disk space card warns when the agent temporary folders in RAM pass this size.
            'agent_tmp_location'                    => 'ram',
            'agent_tmp_path'                        => '',
            'agent_tmp_warn_mb'                     => '1024',
            // #1585: warn when the memory disk "/" is this full (percent, 0 = never), and tell the workspace that wrote the files.
            'ram_disk_warn_pct'                     => '85',
            'ram_disk_tell_agent'                   => '1',
            // CONTINUE_ON_RESTART.md (2026-09-09): moved here from the Relay's
            // settings.json — this governs whether a WORKSPACE resumes its own
            // work after a restart, not Relay messaging. On by default, same as
            // it was at the old location. A value already saved at the OLD
            // location (including an explicit "0") is migrated the first time
            // autoContinueOnRestart() runs — see that method.
            'auto_continue_on_restart'             => '1',
            // TRANSIENT_ERROR_AUTO_CONTINUE.md (#312): continue a workspace by itself
            // after a TEMPORARY model/API error (5xx, overloaded, stream reset).
            // 'recommended' = only agents whose error shape is verified
            // (TransientErrorService::RECOMMENDED_AGENTS); 'all' | 'off'.
            'transient_error_continue'             => 'recommended',
            // Wait before each automatic continue of one incident, in minutes.
            'transient_error_backoff_minutes'      => '1,5,15',
            // Automatic continues per incident before the tray says "needs you".
            'transient_error_max_continues'        => '3',
            // RELAY_WAITING_PILL.md (2026-09-09) Part 2/3: capture-on-deliver. Off by
            // default — the operator turns it on deliberately in Settings > Session &
            // Environment. When on, clicking Deliver on a waiting-message pill records
            // one redacted pane sample paired with the gate's verdict, to build correct
            // idle profiles for agents nobody has observed yet. See RelayGateSampleService.
            'relay_gate_sampling_enabled'          => '0',
            // QUOTA_INJECTION_HOLD.md (#1210): automatic input waits while an agent is at its usage limit. On by default. Only a person turns it off.
            'quota_injection_hold'                 => '1',
            // AGENT_VOICE.md R3: empty tts_url means browser-speech mode. The
            // matching secret (tts_api_key) is NEVER a cfg key — it lives only
            // in secrets.cfg (SecretService::TOKEN_KEY = 'TTS_API_KEY').
            'tts_url'                              => '',
            'tts_voice'                            => 'af_heart',
            'tts_speed'                            => '1.0',
            // VOICE_SWITCHES.md R1: the one global on/off switch. Off by
            // default. '0'/'1' string, read the same way every other
            // plugin-config boolean is read (never a truthy cast).
            'voice_enabled'                        => '0',
            // VOICE_INPUT.md R1: empty stt_url means browser-recognition mode
            // (the page's own SpeechRecognition, no server round trip). The
            // matching secret (stt_api_key) is NEVER a cfg key — it lives only
            // in secrets.cfg (VoiceService::STT_TOKEN_KEY = 'STT_API_KEY').
            'stt_url'                               => '',
            'stt_model'                             => 'whisper-1',
            'stt_language'                          => '',
            // VOICE_LIVE_ENGINE.md R1 (#731): a streaming (websocket) engine for live dictation. Empty = off.
            'stt_stream_url'                        => '',
            // VOICE_MAIL.md R8: how much voice mail to keep. A message goes when
            // its workspace holds more than this many (heard ones first), or when
            // it is older than this many days, whichever comes first.
            'voicemail_max_per_workspace'           => '50',
            'voicemail_max_age_days'                => '7',
            // HOME_BACKUP.md: a clean, restorable copy of a user's home on a
            // target the operator chose. Empty target = the feature is off.
            'backup_target'                        => '',
            // 'cold' closes the sessions first (consistent agent databases);
            // 'warm' copies the live home with no close (best effort).
            'backup_quiesce'                        => 'cold',
            // How many snapshots to keep per user (oldest removed first, never
            // the one 'latest' points to).
            'backup_keep'                           => '5',
            // 'off' | 'daily:HH:MM' | 'weekly:D:HH:MM' (D = 0-6, 0 = Sunday).
            'backup_schedule'                       => 'off',
            // Newline list of rsync exclude patterns. These are re-downloadable
            // caches (2026-09-12 incident loss list) — never the agent's own
            // config, memory, transcripts, or secrets. The undo copies of OpenCode and Kilo are the exception (#1367).
            'backup_excludes'                       => HomeBackupSettingsService::DEFAULT_EXCLUDES,
            // When on, a session recorded 'working' at close time gets one
            // Continue nudge after it is resumed post-backup.
            'backup_nudge_working'                  => '1',
            // WORKSPACE_UPLOAD_MULTI_CHUNKED.md R3: the largest single file the
            // upload overlay accepts, in bytes. 0 = no cap. Read by
            // UtilityHandler::getUploadLimits() as `max_file_bytes`. A file at
            // or below this is still sent in chunks when it is bigger than one
            // chunk — this setting only bounds the TOTAL file size.
            'upload_max_bytes'                      => '536870912',
            // BOOT_DISK_SPACE.md R5: where the caches of a plain-folder home live.
            // 'ram' (a tmpfs for each home, capped) or 'pool' (a folder on a pool).
            'home_cache_location'                   => 'ram',
            'home_cache_path'                       => '',
            'home_cache_ram_mb'                     => '1024',
            // AGENT_TIMEZONE.md: 'unraid' follows the Unraid time zone at each launch; or one IANA zone name.
            'agent_timezone'                        => 'unraid',
        ];
        // FEATURE_SWITCHES.md (#1010): one on/off switch for each non-core feature. A feature that is on today has default 1.
        $defaults = array_merge($defaults, ['hub_git_enabled' => '0'], FeatureSwitches::newDefaults());
        return $defaults;
    }

    /** The settings, built from the defaults and the config file. getConfig() memoises it. */
    private static function buildConfig() {
        $defaults = self::defaultSettings();

        if (!file_exists(self::configPath())) {
            return self::withStorageKinds($defaults, []);
        }

        $config = @parse_ini_file(self::configPath());
        if ($config === false) {
            return self::withStorageKinds($defaults, []);
        }

        $config = self::dropDeadKeys($config);
        $config = self::migrateSpawnCapDefaults($config);
        $config = self::migrateSweepIntervalDefault($config);

        $config = array_merge($config, TrayVisibility::fromBefore($config));   // #1566
        $merged = self::withStorageKinds(array_merge($defaults, $config), $config);
        // WEB_CHAT_THEMES.md R1/R4: a missing, removed or malformed profile reads as Follow Unraid.
        $merged['chat_theme'] = ChatThemesService::normaliseChoice($merged['chat_theme'] ?? 'unraid');
        $merged['workspace_default_view'] = self::normaliseDefaultView($merged['workspace_default_view'] ?? 'terminal');
        if (!in_array($merged['archive_rule_when'] ?? '', ArchiveRuleService::WHEN, true)) $merged['archive_rule_when'] = 'off';
        if (!in_array((string)($merged['archive_rule_days'] ?? ''), ArchiveRuleService::DAYS, true)) $merged['archive_rule_days'] = '30';
        if (!in_array($merged['when_stopped_ask'] ?? '', WhenStoppedQueue::ASK, true)) $merged['when_stopped_ask'] = 'ask';
        if (!in_array((string)($merged['when_stopped_first'] ?? ''), ['0', '1'], true)) $merged['when_stopped_first'] = '1';
        if (!in_array($merged['phone_bottom_space'] ?? '', ['standard', 'small', 'none'], true)) $merged['phone_bottom_space'] = 'standard';
        $merged['new_workspace_layout'] = self::normaliseNewWorkspaceLayout($merged['new_workspace_layout'] ?? 'wizard');

        // Migrate the legacy path only when the modern home key is absent. The
        // old cfg entry may still be present on disk after an upgrade, but it is
        // not an active setting and must not leak into settings/admin output.
        if (isset($config['persistence_base']) && !isset($config['home_storage_path'])) {
            $merged['home_storage_path'] = $config['persistence_base'];
        }
        unset($merged['persistence_base']);

        return $merged;
    }

    /**
     * #1000: remove the keys in DEAD_KEYS from the stored config and save the file once.
     *
     * @param array<string,mixed> $raw Values read from the plugin config file.
     * @return array<string,mixed> The values without the dead keys.
     */
    private static function dropDeadKeys(array $raw): array {
        $present = array_values(array_intersect(self::DEAD_KEYS, array_keys($raw)));
        if ($present === []) return $raw;
        foreach ($present as $key) unset($raw[$key]);
        if (!self::writeConfigFile($raw)) {
            LogService::log('Could not save the removal of unused settings.', LogService::LOG_ERROR, 'ConfigService');
            return $raw;
        }
        LogService::log('Removed unused settings from the config file: ' . implode(', ', $present) . '.', LogService::LOG_INFO, 'ConfigService');
        return $raw;
    }

    /** WEB_CHAT_DEFAULT_VIEW.md R1 (#1542): 'chat', 'phone' or, for anything else, 'terminal'. */
    public static function normaliseDefaultView(mixed $value): string {
        $view = is_string($value) ? strtolower(trim($value)) : '';
        return in_array($view, ['chat', 'phone'], true) ? $view : 'terminal';
    }

    /** NEW_WORKSPACE_LAYOUTS.md R2 (#1516): 'onepage' or, for anything else, 'wizard'. */
    public static function normaliseNewWorkspaceLayout(mixed $value): string {
        return is_string($value) && strtolower(trim($value)) === 'onepage' ? 'onepage' : 'wizard';
    }

    /**
     * Raise only the shipped spawn defaults. A stored value that differs from
     * the old default belongs to the person and stays unchanged.
     *
     * @param array<string,mixed> $raw Values read from the plugin config file.
     * @return array<string,mixed> The values after the one-time default migration.
     */
    private static function migrateSpawnCapDefaults(array $raw): array {
        // #978: ONE time only (marker spawn_caps_migrated). A stored value equal to the OLD default becomes the new
        // default; any other value belongs to the person. A missing key needs nothing: the new default applies to it.
        // After the marker, a person may choose an old value again and it is kept.
        if ((string)($raw[self::SPAWN_CAP_MIGRATION_MARKER] ?? '') === '1') return $raw;
        $changed = [];
        foreach (self::SPAWN_CAP_DEFAULT_MIGRATIONS as $key => [$oldDefault, $newDefault]) {
            if (array_key_exists($key, $raw) && (string)$raw[$key] === $oldDefault) {
                $raw[$key] = $newDefault;
                $changed[] = [$key, $oldDefault, $newDefault];
            }
        }
        $raw[self::SPAWN_CAP_MIGRATION_MARKER] = '1';
        if (!self::writeConfigFile($raw)) {
            LogService::log('Could not save the sub-agent limit default migration.', LogService::LOG_ERROR, 'ConfigService');
            return $raw;
        }
        foreach ($changed as [$key, $oldValue, $newDefault]) {
            LogService::log("Migrated $key from $oldValue to default $newDefault.", LogService::LOG_INFO, 'ConfigService');
        }
        return $raw;
    }

    /**
     * #1346: ONE time only (marker sweep_interval_migrated). A stored sweep interval equal to the old default (15)
     * becomes the new default (60); any other value belongs to the person. A missing key needs nothing.
     *
     * @param array<string,mixed> $raw Values read from the plugin config file.
     * @return array<string,mixed>
     */
    private static function migrateSweepIntervalDefault(array $raw): array {
        if ((string)($raw[self::SWEEP_INTERVAL_MIGRATION_MARKER] ?? '') === '1') return $raw;
        $moved = array_key_exists('secret_sweep_interval_minutes', $raw) && (string)$raw['secret_sweep_interval_minutes'] === '15';
        if ($moved) $raw['secret_sweep_interval_minutes'] = '60';
        $raw[self::SWEEP_INTERVAL_MIGRATION_MARKER] = '1';
        if (!self::writeConfigFile($raw)) {
            LogService::log('Could not save the secret sweep interval default migration.', LogService::LOG_ERROR, 'ConfigService');
            return $raw;
        }
        if ($moved) LogService::log('Migrated secret_sweep_interval_minutes from 15 to default 60.', LogService::LOG_INFO, 'ConfigService');
        return $raw;
    }

    /**
     * Add the two storage settings (homes and agents) to a config array. The new keys win.
     * When one is absent the old keys fill it (StorageBackendPolicyService::resolveKindModes).
     * The boot disk is probed only when the old rule needs it, and only once per request.
     *
     * @param array<string,mixed> $merged config with defaults
     * @param array<string,mixed> $raw    the keys of the cfg file (no defaults)
     */
    private static function withStorageKinds(array $merged, array $raw): array {
        static $internalBoot = [];
        $needsBoot = !StorageBackendPolicyService::isMode($raw[StorageBackendPolicyService::KEY_AGENTS] ?? null)
            && StorageBackendPolicyService::normalizeMode($raw['storage_backend_mode'] ?? 'layering') === StorageBackendPolicyService::LAYERING
            && (string)($raw['keep_agents_compressed'] ?? '0') !== '1';
        $internal = false;
        if ($needsBoot) {
            $path = (string)($merged['agent_storage_path'] ?? '');
            if (!array_key_exists($path, $internalBoot)) {
                // The boot disk class does not change while the server runs. Keep the answer in
                // the RAM state folder, so a config that is not saved yet costs one storagectl
                // probe per boot, not one per request (#748).
                $memo = SecretPaths::stateRoot() . '/.agent-boot-class-' . md5($path);
                $known = @file_get_contents($memo);
                if ($known === '1' || $known === '0') {
                    $internalBoot[$path] = $known === '1';
                } else {
                    try {
                        require_once __DIR__ . '/FileStorage.php';
                        $internalBoot[$path] = $path !== '' && (string)(FileStorage::probeTarget($path)['mount_class'] ?? '') === 'boot_internal';
                        @file_put_contents($memo, $internalBoot[$path] ? '1' : '0');
                    } catch (\Throwable $e) {
                        $internalBoot[$path] = false;
                    }
                }
            }
            $internal = $internalBoot[$path];
        }
        $kinds = StorageBackendPolicyService::resolveKindModes($raw, $internal);
        $merged[StorageBackendPolicyService::KEY_HOMES] = $kinds['homes'];
        $merged[StorageBackendPolicyService::KEY_AGENTS] = $kinds['agents'];
        return $merged;
    }

    /**
     * The config file's OWN keys, with no defaults merged in — needed to tell
     * "never set" apart from "set to the default value" (getConfig() cannot
     * make that distinction, since a merge fills in every missing key). Used
     * by the auto-continue-on-restart migration below. Returns [] when the
     * file is absent or unparsable, same as getConfig()'s own fallback.
     */
    private static function rawConfigFile(): array {
        if (!file_exists(self::configPath())) return [];
        $config = @parse_ini_file(self::configPath());
        return is_array($config) ? $config : [];
    }

    /**
     * CONTINUE_ON_RESTART.md (2026-09-09): auto-continue-on-restart moved here
     * from AgentRelayService — it decides whether a WORKSPACE resumes its own
     * work after a restart (TmuxService::submitContinueNudge()), which is
     * session-restart behaviour, not Relay messaging. It only lived on the
     * Relay tab because #34 needed a server-side file and reused the nearest
     * one that existed.
     *
     * This getter doubles as the one-time migration: if this plugin's own
     * config has never stored the key (rawConfigFile() has no entry — NOT the
     * same as getConfig(), which would already show the merged-in default),
     * read whatever the OLD Relay-owned settings.json holds — including an
     * explicit false — adopt it, and persist it here so the read-through
     * happens at most once per install. An install that never touched the
     * setting at the old location adopts the new default (on).
     */
    public static function autoContinueOnRestart(): bool {
        $raw = self::rawConfigFile();
        if (array_key_exists('auto_continue_on_restart', $raw)) {
            return (string)$raw['auto_continue_on_restart'] === '1';
        }

        $adopted = true; // new default, used when the old location never had a value either
        if (\class_exists(AgentRelayService::class)) {
            try {
                $legacy = AgentRelayService::legacyAutoContinueOnRestartIfStored();
                if ($legacy !== null) $adopted = $legacy;
            } catch (\Throwable $e) {
                LogService::log("Auto-continue migration read failed: " . $e->getMessage(), LogService::LOG_WARN, "ConfigService");
            }
        }
        self::persistAutoContinueOnRestart($adopted);
        return $adopted;
    }

    /** Explicit setter for the Manager UI / tests. Writes straight to this plugin's own config. */
    public static function setAutoContinueOnRestart(bool $enabled): array {
        return self::persistAutoContinueOnRestart($enabled)
            ? ['status' => 'ok', 'enabled' => $enabled]
            : ['status' => 'error', 'message' => 'Could not save the auto-continue setting.'];
    }

    /**
     * Writes only the auto_continue_on_restart key, leaving every other key in
     * the file (or its absence) untouched — deliberately narrower than
     * saveConfig(), which would materialise the FULL default map to disk on a
     * fresh install the first time anything reads this setting.
     */
    private static function persistAutoContinueOnRestart(bool $enabled): bool {
        $raw = self::rawConfigFile();
        $raw['auto_continue_on_restart'] = $enabled ? '1' : '0';
        return self::writeConfigFile($raw);
    }

    /**
     * The one writer of the plugin .cfg (#636). It escapes with the INI rules
     * (backslash, double quote, dollar), not addslashes, and proves the text reads
     * back before it writes: a value such as "/mnt/user/John's files" keeps its
     * exact bytes on every save. Public so the storage handler uses the same writer.
     * The csrf_token key never reaches the file.
     */
    public static function writeConfigFile(array $config): bool {
        unset($config['csrf_token']);
        $config = self::moveKeysToVault($config);
        $content = ValidationService::buildIni($config, $skipped);
        if ($content === false) {
            LogService::log("Refusing to write the plugin config: a value does not survive the INI round trip.", LogService::LOG_ERROR, "ConfigService");
            return false;
        }
        if (!empty($skipped)) {
            LogService::log("Plugin config: left out keys the INI reader cannot hold: " . implode(', ', $skipped), LogService::LOG_WARN, "ConfigService");
        }
        return AtomicWriteService::write(self::configPath(), $content);
    }

    /**
     * #1230: the main settings file never keeps a secret. An old version wrote one `<AGENT>_API_KEY` line for each agent
     * into it (mostly empty; on prod02 a Gemini key once sat there, where no page showed it). On every write, an empty
     * key line is dropped, and a key with a value moves to the secret store (when the store has no value for that name
     * yet; otherwise the store's value wins). The log names the key, never the value.
     * @param array<string,mixed> $config
     * @return array<string,mixed>
     */
    public static function moveKeysToVault(array $config): array {
        $move = [];
        foreach ($config as $k => $v) {
            if (!is_string($k) || preg_match('/^[A-Z][A-Z0-9_]*_API_KEY$/D', $k) !== 1) continue;
            if (is_scalar($v) && trim((string)$v) !== '') $move[$k] = (string)$v;
            unset($config[$k]);
        }
        if ($move !== []) {
            $ok = SecretService::updateAgentSecrets(static function (array $cur) use ($move): array {
                foreach ($move as $k => $v) if (!isset($cur[$k]) || (string)$cur[$k] === '') $cur[$k] = $v;
                return $cur;
            });
            if (!$ok) {
                // Keep them where they are rather than lose them; the next write tries again.
                foreach ($move as $k => $v) $config[$k] = $v;
            } else {
                LogService::log('Moved ' . implode(', ', array_keys($move)) . ' from the main settings file to the secret store.', LogService::LOG_WARN, 'ConfigService');
            }
        }
        return $config;
    }

    // Phase 5 consolidate-policy bounds (mirror bash common.sh constants).
    const CONSOLIDATE_MAX_LAYERS_DEFAULT = 30;
    const CONSOLIDATE_MAX_LAYERS_FLOOR   = 4;
    const CONSOLIDATE_MAX_LAYERS_CEILING = 40;

    /**
     * Effective home overlay layer ceiling for the consolidate policy. The settings
     * page persists the raw value; this applies the read-time clamp to [4, 40], mirroring
     * the bash _consolidate_max_layers() helper so PHP and shell agree. Consolidation is
     * recommended at this value minus 2.
     * @return int Clamped layer ceiling.
     */
    public static function getConsolidateMaxLayers(): int {
        $config = self::getConfig();
        $raw = $config['consolidate_max_layers'] ?? self::CONSOLIDATE_MAX_LAYERS_DEFAULT;
        if (!is_numeric($raw)) {
            $raw = self::CONSOLIDATE_MAX_LAYERS_DEFAULT;
        }
        $val = (int)$raw;
        if ($val < self::CONSOLIDATE_MAX_LAYERS_FLOOR)   $val = self::CONSOLIDATE_MAX_LAYERS_FLOOR;
        if ($val > self::CONSOLIDATE_MAX_LAYERS_CEILING) $val = self::CONSOLIDATE_MAX_LAYERS_CEILING;
        return $val;
    }

    /**
     * The checks of typed values that every save path shares: the Settings form (UtilityHandler::save) and a restore from the
     * Config Hub backup (GitHomeService) both go through saveConfig(), which calls this. A switch becomes 0 or 1, a bad folder
     * name or path keeps the stored value, and a boot, RAM or /tmp folder is refused. The function is safe to run twice.
     * @param array<string,mixed> $newConfig
     * @return array<string,mixed>
     */
    public static function normaliseTypedValues(array $newConfig): array {
        // ARTEFACTS.md: normalise the five Notebook settings (a person's form post).
        // A bad folder name keeps the stored one; the rest of the form still saves.
        foreach (['notebook_enabled', 'wiki_page_enabled', 'notebook_auto_open', 'notebook_allow_prod_secrets', 'notebook_spoken_notice', 'notebook_journal', 'notebook_notify_agent', 'notebook_draft_expiry_enabled', 'notebook_saved_searches_enabled', 'notebook_share_enabled', 'notebook_history_diff_enabled'] as $nbKey) {
            if (array_key_exists($nbKey, $newConfig)) $newConfig[$nbKey] = ((string)$newConfig[$nbKey] === '1') ? '1' : '0';
        }
        // NOTEBOOK_CHANGE_NOTICES.md: the notice level posts all, needs_you or none. A person changes it in the UI; ConfigService::saveConfig records the change (ProtectionChangeRecorder).
        if (array_key_exists('notebook_change_notices', $newConfig)) {
            $newConfig['notebook_change_notices'] = \AICliAgents\Services\NotebookService::normaliseNoticeLevel(is_array($newConfig['notebook_change_notices']) ? '' : (string)$newConfig['notebook_change_notices']);
        }
        // NOTEBOOK_HANG_OBSERVABILITY.md R12: the Debug Console switch posts only 1 or 0.
        if (array_key_exists('perf_trace', $newConfig)) $newConfig['perf_trace'] = ((string)$newConfig['perf_trace'] === '1') ? '1' : '0';
        // QUOTA_INJECTION_HOLD.md: the hold posts only 1 or 0.
        if (array_key_exists('quota_injection_hold', $newConfig)) $newConfig['quota_injection_hold'] = ((string)$newConfig['quota_injection_hold'] === '0') ? '0' : '1';
        // SHFS_RECURSIVE_READ_GUARD.md R13: the guard switch posts only 1 or 0.
        if (array_key_exists('shfs_guard', $newConfig)) $newConfig['shfs_guard'] = ((string)$newConfig['shfs_guard'] === '0') ? '0' : '1';
        // WEB_CHAT_VIEW.md (#1329): malformed chat permission values fail closed.
        if (array_key_exists('chat_permission_answers', $newConfig)) $newConfig['chat_permission_answers'] = ((string)$newConfig['chat_permission_answers'] === '1') ? '1' : '0';
        // R18: each protection default posts only 1 or 0 (a missing value keeps the stored one).
        foreach (\AICliAgents\Services\GuardPolicy::serverKeys() as $guardKey) {
            // The chat allowances read as On only for exactly '1' (just below); the generic rule would turn a bad value into On.
            if (in_array($guardKey, ['chat_allow_stop', 'chat_allow_model', 'chat_claude_events', 'chat_pictures', 'chat_picture_files', 'chat_agent_pictures', 'chat_activity_output', 'chat_activity_thoughts', 'chat_question_answers', 'chat_allow_files'], true)) continue;
            if (array_key_exists($guardKey, $newConfig)) $newConfig[$guardKey] = ((string)$newConfig[$guardKey] === '0') ? '0' : '1';
        }
        // WEB_CHAT_VIEW.md wave 2 (#1405): an allowance is On only for exactly '1' (a bad value fails closed); the level and the
        // engine take only their listed values. A restore and the Settings form both pass here before saveConfig() runs its own copy.
        foreach (['chat_allow_stop', 'chat_allow_model', 'chat_claude_events', 'chat_pictures', 'chat_picture_files', 'chat_agent_pictures', 'chat_activity_output', 'chat_activity_thoughts', 'chat_question_answers', 'chat_allow_files'] as $chatAllow) {
            if (array_key_exists($chatAllow, $newConfig)) $newConfig[$chatAllow] = ((string)$newConfig[$chatAllow] === '1') ? '1' : '0';
        }
        if (array_key_exists('chat_hide_level', $newConfig)) $newConfig['chat_hide_level'] = ChatSecretPolicy::normalise($newConfig['chat_hide_level']);
        // WEB_CHAT_ADD_MENU.md: the days to keep sent files are 0 (never), 30, 90 or 365. Anything else is 0.
        if (array_key_exists('chat_files_keep_days', $newConfig)) $newConfig['chat_files_keep_days'] = (!is_array($newConfig['chat_files_keep_days']) && in_array((string)$newConfig['chat_files_keep_days'], ['30', '90', '365'], true)) ? (string)$newConfig['chat_files_keep_days'] : '0';
        if (array_key_exists('chat_command_level', $newConfig)) {
            $chatLevel = is_array($newConfig['chat_command_level']) ? '' : strtolower(trim((string)$newConfig['chat_command_level']));
            $newConfig['chat_command_level'] = in_array($chatLevel, ['all', 'safe', 'none'], true) ? $chatLevel : 'safe';
        }
        // WEB_CHAT_SEND_WHILE_WORKING.md: only 'now' or 'wait'. A bad value keeps the safe side (wait).
        if (array_key_exists('chat_send_mode', $newConfig)) {
            $newConfig['chat_send_mode'] = (!is_array($newConfig['chat_send_mode']) && strtolower(trim((string)$newConfig['chat_send_mode'])) === 'now') ? 'now' : 'wait';
        }
        if (array_key_exists('stay_login_days', $newConfig)) {
            $newConfig['stay_login_days'] = StayLoginService::normaliseDays($newConfig['stay_login_days']);
        }
        if (array_key_exists('workspace_default_view', $newConfig)) {
            $newConfig['workspace_default_view'] = self::normaliseDefaultView($newConfig['workspace_default_view']);
        }
        if (array_key_exists('archive_rule_when', $newConfig) && !in_array($newConfig['archive_rule_when'], ArchiveRuleService::WHEN, true)) $newConfig['archive_rule_when'] = 'off';
        if (array_key_exists('archive_rule_days', $newConfig) && !in_array((string)$newConfig['archive_rule_days'], ArchiveRuleService::DAYS, true)) $newConfig['archive_rule_days'] = '30';
        if (array_key_exists('when_stopped_ask', $newConfig) && !in_array($newConfig['when_stopped_ask'], WhenStoppedQueue::ASK, true)) $newConfig['when_stopped_ask'] = 'ask';
        if (array_key_exists('when_stopped_first', $newConfig)) $newConfig['when_stopped_first'] = (string)$newConfig['when_stopped_first'] === '0' ? '0' : '1';
        if (array_key_exists('phone_bottom_space', $newConfig) && !in_array($newConfig['phone_bottom_space'], ['standard', 'small', 'none'], true)) {
            $newConfig['phone_bottom_space'] = 'standard';
        }
        if (array_key_exists('new_workspace_layout', $newConfig)) {
            $newConfig['new_workspace_layout'] = self::normaliseNewWorkspaceLayout($newConfig['new_workspace_layout']);
        }
        if (array_key_exists('chat_theme', $newConfig)) {
            $newConfig['chat_theme'] = ChatThemesService::normaliseChoice(is_array($newConfig['chat_theme']) ? '' : (string)$newConfig['chat_theme']);
        }
        if (array_key_exists('relay_notify_all', $newConfig)) {
            $newConfig['relay_notify_all'] = (!is_array($newConfig['relay_notify_all']) && trim((string)$newConfig['relay_notify_all']) === '1') ? '1' : '0';
        }
        if (array_key_exists('relay_message_text', $newConfig)) {
            $newConfig['relay_message_text'] = (!is_array($newConfig['relay_message_text']) && strtolower(trim((string)$newConfig['relay_message_text'])) === 'text') ? 'text' : 'notice';
        }
        if (array_key_exists('relay_send_mode', $newConfig)) {
            $newConfig['relay_send_mode'] = (!is_array($newConfig['relay_send_mode']) && strtolower(trim((string)$newConfig['relay_send_mode'])) === 'now') ? 'now' : 'wait';
        }
        if (array_key_exists('chat_engine_default', $newConfig)) {
            $newConfig['chat_engine_default'] = (!is_array($newConfig['chat_engine_default']) && strtolower(trim((string)$newConfig['chat_engine_default'])) === 'acp') ? 'acp' : 'terminal';
        }
        // NOTEBOOK_BACKEND_2026_11.md: draft expiry days (0-365), web-preview mode (lan|list|off) and allow-list. A bad allow-list keeps the stored one.
        if (array_key_exists('notebook_draft_expiry_days', $newConfig)) $newConfig['notebook_draft_expiry_days'] = (string)\AICliAgents\Services\NotebookService::normaliseExpiryDays(is_array($newConfig['notebook_draft_expiry_days']) ? '' : $newConfig['notebook_draft_expiry_days']);
        if (array_key_exists('notebook_preview_mode', $newConfig)) $newConfig['notebook_preview_mode'] = \AICliAgents\Services\NotebookService::normalisePreviewMode(is_array($newConfig['notebook_preview_mode']) ? '' : $newConfig['notebook_preview_mode']);
        if (array_key_exists('notebook_preview_allow', $newConfig)) {
            $nbAllow = \AICliAgents\Services\NotebookService::parsePreviewAllow(is_array($newConfig['notebook_preview_allow']) ? '' : (string)$newConfig['notebook_preview_allow']);
            $newConfig['notebook_preview_allow'] = $nbAllow['bad'] === [] ? implode(',', $nbAllow['list']) : (string)(\AICliAgents\Services\ConfigService::getConfig()['notebook_preview_allow'] ?? '');
        }
        // Quiet hours: HH:MM-HH:MM (may wrap midnight) or empty. A bad value keeps the stored one.
        if (array_key_exists('notebook_quiet_hours', $newConfig)) {
            $nbQuiet = trim((string)$newConfig['notebook_quiet_hours']);
            if ($nbQuiet === '' || preg_match('/^([01]\d|2[0-3]):[0-5]\d-([01]\d|2[0-3]):[0-5]\d$/D', $nbQuiet) === 1) {
                $newConfig['notebook_quiet_hours'] = $nbQuiet;
            } else {
                $newConfig['notebook_quiet_hours'] = (string)(\AICliAgents\Services\ConfigService::getConfig()['notebook_quiet_hours'] ?? '');
            }
        }
        if (array_key_exists('notebook_folder', $newConfig)) {
            $nbFolder = is_array($newConfig['notebook_folder']) ? '' : trim((string)$newConfig['notebook_folder']);
            $nbOk = preg_match('/^[A-Za-z0-9_-][A-Za-z0-9._-]{0,39}$/D', $nbFolder) === 1 && strtolower($nbFolder) !== 'assets' && strpos($nbFolder, '..') === false;
            if ($nbOk) {
                $newConfig['notebook_folder'] = $nbFolder;
            } else {
                $stored = (string)(\AICliAgents\Services\ConfigService::getConfig()['notebook_folder'] ?? 'notebook');
                $newConfig['notebook_folder'] = $stored !== '' ? $stored : 'notebook';
            }
        }
        // #496: "Work folder for storage jobs" is empty (automatic) or an absolute folder
        // that is not the boot disk, RAM or /tmp. A bad value keeps the stored one.
        if (array_key_exists('consolidate_stage_path', $newConfig)) {
            $stage = is_array($newConfig['consolidate_stage_path']) ? '' : (string)$newConfig['consolidate_stage_path'];
            $newConfig['consolidate_stage_path'] = self::normaliseStagePath(
                $stage, (string)(\AICliAgents\Services\ConfigService::getConfig()['consolidate_stage_path'] ?? ''));
        }
        // BOOT_DISK_SPACE.md R6: "Folder for moved sessions" is empty or a folder under
        // /mnt/<pool>. A bad value keeps the stored one.
        if (array_key_exists('history_move_path', $newConfig)) {
            require_once __DIR__ . '/../services/HistoryMoveService.php';
            $hist = is_array($newConfig['history_move_path']) ? '' : (string)$newConfig['history_move_path'];
            $newConfig['history_move_path'] = \AICliAgents\Services\HistoryMoveService::normaliseSetting(
                $hist, (string)(\AICliAgents\Services\ConfigService::getConfig()['history_move_path'] ?? ''));
        }
        return $newConfig;
    }

    /**
     * #496 (CONVERT_LAYERED_TO_PLAIN_FOLDERS.md R6): the value stored for "Work folder for storage jobs". '' = automatic. Otherwise an
     * absolute path of plain characters, with no `..`, that is not under /boot, /tmp, /dev/shm, /run or /var/run. A bad value returns $stored.
     */
    public static function normaliseStagePath(string $value, string $stored): string {
        $v = trim($value);
        if ($v === '') return '';
        $v = rtrim($v, '/');
        if ($v === ''
            || preg_match('#^/[A-Za-z0-9._ /+-]+$#D', $v) !== 1
            || strpos($v, '..') !== false
            || preg_match('#^/(boot|tmp|dev/shm|run|var/run)(/|$)#', $v) === 1) {
            return $stored;
        }
        return $v;
    }

    /**
     * Saves the plugin configuration.
     * @param array $newConfig The configuration array to save.
     * @param bool $notify Whether to notify the user of the change.
     */
    public static function saveConfig($newConfig, $notify = true) {
        LogService::log("Initiating plugin configuration update...", LogService::LOG_INFO, "ConfigService");

        // The typed-value checks that the Settings form also uses: every save path, a restore included, gets them.
        $newConfig = self::normaliseTypedValues($newConfig);

        // The two storage settings (homes and agents). A bad value is replaced, never stored.
        // An old caller that sends storage_backend_mode sets the homes setting.
        if (isset($newConfig['storage_backend_mode'])) {
            if (!isset($newConfig[StorageBackendPolicyService::KEY_HOMES])) {
                $newConfig[StorageBackendPolicyService::KEY_HOMES] = $newConfig['storage_backend_mode'];
            }
            unset($newConfig['storage_backend_mode']);
        }
        foreach ([StorageBackendPolicyService::KEY_HOMES, StorageBackendPolicyService::KEY_AGENTS] as $_kindKey) {
            if (isset($newConfig[$_kindKey])) {
                $newConfig[$_kindKey] = StorageBackendPolicyService::normalizeMode($newConfig[$_kindKey]);
            }
        }
        // The old keep_agents_compressed flag is gone. An old caller that sends it sets the agents setting.
        if (isset($newConfig['keep_agents_compressed'])) {
            if (!isset($newConfig[StorageBackendPolicyService::KEY_AGENTS])) {
                $newConfig[StorageBackendPolicyService::KEY_AGENTS] = ((string)$newConfig['keep_agents_compressed'] === '1')
                    ? StorageBackendPolicyService::LAYERING : StorageBackendPolicyService::PASSTHROUGH;
            }
            unset($newConfig['keep_agents_compressed']);
        }

        // BOOT_DISK_SPACE.md R5: the three cache settings. A bad value is replaced, never stored.
        if (array_key_exists('home_cache_location', $newConfig)) {
            $newConfig['home_cache_location'] = HomeCacheService::normaliseLocation($newConfig['home_cache_location']);
        }
        if (array_key_exists('home_cache_ram_mb', $newConfig)) {
            $newConfig['home_cache_ram_mb'] = HomeCacheService::normaliseRamMb($newConfig['home_cache_ram_mb']);
        }
        if (array_key_exists('home_cache_path', $newConfig)) {
            $newConfig['home_cache_path'] = HomeCacheService::normalisePath(
                $newConfig['home_cache_path'], (string)(self::getConfig()['home_cache_path'] ?? ''));
        }
        // GitHub #37: the three settings of the system log copy. A bad value keeps the stored one.
        if (array_key_exists('syslog_keep_location', $newConfig)) {
            $loc = (string)$newConfig['syslog_keep_location'];
            $newConfig['syslog_keep_location'] = in_array($loc, ['auto', 'flash', 'pool', 'off'], true)
                ? $loc : (string)(self::getConfig()['syslog_keep_location'] ?? 'auto');
        }
        if (array_key_exists('syslog_keep_path', $newConfig)) {
            // The rule of the cache folder of plain-folder homes: a folder under /mnt/<pool>, never a
            // user share (FUSE), an array disk, an unassigned or a remote disk.
            $newConfig['syslog_keep_path'] = HomeCacheService::normalisePath(
                $newConfig['syslog_keep_path'], (string)(self::getConfig()['syslog_keep_path'] ?? ''));
        }
        if (array_key_exists('syslog_keep_interval_s', $newConfig)) {
            $iv = trim((string)$newConfig['syslog_keep_interval_s']);
            $newConfig['syslog_keep_interval_s'] = ctype_digit($iv)
                ? (string)max(60, min(86400, (int)$iv))
                : (string)(self::getConfig()['syslog_keep_interval_s'] ?? '300');
        }
        if (isset($newConfig['storage_upper_mode'])) {
            $newConfig['storage_upper_mode'] = ((string)$newConfig['storage_upper_mode'] === 'disk') ? 'disk' : 'zram';
        }
        // CODEX_TOOL_QUESTIONS.md (#1343): accept only the three person-facing choices.
        if (array_key_exists('codex_tool_questions', $newConfig)) {
            $newConfig['codex_tool_questions'] = CodexToolQuestions::normalize($newConfig['codex_tool_questions']);
        }

        // AGENT_TEMP_FOLDER.md R2: the three settings of the agent temporary folder. A refused value is never
        // stored: the stored one stays (UtilityHandler::save tells the person the reason).
        if (array_key_exists('agent_tmp_warn_mb', $newConfig)) {
            $newConfig['agent_tmp_warn_mb'] = AgentTempService::normaliseWarnMb($newConfig['agent_tmp_warn_mb']);
        }
        if (array_key_exists('ram_disk_warn_pct', $newConfig)) $newConfig['ram_disk_warn_pct'] = RamDiskWarnService::normalisePct($newConfig['ram_disk_warn_pct']);
        if (array_key_exists('ram_disk_tell_agent', $newConfig)) $newConfig['ram_disk_tell_agent'] = ((string)$newConfig['ram_disk_tell_agent'] === '0') ? '0' : '1';
        if (array_key_exists('agent_tmp_location', $newConfig) || array_key_exists('agent_tmp_path', $newConfig)) {
            $cur = self::getConfig();
            $wantLoc = $newConfig['agent_tmp_location'] ?? ($cur['agent_tmp_location'] ?? 'ram');
            $wantPath = $newConfig['agent_tmp_path'] ?? ($cur['agent_tmp_path'] ?? '');
            $chk = AgentTempService::checkSetting($wantLoc, $wantPath);
            if ($chk['ok']) {
                $newConfig['agent_tmp_location'] = $chk['location'];
                if (array_key_exists('agent_tmp_path', $newConfig) || $chk['location'] === 'pool') $newConfig['agent_tmp_path'] = $chk['path'];
            } else {
                unset($newConfig['agent_tmp_location'], $newConfig['agent_tmp_path']);
            }
        }

        // #1228: opencode2_session_tabs is on or off. Anything else is off.
        if (array_key_exists('opencode2_session_tabs', $newConfig)) {
            $newConfig['opencode2_session_tabs'] = ((string)$newConfig['opencode2_session_tabs'] === 'on') ? 'on' : 'off';
        }
        // RESPONSIVE_PRIORITY.md: responsive_priority is 0 or 1. Anything else is 0.
        if (array_key_exists('responsive_priority', $newConfig)) {
            $newConfig['responsive_priority'] = ((string)$newConfig['responsive_priority'] === '1') ? '1' : '0';
        }
        // WEB_CHAT_VIEW.md (#1329): a bad value must never enable chat permission answers.
        if (array_key_exists('chat_permission_answers', $newConfig)) {
            $newConfig['chat_permission_answers'] = ((string)$newConfig['chat_permission_answers'] === '1') ? '1' : '0';
        }
        // WEB_CHAT_VIEW.md wave 2 (#1405): an allowance reads as On only for exactly '1'. A bad level or engine keeps the safe value.
        foreach (['chat_allow_stop', 'chat_allow_model', 'chat_claude_events', 'chat_pictures', 'chat_picture_files', 'chat_agent_pictures', 'chat_activity_output', 'chat_activity_thoughts', 'chat_question_answers', 'chat_allow_files'] as $chatFlag) {
            if (array_key_exists($chatFlag, $newConfig)) $newConfig[$chatFlag] = ((string)$newConfig[$chatFlag] === '1') ? '1' : '0';
        }
        if (array_key_exists('chat_files_keep_days', $newConfig)) $newConfig['chat_files_keep_days'] = (!is_array($newConfig['chat_files_keep_days']) && in_array((string)$newConfig['chat_files_keep_days'], ['30', '90', '365'], true)) ? (string)$newConfig['chat_files_keep_days'] : '0';
        // A confirm is the stricter side when On: a bad value keeps the confirm On.
        foreach (['chat_confirm_stop', 'chat_confirm_commands'] as $chatConfirm) {
            if (array_key_exists($chatConfirm, $newConfig)) $newConfig[$chatConfirm] = ((string)$newConfig[$chatConfirm] === '0') ? '0' : '1';
        }
        if (array_key_exists('chat_command_level', $newConfig)) {
            $level = strtolower(trim((string)$newConfig['chat_command_level']));
            $newConfig['chat_command_level'] = in_array($level, ['all', 'safe', 'none'], true) ? $level : 'safe';
        }
        if (array_key_exists('chat_send_mode', $newConfig)) {
            $newConfig['chat_send_mode'] = (!is_array($newConfig['chat_send_mode']) && strtolower(trim((string)$newConfig['chat_send_mode'])) === 'now') ? 'now' : 'wait';
        }
        if (array_key_exists('relay_notify_all', $newConfig)) {
            $newConfig['relay_notify_all'] = (!is_array($newConfig['relay_notify_all']) && trim((string)$newConfig['relay_notify_all']) === '1') ? '1' : '0';
        }
        if (array_key_exists('relay_message_text', $newConfig)) {
            $newConfig['relay_message_text'] = (!is_array($newConfig['relay_message_text']) && strtolower(trim((string)$newConfig['relay_message_text'])) === 'text') ? 'text' : 'notice';
        }
        if (array_key_exists('relay_send_mode', $newConfig)) {
            $newConfig['relay_send_mode'] = (!is_array($newConfig['relay_send_mode']) && strtolower(trim((string)$newConfig['relay_send_mode'])) === 'now') ? 'now' : 'wait';
        }
        if (array_key_exists('chat_engine_default', $newConfig)) {
            $newConfig['chat_engine_default'] = strtolower(trim((string)$newConfig['chat_engine_default'])) === 'acp' ? 'acp' : 'terminal';
        }

        // SECRET_GUARD.md (#1017): protections are binary, and a bad sweep interval keeps the safe default.
        foreach (['secret_mcp_only', 'secret_snapshot_redaction', 'secret_live_sweep', 'guard_hide_credentials_helpers', 'guard_helper_secrets', 'hub_secret_launcher'] as $secretGuardKey) {
            if (array_key_exists($secretGuardKey, $newConfig)) {
                $newConfig[$secretGuardKey] = ((string)$newConfig[$secretGuardKey] === '0') ? '0' : '1';
            }
        }
        if (array_key_exists('secret_sweep_interval_minutes', $newConfig)) {
            $newConfig['secret_sweep_interval_minutes'] = (string)SecretGuardService::normaliseInterval($newConfig['secret_sweep_interval_minutes']);
        }
        if (array_key_exists('secret_sweep_limit_seconds', $newConfig)) {
            $newConfig['secret_sweep_limit_seconds'] = (string)SecretGuardService::normaliseSweepLimitSeconds($newConfig['secret_sweep_limit_seconds']);
        }
        if (array_key_exists('secret_sweep_speed', $newConfig)) {
            $newConfig['secret_sweep_speed'] = SecretGuardService::normaliseSweepSpeed($newConfig['secret_sweep_speed']);
        }
        if (array_key_exists('secret_sweep_file_budget', $newConfig)) {
            $newConfig['secret_sweep_file_budget'] = (string)SecretGuardService::normaliseSweepFileBudget($newConfig['secret_sweep_file_budget']);
        }
        if (array_key_exists('secret_sweep_offpeak_start', $newConfig)) {
            $newConfig['secret_sweep_offpeak_start'] = (string)SecretGuardService::normaliseOffPeakHour($newConfig['secret_sweep_offpeak_start'], 1);
        }
        if (array_key_exists('secret_sweep_offpeak_end', $newConfig)) {
            $newConfig['secret_sweep_offpeak_end'] = (string)SecretGuardService::normaliseOffPeakHour($newConfig['secret_sweep_offpeak_end'], 5);
        }
        if (array_key_exists('secret_snapshot_limit_seconds', $newConfig)) {
            $newConfig['secret_snapshot_limit_seconds'] = (string)SecretGuardService::normaliseSnapshotLimitSeconds($newConfig['secret_snapshot_limit_seconds']);
        }

        // #1203: the boot disk write limit is 80 to 99 percent. A bad value becomes the default 95.
        if (array_key_exists('boot_write_limit_pct', $newConfig)) {
            $newConfig['boot_write_limit_pct'] = (string)BootSpaceService::writeLimitPct(['boot_write_limit_pct' => $newConfig['boot_write_limit_pct']]);
        }

        // AGENT_SPAWN_WORKSPACE.md: the helper-workspace settings. The two switches are 0 or 1. Each cap is a
        // whole number inside its range; a bad value becomes the default, never a stored odd number.
        foreach (['spawn_enabled', 'spawn_allow_unattended', 'move_enabled', 'move_carry_history'] as $spawnFlag) {
            if (array_key_exists($spawnFlag, $newConfig)) {
                $newConfig[$spawnFlag] = ((string)$newConfig[$spawnFlag] === '1') ? '1' : '0';
            }
        }
        // #982 slice 5: the days to keep the source copy (1 to 90) and the move rate limit (0 to 10000 MB per second, 0 = no limit). A bad value becomes the default.
        // APPROVAL_LIMITS.md (#1321): the open-proposal limit (0 to 50) and the expiry in days (0 to 365); 0 turns the rule off.
        foreach (['move_keep_days' => [1, 90, 14], 'move_bandwidth_mbps' => [0, 10000, 0], 'approval_max_open_per_workspace' => [0, 50, 5], 'approval_expiry_days' => [0, 365, 7], 'oc2_model_wait_minutes' => [0, 240, 5], 'oc2_failed_runs_notice' => [0, 20, 3]] as $moveKey => [$moveMin, $moveMax, $moveDefault]) {
            if (array_key_exists($moveKey, $newConfig)) {
                $moveRaw = $newConfig[$moveKey];
                $moveOk = is_scalar($moveRaw) && preg_match('/^\\d{1,5}$/D', (string)$moveRaw) === 1 && (int)$moveRaw >= $moveMin && (int)$moveRaw <= $moveMax;
                $newConfig[$moveKey] = (string)($moveOk ? (int)$moveRaw : $moveDefault);
            }
        }
        if (array_key_exists('low_memory_protect', $newConfig)) $newConfig['low_memory_protect'] = ((string)$newConfig['low_memory_protect'] === '0') ? '0' : '1';
        foreach (['low_memory_keep_pct' => [1, 50, 10], 'spawn_max_children' => [1, 10, 8], 'spawn_max_total' => [1, 20, 16], 'spawn_max_per_agent' => [1, 10, 8], 'spawn_close_wait_minutes' => [1, 120, 10], 'spawn_close_force_minutes' => [1, 120, 15]] as $spawnCap => [$capMin, $capMax, $capDefault]) {
            if (array_key_exists($spawnCap, $newConfig)) {
                $capRaw = $newConfig[$spawnCap];
                $capOk = is_scalar($capRaw) && preg_match('/^\d{1,3}$/D', (string)$capRaw) === 1
                    && (int)$capRaw >= $capMin && (int)$capRaw <= $capMax;
                $newConfig[$spawnCap] = (string)($capOk ? (int)$capRaw : $capDefault);
            }
        }

        // CODEX_REMOTE_APP.md (#974): flags are 0 or 1; byte and timeout limits use 0 for No limit.
        foreach (['codex_remote_enabled', 'codex_remote_show_default', 'codex_remote_share_default', 'codex_remote_restrict_default', 'codex_remote_ip_pin_default'] as $crFlag) {
            if (array_key_exists($crFlag, $newConfig)) {
                $newConfig[$crFlag] = ((string)$newConfig[$crFlag] === '1') ? '1' : '0';
            }
        }
        if (array_key_exists('codex_remote_ip_pin_addr', $newConfig)) {
            $newConfig['codex_remote_ip_pin_addr'] = (string)(CodexRemoteService::cleanFrom((string)$newConfig['codex_remote_ip_pin_addr']) ?? '');
        }
        if (array_key_exists('codex_remote_conversations_default', $newConfig)
            && !in_array((string)$newConfig['codex_remote_conversations_default'], ['running', 'shown'], true)) {
            $newConfig['codex_remote_conversations_default'] = 'running';
        }
        foreach (['codex_remote_max_message_bytes' => '16777216', 'codex_remote_max_buffer_bytes' => '33554432'] as $crLimit => $crDefault) {
            if (array_key_exists($crLimit, $newConfig)) {
                $raw = (string)$newConfig[$crLimit];
                $newConfig[$crLimit] = preg_match('/^\d{1,10}$/D', $raw) ? (string)min(67108864, (int)$raw) : $crDefault;
            }
        }
        foreach (['codex_remote_stalled_timeout' => '30', 'codex_remote_setup_timeout' => '10'] as $crTimeout => $crDefault) {
            if (array_key_exists($crTimeout, $newConfig)) {
                $raw = (string)$newConfig[$crTimeout];
                $newConfig[$crTimeout] = preg_match('/^\d{1,10}$/D', $raw) ? (string)min(3600, (int)$raw) : $crDefault;
            }
        }
        if (array_key_exists('codex_remote_upgrade_stop_default', $newConfig)) {
            $newConfig['codex_remote_upgrade_stop_default'] = ((string)$newConfig['codex_remote_upgrade_stop_default'] === '1') ? '1' : '0';
        }
        if (array_key_exists('codex_remote_upgrade_block_seconds', $newConfig)) {
            $raw = (string)$newConfig['codex_remote_upgrade_block_seconds'];
            $newConfig['codex_remote_upgrade_block_seconds'] = preg_match('/^\d{1,10}$/D', $raw) ? (string)min(3600, (int)$raw) : '300';
        }
        foreach (['codex_remote_max_connections' => [16, 64], 'codex_remote_max_connections_per_device' => [4, 16]] as $crConnections => [$crDefault, $crMax]) {
            if (array_key_exists($crConnections, $newConfig)) {
                $raw = (string)$newConfig[$crConnections];
                $valid = preg_match('/^\d{1,3}$/D', $raw) === 1 && (int)$raw >= 1 && (int)$raw <= $crMax;
                $newConfig[$crConnections] = (string)($valid ? (int)$raw : $crDefault);
            }
        }

        // NOTICE_ROUTING.md (#1310): a level is one of the four words; a bad value becomes the default. The approvals flag is 0 or 1.
        if (array_key_exists('notice_push_level', $newConfig)) {
            $newConfig['notice_push_level'] = NoticeRouter::cleanLevel($newConfig['notice_push_level']);
        }
        if (array_key_exists('notice_push_approvals', $newConfig)) {
            $newConfig['notice_push_approvals'] = ((string)$newConfig['notice_push_approvals'] === '1') ? '1' : '0';
        }
        // NOTICE_TRAY_SETTINGS.md (#1311): each tray key is one of its allowed words; a bad value becomes the default.
        foreach (TrayVisibility::keys() as $trayKey) {
            if (array_key_exists($trayKey, $newConfig)) $newConfig[$trayKey] = TrayVisibility::cleanValue($trayKey, $newConfig[$trayKey]);
        }

        // AGENT_RUN_ENTRY_POINT.md: the script-run settings. The two switches are 0 or 1. Each number is inside its
        // range; a bad value becomes the default, never a stored odd number.
        foreach (['run_enabled', 'run_notify_routine', 'run_stray_sweep', 'run_keep_open'] as $runFlag) {
            if (array_key_exists($runFlag, $newConfig)) {
                $newConfig[$runFlag] = ((string)$newConfig[$runFlag] === '1') ? '1' : '0';
            }
        }
        foreach (['run_max_concurrent' => [1, 10, 2], 'run_daily_budget' => [1, 500, 6], 'run_cooldown_hours' => [0, 720, 24], 'run_approval_hours' => [1, 168, 24], 'run_max_minutes' => [1, 1440, 60], 'run_temp_keep_hours' => [1, 720, 24], 'run_keep_open_hours' => [0, 720, 24]] as $runCap => [$runMin, $runMax, $runDefault]) {
            if (array_key_exists($runCap, $newConfig)) {
                $runRaw = $newConfig[$runCap];
                $runOk = is_scalar($runRaw) && preg_match('/^\d{1,4}$/D', (string)$runRaw) === 1
                    && (int)$runRaw >= $runMin && (int)$runRaw <= $runMax;
                $newConfig[$runCap] = (string)($runOk ? (int)$runRaw : $runDefault);
            }
        }

        // SETTINGS_2026_11.md: the settings of #1005. A bad value is never stored; it becomes the default (or, for a list,
        // the stored value).
        if (array_key_exists('run_cpu_cores', $newConfig)) $newConfig['run_cpu_cores'] = RunLimits::cleanCores($newConfig['run_cpu_cores']);
        if (array_key_exists('run_memory_gb', $newConfig)) $newConfig['run_memory_gb'] = RunLimits::cleanMemoryGb($newConfig['run_memory_gb']);
        if (array_key_exists('run_max_pids', $newConfig)) $newConfig['run_max_pids'] = RunLimits::cleanPids($newConfig['run_max_pids']);
        if (array_key_exists('run_network', $newConfig)) $newConfig['run_network'] = RunLimits::cleanNetwork($newConfig['run_network']);
        if (array_key_exists('run_network_allow', $newConfig)) {
            $newConfig['run_network_allow'] = RunLimits::cleanAllowText($newConfig['run_network_allow'], (string)(self::getConfig()['run_network_allow'] ?? ''));
        }
        foreach (['spawn_max_minutes' => [0, 1440, 0], 'speech_max_chars' => [100, 2000, 500]] as $k => [$kMin, $kMax, $kDef]) {
            if (array_key_exists($k, $newConfig)) {
                $kRaw = $newConfig[$k];
                $kOk = is_scalar($kRaw) && preg_match('/^\d{1,4}$/D', (string)$kRaw) === 1 && (int)$kRaw >= $kMin && (int)$kRaw <= $kMax;
                $newConfig[$k] = (string)($kOk ? (int)$kRaw : $kDef);
            }
        }
        if (array_key_exists('spawn_on_timeout', $newConfig)) {
            $newConfig['spawn_on_timeout'] = in_array((string)$newConfig['spawn_on_timeout'], ['notify', 'stop', 'close'], true) ? (string)$newConfig['spawn_on_timeout'] : 'notify';
        }
        foreach (['screen_read_default', 'screen_type_default'] as $k) {
            if (array_key_exists($k, $newConfig)) $newConfig[$k] = ((string)$newConfig[$k] === '0') ? '0' : '1';
        }
        if (array_key_exists('spawn_allow_nested', $newConfig)) $newConfig['spawn_allow_nested'] = ((string)$newConfig['spawn_allow_nested'] === '1') ? '1' : '0';
        if (array_key_exists(HelperCommandLevel::CONFIG_KEY, $newConfig)) $newConfig[HelperCommandLevel::CONFIG_KEY] = HelperCommandLevel::normalize($newConfig[HelperCommandLevel::CONFIG_KEY]);
        if (array_key_exists('relay_retention_days', $newConfig)) {
            $newConfig['relay_retention_days'] = in_array((string)$newConfig['relay_retention_days'], ['0', '7', '30', '60', '180'], true) ? (string)$newConfig['relay_retention_days'] : '60';
        }
        if (array_key_exists('graduated_retention_days', $newConfig)) {
            $newConfig['graduated_retention_days'] = in_array((string)$newConfig['graduated_retention_days'], ['0', '7', '14', '30', '90'], true) ? (string)$newConfig['graduated_retention_days'] : '14';
        }
        if (array_key_exists('speech_quiet_hours', $newConfig)) {
            $q = is_scalar($newConfig['speech_quiet_hours']) ? trim((string)$newConfig['speech_quiet_hours']) : '';
            $newConfig['speech_quiet_hours'] = ($q === '' || preg_match('/^([01]\d|2[0-3]):[0-5]\d-([01]\d|2[0-3]):[0-5]\d$/D', $q) === 1)
                ? $q : (string)(self::getConfig()['speech_quiet_hours'] ?? '');
        }
        // SETTINGS_2026_11.md S11: the allowed sub-agent kinds are a comma list of agent ids (empty = every kind).
        if (array_key_exists('spawn_allowed_agents', $newConfig)) {
            $ids = [];
            foreach (preg_split('/[\s,]+/', is_scalar($newConfig['spawn_allowed_agents']) ? (string)$newConfig['spawn_allowed_agents'] : '', -1, PREG_SPLIT_NO_EMPTY) ?: [] as $id) {
                if (preg_match('/^[a-z0-9][a-z0-9_-]{0,40}$/D', $id) === 1) $ids[$id] = $id;
            }
            $newConfig['spawn_allowed_agents'] = implode(',', array_values($ids));
        }
        // SETTINGS_2026_11.md S12: extra folders for the share guard: full paths, one on each line, never a path with "..".
        foreach (['guard_extra_folders', 'guard_ignore_folders'] as $k) {
            if (array_key_exists($k, $newConfig)) {
                $lines = [];
                foreach (preg_split('/[\r\n,]+/', is_scalar($newConfig[$k]) ? (string)$newConfig[$k] : '') ?: [] as $line) {
                    $line = rtrim(trim($line), '/');
                    if ($line !== '' && $line[0] === '/' && strlen($line) <= 300 && strpos($line, '..') === false && preg_match('/[\x00-\x1F\x7F]/', $line) !== 1) $lines[$line] = $line;
                }
                // One line, comma separated: the shell guard reads the file line by line.
                $newConfig[$k] = implode(',', array_values($lines));
            }
        }

        // Extra allowed folders for workspaces and the picker: the same line rules, and never a system or plugin folder
        // (ValidationService::isRefusedExtraBase). Stored on one line, comma separated.
        if (array_key_exists('extra_allowed_paths', $newConfig)) {
            $newConfig['extra_allowed_paths'] = implode(',', self::checkExtraAllowedPaths($newConfig['extra_allowed_paths'])['kept']);
        }

        // AGENT_RUN_ENTRY_POINT.md R19: the root of the temporary run folders is empty (the appdata pool path) or a full path
        // that AgentRunService accepts. A refused value is never stored; it becomes empty.
        if (array_key_exists('run_temp_root', $newConfig)) {
            $tempRoot = is_scalar($newConfig['run_temp_root']) ? rtrim(trim((string)$newConfig['run_temp_root']), '/') : '';
            if ($tempRoot !== '' && class_exists('\\AICliAgents\\Services\\AgentRunService') && AgentRunService::tempRootProblem($tempRoot) !== null) $tempRoot = '';
            $newConfig['run_temp_root'] = $tempRoot;
        }

        // HUMAN_ACTOR_IDENTITY.md R3: the display name is one short line of plain text.
        if (array_key_exists('human_display_name', $newConfig)) {
            $newConfig['human_display_name'] = is_scalar($newConfig['human_display_name'])
                ? HumanIdentity::sanitizeDisplay((string)$newConfig['human_display_name']) : '';
            HumanIdentity::reset();
        }

        // FEATURE_SWITCHES.md (#1010): each feature switch is 0 or 1. A bad value becomes the default of the feature.
        foreach (FeatureSwitches::keys() as $featureKey) {
            if (array_key_exists($featureKey, $newConfig)) $newConfig[$featureKey] = FeatureSwitches::normalise($featureKey, $newConfig[$featureKey]);
        }

        // UX_SAFETY_AND_RECOVERY.md R1: confirm_close_busy is 0 or 1. A bad value keeps the safe default (ask).
        if (array_key_exists('confirm_close_busy', $newConfig)) {
            $newConfig['confirm_close_busy'] = ((string)$newConfig['confirm_close_busy'] === '0') ? '0' : '1';
        }

        // NON_NPM_INSTALLER.md (#996): auto_update_script_agents is 0 or 1. A bad value keeps the safe default (off).
        if (array_key_exists('auto_update_script_agents', $newConfig)) {
            $newConfig['auto_update_script_agents'] = ((string)$newConfig['auto_update_script_agents'] === '1') ? '1' : '0';
        }

        // BOOT_DISK_SPACE.md R4: keep_previous_version is 0 or 1.
        if (isset($newConfig['keep_previous_version'])) {
            $newConfig['keep_previous_version'] = ((string)$newConfig['keep_previous_version'] === '0') ? '0' : '1';
        }

        if (array_key_exists('agent_timezone', $newConfig)) {
            $newConfig['agent_timezone'] = TimezoneService::normalise((string)$newConfig['agent_timezone']);
        }
        if (isset($newConfig['relay_notice_style'])) {
            $st = (string)$newConfig['relay_notice_style'];
            $newConfig['relay_notice_style'] = in_array($st, \AICliAgents\Services\RelayNoticeWording::STYLES, true) ? $st : 'short';
        }
        if (isset($newConfig['relay_notice_resend_minutes'])) {
            $newConfig['relay_notice_resend_minutes'] = (string)max(1, min(240, (int)$newConfig['relay_notice_resend_minutes']));
        }
        if (isset($newConfig['relay_notice_custom'])) {
            $newConfig['relay_notice_custom'] = trim((string)preg_replace('/[\r\n]+/', ' ', (string)$newConfig['relay_notice_custom']));
            if (strlen($newConfig['relay_notice_custom']) > \AICliAgents\Services\RelayNoticeWording::CUSTOM_MAX) {
                $newConfig['relay_notice_custom'] = substr($newConfig['relay_notice_custom'], 0, \AICliAgents\Services\RelayNoticeWording::CUSTOM_MAX);
            }
        }
        if (isset($newConfig['relay_dm_mode'])) {
            $mode = (string)$newConfig['relay_dm_mode'];
            $newConfig['relay_dm_mode'] = in_array($mode, \AICliAgents\Services\RelayNoticeWording::DM_MODES, true)
                ? $mode : \AICliAgents\Services\RelayNoticeWording::DEFAULT_DM_MODE;
        }
        if (isset($newConfig['relay_dm_act_custom'])) {
            $newConfig['relay_dm_act_custom'] = trim((string)preg_replace('/[\r\n]+/', ' ', (string)$newConfig['relay_dm_act_custom']));
            if (strlen($newConfig['relay_dm_act_custom']) > \AICliAgents\Services\RelayNoticeWording::CUSTOM_MAX) {
                $newConfig['relay_dm_act_custom'] = substr($newConfig['relay_dm_act_custom'], 0, \AICliAgents\Services\RelayNoticeWording::CUSTOM_MAX);
            }
        }

        // #1180: a config file that this save creates already has the new defaults. It gets the marker of the one-time
        // spawn limit migration, so the next read does not write the file again.
        $freshConfigFile = !file_exists(self::configPath());
        $config = self::getConfig();
        $oldAgentPath = StoragePathResolver::agentPersistPathFromConfig($config);
        $newAgentPath = $newConfig['agent_storage_path'] ?? $oldAgentPath;
        
        // #753: the same rule as the shell (home path, then agent path, then the flash default).
        require_once __DIR__ . '/StoragePathResolver.php';
        $oldHomePath = StoragePathResolver::homePersistPathFromConfig($config);
        $newHomePath = $newConfig['home_storage_path'] ?? $oldHomePath;
        $oldVersionSchedule = $config['version_check_schedule'] ?? '0 6 * * *';
        $oldHealthSchedule  = $config['health_check_schedule'] ?? '*/30 * * * *';
        $oldAdminTools      = (string)($config['admin_tools_enabled'] ?? '0');
        $oldCodexToolQuestions = CodexToolQuestions::serverChoice($config);
        $oldShfsGuard       = (string)($config['shfs_guard'] ?? '1');
        $oldHubLauncher     = (string)($config['hub_secret_launcher'] ?? '1');
        $oldVoiceEnabled    = (string)($config['voice_enabled'] ?? '0');
        $oldNotebookEnabled = (string)($config['notebook_enabled'] ?? '1');
        $oldResponsive      = (string)($config['responsive_priority'] ?? '0');
        // FEATURE_SWITCHES.md (#1010): the switches whose change needs more than a stored value.
        $oldFeatureStates   = FeatureSwitches::states($config);

        $changedKeys = [];
        foreach ($newConfig as $key => $val) {
            if ($key === 'csrf_token') continue;
            $oldVal = $config[$key] ?? '';
            if ((string)$oldVal !== (string)$val) {
                $changedKeys[] = "$key ($oldVal -> $val)";
            }
        }

        // D-405: Storage path migration is now handled by the dedicated execute_migrate AJAX action
        // with progress tracking. saveConfig only saves the config file — no file moves here.

        $configBefore = $config;
        $config = array_merge($config, $newConfig);
        if ($freshConfigFile) $config[self::SPAWN_CAP_MIGRATION_MARKER] = '1';

        if (!self::writeConfigFile($config)) {
            LogService::log("Error saving configuration to " . self::configPath(), LogService::LOG_ERROR, "ConfigService");
            return false;
        }

        // ACTIVITY_TRAY.md (2026-11-16, #999): every save path ends here, so this is the one place that records a change
        // of a protection or limit (Activity tray and event ledger). An unchanged value or an unlisted key writes nothing.
        ProtectionChangeRecorder::record($configBefore, $config);
        // STAY_LOGGED_IN.md (#1506): a shorter time and Off count at once for the devices on the list.
        if ((string)($configBefore['stay_login_days'] ?? '') !== (string)($config['stay_login_days'] ?? '')) StayLoginService::sweep((int)($config['stay_login_days'] ?? 0));

        if ($notify) {
            if (empty($changedKeys)) {
                LogService::log("Plugin configuration saved with no logical changes.", LogService::LOG_INFO, "ConfigService");
            } else {
                LogService::log("Successfully updated plugin configuration. Changed keys: " . implode(", ", $changedKeys), LogService::LOG_INFO, "ConfigService");
                LifecycleLogService::log(LifecycleLogService::LEVEL_INFO, 'config', 'config_saved', ['changed_keys' => $changedKeys]);
            }
        }

        // RESPONSIVE_PRIORITY.md R4: a real change of the setting applies (on) or resets (off) at once.
        $newResponsive = (string)($config['responsive_priority'] ?? '0');
        if ($newResponsive !== $oldResponsive) {
            self::runResponsivePriority($newResponsive === '1' ? 'apply' : 'reset');
        }

        // Update cron job if version check schedule changed
        $newSchedule = $config['version_check_schedule'] ?? '';
        $featureStates = FeatureSwitches::states($config);
        $featureMoved = static fn(string $key): bool => ($featureStates[$key] ?? '') !== ($oldFeatureStates[$key] ?? '');
        if ($newSchedule !== $oldVersionSchedule || $featureMoved('version_checks_enabled')) {
            self::updateVersionCheckCron($newSchedule);
        }

        // R-09: update cron job if health check schedule changed
        $newHealthSchedule = $config['health_check_schedule'] ?? '';
        if ($newHealthSchedule !== $oldHealthSchedule || $featureMoved('health_checks_enabled')) {
            self::updateHealthCheckCron($newHealthSchedule);
        }
        // The Home backup switch removes or restores the backup schedules.
        if ($featureMoved('backup_enabled')) {
            try { BackupCronService::sync($config); } catch (\Throwable $e) { LogService::log('Backup schedule sync after a switch change failed: ' . $e->getMessage(), LogService::LOG_WARN, 'ConfigService'); }
        }

        // PLUGIN_MANAGEMENT_TOOLS.md: keep the plugin-management MCP server and
        // its projected skill in step with the setting the instant it is saved,
        // so the switch does not wait for the next boot to take effect.
        //
        // Gated on an actual CHANGE, exactly like the two cron schedules above.
        // ensureMcpRegistered() is a cheap no-op when the stored registration
        // already agrees, but saveConfig() is called from far more places than the
        // settings screen, and an unconditional call makes every one of them read
        // the Config Hub store to answer a question nobody asked. InitService still
        // calls it unconditionally at boot, which is where the self-heal belongs.
        $newAdminTools = (string)($config['admin_tools_enabled'] ?? '0');
        // The same server carries the Notebook tools, so a change of the Notebook switch counts too (#483).
        $notebookSwitchMoved = (string)($config['notebook_enabled'] ?? '1') !== $oldNotebookEnabled;
        if (($newAdminTools !== $oldAdminTools || $notebookSwitchMoved) && \class_exists(AdminMcpTools::class)) {
            try {
                AdminMcpTools::ensureMcpRegistered();
            } catch (\Throwable $e) {
                LogService::log("AdminMcpTools::ensureMcpRegistered() failed after config save: " . $e->getMessage(), LogService::LOG_WARN, "ConfigService");
            }
        }

        // AGENT_INJECTED_GUIDANCE.md R6: the guidance block in each agent's instruction file names the Voice and
        // Notebook features only while they are on, so a real change of one of the three switches writes it again.
        // admin_tools_enabled already re-projects through ensureMcpRegistered(); this covers the other two keys.
        $newNotebookEnabled = (string)($config['notebook_enabled'] ?? '1');
        // SHFS_RECURSIVE_READ_GUARD.md R13: the guard hooks are projected by the same pass; a real change of the
        // switch writes them (on) or removes them (off) at once.
        $shfsGuardChanged = (string)($config['shfs_guard'] ?? '1') !== $oldShfsGuard;
        $guidanceChanged = ($newAdminTools !== $oldAdminTools)
            || $featureMoved('relay_enabled')
            || $featureMoved('hub_enabled')
            || $shfsGuardChanged
            || ((string)($config['voice_enabled'] ?? '0') !== $oldVoiceEnabled)
            || ($newNotebookEnabled !== $oldNotebookEnabled);
        if ($guidanceChanged && \class_exists(\AICliAgents\Services\Hub\HubProjector::class)) {
            try {
                \AICliAgents\Services\Hub\HubProjector::projectPolicy();
            } catch (\Throwable $e) {
                LogService::log("HubProjector::projectPolicy() failed after config save: " . $e->getMessage(), LogService::LOG_WARN, "ConfigService");
            }
        }

        // FEATURE_SWITCHES.md (#1010): the Relay switch and the Config Hub switch change what the Hub writes into each agent,
        // so a real change projects again at once (on: the entries come back; off: the plugin withdraws them from the agent files).
        // HUB_SECRET_LAUNCHER.md (#1126): the launcher setting changes what the Hub writes for a server with a secret.
        $hubLauncherMoved = (string)($config['hub_secret_launcher'] ?? '1') !== $oldHubLauncher;
        $codexToolQuestionsMoved = CodexToolQuestions::serverChoice($config) !== $oldCodexToolQuestions;
        if ($featureMoved('relay_enabled') || $featureMoved('hub_enabled') || $hubLauncherMoved || $codexToolQuestionsMoved) {
            try {
                \AICliAgents\Services\Hub\HubProjector::projectAll();
            } catch (\Throwable $e) {
                LogService::log("HubProjector::projectAll() failed after a feature or Codex tool question setting change: " . $e->getMessage(), LogService::LOG_WARN, "ConfigService");
            }
        }

        // FEATURE_SWITCHES.md (#1010): the Relay HTTPS listener follows the Relay switch. Off: it stops now (by pid file and identity check).
        // On: it starts again when the listener's own consent is on. The supervisor audit does the same every 30 seconds.
        if ($featureMoved('relay_enabled') && \class_exists(AgentRelayService::class)) {
            try {
                AgentRelayService::ensureHttpListener();
            } catch (\Throwable $e) {
                LogService::log("AgentRelayService::ensureHttpListener() failed after the Relay switch moved: " . $e->getMessage(), LogService::LOG_WARN, "ConfigService");
            }
        }

        // VOICE_SWITCHES.md R8: tell every open tab the global switch moved,
        // through the SAME `aicli_voice` channel a spoken clip uses — but
        // never on a no-op save (a memory rule from an earlier incident: a
        // publisher that fires on every save, not only on a real change,
        // storms every open tab). Gated on an actual CHANGE, exactly like the
        // admin_tools_enabled hook above.
        $newVoiceEnabled = (string)($config['voice_enabled'] ?? '0');
        if ($newVoiceEnabled !== $oldVoiceEnabled && \class_exists(VoiceService::class)) {
            try {
                VoiceService::publishState($newVoiceEnabled === '1');
            } catch (\Throwable $e) {
                LogService::log("VoiceService::publishState() failed after config save: " . $e->getMessage(), LogService::LOG_WARN, "ConfigService");
            }
        }

        return true;
    }

    /**
     * Updates the cron job for agent version checking.
     */
    /**
     * A cron schedule that is SAFE to write into /etc/cron.d.
     *
     * 2026-09-09: both cron writers interpolated the stored schedule straight into the
     * file — `"# comment\n$schedule $script &> /dev/null\n"` — with no escaping. A value
     * containing a newline therefore writes an ARBITRARY ROOT CRON LINE. Nothing
     * user-facing could reach it (only the settings form writes the key, and the
     * plugin-management allow-list deliberately excludes both schedule keys for exactly
     * this reason), so this was a sharp edge rather than a live hole. It is still an
     * unvalidated write to /etc/cron.d as root, and it should not survive on trust.
     *
     * Accept only what cron actually needs: five whitespace-separated fields built from
     * digits, * / , - and the step/range syntax, or one of the @-shorthands cron
     * defines. Anything else — a newline above all — is refused and the caller leaves
     * the existing file alone rather than writing something it cannot vouch for.
     *
     * @return string '' when the schedule is unusable, otherwise the trimmed schedule.
     */
    public static function safeCronSchedule(string $schedule): string {
        $schedule = trim($schedule);
        if ($schedule === '') return '';
        // No control characters anywhere — a newline is the whole attack.
        if (preg_match('/[\x00-\x1F\x7F]/', $schedule)) return '';
        $shorthands = ['@reboot','@yearly','@annually','@monthly','@weekly','@daily','@midnight','@hourly'];
        if (in_array(strtolower($schedule), $shorthands, true)) return strtolower($schedule);
        $fields = preg_split('/\s+/', $schedule);
        if (!is_array($fields) || count($fields) !== 5) return '';
        foreach ($fields as $field) {
            if (!preg_match('#^[0-9*/,\-]+$#D', $field)) return '';
        }
        return $schedule;
    }

    /** CRON_JOB_REPORTING.md: the one script every plugin cron line goes through. */
    public const CRON_RUN_SCRIPT = '/usr/local/emhttp/plugins/unraid-aicliagents/src/scripts/cron-run.sh';

    /**
     * The command part of a plugin cron line: the job goes through cron-run.sh, which reports it
     * when the server has a job reporter and runs it as before when it has none. It also writes
     * the run record (R9). $interval is the seconds between two runs (JobRecordService::intervalFromCron),
     * or null when unknown; the flag --interval=N tells the runner and the jobs status.
     */
    public static function cronRunCommand(string $job, string $command, bool $frequent = false, ?int $interval = null): string {
        return '/bin/bash ' . self::CRON_RUN_SCRIPT . ' ' . $job . ($frequent ? ' --frequent' : '')
            . ($interval !== null && $interval > 0 ? ' --interval=' . $interval : '') . ' -- ' . $command;
    }

    /**
     * Where a plugin cron file lives. Unraid's update_cron joins every
     * /boot/config/plugins/<plugin>/*.cron file into the system crontab. A file in /etc/cron.d
     * named like the plugin is NOT read: that folder holds one crontab per Unix user (#885).
     */
    public static function pluginCronPath(string $name): string {
        return SecretPaths::flashRoot() . '/' . $name . '.cron';
    }

    /** Remove the old, inert /etc/cron.d file of a job (#885). AICLI_CRON_DIR redirects the folder for tests. */
    public static function removeLegacyCronFile(string $name): void {
        $dir = getenv('AICLI_CRON_DIR');
        @unlink((($dir !== false && $dir !== '') ? rtrim($dir, '/') : '/etc/cron.d') . '/unraid-aicliagents.' . $name);
    }

    /** Write a plugin cron file and drop the old inert one. Returns true when the file landed whole. */
    public static function writePluginCron(string $name, string $content): bool {
        $written = @file_put_contents(self::pluginCronPath($name), $content);
        self::removeLegacyCronFile($name);
        return $written !== false && $written === strlen($content);
    }

    public static function removePluginCron(string $name): void {
        @unlink(self::pluginCronPath($name));
        self::removeLegacyCronFile($name);
    }

    public static function updateVersionCheckCron(string $schedule): void {
        // FEATURE_SWITCHES.md (#1010): with the switch off the schedule is empty, and the cron file goes.
        if (!FeatureSwitches::enabled('versions')) $schedule = '';
        $script = '/usr/local/emhttp/plugins/unraid-aicliagents/src/scripts/agentcheck';

        if ($schedule !== '' && self::safeCronSchedule($schedule) === '') {
            LogService::log('Refused an unsafe version-check cron schedule; the existing schedule is unchanged.', LogService::LOG_ERROR, 'ConfigService');
            return;
        }

        if (empty($schedule)) {
            // Disabled — remove cron file
            self::removePluginCron('agent-check');
        } else {
            $content = "# AICliAgents: Agent version check schedule\n$schedule " . self::cronRunCommand('aicli-agent-check', $script, false, JobRecordService::intervalFromCron($schedule)) . " &> /dev/null\n";
            self::writePluginCron('agent-check', $content);
        }
        exec("/usr/local/sbin/update_cron 2>/dev/null");
        LogService::log("Version check cron updated: " . ($schedule ?: 'disabled'), LogService::LOG_INFO, "ConfigService");
    }

    /**
     * R-09 (Feature #1372): updates the cron job for the plugin health check.
     * Mirrors updateVersionCheckCron — empty schedule removes the cron file.
     */
    public static function updateHealthCheckCron(string $schedule): void {
        // FEATURE_SWITCHES.md (#1010): with the switch off the schedule is empty, and the cron file goes.
        if (!FeatureSwitches::enabled('health')) $schedule = '';
        $script = '/usr/local/emhttp/plugins/unraid-aicliagents/src/scripts/healthcheck.php';

        if ($schedule !== '' && self::safeCronSchedule($schedule) === '') {
            LogService::log('Refused an unsafe health-check cron schedule; the existing schedule is unchanged.', LogService::LOG_ERROR, 'ConfigService');
            return;
        }

        if (empty($schedule)) {
            // Disabled — remove cron file
            self::removePluginCron('health-check');
        } else {
            $content = "# AICliAgents: plugin health check schedule\n$schedule " . self::cronRunCommand('aicli-health-check', "/usr/bin/php $script", true, JobRecordService::intervalFromCron($schedule)) . " &> /dev/null\n";
            self::writePluginCron('health-check', $content);
        }
        exec("/usr/local/sbin/update_cron 2>/dev/null");
        LogService::log("Health check cron updated: " . ($schedule ?: 'disabled'), LogService::LOG_INFO, "ConfigService");
    }

    /** @var (callable(string):void)|null test seam: replaces the real start of priority.sh. */
    public static $responsivePrioritySpawner = null;

    /**
     * RESPONSIVE_PRIORITY.md R4: run priority.sh (apply, reset or auto) detached. The script
     * changes only an allow-list of processes and reads the setting itself in the auto mode.
     * Best effort: it never throws.
     */
    public static function runResponsivePriority(string $mode): void {
        if (!in_array($mode, ['apply', 'reset', 'auto'], true)) return;
        try {
            if (self::$responsivePrioritySpawner !== null) {
                (self::$responsivePrioritySpawner)($mode);
                return;
            }
            $script = dirname(__DIR__, 2) . '/scripts/priority.sh';
            if (!is_file($script)) return;
            UtilityService::spawnDetached(['/bin/bash', $script, $mode]);
        } catch (\Throwable $e) {
            LogService::log("priority.sh $mode could not start: " . $e->getMessage(), LogService::LOG_WARN, "ConfigService");
        }
    }

    /** @var (callable(string):bool)|null test seam: replaces FileStorage::ensureReady("home/<user>")->ok. */
    public static $homeReadyProbe = null;
    /** @var (callable():int)|null test seam for the persistent home-mount retry timer. */
    public static $homeMountBackoffClock = null;
    /** @var (callable(string):void)|null test seam for the one-per-state failure warning. */
    public static $homeMountUnavailableLogger = null;
    /** @var (callable(string,array<string,mixed>,bool):string)|null test seam for the failure-state fingerprint. */
    public static $homeMountFailureFingerprintProbe = null;

    private const HOME_MOUNT_RETRY_BASE_SECONDS = 30;
    private const HOME_MOUNT_RETRY_MAX_SECONDS = 300;

    /** The cross-request failure marker for one user's home. */
    public static function homeMountFailureMarkerPath(string $user): string {
        $safeUser = preg_replace('/[^a-zA-Z0-9_.-]/', '_', $user) ?: 'unknown';
        return rtrim(SecretPaths::stateRoot(), '/') . "/home_mount_failure_{$safeUser}.json";
    }

    private static function homeMountBackoffNow(): int {
        if (self::$homeMountBackoffClock !== null) return (int)(self::$homeMountBackoffClock)();
        return time();
    }

    /** Hash the inputs that can change whether a home mount can now succeed. */
    private static function homeMountFailureFingerprint(string $user, array $config, bool $mountRefused): string {
        if (self::$homeMountFailureFingerprintProbe !== null) {
            return (string)(self::$homeMountFailureFingerprintProbe)($user, $config, $mountRefused);
        }
        require_once __DIR__ . '/StoragePathResolver.php';
        require_once __DIR__ . '/StorageMountService.php';
        $persistPath = StoragePathResolver::homePersistPathFromConfig($config);
        $mountPath = UtilityService::getWorkDir($user) . '/home';
        $facts = [
            'user' => $user,
            'persist' => $persistPath,
            'backend' => (string)($config['storage_backend_mode'] ?? ''),
            'upper_mode' => (string)($config['home_upper_mode'] ?? ''),
            'migration' => StorageMountService::isMigrationInProgress(),
            'array_stop' => $mountRefused,
            'backing_mount' => StorageMountService::isBackingMountAvailable($persistPath),
            'mounted' => StorageMountService::isMounted($mountPath),
            'healthy' => StorageMountService::isHomeMountHealthy($user, null, $mountPath, $persistPath),
        ];
        return hash('sha256', (string)json_encode($facts));
    }

    /** @return array<string,mixed>|null */
    private static function readHomeMountFailureState(string $user): ?array {
        $raw = @file_get_contents(self::homeMountFailureMarkerPath($user));
        if (!is_string($raw) || $raw === '') return null;
        $state = json_decode($raw, true);
        return is_array($state) ? $state : null;
    }

    private static function writeHomeMountFailureState(string $user, array $state): void {
        $path = self::homeMountFailureMarkerPath($user);
        $dir = dirname($path);
        if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) return;
        try {
            $tmp = $path . '.tmp.' . getmypid() . '.' . bin2hex(random_bytes(4));
            $json = json_encode($state, JSON_UNESCAPED_SLASHES);
            if (!is_string($json) || @file_put_contents($tmp, $json) === false) {
                @unlink($tmp);
                return;
            }
            @chmod($tmp, 0600);
            if (!@rename($tmp, $path)) @unlink($tmp);
        } catch (\Throwable $e) {
            // A failed cache write must not block the safe unmounted-state path.
        }
    }

    private static function clearHomeMountFailureState(string $user): void {
        @unlink(self::homeMountFailureMarkerPath($user));
    }

    private static function homeMountFailureBackoffActive(?array $state, string $fingerprint, int $now): bool {
        return is_array($state)
            && isset($state['fingerprint'], $state['retry_at'])
            && is_string($state['fingerprint'])
            && hash_equals($state['fingerprint'], $fingerprint)
            && (int)$state['retry_at'] > $now;
    }

    /** Store one failure warning per stable state and increase the retry delay. */
    private static function recordHomeMountFailure(string $user, string $fingerprint, ?array $previous, string $fallback, bool $logWarning): void {
        $sameState = is_array($previous)
            && isset($previous['fingerprint'])
            && is_string($previous['fingerprint'])
            && hash_equals($previous['fingerprint'], $fingerprint);
        $failures = $sameState ? max(0, (int)($previous['failures'] ?? 0)) + 1 : 1;
        $delay = min(self::HOME_MOUNT_RETRY_MAX_SECONDS, self::HOME_MOUNT_RETRY_BASE_SECONDS * (2 ** min(4, $failures - 1)));
        $logged = $sameState && !empty($previous['logged']);
        if (!$logged && $logWarning) {
            $message = "getUserStatePath: home mount unavailable for '$user' — state goes to $fallback (outside the mount point) until the home mounts";
            if (self::$homeMountUnavailableLogger !== null) {
                (self::$homeMountUnavailableLogger)($message);
            } else {
                LogService::log($message, LogService::LOG_WARN, 'ConfigService');
            }
            $logged = true;
        }
        self::writeHomeMountFailureState($user, [
            'fingerprint' => $fingerprint,
            'failures' => $failures,
            'retry_at' => self::homeMountBackoffNow() + $delay,
            'logged' => $logged,
        ]);
    }

    /**
     * Pause (microseconds) before the one retry of a failed home mount. The default is
     * half a second. AICLI_HOME_MOUNT_RETRY_PAUSE_MS is a test-only override
     * (tests/bootstrap.php sets 0); production never sets it.
     */
    private static function homeMountRetryPauseUs(): int {
        $e = getenv('AICLI_HOME_MOUNT_RETRY_PAUSE_MS');
        if ($e !== false && $e !== '' && is_numeric($e) && (int)$e >= 0) return (int)$e * 1000;
        return 500000;
    }

    /**
     * #692: where state goes while the home mount is not available. The folder lies
     * OUTSIDE the mount point (work/<user>/home). A write into the bare mount point is
     * hidden when the overlay mounts on top of it, and the settings write is lost.
     */
    public static function unmountedStatePath(string $user): string {
        $safe = preg_replace('/[^a-zA-Z0-9_.-]/', '_', $user) ?: 'unknown';
        return rtrim(SecretPaths::stateRoot(), '/') . "/state_unmounted/$safe/.aicli";
    }

    /** @var (callable():bool)|null test seam: replaces the "mount refused while the array stops" check. */
    public static $arrayStopProbe = null;
    /** @var (callable(string):bool)|null test seam: replaces the "home storage is down with the array" check. */
    public static $arrayDownProbe = null;

    /** Issue #761: is a home mount refused now, because the array stops and the storage is on it? */
    private static function homeMountRefusedByArrayStop(): bool {
        if (self::$arrayStopProbe !== null) return (bool)(self::$arrayStopProbe)();
        require_once __DIR__ . '/StorageMountService.php';
        return StorageMountService::storageBlockedByArrayStop();
    }

    /** Issue #761: is the home storage missing by design, because the array is not started? */
    private static function homeStorageDownWithArray(string $user): bool {
        if (self::$arrayDownProbe !== null) return (bool)(self::$arrayDownProbe)($user);
        require_once __DIR__ . '/StorageMountService.php';
        require_once __DIR__ . '/StoragePathResolver.php';
        return StorageMountService::storageDownWithArray(StoragePathResolver::homePersistPath($user));
    }

    /** @var (callable(string):FileStorageReadiness)|null test seam for deferred home mounts. */
    public static $homeReadinessProbe = null;

    private static function homeReadiness(string $user): FileStorageReadiness {
        if (self::$homeReadinessProbe !== null) return (self::$homeReadinessProbe)($user);
        if (self::$homeReadyProbe !== null) {
            return FileStorageReadiness::fromExit((self::$homeReadyProbe)($user) ? 0 : 1, null);
        }
        return FileStorage::ensureReady("home/$user");   // Epic #1310: facade intent
    }

    /**
     * #692: move state that was written while the home was not mounted into the mounted
     * home. A file that already exists in the mounted home wins and is not overwritten.
     * What is left over (a conflict) is parked in state_unmounted_conflict/, so the next
     * call does not scan it again. Best effort: it never throws.
     */
    public static function adoptUnmountedState(string $user, string $statePath): int {
        $src = self::unmountedStatePath($user);
        if (!is_dir($src)) return 0;
        $moved = 0; $left = 0;
        try {
            @mkdir($statePath, 0755, true);
            $it = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($src, \FilesystemIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::SELF_FIRST
            );
            foreach ($it as $item) {
                $rel = substr($item->getPathname(), strlen($src) + 1);
                $dst = $statePath . '/' . $rel;
                if ($item->isDir()) { @mkdir($dst, 0755, true); continue; }
                if (file_exists($dst)) { $left++; continue; }
                if (@copy($item->getPathname(), $dst)) { @unlink($item->getPathname()); $moved++; } else { $left++; }
            }
        } catch (\Throwable $e) {
            $left++;
            LogService::log("getUserStatePath: could not adopt state written while '$user' was not mounted: " . $e->getMessage(), LogService::LOG_WARN, "ConfigService");
        }
        $top = dirname($src);
        if ($left === 0) {
            @shell_exec('rm -rf ' . escapeshellarg($top) . ' 2>/dev/null');   // nosemgrep: php.lang.security.exec-use.exec-use
        } else {
            $park = rtrim(SecretPaths::stateRoot(), '/') . '/state_unmounted_conflict/' . basename($top) . '-' . date('YmdHis');
            @mkdir(dirname($park), 0755, true);
            @rename($top, $park);
            LogService::log("getUserStatePath: $left file(s) written while '$user' was not mounted conflict with the mounted home; parked in $park", LogService::LOG_WARN, "ConfigService");
        }
        LogService::log("getUserStatePath: adopted $moved file(s) written while '$user' was not mounted", LogService::LOG_INFO, "ConfigService");
        return $moved;
    }

    /**
     * Helper to get the base path for user-specific state (.aicli inside their home).
     * D-333: Forces mount of home storage to ensure data is written to ZRAM/SquashFS stack.
     *
     * #692: when the mount is not available (after one retry), the path is NOT the bare
     * folder under the mount point. It is unmountedStatePath(), outside the mount point,
     * so a later mount cannot hide what was written. The next call that finds the mount
     * ready moves that state into the home (adoptUnmountedState).
     */
    public static function getUserStatePath() {
        self::refuseLiveStateInTests();
        $config = self::getConfig();
        $user = $config['user'] ?? 'root';
        if (empty($user)) $user = 'root';

        // A stable failure gets one persistent retry marker across PHP-FPM
        // requests. This prevents every UI poll and supervisor tick from
        // repeating the mount and warning. Only inspect mount state after a
        // failure or while a marker exists; the healthy path stays cheap.
        $hasFailureMarker = is_file(self::homeMountFailureMarkerPath($user));
        // Reading var.ini is only needed after a failure. Keep healthy state
        // lookups free of an array-stop probe on every UI or supervisor poll.
        $mountRefused = $hasFailureMarker ? self::homeMountRefusedByArrayStop() : false;
        $previousFailure = $hasFailureMarker ? self::readHomeMountFailureState($user) : null;
        $fingerprint = $hasFailureMarker ? self::homeMountFailureFingerprint($user, $config, $mountRefused) : '';
        $backoffActive = $hasFailureMarker
            && self::homeMountFailureBackoffActive($previousFailure, $fingerprint, self::homeMountBackoffNow());

        // Ensure home is mounted so we write into the OverlayFS stack, not the underlying rootfs.
        $ready = false;
        $readiness = FileStorageReadiness::fromExit(1, null);
        if (!$backoffActive) {
            $readiness = self::homeReadiness($user);
            $ready = $readiness->ok;
            if (!$ready && !$mountRefused) {
                // Check array-stop state after the first mount attempt fails.
                // A stopped array cannot recover from an immediate retry.
                $mountRefused = self::homeMountRefusedByArrayStop();
            }
            // Issue #761: while the array stops, the mount is refused on purpose. A retry cannot
            // succeed, so do not wait for it. State still goes to the fallback below, which is
            // outside the mount point: a refused mount never lets a write reach the bare folder.
            if (!$ready && !$mountRefused) {
                // The first mount can fail once (the mount point vanished between mkdir and mount, #692).
                $pause = self::homeMountRetryPauseUs();
                if ($pause > 0) usleep($pause);
                $readiness = self::homeReadiness($user);
                $ready = $readiness->ok;
            }
        }
        if (!$ready) {
            $fallback = self::unmountedStatePath($user);
            self::refuseLiveStateInTests($fallback);
            // Issue #761: expected while the array is down. Log it only otherwise, so an open
            // page does not write one line a second to syslog.
            $transientMoveDefer = $readiness->deferred && $readiness->deferReason === 'storage_move_active';
            if (!$backoffActive && !$transientMoveDefer) {
                if ($fingerprint === '') {
                    $fingerprint = self::homeMountFailureFingerprint($user, $config, $mountRefused);
                }
                $logWarning = !$mountRefused && !self::homeStorageDownWithArray($user);
                self::recordHomeMountFailure($user, $fingerprint, $previousFailure, $fallback, $logWarning);
            }
            self::ensureStateDirOwnedBy($fallback, $user);
            return $fallback;
        }

        if ($hasFailureMarker) self::clearHomeMountFailureState($user);

        // #646: the state root is injectable (AICLI_STATE_ROOT); tests/bootstrap.php redirects it.
        $homeDir = SecretPaths::stateRoot() . "/work/$user/home";
        $statePath = "$homeDir/.aicli";
        self::refuseLiveStateInTests($statePath);

        // Non-root user permission fix (2026-06-07): this runs as ROOT (web/emhttpd),
        // but the agent run-script writes .aicli/.exported_keys_* AS the session user.
        // Whichever side creates .aicli first owns it — and when a root write here
        // (workspaces.json, resumes, envs, autolaunch) wins, the dir is root-owned and
        // the non-root agent gets "Permission denied" creating files in it. Make .aicli
        // owned by the session user so BOTH root (web) and the agent (run-script) can
        // write. No-op for root sessions (root owns everything already).
        self::ensureStateDirOwnedBy($statePath, $user);

        self::adoptUnmountedState($user, $statePath);
        return $statePath;
    }

    /**
     * Pure decision: is this process a test run that has NOT loaded tests/bootstrap.php?
     * A PHPUnit TestCase class in memory means test code is running; the bootstrap defines
     * AICLI_TEST_TMP and points every path at a sandbox. Without it, a test (or a stand-in
     * runner) writes fixtures into the operator's LIVE state. On 2026-10-12 such a runner put
     * three fake workspaces, fake resume tokens and an empty auto-launch list into the real
     * store on .4 (Forgejo #473). Refusing here is cheap and exact.
     */
    public static function shouldRefuseLiveState(bool $phpunitLoaded, bool $sandboxDefined): bool
    {
        return $phpunitLoaded && !$sandboxDefined;
    }

    /**
     * Throw when test code runs against live state (see shouldRefuseLiveState).
     * #646: the constant alone is a heuristic (a stand-in runner can define it), so the
     * guard also compares real paths: while a PHPUnit TestCase class is loaded, the state
     * root, the flash root and every path in $paths must lie outside the live roots
     * (/tmp/unraid-aicliagents and /boot/config/plugins/unraid-aicliagents).
     */
    public static function refuseLiveStateInTests(string ...$paths): void
    {
        $phpunit = class_exists('PHPUnit\\Framework\\TestCase', false);
        if (self::shouldRefuseLiveState($phpunit, defined('AICLI_TEST_TMP'))) {
            throw new \RuntimeException('Refusing to use the live plugin state from test code: load tests/bootstrap.php (run the suite with ../ci/run unit), never a stand-in runner on the host.');
        }
        $bad = SecretPaths::livePathInTests($phpunit, array_merge([SecretPaths::stateRoot(), SecretPaths::flashRoot()], $paths));
        if ($bad !== null) {
            throw new \RuntimeException("Refusing to use the live plugin state from test code: $bad is a production path. Point AICLI_STATE_ROOT and AICLI_FLASH_ROOT at a temp folder (tests/bootstrap.php does).");
        }
    }

    /**
     * Pure decision: should the session user's .aicli state dir be chowned to them?
     * Extracted so the ownership policy is testable without real OS users / root.
     *
     * @param string   $user        Session user ('root' / '' => never).
     * @param int|null $currentUid  Current owner uid of the dir (null if dir absent/unstattable).
     * @param int|null $targetUid   The session user's uid (null if unresolvable).
     */
    public static function shouldChownStateDir(string $user, ?int $currentUid, ?int $targetUid): bool
    {
        if ($user === '' || $user === 'root') return false; // root owns everything
        if ($targetUid === null) return false;              // can't map user -> uid
        return $currentUid !== $targetUid;                  // chown unless already owned
    }

    /**
     * Ensure $dir exists and is owned by $user (recursively, to fix any root-created
     * children like workspaces.json / args/ left over from before this fix). Guarded
     * by shouldChownStateDir() so steady-state reads do no work.
     */
    private static function ensureStateDirOwnedBy(string $dir, string $user): void
    {
        if (!is_dir($dir)) {
            @mkdir($dir, 0755, true);
        }
        if (!function_exists('posix_getpwnam')) return;
        $pw = @posix_getpwnam($user);
        $targetUid = is_array($pw) ? (int)$pw['uid'] : null;
        $stat = @stat($dir);
        $currentUid = is_array($stat) ? (int)$stat['uid'] : null;
        if (!self::shouldChownStateDir($user, $currentUid, $targetUid)) return;
        // nosemgrep: php.lang.security.exec-use.exec-use
        @shell_exec("chown -R " . escapeshellarg($user) . " " . escapeshellarg($dir));
    }

    /**
     * #1001: the run user, as set in Settings ('root' when unset or not a valid name).
     */
    public static function runUser(): string {
        $u = self::getConfig()['user'] ?? 'root';
        return (is_string($u) && preg_match('/^[a-z_][a-z0-9_-]{0,31}$/Di', $u)) ? $u : 'root';
    }

    /**
     * #1001: create a plugin state folder with mode 0755 (never world-writable). When the
     * web process is root and the run user is not, each folder this call creates is given to
     * the run user, so the agent side can still write there and nobody else can. An existing
     * folder is not changed. Returns true when the folder exists afterwards.
     */
    public static function makeStateDir(string $dir): bool {
        if (is_dir($dir)) return true;
        $created = AtomicWriteService::missingAncestors(rtrim($dir, '/') . '/x');
        @mkdir($dir, 0755, true);
        if (!is_dir($dir)) return false;
        self::giveToRunUser($created);
        return true;
    }

    /**
     * #1001: set a state file to $mode (0644 by default, 0600 for a secret) and, when the web
     * process is root and the run user is not, give it to the run user.
     */
    public static function setStateFileMode(string $file, int $mode = 0644): void {
        @chmod($file, $mode);
        self::giveToRunUser([$file]);
    }

    /** @param list<string> $paths */
    private static function giveToRunUser(array $paths): void {
        if (!function_exists('posix_geteuid') || posix_geteuid() !== 0 || !function_exists('posix_getpwnam')) return;
        $user = self::runUser();
        if ($user === 'root') return;
        $pw = @posix_getpwnam($user);
        if (!is_array($pw)) return;
        foreach ($paths as $p) { @chown($p, (int)$pw['uid']); @chgrp($p, (int)$pw['gid']); }
    }

    /**
     * Gets the full list of workspaces (sessions).
     */
    /**
     * Resolve which agent a request is really about, and NEVER guess.
     *
     * Eight call sites used to write `$_GET['agentId'] ?? 'gemini-cli'`. That default
     * is indefensible: a request that forgot to name its agent does not become a Gemini
     * request. Four of those sites LAUNCH a terminal, so a missing parameter started the
     * wrong agent in the user's workspace; saveEnv() WROTE environment variables into
     * another agent's env file. A silently wrong answer is worse than a refusal, so this
     * returns '' when it cannot be certain and the caller reports an error.
     *
     * Order: an explicitly supplied id wins; otherwise the workspace record for this
     * session id; otherwise the workspace record for this path — but ONLY when exactly
     * one workspace matches, because two workspaces may share a path with different
     * agents. An ambiguous path refuses, the same way uniqueIdentityMatch() refuses to
     * guess a Relay owner. Requested 2026-09-09.
     */
    public static function resolveAgentId($requested, string $sessionId = '', string $path = ''): string {
        $requested = is_string($requested) ? trim($requested) : '';
        if ($requested !== '') return $requested;

        $sessions = self::getWorkspaces()['sessions'] ?? [];
        $sessionId = trim($sessionId);
        if ($sessionId !== '') {
            foreach ($sessions as $w) {
                if (is_array($w) && (string)($w['id'] ?? '') === $sessionId) {
                    $found = trim((string)($w['agentId'] ?? ''));
                    if ($found !== '') return $found;
                }
            }
        }

        $path = trim($path);
        if ($path !== '') {
            $match = '';
            foreach ($sessions as $w) {
                if (!is_array($w) || (string)($w['path'] ?? '') !== $path) continue;
                $candidate = trim((string)($w['agentId'] ?? ''));
                if ($candidate === '') continue;
                if ($match !== '' && $match !== $candidate) return '';   // ambiguous — refuse
                $match = $candidate;
            }
            if ($match !== '') return $match;
        }
        return '';
    }

    /**
     * The single user-facing answer when resolveAgentId() gave up. Logged at ERROR
     * because it means a caller sent an incomplete request — that is a fault to fix,
     * not a routine condition — and worded so the user knows what to do next.
     */
    public static function agentIdUnresolvedError(string $action, string $sessionId = '', string $path = ''): array {
        LogService::log(
            "Could not resolve the agent for '$action' (session=" . ($sessionId !== '' ? $sessionId : 'none')
            . " path=" . ($path !== '' ? $path : 'none') . "); refused rather than defaulting to another agent.",
            LogService::LOG_ERROR,
            'ConfigService'
        );
        return ['status' => 'error', 'message' =>
            'Sorry — the plugin cannot tell which agent this workspace uses, so it stopped '
            . 'instead of starting the wrong one. Please close this workspace and open it '
            . 'again from the drawer. The log records what went wrong.'];
    }

    /** True when workspaces.json holds content that is not a JSON object or list (#666 R-155). */
    private static function workspacesFileUnreadable(string $file): bool {
        if (!file_exists($file)) return false;
        $raw = @file_get_contents($file);
        if ($raw === false || trim($raw) === '') return false;
        return !is_array(json_decode($raw, true));
    }

    public static function getWorkspaces() {
        $file = self::getUserStatePath() . "/workspaces.json";

        // #1002: the JSON is decoded again only when the text of the file changed.
        $text = file_exists($file) ? @file_get_contents($file) : false;
        $workspaces = is_string($text)
            ? (FileMemo::get('ws:' . $file, $text, static fn(string $t) => json_decode($t, true)) ?: ['sessions' => [], 'activeId' => null])
            : ['sessions' => [], 'activeId' => null];
        return self::mergeRelayManagedWorkspaces($workspaces);
    }

    /**
     * Relay topic actors are server-managed workspaces.  The browser drawer is
     * a view of the registry, not its authority: an actor must remain available
     * for headless boot/recovery even if a user closes every visible tab.
     */
    private static function relayActorIds(): array {
        $file = self::getUserStatePath() . '/relay/actors.json';
        $data = is_file($file) ? json_decode((string)@file_get_contents($file), true) : [];
        $ids = [];
        foreach (($data['actors'] ?? []) as $actor) {
            if (is_array($actor) && !empty($actor['paused'])) continue;
            $id = is_array($actor) ? (string)($actor['session_id'] ?? '') : (string)$actor;
            if ($id !== '') $ids[$id] = true;
        }
        return $ids;
    }

    private static function relayManagedWorkspaceFile(): string {
        return self::getUserStatePath() . '/relay/managed_workspaces.json';
    }

    /** Persist the full descriptor at actor assignment time, before any UI can remove it. */
    public static function rememberRelayManagedWorkspace(array $workspace): bool {
        $id = (string)($workspace['id'] ?? '');
        $path = (string)($workspace['path'] ?? '');
        $agentId = (string)($workspace['agentId'] ?? '');
        if ($id === '' || $path === '' || $agentId === '') return false;
        $file = self::relayManagedWorkspaceFile();
        $data = is_file($file) ? json_decode((string)@file_get_contents($file), true) : [];
        if (!is_array($data)) $data = [];
        $records = is_array($data['workspaces'] ?? null) ? $data['workspaces'] : [];
        $records[$id] = $workspace;
        return AtomicWriteService::writeJson($file, ['schema' => 1, 'workspaces' => $records]);
    }

    private static function mergeRelayManagedWorkspaces(array $workspaces): array {
        $actorIds = self::relayActorIds();
        if ($actorIds === []) return $workspaces;
        $file = self::relayManagedWorkspaceFile();
        $data = is_file($file) ? json_decode((string)@file_get_contents($file), true) : [];
        $records = is_array($data['workspaces'] ?? null) ? $data['workspaces'] : [];
        $sessions = [];
        foreach (($workspaces['sessions'] ?? []) as $session) {
            if (is_array($session) && !empty($session['id'])) $sessions[(string)$session['id']] = $session;
        }
        foreach ($actorIds as $id => $_) {
            if (!isset($sessions[$id]) && isset($records[$id]) && is_array($records[$id])) $sessions[$id] = $records[$id];
        }
        $workspaces['sessions'] = array_values($sessions);
        if (($workspaces['activeId'] ?? null) !== null && !isset($sessions[(string)$workspaces['activeId']])) {
            $workspaces['activeId'] = array_key_first($sessions) ?: null;
        }
        return $workspaces;
    }

    /** All retained topic-owner (managed) workspace descriptors, keyed by id. */
    public static function getManagedWorkspaces(): array {
        $file = self::relayManagedWorkspaceFile();
        $data = is_file($file) ? json_decode((string)@file_get_contents($file), true) : [];
        return is_array($data['workspaces'] ?? null) ? $data['workspaces'] : [];
    }

    /** The retained descriptor for one managed workspace, or null if never recorded. */
    public static function getManagedWorkspace(string $id): ?array {
        $rec = self::getManagedWorkspaces()[$id] ?? null;
        return is_array($rec) && $rec !== [] ? $rec : null;
    }

    /** Drop one retained managed-workspace snapshot (e.g. after an identity re-adopt). No-op if absent. */
    public static function forgetManagedWorkspace(string $id): bool {
        $file = self::relayManagedWorkspaceFile();
        $data = is_file($file) ? json_decode((string)@file_get_contents($file), true) : [];
        if (!is_array($data)) $data = [];
        $records = is_array($data['workspaces'] ?? null) ? $data['workspaces'] : [];
        if (!array_key_exists($id, $records)) return true;
        unset($records[$id]);
        return AtomicWriteService::writeJson($file, ['schema' => 1, 'workspaces' => $records]);
    }

    /**
     * Pure decision: return the drawer with a managed workspace re-added from its
     * retained snapshot. Idempotent — a workspace already present (or one with no
     * snapshot) is returned unchanged. Extracted so recovery is testable without
     * touching the real state path. Returns [workspaces, restored].
     *
     * @return array{0: array, 1: bool}
     */
    public static function withManagedWorkspaceRestored(array $managed, array $workspaces, string $id): array {
        $rec = is_array($managed[$id] ?? null) && $managed[$id] !== [] ? $managed[$id] : null;
        if ($rec === null) return [$workspaces, false];
        foreach (($workspaces['sessions'] ?? []) as $s) {
            if (is_array($s) && (string)($s['id'] ?? '') === $id) return [$workspaces, false];
        }
        $workspaces['sessions'][] = $rec;
        return [$workspaces, true];
    }

    /**
     * Bring a closed topic-owner workspace back into the visible drawer from its
     * retained snapshot, so "Start now" can relaunch it as a real tab (#127).
     * Returns the descriptor (restored or already present), or null if no snapshot.
     */
    public static function restoreManagedWorkspaceToDrawer(string $id): ?array {
        $rec = self::getManagedWorkspace($id);
        if ($rec === null) return null;
        // #884: read and save under one lock so a close in between is not undone.
        self::withWorkspacesLock(static function () use ($id, $rec) {
            $file = self::getUserStatePath() . '/workspaces.json';
            $ws = file_exists($file)
                ? (json_decode((string)file_get_contents($file), true) ?: ['sessions' => [], 'activeId' => null])
                : ['sessions' => [], 'activeId' => null];
            [$ws, $restored] = self::withManagedWorkspaceRestored([$id => $rec], $ws, $id);
            if ($restored) self::saveWorkspaces($ws);
        });
        return $rec;
    }

    /** Seconds that a "being deleted" mark stays valid. A delete that died half way cannot block a workspace longer than this. */
    public const WORKSPACE_DELETING_TTL = 600;

    private static function workspaceDeletingPath(string $id): string {
        $safe = preg_replace('/[^A-Za-z0-9_-]/', '', $id);
        return rtrim(SecretPaths::stateRoot(), '/') . '/deleting-ws-' . ($safe !== '' ? $safe : 'invalid');
    }

    /**
     * #687: mark a workspace as being deleted. The delete closes the session first and
     * removes the record last. In that gap an open browser tab sends `start` again and
     * would start the session as an untracked one. Call this BEFORE the close. Best effort.
     */
    public static function markWorkspaceDeleting(string $id): void {
        if ($id === '') return;
        @file_put_contents(self::workspaceDeletingPath($id), (string)time());
    }

    /** #687: remove the "being deleted" mark (the delete failed, or the record is gone for good). */
    public static function clearWorkspaceDeleting(string $id): void {
        if ($id === '') return;
        @unlink(self::workspaceDeletingPath($id));
    }

    /**
     * #687: true when `start` must refuse this workspace id: a delete of it is under way, or
     * the registry holds a removal tombstone for it. A Relay actor is never refused here: its
     * definition stays server-side. An id that was never saved is NOT refused (a new workspace
     * can start before its first save lands).
     */
    public static function isWorkspaceRemoved(string $id): bool {
        if ($id === '') return false;
        $mark = self::workspaceDeletingPath($id);
        $at = is_file($mark) ? (int)@filemtime($mark) : 0;
        if ($at > 0 && (time() - $at) < self::WORKSPACE_DELETING_TTL) return true;
        if ($at > 0) @unlink($mark);   // stale: the delete died half way
        if (isset(self::relayActorIds()[$id])) return false;
        $deleted = self::getWorkspaces()['deletedIds'] ?? [];
        $when = is_array($deleted) ? ($deleted[$id] ?? null) : null;
        return is_int($when) && $when > (time() - 86400);
    }

    /**
     * Saves the list of workspaces (sessions).
     *
     * WORKSPACE_LIFECYCLE_EVENTS.md R2: after a write actually lands, this
     * publishes created/updated/removed on the `workspaces` channel from the
     * diff between the registry before this call and the merged result — the
     * publisher lives with the writer, so every caller (the drawer's save,
     * AdminService, boot resurrection, import) announces the same way. Pass
     * $publish=false only for a caller that must stay silent (none exist
     * today); a resave with no on-disk change publishes nothing regardless.
     */
    public static function saveWorkspaces($data, array $removedIds = [], bool $publish = true) {
        self::$lastWorkspaceSaveMessage = null;
        // #884: one cross-process lock covers the whole read, merge and write. Without it,
        // two overlapping saves each merge against the same old file and the later write
        // drops the other's removal tombstone (a closed workspace comes back) or new row.
        $busy = false;
        $result = self::withWorkspacesLock(
            static fn() => self::saveWorkspacesLocked($data, $removedIds, $publish),
            $busy
        );
        if ($busy) {
            // Deadline passed: the save is NOT done. Say so to the caller and the log.
            LogService::log('saveWorkspaces NOT SAVED: the workspace list lock stayed busy for ' . self::$workspacesLockWaitSeconds . 's', LogService::LOG_ERROR, 'ConfigService');
            self::$lastWorkspaceSaveMessage = 'The workspace list is busy with another save, so this change was not saved. Retry in a moment.';
            return false;
        }
        return $result;
    }

    /** Seconds a save waits for the workspace list lock before it gives up (#884). Tests shorten it. */
    public static float $workspacesLockWaitSeconds = 10.0;
    private static int $workspacesLockDepth = 0;

    /** Lock file for workspaces.json. In the RAM state root, never on /mnt/user or flash. */
    public static function workspacesLockPath(): string {
        return rtrim(SecretPaths::stateRoot(), '/') . '/workspaces.json.lock';
    }

    /**
     * Run $fn while holding the workspaces.json lock (#884). LOCK_EX|LOCK_NB in a poll loop
     * with a deadline, never a blocking flock. Re-entrant in one process. At the deadline $fn
     * is NOT run and $busy is set true: the caller must report the lost save. When no lock
     * file can be made, $fn runs without the lock (as the other tmpfs lockers do).
     *
     * @param callable $fn
     * @param bool|null $busy set to true when the deadline passed
     * @return mixed
     */
    public static function withWorkspacesLock(callable $fn, ?bool &$busy = null) {
        $busy = false;
        if (self::$workspacesLockDepth > 0) return $fn();
        $path = self::workspacesLockPath();
        if (!is_dir(dirname($path))) @mkdir(dirname($path), 0755, true);
        $fh = @fopen($path, 'ce');
        if ($fh === false) return $fn();
        $deadline = microtime(true) + self::$workspacesLockWaitSeconds;
        while (!@flock($fh, LOCK_EX | LOCK_NB)) {
            if (microtime(true) >= $deadline) {
                @fclose($fh);
                $busy = true;
                return null;
            }
            usleep(10000);
        }
        self::$workspacesLockDepth++;
        try {
            return $fn();
        } finally {
            self::$workspacesLockDepth--;
            @flock($fh, LOCK_UN);
            @fclose($fh);
        }
    }

    /** True only while updateCommandAllow() saves. See mergeWorkspaceSnapshot(). */
    private static bool $commandAllowWriter = false;

    /**
     * AGENT_COMMAND_INJECTION.md: the ONLY way to change the `commandAllow` rule list of a workspace. The read, the
     * change and the write are one step under the workspaces lock. No other save path can replace the list.
     *
     * @param callable(list<array<string,mixed>>):list<array<string,mixed>> $change
     */
    public static function updateCommandAllow(string $id, callable $change): bool {
        $busy = false;
        $ok = self::withWorkspacesLock(static function () use ($id, $change): bool {
            $record = null;
            foreach ((self::getWorkspaces()['sessions'] ?? []) as $w) {
                if (is_array($w) && (string)($w['id'] ?? '') === $id) { $record = $w; break; }
            }
            if ($record === null) return false;
            $rules = array_values(array_filter(is_array($record['commandAllow'] ?? null) ? $record['commandAllow'] : [], 'is_array'));
            $record['commandAllow'] = array_values($change($rules));
            self::$commandAllowWriter = true;
            try {
                return (bool)self::saveWorkspaces(['sessions' => [$record]], []);
            } finally {
                self::$commandAllowWriter = false;
            }
        }, $busy);
        return $ok === true && !$busy;
    }

    /** True only while an approved protection writer saves. See the merge in saveWorkspacesLocked(). */
    private static bool $guardExemptWriter = false;
    /** True only while setWorkspaceChatEngine() saves: `chatEngine` is server-owned (WEB_CHAT_VIEW.md, Chat engine). */
    private static bool $chatEngineWriter = false;
    /** True only while the person or the strict-mode agent writer changes a workspace Relay mode. */
    private static bool $relayDmModeWriter = false;

    /**
     * SHFS_RECURSIVE_READ_GUARD.md R13 (#972), kept as a reader for one release: is this workspace exempt from the
     * share-filesystem guard (the shell guard and the agent tool guard both off)? True for the old `guardExempt` field and
     * for a record whose `protections` turn both off. Only a person sets it (setWorkspaceProtections()).
     */
    public static function isGuardExempt(string $id): bool {
        if ($id === '') return false;
        foreach ((self::getWorkspaces()['sessions'] ?? []) as $w) {
            if (!is_array($w) || (string)($w['id'] ?? '') !== $id) continue;
            $over = GuardPolicy::overrides($w);
            return ($over['shell'] ?? '') === 'off' && ($over['hooks'] ?? '') === 'off';
        }
        return false;
    }

    /**
     * SHFS_RECURSIVE_READ_GUARD.md R18 (#972): the overrides of one workspace, name => 'on'|'off' (a missing name uses the
     * server default). The old `guardExempt` field reads as shell off and hooks off.
     * @return array<string,string>
     */
    public static function getWorkspaceProtections(string $id): array {
        if ($id === '') return [];
        foreach ((self::getWorkspaces()['sessions'] ?? []) as $w) {
            // #1009: the trusted overrides (the guard record), not the fields that the workspace itself can edit.
            if (is_array($w) && (string)($w['id'] ?? '') === $id) return GuardPolicy::trustedView($w)['overrides'];
        }
        return [];
    }

    /** Return a workspace's direct-message mode override, or `default` when it inherits the server value. */
    public static function getWorkspaceRelayDmMode(string $id): string {
        if ($id === '') return 'default';
        foreach ((self::getWorkspaces()['sessions'] ?? []) as $w) {
            if (!is_array($w) || (string)($w['id'] ?? '') !== $id) continue;
            $mode = strtolower(trim((string)($w['relayDmMode'] ?? '')));
            return in_array($mode, \AICliAgents\Services\RelayNoticeWording::DM_MODES, true) ? $mode : 'default';
        }
        return 'default';
    }

    /**
     * SHFS_RECURSIVE_READ_GUARD.md R18: the general writer for `protections` and the old `guardExempt` field.
     * A person sends the full map. An agent must send the names it changes; the writer merges only those names and checks
     * every trusted effective value under the workspace lock. It refuses the whole save if an agent would make any value
     * looser. $overrides is name => 'on'|'off' after GuardPolicy::validateOverrides(); a named key missing from that map
     * means `default`. An empty full map removes the field. The new form is written, and the old `guardExempt` is removed.
     * @param array<string,string> $overrides
     * @param list<string>|null $namedProtectionKeys null for a person's full map; a list for an agent patch
     * @param array{before:array<string,string>,protections:array<string,string>}|null $saveDetails
     */
    public static function setWorkspaceProtections(
        string $id,
        array $overrides,
        ?string $relayDmMode = null,
        ?array $namedProtectionKeys = null,
        ?array &$saveDetails = null,
        ?string &$error = null
    ): bool {
        $result = self::writeWorkspaceProtections($id, $overrides, $relayDmMode, $namedProtectionKeys);
        $saveDetails = $result['details'];
        $error = $result['error'];
        return $result['saved'];
    }

    /** @return array{saved:bool,error:?string,details:array{before:array<string,string>,protections:array<string,string>}|null} */
    private static function writeWorkspaceProtections(string $id, array $overrides, ?string $relayDmMode, ?array $namedProtectionKeys): array {
        $details = null;
        $error = null;
        if ($relayDmMode !== null && !in_array($relayDmMode, ['default', 'act', 'data'], true)) {
            return ['saved' => false, 'error' => 'Direct-message handling must be default, act or data.', 'details' => null];
        }
        try { $actorType = (string)(EventActor::current()['type'] ?? ''); } catch (\Throwable $e) { $actorType = ''; }
        if ($actorType === 'agent' && $namedProtectionKeys === null) {
            return ['saved' => false, 'error' => 'An agent protection save must name each changed choice. No changes were saved.', 'details' => null];
        }
        if ($namedProtectionKeys !== null && $actorType !== 'agent') {
            return ['saved' => false, 'error' => 'Only an agent can use a partial protection save. No changes were saved.', 'details' => null];
        }

        $busy = false;
        $ok = self::withWorkspacesLock(static function () use ($id, $overrides, $relayDmMode, $namedProtectionKeys, &$details, &$error): bool {
            $record = null;
            foreach ((self::getWorkspaces()['sessions'] ?? []) as $w) {
                if (is_array($w) && (string)($w['id'] ?? '') === $id) { $record = $w; break; }
            }
            if ($record === null) return false;

            $trustedBefore = GuardRecordStore::trustedRecord($record);
            $beforeOverrides = GuardPolicy::overrides($trustedBefore);
            if ($namedProtectionKeys === null) {
                $clean = [];
                foreach (GuardPolicy::NAMES as $name) {
                    if (isset($overrides[$name]) && ($overrides[$name] === 'on' || $overrides[$name] === 'off')) $clean[$name] = $overrides[$name];
                }
            } else {
                $clean = $beforeOverrides;
                foreach ($namedProtectionKeys as $name) {
                    if (!is_string($name) || !in_array($name, GuardPolicy::NAMES, true)) {
                        $error = 'Unknown protection. No changes were saved.';
                        return false;
                    }
                    if (isset($overrides[$name]) && ($overrides[$name] === 'on' || $overrides[$name] === 'off')) $clean[$name] = $overrides[$name];
                    else unset($clean[$name]);
                }

                $config = self::getConfig();
                $afterRecord = $trustedBefore;
                unset($afterRecord['guardExempt']);
                if ($clean === []) unset($afterRecord['protections']); else $afterRecord['protections'] = $clean;
                if (GuardPolicy::wouldLoosen($trustedBefore, $afterRecord, $config)) {
                    $error = 'An agent can only keep or tighten workspace protections. No changes were saved.';
                    return false;
                }
            }

            $details = ['before' => $beforeOverrides, 'protections' => $clean];
            unset($record['guardExempt']);
            if ($clean === []) unset($record['protections']); else $record['protections'] = $clean;
            if ($relayDmMode !== null) {
                if ($relayDmMode === 'default') unset($record['relayDmMode']);
                else $record['relayDmMode'] = $relayDmMode;
            }
            self::$guardExemptWriter = true;
            self::$relayDmModeWriter = $relayDmMode !== null;
            try {
                $saved = (bool)self::saveWorkspaces(['sessions' => [$record]], []);
            } finally {
                self::$guardExemptWriter = false;
                self::$relayDmModeWriter = false;
            }
            // The host-side protection record is updated only after the checked workspace save. The helper mark never goes
            // back to false here: a workspace that edited its store record stays a helper until a person clears the mark.
            if ($saved && !GuardRecordStore::savePersonSetting($id, SpawnService::hasParent($record), $clean, GuardRecordStore::planOf($record))) {
                LogService::log("setWorkspaceProtections: the protection record of $id could not be written; the launch uses the strict default for a helper (#1009)", LogService::LOG_WARN, "ConfigService");
            }
            if (!$saved) $error = 'Could not save the protection settings for this workspace. Retry in a moment.';
            return $saved;
        }, $busy);
        $saved = $ok === true && !$busy;
        if (!$saved && $error === null) $error = $busy ? 'The workspace settings are busy. Retry in a moment.' : 'Could not save the protection settings for this workspace. Retry in a moment.';
        return ['saved' => $saved, 'error' => $error, 'details' => $details];
    }

    /** An agent can only tighten its direct-message handling to Information only. */
    public static function setWorkspaceRelayDmModeDataByAgent(string $id): bool {
        if ($id === '') return false;
        $busy = false;
        $from = 'default';
        $changed = false;
        $ok = self::withWorkspacesLock(static function () use ($id, &$from, &$changed): bool {
            $record = null;
            foreach ((self::getWorkspaces()['sessions'] ?? []) as $w) {
                if (is_array($w) && (string)($w['id'] ?? '') === $id) { $record = $w; break; }
            }
            if ($record === null) return false;
            $from = self::getWorkspaceRelayDmMode($id);
            if ($from === 'data') return true;
            $record['relayDmMode'] = 'data';
            $changed = true;
            self::$relayDmModeWriter = true;
            try {
                return (bool)self::saveWorkspaces(['sessions' => [$record]], []);
            } finally {
                self::$relayDmModeWriter = false;
            }
        }, $busy);
        if ($ok === true && !$busy && $changed) {
            GuardEventService::recordProtectionChange($id, 'relay_dm_mode', $from, 'data', AgentChangeGuard::callerName(CallerIdentity::sessionId()), false);
        }
        return $ok === true && !$busy;
    }

    /**
     * #1032: an agent can only make the credential protection stricter. This writer has no value argument, so it cannot
     * turn the protection off or clear the workspace override. A person still uses setWorkspaceProtections().
     */
    public static function setWorkspaceCredentialsOnByAgent(string $id): bool {
        if ($id === '') return false;
        $busy = false;
        $from = 'default';
        $changed = false;
        $ok = self::withWorkspacesLock(static function () use ($id, &$from, &$changed): bool {
            $record = null;
            foreach ((self::getWorkspaces()['sessions'] ?? []) as $w) {
                if (is_array($w) && (string)($w['id'] ?? '') === $id) { $record = $w; break; }
            }
            if ($record === null) return false;
            $overrides = GuardPolicy::overrides($record);
            $from = $overrides['credentials'] ?? 'default';
            if ($from === 'on') return true;
            $overrides['credentials'] = 'on';
            unset($record['guardExempt']);
            $record['protections'] = $overrides;
            $changed = true;
            self::$guardExemptWriter = true;
            try {
                $saved = (bool)self::saveWorkspaces(['sessions' => [$record]], []);
            } finally {
                self::$guardExemptWriter = false;
            }
            // #1009: also tighten the protection record when it can be written here (outside a view). Inside a view the
            // guard folder is read-only; the launch still honours the `on` in the store (an agent may only tighten).
            if ($saved) GuardRecordStore::tighten($record, 'credentials');
            return $saved;
        }, $busy);
        if ($ok === true && !$busy && $changed) {
            GuardEventService::recordProtectionChange($id, 'credentials', $from, 'on', AgentChangeGuard::callerName(CallerIdentity::sessionId()), false);
        }
        return $ok === true && !$busy;
    }

    /**
     * SETTINGS_2026_11.md S4, S7, V4: the per-workspace overrides of #1005 (`overrides` in the record), name => value. A missing
     * name uses the server default.
     * @return array<string,string>
     */
    public static function getWorkspaceOverrides(string $id): array {
        if ($id === '') return [];
        foreach ((self::getWorkspaces()['sessions'] ?? []) as $w) {
            if (is_array($w) && (string)($w['id'] ?? '') === $id) return WorkspaceOverrides::of($w);
        }
        return [];
    }

    /**
     * The ONLY way to change `overrides`. Every other save of the record keeps the value on disk (see the merge in
     * saveWorkspacesLocked()), so a tool call, a stale tab or an earlier reader cannot loosen or tighten it. The read, the
     * change and the write are one step under the workspaces lock. $overrides is name => value (already checked by
     * WorkspaceOverrides::validate()); an empty list removes the field. Returns true only when saved.
     * @param array<string,string> $overrides
     */
    public static function setWorkspaceOverrides(string $id, array $overrides): bool {
        $busy = false;
        $ok = self::withWorkspacesLock(static function () use ($id, $overrides): bool {
            $record = null;
            foreach ((self::getWorkspaces()['sessions'] ?? []) as $w) {
                if (is_array($w) && (string)($w['id'] ?? '') === $id) { $record = $w; break; }
            }
            if ($record === null) return false;
            $clean = [];
            foreach (WorkspaceOverrides::names() as $name) {
                if (isset($overrides[$name]) && WorkspaceOverrides::valueAllowed($name, $overrides[$name])) $clean[$name] = (string)$overrides[$name];
            }
            if ($clean === []) unset($record['overrides']); else $record['overrides'] = $clean;
            self::$guardExemptWriter = true;
            try {
                return (bool)self::saveWorkspaces(['sessions' => [$record]], []);
            } finally {
                self::$guardExemptWriter = false;
            }
        }, $busy);
        return $ok === true && !$busy;
    }

    /**
     * The ONLY way to change the chat engine of one workspace (`terminal` or `acp`; empty removes it, so the server default applies).
     * Every other save keeps the value on disk (see the merge in saveWorkspacesLocked()). Only a person's action may call it.
     */
    public static function setWorkspaceChatEngine(string $id, string $engine): bool {
        if ($engine !== '' && !in_array($engine, ['terminal', 'acp'], true)) return false;
        $busy = false;
        $ok = self::withWorkspacesLock(static function () use ($id, $engine): bool {
            $record = null;
            foreach ((self::getWorkspaces()['sessions'] ?? []) as $w) {
                if (is_array($w) && (string)($w['id'] ?? '') === $id) { $record = $w; break; }
            }
            if ($record === null) return false;
            if ($engine === '') unset($record['chatEngine']); else $record['chatEngine'] = $engine;
            self::$chatEngineWriter = true;
            try {
                return (bool)self::saveWorkspaces(['sessions' => [$record]], []);
            } finally {
                self::$chatEngineWriter = false;
            }
        }, $busy);
        return $ok === true && !$busy;
    }

    /** The chat engine saved for one workspace: `terminal`, `acp`, or '' when the server default applies. */
    public static function getWorkspaceChatEngine(string $id): string {
        foreach ((self::getWorkspaces()['sessions'] ?? []) as $w) {
            if (is_array($w) && (string)($w['id'] ?? '') === $id) {
                $v = (string)($w['chatEngine'] ?? '');
                return in_array($v, ['terminal', 'acp'], true) ? $v : '';
            }
        }
        return '';
    }

    /**
     * The old single exemption, kept for one release as an alias: on = shell and agent tool guard off, off = both back to
     * the server default. The other overrides stay.
     */
    public static function setGuardExempt(string $id, bool $on): bool {
        $over = self::getWorkspaceProtections($id);
        if ($on) { $over['shell'] = 'off'; $over['hooks'] = 'off'; }
        else { unset($over['shell'], $over['hooks']); }
        return self::setWorkspaceProtections($id, $over);
    }

    /** True only while saveWorkspacesFromBrowser() saves. See mergeWorkspaceSnapshot(). */
    private static bool $browserSave = false;

    /**
     * #1187: the save of the workspace list that comes from a browser tab (the `save_workspaces` action). The browser never
     * owns the server-written blocks `spawn` and `move`: a tab that loaded the list before the server wrote a report or a
     * close mark must not put its old copy back. The merge keeps those blocks as they are on disk now. The merge runs under
     * the workspaces lock, so the stored copy is the current one.
     *
     * @param array<string,mixed> $data
     * @param list<string> $removedIds
     */
    public static function saveWorkspacesFromBrowser($data, array $removedIds = []) {
        $busy = false;
        $ok = self::withWorkspacesLock(static function () use ($data, $removedIds) {
            self::$browserSave = true;
            try {
                return self::saveWorkspaces($data, $removedIds);
            } finally {
                self::$browserSave = false;
            }
        }, $busy);
        if ($busy) {
            self::$lastWorkspaceSaveMessage = 'The workspace list is busy with another save, so this change was not saved. Retry in a moment.';
            return false;
        }
        return $ok;
    }

    /** True only while updateParentTie() saves. See mergeWorkspaceSnapshot(). */
    private static bool $parentTieWriter = false;

    /**
     * WORKSPACE_REPARENT.md R13: the ONLY way to change the tie between a helper and its parent: `createdBy`, `spawned`,
     * the presence of `spawn`, `spawn.parent`, `spawn.parent_name`, and `commandAllow`. The read, the change and the
     * write are one step under the workspaces lock. Every other save of the record keeps the values that are on disk.
     * (The spawn tool makes a NEW record, and a new record is not checked.)
     *
     * $change gets the stored record and the stored list of records. It returns the whole new record, or null to
     * refuse. Nothing is written for null. Returns true only when the record was saved.
     *
     * @param callable(array<string,mixed>,list<array<string,mixed>>):(array<string,mixed>|null) $change
     */
    public static function updateParentTie(string $id, callable $change): bool {
        $busy = false;
        $ok = self::withWorkspacesLock(static function () use ($id, $change): bool {
            $all = [];
            $record = null;
            foreach ((self::getWorkspaces()['sessions'] ?? []) as $w) {
                if (!is_array($w)) continue;
                $all[] = $w;
                if ((string)($w['id'] ?? '') === $id) $record = $w;
            }
            if ($record === null) return false;
            $next = $change($record, $all);
            if (!is_array($next) || (string)($next['id'] ?? '') !== $id) return false;
            self::$parentTieWriter = true;
            try {
                $saved = (bool)self::saveWorkspaces(['sessions' => [$next]], []);
            } finally {
                self::$parentTieWriter = false;
            }
            if (!$saved) return false;
            // #1009: keep the protection record in step with the tie (a helper that is promoted is no helper any more).
            // Inside a view the guard folder is read-only and the write fails; the record then keeps its old kind.
            // This writer never lowers the helper mark (a person's promote does, in WorkspaceReparentService); a record
            // that moves under a new parent gets a mark and its plan inputs when it has none.
            if (SpawnService::hasParent($next)) GuardRecordStore::markHelper($id, GuardRecordStore::planOf($next), false);
            // The retained Relay snapshot of a topic owner must not bring the old parent back after a close.
            if (self::getManagedWorkspace($id) !== null) self::rememberRelayManagedWorkspace($next);
            // A change of `createdBy` alone is not a field of the diff (it is volatile): the drawer still needs the event.
            if (self::diffWorkspaceSnapshot([$record], [$next], [])['updated'] === [] && class_exists('\\AICliAgents\\Services\\EventBus')) {
                EventBus::publish('workspace', [], ['event' => 'updated', 'id' => $id, 'fields' => ['createdBy']]);
            }
            return true;
        }, $busy);
        return $ok === true && !$busy;
    }

    /**
     * True when an incoming `spawn` block is from another generation than the stored one: `started_at` or `moved_at`
     * differs. A promote and a move make a new block, so a copy read before them holds old sub-fields (report,
     * auto_close, max_minutes, worktree) that must not come back. A block with neither key is a partial update: not old.
     *
     * @param array<string,mixed> $stored
     * @param array<string,mixed> $incoming
     */
    private static function spawnGenerationDiffers(array $stored, array $incoming): bool {
        if (!array_key_exists('started_at', $incoming) && !array_key_exists('moved_at', $incoming)) return false;
        return ($stored['started_at'] ?? null) !== ($incoming['started_at'] ?? null)
            || ($stored['moved_at'] ?? null) !== ($incoming['moved_at'] ?? null);
    }

    /** Remove the server-owned keys from the workspace list before it goes to a browser. */

    public static function stripServerOwned(array $workspaces): array {
        foreach (($workspaces['sessions'] ?? []) as $i => $s) {
            if (is_array($s)) unset($workspaces['sessions'][$i]['commandAllow']);
        }
        return $workspaces;
    }

    private static function saveWorkspacesLocked($data, array $removedIds, bool $publish) {
        $file = self::getUserStatePath() . "/workspaces.json";
        // #666 R-155: getWorkspaces() turns a file it cannot parse into the empty
        // default. Saving on top of that default would replace every workspace with
        // the one record of this save. Keep a copy and refuse until the file is fixed.
        if (self::workspacesFileUnreadable($file)) {
            $copy = $file . '.corrupt-' . date('Ymd-His');
            if (!glob($file . '.corrupt-*')) @copy($file, $copy);
            LogService::log("saveWorkspaces REFUSED: $file cannot be parsed; a copy was kept as " . basename($copy), LogService::LOG_ERROR, "ConfigService");
            self::$lastWorkspaceSaveMessage = 'The workspace list file is damaged, so nothing was saved. A copy was kept next to it as workspaces.json.corrupt-*. Restore or remove the damaged file, then retry.';
            return false;
        }
        $before = self::getWorkspaces();
        $data = self::mergeWorkspaceSnapshot($before, $data, $removedIds);
        $count = count($data['sessions'] ?? []);
        if (self::workspaceDataMatchesFile($file, $data)) {
            LogService::log("saveWorkspaces unchanged: count=$count path=$file", LogService::LOG_DEBUG, "ConfigService");
            SpawnService::refreshSweepIndex($data['sessions'] ?? []);   // #1216: the supervisor sweep reads this before its bootstrap
            return true;
        }
        // Diagnostic INFO (not DEBUG) so the boundary is visible in default-level
        // logs. A reported workspace-loss had no audit trail because the prior
        // log was DEBUG.
        $ok = AtomicWriteService::writeJson($file, $data);
        if (!$ok) {
            $failure = AtomicWriteService::lastFailure();
            $detail = $failure ? " stage={$failure['stage']} warning={$failure['warning']}" : '';
            LogService::log("saveWorkspaces FAILED: count=$count path=$file$detail", LogService::LOG_ERROR, "ConfigService");
            if (AtomicWriteService::lastFailureIsStaleHandle()) {
                $user = self::getConfig()['user'] ?? 'root';
                if (!is_string($user) || $user === '') $user = 'root';
                StorageMountService::markHomeWriteFault($user, $failure ?? []);
                // The mount arbiter performs a real remount only when the home
                // is idle. A deferred result means an agent is still using it,
                // so do not retry against the same known-bad overlay.
                $repair = FileStorage::ensureReady("home/$user");
                if ($repair->ok && !$repair->deferred && AtomicWriteService::writeJson($file, $data)) {
                    LogService::log("saveWorkspaces recovered after safe overlay refresh: count=$count path=$file", LogService::LOG_INFO, "ConfigService");
                    self::releaseRemovedWorkspaceState($before['sessions'] ?? [], $data['sessions'] ?? [], $removedIds);
                    if ($publish) self::publishWorkspaceDiff($before['sessions'] ?? [], $data['sessions'] ?? [], $removedIds);
                    return true;
                }
                self::$lastWorkspaceSaveMessage = 'Workspace state could not be saved because its storage needs repair. Close active agent sessions, then retry; repair is queued automatically.';
            }
            return false;
        }
        LogService::log("saveWorkspaces ok: count=$count path=$file", LogService::LOG_INFO, "ConfigService");
        SpawnService::refreshSweepIndex($data['sessions'] ?? []);   // #1216
        self::recordGuardForNewHelpers($before['sessions'] ?? [], $data['sessions'] ?? []);
        self::releaseRemovedWorkspaceState($before['sessions'] ?? [], $data['sessions'] ?? [], $removedIds);
        if ($publish) self::publishWorkspaceDiff($before['sessions'] ?? [], $data['sessions'] ?? [], $removedIds);
        return true;
    }

    /**
     * #1009: a workspace record that is new in this save and has a parent (a helper, or a child that a workspace made)
     * gets its protection record now, with no override: it starts with the server default. This is the host-side write of
     * the spawn. A parent that runs inside a hidden view cannot write the guard folder; the write fails here, and the
     * helper then gets the strict server default at launch (GuardRecordStore::trustedRecord). Never throws.
     * @param array<int,mixed> $before the records before the save
     * @param array<int,mixed> $after the records after the save
     */
    private static function recordGuardForNewHelpers(array $before, array $after): void {
        try {
            $known = [];
            foreach ($before as $w) if (is_array($w) && isset($w['id'])) $known[(string)$w['id']] = true;
            foreach ($after as $w) {
                if (!is_array($w) || !isset($w['id'])) continue;
                $id = (string)$w['id'];
                if (isset($known[$id]) || !SpawnService::hasParent($w)) continue;
                GuardRecordStore::markHelper($id, GuardRecordStore::planOf($w));
            }
        } catch (\Throwable $e) {
            // Best effort: the strict default covers a helper that has no record.
        }
    }

    /** User-safe explanation for the current request's failed workspace save. */
    public static function lastWorkspaceSaveMessage(): ?string {
        return self::$lastWorkspaceSaveMessage;
    }

    /**
     * WORKSPACE_LIFECYCLE_EVENTS.md R2: runtime stamps excluded from the
     * "updated" diff — they change on their own and must never make a save
     * look like a person's edit: the last-active clock, the resumed chat id
     * (rewritten by the agent itself), and the R5 creation audit stamp (set
     * once, never a user edit — mergeWorkspaceSnapshot already preserves it
     * on a resend). changedSnapshotFields() compares every OTHER key present
     * on either record — today that means `name`, `path`, `agentId` and
     * `title` (the fields the drawer/admin tools actually write onto a
     * session record); `args`, `env`, `autoLaunch` and `channel` live in
     * their own per-agent/per-workspace stores today (ArgsService,
     * EnvService, ConfigService::setAgentAutoLaunch, AgentRegistry's channel
     * setter) so they never appear on a record and compare as a no-op — a
     * future record embedding one of them is compared automatically, with no
     * second look at this list. `env` is the one exception: compared by key
     * NAMES only (never the secret values) — see changedSnapshotFields().
     */
    private const VOLATILE_SNAPSHOT_KEYS = ['lastActive', 'created', 'chatSessionId', 'createdBy', 'createdAt'];

    /**
     * WORKSPACE_LIFECYCLE_EVENTS.md R2: diff the registry before a save
     * against the sessions array after the merge, for the created/updated/
     * removed events the writer publishes. Pure — no I/O, no publish.
     *
     * $removedIds is the raw list the CALLER asked to remove this save (not
     * the merge's cumulative tombstone set) — an id no longer present in
     * $beforeSessions (already gone from an earlier save) is dropped here,
     * which is the "an id already tombstoned publishes nothing twice" edge
     * case (WORKSPACE_LIFECYCLE_EVENTS.md Edge Cases).
     *
     * @return array{created: array[], updated: array<string,string[]>, removed: string[]}
     */
    public static function diffWorkspaceSnapshot(array $beforeSessions, array $afterSessions, array $removedIds): array {
        $before = [];
        foreach ($beforeSessions as $s) {
            if (is_array($s) && !empty($s['id'])) $before[(string)$s['id']] = $s;
        }
        $beforeOrder = array_keys($before);

        $after = [];
        foreach ($afterSessions as $s) {
            if (is_array($s) && !empty($s['id'])) $after[(string)$s['id']] = $s;
        }
        $afterOrder = array_keys($after);

        // Order is RELATIVE, among the rows present in both snapshots. A row
        // that was inserted or removed shifts every absolute index after it,
        // and that is not a change to the other rows. Only a row whose
        // position among the common rows moved carries `order`.
        $commonBefore = array_values(array_filter($beforeOrder, static fn($id) => isset($after[$id])));
        $commonAfter  = array_values(array_filter($afterOrder,  static fn($id) => isset($before[$id])));
        $posBefore = array_flip($commonBefore);
        $posAfter  = array_flip($commonAfter);

        $created = [];
        $updated = [];
        foreach ($after as $id => $record) {
            if (!isset($before[$id])) {
                $created[] = $record;
                continue;
            }
            $fields = self::changedSnapshotFields($before[$id], $record);
            if (($posBefore[$id] ?? null) !== ($posAfter[$id] ?? null)) {
                $fields[] = 'order';
            }
            if ($fields !== []) $updated[$id] = $fields;
        }

        $removed = [];
        foreach (array_values(array_filter($removedIds, 'is_string')) as $id) {
            if (isset($before[$id])) $removed[] = $id;
        }

        return ['created' => $created, 'updated' => $updated, 'removed' => $removed];
    }

    /**
     * The fields that differ between two session records — every key present
     * on either side EXCEPT `id` (the identity we already matched them by)
     * and VOLATILE_SNAPSHOT_KEYS. Sorted so the reported `fields` list is
     * deterministic regardless of key insertion order.
     */
    private static function changedSnapshotFields(array $prior, array $next): array {
        $keys = array_unique(array_merge(array_keys($prior), array_keys($next)));
        $changed = [];
        foreach ($keys as $key) {
            if (!is_string($key) || $key === 'id') continue;
            if (in_array($key, self::VOLATILE_SNAPSHOT_KEYS, true)) continue;
            if ($key === 'env') {
                $a = array_keys(is_array($prior['env'] ?? null) ? $prior['env'] : []);
                $b = array_keys(is_array($next['env'] ?? null) ? $next['env'] : []);
                sort($a);
                sort($b);
                if ($a !== $b) $changed[] = 'env';
                continue;
            }
            if (($prior[$key] ?? null) !== ($next[$key] ?? null)) $changed[] = $key;
        }
        sort($changed);
        return $changed;
    }

    /**
     * WORKSPACE_LIFECYCLE_EVENTS.md R2: publish created/updated/removed on
     * the `workspaces` channel from the diff, AFTER the write this call
     * describes has already landed on disk. Best-effort — a publish failure
     * must never surface as a save failure; EventBus::publish() itself
     * never throws.
     */
    private static function publishWorkspaceDiff(array $beforeSessions, array $afterSessions, array $removedIds): void {
        if (!class_exists('\\AICliAgents\\Services\\EventBus')) return;
        $diff = self::diffWorkspaceSnapshot($beforeSessions, $afterSessions, $removedIds);
        foreach ($diff['created'] as $record) {
            EventBus::publish('workspace', [], [
                'event'     => 'created',
                'id'        => (string)($record['id'] ?? ''),
                'agentId'   => (string)($record['agentId'] ?? ''),
                'name'      => (string)($record['name'] ?? ''),
                'path'      => (string)($record['path'] ?? ''),
                'createdBy' => (string)($record['createdBy'] ?? 'human'),
            ]);
        }
        foreach ($diff['updated'] as $id => $fields) {
            EventBus::publish('workspace', [], ['event' => 'updated', 'id' => $id, 'fields' => $fields]);
        }
        foreach ($diff['removed'] as $id) {
            EventBus::publish('workspace', [], ['event' => 'removed', 'id' => $id]);
        }
    }

    /**
     * Merge a browser snapshot into the server registry. Omission is not a
     * deletion: another tab may have created that workspace after this tab
     * loaded. Only an explicit removed id may delete a server-side row.
     */
    public static function mergeWorkspaceSnapshot(array $existing, array $incoming, array $removedIds = []): array {
        // A close and an older browser save can cross on the wire.  Omission
        // alone must not delete a workspace, but an explicit close must also
        // not be undone by that older save arriving afterwards.  Retain a
        // bounded tombstone set in the registry for 24 hours; ids are
        // generated uniquely, so this only rejects stale copies of the row.
        // Lengthened from 1 hour (WORKSPACE_LIFECYCLE_EVENTS.md "Tombstones"):
        // once `removed` is pushed and a device has reconciled, it never
        // resends the row, so a stale save surviving this long is a bug
        // worth seeing rather than a normal race to tolerate.
        $now = time();
        $tombstones = [];
        foreach (($existing['deletedIds'] ?? []) as $id => $deletedAt) {
            if (is_string($id) && is_int($deletedAt) && $deletedAt > ($now - 86400)) {
                $tombstones[$id] = $deletedAt;
            }
        }
        foreach (array_values(array_filter($removedIds, 'is_string')) as $id) {
            $tombstones[$id] = $now;
        }
        // Keep the on-disk registry bounded even if a client creates and closes
        // many workspaces during the tombstone hour.
        if (count($tombstones) > 256) {
            arsort($tombstones, SORT_NUMERIC);
            $tombstones = array_slice($tombstones, 0, 256, true);
        }
        $removed = array_fill_keys(array_keys($tombstones), true);
        // A Relay topic actor is an operational service, not an ordinary drawer
        // tab. Its definition is kept server-side and cannot be deleted by a
        // stale browser snapshot or the close-workspace button.
        foreach (self::relayActorIds() as $id => $_) unset($removed[$id]);

        // WORKSPACE_LIFECYCLE_EVENTS.md R5: every workspace record carries
        // createdBy/createdAt. Indexed once so the incoming loop below can tell
        // "an existing record the drawer resent" (preserve its original stamp)
        // from "a genuinely new id" (stamp it now) without a second scan.
        $existingById = [];
        foreach (($existing['sessions'] ?? []) as $s) {
            if (is_array($s) && !empty($s['id'])) $existingById[(string)$s['id']] = $s;
        }

        $sessions = [];
        foreach (($incoming['sessions'] ?? []) as $session) {
            if (!is_array($session) || empty($session['id']) || isset($removed[$session['id']])) continue;
            $id = (string)$session['id'];
            $prior = $existingById[$id] ?? null;
            if ($prior !== null) {
                // An existing record the drawer resent without these fields
                // (older browser state) keeps its original stamp. createdAt from the incoming
                // record still wins. createdBy does not: it is server-owned and the tie block
                // below keeps the stored value (WORKSPACE_REPARENT.md R13).
                if (!array_key_exists('createdBy', $session) && array_key_exists('createdBy', $prior)) {
                    $session['createdBy'] = $prior['createdBy'];
                }
                if (!array_key_exists('createdAt', $session) && array_key_exists('createdAt', $prior)) {
                    $session['createdAt'] = $prior['createdAt'];
                }
                // #937: `createdVia` (the workspace that made this top-level workspace with a tool) is server-owned, like createdBy.
                if (!array_key_exists('createdVia', $session) && array_key_exists('createdVia', $prior)) {
                    $session['createdVia'] = $prior['createdVia'];
                }
                // VOICE_MAIL.md R14: a page loaded before the spoken name existed
                // resends the record without it. Keep the stored value; a clear
                // sends the key with ''.
                if (!array_key_exists('spoken_name', $session) && array_key_exists('spoken_name', $prior)) {
                    $session['spoken_name'] = $prior['spoken_name'];
                }
                // AGENT_VOICE.md R14: the same rule for the workspace's own voice.
                if (!array_key_exists('tts_voice', $session) && array_key_exists('tts_voice', $prior)) {
                    $session['tts_voice'] = $prior['tts_voice'];
                }
                // AGENT_SELF_SERVICE.md R8: and for the workspace's own speed.
                if (!array_key_exists('tts_speed', $session) && array_key_exists('tts_speed', $prior)) {
                    $session['tts_speed'] = $prior['tts_speed'];
                }
                // AGENT_SPAWN_WORKSPACE.md: a page loaded before a helper existed resends the record
                // without the helper marks. Keep them, or a browser save would turn a helper into an
                // ordinary workspace (no autoClose, no parent, no spawn rules).
                // AGENT_RUN_ENTRY_POINT.md R16: the same for the run user mark, so a browser save never turns a run as
                // aicli-run into a workspace that starts as root outside the private disk view.
                // AGENT_COMMAND_INJECTION.md: `commandAllow` (the "Always allow" rules) belongs to the server. Every save
                // keeps the value that is on disk now (this merge runs under the save lock). Only updateCommandAllow() may
                // replace it, so a stale tab or a writer that read the record earlier cannot bring back a removed rule.
                if (!self::$commandAllowWriter && !self::$parentTieWriter) {
                    if (array_key_exists('commandAllow', $prior)) $session['commandAllow'] = $prior['commandAllow'];
                    else unset($session['commandAllow']);
                }
                // SHFS_RECURSIVE_READ_GUARD.md R13: `guardExempt` belongs to the person. Only setGuardExempt() may change
                // it; every other save keeps the value that is on disk now.
                // R18: the same for `protections` (the per-protection overrides).
                if (!self::$guardExemptWriter) {
                    foreach (['guardExempt', 'protections', 'overrides'] as $guardField) {
                        if (array_key_exists($guardField, $prior)) $session[$guardField] = $prior[$guardField];
                        else unset($session[$guardField]);
                    }
                }
                // WEB_CHAT_VIEW.md (Chat engine): `chatEngine` is server-owned. Only setWorkspaceChatEngine() may change it.
                if (!self::$chatEngineWriter) {
                    if (array_key_exists('chatEngine', $prior)) $session['chatEngine'] = $prior['chatEngine'];
                    else unset($session['chatEngine']);
                }
                // RELAY_NOTICE_WORDING.md #1082: a generic workspace save cannot change the direct-message policy.
                if (!self::$relayDmModeWriter) {
                    if (array_key_exists('relayDmMode', $prior)) $session['relayDmMode'] = $prior['relayDmMode'];
                    else unset($session['relayDmMode']);
                }
                // WORKSPACE_REPARENT.md R13: the tie to the parent is server-owned. Only updateParentTie() may change it.
                // Every other save keeps `createdBy`, `spawned`, the presence of `spawn`, `spawn.parent` and
                // `spawn.parent_name` as they are on disk now (this merge runs under the save lock). Other fields INSIDE
                // `spawn` (report, close_pending and so on) still come from the incoming record.
                if (!self::$parentTieWriter) {
                    foreach (['createdBy', 'spawned'] as $tieKey) {
                        if (array_key_exists($tieKey, $prior)) $session[$tieKey] = $prior[$tieKey];
                        else unset($session[$tieKey]);
                    }
                    if (!is_array($prior['spawn'] ?? null)) {
                        unset($session['spawn']);
                    } elseif (!is_array($session['spawn'] ?? null)) {
                        $session['spawn'] = $prior['spawn'];
                    } elseif (self::spawnGenerationDiffers($prior['spawn'], $session['spawn'])) {
                        // The record was promoted or moved after this copy was read. Its whole `spawn` is old: keep the stored one.
                        $session['spawn'] = $prior['spawn'];
                    } else {
                        foreach (['parent', 'parent_name'] as $tieSub) {
                            if (array_key_exists($tieSub, $prior['spawn'])) $session['spawn'][$tieSub] = $prior['spawn'][$tieSub];
                            else unset($session['spawn'][$tieSub]);
                        }
                    }
                    if (!array_key_exists('runAs', $session) && array_key_exists('runAs', $prior)) $session['runAs'] = $prior['runAs'];
                    // #1187: a save from a browser keeps the whole `spawn` block and the `move` block as they are on disk now.
                    if (self::$browserSave) {
                        foreach (['spawn', 'move'] as $serverBlock) {
                            if (array_key_exists($serverBlock, $prior)) $session[$serverBlock] = $prior[$serverBlock];
                            else unset($session[$serverBlock]);
                        }
                    }
                } else {
                    // The writer sends the whole record: a key it leaves out is removed, but runAs is not part of the tie.
                    if (!array_key_exists('runAs', $session) && array_key_exists('runAs', $prior)) $session['runAs'] = $prior['runAs'];
                }
            } else {
                // A genuinely new workspace — stamp it now if the caller did not. It has no rules.
                if (!self::$commandAllowWriter) unset($session['commandAllow']);
                if (!self::$guardExemptWriter) { unset($session['guardExempt']); unset($session['protections']); unset($session['overrides']); }
                if (!self::$relayDmModeWriter) unset($session['relayDmMode']);
                if (!self::$chatEngineWriter) unset($session['chatEngine']);
                if (!array_key_exists('createdAt', $session)) $session['createdAt'] = $now;
                if (!array_key_exists('createdBy', $session)) $session['createdBy'] = self::currentActorSessionId();
            }
            $sessions[$id] = $session;
        }
        foreach (($existing['sessions'] ?? []) as $session) {
            if (!is_array($session) || empty($session['id'])) continue;
            $id = (string)$session['id'];
            if (!isset($removed[$id]) && !isset($sessions[$id])) $sessions[$id] = $session;
        }
        // Order rule (WORKSPACE_LIFECYCLE_EVENTS.md, Edge Cases): a partial
        // save, one record from a tool or a service, never moves a row. Only a
        // full list, the drawer's own reorder, decides the order. A new id from
        // a partial save goes to the end, where the drawer would put it. Without
        // this rule a single-record save pulled that row to the front, the next
        // full-list save from a tab moved it back, and both published `order`.
        $incomingIds = [];
        foreach (($incoming['sessions'] ?? []) as $s) {
            if (is_array($s) && !empty($s['id'])) $incomingIds[(string)$s['id']] = true;
        }
        $liveExisting = [];
        foreach (array_keys($existingById) as $id) {
            if (!isset($removed[$id])) $liveExisting[] = $id;
        }
        $isFullList = true;
        foreach ($liveExisting as $id) {
            if (!isset($incomingIds[$id])) { $isFullList = false; break; }
        }
        if (!$isFullList) {
            $ordered = [];
            foreach ($liveExisting as $id) {
                if (isset($sessions[$id])) $ordered[$id] = $sessions[$id];
            }
            foreach ($sessions as $id => $s) {
                if (!isset($ordered[$id])) $ordered[$id] = $s;
            }
            // #385: a drawer that does not list every stored row (a row another tab
            // or a tool just added, a hidden one, a test fixture) still sends a
            // reorder, and "not a full list" used to throw that order away, so the
            // rows snapped back on the next load. The rows the save DOES name take
            // the slots those same rows already hold, in the saved order. Rows it
            // does not name keep their place; a save of one row moves nothing.
            $named = [];
            foreach (($incoming['sessions'] ?? []) as $s) {
                $nid = is_array($s) ? (string)($s['id'] ?? '') : '';
                if ($nid !== '' && isset($ordered[$nid]) && !in_array($nid, $named, true)) $named[] = $nid;
            }
            if (count($named) >= 2) {
                $keys = array_keys($ordered);
                $n = 0;
                foreach ($keys as $i => $k) {
                    if (in_array((string)$k, $named, true)) $keys[$i] = $named[$n++];
                }
                $reordered = [];
                foreach ($keys as $k) $reordered[$k] = $ordered[$k];
                $ordered = $reordered;
            }
            $sessions = $ordered;
        }
        $incoming['sessions'] = array_values($sessions);
        if ($tombstones !== []) $incoming['deletedIds'] = $tombstones;
        else unset($incoming['deletedIds']);
        if (!array_key_exists('activeId', $incoming)) $incoming['activeId'] = $existing['activeId'] ?? null;
        if ($incoming['activeId'] !== null && !isset($sessions[(string)$incoming['activeId']])) {
            $incoming['activeId'] = $existing['activeId'] ?? (array_key_first($sessions) ?: null);
        }
        return $incoming;
    }

    /**
     * Who created a brand-new workspace record, for WORKSPACE_LIFECYCLE_EVENTS.md
     * R5's `createdBy` field: the agent session behind AICLI_SESSION_ID, or
     * 'human' when there is none (a browser save, or a call with no session).
     * Guarded with class_exists so a unit test that loads ConfigService alone
     * (without EventActor) still gets a sane default instead of a fatal.
     */
    private static function currentActorSessionId(): string {
        if (!class_exists('\\AICliAgents\\Services\\EventActor')) return 'human';
        try {
            $actor = \AICliAgents\Services\EventActor::current();
        } catch (\Throwable $e) {
            return 'human';
        }
        if (($actor['type'] ?? '') === 'agent' && !empty($actor['sessionId'])) {
            return (string)$actor['sessionId'];
        }
        return 'human';
    }

    /**
     * Return true only when an existing, valid workspace file already contains
     * exactly the requested state. Kept public so the no-write decision can be
     * tested against an isolated fixture without touching a live home overlay.
     */
    public static function workspaceDataMatchesFile(string $file, array $data): bool {
        if (!is_file($file)) return false;
        $raw = @file_get_contents($file);
        if ($raw === false || $raw === '') return false;
        $existing = json_decode($raw, true);
        return is_array($existing) && json_last_error() === JSON_ERROR_NONE && $existing === $data;
    }

    /**
     * Gets environment variables for a specific workspace and agent.
     */
    public static function getWorkspaceEnvs($path, $agentId) {
        $file = self::getEnvFilePath($path, $agentId);
        if (!file_exists($file)) {
            // Fallback to legacy path
            $hash = md5($path . $agentId);
            $legacyFile = SecretPaths::flashRoot() . "/envs/env_$hash.json";
            if (file_exists($legacyFile)) return json_decode(file_get_contents($legacyFile), true) ?: [];
            return [];
        }
        LogService::log("Loading workspace envs for $agentId at $path", LogService::LOG_DEBUG, "ConfigService");
        return json_decode(file_get_contents($file), true) ?: [];
    }

    /**
     * Saves environment variables for a specific workspace and agent.
     */
    public static function saveWorkspaceEnvs($path, $agentId, $envs) {
        LogService::log("Initiating environment variable update for agent $agentId at $path...", LogService::LOG_INFO, "ConfigService");
        
        $oldEnvs = self::getWorkspaceEnvs($path, $agentId);
        $added = 0; $modified = 0; $removed = 0;

        foreach ($envs as $k => $v) {
            if (!isset($oldEnvs[$k])) $added++;
            elseif ((string)$oldEnvs[$k] !== (string)$v) $modified++;
        }
        foreach ($oldEnvs as $k => $v) {
            if (!isset($envs[$k])) $removed++;
        }

        $file = self::getEnvFilePath($path, $agentId);
        // #890: this is the same file EnvService::updateWorkspaceEnvs() changes, so it takes the same lock.
        $ok = false;
        $busy = false;
        EnvService::withLock(static function () use ($file, $envs, &$ok) { $ok = AtomicWriteService::writeJson($file, $envs); }, $busy);

        if ($ok) {
            LogService::log("Successfully updated environment variables for $agentId. Added: $added, Modified: $modified, Removed: $removed.", LogService::LOG_INFO, "ConfigService");
        } else {
            LogService::log("FAILED to save environment variables to $file", LogService::LOG_ERROR, "ConfigService");
        }

        return $ok;
    }

    /**
     * Retrieves the current plugin version from the installed .plg file.
     */
    public static function getVersion() {
        $plg = "/var/log/plugins/unraid-aicliagents.plg";
        if (!file_exists($plg)) return "unknown";
        $content = file_get_contents($plg);
        if (preg_match('/version="([^"]+)"/', $content, $m)) {
            return $m[1];
        }
        return "unknown";
    }

    /**
     * Helper to get the environment file path.
     */
    private static function getEnvFilePath($path, $agentId) {
        $hash = md5($path . $agentId);
        return self::getUserStatePath() . "/envs/env_$hash.json";
    }

    /**
     * Resume-ID persistence for the (workspace path, agent) pair.
     * Captured at clean-close time from the agent's own exit screen
     * (e.g. "claude --resume <uuid>"). Surfaced back to the UI so the
     * next session on the same combo can offer a Resume button.
     */
    /**
     * Human name of a workspace by session id: the live drawer first, then the
     * retained managed snapshot (a workspace closed in the browser but still
     * running keeps its name there). '' when neither knows it — callers pick their
     * own fallback, and must never print a raw id like "sc8ymt" to an operator.
     * One copy, used by the Activity tray's start rows and waiting-message pills.
     */
    public static function workspaceName(string $sessionId): string {
        foreach (self::getWorkspaces()['sessions'] ?? [] as $w) {
            if ((string)($w['id'] ?? '') === $sessionId) {
                $n = trim((string)($w['name'] ?? ''));
                if ($n !== '') return $n;
            }
        }
        $managed = self::getManagedWorkspace($sessionId);
        return is_array($managed) ? trim((string)($managed['name'] ?? '')) : '';
    }

    private static function getResumeFilePath($path, $agentId) {
        $hash = md5($path . $agentId);
        return self::getUserStatePath() . "/resumes/resume_$hash.json";
    }

    // -----------------------------------------------------------------------
    // Resume identity: a conversation belongs to ONE workspace
    // (docs/specs/RESUME_IDENTITY_PER_WORKSPACE.md)
    //
    // Two workspaces may be open on the same folder with the same agent. The old
    // single slot, keyed md5(path . agentId), made them one identity: whichever
    // closed last owned it, and the other resumed that conversation. Now each
    // workspace has its own record, and the per-folder slot survives only as a
    // "last conversation closed in this folder" POINTER that records its owner —
    // it still lets a NEW workspace, created with resume ticked, pick up where the
    // folder left off, but never hands out a conversation an open sibling owns.
    // -----------------------------------------------------------------------

    /** The per-WORKSPACE record: {chat_id, path, agent, saved_at}. */
    private static function getSessionResumeFilePath(string $sessionId): string {
        $sid = preg_replace('/[^A-Za-z0-9_-]/', '', $sessionId);
        return self::getUserStatePath() . "/resumes/session_$sid.json";
    }

    private static function readResumeJson(string $file): ?array {
        if (!is_file($file)) return null;
        $data = json_decode((string)@file_get_contents($file), true);
        return is_array($data) ? $data : null;
    }

    /** Read only the resume record owned by one workspace. */
    public static function workspaceResumeRecord(string $sessionId): ?array {
        if (preg_match('/^[A-Za-z0-9_-]{1,128}$/D', $sessionId) !== 1) return null;
        return self::readResumeJson(self::getSessionResumeFilePath($sessionId));
    }

    /**
     * Ids of the OPEN drawer workspaces on this folder with this agent. Closing a
     * workspace removes it from the drawer, which is exactly what frees its
     * conversation for the next workspace on the folder.
     *
     * @return list<string>
     */
    public static function openWorkspaceIdsFor(string $path, string $agentId): array {
        $want = rtrim($path, '/');
        $out = [];
        foreach (self::getWorkspaces()['sessions'] ?? [] as $w) {
            if (rtrim((string)($w['path'] ?? ''), '/') !== $want) continue;
            if ((string)($w['agentId'] ?? '') !== $agentId) continue;
            $id = (string)($w['id'] ?? '');
            if ($id !== '') $out[] = $id;
        }
        return $out;
    }

    /** Is another OPEN workspace (not $sessionId) on this same folder with this same agent? */
    public static function isSharedFolder(string $path, string $agentId, string $sessionId): bool {
        foreach (self::openWorkspaceIdsFor($path, $agentId) as $id) {
            if ($id !== $sessionId) return true;
        }
        return false;
    }

    /**
     * The chat id a workspace was LAUNCHED with, read from its run script. Used only
     * as EVIDENCE to attribute a legacy (ownerless) folder slot on a shared folder —
     * never as a live identity: Claude forks a conversation on resume, so this is
     * where a workspace started, not where it is now. '' when unknown or fresh.
     */
    public static function launchedChatId(string $sessionId): string {
        $sid = preg_replace('/[^A-Za-z0-9_-]/', '', $sessionId);
        if ($sid === '') return '';
        $user = (self::getConfig()['user'] ?? 'root') ?: 'root';
        $workDir = class_exists('\AICliAgents\Services\UtilityService')
            ? \AICliAgents\Services\UtilityService::getWorkDir($user)
            : (SecretPaths::stateRoot() . "/work/$user");
        $script = "$workDir/aicli-run-$sid.sh";
        if (!is_file($script)) return '';
        if (!preg_match('/^export AICLI_CHAT_SESSION_ID=(\S*)$/m', (string)@file_get_contents($script), $m)) return '';
        $chat = trim($m[1], "'\"");
        return ($chat !== '_fresh_' && preg_match('/^[A-Za-z0-9_-]{1,128}$/D', $chat)) ? $chat : '';
    }

    /**
     * PURE — which conversation may THIS workspace resume? Unit-tested without files.
     *
     * @param array|null           $session   the workspace's own record {chat_id, path, agent}
     * @param array|null           $pointer   the folder pointer {chat_id, owner?}
     * @param string               $sessionId '' for a workspace that does not exist yet
     *                                        (the new-workspace dialog)
     * @param list<string>         $openIds   OPEN drawer workspaces on this folder + agent
     * @param array<string,string> $launched  session id => chat id it launched with (evidence)
     * @return array{chat:?string,reason:string}
     */
    public static function resumeDecision(?array $session, ?array $pointer, string $path, string $agentId,
                                          string $sessionId, array $openIds, array $launched): array {
        // 1. Its own record wins — but only for the folder and agent it was written for.
        if ($session !== null) {
            $own = (string)($session['chat_id'] ?? '');
            if ($own !== '' && rtrim((string)($session['path'] ?? ''), '/') === rtrim($path, '/')
                && (string)($session['agent'] ?? '') === $agentId) {
                return ['chat' => $own, 'reason' => 'own_record'];
            }
        }
        $chat = (string)($pointer['chat_id'] ?? '');
        if ($chat === '') return ['chat' => null, 'reason' => 'none'];
        $owner  = (string)($pointer['owner'] ?? '');
        $others = array_values(array_filter($openIds, static fn($id) => $id !== $sessionId));

        // 2. The folder pointer names its owner (#988). Its owner takes it. A workspace that is not
        //    the owner never takes it while the owner is open. When the owner is gone, a new
        //    workspace may take it only if the conversation still exists on disk ('verify').
        if ($owner !== '') {
            if ($sessionId !== '' && $owner === $sessionId) return ['chat' => $chat, 'reason' => 'own_pointer'];
            if (in_array($owner, $openIds, true))           return ['chat' => null,  'reason' => "owned_by_open:$owner"];
            // John, 2026-11-16: "resume only if it exists". The caller confirms the conversation on disk.
            return ['chat' => $chat, 'reason' => "owner_gone:$owner", 'verify' => true];
        }

        // 3. A legacy slot records no owner. Attribute it by launch evidence, and never
        //    to two workspaces: a sibling that launched with it keeps it.
        foreach ($others as $id) {
            if (($launched[$id] ?? '') === $chat)   return ['chat' => null,  'reason' => "evidence_names:$id"];
        }
        if ($sessionId !== '' && ($launched[$sessionId] ?? '') === $chat) {
            return ['chat' => $chat, 'reason' => 'evidence_names_self'];
        }
        // A legacy slot with no evidence on an unshared folder: handed out only if it exists on disk ('verify').
        if ($others !== [])                         return ['chat' => null,  'reason' => 'shared_no_evidence'];
        return ['chat' => $chat, 'reason' => 'legacy_no_owner', 'verify' => true];
    }

    /** OpenCode 2: true when session_v2 has the id, false when it has not, null when the database cannot be read. */
    private static function opencode2SessionExists(string $db, string $chatId, string $path): ?bool {
        if (!is_file($db) || !class_exists('SQLite3')) return null;
        try {
            $handle = new \SQLite3($db, SQLITE3_OPEN_READONLY);
        } catch (\Throwable $e) {
            return null;
        }
        try {
            $handle->busyTimeout(500);
            $forms = TerminalService::opencodeFolderForms($path);
            $in = [];
            foreach ($forms as $i => $_) $in[] = ":d$i";
            $stmt = @$handle->prepare('SELECT 1 FROM session_v2 WHERE id = :id'
                . ($in === [] ? '' : ' AND directory IN (' . implode(',', $in) . ')') . ' LIMIT 1');
            if ($stmt === false) return null;
            $stmt->bindValue(':id', $chatId, SQLITE3_TEXT);
            foreach ($forms as $i => $form) $stmt->bindValue(":d$i", $form, SQLITE3_TEXT);
            $res = @$stmt->execute();
            if ($res === false) return null;
            return is_array($res->fetchArray(SQLITE3_NUM));
        } finally {
            $handle->close();
        }
    }

    /**
     * Does the agent's OWN store still hold this conversation for this folder? (#988)
     * true = found; false = not found; null = this agent kind has no check here.
     * Agents with a check: Claude Code (<project>/<id>.jsonl), Codex (rollout file with the id),
     * Antigravity (<id>.pb or <id>.db), Muse Code, OpenCode 2 (a row of session_v2). Other SQLite-row agents
     * (OpenCode, Kilo, Goose) have none: null.
     */
    public static function conversationExistsOnDisk(string $agentId, string $chatId, string $path, ?string $homeOverride = null): ?bool {
        if (!preg_match('/^[A-Za-z0-9_-]{8,128}$/D', $chatId)) return false;
        if ($homeOverride !== null) {
            $home = $homeOverride;
        } else {
            $user = (self::getConfig()['user'] ?? 'root') ?: 'root';
            $home = (class_exists('\AICliAgents\Services\UtilityService')
                ? \AICliAgents\Services\UtilityService::getWorkDir($user)
                : (SecretPaths::stateRoot() . "/work/$user")) . '/home';
        }
        switch ($agentId) {
            case 'claude-code':
                foreach (ClaudeSessionNameResolver::projectKeys(rtrim($path, '/')) as $proj) {
                    if (is_file("$home/.claude/projects/$proj/$chatId.jsonl")) return true;
                }
                return false;
            case 'codex-cli':
                return (glob("$home/.codex/sessions/*/*/*/rollout-*$chatId*.jsonl*") ?: []) !== [];
            case 'antigravity-cli':
                return is_file("$home/.gemini/antigravity-cli/conversations/$chatId.pb")
                    || is_file("$home/.gemini/antigravity-cli/conversations/$chatId.db");
            case 'muse-code':
                // #1086: ~/.local/share/muse/sessions/YYYY/MM/DD/<uuid>/session.jsonl
                return (glob("$home/.local/share/muse/sessions/[0-9]*/[0-9]*/[0-9]*/$chatId/session.jsonl") ?: []) !== [];
            case 'opencode2':
                // WEB_CHAT_VIEW.md "OpenCode 2 history": the session is a row of session_v2 in its own database.
                return self::opencode2SessionExists("$home/.local/share/opencode2-xdg/data/opencode/opencode.db", $chatId, $path);
        }
        return null;
    }

    /**
     * The conversation this workspace should resume, or null. $sessionId is the
     * workspace; omit it only where no workspace exists yet (the new-workspace dialog).
     */
    public static function getResumeId($path, $agentId, ?string $sessionId = null, ?string $homeOverride = null) {
        $path = (string)$path; $agentId = (string)$agentId; $sid = (string)($sessionId ?? '');
        $session = $sid !== '' ? self::readResumeJson(self::getSessionResumeFilePath($sid)) : null;
        $pointer = self::readResumeJson(self::getResumeFilePath($path, $agentId));
        $open    = self::openWorkspaceIdsFor($path, $agentId);
        // Evidence is read only for an ownerless (legacy) slot.
        $launched = [];
        if ($pointer !== null && (string)($pointer['owner'] ?? '') === '' && $sid !== '') {
            foreach (array_unique(array_merge($open, [$sid])) as $id) {
                $launched[$id] = self::launchedChatId($id);
            }
        }
        $d = self::resumeDecision($session, $pointer, $path, $agentId, $sid, $open, $launched);
        if (!empty($d['verify']) && $d['chat'] !== null) {
            // A pointer that is not this workspace's own: hand it out only when the agent's own
            // store still holds the conversation (#988, John 2026-11-16).
            $exists = self::conversationExistsOnDisk($agentId, (string)$d['chat'], $path, $homeOverride);
            if ($exists === true) {
                $d = ['chat' => $d['chat'], 'reason' => $d['reason'] . ':confirmed_on_disk'];
            } else {
                $d = ['chat' => null, 'reason' => $d['reason'] . ($exists === null ? ':cannot_check_agent' : ':not_on_disk')];
            }
        }
        if ($d['chat'] === null && $d['reason'] !== 'none') {
            LogService::log("Resume withheld for " . ($sid !== '' ? $sid : 'a new workspace')
                . " at $path ($agentId): {$d['reason']}", LogService::LOG_INFO, 'ConfigService');
        }
        return $d['chat'];
    }

    /**
     * Record a conversation for a workspace. The folder pointer is always updated
     * (it serves the NEXT workspace on this folder) and names its owner.
     */
    /**
     * #1116 (binding record v2, SESSION_MANAGEMENT_DESIGN.md section 2): how sure the plugin is of a conversation id,
     * by where it came from. Additive only in this slice: the record says it; no rule reads it yet.
     */
    public const BINDING_CONFIDENCE = ['native-api' => 'high', 'hook' => 'high', 'person' => 'high', 'moved' => 'high',
        'screen' => 'medium', 'launch' => 'medium', 'disk-guess' => 'low', 'unknown' => 'low'];

    /**
     * #1116: the v2 fields of a workspace's binding record, from the previous record and this save.
     * bound_at stays while the conversation stays; a new conversation starts a new bound_at and the old one goes to
     * `history` (newest last, at most 10). Pure.
     * @param array<string,mixed>|null $previous
     * @return array<string,mixed>
     */
    public static function bindingV2Fields(?array $previous, string $chatId, string $source, string $agentVersion, int $now): array
    {
        $source = array_key_exists($source, self::BINDING_CONFIDENCE) ? $source : 'unknown';
        $prevChat = is_array($previous) ? (string)($previous['chat_id'] ?? '') : '';
        $history = is_array($previous['history'] ?? null) ? array_values($previous['history']) : [];
        $bindingRevision = max(1, (int)($previous['binding_revision'] ?? (count($history) + 1)));
        $boundAt = $now;
        if ($prevChat !== '' && $prevChat === $chatId) {
            $boundAt = (int)($previous['bound_at'] ?? $previous['saved_at'] ?? $now);
        } elseif ($prevChat !== '') {
            $history[] = ['chat_id' => $prevChat, 'until' => $now, 'reason' => 'replaced'];
            $history = array_slice($history, -10);
        }
        if ($previous !== null && $prevChat !== $chatId) $bindingRevision++;
        return [
            'schema' => 2,
            'binding_revision' => $bindingRevision,
            'source' => $source,
            'confidence' => self::BINDING_CONFIDENCE[$source],
            'agent_version' => $agentVersion,
            'bound_at' => $boundAt,
            'verified_at' => $now,
            'state' => 'bound',
            'history' => $history,
        ];
    }

    public static function saveResumeId($path, $agentId, $chatId, ?string $sessionId = null, string $source = 'unknown') {
        $sid = (string)($sessionId ?? '');
        if ($sid !== '' && !SessionLaunchLock::acquire($sid, SessionLaunchLock::START_WAIT_SECONDS)) return false;
        try {
            $now = time();
            // #988: a close races the removal of the workspace. A workspace that is being deleted or
            // is deleted keeps no resume record: it would be an orphan that a later workspace could meet.
            if ($sid !== '' && self::isWorkspaceRemoved($sid)) return true;
            // CLAUDE_RESUME_BY_SESSION_ID.md R1/R4: a named Claude session's exit line gives
            // its NAME, which is not unique. Every save path comes through here, so resolve
            // it to the conversation's id once, before anything is written.
            if ((string)$agentId === ClaudeSessionNameResolver::AGENT_ID && is_string($chatId)
                && !ClaudeSessionNameResolver::isSessionId($chatId)) {
                $previous = $sid !== '' ? self::readResumeJson(self::getSessionResumeFilePath($sid)) : null;
                $chatId = ClaudeSessionNameResolver::resolve((string)$agentId, (string)$path, $chatId,
                    is_array($previous) ? (string)($previous['chat_id'] ?? '') : null,
                    $sid !== '' && self::isSharedFolder((string)$path, (string)$agentId, $sid));
            }
            $ok = AtomicWriteService::writeJson(self::getResumeFilePath($path, $agentId),
                ['chat_id' => $chatId, 'saved_at' => $now, 'owner' => $sid]);
            if ($sid !== '') {
                $file = self::getSessionResumeFilePath($sid);
                $version = '';
                try { $version = (string)AgentRegistry::getInstalledVersion((string)$agentId); } catch (\Throwable $e) { /* unknown */ }
                $ok = AtomicWriteService::writeJson($file,
                    ['chat_id' => $chatId, 'path' => (string)$path, 'agent' => (string)$agentId, 'saved_at' => $now]
                    + self::bindingV2Fields(self::readResumeJson($file), (string)$chatId, $source, $version, $now)) && $ok;
            }
            return $ok;
        } finally {
            if ($sid !== '') SessionLaunchLock::release($sid);
        }
    }

    /**
     * Record a conversation id that came from DISK — the newest in this folder's
     * store — rather than from the workspace's own screen. On a folder another open
     * workspace shares, "newest on disk" is as likely the sibling's conversation as
     * this one's, so it is NOT saved: the workspace keeps its last good record. A
     * stale conversation that is its own beats a fresh one that is someone else's.
     *
     * @return bool true when saved
     */
    /**
     * #1383: link a RUNNING Claude or Codex workspace to its own conversation, for the web chat. The newest
     * conversation of the workspace folder that was written since the run started (`$since`, the tmux start time)
     * is saved through saveDiskFallbackResumeId, which refuses a folder that another open workspace shares. A scan
     * runs at most once in 20 seconds for each workspace, because the chat page reads every few seconds.
     */
    public static function captureLiveConversationLink(string $sessionId, string $agentId, string $path, int $since): bool {
        if (preg_match('/^[A-Za-z0-9_-]{1,128}$/D', $sessionId) !== 1 || $path === '' || $since <= 0) return false;
        $stamp = self::getUserStatePath() . "/resumes/.live-link-$sessionId";
        $last = @filemtime($stamp);
        if ($last !== false && time() - $last < 20) return false;
        @touch($stamp);
        $chatId = \AICliAgents\Handlers\TerminalHandler::discoverLatestSessionId($agentId, $path, null, $since);
        if ($chatId === null || $chatId === '') return false;
        return self::saveDiskFallbackResumeId($path, $agentId, $chatId, $sessionId);
    }

    /** A command of a person that ends the conversation and opens an empty one, in Claude Code, Codex and OpenCode 2. */
    public const NEW_CONVERSATION_COMMAND = '~^/(?:clear|new)\s*$~iD';

    private static function clearedMarkPath(string $sessionId): string {
        return self::getUserStatePath() . '/resumes/.cleared-' . preg_replace('/[^A-Za-z0-9_-]/', '', $sessionId) . '.json';
    }

    /** #1515: a person sent /clear or /new from the chat while this conversation was linked. */
    public static function markConversationCleared(string $sessionId, string $conversationId, ?int $now = null): bool {
        if (preg_match('/^[A-Za-z0-9_-]{1,128}$/D', $sessionId) !== 1 || $conversationId === '') return false;
        return AtomicWriteService::writeJson(self::clearedMarkPath($sessionId), ['chat_id' => $conversationId, 'at' => $now ?? time()]);
    }

    /** #1515: when a person cleared this conversation, or 0. A mark of another conversation does not count. */
    public static function conversationClearedAt(string $sessionId, string $conversationId): int {
        $file = self::clearedMarkPath($sessionId);
        $mark = $conversationId !== '' && is_file($file) ? json_decode((string)@file_get_contents($file), true) : null;
        return is_array($mark) && (string)($mark['chat_id'] ?? '') === $conversationId ? (int)($mark['at'] ?? 0) : 0;
    }

    /**
     * #1515: a running workspace follows its own new conversation (/clear, /new). True when the link moved.
     * - After the command from the chat: the newest conversation of the folder that was written since then, for each agent with a live link.
     * - Without it (typed in the terminal): only OpenCode 2, whose store tells a new conversation from a child and says that the old one is idle.
     * A folder that another open workspace of the agent shares never moves (saveDiskFallbackResumeId). One look in 5 seconds is enough.
     */
    public static function followNewConversation(string $sessionId, string $agentId, string $path, string $conversationId, int $since): bool {
        if (preg_match('/^[A-Za-z0-9_-]{1,128}$/D', $sessionId) !== 1 || $path === '' || $conversationId === '' || $since <= 0) return false;
        $cleared = self::conversationClearedAt($sessionId, $conversationId);
        $saved = in_array($agentId, ['opencode', 'kilocode', 'muse-code'], true); // #1543: their store names each new conversation of this run
        if ($cleared === 0 && $agentId !== 'opencode2' && !$saved) return false;
        $stamp = self::getUserStatePath() . "/resumes/.follow-$sessionId";
        $last = @filemtime($stamp);
        if ($last !== false && time() - $last < 5) return false;
        @touch($stamp);
        $next = $cleared > 0
            ? \AICliAgents\Handlers\TerminalHandler::discoverLatestSessionId($agentId, $path, null, max($since, $cleared))
            : ($saved ? TerminalService::savedNewerConversation($agentId, null, $path, $conversationId, $since)
                : TerminalService::opencode2NewerConversation(null, $path, $conversationId, $since));
        if ($next === null || $next === '' || $next === $conversationId) return false;
        if (!self::saveDiskFallbackResumeId($path, $agentId, $next, $sessionId)) return false;
        @unlink(self::clearedMarkPath($sessionId));
        return true;
    }

    /**
     * #1486: the start opens a conversation again. When the link of the workspace names another agent, or there is none, that
     * conversation becomes the link, so the chat works at once after a change of the agent. A link of the same agent is not touched.
     */
    public static function linkResumedConversation(string $sessionId, string $agentId, string $path, ?string $chatId): bool {
        if ($path === '' || preg_match('/^[A-Za-z0-9_-]{1,128}$/D', $sessionId) !== 1) return false;
        if (!self::launchLinkWanted(self::readResumeJson(self::getSessionResumeFilePath($sessionId)), $agentId, $chatId)) return false;
        // The conversation must still be there: true only when the store of the agent says so.
        if (self::conversationExistsOnDisk($agentId, (string)$chatId, $path) !== true) return false;
        return (bool)self::saveResumeId($path, $agentId, $chatId, $sessionId, 'launch');
    }

    /** Pure: does the start save the conversation that it opens again as the link of the workspace? @param array<string,mixed>|null $saved */
    public static function launchLinkWanted(?array $saved, string $agentId, ?string $chatId): bool {
        if (!in_array($agentId, WorkspaceBindingService::LIVE_LINK_AGENTS, true)) return false;
        if ($chatId === null || in_array($chatId, ['auto', '_fresh_'], true) || preg_match('/^[A-Za-z0-9_.:-]{1,200}$/D', $chatId) !== 1) return false;
        return $saved === null || (string)($saved['agent'] ?? '') !== $agentId;
    }

    public static function saveDiskFallbackResumeId($path, $agentId, $chatId, ?string $sessionId = null): bool {
        $sid = (string)($sessionId ?? '');
        if ($sid !== '' && self::isSharedFolder((string)$path, (string)$agentId, $sid)) {
            LogService::log("Resume not saved for $sid at $path ($agentId): the newest conversation on disk cannot be"
                . " attributed on a folder another open workspace shares", LogService::LOG_INFO, 'ConfigService');
            return false;
        }
        return (bool)self::saveResumeId($path, $agentId, $chatId, $sessionId, 'disk-guess');
    }

    /** "Start as new": drop this workspace's record, and the folder pointer only if it is ours to drop. */
    public static function clearResumeId($path, $agentId, ?string $sessionId = null) {
        $sid = (string)($sessionId ?? '');
        if ($sid !== '' && !SessionLaunchLock::acquire($sid, SessionLaunchLock::START_WAIT_SECONDS)) return false;
        try {
            if ($sid !== '') @unlink(self::getSessionResumeFilePath($sid));
            if ($sid !== '') @unlink(self::clearedMarkPath($sid));
            $file    = self::getResumeFilePath($path, $agentId);
            $pointer = self::readResumeJson($file);
            if ($pointer === null) return true;
            $owner = (string)($pointer['owner'] ?? '');
            $ours  = $owner === $sid
                || ($owner === '' && ($sid === '' || !self::isSharedFolder((string)$path, (string)$agentId, $sid)));
            return $ours ? @unlink($file) : true;
        } finally {
            if ($sid !== '') SessionLaunchLock::release($sid);
        }
    }

    /**
     * #988: a removed workspace takes its resume records and its launch arguments with it.
     * Called after a workspace list save that removed ids. Removes session_<id>.json, the
     * folder pointer the workspace owns and its own args_id file. The folder args file
     * (args_ws_*) is ARCHIVED, not deleted, when no remaining workspace uses that folder
     * and agent: a later new workspace on the folder must not inherit them. Records of
     * other workspaces are never touched. Best effort: a failure never fails the save.
     *
     * @param list<array<string,mixed>> $before sessions before the save
     * @param list<array<string,mixed>> $after  sessions after the save
     * @param list<mixed>               $removedIds
     */
    public static function releaseRemovedWorkspaceState(array $before, array $after, array $removedIds): void {
        try {
            $live = [];
            foreach ($after as $w) if (is_array($w)) $live[(string)($w['id'] ?? '')] = $w;
            $beforeById = [];
            foreach ($before as $w) if (is_array($w)) $beforeById[(string)($w['id'] ?? '')] = $w;
            foreach ($removedIds as $id) {
                if (!is_string($id) || $id === '' || isset($live[$id])) continue;
                // A removed workspace cannot own a live background job. Stop
                // its verified job process groups after the workspace save.
                try { BackgroundJobService::workspaceDeleted($id); }
                catch (\Throwable $e) { LogService::log('background job stop after workspace removal failed', LogService::LOG_WARN, 'ConfigService'); }
                // #1371: its planned Continues go with it (SCHEDULED_CONTINUE.md, Edge Cases).
                try { self::clearScheduledContinue($id); }
                catch (\Throwable $e) { LogService::log('planned Continue removal after workspace removal failed', LogService::LOG_WARN, 'ConfigService'); }
                try { TmuxService::forgetPendingRelay($id); }
                catch (\Throwable $e) { LogService::log('Relay queue removal after workspace removal failed', LogService::LOG_WARN, 'ConfigService'); }
                $rec = $beforeById[$id] ?? null;
                $path = (string)($rec['path'] ?? '');
                $agent = (string)($rec['agentId'] ?? '');
                $shared = false;
                if ($rec !== null) {
                    foreach ($live as $w) {
                        if (rtrim((string)($w['path'] ?? ''), '/') === rtrim($path, '/') && (string)($w['agentId'] ?? '') === $agent) { $shared = true; break; }
                    }
                }
                // Serialize binding removal with a person-prompt paste. If the sender holds the
                // lock, leave these records for a later orphan sweep instead of racing its final check.
                if (SessionLaunchLock::acquire($id, 0.25)) {
                    try {
                        $ownSession = self::readResumeJson(self::getSessionResumeFilePath($id));
                        $ownChat = is_array($ownSession) ? (string)($ownSession['chat_id'] ?? '') : '';
                        @unlink(self::getSessionResumeFilePath($id));
                        if ($path !== '' && $agent !== '') {
                            $ptrFile = self::getResumeFilePath($path, $agent);
                            $ptr = self::readResumeJson($ptrFile);
                            $ptrOwner = is_array($ptr) ? (string)($ptr['owner'] ?? '') : '';
                            $ownsPointer = $ptrOwner === $id
                                // Older run loops saved no owner. The conversation id still identifies their pointer.
                                || (!$shared && is_array($ptr) && $ptrOwner === ''
                                    && $ownChat !== '' && (string)($ptr['chat_id'] ?? '') === $ownChat);
                            if ($ownsPointer) @unlink($ptrFile);
                        }
                    } finally {
                        SessionLaunchLock::release($id);
                    }
                }
                ArgsService::deleteIdArgs($id);
                if ($rec === null) continue;
                if ($path === '' || $agent === '') continue;
                if (!$shared) {
                    // #988 launch arguments; #989 environment variables and workspace secrets.
                    // The log lines name the kind of file only, never a key or a value.
                    $items = [
                        ['launch arguments', ArgsService::getWorkspaceArgsPath($path, $agent), false],
                        ['environment variables', EnvService::getWorkspaceEnvPath($path, $agent), true],
                        ['environment variables (old location)', SecretPaths::flashRoot() . '/envs/env_' . md5($path . $agent) . '.json', true],
                        ['workspace secrets', SecretService::getWorkspaceSecretsPath($path, $agent), true],
                    ];
                    foreach ($items as [$label, $file, $private]) {
                        if (self::archiveFolderFile($file, $id, $private)) {
                            LogService::log("The $label of the folder $path ($agent) were archived: workspace $id was the last one on it", LogService::LOG_INFO, 'ConfigService');
                        }
                    }
                }
            }
            self::sweepOrphanResumeRecords(array_keys($live));
        } catch (\Throwable $e) {
            LogService::log('releaseRemovedWorkspaceState failed: ' . $e->getMessage(), LogService::LOG_WARN, 'ConfigService');
        }
    }

    /**
     * #988 / #989: move a per-folder file into a "removed" folder next to it, named with the
     * workspace id and the time. A private file (environment variables, secrets) keeps mode
     * 0600 and its archive folder is 0700. Returns true when a file was moved.
     */
    private static function archiveFolderFile(string $file, string $workspaceId, bool $private): bool {
        if (!is_file($file)) return false;
        $dir = dirname($file) . '/removed';
        if (!is_dir($dir)) @mkdir($dir, $private ? 0700 : 0755, true);
        if ($private) @chmod($dir, 0700);
        $target = $dir . '/' . pathinfo($file, PATHINFO_FILENAME) . '-' . preg_replace('/[^A-Za-z0-9_-]/', '', $workspaceId) . '-' . date('Ymd-His') . '.' . pathinfo($file, PATHINFO_EXTENSION);
        if (!@rename($file, $target)) return false;
        if ($private) @chmod($target, 0600);
        return true;
    }

    /** Resume records older than this many seconds, with no workspace, count as orphans. */
    public const ORPHAN_RESUME_MIN_AGE = 3600;

    /**
     * #988: remove session_<id>.json (and folder pointers with an owner) whose workspace no
     * longer exists. Safe: a record whose workspace id is live, a Relay actor or a managed
     * workspace stays, and a young file stays (a new workspace may start before its first save).
     *
     * @param list<string> $liveIds ids of the workspaces that exist now
     * @return int number of files removed
     */
    public static function sweepOrphanResumeRecords(array $liveIds): int {
        $dir = self::getUserStatePath() . '/resumes';
        if (!is_dir($dir)) return 0;
        $keep = array_fill_keys(array_merge($liveIds, array_keys(self::relayActorIds()), array_keys(self::getManagedWorkspaces())), true);
        $n = 0; $now = time();
        foreach (glob($dir . '/session_*.json') ?: [] as $f) {
            $id = substr(basename($f, '.json'), 8);
            if (isset($keep[$id]) || ($now - (int)@filemtime($f)) < self::ORPHAN_RESUME_MIN_AGE) continue;
            if (!SessionLaunchLock::acquire($id, 0.25)) continue;
            try {
                if (@unlink($f)) $n++;
            } finally {
                SessionLaunchLock::release($id);
            }
        }
        foreach (glob($dir . '/resume_*.json') ?: [] as $f) {
            $ptr = self::readResumeJson($f);
            $owner = is_array($ptr) ? (string)($ptr['owner'] ?? '') : '';
            if ($owner === '' || isset($keep[$owner]) || ($now - (int)@filemtime($f)) < self::ORPHAN_RESUME_MIN_AGE) continue;
            if (!SessionLaunchLock::acquire($owner, 0.25)) continue;
            try {
                if (@unlink($f)) $n++;
            } finally {
                SessionLaunchLock::release($owner);
            }
        }
        if ($n > 0) LogService::log("Removed $n orphan resume record(s) of deleted workspaces", LogService::LOG_INFO, 'ConfigService');
        return $n;
    }

    // -----------------------------------------------------------------------
    // Auto-launch preference persistence (per workspace+agent pair)
    // -----------------------------------------------------------------------

    private static function getAutoLaunchFilePath($path, $agentId): string
    {
        $hash = md5($path . $agentId);
        return self::getUserStatePath() . "/autolaunch/autolaunch_$hash.json";
    }

    public static function getAutoLaunch($path, $agentId): array
    {
        $file = self::getAutoLaunchFilePath($path, $agentId);
        if (!file_exists($file)) return ['autoLaunch' => false, 'freshIfNoResume' => false];
        $data = json_decode(file_get_contents($file), true);
        return is_array($data) ? $data : ['autoLaunch' => false, 'freshIfNoResume' => false];
    }

    public static function saveAutoLaunch($path, $agentId, bool $autoLaunch, bool $freshIfNoResume): bool
    {
        $file = self::getAutoLaunchFilePath($path, $agentId);
        $data = ['autoLaunch' => $autoLaunch, 'freshIfNoResume' => $freshIfNoResume];
        return AtomicWriteService::writeJson($file, $data);
    }

    public static function clearAutoLaunch($path, $agentId): void
    {
        @unlink(self::getAutoLaunchFilePath($path, $agentId));
    }

    // -----------------------------------------------------------------------
    // Agent-level auto-launch preference (R-C1/R-C2, CLAUDE_RELAUNCH_SURVIVAL).
    //
    // Auto-launch is an AGENT-LEVEL setting: enabling it for an agent makes ALL
    // of that agent's workspaces auto-launch/relaunch after a deploy, regardless
    // of how many are open. This supersedes the per-(path,agent) flag above (kept
    // only for the one-time migration; new writes go agent-scoped). Stored in a
    // single HOME-resident map so the whole agent set is one read.
    // -----------------------------------------------------------------------

    private static function getAgentAutoLaunchFilePath(): string
    {
        return self::getUserStatePath() . "/autolaunch_agents.json";
    }

    /** SCHEDULED_CONTINUE.md (#234): per-workspace scheduled-continue sidecar,
     *  keyed by session id, mirroring the auto-launch sidecar so a stale browser
     *  workspaces.json save can never clobber a server-set schedule. */
    private static function getScheduledContinueFilePath(): string
    {
        return self::getUserStatePath() . "/scheduled_continue.json";
    }

    /** Sources a scheduled-continue entry can have. */
    public const SCHEDULED_CONTINUE_SOURCES = ['user', 'agent', 'quota-detect', 'transient-error'];

    /** At most this many `user` entries (operator or agent) for one workspace (#831). */
    public const SCHEDULED_CONTINUE_USER_CAP = 20;

    /**
     * #831: turn the stored value of one workspace into a list of entries.
     * The old shape was ONE entry (an object with an `at` key). It reads as a list of one.
     * An entry without an `id` gets a stable id made from its own fields, so the same
     * old entry has the same id on every read until the next write stores it.
     *
     * @param mixed $raw
     * @return list<array<string,mixed>>
     */
    public static function normalizeScheduledEntries($raw, string $sessionId = ''): array
    {
        if (!is_array($raw) || $raw === []) return [];
        $list = array_key_exists('at', $raw) ? [$raw] : array_values($raw);
        $out = [];
        foreach ($list as $e) {
            if (!is_array($e) || !isset($e['at'])) continue;
            if (!isset($e['id']) || !is_string($e['id']) || $e['id'] === '') {
                $e['id'] = substr(sha1($sessionId . '|' . (int)$e['at'] . '|' . (int)($e['created_at'] ?? 0) . '|' . (string)($e['source'] ?? 'user')), 0, 8);
            }
            $out[] = $e;
        }
        return $out;
    }

    /** @return array<string,list<array<string,mixed>>> workspace id => entries (old single-entry files are migrated on read) */
    public static function getScheduledContinueMap(): array
    {
        $file = self::getScheduledContinueFilePath();
        if (!file_exists($file)) return [];
        $data = json_decode((string)file_get_contents($file), true);
        if (!is_array($data)) return [];
        $map = [];
        foreach ($data as $sid => $raw) {
            $list = self::normalizeScheduledEntries($raw, (string)$sid);
            if ($list !== []) $map[(string)$sid] = $list;
        }
        return $map;
    }

    /** @return list<array<string,mixed>> every entry of one workspace, in the order they were added */
    public static function getScheduledContinues(string $sessionId): array
    {
        return self::getScheduledContinueMap()[$sessionId] ?? [];
    }

    /** The first entry of one workspace, or null when none is set. */
    public static function getScheduledContinue(string $sessionId): ?array
    {
        return self::getScheduledContinues($sessionId)[0] ?? null;
    }

    /**
     * #831: the text the ticker types for an operator or agent entry, or null for the plain Continue
     * nudge. A `reason` puts the tag `[Scheduled: <reason>] ` in front. A `message` replaces the
     * standard continue prompt, but only for a `user` entry: the `message` of a quota-detect entry is
     * a note for the person and is never typed.
     *
     * @param array<string,mixed> $entry
     */
    public static function scheduledContinueText(array $entry): ?string
    {
        $reason = trim((string)($entry['reason'] ?? ''));
        $message = trim((string)($entry['message'] ?? ''));
        $source = (string)($entry['source'] ?? 'user');
        $ownMessage = in_array($source, ['user', 'agent'], true) && $message !== '';
        // #992 R7: an entry that an agent made always starts with the plugin's sender tag, so the target knows
        // who scheduled it and a person reading the terminal sees it was not typed by a person.
        $tag = $source === 'agent' ? AgentChangeGuard::namedTag((string)($entry['createdBy'] ?? '')) : '';
        if ($reason === '' && !$ownMessage && $tag === '') return null;
        return $tag . ($reason !== '' ? '[Scheduled: ' . $reason . '] ' : '') . ($ownMessage ? $message : TmuxService::CONTINUE_PROMPT);
    }

    /**
     * The subject of the record for the text that scheduledContinueText() types: a planned message of a person, or of an agent
     * with the name of that agent. The reason of the entry is the one fact.
     *
     * @param array<string,mixed> $entry
     * @return array<string,mixed>
     */
    public static function scheduledContinueAbout(array $entry): array
    {
        $reason = trim((string)($entry['reason'] ?? ''));
        $facts = $reason !== '' ? ['reason' => $reason] : [];
        // The wake-up of the usage-limit feature always has a reason, but it is the plugin that asks the agent to continue.
        if ((string)($entry['source'] ?? 'user') === 'quota-detect') return TmuxService::noticeAboutFor('continue', $facts + ['cause' => 'limit']);
        if ((string)($entry['source'] ?? 'user') === 'agent') {
            $name = AgentChangeGuard::senderName((string)($entry['createdBy'] ?? ''));
            return TmuxService::noticeAboutFor('planned_agent', $facts, $name !== '' ? [['name' => $name, 'server' => '', 'remote' => false]] : []);
        }
        return TmuxService::noticeAboutFor('planned_person', $facts);
    }

    /** How long a writer waits for the scheduled-continue lock before it goes on without it. */
    private const SCHEDULED_CONTINUE_LOCK_WAIT_S = 2.0;

    /**
     * Test seam: called inside the scheduled-continue lock, after the map was read and
     * before it is written back. A test uses it to look at what a second writer could do.
     * @var callable|null
     */
    public static $afterScheduledContinueRead = null;

    /**
     * Read the map, change it and write it back while holding one lock (the lost-update item of #661).
     * The poll (set), the ticker (clear) and the UI (set/clear) run in different processes.
     * Each one used to read the whole map, change one entry and write the whole map back, so
     * a write that landed between the read and the write was lost. The lock is taken with
     * LOCK_NB in a poll loop with a deadline, never a blocking flock. When a holder is stuck
     * past the deadline, the change is still made without the lock (the old behaviour): a
     * stuck holder must not stop the supervisor tick.
     *
     * @param callable(array):?array $mutate returns the new map, or null for "nothing to write"
     */
    private static function mutateScheduledContinueMap(callable $mutate): bool
    {
        $path = self::getScheduledContinueFilePath();
        $lockPath = $path . '.lock';
        @mkdir(dirname($lockPath), 0755, true);
        $lock = @fopen($lockPath, 'c');
        if ($lock !== false) {
            $deadline = microtime(true) + self::SCHEDULED_CONTINUE_LOCK_WAIT_S;
            $held = false;
            do {
                if (@flock($lock, LOCK_EX | LOCK_NB)) { $held = true; break; }
                usleep(20000);
            } while (microtime(true) < $deadline);
            if (!$held) { @fclose($lock); $lock = false; }
        }
        try {
            $map = self::getScheduledContinueMap();
            if (is_callable(self::$afterScheduledContinueRead)) {
                call_user_func(self::$afterScheduledContinueRead);
            }
            $new = $mutate($map);
            if ($new === null) return true;
            return AtomicWriteService::writeJson($path, $new);
        } finally {
            if ($lock !== false) { @flock($lock, LOCK_UN); @fclose($lock); }
        }
    }

    /**
     * Add one entry to a workspace's list (#831). Returns the entry id, or null on failure
     * (see $error). Rules, all inside the lock: a `quota-detect` entry replaces the
     * workspace's older `quota-detect` and `transient-error` entries; a `transient-error`
     * entry replaces the older `transient-error` entry; neither removes a `user` entry.
     * A `user` entry is refused above SCHEDULED_CONTINUE_USER_CAP.
     *
     * @param array<string,mixed> $entry
     */
    public static function addScheduledContinue(string $sessionId, array $entry, ?string &$error = null): ?string
    {
        $error = null;
        if ($sessionId === '') { $error = 'A workspace id is required.'; return null; }
        $source = (string)($entry['source'] ?? 'user');
        $entry['source'] = $source;
        $id = isset($entry['id']) && is_string($entry['id']) && $entry['id'] !== '' ? $entry['id'] : bin2hex(random_bytes(4));
        $entry['id'] = $id;
        $failure = null;
        $ok = self::mutateScheduledContinueMap(static function (array $map) use ($sessionId, $entry, $source, &$failure): ?array {
            $list = $map[$sessionId] ?? [];
            if ($source === 'user' || $source === 'agent') {
                // #992: agent entries share the limit of a person's entries.
                $users = count(array_filter($list, static fn(array $e): bool => in_array($e['source'] ?? 'user', ['user', 'agent'], true)));
                if ($users >= self::SCHEDULED_CONTINUE_USER_CAP) {
                    $failure = 'This workspace already has ' . self::SCHEDULED_CONTINUE_USER_CAP . ' wake-ups. Remove one first.';
                    return null;
                }
            } else {
                $replaced = $source === 'quota-detect' ? ['quota-detect', 'transient-error'] : [$source];
                $list = array_values(array_filter($list, static fn(array $e): bool => !in_array((string)($e['source'] ?? 'user'), $replaced, true)));
            }
            $list[] = $entry;
            $map[$sessionId] = $list;
            return $map;
        });
        if ($failure !== null) { $error = $failure; return null; }
        if (!$ok) { $error = 'Write failed.'; return null; }
        if (in_array($source, ['user', 'agent'], true) && trim((string)($entry['message'] ?? '')) !== '') self::notePlannedText($sessionId, (string)$entry['message']);
        return $id;
    }

    /** Where the plugin keeps the hashes of the planned messages that it saved, for the chat page (AgentNoticeReader). */
    private static function plannedTextsPath(): string
    {
        return self::getUserStatePath() . '/scheduled_continue_texts.json';
    }

    /**
     * Remember that the plugin saved this planned message for this workspace. Only a hash is kept (the newest 50 for each workspace).
     * A plan that was used and removed stays known, so the chat page can still show its typed text as a plan.
     */
    private static function notePlannedText(string $sessionId, string $message): void
    {
        try {
            $file = self::plannedTextsPath();
            $all = is_file($file) ? json_decode((string)@file_get_contents($file), true) : [];
            $all = is_array($all) ? $all : [];
            $list = is_array($all[$sessionId] ?? null) ? $all[$sessionId] : [];
            $hash = AgentNoticeLog::hashOf($message);
            $list = array_values(array_filter($list, static fn($h): bool => $h !== $hash));
            $list[] = $hash;
            $all[$sessionId] = array_slice($list, -50);
            AtomicWriteService::writeJson($file, $all);
        } catch (\Throwable $e) {
            // A help for the chat page only.
        }
    }

    /** Did the plugin save this text as a planned message of this workspace (a plan that is set now, or one that was used before)? */
    public static function plannedTextKnown(string $sessionId, string $text): bool
    {
        try {
            $hash = AgentNoticeLog::hashOf($text);
            foreach (self::getScheduledContinues($sessionId) as $e) {
                if (in_array((string)($e['source'] ?? 'user'), ['user', 'agent'], true) && AgentNoticeLog::hashOf((string)($e['message'] ?? '')) === $hash) return true;
            }
            $file = self::plannedTextsPath();
            $all = is_file($file) ? json_decode((string)@file_get_contents($file), true) : [];
            return is_array($all) && is_array($all[$sessionId] ?? null) && in_array($hash, $all[$sessionId], true);
        } catch (\Throwable $e) {
            return false;
        }
    }

    /** Add one entry. Kept for the callers that need only a yes or no. */
    public static function setScheduledContinue(string $sessionId, array $entry): bool
    {
        return self::addScheduledContinue($sessionId, $entry) !== null;
    }

    /** Replace the entry that has this id (the ticker advances a repeating entry this way). False when it is gone. */
    public static function replaceScheduledContinue(string $sessionId, string $entryId, array $entry): bool
    {
        if ($sessionId === '' || $entryId === '') return false;
        $found = false;
        $ok = self::mutateScheduledContinueMap(static function (array $map) use ($sessionId, $entryId, $entry, &$found): ?array {
            foreach ($map[$sessionId] ?? [] as $i => $e) {
                if (($e['id'] ?? '') === $entryId) {
                    $entry['id'] = $entryId;
                    $map[$sessionId][$i] = $entry;
                    $found = true;
                    return $map;
                }
            }
            return null;
        });
        return $ok && $found;
    }

    /** Mark the current scheduled occurrence when its due time first waits behind a usage limit. */
    public static function markScheduledContinueHeld(string $sessionId, string $entryId, int $expectedAt, int $heldSince): bool
    {
        if ($sessionId === '' || $entryId === '' || $expectedAt <= 0) return false;
        $found = false;
        $ok = self::mutateScheduledContinueMap(static function (array $map) use ($sessionId, $entryId, $expectedAt, $heldSince, &$found): ?array {
            foreach ($map[$sessionId] ?? [] as $i => $entry) {
                if ((string)($entry['id'] ?? '') !== $entryId || (int)($entry['at'] ?? 0) !== $expectedAt
                    || (int)($entry['last_fired_at'] ?? 0) >= $expectedAt) continue;
                $found = true;
                if ((int)($entry['held_since'] ?? 0) > 0) return null;
                $entry['held_since'] = max(1, $heldSince);
                $map[$sessionId][$i] = $entry;
                return $map;
            }
            return null;
        });
        return $ok && $found;
    }

    /**
     * Remove entries of one workspace. With $entryId only that entry goes; with $source
     * only the entries of that source go (a detector clears its own entry and nothing
     * else); with neither, all go. No-op when nothing matches.
     *
     * @return int how many entries were removed
     */
    public static function clearScheduledContinue(string $sessionId, ?string $entryId = null, ?string $source = null): int
    {
        if ($sessionId === '') return 0;
        $removed = 0;
        self::mutateScheduledContinueMap(static function (array $map) use ($sessionId, $entryId, $source, &$removed): ?array {
            if (!isset($map[$sessionId])) return null;
            $keep = [];
            foreach ($map[$sessionId] as $e) {
                $match = ($entryId === null || ($e['id'] ?? '') === $entryId)
                    && ($source === null || (string)($e['source'] ?? 'user') === $source);
                if ($match) $removed++; else $keep[] = $e;
            }
            if ($removed === 0) return null;
            if ($keep === []) unset($map[$sessionId]); else $map[$sessionId] = $keep;
            return $map;
        });
        return $removed;
    }

    /**
     * Reads the full agent-level auto-launch map: { agentId => {autoLaunch, freshIfNoResume} }.
     */
    public static function getAgentAutoLaunchMap(): array
    {
        $file = self::getAgentAutoLaunchFilePath();
        if (!file_exists($file)) return [];
        $data = json_decode((string)file_get_contents($file), true);
        return is_array($data) ? $data : [];
    }

    /**
     * Agent-level auto-launch preference for a single agent.
     * @return array{autoLaunch:bool, freshIfNoResume:bool}
     */
    public static function getAgentAutoLaunch(string $agentId): array
    {
        $map = self::getAgentAutoLaunchMap();
        $entry = $map[$agentId] ?? null;
        // #86: saved drawer workspaces are restart-enabled by default. An entry
        // only exists when the user has made an explicit choice, so a stored
        // false remains the opt-out while an absent row means ON.
        if (!is_array($entry)) return ['autoLaunch' => true, 'freshIfNoResume' => true];
        return [
            'autoLaunch'      => !empty($entry['autoLaunch']),
            'freshIfNoResume' => !empty($entry['freshIfNoResume']),
        ];
    }

    /**
     * Sets the agent-level auto-launch preference. Persists the whole map atomically.
     */
    public static function setAgentAutoLaunch(string $agentId, bool $autoLaunch, bool $freshIfNoResume): bool
    {
        if ($agentId === '') return false;
        $map = self::getAgentAutoLaunchMap();
        $map[$agentId] = ['autoLaunch' => $autoLaunch, 'freshIfNoResume' => $freshIfNoResume];
        return AtomicWriteService::writeJson(self::getAgentAutoLaunchFilePath(), $map);
    }

    /**
     * Removes the agent-level auto-launch entry for one agent. No-op if absent.
     */
    public static function clearAgentAutoLaunch(string $agentId): void
    {
        if ($agentId === '') return;
        $map = self::getAgentAutoLaunchMap();
        unset($map[$agentId]);
        AtomicWriteService::writeJson(self::getAgentAutoLaunchFilePath(), $map);
    }

    /**
     * One-time migration (R-C1): collapse per-(path,agent) auto-launch flags into
     * the agent-level map. For each agent, if ANY workspace had auto-launch ON, the
     * agent-level flag becomes ON (freshIfNoResume = OR of the contributing rows).
     * Idempotent: a marker on the HOME state dir guards against re-running, and the
     * function never downgrades an agent that is already enabled agent-level.
     *
     * @return bool true if the migration ran this call (false = already done / no-op marker)
     */
    public static function migrateAutoLaunchToAgentLevel(): bool
    {
        $marker = self::getUserStatePath() . "/.autolaunch_agent_migration_done";
        if (file_exists($marker)) return false;

        try {
            $workspaces = self::getWorkspaces();
            $sessions   = $workspaces['sessions'] ?? [];

            // Aggregate per-(path,agent) flags up to the agent level.
            $agg = self::getAgentAutoLaunchMap();
            foreach ($sessions as $session) {
                $path    = $session['path']    ?? '';
                $agentId = $session['agentId'] ?? '';
                if ($path === '' || $agentId === '') continue;
                $legacyFile = self::getAutoLaunchFilePath($path, $agentId);
                // Missing legacy files meant "no choice made", which now
                // inherits the default-on policy. A present false file was an
                // explicit user opt-out and must remain false after migration.
                if (!file_exists($legacyFile)) continue;
                $ws = self::getAutoLaunch($path, $agentId);
                if (!array_key_exists($agentId, $agg)) {
                    $agg[$agentId] = ['autoLaunch' => false, 'freshIfNoResume' => false];
                }
                if (empty($ws['autoLaunch'])) continue;
                $cur = $agg[$agentId] ?? ['autoLaunch' => false, 'freshIfNoResume' => false];
                $agg[$agentId] = [
                    'autoLaunch'      => true,
                    'freshIfNoResume' => !empty($cur['freshIfNoResume']) || !empty($ws['freshIfNoResume']),
                ];
            }

            if (!empty($agg)) {
                AtomicWriteService::writeJson(self::getAgentAutoLaunchFilePath(), $agg);
            }
        } catch (\Throwable $e) {
            LogService::log("autolaunch agent-level migration failed: " . $e->getMessage(), LogService::LOG_WARN, "ConfigService");
            // Do NOT write the marker on failure — retry next boot.
            return false;
        }

        @touch($marker);
        LogService::log("autolaunch migrated to agent-level map.", LogService::LOG_INFO, "ConfigService");
        return true;
    }
}
