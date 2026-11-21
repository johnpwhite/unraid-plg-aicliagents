#!/usr/bin/php
<?php
declare(strict_types=1);

/** Managed phone protocol router. CodexRemoteProcess owns this daemon. */
$_SERVER['DOCUMENT_ROOT'] = '/usr/local/emhttp';
require_once dirname(__DIR__) . '/includes/AICliAgentsManager.php';

if (($argv[1] ?? '') !== 'run') {
    fwrite(STDERR, "usage: codex-remote-router.php run <user>\n");
    exit(2);
}

umask(077);
\AICliAgents\Services\CodexRemoteRouter::run((string)($argv[2] ?? 'root'));
