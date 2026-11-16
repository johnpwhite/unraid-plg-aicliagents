<?php
/**
 * <module_context>
 *     <name>WorkspaceMoveInstall</name>
 *     <description>docs/specs/WORKSPACE_MOVE_BETWEEN_SERVERS.md (#982), slice 2, phase 5 "Install" on the
 *     TARGET. It unpacks the staged tar stream into the chosen folder, checks every manifest checksum, rewrites
 *     the old paths with WorkspaceMovePathMap (git worktree links, `.aicli-task` files, Notebook state, the
 *     workspace records), runs `git worktree repair`, creates the workspace records with NEW ids (children
 *     linked to the new parent id, marked "arrived, not started"), writes the staged secrets into the target
 *     vault (a name that exists with another value is a conflict: kept, listed by name), and calls
 *     MoveHistoryStep for the chat history. Any failure removes what was placed.</description>
 *     <dependencies>WorkspaceMoveStaging, WorkspaceMovePathMap, WorkspaceMoveService (manifest hash), PoolPathService,
 *     ConfigService, SecretService, AutoLaunchSuppression, AtomicWriteService, MoveHistoryStep</dependencies>
 *     <constraints>Never writes through /mnt/user (the folder resolves to its pool path; a folder that has only
 *     the FUSE name is refused). Refuses a folder that exists. Creates a missing parent only below an existing
 *     share. An error code never holds a secret value; a conflict names the secret only. The staged
 *     secrets.json is deleted after use and on failure. Test seams: $git, $historyStep, $configForTests.</constraints>
 * </module_context>
 */

namespace AICliAgents\Services;

final class WorkspaceMoveInstall {
    const MAX_REWRITE_BYTES = 4194304;   // a text file above 4 MiB is not rewritten

    /** Test seam: a MoveHistoryStep. historyStep() returns RegistryMoveHistoryStep (setting on) or NoMoveHistoryStep (off). */
    public static ?MoveHistoryStep $historyStep = null;
    /** Test seam: callable(list<string> $args, string $cwd): array{code:int,out:string}. Replaces `git`. */
    public static $git = null;
    /** Test seam: replaces the plugin config. */
    public static ?array $configForTests = null;

    public static function historyStep(): MoveHistoryStep {
        if (self::$historyStep !== null) return self::$historyStep;
        // Setting "Carry chat history" (move_carry_history, server default on): off = no history, a hand-over note only.
        $config = self::$configForTests ?? (function_exists('getAICliConfig') ? getAICliConfig() : []);
        return WorkspaceMoveHistory::carryHistory(is_array($config) ? $config : null) ? new RegistryMoveHistoryStep() : new NoMoveHistoryStep();
    }

