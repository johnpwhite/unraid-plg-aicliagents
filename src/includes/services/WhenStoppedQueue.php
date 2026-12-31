<?php
declare(strict_types=1);

/**
 * <module_context>
 *     <name>WhenStoppedQueue</name>
 *     <description>Tasks that wait until a workspace, every workspace of an agent, or every workspace of a home has stopped
 *     (docs/specs/WORK_WHEN_STOPPED.md, Forgejo #1600). The list is on the boot disk, so it survives a restart. While a task runs, a mark in
 *     memory holds the start of the workspaces that it needs stopped.</description>
 *     <dependencies>FileLock, AtomicWriteService, SecretPaths, TerminalService (what runs now), UtilityService (the worker), LogService</dependencies>
 *     <constraints>It closes a workspace only after a person approved it in the tray (startRestart). A mark counts only while its worker lives. The kinds are fixed in code (RUNNERS): no caller can name a program.</constraints>
 * </module_context>
 */

namespace AICliAgents\Services;

final class WhenStoppedQueue
{
    public const WAITS = ['workspace', 'agent', 'home'];
    /** kind => the class whose static run(array $task, int $deadline): array{result:string,message:string} does the work. */
    public const RUNNERS = [HistoryShrinkTask::KIND => 'HistoryShrinkTask', HistoryShrinkTask::KIND_CODEX => 'HistoryShrinkTask'];
    /** The kinds that look at stopAsked() while they work, so a person can start a workspace at once (Q7). */
    public const CAN_STOP = [HistoryShrinkTask::KIND_CODEX];
    /** After "Start now" the same task does not start again for so long: the workspace must come first. */
    private const PAUSE_SECONDS = 600;
    /** A task that failed this often leaves the list. */
    public const MAX_FAILURES = 3;
    /** The longest time of one run, in seconds. The workspaces wait for it. */
    public const RUN_SECONDS = 300;
    /** A mark never holds a start for longer than this, also when a worker hangs: a person must always get their workspace back. */
    private const HOLD_MAX_SECONDS = 900;
    /** So long a new mark counts without a live worker. */
    private const STARTING_SECONDS = 15;
    private const MAX_TASKS = 100;
    private const LOCK_SECONDS = 3.0;
    /** The person is asked when a task waited so long, and again so long after the last question. */
    public const ASK_AFTER_SECONDS = 86400;
    public const ASK_AGAIN_SECONDS = 604800;
    /** Setting S2: what the plugin may do when an agent never stops. */
    public const ASK = ['ask', 'never', 'night'];
    /** "At night" is from this hour to before that one, local time. */
    private const NIGHT_FROM = 3;
    private const NIGHT_TO = 6;
    /** With S1 Off, no task starts for so long after a start of the server. */
    private const FIRST_SECONDS = 900;
    /** The name of the approval in the tray. No agent tool has this name: only the plugin itself asks. */
    public const ASK_TOOL = 'aicli_restart_for_tasks';

    /** @var ?callable():list<array{id:string,agentId:string,user:string}> test seam: the sessions that run now */
    public static $sessionsForTests = null;
    /** @var ?callable(string):bool test seam: start the worker of a task */
    public static $launchForTests = null;
    /** @var ?callable(int):bool test seam: does this process live, and is it a worker of the queue? */
    public static $aliveForTests = null;
    /** @var ?array<string,callable> test seam: kind => the work */
    public static ?array $runnersForTests = null;
    /** @var ?callable(string):void test seam: close the workspaces of this agent and record them */
    public static $closeForTests = null;
    /** @var ?callable(string):void test seam: start the recorded workspaces again */
    public static $relaunchForTests = null;
    /** @var ?callable(string,string):bool test seam: does this workspace (agent, id) work now? */
    public static $busyForTests = null;
    /** @var ?array<string,string> test seam: workspace id => its own choice for S2 */
    public static ?array $choicesForTests = null;
    public static ?int $uptimeForTests = null;
    public static ?string $fileForTests = null;
    public static ?string $holdDirForTests = null;

