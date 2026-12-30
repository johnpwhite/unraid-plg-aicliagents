<?php
declare(strict_types=1);

/**
 * <module_context>
 *     <name>WebChatControlService</name>
 *     <description>The person-only controls of the chat page: Stop, the model state and the model change (docs/specs/WEB_CHAT_VIEW.md,
 *     "Stop" and "Model and effort", Forgejo #1405). Each action checks, in this order: the actor is a person, the binding (conversation id,
 *     binding revision and runtime epoch) still matches, the setting of the workspace allows it, and then one non-blocking lock for the
 *     workspace. Then the channel of the workspace does the work. A repeated clientRequestId returns the first result and does nothing.
 *     Activity gets one entry for each real try, with the workspace name and the outcome, never message text.</description>
 *     <dependencies>WorkspaceBindingService (read), GuardPolicy (the effective settings), ChatChannels (the channel), PersonPromptQueueService (holdAfterStop), ActivityService, SpawnService (the workspace name), WorkspaceScreenService (mask).</dependencies>
 *     <constraints>No MCP tool, CLI verb, Relay message or agent can call this class (a guard test pins it). Tests inject every dependency, so no live workspace, queue or Activity folder is touched.</constraints>
 * </module_context>
 */

namespace AICliAgents\Services;

use Closure;

final class WebChatControlService
{
    private const LOCK_WAIT_SECONDS = 0.5;
    private const KEEP_RESULTS = 20;

    private const MOVE_WORDS = [
        'moved' => 'the command goes on in the background',
        'sent' => 'the agent was asked, and has not answered yet',
        'nothing' => 'no command could move',
        'unavailable' => 'the agent could not be reached',
    ];
    private const OFF_STOP = 'Stop from chat is turned off for this workspace. A person can change this in Rights and protections.';
    private const OFF_MODEL = 'Changing the model from chat is turned off for this workspace. A person can change this in Rights and protections.';

    private WorkspaceBindingService $bindings;
    /** @var Closure():array<string,mixed> */
    private Closure $actorLookup;
    /** @var Closure(string):array<string,bool> */
    private Closure $settingsLookup;
    /** @var Closure(string,string):ChatChannel */
    private Closure $channelLookup;
    /** @var Closure(string):(int|array<int,string>) gives the ids it held (a count is accepted too) */
    private Closure $queueHold;
    /** @var Closure(string,array<int,string>):int */
    private Closure $queueRestore;
    /** @var Closure(string,string,string):void */
    private Closure $activityRecorder;
    /** @var Closure():string */
    private Closure $stateDirectory;
    /** @var Closure(string):string */
    private Closure $workspaceName;

    /** Callbacks keep tests on fixture state and away from live workspaces. */
    public function __construct(
        ?WorkspaceBindingService $bindings = null,
        ?callable $actorLookup = null,
        ?callable $settingsLookup = null,
        ?callable $channelLookup = null,
        ?callable $queueHold = null,
        ?callable $activityRecorder = null,
        ?callable $stateDirectory = null,
        ?callable $workspaceName = null,
        ?callable $queueRestore = null
    ) {
        $this->bindings = $bindings ?? new WorkspaceBindingService();
        $this->actorLookup = $actorLookup !== null ? Closure::fromCallable($actorLookup) : static fn(): array => EventActor::current();
        $this->settingsLookup = $settingsLookup !== null ? Closure::fromCallable($settingsLookup) : static fn(string $ws): array => self::effectiveSettings($ws);
        $this->channelLookup = $channelLookup !== null
            ? Closure::fromCallable($channelLookup)
            : static fn(string $ws, string $agent): ChatChannel => ChatChannels::forWorkspace($ws, $agent);
        $this->queueHold = $queueHold !== null ? Closure::fromCallable($queueHold) : static fn(string $ws): array => (new PersonPromptQueueService())->holdForStop($ws);
        $this->queueRestore = $queueRestore !== null ? Closure::fromCallable($queueRestore) : static fn(string $ws, array $ids): int => (new PersonPromptQueueService())->restoreHeld($ws, $ids);
        $this->activityRecorder = $activityRecorder !== null ? Closure::fromCallable($activityRecorder) : static function (string $title, string $detail, string $ws): void { self::recordActivity($title, $detail, $ws); };
        $this->stateDirectory = $stateDirectory !== null ? Closure::fromCallable($stateDirectory) : static fn(): string => PersonPromptQueueService::queueDirectoryPath();
        $this->workspaceName = $workspaceName !== null ? Closure::fromCallable($workspaceName) : static function (string $ws): string {
            $record = SpawnService::findRecord($ws);
            $name = $record !== null ? trim((string)($record['name'] ?? '')) : '';
            return $name !== '' ? $name : $ws;
        };
    }

