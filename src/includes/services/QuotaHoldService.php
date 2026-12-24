<?php
/**
 * <module_context>
 *     <name>QuotaHoldService</name>
 *     <description>The hold of automatic input while an agent is at its usage limit (docs/specs/QUOTA_INJECTION_HOLD.md, issue #1210). It
 *     answers one question for the typing primitives of TmuxService: may this input reach the pane now? It keeps the small queue of
 *     inputs that have no durable source of their own, the mark of a reset probe that waits for its verdict, the drain after the
 *     limit clears, and the Activity tray line "N messages held until time".</description>
 *     <dependencies>QuotaDetectionService (activeLimit, detect, sendDecision), ConfigService (config, workspaces, scheduled map,
 *     workspace overrides), TmuxService (origin marker, pane capture), AdminService (the drain types through sendInput),
 *     AtomicWriteService, ActivityService, ProcessManager, SecretPaths.</dependencies>
 *     <constraints>The default origin of an input is automatic and is held. Only the origins person, probe and drain pass. The hold fails
 *     open: a quota state that cannot be read holds nothing. Only a person loosens the setting (the Settings page and the workspace
 *     dialog); no agent tool can. A queued text has already passed the checks of AdminService::sendInput and is never shown in the tray.</constraints>
 * </module_context>
 */

namespace AICliAgents\Services;

final class QuotaHoldService
{
    public const SETTING = 'quota_injection_hold';
    public const OVERRIDE = 'quotaHold';
    public const QUEUE_MAX = 20;
    public const QUEUE_EXPIRY_SECONDS = 172800;       // 48 hours
    public const VERDICT_TIMEOUT_SECONDS = 600;       // 10 minutes
    public const VERDICT_MIN_WAIT_SECONDS = 20;       // the agent needs a moment to answer the probe
    public const STUCK_PROBE_HOLD_SECONDS = 900;      // 15 minutes
    /** #1388: 'model-switch' is the model switch of an OpenCode 2 helper. It is the way out of a usage limit, so the hold lets it pass. */
    public const ORIGINS_THAT_PASS = ['person', 'probe', 'drain', 'model-switch'];
    public const MEMO_SECONDS = 3;
    public const DRAIN_MAX_TRIES = 5;

    /** @var array<string,array{at:int,value:?array}> */
    private static array $memo = [];

    /** @var callable|null Test seam: fn(string $agentId, string $workspaceId): ?array. Replaces the limit lookup. */
    public static $limitProbe = null;
    /** @var int|null Test seam: the current time. */
    public static ?int $now = null;
    /** @var callable|null Test seam: fn(string $workspaceId): bool. Replaces the "is running" check of the drain. */
    public static $runningProbe = null;
    /** @var callable|null Test seam: fn(string $workspaceId, string $text, bool $enter): array. Replaces the typing of the drain. */
    public static $drainSender = null;
    /** @var callable|null Test seam: fn(string $agentId, string $workspaceId): string. Replaces the pane capture of the verdict. */
    public static $paneCapture = null;
    /** @var list<string>|null Test spy: when an array, each gate call appends the origin it saw. */
    public static ?array $originSpy = null;
    /** @var callable|null Test seam: fn(string $workspaceId): void. Replaces the Relay wake of the drain. */
    public static $relayWaker = null;
    /** @var callable|null Test seam: fn(string $workspaceId, string $text): array. Replaces the Enter-only step of the drain. */
    public static $enterSender = null;

    private static function now(): int { return self::$now ?? time(); }

    private static function dir(): string { return SecretPaths::stateRoot() . '/quota-hold'; }

    // ------------------------------------------------------------------
    // The setting
    // ------------------------------------------------------------------

    /** Is the hold on for this workspace? The override of the workspace wins over the server default (default on). */
    public static function enabledFor(string $workspaceId): bool
    {
        try {
            $override = ConfigService::getWorkspaceOverrides($workspaceId)[self::OVERRIDE] ?? '';
            if ($override === 'on') return true;
            if ($override === 'off') return false;
            return (string)(ConfigService::getConfig()[self::SETTING] ?? '1') !== '0';
        } catch (\Throwable $e) {
            return true;
        }
    }

    // ------------------------------------------------------------------
    // The gate
    // ------------------------------------------------------------------

    /**
     * The one decision. Null: go ahead. Else a held answer with the reset time. Automatic input is held while the limit is active.
     * A person, the reset probe and the drain always pass.
     *
     * @return array{status:string,reason:string,reset_at:int,message:string}|null
     */
    public static function refusal(string $workspaceId, string $agentId): ?array
    {
        if (self::$originSpy !== null) self::$originSpy[] = TmuxService::injectionOrigin();
        if (in_array(TmuxService::injectionOrigin(), self::ORIGINS_THAT_PASS, true)) return null;
        if ($workspaceId === '' || $agentId === '') return null;
        if (!self::enabledFor($workspaceId)) return null;
        $limit = self::limitFor($workspaceId, $agentId);
        if ($limit === null) return null;
        $held = self::heldMap()[$workspaceId] ?? null;
        if ($held === null || !empty($held['woken'])) self::noteHeld($workspaceId);
        return [
            'status' => 'held_quota', 'reason' => 'quota-hold', 'reset_at' => (int)$limit['reset_at'],
            'message' => 'The agent is at its usage limit, so nothing is typed now. The input is kept until the limit clears.',
        ];
    }

    /**
     * Did a probe use up its occurrence? The scheduler counts an answer of ok and an answer of busy (the text was typed and the Enter
     * was not confirmed) as typed. Both start the wait for the verdict.
     *
     * @param array<string,mixed> $res
     */
    public static function probeConsumed(array $res): bool
    {
        return in_array((string)($res['status'] ?? ''), ['ok', 'busy'], true);
    }

