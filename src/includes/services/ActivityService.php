<?php
/**
 * <module_context>
 *     <name>ActivityService</name>
 *     <description>Registry of in-flight slow operations (install/upgrade/storage/migrate/start)
 *     at /tmp/unraid-aicliagents/activity/&lt;opId&gt;.json with watchdog stall/timeout
 *     evaluation. Every state change is also published on the Nchan channel
 *     `aicli_activity` so the activity tray updates in real time. T-08/T-09/T-10 —
 *     see docs/specs/ACTIVITY_TRAY.md.</description>
 *     <dependencies>AtomicWriteService, NchanService, LogService</dependencies>
 *     <constraints>Static methods only. Never throws — activity tracking must not break
 *     the operation it observes. Watchdog runs lazily inside list()/get() evaluation
 *     (the polling AJAX path is the republish point — the bash supervisor cannot call
 *     PHP per tick).</constraints>
 * </module_context>
 */

namespace AICliAgents\Services;

require_once __DIR__ . '/HumanIdentity.php';

class ActivityService {

    /** Registry directory (tmpfs — cleared on reboot, which is correct: no op survives one). */
    /** The activity folder: under the state root (the sandbox under test). */
    public static function defaultDir(): string { return SecretPaths::stateRoot() . '/activity'; }

    /** Nchan channel suffix — NchanService::publish prefixes 'aicli_'. */
    const CHANNEL = 'activity';

    /** Watchdog: running entry whose heartbeat is older than this goes `stalled`. */
    const STALL_SECONDS = 120;

    /** Watchdog: per-type hard caps (seconds since startedAt) after which the op is `failed`. */
    const HARD_CAPS = [
        'install' => 1200,   // 20 min — report T-08 prescription
        'upgrade' => 1200,
        'storage' => 3600,
        'migrate' => 3600,
        'start'   => 300,
    ];

    /** Completed (`done`) entries are pruned from list() after this many seconds. */
    const DONE_TTL_SECONDS = 60;

    /** #917: a completed entry with an action for the person (see isInformationOnly()) stays this long at most. */
    const DONE_ACTION_TTL_SECONDS = 604800;

    /**
     * #1312: a Notebook change row from an agent (id `admin_artefacts_*`, with an Open note button) leaves this many seconds
     * after its last change, unless the agent marked it "needs you". The Notebook keeps the change itself.
     */
    const NOTEBOOK_ROW_TTL_SECONDS = 3600;

    /**
     * #830 (John, 2026-10-28): a failed entry whose only button is Dismiss is for
     * information only. It leaves the tray this many seconds after its last change;
     * the event list keeps its record (activity.failed). An entry with an action
     * (Retry, Open note) or marked as a notice that needs the person stays until
     * it is dismissed. See isInformationOnly().
     */
    const FYI_TTL_SECONDS = 300;

    /**
     * Parked state (docs/specs/UPGRADE_ACTIVATION_WITHOUT_CLOSED_SET.md): the
     * op's own work is finished and it now waits for an EXTERNAL condition with
     * no upper bound — e.g. an installed upgrade whose storage layer activates
     * only when the last process running the old version exits. No worker is
     * heartbeating, so a waiting entry is exempt from BOTH the stall detector
     * and the hard cap (which turned a 25-minute open workspace into a false
     * "FAILED: timeout"). A later progress update or finish() moves it on.
     */
    const STATUS_WAITING = 'waiting';

    /**
     * Tier 3 (destructive-proposal) state, PLUGIN_MANAGEMENT_TOOLS.md "Phase 3
     * as built" (2026-09-09): a tool VALIDATED a destructive request and is now
     * waiting for a HUMAN to approve or reject it in the Manager UI — the agent
     * that called the tool never executes it. Like STATUS_WAITING this has no
     * worker heartbeating it, so it is exempt from both the stall detector and
     * the hard cap: a proposal a human has not yet looked at must never be
     * auto-failed by a timer. Unlike every other entry this class writes, a
     * pending item's whole point is to survive the proposing agent's session
     * ending (spec Edge Cases) — see propose()/approve()/reject() below.
     */
    const STATUS_PENDING_APPROVAL = 'pending_approval';
    /** meta.card limits (cleanCard): one text, and the lines of a process chain. */
    const CARD_MAX_TEXT = 4000;
    const CARD_MAX_LINES = 20;
    const FILES_MAX_GROUPS = 12;
    const FILES_MAX_PATHS = 20;

    /**
     * True while listAll() still runs its own evaluate() pass, one release
     * after sweep() shipped (2026-09-11, docs/specs/EVENT_FIRST_RECONCILIATION.md
     * "Rules for the supervisor tick"). The supervisor now drives the watchdog
     * on its own 30 s tick, so a browser poll is no longer load-bearing for a
     * stall/timeout transition — but listAll() keeps evaluating too, for one
     * release, as a safety net while the sweep is observed in production.
     * Remove the evaluate() call inside listAll() (and this constant) in the
     * release AFTER that observation period.
     */
    const LIST_EVALUATES = true;

    /** The folder of the stored rows (TrayGrouping keeps its lock files there). */
    public static function storeDir(): string { return self::dir(); }

    private static function dir(): string {
        // Test hook: PHPUnit isolates writes away from the live tmpfs tree.
        $env = getenv('AICLI_ACTIVITY_DIR');
        return ($env !== false && $env !== '') ? $env : self::defaultDir();
    }

    /** opId is used as a filename — restrict to a safe charset. Returns null when invalid. */
    private static function safeOpId($opId): ?string {
        $opId = (string)$opId;
        return preg_match('/^[A-Za-z0-9][A-Za-z0-9_.-]{0,127}$/D', $opId) ? $opId : null;
    }

    private static function pathFor(string $opId): string {
        return self::dir() . "/$opId.json";
    }