    /**
     * Stop the current turn of the agent of one workspace.
     *
     * @return array<string,mixed> ok: {status, result, message, held}; error: {status, message}
     */
    /** WEB_CHAT_MOVE_TO_BACKGROUND.md (#1592): the running command of the agent goes on in the background. Person only. It stops nothing. */
    public function moveToBackground(string $routeWorkspaceId, string $requestedWorkspaceId, string $conversationId, ?int $bindingRevision, ?int $runtimeEpoch, string $clientRequestId): array
    {
        if (!$this->isPerson()) return self::error('Only a person can move a command to the background from chat.');
        if (!self::validRequestId($clientRequestId)) return self::error('Refresh the chat, then try again.');
        $binding = $this->checkedBinding($routeWorkspaceId, $requestedWorkspaceId, $conversationId, $bindingRevision, $runtimeEpoch);
        if (isset($binding['error'])) return self::error((string)$binding['error']);
        $workspaceId = (string)$binding['workspaceId'];
        return $this->locked($workspaceId, 'move', $clientRequestId, function () use ($binding, $workspaceId): array {
            $answer = ForegroundWork::move($binding);
            $result = $answer['result'];
            if ($result !== 'nothing') {
                $this->record('Command moved to the background', $workspaceId, 'Move to background in ' . $this->nameOf($workspaceId) . ': ' . self::MOVE_WORDS[$result] . '.');
            }
            return ['status' => 'ok', 'result' => $result, 'message' => $answer['message']];
        });
    }

    public function stop(string $routeWorkspaceId, string $requestedWorkspaceId, string $conversationId, ?int $bindingRevision, ?int $runtimeEpoch, string $clientRequestId): array
    {
        if (!$this->isPerson()) return self::error('Only a person can stop the agent from chat.');
        if (!self::validRequestId($clientRequestId)) return self::error('Refresh the chat before you stop the agent.');
        $binding = $this->checkedBinding($routeWorkspaceId, $requestedWorkspaceId, $conversationId, $bindingRevision, $runtimeEpoch);
        if (isset($binding['error'])) return self::error((string)$binding['error']);

        $workspaceId = (string)$binding['workspaceId'];
        $settings = ($this->settingsLookup)($workspaceId);
        if (empty($settings['chatStop'])) {
            return ['status' => 'ok', 'result' => 'off', 'message' => self::OFF_STOP, 'held' => 0];
        }

        return $this->locked($workspaceId, 'stop', $clientRequestId, function () use ($binding, $workspaceId): array {
            // Hold the queue FIRST, under the queue lock, then press Escape. A drain between the key and a later hold could send the
            // next message into the agent that was just stopped. When the Stop did nothing, the same messages go back to queued.
            $ids = [];
            try {
                $held = ($this->queueHold)($workspaceId);
                $ids = is_array($held) ? array_values(array_filter($held, 'is_string')) : [];
                $heldCount = is_array($held) ? count($ids) : (int)$held;
            } catch (\Throwable $e) {
                $heldCount = 0;
            }
            try {
                $channel = ($this->channelLookup)($workspaceId, (string)$binding['agent']);
                $answer = $channel->stop(self::channelBinding($binding));
            } catch (\Throwable $e) {
                $answer = ['result' => 'unavailable', 'message' => 'The plugin could not reach the agent to stop it. Open the terminal and press Esc.'];
            }
            $result = in_array((string)($answer['result'] ?? ''), ['stopped', 'sent', 'not_running', 'waiting', 'unavailable'], true) ? (string)$answer['result'] : 'unavailable';
            if ($result !== 'stopped' && $result !== 'sent') {
                // A Stop that stopped nothing must not keep messages held.
                try { if ($ids !== []) ($this->queueRestore)($workspaceId, $ids); } catch (\Throwable $e) { /* the person can still send the held message */ }
                $heldCount = 0;
            }
            $this->record('Stop from chat: ' . self::RESULT_TITLES[$result], $workspaceId, 'Stop from chat in ' . $this->nameOf($workspaceId) . ': ' . self::RESULT_WORDS[$result] . '.');
            $message = $result === 'sent' ? 'Stop was sent. The agent is finishing its current work.' : (string)($answer['message'] ?? '');
            return ['status' => 'ok', 'result' => $result, 'message' => $message, 'held' => $heldCount];
        });
    }

