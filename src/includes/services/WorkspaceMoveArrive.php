<?php
/**
 * <module_context>
 *     <name>WorkspaceMoveArrive</name>
 *     <description>docs/specs/WORKSPACE_MOVE_BETWEEN_SERVERS.md, phase 6 on the TARGET and the target half of abort and
 *     roll-back. onStart() accepts the signed move/start and launches the worker. run() starts each installed workspace
 *     with its conversation (the normal start path: the resume records the install wrote), checks that each agent started
 *     with that conversation (the adapter's verify and the pane: no "no conversation found"), then sends the signed
 *     move/confirm to the source. archiveCopy() stops the target copy and archives it (on an abort or a roll-back): the
 *     target never keeps a running copy that the source also runs.</description>
 *     <dependencies>WorkspaceMoveService, WorkspaceMoveArchive, WorkspaceMoveQuiesce, HistoryCarryRegistry, WorkspaceMoveHistory,
 *     SpawnService, TmuxService, ProcessManager, RelayPeerService, ConfigService</dependencies>
 *     <constraints>The confirm is sent only when every workspace runs and its conversation verified. A failed start stops
 *     the copies it started and sends confirm with ok:false. A repeat of any call is harmless. Seams: $starter, $running,
 *     $paneReader, $verifier, $sleep.</constraints>
 * </module_context>
 */

namespace AICliAgents\Services;

final class WorkspaceMoveArrive {
    const VERIFY_ROUNDS = 15;
    const VERIFY_PAUSE = 3;
    const CONFIRM_TRIES = 3;
    /** The agent says this when the resume id does not match a stored conversation. */
    const NO_CONVERSATION = '/no (conversation|session|chat)s? (found|to resume)|could not (find|resume)|session not found|no previous (conversation|session)/i';

    /** Test seam: callable(string $newId): array (answer of SpawnService::startWorkspace). */
    public static $starter = null;
    /** Test seam: callable(string $newId): bool. */
    public static $running = null;
    /** Test seam: callable(string $agentId, string $newId): string (the plain pane text). */
    public static $paneReader = null;
    /** Test seam: callable(array $ctx, string $agentId): bool (the adapter's verify). */
    public static $verifier = null;
    /** Test seam: callable(int $seconds). */
    public static $sleep = null;
    /** Test seam: replaces the plugin config. */
    public static ?array $configForTests = null;

    private static function pause(int $s): void { if (self::$sleep !== null) (self::$sleep)($s); else sleep($s); }
    private static function now(): int { return time(); }

    /** @return array<string,mixed> */
    private static function config(): array {
        if (self::$configForTests !== null) return self::$configForTests;
        $c = function_exists('getAICliConfig') ? getAICliConfig() : [];
        return is_array($c) ? $c : [];
    }

    /** @return array<string,array<string,mixed>> id => record */
    private static function recordsById(): array {
        $by = [];
        foreach ((array)(ConfigService::getWorkspaces()['sessions'] ?? []) as $s) if (is_array($s) && isset($s['id'])) $by[(string)$s['id']] = $s;
        return $by;
    }

    // ---- move/start ----

    /** @return array{0:int,1:array<string,mixed>} */
    public static function onStart(array $row, string $id, ?array $state): array {
        if ($state === null || ($state['role'] ?? '') !== 'target' || ($state['peer_id'] ?? '') !== $row['id'] || !is_array($state['install'] ?? null)) return [404, ['ok' => false, 'error' => 'unknown_move']];
        if (($state['phase'] ?? '') === 'start') return [200, ['ok' => true, 'repeat' => true]];
        if (($state['phase'] ?? '') !== 'install' || ($state['status'] ?? '') !== 'installed') return [409, ['ok' => false, 'error' => 'not_installed']];
        $arrived = (array)($state['install']['arrived'] ?? []);
        $last = $arrived !== [] ? (array)end($arrived) : [];
        $next = WorkspaceMoveService::transition($state, 'start', 'running', ['started_at' => self::now(), 'peer_name' => RelayPeerStore::displayName($row), 'workspace_name' => (string)($last['name'] ?? '')]);
        if ($next === null) return [409, ['ok' => false, 'error' => 'not_installed']];
        if (!WorkspaceMoveService::launchWorker('arrive', $id)) return [503, ['ok' => false, 'error' => 'worker_not_started']];
        return [200, ['ok' => true, 'accepted' => true]];
    }

    // ---- the worker ----

