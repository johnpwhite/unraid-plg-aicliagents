<?php
declare(strict_types=1);

namespace AICliAgents\Services;

use Closure;

/** Keeps person-authored web chat prompts apart from Relay notices. */
final class PersonPromptQueueService
{
    public const MAX_PROMPT_CHARS = 4000;
    public const MAX_PROMPT_BYTES = 16000;
    public const MAX_ITEMS = 20;

    private const FORMAT_VERSION = 2;
    private const MAX_QUEUE_BYTES = 512000;
    private const LOCK_WAIT_SECONDS = 1.0;
    private const ATTEMPT_STALE_SECONDS = 60;
    private const SENT_DEFAULT_TEXT = 'The plugin sent your message to the workspace.';
    private const HELD_REASON_TEXT = 'Held after Stop. Send now or Cancel.';
    private const TYPED_WAITS_TEXT = 'Text is in the workspace input box. Your message is waiting.';
    private const BEHIND_HELD_TEXT = 'Waiting: an earlier message is held after Stop. Send or cancel it first.';
    private const CHANNEL_UNCERTAIN_TEXT = 'Not sure this message arrived. Check the terminal, then send it again or cancel it.';
    private const QUESTION_WAITS_TEXT = 'The agent waits for your answer to its question. Your message goes in after that.';
    private const QUESTION_TERMINAL_TEXT = 'The agent asks a question in the terminal. Answer it there; your message then goes out.';
    private const FILES_AGAIN_TEXT = 'Add the files again, then send the message.';
    private const COMMAND_FILES_TEXT = 'A command cannot take files. Remove the files or the "/".';
    private const LIMIT_WAITS_TEXT = 'The agent is at its usage limit. Your message goes in after it resets.';
    private const SEND_NOW_ORDER_TEXT = 'Send or cancel the message before it first. The messages go in the order you wrote them.';
    private const SEND_NOW_AGENT_TEXT = 'This agent cannot take a message while it works. The message goes in when it is ready.';
    private const UNCERTAIN_BEHIND_TEXT = 'Waits: it is not sure that the message before it arrived. Send that one again or cancel it.';
    private const QUESTIONS_UNREADABLE_TEXT = 'The plugin cannot read the questions of the agent now. The message waits.';
    private const REFUSED_TEXT = 'The agent did not take the message. It waits.';
    private const GOAL_NOT_STARTED_TEXT = 'Goal set. The agent has not started. Send it again to start it.';
    private const EDIT_ARRIVED_TEXT = 'This message had arrived already. Write a new one.';
    /** #1553: how long a message waits while the person changes it. The page asks again every 40 seconds; a page that is gone frees the message. */
    private const EDIT_HOLD_SECONDS = 120;
    private const EDITING_TEXT = 'Waits while you change it.';
    private const EDIT_TOO_LATE_TEXT = 'This message has already gone to the agent, so it cannot be changed. Send a new message with your change.';
    private const EDIT_NOT_SURE_TEXT = 'It is not sure that this message arrived. Cancel it and write a new one.';
    private const GOAL_CLEARED_TEXT = 'Not sent: you cleared the goal after it.';
    private const GOAL_PAUSED_TEXT = 'Not sent: you paused the goal after it.';
    private const GOAL_PAUSED_SET_TEXT = 'Not sent: you paused the goal after it. Send it again when you want it.';
    /** After this many refusals of the channel in a row, the message stops with its cause (a refusal that repeats does not pass). */
    private const MAX_REFUSALS = 5;
    /** #1590: how long the plugin looks for a message that may wait in the terminal box, to press Return on it. Later only Send again does. */
    private const BOX_LOOK_SECONDS = 120;

    /** WEB_CHAT_SEND_WHILE_WORKING.md R7: the agents that take a message while they work. Every other agent waits until it is ready. */
    public const SEND_NOW_AGENTS = ChannelSend::AGENTS;
    /**
     * WEB_CHAT_SEND_WHILE_WORKING.md: the screen reasons that mean only "the agent works" (or "text is in the terminal box") for an agent
     * whose channel does not use the terminal box. With the mode "send at once" they do not hold the message. Claude Code has none:
     * its message goes through the box, which must be empty.
     */
    private const WORKING_REASONS = ['agent-busy', 'turn-active', 'agent-queue'];
    private const BOX_REASONS = ['box-typing', 'selector-cursor', 'task-list-selection', 'unknown-idle-shape', 'typed-input'];
    /** The most messages that one drain call sends (the mode "send at once" sends all that wait, in order). */
    private const MAX_PER_DRAIN = 5;

    private WorkspaceBindingService $bindings;
    /** @var Closure():array<string,mixed> */
    private Closure $actorLookup;
    /** @var Closure(string,string,bool):array<string,mixed> the last value: a /goal command, which may go in while the agent works */
    private Closure $readinessLookup;
    /** @var Closure(string,string,string,int,int,bool):array<string,mixed> */
    private Closure $pastePrompt;
    /** @var Closure(string,string,string,int,int):array<string,mixed> #1590: press Return on a message that already waits in the terminal box */
    private Closure $pressWaiting;
    /** @var Closure():string */
    private Closure $stateDirectory;
    /** @var Closure():?string */
    private Closure $authKeyLookup;
    /** @var Closure(string,string):ChatChannel */
    private Closure $channelLookup;
    private ?WebChatFileService $files;
    /** @var Closure(string,string,string):mixed true or 'here': an open question of this conversation waits; 'unknown': a question that cannot be placed; false: none */
    private Closure $questionLookup;
    /** @var Closure(string):string 'now' or 'wait': the effective setting "When the agent works" of one workspace */
    private Closure $modeLookup;
    /** @var Closure(array<string,mixed>):bool true while the agent of the item is at a usage limit */
    private Closure $limitLookup;
    /** @var Closure(array<string,mixed>,string,bool):?bool true while a turn runs (Claude Code in the mode wait), null when not known; the last value says whether the screen is ready */
    private Closure $workingLookup;

    /** Callbacks keep tests on fixture state and away from live workspaces. */
    public function __construct(
        ?WorkspaceBindingService $bindings = null,
        ?callable $actorLookup = null,
        ?callable $readinessLookup = null,
        ?callable $pastePrompt = null,
        ?callable $stateDirectory = null,
        ?callable $authKeyLookup = null,
        ?callable $channelLookup = null,
        ?WebChatFileService $files = null,
        ?callable $questionLookup = null,
        ?callable $modeLookup = null,
        ?callable $limitLookup = null,
        ?callable $workingLookup = null,
        ?callable $pressWaiting = null
    ) {
        $this->pressWaiting = $pressWaiting !== null
            ? Closure::fromCallable($pressWaiting)
            : static fn(string $agent, string $workspace, string $text, int $revision, int $epoch): array =>
                TmuxService::submitWaitingPersonPrompt($agent, $workspace, $text, $revision, $epoch);
        $this->workingLookup = $workingLookup !== null
            ? Closure::fromCallable($workingLookup)
            : function (array $item, string $workspace, bool $screenReady = false): ?bool {
                $agent = (string)($item["agent"] ?? "");
                $binding = [
                    "workspaceId" => $workspace, "agent" => $agent, "workspacePath" => (string)($item["workspacePath"] ?? ""),
                    "conversationId" => (string)($item["conversationId"] ?? ""), "bindingRevision" => (int)($item["bindingRevision"] ?? 0),
                    "runtimeEpoch" => (int)($item["runtimeEpoch"] ?? 0),
                ];
                return AgentWorkCheck::isWorking(($this->channelLookup)($agent, $workspace), $binding, $agent, $workspace, $screenReady);
            };
        $this->files = $files;
        $this->modeLookup = $modeLookup !== null
            ? Closure::fromCallable($modeLookup)
            : static function (string $workspace): string {
                $record = SpawnService::findRecord($workspace);
                return WorkspaceOverrides::chatSendMode(is_array($record) ? $record : []);
            };
        $this->limitLookup = $limitLookup !== null
            ? Closure::fromCallable($limitLookup)
            : static fn(array $item): bool => self::agentAtLimit($item);
        $this->questionLookup = $questionLookup !== null
            ? Closure::fromCallable($questionLookup)
            : static function (string $workspace, string $conversation = '', string $folder = ''): mixed {
                $scope = Opencode2StallCapture::questionScope($workspace, $conversation, $folder);
                return $scope === 'here' ? true : ($scope === 'unknown' ? 'unknown' : ($scope === 'none' ? false : null));
            };
        // WEB_CHAT_VIEW.md, "Backend: the channel seam" (W2-1): the agent's own channel may deliver before the guarded paste.
        $this->channelLookup = $channelLookup !== null
            ? Closure::fromCallable($channelLookup)
            : static fn(string $agent, string $workspace): ChatChannel => ChatChannels::forWorkspace($workspace, $agent);
        $this->bindings = $bindings ?? new WorkspaceBindingService();
        $this->actorLookup = $actorLookup !== null
            ? Closure::fromCallable($actorLookup)
            : static fn(): array => EventActor::current();
        $this->readinessLookup = $readinessLookup !== null
            ? Closure::fromCallable($readinessLookup)
            : static fn(string $agent, string $workspace, bool $whileWorking = false): array => TmuxService::paneAcceptsInput($agent, $workspace, $whileWorking);
        $this->pastePrompt = $pastePrompt !== null
            ? Closure::fromCallable($pastePrompt)
            : static fn(string $agent, string $workspace, string $text, int $revision, int $epoch, bool $whileWorking = false): array =>
                TmuxService::pastePersonPromptAndConfirm($agent, $workspace, $text, $revision, $epoch, $whileWorking);
        $this->stateDirectory = $stateDirectory !== null
            ? Closure::fromCallable($stateDirectory)
            : static fn(): string => self::queueDirectoryPath();
        $this->authKeyLookup = $authKeyLookup !== null
            ? Closure::fromCallable($authKeyLookup)
            : static fn(): ?string => self::readOrCreateAuthKey();
    }

    /** Add one person-authored prompt, then try the oldest ready prompt once. */
    public function submit(
        string $routeWorkspaceId,
        string $requestedWorkspaceId,
        string $clientRequestId,
        string $text,
        string $expectedConversationId,
        ?int $expectedBindingRevision,
        ?int $expectedRuntimeEpoch,
        array $fileIds = []
    ): array {
        return $this->enqueue($routeWorkspaceId, $requestedWorkspaceId, $clientRequestId, $text, $expectedConversationId, $expectedBindingRevision, $expectedRuntimeEpoch, 'message', $fileIds);
    }

    /**
     * W2-1: add one command that the plugin made for a person's action (for example `/model <id>` after a model change from
     * chat). It uses the same queue, the same readiness gate and the same binding checks as a message. The caller checked the
     * person's setting; the text is never taken from an agent.
     */
    public function submitCommand(
        string $routeWorkspaceId,
        string $requestedWorkspaceId,
        string $clientRequestId,
        string $text,
        string $expectedConversationId,
        ?int $expectedBindingRevision,
        ?int $expectedRuntimeEpoch
    ): array {
        return $this->enqueue($routeWorkspaceId, $requestedWorkspaceId, $clientRequestId, $text, $expectedConversationId, $expectedBindingRevision, $expectedRuntimeEpoch, 'command', []);
    }

    /**
     * #1481: a command without white space at its end. The command list of the page adds a space for an argument, and OpenCode 2 gives
     * "/compact " to the agent as words. Every other text stays as the person wrote it.
     */
    private static function commandText(string $text): string
    {
        // A command behind a leading space or an invisible character (ChatCommandPolicy::isCommand sees it) loses that start, so it runs as a command.
        if (ChatCommandPolicy::isCommand($text)) {
            $bare = preg_replace('/^[\s\p{Z}\p{Cf}\p{Cc}]+/u', '', $text);
            if (is_string($bare) && $bare !== '' && $bare[0] === '/') $text = $bare;
        }
        return preg_match('~^/[A-Za-z][^\r\n]*\s*$~D', $text) === 1 ? rtrim($text) : $text;
    }

