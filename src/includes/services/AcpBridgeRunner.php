<?php
declare(strict_types=1);

/**
 * <module_context>
 *     <name>AcpBridgeRunner</name>
 *     <description>The body of the ACP bridge (docs/specs/WEB_CHAT_VIEW.md, W2-8). It runs INSIDE the pane of the workspace, started by aicli-shell.sh through
 *     src/scripts/acp-bridge.php. It starts the agent's `acp` command (an argument array, no shell, in its own process group), loads the saved conversation
 *     with session/load, writes the mapped events to the journal, answers the plugin's requests on a private Unix socket, keeps permission questions until a
 *     person answers, and restarts a crashed agent at most 3 times in 10 minutes (the count lives in the bridge record, so a new bridge keeps it).</description>
 *     <dependencies>AcpClient, AcpEventMapper, AcpJournal, AcpBridgeProcess, ChatEngineService, CodexRemoteProcess (process identity).</dependencies>
 *     <constraints>One agent process for each workspace: it starts nothing while another agent of this workspace runs, and it never puts the terminal engine
 *     back while one runs. initialize offers no file system and no terminal; a request of the agent for either gets an error. It never starts a new
 *     conversation: the agent loads the saved one or the switch rolls back to the terminal. The socket is root-only, in a folder with mode 0700. It listens
 *     on no network port. A stop sends SIGTERM to the process group of its own agent, then SIGKILL. A write to a closed pipe never ends the bridge: the agent
 *     counts as crashed. It logs event names, ids and outcomes, never conversation text.</constraints>
 * </module_context>
 */

namespace AICliAgents\Services;

final class AcpBridgeRunner
{
    private const RESTART_DELAY_SECONDS = 2;
    private const INIT_TIMEOUT = 20.0;
    private const LOAD_TIMEOUT = 60.0;
    private const STRAY_WAIT_SECONDS = 10;
    /** The longest the bridge needs to show ready or failed: the stray wait, initialize and the load. The switch waits longer than this. */
    public const START_BUDGET_SECONDS = 90;
    private const CANCEL_WAIT_SECONDS = 5;
    private const MAX_PERMISSIONS = 10;
    private const MAX_REQUEST_BYTES = 1048576;
    private const SIGTERM = 15;
    private const SIGKILL = 9;
    public const STRAY_REASON = 'The chat agent could not be stopped. Stop the workspace, then start it again.';

    private string $workspaceId;
    private string $agentId;
    /** @var list<string> */
    private array $command;
    private string $cwd;
    private string $conversationId;
    /** @var array<string,string> */
    private array $env;
    /** @var resource */
    private $out;
    /** @var ?callable():int */
    private $clock;
    /** @var ?callable(string,array):array the finder of stray agent processes (tests pass their own) */
    private $strayCheck;
    private int $strayWaitSeconds;
    private float $stopWaitSeconds;
    private float $termWaitSeconds;
    /** @var ?callable():bool false when the person turned permission answers Off (the bridge then cancels waiting questions itself) */
    private $permissionAllowed;
    private float $permissionCheckSeconds;
    private float $nextPermissionCheck = 0.0;
    /** @var ?callable():void called once in each pass of run() (tests) */
    private $onStep;

    /** @var resource|null */
    private $proc = null;
    /** @var array<int,resource> */
    private array $pipes = [];
    private int $childPid = 0;
    /** True when the agent was started with setsid, so it leads its own process group. */
    private bool $grouped = false;
    private ?AcpClient $client = null;
    private ?AcpEventMapper $mapper = null;
    /** @var resource|null */
    private $server = null;
    private string $status = 'loading';
    private bool $stopRequested = false;
    private bool $finished = false;
    private bool $broken = false;
    private ?int $promptRpc = null;
    private ?int $promptSince = null;
    private int $promptCount = 0;
    /** @var array<string,array{rpc:int|string,title:string,detail:string,options:list<array<string,string>>}> */
    private array $permissions = [];
    /** @var list<array{sock:resource,deadline:float}> */
    private array $cancelWaiters = [];
    /** @var list<int> */
    private array $restartTimes = [];
    private string $lastStatusLine = '';
    private int $childExit = -1;
    private int $bridgeExit = 3;