    /**
     * Create (or recreate) an activity entry. Always resets startedAt/heartbeatAt.
     * $extra may carry pid/pgid (for cancel), recovery, meta, progress, step.
     */
    public static function register(string $opId, string $type, string $label, array $extra = []): ?array {
        $opId = self::safeOpId($opId);
        if ($opId === null) return null;
        $now = time();
        $entry = array_merge([
            'opId'        => $opId,
            'type'        => $type,
            'label'       => $label,
            'step'        => '',
            'progress'    => 0,
            'status'      => 'running',
            'startedAt'   => $now,
            'heartbeatAt' => $now,
            'error'       => null,
            'recovery'    => null,
        ], $extra);
        if (isset($entry['meta']) && is_array($entry['meta'])) {
            $entry['meta'] = self::cleanMeta($entry['meta']);
        }
        // NOTICE_TRAY_SETTINGS.md (#1311): in the mode "Daily summary" a routine guard record is not a row of its own. One
        // summary notice for the day takes its place and counts it. The caller's later finish() finds no row and does nothing.
        if (TrayVisibility::isDailyFold($entry)) {
            // The count is read, raised and written under one lock, so parallel writers lose no count. The push waits until the lock is free.
            $summary = TrayVisibility::withDailyLock(self::dir(), function () use ($entry, $now): ?array {
                $fold = TrayVisibility::dailySummaryFor($entry);
                if ($fold === null) return null;
                $summary = [
                    'opId' => $fold['opId'], 'type' => 'admin', 'label' => $fold['label'], 'step' => '', 'progress' => 100,
                    'status' => 'done', 'startedAt' => $now, 'heartbeatAt' => $now, 'error' => null, 'recovery' => null,
                    'meta' => ['kind' => 'notice', 'group' => 'guard_routine', 'daily' => true, 'count' => $fold['count'], 'cancel' => 'none',
                        'by' => ['agentName' => 'Plugin']],
                ];
                self::stampActor($summary);
                self::save($summary, false);
                return $summary;
            });
            if ($summary !== null) {
                self::publish($summary);
                // The folded row is not stored, but the ledger keeps its event, so an agent that subscribes still hears about it.
                // The copy is a finished record (no finish() follows a folded row) and carries the actor, like a stored row.
                $copy = $entry;
                $copy['status'] = 'done';
                $copy['progress'] = 100;
                self::stampActor($copy);
                self::publishLedgerOnly($copy);
                return $summary;
            }
        }
        // #1566: a background program takes over the row of a task that a person started. The person stays the one who started it.
        if (!isset($entry['actor'])) {
            $prior = self::get($opId);
            if (is_array($prior) && !in_array($prior['status'] ?? '', ['done', 'failed'], true) && is_string($prior['actor'] ?? null)) $entry['actor'] = $prior['actor'];
        }
        self::stampActor($entry);
        self::stampDebugConsole($entry);
        self::save($entry);
        return $entry;
    }

    /**
     * #1199: meta.debugConsole is true while the recovery or the error text names the Debug Console.
     * The tray shows its "Open Debug Console" button from this flag, not from the sentence.
     *
     * @param array<string,mixed> $entry
     */
    private static function stampDebugConsole(array &$entry): void {
        $named = false;
        $failed = ($entry['status'] ?? '') === 'failed';
        foreach (['recovery', 'error'] as $k) {
            if (isset($entry[$k]) && is_string($entry[$k]) && stripos($entry[$k], 'Debug Console') !== false) $named = true;
        }
        $meta = (isset($entry['meta']) && is_array($entry['meta'])) ? $entry['meta'] : [];
        if ($named && $failed) {
            $meta['debugConsole'] = true;
        } else {
            unset($meta['debugConsole']);
        }
        if ($meta === []) unset($entry['meta']); else $entry['meta'] = $meta;
    }

    /**
     * Tray fields in `meta` (docs/specs/ACTIVITY_TRAY_PLAIN_NOTICES.md):
     *   kind      'job' (default) | 'record' | 'notice' - a finished record of a change
     *             shows its age in place of the pill; a notice needs the person.
     *   by        ['agentName' => ..., 'workspaceName' => ...] - who made the change.
     *   statement the full sentence of a proposal (the title is a short question).
     *   cancel    'none' - Cancel only flips the row, so the tray draws no button.
     * A bad value is dropped (kind falls back to 'job'); every other meta key passes through.
     *
     * @param array<string,mixed> $meta
     * @return array<string,mixed>
     */
    private static function cleanMeta(array $meta): array {
        if (array_key_exists('kind', $meta)) {
            $k = is_string($meta['kind']) ? $meta['kind'] : '';
            $meta['kind'] = in_array($k, ['job', 'record', 'notice'], true) ? $k : 'job';
        }
        if (array_key_exists('by', $meta)) {
            $by = [];
            if (is_array($meta['by'])) {
                foreach (['agentName', 'workspaceName'] as $f) {
                    if (isset($meta['by'][$f]) && is_scalar($meta['by'][$f]) && trim((string)$meta['by'][$f]) !== '') {
                        $by[$f] = trim((string)$meta['by'][$f]);
                    }
                }
            }
            if ($by === []) unset($meta['by']); else $meta['by'] = $by;
        }
        if (array_key_exists('statement', $meta)) {
            if (is_scalar($meta['statement']) && trim((string)$meta['statement']) !== '') {
                $meta['statement'] = trim((string)$meta['statement']);
            } else {
                unset($meta['statement']);
            }
        }
        if (array_key_exists('cancel', $meta)) {
            if ($meta['cancel'] === 'none') $meta['cancel'] = 'none'; else unset($meta['cancel']);
        }
        if (array_key_exists('files', $meta)) {
            $files = self::cleanFiles($meta['files']);
            if ($files === []) unset($meta['files']); else $meta['files'] = $files;
        }
        if (array_key_exists('card', $meta)) {
            $card = self::cleanCard($meta['card']);
            if ($card === null) unset($meta['card']); else $meta['card'] = $card;
        }
        return $meta;
    }

    /**
     * #1184 meta.files: the files a notice is about, grouped by agent and folder, for the tray's closed "Show files" list.
     * Each group is {label, count, paths[]}: a short label, the number of files, and at most FILES_MAX_PATHS paths.
     * A summary string never carries these paths. At most FILES_MAX_GROUPS groups stay.
     *
     * @return list<array{label:string,count:int,paths:list<string>}>
     */
    private static function cleanFiles(mixed $files): array {
        if (!is_array($files)) return [];
        $out = [];
        foreach (array_slice(array_values($files), 0, self::FILES_MAX_GROUPS) as $g) {
            if (!is_array($g)) continue;
            $label = self::cardText($g['label'] ?? '');
            if ($label === '') continue;
            $paths = [];
            foreach (array_slice(is_array($g['paths'] ?? null) ? array_values($g['paths']) : [], 0, self::FILES_MAX_PATHS) as $p) {
                $p = self::cardText($p);
                if ($p !== '') $paths[] = $p;
            }
            $out[] = ['label' => $label, 'count' => max(count($paths), (int)($g['count'] ?? 0)), 'paths' => $paths];
        }
        return $out;
    }

    /** One string of a card: scalar only, trimmed, cut at CARD_MAX_TEXT characters. */
    private static function cardText(mixed $v): string {
        if (!is_scalar($v)) return '';
        $t = trim((string)$v);
        return function_exists('mb_substr') ? mb_substr($t, 0, self::CARD_MAX_TEXT) : substr($t, 0, self::CARD_MAX_TEXT);
    }

