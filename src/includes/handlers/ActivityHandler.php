<?php
/**
 * <module_context>
 *     <name>ActivityHandler</name>
 *     <description>AJAX handler for the activity tray (T-08/T-09/T-10): list, cancel,
 *     dismiss, retry-auto-launch, (Phase 3, 2026-09-09, PLUGIN_MANAGEMENT_TOOLS.md)
 *     approve/reject a Tier 3 destructive-proposal item, and (RELAY_WAITING_PILL.md,
 *     2026-09-09) deliver a held Relay notice — over ActivityService entries plus a
 *     live projection of TmuxService's pending-relay queue.</description>
 *     <dependencies>ActivityService, TerminalService, ProcessManager, AdminService, TmuxService, RelayGateSampleService</dependencies>
 *     <constraints>Static methods only. All inputs validated before use. approve_activity/
 *     reject_activity are the ONLY path that can execute a Tier 3 proposal — there is
 *     deliberately no MCP tool or CLI action that reaches AdminService::approvePending()/
 *     rejectPending(), because this is a browser AJAX action a human clicks, never
 *     something an agent can call on its own behalf. deliver_relay_waiting calls the
 *     EXISTING TmuxService::drainPendingRelay() — it is not a second delivery path.
 *     It calls it with $force=true, and is the ONLY caller that may: forcing is a
 *     human's override of the readiness classifier, never an automatic path.</constraints>
 * </module_context>
 */

namespace AICliAgents\Handlers;

use AICliAgents\Services\ActivityService;
use AICliAgents\Services\AdminService;
use AICliAgents\Services\EventActor;
use AICliAgents\Services\ProcessManager;
use AICliAgents\Services\RelayGateSampleService;
use AICliAgents\Services\TerminalService;
use AICliAgents\Services\TmuxService;

class ActivityHandler
{
    public static function handle($action, $id): ?array
    {
        switch ($action) {
            case 'list_activities':  return self::listActivities();
            case 'cancel_activity':  return self::cancelActivity();
            case 'dismiss_activity': return self::dismissActivity();
            case 'retry_auto_launch': return self::retryAutoLaunch();
            case 'approve_activity': return self::approveActivity();
            case 'reject_activity':  return self::rejectActivity();
            case 'deliver_relay_waiting': return self::deliverRelayWaiting();
            // WEB_CHAT_SEND_WHILE_WORKING.md R13: Send now on a row that waits only because the agent works. A person only.
            case 'send_relay_now': return self::sendRelayNow();
            // AGENT_COMMAND_INJECTION.md R7, R8: the "Always allow" rules of one workspace. A person in the Manager UI only.
            case 'list_command_rules':  return self::listCommandRules($id);
            case 'remove_command_rule': return self::removeCommandRule($id);
            // WORKSPACE_REPARENT.md R1, R2: a person changes the parent of a workspace. Manager UI only.
            case 'workspace_promote':    return self::promoteWorkspace($id);
            case 'workspace_move_under': return self::moveWorkspaceUnder($id);
            case 'run_close_workspace': return self::runWorkspaceAction(false);
            case 'run_always_close': return self::runWorkspaceAction(true);
            case 'run_extend_time_limit': return self::runTimeLimitAction(false);
            case 'run_close_time_limit': return self::runTimeLimitAction(true);
            case 'remove_waiting_task': return self::removeWaitingTask();
            case 'restart_for_waiting_tasks': return self::restartForWaitingTasks();
            default:                 return null;
        }
    }

    /** Actions handled by this handler. */
    public static function actions(): array
    {
        return ['list_activities', 'cancel_activity', 'dismiss_activity', 'retry_auto_launch', 'approve_activity', 'reject_activity', 'deliver_relay_waiting', 'send_relay_now', 'list_command_rules', 'remove_command_rule', 'workspace_promote', 'workspace_move_under', 'run_close_workspace', 'run_always_close', 'run_extend_time_limit', 'run_close_time_limit', 'remove_waiting_task', 'restart_for_waiting_tasks'];
    }

