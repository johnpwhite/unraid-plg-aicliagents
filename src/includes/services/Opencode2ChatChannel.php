<?php
/**
 * <module_context>
 *     <name>Opencode2ChatChannel</name>
 *     <description>The ChatChannel of an OpenCode 2 workspace (docs/specs/WEB_CHAT_VIEW.md, package W2-4, Forgejo #1405). Stop posts the
 *     interrupt route of the workspace's own loopback server. Send posts the prompt route with its own message id (delivery "steer" while the agent works, else "queue") and
 *     confirms the item in the session inbox or the messages. The model is read from the footer of the terminal screen, and a change runs the plugin's model-list flow.
 *     The activity has no event source of its own: the plugin already reads the server's active-session list in the screen gate.</description>
 *     <dependencies>Opencode2ServerClient (finder, HTTP, verified-route flag), ScreenChatChannel (fallback for Stop), Opencode2ModelState,
 *     SpawnService (screenOf, switchOpencode2Model), TmuxService (paneAcceptsInput), PersonPromptQueueService (a queued command item).</dependencies>
 *     <constraints>Stop is used only when Opencode2ServerClient::routeVerified() says it was proven on this box; until then Stop
 *     uses the screen channel. The prompt route is used when the description of the server itself (GET /openapi.json) has it, else deliver() says supported:false (the guarded paste). A call that was sent is never followed by another
 *     channel in the same action: a lost answer is "unavailable" or "uncertain". A message goes in the middle of a turn (delivery steer) only when the queue says so (item.whileWorking). Never starts a server or an
 *     agent. A slash command is never posted as a prompt (the model would read it as words). The login never leaves the client.</constraints>
 * </module_context>
 */

namespace AICliAgents\Services;

use Closure;

final class Opencode2ChatChannel implements ChatChannel
{
    private const ID_RE = '/^[A-Za-z0-9_-]{1,80}$/D';
    /**
     * The prompt route of OpenCode 2 can take files, but this repository does not hold its schema (docs/specs/WEB_CHAT_ADD_MENU.md, check 5).
     * Until a person has read the schema from a running server and set this to true, the body holds the text only. The text with the
     * paths of the files always goes, so the agent has the files either way.
     */
    public const PROMPT_FILES_PROVEN = false;

    private ChatChannel $fallback;
    /** @var Closure(string):string */
    private Closure $screen;
    /** @var Closure(string):string */
    private Closure $home;
    /** @var Closure(string):bool */
    private Closure $ready;
    /** @var Closure(string,string):array<string,mixed> */
    private Closure $switch;
    /** @var Closure(array<string,mixed>,string):array<string,mixed> */
    private Closure $queueCommand;
    /** @var Closure(array<string,mixed>):?string */
    private Closure $databasePath;

    /** Callbacks keep tests off live panes, servers and files. */
    public function __construct(
        ?ChatChannel $fallback = null,
        ?callable $screen = null,
        ?callable $home = null,
        ?callable $ready = null,
        ?callable $switch = null,
        ?callable $queueCommand = null,
        ?callable $databasePath = null
    ) {
        $this->fallback = $fallback ?? new ScreenChatChannel();
        $this->screen = $screen !== null ? Closure::fromCallable($screen)
            : static fn(string $ws): string => SpawnService::screenOf('opencode2', $ws);
        // The cache folder of OpenCode 2 (XDG_CACHE_HOME of aicli-shell.sh: <home>/.cache/opencode2-xdg).
        $this->home = $home !== null ? Closure::fromCallable($home) : static function (string $ws): string {
            $user = (string)(getAICliConfig()['user'] ?? 'root');
            return self::cacheRootFor(
                Opencode2ServerClient::find($ws),
                RunUserService::isMarkedRestricted($ws),
                UtilityService::getWorkDir($user !== '' ? $user : 'root') . '/home'
            );
        };
        $this->ready = $ready !== null ? Closure::fromCallable($ready)
            : static fn(string $ws): bool => (TmuxService::paneAcceptsInput('opencode2', $ws)['ready'] ?? false) === true;
        $this->switch = $switch !== null ? Closure::fromCallable($switch)
            : static fn(string $ws, string $search): array => SpawnService::switchOpencode2Model($ws, $search);
        $this->queueCommand = $queueCommand !== null ? Closure::fromCallable($queueCommand)
            : static function (array $binding, string $text): array {
                $ws = (string)($binding['workspaceId'] ?? '');
                return (new PersonPromptQueueService())->submitCommand(
                    $ws, $ws, 'model' . bin2hex(random_bytes(8)), $text,
                    (string)($binding['conversationId'] ?? ''), (int)($binding['bindingRevision'] ?? 0), (int)($binding['runtimeEpoch'] ?? 0)
                );
            };
        $this->databasePath = $databasePath !== null ? Closure::fromCallable($databasePath)
            : static fn(array $binding): ?string => WebChatService::opencode2DatabasePath($binding);
    }

