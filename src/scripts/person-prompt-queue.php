<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit(1);
}

require_once __DIR__ . '/../includes/AICliAgentsManager.php';

if (($argv[1] ?? '') !== 'drain-all') {
    fwrite(STDERR, "Use: person-prompt-queue.php drain-all\n");
    exit(2);
}

$result = (new \AICliAgents\Services\PersonPromptQueueService())->drainAllPending();
echo json_encode($result, JSON_UNESCAPED_SLASHES) . PHP_EOL;
exit(($result['status'] ?? '') === 'ok' ? 0 : 1);
