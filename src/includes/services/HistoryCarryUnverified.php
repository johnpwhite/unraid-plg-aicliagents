<?php
/**
 * <module_context>
 *     <name>HistoryCarryUnverified</name>
 *     <description>The chat-history decision for an agent whose history layout is not verified on a real
 *     install (or that the plugin cannot resume). It carries nothing. extract() answers "not carried" with
 *     the reason, so the move dialog shows the line and the agent gets a hand-over note.</description>
 *     <dependencies>HistoryCarryBase</dependencies>
 *     <constraints>Never touches a file. Promote an agent to a real adapter only after its layout is checked
 *     on a real install (research agent-history-paths.md, section 3, item 10).</constraints>
 * </module_context>
 */

namespace AICliAgents\Services;

final class HistoryCarryUnverified extends HistoryCarryBase {
    private string $agent;
    private string $carry;
    private string $reason;

    public function __construct(string $agentId, string $carry, string $reason) {
        $this->agent = $agentId;
        $this->carry = $carry;
        $this->reason = $reason;
    }

    public function agentId(): string { return $this->agent; }

    public function decision(): array {
        return ['carry' => $this->carry, 'reason' => $this->reason, 'needs_same_version' => false, 'moves_data' => false];
    }

    public function extract(array $ctx): array { return $this->nothing($this->reason); }

    public function place(array $ctx, WorkspaceMovePathMap $pathMap): array {
        return ['ok' => true, 'placed' => false, 'chat_id' => '', 'notes' => [$this->reason]];
    }

    public function verify(array $ctx): bool { return false; }
}
