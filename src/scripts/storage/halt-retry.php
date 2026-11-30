<?php
/**
 * <module_context>
 * Description: Started by the supervisor for the op `haltretry` (docs/specs/STORAGE_HALT_OVERLAY.md,
 *   #1131). Usage: php halt-retry.php <jobId>. Reads the job options file, checks every saved layer
 *   of one home or agent again and clears its corrupt_layers halt only when all layers pass. Writes a
 *   progress file and a result file that the Activity tray reads.
 * Dependencies: SupervisorHaltRetryService (through the manager include).
 * Constraints: Exit 0 when the halt is cleared (or was already gone), 1 when it remains or the call is
 *   bad. Never exit 2: the supervisor reads 2 as "deferred" and does not requeue the job. It runs only
 *   under the supervisor, never in a web request, so the 30 second web time limit does not apply to
 *   the hashing.
 * </module_context>
 */
$inc = getenv('AICLI_MANAGER_PHP') ?: dirname(__DIR__, 2) . '/includes/AICliAgentsManager.php';
require_once $inc;

$jobId = (string)($argv[1] ?? '');
if ($jobId === '' || preg_match('/^[A-Za-z0-9][A-Za-z0-9._\-]{0,127}$/D', $jobId) !== 1) {
    fwrite(STDERR, "usage: halt-retry.php <jobId>\n");
    // Write the reason where the tray reads it, so the row ends as failed with a plain sentence.
    exit(\AICliAgents\Services\SupervisorHaltRetryService::failJob($jobId, 'The layer check got no valid job id. The storage halt remains.'));
}
set_time_limit(0);
exit(\AICliAgents\Services\SupervisorHaltRetryService::runJob($jobId));
