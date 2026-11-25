<?php
/**
 * <module_context>
 *     <name>CodexRemoteRouter</name>
 *     <description>A PHP CLI bridge between the ChatGPT Remote phone's JSON-lines or WebSocket transport and each Codex app-server WebSocket. It applies the method allowlist, per-device limits and conversation filter, then routes live threads to their owning workspace app-server.</description>
 *     <dependencies>CodexRemoteService, CodexRemoteProcess, PHP CLI stream sockets.</dependencies>
 *     <constraints>The event loop uses non-blocking Unix sockets and stream_select. Logs include the selected client protocol and safe first-bytes class and length, never client message text. Drop logs contain a fixed reason; other logs contain only method, a short request-ID hash and fixed outcome codes. Each proxy registers one UUID and device fingerprint, then connects to a one-use socket returned by the router.</constraints>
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
    /** Test seam: supplies verified shared workspace destinations without reading process records. */
    public static ?array $workspaceDestinationsForTests = null;

    /** Validate a JSON-RPC message and return its direction class, or null when the envelope is unsafe. */
    public static function direction(array $message, bool $allowMissingVersion = false): ?string {
        $hasVersion = array_key_exists('jsonrpc', $message);
        if (($hasVersion && $message['jsonrpc'] !== '2.0') || (!$hasVersion && !$allowMissingVersion)) return null;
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

    /** Build the HTTP upgrade request used by Codex 0.169.0 on its Unix socket transport. */
    public static function websocketUpgradeRequest(string $key): string {
        if (strlen((string)base64_decode($key, true)) !== 16) return '';
        return "GET / HTTP/1.1\r\nHost: localhost\r\nUpgrade: websocket\r\nConnection: Upgrade\r\n"
            . 'Sec-WebSocket-Key: ' . $key . "\r\nSec-WebSocket-Version: 13\r\n\r\n";
    }

    /** Check the HTTP 101 response without retaining or logging any response text. */
    public static function websocketUpgradeAccepted(string $headers, string $key): bool {
        if (strlen($headers) > 16384 || !str_ends_with($headers, "\r\n\r\n")
            || strlen((string)base64_decode($key, true)) !== 16) return false;
        $lines = explode("\r\n", $headers);
        if (!preg_match('/^HTTP\/1\.[01] 101(?: Switching Protocols)?$/D', (string)array_shift($lines))) return false;
        $values = [];
        foreach ($lines as $line) {
            if ($line === '') continue;
            if (!str_contains($line, ':')) return false;
            [$name, $value] = explode(':', $line, 2);
            $values[strtolower(trim($name))][] = trim($value);
        }
        $accept = base64_encode(sha1($key . '258EAFA5-E914-47DA-95CA-C5AB0DC85B11', true));
        $upgrade = strtolower((string)($values['upgrade'][0] ?? ''));
        $connection = strtolower(implode(',', $values['connection'] ?? []));
        $connectionTokens = array_map('trim', explode(',', $connection));
        return $upgrade === 'websocket'
            && in_array('upgrade', $connectionTokens, true)
            && ($values['sec-websocket-accept'][0] ?? '') === $accept;
    }

    /** Return the WebSocket upgrade response for a valid phone handshake, or an empty string. */
    public static function websocketClientUpgradeResponse(string $request): string {
        if (strlen($request) > 16384 || !str_ends_with($request, "\r\n\r\n")) return '';
        $lines = explode("\r\n", $request);
        if (!preg_match('/^GET \\S+ HTTP\/1\\.[01]$/D', (string)array_shift($lines))) return '';
        $values = [];
        foreach ($lines as $line) {
            if ($line === '') continue;
            if (!str_contains($line, ':')) return '';
            [$name, $value] = explode(':', $line, 2);
            $values[strtolower(trim($name))][] = trim($value);
        }
        $keyValues = $values['sec-websocket-key'] ?? [];
        $key = count($keyValues) === 1 ? $keyValues[0] : '';
        $decodedKey = base64_decode($key, true);
        $connectionTokens = array_map('trim', explode(',', strtolower(implode(',', $values['connection'] ?? []))));
        if (!is_string($decodedKey) || strlen($decodedKey) !== 16 || base64_encode($decodedKey) !== $key
            || empty($values['host'][0]) || strtolower((string)($values['upgrade'][0] ?? '')) !== 'websocket'
            || !in_array('upgrade', $connectionTokens, true) || ($values['sec-websocket-version'][0] ?? '') !== '13') return '';
        $accept = base64_encode(sha1($key . '258EAFA5-E914-47DA-95CA-C5AB0DC85B11', true));
        return "HTTP/1.1 101 Switching Protocols\r\nUpgrade: websocket\r\nConnection: Upgrade\r\n"
            . 'Sec-WebSocket-Accept: ' . $accept . "\r\nX-Codex-WebSocket-Max-Unfragmented-Message-Bytes: 16777216\r\n\r\n";
    }

    /** Detect the phone protocol from its first bytes. */
    public static function detectClientProtocol(string $buffer): ?string {
        if ($buffer === '') return null;
        $upgradePrefix = 'GET ';
        if (strlen($buffer) < strlen($upgradePrefix) && str_starts_with($upgradePrefix, $buffer)) return null;
        if (str_starts_with($buffer, $upgradePrefix)) return 'websocket';
        $trimmed = ltrim($buffer);
        if ($trimmed === '') return null;
        if ($trimmed[0] === '{' || $trimmed[0] === '[') return 'json_lines';
        return 'unknown';
    }

    /** Classify the first bytes without returning or logging their content. */
    public static function firstBytesClass(string $bytes): string {
        if ($bytes === '') return 'binary';
        $upgradePrefix = 'GET ';
        if ((strlen($bytes) <= strlen($upgradePrefix) && str_starts_with($upgradePrefix, $bytes))
            || str_starts_with($bytes, $upgradePrefix)) return 'http';
        $trimmed = ltrim($bytes);
        return $trimmed === '' || $trimmed[0] === '{' || $trimmed[0] === '[' ? 'json' : 'binary';
    }

    /** Encode one masked client frame. The optional mask exists for deterministic protocol tests. */
    public static function websocketClientFrame(string $payload, int $opcode = 1, ?string $maskKey = null): string {
        if (!in_array($opcode, [1, 8, 10], true)) return '';
        $length = strlen($payload);
        if ($length > self::INPUT_SAFETY_CEILING_BYTES) return '';
        if ($maskKey === null) {
            try {
                $maskKey = random_bytes(4);
            } catch (\Throwable $error) {
                return '';
            }
        }
        if (strlen($maskKey) !== 4) return '';
        $first = chr(0x80 | $opcode);
        if ($length < 126) $header = $first . chr(0x80 | $length);
        elseif ($length <= 65535) $header = $first . chr(0x80 | 126) . pack('n', $length);
        else $header = $first . chr(0x80 | 127) . pack('NN', 0, $length);
        $masked = '';
        for ($offset = 0; $offset < $length; $offset += 4096) {
            $chunk = substr($payload, $offset, 4096);
            $chunkLength = strlen($chunk);
            for ($i = 0; $i < $chunkLength; $i++) $chunk[$i] = $chunk[$i] ^ $maskKey[($offset + $i) % 4];
            $masked .= $chunk;
        }
        return $header . $maskKey . $masked;
    }

    /** Encode an unmasked WebSocket server frame for the phone client. */
    public static function websocketServerFrame(string $payload, int $opcode = 1): string {
        if (!in_array($opcode, [1, 8, 9, 10], true)) return '';
        $length = strlen($payload);
        if ($length > self::INPUT_SAFETY_CEILING_BYTES) return '';
        $first = chr(0x80 | $opcode);
        if ($length < 126) $header = $first . chr($length);
        elseif ($length <= 65535) $header = $first . chr(126) . pack('n', $length);
        else $header = $first . chr(127) . pack('NN', 0, $length);
        return $header . $payload;
    }

    /** Decode complete unmasked server frames. Return null for an invalid frame and keep partial bytes buffered.
     * @return list<array{type:string,payload:string}>|null
     */
    public static function decodeWebSocketServerFrames(string &$buffer, string &$fragment, int &$fragmentOpcode, int $messageCap): ?array {
        return self::decodeWebSocketFrames($buffer, $fragment, $fragmentOpcode, false, $messageCap);
    }

    /** Decode complete masked phone frames. Return null for an invalid frame and keep partial bytes buffered.
     * @return list<array{type:string,payload:string,meta:array{opcode:int,fin:int,rsv_bits:int,payload_length:int|string,json_top_type:string,method_present:int,id_present:int,method:string}}>|null
     */
    public static function decodeWebSocketClientFrames(string &$buffer, string &$fragment, int &$fragmentOpcode, int $messageCap, ?array &$lastFrameMetadata = null): ?array {
        return self::decodeWebSocketFrames($buffer, $fragment, $fragmentOpcode, true, $messageCap, $lastFrameMetadata);
    }

    /** @return list<array{type:string,payload:string,meta?:array{opcode:int,fin:int,rsv_bits:int,payload_length:int|string,json_top_type:string,method_present:int,id_present:int,method:string}}>|null */
    private static function decodeWebSocketFrames(string &$buffer, string &$fragment, int &$fragmentOpcode, bool $expectMasked, int $messageCap, ?array &$lastFrameMetadata = null): ?array {
        $messages = [];
        while (strlen($buffer) >= 2) {
            $first = ord($buffer[0]);
            $second = ord($buffer[1]);
            $final = ($first & 0x80) !== 0;
            $opcode = $first & 0x0f;
            $masked = ($second & 0x80) !== 0;
            $lengthCode = $second & 0x7f;
            $headerLength = 2;
            $length = $lengthCode < 126 ? $lengthCode : 0;
            $frameMetadata = [
                'opcode' => $opcode, 'fin' => $final ? 1 : 0, 'rsv_bits' => ($first & 0x70) >> 4,
                'payload_length' => $lengthCode < 126 ? $length : 'unknown', 'json_top_type' => 'not_json',
                'method_present' => 0, 'id_present' => 0, 'method' => '',
            ];
            if ($expectMasked) $lastFrameMetadata = $frameMetadata;
            if ($lengthCode === 126) {
                if (strlen($buffer) < 4) break;
                $length = unpack('nlength', substr($buffer, 2, 2))['length'];
                $headerLength = 4;
                $frameMetadata['payload_length'] = $length;
                if ($expectMasked) $lastFrameMetadata = $frameMetadata;
                if ($length < 126) return null;
            } elseif ($lengthCode === 127) {
                if (strlen($buffer) < 10) break;
                $parts = unpack('Nhigh/Nlow', substr($buffer, 2, 8));
                if ($parts['high'] !== 0 || $parts['low'] < 65536) return null;
                $length = $parts['low'];
                $headerLength = 10;
                $frameMetadata['payload_length'] = $length;
                if ($expectMasked) $lastFrameMetadata = $frameMetadata;
            }
            if (($first & 0x70) !== 0 || $masked !== $expectMasked) return null;
            if (!in_array($opcode, [0, 1, 2, 8, 9, 10], true)) return null;
            $control = $opcode >= 8;
            if (($control && (!$final || $length > 125)) || $length > $messageCap) return null;
            if ($opcode === 8 && $length === 1) return null;
            $maskLength = $masked ? 4 : 0;
            if (strlen($buffer) < $headerLength + $maskLength + $length) break;
            $maskKey = $masked ? substr($buffer, $headerLength, 4) : '';
            $payloadOffset = $headerLength + $maskLength;
            $payload = substr($buffer, $payloadOffset, $length);
            if ($masked) {
                for ($i = 0; $i < $length; $i++) $payload[$i] = $payload[$i] ^ $maskKey[$i % 4];
            }
            if ($expectMasked) $lastFrameMetadata = $frameMetadata;
            $buffer = substr($buffer, $payloadOffset + $length);
            if ($opcode === 0) {
                if ($fragmentOpcode === 0 || strlen($fragment) + $length > $messageCap) return null;
                $fragment .= $payload;
                if ($final) {
                    $messages[] = self::decodedWebSocketMessage($fragmentOpcode === 1 ? 'text' : 'binary', $fragment, $frameMetadata, $expectMasked);
                    $fragment = '';
                    $fragmentOpcode = 0;
                }
            } elseif ($opcode === 1 || $opcode === 2) {
                if ($fragmentOpcode !== 0) return null;
                if ($final) $messages[] = self::decodedWebSocketMessage($opcode === 1 ? 'text' : 'binary', $payload, $frameMetadata, $expectMasked);
                else {
                    $fragmentOpcode = $opcode;
                    $fragment = $payload;
                }
            } else {
                $messages[] = self::decodedWebSocketMessage($opcode === 8 ? 'close' : ($opcode === 9 ? 'ping' : 'pong'), $payload, $frameMetadata, $expectMasked);
            }
        }
        return $messages;
    }

    private static function decodedWebSocketMessage(string $type, string $payload, array $metadata, bool $includeMetadata): array {
        $message = ['type' => $type, 'payload' => $payload];
        if ($includeMetadata) $message['meta'] = $metadata;
        return $message;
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
            'thread/start' => [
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

    /**
     * Remove every policy field from a request, so the app-server keeps the plugin's effective policy.
     * @return list<string> the names of the removed fields (fixed names, safe to log)
     */
    public static function stripPolicyFields(array &$message): array {
        if (!is_array($message['params'] ?? null)) return [];
        $removed = [];
        foreach (self::POLICY_FIELDS as $field) {
            if (array_key_exists($field, $message['params'])) {
                if ($message['params'][$field] !== null) $removed[] = $field;
                unset($message['params'][$field]);
            }
        }
        return $removed;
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
        foreach ((array)glob(CodexRemoteProcess::ensurePhoneSocketDir() . '/phone-*.sock') as $staleSocket) @unlink($staleSocket);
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
        $path = CodexRemoteProcess::phoneSocketPath($marker);
        if (strlen($path) > CodexRemoteProcess::PHONE_SOCKET_MAX || file_exists($path)) return null;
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
                            self::log('', '', '', 'peer_drop_connection_limit');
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
                    if (@stream_socket_get_name($peer['backend'], true) === false) { self::closePeer((string)$m['id'], $peers, 'backend_connect_failed'); continue; }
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
                self::log((string)$marker, '', '', 'peer_drop_setup_timeout');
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
                    self::closePeer((string)$id, $peers, 'share_revoked');
                    continue 2;
                }
            }
            if (!empty($p['queue_overflow'])) {
                self::closeQueueOverflow((string)$id, $peers);
                continue;
            }
            $limit = (int)$p['limits']['stalled_timeout'];
            if ($limit > 0 && $p['client_stalled_since'] > 0 && $now - $p['client_stalled_since'] >= $limit) {
                self::closePeer((string)$id, $peers, 'stalled_timeout');
                continue;
            }
            if (!$p['initialized'] && (int)$p['limits']['setup_timeout'] > 0 && $now >= $p['setup_deadline']) {
                self::closePeer((string)$id, $peers, 'setup_timeout');
                continue;
            }
            if ($p['close_after_flush'] && $p['to_client'] === '' && $p['to_backend'] === '' && ($p['backend_pending_out'] ?? '') === '') {
                self::closePeer((string)$id, $peers, 'close_after_flush');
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
        $backendQueued = strlen((string)($peer['to_backend'] ?? '')) + strlen((string)($peer['backend_pending_out'] ?? ''));
        return $backendQueued < $cap && strlen((string)($peer['to_client'] ?? '')) < $cap;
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
            && strlen((string)($backend['to_backend'] ?? '') . (string)($backend['pending_out'] ?? '')) < self::bufferCap($peer)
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
        if (strlen($clients[$id]['in']) > 2048) {
            self::log('', '', '', 'peer_drop_control_input_too_large');
            self::closeControl($id, $clients);
            return;
        }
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
        $dropReason = $ok ? '' : 'invalid_registration';
        if ($ok && !self::canRegisterConnection($fingerprint, $listeners, $peers,
            (int)$defaults['max_connections'], (int)$defaults['max_connections_per_device'], $pending)) {
            $ok = false;
            $dropReason = 'connection_limit';
        }
        $path = $ok ? CodexRemoteProcess::phoneSocketPath($marker) : '';
        $listenerCreated = false;
        if ($ok && strlen($path) <= CodexRemoteProcess::PHONE_SOCKET_MAX && !file_exists($path) && !isset($listeners[$marker])) {
            $listener = @stream_socket_server('unix://' . $path, $errno, $error, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN);
            if (is_resource($listener)) {
                @chmod($path, 0600);
                stream_set_blocking($listener, false);
                $deviceLimits = CodexRemoteService::deviceLimits($fingerprint);
                $listeners[$marker] = ['socket' => $listener, 'path' => $path, 'fingerprint' => (string)$data['fingerprint'],
                    'limits' => $deviceLimits, 'registered_at' => microtime(true)];
                $reply = ['ok' => true, 'socket' => $path];
                $listenerCreated = true;
            } else {
                $reply = ['ok' => false];
                $dropReason = 'phone_socket_unavailable';
            }
        } else {
            $reply = ['ok' => false];
            if ($ok) $dropReason = 'phone_socket_unavailable';
        }
        if (!$listenerCreated) self::log($marker, '', '', 'peer_drop_' . $dropReason);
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
        if (!is_resource($backend)) {
            self::log($marker, '', '', 'peer_drop_backend_connect_failed');
            @fclose($client);
            @unlink($config['path']);
            return;
        }
        try {
            $websocketKey = base64_encode(random_bytes(16));
        } catch (\Throwable $error) {
            self::log($marker, '', '', 'peer_drop_websocket_key_failed');
            @fclose($client);
            @fclose($backend);
            @unlink($config['path']);
            return;
        }
        $upgradeRequest = self::websocketUpgradeRequest($websocketKey);
        if ($upgradeRequest === '') {
            self::log($marker, '', '', 'peer_drop_websocket_key_failed');
            @fclose($client);
            @fclose($backend);
            @unlink($config['path']);
            return;
        }
        stream_set_blocking($backend, false);
        $id = $marker;
        $peers[$id] = [
            'client' => $client, 'backend' => $backend, 'backend_connecting' => true,
            'client_in' => '', 'backend_in' => '', 'to_backend' => $upgradeRequest, 'backend_pending_out' => '', 'to_client' => '',
            'backend_ws_key' => $websocketKey, 'backend_ws_ready' => false, 'backend_ws_fragment' => '', 'backend_ws_fragment_opcode' => 0,
            'client_protocol' => 'detecting', 'client_ws_ready' => false, 'client_ws_fragment' => '', 'client_ws_fragment_opcode' => 0,
            'client_first_bytes_seen' => false, 'client_first_bytes_class' => 'binary', 'client_first_bytes_length' => 0,
            'client_drop_meta' => self::emptyClientMessageMetadata(),
            'marker' => $marker, 'fingerprint' => $config['fingerprint'], 'limits' => $config['limits'], 'socket_path' => $config['path'],
            'setup_deadline' => microtime(true) + max(1, (int)$config['limits']['setup_timeout']), 'initialized' => false, 'initializing' => false, 'awaiting_initialized' => false,
            'client_stalled_since' => 0.0, 'close_after_flush' => false, 'next_id' => 0, 'pending' => [], 'internal' => [], 'server_requests' => [], 'thread_cwds' => [],
            'thread_owners' => [], 'ambiguous_threads' => [], 'workspace_backends' => [], 'initialize_params' => null, 'route_discovery' => [], 'lookup_requests' => [],
        ];
        @unlink($config['path']);
    }

    /** @return array<string,array<string,mixed>> currently running, enabled workspace socket destinations */
    private static function eligibleWorkspaceDestinations(): array {
        if (self::$workspaceDestinationsForTests !== null) return self::$workspaceDestinationsForTests;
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
                    self::logPeer($peers[$id], '', '', 'share_revoked');
                    self::closePeer($id, $peers, 'share_revoked');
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
                'connecting' => true, 'ready' => false, 'in' => '', 'to_backend' => '', 'pending_out' => '',
                'websocket_key' => null, 'websocket_ready' => false, 'websocket_fragment' => '', 'websocket_fragment_opcode' => 0,
                'handshake_id' => null, 'handshake_stage' => 'connecting',
            ];
        }
    }

    private static function startWorkspaceHandshake(string $id, string $workspaceId, array &$peers): void {
        if (!isset($peers[$id]['workspace_backends'][$workspaceId]) || !is_array($peers[$id]['initialize_params'])) return;
        try {
            $key = base64_encode(random_bytes(16));
        } catch (\Throwable $error) {
            self::dropWorkspaceBackend($id, $workspaceId, $peers, 'workspace_websocket_key');
            return;
        }
        $request = self::websocketUpgradeRequest($key);
        if ($request === '') {
            self::dropWorkspaceBackend($id, $workspaceId, $peers, 'workspace_websocket_key');
            return;
        }
        $backend =& $peers[$id]['workspace_backends'][$workspaceId];
        if (strlen((string)$backend['to_backend']) + strlen((string)$backend['pending_out']) + strlen($request) > self::bufferCap($peers[$id])) {
            self::dropWorkspaceBackend($id, $workspaceId, $peers, 'workspace_queue_cap');
            return;
        }
        $backend['websocket_key'] = $key;
        $backend['handshake_stage'] = 'websocket';
        $backend['to_backend'] .= $request;
    }

    private static function startWorkspaceInitialize(string $id, string $workspaceId, array &$peers): void {
        if (!isset($peers[$id]['workspace_backends'][$workspaceId]) || !is_array($peers[$id]['initialize_params'])) return;
        $backendId = self::newBackendId($peers[$id]);
        $peers[$id]['workspace_backends'][$workspaceId]['handshake_id'] = $backendId;
        $peers[$id]['workspace_backends'][$workspaceId]['handshake_stage'] = 'initialize';
        $request = ['jsonrpc' => '2.0', 'id' => $backendId, 'method' => 'initialize', 'params' => $peers[$id]['initialize_params']];
        self::queueBackend($peers[$id], $workspaceId, json_encode($request, JSON_UNESCAPED_SLASHES) . "\n");
    }

    private static function queueBackend(array &$peer, string $backendKey, string $bytes): bool {
        $message = json_decode($bytes, true);
        if (!is_array($message)) return false;
        return $backendKey === 'history'
            ? self::queueBackendMessage($peer, $message)
            : self::queueWorkspaceBackendMessage($peer, $backendKey, $message);
    }

    private static function queueWorkspaceBackendMessage(array &$peer, string $backendKey, array $message): bool {
        if (!isset($peer['workspace_backends'][$backendKey])) return false;
        $json = json_encode($message, JSON_UNESCAPED_SLASHES);
        if (!is_string($json)) return false;
        $backend =& $peer['workspace_backends'][$backendKey];
        if (empty($backend['websocket_ready'])) {
            $bytes = $json . "\n";
            if (strlen((string)$backend['to_backend']) + strlen((string)$backend['pending_out']) + strlen($bytes) > self::bufferCap($peer)) {
                $peer['queue_overflow'] = true;
                $peer['queue_failure_reason'] = 'workspace_queue_cap';
                return false;
            }
            $backend['pending_out'] .= $bytes;
            return true;
        }
        $frame = self::websocketClientFrame($json);
        return $frame !== '' && self::queueWorkspaceBackendFrame($peer, $backendKey, $frame);
    }

    private static function queueWorkspaceBackendFrame(array &$peer, string $backendKey, string $frame): bool {
        if (!isset($peer['workspace_backends'][$backendKey])) return false;
        $backend =& $peer['workspace_backends'][$backendKey];
        if (strlen((string)$backend['to_backend']) + strlen((string)$backend['pending_out']) + strlen($frame) > self::bufferCap($peer)) {
            $peer['queue_overflow'] = true;
            $peer['queue_failure_reason'] = 'workspace_queue_cap';
            return false;
        }
        $backend['to_backend'] .= $frame;
        return true;
    }

    private static function flushWorkspaceBackendPendingMessages(array &$peer, string $backendKey): bool {
        if (!isset($peer['workspace_backends'][$backendKey])) return false;
        $pending = (string)$peer['workspace_backends'][$backendKey]['pending_out'];
        $peer['workspace_backends'][$backendKey]['pending_out'] = '';
        foreach (explode("\n", rtrim($pending, "\n")) as $line) {
            if ($line === '') continue;
            $message = json_decode($line, true);
            if (!is_array($message)) return false;
            $frame = self::websocketClientFrame($line);
            if ($frame === '' || !self::queueWorkspaceBackendFrame($peer, $backendKey, $frame)) return false;
        }
        return true;
    }

    private static function writeWorkspaceBackend(string $id, string $workspaceId, array &$peers): void {
        if (!isset($peers[$id]['workspace_backends'][$workspaceId])) return;
        $backend =& $peers[$id]['workspace_backends'][$workspaceId];
        if ($backend['to_backend'] === '') return;
        $n = @fwrite($backend['socket'], $backend['to_backend']);
        if ($n === false) {
            foreach ((array)$peers[$id]['thread_owners'] as $owner) {
                if ($owner === $workspaceId) { self::closePeer($id, $peers, 'workspace_write_failed'); return; }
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
            self::logPeer($peers[$id], '', '', 'input_buffer_cap');
            self::dropWorkspaceBackend($id, $workspaceId, $peers, 'workspace_input_buffer_cap');
            return;
        }
        $chunk = @fread($backend['socket'], min(8192, $remaining));
        if ($chunk === false || ($chunk === '' && feof($backend['socket']))) {
            foreach ((array)$peers[$id]['thread_owners'] as $owner) {
                if ($owner === $workspaceId) { self::closePeer($id, $peers, 'workspace_eof'); return; }
            }
            @fclose($backend['socket']);
            unset($peers[$id]['workspace_backends'][$workspaceId]);
            return;
        }
        if ($chunk === '') return;
        $backend['in'] .= $chunk;
        if (self::incompleteInputAtLimit($backend['in'], self::messageCap($peers[$id]))) {
            self::logPeer($peers[$id], '', '', 'message_too_large');
            self::dropWorkspaceBackend($id, $workspaceId, $peers, 'workspace_message_too_large');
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
            self::logPeer($peers[$id], '', '', 'input_buffer_cap');
            self::closePeer($id, $peers, 'input_buffer_cap');
            return;
        }
        $chunk = @fread($sock, min(8192, $remaining));
        if ($chunk === false || ($chunk === '' && feof($sock))) { self::closePeer($id, $peers, $side === 'backend' ? 'backend_eof' : 'client_eof'); return; }
        if ($chunk === '') return;
        if ($side === 'client' && empty($peers[$id]['client_first_bytes_seen'])) {
            $peers[$id]['client_first_bytes_seen'] = true;
            $peers[$id]['client_first_bytes_class'] = self::firstBytesClass($chunk);
            $peers[$id]['client_first_bytes_length'] = strlen($chunk);
        }
        $peers[$id][$key] .= $chunk;
        $limit = self::messageCap($peers[$id]);
        $clientProtocol = $side === 'client' ? self::detectClientProtocol($peers[$id][$key]) : null;
        if ($side === 'client' && $clientProtocol === 'json_lines' && self::incompleteInputAtLimit($peers[$id][$key], $limit)) {
            self::logPeer($peers[$id], '', '', 'message_too_large');
            self::closePeer($id, $peers, 'message_too_large');
            return;
        }
        self::drainPeerBuffer($id, $side, $peers);
    }

    private static function drainPeerBuffer(string $id, string $side, array &$peers, string $backendKey = 'history'): void {
        if (!isset($peers[$id])) return;
        if ($side === 'backend') {
            if ($backendKey === 'history') self::drainBackendTransport($id, $peers);
            else self::drainWorkspaceBackendTransport($id, $backendKey, $peers);
            return;
        }
        if ($peers[$id]['client_protocol'] === 'detecting') {
            $detected = self::detectClientProtocol($peers[$id]['client_in']);
            if ($detected === null) return;
            $peers[$id]['client_protocol'] = $detected;
            if ($detected === 'unknown') {
                self::closePeer($id, $peers, 'invalid_client_protocol');
                return;
            }
        }
        if ($peers[$id]['client_protocol'] === 'websocket') {
            self::drainWebSocketClientTransport($id, $peers);
            return;
        }
        $key = 'client_in';
        $limit = self::messageCap($peers[$id]);
        while (($newline = strpos($peers[$id][$key], "\n")) !== false) {
            $line = substr($peers[$id][$key], 0, $newline);
            $peers[$id][$key] = substr($peers[$id][$key], $newline + 1);
            $message = json_decode($line, true);
            $jsonError = json_last_error();
            if ($side === 'client') $peers[$id]['client_drop_meta'] = self::clientMessageMetadata($line, [], $message, $jsonError);
            if ($limit > 0 && strlen($line) + 1 > $limit) {
                if ($side === 'client') self::rejectOversizedRequest($id, $message, $peers);
                else {
                    self::logPeer($peers[$id], '', '', 'message_too_large');
                    self::closePeer($id, $peers, 'message_too_large');
                }
                return;
            }
            if (!is_array($message)) { self::closePeer($id, $peers, 'invalid_client_json'); return; }
            self::clientMessage($id, $message, $peers);
            if (!isset($peers[$id])) return;
            if (!empty($peers[$id]['queue_overflow'])) {
                self::closePeer($id, $peers, (string)($peers[$id]['queue_failure_reason'] ?? 'queue_cap'));
                return;
            }
            if (!self::canDrainPeer($peers[$id], 'client')) return;
        }
        if (isset($peers[$id]) && self::incompleteInputAtLimit($peers[$id][$key], $limit)) {
            self::logPeer($peers[$id], '', '', 'message_too_large');
            self::closePeer($id, $peers, 'message_too_large');
        }
    }

    /** Upgrade a WebSocket phone and pass each masked text or binary JSON message to the policy. */
    private static function drainWebSocketClientTransport(string $id, array &$peers): void {
        if (!isset($peers[$id])) return;
        if (!$peers[$id]['client_ws_ready']) {
            $end = strpos($peers[$id]['client_in'], "\r\n\r\n");
            if ($end === false) {
                if (strlen($peers[$id]['client_in']) > 16384) self::closePeer($id, $peers, 'client_websocket_upgrade_too_large');
                return;
            }
            $request = substr($peers[$id]['client_in'], 0, $end + 4);
            $peers[$id]['client_in'] = substr($peers[$id]['client_in'], $end + 4);
            $response = self::websocketClientUpgradeResponse($request);
            if ($response === '') {
                self::closePeer($id, $peers, 'client_websocket_upgrade_rejected');
                return;
            }
            $peers[$id]['client_ws_ready'] = true;
            if (!self::queue($peers[$id], 'to_client', $response)) {
                self::closePeer($id, $peers, 'queue_cap');
                return;
            }
        }
        $lastFrameMetadata = null;
        $frames = self::decodeWebSocketClientFrames(
            $peers[$id]['client_in'],
            $peers[$id]['client_ws_fragment'],
            $peers[$id]['client_ws_fragment_opcode'],
            self::messageCap($peers[$id]),
            $lastFrameMetadata
        );
        if ($frames === null) {
            $failureMetadata = array_merge(self::emptyClientMessageMetadata(), is_array($lastFrameMetadata) ? $lastFrameMetadata : []);
            $failureMetadata['json_top_type'] = 'unknown';
            $peers[$id]['client_drop_meta'] = $failureMetadata;
            self::closePeer($id, $peers, 'client_websocket_frame_invalid');
            return;
        }
        foreach ($frames as $frame) {
            $frameMeta = is_array($frame['meta'] ?? null) ? $frame['meta'] : [];
            $peers[$id]['client_drop_meta'] = self::clientMessageMetadata('', $frameMeta);
            if ($frame['type'] === 'ping') {
                $pong = self::websocketServerFrame((string)$frame['payload'], 10);
                if ($pong === '' || !self::queue($peers[$id], 'to_client', $pong)) {
                    self::closePeer($id, $peers, 'client_websocket_pong_queue_cap');
                    return;
                }
                continue;
            }
            if ($frame['type'] === 'pong') continue;
            if ($frame['type'] === 'close') {
                $close = self::websocketServerFrame((string)$frame['payload'], 8);
                if ($close === '' || !self::queue($peers[$id], 'to_client', $close)) {
                    self::closePeer($id, $peers, 'client_websocket_close_queue_cap');
                    return;
                }
                $peers[$id]['close_after_flush'] = true;
                return;
            }
            $payload = (string)$frame['payload'];
            $message = json_decode($payload, true);
            $jsonError = json_last_error();
            $peers[$id]['client_drop_meta'] = self::clientMessageMetadata($payload, $frameMeta, $message, $jsonError);
            if (!is_array($message)) {
                self::closePeer($id, $peers, 'invalid_client_json');
                return;
            }
            self::clientMessage($id, $message, $peers);
            if (!isset($peers[$id])) return;
            if (!empty($peers[$id]['queue_overflow'])) {
                self::closePeer($id, $peers, (string)($peers[$id]['queue_failure_reason'] ?? 'queue_cap'));
                return;
            }
            if (!self::canDrainPeer($peers[$id], 'client')) return;
        }
    }

    /** Complete the WebSocket upgrade and pass each server text message to the JSON-RPC policy. */
    private static function drainBackendTransport(string $id, array &$peers): void {
        if (!isset($peers[$id])) return;
        if (!$peers[$id]['backend_ws_ready']) {
            $end = strpos($peers[$id]['backend_in'], "\r\n\r\n");
            if ($end === false) {
                if (strlen($peers[$id]['backend_in']) > 16384) self::closePeer($id, $peers, 'websocket_upgrade_too_large');
                return;
            }
            $headerBytes = substr($peers[$id]['backend_in'], 0, $end + 4);
            $peers[$id]['backend_in'] = substr($peers[$id]['backend_in'], $end + 4);
            if (!self::websocketUpgradeAccepted($headerBytes, (string)$peers[$id]['backend_ws_key'])) {
                self::closePeer($id, $peers, 'websocket_upgrade_rejected');
                return;
            }
            $peers[$id]['backend_ws_ready'] = true;
            if ($peers[$id]['backend_pending_out'] !== '' && !self::flushBackendPendingMessages($peers[$id])) {
                self::closePeer($id, $peers, 'backend_queue_cap');
                return;
            }
        }
        $frames = self::decodeWebSocketServerFrames(
            $peers[$id]['backend_in'],
            $peers[$id]['backend_ws_fragment'],
            $peers[$id]['backend_ws_fragment_opcode'],
            self::messageCap($peers[$id])
        );
        if ($frames === null) {
            self::closePeer($id, $peers, 'websocket_frame_invalid');
            return;
        }
        foreach ($frames as $frame) {
            if ($frame['type'] === 'ping') {
                $pong = self::websocketClientFrame((string)$frame['payload'], 10);
                if ($pong === '' || !self::queueBackendFrame($peers[$id], $pong)) {
                    self::closePeer($id, $peers, 'websocket_pong_queue_cap');
                    return;
                }
                continue;
            }
            if ($frame['type'] === 'pong') continue;
            if ($frame['type'] === 'close') {
                self::closePeer($id, $peers, 'backend_websocket_closed');
                return;
            }
            if ($frame['type'] !== 'text') {
                self::closePeer($id, $peers, 'backend_websocket_binary');
                return;
            }
            $message = json_decode((string)$frame['payload'], true);
            if (!is_array($message)) {
                self::closePeer($id, $peers, 'invalid_backend_json');
                return;
            }
            self::backendMessage($id, $message, $peers);
            if (!isset($peers[$id])) return;
            if (!empty($peers[$id]['queue_overflow'])) {
                self::closePeer($id, $peers, (string)($peers[$id]['queue_failure_reason'] ?? 'queue_cap'));
                return;
            }
            if (!self::canDrainPeer($peers[$id], 'backend')) return;
        }
    }

    /** Upgrade one shared-workspace app-server socket and pass its messages through the same policy. */
    private static function drainWorkspaceBackendTransport(string $id, string $workspaceId, array &$peers): void {
        if (!isset($peers[$id]['workspace_backends'][$workspaceId])) return;
        if (empty($peers[$id]['workspace_backends'][$workspaceId]['websocket_ready'])) {
            $input = (string)$peers[$id]['workspace_backends'][$workspaceId]['in'];
            $end = strpos($input, "\r\n\r\n");
            if ($end === false) {
                if (strlen($input) > 16384) self::dropWorkspaceBackend($id, $workspaceId, $peers, 'workspace_websocket_upgrade_too_large');
                return;
            }
            $headers = substr($input, 0, $end + 4);
            $peers[$id]['workspace_backends'][$workspaceId]['in'] = substr($input, $end + 4);
            if (!self::websocketUpgradeAccepted($headers, (string)$peers[$id]['workspace_backends'][$workspaceId]['websocket_key'])) {
                self::dropWorkspaceBackend($id, $workspaceId, $peers, 'workspace_websocket_upgrade_rejected');
                return;
            }
            $peers[$id]['workspace_backends'][$workspaceId]['websocket_ready'] = true;
            if (!self::flushWorkspaceBackendPendingMessages($peers[$id], $workspaceId)) {
                self::dropWorkspaceBackend($id, $workspaceId, $peers, 'workspace_backend_queue_cap');
                return;
            }
            self::startWorkspaceInitialize($id, $workspaceId, $peers);
            if (!isset($peers[$id]['workspace_backends'][$workspaceId])) return;
        }
        $backend =& $peers[$id]['workspace_backends'][$workspaceId];
        $frames = self::decodeWebSocketServerFrames(
            $backend['in'],
            $backend['websocket_fragment'],
            $backend['websocket_fragment_opcode'],
            self::messageCap($peers[$id])
        );
        if ($frames === null) {
            self::dropWorkspaceBackend($id, $workspaceId, $peers, 'workspace_websocket_frame_invalid');
            return;
        }
        foreach ($frames as $frame) {
            if ($frame['type'] === 'ping') {
                $pong = self::websocketClientFrame((string)$frame['payload'], 10);
                if ($pong === '' || !self::queueWorkspaceBackendFrame($peers[$id], $workspaceId, $pong)) {
                    self::dropWorkspaceBackend($id, $workspaceId, $peers, 'workspace_websocket_pong_queue_cap');
                    return;
                }
                continue;
            }
            if ($frame['type'] === 'pong') continue;
            if ($frame['type'] === 'close') {
                self::dropWorkspaceBackend($id, $workspaceId, $peers, 'workspace_websocket_closed');
                return;
            }
            if ($frame['type'] !== 'text') {
                self::dropWorkspaceBackend($id, $workspaceId, $peers, 'workspace_websocket_binary');
                return;
            }
            $message = json_decode((string)$frame['payload'], true);
            if (!is_array($message)) {
                self::dropWorkspaceBackend($id, $workspaceId, $peers, 'workspace_invalid_json');
                return;
            }
            self::backendMessage($id, $message, $peers, $workspaceId);
            if (!isset($peers[$id])) return;
            if (!empty($peers[$id]['queue_overflow'])) {
                self::closePeer($id, $peers, (string)($peers[$id]['queue_failure_reason'] ?? 'queue_cap'));
                return;
            }
            if (!self::canDrainWorkspaceBackend($peers[$id], $workspaceId)) return;
            if (!isset($peers[$id]['workspace_backends'][$workspaceId])) return;
        }
    }

    private static function rejectOversizedRequest(string $id, $message, array &$peers): void {
        if (!is_array($message) || self::direction($message, true) !== 'request') {
            self::closePeer($id, $peers, 'invalid_oversized_client_message');
            return;
        }
        $error = json_decode(self::errorMessage($message['id'], -32600, 'Message is too large.'), true);
        if (is_array($error)) self::queueClientMessage($peers[$id], $error);
        $peers[$id]['close_after_flush'] = true;
        self::logPeer($peers[$id], (string)$message['method'], self::safeId($message['id']), 'oversized_message');
    }

    private static function clientMessage(string $id, array $message, array &$peers): void {
        $p =& $peers[$id];
        // #1081: the Codex app-server protocol leaves out the "jsonrpc" field on the wire, and the ChatGPT app
        // follows it. A client message without the field is valid; a wrong version is still refused.
        $direction = self::direction($message, true);
        if ($direction === null) { self::closePeer($id, $peers, 'invalid_client_message'); return; }
        $method = (string)($message['method'] ?? '');
        if ($direction === 'notification') {
            if (!self::allowed($method, 'client_notification')) { self::logPeer($p, $method, '', 'drop_notification'); return; }
            // #1081: the router already completed the handshake for a client that skipped "initialized" (see below).
            if ($method === 'initialized' && $p['initialized'] && !empty($p['initialized_by_router'])) { self::logPeer($p, $method, '', 'drop_late_initialized'); return; }
            if ($method !== 'initialized' || !$p['awaiting_initialized']) { self::closePeer($id, $peers, 'unexpected_client_notification'); return; }
            $p['initialized'] = true;
            $p['initializing'] = false;
            $p['awaiting_initialized'] = false;
            self::queueBackend($p, 'history', json_encode($message, JSON_UNESCAPED_SLASHES) . "\n");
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
            self::queueClientError($p, $message['id'], -32601, 'Method not found.');
            self::logPeer($p, $method, self::safeId($message['id']), 'deny_method');
            return;
        }
        if (!$p['initialized'] && $p['awaiting_initialized'] && $method !== 'initialize') {
            // #1081: the ChatGPT app sends its next request right after the initialize answer, without the
            // "initialized" notification. The server answered initialize, so the router sends that notification
            // for the client once and lets the request through.
            self::queueBackendMessage($p, ['method' => 'initialized']);
            $p['initialized'] = true;
            $p['initializing'] = false;
            $p['awaiting_initialized'] = false;
            $p['initialized_by_router'] = true;
            self::logPeer($p, 'initialized', '', 'router_initialized');
        }
        if (!$p['initialized']) {
            if ($method !== 'initialize' || $p['initializing']) { self::closePeer($id, $peers, 'unexpected_client_request'); return; }
            $p['initializing'] = true;
            $p['initialize_params'] = is_array($message['params'] ?? null) ? $message['params'] : [];
            self::syncWorkspaceBackends($id, $peers);
        } elseif ($method === 'initialize') {
            self::queueClientError($p, $message['id'], -32600, 'The connection is already initialized.');
            return;
        }
        if ($p['initialized']) {
            self::syncWorkspaceBackends($id, $peers);
            if (!isset($peers[$id])) return;
            $p =& $peers[$id];
        }
        $clientRequestId = $message['id'];
        if ($method === 'thread/resume') {
            $stripped = self::stripPolicyFields($message);
            if ($stripped !== []) self::logPeer($p, $method, self::safeId($clientRequestId), 'strip_policy_' . strtolower(implode('_', $stripped)));
            if (self::hasUnsafeThreadOptions($message, $method)) {
                self::queueClientError($p, $clientRequestId, -32602, 'The requested policy or thread source is not allowed.');
                self::logPeer($p, $method, self::safeId($clientRequestId), 'deny_policy');
                return;
            }
        } else {
            $message = self::pinEffectivePolicy($message, $method);
            if ($message === null) {
                self::queueClientError($p, $clientRequestId, -32602, 'The requested policy or thread source is not allowed.');
                self::logPeer($p, $method, self::safeId($clientRequestId), 'deny_policy');
                return;
            }
        }
        if (self::hasUnsafeLocalMediaRequest($message)) {
            self::queueClientError($p, $message['id'], -32602, 'Local image and audio files are not available from the phone.');
            self::logPeer($p, $method, self::safeId($message['id']), 'deny_local_media');
            return;
        }
        if ($method === 'thread/start') {
            $cwd = (string)($message['params']['cwd'] ?? '');
            $workspaceId = self::sharedWorkspaceForCwd($cwd);
            if (!self::safeThreadStart($message, CodexRemoteService::conversationMode())
                || $workspaceId === null || !isset($p['workspace_backends'][$workspaceId]) || empty($p['workspace_backends'][$workspaceId]['ready'])) {
                self::queueClientError($p, $message['id'], -32602, 'The requested shared workspace is not available.');
                self::logPeer($p, $method, self::safeId($message['id']), 'deny_cwd');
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
                self::queueClientMessage($p, ['jsonrpc' => '2.0', 'id' => $message['id'], 'result' => ['data' => [], 'nextCursor' => null, 'backwardsCursor' => null]]);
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
                self::queueClientError($p, $message['id'], -32602, 'A conversation ID is required.');
                self::logPeer($p, $method, self::safeId($message['id']), 'deny_thread');
                return;
            }
            if (!empty($p['ambiguous_threads'][$threadId])) {
                self::queueClientError($p, $message['id'], -32001, 'This conversation has more than one live owner.');
                self::logPeer($p, $method, self::safeId($message['id']), 'duplicate_owner', $threadId);
                return;
            }
            $owner = $p['thread_owners'][$threadId] ?? null;
            if (!self::needsWorkspaceOwnerLookup($owner)) {
                if (($owner !== 'history' && (empty($p['workspace_backends'][$owner]['ready']) || !self::workspaceRouteAvailable((string)$owner)))
                    || !self::threadRequestAllowed($message, $p['thread_cwds'], CodexRemoteService::conversationMode(), [CodexRemoteService::class, 'conversationCwdAllowed'])) {
                    self::queueClientError($p, $message['id'], -32001, 'This conversation is not available.');
                    self::logPeer($p, $method, self::safeId($message['id']), 'deny_thread', $threadId);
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
                self::queueClientError($peers[$id], $message['id'], -32001, 'Live workspace routing is not ready.');
                self::logPeer($peers[$id], (string)$message['method'], self::safeId($message['id']), 'workspace_not_ready', $threadId);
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
            self::queueClientError($peers[$id], $lookup['client_id'], -32001, 'This conversation has more than one live owner.');
            self::logPeer($peers[$id], (string)$lookup['message']['method'], self::safeId($lookup['client_id']), 'duplicate_owner', $threadId);
            return;
        }
        if ($owner === null) { self::startHistoryThreadRead($id, $lookup['message'], (string)$lookup['thread_id'], $peers); return; }
        if (empty($peers[$id]['workspace_backends'][$owner]['ready']) || !self::workspaceRouteAvailable($owner)) {
            self::queueClientError($peers[$id], $lookup['client_id'], -32001, 'This conversation is not available.');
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
                self::queueClientMessage($peers[$id], ['jsonrpc' => '2.0', 'id' => $message['id'],
                    'result' => ['data' => [], 'nextCursor' => null, 'backwardsCursor' => null]]);
            } else {
                self::queueClientError($peers[$id], $message['id'], -32001, 'Live workspace discovery is not ready.');
            }
            return;
        }
        if ($targets === []) {
            self::queueClientMessage($peers[$id], ['jsonrpc' => '2.0', 'id' => $message['id'],
                'result' => ['data' => [], 'nextCursor' => null, 'backwardsCursor' => null]]);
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
        self::queueClientMessage($peers[$id], ['jsonrpc' => '2.0', 'id' => $lookup['client_id'],
            'result' => ['data' => $ids, 'nextCursor' => null, 'backwardsCursor' => null]]);
    }

    private static function forwardClientRequest(array &$peer, array $message, string $method, ?string $threadId, string $backendKey = 'history'): void {
        $clientId = $message['id'];
        $backendId = self::newBackendId($peer);
        $message['id'] = $backendId;
        $peer['pending'][self::idKey($backendId)] = ['client_id' => $clientId, 'method' => $method, 'thread_id' => $threadId, 'backend_key' => $backendKey,
            'requested_cwd' => (string)($message['params']['cwd'] ?? '')];
        self::queueBackend($peer, $backendKey, json_encode($message, JSON_UNESCAPED_SLASHES) . "\n");
        self::logPeer($peer, $method, self::safeId($clientId), 'forward', $threadId ?? '');
    }

    private static function backendMessage(string $id, array $message, array &$peers, string $backendKey = 'history'): void {
        if (!isset($peers[$id])) return;
        $p =& $peers[$id];
        $direction = self::direction($message, true);
        // #1081/#1087: a JSON-RPC error with "id": null (a parse error) answers no request of the phone. Drop it and
        // keep the connection, like any other unmatched answer; before, it closed the phone connection.
        if ($direction === null && array_key_exists('id', $message) && $message['id'] === null
            && array_key_exists('error', $message) && !array_key_exists('result', $message) && !isset($message['method'])) {
            self::logPeer($p, '', '', 'drop_unexpected_backend_response_id_null_error');
            return;
        }
        if ($direction === null) { self::closePeer($id, $peers, 'invalid_backend_message'); return; }
        if ($direction === 'response') {
            $idKey = self::idKey($message['id']);
            if ($backendKey !== 'history' && isset($p['workspace_backends'][$backendKey])
                && ($p['workspace_backends'][$backendKey]['handshake_id'] ?? null) !== null
                && (string)$message['id'] === (string)$p['workspace_backends'][$backendKey]['handshake_id']) {
                if (array_key_exists('error', $message)) {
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
                if ((string)$lookupRequest['backend_key'] !== $backendKey) {
                    $rawId = $message['id'] ?? null;
                    $idType = $rawId === null ? 'null' : (is_int($rawId) ? 'int' : (is_string($rawId) ? (str_starts_with($rawId, 'aicli-') ? 'router' : 'string') : 'other'));
                    $kind = array_key_exists('error', $message) ? 'error' : 'result';
                    self::logPeer($p, '', '', 'drop_unexpected_backend_response_id_' . $idType . '_' . $kind);
                    return;
                }
                unset($p['lookup_requests'][$idKey]);
                self::handleLookupResponse($id, $lookupRequest, $message, $peers);
                return;
            }
            if ($backendKey === 'history' && isset($p['internal'][$idKey])) {
                $lookup = $p['internal'][$idKey];
                unset($p['internal'][$idKey]);
                if (array_key_exists('error', $message)) {
                    $message['id'] = $lookup['client_id'];
                    self::queueClientMessage($p, $message);
                    return;
                }
                $thread = $message['result']['thread'] ?? null;
                $cwd = self::responseThreadCwd($message);
                $threadId = (string)$lookup['thread_id'];
                $mode = CodexRemoteService::conversationMode();
                if (!is_array($thread) || (string)($thread['id'] ?? '') !== $threadId || $cwd === null
                    || !CodexRemoteService::conversationCwdAllowed($cwd, $mode)
                    || !self::threadCwdMatches($lookup['message'], $cwd)) {
                    self::queueClientError($p, $lookup['client_id'], -32001, 'This conversation is not available.');
                    self::logPeer($p, 'thread/read', self::safeId($lookup['client_id']), 'deny_thread');
                    return;
                }
                $p['thread_cwds'][$threadId] = $cwd;
                $p['thread_owners'][$threadId] = 'history';
                if ((string)$lookup['message']['method'] === 'thread/read') {
                    $message['id'] = $lookup['client_id'];
                    self::queueClientMessage($p, $message);
                    return;
                }
                self::forwardClientRequest($p, $lookup['message'], (string)$lookup['message']['method'], $threadId, 'history');
                return;
            }
            if (!isset($p['pending'][$idKey]) || (string)($p['pending'][$idKey]['backend_key'] ?? 'history') !== $backendKey) {
                // #1081: an answer that maps to no pending request cannot reach the phone. Drop it and keep the
                // connection; log only its shape (id type, result or error), never its content.
                $rawId = $message['id'] ?? null;
                $idType = $rawId === null ? 'null' : (is_int($rawId) ? 'int' : (is_string($rawId) ? (str_starts_with($rawId, 'aicli-') ? 'router' : 'string') : 'other'));
                $kind = array_key_exists('error', $message) ? 'error' : 'result';
                self::logPeer($p, '', '', 'drop_unexpected_backend_response_id_' . $idType . '_' . $kind);
                return;
            }
            $pending = $p['pending'][$idKey];
            unset($p['pending'][$idKey]);
            $message['id'] = $pending['client_id'];
            $method = (string)$pending['method'];
            $threadId = $pending['thread_id'] === null ? null : (string)$pending['thread_id'];
            if (array_key_exists('error', $message)) {
                self::queueClientMessage($p, $message);
                return;
            }
            if ($method === 'initialize' && $backendKey === 'history') $p['awaiting_initialized'] = true;
            if ($method === 'thread/start') {
                $thread = $message['result']['thread'] ?? null;
                $cwd = is_array($thread) ? (string)($thread['cwd'] ?? '') : '';
                if ($backendKey === 'history' || !is_array($thread) || !is_string($thread['id'] ?? null)
                    || $cwd === '' || $cwd !== (string)($pending['requested_cwd'] ?? '')
                    || !CodexRemoteService::conversationCwdAllowed($cwd, CodexRemoteService::conversationMode())
                    || !self::workspaceRouteAvailable($backendKey)) {
                    self::queueClientError($p, $pending['client_id'], -32001, 'This conversation is not available.');
                    self::logPeer($p, $method, self::safeId($pending['client_id']), 'deny_thread');
                    return;
                }
                $threadId = (string)$thread['id'];
                $p['thread_cwds'][$threadId] = $cwd;
                $p['thread_owners'][$threadId] = $backendKey;
            }
            if ($threadId !== null && (($p['thread_owners'][$threadId] ?? null) !== $backendKey
                || !self::approvalResponseAllowed($threadId, $p['thread_cwds'], CodexRemoteService::conversationMode(), [CodexRemoteService::class, 'conversationCwdAllowed']))) {
                self::queueClientError($p, $pending['client_id'], -32001, 'This conversation is not available.');
                self::logPeer($p, $method, self::safeId($pending['client_id']), 'deny_thread', $threadId);
                return;
            }
            if ($method === 'thread/read') {
                $cwd = self::responseThreadCwd($message);
                $thread = $message['result']['thread'] ?? null;
                if ($threadId === null || $cwd === null || !is_array($thread) || (string)($thread['id'] ?? '') !== $threadId
                    || !CodexRemoteService::conversationCwdAllowed($cwd, CodexRemoteService::conversationMode())
                    || ($p['thread_cwds'][$threadId] ?? null) !== $cwd
                    || ($p['thread_owners'][$threadId] ?? null) !== $backendKey) {
                    self::queueClientError($p, $pending['client_id'], -32001, 'This conversation is not available.');
                    self::logPeer($p, $method, self::safeId($pending['client_id']), 'deny_thread');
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
            self::queueClientMessage($p, $message);
            return;
        }
        if ($direction === 'notification') {
            $method = (string)$message['method'];
            if (!self::allowed($method, 'server_notification')) { self::logPeer($p, $method, '', 'drop_notification'); return; }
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
                    self::logPeer($p, $method, '', 'drop_unknown_thread', $threadId);
                    return;
                }
                $existingOwner = $p['thread_owners'][$threadId] ?? null;
                if ($existingOwner !== null && $existingOwner !== 'history' && $existingOwner !== $backendKey) {
                    $p['ambiguous_threads'][$threadId] = true;
                    unset($p['thread_owners'][$threadId], $p['thread_cwds'][$threadId]);
                    self::logPeer($p, $method, '', 'duplicate_owner', $threadId);
                    return;
                }
                $p['thread_cwds'][$threadId] = $cwd;
                $p['thread_owners'][$threadId] = $backendKey;
            }
            if ($threadId !== null && (($p['thread_owners'][$threadId] ?? null) !== $backendKey
                || !self::approvalResponseAllowed($threadId, $p['thread_cwds'], $mode, [CodexRemoteService::class, 'conversationCwdAllowed'])
                || ($backendKey !== 'history' && !self::workspaceRouteAvailable($backendKey)))) {
                self::logPeer($p, $method, '', 'drop_unknown_thread');
                return;
            }
            if (in_array($method, ['thread/started', 'thread/status/changed', 'thread/closed', 'thread/name/updated', 'thread/queue/changed',
                'turn/started', 'turn/completed', 'turn/diff/updated', 'turn/plan/updated', 'item/started', 'item/completed', 'item/agentMessage/delta',
                'item/reasoning/summaryTextDelta', 'item/commandExecution/outputDelta', 'item/fileChange/outputDelta'], true) && $threadId === null) {
                self::logPeer($p, $method, '', 'drop_unknown_thread');
                return;
            }
            self::queueClientMessage($p, $message);
            return;
        }
        $method = (string)$message['method'];
        if (!self::allowed($method, 'server_request')) {
            self::queueBackendResponse($id, $backendKey, self::errorMessage($message['id'], -32601, 'Method not found.'), $peers);
            if (!isset($peers[$id])) return;
            self::logPeer($p, $method, self::safeId($message['id']), 'deny_server_method');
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
        self::queueClientMessage($p, $message);
        self::logPeer($p, $method, self::safeId($backendId), 'approval_forward', $threadId ?? '');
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
                self::queueClientError($p, $lookupRequest['client_id'], -32001, 'This conversation is not available.');
                self::logPeer($p, 'thread/read', self::safeId($lookupRequest['client_id']), 'deny_thread');
                return;
            }
            $request = $lookupRequest['message'];
            if (!self::threadCwdMatches($request, $cwd)) {
                self::queueClientError($p, $lookupRequest['client_id'], -32001, 'This conversation is not available.');
                self::logPeer($p, 'thread/read', self::safeId($lookupRequest['client_id']), 'deny_thread');
                return;
            }
            $p['thread_cwds'][$threadId] = $cwd;
            $p['thread_owners'][$threadId] = $owner;
            if ((string)$request['method'] === 'thread/read') {
                $message['id'] = $lookupRequest['client_id'];
                self::queueClientMessage($p, $message);
                return;
            }
            self::forwardClientRequest($p, $request, (string)$request['method'], $threadId, $owner);
        }
    }

    private static function dropWorkspaceBackend(string $id, string $workspaceId, array &$peers, string $reason): void {
        if (!isset($peers[$id]['workspace_backends'][$workspaceId])) return;
        self::log((string)$peers[$id]['marker'], '', '', $reason);
        foreach ((array)$peers[$id]['thread_owners'] as $owner) {
            if ($owner === $workspaceId) { self::closePeer($id, $peers, 'workspace_backend_unavailable'); return; }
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
        $queued = strlen((string)($peer[$field] ?? ''));
        if ($field === 'to_backend') $queued += strlen((string)($peer['backend_pending_out'] ?? ''));
        if ($queued + strlen($bytes) > self::bufferCap($peer)) {
            $peer['queue_overflow'] = true;
            $peer['queue_failure_reason'] = 'queue_cap';
            return false;
        }
        $wasEmpty = $peer[$field] === '';
        $peer[$field] .= $bytes;
        if ($field === 'to_client' && $wasEmpty && $bytes !== '') $peer['client_stalled_since'] = microtime(true);
        return true;
    }

    /** Queue a JSON message using the phone protocol selected for this peer. */
    private static function queueClientMessage(array &$peer, array $message): bool {
        $json = json_encode($message, JSON_UNESCAPED_SLASHES);
        if (!is_string($json)) {
            $peer['queue_overflow'] = true;
            $peer['queue_failure_reason'] = 'client_message_encode_failed';
            return false;
        }
        if (($peer['client_protocol'] ?? 'json_lines') === 'websocket') {
            $bytes = self::websocketServerFrame($json);
            if ($bytes === '') {
                $peer['queue_overflow'] = true;
                $peer['queue_failure_reason'] = 'client_frame_encode_failed';
                return false;
            }
        } else {
            $bytes = $json . "\n";
        }
        return self::queue($peer, 'to_client', $bytes);
    }

    /** Queue one fixed JSON-RPC error with the selected phone framing. */
    private static function queueClientError(array &$peer, $id, int $code, string $message): bool {
        $error = json_decode(self::errorMessage($id, $code, $message), true);
        return is_array($error) && self::queueClientMessage($peer, $error);
    }

    /** Return safe frame and JSON metadata for client-drop logs. Never retain message values. */
    private static function emptyClientMessageMetadata(): array {
        return [
            'opcode' => 'none', 'fin' => 'none', 'rsv_bits' => 0, 'payload_length' => 0,
            'json_top_type' => 'unknown', 'method_present' => 0, 'id_present' => 0, 'method' => '',
        ];
    }

    private static function clientMessageMetadata(string $payload, array $frameMetadata = [], $decodedMessage = null, ?int $jsonError = null): array {
        $metadata = array_merge(self::emptyClientMessageMetadata(), $frameMetadata);
        $opcode = (int)($metadata['opcode'] ?? 0);
        if (in_array($opcode, [8, 9, 10], true)) {
            $metadata['json_top_type'] = 'not_json';
            return $metadata;
        }
        if ($jsonError === null) {
            $decodedMessage = json_decode($payload, true);
            $jsonError = json_last_error();
        }
        $firstIndex = strspn($payload, " \t\r\n");
        $first = $firstIndex < strlen($payload) ? $payload[$firstIndex] : '';
        if ($jsonError !== JSON_ERROR_NONE) {
            $topType = 'invalid';
        } elseif ($first === '{') {
            $topType = 'object';
        } elseif ($first === '[') {
            $topType = 'array';
        } elseif ($first === '"') {
            $topType = 'string';
        } elseif ($first === 't' || $first === 'f') {
            $topType = 'boolean';
        } elseif ($first === 'n') {
            $topType = 'null';
        } else {
            $topType = 'number';
        }
        $methodPresent = $topType === 'object' && is_array($decodedMessage) && array_key_exists('method', $decodedMessage);
        $idPresent = $topType === 'object' && is_array($decodedMessage) && array_key_exists('id', $decodedMessage);
        $method = $methodPresent && is_string($decodedMessage['method'] ?? null) ? $decodedMessage['method'] : '';
        $allowedMethods = array_merge(self::CLIENT_REQUESTS, self::CLIENT_NOTIFICATIONS, self::SERVER_NOTIFICATIONS, self::SERVER_REQUESTS);
        $metadata['json_top_type'] = $topType;
        $metadata['method_present'] = $methodPresent ? 1 : 0;
        $metadata['id_present'] = $idPresent ? 1 : 0;
        $metadata['method'] = in_array($method, $allowedMethods, true) ? $method : '';
        return $metadata;
    }

    /** Keep a fixed router reply within the app-server bound when it is already back-pressured. */
    private static function queueBackendResponse(string $id, string $backendKey, string $bytes, array &$peers): bool {
        if (!isset($peers[$id])) return false;
        $message = json_decode($bytes, true);
        if (!is_array($message)) {
            self::closePeer($id, $peers, 'backend_response_invalid');
            return false;
        }
        if (!self::queueBackend($peers[$id], $backendKey, json_encode($message, JSON_UNESCAPED_SLASHES) . "\n")) {
            self::closePeer($id, $peers, (string)($peers[$id]['queue_failure_reason'] ?? 'backend_queue_cap'));
            return false;
        }
        return true;
    }

    /** Queue one app-server JSON message as a masked WebSocket text frame. */
    private static function queueBackendMessage(array &$peer, array $message): bool {
        $json = json_encode($message, JSON_UNESCAPED_SLASHES);
        if (!is_string($json)) {
            $peer['queue_overflow'] = true;
            $peer['queue_failure_reason'] = 'backend_message_encode_failed';
            return false;
        }
        if (empty($peer['backend_ws_ready'])) {
            $bytes = $json . "\n";
            $queued = strlen((string)($peer['backend_pending_out'] ?? '')) + strlen((string)($peer['to_backend'] ?? ''));
            if ($queued + strlen($bytes) > self::bufferCap($peer)) {
                $peer['queue_overflow'] = true;
                $peer['queue_failure_reason'] = 'queue_cap';
                return false;
            }
            $peer['backend_pending_out'] .= $bytes;
            return true;
        }
        $frame = self::websocketClientFrame($json);
        if ($frame === '') {
            $peer['queue_overflow'] = true;
            $peer['queue_failure_reason'] = 'backend_frame_encode_failed';
            return false;
        }
        return self::queueBackendFrame($peer, $frame);
    }

    /** Queue transport control frames and app messages within the same backend output cap. */
    private static function queueBackendFrame(array &$peer, string $frame): bool {
        $queued = strlen((string)($peer['to_backend'] ?? '')) + strlen((string)($peer['backend_pending_out'] ?? ''));
        if ($queued + strlen($frame) > self::bufferCap($peer)) {
            $peer['queue_overflow'] = true;
            $peer['queue_failure_reason'] = 'queue_cap';
            return false;
        }
        $peer['to_backend'] .= $frame;
        return true;
    }

    /** Convert messages queued before the HTTP upgrade into WebSocket text frames. */
    private static function flushBackendPendingMessages(array &$peer): bool {
        $pending = (string)$peer['backend_pending_out'];
        $peer['backend_pending_out'] = '';
        if ($pending === '') return true;
        foreach (explode("\n", rtrim($pending, "\n")) as $line) {
            if ($line === '') continue;
            $message = json_decode($line, true);
            if (!is_array($message)) return false;
            $frame = self::websocketClientFrame($line);
            if ($frame === '' || !self::queueBackendFrame($peer, $frame)) return false;
        }
        return true;
    }

    private static function closeQueueOverflow(string $id, array &$peers): void {
        if (!isset($peers[$id]) || empty($peers[$id]['queue_overflow'])) return;
        self::closePeer($id, $peers, (string)($peers[$id]['queue_failure_reason'] ?? 'queue_cap'));
    }

    private static function writePeer(string $id, string $side, array &$peers): void {
        if (!isset($peers[$id])) return;
        $field = $side === 'backend' ? 'to_backend' : 'to_client';
        if ($peers[$id][$field] === '') return;
        $n = @fwrite($peers[$id][$side], $peers[$id][$field]);
        if ($n === false) { self::closePeer($id, $peers, $side === 'backend' ? 'backend_write_failed' : 'client_write_failed'); return; }
        if ($n > 0) {
            $peers[$id][$field] = substr($peers[$id][$field], $n);
            if ($side === 'client') $peers[$id]['client_stalled_since'] = $peers[$id][$field] === '' ? 0.0 : microtime(true);
        }
    }

    private static function closePeer(string $id, array &$peers, string $reason): void {
        if (!isset($peers[$id])) return;
        self::logPeer($peers[$id], (string)($peers[$id]['client_drop_meta']['method'] ?? ''), '', 'peer_drop_' . $reason);
        @fclose($peers[$id]['client']);
        @fclose($peers[$id]['backend']);
        foreach ((array)($peers[$id]['workspace_backends'] ?? []) as $backend) {
            if (is_resource($backend['socket'] ?? null)) @fclose($backend['socket']);
        }
        @unlink((string)$peers[$id]['socket_path']);
        unset($peers[$id]);
    }

    private static function logPeer(array $peer, string $method, string $requestIdHash, string $outcome, string $threadId = ''): void {
        $protocol = (string)($peer['client_protocol'] ?? 'unknown');
        if (!in_array($protocol, ['detecting', 'websocket', 'json_lines', 'unknown'], true)) $protocol = 'unknown';
        $firstClass = (string)($peer['client_first_bytes_class'] ?? 'binary');
        if (!in_array($firstClass, ['http', 'json', 'binary'], true)) $firstClass = 'binary';
        $clientMetadata = array_merge(self::emptyClientMessageMetadata(), (array)($peer['client_drop_meta'] ?? []));
        self::log((string)($peer['marker'] ?? ''), $method, $requestIdHash, $outcome, $threadId, $protocol, $firstClass, max(0, (int)($peer['client_first_bytes_length'] ?? 0)), $clientMetadata);
    }

    private static function log(string $connection, string $method, string $requestIdHash, string $outcome, string $threadId = '', string $clientProtocol = 'unknown', string $firstBytesClass = 'binary', int $firstBytesLength = 0, array $clientMetadata = []): void {
        fwrite(STDERR, self::formatLogLine($connection, $method, $requestIdHash, $outcome, $threadId, $clientProtocol, $firstBytesClass, $firstBytesLength, $clientMetadata));
    }

    private static function formatLogLine(string $connection, string $method, string $requestIdHash, string $outcome, string $threadId = '', string $clientProtocol = 'unknown', string $firstBytesClass = 'binary', int $firstBytesLength = 0, array $clientMetadata = []): string {
        $allowedMethods = array_merge(self::CLIENT_REQUESTS, self::CLIENT_NOTIFICATIONS, self::SERVER_NOTIFICATIONS, self::SERVER_REQUESTS);
        if (!in_array($method, $allowedMethods, true)) $method = '';
        $clientMetadata = array_merge(self::emptyClientMessageMetadata(), $clientMetadata);
        return 'codex-remote-router connection=' . preg_replace('/[^A-F0-9-]/', '', $connection) . ' method=' . preg_replace('/[^A-Za-z0-9\/-]/', '', $method)
            . ' id_hash=' . preg_replace('/[^a-f0-9]/', '', $requestIdHash) . ' thread=' . preg_replace('/[^A-Za-z0-9:_-]/', '', substr($threadId, 0, 128))
            . ' client_protocol=' . preg_replace('/[^a-z_]/', '', $clientProtocol)
            . ' first_bytes_class=' . preg_replace('/[^a-z]/', '', $firstBytesClass)
            . ' first_bytes_length=' . max(0, $firstBytesLength)
            . ' opcode=' . preg_replace('/[^a-z0-9_]/', '', (string)$clientMetadata['opcode'])
            . ' fin=' . preg_replace('/[^a-z0-9_]/', '', (string)$clientMetadata['fin'])
            . ' rsv_bits=' . max(0, (int)$clientMetadata['rsv_bits'])
            . ' payload_length=' . (is_numeric($clientMetadata['payload_length']) && (int)$clientMetadata['payload_length'] >= 0
                ? (string)(int)$clientMetadata['payload_length'] : 'unknown')
            . ' json_top_type=' . preg_replace('/[^a-z_]/', '', (string)$clientMetadata['json_top_type'])
            . ' method_present=' . (!empty($clientMetadata['method_present']) ? '1' : '0')
            . ' id_present=' . (!empty($clientMetadata['id_present']) ? '1' : '0')
            . ' outcome=' . preg_replace('/[^a-z_]/', '', $outcome) . "\n";
    }
}
