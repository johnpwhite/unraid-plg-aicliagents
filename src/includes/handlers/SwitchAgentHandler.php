<?php
declare(strict_types=1);

/**
 * <module_context>
 *     <name>SwitchAgentHandler</name>
 *     <description>The page actions of "Switch to another agent" (docs/specs/SWITCH_AGENT.md, #976).</description>
 *     <dependencies>AgentSwitchService</dependencies>
 *     <constraints>Thin. AICliAjax has checked the method and the CSRF token and has put the POST fields into $_GET.</constraints>
 * </module_context>
 */

namespace AICliAgents\Handlers;

use AICliAgents\Services\AgentSwitchService;

final class SwitchAgentHandler
{
    /** @return array<string,mixed>|null */
    public static function handle(mixed $action, mixed $id): ?array
    {
        if ($action === 'switch_agent_options') return AgentSwitchService::options((string)$id);
        if ($action !== 'switch_agent') return null;
        $field = static fn(string $name): string => is_string($_GET[$name] ?? null) ? $_GET[$name] : '';
        return AgentSwitchService::switchAgent((string)$id, $field('targetAgentId'), $field('readOld') === '1', $field('firstMessage'), $field('continueLast') === '1');
    }

    /** @return list<string> */
    public static function actions(): array
    {
        return ['switch_agent_options', 'switch_agent'];
    }
}
