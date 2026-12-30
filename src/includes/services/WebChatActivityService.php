<?php
declare(strict_types=1);

namespace AICliAgents\Services;

use Closure;

/** Reads one plain activity state for a chat workspace. */
final class WebChatActivityService
{
    private WorkspaceBindingService $bindings;
    /** @var Closure():array<string,mixed> */
    private Closure $actorLookup;
    /** @var Closure(string,string):array<string,mixed> */
    private Closure $readinessLookup;
    /** @var Closure(string,?int,?string):?array<string,mixed> */
    private Closure $limitLookup;
    /** @var Closure(array<string,mixed>):string the "provider/model" of the workspace, or "" when it is not known */
    private Closure $modelLookup;
    /** @var Closure(string,string):?bool true when the screen shows a running turn ("esc to interrupt", a retry), false when it does not, null when it cannot be read */
    private Closure $runningLookup;
    /** @var Closure(array<string,mixed>):?array<string,mixed> */
    private Closure $channelLookup;
    /** @var Closure():int */
    private Closure $clock;
    /** @var Closure(string,string,string,string):?bool true when a question form of this conversation is open (or one that cannot be placed), false when none is, null when it cannot be read */
    private Closure $questionLookup;
    /** @var Closure(array<string,mixed>):?array<string,mixed> the newest OpenCode 2 turn rows, or null when its database cannot be read */
    private Closure $opencode2RecordLookup;
    /** @var Closure(array<string,mixed>):list<array<string,mixed>> #1556: what runs in the background now */
    private Closure $workLookup;

    /** The newest channel event may be at most this old (seconds); an older one falls back to the screen (W2-2). */
    private const CHANNEL_STALE_SECONDS = 600;
    /** An idle screen ends a Working or Waiting channel state when the newest event is older than this (seconds). */
    private const CHANNEL_IDLE_GRACE_SECONDS = 5;
    /** An open turn (the channel says so) is believed this long (seconds) although the screen reads idle (#1416). */
    private const CHANNEL_OPEN_TURN_SECONDS = 1800;

    /** Callbacks keep tests on fixture state and away from live workspaces. */
    public function __construct(
        ?WorkspaceBindingService $bindings = null,
        ?callable $actorLookup = null,
        ?callable $readinessLookup = null,
        ?callable $limitLookup = null,
        ?callable $channelLookup = null,
        ?callable $clock = null,
        ?callable $modelLookup = null,
        ?callable $runningLookup = null,
        ?callable $questionLookup = null,
        ?callable $opencode2RecordLookup = null,
        ?callable $workLookup = null
    ) {
        $this->workLookup = $workLookup !== null ? Closure::fromCallable($workLookup) : static fn(array $binding): array => ChatRunningWork::forBinding($binding);
        // Only OpenCode 2 has question forms that the plugin can read. Every other agent gives null: no answer, nothing changes.
        $this->questionLookup = $questionLookup !== null
            ? Closure::fromCallable($questionLookup)
            : static function (string $agent, string $workspace, string $conversation = '', string $folder = ''): ?bool {
                if ($agent !== 'opencode2') return null;
                $scope = Opencode2StallCapture::questionScope($workspace, $conversation, $folder);
                return $scope === null ? null : $scope !== 'none';
            };
        $this->runningLookup = $runningLookup !== null
            ? Closure::fromCallable($runningLookup)
            : static function (string $agent, string $workspace): ?bool {
                // #1591: the server of OpenCode 2 knows whether a turn runs. The screen is the second choice.
                $busy = $agent === 'opencode2' ? Opencode2StallCapture::serverBusy($workspace) : null;
                return $busy ?? self::screenShowsATurn($agent, $workspace);
            };
        $this->modelLookup = $modelLookup !== null
            ? Closure::fromCallable($modelLookup)
            : static fn(array $binding): string => self::workspaceModel($binding);
        // W2-2: the agent's own channel says what the agent does now, from its events. Null means "no event source".
        $this->channelLookup = $channelLookup !== null
            ? Closure::fromCallable($channelLookup)
            : static fn(array $binding): ?array => ChatChannels::forWorkspace((string)($binding['workspaceId'] ?? ''), (string)($binding['agent'] ?? ''))->activity($binding);
        $this->clock = $clock !== null ? Closure::fromCallable($clock) : static fn(): int => time();
        $this->bindings = $bindings ?? new WorkspaceBindingService();
        $this->actorLookup = $actorLookup !== null
            ? Closure::fromCallable($actorLookup)
            : static fn(): array => EventActor::current();
        $this->readinessLookup = $readinessLookup !== null
            ? Closure::fromCallable($readinessLookup)
            : static fn(string $agent, string $workspace): array => TmuxService::paneAcceptsInput($agent, $workspace);
        $this->limitLookup = $limitLookup !== null
            ? Closure::fromCallable($limitLookup)
            : static fn(string $agent, ?int $now = null, ?string $model = null): ?array => QuotaDetectionService::activeLimit($agent, $now, null, null, null, $model);
        $this->opencode2RecordLookup = $opencode2RecordLookup !== null
            ? Closure::fromCallable($opencode2RecordLookup)
            : static fn(array $binding): ?array => self::readOpencode2ActivityRecord($binding);
    }

