<?php
/**
 * <module_context>
 *     <name>AgentLinkHandler</name>
 *     <description>Reads a pending agent link once. The AJAX dispatcher checks the POST CSRF token before this handler runs.</description>
 *     <dependencies>AgentLinkService.</dependencies>
 *     <constraints>The request id must belong to the supplied workspace id. The URL is returned once and then removed.</constraints>
 * </module_context>
 */

namespace AICliAgents\Handlers;

final class AgentLinkHandler
{
    /** @return array<string,mixed>|null */
    public static function handle($action, $id): ?array
    {
        if ($action !== 'read_open_link') return null;
        $workspaceId = is_scalar($_POST['workspaceId'] ?? null) ? (string)$_POST['workspaceId'] : '';
        $requestId = is_scalar($_POST['requestId'] ?? null) ? (string)$_POST['requestId'] : '';
        return \AICliAgents\Services\AgentLinkService::read($workspaceId, $requestId);
    }

    /** @return string[] */
    public static function actions(): array
    {
        return ['read_open_link'];
    }
}
