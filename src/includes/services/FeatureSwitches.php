<?php
/**
 * <module_context>
 *     <name>FeatureSwitches</name>
 *     <description>The one list of the non-core features and the one question "is this feature on?"
 *     (docs/specs/FEATURE_SWITCHES.md, #1010). Each feature has a server-wide switch on the Settings page. The switch
 *     is a plain 0/1 key of the plugin config. A key that is absent has the default of this list, so a server that was
 *     installed before the switch existed keeps its behaviour (a feature that was on stays on).
 *     This class also holds what an OFF switch stops: the AJAX actions and the agent tools of the feature. The
 *     dispatcher (AICliAjax.php) and AdminMcpTools ask refusalForAction() and toolRefusal(). Background work asks
 *     enabled().</description>
 *     <dependencies>ConfigService (optional: a failed read counts as the default).</dependencies>
 *     <constraints>Only a person changes a switch, on the Settings page: no key of this list is on
 *     AdminService::SETTINGS_ALLOWLIST. Each key is recorded in the Activity tray (ProtectionChangeRecorder::KEYS reads
 *     labels()). A feature with `new` => false had its switch before #1010 and keeps its own gate in its own code;
 *     this class lists it so the inventory is complete and the guard test covers it.</constraints>
 * </module_context>
 */

namespace AICliAgents\Services;

final class FeatureSwitches {

