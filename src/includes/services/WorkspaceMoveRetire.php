<?php
/**
 * <module_context>
 *     <name>WorkspaceMoveRetire</name>
 *     <description>docs/specs/WORKSPACE_MOVE_BETWEEN_SERVERS.md, phase 7 and the roll-back, SOURCE side. onConfirm() answers
 *     the signed move/confirm of the target. retire() archives the source copy (WorkspaceMoveArchive), removes the live
 *     folder only after the archive is verified, marks each record "Moved to <server>" and sets the Relay forward
 *     {old id -> contact id of the new workspace}. rollback() asks the target to stop and archive its copy FIRST, then
 *     restores the archive, the records and the old resume ids, and starts the workspaces. sweepExpired() deletes
 *     archives and forwards after the period (the setting move_keep_days).</description>
 *     <dependencies>WorkspaceMoveService, WorkspaceMoveArchive, WorkspaceMoveRecovery, WorkspaceMoveProgress, RelayPeerService,
 *     ConfigService, AutoLaunchSuppression, AtomicWriteService, PoolPathService</dependencies>
 *     <constraints>The live folder is removed only after store() reported ok. A failed retire leaves the source copy as it
 *     was. The rollback never starts the source before the target confirmed that its copy is stopped (never two running
 *     copies). The forwards file holds ids only. No secret value in any state or log line.</constraints>
 * </module_context>
 */

namespace AICliAgents\Services;

final class WorkspaceMoveRetire {
    const DEFAULT_DAYS = 14;
    const MAX_RETIRE_ATTEMPTS = 5;

    /** Test seam: replaces the plugin config. */
    public static ?array $configForTests = null;
    /** Test seam: replaces time(). */
    public static ?int $now = null;
    private static function now(): int { return self::$now ?? time(); }

    private static function config(): array {
        if (self::$configForTests !== null) return self::$configForTests;
        $c = function_exists('getAICliConfig') ? getAICliConfig() : [];
        return is_array($c) ? $c : [];
    }

    /** The archive period in days: the value, else the setting `move_keep_days`, else 14; kept inside 1 to 90. */
    public static function keepDays($value, ?array $config = null): int {
        $config = $config ?? self::config();
        foreach ([$value, $config['move_keep_days'] ?? null] as $v) {
            if ($v !== null && $v !== '' && is_scalar($v) && preg_match('/^\d{1,3}$/D', (string)$v) === 1 && (int)$v >= 1 && (int)$v <= 90) return (int)$v;
        }
        return self::DEFAULT_DAYS;
    }

    // =====================================================================
    // The Relay forward
    // =====================================================================

    public static function forwardsFile(): string { return WorkspaceMoveService::stateDir() . '/forwards.json'; }

    /** @return array<string,array<string,mixed>> old id => entry */
    public static function forwards(): array {
        $d = json_decode((string)@file_get_contents(self::forwardsFile()), true);
        return is_array($d['forwards'] ?? null) ? $d['forwards'] : [];
    }

    private static function saveForwards(array $f): bool {
        $ok = AtomicWriteService::writeJson(self::forwardsFile(), ['forwards' => $f]);
        if ($ok) @chmod(self::forwardsFile(), 0600);
        return $ok;
    }

    public static function addForward(string $oldId, string $peerId, string $newId, string $moveId, int $until): bool {
        $f = self::forwards();
        $f[$oldId] = ['move_id' => $moveId, 'peer_id' => $peerId, 'new_id' => $newId, 'contact_id' => RelayPeerService::contactId($peerId, $newId), 'until' => $until];
        return self::saveForwards($f);
    }

    public static function removeForwardsOf(string $moveId): void {
        $f = self::forwards();
        foreach ($f as $old => $e) if (($e['move_id'] ?? '') === $moveId) unset($f[$old]);
        self::saveForwards($f);
    }

