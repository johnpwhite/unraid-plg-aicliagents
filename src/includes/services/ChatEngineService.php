<?php
declare(strict_types=1);

/**
 * <module_context>
 *     <name>ChatEngineService</name>
 *     <description>The chat engine of one workspace: Terminal or chat mode (ACP) (docs/specs/WEB_CHAT_VIEW.md, "Chat engine: Terminal or ACP",
 *     package W2-8). It answers what an agent can do (capability), keeps the private engine file that the launch reads, reads the state for the
 *     dialog, and switches a workspace from one engine to the other on the same conversation. A switch holds the queue, writes the engine file,
 *     restarts the workspace through the normal restart path, waits for the bridge to load the conversation, and rolls back to Terminal when it
 *     cannot.</description>
 *     <dependencies>AgentRegistry (the acp entry and its checked record), CodexRemoteProcess (workspaceHash), WorkspaceBindingService, GuardPolicy,
 *     PersonPromptQueueService, ConfigService (setWorkspaceChatEngine), TerminalHandler (restartForEngineSwitch), AcpBridgeProcess (bridge record),
 *     ActivityService, WebChatActivityService.</dependencies>
 *     <constraints>Person only: an agent actor is refused in both directions. A switch never loosens a protection and never sends session/new.
 *     The engine file is mode 0600 in a 0700 folder and a link is refused. Tests inject every dependency, so no live workspace is touched.</constraints>
 * </module_context>
 */

namespace AICliAgents\Services;

use Closure;

final class ChatEngineService
{
    /** Tests point the state folder at a scratch folder. */
    public static ?string $baseForTests = null;

    public const UNCHECKED = 'The plugin has not checked chat mode for this agent version yet.';
    public const NO_ACP = 'This agent has no chat mode (ACP).';
    public const NO_LOAD = 'This agent cannot open a saved conversation in chat mode.';
    public const BUSY = 'The agent is working. Stop it or wait until it is ready, then switch.';
    public const WAITING = 'Answer the question first.';
    public const NO_CONVERSATION = 'Send one message in the terminal first, so there is a conversation to open.';
    public const PERMISSIONS_OFF = 'Chat mode needs Allow permission answers from chat, because there is no terminal to answer questions in. A person can turn it on in Rights and protections.';
    public const ROLLED_BACK = 'The agent could not open this conversation in chat mode. The terminal agent is back with the same conversation.';
    public const ONLY_PERSON = 'Only a person can change the chat engine.';
    public const ROOT_ONLY = 'Chat mode works only for workspaces that run as root without restricted runs, for now.';
    public const STRAY = 'The chat agent could not be stopped, so the terminal was not started. Stop the workspace, then start it again.';
    public const STARTED = 'The switch has started. It takes up to a minute. The Activity tray shows each step.';
    public const BINDING_CHANGED = 'The conversation changed. Refresh the chat.';
    /** The service waits longer than the bridge needs (AcpBridgeRunner::START_BUDGET_SECONDS), so the bridge always answers first. */
    public const LOAD_WAIT_SECONDS = 150;
    /** A switch that shows "running" for longer than this is taken as dead (its worker is gone). */
    private const SWITCH_STALE_SECONDS = 400;
    /** A worker has this long to record itself in switch.json after it starts. */
    private const WORKER_START_SECONDS = 30;

    /** @var array<string,Closure> */
    private array $seam = [];

    /**
     * @param array<string,callable> $seams actor, workspace, bindings (an object), settings, activity, capability, hold, restart, awaitLoad,
     *        saveEngine, currentChoice, serverDefault, record, card, lock. A missing seam uses the live service.
     */
    public function __construct(array $seams = [])
    {
        foreach ($seams as $name => $callable) {
            if ($name === 'bindings') continue;
            if (is_callable($callable)) $this->seam[$name] = Closure::fromCallable($callable);
        }
        $this->bindings = ($seams['bindings'] ?? null) instanceof WorkspaceBindingService ? $seams['bindings'] : new WorkspaceBindingService();
    }

    private WorkspaceBindingService $bindings;
    private string $cardId = '';

    // ---- paths and the engine file ----

    public static function baseDir(): string
    {
        return self::$baseForTests !== null ? rtrim(self::$baseForTests, '/') : SecretPaths::stateRoot() . '/acp';
    }

    public static function workspaceDir(string $workspaceId): string
    {
        return self::baseDir() . '/' . CodexRemoteProcess::workspaceHash($workspaceId);
    }

    /** The private folder of one workspace. Null when a folder is a link or cannot be made. */
    public static function ensureWorkspaceDir(string $workspaceId): ?string
    {
        $dir = self::workspaceDir($workspaceId);
        foreach ([self::baseDir(), $dir] as $path) {
            if (is_link($path)) return null;
            if (!is_dir($path) && !@mkdir($path, 0700, true) && !is_dir($path)) return null;
            if (self::isLinkNow($path)) return null;
            @chmod($path, 0700);
        }
        return $dir;
    }

