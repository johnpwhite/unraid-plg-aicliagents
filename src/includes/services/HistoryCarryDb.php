<?php
/**
 * <module_context>
 *     <name>HistoryCarryDb</name>
 *     <description>Base of the chat-history carry for agents that keep the conversation in a SQLite database
 *     (OpenCode 2, Kilo Code, OpenCode v1). extract() copies only the rows of the moved session, its
 *     sub-sessions and its project rows into a small extract.db (the whole database is never copied).
 *     place() checks the agent version and the columns, rewrites the folder columns with the path map and
 *     inserts the rows in one transaction.</description>
 *     <dependencies>HistoryCarrySqlite, HistoryCarryGuard, HistoryCarryBase</dependencies>
 *     <constraints>A table whose name looks like a login (credential, account, auth, token, share ...) is
 *     never read: HistoryCarryGuard::isForbiddenTable(). The target must run the same agent version: a
 *     different or unknown version is refused. A target database that does not exist yet is created from
 *     the schema of the source (same version, so the same schema; migration rows copied, no other row).
 *     The WAL is checkpointed before the source is read. No SQLite support means no carry.</constraints>
 * </module_context>
 */

namespace AICliAgents\Services;

abstract class HistoryCarryDb extends HistoryCarryBase {
    /** Folder columns that hold a path of the project. */
    private const PATH_COLUMNS = ['directory', 'worktree', 'path', 'cwd'];

    /** Tables that are not session rows but hold the project of a session. */
    private const PROJECT_TABLES = ['project' => 'id', 'project_directory' => 'project_id'];

    /** @return list<string> the table(s) that hold one row for each session (column id, parent_id) */
    abstract protected function sessionTables(): array;

    /**
     * The home-relative path of the database file on one side. Null when it cannot be told.
     *
     * @param array<string,mixed> $ctx
     */
    abstract protected function dbRel(array $ctx, string $side): ?string;

    /** Hook after the rows are placed (a sentinel file, for example). @param array<string,mixed> $ctx */
    protected function afterPlace(array $ctx, string $dbRel): void {}

    public function decision(): array {
        if (!HistoryCarrySqlite::available()) {
            return ['carry' => 'partial', 'reason' => 'This server has no PHP SQLite support, so the conversation rows cannot be copied. The agent gets a hand-over note instead.', 'needs_same_version' => true, 'moves_data' => false];
        }
        return ['carry' => 'partial', 'reason' => 'Only the rows of the moved conversation are copied. The target must run the same agent version.', 'needs_same_version' => true, 'moves_data' => true];
    }

    private function validId(string $id): bool {
        return preg_match('/^[A-Za-z0-9_\-]{3,80}$/D', $id) === 1;
    }

    /** @param list<string> $ids */
    private static function marks(array $ids): string {
        return implode(',', array_fill(0, count($ids), '?'));
    }

