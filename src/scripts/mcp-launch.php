#!/usr/bin/env php
<?php
/**
 * The Config Hub launcher (docs/specs/HUB_SECRET_LAUNCHER.md, #1126).
 * Usage: mcp-launch.php --server=<name> --agent=<agentId> [--rev=<8 hex>]
 *
 * An agent file holds this call for each Config Hub server that uses a vault secret. The launcher reads the server
 * from the Config Hub store, resolves its {KEY} placeholders from the vault that this process is given, and starts the
 * real server. STDOUT belongs to the server (it is the JSON-RPC pipe): this script writes only to STDERR before the start.
 * Exit codes: 64 bad call, 78 the server cannot be started by the Config Hub (see the STDERR line), 127 command not found.
 */
if (PHP_SAPI !== 'cli') exit(64);
// No stack trace and no argument values in any message: the launcher holds secrets while it runs. STDERR gets fixed lines from the service.
ini_set('zend.exception_ignore_args', '1');
ini_set('display_errors', '0');
ini_set('log_errors', '0');
error_reporting(E_ALL & ~E_DEPRECATED);

// The paths seams (AICLI_TEST_MODE, AICLI_FLASH_ROOT, AICLI_HUB_STATE_DIR, AICLI_SECRET_VAULT_FILE ...) count only when the constant
// AICLI_TEST_TMP is defined (a test run, through `php -d auto_prepend_file=...`). The environment is the agent's to set, so in every
// other process the variables are removed before any plugin code runs.
if (!defined('AICLI_TEST_TMP')) {
    foreach (['AICLI_TEST_MODE', 'AICLI_FLASH_ROOT', 'AICLI_STATE_ROOT', 'AICLI_HUB_STATE_DIR', 'AICLI_HUB_HOME',
              'AICLI_SECRET_VAULT_FILE', 'AICLI_BOOT_CONFIG_ROOT', 'AICLI_BOOT_STORAGE_ROOT'] as $seam) {
        putenv($seam);
    }
}

try {
    require_once __DIR__ . '/../includes/AICliAgentsManager.php';
    exit(\AICliAgents\Services\Hub\McpLaunchService::run($argv, getenv()));
} catch (\Throwable $e) {
    fwrite(STDERR, "mcp-launch: internal error\n");
    exit(70);
}
