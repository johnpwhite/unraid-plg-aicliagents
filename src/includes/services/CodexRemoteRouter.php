<?php
/**
 * <module_context>
 *     <name>CodexRemoteRouter</name>
 *     <description>A PHP CLI JSON-RPC router for the ChatGPT Remote phone connection. It applies the Codex 0.169.0 method allowlist, per-device transport limits and the #1071 conversation filter before messages reach the history app-server.</description>
 *     <dependencies>CodexRemoteService, CodexRemoteProcess, PHP CLI stream sockets.</dependencies>
 *     <constraints>The event loop uses non-blocking Unix sockets and stream_select. Logs contain only method, a short request-ID hash and fixed outcome codes. Each proxy registers one UUID and device fingerprint, then connects to a one-use socket returned by the router.</constraints>
 * </module_context>
 */

namespace AICliAgents\Services;

final class CodexRemoteRouter {
    public const CLIENT_REQUESTS = [
        'initialize', 'account/read', 'account/rateLimits/read', 'model/list',
        'thread/list', 'thread/search', 'thread/loaded/list', 'thread/read', 'thread/turns/list', 'thread/items/list',
        'thread/start', 'thread/resume', 'turn/start', 'turn/steer', 'turn/interrupt',
        'thread/queue/add', 'thread/queue/list', 'thread/queue/start',
    ];
    public const CLIENT_NOTIFICATIONS = ['initialized'];
    public const SERVER_NOTIFICATIONS = [
        'error', 'thread/started', 'thread/status/changed', 'thread/closed', 'thread/name/updated',
        'thread/queue/changed', 'turn/started', 'turn/completed', 'turn/diff/updated', 'turn/plan/updated',
        'item/started', 'item/completed', 'item/agentMessage/delta', 'item/reasoning/summaryTextDelta',
        'item/commandExecution/outputDelta', 'item/fileChange/outputDelta', 'serverRequest/resolved', 'warning', 'configWarning',
    ];
    public const SERVER_REQUESTS = ['item/commandExecution/requestApproval', 'item/fileChange/requestApproval'];
    private const THREAD_REQUESTS = [
        'thread/read', 'thread/turns/list', 'thread/items/list', 'thread/resume', 'turn/start', 'turn/steer', 'turn/interrupt',
        'thread/queue/add', 'thread/queue/list', 'thread/queue/start',
    ];
    private const POLICY_FIELDS = ['approvalPolicy', 'approval_policy', 'approvalsReviewer', 'approvals_reviewer', 'sandbox', 'sandboxPolicy', 'sandbox_policy',
        'permissions', 'runtimeWorkspaceRoots', 'runtime_workspace_roots', 'selectedCapabilityRoots', 'selected_capability_roots',
        'disabledPluginIds', 'disabled_plugin_ids', 'config', 'environments'];
    public const INPUT_SAFETY_CEILING_BYTES = CodexRemoteService::SAFETY_CEILING_BYTES;
    public const SELECT_FAILURE_BACKOFF_MICROSECONDS = 100000;

    /** @var (callable(int):void)|null test seam for the select-failure backoff */
    public static $selectFailureBackoffForTests = null;

    /** Validate a JSON-RPC message and return its direction class, or null when the envelope is unsafe. */
    public static function direction(array $message): ?string {
        if (($message['jsonrpc'] ?? null) !== '2.0') return null;
        if (array_key_exists('params', $message) && !is_array($message['params'])) return null;
        $hasMethod = isset($message['method']) && is_string($message['method']);
        $hasId = array_key_exists('id', $message);
        $hasResult = array_key_exists('result', $message) || array_key_exists('error', $message);
        if ($hasMethod && !$hasResult) {
            if ($hasId) return self::validId($message['id'], false) ? 'request' : null;
            return 'notification';
        }
        if (!$hasMethod && $hasId && $hasResult && (array_key_exists('result', $message) !== array_key_exists('error', $message)) && self::validId($message['id'], false)) {
            return 'response';
        }
        return null;
    }

    public static function validId($id, bool $allowMissing = false): bool {
        if ($id === null) return $allowMissing;
        if (is_int($id)) return $id >= 0;
        return is_string($id) && strlen($id) <= 128 && preg_match('/^[A-Za-z0-9:_-]{1,128}$/D', $id) === 1;
    }

    /** True only for a method and direction pinned by the 0.169.0 protocol review. */
    public static function allowed(string $method, string $direction): bool {
        if ($direction === 'client_request') return in_array($method, self::CLIENT_REQUESTS, true);
        if ($direction === 'client_notification') return in_array($method, self::CLIENT_NOTIFICATIONS, true);
        if ($direction === 'server_notification') return in_array($method, self::SERVER_NOTIFICATIONS, true);
        if ($direction === 'server_request') return in_array($method, self::SERVER_REQUESTS, true);
        return false;
    }

    /** Return the thread ID in the pinned camelCase protocol fields, or null when the message has none. */
    public static function threadId(array $message): ?string {
        $params = $message['params'] ?? null;
        if (!is_array($params)) return null;
        $thread = is_array($params['thread'] ?? null) ? $params['thread'] : [];
        $turn = is_array($params['turn'] ?? null) ? $params['turn'] : [];
        $id = $params['threadId'] ?? $params['thread_id'] ?? $thread['id'] ?? $thread['threadId'] ?? $turn['threadId'] ?? null;
        return is_string($id) && $id !== '' && strlen($id) <= 256 && !str_contains($id, "\0") ? $id : null;
    }

    /** Read the cwd from a thread lifecycle event when Codex includes the thread record. */
    public static function eventThreadCwd(array $message): ?string {
        $params = is_array($message['params'] ?? null) ? $message['params'] : [];
        $thread = is_array($params['thread'] ?? null) ? $params['thread'] : [];
        $cwd = $params['cwd'] ?? $thread['cwd'] ?? null;
        return is_string($cwd) && $cwd !== '' && !str_contains($cwd, "\0") ? $cwd : null;
    }

