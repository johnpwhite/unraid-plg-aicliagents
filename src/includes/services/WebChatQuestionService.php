<?php
declare(strict_types=1);

/**
 * <module_context>
 *     <name>WebChatQuestionService</name>
 *     <description>The questions of the agent in the chat page (docs/specs/WEB_CHAT_QUESTIONS.md, package Q1). state() lists the open
 *     question forms of this conversation and of its sub-agents; answer() sends the one answer of the person to the exact form that the
 *     person saw; decline() closes that form without an answer. OpenCode 2 has forms on its server; a question of Claude Code comes from its hook in the same shape (ClaudeQuestionForm, #1559). Every check goes
 *     in this order: the actor is a person, the binding (conversation, revision, runtime) still matches, the agent has forms, the
 *     setting allows answers, the fields are well formed, the server is read again and the form is still the same (its id and its stamp).
 *     Then exactly one call goes out. A call is never repeated: when no reply comes, the form is read once to learn what happened.</description>
 *     <dependencies>WorkspaceBindingService (the binding), Opencode2ServerClient (find, through Opencode2FormReader), QuestionForm (the form rules), GuardPolicy (the effective setting), WorkspaceScreenService (the secret mask), ActivityService (one record for each answer or decline).</dependencies>
 *     <constraints>No MCP tool, CLI verb, Relay message or agent can call this class (a guard test pins it). The class never names a permission route and never reads the setting of permission answers: a question answer cannot answer a permission request.
 *     Log and Activity hold the workspace, the action and the result, never the question, the answer or a field name. Tests inject every dependency, so no live workspace, server or Activity folder is touched.</constraints>
 * </module_context>
 */

namespace AICliAgents\Services;

use Closure;

final class WebChatQuestionService
{
    public const MAX_FORMS = 10;
    private const MAX_SCAN = 50;
    private const MAX_ANSWERS_BYTES = 32768;
    private const DECLINE_REASON = 'The person chose not to answer this question.';
    private const MAX_WORDS = 300;

    private const NOT_SIGNED_IN = 'Only a person can use the chat controls.';
    private const CHANGED = 'The conversation changed. Refresh the chat.';
    private const OFF = 'Answers from chat are off for this workspace. Answer in the terminal, or turn them on in Rights and protections.';
    private const NOT_PROVEN = 'The chat cannot send an answer to this agent yet. Answer it in the terminal.';
    private const NO_CONNECTION = 'The plugin cannot reach the agent. Your answer was not sent. Try again, or open the terminal.';
    private const NO_LOGIN = 'The agent refused the connection of the plugin. Your answer was not sent. Answer in the terminal, or restart the workspace.';
    private const UNKNOWN_PART = 'This question has a part that the chat cannot show. Answer it in the terminal.';
    private const LINK = 'Open the page, then finish the question in the terminal.';
    private const UNCERTAIN = 'Not sure that your answer arrived. Wait a moment. If the question stays open, send the answer again.';
    private const CHANGED_QUESTION = 'The question changed. Read it again before you answer.';
    private const BAD_FIELDS = 'The chat could not read this answer. Reload the chat and try again.';

    private WorkspaceBindingService $bindings;
    /** @var Closure():array<string,mixed> */
    private Closure $actorLookup;
    /** @var Closure(string):?array<string,mixed> the effective settings of the workspace, null when they cannot be read */
    private Closure $settingsLookup;
    /** @var Closure(string):?array<string,mixed> */
    private Closure $serverLookup;
    /** @var Closure(string,string,string):void */
    private Closure $activityRecorder;
    /** @var Closure(string):bool true when the workspace runs in chat mode (ACP) */
    private Closure $engineLookup;
    private bool $writeProven;
    /** @var Closure(string):string */
    private Closure $textCleaner;
    /** @var Closure(string):string */
    private Closure $workspaceName;
    /** @var Closure(string,string,array<string,mixed>):list<array{id:string,tool:string,input:array<string,mixed>,at:int}> #1559: what Claude Code asks now */
    private Closure $claudeAsks;
    /** @var Closure(string,string,array<string,mixed>):bool */
    private Closure $claudeAnswer;