    // ------------------------------------------------------------------ stop

    public function stop(array $binding): array
    {
        $ws = (string)($binding['workspaceId'] ?? '');
        $session = (string)($binding['conversationId'] ?? '');
        // Before any call is sent, the screen channel may answer: the route is not proven, no server, no id, or no answer.
        if (!Opencode2ServerClient::routeVerified('interrupt') || preg_match(self::ID_RE, $session) !== 1) return $this->fallback->stop($binding);
        $server = Opencode2ServerClient::find($ws);
        if ($server === null) return $this->fallback->stop($binding);

        $active = Opencode2ServerClient::get($server, '/api/session/active');
        $running = $active === null ? null : self::activeIds($active['json']);
        if ($running === null) return $this->fallback->stop($binding);
        if (!in_array($session, $running, true)) return self::answer('not_running');
        // The session list is shared by every workspace: the session must belong to this workspace's folder (nothing is sent yet).
        if (!self::ownsSession($server, $session, rtrim((string)($binding['workspacePath'] ?? ''), '/'))) return $this->fallback->stop($binding);

        // From here the call goes out. A failure after this point never falls back to the Escape key.
        $post = Opencode2ServerClient::post($server, '/api/session/' . rawurlencode($session) . '/interrupt', []);
        if ($post === null || $post['status'] < 200 || $post['status'] > 299) return self::answer('unavailable');
        $flag = $post['json']['interrupted'] ?? ($post['json']['data']['interrupted'] ?? null);
        if ($flag === false) return self::answer('not_running');
        $again = Opencode2ServerClient::get($server, '/api/session/active');
        $left = $again === null ? null : self::activeIds($again['json']);
        if ($left !== null && !in_array($session, $left, true)) return self::answer('stopped');
        return self::answer('sent');
    }

    // --------------------------------------------------------------- deliver