    /**
     * All known activities, watchdog-evaluated. This call IS the watchdog
     * driver — the tray polls it, and each poll persists/publishes any
     * stalled/failed transitions (see ActivityService module constraints).
     */
    private static function listActivities(): array
    {
        // S-08 (#1353): mirror supervisor job-ledger state into any
        // `storage_job_*` tray entries before listing — the bash supervisor
        // cannot call PHP per transition, so the tray's poll IS the bridge
        // (same lazy pattern as the watchdog itself).
        \AICliAgents\Services\SupervisorService::syncJobActivities();
        // #1323: a helper in a view cannot write the request store. Its signed submissions are taken in here, on the host, so a
        // new request shows in the tray at the next poll.
        try { \AICliAgents\Services\SecretRequestService::intake(); } catch (\Throwable $e) { /* the tray still lists */ }
        $activities = ActivityService::listAll();
        // #1344: resolve saved-secret availability when the tray is drawn, so old open requests get the same choice.
        foreach ($activities as &$activity) {
            $meta = is_array($activity['meta'] ?? null) ? $activity['meta'] : [];
            if ((string)($activity['status'] ?? '') !== ActivityService::STATUS_PENDING_APPROVAL
                || (string)($meta['tool'] ?? '') !== 'aicli_request_secret'
                || !is_string($meta['requestId'] ?? null)) continue;
            try {
                $source = \AICliAgents\Services\SecretRequestService::savedValueSource((string)$meta['requestId']);
                if ($source === null) unset($activity['meta']['savedValueSource']);
                else $activity['meta']['savedValueSource'] = $source;
            } catch (\Throwable $e) {
                unset($activity['meta']['savedValueSource']);
            }
        }
        unset($activity);
        // RELAY_WAITING_PILL.md Part 1: append one synthesized `relay_waiting`
        // entry per session with a non-empty pending queue. These are a LIVE
        // PROJECTION of TmuxService's own durable queue — never persisted to
        // ActivityService's own registry — so there is nothing here to get out
        // of sync or leak past the queue's own lifetime.
        foreach (self::relayWaitingActivities() as $entry) {
            $activities[] = $entry;
        }
        // RELAY_LINKED_BOXES.md (UI, Activity tray): one `relay_peer_queue`
        // entry per linked box whose outbox has waited over 5 minutes. Also a
        // live projection of the outbox, never stored in the registry.
        try {
            foreach (\AICliAgents\Services\RelayPeerService::queueActivities() as $entry) $activities[] = $entry;
        } catch (\Throwable $e) {
            // The tray must list even when the linked-box state cannot be read.
        }
        // NOTICE_TRAY_SETTINGS.md (#1311): leave out the rows that the person chose to hide. Approvals and notices always stay.
        // The hidden rows stay in the Activity store and the event ledger.
        return ['status' => 'ok', 'activities' => \AICliAgents\Services\TrayVisibility::filter($activities), 'onlyNeedsMe' => \AICliAgents\Services\TrayVisibility::onlyNeedsMe()];
    }

    /**
     * Build the tray-shaped `relay_waiting` entries straight from
     * TmuxService::listPendingRelayQueues() — see that method's own doc
     * comment for why this is a projection, not a second store. The entry
     * shape itself is TmuxService::relayWaitingEntry() — the same builder used
     * for the live publish after a failed delivery try. The queue list omits
     * arrivals with no failed try.
     *
     * @return list<array<string,mixed>>
     */
    private static function relayWaitingActivities(): array
    {
        $out = [];
        foreach (TmuxService::listPendingRelayQueues() as $q) {
            $out[] = TmuxService::relayWaitingEntry((string)$q['agentId'], (string)$q['sessionId'], $q['senders']);
        }
        // #791: a continue message that stays unsent after the automatic Enter retries.
        // A session with a real waiting-message row already has the row that says "press Enter".
        $have = array_column($out, 'opId');
        foreach (TmuxService::listStuckContinues() as $c) {
            $entry = TmuxService::stuckContinueEntry($c['agentId'], $c['sessionId']);
            if (!in_array($entry['opId'], $have, true)) $out[] = $entry;
        }
        return $out;
    }