    /** A request that names a thread is allowed only after its exact CWD has passed the current filter. */
    public static function threadRequestAllowed(array $message, array $threadCwds, string $mode, callable $cwdAllowed): bool {
        $method = (string)($message['method'] ?? '');
        if (!in_array($method, self::THREAD_REQUESTS, true)) return true;
        $threadId = self::threadId($message);
        if ($threadId === null || !array_key_exists($threadId, $threadCwds)) return false;
        $cwd = $threadCwds[$threadId];
        return is_string($cwd) && $cwdAllowed($cwd, $mode) && self::threadCwdMatches($message, $cwd);
    }

    /** An approval reply is accepted only while its original thread remains allowed. */
    public static function approvalResponseAllowed(?string $threadId, array $threadCwds, string $mode, callable $cwdAllowed): bool {
        if ($threadId === null || !array_key_exists($threadId, $threadCwds)) return false;
        $cwd = $threadCwds[$threadId];
        return is_string($cwd) && $cwdAllowed($cwd, $mode);
    }

    /** Restrict a list request to server-selected exact working directories. */
    public static function constrainDiscovery(array $message, string $mode, ?array $allowedCwds): array {
        if (!in_array((string)($message['method'] ?? ''), ['thread/list', 'thread/search'], true) || $mode === 'all') return $message;
        if (!is_array($message['params'] ?? null)) $message['params'] = [];
        if ((string)$message['method'] === 'thread/list') {
            $requested = $message['params']['cwd'] ?? null;
            if (is_string($requested)) $requested = [$requested];
            if (is_array($requested)) $allowedCwds = array_values(array_intersect($allowedCwds ?? [], array_filter($requested, 'is_string')));
            $message['params']['cwd'] = array_values($allowedCwds ?? []);
        }
        return $message;
    }

    /** Filter list and search rows again after Codex returns them. Unknown metadata fails closed. */
    public static function filterDiscovery(array $message, string $mode, callable $cwdAllowed, array &$threadCwds): array {
        $method = (string)($message['method'] ?? '');
        $result = $message['result'] ?? null;
        if (!is_array($result) || !is_array($result['data'] ?? null)) return $message;
        if ($method === 'thread/list' || $method === 'thread/search') {
            $kept = [];
            $allowedIds = [];
            foreach ($result['data'] as $row) {
                $thread = $method === 'thread/search' ? ($row['thread'] ?? null) : $row;
                if (!is_array($thread)) continue;
                $id = (string)($thread['id'] ?? '');
                $cwd = (string)($thread['cwd'] ?? '');
                if ($id === '' || $cwd === '' || !$cwdAllowed($cwd, $mode)) continue;
                $threadCwds[$id] = $cwd;
                $allowedIds[$id] = true;
                $kept[] = $row;
            }
            $result['data'] = $kept;
            if (is_array($result['readStates'] ?? null)) {
                $result['readStates'] = array_intersect_key($result['readStates'], $allowedIds);
            }
        } elseif ($method === 'thread/loaded/list') {
            $result['data'] = array_values(array_filter($result['data'], static fn($id): bool => is_string($id) && isset($threadCwds[$id]) && $cwdAllowed($threadCwds[$id], $mode)));
        }
        $message['result'] = $result;
        return $message;
    }

    /** Apply #1071 checks to a response that contains one thread. */
    public static function responseThreadCwd(array $message): ?string {
        $thread = $message['result']['thread'] ?? null;
        return is_array($thread) && is_string($thread['cwd'] ?? null) ? $thread['cwd'] : null;
    }

    /** Reject policy and alternate-history fields that can replace the plugin-selected thread context. */
    public static function hasUnsafeThreadOptions(array $message, string $method): bool {
        $params = is_array($message['params'] ?? null) ? $message['params'] : [];
        foreach (self::POLICY_FIELDS as $field) {
            if (array_key_exists($field, $params) && $params[$field] !== null) return true;
        }
        if ($method === 'thread/resume') {
            foreach (['path', 'history'] as $field) {
                if (array_key_exists($field, $params) && $params[$field] !== null) return true;
            }
        }
        return false;
    }

    /** Phone turns may not ask the root app-server to read local image or audio paths. */
    public static function hasLocalMediaInput(array $message): bool {
        $params = is_array($message['params'] ?? null) ? $message['params'] : [];
        $input = $params['input'] ?? null;
        if (!is_array($input)) return false;
        foreach ($input as $item) {
            if (!is_array($item)) continue;
            if (in_array($item['type'] ?? null, ['localImage', 'localAudio'], true)
                || array_key_exists('localImage', $item) || array_key_exists('localAudio', $item)) return true;
        }
        return false;
    }

    /** Admission counts both one-use listeners and established phone peers. */
    public static function canRegisterConnection(string $fingerprint, array $listeners, array $peers, int $maxTotal, int $maxPerDevice, int $pendingTotal = 0): bool {
        if ($maxTotal < 1 || $maxPerDevice < 1) return false;
        $total = count($listeners) + count($peers) + max(0, $pendingTotal);
        $forDevice = 0;
        foreach ([$listeners, $peers] as $connections) {
            foreach ($connections as $connection) {
                if ((string)($connection['fingerprint'] ?? '') === $fingerprint) $forDevice++;
            }
        }
        return $total < $maxTotal && $forDevice < $maxPerDevice;
    }

    /** A short, one-way request identifier for logs. Never return caller-supplied text. */
    public static function requestIdHash($id): string {
        if ((!is_int($id) && !is_string($id)) || $id === '') return '';
        return substr(hash('sha256', gettype($id) . ':' . (string)$id), 0, 12);
    }

