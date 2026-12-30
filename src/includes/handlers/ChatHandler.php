<?php
declare(strict_types=1);

namespace AICliAgents\Handlers;

use AICliAgents\Services\ChatCommandPolicy;
use AICliAgents\Services\ChatFirstMessageService;
use AICliAgents\Services\EventActor;
use AICliAgents\Services\PersonPromptQueueService;
use AICliAgents\Services\WebChatActivityService;
use AICliAgents\Services\WebChatControlService;
use AICliAgents\Services\WebChatService;
use AICliAgents\Services\WebChatPermissionService;
use AICliAgents\Services\WebChatPictureService;
use AICliAgents\Services\WebChatFullActivityService;

/** Authenticated, POST-only chat actions for one workspace. */
final class ChatHandler
{
    /** Wave 2 (docs/specs/WEB_CHAT_VIEW.md, "Chat program, wave 2"): person-only controls. Each name starts with `chat_`, so the switch Chat view covers it. */
    private const WAVE2_ACTIONS = ['chat_stop', 'chat_move_background', 'chat_queue_release', 'chat_model_state', 'chat_model_set', 'chat_commands', 'chat_changes'];
    /**
     * Person-only answers and files (docs/specs/WEB_CHAT_QUESTIONS.md and WEB_CHAT_ADD_MENU.md, package A1). The service of each
     * action comes with another package, so the handler looks for it at call time and says so when it is not there yet.
     */
    private const ANSWER_ACTIONS = ['chat_questions', 'chat_question_answer', 'chat_question_decline', 'chat_files', 'chat_file_put', 'chat_file_remove'];
    private const QUESTION_SERVICE = 'AICliAgents\\Services\\WebChatQuestionService';
    private const FILE_SERVICE = 'AICliAgents\\Services\\WebChatFileService';
    private const NOT_AVAILABLE_YET = 'This part of the chat is not available yet.';

    /**
     * Tests only: a class name mapped to the object that stands in for it. Nothing in the plugin sets this.
     *
     * @var array<string,object>
     */
    public static array $serviceOverride = [];

    /** @return string[] */
    public static function actions(): array
    {
        return array_merge(
            ['chat_history', 'chat_activity_detail', 'chat_send', 'chat_first_message', 'chat_delivery', 'chat_queue_edit', 'chat_queue_editing', 'chat_queue_cancel', 'chat_queue_settle', 'chat_approval_state', 'chat_approval_answer', 'chat_activity', 'chat_picture'],
            self::WAVE2_ACTIONS,
            self::ANSWER_ACTIONS
        );
    }

    /** @return array<string,mixed>|null */
    public static function handle($action, $id): ?array
    {
        try {
            return self::route($action, $id);
        } finally {
            // The choice "hide nothing" is for this one chat request only: whatever runs after it gets the full mask again (#1551).
            \AICliAgents\Services\ChatToolSummary::useLevel('all');
        }
    }

