<?php
/**
 * <module_context>
 *     <name>ClaudeChatChannel</name>
 *     <description>The ChatChannel of Claude Code (docs/specs/WEB_CHAT_VIEW.md, "Channel per agent" and "Structured send and live activity",
 *     package W2-2, Forgejo #1405). Activity comes from the observe-only hook events that ChatEventLog holds: a prompt or a tool call
 *     without a later Stop is Working, a Notification after the last tool call is Waiting for you, and a Stop is Ready. Stop is the screen
 *     path (one Escape, only while the screen shows the running-turn hint). Send stays the guarded paste of the queue (deliver() says
 *     "not supported"). The model is the newest real model name in the transcript; a change queues `/model <id>` through the same queue
 *     as a message.</description>
 *     <dependencies>ChatEventLog, ScreenChatChannel (Stop), PersonPromptQueueService::submitCommand (model change), GuardPolicy and SpawnService (the effective setting), ConversationListService and ClaudeSessionNameResolver (the transcript path), WorkspaceScreenService::mask.</dependencies>
 *     <constraints>It never starts Claude, never runs `claude -p` and never opens a second Claude process. It reads no tool input and no prompt text: from the event file it reads four fields,
 *     and from the transcript only `message.model`. A workspace whose effective setting is Off reads no event file. A model change goes through the queue, so it waits for the same
 *     readiness gate as a message. The `/model` command is UNVERIFIED on the installed Claude Code (docs/specs/WEB_CHAT_VIEW.md): MODEL_COMMAND_VERIFIED stays false until the live check on
 *     prod02 has passed, and while it is false the chip shows the model and a person changes it in the terminal. The `/effort` command is not used (unverified).</constraints>
 * </module_context>
 */

namespace AICliAgents\Services;

use Closure;

final class ClaudeChatChannel implements ChatChannel
{
    /**
     * `/model <name>` is NOT usable from chat (#1423, live check on prod02): it opens the "Switch model?" confirm screen of Claude Code, which the plugin
     * cannot answer, and it saves the choice as the default for new sessions. So the picker stays read-only: it shows the model, and a person changes it in the terminal.
     */
    public const MODEL_COMMAND_VERIFIED = false;
    /** The notification types that mean the agent waits for the person. */
    public const WAITING_NOTIFICATIONS = ['permission_prompt', 'elicitation_dialog'];
    /** The newest event must be at most this old (seconds); an older file means the screen decides. */
    public const STALE_SECONDS = 600;
    /** An open turn (a prompt or tool start with no end yet) is believed this long (seconds), so a long tool is not read as Ready. */
    public const OPEN_TURN_MAX_SECONDS = 1800;
    /** How much of the end of the transcript one model read looks at. */
    private const TRANSCRIPT_TAIL_BYTES = 262144;
    /** The aliases that `/model` accepts in the Claude Code documentation. MODEL_COMMAND_VERIFIED switches them off again. */
    private const MODEL_CHOICES = [
        ['id' => 'opus', 'label' => 'Opus', 'efforts' => []],
        ['id' => 'sonnet', 'label' => 'Sonnet', 'efforts' => []],
        ['id' => 'haiku', 'label' => 'Haiku', 'efforts' => []],
    ];

    /** @var Closure():int */
    private Closure $clock;
    /** @var Closure(string):bool */
    private Closure $settingOn;
    private ?string $root;
    /** @var Closure(array<string,mixed>):?string */
    private Closure $transcriptPath;
    private bool $modelVerified;
    /** @var Closure(array<string,mixed>,string):array<string,mixed> */
    private Closure $submitCommand;
    private ChatChannel $screen;

    /**
     * Every argument is for tests; production passes none.
     * @param ?callable $clock unix time
     * @param ?callable $settingOn effective "Live activity from Claude Code hooks" of one workspace id
     * @param ?string $root the state root of the event files
     * @param ?callable $transcriptPath the transcript file of a binding
     * @param ?callable $submitCommand queue one command for a binding; returns ['status' => 'ok'|'error', 'message' => ...]
     */
    public function __construct(
        ?callable $clock = null,
        ?callable $settingOn = null,
        ?string $root = null,
        ?callable $transcriptPath = null,
        ?bool $modelVerified = null,
        ?callable $submitCommand = null,
        ?ChatChannel $screen = null
    ) {
        $this->clock = $clock !== null ? Closure::fromCallable($clock) : static fn(): int => time();
        $this->settingOn = $settingOn !== null ? Closure::fromCallable($settingOn) : static fn(string $workspaceId): bool => self::effectiveSetting($workspaceId);
        $this->root = $root;
        $this->transcriptPath = $transcriptPath !== null ? Closure::fromCallable($transcriptPath) : static fn(array $binding): ?string => self::transcriptFile($binding);
        $this->modelVerified = $modelVerified ?? self::MODEL_COMMAND_VERIFIED;
        $this->submitCommand = $submitCommand !== null ? Closure::fromCallable($submitCommand) : static fn(array $binding, string $text): array => self::queueCommand($binding, $text);
        $this->screen = $screen ?? new ScreenChatChannel();
    }