    /** The live forward of an old workspace id, or null (none, or past its period). @return array<string,mixed>|null */
    public static function forwardFor(string $oldId): ?array {
        $e = self::forwards()[$oldId] ?? null;
        if (!is_array($e) || (int)($e['until'] ?? 0) <= self::now()) return null;
        return RelayPeerService::isPeerContactId((string)($e['contact_id'] ?? '')) ? $e : null;
    }

    // =====================================================================
    // The confirm (a signed call from the target)
    // =====================================================================

    /**
     * move/confirm on the SOURCE. Body: {move_id, ok, started:[{old_id,new_id}], error?}.
     *
     * @param array<string,mixed> $row the peer row (the target)
     * @return array{0:int,1:array<string,mixed>}
     */
    public static function onConfirm(array $row, string $id, array $req, ?array $state): array {
        if ($state === null || ($state['role'] ?? '') !== 'source' || ($state['peer_id'] ?? '') !== $row['id']) return [404, ['ok' => false, 'error' => 'unknown_move']];
        $status = (string)$state['status'];
        if (in_array($status, ['confirmed', 'done'], true)) return [200, ['ok' => true, 'repeat' => true]];
        if (in_array($status, ['failed', 'aborted', 'rolled_back'], true)) return [409, ['ok' => false, 'error' => 'move_aborted']];   // the target archives its copy
        if (($state['phase'] ?? '') !== 'start') return [409, ['ok' => false, 'error' => 'not_waiting']];
        if (empty($req['ok'])) {
            $reason = preg_replace('/[^A-Za-z0-9_.:-]/', '', (string)($req['error'] ?? 'failed'));
            WorkspaceMoveRecovery::failAfterInstall($state, 'target_failed:' . substr((string)$reason, 0, 60));
            return [200, ['ok' => true, 'restarted' => true]];
        }
        $want = array_values((array)($state['install']['ids'] ?? []));
        $got = [];
        foreach ((array)($req['started'] ?? []) as $s) if (is_array($s)) $got[] = (string)($s['new_id'] ?? '');
        sort($want); sort($got);
        if ($want === [] || $want !== $got) {
            WorkspaceMoveRecovery::failAfterInstall($state, 'target_failed:confirm_incomplete');
            return [409, ['ok' => false, 'error' => 'confirm_incomplete']];
        }
        $next = WorkspaceMoveService::transition($state, 'start', 'confirmed', ['confirmed_at' => self::now()]);
        if ($next === null) return [409, ['ok' => false, 'error' => 'not_waiting']];
        // The retire (an archive copy of a big folder) runs in a worker. When none starts, the supervisor tick starts it.
        WorkspaceMoveService::launchWorker('retire', $id);
        return [200, ['ok' => true]];
    }

    // =====================================================================
    // Phase 7 retire
    // =====================================================================

    /** The folder of the source copy on the pool. */
    private static function liveFolder(array $state): string {
        return rtrim(PoolPathService::launchDirectory((string)$state['source_folder'], self::config()), '/');
    }

    /** @return list<array<string,mixed>> the live records of the moved ids, in the order of the move */
    private static function records(array $state): array {
        $by = [];
        foreach ((array)(ConfigService::getWorkspaces()['sessions'] ?? []) as $s) if (is_array($s) && isset($s['id'])) $by[(string)$s['id']] = $s;
        $out = [];
        foreach ((array)($state['workspace_ids'] ?? []) as $wid) if (isset($by[(string)$wid])) $out[] = $by[(string)$wid];
        return $out;
    }