    /**
     * Every non-core feature that has a switch in the plugin config.
     *
     * key: the config key. default: '1' (on today) or '0' (off today). label: the words of the tray record.
     * title: the label of the row on the Settings page. card / cardTitle: the card of the Configuration tab that
     * holds the row. file / row: the source file and the text that the row must contain (the guard test reads them).
     * new: true when #1010 added the key. actions / prefixes / except: the AJAX actions that an OFF switch refuses.
     * tools: the agent tools that an OFF switch hides and refuses. desc: the agent-readable description of the key.
     *
     * @var array<string,array<string,mixed>>
     */
    public const FEATURES = [
        // ---- Agent Relay ----------------------------------------------------------------------------------
        'relay' => ['key' => 'relay_enabled', 'default' => '1', 'new' => true,
            'label' => 'Agent Relay', 'title' => 'Let workspaces use the Relay',
            'card' => 'relay-feature', 'cardTitle' => 'Agent Relay', 'help' => 'relay-enabled',
            'file' => 'includes/ui/ManagerConfigTab.php', 'row' => 'name="relay_enabled"',
            'prefixes' => ['relay_', 'pane_input_'],
            'except' => ['relay_get_status', 'relay_get_settings'],
            'tools' => [],
            'desc' => 'The Agent Relay: messages and requests between workspaces. 1 is on (default), 0 is off. Off stops the Relay tools, the Relay notices, the Relay screen and its background work. Nothing is deleted. Changes only on the Settings page, Agent Relay — an agent cannot change it.'],
        // ---- Config Hub -----------------------------------------------------------------------------------
        'confighub' => ['key' => 'hub_enabled', 'default' => '1', 'new' => true,
            'label' => 'Config Hub', 'title' => 'Share servers, rules and skills with agents',
            'card' => 'confighub', 'cardTitle' => 'Config Hub', 'help' => 'hub-enabled',
            'file' => 'includes/ui/ManagerConfigTab.php', 'row' => 'name="hub_enabled"',
            'prefixes' => ['hub_'],
            'except' => ['hub_get_state', 'hub_git_status', 'hub_git_log', 'hub_git_diff', 'hub_git_init', 'hub_git_commit', 'hub_git_restore',
                'hub_git_restore_settings', 'hub_git_set_remote', 'hub_git_push'],
            'tools' => [],
            'desc' => 'The Config Hub: your own MCP servers, instructions, skills and commands that the plugin writes into each agent. 1 is on (default), 0 is off. Off stops the Hub from writing your content into agents. The system entries (the Relay and plugin management servers, the guard hooks) stay under their own switches. Changes only on the Settings page, Config Hub — an agent cannot change it.'],
        'hub_git' => ['key' => 'hub_git_enabled', 'default' => '0', 'new' => false,
            'label' => 'Config Hub backup in git', 'title' => 'Enable config backup',
            'card' => 'hub-git', 'cardTitle' => 'Config Hub (tab)', 'help' => '',
            'file' => 'includes/ui/ManagerHubTab.php', 'row' => 'hub-git-enable-btn',
            'actions' => [], 'tools' => [], 'desc' => ''],
        // ---- Agent tools ----------------------------------------------------------------------------------
        'admin_tools' => ['key' => 'admin_tools_enabled', 'default' => '0', 'new' => false,
            'label' => 'Plugin management tools for agents', 'title' => 'Let agents manage the plugin',
            'card' => 'protections', 'cardTitle' => 'Protections', 'help' => 'admin-tools',
            'file' => 'includes/ui/ManagerConfigTab.php', 'row' => 'name="admin_tools_enabled"',
            'actions' => [], 'tools' => [], 'desc' => ''],
        // docs/specs/SECRET_REQUEST.md (#1284). The server default of the secret request. The tool refuses with its own sentence (SecretRequestService::refusalText), so the tool is not listed here; a workspace has its own override (secretRequest).
        'secret_request' => ['key' => 'secret_request_enabled', 'default' => '1', 'new' => true,
            'label' => 'Agents asking for secrets', 'title' => 'Agents may ask for secrets',
            'card' => 'protections', 'cardTitle' => 'Protections', 'help' => 'secret-request-enabled',
            'file' => 'includes/ui/ManagerConfigTab.php', 'row' => 'name="secret_request_enabled"',
            'actions' => [], 'tools' => [],
            'desc' => 'Whether an agent may ask the person for a token or password with aicli_request_secret. 1 is on (default), 0 is off. Off: the agent gets the answer "This workspace may not ask for secrets." A workspace can have its own value. Changes only on the Settings page, Protections — an agent cannot change it.'],
        'spawn' => ['key' => 'spawn_enabled', 'default' => '0', 'new' => false,
            'label' => 'Sub-agent workspaces', 'title' => 'Let agents start sub-agent workspaces',
            'card' => 'subagents', 'cardTitle' => 'Sub-agent workspaces', 'help' => 'spawn-enabled',
            'file' => 'includes/ui/ManagerConfigTab.php', 'row' => 'name="spawn_enabled"',
            'actions' => [], 'tools' => [], 'desc' => ''],
        'run' => ['key' => 'run_enabled', 'default' => '0', 'new' => false,
            'label' => 'Script runs', 'title' => 'Let scripts start agent runs',
            'card' => 'script-runs', 'cardTitle' => 'Script runs', 'help' => '',
            'file' => 'includes/ui/ManagerRunScriptsCard.php', 'row' => 'run_enabled',
            'actions' => [], 'tools' => [], 'desc' => ''],
        'shfs_guard' => ['key' => 'shfs_guard', 'default' => '1', 'new' => false,
            'label' => 'Share guard', 'title' => 'Guard the share filesystem (recommended)',
            'card' => 'protections', 'cardTitle' => 'Protections', 'help' => 'shfs-guard',
            'file' => 'includes/ui/ManagerConfigTab.php', 'row' => 'name="shfs_guard"',
            'actions' => [], 'tools' => [], 'desc' => ''],
        // ---- Notebook -------------------------------------------------------------------------------------
        'notebook' => ['key' => 'notebook_enabled', 'default' => '1', 'new' => false,
            'label' => 'Notebook', 'title' => 'Notebook',
            'card' => 'notebook', 'cardTitle' => 'Notebook', 'help' => 'notebook-enabled',
            'file' => 'includes/ui/ManagerConfigTab.php', 'row' => 'name="notebook_enabled"',
            'actions' => [], 'tools' => [], 'desc' => ''],
        'wiki' => ['key' => 'wiki_page_enabled', 'default' => '0', 'new' => false,
            'label' => 'Wiki page', 'title' => 'Show the Wiki page',
            'card' => 'notebook', 'cardTitle' => 'Notebook', 'help' => 'wiki-page',
            'file' => 'includes/ui/ManagerConfigTab.php', 'row' => 'name="wiki_page_enabled"',
            'actions' => [], 'tools' => [], 'desc' => ''],
        // ---- Voice ----------------------------------------------------------------------------------------
        'voice' => ['key' => 'voice_enabled', 'default' => '0', 'new' => false,
            'label' => 'Voice', 'title' => 'Agents may speak',
            'card' => 'voice', 'cardTitle' => 'Agent voice', 'help' => 'voice-toggle',
            'file' => 'includes/ui/ManagerConfigTab.php', 'row' => 'aicli-voice-toggle',
            'actions' => [], 'tools' => [], 'desc' => ''],
        'dictation' => ['key' => 'dictation_enabled', 'default' => '1', 'new' => true,
            'label' => 'Dictation', 'title' => 'Speak to type into a workspace',
            'card' => 'dictation', 'cardTitle' => 'Dictation', 'help' => 'dictation-enabled',
            'file' => 'includes/ui/ManagerConfigTab.php', 'row' => 'name="dictation_enabled"',
            'actions' => ['voice_transcribe', 'voice_dictate', 'voice_stt_health', 'voice_live_result'],
            'tools' => [],
            'desc' => 'Dictation: speaking into a workspace from the microphone icon. 1 is on (default), 0 is off. Off hides the microphone and refuses the transcription actions. Changes only on the Settings page, Dictation — an agent cannot change it.'],
        'voicemail' => ['key' => 'voicemail_enabled', 'default' => '1', 'new' => true,
            'label' => 'Voice mail', 'title' => 'Keep spoken messages as voice mail',
            'card' => 'voice', 'cardTitle' => 'Agent voice', 'help' => 'voicemail-enabled',
            'file' => 'includes/ui/ManagerConfigTab.php', 'row' => 'name="voicemail_enabled"',
            'actions' => ['voicemail_list', 'voicemail_mark_heard', 'voicemail_replay', 'voicemail_set_mode', 'voicemail_delete',
                'voicemail_delete_all', 'voicemail_set_spoken_name'],
            'tools' => ['aicli_list_voicemail', 'aicli_mark_voicemail_heard'],
            'desc' => 'Voice mail: the plugin keeps each spoken message so a person can hear it later. 1 is on (default), 0 is off. Off keeps no new message and refuses the voice mail tools. Kept messages are not deleted. Changes only on the Settings page, Agent voice — an agent cannot change it.'],
        // ---- Automatic continue ---------------------------------------------------------------------------
        'patterns' => ['key' => 'autocontinue_patterns_enabled', 'default' => '1', 'new' => true,
            'label' => 'Own continue patterns', 'title' => 'Use my own continue patterns',
            'card' => 'continue', 'cardTitle' => 'Automatic continue', 'help' => 'autocontinue-patterns-enabled',
            'file' => 'includes/ui/ManagerConfigTab.php', 'row' => 'name="autocontinue_patterns_enabled"',
            'actions' => ['get_autocontinue_patterns', 'save_autocontinue_pattern', 'set_autocontinue_pattern_enabled',
                'delete_autocontinue_pattern', 'test_autocontinue_pattern', 'build_autocontinue_report'],
            'tools' => ['aicli_propose_autocontinue_pattern'],
            'desc' => 'Your own continue patterns (the extra screen texts that start an automatic continue or a quota wait). 1 is on (default), 0 is off. Off ignores your patterns and keeps only the built-in ones. The patterns are not deleted. Changes only on the Settings page, Automatic continue — an agent cannot change it.'],
        'scheduled' => ['key' => 'scheduled_continue_enabled', 'default' => '1', 'new' => true,
            'label' => 'Scheduled wake-ups', 'title' => 'Allow scheduled wake-ups',
            'card' => 'continue', 'cardTitle' => 'Automatic continue', 'help' => 'scheduled-continue-enabled',
            'file' => 'includes/ui/ManagerConfigTab.php', 'row' => 'name="scheduled_continue_enabled"',
            'actions' => ['set_scheduled_continue', 'clear_scheduled_continue'],
            'tools' => ['aicli_set_scheduled_continue', 'aicli_clear_scheduled_continue', 'aicli_list_scheduled_continues',
                'aicli_schedule_wakeup', 'aicli_clear_wakeup', 'aicli_list_wakeups'],
            'desc' => 'Scheduled wake-ups: at a set time the plugin tells the agent of a workspace to continue. 1 is on (default), 0 is off. Off sends no wake-up and refuses the tools. Saved wake-ups are kept. Changes only on the Settings page, Automatic continue — an agent cannot change it.'],
        'quota' => ['key' => 'quota_detection_enabled', 'default' => '1', 'new' => true,
            'label' => 'Usage limit detection', 'title' => 'Watch for usage limit messages',
            'card' => 'continue', 'cardTitle' => 'Automatic continue', 'help' => 'quota-detection-enabled',
            'file' => 'includes/ui/ManagerConfigTab.php', 'row' => 'name="quota_detection_enabled"',
            'actions' => [], 'tools' => [],
            'desc' => 'Usage limit detection: the plugin reads each running terminal for a message that says the usage limit is reached, and plans a Continue at the reset time. 1 is on (default), 0 is off. Off stops the reading. Changes only on the Settings page, Automatic continue — an agent cannot change it.'],
        // ---- Workspace tools ------------------------------------------------------------------------------
        'sshlinks' => ['key' => 'ssh_links_enabled', 'default' => '1', 'new' => true,
            'label' => 'Ssh launch links', 'title' => 'Allow ssh launch links',
            'card' => 'ssh', 'cardTitle' => 'SSH keys', 'help' => 'ssh-links-enabled',
            'file' => 'includes/ui/ManagerConfigTab.php', 'row' => 'name="ssh_links_enabled"',
            'actions' => ['add_key', 'remove_key', 'list_keys', 'check_ssh_enabled'],
            'tools' => [],
            'desc' => 'Ssh launch links: connect to a workspace terminal from your own computer with an ssh key. 1 is on (default), 0 is off. Off hides the link and refuses the key actions. Saved keys are not removed. Changes only on the Settings page, SSH keys — an agent cannot change it.'],
        'editor' => ['key' => 'file_editor_enabled', 'default' => '1', 'new' => true,
            'label' => 'File editor', 'title' => 'Open and edit files',
            'card' => 'workspace-tools', 'cardTitle' => 'Workspace tools', 'help' => 'file-editor-enabled',
            'file' => 'includes/ui/ManagerConfigTab.php', 'row' => 'name="file_editor_enabled"',
            'actions' => ['read_file'],
            'tools' => [],
            'desc' => 'The file editor: open a file from a terminal link or the workspace file list and edit it. 1 is on (default), 0 is off. Changes only on the Settings page, Workspace tools — an agent cannot change it.'],
        'upload' => ['key' => 'upload_enabled', 'default' => '1', 'new' => true,
            'label' => 'Upload', 'title' => 'Upload files and paste images',
            'card' => 'workspace-tools', 'cardTitle' => 'Workspace tools', 'help' => 'upload-enabled',
            'file' => 'includes/ui/ManagerConfigTab.php', 'row' => 'name="upload_enabled"',
            'actions' => ['save_file_chunk', 'save_pasted_image', 'get_upload_limits'],
            'tools' => [],
            'desc' => 'Upload: send a file or paste an image into a workspace. 1 is on (default), 0 is off. Changes only on the Settings page, Workspace tools — an agent cannot change it.'],
        // WEB_CHAT_VIEW.md (John, 18 Dec 2026): the chat view has its own switch, off by default, so a release can ship without it.
        'webchat' => ['key' => 'webchat_enabled', 'default' => '0', 'new' => true,
            'label' => 'Chat view', 'title' => 'Chat view',
            'card' => 'workspace-tools', 'cardTitle' => 'Workspace tools', 'help' => 'webchat-enabled',
            'file' => 'includes/ui/ManagerConfigTab.php', 'row' => 'name="webchat_enabled"',
            'actions' => [], 'prefixes' => ['chat_'], 'except' => [],
            'tools' => [],
            'desc' => 'Chat view: open a workspace as a chat page that works on a phone. 1 is on, 0 is off (default). Off hides Open chat, refuses the chat actions and types no queued chat message. Changes only on the Settings page, Workspace tools — an agent cannot change it.'],
        // WEB_CHAT_CALM_LAYOUT.md (John, 22 Dec 2026): a display preference, not a protection. The phone keeps its own choice in the browser; this is the server default.
        'phonefs' => ['key' => 'phone_full_screen', 'default' => '1', 'new' => true,
            'label' => 'Full screen on a phone', 'title' => 'Open workspaces in full screen on a phone',
            'card' => 'workspace-tools', 'cardTitle' => 'Workspace tools', 'help' => 'phone-full-screen',
            'file' => 'includes/ui/ManagerConfigTab.php', 'row' => 'name="phone_full_screen"',
            'actions' => [], 'tools' => [],
            'desc' => 'Open workspaces in full screen on a phone: a phone opens Chat and Terminal over the Unraid menus. 1 is on (default), 0 is off. The arrows in the top line change it for one phone. Only shows when the chat view is on. Changes only on the Settings page, Workspace tools — an agent cannot change it.'],
        'favourites' => ['key' => 'favourites_enabled', 'default' => '1', 'new' => true,
            'label' => 'Favourites', 'title' => 'Keep favourite workspaces',
            'card' => 'workspace-tools', 'cardTitle' => 'Workspace tools', 'help' => 'favourites-enabled',
            'file' => 'includes/ui/ManagerConfigTab.php', 'row' => 'name="favourites_enabled"',
            'actions' => ['list_favourites', 'add_favourite', 'update_favourite', 'remove_favourite', 'touch_favourite'],
            'tools' => ['aicli_list_favourites', 'aicli_add_favourite', 'aicli_remove_favourite'],
            'desc' => 'Favourites: saved workspace setups that start with one click. 1 is on (default), 0 is off. Saved favourites are kept. Changes only on the Settings page, Workspace tools — an agent cannot change it.'],
        'bundle' => ['key' => 'workspace_bundle_enabled', 'default' => '1', 'new' => true,
            'label' => 'Workspace export and import', 'title' => 'Export and import workspaces',
            'card' => 'workspace-tools', 'cardTitle' => 'Workspace tools', 'help' => 'workspace-bundle-enabled',
            'file' => 'includes/ui/ManagerConfigTab.php', 'row' => 'name="workspace_bundle_enabled"',
            'actions' => ['workspace_export', 'workspace_import', 'workspace_export_download'],
            'tools' => [],
            'desc' => 'Workspace export and import: move a workspace setup to another server as a file. 1 is on (default), 0 is off. Changes only on the Settings page, Workspace tools — an agent cannot change it.'],
        // ---- Backups and clean-up -------------------------------------------------------------------------
        'backup' => ['key' => 'backup_enabled', 'default' => '1', 'new' => true,
            'label' => 'Home backup', 'title' => 'Back up homes',
            'card' => 'backups', 'cardTitle' => 'Backups and clean-up', 'help' => 'backup-enabled',
            'file' => 'includes/ui/ManagerConfigTab.php', 'row' => 'name="backup_enabled"',
            'actions' => ['backup_home', 'backup_status', 'backup_validate_target', 'get_home_backup_settings', 'set_home_backup_setting',
                'list_backups', 'restore_home', 'delete_backup_snapshot', 'restore_status'],
            'tools' => ['aicli_backup_home', 'aicli_restore_home', 'aicli_list_backups'],
            'desc' => 'Home backup: copies of a home on a target that you chose, by hand or on a schedule. 1 is on (default), 0 is off. Off stops the scheduled backups and refuses new backups and restores. Saved snapshots are kept. Changes only on the Settings page, Backups and clean-up — an agent cannot change it.'],
        'bootcleanup' => ['key' => 'boot_cleanup_enabled', 'default' => '1', 'new' => true,
            'label' => 'Boot disk clean-up', 'title' => 'Clean up the boot disk',
            'card' => 'backups', 'cardTitle' => 'Backups and clean-up', 'help' => 'boot-cleanup-enabled',
            'file' => 'includes/ui/ManagerConfigTab.php', 'row' => 'name="boot_cleanup_enabled"',
            'actions' => ['get_boot_space', 'measure_boot_space', 'remove_leftover', 'clean_agent_tmp', 'boot_archive_plan', 'boot_archive_start',
                'boot_restore_list', 'boot_restore_plan', 'boot_restore_result', 'boot_restore_start', 'history_measure', 'history_move', 'history_bring_back'],
            'tools' => ['aicli_get_boot_space', 'aicli_archive_boot_data', 'aicli_remove_boot_data'],
            'desc' => 'Boot disk clean-up: measure the boot disk, then archive or remove old agent data. 1 is on (default), 0 is off. Off hides the Boot disk space card and refuses the actions and tools. Changes only on the Settings page, Backups and clean-up — an agent cannot change it.'],
        // ---- Checks and guide -----------------------------------------------------------------------------
        'health' => ['key' => 'health_checks_enabled', 'default' => '1', 'new' => true,
            'label' => 'Health checks', 'title' => 'Run health checks',
            'card' => 'checks', 'cardTitle' => 'Checks and guide', 'help' => 'health-checks-enabled',
            'file' => 'includes/ui/ManagerConfigTab.php', 'row' => 'name="health_checks_enabled"',
            'actions' => ['health_status'],
            'tools' => [],
            'desc' => 'Health checks: the scheduled check of the plugin and its notices. 1 is on (default), 0 is off. Off removes the schedule and shows no health chip. Changes only on the Settings page, Checks and guide — an agent cannot change it.'],
        'versions' => ['key' => 'version_checks_enabled', 'default' => '1', 'new' => true,
            'label' => 'Agent version checks', 'title' => 'Allow agent version checks',
            'card' => 'checks', 'cardTitle' => 'Checks and guide', 'help' => 'version-checks-enabled',
            'file' => 'includes/ui/ManagerConfigTab.php', 'row' => 'name="version_checks_enabled"',
            'actions' => ['check_updates', 'check_versions'],
            'tools' => ['aicli_check_updates'],
            'desc' => 'Agent version checks: the plugin asks the registry for new agent versions, on a schedule and by hand. 1 is on (default), 0 is off. Off removes the schedule and refuses the checks. Changes only on the Settings page, Checks and guide — an agent cannot change it.'],
        'welcome' => ['key' => 'welcome_guide_enabled', 'default' => '1', 'new' => true,
            'label' => 'Welcome guide', 'title' => 'Show the welcome guide',
            'card' => 'checks', 'cardTitle' => 'Checks and guide', 'help' => 'welcome-guide-enabled',
            'file' => 'includes/ui/ManagerConfigTab.php', 'row' => 'name="welcome_guide_enabled"',
            'actions' => [], 'tools' => [],
            'desc' => 'The welcome guide that a new person sees on the first visit. 1 is on (default), 0 is off. Changes only on the Settings page, Checks and guide — an agent cannot change it.'],

        // ---- Features whose switch their own branch added before #1010 merged (new => false: the feature keeps its own gate) ----
        'move' => ['key' => 'move_enabled', 'default' => '1', 'new' => false,
            'label' => 'Moving workspaces to another server', 'title' => 'Allow moving workspaces to another server',
            'card' => 'move', 'cardTitle' => 'Move workspaces', 'help' => 'move-enabled',
            'file' => 'includes/ui/ManagerConfigTab.php', 'row' => 'name="move_enabled"',
            // Slice 5: the dialog's reads and the start. move_status and move_rollback stay open, so a move that runs can be watched and undone.
            'actions' => ['get_move_targets', 'move_precheck', 'move_start'], 'tools' => ['aicli_propose_workspace_move'], 'desc' => ''],
        'codex_remote' => ['key' => 'codex_remote_enabled', 'default' => '0', 'new' => false,
            'label' => 'ChatGPT Remote for Codex', 'title' => 'ChatGPT Remote for Codex',
            'card' => 'codex-remote', 'cardTitle' => 'ChatGPT Remote', 'help' => 'codex-remote-switch',
            'file' => 'includes/ui/ManagerConfigTab.php', 'row' => 'data-testid="codex-remote-enabled"',
            'actions' => [], 'tools' => [], 'desc' => ''],
        'notebook_drafts' => ['key' => 'notebook_draft_expiry_enabled', 'default' => '1', 'new' => false,
            'label' => 'Draft expiry in the Notebook', 'title' => 'Draft expiry',
            'card' => 'notebook', 'cardTitle' => 'Notebook', 'help' => 'notebook-draft-expiry-enabled',
            'file' => 'includes/ui/ManagerConfigTab.php', 'row' => 'name="notebook_draft_expiry_enabled"',
            'actions' => [], 'tools' => [], 'desc' => ''],
        'notebook_searches' => ['key' => 'notebook_saved_searches_enabled', 'default' => '1', 'new' => false,
            'label' => 'Saved searches in the Notebook', 'title' => 'Saved searches',
            'card' => 'notebook', 'cardTitle' => 'Notebook', 'help' => 'notebook-saved-searches-enabled',
            'file' => 'includes/ui/ManagerConfigTab.php', 'row' => 'name="notebook_saved_searches_enabled"',
            'actions' => [], 'tools' => [], 'desc' => ''],
        'notebook_share' => ['key' => 'notebook_share_enabled', 'default' => '1', 'new' => false,
            'label' => 'Sharing Notebook pages between workspaces', 'title' => 'Share pages between workspaces',
            'card' => 'notebook', 'cardTitle' => 'Notebook', 'help' => 'notebook-share-enabled',
            'file' => 'includes/ui/ManagerConfigTab.php', 'row' => 'name="notebook_share_enabled"',
            'actions' => [], 'tools' => [], 'desc' => ''],
        'notebook_diff' => ['key' => 'notebook_history_diff_enabled', 'default' => '1', 'new' => false,
            'label' => 'Revision diff in the Notebook', 'title' => 'Compare two versions of a page',
            'card' => 'notebook', 'cardTitle' => 'Notebook', 'help' => 'notebook-history-diff-enabled',
            'file' => 'includes/ui/ManagerConfigTab.php', 'row' => 'name="notebook_history_diff_enabled"',
            'actions' => [], 'tools' => [], 'desc' => ''],
    ];