    private function enqueue(
        string $routeWorkspaceId,
        string $requestedWorkspaceId,
        string $clientRequestId,
        string $text,
        string $expectedConversationId,
        ?int $expectedBindingRevision,
        ?int $expectedRuntimeEpoch,
        string $kind,
        array $fileIds
    ): array {
        if (!$this->isPerson()) return self::error('Only a person can send a chat message.');
        if (!self::validRequestId($clientRequestId)) return self::error('Refresh chat before sending this message.');
        $text = self::commandText($text);
        $fileIds = array_values($fileIds);
        $hasFiles = $fileIds !== [];
        if ($hasFiles) {
            if ($kind !== 'message' || count($fileIds) > WebChatFileService::MAX_FILES) return self::error(self::FILES_AGAIN_TEXT);
            foreach ($fileIds as $id) {
                if (!is_string($id) || preg_match('/^[a-f0-9]{32}$/D', $id) !== 1) return self::error(self::FILES_AGAIN_TEXT);
            }
            if (ChatCommandPolicy::isCommand($text)) return self::error(self::COMMAND_FILES_TEXT);
        }
        $textError = self::textError($text, $hasFiles);
        if ($textError !== null) return self::error($textError);

        $binding = $this->checkedBinding(
            $routeWorkspaceId,
            $requestedWorkspaceId,
            $expectedConversationId,
            $expectedBindingRevision,
            $expectedRuntimeEpoch
        );
        if (isset($binding['error'])) return self::error((string)$binding['error']);
        // WEB_CHAT_GOAL.md R5, R9: a /goal that this agent cannot take is refused here, in plain words, and nothing is queued.
        $goalError = ChatGoalCommand::check((string)$binding['agent'], $text);
        if ($goalError !== null) return self::error($goalError);
        // The goal goes to the agent as the parser reads it ("/goal clear" for "/Goal Clear"). The goal text itself is not changed.
        $text = ChatGoalCommand::sentText($text, (string)$binding['agent']);

        // #1515: from here on the chat looks for the new conversation, and the next message goes to the terminal that shows it.
        if (preg_match(ConfigService::NEW_CONVERSATION_COMMAND, $text) === 1) {
            ConfigService::markConversationCleared((string)$binding['workspaceId'], (string)$binding['conversationId']);
        }

        // The files of this message are tied to it before it goes into the queue. The same request id gets the same files again.
        $sentFiles = [];
        $freshClaim = false;
        if ($hasFiles) {
            try {
                $claimed = $this->fileService()->claim((string)$binding['workspaceId'], (string)$binding['workspacePath'], $fileIds, $clientRequestId);
            } catch (\Throwable) {
                $claimed = ['ok' => false, 'files' => [], 'message' => self::FILES_AGAIN_TEXT];
            }
            if (empty($claimed['ok'])) return self::error((string)($claimed['message'] ?? self::FILES_AGAIN_TEXT));
            $sentFiles = array_values((array)$claimed['files']);
            $freshClaim = !empty($claimed['fresh']);
        }

        $created = $this->mutate($routeWorkspaceId, function (array &$queue) use (
            $clientRequestId, $text, $binding, $kind, $sentFiles
        ): array {
            foreach ($queue['items'] as $item) {
                if (($item['clientRequestId'] ?? '') !== $clientRequestId) continue;
                // The request is in the queue already: its files stay with it, whatever this call answers.
                if (!hash_equals((string)($item['text'] ?? ''), $text)) {
                    return ['status' => 'error', 'existing' => true, 'message' => 'This message was already sent with different text. Refresh chat before sending it again.'];
                }
                return ['status' => 'ok', 'itemId' => (string)($item['id'] ?? '')];
            }

            self::pruneFinished($queue['items']);
            if (count($queue['items']) >= self::MAX_ITEMS) {
                return ['status' => 'error', 'refused' => true, 'message' => 'The chat queue is full. Wait for a message to finish before you send another.'];
            }

            $id = self::newId();
            $item = [
                'id' => $id,
                'clientRequestId' => $clientRequestId,
                'text' => $text,
                'status' => 'queued',
                'reason' => 'Your message is waiting for a safe time to send.',
                'createdAt' => time(),
                'workspaceId' => (string)$binding['workspaceId'],
                'agent' => (string)$binding['agent'],
                'workspacePath' => (string)$binding['workspacePath'],
                'conversationId' => (string)$binding['conversationId'],
                'bindingRevision' => (int)$binding['bindingRevision'],
                'runtimeEpoch' => (int)$binding['runtimeEpoch'],
            ];
            // Only a command carries a kind, so the saved items of older versions keep the same signature.
            if ($kind === 'command') $item['kind'] = 'command';
            if ($sentFiles !== []) $item['files'] = $sentFiles;
            $auth = $this->itemAuth((string)$binding['workspaceId'], $item);
            if ($auth === null) return ['status' => 'error', 'refused' => true, 'message' => 'The chat queue is not available. Your message was not accepted.'];
            $item['auth'] = $auth;
            // A Clear or a Pause ends the goal rows of this conversation that still wait before it: they must not start later.
            self::endEarlierGoalRows($queue['items'], $item);
            $queue['items'][] = $item;
            return ['status' => 'ok', 'itemId' => $id, '_save' => true];
        });
        if (($created['status'] ?? '') !== 'ok') {
            // The files wait again when the queue refused the message, and when this call made the claim and the queue was busy: then the
            // message is not in the queue. A repeat of an earlier request keeps its claim, because the earlier call may have saved the message.
            if ($hasFiles && (!empty($created['refused']) || ($freshClaim && empty($created['existing'])))) {
                try { $this->fileService()->unclaim((string)$binding['workspaceId'], $clientRequestId); } catch (\Throwable) { /* the wish is kept for the next change of the list */ }
            }
            $error = self::error((string)($created['message'] ?? 'The chat queue is not available. Your message was not accepted.'));
            // A busy queue may have taken the message. The page sends it again with the same request id and gets the same item.
            if (empty($created['refused']) && empty($created['existing'])) $error['retry'] = true;
            return $error;
        }

        // The message is in the queue. From here the answer is never an error: a failed delivery attempt or a busy queue only means the
        // message waits, and the same request id gets the same item again.
        try {
            $this->drainQueue($routeWorkspaceId);
        } catch (\Throwable) {
            // The supervisor and the next poll make the attempt again.
        }
        $result = $this->queueResult($routeWorkspaceId, (string)($created['itemId'] ?? ''), $expectedConversationId);
        if (($result['status'] ?? '') === 'ok') return $result;
        $item = [
            'id' => (string)($created['itemId'] ?? ''),
            'clientRequestId' => $clientRequestId,
            'text' => $text,
            'status' => 'queued',
            'reason' => 'Your message is waiting for a safe time to send.',
            'createdAt' => time(),
            'kind' => $kind === 'command' ? 'command' : 'message',
            'files' => self::publicFiles($sentFiles),
            'waitsFor' => '',
        ];
        return ['status' => 'ok', 'item' => $item, 'items' => [$item]];
    }

    /** Check the current page binding, then make one safe delivery attempt. */
    public function refresh(
        string $routeWorkspaceId,
        string $requestedWorkspaceId,
        string $expectedConversationId,
        ?int $expectedBindingRevision,
        ?int $expectedRuntimeEpoch
    ): array {
        if (!$this->isPerson()) return self::error('Only a person can check chat delivery.');
        $binding = $this->checkedBinding(
            $routeWorkspaceId,
            $requestedWorkspaceId,
            $expectedConversationId,
            $expectedBindingRevision,
            $expectedRuntimeEpoch
        );
        if (isset($binding['error'])) return self::error((string)$binding['error']);

        $this->drainQueue($routeWorkspaceId);
        return $this->queueResult($routeWorkspaceId, '', $expectedConversationId);
    }

    /** Cancel one queued message that is not delivered yet. Person only. */
    public function cancel(
        string $routeWorkspaceId,
        string $requestedWorkspaceId,
        string $itemId,
        string $expectedConversationId,
        ?int $expectedBindingRevision,
        ?int $expectedRuntimeEpoch
    ): array {
        if (!$this->isPerson()) return self::error('Only a person can cancel a chat message.');
        if (!self::validRequestId($itemId) && !preg_match('/^[a-f0-9]{32}$/D', $itemId)) {
            return self::error('This message could not be found. Refresh chat and try again.');
        }
        $binding = $this->checkedBinding(
            $routeWorkspaceId,
            $requestedWorkspaceId,
            $expectedConversationId,
            $expectedBindingRevision,
            $expectedRuntimeEpoch
        );
        if (isset($binding['error'])) return self::error((string)$binding['error']);

        $result = $this->mutate($routeWorkspaceId, static function (array &$queue) use ($itemId): array {
            foreach ($queue['items'] as $index => $item) {
                if (($item['id'] ?? '') !== $itemId) continue;
                $status = (string)($item['status'] ?? '');
                // W2-1: a message that a Stop is holding can be cancelled like a queued one.
                if ($status !== 'queued' && $status !== 'held' && $status !== 'uncertain' && $status !== 'blocked' && $status !== 'cancelled') {
                    return ['status' => 'error', 'message' => 'This message was already sent or is no longer waiting. Refresh chat.'];
                }
                array_splice($queue['items'], $index, 1);
                // The files of a message that did not go out are removed. A message that may have gone out keeps them: the agent can have them.
                $release = (!empty($item['files']) && $status !== 'uncertain') ? (string)($item['clientRequestId'] ?? '') : '';
                return ['status' => 'ok', 'releaseRequestId' => $release, '_save' => true];
            }
            return ['status' => 'error', 'message' => 'This message could not be found. Refresh chat and try again.'];
        });
        if (($result['status'] ?? '') !== 'ok') return self::error((string)($result['message'] ?? 'The chat queue is not available.'));

        if ((string)($result['releaseRequestId'] ?? '') !== '') {
            try { $this->fileService()->release($routeWorkspaceId, (string)$result['releaseRequestId']); } catch (\Throwable) { /* the wish is kept: the next change of the list removes the files */ }
        }
        $this->recordQueueActivity($routeWorkspaceId, 'chat_queue_cancel', 'Queued chat message cancelled', 'A queued chat message was cancelled.');
        return $this->queueResult($routeWorkspaceId, '', $expectedConversationId);
    }

    /**
     * WEB_CHAT_VIEW.md, "Stop" (W2-1): after a Stop, every queued message of the workspace waits as `held`. A held message is never
     * sent by the supervisor or a poll: only release() makes it queued again. Person only. Returns how many messages it held.
     */
    public function holdAfterStop(string $workspaceId): int
    {
        return count($this->holdForStop($workspaceId));
    }

    /**
     * The same hold, for the order "hold first, then press Escape": under the queue lock, each queued message becomes held, so a
     * drain between the key and the hold cannot send one. Returns the ids that THIS call held (an earlier hold stays as it is).
     * @return list<string>
     */
    public function holdForStop(string $workspaceId): array
    {
        if (!$this->isPerson()) return [];
        $result = $this->mutate($workspaceId, static function (array &$queue): array {
            $ids = [];
            foreach ($queue['items'] as &$item) {
                if (($item['status'] ?? '') !== 'queued') continue;
                $item['status'] = 'held';
                $item['heldReason'] = 'stopped';
                $item['reason'] = self::HELD_REASON_TEXT;
                $ids[] = (string)($item['id'] ?? '');
            }
            unset($item);
            return ['status' => 'ok', 'ids' => $ids, '_save' => $ids !== []];
        });
        return array_values(array_filter((array)($result['ids'] ?? []), 'is_string'));
    }

    /**
     * Put back to queued the messages that holdForStop() held, when the Stop did nothing (the agent was not running, waited for an
     * answer, or could not be reached). Only the named ids, and only while they are still held by a Stop. Returns how many.
     * @param list<string> $ids
     */
    public function restoreHeld(string $workspaceId, array $ids): int
    {
        if (!$this->isPerson() || $ids === []) return 0;
        $result = $this->mutate($workspaceId, static function (array &$queue) use ($ids): array {
            $n = 0;
            foreach ($queue['items'] as &$item) {
                if (($item['status'] ?? '') !== 'held' || ($item['heldReason'] ?? '') !== 'stopped' || !in_array((string)($item['id'] ?? ''), $ids, true)) continue;
                $item['status'] = 'queued';
                unset($item['heldReason']);
                $item['reason'] = 'Your message is waiting for a safe time to send.';
                $n++;
            }
            unset($item);
            return ['status' => 'ok', 'restored' => $n, '_save' => $n > 0];
        });
        return (int)($result['restored'] ?? 0);
    }

