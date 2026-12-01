<?php

declare(strict_types=1);

/**
 * codex-remote-ctl.php — the control tool of ChatGPT Remote for Codex (docs/specs/CODEX_REMOTE_APP.md, #974).
 *
 * Called by the forced command script (codex-remote-command.sh), by the supervisor, by event/stopping and by the
 * installer cleanup. It is not an agent tool and it changes no setting.
 *
 *   classify          Read SSH_ORIGINAL_COMMAND from the environment. Print ONE verdict word (posix_probe, version_probe,
 *                     server_check, proxy or refused). For proxy only, print a second line: the marker the app expects
 *                     back (#974; its ID is a checked UUID). Never run the text. A refusal is recorded with a hash and a length.
 *   env               Print HOME, CODEX_HOME, BIN and CONTROL (fixed values) for the forced command script.
 *   ensure            Make sure that the managed history app-server and phone router run. Exit 0 when both run. Exit 1 otherwise.
 *   stop <reason>     array-stop or upgrade. Block new starts, then stop the app-server and the proxies with a bounded wait.
 *                     Exit 0 only when every recorded process has exited.
 *   selfcheck         R14: remove a Codex Remote key whose restrict or forced command is missing. Prints a short summary.
 *   workspace-local   Record that one shared terminal fell back to local Codex because its fixed socket was missing or its remote client failed.
 *   workspace-joined  Record that a terminal launch joined the shared server (clears the restart and phone-disconnected marks).
 *   policy <args> <plugin args>  Print "<sandbox>/<approval>" that the shared server needs for these arguments, or exit 1 with the reason.
 *   unblock           Remove the start block (the array is up again).
 */

$_SERVER['DOCUMENT_ROOT'] = '/usr/local/emhttp';
require_once dirname(__DIR__) . '/includes/AICliAgentsManager.php';

use AICliAgents\Services\CodexRemoteCommand;
use AICliAgents\Services\CodexRemotePolicy;
use AICliAgents\Services\CodexRemoteProcess;
use AICliAgents\Services\CodexRemoteRouter;
use AICliAgents\Services\CodexRemoteService;
use AICliAgents\Services\EventActor;

umask(077);
if (class_exists(EventActor::class)) EventActor::$override = ['type' => 'system'];

