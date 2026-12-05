<?php

declare(strict_types=1);

namespace AICliAgents\Services;

/**
 * SCHEDULED_CONTINUE.md / Forgejo #288.
 *
 * The browser can only see the selected terminal. The supervisor uses this
 * service to inspect the bounded tail of every live session, so a quota reset
 * in one workspace can schedule the other running sessions for the same agent
 * too. Only parsed metadata and a short fingerprint are persisted; terminal
 * output is never written to the state file.
 */
final class QuotaDetectionService
{
    public const POLL_INTERVAL_SECONDS = 30;
    public const CODEX_FALLBACK_SECONDS = 5 * 60 * 60;
    /** #1222: the Continue is planned this long after the printed reset time, so Codex has reset when it arrives. */
    public const CODEX_MARGIN_SECONDS = 100;
    /** #1222: a time-only reset that passed less than this long ago means "now", not "tomorrow". */
    public const CODEX_JUST_PASSED_SECONDS = 600;
    /** #1222: a limit that shows again this soon after a quota Continue was fired is retried, not rolled to the next day. */
    public const CODEX_RETRY_WINDOW_SECONDS = 900;
    /** #1222: at most this many quota Continues in one run of retries; the wait doubles each time (margin, 2x, 4x). */
    public const CODEX_RETRY_MAX = 3;    /** The state file: under the state root (the sandbox under test). */
    private static function statePath(): string { return SecretPaths::stateRoot() . '/quota-detection.json'; }

    private const CODEX_QUOTA_MESSAGE = '~(?:you(?:\'|’)?ve\s+hit\s+your\s+usage\s+limit|usage\s+limit(?:\s+(?:reached|exceeded)\b|(?=\s*(?:[.!?]|$)))|quota\s+(?:reached|exceeded)\b)~iu';
    private const CODEX_CLOCK_RESET = '~(?:try\s+again|reset|resets)\s+(?:at\s+)?(\d{1,2})(?::(\d{2}))?\s*([ap])\.?m\.?(?:\s+\(([^)]+)\))?~iu';
    private const CODEX_DATE_RESET = '~(?:try\s+again|reset|resets)\s+(?:at\s+)?([A-Z][a-z]{2})[a-z]{0,6}\.?\s+(\d{1,2})(?:st|nd|rd|th)?,?(?:\s+(20\d{2}))?,?\s*(?:at\s+)?(\d{1,2})(?::(\d{2}))?\s*([ap])\.?m\.?(?:\s+\(([^)]+)\))?~iu';
    private const CLAUDE_RESET = '~You\'ve\s+hit\s+your\s+weekly\s+limit\s*·\s*resets\s+([A-Z][a-z]{2})\s+(\d{1,2}),\s*(\d{1,2})(?::(\d{2}))?\s*([ap])m\s+\(([^)]+)\)~iu';
    // A reset with a time but no date ("resets 5am (Australia/Sydney)"): the next 5am in that zone.
    private const CLAUDE_CLOCK_RESET = '~You(?:\'|’)?ve\s+hit\s+your\s+(?:weekly\s+)?limit\s*·\s*resets\s+(\d{1,2})(?::(\d{2}))?\s*([ap])m(?:\s+\(([^)]+)\))?~iu';
    private const CLAUDE_NATIVE_WAIT = '~Claude\s+Code\s+will\s+continue\s+automatically\s+at\s+([A-Z][a-z]{2})\s+(\d{1,2}),\s*(\d{1,2})(?::(\d{2}))?\s*([ap])m(?:\s+\(([^)]+)\))?~iu';
    private const CLAUDE_NATIVE_CANCELLED = '~Automatic\s+continue\s+cancelled~iu';

    private const MUSE_STOP = '~(?:This\s+turn\s+stopped\s+because\s+your\s+usage\s+limit\s+was\s+reached\.|Usage\s+exhausted(?:\s+\(last\s+reported\))?)~iu';
    private const MUSE_CLOCK_RESET = '~(?:your\s+usage\s+)?resets\s+at\s+(\d{1,2})(?::(\d{2}))?\s*([ap])\.?m\.?(?:\s+\(([^)]+)\))?~iu';
    private const MUSE_DATE_RESET = '~(?:your\s+usage\s+)?resets\s+(?:at\s+)?([A-Z][a-z]{2})[a-z]{0,6}\.?\s+(\d{1,2})(?:st|nd|rd|th)?,?(?:\s+(20\d{2}))?,?\s*(?:at\s+)?(\d{1,2})(?::(\d{2}))?\s*([ap])\.?m\.?(?:\s+\(([^)]+)\))?~iu';
    private const MUSE_RESET_TIME_HINT = '~\bresets\b.{0,80}(?:\b\d{1,2}(?::\d{2})?\s*[ap]\.?m\.?|\b[A-Z][a-z]{2,8}\s+\d{1,2})~iu';

    /**
     * OpenCode and its fork Kilo (SCHEDULED_CONTINUE.md, 2026-09-26). A usage
     * quota shows on the status line under the input box, and the TUI wraps it:
     *   "■Free⬝usage exceeded, subscribe to Go [retry" / "in 1h 21m attempt #1]"
     * (real capture: tests/fixtures/quota/opencode-free-usage-exceeded.txt).
     * OPENCODE_QUOTA finds the quota words on one row; OPENCODE_RETRY reads the
     * countdown after them from the rows joined with single spaces.
     */
    public const OPENCODE_AGENTS = ['opencode', 'kilocode'];
    /** The Continue is planned this long after the printed wait, so OpenCode's own retry goes first. */
    public const OPENCODE_MARGIN_SECONDS = 120;
    private const OPENCODE_QUOTA = '~(?:\bfree\W{0,3}usage\s+(?:exceeded|limit\s+reached)|\busage\s+(?:limit\s+)?exceeded|\bquota\s+exceeded|\busage\s+limit\s+reached)\b~iu';
    private const OPENCODE_RETRY = '~^[^\[]{0,200}?\[\s*retry(?:ing)?\s+in\s+((?:\d{1,4}\s*[dhms]\s*){1,4})(?:attempt\s+\#\s*\d+\s*)?\]~iu';

