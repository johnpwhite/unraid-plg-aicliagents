<?php
/**
 * <module_context>
 *     <name>CodexChatChannel</name>
 *     <description>The ChatChannel of a Codex workspace (docs/specs/WEB_CHAT_VIEW.md, "Channel per agent" and "Structured send and live
 *     activity", package W2-3, Forgejo #1405). The Codex terminal is a client of the workspace's own app-server, so the chat uses the same
 *     server. Stop sends turn/interrupt with the running turn id. A chat message is sent with turn/start, only when no turn runs. The model
 *     list comes from model/list. A model choice is saved for this workspace and conversation, and the next turn/start carries it.</description>
 *     <dependencies>CodexAppServerClient, CodexRemoteProcess (socket, record, policy), CodexRemoteRouter::pinEffectivePolicy, CodexRemoteService
 *     (folder check), ScreenChatChannel (fallback), SecretPaths (state folder for the saved choice).</dependencies>
 *     <constraints>It never starts a server, a terminal or a second Codex process. It sends only turn/start, turn/interrupt and read calls: never
 *     turn/steer and never thread/queue/*. The sandbox and approval of a turn are the recorded policy of the owning server, never a looser one;
 *     with no recorded policy it sends nothing. It checks thread id and folder before it acts. A call that went out is never repeated or
 *     replaced by another channel in the same action. It falls back to the screen path only when nothing was sent. It never logs message text.</constraints>
 * </module_context>
 */

namespace AICliAgents\Services;

use Closure;

final class CodexChatChannel implements ChatChannel
{
    private const MAX_TEXT_BYTES = 262144;
    /** The turn status read of activity() is reused for this long (seconds). */
    private const ACTIVITY_CACHE_SECONDS = 3;

    /** @var Closure():CodexAppServerClient */
    private Closure $clientFactory;
    /** @var Closure(string,string):array{status:string,socket?:string} */
    private Closure $endpoint;
    /** @var Closure(string):?array */
    private Closure $policyLookup;
    /** @var Closure(string):?array */
    private Closure $choiceLoad;
    /** @var Closure(string,array):bool */
    private Closure $choiceSave;
    private ChatChannel $fallback;
    /** @var Closure():int */
    private Closure $clock;
    /** @var Closure(string):?array */
    private Closure $activityLoad;
    /** @var Closure(string,array):bool */
    private Closure $activitySave;

    public function __construct(
        ?callable $clientFactory = null,
        ?callable $endpoint = null,
        ?callable $policyLookup = null,
        ?callable $choiceLoad = null,
        ?callable $choiceSave = null,
        ?ChatChannel $fallback = null,
        ?callable $clock = null,
        ?callable $activityLoad = null,
        ?callable $activitySave = null
    ) {
        $this->clientFactory = $clientFactory !== null ? Closure::fromCallable($clientFactory) : static fn(): CodexAppServerClient => new CodexAppServerClient();
        $this->endpoint = $endpoint !== null ? Closure::fromCallable($endpoint) : static fn(string $ws, string $path): array => self::defaultEndpoint($ws, $path);
        $this->policyLookup = $policyLookup !== null ? Closure::fromCallable($policyLookup) : static fn(string $ws): ?array => CodexRemoteProcess::workspacePolicy($ws);
        $this->choiceLoad = $choiceLoad !== null ? Closure::fromCallable($choiceLoad) : static fn(string $ws): ?array => self::loadChoice($ws);
        $this->choiceSave = $choiceSave !== null ? Closure::fromCallable($choiceSave) : static fn(string $ws, array $c): bool => self::saveChoice($ws, $c);
        $this->fallback = $fallback ?? new ScreenChatChannel();
        $this->clock = $clock !== null ? Closure::fromCallable($clock) : static fn(): int => time();
        $this->activityLoad = $activityLoad !== null ? Closure::fromCallable($activityLoad) : static fn(string $ws): ?array => self::loadActivity($ws);
        $this->activitySave = $activitySave !== null ? Closure::fromCallable($activitySave) : static fn(string $ws, array $c): bool => self::saveActivity($ws, $c);
    }

    // ---- stop ----