$cmd = (string)($argv[1] ?? '');
switch ($cmd) {
    case 'classify':
        $raw = getenv('SSH_ORIGINAL_COMMAND');
        $v = CodexRemoteCommand::classify($raw === false ? null : $raw);
        // #1010: with the master switch off every command is refused, so the phone gets a refusal and nothing runs.
        if (!CodexRemoteService::enabled()) $v['verdict'] = CodexRemoteCommand::REFUSED;
        if ($v['verdict'] === CodexRemoteCommand::REFUSED) CodexRemoteService::recordRefusal($v);
        echo $v['verdict'], "\n";
        // #974: the proxy marker (a checked UUID) is the only client-derived value the script receives.
        if ($v['verdict'] === CodexRemoteCommand::PROXY && isset($v['marker'])) echo $v['marker'], "\n";
        exit(0);

    case 'env':
        // Fixed values for the forced command script. No text from the client is in them.
        $user = (string)(\AICliAgents\Services\ConfigService::getConfig()['user'] ?? 'root');
        $e = CodexRemoteProcess::serverEnv($user === '' ? 'root' : $user);
        echo 'HOME=', $e['HOME'], "\n", 'CODEX_HOME=', $e['CODEX_HOME'], "\n", 'BIN=', CodexRemoteProcess::codexBinary(), "\n", 'CONTROL=', CodexRemoteProcess::ensureControlDir(), "\n", 'PHONES=', CodexRemoteProcess::ensurePhoneSocketDir(), "\n";
        exit(0);

    case 'ensure':
        $r = CodexRemoteService::ensureServer();
        if (!$r['ok']) {
            fwrite(STDERR, 'codex-remote: ' . $r['message'] . "\n");
            exit(1);
        }
        exit(0);

    case 'register':
        $socket = CodexRemoteRouter::registerConnection((string)($argv[2] ?? ''), (string)($argv[3] ?? ''));
        if ($socket === null) exit(1);
        echo $socket, "\n";
        exit(0);

    case 'stop':
        $reason = (string)($argv[2] ?? '') === 'upgrade' ? 'upgrade' : 'array-stop';
        $r = CodexRemoteService::stopServer($reason);
        echo ($r['ok'] ? 'ok' : 'FAILED') . ' ' . $r['message'] . "\n";
        if (!$r['ok'] && class_exists('\AICliAgents\Services\LifecycleLogService')) {
            \AICliAgents\Services\LifecycleLogService::log(\AICliAgents\Services\LifecycleLogService::LEVEL_ERROR, 'codex_remote', 'stop_failed', ['reason' => $reason, 'left' => $r['left']]);
        }
        exit($r['ok'] ? 0 : 1);

    case 'selfcheck':
        $r = CodexRemoteService::selfCheck();
        $workspaceServers = CodexRemoteProcess::stopOrphanedWorkspaceServers();
        // #1010: a server that runs while the switch is off is stopped (the config was changed outside the page).
        if (!CodexRemoteService::enabled() && CodexRemoteProcess::isRunning()) CodexRemoteProcess::stop('disabled');
        $recovery = CodexRemoteService::recoverMissingWorkspaceServers();
        echo 'checked ' . $r['checked'] . ', removed ' . count($r['removed']) . ', rewritten ' . count($r['reinstalled'])
            . ', stopped orphaned workspace servers ' . count($workspaceServers['stopped']) . ', recovered shared workspace servers ' . count($recovery['recovered'])
            . ', recovery failures ' . count($recovery['failed']) . ', recovery given up ' . count($recovery['given_up']) . "\n";
        // A failed recovery is counted and logged once by the service (backoff); it does not make the check fail every minute.
        exit(!empty($workspaceServers['ok']) ? 0 : 1);

    case 'workspace-local':
        $workspaceId = (string)($argv[2] ?? '');
        exit(CodexRemoteProcess::markWorkspacePhoneDisconnected($workspaceId) ? 0 : 1);

    case 'workspace-policy-blocked':
        // The terminal went local because its arguments no longer match the running server's policy: the phone loses the route.
        $workspaceId = (string)($argv[2] ?? '');
        exit(CodexRemoteProcess::markWorkspacePolicyBlocked($workspaceId) ? 0 : 1);

    case 'workspace-policy-apply':
        // workspace-policy-apply <id> [max wait seconds]: #1175. The terminal relaunch found a changed sandbox or approval.
        // The messages for the person go to stderr (the terminal); stdout holds one line, the state (see
        // CodexRemoteService::applyWorkspacePolicy). Exit 0 for joined or restarted; 3 for any other state.
        $workspaceId = (string)($argv[2] ?? '');
        $wait = max(0.0, min(600.0, (float)($argv[3] ?? 120)));
        $r = CodexRemoteService::applyWorkspacePolicy($workspaceId, $wait, static function (string $m): void { fwrite(STDERR, $m . "\n"); });
        if ($r['message'] !== '') fwrite(STDERR, $r['message'] . "\n");
        echo $r['state'] . ' ' . $r['policy'] . "\n";
        exit(in_array($r['state'], ['joined', 'restarted'], true) ? 0 : 3);
    case 'workspace-joined':
        $workspaceId = (string)($argv[2] ?? '');
        exit(CodexRemoteProcess::markWorkspaceJoined($workspaceId) ? 0 : 1);

    case 'policy':
        // policy <effective args> <plugin args>: print "<sandbox>/<approval>", or the reason on stderr and exit 1.
        $p = CodexRemoteService::mapLaunchPolicy((string)($argv[2] ?? ''), (string)($argv[3] ?? ''));
        if (!$p['ok']) { fwrite(STDERR, $p['reason'] . "\n"); exit(1); }
        echo $p['sandbox'] . '/' . $p['approval'] . "\n";
        exit(0);

    case 'unblock':
        CodexRemoteProcess::unblock();
        exit(0);

    default:
        fwrite(STDERR, "usage: codex-remote-ctl.php classify|env|ensure|register <marker> <fingerprint>|stop <array-stop|upgrade>|selfcheck|workspace-local <id>|workspace-joined <id>|workspace-policy-apply <id> [wait]|policy <args> <plugin args>|unblock\n");
        exit(2);
}
