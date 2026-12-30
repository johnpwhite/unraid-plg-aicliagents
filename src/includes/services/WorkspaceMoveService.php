<?php
/**
 * <module_context>
 *     <name>WorkspaceMoveService</name>
 *     <description>docs/specs/WORKSPACE_MOVE_BETWEEN_SERVERS.md (#982), slice 1: move a workspace and its
 *     sub-agents to another linked Unraid box. This class holds both sides. SOURCE side: plan, pre-check,
 *     quiesce (through WorkspaceMoveQuiesceHook), package (manifest, records, path map, encrypted secrets),
 *     transfer in signed 8 MiB chunks. TARGET side: handlePeer() answers the signed `/peer/v1/move/*`
 *     calls (precheck, begin, chunk, status, commit, abort) and keeps the staging copy. Each side keeps one
 *     state file `moves/&lt;move_id&gt;.json`, written atomically after each step. Phases 5 to 7 (install, start and
 *     confirm, retire) are NOT built in slice 1: confirm and rollback refuse with `not_built_yet`.</description>
 *     <dependencies>RelayPeerService, RelayPeerStore, RelayGrants, RelayPeerCrypto, WorkspaceMoveStaging,
 *     WorkspaceMoveCrypto, WorkspaceMovePathMap, WorkspaceMoveQuiesceHook, ConfigService, SecretService,
 *     AgentRegistry, EventActor, AtomicWriteService</dependencies>
 *     <constraints>The grant `move.receive` (default off) gates every target call except status and abort of a
 *     move that this peer started. No agent tool, CLI verb or API for an agent starts a move: startMove()
 *     refuses an agent actor. The source stays the owner until phase 7. A secret value never goes to the
 *     state file, a log or an audit line. The project folder is read through its pool path, never /mnt/user.</constraints>
 * </module_context>
 */

namespace AICliAgents\Services;

final class WorkspaceMoveService {
    const PROTOCOL = 1;
    /** Phases of the spec table, in order. */
    const PHASES = ['precheck', 'quiesce', 'package', 'transfer', 'install', 'start', 'retire'];
    /** Statuses. `transferred` is the end of slice 1: the target holds a verified copy in staging. */
    const STATUSES = ['running', 'waiting', 'transferred', 'installed', 'confirmed', 'done', 'failed', 'aborted', 'rolled_back'];
    const TERMINAL = ['done', 'failed', 'aborted', 'rolled_back'];
    /** Slice 4: the source waits this long for the target's confirm, then asks move/status. */
    const CONFIRM_WAIT = 1800;
    /** Slice 4: the target needs this long to start its agents and verify the conversations. */
    const START_TIMEOUT = 60;
    /** #1595: how often the start call is repeated when the target gave no signed answer, and the seconds between. */
    const START_RETRIES = 3;
    const START_RETRY_WAIT = 5;
    const TRANSFER_DEADLINE = 86400;     // 24 h
    const INSTALL_TIMEOUT = 3600;        // the install call: unpack, verify, rewrite
    const CHUNK_TIMEOUT = 60;
    const MAX_ATTEMPTS = 5;
    const BACKOFF = [2, 5, 15, 30, 60];

    /** Test seam: replaces the quiesce hook. */
    public static ?WorkspaceMoveQuiesceHook $quiesce = null;
    /** Test seam: replaces sleep(). */
    public static $sleep = null;
    /** Test seam: replaces time(). */
    public static ?int $now = null;
    /** Test seam: a callable(int $skipChunks): resource|null that gives the package stream instead of tar. */
    public static $streamOpener = null;

    /** Test seam: replaces the plugin config for enabled(). */
    public static ?array $configForTests = null;

    private static function now(): int { return self::$now ?? time(); }

    /**
     * The server switch "Allow moving workspaces to another server" (config key move_enabled, default on; #1010).
     * Only a person sets it, on Settings. Off: no move starts here and every /peer/v1/move/* call is refused.
     */
    public static function enabled(): bool {
        $config = self::$configForTests;
        if ($config === null) {
            try { $config = ConfigService::getConfig(); } catch (\Throwable $e) { $config = []; }
        }
        return (string)($config['move_enabled'] ?? '1') !== '0';
    }

    // =====================================================================
    // State file
    // =====================================================================

    public static function validId(string $id): bool { return WorkspaceMoveStaging::validMoveId($id); }

    public static function newMoveId(): string { return 'mv_' . bin2hex(random_bytes(8)); }

    /** `~/.aicli/moves`. Test seam: env AICLI_MOVE_STATE_DIR. */
    public static function stateDir(): string {
        $e = getenv('AICLI_MOVE_STATE_DIR');
        return ($e !== false && $e !== '') ? rtrim($e, '/') : ConfigService::getUserStatePath() . '/moves';
    }

    public static function stateFile(string $id): string { return self::stateDir() . '/' . $id . '.json'; }

    /** @return array<string,mixed>|null */
    public static function readState(string $id): ?array {
        if (!self::validId($id)) return null;
        $f = self::stateFile($id);
        $s = is_file($f) ? json_decode((string)@file_get_contents($f), true) : null;
        return is_array($s) ? $s : null;
    }

    /** Atomic write. The state never holds a secret value or a key. */
    public static function writeState(array $state): bool {
        $id = (string)($state['move_id'] ?? '');
        if (!self::validId($id)) return false;
        $state['updated_at'] = self::now();
        $ok = AtomicWriteService::writeJson(self::stateFile($id), $state);
        if ($ok) {
            @chmod(self::stateFile($id), 0600);
            try { WorkspaceMoveProgress::sync($state); } catch (\Throwable $e) { /* the tray row is best effort */ }
        }
        return $ok;
    }

    /** @return array<string,mixed> */
    public static function newState(string $role, string $moveId, string $peerId, array $extra = []): array {
        return $extra + [
            'schema' => 1, 'move_id' => $moveId, 'role' => $role, 'peer_id' => $peerId,
            'phase' => '', 'status' => 'running', 'error' => '', 'created_at' => self::now(), 'updated_at' => self::now(),
            'history' => [],
        ];
    }

    /** Is the step from $from to $to allowed? The first phase is `precheck`; a phase may repeat or go one step on. */
    public static function canMove(string $from, string $to): bool {
        $t = array_search($to, self::PHASES, true);
        if ($t === false) return false;
        if ($from === '') return $t === 0;
        $f = array_search($from, self::PHASES, true);
        return $f !== false && ($t === $f || $t === $f + 1);
    }

    /**
     * Move the state to a phase and save it. Refuses a step that skips or goes back, and any change after a
     * terminal status. Returns the new state, or null when refused (the file is unchanged).
     *
     * @return array<string,mixed>|null
     */
    public static function transition(array $state, string $phase, string $status = 'running', array $patch = []): ?array {
        if (in_array((string)($state['status'] ?? ''), self::TERMINAL, true)) return null;
        if (!in_array($status, self::STATUSES, true)) return null;
        if (!self::canMove((string)($state['phase'] ?? ''), $phase)) return null;
        $state = $patch + $state;
        $state['phase'] = $phase;
        $state['status'] = $status;
        $state['history'][] = ['at' => self::now(), 'phase' => $phase, 'status' => $status];
        if (count($state['history']) > 200) $state['history'] = array_slice($state['history'], -200);
        return self::writeState($state) ? $state : null;
    }

    /** End a move as failed or aborted (allowed from any non-terminal state). */
    public static function end(array $state, string $status, string $error = ''): array {
        if (in_array((string)($state['status'] ?? ''), self::TERMINAL, true)) return $state;
        $state['status'] = $status;
        $state['error'] = $error;
        $state['history'][] = ['at' => self::now(), 'phase' => (string)($state['phase'] ?? ''), 'status' => $status, 'error' => $error];
        self::writeState($state);
        return $state;
    }

