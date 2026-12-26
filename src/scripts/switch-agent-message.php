<?php

declare(strict_types=1);

/**
 * switch-agent-message.php <workspaceId> <agentId>: type the first message after a person switched a workspace to another agent.
 * AgentSwitchService starts it detached (docs/specs/SWITCH_AGENT.md, #976). The text is in a root-only state file, never in the arguments.
 */

if (PHP_SAPI !== 'cli') { http_response_code(404); exit(1); }

$_SERVER['DOCUMENT_ROOT'] = '/usr/local/emhttp';
require_once dirname(__DIR__) . '/includes/AICliAgentsManager.php';

try {
    \AICliAgents\Services\AgentSwitchService::deliverMessage((string)($argv[1] ?? ''), (string)($argv[2] ?? ''));
} catch (\Throwable $e) {
    \AICliAgents\Services\LogService::log('The first message after a switch failed: ' . $e->getMessage(), \AICliAgents\Services\LogService::LOG_ERROR, 'AgentSwitchService');
}
exit(0);