    /**
     * Is the path a symbolic link now? The re-check after a mkdir must see the disk, not the stat cache or an earlier answer.
     * @phpstan-impure
     */
    private static function isLinkNow(string $path): bool
    {
        clearstatcache(true, $path);
        return is_link($path);
    }

    /** Write a private file with a temporary file and a rename. A link at the target is refused. */
    public static function writePrivate(string $path, string $content): bool
    {
        if (is_link($path)) return false;
        $dir = dirname($path);
        if (is_link($dir) || !is_dir($dir)) return false;
        $tmp = $path . '.tmp' . bin2hex(random_bytes(4));
        $handle = @fopen($tmp, 'xb');
        if ($handle === false) return false;
        @chmod($tmp, 0600);
        $ok = @fwrite($handle, $content) === strlen($content);
        @fclose($handle);
        if (!$ok || !@rename($tmp, $path)) {
            @unlink($tmp);
            return false;
        }
        return true;
    }

    /** A regular file that is not a link, inside a folder that is not a link. */
    public static function safeFile(string $path): bool
    {
        return !is_link($path) && !is_link(dirname($path)) && is_file($path);
    }

    public static function engineFile(string $workspaceId): string
    {
        return self::workspaceDir($workspaceId) . '/engine';
    }

    /** @return array{engine:string,conversationId:string,time:int}|null */
    public static function readEngine(string $workspaceId): ?array
    {
        $file = self::engineFile($workspaceId);
        if (!self::safeFile($file)) return null;
        $raw = @file_get_contents($file, false, null, 0, 4096);
        $data = is_string($raw) ? json_decode($raw, true) : null;
        if (!is_array($data) || !in_array($data['engine'] ?? null, ['terminal', 'acp'], true)) return null;
        return ['engine' => (string)$data['engine'], 'conversationId' => (string)($data['conversationId'] ?? ''), 'time' => (int)($data['time'] ?? 0)];
    }

    public static function writeEngine(string $workspaceId, string $engine, string $conversationId): bool
    {
        if (!in_array($engine, ['terminal', 'acp'], true)) return false;
        if (self::ensureWorkspaceDir($workspaceId) === null) return false;
        $json = json_encode(['engine' => $engine, 'conversationId' => $conversationId, 'time' => time()], JSON_UNESCAPED_SLASHES);
        return is_string($json) && self::writePrivate(self::engineFile($workspaceId), $json);
    }

    /** True when the workspace runs its ACP agent (the engine file says so). The page reads the journal then. */
    public static function isAcp(string $workspaceId): bool
    {
        if ($workspaceId === '') return false;
        return (self::readEngine($workspaceId)['engine'] ?? 'terminal') === 'acp';
    }

    // ---- capability ----

    /**
     * What one agent offers. Enabled only when the registry's checked record names the installed version and holds four passes.
     *
     * @param array<string,mixed>|null $agents the registry (tests pass their own)
     * @return array{enabled:bool,reason:string}
     */
    public static function capability(string $agentId, ?string $installedVersion = null, ?array $agents = null): array
    {
        $agents = $agents ?? AgentRegistry::getDefaultAgents();
        $acp = is_array($agents[$agentId] ?? null) ? ($agents[$agentId]['acp'] ?? null) : null;
        $no = static fn(string $reason): array => ['enabled' => false, 'reason' => $reason];
        if (is_array($acp) && is_string($acp['unsupported'] ?? null) && $acp['unsupported'] !== '') return $no($acp['unsupported']);
        if (!is_array($acp) || !is_string($acp['command'] ?? null) || $acp['command'] === '') return $no(self::UNCHECKED);
        $checked = is_array($acp['checked'] ?? null) ? $acp['checked'] : [];
        $version = (string)($checked['version'] ?? '');
        if ($checked === [] || $version === '') return $no(self::UNCHECKED);
        $installed = $installedVersion ?? AgentRegistry::getInstalledVersion($agentId);
        if ($installed !== $version) return $no(self::UNCHECKED);
        if (($checked['initialize'] ?? false) !== true) return $no(self::NO_ACP);
        foreach (['load_session', 'round_trip', 'same_store'] as $key) {
            if (($checked[$key] ?? false) !== true) return $no(self::NO_LOAD);
        }
        return ['enabled' => true, 'reason' => ''];
    }

    // ---- state ----

