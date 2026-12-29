<?php
/**
 * <module_context>
 *     <name>GuardPolicy</name>
 *     <description>The resolver for workspace protections and allowances (docs/specs/SHFS_RECURSIVE_READ_GUARD.md R18 and docs/specs/WEB_CHAT_VIEW.md, Forgejo #972 and #1329). Each choice has a server default and a workspace override. A missing override uses the server default. The `shfs_guard` master switch controls only the share protections. The workspace chat permission setting applies at once.</description>
 *     <dependencies>ConfigService (getConfig), SpawnService (hasParent), ShfsView (the config test seam)</dependencies>
 *     <constraints>Pure but for the config read. An unknown protection name or value is ignored (never "on" by accident). The legacy record field `guardExempt: true` without `protections` reads as shell off and hooks off. A person can change every protection. An agent save changes only named choices and only when each effective value stays the same or gets stricter. The credentials tool can set credentials to on.</constraints>
 * </module_context>
 */

namespace AICliAgents\Services;

class GuardPolicy
{
    /** The protection names, in the order of the UI. */
    public const SHARE_NAMES = ['shell', 'hooks', 'view', 'viewSsh', 'viewDocker', 'viewCaps', 'viewPidns', 'viewParentCheckout'];
    public const SECRET_NAMES = ['secretMcp', 'secretSnapshot', 'secretSweep', 'credentials', 'helperSecrets'];
    /** GitHub #46: `gitIndex` is an ALLOWANCE (on lets git ls-files and git grep through the guard), not a protection. It follows the same rules: a server default, an override for each workspace, only a person loosens it. It is not a share protection, so the master switch does not change it. */
    public const NAMES = ['shell', 'hooks', 'view', 'viewSsh', 'viewDocker', 'viewCaps', 'viewPidns', 'viewParentCheckout', 'gitIndex', 'secretMcp', 'secretSnapshot', 'secretSweep', 'credentials', 'helperSecrets', 'permissionAnswers',
        // WEB_CHAT_VIEW.md, "Wave 2 settings" (W2-1): what a person may do from the chat page. None is a share protection.
        'chatStop', 'chatStopConfirm', 'chatModel', 'chatCommandConfirm', 'chatClaudeEvents',
        // WEB_CHAT_PICTURES.md: what a person sees of pictures in the chat. Each is an allowance (On shows more), default On.
        'chatPictures', 'chatPictureFiles', 'chatAgentPictures', 'chatActivityOutput', 'chatActivityThoughts',
        // WEB_CHAT_QUESTIONS.md and WEB_CHAT_ADD_MENU.md: answers to questions and files from the chat. Each is an allowance, default On.
        'chatQuestions', 'chatFiles'];
    /** GitHub #46: the names whose On LOOSENS the guard (an allowance). Their stricter value is Off, so a value from a store that a workspace can edit may only switch them Off. */
    public const ALLOWANCE_NAMES = ['gitIndex', 'permissionAnswers', 'chatStop', 'chatModel', 'chatClaudeEvents', 'chatPictures', 'chatPictureFiles', 'chatAgentPictures',
        'chatActivityOutput', 'chatActivityThoughts', 'chatQuestions', 'chatFiles'];
    /** The allowances whose server value must be exactly '1' to be On: a malformed value reads as Off, never as On. */
    private const STRICT_ALLOWANCES = ['permissionAnswers', 'chatStop', 'chatModel', 'chatClaudeEvents', 'chatPictures', 'chatPictureFiles', 'chatAgentPictures',
        'chatActivityOutput', 'chatActivityThoughts', 'chatQuestions', 'chatFiles'];

    /** The value that makes a name stricter: On for a protection, Off for an allowance. */
    public static function stricterValue(string $name): string
    {
        return in_array($name, self::ALLOWANCE_NAMES, true) ? 'off' : 'on';
    }