    /** Callbacks keep tests on fixture state and away from live workspaces. */
    public function __construct(
        ?WorkspaceBindingService $bindings = null,
        ?callable $actorLookup = null,
        ?callable $settingsLookup = null,
        ?callable $serverLookup = null,
        ?callable $activityRecorder = null,
        ?callable $engineLookup = null,
        ?bool $writeProven = null,
        ?callable $textCleaner = null,
        ?callable $workspaceName = null,
        ?callable $claudeAsks = null,
        ?callable $claudeAnswer = null
    ) {
        $this->claudeAsks = $claudeAsks !== null ? Closure::fromCallable($claudeAsks) : static fn(string $ws, string $conversation, array $binding): array =>
            ClaudeAskStore::pending($ws, $conversation, (string)ClaudeChatChannel::conversationFile($binding));
        $this->claudeAnswer = $claudeAnswer !== null ? Closure::fromCallable($claudeAnswer) : static fn(string $ws, string $id, array $decision): bool =>
            ClaudeAskStore::answer($ws, $id, $decision);
        $this->bindings = $bindings ?? new WorkspaceBindingService();
        $this->actorLookup = $actorLookup !== null ? Closure::fromCallable($actorLookup) : static fn(): array => EventActor::current();
        $this->settingsLookup = $settingsLookup !== null ? Closure::fromCallable($settingsLookup) : static fn(string $ws): ?array => self::effectiveSettings($ws);
        $this->serverLookup = $serverLookup !== null ? Closure::fromCallable($serverLookup) : static fn(string $ws): ?array => Opencode2ServerClient::find($ws);
        $this->activityRecorder = $activityRecorder !== null ? Closure::fromCallable($activityRecorder) : static function (string $title, string $detail, string $ws): void { self::recordActivity($title, $detail, $ws); };
        $this->engineLookup = $engineLookup !== null ? Closure::fromCallable($engineLookup) : static fn(string $ws): bool => self::isChatMode($ws);
        $this->writeProven = $writeProven ?? Opencode2FormReader::WRITE_PROVEN;
        $this->textCleaner = $textCleaner !== null ? Closure::fromCallable($textCleaner) : static fn(string $text): string => ChatToolSummary::mask($text);
        $this->workspaceName = $workspaceName !== null ? Closure::fromCallable($workspaceName) : static function (string $ws): string {
            $record = SpawnService::findRecord($ws);
            $name = $record !== null ? trim((string)($record['name'] ?? '')) : '';
            return $name !== '' ? $name : $ws;
        };
    }

    // ------------------------------------------------------------------------------------------------------- reading