    /** @return array<string,mixed> */
    public function state(string $routeWorkspaceId, string $workspaceId): array
    {
        if (!$this->isPerson()) return self::error(self::ONLY_PERSON);
        $record = ($this->call('workspace', $workspaceId));
        if (!is_array($record) || (string)($record['id'] ?? '') !== $workspaceId) return self::error('This workspace is not available.');
        $binding = $this->bindings->read($routeWorkspaceId, $workspaceId);
        if (($binding['status'] ?? '') !== 'ok') return self::error('This workspace is not available.');
        $agentId = (string)($record['agentId'] ?? $binding['agent'] ?? '');

        $file = self::readEngine($workspaceId);
        $engine = $file['engine'] ?? 'terminal';
        $choice = (string)$this->call('currentChoice', $workspaceId);
        $other = $engine === 'acp' ? 'terminal' : 'acp';
        $cap = (array)$this->call('capability', $agentId);
        $activity = $this->activityOf($binding);
        $blocked = $this->blockedReason($other, $cap, $binding, $activity, $workspaceId);

        $bridge = AcpBridgeProcess::readRecord($workspaceId);
        $status = is_array($bridge) ? (string)($bridge['status'] ?? 'none') : 'none';
        if (!in_array($status, ['loading', 'ready', 'failed', 'down'], true)) $status = 'none';

        // A switch runs in the background: the state tells whether it still runs and how the last one ended.
        $last = $this->lastSwitch($workspaceId);
        $switching = ($last['state'] ?? '') === 'running';
        $lastError = '';
        if (($last['state'] ?? '') === 'failed') $lastError = (string)$last['message'];
        if (($last['state'] ?? '') === 'stale') $lastError = 'The last switch did not finish. Check the workspace, then try again.';
        if ($switching) $blocked = 'A switch is already running.';

        $acpEnabled = !empty($cap['enabled']);
        $rootOnly = $other === 'acp' && $acpEnabled ? self::rootOnlyReason((array)$this->call('runContext', $workspaceId)) : '';
        $acpReason = $acpEnabled || $engine === 'acp' ? $rootOnly : (string)($cap['reason'] ?? self::UNCHECKED);
        return [
            'status' => 'ok',
            'workspaceId' => $workspaceId,
            'agentId' => $agentId,
            'engine' => $engine,
            'engineSource' => $choice !== '' ? 'workspace' : 'server',
            'bridge' => $engine === 'acp' ? $status : 'none',
            'activity' => $activity,
            'switching' => $switching,
            'lastError' => $lastError,
            'choices' => [
                ['value' => 'terminal', 'label' => 'Terminal', 'enabled' => true, 'current' => $engine === 'terminal', 'reason' => ''],
                ['value' => 'acp', 'label' => 'Chat mode (ACP)', 'enabled' => ($acpEnabled && $rootOnly === '') || $engine === 'acp', 'current' => $engine === 'acp',
                    'reason' => $acpReason],
            ],
            'canSwitchNow' => $blocked === '',
            'blockedReason' => $blocked,
            'confirm' => $other === 'acp'
                ? ['title' => 'Switch to chat mode?', 'text' => 'The terminal agent closes and the same conversation opens in chat mode. You then use the chat page to talk to the agent. Messages that wait are held.', 'button' => 'Switch']
                : ['title' => 'Switch to the terminal?', 'text' => 'Chat mode closes and the same conversation opens in the terminal.', 'button' => 'Switch'],
        ];
    }

    /** The plain reason that a switch to $target cannot run now, or an empty string. */
    private function blockedReason(string $target, array $cap, array $binding, string $activity, string $workspaceId): string
    {
        if ($target === 'acp' && empty($cap['enabled'])) return (string)($cap['reason'] ?? self::UNCHECKED);
        if ($target === 'acp') {
            $rootOnly = self::rootOnlyReason((array)$this->call('runContext', $workspaceId));
            if ($rootOnly !== '') return $rootOnly;
        }
        if ($activity === 'working') return self::BUSY;
        if ($activity === 'waiting') return self::WAITING;
        if ($target === 'acp') {
            if (($binding['state'] ?? '') !== 'bound' || (string)($binding['conversationId'] ?? '') === '') return self::NO_CONVERSATION;
            $settings = (array)$this->call('settings', $workspaceId);
            if (empty($settings['permissionAnswers'])) return self::PERMISSIONS_OFF;
        }
        return '';
    }

    /** True when this process runs as root. Chat mode is for root runs only, for now. */
    public static function runsAsRoot(): bool
    {
        return !function_exists('posix_geteuid') || posix_geteuid() === 0;
    }

    /** '' when chat mode may run for this run context, else the plain reason. @param array<string,mixed> $context {user, restricted} */
    public static function rootOnlyReason(array $context): string
    {
        return (($context['user'] ?? 'root') !== 'root' || !empty($context['restricted'])) ? self::ROOT_ONLY : '';
    }

    // ---- the record of a switch (switch.json) ----

    private static function switchFile(string $workspaceId): string
    {
        return self::workspaceDir($workspaceId) . '/switch.json';
    }

    /** @return array<string,mixed>|null */
    private static function readSwitch(string $workspaceId): ?array
    {
        $file = self::switchFile($workspaceId);
        if (!self::safeFile($file)) return null;
        $raw = @file_get_contents($file, false, null, 0, 8192);
        $data = is_string($raw) ? json_decode($raw, true) : null;
        return is_array($data) ? $data : null;
    }

    /** @param array<string,mixed> $data */
    private static function writeSwitch(string $workspaceId, array $data): bool
    {
        if (self::ensureWorkspaceDir($workspaceId) === null) return false;
        $json = json_encode($data, JSON_UNESCAPED_SLASHES);
        return is_string($json) && self::writePrivate(self::switchFile($workspaceId), $json);
    }