    /**
     * Start every installed workspace, verify its conversation, confirm to the source. Safe to run again.
     *
     * @return array{ok:bool,error?:string}
     */
    public static function run(string $moveId): array {
        $state = WorkspaceMoveService::readState($moveId);
        if ($state === null || ($state['role'] ?? '') !== 'target' || ($state['phase'] ?? '') !== 'start') return ['ok' => false, 'error' => 'unknown_move'];
        if (in_array((string)$state['status'], WorkspaceMoveService::TERMINAL, true)) return ['ok' => true];
        $peer = RelayPeerStore::find((string)$state['peer_id']);
        if ($peer === null) return ['ok' => false, 'error' => 'unknown_peer'];
        if (empty($state['confirm_pending'])) {
            $started = [];
            $err = self::startAndVerify($state, $started);
            if ($err !== null) {
                // Stop what started, tell the source. The source restarts its copy and aborts us: the abort archives this copy.
                try { (WorkspaceMoveService::$quiesce ?? new WorkspaceMoveQuiesce())->quiesce(array_values((array)$state['install']['ids'])); } catch (\Throwable $e) { /* best effort */ }
                $state['start_error'] = $err;
                WorkspaceMoveService::writeState($state);
                self::sendConfirm($peer, $moveId, ['ok' => false, 'error' => $err]);
                return ['ok' => false, 'error' => $err];
            }
            $state['confirm_pending'] = $started;
            WorkspaceMoveService::writeState($state);
        }
        return self::deliverConfirm($state, $peer);
    }

    /** Send the pending confirm; on the source's yes, finish the move on this side. @return array{ok:bool,error?:string} */
    public static function deliverConfirm(array $state, array $peer): array {
        $moveId = (string)$state['move_id'];
        $r = self::sendConfirm($peer, $moveId, ['ok' => true, 'started' => (array)$state['confirm_pending']]);
        if ($r['ok'] && !empty($r['data']['ok'])) {
            // The records say "running here"; the tray row closes.
            $upd = [];
            foreach (self::recordsById() as $rid => $rec) {
                if (in_array($rid, array_values((array)$state['install']['ids']), true)) { $rec['move']['state'] = 'running'; $upd[] = $rec; }
            }
            if ($upd !== []) ConfigService::saveWorkspaces(['sessions' => $upd], []);
            unset($state['confirm_pending']);
            WorkspaceMoveService::transition($state, 'start', 'done');
            return ['ok' => true];
        }
        if (($r['data']['error'] ?? '') === 'move_aborted') {   // the source gave up: never two running copies
            self::archiveCopy($state, 'aborted_by_source');
            return ['ok' => false, 'error' => 'move_aborted'];
        }
        return ['ok' => false, 'error' => 'confirm_unreachable'];   // the tick sends it again
    }

    /** @return array<string,mixed> */
    private static function sendConfirm(array $peer, string $moveId, array $body): array {
        $r = ['ok' => false, 'data' => []];
        for ($i = 0; $i < self::CONFIRM_TRIES; $i++) {
            $r = RelayPeerService::call($peer, 'move/confirm', ['move_id' => $moveId] + $body, 60);
            if ($r['ok'] || !empty($r['data']['error'])) return $r;
            if ($i + 1 < self::CONFIRM_TRIES) self::pause(WorkspaceMoveService::BACKOFF[$i]);
        }
        return $r;
    }

    /**
     * @param list<array<string,mixed>> $started filled with {old_id,new_id,verified}
     * @return string|null an error code, or null when every workspace runs with its conversation
     */
    private static function startAndVerify(array $state, array &$started): ?string {
        $by = self::recordsById();
        $config = self::config();
        $oldOf = array_flip(array_map('strval', (array)$state['install']['ids']));
        foreach ((array)$state['install']['ids'] as $old => $new) {
            $new = (string)$new;
            $rec = $by[$new] ?? null;
            if ($rec === null) return 'record_missing:' . $new;
            $r = self::$starter !== null ? (self::$starter)($new) : SpawnService::startWorkspace($new);
            if (!empty($r['error'])) return 'start_failed:' . $new;
            $chat = WorkspaceMoveHistory::chatId($rec);
            $verified = false;
            if ($chat !== '') {
                $v = self::verifyConversation($rec, $chat, $config);
                if ($v !== null) return $v . ':' . $new;
                $verified = true;
            } elseif (!self::isRunning($new)) {
                return 'not_running:' . $new;
            }
            $started[] = ['old_id' => (string)$old, 'new_id' => $new, 'verified' => $verified];
        }
        return null;
    }

    private static function isRunning(string $id): bool {
        return self::$running !== null ? (bool)(self::$running)($id) : ProcessManager::isRunning($id);
    }