    /**
     * Phase 7 on the source: archive, verify, remove the live folder, mark the records, set the forward. Safe to run again.
     *
     * @return array{ok:bool,error?:string}
     */
    public static function retire(string $moveId): array {
        $state = WorkspaceMoveService::readState($moveId);
        if ($state === null || ($state['role'] ?? '') !== 'source') return ['ok' => false, 'error' => 'unknown_move'];
        if (($state['status'] ?? '') === 'done') return ['ok' => true];
        if (!(($state['phase'] ?? '') === 'start' && $state['status'] === 'confirmed') && !(($state['phase'] ?? '') === 'retire' && $state['status'] === 'running')) return ['ok' => false, 'error' => 'not_confirmed'];
        if (($state['phase'] ?? '') === 'start') $state = WorkspaceMoveService::transition($state, 'retire', 'running') ?? $state;
        $fail = static function (array $st, string $err): array {
            $st['retire_error'] = $err;
            $st['retire_attempts'] = (int)($st['retire_attempts'] ?? 0) + 1;
            if ($st['retire_attempts'] >= self::MAX_RETIRE_ATTEMPTS) { WorkspaceMoveService::end($st, 'failed', 'retire:' . $err); }
            else WorkspaceMoveService::writeState($st);
            return ['ok' => false, 'error' => $err];
        };
        $live = self::liveFolder($state);
        $recs = self::records($state);
        $keep = self::keepDays($state['keep_days'] ?? null);
        $until = self::now() + $keep * 86400;
        $ids = (array)($state['install']['ids'] ?? []);
        if (!is_dir($live) && !is_dir((string)($state['archive']['folder'] ?? '') . '/' . WorkspaceMoveArchive::PROJECT)) return $fail($state, 'folder_missing');
        $arch = $state['archive'] ?? null;
        if (!is_array($arch) || empty($arch['folder']) || !is_dir((string)$arch['folder'])) {
            $root = WorkspaceMoveArchive::root($live);
            if ($root === null) return $fail($state, 'no_archive_root');
            $name = WorkspaceMoveArchive::folderName((string)($state['workspace_name'] ?? ''), $moveId);
            $r = WorkspaceMoveArchive::store($live, $root, $name, [
                'move_id' => $moveId, 'role' => 'source', 'workspace_id' => $state['workspace_id'], 'workspace_ids' => $state['workspace_ids'],
                'records' => $recs, 'new_ids' => $ids, 'peer_id' => $state['peer_id'], 'peer_name' => (string)($state['peer_name'] ?? ''), 'until' => $until,
                'stopped' => (array)($state['stopped'] ?? []),
            ]);
            if (empty($r['ok'])) return $fail($state, (string)$r['error']);
            // The archive is complete and verified. Only now may the live folder go (a rename already moved it).
            if (($r['method'] ?? '') === 'copy') WorkspaceMoveHistory::rmrf($live);
            $arch = ['folder' => $r['dir'], 'until' => $until, 'created_at' => self::now(), 'method' => $r['method']];
            $state['archive'] = $arch;
            WorkspaceMoveService::writeState($state);
        }
        // The records stay in the list, not running, marked "Moved to <server>".
        $peerName = WorkspaceMoveProgress::peerName($state);
        $upd = [];
        foreach ($recs as $rec) {
            $old = (string)$rec['id']; $new = (string)($ids[$old] ?? '');
            $rec['move'] = ['state' => 'moved', 'move_id' => $moveId, 'to_box' => (string)$state['target_box'], 'to_name' => $peerName, 'to_id' => $new,
                'to_contact_id' => $new !== '' ? RelayPeerService::contactId((string)$state['peer_id'], $new) : '', 'moved_at' => self::now(), 'archive_until' => (int)$arch['until']];
            $rec['autoLaunch'] = false;
            $upd[] = $rec;
            AutoLaunchSuppression::suppress($old);
            if ($new !== '') self::addForward($old, (string)$state['peer_id'], $new, $moveId, (int)$arch['until']);
        }
        if ($upd !== [] && !ConfigService::saveWorkspaces(['sessions' => $upd], [])) return $fail($state, 'records_not_saved');
        $newParent = (string)($ids[(string)$state['workspace_id']] ?? '');
        $done = WorkspaceMoveService::transition($state, 'retire', 'done', ['moved_to' => ['new_id' => $newParent, 'contact_id' => $newParent !== '' ? RelayPeerService::contactId((string)$state['peer_id'], $newParent) : ''], 'retire_error' => '']);
        return $done === null ? $fail($state, 'state_not_written') : ['ok' => true];
    }

