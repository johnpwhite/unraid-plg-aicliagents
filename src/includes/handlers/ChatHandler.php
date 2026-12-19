<?php
declare(strict_types=1);

namespace AICliAgents\Handlers;

use AICliAgents\Services\ChatCommandPolicy;
use AICliAgents\Services\EventActor;
use AICliAgents\Services\PersonPromptQueueService;
use AICliAgents\Services\WebChatActivityService;
use AICliAgents\Services\WebChatControlService;
use AICliAgents\Services\WebChatService;
use AICliAgents\Services\WebChatPermissionService;

/** Authenticated, POST-only chat actions for one workspace. */
final class ChatHandler
{
    /** Wave 2 (docs/specs/WEB_CHAT_VIEW.md, "Chat program, wave 2"): person-only controls. Each name starts with `chat_`, so the switch Chat view covers it. */
    private const WAVE2_ACTIONS = ['chat_stop', 'chat_queue_release', 'chat_model_state', 'chat_model_set', 'chat_commands', 'chat_changes'];
    private const NOT_AVAILABLE_YET = 'This part of the chat is not available yet.';

    /** @return string[] */
    public static function actions(): array
    {
        return array_merge(
            ['chat_history', 'chat_send', 'chat_delivery', 'chat_queue_edit', 'chat_queue_cancel', 'chat_approval_state', 'chat_approval_answer', 'chat_activity'],
            self::WAVE2_ACTIONS
        );
    }

