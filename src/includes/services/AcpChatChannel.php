<?php
declare(strict_types=1);

/**
 * <module_context>
 *     <name>AcpChatChannel</name>
 *     <description>The ChatChannel of a workspace in chat mode (ACP) (docs/specs/WEB_CHAT_VIEW.md, W2-8, "Send, Stop, model, commands"). It talks to
 *     the workspace's bridge through the bridge socket. deliver() sends one prompt when no prompt is in flight. stop() sends session/cancel. The
 *     activity comes from the bridge: working while a prompt runs, waiting while a permission request waits, else ready.</description>
 *     <dependencies>AcpBridgeProcess (the socket request). Tests inject a transport.</dependencies>
 *     <constraints>It never starts an agent or a bridge and never sends a key to the terminal. A message that went out is never sent again by another
 *     channel. A bridge that does not answer within 5 seconds makes a delivery uncertain, never a retry. It logs no message text.</constraints>
 * </module_context>
 */

namespace AICliAgents\Services;

use Closure;

final class AcpChatChannel implements ChatChannel
{
    private const ACK_SECONDS = 5.0;
    private const MAX_TEXT_BYTES = 262144;
    private const NOT_RUNNING = 'The chat agent is not running yet. The message waits.';

    /** @var Closure(array,array,float):array{connected:bool,reply:?array} */
    private Closure $transport;

    /** @param ?callable(array,array,float):array{connected:bool,reply:?array} $transport */
    public function __construct(?callable $transport = null)
    {
        $this->transport = $transport !== null
            ? Closure::fromCallable($transport)
            : static fn(array $binding, array $request, float $timeout): array => AcpBridgeProcess::request((string)($binding['workspaceId'] ?? ''), $request, $timeout);
    }

    public function stop(array $binding): array
    {
        $answer = ($this->transport)($binding, ['op' => 'cancel', 'conversationId' => (string)($binding['conversationId'] ?? '')], self::ACK_SECONDS + 1.0);
        if (!$answer['connected']) return ['result' => 'unavailable', 'message' => 'The plugin could not reach the chat agent to stop it.'];
        // No answer within 5 seconds: the cancel went out, but the plugin did not see the turn end.
        if (!is_array($answer['reply'])) return ['result' => 'sent', 'message' => 'The stop request went to the agent. It may take a moment.'];
        $result = (string)($answer['reply']['result'] ?? '');
        if (!in_array($result, ['stopped', 'sent', 'not_running', 'waiting'], true)) {
            return ['result' => 'unavailable', 'message' => 'The plugin could not read the answer of the chat agent.'];
        }
        return ['result' => $result, 'message' => (string)($answer['reply']['message'] ?? '')];
    }

    public function deliver(array $binding, array $item): array
    {
        $text = (string)($item['text'] ?? '');
        $itemId = (string)($item['id'] ?? '');
        // There is no input box in the terminal of chat mode, so the guarded paste can never be right: the answer is always "supported".
        if ($text === '' || $itemId === '' || strlen($text) > self::MAX_TEXT_BYTES) {
            return ['supported' => true, 'result' => 'not_ready', 'reason' => 'bad-item', 'message' => 'This message cannot be sent to the chat agent.'];
        }
        $answer = ($this->transport)($binding, [
            'op' => 'prompt', 'id' => $itemId, 'text' => $text, 'conversationId' => (string)($binding['conversationId'] ?? ''),
        ], self::ACK_SECONDS);
        if (!$answer['connected']) {
            return ['supported' => true, 'result' => 'not_ready', 'reason' => 'bridge-down', 'message' => self::NOT_RUNNING];
        }
        if (!is_array($answer['reply'])) {
            return ['supported' => true, 'result' => 'uncertain', 'reason' => 'ack-timeout',
                'message' => 'The plugin is not sure the chat agent got this message. Check the conversation before you send it again.'];
        }
        $result = (string)($answer['reply']['result'] ?? '');
        if ($result === 'submitted') return ['supported' => true, 'result' => 'submitted', 'ack' => 'bridge'];
        if ($result === 'blocked') {
            return ['supported' => true, 'result' => 'blocked', 'reason' => 'conversation-changed',
                'message' => 'The conversation changed. This message was not sent. Copy it to the new conversation or cancel it.'];
        }
        return ['supported' => true, 'result' => 'not_ready', 'reason' => (string)($answer['reply']['reason'] ?? 'agent-busy'),
            'message' => 'The chat agent is busy with a turn. The message waits.'];
    }

    public function modelState(array $binding): array
    {
        return ['current' => null, 'choices' => [], 'canChange' => false,
            'reason' => 'This agent does not offer a model choice in chat mode. Change it in the terminal.'];
    }

    public function setModel(array $binding, string $model, string $effort): array
    {
        return ['result' => 'refused', 'message' => 'This agent does not offer a model choice in chat mode. Change it in the terminal.'];
    }

    public function activity(array $binding): ?array
    {
        $answer = ($this->transport)($binding, ['op' => 'state'], 2.0);
        if (!$answer['connected'] || !is_array($answer['reply'])) return null;
        $state = (string)($answer['reply']['state'] ?? '');
        if (!in_array($state, ['working', 'ready', 'waiting'], true)) return null;
        $since = $answer['reply']['since'] ?? null;
        return ['state' => $state, 'since' => is_int($since) ? $since : null];
    }
}
