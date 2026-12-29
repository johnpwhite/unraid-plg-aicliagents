<?php
declare(strict_types=1);

namespace AICliAgents\Services;

use Closure;

/** Reads the current conversation binding for one workspace. */
final class WorkspaceBindingService
{
    /** @var Closure(string):(?array) */
    private Closure $workspaceLookup;
    /** @var Closure(string):(?array) */
    private Closure $bindingLookup;
    /** @var Closure(string,string):(?int) */
    private Closure $runtimeEpochLookup;
    /** @var Closure(string,string,string):(?bool) */
    private Closure $conversationExistsLookup;
    private Closure $liveLinkCapture;
    /** @var Closure(string,string,string,string,int):bool */
    private Closure $newConversationFollow;

    /** #1383: agents whose own files name the live conversation of a folder (TerminalHandler::discoverLatestSessionId). */
    public const LIVE_LINK_AGENTS = ['claude-code', 'codex-cli', 'opencode2', 'kilocode', 'opencode', 'muse-code'];

    /**
     * Test callbacks provide workspace data without reading plugin state.
     * Production uses the workspace list, resume record, tmux list, and agent store.
     */
    public function __construct(
        ?callable $workspaceLookup = null,
        ?callable $bindingLookup = null,
        ?callable $runtimeEpochLookup = null,
        ?callable $conversationExistsLookup = null,
        ?callable $liveLinkCapture = null,
        ?callable $newConversationFollow = null
    ) {
        // A test that replaces the record of the workspace reads no real store.
        $this->newConversationFollow = $newConversationFollow !== null
            ? Closure::fromCallable($newConversationFollow)
            : ($bindingLookup !== null ? static fn(): bool => false
                : static fn(string $id, string $agent, string $path, string $conversation, int $since): bool =>
                    ConfigService::followNewConversation($id, $agent, $path, $conversation, $since));
        $this->workspaceLookup = $workspaceLookup !== null
            ? Closure::fromCallable($workspaceLookup)
            : static fn(string $id): ?array => self::findWorkspace($id);
        $this->bindingLookup = $bindingLookup !== null
            ? Closure::fromCallable($bindingLookup)
            : static fn(string $id): ?array => ConfigService::workspaceResumeRecord($id);
        $this->runtimeEpochLookup = $runtimeEpochLookup !== null
            ? Closure::fromCallable($runtimeEpochLookup)
            : static fn(string $id, string $agent): ?int => self::currentRuntimeEpoch($id, $agent);
        $this->conversationExistsLookup = $conversationExistsLookup !== null
            ? Closure::fromCallable($conversationExistsLookup)
            : static fn(string $agent, string $conversation, string $path): ?bool =>
                ConfigService::conversationExistsOnDisk($agent, $conversation, $path);
        $this->liveLinkCapture = $liveLinkCapture !== null
            ? Closure::fromCallable($liveLinkCapture)
            : static fn(string $id, string $agent, string $path, int $since): bool =>
                ConfigService::captureLiveConversationLink($id, $agent, $path, $since);
    }