    /** The model of the conversation and the choices, for the chip and the picker. */
    public function modelState(string $routeWorkspaceId, string $requestedWorkspaceId, string $conversationId, ?int $bindingRevision, ?int $runtimeEpoch): array
    {
        if (!$this->isPerson()) return self::error('Only a person can read the model from chat.');
        $binding = $this->checkedBinding($routeWorkspaceId, $requestedWorkspaceId, $conversationId, $bindingRevision, $runtimeEpoch);
        if (isset($binding['error'])) return self::error((string)$binding['error']);
        $workspaceId = (string)$binding['workspaceId'];
        $settings = ($this->settingsLookup)($workspaceId);
        $allowed = !empty($settings['chatModel']);
        try {
            $channel = ($this->channelLookup)($workspaceId, (string)$binding['agent']);
            $state = $channel->modelState(self::channelBinding($binding));
        } catch (\Throwable $e) {
            $state = ['current' => null, 'choices' => [], 'canChange' => false, 'reason' => 'The plugin could not read the model. Try again.'];
        }
        $canChange = $allowed && !empty($state['canChange']);
        $reason = (string)($state['reason'] ?? '');
        if (!$allowed) $reason = 'Changing the model from chat is turned off for this workspace.';
        return [
            'status' => 'ok',
            'current' => is_array($state['current'] ?? null) ? $state['current'] : null,
            // The picker shows the choices read only when a change is not allowed, so the list is the same either way.
            'choices' => array_values(array_filter((array)($state['choices'] ?? []), 'is_array')),
            'canChange' => $canChange,
            'reason' => $reason,
            // A choice that is saved for the next message (Codex). The picker shows it as selected.
            'pending' => is_array($state['pending'] ?? null) ? $state['pending'] : null,
            // The effective settings of this workspace, so the page can show or hide Stop and ask for the right confirm.
            'controls' => [
                'stop' => !empty($settings['chatStop']),
                'stopConfirm' => !array_key_exists('chatStopConfirm', $settings) || !empty($settings['chatStopConfirm']),
                'model' => $allowed,
                'commandConfirm' => !array_key_exists('chatCommandConfirm', $settings) || !empty($settings['chatCommandConfirm']),
            ],
        ];
    }