    /**
     * @param array{workspaceId:string,agentId:string,command:list<string>,cwd:string,conversationId:string,env?:array<string,string>,out?:resource,clock?:callable,
     *        strayCheck?:callable,strayWaitSeconds?:int,stopWaitSeconds?:float,termWaitSeconds?:float,permissionAllowed?:callable,permissionCheckSeconds?:float,onStep?:callable} $config
     */
    public function __construct(array $config)
    {
        $this->workspaceId = $config['workspaceId'];
        $this->agentId = $config['agentId'];
        $this->command = array_values($config['command']);
        $this->cwd = $config['cwd'];
        $this->conversationId = $config['conversationId'];
        $this->env = $config['env'] ?? [];
        $this->out = $config['out'] ?? (defined('STDOUT') ? STDOUT : fopen('php://output', 'wb'));
        $this->clock = isset($config['clock']) ? $config['clock'] : null;
        $this->strayCheck = isset($config['strayCheck']) ? $config['strayCheck'] : null;
        $this->strayWaitSeconds = (int)($config['strayWaitSeconds'] ?? self::STRAY_WAIT_SECONDS);
        $this->stopWaitSeconds = (float)($config['stopWaitSeconds'] ?? 3.0);
        $this->termWaitSeconds = (float)($config['termWaitSeconds'] ?? 3.0);
        $this->permissionAllowed = isset($config['permissionAllowed']) ? $config['permissionAllowed'] : null;
        $this->permissionCheckSeconds = (float)($config['permissionCheckSeconds'] ?? 2.0);
        $this->onStep = isset($config['onStep']) ? $config['onStep'] : null;
    }

    /**
     * The argument array of the agent's acp command. The registry template holds {binary}, {plugin_args} and {cwd}. {plugin_args} is the plugin
     * arguments of the terminal launch (a flag-taking agent, for example Kilo). It is split at spaces into separate words, and it is dropped when empty.
     * No shell is involved, so a folder with a space stays one argument.
     *
     * @return list<string>
     */
    public static function buildCommand(string $template, string $binary, string $cwd, string $pluginArgs): array
    {
        $command = [];
        foreach (preg_split('/\s+/', trim($template)) ?: [] as $word) {
            if ($word === '') continue;
            if ($word === '{plugin_args}') {
                foreach (preg_split('/\s+/', trim($pluginArgs)) ?: [] as $part) if ($part !== '') $command[] = $part;
                continue;
            }
            $command[] = str_replace(['{binary}', '{cwd}', '{plugin_args}'], [$binary, $cwd, trim($pluginArgs)], $word);
        }
        return $command;
    }

    private function now(): int
    {
        return $this->clock !== null ? (int)($this->clock)() : time();
    }

    public function status(): string
    {
        return $this->status;
    }

    /** The exit code of the bridge process: 0 after a stop, 3 when the conversation could not be opened, 4 when a stray agent still runs. */
    public function exitCode(): int
    {
        return $this->bridgeExit;
    }

    // ---- life ----

    /** Run until a stop signal. Returns the exit code of the bridge. The agent never outlives the bridge, also when the loop throws. */
    public function run(): int
    {
        try {
            if (!$this->start()) return $this->bridgeExit;
            while (!$this->stopRequested) {
                if ($this->onStep !== null) ($this->onStep)();
                $this->step(0.5);
            }
            return 0;
        } finally {
            $this->shutdown();
        }
    }

    /** Ask the loop to end (a signal handler calls this). */
    public function requestStop(): void
    {
        $this->stopRequested = true;
    }

    /** Make the socket, start the agent and open the conversation. False when the switch must roll back. */
    public function start(): bool
    {
        $this->say("This workspace runs in chat mode (ACP). Switch to Terminal to type here.\n");
        if (!$this->openSocket()) {
            $this->fail('The chat agent could not open its private socket.');
            return false;
        }
        // A switch writes "want" (its nonce) before the restart. Only this new bridge turns it into "nonce", so the record of an earlier bridge
        // can never be taken for the answer of this one. The restart times of an earlier bridge stay: Ctrl-C does not clear the cap.
        $previous = AcpBridgeProcess::readRecord($this->workspaceId) ?? [];
        $this->restartTimes = AcpBridgeProcess::recentRestarts(is_array($previous['restarts'] ?? null) ? $previous['restarts'] : [], $this->now());
        $nonce = (string)($previous['want'] ?? $previous['nonce'] ?? '');
        AcpBridgeProcess::writeRecord($this->workspaceId, [
            'status' => 'loading', 'agent' => $this->agentId, 'conversationId' => $this->conversationId, 'restarts' => $this->restartTimes,
            'nonce' => $nonce, 'started' => $previous['started'] ?? null,
            'bridge' => $this->identityOf((int)getmypid()), 'child' => null, 'updated' => $this->now(),
        ]);
        if (count($this->restartTimes) >= AcpBridgeProcess::MAX_RESTARTS) {
            $this->goDown('restarts', "The chat agent stopped 3 times. Switch to Terminal, or restart the workspace.\n");
            return true;
        }
        if (!$this->waitForNoStray()) {
            $this->fail('Another process of this agent still runs for this workspace.');
            return false;
        }
        $reason = $this->launchAndLoad();
        if ($reason !== '') {
            $this->fail($reason);
            return false;
        }
        return true;
    }