    /**
     * The switches that live in the Relay settings file, not in the plugin config. The Relay tab shows them.
     * key => the id of the control in includes/ui/ManagerRelayTab.php.
     */
    public const RELAY_FILE_SWITCHES = [
        'mcp_enabled'            => 'relay-mcp-enabled',
        'http_listener_enabled'  => 'relay-http-enabled',
        'peer_links_enabled'     => 'relay-peer-links-enabled',
        'notifications_mirrored' => 'relay-notifications-mirrored',
    ];

    /**
     * The core features. They have no switch, and the reason is part of the inventory (docs/specs/FEATURE_SWITCHES.md).
     * feature => reason.
     */
    public const CORE = [
        'Workspaces and terminals' => 'The plugin exists to run them.',
        'Agent install, upgrade and remove' => 'Without agents there is nothing to run.',
        'Storage and persistence' => 'A switch could lose a home.',
        'The Settings page and its search' => 'It holds every switch.',
        'Logs and diagnostics bundle' => 'They are needed to fix a fault.',
        'The Activity tray' => 'It carries the progress of upgrades and storage jobs, and the record of each protection change.',
        'The Store and agent upgrade (update all)' => 'Part of agent install and upgrade.',
        'Terminal display (colours, text size, copy and paste)' => 'Part of the terminal.',
        'Workspace start (conversation chooser)' => 'Part of workspace start.',
    ];