    public function deliver(array $binding, array $item): array
    {
        $text = (string)($item['text'] ?? '');
        $ws = (string)($binding['workspaceId'] ?? '');
        $session = (string)($binding['conversationId'] ?? '');
        $folder = rtrim((string)($binding['workspacePath'] ?? ''), '/');
        // A command is typed in the terminal. Posted as a prompt, the model would read "/clear" as words.
        // ChatCommandPolicy::isCommand() also sees a command behind a leading space or an invisible character.
        if (($item['kind'] ?? '') === 'command' || ChatCommandPolicy::isCommand($text)) return ['supported' => false];
        if ($text === '' || $folder === '' || preg_match(self::ID_RE, $session) !== 1) return ['supported' => false];
        // #1515: after /clear the terminal shows a new, empty conversation. The message is typed there; the old conversation does not get it.
        if (ConfigService::conversationClearedAt($ws, $session) > 0) return ['supported' => false];
        $server = Opencode2ServerClient::find($ws);
        if ($server === null) return ['supported' => false];
        // WEB_CHAT_SEND_WHILE_WORKING.md: the server itself says whether it has the route and both delivery values. No flag file.
        if (!Opencode2ServerClient::promptRoute($server)) return ['supported' => false];

        // The live check: the session exists on this server and belongs to this workspace's folder (the session list is shared).
        if (!self::ownsSession($server, $session, $folder)) return ['supported' => false];

        // The item has its own message id, made once and saved on the item before the first post (the queue does it). The server returns the
        // original item for the same id, so one repeat after a lost answer is safe. Without a saved id (the Relay), a new id is made here.
        $saved = (string)($item['sendId'] ?? '');
        $messageId = preg_match(self::MESSAGE_ID_RE, $saved) === 1 ? $saved : self::newMessageId();
        $body = self::promptBody($text, $messageId, ($item['whileWorking'] ?? false) === true);
        $path = '/api/session/' . rawurlencode($session);

        // The call goes out here. A rejected call (a 4xx answer) on the first post was not taken: the message waits. A lost answer is checked in
        // the lists of the session, then the same id is posted once more. A 4xx after a lost answer proves nothing (the first post may have
        // been taken), so it is "uncertain". After that a failure is "uncertain" and never retried.
        for ($attempt = 1; $attempt <= 2; $attempt++) {
            $post = Opencode2ServerClient::post($server, $path . '/prompt', $body);
            $status = $post === null ? 0 : $post['status'];
            if ($status === 409) return ['supported' => true, 'result' => 'uncertain'];
            if ($status >= 400 && $status < 500) {
                if ($attempt > 1) return ['supported' => true, 'result' => 'uncertain'];
                return ['supported' => true, 'result' => 'not_ready', 'reason' => 'channel-refused', 'message' => 'The agent did not take the message. It waits.'];
            }
            if ($status >= 200 && $status <= 299) {
                $id = (string)($post['json']['data']['id'] ?? '');
                if (preg_match(self::ID_RE, $id) !== 1) return ['supported' => true, 'result' => 'uncertain'];
                // The server answered with our own id: it took the message. The lists are only for a lost answer.
                if ($id === $messageId) return ['supported' => true, 'result' => 'submitted', 'ack' => $id];
                return self::confirm($server, $path, $id);
            }
            // No answer, or a server error: did the item arrive anyway?
            if (self::confirm($server, $path, $messageId)['result'] === 'submitted') return ['supported' => true, 'result' => 'submitted', 'ack' => $messageId];
        }
        return ['supported' => true, 'result' => 'uncertain'];
    }

    /**
     * Confirm: the item waits in the inbox, or an idle agent already took it and it is a message of the session now.
     * @param array{port:int,password:string} $server
     * @return array<string,mixed>
     */
    private static function confirm(array $server, string $base, string $id): array
    {
        foreach (['/inbox', '/message'] as $where) {
            $r = Opencode2ServerClient::get($server, $base . $where);
            if ($r !== null && $r['status'] === 200 && self::listHasId($r['json'], $id)) return ['supported' => true, 'result' => 'submitted', 'ack' => $id];
        }
        return ['supported' => true, 'result' => 'uncertain'];
    }

    /**
     * After a lost answer: is the message with this id in the session? True: it is there. False: both lists answered and it is not there.
     * Null: the plugin could not tell. The queue settles an `uncertain` item with this (the inbox first, then the messages).
     * @param array<string,mixed> $binding
     */
    public function wasSent(array $binding, string $clientMessageId): ?bool
    {
        $session = (string)($binding['conversationId'] ?? '');
        if (preg_match(self::MESSAGE_ID_RE, $clientMessageId) !== 1 || preg_match(self::ID_RE, $session) !== 1) return null;
        $server = Opencode2ServerClient::find((string)($binding['workspaceId'] ?? ''));
        if ($server === null) return null;
        $unknown = false;
        foreach (['/inbox', '/message'] as $where) {
            $r = Opencode2ServerClient::get($server, '/api/session/' . rawurlencode($session) . $where);
            if ($r === null || $r['status'] !== 200) { $unknown = true; continue; }
            if (self::listHasId($r['json'], $clientMessageId)) return true;
        }
        return $unknown ? null : false;
    }

