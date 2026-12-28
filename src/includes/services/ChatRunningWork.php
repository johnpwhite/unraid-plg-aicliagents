<?php
/**
 * <module_context>
 *     <name>ChatRunningWork</name>
 *     <description>What runs in the background for one workspace, for the line above the message field of the chat (docs/specs/WEB_CHAT_BACKGROUND_EVENTS.md,
 *     R5, R6 and R9, #1556, #1509): the watches and commands of Claude Code, the sub-agents inside a conversation, and the background jobs of the
 *     plugin for every agent.</description>
 *     <dependencies>ClaudeBackgroundWork, ChatSubAgents, BackgroundJobStore, ChatToolSummary (hides secrets).</dependencies>
 *     <constraints>Best effort: a problem gives an empty list. Names only, never a command or an output.</constraints>
 * </module_context>
 */

declare(strict_types=1);

namespace AICliAgents\Services;

final class ChatRunningWork
{
    public const MAX_ROWS = 20;

    /**
     * @param array<string,mixed> $binding a checked binding
     * @param ?list<array<string,mixed>> $jobs null reads the store
     * @return list<array{type:string,name:string,since:int,last:string}>
     */
    public static function forBinding(array $binding, ?array $jobs = null, ?int $now = null): array
    {
        try {
            $workspaceId = (string)($binding['workspaceId'] ?? '');
            $rows = [];
            if (($binding['agent'] ?? '') === 'claude-code' && is_int($binding['runtimeEpoch'] ?? null)) {
                $rows = ClaudeBackgroundWork::running($workspaceId, (string)ClaudeChatChannel::conversationFile($binding), $binding['runtimeEpoch'], $now);
            }
            array_push($rows, ...ChatSubAgents::running($binding, $now));
            foreach ($jobs ?? BackgroundJobStore::all() as $job) {
                if ($workspaceId === '' || ($job['ownerWorkspaceId'] ?? '') !== $workspaceId || !in_array($job['state'] ?? '', BackgroundJobService::ACTIVE, true)) continue;
                $rows[] = ['type' => 'plugin', 'name' => (string)($job['name'] ?? ''), 'since' => (int)(($job['startedAt'] ?? 0) ?: ($job['createdAt'] ?? 0)), 'last' => ''];
            }
            usort($rows, static fn(array $a, array $b): int => $a['since'] <=> $b['since']);
            return array_map(static fn(array $r): array => ['type' => $r['type'], 'name' => ChatToolSummary::mask($r['name']) ?: ($r['type'] === 'agent' ? 'A sub-agent with no name' : 'A job with no name'),
                'since' => $r['since'], 'last' => ChatToolSummary::mask($r['last'])], array_slice($rows, 0, self::MAX_ROWS));
        } catch (\Throwable $e) {
            return [];
        }
    }
}