    /**
     * Add a task, or renew the one with the same kind and key.
     *
     * @param array{type:string,id:string} $wait
     * @param array<string,mixed> $payload plain values for the work: no secret, it is a file on the boot disk
     * @return array{status:string,message:string,id?:string,renewed?:bool}
     */
    public static function add(string $kind, string $key, string $title, array $wait, array $payload, string $by, int $usefulUntil = 0, ?int $now = null): array
    {
        $now = $now ?? time();
        if (!isset(self::runners()[$kind])) return self::error('The plugin does not know this kind of task.');
        $type = (string)($wait['type'] ?? ''); $id = (string)($wait['id'] ?? '');
        if (!in_array($type, self::WAITS, true) || preg_match('/^[A-Za-z0-9][A-Za-z0-9_.-]{0,63}$/D', $id) !== 1) return self::error('Say which workspace, agent or home the task waits for.');
        $title = trim((string)preg_replace('/[\x00-\x1F\x7F]+/', ' ', $title));
        if ($key === '' || strlen($key) > 200 || $title === '' || mb_strlen($title) > 160) return self::error('The task needs a name.');
        return self::change(static function (array &$tasks) use ($kind, $key, $title, $type, $id, $payload, $by, $usefulUntil, $now): array {
            foreach ($tasks as &$task) {
                if ($task['kind'] !== $kind || $task['key'] !== $key) continue;
                if ($task['state'] === 'running' && self::holdLives($task['wait'])) return ['status' => 'ok', 'message' => 'This task runs now.', 'id' => $task['id'], 'renewed' => false];
                $task = ['title' => $title, 'wait' => ['type' => $type, 'id' => $id], 'payload' => $payload, 'until' => $usefulUntil, 'failures' => 0, 'last' => ''] + $task;
                return ['status' => 'ok', 'message' => 'This task waited already.', 'id' => $task['id'], 'renewed' => true, '_save' => true];
            }
            unset($task);
            if (count($tasks) >= self::MAX_TASKS) return self::error('Too many tasks wait. Remove some in the Activity tray.');
            $new = ['id' => 'w' . bin2hex(random_bytes(6)), 'kind' => $kind, 'key' => $key, 'title' => $title, 'wait' => ['type' => $type, 'id' => $id],
                'payload' => $payload, 'by' => $by, 'added' => $now, 'until' => $usefulUntil, 'state' => 'waiting', 'failures' => 0, 'last' => ''];
            $tasks[] = $new;
            return ['status' => 'ok', 'message' => 'The task waits.', 'id' => $new['id'], 'renewed' => false, '_save' => true];
        });
    }

    /** @return list<array<string,mixed>> */
    public static function tasks(): array
    {
        return self::read();
    }

    /** A task that runs cannot be removed: it stops at its own safe point. */
    public static function remove(string $id): bool
    {
        $r = self::change(static function (array &$tasks) use ($id): array {
            foreach ($tasks as $i => $task) {
                if ($task['id'] !== $id) continue;
                if ($task['state'] === 'running' && self::holdLives($task['wait'])) return self::error('This task runs now.');
                array_splice($tasks, $i, 1);
                return ['status' => 'ok', 'message' => 'removed', '_save' => true];
            }
            return self::error('This task is gone.');
        });
        return $r['status'] === 'ok';
    }

    /**
     * Which task holds the start of this workspace now? Null: none.
     * @return ?array{id:string,title:string,since:int,canStop:bool}
     */
    public static function heldBy(string $workspaceId, string $agentId, string $user): ?array
    {
        foreach ([['workspace', $workspaceId], ['agent', $agentId], ['home', $user === '' ? 'root' : $user]] as [$type, $id]) {
            $wait = ['type' => $type, 'id' => $id];
            $hold = self::holdLives($wait) ? self::readHold($wait) : null;
            if ($hold !== null) return ['id' => (string)$hold['task'], 'title' => (string)$hold['title'], 'since' => (int)$hold['since'], 'canStop' => in_array((string)($hold['kind'] ?? ''), self::CAN_STOP, true)];
        }
        return null;
    }