    /**
     * W2-1: "Send now" on one held message. Only the first held message can be released, so the order of the person's messages
     * is kept (a later one waits behind it). It becomes queued and the queue makes one safe attempt at once. Person only.
     */
    public function release(
        string $routeWorkspaceId,
        string $requestedWorkspaceId,
        string $itemId,
        string $expectedConversationId,
        ?int $expectedBindingRevision,
        ?int $expectedRuntimeEpoch
    ): array {
        if (!$this->isPerson()) return self::error('Only a person can send a held chat message.');
        if (!self::validRequestId($itemId) && !preg_match('/^[a-f0-9]{32}$/D', $itemId)) {
            return self::error('This message could not be found. Refresh chat and try again.');
        }
        $binding = $this->checkedBinding(
            $routeWorkspaceId,
            $requestedWorkspaceId,
            $expectedConversationId,
            $expectedBindingRevision,
            $expectedRuntimeEpoch
        );
        if (isset($binding['error'])) return self::error((string)$binding['error']);

        // Send again on an uncertain message: the agent is asked first (a goal: its goal is read). A message that did arrive is not sent twice.
        if ($this->itemStatus($routeWorkspaceId, $itemId) === 'uncertain') {
            $this->settleUncertain($routeWorkspaceId);
            // #1590: the message can still wait in the terminal box. Return sends it; a second paste would stay behind it.
            if ($this->itemStatus($routeWorkspaceId, $itemId) === 'uncertain') $this->pressReturnOnWaiting($routeWorkspaceId, $itemId);
            if ($this->itemStatus($routeWorkspaceId, $itemId) === 'submitted') return $this->queueResult($routeWorkspaceId, $itemId, $expectedConversationId);
        }
        $result = $this->mutate($routeWorkspaceId, static function (array &$queue) use ($itemId, $binding): array {
            $firstHeld = null;
            $firstWaiting = null;
            foreach ($queue['items'] as $index => $item) {
                $status = (string)($item['status'] ?? '');
                if ($status === 'held' && $firstHeld === null) $firstHeld = $index;
                // Only a message of this conversation and this run is first in line: an old one cannot be sent again.
                if ($firstWaiting === null && in_array($status, ['queued', 'attempting', 'held', 'uncertain'], true) && self::itemMatchesBinding($item, $binding)) $firstWaiting = $index;
            }
            foreach ($queue['items'] as $index => $item) {
                if (($item['id'] ?? '') !== $itemId) continue;
                $status = (string)($item['status'] ?? '');
                if ($status !== 'held' && $status !== 'queued' && $status !== 'uncertain') {
                    return ['status' => 'error', 'message' => 'This message is not waiting. Refresh chat.'];
                }
                // WEB_CHAT_SEND_WHILE_WORKING.md R3: Send now on a waiting (or held) message sends it while the agent works.
                $sendNow = self::canSendNow($item);
                if ($status === 'uncertain') {
                    // Send again: the person saw that the plugin is not sure and chose to send it again. The order of the messages stays.
                    if ($firstWaiting !== $index) return ['status' => 'error', 'message' => self::SEND_NOW_ORDER_TEXT];
                    // OpenCode 2 keeps one message for one id, so it gets the same id. Another agent gets a new id: its first send may have arrived.
                    if ((string)($item['agent'] ?? '') !== 'opencode2') $queue['items'][$index]['sendId'] = bin2hex(random_bytes(16));
                    unset($queue['items'][$index]['refusals']);
                    // The channel is told that this is a second try (Codex: a goal that is set already only starts its turn).
                    $queue['items'][$index]['resent'] = true;
                } elseif ($status === 'held') {
                    if ($firstHeld !== $index) return ['status' => 'error', 'message' => 'Send or cancel the held message before it first. The messages go in the order you wrote them.'];
                } else {
                    if (!$sendNow) return ['status' => 'error', 'message' => self::SEND_NOW_AGENT_TEXT];
                    if ($firstWaiting !== $index) return ['status' => 'error', 'message' => self::SEND_NOW_ORDER_TEXT];
                }
                $queue['items'][$index]['status'] = 'queued';
                unset($queue['items'][$index]['heldReason']);
                if ($sendNow) $queue['items'][$index]['sendNow'] = true;
                $queue['items'][$index]['reason'] = 'Your message is waiting for a safe time to send.';
                return ['status' => 'ok', '_save' => true];
            }
            return ['status' => 'error', 'message' => 'This message could not be found. Refresh chat and try again.'];
        });
        if (($result['status'] ?? '') !== 'ok') return self::error((string)($result['message'] ?? 'The chat queue is not available.'));

        $this->recordQueueActivity($routeWorkspaceId, 'chat_queue_release', 'Chat message sent now', 'A waiting chat message was sent now.');
        $this->drainQueue($routeWorkspaceId);
        return $this->queueResult($routeWorkspaceId, $itemId, $expectedConversationId);
    }

    /** The status of one item of the queue, or '' when it is not there. */
    private function itemStatus(string $workspaceId, string $itemId): string
    {
        $r = $this->mutate($workspaceId, static function (array &$queue) use ($itemId): array {
            foreach ($queue['items'] as $item) {
                if ((string)($item['id'] ?? '') === $itemId) return ['status' => 'ok', 'itemStatus' => (string)($item['status'] ?? '')];
            }
            return ['status' => 'ok', 'itemStatus' => ''];
        });
        return (string)($r['itemStatus'] ?? '');
    }

    /**
     * The page saw the same text of the person in the conversation, so an `uncertain` message did arrive. It becomes `submitted` and stops
     * holding the messages behind it. Only an `uncertain` item changes. Person only.
     */
    public function settleSeen(
        string $routeWorkspaceId,
        string $requestedWorkspaceId,
        string $itemId,
        string $expectedConversationId,
        ?int $expectedBindingRevision,
        ?int $expectedRuntimeEpoch
    ): array {
        if (!$this->isPerson()) return self::error('Only a person can settle a chat message.');
        if (!self::validRequestId($itemId) && !preg_match('/^[a-f0-9]{32}$/D', $itemId)) {
            return self::error('This message could not be found. Refresh chat and try again.');
        }
        $binding = $this->checkedBinding($routeWorkspaceId, $requestedWorkspaceId, $expectedConversationId, $expectedBindingRevision, $expectedRuntimeEpoch);
        if (isset($binding['error'])) return self::error((string)$binding['error']);
        $result = $this->mutate($routeWorkspaceId, static function (array &$queue) use ($itemId): array {
            foreach ($queue['items'] as $index => $item) {
                if (($item['id'] ?? '') !== $itemId) continue;
                if (($item['status'] ?? '') !== 'uncertain') return ['status' => 'ok'];
                $queue['items'][$index]['status'] = 'submitted';
                $queue['items'][$index]['reason'] = 'The plugin sent your message to the workspace.';
                return ['status' => 'ok', '_save' => true];
            }
            return ['status' => 'ok'];
        });
        if (($result['status'] ?? '') !== 'ok') return self::error((string)($result['message'] ?? 'The chat queue is not available.'));
        return $this->queueResult($routeWorkspaceId, $itemId, $expectedConversationId);
    }

    /** #1553: the person opens (on) or closes (off) the edit box of a waiting message. While it is open, the message is not sent. Person only. */
    public function editing(
        string $routeWorkspaceId,
        string $requestedWorkspaceId,
        string $itemId,
        bool $on,
        string $expectedConversationId,
        ?int $expectedBindingRevision,
        ?int $expectedRuntimeEpoch
    ): array {
        if (!$this->isPerson()) return self::error('Only a person can edit a chat message.');
        if (!self::validRequestId($itemId) && !preg_match('/^[a-f0-9]{32}$/D', $itemId)) {
            return self::error('This message could not be found. Refresh chat and try again.');
        }
        $binding = $this->checkedBinding($routeWorkspaceId, $requestedWorkspaceId, $expectedConversationId, $expectedBindingRevision, $expectedRuntimeEpoch);
        if (isset($binding['error'])) return self::error((string)$binding['error']);
        $result = $this->mutate($routeWorkspaceId, static function (array &$queue) use ($itemId, $on): array {
            foreach ($queue['items'] as $index => $item) {
                if (($item['id'] ?? '') !== $itemId) continue;
                if (!$on) {
                    if (!isset($item['editUntil'])) return ['status' => 'ok'];
                    unset($queue['items'][$index]['editUntil']);
                    $queue['items'][$index]['reason'] = 'Your message is waiting for a safe time to send.';
                    return ['status' => 'ok', '_save' => true];
                }
                // An attempt that runs cannot be called back: the person must know it before they type.
                if (($item['status'] ?? '') !== 'queued') return ['status' => 'error', 'message' => self::EDIT_TOO_LATE_TEXT];
                $queue['items'][$index]['editUntil'] = time() + self::EDIT_HOLD_SECONDS;
                $queue['items'][$index]['reason'] = self::EDITING_TEXT;
                return ['status' => 'ok', '_save' => true];
            }
            return ['status' => 'error', 'message' => self::EDIT_TOO_LATE_TEXT];
        });
        if (($result['status'] ?? '') !== 'ok') return self::error((string)($result['message'] ?? 'The chat queue is not available.'));
        return $this->queueResult($routeWorkspaceId, '', $expectedConversationId);
    }

    /** Does the person change this message now? A time further away than one hold is not ours and holds nothing. */
    private static function isBeingEdited(array $item): bool
    {
        $until = $item['editUntil'] ?? null;
        return is_int($until) && $until > time() && $until <= time() + self::EDIT_HOLD_SECONDS;
    }

    /** Edit one queued message that is not delivered yet. Person only. */
    public function edit(
        string $routeWorkspaceId,
        string $requestedWorkspaceId,
        string $itemId,
        string $text,
        string $expectedConversationId,
        ?int $expectedBindingRevision,
        ?int $expectedRuntimeEpoch
    ): array {
        if (!$this->isPerson()) return self::error('Only a person can edit a chat message.');
        if (!self::validRequestId($itemId) && !preg_match('/^[a-f0-9]{32}$/D', $itemId)) {
            return self::error('This message could not be found. Refresh chat and try again.');
        }
        $text = self::commandText($text);
        // An empty text is allowed only for a message with files. The saved item decides, inside the lock.
        $textError = self::textError($text, true);
        if ($textError !== null) return self::error($textError);
        $binding = $this->checkedBinding(
            $routeWorkspaceId,
            $requestedWorkspaceId,
            $expectedConversationId,
            $expectedBindingRevision,
            $expectedRuntimeEpoch
        );
        if (isset($binding['error'])) return self::error((string)$binding['error']);
        $goalError = ChatGoalCommand::check((string)$binding['agent'], $text);
        if ($goalError !== null) return self::error($goalError);
        $text = ChatGoalCommand::sentText($text, (string)$binding['agent']);

        // A message that had an attempt keeps its send id, and the agent may keep the first words for it (OpenCode 2 returns the first item for
        // the same id). So the agent is asked first, outside the lock: arrived = settle it and refuse the edit; not arrived = a new id; not known = refuse.
        $snap = $this->mutate($routeWorkspaceId, static function (array &$queue) use ($itemId): array {
            foreach ($queue['items'] as $item) {
                if (($item['id'] ?? '') === $itemId) return ['status' => 'ok', 'item' => $item];
            }
            return ['status' => 'ok', 'item' => null];
        });
        $before = is_array($snap['item'] ?? null) ? $snap['item'] : null;
        $tried = $before !== null && (string)($before['status'] ?? '') === 'queued' && (string)($before['sendId'] ?? '') !== '' && ($before['kind'] ?? '') !== 'command';
        $arrived = $tried ? $this->askWasSent($routeWorkspaceId, $before) : null;
        $askedId = $tried ? (string)$before['sendId'] : '';

        $result = $this->mutate($routeWorkspaceId, static function (array &$queue) use ($itemId, $text, $tried, $arrived, $askedId): array {
            foreach ($queue['items'] as $index => $item) {
                if (($item['id'] ?? '') !== $itemId) continue;
                $status = (string)($item['status'] ?? '');
                if ($status !== 'queued') {
                    return ['status' => 'error', 'message' => 'This message was already sent or is no longer waiting. Refresh chat.'];
                }
                // A command that the plugin made (for example /model <id>) is not a message of the person: it cannot be edited.
                if (($item['kind'] ?? '') === 'command') {
                    return ['status' => 'error', 'message' => 'A command cannot be changed. Cancel it and send a new one.'];
                }
                if ($tried) {
                    if ((string)($item['sendId'] ?? '') !== $askedId) return ['status' => 'error', 'message' => 'This message changed while it was checked. Refresh chat.'];
                    if ($arrived === true) {
                        $queue['items'][$index]['status'] = 'submitted';
                        $queue['items'][$index]['reason'] = self::SENT_DEFAULT_TEXT;
                        unset($queue['items'][$index]['sendNow'], $queue['items'][$index]['resent']);
                        return ['status' => 'error', 'message' => self::EDIT_ARRIVED_TEXT, '_save' => true];
                    }
                    if ($arrived === null) return ['status' => 'error', 'message' => self::EDIT_NOT_SURE_TEXT];
                    // It did not arrive: the new words get a new message id, or OpenCode 2 would give back the old item.
                    $queue['items'][$index]['sendId'] = (string)($item['agent'] ?? '') === 'opencode2' ? Opencode2ChatChannel::newMessageId() : bin2hex(random_bytes(16));
                }
                if (trim($text) === '' && empty($item['files'])) {
                    return ['status' => 'error', 'message' => 'Enter a message before you send it.'];
                }
                if (!empty($item['files']) && ChatCommandPolicy::isCommand($text)) {
                    return ['status' => 'error', 'message' => self::COMMAND_FILES_TEXT];
                }
                $queue['items'][$index]['text'] = $text;
                unset($queue['items'][$index]['editUntil']);
                $queue['items'][$index]['reason'] = 'Your message is waiting for a safe time to send.';
                return ['status' => 'ok', '_save' => true];
            }
            return ['status' => 'error', 'message' => 'This message could not be found. Refresh chat and try again.'];
        });
        if (($result['status'] ?? '') !== 'ok') return self::error((string)($result['message'] ?? 'The chat queue is not available.'));

        $this->recordQueueActivity($routeWorkspaceId, 'chat_queue_edit', 'Queued chat message changed', 'A queued chat message was changed.');
        return $this->queueResult($routeWorkspaceId, '', $expectedConversationId);
    }

