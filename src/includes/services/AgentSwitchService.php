<?php
declare(strict_types=1);

/**
 * <module_context>
 *     <name>AgentSwitchService</name>
 *     <description>A person switches a workspace to another agent, and the new agent can read the old conversation (docs/specs/SWITCH_AGENT.md, #976).</description>
 *     <dependencies>TerminalHandler::switchRuntime (close and start), ConversationExportService, ConfigService, ArgsService, AdminService, SpawnService, ActivityService</dependencies>
 *     <constraints>Every check and the save of the conversation come before the close. A refused start puts the old agent back. No agent tool calls this.</constraints>
 * </module_context>
 */

namespace AICliAgents\Services;

use AICliAgents\Handlers\AgentHandler;
use AICliAgents\Handlers\TerminalHandler;

final class AgentSwitchService
{
    public const MAX_FIRST_MESSAGE = 2000;
    /** How long the background step waits until the new agent takes text. */
    public const MESSAGE_WAIT_SECONDS = 180;

    /**
     * @var array<string,callable>|null Test seam. Keys: lock(id): ?array, unlock(id), close(id): array, start(id, path, chat, agent): ?array (null = it runs,
     *      else the refusal), started(id): array, installing(agent): bool, installed(agent): bool, deliver(id, agent): bool
     */
    public static ?array $runtime = null;

    private static function run(string $step, mixed ...$args): mixed
    {
        $all = (self::$runtime ?? []) + TerminalHandler::switchRuntime() + [
            'installing' => static fn(string $agent): bool => AgentHandler::isInstallInProgress($agent),
            'installed' => static fn(string $agent): bool => SpawnService::agentInstalled($agent),
            'deliver' => static fn(string $id, string $agent): bool => self::startDelivery($id, $agent),
        ];
        return $all[$step](...$args);
    }

    /** @return array<string,mixed>|null */
    private static function record(string $id): ?array
    {
        foreach (ConfigService::getWorkspaces()['sessions'] ?? [] as $w) {
            if (is_array($w) && $id !== '' && (string)($w['id'] ?? '') === $id) return $w;
        }
        return null;
    }

    private static function agentName(string $agentId): string
    {
        $name = trim((string)(AgentRegistry::getRegistry()[$agentId]['name'] ?? ''));
        return $name !== '' ? $name : $agentId;
    }

    /**
     * Why this workspace cannot be switched at all, or null.
     *
     * @param array<string,mixed>|null $record
     * @return array{reason:string,message:string}|null
     */
    private static function workspaceRefusal(?array $record): ?array
    {
        if ($record === null) return ['reason' => 'unknown_workspace', 'message' => 'This workspace is not in the list any more. Load the page again.'];
        $finished = AgentRunService::restartRefusal((string)($record['id'] ?? ''));
        if ($finished !== null) return ['reason' => 'script_run_finished', 'message' => $finished];
        if (SpawnService::hasParent($record)) return ['reason' => 'helper', 'message' => 'This is a sub-agent. It keeps the agent that it started with.'];
        return null;
    }

    /**
     * Why this agent cannot take the workspace, or null.
     *
     * @param array<string,mixed> $record
     * @return array{reason:string,message:string}|null
     */
    private static function targetRefusal(array $record, string $target): ?array
    {
        if (!isset(AgentRegistry::getRegistry()[$target])) return ['reason' => 'unknown_agent', 'message' => 'The plugin does not know this agent.'];
        $name = self::agentName($target);
        if ($target === (string)($record['agentId'] ?? '')) return ['reason' => 'same_agent', 'message' => "This workspace runs $name already."];
        if (!self::run('installed', $target)) return ['reason' => 'not_installed', 'message' => "$name is not installed. Install it in the Agent Store first."];
        if (self::run('installing', $target)) return ['reason' => 'upgrade_in_progress', 'message' => "$name is being installed or updated. Try again when that is done."];
        if (ConfigService::isSharedFolder((string)($record['path'] ?? ''), $target, (string)($record['id'] ?? ''))) {
            return ['reason' => 'folder_in_use', 'message' => "Another open workspace uses $name in this folder. Close that workspace first."];
        }
        return null;
    }

