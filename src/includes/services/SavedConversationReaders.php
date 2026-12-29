<?php
/**
 * <module_context>
 *     <name>SavedConversationReaders</name>
 *     <description>The one place that knows which reader reads the saved conversation of which agent. The chat asks here and never names an
 *     agent. Spec: docs/specs/WEB_CHAT_MORE_AGENTS.md (#1543).</description>
 *     <dependencies>DrizzleConversationReader (Kilo Code, OpenCode), MuseConversationReader (Muse Code).</dependencies>
 *     <constraints>Each reader has supports(), page() and part() with the same contract. The start of a row id names its reader.</constraints>
 * </module_context>
 */

namespace AICliAgents\Services;

final class SavedConversationReaders
{
    /** Start of a row id => its reader. */
    private const READERS = ['drz' => DrizzleConversationReader::class, 'mus' => MuseConversationReader::class];

    public static function supports(string $agentId): bool
    {
        return self::readerOf($agentId) !== null;
    }

    /** @param list<string> $folders @param ?array{after?:string,before?:string} $cursor @return array<string,mixed> */
    public static function page(string $home, string $agentId, string $sessionId, array $folders, string $workspacePath, ?array $cursor, int $limit, int $maxBytes): array
    {
        $reader = self::readerOf($agentId);
        return $reader === null ? ['state' => 'missing'] : $reader::page($home, $agentId, $sessionId, $folders, $workspacePath, $cursor, $limit, $maxBytes);
    }

    /** The saved data of one grey line, or null: not a row of this agent, gone, or not of this conversation. @param list<string> $folders @return ?array<string,mixed> */
    public static function part(string $home, string $agentId, string $sessionId, array $folders, string $rowId): ?array
    {
        $reader = self::readerOf($agentId);
        if ($reader === null || preg_match('/^(drz|mus):([A-Za-z0-9_-]{1,80})$/D', $rowId, $m) !== 1 || self::READERS[$m[1]] !== $reader) return null;
        return $reader::part($home, $agentId, $sessionId, $folders, $m[2]);
    }

    public static function isRowId(string $rowId): bool
    {
        return preg_match('/^(?:' . implode('|', array_keys(self::READERS)) . '):[A-Za-z0-9_-]{1,80}$/D', $rowId) === 1;
    }

    public static function isKey(mixed $key): bool
    {
        return DrizzleConversationReader::isKey($key);
    }

    /** @return class-string<DrizzleConversationReader>|class-string<MuseConversationReader>|null */
    private static function readerOf(string $agentId): ?string
    {
        foreach (self::READERS as $reader) if ($reader::supports($agentId)) return $reader;
        return null;
    }
}