    /** A per-turn working directory may not differ from the thread's recorded directory. */
    public static function threadCwdMatches(array $message, ?string $threadCwd): bool {
        $params = is_array($message['params'] ?? null) ? $message['params'] : [];
        if (!array_key_exists('cwd', $params) || $params['cwd'] === null) return true;
        return is_string($params['cwd']) && $threadCwd !== null && $params['cwd'] === $threadCwd;
    }

    /** Build a JSON-RPC error with a fixed message. */
    public static function errorMessage($id, int $code, string $message): string {
        return (string)json_encode(['jsonrpc' => '2.0', 'id' => $id, 'error' => ['code' => $code, 'message' => $message]], JSON_UNESCAPED_SLASHES) . "\n";
    }

    /** Start the router daemon. The process manager starts and stops this process. */
    public static function run(string $user): void {
        $dir = CodexRemoteProcess::ensureControlDir();
        $controlPath = $dir . '/router-control.sock';
        foreach ((array)glob($dir . '/phone-*.sock') as $staleSocket) @unlink($staleSocket);
        @unlink($controlPath);
        $server = @stream_socket_server('unix://' . $controlPath, $errno, $error, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN);
        if (!is_resource($server)) {
            fwrite(STDERR, "codex-remote-router: control socket failed\n");
            exit(1);
        }
        @chmod($controlPath, 0600);
        stream_set_blocking($server, false);
        self::eventLoop($server, $user, $dir);
    }

    /** Register a one-use phone socket. The marker and fingerprint come from the verified forced-command path. */
    public static function registerConnection(string $marker, string $fingerprint): ?string {
        if (!preg_match('/^[0-9A-F]{8}-[0-9A-F]{4}-[0-9A-F]{4}-[0-9A-F]{4}-[0-9A-F]{12}$/D', $marker)
            || !preg_match('/^SHA256:[A-Za-z0-9+\/]{43}$/D', $fingerprint)
            || !CodexRemoteService::hasDevice($fingerprint)) return null;
        $dir = CodexRemoteProcess::controlDir();
        $path = $dir . '/phone-' . $marker . '.sock';
        if (strlen($path) > 100 || file_exists($path)) return null;
        $sock = @stream_socket_client('unix://' . $dir . '/router-control.sock', $errno, $error, 2.0);
        if (!is_resource($sock)) return null;
        stream_set_timeout($sock, 2);
        $request = json_encode(['op' => 'register', 'marker' => $marker, 'fingerprint' => $fingerprint], JSON_UNESCAPED_SLASHES) . "\n";
        if (@fwrite($sock, $request) !== strlen($request)) { fclose($sock); return null; }
        $reply = fgets($sock, 4096);
        fclose($sock);
        $data = is_string($reply) ? json_decode($reply, true) : null;
        return is_array($data) && ($data['ok'] ?? false) === true && ($data['socket'] ?? '') === $path ? $path : null;
    }

    /** @param resource $control */
    private static function eventLoop($control, string $user, string $dir): void {
        $listeners = [];
        $controlClients = [];
        $peers = [];
        $meta = [];
        // @phpstan-ignore-next-line The router is a daemon: the loop ends only when the process gets a stop signal.
        while (true) {
            $read = [$control];
            $write = [];
            $meta[(int)$control] = ['type' => 'control_listener'];
            foreach ($listeners as $id => $listener) {
                $read[] = $listener['socket'];
                $meta[(int)$listener['socket']] = ['type' => 'phone_listener', 'id' => $id];
            }
            foreach ($controlClients as $id => $client) {
                if (!$client['reading'] || $client['out'] !== '') $write[] = $client['socket'];
                if ($client['reading']) $read[] = $client['socket'];
                $meta[(int)$client['socket']] = ['type' => 'control_client', 'id' => $id];
            }
            foreach ($peers as $id => $peer) {
                if (!$peer['close_after_flush'] && !$peer['backend_connecting'] && self::canReadPeer($peer, 'client')) $read[] = $peer['client'];
                if (!$peer['close_after_flush'] && self::canReadPeer($peer, 'backend')) $read[] = $peer['backend'];
                if ($peer['to_backend'] !== '' || $peer['backend_connecting']) $write[] = $peer['backend'];
                if ($peer['to_client'] !== '') $write[] = $peer['client'];
                $meta[(int)$peer['client']] = ['type' => 'phone_client', 'id' => $id];
                $meta[(int)$peer['backend']] = ['type' => 'backend', 'id' => $id];
            }
            $except = [];
            $n = @stream_select($read, $write, $except, 0, 200000);
            if ($n === false) {
                self::handleSelectFailure($listeners, $peers);
                continue;
            }
            foreach ($read as $sock) {
                $m = $meta[(int)$sock] ?? [];
                if (($m['type'] ?? '') === 'control_listener') {
                    $client = @stream_socket_accept($control, 0);
                    if (is_resource($client)) {
                        $limits = CodexRemoteService::defaults();
                        if (count($listeners) + count($peers) + self::pendingControlCount($controlClients) >= (int)$limits['max_connections']) {
                            self::log('', '', '', 'connection_limit');
                            @fclose($client);
                        } else {
                            stream_set_blocking($client, false);
                            $controlClients[(int)$client] = ['socket' => $client, 'in' => '', 'out' => '', 'reading' => true];
                        }
                    }
                    continue;
                }
                if (($m['type'] ?? '') === 'phone_listener') {
                    self::acceptPhone($sock, (string)$m['id'], $listeners, $peers, $dir);
                    continue;
                }
                if (($m['type'] ?? '') === 'control_client') {
                    self::readControl($sock, (int)$m['id'], $controlClients, $listeners, $peers, $dir);
                    continue;
                }
                if (($m['type'] ?? '') === 'phone_client') self::readPeer((string)$m['id'], 'client', $peers);
                elseif (($m['type'] ?? '') === 'backend') self::readPeer((string)$m['id'], 'backend', $peers);
            }
            foreach ($write as $sock) {
                $m = $meta[(int)$sock] ?? [];
                if (($m['type'] ?? '') === 'control_client') self::writeControl((int)$m['id'], $controlClients);
                elseif (($m['type'] ?? '') === 'backend' && isset($peers[$m['id']]) && $peers[$m['id']]['backend_connecting']) {
                    $peer = $peers[$m['id']];
                    if (@stream_socket_get_name($peer['backend'], true) === false) { self::closePeer((string)$m['id'], $peers, $listeners); continue; }
                    $peers[$m['id']]['backend_connecting'] = false;
                } elseif (($m['type'] ?? '') === 'backend') self::writePeer((string)$m['id'], 'backend', $peers);
                elseif (($m['type'] ?? '') === 'phone_client') self::writePeer((string)$m['id'], 'client', $peers);
            }
            foreach (array_keys($peers) as $id) {
                if (!isset($peers[$id]) || $peers[$id]['close_after_flush']) continue;
                if ($peers[$id]['client_in'] !== '' && self::canDrainPeer($peers[$id], 'client')) {
                    self::drainPeerBuffer((string)$id, 'client', $peers);
                }
                if (isset($peers[$id]) && $peers[$id]['backend_in'] !== '' && self::canDrainPeer($peers[$id], 'backend')) {
                    self::drainPeerBuffer((string)$id, 'backend', $peers);
                }
            }
            self::maintainConnections($listeners, $peers);
        }
    }

