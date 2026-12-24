<?php
declare(strict_types=1);

namespace AICliAgents\Services;

/**
 * Does the agent work on a turn now? One answer for the chat queue and the Relay notices (docs/specs/WEB_CHAT_SEND_WHILE_WORKING.md,
 * "Hold while the agent works"). It serves the mode "Wait until the agent is ready" for Claude Code, whose screen check says "ready"
 * while it works. The two sources are the ones that the page uses for the word Working: the events of the channel, and without
 * events the running turn on the screen. The idle rule is the one of the page (WebChatActivityService::channelIsIdle): a screen that
 * is ready, with no event for more than a few seconds and no running turn on the screen, is Ready, so a turn that an Escape or an error
 * ended without an event does not hold a message for up to 30 minutes. An unknown answer is null, and the caller then goes on as before.
 */
final class AgentWorkCheck
{
    /** @var ?callable test seam: fn(string $agent, string $workspaceId): ?bool, a turn on the screen */
    public static $screenTurnForTests = null;
    /** @var ?callable test seam: fn(): int, the clock in seconds */
    public static $clockForTests = null;

    /**
     * @param array<string,mixed> $binding workspaceId, agent, workspacePath, conversationId, bindingRevision, runtimeEpoch
     * @param ?bool $screenReady the screen check of the caller: true when the screen says ready, null when the caller has not looked
     * @return ?bool true: a turn runs. false: none runs. null: not known.
     */
    public static function isWorking(ChatChannel $channel, array $binding, string $agent, string $workspaceId, ?bool $screenReady = null): ?bool
    {
        try {
            $activity = $channel->activity($binding);
        } catch (\Throwable) {
            $activity = null;
        }
        if (is_array($activity)) {
            $state = (string)($activity['state'] ?? '');
            if ($state === 'working') {
                $at = $activity['last'] ?? ($activity['since'] ?? null);
                $now = self::$clockForTests !== null ? (int)(self::$clockForTests)() : time();
                $age = is_int($at) ? max(0, $now - $at) : null;
                // The screen is read only when the age already allows the idle answer.
                if ($screenReady === true && ($age === null || $age > 5)
                    && WebChatActivityService::channelIsIdle('working', true, $age, self::screenTurn($agent, $workspaceId))) return false;
                return true;
            }
            if ($state === 'ready') return false;
            // 'waiting' is a question or a permission prompt: the screen check already holds a message for it.
        }
        return self::screenTurn($agent, $workspaceId);
    }

    private static function screenTurn(string $agent, string $workspaceId): ?bool
    {
        try {
            if (self::$screenTurnForTests !== null) {
                $r = (self::$screenTurnForTests)($agent, $workspaceId);
                return is_bool($r) ? $r : null;
            }
            return WebChatActivityService::screenShowsATurn($agent, $workspaceId);
        } catch (\Throwable) {
            return null;
        }
    }
}
