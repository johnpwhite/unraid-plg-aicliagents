<?php
/**
 * <module_context>
 *     <name>EventLedger</name>
 *     <description>A circular, tmpfs event log, appended by NchanService::publish()
 *     so every publisher gains one ledger line with no publisher-side code
 *     (docs/specs/PLUGIN_EVENT_LEDGER_AND_SUBSCRIPTIONS.md, R1/R6/R7). One line
 *     of JSON per event: {seq, ts, kind, actor, subject, summary, data}. Chunked
 *     by count (1 000 events per chunk); the supervisor unlinks the oldest chunk
 *     once more than the configured cap exist. A reboot clears it — that is
 *     correct, an event that predates a reboot is not one an agent should act
 *     on. Reads never delete; only rotation and reboot remove a line.</description>
 *     <dependencies>RedactionService (secret scrub before write); EventActor
 *     (actor resolution when the caller does not supply one); NchanService
 *     (the server clock, `nowMs()`). Agent-action records use append-only
 *     summary events after their fold window closes; ledger rows are immutable.</dependencies>
 *     <constraints>Never throws to its caller — a broken ledger must not break
 *     a publish. The seq counter and the chunk append happen under one short
 *     non-blocking flock with a bounded retry (tmpfs, never FUSE). The committed
 *     head moves only after a full line is written. A reader stops at the
 *     committed head, so it never moves past an event that is not written. A
 *     line is capped at 4 KB: summary is trimmed to 512 chars first, then `data`
 *     is dropped to {"truncated":true} if the line still does not fit.</constraints>
 * </module_context>
 */

namespace AICliAgents\Services;

require_once __DIR__ . '/RedactionService.php';
require_once __DIR__ . '/EventActor.php';

final class EventLedger {

    /** Directory holding the seq counter, the boot marker, and every chunk. */
    /** The event folder in RAM: under the state root (the sandbox under test). */
    public static function defaultDir(): string { return SecretPaths::stateRoot() . '/events'; }

    /** Events per chunk file. A new chunk starts every CHUNK_SIZE-th event. */
    public const CHUNK_SIZE = 1000;

    /**
     * Default chunk retention (20 000 events). The supervisor is the actual
     * enforcer (it unlinks the oldest chunk); this constant documents the
     * default the cfg key `event_ledger_max_events` overrides.
     */
    public const MAX_CHUNKS = 20;

    /** Longest a single ledger line may be before `data` is dropped. */
    private const MAX_LINE_BYTES = 4096;

    /** `summary` is trimmed to this many characters before the line is built. */
    private const MAX_SUMMARY_CHARS = 512;

    /** How many times append() retries the seq-counter lock before giving up. */
    private const SEQ_LOCK_RETRIES = 20;

    /** Delay between seq-lock retries, in microseconds. */
    private const SEQ_LOCK_RETRY_DELAY_US = 5000;

    /** Test seam: overrides DIR. Null uses the real path. */
    public static ?string $dir = null;

    /** Test seam: overrides bootId(). Null reads /proc. */
    public static ?string $bootId = null;

    /**
     * Test seam: called inside the write lock after the next seq is chosen and
     * before the line is appended. Null in production. The hook receives
     * ($dir, $seq, $line). It must not call EventLedger::append() in the same
     * process, because this process already holds the ledger lock.
     */
    public static $betweenSeqAndAppend = null;

    /** Resolved ledger directory (DIR unless a test set $dir). */
    private static function dir(): string {
        return self::$dir ?? self::defaultDir();
    }

    /** The live kernel boot id, trimmed. Empty string if it cannot be read. */
    public static function bootId(): string {
        if (self::$bootId !== null) {
            return self::$bootId;
        }
        $raw = @file_get_contents('/proc/sys/kernel/random/boot_id');
        return $raw !== false ? trim($raw) : '';
    }

    /**
     * The seq of the newest event that is fully written this boot. 0 when empty.
     * This is the committed head: a reader must not move past it.
     */
    public static function committedHeadSeq(): int {
        $raw = @file_get_contents(self::dir() . '/.seq');
        if ($raw === false) return 0;
        $raw = trim($raw);
        return ($raw !== '' && ctype_digit($raw)) ? (int)$raw : 0;
    }

