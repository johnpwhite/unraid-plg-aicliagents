<?php

declare(strict_types=1);

/**
 * opencode2-tabs.php — #1228, docs/specs/OPENCODE2_SESSION_TABS.md.
 *
 * Called by the shared launcher (aicli-shell.sh) at each start of an OpenCode 2 workspace:
 *   php opencode2-tabs.php <workspaceId> <home>
 * It writes the session tabs switch (the workspace override, else the server default Off) into the OpenCode 2 cli.json
 * under <home>. It prints nothing and always ends with exit code 0, so it can never stop a launch.
 */

$_SERVER['DOCUMENT_ROOT'] = '/usr/local/emhttp';
require_once dirname(__DIR__) . '/includes/AICliAgentsManager.php';

use AICliAgents\Services\Opencode2TabsService;

try {
    $id = (string)($argv[1] ?? '');
    $home = (string)($argv[2] ?? '');
    if (preg_match('/^[A-Za-z0-9_-]{1,128}$/D', $id) === 1 && $home !== '') {
        Opencode2TabsService::applyForWorkspace($id, $home);
    }
} catch (\Throwable $e) {
    // Never stop a launch.
}
exit(0);
