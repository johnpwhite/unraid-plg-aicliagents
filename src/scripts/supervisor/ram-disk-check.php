<?php
/**
 * The supervisor runs this every 5 minutes (_ram_disk_tick): warn before the memory disk "/" is full (docs/specs/AGENT_TEMP_FOLDER.md R16-R19, #1585).
 * Best effort: it always exits 0.
 */

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/includes/AICliAgentsManager.php';

\AICliAgents\Services\EventActor::$override = ['type' => 'system'];
\AICliAgents\Services\RamDiskWarnService::check();
exit(0);
