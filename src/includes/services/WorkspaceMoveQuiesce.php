<?php
/**
 * <module_context>
 *     <name>WorkspaceMoveQuiesce</name>
 *     <description>The real WorkspaceMoveQuiesceHook (docs/specs/WORKSPACE_MOVE_BETWEEN_SERVERS.md, phase 2 and the
 *     restart of the failure branches). quiesce() closes each running workspace through the normal graceful close
 *     (SpawnService::closeProcess: the agent writes its conversation id), children first. restart() starts again exactly
 *     the workspaces that quiesce() stopped.</description>
 *     <dependencies>SpawnService, ProcessManager, AutoLaunchSuppression, ConfigService</dependencies>
 *     <constraints>A workspace that is not running is skipped and not listed as stopped. A failed close stops the
 *     quiesce: the caller restarts what was stopped. Seams: $closer, $starter, $running.</constraints>
 * </module_context>
 */

namespace AICliAgents\Services;

final class WorkspaceMoveQuiesce implements WorkspaceMoveQuiesceHook {
    /** Test seam: callable(string $id, string $agentId, string $path): array{status:string,message?:string}. */
    public static $closer = null;
    /** Test seam: callable(string $id): array (the answer of SpawnService::startWorkspace). */
    public static $starter = null;
    /** Test seam: callable(string $id): bool. */
    public static $running = null;

    public function quiesce(array $workspaceIds): array {
        $stopped = [];
        $by = [];
        foreach ((array)(ConfigService::getWorkspaces()['sessions'] ?? []) as $s) if (is_array($s) && isset($s['id'])) $by[(string)$s['id']] = $s;
        foreach ($workspaceIds as $id) {
            $id = (string)$id;
            if (!self::isRunning($id)) continue;
            $rec = $by[$id] ?? ['agentId' => '', 'path' => ''];
            AutoLaunchSuppression::suppress($id);   // nothing starts it again while it moves
            try {
                $r = self::$closer !== null
                    ? (self::$closer)($id, (string)($rec['agentId'] ?? ''), (string)($rec['path'] ?? ''))
                    : SpawnService::closeProcess($id, (string)($rec['agentId'] ?? ''), (string)($rec['path'] ?? ''));
            } catch (\Throwable $e) { $r = ['status' => 'error']; }
            if (($r['status'] ?? '') !== 'ok') return ['ok' => false, 'stopped' => $stopped, 'error' => 'close_failed:' . $id];
            $stopped[] = $id;
        }
        return ['ok' => true, 'stopped' => $stopped];
    }

    public function restart(array $stoppedIds): array {
        $started = [];
        foreach (array_reverse(array_values($stoppedIds)) as $id) {   // the parent first, then the children
            $id = (string)$id;
            try {
                $r = self::$starter !== null ? (self::$starter)($id) : SpawnService::startWorkspace($id);
            } catch (\Throwable $e) { $r = ['error' => 'exception']; }
            if (empty($r['error'])) $started[] = $id;
        }
        return ['ok' => count($started) === count($stoppedIds), 'started' => $started];
    }

    private static function isRunning(string $id): bool {
        return self::$running !== null ? (bool)(self::$running)($id) : ProcessManager::isRunning($id);
    }
}
