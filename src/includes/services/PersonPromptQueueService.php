<?php
declare(strict_types=1);

namespace AICliAgents\Services;

use Closure;

/** Keeps person-authored web chat prompts apart from Relay notices. */
final class PersonPromptQueueService
{
    public const MAX_PROMPT_CHARS = 4000;
    public const MAX_PROMPT_BYTES = 16000;
    public const MAX_ITEMS = 20;

    private const FORMAT_VERSION = 2;
    private const MAX_QUEUE_BYTES = 512000;
    private const LOCK_WAIT_SECONDS = 1.0;
    private const ATTEMPT_STALE_SECONDS = 60;

    private WorkspaceBindingService $bindings;
    /** @var Closure():array<string,mixed> */
    private Closure $actorLookup;
    /** @var Closure(string,string):array<string,mixed> */
    private Closure $readinessLookup;
    /** @var Closure(string,string,string,int,int):array<string,mixed> */
    private Closure $pastePrompt;
    /** @var Closure():string */
    private Closure $stateDirectory;
    /** @var Closure():?string */
    private Closure $authKeyLookup;

    /** Callbacks keep tests on fixture state and away from live workspaces. */
    public function __construct(
        ?WorkspaceBindingService $bindings = null,
        ?callable $actorLookup = null,
        ?callable $readinessLookup = null,
        ?callable $pastePrompt = null,
        ?callable $stateDirectory = null,
        ?callable $authKeyLookup = null
    ) {
        $this->bindings = $bindings ?? new WorkspaceBindingService();
        $this->actorLookup = $actorLookup !== null
            ? Closure::fromCallable($actorLookup)
            : static fn(): array => EventActor::current();
        $this->readinessLookup = $readinessLookup !== null
            ? Closure::fromCallable($readinessLookup)
            : static fn(string $agent, string $workspace): array => TmuxService::paneAcceptsInput($agent, $workspace);
        $this->pastePrompt = $pastePrompt !== null
            ? Closure::fromCallable($pastePrompt)
            : static fn(string $agent, string $workspace, string $text, int $revision, int $epoch): array =>
                TmuxService::pastePersonPromptAndConfirm($agent, $workspace, $text, $revision, $epoch);
        $this->stateDirectory = $stateDirectory !== null
            ? Closure::fromCallable($stateDirectory)
            : static fn(): string => self::queueDirectoryPath();
        $this->authKeyLookup = $authKeyLookup !== null
            ? Closure::fromCallable($authKeyLookup)
            : static fn(): ?string => self::readOrCreateAuthKey();
    }

    /** Add one person-authored prompt, then try the oldest ready prompt once. */
    public function submit(
        string $routeWorkspaceId,
        string $requestedWorkspaceId,
        string $clientRequestId,
        string $text,
        string $expectedConversationId,
        ?int $expectedBindingRevision,
        ?int $expectedRuntimeEpoch
    ): array {
        if (!$this->isPerson()) return self::error('Only a person can send a chat message.');
        if (!self::validRequestId($clientRequestId)) return self::error('Refresh chat before sending this message.');
        $textError = self::textError($text);
        if ($textError !== null) return self::error($textError);

        $binding = $this->checkedBinding(
            $routeWorkspaceId,
            $requestedWorkspaceId,
            $expectedConversationId,
            $expectedBindingRevision,
            $expectedRuntimeEpoch
        );
        if (isset($binding['error'])) return self::error((string)$binding['error']);

        $created = $this->mutate($routeWorkspaceId, function (array &$queue) use (
            $clientRequestId, $text, $binding
        ): array {
            foreach ($queue['items'] as $item) {
                if (($item['clientRequestId'] ?? '') !== $clientRequestId) continue;
                if (!hash_equals((string)($item['text'] ?? ''), $text)) {
                    return ['status' => 'error', 'message' => 'This message was already sent with different text. Refresh chat before sending it again.'];
                }
                return ['status' => 'ok', 'itemId' => (string)($item['id'] ?? '')];
            }

            self::pruneFinished($queue['items']);
            if (count($queue['items']) >= self::MAX_ITEMS) {
                return ['status' => 'error', 'message' => 'The chat queue is full. Wait for a message to finish before you send another.'];
            }

            $id = self::newId();
            $item = [
                'id' => $id,
                'clientRequestId' => $clientRequestId,
                'text' => $text,
                'status' => 'queued',
                'reason' => 'Your message is waiting for a safe time to send.',
                'createdAt' => time(),
                'workspaceId' => (string)$binding['workspaceId'],
                'agent' => (string)$binding['agent'],
                'workspacePath' => (string)$binding['workspacePath'],
                'conversationId' => (string)$binding['conversationId'],
                'bindingRevision' => (int)$binding['bindingRevision'],
                'runtimeEpoch' => (int)$binding['runtimeEpoch'],
            ];
            $auth = $this->itemAuth((string)$binding['workspaceId'], $item);
            if ($auth === null) return ['status' => 'error', 'message' => 'The chat queue is not available. Your message was not accepted.'];
            $item['auth'] = $auth;
            $queue['items'][] = $item;
            return ['status' => 'ok', 'itemId' => $id, '_save' => true];
        });
        if (($created['status'] ?? '') !== 'ok') return self::error((string)($created['message'] ?? 'The chat queue is not available. Your message was not accepted.'));

        $this->drainOne($routeWorkspaceId);
        $result = $this->queueResult($routeWorkspaceId, (string)($created['itemId'] ?? ''));
        if (($result['status'] ?? '') !== 'ok') return $result;
        return $result;
    }

