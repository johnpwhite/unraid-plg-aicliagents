<?php
/**
 * <module_context>
 *     <name>CodexRemoteRouter</name>
 *     <description>A PHP CLI JSON-RPC router for the ChatGPT Remote phone connection. It applies the Codex 0.169.0 method allowlist, per-device transport limits and the #1071 conversation filter, then routes live threads to their owning workspace app-server.</description>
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

    /** Only the terminal TUI may answer an approval; the phone can observe it but cannot resolve it. */
    public static function approvalResponseMayForward(array $approval, string $actor): bool {
        return $actor === 'terminal' && (string)($approval['decision_owner'] ?? '') === 'terminal';
    }

    /** Unix sockets are not regular files. Check their lstat mode directly. */
    public static function isWorkspaceUnixSocket(string $path): bool {
        return CodexRemoteProcess::isUnixSocketPath($path);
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

    /** Return a unique eligible workspace for an exact cwd. Duplicate paths fail closed. */
    public static function workspaceForCwd(string $cwd, array $workspaces): ?string {
        if ($cwd === '' || str_contains($cwd, "\0")) return null;
        $matches = [];
        foreach ($workspaces as $workspace) {
            if (!is_array($workspace) || (string)($workspace['path'] ?? '') !== $cwd) continue;
            $id = (string)($workspace['id'] ?? '');
            if ($id !== '') $matches[$id] = true;
        }
        return count($matches) === 1 ? (string)array_key_first($matches) : null;
    }

    /** Return the sole app-server that claims a thread; zero and duplicate claims fail closed. */
    public static function uniqueThreadOwner(array $claims): ?string {
        $owners = [];
        foreach ($claims as $owner) if (is_string($owner) && $owner !== '') $owners[$owner] = true;
        return count($owners) === 1 ? (string)array_key_first($owners) : null;
    }

    /** A history row may belong to a live workspace server, so verify it before phone thread operations. */
    public static function needsWorkspaceOwnerLookup(?string $owner): bool {
        return $owner === null || $owner === 'history';
    }

    /** Consume one phone approval response. The same request ID can never be forwarded twice. */
    public static function consumeApprovalResponse(array &$pending, $clientId): ?array {
        $key = gettype($clientId) . ':' . (string)$clientId;
        if (!isset($pending[$key]) || !is_array($pending[$key])) return null;
        $approval = $pending[$key];
        unset($pending[$key]);
        return $approval;
    }

    /** Remove phone approval replies when the owning app-server resolves them on another client. */
    public static function invalidateResolvedApproval(array &$pending, string $backendKey, $backendId): void {
        foreach ($pending as $key => $approval) {
            if (is_array($approval) && (string)($approval['backend_key'] ?? '') === $backendKey
                && gettype($approval['backend_id'] ?? null) === gettype($backendId)
                && (string)($approval['backend_id'] ?? '') === (string)$backendId) unset($pending[$key]);
        }
    }

    /** Read the string IDs from the pinned thread/loaded/list result. */
    public static function loadedThreadIds(array $message): array {
        $data = $message['result']['data'] ?? null;
        if (!is_array($data)) return [];
        $ids = [];
        foreach ($data as $id) {
            if (is_string($id) && $id !== '' && strlen($id) <= 256 && !str_contains($id, "\0")) $ids[$id] = true;
        }
        return array_keys($ids);
    }

    /** Apply #1071 checks to a response that contains one thread. */
    public static function responseThreadCwd(array $message): ?string {
        $thread = $message['result']['thread'] ?? null;
        return is_array($thread) && is_string($thread['cwd'] ?? null) ? $thread['cwd'] : null;
    }

    /** Validate supplied policy fields against plugin values and reject alternate-history fields. */
    public static function hasUnsafeThreadOptions(array $message, string $method): bool {
        $params = is_array($message['params'] ?? null) ? $message['params'] : [];
        foreach (self::POLICY_FIELDS as $field) {
            if (!array_key_exists($field, $params) || $params[$field] === null) continue;
            if (!self::isPinnedPolicyValue($method, $field, $params[$field])) return true;
        }
        if ($method === 'thread/resume') {
            foreach (['path', 'history'] as $field) {
                if (array_key_exists($field, $params) && $params[$field] !== null) return true;
            }
        }
        return false;
    }

    /** Pin thread policy to the values used by the plugin-managed app-server. */
    public static function pinEffectivePolicy(array $message, string $method): ?array {
        if (self::hasUnsafeThreadOptions($message, $method)) return null;
        $fields = match ($method) {
            'thread/start', 'thread/resume' => [
                'approvalPolicy' => 'on-request',
                'approvalsReviewer' => 'user',
                'sandbox' => 'danger-full-access',
            ],
            'turn/start' => [
                'approvalPolicy' => 'on-request',
                'approvalsReviewer' => 'user',
                'sandboxPolicy' => ['type' => 'dangerFullAccess'],
            ],
            default => [],
        };
        if ($fields !== []) {
            if (!is_array($message['params'] ?? null)) $message['params'] = [];
            foreach ($fields as $field => $value) $message['params'][$field] = $value;
        }
        return $message;
    }

    /** A caller may repeat the plugin values, but cannot select a different policy. */
    private static function isPinnedPolicyValue(string $method, string $field, $value): bool {
        if (in_array($field, ['approval_policy', 'approvals_reviewer', 'sandbox_policy', 'runtime_workspace_roots', 'selected_capability_roots',
            'disabled_plugin_ids'], true)) return false;
        if (in_array($method, ['thread/start', 'thread/resume'], true)) {
            return match ($field) {
                'approvalPolicy' => $value === 'on-request',
                'approvalsReviewer' => $value === 'user',
                'sandbox' => $value === 'danger-full-access',
                default => false,
            };
        }
        if ($method === 'turn/start') {
            if ($field === 'approvalPolicy') return $value === 'on-request';
            if ($field === 'approvalsReviewer') return $value === 'user';
            if ($field === 'sandboxPolicy') return is_array($value) && count($value) === 1 && ($value['type'] ?? null) === 'dangerFullAccess';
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

    /** Reject local files on every method that carries the Codex UserInput array. */
    public static function hasUnsafeLocalMediaRequest(array $message): bool {
        $params = is_array($message['params'] ?? null) ? $message['params'] : [];
        return array_key_exists('input', $params) && self::hasLocalMediaInput($message);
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
        return is_string($params['cwd']) && $threadCwd !== null
            && CodexRemoteService::canonicalWorkspaceCwd($params['cwd']) === CodexRemoteService::canonicalWorkspaceCwd($threadCwd);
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
        // @phpstan-ignore-next-line The router is a daemon: the loop ends only when the process gets a stop signal.
        while (true) {
            $meta = [];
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
                foreach ((array)($peer['workspace_backends'] ?? []) as $backendKey => $workspaceBackend) {
                    if (!$peer['close_after_flush'] && !empty($workspaceBackend['ready']) && self::canReadWorkspaceBackend($peer, (string)$backendKey)) {
                        $read[] = $workspaceBackend['socket'];
                    }
                    if (!empty($workspaceBackend['connecting']) || (string)($workspaceBackend['to_backend'] ?? '') !== '') {
                        $write[] = $workspaceBackend['socket'];
                    }
                    $meta[(int)$workspaceBackend['socket']] = ['type' => 'workspace_backend', 'id' => $id, 'backend_key' => (string)$backendKey];
                }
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
                elseif (($m['type'] ?? '') === 'workspace_backend') self::readWorkspaceBackend((string)$m['id'], (string)$m['backend_key'], $peers);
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
                elseif (($m['type'] ?? '') === 'workspace_backend') {
                    $id = (string)$m['id'];
                    $key = (string)$m['backend_key'];
                    if (!isset($peers[$id]['workspace_backends'][$key])) continue;
                    $backend = $peers[$id]['workspace_backends'][$key];
                    if (!empty($backend['connecting'])) {
                        if (@stream_socket_get_name($backend['socket'], true) === false) {
                            self::dropWorkspaceBackend($id, $key, $peers, 'workspace_connect');
                            continue;
                        }
                        $peers[$id]['workspace_backends'][$key]['connecting'] = false;
                        self::startWorkspaceHandshake($id, $key, $peers);
                    } else self::writeWorkspaceBackend($id, $key, $peers);
                }
            }
            foreach (array_keys($peers) as $id) {
                if (!isset($peers[$id]) || $peers[$id]['close_after_flush']) continue;
                if ($peers[$id]['client_in'] !== '' && self::canDrainPeer($peers[$id], 'client')) {
                    self::drainPeerBuffer((string)$id, 'client', $peers);
                }
                if (isset($peers[$id]) && $peers[$id]['backend_in'] !== '' && self::canDrainPeer($peers[$id], 'backend')) {
                    self::drainPeerBuffer((string)$id, 'backend', $peers);
                }
                foreach (array_keys((array)($peers[$id]['workspace_backends'] ?? [])) as $backendKey) {
                    if (isset($peers[$id]['workspace_backends'][$backendKey]['in'])
                        && $peers[$id]['workspace_backends'][$backendKey]['in'] !== ''
                        && self::canDrainWorkspaceBackend($peers[$id], (string)$backendKey)) {
                        self::drainPeerBuffer((string)$id, 'backend', $peers, (string)$backendKey);
                    }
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
            foreach ((array)($p['thread_owners'] ?? []) as $threadId => $owner) {
                if ($owner !== 'history' && !self::workspaceRouteAvailable((string)$owner)) {
                    self::log((string)$p['marker'], '', '', 'share_revoked', (string)$threadId);
                    self::closePeer((string)$id, $peers, $listeners);
                    continue 2;
                }
            }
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
                continue;
            }
            if (isset($peers[$id])) self::syncWorkspaceBackends((string)$id, $peers);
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
        if (!self::inputBufferHasRoom($input) || !self::canDrainPeer($peer, $side)) return false;
        if ($side === 'client') {
            foreach ((array)($peer['workspace_backends'] ?? []) as $backend) {
                if (strlen((string)($backend['to_backend'] ?? '')) >= self::bufferCap($peer)) return false;
            }
        }
        return true;
    }

    /** A workspace socket has its own bounded input and output queues and shares the phone output queue. */
    public static function canReadWorkspaceBackend(array $peer, string $backendKey): bool {
        $backend = $peer['workspace_backends'][$backendKey] ?? null;
        return is_array($backend)
            && self::inputBufferHasRoom(strlen((string)($backend['in'] ?? '')))
            && strlen((string)($backend['to_backend'] ?? '')) < self::bufferCap($peer)
            && strlen((string)($peer['to_client'] ?? '')) < self::bufferCap($peer);
    }

    public static function canDrainWorkspaceBackend(array $peer, string $backendKey): bool {
        return isset($peer['workspace_backends'][$backendKey])
            && strlen((string)($peer['to_client'] ?? '')) < self::bufferCap($peer);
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
            'thread_owners' => [], 'ambiguous_threads' => [], 'workspace_backends' => [], 'initialize_params' => null, 'route_discovery' => [], 'lookup_requests' => [],
        ];
        @unlink($config['path']);
    }

    /** @return array<string,array<string,mixed>> currently running, enabled workspace socket destinations */
    private static function eligibleWorkspaceDestinations(): array {
        $out = [];
        foreach (CodexRemoteService::sharedRunningWorkspaces() as $workspace) {
            $id = (string)($workspace['id'] ?? '');
            $cwd = (string)($workspace['path'] ?? '');
            if ($id === '' || $cwd === '') continue;
            $status = CodexRemoteProcess::workspaceStatus($id);
            $socket = CodexRemoteProcess::workspaceSocket($id);
            if (empty($status['available']) || is_link($socket) || !self::isWorkspaceUnixSocket($socket)) continue;
            if (strlen('unix://' . $socket) > CodexRemoteProcess::MAX_UNIX_SOCKET_ENDPOINT_BYTES) continue;
            $out[$id] = ['id' => $id, 'cwd' => CodexRemoteService::canonicalWorkspaceCwd($cwd), 'socket_path' => $socket];
        }
        return $out;
    }

    private static function workspaceRouteAvailable(string $workspaceId): bool {
        return isset(self::eligibleWorkspaceDestinations()[$workspaceId]);
    }

    /** Keep one app-server connection per currently eligible shared workspace. */
    private static function syncWorkspaceBackends(string $id, array &$peers): void {
        if (!isset($peers[$id]) || !is_array($peers[$id]['initialize_params'])) return;
        $eligible = self::eligibleWorkspaceDestinations();
        foreach (array_keys((array)$peers[$id]['workspace_backends']) as $workspaceId) {
            if (isset($eligible[$workspaceId])) continue;
            foreach ((array)$peers[$id]['thread_owners'] as $owner) {
                if ($owner === $workspaceId) {
                    self::log((string)$peers[$id]['marker'], '', '', 'share_revoked');
                    self::closePeer($id, $peers, []);
                    return;
                }
            }
            $backend = $peers[$id]['workspace_backends'][$workspaceId];
            if (is_resource($backend['socket'] ?? null)) @fclose($backend['socket']);
            unset($peers[$id]['workspace_backends'][$workspaceId]);
        }
        foreach ($eligible as $workspaceId => $destination) {
            if (isset($peers[$id]['workspace_backends'][$workspaceId])) continue;
            $socket = @stream_socket_client('unix://' . $destination['socket_path'], $errno, $error, 1.0,
                STREAM_CLIENT_CONNECT | STREAM_CLIENT_ASYNC_CONNECT);
            if (!is_resource($socket)) continue;
            stream_set_blocking($socket, false);
            $peers[$id]['workspace_backends'][$workspaceId] = [
                'socket' => $socket, 'socket_path' => $destination['socket_path'], 'cwd' => $destination['cwd'],
                'connecting' => true, 'ready' => false, 'in' => '', 'to_backend' => '',
                'handshake_id' => null, 'handshake_stage' => 'connecting',
            ];
        }
    }

    private static function startWorkspaceHandshake(string $id, string $workspaceId, array &$peers): void {
        if (!isset($peers[$id]['workspace_backends'][$workspaceId]) || !is_array($peers[$id]['initialize_params'])) return;
        $backendId = self::newBackendId($peers[$id]);
        $peers[$id]['workspace_backends'][$workspaceId]['handshake_id'] = $backendId;
        $peers[$id]['workspace_backends'][$workspaceId]['handshake_stage'] = 'initialize';
        $request = ['jsonrpc' => '2.0', 'id' => $backendId, 'method' => 'initialize', 'params' => $peers[$id]['initialize_params']];
        self::queueBackend($peers[$id], $workspaceId, json_encode($request, JSON_UNESCAPED_SLASHES) . "\n");
    }

    private static function queueBackend(array &$peer, string $backendKey, string $bytes): bool {
        if ($backendKey === 'history') return self::queue($peer, 'to_backend', $bytes);
        if (!isset($peer['workspace_backends'][$backendKey])) return false;
        if (strlen((string)$peer['workspace_backends'][$backendKey]['to_backend']) + strlen($bytes) > self::bufferCap($peer)) {
            $peer['queue_overflow'] = true;
            return false;
        }
        $peer['workspace_backends'][$backendKey]['to_backend'] .= $bytes;
        return true;
    }

    private static function writeWorkspaceBackend(string $id, string $workspaceId, array &$peers): void {
        if (!isset($peers[$id]['workspace_backends'][$workspaceId])) return;
        $backend =& $peers[$id]['workspace_backends'][$workspaceId];
        if ($backend['to_backend'] === '') return;
        $n = @fwrite($backend['socket'], $backend['to_backend']);
        if ($n === false) {
            foreach ((array)$peers[$id]['thread_owners'] as $owner) {
                if ($owner === $workspaceId) { self::closePeer($id, $peers, []); return; }
            }
            @fclose($backend['socket']);
            unset($peers[$id]['workspace_backends'][$workspaceId]);
            return;
        }
        if ($n > 0) $backend['to_backend'] = substr($backend['to_backend'], $n);
    }

    private static function readWorkspaceBackend(string $id, string $workspaceId, array &$peers): void {
        if (!isset($peers[$id]['workspace_backends'][$workspaceId])) return;
        $backend =& $peers[$id]['workspace_backends'][$workspaceId];
        $remaining = self::INPUT_SAFETY_CEILING_BYTES - strlen((string)$backend['in']);
        if ($remaining <= 0) {
            self::log((string)$peers[$id]['marker'], '', '', 'input_buffer_cap');
            self::closePeer($id, $peers, []);
            return;
        }
        $chunk = @fread($backend['socket'], min(8192, $remaining));
        if ($chunk === false || ($chunk === '' && feof($backend['socket']))) {
            foreach ((array)$peers[$id]['thread_owners'] as $owner) {
                if ($owner === $workspaceId) { self::closePeer($id, $peers, []); return; }
            }
            @fclose($backend['socket']);
            unset($peers[$id]['workspace_backends'][$workspaceId]);
            return;
        }
        if ($chunk === '') return;
        $backend['in'] .= $chunk;
        if (self::incompleteInputAtLimit($backend['in'], self::messageCap($peers[$id]))) {
            self::log((string)$peers[$id]['marker'], '', '', 'message_too_large');
            self::closePeer($id, $peers, []);
            return;
        }
        self::drainPeerBuffer($id, 'backend', $peers, $workspaceId);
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

    private static function drainPeerBuffer(string $id, string $side, array &$peers, string $backendKey = 'history'): void {
        if (!isset($peers[$id])) return;
        $key = $side . '_in';
        if ($side === 'backend' && $backendKey !== 'history') {
            if (!isset($peers[$id]['workspace_backends'][$backendKey])) return;
            $key = 'in';
        }
        $limit = self::messageCap($peers[$id]);
        while (($newline = strpos($side === 'backend' && $backendKey !== 'history'
                ? $peers[$id]['workspace_backends'][$backendKey][$key] : $peers[$id][$key], "\n")) !== false) {
            $buffer = $side === 'backend' && $backendKey !== 'history' ? $peers[$id]['workspace_backends'][$backendKey][$key] : $peers[$id][$key];
            $line = substr($buffer, 0, $newline);
            $remaining = substr($buffer, $newline + 1);
            if ($side === 'backend' && $backendKey !== 'history') $peers[$id]['workspace_backends'][$backendKey][$key] = $remaining;
            else $peers[$id][$key] = $remaining;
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
            else self::backendMessage($id, $message, $peers, $backendKey);
            if (!isset($peers[$id])) return;
            if (!empty($peers[$id]['queue_overflow'])) {
                self::log((string)$peers[$id]['marker'], (string)($message['method'] ?? ''), self::safeId($message['id'] ?? null), 'queue_cap');
                self::closePeer($id, $peers, []);
                return;
            }
            if ($side === 'backend' && $backendKey !== 'history') {
                if (!self::canDrainWorkspaceBackend($peers[$id], $backendKey)) return;
            } elseif (!self::canDrainPeer($peers[$id], $side)) return;
        }
        $leftover = $side === 'backend' && $backendKey !== 'history'
            ? (string)($peers[$id]['workspace_backends'][$backendKey][$key] ?? '') : (string)($peers[$id][$key] ?? '');
        if (isset($peers[$id]) && self::incompleteInputAtLimit($leftover, $limit)) {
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
            self::syncWorkspaceBackends($id, $peers);
            return;
        }
        if ($direction === 'response') {
            $approval = self::consumeApprovalResponse($p['server_requests'], $message['id']);
            if ($approval === null) {
                self::log($id, 'approval', self::safeId($message['id']), 'stale_approval');
                return;
            }
            if (!self::approvalResponseMayForward($approval, 'phone')
                || ($approval['backend_key'] !== 'history' && (empty($p['workspace_backends'][$approval['backend_key']]['ready'])
                    || !self::workspaceRouteAvailable((string)$approval['backend_key'])))
                || !self::approvalResponseAllowed($approval['thread_id'], $p['thread_cwds'], CodexRemoteService::conversationMode(), [CodexRemoteService::class, 'conversationCwdAllowed'])) {
                self::log($id, 'approval', self::safeId($message['id']), 'phone_approval_denied', (string)$approval['thread_id']);
                return;
            }
            $message['id'] = $approval['backend_id'];
            self::queueBackend($p, (string)$approval['backend_key'], json_encode($message, JSON_UNESCAPED_SLASHES) . "\n");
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
            $p['initialize_params'] = is_array($message['params'] ?? null) ? $message['params'] : [];
            self::syncWorkspaceBackends($id, $peers);
        } elseif ($method === 'initialize') {
            self::queue($p, 'to_client', self::errorMessage($message['id'], -32600, 'The connection is already initialized.'));
            return;
        }
        if ($p['initialized']) {
            self::syncWorkspaceBackends($id, $peers);
            if (!isset($peers[$id])) return;
            $p =& $peers[$id];
        }
        $clientRequestId = $message['id'];
        $message = self::pinEffectivePolicy($message, $method);
        if ($message === null) {
            self::queue($p, 'to_client', self::errorMessage($clientRequestId, -32602, 'The requested policy or thread source is not allowed.'));
            self::log($id, $method, self::safeId($clientRequestId), 'deny_policy');
            return;
        }
        if (self::hasUnsafeLocalMediaRequest($message)) {
            self::queue($p, 'to_client', self::errorMessage($message['id'], -32602, 'Local image and audio files are not available from the phone.'));
            self::log($id, $method, self::safeId($message['id']), 'deny_local_media');
            return;
        }
        if ($method === 'thread/start') {
            $cwd = (string)($message['params']['cwd'] ?? '');
            $workspaceId = self::sharedWorkspaceForCwd($cwd);
            if ($workspaceId === null || !isset($p['workspace_backends'][$workspaceId]) || empty($p['workspace_backends'][$workspaceId]['ready'])) {
                self::queue($p, 'to_client', self::errorMessage($message['id'], -32602, 'The requested shared workspace is not available.'));
                self::log($id, $method, self::safeId($message['id']), 'deny_cwd');
                return;
            }
            $message['params']['cwd'] = (string)$p['workspace_backends'][$workspaceId]['cwd'];
            self::forwardClientRequest($p, $message, $method, null, $workspaceId);
            return;
        }
        if (in_array($method, ['thread/list', 'thread/search'], true)) {
            $mode = CodexRemoteService::conversationMode();
            $cwds = CodexRemoteService::conversationDiscoveryCwds($mode);
            if ($mode !== 'all' && $cwds === []) {
                self::queue($p, 'to_client', json_encode(['jsonrpc' => '2.0', 'id' => $message['id'], 'result' => ['data' => [], 'nextCursor' => null, 'backwardsCursor' => null]], JSON_UNESCAPED_SLASHES) . "\n");
                return;
            }
            $message = self::constrainDiscovery($message, $mode, $cwds);
        }
        if ($method === 'thread/loaded/list') {
            self::beginLoadedDiscovery($id, $message, $peers);
            return;
        }
        $threadId = self::threadId($message);
        if (in_array($method, self::THREAD_REQUESTS, true)) {
            if ($threadId === null) {
                self::queue($p, 'to_client', self::errorMessage($message['id'], -32602, 'A conversation ID is required.'));
                self::log($id, $method, self::safeId($message['id']), 'deny_thread');
                return;
            }
            if (!empty($p['ambiguous_threads'][$threadId])) {
                self::queue($p, 'to_client', self::errorMessage($message['id'], -32001, 'This conversation has more than one live owner.'));
                self::log($id, $method, self::safeId($message['id']), 'duplicate_owner', $threadId);
                return;
            }
            $owner = $p['thread_owners'][$threadId] ?? null;
            if (!self::needsWorkspaceOwnerLookup($owner)) {
                if (($owner !== 'history' && (empty($p['workspace_backends'][$owner]['ready']) || !self::workspaceRouteAvailable((string)$owner)))
                    || !self::threadRequestAllowed($message, $p['thread_cwds'], CodexRemoteService::conversationMode(), [CodexRemoteService::class, 'conversationCwdAllowed'])) {
                    self::queue($p, 'to_client', self::errorMessage($message['id'], -32001, 'This conversation is not available.'));
                    self::log($id, $method, self::safeId($message['id']), 'deny_thread', $threadId);
                    return;
                }
                self::forwardClientRequest($p, $message, $method, $threadId, (string)$owner);
                return;
            }
            self::beginOwnerLookup($id, $message, $threadId, $peers);
            return;
        }
        self::forwardClientRequest($p, $message, $method, $threadId, 'history');
    }

    public static function safeThreadStart(array $message, string $mode): bool {
        $params = is_array($message['params'] ?? null) ? $message['params'] : [];
        $cwd = $params['cwd'] ?? null;
        if (!is_string($cwd) || $cwd === '' || str_contains($cwd, "\0")) return false;
        if ($mode === 'all') return CodexRemoteService::isManagedWorkspaceCwd($cwd);
        return CodexRemoteService::conversationCwdAllowed($cwd, $mode);
    }

    private static function sharedWorkspaceForCwd(string $cwd): ?string {
        return self::selectSharedWorkspace(CodexRemoteService::canonicalWorkspaceCwd($cwd), array_values(self::eligibleWorkspaceDestinations()),
            static fn(string $path): bool => CodexRemoteService::conversationCwdAllowed($path, CodexRemoteService::conversationMode()));
    }

    /** Pick one exact shared-workspace path and apply the active conversation filter. */
    public static function selectSharedWorkspace(string $cwd, array $workspaces, callable $cwdAllowed): ?string {
        $owner = self::workspaceForCwd($cwd, $workspaces);
        return $owner !== null && $cwdAllowed($cwd) ? $owner : null;
    }

    private static function beginOwnerLookup(string $id, array $message, string $threadId, array &$peers): void {
        if (!isset($peers[$id])) return;
        self::syncWorkspaceBackends($id, $peers);
        if (!isset($peers[$id])) return;
        $eligible = self::eligibleWorkspaceDestinations();
        $targets = [];
        foreach ((array)$peers[$id]['workspace_backends'] as $workspaceId => $backend) {
            if (!empty($backend['ready']) && self::workspaceRouteAvailable((string)$workspaceId)) $targets[] = (string)$workspaceId;
        }
        if (count($targets) !== count($eligible)) {
            if ($eligible === []) self::startHistoryThreadRead($id, $message, $threadId, $peers);
            else {
                self::queue($peers[$id], 'to_client', self::errorMessage($message['id'], -32001, 'Live workspace routing is not ready.'));
                self::log($id, (string)$message['method'], self::safeId($message['id']), 'workspace_not_ready', $threadId);
            }
            return;
        }
        if ($targets === []) { self::startHistoryThreadRead($id, $message, $threadId, $peers); return; }
        $lookupId = self::newBackendId($peers[$id]);
        $peers[$id]['route_discovery'][$lookupId] = ['kind' => 'owner', 'message' => $message, 'client_id' => $message['id'],
            'thread_id' => $threadId, 'remaining' => count($targets), 'claims' => []];
        foreach ($targets as $workspaceId) {
            $requestId = self::newBackendId($peers[$id]);
            $peers[$id]['lookup_requests'][self::idKey($requestId)] = ['kind' => 'owner_scan', 'lookup_id' => $lookupId, 'backend_key' => $workspaceId];
            self::queueBackend($peers[$id], $workspaceId, json_encode(['jsonrpc' => '2.0', 'id' => $requestId,
                'method' => 'thread/loaded/list', 'params' => []], JSON_UNESCAPED_SLASHES) . "\n");
        }
    }

    private static function startHistoryThreadRead(string $id, array $message, string $threadId, array &$peers): void {
        if (!isset($peers[$id])) return;
        $internalId = self::newBackendId($peers[$id]);
        $peers[$id]['internal'][self::idKey($internalId)] = ['message' => $message, 'client_id' => $message['id'],
            'thread_id' => $threadId, 'backend_key' => 'history'];
        self::queueBackend($peers[$id], 'history', json_encode(['jsonrpc' => '2.0', 'id' => $internalId,
            'method' => 'thread/read', 'params' => ['threadId' => $threadId, 'includeTurns' => false]], JSON_UNESCAPED_SLASHES) . "\n");
    }

    private static function resolveOwnerLookup(string $id, string $lookupId, array &$peers): void {
        if (!isset($peers[$id]['route_discovery'][$lookupId])) return;
        $lookup = $peers[$id]['route_discovery'][$lookupId];
        unset($peers[$id]['route_discovery'][$lookupId]);
        $owner = self::uniqueThreadOwner((array)$lookup['claims']);
        if (count(array_unique((array)$lookup['claims'])) > 1) {
            $threadId = (string)$lookup['thread_id'];
            $peers[$id]['ambiguous_threads'][$threadId] = true;
            unset($peers[$id]['thread_owners'][$threadId], $peers[$id]['thread_cwds'][$threadId]);
            self::queue($peers[$id], 'to_client', self::errorMessage($lookup['client_id'], -32001, 'This conversation has more than one live owner.'));
            self::log((string)$peers[$id]['marker'], (string)$lookup['message']['method'], self::safeId($lookup['client_id']), 'duplicate_owner', $threadId);
            return;
        }
        if ($owner === null) { self::startHistoryThreadRead($id, $lookup['message'], (string)$lookup['thread_id'], $peers); return; }
        if (empty($peers[$id]['workspace_backends'][$owner]['ready']) || !self::workspaceRouteAvailable($owner)) {
            self::queue($peers[$id], 'to_client', self::errorMessage($lookup['client_id'], -32001, 'This conversation is not available.'));
            return;
        }
        $requestId = self::newBackendId($peers[$id]);
        $peers[$id]['lookup_requests'][self::idKey($requestId)] = ['kind' => 'validate_owner', 'backend_key' => $owner,
            'message' => $lookup['message'], 'client_id' => $lookup['client_id'], 'thread_id' => $lookup['thread_id']];
        self::queueBackend($peers[$id], $owner, json_encode(['jsonrpc' => '2.0', 'id' => $requestId,
            'method' => 'thread/read', 'params' => ['threadId' => $lookup['thread_id'], 'includeTurns' => false]], JSON_UNESCAPED_SLASHES) . "\n");
    }

    private static function beginLoadedDiscovery(string $id, array $message, array &$peers): void {
        if (!isset($peers[$id])) return;
        self::syncWorkspaceBackends($id, $peers);
        if (!isset($peers[$id])) return;
        $eligible = self::eligibleWorkspaceDestinations();
        $targets = [];
        foreach ((array)$peers[$id]['workspace_backends'] as $workspaceId => $backend) {
            if (!empty($backend['ready']) && self::workspaceRouteAvailable((string)$workspaceId)) $targets[] = (string)$workspaceId;
        }
        if (count($targets) !== count($eligible)) {
            if ($eligible === []) {
                self::queue($peers[$id], 'to_client', json_encode(['jsonrpc' => '2.0', 'id' => $message['id'],
                    'result' => ['data' => [], 'nextCursor' => null, 'backwardsCursor' => null]], JSON_UNESCAPED_SLASHES) . "\n");
            } else {
                self::queue($peers[$id], 'to_client', self::errorMessage($message['id'], -32001, 'Live workspace discovery is not ready.'));
            }
            return;
        }
        if ($targets === []) {
            self::queue($peers[$id], 'to_client', json_encode(['jsonrpc' => '2.0', 'id' => $message['id'],
                'result' => ['data' => [], 'nextCursor' => null, 'backwardsCursor' => null]], JSON_UNESCAPED_SLASHES) . "\n");
            return;
        }
        $lookupId = self::newBackendId($peers[$id]);
        $peers[$id]['route_discovery'][$lookupId] = ['kind' => 'loaded', 'client_id' => $message['id'], 'remaining' => count($targets), 'ids' => []];
        foreach ($targets as $workspaceId) {
            $requestId = self::newBackendId($peers[$id]);
            $peers[$id]['lookup_requests'][self::idKey($requestId)] = ['kind' => 'loaded_scan', 'lookup_id' => $lookupId, 'backend_key' => $workspaceId];
            self::queueBackend($peers[$id], $workspaceId, json_encode(['jsonrpc' => '2.0', 'id' => $requestId,
                'method' => 'thread/loaded/list', 'params' => []], JSON_UNESCAPED_SLASHES) . "\n");
        }
    }

    private static function finishLoadedDiscovery(string $id, string $lookupId, array &$peers): void {
        if (!isset($peers[$id]['route_discovery'][$lookupId])) return;
        $lookup = $peers[$id]['route_discovery'][$lookupId];
        if ((int)$lookup['remaining'] > 0) return;
        unset($peers[$id]['route_discovery'][$lookupId]);
        $ids = array_keys((array)$lookup['ids']);
        self::queue($peers[$id], 'to_client', json_encode(['jsonrpc' => '2.0', 'id' => $lookup['client_id'],
            'result' => ['data' => $ids, 'nextCursor' => null, 'backwardsCursor' => null]], JSON_UNESCAPED_SLASHES) . "\n");
    }

    private static function forwardClientRequest(array &$peer, array $message, string $method, ?string $threadId, string $backendKey = 'history'): void {
        $clientId = $message['id'];
        $backendId = self::newBackendId($peer);
        $message['id'] = $backendId;
        $peer['pending'][self::idKey($backendId)] = ['client_id' => $clientId, 'method' => $method, 'thread_id' => $threadId, 'backend_key' => $backendKey,
            'requested_cwd' => (string)($message['params']['cwd'] ?? '')];
        self::queueBackend($peer, $backendKey, json_encode($message, JSON_UNESCAPED_SLASHES) . "\n");
        self::log((string)$peer['marker'], $method, self::safeId($clientId), 'forward', $threadId ?? '');
    }

    private static function backendMessage(string $id, array $message, array &$peers, string $backendKey = 'history'): void {
        if (!isset($peers[$id])) return;
        $p =& $peers[$id];
        $direction = self::direction($message);
        if ($direction === null) { self::closePeer($id, $peers, []); return; }
        if ($direction === 'response') {
            $idKey = self::idKey($message['id']);
            if ($backendKey !== 'history' && isset($p['workspace_backends'][$backendKey])
                && ($p['workspace_backends'][$backendKey]['handshake_id'] ?? null) !== null
                && (string)$message['id'] === (string)$p['workspace_backends'][$backendKey]['handshake_id']) {
                if (array_key_exists('error', $message) || self::direction($message) !== 'response') {
                    self::dropWorkspaceBackend($id, $backendKey, $peers, 'workspace_handshake');
                    return;
                }
                $p['workspace_backends'][$backendKey]['handshake_id'] = null;
                $p['workspace_backends'][$backendKey]['handshake_stage'] = 'ready';
                self::queueBackend($p, $backendKey, json_encode(['jsonrpc' => '2.0', 'method' => 'initialized'], JSON_UNESCAPED_SLASHES) . "\n");
                $p['workspace_backends'][$backendKey]['ready'] = true;
                return;
            }
            if (isset($p['lookup_requests'][$idKey])) {
                $lookupRequest = $p['lookup_requests'][$idKey];
                unset($p['lookup_requests'][$idKey]);
                if ((string)$lookupRequest['backend_key'] !== $backendKey) { self::closePeer($id, $peers, []); return; }
                self::handleLookupResponse($id, $lookupRequest, $message, $peers);
                return;
            }
            if ($backendKey === 'history' && isset($p['internal'][$idKey])) {
                $lookup = $p['internal'][$idKey];
                unset($p['internal'][$idKey]);
                if (array_key_exists('error', $message)) {
                    $message['id'] = $lookup['client_id'];
                    self::queue($p, 'to_client', json_encode($message, JSON_UNESCAPED_SLASHES) . "\n");
                    return;
                }
                $thread = $message['result']['thread'] ?? null;
                $cwd = self::responseThreadCwd($message);
                $threadId = (string)$lookup['thread_id'];
                $mode = CodexRemoteService::conversationMode();
                if (!is_array($thread) || (string)($thread['id'] ?? '') !== $threadId || $cwd === null
                    || !CodexRemoteService::conversationCwdAllowed($cwd, $mode)
                    || !self::threadCwdMatches($lookup['message'], $cwd)) {
                    self::queue($p, 'to_client', self::errorMessage($lookup['client_id'], -32001, 'This conversation is not available.'));
                    self::log($id, 'thread/read', self::safeId($lookup['client_id']), 'deny_thread', $threadId);
                    return;
                }
                $p['thread_cwds'][$threadId] = $cwd;
                $p['thread_owners'][$threadId] = 'history';
                if ((string)$lookup['message']['method'] === 'thread/read') {
                    $message['id'] = $lookup['client_id'];
                    self::queue($p, 'to_client', json_encode($message, JSON_UNESCAPED_SLASHES) . "\n");
                    return;
                }
                self::forwardClientRequest($p, $lookup['message'], (string)$lookup['message']['method'], $threadId, 'history');
                return;
            }
            if (!isset($p['pending'][$idKey])) { self::closePeer($id, $peers, []); return; }
            $pending = $p['pending'][$idKey];
            unset($p['pending'][$idKey]);
            if ((string)($pending['backend_key'] ?? 'history') !== $backendKey) { self::closePeer($id, $peers, []); return; }
            $method = (string)$pending['method'];
            $threadId = $pending['thread_id'] === null ? null : (string)$pending['thread_id'];
            if ($method === 'initialize') $p['awaiting_initialized'] = true;
            if (array_key_exists('error', $message)) {
                $message['id'] = $pending['client_id'];
                self::queue($p, 'to_client', json_encode($message, JSON_UNESCAPED_SLASHES) . "\n");
                return;
            }
            if ($method === 'thread/start') {
                $thread = $message['result']['thread'] ?? null;
                $cwd = is_array($thread) ? (string)($thread['cwd'] ?? '') : '';
                if ($backendKey === 'history' || !is_array($thread) || !is_string($thread['id'] ?? null)
                    || $cwd === '' || $cwd !== (string)($pending['requested_cwd'] ?? '')
                    || !CodexRemoteService::conversationCwdAllowed($cwd, CodexRemoteService::conversationMode())
                    || !self::workspaceRouteAvailable($backendKey)) {
                    self::queue($p, 'to_client', self::errorMessage($pending['client_id'], -32001, 'This conversation is not available.'));
                    self::log($id, $method, self::safeId($pending['client_id']), 'deny_thread');
                    return;
                }
                $threadId = (string)$thread['id'];
                $p['thread_cwds'][$threadId] = $cwd;
                $p['thread_owners'][$threadId] = $backendKey;
            }
            if ($threadId !== null && !self::approvalResponseAllowed($threadId, $p['thread_cwds'], CodexRemoteService::conversationMode(), [CodexRemoteService::class, 'conversationCwdAllowed'])) {
                self::queue($p, 'to_client', self::errorMessage($pending['client_id'], -32001, 'This conversation is not available.'));
                self::log($id, $method, self::safeId($pending['client_id']), 'deny_thread', $threadId);
                return;
            }
            if ($method === 'thread/read') {
                $cwd = self::responseThreadCwd($message);
                $thread = $message['result']['thread'] ?? null;
                if ($threadId === null || $cwd === null || !is_array($thread) || (string)($thread['id'] ?? '') !== $threadId
                    || !CodexRemoteService::conversationCwdAllowed($cwd, CodexRemoteService::conversationMode())
                    || ($p['thread_cwds'][$threadId] ?? null) !== $cwd
                    || ($p['thread_owners'][$threadId] ?? null) !== $backendKey) {
                    self::queue($p, 'to_client', self::errorMessage($pending['client_id'], -32001, 'This conversation is not available.'));
                    return;
                }
            }
            if (in_array($method, ['thread/list', 'thread/search'], true)) {
                $message['method'] = $method;
                $message = self::filterDiscovery($message, CodexRemoteService::conversationMode(), [CodexRemoteService::class, 'conversationCwdAllowed'], $p['thread_cwds']);
                unset($message['method']);
                $rows = (array)($message['result']['data'] ?? []);
                $seen = [];
                $kept = [];
                foreach ($rows as $row) {
                    $thread = $method === 'thread/search' ? ($row['thread'] ?? null) : $row;
                    $threadIdInRow = is_array($thread) ? (string)($thread['id'] ?? '') : '';
                    if ($threadIdInRow === '' || isset($seen[$threadIdInRow])) continue;
                    $seen[$threadIdInRow] = true;
                    if (!isset($p['thread_owners'][$threadIdInRow])) $p['thread_owners'][$threadIdInRow] = 'history';
                    $kept[] = $row;
                }
                $message['result']['data'] = $kept;
            }
            $message['id'] = $pending['client_id'];
            self::queue($p, 'to_client', json_encode($message, JSON_UNESCAPED_SLASHES) . "\n");
            return;
        }
        if ($direction === 'notification') {
            $method = (string)$message['method'];
            if (!self::allowed($method, 'server_notification')) { self::log($id, $method, '', 'drop_notification'); return; }
            $threadId = self::threadId($message);
            $mode = CodexRemoteService::conversationMode();
            if ($method === 'serverRequest/resolved') {
                $params = is_array($message['params'] ?? null) ? $message['params'] : [];
                if (array_key_exists('requestId', $params)) self::invalidateResolvedApproval($p['server_requests'], $backendKey, $params['requestId']);
            }
            if ($threadId !== null && $method === 'thread/started') {
                $cwd = self::eventThreadCwd($message);
                if ($cwd === null || !CodexRemoteService::conversationCwdAllowed($cwd, $mode)
                    || ($backendKey !== 'history' && !self::workspaceRouteAvailable($backendKey))) {
                    self::log($id, $method, '', 'drop_unknown_thread', $threadId);
                    return;
                }
                $existingOwner = $p['thread_owners'][$threadId] ?? null;
                if ($existingOwner !== null && $existingOwner !== 'history' && $existingOwner !== $backendKey) {
                    $p['ambiguous_threads'][$threadId] = true;
                    unset($p['thread_owners'][$threadId], $p['thread_cwds'][$threadId]);
                    self::log($id, $method, '', 'duplicate_owner', $threadId);
                    return;
                }
                $p['thread_cwds'][$threadId] = $cwd;
                $p['thread_owners'][$threadId] = $backendKey;
            }
            if ($threadId !== null && (($p['thread_owners'][$threadId] ?? null) !== $backendKey
                || !self::approvalResponseAllowed($threadId, $p['thread_cwds'], $mode, [CodexRemoteService::class, 'conversationCwdAllowed'])
                || ($backendKey !== 'history' && !self::workspaceRouteAvailable($backendKey)))) {
                self::log($id, $method, '', 'drop_unknown_thread', $threadId);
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
            self::queueBackendResponse($id, $backendKey, self::errorMessage($message['id'], -32601, 'Method not found.'), $peers);
            self::log($id, $method, self::safeId($message['id']), 'deny_server_method');
            return;
        }
        $threadId = self::threadId($message);
        if (($p['thread_owners'][$threadId ?? ''] ?? null) !== $backendKey
            || !self::approvalResponseAllowed($threadId, $p['thread_cwds'], CodexRemoteService::conversationMode(), [CodexRemoteService::class, 'conversationCwdAllowed'])
            || ($backendKey !== 'history' && !self::workspaceRouteAvailable($backendKey))) {
            self::queueBackendResponse($id, $backendKey, self::errorMessage($message['id'], -32001, 'This conversation is not available.'), $peers);
            return;
        }
        $backendId = $message['id'];
        $clientId = self::newBackendId($p);
        $message['id'] = $clientId;
        $p['server_requests'][self::idKey($clientId)] = ['backend_id' => $backendId, 'backend_key' => $backendKey,
            'thread_id' => $threadId, 'decision_owner' => 'terminal'];
        self::queue($p, 'to_client', json_encode($message, JSON_UNESCAPED_SLASHES) . "\n");
        self::log($id, $method, self::safeId($backendId), 'approval_forward', $threadId ?? '');
    }

    private static function handleLookupResponse(string $id, array $lookupRequest, array $message, array &$peers): void {
        if (!isset($peers[$id])) return;
        $p =& $peers[$id];
        $lookupId = (string)($lookupRequest['lookup_id'] ?? '');
        $kind = (string)($lookupRequest['kind'] ?? '');
        if ($kind === 'owner_scan') {
            if (isset($p['route_discovery'][$lookupId]) && !array_key_exists('error', $message)
                && in_array((string)$p['route_discovery'][$lookupId]['thread_id'], self::loadedThreadIds($message), true)) {
                $p['route_discovery'][$lookupId]['claims'][] = (string)$lookupRequest['backend_key'];
            }
            if (isset($p['route_discovery'][$lookupId])) {
                $p['route_discovery'][$lookupId]['remaining']--;
                if ($p['route_discovery'][$lookupId]['remaining'] <= 0) self::resolveOwnerLookup($id, $lookupId, $peers);
            }
            return;
        }
        if ($kind === 'loaded_scan') {
            if (!isset($p['route_discovery'][$lookupId])) return;
            $threadIds = array_key_exists('error', $message) ? [] : self::loadedThreadIds($message);
            $p['route_discovery'][$lookupId]['remaining'] += count($threadIds) - 1;
            foreach ($threadIds as $threadId) {
                $requestId = self::newBackendId($p);
                $p['lookup_requests'][self::idKey($requestId)] = ['kind' => 'loaded_item', 'lookup_id' => $lookupId,
                    'backend_key' => (string)$lookupRequest['backend_key'], 'thread_id' => $threadId];
                self::queueBackend($p, (string)$lookupRequest['backend_key'], json_encode(['jsonrpc' => '2.0', 'id' => $requestId,
                    'method' => 'thread/read', 'params' => ['threadId' => $threadId, 'includeTurns' => false]], JSON_UNESCAPED_SLASHES) . "\n");
            }
            self::finishLoadedDiscovery($id, $lookupId, $peers);
            return;
        }
        if ($kind === 'loaded_item') {
            if (isset($p['route_discovery'][$lookupId])) {
                $threadId = (string)$lookupRequest['thread_id'];
                $thread = $message['result']['thread'] ?? null;
                $cwd = self::responseThreadCwd($message);
                $owner = (string)$lookupRequest['backend_key'];
                if (!array_key_exists('error', $message) && is_array($thread) && (string)($thread['id'] ?? '') === $threadId
                    && $cwd !== null && CodexRemoteService::conversationCwdAllowed($cwd, CodexRemoteService::conversationMode())
                    && self::workspaceRouteAvailable($owner)) {
                    $existingOwner = $p['thread_owners'][$threadId] ?? null;
                    if (($existingOwner !== null && $existingOwner !== 'history' && $existingOwner !== $owner) || !empty($p['ambiguous_threads'][$threadId])) {
                        $p['ambiguous_threads'][$threadId] = true;
                        unset($p['thread_owners'][$threadId], $p['thread_cwds'][$threadId]);
                        unset($p['route_discovery'][$lookupId]['ids'][$threadId]);
                        self::log($id, 'thread/loaded/list', '', 'duplicate_owner', $threadId);
                    } else {
                        $p['thread_cwds'][$threadId] = $cwd;
                        $p['thread_owners'][$threadId] = $owner;
                        $p['route_discovery'][$lookupId]['ids'][$threadId] = true;
                    }
                }
                $p['route_discovery'][$lookupId]['remaining']--;
                self::finishLoadedDiscovery($id, $lookupId, $peers);
            }
            return;
        }
        if ($kind === 'validate_owner') {
            $threadId = (string)$lookupRequest['thread_id'];
            $owner = (string)$lookupRequest['backend_key'];
            $thread = $message['result']['thread'] ?? null;
            $cwd = self::responseThreadCwd($message);
            $mode = CodexRemoteService::conversationMode();
            if (array_key_exists('error', $message) || !is_array($thread) || (string)($thread['id'] ?? '') !== $threadId
                || $cwd === null || !CodexRemoteService::conversationCwdAllowed($cwd, $mode) || !self::workspaceRouteAvailable($owner)) {
                self::queue($p, 'to_client', self::errorMessage($lookupRequest['client_id'], -32001, 'This conversation is not available.'));
                return;
            }
            $request = $lookupRequest['message'];
            if (!self::threadCwdMatches($request, $cwd)) {
                self::queue($p, 'to_client', self::errorMessage($lookupRequest['client_id'], -32001, 'This conversation is not available.'));
                return;
            }
            $p['thread_cwds'][$threadId] = $cwd;
            $p['thread_owners'][$threadId] = $owner;
            if ((string)$request['method'] === 'thread/read') {
                $message['id'] = $lookupRequest['client_id'];
                self::queue($p, 'to_client', json_encode($message, JSON_UNESCAPED_SLASHES) . "\n");
                return;
            }
            self::forwardClientRequest($p, $request, (string)$request['method'], $threadId, $owner);
        }
    }

    private static function dropWorkspaceBackend(string $id, string $workspaceId, array &$peers, string $reason): void {
        if (!isset($peers[$id]['workspace_backends'][$workspaceId])) return;
        self::log((string)$peers[$id]['marker'], '', '', $reason);
        foreach ((array)$peers[$id]['thread_owners'] as $owner) {
            if ($owner === $workspaceId) { self::closePeer($id, $peers, []); return; }
        }
        $socket = $peers[$id]['workspace_backends'][$workspaceId]['socket'] ?? null;
        if (is_resource($socket)) @fclose($socket);
        unset($peers[$id]['workspace_backends'][$workspaceId]);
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
    private static function queueBackendResponse(string $id, string $backendKey, string $bytes, array &$peers): bool {
        if (!isset($peers[$id])) return false;
        if (!self::queueBackend($peers[$id], $backendKey, $bytes)) {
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
        foreach ((array)($peers[$id]['workspace_backends'] ?? []) as $backend) {
            if (is_resource($backend['socket'] ?? null)) @fclose($backend['socket']);
        }
        @unlink((string)$peers[$id]['socket_path']);
        unset($peers[$id]);
    }

    private static function log(string $connection, string $method, string $requestIdHash, string $outcome, string $threadId = ''): void {
        fwrite(STDERR, 'codex-remote-router connection=' . preg_replace('/[^A-F0-9-]/', '', $connection) . ' method=' . preg_replace('/[^A-Za-z0-9\/-]/', '', $method)
            . ' id_hash=' . preg_replace('/[^a-f0-9]/', '', $requestIdHash) . ' thread=' . preg_replace('/[^A-Za-z0-9:_-]/', '', substr($threadId, 0, 128))
            . ' outcome=' . preg_replace('/[^a-z_]/', '', $outcome) . "\n");
    }
}