    /** Switches that belong to a branch that is not merged yet. Each branch adds its own switch. None is open now: the move, ChatGPT Remote and Notebook extras rows are in FEATURES. */
    public const OWNED_BY_BRANCH = [];

    /** @return list<string> every config key of the list */
    public static function keys(): array {
        return array_values(array_map(static fn(array $f): string => (string)$f['key'], self::FEATURES));
    }

    /** @return array<string,string> key => default, for the keys that #1010 added (ConfigService adds them to its defaults) */
    public static function newDefaults(): array {
        $out = [];
        foreach (self::FEATURES as $f) {
            if (!empty($f['new'])) $out[(string)$f['key']] = (string)$f['default'];
        }
        return $out;
    }

    /** @return array<string,string> key => the words of the tray record (ProtectionChangeRecorder::KEYS) */
    public static function labels(): array {
        $out = [];
        foreach (self::FEATURES as $f) $out[(string)$f['key']] = (string)$f['label'];
        return $out;
    }

    /** @return array<string,array{group:string,description:string}> the agent-readable description of each new key (AdminService) */
    public static function settingDescriptions(): array {
        $out = [];
        foreach (self::FEATURES as $f) {
            if (!empty($f['new']) && (string)($f['desc'] ?? '') !== '') $out[(string)$f['key']] = ['group' => 'features', 'description' => (string)$f['desc']];
        }
        return $out;
    }

