<?php
/**
 * <module_context>
 * Description: Started detached by WorkspaceMoveService::launchWorker() (docs/specs/WORKSPACE_MOVE_BETWEEN_SERVERS.md, #982,
 *   slice 4). Usage: php move-worker.php <run|arrive|retire|rollback> <move_id>.
 *     run       source: phases 1 to 5, then asks the target to start (phase 6)
 *     arrive    target: start each workspace, verify its conversation, send move/confirm
 *     retire    source: archive the source copy, mark the records, set the Relay forward (phase 7)
 *     rollback  source: ask the target to archive its copy, restore the archive, start the workspaces
 * Dependencies: the Manager include (autoload), WorkspaceMoveService, WorkspaceMoveArrive, WorkspaceMoveRetire.
 * Constraints: Exit 0 when the step worked, 1 when it failed, 2 on a bad call. Background only, never a web request.
 * </module_context>
 */
$inc = getenv('AICLI_MANAGER_PHP') ?: dirname(__DIR__) . '/includes/AICliAgentsManager.php';
require_once $inc;

$mode = (string)($argv[1] ?? '');
$moveId = (string)($argv[2] ?? '');
if (!in_array($mode, ['run', 'arrive', 'retire', 'rollback'], true) || !\AICliAgents\Services\WorkspaceMoveService::validId($moveId)) {
    fwrite(STDERR, "usage: move-worker.php <run|arrive|retire|rollback> <move_id>\n");
    exit(2);
}
try {
    switch ($mode) {
        case 'run':
            $s = \AICliAgents\Services\WorkspaceMoveService::runMove($moveId);
            $ok = !in_array((string)($s['status'] ?? 'failed'), ['failed', 'aborted'], true) && ($s['status'] ?? '') !== 'error';
            break;
        case 'arrive':   $ok = !empty(\AICliAgents\Services\WorkspaceMoveArrive::run($moveId)['ok']); break;
        case 'retire':   $ok = !empty(\AICliAgents\Services\WorkspaceMoveRetire::retire($moveId)['ok']); break;
        default:         $ok = !empty(\AICliAgents\Services\WorkspaceMoveRetire::rollback($moveId)['ok']); break;
    }
} catch (\Throwable $e) {
    fwrite(STDERR, 'move worker failed: ' . get_class($e) . "\n");
    $ok = false;
}
exit($ok ? 0 : 1);
