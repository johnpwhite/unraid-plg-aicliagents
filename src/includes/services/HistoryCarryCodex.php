<?php
/**
 * <module_context>
 *     <name>HistoryCarryCodex</name>
 *     <description>Chat-history carry for Codex CLI (docs/specs/WORKSPACE_MOVE_BETWEEN_SERVERS.md, table A).
 *     Moves the rollout file .codex/sessions/Y/M/D/rollout-*-&lt;uuid&gt;.jsonl, its row of the table threads in
 *     .codex/state_5.sqlite and its line of .codex/session_index.jsonl. On the target "cwd",
 *     "runtime_workspace_roots", threads.cwd and threads.rollout_path are rewritten.</description>
 *     <dependencies>HistoryCarryBase, HistoryCarrySqlite</dependencies>
 *     <constraints>Decision "partial: login binding unverified". The rollout holds account_scoped and
 *     creator_account_id of the source login; whether Codex resumes it under another login is not proven
 *     (spec check V3). They are left as they are. auth.json and thread_history_1.sqlite are never copied. A
 *     missing or different state_5.sqlite on the target is not fatal: the rollout and the index line are
 *     still placed and the note says the thread row was not inserted.</constraints>
 * </module_context>
 */

namespace AICliAgents\Services;

final class HistoryCarryCodex extends HistoryCarryBase {
    public function agentId(): string { return 'codex-cli'; }

    public function decision(): array {
        return ['carry' => 'partial', 'reason' => 'The conversation file and its index rows move. Whether Codex resumes it under another login is not verified.', 'needs_same_version' => false, 'moves_data' => true];
    }