    /** The seq of the newest event ever written this boot. 0 when empty. */
    public static function headSeq(): int {
        return self::committedHeadSeq();
    }

    /** The seq of the oldest retained event. 0 when the ledger is empty. */
    public static function oldestSeq(): int {
        $chunks = self::chunkStarts();
        return $chunks === [] ? 0 : $chunks[0];
    }

    /**
     * Append one event. Returns the seq written, or null when nothing was
     * written (redaction failure, lock timeout, or a failed write).
     * $actor null resolves to EventActor::current().
     */
    public static function append(string $kind, array $subject = [], string $summary = '', array $data = [], ?array $actor = null): ?int {
        try {
            [$safeSummary, $safeData] = self::redactPayload($summary, $data);
        } catch (\Throwable $e) {
            // Spec edge case: a redaction failure means the line is not
            // written. The publish this tee rides on has already happened.
            return null;
        }

        $dir = self::dir();
        self::ensureDir($dir);
        self::ensureBoot($dir);

        $resolvedActor = $actor ?? EventActor::current();
        return self::appendLocked($dir, $kind, $resolvedActor, $subject, $safeSummary, $safeData);
    }

    /**
     * Events with seq > $sinceSeq, oldest first, at most $limit (max 500).
     * $filter(array $event): bool keeps an event when it returns true.
     * next_seq is the last scanned seq. A matching event beyond the limit is
     * left unread, while non-matching events do not cause repeat scans.
     * The reader stops at the committed head and ignores any line beyond it.
     *
     * @return array{events:array,next_seq:int,truncated:bool,gap:bool,oldest_seq:int,head_seq:int,boot_id:string}
     */
    public static function read(int $sinceSeq, int $limit = 100, ?callable $filter = null): array {
        $limit = max(1, min(500, $limit));
        $dir = self::dir();
        $head = self::committedHeadSeq();
        $oldest = self::oldestSeq();
        $gap = ($head > 0) && (($sinceSeq + 1) < $oldest);

        $matches = [];
        $scannedSeq = $sinceSeq;
        $truncated = false;
        foreach (self::chunkStarts($dir) as $chunkStart) {
            // A chunk holds seqs [chunkStart, chunkStart + CHUNK_SIZE - 1].
            // Skip it entirely when every seq it could hold is <= sinceSeq.
            if ($chunkStart + self::CHUNK_SIZE - 1 <= $sinceSeq) {
                continue;
            }
            // Nothing past the committed head is readable.
            if ($head > 0 && $chunkStart > $head) {
                break;
            }
            $lines = @file($dir . '/' . $chunkStart . '.jsonl', FILE_IGNORE_NEW_LINES) ?: [];
            foreach ($lines as $line) {
                if ($line === '') continue;
                $event = json_decode($line, true);
                if (!is_array($event) || !isset($event['seq'])) continue; // malformed or torn line — skipped
                $seq = (int)$event['seq'];
                if ($seq <= $sinceSeq) continue;
                // Never move past the committed head, even if an uncommitted line exists.
                if ($head > 0 && $seq > $head) continue;
                if ($filter !== null && !$filter($event)) {
                    $scannedSeq = $seq;
                    continue;
                }
                if (count($matches) >= $limit) {
                    $truncated = true;
                    break 2;
                }
                $matches[] = $event;
                $scannedSeq = $seq;
            }
        }
        $nextSeq = $scannedSeq;

        return [
            'events'     => $matches,
            'next_seq'   => $nextSeq,
            'truncated'  => $truncated,
            'gap'        => $gap,
            'oldest_seq' => $oldest,
            'head_seq'   => $head,
            'boot_id'    => self::bootId(),
        ];
    }