    /** Change the model and the effort through the channel. Refuses a value that is not one of the choices. */
    public function setModel(string $routeWorkspaceId, string $requestedWorkspaceId, string $conversationId, ?int $bindingRevision, ?int $runtimeEpoch, string $clientRequestId, string $model, string $effort): array
    {
        if (!$this->isPerson()) return self::error('Only a person can change the model from chat.');
        if (!self::validRequestId($clientRequestId)) return self::error('Refresh the chat before you change the model.');
        $binding = $this->checkedBinding($routeWorkspaceId, $requestedWorkspaceId, $conversationId, $bindingRevision, $runtimeEpoch);
        if (isset($binding['error'])) return self::error((string)$binding['error']);
        $workspaceId = (string)$binding['workspaceId'];
        $settings = ($this->settingsLookup)($workspaceId);
        if (empty($settings['chatModel'])) {
            return ['status' => 'ok', 'result' => 'refused', 'message' => self::OFF_MODEL];
        }
        $model = trim($model);
        $effort = trim($effort);
        if ($model === '' || strlen($model) > 120 || preg_match('/[\x00-\x1F\x7F]/', $model . $effort) === 1 || strlen($effort) > 40) {
            return ['status' => 'ok', 'result' => 'refused', 'message' => 'Choose a model from the list.'];
        }

        return $this->locked($workspaceId, 'model', $clientRequestId, function () use ($binding, $workspaceId, $model, $effort): array {
            try {
                $channel = ($this->channelLookup)($workspaceId, (string)$binding['agent']);
                $cb = self::channelBinding($binding);
                $state = $channel->modelState($cb);
            } catch (\Throwable $e) {
                return ['status' => 'ok', 'result' => 'refused', 'message' => 'The plugin could not read the model list. Try again.'];
            }
            if (empty($state['canChange'])) {
                return ['status' => 'ok', 'result' => 'refused', 'message' => (string)($state['reason'] ?? '') !== '' ? (string)$state['reason'] : 'Change the model in the terminal.'];
            }
            $choice = null;
            foreach ((array)($state['choices'] ?? []) as $c) {
                if (is_array($c) && (string)($c['id'] ?? '') === $model) { $choice = $c; break; }
            }
            if ($choice === null) {
                return ['status' => 'ok', 'result' => 'refused', 'message' => 'Choose a model from the list.'];
            }
            $efforts = array_values(array_filter((array)($choice['efforts'] ?? []), 'is_string'));
            if ($effort !== '' && !in_array($effort, $efforts, true)) {
                return ['status' => 'ok', 'result' => 'refused', 'message' => 'Choose an effort from the list.'];
            }
            try {
                $answer = $channel->setModel($cb, $model, $effort);
            } catch (\Throwable $e) {
                $answer = ['result' => 'refused', 'message' => 'The plugin could not change the model. Change it in the terminal.'];
            }
            $result = in_array((string)($answer['result'] ?? ''), ['changed', 'queued', 'pending_next_message', 'refused'], true) ? (string)$answer['result'] : 'refused';
            if ($result !== 'refused') {
                $old = is_array($state['current'] ?? null) ? (string)($state['current']['label'] ?? $state['current']['model'] ?? '') : '';
                $new = (string)($choice['label'] ?? $model);
                $from = ' From ' . ($old !== '' ? self::clean($old) : 'unknown') . ' to ' . self::clean($new) . '.';
                // L2: say what really happened. A queued change has not been made yet.
                if ($result === 'changed') {
                    $this->record('Model changed from chat', $workspaceId, 'Model changed from chat in ' . $this->nameOf($workspaceId) . '.' . $from);
                } else {
                    $when = $result === 'pending_next_message' ? 'It applies from the next message.' : 'It is made when the agent is ready.';
                    $this->record('Model change queued from chat', $workspaceId, 'Model change queued from chat in ' . $this->nameOf($workspaceId) . '.' . $from . ' ' . $when);
                }
            }
            return ['status' => 'ok', 'result' => $result, 'message' => (string)($answer['message'] ?? '')];
        });
    }