    /** A person wants this workspace now: the task that holds it stops at its next safe point (Q7). */
    public static function startNow(string $workspaceId, string $agentId, string $user): bool
    {
        $hold = self::heldBy($workspaceId, $agentId, $user);
        if ($hold === null || !$hold['canStop']) return false;
        return AtomicWriteService::writeJson(self::stopPath($hold['id']), ['at' => time()]);
    }

    /** @param array<string,mixed> $task */
    public static function stopAsked(array $task): bool
    {
        clearstatcache(true, self::stopPath((string)($task['id'] ?? '')));
        return is_file(self::stopPath((string)($task['id'] ?? '')));
    }

    private static function stopPath(string $id): string
    {
        return (self::$holdDirForTests ?? SecretPaths::stateRoot()) . '/when-stopped-stop-' . (string)preg_replace('/[^a-z0-9]/', '', $id) . '.json';
    }

    /**
     * Start the tasks whose workspaces have stopped. One task at a time for the same agent, home or workspace.
     * @return array<string,string> task id => started|waiting|busy
     */
    public static function processReady(?int $now = null): array
    {
        $now = $now ?? time();
        $out = [];
        $tasks = self::read();
        if ($tasks === []) { self::showInTray([]); return $out; }
        if (self::setting('when_stopped_first', '1') === '0' && self::serverJustStarted()) return $out;
        foreach (array_unique(array_map(static fn(array $t): string => $t['wait']['type'] === 'agent' ? $t['wait']['id'] : '', $tasks)) as $agentId) {
            // A restart that a person approved was cut off: go on with it, so the closed workspaces come back.
            $mark = $agentId === '' ? null : self::readRestart($agentId);
            if ($mark !== null && !self::alive((int)$mark['pid']) && $now - (int)$mark['since'] > self::STARTING_SECONDS) self::startRestart($agentId, $now);
        }
        $sessions = self::sessions();
        $taken = [];
        foreach ($tasks as $task) {
            $target = $task['wait']['type'] . '/' . $task['wait']['id'];
            if ($task['until'] > 0 && $task['until'] < $now) { self::remove($task['id']); continue; }
            if ((int)($task['notBefore'] ?? 0) > $now) { $out[$task['id']] = 'waiting'; continue; }
            if (isset($taken[$target]) || self::holdLives($task['wait'])) { $out[$task['id']] = 'busy'; continue; }
            if (self::blockers($task['wait'], $sessions) !== []) { $out[$task['id']] = 'waiting'; continue; }
            // The mark first, then the second look: a workspace that starts now is either refused by the mark or seen here.
            if (!self::writeHold($task, (int)getmypid(), $now)) { $out[$task['id']] = 'busy'; continue; }
            if (self::blockers($task['wait'], self::sessions()) !== [] || !self::launch($task['id'])) {
                self::dropHold($task['wait']);
                $out[$task['id']] = 'waiting';
                continue;
            }
            $taken[$target] = true;
            $out[$task['id']] = 'started';
        }
        self::atNight($now, $sessions);
        self::askPerson($now, $sessions);
        self::showInTray($sessions);
        return $out;
    }

    /** @return array<string,non-empty-list<array<string,mixed>>> */
    private static function waitingByAgent(): array
    {
        $groups = [];
        foreach (self::read() as $task) if ($task['wait']['type'] === 'agent' && $task['state'] === 'waiting') $groups[$task['wait']['id']][] = $task;
        return $groups;
    }

