<?php
/**
 * Does one task of WhenStoppedQueue (docs/specs/WORK_WHEN_STOPPED.md, #1600), apart from the page and the supervisor.
 * Usage: php when-stopped-worker.php <task id>
 *        php when-stopped-worker.php restart <agent id>   (a person approved it: close its workspaces, do the tasks, open them again)
 */

declare(strict_types=1);

$restart = ($argv[1] ?? '') === 'restart';
if (PHP_SAPI !== 'cli' || preg_match($restart ? '/^[A-Za-z0-9][A-Za-z0-9_.-]{0,63}$/D' : '/^w[a-f0-9]{12}$/D', (string)($argv[$restart ? 2 : 1] ?? '')) !== 1) exit(2);
require_once dirname(__DIR__) . '/includes/AICliAgentsManager.php';

\AICliAgents\Services\EventActor::$override = ['type' => 'system'];
if ($restart) {
    \AICliAgents\Services\WhenStoppedQueue::restartFor($argv[2]);
    exit(0);
}
$result = \AICliAgents\Services\WhenStoppedQueue::runTask($argv[1]);
exit($result === 'failed' ? 1 : 0);