    /** Stop is the screen path: one Escape, only while the screen shows the running-turn hint. */
    public function stop(array $binding): array
    {
        $answer = $this->screen->stop($binding);
        // Claude Code sends no Stop event after an Escape. A Stop that stopped the agent closes the open turn with one row of our own,
        // so the activity does not keep Working until the 30 minute limit (H1 of the review of #1416).
        if ((string)($answer['result'] ?? '') === 'stopped') {
            $workspaceId = (string)($binding['workspaceId'] ?? '');
            $conversation = (string)($binding['conversationId'] ?? '');
            try {
                ChatEventLog::append($workspaceId, 'Stop', $conversation !== '' ? ['session_id' => $conversation] : [], ($this->clock)(), $this->root);
            } catch (\Throwable $e) {
                // The row is only a help: the screen still decides.
            }
        }
        return $answer;
    }

    /** Claude Code has no structured send. The queue uses the guarded paste. */
    public function deliver(array $binding, array $item): array
    {
        return ['supported' => false];
    }

    public function modelState(array $binding): array
    {
        $current = null;
        try {
            $file = ($this->transcriptPath)($binding);
            $model = $file !== null ? self::newestModel($file) : null;
            if ($model !== null) {
                $label = substr(WorkspaceScreenService::mask($model), 0, 80);
                $current = ['model' => $label, 'label' => $label, 'effort' => null, 'source' => 'transcript'];
            }
        } catch (\Throwable $e) {
            $current = null;
        }
        if (!$this->modelVerified) {
            return ['current' => $current, 'choices' => [], 'canChange' => false, 'reason' => 'Change the model in the terminal.'];
        }
        $state = ['current' => $current, 'choices' => self::MODEL_CHOICES, 'canChange' => true,
            'reason' => 'The change waits until the agent is ready, then it is typed for you.'];
        // L2: a queued choice shows as pending until the model of the conversation is that model, or too much time has passed.
        $pending = $this->pendingChoice($binding);
        if ($pending !== null) {
            $now = ($current['model'] ?? '') !== '' ? strtolower((string)$current['model']) : '';
            if ($now === '' || strpos($now, $pending) === false) $state['pending'] = ['model' => $pending, 'effort' => ''];
        }
        return $state;
    }

    public function setModel(array $binding, string $model, string $effort): array
    {
        $refused = static fn(string $message): array => ['result' => 'refused', 'message' => $message];
        if (!$this->modelVerified) return $refused('Change the model in the terminal.');
        if ($effort !== '') return $refused('Change the effort in the terminal.');
        $known = false;
        foreach (self::MODEL_CHOICES as $choice) {
            if ($choice['id'] === $model) { $known = true; break; }
        }
        if (!$known) return $refused('Choose a model from the list.');
        try {
            $answer = ($this->submitCommand)($binding, '/model ' . $model);
        } catch (\Throwable $e) {
            return $refused('The plugin could not queue the model change. Change it in the terminal.');
        }
        if (($answer['status'] ?? '') !== 'ok') {
            $why = (string)($answer['message'] ?? '');
            return $refused($why !== '' ? $why : 'The plugin could not queue the model change. Change it in the terminal.');
        }
        $this->savePending($binding, $model);
        return ['result' => 'queued', 'message' => 'The model change is queued. It is typed when the agent is ready.'];
    }