    /**
     * The last switch of one workspace: {state: none|running|done|failed|stale, engine, changed, refreshBinding, reason, message}.
     * "stale" is a switch that shows "running" for far too long (its worker is gone).
     *
     * @return array<string,mixed>
     */
    public function lastSwitch(string $workspaceId): array
    {
        $data = self::readSwitch($workspaceId);
        if ($data === null) return ['state' => 'none', 'engine' => '', 'changed' => false, 'refreshBinding' => false, 'reason' => '', 'message' => ''];
        $state = (string)($data['state'] ?? 'none');
        if ($state === 'running' && !$this->workerLives($data)) $state = 'stale';
        return [
            'state' => $state, 'engine' => (string)($data['engine'] ?? ''), 'changed' => !empty($data['changed']), 'refreshBinding' => !empty($data['refreshBinding']),
            'reason' => (string)($data['reason'] ?? ''), 'message' => (string)($data['message'] ?? ''),
        ];
    }

    /**
     * Does the worker of a "running" switch still live? The worker records its pid and start time when it begins; the same identity check as for the
     * bridge record decides. A worker that has not recorded itself yet gets WORKER_START_SECONDS. A switch that runs too long counts as dead.
     *
     * @param array<string,mixed> $data
     */
    private function workerLives(array $data): bool
    {
        $age = time() - (int)($data['started'] ?? 0);
        if ($age > self::SWITCH_STALE_SECONDS) return false;
        if (!is_array($data['worker'] ?? null)) return $age <= self::WORKER_START_SECONDS;
        return (bool)$this->call('workerAlive', $data['worker']);
    }

    // ---- switch ----

    /**
     * Check a switch and start it in the background. The reply comes at once: {status:'ok', switching:true, message}. The result comes through
     * state() (switching, engine, lastError). A refusal is {status:'error', reason, message, engine}.
     *
     * @return array<string,mixed>
     */
    public function switchEngine(string $routeWorkspaceId, string $workspaceId, string $target, bool $confirmed, string $conversationId, ?int $bindingRevision, ?int $runtimeEpoch): array
    {
        $current = self::readEngine($workspaceId)['engine'] ?? 'terminal';
        $fail = static fn(string $reason, string $message, string $engine = '') => ['status' => 'error', 'reason' => $reason, 'message' => $message, 'engine' => $engine !== '' ? $engine : $current];
        if (!$this->isPerson()) return $fail('not_person', self::ONLY_PERSON);
        if (!$confirmed) return $fail('not_confirmed', 'Confirm the switch first.');
        if (!in_array($target, ['terminal', 'acp'], true)) return $fail('not_supported', 'Choose Terminal or Chat mode (ACP).');
        // The page must say which conversation it shows: a switch never runs on a guess.
        if ($conversationId === '' || $bindingRevision === null) return $fail('binding_changed', self::BINDING_CHANGED);
        $record = $this->call('workspace', $workspaceId);
        if (!is_array($record) || (string)($record['id'] ?? '') !== $workspaceId) return $fail('binding_changed', 'This workspace is not available.');
        $agentId = (string)($record['agentId'] ?? '');
        $path = (string)($record['path'] ?? '');

        $binding = $this->bindings->read($routeWorkspaceId, $workspaceId, $conversationId, $bindingRevision, $runtimeEpoch);
        if (($binding['status'] ?? '') !== 'ok') return $fail('binding_changed', self::BINDING_CHANGED);
        // A stopped workspace has no runtime epoch, and the page then sends none. That is right only when the server sees none too.
        if ($runtimeEpoch === null && is_int($binding['runtimeEpoch'] ?? null)) return $fail('binding_changed', self::BINDING_CHANGED);
        // A switch that still runs decides first: its engine file may not show the target yet.
        if (($this->lastSwitch($workspaceId)['state'] ?? '') === 'running') return $fail('switching', 'A switch is already running.');
        if ($target === $current) {
            return ['status' => 'ok', 'switching' => false, 'engine' => $current, 'changed' => false, 'message' => 'This workspace already runs in that engine.', 'refreshBinding' => false];
        }
        $bound = ($binding['state'] ?? '') === 'bound' && (string)($binding['conversationId'] ?? '') !== '';
        $conversation = (string)($binding['conversationId'] ?? '');

        if ($target === 'acp') {
            $cap = (array)$this->call('capability', $agentId);
            if (empty($cap['enabled'])) return $fail('not_supported', (string)($cap['reason'] ?? self::UNCHECKED));
            $rootOnly = self::rootOnlyReason((array)$this->call('runContext', $workspaceId));
            if ($rootOnly !== '') return $fail('root_only', $rootOnly);
            if (!$bound) return $fail('no_conversation', self::NO_CONVERSATION);
            $settings = (array)$this->call('settings', $workspaceId);
            if (empty($settings['permissionAnswers'])) return $fail('permissions_off', self::PERMISSIONS_OFF);
        }
        $activity = $this->activityOf($binding);
        if ($activity === 'working') return $fail('busy', self::BUSY);
        if ($activity === 'waiting') return $fail('waiting', self::WAITING);

        $name = $this->nameOf($record, $workspaceId);
        $title = $name . ': switching to ' . ($target === 'acp' ? 'chat mode' : 'the terminal');
        $token = bin2hex(random_bytes(16));
        $stopped = $activity === 'stopped';
        // Everything the worker needs is in switch.json (a private file). The command line of the worker carries only the token.
        self::writeSwitch($workspaceId, ['state' => 'running', 'target' => $target, 'engine' => $current, 'token' => $token, 'started' => time(),
            'conversation' => $conversation, 'agentId' => $agentId, 'path' => $path, 'stopped' => $stopped, 'title' => $title,
            'changed' => false, 'refreshBinding' => false, 'reason' => '', 'message' => '']);
        $job = ['workspaceId' => $workspaceId, 'token' => $token];
        if ($stopped) {
            // A stopped workspace is not restarted: the switch only writes the files, so it runs in this request.
            $this->executeSwitch($job, true);
            return $this->resultOf($workspaceId);
        }
        if (!(bool)$this->call('spawn', $job)) {
            self::writeSwitch($workspaceId, ['state' => 'failed', 'target' => $target, 'engine' => $current, 'started' => time(), 'reason' => 'restart_failed',
                'message' => 'The switch could not start. Nothing changed.', 'changed' => false, 'refreshBinding' => false]);
            return $fail('restart_failed', 'The switch could not start. Nothing changed.');
        }
        return ['status' => 'ok', 'switching' => true, 'engine' => $current, 'message' => self::STARTED];
    }