    /**
     * RELAY_WAITING_PILL.md Part 1 action: a human clicked Force inject on a
     * waiting-message pill, having already been taken to that workspace by the
     * pill's first click. This calls the EXISTING
     * TmuxService::drainPendingRelay() for that session — see this class's
     * own module constraint — never a new delivery path. An empty queue (it
     * drained by itself between render and click, or a session ended) is
     * reported as an ordinary, successful no-op, never an error (spec Edge
     * Cases).
     *
     * Part 2 (capture-on-deliver): when RelayGateSampleService::enabled() is
     * on, this ALSO records the pane the gate is about to judge, paired with
     * its verdict, before draining. Sampling is wrapped so any fault in it is
     * swallowed — the delivery below always proceeds regardless. A forced
     * delivery is the MOST valuable sample there is: a human has just declared
     * the classifier wrong about this exact screen.
     */
    private static function deliverRelayWaiting(): array
    {
        $opId = (string)($_REQUEST['opId'] ?? '');
        if (!preg_match('/^relay_waiting__([A-Za-z0-9_-]+)__([A-Za-z0-9_-]+)$/D', $opId, $m)) {
            return ['status' => 'error', 'message' => 'invalid opId'];
        }
        $agentId   = $m[1];
        $sessionId = $m[2];

        try {
            if (RelayGateSampleService::enabled()) {
                $verdict = TmuxService::paneAcceptsInput($agentId, $sessionId);
                $capture = TmuxService::capturePaneRaw($agentId, $sessionId);
                RelayGateSampleService::record($agentId, $verdict, $capture);
            }
        } catch (\Throwable $e) {
            // Sampling is a by-product, never a gate — see RelayGateSampleService's
            // own module constraints. Fall through to the real delivery regardless.
        }

        // FORCED (RELAY_WAITING_PILL.md R2). This action only ever runs because a
        // human clicked Force inject on the pill, and the tray sends them to that
        // workspace first, so they have seen the pane they are typing into. The
        // classifier is advisory from here: it exists to stop an UNATTENDED paste,
        // and an agent that ships a new TUI can defer for ever on a shape no regex
        // knows yet. Every automatic drain (delivery path, drawer poll, supervisor
        // tick) still passes the full gate.
        // QUOTA_INJECTION_HOLD.md: a person's own input is never held.
        $r = TmuxService::asOrigin('person', static fn(): array => TmuxService::drainPendingRelay($agentId, $sessionId, true));
        switch ($r['status'] ?? '') {
            case 'ok':
                return ['status' => 'ok', 'delivered' => true, 'senders' => $r['senders'] ?? 0];
            case 'empty':
                // #791: no queued notice, but a continue message may sit unsent: Enter only.
                // QUOTA_INJECTION_HOLD.md: the Press Enter of the tray is a person's input.
                if (TmuxService::asOrigin('person', static fn(): bool => TmuxService::pressStuckContinue($agentId, $sessionId))) {
                    return ['status' => 'ok', 'delivered' => true, 'senders' => 0];
                }
                return ['status' => 'ok', 'delivered' => false, 'message' => 'Nothing left to deliver'];
            case 'unconfirmed':
                // #320: the notice is in the input box and Enter was pressed, but the
                // agent did not take it. Nothing was typed twice; it stays queued and
                // the next drain presses Enter again.
                // 2026-09-30: after the bounded retry gave up, nothing presses Enter
                // again by itself, so do not promise that.
                return [
                    'status'    => 'ok',
                    'delivered' => false,
                    'message'   => ($r['reason'] ?? '') === 'own-notice-stuck'
                        ? 'Enter was pressed, but the agent did not take the notice. It stays in the input box. Open the workspace, then send it or clear it.'
                        : 'Enter was pressed, but the agent has not taken the notice yet. It stays in the input box and Enter is tried again soon.',
                    'reason'    => $r['reason'] ?? '',
                ];
            case 'deferred':
                // Only liveness can refuse a forced delivery now: there is no live
                // agent on that pane, so there is nothing to type into. Say that,
                // rather than the classifier wording the operator just overrode.
                return [
                    'status'    => 'ok',
                    'delivered' => false,
                    'message'   => 'Could not reach that workspace — ' . TmuxService::relayHeldReasonLabel((string)($r['reason'] ?? '')),
                    'reason'    => $r['reason'] ?? '',
                ];
            default:
                return ['status' => 'error', 'message' => $r['message'] ?? 'delivery failed'];
        }
    }