    /** Check the current page binding, then make one safe delivery attempt. */
    public function refresh(
        string $routeWorkspaceId,
        string $requestedWorkspaceId,
        string $expectedConversationId,
        ?int $expectedBindingRevision,
        ?int $expectedRuntimeEpoch
    ): array {
        if (!$this->isPerson()) return self::error('Only a person can check chat delivery.');
        $binding = $this->checkedBinding(
            $routeWorkspaceId,
            $requestedWorkspaceId,
            $expectedConversationId,
            $expectedBindingRevision,
            $expectedRuntimeEpoch
        );
        if (isset($binding['error'])) return self::error((string)$binding['error']);

        $this->drainOne($routeWorkspaceId);
        return $this->queueResult($routeWorkspaceId);
    }

    /** Drain pending queues from the supervisor. This entry point is system-only. */
    public function drainAllPending(): array
    {
        // WEB_CHAT_VIEW.md: the switch "Chat view" is off, so no queued chat message is typed (the queue is kept).
        if (!FeatureSwitches::enabled('webchat')) {
            return ['status' => 'off', 'checked' => 0];
        }
        try {
            $actor = ($this->actorLookup)();
        } catch (\Throwable) {
            return ['status' => 'refused', 'checked' => 0];
        }
        if (!is_array($actor) || ($actor['type'] ?? '') !== 'system') {
            return ['status' => 'refused', 'checked' => 0];
        }
        try {
            $directory = rtrim((string)($this->stateDirectory)(), '/');
        } catch (\Throwable) {
            return ['status' => 'unavailable', 'checked' => 0];
        }
        $pendingDir = $directory . '/pending';
        if ($directory === '' || is_link($directory) || is_link($pendingDir) || !is_dir($pendingDir)) {
            return ['status' => 'ok', 'checked' => 0];
        }
        $checked = 0;
        foreach (glob($pendingDir . '/*.work') ?: [] as $marker) {
            if (is_link($marker) || !is_file($marker)) continue;
            $workspaceId = basename($marker, '.work');
            if (!self::validWorkspaceId($workspaceId)) continue;
            $this->drainOne($workspaceId);
            $checked++;
        }
        return ['status' => 'ok', 'checked' => $checked];
    }