    /**
     * Normalise the posted value of a feature key. A bad value becomes the default of the feature.
     * @param mixed $value
     */
    public static function normalise(string $key, $value): string {
        $default = '1';
        foreach (self::FEATURES as $f) {
            if ((string)$f['key'] === $key) { $default = (string)$f['default']; break; }
        }
        $v = is_scalar($value) ? (string)$value : '';
        if ($v === '0' || $v === '1') return $v;
        return $default;
    }

    /**
     * Is the feature on? $config is the plugin config when the caller has it already. A failed read counts as the
     * default of the feature. An unknown feature id counts as on (nothing to stop).
     * @param array<string,mixed>|null $config
     */
    public static function enabled(string $id, ?array $config = null): bool {
        $f = self::FEATURES[$id] ?? null;
        if ($f === null) return true;
        if ($config === null) {
            try {
                $config = ConfigService::getConfig();
            } catch (\Throwable $e) {
                $config = [];
            }
        }
        $v = (string)($config[(string)$f['key']] ?? $f['default']);
        // A feature that is on today stays on unless the value is exactly 0. A feature that is off today needs exactly 1.
        return (string)$f['default'] === '1' ? $v !== '0' : $v === '1';
    }

    /** The plain sentence that an OFF switch returns to a person, an agent or a script. */
    public static function refusal(string $id): string {
        $f = self::FEATURES[$id] ?? null;
        if ($f === null) return 'This feature is turned off.';
        return $f['label'] . ' is turned off. A person turns it on in Settings, ' . $f['cardTitle'] . '.';
    }

