<?php
/** Emit the effective agent environment as shell-safe export statements. */

$manager = $argv[1] ?? '';
$mode = $argv[2] ?? '';
$rootDir = $argv[3] ?? '';
$agentId = $argv[4] ?? '';
$tracker = $argv[5] ?? '';

if (!is_file($manager) || !in_array($mode, ['startup', 'reload'], true)) {
    fwrite(STDERR, "usage: effective-env-export.php <manager> <startup|reload> <root> <agent> [tracker]\n");
    exit(2);
}

require_once $manager;

// buildLaunchEnv adds the launch-only OpenCode skill-scan switches (#741). A pinned
// older manager has only buildEffectiveEnv; use that then.
$builder = method_exists('\AICliAgents\Services\EnvService', 'buildLaunchEnv') ? 'buildLaunchEnv' : 'buildEffectiveEnv';
// HELPER_SECRET_GUARD.md R3: AICLI_SESSION_ID names the workspace, so the launch filter of a helper applies. An older
// manager ignores the extra arguments.
$sessionId = getenv('AICLI_SESSION_ID');
// The dropped names are logged once for each launch, not on a reload (M8). An older manager has no such switch.
if ($mode === 'startup' && property_exists('\AICliAgents\Services\EnvService', 'logFilterDrops')) \AICliAgents\Services\EnvService::$logFilterDrops = true;
$env = \AICliAgents\Services\EnvService::$builder($rootDir !== '' ? $rootDir : null, $agentId, null, is_string($sessionId) && $sessionId !== '' ? $sessionId : null);
$names = [];
foreach ($env as $key => $value) {
    if (\AICliAgents\Services\EnvService::isReservedKey($key)) {
        continue;
    }
    if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D', $key)) {
        continue;
    }
    echo 'export ' . $key . '=' . escapeshellarg($value) . PHP_EOL;
    $names[] = $key;
}

if ($mode === 'startup' && $tracker !== '') {
    @file_put_contents($tracker, implode(PHP_EOL, $names) . PHP_EOL);
}
if ($mode === 'reload') {
    echo '_AICLI_NEW_KEYS=' . escapeshellarg(implode(' ', $names)) . PHP_EOL;
}