    /** @return string|null error code or null when the agent runs with that conversation */
    private static function verifyConversation(array $rec, string $chat, array $config): ?string {
        $id = (string)$rec['id']; $agent = (string)($rec['agentId'] ?? '');
        $adapter = HistoryCarryRegistry::forAgent($agent);
        $ctx = [
            'home' => WorkspaceMoveHistory::home(WorkspaceMoveHistory::user($config)), 'agentId' => $agent, 'sessionId' => $chat,
            'workspacePath' => (string)($rec['path'] ?? ''), 'launchDir' => WorkspaceMoveHistory::launchDir($rec, $config),
            'user' => WorkspaceMoveHistory::user($config), 'agentVersion' => WorkspaceMoveHistory::version($agent), 'stageDir' => '',
        ];
        for ($i = 0; $i < self::VERIFY_ROUNDS; $i++) {
            if (self::isRunning($id)) {
                $pane = self::$paneReader !== null ? (string)(self::$paneReader)($agent, $id) : TmuxService::plainPaneText(TmuxService::capturePaneRaw($agent, $id));
                if (preg_match(self::NO_CONVERSATION, $pane) === 1) return 'no_conversation_found';
                $ok = self::$verifier !== null ? (bool)(self::$verifier)($ctx, $agent) : ($adapter !== null && $adapter->verify($ctx));
                if ($ok) return null;
            }
            self::pause(self::VERIFY_PAUSE);
        }
        return self::isRunning($id) ? 'conversation_not_verified' : 'not_running';
    }

    // ---- archive of the target copy (abort or roll-back) ----

    /** @return array{0:int,1:array<string,mixed>} */
    public static function onRollback(array $row, string $id, ?array $state): array {
        if ($state === null || ($state['role'] ?? '') !== 'target' || ($state['peer_id'] ?? '') !== $row['id']) return [404, ['ok' => false, 'error' => 'unknown_move']];
        if (!is_array($state['install'] ?? null)) return [409, ['ok' => false, 'error' => 'not_installed']];
        return self::archiveCopy($state, 'rolled_back_by_source');
    }

    /**
     * Stop the target copy and archive it: project folder, records. Idempotent.
     *
     * @return array{0:int,1:array<string,mixed>}
     */
    public static function archiveCopy(array $state, string $reason): array {
        $moveId = (string)$state['move_id'];
        if (is_array($state['archive'] ?? null) && !empty($state['archive']['folder'])) return [200, ['ok' => true, 'archived' => true, 'repeat' => true]];
        $ids = array_values((array)($state['install']['ids'] ?? []));
        $hook = WorkspaceMoveService::$quiesce ?? new WorkspaceMoveQuiesce();
        $q = $hook->quiesce($ids);
        if (empty($q['ok'])) return [409, ['ok' => false, 'error' => 'stop_failed']];
        $by = self::recordsById();
        $recs = [];
        foreach ($ids as $nid) if (isset($by[$nid])) $recs[] = $by[$nid];
        $folder = rtrim((string)($state['install_folder'] ?? ''), '/');
        $name = (string)($state['workspace_name'] ?? '');
        $arch = null;
        if ($folder !== '' && is_dir($folder)) {
            $root = WorkspaceMoveArchive::root($folder);
            if ($root === null) return [409, ['ok' => false, 'error' => 'no_archive_root']];
            $until = self::now() + WorkspaceMoveRetire::keepDays(null) * 86400;
            $r = WorkspaceMoveArchive::store($folder, $root, WorkspaceMoveArchive::folderName($name, $moveId), [
                'move_id' => $moveId, 'role' => 'target', 'records' => $recs, 'ids' => $ids, 'peer_id' => $state['peer_id'], 'until' => $until, 'reason' => $reason,
            ]);
            if (empty($r['ok'])) return [409, ['ok' => false, 'error' => (string)$r['error']]];
            if (($r['method'] ?? '') === 'copy') WorkspaceMoveHistory::rmrf($folder);   // only after the verified archive
            $arch = ['folder' => $r['dir'], 'until' => $until, 'created_at' => self::now(), 'method' => $r['method']];
        }
        // The workspaces leave the list on this server; the archive holds their records.
        if ($ids !== []) {
            $keep = [];
            foreach ((array)(ConfigService::getWorkspaces()['sessions'] ?? []) as $s) if (is_array($s) && !in_array((string)($s['id'] ?? ''), $ids, true)) $keep[] = $s;
            ConfigService::saveWorkspaces(['sessions' => $keep], $ids);
        }
        if ($arch !== null) $state['archive'] = $arch;
        $state['status'] = 'aborted'; $state['error'] = $reason;
        $state['history'][] = ['at' => self::now(), 'phase' => (string)($state['phase'] ?? ''), 'status' => 'aborted', 'error' => $reason];
        WorkspaceMoveService::writeState($state);
        return [200, ['ok' => true, 'archived' => true]];
    }

    // ---- supervisor ----

    /** Send a pending confirm again. @return int the number of confirms sent */
    public static function retryConfirms(): int {
        $n = 0;
        foreach (WorkspaceMoveService::listStates() as $s) {
            if (($s['role'] ?? '') !== 'target' || ($s['phase'] ?? '') !== 'start' || ($s['status'] ?? '') !== 'running' || empty($s['confirm_pending'])) continue;
            $peer = RelayPeerStore::find((string)$s['peer_id']);
            if ($peer === null) continue;
            self::deliverConfirm($s, $peer); $n++;
        }
        return $n;
    }
}