    /** The feature id that an AJAX action belongs to, or null. */
    public static function featureForAction(string $action): ?string {
        foreach (self::FEATURES as $id => $f) {
            if (in_array($action, $f['except'] ?? [], true)) continue;
            if (in_array($action, $f['actions'] ?? [], true)) return $id;
            foreach ($f['prefixes'] ?? [] as $p) {
                if (strncmp($action, $p, strlen($p)) === 0) return $id;
            }
        }
        return null;
    }

    /**
     * The sentence that refuses an AJAX action because its feature is off, or null when the action may go on.
     * The action save_file serves both the upload and the file editor: it is refused only when both are off.
     * @param array<string,mixed>|null $config
     */
    public static function refusalForAction(string $action, ?array $config = null): ?string {
        if ($action === 'save_file') {
            return (!self::enabled('upload', $config) && !self::enabled('editor', $config)) ? self::refusal('upload') : null;
        }
        $id = self::featureForAction($action);
        if ($id === null || self::enabled($id, $config)) return null;
        return self::refusal($id);
    }

    /** The feature id that an agent tool belongs to, or null. */
    public static function featureForTool(string $tool): ?string {
        foreach (self::FEATURES as $id => $f) {
            if (in_array($tool, $f['tools'] ?? [], true)) return $id;
        }
        return null;
    }

    /** The sentence that refuses an agent tool because its feature is off, or null. */
    public static function toolRefusal(string $tool, ?array $config = null): ?string {
        $id = self::featureForTool($tool);
        if ($id === null || self::enabled($id, $config)) return null;
        return self::refusal($id);
    }

    /**
     * The values of the switches for the web page (the settings object that the React page reads).
     * @param array<string,mixed> $config
     * @return array<string,string> key => '1' or '0'
     */
    public static function states(array $config): array {
        $out = [];
        foreach (self::FEATURES as $id => $f) $out[(string)$f['key']] = self::enabled($id, $config) ? '1' : '0';
        return $out;
    }
}