    /**
     * The open questions of this conversation (the contract `ChatQuestionsReply`).
     *
     * @return array<string,mixed>
     */
    public function state(string $routeWorkspaceId, string $requestedWorkspaceId, string $conversationId, ?int $bindingRevision, ?int $runtimeEpoch): array
    {
        $gate = $this->gate($routeWorkspaceId, $requestedWorkspaceId, $conversationId, $bindingRevision, $runtimeEpoch);
        if (isset($gate['reply'])) return $gate['reply'];
        $binding = $gate['binding'];
        $workspaceId = (string)$binding['workspaceId'];
        $on = $this->answersOn($workspaceId);
        $reply = ['status' => 'ok', 'supported' => $gate['supported'], 'checked' => true, 'answers' => $on ? 'on' : 'off', 'elsewhere' => 0, 'questions' => []];
        if (!$gate['supported']) return $reply;
        if (self::isClaude($binding)) {
            foreach (($this->claudeAsks)($workspaceId, $conversationId, $binding) as $ask) {
                $form = ClaudeQuestionForm::form($ask, $conversationId);
                if ($form !== null) $reply['questions'][] = $this->publicQuestion($form, 'main', $on, true);
            }
            return $reply;
        }

        $server = $this->server($workspaceId);
        $reader = new Opencode2FormReader();
        $forms = $server === null ? null : $reader->open($server);
        if ($server === null || $forms === null) {
            $reply['checked'] = false;
            return $reply;
        }
        $folder = rtrim((string)($binding['workspacePath'] ?? ''), '/');
        $scanned = 0;
        foreach ($forms as $form) {
            if (++$scanned > self::MAX_SCAN) {
                $reply['elsewhere']++;
                continue;
            }
            $id = is_string($form['id'] ?? null) ? $form['id'] : '';
            $session = is_string($form['sessionID'] ?? null) ? $form['sessionID'] : '';
            if (!self::validFormId($id) || $session === '') continue;
            $from = $reader->belongs($server, $session, $conversationId, $folder);
            if ($from === 'no') {
                $reply['elsewhere']++;
                continue;
            }
            if (count($reply['questions']) >= self::MAX_FORMS) continue;
            $reply['questions'][] = $this->publicQuestion($form, $from, $on, $this->writeProven);
        }
        return $reply;
    }

    /**
     * One open form for the page.
     * @param array<string,mixed> $form
     * @return array<string,mixed>
     */
    private function publicQuestion(array $form, string $from, bool $on, bool $proven): array
    {
        $clean = $this->textCleaner;
        $q = QuestionForm::fromServer($form, $clean);
        $q = ['questionId' => $q['questionId'], 'stamp' => $q['stamp'], 'from' => $from] + array_diff_key($q, ['questionId' => 1, 'stamp' => 1]);
        $why = (string)$q['why'];
        if (!$on) {
            $q['showable'] = false;
            $q['fields'] = [];
            $q['text'] = QuestionForm::plainText($form, $clean);
            $q['canSend'] = false;
            $why = 'off';
        } elseif ($q['canSend'] && !$proven) {
            $q['canSend'] = false;
            $why = 'not_proven';
        }
        $q['why'] = $why;
        return $q;
    }

    /** @param array<string,mixed> $binding */
    private static function isClaude(array $binding): bool
    {
        return (string)($binding['agent'] ?? '') === 'claude-code';
    }

    /**
     * #1559: the question of Claude Code that the person saw, read again. The terminal can have answered it meanwhile.
     * @param array<string,mixed> $prepared
     * @return array{reply?:array<string,mixed>,ask?:array{id:string,tool:string,input:array<string,mixed>,at:int},form?:array<string,mixed>}
     */
    private function locateClaude(array $prepared, string $conversationId, string $questionId, string $stamp, bool $declining): array
    {
        foreach (($this->claudeAsks)((string)$prepared['workspaceId'], $conversationId, (array)$prepared['binding']) as $ask) {
            if (ClaudeQuestionForm::PREFIX . $ask['id'] !== $questionId) continue;
            $form = ClaudeQuestionForm::form($ask, $conversationId);
            if ($form === null) break;
            if (!hash_equals(QuestionForm::stampOf($form), $stamp)) return ['reply' => self::reply('changed', self::CHANGED_QUESTION)];
            return ['ask' => $ask, 'form' => $form];
        }
        return ['reply' => self::reply('closed', self::closedWords('gone', $declining))];
    }

    // ----------------------------------------------------------------------------------------------------- answering

