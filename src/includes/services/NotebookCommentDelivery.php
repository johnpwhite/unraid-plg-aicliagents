<?php
/**
 * <module_context>
 *     <name>NotebookCommentDelivery</name>
 *     <description>Makes sure that a Notebook comment of a person reaches the agent of the workspace (docs/specs/NOTEBOOK_COMMENT_DELIVERY.md,
 *     issue #1281). It puts one notice in the durable input queue of QuotaHoldService, keeps a delivery record (waiting, sent or failed) on
 *     the comment or reply, and moves that record when the drain types the notice or drops it. A person can send a failed comment again.
 *     It also keeps a small index of the comments that wait, so a reconcile can fail a comment that no queue holds any more.</description>
 *     <dependencies>NotebookService (contextFor, contextForRoot, commentFacts, setCommentDelivery), NotebookNotifyService (the person's setting),
 *     QuotaHoldService (the queue, its drain and its clock), SpawnService (the sender tag, only for text that is not a notice of a person),
 *     ConfigService (workspace records), AtomicWriteService, SecretPaths.</dependencies>
 *     <constraints>Only a comment or reply of a person in the Notebook of a workspace is queued, and only while the person's setting "Tell the
 *     agent when I answer in the Notebook" is on. A comment of an agent and any comment in the global Notebook is not. The notice is typed only by
 *     the drain, when the agent is ready. The text is cut at 600 characters. A ref names the notebook folder itself, so the record is reached
 *     even when the workspace is gone or points elsewhere. mark() answers false when the record could not be written: the caller keeps the
 *     queue item and tries again. The notice of a person starts with fixed words, so it needs no agent tag.</constraints>
 * </module_context>
 */

namespace AICliAgents\Services;

final class NotebookCommentDelivery
{
    public const MAX_TEXT = 600;
    /** A waiting record that no queue holds, older than this, is failed by the reconcile. */
    public const LOST_AFTER_SECONDS = 600;
    /** The reconcile runs at most this often. */
    public const RECONCILE_GAP_SECONDS = 600;
    /** An index entry that never resolved is forgotten after this long. */
    public const INDEX_KEEP_SECONDS = 604800;

    /** Test seam: replaces the queue. fn(string $workspaceId, string $text, array $ref, bool $pasted): bool */
    public static $enqueue = null;

    /** The notice that the agent gets (R5). Pure. */
    public static function notice(string $title, string $path, string $id, string $commentId, string $text): string
    {
        $title = trim((string)preg_replace('/[\x00-\x1f\x7f]+/', ' ', $title));
        $text = trim((string)preg_replace('/\s+/u', ' ', (string)preg_replace('/[\x00-\x08\x0b-\x1f\x7f]+/', ' ', $text)));
        if (mb_strlen($text) > self::MAX_TEXT) {
            $text = mb_substr($text, 0, self::MAX_TEXT) . '… (read the whole comment with aicli_get_artefact)';
        }
        return 'A person commented on your Notebook note "' . $title . '" (file: ' . $path . ', id ' . $id . ', comment ' . $commentId . '): "' . $text . '". '
            . 'Do what it asks, then answer it with aicli_comment_artefact (parent ' . $commentId . '), or resolve it.';
    }

    /** The ref of one comment or reply. It names the notebook folder, so the record is reachable without the workspace. */
    public static function refFor(array $ctx, string $id, string $commentId, ?int $reply): array
    {
        return [
            'kind' => 'notebook-comment', 'workspaceId' => (string)($ctx['workspaceId'] ?? ''), 'artefactId' => $id, 'commentId' => $commentId, 'reply' => $reply,
            'root' => (string)($ctx['root'] ?? ''), 'projectPath' => (string)($ctx['projectPath'] ?? ''), 'notebookId' => (string)($ctx['notebookId'] ?? ''),
        ];
    }

    public static function keyOf(array $ref): string
    {
        return (string)($ref['notebookId'] ?? '') . '|' . (string)($ref['artefactId'] ?? '') . '|' . (string)($ref['commentId'] ?? '') . '|' . (isset($ref['reply']) && $ref['reply'] !== null ? (string)(int)$ref['reply'] : '-');
    }

    /** The context of the notebook that a ref names. @return array<string,mixed> */
    private static function ctxOf(array $ref): array
    {
        if ((string)($ref['root'] ?? '') !== '') {
            return NotebookService::contextForRoot((string)$ref['root'], (string)($ref['projectPath'] ?? ''), (string)($ref['notebookId'] ?? ''), (string)($ref['workspaceId'] ?? ''));
        }
        return NotebookService::contextFor((string)($ref['workspaceId'] ?? ''));
    }

    private static function now(): int { return QuotaHoldService::clock(); }

    private static function stamp(): string { return gmdate('Y-m-d\TH:i:s\Z', self::now()); }

    // ------------------------------------------------------------------
    // The queue
    // ------------------------------------------------------------------