    /**
     * Return the current activity state for one checked workspace.
     *
     * @return array<string,mixed>
     */
    public function read(
        string $routeWorkspaceId,
        string $requestedWorkspaceId,
        ?string $expectedConversationId = null,
        ?int $expectedBindingRevision = null,
        ?int $expectedRuntimeEpoch = null
    ): array {
        if (!$this->isPerson()) {
            return self::error('Only a person can check workspace activity.');
        }

        $binding = $this->bindings->read(
            $routeWorkspaceId,
            $requestedWorkspaceId,
            $expectedConversationId,
            $expectedBindingRevision,
            $expectedRuntimeEpoch,
            true
        );
        if (($binding['status'] ?? '') !== 'ok') {
            return self::error((string)($binding['reason'] ?? 'This workspace is not available.'));
        }

        $agent = (string)($binding['agent'] ?? '');
        $workspaceId = (string)($binding['workspaceId'] ?? $routeWorkspaceId);
        $runtimeEpoch = $binding['runtimeEpoch'] ?? null;

        $activityDetails = [];
        $state = $this->resolveState($agent, $workspaceId, $runtimeEpoch, [
            'workspaceId' => $workspaceId,
            'agent' => $agent,
            'workspacePath' => (string)($binding['workspacePath'] ?? ''),
            'conversationId' => (string)($binding['conversationId'] ?? ''),
            'bindingRevision' => (int)($binding['bindingRevision'] ?? 0),
            'runtimeEpoch' => is_int($runtimeEpoch) ? $runtimeEpoch : 0,
        ], $activityDetails);
        $workingAgeMs = null;
        $workingLabel = null;
        $backgroundCommands = 0;
        if ($state['state'] === 'working') {
            $startedAtMs = $activityDetails['startedAtMs'] ?? null;
            if (!is_int($startedAtMs) && $agent === 'claude-code' && is_int($activityDetails['since'] ?? null)) {
                $startedAtMs = $activityDetails['since'] * 1000;
            }
            if ($agent === 'opencode2') {
                $record = $this->opencode2RecordSafe([
                    'workspaceId' => $workspaceId,
                    'agent' => $agent,
                    'workspacePath' => (string)($binding['workspacePath'] ?? ''),
                    'conversationId' => (string)($binding['conversationId'] ?? ''),
                    'runtimeEpoch' => is_int($runtimeEpoch) ? $runtimeEpoch : 0,
                ]);
                $candidate = $record['startedAtMs'] ?? null;
                if (is_int($candidate)) $startedAtMs = $candidate;
                $backgroundCommands = is_int($record['backgroundCommands'] ?? null) ? max(0, (int)$record['backgroundCommands']) : 0;
                $nowMs = (int)($this->clock)() * 1000;
                if (self::isCurrentOpenCompaction($record, $runtimeEpoch, $nowMs)) {
                    $workingLabel = 'Making the conversation shorter';
                }
            } else {
                $nowMs = (int)($this->clock)() * 1000;
            }
            $runtimeStartMs = is_int($runtimeEpoch) && $runtimeEpoch > 0 ? $runtimeEpoch * 1000 : null;
            if (is_int($startedAtMs) && $startedAtMs > 0 && ($runtimeStartMs === null || $startedAtMs >= $runtimeStartMs)) {
                $workingAgeMs = max(0, $nowMs - $startedAtMs);
            }
        }
        return [
            'status' => 'ok',
            'workspaceId' => $workspaceId,
            'state' => $state['state'],
            'label' => $state['label'],
            'resetAt' => $state['resetAt'],
            // WEB_CHAT_QUESTIONS.md: what a waiting agent waits for. Empty when the state is not waiting.
            'waitingFor' => $state['waitingFor'],
            'workingAgeMs' => $workingAgeMs,
            'workingLabel' => $workingLabel,
            'backgroundCommands' => $state['state'] === 'working' ? $backgroundCommands : 0,
            // WEB_CHAT_MOVE_TO_BACKGROUND.md (#1592): a command runs now that can go on in the background.
            'canMove' => $state['state'] === 'working' && ForegroundWork::canMove((string)($binding['agent'] ?? ''), $workspaceId),
            // WEB_CHAT_BACKGROUND_EVENTS.md R5: the line above the message field, also while the agent is ready.
            'work' => ($this->workLookup)($binding),
            // WEB_CHAT_SIDE_QUESTION.md (#1569): the side questions of this conversation, with their answers.
            'side' => SideQuestion::rows($workspaceId, (string)($binding['conversationId'] ?? '')),
        ];
    }