    private const MESSAGE_ID_RE = '/^msg_[A-Za-z0-9]{1,76}$/D';
    private static int $lastIdValue = 0;

    /** Tests only: forget the last id value, so a test can use a fixed time. */
    public static function resetIdCounterForTests(): void
    {
        self::$lastIdValue = 0;
    }

    /**
     * A new message id, in the shape that OpenCode 2 makes its own ids: "msg_", 12 hex characters of the time in milliseconds and a counter
     * (so the ids sort by time), and 14 random letters and digits. The value rises with every call, also inside one millisecond and when the
     * clock steps back, so five messages of one drain keep their order. The pattern is ^msg_[A-Za-z0-9]+$.
     */
    public static function newMessageId(?int $nowMs = null): string
    {
        $ms = $nowMs ?? (int)floor(microtime(true) * 1000);
        $value = max($ms * 0x1000, self::$lastIdValue + 1);
        self::$lastIdValue = $value;
        $alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789';
        $tail = '';
        for ($i = 0; $i < 14; $i++) $tail .= $alphabet[random_int(0, 61)];
        return 'msg_' . sprintf('%012x', $value & 0xFFFFFFFFFFFF) . $tail;
    }

    /**
     * The body of the prompt route. It never holds files while PROMPT_FILES_PROVEN is false. The files of a message are named in the text.
     * Delivery "steer" gives the message to the agent before its next model call, also in the middle of work. Delivery "queue" waits
     * until the agent finishes its current work. A person who chose "Wait until the agent is ready" gets "queue".
     *
     * @return array<string,string>
     */
    private static function promptBody(string $text, string $messageId, bool $whileWorking): array
    {
        return ['id' => $messageId, 'text' => $text, 'delivery' => $whileWorking ? 'steer' : 'queue'];
    }
    // ----------------------------------------------------------------- model

    public function modelState(array $binding): array
    {
        $ws = (string)($binding['workspaceId'] ?? '');
        // #1547: the server of the workspace knows which models the accounts can use. Without its answer the older way below works as before.
        $own = $this->accountState($binding);
        if ($own !== null) return ['current' => $own['current'], 'choices' => $own['choices'], 'canChange' => $own['choices'] !== [], 'reason' => $own['choices'] === [] ? 'Change the model in the terminal.' : ''];
        $off = static fn(?array $current, array $choices, string $reason): array => ['current' => $current, 'choices' => $choices, 'canChange' => false, 'reason' => $reason];
        try {
            $footer = Opencode2ModelState::footerModel((string)($this->screen)($ws));
        } catch (\Throwable $e) {
            $footer = null;
        }
        // #1419: the server of the workspace knows the model of the session. The footer shows only a display label ("Big Pickle OpenCode API").
        $fromSession = $this->sessionModel($binding);
        if (($footer === null || trim($footer) === '') && $fromSession === null) return $off(null, [], 'Change the model in the terminal.');
        if ($footer === null || trim($footer) === '') $footer = (string)$fromSession;
        $label = substr(WorkspaceScreenService::mask($footer), 0, 120);
        $effort = preg_match('/\s·\s*(\S+)\s*$/u', $footer, $m) === 1 ? $m[1] : null;
        $text = trim((string)preg_replace('/\s*·\s*\S+\s*$/u', '', $footer));
        $catalog = $this->catalog($binding);
        $provider = Opencode2ModelState::footerProvider($footer);
        $current = ['model' => $label, 'label' => $label, 'effort' => $effort, 'source' => 'screen'];
        $best = '';
        foreach ($catalog as $id => $entry) {
            $name = $entry['name'];
            if ($provider !== '' && !str_starts_with($id, $provider . '/')) continue;
            if ($name !== '' && str_starts_with($text, $name) && strlen($name) > strlen($best)) { $best = $name; $current['model'] = $id; }
        }
        if ($fromSession !== null) {
            $current['model'] = $fromSession;
            $current['source'] = 'server';
            $provider = explode('/', $fromSession, 2)[0];
        }
        if ($provider === '' && str_contains((string)$current['model'], '/')) $provider = explode('/', (string)$current['model'], 2)[0];
        $choices = [];
        if ($provider !== '') {
            foreach ($catalog as $id => $entry) {
                if (str_starts_with($id, $provider . '/')) {
                    // OpenCode 2 stores the chosen effort in shared state. Chat has no workspace-safe live route for it.
                    $choices[] = ['id' => $id, 'label' => $entry['name'], 'efforts' => []];
                }
            }
        }
        usort($choices, static fn(array $a, array $b): int => strcasecmp($a['label'], $b['label']));
        if ($choices === []) return $off($current, [], 'Change the model in the terminal.');
        return ['current' => $current, 'choices' => $choices, 'canChange' => true, 'reason' => ''];
    }