    /**
     * Parse only provider output that has been verified in fixtures. Other
     * agents deliberately return null rather than guessing from generic rate
     * limit wording.
     *
     * @return array{source:string,reason:string,fingerprint:string,at?:int,nativeState?:string,label?:string}|null
     */
    public static function detect(string $agentId, string $text, ?int $now = null): ?array
    {
        $now ??= time();
        $builtin = self::detectBuiltin($agentId, $text, $now);
        if ($builtin !== null) return $builtin;
        // AUTO_CONTINUE_PATTERNS.md: the operator's own quota patterns come after
        // the verified built-in parsers, never before them.
        try {
            return AutoContinueRules::quotaDetect($agentId, $text, $now);
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * AUTO_CONTINUE_PATTERNS.md: the built-in quota expressions for the
     * Settings list (read-only there).
     * @return array<int,array{agent:string,kind:string,id:string,re:string}>
     */
    public static function builtinPatterns(): array
    {
        $rows = [
            ['agent' => 'codex-cli', 'kind' => 'quota', 'id' => 'codex-quota-message', 're' => self::CODEX_QUOTA_MESSAGE],
            ['agent' => 'codex-cli', 'kind' => 'quota', 'id' => 'codex-clock-reset', 're' => self::CODEX_CLOCK_RESET],
            ['agent' => 'codex-cli', 'kind' => 'quota', 'id' => 'codex-date-reset', 're' => self::CODEX_DATE_RESET],
            ['agent' => 'claude-code', 'kind' => 'quota', 'id' => 'claude-weekly-reset', 're' => self::CLAUDE_RESET],
            ['agent' => 'claude-code', 'kind' => 'quota', 'id' => 'claude-clock-reset', 're' => self::CLAUDE_CLOCK_RESET],
            ['agent' => 'claude-code', 'kind' => 'quota', 'id' => 'claude-native-wait', 're' => self::CLAUDE_NATIVE_WAIT],
            ['agent' => 'muse-code', 'kind' => 'quota', 'id' => 'muse-stop-line', 're' => self::MUSE_STOP],
            ['agent' => 'muse-code', 'kind' => 'quota', 'id' => 'muse-clock-reset', 're' => self::MUSE_CLOCK_RESET],
            ['agent' => 'muse-code', 'kind' => 'quota', 'id' => 'muse-date-reset', 're' => self::MUSE_DATE_RESET],
        ];
        foreach (self::OPENCODE_AGENTS as $a) {
            $rows[] = ['agent' => $a, 'kind' => 'quota', 'id' => 'opencode-usage-quota', 're' => self::OPENCODE_QUOTA];
            $rows[] = ['agent' => $a, 'kind' => 'quota', 'id' => 'opencode-retry-countdown', 're' => self::OPENCODE_RETRY];
        }
        return $rows;
    }

    /** The verified built-in parsers only. */
    private static function detectBuiltin(string $agentId, string $text, int $now): ?array
    {
        if ($agentId === 'claude-code') return self::detectClaude($text, $now);
        if (in_array($agentId, self::OPENCODE_AGENTS, true)) return self::detectOpencode($text, $now);
        if ($agentId === 'muse-code') return self::detectMuse($text, $now);
        if ($agentId !== 'codex-cli') return null;
        // Forgejo #613: look only at the bottom rows, the same rows sendDecision uses. An old limit
        // message that scrolled above them is not current, even while it is still in the capture.
        $tail = self::codexTail($text);
        $hit = self::codexLastLimitRow($tail);
        if ($hit < 0) return null;
        // The message is only current while it is the newest output. A busy footer, a message
        // the person sent or an agent line under it means the task resumed (Forgejo #459).
        if (self::codexResumedAfterLimit($text)) return null;
        // The reset time comes from the message row and the rows it wraps onto, never from an
        // older row.
        $text = implode("\n", array_slice($tail, $hit, 5));

        if (preg_match(self::CODEX_DATE_RESET, $text, $m)) {
            $at = self::namedDateTime($now, (string)$m[1], (int)$m[2], (int)$m[4], (int)($m[5] ?: 0), (string)$m[6], (string)($m[7] ?? ''), (int)($m[3] ?: 0));
            if ($at !== null) {
                return [
                    'source' => 'quota-detect',
                    'at' => $at + self::CODEX_MARGIN_SECONDS,
                    'reason' => 'Codex reported an explicit retry time.',
                    'fingerprint' => self::fingerprint($text, 'codex-date-reset'),
                ];
            }
        }

        if (preg_match(self::CODEX_CLOCK_RESET, $text, $m)) {
            $at = self::nextClockTime($now, (int)$m[1], (int)($m[2] ?: 0), (string)$m[3], (string)($m[4] ?? ''), self::CODEX_JUST_PASSED_SECONDS, self::CODEX_MARGIN_SECONDS);
            if ($at !== null) {
                return [
                    'source' => 'quota-detect',
                    'at' => $at,
                    'reason' => 'Codex reported an explicit retry time.',
                    'fingerprint' => self::fingerprint($text, 'codex-clock-reset'),
                ];
            }
        }

        return [
            'source' => 'quota-detect',
            'at' => $now + self::CODEX_FALLBACK_SECONDS,
            'reason' => 'Codex reported a usage limit without an explicit retry time; using the five-hour fallback.',
            'fingerprint' => self::fingerprint($text, 'codex-fallback'),
        ];
    }

    /** Muse: only a current stopped-turn line schedules a Continue. */
    private static function detectMuse(string $text, int $now): ?array
    {
        $tail = self::codexTail($text);
        $hit = self::museLastStopRow($tail);
        if ($hit < 0 || self::museResumedAfterLimit($text)) return null;
        $text = implode("\n", array_slice($tail, $hit, 5));

        if (preg_match(self::MUSE_DATE_RESET, $text, $m)) {
            $at = self::namedDateTime($now, (string)$m[1], (int)$m[2], (int)$m[4], (int)($m[5] ?: 0), (string)$m[6], (string)($m[7] ?? ''), (int)($m[3] ?: 0));
            if ($at !== null) {
                return [
                    'source' => 'quota-detect',
                    'at' => $at,
                    'reason' => 'Muse Code reported an explicit usage reset time.',
                    'fingerprint' => self::fingerprint($text, 'muse-date-reset'),
                ];
            }
        }

        if (preg_match(self::MUSE_CLOCK_RESET, $text, $m)) {
            $at = self::nextClockTime($now, (int)$m[1], (int)($m[2] ?: 0), (string)$m[3], (string)($m[4] ?? ''));
            if ($at !== null) {
                return [
                    'source' => 'quota-detect',
                    'at' => $at,
                    'reason' => 'Muse Code reported an explicit usage reset time.',
                    'fingerprint' => self::fingerprint($text, 'muse-clock-reset'),
                ];
            }
        }

        // Do not replace a reset time that is shown but cannot be parsed with a guess.
        if (preg_match(self::MUSE_RESET_TIME_HINT, $text)) return null;

        return [
            'source' => 'quota-detect',
            'at' => $now + self::CODEX_FALLBACK_SECONDS,
            'reason' => 'Muse Code reported a usage limit without a reset time; using the five-hour fallback.',
            'fingerprint' => self::fingerprint($text, 'muse-fallback'),
        ];
    }

    /**
     * Unit-testable fan-out policy. `$capture` returns a bounded pane tail;
     * `$existing` returns the existing schedule (or null); `$schedule` and
     * `$clear` perform the side effects in the live supervisor path.
     *
     * @param array<int,array{id:string,agentId:string}> $sessions
     * @return array{polled:int,detected:int,native_owned:int,scheduled:int,cleared:int,detections:array<string,array<string,mixed>>}
     */
    public static function pollSessions(
        array $sessions,
        callable $capture,
        callable $existing,
        callable $schedule,
        callable $clear,
        ?int $now = null,
        ?callable $recentFire = null
    ): array {
        $now ??= time();
        $result = [
            'polled' => 0,
            'detected' => 0,
            'native_owned' => 0,
            'scheduled' => 0,
            'cleared' => 0,
            'detections' => [],
        ];
        $byAgent = [];
        $detectionsByAgent = [];
        $sessionOnly = [];
        $captured = [];

        foreach ($sessions as $session) {
            $sid = trim((string)($session['id'] ?? ''));
            $agentId = trim((string)($session['agentId'] ?? ''));
            if ($sid === '' || $agentId === '') continue;
            $result['polled']++;
            $byAgent[$agentId][] = $sid;
            $pane = (string)$capture($agentId, $sid);
            if ($pane === '') continue;
            $captured[$sid] = true;

            $detected = self::detect($agentId, $pane, $now);
            if ($detected === null) continue;
            // #1222: the same limit again right after a Continue means the reset had not happened yet.
            if ($agentId === 'codex-cli' && $recentFire !== null && ($detected['source'] ?? '') === 'quota-detect') {
                $detected = self::applyFireRetry($detected, $recentFire($sid), $now);
            }
            $result['detected']++;
            $detected['session_id'] = $sid;
            $detected['agent_id'] = $agentId;
            $detected['seen_at'] = $now;
            $result['detections'][$sid] = $detected;

            if (($detected['source'] ?? '') === 'native-agent-owned') {
                $result['native_owned']++;
                if (($detected['nativeState'] ?? '') === 'cancelled') {
                    $entry = $existing($sid);
                    if (is_array($entry) && ($entry['source'] ?? '') === 'quota-detect') {
                        $clear($sid);
                        $result['cleared']++;
                    }
                }
                continue;
            }
            // An OpenCode quota belongs to the selected provider and model, not
            // to the agent: schedule only the session that shows it.
            if (($detected['scope'] ?? '') === 'session') {
                $sessionOnly[$sid] = $detected;
                continue;
            }
            if (!isset($detectionsByAgent[$agentId])) $detectionsByAgent[$agentId] = $detected;
        }

        // The quota is usable again when no session of the agent shows the limit message any more:
        // every pending `quota-detect` schedule of a session we could read is then stale, and a
        // typed Continue would land in a working agent (Forgejo #459). A session that cannot be
        // read keeps its schedule, and an operator or transient-error schedule is never touched.
        foreach ($byAgent as $agentId => $sids) {
            if (isset($detectionsByAgent[$agentId])) continue;
            foreach ($sids as $sid) {
                if (empty($captured[$sid]) || isset($result['detections'][$sid]) || isset($sessionOnly[$sid])) continue;
                $entry = $existing($sid);
                if (is_array($entry) && ($entry['source'] ?? '') === 'quota-detect') {
                    $clear($sid);
                    $result['cleared']++;
                }
            }
        }

        foreach ($sessionOnly as $sid => $detected) {
            $at = (int)($detected['at'] ?? 0);
            if ($at <= $now) continue;
            $entry = $existing($sid);
            if (is_array($entry) && (int)($entry['at'] ?? 0) > $now && ($entry['source'] ?? '') !== TransientErrorService::SOURCE) continue;
            if ($schedule($sid, $at, (string)($detected['reason'] ?? 'Quota reset detected.'), (string)($detected['fingerprint'] ?? ''))) $result['scheduled']++;
        }

        // A provider account normally applies its quota to every session for
        // that agent. Once one running session gives us a verified reset, fan
        // the same one-shot schedule out to every sibling that is running.
        foreach ($detectionsByAgent as $agentId => $detected) {
            $at = (int)($detected['at'] ?? 0);
            if ($at <= $now) continue;
            foreach ($byAgent[$agentId] ?? [] as $sid) {
                $ownDetection = $result['detections'][$sid] ?? null;
                if (is_array($ownDetection) && ($ownDetection['source'] ?? '') === 'native-agent-owned') continue;
                $entry = $existing($sid);
                // #312: a quota reset wins over a planned transient-error continue,
                // so only a pending quota or operator schedule is kept.
                if (is_array($entry) && (int)($entry['at'] ?? 0) > $now && ($entry['source'] ?? '') !== TransientErrorService::SOURCE) continue;
                $scheduled = $schedule($sid, $at, (string)($detected['reason'] ?? 'Quota reset detected.'), (string)($detected['fingerprint'] ?? ''));
                if ($scheduled) $result['scheduled']++;
            }
        }

        return $result;
    }

    /**
     * #831: the entry of one source in a workspace's list, or null. A workspace holds at most one
     * `quota-detect` entry, so the first match is the entry.
     *
     * @param list<array<string,mixed>> $entries
     * @return array<string,mixed>|null
     */
    public static function entryOfSource(array $entries, string $source): ?array
    {
        foreach ($entries as $e) {
            if (is_array($e) && (string)($e['source'] ?? 'user') === $source) return $e;
        }
        return null;
    }

    /**
     * #1222: the quota Continue of a workspace fired and the same limit shows again at once. Codex had
     * not reset yet. Retry after the margin, then 2x and 4x, up to CODEX_RETRY_MAX fires in a run of
     * retries; after that the detection stays as the printed time gave it.
     *
     * @param array<string,mixed> $detected
     * @param array{fired_at:int,count:int}|null $recent
     * @return array<string,mixed>
     */
    public static function applyFireRetry(array $detected, ?array $recent, int $now): array
    {
        if ($recent === null) return $detected;
        $firedAt = (int)($recent['fired_at'] ?? 0);
        $count = (int)($recent['count'] ?? 0);
        if ($firedAt <= 0 || $count < 1 || $count > self::CODEX_RETRY_MAX) return $detected;
        if ($now - $firedAt > self::CODEX_RETRY_WINDOW_SECONDS) return $detected;
        $detected['at'] = $now + self::CODEX_MARGIN_SECONDS * (2 ** ($count - 1));
        $detected['reason'] = 'Codex showed the usage limit again after a Continue; retrying shortly.';
        return $detected;
    }

    /**
     * #1222: the record of a fired quota Continue. A fire inside the retry window counts on from the
     * one before; an older record starts again at 1.
     *
     * @param array{fired_at:int,count:int}|null $previous
     * @return array{fired_at:int,count:int}
     */
    public static function nextFireRecord(?array $previous, int $now): array
    {
        $inWindow = $previous !== null && $now - (int)($previous['fired_at'] ?? 0) <= self::CODEX_RETRY_WINDOW_SECONDS;
        return ['fired_at' => $now, 'count' => $inWindow ? (int)$previous['count'] + 1 : 1];
    }

    /** #1222: called by the scheduled-continue supervisor after it fires a `quota-detect` entry. */
    public static function recordFired(string $sessionId, int $now): void
    {
        /** @var array<string, mixed> $state */
        $state = self::readState();
        /** @var array<string, mixed> $fires */
        $fires = is_array($state['fires'] ?? null) ? $state['fires'] : [];
        foreach ($fires as $sid => $f) {
            if (!is_array($f) || $now - (int)($f['fired_at'] ?? 0) > 86400) unset($fires[$sid]);
        }
        $prev = is_array($fires[$sessionId] ?? null) ? $fires[$sessionId] : null;
        $fires[$sessionId] = self::nextFireRecord($prev, $now);
        $state['fires'] = $fires;
        self::writeState($state);
    }

    /** @return array{fired_at:int,count:int}|null */
    public static function recentFire(string $sessionId): ?array
    {
        $f = self::readState()['fires'][$sessionId] ?? null;
        return is_array($f) ? ['fired_at' => (int)($f['fired_at'] ?? 0), 'count' => (int)($f['count'] ?? 0)] : null;
    }

    /** Run the live poll for every currently running session. */
    public static function pollAll(): array
    {
        // FEATURE_SWITCHES.md (#1010): with the Usage limit detection switch off, no terminal is read.
        if (!FeatureSwitches::enabled('quota')) return ['polled' => 0, 'detected' => 0, 'native_owned' => 0, 'scheduled' => 0, 'cleared' => 0, 'detections' => []];
        $interval = self::POLL_INTERVAL_SECONDS;
        $last = self::readState()['last_poll_at'] ?? 0;
        $now = time();
        if ((int)$last > 0 && ($now - (int)$last) < $interval) {
            return ['skipped' => true, 'interval' => $interval, 'polled' => 0, 'detected' => 0, 'scheduled' => 0, 'native_owned' => 0, 'cleared' => 0];
        }

        $sessions = self::runningSessions();
        $map = ConfigService::getScheduledContinueMap();
        // #312: capture each pane once; the transient-error pass reuses it.
        $captures = [];
        $result = self::pollSessions(
            $sessions,
            static function (string $agentId, string $sid) use (&$captures): string {
                return $captures[$sid] = TmuxService::capturePaneRaw($agentId, $sid);
            },
            // #831: a workspace holds a list; the detector sees and replaces only its own entry.
            static fn(string $sid): ?array => self::entryOfSource($map[$sid] ?? [], 'quota-detect'),
            static function (string $sid, int $at, string $reason, string $fingerprint): bool {
                $r = AdminService::setScheduledContinue($sid, $at, 'none', $reason, 'quota-detect');
                return !isset($r['error']);
            },
            static function (string $sid): void { ConfigService::clearScheduledContinue($sid, null, 'quota-detect'); },
            $now,
            static fn(string $sid): ?array => self::recentFire($sid)
        );

        $state = self::readState();
        $state['last_poll_at'] = $now;
        foreach ($result['detections'] as $sid => $detection) {
            $state['sessions'][$sid] = [
                'agent_id' => (string)($detection['agent_id'] ?? ''),
                'state' => (string)($detection['nativeState'] ?? $detection['source'] ?? ''),
                'reset_at' => isset($detection['at']) ? (int)$detection['at'] : null,
                'fingerprint' => (string)($detection['fingerprint'] ?? ''),
                // #908: the provider the screen shows ("provider: x"), or empty. activeLimit compares it with a new sub-agent's provider.
                'provider' => strtolower((string)(WorkspaceScreenService::detectModel(preg_split('/\R/u', TmuxService::plainPaneText((string)($captures[$sid] ?? ''))) ?: [])['provider'] ?? '')),
                'seen_at' => (int)($detection['seen_at'] ?? $now),
            ];
        }
        self::writeState($state);

        // TRANSIENT_ERROR_AUTO_CONTINUE.md (#312): the second detection kind. It
        // runs AFTER the quota pass, so a quota schedule written above is seen as
        // "another schedule" and is never replaced.
        try {
            $transient = TransientErrorService::pollAll($sessions, $captures);
            $result['transient_scheduled'] = (int)($transient['scheduled'] ?? 0);
            $result['transient_exhausted'] = (int)($transient['exhausted'] ?? 0);
        } catch (\Throwable $e) {
            // Advisory: never disturb the quota result.
        }
        $result['interval'] = $interval;
        return $result;
    }

    /**
     * AGENT_SPAWN_WORKSPACE.md decision 1: does this agent kind show a usage limit now? A spawn of such an
     * agent is refused, and the reply gives the reset time. Two sources, as the spec names them: a running
     * workspace of the agent whose last poll saw a quota state with a reset still ahead, and a pending
     * `quota-detect` entry in the scheduled-continue list for a workspace of that agent. Reads only.
     *
     * @param array<string,string>|null $agentBySession Test seam: workspace id => agent id. Null reads the registry.
     * @param array<string,array<string,mixed>>|null $scheduled Test seam: the scheduled-continue map. Null reads it.
     * @param callable|null $isRunning Test seam: fn(string $sid): bool. Null uses ProcessManager.
     * @return array{reset_at:int,workspaceId:string}|null The earliest reset among the limits found, or null.
     */
    public static function activeLimit(string $agentId, ?int $now = null, ?array $agentBySession = null, ?array $scheduled = null, ?callable $isRunning = null, ?string $newModel = null, ?array $providerBySession = null, ?array $stateSessions = null): ?array
    {
        $now ??= time();
        if ($agentId === '') return null;
        if (!FeatureSwitches::enabled('quota')) return null; // FEATURE_SWITCHES.md (#1010)
        if ($agentBySession === null) {
            $agentBySession = [];
            foreach ((ConfigService::getWorkspaces()['sessions'] ?? []) as $s) {
                if (is_array($s) && (string)($s['id'] ?? '') !== '') $agentBySession[(string)$s['id']] = (string)($s['agentId'] ?? '');
            }
        }
        $scheduled ??= ConfigService::getScheduledContinueMap();
        $isRunning ??= static fn(string $sid): bool => ProcessManager::isRunning($sid);
        $stateSessions ??= (self::readState()['sessions'] ?? []);
        // #908: only an OpenCode-style agent has a quota per provider and model. Its limit is skipped when the
        // new workspace names a provider and the limited workspace names a different one. Claude and Codex have
        // one account quota, so a different model never bypasses their limit.
        $newProvider = in_array($agentId, self::OPENCODE_AGENTS, true) ? self::providerOfModel((string)$newModel) : '';
        if ($newProvider !== '') $providerBySession ??= self::spawnProviders();
        $providerBySession ??= [];
        $differs = static function (string $sid) use ($newProvider, $providerBySession, $stateSessions): bool {
            if ($newProvider === '') return false;
            $seen = strtolower(trim((string)($stateSessions[$sid]['provider'] ?? '')));
            if ($seen === '') $seen = (string)($providerBySession[$sid] ?? '');
            return $seen !== '' && $seen !== $newProvider;
        };

        $best = null;
        $consider = static function (int $at, string $sid) use (&$best, $now): void {
            if ($at <= $now) return;
            if ($best === null || $at < $best['reset_at']) $best = ['reset_at' => $at, 'workspaceId' => $sid];
        };
        foreach ($scheduled as $sid => $raw) {
            $entry = self::entryOfSource(ConfigService::normalizeScheduledEntries($raw, (string)$sid), 'quota-detect');
            if ($entry === null) continue;
            if (($agentBySession[(string)$sid] ?? '') !== $agentId) continue;
            if ($differs((string)$sid)) continue;
            $consider((int)($entry['at'] ?? 0), (string)$sid);
        }
        foreach ($stateSessions as $sid => $row) {
            if (!is_array($row) || (string)($row['agent_id'] ?? '') !== $agentId) continue;
            if (($row['state'] ?? '') === 'native-agent-owned' || ($row['state'] ?? '') === 'cancelled') continue;
            if (!isset($agentBySession[(string)$sid]) || !$isRunning((string)$sid)) continue;
            if ($differs((string)$sid)) continue;
            $consider((int)($row['reset_at'] ?? 0), (string)$sid);
        }
        return $best;
    }

    /**
     * #907: may the scheduled-continue ticker start a workspace that is not running? An entry a person or a tool
     * set on purpose (source `user`, the documented "start it at a time" use) may. Any other entry (a limit reset, a
     * retry) may not when the workspace was closed on purpose (`$closedOnPurpose`, the auto-launch close mark).
     *
     * @param array<string,mixed> $entry
     */
    public static function launchesClosedWorkspace(array $entry, bool $closedOnPurpose): bool
    {
        return !$closedOnPurpose || (string)($entry['source'] ?? 'user') === 'user';
    }

    /** #908: the provider part of a model name such as "litellm/gpt-5", lower case, or "" when the name has none. */
    public static function providerOfModel(string $model): string
    {
        $model = trim($model);
        $p = strpos($model, '/');
        return $p === false || $p === 0 ? '' : strtolower(substr($model, 0, $p));
    }

    /** @return array<string,string> #908: workspace id => provider, for workspaces started with a known model (sub-agents). */
    private static function spawnProviders(): array
    {
        $out = [];
        try {
            foreach ((ConfigService::getWorkspaces()['sessions'] ?? []) as $s) {
                if (!is_array($s) || (string)($s['id'] ?? '') === '') continue;
                $p = self::providerOfModel((string)($s['spawn']['model'] ?? ''));
                if ($p !== '') $out[(string)$s['id']] = $p;
            }
        } catch (\Throwable $e) {
            return [];
        }
        return $out;
    }

    /** @return array<int,array{id:string,agentId:string}> */
    public static function runningSessions(): array
    {
        $out = [];
        $seen = [];
        // AdminService's schedule sidecar is scoped to the configured terminal
        // user's home. Use the same workspace registry here so a live session
        // belonging to another Unraid user cannot be captured and then fail
        // noisily when the scheduler tries to write into this user's sidecar.
        $workspaces = ConfigService::getWorkspaces();
        $known = [];
        foreach (($workspaces['sessions'] ?? []) as $session) {
            if (!is_array($session)) continue;
            $sid = trim((string)($session['id'] ?? ''));
            $agentId = trim((string)($session['agentId'] ?? ''));
            if ($sid !== '' && $agentId !== '') $known[$sid] = $agentId;
        }
        foreach (TerminalService::listLiveSessions() as $session) {
            $sid = trim((string)($session['id'] ?? ''));
            $agentId = trim((string)($session['agentId'] ?? ''));
            if ($sid === '' || $agentId === '' || isset($seen[$sid]) || ($known[$sid] ?? $agentId) !== $agentId || !isset($known[$sid])) continue;
            $seen[$sid] = true;
            $out[] = ['id' => $sid, 'agentId' => $agentId];
        }
        foreach (($workspaces['sessions'] ?? []) as $session) {
            if (!is_array($session)) continue;
            $sid = trim((string)($session['id'] ?? ''));
            $agentId = trim((string)($session['agentId'] ?? ''));
            if ($sid === '' || $agentId === '' || isset($seen[$sid]) || !ProcessManager::isRunning($sid)) continue;
            $seen[$sid] = true;
            $out[] = ['id' => $sid, 'agentId' => $agentId];
        }
        return $out;
    }

    /**
     * OpenCode/Kilo: a quota line with a "[retry in …]" countdown must be the
     * newest output. The countdown is relative, so the reset time is the
     * capture time plus the countdown. The Continue is planned
     * OPENCODE_MARGIN_SECONDS after that, so OpenCode's own retry goes first.
     */
    private static function detectOpencode(string $text, int $now): ?array
    {
        $q = self::opencodeQuota($text);
        if ($q === null || $q['newer'] || $q['retry'] === null) return null;
        return [
            'source' => 'quota-detect',
            'scope' => 'session',
            'at' => $now + $q['retry'] + self::OPENCODE_MARGIN_SECONDS,
            'reset_at' => $now + $q['retry'],
            'reason' => 'OpenCode reported a usage quota and retries in ' . $q['label'] . '; a Continue follows if its own retry does not resume the task.',
            'fingerprint' => self::fingerprint($q['line'], 'opencode-usage-quota'),
            'label' => $q['label'],
        ];
    }

    /**
     * Send-time policy for a detected quota schedule. Codex and Muse clear the
     * entry when the stop line is gone or work resumed. OpenCode and Kilo wait
     * while their retry countdown shows, clear on newer work, and send when
     * their quota line stays newest after the countdown ends. The readiness
     * gate still decides whether the pane is idle. Other schedules return send.
     */
    public static function sendDecision(string $agentId, string $raw, array $entry, ?int $now = null): string
    {
        if (!self::hasSendDecision($agentId, $entry)) return 'send';
        if ($agentId === 'codex-cli') {
            // Like OpenCode: a limit message that is no longer on screen (scrolled off, or an
            // empty or unreadable pane) means the task is not stopped by the limit any more.
            // Typing Continue into an idle Codex would start a turn nobody asked for.
            if (self::codexLastLimitRow(self::codexTail($raw)) < 0) return 'clear';
            return self::codexResumedAfterLimit($raw) ? 'clear' : 'send';
        }
        if ($agentId === 'muse-code') {
            if (self::museLastStopRow(self::codexTail($raw)) < 0) return 'clear';
            return self::museResumedAfterLimit($raw) ? 'clear' : 'send';
        }
        $q = self::opencodeQuota($raw);
        if ($q === null || $q['newer']) return 'clear';
        if ($q['retry'] !== null) return 'wait';
        $lines = preg_split('/\R/u', TmuxService::plainPaneText(rtrim($raw, "\r\n"))) ?: [];
        $p = TransientErrorService::patterns();
        $busy = [$p['busy']['esc-to-interrupt'], $p['agents']['opencode']['busy']['opencode-esc-interrupt']];
        foreach (array_slice($lines, -8) as $line) {
            foreach ($busy as $re) {
                if (PaneInputRules::safeMatch($re, (string)$line)) return 'clear';
            }
        }
        return 'send';
    }

    /** True for a detected OpenCode/Kilo/Codex/Muse quota schedule, which is checked again at send time. */
    public static function hasSendDecision(string $agentId, array $entry): bool
    {
        return (in_array($agentId, self::OPENCODE_AGENTS, true) || in_array($agentId, ['codex-cli', 'muse-code'], true)) && ($entry['source'] ?? '') === 'quota-detect';
    }

    /** The bottom rows of a Codex pane, as plain text. */
    private static function codexTail(string $raw): array
    {
        $plain = TmuxService::plainPaneText(rtrim($raw, "\r\n"));
        return array_slice(preg_split('/\R/u', $plain) ?: [], -TransientErrorService::TAIL_LINES);
    }

    /** Index of the LAST usage-limit row in the Codex tail, or -1 when the message is not on screen. */
    private static function codexLastLimitRow(array $lines): int
    {
        $hit = -1;
        foreach ($lines as $i => $line) {
            if (PaneInputRules::safeMatch(self::CODEX_QUOTA_MESSAGE, (string)$line)) $hit = $i;
        }
        return $hit;
    }

    /**
     * Codex: true when something newer than the LAST usage-limit message is on screen: the busy
     * footer ("esc to interrupt"), a row the person sent ("› cont", not the empty-box hint), or an
     * agent row ("•"/"●"). Wrapped rows of the message itself start with none of these.
     */
    private static function codexResumedAfterLimit(string $raw): bool
    {
        $lines = self::codexTail($raw);
        $hit = self::codexLastLimitRow($lines);
        if ($hit < 0) return false;
        $busy = TransientErrorService::patterns()['busy']['esc-to-interrupt'];
        foreach (array_slice($lines, $hit + 1) as $row) {
            $t = trim((string)$row);
            if ($t === '') continue;
            if (PaneInputRules::safeMatch($busy, $t) || preg_match('/^Working\s*\(/u', ltrim($t, " \t•●·"))) return true;
            if (preg_match('/^[•●]\s*\S/u', $t)) return true;
            if (preg_match('/^›\s*(?!Ask\s+Codex\b)\S/u', $t)) return true;
        }
        return false;
    }

    /** Index of the LAST Muse stop row in the pane tail, or -1 when it is not on screen. */
    private static function museLastStopRow(array $lines): int
    {
        $hit = -1;
        foreach ($lines as $i => $line) {
            $wrapped = implode(' ', array_slice($lines, $i, 3));
            if (PaneInputRules::safeMatch(self::MUSE_STOP, $wrapped)) $hit = $i;
        }
        return $hit;
    }

    /** Muse: true when a person or the agent wrote new work below the last stop line. */
    private static function museResumedAfterLimit(string $raw): bool
    {
        $lines = self::codexTail($raw);
        $hit = self::museLastStopRow($lines);
        if ($hit < 0) return false;
        $busy = TransientErrorService::patterns()['busy']['esc-to-interrupt'];
        foreach (array_slice($lines, $hit + 1) as $row) {
            $t = trim((string)$row);
            if ($t === '') continue;
            if (PaneInputRules::safeMatch($busy, $t) || preg_match('/^Working\s*\(/u', ltrim($t, " \t•●·"))) return true;
            if (preg_match('/^[•●]\s*\S/u', $t)) return true;
            if (preg_match('/^›\s*(?!Ask\s+Muse\b)\S/u', $t)) return true;
        }
        return false;
    }

    /**
     * The LAST OpenCode quota message in the bottom rows, or null.
     *   line   the message, rows joined, countdown removed (fingerprint input)
     *   retry  seconds of the "[retry in …]" countdown, or null when none follows
     *   label  the countdown as printed, for example "1h 21m"
     *   newer  true when a content row that is not status chrome follows it
     *
     * @return array{line:string,retry:?int,label:string,newer:bool}|null
     */
    private static function opencodeQuota(string $raw): ?array
    {
        if (trim($raw) === '') return null;
        $plain = TmuxService::plainPaneText(rtrim($raw, "\r\n"));
        $lines = array_slice(preg_split('/\R/u', $plain) ?: [], -TransientErrorService::TAIL_LINES);
        $hit = -1;
        foreach ($lines as $i => $line) {
            if (PaneInputRules::safeMatch(self::OPENCODE_QUOTA, (string)$line)) $hit = $i;
        }
        if ($hit < 0) return null;

        // The message and up to three wrapped rows under it.
        $rows = array_slice($lines, $hit, 4);
        $joined = trim(preg_replace('/\s+/u', ' ', implode(' ', $rows)) ?? '');
        $retry = null; $label = ''; $used = 1;
        if (preg_match(self::OPENCODE_QUOTA, $joined, $qm, PREG_OFFSET_CAPTURE)
            && preg_match(self::OPENCODE_RETRY, substr($joined, (int)$qm[0][1] + strlen($qm[0][0])), $m)) {
            $label = trim(preg_replace('/\s+/u', ' ', $m[1]) ?? '');
            $retry = self::durationSeconds($label);
            // The rows the message used end at the countdown's closing bracket.
            $acc = '';
            foreach ($rows as $k => $row) {
                $acc .= ' ' . $row;
                if (preg_match('/\[\s*retry(?:ing)?\b[^\]]*\]/iu', $acc)) { $used = $k + 1; break; }
            }
        }

        $p = TransientErrorService::patterns();
        $chrome = array_merge($p['chrome'], (array)($p['agents']['opencode']['chrome'] ?? []));
        $newer = false;
        foreach (array_slice($lines, $hit + $used) as $row) {
            $text = trim(preg_replace('/^[\s\x{2500}-\x{259F}\x{2B1D}■▣●•·]+/u', '', (string)$row) ?? '');
            if (!preg_match('/[\p{L}\p{N}]/u', $text)) continue;
            $isChrome = false;
            foreach ($chrome as $re) {
                if (PaneInputRules::safeMatch($re, $text)) { $isChrome = true; break; }
            }
            if (!$isChrome) { $newer = true; break; }
        }

        $line = trim(preg_replace('/\[\s*retry(?:ing)?\s+in[^\]]*\]/iu', '', $joined) ?? '');
        return ['line' => $line, 'retry' => $retry, 'label' => $label, 'newer' => $newer];
    }

    /** "1h 21m" -> 4860, "5m 30s" -> 330, "45s" -> 45, "2d 3h" -> 183600. */
    private static function durationSeconds(string $text): ?int
    {
        if (!preg_match_all('/(\d{1,4})\s*([dhms])/i', $text, $m, PREG_SET_ORDER)) return null;
        $mult = ['d' => 86400, 'h' => 3600, 'm' => 60, 's' => 1];
        $total = 0;
        foreach ($m as $part) $total += (int)$part[1] * $mult[strtolower($part[2])];
        return $total > 0 ? $total : null;
    }

    private static function detectClaude(string $text, int $now): ?array
    {
        if (preg_match(self::CLAUDE_NATIVE_CANCELLED, $text)) {
            return [
                'source' => 'native-agent-owned',
                'nativeState' => 'cancelled',
                'reason' => 'Claude cancelled its own automatic continue. No plugin schedule was created.',
                'fingerprint' => self::fingerprint($text, 'claude-cancelled'),
            ];
        }
        if (preg_match(self::CLAUDE_NATIVE_WAIT, $text, $m)) {
            $at = self::namedDateTime($now, (string)$m[1], (int)$m[2], (int)$m[3], (int)($m[4] ?: 0), (string)$m[5], (string)($m[6] ?? ''));
            $d = [
                'source' => 'native-agent-owned',
                'nativeState' => 'waiting',
                'reason' => 'Claude owns the automatic continue; the plugin must not send a duplicate Continue.',
                'fingerprint' => self::fingerprint($text, 'claude-native-wait'),
                'label' => trim((string)$m[1] . ' ' . $m[2] . ', ' . $m[3] . ($m[4] !== '' ? ':' . $m[4] : '') . strtolower((string)$m[5]) . 'm' . (!empty($m[6]) ? ' (' . $m[6] . ')' : '')),
            ];
            if ($at !== null) $d['at'] = $at;
            return $d;
        }
        if (preg_match(self::CLAUDE_RESET, $text, $m)) {
            $at = self::namedDateTime($now, (string)$m[1], (int)$m[2], (int)$m[3], (int)($m[4] ?: 0), (string)$m[5], (string)$m[6]);
            $d = [
                'source' => 'native-agent-owned',
                'nativeState' => 'reset',
                'reason' => 'Claude reported a native quota reset; provider-owned waiting remains separate from plugin scheduling.',
                'fingerprint' => self::fingerprint($text, 'claude-reset'),
                'label' => trim((string)$m[1] . ' ' . $m[2] . ', ' . $m[3] . ($m[4] !== '' ? ':' . $m[4] : '') . strtolower((string)$m[5]) . 'm (' . $m[6] . ')'),
            ];
            if ($at !== null) $d['at'] = $at;
            return $d;
        }
        if (preg_match(self::CLAUDE_CLOCK_RESET, $text, $m)) {
            $at = self::nextClockTime($now, (int)$m[1], (int)($m[2] ?: 0), (string)$m[3], (string)($m[4] ?? ''));
            $d = [
                'source' => 'native-agent-owned',
                'nativeState' => 'reset',
                'reason' => 'Claude reported a native quota reset; provider-owned waiting remains separate from plugin scheduling.',
                'fingerprint' => self::fingerprint($text, 'claude-clock-reset'),
                'label' => trim((string)$m[1] . ($m[2] !== '' ? ':' . $m[2] : '') . strtolower((string)$m[3]) . 'm' . (!empty($m[4]) ? ' (' . $m[4] . ')' : '')),
            ];
            if ($at !== null) $d['at'] = $at;
            return $d;
        }
        return null;
    }

    /**
     * The next time the clock shows $hour:$minute. A time that has passed means tomorrow, except
     * when it passed less than $graceSeconds ago (#1222): that means "now". $marginSeconds is
     * added after a printed time, and to "now" for a just-passed one.
     */
    private static function nextClockTime(int $now, int $hour, int $minute, string $meridiem, string $zone, int $graceSeconds = 0, int $marginSeconds = 0): ?int
    {
        if ($hour < 1 || $hour > 12 || $minute < 0 || $minute > 59) return null;
        $hour = strtolower($meridiem) === 'p' && $hour !== 12 ? $hour + 12 : $hour;
        if (strtolower($meridiem) === 'a' && $hour === 12) $hour = 0;
        try {
            $tz = $zone !== '' ? new \DateTimeZone($zone) : new \DateTimeZone(date_default_timezone_get());
            $current = (new \DateTimeImmutable('@' . $now))->setTimezone($tz);
            $candidate = $current->setTime($hour, $minute, 0);
            if ($candidate->getTimestamp() <= $now) {
                if ($now - $candidate->getTimestamp() <= $graceSeconds) return $now + $marginSeconds;
                $candidate = $candidate->modify('+1 day');
            }
            return $candidate->getTimestamp() + $marginSeconds;
        } catch (\Throwable $e) {
            return null;
        }
    }

    private static function namedDateTime(int $now, string $monthName, int $day, int $hour, int $minute, string $meridiem, string $zone, int $explicitYear = 0): ?int
    {
        $months = ['jan'=>1,'feb'=>2,'mar'=>3,'apr'=>4,'may'=>5,'jun'=>6,'jul'=>7,'aug'=>8,'sep'=>9,'oct'=>10,'nov'=>11,'dec'=>12];
        $month = $months[strtolower($monthName)] ?? 0;
        if ($month === 0 || $day < 1 || $day > 31) return null;
        if ($hour < 1 || $hour > 12 || $minute < 0 || $minute > 59) return null;
        $hour = strtolower($meridiem) === 'p' && $hour !== 12 ? $hour + 12 : $hour;
        if (strtolower($meridiem) === 'a' && $hour === 12) $hour = 0;
        try {
            $tz = $zone !== '' ? new \DateTimeZone($zone) : new \DateTimeZone(date_default_timezone_get());
            $year = $explicitYear > 0 ? $explicitYear : (int)(new \DateTimeImmutable('@' . $now))->setTimezone($tz)->format('Y');
            $candidate = new \DateTimeImmutable(sprintf('%04d-%02d-%02d %02d:%02d:00', $year, $month, $day, $hour, $minute), $tz);
            if ($explicitYear === 0 && $candidate->getTimestamp() <= $now) $candidate = $candidate->modify('+1 year');
            return $candidate->getTimestamp();
        } catch (\Throwable $e) {
            return null;
        }
    }

    private static function fingerprint(string $text, string $kind): string
    {
        $normalized = preg_replace('/\s+/u', ' ', trim($text)) ?: '';
        return substr(hash('sha256', $kind . '|' . strtolower($normalized)), 0, 16);
    }

    /** @return array{schema:int,last_poll_at:int,sessions:array<string,array<string,mixed>>} */
    private static function readState(): array
    {
        if (!is_file(self::statePath())) return ['schema' => 1, 'last_poll_at' => 0, 'sessions' => []];
        $data = json_decode((string)@file_get_contents(self::statePath()), true);
        if (!is_array($data)) return ['schema' => 1, 'last_poll_at' => 0, 'sessions' => []];
        $data['schema'] = 1;
        $data['last_poll_at'] = (int)($data['last_poll_at'] ?? 0);
        $data['sessions'] = is_array($data['sessions'] ?? null) ? $data['sessions'] : [];
        return $data;
    }

    private static function writeState(array $state): void
    {
        @mkdir(dirname(self::statePath()), 0755, true);
        AtomicWriteService::writeJson(self::statePath(), $state);
    }
}