    /** @return array<string,mixed> */
    public static function options(string $id): array
    {
        $record = self::record(trim($id));
        $refusal = self::workspaceRefusal($record);
        if ($record === null || $refusal !== null) return ['status' => 'error'] + (array)$refusal;
        $id = (string)$record['id'];
        $path = (string)($record['path'] ?? '');
        $old = (string)($record['agentId'] ?? '');
        $targets = [];
        $used = array_column(array_filter(ConfigService::getWorkspaces()['sessions'] ?? [], 'is_array'), 'agentId');
        foreach (array_keys(AgentRegistry::getRegistry()) as $agentId) {
            $agentId = (string)$agentId;
            if ($agentId === $old) continue;
            $no = self::targetRefusal($record, $agentId);
            $last = $no === null && self::lastConversation($path, $agentId, $id) !== '';
            $targets[] = [
                'agentId' => $agentId, 'name' => self::agentName($agentId), 'available' => $no === null, 'reason' => $no['message'] ?? '',
                'hasConversation' => $last,
                // The window shows these at once. The other agents come after "Show all agents".
                'common' => $last || ($no === null && in_array($agentId, $used, true)),
            ];
        }
        // First the agents with a conversation here, then the ones that a workspace uses, then the rest. Within each group the order of the store stays.
        usort($targets, static fn(array $a, array $b): int => [$b['available'], $b['hasConversation'], $b['common']] <=> [$a['available'], $a['hasConversation'], $a['common']]);
        $reason = ConversationExportService::unavailableReason($id);
        return [
            'status' => 'ok', 'workspaceId' => $id,
            'source' => ['agentId' => $old, 'name' => self::agentName($old)],
            'conversation' => ['available' => $reason === '', 'reason' => $reason],
            'targets' => $targets,
            'firstMessage' => 'Read the conversation of the ' . self::agentName($old) . ' agent in {file}. Check the branch and the changed files. '
                . 'Then continue the work from the last step. Do not repeat finished work.',
            'maxFirstMessage' => self::MAX_FIRST_MESSAGE,
        ];
    }

    private static function lastConversation(string $path, string $agentId, string $id): string
    {
        return $path === '' ? '' : (string)(ConfigService::getResumeId($path, $agentId, $id) ?? '');
    }

    /** One text that the pane can take: Unix line ends and no control characters. */
    private static function cleanMessage(string $text): string
    {
        $text = str_replace(["\r\n", "\r"], "\n", $text);
        return trim((string)preg_replace('/[\x00-\x08\x0B-\x1F\x7F]/', '', $text));
    }

    /** @return array<string,mixed> */
    private static function no(string $reason, string $message): array
    {
        return ['status' => 'error', 'reason' => $reason, 'message' => $message, 'restored' => true];
    }

    /** @return array<string,mixed> */
    public static function switchAgent(string $id, string $target, bool $readOld, string $firstMessage, bool $continueLast): array
    {
        $record = self::record(trim($id));
        $target = trim($target);
        $refusal = self::workspaceRefusal($record) ?? ($record !== null ? self::targetRefusal($record, $target) : null);
        if ($record === null || $refusal !== null) return self::no((string)($refusal['reason'] ?? ''), (string)($refusal['message'] ?? ''));
        $id = (string)$record['id'];
        $path = (string)($record['path'] ?? '');
        $old = (string)($record['agentId'] ?? '');
        $message = self::cleanMessage($firstMessage);
        if (mb_strlen($message) > self::MAX_FIRST_MESSAGE) {
            return self::no('message_too_long', 'The first message is too long. It can have ' . self::MAX_FIRST_MESSAGE . ' characters.');
        }

        // The reader of some agents needs the running agent, so the conversation is saved before anything closes.
        $saved = ['file' => '', 'messages' => 0, 'leftOut' => 0];
        if ($readOld) {
            $export = ConversationExportService::export($id, $path, $old, self::agentName($old));
            if (!$export['ok']) return self::no('conversation_failed', $export['message']);
            $saved = ['file' => $export['file'], 'messages' => $export['messages'], 'leftOut' => $export['leftOut']];
            $message = str_replace('{file}', $export['file'], $message);
        }

        $busy = self::run('lock', $id);
        if ($busy !== null) return $busy + ['restored' => true];
        try {
            $closed = self::run('close', $id);
            if (($closed['reason'] ?? '') === 'close_confirm') return $closed + ['restored' => true];
            $goOn = $continueLast && self::lastConversation($path, $target, $id) !== '';
            $changed = AdminService::updateWorkspace($id, null, null, $target);
            if (isset($changed['error'])) {
                return self::putBack($id, $path, $old, $target, 'The agent of the workspace could not be changed: ' . (string)$changed['error']);
            }
            ArgsService::switchIdArgs($id, $old, $target);
            $refused = self::run('start', $id, $path, $goOn ? 'auto' : '_fresh_', $target);
            if ($refused !== null) {
                ArgsService::switchIdArgs($id, $target, $old);
                AdminService::updateWorkspace($id, null, null, $old);
                return self::putBack($id, $path, $old, $target, (string)($refused['message'] ?? self::agentName($target) . ' did not start.'));
            }
            if (!$goOn && $path !== '') ConfigService::clearResumeId($path, $target, $id);
            try {
                AgentRelayService::markConversationRestart($id, $target, $path);
            } catch (\Throwable $e) {
                LogService::log("Switch of $id: the Relay note was not written: " . $e->getMessage(), LogService::LOG_WARN, 'AgentSwitchService');
            }
        } finally {
            self::run('unlock', $id);
        }
        if ($message !== '' && self::saveMessage($id, $target, $message)) self::run('deliver', $id, $target);
        self::note($record, $old, $target, null);
        return self::run('started', $id) + $saved + ['switched' => true, 'agentId' => $target, 'agentName' => self::agentName($target)];
    }

