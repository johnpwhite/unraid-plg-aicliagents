<?php
/**
 * <module_context>
 *     <name>WorkspaceMoveRecovery</name>
 *     <description>docs/specs/WORKSPACE_MOVE_BETWEEN_SERVERS.md, "Edge cases" and the supervisor of slice 4. failAfterInstall()
 *     is the failure branch after the target installed: tell the target to abort (it archives its copy), restart the source
 *     copy, mark the move failed. tick() runs from the supervisor's Relay tick (relay-agent.php move-tick; boot=true at boot):
 *     it ends a move that waited too long for the confirm (asks move/status first), starts a retire that did not start,
 *     fails a move that a crash left unfinished, sends a lost abort or confirm again, and deletes expired archives and
 *     forwards.</description>
 *     <dependencies>WorkspaceMoveService, WorkspaceMoveRetire, WorkspaceMoveArrive, WorkspaceMoveStaging, RelayPeerService</dependencies>
 *     <constraints>The source copy restarts only after the abort call or after the 30 minute wait with no sign of a running
 *     target. A move that a worker still runs is not touched (staleness window). Every step is safe to repeat.</constraints>
 * </module_context>
 */

namespace AICliAgents\Services;

final class WorkspaceMoveRecovery {
    /** A source move with no state write for this long (seconds) has lost its worker. The install call can take an hour. */
    const STALE = 1200;
    const STALE_INSTALL = 4200;
    const ABORT_RETRY_WINDOW = 604800;   // 7 days
    const EXTEND = 600;

    /** Test seam: replaces time(). */
    public static ?int $now = null;
    private static function now(): int { return self::$now ?? time(); }

    /**
     * After the install: ask the target to abort (it archives its copy), restart the source copy, end the move as failed.
     * When the target does not answer, the abort stays pending and the tick sends it again.
     *
     * @return array<string,mixed> the new state
     */
    public static function failAfterInstall(array $state, string $error): array {
        $moveId = (string)$state['move_id'];
        $peer = RelayPeerStore::find((string)$state['peer_id']);
        $acked = false;
        if ($peer !== null) {
            $r = RelayPeerService::call($peer, 'move/abort', ['move_id' => $moveId, 'reason' => $error], 30);
            $acked = $r['ok'] && !empty($r['data']['ok']);
        }
        try { WorkspaceMoveService::hookFor($state)->restart((array)($state['stopped'] ?? [])); } catch (\Throwable $e) { /* the person can start them by hand */ }
        $state['abort_pending'] = !$acked;
        return WorkspaceMoveService::end($state, 'failed', $error);
    }