    // =====================================================================
    // Roll back
    // =====================================================================

    /** Check a roll-back request. @return array{ok:bool,error?:string,state?:array<string,mixed>} */
    public static function canRollback(string $moveId): array {
        $s = WorkspaceMoveService::readState($moveId);
        if ($s === null || ($s['role'] ?? '') !== 'source') return ['ok' => false, 'error' => 'unknown_move'];
        if (($s['rollback']['status'] ?? '') === 'running') return ['ok' => false, 'error' => 'rollback_running'];
        if (($s['status'] ?? '') !== 'done') return ['ok' => false, 'error' => 'not_moved'];
        $a = $s['archive'] ?? null;
        if (!is_array($a) || !empty($a['deleted_at']) || (int)($a['until'] ?? 0) <= self::now()) return ['ok' => false, 'error' => 'archive_expired'];
        if (!is_dir((string)$a['folder'] . '/' . WorkspaceMoveArchive::PROJECT)) return ['ok' => false, 'error' => 'archive_missing'];
        $live = self::liveFolder($s);
        if (file_exists($live) || is_link($live)) return ['ok' => false, 'error' => 'folder_in_use'];
        return ['ok' => true, 'state' => $s];
    }

    /** The action move_rollback: check, mark the state, start the worker. @return array<string,mixed> */
    public static function launchRollback(string $moveId): array {
        $c = self::canRollback($moveId);
        if (!$c['ok']) return ['status' => 'error', 'error' => $c['error'], 'message' => self::rollbackMessage($c['error'])];
        $s = $c['state'];
        $s['rollback'] = ['status' => 'running', 'step' => 'Stopping the copy on the target', 'progress' => 0, 'started_at' => self::now()];
        WorkspaceMoveService::writeState($s);
        if (!WorkspaceMoveService::launchWorker('rollback', $moveId)) {
            $s['rollback'] = ['status' => 'failed', 'error' => 'worker_not_started'];
            WorkspaceMoveService::writeState($s);
            return ['status' => 'error', 'error' => 'worker_not_started', 'message' => 'The roll-back could not start in the background.'];
        }
        return ['status' => 'ok', 'move' => WorkspaceMoveProgress::view($s)];
    }

    public static function rollbackMessage(string $code): string {
        return [
            'unknown_move' => 'This move is not known on this server.', 'not_moved' => 'Only a finished move can be rolled back.',
            'archive_expired' => 'The archive period is over. The source copy was deleted.', 'archive_missing' => 'The archived copy is missing.',
            'rollback_running' => 'A roll-back is already running.', 'folder_in_use' => 'The original folder exists again. Move or rename it first.',
            'target_unreachable' => 'The other server did not answer. Nothing changed here. Try again when it is online.',
        ][$code] ?? 'The roll-back stopped (' . $code . ').';
    }