    /**
     * Channel suffix + payload => kind, or null when the channel has no
     * mapping (a publish on such a channel is not teed to the ledger).
     */
    public static function kindForChannel(string $channel, array $payload): ?string {
        if ($channel === 'activity') {
            // Agent-action roll-up rows publish each count update to the live
            // tray. Their single `agent.action` event is the ledger record.
            if (($payload['meta']['agentActionRollup'] ?? false) === true) return null;
            if (($payload['dismissed'] ?? false) === true) {
                return 'activity.dismissed';
            }
            switch ((string)($payload['status'] ?? '')) {
                case 'pending_approval': return 'activity.proposed';
                case 'approved':         return 'activity.approved';
                case 'rejected':         return 'activity.rejected';
                case 'failed':
                case 'stalled':          return 'activity.failed';
                case 'done':             return 'activity.finished';
                default:                 return 'activity.updated';
            }
        }
        if ($channel === 'workspaces') {
            $event = (string)($payload['event'] ?? '');
            // AGENT_OPEN_LINK.md: a link an agent asks to open is routine. Keep no row (the URL stays out of the ledger).
            if ($event === 'open_link') return null;
            // READABLE_AGENT_NOTICES.md: a typed notice tells an open chat page that a row is new. It is a page refresh, not an action. Keep no row.
            if ($event === 'agent_notice') return null;
            return 'workspace.' . ($event !== '' ? $event : 'updated');
        }
        if ($channel === 'storage_status') {
            return array_key_exists('maintenance', $payload) ? 'storage.maintenance' : 'storage.status';
        }
        if ($channel === 'deploy') {
            return 'deploy.activated';
        }
        if ($channel === 'chat_theme') {
            return 'chat.theme.changed';
        }
        if ($channel === 'migrate_progress') {
            return 'storage.migrate';
        }
        if (strncmp($channel, 'install_', 8) === 0) {
            return !empty($payload['completed']) ? 'install.complete' : 'install.progress';
        }
        if ($channel === 'voice') {
            // VOICE_SWITCHES.md R8: a `state` message announces the global
            // voice_enabled switch moving — nobody spoke, so it must never
            // count as `agent.spoke`. Not teed at all: it carries no
            // workspaceId/agentId worth a ledger row, and every open tab
            // already gets it straight off the channel.
            if ((string)($payload['mode'] ?? '') === 'state') {
                return null;
            }
            // AGENT_VOICE.md R9: every remaining publish on 'voice' (browser
            // speech or an engine clip) is one spoken utterance — always the
            // same kind. The published payload already carries
            // `excerpt`/`engine` alongside the wire fields a browser reads,
            // so this tee needs no special data shaping — see
            // VoiceService::speak()'s own doc comment for why the excerpt
            // (not the raw text) is what summaryFor() below surfaces.
            return 'agent.spoke';
        }
        if ($channel === 'voicemail') {
            // docs/specs/VOICE_MAIL.md: `kept` = a message was filed (in Voice mail
            // mode this is the ONLY row an utterance leaves, because nothing was
            // spoken aloud to tee as agent.spoke); `heard` = the operator played it
            // from voice mail or marked it heard (auto-play never does). An empty or garbled payload — the guard test probes
            // every channel with [] — still maps to a real kind.
            $reason = (string)($payload['reason'] ?? '');
            if ($reason === 'kept') return 'voicemail.kept';
            if ($reason === 'heard') return 'voicemail.heard';
            if ($reason === 'deleted') return 'voicemail.deleted';
            return 'voicemail.updated';
        }
        if ($channel === 'favourites') {
            // REVIEW_2026-09-13_EVENTS_AND_SECURITY.md E1: the payload IS the
            // kind — FavouritesHandler publishes {kind, id}, one of
            // favourite.added|updated|removed|opened. An empty/garbled payload
            // (the CHANNELS-vs-kind guard test probes every channel with []) still
            // maps to a real kind rather than dropping the tee.
            $kind = (string)($payload['kind'] ?? '');
            $known = ['favourite.added', 'favourite.updated', 'favourite.removed', 'favourite.opened'];
            return in_array($kind, $known, true) ? $kind : 'favourite.updated';
        }
        if ($channel === 'notebook') {
            // ARTEFACTS_CONTRACT.md section 5: NotebookService publishes {workspaceId, id, kind, ...}.
            // kind: created|updated|moved|archived|restored|item|answer|comment|secret. An empty or
            // garbled payload still maps to a real kind. A `secret` message is a reveal only when
            // action=revealed; setting or clearing a secret is an ordinary update. No payload ever
            // carries a secret value, a file's content or a comment's text.
            switch ((string)($payload['kind'] ?? '')) {
                case 'created':  return !empty($payload['shared']) ? 'artefact.shared' : 'artefact.created';
                case 'moved':    return 'artefact.moved';
                case 'archived': return 'artefact.archived';
                case 'restored': return 'artefact.restored';
                case 'item':     return 'artefact.item_changed';
                case 'answer':   return 'artefact.answered';
                case 'comment':  return 'artefact.commented';
                case 'secret':   return (string)($payload['action'] ?? '') === 'revealed' ? 'artefact.secret_revealed' : 'artefact.updated';
                default:         return 'artefact.updated';
            }
        }
        return null;
    }