    /**
     * Decide the one activity state the page should show.
     *
     * @return array{state:string,label:string,resetAt:?int,waitingFor:string}
     */
    private function resolveState(string $agent, string $workspaceId, $runtimeEpoch, array $binding = [], ?array &$activityDetails = null): array
    {
        $activityDetails = [];
        if ($agent === '' || !is_int($runtimeEpoch) || $runtimeEpoch < 1) {
            return self::state('stopped', 'Stopped', null);
        }

        // #1419: the limit is looked up for the model of this workspace (a workspace on a free model is not held by the limit of the paid plan),
        // and the agent kind alone decides only when no model is known. A turn that the agent itself reports as running now (a live status such as the Codex app-server, not an inference from Claude events) means it is not blocked.
        $channel = $this->channelStateSafe($binding);
        if ($channel !== null) {
            if (is_int($channel['since'] ?? null)) $activityDetails['since'] = $channel['since'];
            if (is_int($channel['startedAtMs'] ?? null)) $activityDetails['startedAtMs'] = $channel['startedAtMs'];
        }
        $limit = $this->limitLookupSafe($agent, $binding);
        if (is_array($limit) && !($channel !== null && $channel['state'] === 'working' && $channel['live'])) {
            $resetAt = self::limitResetAt($limit);
            return self::state('usage_limit', self::usageLimitLabel($resetAt), $resetAt);
        }

        $ready = $this->readinessLookupSafe($agent, $workspaceId);
        $isReady = is_array($ready) && ($ready['ready'] ?? false) === true;
        $reason = is_array($ready) ? (string)($ready['reason'] ?? '') : '';

        // A question that waits for the person comes before the rest, and a stopped workspace has none. The order is: stopped, usage
        // limit, the Claude Code question event, an open OpenCode 2 form, then the reason on the screen.
        if (!self::isStoppedReason($reason)) {
            // The event counts only while the screen is not idle: an interrupted question leaves an idle screen.
            if ($channel !== null && $channel['question'] && !$isReady) {
                return self::state('waiting', 'Waiting for you', null, 'question');
            }
            if ($this->questionSafe($agent, $workspaceId, (string)($binding['conversationId'] ?? ''), (string)($binding['workspacePath'] ?? '')) === true) {
                return self::state('waiting', 'Waiting for you', null, 'question');
            }
        }

        // The agent's own events come first (W2-2). The screen still has two say-so rules: a stopped agent is Stopped, and a
        // question on the screen always beats Ready (and Working: the person has to answer it).
        if ($channel !== null && !self::isStoppedReason($reason)) {
            // Claude Code sends no Stop event after an Escape, an API error or a crash. An idle screen, with no event for more than a few
            // seconds, means the turn is over, so Working (or the idle reminder, read as Waiting) must not stay on.
            // The screen is read only when it can change the answer.
            $turn = ($channel['state'] === 'working' && $isReady && $channel['age'] > self::CHANNEL_IDLE_GRACE_SECONDS) ? $this->runningSafe($agent, $workspaceId) : null;
            if (self::channelIsIdle($channel['state'], $isReady, $channel['age'], $turn)) {
                return self::state('ready', 'Ready', null);
            }
            if (($channel['state'] === 'ready' || $channel['state'] === 'working') && self::isWaitingReason($reason)) {
                return self::state('waiting', 'Waiting for you', null, self::waitingFor($reason));
            }
            return self::state($channel['state'], $channel['label'], null, $channel['state'] === 'waiting' ? self::waitingFor($reason) : '');
        }

        if ($isReady) {
            return self::state('ready', 'Ready', null);
        }

        if (self::isStoppedReason($reason)) {
            return self::state('stopped', 'Stopped', null);
        }

        if (self::isWaitingReason($reason)) {
            return self::state('waiting', 'Waiting for you', null, self::waitingFor($reason));
        }

        // Text that waits in the terminal box is not work: a failed turn puts the message back there, and a person can leave half a sentence.
        if (in_array($reason, ['box-typing', 'typed-input'], true) && $this->runningSafe($agent, $workspaceId) === false) {
            return self::state('ready', 'Ready', null);
        }

        // #1550: a message is stuck in the queue of the agent and no turn runs, for example after a turn that ended with an account error.
        if ($reason === 'agent-queue' && $this->runningSafe($agent, $workspaceId) === false) {
            return self::state('waiting', 'Waiting for you', null, 'stuck_message');
        }

        return self::state('working', 'Working', null);
    }

