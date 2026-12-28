<?php

declare(strict_types=1);

/**
 * spawn-sweep.php — AGENT_SPAWN_WORKSPACE.md R14 (autoClose).
 *
 * Run about every 30 s by the supervisor's work tick (_spawn_sweep_tick). It closes each helper workspace
 * that reported its task (aicli_finish_task) once its pane is idle again: the helper is stopped, leaves the
 * workspace list, and its worktree is removed when it is merged and clean. A tool call cannot do this itself,
 * because the call runs inside the pane that would be closed. Best effort: it never throws and never blocks
 * the tick; a helper that is busy waits for the next tick. It does nothing while the feature is off.
 */

// #1216: a tick with nothing due returns here, before the bootstrap is loaded (see spawn-sweep-gate.php).
require_once __DIR__ . '/spawn-sweep-gate.php';
if (!(new AICliSpawnSweepGate())->shouldRun()) {
    exit(0);
}

$_SERVER['DOCUMENT_ROOT'] = '/usr/local/emhttp';
require_once dirname(__DIR__, 2) . '/includes/AICliAgentsManager.php';

use AICliAgents\Services\EventActor;
use AICliAgents\Services\AgentRunService;
use AICliAgents\Services\RunUserService;
use AICliAgents\Services\SpawnService;

// #1216: after the sweep, the index says when a helper is due next. A failed write only makes the next tick run in full.
register_shutdown_function(static function (): void {
    try {
        SpawnService::refreshSweepIndex((array)(\AICliAgents\Services\ConfigService::getWorkspaces()['sessions'] ?? []));
    } catch (\Throwable $e) {
    }
});

if (class_exists('\AICliAgents\Services\EventActor')) {
    EventActor::$override = ['type' => 'system'];
}

try {
    // The clean-up after a person closed a helper does not depend on the switch: the helper exists already.
    SpawnService::sweepPersonClosed();
    // An existing script run must close at its time limit, even when new helper work is turned off.
    AgentRunService::sweepTimeouts();
    // R20: a temporary run folder goes run_temp_keep_hours after its run closed (a valid marker, never through a link).
    AgentRunService::sweepTempFolders();
    // A restricted workspace that is not running keeps no mount space alive (the view is rebuilt at the next start).
    RunUserService::sweepViews();
    // #930: a process of the run user outside every view is stopped (setting run_stray_sweep, default on).
    RunUserService::sweepStrayProcesses();
    // Script runs also close after a report when helper work is off; this sweep selects only run workspaces.
    SpawnService::sweepAutoClose(true);
    // The switch is read like every other one: only the string "1" means on. When it is off, a helper that
    // reported stays in the list until a person closes it.
    if (!SpawnService::enabled()) {
        exit(0);
    }
    SpawnService::sweepAutoClose();
    SpawnService::sweepFirstLines();   // #1512: a task that the helper could not take at its start
    SpawnService::sweepOverdue();   // a helper past its maxMinutes gets one event and one message to its parent
} catch (\Throwable $e) {
    // Advisory: the next tick tries again.
}
exit(0);
