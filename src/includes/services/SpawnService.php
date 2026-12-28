<?php
/**
 * <module_context>
 *     <name>SpawnService</name>
 *     <description>An agent starts a sub-agent workspace, gives it a task, watches it and closes it
 *     (docs/specs/AGENT_SPAWN_WORKSPACE.md, issue #673). This service holds every rule of the four
 *     tools aicli_spawn_workspace, aicli_start_workspace, aicli_stop_workspace and aicli_finish_task,
 *     including reports from script-run workspaces (docs/specs/AGENT_RUN_ENTRY_POINT.md, issue #745),
 *     the parent's answer to a sub-agent's permission prompt (R13), the close of a sub-agent (R14, R17), the
 *     confirm text for a person who closes a sub-agent (R16) and the supervisor sweep that closes a sub-agent
 *     after its report. AdminService exposes thin methods that call this class; AdminMcpTools wraps their
 *     answers.</description>
 *     <dependencies>ConfigService, ArgsService, AgentLaunchProfile, AgentRegistry, AutoLaunchSuppression,
 *     ProcessManager, TerminalService, TerminalHandler, TmuxService, QuotaDetectionService,
 *     ValidationService, AgentRelayService, ActivityService, EventLedger, RedactionService, SecretPaths</dependencies>
 *     <constraints>Static methods only. Every method returns an array: the payload, or ['error' => sentence]
 *     when it refused and changed nothing (the AdminService convention). The rules here are TOOL-SURFACE
 *     rules (spec section "Which rules are only tool-surface rules"): every agent runs as root, so
 *     `createdBy` is a label the plugin writes, not a proof. A refusal comes BEFORE any side effect. The
 *     class never runs git push, merge or reset, and never deletes a file it did not make. All paths and
 *     processes have a test seam (the public static properties below), so a unit test never reaches the
 *     live store, a live tmux or a live git repository.</constraints>
 * </module_context>
 */

namespace AICliAgents\Services;

class SpawnService
{
    /** The folder inside the sub-agent's workspace folder that holds the task files. */
    public const TASK_DIR = '.aicli-task';

    /** The fixed first line the plugin gives a sub-agent. The caller never writes it (spec R22). */
    public const FIRST_LINE = 'Your task is in .aicli-task/TASK.md. Read it, do it, then report as its last part says (aicli_finish_task).';

    /**
     * #969: the end of every sub-agent TASK.md. An agent that has no aicli-admin MCP tool (admin tools off, no MCP
     * projection, or an agent with no MCP support) still reports through the command that aicli-shell.sh exports
     * into every workspace. Without it the report never comes and auto-close never runs.
     */
    public const REPORT_RULES = "\n---\nReport (written by the plugin):\n"
        . "- When the task is over, report ONCE, with the result done, failed or blocked and a short summary.\n"
        . "- If you have the tool aicli_finish_task, use it.\n"
        . "- If you do not have that tool, run this in your shell:\n"
        . "  \"\$AICLI_ADMIN_COMMAND\" finish-task done \"<one-line summary>\"\n"
        . "  (use failed or blocked in place of done when that is the result).\n";

    public const MAX_TASK_CHARS = 16000;
    public const MAX_SUMMARY_CHARS = 2000;
    public const MAX_TITLE_CHARS = 80;
    /** One spawn for each caller in this many seconds. */
    public const SPAWN_GAP_SECONDS = 10;
    /** One answer to a sub-agent prompt for each sub-agent in this many seconds. */
    public const ANSWER_GAP_SECONDS = 2;
    /** The longest the spawn call waits for the pane of an agent without a prompt flag to be ready. */
    public const PANE_WAIT_SECONDS = 30;
    /** #1288: the longest wait for the OpenCode 2 footer to show the chosen model before the task is typed. */
    public const MODEL_WAIT_SECONDS = 30;
    /** #1288: with no known display name, the footer must stay unchanged for this many seconds. */
    public const MODEL_STABLE_SECONDS = 3;
    /** #1341: the same for a workspace with no model of its own when the footer does not name the global model. */
    public const MODEL_SOFT_SECONDS = 10;
    /** @var string|null #1288: the footer text when the last typeFirstLine() refused to type because the model was wrong; null otherwise. */
    public static ?string $modelRefused = null;
    /** @var callable|null fn(string $id): ?array{model:string,names:list<string>}. Replaces the lookup of the model an OpenCode 2 helper should show. */
    public static $opencode2Expect = null;
    /** A reported sub-agent or script run closes only after this many seconds, so its last reply can finish. */
    public const CLOSE_AFTER_REPORT_SECONDS = 5;

    /** #1185: a reported auto-close sub-agent with no close_pending mark is closed after this many seconds; a wait longer than this is said once on the ledger. */
    public const CLOSE_GRACE_NO_MARK_SECONDS = 120;
    /** The longest per-spawn time limit, in minutes (one day). */
    public const MAX_MINUTES_LIMIT = 1440;

    /** Defaults of the five settings. The values are the strings the .cfg file stores. */
    public const SETTING_DEFAULTS = [
        'spawn_enabled' => '0',
        'spawn_max_children' => '8',
        'spawn_max_total' => '16',
        'spawn_max_per_agent' => '8',
        'spawn_allow_unattended' => '0',
        'spawn_close_wait_minutes' => '10',
        // #1185: the hard limit. A reported sub-agent that is still open after this many minutes is closed anyway.
        'spawn_close_force_minutes' => '15',
        // SETTINGS_2026_11.md S3, S11: time limit (0 = none), what happens at the limit, allowed agent kinds ('' = all), nested sub-agents.
        'spawn_max_minutes' => '0',
        'spawn_on_timeout' => 'notify',
        'spawn_allowed_agents' => '',
        'spawn_allow_nested' => '0',
        // HELPER_COMMAND_APPROVAL_LEVEL.md (#1393): how much a parent may send its sub-agents as a command without asking.
        'spawn_command_level' => 'safe',
    ];

    /** Pane reasons (PaneInputRules ids) that mean "the agent waits for an answer to a question". */
    public const PROMPT_REASONS = ['option-selector', 'selector-cursor', 'menu-nav-hint', 'yes-no', 'do-you-want', 'proceed', 'opencode-permission'];

    /** Answers that reject. Never typed with Enter: Enter takes the highlighted option, which is "Allow once" (#900). */
    public const REJECT_WORDS = ['reject', 'deny', 'cancel', 'esc', 'escape'];
    /** Also a reject on the OpenCode permission box, where a typed word does nothing. */
    public const REJECT_WORDS_BOX = ['no', 'n'];
    /** Allow-once answers on the OpenCode permission box. */
    public const ALLOW_ONCE_WORDS_BOX = ['1', 'y', 'yes', 'ok', 'once', 'allow', 'allow once'];

    /** A prompt that shows one of these is never answered by a parent (spec R13): a person decides. */
    public const PROMPT_DENY_PATTERNS = [
        '/\bgit\s+push\b/i', '/--force\b/i', '/\bgit\s+reset\s+--hard\b/i', '/\/boot(\/|\s|$)/', '/\/tmp\/unraid-aicliagents/',
        '/workspaces\.json/', '/\baicli_[a-z_]+/', '/admin-agent|relay-agent/i', '/\b(ssh|scp|rsync)\s/i',
        '/\brm\s+-[a-z]*r/i', '/curl\b.*-X\s*(POST|PUT|PATCH|DELETE)/i',
    ];

    // ---- Test seams. Every one is null in production. ----

    /** @var array<string,mixed>|null Config values that replace the real config. */
    public static ?array $configForTests = null;
    /** @var callable|null fn(string $agentId): bool. Replaces the "is this agent installed" check. */
    public static $installedProbe = null;
    /** @var array<int,string>|null Replaces the allowed base folders of ValidationService::validatePath(). */
    public static ?array $allowedBases = null;
    /** @var array<int,string>|null Replaces the folders that a spawn may never use. */
    public static ?array $blockedPrefixes = null;
    /** @var callable|null fn(array $argv, string $cwd): array{rc:int,out:string}. Replaces every git call. */
    public static $gitRunner = null;
    /** @var callable|null fn(string $id, string $path, string $agentId, string $chatId): array. Replaces TerminalService::startTerminal(). */
    public static $startRunner = null;
    /** @var callable|null fn(string $id): string ('reuse'|'orphan'|'start'). Replaces TerminalService::liveBridgeState() (#1195). */
    public static $bridgeStateProbe = null;
    /** @var callable|null fn(string $id, string $agentId, string $path): array. Replaces the graceful close. */
    public static $closeRunner = null;
    /** @var callable|null fn(string $id): void. #1185: replaces the stop of what still runs under a force-closed sub-agent (descendants, ttyd, tmux). */
    public static $forceStopper = null;
    /** @var callable|null fn(string $id): void. #1185: replaces BackgroundJobService::workspaceClosed() in a forced close. */
    public static $jobsClosedNotifier = null;
    /** @var callable|null fn(string $agentId, string $id): array{ready:bool,reason:string}. Replaces the pane gate. */
    public static $paneGate = null;
    /** @var callable|null fn(string $agentId, string $id): string. Replaces the pane capture. */
    public static $paneCapture = null;
    /** @var callable|null fn(string $agentId, string $id, string $text, bool $enter): array. Replaces the pane typer. */
    public static $paneTyper = null;
    /** @var callable|null fn(string $agentId, string $id, string $key): array. Replaces the single key press (Enter or Escape). */
    public static $paneKeyer = null;
    /** @var callable|null fn(int $milliseconds): void. Replaces the wait between two pane checks. */
    public static $sleeper = null;
    /** @var callable|null fn(): int. Replaces time(). */
    public static $now = null;
    /** Replaces the time when this server started (epoch seconds). */
    public static ?int $bootTimeForTests = null;
    /** @var string|null Replaces the folder of the gap markers. */
    public static ?string $rateDir = null;
    /** @var callable|null fn(string $sender, string $recipient, string $text): array. Replaces the Relay message to the parent. */
    public static $parentNotifier = null;
    /** @var callable|null fn(string $agentId): ?array. Replaces QuotaDetectionService::activeLimit(). */
    public static $quotaProbe = null;
    /** @var int|null Replaces PANE_WAIT_SECONDS. */
    public static ?int $paneWaitSeconds = null;
    /** @var callable|null fn(string $agentId, string $id, string $action, string $arg): array. #1388: replaces one step of the model switch (list, text, key). */
    public static $modelSwitchSender = null;
    /** @var callable|null fn(string $id, string $text): bool. #1388: replaces the hold queue for a first line that the usage limit held. */
    public static $heldQueue = null;
    /** @var array<string,mixed>|null #1388: the refusal of the usage-limit hold when the last typeFirstLine() was held, else null. */
    public static ?array $heldRefused = null;

    /**
     * The two seams that decide which agent and which folder a start may use. They count only under PHPUnit (the
     * bootstrap defines AICLI_TEST_TMP). In production a stray value is ignored (security review of #745).
     *
     * @return callable|null
     */
    public static function installedProbe()
    {
        return defined('AICLI_TEST_TMP') ? self::$installedProbe : null;
    }

    /** @return array<int,string>|null */
    public static function allowedBases(): ?array
    {
        return defined('AICLI_TEST_TMP') ? self::$allowedBases : null;
    }

    // ======================================================================
    // Settings and identity
    // ======================================================================

    /** The five settings, with defaults filled in. @return array<string,string> */
    public static function settings(): array
    {
        $config = self::$configForTests;
        if ($config === null) {
            try {
                $config = \function_exists('getAICliConfig') ? getAICliConfig() : ConfigService::getConfig();
            } catch (\Throwable $e) {
                $config = [];
            }
        }
        $out = [];
        foreach (self::SETTING_DEFAULTS as $key => $default) {
            $value = $config[$key] ?? $default;
            $out[$key] = is_scalar($value) ? (string)$value : $default;
        }
        return $out;
    }

    /** True when a person turned the four sub-agent tools on. Compared with '1', never a truthy cast. */
    public static function enabled(): bool
    {
        return self::settings()['spawn_enabled'] === '1';
    }

    public static function disabledMessage(): string
    {
        return 'Sub-agent workspaces are turned off. A person turns them on in Settings, Sub-agent workspaces, "Let agents start sub-agent workspaces".';
    }

    private static function cap(string $key): int
    {
        $d = (int)self::SETTING_DEFAULTS[$key];
        $v = self::settings()[$key];
        return preg_match('/^\d{1,3}$/D', $v) === 1 && (int)$v > 0 ? (int)$v : $d;
    }

    /** SETTINGS_2026_11.md S3: the server time limit for sub-agents in minutes, 0 = none. */
    public static function serverMaxMinutes(): int
    {
        $v = self::settings()['spawn_max_minutes'];
        return preg_match('/^\d{1,4}$/D', $v) === 1 && (int)$v >= 1 && (int)$v <= self::MAX_MINUTES_LIMIT ? (int)$v : 0;
    }

    /** SETTINGS_2026_11.md S3: notify (default), stop or close. */
    public static function timeoutAction(): string
    {
        $v = self::settings()['spawn_on_timeout'];
        return in_array($v, ['stop', 'close'], true) ? $v : 'notify';
    }

    /**
     * #984: the longest a reported sub-agent waits for its pane to look idle, in seconds. After it, the sweep closes the
     * sub-agent anyway. The server default is the setting `spawn_close_wait_minutes` (1 to 120, default 10).
     */
    public static function closeWaitSeconds(): int
    {
        return self::cap('spawn_close_wait_minutes') * 60;
    }

    /**
     * #1185: the hard limit, in seconds. A reported auto-close sub-agent that is still open this long after its report is
     * closed anyway, also when its pane looks busy or a close failed. The server setting is `spawn_close_force_minutes`
     * (1 to 120, default 15).
     */
    public static function forceCloseSeconds(): int
    {
        // The hard limit never undercuts the close wait setting (#984): the longer of the two applies.
        return max(self::cap('spawn_close_force_minutes'), self::cap('spawn_close_wait_minutes')) * 60;
    }

    /** The workspace id of the caller, checked against the process tree (CallerIdentity, #991). '' means a person's shell or a remote client. */
    public static function callerId(): string
    {
        return CallerIdentity::sessionId();
    }

    /** When this server started, or 0 when that is not known. */
    private static function bootTime(): int
    {
        if (self::$bootTimeForTests !== null) return self::$bootTimeForTests;
        $up = (float)strtok((string)@file_get_contents('/proc/uptime'), ' ');
        return $up > 0 ? (int)(time() - $up) : 0;
    }

    private static function now(): int
    {
        return self::$now !== null ? (int)(self::$now)() : time();
    }

    /** @return array<string,mixed>|null One saved workspace record, or null. */
    public static function findRecord(string $id): ?array
    {
        if ($id === '') return null;
        foreach ((ConfigService::getWorkspaces()['sessions'] ?? []) as $w) {
            if (is_array($w) && (string)($w['id'] ?? '') === $id) return $w;
        }
        return null;
    }

    /** True when the record is a sub-agent workspace that the spawn tool made. */
    public static function isHelper(?array $record): bool
    {
        return $record !== null && (!empty($record['spawned']) || is_array($record['spawn'] ?? null));
    }

    /**
     * WORKSPACE_REPARENT.md R14: the ONE rule for "this workspace has a parent". True for a sub-agent of the spawn tool
     * and for a workspace that another workspace created as a child (`createdBy` is a workspace id). The drawer nests
     * by the same rule (ui-build/src/lib/drawerTree.ts parentIdOf). A workspace with a parent cannot create a workspace
     * or start a sub-agent, so the tree has one level only.
     */
    public static function hasParent(?array $record): bool
    {
        if ($record === null) return false;
        if (self::isHelper($record)) return true;
        $by = (string)($record['createdBy'] ?? '');
        return $by !== '' && $by !== 'human';
    }

    /**
     * Who is calling, for the spawn tool. Decision 6: a sub-agent cannot start another sub-agent. R19 and the
     * spec table: a call with no workspace behind it (a remote client) is refused in this version.
     *
     * @return array{id:string,record:array<string,mixed>}|array{error:string}
     */
    public static function spawnCaller(): array
    {
        $id = self::callerId();
        if ($id === '') {
            return ['error' => 'A sub-agent workspace can be started only from inside a workspace. A call with no workspace behind it is refused.'];
        }
        $record = self::findRecord($id);
        if ($record === null) {
            return ['error' => "This session ('$id') is not a known workspace, so it cannot start a sub-agent. Use a workspace from aicli_list_workspaces."];
        }
        if (self::hasParent($record) && !self::nestedAllowedFor($record)) {
            return ['error' => 'A sub-agent workspace cannot start another sub-agent workspace. Only a workspace that a person opened may do that. This workspace has a parent: ask a person to make it a top-level workspace, or ask its parent to start the sub-agent.'];
        }
        return ['id' => $id, 'record' => $record];
    }

    /**
     * SETTINGS_2026_11.md V5: with the setting "Let a sub-agent start its own sub-agents" On, a sub-agent of a top-level
     * workspace may start sub-agents, one more level and no more. A sub-agent whose parent is a sub-agent itself still may not.
     * @param array<string,mixed> $record
     */
    public static function nestedAllowedFor(array $record): bool
    {
        if (self::settings()['spawn_allow_nested'] !== '1') return false;
        $parentId = (string)(is_array($record['spawn'] ?? null) ? ($record['spawn']['parent'] ?? '') : '');
        if ($parentId === '') $parentId = (string)($record['createdBy'] ?? '');
        if ($parentId === '' || $parentId === 'human') return false;
        $parent = self::findRecord($parentId);
        return $parent !== null && !self::hasParent($parent);
    }

    /**
     * Decision 2: only the workspace that created a workspace (`createdBy`), or a person, may stop
     * it. (A start is open to any caller since #542.) A call with no workspace behind it is a person's shell. Null means allowed; else the refusal.
     *
     * @param array<string,mixed> $record
     */
    public static function refuseUnlessCreator(array $record): ?string
    {
        $caller = self::callerId();
        if ($caller === '') return null;
        if ((string)($record['createdBy'] ?? '') === $caller) return null;
        // #1291: a top-level workspace that an agent made (create-and-start, create) keeps `createdBy` human, because
        // `createdBy` is the parent tie (drawer nesting, close powers, helper rules). `createdVia` is server-owned and
        // names the maker. The maker may stop it. This grants no more than stop: delete, input, prompt answers and
        // every setting still need a person or the parent tie.
        if ((string)($record['createdVia'] ?? '') === $caller) return null;
        $name = (string)($record['name'] ?? $record['id'] ?? 'that workspace');
        return "Only the workspace that created '$name', or a person, may stop it.";
    }

    // ======================================================================
    // Small sub-agents: text, paths, gaps, git, events
    // ======================================================================

    /** The text with secrets replaced, cut to $max characters. '' when the redaction cannot run (fail closed). */
    public static function safeText(string $text, int $max): string
    {
        $text = trim($text);
        if ($text === '') return '';
        try {
            if (!class_exists('\\AICliAgents\\Services\\RedactionService')) return '';
            $text = RedactionService::redact($text, RedactionService::loadKnownSecrets());
        } catch (\Throwable $e) {
            return '';
        }
        return function_exists('mb_substr') ? mb_substr($text, 0, $max) : substr($text, 0, $max);
    }

    private static function length(string $text): int
    {
        return function_exists('mb_strlen') ? mb_strlen($text) : strlen($text);
    }

    /** The first line of the task, cut short, as the title of the task. */
    public static function titleFromTask(string $task): string
    {
        $first = trim((string)strtok(trim($task), "\n"));
        $first = (string)preg_replace('/^#+\s*/', '', $first);
        return function_exists('mb_substr') ? mb_substr($first, 0, self::MAX_TITLE_CHARS) : substr($first, 0, self::MAX_TITLE_CHARS);
    }

    /**
     * One call per $key in $seconds. Returns true and touches the marker when the call may go on. Same idea
     * as AdminService::sendInputGateOpen(): the marker's mtime is the time of the last allowed call.
     */
    private static function gapOpen(string $key, int $seconds): bool
    {
        $dir = self::$rateDir ?? SecretPaths::stateRoot() . '/spawn-rate';
        if (!is_dir($dir)) @mkdir($dir, 0777, true);
        $file = $dir . '/.last-' . preg_replace('/[^A-Za-z0-9_-]/', '_', $key);
        $now = self::now();
        $last = @filemtime($file);
        if ($last !== false && ($now - $last) < $seconds) return false;
        @touch($file, $now);
        return true;
    }

    /** @return array<int,string> Folders that a sub-agent may never use as its workspace folder. */
    private static function blockedPrefixes(): array
    {
        if (self::$blockedPrefixes !== null) return self::$blockedPrefixes;
        // One list with the extra allowed folders (ValidationService::refusedTrees): the system trees and the plugin's own folders.
        return ValidationService::refusedTrees();
    }

    /**
     * The one folder block of a helper (sub-agent). SpawnService and the admin tools (create as a child, move a helper) use it.
     * @return string|null The plain refusal, or null when a helper may use the real folder.
     */
    public static function blockedFolderError(string $resolved, string $subject): ?string
    {
        if (!self::pathIsBlocked($resolved)) return null;
        return "$subject is a system folder, the boot disk or one of the plugin's own folders. A sub-agent workspace can never use it.";
    }

    private static function pathIsBlocked(string $path): bool
    {
        // The live state roots (the plugin's flash and RAM folders), resolved through links (#675).
        if (self::$blockedPrefixes === null && SecretPaths::isUnderLiveRoot($path)) return true;
        foreach (self::blockedPrefixes() as $prefix) {
            $prefix = rtrim($prefix, '/');
            if ($prefix === '') continue;
            if ($path === $prefix || strpos($path, $prefix . '/') === 0) return true;
        }
        return false;
    }

    /**
     * A folder for a sub-agent: the same rule as the Manager's folder picker (ValidationService), and a folder
     * that exists, can be read, and is not a live state folder (spec section 8, path rules).
     *
     * @return array{path:string}|array{error:string}
     */
    private static function resolveFolder(string $path, string $what): array
    {
        $resolved = ValidationService::validatePath($path, self::allowedBases());
        if ($resolved === false || !is_dir($resolved) || !is_readable($resolved)) {
            return ['error' => "$what '$path' does not resolve to an existing, readable folder inside an allowed location."];
        }
        $blocked = self::blockedFolderError($resolved, "$what '$path'");
        if ($blocked !== null) return ['error' => $blocked];
        return ['path' => $resolved];
    }