    /**
     * One Activity entry for a command that a person sent from chat: the workspace name and the first word only. Never the rest of
     * the message. Best effort.
     */
    public static function recordCommand(string $workspaceId, string $firstWord): void
    {
        try {
            $word = preg_match('/^\/[A-Za-z0-9_:-]{1,40}$/D', $firstWord) === 1 ? $firstWord : '/command';
            $record = SpawnService::findRecord($workspaceId);
            $name = $record !== null ? trim((string)($record['name'] ?? '')) : '';
            self::recordActivity('Command sent from chat', 'Command sent from chat in ' . self::clean($name !== '' ? $name : $workspaceId) . ': ' . $word . '.', $workspaceId);
        } catch (\Throwable $e) {
            // Activity must not break the send.
        }
    }

    private const RESULT_TITLES = [
        'stopped' => 'the agent was stopped', 'sent' => 'Stop was sent', 'not_running' => 'the agent was not running',
        'waiting' => 'the agent waits for an answer', 'unavailable' => 'the agent could not be reached',
    ];

    private const RESULT_WORDS = [
        'stopped' => 'stopped', 'sent' => 'stop was sent', 'not_running' => 'the agent was not running',
        'waiting' => 'the agent waits for an answer', 'unavailable' => 'the agent could not be reached',
    ];

