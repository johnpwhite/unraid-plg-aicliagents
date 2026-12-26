<?php

declare(strict_types=1);

/**
 * End the logins of "Stay logged in on this device" whose time is over (docs/specs/STAY_LOGGED_IN.md, #1506).
 * `--all` ends every listed login: the uninstaller calls it, because nothing ends them after the plugin is gone.
 */

if (PHP_SAPI !== 'cli') { http_response_code(404); exit(1); }

require_once dirname(__DIR__, 2) . '/includes/AICliAgentsManager.php';

\AICliAgents\Services\EventActor::$override = ['type' => 'system'];
try {
    \AICliAgents\Services\StayLoginService::sweep(in_array('--all', $argv ?? [], true) ? 0 : null);
} catch (\Throwable $e) {
    \AICliAgents\Services\LogService::log('Stay logged in: the check failed: ' . $e->getMessage(), \AICliAgents\Services\LogService::LOG_ERROR, 'StayLoginService');
}
exit(0);
