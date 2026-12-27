<?php
/**
 * <module_context>
 *     <name>ChatFirstMessageService</name>
 *     <description>The first message of a new workspace from the chat page (docs/specs/WEB_CHAT_FIRST_MESSAGE.md, #1539).
 *     Claude Code, Codex and OpenCode 2 make a conversation only at the first message, so there is no link to send to yet.
 *     This class types the text into the agent, once, and says when an agent is ready for it.</description>
 *     <dependencies>WorkspaceBindingService, SpawnService (safe typing), TmuxService, ChatEngineService (private folder).</dependencies>
 *     <constraints>Person only. Never types when a conversation is linked, when the run changed, or when the same request id was
 *     tried before. The state file never holds the text.</constraints>
 * </module_context>
 */

declare(strict_types=1);

namespace AICliAgents\Services;

final class ChatFirstMessageService
{
    /** The page sends only when the agent was ready, so a short wait is enough. */
    public const WAIT_SECONDS = 8;
    /** After this time a new first message of the same run may go in, for example when the first one was a command. */
    public const SETTLE_SECONDS = 60;
    /** Reasons of the readiness check that mean "the agent works". */
    private const BUSY_REASONS = ['agent-busy', 'turn-active', 'agent-queue'];
    /** Reasons that mean "the agent shows a choice", for example "Trust this folder?" of Codex. */
    private const ASK_REASONS = ['option-selector', 'selector-cursor', 'question'];

    /** Tests only. @var null|callable(string,string):array{ready:bool,reason?:string} */
    public static $gate = null;
    /** Tests only. @var null|callable(string,string,string):bool */
    public static $typer = null;
    /** Tests only. @var null|callable(string,string,int):array<string,mixed> */
    public static $bindings = null;

    /**
     * Is the agent of this workspace ready for its first message?
     *
     * @return array{ready:bool,waits:string}
     */
    public static function readiness(string $agentId, string $workspaceId): array
    {
        try {
            $gate = self::$gate !== null ? (self::$gate)($agentId, $workspaceId) : TmuxService::paneAcceptsInput($agentId, $workspaceId);
            $ready = ($gate['ready'] ?? false) === true
                || (self::$gate === null && $agentId === 'opencode2' && SpawnService::releaseNotesVisible($agentId, $workspaceId));
        } catch (\Throwable) {
            return ['ready' => false, 'waits' => 'start'];
        }
        $reason = $ready ? '' : (string)($gate['reason'] ?? '');
        return ['ready' => $ready, 'waits' => in_array($reason, self::BUSY_REASONS, true) ? 'busy' : (in_array($reason, self::ASK_REASONS, true) ? 'asks' : 'start')];
    }

    /** @return array<string,mixed> */
    public static function send(string $routeWorkspaceId, string $workspaceId, ?int $runtimeEpoch, string $requestId, string $text): array
    {
        if (!self::isPerson()) return self::error('Only a person can send a chat message.');
        if (!PersonPromptQueueService::validRequestId($requestId) || $runtimeEpoch === null) return self::error('Refresh chat before sending this message.');
        $text = trim(str_replace(["\r\n", "\r"], "\n", $text));
        $wrong = PersonPromptQueueService::textError($text);
        if ($wrong !== null) return self::error($wrong);

        $binding = self::$bindings !== null
            ? (self::$bindings)($routeWorkspaceId, $workspaceId, $runtimeEpoch)
            : (new WorkspaceBindingService())->read($routeWorkspaceId, $workspaceId, null, null, $runtimeEpoch);
        if (($binding['status'] ?? '') !== 'ok') return self::error((string)($binding['reason'] ?? '') ?: 'Refresh chat before sending this message.');
        if (($binding['state'] ?? '') !== 'not_linked') {
            return self::error('The conversation has started already. Send the message again.', 'linked');
        }
        $agentId = (string)($binding['agent'] ?? '');
        if (($binding['runtimeEpoch'] ?? null) === null) return self::error('Start the workspace to send a message.');
        if (!in_array($agentId, WorkspaceBindingService::LIVE_LINK_AGENTS, true)) return self::error('Send the first message of this agent in the terminal.');
        if (($goal = ChatGoalCommand::check($agentId, $text)) !== null) return self::error($goal);

        $dir = ChatEngineService::ensureWorkspaceDir($workspaceId);
        $lock = $dir !== null ? @fopen($dir . '/first-message.lock', 'c') : false;
        if ($dir === null || $lock === false) return self::error('The message could not be sent. Try again, or send it in the terminal.');
        // Not blocking: two devices never wait for each other, and the second one never types.
        if (!flock($lock, LOCK_EX | LOCK_NB)) {
            fclose($lock);
            return self::error('A first message is going in already. Wait a moment.', 'sent');
        }
        try {
            $file = $dir . '/first-message.json';
            $last = is_file($file) && !is_link($file) ? json_decode((string)@file_get_contents($file), true) : null;
            if (is_array($last) && (int)($last['epoch'] ?? 0) === $runtimeEpoch) {
                $typed = ($last['state'] ?? '') === 'typed';
                if (($last['requestId'] ?? '') === $requestId) {
                    return $typed
                        ? ['status' => 'ok', 'sent' => true]
                        : self::error('It is not sure that this message arrived. Look in the terminal before you send it again.', 'uncertain');
                }
                if ($typed && time() - (int)($last['at'] ?? 0) < self::SETTLE_SECONDS) {
                    return self::error('Your first message went in. The conversation shows in a moment.', 'sent');
                }
            }
            $note = static fn(string $state): bool => AtomicWriteService::write($file, (string)json_encode(['requestId' => $requestId, 'epoch' => $runtimeEpoch, 'state' => $state, 'at' => time()]), 0600);
            if (!self::readiness($agentId, $workspaceId)['ready']) return self::error('The agent is not ready for text yet. Wait a moment and send it again.', 'not_ready');
            if (!$note('typing')) return self::error('The message could not be sent. Try again, or send it in the terminal.');
            // The person wrote this text, so a usage limit does not hold it back.
            $ok = self::$typer !== null
                ? (self::$typer)($agentId, $workspaceId, $text)
                : TmuxService::asOrigin('person', static fn(): bool => SpawnService::typeFirstLine($agentId, $workspaceId, $text, self::WAIT_SECONDS, $agentId === 'opencode2'));
            if (!$ok) {
                // The state stays "typing": the text may be in the input box, so the same message never goes in by itself.
                return self::error('The agent did not take the message. Look in the terminal before you send it again.', 'uncertain');
            }
            $note('typed');
            return ['status' => 'ok', 'sent' => true];
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    private static function isPerson(): bool
    {
        try {
            return (string)(EventActor::current()['type'] ?? '') === 'human';
        } catch (\Throwable) {
            return false;
        }
    }

    /** @return array<string,mixed> */
    private static function error(string $message, string $reason = ''): array
    {
        return ['status' => 'error', 'message' => $message] + ($reason === '' ? [] : ['reason' => $reason]);
    }
}
