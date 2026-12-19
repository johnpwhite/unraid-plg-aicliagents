<?php
declare(strict_types=1);

namespace AICliAgents\Handlers;

use AICliAgents\Services\ChatEngineService;
use AICliAgents\Services\EventActor;

/**
 * Authenticated, POST-only actions of the chat engine switch (docs/specs/WEB_CHAT_VIEW.md, W2-8, "Handler contract").
 * Both names start with `chat_`, so the switch Chat view covers them. Both are person only.
 */
final class ChatEngineHandler
{
    private const ONLY_PERSON = 'Only a person can change the chat engine.';

    /** @return string[] */
    public static function actions(): array
    {
        return ['chat_engine_state', 'chat_engine_switch'];
    }

    /** @return array<string,mixed>|null */
    public static function handle($action, $id): ?array
    {
        if (!in_array($action, self::actions(), true)) return null;
        if (strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? '')) !== 'POST') {
            return ['status' => 'error', 'message' => 'This action needs a POST request.'];
        }
        try {
            $person = (string)(EventActor::current()['type'] ?? '') === 'human';
        } catch (\Throwable $e) {
            $person = false;
        }
        if (!$person) return ['status' => 'error', 'message' => self::ONLY_PERSON];

        $workspaceId = self::postText('workspaceId');
        if ($workspaceId === '') return ['status' => 'error', 'message' => 'Choose a workspace before you change the chat engine.'];
        $route = is_scalar($id) ? (string)$id : '';
        $service = new ChatEngineService();
        if ($action === 'chat_engine_state') return self::shapeState($service->state($route, $workspaceId));

        $engine = self::postText('engine');
        if (!in_array($engine, ['terminal', 'acp'], true)) return ['status' => 'error', 'message' => 'Choose Terminal or Chat mode (ACP).'];
        $revision = self::postInt('bindingRevision');
        $epoch = self::postInt('runtimeEpoch');
        // The call must come from the page of this workspace: the route id is the workspace id, and the binding fields are whole numbers.
        if ($route !== $workspaceId || $revision === false || $epoch === false) {
            return ['status' => 'refused', 'reason' => 'binding_changed', 'message' => 'The conversation changed. Refresh the chat.'];
        }
        return self::shapeSwitch($service->switchEngine($route, $workspaceId, $engine, self::postText('confirmed') === '1',
            self::postText('expectedConversationId'), $revision, $epoch));
    }

    /** Reasons that mean "the plugin did not try": the page shows the message and nothing changed. */
    private const REFUSED = ['not_confirmed', 'not_supported', 'busy', 'waiting', 'no_conversation', 'permissions_off', 'switching', 'binding_changed', 'root_only'];

    /**
     * The contract of the page: options, busy and switching next to the fuller fields of the service.
     * @param array<string,mixed> $state
     * @return array<string,mixed>
     */
    public static function shapeState(array $state): array
    {
        if (($state['status'] ?? '') !== 'ok') return $state;
        $options = [];
        foreach ((array)($state['choices'] ?? []) as $choice) {
            $options[] = ['engine' => (string)$choice['value'], 'label' => (string)$choice['label'], 'enabled' => (bool)$choice['enabled'], 'reason' => (string)$choice['reason']];
        }
        $state['options'] = $options;
        $state['busy'] = in_array((string)($state['activity'] ?? ''), ['working', 'waiting'], true);
        $state['switching'] = !empty($state['switching']);
        return $state;
    }

    /**
     * A refusal has status "refused"; a real failure keeps "error". The field "reason" stays for tests and logs.
     * @param array<string,mixed> $reply
     * @return array<string,mixed>
     */
    public static function shapeSwitch(array $reply): array
    {
        if (($reply['status'] ?? '') === 'error' && in_array((string)($reply['reason'] ?? ''), self::REFUSED, true)) $reply['status'] = 'refused';
        return $reply;
    }

    private static function postText(string $key): string
    {
        $value = $_POST[$key] ?? '';
        return is_string($value) ? trim($value) : '';
    }

    /** @return int|false|null null when absent, false when not a whole number */
    private static function postInt(string $key)
    {
        if (!array_key_exists($key, $_POST) || $_POST[$key] === '') return null;
        $value = $_POST[$key];
        if (!is_string($value) || preg_match('/^[0-9]{1,12}$/D', $value) !== 1) return false;
        return (int)$value;
    }
}