    /**
     * Read the binding selected by the server route.
     * Expected values make a stale page fail before a history reader runs.
     *
     * @return array{status:string,workspaceId:string,agent:string,workspacePath:string,conversationId:?string,bindingRevision:?int,runtimeEpoch:?int,state:string,reason:string}
     */
    public function read(
        string $routeWorkspaceId,
        string $requestedWorkspaceId,
        ?string $expectedConversationId = null,
        ?int $expectedBindingRevision = null,
        ?int $expectedRuntimeEpoch = null,
        bool $allowScreen = false
    ): array {
        if (!self::validWorkspaceId($routeWorkspaceId) || $requestedWorkspaceId !== $routeWorkspaceId) {
            return self::refused($routeWorkspaceId, '', 'This workspace cannot read another workspace\'s conversation.');
        }

        $workspace = ($this->workspaceLookup)($routeWorkspaceId);
        if (!is_array($workspace) || (string)($workspace['id'] ?? '') !== $routeWorkspaceId) {
            return self::refused($routeWorkspaceId, '', 'This workspace is not available.');
        }

        $agentId = trim((string)($workspace['agentId'] ?? ''));
        $path = (string)($workspace['path'] ?? '');
        if ($agentId === '' || $path === '') {
            return self::refused($routeWorkspaceId, $agentId, 'This workspace is not available.');
        }

        $binding = $this->ownBinding($routeWorkspaceId, $agentId);
        // #1383: the link of a fresh Claude or Codex run is saved only when it closes. With no record at all and a
        // running agent, ask once for this workspace's own conversation since the run started, then read the record again.
        // The capture refuses a folder that another open workspace shares, so it never takes a sibling's conversation.
        if ($binding === null && in_array($agentId, self::LIVE_LINK_AGENTS, true)) {
            $since = ($this->runtimeEpochLookup)($routeWorkspaceId, $agentId);
            if ($since !== null && ($this->liveLinkCapture)($routeWorkspaceId, $agentId, $path, $since)) {
                $binding = $this->ownBinding($routeWorkspaceId, $agentId);
            }
        }
        // #1515: /clear and /new open a new conversation while the agent runs. The link moves with it.
        if (is_array($binding) && trim((string)($binding['chat_id'] ?? '')) !== '' && in_array($agentId, self::LIVE_LINK_AGENTS, true)) {
            $since = ($this->runtimeEpochLookup)($routeWorkspaceId, $agentId);
            if ($since !== null && ($this->newConversationFollow)($routeWorkspaceId, $agentId, $path, trim((string)$binding['chat_id']), $since)) {
                $binding = $this->ownBinding($routeWorkspaceId, $agentId);
            }
        }
        if (is_array($binding)
            && (self::normalisePath((string)($binding['path'] ?? '')) !== self::normalisePath($path)
                || (string)($binding['agent'] ?? '') !== $agentId
                || (isset($binding['workspace_id']) && (string)$binding['workspace_id'] !== $routeWorkspaceId))) {
            return self::refused($routeWorkspaceId, $agentId, 'This conversation is linked to a different workspace.');
        }

        $runtimeEpoch = ($this->runtimeEpochLookup)($routeWorkspaceId, $agentId);
        $conversationId = is_array($binding) ? trim((string)($binding['chat_id'] ?? '')) : '';
        $bindingRevision = $conversationId === '' ? null : self::bindingRevision($binding);

        // #1417: an agent with no linked conversation shows its screen under the page id "screen:<workspace id>". The chat controls
        // (Stop, model, commands, activity) ask for it with $allowScreen. Only the own id of this workspace counts, and only while
        // nothing is linked. The answer is a bound screen binding with revision 1, as the history read gives it.
        $unlinked = $conversationId === '' || in_array(is_array($binding) ? (string)($binding['state'] ?? '') : '', ['unbound', 'not_linked'], true);
        // L3: only an agent kind that reads its chat from the screen (the rule of WebChatService::read) takes this id.
        // An agent with a reader still shows its screen while no conversation is linked (WEB_CHAT_MORE_AGENTS.md R8).
        $screenKind = !in_array($agentId, ['claude-code', 'codex-cli', 'opencode2'], true);
        if ($allowScreen && $screenKind && $unlinked && $expectedConversationId === 'screen:' . $routeWorkspaceId
            && ($expectedBindingRevision === null || $expectedBindingRevision === 1)) {
            if ($expectedRuntimeEpoch !== null && $expectedRuntimeEpoch !== $runtimeEpoch) {
                return self::refused($routeWorkspaceId, $agentId, 'This workspace has restarted. Refresh the chat before reading it.');
            }
            return self::result($routeWorkspaceId, $agentId, $path, 'screen:' . $routeWorkspaceId, 1, $runtimeEpoch, 'bound', '');
        }

        if ($expectedConversationId !== null && $expectedConversationId !== $conversationId) {
            return self::refused($routeWorkspaceId, $agentId, 'The conversation changed. Refresh the chat before reading it.');
        }
        if ($expectedBindingRevision !== null && $expectedBindingRevision !== $bindingRevision) {
            return self::refused($routeWorkspaceId, $agentId, 'The conversation changed. Refresh the chat before reading it.');
        }
        if ($expectedRuntimeEpoch !== null && $expectedRuntimeEpoch !== $runtimeEpoch) {
            return self::refused($routeWorkspaceId, $agentId, 'This workspace has restarted. Refresh the chat before reading it.');
        }

        $savedState = is_array($binding) ? (string)($binding['state'] ?? '') : '';
        if ($savedState !== '' && !in_array($savedState, ['bound', 'unbound', 'not_linked', 'lost', 'archived'], true)) {
            return self::refused($routeWorkspaceId, $agentId, 'The saved conversation state cannot be verified. Refresh the chat before reading it.');
        }
        if ($conversationId === '' || in_array($savedState, ['unbound', 'not_linked'], true)) {
            return self::result($routeWorkspaceId, $agentId, $path, null, null, $runtimeEpoch, 'not_linked', 'No conversation is linked to this workspace.');
        }
        if ($savedState === 'archived') {
            return self::result($routeWorkspaceId, $agentId, $path, $conversationId, $bindingRevision, $runtimeEpoch, 'archived', 'The linked conversation has been archived.');
        }
        if ($savedState === 'lost') {
            return self::result($routeWorkspaceId, $agentId, $path, $conversationId, $bindingRevision, $runtimeEpoch, 'lost', 'The linked conversation is no longer available.');
        }

        $exists = ($this->conversationExistsLookup)($agentId, $conversationId, $path);
        if ($exists === false) {
            return self::result($routeWorkspaceId, $agentId, $path, $conversationId, $bindingRevision, $runtimeEpoch, 'lost', 'The linked conversation is no longer available.');
        }

        return self::result($routeWorkspaceId, $agentId, $path, $conversationId, $bindingRevision, $runtimeEpoch, 'bound', '');
    }

