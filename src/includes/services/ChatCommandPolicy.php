<?php
/**
 * <module_context>
 *     <name>ChatCommandPolicy</name>
 *     <description>The server check of a chat message that starts with "/" (docs/specs/WEB_CHAT_VIEW.md, "Command palette" and
 *     "Wave 2 settings", Forgejo #1405). Three levels, from the loosest to the strictest: all, safe (the list of
 *     HelperCommandLevel::SAFE_SLASH) and none. A server default (`chat_command_level`, default all) and a workspace override
 *     (`chatCommandLevel` in the `overrides` of the record). A command that clears, ends or replaces a conversation also needs
 *     `confirmed=1` while the setting "Confirm commands that clear or end a conversation" is on. The palette is only a help:
 *     this check runs on the server for every send.</description>
 *     <dependencies>HelperCommandLevel (the safe list), WorkspaceOverrides (the stored override), ConfigService (the effective level of a workspace).</dependencies>
 *     <constraints>Pure but for effectiveLevel() and levelFor(), which read the config. Only a person changes the level; an agent save can only make it stricter (agentMayChange()). Never records message text: commandKey() gives the first word only.</constraints>
 * </module_context>
 */

namespace AICliAgents\Services;

final class ChatCommandPolicy
{
    public const CONFIG_KEY = 'chat_command_level';
    public const OVERRIDE = 'chatCommandLevel';
    /** From the loosest to the strictest. */
    public const LEVELS = ['all', 'safe', 'none'];
    public const DEFAULT = 'all';
    /** The words a person sees for each level. */
    public const WORDS = ['all' => 'All', 'safe' => 'Safe commands only', 'none' => 'None'];
    /** The same list as "Commands a parent may send its sub-agents", so both settings use one list. */
    public const SAFE_COMMANDS = [...HelperCommandLevel::SAFE_SLASH, '/btw', '/side'];
    /** Commands that clear, end or replace the conversation. The first word of the line, lower case. */
    public const CONFIRM_COMMANDS = [
        '/clear', '/new', '/exit', '/quit', '/resume', '/compact', '/logout',
        // Aliases of the same commands, from the public docs of the vendors: Claude Code (/reset), OpenCode and Kilo (/q, /summarize,
        // /sessions, /continue, and /undo and /redo, which change the conversation). These could NOT be checked against the
        // installed binaries in the build session (their command tables are not readable text). An extra confirm is the safe side.
        // Not added, unverified: Gemini CLI "/chat resume" (a sub-command with an argument) and "/restore".
        '/reset', '/q', '/summarize', '/sessions', '/continue', '/undo', '/redo',
    ];

    /** The server level from the config. A value that is not a level reads as the default. @param array<string,mixed> $config */
    public static function serverLevel(array $config): string
    {
        $v = strtolower(trim((string)($config[self::CONFIG_KEY] ?? self::DEFAULT)));
        return in_array($v, self::LEVELS, true) ? $v : self::DEFAULT;
    }

    /**
     * The level of one workspace: its override, or the server level. Pure.
     * @param array<string,mixed> $record
     * @param array<string,mixed> $config
     */
    public static function ownLevel(array $record, array $config): string
    {
        $o = WorkspaceOverrides::of($record)[self::OVERRIDE] ?? '';
        return in_array($o, self::LEVELS, true) ? $o : self::serverLevel($config);
    }

    /** The level of a workspace by id. A workspace that is not found gets the server level. */
    public static function levelFor(string $workspaceId): string
    {
        try {
            $config = ConfigService::getConfig();
            $record = SpawnService::findRecord($workspaceId);
        } catch (\Throwable $e) {
            return self::DEFAULT;
        }
        return $record === null ? self::serverLevel($config) : self::ownLevel($record, $config);
    }

    /** The stricter of two levels. Pure. */
    public static function stricter(string $a, string $b): string
    {
        $ia = array_search($a, self::LEVELS, true);
        $ib = array_search($b, self::LEVELS, true);
        if ($ia === false) return $b;
        if ($ib === false) return $a;
        return self::LEVELS[max((int)$ia, (int)$ib)];
    }

