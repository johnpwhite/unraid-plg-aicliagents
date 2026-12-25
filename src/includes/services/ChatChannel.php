<?php
/**
 * <module_context>
 *     <name>ChatChannel</name>
 *     <description>The seam between the chat page and one agent (docs/specs/WEB_CHAT_VIEW.md, "Backend: the channel seam", Forgejo #1405).
 *     One channel serves one workspace. It answers five questions: stop the turn, deliver a message, say which model runs, change
 *     the model, and say what the agent does now. ChatChannels::forWorkspace() picks the channel. ScreenChatChannel is the channel
 *     of every agent that has no structured source: it uses the terminal screen, as chat did before wave 2.</description>
 *     <dependencies>None. An implementation may read a workspace socket, a server or the screen.</dependencies>
 *     <constraints>A channel never starts an agent, a server or a second agent process. A structured call that fails in the middle is
 *     reported as unavailable or uncertain; it is never retried with another channel in the same action. A channel never writes
 *     message text, tool input or a login to a log.</constraints>
 * </module_context>
 */

namespace AICliAgents\Services;

interface ChatChannel
{
    /**
     * Stop the current turn of the agent.
     * @param array<string,mixed> $binding workspaceId, agent, conversationId, bindingRevision, runtimeEpoch
     * @return array{result:string,message:string} result: stopped|sent|not_running|waiting|unavailable
     */
    public function stop(array $binding): array;

    /**
     * Try to deliver one queue item through the agent's own channel.
     * @param array<string,mixed> $binding
     * @param array<string,mixed> $item the queue item (id, text, kind)
     * @return array{supported:bool,result?:string,message?:string,ack?:string} result: submitted|uncertain|not_ready|blocked (the conversation changed: the item stops with the channel's `message`, no retry).
     *         supported false means the queue uses the guarded paste.
     */
    public function deliver(array $binding, array $item): array;

    /**
     * The model of the conversation and the models a person may choose.
     * @param array<string,mixed> $binding
     * @return array{current:?array,choices:array,canChange:bool,reason:string}
     */
    public function modelState(array $binding): array;

    /**
     * Change the model and the effort.
     * @param array<string,mixed> $binding
     * @return array{result:string,message:string} result: changed|queued|pending_next_message|refused
     */
    public function setModel(array $binding, string $model, string $effort): array;

    /**
     * What the agent does now, from the agent's own events.
     * @param array<string,mixed> $binding
     * @return ?array{state:string,since:?int,last?:?int,startedAtMs?:int} working|ready|waiting, or null when the channel has no event source.
     *         `last` (optional) is the time of the newest event, for a channel that has one (Claude Code); the activity service uses it before `since`.
     */
    public function activity(array $binding): ?array;
}