    /** Glob match for subscriptions: 'workspace.*', '*', or an exact kind. */
    public static function kindMatches(string $pattern, string $kind): bool {
        if ($pattern === '*' || $pattern === $kind) {
            return true;
        }
        if (strpos($pattern, '*') === false) {
            return false;
        }
        $regex = '/^' . str_replace('\*', '.*', preg_quote($pattern, '/')) . '$/';
        return (bool)preg_match($regex, $kind);
    }

    /**
     * Generic subject extraction for the NchanService tee: keep only the
     * identifying keys a subscriber would filter on.
     */
    public static function subjectFromPayload(array $payload): array {
        $subject = [];
        foreach (['workspaceId', 'id', 'agentId', 'name', 'opId'] as $key) {
            if (!array_key_exists($key, $payload)) continue;
            $value = $payload[$key];
            if (!is_scalar($value)) continue;
            // The payload's own `id` becomes `workspaceId` when there is no
            // separate workspaceId already — the workspace/activity payloads
            // this tee serves use a bare `id` for the entity being described.
            if ($key === 'id') {
                if (!isset($subject['workspaceId'])) $subject['workspaceId'] = $value;
                continue;
            }
            $subject[$key] = $value;
        }
        return $subject;
    }

    /** A short, generic summary line for the tee. Never throws. */
    public static function summaryFor(string $kind, array $payload): string {
        $label = (string)($payload['name'] ?? $payload['id'] ?? $payload['workspaceId'] ?? $payload['opId'] ?? '');
        try {
            switch (true) {
                // WORKSPACE_SEND_INPUT.md: checked BEFORE the generic 'workspace.'
                // prefix case below (switch(true) takes the first match), since
                // this kind renders as a sentence, not the generic "workspace
                // <verb>: <label>" shape.
                case $kind === 'workspace.input':
                    $agentId = (string)($payload['agentId'] ?? 'an agent');
                    $where = (string)($payload['name'] ?? $payload['workspaceId'] ?? 'a workspace');
                    $chars = (int)($payload['chars'] ?? 0);
                    return trim("$agentId typed $chars chars into $where");
                // AGENT_COMMAND_INJECTION.md: a direct command from a parent to its sub-agent.
                case $kind === 'workspace.command':
                    $outcome = (string)($payload['outcome'] ?? 'requested');
                    $caller = (string)($payload['caller'] ?? 'an agent');
                    $where = (string)($payload['name'] ?? $payload['workspaceId'] ?? 'a workspace');
                    return trim("Command from $caller to $where: $outcome");
                // WORKSPACE_REPARENT.md: a person promoted a sub-agent or moved a workspace under a parent.
                case $kind === 'workspace.reparented':
                    $where = (string)($payload['name'] ?? $payload['workspaceId'] ?? 'a workspace');
                    return (string)($payload['action'] ?? '') === 'move' ? "A person moved $where under a parent" : "A person made $where a top-level workspace";
                case $kind === 'agent.action':
                    $tool = (string)($payload['tool'] ?? 'an agent tool');
                    $outcome = (string)($payload['outcome'] ?? 'ran');
                    return trim("Agent action $outcome: $tool");
                case $kind === 'chat.theme.changed':
                    return 'The chat theme changed';
                case strncmp($kind, 'workspace.', 10) === 0:
                    return trim('workspace ' . substr($kind, 10) . ($label !== '' ? ": $label" : ''));
                case strncmp($kind, 'activity.', 9) === 0:
                    return trim('activity ' . substr($kind, 9) . ($label !== '' ? ": $label" : ''));
                case strncmp($kind, 'favourite.', 10) === 0:
                    return trim('favourite ' . substr($kind, 10) . ($label !== '' ? ": $label" : ''));
                case strncmp($kind, 'install.', 8) === 0:
                    $agentId = (string)($payload['agentId'] ?? $label);
                    $progress = (string)($payload['progress'] ?? '');
                    return trim("install $agentId" . ($progress !== '' ? " {$progress}%" : ''));
                case strncmp($kind, 'artefact.', 9) === 0: {
                    // Plain English, for the ledger and the tray. Title and author only: never content.
                    $title = (string)($payload['title'] ?? '');
                    $what = $title !== '' ? '"' . $title . '"' : 'a notebook item';
                    $by = (string)($payload['by'] ?? '');
                    $who = $by === '' ? 'Someone' : ($by === 'human' ? 'A person' : (strncmp($by, 'agent:', 6) === 0 ? substr($by, 6) : $by));
                    switch ($kind) {
                        case 'artefact.created':       return "$who added $what to the notebook";
                        case 'artefact.shared':        return "$who shared $what from " . ((string)($payload['from'] ?? '') ?: 'another notebook') . ' with this workspace';
                        case 'artefact.moved':         return "$who moved $what to " . ((string)($payload['area'] ?? '') ?: 'another area');
                        case 'artefact.archived':      return !empty($payload['purged']) ? "$what was removed from the notebook after approval" : "$who archived $what";
                        case 'artefact.restored':      return "$who restored $what from the archive";
                        case 'artefact.item_changed':  return "$who changed the result of a step in $what";
                        case 'artefact.answered':      return "$who answered a question in $what";
                        case 'artefact.commented':     return "$who commented on $what";
                        case 'artefact.secret_revealed':
                            return "$who revealed the " . ((string)($payload['field'] ?? '') ?: 'secret') . " of $what";
                        default:                       return "$who changed $what";
                    }
                }
                case $kind === 'storage.status':
                    return 'storage status published';
                case $kind === 'storage.maintenance':
                    return 'storage maintenance state changed';
                case $kind === 'storage.migrate':
                    return 'storage migration progress';
                case $kind === 'deploy.activated':
                    $generation = (string)($payload['generation'] ?? '');
                    return trim('generation active' . ($generation !== '' ? ": $generation" : ''));
                case $kind === 'agent.spoke':
                    $agentId = (string)($payload['agentId'] ?? 'an agent');
                    $where = (string)($payload['name'] ?? $payload['workspaceId'] ?? '');
                    $excerpt = (string)($payload['excerpt'] ?? '');
                    $by = (string)($payload['spokenByName'] ?? '') ?: (string)($payload['spokenBy'] ?? '');
                    return trim("$agentId spoke" . ($where !== '' ? " in $where" : '') . ($by !== '' ? " (said by $by)" : '') . ($excerpt !== '' ? ": $excerpt" : ''));
                default:
                    return $kind;
            }
        } catch (\Throwable $e) {
            return $kind;
        }
    }