    /** The roll-back worker. @return array{ok:bool,error?:string} */
    public static function rollback(string $moveId): array {
        $state = WorkspaceMoveService::readState($moveId);
        if ($state === null || ($state['role'] ?? '') !== 'source' || ($state['status'] ?? '') !== 'done') return ['ok' => false, 'error' => 'not_moved'];
        $a = (array)($state['archive'] ?? []);
        if (!empty($a['deleted_at']) || (int)($a['until'] ?? 0) <= self::now()) return ['ok' => false, 'error' => 'archive_expired'];
        $set = static function (array &$st, string $step, int $progress): void { $st['rollback'] = ['status' => 'running', 'step' => $step, 'progress' => $progress] + (array)($st['rollback'] ?? []); $st['rollback']['step'] = $step; $st['rollback']['progress'] = $progress; WorkspaceMoveService::writeState($st); };
        $bad = static function (array &$st, string $err): array { $st['rollback'] = ['status' => 'failed', 'error' => $err]; WorkspaceMoveService::writeState($st); return ['ok' => false, 'error' => $err]; };
        $set($state, 'Stopping the copy on the target', 5);
        $peer = RelayPeerStore::find((string)$state['peer_id']);
        if ($peer === null) return $bad($state, 'unknown_peer');
        // The target stops and archives its copy first: two copies never run at once.
        $r = RelayPeerService::call($peer, 'move/rollback', ['move_id' => $moveId], 120);
        if (!$r['ok'] || empty($r['data']['ok'])) return $bad($state, 'target_unreachable');
        $set($state, 'Restoring the project folder', 30);
        $live = self::liveFolder($state);
        $res = WorkspaceMoveArchive::restore((string)$a['folder'], $live);
        if (empty($res['ok'])) return $bad($state, (string)$res['error']);
        $set($state, 'Restoring the workspaces', 70);
        $meta = WorkspaceMoveArchive::meta((string)$a['folder']) ?? [];
        $recs = [];
        foreach ((array)($meta['records'] ?? []) as $rec) {
            if (!is_array($rec)) continue;
            unset($rec['move']);   // the old record, as it was before the move (its resume id and settings stay)
            $recs[] = $rec;
        }
        if ($recs !== [] && !ConfigService::saveWorkspaces(['sessions' => $recs], [])) return $bad($state, 'records_not_saved');
        self::removeForwardsOf($moveId);
        $set($state, 'Starting the agents', 85);
        try { WorkspaceMoveService::hookFor($state)->restart((array)($state['stopped'] ?? [])); } catch (\Throwable $e) { /* the person can start them by hand */ }
        $state['rollback'] = ['status' => 'done', 'step' => 'Rolled back', 'progress' => 100, 'finished_at' => self::now()];
        $state['status'] = 'rolled_back';
        $state['history'][] = ['at' => self::now(), 'phase' => 'retire', 'status' => 'rolled_back'];
        WorkspaceMoveService::writeState($state);
        return ['ok' => true];
    }

    // =====================================================================
    // Expiry
    // =====================================================================

    /**
     * Delete the archives and the forwards that are past their period. One activity row for each archive.
     *
     * @return array{archives:int,forwards:int}
     */
    public static function sweepExpired(): array {
        $now = self::now();
        $n = ['archives' => 0, 'forwards' => 0];
        foreach (WorkspaceMoveService::listStates() as $s) {
            $a = $s['archive'] ?? null;
            if (!is_array($a) || !empty($a['deleted_at']) || (int)($a['until'] ?? 0) > $now) continue;
            if (!in_array((string)($s['status'] ?? ''), ['done', 'rolled_back', 'aborted'], true)) continue;
            $dir = (string)($a['folder'] ?? '');
            if ($dir !== '' && is_dir($dir) && !WorkspaceMoveArchive::remove($dir)) continue;   // refused or failed: try again next tick
            $a['deleted_at'] = $now;
            $s['archive'] = $a;
            WorkspaceMoveService::writeState($s);
            self::removeForwardsOf((string)$s['move_id']);
            $n['archives']++;
            try {
                $op = 'move-archive-' . $s['move_id'];
                ActivityService::register($op, 'move', 'Deleted the archived copy of ' . ((string)($s['workspace_name'] ?? '') ?: 'a workspace') . ' after the archive period', ['meta' => ['kind' => 'move']]);
                ActivityService::finish($op, 'Archive deleted');
            } catch (\Throwable $e) { /* best effort */ }
        }
        $f = self::forwards();
        foreach ($f as $old => $e) if ((int)($e['until'] ?? 0) <= $now) { unset($f[$old]); $n['forwards']++; }
        if ($n['forwards'] > 0) self::saveForwards($f);
        return $n;
    }
}