    /**
     * The saved link of this workspace, or null. A link that was made while the workspace had another agent does not count: it names a
     * conversation of that agent, and with it the chat stayed blocked after a change of the agent.
     */
    private function ownBinding(string $workspaceId, string $agentId): ?array
    {
        $binding = ($this->bindingLookup)($workspaceId);
        if (!is_array($binding)) return null;
        $other = (string)($binding['agent'] ?? '');
        $own = !isset($binding['workspace_id']) || (string)$binding['workspace_id'] === $workspaceId;
        return $own && $other !== '' && $other !== $agentId ? null : $binding;
    }

    private static function findWorkspace(string $workspaceId): ?array
    {
        foreach (ConfigService::getWorkspaces()['sessions'] ?? [] as $workspace) {
            if (is_array($workspace) && (string)($workspace['id'] ?? '') === $workspaceId) return $workspace;
        }
        return null;
    }

    /** tmux session creation time changes when the workspace runtime starts. */
    private static function currentRuntimeEpoch(string $workspaceId, string $agentId): ?int
    {
        foreach (ProcessManager::listAgentTmuxSessions() as $session) {
            if ((string)($session['id'] ?? '') !== $workspaceId) continue;
            if ((string)($session['agentId'] ?? '') !== $agentId) return null;
            $created = (int)($session['created'] ?? 0);
            return $created > 0 ? $created : null;
        }
        return null;
    }

    private static function bindingRevision(array $binding): int
    {
        $revision = (int)($binding['binding_revision'] ?? 0);
        if ($revision > 0) return $revision;
        $history = is_array($binding['history'] ?? null) ? $binding['history'] : [];
        return max(1, count($history) + 1);
    }

    private static function validWorkspaceId(string $workspaceId): bool
    {
        return preg_match('/^[A-Za-z0-9_-]{1,128}$/D', $workspaceId) === 1;
    }

    private static function normalisePath(string $path): string
    {
        $path = rtrim($path, '/');
        return $path === '' ? '/' : $path;
    }

    /** @return array{status:string,workspaceId:string,agent:string,workspacePath:string,conversationId:?string,bindingRevision:?int,runtimeEpoch:?int,state:string,reason:string} */
    private static function result(string $workspaceId, string $agent, string $workspacePath, ?string $conversationId, ?int $revision,
                                   ?int $runtimeEpoch, string $state, string $reason): array
    {
        return ['status' => 'ok', 'workspaceId' => $workspaceId, 'agent' => $agent,
            'workspacePath' => $workspacePath,
            'conversationId' => $conversationId, 'bindingRevision' => $revision,
            'runtimeEpoch' => $runtimeEpoch, 'state' => $state, 'reason' => $reason];
    }

    /** @return array{status:string,workspaceId:string,agent:string,workspacePath:string,conversationId:null,bindingRevision:null,runtimeEpoch:null,state:string,reason:string} */
    private static function refused(string $workspaceId, string $agent, string $reason): array
    {
        return ['status' => 'refused', 'workspaceId' => $workspaceId, 'agent' => $agent,
            'workspacePath' => '',
            'conversationId' => null, 'bindingRevision' => null, 'runtimeEpoch' => null,
            'state' => 'changed', 'reason' => $reason];
    }
}
