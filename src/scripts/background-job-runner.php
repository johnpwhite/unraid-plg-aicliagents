<?php

$_SERVER['DOCUMENT_ROOT'] = '/usr/local/emhttp';
// #1092: src/scripts -> src/includes (dirname(__DIR__, 2) pointed at the plugin root, so every job failed at start).
require_once dirname(__DIR__) . '/includes/AICliAgentsManager.php';

$jobId = (string)($argv[1] ?? '');
if (preg_match('/^bj_[0-9]{8}_[a-f0-9]{16}$/D', $jobId) !== 1) exit(2);
exit(\AICliAgents\Services\BackgroundJobService::runWorker($jobId));