    /**
     * The state from the hook events, or null when this channel has no usable event source for the workspace: the setting is Off,
     * the file is missing or a link, no line is newer than the runtime epoch, or the newest line is too old.
     * `question` is true while the question tool of Claude Code (`AskUserQuestion`) has started and nothing has ended it: no later
     * tool end, Stop, prompt or other tool start of this conversation. A notification does not end it.
     * @return ?array{state:string,since:?int,last:int,open:bool,question:bool}
     */
    public function activity(array $binding): ?array
    {
        $workspaceId = (string)($binding['workspaceId'] ?? '');
        if ($workspaceId === '' || !ChatEventLog::validWorkspaceId($workspaceId)) return null;
        try {
            if (!($this->settingOn)($workspaceId)) return null;
            $epoch = (int)($binding['runtimeEpoch'] ?? 0);
            $rows = ChatEventLog::read($workspaceId, $this->root);
        } catch (\Throwable $e) {
            return null;
        }
        $conversation = (string)($binding['conversationId'] ?? '');
        $state = null;
        $since = null;
        $last = null;
        $open = false;
        $question = false;
        $otherPrompt = null;
        foreach ($rows as $row) {
            if ($row['t'] < $epoch) continue;
            // A child run inside the workspace (for example `claude -p`) has its own session id. Its events must not change this
            // conversation's state. A row without a session id, or a binding without a conversation id, is read as before.
            if ($conversation !== '' && $row['session'] !== null && $row['session'] !== $conversation) {
                // After /clear the new session has another id, while the binding still names the old one. A newer prompt from another
                // session of this workspace means the old turn is over (L4 of the review).
                if ($row['event'] === 'UserPromptSubmit') $otherPrompt = $row['t'];
                continue;
            }
            $last = $row['t'];
            if (in_array($row['event'], ['UserPromptSubmit', 'PreToolUse', 'PostToolUse', 'Stop'], true)) {
                $question = $row['event'] === 'PreToolUse' && $row['tool'] === 'AskUserQuestion';
            }
            $open = in_array($row['event'], ['UserPromptSubmit', 'PreToolUse'], true) ? true : (in_array($row['event'], ['PostToolUse', 'Stop'], true) ? false : $open);
            switch ($row['event']) {
                case 'UserPromptSubmit':
                case 'PreToolUse':
                case 'PostToolUse':
                    if ($state !== 'working') $since = $row['t'];
                    $state = 'working';
                    break;
                case 'Notification':
                    // Only a permission question or a question dialog means Waiting for you, and only in a turn that runs. The idle
                    // reminder, an unknown type and a row with no type change nothing (the screen still shows a real question).
                    if ($state === 'working' && in_array($row['ntype'], self::WAITING_NOTIFICATIONS, true)) { $state = 'waiting'; $since = $row['t']; }
                    // The idle reminder comes only when the agent has waited for the person: the turn is over, whatever Stop said.
                    if ($row['ntype'] === 'idle_prompt') $open = false;
                    break;
                case 'Stop':
                    $state = 'ready';
                    $since = $row['t'];
                    break;
            }
        }
        if ($state === null || $last === null) return null;
        // #1416: the turn is open while the newest event is a prompt or a tool start. A long tool sends nothing until it ends, and Claude Code
        // sends no Stop after an Escape or a crash, so an open turn is believed for 30 minutes, and a closed state for 10.
        $open = $open && $state === 'working';
        if ($open && $otherPrompt !== null && $otherPrompt > $last) $open = false;
        if ($open && self::transcriptInterrupted(($this->transcriptPath)($binding))) $open = false;
        if (($this->clock)() - $last > ($open ? self::OPEN_TURN_MAX_SECONDS : self::STALE_SECONDS)) return null;
        return ['state' => $state, 'since' => $since, 'last' => $last, 'open' => $open, 'question' => $question];
    }

    private function pendingPath(array $binding): ?string
    {
        $ws = (string)($binding['workspaceId'] ?? '');
        if (!ChatEventLog::validWorkspaceId($ws)) return null;
        $root = rtrim($this->root ?? ChatEventLog::stateRoot(), '/');
        return $root === '' ? null : $root . '/web-chat-claude-model/' . $ws . '.json';
    }