    /** @return array<string,mixed>|null */
    private static function route($action, $id): ?array
    {
        if (!in_array($action, self::actions(), true)) return null;
        if (strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? '')) !== 'POST') {
            return ['status' => 'error', 'message' => 'This action needs a POST request.'];
        }
        // WEB_CHAT_HIDE_SECRETS.md (#1551): the choice of the person for this workspace. An agent keeps the full mask.
        \AICliAgents\Services\ChatToolSummary::useLevel(\AICliAgents\Services\ChatSecretPolicy::levelForRequest(is_scalar($id) ? (string)$id : ''));
        if (in_array($action, self::WAVE2_ACTIONS, true)) return self::wave2((string)$action, $id);
        if (in_array($action, self::ANSWER_ACTIONS, true)) return self::answers((string)$action, $id);
        // `chat_picture` sends picture bytes. The dispatcher routes it to rawPicture() before this handler runs.
        if ($action === 'chat_picture') return ['status' => 'error', 'message' => 'This action sends a picture, not data.'];

        if ($action === 'chat_send') return self::send($id);
        if ($action === 'chat_first_message') return self::firstMessage($id);
        if ($action === 'chat_delivery') return self::delivery($id);
        if ($action === 'chat_queue_edit') return self::editQueued($id);
        if ($action === 'chat_queue_editing') return self::editingQueued($id);
        if ($action === 'chat_queue_cancel') return self::cancelQueued($id);
        if ($action === 'chat_queue_settle') return self::settleQueued($id);
        if ($action === 'chat_activity') return self::activity($id);
        if ($action === 'chat_activity_detail') return self::activityDetail($id);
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

        $history = (new WebChatService())->read(
            is_scalar($id) ? (string)$id : '',
            $workspaceId,
            $expectedConversationId === '' ? null : $expectedConversationId,
            $expectedRevision,
            $expectedEpoch,
            $cursor === '' ? null : $cursor
        );
        return $history;
    }

    /**
     * `chat_picture` (docs/specs/WEB_CHAT_PICTURES.md, section 4): find one picture and check it. The order of the checks is
     * method, CSRF and the feature switch (the dispatcher), then here: person, binding, setting, message, picture, type, size.
     * The browser names a message, an index and a hint. It never names a path.
     *
     * @return array{ok:true,picture:array<string,mixed>}|array{ok:false,reason:string,http:int}
     */
    public static function picture($id): array
    {
        $refuse = static function (string $reason): array {
            $workspace = preg_replace('/[^A-Za-z0-9_.-]/', '', substr(self::postText('workspaceId'), 0, 64));
            // The log line holds the action, the workspace and the reason code only: no name, path, message id or size.
            if (function_exists('aicli_log')) aicli_log("chat_picture refused ($workspace): $reason", defined('AICLI_LOG_DEBUG') ? AICLI_LOG_DEBUG : 0, 'ChatHandler');
            return ['ok' => false, 'reason' => $reason, 'http' => WebChatPictureService::FAIL_HTTP[$reason] ?? 403];
        };
        if (strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? '')) !== 'POST') return $refuse('refused');
        try {
            $person = (string)(EventActor::current()['type'] ?? '') === 'human';
        } catch (\Throwable $e) {
            $person = false;
        }
        if (!$person) return $refuse('refused');
        $workspaceId = self::postText('workspaceId');
        if ($workspaceId === '' || !is_string($_POST['expectedConversationId'] ?? null)) return $refuse('changed');
        $revision = self::postOptionalInt('bindingRevision');
        $epoch = self::postOptionalInt('runtimeEpoch');
        $conversationId = self::postText('expectedConversationId');
        if (!is_int($revision) || !is_int($epoch) || $conversationId === '') return $refuse('changed');
        $index = self::postOptionalInt('index');
        try {
            $result = (new WebChatPictureService())->open(
                is_scalar($id) ? (string)$id : '', $workspaceId, $conversationId, $revision, $epoch,
                self::postText('kind'), self::postText('messageId'), is_int($index) ? $index : -1, self::postText('hint')
            );
        } catch (\Throwable $e) {
            // Any failure is one reason code. No exception text reaches the browser (security review S1).
            return $refuse('gone');
        }
        return $result['ok'] ? $result : $refuse((string)$result['reason']);
    }

    /** The raw answer of `chat_picture`: the picture bytes, or a small JSON failure with one reason code. */
    public static function rawPicture($id): void
    {
        @set_time_limit(WebChatPictureService::SEND_SECONDS + 10);
        $result = self::picture($id);
        if (!$result['ok']) {
            http_response_code($result['http']);
            header('Content-Type: application/json');
            header('Cache-Control: no-store');
            header('X-Content-Type-Options: nosniff');
            echo json_encode(['status' => 'error', 'reason' => $result['reason'], 'message' => 'Picture not available.']);
            return;
        }
        (new WebChatPictureService())->send($result['picture']);
    }

    /** WEB_CHAT_FIRST_MESSAGE.md (#1539): the first message of a workspace that has no conversation yet. */
    private static function firstMessage($id): array
    {
        $workspaceId = self::postText('workspaceId');
        $epoch = self::postOptionalInt('runtimeEpoch');
        if ($workspaceId === '' || !is_int($epoch) || !is_string($_POST['clientRequestId'] ?? null) || !is_string($_POST['text'] ?? null)) {
            return ['status' => 'error', 'message' => 'Refresh chat before sending this message.'];
        }
        $command = ChatCommandPolicy::checkForWorkspace($workspaceId, $_POST['text'], ($_POST['confirmed'] ?? '') === '1');
        if (!$command['allowed']) {
            return ['status' => 'error', 'message' => $command['message'], 'reason' => (string)$command['reason'], 'command' => $command['command']];
        }
        return ChatFirstMessageService::send(is_scalar($id) ? (string)$id : '', $workspaceId, $epoch, trim($_POST['clientRequestId']), $_POST['text']);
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
        // WEB_CHAT_ADD_MENU.md: a message can carry files. The ids are a JSON list of 1 to 10 texts of 32 hex characters.
        $fileIds = [];
        $rawFileIds = self::postText('fileIds');
        if ($rawFileIds !== '') {
            $fileIds = self::fileIdList($rawFileIds);
            if ($fileIds === null) return ['status' => 'error', 'message' => 'Add the files again, then send the message.'];
            if (str_starts_with(ltrim($_POST['text']), '/')) {
                return ['status' => 'error', 'message' => 'A command cannot take files. Remove the files or the "/".'];
            }
            if (!isset(self::$serviceOverride[self::FILE_SERVICE]) && !class_exists(self::FILE_SERVICE)) {
                return ['status' => 'error', 'message' => self::NOT_AVAILABLE_YET];
            }
        }
        // WEB_CHAT_VIEW.md, "Command palette" (W2-1): the server checks every message that starts with "/". The palette is only a help.
        $command = ChatCommandPolicy::checkForWorkspace($binding['workspaceId'], $_POST['text'], ($_POST['confirmed'] ?? '') === '1');
        if (!$command['allowed']) {
            return ['status' => 'error', 'message' => $command['message'], 'reason' => (string)$command['reason'], 'command' => $command['command']];
        }
        // WEB_CHAT_SIDE_QUESTION.md (#1569): /btw goes beside the work of the agent, not into the queue of messages.
        $question = \AICliAgents\Services\SideQuestion::question($_POST['text']);
        if ($question !== null) {
            if ((string)(EventActor::current()['type'] ?? '') !== 'human') return ['status' => 'error', 'message' => 'Only a person can use the chat controls.'];
            $reader = self::$serviceOverride[\AICliAgents\Services\WorkspaceBindingService::class] ?? new \AICliAgents\Services\WorkspaceBindingService();
            $now = $reader->read($binding['routeWorkspaceId'], $binding['workspaceId'], $binding['conversationId'], $binding['bindingRevision'], $binding['runtimeEpoch'], true);
            if (($now['status'] ?? '') !== 'ok') return ['status' => 'error', 'message' => (string)($now['reason'] ?? 'This workspace is not available.')];
            if (\AICliAgents\Services\SideQuestion::supports((string)($now['agent'] ?? ''))) {
                $asked = \AICliAgents\Services\SideQuestion::ask($now, $question, trim($_POST['clientRequestId']));
                if (($asked['status'] ?? '') === 'ok') WebChatControlService::recordCommand($binding['workspaceId'], '/btw');
                return $asked;
            }
        }
        $arguments = [
            $binding['routeWorkspaceId'],
            $binding['workspaceId'],
            trim($_POST['clientRequestId']),
            $_POST['text'],
            $binding['conversationId'],
            $binding['bindingRevision'],
            $binding['runtimeEpoch'],
        ];
        // Without files the call is the one of today. With files the list is the eighth argument.
        if ($fileIds !== []) $arguments[] = $fileIds;
        $queue = self::$serviceOverride[PersonPromptQueueService::class] ?? new PersonPromptQueueService();
        $result = call_user_func_array([$queue, 'submit'], $arguments);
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
            case 'chat_move_background':
                return $control->moveToBackground($binding['routeWorkspaceId'], $binding['workspaceId'], $binding['conversationId'], $binding['bindingRevision'], $binding['runtimeEpoch'], $request);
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

    /**
     * Questions of the agent and files of the person. Order: person, the service exists, the binding, one service call.
     * The service checks the person again; this check answers an actor that is not a person before any other work.
     *
     * @return array<string,mixed>
     */
    private static function answers(string $action, $id): array
    {
        try {
            $person = (string)(EventActor::current()['type'] ?? '') === 'human';
        } catch (\Throwable $e) {
            $person = false;
        }
        if (!$person) return ['status' => 'error', 'message' => 'Only a person can use the chat controls.'];

        $class = str_starts_with($action, 'chat_question') ? self::QUESTION_SERVICE : self::FILE_SERVICE;
        if (!isset(self::$serviceOverride[$class]) && !class_exists($class)) {
            return ['status' => 'error', 'message' => self::NOT_AVAILABLE_YET];
        }
        $binding = self::bindingPost($id);
        if (isset($binding['error'])) return ['status' => 'error', 'message' => $binding['error']];
        $service = self::$serviceOverride[$class] ?? new $class();
        $head = [$binding['routeWorkspaceId'], $binding['workspaceId'], $binding['conversationId'], $binding['bindingRevision'], $binding['runtimeEpoch']];

        switch ($action) {
            case 'chat_questions':
                $result = call_user_func_array([$service, 'state'], $head);
                break;
            case 'chat_question_answer':
                $result = call_user_func_array([$service, 'answer'], array_merge($head, [self::postText('questionId'), self::postText('stamp'), self::postText('answers')]));
                break;
            case 'chat_question_decline':
                $result = call_user_func_array([$service, 'decline'], array_merge($head, [self::postText('questionId'), self::postText('stamp')]));
                break;
            case 'chat_files':
                $result = call_user_func_array([$service, 'drafts'], $head);
                break;
            case 'chat_file_put':
                $index = self::postOptionalInt('chunkIndex');
                $total = self::postOptionalInt('totalChunks');
                if (!is_int($index) || !is_int($total)) return ['status' => 'error', 'message' => 'Add the file again.'];
                $result = call_user_func_array([$service, 'put'], array_merge($head, [self::postText('uploadId'), self::postText('name'), $index, $total, self::postText('filedata')]));
                break;
            case 'chat_file_remove':
                $result = call_user_func_array([$service, 'remove'], array_merge($head, [self::postText('fileId')]));
                break;
            default:
                return ['status' => 'error', 'message' => 'Unknown chat action.'];
        }
        return is_array($result) ? $result : ['status' => 'error', 'message' => self::NOT_AVAILABLE_YET];
    }

    /** @return list<string>|null The ids of a JSON list of 1 to 10 texts of 32 hex characters, else null. */
    private static function fileIdList(string $json): ?array
    {
        $list = json_decode($json, true);
        if (!is_array($list) || !array_is_list($list) || $list === [] || count($list) > 10) return null;
        foreach ($list as $one) {
            if (!is_string($one) || preg_match('/^[0-9a-f]{32}$/D', $one) !== 1) return null;
        }
        return $list;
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

    /** The edit box of a waiting message opened or closed: the message is not sent while it is open (#1553, person only). */
    private static function editingQueued($id): array
    {
        $binding = self::bindingPost($id);
        if (isset($binding['error'])) return ['status' => 'error', 'message' => $binding['error']];
        if (!isset($_POST['itemId'], $_POST['on']) || !is_string($_POST['itemId']) || !in_array($_POST['on'], ['0', '1'], true)) {
            return ['status' => 'error', 'message' => 'Choose a message to change.'];
        }
        return (new PersonPromptQueueService())->editing(
            $binding['routeWorkspaceId'],
            $binding['workspaceId'],
            trim($_POST['itemId']),
            $_POST['on'] === '1',
            $binding['conversationId'],
            $binding['bindingRevision'],
            $binding['runtimeEpoch']
        );
    }

    /** The page saw the same text in the conversation: an uncertain message did arrive (person only). */
    private static function settleQueued($id): array
    {
        $binding = self::bindingPost($id);
        if (isset($binding['error'])) return ['status' => 'error', 'message' => $binding['error']];
        if (!isset($_POST['itemId']) || !is_string($_POST['itemId'])) {
            return ['status' => 'error', 'message' => 'Choose a message.'];
        }
        return (new PersonPromptQueueService())->settleSeen(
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

    /** Read one activity detail after a person opens its summary line. The row id is resolved inside the checked binding. */
    private static function activityDetail($id): array
    {
        try {
            if ((string)(EventActor::current()['type'] ?? '') !== 'human') return ['status' => 'refused'];
        } catch (\Throwable) { return ['status' => 'refused']; }
        $binding = self::bindingPost($id);
        if (isset($binding['error'])) return ['status' => 'changed', 'message' => $binding['error']];
        if (!is_string($_POST['rowId'] ?? null) || trim($_POST['rowId']) === '' || strlen($_POST['rowId']) > 256) return ['status' => 'gone'];
        return (new WebChatFullActivityService())->detail(
            $binding['routeWorkspaceId'], $binding['workspaceId'], $binding['conversationId'],
            $binding['bindingRevision'], $binding['runtimeEpoch'], trim($_POST['rowId'])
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