    /**
     * #1419: "provider/model" of the session of this workspace, read from the workspace's own server (model.providerID and model.id), or
     * null when there is no server, the session is not of this folder, or the answer has no model.
     * @param array<string,mixed> $binding
     */
    private function sessionModel(array $binding): ?string
    {
        $m = $this->sessionModelRow($binding);
        $id = (string)($m['providerID'] ?? '') . '/' . (string)($m['id'] ?? $m['modelID'] ?? '');
        return ($m['providerID'] ?? '') !== '' && preg_match(Opencode2ModelState::MODEL_RE, $id) === 1 ? $id : null;
    }

    /**
     * The model row of the session of this workspace, or null when there is no server or the session is not of this folder.
     * @param array<string,mixed> $binding @return ?array<string,mixed>
     */
    private function sessionModelRow(array $binding): ?array
    {
        $ws = (string)($binding['workspaceId'] ?? '');
        $session = (string)($binding['conversationId'] ?? '');
        $folder = rtrim((string)($binding['workspacePath'] ?? ''), '/');
        if ($folder === '' || preg_match(self::ID_RE, $session) !== 1) return null;
        try {
            $server = Opencode2ServerClient::find($ws);
            if ($server === null) return null;
            $info = Opencode2ServerClient::get($server, '/api/session/' . rawurlencode($session));
        } catch (\Throwable $e) {
            return null;
        }
        if ($info === null || $info['status'] !== 200) return null;
        $data = is_array($info['json']['data'] ?? null) ? $info['json']['data'] : (is_array($info['json']) ? $info['json'] : []);
        $dir = rtrim((string)($data['location']['directory'] ?? $data['directory'] ?? ''), '/');
        if ($dir !== $folder) return null;
        return is_array($data['model'] ?? null) ? $data['model'] : [];
    }

    /**
     * #1547: the models of the accounts and the model of this session, or null when the server gives no list.
     * @param array<string,mixed> $binding
     * @return ?array{server:array<string,mixed>,current:?array<string,string>,choices:list<array<string,mixed>>}
     */
    private function accountState(array $binding): ?array
    {
        $row = $this->sessionModelRow($binding);
        if ($row === null) return null;
        try {
            $server = Opencode2ServerClient::find((string)($binding['workspaceId'] ?? ''));
            $choices = $server === null ? null : Opencode2AccountModels::read($server, rtrim((string)($binding['workspacePath'] ?? ''), '/'));
        } catch (\Throwable $e) {
            return null;
        }
        if ($server === null || $choices === null || $choices === []) return null;
        $current = null;
        if (($row['providerID'] ?? '') !== '') {
            $id = (string)$row['providerID'] . '/' . (string)($row['id'] ?? $row['modelID'] ?? '');
            $effort = is_string($row['variant'] ?? null) && $row['variant'] !== 'default' ? $row['variant'] : '';
            $current = ['model' => $id, 'label' => substr(WorkspaceScreenService::mask($id), 0, 120), 'effort' => $effort, 'source' => 'server', 'account' => ''];
            foreach ($choices as $c) {
                if ($c['id'] === $id) { $current['label'] = $c['label']; $current['account'] = $c['account']; break; }
            }
        }
        return ['server' => $server, 'current' => $current, 'choices' => $choices];
    }

