<?php

declare(strict_types=1);

/**
 * scheduled-continue.php — SCHEDULED_CONTINUE.md (#234), Phase 1.
 *
 * Run every ~30 s by the supervisor's work tick. Reads the per-workspace
 * scheduled-continue sidecar and, for each entry that is DUE (fire epoch <= now
 * and not already fired for this occurrence), sends one Continue through the
 * SAME readiness-gated path the menu Continue and aicli_send_input use, so a
 * workspace that ran out of usage quota resumes on its own once the reset time
 * arrives. One-shot entries clear after firing; daily/weekly advance to the next
 * occurrence. A closed workspace whose agent has auto-launch on is launched and
 * resumed; the Continue is delivered on a later tick once the pane is ready.
 * An entry more than STALE_S in the past (missed while the box was down) is
 * dropped/advanced without firing. Best-effort throughout; never throws.
 *
 * #831: a workspace holds a LIST of entries. Every due entry is handled, but at most ONE
 * is typed per workspace per tick (oldest first), so two prompts never collide in the
 * pane; the others wait for the next tick. An entry with a `reason` types
 * `[Scheduled: <reason>] ` and then its message (or the standard continue prompt).
 */

$_SERVER['DOCUMENT_ROOT'] = '/usr/local/emhttp';
require_once dirname(__DIR__, 2) . '/includes/AICliAgentsManager.php';

use AICliAgents\Services\ConfigService;
use AICliAgents\Services\ProcessManager;
use AICliAgents\Services\QuotaDetectionService;
use AICliAgents\Services\TmuxService;
use AICliAgents\Services\TerminalService;
use AICliAgents\Services\AutoLaunchService;
use AICliAgents\Services\ActivityService;
use AICliAgents\Services\EventActor;
use AICliAgents\Services\TransientErrorService;
use AICliAgents\Services\AutoLaunchSuppression;

// FEATURE_SWITCHES.md (#1010): with the Scheduled continue switch off, nothing is typed. The saved schedules stay.
if (!\AICliAgents\Services\FeatureSwitches::enabled('scheduled')) exit(0);

const STALE_S = 21600; // 6 h — an occurrence older than this fires nothing.

if (class_exists('\AICliAgents\Services\EventActor')) {
    EventActor::$override = ['type' => 'system'];
}

/** Next fire epoch for a recurrence, or null for a one-shot (which clears). */
function scr_advance(int $at, string $repeat, int $now): ?int {
    $step = $repeat === 'daily' ? 86400 : ($repeat === 'weekly' ? 604800 : 0);
    if ($step <= 0) return null;
    // Advance past now so a late tick never double-fires within one period.
    do { $at += $step; } while ($at <= $now);
    return $at;
}