    /** True while automatic input for this workspace is held (the setting is on and a limit applies). */
    public static function holdsNow(string $workspaceId, string $agentId): bool
    {
        return $workspaceId !== '' && $agentId !== '' && self::enabledFor($workspaceId) && self::limitFor($workspaceId, $agentId) !== null;
    }

    /**
     * The limit that applies to a workspace, or null. Scoped by agent and provider as the spawn refusal is. A reset time that has
     * passed still counts until the reset probe has shown that the limit is gone.
     *
     * @return array{reset_at:int,workspaceId:string}|null
     */
    public static function limitFor(string $workspaceId, string $agentId): ?array
    {
        $now = self::now();
        // The answer is kept for a few seconds in this process: a burst of automatic input asks many times. A test seam skips the memory.
        $key = $workspaceId . '|' . $agentId;
        if (self::$limitProbe === null && isset(self::$memo[$key]) && $now - self::$memo[$key]['at'] < self::MEMO_SECONDS) return self::$memo[$key]['value'];
        $value = self::limitForUncached($workspaceId, $agentId, $now);
        if (self::$limitProbe === null) self::$memo[$key] = ['at' => $now, 'value' => $value];
        return $value;
    }

    /** Forget the remembered answers (a change of the limit, the marks or the setting). */
    public static function resetMemo(): void { self::$memo = []; }

    /** @return array{reset_at:int,workspaceId:string}|null */
    private static function limitForUncached(string $workspaceId, string $agentId, int $now): ?array
    {
        try {
            if (self::$limitProbe !== null) {
                $probed = (self::$limitProbe)($agentId, $workspaceId);
                if ($probed !== null) return $probed;
            } else {
                if (!FeatureSwitches::enabled('quota')) return null;
                // #1388: the footer of an OpenCode 2 workspace shows the model it uses now. It comes first: the stored row of its
                // own Go limit names the Go provider, and a workspace switched to another provider (a free model) is not held.
                $model = $agentId === 'opencode2' ? self::footerProviderModel($workspaceId) : '';
                if ($model === '') $model = self::modelOf($workspaceId);
                $limit = QuotaDetectionService::activeLimit($agentId, $now, null, null, null, $model);
                if ($limit !== null) return $limit;
                $due = self::dueProbeLimit($agentId, $workspaceId, $now);
                if ($due !== null) return $due;
            }
            // A waiting probe holds every workspace of the same agent and provider, not only the one that was probed.
            foreach (self::marks() as $markedId => $mark) {
                if ((string)($mark['agent_id'] ?? '') !== $agentId) continue;
                if (!self::sameProvider($agentId, (string)$markedId, $workspaceId)) continue;
                return ['reset_at' => (int)($mark['reset_at'] ?? 0), 'workspaceId' => (string)$markedId];
            }
            return null;
        } catch (\Throwable $e) {
            self::noticeUnreadable();
            return null;      // fail open
        }
    }

    /** The model (or "provider/") that scopes an OpenCode style limit to the provider of this workspace. */
    /** @var callable|null fn(string $workspaceId): ?string. #1388: replaces the read of the OpenCode 2 footer. */
    public static $footerProbe = null;

    /** #1388: "<provider>/" for the model that the OpenCode 2 footer shows, or '' when it cannot be read or the provider is not known. */
    private static function footerProviderModel(string $workspaceId): string
    {
        try {
            $footer = self::$footerProbe !== null
                ? (self::$footerProbe)($workspaceId)
                : Opencode2ModelState::footerModel(TmuxService::plainPaneText(TmuxService::capturePaneRaw('opencode2', $workspaceId)));
        } catch (\Throwable $e) {
            return '';
        }
        $provider = $footer === null ? '' : Opencode2ModelState::footerProvider($footer);
        return $provider === '' ? '' : $provider . '/';
    }

    private static function modelOf(string $workspaceId): string
    {
        foreach ((ConfigService::getWorkspaces()['sessions'] ?? []) as $s) {
            if (!is_array($s) || (string)($s['id'] ?? '') !== $workspaceId) continue;
            $model = (string)($s['spawn']['model'] ?? '');
            if ($model !== '') return $model;
            $seen = (string)((self::readQuotaState()['sessions'][$workspaceId]['provider'] ?? ''));
            return $seen !== '' ? $seen . '/' : '';
        }
        return '';
    }

    /** Do two workspaces share one limit? Same agent is given. An OpenCode style agent has one quota for each provider. */
    private static function sameProvider(string $agentId, string $workspaceA, string $workspaceB): bool
    {
        if (!in_array($agentId, array_merge(QuotaDetectionService::OPENCODE_AGENTS, QuotaDetectionService::OPENCODE_GO_AGENTS), true)) return true;
        $a = QuotaDetectionService::providerOfModel(self::modelOf($workspaceA));
        $b = QuotaDetectionService::providerOfModel(self::modelOf($workspaceB));
        return $a === '' || $b === '' || $a === $b;
    }

    /** @return array<string,mixed> */
    private static function readQuotaState(): array
    {
        $f = SecretPaths::stateRoot() . '/quota-detection.json';
        $d = is_file($f) ? json_decode((string)@file_get_contents($f), true) : null;
        return is_array($d) ? $d : [];
    }