    private function savePending(array $binding, string $model): void
    {
        try {
            $file = $this->pendingPath($binding);
            if ($file === null) return;
            $dir = dirname($file);
            if (is_link($dir) || is_link($file)) return;
            if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) return;
            @file_put_contents($file, json_encode(['model' => $model, 'conversationId' => (string)($binding['conversationId'] ?? ''), 'at' => ($this->clock)()]), LOCK_EX);
            @chmod($file, 0600);
        } catch (\Throwable $e) {
            // The picker then shows no pending choice. The change itself is queued.
        }
    }

    /** The alias that waits in the queue for this conversation, or null. A choice older than 30 minutes is dropped. */
    private function pendingChoice(array $binding): ?string
    {
        try {
            $file = $this->pendingPath($binding);
            if ($file === null || is_link($file) || !is_file($file)) return null;
            $data = json_decode((string)@file_get_contents($file, false, null, 0, 1024), true);
            if (!is_array($data)) return null;
            $model = (string)($data['model'] ?? '');
            foreach (self::MODEL_CHOICES as $c) {
                if ($c['id'] !== $model) continue;
                if ((string)($data['conversationId'] ?? '') !== (string)($binding['conversationId'] ?? '')) return null;
                $at = $data['at'] ?? null;
                if (!is_int($at) || ($this->clock)() - $at > self::OPEN_TURN_MAX_SECONDS) return null;
                return $model;
            }
        } catch (\Throwable $e) {
            return null;
        }
        return null;
    }

    /** True when the newest row of the transcript is the line that Claude Code writes after an Escape: "[Request interrupted by user]". */
    private static function transcriptInterrupted(?string $file): bool
    {
        if ($file === null) return false;
        try {
            if (is_link($file) || !is_file($file)) return false;
            $handle = @fopen($file, 'rb');
            if (!is_resource($handle)) return false;
            try {
                $size = (int)(@fstat($handle)['size'] ?? 0);
                $start = max(0, $size - 16384);
                if ($start > 0) @fseek($handle, $start);
                $text = (string)@stream_get_contents($handle, 16384);
            } finally {
                @fclose($handle);
            }
        } catch (\Throwable $e) {
            return false;
        }
        $lines = array_values(array_filter(explode("\n", $text), static fn(string $l): bool => $l !== ''));
        if ($lines === []) return false;
        $newest = (string)$lines[count($lines) - 1];
        return strpos($newest, '[Request interrupted by user') !== false;
    }

    /** The effective setting of one workspace, from the trusted launch record. A failure counts as Off. */
    private static function effectiveSetting(string $workspaceId): bool
    {
        try {
            $record = SpawnService::findRecord($workspaceId) ?? ['id' => $workspaceId];
            $on = GuardPolicy::effectiveForLaunch($record, ConfigService::getConfig());
            return !empty($on['chatClaudeEvents']);
        } catch (\Throwable $e) {
            return false;
        }
    }

    /** Queue one command that the plugin made for a person's action. */
    private static function queueCommand(array $binding, string $text): array
    {
        $workspaceId = (string)($binding['workspaceId'] ?? '');
        $requestId = 'model-' . bin2hex(random_bytes(8));
        $result = (new PersonPromptQueueService())->submitCommand(
            $workspaceId, $workspaceId, $requestId, $text,
            (string)($binding['conversationId'] ?? ''),
            isset($binding['bindingRevision']) ? (int)$binding['bindingRevision'] : null,
            isset($binding['runtimeEpoch']) ? (int)$binding['runtimeEpoch'] : null
        );
        return is_array($result) ? $result : ['status' => 'error', 'message' => ''];
    }

    /** The newest real model name of a transcript, from the last part of the file. Null when there is none. */
    private static function newestModel(string $file): ?string
    {
        if (is_link($file) || !is_file($file)) return null;
        $handle = @fopen($file, 'rb');
        if (!is_resource($handle)) return null;
        try {
            $size = (int)(@fstat($handle)['size'] ?? 0);
            $start = max(0, $size - self::TRANSCRIPT_TAIL_BYTES);
            if ($start > 0) @fseek($handle, $start);
            $text = (string)@stream_get_contents($handle, self::TRANSCRIPT_TAIL_BYTES);
        } finally {
            @fclose($handle);
        }
        $lines = explode("\n", $text);
        if ($start > 0) array_shift($lines);
        for ($i = count($lines) - 1; $i >= 0; $i--) {
            if ($lines[$i] === '' || strpos($lines[$i], '"model"') === false) continue;
            $row = json_decode($lines[$i], true);
            if (!is_array($row) || ($row['type'] ?? '') !== 'assistant') continue;
            $model = $row['message']['model'] ?? null;
            // "<synthetic>" marks a message that the app made, not one that a model wrote.
            if (is_string($model) && preg_match('/^[A-Za-z0-9][A-Za-z0-9._:\/-]{0,79}$/D', $model) === 1) return $model;
        }
        return null;
    }

    /** The conversation file of a checked binding, or null (#1559: the store of the questions looks there for an answer in the terminal). @param array<string,mixed> $binding */
    public static function conversationFile(array $binding): ?string
    {
        return self::transcriptFile($binding);
    }

    /** The transcript of the binding. The one check lives in WebChatService, so the reader and this channel never differ. */
    private static function transcriptFile(array $binding): ?string
    {
        return WebChatService::claudeTranscriptPath($binding);
    }
}