try {
    if (!method_exists(ConfigService::class, 'getScheduledContinueMap')) {
        exit(0);
    }
    $map = ConfigService::getScheduledContinueMap();
    if (!is_array($map) || $map === []) {
        \AICliAgents\Services\MemoryGuardService::showWaiting('wake', []);   // nothing is planned any more, so nothing waits
        exit(0);
    }
    $now = time();

    // Resolve session id -> {path, agentId} from the workspace records once.
    $ws = ConfigService::getWorkspaces();
    $byId = [];
    foreach (($ws['sessions'] ?? []) as $s) {
        $sid = (string)($s['id'] ?? '');
        if ($sid !== '') $byId[$sid] = $s;
    }

    // LOW_MEMORY_PROTECTION.md R4 (#1554): when a usage limit ends, many workspaces are due in the same minute. On 27 Dec 2026 eight
    // helpers woke within one minute on a server with little free memory, and the server hung. So one workspace wakes in each run (30 s),
    // those of a person first, and none while memory is low. What waits stays due.
    $memory = \AICliAgents\Services\MemoryGuardService::state();
    $wokeOne = false; $waiting = [];
    foreach (\AICliAgents\Services\MemoryGuardService::personFirst($map, $byId) as $sid => $entries) {
        $sid = (string)$sid;
        if ($sid === '' || !is_array($entries)) continue;
        $entries = ConfigService::normalizeScheduledEntries($entries, $sid);
        // Oldest first: the entry that was due first is typed first.
        usort($entries, static fn(array $a, array $b): int =>
            ((int)$a['at'] <=> (int)$b['at']) ?: ((int)($a['created_at'] ?? 0) <=> (int)($b['created_at'] ?? 0)));
        $typedThisTick = false;   // one prompt per workspace per tick
        $launchedThisTick = false;

        foreach ($entries as $entry) {
            $entryId = (string)$entry['id'];
            $at = (int)($entry['at'] ?? 0);
            $repeat = (string)($entry['repeat'] ?? 'none');
            $lastFired = (int)($entry['last_fired_at'] ?? 0);
            if ($at <= 0) continue;
            if ($at > $now) continue;                 // not due yet
            if ($lastFired >= $at) continue;          // already fired this occurrence

            $agentIdForHold = (string)($byId[$sid]['agentId'] ?? '');
            $quotaHoldActive = \AICliAgents\Services\QuotaHoldService::holdsNow($sid, $agentIdForHold);
            $heldSince = (int)($entry['held_since'] ?? 0);
            if ($quotaHoldActive && $heldSince <= 0) {
                $heldSince = $now;
                if (!ConfigService::markScheduledContinueHeld($sid, $entryId, $at, $heldSince)) continue;
                $entry['held_since'] = $heldSince;
            }

            // Stale (missed while down): drop/advance without firing.
            // QUOTA_INJECTION_HOLD.md: an occurrence that waits behind a usage limit is not stale; it fires after the limit clears.
            if ($now - $at > STALE_S && $heldSince <= 0 && !$quotaHoldActive) {
                $next = scr_advance($at, $repeat, $now);
                if ($next === null) ConfigService::clearScheduledContinue($sid, $entryId);
                else {
                    $nextEntry = array_merge($entry, ['at' => $next]);
                    unset($nextEntry['held_since']);
                    ConfigService::replaceScheduledContinue($sid, $entryId, $nextEntry);
                }
                // ACTIVITY_TRAY_PLAIN_NOTICES.md row 42: the title says what happened, the
                // grey line names the workspace (by name, never the id when a name exists)
                // and why. A finished record, not a job.
                $staleName = trim((string)($byId[$sid]['name'] ?? '')) !== '' ? (string)$byId[$sid]['name'] : $sid;
                @ActivityService::register("sched_cont_stale_$sid", 'system', 'Wake-up skipped', ['meta' => ['kind' => 'record', 'workspaceId' => $sid, 'problem' => true]]);
                @ActivityService::finish("sched_cont_stale_$sid", "$staleName · missed by more than 6 hours, so it was not sent");
                continue;
            }

            $rec = $byId[$sid] ?? null;
            if ($rec === null) {                      // workspace gone — drop every schedule of it
                ConfigService::clearScheduledContinue($sid);
                break;
            }
            $agentId = (string)($rec['agentId'] ?? '');
            $path    = (string)($rec['path'] ?? '');
            if ($agentId === '') { ConfigService::clearScheduledContinue($sid); break; }

            $running = ProcessManager::isRunning($sid);
            $name = trim((string)($rec['name'] ?? '')) !== '' ? (string)$rec['name'] : $sid;

            // A plan of a person for one time stays exact while memory is free; a wake-up after a limit, and the start of a closed one, take turns.
            $isWake = !$running || (string)($entry['source'] ?? '') === 'quota-detect';
            if ($memory['low'] || ($isWake && $wokeOne)) {
                if ($memory['low']) $waiting[$sid] = $name;
                continue;
            }

            // TRANSIENT_ERROR_AUTO_CONTINUE.md (#312): an automatic continue after a
            // temporary model error. It is only for a pane that still shows the SAME
            // error as its newest output, so check again at send time, and never
            // launch a closed workspace for it.
            if (($entry['source'] ?? '') === TransientErrorService::SOURCE) {
                if (!$running) {
                    ConfigService::clearScheduledContinue($sid, $entryId);
                    TransientErrorService::recordDropped($sid, $name, $agentId);
                    continue;
                }
                $decision = TransientErrorService::sendDecision($agentId, TmuxService::capturePaneRaw($agentId, $sid), $entry, $now);
                if ($decision === 'clear') {
                    ConfigService::clearScheduledContinue($sid, $entryId);
                    TransientErrorService::recordDropped($sid, $name, $agentId);
                    continue;
                }
                if ($decision !== 'send') continue;                       // working or retrying: next tick
                if ($typedThisTick) continue;                             // one prompt per workspace per tick
                $gate = TmuxService::paneAcceptsInput($agentId, $sid);   // the same readiness gate as every Continue
                // #320: a plugin prompt typed earlier but unsent (its Enter did not take, or
                // the process died between paste and Enter) is finished with Enter only, by
                // submitContinueNudge() — never a second paste after it.
                $ownUnsent = ($gate['reason'] ?? '') === 'own-notice-unsent';
                if (empty($gate['ready']) && !$ownUnsent) continue;
                $res = $ownUnsent
                    ? TmuxService::submitContinueNudge($agentId, $sid)
                    : TmuxService::asNotice(TmuxService::noticeAboutFor('continue_error'), static fn(): array => TmuxService::pasteAndConfirm($agentId, $sid, TransientErrorService::continuePrompt((string)($entry['error_summary'] ?? ''))));
                if (($res['status'] ?? '') === 'ok') {
                    ConfigService::clearScheduledContinue($sid, $entryId);
                    TransientErrorService::recordSent($sid, $name, $agentId, $entry);
                    $typedThisTick = true;
                }
                continue;
            }

            // SCHEDULED_CONTINUE.md (2026-09-26): an OpenCode/Kilo usage-quota
            // schedule. OpenCode retries by itself after the wait it prints, so
            // check the pane again at send time: hold while its own "[retry in …]"
            // wait shows, drop when the task already resumed (or the workspace is
            // closed, which loses the stopped task), and type only when the quota
            // line is still the newest output.
            if (QuotaDetectionService::hasSendDecision($agentId, $entry)) {
                $decision = $running
                    ? QuotaDetectionService::sendDecision($agentId, TmuxService::capturePaneRaw($agentId, $sid), $entry, $now)
                    : 'clear';
                if ($decision === 'clear') {
                    ConfigService::clearScheduledContinue($sid, $entryId);
                    @ActivityService::register("sched_cont_quota_$sid", 'system', 'Wake-up dropped', ['meta' => ['kind' => 'record', 'workspaceId' => $sid, 'problem' => true]]);
                    @ActivityService::finish("sched_cont_quota_$sid", "$name · the agent resumed by itself");
                    continue;
                }
                if ($decision !== 'send') continue;                       // its own retry wait: next tick
            }

            if (!$running && !QuotaDetectionService::launchesClosedWorkspace($entry, AutoLaunchSuppression::isSuppressed((string)$sid))) {
                // #907: a limit-reset entry must never start a workspace that was closed on purpose (the close mark).
                // A workspace that stopped by accident or by a restart keeps its earlier behaviour.
                ConfigService::clearScheduledContinue($sid, $entryId);
                @ActivityService::register("sched_cont_quota_$sid", 'system', 'Wake-up dropped', ['meta' => ['kind' => 'record', 'workspaceId' => $sid, 'problem' => true]]);
                @ActivityService::finish("sched_cont_quota_$sid", "$name · the workspace was closed on purpose");
                continue;
            }

            if (!$running) {
                // Closed: launch+resume only if this agent's auto-launch is on. The
                // Continue itself waits for a later tick (pane not ready yet), so we
                // do NOT advance last_fired_at here — the schedule stays due.
                if (!$launchedThisTick) {
                    $al = ConfigService::getAgentAutoLaunch($agentId);
                    if (!empty($al['autoLaunch'])) {
                        @TerminalService::startTerminal($sid, $path, 'auto', $agentId, 'scheduled_continue');
                        \AICliAgents\Services\MemoryGuardService::noteStart();
                        $wokeOne = true;
                    }
                    $launchedThisTick = true;
                }
                continue;
            }

            // #831: a second due entry of this workspace waits for the next tick.
            if ($typedThisTick) continue;

            // Running: readiness-gated Continue, exactly like the menu path.
            $gate = TmuxService::paneAcceptsInput($agentId, $sid);
            $ownUnsent = ($gate['reason'] ?? '') === 'own-notice-unsent';
            // #320: submitContinueNudge() finishes our own unsent prompt with Enter only.
            if (empty($gate['ready']) && !$ownUnsent) {
                // Busy / mid-prompt — try again next tick; do not consume the occurrence.
                // #1241: a quota Continue that waits says so (5 minutes and an hour after it is due), never silently.
                if ((string)($entry['source'] ?? '') === 'quota-detect' && QuotaDetectionService::waitLogDue($at, $now)) {
                    \AICliAgents\Services\LogService::log(QuotaDetectionService::fireTraceLine($name, 'waiting', 'the agent screen does not accept input (' . (string)($gate['reason'] ?? 'busy') . ')'), \AICliAgents\Services\LogService::LOG_ERROR, 'QuotaDetection');
                }
                continue;
            }
            // #831: an entry with a reason (or an operator message) types its own text.
            $text = ConfigService::scheduledContinueText($entry);
            // QUOTA_INJECTION_HOLD.md: the schedule of the quota feature is the reset probe, the only input allowed at a usage limit.
            $isProbe = ((string)($entry['source'] ?? '') === 'quota-detect');
            $typeIt = static fn(): array => ($text === null || $ownUnsent)
                ? TmuxService::submitContinueNudge($agentId, $sid)
                : TmuxService::asNotice(ConfigService::scheduledContinueAbout($entry), static fn(): array => TmuxService::pasteAndConfirm($agentId, $sid, $text));
            $res = $isProbe ? TmuxService::asOrigin('probe', $typeIt) : $typeIt();
            $ok = (($res['status'] ?? '') === 'ok');
            // A probe that typed its text but got no confirmed Enter (busy) still used up its occurrence: the verdict waits for it too.
            if ($isProbe && \AICliAgents\Services\QuotaHoldService::probeConsumed($res)) \AICliAgents\Services\QuotaHoldService::markProbe($sid, $agentId, $at);
            // #1241: the result of every quota Continue goes to the log.
            if ($isProbe) \AICliAgents\Services\LogService::log(QuotaDetectionService::fireTraceLine($name, $ok ? 'ok' : (string)($res['status'] ?? 'error'), (string)($res['message'] ?? $res['reason'] ?? '')), $ok ? \AICliAgents\Services\LogService::LOG_INFO : \AICliAgents\Services\LogService::LOG_ERROR, 'QuotaDetection');

            // Consume this occurrence whether the nudge was accepted or the pane just
            // turned busy at the last moment (ok/deferred both count as "fired"); a
            // hard error leaves it to retry next tick.
            if ($ok || ($res['status'] ?? '') === 'busy') {
                $typedThisTick = true;
                if ($isWake) { $wokeOne = true; \AICliAgents\Services\MemoryGuardService::noteStart(); }
                // #1222: remember a fired quota Continue; a limit that shows again at once is then retried.
                if ((string)($entry['source'] ?? '') === 'quota-detect') { try { QuotaDetectionService::recordFired($sid, $now); } catch (\Throwable $e) {} }
                $next = scr_advance($at, $repeat, $now);
                if ($next === null) {
                    ConfigService::clearScheduledContinue($sid, $entryId);
                } else {
                    $nextEntry = array_merge($entry, ['at' => $next, 'last_fired_at' => $now]);
                    unset($nextEntry['held_since']);
                    ConfigService::replaceScheduledContinue($sid, $entryId, $nextEntry);
                }
                $why = trim((string)($entry['reason'] ?? ''));
                @ActivityService::register("sched_cont_$sid", 'system', 'Wake-up sent', ['meta' => ['kind' => 'record', 'workspaceId' => $sid]]);
                @ActivityService::finish("sched_cont_$sid", $why !== '' ? "$name · $why" : $name);
            }
        }
    }
    \AICliAgents\Services\MemoryGuardService::showWaiting('wake', $waiting, $memory);
} catch (\Throwable $e) {
    // best-effort tick — never disturb the supervisor loop
}
exit(0);
