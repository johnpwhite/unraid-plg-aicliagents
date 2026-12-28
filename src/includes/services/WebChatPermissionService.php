<?php
declare(strict_types=1);

namespace AICliAgents\Services;

use Closure;

/** Reads and answers the permission requests of Codex, of Claude Code and of agents in chat mode, for one checked chat binding. */
final class WebChatPermissionService
{
    private WorkspaceBindingService $bindings;
    /** @var Closure(string):bool */
    private Closure $permissionEnabled;
    /** @var Closure(string,string,int,int):array<string,mixed> */
    private Closure $approvalReader;
    /** @var Closure(string,string,int,int,string,string):array<string,mixed> */
    private Closure $approvalAnswer;
    /** @var Closure():array<string,mixed> */
    private Closure $actor;
    /** @var Closure(string):bool W2-8: true when the workspace runs in chat mode (ACP) */
    private Closure $acpChecker;
    /** @var Closure(string,string,int,int):array<string,mixed> the pending requests of the bridge */
    private Closure $acpReader;
    /** @var Closure(string,string,array<string,mixed>):array<string,mixed> */
    private Closure $acpAnswer;
    /** @var Closure(string):int answers every waiting request with cancelled and says how many */
    private Closure $acpCancel;
    /** @var Closure(string,string,array<string,mixed>):list<array{id:string,tool:string,input:array<string,mixed>,at:int}> #1559: the questions of Claude Code that wait */
    private Closure $claudeAsks;
    /** @var Closure(string,string,array<string,mixed>):bool */
    private Closure $claudeAnswer;

    /** Callbacks keep tests on fixtures and do not use the live workspace store. */
    public function __construct(
        ?WorkspaceBindingService $bindings = null,
        ?callable $permissionEnabled = null,
        ?callable $approvalReader = null,
        ?callable $approvalAnswer = null,
        ?callable $actor = null,
        ?callable $acpChecker = null,
        ?callable $acpReader = null,
        ?callable $acpAnswer = null,
        ?callable $acpCancel = null,
        ?callable $claudeAsks = null,
        ?callable $claudeAnswer = null
    ) {
        $this->claudeAsks = $claudeAsks !== null ? Closure::fromCallable($claudeAsks) : static fn(string $id, string $thread, array $binding): array =>
            ClaudeAskStore::pending($id, $thread, (string)ClaudeChatChannel::conversationFile($binding));
        $this->claudeAnswer = $claudeAnswer !== null ? Closure::fromCallable($claudeAnswer) : static fn(string $id, string $request, array $decision): bool =>
            ClaudeAskStore::answer($id, $request, $decision);
        $this->bindings = $bindings ?? new WorkspaceBindingService();
        $this->permissionEnabled = $permissionEnabled !== null
            ? Closure::fromCallable($permissionEnabled)
            : static fn(string $id): bool => self::permissionAnswersEnabled($id);
        $this->approvalReader = $approvalReader !== null
            ? Closure::fromCallable($approvalReader)
            : static fn(string $id, string $thread, int $revision, int $epoch): array =>
                CodexRemoteRouter::chatApprovalState($id, $thread, $revision, $epoch);
        $this->approvalAnswer = $approvalAnswer !== null
            ? Closure::fromCallable($approvalAnswer)
            : static fn(string $id, string $thread, int $revision, int $epoch, string $request, string $decision): array =>
                CodexRemoteRouter::answerChatApproval($id, $thread, $revision, $epoch, $request, $decision);
        $this->actor = $actor !== null
            ? Closure::fromCallable($actor)
            : static fn(): array => EventActor::current();
        // W2-8 (docs/specs/WEB_CHAT_VIEW.md, "Permission questions"): a workspace in chat mode has no terminal, so its questions come from the bridge.
        $this->acpChecker = $acpChecker !== null ? Closure::fromCallable($acpChecker) : static fn(string $id): bool => ChatEngineService::isAcp($id);
        $this->acpReader = $acpReader !== null
            ? Closure::fromCallable($acpReader)
            : static function (string $id, string $thread, int $revision, int $epoch): array {
                $answer = AcpBridgeProcess::request($id, ['op' => 'permissions'], 3.0);
                return is_array($answer['reply']) ? $answer['reply'] : ['status' => 'unavailable'];
            };
        $this->acpAnswer = $acpAnswer !== null
            ? Closure::fromCallable($acpAnswer)
            : static function (string $id, string $token, array $outcome): array {
                $answer = AcpBridgeProcess::request($id, ['op' => 'answer', 'token' => $token, 'outcome' => $outcome], 3.0);
                return is_array($answer['reply']) ? $answer['reply'] : ['status' => 'error', 'message' => 'The permission answer could not reach the chat agent.'];
            };
        $this->acpCancel = $acpCancel !== null
            ? Closure::fromCallable($acpCancel)
            : static function (string $id): int {
                $answer = AcpBridgeProcess::request($id, ['op' => 'cancelAll'], 3.0);
                return is_array($answer['reply']) ? (int)($answer['reply']['cancelled'] ?? 0) : 0;
            };
    }

