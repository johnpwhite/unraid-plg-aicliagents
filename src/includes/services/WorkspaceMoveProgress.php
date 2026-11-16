<?php
/**
 * <module_context>
 *     <name>WorkspaceMoveProgress</name>
 *     <description>docs/specs/WORKSPACE_MOVE_BETWEEN_SERVERS.md, "Slice 4 API". view() turns a move state file into the
 *     JSON view that move_status returns (stage, plain label, progress, step, error words, roll-back facts). sync() writes
 *     the Activity tray row of a move on this server (one row for each move, id `move-<move_id>`), on the source and on
 *     the target. Both are pure reads of the state, plus the tray write.</description>
 *     <dependencies>WorkspaceMoveService (phases), RelayPeerStore, ActivityService</dependencies>
 *     <constraints>The view holds no secret value and no key. sync() never throws, and it writes nothing when a test
 *     isolated the move state folder but not the Activity folder (so a test cannot touch the live tray).</constraints>
 * </module_context>
 */

namespace AICliAgents\Services;

final class WorkspaceMoveProgress {
    /** stage => [plain label, progress low, progress high] */
    const STAGES = [
        'checking' => ['Checking the target', 0, 5],
        'stopping' => ['Stopping the agents', 5, 10],
        'packaging' => ['Preparing the files', 10, 25],
        'copying' => ['Copying the project folder', 25, 75],
        'installing' => ['Installing on the target', 75, 85],
        'starting' => ['Starting the agents with their conversation', 85, 95],
        'waiting_confirm' => ['Waiting for the target to confirm', 95, 95],
        'retiring' => ['Archiving the source copy', 95, 99],
        'done' => ['Moved', 100, 100],
        'failed' => ['The move failed', 0, 0],
        'aborted' => ['The move was cancelled', 0, 0],
        'rolling_back' => ['Rolling back', 0, 100],
        'rolled_back' => ['Rolled back', 100, 100],
    ];

    /** Test seam: replaces time(). */
    public static ?int $now = null;
    private static function now(): int { return self::$now ?? time(); }

    public static function bytes(int $n): string {
        if ($n >= 1073741824) return sprintf('%.1f GB', $n / 1073741824);
        if ($n >= 1048576) return sprintf('%.1f MB', $n / 1048576);
        return sprintf('%d KB', (int)ceil($n / 1024));
    }

    /** The plain sentence for an error code of the move (never a path of a secret). */
    public static function errorText(string $code): string {
        if ($code === '') return '';
        $base = explode(':', $code, 2)[0];
        $map = [
            'unknown_peer' => 'The target server is not linked.', 'source_only_on_user_share' => 'The project folder is only reachable through /mnt/user. The copy does not read through it.',
            'worktree_outside_project' => 'A git worktree lives outside the project folder.', 'precheck' => 'The target refused the move.',
            'history_cannot_carry' => 'Some conversations cannot move. Start again and tick the box that says the conversation does not move.',
            'quiesce' => 'An agent could not be stopped cleanly.', 'package' => 'The files could not be prepared.',
            'transfer' => 'The copy to the target stopped.', 'begin' => 'The target did not accept the copy.', 'commit' => 'The target did not accept the copy.',
            'install' => 'The target could not install the copy.', 'start' => 'The agents did not start on the target.',
            'confirm_timeout' => 'The target did not confirm in time. The workspace runs on this server as before.',
            'target_failed' => 'The agents did not start with their conversation on the target. The workspace runs on this server as before.',
            'worker_not_started' => 'The move could not start in the background.', 'aborted' => 'The move was cancelled.',
            'retire' => 'The source copy could not be archived. The workspace runs on the target; nothing was removed here.',
        ];
        return $map[$base] ?? 'The move stopped (' . $base . ').';
    }