    /**
     * meta.card (ACTIVITY_TRAY_PLAIN_NOTICES.md "Structured approval card"): the structured block a proposal can carry
     * for the tray to draw in place of the plain statement. Only the known keys stay; every value is a string; a text is
     * cut at CARD_MAX_TEXT characters, a list at its own limit (a process chain at 20 lines). A card with no subject
     * name and no facts is dropped, so the tray falls back to the statement.
     *
     * @return array<string,mixed>|null
     */
    private static function cleanCard(mixed $card): ?array {
        if (!is_array($card)) return null;
        $out = [];
        $subject = is_array($card['subject'] ?? null) ? $card['subject'] : [];
        $name = self::cardText($subject['name'] ?? '');
        if ($name !== '') {
            $out['subject'] = ['name' => $name];
            $detail = self::cardText($subject['detail'] ?? '');
            if ($detail !== '') $out['subject']['detail'] = $detail;
        }
        $facts = [];
        foreach (array_slice(is_array($card['facts'] ?? null) ? array_values($card['facts']) : [], 0, 12) as $f) {
            if (!is_array($f)) continue;
            $label = self::cardText($f['label'] ?? '');
            if ($label === '') continue;
            $fact = ['label' => $label];
            $chips = [];
            foreach (array_slice(is_array($f['chips'] ?? null) ? array_values($f['chips']) : [], 0, 12) as $c) {
                $c = self::cardText($c);
                if ($c !== '') $chips[] = $c;
            }
            if ($chips !== []) $fact['chips'] = $chips;
            $factLines = [];
            foreach (array_slice(is_array($f['lines'] ?? null) ? array_values($f['lines']) : [], 0, 12) as $l) {
                $l = self::cardText($l);
                if ($l !== '') $factLines[] = $l;
            }
            if ($factLines !== []) $fact['lines'] = $factLines;
            foreach (['value', 'badge'] as $k) {
                $v = self::cardText($f[$k] ?? '');
                if ($v !== '') $fact[$k] = $v;
            }
            if (isset($fact['badge'])) $fact['tone'] = (($f['tone'] ?? '') === 'warn') ? 'warn' : 'ok';
            if (count($fact) > 1) $facts[] = $fact;
        }
        if ($facts !== []) $out['facts'] = $facts;
        $quotes = [];
        $rawQuotes = is_array($card['quotes'] ?? null) ? array_values($card['quotes']) : [];
        if (is_array($card['quote'] ?? null)) array_unshift($rawQuotes, $card['quote']);
        foreach (array_slice($rawQuotes, 0, 3) as $q) {
            if (!is_array($q)) continue;
            $text = self::cardText($q['text'] ?? '');
            if ($text === '') continue;
            $quotes[] = ['label' => self::cardText($q['label'] ?? ''), 'text' => $text];
        }
        if ($quotes !== []) $out['quotes'] = $quotes;
        $effect = self::cardText($card['effect'] ?? '');
        if ($effect !== '') $out['effect'] = $effect;
        $tech = [];
        foreach (array_slice(is_array($card['technical'] ?? null) ? array_values($card['technical']) : [], 0, 12) as $t) {
            if (!is_array($t)) continue;
            $label = self::cardText($t['label'] ?? '');
            if ($label === '') continue;
            $row = ['label' => $label, 'mono' => !empty($t['mono'])];
            $lines = [];
            foreach (array_slice(is_array($t['lines'] ?? null) ? array_values($t['lines']) : [], 0, self::CARD_MAX_LINES) as $l) {
                $l = self::cardText($l);
                if ($l !== '') $lines[] = $l;
            }
            if ($lines !== []) $row['lines'] = $lines;
            $v = self::cardText($t['value'] ?? '');
            if ($v !== '') $row['value'] = $v;
            if (isset($row['lines']) || isset($row['value'])) $tech[] = $row;
        }
        if ($tech !== []) $out['technical'] = $tech;
        // AGENT_COMMAND_INJECTION.md R5: the answers the row offers instead of Approve and Reject. Only the three known words stay.
        $actions = array_values(array_intersect(['once', 'always', 'block'], is_array($card['actions'] ?? null) ? array_map('strval', array_filter($card['actions'], 'is_scalar')) : []));
        if ($actions !== []) $out['actions'] = $actions;
        if (!isset($out['subject']) && !isset($out['facts'])) return null;
        return $out;
    }


    /**
     * docs/specs/HUMAN_ACTOR_IDENTITY.md R4: a record made by a person's web request names the person in
     * `actor`, for example "root (John)". A record from an agent, a cron job or a worker has no person,
     * so it gets no field. A caller that sets `actor` itself keeps its value.
     *
     * @param array<string,mixed> $entry
     */
    private static function stampActor(array &$entry): void {
        if (isset($entry['actor']) && is_string($entry['actor']) && $entry['actor'] !== '') return;
        unset($entry['actor']);
        try {
            $who = HumanIdentity::name();
            if ($who === '') $who = HumanIdentity::starterOfThisProgram();   // #1566
        } catch (\Throwable $e) {
            $who = '';
        }
        if ($who !== '') $entry['actor'] = $who;
    }

    /**
     * Add the signed-in person to a set of fields, under $key (approvedBy, rejectedBy), when one is known.
     *
     * @param array<string,mixed> $fields
     * @return array<string,mixed>
     */
    private static function withActor(array $fields, string $key): array {
        try {
            $who = HumanIdentity::name();
        } catch (\Throwable $e) {
            $who = '';
        }
        if ($who !== '') $fields[$key] = $who;
        return $fields;
    }

    /**
     * A raw step name in words, for a person (docs/specs/ACTIVITY_TRAY_PLAIN_NOTICES.md R8).
     * Mirrors STEP_LABELS in src/assets/ui/activity-tray.js. Done words give ''.
     */
    public static function stepInWords(string $step): string {
        $step = trim($step);
        if ($step === '') return '';
        $map = [
            'queued'               => 'Queued',
            'running'              => 'Running',
            'preparing'            => 'Preparing environment',
            'mounting_agent'       => 'Mounting agent storage',
            'mounting_home'        => 'Mounting home storage',
            'mounting_home_queued' => 'Mounting home storage (queued)',
            'launching_ttyd'       => 'Starting terminal server',
            'starting_agent'       => 'Launching agent',
            'retrying'             => 'Retrying',
        ];
        $key = strtolower($step);
        if (in_array($key, ['done', 'completed'], true)) return '';
        if (isset($map[$key])) return $map[$key];
        if (preg_match('/^[a-z0-9]+(_[a-z0-9]+)+$/D', $step)) return ucfirst(str_replace('_', ' ', $step));
        return $step;
    }

    /**
     * Merge $fields into an entry and refresh heartbeatAt. Creates the entry on
     * the fly when missing and $fields carries a 'type' (lets choke-point callers
     * like setInstallStatus wire in with a single call). 'type' and 'label' are
     * creation-only defaults — when the entry already exists (e.g. install-bg.php
     * registered it with a richer label), they are NOT overwritten.
     * Returns the entry or null.
     */
    public static function update(string $opId, array $fields): ?array {
        $opId = self::safeOpId($opId);
        if ($opId === null) return null;
        $entry = self::read($opId);
        if ($entry === null) {
            if (empty($fields['type'])) return null;
            return self::register($opId, (string)$fields['type'], (string)($fields['label'] ?? $opId), $fields);
        }
        unset($fields['type'], $fields['label']); // creation-only defaults
        // A progress update on a stalled or waiting op means it woke up — return
        // to running (a waiting op resumes when its external condition clears).
        $cur = $entry['status'] ?? '';
        if (($cur === 'stalled' || $cur === self::STATUS_WAITING) && !isset($fields['status'])) {
            $fields['status'] = 'running';
        }
        // meta merges key by key, so an update that sets one tray field (kind, by,
        // statement, cancel) does not drop the keys the entry already holds.
        if (isset($fields['meta']) && is_array($fields['meta'])) {
            $old = (isset($entry['meta']) && is_array($entry['meta'])) ? $entry['meta'] : [];
            $fields['meta'] = self::cleanMeta(array_merge($old, $fields['meta']));
        }
        $entry = array_merge($entry, $fields);
        self::stampDebugConsole($entry);
        $entry['heartbeatAt'] = time();
        self::save($entry);
        return $entry;
    }