    /**
     * Run phase 5. On failure everything placed is removed, the staged secrets are deleted, and the answer is
     * {ok:false, error}. On success: {ok:true, ids:{old=>new}, arrived:list, secret_conflicts:list<{workspace_id,name}>,
     * warnings:list<string>}. No secret value is in the answer.
     *
     * @return array<string,mixed>
     */
    public static function run(string $root, string $moveId, string $targetFolder, string $sourceBox): array {
        /** @var list<callable> $undo */
        $undo = [];
        $dir = WorkspaceMoveStaging::dir($root, $moveId);
        $secretsFile = $dir !== null ? $dir . '/secrets.json' : '';
        $fail = static function (string $error) use (&$undo, $secretsFile): array {
            foreach (array_reverse($undo) as $u) { try { $u(); } catch (\Throwable $e) { /* best effort */ } }
            if ($secretsFile !== '' && is_file($secretsFile)) @unlink($secretsFile);
            return ['ok' => false, 'error' => $error];
        };
        try {
            $meta = WorkspaceMoveStaging::meta($root, $moveId);
            if ($dir === null || $meta === null || ($meta['state'] ?? '') !== 'received') return $fail('not_received');
            $chunks = WorkspaceMoveStaging::chunkFiles($root, $moveId);
            if ($chunks === []) return $fail('chunks_missing');
            $recs = json_decode((string)@file_get_contents($dir . '/records.json'), true);
            $mapData = json_decode((string)@file_get_contents($dir . '/path_map.json'), true);
            $records = is_array($recs['records'] ?? null) ? array_values($recs['records']) : [];
            if ($records === [] || !is_array($mapData)) return $fail('staging_incomplete');
            $map = WorkspaceMovePathMap::fromArray($mapData);

            // ---- the folder ----
            $targetFolder = rtrim($targetFolder, '/');
            $config = self::$configForTests ?? (function_exists('getAICliConfig') ? getAICliConfig() : []);
            $dest = self::resolveDest($targetFolder, is_array($config) ? $config : []);
            if ($dest === '' || $dest[0] !== '/' || strpos($dest, '..') !== false) return $fail('bad_target_folder');
            if (WorkspaceMoveStaging::forbidden($dest)) return $fail('target_only_on_user_share');
            if (file_exists($dest) || is_link($dest)) return $fail('folder_in_use');
            $top = self::firstMissing($dest);
            if ($top === null) return $fail('bad_target_folder');
            if (self::underMnt($dest) && !self::shareExists($dest)) return $fail('share_missing');
            WorkspaceMoveStaging::setState($root, $moveId, 'installing');
            if (!@mkdir($dest, 0775, true) && !is_dir($dest)) return $fail('folder_not_writable');
            $undo[] = static function () use ($top, $dest): void { self::removeTree($top, $dest); };

            // ---- unpack and verify ----
            $x = self::extract($chunks, $dest, $dir);
            if ($x !== null) return $fail($x);
            $manifest = json_decode((string)@file_get_contents($dir . '/manifest.json'), true);
            $entries = is_array($manifest['entries'] ?? null) ? $manifest['entries'] : null;
            if ($entries === null) return $fail('manifest_missing');
            if (!hash_equals((string)($meta['manifest_hash'] ?? ''), WorkspaceMoveService::manifestHash($entries))) return $fail('manifest_mismatch');
            $bad = self::verify($dest, $entries);
            if ($bad !== null) return $fail($bad);

            // ---- rewrite paths in files ----
            $gitMap = new WorkspaceMovePathMap();
            foreach (array_keys($map->all()) as $old) $gitMap->add($old, $dest);   // git links hold the real folder
            $warnings = [];
            $rw = self::rewriteFiles($dest, $entries, $map, $gitMap, $warnings);
            if ($rw !== null) return $fail($rw);
            $rp = self::repairWorktrees($dest, $entries, $warnings);
            if ($rp !== null) return $fail($rp);

            // ---- records with new ids ----
            $built = self::buildRecords($records, $map, $moveId, $sourceBox);
            if (isset($built['error'])) return $fail((string)$built['error']);
            $idMap = $built['ids'];
            $newRecords = $built['records'];
            $newIds = array_values($idMap);
            if (!ConfigService::saveWorkspaces(['sessions' => $newRecords], [])) return $fail('records_not_saved');
            $undo[] = static function () use ($newIds): void { self::removeRecords($newIds); };
            foreach ($newIds as $nid) AutoLaunchSuppression::suppress($nid);

            // ---- secrets ----
            $conflicts = [];
            if (is_file($secretsFile)) {
                $secrets = json_decode((string)@file_get_contents($secretsFile), true);
                if (!is_array($secrets)) return $fail('secrets_unreadable');
                $s = self::placeSecrets($secrets, $idMap, $newRecords, $undo);
                if ($s['error'] !== '') return $fail($s['error']);
                $conflicts = $s['conflicts'];
                @unlink($secretsFile);   // used: never keep it
            }

            // ---- chat history, only through MoveHistoryStep ----
            $carry = self::historyStep();
            $oldById = [];
            foreach ($records as $r) if (is_array($r) && isset($r['id'])) $oldById[(string)$r['id']] = $r;
            $patches = [];
            foreach ($idMap as $oldId => $newId) {
                $res = $carry->place([
                    'move_id' => $moveId, 'old_id' => $oldId, 'new_id' => $newId, 'agent_id' => (string)($newRecords[$newId]['agentId'] ?? ''),
                    'old_record' => $oldById[$oldId] ?? [], 'new_record' => $newRecords[$newId], 'staging_dir' => $dir, 'install_dir' => $dest, 'path_map' => $map,
                ]);
                $placed = array_values(array_map('strval', (array)($res['placed'] ?? [])));
                if ($placed !== []) $undo[] = static function () use ($carry, $placed): void { $carry->undo($placed); };
                if (empty($res['ok'])) return $fail('history:' . (string)($res['error'] ?? 'failed'));
                if (is_array($res['record_patch'] ?? null) && $res['record_patch'] !== []) $patches[$newId] = $res['record_patch'];
            }
            if ($patches !== []) {
                $upd = [];
                foreach ($patches as $nid => $p) $upd[] = array_replace($newRecords[$nid], $p);
                if (!ConfigService::saveWorkspaces(['sessions' => $upd], [])) return $fail('records_not_saved');
            }

            $arrived = [];
            foreach ($idMap as $oldId => $newId) $arrived[] = ['id' => $newId, 'old_id' => $oldId, 'name' => (string)($newRecords[$newId]['name'] ?? ''), 'agentId' => (string)($newRecords[$newId]['agentId'] ?? '')];
            return ['ok' => true, 'ids' => $idMap, 'arrived' => $arrived, 'secret_conflicts' => $conflicts, 'warnings' => $warnings, 'folder' => $dest];
        } catch (\Throwable $e) {
            return $fail('install_failed');
        }
    }