    /**
     * @return array{confirm_timeout:int,retire_started:int,interrupted:int,abort_resent:int,confirms_resent:int,expired:array{archives:int,forwards:int},staging:int}
     */
    public static function tick(bool $boot = false): array {
        $now = self::now();
        $out = ['confirm_timeout' => 0, 'retire_started' => 0, 'interrupted' => 0, 'abort_resent' => 0, 'confirms_resent' => 0, 'expired' => ['archives' => 0, 'forwards' => 0], 'staging' => 0];
        foreach (WorkspaceMoveService::listStates() as $s) {
            $role = (string)($s['role'] ?? ''); $phase = (string)($s['phase'] ?? ''); $status = (string)($s['status'] ?? '');
            $age = $now - (int)($s['updated_at'] ?? $now);
            if ($role === 'source') {
                if ($phase === 'start' && $status === 'waiting') {
                    if ($now >= (int)($s['confirm_deadline'] ?? 0)) { self::confirmLate($s); $out['confirm_timeout']++; }
                } elseif ($phase === 'start' && $status === 'confirmed') {
                    if ($boot || $age > 60) { WorkspaceMoveService::launchWorker('retire', (string)$s['move_id']); $out['retire_started']++; }
                } elseif ($phase === 'retire' && $status === 'running') {
                    if ($boot || $age > 600) { WorkspaceMoveService::launchWorker('retire', (string)$s['move_id']); $out['retire_started']++; }
                } elseif (in_array($status, ['running', 'transferred', 'installed'], true) && in_array($phase, ['precheck', 'quiesce', 'package', 'transfer', 'install'], true)) {
                    $limit = $phase === 'install' ? self::STALE_INSTALL : self::STALE;
                    if ($boot || $age > $limit) { self::interrupted($s); $out['interrupted']++; }
                } elseif ($status === 'failed' && !empty($s['abort_pending']) && $age < self::ABORT_RETRY_WINDOW) {
                    $peer = RelayPeerStore::find((string)$s['peer_id']);
                    if ($peer !== null) {
                        $r = RelayPeerService::call($peer, 'move/abort', ['move_id' => $s['move_id'], 'reason' => (string)$s['error']], 30);
                        if ($r['ok'] && !empty($r['data']['ok'])) { $s['abort_pending'] = false; WorkspaceMoveService::writeState($s); }
                        $out['abort_resent']++;
                    }
                }
            } elseif ($role === 'target') {
                // The target of a move that never finished: the staging copy is swept after 24 hours; the state follows.
                if (in_array($phase, ['precheck', 'transfer'], true) && !in_array($status, WorkspaceMoveService::TERMINAL, true) && $age > WorkspaceMoveService::TRANSFER_DEADLINE + 3600) {
                    WorkspaceMoveService::end($s, 'aborted', 'stale');
                }
            }
        }
        $out['confirms_resent'] = WorkspaceMoveArrive::retryConfirms();
        $out['expired'] = WorkspaceMoveRetire::sweepExpired();
        return $out;
    }

    /** The confirm did not come in 30 minutes: ask the target, then restart the source copy. */
    private static function confirmLate(array $s): void {
        $peer = RelayPeerStore::find((string)$s['peer_id']);
        $r = $peer !== null ? RelayPeerService::call($peer, 'move/status', ['move_id' => $s['move_id']], 30) : ['ok' => false, 'data' => []];
        if ($r['ok'] && !empty($r['data']['ok'])) {
            $ms = (string)($r['data']['move_status'] ?? '');
            if (in_array($ms, ['done', 'confirmed'], true)) {
                // The target finished, only the confirm was lost. Take it as the confirm.
                if (WorkspaceMoveService::transition($s, 'start', 'confirmed', ['confirmed_at' => self::now()]) !== null) WorkspaceMoveService::launchWorker('retire', (string)$s['move_id']);
                return;
            }
            if ($ms === 'running' && empty($s['confirm_extended'])) {   // still starting its agents: one more wait
                $s['confirm_extended'] = true;
                $s['confirm_deadline'] = self::now() + self::EXTEND;
                WorkspaceMoveService::writeState($s);
                return;
            }
        }
        self::failAfterInstall($s, 'confirm_timeout');
    }

    /** A crash left this move unfinished before the start phase: tell the target, restart the source copy, fail it. */
    private static function interrupted(array $s): void {
        $peer = RelayPeerStore::find((string)$s['peer_id']);
        $acked = false;
        if ($peer !== null && !empty($s['target_begun'])) {
            $r = RelayPeerService::call($peer, 'move/abort', ['move_id' => $s['move_id'], 'reason' => 'source_interrupted'], 30);
            $acked = $r['ok'] && !empty($r['data']['ok']);
        } else { $acked = true; }
        try { WorkspaceMoveService::hookFor($s)->restart((array)($s['stopped'] ?? [])); } catch (\Throwable $e) { /* best effort */ }
        $pkg = WorkspaceMoveService::stateDir() . '/' . $s['move_id'] . '.pkg';
        WorkspaceMoveHistory::rmrf($pkg);
        $s['abort_pending'] = !$acked;
        WorkspaceMoveService::end($s, 'failed', 'interrupted');
    }
}