    /**
     * The state that the channel reports, or null when it has none, it is too old, it is not one of the three, or it fails.
     * @param array<string,mixed> $binding
     * @return ?array{state:string,label:string,age:int,open:bool,live:bool,question:bool,since:?int,startedAtMs:?int}
     */
    private function channelStateSafe(array $binding): ?array
    {
        if ($binding === []) return null;
        try {
            $r = ($this->channelLookup)($binding);
        } catch (\Throwable) {
            return null;
        }
        if (!is_array($r)) return null;
        $labels = ['working' => 'Working', 'ready' => 'Ready', 'waiting' => 'Waiting for you'];
        $state = (string)($r['state'] ?? '');
        if (!isset($labels[$state])) return null;
        // The age is the time of the newest event when the channel says it, else the time that the state began.
        $at = $r['last'] ?? ($r['since'] ?? null);
        $age = is_int($at) ? ($this->clock)() - $at : null;
        $open = ($r['open'] ?? false) === true && $state === 'working';
        $live = ($r['live'] ?? false) === true && $state === 'working';
        if ($age === null || $age > ($open ? self::CHANNEL_OPEN_TURN_SECONDS : self::CHANNEL_STALE_SECONDS)) return null;
        $question = ($r['question'] ?? false) === true && $state !== 'ready';
        $since = is_int($r['since'] ?? null) && $r['since'] > 0 ? $r['since'] : null;
        $startedAtMs = is_int($r['startedAtMs'] ?? null) && $r['startedAtMs'] > 0 ? $r['startedAtMs'] : null;
        return ['state' => $state, 'label' => $labels[$state], 'age' => $age, 'open' => $open, 'live' => $live,
            'question' => $question, 'since' => $since, 'startedAtMs' => $startedAtMs];
    }