    /**
     * WEB_CHAT_SEND_WHILE_WORKING.md R13: Send now. One tap sends the waiting notice when the agent only works. It never forces the notice into the
     * terminal: a question, a menu or text in the box sends nothing, and the answer says so in plain words.
     */
    private static function sendRelayNow(): array
    {
        $actor = (string)(EventActor::current()['type'] ?? '');
        if ($actor !== 'human') return ['status' => 'error', 'message' => 'Only a person can press Send now.'];
        $opId = (string)($_REQUEST['opId'] ?? '');
        if (!preg_match('/^relay_waiting__([A-Za-z0-9_-]+)__([A-Za-z0-9_-]+)$/D', $opId, $m)) {
            return ['status' => 'error', 'message' => 'invalid opId'];
        }
        $agentId = $m[1];
        $sessionId = $m[2];
        $r = TmuxService::sendRelayNow($agentId, $sessionId);
        switch ($r['status'] ?? '') {
            case 'ok':
                // An earlier notice that is still unread covers this one: nothing new went out, and the row says so.
                if (($r['skipped'] ?? '') === 'notice-unread') return ['status' => 'ok', 'delivered' => false, 'message' => 'The agent has this notice already.', 'senders' => $r['senders'] ?? 0];
                return ['status' => 'ok', 'delivered' => true, 'senders' => $r['senders'] ?? 0];
            case 'busy':
                // A second tap while the first runs (the drain lock is taken).
                return ['status' => 'ok', 'delivered' => false, 'message' => 'The message is being sent.', 'reason' => 'delivery-in-progress'];
            case 'empty':
                return ['status' => 'ok', 'delivered' => false, 'message' => 'Nothing left to send.'];
            case 'unconfirmed':
                return ['status' => 'ok', 'delivered' => false, 'message' => 'The notice is in the input box of the agent, but the agent has not taken it yet. Open the workspace.', 'reason' => $r['reason'] ?? ''];
            default:
                return ['status' => 'ok', 'delivered' => false, 'message' => self::sendNowRefusal((string)($r['reason'] ?? ''), (string)($r['hold'] ?? '')), 'reason' => $r['reason'] ?? ''];
        }
    }

    /** The plain words when Send now sends nothing. The row changes to the two-step form at the next list. */
    private static function sendNowRefusal(string $reason, string $hold): string
    {
        if ($hold === 'question' || in_array($reason, ['opencode-question', 'do-you-want', 'yes-no', 'proceed'], true)) return 'The agent asks a question now. Open the workspace first.';
        if ($hold === 'limit') return 'The agent is at its usage limit. The message goes in after the reset.';
        if (in_array($reason, ['option-selector', 'menu-nav-hint', 'selector-cursor', 'task-list-selection', 'modal-overlay', 'pager', 'agent-dialog'], true)) return 'A menu or a window is open in the workspace now. Open the workspace first.';
        if ($reason === 'box-typing' || $reason === 'typed-input') return 'There is text in the input box of the agent. Open the workspace first.';
        if (in_array($reason, ['delivery-in-progress'], true)) return 'The message is being sent.';
        if (in_array($reason, ['agent-busy', 'turn-active', 'agent-queue'], true)) return 'The agent is working and cannot take the message now. It waits. Open the workspace to look.';
        return 'The agent is not ready for the message now. Open the workspace first.';
    }

    private static function cancelActivity(): array
    {
        $opId = (string)($_REQUEST['opId'] ?? '');
        if ($opId === '') return ['status' => 'error', 'message' => 'opId required'];
        $entry = ActivityService::get($opId);
        if (is_array($entry) && (string)($entry['meta']['tool'] ?? '') === 'background_job') {
            $stopped = \AICliAgents\Services\BackgroundJobService::stopForCaller((string)($entry['meta']['jobId'] ?? ''), true);
            return isset($stopped['error']) ? ['status' => 'error', 'message' => (string)$stopped['error']] : $stopped;
        }
        return ActivityService::cancel($opId);
    }