    // =====================================================================
    // SOURCE side
    // =====================================================================

    /**
     * What moves: the workspace and each sub-agent below it (spawn.parent), children first, parent last.
     *
     * @param list<array<string,mixed>>|null $sessions saved workspaces (test seam; default the live list)
     * @return array{ok:bool,error?:string,parent?:array,workspaces?:list<array>,order?:list<string>}
     */
    public static function plan(string $workspaceId, ?array $sessions = null): array {
        $sessions = $sessions ?? (array)(ConfigService::getWorkspaces()['sessions'] ?? []);
        $by = [];
        foreach ($sessions as $s) if (is_array($s) && isset($s['id'])) $by[(string)$s['id']] = $s;
        if (!isset($by[$workspaceId])) return ['ok' => false, 'error' => 'unknown_workspace'];
        $parent = $by[$workspaceId];
        if (trim((string)($parent['path'] ?? '')) === '') return ['ok' => false, 'error' => 'no_project_folder'];
        if ((string)($parent['move']['state'] ?? '') === 'moved') return ['ok' => false, 'error' => 'already_moved'];   // the record is kept after a move; it cannot move again
        if ((string)($parent['spawn']['parent'] ?? '') !== '') {
            return ['ok' => false, 'error' => 'is_a_sub_agent'];   // a sub-agent moves with its parent, never alone
        }
        $order = [];
        $walk = static function (string $id) use (&$walk, &$order, $by): void {
            foreach ($by as $cid => $c) {
                if ((string)($c['spawn']['parent'] ?? '') === $id && !in_array($cid, $order, true)) { $walk((string)$cid); }
            }
            $order[] = $id;
        };
        $walk($workspaceId);
        $ws = [];
        foreach ($order as $id) $ws[] = $by[$id];
        return ['ok' => true, 'parent' => $parent, 'workspaces' => $ws, 'order' => $order];
    }

    /** Worktrees of the git folder that live outside it (refused in the pre-check). @return list<string> */
    public static function outsideWorktrees(string $folder): array {
        $out = [];
        foreach (glob(rtrim($folder, '/') . '/.git/worktrees/*/gitdir') ?: [] as $f) {
            $p = trim((string)@file_get_contents($f));
            if ($p === '') continue;
            $wt = dirname($p);
            if ($wt !== rtrim($folder, '/') && strpos($wt . '/', rtrim($folder, '/') . '/') !== 0) $out[] = $wt;
        }
        return $out;
    }