    /**
     * Put a text in the durable queue of a workspace.
     * $tag: the sender tag of a helper workspace is added (the same words that AdminService::sendInput would add). A notice of a person needs none.
     * $pasted: the text is on the input line already; the drain presses Enter only.
     * @param array<string,mixed>|null $ref
     */
    public static function enqueueNotice(string $workspaceId, string $text, ?array $ref, bool $tag = false, bool $pasted = false): bool
    {
        try {
            if (self::$enqueue !== null) return (bool)(self::$enqueue)($workspaceId, $text, $ref ?? [], $pasted);
            if ($tag) {
                foreach ((ConfigService::getWorkspaces()['sessions'] ?? []) as $s) {
                    if (is_array($s) && (string)($s['id'] ?? '') === $workspaceId) { $text = SpawnService::tagForTarget($s, $text); break; }
                }
            }
            return !empty(QuotaHoldService::enqueue($workspaceId, $text, true, 'notice', '', $ref, $pasted)['queued']);
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * Queue the notice of one stored comment or reply. The record is already `waiting`. When the queue cannot take it, the record turns `failed`.
     * @param array<string,mixed> $ctx
     */
    public static function queue(array $ctx, string $id, string $commentId, ?int $reply): void
    {
        try {
            $ws = (string)($ctx['workspaceId'] ?? '');
            if (isset($ctx['error']) || $ws === '' || $ws === 'global' || ($ctx['scope'] ?? '') === 'global') return;
            $f = NotebookService::commentFacts($ctx, $id, $commentId, $reply);
            if (isset($f['error']) || ($f['byKind'] ?? '') !== 'human') return;
            $ref = self::refFor($ctx, $id, $commentId, $reply);
            // The queue keeps the subject of the record with the item, so the typed notice has its kind when the drain types it.
            $about = TmuxService::noticeAboutFor('notebook_comment', ['title' => trim((string)$f['title'])]);
            $ok = TmuxService::asNotice($about, static fn(): bool => self::enqueueNotice($ws, self::notice((string)$f['title'], (string)$f['path'], $id, $commentId, (string)$f['text']), $ref));
            if (!$ok) self::mark($ref, 'failed', 'the plugin could not keep it for the agent');
        } catch (\Throwable $e) { /* advisory */ }
    }

    /**
     * Move the delivery record. Called by the drain of QuotaHoldService before it removes the item.
     * @param array<string,mixed> $ref
     * @return bool true when the record is as the caller wants (or there is nothing to move); false when it could not be written, so the caller tries again
     */
    public static function mark(array $ref, string $state, string $reason = ''): bool
    {
        try {
            if (($ref['kind'] ?? '') !== 'notebook-comment' || !in_array($state, ['sent', 'failed'], true)) return true;
            $ctx = self::ctxOf($ref);
            if (isset($ctx['error'])) return false;
            $d = ['state' => $state, 'at' => self::stamp()];
            if ($state === 'failed' && $reason !== '') $d['reason'] = $reason;
            $reply = isset($ref['reply']) && $ref['reply'] !== null ? (int)$ref['reply'] : null;
            // Only a record that still waits moves.
            $r = NotebookService::setCommentDelivery($ctx, (string)($ref['artefactId'] ?? ''), (string)($ref['commentId'] ?? ''), $reply, $d, ['waiting']);
            if (!$r['ok']) return false;
            self::untrack($ref);
            return true;
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * R4: a person sends a comment again. Only a person calls this (the handler); no agent tool does.
     * The decision "is it waiting already?" is made inside the Notebook lock, so two quick presses queue once.
     * @param array<string,mixed> $ctx
     * @return array<string,mixed>
     */
    public static function resend(array $ctx, string $id, string $commentId, ?int $reply): array
    {
        if (isset($ctx['error'])) return $ctx;
        $ws = (string)($ctx['workspaceId'] ?? '');
        if ($ws === '' || $ws === 'global' || ($ctx['scope'] ?? '') === 'global') return ['error' => 'The global Notebook has no agent to send to.'];
        if (!NotebookNotifyService::enabled()) return ['error' => 'Telling the agent about Notebook changes is switched off in Settings. Switch it on to send comments.'];
        $f = NotebookService::commentFacts($ctx, $id, $commentId, $reply);
        if (isset($f['error'])) return $f;
        if (($f['byKind'] ?? '') !== 'human') return ['error' => 'Only a comment of a person is sent to the agent.'];
        $waiting = ['state' => 'waiting', 'at' => self::stamp()];
        $ref = self::refFor($ctx, $id, $commentId, $reply);
        self::track($ref, $ctx);   // before the record changes: a stop in between leaves an entry that the reconcile drops
        $r = NotebookService::setCommentDelivery($ctx, $id, $commentId, $reply, $waiting, ['failed', 'sent', null]);
        if (!$r['ok']) return ['error' => 'The comment could not be updated. Try again in a moment.'];
        if ($r['skipped']) return ['error' => 'This comment is already waiting for the agent.'];
        self::queue($ctx, $id, $commentId, $reply);
        $after = NotebookService::commentFacts($ctx, $id, $commentId, $reply);
        return ['delivery' => $after['delivery'] ?? $waiting];
    }

    // ------------------------------------------------------------------
    // The index of waiting comments and the reconcile
    // ------------------------------------------------------------------

    private static function indexFile(): string { return SecretPaths::stateRoot() . '/quota-hold/waiting-comments.json'; }

    /** @return array{last:int,items:array<string,array<string,mixed>>} */
    private static function readIndex(): array
    {
        $f = self::indexFile();
        $d = is_file($f) ? json_decode((string)@file_get_contents($f), true) : null;
        return ['last' => (int)($d['last'] ?? 0), 'items' => is_array($d['items'] ?? null) ? $d['items'] : []];
    }

    /** Change the index under a non-blocking lock with a deadline. @param callable(array):array $change */
    private static function updateIndex(callable $change): void
    {
        $dir = dirname(self::indexFile());
        @mkdir($dir, 0755, true);
        $fh = @fopen($dir . '/waiting-comments.lock', 'c');
        $locked = false;
        try {
            if ($fh !== false) {
                $deadline = microtime(true) + 2.0;
                while (!($locked = @flock($fh, LOCK_EX | LOCK_NB))) {
                    if (microtime(true) >= $deadline) break;
                    usleep(20000);
                }
            }
            $new = $change(self::readIndex());
            AtomicWriteService::writeJson(self::indexFile(), ['schema' => 1, 'last' => (int)$new['last'], 'items' => $new['items']]);
        } finally {
            if ($fh !== false) { if ($locked) @flock($fh, LOCK_UN); @fclose($fh); }
        }
    }

    /** Remember that a comment waits. @param array<string,mixed> $ref @param array<string,mixed> $ctx */
    public static function track(array $ref, array $ctx = []): void
    {
        try {
            $key = self::keyOf($ref);
            $at = self::now();
            self::updateIndex(static function (array $idx) use ($key, $ref, $at): array { $idx['items'][$key] = ['ref' => $ref, 'at' => $at]; return $idx; });
        } catch (\Throwable $e) { /* advisory */ }
    }

    /** @param array<string,mixed> $ref */
    private static function untrack(array $ref): void
    {
        try {
            $key = self::keyOf($ref);
            if (!isset(self::readIndex()['items'][$key])) return;
            self::updateIndex(static function (array $idx) use ($key): array { unset($idx['items'][$key]); return $idx; });
        } catch (\Throwable $e) { /* advisory */ }
    }

    /**
     * A record that waits for more than 10 minutes while no queue holds an item for it was lost (a stop between two writes, a queue file that
     * went away). It becomes `failed`, so the person can send it again. Runs at most once in 10 minutes.
     * @param callable():array<string,true> $queuedKeys keys of the refs that the queues hold now
     */
    public static function reconcile(int $now, callable $queuedKeys): void
    {
        $idx = self::readIndex();
        if ($now - $idx['last'] < self::RECONCILE_GAP_SECONDS && $idx['last'] <= $now) return;
        self::updateIndex(static function (array $i) use ($now): array { $i['last'] = $now; return $i; });
        $queued = null;
        foreach ($idx['items'] as $key => $e) {
            $ref = is_array($e['ref'] ?? null) ? $e['ref'] : null;
            $age = $now - (int)($e['at'] ?? 0);
            if ($ref === null || $age > self::INDEX_KEEP_SECONDS) { self::untrackKey((string)$key); continue; }
            if ($age < self::LOST_AFTER_SECONDS) continue;
            $queued = $queued ?? $queuedKeys();
            if (isset($queued[$key])) continue;
            $ctx = self::ctxOf($ref);
            if (isset($ctx['error'])) continue;      // the notebook is not reachable now; try again at the next reconcile
            $reply = isset($ref['reply']) && $ref['reply'] !== null ? (int)$ref['reply'] : null;
            $f = NotebookService::commentFacts($ctx, (string)$ref['artefactId'], (string)$ref['commentId'], $reply);
            if (isset($f['error']) || ($f['delivery']['state'] ?? '') !== 'waiting') { self::untrackKey((string)$key); continue; }
            $r = NotebookService::setCommentDelivery($ctx, (string)$ref['artefactId'], (string)$ref['commentId'], $reply,
                ['state' => 'failed', 'at' => gmdate('Y-m-d\TH:i:s\Z', $now), 'reason' => 'The plugin lost track of this comment. Send it again.'], ['waiting']);
            if ($r['ok']) self::untrackKey((string)$key);
        }
    }

    private static function untrackKey(string $key): void
    {
        try {
            self::updateIndex(static function (array $idx) use ($key): array { unset($idx['items'][$key]); return $idx; });
        } catch (\Throwable $e) { /* advisory */ }
    }
}