    /**
     * A settings restore: the value to use for a protection key that the backup does NOT hold. It is the shipped default, unless
     * that default is looser than the value now (a restore never loosens a protection that the backup does not mention). Covers
     * every server key of the guard (flags, allowances, confirms) and the chat command level. Any other key gets the default.
     */
    public static function restoreFallback(string $configKey, string $current, string $default): string
    {
        if ($configKey === ChatCommandPolicy::CONFIG_KEY) {
            if (!in_array($current, ChatCommandPolicy::LEVELS, true)) return $default;
            return ChatCommandPolicy::stricter($current, $default) === $current ? $current : $default;
        }
        if ($configKey === ChatSecretPolicy::CONFIG_KEY) return ChatSecretPolicy::stricter($current, $default);
        // WEB_CHAT_SEND_WHILE_WORKING.md: Wait until the agent is ready is the stricter value. A restore keeps it when the default is Send at once.
        if ($configKey === 'chat_send_mode' || $configKey === 'relay_send_mode') return ($current === 'wait' && $default === 'now') ? 'wait' : $default;
        // RELAY_NOTICE_TO_ALL.md: Off is the stricter value.
        if ($configKey === 'relay_notify_all') return ($current === '0' && $default === '1') ? '0' : $default;
        // RELAY_MESSAGE_TEXT.md: Only a notice is the stricter value.
        if ($configKey === 'relay_message_text') return ($current === 'notice' && $default === 'text') ? 'notice' : $default;
        $name = array_search($configKey, self::SERVER_KEYS, true);
        if (!is_string($name)) return $default;
        $strictIsOn = self::stricterValue($name) === 'on';
        $currentOn = $current === '1';
        $defaultOn = $default === '1';
        $currentStricter = $strictIsOn ? $currentOn : !$currentOn;
        $defaultStricter = $strictIsOn ? $defaultOn : !$defaultOn;
        // Keep the current value only when it is strictly stricter than the default.
        return ($currentStricter && !$defaultStricter) ? $current : $default;
    }

    /**
     * The names whose effective values move from stricter to looser.
     * Allowances use Off as the stricter value; other protections use On.
     * @param array<string,bool> $before
     * @param array<string,bool> $after
     * @return list<string>
     */
    public static function loosenedKeys(array $before, array $after): array
    {
        $loosened = [];
        foreach (self::NAMES as $name) {
            $strictOn = self::stricterValue($name) === 'on';
            $wasStrict = (bool)($before[$name] ?? false) === $strictOn;
            $isStrict = (bool)($after[$name] ?? false) === $strictOn;
            if ($wasStrict && !$isStrict) $loosened[] = $name;
        }
        return $loosened;
    }

    /** Protection name => the server key. `view` has two keys: see serverKey(). */
    public const SERVER_KEYS = [
        'shell'      => 'guard_shell',
        'hooks'      => 'guard_hooks',
        'viewSsh'    => 'guard_view_ssh',
        'viewDocker' => 'guard_view_docker',
        'viewCaps'   => 'guard_view_caps',
        'viewPidns'  => 'guard_view_pidns',
        'viewParentCheckout' => 'guard_view_parent_checkout',
        'gitIndex'   => 'guard_allow_git_index',
        'secretMcp' => 'secret_mcp_only',
        'secretSnapshot' => 'secret_snapshot_redaction',
        'secretSweep' => 'secret_live_sweep',
        'credentials' => 'guard_hide_credentials_helpers',
        'helperSecrets' => 'guard_helper_secrets',
        'permissionAnswers' => 'chat_permission_answers',
        'chatStop' => 'chat_allow_stop',
        'chatStopConfirm' => 'chat_confirm_stop',
        'chatModel' => 'chat_allow_model',
        'chatCommandConfirm' => 'chat_confirm_commands',
        'chatClaudeEvents' => 'chat_claude_events',
        'chatPictures' => 'chat_pictures',
        'chatPictureFiles' => 'chat_picture_files',
        'chatAgentPictures' => 'chat_agent_pictures',
        'chatActivityOutput' => 'chat_activity_output',
        'chatActivityThoughts' => 'chat_activity_thoughts',
        'chatQuestions' => 'chat_question_answers',
        'chatFiles' => 'chat_allow_files',
    ];
    public const KEY_VIEW_HELPERS = 'guard_view_helpers';
    public const KEY_VIEW_PARENTS = 'guard_view_parents';

