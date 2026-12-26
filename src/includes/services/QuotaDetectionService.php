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
     * #1290: the OpenCode Go plan has a weekly and a monthly usage limit. OpenCode (error type `provider.go-limit`) fails the turn with
     * "OpenCode Go weekly usage limit reached. Switch to a free model, or turn on Extra Usage on the Go page in OpenCode
     * Console to keep going." and puts the failed message back into its input box. No reset time is shown, and a Continue
     * would not help (the person must switch the model), so the detection plans no Continue. It holds automatic input for
     * GO_LIMIT_HOLD_SECONDS and writes one plain Activity notice (goLimitNotice). OpenCode 2 is not in OPENCODE_AGENTS: its
     * "[retry in ...]" countdown is not verified, so only this one limit applies to it.
     * Newer versions leave out the word "usage": "OpenCode Go monthly limit reached".
     * Fixtures: tests/fixtures/quota/opencode2-go-weekly-limit.txt, opencode2-go-monthly-limit.ansi (the box of v2.5.1),
     * opencode2-go-monthly-limit-v267.ansi (v2.6.7).
     */
    public const OPENCODE_GO_AGENTS = ['opencode', 'opencode2'];
    public const GO_LIMIT_HOLD_SECONDS = 3600;
    /** #1388: the provider id of the OpenCode Go plan. Its limit does not hold a workspace that uses another provider. */
    public const GO_PROVIDER = 'opencode-go';
    private const OPENCODE_GO_LIMIT = '~\bOpenCode[\s-]+Go\b.{0,40}?\b(?:usage\s+)?limit\s+reached\b|\bprovider\.go-limit\b~iu';
    /** Rows under the message that are screen chrome and not new work: the status line under the input box. */
    private const OPENCODE_GO_CHROME = '~\bctrl\+p\s+commands\b~iu';

    /** The plain Activity notice for a Go limit. Pure. */
    public static function goLimitNotice(string $workspaceName, string $period = ''): string
    {
        return $workspaceName . ': OpenCode Go ' . ($period !== '' ? $period : 'usage') . ' limit reached. Its last message did not run. '
            . 'Switch to another model in the workspace, then send that message again.';
    }

    /** The period that a limit message names, for example "weekly" or "monthly"; '' when it names none. Pure. */
    private static function goLimitPeriod(string $line): string
    {
        return preg_match('~\b(daily|weekly|monthly|\d{1,3}[\s-]hour)\s+(?:usage\s+)?limit\b~iu', $line, $m) === 1 ? strtolower($m[1]) : '';
    }

    /**
     * The newest Go limit row in the pane, or null. 'newer' is true when work followed it (so the limit is over). The input box
     * (its "┃" rows, up to the footer row "Build auto · Model Provider") and the status line are not work: after a failed turn
     * OpenCode shows the failed message there.
     *
     * @return array{line:string,newer:bool}|null
     */
    private static function opencodeGoLimit(string $raw): ?array
    {
        if (trim($raw) === '') return null;
        $plain = TmuxService::plainPaneText(rtrim($raw, "\r\n"));
        $lines = array_slice(preg_split('/\R/u', $plain) ?: [], -TransientErrorService::TAIL_LINES);
        $hit = -1;
        foreach ($lines as $i => $line) {
            if (PaneInputRules::safeMatch(self::OPENCODE_GO_LIMIT, (string)$line)) $hit = $i;
        }
        if ($hit < 0) return null;
        $strip = static fn(string $row): string => trim(preg_replace('/^[\s\x{2500}-\x{259F}\x{2B1D}■▣●•·]+/u', '', $row) ?? '');
        // The message may wrap onto the next rows, up to a blank row.
        $used = 1;
        while ($used < 4 && isset($lines[$hit + $used]) && $strip((string)$lines[$hit + $used]) !== '') $used++;
        // OpenCode 2 v2.5.1 draws the message as a box of several parts: every row of it starts with the bar.
        if (preg_match('/^\s*\x{2503}/u', (string)$lines[$hit]) === 1) {
            while (isset($lines[$hit + $used]) && preg_match('/^\s*\x{2503}/u', (string)$lines[$hit + $used]) === 1) $used++;
        }
        $p = TransientErrorService::patterns();
        $chrome = array_merge($p['chrome'], (array)($p['agents']['opencode']['chrome'] ?? []));
        // The input box: from the footer row up over the rows that start with the bar.
        $footer = -1;
        foreach ($lines as $i => $row) {
            if ($i <= $hit) continue;
            if (PaneInputRules::safeMatch($chrome['opencode-input-status'] ?? '/^$^/', $strip((string)$row))) $footer = $i;
        }
        $boxFrom = $footer;
        while ($boxFrom - 1 > $hit && preg_match('/^\s*\x{2503}|^\s*$/uD', (string)$lines[$boxFrom - 1])) $boxFrom--;
        $newer = false;
        foreach ($lines as $i => $row) {
            if ($i < $hit + $used) continue;
            if ($footer >= 0 && $i >= $boxFrom && $i <= $footer) continue;
            $text = $strip((string)$row);
            if (!preg_match('/[\p{L}\p{N}]/u', $text)) continue;
            if (PaneInputRules::safeMatch(self::OPENCODE_GO_CHROME, $text)) continue;
            if (preg_match(TmuxService::OPENCODE2_TURN_END_RE, $text) === 1) continue;
            $isChrome = false;
            foreach ($chrome as $re) {
                if (PaneInputRules::safeMatch($re, $text)) { $isChrome = true; break; }
            }
            if (!$isChrome) { $newer = true; break; }
        }
        return ['line' => trim(preg_replace('/\s+/u', ' ', $strip((string)$lines[$hit])) ?? ''), 'newer' => $newer];
    }

    private static function detectOpencodeGoLimit(string $text, int $now): ?array
    {
        $g = self::opencodeGoLimit($text);
        if ($g === null || $g['newer']) return null;
        $period = self::goLimitPeriod($g['line']);
        return [
            'source' => 'quota-detect',
            'scope' => 'session',
            'at' => $now + self::GO_LIMIT_HOLD_SECONDS,
            'reset_at' => $now + self::GO_LIMIT_HOLD_SECONDS,
            'reason' => 'OpenCode reported that the OpenCode Go ' . ($period !== '' ? $period : 'usage') . ' limit is reached. The person must switch the model; no Continue is planned.',
            'fingerprint' => self::fingerprint($g['line'], 'opencode-go-limit'),
            'noContinue' => true,
            'notice' => 'go-limit',
            'period' => $period,
        ];
    }

    /**
     * The workspaces whose detection is new (no stored row with the same message) and asks for a notice. Pure.
     *
     * @param array<string,array<string,mixed>> $detections workspace id => detection
     * @param array<string,array<string,mixed>> $previousRows the stored rows before this poll
     * @return list<string> workspace ids
     */
    public static function newNoticeSessions(array $detections, array $previousRows): array
    {
        $out = [];
        foreach ($detections as $sid => $d) {
            if (empty($d['notice'])) continue;
            $row = $previousRows[$sid] ?? null;
            if (is_array($row) && (string)($row['fingerprint'] ?? '') === (string)($d['fingerprint'] ?? '')) continue;
            $out[] = (string)$sid;
        }
        return $out;
    }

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
        if (in_array($agentId, self::OPENCODE_GO_AGENTS, true)) {
            $go = self::detectOpencodeGoLimit($text, $now);
            if ($go !== null) return $go;
        }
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
        // older row. #1359: the message ends at the first empty row. Text that appears below it later (a "Recap") must not
        // change the fingerprint: the same message would count as a new limit, and a passed reset time would become the next day.
        $rows = [];
        foreach (array_slice($tail, $hit, 5) as $row) {
            if (trim((string)$row) === '') break;
            $rows[] = (string)$row;
        }
        $text = implode("\n", $rows);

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
                    'clockOnly' => true,
                ];
            }
        }

        return [
            'source' => 'quota-detect',
            'at' => $now + self::CODEX_FALLBACK_SECONDS,
            'reason' => 'Codex reported a usage limit without an explicit retry time; using the five-hour fallback.',
            'fingerprint' => self::fingerprint($text, 'codex-fallback'),
                    'clockOnly' => true,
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
                    'clockOnly' => true,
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
                    'clockOnly' => true,
        ];
    }

    /**
     * Unit-testable fan-out policy. `$capture` returns a bounded pane tail;
     * `$existing` returns the existing schedule (or null); `$schedule` and
     * `$clear` perform the side effects in the live supervisor path.
     *
     * @param array<int,array{id:string,agentId:string}> $sessions
     * @param array<string,array<string,mixed>>|null $previous The stored state rows (workspace id => row). A reset time that only has a clock
     *     and no date does not roll to the next day while the same message is still on screen (QUOTA_INJECTION_HOLD.md).
     * @return array{polled:int,detected:int,native_owned:int,scheduled:int,cleared:int,detections:array<string,array<string,mixed>>,captured:array<string,bool>}
     */
    public static function pollSessions(
        array $sessions,
        callable $capture,
        callable $existing,
        callable $schedule,
        callable $clear,
        ?int $now = null,
        ?callable $recentFire = null,
        ?array $previous = null
    ): array {
        $now ??= time();
        $result = [
            'polled' => 0,
            'detected' => 0,
            'native_owned' => 0,
            'scheduled' => 0,
            'cleared' => 0,
            'detections' => [],
            'captured' => [],
            'resumed' => [],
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

            $result['captured'][$sid] = true;
            $detected = self::detect($agentId, $pane, $now);
            if ($detected === null) {
                if (self::resumedAfterLimit($agentId, $pane)) $result['resumed'][$sid] = true;
                continue;
            }
            $detected = self::keepStoredReset($detected, $previous[$sid] ?? null);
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
                // #1241: only Claude's automatic wait ("will continue automatically") continues by itself. After the limit message
                // ("You've hit your weekly limit · resets 5am"), Claude stops and waits for input, so the plugin plans the Continue for
                // the reset time. Only the session that shows the message gets it: each Claude workspace at the limit shows its own.
                if (($detected['nativeState'] ?? '') === 'reset' && (int)($detected['at'] ?? 0) > $now) {
                    $sessionOnly[$sid] = $detected;
                }
                continue;
            }
            // An OpenCode quota belongs to the selected provider and model, not
            // to the agent: schedule only the session that shows it.
            if (($detected['scope'] ?? '') === 'session') {
                // #1290: the Go weekly limit has no reset time and a Continue cannot help: hold and tell, schedule nothing.
                if (!empty($detected['noContinue'])) continue;
                $sessionOnly[$sid] = $detected;
                continue;
            }
            // #1513: the account of one agent has one limit. The latest reset counts: an old message that is still on one screen must not
            // hide a new limit on another screen.
            if ((int)($detected['at'] ?? 0) > (int)($detectionsByAgent[$agentId]['at'] ?? -1)) $detectionsByAgent[$agentId] = $detected;
        }

        // The quota is usable again when no session of the agent shows the limit message any more:
        // every pending `quota-detect` schedule of a session we could read is then stale, and a
        // typed Continue would land in a working agent (Forgejo #459). A session that cannot be
        // read keeps its schedule, and an operator or transient-error schedule is never touched.
        // #1513: the same holds when every message that is still on a screen has a reset time that has passed. A planned Continue in the
        // future then belongs to no limit (a page once planned it for the next day), and it would hold every new workspace of the agent.
        foreach ($byAgent as $agentId => $sids) {
            $passed = isset($detectionsByAgent[$agentId]) && (int)($detectionsByAgent[$agentId]['at'] ?? 0) <= $now;
            if (isset($detectionsByAgent[$agentId]) && !$passed) continue;
            foreach ($sids as $sid) {
                if (empty($captured[$sid]) || isset($sessionOnly[$sid]) || (!$passed && isset($result['detections'][$sid]))) continue;
                $entry = $existing($sid);
                if ($passed && is_array($entry) && (int)($entry['at'] ?? 0) <= $now) continue; // Due now: the Continue goes in at this tick.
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
     * A pane that was read and shows no limit any more drops its stored row. A row that stays would hold input for a limit that is gone.
     *
     * @param array<string,array<string,mixed>> $rows
     * @param array<string,mixed> $result The result of pollSessions().
     * @return array<string,array<string,mixed>>
     */
    public static function pruneClearedRows(array $rows, array $result, ?int $now = null): array
    {
        $now ??= time();
        foreach (array_keys((array)($result['captured'] ?? [])) as $readSid) {
            if (isset($result['detections'][$readSid])) continue;
            // A row whose reset time is still ahead stays. A clear, a relaunch or a scrolled-off message shows no limit, and the limit is
            // still real. The row goes when its time has passed, or when the pane shows that the task went on after the message.
            $resetAt = (int)($rows[$readSid]['reset_at'] ?? 0);
            if (!empty($result['resumed'][$readSid]) || $resetAt <= $now) unset($rows[$readSid]);
        }
        return $rows;
    }

    /**
     * The stored state after one poll: the time of the poll, the rows of the panes that were read and show no limit any more, and a row
     * for each detection. One place for pollAll() and for a test.
     *
     * @param array<string,mixed> $state
     * @param array<string,mixed> $result The result of pollSessions().
     * @param array<string,string> $captures workspace id => the pane that was read
     * @return array<string,mixed>
     */
    public static function stateAfterPoll(array $state, array $result, array $captures, int $now): array
    {
        $state['last_poll_at'] = $now;
        $state['sessions'] = self::pruneClearedRows((array)($state['sessions'] ?? []), $result, $now);
        foreach ((array)($result['detections'] ?? []) as $sid => $detection) {
            $state['sessions'][$sid] = [
                'agent_id' => (string)($detection['agent_id'] ?? ''),
                'state' => (string)($detection['nativeState'] ?? $detection['source'] ?? ''),
                'reset_at' => isset($detection['at']) ? (int)$detection['at'] : null,
                'fingerprint' => (string)($detection['fingerprint'] ?? ''),
                'matchCount' => (int)($detection['matchCount'] ?? 0),
                // #908: the provider the screen shows ("provider: x"), or empty. activeLimit compares it with a new sub-agent's provider.
                // #1388: the Go limit belongs to the OpenCode Go provider only. A workspace on another provider (a free model) is not held by it.
                'provider' => (string)($detection['notice'] ?? '') === 'go-limit' ? self::GO_PROVIDER : strtolower((string)(WorkspaceScreenService::detectModel(preg_split('/\R/u', TmuxService::plainPaneText((string)($captures[$sid] ?? ''))) ?: [])['provider'] ?? '')),
                // M2: the model that the screen shows (a name or an id), so a limit can be told from the limit of another model.
                'model' => strtolower((string)(WorkspaceScreenService::detectModel(preg_split('/\R/u', TmuxService::plainPaneText((string)($captures[$sid] ?? ''))) ?: [])['model'] ?? '')),
                'seen_at' => (int)($detection['seen_at'] ?? $now),
            ];
        }
        return $state;
    }

    /** True when the pane shows a limit message and the task went on after it, so the limit is over (the message is only old text). */
    public static function resumedAfterLimit(string $agentId, string $raw): bool
    {
        if ($agentId === 'claude-code') {
            $pick = self::claudeNewestMessage($raw);
            return $pick !== null && self::claudeAnswerBelow($raw, $pick[1]['end']);
        }
        if ($agentId === 'codex-cli') return self::codexLastLimitRow(self::codexTail($raw)) >= 0 && self::codexResumedAfterLimit($raw);
        if ($agentId === 'muse-code') return self::museLastStopRow(self::codexTail($raw)) >= 0 && self::museResumedAfterLimit($raw);
        if (in_array($agentId, self::OPENCODE_GO_AGENTS, true)) {
            $g = self::opencodeGoLimit($raw);
            if ($g !== null) return !empty($g['newer']);
        }
        if (in_array($agentId, self::OPENCODE_AGENTS, true)) {
            $q = self::opencodeQuota($raw);
            return $q !== null && !empty($q['newer']);
        }
        return false;
    }

    /**
     * A reset time that has only a clock ("resets 3pm") or no time at all (the five-hour fallback) is worked out again at each poll, so
     * once it has passed, the same message would give the next day, and the usage limit would never end. When the stored row has the
     * same message (same fingerprint), the first reset time stays.
     *
     * @param array<string,mixed> $detected
     * @param array<string,mixed>|null $row
     * @return array<string,mixed>
     */
    public static function keepStoredReset(array $detected, ?array $row): array
    {
        if (!is_array($row)) return $detected;
        $stored = (int)($row['reset_at'] ?? 0);
        if ($stored <= 0 || (string)($row['fingerprint'] ?? '') !== (string)($detected['fingerprint'] ?? '')) return $detected;
        // Every form keeps the stored time, a dated one too: once it has passed, the same words must not give next year.
        // A copy of the same words is a NEW limit only when input was typed into the pane after the row was written ('typed_at') and
        // the count of copies on screen grew past the stored count. A taller pane, a redraw or a resize types nothing, so it never counts.
        $typedAfter = (int)($row['typed_at'] ?? 0) > (int)($row['seen_at'] ?? 0);
        $grown = (int)($detected['matchCount'] ?? 0) > (int)($row['matchCount'] ?? 1);
        if ($typedAfter && $grown) return $detected;
        $detected['at'] = $stored;
        return $detected;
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
    /**
     * #1241: the plain log line for a planned quota Continue (or a plan that failed). Pure.
     */
    public static function scheduleTraceLine(string $name, int $at, ?string $error): string
    {
        $when = date('D j M H:i', $at);
        if ($error !== null && $error !== '') {
            return "Usage limit in $name: could not plan the Continue for $when. Reason: $error";
        }
        return "Usage limit in $name: a Continue is planned for $when, when the limit resets.";
    }

    /** #1241: the plain log line for a quota Continue at its time: 'ok' sent, 'busy' typed but not confirmed, 'waiting'. Pure. */
    public static function fireTraceLine(string $name, string $status, string $detail): string
    {
        if ($status === 'ok') return "Usage limit in $name: sent the Continue at the reset time.";
        if ($status === 'waiting') return "Usage limit in $name: the Continue is due but waits, because $detail. It is sent when the screen is ready.";
        return "Usage limit in $name: tried to send the Continue, but " . ($detail !== '' ? $detail : $status) . '.';
    }

    /** #1241: log a waiting Continue once 5 minutes after it is due and once after an hour, not on every tick. Pure. */
    public static function waitLogDue(int $at, int $now, int $tickSeconds = 60): bool
    {
        $late = $now - $at;
        foreach ([300, 3600] as $mark) {
            if ($late >= $mark && $late < $mark + max(1, $tickSeconds)) return true;
        }
        return false;
    }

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

    /**
     * #1290: one plain notice for each new limit that no Continue can clear (an OpenCode Go limit). The person must switch the model, so
     * it is a notice that stays until it is dismissed. It goes away by itself when the limit has no stored row any more.
     *
     * @param array<string,array<string,mixed>> $detections
     * @param array<string,mixed> $previousRows the stored rows before this poll
     * @param array<string,mixed> $rows the stored rows after this poll
     */
    public static function updateGoNotices(array $detections, array $previousRows, array $rows): void
    {
        $id = static fn(string $sid): string => 'quota_go_' . preg_replace('/[^A-Za-z0-9]/', '', $sid);
        foreach (self::newNoticeSessions($detections, $previousRows) as $sid) {
            ActivityService::register($id($sid), 'system', 'OpenCode Go limit reached', ['meta' => ['kind' => 'notice', 'workspaceId' => $sid]]);
            ActivityService::finish($id($sid), self::goLimitNotice(ConfigService::workspaceName($sid) ?: $sid, (string)($detections[$sid]['period'] ?? '')));
        }
        foreach (array_keys($previousRows) as $sid) {
            if (!isset($rows[$sid]) && ActivityService::get($id((string)$sid)) !== null) ActivityService::dismiss($id((string)$sid));
        }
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
        $previousRows = self::readState()['sessions'] ?? [];
        foreach ($previousRows as $prevSid => $prevRow) {
            if (is_array($prevRow)) $previousRows[$prevSid]['typed_at'] = QuotaHoldService::lastTyped((string)$prevSid);
        }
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
                // #1241: every plan (and every failed plan) leaves one plain line, so a missed reset can be traced.
                $err = isset($r['error']) ? (string)$r['error'] : null;
                LogService::log(self::scheduleTraceLine(ConfigService::workspaceName($sid) ?: $sid, $at, $err),
                    $err === null ? LogService::LOG_INFO : LogService::LOG_WARN, 'QuotaDetection');
                return $err === null;
            },
            static function (string $sid): void { ConfigService::clearScheduledContinue($sid, null, 'quota-detect'); },
            $now,
            static fn(string $sid): ?array => self::recentFire($sid),
            $previousRows
        );

        $state = self::stateAfterPoll(self::readState(), $result, $captures, $now);
        self::writeState($state);
        try {
            self::updateGoNotices((array)($result['detections'] ?? []), $previousRows, (array)($state['sessions'] ?? []));
        } catch (\Throwable $e) {
            // The notice is advisory.
        }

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
        // OPENCODE_V2_AGENT.md (#1265): save evidence of an OpenCode 2 queue that is stuck, from the same captures.
        try {
            $result['oc2_stall_bundles'] = count(Opencode2StallCapture::tick($sessions, $captures, $now));
        } catch (\Throwable $e) {
            // Advisory: never disturb the quota result.
        }
        // OPENCODE_V2_AGENT.md (#1406, #1407): a model that gives no answer, and a scheduled job that fails on every run.
        try {
            $result['oc2_notices'] = Opencode2Notices::tick($sessions, $now);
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
        $newProvider = in_array($agentId, array_merge(self::OPENCODE_AGENTS, self::OPENCODE_GO_AGENTS), true) ? self::providerOfModel((string)$newModel) : '';
        if ($newProvider !== '') $providerBySession ??= self::spawnProviders();
        $providerBySession ??= [];
        // M2 of the review of #1419: the full model id decides when both sides know it. The Go plan limit holds every model of the plan, but
        // not a free one; a limit with no recorded provider holds only the model that hit it.
        $isOpencodeStyle = in_array($agentId, array_merge(self::OPENCODE_AGENTS, self::OPENCODE_GO_AGENTS), true);
        $newModelKey = $isOpencodeStyle ? self::modelKey((string)$newModel) : '';
        $differs = static function (string $sid) use ($newProvider, $providerBySession, $stateSessions, $newModel, $newModelKey): bool {
            if ($newProvider === '' && $newModelKey === '') return false;
            $seen = strtolower(trim((string)($stateSessions[$sid]['provider'] ?? '')));
            if ($seen === '') $seen = (string)($providerBySession[$sid] ?? '');
            if ($newProvider !== '' && $seen !== '' && $seen !== $newProvider) return true;
            if ($seen === self::GO_PROVIDER) return self::looksFree((string)$newModel);
            $seenKey = self::modelKey((string)($stateSessions[$sid]['model'] ?? ''));
            return $newModelKey !== '' && $seenKey !== '' && $newModelKey !== $seenKey;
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
            if ((int)($row['reset_at'] ?? 0) <= $now) continue;       // a reset that has passed counts for nothing: skip the liveness check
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

    /** M2: a model name or id as one comparable key: the part after the provider, lower case, letters and digits only. "opencode/big-pickle" and "Big Pickle" give the same key. */
    public static function modelKey(string $model): string
    {
        $model = trim($model);
        $p = strpos($model, '/');
        if ($p !== false) $model = substr($model, $p + 1);
        return (string)preg_replace('/[^a-z0-9]+/', '', strtolower($model));
    }

    /** M2: true when the model id or name marks a free model ("opencode-go/glm-5-free", "Nemotron 3 Ultra Free"). */
    public static function looksFree(string $model): bool
    {
        return preg_match('/(?:^|[\s\/:_-])free$/i', trim($model)) === 1;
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
        // The last row that starts with the input mark is the input box. Text that a person typed there and did not send is not new work.
        $inputRow = -1;
        foreach ($lines as $i => $line) {
            if (preg_match('/^\s*›/u', (string)$line)) $inputRow = $i;
        }
        foreach (array_slice($lines, $hit + 1, null, true) as $at => $row) {
            if ($at === $inputRow) continue;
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

    /**
     * The LAST match of a pattern in the text, with its groups as plain strings (a group that did not match is an empty string), where it
     * starts and ends, and how many matches the pattern has. Null when there is none.
     *
     * @return array{g:list<string>,start:int,end:int,count:int,text:string}|null
     */
    private static function lastMatch(string $re, string $text): ?array
    {
        if (preg_match_all($re, $text, $all, PREG_SET_ORDER | PREG_OFFSET_CAPTURE) < 1) return null;
        $last = $all[count($all) - 1];
        $g = [];
        for ($i = 0; $i <= 8; $i++) $g[$i] = isset($last[$i]) ? (string)$last[$i][0] : '';
        return ['g' => $g, 'start' => (int)$last[0][1], 'end' => (int)$last[0][1] + strlen((string)$last[0][0]), 'count' => count($all), 'text' => (string)$last[0][0]];
    }

    /**
     * Claude: the newest limit message on screen, or null. Only the LAST message counts. A message that has an answer of the agent
     * below it (a row that starts with the Claude answer mark) is old: the task went on after it. Text that a person typed below it,
     * and a clear or a relaunch that removes the screen, do not end a limit by themselves (QUOTA_INJECTION_HOLD.md).
     */
    private static function detectClaude(string $text, int $now): ?array
    {
        $pick = self::claudeNewestMessage($text);
        // A cancel line that is NEWER than the newest limit message ends the limit: the person chose to stop it. An older cancel line is history.
        $cancel = self::lastMatch(self::CLAUDE_NATIVE_CANCELLED, $text);
        if ($cancel !== null && ($pick === null || $cancel['start'] > $pick[1]['start'])) {
            return [
                'source' => 'native-agent-owned',
                'nativeState' => 'cancelled',
                'reason' => 'Claude cancelled its own automatic continue. No plugin schedule was created.',
                'fingerprint' => self::fingerprint($cancel['text'], 'claude-cancelled'),
            ];
        }
        if ($pick === null) return null;
        [$kind, $hit] = $pick;
        if (self::claudeAnswerBelow($text, $hit['end'])) return null;
        $m = $hit['g'];
        $fp = self::fingerprint($hit['text'], 'claude-' . $kind);
        if ($kind === 'native-wait') {
            $at = self::namedDateTime($now, $m[1], (int)$m[2], (int)$m[3], (int)($m[4] ?: 0), $m[5], $m[6]);
            $d = [
                'source' => 'native-agent-owned', 'nativeState' => 'waiting',
                'reason' => 'Claude owns the automatic continue; the plugin must not send a duplicate Continue.',
                'fingerprint' => $fp, 'matchCount' => $hit['count'],
                'label' => trim($m[1] . ' ' . $m[2] . ', ' . $m[3] . ($m[4] !== '' ? ':' . $m[4] : '') . strtolower($m[5]) . 'm' . ($m[6] !== '' ? ' (' . $m[6] . ')' : '')),
            ];
        } elseif ($kind === 'reset') {
            $at = self::namedDateTime($now, $m[1], (int)$m[2], (int)$m[3], (int)($m[4] ?: 0), $m[5], $m[6]);
            $d = [
                'source' => 'native-agent-owned', 'nativeState' => 'reset',
                'reason' => 'Claude reported a native quota reset; provider-owned waiting remains separate from plugin scheduling.',
                'fingerprint' => $fp, 'matchCount' => $hit['count'],
                'label' => trim($m[1] . ' ' . $m[2] . ', ' . $m[3] . ($m[4] !== '' ? ':' . $m[4] : '') . strtolower($m[5]) . 'm (' . $m[6] . ')'),
            ];
        } else {
            $at = self::nextClockTime($now, (int)$m[1], (int)($m[2] ?: 0), $m[3], $m[4]);
            $d = [
                'source' => 'native-agent-owned', 'nativeState' => 'reset',
                'reason' => 'Claude reported a native quota reset; provider-owned waiting remains separate from plugin scheduling.',
                'fingerprint' => $fp, 'clockOnly' => true, 'matchCount' => $hit['count'],
                'label' => trim($m[1] . ($m[2] !== '' ? ':' . $m[2] : '') . strtolower($m[3]) . 'm' . ($m[4] !== '' ? ' (' . $m[4] . ')' : '')),
            ];
        }
        if ($at !== null) $d['at'] = $at;
        return $d;
    }

    /** @return array{0:string,1:array{g:list<string>,start:int,end:int,count:int,text:string}}|null the kind and the match that starts last */
    private static function claudeNewestMessage(string $text): ?array
    {
        $best = null;
        foreach (['native-wait' => self::CLAUDE_NATIVE_WAIT, 'reset' => self::CLAUDE_RESET, 'clock-reset' => self::CLAUDE_CLOCK_RESET] as $kind => $re) {
            $hit = self::lastMatch($re, $text);
            if ($hit !== null && ($best === null || $hit['start'] > $best[1]['start'])) $best = [$kind, $hit];
        }
        return $best;
    }

    /** True when a row of the agent (Claude's answer mark, then text) comes after the offset. */
    private static function claudeAnswerBelow(string $text, int $offset): bool
    {
        $after = TmuxService::plainPaneText(substr($text, $offset));
        // Only the rows above the top rule of the input box are work. The box and the footer under it carry marks of their own.
        foreach (preg_split('/\R/u', $after) ?: [] as $row) {
            if (preg_match('/^\s*[─━]{8,}\s*$/Du', (string)$row)) break;
            if (preg_match('/^\s*[●⏺]\s*\S/u', (string)$row)) return true;
        }
        return false;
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