    /** Confirm the route and all three saved binding values before a send. */
    private function checkedBinding(
        string $routeWorkspaceId,
        string $requestedWorkspaceId,
        string $expectedConversationId,
        ?int $expectedBindingRevision,
        ?int $expectedRuntimeEpoch
    ): array {
        if ($expectedConversationId === '' || $expectedBindingRevision === null || $expectedBindingRevision < 1
            || $expectedRuntimeEpoch === null || $expectedRuntimeEpoch < 1) {
            return ['error' => 'This workspace is not ready. Refresh chat before sending a message.'];
        }
        $binding = $this->bindings->read(
            $routeWorkspaceId,
            $requestedWorkspaceId,
            $expectedConversationId,
            $expectedBindingRevision,
            $expectedRuntimeEpoch
        );
        if (($binding['status'] ?? '') !== 'ok') {
            return ['error' => (string)($binding['reason'] ?? 'This workspace is not available. Refresh chat before sending a message.')];
        }
        if (($binding['state'] ?? '') !== 'bound'
            || (string)($binding['conversationId'] ?? '') !== $expectedConversationId
            || ($binding['bindingRevision'] ?? null) !== $expectedBindingRevision
            || ($binding['runtimeEpoch'] ?? null) !== $expectedRuntimeEpoch) {
            return ['error' => 'The conversation changed. Refresh chat before sending a message.'];
        }
        return $binding;
    }

    /** Reserve one queued prompt, send it, and save the result. */
    private function drainOne(string $workspaceId): void
    {
        $reservation = $this->mutate($workspaceId, function (array &$queue) use ($workspaceId): array {
            $changed = false;
            $now = time();
            foreach ($queue['items'] as &$item) {
                if (($item['status'] ?? '') === 'attempting'
                    && $now - (int)($item['attemptStartedAt'] ?? $now) >= self::ATTEMPT_STALE_SECONDS) {
                    $item['status'] = 'uncertain';
                    $item['reason'] = self::uncertainReason();
                    $changed = true;
                }
            }
            unset($item);

            foreach ($queue['items'] as $item) {
                if (($item['status'] ?? '') === 'attempting') {
                    return ['status' => 'ok', 'attemptId' => null, '_save' => $changed];
                }
            }

            $current = $this->bindings->read($workspaceId, $workspaceId);
            $candidateIndex = null;
            foreach ($queue['items'] as $index => &$item) {
                if (($item['status'] ?? '') !== 'queued') continue;
                if (!self::itemMatchesBinding($item, $current)) {
                    $item['status'] = 'blocked';
                    $item['reason'] = self::bindingChangeReason($item, $current);
                    $changed = true;
                    continue;
                }
                if ($candidateIndex === null) $candidateIndex = $index;
            }
            unset($item);

            if ($candidateIndex === null) return ['status' => 'ok', 'attemptId' => null, '_save' => $changed];
            $candidate = $queue['items'][$candidateIndex];
            $ready = ($this->readinessLookup)((string)$candidate['agent'], $workspaceId);
            if (!is_array($ready) || ($ready['ready'] ?? false) !== true) {
                $reason = self::readinessReason((string)(is_array($ready) ? ($ready['reason'] ?? '') : ''));
                if (($queue['items'][$candidateIndex]['reason'] ?? '') !== $reason) {
                    $queue['items'][$candidateIndex]['reason'] = $reason;
                    $changed = true;
                }
                return ['status' => 'ok', 'attemptId' => null, '_save' => $changed];
            }

            $attemptId = self::newId();
            $queue['items'][$candidateIndex]['status'] = 'attempting';
            $queue['items'][$candidateIndex]['attemptId'] = $attemptId;
            $queue['items'][$candidateIndex]['attemptStartedAt'] = $now;
            $queue['items'][$candidateIndex]['reason'] = 'The plugin is sending your message.';
            return ['status' => 'ok', 'attemptId' => $attemptId, 'item' => $queue['items'][$candidateIndex], '_save' => true];
        });

        $attemptId = is_string($reservation['attemptId'] ?? null) ? $reservation['attemptId'] : '';
        if ($attemptId === '' || !is_array($reservation['item'] ?? null)) return;

        // Re-read the binding after reserving the item and immediately before paste.
        // The queue lock cannot also lock the workspace binding store.
        $current = $this->bindings->read($workspaceId, $workspaceId);
        if (!self::itemMatchesBinding($reservation['item'], $current)) {
            $reason = self::bindingChangeReason($reservation['item'], $current);
            $this->mutate($workspaceId, static function (array &$queue) use ($attemptId, $reason): array {
                foreach ($queue['items'] as &$item) {
                    if (($item['attemptId'] ?? '') !== $attemptId) continue;
                    $item['status'] = 'blocked';
                    $item['reason'] = $reason;
                    unset($item['attemptId'], $item['attemptStartedAt']);
                    unset($item);
                    return ['status' => 'ok', '_save' => true];
                }
                unset($item);
                return ['status' => 'ok'];
            });
            return;
        }

        try {
            $result = ($this->pastePrompt)(
                (string)$reservation['item']['agent'],
                $workspaceId,
                (string)$reservation['item']['text'],
                (int)$reservation['item']['bindingRevision'],
                (int)$reservation['item']['runtimeEpoch']
            );
        } catch (\Throwable) {
            $result = ['status' => 'uncertain'];
        }

        $this->mutate($workspaceId, function (array &$queue) use ($attemptId, $result): array {
            foreach ($queue['items'] as &$item) {
                if (($item['attemptId'] ?? '') !== $attemptId) continue;
                if (($result['status'] ?? '') === 'deferred') {
                    $item['status'] = 'queued';
                    $item['reason'] = self::readinessReason((string)($result['reason'] ?? ''));
                } elseif (($result['status'] ?? '') === 'not_sent') {
                    $item['status'] = 'queued';
                    $item['reason'] = 'The plugin did not paste the message. It is still waiting.';
                } elseif (($result['status'] ?? '') === 'changed') {
                    $item['status'] = 'blocked';
                    $item['reason'] = 'Not sent: the conversation changed. Refresh chat before sending it again.';
                } elseif (($result['status'] ?? '') === 'ok' && ($result['confirmed'] ?? null) === true) {
                    $item['status'] = 'submitted';
                    $item['reason'] = 'The plugin sent your message to the workspace.';
                } else {
                    $item['status'] = 'uncertain';
                    $item['reason'] = self::uncertainReason((string)($result['reason'] ?? ''));
                }
                unset($item['attemptId'], $item['attemptStartedAt']);
                return ['status' => 'ok', '_save' => true];
            }
            unset($item);
            return ['status' => 'ok'];
        });
    }