    /**
     * #1547: change the model of this conversation on the server, and read it back. It counts from the next step of the agent.
     * @param array<string,mixed> $binding
     * @param array{server:array<string,mixed>,current:?array<string,string>,choices:list<array<string,mixed>>} $own
     * @return array{result:string,message:string}
     */
    private function setSessionModel(array $binding, array $own, string $model, string $effort): array
    {
        $choice = null;
        foreach ($own['choices'] as $c) if ($c['id'] === $model) { $choice = $c; break; }
        if ($choice === null || ($effort !== '' && !in_array($effort, $choice['efforts'], true))) return ['result' => 'refused', 'message' => 'Choose a model from the list.'];
        [$provider, $id] = explode('/', $model, 2);
        $ref = ['id' => $id, 'providerID' => $provider] + ($effort !== '' ? ['variant' => $effort] : []);
        $path = '/api/session/' . rawurlencode((string)($binding['conversationId'] ?? '')) . '/model';
        try {
            $answer = Opencode2ServerClient::post($own['server'], $path, ['model' => $ref]);
            $now = $this->sessionModelRow($binding);
        } catch (\Throwable $e) {
            $answer = null; $now = null;
        }
        if ($now !== null && ($now['providerID'] ?? '') === $provider && ($now['id'] ?? $now['modelID'] ?? '') === $id && $answer !== null && $answer['status'] < 300) {
            return ['result' => 'changed', 'message' => 'The model is now ' . $choice['label'] . ' (' . $choice['account'] . '). The agent uses it from its next step.'];
        }
        return ['result' => 'refused', 'message' => 'OpenCode did not change the model. Try again, or change it in the terminal.'];
    }

    public function setModel(array $binding, string $model, string $effort): array
    {
        $own = $this->accountState($binding);
        if ($own !== null) return $this->setSessionModel($binding, $own, $model, $effort);
        if ($effort !== '') return ['result' => 'refused', 'message' => 'Change the OpenCode 2 effort in the terminal.'];
        $ws = (string)($binding['workspaceId'] ?? '');
        $name = '';
        foreach ($this->modelState($binding)['choices'] as $c) {
            if (($c['id'] ?? '') === $model) { $name = (string)$c['label']; break; }
        }
        if ($name === '' || preg_match(Opencode2ModelState::MODEL_RE, $model) !== 1) {
            return ['result' => 'refused', 'message' => 'Choose a model from the list.'];
        }
        try {
            $ready = ($this->ready)($ws);
        } catch (\Throwable $e) {
            $ready = false;
        }
        if ($ready) {
            try {
                $r = ($this->switch)($ws, $name);
            } catch (\Throwable $e) {
                $r = ['ok' => false, 'message' => 'The plugin could not change the model. Change it in the terminal.'];
            }
            if (($r['ok'] ?? false) === true) return ['result' => 'changed', 'message' => 'The model is now ' . $name . '.'];
            $why = trim((string)($r['message'] ?? ''));
            return ['result' => 'refused', 'message' => $why !== '' ? $why : 'The plugin could not change the model. Change it in the terminal.'];
        }
        // The agent is busy. A queued "/models" command is used only after the box proved that the pasted command picks the model.
        if (!Opencode2ServerClient::routeVerified('model_queue')) {
            return ['result' => 'refused', 'message' => 'The agent is not ready. Change the model when it is ready, or in the terminal.'];
        }
        try {
            $q = ($this->queueCommand)($binding, '/models ' . $name);
        } catch (\Throwable $e) {
            $q = ['status' => 'error'];
        }
        if (($q['status'] ?? '') === 'ok') return ['result' => 'queued', 'message' => 'The plugin changes the model when the agent is ready.'];
        return ['result' => 'refused', 'message' => 'The plugin could not queue the change. Try again when the agent is ready.'];
    }