    /** @return array<string,mixed> */
    public function requests(string $routeWorkspaceId, string $workspaceId, string $threadId, int $revision, int $runtimeEpoch): array
    {
        $binding = $this->checkedBinding($routeWorkspaceId, $workspaceId, $threadId, $revision, $runtimeEpoch);
        if (($binding['status'] ?? '') !== 'ok') return self::refused((string)($binding['reason'] ?? 'Refresh the chat before reading permissions.'));
        if (($binding['state'] ?? '') !== 'bound') {
            return self::fallback((string)($binding['reason'] ?? 'No conversation is linked to this workspace.'));
        }
        if (($this->acpChecker)($workspaceId)) return $this->acpRequests($workspaceId, $threadId, $revision, $runtimeEpoch);
        if (($binding['agent'] ?? '') === 'claude-code') return $this->claudeRequests($workspaceId, $threadId, $binding);
        if (($binding['agent'] ?? '') !== 'codex-cli') {
            return self::fallback('Permission answers from chat are not available for this agent.');
        }
        if (!(($this->permissionEnabled)($workspaceId))) {
            return self::fallback('Allow permission answers from chat is Off.');
        }

        $result = ($this->approvalReader)($workspaceId, $threadId, $revision, $runtimeEpoch);
        if (($result['status'] ?? '') !== 'ok') {
            return self::fallback((string)($result['message'] ?? 'Permission requests are not available.'));
        }
        return [
            'status' => 'ok',
            'permissionAnswersEnabled' => true,
            'permissionRequests' => is_array($result['permissionRequests'] ?? null) ? $result['permissionRequests'] : [],
            'fallbackAction' => null,
        ];
    }

    /** @return array<string,mixed> */
    public function answer(
        string $routeWorkspaceId,
        string $workspaceId,
        string $threadId,
        int $revision,
        int $runtimeEpoch,
        string $requestId,
        string $decision
    ): array {
        if ((string)(($this->actor)()['type'] ?? '') !== 'human') {
            return self::refused('Only a person can answer a permission request.');
        }
        if (preg_match('/^[a-f0-9]{32}$/D', $requestId) !== 1
            || !in_array($decision, ['accept', 'decline', 'cancel'], true)) {
            return self::refused('That permission answer is not valid. Refresh the chat.');
        }

        $binding = $this->checkedBinding($routeWorkspaceId, $workspaceId, $threadId, $revision, $runtimeEpoch);
        if (($binding['status'] ?? '') !== 'ok') return self::refused((string)($binding['reason'] ?? 'Refresh the chat before answering.'));
        if (($binding['state'] ?? '') === 'bound' && ($this->acpChecker)($workspaceId)) {
            return $this->acpAnswer($workspaceId, $threadId, $revision, $runtimeEpoch, $requestId, $decision);
        }
        if (($binding['state'] ?? '') === 'bound' && ($binding['agent'] ?? '') === 'claude-code') {
            return $this->claudeAnswerFor($workspaceId, $threadId, $binding, $requestId, $decision);
        }
        if (($binding['state'] ?? '') !== 'bound' || ($binding['agent'] ?? '') !== 'codex-cli') {
            return self::refused('This permission request is no longer linked to this Codex conversation. Open terminal.');
        }
        if (!(($this->permissionEnabled)($workspaceId))) {
            return self::refused('Allow permission answers from chat is Off. Open terminal.');
        }

        return ($this->approvalAnswer)($workspaceId, $threadId, $revision, $runtimeEpoch, $requestId, $decision);
    }

    /**
     * #1559 (WEB_CHAT_CLAUDE_QUESTIONS.md): the permission questions of Claude Code. The terminal shows each one at the same time. With the
     * setting Off the cards still show, with no answers, so the person knows that the agent waits.
     * @param array<string,mixed> $binding
     * @return array<string,mixed>
     */
    private function claudeRequests(string $workspaceId, string $threadId, array $binding): array
    {
        $cards = array_values(array_filter(array_map([ClaudeAskCards::class, 'card'], ($this->claudeAsks)($workspaceId, $threadId, $binding))));
        $enabled = (bool)(($this->permissionEnabled)($workspaceId));
        return ['status' => 'ok', 'permissionAnswersEnabled' => $enabled, 'permissionRequests' => $cards, 'fallbackAction' => $enabled ? null : 'Open terminal'];
    }