    /**
     * The strictest choice of these workspaces: never, then ask, then night. Each has its own choice, or the server value.
     * @param list<string> $ids
     */
    private static function choice(array $ids): string
    {
        $server = self::setting('when_stopped_ask', 'ask');
        $own = self::$choicesForTests;
        if ($own === null) {
            $own = [];
            foreach ((array)(ConfigService::getWorkspaces()['sessions'] ?? []) as $w) if (is_array($w)) $own[(string)($w['id'] ?? '')] = (string)(WorkspaceOverrides::of($w)['waitingTasks'] ?? '');
        }
        $all = array_map(static fn(string $id): string => in_array($own[$id] ?? '', self::ASK, true) ? $own[$id] : $server, $ids);
        foreach (['never', 'ask'] as $strict) if (in_array($strict, $all, true)) return $strict;
        return $all !== [] && array_unique($all) === ['night'] ? 'night' : 'ask';
    }

    /**
     * Setting S2 "At night, when idle": close, do the tasks, open again, with no question. Only when no workspace of the agent works, and once in a night.
     * @param list<array{id:string,agentId:string,user:string}> $sessions
     */
    private static function atNight(int $now, array $sessions): void
    {
        $hour = (int)date('G', $now);
        if ($hour < self::NIGHT_FROM || $hour >= self::NIGHT_TO) return;
        foreach (self::waitingByAgent() as $agentId => $tasks) {
            $agentId = (string)$agentId;
            $open = self::blockers(['type' => 'agent', 'id' => $agentId], $sessions);
            if ($open === [] || self::choice($open) !== 'night' || self::readRestart($agentId) !== null) continue;
            // A task that a person put off, or whose pause is not over, would not run: then nothing closes.
            if (array_filter($tasks, static fn(array $t): bool => (int)($t['notBefore'] ?? 0) <= $now) === []) continue;
            $stamp = (self::$holdDirForTests ?? SecretPaths::stateRoot()) . '/when-stopped-night-' . (string)preg_replace('/[^A-Za-z0-9_.-]/', '', $agentId);
            if (trim((string)@file_get_contents($stamp)) === date('Y-m-d', $now)) continue;
            foreach ($open as $id) if (self::busy($agentId, $id)) continue 2;
            if (@file_put_contents($stamp, date('Y-m-d', $now)) === false) continue;
            LogService::log('Idle workspaces of ' . $agentId . ' restart for waiting tasks: ' . implode(', ', $open), LogService::LOG_INFO, 'WhenStoppedQueue');
            self::startRestart($agentId, $now);
        }
    }

    /** Every doubt counts as work: an agent that works, a command in the background, or a screen that changed in the last minute. */
    private static function busy(string $agentId, string $id): bool
    {
        if (self::$busyForTests !== null) return (bool)(self::$busyForTests)($agentId, $id);
        try {
            return TmuxService::sessionBusy($agentId, $id)['busy'] || \AICliAgents\Handlers\AgentHandler::busyBeforeUpgradeClose([['id' => $id]], $agentId) !== [];
        } catch (\Throwable $e) {
            return true;
        }
    }

    /**
     * One Activity row for the tasks that wait for the same agent, home or workspace (Q10). The row is written only when its words change, so a
     * row that a person dismissed stays away.
     * @param list<array{id:string,agentId:string,user:string}> $sessions
     */
    public static function showInTray(array $sessions): void
    {
        $file = (self::$holdDirForTests ?? SecretPaths::stateRoot()) . '/when-stopped-rows.json';
        $old = json_decode((string)@file_get_contents($file), true);
        $old = is_array($old) ? $old : [];
        $groups = $new = [];
        foreach (self::read() as $task) if ($task['state'] === 'waiting') $groups[$task['wait']['type'] . '_' . $task['wait']['id']][] = $task;
        foreach ($groups as $target => $tasks) {
            $wait = $tasks[0]['wait'];
            $row = self::row($tasks, self::nameOf($wait), array_map(static fn(string $id): string => ConfigService::workspaceName($id), self::blockers($wait, $sessions)));
            $new[$target] = md5((string)json_encode($row));
            if (($old[$target] ?? '') === $new[$target]) continue;
            $op = 'when_stopped_' . $target;
            ActivityService::register($op, 'storage', $row['label'], ['meta' => ['group' => 'maintenance', 'cancel' => 'none', 'waitingTasks' => $row['tasks'], 'waitingFor' => $wait['type'], 'waitingNames' => $row['names']]]);
            ActivityService::wait($op, $row['step'], 0);
        }
        // The tasks ran or were removed: the row goes.
        foreach (array_diff_key($old, $new) as $target => $x) ActivityService::dismiss('when_stopped_' . $target);
        if ($new !== $old) AtomicWriteService::writeJson($file, $new);
    }

