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
 *   unblock           Remove the start block (the array is up again).
 */

$_SERVER['DOCUMENT_ROOT'] = '/usr/local/emhttp';
require_once dirname(__DIR__) . '/includes/AICliAgentsManager.php';

use AICliAgents\Services\CodexRemoteCommand;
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
        echo 'checked ' . $r['checked'] . ', removed ' . count($r['removed']) . ', rewritten ' . count($r['reinstalled'])
            . ', stopped orphaned workspace servers ' . count($workspaceServers['stopped']) . "\n";
        exit(!empty($workspaceServers['ok']) ? 0 : 1);

    case 'unblock':
        CodexRemoteProcess::unblock();
        exit(0);

    default:
        fwrite(STDERR, "usage: codex-remote-ctl.php classify|env|ensure|register <marker> <fingerprint>|stop <array-stop|upgrade>|selfcheck|unblock\n");
        exit(2);
}