    /** One pass of the loop: read the agent, the socket and the waiting answers. */
    public function step(float $timeout = 0.5): void
    {
        try {
            if ($this->status === 'down') {
                $this->serve($timeout);
                return;
            }
            if ($this->client === null || $this->childGone()) {
                $this->handleCrash();
                return;
            }
            $this->serve($timeout);
            $this->expireCancelWaiters();
            $this->checkPermissionSetting();
        } catch (\Throwable $e) {
            // A write to a closed pipe or any other fault of one pass must not end the bridge: the agent counts as crashed.
            $this->pipeBroken();
        }
    }

    /** End: cancel a running turn, stop the agent and its group, answer the waiters, write the record. Safe to call twice. */
    public function shutdown(): void
    {
        if ($this->finished) return;
        $this->finished = true;
        if ($this->client !== null && $this->promptRpc !== null) {
            try { $this->client->notify('session/cancel', ['sessionId' => $this->conversationId]); } catch (\Throwable $e) { /* the agent is going away */ }
        }
        $this->stopChildProcess($this->stopWaitSeconds, $this->termWaitSeconds);
        foreach ($this->cancelWaiters as $waiter) $this->reply($waiter['sock'], ['result' => 'sent']);
        $this->cancelWaiters = [];
        AcpBridgeProcess::updateRecord($this->workspaceId, ['status' => 'down', 'reason' => 'stopped', 'child' => null, 'updated' => $this->now()]);
        $this->status = 'down';
        $this->closeSocket();
    }

    // ---- start and load ----

    /** Start the agent and open the conversation. @return string '' on success, else the plain reason */
    private function launchAndLoad(): string
    {
        $dir = ChatEngineService::ensureWorkspaceDir($this->workspaceId);
        if ($dir === null) return 'The chat agent could not use its private folder.';
        $log = $dir . '/agent.log';
        if (!is_link($log)) { @touch($log); @chmod($log, 0600); }
        // The agent does not get the tmux variables of the pane: it must never reach the tmux server of its own workspace.
        $env = is_array(getenv()) ? getenv() : [];
        foreach (['TMUX', 'TMUX_PANE', 'TMUX_TMPDIR'] as $name) unset($env[$name]);
        $env = array_merge($env, $this->env);
        $command = $this->command;
        $setsid = self::setsidPath();
        $this->grouped = $setsid !== null && $command !== [] && $command[0] !== $setsid;
        if ($this->grouped) array_unshift($command, (string)$setsid);
        $proc = @proc_open($command, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['file', $log, 'a']], $pipes, $this->cwd !== '' ? $this->cwd : null, $env);
        if (!is_resource($proc)) return 'The chat agent could not start.';
        $this->proc = $proc;
        $this->pipes = $pipes;
        $this->broken = false;
        $this->client = new AcpClient($pipes[1], $pipes[0]);
        $this->client->setAbortCheck(fn(): bool => $this->stopRequested);
        $info = proc_get_status($proc);
        $this->childPid = (int)$info['pid'];
        AcpBridgeProcess::updateRecord($this->workspaceId, ['child' => $this->identityOf($this->childPid), 'status' => 'loading', 'updated' => $this->now()]);

        $init = $this->client->call('initialize', AcpClient::initializeParams(), self::INIT_TIMEOUT);
        if (($init['reason'] ?? '') === 'stopped') return 'The chat agent was stopped while it started.';
        if (empty($init['ok'])) return 'The chat agent did not answer when it started.';
        $caps = is_array($init['result']['agentCapabilities'] ?? null) ? $init['result']['agentCapabilities'] : [];
        if (($caps['loadSession'] ?? false) !== true) return 'This agent version cannot open the conversation in chat mode. It runs in the terminal again.';