    // =====================================================================
    // Folder helpers
    // =====================================================================

    /** The highest folder of the path that does not exist yet (the one to remove on failure). Null when none is missing. */
    /**
     * The real folder for a chosen target folder. The folder does not exist yet, so the nearest folder above it
     * that resolves to a pool path decides, and the missing part is added to it (as WorkspaceMoveStaging::rootFor does).
     *
     * @param array<string,mixed> $config
     */
    private static function resolveDest(string $targetFolder, array $config): string {
        $tail = '';
        for ($p = $targetFolder; $p !== '' && $p !== '/' && $p !== '.'; $p = dirname($p)) {
            $r = PoolPathService::launchDirectory($p, $config);
            if ($r !== $p) return rtrim($r . $tail, '/');
            $tail = '/' . basename($p) . $tail;
        }
        return $targetFolder;
    }

    private static function firstMissing(string $dest): ?string {
        $top = null;
        for ($p = $dest; $p !== '' && $p !== '/' && !file_exists($p); $p = dirname($p)) $top = $p;
        return $top;
    }

    private static function underMnt(string $path): bool {
        return strpos($path, PoolPathService::mntRoot() . '/') === 0;
    }

    /** A missing parent is created only below an existing share: `<mnt>/<pool>/<share>` must exist. */
    private static function shareExists(string $dest): bool {
        $rest = substr($dest, strlen(PoolPathService::mntRoot()) + 1);
        $parts = explode('/', $rest);
        if (count($parts) < 3) return false;   // never a new pool top-level folder
        return is_dir(PoolPathService::mntRoot() . '/' . $parts[0] . '/' . $parts[1]);
    }

    /** Remove the tree we made. $top must be $dest or an ancestor of it; symlinks are removed, never followed. */
    public static function removeTree(string $top, string $dest): void {
        if ($top === '' || $top === '/' || ($top !== $dest && strpos($dest . '/', $top . '/') !== 0)) return;
        if (WorkspaceMoveStaging::forbidden($top)) return;
        self::rmrf($dest);
        if ($top === $dest) return;
        for ($p = dirname($dest); ; $p = dirname($p)) {
            if (!@rmdir($p)) break;
            if ($p === $top) break;
        }
    }

    private static function rmrf(string $p): void {
        if (is_link($p) || is_file($p)) { @unlink($p); return; }
        if (!is_dir($p)) return;
        $h = @opendir($p);
        if ($h !== false) {
            while (($n = readdir($h)) !== false) { if ($n !== '.' && $n !== '..') self::rmrf($p . '/' . $n); }
            closedir($h);
        }
        @rmdir($p);
    }

    // =====================================================================
    // Unpack and verify
    // =====================================================================

