<?php

$_SERVER['DOCUMENT_ROOT'] = '/usr/local/emhttp';
require_once dirname(__DIR__, 2) . '/includes/AICliAgentsManager.php';

try {
    // CI jobs start here, in the supervisor's host context. Helpers only queue them.
    \AICliAgents\Services\BackgroundJobService::supervisorTick();
} catch (\Throwable $e) {
    \AICliAgents\Services\LogService::log('background job supervisor tick failed: ' . $e->getMessage(), \AICliAgents\Services\LogService::LOG_WARN, 'BackgroundJobService');
}