    /** @param array<string,mixed> $binding @return array<string,mixed> */
    private function claudeAnswerFor(string $workspaceId, string $threadId, array $binding, string $requestId, string $decision): array
    {
        if (!(($this->permissionEnabled)($workspaceId))) return self::refused('Allow permission answers from chat is Off. Open terminal.');
        foreach (($this->claudeAsks)($workspaceId, $threadId, $binding) as $ask) {
            if ($ask['id'] !== $requestId) continue;
            $answer = ClaudeAskCards::decision($ask, $decision);
            if ($answer === null) return self::refused('That answer is not possible here. Open terminal.');
            if (!(($this->claudeAnswer)($workspaceId, $requestId, $answer))) break;
            LogService::log("Permission question of Claude Code answered in the chat: " . ($decision === 'accept' ? 'yes' : 'no') . " (workspace $workspaceId)", LogService::LOG_INFO, 'WebChatPermissionService');
            return ['status' => 'ok', 'resolved' => true, 'requestId' => $requestId];
        }
        return self::refused('This question is answered already, or it is gone.');
    }

    /**
     * Chat mode (ACP): the cards of the questions that wait in the bridge. A card offers only the non-persistent choices: the option of kind
     * allow_once as "accept" and reject_once as "decline", each with the agent's own name for it. An "always" option is never shown. A request
     * with neither says to answer in the terminal and offers "Cancel request" only.
     *
     * @return array<string,mixed>
     */
    private function acpRequests(string $workspaceId, string $threadId, int $revision, int $runtimeEpoch): array
    {
        if (!(($this->permissionEnabled)($workspaceId))) {
            // The person turned the setting Off while a question waited: the bridge answers "cancelled" and the card says so.
            $cancelled = (int)(($this->acpCancel)($workspaceId));
            return self::fallback($cancelled > 0
                ? 'Permission answers were turned off. The request was cancelled.'
                : 'Allow permission answers from chat is Off.');
        }
        $result = ($this->acpReader)($workspaceId, $threadId, $revision, $runtimeEpoch);
        if (($result['status'] ?? '') !== 'ok') return self::fallback('Permission requests are not available.');
        $cards = [];
        foreach (is_array($result['requests'] ?? null) ? $result['requests'] : [] as $request) {
            $card = is_array($request) ? self::acpCard($request) : null;
            if ($card !== null) $cards[] = $card;
            if (count($cards) >= 10) break;
        }
        return ['status' => 'ok', 'permissionAnswersEnabled' => true, 'permissionRequests' => $cards, 'fallbackAction' => null];
    }

    /** @return array<string,mixed> */
    private function acpAnswer(string $workspaceId, string $threadId, int $revision, int $runtimeEpoch, string $requestId, string $decision): array
    {
        if (!(($this->permissionEnabled)($workspaceId))) {
            ($this->acpCancel)($workspaceId);
            return self::refused('Allow permission answers from chat is Off. Open terminal.');
        }
        $stale = 'This permission request is no longer open. Refresh the chat.';
        $pending = ($this->acpReader)($workspaceId, $threadId, $revision, $runtimeEpoch);
        if (($pending['status'] ?? '') !== 'ok') return self::refused($stale);
        foreach (is_array($pending['requests'] ?? null) ? $pending['requests'] : [] as $request) {
            if (!is_array($request) || (string)($request['token'] ?? '') !== $requestId) continue;
            $card = self::acpCard($request);
            $advertised = $card === null ? [] : array_column($card['decisions'], 'value');
            if (!in_array($decision, $advertised, true)) return self::refused('That permission answer is not available for this request. Open terminal.');
            $outcome = ['outcome' => 'cancelled'];
            if ($decision !== 'cancel') {
                $kind = $decision === 'accept' ? 'allow_once' : 'reject_once';
                foreach ((array)($request['options'] ?? []) as $option) {
                    if (is_array($option) && ($option['kind'] ?? '') === $kind) {
                        $outcome = ['outcome' => 'selected', 'optionId' => (string)$option['optionId']];
                        break;
                    }
                }
            }
            $answer = ($this->acpAnswer)($workspaceId, $requestId, $outcome);
            if (($answer['status'] ?? '') !== 'ok') return self::refused((string)($answer['message'] ?? $stale));
            return ['status' => 'ok', 'resolved' => true, 'requestId' => $requestId];
        }
        return self::refused($stale);
    }