    /**
     * Send the answer of the person to the form that the person saw.
     *
     * @return array<string,mixed> ChatAnswerReply, or {status:'error', message}
     */
    public function answer(string $routeWorkspaceId, string $requestedWorkspaceId, string $conversationId, ?int $bindingRevision, ?int $runtimeEpoch, string $questionId, string $stamp, string $answersJson): array
    {
        $prepared = $this->prepareWrite($routeWorkspaceId, $requestedWorkspaceId, $conversationId, $bindingRevision, $runtimeEpoch, $questionId, $stamp, strlen($answersJson) > self::MAX_ANSWERS_BYTES);
        if (isset($prepared['reply'])) return $prepared['reply'];
        $answers = json_decode($answersJson, true);
        if (!is_array($answers) || ($answers !== [] && array_is_list($answers))) return ['status' => 'error', 'message' => self::BAD_FIELDS];

        $claude = self::isClaude((array)$prepared['binding']);
        $found = $claude ? $this->locateClaude($prepared, $conversationId, $questionId, $stamp, false) : $this->locate($prepared, $conversationId, $questionId, $stamp, false);
        if (isset($found['reply'])) return $found['reply'];
        $form = $found['form'];

        $public = QuestionForm::fromServer($form);
        if (!$public['showable']) return self::reply('unavailable', self::UNKNOWN_PART);
        if ($public['why'] === 'link') return self::reply('unavailable', self::LINK);
        $built = QuestionForm::toAnswer($form, $answers);
        if (!$built['ok']) {
            $errors = $built['fieldErrors'];
            return self::reply('invalid', $errors === [] ? self::UNKNOWN_PART : 'Check the marked answers, then send it again.', $errors);
        }
        if (!is_string(json_encode(['answer' => (object)$built['answer']]))) {
            return self::reply('invalid', 'Remove the special characters from your answer, then send it again.');
        }

        if ($claude) {
            if (!(($this->claudeAnswer)($prepared['workspaceId'], $found['ask']['id'], ClaudeQuestionForm::decision($found['ask'], $built['answer'])))) return self::reply('closed', self::closedWords('gone', false));
            $this->record('Question answered from chat', $prepared['workspaceId'], 'Question answered from chat in ' . $this->nameOf($prepared['workspaceId']) . '.');
            return self::reply('sent', 'Your answer was sent.');
        }
        $session = $found['session'];
        $reader = $found['reader'];
        $server = $prepared['server'];
        $r = $reader->reply($server, $session, $questionId, $built['answer']);
        $status = $r['status'] ?? 0;
        if ($r !== null && $status === 204) {
            $this->record('Question answered from chat', $prepared['workspaceId'], 'Question answered from chat in ' . $this->nameOf($prepared['workspaceId']) . '.');
            return self::reply('sent', 'Your answer was sent.');
        }
        if ($r !== null && $status === 400) {
            $quoted = $r['tag'] === 'FormInvalidAnswerError' ? $this->oneLine($r['message']) : '';
            return self::reply('invalid', $quoted !== ''
                ? 'The agent did not accept this answer: "' . $quoted . '". Change the answer and send it again, or answer in the terminal.'
                : 'The agent did not accept this answer. Change it and send it again, or answer in the terminal.');
        }
        if ($r !== null && $status === 401) return self::reply('unavailable', self::NO_LOGIN);
        $state = $reader->stateOf($server, $session, $questionId)['state'];
        if ($r !== null && ($status === 404 || $status === 409)) return self::reply('closed', self::closedWords($state, false));
        // No reply, or a status that the plugin does not know: the form says what happened. Nothing is sent again.
        if ($state === 'answered') {
            $this->record('Question answered from chat', $prepared['workspaceId'], 'Question answered from chat in ' . $this->nameOf($prepared['workspaceId']) . '.');
            return self::reply('sent', 'Your answer was sent.');
        }
        if ($state === 'cancelled' || $state === 'gone') return self::reply('closed', self::closedWords($state, false));
        return self::reply('uncertain', self::UNCERTAIN);
    }