    /** Refresh heartbeatAt only (no state change, no Nchan publish — heartbeats are cheap). */
    public static function heartbeat(string $opId): void {
        $opId = self::safeOpId($opId);
        if ($opId === null) return;
        $entry = self::read($opId);
        if ($entry === null) return;
        $entry['heartbeatAt'] = time();
        if (($entry['status'] ?? '') === 'stalled') {
            $entry['status'] = 'running';
            self::save($entry); // status change — publish
            return;
        }
        self::save($entry, false);
    }

    /**
     * #571: run a long shell command and keep the tray entry alive while it runs.
     *
     * A bake (mksquashfs onto the boot disk) can run for many minutes and writes
     * nothing the parent sees. A plain exec() left heartbeatAt still, and after
     * STALL_SECONDS the tray said "stalled" for a healthy job. This runs the
     * command with proc_open and, every $interval seconds while the child process
     * is alive, refreshes the heartbeat of $opId. When the bake reports a percentage
     * (the file named in AICLI_BAKE_PCT_FILE, written by atomic_write_layer.sh),
     * the step text carries it. When the child ends or dies, the heartbeats stop,
     * so a really dead bake still turns "stalled" by the normal watchdog.
     *
     * $opId may be null or name no entry (a heartbeat on a missing entry is a no-op).
     * Returns [exit code, output lines]; only stdout is read; the caller adds its own
     * stderr redirect to $cmd (2>&1 or 2>/dev/null), as it did with exec().
     *
     * @return array{0:int,1:array<int,string>}
     */
    public static function runWatched(string $cmd, ?string $opId, int $interval = 15, string $stepWords = ''): array {
        $pctFile = tempnam(sys_get_temp_dir(), 'aicli-bakepct-');
        if ($pctFile === false) $pctFile = '';
        $env = $pctFile !== '' ? 'export AICLI_BAKE_PCT_FILE=' . escapeshellarg($pctFile) . '; ' : '';
        $proc = @proc_open($env . $cmd, [1 => ['pipe', 'w']], $pipes);
        if (!is_resource($proc)) {
            if ($pctFile !== '') { @unlink($pctFile); @unlink($pctFile . '.bytes'); }
            return [127, []];
        }
        stream_set_blocking($pipes[1], false);
        $buf = '';
        $rc = -1;
        $lastBeat = time();
        $lastStep = '';
        while (true) {
            $r = [$pipes[1]]; $w = null; $e = null;
            @stream_select($r, $w, $e, 1);
            $chunk = @stream_get_contents($pipes[1]);
            if (is_string($chunk) && $chunk !== '') $buf .= $chunk;
            $st = proc_get_status($proc);
            if (!$st['running']) {
                if ($st['exitcode'] !== -1) $rc = (int)$st['exitcode'];
                break;
            }
            if ($opId !== null && (time() - $lastBeat) >= $interval) {
                $lastBeat = time();
                $pct = -1;
                $bytes = -1;
                if ($pctFile !== '') {
                    $raw = trim((string)@file_get_contents($pctFile));
                    if ($raw !== '' && ctype_digit($raw)) $pct = min(100, (int)$raw);
                    $rawB = trim((string)@file_get_contents($pctFile . '.bytes'));
                    if ($rawB !== '' && ctype_digit($rawB)) $bytes = (int)$rawB;
                }
                $step = $stepWords !== '' ? self::bakeStepText($stepWords, $pct, $bytes) : '';
                if ($step !== '' && $step !== $lastStep) {
                    $lastStep = $step;
                    self::update($opId, ['step' => $step]);
                } else {
                    self::heartbeat($opId);
                }
            }
        }
        $tail = @stream_get_contents($pipes[1]);
        if (is_string($tail)) $buf .= $tail;
        fclose($pipes[1]);
        $closeRc = proc_close($proc);
        if ($rc === -1) $rc = $closeRc;
        if ($pctFile !== '') { @unlink($pctFile); @unlink($pctFile . '.bytes'); }
        $lines = $buf === '' ? [] : explode("\n", rtrim($buf, "\n"));
        return [$rc, $lines];
    }

    /** The wording of an install that a server restart stopped (#824). */
    const INTERRUPTED_ERROR = 'The upgrade was stopped by a server restart before it finished. The previous version is still in use.';
    const INTERRUPTED_RECOVERY = 'Start the upgrade again from the Agent Store.';

    /** #824: import once per process. */
    private static bool $interruptedImported = false;

    /**
     * #824: the shutdown handler (src/scripts/storage/shutdown_installs.sh) copies
     * each install it had to stop to <state>/interrupted-<opId>.json on flash. The
     * tray folder is in RAM and empty after the boot, so without this the person
     * never learns the upgrade was lost. Each record becomes a failed tray entry
     * once, and the record is removed. AICLI_INTERRUPTED_DIR is the test seam; a
     * suite that redirects AICLI_ACTIVITY_DIR without it never reads the live flash.
     */
    public static function importInterrupted(): int {
        if (self::$interruptedImported) return 0;
        self::$interruptedImported = true;
        $dir = getenv('AICLI_INTERRUPTED_DIR');
        if ($dir === false || $dir === '') {
            $act = getenv('AICLI_ACTIVITY_DIR');
            if ($act !== false && $act !== '') return 0;
            require_once __DIR__ . '/StoragePathResolver.php';
            $dir = dirname(StoragePathResolver::degradedStatePath());
        }
        $n = 0;
        $bootTime = self::bootTime();
        foreach (glob($dir . '/interrupted-install_*.json') ?: [] as $file) {
            // #852: a record written in THIS boot belongs to a shutdown that is still
            // running. A page that reads the tray then must not take it into the RAM
            // tray, which the reboot erases. It stays on flash for the next boot.
            $mtime = @filemtime($file);
            if ($bootTime > 0 && $mtime !== false && $mtime >= $bootTime) continue;
            $rec = @json_decode((string)@file_get_contents($file), true);
            @unlink($file);
            $opId = is_array($rec) ? self::safeOpId($rec['opId'] ?? '') : null;
            if ($opId === null) continue;
            self::fail($opId, self::INTERRUPTED_ERROR, self::INTERRUPTED_RECOVERY, [
                'type'  => (string)($rec['type'] ?? 'upgrade'),
                'label' => (string)($rec['label'] ?? $opId),
                // #830: a notice, so it stays until the person has seen it; it is made at boot.
                'meta'  => ['kind' => 'notice'],
            ]);
            $n++;
        }
        return $n;
    }