    /**
     * A quota-detect schedule of the same agent whose time has come but whose probe has not typed yet. It holds its own workspace
     * without a time limit. It holds sibling workspaces for STUCK_PROBE_HOLD_SECONDS, then lets them through and posts one notice.
     *
     * @return array{reset_at:int,workspaceId:string}|null
     */
    private static function dueProbeLimit(string $agentId, string $workspaceId, int $now): ?array
    {
        $ownDue = null;
        $agentOf = [];
        foreach ((ConfigService::getWorkspaces()['sessions'] ?? []) as $s) {
            if (is_array($s) && (string)($s['id'] ?? '') !== '') $agentOf[(string)$s['id']] = (string)($s['agentId'] ?? '');
        }
        foreach (ConfigService::getScheduledContinueMap() as $sid => $raw) {
            if (($agentOf[(string)$sid] ?? '') !== $agentId) continue;
            $entry = QuotaDetectionService::entryOfSource(ConfigService::normalizeScheduledEntries($raw, (string)$sid), 'quota-detect');
            if ($entry === null) continue;
            $at = (int)($entry['at'] ?? 0);
            if ((int)($entry['last_fired_at'] ?? 0) >= $at) continue;
            if (!self::sameProvider($agentId, (string)$sid, $workspaceId)) continue;
            if ($now - $at >= self::STUCK_PROBE_HOLD_SECONDS) {
                self::stuckProbeNotice((string)$sid, $agentId, $entry);
                if ((string)$sid === $workspaceId) $ownDue = ['reset_at' => $at, 'workspaceId' => (string)$sid];
                continue;
            }
            return ['reset_at' => $at, 'workspaceId' => (string)$sid];
        }
        return $ownDue;
    }

    /** Tell the person once when a due reset check stays un-fired. */
    private static function stuckProbeNotice(string $workspaceId, string $agentId, array $entry): void
    {
        try {
            if (defined('AICLI_TEST_TMP') && getenv('AICLI_ACTIVITY_DIR') === false) return;
            $entryId = (string)($entry['id'] ?? '');
            if ($entryId === '') $entryId = (string)((int)($entry['at'] ?? 0));
            $id = 'quota_hold_stuck_' . substr(sha1($workspaceId . '|' . $entryId), 0, 24);
            if (ActivityService::get($id) !== null) return;
            $agents = AgentRegistry::getDefaultAgents();
            $agentLabel = trim((string)($agents[$agentId]['name'] ?? ''));
            if ($agentLabel === '') $agentLabel = $agentId;
            $minutes = intdiv(self::STUCK_PROBE_HOLD_SECONDS, 60);
            ActivityService::register($id, 'system', 'Usage-limit reset check is delayed', [
                'meta' => ['kind' => 'record', 'workspaceId' => $workspaceId, 'problem' => true],
            ]);
            ActivityService::finish($id, self::workspaceName($workspaceId) . ': its usage-limit reset check has not run for '
                . $minutes . ' minutes, so other ' . $agentLabel . ' workspaces no longer wait for it. Open that workspace to see why.');
        } catch (\Throwable $e) { /* best effort */ }
    }

    private static function noticeUnreadable(): void
    {
        try {
            if (defined('AICLI_TEST_TMP') && getenv('AICLI_ACTIVITY_DIR') === false) return;   // a test with no sandbox must not write to the live tray
            $id = 'quota_hold_unreadable';
            $mark = self::dir() . '/unreadable.mark';
            if (is_file($mark) && self::now() - (int)@filemtime($mark) < 3600) return;      // one notice for each hour
            @mkdir(self::dir(), 0755, true);
            @touch($mark, self::now());
            ActivityService::register($id, 'system', 'Usage limit hold is off for now', ['meta' => ['kind' => 'record', 'problem' => true]]);
            ActivityService::finish($id, 'The usage limit state could not be read, so no input is held until it can be read.');
        } catch (\Throwable $e) { /* best effort */ }
    }

    // ------------------------------------------------------------------
    // The probe mark and the verdict
    // ------------------------------------------------------------------

    private static function markFile(): string { return self::dir() . '/probes.json'; }

    /** @return array<string,array<string,mixed>> */
    private static function marks(): array
    {
        $d = is_file(self::markFile()) ? json_decode((string)@file_get_contents(self::markFile()), true) : null;
        return is_array($d) ? $d : [];
    }

    /** @return array<string,mixed>|null */
    public static function probeMark(string $workspaceId): ?array
    {
        $m = self::marks()[$workspaceId] ?? null;
        return is_array($m) ? $m : null;
    }

    private static function saveMarks(array $marks): void
    {
        @mkdir(self::dir(), 0755, true);
        AtomicWriteService::writeJson(self::markFile(), $marks);
    }

    /** The reset probe typed: the limit stays held until the verdict. */
    public static function markProbe(string $workspaceId, string $agentId, int $resetAt): void
    {
        $marks = self::marks();
        $marks[$workspaceId] = ['agent_id' => $agentId, 'reset_at' => $resetAt, 'probe_at' => self::now()];
        self::saveMarks($marks);
        self::resetMemo();
    }

    public static function clearProbe(string $workspaceId): void
    {
        $marks = self::marks();
        if (!isset($marks[$workspaceId])) return;
        unset($marks[$workspaceId]);
        self::saveMarks($marks);
        self::resetMemo();
    }

    /**
     * What the pane shows after a probe. Pure. 'limited' = a new reset time ahead. 'clear' = the limit is gone. 'undecided' = wait.
     */
    public static function verdict(string $agentId, string $raw, int $probeAt, int $now, ?array $storedRow = null): string
    {
        if ($now - $probeAt < self::VERDICT_MIN_WAIT_SECONDS) return 'undecided';
        if (trim($raw) === '') return 'undecided';      // an empty or unreadable pane says nothing
        $d = QuotaDetectionService::detect($agentId, $raw, $now);
        if ($d !== null && $storedRow !== null) $d = QuotaDetectionService::keepStoredReset($d, $storedRow);
        if ($d !== null && (int)($d['at'] ?? 0) > $now) return 'limited';
        $entry = ['source' => 'quota-detect'];
        if (QuotaDetectionService::hasSendDecision($agentId, $entry)) {
            return QuotaDetectionService::sendDecision($agentId, $raw, $entry, $now) === 'clear' ? 'clear' : 'undecided';
        }
        return 'clear';
    }

