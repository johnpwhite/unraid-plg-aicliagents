<?php
/**
 * Write one sticky Activity tray notice for a notice that a shell script sends (#1310).
 * Spec: docs/specs/NOTICE_ROUTING.md. Called by aicli_notice_tray in storage/resolve_paths.sh.
 *
 * Arguments: <key> <severity> <subject> <description> [identity]. The identity (an entity or a rate key) makes the
 * tray row stable, so a repeat with other numbers updates the same row. Best effort: it always exits 0.
 * The decision to push to Unraid is made in bash; this script writes only the tray row.
 * AICLI_MANAGER_PHP replaces the plugin include only in test mode (AICLI_NOTICE_TEST_MODE=1).
 */

$inc = dirname(__DIR__) . '/includes/AICliAgentsManager.php';
if (getenv('AICLI_NOTICE_TEST_MODE') === '1' && (string)getenv('AICLI_MANAGER_PHP') !== '') $inc = (string)getenv('AICLI_MANAGER_PHP');
if (!is_file($inc) || PHP_SAPI !== 'cli') exit(0);
try {
    require_once $inc;
    \AICliAgents\Services\EventActor::$override = ['type' => 'system'];
    \AICliAgents\Services\NoticeRouter::trayNotice(
        (string)($argv[1] ?? ''),
        (string)($argv[2] ?? 'normal'),
        (string)($argv[3] ?? 'AI CLI Agents'),
        (string)($argv[4] ?? ''),
        null,
        false,
        (string)($argv[5] ?? '')
    );
} catch (\Throwable $e) {
    // Best effort.
}
exit(0);