    /** Test hook: let the next listAll() import again. */
    public static function resetInterruptedImport(): void { self::$interruptedImported = false; }

    /** #852 test seam: the boot time in epoch seconds. Null reads /proc/uptime. */
    public static ?int $bootTimeOverride = null;

    /** Epoch seconds of the current boot; 0 when unknown (then every record is imported). */
    private static function bootTime(): int {
        if (self::$bootTimeOverride !== null) return self::$bootTimeOverride;
        $up = (float)strtok((string)@file_get_contents('/proc/uptime'), ' ');
        return $up > 0 ? time() - (int)$up : 0;
    }

    /**
     * #823: the step text of a running bake. mksquashfs 4.5 (prod01) redraws its
     * percent into a file only now and then, so the percent can stand still for
     * minutes on a healthy bake. The size of the layer written so far always grows,
     * so it goes beside the percent: "Baking SquashFS delta (64%, 41 MB written)".
     * Returns '' when there is nothing to show (no percent, under 1 MB). Pure.
     */
    public static function bakeStepText(string $stepWords, int $pct, int $bytes): string {
        $parts = [];
        if ($pct >= 0) $parts[] = min(100, $pct) . '%';
        $mb = $bytes >= 1048576 ? intdiv($bytes, 1048576) : 0;
        if ($mb > 0) $parts[] = $mb . ' MB written';
        return $parts === [] ? '' : $stepWords . ' (' . implode(', ', $parts) . ')';
    }

    /**
     * Terminal success: status done, progress 100. The step stays empty unless the
     * caller has a result that carries information ("Checked 14 agents in 6 s"):
     * the DONE pill already says it is done, and a leftover step would be stale.
     */
    public static function finish(string $opId, string $step = ''): ?array {
        return self::update($opId, ['status' => 'done', 'progress' => 100, 'step' => $step, 'error' => null]);
    }

    /**
     * Park the op: its own work is done, it waits for an external condition
     * with no upper bound (see STATUS_WAITING). Exempt from stall/hard-cap
     * evaluation; dismissable; revived to running by the next progress update;
     * finished by finish(). No-op when the entry does not exist.
     */
    public static function wait(string $opId, string $step, int $progress = 99): ?array {
        $opId = self::safeOpId($opId);
        if ($opId === null || self::read($opId) === null) return null;
        return self::update($opId, [
            'status'   => self::STATUS_WAITING,
            'step'     => $step,
            'progress' => max(0, min(99, $progress)),
            'error'    => null,
        ]);
    }

    /**
     * Tier 3 (PLUGIN_MANAGEMENT_TOOLS.md "Phase 3 as built"): write a PENDING
     * item describing a destructive action a tool has already fully VALIDATED
     * but never executes itself. This IS the tray entry a human sees and acts
     * on — there is no separate audit write the way Tier 2's
     * recordChangeAudit() adds on top of the actual mutation, because here
     * nothing has happened yet.
     *
     * $params carries EXACTLY what approve() will execute later — re-reading
     * the target's live state at approval time would let it drift from what
     * the human actually read and approved. $caller/$description are for the
     * human reading the tray, never used to decide whether to execute.
     *
     * @param array<string,mixed> $params  What approve() will execute, verbatim.
     * @param array{workspaceId?:string,agentId?:string,name?:string} $caller
     * @param array{label?:string,card?:array<string,mixed>} $tray  A short question for the row title, for example
     *        'Delete workspace "home-homelab"?'. When it is set, $description (the full
     *        statement of what approval does) moves to meta.statement and the tray draws it
     *        under the title; without it the title is $description, as before.
     */
    public static function propose(string $opId, string $tool, string $description, array $params, array $caller = [], array $tray = []): ?array {
        $opId = self::safeOpId($opId);
        if ($opId === null) return null;
        $now = time();
        $question = trim((string)($tray['label'] ?? ''));
        $entry = [
            'opId'        => $opId,
            'type'        => 'proposal',
            'label'       => $question !== '' ? $question : $description,
            'step'        => 'Waiting for approval',
            'progress'    => 0,
            'status'      => self::STATUS_PENDING_APPROVAL,
            'startedAt'   => $now,
            'heartbeatAt' => $now,
            'error'       => null,
            'recovery'    => null,
            'meta'        => [
                'tool'        => $tool,
                'description' => $description,
                'params'      => $params,
                'proposedAt'  => $now,
                'workspaceId' => (string)($caller['workspaceId'] ?? ''),
                'agentId'     => (string)($caller['agentId'] ?? ''),
            ],
        ];
        if ($question !== '') $entry['meta']['statement'] = $description;
        if (isset($tray['card'])) {
            $card = self::cleanCard($tray['card']);
            if ($card !== null) $entry['meta']['card'] = $card;
        }
        self::save($entry);
        return $entry;
    }

    /**
     * A human clicked Approve. Atomically (best-effort — see class module
     * constraints on locking) transitions PENDING_APPROVAL -> 'approved' and
     * hands back the full entry (with its 'meta' — tool/params — intact) so
     * the caller (AdminService::approvePending()) can execute the recorded
     * action and then call finish()/fail(). Returns null when there is no
     * such entry OR it is not currently pending — in particular a SECOND
     * approve click on an already-approved/finished item is refused here
     * rather than executing twice. Never re-reads the proposing workspace or
     * agent: only this on-disk entry, so approval never depends on the
     * proposer's session still being alive (spec Edge Cases).
     */
    public static function approve(string $opId): ?array {
        $opId = self::safeOpId($opId);
        if ($opId === null) return null;
        // Forgejo test-coverage review G1: the check and the write are ONE step under a
        // lock, so a double click (or two tabs) hands the entry to exactly one caller.
        return self::transitionIf(
            $opId,
            [self::STATUS_PENDING_APPROVAL],
            self::withActor(['status' => 'approved', 'step' => 'Approved — running'], 'approvedBy')
        );
    }

    /**
     * Compare-and-set: change an entry only while its status is one of $fromStatuses, and
     * hand back the changed entry. The read, the check and the write happen under one
     * non-blocking flock (polled with a deadline, never a blocking flock), so two callers
     * that race for one entry cannot both win. Returns null when there is no such entry, its
     * status is not in $fromStatuses, or the lock could not be taken in time (the caller then
     * treats it as "someone else is acting on it").
     *
     * @param list<string>        $fromStatuses
     * @param array<string,mixed> $fields        merged with update() semantics
     */
    public static function transitionIf(string $opId, array $fromStatuses, array $fields): ?array {
        $opId = self::safeOpId($opId);
        if ($opId === null) return null;
        $dir = self::dir();
        if (!is_dir($dir)) @mkdir($dir, 0755, true);
        $lock = @fopen($dir . '/transition.lock', 'c');
        if ($lock === false) return null;
        try {
            $deadline = microtime(true) + 5.0;
            while (!@flock($lock, LOCK_EX | LOCK_NB)) {
                if (microtime(true) >= $deadline) return null;
                usleep(10000);
            }
            $entry = self::read($opId);
            if ($entry === null || !in_array((string)($entry['status'] ?? ''), $fromStatuses, true)) return null;
            return self::update($opId, $fields);
        } finally {
            @flock($lock, LOCK_UN);
            @fclose($lock);
        }
    }