    private static function dismissActivity(): array
    {
        $opId = (string)($_REQUEST['opId'] ?? '');
        if ($opId === '') return ['status' => 'error', 'message' => 'opId required'];

        // RELAY_WAITING_PILL.md / EVENT_FIRST_RECONCILIATION.md R8: a
        // relay_waiting opId is a LIVE PROJECTION, never a stored
        // ActivityService entry — ActivityService::dismiss() would just see
        // "no such entry" and report success without recording anything.
        // TmuxService::dismissPendingRelay() records the dismissal itself
        // (server-wide: EVERY device stops showing this pill) and re-raises
        // on the next genuinely new arrival.
        if (preg_match('/^relay_waiting__([A-Za-z0-9_-]+)__([A-Za-z0-9_-]+)$/D', $opId, $m)) {
            TmuxService::dismissPendingRelay($m[1], $m[2]);
            return ['status' => 'ok'];
        }

        // #474: the "<box> is not reachable" row is also a live view (of the linked-box outbox).
        // Save the Dismiss on the server, or the next poll draws the row again.
        if (preg_match('/^relay_peer_queue__([A-Za-z0-9_-]+)$/D', $opId, $m)) {
            \AICliAgents\Services\RelayPeerService::dismissQueueNotice($m[1]);
            return ['status' => 'ok'];
        }

        // STORAGE_RECLAIM_NOTICE.md: "Later" on the storage tidy-up ask. Remember it for
        // this wait only, so the same wait does not ask again; a new wait does.
        if (strpos($opId, \AICliAgents\Services\StorageReclaimNoticeService::OP_PREFIX) === 0) {
            $e = ActivityService::get($opId);
            \AICliAgents\Services\StorageReclaimNoticeService::markDismissed($opId, (int)($e['meta']['startedAt'] ?? 0));
        }

        return ActivityService::dismiss($opId)
            ? ['status' => 'ok']
            : ['status' => 'error', 'message' => ActivityService::dismissRefusal($opId) ?? 'Cannot dismiss this activity.'];
    }

    /**
     * T-10 recovery hook: re-run ONE failed auto-launch workspace. The failed
     * `type:start` activity carries meta {sessionId, agentId, path, chatId}
     * recorded by AutoLaunchService at failure time.
     */
    private static function retryAutoLaunch(): array
    {
        $opId = (string)($_REQUEST['opId'] ?? '');
        if ($opId === '') return ['status' => 'error', 'message' => 'opId required'];

        $entry = ActivityService::get($opId);
        if ($entry === null) return ['status' => 'error', 'message' => 'no such activity'];
        if (($entry['type'] ?? '') !== 'start' || ($entry['recovery'] ?? '') !== 'retry') {
            return ['status' => 'error', 'message' => 'activity is not retryable'];
        }

        $meta    = is_array($entry['meta'] ?? null) ? $entry['meta'] : [];
        $sid     = (string)($meta['sessionId'] ?? '');
        $agentId = (string)($meta['agentId'] ?? '');
        $path    = (string)($meta['path'] ?? '');
        if ($sid === '' || $agentId === '' || $path === '') {
            return ['status' => 'error', 'message' => 'activity has no retry context'];
        }

        // One click wins: the entry must still be failed, and the change to running is atomic.
        // A second click (double click, second tab) while the retry runs gets a refusal and
        // never starts a second terminal for the same workspace.
        if (ActivityService::transitionIf($opId, ['failed'], ['status' => 'running', 'step' => 'retrying', 'progress' => 5, 'error' => null]) === null) {
            return ['status' => 'error', 'message' => 'A retry is already running for this workspace.'];
        }
        try {
            // startTerminal re-registers start_<sid> and steps it (T-09), so the
            // tray sees live progress for the retry as well.
            TerminalService::startTerminal($sid, $path, (string)($meta['chatId'] ?? 'auto'), $agentId, 'auto_launch');
        } catch (\Throwable $e) {
            // R5: the exception message goes to the log; the tray gets one sentence.
            \AICliAgents\Services\LogService::log('Retry of auto-launch ' . $sid . ' failed: ' . $e->getMessage(), \AICliAgents\Services\LogService::LOG_WARN, 'ActivityHandler');
            TerminalService::recordStartFailure(
                $opId, \AICliAgents\Services\UtilityService::trayAgentName($agentId),
                'The start stopped with an error; details are in the Debug Console.',
                'retry', $meta, TerminalService::START_RETRY_HINT
            );
            return ['status' => 'error', 'message' => $e->getMessage()];
        }

        if (!ProcessManager::isRunning($sid)) {
            TerminalService::recordStartFailure(
                $opId, \AICliAgents\Services\UtilityService::trayAgentName($agentId),
                'The agent did not start again.',
                'retry', $meta, TerminalService::START_RETRY_HINT
            );
            return ['status' => 'error', 'message' => 'session did not start'];
        }
        return ['status' => 'ok', 'sessionId' => $sid];
    }