    /** The reply for a switch that ran in the request. @return array<string,mixed> */
    private function resultOf(string $workspaceId): array
    {
        $last = $this->lastSwitch($workspaceId);
        if (($last['state'] ?? '') === 'done') {
            return ['status' => 'ok', 'switching' => false, 'engine' => $last['engine'], 'changed' => $last['changed'], 'refreshBinding' => $last['refreshBinding'], 'message' => $last['message']];
        }
        return ['status' => 'error', 'reason' => $last['reason'], 'message' => $last['message'], 'engine' => $last['engine']];
    }

    /**
     * The worker of a switch. The detached script chat-engine-ctl.php calls it with the workspace id and the token of the switch. The token must be
     * the one of the switch that shows "running": a call without it does nothing. The target, the folder, the agent and the conversation come from
     * switch.json, never from the command line. The worker records its own identity there, takes the lock, runs the switch and writes the result.
     *
     * @param array<string,mixed> $job {workspaceId, token}
     */
    public function executeSwitch(array $job, bool $inline = false): void
    {
        $workspaceId = (string)($job['workspaceId'] ?? '');
        $running = $workspaceId !== '' ? self::readSwitch($workspaceId) : null;
        if (!is_array($running) || ($running['state'] ?? '') !== 'running' || !hash_equals((string)($running['token'] ?? ''), (string)($job['token'] ?? ''))) return;
        $target = (string)($running['target'] ?? '');
        $current = (string)($running['engine'] ?? 'terminal');
        if (!in_array($target, ['terminal', 'acp'], true)) return;
        if (!$inline) {
            $identity = $this->call('workerIdentity');
            if (is_array($identity)) self::writeSwitch($workspaceId, array_merge($running, ['worker' => $identity]));
        }
        $fail = static fn(string $reason, string $message, string $engine = '') => ['status' => 'error', 'reason' => $reason, 'message' => $message, 'engine' => $engine !== '' ? $engine : $current];
        try {
            $result = $this->call('lock', $workspaceId, function () use ($workspaceId, $running, $target, $current, $fail): array {
                return $this->runSwitch($workspaceId, $target, $current, (string)($running['conversation'] ?? ''), (string)($running['agentId'] ?? ''),
                    (string)($running['path'] ?? ''), !empty($running['stopped']), (string)($running['title'] ?? ''), $fail);
            });
            if ($result === false || !is_array($result)) $result = $fail('switching', 'A switch is already running.');
        } catch (\Throwable $e) {
            $result = $fail('restart_failed', 'The switch stopped with an error. Check the workspace, then try again.');
        }
        $ok = ($result['status'] ?? '') === 'ok';
        self::writeSwitch($workspaceId, [
            'state' => $ok ? 'done' : 'failed', 'target' => $target, 'engine' => (string)($result['engine'] ?? $current), 'started' => (int)($running['started'] ?? time()),
            'finished' => time(), 'changed' => !empty($result['changed']), 'refreshBinding' => !empty($result['refreshBinding']),
            'reason' => (string)($result['reason'] ?? ''), 'message' => (string)($result['message'] ?? ''),
        ]);
    }