    /**
     * The new agent does not run. The old agent has its workspace back; start it again with its own conversation.
     *
     * @return array<string,mixed>
     */
    private static function putBack(string $id, string $path, string $old, string $target, string $cause): array
    {
        $refused = self::run('start', $id, $path, 'auto', $old);
        $name = self::agentName($old);
        $message = rtrim($cause) . ' ' . ($refused === null ? "$name is back in this workspace with its conversation."
            : "The workspace belongs to $name again, but $name did not start. Open the workspace to start it.");
        $record = self::record($id);
        if ($record !== null) self::note($record, $old, $target, $message);
        return ['status' => 'error', 'reason' => 'start_failed', 'message' => $message, 'restored' => true];
    }

    /** @param array<string,mixed> $record */
    private static function note(array $record, string $old, string $target, ?string $error): void
    {
        try {
            $id = (string)($record['id'] ?? '');
            $op = 'switch_agent_' . preg_replace('/[^A-Za-z0-9_]/', '_', $id) . '_' . bin2hex(random_bytes(3));
            $name = (string)($record['name'] ?? $id);
            ActivityService::register($op, 'admin', "$name: switch from " . self::agentName($old) . ' to ' . self::agentName($target),
                ['meta' => ['kind' => 'record', 'workspaceId' => $id]]);
            if ($error === null) ActivityService::finish($op, self::agentName($target) . ' runs in this workspace now.');
            else ActivityService::fail($op, $error);
        } catch (\Throwable $e) {
            LogService::log('Switch note failed: ' . $e->getMessage(), LogService::LOG_WARN, 'AgentSwitchService');
        }
    }

    // ---- The first message --------------------------------------------------------------------------------------------

    private static function messageFile(string $id): string
    {
        return rtrim(SecretPaths::stateRoot(), '/') . '/switch-message-' . ArgsService::safeWorkspaceId($id) . '.json';
    }

    private static function saveMessage(string $id, string $agentId, string $message): bool
    {
        return AtomicWriteService::write(self::messageFile($id), (string)json_encode(['agentId' => $agentId, 'message' => $message], JSON_UNESCAPED_SLASHES), 0600);
    }

    /** The answer to the page does not wait for the new agent: a detached process types the message when the agent is ready. */
    private static function startDelivery(string $id, string $agentId): bool
    {
        $script = dirname(__DIR__, 2) . '/scripts/switch-agent-message.php';
        return UtilityService::spawnDetached(array_merge(['php'], UtilityService::phpCacheFlags(), [$script, $id, $agentId]), '/dev/null') > 0;
    }

    /** The body of switch-agent-message.php. True when the message is in the pane. */
    public static function deliverMessage(string $id, string $agentId): bool
    {
        $file = self::messageFile($id);
        $data = is_file($file) ? json_decode((string)@file_get_contents($file), true) : null;
        @unlink($file);
        $message = is_array($data) && ($data['agentId'] ?? '') === $agentId ? (string)($data['message'] ?? '') : '';
        $record = self::record($id);
        // Another switch came in between, or the workspace is gone: this message has no reader any more.
        if ($message === '' || $record === null || (string)($record['agentId'] ?? '') !== $agentId) return false;
        // The person wrote this text, so a usage limit of the new agent does not hold it back.
        $typed = TmuxService::asOrigin('person', static fn(): bool => SpawnService::typeFirstLine($agentId, $id, $message, self::MESSAGE_WAIT_SECONDS, $agentId === 'opencode2'));
        if ($typed) return true;
        $name = (string)($record['name'] ?? $id);
        $op = 'switch_message_' . preg_replace('/[^A-Za-z0-9_]/', '_', $id) . '_' . bin2hex(random_bytes(3));
        ActivityService::register($op, 'admin', "$name: the first message for " . self::agentName($agentId), ['meta' => ['kind' => 'record', 'workspaceId' => $id]]);
        ActivityService::fail($op, self::agentName($agentId) . ' was not ready for text, so the first message did not go in.', 'Open the workspace and send it: ' . $message);
        return false;
    }
}