    public function activity(array $binding): ?array
    {
        // The screen gate already asks the workspace server for its active sessions (Opencode2StallCapture::serverBusy).
        return null;
    }

    // --------------------------------------------------------------- helpers

    /**
     * The XDG cache folder of OpenCode 2 for this workspace. The folder of the vetted server process wins (it is the real one,
     * also for a restricted run with its own home). Without a server, a restricted run has no known home (''), and any other run
     * uses the home of the configured user, which is the user of the workspace.
     * @param ?array<string,mixed> $server
     */
    public static function cacheRootFor(?array $server, bool $restricted, string $configHome): string
    {
        $fromServer = is_array($server) ? (string)($server['cacheDir'] ?? '') : '';
        if ($fromServer !== '') return $fromServer;
        return $restricted || $configHome === '' ? '' : rtrim($configHome, '/') . '/.cache/opencode2-xdg';
    }

    /**
     * Does the session belong to the folder of this workspace? The session list is shared by every workspace, so an id alone proves nothing.
     * @param array{port:int,password:string} $server
     */
    private static function ownsSession(array $server, string $session, string $folder): bool
    {
        if ($folder === '') return false;
        $info = Opencode2ServerClient::get($server, '/api/session/' . rawurlencode($session));
        if ($info === null || $info['status'] !== 200) return false;
        $dir = (string)($info['json']['data']['location']['directory'] ?? $info['json']['data']['directory'] ?? '');
        return Opencode2FormReader::sameFolder($dir, $folder);
    }

    /** @param array<string,mixed> $binding @return array<string,array{id:string,name:string,providerName:string,efforts:list<string>,contextSize:?int}> */
    private function catalog(array $binding): array
    {
        $home = '';
        try {
            $home = (string)($this->home)((string)($binding['workspaceId'] ?? ''));
        } catch (\Throwable $e) {
            // The workspace database can still be known when the cache folder is not.
        }
        try { $database = ($this->databasePath)($binding); } catch (\Throwable $e) { $database = null; }
        $legacy = $home === '' ? '' : rtrim($home, '/') . '/opencode/models.json';
        return Opencode2ModelCatalogReader::read($database, $legacy);
    }

    /**
     * The session ids that /api/session/active lists (a list of rows or a map by id), or null for an answer that has no data.
     * @param mixed $json
     * @return ?list<string>
     */
    private static function activeIds($json): ?array
    {
        if (!is_array($json) || !is_array($json['data'] ?? null)) return null;
        $ids = [];
        foreach ($json['data'] as $k => $v) {
            $ids[] = is_array($v) ? (string)($v['id'] ?? $v['sessionID'] ?? $k) : (is_string($k) ? $k : (string)$v);
        }
        return $ids;
    }

    /** @param mixed $json */
    private static function listHasId($json, string $id): bool
    {
        if (!is_array($json) || !is_array($json['data'] ?? null)) return false;
        foreach ($json['data'] as $row) {
            if (is_array($row) && (string)($row['id'] ?? '') === $id) return true;
        }
        return false;
    }

    /** @return array{result:string,message:string} */
    private static function answer(string $result): array
    {
        $words = [
            'stopped' => 'Stopped. The agent is ready for a new message.',
            'sent' => 'Stop was sent. The agent is finishing the current step.',
            'not_running' => 'The agent had already finished. Nothing was stopped.',
            'unavailable' => 'The plugin could not reach the agent to stop it. Open the terminal and press Esc.',
        ];
        return ['result' => $result, 'message' => $words[$result] ?? $words['unavailable']];
    }
}