    /**
     * PURE: the words of the row.
     * @param non-empty-list<array<string,mixed>> $tasks
     * @param list<string> $open the names of the workspaces that still run
     * @return array{label:string,step:string,tasks:list<array{id:string,title:string}>,names:string}
     */
    public static function row(array $tasks, string $name, array $open): array
    {
        $n = count($tasks);
        $titles = array_map(static fn(array $t): string => rtrim((string)$t['title'], '.'), $tasks);
        return [
            'label' => ($n === 1 ? 'A task waits' : "$n tasks wait") . " until $name has stopped",
            'step' => implode('; ', $titles) . '.' . ($open === [] ? '' : ' Still open: ' . implode(', ', $open) . '.'),
            'tasks' => array_map(static fn(array $t, string $title): array => ['id' => (string)$t['id'], 'title' => $title], $tasks, $titles),
            'names' => implode(', ', $open),
        ];
    }

    /** @param array{type:string,id:string} $wait */
    private static function nameOf(array $wait): string
    {
        if ($wait['type'] === 'agent') return (string)(AgentRegistry::getRegistry()[$wait['id']]['name'] ?? $wait['id']);
        return $wait['type'] === 'home' ? 'every workspace of ' . $wait['id'] : ConfigService::workspaceName($wait['id']);
    }

    /**
     * Setting S2 "Ask me": a task waits for a day because its agent never stops. One question per agent, in the Activity tray.
     * @param list<array{id:string,agentId:string,user:string}> $sessions
     */
    private static function askPerson(int $now, array $sessions): void
    {
        foreach (self::waitingByAgent() as $agentId => $tasks) {
            $agentId = (string)$agentId;
            $open = self::blockers(['type' => 'agent', 'id' => $agentId], $sessions);
            if ($open === [] || self::choice($open) !== 'ask' || $now - min(array_column($tasks, 'added')) < self::ASK_AFTER_SECONDS) continue;
            if ($now - max(array_map(static fn(array $t): int => (int)($t['asked'] ?? 0), $tasks)) < self::ASK_AGAIN_SECONDS) continue;
            $opId = 'when_stopped_ask_' . $agentId;
            if ((ActivityService::get($opId)['status'] ?? '') === ActivityService::STATUS_PENDING_APPROVAL) continue;
            $name = (string)(AgentRegistry::getRegistry()[$agentId]['name'] ?? $agentId);
            $text = self::question($name, $tasks, count($open), $now);
            ActivityService::propose($opId, self::ASK_TOOL, $text['statement'], ['agentId' => $agentId], [], ['label' => $text['label']]);
            foreach ($tasks as $task) self::patch($task['id'], ['asked' => $now]);
        }
    }

    /**
     * PURE: the words of the question.
     * @param non-empty-list<array<string,mixed>> $tasks
     * @return array{label:string,statement:string}
     */
    public static function question(string $agentName, array $tasks, int $open, int $now): array
    {
        $one = count($tasks) === 1;
        $days = max(1, intdiv($now - (int)min(array_column($tasks, 'added')), 86400));
        $list = implode('; ', array_map(static fn(array $t): string => rtrim((string)$t['title'], '.'), $tasks));
        return [
            'label' => 'Restart the ' . ($open === 1 ? "$agentName workspace" : "$open $agentName workspaces") . ' for ' . ($one ? 'a waiting task' : count($tasks) . ' waiting tasks') . '?',
            'statement' => ($one ? 'This task waits' : 'These tasks wait') . ' since ' . ($days === 1 ? 'one day' : "$days days") . " until $agentName has stopped: $list. "
                . 'Approve closes ' . ($open === 1 ? 'the workspace' : 'the workspaces') . ', does the ' . ($one ? 'task' : 'tasks') . ' (five minutes at most) and opens '
                . ($open === 1 ? 'it' : 'them') . ' again with the same conversation. An agent that works is stopped and told to continue. Reject changes nothing: the plugin asks again in a week.',
        ];
    }