    /** True when an agent may change the level from $before to $after: the same or stricter. Pure. */
    public static function agentMayChange(string $before, string $after): bool
    {
        return self::stricter($before, $after) === $after;
    }

    /**
     * The text as the check reads it: invisible format characters (zero width space, joiner, BOM, and the like) are removed and
     * every leading space of any kind, such as a no-break space, is dropped. An agent may skip these characters, so the check must
     * not be fooled by them. Null for text that is not valid UTF-8. ChatGoalCommand reads "/goal" with the same clean-up.
     */
    public static function normalised(string $text): ?string
    {
        $t = preg_replace('/[\p{Cf}\x{2028}\x{2029}]+/u', '', $text);
        if (!is_string($t)) return null;
        $t = is_string($t) ? preg_replace('/\p{Z}+/u', ' ', $t) : null;
        $t = is_string($t) ? preg_replace('/^[\s\p{Cc}]+/u', '', $t) : null;
        return is_string($t) ? $t : null;
    }

    /** True when the message starts with "/": a command, whatever follows. Text that is not valid UTF-8 counts as a command. */
    public static function isCommand(string $text): bool
    {
        $t = self::normalised($text);
        if ($t === null) return true;
        return $t !== '' && $t[0] === '/';
    }

    /** The first word of a command, lower case, or '' for a message that is not a command. Never more than the first word. */
    public static function commandKey(string $text): string
    {
        if (!self::isCommand($text)) return '';
        $t = self::normalised($text);
        if ($t === null) return '/invalid';
        return strtolower(CommandApprovalService::commandKey($t));
    }

    /** True for a command that clears, ends or replaces the conversation. */
    public static function needsConfirm(string $text): bool
    {
        return in_array(self::commandKey($text), self::CONFIRM_COMMANDS, true);
    }

    /**
     * The check of one message before it is queued.
     *
     * @return array{allowed:bool,reason:?string,message:string,command:string}
     *         reason: null (allowed), off (level None), not_safe (level Safe commands only) or confirm (needs confirmed=1)
     */
    public static function check(string $text, string $level, bool $confirmRequired, bool $confirmed): array
    {
        $level = in_array($level, self::LEVELS, true) ? $level : self::DEFAULT;
        $command = self::commandKey($text);
        if ($command === '') return ['allowed' => true, 'reason' => null, 'message' => '', 'command' => ''];
        if ($level === 'none') {
            return ['allowed' => false, 'reason' => 'off', 'command' => $command,
                'message' => 'Commands from chat are turned off for this workspace. Type it in the terminal.'];
        }
        if ($level === 'safe' && !in_array($command, self::SAFE_COMMANDS, true)) {
            return ['allowed' => false, 'reason' => 'not_safe', 'command' => $command,
                'message' => 'Only safe commands can be sent from chat for this workspace. Type it in the terminal.'];
        }
        if ($confirmRequired && !$confirmed && in_array($command, self::CONFIRM_COMMANDS, true)) {
            return ['allowed' => false, 'reason' => 'confirm', 'command' => $command,
                'message' => 'Send ' . $command . '? ' . ChatSlashCatalog::effectFor($command)];
        }
        return ['allowed' => true, 'reason' => null, 'message' => '', 'command' => $command];
    }

    /**
     * The check for one workspace, with its own level and its own confirm setting, as ChatHandler needs it.
     * @return array{allowed:bool,reason:?string,message:string,command:string}
     */
    public static function checkForWorkspace(string $workspaceId, string $text, bool $confirmed): array
    {
        if (!self::isCommand($text)) return ['allowed' => true, 'reason' => null, 'message' => '', 'command' => ''];
        $level = self::levelFor($workspaceId);
        $confirmRequired = true;
        try {
            $record = SpawnService::findRecord($workspaceId) ?? ['id' => $workspaceId];
            $confirmRequired = !empty(GuardPolicy::effectiveForLaunch($record, ConfigService::getConfig())['chatCommandConfirm']);
        } catch (\Throwable $e) {
            $confirmRequired = true;
        }
        return self::check($text, $level, $confirmRequired, $confirmed);
    }
}