    /**
     * Tier 3 (PLUGIN_MANAGEMENT_TOOLS.md "Phase 3 as built", 2026-09-09): a
     * human clicked Approve on a pending destructive-proposal tray item. This
     * is the ONLY place in the whole plugin that can turn a Tier 3 proposal
     * into a real action — see this class's own module-context constraint.
     * Delegates to AdminService::approvePending(), which executes using ONLY
     * the params recorded when the tool proposed it (never re-reads args from
     * this request), so a browser cannot smuggle a different target in here.
     */
    private static function approveActivity(): array
    {
        $opId = (string)($_REQUEST['opId'] ?? '');
        if ($opId === '') return ['status' => 'error', 'message' => 'opId required'];
        // AGENT_COMMAND_INJECTION.md: `mode` (once | always) is for a command request. AdminService checks it.
        $result = AdminService::approvePending($opId, (string)($_REQUEST['mode'] ?? ''));
        return isset($result['error'])
            ? ['status' => 'error', 'message' => (string)$result['error']]
            : ['status' => 'ok'] + $result;
    }

    /**
     * Tier 3: a human clicked Reject. Discards the pending item without
     * executing it — see ActivityService::reject()'s own doc comment for why
     * this is distinct from the generic dismiss_activity action above (which
     * refuses on a pending_approval entry precisely so it cannot be used to
     * skip this explicit, audited path).
     */
    private static function rejectActivity(): array
    {
        $opId = (string)($_REQUEST['opId'] ?? '');
        if ($opId === '') return ['status' => 'error', 'message' => 'opId required'];
        $reason = (string)($_REQUEST['reason'] ?? '');
        $result = AdminService::rejectPending($opId, $reason, (string)($_REQUEST['mode'] ?? ''));
        return isset($result['error'])
            ? ['status' => 'error', 'message' => (string)$result['error']]
            : ['status' => 'ok'] + $result;
    }

    /**
     * AGENT_COMMAND_INJECTION.md R7: the saved "Always allow" rules of one workspace, for its menu.
     * The workspace id is `id`.
     */
    private static function listCommandRules($id): array
    {
        $ws = (string)($id ?? $_REQUEST['id'] ?? '');
        if (preg_match('/^[A-Za-z0-9_-]{1,128}$/D', $ws) !== 1) return ['status' => 'error', 'message' => 'A workspace id is required.'];
        return ['status' => 'ok', 'rules' => \AICliAgents\Services\CommandApprovalService::rules($ws)];
    }

    /** A workspace id: letters, digits, underscore and dash, up to 128 characters. */
    private static function validWorkspaceId(string $ws): bool
    {
        return preg_match('/^[A-Za-z0-9_-]{1,128}$/D', $ws) === 1;
    }

    /** WORKSPACE_REPARENT.md R4 to R7: make a sub-agent a top-level workspace (POST, CSRF). Field: `id`. */
    private static function promoteWorkspace($id): array
    {
        $ws = (string)($id ?? $_REQUEST['id'] ?? '');
        if (!self::validWorkspaceId($ws)) return ['status' => 'error', 'message' => 'A workspace id is required.'];
        $r = \AICliAgents\Services\WorkspaceReparentService::promote($ws);
        return isset($r['error']) ? ['status' => 'error', 'message' => (string)$r['error']] : $r;
    }

    /** WORKSPACE_REPARENT.md R8 to R10: move a top-level workspace under a parent (POST, CSRF). Fields: `id`, `parent`. */
    private static function moveWorkspaceUnder($id): array
    {
        $ws = (string)($id ?? $_REQUEST['id'] ?? '');
        $parent = (string)($_REQUEST['parent'] ?? '');
        if (!self::validWorkspaceId($ws) || !self::validWorkspaceId($parent)) return ['status' => 'error', 'message' => 'The workspace and the parent are required.'];
        $r = \AICliAgents\Services\WorkspaceReparentService::moveUnder($ws, $parent);
        return isset($r['error']) ? ['status' => 'error', 'message' => (string)$r['error']] : $r;
    }