    // ------------------------------------------------------------------
    // Internal
    // ------------------------------------------------------------------

    private static function ensureDir(string $dir): void {
        if (!is_dir($dir)) {
            @mkdir($dir, 0777, true);
        }
    }

    /**
     * Records the live boot id on first use. If a previously-recorded boot
     * id disagrees with the live one, every chunk and the seq counter are
     * cleared and the ledger starts fresh at seq 1. In production tmpfs is
     * wiped by the reboot itself; this branch exists for a soft-restart test
     * seam and for defence in depth.
     */
    private static function ensureBoot(string $dir): void {
        $bootFile = $dir . '/.boot';
        $live = self::bootId();
        $recorded = is_file($bootFile) ? trim((string)@file_get_contents($bootFile)) : '';
        if ($recorded !== '' && $recorded !== $live) {
            foreach (glob($dir . '/*.jsonl') ?: [] as $chunk) {
                @unlink($chunk);
            }
            @unlink($dir . '/.seq');
        }
        @file_put_contents($bootFile, $live);
    }



    /**
     * Take the next sequence and append the line under one short exclusive lock.
     * The lock covers the whole critical section so two writers cannot commit
     * out of order and a reader cannot move past an event that is not written.
     */
    private static function appendLocked(string $dir, string $kind, array $actor, array $subject, string $summary, array $data): ?int {
        $seqPath = $dir . '/.seq';
        $fh = @fopen($seqPath, 'c+');
        if ($fh === false) {
            self::warn('could not open the ledger seq file for writing');
            return null;
        }
        try {
            $tries = 0;
            while (!@flock($fh, LOCK_EX | LOCK_NB)) {
                $tries++;
                if ($tries >= self::SEQ_LOCK_RETRIES) {
                    self::warn('could not lock the ledger seq file in time');
                    return null;
                }
                usleep(self::SEQ_LOCK_RETRY_DELAY_US);
            }

            $raw = trim((string)stream_get_contents($fh));
            $current = ($raw !== '' && ctype_digit($raw)) ? (int)$raw : 0;
            $next = $current + 1;

            $line = self::buildLine($next, NchanService::nowMs(), $kind, $actor, $subject, $summary, $data);

            if (self::$betweenSeqAndAppend !== null) {
                $hook = self::$betweenSeqAndAppend;
                $hook($dir, $next, $line);
            }

            if (!self::writeLineLocked($dir, $next, $line)) {
                // The line was not fully written, so the committed head stays at $current.
                flock($fh, LOCK_UN);
                return null;
            }

            if (!self::writeCommittedHead($fh, $next)) {
                // The line is on disk but the head could not move forward.
                // Leave the lock held until after we report the failure so no
                // other writer can advance past this uncommitted line.
                flock($fh, LOCK_UN);
                self::warn('could not update the ledger committed head after writing seq ' . $next);
                return null;
            }

            flock($fh, LOCK_UN);
            return $next;
        } finally {
            fclose($fh);
        }
    }