    /** The stage key of a state. */
    public static function stage(array $s): string {
        $status = (string)($s['status'] ?? ''); $phase = (string)($s['phase'] ?? ''); $role = (string)($s['role'] ?? '');
        if ($status === 'rolled_back') return 'rolled_back';
        if (($s['rollback']['status'] ?? '') === 'running') return 'rolling_back';
        if ($status === 'failed') return 'failed';
        if ($status === 'aborted') return 'aborted';
        if ($status === 'done') return 'done';
        if ($role === 'target') {
            return match ($phase) { 'install' => 'installing', 'start' => ($status === 'confirmed' ? 'done' : 'starting'), default => 'copying' };
        }
        switch ($phase) {
            case 'quiesce': return 'stopping';
            case 'package': return 'packaging';
            case 'transfer': return 'copying';
            case 'install': return 'installing';
            case 'start': return $status === 'waiting' ? 'waiting_confirm' : 'starting';
            case 'retire': return 'retiring';
            default: return 'checking';
        }
    }

    /** 0 to 100 for a stage of a state. */
    public static function progress(array $s, string $stage): int {
        [, $lo, $hi] = self::STAGES[$stage] ?? ['', 0, 0];
        if ($stage === 'rolling_back') return max(0, min(100, (int)($s['rollback']['progress'] ?? 0)));
        if ($stage === 'copying') {
            $total = max(1, (int)($s['files_bytes'] ?? 0));
            $sent = min($total, (int)($s['transfer']['sent_bytes'] ?? 0));
            if (($s['status'] ?? '') === 'transferred') $sent = $total;
            return $lo + (int)floor(($hi - $lo) * $sent / $total);
        }
        return $lo;
    }

    public static function step(array $s, string $stage): string {
        $label = self::STAGES[$stage][0] ?? '';
        if ($stage === 'copying') {
            $total = (int)($s['files_bytes'] ?? 0);
            $sent = min($total, (int)($s['transfer']['sent_bytes'] ?? 0));
            if (($s['status'] ?? '') === 'transferred') $sent = $total;
            return $total > 0 ? $label . ' ' . self::bytes($sent) . ' of ' . self::bytes($total) : $label;
        }
        if ($stage === 'done') return 'Moved to ' . self::peerName($s);
        if ($stage === 'rolling_back') return (string)($s['rollback']['step'] ?? $label);
        if ($stage === 'failed' || $stage === 'aborted') return self::errorText((string)($s['error'] ?? ''));
        return $label;
    }

    public static function peerName(array $s): string {
        $n = (string)($s['peer_name'] ?? '');
        if ($n !== '') return $n;
        try { $row = RelayPeerStore::find((string)($s['peer_id'] ?? '')); if ($row !== null) return RelayPeerStore::displayName($row); } catch (\Throwable $e) { /* none */ }
        return 'the other server';
    }

