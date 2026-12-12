#!/usr/bin/env php
<?php
/**
 * Local stdio MCP adapter for the file-backed Agent Relay.
 * Identity is inherited from AICLI_SESSION_ID; no tool accepts a session id.
 * Never write logs or diagnostics to STDOUT: it is the JSON-RPC transport.
 *
 * The tool table and dispatch live in RelayMcpTools so this adapter and the
 * HTTPS adapter cannot drift apart.
 */
// STDOUT is the JSON-RPC transport: a PHP warning printed there would corrupt it.
@ini_set('display_errors', '0');

require_once __DIR__ . '/../includes/AICliAgentsManager.php';

use AICliAgents\Services\RelayMcpTools;

// Codex (and any MCP host that does not forward environment to the servers it
// spawns) leaves AICLI_SESSION_ID unset, which rejected every tool call. The
// server is always a descendant of the workspace launcher, so fall back to
// recovering identity from the process tree. Issue #123.
// #991 (docs/specs/CALLER_IDENTITY.md): the workspace now comes from the process tree and
// the tmux socket of the workspace, never from a variable the agent can set. A claim that
// does not match is refused for every tool call, and recorded. enforce() also writes the
// checked id to AICLI_SESSION_ID, so it travels to any child this server starts (below).
$callerIdentity = \AICliAgents\Services\CallerIdentity::enforce();
$session = $callerIdentity['id'];
$identityRefusal = $callerIdentity['ok'] ? '' : \AICliAgents\Services\CallerIdentity::refusalMessage($callerIdentity);

/**
 * Serve from the LIVE plugin generation, never a stale one (Forgejo #333,
 * docs/specs/RELAY_MCP_GENERATION_PINNING.md "2026-09-25").
 *
 * This server used to exec itself into the relay-mcp.php of the generation its
 * workspace launched with (#112/#123), and PHP loads its code once, so a
 * long-running session kept the Relay code it started with through every
 * update. Found on prod01 2026-09-25: after an update, a session's MCP server
 * still ran code from before linked boxes, so relay_send_direct_message stored
 * a reply to a "peer_…__szlngk" contact as a LOCAL message instead of sending
 * it to the other box, and relay_list_contacts did not know that box.
 *
 * The Relay store is SHARED state, exactly like the admin tools' state, so the
 * rule is the one admin-mcp.php already follows: each tools/list and
 * tools/call checks the live `src` link. When it names a different generation
 * from the one this process loaded, a one-request child running the live
 * generation's relay-mcp.php answers (AICLI_RELAY_MCP_ONESHOT). The stdio
 * session with the agent stays open and intact; only the code that answers
 * changes. A child that gives no answer falls back to this process, so the
 * transport never dies.
 */
const RELAY_MCP_LIVE_SRC = '/usr/local/emhttp/plugins/unraid-aicliagents/src';
$relayMcpLoadedRoot = (string)(realpath(__DIR__ . '/..') ?: '');
// #983: the one-request mode comes as the argument --oneshot. The old environment flag is read
// once and then removed, so no process that this one starts can inherit it (see admin-mcp.php).
$relayMcpOneShot = in_array('--oneshot', array_slice($argv ?? [], 1), true) || getenv('AICLI_RELAY_MCP_ONESHOT') === '1';
putenv('AICLI_RELAY_MCP_ONESHOT');
unset($_ENV['AICLI_RELAY_MCP_ONESHOT'], $_SERVER['AICLI_RELAY_MCP_ONESHOT']);

/** The live generation's relay-mcp.php when it is not the code this process loaded, else null. */
function relayMcpLiveScript(string $loadedRoot): ?string {
    $live = (string)(getenv('AICLI_RELAY_MCP_LIVE_SRC') ?: RELAY_MCP_LIVE_SRC);   // test seam
    $real = realpath($live);
    if ($real === false || $loadedRoot === '' || $real === $loadedRoot) return null;
    // Only an INSTALLED generation delegates (its tree sits under the plugin
    // directory). A copy run from a repository checkout serves itself.
    $pluginDir = realpath(dirname($live));
    if ($pluginDir === false || strpos($loadedRoot, $pluginDir . '/') !== 0) return null;
    $script = $real . '/scripts/relay-mcp.php';
    return is_file($script) ? $script : null;
}

