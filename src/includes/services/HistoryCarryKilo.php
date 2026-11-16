<?php
/**
 * <module_context>
 *     <name>HistoryCarryKilo</name>
 *     <description>Chat-history carry for Kilo Code. One shared database, .local/share/kilo/kilo.db, table
 *     session. Only the rows of the moved session move. Same agent version required.</description>
 *     <dependencies>HistoryCarryDb</dependencies>
 *     <constraints>The credential tables are never read. The WAL is checkpointed before the read.</constraints>
 * </module_context>
 */

namespace AICliAgents\Services;

final class HistoryCarryKilo extends HistoryCarryDb {
    public function agentId(): string { return 'kilocode'; }
    protected function sessionTables(): array { return ['session']; }
    protected function dbRel(array $ctx, string $side): ?string { return '.local/share/kilo/kilo.db'; }
}
