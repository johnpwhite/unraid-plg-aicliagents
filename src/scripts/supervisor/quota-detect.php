<?php

declare(strict_types=1);

/**
 * SCHEDULED_CONTINUE.md / Forgejo #288.
 *
 * The supervisor calls this best-effort worker on the same 30-second cadence as
 * scheduled-continue.php. It captures only the bounded tail of every running
 * session; the service stores parsed metadata/fingerprints, never transcripts.
 */

$_SERVER['DOCUMENT_ROOT'] = '/usr/local/emhttp';
require_once dirname(__DIR__, 2) . '/includes/AICliAgentsManager.php';

use AICliAgents\Services\EventActor;
use AICliAgents\Services\QuotaDetectionService;

if (class_exists(EventActor::class)) EventActor::$override = ['type' => 'system'];

// --drain-only (NOTEBOOK_COMMENT_DELIVERY.md R7): the supervisor passes it when the quota detection switch is off. The queue of held input
// is more than a quota hold now (Notebook comments wait in it), so it is still drained; no terminal is read.
$drainOnly = in_array('--drain-only', $argv ?? [], true);
if (!$drainOnly) {
    try {
        QuotaDetectionService::pollAll();
    } catch (\Throwable $e) {
        // Quota observation is advisory and must never disturb the supervisor.
    }
}
// QUOTA_INJECTION_HOLD.md: give each reset probe its verdict, then deliver what was held. Never disturbs the supervisor either.
try {
    \AICliAgents\Services\QuotaHoldService::drainTick($drainOnly);
} catch (\Throwable $e) {
}
exit(0);