    /**
     * Walk the folder. $hash false gives sizes only (the quick estimate for the pre-check). Symlinks are
     * recorded, never followed. Entries are sorted by path.
     *
     * @return array{entries:list<array<string,mixed>>,files_bytes:int,count:int,hash:string}
     */
    public static function buildManifest(string $root, bool $hash = true): array {
        $root = rtrim($root, '/');
        $entries = []; $bytes = 0;
        if (is_dir($root)) {
            $it = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::SELF_FIRST
            );
            foreach ($it as $info) {
                /** @var \SplFileInfo $info */
                $rel = substr($info->getPathname(), strlen($root) + 1);
                if ($info->isLink()) { $entries[] = ['p' => $rel, 't' => 'l', 's' => 0, 'h' => '', 'm' => 0, 'l' => (string)@readlink($info->getPathname())]; continue; }
                $perm = ((int)@fileperms($info->getPathname())) & 07777;
                if ($info->isDir()) { $entries[] = ['p' => $rel, 't' => 'd', 's' => 0, 'h' => '', 'm' => $perm, 'l' => '']; continue; }
                if (!$info->isFile()) continue;   // sockets and pipes do not move
                $size = (int)$info->getSize();
                $bytes += $size;
                $entries[] = ['p' => $rel, 't' => 'f', 's' => $size, 'h' => $hash ? (string)hash_file('sha256', $info->getPathname()) : '', 'm' => $perm, 'l' => ''];
            }
        }
        usort($entries, static fn($a, $b) => strcmp($a['p'], $b['p']));
        return ['entries' => $entries, 'files_bytes' => $bytes, 'count' => count($entries), 'hash' => $hash ? self::manifestHash($entries) : ''];
    }

    public static function manifestHash(array $entries): string {
        return hash('sha256', (string)json_encode($entries, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }

    /** True when an actor is an agent tool call. */
    private static function agentActor(): bool {
        try { return (string)(EventActor::current()['type'] ?? '') === 'agent'; } catch (\Throwable $e) { return false; }
    }

    /**
     * Start a move (source side) and run phases 1 to 4. A person starts it (the dialog, a later slice); an
     * agent actor is refused. There is no agent tool for it.
     *
     * @param array<string,mixed> $opts target_folder (required), sessions, config, workspaces_stopped, carry_secrets,
     *        allow_without_history (go on although some workspaces cannot carry their chat history; default false)
     * @return array<string,mixed> {status:'ok'|'error', move_id?, state?, error?, message?}
     */
    public static function startMove(string $peerId, string $workspaceId, array $opts = []): array {
        $p = self::prepareMove($peerId, $workspaceId, $opts);
        if ($p['status'] !== 'ok') return $p;
        $state = self::runSource($p['state'], $p['plan'], $opts);
        return ['status' => in_array($state['status'], ['failed', 'aborted'], true) ? 'error' : 'ok', 'move_id' => $state['move_id'], 'state' => self::publicState($state), 'error' => (string)$state['error']];
    }

    /**
     * The checks and the state file of a move, without running it. startMove() runs it inline; launchMove() hands it to a
     * detached worker (slice 4, the AJAX action move_start).
     *
     * @return array<string,mixed> {status:'ok', state, plan} or {status:'error', error, message}
     */
    public static function prepareMove(string $peerId, string $workspaceId, array $opts = []): array {
        if (self::agentActor()) return ['status' => 'error', 'error' => 'agent_cannot_start_move', 'message' => 'Only a person starts a move. An agent can only propose one.'];
        if (!self::enabled()) return ['status' => 'error', 'error' => 'move_disabled', 'message' => 'Moving workspaces to another server is off. Turn it on in Settings, Move workspaces.'];
        $peer = RelayPeerStore::find($peerId);
        if ($peer === null || $peer['state'] !== 'linked') return ['status' => 'error', 'error' => 'unknown_peer', 'message' => 'The target box is not linked.'];
        $folder = rtrim((string)($opts['target_folder'] ?? ''), '/');
        if ($folder === '' || $folder[0] !== '/' || strpos($folder, '..') !== false) return ['status' => 'error', 'error' => 'bad_target_folder', 'message' => 'Choose a full folder path on the target.'];
        $plan = self::plan($workspaceId, $opts['sessions'] ?? null);
        if (!$plan['ok']) return ['status' => 'error', 'error' => $plan['error'], 'message' => 'This workspace cannot move: ' . $plan['error'] . '.'];
        if (self::activeMoveFor($workspaceId) !== null) return ['status' => 'error', 'error' => 'move_in_progress', 'message' => 'This workspace is already moving.'];
        $state = self::newState('source', self::newMoveId(), $peerId, [
            'workspace_id' => $workspaceId, 'workspace_ids' => $plan['order'], 'target_folder' => $folder,
            'workspace_name' => (string)($plan['parent']['name'] ?? ''), 'peer_name' => RelayPeerStore::displayName($peer),
            'workspace_names' => array_column(array_map(static fn($w) => ['i' => (string)$w['id'], 'n' => (string)($w['name'] ?? '')], $plan['workspaces']), 'n', 'i'),
            'workspace_agents' => array_column(array_map(static fn($w) => ['i' => (string)$w['id'], 'a' => (string)($w['agentId'] ?? '')], $plan['workspaces']), 'a', 'i'),
            'source_folder' => (string)$plan['parent']['path'],
            'source_box' => RelayPeerStore::boxId(), 'target_box' => $peer['box_id'],
            'carry_secrets' => ($opts['carry_secrets'] ?? true) !== false,
            'allow_without_history' => !empty($opts['allow_without_history']),
            'workspaces_stopped' => !empty($opts['workspaces_stopped']),
            'keep_days' => WorkspaceMoveRetire::keepDays($opts['keep_days'] ?? null, $opts['config'] ?? null),
        ]);
        if (!self::writeState($state)) return ['status' => 'error', 'error' => 'state_not_writable', 'message' => 'The move state could not be saved.'];
        return ['status' => 'ok', 'state' => $state, 'plan' => $plan];
    }

    /** Test seam: callable(string $script, list<string> $args, string $log): int, replaces the detached worker launch. */
    public static $workerLauncher = null;

    /**
     * Slice 4, the action move_start: check, save the state, start the detached worker `scripts/move-worker.php run <id>` and
     * answer at once. The worker runs phases 1 to 5 and starts phase 6; the confirm and the retire come later.
     *
     * @return array<string,mixed>
     */
    public static function launchMove(string $peerId, string $workspaceId, array $opts = []): array {
        $p = self::prepareMove($peerId, $workspaceId, $opts);
        if ($p['status'] !== 'ok') return $p;
        $id = (string)$p['state']['move_id'];
        if (!self::launchWorker('run', $id)) {
            $s = self::end($p['state'], 'failed', 'worker_not_started');
            return ['status' => 'error', 'error' => 'worker_not_started', 'message' => 'The move could not start in the background.', 'move_id' => $id, 'move' => WorkspaceMoveProgress::view($s)];
        }
        return ['status' => 'ok', 'move_id' => $id, 'move' => WorkspaceMoveProgress::view($p['state'])];
    }

    /** Start `scripts/move-worker.php <mode> <move_id>` detached. A test replaces it with $workerLauncher. */
    public static function launchWorker(string $mode, string $moveId): bool {
        $script = dirname(__DIR__, 2) . '/scripts/move-worker.php';
        $log = self::stateDir() . '/' . $moveId . '.worker.log';
        if (self::$workerLauncher !== null) return (bool)(self::$workerLauncher)($script, [$mode, $moveId], $log);
        return UtilityService::launchPhpWorker($script, [$mode, $moveId], $log) > 0;
    }

    /** The worker: run phases 1 to 5 of a prepared move. @return array<string,mixed> the final state */
    public static function runMove(string $moveId): array {
        $state = self::readState($moveId);
        if ($state === null || ($state['role'] ?? '') !== 'source' || ($state['phase'] ?? '') !== '') return ['status' => 'error', 'error' => 'unknown_move'];
        $plan = self::plan((string)$state['workspace_id']);
        if (!$plan['ok']) return self::end($state, 'failed', (string)$plan['error']);
        return self::runSource($state, $plan, ['allow_without_history' => !empty($state['allow_without_history'])]);
    }

    /** The newest running move of a workspace (source role), or null. @return array<string,mixed>|null */
    public static function activeMoveFor(string $workspaceId): ?array {
        foreach (self::listStates() as $s) {
            if (($s['role'] ?? '') !== 'source' || in_array((string)($s['status'] ?? ''), self::TERMINAL, true)) continue;
            if (in_array($workspaceId, (array)($s['workspace_ids'] ?? []), true)) return $s;
        }
        return null;
    }

    /** Every state file of this server, newest first. @return list<array<string,mixed>> */
    public static function listStates(): array {
        $out = [];
        foreach (glob(self::stateDir() . '/mv_*.json') ?: [] as $f) {
            $s = json_decode((string)@file_get_contents($f), true);
            if (is_array($s) && isset($s['move_id'])) $out[] = $s;
        }
        usort($out, static fn($a, $b) => ((int)($b['created_at'] ?? 0) <=> (int)($a['created_at'] ?? 0)) ?: strcmp((string)$b['move_id'], (string)$a['move_id']));
        return $out;
    }

    /** The quiesce hook of a move: a test seam, the no-op when the caller stopped the workspaces, else the real hook. */
    public static function hookFor(array $state): WorkspaceMoveQuiesceHook {
        if (self::$quiesce !== null) return self::$quiesce;
        return !empty($state['workspaces_stopped']) ? new WorkspaceMoveNoQuiesce() : new WorkspaceMoveQuiesce();
    }

    /**
     * Slice 4, the action move_precheck: phase 1 as a dry run. Nothing changes on either server. The answer is
     * {status:'ok', precheck:{ok, ...}}; a refusal is precheck.ok false with `error` and `message`.
     *
     * @param array<string,mixed> $opts target_folder, sessions, config (test seams as for startMove)
     * @return array<string,mixed>
     */
    public static function precheck(string $peerId, string $workspaceId, array $opts = []): array {
        if (self::agentActor()) return ['status' => 'error', 'error' => 'agent_cannot_start_move', 'message' => 'Only a person starts a move. An agent can only propose one.'];
        $no = static fn(string $code, string $msg): array => ['status' => 'ok', 'precheck' => ['ok' => false, 'error' => $code, 'message' => $msg]];
        if (!self::enabled()) return $no('move_disabled', 'Moving workspaces to another server is off. Turn it on in Settings, Move workspaces.');
        $peer = RelayPeerStore::find($peerId);
        if ($peer === null || $peer['state'] !== 'linked') return $no('unknown_peer', 'The target box is not linked.');
        $folder = rtrim((string)($opts['target_folder'] ?? ''), '/');
        if ($folder === '' || $folder[0] !== '/' || strpos($folder, '..') !== false) return $no('bad_target_folder', 'Choose a full folder path on the target.');
        $plan = self::plan($workspaceId, $opts['sessions'] ?? null);
        if (!$plan['ok']) return $no((string)$plan['error'], 'This workspace cannot move: ' . $plan['error'] . '.');
        $config = $opts['config'] ?? (function_exists('getAICliConfig') ? getAICliConfig() : []);
        $config = is_array($config) ? $config : [];
        $readRoot = PoolPathService::launchDirectory((string)$plan['parent']['path'], $config);
        if (strpos($readRoot, '/mnt/user/') === 0 || $readRoot === '/mnt/user') return $no('source_only_on_user_share', 'The project folder is only reachable through /mnt/user. The copy does not read through it.');
        $outside = self::outsideWorktrees($readRoot);
        if ($outside !== []) return $no('worktree_outside_project:' . $outside[0], 'A git worktree lives outside the project folder: ' . $outside[0]);
        $est = self::buildManifest($readRoot, false);
        $agents = [];
        foreach ($plan['workspaces'] as $w) $agents[(string)($w['agentId'] ?? '')] = true;
        $carryOn = WorkspaceMoveHistory::carryHistory($config);
        $hEntries = $carryOn ? WorkspaceMoveHistory::precheckEntries($plan['workspaces']) : [];
        $req = ['move_id' => self::newMoveId(), 'source_box' => RelayPeerStore::boxId(), 'target_folder' => $folder,
            'files_bytes' => $est['files_bytes'], 'agents' => array_keys($agents), 'protocol' => self::PROTOCOL];
        if ($hEntries !== []) $req['history'] = $hEntries;
        $r = RelayPeerService::call($peer, 'move/precheck', $req, 30);
        $code = (string)($r['data']['error'] ?? $r['error'] ?? '');
        if (!$r['ok'] || empty($r['data']['ok'])) return $no('precheck:' . ($code !== '' ? $code : 'refused'), 'The target refused the move (' . ($code !== '' ? $code : 'no answer') . ').');
        $answer = (array)($r['data']['history'] ?? []);
        $ev = WorkspaceMoveHistory::evaluate($plan['workspaces'], $hEntries, $answer);
        $list = [];
        foreach ($plan['workspaces'] as $w) {
            $wid = (string)($w['id'] ?? '');
            $e = $hEntries[$wid] ?? null;
            $a = is_array($answer[$wid] ?? null) ? $answer[$wid] : null;
            $list[] = [
                'id' => $wid, 'name' => (string)($w['name'] ?? ''), 'agent_id' => (string)($w['agentId'] ?? ''),
                'parent_id' => (string)($w['spawn']['parent'] ?? ''), 'has_conversation' => $e !== null,
                'history' => $e === null ? ['state' => 'no_conversation', 'reason' => '', 'source_version' => null, 'target_version' => null]
                    : ['state' => (string)($a['state'] ?? 'not_carried'), 'reason' => (string)($a['reason'] ?? ''),
                       'source_version' => $e['source_version'] ?? null, 'target_version' => $a['target_version'] ?? null],
            ];
        }
        return ['status' => 'ok', 'precheck' => [
            'ok' => true, 'workspaces' => $list, 'files_bytes' => (int)$est['files_bytes'],
            'target' => ['plugin_version' => (string)($r['data']['plugin_version'] ?? ''), 'free_bytes' => $r['data']['free_bytes'] ?? null, 'agents' => (array)($r['data']['agents'] ?? [])],
            'blocked' => $ev['blocked'], 'carry_history' => $carryOn, 'keep_days' => WorkspaceMoveRetire::keepDays(null, $config),
        ]];
    }

    /** The state without anything private (it holds none, but the view is explicit). */
    public static function publicState(array $s): array {
        return array_intersect_key($s, array_flip(['move_id', 'role', 'peer_id', 'phase', 'status', 'error', 'workspace_id', 'workspace_ids', 'target_folder', 'transfer', 'install', 'history_carry', 'created_at', 'updated_at']));
    }

    /** Fail a source move: restart what was stopped, tell the target, mark the state. */
    private static function failSource(array $state, array $peer, string $error, bool $quiesced): array {
        if ($quiesced) {
            $hook = self::hookFor($state);
            try { $hook->restart((array)($state['stopped'] ?? [])); } catch (\Throwable $e) { /* best effort */ }
        }
        if (!empty($state['target_begun'])) RelayPeerService::call($peer, 'move/abort', ['move_id' => $state['move_id'], 'reason' => $error], 15);
        self::removePackage((string)$state['move_id']);
        return self::end($state, 'failed', $error);
    }

    private static function packageDir(string $id): string { return self::stateDir() . '/' . $id . '.pkg'; }

    private static function removePackage(string $id): void {
        $d = self::packageDir($id);
        foreach (glob($d . '/*') ?: [] as $f) if (is_file($f)) @unlink($f);
        @rmdir($d);
    }

    /** Phases 1 to 4 on the source. @return array<string,mixed> the final state */
    private static function runSource(array $state, array $plan, array $opts): array {
        $peer = RelayPeerStore::find((string)$state['peer_id']);
        if ($peer === null) return self::end($state, 'failed', 'unknown_peer');
        $id = (string)$state['move_id'];
        $config = $opts['config'] ?? (function_exists('getAICliConfig') ? getAICliConfig() : []);
        $readRoot = PoolPathService::launchDirectory((string)$state['source_folder'], is_array($config) ? $config : []);
        if (strpos($readRoot, '/mnt/user/') === 0 || $readRoot === '/mnt/user') {
            // Not cache-only: the only name is the FUSE path. The copy refuses it (R10) instead of reading through shfs.
            return self::end($state, 'failed', 'source_only_on_user_share');
        }

        // ---- 1 pre-check ----
        $state = self::transition($state, 'precheck') ?? $state;
        $outside = self::outsideWorktrees($readRoot);
        if ($outside !== []) return self::end($state, 'failed', 'worktree_outside_project:' . $outside[0]);
        $est = self::buildManifest($readRoot, false);
        $agents = [];
        foreach ($plan['workspaces'] as $w) $agents[(string)($w['agentId'] ?? '')] = true;
        // Chat history (slices 2+3 joined): one pre-check line for each workspace that has a conversation.
        $carryOn = WorkspaceMoveHistory::carryHistory(is_array($config) ? $config : []);
        $hEntries = $carryOn ? WorkspaceMoveHistory::precheckEntries($plan['workspaces']) : [];
        $req = [
            'move_id' => $id, 'source_box' => $state['source_box'], 'target_folder' => $state['target_folder'],
            'files_bytes' => $est['files_bytes'], 'agents' => array_keys($agents), 'protocol' => self::PROTOCOL,
        ];
        if ($hEntries !== []) $req['history'] = $hEntries;
        $r = RelayPeerService::call($peer, 'move/precheck', $req, 30);
        if (!$r['ok'] || empty($r['data']['ok'])) return self::end($state, 'failed', 'precheck:' . ($r['data']['error'] ?? $r['error'] ?: 'refused'));
        $ev = WorkspaceMoveHistory::evaluate($plan['workspaces'], $hEntries, (array)($r['data']['history'] ?? []));
        $allow = !empty($opts['allow_without_history']);
        $state['history_carry'] = ['enabled' => $carryOn, 'carry' => $ev['carry'], 'blocked' => $ev['blocked'], 'allowed_without' => $allow, 'extracted' => [], 'extract_failed' => []];
        if ($ev['blocked'] !== [] && !$allow) {
            // The move stops and says which workspaces cannot carry. The dialog of a later slice asks the person to tick.
            self::writeState($state);
            return self::end($state, 'failed', 'history_cannot_carry:' . implode(',', array_column($ev['blocked'], 'workspace_id')));
        }

        // ---- 2 quiesce ----
        $state = self::transition($state, 'quiesce') ?? $state;
        $hook = self::hookFor($state);
        $q = $hook->quiesce($plan['order']);
        $state['stopped'] = $q['stopped'] ?? [];
        if (empty($q['ok'])) return self::failSource($state, $peer, 'quiesce:' . ($q['error'] ?? 'failed'), true);
        self::writeState($state);
        // The close writes the final conversation id into the record: read the records again (not when the caller gave them).
        if (!isset($opts['sessions'])) {
            $fresh = self::plan((string)$state['workspace_id']);
            if ($fresh['ok'] && $fresh['order'] === $plan['order']) $plan = $fresh;
        }

        // ---- 3 package ----
        $state = self::transition($state, 'package') ?? $state;
        $pkg = self::buildPackage($state, $plan, $readRoot, $peer, is_array($config) ? $config : []);
        if (!$pkg['ok']) return self::failSource($state, $peer, 'package:' . $pkg['error'], true);
        $state['history_carry']['extracted'] = $pkg['history_extracted'];
        $state['history_carry']['extract_failed'] = $pkg['history_failed'];
        $state['manifest_hash'] = $pkg['manifest_hash'];
        $state['files_bytes'] = $pkg['files_bytes'];
        $state['file_count'] = $pkg['file_count'];
        $state['path_map'] = $pkg['path_map'];
        self::writeState($state);

        // ---- 4 transfer ----
        $state = self::transition($state, 'transfer') ?? $state;
        $b = RelayPeerService::call($peer, 'move/begin', $pkg['begin'], 30);
        if (!$b['ok'] || empty($b['data']['ok'])) return self::failSource($state, $peer, 'begin:' . ($b['data']['error'] ?? $b['error'] ?: 'refused'), true);
        $state['target_begun'] = true;
        $state['transfer'] = ['next_index' => (int)($b['data']['next_index'] ?? 0), 'started_at' => self::now(), 'sent_bytes' => 0];
        self::writeState($state);
        $sent = self::sendStream($state, $peer, $pkg['tar_command'], $pkg['dir']);
        if (!$sent['ok']) return self::failSource($state, $peer, 'transfer:' . $sent['error'], true);
        $c = RelayPeerService::call($peer, 'move/commit', ['move_id' => $id, 'chunks' => $sent['chunks'], 'stream_bytes' => $sent['bytes'], 'stream_sha256' => $sent['sha256']], 120);
        if (!$c['ok'] || empty($c['data']['ok'])) return self::failSource($state, $peer, 'commit:' . ($c['data']['error'] ?? $c['error'] ?: 'refused'), true);
        $state['transfer'] = ['chunks' => $sent['chunks'], 'bytes' => $sent['bytes'], 'sha256' => $sent['sha256']] + (array)$state['transfer'];
        self::removePackage($id);
        $state = self::transition($state, 'transfer', 'transferred') ?? $state;
        if (isset($opts['install']) && $opts['install'] === false) return $state;   // test seam: stop after phase 4

        // ---- 5 install (target) ----
        // The install runs inside this call. A large folder keeps the target listener busy; a later slice may move it to a job.
        $state = self::transition($state, 'install') ?? $state;
        $i = RelayPeerService::call($peer, 'move/install', ['move_id' => $id, 'source_box' => $state['source_box']], self::INSTALL_TIMEOUT);
        if (!$i['ok'] || empty($i['data']['ok'])) return self::failSource($state, $peer, 'install:' . ($i['data']['error'] ?? $i['error'] ?: 'refused'), true);
        // Names only: a conflict never carries a value.
        $conf = [];
        foreach ((array)($i['data']['secret_conflicts'] ?? []) as $c) $conf[] = ['workspace_id' => (string)($c['workspace_id'] ?? ''), 'name' => (string)($c['name'] ?? '')];
        // The target holds the install; the source stays the owner until the confirm.
        $state = self::transition($state, 'install', 'installed', ['install' => [
            'ids' => (array)($i['data']['ids'] ?? []), 'secret_conflicts' => $conf, 'warnings' => array_map('strval', (array)($i['data']['warnings'] ?? [])),
        ]]) ?? $state;
        if (isset($opts['confirm']) && $opts['confirm'] === false) return $state;   // test seam: stop after phase 5

        // ---- 6 start (target) and wait for the confirm ----
        // The target starts each workspace with its conversation, checks it, and sends move/confirm. The source does not
        // block: the state says "waiting" with a deadline, and WorkspaceMoveRecovery::tick() decides after CONFIRM_WAIT.
        $state = self::transition($state, 'start', 'waiting', ['confirm_deadline' => self::now() + self::CONFIRM_WAIT]) ?? $state;
        $st = RelayPeerService::call($peer, 'move/start', ['move_id' => $id, 'source_box' => $state['source_box']], self::START_TIMEOUT);
        // #1595: no signed answer means "not known", not "refused": the target may run its copy already, and a restart here would run both. The
        // same call twice is safe (the target answers "repeat"). Without any answer the state stays "waiting": the confirm of the target ends
        // the move, or WorkspaceMoveRecovery::tick() asks the target at the deadline.
        for ($try = 1; $try <= self::START_RETRIES && self::answerIsUnknown($st); $try++) {
            if (self::$sleep !== null) (self::$sleep)(self::START_RETRY_WAIT); else sleep(self::START_RETRY_WAIT);
            $st = RelayPeerService::call($peer, 'move/start', ['move_id' => $id, 'source_box' => $state['source_box']], self::START_TIMEOUT);
        }
        if (self::answerIsUnknown($st)) {
            // The confirm can have arrived in the meantime: the saved state is the truth.
            return self::readState($id) ?? $state;
        }
        if (!$st['ok'] || empty($st['data']['ok'])) return WorkspaceMoveRecovery::failAfterInstall(self::readState($id) ?? $state, 'start:' . ($st['data']['error'] ?? $st['error'] ?: 'refused'));
        return $state;
    }

    /** @param array<string,mixed> $r an answer of RelayPeerService::call(). True: nobody knows what the target did (no answer, or one that it did not sign). */
    private static function answerIsUnknown(array $r): bool {
        return empty($r['ok']) && (($r['error'] ?? '') === 'unreachable' || !empty($r['unsigned']));
    }

    /**
     * Build the package: manifest, records, path map, encrypted secrets, and the `begin` payload. The tar stream
     * (manifest.json first, then every file in manifest order) is made on the fly by sendStream().
     *
     * @return array<string,mixed>
     */
    private static function buildPackage(array $state, array $plan, string $readRoot, array $peer, array $config = []): array {
        $id = (string)$state['move_id'];
        $m = self::buildManifest($readRoot, true);
        $dir = self::packageDir($id);
        if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) return ['ok' => false, 'error' => 'package_dir_not_writable'];
        $list = '';
        foreach ($m['entries'] as $e) $list .= $e['p'] . "\0";
        $ok = AtomicWriteService::writeJson($dir . '/manifest.json', ['version' => 1, 'entries' => $m['entries']], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)
            && AtomicWriteService::write($dir . '/files.list', $list, 0600);
        if (!$ok) return ['ok' => false, 'error' => 'package_dir_not_writable'];

        // Path map: the project folder (both names). Each moved workspace is inside the project folder.
        $map = new WorkspaceMovePathMap();
        $map->addFolder((string)$state['source_folder'], (string)$state['target_folder']);
        $records = [];
        foreach ($plan['workspaces'] as $w) $records[] = $w;

        $secretsBlob = '';
        if (!empty($state['carry_secrets'])) {
            $secrets = [];
            foreach ($plan['workspaces'] as $w) {
                try {
                    $vals = SecretService::getWorkspaceSecrets((string)($w['path'] ?? ''), (string)($w['agentId'] ?? ''));
                } catch (\Throwable $e) { $vals = []; }
                if ($vals) $secrets[(string)$w['id']] = $vals;
            }
            if ($secrets !== []) {
                $secretsBlob = WorkspaceMoveCrypto::seal(RelayPeerStore::linkKey($peer['id']), $id, (string)$state['source_box'], (string)$state['target_box'], $m['hash'], $secrets);
                if ($secretsBlob === '') return ['ok' => false, 'error' => 'secrets_not_encrypted'];   // never send them in clear
            }
        }
        // Chat history parts: one folder for each carried workspace, in the package folder, never in the project folder.
        $hist = ['extracted' => [], 'failed' => []];
        $carryIds = array_map('strval', (array)($state['history_carry']['carry'] ?? []));
        if ($carryIds !== []) {
            WorkspaceMoveHistory::rmrf($dir . '/' . WorkspaceMoveHistory::DIR);
            $hist = WorkspaceMoveHistory::extractAll($dir, $plan['workspaces'], $carryIds, $config);
            if ($hist['failed'] !== [] && empty($state['history_carry']['allowed_without'])) {
                return ['ok' => false, 'error' => 'history_extract:' . $hist['failed'][0]['agent_id'] . ':' . $hist['failed'][0]['error']];
            }
        }
        $members = WorkspaceMoveHistory::memberList($dir);
        if ($members !== '' && !AtomicWriteService::write($dir . '/history.list', $members, 0600)) return ['ok' => false, 'error' => 'package_dir_not_writable'];
        $tar = ['tar', '--create', '--file=-', '--numeric-owner', '--no-recursion', '--null',
            '-C', $dir, 'manifest.json'];
        if ($members !== '') { $tar[] = '-T'; $tar[] = $dir . '/history.list'; }   // the parts come right after manifest.json
        array_push($tar, '-C', $readRoot, '-T', $dir . '/files.list');
        return [
            'history_extracted' => $hist['extracted'], 'history_failed' => $hist['failed'],
            'ok' => true, 'manifest_hash' => $m['hash'], 'files_bytes' => $m['files_bytes'], 'file_count' => $m['count'],
            'path_map' => $map->all(), 'dir' => $dir, 'tar_command' => $tar,
            'begin' => [
                'move_id' => $id, 'source_box' => $state['source_box'], 'target_folder' => $state['target_folder'],
                'manifest_hash' => $m['hash'], 'files_bytes' => $m['files_bytes'], 'file_count' => $m['count'],
                'records' => $records, 'path_map' => $map->all(), 'secrets_blob' => $secretsBlob,
                'history' => $hist['extracted'],
            ],
        ];
    }

    /**
     * Open the package stream, skipping $skipChunks chunks (those are read and hashed but not sent). Returns
     * [resource, process|null] or null.
     *
     * @return array{0:resource,1:resource|null}|null
     */
    private static function openStream(array $tar, int $skip): ?array {
        if (self::$streamOpener !== null) {
            $h = (self::$streamOpener)($skip);
            return is_resource($h) ? [$h, null] : null;
        }
        $cmd = implode(' ', array_map('escapeshellarg', $tar));
        $proc = @proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'a']], $pipes);
        return is_resource($proc) ? [$pipes[1], $proc] : null;
    }

    /**
     * Send the stream in 8 MiB chunks. The target answers the next index it needs; a gap or a mismatch reopens
     * the stream at that index (resume). A failed call is retried with a back-off; the transfer ends after 24
     * hours. Returns {ok, chunks, bytes, sha256} or {ok:false, error}.
     *
     * @return array<string,mixed>
     */
    private static function sendStream(array &$state, array $peer, array $tar, string $dir): array {
        $id = (string)$state['move_id'];
        $deadline = (int)$state['transfer']['started_at'] + self::TRANSFER_DEADLINE;
        $target = (int)$state['transfer']['next_index'];   // the next index the target needs
        $attempt = 0;
        for ($round = 0; $round < self::MAX_ATTEMPTS * 4; $round++) {
            $opened = self::openStream($tar, $target);
            if ($opened === null) return ['ok' => false, 'error' => 'stream_not_opened'];
            [$h, $proc] = $opened;
            $ctx = hash_init('sha256');
            $index = 0; $total = 0; $restart = false;
            while (!feof($h)) {
                $buf = self::readChunk($h, WorkspaceMoveStaging::CHUNK_BYTES);
                if ($buf === '') break;
                hash_update($ctx, $buf);
                $total += strlen($buf);
                if ($index >= $target) {
                    $sentAt = microtime(true);
                    $res = self::sendChunk($peer, $id, $index, $buf, $attempt, $deadline);
                    if (!$res['ok']) {
                        if (isset($res['restart_at'])) { $target = (int)$res['restart_at']; $restart = true; break; }
                        self::closeStream($h, $proc);
                        return ['ok' => false, 'error' => (string)$res['error']];
                    }
                    // Slice 5: the setting "Move bandwidth limit" caps the rate. 0 is no limit.
                    $pause = self::chunkPause(strlen($buf), microtime(true) - $sentAt, self::bandwidthMbps());
                    if ($pause > 0) { if (self::$sleep !== null) { (self::$sleep)((int)ceil($pause)); } else { usleep((int)($pause * 1000000)); } }
                    $target = $index + 1;
                    $state['transfer']['next_index'] = $target;
                    $state['transfer']['sent_bytes'] = $total;
                    self::writeState($state);
                }
                $index++;
            }
            self::closeStream($h, $proc);
            if ($restart) continue;
            if ($index < 1) return ['ok' => false, 'error' => 'empty_stream'];
            return ['ok' => true, 'chunks' => $index, 'bytes' => $total, 'sha256' => hash_final($ctx)];
        }
        return ['ok' => false, 'error' => 'transfer_restarts_exceeded'];
    }

    /** The setting move_bandwidth_mbps (MB per second, 0 = no limit). */
    public static function bandwidthMbps(): int {
        $config = self::$configForTests;
        if ($config === null) {
            try { $config = ConfigService::getConfig(); } catch (\Throwable $e) { $config = []; }
        }
        $n = (int)($config['move_bandwidth_mbps'] ?? 0);
        return $n > 0 ? min($n, 10000) : 0;
    }

    /**
     * How long to wait after one chunk so the average rate stays at or under $mbps (MB of 1048576 bytes per second).
     * $elapsed is the time the chunk already took. 0 means no wait.
     */
    public static function chunkPause(int $bytes, float $elapsed, int $mbps): float {
        if ($mbps <= 0 || $bytes <= 0) return 0.0;
        return max(0.0, $bytes / ($mbps * 1048576) - max(0.0, $elapsed));
    }

    /** Read exactly $len bytes unless the stream ends (a pipe returns short reads). */
    private static function readChunk($h, int $len): string {
        $buf = '';
        while (strlen($buf) < $len && !feof($h)) {
            $part = fread($h, $len - strlen($buf));
            if ($part === false || $part === '') break;
            $buf .= $part;
        }
        return $buf;
    }

    private static function closeStream($h, $proc): void {
        if (is_resource($h)) @fclose($h);
        if (is_resource($proc)) @proc_close($proc);
    }

    /**
     * One chunk with retries. Returns {ok:true}, {ok:false, restart_at:N} (the target needs another index), or
     * {ok:false, error}.
     */
    private static function sendChunk(array $peer, string $id, int $index, string $bytes, int &$attempt, int $deadline): array {
        $payload = ['move_id' => $id, 'index' => $index, 'sha256' => hash('sha256', $bytes), 'data' => base64_encode($bytes)];
        $tries = 0;
        while (true) {
            $r = RelayPeerService::call($peer, 'move/chunk', $payload, self::CHUNK_TIMEOUT);
            if ($r['ok'] && !empty($r['data']['ok'])) { $attempt = 0; return ['ok' => true]; }
            $err = (string)($r['data']['error'] ?? $r['error']);
            if (isset($r['data']['next_index']) && in_array($err, ['gap', 'chunk_conflict'], true)) return ['ok' => false, 'restart_at' => (int)$r['data']['next_index'], 'error' => $err];
            // A refusal that retrying cannot change.
            if (in_array($err, ['move_not_permitted', 'moves_disabled', 'unknown_move', 'no_space', 'over_declared_size', 'not_receiving', 'bad_chunk_size'], true)) return ['ok' => false, 'error' => $err];
            $tries++;
            if ($tries >= self::MAX_ATTEMPTS || self::now() >= $deadline) return ['ok' => false, 'error' => $tries >= self::MAX_ATTEMPTS ? ($err ?: 'unreachable') : 'transfer_deadline'];
            $wait = self::BACKOFF[min($tries - 1, count(self::BACKOFF) - 1)];
            if (self::$sleep !== null) (self::$sleep)($wait); else sleep($wait);
        }
    }

    /** Abort a move from the source side (a person, or the supervisor after a crash). */
    public static function abortSource(string $moveId, string $reason = 'aborted'): array {
        $state = self::readState($moveId);
        if ($state === null || ($state['role'] ?? '') !== 'source') return ['status' => 'error', 'error' => 'unknown_move'];
        $peer = RelayPeerStore::find((string)$state['peer_id']);
        if ($peer !== null) RelayPeerService::call($peer, 'move/abort', ['move_id' => $moveId, 'reason' => $reason], 15);
        $hook = self::hookFor($state);
        try { $hook->restart((array)($state['stopped'] ?? [])); } catch (\Throwable $e) { /* best effort */ }
        self::removePackage($moveId);
        $state = self::end($state, 'aborted', $reason);
        return ['status' => 'ok', 'state' => self::publicState($state)];
    }

    // =====================================================================
    // TARGET side: the signed /peer/v1/move/* calls
    // =====================================================================

    /** Verbs this class answers. confirm and rollback refuse in slice 1. */
    const PEER_VERBS = ['precheck', 'begin', 'chunk', 'status', 'commit', 'install', 'start', 'abort', 'confirm', 'rollback'];

    /**
     * Handle one signed call from a linked box. The caller (RelayPeerService::handle) has checked the signature,
     * the nonce and the rate. Returns [http status, payload].
     *
     * @param array<string,mixed> $row the peer row
     * @return array{0:int,1:array<string,mixed>}
     */
    public static function handlePeer(array $row, string $verb, array $req): array {
        if (!in_array($verb, self::PEER_VERBS, true)) return [404, ['error' => 'unknown_endpoint']];
        $id = (string)($req['move_id'] ?? '');
        if (!self::validId($id)) return [400, ['error' => 'bad_move_id']];
        $principal = RelayGrants::principal(RelayGrants::KIND_PEER, $row);
        $owns = ($state = self::readState($id)) !== null && ($state['role'] ?? '') === 'target' && ($state['peer_id'] ?? '') === $row['id'];
        // Slice 4: the confirm comes from the target to the SOURCE, so the source owns the move here. The target needs no
        // grant on the source for the move it received.
        $ownsSource = $state !== null && ($state['role'] ?? '') === 'source' && ($state['peer_id'] ?? '') === $row['id'];
        // The server switch is off: refuse every move call. Only the abort or rollback of a move that this peer started, and
        // the confirm of a move this server started, stay open, so each side can clean up.
        if (!self::enabled() && !(in_array($verb, ['abort', 'rollback'], true) && $owns) && !($verb === 'confirm' && $ownsSource)) {
            RelayPeerStore::audit($row['id'], 'move_refused', ['verb' => $verb, 'move_id' => $id, 'reason' => 'moves_disabled']);
            return [403, ['error' => 'moves_disabled']];
        }
        // status and abort of this peer's own move stay open when the grant is turned off: the target must be able to clean up.
        $always = (in_array($verb, ['status', 'abort', 'rollback'], true) && $owns) || ($verb === 'confirm' && $ownsSource);
        if (!$always && !RelayGrants::allows($principal, RelayGrants::MOVE_RECEIVE)) {
            RelayPeerStore::audit($row['id'], 'move_refused', ['verb' => $verb, 'move_id' => $id, 'reason' => 'no_move_receive_grant']);
            return [403, ['error' => 'move_not_permitted']];
        }

        try {
            switch ($verb) {
                case 'precheck': $out = self::targetPrecheck($row, $id, $req); break;
                case 'begin':    $out = self::targetBegin($row, $id, $req); break;
                case 'chunk':    $out = self::targetChunk($row, $id, $req, $state); break;
                case 'status':   $out = self::targetStatus($row, $id, $state); break;
                case 'commit':   $out = self::targetCommit($row, $id, $req, $state); break;
                case 'install':  $out = self::targetInstall($row, $id, $state); break;
                case 'start':    $out = WorkspaceMoveArrive::onStart($row, $id, $state); break;
                case 'confirm':  $out = WorkspaceMoveRetire::onConfirm($row, $id, $req, $state); break;
                case 'rollback': $out = WorkspaceMoveArrive::onRollback($row, $id, $state); break;
                default:         $out = self::targetAbort($row, $id, $state); break;
            }
        } catch (\Throwable $e) {
            $out = [500, ['error' => 'move_failed']];
        }
        if ($verb !== 'chunk') RelayPeerStore::audit($row['id'], 'move_' . $verb, ['move_id' => $id, 'http' => $out[0], 'error' => (string)($out[1]['error'] ?? '')]);
        return $out;
    }

    /** @return array{0:int,1:array<string,mixed>} */
    private static function targetPrecheck(array $row, string $id, array $req): array {
        if ((string)($req['source_box'] ?? '') !== $row['box_id']) return [400, ['error' => 'source_box_mismatch']];
        if ((int)($req['protocol'] ?? 0) !== self::PROTOCOL) return [409, ['error' => 'protocol_mismatch', 'protocol' => self::PROTOCOL]];
        $folder = rtrim((string)($req['target_folder'] ?? ''), '/');
        if ($folder === '' || $folder[0] !== '/' || strpos($folder, '..') !== false) return [400, ['error' => 'bad_target_folder']];
        $bytes = (int)($req['files_bytes'] ?? 0);
        $root = WorkspaceMoveStaging::rootFor($folder);
        if ($root === null) return [200, ['ok' => false, 'error' => 'no_staging_pool']];
        WorkspaceMoveStaging::sweep($root);
        // The folder must be free: not there, or there and empty.
        // Slice 2: the install refuses a folder that exists (never overwrite), so the pre-check does the same.
        if (file_exists($folder) || is_link($folder)) return [200, ['ok' => false, 'error' => 'folder_in_use']];
        $near = $folder;
        while ($near !== '/' && !is_dir($near)) $near = dirname($near);
        $free = @disk_free_space($near);
        $stageFree = @disk_free_space(is_dir($root) ? $root : dirname(dirname(dirname($root))));
        $need = $bytes + WorkspaceMoveStaging::FREE_MARGIN;
        // Staging and the final folder may share a pool: both copies exist at the install step.
        if (($free !== false && $free < $need) || ($stageFree !== false && $stageFree < $need)) return [200, ['ok' => false, 'error' => 'no_space', 'needed_bytes' => $need]];
        $agents = [];
        foreach (array_slice((array)($req['agents'] ?? []), 0, 40) as $a) {
            $a = (string)$a;
            if (!preg_match('/^[a-z0-9._-]{1,40}$/D', $a)) continue;
            $v = '';
            try { $v = (string)AgentRegistry::getInstalledVersion($a); } catch (\Throwable $e) { $v = ''; }
            $agents[] = ['agent_id' => $a, 'installed_version' => $v];
        }
        $history = is_array($req['history'] ?? null) ? WorkspaceMoveHistory::targetAnswer($req['history']) : [];
        return [200, ['ok' => true, 'plugin_version' => self::pluginVersion(), 'protocol' => self::PROTOCOL, 'free_bytes' => $free === false ? null : (int)$free, 'agents' => $agents, 'history' => $history]];
    }

    private static function pluginVersion(): string {
        try { return (string)ConfigService::getVersion(); } catch (\Throwable $e) { return ''; }
    }

    /** @return array{0:int,1:array<string,mixed>} */
    private static function targetBegin(array $row, string $id, array $req): array {
        if ((string)($req['source_box'] ?? '') !== $row['box_id']) return [400, ['error' => 'source_box_mismatch']];
        $folder = rtrim((string)($req['target_folder'] ?? ''), '/');
        if ($folder === '' || $folder[0] !== '/' || strpos($folder, '..') !== false) return [400, ['error' => 'bad_target_folder']];
        $mh = (string)($req['manifest_hash'] ?? '');
        if (!preg_match('/^[a-f0-9]{64}$/D', $mh)) return [400, ['error' => 'bad_manifest_hash']];
        $root = WorkspaceMoveStaging::rootFor($folder);
        if ($root === null) return [409, ['error' => 'no_staging_pool']];
        WorkspaceMoveStaging::sweep($root);
        $b = WorkspaceMoveStaging::begin($root, $id, ['peer_id' => $row['id'], 'manifest_hash' => $mh, 'files_bytes' => (int)($req['files_bytes'] ?? -1)]);
        if (!$b['ok']) return [($b['error'] === 'no_space') ? 507 : 409, $b];
        // The records, the path map and the decrypted secrets stay in the staging structure. Nothing goes to the vault yet.
        $dir = (string)$b['dir'];
        $map = is_array($req['path_map'] ?? null) ? $req['path_map'] : [];
        $okw = AtomicWriteService::writeJson($dir . '/records.json', ['records' => (array)($req['records'] ?? [])])
            && AtomicWriteService::writeJson($dir . '/path_map.json', $map);
        // The workspaces whose history part is in the stream (the install unpacks them to the staging folder).
        $hist = [];
        foreach (array_slice((array)($req['history'] ?? []), 0, 100) as $h) {
            $oid = is_array($h) ? (string)($h['old_id'] ?? '') : '';
            $aid = is_array($h) ? (string)($h['agent_id'] ?? '') : '';
            if (WorkspaceMoveHistory::validWorkspaceId($oid) && preg_match('/^[a-z0-9._-]{1,40}$/D', $aid) === 1) $hist[] = ['old_id' => $oid, 'agent_id' => $aid];
        }
        if ($okw && $hist !== []) $okw = AtomicWriteService::writeJson($dir . '/history.json', ['parts' => $hist]);
        $blob = (string)($req['secrets_blob'] ?? '');
        if ($okw && $blob !== '') {
            $secrets = WorkspaceMoveCrypto::open(RelayPeerStore::linkKey($row['id']), $id, $row['box_id'], RelayPeerStore::boxId(), $mh, $blob);
            if ($secrets === null) { WorkspaceMoveStaging::remove($root, $id); return [422, ['error' => 'secrets_not_decrypted']]; }
            $okw = AtomicWriteService::writeJson($dir . '/secrets.json', $secrets) ;
            @chmod($dir . '/secrets.json', 0600);
        }
        if (!$okw) { WorkspaceMoveStaging::remove($root, $id); return [507, ['error' => 'staging_not_writable']]; }
        $state = self::readState($id) ?? self::newState('target', $id, $row['id'], [
            'source_box' => $row['box_id'], 'target_folder' => $folder, 'staging_root' => $root, 'manifest_hash' => $mh,
            'files_bytes' => (int)$req['files_bytes'], 'file_count' => (int)($req['file_count'] ?? 0),
        ]);
        // The target does not run the quiesce and package phases: it steps through them to reach `transfer`.
        foreach (['precheck', 'quiesce', 'package', 'transfer'] as $ph) $state = self::transition($state, $ph) ?? $state;
        return [200, ['ok' => true, 'next_index' => (int)$b['next_index'], 'chunk_bytes' => WorkspaceMoveStaging::CHUNK_BYTES]];
    }

    /** @param array<string,mixed>|null $state */
    private static function targetRoot(?array $state): ?string {
        $r = (string)($state['staging_root'] ?? '');
        return $r !== '' && !WorkspaceMoveStaging::forbidden($r) ? $r : null;
    }

    /** @return array{0:int,1:array<string,mixed>} */
    private static function targetChunk(array $row, string $id, array $req, ?array $state): array {
        $root = self::targetRoot($state);
        if ($root === null || ($state['peer_id'] ?? '') !== $row['id']) return [404, ['error' => 'unknown_move']];
        $bytes = base64_decode((string)($req['data'] ?? ''), true);
        if ($bytes === false) return [400, ['error' => 'bad_chunk_encoding']];
        $r = WorkspaceMoveStaging::putChunk($root, $id, (int)($req['index'] ?? -1), (string)($req['sha256'] ?? ''), $bytes);
        if ($r['ok']) return [200, $r];
        $http = ['checksum_mismatch' => 422, 'gap' => 409, 'chunk_conflict' => 409, 'no_space' => 507, 'over_declared_size' => 413, 'bad_chunk_size' => 413, 'unknown_move' => 404];
        return [$http[$r['error']] ?? 400, $r];
    }

    /** @return array{0:int,1:array<string,mixed>} */
    private static function targetStatus(array $row, string $id, ?array $state): array {
        $root = self::targetRoot($state);
        if ($root === null || ($state['peer_id'] ?? '') !== $row['id']) return [404, ['error' => 'unknown_move']];
        // Slice 4: after the install the staging copy is gone. The source asks here when the confirm is late.
        if (is_array($state['install'] ?? null)) return [200, ['ok' => true, 'phase' => (string)$state['phase'], 'move_status' => (string)$state['status']]];
        $s = WorkspaceMoveStaging::status($root, $id);
        return [200, $s + ['phase' => (string)$state['phase'], 'move_status' => (string)$state['status']]];
    }

    /** @return array{0:int,1:array<string,mixed>} */
    private static function targetCommit(array $row, string $id, array $req, ?array $state): array {
        $root = self::targetRoot($state);
        if ($root === null || ($state['peer_id'] ?? '') !== $row['id']) return [404, ['error' => 'unknown_move']];
        $r = WorkspaceMoveStaging::commit($root, $id, (int)($req['chunks'] ?? 0), (int)($req['stream_bytes'] ?? -1), (string)($req['stream_sha256'] ?? ''));
        if (!$r['ok']) return [409, $r];
        self::transition($state, 'transfer', 'transferred', ['chunks' => $r['chunks'], 'stream_bytes' => $r['stream_bytes']]);
        return [200, $r];
    }

    /**
     * Phase 5 on the target (WorkspaceMoveInstall). Idempotent: a repeat after `installed` answers the same names
     * and ids. A failure removes what was placed and the staging copy, ends the state as failed, and answers 409.
     *
     * @return array{0:int,1:array<string,mixed>}
     */
    private static function targetInstall(array $row, string $id, ?array $state): array {
        $root = self::targetRoot($state);
        if ($root === null || ($state['peer_id'] ?? '') !== $row['id']) return [404, ['error' => 'unknown_move']];
        if (($state['status'] ?? '') === 'installed' && is_array($state['install'] ?? null)) return [200, ['ok' => true, 'repeat' => true] + $state['install']];
        if (($state['phase'] ?? '') !== 'transfer' || ($state['status'] ?? '') !== 'transferred') return [409, ['ok' => false, 'error' => 'not_transferred']];
        $state = self::transition($state, 'install') ?? $state;
        $r = WorkspaceMoveInstall::run($root, $id, (string)$state['target_folder'], (string)$row['box_id']);
        if (empty($r['ok'])) {
            WorkspaceMoveStaging::remove($root, $id);
            self::end($state, 'failed', 'install:' . (string)($r['error'] ?? 'failed'));
            return [409, ['ok' => false, 'error' => (string)($r['error'] ?? 'install_failed')]];
        }
        $out = ['ids' => $r['ids'], 'arrived' => $r['arrived'], 'secret_conflicts' => $r['secret_conflicts'], 'warnings' => $r['warnings']];
        // The state keeps the ids and the conflict names (no value). The staged copy is not needed any more.
        self::transition($state, 'install', 'installed', ['install' => $out, 'install_folder' => $r['folder']]);
        WorkspaceMoveStaging::remove($root, $id);
        return [200, ['ok' => true] + $out];
    }

    /** @return array{0:int,1:array<string,mixed>} */
    private static function targetAbort(array $row, string $id, ?array $state): array {
        $root = self::targetRoot($state);
        if ($root === null || ($state['peer_id'] ?? '') !== $row['id']) return [200, ['ok' => true, 'unknown' => true]];
        WorkspaceMoveStaging::remove($root, $id);
        // Slice 4: after the install the target holds a running copy. It never runs next to a copy on the source:
        // stop it and archive it.
        if (is_array($state['install'] ?? null)) return WorkspaceMoveArrive::archiveCopy($state, 'aborted_by_source');
        self::end($state, 'aborted', 'aborted_by_source');
        return [200, ['ok' => true]];
    }
}