    private static function pendingControlCount(array $clients): int {
        $count = 0;
        foreach ($clients as $client) if (!empty($client['reading'])) $count++;
        return $count;
    }

    /** Run all deadline and stalled-peer cleanup after a failed select, then back off before retrying. */
    public static function handleSelectFailure(array &$listeners, array &$peers, ?float $now = null): void {
        self::maintainConnections($listeners, $peers, $now);
        if (is_callable(self::$selectFailureBackoffForTests)) {
            (self::$selectFailureBackoffForTests)(self::SELECT_FAILURE_BACKOFF_MICROSECONDS);
        } else {
            usleep(self::SELECT_FAILURE_BACKOFF_MICROSECONDS);
        }
    }

    /** @param array<string,array<string,mixed>> $listeners @param array<string,array<string,mixed>> $peers */
    private static function maintainConnections(array &$listeners, array &$peers, ?float $now = null): void {
        $now ??= microtime(true);
        foreach ($listeners as $marker => $listener) {
            $timeout = (int)($listener['limits']['setup_timeout'] ?? 0);
            if ($timeout > 0 && $now - (float)$listener['registered_at'] >= $timeout) {
                @fclose($listener['socket']);
                @unlink($listener['path']);
                unset($listeners[$marker]);
            }
        }
        foreach (array_keys($peers) as $id) {
            if (!isset($peers[$id])) continue;
            $p = $peers[$id];
            if (!empty($p['queue_overflow'])) {
                self::closeQueueOverflow((string)$id, $peers);
                continue;
            }
            $limit = (int)$p['limits']['stalled_timeout'];
            if ($limit > 0 && $p['client_stalled_since'] > 0 && $now - $p['client_stalled_since'] >= $limit) {
                self::log((string)$p['marker'], '', '', 'stalled_timeout');
                self::closePeer((string)$id, $peers, $listeners);
                continue;
            }
            if (!$p['initialized'] && (int)$p['limits']['setup_timeout'] > 0 && $now >= $p['setup_deadline']) {
                self::log((string)$p['marker'], '', '', 'setup_timeout');
                self::closePeer((string)$id, $peers, $listeners);
                continue;
            }
            if ($p['close_after_flush'] && $p['to_client'] === '' && $p['to_backend'] === '') {
                self::closePeer((string)$id, $peers, $listeners);
            }
        }
    }

    public static function messageCap(array $peer): int {
        $configured = (int)($peer['limits']['message_bytes'] ?? 0);
        return $configured > 0 ? min($configured, CodexRemoteService::SAFETY_CEILING_BYTES) : CodexRemoteService::SAFETY_CEILING_BYTES;
    }

    public static function bufferCap(array $peer): int {
        $configured = (int)($peer['limits']['buffer_bytes'] ?? 0);
        return $configured > 0 ? min($configured, CodexRemoteService::SAFETY_CEILING_BYTES) : CodexRemoteService::SAFETY_CEILING_BYTES;
    }

    public static function inputBufferHasRoom(int $currentBytes): bool {
        return $currentBytes < self::INPUT_SAFETY_CEILING_BYTES;
    }

    public static function incompleteInputAtLimit(string $buffer, int $limit): bool {
        return $limit > 0 && strlen($buffer) >= $limit && strpos($buffer, "\n") === false;
    }

    public static function canDrainPeer(array $peer, string $side = 'client'): bool {
        $cap = self::bufferCap($peer);
        if ($side === 'backend') return strlen((string)($peer['to_client'] ?? '')) < $cap;
        return strlen((string)($peer['to_backend'] ?? '')) < $cap && strlen((string)($peer['to_client'] ?? '')) < $cap;
    }

    /** Pause reads from both sockets when either destination queue reaches its cap. */
    public static function canReadPeer(array $peer, string $side = 'client'): bool {
        $input = strlen((string)($peer[$side . '_in'] ?? ''));
        return self::inputBufferHasRoom($input) && self::canDrainPeer($peer, $side);
    }