    /**
     * One non-blocking lock for the workspace, then the saved result of a repeated request, else the action. The saved results
     * are kept in a small private file, so a second tap with the same request id sends nothing.
     *
     * @param callable():array<string,mixed> $action
     * @return array<string,mixed>
     */
    private function locked(string $workspaceId, string $kind, string $clientRequestId, callable $action): array
    {
        if (preg_match('/^[A-Za-z0-9_-]{1,128}$/D', $workspaceId) !== 1) return self::error('This workspace is not available.');
        try {
            $directory = rtrim((string)($this->stateDirectory)(), '/');
        } catch (\Throwable $e) {
            $directory = '';
        }
        if ($directory === '' || is_link($directory)) return self::error('The plugin could not save this action. Try again.');
        if (!is_dir($directory) && !@mkdir($directory, 0700, true) && !is_dir($directory)) return self::error('The plugin could not save this action. Try again.');
        $lockPath = $directory . '/' . $workspaceId . '.' . $kind . '.lock';
        $file = $directory . '/' . $workspaceId . '.' . $kind . '.json';
        if (is_link($lockPath) || is_link($file)) return self::error('The plugin could not save this action. Try again.');

        $oldUmask = umask(0077);
        $lock = @fopen($lockPath, 'c');
        umask($oldUmask);
        if (!is_resource($lock)) return self::error('The plugin could not save this action. Try again.');
        @chmod($lockPath, 0600);

        $deadline = microtime(true) + self::LOCK_WAIT_SECONDS;
        while (!@flock($lock, LOCK_EX | LOCK_NB)) {
            if (microtime(true) >= $deadline) {
                fclose($lock);
                // Another tap acts now. The answer for this one is that nothing more is left to do.
                return ['status' => 'ok', 'result' => $kind === 'stop' ? 'not_running' : 'refused',
                    'message' => $kind === 'stop' ? 'A Stop is already in progress.' : 'Another change is under way. Try again in a moment.',
                    'held' => 0];
            }
            usleep(10000);
        }
        try {
            $saved = self::readResults($file);
            if (isset($saved[$clientRequestId]) && is_array($saved[$clientRequestId])) return $saved[$clientRequestId];
            $result = $action();
            $saved[$clientRequestId] = $result;
            if (count($saved) > self::KEEP_RESULTS) $saved = array_slice($saved, -self::KEEP_RESULTS, null, true);
            $json = json_encode($saved, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            if (is_string($json)) AtomicWriteService::write($file, $json, 0600);
            return $result;
        } finally {
            @flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /** @return array<string,array<string,mixed>> */
    private static function readResults(string $file): array
    {
        if (!is_file($file) || is_link($file) || (int)@filesize($file) > 65536) return [];
        $json = @file_get_contents($file);
        $data = is_string($json) ? json_decode($json, true) : null;
        if (!is_array($data)) return [];
        $out = [];
        foreach ($data as $id => $result) {
            if (is_string($id) && is_array($result)) $out[$id] = $result;
        }
        return $out;
    }

    /** @return array<string,mixed> the binding on success, or ['error' => sentence] */
    private function checkedBinding(string $routeWorkspaceId, string $requestedWorkspaceId, string $conversationId, ?int $revision, ?int $epoch): array
    {
        $changed = 'The conversation changed. Refresh the chat.';
        if ($conversationId === '' || $revision === null || $revision < 1 || $epoch === null || $epoch < 1) {
            return ['error' => 'This workspace is not ready. Refresh the chat.'];
        }
        $binding = $this->bindings->read($routeWorkspaceId, $requestedWorkspaceId, $conversationId, $revision, $epoch, true);
        if (($binding['status'] ?? '') !== 'ok'
            || ($binding['state'] ?? '') !== 'bound'
            || (string)($binding['conversationId'] ?? '') !== $conversationId
            || ($binding['bindingRevision'] ?? null) !== $revision
            || ($binding['runtimeEpoch'] ?? null) !== $epoch) {
            return ['error' => $changed];
        }
        return $binding;
    }

    /** @param array<string,mixed> $binding @return array<string,mixed> */
    private static function channelBinding(array $binding): array
    {
        return [
            'workspaceId' => (string)$binding['workspaceId'],
            'agent' => (string)$binding['agent'],
            'workspacePath' => (string)($binding['workspacePath'] ?? ''),
            'conversationId' => (string)($binding['conversationId'] ?? ''),
            'bindingRevision' => (int)($binding['bindingRevision'] ?? 0),
            'runtimeEpoch' => (int)($binding['runtimeEpoch'] ?? 0),
        ];
    }

    /**
     * The effective chat settings of one workspace, from the trusted protection record (not the fields that the workspace edits).
     * @return array<string,bool>
     */
    private static function effectiveSettings(string $workspaceId): array
    {
        try {
            $record = SpawnService::findRecord($workspaceId) ?? ['id' => $workspaceId];
            return GuardPolicy::effectiveForLaunch($record, ConfigService::getConfig());
        } catch (\Throwable $e) {
            return [];
        }
    }

    private function record(string $title, string $workspaceId, string $detail): void
    {
        try {
            ($this->activityRecorder)($title, $detail, $workspaceId);
        } catch (\Throwable $e) {
            // Activity must not break the action.
        }
    }

    private function nameOf(string $workspaceId): string
    {
        try {
            return self::clean(($this->workspaceName)($workspaceId));
        } catch (\Throwable $e) {
            return $workspaceId;
        }
    }

    /** A name for Activity: masked, one line, bounded. */
    private static function clean(string $text): string
    {
        $text = preg_replace('/[\x00-\x1F\x7F]+/', ' ', $text) ?? '';
        $text = trim(WorkspaceScreenService::mask($text));
        return strlen($text) > 80 ? substr($text, 0, 77) . '...' : $text;
    }

    private static function recordActivity(string $title, string $detail, string $workspaceId): void
    {
        $opId = 'chat_control_' . preg_replace('/[^A-Za-z0-9_.-]/', '_', $workspaceId) . '_' . substr(hash('sha256', $title . microtime(true) . random_int(0, PHP_INT_MAX)), 0, 12);
        ActivityService::register($opId, 'admin', $title, [
            'meta' => ['tool' => 'chat_control', 'kind' => 'record', 'workspaceId' => $workspaceId],
        ]);
        ActivityService::finish($opId, $detail);
    }

    private function isPerson(): bool
    {
        try {
            $actor = ($this->actorLookup)();
            return is_array($actor) && ($actor['type'] ?? '') === 'human';
        } catch (\Throwable $e) {
            return false;
        }
    }

    private static function validRequestId(string $requestId): bool
    {
        return preg_match('/^[A-Za-z0-9_-]{1,64}$/D', $requestId) === 1;
    }

    /** @return array{status:string,message:string} */
    private static function error(string $message): array
    {
        return ['status' => 'error', 'message' => $message];
    }
}