    /**
     * Close the form without an answer. The agent is told with a fixed text.
     *
     * @return array<string,mixed>
     */
    public function decline(string $routeWorkspaceId, string $requestedWorkspaceId, string $conversationId, ?int $bindingRevision, ?int $runtimeEpoch, string $questionId, string $stamp): array
    {
        $prepared = $this->prepareWrite($routeWorkspaceId, $requestedWorkspaceId, $conversationId, $bindingRevision, $runtimeEpoch, $questionId, $stamp, false);
        if (isset($prepared['reply'])) return $prepared['reply'];
        if (self::isClaude((array)$prepared['binding'])) {
            $found = $this->locateClaude($prepared, $conversationId, $questionId, $stamp, true);
            if (isset($found['reply'])) return $found['reply'];
            return ($this->claudeAnswer)($prepared['workspaceId'], $found['ask']['id'], ['behavior' => 'deny', 'message' => self::DECLINE_REASON])
                ? $this->declined($prepared['workspaceId']) : self::reply('closed', self::closedWords('gone', true));
        }
        $found = $this->locate($prepared, $conversationId, $questionId, $stamp, true);
        if (isset($found['reply'])) return $found['reply'];

        $reader = $found['reader'];
        $server = $prepared['server'];
        $session = $found['session'];
        $r = $reader->cancel($server, $session, $questionId, self::DECLINE_REASON);
        $status = $r['status'] ?? 0;
        if ($r !== null && $status === 204) return $this->declined($prepared['workspaceId']);
        if ($r !== null && $status === 400) return self::reply('invalid', 'The agent did not accept this. Try again, or answer in the terminal.');
        if ($r !== null && $status === 401) return self::reply('unavailable', self::NO_LOGIN);
        $state = $reader->stateOf($server, $session, $questionId)['state'];
        if ($r !== null && ($status === 404 || $status === 409)) return self::reply('closed', self::closedWords($state, true));
        if ($state === 'cancelled') return $this->declined($prepared['workspaceId']);
        if ($state === 'answered' || $state === 'gone') return self::reply('closed', self::closedWords($state, true));
        return self::reply('uncertain', 'Not sure that the agent was told. Wait a moment. If the question stays open, try again.');
    }

    // ----------------------------------------------------------------------------------------------------- helpers

    /**
     * The checks that every write shares, up to the point before the server is read.
     *
     * @return array{reply?:array<string,mixed>,workspaceId?:string,server?:array<string,mixed>,binding?:array<string,mixed>}
     */
    private function prepareWrite(string $route, string $requested, string $conversationId, ?int $revision, ?int $epoch, string $questionId, string $stamp, bool $tooBig): array
    {
        $gate = $this->gate($route, $requested, $conversationId, $revision, $epoch);
        if (isset($gate['reply'])) return ['reply' => $gate['reply']];
        if (!$gate['supported']) return ['reply' => ['status' => 'error', 'message' => 'This agent has no questions in the chat. Answer in the terminal.']];
        $workspaceId = (string)$gate['binding']['workspaceId'];
        if (!$this->answersOn($workspaceId)) return ['reply' => self::reply('off', self::OFF)];
        if (!self::validFormId($questionId) || preg_match('/^[0-9a-f]{64}$/D', $stamp) !== 1 || $tooBig) {
            return ['reply' => ['status' => 'error', 'message' => self::BAD_FIELDS]];
        }
        if (self::isClaude($gate['binding'])) return ['workspaceId' => $workspaceId, 'server' => [], 'binding' => $gate['binding']];
        if (!$this->writeProven) return ['reply' => self::reply('unavailable', self::NOT_PROVEN)];
        $server = $this->server($workspaceId);
        if ($server === null) return ['reply' => self::reply('unavailable', self::NO_CONNECTION)];
        return ['workspaceId' => $workspaceId, 'server' => $server, 'binding' => $gate['binding']];
    }

