#!/usr/bin/php
<?php
declare(strict_types=1);

$manager = getenv('AICLI_MANAGER_PHP');
$manager = ($manager !== false && $manager !== '') ? $manager : dirname(__DIR__, 2) . '/includes/AICliAgentsManager.php';
if (!is_file($manager)) {
    fwrite(STDERR, "Secret guard manager is unavailable.\n");
    exit(1);
}
require_once $manager;

use AICliAgents\Services\SecretGuardService;

$command = (string)($argv[1] ?? '');
$json = static function (array $value): void {
    echo json_encode($value, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE) . "\n";
};

switch ($command) {
    case 'limit':
        $scope = (string)($argv[2] ?? '');
        if ($scope === 'sweep') {
            echo SecretGuardService::sweepLimitSeconds() . "\n";
            exit(0);
        }
        if ($scope === 'snapshot') {
            echo SecretGuardService::snapshotLimitSeconds() . "\n";
            exit(0);
        }
        fwrite(STDERR, "Unknown secret guard limit.\n");
        exit(64);

    case 'policy':
        $protection = (string)($argv[2] ?? '');
        if ($protection === 'secretSnapshot') {
            exit(SecretGuardService::enabledForHome($protection, (string)($argv[3] ?? '')) ? 0 : 1);
        }
        if ($protection === 'secretMcp') {
            exit(SecretGuardService::enabledForPath($protection, (string)($argv[3] ?? ''), (string)($argv[4] ?? '')) ? 0 : 1);
        }
        fwrite(STDERR, "Unknown secret guard policy.\n");
        exit(64);

    case 'scrub-snapshot':
        $root = (string)($argv[2] ?? '');
        $user = (string)($argv[3] ?? '');
        $result = SecretGuardService::scrubSnapshot($root, $user, array_slice($argv, 4));
        $json($result);
        exit(!empty($result['ok']) ? 0 : 1);

    case 'scrub-snapshot-backup':
        // Backups need a safe failure code. Do not print the result's file names.
        $root = (string)($argv[2] ?? '');
        $user = (string)($argv[3] ?? '');
        $result = SecretGuardService::scrubSnapshot($root, $user, array_slice($argv, 4), 'backup');
        if (!empty($result['ok'])) {
            echo "ok\n";
            exit(0);
        }
        $error = (string)($result['error'] ?? '');
        if ($error === 'scrub_deadline_exceeded') {
            echo "timeout\n";
        } elseif ($error === 'secret_found' || $error === '') {
            $changed = is_array($result['changed'] ?? null) ? $result['changed'] : [];
            if ($changed !== []) {
                echo 'secret_found:' . count($changed) . "\n";
            } else {
                echo "tool_error\n";
            }
        } elseif (preg_match('/^(?:home_unavailable|text_(?:read_failed|redaction_failed|write_failed|changed_during_scan)|stage_write_failed|sqlite_(?:file_unavailable|invalid|redaction_failed|quick_check_failed|index_rebuild_failed|commit_failed|temp_store_failed))$/D', $error) === 1) {
            echo "file_unreadable\n";
        } else {
            echo "tool_error\n";
        }
        exit(1);

    case 'stage-text':
        $root = (string)($argv[2] ?? '');
        $stage = (string)($argv[3] ?? '');
        $user = (string)($argv[4] ?? '');
        if (!SecretGuardService::enabledForHome('secretSnapshot', $user)) {
            $json(['ok' => true, 'files' => [], 'counts' => []]);
            exit(0);
        }
        $result = SecretGuardService::stageTextFiles($root, $stage, $user);
        $json($result);
        exit(!empty($result['ok']) ? 0 : 1);

    case 'scrub-sqlite':
        $file = (string)($argv[2] ?? '');
        $user = (string)($argv[3] ?? '');
        if (!SecretGuardService::enabledForHome('secretSnapshot', $user)) {
            $json(['ok' => true, 'changed' => false, 'counts' => []]);
            exit(0);
        }
        $result = SecretGuardService::scrubDetachedSqlite($file, (string)($argv[4] ?? basename($file)), $user);
        $json($result);
        exit(!empty($result['ok']) ? 0 : 1);

    case 'save-complete':
        SecretGuardService::saveCompleted((string)($argv[2] ?? ''));
        $json(['ok' => true]);
        exit(0);

    case 'sweep':
        SecretGuardService::lowerPriority(); // #1214: a sweep started by hand is as gentle as a launched one
        $result = SecretGuardService::runDueSweep();
        $json($result);
        exit(($result['status'] ?? '') === 'failed' ? 1 : 0);

    case 'pause': // #1346: a release check on the test server pauses the timed sweep; it ends by itself
        $until = SecretGuardService::pauseSweep((int)($argv[2] ?? 0));
        $json(['ok' => $until > 0, 'until' => $until]);
        exit($until > 0 ? 0 : 1);

    case 'resume':
        SecretGuardService::resumeSweep();
        $json(['ok' => true]);
        exit(0);

    default:
        fwrite(STDERR, "Usage: secret-guard.php limit|policy|scrub-snapshot|scrub-snapshot-backup|stage-text|scrub-sqlite|save-complete|sweep|pause <minutes>|resume ...\n");
        exit(64);
}