    /** @return array<string,mixed> */
    private function runSwitch(string $workspaceId, string $target, string $previous, string $conversation, string $agentId, string $path, bool $stopped, string $title, callable $fail): array
    {
        $this->cardId = '';
        $this->call('card', $workspaceId, $title, 'Closing the terminal agent', 'running', '');
        // Hold the queue first: nothing may enter the agent while it changes engine. The person releases the messages later.
        try { $this->call('hold', $workspaceId); } catch (\Throwable $e) { /* the queue keeps its own rules */ }

        if (!self::writeEngine($workspaceId, $target, $conversation)) {
            $this->call('card', $workspaceId, $title, 'The engine could not be saved.', 'failed', 'The engine could not be saved.');
            return $fail('restart_failed', 'The engine could not be saved. Nothing changed.');
        }
        if ($stopped) {
            // A stopped workspace is not started by a switch: the next start uses the new engine.
            $this->call('saveEngine', $workspaceId, $target);
            $this->call('card', $workspaceId, $title, 'Ready', 'done', '');
            $this->call('record', $title, $title . '. It takes effect when the workspace starts.', $workspaceId);
            return ['status' => 'ok', 'engine' => $target, 'changed' => true, 'refreshBinding' => false,
                'message' => ($target === 'acp' ? 'Chat mode is on.' : 'The terminal is on.') . ' It takes effect when you start the workspace.'];
        }

        // A fresh record, written BEFORE the restart: it carries the nonce that the new bridge copies, and it wipes the status that an earlier
        // run left (a clean "down", or a "ready" of a bridge that was killed). The wait accepts only a status that carries this nonce.
        $nonce = bin2hex(random_bytes(8));
        $started = time();
        if ($target === 'acp') {
            AcpBridgeProcess::writeRecord($workspaceId, ['status' => 'switching', 'want' => $nonce, 'started' => $started, 'restarts' => [], 'updated' => $started,
                'bridge' => null, 'child' => null]);
        }
        $restart = (array)$this->call('restart', $workspaceId, $path, $agentId);
        if (($restart['status'] ?? '') !== 'ok') {
            self::writeEngine($workspaceId, $previous, $conversation);
            $this->call('restart', $workspaceId, $path, $agentId);
            $message = 'The workspace could not restart. The previous engine is back.';
            $this->call('card', $workspaceId, $title, $message, 'failed', $message);
            $this->call('record', $title . ' failed', $message, $workspaceId);
            return $fail('restart_failed', $message, $previous);
        }

        if ($target === 'acp') {
            $this->call('card', $workspaceId, $title, 'Opening the conversation in chat mode', 'running', '');
            $load = (array)$this->call('awaitLoad', $workspaceId, $nonce, $started);
            if (($load['status'] ?? '') !== 'ready') {
                // Never a terminal agent next to a chat agent that could not be stopped. The bridge checked this itself and says so in its reason;
                // a check here would meet the process of the new terminal agent and report a false stray.
                if ((string)($load['reason'] ?? '') === AcpBridgeRunner::STRAY_REASON) {
                    $this->call('card', $workspaceId, $title, self::STRAY, 'failed', self::STRAY);
                    $this->call('record', $title . ' failed', self::STRAY, $workspaceId);
                    return $fail('rolled_back', self::STRAY, 'acp');
                }
                self::writeEngine($workspaceId, 'terminal', $conversation);
                $this->call('restart', $workspaceId, $path, $agentId);
                $this->call('card', $workspaceId, $title, self::ROLLED_BACK, 'failed', self::ROLLED_BACK);
                $this->call('record', $title . ' failed', self::ROLLED_BACK, $workspaceId);
                return $fail('rolled_back', self::ROLLED_BACK, 'terminal');
            }
        }
        $this->call('saveEngine', $workspaceId, $target);
        $this->call('card', $workspaceId, $title, 'Ready', 'done', '');
        $this->call('record', $title, $title . ' finished.', $workspaceId);
        return ['status' => 'ok', 'engine' => $target, 'changed' => true, 'refreshBinding' => true,
            'message' => $target === 'acp' ? 'Chat mode is on. The chat page now talks to the agent.' : 'The terminal is on. The same conversation is open there.'];
    }

    // ---- the engine of a start ----

    /**
     * The launch asks this when the engine file is missing (a host restart, an auto launch). It writes "acp" only when the saved choice of the
     * workspace (else the server default) is chat mode AND chat mode may run: the agent is checked, a conversation exists, permission answers are
     * on and the run is a root run without restrictions. Otherwise nothing is written and the terminal runs. A file that is there is never changed.
     *
     * @return string the engine that the launch uses: terminal or acp
     */
    public function seed(string $workspaceId, string $agentId, string $conversationId): string
    {
        $existing = self::readEngine($workspaceId);
        if ($existing !== null) return $existing['engine'];
        $choice = (string)$this->call('currentChoice', $workspaceId);
        $wanted = $choice !== '' ? $choice : (string)$this->call('serverDefault');
        if ($wanted !== 'acp') return 'terminal';
        if (in_array($conversationId, ['', '_fresh_', 'none', 'auto'], true)) return 'terminal';
        if (empty(((array)$this->call('capability', $agentId))['enabled'])) return 'terminal';
        if (self::rootOnlyReason((array)$this->call('runContext', $workspaceId)) !== '') return 'terminal';
        if (!(bool)$this->call('isRoot')) return 'terminal';
        if (empty(((array)$this->call('settings', $workspaceId))['permissionAnswers'])) return 'terminal';
        return self::writeEngine($workspaceId, 'acp', $conversationId) ? 'acp' : 'terminal';
    }