    public function stop(array $binding): array
    {
        $conn = $this->connect($binding);
        if ($conn['status'] === 'nosocket') return $this->fallback->stop($binding);
        if ($conn['status'] !== 'ok') return self::stopAnswer('unavailable');
        /** @var CodexAppServerClient $client */
        $client = $conn['client'];
        $threadId = (string)$binding['conversationId'];
        try {
            $turn = $conn['turn'];
            if (!$turn['running']) return self::stopAnswer('not_running');
            if ($turn['waiting']) return self::stopAnswer('waiting');
            $turnId = $this->runningTurnId($client, $threadId);
            if ($turnId === null) return self::stopAnswer('unavailable');
            $sent = $client->request('turn/interrupt', ['threadId' => $threadId, 'turnId' => $turnId]);
            if (empty($sent['ok'])) {
                // The turn ended between the list and the interrupt: the server says there is no active turn.
                $text = strtolower((string)($sent['error']['message'] ?? ''));
                if ($text !== '' && preg_match('/\bno\s+(active|running|in[- ]progress)\s+turn\b|\bturn\b.*\bnot\s+(active|running|found|in progress)\b|\bnot\s+(active|running)\b/', $text) === 1) {
                    return self::stopAnswer('not_running');
                }
                return self::stopAnswer('unavailable');
            }
            $again = $client->request('thread/read', ['threadId' => $threadId, 'includeTurns' => false]);
            if (!empty($again['ok']) && !self::isActive($again['result'])) return self::stopAnswer('stopped');
            return self::stopAnswer('sent');
        } finally {
            $client->close();
        }
    }

    // ---- deliver ----

    public function deliver(array $binding, array $item): array
    {
        $text = (string)($item['text'] ?? '');
        $itemId = (string)($item['id'] ?? '');
        if ($text === '' || $itemId === '' || strlen($text) > self::MAX_TEXT_BYTES) return ['supported' => false];
        $policy = ($this->policyLookup)((string)$binding['workspaceId']);
        if (!is_array($policy)) return ['supported' => false];

        $conn = $this->connect($binding);
        if ($conn['status'] === 'nosocket') return ['supported' => false];
        if ($conn['status'] === 'refused') {
            return ['supported' => true, 'result' => 'blocked', 'reason' => 'conversation-changed',
                'message' => 'The conversation in the terminal changed. This message was not sent. Copy it to the new conversation or cancel it.'];
        }
        if ($conn['status'] !== 'ok') {
            return ['supported' => true, 'result' => 'not_ready', 'reason' => 'read-timeout', 'message' => 'The plugin could not read the agent in time. The message waits.'];
        }
        /** @var CodexAppServerClient $client */
        $client = $conn['client'];
        try {
            if ($conn['turn']['running']) {
                return ['supported' => true, 'result' => 'not_ready', 'reason' => 'agent-busy', 'message' => 'The agent is busy with a turn.'];
            }
            $params = [
                'threadId' => (string)$binding['conversationId'],
                'input' => [['type' => 'text', 'text' => $text, 'text_elements' => []]],
                'clientUserMessageId' => $itemId,
            ];
            $choice = ($this->choiceLoad)((string)$binding['workspaceId']);
            if (is_array($choice) && (string)($choice['conversationId'] ?? '') === (string)$binding['conversationId']) {
                if (is_string($choice['model'] ?? null) && $choice['model'] !== '') $params['model'] = $choice['model'];
                if (is_string($choice['effort'] ?? null) && $choice['effort'] !== '') $params['effort'] = $choice['effort'];
            }
            $pinned = CodexRemoteRouter::pinEffectivePolicy(['params' => $params], 'turn/start', $policy);
            if ($pinned === null || !is_array($pinned['params'] ?? null)) return ['supported' => false];
            // A turn can start in the terminal between the first read and the send. Read once more right before turn/start.
            $recheck = $client->request('thread/read', ['threadId' => (string)$binding['conversationId'], 'includeTurns' => false]);
            if (empty($recheck['ok'])) {
                return ['supported' => true, 'result' => 'not_ready', 'reason' => 'read-timeout', 'message' => 'The plugin could not read the agent in time. The message waits.'];
            }
            if (self::isActive($recheck['result'])) {
                return ['supported' => true, 'result' => 'not_ready', 'reason' => 'agent-busy', 'message' => 'The agent is busy with a turn.'];
            }
            $reply = $client->request('turn/start', $pinned['params']);
            if (!empty($reply['ok'])) {
                $turnId = (string)($reply['result']['turn']['id'] ?? '');
                return ['supported' => true, 'result' => 'submitted', 'ack' => $turnId];
            }
            // The call went out, so a lost or refused reply is never retried here or by paste.
            return ['supported' => true, 'result' => 'uncertain', 'message' => 'The plugin could not confirm that Codex took the message.'];
        } finally {
            $client->close();
        }
    }