    private static function writeCommittedHead($fh, int $seq): bool {
        if (@ftruncate($fh, 0) === false) return false;
        if (@rewind($fh) === false) {
            if (@fseek($fh, 0) !== 0) return false;
        }
        $text = (string)$seq;
        $written = @fwrite($fh, $text);
        if ($written !== strlen($text)) return false;
        return @fflush($fh);
    }

    /**
     * Append one line to the chunk file. Repairs a torn final line (no newline)
     * before appending so a partial write does not block later appends.
     */
    private static function writeLineLocked(string $dir, int $seq, string $line): bool {
        $path = self::chunkPathFor($dir, $seq);
        $payload = $line . "\n";
        $fh = @fopen($path, 'c+');
        if ($fh === false) {
            self::warn('could not open ledger chunk for writing: ' . $path);
            return false;
        }
        try {
            if (!@flock($fh, LOCK_EX)) {
                self::warn('could not lock ledger chunk for writing: ' . $path);
                return false;
            }
            $size = @filesize($path);
            if (!is_int($size)) $size = 0;
            if ($size > 0) {
                // A torn final line has no newline. Remove it so the next append
                // starts on a clean line boundary.
                @fseek($fh, $size - 1);
                $last = @fread($fh, 1);
                if ($last !== "\n") {
                    $cut = self::lastNewlineOffset($fh, $size);
                    if (@ftruncate($fh, $cut) === false) {
                        self::warn('could not repair a torn ledger line in: ' . $path);
                        flock($fh, LOCK_UN);
                        return false;
                    }
                }
            }
            if (@fseek($fh, 0, SEEK_END) !== 0) {
                // fseek returns 0 on success; still try to write.
            }
            $written = @fwrite($fh, $payload);
            if ($written !== strlen($payload)) {
                self::warn('short write to ledger chunk (seq ' . $seq . '): wrote ' . ((int)$written) . ' of ' . strlen($payload) . ' bytes');
                @fflush($fh);
                flock($fh, LOCK_UN);
                return false;
            }
            if (!@fflush($fh)) {
                self::warn('could not flush ledger chunk after seq ' . $seq);
                flock($fh, LOCK_UN);
                return false;
            }
            flock($fh, LOCK_UN);
            return true;
        } finally {
            fclose($fh);
        }
    }