    /**
     * The view of a move (the shape is fixed in the spec, "Slice 4 API").
     *
     * @return array<string,mixed>
     */
    public static function view(array $s): array {
        $stage = self::stage($s);
        $arch = is_array($s['archive'] ?? null) ? $s['archive'] : null;
        $until = $arch !== null ? (int)($arch['until'] ?? 0) : 0;
        $canRollback = ($s['role'] ?? '') === 'source' && ($s['status'] ?? '') === 'done' && $arch !== null && empty($arch['deleted_at'])
            && $until > self::now() && ($s['rollback']['status'] ?? '') !== 'running';
        $moved = null;
        if (($s['role'] ?? '') === 'source' && is_array($s['moved_to'] ?? null) && in_array(($s['status'] ?? ''), ['done'], true)) {
            $moved = ['peer_name' => self::peerName($s), 'new_id' => (string)($s['moved_to']['new_id'] ?? ''), 'contact_id' => (string)($s['moved_to']['contact_id'] ?? '')];
        }
        $ids = (array)($s['install']['ids'] ?? []);
        $ws = [];
        foreach ((array)($s['workspace_ids'] ?? []) as $wid) $ws[] = ['id' => (string)$wid, 'name' => (string)($s['workspace_names'][$wid] ?? ''), 'agent_id' => (string)($s['workspace_agents'][$wid] ?? ''), 'new_id' => (string)($ids[$wid] ?? '')];
        $err = (string)($s['error'] ?? '');
        if ($err === '' && ($s['rollback']['status'] ?? '') === 'failed') $err = 'rollback:' . (string)($s['rollback']['error'] ?? 'failed');
        return [
            'move_id' => (string)($s['move_id'] ?? ''), 'role' => (string)($s['role'] ?? ''), 'peer_id' => (string)($s['peer_id'] ?? ''),
            'peer_name' => self::peerName($s), 'workspace_id' => (string)($s['workspace_id'] ?? ''), 'workspace_name' => (string)($s['workspace_name'] ?? ''),
            'workspaces' => $ws, 'source_folder' => (string)($s['source_folder'] ?? ''), 'target_folder' => (string)($s['target_folder'] ?? ''),
            'stage' => $stage, 'stage_label' => self::STAGES[$stage][0] ?? '', 'progress' => self::progress($s, $stage), 'step' => self::step($s, $stage),
            'status' => (string)($s['status'] ?? ''), 'phase' => (string)($s['phase'] ?? ''), 'error' => $err, 'error_text' => self::errorText($err),
            'can_rollback' => $canRollback, 'rollback_until' => $until > 0 ? $until : null, 'moved_to' => $moved,
            'archive' => $arch === null ? null : ['folder' => (string)($arch['folder'] ?? ''), 'until' => $until, 'deleted' => !empty($arch['deleted_at'])],
            'conflicts' => array_values((array)($s['install']['secret_conflicts'] ?? [])), 'warnings' => array_values(array_map('strval', (array)($s['install']['warnings'] ?? []))),
            'created_at' => (int)($s['created_at'] ?? 0), 'updated_at' => (int)($s['updated_at'] ?? 0),
        ];
    }

    /** Write or update the tray row of this move. Best effort. */
    public static function sync(array $s): void {
        $id = (string)($s['move_id'] ?? '');
        if ($id === '') return;
        // A test that isolates the state folder must also isolate the tray folder.
        if (getenv('AICLI_MOVE_STATE_DIR') !== false && getenv('AICLI_MOVE_STATE_DIR') !== '' && (getenv('AICLI_ACTIVITY_DIR') === false || getenv('AICLI_ACTIVITY_DIR') === '')) return;
        $opId = 'move-' . $id;
        $stage = self::stage($s);
        $peer = self::peerName($s);
        $name = (string)($s['workspace_name'] ?? '');
        $label = (($s['role'] ?? '') === 'target')
            ? 'Receiving ' . ($name !== '' ? $name : 'a workspace') . ' from ' . $peer
            : 'Moving ' . ($name !== '' ? $name : 'a workspace') . ' to ' . $peer;
        $step = self::step($s, $stage);
        $meta = ['kind' => 'move'];
        switch ($stage) {
            case 'done': case 'rolled_back':
                ActivityService::update($opId, ['type' => 'move', 'label' => $label, 'meta' => $meta]);
                ActivityService::finish($opId, $step);
                break;
            case 'failed': case 'aborted':
                ActivityService::fail($opId, self::errorText((string)($s['error'] ?? '')) ?: 'The move stopped.', null, ['type' => 'move', 'label' => $label, 'meta' => $meta]);
                break;
            case 'waiting_confirm':
                ActivityService::update($opId, ['type' => 'move', 'label' => $label, 'step' => $step, 'progress' => 95, 'meta' => $meta]);
                ActivityService::wait($opId, $step, 95);
                break;
            default:
                ActivityService::update($opId, ['type' => 'move', 'label' => $label, 'step' => $step, 'progress' => self::progress($s, $stage), 'status' => 'running', 'meta' => $meta]);
        }
    }
}