    /**
     * Run one git command without a shell. The array form means no argument is ever parsed by a shell.
     *
     * @param array<int,string> $argv The arguments after `git`.
     * @return array{rc:int,out:string}
     */
    private static function git(array $argv, string $cwd = '/'): array
    {
        if (self::$gitRunner !== null) return (self::$gitRunner)($argv, $cwd);
        $cmd = array_merge(['git'], $argv);
        $proc = @proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $cwd, ['GIT_TERMINAL_PROMPT' => '0', 'PATH' => (string)(getenv('PATH') ?: '/usr/bin:/bin'), 'HOME' => (string)(getenv('HOME') ?: '/root')]);
        if (!is_resource($proc)) return ['rc' => 127, 'out' => ''];
        $out = (string)stream_get_contents($pipes[1]);
        stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        return ['rc' => proc_close($proc), 'out' => $out];
    }

    /** One ledger event. Best effort: a missing ledger (a unit test) or a fault never changes the result. */
    private static function emit(string $kind, array $subject, string $summary, array $data = []): void
    {
        if (!class_exists('\\AICliAgents\\Services\\EventLedger')) return;
        try {
            EventLedger::append($kind, $subject, $summary, $data);
        } catch (\Throwable $e) {
            // Best effort.
        }
    }

    /** The kind of a helper notice (the tray groups by it). */
    public const NOTICE_CLOSED = 'closed';
    public const NOTICE_LIMIT = 'limit';
    public const NOTICE_MOVED = 'moved';
    /** #1325: a notice that asks the person to act (for example a task that was not sent). Never hidden, never grouped. */
    public const NOTICE_ACTION = 'action';

    /**
     * One Activity tray record that names the parent (R15). Used by the paths that no tool call starts, for
     * example the supervisor sweep that closes a sub-agent. A tool call gets its tray record from
     * AdminMcpTools::recordChangeAudit(), so a tool path never calls this (one notice for each step).
     *
     * #1313: the caller names the kind ($kind, a NOTICE_ constant), never the title. Notices of the kinds closed and moved for one parent
     * share ONE row with a count ("12 sub-agents closed") and the helper names. A notice of the kind limit is a problem and keeps its
     * own row for each helper. A notice with no kind keeps its own row too.
     */
    public static function notify(string $title, string $detail, string $workspaceId = '', string $parentWorkspaceId = '', string $kind = '', string $name = '', string $noun = 'sub-agent'): void
    {
        $noun = $noun === 'workspace' ? 'workspace' : 'sub-agent';   // the two nouns never share a row
        try {
            $problem = $kind === self::NOTICE_LIMIT;   // NOTICE_TRAY_SETTINGS.md: "Only problems" keeps a helper that passed its limit.
            $meta = [
                'tool' => 'aicli_spawn_workspace', 'kind' => 'record', 'workspaceId' => $workspaceId,
                // NOTICE_TRAY_SETTINGS.md: a closed helper has no record any more, so the row names its parent for the tray settings.
                'parentWorkspaceId' => $parentWorkspaceId,
                'problem' => $problem,
                'by' => ['agentName' => 'The plugin', 'workspaceName' => ''],
                // The ledger event of this call keeps the whole title and detail, whatever the row shows.
                'thisCall' => ['title' => $title, 'detail' => $detail],
            ];
            if ($kind === self::NOTICE_ACTION) {
                // #1325: the person must act, so no tray setting hides it.
                $meta['never'] = true;
                $meta['needsYou'] = true;
                $meta['problem'] = true;
            }
            if (!in_array($kind, [self::NOTICE_CLOSED, self::NOTICE_MOVED], true)) {
                $opId = 'spawn_notice_' . bin2hex(random_bytes(4));
                ActivityService::register($opId, 'admin', $title, ['meta' => $meta]);
                ActivityService::finish($opId, $detail);
                return;
            }
            // A close is keyed by noun and parent. A move is keyed by the NEW parent; a promotion has no parent, so all promotions share one key.
            $key = $kind === self::NOTICE_MOVED
                ? ($parentWorkspaceId !== '' ? $parentWorkspaceId : 'person')
                : ($parentWorkspaceId !== '' ? $parentWorkspaceId : $workspaceId);
            $opId = 'spawn_notice_' . $kind . '_' . ($kind === self::NOTICE_CLOSED ? TrayGrouping::part($noun) . '_' : '') . TrayGrouping::part($key);
            $helperName = $name !== '' ? $name : $title;
            $kept = strpos($detail, 'worktree is kept') !== false;
            TrayGrouping::within($opId, TrayGrouping::WINDOW_SECONDS, function (array $g) use ($opId, $kind, $noun, $title, $detail, $meta, $helperName, $kept): void {
                $label = $title;
                if ($g['count'] > 1) {
                    // The helpers of the row, newest first, with the note that a worktree is kept (like the pages of a Notebook batch row).
                    $list = is_array($g['prior']['meta']['helpers'] ?? null) ? $g['prior']['meta']['helpers'] : [];
                    array_unshift($list, ['name' => $helperName, 'kept' => $kept]);
                    $meta['helpers'] = array_slice($list, 0, 20);
                    $label = $g['count'] . ' ' . ($kind === self::NOTICE_CLOSED ? $noun . 's closed' : 'workspaces changed place');
                    $names = array_map(static fn($h) => (string)($h['name'] ?? ''), $meta['helpers']);
                    $detail = implode(', ', array_slice($names, 0, 3));
                    if ($g['count'] > 3) $detail .= ' and ' . ($g['count'] - 3) . ' more';
                    $keptNames = array_values(array_filter(array_map(static fn($h) => !empty($h['kept']) ? (string)($h['name'] ?? '') : '', $meta['helpers'])));
                    if ($keptNames !== []) {
                        $detail .= ' · the worktree is kept for ' . implode(', ', array_slice($keptNames, 0, 3)) . (count($keptNames) > 3 ? ' and ' . (count($keptNames) - 3) . ' more' : '');
                    }
                } else {
                    $meta['helpers'] = [['name' => $helperName, 'kept' => $kept]];
                }
                ActivityService::register($opId, 'admin', $label, ['meta' => $meta + TrayGrouping::stamp($g['count'], $g['now'])]);
                ActivityService::finish($opId, $detail);
            });
        } catch (\Throwable $e) {
            // Best effort.
        }
    }

    // ======================================================================
    // Workspace records
    // ======================================================================

    /**
     * Save one workspace record after $change edited it. Starts from the stored record, so no field is lost.
     * The merge writer keeps the record's place in the list.
     *
     * @param callable(array<string,mixed>):array<string,mixed> $change
     */
    private static function updateRecord(string $id, callable $change): bool
    {
        // #1185: the read, the change and the write run under the workspace list lock (it is re-entrant), so a restart that
        // wrote its record a moment ago is never written over with an older copy.
        $busy = false;
        $saved = ConfigService::withWorkspacesLock(static function () use ($id, $change): bool {
            $record = self::findRecord($id);
            if ($record === null) return false;
            $record = $change($record);
            return ConfigService::saveWorkspaces(['sessions' => [$record]], []);
        }, $busy);
        return !$busy && $saved === true;
    }

    /** The sub-agent marks of a new record: who started it, for what, and how it ends. @return array<string,mixed> */
    public static function newSpawnMeta(string $parentId, string $parentName, string $taskTitle, bool $autoClose, bool $unattended, ?array $worktree, string $model, string $effort, int $maxMinutes = 0): array
    {
        return [
            'max_minutes' => $maxMinutes,
            'parent' => $parentId,
            'parent_name' => $parentName,
            'task_title' => $taskTitle,
            'started_at' => self::now(),
            'auto_close' => $autoClose,
            'unattended' => $unattended,
            'model' => $model,
            'effort' => $effort,
            'state' => 'starting',
            'worktree' => $worktree,
        ];
    }

    /**
     * What aicli_list_workspaces and aicli_get_workspace show for a sub-agent (spec section 6): the parent, the
     * task, the state and the report. A person-made workspace has no such block (null).
     *
     * @param array<string,mixed> $record
     * @return array<string,mixed>|null
     */
    public static function view(array $record, bool $withLiveState = true): ?array
    {
        if (!self::isHelper($record)) return null;
        $s = is_array($record['spawn'] ?? null) ? $record['spawn'] : [];
        $report = is_array($s['report'] ?? null) ? $s['report'] : null;
        $view = [
            'parent' => (string)($s['parent'] ?? $record['createdBy'] ?? ''),
            'parentName' => (string)($s['parent_name'] ?? ''),
            'taskTitle' => (string)($s['task_title'] ?? ''),
            'startedAt' => $s['started_at'] ?? null,
            'autoClose' => !empty($s['auto_close']),
            'model' => (string)($s['model'] ?? ''),
            'effort' => (string)($s['effort'] ?? ''),
            'maxMinutes' => (int)($s['max_minutes'] ?? 0),
            'overdueAt' => $s['overdue_at'] ?? null,
            'state' => $withLiveState ? self::state($record) : (string)($s['state'] ?? ''),
            'report' => $report,
            'closeWait' => is_array($s['close_wait'] ?? null) ? (string)($s['close_wait']['reason'] ?? '') : '',
        ];
        $wt = $s['worktree'] ?? null;
        if (is_array($wt)) $view['worktree'] = ['path' => (string)($wt['path'] ?? ''), 'branch' => (string)($wt['branch'] ?? '')];
        return $view;
    }

    /**
     * The state of a sub-agent (spec section 6): running, closed, idle, busy, waiting_approval, quota or
     * reported_done. `idle`, `busy` and `waiting_approval` come from the pane classifier that exists; no
     * new screen scraping. Never throws.
     *
     * @param array<string,mixed> $record
     */
    public static function state(array $record): string
    {
        try {
            $s = is_array($record['spawn'] ?? null) ? $record['spawn'] : [];
            if (($s['state'] ?? '') === 'reported_done') return 'reported_done';
            $id = (string)($record['id'] ?? '');
            $agentId = (string)($record['agentId'] ?? '');
            if ($id === '' || !ProcessManager::isRunning($id)) return 'closed';
            $limit = self::$quotaProbe !== null ? (self::$quotaProbe)($agentId) : QuotaDetectionService::activeLimit($agentId, null, null, null, null, (string)($s['model'] ?? ''));
            if ($limit !== null) return 'quota';
            $gate = self::gate($agentId, $id);
            if ($gate['ready']) return 'idle';
            return in_array($gate['reason'], self::PROMPT_REASONS, true) ? 'waiting_approval' : 'busy';
        } catch (\Throwable $e) {
            return 'running';
        }
    }

    /** @return array{ready:bool,reason:string} */
    public static function gate(string $agentId, string $id): array
    {
        if (self::$paneGate !== null) return (self::$paneGate)($agentId, $id);
        return TmuxService::paneAcceptsInput($agentId, $id);
    }

    /**
     * #984 follow-up: is the pane idle enough to close a reported sub-agent? The normal gate is not
     * enough. OpenCode 2 lists a background shell in its prompt footer ("1 shell"), and that footer
     * has no rule in the gate, so the pane looked busy for hours. TmuxService::paneIdleForAutoClose
     * reads that footer and says idle when it lists only a background shell. Used by the auto-close
     * sweep only; the Relay gate is unchanged. Never throws.
     */
    private static function idleForAutoClose(string $agentId, string $id): bool
    {
        // Only OpenCode 2 lists background shells in its prompt footer. Another agent keeps the gate verdict,
        // and this also avoids a second pane capture for every other helper.
        if ($agentId !== 'opencode2') return false;
        try {
            $raw = self::$paneCapture !== null
                ? (string)(self::$paneCapture)($agentId, $id)
                : TmuxService::capturePaneRaw($agentId, $id);
            return TmuxService::paneIdleForAutoClose($raw, $agentId)['idle'] === true;
        } catch (\Throwable $e) {
            return false;
        }
    }

    // ======================================================================
    // Slice (b): aicli_spawn_workspace
    // ======================================================================

    /** Count the sub-agents that run now: [all, for one parent, for one agent kind]. @return array{0:int,1:int,2:int} */
    private static function runningHelpers(string $parentId, string $agentId): array
    {
        $all = $mine = $kind = 0;
        foreach ((ConfigService::getWorkspaces()['sessions'] ?? []) as $w) {
            if (!is_array($w) || !self::isHelper($w)) continue;
            $wid = (string)($w['id'] ?? '');
            if ($wid === '' || !ProcessManager::isRunning($wid)) continue;
            // #1185: a sub-agent that reported and closes by itself is on the close path. While it waits it uses no slot of any
            // limit. One without auto-close may get more work, so it keeps counting.
            if ((string)($w['spawn']['state'] ?? '') === 'reported_done' && !empty($w['spawn']['auto_close'])) continue;
            $parentOf = (string)($w['spawn']['parent'] ?? $w['createdBy'] ?? '');
            if ($parentOf === $parentId) $mine++;
            // A workspace that a person moved under a parent is not a sub-agent that this tool started: it does not use the
            // total or the per-agent limit (WORKSPACE_REPARENT.md).
            if (!empty($w['spawn']['moved_at'])) continue;
            // A reported script run stays open for review, but it no longer uses the box-wide helper slot.
            $reportedRun = !empty($w['spawn']['run']) && is_array($w['spawn']['report'] ?? null);
            if (!$reportedRun) {
                $all++;
                if ((string)($w['agentId'] ?? '') === $agentId) $kind++;
            }
        }
        return [$all, $mine, $kind];
    }

    /** "Mon 2 Nov, 14:05" in the server's local time, as the tray shows a schedule. */
    private static function whenText(int $at): string
    {
        return date('D j M, H:i', $at);
    }

    /**
     * Create a sub-agent workspace, deliver its task and start it, in one call (spec R1).
     *
     * $p keys: agentId, name, path OR worktree{repo,branch,base}, model, effort, task, taskTitle,
     * unattended (bool), autoClose (bool, default true), box (refused when set).
     *
     * @param array<string,mixed> $p
     * @return array<string,mixed>
     */
    /** Agents that always talk to one provider, whatever model a helper names. */
    public const SINGLE_PROVIDER_AGENTS = ['claude-code', 'codex-cli', 'gemini-cli'];

    /**
     * John, 9 Dec 2026: true when a helper runs the same agent and the same provider as its parent, so it may see what its
     * parent sees. Same agent, and either no model of its own (the agent default, as the parent) or a single-provider agent.
     * A helper that names a model on a multi-provider agent (OpenCode, Kilo and others) may reach another provider: false.
     */
    public static function sameAgentAndProvider(string $helperAgent, string $parentAgent, string $helperModel): bool
    {
        if ($helperAgent === '' || $helperAgent !== $parentAgent) return false;
        return trim($helperModel) === '' || in_array($helperAgent, self::SINGLE_PROVIDER_AGENTS, true);
    }

    public static function spawn(array $p): array
    {
        try {
            $serverOn = self::enabled();

            // R19: a sub-agent starts on this box only.
            if ($serverOn && trim((string)($p['box'] ?? '')) !== '') {
                return ['error' => 'A sub-agent workspace can start only on this box. Starting one on a linked box is not supported.'];
            }

            $caller = self::spawnCaller();
            if (isset($caller['error'])) return $serverOn ? $caller : ['error' => self::disabledMessage()];
            // SETTINGS_2026_11.md V4: the switch is a server default with an override for each workspace (use the server
            // default, on, off). A person sets the override in the dialog Rights and protections.
            if (!WorkspaceOverrides::mayStartSubAgents($caller['record'], $serverOn)) {
                return ['error' => $serverOn ? 'A person turned off sub-agent workspaces for this workspace. A person changes this in the workspace menu, Rights and protections, Agent rights and limits.' : self::disabledMessage()];
            }
            return self::spawnCore($p, (string)$caller['id'], (string)($caller['record']['name'] ?? $caller['id']), []);
        } catch (\Throwable $e) {
            return ['error' => 'The sub-agent workspace could not be started: ' . self::safeText($e->getMessage(), 300)];
        }
    }

    /**
     * Start the workspace of one script run (docs/specs/AGENT_RUN_ENTRY_POINT.md R28, issue #745). It skips only
     * spawnCaller(): a run has no parent workspace. The caller is the script that AgentRunService has already
     * checked. The run switch (`run_enabled`) replaces the sub-agent switch. No agent tool calls this method.
     *
     * $p keys are the keys of spawn() (agentId, name, path, model, effort, task, taskTitle, autoClose, maxMinutes).
     * $run keys: onWorkspaceCreated (optional callable(string $workspaceId), called when the workspace exists and before its agent starts), runId (required), label (the caller script label), readOnly (bool), unattended (bool, only for a
     * run that a person approved), mode ('read-only' or 'may-change'), script (path), key.
     *
     * @param array<string,mixed> $p
     * @param array<string,mixed> $run
     * @return array<string,mixed>
     */
    public static function spawnForRun(array $p, array $run): array
    {
        try {
            $runId = (string)($run['runId'] ?? '');
            if (preg_match('/^[A-Za-z0-9]{6,32}$/D', $runId) !== 1) return ['error' => 'A run needs a run id of 6 to 32 letters and digits.'];
            $label = self::safeText((string)($run['label'] ?? ''), 60);
            if ($label === '') $label = 'script';
            // A run has no worktree and no linked box. Both are refused here, not trusted from the caller.
            if (isset($p['worktree']) || trim((string)($p['box'] ?? '')) !== '') {
                return ['error' => 'A run uses a named folder. It cannot use a worktree or a linked box.'];
            }
            return self::spawnCore($p, 'run:' . $runId, 'script ' . $label, $run + ['isRun' => true]);
        } catch (\Throwable $e) {
            return ['error' => 'The run could not be started: ' . self::safeText($e->getMessage(), 300)];
        }
    }

    /**
     * R18b (Decision 9): open a normal workspace that runs as the run user, in a new temporary folder, inside the private
     * disk view, so a person can sign in to an agent once. The sign-in stays in the home of the run user. It does not
     * count as a script run, it takes no report and it does not close itself. A person closes it after sign-in.
     *
     * @return array<string,mixed> The workspace (workspaceId) or ['error' => sentence].
     */
    public static function spawnRunUserSignIn(string $agentId): array
    {
        try {
            $account = RunUserService::status();
            if (empty($account['ready'])) return ['error' => (string)$account['fault']];
            $agentId = trim($agentId);
            $registry = AgentRegistry::getRegistry();
            $installed = $agentId !== '' && isset($registry[$agentId])
                && (self::installedProbe() !== null ? (bool)(self::installedProbe())($agentId) : !empty($registry[$agentId]['is_installed']));
            if ($agentId === 'terminal' || !$installed) return ['error' => 'Choose an installed agent.'];
            $uid = (int)$account['uid'];
            $gid = (int)$account['gid'];
            // One restricted workspace is open at a time (finding 10).
            if (AgentRunService::restrictedRunOpen() || RunUserService::otherOpenRestricted('') !== '') {
                return ['error' => 'A script run as aicli-run is open. Only one restricted workspace is open at a time. Close it first, then sign in.'];
            }
            $runId = 's' . bin2hex(random_bytes(5));
            $temp = AgentRunService::makeRunUserTempFolder($runId, $uid, $gid);
            if (isset($temp['error'])) return ['error' => (string)$temp['error']];
            $task = RunUserService::createTaskFolder($runId);
            if (isset($task['error'])) {
                AgentRunService::discardRunTempFolder($runId);
                return ['error' => (string)$task['error']];
            }
            $label = (string)($registry[$agentId]['name'] ?? $agentId);
            $result = self::spawnCore([
                'agentId' => $agentId, 'name' => 'Sign in for script runs', 'path' => $temp['path'],
                'task' => 'A person signs in to ' . $label . ' here, for script runs. Wait for the person to finish. Do not read or change other files.',
                'taskTitle' => 'Sign in for script runs', 'autoClose' => false,
            ], 'person', 'person', [
                'runAs' => RunUserService::USER, 'runUid' => $uid, 'runGid' => $gid, 'taskDir' => (string)$task['path'],
                'runUserSignIn' => ['runId' => $runId, 'taskDir' => (string)$task['path'], 'mountWritable' => true, 'temp' => true],
            ]);
            if (isset($result['error'])) {
                RunUserService::removeTaskFolder($runId);
                AgentRunService::discardRunTempFolder($runId);
            }
            return $result;
        } catch (\Throwable $e) {
            return ['error' => 'The sign-in workspace could not be opened: ' . self::safeText($e->getMessage(), 300)];
        }
    }

    /**
     * A restricted workspace (a run or a sign-in) closed: free its persistent mount space, its root-only mark and its
     * private flags and environment. Best effort; the sweep repeats it.
     *
     * @param array<string,mixed> $record
     */
    public static function releaseRestricted(array $record): void
    {
        $id = (string)($record['id'] ?? '');
        $spawn = is_array($record['spawn'] ?? null) ? $record['spawn'] : [];
        $restricted = (string)($record['runAs'] ?? '') === RunUserService::USER
            || (string)($spawn['run']['runAs'] ?? '') === RunUserService::USER
            || is_array($spawn['runUserSignIn'] ?? null);
        if ($id === '' || !$restricted) return;
        $isSignInWorkspace = is_array($spawn['runUserSignIn'] ?? null);
        try { RunUserService::releaseWorkspace($id, $isSignInWorkspace); } catch (\Throwable $e) { /* the sweep tries again */ }
    }

    /** R18b: save known sign-in files before release removes the temporary home. @param array<string,mixed> $spawn */
    private static function afterSignInClosed(array $spawn, string $workspaceId): bool
    {
        $signIn = is_array($spawn['runUserSignIn'] ?? null) ? $spawn['runUserSignIn'] : null;
        if ($signIn === null) return true;
        if (!RunUserService::persistSigninFilesFromSession($workspaceId)) {
            error_log('aicli-run: sign-in files for workspace ' . $workspaceId . ' could not be saved; its private home stays in place');
            return false;
        }
        try { RunUserService::removeTaskFolder((string)($signIn['runId'] ?? '')); } catch (\Throwable $e) { /* the sweep or the next start tries again */ }
        return true;
    }

    private const MAX_TASK_FILE_REFERENCES = 16;
    private const TASK_FILE_EXTENSIONS = '(?:php|py|js|jsx|ts|tsx|mjs|cjs|vue|svelte|html|css|scss|json|jsonc|yaml|yml|toml|ini|xml|sql|sh|bash|zsh|go|rs|java|kt|kts|swift|c|h|cc|cpp|hpp|cs|rb|pl|ex|exs|erl|hrl|lua|r|m|mm|dart|proto|graphql|gql|tf|hcl|md|mdx|txt|rst|adoc)';

    /** True when a named share path is covered by a path in the reply's view.bound list. */
    private static function taskHasBoundPath(array $taskPaths, array $bound): bool
    {
        foreach ($taskPaths as $taskPath) {
            if (!is_string($taskPath) || $taskPath === '') continue;
            foreach ($bound as $entry) {
                if (!is_array($entry)) continue;
                $boundPath = rtrim((string)($entry['path'] ?? ''), '/');
                if ($boundPath !== '' && ($taskPath === $boundPath || strpos($taskPath, $boundPath . '/') === 0)) return true;
            }
        }
        return false;
    }

    /** Check only the top level. The task and helper files are data, so this does not recurse. */
    private static function helperFolderHasOnlyPluginFiles(string $folder): bool
    {
        $entries = @scandir($folder);
        if (!is_array($entries)) return false;
        $pluginFiles = ['.aicli-task', '.aicli-temp', '.gitignore'];
        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..' || in_array($entry, $pluginFiles, true)) continue;
            // A .git worktree pointer is not an empty folder. Checked-out files also count as content.
            return false;
        }
        return true;
    }

    /** Check a bounded set of relative task file names without walking the helper tree. */
    private static function taskNamesMissingFile(string $task, string $folder): bool
    {
        // A name inside an absolute path (or below ~) is not a relative name (#1517).
        $pattern = '~(?<![A-Za-z0-9_./\~-])((?:\\./)?[A-Za-z0-9_.-]+(?:/[A-Za-z0-9_.-]+)*\\.' . self::TASK_FILE_EXTENSIONS . ')(?![A-Za-z0-9])~i';
        if (preg_match_all($pattern, $task, $matches) < 1) return false;
        foreach (array_slice($matches[1], 0, self::MAX_TASK_FILE_REFERENCES) as $relative) {
            $relative = (string)$relative;
            if (strpos($relative, './') === 0) $relative = substr($relative, 2);
            if ($relative === '' || strlen($relative) > 512 || $relative[0] === '/' || preg_match('~(?:^|/)\\.\\.?($|/)~', $relative) === 1) continue;
            if (!is_file(rtrim($folder, '/') . '/' . $relative)) return true;
        }
        return false;
    }

    private static function taskUsesSourceWordsWithoutAbsolutePath(string $task): bool
    {
        if (preg_match('~\\b(?:mounted|source\\s+folder|source\\s+tree)\\b~i', $task) !== 1) return false;
        return preg_match('~(?<![A-Za-z0-9_./-])/(?:[A-Za-z0-9._-]+/)*[A-Za-z0-9._-]+~', $task) !== 1;
    }

    /** Return the one advisory warning for a task that points outside the helper's visible files. */
    private static function missingTaskFilesWarning(string $task, string $folder, array $hostPaths, array $taskPaths, array $view): ?string
    {
        if ((string)($view['status'] ?? '') !== 'built' || $hostPaths !== []) return null;
        if (self::taskHasBoundPath($taskPaths, (array)($view['bound'] ?? []))) return null;
        // #1517: a path outside the guarded roots is in the view of the helper. taskPaths holds the guarded ones; an unbound one still warns.
        $namesVisiblePath = $taskPaths === [] && preg_match('~(?<![A-Za-z0-9_./-])/(?:[A-Za-z0-9._-]+/)+[A-Za-z0-9._-]+~', $task) === 1;
        if (($namesVisiblePath || !self::helperFolderHasOnlyPluginFiles($folder))
            && !self::taskNamesMissingFile($task, $folder)
            && !self::taskUsesSourceWordsWithoutAbsolutePath($task)) return null;
        return "The helper sees only its own folder $folder. The task refers to files that are not in it, and no hostPaths were given. Pass hostPaths [{path, mode: 'ro'}] or name the absolute path in the task, then start the helper again.";
    }

    /**
     * The shared part of spawn() and spawnForRun(): checks, then side effects.
     *
     * @param array<string,mixed> $p
     * @param array<string,mixed> $run Empty for a sub-agent that a workspace starts. Else the run keys of spawnForRun().
     * @return array<string,mixed>
     */
    private static function spawnCore(array $p, string $callerId, string $callerName, array $run): array
    {
        $isRun = !empty($run['isRun']);
        // R16: the run user. It is root or aicli-run. A run as aicli-run needs the account to be ready.
        $runAs = (string)($run['runAs'] ?? 'root');
        if (!in_array($runAs, ['root', RunUserService::USER], true)) return ['error' => 'The workspace run user must be root or aicli-run.'];
        $taskDir = (string)($run['taskDir'] ?? '');
        if ($runAs === RunUserService::USER) {
            $account = RunUserService::status();
            if (empty($account['ready'])) return ['error' => (string)$account['fault']];
            if ($taskDir === '' || (int)($run['runUid'] ?? 0) !== (int)$account['uid'] || (int)($run['runGid'] ?? 0) !== (int)$account['gid']) {
                return ['error' => 'A run as aicli-run needs its private task folder and the ids of the run user.'];
            }
        } elseif ($taskDir !== '') {
            return ['error' => 'Only a run as aicli-run uses a private task folder.'];
        }
        // For the undo in the catch below: what this call has made so far.
        $id = '';
        $madeWorktree = null;
        $recordSaved = false;
        try {
            $agentId = trim((string)($p['agentId'] ?? ''));
            if ($agentId === '' || $agentId === 'terminal') {
                return ['error' => 'Give an agentId of an installed agent. Ask aicli_list_agents for the ids.'];
            }
            $registry = AgentRegistry::getRegistry();
            if (!isset($registry[$agentId])) return ['error' => "Unknown agent '$agentId'. Ask aicli_list_agents for valid ids."];
            $installed = self::installedProbe() !== null ? (bool)(self::installedProbe())($agentId) : !empty($registry[$agentId]['is_installed']);
            if (!$installed) return ['error' => "The agent '$agentId' is not installed. Install it first, or choose an installed agent."];

            // The task. Its text is data: it is written to a file and never run.
            $task = (string)($p['task'] ?? '');
            $task = rtrim(str_replace("\r\n", "\n", $task));
            if (trim($task) === '') return ['error' => 'Give the task: what the sub-agent must do.'];
            if (self::length($task) > self::MAX_TASK_CHARS) {
                return ['error' => 'The task is too long. The limit is ' . self::MAX_TASK_CHARS . ' characters. Put the long brief in a file in the folder and name the file in the task.'];
            }
            if (preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $task)) {
                return ['error' => 'The task contains a control character other than a new line or a tab. That is not allowed.'];
            }
            $title = trim((string)($p['taskTitle'] ?? ''));
            $title = $title !== '' ? self::safeText($title, self::MAX_TITLE_CHARS) : self::safeText(self::titleFromTask($task), self::MAX_TITLE_CHARS);
            if ($title === '') $title = 'a task';

            // #972 layer 1: the paths that the hidden view binds back for a helper. `hostPaths` is checked before any side
            // effect. The absolute paths under a guarded root that the task names are bound read-write (John, 2026-11-13).
            $viewInput = null;
            if (!$isRun && $runAs === 'root') {
                [$hostPaths, $hostPathsError] = ShfsView::validateHostPaths($p['hostPaths'] ?? null, ShfsView::context());
                if ($hostPathsError !== null) return ['error' => $hostPathsError];
                $viewInput = ['hostPaths' => $hostPaths, 'taskPaths' => ShfsView::extractTaskPaths($task)];
            }

            // HELPER_SECRET_GUARD.md R2, R5: the vault names that the helper may get. Checked before any side effect; a bad name
            // refuses the whole request. A run (a script) has its own vault list and gets no secret scope here.
            $secretGrant = [];
            // A script run and the sign-in workspace of the run user have their own vault rules and get no secret scope.
            $scoped = !$isRun && !is_array($run['runUserSignIn'] ?? null);
            if ($scoped) {
                [$secretGrant, $secretError] = self::checkSecretKeys($p['secretKeys'] ?? null, $callerId);
                if ($secretError !== null) return ['error' => $secretError];
            }

            // Folder or worktree: exactly one.
            $path = trim((string)($p['path'] ?? ''));
            $wtReq = is_array($p['worktree'] ?? null) ? $p['worktree'] : null;
            if (($path === '') === ($wtReq === null)) {
                return ['error' => 'Give a folder (path) or a worktree (repo and branch), not both and not neither.'];
            }

            // Launch flags. The unattended rule comes first because it depends on the worktree (decision 3).
            $unattended = !empty($p['unattended']);
            if ($unattended && $isRun) {
                // Decision 13 of the run spec: a run that a person approved may go unattended in a named folder.
                // AgentRunService sets this flag only after the approval. It is the named exception to the rule below.
                if (empty($run['unattended'])) return ['error' => 'A run goes unattended only after a person approved it.'];
            } elseif ($unattended) {
                if (self::settings()['spawn_allow_unattended'] !== '1') {
                    return ['error' => 'Unattended flags are turned off. A person turns them on in Settings, Sub-agent workspaces, "Let sub-agents run without asking".'];
                }
                if ($wtReq === null) {
                    return ['error' => 'Unattended flags are allowed only in a worktree that this tool makes. Give a worktree (repo and branch) instead of a folder.'];
                }
            }
            // The optional time limit (spec Edge Cases): a whole number of minutes, 1 to 1440. It never kills the sub-agent.
            $maxMinutes = 0;
            $rawMax = $p['maxMinutes'] ?? null;
            if ($rawMax !== null && trim((string)$rawMax) !== '') {
                if (preg_match('/^\d{1,4}$/D', trim((string)$rawMax)) !== 1 || (int)$rawMax < 1 || (int)$rawMax > self::MAX_MINUTES_LIMIT) {
                    return ['error' => 'maxMinutes is a whole number of minutes from 1 to ' . self::MAX_MINUTES_LIMIT . '.'];
                }
                $maxMinutes = (int)$rawMax;
            }
            // SETTINGS_2026_11.md S3: the server time limit. With a limit set, a sub-agent with no value of its own gets the
            // limit, and a value above the limit is cut to it: the agent may ask for less, never more. A run (a script) has its own limit.
            if (!$isRun) {
                $serverMax = self::serverMaxMinutes();
                if ($serverMax > 0) $maxMinutes = $maxMinutes > 0 ? min($maxMinutes, $serverMax) : $serverMax;
            }
            $model = trim((string)($p['model'] ?? ''));
            $effort = trim((string)($p['effort'] ?? ''));
            $profile = AgentLaunchProfile::profileFor($agentId);
            $installedVersion = (string)($registry[$agentId]['version'] ?? AgentRegistry::getInstalledVersion($agentId));
            $readOnly = $isRun && !empty($run['readOnly']);
            if ($readOnly) {
                // An older agent stops with "unknown option" for the read-only flags. Say which flag and which version.
                $versionError = AgentLaunchProfile::versionError($agentId, $installedVersion, $profile);
                if ($versionError !== null) return ['error' => $versionError];
            }
            $flags = AgentLaunchProfile::flags($agentId, $model, $effort, $unattended, $profile, $readOnly, (string)($run["mcpConfig"] ?? ""), (string)($run["dataDir"] ?? ""), $runAs === RunUserService::USER, $installedVersion);
            if (isset($flags['error'])) return $flags;
            $promptDecision = AgentLaunchProfile::promptModeDecision($agentId, $profile, $installedVersion);
            $promptMode = $promptDecision['mode'];

            // Resolve the place before any side effect.
            $worktree = null;
            if ($wtReq !== null) {
                $plan = self::planWorktree($wtReq, $agentId);
                if (isset($plan['error'])) return $plan;
                $worktree = $plan;
                $folder = $plan['path'];
            } else {
                $res = self::resolveFolder($path, 'The folder');
                if (isset($res['error'])) return $res;
                $folder = $res['path'];
                foreach ((ConfigService::getWorkspaces()['sessions'] ?? []) as $w) {
                    if (is_array($w) && (string)($w['agentId'] ?? '') === $agentId && (string)($w['path'] ?? '') === $folder) {
                        return ['error' => "A workspace of '$agentId' already exists for that folder (id " . (string)$w['id'] . '). Two workspaces on one folder share chat files. Use a worktree or another folder.', 'existingWorkspaceId' => (string)$w['id']];
                    }
                }
            }

            // SETTINGS_2026_11.md S11: only the agent kinds that a person listed may run as sub-agents (empty list = every kind).
            if (!$isRun) {
                $allowedKinds = array_values(array_filter(preg_split('/[\s,]+/', self::settings()['spawn_allowed_agents']) ?: []));
                if ($allowedKinds !== [] && !in_array($agentId, $allowedKinds, true)) {
                    return ['error' => "Sub-agents of '$agentId' are not allowed. A person allows these agents as sub-agents: " . implode(', ', $allowedKinds) . '. Use one of them.'];
                }
            }
            // Guard rails (spec section 8).
            [$total, $mine, $kind] = self::runningHelpers($callerId, $agentId);
            // V4: the limit for each parent has an override on the parent workspace (never above the limit for the whole server).
            $childCap = $isRun ? self::cap('spawn_max_children') : WorkspaceOverrides::spawnMaxChildren(self::findRecord($callerId) ?? [], self::cap('spawn_max_children'), self::cap('spawn_max_total'));
            if ($mine >= $childCap) {
                return ['error' => "You already have $mine running sub-agent workspaces. The limit is " . $childCap . '. Close one first.'];
            }
            if ($total >= self::cap('spawn_max_total')) {
                return ['error' => "$total sub-agent workspaces run on this box. The limit is " . self::cap('spawn_max_total') . '. Wait until one is closed.'];
            }
            if ($kind >= self::cap('spawn_max_per_agent')) {
                return ['error' => "$kind sub-agent workspaces of '$agentId' already run. The limit is " . self::cap('spawn_max_per_agent') . ' for each agent kind.'];
            }
            // LOW_MEMORY_PROTECTION.md R2 (#1465): a server without free memory hangs with the next agent.
            $memory = MemoryGuardService::refusal();
            if ($memory !== null) return ['error' => $memory];
            $limit = self::$quotaProbe !== null ? (self::$quotaProbe)($agentId, $model) : QuotaDetectionService::activeLimit($agentId, self::now(), null, null, null, $model);
            if ($limit !== null) {
                $name = self::findRecord((string)$limit['workspaceId'])['name'] ?? (string)$limit['workspaceId'];
                return ['error' => "The agent '$agentId' shows a usage limit (workspace $name). Its limit resets at " . self::whenText((int)$limit['reset_at']) . '. A sub-agent may use the same quota, because the limit is not known to belong to a different provider than the model of this sub-agent. Start the sub-agent after that time.', 'resetAt' => (int)$limit['reset_at']];
            }
            if (!self::gapOpen('spawn-' . $callerId, self::SPAWN_GAP_SECONDS)) {
                return ['error' => 'You started a sub-agent too recently. Wait ' . self::SPAWN_GAP_SECONDS . ' seconds and try again.'];
            }
            // Every check has said yes: this helper counts from now on for the next one.
            MemoryGuardService::noteStart();

            // ---- Side effects start here. ----
            if ($worktree !== null) {
                $made = self::makeWorktree($worktree);
                if (isset($made['error'])) return $made;
                $madeWorktree = $worktree;
            }

            $id = 's' . bin2hex(random_bytes(4));
            if (self::findRecord($id) !== null) $id = 's' . bin2hex(random_bytes(4));
            // R3 / friction 4: the sweep must not start the sub-agent before its flags and task are in place.
            AutoLaunchSuppression::suppress($id);

            $name = trim((string)($p['name'] ?? ''));
            if ($name === '') $name = basename($folder) ?: 'Sub-agent';
            $autoClose = !array_key_exists('autoClose', $p) || !empty($p['autoClose']);
            $wtMeta = $worktree !== null ? ['repo' => $worktree['repo'], 'branch' => $worktree['branch'], 'base' => $worktree['base'], 'path' => $worktree['path'], 'tool_made' => true] : null;
            $record = [
                'id' => $id, 'name' => $name, 'path' => $folder, 'agentId' => $agentId, 'lastActive' => null,
                'createdBy' => $callerId, 'createdAt' => self::now(),
                'spawned' => true,
                'spawn' => self::newSpawnMeta($callerId, $callerName, $title, $autoClose, $unattended, $wtMeta, $model, $effort, $maxMinutes),
            ];
            if ($runAs !== 'root') $record['runAs'] = $runAs;
            if ($viewInput !== null) $record['spawn']['view'] = $viewInput;
            if ($isRun) {
                // R28: the mark "started by script <label>" for the drawer. The label comes from the list, not from the caller.
                $record['createdBy'] = 'run:' . self::safeText((string)($run['label'] ?? 'script'), 60);
                $record['spawn']['run'] = [
                    'runId' => (string)$run['runId'], 'mode' => (string)($run['mode'] ?? 'read-only'),
                    'script' => self::safeText((string)($run['script'] ?? ''), 300), 'key' => self::safeText((string)($run['key'] ?? ''), 200),
                ];
                // SCRIPTS_LIST_ROWS.md data contract: the drawer names a run by its script and its job.
                $runParts = AgentRunService::runNameParts(['label' => (string)($run['label'] ?? ''), 'title' => (string)$title, 'key' => (string)($run['key'] ?? '')]);
                $record['spawn']['run'] += ['label' => $runParts['label'], 'job' => $runParts['job']];
                if ($runAs !== 'root') {
                    $record['spawn']['run'] += ['runAs' => $runAs, 'taskDir' => $taskDir, 'runUid' => (int)$run['runUid'], 'runGid' => (int)$run['runGid'],
                        'mountWritable' => !empty($run['mountWritable']), 'temp' => !empty($run['temp']),
                        'readFolders' => array_values(array_filter((array)($run['readFolders'] ?? []), 'is_string')),
                        // #993: the vault key names the approval lets this run read. Empty = no vault key.
                        'vaultKeys' => isset($run['vaultKeys']) ? array_values(array_filter((array)$run['vaultKeys'], 'is_string')) : null,
                        // SETTINGS_2026_11.md S1, S2: the limits and the network of the run (read when its private network starts).
                        'limits' => is_array($run['limits'] ?? null) ? $run['limits'] : null];
                }
            } elseif (is_array($run['runUserSignIn'] ?? null)) {
                // R18b: the sign-in workspace of the run user. It is a normal workspace that a person controls.
                $record['spawn']['runUserSignIn'] = $run['runUserSignIn'] + ['runAs' => $runAs];
            }
            // HELPER_SECRET_GUARD.md R2, R5, I3: the host-side protection record, written before the workspace is saved, so the first
            // launch already filters. `secretScope` marks a helper of this version; `secretAllow` is the grant. The helper cannot
            // change this record (the guard folder is read-only in its view). A caller that runs in a view cannot write the guard
            // folder: the spawn still goes on. The requested names then travel in the store record (`spawn.secretKeys`), and the
            // first host-side start writes the record with the scope (TerminalService), after it checks the names again against
            // what the PARENT receives (deferredSecretKeys()).
            $secretDeferred = false;
            // John, 9 Dec 2026: a helper on the same agent and provider as its parent is not protected by default (host side,
            // decided here; the helper cannot change it). A run has no parent workspace, so it stays protected.
            $parentRec = self::findRecord((string)$callerId);
            $sameAsParent = self::sameAgentAndProvider($agentId, (string)($parentRec['agentId'] ?? ''), (string)$model);
            if (!$scoped) {
                // Written here, so the default scope of a record that THIS version makes does not reach a run (its approval lists its own keys).
                GuardRecordStore::markHelper($id, GuardRecordStore::planOf($record), false, [], $sameAsParent);
            } else {
                if (!GuardRecordStore::markHelper($id, GuardRecordStore::planOf($record), true, $secretGrant, $sameAsParent)) {
                    GuardRecordStore::remove($id);
                    $secretDeferred = true;
                    if ($secretGrant !== []) $record['spawn']['secretKeys'] = $secretGrant;
                }
            }
            // WORKSPACE_REPARENT.md: a person can move the caller under a parent while this call runs. The caller is checked again
            // under the save lock, so a sub-agent never starts a sub-agent (one level only).
            $callerNowHelper = false;
            $lockBusy = false;
            $saved = ConfigService::withWorkspacesLock(static function () use ($record, $callerId, $isRun, &$callerNowHelper): bool {
                if (!$isRun && $callerId !== '' && self::hasParent(self::findRecord($callerId))) { $callerNowHelper = true; return false; }
                return (bool)ConfigService::saveWorkspaces(['sessions' => [$record]], []);
            }, $lockBusy);
            if ($callerNowHelper) {
                GuardRecordStore::remove($id);
                return ['error' => 'The workspace that asked became a sub-agent while this call ran, and a sub-agent workspace cannot start another sub-agent workspace. ' . self::undoWithoutRecord($id, $madeWorktree)];
            }
            if (!$saved) {
                GuardRecordStore::remove($id);
                // #865 third review 1: no record exists, so only the mark, the worktree and the branch of this call are undone.
                return ['error' => ($lockBusy ? 'The workspace list is busy with another save, so this change was not saved. Retry in a moment.' : (ConfigService::lastWorkspaceSaveMessage() ?? 'Could not save the sub-agent workspace.')) . ' ' . self::undoWithoutRecord($id, $madeWorktree)];
            }
            $recordSaved = true;
            // #1435: a script run names its workspace in its own record now, before the agent can start and report.
            if ($isRun && is_callable($run['onWorkspaceCreated'] ?? null)) {
                try { ($run['onWorkspaceCreated'])($id); } catch (\Throwable $e) { /* the report check accepts the workspace by its own record */ }
            }
            $savedCapabilities = AgentLaunchProfile::savedCapabilitiesForSpawn(
                $agentId, $model, $effort, $unattended, $readOnly, $profile, $promptMode
            );
            if (!ArgsService::saveIdArgs($id, (string)$flags['args'], $promptMode, $savedCapabilities)) {
                return ['error' => 'The flags of the sub-agent workspace could not be written. ' . self::rollbackSpawn($id, $worktree)];
            }
            // R18: the first line of a run as the run user names the private task file and the report command.
            $firstLine = $taskDir === ''
                ? self::FIRST_LINE
                // Finding 13 of the second review: a read-only run has no shell, so it cannot call the command. It reports with the
                // report tool of the MCP server; a run that may change files reports with the command.
                : ('Your task is in ' . $taskDir . '/TASK.md. Read it, do it, then report with '
                    . (!empty($run['readOnly']) ? 'the report tool (mcp__aicli-run-report__report).' : 'aicli-run-report.'));
            if (is_array($run['runUserSignIn'] ?? null)) {
                $firstLine = 'Your task is in ' . $taskDir . '/TASK.md. Read it, then wait for the person to sign in. Do not call a report tool.';
            }
            // SCRIPTS_LIST_ROWS.md R13: a person who opens a run's chat sees at once which run it is.
            if ($isRun) {
                $firstLine = "Script run '" . AgentRunService::runNameParts(['label' => (string)($run['label'] ?? ''), 'title' => (string)$title, 'key' => (string)($run['key'] ?? '')])['name'] . "'. " . $firstLine;
            }
            $filesNote = self::writeTaskFiles($folder, $task, $promptMode !== AgentLaunchProfile::PROMPT_NONE, $worktree, $agentId,
                $taskDir, (int)($run['runUid'] ?? 0), (int)($run['runGid'] ?? 0), $firstLine);
            if (isset($filesNote['error'])) {
                // #865 review 3: undo what this call made, so no record with flags (unattended, prompt mode) is left over.
                return ['error' => $filesNote['error'] . ' ' . self::rollbackSpawn($id, $worktree)];
            }
            // The task folder is complete: hand it to the run user, once. The agent starts only after this.
            if ($taskDir !== '' && !RunUserService::finalizeTaskFolder($taskDir, (int)$run['runUid'], (int)$run['runGid'])) {
                return ['error' => 'The private task folder could not be handed to the run user. ' . self::rollbackSpawn($id, $worktree)];
            }

            // R20: no "Trust this folder?" question for a worktree that this tool made. R21: the agent's commands keep
            // the AICLI_* variables. Neither stops the spawn: a failure is reported in the reply.
            $trust = 'not_applicable';
            $trustMode = $wtMeta !== null ? AgentLaunchProfile::trustMode($agentId, $profile) : '';
            if ($trustMode === 'codex_toml') {
                $trust = !empty(CodexTrustService::trustWorktree($wtMeta)['ok']) ? 'trusted' : 'failed';
            } elseif ($trustMode === 'claude_json' && $runAs !== RunUserService::USER) {
                // #967, #981: the overlay home's ~/.claude.json is the file the helper reads (HOME = AICLI_HOME).
                $trust = !empty(ClaudeTrustService::trustWorktree($wtMeta)['ok']) ? 'trusted' : 'failed';
            } elseif ($trustMode === 'muse_json' && $runAs !== RunUserService::USER) {
                // #1391: Muse Code reads ~/.config/muse/trust.json of the overlay home.
                $trust = !empty(MuseTrustService::trustWorktree($wtMeta)['ok']) ? 'trusted' : 'failed';
            }
            // A run as the run user has no Relay and no admin command (R18), so its command environment is not written.
            $relayEnv = $runAs === RunUserService::USER ? 'restricted_run_user' : AgentCommandEnvService::ensure($agentId, CodexTrustService::$homeForTests)['state'];

            // #1279: the helper commits under its own git name, so its work is never taken for the parent's (or an unknown actor's).
            if (!$isRun) {
                try {
                    EnvService::updateWorkspaceEnvs($folder, $agentId, static fn(array $cur): array => HelperLog::withGitNames($cur, (string)$name, (string)$callerName));
                } catch (\Throwable $e) { /* the names are a help, not a condition of the start */ }
            }

            AutoLaunchSuppression::clear($id);
            $started = self::startWorkspaceProcess($id, $folder, $agentId, true);

            [$delivery, $deliveryNote] = self::deliverFirstLine($agentId, $id, $promptMode, $started, $firstLine, 'sub-agent workspace');

            $created = self::findRecord($id) ?? $record;
            self::emit('workspace.spawned', ['workspaceId' => $id, 'agentId' => $agentId],
                ($isRun ? "Run workspace '$name'" : "Sub-agent workspace '$name'") . " started by '$callerName'",
                ['parent' => $callerId, 'taskTitle' => $title, 'autoClose' => $autoClose, 'delivery' => $delivery]);
            // #1279: the parent's own record of what it started; it survives a context reset and the helper's close.
            if (!$isRun) {
                $parentPath = (string)(self::findRecord($callerId)['path'] ?? '');
                HelperLog::append($parentPath, 'started', ['id' => $id, 'name' => (string)$name,
                    'branch' => (string)($worktree['branch'] ?? ''), 'worktree' => (string)$folder, 'task' => (string)$title]);
            }

            // R5: one Activity entry for a grant. Names only, never a value.
            if ($scoped && $secretGrant !== []) GuardEventService::recordSecretGrant($callerId, $callerName, $id, $name, $secretGrant);

            $mine2 = self::runningHelpers($callerId, $agentId)[1];
            $result = [
                'id' => $id, 'workspaceId' => $id, 'name' => $name, 'path' => $folder, 'agentId' => $agentId,
                'started' => (bool)$started['ok'], 'taskDelivery' => $delivery,
                'children' => $mine2 . '/' . self::cap('spawn_max_children'),
                'autoClose' => $autoClose, 'taskFile' => ($taskDir !== '' ? $taskDir : $folder . '/' . self::TASK_DIR) . '/TASK.md',
                'parentName' => $callerName, 'taskTitle' => $title, 'model' => $model, 'effort' => $effort,
                'state' => (string)($created['spawn']['state'] ?? 'starting'),
                'trust' => $trust, 'relayEnv' => $relayEnv, 'maxMinutes' => $maxMinutes,
                'nextStep' => self::NEXT_STEP,
            ];
            if ($promptDecision['reason'] !== '') {
                $result['capabilityNotes'] = [$promptDecision['reason'] . ' The task was sent through workspace input instead.'];
            }
            if ($scoped) {
                // R5: what the helper gets of the shared secrets. `protected` is false when a person turned the protection off.
                $result['secrets'] = ['protected' => !empty(GuardPolicy::effectiveForLaunch((array)$created)['helperSecrets']), 'granted' => $secretGrant] + ($secretDeferred ? ['deferred' => true] : []);
            }
            if ($worktree !== null) $result['worktree'] = ['path' => $worktree['path'], 'branch' => $worktree['branch'], 'base' => $worktree['base'], 'sparse' => $worktree['sparse'] ?? []];
            if (!empty($filesNote['note'])) $result['note'] = $filesNote['note'];
            if ($deliveryNote !== '') $result['deliveryNote'] = $deliveryNote;
            if ($viewInput !== null) {
                // #972: what the helper sees of the share filesystem. bound: path, mode (ro|rw), source (pool|shfs|network).
                $protections = GuardPolicy::effectiveForLaunch((array)$created);
                $on = !empty($protections['view']) || !empty($protections['credentials']) || !empty($protections['helperSecrets']);
                $viewPlan = $on
                    ? ShfsView::planForRecord($created, $folder, null, ShfsView::credentialHomes((string)(ConfigService::getConfig()['user'] ?? 'root')))
                    : ['binds' => [], 'masks' => [], 'skipped' => []];
                $result['view'] = [
                    'status' => ShfsView::statusText($on, $started),
                    'bound' => ShfsView::bound($viewPlan),
                    'masked' => array_values((array)($viewPlan['masks'] ?? [])),
                ];
                if (!empty($viewPlan['skipped'])) $result['view']['skipped'] = $viewPlan['skipped'];
                $warning = self::missingTaskFilesWarning(
                    $task, $folder, (array)($viewInput['hostPaths'] ?? []), $viewInput['taskPaths'], $result['view']
                );
                if ($warning !== null) {
                    $result['warnings'] = [$warning];
                    LogService::log($warning, LogService::LOG_WARN, 'Spawn', false);
                }
            }
            return $result;
        } catch (\Throwable $e) {
            // An exception before the record was saved leaves a worktree, a branch and a hold mark that nothing else removes.
            $undo = !$recordSaved && ($id !== '' || $madeWorktree !== null) ? ' ' . self::undoWithoutRecord($id, $madeWorktree) : '';
            return ['error' => 'The sub-agent workspace could not be started: ' . self::safeText($e->getMessage(), 300) . $undo];
        }
    }

    /**
     * R5: why one requested name cannot be given, or null. A sentence that names the name (never a value).
     * @param mixed $name
     * @param array<string,string> $vault
     * @param list<string>|null $callerAllow the names that the giver receives (null: every name)
     */
    private static function secretKeyProblem($name, array $vault, ?array $callerAllow): ?string
    {
        if (!is_string($name) || !GuardRecordStore::validName($name)) {
            return (is_string($name) ? "'" . self::safeText($name, 60) . "'" : 'an entry') . ' is not a valid vault key name (capital letters, digits and underscores).';
        }
        if (SecretService::isInternalKey($name)) return "'$name' is a key of the plugin itself and is never given to a helper.";
        if (!array_key_exists($name, $vault)) return "'$name' is not in the vault.";
        if ($callerAllow !== null && !in_array($name, $callerAllow, true)) return "this workspace does not receive '$name' itself, so it cannot give it to a helper.";
        return null;
    }

    /**
     * I3: the names that a helper may get when its protection record is made by its FIRST host-side start (the spawn ran in a
     * view and could not write the record). The store is writable by workspaces, so the list in `spawn.secretKeys` is checked
     * again here against what the PARENT receives (its trusted record). A name that fails is dropped; the log names it, never a
     * value. Nothing is returned when a protection record exists already.
     * @param array<string,mixed> $record the workspace record from the store
     * @return list<string>
     */
    public static function deferredSecretKeys(array $record): array
    {
        $id = (string)($record['id'] ?? '');
        $spawn = is_array($record['spawn'] ?? null) ? $record['spawn'] : [];
        $raw = $spawn['secretKeys'] ?? null;
        if ($id === '' || !is_array($raw) || $raw === [] || GuardRecordStore::read($id) !== null) return [];
        $parentId = (string)($spawn['parent'] ?? $record['createdBy'] ?? '');
        $parent = $parentId !== '' ? self::findRecord($parentId) : null;
        if ($parent === null) {
            LogService::log("Helper $id: the secret names that its spawn asked for were dropped: its parent is not known (HELPER_SECRET_GUARD)", LogService::LOG_WARN, 'Spawn');
            return [];
        }
        $vault = SecretService::getAgentSecrets();
        $parentAllow = SecretGuardService::helperSecretFilter((string)($parent['path'] ?? ''), (string)($parent['agentId'] ?? ''), $parentId);
        $ok = [];
        $dropped = [];
        foreach ($raw as $name) {
            if (self::secretKeyProblem($name, $vault, $parentAllow) === null) $ok[(string)$name] = true;
            else $dropped[] = is_string($name) ? self::safeText($name, 60) : '?';
        }
        if ($dropped !== []) LogService::log("Helper $id: dropped secret names that its parent does not receive or that are not valid: " . implode(', ', $dropped) . ' (HELPER_SECRET_GUARD)', LogService::LOG_WARN, 'Spawn');
        $names = array_keys($ok);
        sort($names, SORT_STRING);
        return $names;
    }

    /**
     * HELPER_SECRET_GUARD.md R5: check the `secretKeys` of a spawn request. Every name must be a valid vault key name, not a
     * plugin-internal key, in the vault now, and a name that the caller itself receives (a caller that is a helper with the
     * protection on has only the names of its own allow list). One bad name refuses the whole request.
     * @param mixed $raw
     * @return array{0:list<string>,1:?string} the sorted names, and an error sentence
     */
    public static function checkSecretKeys($raw, string $callerId): array
    {
        if ($raw === null || $raw === []) return [[], null];
        if (!is_array($raw) || array_keys($raw) !== range(0, count($raw) - 1)) return [[], 'secretKeys must be a list of vault key names.'];
        if (count($raw) > 32) return [[], 'secretKeys holds at most 32 names.'];
        $vault = SecretService::getAgentSecrets();
        $callerRecord = self::findRecord($callerId);
        $callerAllow = $callerRecord !== null
            ? SecretGuardService::helperSecretFilter((string)($callerRecord['path'] ?? ''), (string)($callerRecord['agentId'] ?? ''), $callerId)
            : null;
        $out = [];
        foreach ($raw as $name) {
            $problem = self::secretKeyProblem($name, $vault, $callerAllow);
            if ($problem !== null) return [[], 'secretKeys: ' . $problem . ' Nothing was started.'];
            $out[(string)$name] = true;
        }
        $names = array_keys($out);
        sort($names, SORT_STRING);
        return [$names, null];
    }

    /**
     * The subject of the record for the first line of a task: kind `first_task`, with the title of the task as the title.
     * @return array<string,mixed>
     */
    private static function firstTaskAbout(string $id): array
    {
        // The title of the task (a sub-agent has one). A workspace with no task title gets a plain line without a title.
        $record = self::findRecord($id);
        $title = trim((string)(is_array($record['spawn'] ?? null) ? ($record['spawn']['task_title'] ?? '') : ''));
        return TmuxService::noticeAboutFor('first_task', $title !== '' ? ['title' => $title] : []);
    }

    /**
     * How the first line reaches a workspace that was just started: with a prompt flag it is the initial prompt (the
     * launcher reads PROMPT.once); without one it is typed into the pane once the pane is ready (R22), then checked
     * (#966). aicli_spawn_workspace and aicli_create_and_start_workspace (#937) both deliver the first task here.
     *
     * @param array<string,mixed> $started the result of startWorkspaceProcess()
     * @return array{0:string,1:string} the delivery state and a note for the caller ('' when there is none)
     */
    private static function deliverFirstLine(string $agentId, string $id, string $promptMode, array $started, string $firstLine, string $noun): array
    {
        $delivery = $promptMode !== AgentLaunchProfile::PROMPT_NONE ? 'initial_prompt' : 'pane_input';
        $deliveryNote = '';
        if ($started['ok'] && $promptMode === AgentLaunchProfile::PROMPT_NONE) {
            // #1226: an OpenCode 2 sub-agent closes its own "What's new" box before its task is typed; a person's workspace keeps it.
            $closeReleaseNotes = $agentId === 'opencode2' && $noun === 'sub-agent workspace';
            // #1288: the OpenCode 2 screen shows a built-in default model for a few seconds, and a message sent then runs on it.
            // The wait covers every OpenCode 2 start with a task: a helper, a script run and a top-level workspace that a tool made.
            // #1341: with no known model the footer must be steady first.
            $expect = $agentId === 'opencode2' ? (self::expectedOpencode2Model($id) ?? ['model' => '', 'names' => []]) : null;
            $typed = TmuxService::asNotice(self::firstTaskAbout($id), static fn(): bool => self::typeFirstLine($agentId, $id, $firstLine, null, $closeReleaseNotes, $expect));
            if (!$typed && self::$modelRefused !== null && $expect !== null) {
                $delivery = 'pane_input_pending';
                $wanted = $expect['names'] !== [] ? implode(' ', $expect['names']) : $expect['model'];
                $name = ConfigService::workspaceName($id);
                $title = ($name !== '' ? $name : $id) . ($wanted !== '' && Opencode2ModelState::footerUsable(self::$modelRefused)
                    ? ': OpenCode 2 started on ' . self::$modelRefused . ', not ' . $wanted . '. The task was not sent.'
                    : ': OpenCode 2 has no usable model. It shows "' . self::$modelRefused . '". The task was not sent.');
                $deliveryNote = $title . ' Choose the model in the workspace, then send: ' . $firstLine;
                LogService::log("OpenCode 2 helper $id shows '" . self::$modelRefused . "' and not '$wanted'; the task was not typed.", LogService::LOG_WARN, 'SpawnService');
                self::notify($title, 'Choose the model in the workspace, then send: ' . $firstLine, $id, '', self::NOTICE_ACTION, $name);
            } elseif (!$typed && self::$heldRefused !== null) {
                // #1388: the agent is at its usage limit. The first line waits in the hold queue and is typed by itself when the
                // workspace has quota again: the limit clears, or (OpenCode 2) the helper is switched to a model of another provider.
                $delivery = 'held_quota';
                $name = ConfigService::workspaceName($id);
                $label = $name !== '' ? $name : $id;
                $queued = self::queueHeldFirstLine($id, $firstLine, self::firstTaskAbout($id));
                $deliveryNote = self::heldFirstLineNote($agentId, $label, $queued, $firstLine);
                LogService::log("The first line for $id was not typed: the agent is at its usage limit. " . ($queued ? 'It waits in the hold queue.' : 'The hold queue did not take it.'), LogService::LOG_WARN, 'SpawnService');
                self::notify($label . ': the task was not typed, because the agent is at its usage limit.', $deliveryNote, $id, '', self::NOTICE_ACTION, $name);
            } elseif (!$typed) {
                $delivery = 'pane_input_pending';
                $deliveryNote = self::keepFirstLine($id, $firstLine, 'pending')
                    ? 'The prompt was not ready in time. The plugin types the first line by itself when the prompt is ready, within ' . intdiv(self::FIRST_LINE_KEEP_SECONDS, 60) . ' minutes, and sends you a message about it. Do not send it yourself.'
                    : 'The pane was not ready in time, so the first line was not typed. Use aicli_send_input to send: ' . $firstLine;
            } else {
                $seen = self::firstLineVisible($agentId, $id, $firstLine);
                if ($seen === false) {
                    $delivery = 'pane_input_lost';
                    self::keepFirstLine($id, $firstLine, 'lost');
                    $deliveryNote = 'The first line is not visible in the pane. A dialog may have taken it. Press Escape with aicli_send_input key:"Escape", then send: ' . $firstLine;
                } elseif ($seen === true) {
                    // #1390: the agent can reject the task at once (a wrong model name, no access, a usage limit). Watch the
                    // screen for a short time, and say so in the reply: a weak parent model does not read the screen itself.
                    $error = self::firstLineRejected($agentId, $id, $firstLine);
                    if ($error !== null) {
                        $delivery = 'task_failed';
                        $name = ConfigService::workspaceName($id);
                        $deliveryNote = self::taskFailedNote($name !== '' ? $name : $id, $error, $firstLine);
                        LogService::log("The agent of $id rejected its first line: " . mb_substr($error, 0, 200), LogService::LOG_WARN, 'SpawnService');
                        self::notify(($name !== '' ? $name : $id) . ': the agent rejected its task.', $deliveryNote, $id, '', self::NOTICE_ACTION, $name);
                    }
                }
            }
        } elseif (!$started['ok']) {
            $delivery = 'not_started';
            $deliveryNote = 'The ' . $noun . ' was saved but did not start (' . (string)($started['reason'] ?? 'unknown') . '). Use aicli_start_workspace to try again.';
        } else {
            // The agent took the task at launch, so no paste writes the record. The plugin writes it now (a null from the record changes nothing).
            AgentNoticeLog::write($id, $firstLine, self::firstTaskAbout($id));
            // #1390 #1391: the agent took the task at launch. Check that it shows on the screen and that the agent did not reject it.
            $check = self::launchPromptCheck($agentId, $id, $firstLine);
            if ($check !== null) {
                $name = ConfigService::workspaceName($id);
                $label = $name !== '' ? $name : $id;
                if ($check['kind'] === 'error') {
                    $delivery = 'task_failed';
                    $deliveryNote = self::taskFailedNote($label, $check['line'], $firstLine);
                    $title = $label . ': the agent rejected its task.';
                } else {
                    $delivery = 'task_not_seen';
                    $deliveryNote = self::taskNotSeenNote($label, $check['line'], $firstLine);
                    $title = $label . ': the task is not on the screen.';
                }
                LogService::log("Start check of $id: $delivery (" . mb_substr($check['line'], 0, 200) . ')', LogService::LOG_WARN, 'SpawnService');
                self::notify($title, $deliveryNote, $id, '', self::NOTICE_ACTION, $name);
            }
        }
        return [$delivery, $deliveryNote];
    }

    /** #1512: how long the plugin keeps a first line that a sub-agent could not take at its start. */
    public const FIRST_LINE_KEEP_SECONDS = 600;

    /** @var callable|null fn(string $id): int. Test seam: when something was last typed into the pane. */
    public static $firstLineTypedAt = null;

    private static function lastTypedIn(string $id): int
    {
        return self::$firstLineTypedAt !== null ? (int)(self::$firstLineTypedAt)($id) : QuotaHoldService::lastTyped($id);
    }

    /**
     * #1512: keep the first line of a sub-agent in its record. sweepFirstLines() goes on with it. `pending`: it was never typed. `lost`:
     * it was typed, and the screen did not show it. `mark` is the time of the last typing now, so later input of somebody else is seen.
     * A top-level workspace has no `spawn` data and no parent: false.
     */
    private static function keepFirstLine(string $id, string $firstLine, string $state): bool
    {
        if (!is_array(self::findRecord($id)['spawn'] ?? null)) return false;
        $keep = ['text' => $firstLine, 'state' => $state, 'since' => self::now(), 'mark' => self::lastTypedIn($id)];
        self::updateRecord($id, static function (array $rec) use ($keep): array {
            $since = (int)($rec['spawn']['first_line']['since'] ?? 0);
            if ($since > 0) $keep['since'] = $since;
            $rec['spawn']['first_line'] = $keep;
            return $rec;
        });
        return is_array(self::findRecord($id)['spawn']['first_line'] ?? null);
    }

    /**
     * #1512: go on with each kept first line (R22b). It is typed once, when the prompt is ready, and never into a sub-agent that works or
     * that got input from somebody else. The parent gets one message: the task arrived, or it did not.
     *
     * @return array{arrived:list<string>,failed:list<string>}
     */
    public static function sweepFirstLines(): array
    {
        $out = ['arrived' => [], 'failed' => []];
        try {
            foreach ((ConfigService::getWorkspaces()['sessions'] ?? []) as $w) {
                if (!is_array($w) || !self::isHelper($w) || !is_array($w['spawn']['first_line'] ?? null)) continue;
                $id = (string)($w['id'] ?? '');
                $end = self::firstLineStep($w, $w['spawn']['first_line']);
                if ($end === '') continue;
                self::updateRecord($id, static function (array $rec): array {
                    unset($rec['spawn']['first_line']);
                    return $rec;
                });
                if ($end === 'arrived' || $end === 'failed') {
                    $out[$end][] = $id;
                    self::tellParentAboutFirstLine($w, $end === 'arrived', (string)($w['spawn']['first_line']['text'] ?? ''));
                }
            }
        } catch (\Throwable $e) {
            // Advisory: the next tick tries again.
        }
        return $out;
    }

    /**
     * One step for one kept first line.
     *
     * @param array<string,mixed> $w
     * @param array<string,mixed> $line
     * @return string '' = keep it; 'arrived', 'failed' = done, tell the parent; 'over' = done, nothing to say
     */
    private static function firstLineStep(array $w, array $line): string
    {
        $id = (string)($w['id'] ?? '');
        $agentId = (string)($w['agentId'] ?? '');
        $text = (string)($line['text'] ?? '');
        $spawn = $w['spawn'];
        if ($text === '' || is_array($spawn['report'] ?? null) || in_array($spawn['state'] ?? '', ['reported_done', 'closed'], true)) return 'over';
        $tooOld = self::now() - (int)($line['since'] ?? 0) >= self::FIRST_LINE_KEEP_SECONDS;
        if (!ProcessManager::isRunning($id)) return $tooOld ? 'over' : '';
        if (self::firstLineVisible($agentId, $id, $text) === true) return 'arrived';
        if (self::lastTypedIn($id) > (int)($line['mark'] ?? 0)) return 'over';   // the parent or a person typed something
        $gate = self::gate($agentId, $id);
        if (!$gate['ready'] && in_array($gate['reason'], ['working', 'agent-busy'], true)) return 'arrived';
        if ($tooOld) return 'failed';
        if (($line['state'] ?? '') !== 'pending') return '';
        $expect = $agentId === 'opencode2' ? (self::expectedOpencode2Model($id) ?? ['model' => '', 'names' => []]) : null;
        $typed = TmuxService::asNotice(self::firstTaskAbout($id), static fn(): bool => self::typeFirstLine($agentId, $id, $text, 0, $agentId === 'opencode2', $expect));
        if (!$typed && self::$heldRefused !== null) return self::queueHeldFirstLine($id, $text, self::firstTaskAbout($id)) ? 'over' : 'failed';
        if ($typed && self::firstLineVisible($agentId, $id, $text) !== false) return 'arrived';
        // An Escape for the release notes, or a line that did not show: note the time, so this typing is not taken for somebody else's.
        self::keepFirstLine($id, $text, $typed ? 'lost' : 'pending');
        return '';
    }

    /** @param array<string,mixed> $w */
    private static function tellParentAboutFirstLine(array $w, bool $arrived, string $text): void
    {
        $id = (string)($w['id'] ?? '');
        $name = (string)($w['name'] ?? $id);
        $parentId = (string)($w['spawn']['parent'] ?? $w['createdBy'] ?? '');
        LogService::log($arrived ? "The first line reached $id after its start." : "The first line did not reach $id within " . self::FIRST_LINE_KEEP_SECONDS . ' s.', $arrived ? LogService::LOG_INFO : LogService::LOG_WARN, 'SpawnService');
        if ($parentId === '') return;
        $message = $arrived
            ? "Sub-agent '$name' has its task now. You do not have to send it."
            : "Sub-agent '$name' did not get its task: its prompt was not ready for " . intdiv(self::FIRST_LINE_KEEP_SECONDS, 60) . " minutes. Read its screen, close a window that covers the prompt, then send: $text";
        try {
            if (self::$parentNotifier !== null) (self::$parentNotifier)($id, $parentId, $message);
            else AgentRelayService::directMessageWithAbout($id, $parentId, $message, ['kind' => 'helper_task', 'facts' => ['helper' => $name, 'status' => $arrived ? 'arrived' : 'missing']]);
        } catch (\Throwable $e) { /* the log is the record */ }
    }

    /** The first line of a top-level workspace that gets a first task (#937). It has no report rule: it has no parent. */
    public const FIRST_LINE_TOP_LEVEL = 'Your task is in .aicli-task/TASK.md. Read it and do it.';

    /**
     * #937: the first task text of a top-level workspace, checked before anything is made. Same limits as a sub-agent task.
     *
     * @return string|null a refusal sentence, or null when the text is acceptable
     */
    public static function firstTaskError(string $task): ?string
    {
        if (self::length($task) > self::MAX_TASK_CHARS) {
            return 'The task is too long. The limit is ' . self::MAX_TASK_CHARS . ' characters. Put the long brief in a file in the folder and name the file in the task.';
        }
        if (preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $task)) {
            return 'The task contains a control character other than a new line or a tab. That is not allowed.';
        }
        return null;
    }

    /** True when $agentId is installed (the same probe as a spawn). */
    public static function agentInstalled(string $agentId): bool
    {
        $registry = AgentRegistry::getRegistry();
        if (!isset($registry[$agentId])) return false;
        return self::installedProbe() !== null ? (bool)(self::installedProbe())($agentId) : !empty($registry[$agentId]['is_installed']);
    }

    /**
     * #937: start a top-level workspace that a tool call just created, with an optional first task. The task goes the
     * same way as a spawn task: TASK.md and PROMPT.once in `.aicli-task` (git ignores the folder), the agent's prompt
     * mode, and the first line as the initial prompt or typed into the pane. The workspace is NOT a sub-agent: it has
     * no spawn record, no parent, no auto-close and no report rule. The record stays when the start fails.
     *
     * @param array<string,mixed> $record the saved workspace record
     * @return array<string,mixed>
     */
    public static function startNewTopLevel(array $record, string $task, string $creatorName): array
    {
        $id = (string)($record['id'] ?? '');
        $folder = (string)($record['path'] ?? '');
        $agentId = (string)($record['agentId'] ?? '');
        $name = (string)($record['name'] ?? $id);
        $task = rtrim(str_replace("\r\n", "\n", $task));
        $promptMode = AgentLaunchProfile::promptMode($agentId, AgentLaunchProfile::profileFor($agentId));
        $firstLine = self::FIRST_LINE_TOP_LEVEL;
        $filesNote = [];
        try {
            if (trim($task) !== '') {
                // The sweep must not start the workspace before its task and prompt mode are in place.
                AutoLaunchSuppression::suppress($id);
                if ($promptMode !== AgentLaunchProfile::PROMPT_NONE
                    && !ArgsService::saveIdArgs($id, ArgsService::getEffectiveArgs($folder, $agentId, $id), $promptMode)) {
                    AutoLaunchSuppression::clear($id);
                    return ['error' => 'The first task could not be prepared. The workspace was made but not started. Start it with aicli_start_workspace.', 'workspaceId' => $id];
                }
                $filesNote = self::writeTaskFiles($folder, $task, $promptMode !== AgentLaunchProfile::PROMPT_NONE, null, $agentId, '', 0, 0, $firstLine, false);
                if (isset($filesNote['error'])) {
                    AutoLaunchSuppression::clear($id);
                    return ['error' => $filesNote['error'] . ' The workspace was made but not started. Start it with aicli_start_workspace.', 'workspaceId' => $id];
                }
            }
            AutoLaunchSuppression::clear($id);
            $started = self::startWorkspaceProcess($id, $folder, $agentId, true);
            $delivery = 'no_task';
            $note = '';
            if (trim($task) !== '') {
                [$delivery, $note] = self::deliverFirstLine($agentId, $id, $promptMode, $started, $firstLine, 'workspace');
            } elseif (empty($started['ok'])) {
                $delivery = 'not_started';
                $note = 'The workspace was saved but did not start (' . (string)($started['reason'] ?? 'unknown') . '). Use aicli_start_workspace to try again.';
            }
            self::emit('workspace.created', ['workspaceId' => $id, 'agentId' => $agentId],
                "Workspace '$name' created and started by '$creatorName'",
                ['createdVia' => (string)($record['createdVia'] ?? ''), 'delivery' => $delivery, 'topLevel' => true]);
            $out = ['id' => $id, 'workspaceId' => $id, 'name' => $name, 'path' => $folder, 'agentId' => $agentId,
                'started' => !empty($started['ok']), 'taskDelivery' => $delivery, 'createdBy' => 'human',
                'createdVia' => (string)($record['createdVia'] ?? ''), 'createdViaName' => $creatorName, 'nextStep' => self::NEXT_STEP];
            if ($note !== '') $out['deliveryNote'] = $note;
            return $out;
        } catch (\Throwable $e) {
            AutoLaunchSuppression::clear($id);
            return ['error' => 'The workspace was made but could not be started: ' . self::safeText($e->getMessage(), 300), 'workspaceId' => $id];
        }
    }
    /** @return array<string,mixed> */
    /**
     * #783: the FIRST start of a new sub-agent or script run is always fresh (`_fresh_`): it is a new task, and a
     * resume could only pick an older conversation of the folder (or, before #783, another workspace's). A later
     * start of a closed workspace (aicli_start_workspace) resumes its own conversation (`auto`).
     */
    private static function startWorkspaceProcess(string $id, string $path, string $agentId, bool $fresh = false): array
    {
        $chatId = $fresh ? '_fresh_' : 'auto';
        if (self::$startRunner !== null) return (self::$startRunner)($id, $path, $agentId, $chatId);
        return TerminalService::startTerminal($id, $path, $chatId, $agentId, 'spawn');
    }

    /**
     * #966: whether the first line shows in the pane now (after a short wait). null when the pane cannot be read, so
     * a missing capture never claims a loss. Only the start of the line is compared, with white space collapsed.
     */
    /** #1390: how long the start watches the screen for an error after the first line. */
    public const START_CHECK_SECONDS = 12;
    /** #1390: an answer of the agent that means the task did not run. Kept narrow: a word in normal work must not match. */
    public const START_ERROR_RE = '/\bmodel failed\b|\bdoes not exist or you lack access\b|\bmodel\b[^.\n]{0,40}\b(?:not found|does not exist|is unavailable|not available|not supported)\b|\b(?:invalid|unknown|unsupported) model\b|\bModel unavailable\b|\busage limit (?:reached|exceeded)\b|\bquota exceeded\b|\binsufficient (?:credits|balance|quota)\b|\b(?:401|403)\b[^\n]{0,20}\b(?:Unauthorized|Forbidden)\b|\bauthentication (?:failed|error)\b/iu';

    /**
     * #1390: the first error row after the typed first line, while the screen is watched for START_CHECK_SECONDS, or null.
     * It stops at once when the first line is not on the screen.
     */
    private static function firstLineRejected(string $agentId, string $id, string $firstLine): ?string
    {
        $sleep = self::$sleeper ?? static function (int $ms): void { usleep($ms * 1000); };
        $norm = static fn(string $s): string => trim((string)preg_replace('/[\s│|┃]+/u', ' ', $s));
        $needle = mb_substr($norm($firstLine), 0, 24);
        if ($needle === '') return null;
        for ($round = 0; $round <= intdiv(self::START_CHECK_SECONDS, 2); $round++) {
            if ($round > 0) $sleep(2000);
            $screen = self::modelSwitchScreen($agentId, $id);
            $rows = preg_split('/\R/u', $screen) ?: [];
            $last = -1;
            foreach ($rows as $i => $row) if (strpos($norm((string)$row), $needle) !== false) $last = $i;
            if ($last < 0) return null;
            for ($i = $last + 1, $n = count($rows); $i < $n; $i++) {
                $row = $norm((string)$rows[$i]);
                if ($row !== '' && preg_match(self::START_ERROR_RE, $row) === 1) return mb_substr($row, 0, 300);
            }
            // The failed line can also stand before a copy of the task that the agent put back into its input box.
            for ($i = max(0, $last - 12); $i < $last; $i++) {
                $row = $norm((string)$rows[$i]);
                if ($row !== '' && preg_match(self::START_ERROR_RE, $row) === 1 && strpos(implode("\n", array_slice($rows, 0, $i)), $needle) !== false) return mb_substr($row, 0, 300);
            }
        }
        return null;
    }

    /** #1391: how long the start waits for a task given at launch to show on the screen. */
    public const START_WAIT_SECONDS = 30;

    /**
     * #1390 #1391: the check of a task that the agent took at launch. Wait until the task shows on the screen, then watch for an
     * error. null when all is well or the screen cannot be read; else the kind ('error' or 'not_seen') and the row to quote.
     *
     * @return array{kind:string,line:string}|null
     */
    private static function launchPromptCheck(string $agentId, string $id, string $firstLine): ?array
    {
        $sleep = self::$sleeper ?? static function (int $ms): void { usleep($ms * 1000); };
        $norm = static fn(string $s): string => trim((string)preg_replace('/[\s│|┃]+/u', ' ', $s));
        $needle = mb_substr($norm($firstLine), 0, 24);
        if ($needle === '') return null;
        // Bounded by a count of reads, not by the clock: right after the start the screen is still empty, so an empty screen
        // means "not drawn yet" and the start waits. A screen that stays empty the whole time gives no claim.
        $screen = '';
        $drawn = false;
        for ($i = 0; $i <= intdiv(self::START_WAIT_SECONDS, 2); $i++) {
            if ($i > 0) $sleep(2000);
            $read = self::modelSwitchScreen($agentId, $id);
            if (trim($read) === '') {
                // No terminal session at all (not a blank one that is still starting): there is nothing to wait for.
                if (self::$paneCapture === null && (string)(ProcessManager::findTmuxSessionForId($id)[0] ?? '') === '') return null;
                continue;
            }
            $drawn = true;
            $screen = $read;
            if (strpos($norm($screen), $needle) !== false) {
                $error = self::firstLineRejected($agentId, $id, $firstLine);
                return $error === null ? null : ['kind' => 'error', 'line' => $error];
            }
        }
        if (!$drawn) return null;
        $rows = array_values(array_filter(array_map($norm, preg_split('/\R/u', $screen) ?: []), static fn(string $r): bool => $r !== ''));
        $tail = implode(' / ', array_slice($rows, -3));
        return ['kind' => 'not_seen', 'line' => mb_substr($tail !== '' ? $tail : '(an empty screen)', 0, 300)];
    }

    /** #1391: what the parent reads when the task does not show on the screen. Pure. */
    public static function taskNotSeenNote(string $label, string $screenTail, string $firstLine): string
    {
        return $label . ': the task is not on the helper screen after ' . self::START_WAIT_SECONDS . ' seconds, so it does not run now. '
            . 'The screen ends with: "' . $screenTail . '". It may wait for an answer to a question. '
            . 'Read the screen with aicli_read_workspace_screen, answer or fix it with aicli_send_input, then send the task if it is not there: '
            . $firstLine . ' Or close the helper with aicli_stop_workspace.';
    }

    /** #1390: what the parent reads when the agent rejected the first line. Plain words and the next step. Pure. */
    public static function taskFailedNote(string $label, string $error, string $firstLine): string
    {
        return $label . ': the agent rejected its task, so the helper does not work now. It says: "' . $error . '". '
            . 'Fix the cause first. A wrong model name is the usual cause: use the exact model id from the agent\'s own model list. '
            . 'Then send the task again with aicli_send_input: ' . $firstLine . ' Or close the helper with aicli_stop_workspace and start a new one with the right model.';
    }

    /** #1390: the step that every start reply asks for. A parent must not report a helper as working before it did this. */
    public const NEXT_STEP = 'In about one minute, read the screen of this workspace with aicli_read_workspace_screen. Check that it shows the model you chose and that it works on the task. If it shows an error, a question or an empty prompt, fix it or close it. Do not report it as working before you checked.';

    private static function firstLineVisible(string $agentId, string $id, string $firstLine): ?bool
    {
        (self::$sleeper ?? static function (int $ms): void { usleep($ms * 1000); })(1200);
        try {
            $raw = self::$paneCapture !== null ? (string)(self::$paneCapture)($agentId, $id) : TmuxService::capturePaneRaw($agentId, $id);
            $screen = self::$paneCapture !== null ? $raw : TmuxService::plainPaneText($raw);
        } catch (\Throwable $e) {
            return null;
        }
        if (trim($screen) === '') return null;
        $norm = static fn(string $s): string => (string)preg_replace('/[\s│|]+/u', ' ', $s);
        $needle = trim(mb_substr($norm($firstLine), 0, 24));
        return $needle === '' ? null : strpos($norm($screen), $needle) !== false;
    }

    /** #1288: the model text of the OpenCode 2 footer line now on the screen, or null. */
    private static function footerModelText(string $agentId, string $id): ?string
    {
        try {
            $screen = self::$paneCapture !== null
                ? (string)(self::$paneCapture)($agentId, $id)
                : TmuxService::plainPaneText(TmuxService::capturePaneRaw($agentId, $id));
        } catch (\Throwable $e) {
            return null;
        }
        return Opencode2ModelState::footerModel($screen);
    }

    /**
     * #1288: the model an OpenCode 2 workspace should show in its footer, or null when no model is known.
     * `names` are the display names from the models cache (model, then provider); empty when they are unknown.
     * `soft` (#1341): it is only the model of the global config, so another steady model is accepted too.
     *
     * @return array{model:string,names:list<string>,soft?:bool}|null
     */
    private static function expectedOpencode2Model(string $id): ?array
    {
        if (self::$opencode2Expect !== null) return (self::$opencode2Expect)($id);
        try {
            $record = self::findRecord($id);
            $ocUser = (string)(getAICliConfig()['user'] ?? 'root');
            $home = UtilityService::getWorkDir($ocUser !== '' ? $ocUser : 'root') . '/home';
            $want = Opencode2ModelState::wanted($record, (string)($record['path'] ?? ''), $home);
            if ($want === null) {
                $global = Opencode2ModelState::expected($record, (string)($record['path'] ?? ''), $home);
                return $global === '' ? null : ['model' => $global, 'names' => Opencode2ModelState::displayNames($home, $global), 'soft' => true];
            }
            return ['model' => $want['model'], 'names' => Opencode2ModelState::displayNames($home, $want['model'])];
        } catch (\Throwable $e) {
            return null;
        }
    }

    public static function releaseNotesVisible(string $agentId, string $id): bool
    {
        try {
            $screen = self::$paneCapture !== null
                ? (string)(self::$paneCapture)($agentId, $id)
                : TmuxService::plainPaneText(TmuxService::capturePaneRaw($agentId, $id));
        } catch (\Throwable $e) {
            return false;
        }

        return preg_match("/What['’]s new in v?\d+\.\d+[^\r\n]*\R/i", $screen) === 1
            && preg_match('/\bok\s+enter\b[^\r\n]*\besc\b/i', $screen) === 1;
    }

    /**
     * Type the fixed first line into the pane of an agent that has no prompt flag (R22), as soon as the pane
     * is ready. The wait is bounded; the call does not block longer than PANE_WAIT_SECONDS (or $waitSeconds, 0 for
     * one check). CommandApprovalService types an approved command line through this method too.
     */
    /** #1388: keep a first line that the usage-limit hold refused, so the drain types it when the workspace has quota again. */
    private static function queueHeldFirstLine(string $id, string $firstLine, ?array $about = null): bool
    {
        try {
            if (self::$heldQueue !== null) return (bool)(self::$heldQueue)($id, $firstLine);
            return !empty(QuotaHoldService::enqueue($id, $firstLine, true, 'agent', self::callerId(), null, false, $about)['queued']);
        } catch (\Throwable $e) {
            return false;
        }
    }

    /** #1388: what the caller of a start reads when the usage limit held the first line. Plain words, with the next step. Pure. */
    public static function heldFirstLineNote(string $agentId, string $label, bool $queued, string $firstLine): string
    {
        $kept = $queued
            ? 'The plugin keeps the task and types it by itself when the workspace has quota again.'
            : 'The plugin could not keep the task. Send it again when the workspace has quota: ' . $firstLine;
        if ($agentId !== 'opencode2') {
            return $label . ': the agent is at its usage limit, so the task was not typed. ' . $kept;
        }
        return $label . ': the OpenCode Go usage limit is reached, so the task was not typed. ' . $kept
            . ' To go on now, switch the helper to a model that has quota, for example a free one: call aicli_send_input with command:true and the text "'
            . self::MODEL_SWITCH_EXAMPLE . '". The words after /models search the OpenCode 2 model list, and the first match is chosen.'
            . ($queued ? ' The task is then typed within about a minute.' : '');
    }

    /** #1388: the example in the notes. The Free Models Router of OpenRouter is on another provider than OpenCode Go. */
    public const MODEL_SWITCH_EXAMPLE = '/models Free Models Router';

    /**
     * #1388: switch an OpenCode 2 workspace to another model. Open the model list (ctrl+x m), type the search words, choose the first
     * match with Enter, and check that the footer shows the new model. The usage-limit hold does not stop it, because a model of
     * another provider is the way out of the limit. Text in the input box stays there.
     *
     * @return array{ok:bool,model?:string,before?:string,message:string}
     */
    public static function switchOpencode2Model(string $id, string $search): array
    {
        $agentId = 'opencode2';
        $search = trim((string)preg_replace('/\s+/u', ' ', $search));
        $words = array_values(array_filter(explode(' ', mb_strtolower($search)), static fn(string $w): bool => $w !== ''));
        if ($words === []) return ['ok' => false, 'message' => 'Name the model to choose after /models, for example "' . self::MODEL_SWITCH_EXAMPLE . '".'];
        $sleep = self::$sleeper ?? static function (int $ms): void { usleep($ms * 1000); };
        $before = Opencode2ModelState::footerModel(self::modelSwitchScreen($agentId, $id));
        if ($before === null) return ['ok' => false, 'message' => 'The OpenCode 2 status line is not on the screen, so the model was not changed. Try again in a few seconds.'];
        if (self::modelListShown($agentId, $id)) return ['ok' => false, 'message' => 'A model list or dialog is already open in the workspace. Close it with aicli_send_input key:"Escape", then try again.'];
        if ((self::modelSwitchStep($agentId, $id, 'list', '')['status'] ?? '') !== 'ok') return ['ok' => false, 'message' => 'The model list could not be opened.'];
        $open = false;
        for ($i = 0; $i < 5; $i++) {
            $sleep(1000);
            if (self::modelListShown($agentId, $id)) { $open = true; break; }
        }
        if (!$open) return ['ok' => false, 'message' => 'The model list did not open, so the model was not changed.'];
        if ((self::modelSwitchStep($agentId, $id, 'text', $search)['status'] ?? '') !== 'ok') {
            self::modelSwitchStep($agentId, $id, 'key', 'Escape');
            return ['ok' => false, 'message' => 'The search words could not be typed, so the model was not changed.'];
        }
        $match = false;
        for ($i = 0; $i < 3 && !$match; $i++) {
            $sleep(1000);
            foreach (preg_split('/\R/u', self::modelSwitchScreen($agentId, $id)) ?: [] as $row) {
                $lower = mb_strtolower((string)$row);
                if (preg_match('/\besc\s*$/u', $lower) === 1) continue;   // the search row itself
                $all = true;
                foreach ($words as $w) if (strpos($lower, $w) === false) { $all = false; break; }
                if ($all) { $match = true; break; }
            }
        }
        if (!$match) {
            self::modelSwitchStep($agentId, $id, 'key', 'Escape');
            return ['ok' => false, 'before' => $before, 'message' => 'No model in the OpenCode 2 list matches "' . $search . '". The model was not changed; it is still ' . $before . '.'];
        }
        self::modelSwitchStep($agentId, $id, 'key', 'Enter');
        $after = null;
        for ($i = 0; $i < 8; $i++) {
            $sleep(1000);
            $s = self::modelSwitchScreen($agentId, $id);
            if (self::modelListIn($s)) continue;
            $after = Opencode2ModelState::footerModel($s);
            if ($after !== null && $after !== $before) break;
        }
        if ($after === null || self::modelListShown($agentId, $id)) {
            return ['ok' => false, 'before' => $before, 'message' => 'The model list did not close after the choice. Check the workspace screen.'];
        }
        if (!Opencode2ModelState::footerUsable($after)) {
            return ['ok' => false, 'before' => $before, 'model' => $after, 'message' => 'OpenCode 2 now shows "' . $after . '", which is not a usable model. Choose another one.'];
        }
        LogService::log("OpenCode 2 workspace $id switched its model from '$before' to '$after' (search '$search').", LogService::LOG_INFO, 'SpawnService');
        return ['ok' => true, 'before' => $before, 'model' => $after, 'message' => 'The workspace now uses ' . $after . '.'];
    }

    /**
     * #1388: the screen of the workspace now, as plain text. It changes between two calls.
     *
     * @phpstan-impure
     */
    /**
     * #1393: the plain text of a workspace screen now ('' when it cannot be read).
     * @phpstan-impure
     */
    public static function screenOf(string $agentId, string $id): string
    {
        return self::modelSwitchScreen($agentId, $id);
    }

    private static function modelSwitchScreen(string $agentId, string $id): string
    {
        try {
            return self::$paneCapture !== null ? (string)(self::$paneCapture)($agentId, $id) : TmuxService::plainPaneText(TmuxService::capturePaneRaw($agentId, $id));
        } catch (\Throwable $e) {
            return '';
        }
    }

    /** #1388: true when the text shows the OpenCode 2 model list. Pure. */
    private static function modelListIn(string $screen): bool
    {
        return preg_match('/\bSearch models\b|\bconnect\s+integration\b/iu', $screen) === 1;
    }

    /**
     * #1388: true when the OpenCode 2 model list is on the screen now.
     *
     * @phpstan-impure
     */
    private static function modelListShown(string $agentId, string $id): bool
    {
        return self::modelListIn(self::modelSwitchScreen($agentId, $id));
    }

    /** #1388: one step of the model switch, with the origin that the usage-limit hold lets pass. */
    private static function modelSwitchStep(string $agentId, string $id, string $action, string $arg): array
    {
        if (self::$modelSwitchSender !== null) return (array)(self::$modelSwitchSender)($agentId, $id, $action, $arg);
        return TmuxService::asOrigin('model-switch', static function () use ($agentId, $id, $action, $arg): array {
            if ($action === 'list') return TmuxService::openOpencode2ModelList($agentId, $id);
            if ($action === 'text') return TmuxService::sendSpecialKey($agentId, $id, '', $arg);
            return TmuxService::sendSpecialKey($agentId, $id, $arg);
        });
    }

    public static function typeFirstLine(string $agentId, string $id, string $firstLine = self::FIRST_LINE, ?int $waitSeconds = null, bool $closeReleaseNotes = false, ?array $expect = null): bool
    {
        self::$modelRefused = null;
        self::$heldRefused = null;
        $wait = $waitSeconds ?? self::$paneWaitSeconds ?? self::PANE_WAIT_SECONDS;
        $start = self::now();
        // #1288: with an expected model, the pane may also wait for the footer to show it.
        $deadline = $start + $wait + ($expect !== null ? self::MODEL_WAIT_SECONDS : 0);
        $modelDeadline = $start + self::MODEL_WAIT_SECONDS;
        $sleep = self::$sleeper ?? static function (int $ms): void { usleep($ms * 1000); };
        $escapeSent = false;
        $shown = null;
        $shownSince = $start;
        do {
            if ($closeReleaseNotes && self::releaseNotesVisible($agentId, $id)) {
                if (!$escapeSent) {
                    $escapeSent = true;
                    if ((self::pressKey($agentId, $id, 'Escape')['status'] ?? '') !== 'ok') return false;
                    LogService::log("Closed OpenCode 2 release notes for helper $id.", LogService::LOG_DEBUG, "SpawnService");
                }
                $sleep(1000);
                continue;
            }
            if ($expect !== null) {
                $now = self::now();
                $footer = self::footerModelText($agentId, $id);
                if ($footer !== $shown) { $shown = $footer; $shownSince = $now; }
                if ($footer !== null) {
                    $names = array_values(array_filter((array)($expect['names'] ?? []), static fn($n): bool => is_string($n) && $n !== ''));
                    if (!Opencode2ModelState::footerUsable($footer)) {
                        $match = false;
                    } elseif ($names !== []) {
                        $lower = mb_strtolower($footer);
                        $match = true;
                        foreach ($names as $n) if (strpos($lower, mb_strtolower($n)) === false) { $match = false; break; }
                        if (!$match && !empty($expect['soft'])) $match = ($now - $shownSince) >= self::MODEL_SOFT_SECONDS;
                    } else {
                        $match = ($now - $shownSince) >= self::MODEL_STABLE_SECONDS;
                    }
                    if (!$match) {
                        if ($now >= $modelDeadline) {
                            self::$modelRefused = $footer;
                            return false;
                        }
                        $sleep(1000);
                        continue;
                    }
                }
                // No footer on the screen at all: the layout is unknown, so the normal readiness check decides.
            }
            $gate = self::gate($agentId, $id);
            if ($gate['ready'] && $expect !== null) {
                // #1341: the screen can be drawn between the footer read above and the ready check. Read the footer again, and
                // accept "no footer" only when it stays absent.
                if (self::footerModelText($agentId, $id) !== $shown) continue;
                if ($shown === null && (self::now() - $shownSince) < self::MODEL_STABLE_SECONDS) {
                    $sleep(1000);
                    continue;
                }
            }
            if ($gate['ready']) {
                $res = self::$paneTyper !== null
                    ? (self::$paneTyper)($agentId, $id, $firstLine, true)
                    : TmuxService::pasteAndConfirm($agentId, $id, $firstLine, true);
                // #1388: the usage-limit hold refused the text. That is not "the pane was not ready": the caller says why.
                if (($res['status'] ?? '') === 'held_quota' || ($res['reason'] ?? '') === 'quota-hold') self::$heldRefused = $res;
                return ($res['status'] ?? '') === 'ok';
            }
            $sleep(1000);
        } while (self::now() < $deadline);
        return false;
    }

    /**
     * Check a worktree request and compute where the worktree goes. Changes nothing.
     *
     * @param array<string,mixed> $req repo, branch, base, sparse
     * @return array<string,mixed>|array{error:string}
     */
    private static function planWorktree(array $req, string $agentId = ''): array
    {
        $repoIn = trim((string)($req['repo'] ?? ''));
        $branch = trim((string)($req['branch'] ?? ''));
        $base = trim((string)($req['base'] ?? ''));
        if ($repoIn === '' || $branch === '') return ['error' => 'A worktree needs a repo (the folder of a git repository) and a branch name.'];
        $repoRes = self::resolveFolder($repoIn, 'The repo');
        if (isset($repoRes['error'])) return $repoRes;
        $repo = $repoRes['path'];

        foreach (['branch' => $branch, 'base' => $base] as $label => $ref) {
            if ($ref === '' && $label === 'base') continue;
            if (preg_match('/^[A-Za-z0-9._\/-]{1,100}$/D', $ref) !== 1 || strpos($ref, '..') !== false || $ref[0] === '-' || $ref[0] === '/'
                || substr($ref, -1) === '/' || substr($ref, -5) === '.lock') {
                return ['error' => "The $label name '$ref' is not allowed. Use letters, digits and the characters . _ / - only, up to 100 characters, and no '..'."];
            }
        }
        $inside = self::git(['rev-parse', '--is-inside-work-tree'], $repo);
        if ($inside['rc'] !== 0 || trim($inside['out']) !== 'true') {
            return ['error' => "The repo '$repoIn' is not a git work tree."];
        }
        // #865 item 2: the folder name comes from the agent's profile, with a neutral default.
        $dirRel = AgentLaunchProfile::worktreeDir($agentId);
        // #865 decision B: no part of the worktree folder path may be a link. A link in the repo (it can be committed)
        // would send `git worktree add` and the .gitignore write to a folder somewhere else. Nothing has changed yet.
        $walk = $repo;
        foreach (explode('/', $dirRel) as $part) {
            $walk .= '/' . $part;
            if (is_link($walk)) return ['error' => "The worktree folder '$walk' is a link. It was not used. Nothing was started."];
            if (file_exists($walk) && !is_dir($walk)) return ['error' => "The worktree folder '$walk' is not a folder. Nothing was started."];
        }
        $parentIgnore = $repo . '/' . $dirRel . '/.gitignore';
        if (is_link($parentIgnore)) return ['error' => "The file '$parentIgnore' is a link. It was not used. Nothing was started."];
        if (file_exists($parentIgnore) && !is_file($parentIgnore)) return ['error' => "The path '$parentIgnore' exists and is not a regular file (a folder or a special file). It was not used. Nothing was started."];
        if (is_file($parentIgnore) && !self::hasIgnoreAll((string)@file_get_contents($parentIgnore))) {
            return ['error' => "The file '$parentIgnore' exists and does not ignore its folder. Add the line * to it, or remove it. Nothing was started."];
        }
        $dir = $repo . '/' . $dirRel . '/' . str_replace('/', '-', $branch);
        if (file_exists($dir)) return ['error' => "The worktree folder '$dir' exists already. Choose another branch name."];
        $exists = self::git(['show-ref', '--verify', '--quiet', 'refs/heads/' . $branch], $repo);
        if ($exists['rc'] === 0) return ['error' => "The branch '$branch' exists already. Choose another branch name."];
        if ($base === '') {
            // Name the branch that is checked out now, so the later "is it merged" check has a fixed ref.
            $head = self::git(['symbolic-ref', '--short', '-q', 'HEAD'], $repo);
            $base = $head['rc'] === 0 && trim($head['out']) !== '' ? trim($head['out']) : 'HEAD';
        }
        // #865 review 3: a base that commits `.aicli-task` (a file, a folder or a link) is refused before any side effect.
        // The worktree folder is the top of the new work tree, so the path is the root-relative name.
        $task = self::git(['ls-tree', '--full-tree', $base, '--', self::TASK_DIR], $repo);
        if ($task['rc'] !== 0) return ['error' => "git could not read the base '$base' to check it for '" . self::TASK_DIR . "'. Nothing was started."];
        if (trim($task['out']) !== '') {
            return ['error' => "The base '$base' holds a path '" . self::TASK_DIR . "' in git. The plugin keeps the task of a sub-agent there, and a committed file or link in that place could be read as the first prompt. Remove it from the repo, or use another base. Nothing was started."];
        }
        // #865 item 3: the sparse list of the call, else the repo file .aicli/worktree-sparse.
        $sparse = self::sparseList($req['sparse'] ?? null, $repo, $base);
        if (isset($sparse['error'])) return $sparse;
        return ['repo' => $repo, 'branch' => $branch, 'base' => $base, 'path' => $dir, 'dir_rel' => $dirRel, 'sparse' => $sparse['paths'], 'prefix' => $sparse['prefix']];
    }

    /** The repo file with the default sparse folders, one folder for each line. */
    public const SPARSE_FILE = '.aicli/worktree-sparse';

    /** The most sparse folders a worktree may list. */
    public const MAX_SPARSE = 50;

    /** The largest sparse file, in bytes. A larger file is an error, never a silent full checkout. */
    public const MAX_SPARSE_FILE = 65536;

    /** A line of input that is shown in a reply: printable ASCII only, cut at 60 characters. */
    private static function shortLine(string $line): string
    {
        $line = (string)preg_replace('/[^\x20-\x7E]/', '?', $line);
        return strlen($line) > 60 ? substr($line, 0, 60) . '...' : $line;
    }

    /**
     * Check the sparse folder list of a worktree request. A folder is a repo-relative path of plain characters:
     * no dot-dot, no dot part, no leading dash or slash. The list from the call wins; without one the repo file is
     * read. An empty list means a full checkout. Every folder must be a folder (a tree) in the base ref: `git ls-tree
     * -d <base> -- <path>` (#865 decision F), so `.`, a file name and a missing folder are refused before any side effect.
     *
     * @param mixed $given the `sparse` value of the call (a list of strings) or null
     * @return array{paths:list<string>,prefix:string}|array{error:string}
     */
    private static function sparseList($given, string $repo, string $base): array
    {
        $raw = [];
        if (is_array($given)) {
            $raw = array_map('strval', array_values($given));
        } elseif ($given !== null && $given !== '') {
            return ['error' => 'The sparse value must be a list of folder names in the repo.'];
        } else {
            $file = $repo . '/' . self::SPARSE_FILE;
            if (is_link($file)) return ['error' => "The sparse file '$file' is a link. It was not used. Nothing was started."];
            if (is_file($file)) {
                if ((int)@filesize($file) > self::MAX_SPARSE_FILE) {
                    return ['error' => "The sparse file '$file' is larger than " . (self::MAX_SPARSE_FILE / 1024) . ' KB. Make it smaller, or give the sparse list in the call. Nothing was started.'];
                }
                $raw = preg_split('/\R/', (string)@file_get_contents($file)) ?: [];
            }
        }
        $paths = [];
        foreach ($raw as $line) {
            $line = trim($line);
            if ($line === '' || $line[0] === '#') continue;
            $line = rtrim($line, '/');
            $bad = $line === '' || preg_match('#^[A-Za-z0-9._][A-Za-z0-9._/ -]{0,199}$#D', $line) !== 1 || strpos($line, '//') !== false;
            foreach (explode('/', $line) as $seg) if ($seg === '.' || $seg === '..') $bad = true;
            if ($bad) {
                return ['error' => "The sparse folder '" . self::shortLine($line) . "' is not allowed. Use a folder path inside the repo: letters, digits and the characters . _ / - only, and no '.' or '..' part."];
            }
            $paths[] = $line;
        }
        if (count($paths) > self::MAX_SPARSE) return ['error' => 'The sparse list has more than ' . self::MAX_SPARSE . ' folders.'];
        $paths = array_values(array_unique($paths));
        foreach ($paths as $p) {
            $t = self::git(['ls-tree', '-d', $base, '--', $p], $repo);
            if ($t['rc'] !== 0) return ['error' => "git could not read the base '$base' to check the sparse folder '" . self::shortLine($p) . "'. Nothing was started."];
            $first = trim((string)strtok($t['out'], "\n"));
            if ($first === '') return ['error' => "The sparse folder '" . self::shortLine($p) . "' does not exist in '$base'. Nothing was started."];
            if (preg_match('/^\d+ tree /', $first) !== 1) return ['error' => "The sparse entry '" . self::shortLine($p) . "' is not a folder in '$base'. Nothing was started."];
        }
        // The paths of `sparse-checkout set` are relative to the top of the git work tree, the paths above to the repo folder.
        $prefix = '';
        if ($paths !== []) {
            $pre = self::git(['rev-parse', '--show-prefix'], $repo);
            if ($pre['rc'] === 0) $prefix = trim($pre['out']);
        }
        return ['paths' => $paths, 'prefix' => $prefix];
    }

    /**
     * Make the worktree: `git worktree add <dir> -b <branch> <base>`. Never push, merge or reset.
     *
     * @param array<string,mixed> $plan
     * @return array<string,mixed>
     */
    private static function makeWorktree(array $plan): array
    {
        $parent = dirname($plan['path']);
        if (!is_dir($parent) && !@mkdir($parent, 0775, true) && !is_dir($parent)) {
            return ['error' => "Could not create the folder '$parent' for the worktree."];
        }
        // #865 decision B: just before the first git write, the real path of the parent must be the repo plus the folder.
        if (defined('AICLI_TEST_TMP') && self::$afterCheck !== null) (self::$afterCheck)('worktree-parent');
        $expected = (string)@realpath($plan['repo']) . '/' . $plan['dir_rel'];
        if (@realpath($parent) !== $expected) {
            return ['error' => "The worktree folder '$parent' does not lead to '$expected' (a link in the path). It was not used. Nothing was started."];
        }
        // #865 review 4: the ignore file is written BEFORE `git worktree add`, so a failure leaves no orphan worktree or branch.
        $ign = self::writeParentIgnore($parent);
        if ($ign !== null) return ['error' => $ign . ' Nothing was started.'];
        $sparse = $plan['sparse'] ?? [];
        // #865 item 3: with a sparse list the worktree is made without a checkout, the sparse folders are set, and only
        // then the files are checked out, so the files outside the list are never written to the disk.
        $add = ['worktree', 'add'];
        if ($sparse !== []) $add[] = '--no-checkout';
        $r = self::git(array_merge($add, [$plan['path'], '-b', $plan['branch'], $plan['base']]), $plan['repo']);
        if ($r['rc'] !== 0) {
            // #865 third review 3: git can fail after it made the branch (a failing checkout filter). planWorktree showed that the
            // branch did not exist before, so it is ours: remove a half-made worktree and the branch, and say what is true.
            $left = '';
            $exists = self::git(['show-ref', '--verify', '--quiet', 'refs/heads/' . $plan['branch']], $plan['repo']);
            if (is_dir($plan['path'])) {
                $rmw = self::git(['worktree', 'remove', '--force', $plan['path']], $plan['repo']);
                if ($rmw['rc'] !== 0) $left .= ' The half-made worktree ' . $plan['path'] . ' could not be removed. Remove it by hand.';
            }
            self::git(['worktree', 'prune'], $plan['repo']);
            if ($exists['rc'] === 0) {
                $brd = self::git(['branch', '-D', $plan['branch']], $plan['repo']);
                $left .= $brd['rc'] === 0 ? ' The branch ' . $plan['branch'] . ' that git made was removed.' : ' The branch ' . $plan['branch'] . ' could not be removed. Remove it by hand.';
            }
            return ['error' => 'git could not make the worktree (base ' . $plan['base'] . '). Check that the base exists. Nothing was started.' . $left];
        }
        if ($sparse !== []) {
            $prefix = (string)($plan['prefix'] ?? '');
            $set = self::git(array_merge(['sparse-checkout', 'set', '--cone', '--'], array_map(static fn(string $p): string => $prefix . $p, $sparse)), $plan['path']);
            $co = $set['rc'] === 0 ? self::git(['checkout', '-f', $plan['branch']], $plan['path']) : $set;
            if ($co['rc'] !== 0) {
                // Take the half-made worktree away again: nothing is in it yet that a person wrote. Say what is true.
                $rm = self::git(['worktree', 'remove', '--force', $plan['path']], $plan['repo']);
                $br = $rm['rc'] === 0 ? self::git(['branch', '-D', $plan['branch']], $plan['repo']) : ['rc' => 1, 'out' => ''];
                if ($rm['rc'] !== 0) {
                    return ['error' => 'git could not apply the sparse folders, and could not remove the half-made worktree ' . $plan['path'] . ' (branch ' . $plan['branch'] . '). Remove them by hand. Nothing was started.'];
                }
                if ($br['rc'] !== 0) {
                    return ['error' => 'git could not apply the sparse folders. The worktree was removed, but the branch ' . $plan['branch'] . ' could not be removed. Remove it by hand. Nothing was started.'];
                }
                return ['error' => 'git could not apply the sparse folders to the worktree. The worktree and its branch were removed. Nothing was started.'];
            }
        }
        return ['ok' => true];
    }

    /**
     * Write a file without following a link at its name: refuse a link, write to a new temporary name in the same
     * folder (exclusive create, so an existing name is never opened), then rename it over the target. A rename
     * replaces a link and never follows it.
     */
    public static function writeNoFollow(string $file, string $body, int $mode = 0600): bool
    {
        if (is_link($file)) return false;
        $tmp = dirname($file) . '/.tmp-' . bin2hex(random_bytes(6));
        // The mode is set when the file is made (through the umask), never afterwards by its name: a name can be
        // swapped for a link between two calls, and a chmod by name would then change the target (fourth review, 1).
        $old = umask(0777 & ~$mode);
        try {
            $h = @fopen($tmp, 'x');
        } finally {
            umask($old);
        }
        if ($h === false) return false;
        $ok = fwrite($h, $body) === strlen($body);
        fclose($h);
        if (defined('AICLI_TEST_TMP') && self::$afterCheck !== null) (self::$afterCheck)('write:' . $tmp);
        if (!$ok || !@rename($tmp, $file)) {
            @unlink($tmp);
            return false;
        }
        return true;
    }

    /** @var callable|null fn(string $what): void. A test swaps a folder for a link in the gap between a check and its use. PHPUnit only. */
    public static $afterCheck = null;

    /**
     * Enter $dir and run $fn there, with relative names only. The folder of a run belongs to a person, so between a
     * check and its use the person could swap it for a link. After the chdir the plugin asks the kernel where it is:
     * getcwd() must be $expected (a path built from the resolved parent, not by following $dir), and the folder must
     * be a real folder, and, when $rootOwned, owned by the user that runs the plugin. Anything else gives
     * [false, null] and $fn does not run (security review of #745, finding C1).
     *
     * @param callable():mixed $fn
     * @return array{0:bool,1:mixed}
     */
    private static function inDir(string $dir, string $expected, bool $rootOwned, callable $fn): array
    {
        $previous = getcwd();
        if (!@chdir($dir)) return [false, null];
        try {
            if (getcwd() !== $expected) return [false, null];
            $st = @lstat('.');
            if ($st === false || ($st['mode'] & 0170000) !== 0040000) return [false, null];
            if ($rootOwned && \function_exists('posix_geteuid') && $st['uid'] !== posix_geteuid()) return [false, null];
            return [true, $fn()];
        } finally {
            if ($previous !== false) @chdir($previous);
        }
    }

    /**
     * Write files into <folder>/.aicli-task and nowhere else. Returns null on success, else one sentence.
     *
     * @param array<string,string> $files file name (no path) => content
     */
    private static function writeInTaskDir(string $folder, array $files): ?string
    {
        $real = @realpath($folder);
        if ($real === false || !is_dir($real)) return "The folder '$folder' cannot be used.";
        $dir = $real . '/' . self::TASK_DIR;
        // The task folder may be a link that someone planted (the folder of a run belongs to a person, and root writes
        // here). A link, a file or a folder of another owner is refused.
        if (is_link($dir)) return "The task folder '$dir' is a link. It was not used.";
        if (file_exists($dir) && !is_dir($dir)) return "The task folder '$dir' is not a folder.";
        if (is_dir($dir)) {
            $owner = @fileowner($dir);
            if ($owner === false || (\function_exists('posix_geteuid') && $owner !== posix_geteuid())) {
                return "The task folder '$dir' belongs to another user. It was not used.";
            }
        } elseif (!@mkdir($dir, 0700, true) && !is_dir($dir)) {
            return "Could not create the task folder '$dir'.";
        }
        if (defined('AICLI_TEST_TMP') && self::$afterCheck !== null) (self::$afterCheck)('task');
        // Every later step uses names relative to the folder that was entered, and chmod('.').
        [$entered, $failed] = self::inDir($dir, $dir, true, static function () use ($files): ?string {
            @chmod('.', 0700);
            foreach ($files as $name => $body) {
                if (!self::writeNoFollow($name, $body)) return "Could not write '$name' in the task folder (a link in the way, or no permission).";
            }
            return null;
        });
        if (!$entered) return "The task folder '$dir' changed while it was used (it may have been replaced by a link). Nothing was written.";
        return is_string($failed) ? $failed : null;
    }

    /**
     * SWITCH_AGENT.md (#976): write files into the task folder of a workspace that a person opened, with every check of writeInTaskDir()
     * (no link, own folder, private mode). null = written, else the reason in words.
     *
     * @param array<string,string> $files name => content
     */
    public static function writeTaskFolderFiles(string $folder, array $files): ?string
    {
        return self::writeInTaskDir($folder, $files);
    }

    /**
     * Take back the auto-launch mark that THIS call set. This is an undo, not a start: it clears the mark only when it was
     * not there before the call (a workspace stopped on purpose keeps its mark). The guard test of the marker lists this
     * method by name; no other part of closeHelper may clear it.
     */
    private static function undoOwnMark(string $id, bool $wasSuppressed): void
    {
        if (!$wasSuppressed) AutoLaunchSuppression::clear($id);
    }

    /**
     * Undo a spawn that failed after its record was saved: the record, the saved flags, the hold mark and, for a worktree
     * that this call made, the worktree and its branch (the same way as the sparse failure path). Says what is true.
     *
     * @param array<string,mixed>|null $worktree the plan of a worktree made by this call
     */
    private static function rollbackSpawn(string $id, ?array $worktree): string
    {
        $parts = [];
        $removed = false;
        try {
            $workspaces = ConfigService::getWorkspaces();
            $remaining = array_values(array_filter($workspaces['sessions'] ?? [], static fn($w): bool => is_array($w) && (string)($w['id'] ?? '') !== $id));
            $removed = (bool)ConfigService::saveWorkspaces(['sessions' => $remaining, 'activeId' => $workspaces['activeId'] ?? null], [$id]);
        } catch (\Throwable $e) {
            $removed = false;
        }
        ArgsService::deleteIdArgs($id);
        if ($removed) {
            $parts[] = 'The workspace record was removed.';
            self::undoOwnMark($id, false);
        } else {
            // #865 third review 2: the hold mark STAYS, so the auto-launch sweep does not start the leftover record.
            $parts[] = "The workspace record '$id' could not be removed, so it stays held and is not started. Remove it by hand.";
        }
        if ($worktree !== null) $parts[] = self::undoWorktree($worktree);
        return 'Nothing was started. ' . implode(' ', $parts);
    }

    /**
     * Undo a spawn that failed BEFORE its record was saved: the hold mark of this call, and the worktree and branch that
     * this call made. There is no record to remove. Says what is true.
     *
     * @param array<string,mixed>|null $worktree
     */
    private static function undoWithoutRecord(string $id, ?array $worktree): string
    {
        if ($id !== '') self::undoOwnMark($id, false);
        return 'Nothing was started.' . ($worktree !== null ? ' ' . self::undoWorktree($worktree) : '');
    }

    /**
     * Remove the worktree and the branch that this call made. Returns one sentence that says what is true.
     *
     * @param array<string,mixed> $worktree the plan of the worktree
     */
    private static function undoWorktree(array $worktree): string
    {
        $rm = self::git(['worktree', 'remove', '--force', (string)$worktree['path']], (string)$worktree['repo']);
        if ($rm['rc'] !== 0) {
            return 'The worktree ' . $worktree['path'] . ' (branch ' . $worktree['branch'] . ') could not be removed. Remove them by hand.';
        }
        $br = self::git(['branch', '-D', (string)$worktree['branch']], (string)$worktree['repo']);
        return $br['rc'] === 0 ? 'The worktree and its branch were removed.' : 'The worktree was removed, but the branch ' . $worktree['branch'] . ' could not be removed. Remove it by hand.';
    }

    /** #865 and #1032: task-file branch rules. The helper commits; its parent pushes the branch. @param array<string,mixed> $worktree */
    private static function branchRules(array $worktree, string $agentId): string
    {
        $branch = (string)$worktree['branch'];
        $base = (string)$worktree['base'];
        $out = "\n---\nBranch rules (written by the plugin):\n- Work only in this worktree, on the branch '$branch'. Commit your work on that branch.\n";
        // #896: a repo with no remote `origin` has nowhere to push, so that rule would stop the helper.
        $hasOrigin = self::git(['remote', 'get-url', 'origin'], (string)$worktree['repo'])['rc'] === 0;
        if (AgentLaunchProfile::pushRule($agentId) === AgentLaunchProfile::PUSH_NONE || !$hasOrigin) {
            $out .= "- Do not push. Your parent takes the branch from the local repo, then pushes it when an origin is available.\n";
        } else {
            $out .= "- Do not push. Your parent pushes your branch after your work.\n";
        }
        $out .= "- Never push to '$base', to main or to master.\n";
        return $out . "- Leave the folder " . self::TASK_DIR . "/ alone. Git ignores it.\n";
    }

    /**
     * Write the task files into the sub-agent's folder: TASK.md (the brief), a .gitignore with the line `*` (so git
     * ignores the whole task folder, also the .gitignore itself) and, when the agent takes a first prompt, PROMPT.once
     * (the fixed first line). #865 decision A: nothing is written to `.git/info/exclude` any more.
     *
     * @return array{note?:string}|array{error:string}
     */
    private static function writeTaskFiles(string $folder, string $task, bool $withPrompt, ?array $worktree = null, string $agentId = '',
        string $taskDir = '', int $uid = 0, int $gid = 0, string $firstLine = self::FIRST_LINE, bool $withReport = true): array
    {
        if ($taskDir !== '') {
            // R18: the task of a run as the run user goes to its private folder (root owned until it is handed over).
            // Nothing is written into the run folder, which the run user can change.
            $private = ['TASK.md' => $task . "\n"];
            if ($withPrompt) $private['PROMPT.once'] = $firstLine;
            foreach ($private as $name => $body) {
                if (!RunUserService::writeTaskFile($taskDir, $name, $body, $uid, $gid)) {
                    return ['error' => "Could not write '$name' in the private task folder."];
                }
            }
            return [];
        }
        $files = ['TASK.md' => $task . "\n" . ($worktree !== null ? self::branchRules($worktree, $agentId) : '') . ($withReport ? self::REPORT_RULES : ''), '.gitignore' => self::IGNORE_ALL];
        if ($withPrompt) $files['PROMPT.once'] = $firstLine;
        $err = self::writeInTaskDir($folder, $files);
        if ($err !== null) return ['error' => $err];
        return [];
    }

    /** The content of every .gitignore that the plugin writes: ignore everything in the folder, itself included. */
    public const IGNORE_ALL = "*\n";

    /**
     * #865 decision A: put a .gitignore with `*` into the worktree parent folder (`<repo>/<worktree.dir>/`). Git then
     * ignores every worktree under it, so `git add -A` in the checkout of the repo, or in a larger repo that holds
     * it, records no gitlink. Why not `.git/info/exclude`: it is the file of the repo that holds `.git`, so it does
     * not work for a repo inside a larger repo, and writing it meant opening a folder that a person may control.
     * An existing .gitignore that is not exactly this one is refused by planWorktree() before any side effect.
     */
    private static function writeParentIgnore(string $parent): ?string
    {
        $file = $parent . '/.gitignore';
        if (is_link($file)) return "The file '$file' is a link. It was not used.";
        if (file_exists($file) && !is_file($file)) return "The path '$file' exists and is not a regular file. It was not used.";
        if (is_file($file) && self::hasIgnoreAll((string)@file_get_contents($file))) return null;
        if (!self::writeNoFollow($file, self::IGNORE_ALL, 0644)) return "Could not write '$file'.";
        return null;
    }

    private static function hasIgnoreAll(string $content): bool
    {
        foreach (preg_split('/\R/', $content) ?: [] as $line) if (trim($line) === '*') return true;
        return false;
    }
    // ======================================================================
    // Slice (c): aicli_start_workspace and aicli_stop_workspace
    // ======================================================================

    /**
     * Start a closed workspace. Any caller may start any existing workspace (John, 2026-10-24, issue #542;
     * "Start without the sub-agent switch" in the spec). It does not need the sub-agent switch
     * `spawn_enabled`: that switch guards the creation of sub-agents. It does not need the caller to be the
     * creator: a start only opens a closed workspace and deletes nothing. The stop rule is unchanged.
     * It clears the "closed on purpose" mark and starts the workspace once, under the normal launch lock.
     * The start path keeps every guard of the Manager start (agent upgrade, home merge, storage).
     *
     * @return array<string,mixed>
     */
    public static function startWorkspace(string $id): array
    {
        try {
            $id = trim($id);
            $record = self::findRecord($id);
            if ($record === null) return ['error' => "No workspace with id '$id' was found."];
            $name = (string)($record['name'] ?? $id);
            $path = (string)($record['path'] ?? '');
            $agentId = (string)($record['agentId'] ?? '');
            if ($path === '' || $agentId === '') return ['error' => "Workspace '$name' has no folder or agent on record, so it cannot start."];
            if (ConfigService::isWorkspaceRemoved($id)) return ['error' => "Workspace '$name' is being removed. It cannot start."];
            // #1195: "already running" only when the agent session AND its terminal bridge are both alive. A live agent
            // without its bridge is attached again, and a bridge without its agent is ended and started (startTerminal).
            if ((self::$bridgeStateProbe !== null ? (self::$bridgeStateProbe)($id) : TerminalService::liveBridgeState($id)) === 'reuse'
                && ProcessManager::isRunning($id)) {
                return ['workspaceId' => $id, 'name' => $name, 'started' => false, 'alreadyRunning' => true];
            }
            // The workspace of a script run that reported has no launch files left. It is not started again (the browser path has the same rule).
            // A live session may still be attached.
            $refusal = AgentRunService::restartRefusal($id, true);
            if ($refusal !== null) return ['error' => $refusal, 'workspaceId' => $id];
            AutoLaunchSuppression::clear($id);
            $r = self::startWorkspaceProcess($id, $path, $agentId);
            if (empty($r['ok'])) {
                return ['error' => "Workspace '$name' did not start (" . (string)($r['reason'] ?? 'unknown') . ').', 'workspaceId' => $id];
            }
            if (self::isHelper($record)) {
                // A restarted sub-agent is not "done" any more, and the sweep must not close it again at once.
                self::updateRecord($id, static function (array $rec): array {
                    $rec['spawn']['state'] = 'starting';
                    unset($rec['spawn']['close_pending'], $rec['spawn']['close_wait']);
                    return $rec;
                });
            }
            return ['workspaceId' => $id, 'name' => $name, 'started' => true, 'alreadyRunning' => false];
        } catch (\Throwable $e) {
            return ['error' => 'The workspace could not be started: ' . self::safeText($e->getMessage(), 300)];
        }
    }

    /**
     * Stop a workspace that the caller created (spec R2, decision 2). A person may stop any workspace.
     * A sub-agent with autoClose is closed for good (R14, R17): stopped, removed from the list, and its worktree
     * removed when merged and clean. No approval step: only the creator or a person gets here. Any other
     * workspace is stopped and kept; its record and files stay.
     *
     * @return array<string,mixed>
     */
    public static function stopWorkspace(string $id): array
    {
        try {
            // #779 (John, 2026-10-26): the creator may close a workspace it made with no approval, also while
            // "Let agents start sub-agent workspaces" is off. The switch guards making sub-agents, not closing them;
            // refuseUnlessCreator() below still refuses every other agent. A person may stop any workspace.
            $id = trim($id);
            $record = self::findRecord($id);
            if ($record === null) return ['error' => "No workspace with id '$id' was found. It may be closed already."];
            $refusal = self::refuseUnlessCreator($record);
            if ($refusal !== null) return ['error' => $refusal];
            $name = (string)($record['name'] ?? $id);

            // R26 (#1089, John 2026-11-25): a stopped sub-agent leaves the list, also without autoClose. A kept
            // record only showed a "closed" row that could start it again and use quota.
            if (self::isHelper($record)) {
                return self::closeHelper($id, empty($record['spawn']['auto_close']));
            }
            // #1463: first the mark, then the check. A start that failed is tried again by the plugin service; without the mark
            // the workspace would start again after "already stopped".
            AutoLaunchSuppression::suppress($id);
            if (!ProcessManager::isRunning($id)) {
                BackgroundJobService::workspaceClosed($id);
                return ['workspaceId' => $id, 'name' => $name, 'stopped' => false, 'alreadyStopped' => true, 'removed' => false];
            }
            $closed = self::closeProcess($id, (string)($record['agentId'] ?? ''), (string)($record['path'] ?? ''));
            if (($closed['status'] ?? '') !== 'ok') {
                return ['error' => (string)($closed['message'] ?? "Workspace '$name' could not be closed.")];
            }
            return ['workspaceId' => $id, 'name' => $name, 'stopped' => true, 'alreadyStopped' => false, 'removed' => false];
        } catch (\Throwable $e) {
            return ['error' => 'The workspace could not be stopped: ' . self::safeText($e->getMessage(), 300)];
        }
    }

    /**
     * The graceful close the drawer uses (Ctrl-C twice, scrape the resume id, stop), serialised by the launch lock.
     *
     * @return array<string,mixed>
     */
    public static function closeProcess(string $id, string $agentId, string $path): array
    {
        if (self::$closeRunner !== null) return (self::$closeRunner)($id, $agentId, $path);
        // #1130: inside a hidden view with its own process list, the close of ANOTHER workspace would find no session and
        // report "already stopped" for a workspace that still runs. Say plainly that it cannot be seen from here.
        $ownId = '';
        if (ProcessManager::runsInsideView(RunUserService::procRoot())) {
            try { $ownId = self::callerId(); } catch (\Throwable $e) { /* a refused identity is not this workspace */ }
        }
        if (ProcessManager::runsInsideView(RunUserService::procRoot()) && $ownId !== $id) {
            return ['status' => 'error', 'reason' => 'not_visible_from_view',
                'message' => 'This workspace cannot be seen or closed from inside a hidden view: the view has its own process list. Close it from the browser, or from a workspace that is not in a hidden view.'];
        }
        if (!class_exists('\\AICliAgents\\Handlers\\TerminalHandler')) {
            require_once __DIR__ . '/../handlers/TerminalHandler.php';
        }
        // The browser close sends the folder and the agent; the handler reads them from the request.
        $saved = [$_GET['path'] ?? null, $_GET['agentId'] ?? null];
        $_GET['path'] = $path;
        $_GET['agentId'] = $agentId;
        try {
            $r = \AICliAgents\Handlers\TerminalHandler::handle('graceful_close', $id);
        } finally {
            foreach (['path', 'agentId'] as $i => $k) {
                if ($saved[$i] === null) unset($_GET[$k]); else $_GET[$k] = $saved[$i];
            }
        }
        return is_array($r) ? $r : ['status' => 'error', 'message' => 'The close gave no answer.'];
    }

    // ======================================================================
    // Slice (d): aicli_finish_task, the close of a sub-agent, and autoClose
    // ======================================================================

    /**
     * A sub-agent or script-run workspace reports its task as finished. A sub-agent writes RESULT.json, records
     * `workspace.task_reported`, and sends its parent a Relay message. A run delegates to AgentRunService so it
     * updates the Notebook and the run records. Neither path closes its own pane; the supervisor does that later.
     *
     * @return array<string,mixed>
     */
    public static function finishTask(string $status, string $summary): array
    {
        try {
            $callerId = self::callerId();
            $record = self::findRecord($callerId);
            $spawn = is_array($record['spawn'] ?? null) ? $record['spawn'] : [];
            if (is_array($spawn['runUserSignIn'] ?? null)) {
                return ['error' => 'A sign-in workspace does not report a script run. Close it after sign-in.'];
            }
            $runId = (string)($spawn['run']['runId'] ?? '');
            if ($runId !== '') {
                if ($callerId === '' || !self::isHelper($record)) {
                    return ['error' => 'Only a run workspace can submit this report.'];
                }
                $status = strtolower(trim($status));
                if (!in_array($status, ['done', 'failed', 'blocked'], true)) {
                    return ['error' => "The status '$status' is not valid. Use done, failed or blocked."];
                }
                $summary = trim($summary);
                if ($summary === '') return ['error' => 'Give a short summary of what you did, or why you could not finish.'];
                $jobs = self::finishTaskBackgroundJobs($callerId, $summary, AgentRunService::REPORT_MAX_CHARS);
                if (isset($jobs['error'])) return ['error' => (string)$jobs['error']];
                $summary = (string)$jobs['summary'];
                // #915: a run report is kept whole (the Notebook card holds it), so its limit is the run limit.
                if (self::length($summary) > AgentRunService::REPORT_MAX_CHARS) {
                    return ['error' => 'The report is too long. The limit is ' . AgentRunService::REPORT_MAX_CHARS . ' characters. Put the detail in a file and name the file.'];
                }
                $safe = self::safeText($summary, AgentRunService::REPORT_MAX_CHARS);
                if ($safe === '') return ['error' => 'The summary could not be checked for secrets, so nothing was saved. Try again.'];
                return AgentRunService::reportFromWorkspace($callerId, $runId, $status, $safe);
            }
            if (!self::enabled()) return ['error' => self::disabledMessage()];
            if ($callerId === '' || !self::isHelper($record)) {
                return ['error' => 'Only a sub-agent workspace can report a finished task. This workspace was not started with aicli_spawn_workspace.'];
            }
            $status = strtolower(trim($status));
            if (!in_array($status, ['done', 'failed', 'blocked'], true)) {
                return ['error' => "The status '$status' is not valid. Use done, failed or blocked."];
            }
            $summary = trim($summary);
            if ($summary === '') return ['error' => 'Give a short summary of what you did, or why you could not finish.'];
            $jobs = self::finishTaskBackgroundJobs($callerId, $summary, self::MAX_SUMMARY_CHARS);
            if (isset($jobs['error'])) return ['error' => (string)$jobs['error']];
            $summary = (string)$jobs['summary'];
            if (self::length($summary) > self::MAX_SUMMARY_CHARS) {
                return ['error' => 'The summary is too long. The limit is ' . self::MAX_SUMMARY_CHARS . ' characters. Put the detail in a file and name the file.'];
            }
            $safe = self::safeText($summary, self::MAX_SUMMARY_CHARS);
            if ($safe === '') return ['error' => 'The summary could not be checked for secrets, so nothing was saved. Try again.'];

            $parentId = (string)($spawn['parent'] ?? $record['createdBy'] ?? '');
            $autoClose = !empty($spawn['auto_close']);
            $at = self::now();
            $report = ['status' => $status, 'summary' => $safe, 'at' => $at];

            $dir = (string)($record['path'] ?? '') . '/' . self::TASK_DIR;
            // Written with the same no-follow step as the task files: the folder belongs to a person (finding C1).
            $json = json_encode($report + ['workspaceId' => $callerId, 'taskTitle' => (string)($spawn['task_title'] ?? '')], JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
            if (is_string($json)) self::writeInTaskDir((string)($record['path'] ?? ''), ['RESULT.json' => $json . "\n"]);
            // #975: the report is saved first, but close_pending is set only AFTER the parent message below. The
            // auto-close closes the workspace as soon as it sees close_pending, and that ends this very call: a mark
            // set before the message let the close kill the report before the parent was told (esp-teddy, prod02).
            self::updateRecord($callerId, static function (array $rec) use ($report): array {
                $rec['spawn']['state'] = 'reported_done';
                $rec['spawn']['report'] = $report;
                return $rec;
            });

            $name = (string)($record['name'] ?? $callerId);
            self::emit('workspace.task_reported', ['workspaceId' => $callerId, 'agentId' => (string)($record['agentId'] ?? '')],
                "Sub-agent '$name' reported: $status", ['parent' => $parentId, 'status' => $status, 'autoClose' => $autoClose]);
            if ($parentId !== '') {   // #1279
                $parentPath = (string)(self::findRecord($parentId)['path'] ?? '');
                HelperLog::append($parentPath, 'reported ' . $status, ['id' => $callerId, 'name' => $name]);
            }

            $notified = false;
            if ($parentId !== '') {
                $text = "Sub-agent '$name' reports $status: " . $safe;
                // The subject of the notice: a status from a closed list. The words of the report stay in the message.
                $about = ['kind' => 'helper_report', 'facts' => ['status' => $status, 'helper' => $name, 'title' => (string)($spawn['task_title'] ?? '')]];
                if (strlen($text) > 1800) $text = substr($text, 0, 1800);
                try {
                    $res = self::$parentNotifier !== null
                        ? (self::$parentNotifier)($callerId, $parentId, $text, $about)
                        : AgentRelayService::directMessageWithAbout($callerId, $parentId, $text, $about);
                } catch (\Throwable $e) {
                    // #975: a failed message must not leave an auto-close sub-agent open forever.
                    $res = ['status' => 'error'];
                }
                $notified = AgentRelayService::isAccepted($res);
            }
            if ($autoClose) {
                self::updateRecord($callerId, static function (array $rec): array {
                    $rec['spawn']['close_pending'] = true;
                    return $rec;
                });
            }
            return [
                'workspaceId' => $callerId, 'name' => $name, 'taskStatus' => $status, 'parent' => $parentId,
                'parentName' => (string)($spawn['parent_name'] ?? ''), 'taskTitle' => (string)($spawn['task_title'] ?? ''),
                'autoClose' => $autoClose, 'parentNotified' => $notified, 'resultFile' => $dir . '/RESULT.json',
            ];
        } catch (\Throwable $e) {
            return ['error' => 'The report could not be saved: ' . self::safeText($e->getMessage(), 300)];
        }
    }

    /** Refuse a report while jobs run, or include their ids when the person allows completion. */
    private static function finishTaskBackgroundJobs(string $workspaceId, string $summary, int $maxChars): array
    {
        $jobs = BackgroundJobService::runningForWorkspace($workspaceId);
        if ($jobs === []) return ['summary' => $summary];
        if (BackgroundJobService::settings($workspaceId)['background_jobs_block_finish'] === '1') {
            return ['error' => 'This helper still has running background jobs: ' . implode(', ', $jobs) . '. Wait for them to finish or stop them before reporting the task complete.'];
        }
        $summary .= "\n\nActive background job ids: " . implode(', ', $jobs);
        if (self::length($summary) > $maxChars) {
            return ['error' => 'The summary is too long to include the live background job ids. Shorten it and report again.'];
        }
        return ['summary' => $summary];
    }

    /**
     * Save a script-run result in its task folder and mark the workspace for auto-close.
     * This method accepts the timeout state as well as the three agent report states.
     * AgentRunService calls it while holding the run lock.
     *
     * @return array{resultFile:string,report:array<string,mixed>}|array{error:string}
     */
    public static function recordRunReport(string $workspaceId, string $runId, string $status, string $summary, int $at, ?int $keepOpenHours = null): array
    {
        if (!in_array($status, ['done', 'failed', 'blocked', 'timed_out'], true)) return ['error' => 'The run report status is not valid.'];
        $record = self::findRecord($workspaceId);
        if ($record === null || (string)($record['spawn']['run']['runId'] ?? '') !== $runId) {
            return ['error' => 'The run workspace is no longer open.'];
        }
        // R18, R22: a run as the run user has a private task folder that it owns. Root writes nothing there; the caller
        // keeps a result copy in the state folder of the plugin.
        $private = (string)($record['spawn']['run']['taskDir'] ?? '') !== '';
        $existing = $record['spawn']['report'] ?? null;
        if (is_array($existing)) {
            if ((string)($existing['status'] ?? '') === $status && ((string)($existing['summary'] ?? '') === $summary
                || (string)($existing['summary_sha'] ?? '') === hash('sha256', $summary))) {
                return ['resultFile' => $private ? '' : rtrim((string)$record['path'], '/') . '/' . self::TASK_DIR . '/RESULT.json', 'report' => $existing];
            }
            return ['error' => 'This run already has a report.'];
        }
        $report = ['status' => $status, 'summary' => $summary, 'at' => $at];
        // The keep-open hours of the time of the report: a later change of the setting does not move the end of this stay.
        if ($keepOpenHours !== null) $report['keepOpenHours'] = $keepOpenHours;
        $dir = rtrim((string)($record['path'] ?? ''), '/') . '/' . self::TASK_DIR;
        if (!$private) {
            $json = json_encode($report + ['workspaceId' => $workspaceId, 'taskTitle' => (string)($record['spawn']['task_title'] ?? '')], JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
            if (!is_string($json)) return ['error' => 'The report could not be encoded.'];
            $writeError = self::writeInTaskDir((string)($record['path'] ?? ''), ['RESULT.json' => $json . "\n"]);
            if ($writeError !== null) return ['error' => $writeError];
        }
        // #915: the workspace list keeps a short copy. The whole report is in RESULT.json (or, for a run as the run user,
        // in the private result copy of the plugin) and on the Notebook card, so the list (saved often, and copied to
        // flash) does not grow by up to 200,000 characters per run.
        $stored = $report;
        if (self::length($summary) > self::MAX_SUMMARY_CHARS) {
            $stored['summary'] = mb_substr($summary, 0, self::MAX_SUMMARY_CHARS)
                . ($private ? ' [The whole report is on the Notebook card.]' : ' [The whole report is in RESULT.json and on the Notebook card.]');
            $stored['summary_sha'] = hash('sha256', $summary);
        }
        $saved = self::updateRecord($workspaceId, static function (array $rec) use ($runId, $stored): array {
            if ((string)($rec['spawn']['run']['runId'] ?? '') !== $runId || is_array($rec['spawn']['report'] ?? null)) return $rec;
            $rec['spawn']['state'] = 'reported_done';
            $rec['spawn']['report'] = $stored;
            if (!empty($rec['spawn']['auto_close'])) $rec['spawn']['close_pending'] = true;
            return $rec;
        });
        if (!$saved) return ['error' => 'The run workspace could not be updated.'];
        return ['resultFile' => $private ? '' : $dir . '/RESULT.json', 'report' => $report];
    }

    /**
     * Close a sub-agent or script run for good (R14, R17, R26): stop it and remove it from the list. Remove a
     * sub-agent worktree only when it is merged and clean. No approval. It never deletes a branch. $notify true
     * adds the sub-agent tray record (the sweep); a script run records its close through AgentRunService.
     *
     * @return array<string,mixed>
     */
    public static function closeHelper(string $id, bool $notify, bool $anyKind = false, bool $force = false): array
    {
        $record = self::findRecord($id);
        if ($record === null) return ['error' => "No workspace with id '$id' was found. It may be closed already."];
        // $anyKind is true only for closeOwn(): the creator closes a workspace it made, helper or not (#866).
        if (!$anyKind && !self::isHelper($record)) return ['error' => 'Only a sub-agent workspace that the spawn tool made is closed this way.'];
        $name = (string)($record['name'] ?? $id);
        $agentId = (string)($record['agentId'] ?? '');
        $path = (string)($record['path'] ?? '');
        $spawn = is_array($record['spawn'] ?? null) ? $record['spawn'] : [];
        $parentName = (string)($spawn['parent_name'] ?? '');

        // #687: mark the removal BEFORE the close, so a browser tab that still shows the row cannot start it again.
        // #865 decision E: the marks are undone when the close fails, so the workspace is not left half-removed. An
        // auto-launch mark that was there before this call (a workspace stopped on purpose) stays.
        $wasSuppressed = AutoLaunchSuppression::isSuppressed($id);
        ConfigService::markWorkspaceDeleting($id);
        AutoLaunchSuppression::suppress($id);
        if (ProcessManager::isRunning($id)) {
            $closed = self::closeProcess($id, $agentId, $path);
            // #1185: a busy close (a start, close or restart holds the launch lock) and a close from inside a hidden view are
            // never forced: the next sweep tries again.
            $unforceable = ($closed['status'] ?? '') === 'busy'
                || in_array((string)($closed['reason'] ?? ''), ['launch_in_progress', 'not_visible_from_view'], true);
            if (($closed['status'] ?? '') !== 'ok' && $force && !$unforceable && self::stillReportedForForce($id, $spawn)) {
                // #1185: the hard limit. A close that keeps failing must not keep a finished sub-agent open for ever: stop what
                // still runs under its session, then go on with the removal.
                error_log('aicli-spawn: workspace ' . $id . ' forced closed after a failed close: ' . (string)($closed['message'] ?? ''));
                self::forceStop($id);
            } elseif (($closed['status'] ?? '') !== 'ok') {
                ConfigService::clearWorkspaceDeleting($id);
                self::undoOwnMark($id, $wasSuppressed);
                return ['error' => (string)($closed['message'] ?? "Workspace '$name' could not be closed.")];
            }
        }
        if (!self::afterSignInClosed($spawn, $id)) {
            ConfigService::clearWorkspaceDeleting($id);
            self::undoOwnMark($id, $wasSuppressed);
            return ['error' => 'The sign-in files could not be saved. The workspace and its private home stay available for another attempt.'];
        }
        try { AgentRelayService::forgetSessionRelayTraces($id); } catch (\Throwable $e) { /* best effort */ }
        try { ShfsView::release($id); } catch (\Throwable $e) { /* best effort: #972, the mount-space file of the hidden view */ }

        $workspaces = ConfigService::getWorkspaces();
        $remaining = array_values(array_filter(
            $workspaces['sessions'] ?? [],
            static fn($w): bool => is_array($w) && (string)($w['id'] ?? '') !== $id
        ));
        $ok = ConfigService::saveWorkspaces(['sessions' => $remaining, 'activeId' => $workspaces['activeId'] ?? null], [$id]);
        if (!$ok) {
            ConfigService::clearWorkspaceDeleting($id);
            self::undoOwnMark($id, $wasSuppressed);
            return ['error' => ConfigService::lastWorkspaceSaveMessage() ?? 'Could not save the workspace removal.'];
        }
        $runId = (string)($spawn['run']['runId'] ?? '');
        if ($runId !== '') AgentRunService::workspaceClosed($runId, $id);
        self::releaseRestricted($record);
        if (class_exists('\\AICliAgents\\Services\\EventSubscriptionStore')) {
            try { EventSubscriptionStore::reapStale(array_column($remaining, 'id')); } catch (\Throwable $e) { /* best effort */ }
        }
        try { AgentRelayService::reAdoptOwnersByIdentity(); } catch (\Throwable $e) { /* best effort */ }
        ArgsService::deleteIdArgs($id);
        self::untrustWorktreeOf($spawn, $agentId);
        // #865 decision J: only a sub-agent is called a sub-agent. A plain workspace is a "workspace".
        $noun = self::isHelper($record) ? 'Sub-agent workspace' : 'Workspace';

        $worktree = self::cleanupWorktree(is_array($spawn['worktree'] ?? null) ? $spawn['worktree'] : null);
        $result = ['workspaceId' => $id, 'name' => $name, 'stopped' => true, 'removed' => true, 'worktree' => $worktree];

        $detail = "by $parentName";
        if ($worktree['kept']) {
            $detail .= ' · the worktree is kept: ' . $worktree['reason'];
            self::tellParentKept($id, $name, $spawn, $worktree);
        } elseif ($worktree['removed']) {
            $detail .= ' · the worktree was removed';
        }
        if ($runId === '') {
            self::emit('workspace.helper_closed', ['workspaceId' => $id, 'agentId' => $agentId],
                "$noun '$name' closed", ['parent' => (string)($spawn['parent'] ?? ''), 'worktreeKept' => $worktree['kept'], 'branch' => $worktree['branch']]);
            if ($notify) self::notify("$noun closed: " . $name, $detail, $id, (string)($spawn['parent'] ?? ''), self::NOTICE_CLOSED, $name, $noun === 'Workspace' ? 'workspace' : 'sub-agent');
            $parentId = (string)($spawn['parent'] ?? '');
            if ($parentId !== '') {   // #1279
                $parentPath = (string)(self::findRecord($parentId)['path'] ?? '');
                HelperLog::append($parentPath, 'closed', ['id' => $id, 'name' => $name, 'branch' => (string)($worktree['branch'] ?? '')]);
            }
        }
        return $result;
    }

    /** #1185: is this still the same finished report that the sweep read? A restart or a new report says no. @param array<string,mixed> $spawn */
    private static function stillReportedForForce(string $id, array $spawn): bool
    {
        $now = self::findRecord($id);
        $s = is_array($now['spawn'] ?? null) ? $now['spawn'] : [];
        return (string)($s['state'] ?? '') === 'reported_done'
            && (int)($s['report']['at'] ?? -1) === (int)($spawn['report']['at'] ?? -2);
    }

    /**
     * #1185: what the normal close does after the graceful close: stop what runs under the session (child processes, ttyd, the
     * tmux socket, run files) and end its background jobs. Best effort; the caller removes the record.
     */
    private static function forceStop(string $id): void
    {
        try {
            if (self::$forceStopper !== null) {
                (self::$forceStopper)($id);
            } else {
                ProcessManager::terminateSessionDescendants($id);
                ProcessManager::stopTerminal($id, true, 'stop');
            }
        } catch (\Throwable $e) { /* best effort */ }
        try {
            if (self::$jobsClosedNotifier !== null) (self::$jobsClosedNotifier)($id);
            else BackgroundJobService::workspaceClosed($id);
        } catch (\Throwable $e) { /* best effort */ }
    }

    /**
     * Tell the parent of a sub-agent that the worktree of the closed sub-agent is kept, and why (one Relay message).
     * Used by every close path, so the parent knows where the unmerged work is.
     *
     * @param array<string,mixed> $spawn
     * @param array{removed:bool,kept:bool,reason:string,branch:string} $worktree
     */
    public static function tellParentKept(string $id, string $name, array $spawn, array $worktree): void
    {
        $parentId = (string)($spawn['parent'] ?? '');
        if ($parentId === '' || empty($worktree['kept'])) return;
        $text = "Sub-agent '$name' was closed. Its worktree '" . $worktree['branch'] . "' is kept: " . $worktree['reason'];
        try {
            $about = ['kind' => 'helper_closed', 'facts' => ['helper' => $name, 'reason' => (string)$worktree['reason']]];
            if (self::$parentNotifier !== null) (self::$parentNotifier)($id, $parentId, $text, $about);
            else AgentRelayService::directMessageWithAbout($id, $parentId, $text, $about);
        } catch (\Throwable $e) {
            // Best effort.
        }
    }

    /** @var callable|null fn(string $subject, string $description, string $level): void. Replaces the Unraid notify script. */
    public static $systemNotifier = null;

    /**
     * A notice through the router (#1310). $key is command_approval (an approval waits) or helper_closed (news).
     * The router decides the push from the server setting; Unraid's own notification settings then decide where it
     * shows. Both callers write their own Activity tray row, so the router writes none. The program path is fixed:
     * no variable can point it at another program. Best effort.
     */
    public static function systemNotify(string $subject, string $description, string $key = 'helper_closed'): void
    {
        try {
            $opts = ['severity' => 'normal', 'fixedProgram' => true];
            if (self::$systemNotifier !== null) {
                $seam = self::$systemNotifier;
                $opts['push'] = static function (string $subject, string $text, string $importance) use ($seam): void { $seam($subject, $text, 'normal'); };
            }
            NoticeRouter::send($key, $subject, $description, $opts);
        } catch (\Throwable $e) {
            // Best effort.
        }
    }

    /** @var callable|null fn(string $id): bool. Replaces the Relay actor check of closeOwn(). */
    public static $actorProbe = null;

    /** True when the workspace is a live Relay actor, or when that cannot be told (then the safe answer is yes). */
    private static function isRelayActor(string $id): bool
    {
        try {
            if (self::$actorProbe !== null) return (bool)(self::$actorProbe)($id);
            $actor = AgentRelayService::actorStatus($id);
            return !empty($actor['is_actor']);
        } catch (\Throwable $e) {
            return true;
        }
    }

    /**
     * #866 (John, 2026-10-31): an agent may close for good a workspace that it created, with no approval. The
     * person gets a notice, not a question. Runs only when ALL of these hold; in every other case it returns null and
     * the caller makes the normal Tier 3 proposal:
     * - the call comes from a workspace that has a real record (not a person's shell, not an unknown id);
     * - the record's `createdBy` (written by the plugin, never claimed by the caller) is that workspace, and is not
     *   `human` and not `run:*` (a person's workspace and a script run never qualify);
     * - the workspace is not the caller itself;
     * - the workspace is not a Relay actor (an actor is a standing member of the Relay, so a person decides).
     * Limit, stated plainly: `AICLI_SESSION_ID` is an environment variable. A process that runs as root can claim the id
     * of another real session. So this is a guard against mistakes, not against a hostile process.
     *
     * The close is graceful. The record and its flags go. The worktree goes only when it is merged and clean; the
     * branch is never deleted. One Activity tray row names the caller, the workspace and the worktree outcome, and one
     * Unraid notification is sent.
     *
     * @return array<string,mixed>|null
     */
    public static function closeOwn(string $id): ?array
    {
        $id = trim($id);
        $caller = self::callerId();
        $record = self::findRecord($id);
        if ($caller === '' || $record === null || $id === $caller) return null;
        $creator = (string)($record['createdBy'] ?? '');
        if ($creator !== $caller || $creator === 'human' || strpos($creator, 'run:') === 0) return null;
        $callerRecord = self::findRecord($caller);
        if ($callerRecord === null) return null;
        if (self::isRelayActor($id)) return null;
        $callerName = (string)($callerRecord['name'] ?? $caller);
        $name = (string)($record['name'] ?? $id);
        $noun = self::isHelper($record) ? 'sub-agent' : 'workspace';
        $r = self::closeHelper($id, false, true);
        if (isset($r['error'])) return $r;
        $wt = is_array($r['worktree'] ?? null) ? $r['worktree'] : ['removed' => false, 'kept' => false, 'reason' => '', 'branch' => ''];
        if (!empty($wt['kept'])) $outcome = 'the worktree is kept (' . $wt['reason'] . '); the work is on the branch ' . $wt['branch'];
        elseif (!empty($wt['removed'])) $outcome = 'the worktree was removed';
        else $outcome = 'no worktree';
        $title = "$callerName closed its $noun $name";
        self::notify($title, $outcome, $id, $caller, self::NOTICE_CLOSED, $name, $noun);
        self::systemNotify('AICliAgents: ' . $title, $outcome);
        return $r + ['closedBy' => $callerName, 'approval' => 'not needed: you created this workspace'];
    }

    /**
     * #865 decision G: the closing steps that the approved delete shares with closeHelper, for a sub-agent: one event
     * and, when the worktree is kept, one Relay message to the parent. A script run is left to AgentRunService.
     *
     * @param array<string,mixed> $record the record, read before it was removed
     * @param array<string,mixed> $worktree
     */
    public static function reportApprovedRemoval(array $record, array $worktree): void
    {
        if (!self::isHelper($record)) return;
        $id = (string)($record['id'] ?? '');
        BackgroundJobService::workspaceDeleted($id);
        $name = (string)($record['name'] ?? $id);
        $spawn = is_array($record['spawn'] ?? null) ? $record['spawn'] : [];
        if ((string)($spawn['run']['runId'] ?? '') !== '') return;
        self::emit('workspace.helper_closed', ['workspaceId' => $id, 'agentId' => (string)($record['agentId'] ?? '')],
            "Sub-agent workspace '$name' closed by a person", ['parent' => (string)($spawn['parent'] ?? ''), 'by' => 'person',
                'worktreeKept' => !empty($worktree['kept']), 'branch' => (string)($worktree['branch'] ?? '')]);
        self::tellParentKept($id, $name, $spawn, $worktree + ['removed' => false, 'kept' => false, 'reason' => '', 'branch' => '']);
    }
    /**
     * #865 item 5: what a close does to the worktree of a helper that is removed by any path (the approved delete too).
     * Takes the Codex trust away and removes the worktree when it is merged and clean. The branch is never deleted.
     *
     * @param array<string,mixed> $record the workspace record, read before it was removed
     * @return array{removed:bool,kept:bool,reason:string,branch:string}
     */
    public static function finishRemoval(array $record): array
    {
        $spawn = is_array($record['spawn'] ?? null) ? $record['spawn'] : [];
        self::untrustWorktreeOf($spawn, (string)($record['agentId'] ?? ''));
        return self::cleanupWorktree(is_array($spawn['worktree'] ?? null) ? $spawn['worktree'] : null);
    }

    /** R20: take the Codex trust of the sub-agent's worktree away again. Best effort; a table the plugin did not add is not touched. */
    private static function untrustWorktreeOf(array $spawn, string $agentId): void
    {
        $wt = is_array($spawn['worktree'] ?? null) ? $spawn['worktree'] : null;
        if ($wt === null || empty($wt['tool_made'])) return;
        $mode = AgentLaunchProfile::trustMode($agentId);
        if ($mode === 'codex_toml') CodexTrustService::untrustWorktree($wt);
        elseif ($mode === 'claude_json') ClaudeTrustService::untrustWorktree($wt);
        elseif ($mode === 'muse_json') MuseTrustService::untrustWorktree($wt);
    }

    /**
     * A PERSON closed a sub-agent or script run in the drawer (the browser saved the list without it). The browser
     * has stopped the session and removed the row; this finishes the clean-up. A sub-agent also loses its flags and
     * Codex trust, and its worktree goes only when it is merged and clean. A run records its close through
     * AgentRunService. The record is gone, so the caller passes the copy read before the save. Never throws.
     *
     * @param array<string,mixed> $record The sub-agent's record, read before it was removed.
     * @return array<string,mixed>
     */
    public static function afterPersonClosed(array $record): array
    {
        try {
            if (!self::isHelper($record)) return ['helper' => false];
            $id = (string)($record['id'] ?? '');
            BackgroundJobService::workspaceDeleted($id);
            $name = (string)($record['name'] ?? $id);
            $agentId = (string)($record['agentId'] ?? '');
            $spawn = is_array($record['spawn'] ?? null) ? $record['spawn'] : [];
            $parentName = (string)($spawn['parent_name'] ?? '');
            ArgsService::deleteIdArgs($id);
            $runId = (string)($spawn['run']['runId'] ?? '');
            if ($runId !== '') AgentRunService::workspaceClosed($runId, $id);
            if (!self::afterSignInClosed($spawn, $id)) {
                return ['helper' => true, 'error' => 'The sign-in files could not be saved. The private home stays in place.'];
            }
            self::releaseRestricted($record);
            try { ShfsView::release($id); } catch (\Throwable $e) { /* best effort: #980, the mount-space file of the hidden view */ }
            self::untrustWorktreeOf($spawn, $agentId);
            $worktree = self::cleanupWorktree(is_array($spawn['worktree'] ?? null) ? $spawn['worktree'] : null);
            if ($runId === '') {
                self::emit('workspace.helper_closed', ['workspaceId' => $id, 'agentId' => $agentId],
                    "Sub-agent workspace '$name' closed by a person", ['parent' => (string)($spawn['parent'] ?? ''), 'by' => 'person',
                        'worktreeKept' => $worktree['kept'], 'branch' => $worktree['branch']]);
                $detail = 'closed by a person' . ($parentName !== '' ? " · started by $parentName" : '');
                if ($worktree['kept']) $detail .= ' · the worktree is kept: ' . $worktree['reason'];
                elseif ($worktree['removed']) $detail .= ' · the worktree was removed';
                self::notify('Sub-agent workspace closed: ' . $name, $detail, $id, (string)($spawn['parent'] ?? ''), self::NOTICE_CLOSED, $name);
            }
            return ['helper' => true, 'workspaceId' => $id, 'worktree' => $worktree];
        } catch (\Throwable $e) {
            return ['helper' => true, 'error' => 'clean-up failed'];
        }
    }

    /**
     * #1216: when the supervisor sweep must next look at the helpers. The sweep script reads this small index before it loads
     * the bootstrap (src/scripts/supervisor/spawn-sweep-gate.php), so a tick with nothing due costs almost nothing.
     * `due` is the earliest time a helper needs the sweep (null: none): a close mark or a closed record is due now, a
     * helper with a time limit is due at the limit. `soft` is the time after which a helper that is still starting may
     * be a failed start (checked at most every few minutes). The write is best effort; a missing index means "run".
     *
     * @param array<int,mixed> $sessions
     * @return array{v:int,due:?int,soft:?int}
     */
    public static function sweepIndexFor(array $sessions): array
    {
        $due = null;
        $soft = null;
        $min = static fn(?int $a, int $b): int => $a === null ? $b : min($a, $b);
        foreach ($sessions as $w) {
            if (!is_array($w) || !self::isHelper($w) || !is_array($w['spawn'] ?? null)) continue;
            $s = $w['spawn'];
            $state = (string)($s['state'] ?? '');
            $startedAt = (int)($s['started_at'] ?? 0);
            if (!empty($s['close_pending'])
                || is_array($s['first_line'] ?? null)   // #1512: a task that the helper has not taken yet
                || ($state === 'reported_done' && !empty($s['auto_close']) && is_array($s['report'] ?? null))
                || ($state === 'closed' && (string)($s['run']['runId'] ?? '') === '' && empty($s['moved_at']))) {
                $due = 0;
                continue;
            }
            $max = (int)($s['max_minutes'] ?? 0);
            if ($max > 0 && empty($s['overdue_at']) && !in_array($state, ['reported_done', 'closed'], true) && $startedAt > 0) {
                $due = $min($due, $startedAt + $max * 60);
            }
            if ($state === 'starting' && empty($s['ran_at']) && !empty($s['auto_close']) && !is_array($s['report'] ?? null) && $startedAt > 0
                && (string)($s['run']['runId'] ?? '') === '' && empty($s['moved_at'])) {
                $soft = $min($soft, $startedAt + self::closeWaitSeconds());
            }
        }
        return ['v' => 1, 'due' => $due, 'soft' => $soft];
    }

    /** #1216: write the sweep index for this list of workspaces. Best effort; never throws. @param array<int,mixed> $sessions */
    public static function refreshSweepIndex(array $sessions): void
    {
        try {
            $file = rtrim(SecretPaths::stateRoot(), '/') . '/spawn-sweep-index.json';
            $tmp = $file . '.' . getmypid() . '.tmp';
            if (@file_put_contents($tmp, json_encode(self::sweepIndexFor($sessions))) === false) return;
            if (!@rename($tmp, $file)) @unlink($tmp);
        } catch (\Throwable $e) {
            // Advisory: a missing index makes the next tick run the full sweep.
        }
    }

    /** @var string|null Test seam: the folder of the queued clean-ups of sub-agents that a person closed. */
    public static ?string $cleanupDir = null;

    private static function cleanupDir(): string
    {
        return self::$cleanupDir ?? SecretPaths::stateRoot() . '/spawn-cleanup';
    }

    /**
     * Queue the clean-up of a sub-agent that a person closed. The browser saves the list while the close is still
     * under way, so the work waits until the session has stopped. The queue file holds the sub-agent's record, because
     * the record is gone from the list. Returns true when the file was written.
     *
     * @param array<string,mixed> $record
     */
    public static function queuePersonClosed(array $record): bool
    {
        $id = preg_replace('/[^A-Za-z0-9_-]/', '', (string)($record['id'] ?? ''));
        if ($id === '' || !self::isHelper($record)) return false;
        $dir = self::cleanupDir();
        if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) return false;
        return AtomicWriteService::writeJson($dir . '/' . $id . '.json', ['queued_at' => self::now(), 'record' => $record]);
    }

    /**
     * Run the queued clean-ups of sub-agents that a person closed, for each sub-agent whose session has stopped. A
     * sub-agent that still runs after a day is dropped from the queue and left alone. Never throws.
     *
     * @return array{done:array<int,string>,waiting:int}
     */
    public static function sweepPersonClosed(): array
    {
        $done = [];
        $waiting = 0;
        try {
            foreach (glob(self::cleanupDir() . '/*.json') ?: [] as $file) {
                $data = json_decode((string)@file_get_contents($file), true);
                $record = is_array($data['record'] ?? null) ? $data['record'] : null;
                if ($record === null) { @unlink($file); continue; }
                $id = (string)($record['id'] ?? '');
                if ($id !== '' && ProcessManager::isRunning($id)) {
                    if (self::now() - (int)($data['queued_at'] ?? 0) > 86400) { @unlink($file); } else { $waiting++; }
                    continue;
                }
                $result = self::afterPersonClosed($record);
                if (!empty($result['error'])) {
                    error_log('aicli-spawn: workspace ' . $id . ' close cleanup will retry: ' . (string)$result['error']);
                    $waiting++;
                    continue;
                }
                @unlink($file);
                $done[] = $id;
            }
        } catch (\Throwable $e) {
            // Advisory: the next tick tries again.
        }
        return ['done' => $done, 'waiting' => $waiting];
    }

    /**
     * The sub-agent records among these workspace ids, read now (before a save removes them).
     *
     * @param array<int,mixed> $ids
     * @return list<array<string,mixed>>
     */
    public static function helperRecordsAmong(array $ids): array
    {
        $out = [];
        foreach ($ids as $id) {
            if (!is_string($id) || $id === '') continue;
            $rec = self::findRecord($id);
            if ($rec !== null && self::isHelper($rec)) $out[] = $rec;
        }
        return $out;
    }

    /**
     * Spec Edge Cases: a sub-agent that has a time limit (`maxMinutes`) and has not reported when the limit passes gets
     * ONE event, `workspace.task_overdue`, and one message to its parent. By default it is never stopped or killed: only the
     * setting "When a sub-agent passes its time limit" (stop or close) does that (S3). Called by the
     * supervisor tick (spawn-sweep.php). Never throws.
     *
     * @return array{overdue:array<int,string>}
     */
    public static function sweepOverdue(): array
    {
        $overdue = [];
        try {
            foreach ((ConfigService::getWorkspaces()['sessions'] ?? []) as $w) {
                if (!is_array($w) || !self::isHelper($w)) continue;
                $s = is_array($w['spawn'] ?? null) ? $w['spawn'] : [];
                $max = (int)($s['max_minutes'] ?? 0);
                if ($max <= 0 || !empty($s['overdue_at']) || in_array($s['state'] ?? '', ['reported_done', 'closed'], true)) continue; // #897: a closed sub-agent is not overdue
                $startedAt = (int)($s['started_at'] ?? 0);
                if ($startedAt <= 0 || self::now() - $startedAt < $max * 60) continue;
                $id = (string)($w['id'] ?? '');
                $name = (string)($w['name'] ?? $id);
                $parentId = (string)($s['parent'] ?? $w['createdBy'] ?? '');
                $at = self::now();
                self::updateRecord($id, static function (array $rec) use ($at): array {
                    $rec['spawn']['overdue_at'] = $at;
                    return $rec;
                });
                self::emit('workspace.task_overdue', ['workspaceId' => $id, 'agentId' => (string)($w['agentId'] ?? '')],
                    "Sub-agent '$name' passed its time limit of $max minutes", ['parent' => $parentId, 'maxMinutes' => $max, 'minutes' => intdiv($at - $startedAt, 60)]);
                if ($parentId !== '') {
                    // #897: say what is true. A process that ended by itself has no screen to look at.
                    $text = !ProcessManager::isRunning($id)
                        ? "Sub-agent '$name' passed its time limit of $max minutes and has not reported. It no longer runs, so it ended without a report."
                        : "Sub-agent '$name' passed its time limit of $max minutes and has not reported. It still runs. Look at its screen, or stop it with aicli_stop_workspace.";
                    $about = ['kind' => 'helper_overdue', 'facts' => ['helper' => $name, 'minutes' => (string)$max]];
                    try {
                        if (self::$parentNotifier !== null) (self::$parentNotifier)($id, $parentId, $text, $about);
                        else AgentRelayService::directMessageWithAbout($id, $parentId, $text, $about);
                    } catch (\Throwable $e) { /* the event is the record */ }
                }
                self::notify('Sub-agent over its time limit: ' . $name, 'by ' . (string)($s['parent_name'] ?? '') . " · limit $max minutes", $id, $parentId, self::NOTICE_LIMIT, $name);
                // SETTINGS_2026_11.md S3: the action that a person chose for the time limit. The default only notifies.
                $action = self::timeoutAction();
                if ($action !== 'notify' && empty($s['run']['runId'])) {
                    try {
                        if ($action === 'close') {
                            self::closeHelper($id, true);
                        } else {
                            self::closeProcess($id, (string)($w['agentId'] ?? ''), (string)($w['path'] ?? ''));
                        }
                        self::emit('workspace.task_timed_out', ['workspaceId' => $id, 'agentId' => (string)($w['agentId'] ?? '')],
                            "Sub-agent '$name' was " . ($action === 'close' ? 'closed' : 'stopped') . " at its time limit of $max minutes", ['parent' => $parentId, 'action' => $action]);
                    } catch (\Throwable $e) { /* the notice went out; the next tick does not repeat it (overdue_at is set) */ }
                }
                $overdue[] = $id;
            }
        } catch (\Throwable $e) {
            // Advisory: the next tick tries again.
        }
        return ['overdue' => $overdue];
    }

    /**
     * Remove the worktree of a closed sub-agent, but only a worktree that the tool made, and only when it is
     * clean and everything on its branch is merged into its base (R14). Otherwise keep it and say why.
     * The branch is never deleted. Nothing is pushed.
     *
     * @param array<string,mixed>|null $wt The `worktree` block of the sub-agent's `spawn` data.
     * @return array{removed:bool,kept:bool,reason:string,branch:string}
     */
    public static function cleanupWorktree(?array $wt): array
    {
        $none = ['removed' => false, 'kept' => false, 'reason' => '', 'branch' => ''];
        if ($wt === null || empty($wt['tool_made'])) return $none;
        $repo = (string)($wt['repo'] ?? '');
        $dir = (string)($wt['path'] ?? '');
        $branch = (string)($wt['branch'] ?? '');
        $base = (string)($wt['base'] ?? 'HEAD');
        $out = ['removed' => false, 'kept' => true, 'reason' => '', 'branch' => $branch];
        if ($repo === '' || $dir === '' || !is_dir($dir)) {
            return ['removed' => false, 'kept' => false, 'reason' => 'the worktree folder is gone already', 'branch' => $branch];
        }
        $state = self::worktreeState($wt);
        if ($state['dirty'] > 0) {
            // #1205: name the files that were counted (the first few), so the parent sees what keeps the worktree.
            $names = array_slice($state['files'], 0, 5);
            $out['reason'] = $state['dirty'] . ' file(s) have changes that are not committed: ' . implode(', ', $names)
                . ($state['dirty'] > count($names) ? ' and ' . ($state['dirty'] - count($names)) . ' more' : '');
            return $out;
        }
        if ($state['ahead'] > 0) {
            $out['reason'] = $state['ahead'] . ' commit(s) on the branch are not merged into ' . $base;
            return $out;
        }
        if ($state['unknown']) {
            // #865 decision I: a base of HEAD names no branch, so `HEAD..HEAD` is always empty and proves nothing.
            $out['reason'] = $base === 'HEAD'
                ? 'the base is not a named branch, so the plugin cannot tell whether the work is merged'
                : 'git could not say whether the work is merged';
            return $out;
        }
        // The task folder is NOT emptied by hand: a repo can commit `.aicli-task` as a link, and an unlink under it would
        // delete files elsewhere. `git worktree remove --force` removes the folder and never follows a link.
        $r = self::git(['worktree', 'remove', '--force', $dir], $repo);
        if ($r['rc'] !== 0) {
            $out['reason'] = 'git could not remove the worktree folder';
            return $out;
        }
        return ['removed' => true, 'kept' => false, 'reason' => '', 'branch' => $branch];
    }

    /**
     * #1205: the ignored folders that the plugin and the CI harness write into a worktree. A git-ignored entry under one of
     * these does not keep a merged worktree. Any other ignored file does (#865 decision I). Each entry says why.
     * @var array<string,string> path prefix (with a trailing slash) => reason
     */
    public const IGNORED_EXEMPT = [
        // The task folder: the spawn tool writes TASK.md, PROMPT.* and RESULT.json here, and its own .gitignore hides them.
        '.aicli-task/' => 'the spawn tool writes the task files here',
        // ci/run keeps the signed gate files, the server-run results and the e2e reports of a run here (.gitignore of the plugin).
        '.ci-artifacts/' => 'ci/run writes the gate and e2e artefacts here',
        // The e2e runner (ci/runners/e2e.sh) writes its Playwright reports under ui-build/test-results/.
        'ui-build/test-results/' => 'the e2e runner writes its reports here',
        // npm ci installs the locked packages here (ci/runners/npm-ci.sh and a local `npm install`); they can be installed again.
        'ui-build/node_modules/' => 'npm installs the locked packages here',
    ];

    /** The files that the plugin itself writes into `.aicli-task/`. */
    public const TASK_FILES = ['TASK.md', '.gitignore', 'PROMPT.once', 'PROMPT.consumed', 'RESULT.json'];

    /**
     * True for a `git status --porcelain --ignored` line that is not work of the sub-agent: an ignored entry (`!! `) under
     * a folder of IGNORED_EXEMPT, or exactly `?? .aicli-task/<a file the plugin writes>` (git lists such a file when the
     * task folder is not ignored). With `--untracked-files=all` git lists the files one by one. A whole `?? .aicli-task/`
     * line is NOT skipped: it could hide files of the sub-agent, so it counts as a change.
     * Any other line, also ` M .aicli-task/notes.md`, ` M sub/.aicli-task/keep.md` or `?? my.aicli-task/draft.txt`, is
     * work of the sub-agent and counts as a change.
     */
    private static function isPluginTaskLine(string $line): bool
    {
        $line = rtrim($line, "\r\n");
        $ignored = strpos($line, '!! ') === 0;
        if (!$ignored && strpos($line, '?? ') !== 0) return false;
        $path = substr($line, 3);
        if ($ignored) {
            // An ignored entry under a plugin or CI folder (also the folder line itself) is not work of the sub-agent.
            foreach (array_keys(self::IGNORED_EXEMPT) as $ex) {
                if ($path === $ex || $path === rtrim($ex, '/') || strpos($path, $ex) === 0) return true;
            }
            return false;
        }
        $prefix = self::TASK_DIR . '/';
        return strpos($path, $prefix) === 0 && in_array(substr($path, strlen($prefix)), self::TASK_FILES, true);
    }

    /**
     * How far a sub-agent's worktree is from "merged and clean": the number of changed files (the task folder
     * does not count) and the number of commits that are on the branch but not in the base.
     *
     * @param array<string,mixed> $wt
     * @return array{dirty:int,ahead:int,unknown:bool,files:string[]}
     */
    public static function worktreeState(array $wt): array
    {
        $dir = (string)($wt['path'] ?? '');
        $base = (string)($wt['base'] ?? 'HEAD');
        // #865 decision I: --ignored, so a file that the helper made and git ignores (a local .env, data, a build output)
        // keeps the worktree. #1205: only the plugin's own and the CI harness's ignored files (IGNORED_EXEMPT) do not count.
        $st = self::git(['status', '--porcelain', '--untracked-files=all', '--ignored'], $dir);
        $unknown = $st['rc'] !== 0 || $base === 'HEAD';
        $dirty = 0;
        $files = [];
        foreach (preg_split('/\R/', $st['out']) ?: [] as $line) {
            if (trim($line) === '' || self::isPluginTaskLine($line)) continue;
            $dirty++;
            // The path starts after the two status letters and one space. A rename shows `old -> new`: name the new path.
            $p = substr(rtrim($line, "\r\n"), 3);
            if (strpos($p, ' -> ') !== false) $p = substr($p, strrpos($p, ' -> ') + 4);
            $files[] = trim($p, '"');
        }
        $ahead = 0;
        $cnt = self::git(['rev-list', '--count', $base . '..HEAD'], $dir);
        if ($cnt['rc'] === 0 && preg_match('/^\d+$/D', trim($cnt['out'])) === 1) $ahead = (int)trim($cnt['out']);
        else $unknown = true;
        return ['dirty' => $dirty, 'ahead' => $ahead, 'unknown' => $unknown, 'files' => $files];
    }

    /**
     * The supervisor sweep (every ~30 s). Closes each reported sub-agent or script run whose pane is idle again,
     * so the agent's last reply is never cut off. A workspace that is closed already, or whose pane is busy or
     * waits for an answer, is left for the next tick. Never throws.
     *
     * @param bool|null $runsOnly True selects script runs, false selects sub-agents, and null selects both.
     * @return array{closed:array<int,string>,waiting:int}
     */
    public static function sweepAutoClose(?bool $runsOnly = null): array
    {
        $closed = [];
        $waiting = 0;
        try {
            foreach ((ConfigService::getWorkspaces()['sessions'] ?? []) as $w) {
                if (!is_array($w) || !self::isHelper($w)) continue;
                $pending = !empty($w['spawn']['close_pending']);
                // #1185: a reported sub-agent with auto-close but no close_pending mark (the report call ended before the mark
                // was written) is closed too, after a grace time. The report is saved, so nothing is lost.
                $unmarked = !$pending && (string)($w['spawn']['state'] ?? '') === 'reported_done'
                    && !empty($w['spawn']['auto_close']) && is_array($w['spawn']['report'] ?? null);
                if (!$pending && !$unmarked) continue;
                $isRun = (string)($w['spawn']['run']['runId'] ?? '') !== '';
                if ($runsOnly !== null && $isRun !== $runsOnly) continue;
                $id = (string)($w['id'] ?? '');
                if ($id === '') continue;
                $reportedAt = (int)($w['spawn']['report']['at'] ?? 0);
                $age = self::now() - $reportedAt;
                if ($age < ($pending ? self::CLOSE_AFTER_REPORT_SECONDS : self::CLOSE_GRACE_NO_MARK_SECONDS)) { $waiting++; continue; }
                $forced = $age >= self::forceCloseSeconds();
                $reason = '';
                if (ProcessManager::isRunning($id) && !self::gate((string)($w['agentId'] ?? ''), $id)['ready']
                    && !self::idleForAutoClose((string)($w['agentId'] ?? ''), $id)) {
                    // #984: a pane that stays busy (a background shell, a spinner) must not keep a reported sub-agent open
                    // for ever. After the maximum wait the close goes on. It is the same graceful close.
                    if ($age < self::closeWaitSeconds() && !$forced) {
                        self::noteCloseWait($w, 'pane busy', $age);
                        $waiting++;
                        continue;
                    }
                    $reason = 'pane busy';
                    error_log('aicli-spawn: workspace ' . $id . ' closed after report, pane still busy');
                }
                $r = self::closeHelper($id, true);
                if (isset($r['error'])) {
                    $reason = 'close error: ' . (string)$r['error'];
                    if (!$forced) {
                        self::noteCloseWait($w, $reason, $age);
                        $waiting++;
                        continue;
                    }
                    // #1185: the hard limit. Close anyway.
                    $r = self::closeHelper($id, true, false, true);
                    if (isset($r['error'])) { self::noteCloseWait($w, 'close error: ' . (string)$r['error'], $age); $waiting++; continue; }
                }
                if ($forced && $reason !== '') {
                    self::emit('workspace.autoclose_forced', ['workspaceId' => $id, 'agentId' => (string)($w['agentId'] ?? '')],
                        "Sub-agent '" . (string)($w['name'] ?? $id) . "' closed at the hard limit",
                        ['parent' => (string)($w['spawn']['parent'] ?? ''), 'reason' => $reason, 'minutesSinceReport' => intdiv($age, 60)]);
                }
                $closed[] = $id;
            }
            if ($runsOnly !== true) {
                foreach (self::sweepClosedRecords() as $gone) $closed[] = $gone;
            }
        } catch (\Throwable $e) {
            // Advisory: the next tick tries again.
        }
        return ['closed' => $closed, 'waiting' => $waiting];
    }

    /**
     * #1185: remember why a reported sub-agent still waits to close. After more than two minutes, write the reason into the
     * record (the drawer shows it) and emit `workspace.autoclose_waiting` once for each sub-agent. Never throws.
     *
     * @param array<string,mixed> $w
     */
    private static function noteCloseWait(array $w, string $reason, int $age): void
    {
        try {
            if ($age <= self::CLOSE_GRACE_NO_MARK_SECONDS) return;
            $id = (string)($w['id'] ?? '');
            $seen = is_array($w['spawn']['close_wait'] ?? null) ? $w['spawn']['close_wait'] : [];
            if (empty($w['spawn']['close_pending'])) $reason .= '; no close mark';
            $reason = self::safeText($reason, 200);
            if ((string)($seen['reason'] ?? '') === $reason) return;
            $at = self::now();
            $wrote = false;
            // The check of the state is inside the locked read-change-write: a sub-agent that was restarted meanwhile is left alone.
            $saved = self::updateRecord($id, static function (array $rec) use ($reason, $at, &$wrote): array {
                if ((string)($rec['spawn']['state'] ?? '') !== 'reported_done') return $rec;
                $rec['spawn']['close_wait'] = ['reason' => $reason, 'since' => (int)($rec['spawn']['close_wait']['since'] ?? $at)];
                $wrote = true;
                return $rec;
            });
            // The event follows a note that is really saved. A save that fails says nothing, so a failing save cannot repeat it on every sweep.
            if (!$saved || !$wrote) return;
            self::emit('workspace.autoclose_waiting', ['workspaceId' => $id, 'agentId' => (string)($w['agentId'] ?? '')],
                "Sub-agent '" . (string)($w['name'] ?? $id) . "' reported and waits to close",
                ['parent' => (string)($w['spawn']['parent'] ?? ''), 'reason' => $reason, 'minutesSinceReport' => intdiv($age, 60)]);
        } catch (\Throwable $e) {
            // Advisory.
        }
    }

    /**
     * #980: a sub-agent record that only lingers. A sub-agent that the spawn tool made, that auto-closes and does not
     * run, is removed (with the clean-up of closeHelper: flags, view file, worktree rules) in two cases: its stored
     * state is `closed`, or its start failed (never reported, never seen running since this start of the server) and the close wait has passed since the
     * start. Never a workspace that a person made, a script run, a sub-agent that a person moved under a parent, or a
     * sub-agent with auto-close off whose start failed (R23). A stopped one with auto-close off goes too (R26). Never throws.
     *
     * @return list<string> the ids removed
     */
    private static function sweepClosedRecords(): array
    {
        $gone = [];
        try {
            foreach ((ConfigService::getWorkspaces()['sessions'] ?? []) as $w) {
                if (!is_array($w) || !self::isHelper($w) || !is_array($w['spawn'] ?? null)) continue;
                $s = $w['spawn'];
                // R26 (#1089, John 2026-11-25): a stopped sub-agent leaves the list also with auto-close off; only its
                // failed start is still left for a person or the parent (R23).
                if ((string)($s['run']['runId'] ?? '') !== '' || !empty($s['moved_at'])) continue;
                if (!empty($s['close_pending'])) continue;
                $id = (string)($w['id'] ?? '');
                if ($id === '') continue;
                $state = (string)($s['state'] ?? '');
                $startedAt = (int)($s['started_at'] ?? 0);
                if (ProcessManager::isRunning($id)) {
                    // #1558: a sub-agent stays "starting" until it reports. This mark says that it ran, so an end without a report
                    // (a restart of the server, a crash) is never taken for a failed start.
                    if ($state === 'starting' && empty($s['ran_at'])) {
                        $at = self::now();
                        self::updateRecord($id, static function (array $rec) use ($at): array { $rec['spawn']['ran_at'] = $at; return $rec; });
                    }
                    continue;
                }
                // #1558: it started before this start of the server, so the restart ended it. The automatic start opens it again.
                $endedByRestart = $startedAt > 0 && $startedAt < self::bootTime();
                $failedStart = empty($s['ran_at']) && !$endedByRestart && !empty($s['auto_close']) && $state === 'starting' && !is_array($s['report'] ?? null) && $startedAt > 0
                    && self::now() - $startedAt >= self::closeWaitSeconds();
                if ($state !== 'closed' && !$failedStart) continue;
                $r = self::closeHelper($id, true);
                if (!isset($r['error'])) $gone[] = $id;
            }
        } catch (\Throwable $e) {
            // Advisory: the next tick tries again.
        }
        return $gone;
    }

    // ======================================================================
    // Slice (e): answer a sub-agent's permission prompt (R13), tag a parent's input (R22), confirm text (R16)
    // ======================================================================

    /** The tag the plugin puts in front of every text a parent types into its own sub-agent (R22). */
    public static function parentTag(array $record): string
    {
        $name = (string)($record['spawn']['parent_name'] ?? 'parent');
        $name = trim((string)preg_replace('/[^A-Za-z0-9 ._-]/', '', $name));
        return '[from parent ' . ($name !== '' ? $name : 'workspace') . '] ';
    }

    /**
     * R22: text that the CREATOR of a sub-agent types into it gets the fixed tag in front, so the sub-agent knows the
     * words come from its parent and a person reading the terminal sees who typed them. Text from any other caller
     * gets the tag "[from <caller name>] " (or "[from an agent] "). Text for a workspace that is not a sub-agent
     * stays as it is.
     *
     * @param array<string,mixed> $record The target workspace record.
     */
    public static function tagForTarget(array $record, string $text): string
    {
        if (!self::isHelper($record)) return $text;
        $caller = self::callerId();
        if ($caller !== '' && (string)($record['createdBy'] ?? '') === $caller) {
            return self::parentTag($record) . $text;
        }
        // AGENT_COMMAND_INJECTION.md: text from any other caller is tagged too. Without a tag, a line such as /models
        // would run as a command of the agent CLI with no approval. A caller that is empty or unknown is "an agent".
        $name = '';
        if ($caller !== '') {
            $rec = self::findRecord($caller);
            $name = $rec !== null ? trim((string)preg_replace('/[^A-Za-z0-9 ._-]/', '', (string)($rec['name'] ?? ''))) : '';
        }
        return '[from ' . ($name !== '' ? $name : 'an agent') . '] ' . $text;
    }

    /**
     * R13: a parent answers a permission prompt of a sub-agent that it started. Allow-once answers only: a short
     * line of plain characters, never "always". The pane must show a question now. A prompt that mentions a
     * push, the boot disk, the plugin state, an aicli tool, a remote shell or a delete is never answered here:
     * a person decides. The prompt text and the answer are recorded in the ledger.
     *
     * @return array<string,mixed>
     */
    public static function answerChildPrompt(string $workspaceId, string $text): array
    {
        try {
            if (!self::enabled()) return ['error' => self::disabledMessage()];
            $record = self::findRecord($workspaceId);
            if ($record === null) return ['error' => "No workspace with id '$workspaceId' was found."];
            $caller = self::callerId();
            if ($caller === '' || !self::isHelper($record) || (string)($record['createdBy'] ?? '') !== $caller) {
                return ['error' => 'You may answer the prompt of a sub-agent workspace that you started yourself. This workspace is not one.'];
            }
            $name = (string)($record['name'] ?? $workspaceId);
            $agentId = (string)($record['agentId'] ?? '');
            $answer = trim($text);
            if ($answer === '' || preg_match('/^[A-Za-z0-9 ._-]{1,40}$/D', $answer) !== 1) {
                return ['error' => 'An answer is a short line of letters, digits, spaces, dots and dashes, up to 40 characters. For example: 1, y, yes.'];
            }
            if (preg_match('/\b(always|forever|every ?time|don\'?t ask|never ask|all|session|remember)\b/i', $answer)) {
                return ['error' => 'Answer allow-once only. An answer that allows more than this one action is for a person to give.'];
            }
            if (!ProcessManager::isRunning($workspaceId)) return ['error' => "Sub-agent '$name' is not running."];
            if (!self::gapOpen('answer-' . $workspaceId, self::ANSWER_GAP_SECONDS)) {
                return ['error' => "You answered sub-agent '$name' too recently. Wait a few seconds and try again."];
            }
            $gate = self::gate($agentId, $workspaceId);
            if ($gate['ready']) {
                return ['error' => "Sub-agent '$name' waits for no prompt. To send a message to it, use aicli_send_input without answerPrompt."];
            }
            if (!in_array($gate['reason'], self::PROMPT_REASONS, true)) {
                return ['error' => "Sub-agent '$name' is busy, not asking a question (" . $gate['reason'] . '). Wait and look at its screen with aicli_read_workspace_screen.'];
            }
            $raw = self::$paneCapture !== null
                ? (string)(self::$paneCapture)($agentId, $workspaceId)
                : TmuxService::capturePaneRaw($agentId, $workspaceId);
            $screen = self::$paneCapture !== null ? $raw : TmuxService::plainPaneText($raw);
            $tail = implode("\n", array_slice(preg_split('/\R/', $screen) ?: [], -24));
            $word = strtolower(preg_replace('/\s+/', ' ', $answer) ?? $answer);
            $isBox = $gate['reason'] === 'opencode-permission';

            // #900: a reject is one Escape key and never an Enter. Enter takes the highlighted option, and on a
            // permission box that is "Allow once". A reject needs no deny-list check: it allows nothing.
            if (in_array($word, self::REJECT_WORDS, true) || ($isBox && in_array($word, self::REJECT_WORDS_BOX, true))) {
                $res = self::pressKey($agentId, $workspaceId, 'Escape');
                if (($res['status'] ?? '') !== 'ok') return ['error' => (string)($res['message'] ?? 'Could not press the key.')];
                (self::$sleeper ?? static function (int $ms): void { usleep($ms * 1000); })(700);
                $after = self::gate($agentId, $workspaceId);
                $resolved = !($after['ready'] === false && in_array($after['reason'], self::PROMPT_REASONS, true));
                self::emit('workspace.prompt_answered', ['workspaceId' => $workspaceId, 'agentId' => $agentId],
                    "Parent rejected a prompt of sub-agent '$name'", ['answer' => 'reject', 'prompt' => self::safeText($tail, 400), 'resolved' => $resolved]);
                return ['workspaceId' => $workspaceId, 'name' => $name, 'answered' => true, 'answer' => 'reject', 'key' => 'Escape', 'resolved' => $resolved];
            }
            if ($isBox && !in_array($word, self::ALLOW_ONCE_WORDS_BOX, true)) {
                return ['error' => "The prompt of sub-agent '$name' is an OpenCode permission box. Answer 'yes' to allow it once, or 'reject' to refuse it."];
            }
            // #965: the guard reads only the question block (the prompt box at the bottom), never older output of the
            // screen. An earlier line that names an aicli tool must not make a model-choice menu unanswerable.
            $block = self::questionBlock($screen);
            foreach (self::PROMPT_DENY_PATTERNS as $pattern) {
                if (preg_match($pattern, $block)) {
                    return ['error' => "The prompt of sub-agent '$name' looks like it touches live state, a push, a delete or another workspace. A parent may not answer it. Ask a person."];
                }
            }
            // On the permission box a typed word does nothing, so the parent presses Enter alone, and only when the
            // mark is on "Allow once": a person may have moved it to "Allow always". It never sends an arrow key.
            if ($isBox && PaneInputRules::openCodeMarkedOption($raw) !== 'once') {
                return ['error' => "The mark on the prompt of sub-agent '$name' is not on \"Allow once\", or the plugin cannot see it. Nothing was pressed. Answer 'reject', or ask a person."];
            }
            // #967: on a select box with a visible mark, a digit moves the mark to that option, and only then presses
            // Enter. It never presses Enter on a different default. A box with no visible mark keeps the typed digit.
            if (!$isBox && preg_match('/^\d{1,2}$/D', $answer) === 1) {
                $marked = self::markedOption($block);
                if ($marked !== null) {
                    $want = (int)$answer;
                    if (!in_array($want, self::optionNumbers($block), true)) {
                        return ['error' => "The prompt of sub-agent '$name' has no option $want. Nothing was pressed."];
                    }
                    if ($want !== $marked) {
                        $steps = abs($want - $marked);
                        $dir = $want > $marked ? 'Down' : 'Up';
                        for ($i = 0; $i < $steps; $i++) {
                            $k = self::pressKey($agentId, $workspaceId, $dir);
                            if (($k['status'] ?? '') !== 'ok') return ['error' => (string)($k['message'] ?? 'Could not press the key.')];
                        }
                        (self::$sleeper ?? static function (int $ms): void { usleep($ms * 1000); })(300);
                        $rawNow = self::$paneCapture !== null ? (string)(self::$paneCapture)($agentId, $workspaceId) : TmuxService::capturePaneRaw($agentId, $workspaceId);
                        $screenNow = self::$paneCapture !== null ? $rawNow : TmuxService::plainPaneText($rawNow);
                        if (self::markedOption(self::questionBlock($screenNow)) !== $want) {
                            return ['error' => "The mark of sub-agent '$name' did not move to option $want. Enter was not pressed."];
                        }
                    }
                    $res = self::pressKey($agentId, $workspaceId, 'Enter');
                    if (($res['status'] ?? '') !== 'ok') return ['error' => (string)($res['message'] ?? 'Could not press the key.')];
                    self::emit('workspace.prompt_answered', ['workspaceId' => $workspaceId, 'agentId' => $agentId],
                        "Parent answered a prompt of sub-agent '$name'", ['answer' => $answer, 'prompt' => self::safeText($tail, 400), 'selected' => $want]);
                    return ['workspaceId' => $workspaceId, 'name' => $name, 'answered' => true, 'answer' => $answer, 'selected' => $want];
                }
            }
            $res = $isBox
                ? self::pressKey($agentId, $workspaceId, 'Enter')
                : (self::$paneTyper !== null
                    ? (self::$paneTyper)($agentId, $workspaceId, $answer, true)
                    : TmuxService::pasteAndConfirm($agentId, $workspaceId, $answer, true));
            if (($res['status'] ?? '') !== 'ok') return ['error' => (string)($res['message'] ?? 'Could not type the answer.')];
            self::emit('workspace.prompt_answered', ['workspaceId' => $workspaceId, 'agentId' => $agentId],
                "Parent answered a prompt of sub-agent '$name'", ['answer' => $answer, 'prompt' => self::safeText($tail, 400)]);
            return ['workspaceId' => $workspaceId, 'name' => $name, 'answered' => true, 'answer' => $answer];
        } catch (\Throwable $e) {
            return ['error' => 'The answer could not be sent: ' . self::safeText($e->getMessage(), 300)];
        }
    }

    /**
     * #965: the question block of a screen: the last group of numbered option lines, with up to three non-blank lines
     * above it (the question) and every line below it (the footer). Without option lines, the last 8 lines. Older
     * output of the screen is not part of it.
     */
    public static function questionBlock(string $screen): string
    {
        $lines = preg_split('/\R/', rtrim($screen)) ?: [];
        $n = count($lines);
        $isOpt = static fn(string $l): bool => preg_match('/^\s*[│|]?\s*(?:[❯›>▶→]\s*)?\d{1,2}[.)]\s+\S/u', $l) === 1;
        $last = -1;
        for ($i = $n - 1; $i >= 0; $i--) {
            if ($isOpt($lines[$i])) { $last = $i; break; }
        }
        if ($last < 0) return implode("\n", array_slice($lines, -8));
        $first = $last;
        $gap = 0;
        for ($i = $last - 1; $i >= 0; $i--) {
            if ($isOpt($lines[$i])) { $first = $i; $gap = 0; continue; }
            if (trim($lines[$i]) === '' || ++$gap > 2) break;   // an option may wrap over one or two lines
        }
        $start = $first;
        for ($k = 0; $k < 3 && $start > 0 && trim($lines[$start - 1]) !== ''; $k++) $start--;
        return implode("\n", array_slice($lines, $start));
    }

    /** #967: the number of the option that carries the mark (❯, › or >), or null when no mark is visible. */
    public static function markedOption(string $block): ?int
    {
        return preg_match('/^\s*[│|]?\s*[❯›>▶→]\s*(\d{1,2})[.)]\s/mu', $block, $m) === 1 ? (int)$m[1] : null;
    }

    /** @return list<int> the option numbers that the block lists */
    public static function optionNumbers(string $block): array
    {
        preg_match_all('/^\s*[│|]?\s*(?:[❯›>▶→]\s*)?(\d{1,2})[.)]\s+\S/mu', $block, $m);
        return array_map('intval', $m[1]);
    }

    /** #966: the keys that a parent may press in the pane of its own sub-agent. */
    public const CHILD_KEYS = ['Escape', 'Enter', 'Up', 'Down', 'Tab'];

    /**
     * #966: a parent presses ONE named key in the pane of a sub-agent that it started. Only CHILD_KEYS. Enter is
     * refused while the pane shows a question that the deny list covers (Enter would take the highlighted answer).
     *
     * @return array<string,mixed>
     */
    public static function pressChildKey(string $workspaceId, string $key): array
    {
        try {
            if (!self::enabled()) return ['error' => self::disabledMessage()];
            $record = self::findRecord($workspaceId);
            if ($record === null) return ['error' => "No workspace with id '$workspaceId' was found."];
            $caller = self::callerId();
            if ($caller === '' || !self::isHelper($record) || (string)($record['createdBy'] ?? '') !== $caller) {
                return ['error' => 'You may press a key in a sub-agent workspace that you started yourself. This workspace is not one.'];
            }
            if (!in_array($key, self::CHILD_KEYS, true)) {
                return ['error' => "The key '" . self::safeText($key, 20) . "' is not allowed. Allowed keys: " . implode(', ', self::CHILD_KEYS) . '.'];
            }
            $name = (string)($record['name'] ?? $workspaceId);
            $agentId = (string)($record['agentId'] ?? '');
            if (!ProcessManager::isRunning($workspaceId)) return ['error' => "Sub-agent '$name' is not running."];
            if (!self::gapOpen('key-' . $workspaceId, self::ANSWER_GAP_SECONDS)) {
                return ['error' => "You pressed a key in sub-agent '$name' too recently. Wait a few seconds and try again."];
            }
            if ($key === 'Enter') {
                $gate = self::gate($agentId, $workspaceId);
                if (!$gate['ready'] && in_array($gate['reason'], self::PROMPT_REASONS, true)) {
                    $raw = self::$paneCapture !== null ? (string)(self::$paneCapture)($agentId, $workspaceId) : TmuxService::capturePaneRaw($agentId, $workspaceId);
                    $block = self::questionBlock(self::$paneCapture !== null ? $raw : TmuxService::plainPaneText($raw));
                    foreach (self::PROMPT_DENY_PATTERNS as $pattern) {
                        if (preg_match($pattern, $block)) {
                            return ['error' => "The prompt of sub-agent '$name' looks like it touches live state, a push, a delete or another workspace. A parent may not press Enter on it. Ask a person."];
                        }
                    }
                }
            }
            $res = self::pressKey($agentId, $workspaceId, $key);
            if (($res['status'] ?? '') !== 'ok') return ['error' => (string)($res['message'] ?? 'Could not press the key.')];
            self::emit('workspace.key_pressed', ['workspaceId' => $workspaceId, 'agentId' => $agentId], "Parent pressed {$key} in sub-agent '$name'", ['key' => $key]);
            return ['workspaceId' => $workspaceId, 'name' => $name, 'delivered' => true, 'key' => $key];
        } catch (\Throwable $e) {
            return ['error' => 'The key could not be sent: ' . self::safeText($e->getMessage(), 300)];
        }
    }

    /** One allow-listed key press into a pane (Enter or Escape). @return array<string,mixed> */
    private static function pressKey(string $agentId, string $id, string $key): array
    {
        // QUOTA_INJECTION_HOLD.md: a key from an agent (a parent pressing a key in a helper) is automatic input. A person's keys do not come here.
        $held = QuotaHoldService::refusal($id, $agentId);
        if ($held !== null) return ['status' => 'held_quota', 'message' => $held['message'], 'reset_at' => $held['reset_at']];
        return self::$paneKeyer !== null ? (self::$paneKeyer)($agentId, $id, $key) : TmuxService::sendKey($agentId, $id, $key);
    }

    /**
     * R16: what the confirm overlay says when a person closes a workspace in the Manager. For a workspace a
     * person made, or a sub-agent that reported done and has a clean, merged worktree, no confirm is needed.
     * Reads only.
     *
     * @return array<string,mixed>
     */
    public static function closeInfo(string $id): array
    {
        $record = self::findRecord($id);
        if (!self::isHelper($record)) return ['status' => 'ok', 'isHelper' => false, 'needsConfirm' => false, 'reasons' => []];
        $spawn = is_array($record['spawn'] ?? null) ? $record['spawn'] : [];
        $reasons = [];
        // A workspace that a person moved under a parent has no task to report (WORKSPACE_REPARENT.md).
        $hasTask = trim((string)($spawn['task_title'] ?? '')) !== '' && empty($spawn['moved_at']);
        if ($hasTask && ($spawn['state'] ?? '') !== 'reported_done') {
            $reasons[] = 'The task is not reported as done yet. The sub-agent has not called aicli_finish_task.';
        }
        $wt = is_array($spawn['worktree'] ?? null) ? $spawn['worktree'] : null;
        if ($wt !== null && !empty($wt['tool_made']) && is_dir((string)($wt['path'] ?? ''))) {
            $state = self::worktreeState($wt);
            if ($state['dirty'] > 0) $reasons[] = 'The worktree has ' . $state['dirty'] . ' file(s) with changes that are not committed.';
            if ($state['ahead'] > 0) $reasons[] = "The branch '" . (string)($wt['branch'] ?? '') . "' has " . $state['ahead'] . ' commit(s) that are not merged.';
        }
        return [
            'status' => 'ok', 'isHelper' => true, 'needsConfirm' => $reasons !== [],
            'parentName' => (string)($spawn['parent_name'] ?? ''), 'taskTitle' => (string)($spawn['task_title'] ?? ''),
            'name' => (string)($record['name'] ?? $id), 'reasons' => $reasons,
        ];
    }
}