    /** @return array<string,mixed>|null */
    public static function handle($action, $id): ?array
    {
        if (!in_array($action, self::actions(), true)) return null;
        if (strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? '')) !== 'POST') {
            return ['status' => 'error', 'message' => 'This action needs a POST request.'];
        }
        if (in_array($action, self::WAVE2_ACTIONS, true)) return self::wave2((string)$action, $id);

        if ($action === 'chat_send') return self::send($id);
        if ($action === 'chat_delivery') return self::delivery($id);
        if ($action === 'chat_queue_edit') return self::editQueued($id);
        if ($action === 'chat_queue_cancel') return self::cancelQueued($id);
        if ($action === 'chat_activity') return self::activity($id);
        if ($action === 'chat_approval_state' || $action === 'chat_approval_answer') {
            return self::permissionAction($action, is_scalar($id) ? (string)$id : '');
        }

        $workspaceId = self::postText('workspaceId');
        if ($workspaceId === '') return ['status' => 'error', 'message' => 'Choose a workspace before reading chat.'];
        if (!array_key_exists('expectedConversationId', $_POST)
            || !array_key_exists('bindingRevision', $_POST)
            || !array_key_exists('runtimeEpoch', $_POST)) {
            return ['status' => 'error', 'message' => 'Refresh the chat before reading it.'];
        }
        $expectedConversationId = self::postText('expectedConversationId');
        if (!is_string($_POST['expectedConversationId'])) {
            return ['status' => 'error', 'message' => 'Refresh the chat before reading it.'];
        }
        $expectedRevision = self::postOptionalInt('bindingRevision');
        if ($expectedRevision === false) return ['status' => 'error', 'message' => 'Refresh the chat before reading it.'];
        $expectedEpoch = self::postOptionalInt('runtimeEpoch');
        if ($expectedEpoch === false) return ['status' => 'error', 'message' => 'Refresh the chat before reading it.'];
        if (array_key_exists('cursor', $_POST) && !is_string($_POST['cursor'])) {
            return ['status' => 'error', 'message' => 'Refresh the chat before reading it.'];
        }
        $cursor = self::postText('cursor');

        return (new WebChatService())->read(
            is_scalar($id) ? (string)$id : '',
            $workspaceId,
            $expectedConversationId === '' ? null : $expectedConversationId,
            $expectedRevision,
            $expectedEpoch,
            $cursor === '' ? null : $cursor
        );
    }

    /** Queue one prompt from a person. */
    private static function send($id): array
    {
        $binding = self::bindingPost($id);
        if (isset($binding['error'])) return ['status' => 'error', 'message' => $binding['error']];
        if (!isset($_POST['clientRequestId'], $_POST['text'])
            || !is_string($_POST['clientRequestId']) || !is_string($_POST['text'])) {
            return ['status' => 'error', 'message' => 'Enter a message and refresh chat before sending it.'];
        }
        // WEB_CHAT_VIEW.md, "Command palette" (W2-1): the server checks every message that starts with "/". The palette is only a help.
        $command = ChatCommandPolicy::checkForWorkspace($binding['workspaceId'], $_POST['text'], ($_POST['confirmed'] ?? '') === '1');
        if (!$command['allowed']) {
            return ['status' => 'error', 'message' => $command['message'], 'reason' => (string)$command['reason'], 'command' => $command['command']];
        }
        $result = (new PersonPromptQueueService())->submit(
            $binding['routeWorkspaceId'],
            $binding['workspaceId'],
            trim($_POST['clientRequestId']),
            $_POST['text'],
            $binding['conversationId'],
            $binding['bindingRevision'],
            $binding['runtimeEpoch']
        );
        // Activity holds the first word of the command only, never the message text.
        if (($result['status'] ?? '') === 'ok' && $command['command'] !== '') {
            WebChatControlService::recordCommand($binding['workspaceId'], $command['command']);
        }
        return $result;
    }

    /**
     * The wave 2 controls. The service checks the actor too; this check answers an actor that is not a person before any other
     * work, with the same words for every action.
     *
     * @return array<string,mixed>
     */
    private static function wave2(string $action, $id): array
    {
        try {
            $person = (string)(EventActor::current()['type'] ?? '') === 'human';
        } catch (\Throwable $e) {
            $person = false;
        }
        if (!$person) return ['status' => 'error', 'message' => 'Only a person can use the chat controls.'];

        // These two classes come with other packages of wave 2. Until then the action says so and does nothing.
        if ($action === 'chat_changes' && !class_exists('AICliAgents\\Services\\WebChatChangesService')) {
            return ['status' => 'error', 'message' => self::NOT_AVAILABLE_YET];
        }
        if ($action === 'chat_commands' && !class_exists('AICliAgents\\Services\\ChatSlashCatalog')) {
            return ['status' => 'error', 'message' => self::NOT_AVAILABLE_YET];
        }

        $binding = self::bindingPost($id);
        if (isset($binding['error'])) return ['status' => 'error', 'message' => $binding['error']];
        $control = new WebChatControlService();
        $request = is_string($_POST['clientRequestId'] ?? null) ? trim((string)$_POST['clientRequestId']) : '';

        switch ($action) {
            case 'chat_stop':
                return $control->stop($binding['routeWorkspaceId'], $binding['workspaceId'], $binding['conversationId'], $binding['bindingRevision'], $binding['runtimeEpoch'], $request);
            case 'chat_queue_release':
                if (!isset($_POST['itemId']) || !is_string($_POST['itemId'])) return ['status' => 'error', 'message' => 'Choose a message to send now.'];
                return (new PersonPromptQueueService())->release(
                    $binding['routeWorkspaceId'], $binding['workspaceId'], trim($_POST['itemId']),
                    $binding['conversationId'], $binding['bindingRevision'], $binding['runtimeEpoch']
                );
            case 'chat_model_state':
                return $control->modelState($binding['routeWorkspaceId'], $binding['workspaceId'], $binding['conversationId'], $binding['bindingRevision'], $binding['runtimeEpoch']);
            case 'chat_model_set':
                $model = is_string($_POST['model'] ?? null) ? (string)$_POST['model'] : '';
                $effort = is_string($_POST['effort'] ?? null) ? (string)$_POST['effort'] : '';
                return $control->setModel($binding['routeWorkspaceId'], $binding['workspaceId'], $binding['conversationId'], $binding['bindingRevision'], $binding['runtimeEpoch'], $request, $model, $effort);
            case 'chat_commands':
                // Contract with ChatSlashCatalog (package W2-6): commands(workspaceId, agentId, level) gives the list for this workspace.
                $state = (new \AICliAgents\Services\WorkspaceBindingService())->read($binding['routeWorkspaceId'], $binding['workspaceId'], $binding['conversationId'], $binding['bindingRevision'], $binding['runtimeEpoch'], true);
                if (($state['status'] ?? '') !== 'ok' || ($state['state'] ?? '') !== 'bound') return ['status' => 'error', 'message' => 'The conversation changed. Refresh the chat.'];
                $level = ChatCommandPolicy::levelFor($binding['workspaceId']);
                if ($level === 'none') return ['status' => 'ok', 'level' => 'none', 'commands' => []];
                return ['status' => 'ok', 'level' => $level, 'commands' => call_user_func(['AICliAgents\\Services\\ChatSlashCatalog', 'commands'], $binding['workspaceId'], (string)$state['agent'], $level)];
            case 'chat_changes':
                // Contract with WebChatChangesService (package W2-5): read(workspaceId, file) gives the list, and the diff of one file.
                $state = (new \AICliAgents\Services\WorkspaceBindingService())->read($binding['routeWorkspaceId'], $binding['workspaceId'], $binding['conversationId'], $binding['bindingRevision'], $binding['runtimeEpoch'], true);
                if (($state['status'] ?? '') !== 'ok' || ($state['state'] ?? '') !== 'bound') return ['status' => 'error', 'message' => 'The conversation changed. Refresh the chat.'];
                $file = is_string($_POST['file'] ?? null) ? (string)$_POST['file'] : '';
                $changes = call_user_func(['AICliAgents\\Services\\WebChatChangesService', 'read'], $binding['workspaceId'], $file);
                return is_array($changes) ? $changes : ['status' => 'error', 'message' => self::NOT_AVAILABLE_YET];
        }
        return ['status' => 'error', 'message' => 'Unknown chat action.'];
    }

    /** Advance or read the queue for the page's current binding. */
    private static function delivery($id): array
    {
        $binding = self::bindingPost($id);
        if (isset($binding['error'])) return ['status' => 'error', 'message' => $binding['error']];
        return (new PersonPromptQueueService())->refresh(
            $binding['routeWorkspaceId'],
            $binding['workspaceId'],
            $binding['conversationId'],
            $binding['bindingRevision'],
            $binding['runtimeEpoch']
        );
    }

    /** Change one queued message that is not delivered yet. */
    private static function editQueued($id): array
    {
        $binding = self::bindingPost($id);
        if (isset($binding['error'])) return ['status' => 'error', 'message' => $binding['error']];
        if (!isset($_POST['itemId'], $_POST['text']) || !is_string($_POST['itemId']) || !is_string($_POST['text'])) {
            return ['status' => 'error', 'message' => 'Choose a message to change.'];
        }
        // A changed message that starts with "/" is a command now: it gets the same server check as chat_send, with the confirm step.
        $command = ChatCommandPolicy::checkForWorkspace($binding['workspaceId'], $_POST['text'], ($_POST['confirmed'] ?? '') === '1');
        if (!$command['allowed']) {
            return ['status' => 'error', 'message' => $command['message'], 'reason' => (string)$command['reason'], 'command' => $command['command']];
        }
        $result = (new PersonPromptQueueService())->edit(
            $binding['routeWorkspaceId'],
            $binding['workspaceId'],
            trim($_POST['itemId']),
            $_POST['text'],
            $binding['conversationId'],
            $binding['bindingRevision'],
            $binding['runtimeEpoch']
        );
        if (($result['status'] ?? '') === 'ok' && $command['command'] !== '') {
            WebChatControlService::recordCommand($binding['workspaceId'], $command['command']);
        }
        return $result;
    }

    /** Cancel one queued message that is not delivered yet. */
    private static function cancelQueued($id): array
    {
        $binding = self::bindingPost($id);
        if (isset($binding['error'])) return ['status' => 'error', 'message' => $binding['error']];
        if (!isset($_POST['itemId']) || !is_string($_POST['itemId'])) {
            return ['status' => 'error', 'message' => 'Choose a message to cancel.'];
        }
        return (new PersonPromptQueueService())->cancel(
            $binding['routeWorkspaceId'],
            $binding['workspaceId'],
            trim($_POST['itemId']),
            $binding['conversationId'],
            $binding['bindingRevision'],
            $binding['runtimeEpoch']
        );
    }

    /** Read the current activity state for the page's workspace. */
    private static function activity($id): array
    {
        $workspaceId = self::postText('workspaceId');
        if ($workspaceId === '') return ['status' => 'error', 'message' => 'Choose a workspace before reading activity.'];
        if (!array_key_exists('expectedConversationId', $_POST)
            || !array_key_exists('bindingRevision', $_POST)
            || !array_key_exists('runtimeEpoch', $_POST)) {
            return ['status' => 'error', 'message' => 'Refresh the chat before reading activity.'];
        }
        $expectedConversationId = self::postText('expectedConversationId');
        if (!is_string($_POST['expectedConversationId'])) {
            return ['status' => 'error', 'message' => 'Refresh the chat before reading activity.'];
        }
        $expectedRevision = self::postOptionalInt('bindingRevision');
        if ($expectedRevision === false) return ['status' => 'error', 'message' => 'Refresh the chat before reading activity.'];
        $expectedEpoch = self::postOptionalInt('runtimeEpoch');
        if ($expectedEpoch === false) return ['status' => 'error', 'message' => 'Refresh the chat before reading activity.'];

        return (new WebChatActivityService())->read(
            is_scalar($id) ? (string)$id : '',
            $workspaceId,
            $expectedConversationId === '' ? null : $expectedConversationId,
            $expectedRevision,
            $expectedEpoch
        );
    }

    /** @return array{routeWorkspaceId:string,workspaceId:string,conversationId:string,bindingRevision:int,runtimeEpoch:int}|array{error:string} */
    private static function bindingPost($id): array
    {
        $workspaceId = self::postText('workspaceId');
        if ($workspaceId === '') return ['error' => 'Choose a workspace before using chat.'];
        if (!array_key_exists('expectedConversationId', $_POST)
            || !is_string($_POST['expectedConversationId'])) {
            return ['error' => 'Refresh chat before using this workspace.'];
        }
        $revision = self::postOptionalInt('bindingRevision');
        $runtime = self::postOptionalInt('runtimeEpoch');
        $conversationId = trim($_POST['expectedConversationId']);
        if ($revision === false || $runtime === false || $revision === null || $runtime === null || $conversationId === '') {
            return ['error' => 'Refresh chat before using this workspace.'];
        }
        return [
            'routeWorkspaceId' => is_scalar($id) ? (string)$id : '',
            'workspaceId' => $workspaceId,
            'conversationId' => $conversationId,
            'bindingRevision' => $revision,
            'runtimeEpoch' => $runtime,
        ];
    }

    /** @return array<string,mixed> */
    private static function permissionAction(string $action, string $routeWorkspaceId): array
    {
        $workspaceId = self::postText('workspaceId');
        if ($workspaceId === '') return ['status' => 'error', 'message' => 'Choose a workspace before reading permissions.'];
        if (!is_string($_POST['expectedConversationId'] ?? null)
            || !array_key_exists('bindingRevision', $_POST)
            || !array_key_exists('runtimeEpoch', $_POST)) {
            return ['status' => 'error', 'message' => 'Refresh the chat before reading permissions.'];
        }
        $threadId = trim((string)$_POST['expectedConversationId']);
        $revision = self::postOptionalInt('bindingRevision');
        $runtimeEpoch = self::postOptionalInt('runtimeEpoch');
        if ($threadId === '' || !is_int($revision) || !is_int($runtimeEpoch)) {
            return ['status' => 'error', 'message' => 'Refresh the chat before reading permissions.'];
        }

        $service = new WebChatPermissionService();
        if ($action === 'chat_approval_state') {
            return $service->requests($routeWorkspaceId, $workspaceId, $threadId, $revision, $runtimeEpoch);
        }

        $requestId = self::postText('approvalRequestId');
        $decision = self::postText('decision');
        return $service->answer($routeWorkspaceId, $workspaceId, $threadId, $revision, $runtimeEpoch, $requestId, $decision);
    }

    private static function postText(string $key): string
    {
        $value = $_POST[$key] ?? '';
        return is_string($value) ? trim($value) : '';
    }

    /** @return int|false|null */
    private static function postOptionalInt(string $key)
    {
        if (!array_key_exists($key, $_POST) || $_POST[$key] === '') return null;
        $value = $_POST[$key];
        if (!is_string($value) || preg_match('/^[0-9]{1,12}$/D', $value) !== 1) return false;
        return (int)$value;
    }
}