    /** Record a person queue action in the Activity log. Never include prompt text. */
    private function recordQueueActivity(string $workspaceId, string $tool, string $title, string $result): void
    {
        try {
            $opId = 'chat_queue_' . preg_replace('/[^A-Za-z0-9_.-]/', '_', $workspaceId) . '_' . substr(hash('sha256', $tool . ':' . microtime(true) . ':' . random_int(0, PHP_INT_MAX)), 0, 12);
            ActivityService::register($opId, 'admin', $title, [
                'meta' => ['tool' => $tool, 'kind' => 'record', 'workspaceId' => $workspaceId],
            ]);
            ActivityService::finish($opId, $result);
        } catch (\Throwable) {
            // Activity tracking must not break the queue action.
        }
    }

    /** Drain pending queues from the supervisor. This entry point is system-only. */
    public function drainAllPending(): array
    {
        // WEB_CHAT_VIEW.md: the switch "Chat view" is off, so no queued chat message is typed (the queue is kept).
        if (!FeatureSwitches::enabled('webchat')) {
            return ['status' => 'off', 'checked' => 0];
        }
        try {
            $actor = ($this->actorLookup)();
        } catch (\Throwable) {
            return ['status' => 'refused', 'checked' => 0];
        }
        if (!is_array($actor) || ($actor['type'] ?? '') !== 'system') {
            return ['status' => 'refused', 'checked' => 0];
        }
        try {
            $directory = rtrim((string)($this->stateDirectory)(), '/');
        } catch (\Throwable) {
            return ['status' => 'unavailable', 'checked' => 0];
        }
        $pendingDir = $directory . '/pending';
        if ($directory === '' || is_link($directory) || is_link($pendingDir) || !is_dir($pendingDir)) {
            return ['status' => 'ok', 'checked' => 0];
        }
        $checked = 0;
        foreach (glob($pendingDir . '/*.work') ?: [] as $marker) {
            if (is_link($marker) || !is_file($marker)) continue;
            $workspaceId = basename($marker, '.work');
            if (!self::validWorkspaceId($workspaceId)) continue;
            $this->drainQueue($workspaceId);
            $checked++;
        }
        return ['status' => 'ok', 'checked' => $checked];
    }

    /** Confirm the route and all three saved binding values before a send. */
    private function checkedBinding(
        string $routeWorkspaceId,
        string $requestedWorkspaceId,
        string $expectedConversationId,
        ?int $expectedBindingRevision,
        ?int $expectedRuntimeEpoch
    ): array {
        if ($expectedConversationId === '' || $expectedBindingRevision === null || $expectedBindingRevision < 1
            || $expectedRuntimeEpoch === null || $expectedRuntimeEpoch < 1) {
            return ['error' => 'This workspace is not ready. Refresh chat before sending a message.'];
        }
        $binding = $this->bindings->read(
            $routeWorkspaceId,
            $requestedWorkspaceId,
            $expectedConversationId,
            $expectedBindingRevision,
            $expectedRuntimeEpoch
        );
        if (($binding['status'] ?? '') !== 'ok') {
            return ['error' => (string)($binding['reason'] ?? 'This workspace is not available. Refresh chat before sending a message.')];
        }
        if (($binding['state'] ?? '') !== 'bound'
            || (string)($binding['conversationId'] ?? '') !== $expectedConversationId
            || ($binding['bindingRevision'] ?? null) !== $expectedBindingRevision
            || ($binding['runtimeEpoch'] ?? null) !== $expectedRuntimeEpoch) {
            return ['error' => 'The conversation changed. Refresh chat before sending a message.'];
        }
        return $binding;
    }

    /**
     * An `uncertain` delivery is never retried. When the channel of the agent can say whether the message arrived (a method
     * `wasSent(binding, clientMessageId)`, checked with method_exists so this class does not depend on it), the next pass asks it
     * and marks the message submitted on true. Otherwise the message stays uncertain.
     */
    private function settleUncertain(string $workspaceId): void
    {
        // Only a message of the current conversation and run is asked about: for an old one the answer could only be wrong (the person can still cancel it).
        $current = $this->bindings->read($workspaceId, $workspaceId);
        $snapshot = $this->mutate($workspaceId, static function (array &$queue) use ($current): array {
            $out = [];
            foreach ($queue['items'] as $item) {
                if (($item['status'] ?? '') === 'uncertain' && self::itemMatchesBinding($item, $current)) $out[] = $item;
            }
            return ['status' => 'ok', 'items' => $out];
        });
        $confirmed = [];
        $notStarted = [];
        foreach ((array)($snapshot['items'] ?? []) as $item) {
            if (!is_array($item)) continue;
            $sent = $this->askWasSent($workspaceId, $item);
            if ($sent === true) $confirmed[] = (string)($item['id'] ?? '');
            // Codex: the goal is set, but no turn runs and the turn start is not in the thread. It is not "sent": Send again starts the turn.
            elseif ($sent === false && (string)($item['agent'] ?? '') === 'codex-cli' && self::goalSub($item) === 'set') $notStarted[] = (string)($item['id'] ?? '');
        }
        if ($confirmed === [] && $notStarted === []) return;
        $this->mutate($workspaceId, static function (array &$queue) use ($confirmed, $notStarted): array {
            $n = 0;
            foreach ($queue['items'] as &$item) {
                if (($item['status'] ?? '') !== 'uncertain') continue;
                $id = (string)($item['id'] ?? '');
                if (in_array($id, $confirmed, true)) {
                    $item['status'] = 'submitted';
                    $item['reason'] = 'The plugin sent your message to the workspace.';
                    $n++;
                } elseif (in_array($id, $notStarted, true) && ($item['reason'] ?? '') !== self::GOAL_NOT_STARTED_TEXT) {
                    $item['reason'] = self::GOAL_NOT_STARTED_TEXT;
                    $n++;
                }
            }
            unset($item);
            return ['status' => 'ok', '_save' => $n > 0];
        });
    }

    /**
     * #1590: a send that is not sure can leave the message in the terminal box, with no Return (the agent drew its box too late). While the
     * box holds exactly this message, a Return can only send it. A pass of the page or of the supervisor looks for BOX_LOOK_SECONDS after the
     * paste; Send again ($itemId) looks at any time. Nothing is pasted here.
     */
    private function pressReturnOnWaiting(string $workspaceId, string $itemId = ''): void
    {
        $current = $this->bindings->read($workspaceId, $workspaceId);
        $now = time();
        $found = $this->mutate($workspaceId, static function (array &$queue) use ($current, $itemId, $now): array {
            $changed = false;
            $hit = null;
            foreach ($queue['items'] as &$item) {
                if (isset($item['boxUntil']) && (($item['status'] ?? '') !== 'uncertain' || (int)$item['boxUntil'] < $now)) {
                    unset($item['boxUntil']);
                    $changed = true;
                }
                if ($hit !== null || ($item['status'] ?? '') !== 'uncertain' || !self::itemMatchesBinding($item, $current)) continue;
                if ($itemId !== '' ? (string)($item['id'] ?? '') === $itemId : isset($item['boxUntil'])) $hit = $item;
            }
            unset($item);
            return ['status' => 'ok', 'item' => $hit, '_save' => $changed];
        });
        $item = is_array($found['item'] ?? null) ? $found['item'] : null;
        if ($item === null) return;
        $text = (string)$item['text'];
        if (is_array($item['files'] ?? null) && $item['files'] !== []) {
            try {
                $block = $this->fileService()->block((string)$item['workspacePath'], $item['files']);
            } catch (\Throwable) {
                return;
            }
            $text = $text === '' ? $block : $text . "\n\n" . $block;
        }
        try {
            $result = ($this->pressWaiting)((string)$item['agent'], $workspaceId, $text, (int)$item['bindingRevision'], (int)$item['runtimeEpoch']);
        } catch (\Throwable) {
            return;
        }
        if (($result['status'] ?? '') !== 'ok' || ($result['confirmed'] ?? null) !== true) return;
        $id = (string)$item['id'];
        $this->mutate($workspaceId, static function (array &$queue) use ($id): array {
            foreach ($queue['items'] as $index => $row) {
                if ((string)($row['id'] ?? '') !== $id || ($row['status'] ?? '') !== 'uncertain') continue;
                $queue['items'][$index]['status'] = 'submitted';
                $queue['items'][$index]['reason'] = 'The plugin sent your message to the workspace.';
                unset($queue['items'][$index]['boxUntil']);
                return ['status' => 'ok', '_save' => true];
            }
            return ['status' => 'ok'];
        });
    }

