<?php
/**
 * <module_context>
 *     <name>HistoryCarryOpencode2</name>
 *     <description>Chat-history carry for OpenCode 2. One shared database for every OpenCode 2 workspace of
 *     the user: .local/share/opencode2-xdg/data/opencode/opencode.db, table session_v2 (research
 *     agent-history-paths.md). Only the rows of the moved session move. Same agent version required.</description>
 *     <dependencies>HistoryCarryDb</dependencies>
 *     <constraints>The tables credential, account, control_account and account_state are never read.</constraints>
 * </module_context>
 */

namespace AICliAgents\Services;

final class HistoryCarryOpencode2 extends HistoryCarryDb {
    public function agentId(): string { return 'opencode2'; }
    protected function sessionTables(): array { return ['session_v2']; }
    protected function dbRel(array $ctx, string $side): ?string { return '.local/share/opencode2-xdg/data/opencode/opencode.db'; }
}