    /**
     * Feed the chunks to tar. Pass 1 takes the first `manifest.json` into the staging folder; pass 2 unpacks
     * everything into $dest. A project that has its own `manifest.json` at its root overwrites the package one
     * in pass 2; if it has none, the stray file is removed after the check.
     */
    private static function extract(array $chunks, string $dest, string $stagingDir): ?string {
        $r = self::runTar($chunks, ['--extract', '--file=-', '--occurrence=1', '-C', $stagingDir, 'manifest.json'], $stagingDir);
        if ($r !== null) return 'unpack_failed';
        // The history parts are not part of the project: pass 2 skips them, pass 3 puts them in the staging folder.
        $r = self::runTar($chunks, ['--extract', '--file=-', '--numeric-owner', '--same-permissions', '--exclude=' . WorkspaceMoveHistory::DIR, '--exclude=' . WorkspaceMoveHistory::DIR . '/*', '-C', $dest], $stagingDir);
        if ($r !== null) return 'unpack_failed';
        if (is_file($stagingDir . '/history.json')) {
            $r = self::runTar($chunks, ['--extract', '--file=-', '--same-permissions', '--wildcards', '-C', $stagingDir, WorkspaceMoveHistory::DIR . '/*'], $stagingDir);
            if ($r !== null) return 'unpack_failed';
        }
        return null;
    }