    /**
     * After a lost reply: is the message with this client id in the thread? True means it was sent. Null means the plugin could not tell.
     * @param array<string,mixed> $binding
     */
    public function wasSent(array $binding, string $clientMessageId): ?bool
    {
        if ($clientMessageId === '') return null;
        $conn = $this->connect($binding);
        if ($conn['status'] !== 'ok') return null;
        /** @var CodexAppServerClient $client */
        $client = $conn['client'];
        try {
            $r = $client->request('thread/items/list', ['threadId' => (string)$binding['conversationId'], 'limit' => 50, 'sortDirection' => 'desc']);
            if (empty($r['ok']) || !is_array($r['result']['data'] ?? null)) return null;
            foreach ($r['result']['data'] as $item) {
                if (is_array($item) && ($item['type'] ?? '') === 'userMessage' && (string)($item['clientId'] ?? '') === $clientMessageId) return true;
            }
            return false;
        } finally {
            $client->close();
        }
    }

    // ---- model ----

    public function modelState(array $binding): array
    {
        $conn = $this->connect($binding);
        if ($conn['status'] !== 'ok') return $this->fallback->modelState($binding);
        /** @var CodexAppServerClient $client */
        $client = $conn['client'];
        try {
            $list = $client->request('model/list', ['limit' => 100, 'includeHidden' => false]);
            if (empty($list['ok']) || !is_array($list['result']['data'] ?? null)) return $this->fallback->modelState($binding);
            $choices = [];
            foreach ($list['result']['data'] as $m) {
                if (!is_array($m) || !empty($m['hidden'])) continue;
                $id = (string)($m['model'] ?? '');
                if ($id === '' || strlen($id) > 120 || preg_match('/[\x00-\x1F\x7F]/', $id) === 1) continue;
                $efforts = [];
                foreach ((array)($m['supportedReasoningEfforts'] ?? []) as $e) {
                    $name = is_array($e) ? (string)($e['reasoningEffort'] ?? '') : '';
                    if ($name !== '' && strlen($name) <= 40) $efforts[] = $name;
                }
                $label = (string)($m['displayName'] ?? '');
                $choices[] = ['id' => $id, 'label' => $label !== '' ? substr(WorkspaceScreenService::mask($label), 0, 80) : $id, 'efforts' => $efforts];
            }
            $current = null;
            $thread = $conn['thread'];
            $model = (string)($thread['model'] ?? '');
            if ($model !== '') {
                $effort = is_string($thread['reasoningEffort'] ?? null) ? (string)$thread['reasoningEffort'] : null;
                $label = $model;
                foreach ($choices as $c) if ($c['id'] === $model) $label = $c['label'];
                $current = ['model' => $model, 'label' => $label, 'effort' => $effort, 'source' => 'agent'];
            }
            $state = ['current' => $current, 'choices' => $choices, 'canChange' => $choices !== [], 'reason' => ''];
            $saved = ($this->choiceLoad)((string)$binding['workspaceId']);
            if (is_array($saved) && (string)($saved['conversationId'] ?? '') === (string)$binding['conversationId']) {
                $state['pending'] = ['model' => (string)($saved['model'] ?? ''), 'effort' => (string)($saved['effort'] ?? '')];
            }
            return $state;
        } finally {
            $client->close();
        }
    }

    public function setModel(array $binding, string $model, string $effort): array
    {
        $state = $this->modelState($binding);
        if (empty($state['canChange'])) {
            return ['result' => 'refused', 'message' => 'The plugin could not read the model list. Try again, or change the model in the terminal.'];
        }
        $found = null;
        foreach ($state['choices'] as $c) if ($c['id'] === $model) $found = $c;
        if ($found === null || ($effort !== '' && !in_array($effort, $found['efforts'], true))) {
            return ['result' => 'refused', 'message' => 'Choose a model and effort from the list.'];
        }
        $saved = ($this->choiceSave)((string)$binding['workspaceId'], [
            'conversationId' => (string)$binding['conversationId'], 'model' => $model, 'effort' => $effort, 'savedAt' => time(),
        ]);
        if (!$saved) return ['result' => 'refused', 'message' => 'The plugin could not save the choice. Try again.'];
        return ['result' => 'pending_next_message', 'message' => 'Applies from your next message.'];
    }