    /**
     * After a quota poll: give each waiting probe its verdict. A new limit keeps the hold (the poll has made a new schedule). A clear
     * pane ends it. No verdict in 10 minutes ends it with a tray notice.
     */
    public static function judgeProbes(): void
    {
        foreach (self::marks() as $wsId => $mark) {
            $agentId = (string)($mark['agent_id'] ?? '');
            $probeAt = (int)($mark['probe_at'] ?? 0);
            $now = self::now();
            $running = self::$runningProbe !== null ? (self::$runningProbe)((string)$wsId) : ProcessManager::isRunning((string)$wsId);
            $v = 'undecided';
            $raw = '';
            if ($running) {
                $raw = self::$paneCapture !== null ? (string)(self::$paneCapture)($agentId, (string)$wsId) : TmuxService::capturePaneRaw($agentId, (string)$wsId);
                $stateRow = self::readQuotaState()['sessions'][(string)$wsId] ?? null;
                if (is_array($stateRow)) $stateRow['typed_at'] = self::lastTyped((string)$wsId);
                $v = self::verdict($agentId, $raw, $probeAt, $now, is_array($stateRow) ? $stateRow : null);
            }
            if ($v === 'limited') {
                // The agent answered the probe with a new reset time. Keep the limit through a new schedule, so the hold has no gap.
                self::scheduleAgain((string)$wsId, $agentId, $raw, $now);
                self::clearProbe((string)$wsId);
            } elseif ($v === 'clear') {
                self::clearProbe((string)$wsId);
            } elseif ($now - $probeAt >= self::VERDICT_TIMEOUT_SECONDS) {
                self::clearProbe((string)$wsId);
                self::timeoutNotice((string)$wsId);
            }
        }
    }

    private static function scheduleAgain(string $workspaceId, string $agentId, string $raw, int $now): void
    {
        try {
            if (QuotaDetectionService::entryOfSource(ConfigService::normalizeScheduledEntries(ConfigService::getScheduledContinueMap()[$workspaceId] ?? [], $workspaceId), 'quota-detect') !== null) return;
            $d = QuotaDetectionService::detect($agentId, $raw, $now);
            if ($d !== null) {
                $stateRow = self::readQuotaState()['sessions'][$workspaceId] ?? null;
                if (is_array($stateRow)) { $stateRow['typed_at'] = self::lastTyped($workspaceId); $d = QuotaDetectionService::keepStoredReset($d, $stateRow); }
            }
            if ($d !== null && (int)($d['at'] ?? 0) > $now) {
                AdminService::setScheduledContinue($workspaceId, (int)$d['at'], 'none', (string)($d['reason'] ?? 'Quota reset detected.'), 'quota-detect');
            }
        } catch (\Throwable $e) { /* the next poll schedules it */ }
    }

    private static function timeoutNotice(string $workspaceId): void
    {
        try {
            $id = 'quota_hold_verdict_' . preg_replace('/[^A-Za-z0-9]/', '', $workspaceId);
            ActivityService::register($id, 'system', 'Usage limit check did not finish', ['meta' => ['kind' => 'record', 'workspaceId' => $workspaceId, 'problem' => true]]);
            ActivityService::finish($id, self::workspaceName($workspaceId) . ' · the check did not finish; held messages are delivered now.');
        } catch (\Throwable $e) { /* best effort */ }
    }

    // ------------------------------------------------------------------
    // The queue (an input with no durable source)
    // ------------------------------------------------------------------

    private static function queueFile(string $workspaceId): string
    {
        return self::dir() . '/queue-' . preg_replace('/[^A-Za-z0-9_-]/', '', $workspaceId) . '.json';
    }

    /** @return list<array<string,mixed>> */
    public static function queueItems(string $workspaceId): array
    {
        $f = self::queueFile($workspaceId);
        $d = is_file($f) ? json_decode((string)@file_get_contents($f), true) : null;
        return is_array($d) && is_array($d['items'] ?? null) ? array_values($d['items']) : [];
    }

    /** @param list<array<string,mixed>> $items */
    private static function saveQueue(string $workspaceId, array $items): void
    {
        $f = self::queueFile($workspaceId);
        if ($items === []) { @unlink($f); return; }
        @mkdir(self::dir(), 0755, true);
        AtomicWriteService::writeJson($f, ['schema' => 1, 'items' => array_values($items)]);
    }

    /** Run a change of the queue under a non-blocking lock with a deadline. */
    private static function withQueueLock(callable $work)
    {
        @mkdir(self::dir(), 0755, true);
        $fh = @fopen(self::dir() . '/queue.lock', 'c');
        if ($fh === false) return $work();
        try {
            $deadline = microtime(true) + 2.0;
            while (!@flock($fh, LOCK_EX | LOCK_NB)) {
                if (microtime(true) >= $deadline) return $work();     // a stuck holder does not stop the work
                usleep(20000);
            }
            return $work();
        } finally {
            @flock($fh, LOCK_UN);
            @fclose($fh);
        }
    }