    /** S1 Off: this soon after a start of the server the workspaces go first. */
    private static function serverJustStarted(): bool
    {
        $up = self::$uptimeForTests ?? (int)(float)@file_get_contents('/proc/uptime');
        return $up > 0 && $up < self::FIRST_SECONDS;
    }

    private static function setting(string $key, string $default): string
    {
        try { return (string)(ConfigService::getConfig()[$key] ?? $default); } catch (\Throwable $e) { return $default; }
    }

    /** A person approved the restart: start the worker for it. @return array{status:string,message:string} */
    public static function startRestart(string $agentId, ?int $now = null): array
    {
        $waits = array_filter(self::read(), static fn(array $t): bool => $t['wait'] === ['type' => 'agent', 'id' => $agentId]);
        if ($waits === []) { @unlink(self::restartPath($agentId)); return self::error('No task waits for this agent any more. Nothing was closed.'); }
        if (!AtomicWriteService::writeJson(self::restartPath($agentId), ['pid' => 0, 'since' => $now ?? time()])) return self::error('The restart could not be started. Nothing was closed.');
        self::launch('restart ' . $agentId);
        return ['status' => 'ok', 'message' => 'The workspaces restart now.'];
    }

    /** The worker of a restart: close, do the tasks, open again. The workspaces come back whatever happens to the tasks. */
    public static function restartFor(string $agentId): void
    {
        if (self::readRestart($agentId) === null) return;
        AtomicWriteService::writeJson(self::restartPath($agentId), ['pid' => (int)getmypid(), 'since' => time()]);
        try {
            self::$closeForTests !== null ? (self::$closeForTests)($agentId) : UpgradeRelaunchService::closeAgentSetForConvert($agentId);
            $end = time() + self::RUN_SECONDS;
            foreach (self::read() as $task) {
                if ($task['wait'] === ['type' => 'agent', 'id' => $agentId] && time() < $end) self::runTask($task['id']);
            }
        } catch (\Throwable $e) {
            LogService::log("The waiting tasks for $agentId stopped: " . $e->getMessage(), LogService::LOG_ERROR, 'WhenStoppedQueue');
        } finally {
            self::$relaunchForTests !== null ? (self::$relaunchForTests)($agentId) : UpgradeRelaunchService::relaunchConvertSet($agentId, null, null, null, null, null, null, null, 'waiting_task_relaunch');
            @unlink(self::restartPath($agentId));
        }
    }

    private static function restartPath(string $agentId): string
    {
        return (self::$holdDirForTests ?? SecretPaths::stateRoot()) . '/when-stopped-restart-' . (string)preg_replace('/[^A-Za-z0-9_.-]/', '', $agentId) . '.json';
    }

    /** @return ?array{pid:int,since:int} */
    private static function readRestart(string $agentId): ?array
    {
        $d = is_file(self::restartPath($agentId)) ? json_decode((string)@file_get_contents(self::restartPath($agentId)), true) : null;
        return is_array($d) && isset($d['pid'], $d['since']) ? ['pid' => (int)$d['pid'], 'since' => (int)$d['since']] : null;
    }