    // ---- the answer of the bridge ----

    /**
     * Read the bridge record after a restart and say what it means for the switch with this nonce:
     *  - 'ready': this switch's bridge loaded the conversation, and that bridge still lives;
     *  - 'failed': this switch's bridge could not open it (failed) or stopped (down);
     *  - 'waiting': nothing yet, or a record of an earlier run. A "down" of the run before and a "ready" that a killed bridge left both wait.
     * The nonce reaches the record only through the new bridge (the service writes "want"; the bridge copies it to "nonce").
     *
     * @param array<string,mixed> $record
     * @param ?callable(array<string,mixed>):bool $bridgeAlive the identity check of the bridge process (tests pass their own)
     */
    public static function loadVerdict(array $record, string $nonce, int $started, ?callable $bridgeAlive = null): string
    {
        if ($nonce === '' || (string)($record['nonce'] ?? '') !== $nonce) return 'waiting';
        if ((int)($record['updated'] ?? 0) < $started) return 'waiting';
        $status = (string)($record['status'] ?? '');
        $alive = $bridgeAlive !== null ? $bridgeAlive($record) : AcpBridgeProcess::bridgeMatches($record);
        if ($status === 'ready') return $alive ? 'ready' : 'waiting';
        if ($status === 'failed' || $status === 'down') return 'failed';
        return 'waiting';
    }

    // ---- seams ----

    /** @param mixed ...$args */
    private function call(string $name, ...$args)
    {
        if (isset($this->seam[$name])) return ($this->seam[$name])(...$args);
        switch ($name) {
            case 'actor': return EventActor::current();
            case 'workspace': return SpawnService::findRecord((string)$args[0]);
            case 'settings':
                $record = SpawnService::findRecord((string)$args[0]);
                return $record === null ? [] : GuardPolicy::effectiveForLaunch($record);
            case 'capability': return self::capability((string)$args[0]);
            case 'hold': return (new PersonPromptQueueService())->holdForStop((string)$args[0]);
            case 'restart': return \AICliAgents\Handlers\TerminalHandler::restartForEngineSwitch((string)$args[0], (string)$args[1], (string)$args[2]);
            case 'awaitLoad': return self::waitForLoad((string)$args[0], (string)($args[1] ?? ''), (int)($args[2] ?? 0));
            case 'runContext': return self::defaultRunContext((string)$args[0]);
            case 'isRoot': return self::runsAsRoot();
            case 'workerIdentity':
                $id = CodexRemoteProcess::identity((int)getmypid());
                return $id === null ? null : ['pid' => (int)getmypid(), 'start' => $id['start']];
            case 'workerAlive': return CodexRemoteProcess::recordMatches((array)$args[0], 'chat-engine-ctl');
            case 'spawn':
                $script = dirname(__DIR__, 2) . '/scripts/chat-engine-ctl.php';
                // Only the workspace id and the token go on the command line.
                return UtilityService::spawnDetached([UtilityService::cliPhpBinary(), $script, 'switch', '--workspace', (string)$args[0]['workspaceId'], '--token', (string)$args[0]['token']]) > 0;
            case 'saveEngine': return ConfigService::setWorkspaceChatEngine((string)$args[0], (string)$args[1]);
            case 'currentChoice': return ConfigService::getWorkspaceChatEngine((string)$args[0]);
            case 'serverDefault': return ((string)(ConfigService::getConfig()['chat_engine_default'] ?? 'terminal')) === 'acp' ? 'acp' : 'terminal';
            case 'record':
                $this->recordActivity((string)$args[0], (string)$args[1], (string)$args[2]);
                return null;
            case 'card':
                $this->showCard((string)$args[0], (string)$args[1], (string)$args[2], (string)$args[3], (string)$args[4]);
                return null;
            case 'lock': return self::withLock((string)$args[0], $args[1]);
            case 'activity': return 'stopped';
        }
        return null;
    }

    private function isPerson(): bool
    {
        try {
            $actor = $this->call('actor');
            return is_array($actor) && ($actor['type'] ?? '') === 'human';
        } catch (\Throwable $e) {
            return false;
        }
    }

    /** ready | working | waiting | stopped. Any other state of the page counts as working: a switch needs a calm agent. */
    private function activityOf(array $binding): string
    {
        try {
            if (isset($this->seam['activity'])) {
                $state = (string)($this->seam['activity'])($binding);
            } elseif (!is_int($binding['runtimeEpoch'] ?? null) || $binding['runtimeEpoch'] < 1) {
                $state = 'stopped';
            } else {
                $read = (new WebChatActivityService())->read((string)$binding['workspaceId'], (string)$binding['workspaceId'],
                    (string)($binding['conversationId'] ?? '') === '' ? null : (string)$binding['conversationId'], $binding['bindingRevision'] ?? null, $binding['runtimeEpoch']);
                $state = ($read['status'] ?? '') === 'ok' ? (string)($read['state'] ?? 'working') : 'working';
            }
        } catch (\Throwable $e) {
            $state = 'working';
        }
        // A usage limit means the agent does no work now: it is idle, so a switch may go on (it is not busy).
        if ($state === 'usage_limit') return 'ready';
        return in_array($state, ['ready', 'waiting', 'stopped'], true) ? $state : 'working';
    }