    /**
     * A human clicked Reject (or dismissed a proposal). Discards the pending
     * item WITHOUT executing it — marks it 'failed' with $reason as the error
     * so the tray shows why, the same terminal shape cancel() leaves behind.
     * Returns false when there is no such entry or it was not pending (e.g.
     * already approved/executed), so a caller can tell "nothing to reject"
     * from "rejected".
     */
    public static function reject(string $opId, string $reason = 'rejected by user'): bool {
        $opId = self::safeOpId($opId);
        if ($opId === null) return false;
        // Same lock as approve(): Approve and Reject together can never both succeed.
        return self::transitionIf($opId, [self::STATUS_PENDING_APPROVAL], self::withActor(['status' => 'failed', 'error' => $reason], 'rejectedBy')) !== null;
    }

    /**
     * Terminal failure. Creates the entry when missing (auto-launch failures can
     * fire before any register — T-10). $extra may set meta/recovery/type/label.
     */
    public static function fail(string $opId, string $error, ?string $recovery = null, array $extra = []): ?array {
        $opId = self::safeOpId($opId);
        if ($opId === null) return null;
        $fields = array_merge($extra, [
            'status'   => 'failed',
            'error'    => $error,
            'recovery' => $recovery,
        ]);
        if (self::read($opId) === null) {
            return self::register($opId, (string)($extra['type'] ?? 'start'), (string)($extra['label'] ?? $opId), $fields);
        }
        return self::update($opId, $fields);
    }

    /** Read + watchdog-evaluate a single entry. */
    public static function get(string $opId): ?array {
        $opId = self::safeOpId($opId);
        if ($opId === null) return null;
        $entry = self::read($opId);
        return $entry === null ? null : self::evaluate($entry);
    }

    /**
     * All entries, watchdog-evaluated. The supervisor tick's sweep() (above)
     * is now the primary watchdog driver (docs/specs/EVENT_FIRST_RECONCILIATION.md);
     * this method still evaluates too, for one release, guarded by
     * LIST_EVALUATES — see that constant's doc comment. Done entries older
     * than DONE_TTL_SECONDS are pruned either way.
     */
    public static function listAll(): array {
        self::importInterrupted();
        $out = [];
        foreach (glob(self::dir() . '/*.json') ?: [] as $file) {
            $entry = @json_decode((string)@file_get_contents($file), true);
            if (!is_array($entry) || empty($entry['opId'])) continue;
            $entry = self::evaluate($entry);
            if ($entry === null) continue; // pruned
            $out[] = $entry;
        }
        usort($out, function ($a, $b) {
            return ($b['startedAt'] ?? 0) <=> ($a['startedAt'] ?? 0);
        });
        return $out;
    }

    /**
     * The supervisor-tick watchdog (docs/specs/EVENT_FIRST_RECONCILIATION.md
     * "Rules for the supervisor tick"): the same running->stalled->failed and
     * done-pruning transitions evaluate()/listAll() already drive, plus the
     * orphan storage-job finish (SupervisorService::syncJobActivities()) and
     * the stale install-marker unlink (UpgradeRelaunchService::
     * reapStaleInstallMarkers()) — both moved OUT of a read path (list_activities,
     * list_active_installs) so they run with no browser open at all. Called
     * from src/scripts/supervisor/activity-sweep.php every 30 s. Never throws:
     * a sweep miss must never break the tick that ran it.
     *
     * @return array{stalled:int,failed:int,pruned:int}
     */
    public static function sweep(): array {
        $counts = ['stalled' => 0, 'failed' => 0, 'pruned' => 0];
        foreach (glob(self::dir() . '/*.json') ?: [] as $file) {
            $entry = @json_decode((string)@file_get_contents($file), true);
            if (!is_array($entry) || empty($entry['opId'])) continue;
            $before = (string)($entry['status'] ?? '');
            $after  = self::evaluate($entry);
            if ($after === null) { $counts['pruned']++; continue; }
            $afterStatus = (string)($after['status'] ?? '');
            if ($before === $afterStatus) continue;
            if ($afterStatus === 'stalled') $counts['stalled']++;
            elseif ($afterStatus === 'failed') $counts['failed']++;
        }

        if (class_exists('\AICliAgents\Services\SupervisorService')) {
            try {
                \AICliAgents\Services\SupervisorService::syncJobActivities();
            } catch (\Throwable $e) {
                // Best-effort — a bridge fault must never break the rest of the sweep.
            }
        }

        if (class_exists('\AICliAgents\Services\UpgradeRelaunchService')) {
            try {
                \AICliAgents\Services\UpgradeRelaunchService::reapStaleInstallMarkers();
            } catch (\Throwable $e) {
                // Best-effort — same reasoning.
            }
        }

        // AGENT_COMMAND_INJECTION.md R9: a command request that nobody answered in 30 minutes ends "Expired".
        if (class_exists('\AICliAgents\Services\CommandApprovalService')) {
            try {
                \AICliAgents\Services\CommandApprovalService::sweepExpired();
            } catch (\Throwable $e) {
                // Best-effort — the next sweep tries again.
            }
        }

        // APPROVAL_LIMITS.md R3 (#1321): a proposal that nobody answered for approval_expiry_days ends "Expired".
        if (class_exists('\AICliAgents\Services\ApprovalLimitService')) {
            try {
                \AICliAgents\Services\ApprovalLimitService::sweepExpired();
            } catch (\Throwable $e) {
                // Best-effort — the next sweep tries again.
            }
        }

        return $counts;
    }

    /** Remove a finished/stalled/failed entry. Running entries must be cancelled first. */
    /**
     * Why an entry cannot be dismissed now, in words for the person. Null means
     * that dismiss is allowed (or that the entry is gone).
     *
     * - running: the work is not finished. Cancel it first.
     * - pending_approval: a decision is open. Reject it, do not hide it.
     * - approved: the approved action is being carried out. Its record must stay
     *   until it ends (#763). The executor's finish/fail would recreate a bare row.
     */
    public static function dismissRefusal(string $opId): ?string {
        $opId = self::safeOpId($opId);
        if ($opId === null) return 'invalid opId';
        $entry = self::get($opId);
        if ($entry === null) return null;
        switch ($entry['status'] ?? '') {
            case 'running':
                return 'Cannot dismiss a running activity. Cancel it first.';
            case self::STATUS_PENDING_APPROVAL:
                return 'Cannot dismiss a proposal that waits for a decision. Approve it or reject it.';
            case 'approved':
                return 'Cannot dismiss an approved action. It keeps its record until it has finished.';
        }
        return null;
    }