    /** @return string|null null on success */
    private static function runTar(array $chunks, array $args, string $stagingDir): ?string {
        $cmd = implode(' ', array_map('escapeshellarg', array_merge(['tar'], $args)));
        $proc = @proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['file', '/dev/null', 'a'], 2 => ['file', $stagingDir . '/tar.err', 'w']], $pipes);
        if (!is_resource($proc)) return 'tar_not_started';
        $broken = false;
        foreach ($chunks as $f) {
            $h = @fopen($f, 'rb');
            if ($h === false) { $broken = true; break; }
            while (!feof($h)) {
                $buf = fread($h, 1048576);
                if ($buf === false || $buf === '') break;
                if (@fwrite($pipes[0], $buf) === false) { $broken = true; break; }
            }
            fclose($h);
            if ($broken) break;
        }
        @fclose($pipes[0]);
        $code = proc_close($proc);
        // With --occurrence tar may close the pipe early: a write error is then normal.
        $early = in_array('--occurrence=1', $args, true);
        if ($code !== 0 && !($early && is_file($stagingDir . '/manifest.json'))) return 'tar_failed';
        return null;
    }

    /** Check every manifest entry. Returns an error code, or null. */
    private static function verify(string $dest, array $entries): ?string {
        $hasOwnManifest = false;
        foreach ($entries as $e) {
            $p = (string)($e['p'] ?? '');
            if ($p === '' || $p[0] === '/' || preg_match('#(^|/)\.\.(/|$)#', $p)) return 'bad_manifest_path';
            if ($p === 'manifest.json') $hasOwnManifest = true;
            $f = $dest . '/' . $p;
            switch ((string)($e['t'] ?? '')) {
                case 'd': if (!is_dir($f) || is_link($f)) return 'missing:' . $p; break;
                case 'l': if (!is_link($f) || (string)@readlink($f) !== (string)($e['l'] ?? '')) return 'missing:' . $p; break;
                case 'f':
                    if (!is_file($f) || is_link($f)) return 'missing:' . $p;
                    if ((int)@filesize($f) !== (int)($e['s'] ?? -1) || !hash_equals((string)($e['h'] ?? ''), (string)hash_file('sha256', $f))) return 'checksum_mismatch:' . $p;
                    break;
                default: return 'bad_manifest_entry';
            }
        }
        if (!$hasOwnManifest && is_file($dest . '/manifest.json')) @unlink($dest . '/manifest.json');
        return null;
    }

    // =====================================================================
    // Rewrite
    // =====================================================================

    /**
     * Rewrite the old paths in: `.git` link files of worktrees, `.git/worktrees/<name>/gitdir`, `.git/config`
     * (the real folder of the target), `.aicli-task/*` files and Notebook state (`.notebook.json`,
     * `.comments/*.json`) (the path map, workspace names of the folder).
     */
    private static function rewriteFiles(string $dest, array $entries, WorkspaceMovePathMap $map, WorkspaceMovePathMap $gitMap, array &$warnings): ?string {
        foreach ($entries as $e) {
            if (($e['t'] ?? '') !== 'f') continue;
            $p = (string)$e['p'];
            $use = null;
            if (preg_match('#(^|/)\.git$#D', $p) || preg_match('#(^|/)\.git/worktrees/[^/]+/gitdir$#D', $p) || preg_match('#(^|/)\.git/config$#D', $p)) $use = $gitMap;
            elseif (preg_match('#(^|/)\.aicli-task/[^/]+$#D', $p) || preg_match('#(^|/)\.notebook\.json$#D', $p) || preg_match('#(^|/)\.comments/[^/]+\.json$#D', $p)) $use = $map;
            if ($use === null) continue;
            $f = $dest . '/' . $p;
            if ((int)@filesize($f) > self::MAX_REWRITE_BYTES) { $warnings[] = 'not_rewritten_too_large:' . $p; continue; }
            $old = @file_get_contents($f);
            if ($old === false) return 'rewrite_unreadable:' . $p;
            $new = $use->rewriteText($old);
            if ($new === $old) continue;
            $perm = ((int)@fileperms($f)) & 07777;
            if (!AtomicWriteService::write($f, $new, $perm ?: 0644)) return 'rewrite_failed:' . $p;
        }
        return null;
    }

    /** `git worktree repair` for each repository that has linked worktrees. Missing git is a warning. */
    private static function repairWorktrees(string $dest, array $entries, array &$warnings): ?string {
        $repos = [];
        foreach ($entries as $e) {
            if (($e['t'] ?? '') === 'f' && preg_match('#^(.*?)/?\.git/worktrees/[^/]+/gitdir$#D', (string)$e['p'], $m)) {
                $repo = $m[1] === '' ? $dest : $dest . '/' . $m[1];
                $wt = trim((string)@file_get_contents($dest . '/' . $e['p']));
                $repos[$repo][] = $wt !== '' ? dirname($wt) : '';
            }
        }
        foreach ($repos as $repo => $wts) {
            $args = array_merge(['-c', 'safe.directory=*', '-C', $repo, 'worktree', 'repair'], array_values(array_filter(array_unique($wts), static fn($w) => $w !== '' && is_dir($w))));
            $r = self::$git !== null ? (self::$git)($args, $repo) : self::git($args);
            if ($r['code'] === 127) { $warnings[] = 'git_not_found'; continue; }
            if ($r['code'] !== 0) return 'git_worktree_repair_failed';
        }
        return null;
    }

    /** @return array{code:int,out:string} */
    private static function git(array $args): array {
        $cmd = implode(' ', array_map('escapeshellarg', array_merge(['git'], $args)));
        $proc = @proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, ['GIT_OPTIONAL_LOCKS' => '0', 'PATH' => (string)getenv('PATH'), 'HOME' => (string)(getenv('HOME') ?: '/root')]);
        if (!is_resource($proc)) return ['code' => 127, 'out' => ''];
        $out = (string)stream_get_contents($pipes[1]) . (string)stream_get_contents($pipes[2]);
        fclose($pipes[1]); fclose($pipes[2]);
        return ['code' => proc_close($proc), 'out' => $out];
    }

    // =====================================================================
    // Records
    // =====================================================================

    private static function rewriteValue($v, WorkspaceMovePathMap $map) {
        if (is_string($v)) return $map->rewriteText($v);
        if (is_array($v)) { foreach ($v as $k => $x) $v[$k] = self::rewriteValue($x, $map); return $v; }
        return $v;
    }

    /**
     * New records: new ids, paths rewritten, children linked to the new parent id, marked arrived and not started.
     *
     * @return array<string,mixed> {ids:{old=>new}, records:{new=>record}} or {error}
     */
    public static function buildRecords(array $records, WorkspaceMovePathMap $map, string $moveId, string $sourceBox): array {
        $taken = [];
        try { foreach ((array)(ConfigService::getWorkspaces()['sessions'] ?? []) as $s) if (is_array($s) && isset($s['id'])) $taken[(string)$s['id']] = true; } catch (\Throwable $e) { /* none */ }
        $ids = [];
        foreach ($records as $r) {
            if (!is_array($r) || !isset($r['id'])) return ['error' => 'bad_record'];
            do { $n = 's' . bin2hex(random_bytes(4)); } while (isset($taken[$n]));
            $taken[$n] = true;
            $ids[(string)$r['id']] = $n;
        }
        $out = [];
        foreach ($records as $r) {
            $old = (string)$r['id'];
            $path = $map->rewritePath(rtrim((string)($r['path'] ?? ''), '/'));
            if ($path === null) return ['error' => 'record_path_outside_project'];
            $n = self::rewriteValue($r, $map);
            $n['id'] = $ids[$old];
            if (isset($n['workspaceId'])) $n['workspaceId'] = $ids[$old];
            $n['path'] = $path;
            if (isset($n['spawn']) && is_array($n['spawn']) && isset($n['spawn']['parent']) && isset($ids[(string)$n['spawn']['parent']])) $n['spawn']['parent'] = $ids[(string)$n['spawn']['parent']];
            if (isset($n['createdBy']) && isset($ids[(string)$n['createdBy']])) $n['createdBy'] = $ids[(string)$n['createdBy']];
            // The conversation id is written by MoveHistoryStep, never copied from the source.
            unset($n['chatSessionId']);
            $n['lastActive'] = null;
            $n['autoLaunch'] = false;
            $n['move'] = ['state' => 'arrived', 'move_id' => $moveId, 'from_box' => $sourceBox, 'from_id' => $old, 'arrived_at' => time()];
            $out[$n['id']] = $n;
        }
        return ['ids' => $ids, 'records' => $out];
    }

    /** Remove records by id (rollback). */
    private static function removeRecords(array $ids): void {
        $ws = ConfigService::getWorkspaces();
        $keep = [];
        foreach ((array)($ws['sessions'] ?? []) as $s) if (is_array($s) && !in_array((string)($s['id'] ?? ''), $ids, true)) $keep[] = $s;
        ConfigService::saveWorkspaces(['sessions' => $keep, 'activeId' => $ws['activeId'] ?? null], $ids);
    }

    // =====================================================================
    // Secrets
    // =====================================================================

    /**
     * Write each moved workspace's secrets into the target vault. A name that exists with another value is a
     * conflict: the target value stays, only the name is recorded. Pushes an undo for the names it added.
     *
     * @param array<string,mixed> $secrets {old id => {name => value}}
     * @param array<string,string> $idMap
     * @param array<string,array<string,mixed>> $newRecords
     * @param list<callable> $undo
     * @return array{error:string,conflicts:list<array{workspace_id:string,name:string}>}
     */
    private static function placeSecrets(array $secrets, array $idMap, array $newRecords, array &$undo): array {
        $conflicts = [];
        foreach ($secrets as $oldId => $vals) {
            if (!isset($idMap[$oldId]) || !is_array($vals)) continue;
            $nid = $idMap[$oldId];
            $path = (string)$newRecords[$nid]['path'];
            $agent = (string)($newRecords[$nid]['agentId'] ?? '');
            $added = [];
            $ok = SecretService::updateWorkspaceSecrets($path, $agent, static function (array $cur) use ($vals, &$added, &$conflicts, $nid): ?array {
                $changed = false;
                foreach ($vals as $name => $value) {
                    if (!is_string($name) || !is_scalar($value)) continue;
                    $value = (string)$value;
                    if (array_key_exists($name, $cur)) {
                        if ((string)$cur[$name] !== $value) $conflicts[] = ['workspace_id' => $nid, 'name' => $name];
                        continue;
                    }
                    $cur[$name] = $value; $added[$name] = $value; $changed = true;
                }
                return $changed ? $cur : null;
            });
            if (!$ok) return ['error' => 'secrets_not_saved', 'conflicts' => $conflicts];
            if ($added !== []) {
                $undo[] = static function () use ($path, $agent, $added): void {
                    SecretService::updateWorkspaceSecrets($path, $agent, static function (array $cur) use ($added): array {
                        foreach ($added as $n => $v) if (($cur[$n] ?? null) === $v) unset($cur[$n]);
                        return $cur;
                    });
                };
            }
        }
        return ['error' => '', 'conflicts' => $conflicts];
    }
}