    /** @param array<string,mixed> $binding @return ?array<string,mixed> */
    private function opencode2RecordSafe(array $binding): ?array
    {
        try {
            $record = ($this->opencode2RecordLookup)($binding);
            return is_array($record) ? $record : null;
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * When the running turn of an OpenCode 2 session began, in milliseconds. OpenCode 2 writes an `idle` row at the end of each turn, so
     * the turn began with the first row after the last one: a message of the person, or a finished background command that woke the agent.
     * A message that the person sends while the agent works does not start the time again. A session with no `idle` row gives its newest
     * message of the person.
     */
    public static function opencode2TurnStart(\SQLite3 $db, string $sessionId): ?int
    {
        $first = @$db->prepare("SELECT time_created FROM session_message WHERE session_id = :id AND type IN ('user', 'synthetic', 'assistant')"
            . " AND seq > (SELECT MAX(seq) FROM session_message WHERE session_id = :id AND type = 'idle') ORDER BY seq LIMIT 1");
        $newest = @$db->prepare("SELECT time_created FROM session_message WHERE session_id = :id AND type = 'user'"
            . " AND NOT EXISTS (SELECT 1 FROM session_message WHERE session_id = :id AND type = 'idle') ORDER BY seq DESC LIMIT 1");
        foreach ([$first, $newest] as $query) {
            if ($query === false) return null;
            $query->bindValue(':id', $sessionId, SQLITE3_TEXT);
            $rows = @$query->execute();
            $row = $rows === false ? false : $rows->fetchArray(SQLITE3_NUM);
            if (is_array($row) && is_int($row[0] ?? null)) return $row[0];
        }
        return null;
    }

    /** Read only the newest OpenCode 2 row and the start of the running turn for this bound session. */
    private static function readOpencode2ActivityRecord(array $binding): ?array
    {
        if (!class_exists('SQLite3')) return null;
        $path = WebChatService::opencode2DatabasePath($binding);
        if ($path === null || (string)($binding['conversationId'] ?? '') === '') return null;
        try {
            $db = new \SQLite3($path, SQLITE3_OPEN_READONLY);
        } catch (\Throwable) {
            return null;
        }
        try {
            $db->busyTimeout(500);
            if (!WebChatService::opencode2SessionMatches($db, $binding)) return null;
            $latest = @$db->prepare("SELECT type, time_created, CASE WHEN json_valid(data) THEN json_extract(data, '$.status') END AS status FROM session_message WHERE session_id = :id ORDER BY seq DESC LIMIT 1");
            if ($latest === false) return null;
            $sessionId = (string)$binding['conversationId'];
            $latest->bindValue(':id', $sessionId, SQLITE3_TEXT);
            $latestRows = @$latest->execute();
            $latestRow = $latestRows === false ? false : $latestRows->fetchArray(SQLITE3_ASSOC);
            if (!is_array($latestRow)) return null;
            $background = @$db->prepare("WITH runtime_start AS (
                SELECT COALESCE(MAX(seq),0) AS seq FROM session_message WHERE session_id=:id AND type='synthetic' AND json_extract(data,'$.metadata.notice')='restart'
            ), recent_messages AS (
                SELECT id,seq FROM session_message WHERE session_id=:id ORDER BY seq DESC LIMIT 2000
            ), started AS (
                SELECT DISTINCT json_extract(p.data,'$.state.metadata.shellID') AS shell_id
                FROM recent_messages m JOIN session_part p ON p.session_id=:id AND p.message_id=m.id
                WHERE p.type='tool' AND json_extract(p.data,'$.state.metadata.status')='running'
                    AND typeof(json_extract(p.data,'$.state.metadata.shellID'))='text'
                    AND m.seq > (SELECT seq FROM runtime_start)
            ), recent_shell_results AS (
                SELECT data FROM session_message WHERE session_id=:id AND type='synthetic' AND seq > (SELECT seq FROM runtime_start) ORDER BY seq DESC LIMIT 2000
            ), finished AS (
                SELECT DISTINCT json_extract(data,'$.metadata.shellID') AS shell_id FROM recent_shell_results
                WHERE json_extract(data,'$.metadata.source')='shell' AND typeof(json_extract(data,'$.metadata.shellID'))='text'
            )
            SELECT COUNT(*) FROM started s LEFT JOIN finished f ON f.shell_id=s.shell_id WHERE f.shell_id IS NULL");
            if ($background === false) return null;
            $background->bindValue(':id', $sessionId, SQLITE3_TEXT);
            $backgroundRows = @$background->execute();
            $backgroundRow = $backgroundRows === false ? false : $backgroundRows->fetchArray(SQLITE3_NUM);
            return [
                'startedAtMs' => self::opencode2TurnStart($db, $sessionId),
                'backgroundCommands' => is_array($backgroundRow) ? max(0, (int)($backgroundRow[0] ?? 0)) : 0,
                'latestType' => is_string($latestRow['type'] ?? null) ? $latestRow['type'] : '',
                'latestStatus' => is_string($latestRow['status'] ?? null) ? $latestRow['status'] : null,
                'latestCreatedAtMs' => is_int($latestRow['time_created'] ?? null) ? $latestRow['time_created'] : null,
            ];
        } catch (\Throwable) {
            return null;
        } finally {
            $db->close();
        }
    }

    /** @param ?array<string,mixed> $record */
    private static function isCurrentOpenCompaction(?array $record, $runtimeEpoch, int $nowMs): bool
    {
        if (!is_array($record) || !is_int($runtimeEpoch) || $runtimeEpoch < 1
            || ($record['latestType'] ?? '') !== 'compaction'
            || !is_string($record['latestStatus'] ?? null)
            || !in_array($record['latestStatus'], ['', 'pending', 'running'], true)) return false;
        $createdAtMs = $record['latestCreatedAtMs'] ?? null;
        if (!is_int($createdAtMs)) return false;
        $runtimeStartMs = $runtimeEpoch * 1000;
        return $createdAtMs >= $runtimeStartMs
            && $createdAtMs <= $nowMs + 30_000
            && $nowMs - $createdAtMs <= self::CHANNEL_OPEN_TURN_SECONDS * 1000;
    }

    private function questionSafe(string $agent, string $workspaceId, string $conversation = '', string $folder = ''): ?bool
    {
        try {
            $r = ($this->questionLookup)($agent, $workspaceId, $conversation, $folder);
            return is_bool($r) ? $r : null;
        } catch (\Throwable) {
            return null;
        }
    }

    private function runningSafe(string $agent, string $workspaceId): ?bool
    {
        try {
            $r = ($this->runningLookup)($agent, $workspaceId);
            return is_bool($r) ? $r : null;
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * The idle rule of the page and of the queue (AgentWorkCheck). Claude Code sends no Stop event after an Escape, an API error or a crash.
     * A channel state that is not Ready, with a screen that says ready, no event for more than CHANNEL_IDLE_GRACE_SECONDS (an unknown age counts as
     * old) and no running turn on the screen, means the turn is over.
     * @param ?bool $screenTurn a running turn on the screen: true, false, or null when not looked at or not known
     */
    public static function channelIsIdle(string $channelState, bool $screenReady, ?int $age, ?bool $screenTurn): bool
    {
        if ($channelState === 'ready' || !$screenReady) return false;
        if ($age !== null && $age <= self::CHANNEL_IDLE_GRACE_SECONDS) return false;
        return !($channelState === 'working' && $screenTurn === true);
    }

    /** True when the last rows of the screen show a running turn, false when they do not, null when the screen cannot be read. */
    public static function screenShowsATurn(string $agent, string $workspaceId): ?bool
    {
        $raw = TmuxService::capturePaneTail($agent, $workspaceId, 40);
        if (!is_string($raw) || $raw === '') return null;
        $screen = TmuxService::plainPaneText($raw, $agent);
        if ($screen === '') return null;
        return (TransientErrorService::analyse($agent, $screen)['busy'] ?? false) === true;
    }

    /** @return ?array<string,mixed> */
    private function limitLookupSafe(string $agent, array $binding = []): ?array
    {
        // The cheap lookup by agent kind first. The model is read (the screen and the catalog) only when a limit exists.
        try {
            $limit = ($this->limitLookup)($agent, time(), null);
            if (!is_array($limit)) return null;
            if ($binding === []) return $limit;
            try {
                $model = trim((string)($this->modelLookup)($binding));
            } catch (\Throwable) {
                $model = '';
            }
            if ($model === '') return $limit;
            $forModel = ($this->limitLookup)($agent, time(), $model);
            return is_array($forModel) ? $forModel : null;
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * The "provider/model" of the workspace for the usage limit, or "" when it is not known. Only OpenCode-style agents have a limit
     * for each provider and model. The chat channel reads the model from the screen and the model catalog.
     * @param array<string,mixed> $binding
     */
    private static function workspaceModel(array $binding): string
    {
        $agent = (string)($binding['agent'] ?? '');
        if (!in_array($agent, array_merge(QuotaDetectionService::OPENCODE_AGENTS, QuotaDetectionService::OPENCODE_GO_AGENTS), true)) return '';
        try {
            $state = ChatChannels::forWorkspace((string)($binding['workspaceId'] ?? ''), $agent)->modelState($binding);
        } catch (\Throwable) {
            return '';
        }
        $model = is_array($state['current'] ?? null) ? (string)($state['current']['model'] ?? '') : '';
        return preg_match('~^[A-Za-z0-9._-]+/\S+$~D', $model) === 1 ? $model : '';
    }

    /** @return ?array<string,mixed> */
    private function readinessLookupSafe(string $agent, string $workspaceId): ?array
    {
        try {
            $ready = ($this->readinessLookup)($agent, $workspaceId);
            return is_array($ready) ? $ready : null;
        } catch (\Throwable) {
            return null;
        }
    }

    private static function limitResetAt(array $limit): ?int
    {
        $resetAt = $limit['reset_at'] ?? ($limit['at'] ?? null);
        if (is_int($resetAt) && $resetAt > 0) return $resetAt;
        if (is_string($resetAt) && preg_match('/^[0-9]{1,12}$/D', $resetAt) === 1) {
            $value = (int)$resetAt;
            return $value > 0 ? $value : null;
        }
        return null;
    }

    private static function usageLimitLabel(?int $resetAt): string
    {
        if (!is_int($resetAt) || $resetAt <= 0) {
            return 'Usage limit reached';
        }
        return 'Usage limit (resets ' . (new \DateTimeImmutable('@' . $resetAt))->setTimezone(new \DateTimeZone(TimezoneService::effective()))->format('H:i T') . ')';
    }

    private static function isStoppedReason(string $reason): bool
    {
        return in_array($reason, ['no-session', 'no-live-agent', 'agent-exited'], true);
    }

    /**
     * These reasons mean the agent is asking the person to answer or choose.
     */
    private static function isWaitingReason(string $reason): bool
    {
        if ($reason === '') return false;
        $waiting = [
            'selector-cursor',
            'task-list-selection',
            'option-selector',
            'menu-nav-hint',
            'opencode-question',
            'opencode-permission',
            'yes-no',
            'do-you-want',
            'proceed',
            'pager',
            'modal-overlay',
            'auth-pending',
        ];
        if (in_array($reason, $waiting, true)) return true;
        return strpos($reason, 'question') !== false
            || strpos($reason, 'permission') !== false;
    }

    /**
     * What a waiting agent waits for: `question`, `permission`, `sign_in` or `unknown`. The two reasons that can be text that the
     * person typed (a cursor in a list, a task list) say `unknown`, so the page does not claim a question.
     */
    private static function waitingFor(string $reason): string
    {
        if ($reason === '') return 'unknown';
        if (in_array($reason, ['opencode-question', 'option-selector', 'menu-nav-hint', 'yes-no'], true)) return 'question';
        if ($reason === 'auth-pending') return 'sign_in';
        if (in_array($reason, ['opencode-permission', 'do-you-want', 'proceed'], true) || strpos($reason, 'permission') !== false) return 'permission';
        if (strpos($reason, 'question') !== false) return 'question';
        return 'unknown';
    }

    /** @return array{state:string,label:string,resetAt:?int,waitingFor:string} */
    private static function state(string $state, string $label, ?int $resetAt, string $waitingFor = ''): array
    {
        return ['state' => $state, 'label' => $label, 'resetAt' => $resetAt, 'waitingFor' => $state === 'waiting' ? $waitingFor : ''];
    }

    private function isPerson(): bool
    {
        try {
            $actor = ($this->actorLookup)();
        } catch (\Throwable) {
            return false;
        }
        return is_array($actor) && ($actor['type'] ?? '') === 'human';
    }

    /** @return array{status:string,message:string} */
    private static function error(string $message): array
    {
        return ['status' => 'error', 'message' => $message];
    }
}
