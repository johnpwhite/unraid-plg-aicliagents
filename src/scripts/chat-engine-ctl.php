<?php

declare(strict_types=1);

/**
 * chat-engine-ctl.php — the control tool of the chat engine switch (docs/specs/WEB_CHAT_VIEW.md, W2-8).
 *
 *   switch --workspace <id> --token <token>   The worker of one switch. ChatEngineService::switchEngine() starts it detached and answers at once. It runs the
 *                                switch under the lock and writes the result to switch.json. A job without the token of the switch that
 *                                shows "running" does nothing.
 *   seed --workspace <id> --agent <agent id> --conversation <saved id>
 *                                Called by the launch script when the engine file is missing. It writes "acp" only when the saved choice (else
 *                                the server default) is chat mode and chat mode may run. It prints the engine: terminal or acp.
 *
 * It is not an agent tool and it changes no setting.
 */

$_SERVER['DOCUMENT_ROOT'] = '/usr/local/emhttp';
require_once dirname(__DIR__) . '/includes/AICliAgentsManager.php';

use AICliAgents\Services\ChatEngineService;
use AICliAgents\Services\EventActor;

umask(077);
if (class_exists(EventActor::class)) EventActor::$override = ['type' => 'system'];

/** @return array<string,string> the options after the verb */
function aicli_chat_engine_options(array $argv): array
{
    $out = [];
    for ($i = 2; $i < count($argv) - 1; $i += 2) {
        if (!str_starts_with((string)$argv[$i], '--')) return [];
        $out[substr((string)$argv[$i], 2)] = (string)$argv[$i + 1];
    }
    return $out;
}

$cmd = (string)($argv[1] ?? '');
$options = aicli_chat_engine_options($argv);
switch ($cmd) {
    case 'switch':
        // Only the workspace id and the token come from the command line. Everything else is in the private switch.json.
        $workspace = (string)($options['workspace'] ?? '');
        $token = (string)($options['token'] ?? '');
        if ($workspace === '' || $token === '' || str_contains($workspace . $token, "\0")) {
            fwrite(STDERR, "The switch job is not valid.\n");
            exit(2);
        }
        (new ChatEngineService())->executeSwitch(['workspaceId' => $workspace, 'token' => $token]);
        exit(0);

    case 'seed':
        $workspace = (string)($options['workspace'] ?? '');
        $agent = (string)($options['agent'] ?? '');
        if ($workspace === '' || $agent === '' || str_contains($workspace . $agent, "\0")) {
            fwrite(STDERR, "usage: chat-engine-ctl.php seed --workspace <id> --agent <agent id> --conversation <saved id>\n");
            exit(2);
        }
        echo (new ChatEngineService())->seed($workspace, $agent, (string)($options['conversation'] ?? '')), "\n";
        exit(0);

    default:
        fwrite(STDERR, "usage: chat-engine-ctl.php switch --workspace <id> --token <token> | seed --workspace <id> --agent <agent id> --conversation <saved id>\n");
        exit(2);
}
