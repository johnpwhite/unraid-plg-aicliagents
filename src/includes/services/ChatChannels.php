<?php
/**
 * <module_context>
 *     <name>ChatChannels</name>
 *     <description>Picks the ChatChannel of one workspace (docs/specs/WEB_CHAT_VIEW.md, "Backend: the channel seam", Forgejo #1405).
 *     forWorkspace() asks ChatEngineService::isAcp() first when that class exists (a workspace in chat mode gets AcpChatChannel).
 *     Otherwise forAgent() maps the agent kind to its channel class. A class that is not loaded, and every other agent, gets
 *     ScreenChatChannel. Every caller uses forWorkspace().</description>
 *     <dependencies>ChatChannel, ScreenChatChannel; optional ChatEngineService, AcpChatChannel, ClaudeChatChannel, CodexChatChannel, Opencode2ChatChannel (later packages).</dependencies>
 *     <constraints>Never throws. A class that does not exist is not an error: the screen channel answers.</constraints>
 * </module_context>
 */

namespace AICliAgents\Services;

final class ChatChannels
{
    /** Agent id => channel class (a short name in this namespace). */
    private const AGENT_CHANNELS = [
        'claude-code' => 'ClaudeChatChannel',
        'codex-cli' => 'CodexChatChannel',
        'opencode2' => 'Opencode2ChatChannel',
    ];

    /** The channel of one workspace. */
    public static function forWorkspace(string $workspaceId, string $agentId): ChatChannel
    {
        try {
            $engine = __NAMESPACE__ . '\\ChatEngineService';
            $acp = __NAMESPACE__ . '\\AcpChatChannel';
            if ($workspaceId !== '' && class_exists($engine) && class_exists($acp) && $engine::isAcp($workspaceId)) {
                $channel = new $acp();
                if ($channel instanceof ChatChannel) return $channel;
            }
        } catch (\Throwable $e) {
            // A failing engine check must not hide the terminal channel.
        }
        return self::forAgent($agentId);
    }

    /** The channel of an agent kind. */
    public static function forAgent(string $agentId): ChatChannel
    {
        $short = self::AGENT_CHANNELS[$agentId] ?? null;
        if ($short !== null) {
            try {
                $class = __NAMESPACE__ . '\\' . $short;
                if (class_exists($class)) {
                    $channel = new $class();
                    if ($channel instanceof ChatChannel) return $channel;
                }
            } catch (\Throwable $e) {
                // Fall back to the screen channel below.
            }
        }
        return new ScreenChatChannel();
    }
}
