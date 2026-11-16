<?php
/**
 * <module_context>
 *     <name>HistoryCarryAntigravity</name>
 *     <description>Chat-history carry for Antigravity CLI. Moves .gemini/antigravity-cli/conversations/&lt;uuid&gt;.db
 *     (or .pb) and the folder brain/&lt;uuid&gt;/. On the target the entry of the target folder is written into
 *     cache/last_conversations.json (the plugin reads it first to find the conversation id).</description>
 *     <dependencies>HistoryCarryBase, HistoryCarrySqlite</dependencies>
 *     <constraints>A .db conversation is checkpointed (WAL) first, so the copy holds the whole conversation
 *     and the -wal and -shm files stay behind. The conversation content may hold the old folder in tool
 *     output: it is not rewritten (a .pb file is binary), which does not affect resume. The index
 *     conversation_summaries.db is not carried.</constraints>
 * </module_context>
 */

namespace AICliAgents\Services;

final class HistoryCarryAntigravity extends HistoryCarryBase {
    private const BASE = '.gemini/antigravity-cli';

    public function agentId(): string { return 'antigravity-cli'; }

    public function decision(): array {
        return ['carry' => 'carry', 'reason' => 'The conversation file, its brain folder and its index entry move.', 'needs_same_version' => false, 'moves_data' => true];
    }

    public function extract(array $ctx): array {
        $home = $this->home($ctx);
        $stage = $this->stage($ctx);
        $id = $this->sessionId($ctx);
        if ($id === '') return $this->nothing('no conversation yet');
        if (!$this->isUuid($id)) return $this->failed('chat id is not an Antigravity conversation id');
        if ($home === '' || $stage === '' || !$this->mkdir($stage)) return $this->failed('no home or no stage folder');

        $kind = null;
        foreach (['db', 'pb'] as $ext) if (is_file($home . '/' . self::BASE . '/conversations/' . $id . '.' . $ext)) { $kind = $ext; break; }
        if ($kind === null) return $this->failed('session_not_found');
        $notes = [];
        $rel = self::BASE . '/conversations/' . $id . '.' . $kind;
        $keepWal = false;
        if ($kind === 'db') {
            $checkpointed = false;
            if (HistoryCarrySqlite::available()) {
                $db = HistoryCarrySqlite::open($home . '/' . $rel);
                if ($db !== null) {
                    try { $db->query('PRAGMA wal_checkpoint(TRUNCATE)'); $checkpointed = true; } catch (\Throwable $e) { $notes[] = 'WAL checkpoint failed.'; }
                    $db->close();
                }
            }
            $keepWal = !$checkpointed;
        }
        if (!$this->copyIn($home, $rel, $stage)) return $this->failed('copy_failed');
        if ($keepWal) {
            foreach (['-wal', '-shm'] as $sfx) $this->copyIn($home, $rel . $sfx, $stage);
            $notes[] = 'No checkpoint possible: the -wal and -shm files are carried too.';
        }
        $this->copyTreeIn($home, self::BASE . '/brain/' . $id, $stage);

        return $this->finishPart($stage, [
            'session_id' => $id,
            'agent_version' => $this->version($ctx),
            'conversation_rel' => $rel,
            'source_launch_dir' => (string)($ctx['launchDir'] ?? ''),
            'source_workspace_path' => (string)($ctx['workspacePath'] ?? ''),
            'notes' => $notes,
        ]);
    }

    public function place(array $ctx, WorkspaceMovePathMap $pathMap): array {
        $home = $this->home($ctx);
        $stage = $this->stage($ctx);
        $meta = $this->readMeta($stage);
        $launch = rtrim((string)($ctx['launchDir'] ?? ''), '/');
        if ($meta === null || $home === '' || $launch === '') return $this->placeFailed('part_missing_or_no_target_folder');
        $id = (string)($meta['session_id'] ?? '');
        if (!$this->isUuid($id)) return $this->placeFailed('bad_session_id');
        $n = 0;
        foreach ((array)($meta['files'] ?? []) as $f) {
            $rel = (string)($f['rel'] ?? '');
            if (strpos($rel, 'files/' . self::BASE . '/') !== 0) continue;
            if (!$this->copyOut($stage, substr($rel, 6), $home)) return $this->placeFailed('write_failed:' . $rel, $id);
            $n++;
        }
        if ($n === 0) return $this->placeFailed('empty_part', $id);

        // The index: target folder (and the workspace path) -> conversation id.
        $idxRel = self::BASE . '/cache/last_conversations.json';
        $idx = [];
        if (is_file($home . '/' . $idxRel)) {
            $j = json_decode((string)file_get_contents($home . '/' . $idxRel), true);
            if (is_array($j)) $idx = $j;
        }
        foreach (array_unique(array_filter([$launch, rtrim((string)($ctx['workspacePath'] ?? ''), '/')], static fn($s) => $s !== '')) as $key) $idx[$key] = $id;
        if (!$this->writeAtomic($home . '/' . $idxRel, (string)json_encode($idx, JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT))) return $this->placeFailed('index_write_failed', $id);
        return ['ok' => true, 'placed' => true, 'chat_id' => $id, 'notes' => ["files written: $n", 'index entry written']];
    }

    protected function removeExtra(array $ctx): void {
        $home = $this->home($ctx);
        $meta = $this->readMeta($this->stage($ctx));
        $id = (string)(($meta['session_id'] ?? '') ?: $this->sessionId($ctx));
        $file = $home . '/' . self::BASE . '/cache/last_conversations.json';
        if ($home === '' || $id === '' || !is_file($file)) return;
        $j = json_decode((string)file_get_contents($file), true);
        if (!is_array($j)) return;
        foreach ($j as $k => $v) if ($v === $id) unset($j[$k]);   // only the entries that point at the moved conversation
        $this->writeAtomic($file, (string)json_encode($j, JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT));
    }

    public function verify(array $ctx): bool {
        $home = $this->home($ctx);
        $id = $this->sessionId($ctx);
        $launch = rtrim((string)($ctx['launchDir'] ?? ''), '/');
        if ($home === '' || $id === '' || $launch === '') return false;
        $has = is_file($home . '/' . self::BASE . '/conversations/' . $id . '.db') || is_file($home . '/' . self::BASE . '/conversations/' . $id . '.pb');
        $j = json_decode((string)@file_get_contents($home . '/' . self::BASE . '/cache/last_conversations.json'), true);
        return $has && is_array($j) && ($j[$launch] ?? ($j[rtrim((string)($ctx['workspacePath'] ?? ''), '/')] ?? null)) === $id;
    }
}