    private static function readControl($sock, int $id, array &$clients, array &$listeners, array &$peers, string $dir): void {
        $chunk = @fread($sock, 4096);
        if ($chunk === false || ($chunk === '' && feof($sock))) { self::closeControl($id, $clients); return; }
        if ($chunk !== '') $clients[$id]['in'] .= $chunk;
        if (strlen($clients[$id]['in']) > 2048) { self::closeControl($id, $clients); return; }
        $end = strpos($clients[$id]['in'], "\n");
        if ($end === false) return;
        $data = json_decode(substr($clients[$id]['in'], 0, $end), true);
        $ok = is_array($data) && ($data['op'] ?? '') === 'register'
            && preg_match('/^[0-9A-F]{8}-[0-9A-F]{4}-[0-9A-F]{4}-[0-9A-F]{4}-[0-9A-F]{12}$/D', (string)($data['marker'] ?? '')) === 1
            && preg_match('/^SHA256:[A-Za-z0-9+\/]{43}$/D', (string)($data['fingerprint'] ?? '')) === 1
            && CodexRemoteService::enabled() && CodexRemoteService::hasDevice((string)$data['fingerprint']);
        $fingerprint = $ok ? (string)$data['fingerprint'] : '';
        $marker = $ok ? (string)$data['marker'] : '';
        $defaults = CodexRemoteService::defaults();
        $pending = self::pendingControlCount($clients) - (!empty($clients[$id]['reading']) ? 1 : 0);
        if ($ok && !self::canRegisterConnection($fingerprint, $listeners, $peers,
            (int)$defaults['max_connections'], (int)$defaults['max_connections_per_device'], $pending)) {
            self::log($marker, '', '', 'connection_limit');
            $ok = false;
        }
        $path = $ok ? $dir . '/phone-' . $marker . '.sock' : '';
        if ($ok && strlen($path) <= 100 && !file_exists($path) && !isset($listeners[$marker])) {
            $listener = @stream_socket_server('unix://' . $path, $errno, $error, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN);
            if (is_resource($listener)) {
                @chmod($path, 0600);
                stream_set_blocking($listener, false);
                $deviceLimits = CodexRemoteService::deviceLimits($fingerprint);
                $listeners[$marker] = ['socket' => $listener, 'path' => $path, 'fingerprint' => (string)$data['fingerprint'],
                    'limits' => $deviceLimits, 'registered_at' => microtime(true)];
                $reply = ['ok' => true, 'socket' => $path];
            } else $reply = ['ok' => false];
        } else $reply = ['ok' => false];
        $clients[$id]['out'] = json_encode($reply, JSON_UNESCAPED_SLASHES) . "\n";
        $clients[$id]['reading'] = false;
    }

    private static function writeControl(int $id, array &$clients): void {
        if (!isset($clients[$id])) return;
        $n = @fwrite($clients[$id]['socket'], $clients[$id]['out']);
        if ($n === false || $n >= strlen($clients[$id]['out'])) self::closeControl($id, $clients);
        elseif ($n > 0) $clients[$id]['out'] = substr($clients[$id]['out'], $n);
    }

    private static function closeControl(int $id, array &$clients): void {
        if (isset($clients[$id])) { @fclose($clients[$id]['socket']); unset($clients[$id]); }
    }

    private static function acceptPhone($listener, string $marker, array &$listeners, array &$peers, string $dir): void {
        if (!isset($listeners[$marker])) return;
        $client = @stream_socket_accept($listener, 0);
        if (!is_resource($client)) return;
        stream_set_blocking($client, false);
        $config = $listeners[$marker];
        unset($listeners[$marker]);
        @fclose($listener);
        $backendPath = $dir . '/history.sock';
        $backend = @stream_socket_client('unix://' . $backendPath, $errno, $error, 1.0, STREAM_CLIENT_CONNECT | STREAM_CLIENT_ASYNC_CONNECT);
        if (!is_resource($backend)) { @fclose($client); @unlink($config['path']); return; }
        stream_set_blocking($backend, false);
        $id = $marker;
        $peers[$id] = [
            'client' => $client, 'backend' => $backend, 'backend_connecting' => true,
            'client_in' => '', 'backend_in' => '', 'to_backend' => '', 'to_client' => '',
            'marker' => $marker, 'fingerprint' => $config['fingerprint'], 'limits' => $config['limits'], 'socket_path' => $config['path'],
            'setup_deadline' => microtime(true) + max(1, (int)$config['limits']['setup_timeout']), 'initialized' => false, 'initializing' => false, 'awaiting_initialized' => false,
            'client_stalled_since' => 0.0, 'close_after_flush' => false, 'next_id' => 0, 'pending' => [], 'internal' => [], 'server_requests' => [], 'thread_cwds' => [],
        ];
        @unlink($config['path']);
    }

    private static function readPeer(string $id, string $side, array &$peers): void {
        if (!isset($peers[$id])) return;
        $sock = $peers[$id][$side];
        $key = $side . '_in';
        $remaining = self::INPUT_SAFETY_CEILING_BYTES - strlen($peers[$id][$key]);
        if ($remaining <= 0) {
            self::log((string)$peers[$id]['marker'], '', '', 'input_buffer_cap');
            self::closePeer($id, $peers, []);
            return;
        }
        $chunk = @fread($sock, min(8192, $remaining));
        if ($chunk === false || ($chunk === '' && feof($sock))) { self::closePeer($id, $peers, []); return; }
        if ($chunk === '') return;
        $peers[$id][$key] .= $chunk;
        $limit = self::messageCap($peers[$id]);
        if (self::incompleteInputAtLimit($peers[$id][$key], $limit)) {
            self::log((string)$peers[$id]['marker'], '', '', 'message_too_large');
            self::closePeer($id, $peers, []);
            return;
        }
        self::drainPeerBuffer($id, $side, $peers);
    }