    /**
     * #1416: Codex has no event channel. The turn status of the workspace app-server says what the agent does: an active thread is Working,
     * an active thread with flags (an approval or an input request) is Waiting. An idle thread, no server or an error gives null, and the
     * screen decides. The answer is kept a few seconds, because the page polls often and each read opens the socket.
     *
     * @return ?array{state:string,since:int,last:int,open:bool,live:bool}
     */
    public function activity(array $binding): ?array
    {
        $workspaceId = (string)($binding['workspaceId'] ?? '');
        if ($workspaceId === '') return null;
        $now = (int)($this->clock)();
        try {
            $cached = ($this->activityLoad)($workspaceId);
            if (is_array($cached) && is_int($cached['at'] ?? null) && $now - $cached['at'] >= 0 && $now - $cached['at'] < self::ACTIVITY_CACHE_SECONDS
                && (string)($cached['thread'] ?? '') === (string)($binding['conversationId'] ?? '')) {
                return self::activityAnswer((string)($cached['state'] ?? ''), $now);
            }
            $conn = $this->connect($binding);
        } catch (\Throwable) {
            return null;
        }
        $state = '';
        if ($conn['status'] === 'ok') {
            /** @var CodexAppServerClient $client */
            $client = $conn['client'];
            $client->close();
            $turn = $conn['turn'];
            $state = $turn['running'] ? ($turn['waiting'] ? 'waiting' : 'working') : '';
        } elseif ($conn['status'] !== 'timeout' && $conn['status'] !== 'refused') {
            return null; // no server: nothing was opened, so there is nothing to save
        }
        try {
            ($this->activitySave)($workspaceId, ['at' => $now, 'state' => $state, 'thread' => (string)($binding['conversationId'] ?? '')]);
        } catch (\Throwable) {
            // A cache that cannot be saved only costs one more read.
        }
        return self::activityAnswer($state, $now);
    }

    /** @return ?array{state:string,since:int,last:int,open:bool,live:bool} */
    private static function activityAnswer(string $state, int $now): ?array
    {
        if ($state !== 'working' && $state !== 'waiting') return null;
        return ['state' => $state, 'since' => $now, 'last' => $now, 'open' => $state === 'working', 'live' => true];
    }

    // ---- connection ----

    /**
     * Open the workspace server and check that the bound thread and folder are the ones it holds.
     * status: ok | nosocket (nothing was sent, the screen path may serve) | refused (thread or folder differs).
     * @param array<string,mixed> $binding
     * @return array{status:string,client?:CodexAppServerClient,thread?:array<string,mixed>,turn?:array{running:bool,waiting:bool}}
     */
    private function connect(array $binding): array
    {
        $workspaceId = (string)($binding['workspaceId'] ?? '');
        $threadId = (string)($binding['conversationId'] ?? '');
        $path = (string)($binding['workspacePath'] ?? '');
        if ($workspaceId === '' || $threadId === '' || $path === '') return ['status' => 'nosocket'];
        try {
            $endpoint = ($this->endpoint)($workspaceId, $path);
            if (($endpoint['status'] ?? '') === 'refused') return ['status' => 'refused'];
            if (($endpoint['status'] ?? '') !== 'ok' || !is_string($endpoint['socket'] ?? null)) return ['status' => 'nosocket'];
            $client = ($this->clientFactory)();
            if (!$client->open($endpoint['socket'])) return ['status' => 'nosocket'];
            $read = $client->request('thread/read', ['threadId' => $threadId, 'includeTurns' => false]);
            if (empty($read['ok'])) {
                $client->close();
                // An error answer means the server does not hold this thread (refused). No answer in time is only a timeout.
                return ['status' => isset($read['error']) ? 'refused' : 'timeout'];
            }
            $thread = is_array($read['result']['thread'] ?? null) ? $read['result']['thread'] : [];
            $expected = CodexRemoteService::canonicalWorkspaceCwd($path);
            $actual = CodexRemoteService::canonicalWorkspaceCwd((string)($thread['cwd'] ?? ''));
            if ((string)($thread['id'] ?? '') !== $threadId || $expected === '' || $actual === '' || $expected !== $actual) {
                $client->close();
                return ['status' => 'refused'];
            }
            return ['status' => 'ok', 'client' => $client, 'thread' => $thread, 'turn' => [
                'running' => self::isActive($read['result']),
                'waiting' => self::isWaiting($read['result']),
            ]];
        } catch (\Throwable) {
            return ['status' => 'nosocket'];
        }
    }

    private function runningTurnId(CodexAppServerClient $client, string $threadId): ?string
    {
        $r = $client->request('thread/turns/list', ['threadId' => $threadId, 'limit' => 10, 'sortDirection' => 'desc']);
        if (empty($r['ok']) || !is_array($r['result']['data'] ?? null)) return null;
        foreach ($r['result']['data'] as $turn) {
            if (is_array($turn) && ($turn['status'] ?? '') === 'inProgress' && is_string($turn['id'] ?? null) && $turn['id'] !== '') return $turn['id'];
        }
        return null;
    }