    private function nameOf(array $record, string $workspaceId): string
    {
        $name = trim((string)preg_replace('/[\x00-\x1F\x7F]+/', ' ', (string)($record['name'] ?? '')));
        return $name !== '' ? $name : $workspaceId;
    }

    /** The run context of a workspace: the run user and whether the run is restricted. @return array{user:string,restricted:bool} */
    private static function defaultRunContext(string $workspaceId): array
    {
        $record = SpawnService::findRecord($workspaceId);
        $record = is_array($record) ? $record : [];
        $spawn = is_array($record['spawn'] ?? null) ? $record['spawn'] : [];
        return self::runContextOf($record, ConfigService::runUser(), RunUserService::isMarkedRestricted($workspaceId));
    }

    /**
     * Pure. The run is restricted when any run-as of the workspace names a user other than root (the rule of CodexRemoteService): chat mode then
     * is not supported.
     *
     * @param array<string,mixed> $record
     * @return array{user:string,restricted:bool}
     */
    public static function runContextOf(array $record, string $runUser, bool $marked): array
    {
        $spawn = is_array($record['spawn'] ?? null) ? $record['spawn'] : [];
        $restricted = $marked;
        foreach ([$record['runAs'] ?? '', $spawn['run']['runAs'] ?? '', $spawn['runUserSignIn']['runAs'] ?? ''] as $runAs) {
            if (is_string($runAs) && $runAs !== '' && $runAs !== 'root') $restricted = true;
        }
        return ['user' => $runUser, 'restricted' => $restricted];
    }

    /** Wait until the bridge of THIS switch (its nonce) says it loaded the conversation (ready) or could not (failed). */
    private static function waitForLoad(string $workspaceId, string $nonce, int $started): array
    {
        $deadline = time() + self::LOAD_WAIT_SECONDS;
        do {
            $record = AcpBridgeProcess::readRecord($workspaceId);
            if (is_array($record)) {
                $verdict = self::loadVerdict($record, $nonce, $started);
                if ($verdict === 'ready') return ['status' => 'ready', 'reason' => ''];
                if ($verdict === 'failed') return ['status' => 'failed', 'reason' => (string)($record['reason'] ?? '')];
            }
            usleep(500000);
        } while (time() < $deadline);
        return ['status' => 'timeout', 'reason' => ''];
    }

    /** One non-blocking lock for each workspace. Returns false when another switch holds it. */
    private static function withLock(string $workspaceId, callable $work)
    {
        $dir = self::ensureWorkspaceDir($workspaceId);
        if ($dir === null) return false;
        $path = $dir . '/switch.lock';
        if (is_link($path)) return false;
        $handle = @fopen($path, 'cb');
        if ($handle === false) return false;
        @chmod($path, 0600);
        try {
            if (!flock($handle, LOCK_EX | LOCK_NB)) return false;
            try {
                return $work();
            } finally {
                flock($handle, LOCK_UN);
            }
        } finally {
            fclose($handle);
        }
    }

    private function recordActivity(string $title, string $detail, string $workspaceId): void
    {
        try {
            $opId = 'chat_engine_' . preg_replace('/[^A-Za-z0-9_.-]/', '_', $workspaceId) . '_' . substr(hash('sha256', $title . microtime(true) . random_int(0, PHP_INT_MAX)), 0, 12);
            ActivityService::register($opId, 'admin', $title, ['meta' => ['tool' => 'chat_engine', 'kind' => 'record', 'workspaceId' => $workspaceId]]);
            ActivityService::finish($opId, $detail);
        } catch (\Throwable $e) {
            // The switch result does not depend on the Activity entry.
        }
    }

    /** The Activity card of one switch: it names the workspace, shows the step, and ends done or failed. No message text. */
    private function showCard(string $workspaceId, string $title, string $step, string $state, string $message): void
    {
        try {
            if ($this->cardId === '') {
                $this->cardId = 'chat_engine_card_' . preg_replace('/[^A-Za-z0-9_.-]/', '_', $workspaceId) . '_' . substr(hash('sha256', microtime(true) . random_int(0, PHP_INT_MAX)), 0, 12);
                ActivityService::register($this->cardId, 'admin', $title, ['meta' => ['tool' => 'chat_engine', 'kind' => 'switch', 'workspaceId' => $workspaceId]]);
            }
            if ($state === 'done') {
                ActivityService::finish($this->cardId, $step);
            } elseif ($state === 'failed') {
                ActivityService::fail($this->cardId, $message, 'Check the workspace, then try again.');
            } else {
                ActivityService::update($this->cardId, ['step' => $step]);
            }
        } catch (\Throwable $e) {
            // Activity is only a view of the switch.
        }
    }

    /** @return array{status:string,message:string} */
    private static function error(string $message): array
    {
        return ['status' => 'error', 'message' => $message];
    }
}