/** Answer one JSON-RPC request line with a one-request child. Null when it gave no reply. */
function relayMcpAskChild(string $script, string $requestLine, ?bool &$started = null): ?string {
    $started = false;
    $proc = @proc_open([PHP_BINARY, $script, '--oneshot'], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
    if (!is_resource($proc)) return null;
    $started = true;
    fwrite($pipes[0], rtrim($requestLine, "\r\n") . "\n");
    fclose($pipes[0]);
    // #664 R-146: read with a deadline. A child stuck on a slow store must not block this
    // process (and so the agent's whole transport) for ever; on timeout it is stopped and
    // this process answers itself.
    $limit = (float)(getenv('AICLI_RELAY_MCP_CHILD_TIMEOUT') ?: 30);
    $deadline = microtime(true) + $limit;
    $out = '';
    stream_set_blocking($pipes[1], false);
    while (true) {
        $left = $deadline - microtime(true);
        if ($left <= 0) { @proc_terminate($proc, 9); break; }
        $read = [$pipes[1]]; $write = null; $except = null;
        $ready = @stream_select($read, $write, $except, 0, (int)min(250000, $left * 1000000));
        if ($ready === false) break;
        if ($ready > 0) {
            $chunk = fread($pipes[1], 65536);
            if ($chunk !== false && $chunk !== '') $out .= $chunk;
            elseif (feof($pipes[1])) break;
        }
    }
    fclose($pipes[1]);
    proc_close($proc);
    foreach (explode("\n", $out) as $reply) {
        $reply = trim($reply);
        if ($reply !== '' && is_array(json_decode($reply, true))) return $reply;
    }
    return null;
}

/**
 * #1096: may a tools/call run a second time in this process after its child gave no answer? Only a tool that
 * writes nothing may. A send, a request or a published event may already be stored by the child that timed out,
 * so a second run could store it twice. Any tool that is not on the read list counts as a write.
 */
function relayMcpRepeatSafe(array $request): bool {
    if ((string)($request['method'] ?? '') !== 'tools/call') return true;
    $name = (string)((is_array($request['params'] ?? null) ? $request['params'] : [])['name'] ?? '');
    return in_array($name, array_merge(RelayMcpTools::READ_ONLY_TOOLS, RelayMcpTools::AUDIT_EXEMPT_TOOLS), true);
}

function relayMcpReply($id, $result): void { echo json_encode(['jsonrpc'=>'2.0','id'=>$id,'result'=>$result], JSON_UNESCAPED_SLASHES) . "\n"; }
function relayMcpError($id, int $code, string $message): void { echo json_encode(['jsonrpc'=>'2.0','id'=>$id,'error'=>['code'=>$code,'message'=>$message]], JSON_UNESCAPED_SLASHES) . "\n"; }

// Node spawns an MCP server with a SOCKETPAIR for stdio, not a plain pipe, so PHP
// applies default_socket_timeout (60s) to every read from STDIN. An idle transport
// therefore made fgets() return false after exactly 60 seconds, the loop read that
// as end-of-file, and the server exited cleanly — "STDIO connection closed after 60s
// (cleanly)" in the client log. The client reconnected on demand, that one died at
// 60s too, and the relay_* tools read as "failed to connect" for the rest of the
// session (mvp-dmoe report, 2026-09-08; no relay-mcp.php process was alive for ANY
// of six live workspaces). A timeout is not a closed transport: only a real EOF is.
// Belt: raise the read timeout far past any idle gap. Braces: the loop below treats
// a timeout as "still connected" regardless, so the server survives either way.
@stream_set_timeout(STDIN, 86400);
$idleReads = 0;
while (true) {
    $line = fgets(STDIN);
    if ($line === false) {
        $meta = stream_get_meta_data(STDIN);
        if (!empty($meta["timed_out"])) { $idleReads = 0; continue; }   // idle, still connected
        if (feof(STDIN)) break;                                          // the client really went away
        // Neither EOF nor a timeout (an interrupted read): yield and retry rather than
        // dropping the transport, but never spin forever on a broken descriptor.
        if (++$idleReads > 200) break;
        usleep(50000);
        continue;
    }
    $idleReads = 0;
    $request=json_decode(trim($line),true); if (!is_array($request)) continue;
    $id=$request['id'] ?? null; $method=(string)($request['method'] ?? ''); $params=is_array($request['params'] ?? null) ? $request['params'] : [];
    if ($method === 'notifications/initialized') continue;
    if ($method === 'initialize') { relayMcpReply($id,['protocolVersion'=>(string)($params['protocolVersion'] ?? '2025-06-18'),'capabilities'=>['tools'=>['listChanged'=>false]],'serverInfo'=>['name'=>'aicli-relay','version'=>'1.0.0'],'instructions'=>RelayMcpTools::instructions($session)]); continue; }
    // MCP clients use ping to test a long-lived stdio transport. It has no
    // side effect and must succeed rather than being treated as an unknown
    // method, otherwise a healthy client may mark this server disconnected.
    if ($method === 'ping') { relayMcpReply($id,new stdClass()); continue; }
    // #991: a refused identity gets no tool call at all, in this process or in a one-request child.
    if ($method === 'tools/call' && $identityRefusal !== '') {
        relayMcpReply($id, ['content'=>[['type'=>'text','text'=>$identityRefusal]],'isError'=>true]); if ($relayMcpOneShot) break; continue;
    }
    if (($method === 'tools/list' || $method === 'tools/call') && !$relayMcpOneShot) {
        $liveScript = relayMcpLiveScript($relayMcpLoadedRoot);
        if ($liveScript !== null) {
            $childStarted = false;
            $reply = relayMcpAskChild($liveScript, $line, $childStarted);
            if ($reply !== null) { echo $reply . "\n"; continue; }
            // #1096: the child ran but gave no answer. It may have stored the message already. Never run a
            // write tool a second time here: say so, and tell the caller to read the delivery state.
            if ($childStarted && !relayMcpRepeatSafe($request)) {
                relayMcpReply($id, ['content'=>[['type'=>'text','text'=>'This Relay call timed out and was NOT run again. It may already be stored. Do not send it again: read relay_message_status (or relay_request_status) to see the result.']],'isError'=>true]);
                continue;
            }
            // No usable reply from a read tool (or no child at all): answer from this process rather than failing the call.
        }
    }
    // #664 R-146: an exception in a tool (a store file of the wrong shape, say) becomes an
    // error result. It must never end this long-lived process, or every relay_* tool reads
    // as "failed to connect" for the rest of the session.
    if ($method === 'tools/list') {
        try { $tools = RelayMcpTools::definitions(); } catch (\Throwable $e) { $tools = []; }
        relayMcpReply($id,['tools'=>$tools]); if ($relayMcpOneShot) break; continue;
    }
    if ($method === 'tools/call') {
        try {
            $relayArgs = is_array($params['arguments'] ?? null) ? $params['arguments'] : [];
            // #1283: an unknown or missing argument is refused in words; it is never dropped without a word.
            $argRefusal = \AICliAgents\Services\McpArgumentGuard::check(RelayMcpTools::definitions(), (string)($params['name'] ?? ''), $relayArgs);
            $result = $argRefusal !== null
                ? ['content'=>[['type'=>'text','text'=>json_encode(['status'=>'error','message'=>$argRefusal], JSON_UNESCAPED_SLASHES)]],'isError'=>true]
                : RelayMcpTools::toolResult(RelayMcpTools::call((string)($params['name'] ?? ''),$relayArgs,$session));
        } catch (\Throwable $e) {
            $result = ['content'=>[['type'=>'text','text'=>'Relay tool error: ' . $e->getMessage()]],'isError'=>true];
        }
        relayMcpReply($id,$result); if ($relayMcpOneShot) break; continue;
    }
    if ($id !== null) relayMcpError($id,-32601,'Method not found');
}