    public static function dismiss(string $opId): bool {
        $opId = self::safeOpId($opId);
        if ($opId === null) return false;
        $entry = self::get($opId);
        if ($entry === null) return true; // already gone
        if (self::dismissRefusal($opId) !== null) return false;
        @unlink(self::pathFor($opId));
        self::publish(['opId' => $opId, 'dismissed' => true]);
        return true;
    }

    /**
     * Cancel a running/stalled op: kill the recorded process group (when one was
     * registered — only background workers like install-bg.php record a pgid) and
     * mark the entry failed. The tray shows the grey line "Cancelled" and no red
     * error line: the person asked for this, nothing went wrong.
     */
    public static function cancel(string $opId): array {
        $opId = self::safeOpId($opId);
        if ($opId === null) return ['status' => 'error', 'message' => 'invalid opId'];
        $entry = self::read($opId);
        if ($entry === null) return ['status' => 'error', 'message' => 'no such activity'];
        if (in_array($entry['status'] ?? '', ['done', 'failed'], true)) {
            return ['status' => 'ok', 'message' => 'already finished', 'entry' => $entry];
        }
        // Same reasoning as dismiss(): a pending Tier 3 proposal is discarded by
        // reject() (records why), never by the generic Cancel button — there is
        // no worker/process to cancel here in the first place.
        if (($entry['status'] ?? '') === self::STATUS_PENDING_APPROVAL) {
            return ['status' => 'error', 'message' => 'a pending approval item must be rejected, not cancelled'];
        }

        $killed = false;
        // A waiting op usually has no live worker (its recorded pgid belongs to a process
        // that already exited and may have been reused) — never signal it. F12 (#619): the
        // exception is an install that waits in the install queue: its install-bg.php worker
        // is alive and polls for the lock, so cancelling the row must stop that worker.
        // workerAlive() proves the pid still runs install-bg.php in the recorded group.
        $waiting = ($entry['status'] ?? '') === self::STATUS_WAITING;
        $pgid = (!$waiting || self::waitingWorkerAlive($entry)) ? (int)($entry['pgid'] ?? 0) : 0;
        // Safety: never signal our own process group (an AJAX-registered op
        // carrying the PHP-FPM pool's pgid would take the web UI down).
        $ownPgid = function_exists('posix_getpgid') ? (int)@posix_getpgid(getmypid()) : 0;
        if ($pgid > 1 && $pgid !== $ownPgid && (self::$killSeam !== null || function_exists('posix_kill'))) {
            $kill = self::$killSeam ?? static fn(int $g, int $sig): bool => @posix_kill(-$g, $sig);
            $killed = $kill($pgid, defined('SIGTERM') ? SIGTERM : 15);
            usleep(500000);
            $kill($pgid, defined('SIGKILL') ? SIGKILL : 9);
        }

        // F12 (#619): a queued upgrade that is cancelled never touched the binary. The sessions that
        // were closed for it come back, and the closed-set file stops acting as an install barrier.
        if ($waiting && $pgid > 1 && preg_match('/^install_([A-Za-z0-9._-]+)$/D', $opId, $m) === 1
            && class_exists(UpgradeRelaunchService::class)) {
            try { UpgradeRelaunchService::reopenAfterFailedInstall($m[1]); } catch (\Throwable $e) { /* the row is cancelled either way */ }
        }

        $entry = self::update($opId, [
            'status'   => 'failed',
            'error'    => null,
            'step'     => 'Cancelled',
            'recovery' => $entry['recovery'] ?? null,
        ]);
        return ['status' => 'ok', 'killed' => $killed, 'entry' => $entry];
    }

    /** Test seams: fn(int $pgid, int $signal): bool replaces posix_kill(-$pgid, ...). */
    public static $killSeam = null;
    /** Test seam: fn(array $entry): bool replaces the /proc check of waitingWorkerAlive(). */
    public static $workerSeam = null;

    /**
     * F12 (#619): does a WAITING row still have its install worker? True only when the
     * recorded pid still runs install-bg.php (or emergency-install-bg.php) and is still in the
     * recorded process group. A pid that was reused by another program fails the check.
     */
    private static function waitingWorkerAlive(array $entry): bool {
        if (self::$workerSeam !== null) return (bool)(self::$workerSeam)($entry);
        $pid = (int)($entry['pid'] ?? 0);
        $pgid = (int)($entry['pgid'] ?? 0);
        if ($pid <= 1 || $pgid <= 1 || !function_exists('posix_getpgid')) return false;
        $cmd = @file_get_contents('/proc/' . $pid . '/cmdline');
        if (!is_string($cmd) || $cmd === '' || strpos($cmd, 'install-bg.php') === false) return false;
        return (int)@posix_getpgid($pid) === $pgid;
    }

    // -------------------------------------------------------------------------
    // Internals
    // -------------------------------------------------------------------------

    private static function read(string $opId): ?array {
        $entry = @json_decode((string)@file_get_contents(self::pathFor($opId)), true);
        return (is_array($entry) && !empty($entry['opId'])) ? $entry : null;
    }

    /**
     * Watchdog evaluation (lazy — see module constraints):
     *   running + heartbeat older than STALL_SECONDS          -> stalled
     *   running|stalled + startedAt older than HARD_CAPS[type] -> failed (timeout)
     *   done + older than DONE_TTL_SECONDS                     -> pruned (returns null)
     * Transitions are persisted and published.
     */
    /**
     * #830: true when a failed entry offers the person nothing but Dismiss: no Retry
     * (recovery `retry`), no Open note (meta artefactId), and not marked as a notice
     * that needs the person (meta kind `notice`). Pure.
     */
    public static function isInformationOnly(array $entry): bool {
        if (($entry['recovery'] ?? null) === 'retry') return false;
        $meta = is_array($entry['meta'] ?? null) ? $entry['meta'] : [];
        if (!empty($meta['runWorkspaceExists'])) return false;
        if (!empty($meta['artefactId'])) return false;
        return ($meta['kind'] ?? '') !== 'notice';
    }

    /** #1312: true for the row of an agent's Notebook change that does not need the person. @param array<string,mixed> $entry */
    public static function isAgentNotebookRow(array $entry): bool {
        $meta = is_array($entry['meta'] ?? null) ? $entry['meta'] : [];
        return strpos((string)($entry['opId'] ?? ''), 'admin_artefacts_') === 0
            && !empty($meta['artefactId'])
            && ($meta['kind'] ?? '') === 'record'
            && empty($meta['needsYou']);
    }