    /** Server key => default ('1' on, '0' off) for share and secret protections. */
    public const DEFAULTS = [
        'guard_shell'          => '1',
        'guard_hooks'          => '1',
        'guard_view_helpers'   => '1',
        'guard_view_parents'   => '0',
        'guard_view_ssh'       => '1',
        'guard_view_docker'    => '1',
        'guard_view_caps'      => '1',
        'guard_view_pidns'     => '1',
        'guard_view_parent_checkout'    => '1',
        'guard_allow_git_index'         => '1',
        'secret_mcp_only' => '1',
        'secret_snapshot_redaction' => '1',
        'secret_live_sweep' => '1',
        'guard_hide_credentials_helpers' => '1',
        'guard_helper_secrets' => '1',
        // WEB_CHAT_CLAUDE_QUESTIONS.md (#1559): an allowance with the default On (John, 28 Dec 2026). A bad value still counts as Off.
        'chat_permission_answers' => '1',
        // WEB_CHAT_VIEW.md, "Wave 2 settings" (John, 19 Dec 2026: "On, with confirms").
        'chat_allow_stop'       => '1',
        'chat_confirm_stop'     => '1',
        'chat_allow_model'      => '1',
        'chat_confirm_commands' => '1',
        'chat_claude_events'    => '1',
        // WEB_CHAT_PICTURES.md (John, 22 Dec 2026): all three picture settings are On by default.
        'chat_pictures'         => '1',
        'chat_picture_files'    => '1',
        'chat_agent_pictures'   => '1',
        'chat_activity_output'  => '1',
        'chat_activity_thoughts' => '1',
        // WEB_CHAT_QUESTIONS.md and WEB_CHAT_ADD_MENU.md (owner decision): both are On by default.
        'chat_question_answers' => '1',
        'chat_allow_files'      => '1',
    ];

    /** @return array<string,mixed> the plugin config (the ShfsView seam first, for tests) */
    private static function config(): array
    {
        if (ShfsView::$configForTests !== null) return ShfsView::$configForTests;
        try {
            return \function_exists('getAICliConfig') ? getAICliConfig() : ConfigService::getConfig();
        } catch (\Throwable $e) {
            return [];
        }
    }

    /** A config value as a boolean: off only for 0, false, off or no; the default when the value is missing. */
    private static function flag($value, bool $default): bool
    {
        if ($value === null) return $default;
        $v = strtolower(trim((string)$value));
        if ($v === '') return $default;
        return !in_array($v, ['0', 'false', 'off', 'no'], true);
    }

    /** The master switch `shfs_guard` (default on). */
    public static function masterOn(?array $config = null): bool
    {
        $config = $config ?? self::config();
        return self::flag($config['shfs_guard'] ?? null, true);
    }

    /** The server key that sets a protection for this record (the view has two). */
    public static function serverKey(string $name, bool $hasParent): string
    {
        if ($name === 'view') return $hasParent ? self::KEY_VIEW_HELPERS : self::KEY_VIEW_PARENTS;
        return self::SERVER_KEYS[$name] ?? '';
    }

    /**
     * The server default of each protection for one kind of workspace.
     * @return array<string,bool>
     */
    public static function serverDefaults(bool $hasParent, ?array $config = null): array
    {
        $config = $config ?? self::config();
        $out = [];
        foreach (self::NAMES as $name) {
            $key = self::serverKey($name, $hasParent);
            // Credentials are a helper-workspace default. A person can still opt a top-level workspace in with its own override.
            // Credentials are a helper-workspace default. Shared secrets are not tied to the kind: their server default applies to
            // every workspace whose host-side record has the secret scope (a helper, or a workspace that an agent made;
            // HELPER_SECRET_GUARD.md R1, R2, I2). The scope check is in effectiveProtections().
            if ($name === 'credentials' && !$hasParent) {
                $out[$name] = false;
                continue;
            }
            // A malformed chat allowance must not turn it On. A missing key uses the default.
            $out[$name] = in_array($name, self::STRICT_ALLOWANCES, true)
                ? (string)($config[$key] ?? self::DEFAULTS[$key]) === '1'
                : self::flag($config[$key] ?? null, self::DEFAULTS[$key] === '1');
        }
        return $out;
    }

    /**
     * The overrides of a record: name => 'on'|'off'. A missing name is the server default. A record that has the legacy
     * `guardExempt: true` and no `protections` reads as shell off and hooks off.
     * @param array<string,mixed> $record
     * @return array<string,string>
     */
    public static function overrides(array $record): array
    {
        $out = [];
        if (is_array($record['protections'] ?? null)) {
            foreach ($record['protections'] as $name => $value) {
                if (!in_array($name, self::NAMES, true)) continue;
                $v = is_string($value) ? strtolower(trim($value)) : '';
                if ($v === 'on' || $v === 'off') $out[$name] = $v;
            }
        } elseif (!empty($record['guardExempt'])) {
            $out = ['shell' => 'off', 'hooks' => 'off'];
        }
        return $out;
    }