    /**
     * Ask the channel of the agent whether the message of this item arrived (the id that went out to the agent: the saved send id, else the
     * id of the item). True: it arrived. False: it did not. Null: nobody can tell.
     * @param array<string,mixed> $item
     */
    private function askWasSent(string $workspaceId, array $item): ?bool
    {
        try {
            $channel = ($this->channelLookup)((string)($item['agent'] ?? ''), $workspaceId);
            if (!is_object($channel) || !method_exists($channel, 'wasSent')) return null;
            $sent = $channel->wasSent([
                'workspaceId' => $workspaceId,
                'agent' => (string)($item['agent'] ?? ''),
                'workspacePath' => (string)($item['workspacePath'] ?? ''),
                'conversationId' => (string)($item['conversationId'] ?? ''),
                'bindingRevision' => (int)($item['bindingRevision'] ?? 0),
                'runtimeEpoch' => (int)($item['runtimeEpoch'] ?? 0),
            ], (string)(($item['sendId'] ?? '') !== '' ? $item['sendId'] : ($item['id'] ?? '')), (string)($item['text'] ?? ''));
            return is_bool($sent) ? $sent : null;
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Send the waiting messages. In the mode "send at once" all of them go, in their order, up to MAX_PER_DRAIN in one call: after a
     * message that went out at once, the next one is looked at. Any other result (a hold, a wait, an uncertain answer) ends the call.
     */
    private function drainQueue(string $workspaceId): void
    {
        for ($i = 0; $i < self::MAX_PER_DRAIN; $i++) {
            if (!$this->drainOne($workspaceId)) return;
        }
    }

    /**
     * Reserve one queued prompt, send it, and save the result. True only when a message went out in the mode "send at once", so the
     * caller may look at the next one. A message that waits for the agent goes alone, as before.
     */
    private function drainOne(string $workspaceId): bool
    {
        $this->settleUncertain($workspaceId);
        $this->pressReturnOnWaiting($workspaceId);
        $sentNow = false;
        // Step 1, under the lock: old attempts, blocked messages and the next message. No request to the agent runs here.
        $pick = $this->mutate($workspaceId, function (array &$queue) use ($workspaceId): array {
            $changed = false;
            $now = time();
            foreach ($queue['items'] as &$item) {
                if (($item['status'] ?? '') === 'attempting'
                    && $now - (int)($item['attemptStartedAt'] ?? $now) >= self::ATTEMPT_STALE_SECONDS) {
                    $item['status'] = 'uncertain';
                    $item['reason'] = self::uncertainReason();
                    $changed = true;
                }
            }
            unset($item);

            foreach ($queue['items'] as $item) {
                if (($item['status'] ?? '') === 'attempting') {
                    return ['status' => 'ok', 'candidate' => null, '_save' => $changed];
                }
            }

            $current = $this->bindings->read($workspaceId, $workspaceId);
            $candidateIndex = self::firstCandidate($queue, $current, true, $changed);
            if ($candidateIndex === null) return ['status' => 'ok', 'candidate' => null, '_save' => $changed];
            return ['status' => 'ok', 'candidate' => $queue['items'][$candidateIndex], '_save' => $changed];
        });
        $candidate = is_array($pick['candidate'] ?? null) ? $pick['candidate'] : null;
        if ($candidate === null) return false;

        // Step 2, without the lock: the two slow requests (the screen, and the questions of the agent). A request of the agent can
        // take seconds, and the page and the supervisor read the same queue.
        // WEB_CHAT_GOAL.md R4: a /goal command is not held for "the agent works" (OpenCode 2 reads its box itself; Claude Code is ready while it works).
        $isGoal = ChatGoalCommand::isGoal((string)($candidate['text'] ?? '')) && ChatGoalCommand::supports((string)$candidate['agent']);
        $ready = ($this->readinessLookup)((string)$candidate['agent'], $workspaceId, $isGoal);
        $isReady = is_array($ready) && ($ready['ready'] ?? false) === true;
        $code = is_array($ready) ? (string)($ready['reason'] ?? '') : '';
        // WEB_CHAT_SEND_WHILE_WORKING.md: the mode "send at once" (or Send now on this message) lets the agent's own channel take the
        // message while the agent works. The reasons that mean only "it works" (and, for OpenCode 2, "text is in the terminal box")
        // then do not hold the message. Every other reason holds it as before. `$channelOnly` means: only the channel may send it.
        $wantNow = $this->wantsNow($candidate, $workspaceId);
        $channelOnly = !$isReady && $wantNow && in_array($code, self::channelBypassReasons((string)$candidate['agent']), true);
        // Codex takes a goal through its app-server, so "the agent works" does not hold it. A question, a menu or text in the box still do.
        if (!$isReady && !$channelOnly && $isGoal && (string)$candidate['agent'] === 'codex-cli' && in_array($code, self::WORKING_REASONS, true)) $channelOnly = true;
        $notReadyReason = ($isReady || $channelOnly) ? '' : self::readinessReason($code);
        // WEB_CHAT_QUESTIONS.md, "The message queue": an open question of this conversation keeps the message queued, whatever the screen
        // says. A busy turn is the one case where such a question can be open too, so it is looked at then.
        $scope = ($isReady || $channelOnly || $code === 'agent-busy') ? $this->questionScope($candidate) : 'none';
        $holdReason = $notReadyReason;
        if ($scope === 'here') $holdReason = self::readinessReason('opencode-question');
        elseif ($scope === 'unknown') $holdReason = self::readinessReason('opencode-question-terminal');
        // A list of questions that cannot be read is not "no question": a message for a working agent waits.
        elseif ($scope === 'unreadable' && ($channelOnly || $isGoal)) $holdReason = self::QUESTIONS_UNREADABLE_TEXT;
        // A usage limit keeps the message: a turn that starts now fails at once. Every message that may go by the channel of the agent looks,
        // also when the screen says ready (a ready OpenCode 2 agent goes by the prompt route, with no other check).
        elseif ($this->limitHoldsMessage($candidate, $isReady || $channelOnly)) $holdReason = self::LIMIT_WAITS_TEXT;
        // The mode wait: the screen of Claude Code says ready while it works, so the events of the agent decide. An unknown answer sends as before.
        elseif ($isReady && !$wantNow && !$isGoal && (string)$candidate["agent"] === "claude-code" && $this->queueMode($workspaceId) === "wait"
            && ($candidate["sendNow"] ?? false) !== true && $this->agentWorks($candidate, $workspaceId, true) === true) {
            $holdReason = self::readinessReason("agent-busy");
        }

        // Step 3, under the lock again: the message must still be the next one, and still queued.
        $candidateId = (string)($candidate['id'] ?? '');
        $reservation = $this->mutate($workspaceId, function (array &$queue) use ($workspaceId, $candidateId, $holdReason): array {
            foreach ($queue['items'] as $item) {
                if (($item['status'] ?? '') === 'attempting') return ['status' => 'ok', 'attemptId' => null];
            }
            $changed = false;
            $current = $this->bindings->read($workspaceId, $workspaceId);
            $candidateIndex = self::firstCandidate($queue, $current, true, $changed);
            if ($candidateIndex === null || (string)($queue['items'][$candidateIndex]['id'] ?? '') !== $candidateId) {
                return ['status' => 'ok', 'attemptId' => null, '_save' => $changed];
            }
            if ($holdReason !== '') {
                if (($queue['items'][$candidateIndex]['reason'] ?? '') !== $holdReason) {
                    $queue['items'][$candidateIndex]['reason'] = $holdReason;
                    $changed = true;
                }
                return ['status' => 'ok', 'attemptId' => null, '_save' => $changed];
            }
            $attemptId = self::newId();
            // The id that goes out to the agent is made once and saved before the first send, so a repeat after a lost answer uses the same id.
            if ((string)($queue['items'][$candidateIndex]['sendId'] ?? '') === '') {
                $queue['items'][$candidateIndex]['sendId'] = (string)($queue['items'][$candidateIndex]['agent'] ?? '') === 'opencode2'
                    ? Opencode2ChatChannel::newMessageId() : (string)($queue['items'][$candidateIndex]['id'] ?? '');
            }
            $queue['items'][$candidateIndex]['status'] = 'attempting';
            $queue['items'][$candidateIndex]['attemptId'] = $attemptId;
            $queue['items'][$candidateIndex]['attemptStartedAt'] = time();
            $queue['items'][$candidateIndex]['reason'] = 'The plugin is sending your message.';
            return ['status' => 'ok', 'attemptId' => $attemptId, 'item' => $queue['items'][$candidateIndex], '_save' => true];
        });

        $attemptId = is_string($reservation['attemptId'] ?? null) ? $reservation['attemptId'] : '';
        if ($attemptId === '' || !is_array($reservation['item'] ?? null)) return false;

        // Re-read the binding after reserving the item and immediately before paste.
        // The queue lock cannot also lock the workspace binding store.
        $current = $this->bindings->read($workspaceId, $workspaceId);
        if (!self::itemMatchesBinding($reservation['item'], $current)) {
            $reason = self::bindingChangeReason($reservation['item'], $current);
            $this->mutate($workspaceId, static function (array &$queue) use ($attemptId, $reason): array {
                foreach ($queue['items'] as &$item) {
                    if (($item['attemptId'] ?? '') !== $attemptId) continue;
                    $item['status'] = 'blocked';
                    $item['reason'] = $reason;
                    unset($item['attemptId'], $item['attemptStartedAt']);
                    unset($item);
                    return ['status' => 'ok', '_save' => true];
                }
                unset($item);
                return ['status' => 'ok'];
            });
            return false;
        }

        // The text that goes out. A message with files gets the block at its end. The saved item keeps the words of the person only.
        $sendItem = $reservation['item'];
        $sendText = (string)$sendItem['text'];
        $gate = null;
        if (is_array($sendItem['files'] ?? null) && $sendItem['files'] !== []) {
            $folder = (string)$sendItem['workspacePath'];
            $missing = null;
            try {
                $missing = $this->fileService()->missing($folder, $sendItem['files']);
                $block = $this->fileService()->block($folder, $sendItem['files']);
            } catch (\Throwable) {
                $block = '';
                $missing = 'a file';
            }
            if ($missing !== null) {
                $gate = ['status' => 'blocked_by_channel', 'message' => 'Not sent: ' . $missing . ' is no longer on the server. Cancel this message, then add the file again.'];
            } else {
                $sendText = $sendText === '' ? $block : $sendText . "\n\n" . $block;
                $sendItem['text'] = $sendText;
                $withPaths = [];
                foreach ($sendItem['files'] as $file) {
                    if (is_array($file)) $withPaths[] = $file + ['path' => rtrim($folder, '/') . '/' . WebChatFileService::FOLDER . '/' . (string)($file['stored'] ?? '')];
                }
                $sendItem['files'] = $withPaths;
            }
        }
        // The last look before the delivery: a question can open while the binding is checked.
        if ($gate === null) {
            $last = $this->questionScope($reservation['item']);
            if ($last === 'here') $gate = ['status' => 'deferred', 'reason' => 'opencode-question'];
            elseif ($last === 'unknown') $gate = ['status' => 'deferred', 'reason' => 'opencode-question-terminal'];
            elseif ($last === 'unreadable' && (($wantNow && !$isReady) || $isGoal)) $gate = ['status' => 'deferred', 'reason' => 'questions-unreadable'];
        }

        // WEB_CHAT_VIEW.md, "Backend: the channel seam" (W2-1): the agent's own channel gets the first try, under the same
        // reservation and after the same binding check. `supported: false` means the guarded paste of today. An answer of
        // `uncertain` is never retried, as for the paste.
        $delivery = ['supported' => false];
        $pasted = false;
        // The channel may take the message in the middle of a turn only in the mode "send at once" (or after Send now).
        $sendItem['whileWorking'] = $wantNow;
        try {
            $channel = ($this->channelLookup)((string)$reservation['item']['agent'], $workspaceId);
        } catch (\Throwable) {
            $channel = null;
        }
        if ($gate === null && $channel instanceof ChatChannel) {
            $delivery = ChannelSend::deliver($channel, [
                'workspaceId' => $workspaceId,
                'agent' => (string)$reservation['item']['agent'],
                'workspacePath' => (string)$reservation['item']['workspacePath'],
                'conversationId' => (string)$reservation['item']['conversationId'],
                'bindingRevision' => (int)$reservation['item']['bindingRevision'],
                'runtimeEpoch' => (int)$reservation['item']['runtimeEpoch'],
            ], $sendItem);
        }

        if ($gate !== null) {
            $result = $gate;
        } elseif (is_array($delivery) && ($delivery['supported'] ?? false) === true) {
            $answer = (string)($delivery['result'] ?? '');
            if ($answer === 'submitted') $result = ['status' => 'ok', 'confirmed' => true, 'note' => trim((string)($delivery['note'] ?? ''))];
            elseif ($answer === 'not_ready') $result = ['status' => 'deferred', 'reason' => (string)($delivery['reason'] ?? 'agent-busy')];
            // W2-3: the conversation changed. The channel's own text stops the item for good: no retry and no paste.
            elseif ($answer === 'blocked') $result = ['status' => 'blocked_by_channel', 'message' => trim((string)($delivery['message'] ?? ''))];
            else $result = ['status' => 'uncertain', 'reason' => 'channel', 'text' => ($delivery['ownWords'] ?? false) === true ? trim((string)($delivery['message'] ?? '')) : ''];
        } elseif ($channelOnly) {
            // The channel has no way for this agent now (no server, no app-server, an old server). The guarded paste is never used while
            // the screen says "not ready": the message waits for the reason that the screen gave.
            $result = ['status' => 'deferred', 'reason' => $code];
        } else {
            $pasted = true;
            try {
                $result = ($this->pastePrompt)(
                    (string)$reservation['item']['agent'],
                    $workspaceId,
                    $sendText,
                    (int)$reservation['item']['bindingRevision'],
                    (int)$reservation['item']['runtimeEpoch'],
                    $isGoal
                );
            } catch (\Throwable) {
                $result = ['status' => 'uncertain'];
            }
        }

        $this->mutate($workspaceId, function (array &$queue) use ($attemptId, $result, $pasted): array {
            foreach ($queue['items'] as &$item) {
                if (($item['attemptId'] ?? '') !== $attemptId) continue;
                if (($result['status'] ?? '') === 'deferred' && (string)($result['reason'] ?? '') === 'channel-refused'
                    && (int)($item['refusals'] ?? 0) + 1 >= self::MAX_REFUSALS) {
                    // A refusal that comes again and again does not pass by waiting: the message stops with its cause.
                    $item['status'] = 'blocked';
                    $item['reason'] = 'Not sent: the agent refused this message ' . self::MAX_REFUSALS . ' times. Cancel it, then send it again or write it in the terminal.';
                    unset($item['refusals']);
                } elseif (($result['status'] ?? '') === 'deferred') {
                    $item['status'] = 'queued';
                    $item['reason'] = self::readinessReason((string)($result['reason'] ?? ''));
                    if ((string)($result['reason'] ?? '') === 'channel-refused') $item['refusals'] = (int)($item['refusals'] ?? 0) + 1;
                } elseif (($result['status'] ?? '') === 'blocked_by_channel') {
                    $item['status'] = 'blocked';
                    $item['reason'] = (string)($result['message'] ?? '') !== '' ? (string)$result['message']
                        : 'Not sent: the conversation changed. Refresh chat before sending it again.';
                } elseif (($result['status'] ?? '') === 'not_sent') {
                    $item['status'] = 'queued';
                    $item['reason'] = 'The plugin did not paste the message. It is still waiting.';
                } elseif (($result['status'] ?? '') === 'changed') {
                    $item['status'] = 'blocked';
                    $item['reason'] = 'Not sent: the conversation changed. Refresh chat before sending it again.';
                } elseif (($result['status'] ?? '') === 'ok' && ($result['confirmed'] ?? null) === true) {
                    $item['status'] = 'submitted';
                    // WEB_CHAT_GOAL.md R7: a channel may say in plain words what it did ("Goal paused").
                    $note = (string)($result['note'] ?? '');
                    $item['reason'] = $note !== '' ? $note : 'The plugin sent your message to the workspace.';
                } else {
                    $item['status'] = 'uncertain';
                    // A channel may say in its own words what it is not sure about (a goal that was set, but a turn that is not confirmed).
                    $item['reason'] = (string)($result['text'] ?? '') !== '' ? (string)$result['text'] : self::uncertainReason((string)($result['reason'] ?? ''));
                    if ($pasted) $item['boxUntil'] = time() + self::BOX_LOOK_SECONDS;
                }
                unset($item['attemptId'], $item['attemptStartedAt']);
                // Send now was for one attempt that went out. A message that waits again keeps it.
                if ($item['status'] !== 'queued') unset($item['sendNow']);
                if ($item['status'] === 'submitted') unset($item['refusals'], $item['resent']);
                return ['status' => 'ok', '_save' => true];
            }
            unset($item);
            return ['status' => 'ok'];
        });
        $sentNow = $wantNow && ($result['status'] ?? '') === 'ok' && ($result['confirmed'] ?? null) === true;
        return $sentNow;
    }

    /**
     * WEB_CHAT_SEND_WHILE_WORKING.md: may this message go to the agent while it works? Only a message (never a command, and never a
     * text that starts with "/") of an agent in SEND_NOW_AGENTS, and only when the person chose "Send at once" for the workspace or
     * pressed Send now on this message.
     * @param array<string,mixed> $item
     */
    private function wantsNow(array $item, string $workspaceId): bool
    {
        // A goal never waits for "the agent works", so Send now changes nothing about how it goes: it only makes a new try.
        if (!self::canSendNow($item) || self::goalSub($item) !== '') return false;
        if (($item['sendNow'] ?? false) === true) return true;
        return $this->queueMode($workspaceId) === 'now';
    }

    /** @param array<string,mixed> $item */
    private function agentWorks(array $item, string $workspaceId, bool $screenReady = false): ?bool
    {
        try {
            $r = ($this->workingLookup)($item, $workspaceId, $screenReady);
            return is_bool($r) ? $r : null;
        } catch (\Throwable) {
            return null;
        }
    }

    /** @param array<string,mixed> $item */
    private static function canSendNow(array $item): bool
    {
        // A goal that waits has Send now too (the agent must be one that takes a message while it works).
        if (self::goalSub($item) !== '') return in_array((string)($item['agent'] ?? ''), self::SEND_NOW_AGENTS, true);
        if (($item['kind'] ?? '') === 'command') return false;
        if (ChatCommandPolicy::isCommand((string)($item['text'] ?? ''))) return false;
        return in_array((string)($item['agent'] ?? ''), self::SEND_NOW_AGENTS, true);
    }

    /** The effective setting of the workspace: 'now' (the default) or 'wait'. A failing lookup reads as 'wait' (the safe side). */
    private function queueMode(string $workspaceId): string
    {
        try {
            return (($this->modeLookup)($workspaceId)) === 'now' ? 'now' : 'wait';
        } catch (\Throwable) {
            return 'wait';
        }
    }

    /**
     * Does a usage limit hold this message? Only a message that may go by the channel of the agent (a message, never a command) looks, and only
     * when the agent can take it now ($canGo). An unknown answer holds.
     * @param array<string,mixed> $item
     */
    private function limitHoldsMessage(array $item, bool $canGo): bool
    {
        // A goal: Pause and Clear ignore the usage limit for every agent. Set and Resume wait for it.
        $goal = self::goalSub($item);
        if ($goal !== '') return $canGo && in_array($goal, ['set', 'resume'], true) && $this->atLimit($item);
        if (!$canGo || !in_array((string)($item['agent'] ?? ''), self::SEND_NOW_AGENTS, true)) return false;
        if (($item['kind'] ?? '') === 'command' || ChatCommandPolicy::isCommand((string)($item['text'] ?? ''))) return false;
        return $this->atLimit($item);
    }

    /**
     * WEB_CHAT_GOAL.md R19: a Clear ends every waiting Set, Resume and Pause of the same conversation that was made before it. A Pause ends
     * a waiting Resume and a waiting Set. An ended row gets the status `cancelled` and the reason in plain words. A row that is being sent now
     * (`attempting`), one that is not sure (`uncertain`) and one of another conversation or agent stay as they are.
     * @param array<int,array<string,mixed>> $items
     * @param array<string,mixed> $new the new item (not yet in the list)
     */
    private static function endEarlierGoalRows(array &$items, array $new): void
    {
        $sub = self::goalSub($new);
        if ($sub !== 'clear' && $sub !== 'pause') return;
        foreach ($items as &$old) {
            if (!in_array((string)($old['status'] ?? ''), ['queued', 'held'], true)) continue;
            if ((string)($old['workspaceId'] ?? '') !== (string)$new['workspaceId'] || (string)($old['agent'] ?? '') !== (string)$new['agent']
                || (string)($old['conversationId'] ?? '') !== (string)$new['conversationId']) continue;
            $oldSub = self::goalSub($old);
            if ($sub === 'clear' && in_array($oldSub, ['set', 'resume', 'pause'], true)) $reason = self::GOAL_CLEARED_TEXT;
            elseif ($sub === 'pause' && $oldSub === 'resume') $reason = self::GOAL_PAUSED_TEXT;
            elseif ($sub === 'pause' && $oldSub === 'set') $reason = self::GOAL_PAUSED_SET_TEXT;
            else continue;
            $old['status'] = 'cancelled';
            $old['reason'] = $reason;
            unset($old['sendNow'], $old['heldReason'], $old['attemptId'], $old['attemptStartedAt']);
        }
        unset($old);
    }

    /** The sub-command of a /goal item of an agent that has /goal (set, pause, resume or clear), or '' for any other item. @param array<string,mixed> $item */
    private static function goalSub(array $item): string
    {
        $text = (string)($item['text'] ?? '');
        if (!ChatGoalCommand::isGoal($text) || !ChatGoalCommand::supports((string)($item['agent'] ?? ''))) return '';
        $sub = ChatGoalCommand::parse($text)['sub'];
        return $sub === 'none' || $sub === 'edit' ? '' : $sub;
    }

    /** A Pause, Resume or Clear of a goal: it passes every other message of the queue except one that is being sent. @param array<string,mixed> $item */
    private static function isGoalControl(array $item): bool
    {
        return in_array(self::goalSub($item), ['pause', 'resume', 'clear'], true);
    }

    /** @param array<string,mixed> $item */
    private function atLimit(array $item): bool
    {
        try {
            return ($this->limitLookup)($item) === true;
        } catch (\Throwable) {
            return true; // not sure: the message waits
        }
    }

    /** @return list<string> the screen reasons that do not hold a message for this agent in the mode "send at once" */
    private static function channelBypassReasons(string $agent): array
    {
        if ($agent === 'opencode2') return array_merge(self::WORKING_REASONS, self::BOX_REASONS);
        if ($agent === 'codex-cli') return self::WORKING_REASONS;
        return [];
    }

    /**
     * Is the agent of the item at a usage limit now? The cheap look by agent kind first. For an OpenCode-style agent the limit is for a
     * model, so the model of the conversation is read before a limit counts.
     * @param array<string,mixed> $item
     */
    private static function agentAtLimit(array $item): bool
    {
        return ChannelSend::atLimit($item);
    }

    /**
     * Read one workspace queue under its private, bounded lock. A message that went out in another conversation is history: it is not in
     * the answer (#1485). A message that waits or that is not sure stays, so the person can always cancel it.
     */
    private function queueResult(string $workspaceId, string $itemId = '', string $conversationId = ''): array
    {
        $mode = fn(): string => $this->queueMode($workspaceId);
        $current = $this->bindings->read($workspaceId, $workspaceId);
        $result = $this->mutate($workspaceId, static function (array &$queue) use ($mode, $conversationId, $itemId, $current): array {
            $items = array_filter($queue['items'], static fn($item): bool => !is_array($item) || $conversationId === '' || ($item['status'] ?? '') !== 'submitted'
                || (string)($item['id'] ?? '') === $itemId || (string)($item['conversationId'] ?? '') === $conversationId);
            return ['status' => 'ok', 'items' => self::publicItems($items, $mode, $current)];
        });
        if (($result['status'] ?? '') !== 'ok') return self::error((string)($result['message'] ?? 'The chat queue is not available.'));
        if ($itemId !== '') {
            foreach ($result['items'] as $item) {
                if (($item['id'] ?? '') === $itemId) return ['status' => 'ok', 'item' => $item, 'items' => $result['items']];
            }
        }
        return ['status' => 'ok', 'items' => $result['items']];
    }

    /** Change one queue file while holding its non-blocking workspace lock. */
    private function mutate(string $workspaceId, callable $change): array
    {
        if (!self::validWorkspaceId($workspaceId)) return self::error('This workspace is not available.');
        try {
            $directory = rtrim((string)($this->stateDirectory)(), '/');
        } catch (\Throwable) {
            return self::error('The chat queue is not available. Your message was not accepted.');
        }
        if ($directory === '' || is_link($directory)) return self::error('The chat queue is not available. Your message was not accepted.');
        if (!is_dir($directory) && !@mkdir($directory, 0700, true) && !is_dir($directory)) {
            return self::error('The chat queue is not available. Your message was not accepted.');
        }
        @chmod($directory, 0700);

        $file = $directory . '/' . $workspaceId . '.json';
        $lockPath = $directory . '/' . $workspaceId . '.lock';
        if (is_link($file) || is_link($lockPath)) return self::error('The chat queue is not available. Your message was not accepted.');

        $oldUmask = umask(0077);
        $lock = @fopen($lockPath, 'c');
        umask($oldUmask);
        if (!is_resource($lock)) return self::error('The chat queue is not available. Your message was not accepted.');
        @chmod($lockPath, 0600);
        $lockStat = @fstat($lock);
        $pathStat = @lstat($lockPath);
        if (!is_array($lockStat) || !is_array($pathStat) || self::isLinkNow($lockPath)
            || ($lockStat['mode'] & 0170000) !== 0100000
            || $lockStat['ino'] !== $pathStat['ino'] || $lockStat['dev'] !== $pathStat['dev']) {
            fclose($lock);
            return self::error('The chat queue is not available. Your message was not accepted.');
        }

        $deadline = microtime(true) + self::LOCK_WAIT_SECONDS;
        while (!@flock($lock, LOCK_EX | LOCK_NB)) {
            if (microtime(true) >= $deadline) {
                fclose($lock);
                return self::error('The chat queue is busy. Try again.');
            }
            usleep(10000);
        }

        try {
            $queue = $this->readQueue($file, $workspaceId);
            if (!is_array($queue)) return self::error('The chat queue is not available. Your message was not accepted.');
            $result = $change($queue);
            if (!empty($result['_save'])) {
                if (!$this->writeQueue($file, $workspaceId, $queue)) return self::error('The chat queue could not save your message. Try again.');
                self::syncPendingMarker($directory, $workspaceId, $queue['items']);
            }
            unset($result['_save']);
            return $result;
        } catch (\Throwable) {
            return self::error('The chat queue is not available. Your message was not accepted.');
        } finally {
            @flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /** @return array{version:int,items:array<int,array<string,mixed>>}|null */
    private function readQueue(string $file, string $workspaceId): ?array
    {
        if (!file_exists($file)) return ['version' => self::FORMAT_VERSION, 'items' => []];
        if (is_link($file)) return null;
        $before = @lstat($file);
        if (!is_array($before) || ($before['mode'] & 0170000) !== 0100000
            || (int)$before['size'] > self::MAX_QUEUE_BYTES) return null;
        $handle = @fopen($file, 'rb');
        if (!is_resource($handle)) return null;
        try {
            $opened = @fstat($handle);
            $after = @lstat($file);
            if (!is_array($opened) || !is_array($after) || self::isLinkNow($file)
                || $opened['ino'] !== $before['ino'] || $opened['dev'] !== $before['dev']
                || $opened['ino'] !== $after['ino'] || $opened['dev'] !== $after['dev']) return null;
            $json = stream_get_contents($handle, self::MAX_QUEUE_BYTES + 1);
        } finally {
            fclose($handle);
        }
        if (!is_string($json) || strlen($json) > self::MAX_QUEUE_BYTES) return null;
        $queue = json_decode($json, true);
        if (!is_array($queue) || ($queue['version'] ?? null) !== self::FORMAT_VERSION
            || !is_array($queue['items'] ?? null) || count($queue['items']) > self::MAX_ITEMS) return null;
        $key = $this->authKey();
        if ($key === null) return null;
        foreach ($queue['items'] as $item) {
            if (!is_array($item) || !is_string($item['id'] ?? null) || !is_string($item['text'] ?? null)
                || self::textError($item['text'], !empty($item['files'])) !== null
                || !self::validQueueItem($item, $workspaceId)
                || !in_array($item['status'] ?? '', ['queued', 'attempting', 'submitted', 'uncertain', 'blocked', 'held', 'cancelled'], true)) return null;
            $expected = hash_hmac('sha256', self::authPayload($workspaceId, $item), $key);
            if (!is_string($item['auth'] ?? null) || preg_match('/^[a-f0-9]{64}$/D', $item['auth']) !== 1
                || !hash_equals($expected, $item['auth'])) return null;
        }
        return ['version' => self::FORMAT_VERSION, 'items' => array_values($queue['items'])];
    }

    /** Save one bounded queue with a private mode. */
    private function writeQueue(string $file, string $workspaceId, array $queue): bool
    {
        if (is_link($file)) return false;
        $key = $this->authKey();
        if ($key === null || !is_array($queue['items'] ?? null)) return false;
        foreach ($queue['items'] as &$item) {
            if (!is_array($item)) {
                unset($item);
                return false;
            }
            $item['auth'] = hash_hmac('sha256', self::authPayload($workspaceId, $item), $key);
        }
        unset($item);
        try {
            $json = json_encode($queue, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return false;
        }
        if (strlen($json) > self::MAX_QUEUE_BYTES) return false;
        return AtomicWriteService::write($file, $json, 0600);
    }

    /** Let the supervisor find queued work without reading prompt text. */
    private static function syncPendingMarker(string $directory, string $workspaceId, array $items): void
    {
        $pendingDir = $directory . '/pending';
        if (is_link($pendingDir)) return;
        if (!is_dir($pendingDir) && !@mkdir($pendingDir, 0700, true) && !is_dir($pendingDir)) return;
        @chmod($pendingDir, 0700);
        $marker = $pendingDir . '/' . $workspaceId . '.work';
        if (is_link($marker)) return;
        $pending = false;
        foreach ($items as $item) {
            // #1590: a message that may wait in the terminal box also needs the supervisor, also when no chat page is open.
            if (in_array($item['status'] ?? '', ['queued', 'attempting'], true) || (($item['status'] ?? '') === 'uncertain' && isset($item['boxUntil']))) {
                $pending = true;
                break;
            }
        }
        if ($pending) {
            AtomicWriteService::write($marker, '', 0600);
        } elseif (is_file($marker)) {
            @unlink($marker);
        }
    }

    /** Keep the queue bounded and retain unresolved uncertainty. */
    private static function pruneFinished(array &$items): void
    {
        while (count($items) >= self::MAX_ITEMS) {
            $remove = null;
            foreach ($items as $index => $item) {
                if (in_array($item['status'] ?? '', ['submitted', 'blocked', 'cancelled'], true)) {
                    $remove = $index;
                    break;
                }
            }
            if ($remove === null) break;
            array_splice($items, $remove, 1);
        }
    }

    /**
     * The items for the page. WEB_CHAT_SEND_WHILE_WORKING.md R8: each message says how it goes (`mode`: now or wait) and whether the page
     * offers Send now (`canSendNow`: only the first waiting message, in the mode wait, of an agent that takes a message while it works).
     * @param callable():string $queueMode the effective setting of the workspace, read only when a message needs it
     * @return list<array<string,mixed>>
     */
    private static function publicItems(array $items, callable $queueMode, ?array $current = null): array
    {
        // Only the messages of the current conversation and run count for "first in line": an old message holds nothing back.
        $cur = is_array($current) && ($current['status'] ?? '') === 'ok' && ($current['state'] ?? '') === 'bound' ? $current : null;
        $behindHeld = false;
        $firstWaiting = true;
        $setting = null;
        return array_map(static function (array $item) use (&$behindHeld, &$firstWaiting, &$setting, $queueMode, $cur): array {
            $status = (string)($item['status'] ?? 'blocked');
            $public = [
                'id' => (string)($item['id'] ?? ''),
                'clientRequestId' => (string)($item['clientRequestId'] ?? ''),
                'text' => (string)($item['text'] ?? ''),
                'status' => $status === 'attempting' ? 'queued' : $status,
                'reason' => $status === 'attempting' ? 'The plugin is sending your message.' : (string)($item['reason'] ?? ''),
                'createdAt' => (int)($item['createdAt'] ?? 0),
                'kind' => ($item['kind'] ?? '') === 'command' ? 'command' : 'message',
                'files' => self::publicFiles($item['files'] ?? null),
                'waitsFor' => '',
            ];
            $waiting = in_array($status, ['queued', 'attempting', 'held', 'uncertain'], true);
            $matches = $cur === null || self::itemMatchesBinding($item, $cur);
            $eligible = self::canSendNow($item);
            $mode = 'wait';
            // A message that went out keeps the word of the setting, so the page can say how it went.
            if ($eligible && ($waiting || $status === 'submitted')) {
                if (($item['sendNow'] ?? false) === true) {
                    $mode = 'now';
                } else {
                    $setting ??= $queueMode();
                    $mode = $setting === 'now' ? 'now' : 'wait';
                }
            }
            $public['mode'] = $mode;
            // WEB_CHAT_GOAL.md R7: what a channel did in plain words ("Goal paused"). Only a submitted item that has such words carries it.
            if ($status === 'submitted' && $public['reason'] !== '' && $public['reason'] !== self::SENT_DEFAULT_TEXT) $public['note'] = $public['reason'];
            $public['canSendNow'] = $status === 'queued' && $eligible && $mode === 'wait' && $firstWaiting && !$behindHeld && $matches;
            // Send again: only the first waiting message, so the order stays.
            $public['canResend'] = $status === 'uncertain' && $firstWaiting && !$behindHeld && $matches;
            // True only while an attempt runs: the page says "Sending…" only then.
            $public['attempting'] = $status === 'attempting';
            if ($waiting && $matches) $firstWaiting = false;
            if ($status === 'held') { $public['heldReason'] = 'stopped'; $behindHeld = true; }
            elseif ($status === 'queued' && $behindHeld && !self::isGoalControl($item)) $public['reason'] = self::BEHIND_HELD_TEXT;
            elseif ($status === 'queued' && (string)($item['reason'] ?? '') === self::QUESTION_WAITS_TEXT) $public['waitsFor'] = 'question';
            elseif ($status === 'queued' && (string)($item['reason'] ?? '') === self::TYPED_WAITS_TEXT) $public['waitsFor'] = 'typed_text';
            elseif ($status === 'queued' && (string)($item['reason'] ?? '') === self::LIMIT_WAITS_TEXT) $public['waitsFor'] = 'limit';
            elseif ($status === 'queued' && (string)($item['reason'] ?? '') === self::UNCERTAIN_BEHIND_TEXT) $public['waitsFor'] = 'uncertain';
            return $public;
        }, array_values(array_filter($items, 'is_array')));
    }
    private function isPerson(): bool
    {
        try {
            $actor = ($this->actorLookup)();
            return is_array($actor) && ($actor['type'] ?? '') === 'human';
        } catch (\Throwable) {
            return false;
        }
    }

    /** An empty text is allowed only when the message has files. */
    public static function textError(string $text, bool $allowEmpty = false): ?string
    {
        if (trim($text) === '') return $allowEmpty ? null : 'Enter a message before you send it.';
        if (strlen($text) > self::MAX_PROMPT_BYTES || preg_match('//u', $text) !== 1) {
            return 'This message is too long. Use 4,000 characters or fewer.';
        }
        $chars = preg_match_all('/./us', $text, $matches);
        if (!is_int($chars) || $chars > self::MAX_PROMPT_CHARS) {
            return 'This message is too long. Use 4,000 characters or fewer.';
        }
        // Also DEL and the one-character control codes U+0080 to U+009F (U+009B is another form of ESC [).
        if (preg_match('/[\x00-\x08\x0B-\x1F\x7F]|\xC2[\x80-\x9F]/', $text) === 1) {
            return 'Remove control characters from this message. Tabs and line breaks are allowed.';
        }
        return null;
    }

    private static function validWorkspaceId(string $workspaceId): bool
    {
        return preg_match('/^[A-Za-z0-9_-]{1,128}$/D', $workspaceId) === 1;
    }

    public static function validRequestId(string $requestId): bool
    {
        return preg_match('/^[A-Za-z0-9_-]{1,64}$/D', $requestId) === 1;
    }

    private static function itemMatchesBinding(array $item, array $binding): bool
    {
        return ($binding['status'] ?? '') === 'ok' && ($binding['state'] ?? '') === 'bound'
            && (string)($item['workspaceId'] ?? '') === (string)($binding['workspaceId'] ?? '')
            && (string)($item['agent'] ?? '') === (string)($binding['agent'] ?? '')
            && (string)($item['workspacePath'] ?? '') === (string)($binding['workspacePath'] ?? '')
            && (string)($item['conversationId'] ?? '') === (string)($binding['conversationId'] ?? '')
            && (int)($item['bindingRevision'] ?? 0) === (int)($binding['bindingRevision'] ?? 0)
            && (int)($item['runtimeEpoch'] ?? 0) === (int)($binding['runtimeEpoch'] ?? 0);
    }

    private static function bindingChangeReason(array $item, array $current): string
    {
        if (($current['status'] ?? '') !== 'ok' || ($current['state'] ?? '') !== 'bound') {
            return 'The conversation is not available. Refresh chat before sending this message again.';
        }
        if ((int)($item['runtimeEpoch'] ?? 0) !== (int)($current['runtimeEpoch'] ?? 0)) {
            return 'The workspace restarted while this message waited. Refresh chat before sending it again.';
        }
        return 'The conversation changed while this message waited. Refresh chat before sending it again.';
    }

    private static function readinessReason(string $reason): string
    {
        if (in_array($reason, ['box-typing', 'selector-cursor', 'task-list-selection', 'unknown-idle-shape', 'typed-input'], true)) {
            return self::TYPED_WAITS_TEXT;
        }
        if (in_array($reason, ['agent-busy', 'turn-active'], true)) {
            return 'The agent is working. The message waits.';
        }
        if ($reason === 'opencode-question') return self::QUESTION_WAITS_TEXT;
        if ($reason === 'opencode-question-terminal') return self::QUESTION_TERMINAL_TEXT;
        if ($reason === 'questions-unreadable') return self::QUESTIONS_UNREADABLE_TEXT;
        if ($reason === 'channel-refused') return self::REFUSED_TEXT;
        if ($reason === 'read-timeout') return 'The agent did not answer in time. The message waits.';
        if ($reason === 'capture-failed') return 'The plugin cannot read the workspace screen. Your message is waiting.';
        return 'The workspace is not ready for a safe send. Your message is waiting.';
    }

    private static function uncertainReason(string $cause = ''): string
    {
        if ($cause === 'channel') return self::CHANNEL_UNCERTAIN_TEXT;
        if ($cause === 'paste-timeout') {
            return 'The send timed out after the plugin started pasting. Check the conversation before you try again.';
        }
        if ($cause === 'paste-error') {
            return 'The plugin started pasting but could not confirm the result. Check the conversation before you try again.';
        }
        if ($cause === 'box-not-drawn') {
            return 'The agent did not show your message in its input box yet. The plugin looks again for two minutes.';
        }
        if ($cause === 'input-changed') {
            return 'The input box changed while the plugin was sending. Check the conversation before you try again.';
        }
        return 'The plugin is not sure it sent your message. Check the conversation before you try again.';
    }

    /** Protected views mask this key; an unprotected root workspace can still read it. */
    public static function authKeyPath(): string
    {
        $root = rtrim(SecretPaths::flashRoot(), '/');
        return $root === '' ? '' : $root . '/web-chat-queue.key';
    }

    /** The queue folder shared with the supervisor and web request handlers. */
    public static function queueDirectoryPath(): string
    {
        $root = rtrim(SecretPaths::stateRoot(), '/');
        return $root === '' ? '' : $root . '/web-chat-queue';
    }

    /** Create the queue folder before ShfsView plans a mask for it. */
    public static function ensureQueueDirectory(): bool
    {
        $directory = self::queueDirectoryPath();
        if ($directory === '') return false;
        $parent = dirname($directory);
        if (is_link($parent) || is_link($directory)) return false;
        if (!is_dir($directory) && !@mkdir($directory, 0700, true) && !is_dir($directory)) return false;
        if (self::isLinkNow($directory) || !is_dir($directory)) return false;
        @chmod($directory, 0700);
        $pending = $directory . '/pending';
        if (is_link($pending)) return false;
        if (!is_dir($pending) && !@mkdir($pending, 0700) && !is_dir($pending)) return false;
        if (self::isLinkNow($pending) || !is_dir($pending)) return false;
        @chmod($pending, 0700);
        return true;
    }

    /** Create the key before ShfsView plans the file mask. */
    public static function ensureAuthKey(): bool
    {
        return self::readOrCreateAuthKey() !== null;
    }

    private function authKey(): ?string
    {
        try {
            $key = ($this->authKeyLookup)();
            return is_string($key) && strlen($key) === 32 ? $key : null;
        } catch (\Throwable) {
            return null;
        }
    }

    private function itemAuth(string $workspaceId, array $item): ?string
    {
        $key = $this->authKey();
        return $key === null ? null : hash_hmac('sha256', self::authPayload($workspaceId, $item), $key);
    }

    private static function validQueueItem(array $item, string $workspaceId): bool
    {
        return ($item['workspaceId'] ?? null) === $workspaceId
            && is_string($item['id'] ?? null) && preg_match('/^[a-f0-9]{32}$/D', $item['id']) === 1
            && is_string($item['clientRequestId'] ?? null) && self::validRequestId($item['clientRequestId'])
            && is_string($item['text'] ?? null)
            && (!array_key_exists('kind', $item) || $item['kind'] === 'command')
            && (!array_key_exists('files', $item) || ($item['kind'] ?? '') !== 'command' && self::validFiles($item['files']))
            && is_string($item['agent'] ?? null) && $item['agent'] !== ''
            && is_string($item['workspacePath'] ?? null) && $item['workspacePath'] !== ''
            && is_string($item['conversationId'] ?? null) && $item['conversationId'] !== ''
            && is_int($item['bindingRevision'] ?? null) && $item['bindingRevision'] > 0
            && is_int($item['runtimeEpoch'] ?? null) && $item['runtimeEpoch'] > 0
            && is_int($item['createdAt'] ?? null) && $item['createdAt'] > 0;
    }

    private static function authPayload(string $workspaceId, array $item): string
    {
        $payload = [
            'format' => 'aicli-person-prompt-v2',
            'workspaceId' => $workspaceId,
            'bindingRevision' => $item['bindingRevision'] ?? null,
            'runtimeEpoch' => $item['runtimeEpoch'] ?? null,
            'id' => $item['id'] ?? null,
            'textHash' => hash('sha256', (string)($item['text'] ?? '')),
            'createdAt' => $item['createdAt'] ?? null,
            'clientRequestId' => $item['clientRequestId'] ?? null,
            'agent' => $item['agent'] ?? null,
            'workspacePath' => $item['workspacePath'] ?? null,
            'conversationId' => $item['conversationId'] ?? null,
            'status' => $item['status'] ?? null,
            'reason' => $item['reason'] ?? null,
            'attemptId' => $item['attemptId'] ?? null,
            'attemptStartedAt' => $item['attemptStartedAt'] ?? null,
        ];
        // A command signs its kind. A message adds nothing, so the saved items of older versions keep their signature.
        if (($item['kind'] ?? '') === 'command') $payload['kind'] = 'command';
        // A message with files signs its list of files. A message without files adds nothing.
        // The send id (the id that goes out to the agent) and Send now are signed too, and add nothing while they are not set.
        if ((string)($item['sendId'] ?? '') !== '') $payload['sendId'] = (string)$item['sendId'];
        if (($item['sendNow'] ?? false) === true) $payload['sendNow'] = true;
        if (isset($item['boxUntil'])) $payload['boxUntil'] = $item['boxUntil'];
        if (!empty($item['files'])) $payload['files'] = hash('sha256', json_encode($item['files'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
        return json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }

    private static function readOrCreateAuthKey(): ?string
    {
        $path = self::authKeyPath();
        $dir = dirname($path);
        if ($path === '' || is_link($dir) || !is_dir($dir) || is_link($path)) return null;
        $existing = self::readAuthKey($path);
        if ($existing !== null) return $existing;

        try {
            $key = random_bytes(32);
        } catch (\Throwable) {
            return null;
        }
        $oldUmask = umask(0077);
        $handle = @fopen($path, 'x');
        umask($oldUmask);
        if (!is_resource($handle)) return self::readAuthKey($path);
        @chmod($path, 0600);
        $written = 0;
        while ($written < strlen($key)) {
            $n = @fwrite($handle, substr($key, $written));
            if (!is_int($n) || $n < 1) break;
            $written += $n;
        }
        @fflush($handle);
        if (function_exists('fsync')) @fsync($handle);
        fclose($handle);
        if ($written !== strlen($key)) return null;
        return self::readAuthKey($path);
    }

    /**
     * Is the path a symbolic link now? The re-check after an open, mkdir or read must see the disk, not the stat
     * cache of PHP or an earlier answer: the stat cache is cleared for the path first.
     * @phpstan-impure
     */
    private static function isLinkNow(string $path): bool
    {
        clearstatcache(true, $path);
        return is_link($path);
    }

    private static function readAuthKey(string $path): ?string
    {
        if (is_link($path)) return null;
        $before = @lstat($path);
        if (!is_array($before) || ($before['mode'] & 0170000) !== 0100000
            || (int)$before['size'] !== 32 || ($before['mode'] & 0077) !== 0) return null;
        $handle = @fopen($path, 'rb');
        if (!is_resource($handle)) return null;
        try {
            $opened = @fstat($handle);
            $after = @lstat($path);
            if (!is_array($opened) || !is_array($after) || self::isLinkNow($path)
                || $opened['ino'] !== $before['ino'] || $opened['dev'] !== $before['dev']
                || $opened['ino'] !== $after['ino'] || $opened['dev'] !== $after['dev']) return null;
            $key = stream_get_contents($handle, 33);
        } finally {
            fclose($handle);
        }
        return is_string($key) && strlen($key) === 32 ? $key : null;
    }

    /** One to ten rows of the form of a SentFile. */
    private static function validFiles(mixed $files): bool
    {
        if (!is_array($files) || !array_is_list($files) || count($files) < 1 || count($files) > WebChatFileService::MAX_FILES) return false;
        foreach ($files as $file) {
            if (!is_array($file)
                || !is_string($file['fileId'] ?? null) || preg_match('/^[a-f0-9]{32}$/D', $file['fileId']) !== 1
                || !is_string($file['name'] ?? null) || strlen($file['name']) > 1100
                || !is_string($file['stored'] ?? null) || preg_match('/^\d{8}-\d{6}-[0-9a-f]{4}-[A-Za-z0-9._-]{1,80}$/D', $file['stored']) !== 1
                || !is_bool($file['picture'] ?? null)
                || !is_int($file['size'] ?? null) || $file['size'] < 0) return false;
        }
        return true;
    }

    /** @return list<array{fileId:string,name:string,stored:string,picture:bool,size:int}> */
    private static function publicFiles(mixed $files): array
    {
        if (!is_array($files)) return [];
        $out = [];
        foreach ($files as $file) {
            if (!is_array($file)) continue;
            $out[] = [
                'fileId' => (string)($file['fileId'] ?? ''),
                'name' => (string)($file['name'] ?? ''),
                'stored' => (string)($file['stored'] ?? ''),
                'picture' => !empty($file['picture']),
                'size' => (int)($file['size'] ?? 0),
            ];
        }
        return $out;
    }

    private function fileService(): WebChatFileService
    {
        return $this->files ??= new WebChatFileService();
    }

    /** True only when the agent is OpenCode 2 and its server lists an open question. No answer (null) changes nothing. */
    /**
     * Does an open question hold this message? `here`: a question of the conversation of the message. `unknown`: a question that the
     * plugin cannot place, so it holds too (the person answers in the terminal). A question of another conversation does not hold.
     *
     * @param array<string,mixed> $item
     * @return 'none'|'here'|'unknown'|'unreadable'
     */
    private function questionScope(array $item): string
    {
        if ((string)($item['agent'] ?? '') !== 'opencode2') return 'none';
        try {
            $answer = ($this->questionLookup)((string)$item['workspaceId'], (string)($item['conversationId'] ?? ''), (string)($item['workspacePath'] ?? ''));
        } catch (\Throwable) {
            return 'unreadable';
        }
        if ($answer === true || $answer === 'here') return 'here';
        if ($answer === 'unknown') return 'unknown';
        // false: the list was read and holds no question. Anything else (null): the list could not be read.
        return $answer === false ? 'none' : 'unreadable';
    }

    /**
     * The index of the next message that may go out: the first queued one that matches the binding. A message that does not match is
     * marked blocked. A held message stops the search, so the order stays.
     *
     * @param array{items:array<int,array<string,mixed>>} $queue
     * @param array<string,mixed> $current
     */
    private static function firstCandidate(array &$queue, array $current, bool $markBlocked, bool &$changed): ?int
    {
        $candidateIndex = null;
        $behindUncertain = false;
        // WEB_CHAT_GOAL.md: Pause, Resume and Clear pass every message ahead of them (waiting, held after Stop, uncertain). They never pass
        // a message that is being sent now: the caller sends nothing while an attempt runs. A new goal text keeps its place in the order.
        $controlIndex = null;
        foreach ($queue['items'] as $index => $candidate) {
            if (($candidate['status'] ?? '') === 'queued' && self::isGoalControl($candidate) && self::itemMatchesBinding($candidate, $current)) { $controlIndex = $index; break; }
        }
        foreach ($queue['items'] as $index => &$item) {
            // W2-1: a message that a Stop holds is never sent here, and the messages behind it wait for it (the order is kept).
            if (($item['status'] ?? '') === 'held') break;
            // #1553: the person changes this message now. It waits, and the ones behind it too, so the order stays.
            if (($item['status'] ?? '') === 'queued' && self::isBeingEdited($item)) break;
            // WEB_CHAT_SEND_WHILE_WORKING.md R6: a message that may or may not have gone out stops the ones behind it, so the order stays.
            // Only one of this conversation and this run does that. An uncertain message of an old conversation or run holds nothing back
            // (the person can still cancel it). The messages behind a blocker say why they wait.
            if (($item['status'] ?? '') === 'uncertain') {
                if (self::itemMatchesBinding($item, $current)) $behindUncertain = true;
                continue;
            }
            if (($item['status'] ?? '') !== 'queued') continue;
            if ($behindUncertain && !self::isGoalControl($item)) {
                if ((string)($item['reason'] ?? '') !== self::UNCERTAIN_BEHIND_TEXT) {
                    $item['reason'] = self::UNCERTAIN_BEHIND_TEXT;
                    $changed = true;
                }
                continue;
            }
            if (!self::itemMatchesBinding($item, $current)) {
                if ($markBlocked) {
                    $item['status'] = 'blocked';
                    $item['reason'] = self::bindingChangeReason($item, $current);
                    $changed = true;
                }
                continue;
            }
            if ($candidateIndex === null) $candidateIndex = $index;
        }
        unset($item);
        return $controlIndex ?? $candidateIndex;
    }

    private static function newId(): string
    {
        return bin2hex(random_bytes(16));
    }

    private static function error(string $message): array
    {
        return ['status' => 'error', 'message' => $message];
    }
}
