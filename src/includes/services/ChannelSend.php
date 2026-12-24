<?php
declare(strict_types=1);

namespace AICliAgents\Services;

/**
 * The one way to give a message to a working agent through its own channel (docs/specs/WEB_CHAT_SEND_WHILE_WORKING.md). The chat queue
 * and the Relay notices both use it, so the checks and the answers are the same. It holds no state.
 */
final class ChannelSend
{
    /** @var ?callable test seam: fn(array $item): bool, replaces the look at the usage limit */
    public static $atLimitForTests = null;

    /** The agents whose channel takes a message while a turn runs. */
    public const AGENTS = ['claude-code', 'codex-cli', 'opencode2'];

    /**
     * The binding of the workspace when it is certain: a linked conversation, a revision and a run. Null when anything is not certain.
     * @return ?array{workspaceId:string,agent:string,workspacePath:string,conversationId:string,bindingRevision:int,runtimeEpoch:int}
     */
    public static function binding(string $workspaceId, string $agent, ?WorkspaceBindingService $bindings = null): ?array
    {
        try {
            $b = ($bindings ?? new WorkspaceBindingService())->read($workspaceId, $workspaceId);
        } catch (\Throwable) {
            return null;
        }
        if (($b['state'] ?? '') !== 'bound' || (string)($b['agent'] ?? '') !== $agent) return null;
        $conversation = (string)($b['conversationId'] ?? '');
        $revision = $b['bindingRevision'] ?? null;
        $epoch = $b['runtimeEpoch'] ?? null;
        if ($conversation === '' || !is_int($revision) || !is_int($epoch) || $epoch < 1) return null;
        return [
            'workspaceId' => $workspaceId, 'agent' => $agent, 'workspacePath' => (string)($b['workspacePath'] ?? ''),
            'conversationId' => $conversation, 'bindingRevision' => $revision, 'runtimeEpoch' => $epoch,
        ];
    }

    /**
     * Give one item to the channel. A failing channel reads as uncertain: the caller never repeats a send by itself without the same id.
     * @param array<string,mixed> $binding
     * @param array<string,mixed> $item id, text, whileWorking
     * @return array<string,mixed> the answer of the channel: supported, result (submitted, uncertain, not_ready, blocked), reason, message
     */
    public static function deliver(ChatChannel $channel, array $binding, array $item): array
    {
        try {
            $answer = $channel->deliver($binding, $item);
        } catch (\Throwable) {
            return ['supported' => true, 'result' => 'uncertain'];
        }
        return is_array($answer) ? $answer : ['supported' => false];
    }

    /**
     * Is the agent of this item at a usage limit? A limit of a paid plan does not hold a workspace on a free OpenCode model, so the model of the
     * conversation is read before a limit counts.
     * @param array<string,mixed> $item agent, workspaceId and the binding fields
     */
    public static function atLimit(array $item): bool
    {
        if (self::$atLimitForTests !== null) return (bool)(self::$atLimitForTests)($item);
        $agent = (string)($item['agent'] ?? '');
        $now = time();
        if (QuotaDetectionService::activeLimit($agent, $now) === null) return false;
        if (!in_array($agent, array_merge(QuotaDetectionService::OPENCODE_AGENTS, QuotaDetectionService::OPENCODE_GO_AGENTS), true)) return true;
        $model = '';
        try {
            $state = ChatChannels::forWorkspace((string)($item['workspaceId'] ?? ''), $agent)->modelState($item);
            $model = is_array($state['current'] ?? null) ? (string)($state['current']['model'] ?? '') : '';
        } catch (\Throwable) {
            $model = '';
        }
        if (preg_match('~^[A-Za-z0-9._-]+/\S+$~D', $model) !== 1) return true;
        return QuotaDetectionService::activeLimit($agent, $now, null, null, null, $model) !== null;
    }

    /** True when an OpenCode 2 question is open in this conversation, or may be (not known). Other agents: false. */
    public static function questionMayBeOpen(string $agent, string $workspaceId, string $conversation, string $folder): bool
    {
        if ($agent !== 'opencode2') return false;
        try {
            return Opencode2StallCapture::questionScope($workspaceId, $conversation, $folder) !== 'none';
        } catch (\Throwable) {
            return true;
        }
    }
}