    /**
     * @param array<string,mixed> $request {token, title, detail, options}
     * @return ?array{requestId:string,method:string,title:string,detail:string,cwd:string,grantRoot:string,decisions:list<array{value:string,label:string}>}
     */
    private static function acpCard(array $request): ?array
    {
        $token = (string)($request['token'] ?? '');
        if (preg_match('/^[a-f0-9]{32}$/D', $token) !== 1) return null;
        $once = null;
        $reject = null;
        foreach ((array)($request['options'] ?? []) as $option) {
            if (!is_array($option)) continue;
            if (($option['kind'] ?? '') === 'allow_once' && $once === null) $once = (string)($option['name'] ?? '');
            if (($option['kind'] ?? '') === 'reject_once' && $reject === null) $reject = (string)($option['name'] ?? '');
        }
        $decisions = [];
        if ($once !== null) $decisions[] = ['value' => 'accept', 'label' => $once !== '' ? $once : 'Allow once'];
        if ($reject !== null) $decisions[] = ['value' => 'decline', 'label' => $reject !== '' ? $reject : 'Reject'];
        $detail = (string)($request['detail'] ?? '');
        if ($decisions === []) {
            $decisions[] = ['value' => 'cancel', 'label' => 'Cancel request'];
            $detail = trim($detail . ' This question needs an answer the chat cannot give. Stop the turn or switch to the terminal.');
        }
        return [
            'requestId' => $token,
            'method' => 'session/request_permission',
            'title' => (string)($request['title'] ?? ''),
            'detail' => $detail,
            'cwd' => '',
            'grantRoot' => '',
            'decisions' => $decisions,
        ];
    }

    /** @return array<string,mixed> */
    private function checkedBinding(string $routeWorkspaceId, string $workspaceId, string $threadId, int $revision, int $runtimeEpoch): array
    {
        if ($threadId === '' || $revision < 1 || $runtimeEpoch < 1) {
            return ['status' => 'refused', 'reason' => 'Refresh the chat before reading permissions.'];
        }
        $binding = $this->bindings->read($routeWorkspaceId, $workspaceId, $threadId, $revision, $runtimeEpoch);
        if (($binding['status'] ?? '') !== 'ok') return $binding;
        if (($binding['state'] ?? '') === 'bound'
            && (($binding['conversationId'] ?? null) !== $threadId
                || ($binding['bindingRevision'] ?? null) !== $revision
                || ($binding['runtimeEpoch'] ?? null) !== $runtimeEpoch)) {
            return ['status' => 'refused', 'reason' => 'The conversation changed. Refresh the chat before answering.'];
        }
        return $binding;
    }

    /** The effective setting "Allow permission answers from chat" of one workspace, read from the saved settings (the bridge asks it every few seconds). */
    public static function answersEnabledFor(string $workspaceId): bool
    {
        return self::permissionAnswersEnabled($workspaceId);
    }

    /**
     * #1559: the default of "Allow permission answers from chat" is On since 28 Dec 2026. The settings file of an older server holds the old
     * default Off, so it is turned On once. The marker is on the flash drive. A workspace with its own choice keeps it, and a person who turns
     * it Off later keeps that, too. The Activity tray records the change.
     */
    public static function applyDefaultOnce(?string $marker = null): bool
    {
        $marker = $marker ?? SecretPaths::flashRoot() . '/data/.chat-permission-answers-on';
        if (is_file($marker)) return false;
        try {
            if (!is_dir(dirname($marker)) || @file_put_contents($marker, "1\n") === false) return false;   // no marker, no change: else it repeats
            if ((string)(ConfigService::getConfig()['chat_permission_answers'] ?? '1') === '1') return false;
            $before = ProtectionChangeRecorder::$sourceNote;
            ProtectionChangeRecorder::$sourceNote = 'the update of the plugin: the default is On now';
            try { return (bool)ConfigService::saveConfig(['chat_permission_answers' => '1'], false); } finally { ProtectionChangeRecorder::$sourceNote = $before; }
        } catch (\Throwable $e) {
            LogService::log('The new default of permission answers from chat was not applied: ' . $e->getMessage(), LogService::LOG_WARN, 'WebChatPermissionService');
            return false;
        }
    }

    private static function permissionAnswersEnabled(string $workspaceId): bool
    {
        foreach (ConfigService::getWorkspaces()['sessions'] ?? [] as $workspace) {
            if (!is_array($workspace) || (string)($workspace['id'] ?? '') !== $workspaceId) continue;
            $effective = GuardPolicy::effectiveForLaunch($workspace);
            return !empty($effective['permissionAnswers']);
        }
        return false;
    }

    /** @return array<string,mixed> */
    private static function fallback(string $message): array
    {
        return [
            'status' => 'ok',
            'permissionAnswersEnabled' => false,
            'permissionRequests' => [],
            'fallbackAction' => 'Open terminal',
            'message' => $message,
        ];
    }

    /** @return array<string,mixed> */
    private static function refused(string $message): array
    {
        return [
            'status' => 'error',
            'permissionAnswersEnabled' => false,
            'permissionRequests' => [],
            'fallbackAction' => 'Open terminal',
            'message' => $message,
        ];
    }
}