    /**
     * AGENT_COMMAND_INJECTION.md R7, R8: a person removes one rule (POST, with the CSRF token like every
     * action). Fields: `id` (the workspace), `caller` (the workspace that may send) and `key` (the command).
     * No tool or CLI verb reaches this action.
     */
    private static function removeCommandRule($id): array
    {
        $ws = (string)($id ?? $_REQUEST['id'] ?? '');
        $caller = (string)($_REQUEST['caller'] ?? '');
        $key = (string)($_REQUEST['key'] ?? '');
        if (preg_match('/^[A-Za-z0-9_-]{1,128}$/D', $ws) !== 1 || preg_match('/^[A-Za-z0-9_-]{1,128}$/D', $caller) !== 1 || $key === '') {
            return ['status' => 'error', 'message' => 'The workspace, the caller and the command are required.'];
        }
        if (!\AICliAgents\Services\CommandApprovalService::removeRule($ws, $caller, $key)) {
            return ['status' => 'error', 'message' => 'That rule was not found, or it could not be removed.'];
        }
        return ['status' => 'ok', 'rules' => \AICliAgents\Services\CommandApprovalService::rules($ws)];
    }

    /** A person closes a reported run from the Activity tray. No agent tool or CLI verb calls this action. */
    private static function runWorkspaceAction(bool $alwaysClose): array
    {
        $opId = (string)($_REQUEST['opId'] ?? '');
        if (preg_match('/^runreport_([A-Za-z0-9]{6,32})$/D', $opId, $m) !== 1) {
            return ['status' => 'error', 'message' => 'This tray item does not name a script run.'];
        }
        return \AICliAgents\Services\AgentRunService::closeReportedRunFromTray($m[1], $alwaysClose);
    }

    /** Extend or close one time-limit period from the person-only Activity tray. */
    private static function runTimeLimitAction(bool $close): array
    {
        $opId = (string)($_REQUEST['opId'] ?? '');
        if (preg_match('/^runlimit_[A-Za-z0-9]{6,32}_([1-9][0-9]*)$/D', $opId) !== 1
            || preg_match('/^runlimit_([A-Za-z0-9]{6,32})_([1-9][0-9]*)$/D', $opId, $m) !== 1) {
            return ['status' => 'error', 'message' => 'This tray item does not name a time-limited script run.'];
        }
        $period = (int)$m[2];
        return $close
            ? \AICliAgents\Services\AgentRunService::closeTimeLimitedRunFromTray($m[1], $period)
            : \AICliAgents\Services\AgentRunService::extendTimeLimitFromTray($m[1], $period);
    }

    /** WORK_WHEN_STOPPED.md Q10 (#1600): a person takes one waiting task off the list. `mode` is its id. */
    private static function removeWaitingTask(): array
    {
        $id = (string)($_REQUEST['mode'] ?? '');
        if (preg_match('/^w[a-f0-9]{12}$/D', $id) !== 1) return ['status' => 'error', 'message' => 'This task is gone.'];
        if (!\AICliAgents\Services\WhenStoppedQueue::remove($id)) return ['status' => 'error', 'message' => 'This task runs now, or it is gone.'];
        \AICliAgents\Services\WhenStoppedQueue::processReady();
        return ['status' => 'ok', 'message' => 'The task is removed.'];
    }

    /** Q10: a person restarts the workspaces of an agent now, so that its waiting tasks run. */
    private static function restartForWaitingTasks(): array
    {
        if (preg_match('/^when_stopped_agent_([A-Za-z0-9][A-Za-z0-9_.-]{0,63})$/D', (string)($_REQUEST['opId'] ?? ''), $m) !== 1) return ['status' => 'error', 'message' => 'This line does not name an agent.'];
        $r = \AICliAgents\Services\AdminService::restartForTasksNow($m[1]);
        return isset($r['error']) ? ['status' => 'error', 'message' => str_replace(' The plugin asks again in a week.', '', (string)$r['error'])] : ['status' => 'ok', 'message' => 'The workspaces restart now.'];
    }
}
