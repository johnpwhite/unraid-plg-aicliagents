#!/usr/bin/env php
<?php
/**
 * The event hook of the Claude Code chat (docs/specs/WEB_CHAT_VIEW.md, "Backend: the Claude event hook", package W2-2, Forgejo #1405).
 *
 * Claude Code runs this script on UserPromptSubmit, PreToolUse, PostToolUse, Stop and Notification. The script only OBSERVES. It reads
 * the hook input on stdin, adds one line (time, event name, tool name, session id) to the event file of the workspace, and exits.
 *
 * Usage: aicli-chat-event-hook.php --event=<UserPromptSubmit|PreToolUse|PostToolUse|Stop|Notification>
 *
 * Hard rules, because this runs on every tool call of every Claude Code workspace on the box:
 *   - It acts only when the launch variable AICLI_CHAT_EVENTS is 1 and AICLI_SESSION_ID is set. Otherwise it does nothing.
 *   - It never writes to stdout or stderr. Claude Code must never read anything from it as a decision.
 *   - The exit code is always 0, also after an error, a missing or full or read-only folder, or bad input.
 *   - It loads one small file (ChatEventLog) and no autoloader, no config and no network. It writes no tool input, no prompt and no reply.
 *   - The wait for stdin is short (half a second at most), so a hook input that never ends cannot hold Claude Code.
 */

// Whatever happens below, the exit code stays 0 and nothing is shown. The shutdown function also covers a fatal error.
@ini_set('display_errors', '0');
@ini_set('log_errors', '0');
@error_reporting(0);
register_shutdown_function(static function (): void {
    exit(0);
});

if (getenv('AICLI_CHAT_EVENTS') !== '1') {
    exit(0);
}
$aicliWorkspace = getenv('AICLI_SESSION_ID');
if (!is_string($aicliWorkspace) || $aicliWorkspace === '') {
    exit(0);
}

try {
    $aicliEvent = null;
    foreach (array_slice($argv ?? [], 1) as $aicliArg) {
        if (is_string($aicliArg) && strncmp($aicliArg, '--event=', 8) === 0) {
            $aicliEvent = substr($aicliArg, 8);
        }
    }

    // Read at most 256 KiB of stdin, and wait at most half a second for it.
    $aicliRaw = '';
    $aicliDeadline = microtime(true) + 0.5;
    while (strlen($aicliRaw) < 262144 && microtime(true) < $aicliDeadline) {
        $aicliRead = [STDIN];
        $aicliWrite = null;
        $aicliExcept = null;
        $aicliWait = max(0, (int)(($aicliDeadline - microtime(true)) * 1000000));
        if (@stream_select($aicliRead, $aicliWrite, $aicliExcept, 0, $aicliWait) < 1) {
            break;
        }
        $aicliChunk = @fread(STDIN, 65536);
        if ($aicliChunk === false || $aicliChunk === '') {
            break; // end of input
        }
        $aicliRaw .= $aicliChunk;
    }
    $aicliInput = json_decode($aicliRaw, true);
    if (!is_array($aicliInput)) {
        $aicliInput = [];
    }

    require_once __DIR__ . '/../includes/services/ChatEventLog.php';
    \AICliAgents\Services\ChatEventLog::append($aicliWorkspace, $aicliEvent, $aicliInput, time());
} catch (\Throwable $aicliError) {
    // Nothing to do. The hook never fails a tool call.
}
exit(0);