        // The replay of the saved conversation writes a fresh journal. Each message goes to the journal at once, so a long replay is not kept in memory.
        if (!AcpJournal::begin($this->workspaceId, $this->conversationId)) return 'The chat agent could not write its journal.';
        $this->mapper = new AcpEventMapper($this->cwd, $this->clock !== null ? \Closure::fromCallable($this->clock) : null);
        foreach ($this->client->drain() as $message) $this->handleAgentMessageSafely($message);
        $load = $this->client->call('session/load', ['sessionId' => $this->conversationId, 'cwd' => $this->cwd, 'mcpServers' => []], self::LOAD_TIMEOUT,
            fn(array $message) => $this->handleAgentMessageSafely($message));
        foreach ($this->client->drain() as $message) $this->handleAgentMessageSafely($message);
        $this->flushMapper();
        if (($load['reason'] ?? '') === 'stopped') return 'The chat agent was stopped while it started.';
        if (empty($load['ok'])) return 'The agent could not open this conversation in chat mode.';

        $this->status = 'ready';
        $this->promptRpc = null;
        AcpBridgeProcess::updateRecord($this->workspaceId, ['status' => 'ready', 'reason' => '', 'updated' => $this->now()]);
        $this->statusLine('Ready');
        return '';
    }

    /**
     * The agent could not be used: tell the person, write the reason, and put the engine back to the terminal. When an agent process of this
     * workspace still lives, the engine stays as it is: a terminal agent next to it would be a second agent.
     */
    private function fail(string $reason): void
    {
        $this->status = 'failed';
        $this->say("\n" . $reason . "\n");
        $this->killChildNow();
        $this->finished = true;
        // The record says "failed" only after the stray check: a switch that reads "failed" may start the terminal agent at once.
        $clean = $this->waitForNoStray();
        if ($clean) AcpBridgeProcess::updateRecord($this->workspaceId, ['status' => 'failed', 'reason' => $reason, 'updated' => $this->now()]);
        if (!$clean) {
            $this->status = 'down';
            $this->bridgeExit = 4;
            $this->say("\n" . self::STRAY_REASON . "\n");
            AcpBridgeProcess::updateRecord($this->workspaceId, ['status' => 'down', 'reason' => self::STRAY_REASON, 'child' => null, 'updated' => $this->now()]);
            $this->closeSocket();
            return;
        }
        // The next start of this workspace runs the terminal agent on the same conversation.
        ChatEngineService::writeEngine($this->workspaceId, 'terminal', $this->conversationId);
        $this->bridgeExit = 3;
        $this->closeSocket();
    }

    /** The bridge stays alive and answers the socket, but it runs no agent. */
    private function goDown(string $reason, string $message): void
    {
        $this->status = 'down';
        AcpBridgeProcess::updateRecord($this->workspaceId, ['status' => 'down', 'reason' => $reason, 'child' => null, 'updated' => $this->now()]);
        $this->say($message);
        $this->statusLine('Stopped');
    }

    private function waitForNoStray(): bool
    {
        $deadline = microtime(true) + $this->strayWaitSeconds;
        $own = [(int)getmypid()];
        do {
            $found = $this->strayCheck !== null ? ($this->strayCheck)($this->workspaceId, $own) : AcpBridgeProcess::strayAgents($this->workspaceId, $own);
            if ($found === []) return true;
            if (microtime(true) >= $deadline) break;
            usleep(500000);
        } while (true);
        return false;
    }

    private function killChildNow(): void
    {
        $this->stopChildProcess(0.2, 2.0);
    }

    /**
     * End the agent that this bridge started: close its input, wait, SIGTERM to its process group, wait, SIGKILL to the group. It uses its own
     * process handle and its own group, so no cmdline check is needed. The members of the group go with it. Never waits for ever.
     */
    private function stopChildProcess(float $closeWait, float $termWait): void
    {
        if (isset($this->pipes[0]) && is_resource($this->pipes[0])) @fclose($this->pipes[0]);
        if (is_resource($this->proc)) {
            if (!$this->waitExit($closeWait)) {
                $this->signalChild(self::SIGTERM);
                if (!$this->waitExit($termWait)) {
                    $this->signalChild(self::SIGKILL);
                    $this->waitExit(2.0);
                }
            }
        }
        // The members of the group that outlived the agent.
        if ($this->grouped && $this->childPid > 1) $this->signalGroupOnly(self::SIGKILL);
        foreach ($this->pipes as $pipe) if (is_resource($pipe)) @fclose($pipe);
        $this->pipes = [];
        if (is_resource($this->proc) && empty(proc_get_status($this->proc)['running'])) @proc_close($this->proc);
        $this->proc = null;
        $this->client = null;
        $this->childPid = 0;
    }

    private function waitExit(float $seconds): bool
    {
        $deadline = microtime(true) + $seconds;
        do {
            if (!is_resource($this->proc) || empty(proc_get_status($this->proc)['running'])) return true;
            usleep(50000);
        } while (microtime(true) < $deadline);
        return !is_resource($this->proc) || empty(proc_get_status($this->proc)['running']);
    }

    private function signalChild(int $signal): void
    {
        if ($this->grouped && $this->childPid > 1 && function_exists('posix_kill')) {
            @posix_kill(-$this->childPid, $signal);
            return;
        }
        if (is_resource($this->proc)) @proc_terminate($this->proc, $signal);
    }

    private function signalGroupOnly(int $signal): void
    {
        if (function_exists('posix_kill')) @posix_kill(-$this->childPid, $signal);
    }

    private static function setsidPath(): ?string
    {
        foreach (['/usr/bin/setsid', '/bin/setsid', '/usr/local/bin/setsid'] as $path) if (is_executable($path)) return $path;
        return null;
    }

    // ---- crash recovery ----

    private function childGone(): bool
    {
        if ($this->broken) return true;
        if (!is_resource($this->proc)) return true;
        $info = proc_get_status($this->proc);
        if (!$info['running']) {
            $this->childExit = (int)$info['exitcode'];
            return true;
        }
        return $this->client !== null && $this->client->eof();
    }

    /** A write to the agent failed or a pass threw: the agent counts as crashed. The next pass starts the recovery. */
    private function pipeBroken(): void
    {
        $this->broken = true;
    }

    private function handleCrash(): void
    {
        $code = $this->broken ? -1 : $this->childExit;
        AcpJournal::append($this->workspaceId, ['t' => 'exit', 'code' => $code, 'ts' => $this->now()]);
        if ($this->promptRpc !== null) AcpJournal::append($this->workspaceId, ['t' => 'turn', 'state' => 'uncertain', 'ts' => $this->now()]);
        $this->promptRpc = null;
        $this->promptSince = null;
        $this->permissions = [];
        foreach ($this->cancelWaiters as $waiter) $this->reply($waiter['sock'], ['result' => 'sent']);
        $this->cancelWaiters = [];
        $this->killChildNow();
        $this->broken = false;
        $this->say("\nThe chat agent stopped (exit code $code). It starts again.\n");

        // Never a second agent: a process of this workspace that still lives keeps the bridge down.
        if (!$this->waitForNoStray()) {
            $this->goDown(self::STRAY_REASON, "\n" . self::STRAY_REASON . "\n");
            return;
        }
        $decision = AcpBridgeProcess::restartDecision($this->restartTimes, $this->now());
        $this->restartTimes = $decision['times'];
        AcpBridgeProcess::updateRecord($this->workspaceId, ['restarts' => $this->restartTimes, 'child' => null, 'updated' => $this->now()]);
        if (!$decision['allowed']) {
            $this->goDown('restarts', "The chat agent stopped 3 times. Switch to Terminal, or restart the workspace.\n");
            return;
        }
        $this->status = 'loading';
        sleep(self::RESTART_DELAY_SECONDS);
        $reason = $this->launchAndLoad();
        if ($reason !== '') {
            // A load that fails after a crash is a crash too: it counts toward the limit on the next pass.
            $this->childExit = -1;
            $this->broken = true;
            $this->say("\n" . $reason . "\n");
            $this->killChildNow();
        }
    }

    // ---- the loop body ----

    private function serve(float $timeout): void
    {
        $read = [];
        $childOut = $this->pipes[1] ?? null;
        if ($this->status !== 'down' && is_resource($childOut)) $read[] = $childOut;
        if (is_resource($this->server)) $read[] = $this->server;
        if ($read === []) { usleep((int)($timeout * 1000000)); return; }
        $write = $except = [];
        $sec = (int)floor($timeout);
        $ready = @stream_select($read, $write, $except, $sec, (int)(($timeout - $sec) * 1000000));
        if ($ready === false || $ready === 0) {
            if ($this->client !== null && $this->status !== 'down') $this->takeAgentMessages(0.0);
            return;
        }
        foreach ($read as $stream) {
            if ($stream === $this->server) $this->acceptRequest();
            elseif ($this->client !== null) $this->takeAgentMessages(0.0);
        }
    }

    private function takeAgentMessages(float $timeout): void
    {
        if ($this->client === null) return;
        foreach ($this->client->poll($timeout) as $message) $this->handleAgentMessageSafely($message);
    }

    /** @param array<string,mixed> $message */
    private function handleAgentMessageSafely(array $message): void
    {
        try {
            $this->handleAgentMessage($message);
        } catch (\Throwable $e) {
            $this->pipeBroken();
        }
    }

    /** @param array<string,mixed> $message */
    private function handleAgentMessage(array $message): void
    {
        if (isset($message['_error'])) return;
        $method = $message['method'] ?? null;
        $id = $message['id'] ?? null;
        if (is_string($method)) {
            if ($method === 'session/update' && is_array($message['params'] ?? null) && $this->mapper !== null) {
                foreach ($this->mapper->map($message['params']) as $record) $this->journal($record);
                return;
            }
            if ($method === 'session/request_permission' && $id !== null && is_array($message['params'] ?? null)) {
                $this->holdPermission($id, $message['params']);
                return;
            }
            if ($id !== null && $this->client !== null) {
                // No file system, no terminal, nothing else: the agent uses its own tools in its own process.
                $this->client->respondError($id, -32601, 'The plugin does not offer this method.');
            }
            return;
        }
        if ($id !== null && $id === $this->promptRpc) $this->endTurn($message);
    }

    /** @param array<string,mixed> $record */
    private function journal(array $record): void
    {
        AcpJournal::append($this->workspaceId, $record);
    }

    /** @param int|string $rpcId @param array<string,mixed> $params */
    private function holdPermission($rpcId, array $params): void
    {
        if (count($this->permissions) >= self::MAX_PERMISSIONS) {
            if ($this->client !== null) $this->client->respond($rpcId, ['outcome' => ['outcome' => 'cancelled']]);
            return;
        }
        $call = is_array($params['toolCall'] ?? null) ? $params['toolCall'] : [];
        $options = [];
        foreach (is_array($params['options'] ?? null) ? $params['options'] : [] as $option) {
            if (!is_array($option) || !is_string($option['optionId'] ?? null) || !is_string($option['name'] ?? null) || !is_string($option['kind'] ?? null)) continue;
            $options[] = ['optionId' => substr($option['optionId'], 0, 100), 'name' => self::oneLine($option['name'], 60), 'kind' => substr($option['kind'], 0, 30)];
            if (count($options) >= 8) break;
        }
        $title = is_string($call['title'] ?? null) ? self::oneLine($call['title'], 120) : '';
        $token = bin2hex(random_bytes(16));
        $this->permissions[$token] = [
            'rpc' => $rpcId,
            'title' => $title !== '' ? $title : 'The agent asks for permission',
            'detail' => 'The agent asks to use a tool. Choose what it may do.',
            'options' => $options,
        ];
        $this->statusLine('Waiting for your answer in chat');
    }

    /** @param array<string,mixed> $message the answer to session/prompt */
    private function endTurn(array $message): void
    {
        $stop = is_array($message['result'] ?? null) ? (string)($message['result']['stopReason'] ?? '') : '';
        if ($this->mapper !== null) foreach ($this->mapper->flush() as $record) $this->journal($record);
        $this->journal(['t' => 'turn', 'state' => isset($message['error']) ? 'error' : 'end', 'stop' => $stop, 'ts' => $this->now()]);
        $this->promptRpc = null;
        $this->promptSince = null;
        $this->permissions = [];
        foreach ($this->cancelWaiters as $waiter) $this->reply($waiter['sock'], ['result' => $stop === 'cancelled' ? 'stopped' : 'sent']);
        $this->cancelWaiters = [];
        $this->statusLine('Ready');
    }

    private function expireCancelWaiters(): void
    {
        $left = [];
        foreach ($this->cancelWaiters as $waiter) {
            if (microtime(true) >= $waiter['deadline']) $this->reply($waiter['sock'], ['result' => 'sent']);
            else $left[] = $waiter;
        }
        $this->cancelWaiters = $left;
    }

    /** The person turned permission answers Off while a question waits: the bridge cancels it, with no browser read needed. */
    private function checkPermissionSetting(): void
    {
        if ($this->permissions === [] || $this->permissionAllowed === null) return;
        $now = microtime(true);
        if ($now < $this->nextPermissionCheck) return;
        $this->nextPermissionCheck = $now + $this->permissionCheckSeconds;
        try {
            $allowed = (bool)($this->permissionAllowed)();
        } catch (\Throwable $e) {
            $allowed = true;
        }
        if (!$allowed) $this->cancelPermissions();
    }

    // ---- the socket ----

    private function openSocket(): bool
    {
        if (!AcpBridgeProcess::ensureSocketDir()) return false;
        $path = AcpBridgeProcess::socketPath($this->workspaceId);
        if (strlen($path) > 107) return false;
        if (is_link($path)) return false;
        if (file_exists($path)) @unlink($path);
        $old = umask(0177);
        $server = @stream_socket_server('unix://' . $path, $errno, $error);
        umask($old);
        if (!is_resource($server)) return false;
        @chmod($path, 0600);
        stream_set_blocking($server, false);
        $this->server = $server;
        return true;
    }

    private function closeSocket(): void
    {
        if (is_resource($this->server)) @fclose($this->server);
        $this->server = null;
        $path = AcpBridgeProcess::socketPath($this->workspaceId);
        if (!is_link($path) && file_exists($path)) @unlink($path);
    }

    private function acceptRequest(): void
    {
        if (!is_resource($this->server)) return;
        $sock = @stream_socket_accept($this->server, 0);
        if (!is_resource($sock)) return;
        stream_set_timeout($sock, 1);
        $line = @fgets($sock, self::MAX_REQUEST_BYTES);
        $request = is_string($line) ? json_decode($line, true) : null;
        if (!is_array($request)) {
            $this->reply($sock, ['status' => 'error', 'message' => 'The request is not valid.']);
            return;
        }
        // A request whose caller has stopped waiting is dropped: a prompt that was answered "uncertain" is never sent later.
        if (AcpBridgeProcess::expired($request, microtime(true))) {
            $this->reply($sock, ['status' => 'error', 'result' => 'expired', 'message' => 'The request came too late.']);
            return;
        }
        try {
            $answer = $this->dispatch($request, $sock);
        } catch (\Throwable $e) {
            $this->pipeBroken();
            $answer = ['status' => 'error', 'result' => 'unavailable', 'message' => 'The chat agent is not available now. It starts again.'];
        }
        if ($answer !== null) $this->reply($sock, $answer);
    }

    /**
     * @param array<string,mixed> $request
     * @param resource $sock
     * @return ?array<string,mixed> null when the answer comes later (a cancel waits for the end of the turn)
     */
    private function dispatch(array $request, $sock): ?array
    {
        $op = (string)($request['op'] ?? '');
        switch ($op) {
            case 'state':
                return [
                    'state' => $this->permissions !== [] ? 'waiting' : ($this->promptRpc !== null ? 'working' : 'ready'),
                    'since' => $this->promptSince, 'bridge' => $this->status, 'conversationId' => $this->conversationId,
                    'permissions' => count($this->permissions),
                ];
            case 'prompt':
                return $this->submitPrompt($request);
            case 'cancel':
                if ((string)($request['conversationId'] ?? $this->conversationId) !== $this->conversationId) return ['result' => 'unavailable'];
                if ($this->promptRpc === null || $this->client === null) return ['result' => 'not_running'];
                $this->cancelPermissions();
                try {
                    $this->client->notify('session/cancel', ['sessionId' => $this->conversationId]);
                } catch (\Throwable $e) {
                    $this->pipeBroken();
                    return ['result' => 'unavailable'];
                }
                $this->cancelWaiters[] = ['sock' => $sock, 'deadline' => microtime(true) + self::CANCEL_WAIT_SECONDS];
                return null;
            case 'permissions':
                $list = [];
                foreach ($this->permissions as $token => $p) $list[] = ['token' => $token, 'title' => $p['title'], 'detail' => $p['detail'], 'options' => $p['options']];
                return ['status' => 'ok', 'requests' => $list];
            case 'answer':
                return $this->answerPermission($request);
            case 'cancelAll':
                return ['status' => 'ok', 'cancelled' => $this->cancelPermissions()];
        }
        return ['status' => 'error', 'message' => 'The request is not known.'];
    }

    /** @param array<string,mixed> $request @return array<string,mixed> */
    private function submitPrompt(array $request): array
    {
        $text = is_string($request['text'] ?? null) ? (string)$request['text'] : '';
        if ($text === '' || $this->client === null) return ['result' => 'not_ready', 'reason' => 'bad-request'];
        if ((string)($request['conversationId'] ?? '') !== $this->conversationId) return ['result' => 'blocked', 'reason' => 'conversation-changed'];
        if ($this->status !== 'ready' || $this->promptRpc !== null) return ['result' => 'not_ready', 'reason' => 'agent-busy'];
        try {
            $this->promptRpc = $this->client->request('session/prompt', ['sessionId' => $this->conversationId, 'prompt' => [['type' => 'text', 'text' => $text]]]);
        } catch (\Throwable $e) {
            $this->pipeBroken();
            return ['result' => 'not_ready', 'reason' => 'agent-busy'];
        }
        $this->promptSince = $this->now();
        $this->promptCount++;
        // The prompt is part of the conversation the page shows.
        $this->journal(['t' => 'message', 'id' => 'p' . $this->now() . '-' . $this->promptCount, 'role' => 'user', 'text' => $text, 'ts' => $this->now()]);
        $this->journal(['t' => 'turn', 'state' => 'start', 'ts' => $this->now()]);
        $this->statusLine('Working');
        return ['result' => 'submitted'];
    }

    /** @param array<string,mixed> $request @return array<string,mixed> */
    private function answerPermission(array $request): array
    {
        $token = is_string($request['token'] ?? null) ? (string)$request['token'] : '';
        $stale = ['status' => 'error', 'message' => 'This permission request is no longer open. Refresh the chat.'];
        if (!isset($this->permissions[$token]) || $this->client === null) return $stale;
        $outcome = is_array($request['outcome'] ?? null) ? $request['outcome'] : [];
        $entry = $this->permissions[$token];
        if (($outcome['outcome'] ?? '') === 'selected') {
            $chosen = null;
            foreach ($entry['options'] as $option) {
                // Only a non-persistent choice leaves chat: an "always" option is never answered from here.
                if ($option['optionId'] === ($outcome['optionId'] ?? null) && in_array($option['kind'], ['allow_once', 'reject_once'], true)) $chosen = $option;
            }
            if ($chosen === null) return ['status' => 'error', 'message' => 'That permission answer is not valid. Refresh the chat.'];
            $answer = ['outcome' => 'selected', 'optionId' => $chosen['optionId']];
        } elseif (($outcome['outcome'] ?? '') === 'cancelled') {
            $answer = ['outcome' => 'cancelled'];
        } else {
            return ['status' => 'error', 'message' => 'That permission answer is not valid. Refresh the chat.'];
        }
        unset($this->permissions[$token]);
        try {
            $this->client->respond($entry['rpc'], ['outcome' => $answer]);
        } catch (\Throwable $e) {
            $this->pipeBroken();
            return ['status' => 'error', 'message' => 'The chat agent is not available now. It starts again.'];
        }
        $this->statusLine($this->permissions === [] ? 'Working' : 'Waiting for your answer in chat');
        return ['status' => 'ok', 'resolved' => true];
    }

    /** Answer every waiting question with "cancelled". Returns how many. */
    private function cancelPermissions(): int
    {
        $n = 0;
        foreach ($this->permissions as $entry) {
            if ($this->client !== null) {
                try { $this->client->respond($entry['rpc'], ['outcome' => ['outcome' => 'cancelled']]); } catch (\Throwable $e) { $this->pipeBroken(); continue; }
            }
            $n++;
        }
        $this->permissions = [];
        if ($n > 0) $this->statusLine($this->promptRpc !== null ? 'Working' : 'Ready');
        return $n;
    }

    /** @param resource $sock @param array<string,mixed> $answer */
    private function reply($sock, array $answer): void
    {
        if (!is_resource($sock)) return;
        @fwrite($sock, json_encode($answer, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE) . "\n");
        @fclose($sock);
    }

    // ---- small helpers ----

    private function flushMapper(): void
    {
        if ($this->mapper === null) return;
        foreach ($this->mapper->flush() as $record) $this->journal($record);
    }

    /** @return array{pid:int,start:string}|null */
    private function identityOf(int $pid): ?array
    {
        $identity = CodexRemoteProcess::identity($pid);
        return $identity === null ? null : ['pid' => $pid, 'start' => $identity['start']];
    }

    private function say(string $text): void
    {
        if (is_resource($this->out)) @fwrite($this->out, $text);
    }

    /** One status line under the fixed notice. */
    private function statusLine(string $text): void
    {
        if ($text === $this->lastStatusLine) return;
        $this->lastStatusLine = $text;
        $this->say("\r\033[2K" . $text);
    }

    private static function oneLine(string $text, int $max): string
    {
        $text = trim((string)preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $text));
        return mb_strlen($text) > $max ? mb_substr($text, 0, $max - 1) . "\u{2026}" : $text;
    }
}