    /** Read one workspace queue under its private, bounded lock. */
    private function queueResult(string $workspaceId, string $itemId = ''): array
    {
        $result = $this->mutate($workspaceId, static function (array &$queue): array {
            return ['status' => 'ok', 'items' => self::publicItems($queue['items'])];
        });
        if (($result['status'] ?? '') !== 'ok') return self::error((string)($result['message'] ?? 'The chat queue is not available.'));
        if ($itemId !== '') {
            foreach ($result['items'] as $item) {
                if (($item['id'] ?? '') === $itemId) return ['status' => 'ok', 'item' => $item, 'items' => $result['items']];
            }
        }
        return ['status' => 'ok', 'items' => $result['items']];
    }

    /** Change one queue file while holding its non-blocking workspace lock. */
    private function mutate(string $workspaceId, callable $change): array
    {
        if (!self::validWorkspaceId($workspaceId)) return self::error('This workspace is not available.');
        try {
            $directory = rtrim((string)($this->stateDirectory)(), '/');
        } catch (\Throwable) {
            return self::error('The chat queue is not available. Your message was not accepted.');
        }
        if ($directory === '' || is_link($directory)) return self::error('The chat queue is not available. Your message was not accepted.');
        if (!is_dir($directory) && !@mkdir($directory, 0700, true) && !is_dir($directory)) {
            return self::error('The chat queue is not available. Your message was not accepted.');
        }
        @chmod($directory, 0700);

        $file = $directory . '/' . $workspaceId . '.json';
        $lockPath = $directory . '/' . $workspaceId . '.lock';
        if (is_link($file) || is_link($lockPath)) return self::error('The chat queue is not available. Your message was not accepted.');

        $oldUmask = umask(0077);
        $lock = @fopen($lockPath, 'c');
        umask($oldUmask);
        if (!is_resource($lock)) return self::error('The chat queue is not available. Your message was not accepted.');
        @chmod($lockPath, 0600);
        $lockStat = @fstat($lock);
        $pathStat = @lstat($lockPath);
        if (!is_array($lockStat) || !is_array($pathStat) || self::isLinkNow($lockPath)
            || ($lockStat['mode'] & 0170000) !== 0100000
            || $lockStat['ino'] !== $pathStat['ino'] || $lockStat['dev'] !== $pathStat['dev']) {
            fclose($lock);
            return self::error('The chat queue is not available. Your message was not accepted.');
        }

        $deadline = microtime(true) + self::LOCK_WAIT_SECONDS;
        while (!@flock($lock, LOCK_EX | LOCK_NB)) {
            if (microtime(true) >= $deadline) {
                fclose($lock);
                return self::error('The chat queue is busy. Try again.');
            }
            usleep(10000);
        }

        try {
            $queue = $this->readQueue($file, $workspaceId);
            if (!is_array($queue)) return self::error('The chat queue is not available. Your message was not accepted.');
            $result = $change($queue);
            if (!empty($result['_save'])) {
                if (!$this->writeQueue($file, $workspaceId, $queue)) return self::error('The chat queue could not save your message. Try again.');
                self::syncPendingMarker($directory, $workspaceId, $queue['items']);
            }
            unset($result['_save']);
            return $result;
        } catch (\Throwable) {
            return self::error('The chat queue is not available. Your message was not accepted.');
        } finally {
            @flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /** @return array{version:int,items:array<int,array<string,mixed>>}|null */
    private function readQueue(string $file, string $workspaceId): ?array
    {
        if (!file_exists($file)) return ['version' => self::FORMAT_VERSION, 'items' => []];
        if (is_link($file)) return null;
        $before = @lstat($file);
        if (!is_array($before) || ($before['mode'] & 0170000) !== 0100000
            || (int)$before['size'] > self::MAX_QUEUE_BYTES) return null;
        $handle = @fopen($file, 'rb');
        if (!is_resource($handle)) return null;
        try {
            $opened = @fstat($handle);
            $after = @lstat($file);
            if (!is_array($opened) || !is_array($after) || self::isLinkNow($file)
                || $opened['ino'] !== $before['ino'] || $opened['dev'] !== $before['dev']
                || $opened['ino'] !== $after['ino'] || $opened['dev'] !== $after['dev']) return null;
            $json = stream_get_contents($handle, self::MAX_QUEUE_BYTES + 1);
        } finally {
            fclose($handle);
        }
        if (!is_string($json) || strlen($json) > self::MAX_QUEUE_BYTES) return null;
        $queue = json_decode($json, true);
        if (!is_array($queue) || ($queue['version'] ?? null) !== self::FORMAT_VERSION
            || !is_array($queue['items'] ?? null) || count($queue['items']) > self::MAX_ITEMS) return null;
        $key = $this->authKey();
        if ($key === null) return null;
        foreach ($queue['items'] as $item) {
            if (!is_array($item) || !is_string($item['id'] ?? null) || !is_string($item['text'] ?? null)
                || self::textError($item['text']) !== null
                || !self::validQueueItem($item, $workspaceId)
                || !in_array($item['status'] ?? '', ['queued', 'attempting', 'submitted', 'uncertain', 'blocked'], true)) return null;
            $expected = hash_hmac('sha256', self::authPayload($workspaceId, $item), $key);
            if (!is_string($item['auth'] ?? null) || preg_match('/^[a-f0-9]{64}$/D', $item['auth']) !== 1
                || !hash_equals($expected, $item['auth'])) return null;
        }
        return ['version' => self::FORMAT_VERSION, 'items' => array_values($queue['items'])];
    }

    /** Save one bounded queue with a private mode. */
    private function writeQueue(string $file, string $workspaceId, array $queue): bool
    {
        if (is_link($file)) return false;
        $key = $this->authKey();
        if ($key === null || !is_array($queue['items'] ?? null)) return false;
        foreach ($queue['items'] as &$item) {
            if (!is_array($item)) {
                unset($item);
                return false;
            }
            $item['auth'] = hash_hmac('sha256', self::authPayload($workspaceId, $item), $key);
        }
        unset($item);
        try {
            $json = json_encode($queue, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return false;
        }
        if (strlen($json) > self::MAX_QUEUE_BYTES) return false;
        return AtomicWriteService::write($file, $json, 0600);
    }

    /** Let the supervisor find queued work without reading prompt text. */
    private static function syncPendingMarker(string $directory, string $workspaceId, array $items): void
    {
        $pendingDir = $directory . '/pending';
        if (is_link($pendingDir)) return;
        if (!is_dir($pendingDir) && !@mkdir($pendingDir, 0700, true) && !is_dir($pendingDir)) return;
        @chmod($pendingDir, 0700);
        $marker = $pendingDir . '/' . $workspaceId . '.work';
        if (is_link($marker)) return;
        $pending = false;
        foreach ($items as $item) {
            if (in_array($item['status'] ?? '', ['queued', 'attempting'], true)) {
                $pending = true;
                break;
            }
        }
        if ($pending) {
            AtomicWriteService::write($marker, '', 0600);
        } elseif (is_file($marker)) {
            @unlink($marker);
        }
    }

    /** Keep the queue bounded and retain unresolved uncertainty. */
    private static function pruneFinished(array &$items): void
    {
        while (count($items) >= self::MAX_ITEMS) {
            $remove = null;
            foreach ($items as $index => $item) {
                if (in_array($item['status'] ?? '', ['submitted', 'blocked'], true)) {
                    $remove = $index;
                    break;
                }
            }
            if ($remove === null) break;
            array_splice($items, $remove, 1);
        }
    }

    /** @return list<array<string,mixed>> */
    private static function publicItems(array $items): array
    {
        return array_map(static function (array $item): array {
            $status = (string)($item['status'] ?? 'blocked');
            return [
                'id' => (string)($item['id'] ?? ''),
                'clientRequestId' => (string)($item['clientRequestId'] ?? ''),
                'text' => (string)($item['text'] ?? ''),
                'status' => $status === 'attempting' ? 'queued' : $status,
                'reason' => $status === 'attempting' ? 'The plugin is sending your message.' : (string)($item['reason'] ?? ''),
                'createdAt' => (int)($item['createdAt'] ?? 0),
            ];
        }, array_values(array_filter($items, 'is_array')));
    }

    private function isPerson(): bool
    {
        try {
            $actor = ($this->actorLookup)();
            return is_array($actor) && ($actor['type'] ?? '') === 'human';
        } catch (\Throwable) {
            return false;
        }
    }

    private static function textError(string $text): ?string
    {
        if (trim($text) === '') return 'Enter a message before you send it.';
        if (strlen($text) > self::MAX_PROMPT_BYTES || preg_match('//u', $text) !== 1) {
            return 'This message is too long. Use 4,000 characters or fewer.';
        }
        $chars = preg_match_all('/./us', $text, $matches);
        if (!is_int($chars) || $chars > self::MAX_PROMPT_CHARS) {
            return 'This message is too long. Use 4,000 characters or fewer.';
        }
        // Also DEL and the one-character control codes U+0080 to U+009F (U+009B is another form of ESC [).
        if (preg_match('/[\x00-\x08\x0B-\x1F\x7F]|\xC2[\x80-\x9F]/', $text) === 1) {
            return 'Remove control characters from this message. Tabs and line breaks are allowed.';
        }
        return null;
    }

    private static function validWorkspaceId(string $workspaceId): bool
    {
        return preg_match('/^[A-Za-z0-9_-]{1,128}$/D', $workspaceId) === 1;
    }

    private static function validRequestId(string $requestId): bool
    {
        return preg_match('/^[A-Za-z0-9_-]{1,64}$/D', $requestId) === 1;
    }

    private static function itemMatchesBinding(array $item, array $binding): bool
    {
        return ($binding['status'] ?? '') === 'ok' && ($binding['state'] ?? '') === 'bound'
            && (string)($item['workspaceId'] ?? '') === (string)($binding['workspaceId'] ?? '')
            && (string)($item['agent'] ?? '') === (string)($binding['agent'] ?? '')
            && (string)($item['workspacePath'] ?? '') === (string)($binding['workspacePath'] ?? '')
            && (string)($item['conversationId'] ?? '') === (string)($binding['conversationId'] ?? '')
            && (int)($item['bindingRevision'] ?? 0) === (int)($binding['bindingRevision'] ?? 0)
            && (int)($item['runtimeEpoch'] ?? 0) === (int)($binding['runtimeEpoch'] ?? 0);
    }

    private static function bindingChangeReason(array $item, array $current): string
    {
        if (($current['status'] ?? '') !== 'ok' || ($current['state'] ?? '') !== 'bound') {
            return 'The conversation is not available. Refresh chat before sending this message again.';
        }
        if ((int)($item['runtimeEpoch'] ?? 0) !== (int)($current['runtimeEpoch'] ?? 0)) {
            return 'The workspace restarted while this message waited. Refresh chat before sending it again.';
        }
        return 'The conversation changed while this message waited. Refresh chat before sending it again.';
    }

    private static function readinessReason(string $reason): string
    {
        if (in_array($reason, ['box-typing', 'selector-cursor', 'task-list-selection', 'unknown-idle-shape', 'typed-input'], true)) {
            return 'Text is in the workspace input box. Your message is waiting.';
        }
        if (in_array($reason, ['agent-busy', 'turn-active'], true)) {
            return 'The agent is working. Your message is waiting.';
        }
        if ($reason === 'capture-failed') return 'The plugin cannot read the workspace screen. Your message is waiting.';
        return 'The workspace is not ready for a safe send. Your message is waiting.';
    }

    private static function uncertainReason(string $cause = ''): string
    {
        if ($cause === 'paste-timeout') {
            return 'The send timed out after the plugin started pasting. Check the conversation before you try again.';
        }
        if ($cause === 'paste-error') {
            return 'The plugin started pasting but could not confirm the result. Check the conversation before you try again.';
        }
        if ($cause === 'input-changed') {
            return 'The input box changed while the plugin was sending. Check the conversation before you try again.';
        }
        return 'The plugin is not sure it sent your message. Check the conversation before you try again.';
    }

    /** Protected views mask this key; an unprotected root workspace can still read it. */
    public static function authKeyPath(): string
    {
        $root = rtrim(SecretPaths::flashRoot(), '/');
        return $root === '' ? '' : $root . '/web-chat-queue.key';
    }

    /** The queue folder shared with the supervisor and web request handlers. */
    public static function queueDirectoryPath(): string
    {
        $root = rtrim(SecretPaths::stateRoot(), '/');
        return $root === '' ? '' : $root . '/web-chat-queue';
    }

    /** Create the queue folder before ShfsView plans a mask for it. */
    public static function ensureQueueDirectory(): bool
    {
        $directory = self::queueDirectoryPath();
        if ($directory === '') return false;
        $parent = dirname($directory);
        if (is_link($parent) || is_link($directory)) return false;
        if (!is_dir($directory) && !@mkdir($directory, 0700, true) && !is_dir($directory)) return false;
        if (self::isLinkNow($directory) || !is_dir($directory)) return false;
        @chmod($directory, 0700);
        $pending = $directory . '/pending';
        if (is_link($pending)) return false;
        if (!is_dir($pending) && !@mkdir($pending, 0700) && !is_dir($pending)) return false;
        if (self::isLinkNow($pending) || !is_dir($pending)) return false;
        @chmod($pending, 0700);
        return true;
    }

    /** Create the key before ShfsView plans the file mask. */
    public static function ensureAuthKey(): bool
    {
        return self::readOrCreateAuthKey() !== null;
    }

    private function authKey(): ?string
    {
        try {
            $key = ($this->authKeyLookup)();
            return is_string($key) && strlen($key) === 32 ? $key : null;
        } catch (\Throwable) {
            return null;
        }
    }

    private function itemAuth(string $workspaceId, array $item): ?string
    {
        $key = $this->authKey();
        return $key === null ? null : hash_hmac('sha256', self::authPayload($workspaceId, $item), $key);
    }

    private static function validQueueItem(array $item, string $workspaceId): bool
    {
        return ($item['workspaceId'] ?? null) === $workspaceId
            && is_string($item['id'] ?? null) && preg_match('/^[a-f0-9]{32}$/D', $item['id']) === 1
            && is_string($item['clientRequestId'] ?? null) && self::validRequestId($item['clientRequestId'])
            && is_string($item['text'] ?? null)
            && is_string($item['agent'] ?? null) && $item['agent'] !== ''
            && is_string($item['workspacePath'] ?? null) && $item['workspacePath'] !== ''
            && is_string($item['conversationId'] ?? null) && $item['conversationId'] !== ''
            && is_int($item['bindingRevision'] ?? null) && $item['bindingRevision'] > 0
            && is_int($item['runtimeEpoch'] ?? null) && $item['runtimeEpoch'] > 0
            && is_int($item['createdAt'] ?? null) && $item['createdAt'] > 0;
    }

    private static function authPayload(string $workspaceId, array $item): string
    {
        return json_encode([
            'format' => 'aicli-person-prompt-v2',
            'workspaceId' => $workspaceId,
            'bindingRevision' => $item['bindingRevision'] ?? null,
            'runtimeEpoch' => $item['runtimeEpoch'] ?? null,
            'id' => $item['id'] ?? null,
            'textHash' => hash('sha256', (string)($item['text'] ?? '')),
            'createdAt' => $item['createdAt'] ?? null,
            'clientRequestId' => $item['clientRequestId'] ?? null,
            'agent' => $item['agent'] ?? null,
            'workspacePath' => $item['workspacePath'] ?? null,
            'conversationId' => $item['conversationId'] ?? null,
            'status' => $item['status'] ?? null,
            'reason' => $item['reason'] ?? null,
            'attemptId' => $item['attemptId'] ?? null,
            'attemptStartedAt' => $item['attemptStartedAt'] ?? null,
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }

    private static function readOrCreateAuthKey(): ?string
    {
        $path = self::authKeyPath();
        $dir = dirname($path);
        if ($path === '' || is_link($dir) || !is_dir($dir) || is_link($path)) return null;
        $existing = self::readAuthKey($path);
        if ($existing !== null) return $existing;

        try {
            $key = random_bytes(32);
        } catch (\Throwable) {
            return null;
        }
        $oldUmask = umask(0077);
        $handle = @fopen($path, 'x');
        umask($oldUmask);
        if (!is_resource($handle)) return self::readAuthKey($path);
        @chmod($path, 0600);
        $written = 0;
        while ($written < strlen($key)) {
            $n = @fwrite($handle, substr($key, $written));
            if (!is_int($n) || $n < 1) break;
            $written += $n;
        }
        @fflush($handle);
        if (function_exists('fsync')) @fsync($handle);
        fclose($handle);
        if ($written !== strlen($key)) return null;
        return self::readAuthKey($path);
    }

    /**
     * Is the path a symbolic link now? The re-check after an open, mkdir or read must see the disk, not the stat
     * cache of PHP or an earlier answer: the stat cache is cleared for the path first.
     * @phpstan-impure
     */
    private static function isLinkNow(string $path): bool
    {
        clearstatcache(true, $path);
        return is_link($path);
    }

    private static function readAuthKey(string $path): ?string
    {
        if (is_link($path)) return null;
        $before = @lstat($path);
        if (!is_array($before) || ($before['mode'] & 0170000) !== 0100000
            || (int)$before['size'] !== 32 || ($before['mode'] & 0077) !== 0) return null;
        $handle = @fopen($path, 'rb');
        if (!is_resource($handle)) return null;
        try {
            $opened = @fstat($handle);
            $after = @lstat($path);
            if (!is_array($opened) || !is_array($after) || self::isLinkNow($path)
                || $opened['ino'] !== $before['ino'] || $opened['dev'] !== $before['dev']
                || $opened['ino'] !== $after['ino'] || $opened['dev'] !== $after['dev']) return null;
            $key = stream_get_contents($handle, 33);
        } finally {
            fclose($handle);
        }
        return is_string($key) && strlen($key) === 32 ? $key : null;
    }

    private static function newId(): string
    {
        return bin2hex(random_bytes(16));
    }

    private static function error(string $message): array
    {
        return ['status' => 'error', 'message' => $message];
    }
}
