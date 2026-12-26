<?php
/**
 * <module_context>
 *     <name>AgentNoticeHandler</name>
 *     <description>The action `read_agent_notice`: the browser asks for the short line of one or more typed notices, after the event `agent_notice`
 *     (docs/specs/READABLE_AGENT_NOTICES.md, "The line above the terminal", package 3). The reply holds plain text only.</description>
 *     <dependencies>AgentNoticeReader, EventActor.</dependencies>
 *     <constraints>POST only, and a person only: an agent gets an error. The AJAX dispatcher checks the CSRF token before this handler runs. The name has no
 *     `chat_` prefix, because the switch Chat view blocks that prefix and the line above the terminal works with Chat view off. Only ids of notices of the
 *     supplied workspace give a line. Reading marks nothing as read.</constraints>
 * </module_context>
 */

namespace AICliAgents\Handlers;

use AICliAgents\Services\AgentNoticeReader;
use AICliAgents\Services\ConfigService;
use AICliAgents\Services\EventActor;
use AICliAgents\Services\WorkspaceOverrides;

final class AgentNoticeHandler
{
    /** @return array<string,mixed>|null */
    public static function handle($action, $id): ?array
    {
        if ($action !== 'read_agent_notice') return null;
        $method = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? ''));
        if ($method !== '' && $method !== 'POST') return ['status' => 'error', 'message' => 'This action needs a POST request.'];
        try {
            $person = (string)(EventActor::current()['type'] ?? '') === 'human';
        } catch (\Throwable $e) {
            $person = false;
        }
        if (!$person) return ['status' => 'error', 'message' => 'Only a person can read these notices.'];
        $workspaceId = is_scalar($_POST['workspaceId'] ?? null) ? (string)$_POST['workspaceId'] : '';
        $raw = is_scalar($_POST['noticeIds'] ?? null) ? (string)$_POST['noticeIds'] : '';
        $ids = $raw === '' ? [] : explode(',', $raw);
        if ($workspaceId === '' || $ids === [] || count($ids) > 20) return ['status' => 'error', 'message' => 'Name the workspace and 1 to 20 notices.'];
        foreach ($ids as $one) {
            if (preg_match('/^[a-f0-9]{32}$/D', trim($one)) !== 1) return ['status' => 'error', 'message' => 'Name the workspace and 1 to 20 notices.'];
        }
        // #1514: the setting decides here, so an open page follows a change at the next notice without a reload.
        if (!self::lineWanted($workspaceId)) return ['status' => 'ok', 'line' => ''];
        return AgentNoticeReader::lineFor($workspaceId, array_map('trim', $ids));
    }

    private static function lineWanted(string $workspaceId): bool
    {
        foreach (ConfigService::getWorkspaces()['sessions'] ?? [] as $record) {
            if (is_array($record) && (string)($record['id'] ?? '') === $workspaceId) return WorkspaceOverrides::terminalNoticeLine($record);
        }
        return WorkspaceOverrides::terminalNoticeLine([]);
    }

    /** @return string[] */
    public static function actions(): array
    {
        return ['read_agent_notice'];
    }
}
