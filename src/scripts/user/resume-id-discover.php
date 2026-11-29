<?php
/**
 * Print the newest conversation id of one agent for one workspace folder, or nothing.
 *
 * #1127: the in-pane relaunch (Ctrl-C, then Enter) of aicli-shell.sh runs this after each agent exit for the agents
 * whose conversation id is found only in PHP (Muse Code, Kimi Code, Grok Build). It uses the same finder as the close
 * and the start (TerminalHandler::discoverLatestSessionId), so the relaunch resumes the same conversation.
 *
 * Usage: resume-id-discover.php <manager> <agentId> <workspacePath>
 * Exit 0 always when the arguments are valid; prints the id and a newline, or nothing.
 */

$manager = $argv[1] ?? '';
$agentId = $argv[2] ?? '';
$path = $argv[3] ?? '';

if (!is_file($manager) || preg_match('/^[a-z0-9][a-z0-9-]{0,63}$/D', $agentId) !== 1) {
    fwrite(STDERR, "usage: resume-id-discover.php <manager> <agentId> <workspacePath>\n");
    exit(2);
}

require_once $manager;

try {
    $id = \AICliAgents\Handlers\TerminalHandler::discoverLatestSessionId($agentId, $path);
} catch (\Throwable $e) {
    $id = null;
}
// Only a plain id goes back to the shell: it becomes one argument of the resume command.
if (is_string($id) && preg_match('/^[A-Za-z0-9._:-]{1,128}$/D', $id) === 1) {
    echo $id, PHP_EOL;
}
exit(0);