    private static function drainPeerBuffer(string $id, string $side, array &$peers): void {
        if (!isset($peers[$id])) return;
        $key = $side . '_in';
        $limit = self::messageCap($peers[$id]);
        while (($newline = strpos($peers[$id][$key], "\n")) !== false) {
            $line = substr($peers[$id][$key], 0, $newline);
            $peers[$id][$key] = substr($peers[$id][$key], $newline + 1);
            if ($limit > 0 && strlen($line) + 1 > $limit) {
                if ($side === 'client') self::rejectOversizedRequest($id, $line, $peers);
                else {
                    self::log((string)$peers[$id]['marker'], '', '', 'message_too_large');
                    self::closePeer($id, $peers, []);
                }
                return;
            }
            $message = json_decode($line, true);
            if (!is_array($message)) { self::closePeer($id, $peers, []); return; }
            if ($side === 'client') self::clientMessage($id, $message, $peers);
            else self::backendMessage($id, $message, $peers);
            if (!isset($peers[$id])) return;
            if (!empty($peers[$id]['queue_overflow'])) {
                self::log((string)$peers[$id]['marker'], (string)($message['method'] ?? ''), self::safeId($message['id'] ?? null), 'queue_cap');
                self::closePeer($id, $peers, []);
                return;
            }
            if (!self::canDrainPeer($peers[$id], $side)) return;
        }
        if (isset($peers[$id]) && self::incompleteInputAtLimit($peers[$id][$key], $limit)) {
            self::log((string)$peers[$id]['marker'], '', '', 'message_too_large');
            self::closePeer($id, $peers, []);
        }
    }

    private static function rejectOversizedRequest(string $id, string $line, array &$peers): void {
        $message = json_decode($line, true);
        if (!is_array($message) || self::direction($message) !== 'request') {
            self::closePeer($id, $peers, []);
            return;
        }
        self::queue($peers[$id], 'to_client', self::errorMessage($message['id'], -32600, 'Message is too large.'));
        $peers[$id]['close_after_flush'] = true;
        self::log($id, (string)$message['method'], self::safeId($message['id']), 'oversized_message');
    }

    private static function clientMessage(string $id, array $message, array &$peers): void {
        $p =& $peers[$id];
        $direction = self::direction($message);
        if ($direction === null) { self::closePeer($id, $peers, []); return; }
        $method = (string)($message['method'] ?? '');
        if ($direction === 'notification') {
            if (!self::allowed($method, 'client_notification')) { self::log($id, $method, '', 'drop_notification'); return; }
            if ($method !== 'initialized' || !$p['awaiting_initialized']) { self::closePeer($id, $peers, []); return; }
            $p['initialized'] = true;
            $p['initializing'] = false;
            $p['awaiting_initialized'] = false;
            self::queue($p, 'to_backend', json_encode($message, JSON_UNESCAPED_SLASHES) . "\n");
            return;
        }
        if ($direction === 'response') {
            $key = self::idKey($message['id']);
            if (!isset($p['server_requests'][$key])) { self::closePeer($id, $peers, []); return; }
            $approval = $p['server_requests'][$key];
            unset($p['server_requests'][$key]);
            if (!self::approvalResponseAllowed($approval['thread_id'], $p['thread_cwds'], CodexRemoteService::conversationMode(), [CodexRemoteService::class, 'conversationCwdAllowed'])) {
                self::queue($p, 'to_backend', self::errorMessage($approval['backend_id'], -32001, 'This conversation is not available.'));
                self::log($id, 'approval', self::safeId($message['id']), 'deny_approval', (string)$approval['thread_id']);
                return;
            }
            $message['id'] = $approval['backend_id'];
            self::queue($p, 'to_backend', json_encode($message, JSON_UNESCAPED_SLASHES) . "\n");
            return;
        }
        if (!self::allowed($method, 'client_request')) {
            self::queue($p, 'to_client', self::errorMessage($message['id'], -32601, 'Method not found.'));
            self::log($id, $method, self::safeId($message['id']), 'deny_method');
            return;
        }
        if (!$p['initialized']) {
            if ($method !== 'initialize' || $p['initializing']) { self::closePeer($id, $peers, []); return; }
            $p['initializing'] = true;
        } elseif ($method === 'initialize') {
            self::queue($p, 'to_client', self::errorMessage($message['id'], -32600, 'The connection is already initialized.'));
            return;
        }
        if (self::hasUnsafeThreadOptions($message, $method)) {
            self::queue($p, 'to_client', self::errorMessage($message['id'], -32602, 'The requested policy or thread source is not allowed.'));
            self::log($id, $method, self::safeId($message['id']), 'deny_policy');
            return;
        }
        if ($method === 'turn/start' && self::hasLocalMediaInput($message)) {
            self::queue($p, 'to_client', self::errorMessage($message['id'], -32602, 'Local image and audio files are not available from the phone.'));
            self::log($id, $method, self::safeId($message['id']), 'deny_local_media');
            return;
        }
        if ($method === 'thread/start' && !self::safeThreadStart($message, CodexRemoteService::conversationMode())) {
            self::queue($p, 'to_client', self::errorMessage($message['id'], -32602, 'The requested workspace is not available.'));
            self::log($id, $method, self::safeId($message['id']), 'deny_cwd');
            return;
        }
        if (in_array($method, ['thread/list', 'thread/search'], true)) {
            $mode = CodexRemoteService::conversationMode();
            $cwds = CodexRemoteService::conversationCwds($mode);
            if ($mode !== 'all' && $cwds === []) {
                self::queue($p, 'to_client', json_encode(['jsonrpc' => '2.0', 'id' => $message['id'], 'result' => ['data' => [], 'nextCursor' => null, 'backwardsCursor' => null]], JSON_UNESCAPED_SLASHES) . "\n");
                return;
            }
            $message = self::constrainDiscovery($message, $mode, $cwds);
        }
        $threadId = self::threadId($message);
        if (in_array($method, self::THREAD_REQUESTS, true)) {
            if ($threadId === null) {
                self::queue($p, 'to_client', self::errorMessage($message['id'], -32602, 'A conversation ID is required.'));
                self::log($id, $method, self::safeId($message['id']), 'deny_thread');
                return;
            }
            if (array_key_exists($threadId, $p['thread_cwds'])) {
                if (!self::threadRequestAllowed($message, $p['thread_cwds'], CodexRemoteService::conversationMode(), [CodexRemoteService::class, 'conversationCwdAllowed'])) {
                    self::queue($p, 'to_client', self::errorMessage($message['id'], -32001, 'This conversation is not available.'));
                    self::log($id, $method, self::safeId($message['id']), 'deny_thread', $threadId);
                    return;
                }
                self::forwardClientRequest($p, $message, $method, $threadId);
                return;
            }
            // A saved phone ID may not appear in this connection's list. Read only its metadata first,
            // then forward the phone request only if the current filter allows its recorded CWD.
            $internalId = self::newBackendId($p);
            $p['internal'][$internalId] = ['message' => $message, 'client_id' => $message['id'], 'thread_id' => $threadId];
            self::queue($p, 'to_backend', json_encode(['jsonrpc' => '2.0', 'id' => $internalId, 'method' => 'thread/read',
                'params' => ['threadId' => $threadId, 'includeTurns' => false]], JSON_UNESCAPED_SLASHES) . "\n");
            return;
        }
        self::forwardClientRequest($p, $message, $method, $threadId);
    }