    /**
     * What is on for one workspace record. The master switch affects the share protections only.
     * @param array<string,mixed> $workspaceRecord
     * @param array<string,mixed>|null $config the plugin config (null reads it)
     * @return array<string,bool>
     */
    public static function effectiveProtections(array $workspaceRecord, ?array $config = null): array
    {
        $config = $config ?? self::config();
        // #1009: a record that went through GuardRecordStore::trustedRecord() carries `_guardHelper`, the kind of the
        // protection record. Any other record reads its own fields (the pure form that the unit tests use).
        $hasParent = array_key_exists('_guardHelper', $workspaceRecord) ? (bool)$workspaceRecord['_guardHelper'] : SpawnService::hasParent($workspaceRecord);
        $defaults = self::serverDefaults($hasParent, $config);
        $over = self::overrides($workspaceRecord);
        $out = [];
        foreach (self::NAMES as $name) {
            $value = isset($over[$name]) ? $over[$name] === 'on' : $defaults[$name];
            // HELPER_SECRET_GUARD.md R2: the server default of helperSecrets applies only to a helper whose protection record
            // has `secretScope: true` (a helper made from this version on). An older helper reads the default as Off.
            if ($name === 'helperSecrets' && !isset($over[$name]) && empty($workspaceRecord['_guardSecretScope'])) $value = false;
            // John, 9 Dec 2026: a helper on the SAME agent and provider as its parent sees what its parent sees, so the server
            // default of helperSecrets does not apply to it. A person's override for the helper still wins (it is set above).
            if ($name === 'helperSecrets' && !isset($over[$name]) && !empty($workspaceRecord['_guardSameAsParent'])) $value = false;
            // The share-guard master switch controls only share protections. The
            // independent secret protections stay on when the share guard is off.
            if (!$value || (in_array($name, self::SHARE_NAMES, true) && !self::masterOn($config))) {
                $out[$name] = false;
            } else {
                $out[$name] = true;
            }
        }
        return $out;
    }

    /**
     * #1009: what is on for one workspace at LAUNCH. The helper's own fields in the workspace store are not trusted (the
     * helper can edit that store from inside its view). The protection record in the read-only guard folder decides; a helper
     * without one gets the strict server default. Every launch decision uses this method, never effectiveProtections() on a
     * raw store record (a guard test pins that).
     * @param array<string,mixed> $workspaceRecord
     * @param array<string,mixed>|null $config
     * @return array<string,bool>
     */
    public static function effectiveForLaunch(array $workspaceRecord, ?array $config = null): array
    {
        return self::effectiveProtections(GuardRecordStore::trustedRecord($workspaceRecord), $config);
    }

    /** Compare two trusted workspace records inside the policy boundary. */
    public static function wouldLoosen(array $before, array $after, ?array $config = null): bool
    {
        return self::loosenedKeys(
            self::effectiveProtections($before, $config),
            self::effectiveProtections($after, $config)
        ) !== [];
    }

    /**
     * #1009: the overrides and the kind (helper or not) that the Manager shows for one record, from the same trusted source
     * as the launch.
     * @param array<string,mixed> $workspaceRecord
     * @return array{overrides:array<string,string>,hasParent:bool}
     */
    public static function trustedView(array $workspaceRecord): array
    {
        $t = GuardRecordStore::trustedRecord($workspaceRecord);
        return ['overrides' => self::overrides($t), 'hasParent' => (bool)$t['_guardHelper']];
    }

    /**
     * Check a map of overrides that a person or agent sent. Returns [clean map, error sentence or null]. 'default' (or an empty
     * value) removes an override. An unknown name or value is an error.
     * @param mixed $raw
     * @return array{0:array<string,string>,1:?string}
     */
    public static function validateOverrides($raw): array
    {
        if (!is_array($raw)) return [[], 'protections must be an object of name => default, on or off.'];
        $out = [];
        foreach ($raw as $name => $value) {
            if (!is_string($name) || !in_array($name, self::NAMES, true)) {
                return [[], 'Unknown protection: ' . (is_string($name) ? substr($name, 0, 40) : '?') . '.'];
            }
            $v = is_string($value) ? strtolower(trim($value)) : '';
            if ($v === '' || $v === 'default') continue;
            if ($v !== 'on' && $v !== 'off') return [[], "The value of $name must be default, on or off."];
            $out[$name] = $v;
        }
        return [$out, null];
    }

    /** The server keys that the guard owns. A person sets them on the Settings page only. @return list<string> */
    public static function serverKeys(): array
    {
        return array_keys(self::DEFAULTS);
    }
}