    /**
     * Keep an input for later. At more than QUEUE_MAX items the oldest is dropped and the tray says so.
     *
     * $ref (optional) says which stored thing the text is about, for example a Notebook comment
     * (docs/specs/NOTEBOOK_COMMENT_DELIVERY.md). The drain tells the owner of the ref when the text was typed (sent)
     * and when the item was dropped (failed), so the person sees the truth.
     *
     * $about is the subject of the record of the notice (TmuxService::asNotice). An item keeps it, and the drain gives it back, so a
     * held notice has the same kind when it is typed at last. Without $about the item takes the subject of the context, if there is one.
     *
     * @param array<string,mixed>|null $ref
     * @param array<string,mixed>|null $about
     * @return array{queued:bool,count:int}
     */
    public static function enqueue(string $workspaceId, string $text, bool $enter, string $source, string $actor = '', ?array $ref = null, bool $pasted = false, ?array $about = null): array
    {
        $about = $about ?? TmuxService::currentNoticeAbout();
        $droppedItems = [];
        // The queue is a file on disk: the text goes through the redaction of the plugin first, like every text that is stored.
        try { $text = RedactionService::redact($text); } catch (\Throwable $e) { /* the text was checked by sendInput already */ }
        $count = self::withQueueLock(function () use ($workspaceId, $text, $enter, $source, $actor, $ref, $pasted, $about, &$droppedItems): int {
            $items = self::queueItems($workspaceId);
            $item = ['id' => bin2hex(random_bytes(6)), 'text' => $text, 'enter' => $enter, 'source' => $source, 'actor' => $actor, 'queued_at' => self::now()];
            if ($ref !== null) $item['ref'] = $ref;
            if ($about !== null) $item['about'] = $about;
            // pasted: the text is already on the input line of the pane (sendInput said pasted_unsent). The drain sends Enter only.
            if ($pasted) $item['pasted'] = true;
            $items[] = $item;
            while (count($items) > self::QUEUE_MAX) { $droppedItems[] = array_shift($items); }
            self::saveQueue($workspaceId, $items);
            return count($items);
        });
        if ($droppedItems !== []) {
            self::droppedNotice($workspaceId, count($droppedItems), 'the queue is full');
            foreach ($droppedItems as $d) self::tellRef($d, 'failed', 'the list of waiting messages was full');
        }
        return ['queued' => true, 'count' => (int)$count];
    }

    /**
     * Tell the owner of an item's ref that the item was typed (sent) or dropped (failed). Best effort: a fault here never stops the drain.
     * @param array<string,mixed> $item
     */
    private static function tellRef(array $item, string $state, string $reason = ''): bool
    {
        if (!is_array($item['ref'] ?? null)) return true;
        try {
            $ok = NotebookCommentDelivery::mark($item['ref'], $state, $reason);
        } catch (\Throwable $e) {
            $ok = false;
        }
        if (!$ok && function_exists('aicli_log')) {
            aicli_log('The delivery record of a queued Notebook comment could not be set to ' . $state . ' (the item stays or is dropped, the reconcile covers it).', defined('AICLI_LOG_WARN') ? AICLI_LOG_WARN : 1, 'QuotaHoldService');
        }
        return $ok;
    }

    /** The reason shown to the person for an item that was dropped after too many failed tries. */
    private static function dropReason(array $item): string
    {
        if (!empty($item['pasted'])) return "The text was typed but sending it could not be confirmed. Check the agent's screen before you send it again.";
        return 'the agent did not accept it after ' . self::DRAIN_MAX_TRIES . ' tries';
    }

    /** Clock for the callers that keep their own records of the queue (the same clock as the queue). */
    public static function clock(): int { return self::now(); }

    /** The text of this item went into the pane; only the note to its ref is missing. */
    private static function markTyped(string $workspaceId, string $itemId): void
    {
        self::withQueueLock(function () use ($workspaceId, $itemId): void {
            $items = self::queueItems($workspaceId);
            foreach ($items as &$i) {
                if ((string)($i['id'] ?? '') === $itemId) $i['typed'] = true;
            }
            unset($i);
            self::saveQueue($workspaceId, $items);
        });
    }

    /** Every ref key that a queue holds now. @return array<string,true> */
    private static function queuedRefKeys(): array
    {
        $keys = [];
        foreach (glob(self::dir() . '/queue-*.json') ?: [] as $f) {
            $d = json_decode((string)@file_get_contents($f), true);
            foreach ((is_array($d['items'] ?? null) ? $d['items'] : []) as $i) {
                if (is_array($i['ref'] ?? null)) $keys[NotebookCommentDelivery::keyOf($i['ref'])] = true;
            }
        }
        return $keys;
    }

    /** Comments that wait with no item in any queue turn to failed, at most once in 10 minutes (NOTEBOOK_COMMENT_DELIVERY.md). */
    private static function reconcileComments(): void
    {
        try {
            NotebookCommentDelivery::reconcile(self::now(), static fn(): array => self::queuedRefKeys());
        } catch (\Throwable $e) { /* advisory */ }
    }

    private static function droppedNotice(string $workspaceId, int $n, string $why): void
    {
        try {
            // #1313: one row for each workspace, with the total of the messages dropped in the last 10 minutes.
            $id = 'quota_hold_dropped_' . preg_replace('/[^A-Za-z0-9]/', '', $workspaceId);
            TrayGrouping::within($id, 600, function (array $g) use ($id, $workspaceId, $n, $why): void {
                $total = $n + (int)($g['prior']['meta']['dropped'] ?? 0);
                // meta.dropped is the running total of the row; meta.thisCall is what this one call dropped (the ledger event keeps it).
                ActivityService::register($id, 'system', 'Held messages dropped', ['meta' => ['kind' => 'record', 'workspaceId' => $workspaceId, 'problem' => true,
                    'dropped' => $total, 'thisCall' => ['dropped' => $n, 'why' => $why]] + TrayGrouping::stamp($g['count'], $g['now'], 600)]);
                ActivityService::finish($id, self::workspaceName($workspaceId) . ' · ' . $total . ' held ' . ($total === 1 ? 'message was' : 'messages were') . ' dropped (' . $why . ').');
            });
        } catch (\Throwable $e) { /* best effort */ }
    }

