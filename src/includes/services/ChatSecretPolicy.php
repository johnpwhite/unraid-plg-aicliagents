<?php
/**
 * <module_context>
 *     <name>ChatSecretPolicy</name>
 *     <description>What the chat page hides (docs/specs/WEB_CHAT_HIDE_SECRETS.md, #1551). Three levels, from the loosest to the strictest:
 *     nothing (the chat shows what the terminal shows), known (saved secrets and known key formats) and all (also every text that looks
 *     like a key). A server default (`chat_hide_level`, default nothing) and a workspace override (`chatHideSecrets`).</description>
 *     <dependencies>ConfigService, SpawnService, WorkspaceOverrides, EventActor.</dependencies>
 *     <constraints>Only a request of a person gets a level below all. Everything that an agent reads keeps the full mask.</constraints>
 * </module_context>
 */

namespace AICliAgents\Services;

final class ChatSecretPolicy
{
    public const CONFIG_KEY = 'chat_hide_level';
    public const OVERRIDE = 'chatHideSecrets';
    /** From the loosest to the strictest. */
    public const LEVELS = ['nothing', 'known', 'all'];
    public const DEFAULT = 'nothing';
    public const WORDS = ['nothing' => 'Nothing', 'known' => 'Saved secrets and known key formats', 'all' => 'Everything that looks like a key'];

    /** A value that is not a level: the strictest one, because somebody wanted something hidden. */
    public static function normalise(mixed $value): string
    {
        $v = is_scalar($value) ? strtolower(trim((string)$value)) : '';
        return in_array($v, self::LEVELS, true) ? $v : 'all';
    }

    /** @param array<string,mixed> $config */
    public static function serverLevel(array $config): string
    {
        return array_key_exists(self::CONFIG_KEY, $config) ? self::normalise($config[self::CONFIG_KEY]) : self::DEFAULT;
    }

    /** @param array<string,mixed> $record @param array<string,mixed> $config */
    public static function ownLevel(array $record, array $config): string
    {
        $o = WorkspaceOverrides::of($record)[self::OVERRIDE] ?? '';
        return in_array($o, self::LEVELS, true) ? $o : self::serverLevel($config);
    }

    /** The level for one chat request. An agent, and a request that cannot be read, gets the full mask. */
    public static function levelForRequest(string $workspaceId): string
    {
        try {
            if ((string)(EventActor::current()['type'] ?? '') !== 'human') return 'all';
            $config = ConfigService::getConfig();
            $record = $workspaceId === '' ? null : SpawnService::findRecord($workspaceId);
        } catch (\Throwable $e) {
            return 'all';
        }
        return $record === null ? self::serverLevel($config) : self::ownLevel($record, $config);
    }

    /** The stricter of two levels. Pure. */
    public static function stricter(string $a, string $b): string
    {
        return self::LEVELS[max((int)array_search(self::normalise($a), self::LEVELS, true), (int)array_search(self::normalise($b), self::LEVELS, true))];
    }

    /** An agent may keep the level or make it stricter. Pure. */
    public static function agentMayChange(string $before, string $after): bool
    {
        return self::stricter($before, $after) === self::normalise($after);
    }
}