    public function extract(array $ctx): array {
        $home = $this->home($ctx);
        $stage = $this->stage($ctx);
        $id = $this->sessionId($ctx);
        if ($id === '') return $this->nothing('no conversation yet');
        if (!$this->validId($id)) return $this->failed('bad_session_id');
        if (!HistoryCarrySqlite::available()) return $this->failed('no_sqlite_support');
        $rel = $this->dbRel($ctx, 'source');
        if ($home === '' || $stage === '' || $rel === null || !$this->mkdir($stage)) return $this->failed('no home, store or stage folder');
        $abs = $home . '/' . $rel;
        $db = HistoryCarrySqlite::open($abs);
        if ($db === null) return $this->failed('store_not_found');

        $notes = [];
        try {
            try { $db->query('PRAGMA wal_checkpoint(TRUNCATE)'); } catch (\Throwable $e) { $notes[] = 'WAL checkpoint failed: ' . $e->getMessage(); }
            $tables = $db->tables();
            $sess = array_values(array_filter($this->sessionTables(), static fn($t) => in_array($t, $tables, true)));
            if ($sess === []) return $this->failed('session_table_missing');

            // The session and its sub-sessions (rows with parent_id).
            $ids = [$id];
            $found = false;
            foreach ($sess as $t) {
                if ($db->query('SELECT id FROM ' . HistoryCarrySqlite::q($t) . ' WHERE id = ?', [$id]) !== []) $found = true;
            }
            if (!$found) return $this->failed('session_not_found');
            for ($round = 0; $round < 50; $round++) {
                $added = false;
                foreach ($sess as $t) {
                    if (!in_array('parent_id', $db->columns($t), true)) continue;
                    foreach ($db->query('SELECT id FROM ' . HistoryCarrySqlite::q($t) . ' WHERE parent_id IN (' . self::marks($ids) . ')', $ids) as $r) {
                        $c = (string)$r['id'];
                        if (!in_array($c, $ids, true)) { $ids[] = $c; $added = true; }
                    }
                }
                if (!$added) break;
                if (count($ids) > 500) return $this->failed('too_many_sub_sessions');
            }

            $exPath = $stage . '/extract.db';
            @unlink($exPath);
            $db->exec('ATTACH DATABASE ? AS ex', [$exPath]);
            $counts = [];
            $cols = [];
            $copy = function (string $t, string $where, array $params) use ($db, &$counts, &$cols): void {
                $q = HistoryCarrySqlite::q($t);
                $db->exec("CREATE TABLE ex.$q AS SELECT * FROM main.$q WHERE $where", $params);
                $counts[$t] = (int)($db->query("SELECT COUNT(*) AS c FROM ex.$q")[0]['c'] ?? 0);
                $cols[$t] = $db->columns($t);
            };

            foreach ($sess as $t) $copy($t, 'id IN (' . self::marks($ids) . ')', $ids);

            $projectIds = [];
            foreach ($sess as $t) {
                if (!in_array('project_id', $cols[$t], true)) continue;
                foreach ($db->query('SELECT DISTINCT project_id AS p FROM ex.' . HistoryCarrySqlite::q($t) . ' WHERE project_id IS NOT NULL') as $r) $projectIds[(string)$r['p']] = true;
            }
            $projectIds = array_keys($projectIds);
            if ($projectIds !== []) {
                foreach (self::PROJECT_TABLES as $t => $col) {
                    if (in_array($t, $tables, true) && !HistoryCarryGuard::isForbiddenTable($t)) {
                        $copy($t, HistoryCarrySqlite::q($col) . ' IN (' . self::marks($projectIds) . ')', $projectIds);
                    }
                }
            }

            $byMessage = [];
            foreach ($tables as $t) {
                if (isset($counts[$t]) || HistoryCarryGuard::isForbiddenTable($t) || preg_match('/migration/i', $t) === 1) continue;
                $c = $db->columns($t);
                if (in_array('session_id', $c, true)) $copy($t, 'session_id IN (' . self::marks($ids) . ')', $ids);
                elseif (in_array('message_id', $c, true)) $byMessage[] = $t;
            }
            if (isset($counts['message']) && in_array('id', $cols['message'] ?? [], true)) {
                foreach ($byMessage as $t) $copy($t, 'message_id IN (SELECT id FROM ex.message)', []);
            }

            // Schema and migration rows, so a target that never ran the agent can be seeded.
            $schema = [];
            $virtual = [];
            $rows = $db->query("SELECT type, name, sql FROM main.sqlite_master WHERE sql IS NOT NULL AND name NOT LIKE 'sqlite_%' ORDER BY CASE type WHEN 'table' THEN 0 ELSE 1 END, name");
            foreach ($rows as $r) if (stripos((string)$r['sql'], 'CREATE VIRTUAL') === 0) $virtual[] = (string)$r['name'];
            $seedTables = [];
            foreach ($rows as $r) {
                $n = (string)$r['name'];
                $skip = false;
                foreach ($virtual as $v) if ($n !== $v && strpos($n, $v . '_') === 0 && $r['type'] === 'table') $skip = true;
                if ($skip) continue;
                $schema[] = (string)$r['sql'];
                if ($r['type'] === 'table' && preg_match('/migration/i', $n) === 1 && stripos((string)$r['sql'], 'CREATE VIRTUAL') !== 0) $seedTables[] = $n;
            }
            foreach ($seedTables as $t) {
                $q = HistoryCarrySqlite::q($t);
                $db->exec('CREATE TABLE ex.' . HistoryCarrySqlite::q('seed_' . $t) . " AS SELECT * FROM main.$q");
            }
            $db->exec('DETACH DATABASE ex');
        } catch (\Throwable $e) {
            @unlink($stage . '/extract.db');
            return $this->failed('extract_failed: ' . $e->getMessage());
        } finally {
            $db->close();
        }

        return $this->finishPart($stage, [
            'session_id' => $id,
            'session_ids' => $ids,
            'agent_version' => $this->version($ctx),
            'ex_tables' => $counts,
            'ex_columns' => $cols,
            'full_schema' => $schema,
            'seed_tables' => $seedTables,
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
        if ($meta === null || $home === '' || $launch === '' || !is_file($stage . '/extract.db')) return $this->placeFailed('part_missing_or_no_target_folder');
        if (!HistoryCarrySqlite::available()) return $this->placeFailed('no_sqlite_support');
        $id = (string)($meta['session_id'] ?? '');
        if (!$this->validId($id)) return $this->placeFailed('bad_session_id');

        $srcV = (string)($meta['agent_version'] ?? '');
        $dstV = (string)($this->version($ctx) ?? '');
        if ($srcV === '' || $dstV === '' || $srcV !== $dstV) {
            return $this->placeFailed('version_mismatch: this server has ' . ($srcV === '' ? 'an unknown version' : $srcV) . ', the target has ' . ($dstV === '' ? 'no known version' : $dstV), $id);
        }
        $rel = $this->dbRel($ctx, 'target');
        if ($rel === null) return $this->placeFailed('no_store_path', $id);
        $abs = $home . '/' . $rel;
        $existed = is_file($abs);
        if (!$existed && !$this->mkdir(dirname($abs))) return $this->placeFailed('store_folder_failed', $id);
        $db = HistoryCarrySqlite::open($abs, true);
        if ($db === null) return $this->placeFailed('store_open_failed', $id);

        $map = $this->mapFor($pathMap, (string)($meta['source_launch_dir'] ?? ''), $launch);
        $map->add((string)($meta['source_workspace_path'] ?? ''), (string)($ctx['workspacePath'] ?? ''));
        $notes = [];
        $done = false;
        try {
            if (!$existed) {
                foreach ((array)($meta['full_schema'] ?? []) as $sql) $db->exec((string)$sql);
                $notes[] = 'The store did not exist on the target. It was created from the schema of version ' . $srcV . '.';
            }
            $db->exec('ATTACH DATABASE ? AS ex', [$stage . '/extract.db']);

            if (!$existed) {
                foreach ((array)($meta['seed_tables'] ?? []) as $t) {
                    $t = (string)$t;
                    $q = HistoryCarrySqlite::q($t);
                    if (in_array('seed_' . $t, $db->tables('ex'), true) && in_array($t, $db->tables(), true)) {
                        $db->exec("INSERT OR IGNORE INTO main.$q SELECT * FROM ex." . HistoryCarrySqlite::q('seed_' . $t));
                    }
                }
            }

            $targetTables = $db->tables();
            $order = [];
            foreach ((array)($meta['ex_tables'] ?? []) as $t => $n) $order[] = (string)$t;
            usort($order, function (string $a, string $b): int { return $this->rank($a) <=> $this->rank($b); });
            foreach ($order as $t) {
                if (HistoryCarryGuard::isForbiddenTable($t)) return $this->placeFailed('refused_table:' . $t, $id);
                if (!in_array($t, $targetTables, true)) return $this->placeFailed('schema_mismatch: table ' . $t . ' is missing on the target', $id);
                $have = $db->columns($t);
                foreach ($db->columns($t, 'ex') as $c) {
                    if (!in_array($c, $have, true)) return $this->placeFailed('schema_mismatch: column ' . $t . '.' . $c . ' is missing on the target', $id);
                }
            }

            // Rewrite the folder columns inside the extract (never in the live rows).
            foreach ($order as $t) {
                $q = HistoryCarrySqlite::q($t);
                foreach (self::PATH_COLUMNS as $col) {
                    if (!in_array($col, $db->columns($t, 'ex'), true)) continue;
                    $qc = HistoryCarrySqlite::q($col);
                    foreach ($db->query("SELECT DISTINCT $qc AS v FROM ex.$q WHERE typeof($qc) = 'text'") as $r) {
                        $old = (string)$r['v'];
                        $new = $map->rewritePath($old);
                        if ($new !== null && $new !== $old) $db->exec("UPDATE ex.$q SET $qc = ? WHERE $qc = ?", [$new, $old]);
                    }
                }
            }

            $db->exec('PRAGMA foreign_keys = OFF');
            $db->exec('BEGIN IMMEDIATE');
            try {
                foreach ($order as $t) {
                    $q = HistoryCarrySqlite::q($t);
                    $list = implode(',', array_map([HistoryCarrySqlite::class, 'q'], $db->columns($t, 'ex')));
                    $mode = isset(self::PROJECT_TABLES[$t]) ? 'OR IGNORE' : 'OR REPLACE';
                    $db->exec("INSERT $mode INTO main.$q ($list) SELECT $list FROM ex.$q");
                }
                $db->exec('COMMIT');
            } catch (\Throwable $e) {
                try { $db->exec('ROLLBACK'); } catch (\Throwable $e2) {}
                throw $e;
            }
            $db->exec('DETACH DATABASE ex');
            $done = true;
        } catch (\Throwable $e) {
            return $this->placeFailed('place_failed: ' . $e->getMessage(), $id);
        } finally {
            $db->close();
            // A store this call created is removed again when the place failed: no half-seeded store stays.
            if (!$done && !$existed) foreach (['', '-wal', '-shm', '-journal'] as $sfx) @unlink($abs . $sfx);
        }
        $this->afterPlace($ctx, $rel);
        $notes[] = 'rows placed: ' . array_sum(array_map('intval', (array)($meta['ex_tables'] ?? [])));
        return ['ok' => true, 'placed' => true, 'chat_id' => $id, 'notes' => $notes];
    }

    /**
     * Undo place(): delete the rows of the moved sessions (the ids are read from the extract). The project
     * rows stay, because the target owned them first. A store that place() created stays (it is empty of this
     * conversation).
     */
    protected function removeExtra(array $ctx): void {
        $home = $this->home($ctx);
        $stage = $this->stage($ctx);
        $meta = $this->readMeta($stage);
        $rel = $this->dbRel($ctx, 'target');
        if ($meta === null || $home === '' || $rel === null || !HistoryCarrySqlite::available() || !is_file($home . '/' . $rel)) return;
        $ids = array_values(array_filter(array_map('strval', (array)($meta['session_ids'] ?? [])), fn(string $i): bool => $this->validId($i)));
        if ($ids === []) return;
        $db = HistoryCarrySqlite::open($home . '/' . $rel);
        if ($db === null) return;
        try {
            $m = self::marks($ids);
            $tables = $db->tables();
            foreach ($tables as $t) {
                if (isset(self::PROJECT_TABLES[$t]) || HistoryCarryGuard::isForbiddenTable($t)) continue;
                $q = HistoryCarrySqlite::q($t);
                $c = $db->columns($t);
                if (in_array($t, $this->sessionTables(), true)) $db->exec("DELETE FROM $q WHERE id IN ($m)", $ids);
                elseif (in_array('session_id', $c, true)) $db->exec("DELETE FROM $q WHERE session_id IN ($m)", $ids);
            }
        } catch (\Throwable $e) {
        } finally {
            $db->close();
        }
    }

    /** Insert order: project rows first, then the session rows, then the rest. */
    private function rank(string $t): int {
        if (isset(self::PROJECT_TABLES[$t])) return $t === 'project' ? 0 : 1;
        if (in_array($t, $this->sessionTables(), true)) return 2;
        return 3;
    }

    public function verify(array $ctx): bool {
        $home = $this->home($ctx);
        $id = $this->sessionId($ctx);
        $launch = rtrim((string)($ctx['launchDir'] ?? ''), '/');
        $rel = $this->dbRel($ctx, 'target');
        if ($home === '' || $id === '' || $launch === '' || $rel === null || !HistoryCarrySqlite::available()) return false;
        $db = HistoryCarrySqlite::open($home . '/' . $rel);
        if ($db === null) return false;
        try {
            $dirs = array_values(array_filter([$launch, rtrim((string)($ctx['workspacePath'] ?? ''), '/')], static fn($s) => $s !== ''));
            foreach ($this->sessionTables() as $t) {
                if (!in_array($t, $db->tables(), true) || !in_array('directory', $db->columns($t), true)) continue;
                foreach ($db->query('SELECT directory FROM ' . HistoryCarrySqlite::q($t) . ' WHERE id = ?', [$id]) as $r) {
                    if (in_array(rtrim((string)$r['directory'], '/'), $dirs, true)) return true;
                }
            }
        } catch (\Throwable $e) {
            return false;
        } finally {
            $db->close();
        }
        return false;
    }
}