    private static function workspaceName(string $workspaceId): string
    {
        foreach ((ConfigService::getWorkspaces()['sessions'] ?? []) as $s) {
            if (is_array($s) && (string)($s['id'] ?? '') === $workspaceId) {
                $n = trim((string)($s['name'] ?? ''));
                return $n !== '' ? $n : $workspaceId;
            }
        }
        return $workspaceId;
    }

    // ------------------------------------------------------------------
    // The drain and the tray
    // ------------------------------------------------------------------

    /**
     * One tick: judge the probes, then deliver at most one queued item for each workspace whose limit is clear, then wake the Relay.
     * It stops for a workspace as soon as the limit returns. Safe to call often.
     *
     * $drainOnly (quota detection is switched off, NOTEBOOK_COMMENT_DELIVERY.md R7): only the queue is delivered. The probes and the
     * Relay wake belong to the usage-limit hold and are skipped. The plugin cannot see a usage limit then, so "delivered" means typed.
     */
    public static function drainTick(bool $drainOnly = false): void
    {
        if (!$drainOnly) self::judgeProbes();
        self::reconcileComments();
        $files = glob(self::dir() . '/queue-*.json') ?: [];
        $workspaces = [];
        foreach ((ConfigService::getWorkspaces()['sessions'] ?? []) as $s) {
            if (is_array($s) && (string)($s['id'] ?? '') !== '') $workspaces[(string)$s['id']] = $s;
        }
        // An empty list of workspaces is a read that failed or a state that is not ready, not proof that every workspace is gone.
        // Nothing is sent or deleted then. A queue of a workspace that is not in the list waits for its 48 hours (expire) and is never deleted here.
        if ($workspaces === []) { self::refreshTray(); return; }
        foreach ($files as $f) {
            $wsId = (string)preg_replace('/^queue-|\.json$/D', '', basename($f));
            self::expire($wsId);
            $rec = $workspaces[$wsId] ?? null;
            if ($rec === null) continue;
            $items = self::queueItems($wsId);
            if ($items === []) continue;
            $running = self::$runningProbe !== null ? (self::$runningProbe)($wsId) : ProcessManager::isRunning($wsId);
            if (!$running) continue;
            $agentId = (string)($rec['agentId'] ?? '');
            // The limit may be back since the last tick: check again before each item.
            if (self::enabledFor($wsId) && self::limitFor($wsId, $agentId) !== null) continue;
            $item = $items[0];
            // The text was typed on an earlier tick but the owner of its ref could not be told. Tell it again. Never type twice.
            if (!empty($item['typed'])) {
                if (self::tellRef($item, 'sent')) self::removeItem($wsId, (string)$item['id']);
                continue;
            }
            // An item that was pasted but not sent gets its Enter only. Pasting it again would type the text twice.
            if (!empty($item['pasted'])) {
                $res = self::$enterSender !== null
                    ? (self::$enterSender)($wsId, (string)$item['text'])
                    : self::enterOnly($agentId, $wsId, (string)$item['text']);
                if (!empty($res['gone'])) {
                    $tries = self::countFailure($wsId, (string)$item['id']);
                    if ($tries >= self::DRAIN_MAX_TRIES) {
                        self::droppedNotice($wsId, 1, 'it could not be typed after ' . self::DRAIN_MAX_TRIES . ' tries');
                        self::tellRef($item, 'failed', self::dropReason($item));
                        self::removeItem($wsId, (string)$item['id']);
                    } else {
                        self::clearPasted($wsId, (string)$item['id']);
                    }
                    continue;
                }
            } else {
                $res = self::$drainSender !== null
                    ? (self::$drainSender)($wsId, (string)$item['text'], !empty($item['enter']))
                    : self::sendQueuedItem($wsId, $item);
                if (!empty($res['pasted'])) { self::markPasted($wsId, (string)$item['id']); continue; }
            }
            $failed = isset($res['error']) && strpos((string)$res['error'], 'too recently') === false && strpos((string)$res['error'], 'not running') === false;
            if (!empty($res['delivered'])) {
                // Tell the owner first and remove the item only when it knew. If it did not, keep the item marked typed: the next tick tells again and never types twice.
                if (self::tellRef($item, 'sent')) self::removeItem($wsId, (string)$item['id']);
                else self::markTyped($wsId, (string)$item['id']);
            } elseif ($failed) {
                // An item is dropped only after DRAIN_MAX_TRIES failed tries, so one bad item never blocks the rest and a short fault loses nothing.
                $tries = self::countFailure($wsId, (string)$item['id']);
                if ($tries >= self::DRAIN_MAX_TRIES) {
                    self::droppedNotice($wsId, 1, 'it could not be typed after ' . self::DRAIN_MAX_TRIES . ' tries');
                    self::tellRef($item, 'failed', self::dropReason($item));
                    self::removeItem($wsId, (string)$item['id']);
                }
            }
        }
        // After the queue is empty, one Relay wake for each workspace that has pending Relay input.
        foreach ($drainOnly ? [] : $workspaces as $wsId => $rec) {
            if (self::queueItems($wsId) !== []) continue;
            $agentId = (string)($rec['agentId'] ?? '');
            if ($agentId === '' || !self::wasHeld($wsId) || !empty(self::heldMap()[$wsId]['woken'])) continue;
            if (self::enabledFor($wsId) && self::limitFor($wsId, $agentId) !== null) continue;
            // The wake counts as done only when the Relay took it (or nothing was waiting). A busy pane gets another try on a later tick.
            if (self::wakeRelay($wsId, $agentId)) self::markWoken($wsId);
        }
        self::refreshTray();
    }