    public static function safeThreadStart(array $message, string $mode): bool {
        $params = is_array($message['params'] ?? null) ? $message['params'] : [];
        $cwd = $params['cwd'] ?? null;
        if (!is_string($cwd) || $cwd === '' || str_contains($cwd, "\0")) return false;
        if ($mode === 'all') return CodexRemoteService::isManagedWorkspaceCwd($cwd);
        return CodexRemoteService::conversationCwdAllowed($cwd, $mode);
    }

    private static function forwardClientRequest(array &$peer, array $message, string $method, ?string $threadId): void {
        $clientId = $message['id'];
        $backendId = self::newBackendId($peer);
        $message['id'] = $backendId;
        $peer['pending'][self::idKey($backendId)] = ['client_id' => $clientId, 'method' => $method, 'thread_id' => $threadId];
        self::queue($peer, 'to_backend', json_encode($message, JSON_UNESCAPED_SLASHES) . "\n");
        self::log((string)$peer['marker'], $method, self::safeId($clientId), 'forward', $threadId ?? '');
    }

    private static function backendMessage(string $id, array $message, array &$peers): void {
        $p =& $peers[$id];
        $direction = self::direction($message);
        if ($direction === null) { self::closePeer($id, $peers, []); return; }
        if ($direction === 'response') {
            $key = self::idKey($message['id']);
            if (isset($p['internal'][$key])) {
                $lookup = $p['internal'][$key];
                unset($p['internal'][$key]);
                $thread = $message['result']['thread'] ?? null;
                $cwd = self::responseThreadCwd($message);
                $threadId = (string)$lookup['thread_id'];
                if (!is_array($thread) || (string)($thread['id'] ?? '') !== $threadId || $cwd === null
                    || !CodexRemoteService::conversationCwdAllowed($cwd)
                    || !self::threadCwdMatches($lookup['message'], $cwd)) {
                    self::queue($p, 'to_client', self::errorMessage($lookup['client_id'], -32001, 'This conversation is not available.'));
                    self::log($id, 'thread/read', self::safeId($lookup['client_id']), 'deny_thread');
                    return;
                }
                $p['thread_cwds'][$threadId] = $cwd;
                self::forwardClientRequest($p, $lookup['message'], (string)$lookup['message']['method'], $threadId);
                return;
            }
            if (!isset($p['pending'][$key])) { self::closePeer($id, $peers, []); return; }
            $pending = $p['pending'][$key];
            unset($p['pending'][$key]);
            $message['id'] = $pending['client_id'];
            $method = (string)$pending['method'];
            if ($pending['thread_id'] !== null && !self::approvalResponseAllowed($pending['thread_id'], $p['thread_cwds'], CodexRemoteService::conversationMode(), [CodexRemoteService::class, 'conversationCwdAllowed'])) {
                self::queue($p, 'to_client', self::errorMessage($pending['client_id'], -32001, 'This conversation is not available.'));
                self::log($id, $method, self::safeId($pending['client_id']), 'deny_thread');
                return;
            }
            if ($method === 'initialize') $p['awaiting_initialized'] = true;
            if ($method === 'thread/read') {
                $cwd = self::responseThreadCwd($message);
                $thread = $message['result']['thread'] ?? null;
                $threadId = (string)($pending['thread_id'] ?? '');
                if ($cwd === null || !is_array($thread) || (string)($thread['id'] ?? '') !== $threadId
                    || !CodexRemoteService::conversationCwdAllowed($cwd)
                    || ($p['thread_cwds'][$threadId] ?? null) !== $cwd) {
                    self::queue($p, 'to_client', self::errorMessage($pending['client_id'], -32001, 'This conversation is not available.'));
                    self::log($id, $method, self::safeId($pending['client_id']), 'deny_thread');
                    return;
                }
                $threadId = (string)($pending['thread_id'] ?? ($message['result']['thread']['id'] ?? ''));
                if ($threadId !== '') $p['thread_cwds'][$threadId] = $cwd;
            }
            if (in_array($method, ['thread/list', 'thread/search', 'thread/loaded/list'], true)) {
                $message['method'] = $method;
                $message = self::filterDiscovery($message, CodexRemoteService::conversationMode(), [CodexRemoteService::class, 'conversationCwdAllowed'], $p['thread_cwds']);
                unset($message['method']);
            }
            if ($method === 'thread/start') {
                $thread = $message['result']['thread'] ?? [];
                if (!is_array($thread) || !is_string($thread['id'] ?? null) || !is_string($thread['cwd'] ?? null)
                    || !CodexRemoteService::conversationCwdAllowed($thread['cwd'])) {
                    self::queue($p, 'to_client', self::errorMessage($pending['client_id'], -32001, 'This conversation is not available.'));
                    self::log($id, $method, self::safeId($pending['client_id']), 'deny_thread');
                    return;
                }
                $p['thread_cwds'][$thread['id']] = $thread['cwd'];
            }
            self::queue($p, 'to_client', json_encode($message, JSON_UNESCAPED_SLASHES) . "\n");
            return;
        }
        if ($direction === 'notification') {
            $method = (string)$message['method'];
            if (!self::allowed($method, 'server_notification')) { self::log($id, $method, '', 'drop_notification'); return; }
            $threadId = self::threadId($message);
            if ($method === 'thread/started' && $threadId !== null) {
                $cwd = self::eventThreadCwd($message);
                if ($cwd !== null && CodexRemoteService::conversationCwdAllowed($cwd)) $p['thread_cwds'][$threadId] = $cwd;
            }
            if ($threadId !== null && !self::approvalResponseAllowed($threadId, $p['thread_cwds'], CodexRemoteService::conversationMode(), [CodexRemoteService::class, 'conversationCwdAllowed'])) {
                self::log($id, $method, '', 'drop_unknown_thread');
                return;
            }
            if (in_array($method, ['thread/started', 'thread/status/changed', 'thread/closed', 'thread/name/updated', 'thread/queue/changed',
                'turn/started', 'turn/completed', 'turn/diff/updated', 'turn/plan/updated', 'item/started', 'item/completed', 'item/agentMessage/delta',
                'item/reasoning/summaryTextDelta', 'item/commandExecution/outputDelta', 'item/fileChange/outputDelta'], true) && $threadId === null) {
                self::log($id, $method, '', 'drop_unknown_thread');
                return;
            }
            self::queue($p, 'to_client', json_encode($message, JSON_UNESCAPED_SLASHES) . "\n");
            return;
        }
        $method = (string)$message['method'];
        if (!self::allowed($method, 'server_request')) {
            if (!self::queueBackendResponse($id, self::errorMessage($message['id'], -32601, 'Method not found.'), $peers)) return;
            self::log($id, $method, self::safeId($message['id']), 'deny_server_method');
            return;
        }
        $threadId = self::threadId($message);
        if (!self::approvalResponseAllowed($threadId, $p['thread_cwds'], CodexRemoteService::conversationMode(), [CodexRemoteService::class, 'conversationCwdAllowed'])) {
            self::queueBackendResponse($id, self::errorMessage($message['id'], -32001, 'This conversation is not available.'), $peers);
            return;
        }
        $backendId = $message['id'];
        $clientId = self::newBackendId($p);
        $message['id'] = $clientId;
        $p['server_requests'][self::idKey($clientId)] = ['backend_id' => $backendId, 'thread_id' => $threadId];
        self::queue($p, 'to_client', json_encode($message, JSON_UNESCAPED_SLASHES) . "\n");
        self::log($id, $method, self::safeId($backendId), 'approval_forward', $threadId ?? '');
    }

