<?php
/**
 * <module_context>
 *     <name>HistoryCarryOpencode</name>
 *     <description>Chat-history carry for OpenCode v1. The plugin keeps one store for each workspace folder:
 *     .local/share/aicli-opencode/ws-&lt;key&gt;/opencode/opencode.db, with key = first 16 characters of
 *     sha1("&lt;user&gt;:&lt;launch folder&gt;") (aicli-shell.sh). The store was seeded from a shared database,
 *     so it holds other workspaces' rows. The carry reduces it to the moved session and writes it under the
 *     key of the target folder. Same agent version required.</description>
 *     <dependencies>HistoryCarryDb</dependencies>
 *     <constraints>On the target a sentinel file .aicli-migrated is written, so the launcher does not seed or
 *     adopt another store over it. The key hashes the launch folder, which the launcher gets from $PWD.</constraints>
 * </module_context>
 */

namespace AICliAgents\Services;

final class HistoryCarryOpencode extends HistoryCarryDb {
    public function agentId(): string { return 'opencode'; }
    protected function sessionTables(): array { return ['session', 'session_v2']; }

    /** The store key of a folder, as aicli-shell.sh computes it. */
    public static function storeKey(string $user, string $path): string {
        return 'ws-' . substr(sha1($user . ':' . $path), 0, 16);
    }

    protected function dbRel(array $ctx, string $side): ?string {
        $user = (string)($ctx['user'] ?? 'root');
        $home = $this->home($ctx);
        $cands = array_values(array_unique(array_filter([
            rtrim((string)($ctx['launchDir'] ?? ''), '/'),
            rtrim((string)($ctx['workspacePath'] ?? ''), '/'),
        ], static fn($s) => $s !== '')));
        if ($cands === []) return null;
        $rel = static fn(string $p): string => '.local/share/aicli-opencode/' . self::storeKey($user, $p) . '/opencode/opencode.db';
        if ($side === 'target') return $rel($cands[0]);
        foreach ($cands as $p) if (is_file($home . '/' . $rel($p))) return $rel($p);
        return null;
    }

    protected function afterPlace(array $ctx, string $dbRel): void {
        $dir = $this->home($ctx) . '/' . dirname($dbRel);
        @touch($dir . '/.aicli-migrated');
    }
}