    private static function heldFile(): string { return self::dir() . '/held.json'; }

    /** @return array<string,array<string,mixed>> */
    private static function heldMap(): array
    {
        $d = is_file(self::heldFile()) ? json_decode((string)@file_get_contents(self::heldFile()), true) : null;
        return is_array($d) ? $d : [];
    }

    private static function wasHeld(string $workspaceId): bool { return isset(self::heldMap()[$workspaceId]); }

    private static function forgetHeld(string $workspaceId): void
    {
        self::withQueueLock(static function () use ($workspaceId): void {
            $m = self::heldMap();
            if (!isset($m[$workspaceId])) return;
            unset($m[$workspaceId]);
            @mkdir(self::dir(), 0755, true);
            AtomicWriteService::writeJson(self::heldFile(), $m);
        });
    }

    private static function typedFile(): string { return self::dir() . '/typed.json'; }

    /** Input was typed into this pane by the plugin (a paste or a key). A redraw or a resize types nothing and never calls this. */
    public static function noteTyped(string $workspaceId): void
    {
        try {
            self::withQueueLock(static function () use ($workspaceId): void {
                $d = is_file(self::typedFile()) ? json_decode((string)@file_get_contents(self::typedFile()), true) : null;
                $d = is_array($d) ? $d : [];
                $d[$workspaceId] = self::now();
                @mkdir(self::dir(), 0755, true);
                AtomicWriteService::writeJson(self::typedFile(), $d);
            });
        } catch (\Throwable $e) { /* advisory */ }
    }

    /** When the plugin last typed into this pane, or 0. */
    public static function lastTyped(string $workspaceId): int
    {
        $d = is_file(self::typedFile()) ? json_decode((string)@file_get_contents(self::typedFile()), true) : null;
        return is_array($d) ? (int)($d[$workspaceId] ?? 0) : 0;
    }

    /** Remember that this workspace had input held, so the Relay wake follows the clear. */
    public static function noteHeld(string $workspaceId): void
    {
        // This also clears the 'woken' flag of an earlier hold: a second limit needs its own Relay wake.
        self::withQueueLock(static function () use ($workspaceId): void {
            $m = self::heldMap();
            $m[$workspaceId] = ['since' => $m[$workspaceId]['since'] ?? self::now()];
            @mkdir(self::dir(), 0755, true);
            AtomicWriteService::writeJson(self::heldFile(), $m);
        });
    }

    private static function markWoken(string $workspaceId): void
    {
        self::withQueueLock(static function () use ($workspaceId): void {
            $m = self::heldMap();
            if (!isset($m[$workspaceId])) return;
            $m[$workspaceId]['woken'] = true;
            AtomicWriteService::writeJson(self::heldFile(), $m);
        });
    }

    /** @return bool true when the Relay took the wake or had nothing waiting; false means try again on a later tick */
    private static function wakeRelay(string $workspaceId, string $agentId): bool
    {
        if (self::$relayWaker !== null) return (self::$relayWaker)($workspaceId) !== false;
        try {
            $done = true;
            $direct = TmuxService::drainPendingRelay($agentId, $workspaceId);
            if (!in_array((string)($direct['status'] ?? ''), ['ok', 'empty'], true)) $done = false;
            $status = AgentRelayService::actorStatus($workspaceId);
            foreach ((array)($status['topics'] ?? []) as $topic) {
                $r = AgentRelayService::notifyActorSession($workspaceId, (string)$topic);
                if ((string)($r['status'] ?? '') !== 'ok') $done = false;
            }
            return $done;
        } catch (\Throwable $e) {
            return false;     // the next tick tries again
        }
    }

    /**
     * Type one waiting item. The item gives back the subject that it kept, so the record of the typed notice has its first kind.
     * @param array<string,mixed> $item
     * @return array<string,mixed>
     */
    private static function sendQueuedItem(string $workspaceId, array $item): array
    {
        $about = is_array($item['about'] ?? null) ? $item['about'] : null;
        $send = static fn(): array => AdminService::sendInput($workspaceId, (string)$item['text'], !empty($item['enter']), false, false, false, '', false, false, true);
        return TmuxService::asOrigin('drain', $about !== null ? static fn(): array => TmuxService::asNotice($about, $send) : $send);
    }

    /**
     * The Enter-only step: the same readiness gate as a paste, then a check that the text of the item is still on the input line.
     * @return array<string,mixed> delivered, deferred (not ready), gone (the text is not on the line: paste it again) or error
     */
    private static function enterOnly(string $agentId, string $workspaceId, string $text): array
    {
        $r = TmuxService::asOrigin('drain', static fn(): array => TmuxService::submitQueuedText($agentId, $workspaceId, $text));
        switch ((string)($r['status'] ?? '')) {
            case 'ok': return ['delivered' => true];
            case 'gone': return ['delivered' => false, 'gone' => true];
            case 'deferred': return ['delivered' => false, 'deferred' => true];
            default: return ['error' => (string)($r['message'] ?? 'The Enter could not be sent.')];
        }
    }