    private static function evaluate(array $entry): ?array {
        $now    = time();
        $status = $entry['status'] ?? 'running';

        if ($status === 'done') {
            // #917: a finished entry with an action for the person (Open note, Retry, or a notice) stays
            // until it is dismissed, like a failed one (#830). A safety limit removes it after 7 days.
            $ttl = self::isInformationOnly($entry) ? self::DONE_TTL_SECONDS : self::DONE_ACTION_TTL_SECONDS;
            // #1313: a grouped record (TrayGrouping) stays for its window after the last call, so a later call still joins it.
            $win = (int)($entry['meta']['groupWindow'] ?? 0);
            if ($win > 0 && $ttl < $win) $ttl = min($win, 86400);
            if (self::isAgentNotebookRow($entry)) $ttl = min($ttl, self::NOTEBOOK_ROW_TTL_SECONDS);
            if ($now - (int)($entry['heartbeatAt'] ?? $now) > $ttl) {
                @unlink(self::pathFor((string)$entry['opId']));
                return null;
            }
            return $entry;
        }
        if ($status === 'failed') {
            if (self::isInformationOnly($entry) && $now - (int)($entry['heartbeatAt'] ?? $now) > self::FYI_TTL_SECONDS) {
                @unlink(self::pathFor((string)$entry['opId']));
                return null;
            }
            return $entry;
        }
        // Parked on an external condition: no worker, no deadline (see STATUS_WAITING).
        if ($status === self::STATUS_WAITING) return $entry;
        // Waiting on a HUMAN, not an external system condition — same no-deadline
        // exemption as STATUS_WAITING, for the same reason: no worker is
        // heartbeating this, so a stall/timeout verdict would be meaningless.
        if ($status === self::STATUS_PENDING_APPROVAL) return $entry;

        $cap = self::HARD_CAPS[$entry['type'] ?? ''] ?? 0;
        if ($cap > 0 && ($now - (int)($entry['startedAt'] ?? $now)) > $cap) {
            $entry['status'] = 'failed';
            // Forgejo #451: say it in plain words and keep the job's own last step,
            // so a merge that was waiting for room does not end as a bare "3600s hard cap".
            // The step is shown in words, never as a raw code (ACTIVITY_TRAY_PLAIN_NOTICES.md).
            $last = self::stepInWords((string)($entry['step'] ?? ''));
            $entry['error']  = 'Gave up after ' . (int)round($cap / 60) . ' minutes'
                . ($last !== '' ? '. Last step: ' . $last : '.');
            self::save($entry);
            return $entry;
        }

        if ($status === 'running' && ($now - (int)($entry['heartbeatAt'] ?? $now)) > self::STALL_SECONDS) {
            $entry['status'] = 'stalled';
            self::save($entry);
            return $entry;
        }

        return $entry;
    }

    /**
     * Persist atomically; publish the new state on aicli_activity unless suppressed.
     * An invalid UTF-8 byte in any text (a byte-cut name, a log tail) is replaced by
     * U+FFFD instead of making json_encode fail and the whole entry vanish. A write that
     * still fails is logged as a warning, never ignored.
     */
    private static function save(array &$entry, bool $publish = true): void {
        $dir = self::dir();
        if (!is_dir($dir)) @mkdir($dir, 0755, true);
        $entry = self::scrubUtf8($entry);
        $ok = AtomicWriteService::writeJson(
            self::pathFor((string)$entry['opId']), $entry, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE
        );
        if (!$ok) {
            try {
                LogService::log(
                    'Could not write the activity record for ' . (string)$entry['opId'] . '; the tray may not show it.',
                    LogService::LOG_WARN,
                    'ActivityService'
                );
            } catch (\Throwable $e) {
                // Logging must never break the operation this class observes.
            }
        }
        if ($publish) self::publish($entry);
    }

    /** Replace every invalid UTF-8 sequence in a string value (at any depth) with U+FFFD. */
    private static function scrubUtf8($v) {
        if (is_array($v)) {
            foreach ($v as $k => $item) $v[$k] = self::scrubUtf8($item);
            return $v;
        }
        if (is_string($v) && !preg_match('//u', $v)) {
            $j = json_encode($v, JSON_INVALID_UTF8_SUBSTITUTE);
            $d = $j === false ? null : json_decode($j);
            return is_string($d) ? $d : '';
        }
        return $v;
    }

    /** Test seam: true makes the live guards of publish() pass (a box with a tray socket and a live store); null keeps the real guards. */
    public static ?bool $liveForTests = null;

    /** Does this process publish to the live tray? The one place of the two guards below. */
    private static function live(): bool {
        if (self::$liveForTests !== null) return self::$liveForTests;
        // Skip when nginx's Nchan socket is absent (unit tests, CI containers) —
        // saves the 1-2s curl connect timeout per state change.
        if (!file_exists('/var/run/nginx.socket')) return false;
        $redirected = getenv('AICLI_ACTIVITY_DIR');
        return $redirected === false || $redirected === '';
    }

    /**
     * The ledger event of a row that is not stored and not pushed (the copy of a row that folded into the daily summary).
     * It has the same guards as publish(): a redirected store or a box without a tray socket writes no event.
     * @param array<string,mixed> $data
     */
    private static function publishLedgerOnly(array $data): void {
        if (!self::live()) return;
        NchanService::ledgerOnly('activity', $data);
    }

    /** @var list<array<string,mixed>>|null while deferPublishes() runs: the pushes that wait for the caller to flush them. */
    private static ?array $publishQueue = null;

    /**
     * #1313: run $fn and hold back every publish it causes (each publish is a push over curl to the Nchan socket, which may take seconds).
     * Returns [what $fn returned, the held pushes]. The caller sends them with flushPublishes() once it has released its lock.
     * @template T
     * @param callable():T $fn
     * @return array{0:T,1:list<array<string,mixed>>}
     */
    public static function deferPublishes(callable $fn): array {
        $outer = self::$publishQueue;
        self::$publishQueue = [];
        try {
            $result = $fn();
            $held = self::$publishQueue;
        } finally {
            self::$publishQueue = $outer;
        }
        return [$result, $held];
    }

    /** Send the pushes that deferPublishes() held back. @param list<array<string,mixed>> $held */
    public static function flushPublishes(array $held): void {
        foreach ($held as $data) {
            try { self::publish($data); } catch (\Throwable $e) { /* best effort, as publish() always was */ }
        }
    }

    private static function publish(array $data): void {
        if (self::$publishQueue !== null) { self::$publishQueue[] = $data; return; }
        // The test seam liveForTests = true skips both guards (a box with a tray socket and a live store).
        if (self::$liveForTests !== true) {
            // Skip when nginx's Nchan socket is absent (unit tests, CI containers) —
            // saves the 1-2s curl connect timeout per state change.
            if (!file_exists('/var/run/nginx.socket')) return;
            // A REDIRECTED store (AICLI_ACTIVITY_DIR — the test hook; nothing shipped sets it)
            // is not the live tray's data. Broadcasting it put phantom rows in every operator's
            // open tray: smoke isolates its store this way, yet its "Smoke install — FAILED —
            // timeout: exceeded 1200s hard cap" (A166, a forced timeout) and "Smoke job" (A174)
            // appeared as a red "1 failed" until the tray's next poll — far longer in a
            // background tab — for entries the server's own list_activities never returns.
            // docs/specs/ACTIVITY_TRAY.md
            $redirected = getenv('AICLI_ACTIVITY_DIR');
            if ($redirected !== false && $redirected !== '') return;
        }
        EventBus::publish('activity', [], $data);
    }
}
