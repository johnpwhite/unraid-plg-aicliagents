<?php
declare(strict_types=1);

namespace AICliAgents\Handlers;

use AICliAgents\Services\PersonPromptQueueService;
use AICliAgents\Services\WebChatService;
use AICliAgents\Services\WebChatPermissionService;

/** Authenticated, POST-only chat actions for one workspace. */
final class ChatHandler
{
    /** @return string[] */
    public static function actions(): array
    {
        return ['chat_history', 'chat_send', 'chat_delivery', 'chat_approval_state', 'chat_approval_answer'];
    }

    /** @return array<string,mixed>|null */
    public static function handle($action, $id): ?array
    {
        if (!in_array($action, self::actions(), true)) return null;
        if (strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? '')) !== 'POST') {
            return ['status' => 'error', 'message' => 'This action needs a POST request.'];
        }

        if ($action === 'chat_send') return self::send($id);
        if ($action === 'chat_delivery') return self::delivery($id);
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
        return (new PersonPromptQueueService())->submit(
            $binding['routeWorkspaceId'],
            $binding['workspaceId'],
            trim($_POST['clientRequestId']),
            $_POST['text'],
            $binding['conversationId'],
            $binding['bindingRevision'],
            $binding['runtimeEpoch']
        );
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
