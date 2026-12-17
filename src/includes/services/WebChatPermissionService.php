<?php
declare(strict_types=1);

namespace AICliAgents\Services;

use Closure;

/** Reads and answers supported Codex permission requests for one checked chat binding. */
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

    /** Callbacks keep tests on fixtures and do not use the live workspace store. */
    public function __construct(
        ?WorkspaceBindingService $bindings = null,
        ?callable $permissionEnabled = null,
        ?callable $approvalReader = null,
        ?callable $approvalAnswer = null,
        ?callable $actor = null
    ) {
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
    }

    /** @return array<string,mixed> */
    public function requests(string $routeWorkspaceId, string $workspaceId, string $threadId, int $revision, int $runtimeEpoch): array
    {
        $binding = $this->checkedBinding($routeWorkspaceId, $workspaceId, $threadId, $revision, $runtimeEpoch);
        if (($binding['status'] ?? '') !== 'ok') return self::refused((string)($binding['reason'] ?? 'Refresh the chat before reading permissions.'));
        if (($binding['state'] ?? '') !== 'bound') {
            return self::fallback((string)($binding['reason'] ?? 'No conversation is linked to this workspace.'));
        }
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
        if (($binding['state'] ?? '') !== 'bound' || ($binding['agent'] ?? '') !== 'codex-cli') {
            return self::refused('This permission request is no longer linked to this Codex conversation. Open terminal.');
        }
        if (!(($this->permissionEnabled)($workspaceId))) {
            return self::refused('Allow permission answers from chat is Off. Open terminal.');
        }

        return ($this->approvalAnswer)($workspaceId, $threadId, $revision, $runtimeEpoch, $requestId, $decision);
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
                || ($binding['runtimeEpoch'] ?? null) !== $runtimeEpoch
                || ($binding['runtimeEpoch'] ?? null) === null)) {
            return ['status' => 'refused', 'reason' => 'The conversation changed. Refresh the chat before answering.'];
        }
        return $binding;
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