    public function extract(array $ctx): array {
        $home = $this->home($ctx);
        $stage = $this->stage($ctx);
        $id = $this->sessionId($ctx);
        if ($id === '') return $this->nothing('no conversation yet');
        if (!$this->isUuid($id)) return $this->failed('chat id is not a Codex thread id');
        if ($home === '' || $stage === '' || !$this->mkdir($stage)) return $this->failed('no home or no stage folder');

        $hits = glob($home . '/.codex/sessions/*/*/*/rollout-*-' . $id . '.jsonl') ?: [];
        if ($hits === []) return $this->failed('session_not_found');
        $rolloutRel = ltrim(substr($hits[0], strlen($home)), '/');
        if (!$this->copyIn($home, $rolloutRel, $stage)) return $this->failed('copy_failed');

        $notes = ['Login binding of the rollout is unverified.'];
        // The threads row.
        $thread = null;
        if (HistoryCarrySqlite::available()) {
            $db = HistoryCarrySqlite::open($home . '/.codex/state_5.sqlite');
            if ($db !== null) {
                try {
                    try { $db->query('PRAGMA wal_checkpoint(TRUNCATE)'); } catch (\Throwable $e) { $notes[] = 'WAL checkpoint failed.'; }
                    if (in_array('threads', $db->tables(), true)) {
                        $r = $db->query('SELECT * FROM threads WHERE id = ?', [$id]);
                        if ($r !== []) $thread = $r[0];
                    }
                } catch (\Throwable $e) {
                    $notes[] = 'threads row not read: ' . $e->getMessage();
                } finally {
                    $db->close();
                }
            }
        } else {
            $notes[] = 'No SQLite support: the threads row is not carried.';
        }
        if ($thread !== null) {
            // Binary columns cannot travel as JSON text. Carry the text and number columns.
            foreach ($thread as $k => $v) if (is_string($v) && !mb_check_encoding($v, 'UTF-8')) unset($thread[$k]);
        } else {
            $notes[] = 'No threads row on the source.';
        }

        $indexLine = null;
        $fh = @fopen($home . '/.codex/session_index.jsonl', 'rb');
        if ($fh !== false) {
            while (($l = fgets($fh)) !== false) {
                if (strpos($l, $id) !== false) { $j = json_decode($l, true); if (is_array($j) && ($j['id'] ?? '') === $id) $indexLine = rtrim($l, "\r\n"); }
            }
            fclose($fh);
        }

        return $this->finishPart($stage, [
            'session_id' => $id,
            'agent_version' => $this->version($ctx),
            'rollout_rel' => $rolloutRel,
            'thread_row' => $thread,
            'index_line' => $indexLine,
            'source_launch_dir' => (string)($ctx['launchDir'] ?? ''),
            'source_workspace_path' => (string)($ctx['workspacePath'] ?? ''),
            'source_home' => $home,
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
        $rel = (string)($meta['rollout_rel'] ?? '');
        if (!$this->isUuid($id) || !preg_match('#^\.codex/sessions/\d{4}/\d{2}/\d{2}/rollout-[^/]+\.jsonl$#D', $rel)) return $this->placeFailed('bad_part');
        $map = $this->mapFor($pathMap, (string)($meta['source_launch_dir'] ?? ''), $launch);
        $map->add((string)($meta['source_workspace_path'] ?? ''), (string)($ctx['workspacePath'] ?? ''));

        $rewrite = function (string $line) use ($map): string {
            $line = $this->rewriteJsonStringField($line, 'cwd', $map);
            return $this->rewriteJsonStringList($line, 'runtime_workspace_roots', $map);
        };
        if (!$this->copyOut($stage, $rel, $home, null, $rewrite)) return $this->placeFailed('write_failed:' . $rel, $id);
        $notes = ['rollout placed'];

        // The threads row.
        $row = $meta['thread_row'] ?? null;
        $dbFile = $home . '/.codex/state_5.sqlite';
        if (is_array($row) && HistoryCarrySqlite::available() && is_file($dbFile)) {
            $db = HistoryCarrySqlite::open($dbFile);
            try {
                if ($db !== null && in_array('threads', $db->tables(), true)) {
                    $have = $db->columns('threads');
                    if (isset($row['cwd']) && is_string($row['cwd'])) $row['cwd'] = $map->rewritePath($row['cwd']) ?? $row['cwd'];
                    $row['rollout_path'] = $home . '/' . $rel;
                    $cols = [];
                    $vals = [];
                    foreach ($row as $k => $v) if (in_array($k, $have, true) && !is_array($v)) { $cols[] = HistoryCarrySqlite::q((string)$k); $vals[] = $v; }
                    $db->exec('INSERT OR REPLACE INTO threads (' . implode(',', $cols) . ') VALUES (' . implode(',', array_fill(0, count($cols), '?')) . ')', $vals);
                    $notes[] = 'threads row inserted';
                } else {
                    $notes[] = 'threads table not found on the target: row not inserted';
                }
            } catch (\Throwable $e) {
                $notes[] = 'threads row not inserted: ' . $e->getMessage();
            } finally {
                if ($db !== null) $db->close();
            }
        } elseif (is_array($row)) {
            $notes[] = 'Target has no state_5.sqlite yet: the thread row was not inserted. Codex lists the thread from the rollout.';
        }

        // The index line.
        $line = $meta['index_line'] ?? null;
        if (is_string($line) && $line !== '') {
            $idx = $home . '/.codex/session_index.jsonl';
            $cur = is_file($idx) ? (string)file_get_contents($idx) : '';
            if (strpos($cur, '"' . $id . '"') === false) {
                if ($cur !== '' && substr($cur, -1) !== "\n") $cur .= "\n";
                $this->writeAtomic($idx, $cur . $line . "\n");
                $notes[] = 'index line added';
            }
        }
        return ['ok' => true, 'placed' => true, 'chat_id' => $id, 'notes' => $notes];
    }

    protected function removeExtra(array $ctx): void {
        $home = $this->home($ctx);
        $meta = $this->readMeta($this->stage($ctx));
        $id = (string)(($meta['session_id'] ?? '') ?: $this->sessionId($ctx));
        if ($home === '' || !$this->isUuid($id)) return;
        $dbFile = $home . '/.codex/state_5.sqlite';
        if (HistoryCarrySqlite::available() && is_file($dbFile)) {
            $db = HistoryCarrySqlite::open($dbFile);
            try {
                if ($db !== null && in_array('threads', $db->tables(), true)) $db->exec('DELETE FROM threads WHERE id = ?', [$id]);
            } catch (\Throwable $e) {
            } finally {
                if ($db !== null) $db->close();
            }
        }
        $idx = $home . '/.codex/session_index.jsonl';
        if (is_file($idx)) {
            $keep = [];
            foreach (explode("\n", (string)file_get_contents($idx)) as $l) {
                if ($l !== '' && strpos($l, '"' . $id . '"') === false) $keep[] = $l;
            }
            $this->writeAtomic($idx, $keep === [] ? '' : implode("\n", $keep) . "\n");
        }
    }

    public function verify(array $ctx): bool {
        $home = $this->home($ctx);
        $id = $this->sessionId($ctx);
        $launch = rtrim((string)($ctx['launchDir'] ?? ''), '/');
        if ($home === '' || $id === '' || $launch === '') return false;
        $hits = glob($home . '/.codex/sessions/*/*/*/rollout-*-' . $id . '.jsonl') ?: [];
        if ($hits === []) return false;
        $fh = @fopen($hits[0], 'rb');
        if ($fh === false) return false;
        $first = fgets($fh);
        fclose($fh);
        $j = is_string($first) ? json_decode($first, true) : null;
        $p = is_array($j) ? ($j['payload'] ?? null) : null;
        if (!is_array($p) || ($p['id'] ?? '') !== $id) return false;
        $cwd = rtrim((string)($p['cwd'] ?? ''), '/');
        return $cwd === $launch || $cwd === rtrim((string)($ctx['workspacePath'] ?? ''), '/');
    }
}