    private static function clearPasted(string $workspaceId, string $itemId): void
    {
        self::withQueueLock(function () use ($workspaceId, $itemId): void {
            $items = self::queueItems($workspaceId);
            foreach ($items as &$i) {
                if ((string)($i['id'] ?? '') === $itemId) unset($i['pasted']);
            }
            unset($i);
            self::saveQueue($workspaceId, $items);
        });
    }

    /** The text of this item is in the input box and only the Enter is missing. */
    private static function markPasted(string $workspaceId, string $itemId): void
    {
        self::withQueueLock(function () use ($workspaceId, $itemId): void {
            $items = self::queueItems($workspaceId);
            foreach ($items as &$i) {
                if ((string)($i['id'] ?? '') === $itemId) $i['pasted'] = true;
            }
            unset($i);
            self::saveQueue($workspaceId, $items);
        });
    }

    private static function removeItem(string $workspaceId, string $itemId): void
    {
        self::withQueueLock(function () use ($workspaceId, $itemId): void {
            $left = array_values(array_filter(self::queueItems($workspaceId), static fn(array $i): bool => (string)($i['id'] ?? '') !== $itemId));
            self::saveQueue($workspaceId, $left);
        });
    }

    /** Count one failed try of an item and return the count so far. */
    private static function countFailure(string $workspaceId, string $itemId): int
    {
        $n = 0;
        self::withQueueLock(function () use ($workspaceId, $itemId, &$n): void {
            $items = self::queueItems($workspaceId);
            foreach ($items as &$i) {
                if ((string)($i['id'] ?? '') === $itemId) { $i['tries'] = (int)($i['tries'] ?? 0) + 1; $n = (int)$i['tries']; }
            }
            unset($i);
            self::saveQueue($workspaceId, $items);
        });
        return $n;
    }

    private static function expire(string $workspaceId): void
    {
        $gone = [];
        foreach (self::queueItems($workspaceId) as $i) {
            if (self::now() - (int)($i['queued_at'] ?? 0) >= self::QUEUE_EXPIRY_SECONDS) $gone[] = $i;
        }
        if ($gone === []) return;
        // Tell the owners first, then remove. An item whose owner could not be told is still removed (it is 48 hours old); the reconcile covers it.
        foreach ($gone as $i) self::tellRef($i, 'failed', 'the agent did not take it within 48 hours');
        $ids = array_map(static fn(array $i): string => (string)($i['id'] ?? ''), $gone);
        self::withQueueLock(function () use ($workspaceId, $ids): void {
            self::saveQueue($workspaceId, array_values(array_filter(self::queueItems($workspaceId), static fn(array $i): bool => !in_array((string)($i['id'] ?? ''), $ids, true))));
        });
        self::droppedNotice($workspaceId, count($gone), 'older than 48 hours');
    }

    /** The count of held items of a workspace: the queue plus pending Relay input. */
    public static function heldCount(string $workspaceId): int
    {
        $n = count(self::queueItems($workspaceId));
        try {
            $n += TmuxService::pendingRelaySenderCount($workspaceId);
        } catch (\Throwable $e) { /* count what is known */ }
        return $n;
    }

    /** One tray record for each workspace with held input: "N messages held until <time>". */
    public static function refreshTray(): void
    {
        try {
            foreach ((ConfigService::getWorkspaces()['sessions'] ?? []) as $s) {
                if (!is_array($s)) continue;
                $wsId = (string)($s['id'] ?? '');
                if ($wsId === '') continue;
                $id = 'quota_hold_' . preg_replace('/[^A-Za-z0-9]/', '', $wsId);
                $n = self::heldCount($wsId);
                $limit = ($n > 0 && self::enabledFor($wsId)) ? self::limitFor($wsId, (string)($s['agentId'] ?? '')) : null;
                if ($limit !== null) {
                    $text = self::trayText(self::workspaceName($wsId), $n, (int)$limit['reset_at']);
                    if ((string)(self::trayCache()[$id] ?? '') === $text) continue;
                    self::trayCacheSet($id, $text);
                    ActivityService::register($id, 'system', 'Messages held at the usage limit', ['meta' => ['kind' => 'record', 'workspaceId' => $wsId]]);
                    ActivityService::finish($id, $text);
                } elseif ($n === 0 && self::wasHeld($wsId) && !empty(self::heldMap()[$wsId]['woken']) && self::limitFor($wsId, (string)($s['agentId'] ?? '')) === null) {
                    ActivityService::register($id, 'system', 'Held messages delivered', ['meta' => ['kind' => 'record', 'workspaceId' => $wsId]]);
                    ActivityService::finish($id, self::workspaceName($wsId) . ' · the held messages were delivered');
                    self::trayCacheSet($id, '');
                    self::forgetHeld($wsId);
                }
            }
        } catch (\Throwable $e) { /* the tray is advisory */ }
    }

    /** @return array<string,string> the last text written for each tray record, so an unchanged text is not written again */
    private static function trayCache(): array
    {
        $f = self::dir() . '/tray.json';
        $d = is_file($f) ? json_decode((string)@file_get_contents($f), true) : null;
        return is_array($d) ? $d : [];
    }

    private static function trayCacheSet(string $id, string $text): void
    {
        $c = self::trayCache();
        $c[$id] = $text;
        @mkdir(self::dir(), 0755, true);
        AtomicWriteService::writeJson(self::dir() . '/tray.json', $c);
    }

    /** The words of the tray record. Pure. */
    public static function trayText(string $workspaceName, int $count, int $resetAt): string
    {
        $when = $resetAt > 0 ? date('g:i A', $resetAt) : 'the usage limit clears';
        return $workspaceName . ' · ' . $count . ' ' . ($count === 1 ? 'message' : 'messages') . ' held until ' . $when;
    }
}