    /**
     * Read the open forms again and find the one that the person saw. Nothing is sent from here.
     *
     * @param array<string,mixed> $prepared
     * @return array{reply?:array<string,mixed>,form?:array<string,mixed>,session?:string,reader?:Opencode2FormReader}
     */
    private function locate(array $prepared, string $conversationId, string $questionId, string $stamp, bool $declining): array
    {
        $reader = new Opencode2FormReader();
        $server = $prepared['server'];
        $forms = $reader->open($server);
        if ($forms === null) return ['reply' => self::reply('unavailable', self::NO_CONNECTION)];
        $form = null;
        foreach ($forms as $candidate) {
            if (($candidate['id'] ?? null) === $questionId) { $form = $candidate; break; }
        }
        if ($form === null) {
            // The form is not open any more. Only the conversation itself is asked, so the words never tell about another conversation.
            $state = $reader->stateOf($server, $conversationId, $questionId)['state'];
            return ['reply' => self::reply('closed', self::closedWords($state === 'pending' || $state === 'unknown' ? 'gone' : $state, $declining))];
        }
        $session = is_string($form['sessionID'] ?? null) ? $form['sessionID'] : '';
        $folder = rtrim((string)($prepared['binding']['workspacePath'] ?? ''), '/');
        if ($session === '' || $reader->belongs($server, $session, $conversationId, $folder) === 'no') {
            return ['reply' => self::reply('closed', self::closedWords('gone', $declining))];
        }
        if (!hash_equals(QuestionForm::stampOf($form), $stamp)) return ['reply' => self::reply('changed', self::CHANGED_QUESTION)];
        return ['form' => $form, 'session' => $session, 'reader' => $reader];
    }

    /**
     * The person, the binding and the agent. A reply means: stop here.
     *
     * @return array{reply?:array<string,mixed>,binding?:array<string,mixed>,supported?:bool}
     */
    private function gate(string $route, string $requested, string $conversationId, ?int $revision, ?int $epoch): array
    {
        if (!$this->isPerson()) return ['reply' => ['status' => 'error', 'message' => self::NOT_SIGNED_IN]];
        if ($conversationId === '' || $revision === null || $revision < 1 || $epoch === null || $epoch < 1) {
            return ['reply' => ['status' => 'error', 'message' => 'This workspace is not ready. Refresh the chat.']];
        }
        $binding = $this->bindings->read($route, $requested, $conversationId, $revision, $epoch, true);
        if (($binding['status'] ?? '') !== 'ok'
            || ($binding['state'] ?? '') !== 'bound'
            || (string)($binding['conversationId'] ?? '') !== $conversationId
            || ($binding['bindingRevision'] ?? null) !== $revision
            || ($binding['runtimeEpoch'] ?? null) !== $epoch) {
            return ['reply' => ['status' => 'error', 'message' => self::CHANGED]];
        }
        $workspaceId = (string)($binding['workspaceId'] ?? '');
        $supported = (string)($binding['agent'] ?? '') === 'opencode2' || self::isClaude($binding);
        $supported = $supported && !$this->chatMode($workspaceId);
        return ['binding' => $binding, 'supported' => $supported];
    }

    private function chatMode(string $workspaceId): bool
    {
        try {
            return (bool)($this->engineLookup)($workspaceId);
        } catch (\Throwable) {
            return true;
        }
    }

    /** The setting of the workspace. A name that is missing reads as the default (On). Settings that cannot be read read as Off. */
    private function answersOn(string $workspaceId): bool
    {
        try {
            $settings = ($this->settingsLookup)($workspaceId);
        } catch (\Throwable) {
            return false;
        }
        if (!is_array($settings)) return false;
        return array_key_exists('chatQuestions', $settings) ? !empty($settings['chatQuestions']) : true;
    }

    /** @return ?array<string,mixed> */
    private function server(string $workspaceId): ?array
    {
        try {
            $server = ($this->serverLookup)($workspaceId);
        } catch (\Throwable) {
            return null;
        }
        return is_array($server) && isset($server['port'], $server['password']) ? $server : null;
    }