    /** The worker: does one task and says how it ended. @return 'done'|'again'|'failed'|'gone' */
    public static function runTask(string $id, ?int $now = null): string
    {
        $now = $now ?? time();
        $task = null;
        foreach (self::read() as $t) if ($t['id'] === $id) $task = $t;
        if ($task === null) return 'gone';
        self::writeHold($task, (int)getmypid(), $now);
        try {
            if (self::blockers($task['wait'], self::sessions()) !== []) return 'again';
            self::patch($id, ['state' => 'running']);
            $run = self::runners()[$task['kind']] ?? null;
            $r = $run === null ? ['result' => 'failed', 'message' => 'This version of the plugin does not know the task.'] : $run($task, $now + self::RUN_SECONDS);
            $result = in_array($r['result'] ?? '', ['done', 'again', 'failed'], true) ? (string)$r['result'] : 'failed';
            $message = (string)($r['message'] ?? '');
        } catch (\Throwable $e) {
            $result = 'failed';
            $message = $e->getMessage();
        } finally {
            $stopped = self::stopAsked($task);
            @unlink(self::stopPath($id));
            self::dropHold($task['wait']);
        }
        if ($result === 'done') { self::remove($id); return 'done'; }
        $failures = (int)$task['failures'] + ($result === 'failed' ? 1 : 0);
        self::patch($id, ['state' => 'waiting', 'failures' => $failures, 'last' => mb_substr($message, 0, 300)] + ($stopped ? ['notBefore' => time() + self::PAUSE_SECONDS] : []));
        if ($failures >= self::MAX_FAILURES) {
            self::remove($id);
            LogService::log("A waiting task failed $failures times and was removed: {$task['title']} ($message)", LogService::LOG_ERROR, 'WhenStoppedQueue');
        }
        return $result;
    }

    /**
     * PURE: the sessions that this wait still needs stopped.
     * @param array{type:string,id:string} $wait
     * @param list<array{id:string,agentId:string,user:string}> $sessions
     * @return list<string> their ids
     */
    public static function blockers(array $wait, array $sessions): array
    {
        $ids = [];
        foreach ($sessions as $s) {
            $user = (string)($s['user'] ?? '') === '' ? 'root' : (string)$s['user'];
            $hit = match ($wait['type']) {
                'workspace' => (string)$s['id'] === $wait['id'],
                'agent' => (string)$s['agentId'] === $wait['id'],
                default => $user === $wait['id'],
            };
            if ($hit) $ids[] = (string)$s['id'];
        }
        return $ids;
    }

    /** @return array<string,callable> */
    private static function runners(): array
    {
        if (self::$runnersForTests !== null) return self::$runnersForTests;
        return array_map(static fn(string $class): callable => [__NAMESPACE__ . '\\' . $class, 'run'], self::RUNNERS);
    }

    /** @return list<array{id:string,agentId:string,user:string}> */
    private static function sessions(): array
    {
        return self::$sessionsForTests !== null ? (self::$sessionsForTests)() : TerminalService::listRunningSessions();
    }

    private static function launch(string $id): bool
    {
        if (self::$launchForTests !== null) return (bool)(self::$launchForTests)($id);
        UtilityService::execBg('env -u AICLI_SESSION_ID /usr/bin/php ' . escapeshellarg(dirname(__DIR__, 2) . '/scripts/when-stopped-worker.php') . ' ' . implode(' ', array_map('escapeshellarg', explode(' ', $id))));
        return true;
    }

    private static function alive(int $pid): bool
    {
        if (self::$aliveForTests !== null) return (bool)(self::$aliveForTests)($pid);
        if ($pid < 2) return false;
        $cmd = (string)@file_get_contents("/proc/$pid/cmdline");
        return $cmd !== '' && ($pid === (int)getmypid() || str_contains($cmd, 'when-stopped-worker.php') || str_contains($cmd, 'WhenStoppedQueue'));
    }

    // ---- the mark in memory ----

    /** @param array{type:string,id:string} $wait */
    private static function holdPath(array $wait): string
    {
        return (self::$holdDirForTests ?? SecretPaths::stateRoot()) . '/when-stopped-' . $wait['type'] . '-' . $wait['id'] . '.json';
    }