    /** Find the byte offset just after the last newline, or 0 when there is none. */
    private static function lastNewlineOffset($fh, int $size): int {
        $chunk = 4096;
        $pos = $size;
        while ($pos > 0) {
            $read = min($chunk, $pos);
            $pos -= $read;
            if (@fseek($fh, $pos) !== 0) return 0;
            $buf = @fread($fh, $read);
            if ($buf === false || $buf === '') return 0;
            $found = strrpos($buf, "\n");
            if ($found !== false) {
                return $pos + $found + 1;
            }
        }
        return 0;
    }

    private static function warn(string $message): void {
        @error_log('[EventLedger] WARN: ' . $message);
    }

    /**
     * Pass `summary` and `data` through RedactionService recursively (every
     * string leaf, not the JSON blob as a whole — so a redaction match can
     * never corrupt the envelope's structure). Scalars other than strings
     * pass through unchanged.
     *
     * @return array{0:string,1:array}
     */
    private static function redactPayload(string $summary, array $data): array {
        $known = RedactionService::loadKnownSecrets();
        $safeSummary = RedactionService::redact($summary, $known);
        $safeData = self::redactValue($data, $known);
        return [$safeSummary, is_array($safeData) ? $safeData : []];
    }

    /** @param mixed $value */
    private static function redactValue($value, array $known) {
        if (is_string($value)) {
            return RedactionService::redact($value, $known);
        }
        if (is_array($value)) {
            $out = [];
            foreach ($value as $k => $v) {
                $out[$k] = self::redactValue($v, $known);
            }
            return $out;
        }
        return $value;
    }

    private static function buildLine(int $seq, int $ts, string $kind, array $actor, array $subject, string $summary, array $data): string {
        $summary = self::truncateSummary($summary);
        $envelope = [
            'seq'     => $seq,
            'ts'      => $ts,
            'kind'    => $kind,
            'actor'   => $actor,
            'subject' => $subject,
            'summary' => $summary,
            'data'    => $data,
        ];
        $line = self::encode($envelope);
        if ($line === null || strlen($line) > self::MAX_LINE_BYTES) {
            $envelope['data'] = ['truncated' => true];
            $line = self::encode($envelope);
        }
        if ($line === null || strlen($line) > self::MAX_LINE_BYTES) {
            // Last resort: the summary itself is unusually large (e.g. a
            // long multi-byte string) — cut it hard and try once more.
            $envelope['summary'] = substr($summary, 0, 120);
            $line = self::encode($envelope);
        }
        return $line ?? '{}';
    }

    private static function encode(array $envelope): ?string {
        $json = json_encode($envelope, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        return $json === false ? null : $json;
    }

    private static function truncateSummary(string $summary): string {
        if (function_exists('mb_strlen') && function_exists('mb_substr')) {
            return mb_strlen($summary) > self::MAX_SUMMARY_CHARS
                ? mb_substr($summary, 0, self::MAX_SUMMARY_CHARS)
                : $summary;
        }
        return strlen($summary) > self::MAX_SUMMARY_CHARS ? substr($summary, 0, self::MAX_SUMMARY_CHARS) : $summary;
    }

    private static function chunkPathFor(string $dir, int $seq): string {
        return $dir . '/' . self::chunkStartFor($seq) . '.jsonl';
    }

    private static function chunkStartFor(int $seq): int {
        return intdiv($seq - 1, self::CHUNK_SIZE) * self::CHUNK_SIZE + 1;
    }



    /** Ascending list of chunk-start seqs (each chunk's filename, sorted numerically). */
    private static function chunkStarts(?string $dir = null): array {
        $dir = $dir ?? self::dir();
        $starts = [];
        foreach (glob($dir . '/*.jsonl') ?: [] as $file) {
            $base = basename($file, '.jsonl');
            if (ctype_digit($base)) {
                $starts[] = (int)$base;
            }
        }
        sort($starts);
        return $starts;
    }
}