    private static function newBackendId(array &$peer): string { return 'aicli-' . (string)$peer['marker'] . '-' . (++$peer['next_id']); }
    private static function idKey($id): string { return gettype($id) . ':' . (string)$id; }
    private static function safeId($id): string { return self::requestIdHash($id); }

    /** Append only when this one destination queue remains under its configured and hard safety caps. */
    public static function queue(array &$peer, string $field, string $bytes): bool {
        if (!in_array($field, ['to_backend', 'to_client'], true)) return false;
        if (!empty($peer['queue_overflow'])) return false;
        if (strlen((string)($peer[$field] ?? '')) + strlen($bytes) > self::bufferCap($peer)) {
            $peer['queue_overflow'] = true;
            return false;
        }
        $wasEmpty = $peer[$field] === '';
        $peer[$field] .= $bytes;
        if ($field === 'to_client' && $wasEmpty && $bytes !== '') $peer['client_stalled_since'] = microtime(true);
        return true;
    }

    /** Keep a fixed router reply within the app-server bound when it is already back-pressured. */
    private static function queueBackendResponse(string $id, string $bytes, array &$peers): bool {
        if (!isset($peers[$id])) return false;
        if (!self::queue($peers[$id], 'to_backend', $bytes)) {
            self::log((string)$peers[$id]['marker'], '', '', 'queue_cap');
            self::closePeer($id, $peers, []);
            return false;
        }
        return true;
    }

    private static function closeQueueOverflow(string $id, array &$peers): void {
        if (!isset($peers[$id]) || empty($peers[$id]['queue_overflow'])) return;
        self::log((string)$peers[$id]['marker'], '', '', 'queue_cap');
        self::closePeer($id, $peers, []);
    }

    private static function writePeer(string $id, string $side, array &$peers): void {
        if (!isset($peers[$id])) return;
        $field = $side === 'backend' ? 'to_backend' : 'to_client';
        if ($peers[$id][$field] === '') return;
        $n = @fwrite($peers[$id][$side], $peers[$id][$field]);
        if ($n === false) { self::closePeer($id, $peers, []); return; }
        if ($n > 0) {
            $peers[$id][$field] = substr($peers[$id][$field], $n);
            if ($side === 'client') $peers[$id]['client_stalled_since'] = $peers[$id][$field] === '' ? 0.0 : microtime(true);
        }
    }

    private static function closePeer(string $id, array &$peers, array $listeners): void {
        if (!isset($peers[$id])) return;
        @fclose($peers[$id]['client']);
        @fclose($peers[$id]['backend']);
        @unlink((string)$peers[$id]['socket_path']);
        unset($peers[$id]);
    }

    private static function log(string $connection, string $method, string $requestIdHash, string $outcome, string $threadId = ''): void {
        fwrite(STDERR, 'codex-remote-router connection=' . preg_replace('/[^A-F0-9-]/', '', $connection) . ' method=' . preg_replace('/[^A-Za-z0-9\/-]/', '', $method)
            . ' id_hash=' . preg_replace('/[^a-f0-9]/', '', $requestIdHash) . ' thread=' . preg_replace('/[^A-Za-z0-9:_-]/', '', substr($threadId, 0, 128))
            . ' outcome=' . preg_replace('/[^a-z_]/', '', $outcome) . "\n");
    }
}
