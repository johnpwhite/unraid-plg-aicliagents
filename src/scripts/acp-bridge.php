<?php
/**
 * The ACP bridge of one workspace (docs/specs/WEB_CHAT_VIEW.md, W2-8, "Process ownership"). aicli-shell.sh runs it in the pane of the workspace,
 * in place of the agent's terminal program, when the engine file of the workspace says "acp".
 *
 * Usage: php acp-bridge.php --workspace <id> --agent <agent id> --binary <path> --cwd <folder> --conversation <saved conversation id> [--plugin-args <text>]
 *
 * Exit code: 0 after a stop signal, 3 when the conversation could not be opened (the engine file is then back to terminal), 2 for a bad call.
 */

declare(strict_types=1);

require_once dirname(__DIR__) . '/includes/AICliAgentsManager.php';

use AICliAgents\Services\AcpBridgeRunner;
use AICliAgents\Services\AgentRegistry;
use AICliAgents\Services\ChatEngineService;
use AICliAgents\Services\WebChatPermissionService;

/** @return array<string,string> */
function aicli_acp_args(array $argv): array
{
    $out = [];
    for ($i = 1; $i < count($argv) - 1; $i += 2) {
        if (!str_starts_with($argv[$i], '--')) return [];
        $out[substr($argv[$i], 2)] = $argv[$i + 1];
    }
    return $out;
}

$args = aicli_acp_args($argv);
foreach (['workspace', 'agent', 'binary', 'cwd'] as $key) {
    if (!isset($args[$key]) || $args[$key] === '' || str_contains($args[$key], "\0")) {
        fwrite(STDERR, "The chat bridge needs --$key.\n");
        exit(2);
    }
}
// In chat mode nothing in the pane can change the conversation, so the id that the switch saved in the engine file is the one to open.
// The id of the launch is the fallback.
$saved = ChatEngineService::readEngine($args['workspace']);
$args['conversation'] = (string)($saved['conversationId'] ?? '') !== '' ? (string)$saved['conversationId'] : (string)($args['conversation'] ?? '');
if ($args['conversation'] === '' || $args['conversation'] === 'auto' || $args['conversation'] === 'none' || str_contains($args['conversation'], "\0")) {
    ChatEngineService::writeEngine($args['workspace'], 'terminal', '');
    fwrite(STDOUT, "Chat mode has no conversation to open. It runs in the terminal again.\n");
    exit(3);
}

if (!ChatEngineService::runsAsRoot()) {
    // Chat mode is for root runs only, for now. The terminal runs the conversation.
    ChatEngineService::writeEngine($args['workspace'], 'terminal', $args['conversation']);
    fwrite(STDOUT, "Chat mode works only for workspaces that run as root, for now. It runs in the terminal again.\n");
    exit(3);
}

$agents = AgentRegistry::getDefaultAgents();
$acp = $agents[$args['agent']]['acp'] ?? null;
$capability = ChatEngineService::capability($args['agent'], null, $agents);
if (!is_array($acp) || !$capability['enabled']) {
    // The agent was upgraded (or never checked): chat mode cannot open this conversation. The terminal runs it again.
    ChatEngineService::writeEngine($args['workspace'], 'terminal', $args['conversation']);
    fwrite(STDOUT, "This agent version cannot open the conversation in chat mode. It runs in the terminal again.\n");
    exit(3);
}

// The command template holds {binary}, {plugin_args} and {cwd}. It is run as an argument array: no shell is involved. The plugin arguments
// are the ones of the terminal launch (OpenCode 2 keeps --standalone).
$command = AcpBridgeRunner::buildCommand((string)$acp['command'], $args['binary'], $args['cwd'], (string)($args['plugin-args'] ?? ''));
$env = [];
foreach ((array)($acp['env'] ?? []) as $name => $value) {
    if (is_string($name) && is_scalar($value) && preg_match('/^[A-Z][A-Z0-9_]{0,60}$/D', $name) === 1) $env[$name] = (string)$value;
}

$runner = new AcpBridgeRunner([
    'workspaceId' => $args['workspace'],
    'agentId' => $args['agent'],
    'command' => $command,
    'cwd' => $args['cwd'],
    'conversationId' => $args['conversation'],
    'env' => $env,
    // The person can turn "Allow permission answers from chat" off while a question waits: the bridge then cancels the question itself.
    'permissionAllowed' => static fn(): bool => WebChatPermissionService::answersEnabledFor($args['workspace']),
    'permissionCheckSeconds' => 3.0,
]);

if (function_exists('pcntl_async_signals') && function_exists('pcntl_signal')) {
    pcntl_async_signals(true);
    $stop = static function () use ($runner): void { $runner->requestStop(); };
    pcntl_signal(SIGTERM, $stop);
    pcntl_signal(SIGHUP, $stop);
    pcntl_signal(SIGINT, $stop);
}
// Typed keys do nothing in chat mode: the pane keeps its notice.
@exec('stty -echo 2>/dev/null');
exit($runner->run());