    private static function closedWords(string $state, bool $declining): string
    {
        $not = $declining ? '' : 'Your answer was not sent. ';
        if ($state === 'answered') return 'This question was already answered, in the terminal or on another device. ' . $not . 'Read the conversation to see what the agent does.';
        if ($state === 'cancelled') return 'This question was closed without an answer. ' . $not . 'Write a message if you still want to tell the agent.';
        return 'This question is no longer open. The agent stopped, or the conversation changed. ' . $not . 'Write a message if you still want to tell the agent.';
    }

    /** @return array<string,mixed> */
    private function declined(string $workspaceId): array
    {
        $this->record('Question declined from chat', $workspaceId, 'Question declined from chat in ' . $this->nameOf($workspaceId) . '.');
        return self::reply('declined', 'The agent was told that you gave no answer.');
    }

    /**
     * @param array<string,string> $fieldErrors
     * @return array<string,mixed>
     */
    private static function reply(string $result, string $message, array $fieldErrors = []): array
    {
        return ['status' => 'ok', 'result' => $result, 'message' => $message, 'fieldErrors' => $fieldErrors];
    }

    /** The words of the agent for the person: masked, one line, at most 300 characters. */
    private function oneLine(string $text): string
    {
        $text = QuestionForm::plain(($this->textCleaner)(QuestionForm::plain($text)));
        $text = trim((string)preg_replace('/\s+/u', ' ', $text));
        $text = str_replace('"', "'", $text);
        return mb_strlen($text) > self::MAX_WORDS ? mb_substr($text, 0, self::MAX_WORDS - 1) . "\u{2026}" : $text;
    }

    private static function validFormId(string $id): bool
    {
        return preg_match('/^frm_[A-Za-z0-9]{1,64}$/D', $id) === 1;
    }

    private function record(string $title, string $workspaceId, string $detail): void
    {
        try {
            ($this->activityRecorder)($title, $detail, $workspaceId);
        } catch (\Throwable) {
            // Activity must not break the answer.
        }
    }

    private function nameOf(string $workspaceId): string
    {
        try {
            $name = QuestionForm::plain(trim(($this->textCleaner)(QuestionForm::plain(($this->workspaceName)($workspaceId)))));
        } catch (\Throwable) {
            return $workspaceId;
        }
        $name = trim((string)preg_replace('/\s+/u', ' ', $name));
        return $name === '' ? $workspaceId : (mb_strlen($name) > 80 ? mb_substr($name, 0, 77) . '...' : $name);
    }

    private static function recordActivity(string $title, string $detail, string $workspaceId): void
    {
        $opId = 'chat_question_' . preg_replace('/[^A-Za-z0-9_.-]/', '_', $workspaceId) . '_' . substr(hash('sha256', $title . microtime(true) . random_int(0, PHP_INT_MAX)), 0, 12);
        ActivityService::register($opId, 'admin', $title, [
            'meta' => ['tool' => 'chat_question', 'kind' => 'record', 'workspaceId' => $workspaceId],
        ]);
        ActivityService::finish($opId, $detail);
    }

    /**
     * The effective settings of one workspace, from the trusted protection record (not the fields that the workspace edits).
     * Null when they cannot be read.
     *
     * @return ?array<string,bool>
     */
    private static function effectiveSettings(string $workspaceId): ?array
    {
        try {
            $record = SpawnService::findRecord($workspaceId) ?? ['id' => $workspaceId];
            return GuardPolicy::effectiveForLaunch($record, ConfigService::getConfig());
        } catch (\Throwable) {
            return null;
        }
    }

    /** True when the workspace runs in chat mode (ACP), where no question can wait. */
    private static function isChatMode(string $workspaceId): bool
    {
        try {
            $engine = __NAMESPACE__ . '\\ChatEngineService';
            return $workspaceId !== '' && class_exists($engine) && (bool)$engine::isAcp($workspaceId);
        } catch (\Throwable) {
            return true;
        }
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
}