    /** @param array{type:string,id:string} $wait @return ?array<string,mixed> */
    private static function readHold(array $wait): ?array
    {
        if ($wait['id'] === '' || preg_match('/^[A-Za-z0-9][A-Za-z0-9_.-]{0,63}$/D', $wait['id']) !== 1) return null;
        $file = self::holdPath($wait);
        if (!is_file($file)) return null;
        $d = json_decode((string)@file_get_contents($file), true);
        return is_array($d) && isset($d['pid'], $d['task'], $d['title'], $d['since']) ? $d : null;
    }

    /** @param array{type:string,id:string} $wait */
    private static function holdLives(array $wait): bool
    {
        $h = self::readHold($wait);
        // A new mark belongs to a worker that is about to start: the process that made the mark can be gone already.
        if ($h === null || time() - (int)$h['since'] > self::HOLD_MAX_SECONDS) return false;
        return (self::alive((int)$h['pid']) || time() - (int)$h['since'] < self::STARTING_SECONDS);
    }

    /** @param array<string,mixed> $task */
    private static function writeHold(array $task, int $pid, int $now): bool
    {
        return AtomicWriteService::writeJson(self::holdPath($task['wait']), ['task' => $task['id'], 'kind' => $task['kind'], 'title' => $task['title'], 'pid' => $pid, 'since' => $now]);
    }

    /** @param array{type:string,id:string} $wait */
    private static function dropHold(array $wait): void
    {
        @unlink(self::holdPath($wait));
    }

    // ---- the list on the boot disk ----

    private static function file(): string
    {
        return self::$fileForTests ?? SecretPaths::flashRoot() . '/state/when-stopped.json';
    }

    /** @return list<array<string,mixed>> */
    private static function read(): array
    {
        $d = json_decode((string)@file_get_contents(self::file()), true);
        $out = [];
        foreach ((array)(is_array($d) ? ($d['tasks'] ?? []) : []) as $t) {
            if (is_array($t) && is_string($t['id'] ?? null) && is_string($t['kind'] ?? null) && in_array($t['wait']['type'] ?? '', self::WAITS, true) && is_string($t['wait']['id'] ?? null)) {
                $out[] = $t + ['key' => '', 'title' => 'Task', 'payload' => [], 'by' => '', 'added' => 0, 'until' => 0, 'state' => 'waiting', 'failures' => 0, 'last' => ''];
            }
        }
        return $out;
    }

    /** @param array<string,mixed> $fields */
    private static function patch(string $id, array $fields): void
    {
        self::change(static function (array &$tasks) use ($id, $fields): array {
            foreach ($tasks as &$t) if ($t['id'] === $id) { $t = $fields + $t; return ['status' => 'ok', 'message' => '', '_save' => true]; }
            return ['status' => 'ok', 'message' => ''];
        });
    }

    /** @param callable(array<int,array<string,mixed>>&):array<string,mixed> $fn @return array<string,mixed> */
    private static function change(callable $fn): array
    {
        $file = self::file();
        if (!is_dir(dirname($file)) && !@mkdir(dirname($file), 0755, true) && !is_dir(dirname($file))) return self::error('The list of waiting tasks could not be written.');
        $busy = false;
        $r = FileLock::run((self::$holdDirForTests ?? SecretPaths::stateRoot()) . '/when-stopped.lock', self::LOCK_SECONDS, static function () use ($fn, $file): array {
            $tasks = self::read();
            $r = $fn($tasks);
            if (($r['_save'] ?? false) === true && !AtomicWriteService::writeJson($file, ['format' => 1, 'tasks' => array_values($tasks)])) return self::error('The list of waiting tasks could not be written.');
            unset($r['_save']);
            return $r;
        }, $busy);
        return is_array($r) ? $r : self::error('The list of waiting tasks is busy. Try again.');
    }

    /** @return array{status:string,message:string} */
    private static function error(string $message): array
    {
        return ['status' => 'error', 'message' => $message];
    }
}