    /** @param array<string,mixed> $threadRead */
    private static function isActive(array $threadRead): bool
    {
        return ($threadRead['thread']['status']['type'] ?? '') === 'active';
    }

    /** @param array<string,mixed> $threadRead */
    private static function isWaiting(array $threadRead): bool
    {
        $flags = $threadRead['thread']['status']['activeFlags'] ?? [];
        return self::isActive($threadRead) && is_array($flags) && $flags !== [];
    }

    /** @return array{result:string,message:string} */
    private static function stopAnswer(string $result): array
    {
        $words = [
            'stopped' => 'Stopped. The agent is ready for a new message.',
            'sent' => 'Stop was sent. The agent is finishing the current step.',
            'not_running' => 'The agent had already finished. Nothing was stopped.',
            'waiting' => 'The agent waits for your answer. Stop does not answer questions. Answer it or open the terminal.',
            'unavailable' => 'The plugin could not reach the agent to stop it. Open the terminal and press Esc.',
        ];
        return ['result' => $result, 'message' => $words[$result]];
    }

    // ---- defaults ----

    /** @return array{status:string,socket?:string} */
    private static function defaultEndpoint(string $workspaceId, string $workspacePath): array
    {
        $status = CodexRemoteProcess::workspaceStatus($workspaceId);
        if (empty($status['running']) || empty($status['available'])) return ['status' => 'unavailable'];
        $record = CodexRemoteProcess::readWorkspaceRecord($workspaceId);
        if ($record === null || !CodexRemoteProcess::workspaceRecordMatches($record)) return ['status' => 'unavailable'];
        $expected = CodexRemoteService::canonicalWorkspaceCwd($workspacePath);
        $recorded = CodexRemoteService::canonicalWorkspaceCwd((string)($record['cwd'] ?? ''));
        if ($expected === '' || $recorded === '' || $expected !== $recorded) return ['status' => 'refused'];
        try {
            $socket = CodexRemoteProcess::workspaceSocket($workspaceId);
        } catch (\Throwable) {
            return ['status' => 'unavailable'];
        }
        if (!CodexRemoteProcess::isWorkspaceSocketEndpoint($socket)) return ['status' => 'unavailable'];
        return ['status' => 'ok', 'socket' => $socket];
    }

    private static function activityPath(string $workspaceId): ?string
    {
        $root = rtrim(SecretPaths::stateRoot(), '/');
        if ($root === '' || $workspaceId === '') return null;
        return $root . '/web-chat-codex-activity/' . substr(hash('sha256', $workspaceId), 0, 24) . '.json';
    }

    /** @return ?array<string,mixed> */
    private static function loadActivity(string $workspaceId): ?array
    {
        $path = self::activityPath($workspaceId);
        if ($path === null || is_link($path) || !is_file($path)) return null;
        $data = json_decode((string)@file_get_contents($path, false, null, 0, 1024), true);
        return is_array($data) ? $data : null;
    }

    private static function saveActivity(string $workspaceId, array $answer): bool
    {
        $path = self::activityPath($workspaceId);
        if ($path === null) return false;
        $dir = dirname($path);
        if (is_link($dir) || is_link($path)) return false;
        if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) return false;
        @chmod($dir, 0700);
        $ok = AtomicWriteService::writeJson($path, $answer);
        if ($ok) @chmod($path, 0600);
        return (bool)$ok;
    }

    private static function choicePath(string $workspaceId): ?string
    {
        $root = rtrim(SecretPaths::stateRoot(), '/');
        if ($root === '' || $workspaceId === '') return null;
        return $root . '/web-chat-codex-model/' . substr(hash('sha256', $workspaceId), 0, 24) . '.json';
    }

    /** @return ?array<string,mixed> */
    private static function loadChoice(string $workspaceId): ?array
    {
        $path = self::choicePath($workspaceId);
        if ($path === null || is_link($path) || !is_file($path)) return null;
        $data = json_decode((string)@file_get_contents($path, false, null, 0, 4096), true);
        return is_array($data) ? $data : null;
    }

    private static function saveChoice(string $workspaceId, array $choice): bool
    {
        $path = self::choicePath($workspaceId);
        if ($path === null) return false;
        $dir = dirname($path);
        if (is_link($dir) || is_link($path)) return false;
        if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) return false;
        @chmod($dir, 0700);
        $ok = AtomicWriteService::writeJson($path, $choice);
        if ($ok) @chmod($path, 0600);
        return (bool)$ok;
    }
}
