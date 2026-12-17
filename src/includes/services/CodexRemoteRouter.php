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
        'initialize', 'account/read', 'account/rateLimits/read', 'model/list', 'collaborationMode/list',
        'thread/list', 'thread/search', 'thread/loaded/list', 'thread/read', 'thread/turns/list', 'thread/items/list',
        'thread/attachment/list',
        'thread/start', 'thread/resume', 'turn/start', 'turn/steer', 'turn/interrupt',
        'thread/queue/add', 'thread/queue/list', 'thread/queue/start',
        // #1178: the queue of follow-ups that wait for a running turn (Codex 0.172 common.rs, ThreadQueue*): edit, remove, reorder.
        'thread/queue/update', 'thread/queue/delete', 'thread/queue/reorder',
        // #1178: the app marks a thread read while its agent works (Codex 0.172 ThreadReadStateUpdateParams).
        'thread/readState/update',
    ];
    /**
     * #1105: start-up reads that the ChatGPT app (Codex 0.172 protocol) sends before it asks for the list. The router answers
     * each one itself with the empty answer of its schema and never forwards it, so no server setting, MCP entry, plugin or
     * skill is shown to the phone. Without an answer the app waits and never asks for thread/list.
     * The three thread reads were added on 28 Nov (#1105): the app polls them while it opens a conversation, and an error
     * from any of them stopped the view. The goal and background-terminal reads name one thread but reveal no content here; the
     * section list is the app's own sidebar grouping and carries no thread. Codex 0.172 refuses backgroundTerminals/list
     * without the experimentalApi capability, so an empty list is the same answer the server would give this phone.
     */
    public const LOCAL_EMPTY_ANSWERS = [
        'config/read' => ['config' => [], 'origins' => []],
        'configRequirements/read' => ['requirements' => null],
        'plugin/installed' => ['marketplaces' => []],
        'skills/list' => ['data' => []],
        'thread/goal/get' => ['goal' => null],
        'thread/backgroundTerminals/list' => ['data' => [], 'nextCursor' => null],
        'threadSection/list' => ['data' => [], 'nextCursor' => null],
        // #1105: the app runs an environment probe (a git/draft-output command) while it connects and opens a
        // conversation. The router never runs a command for the phone, so the probe gets a well-formed empty
        // result. Nothing executes and no process starts.
        'command/exec' => ['exitCode' => 0, 'stdout' => '', 'stderr' => ''],
    ];
    public const CLIENT_NOTIFICATIONS = ['initialized'];
    public const SERVER_NOTIFICATIONS = [
        'error', 'thread/started', 'thread/status/changed', 'thread/closed', 'thread/name/updated',
        'thread/queue/changed', 'turn/started', 'turn/completed', 'turn/diff/updated', 'turn/plan/updated',
        'item/started', 'item/completed', 'item/agentMessage/delta', 'item/reasoning/summaryTextDelta',
        'item/commandExecution/outputDelta', 'item/fileChange/outputDelta', 'serverRequest/resolved', 'warning', 'configWarning',
        // #1105, Codex 0.172 (app-server-protocol/src/protocol/common.rs, server_notification_definitions):
        // the app uses these while it opens and follows a conversation. A resume sends thread/tokenUsage/updated
        // right after its response ("the client needs restored usage before it starts another turn"), so a client
        // that never receives it can wait forever.
        'account/updated', 'account/rateLimits/updated', 'remoteControl/status/changed', 'deprecationNotice', 'guardianWarning',
        'thread/tokenUsage/updated', 'thread/settings/updated', 'thread/readState/changed', 'thread/attachment/updated',
        'thread/section/changed', 'thread/archived', 'thread/unarchived', 'thread/deleted', 'thread/reverted', 'thread/compacted',
        'thread/goal/cleared', 'thread/goal/updated', 'turn/moderationMetadata', 'model/rerouted',
        'item/reasoning/textDelta', 'item/reasoning/summaryPartAdded', 'item/plan/delta', 'item/fileChange/patchUpdated',
        'item/commandExecution/terminalInteraction', 'item/mcpToolCall/progress', 'command/exec/outputDelta', 'process/outputDelta', 'process/exited',
    ];
    public const SERVER_REQUESTS = ['item/commandExecution/requestApproval', 'item/fileChange/requestApproval'];
    private const THREAD_REQUESTS = [
        'thread/read', 'thread/turns/list', 'thread/items/list', 'thread/attachment/list', 'thread/resume', 'turn/start', 'turn/steer', 'turn/interrupt',
        'thread/queue/add', 'thread/queue/list', 'thread/queue/start', 'thread/queue/update', 'thread/queue/delete', 'thread/queue/reorder', 'thread/readState/update',
    ];
    /** The only methods that the history server may still answer: the handshake and the account and model reads. They name no thread, folder or policy. */
    public const HISTORY_METHODS = ['initialize', 'account/read', 'account/rateLimits/read', 'model/list', 'collaborationMode/list'];
    /**
     * Review round 5: the params that a phone may send, per method (camelCase, as on the wire; checked against the Codex 0.172.0
     * app-server protocol, v2/thread.rs and v2/turn.rs). A field that is not listed refuses the request. The policy fields on
     * thread/start and turn/start are listed because the router compares them with the owning server's pair and writes them itself.
     * thread/list, thread/search and thread/loaded/list are not listed: their rows are filtered by folder after the answer.
     */
    private const PARAM_ALLOW = [
        'thread/start' => ['cwd', 'model', 'serviceTier', 'personality', 'ephemeral', 'serviceName', 'experimentalRawEvents', 'sessionStartSource',
            'threadSource', 'projectId', 'approvalPolicy', 'approvalsReviewer', 'sandbox'],
        'thread/resume' => ['threadId', 'cwd', 'model', 'serviceTier', 'personality', 'excludeTurns', 'initialTurnsPage'],
        'turn/start' => ['threadId', 'input', 'clientUserMessageId', 'cwd', 'model', 'serviceTier', 'serviceTierForTurn', 'effort', 'summary',
            'personality', 'outputSchema', 'responsesapiClientMetadata', 'additionalContext', 'approvalPolicy', 'approvalsReviewer', 'sandboxPolicy',
            // #1105: Codex 0.172 attribution fields. They only attribute a turn to the work that caused it; they cannot
            // loosen the policy or steer another thread. `toolOutput` stays refused: a phone may not inject a tool result.
            'turnTrigger', 'parentTurnId', 'rootTurnId',
            // #1105: the ChatGPT app echoes the thread's collaboration mode. It is accepted only when it equals the
            // mode the owning server already has for that thread (see sameCollaborationMode), so it cannot change it.
            'collaborationMode'],
        'turn/steer' => ['threadId', 'input', 'expectedTurnId', 'clientUserMessageId', 'responsesapiClientMetadata', 'additionalContext'],
        'turn/interrupt' => ['threadId', 'turnId'],
        'thread/read' => ['threadId', 'includeTurns'],
        'thread/attachment/list' => ['threadId', 'cursor', 'limit'],
        'thread/turns/list' => ['threadId', 'cursor', 'limit', 'sortDirection', 'itemsView'],
        'thread/items/list' => ['threadId', 'turnId', 'cursor', 'limit', 'sortDirection', 'deferOutput'],
        'thread/queue/add' => ['threadId', 'input', 'clientUserMessageId', 'responsesapiClientMetadata'],
        'thread/queue/list' => ['threadId', 'cursor', 'limit'],
        'thread/queue/start' => ['threadId', 'queuedSubmissionId'],
        'thread/queue/update' => ['threadId', 'queuedSubmissionId', 'input', 'responsesapiClientMetadata'],
        'thread/queue/delete' => ['threadId', 'queuedSubmissionId'],
        'thread/queue/reorder' => ['threadId', 'queuedSubmissionIds'],
        'thread/readState/update' => ['threadId', 'operation', 'expectedRevision'],
    ];
    private const POLICY_FIELDS = ['approvalPolicy', 'approval_policy', 'approvalsReviewer', 'approvals_reviewer', 'sandbox', 'sandboxPolicy', 'sandbox_policy',
        'permissions', 'runtimeWorkspaceRoots', 'runtime_workspace_roots', 'selectedCapabilityRoots', 'selected_capability_roots',
        'disabledPluginIds', 'disabled_plugin_ids', 'config', 'environments'];
    public const INPUT_SAFETY_CEILING_BYTES = CodexRemoteService::SAFETY_CEILING_BYTES;
    public const SELECT_FAILURE_BACKOFF_MICROSECONDS = 100000;

    /** @var (callable(string):?array)|null test seam: fn(workspaceId): ?array{sandbox,approval} replaces the recorded server policy */
    public static $workspacePolicyForTests = null;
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

    /** True when two collaboration-mode objects carry the same data, whatever the key order. */
    public static function sameCollaborationMode($a, $b): bool {
        if (!is_array($a) || !is_array($b)) return false;
        $normalize = static function ($value) use (&$normalize) {
            if (!is_array($value) || $value === []) return $value;
            if (array_keys($value) !== range(0, count($value) - 1)) ksort($value);
            foreach ($value as $key => $item) $value[$key] = $normalize($item);
            return $value;
        };
        return json_encode($normalize($a)) === json_encode($normalize($b));
    }

    /**
     * #1173/#1175: why a phone's collaborationMode is not the owning server's mode for that thread, or null when it is allowed.
     * The wire shape of Codex 0.171/0.172 is `{mode, settings:{model, reasoning_effort, developer_instructions}}` (protocol
     * `config_types.rs`; the camelCase spellings are read too). The phone does not echo the server's effective mode byte for byte:
     * it sends `developer_instructions: null`, which means "the built-in instructions of the mode", and the server stores that
     * text (`normalize_collaboration_mode` in turn_processor.rs). So the rule is:
     *  - the mode kind must be the owner's (a change from default to plan is refused);
     *  - the instructions must be null (the built-in text of that same mode) or exactly the owner's text, never other text;
     *  - model and reasoning effort are plain scalars (turn/start lets the phone choose both anyway);
     *  - no other key is accepted.
     * @param mixed $known the owner's mode, as its resume result carried it
     * @param mixed $requested the phone's mode
     */
    public static function collaborationModeDifference($known, $requested): ?string {
        if (!is_array($known) || !is_array($requested)) return 'unknown';
        $pick = static function (array $settings, string $snake, string $camel) {
            return array_key_exists($snake, $settings) ? $settings[$snake] : ($settings[$camel] ?? null);
        };
        if (array_diff(array_keys($requested), ['mode', 'settings']) !== [] || !is_string($requested['mode'] ?? null) || !is_array($requested['settings'] ?? null)) return 'shape';
        $settings = $requested['settings'];
        if (array_diff(array_keys($settings), ['model', 'reasoning_effort', 'reasoningEffort', 'developer_instructions', 'developerInstructions']) !== []) return 'shape';
        if (($known['mode'] ?? null) !== $requested['mode']) return 'mode';
        $knownSettings = is_array($known['settings'] ?? null) ? $known['settings'] : [];
        $instructions = $pick($settings, 'developer_instructions', 'developerInstructions');
        if ($instructions !== null && $instructions !== $pick($knownSettings, 'developer_instructions', 'developerInstructions')) return 'instructions';
        $model = $settings['model'] ?? null;
        if ($model !== null && !is_string($model)) return 'shape';
        $effort = $pick($settings, 'reasoning_effort', 'reasoningEffort');
        if ($effort !== null && !is_string($effort)) return 'shape';
        return null;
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

    /** A web chat answer uses its own token and keeps the terminal as the request owner. */
    public static function chatApprovalResponseMayForward(array $approval): bool {
        return (string)($approval['decision_owner'] ?? '') === 'terminal'
            && preg_match('/^[a-f0-9]{32}$/D', (string)($approval['chat_token'] ?? '')) === 1
            && is_array($approval['chat'] ?? null);
    }

    /** Return the safe fields and choices of a supported approval request, or null. */
    public static function chatApprovalDetails(array $request): ?array {
        $method = $request['method'] ?? '';
        if (!is_string($method) || !in_array($method, self::SERVER_REQUESTS, true)) return null;
        $params = is_array($request['params'] ?? null) ? $request['params'] : [];
        $available = $params['availableDecisions'] ?? null;
        if (!is_array($available)) return null;

        $decisions = [];
        foreach ($available as $choice) {
            if (is_array($choice)) $choice = $choice['decision'] ?? $choice['value'] ?? '';
            if (!is_string($choice) || !in_array($choice, ['accept', 'decline', 'cancel'], true)) continue;
            $decisions[$choice] = true;
        }
        if ($decisions === []) return null;

        $command = self::chatSafeText($params['command'] ?? '', 512);
        $reason = self::chatSafeText($params['reason'] ?? '', 512);
        $cwd = self::chatSafeText($params['cwd'] ?? '', 512);
        $grantRoot = self::chatSafeText($params['grantRoot'] ?? '', 512);
        if ($method === 'item/commandExecution/requestApproval') {
            $title = 'Codex asks to run a command';
            $detail = $command !== '' ? $command : ($reason !== '' ? $reason : 'Codex asks to run a command.');
        } else {
            $title = 'Codex asks to change files';
            $detail = $reason !== '' ? $reason : 'Codex asks to change files.';
        }
        $choices = [];
        foreach (['accept' => 'Allow once', 'decline' => 'Deny', 'cancel' => 'Cancel'] as $value => $label) {
            if (isset($decisions[$value])) $choices[] = ['value' => $value, 'label' => $label];
        }
        return [
            'method' => $method,
            'title' => $title,
            'detail' => $detail,
            'cwd' => $cwd,
            'grantRoot' => $grantRoot,
            'decisions' => $choices,
            'allowedDecisions' => array_keys($decisions),
        ];
    }

    /** Return open supported approvals for this exact workspace and thread. */
    public static function chatApprovalCards(array $pending, string $workspaceId, string $threadId): array {
        $cards = [];
        foreach ($pending as $approval) {
            if (!is_array($approval) || (string)($approval['backend_key'] ?? '') !== $workspaceId
                || (string)($approval['thread_id'] ?? '') !== $threadId
                || !self::chatApprovalResponseMayForward($approval)) continue;
            $details = $approval['chat'];
            $token = (string)$approval['chat_token'];
            $cards[] = [
                'requestId' => $token,
                'method' => (string)$details['method'],
                'title' => (string)$details['title'],
                'detail' => (string)$details['detail'],
                'cwd' => (string)$details['cwd'],
                'grantRoot' => (string)$details['grantRoot'],
                'decisions' => (array)$details['decisions'],
            ];
            if (count($cards) >= 10) break;
        }
        return $cards;
    }

    /** Consume one chat answer only for its exact open request and advertised decision. */
    public static function consumeChatApprovalResponse(array &$pending, string $requestToken, string $workspaceId, string $threadId, string $decision): ?array {
        if (preg_match('/^[a-f0-9]{32}$/D', $requestToken) !== 1) return null;
        foreach ($pending as $key => $approval) {
            if (!is_array($approval) || (string)($approval['chat_token'] ?? '') !== $requestToken
                || (string)($approval['backend_key'] ?? '') !== $workspaceId
                || (string)($approval['thread_id'] ?? '') !== $threadId
                || !self::chatApprovalResponseMayForward($approval)
                || !in_array($decision, (array)($approval['chat']['allowedDecisions'] ?? []), true)) continue;
            unset($pending[$key]);
            $approval['decision'] = $decision;
            return $approval;
        }
        return null;
    }

    private static function chatSafeText($value, int $max): string {
        if (!is_string($value) || str_contains($value, "\0")) return '';
        $value = trim((string)preg_replace('/[\x00-\x1f\x7f]+/', ' ', $value));
        return strlen($value) > $max ? substr($value, 0, $max) : $value;
    }

    /** Unix sockets are not regular files. Check their lstat mode directly. */
    public static function isWorkspaceUnixSocket(string $path): bool {
        return CodexRemoteProcess::isUnixSocketPath($path);
    }

    /** Return a unique eligible workspace for an exact cwd. Duplicate paths fail closed. */
    public static function workspaceForCwd(string $cwd, array $workspaces): ?string {
        if ($cwd === '' || str_contains($cwd, "\0")) return null;
        $matches = [];
        foreach ($workspaces as $workspace) {
            // The eligible destinations carry the canonical folder as 'cwd'; a workspace record carries 'path'.
            if (!is_array($workspace) || (string)($workspace['cwd'] ?? $workspace['path'] ?? '') !== $cwd) continue;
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

    /** True when a request of a listed method holds a param that is not on its allow-list (or its params are not an object). */
    public static function hasUnknownParams(array $message, string $method): bool {
        if (!isset(self::PARAM_ALLOW[$method])) return false;
        $params = $message['params'] ?? [];
        if (!is_array($params)) return true;
        foreach (array_keys($params) as $name) {
            if (!is_string($name) || !in_array($name, self::PARAM_ALLOW[$method], true)) return true;
        }
        return false;
    }

    /** Validate supplied policy fields against plugin values and reject alternate-history fields. */
    public static function hasUnsafeThreadOptions(array $message, string $method, ?array $policy = null): bool {
        $params = is_array($message['params'] ?? null) ? $message['params'] : [];
        foreach (self::POLICY_FIELDS as $field) {
            if (!array_key_exists($field, $params) || $params[$field] === null) continue;
            if (!self::isPinnedPolicyValue($method, $field, $params[$field], $policy)) return true;
        }
        if ($method === 'thread/resume') {
            foreach (['path', 'history'] as $field) {
                if (array_key_exists($field, $params) && $params[$field] !== null) return true;
            }
        }
        return false;
    }

    /**
     * Pin thread policy to the policy of the OWNING app-server (its recorded sandbox and approval), never to a fixed value.
     * A turn/start override persists for later turns of the thread, so a looser value here would loosen the terminal too.
     * With no known policy the request is refused (null). workspace-write sends no sandboxPolicy on a turn: the thread keeps the
     * sandbox that its thread/start pinned.
     * @param array{sandbox:string,approval:string}|null $policy
     */
    public static function pinEffectivePolicy(array $message, string $method, ?array $policy = null): ?array {
        if ($policy === null || !in_array((string)($policy['sandbox'] ?? ''), CodexRemotePolicy::SANDBOXES, true)
            || !in_array((string)($policy['approval'] ?? ''), CodexRemotePolicy::APPROVALS, true)) return null;
        if (self::hasUnsafeThreadOptions($message, $method, $policy)) return null;
        $turnSandbox = match ($policy['sandbox']) {
            'read-only' => ['sandboxPolicy' => ['type' => 'readOnly']],
            'danger-full-access' => ['sandboxPolicy' => ['type' => 'dangerFullAccess']],
            default => [],
        };
        $fields = match ($method) {
            'thread/start' => [
                'approvalPolicy' => $policy['approval'],
                'approvalsReviewer' => 'user',
                'sandbox' => $policy['sandbox'],
            ],
            'turn/start' => ['approvalPolicy' => $policy['approval'], 'approvalsReviewer' => 'user'] + $turnSandbox,
            default => [],
        };
        if ($method === 'turn/start' && $turnSandbox === [] && is_array($message['params'] ?? null)) unset($message['params']['sandboxPolicy']);
        if ($fields !== []) {
            if (!is_array($message['params'] ?? null)) $message['params'] = [];
            foreach ($fields as $field => $value) $message['params'][$field] = $value;
        }
        return $message;
    }

    /** A caller may repeat the plugin values, but cannot select a different policy. */
    private static function isPinnedPolicyValue(string $method, string $field, $value, ?array $policy = null): bool {
        if (in_array($field, ['approval_policy', 'approvals_reviewer', 'sandbox_policy', 'runtime_workspace_roots', 'selected_capability_roots',
            'disabled_plugin_ids'], true)) return false;
        // The pair of the OWNING server (review round 4); without one, the plugin defaults.
        $sandbox = (string)($policy['sandbox'] ?? CodexRemoteProcess::DEFAULT_SANDBOX);
        $approval = (string)($policy['approval'] ?? CodexRemoteProcess::DEFAULT_APPROVAL);
        if (in_array($method, ['thread/start', 'thread/resume'], true)) {
            return match ($field) {
                'approvalPolicy' => $value === $approval,
                'approvalsReviewer' => $value === 'user',
                'sandbox' => $value === $sandbox,
                default => false,
            };
        }
        if ($method === 'turn/start') {
            $turnType = ['read-only' => 'readOnly', 'workspace-write' => 'workspaceWrite', 'danger-full-access' => 'dangerFullAccess'][$sandbox] ?? '';
            if ($field === 'approvalPolicy') return $value === $approval;
            if ($field === 'approvalsReviewer') return $value === 'user';
            if ($field === 'sandboxPolicy') return is_array($value) && count($value) === 1 && ($value['type'] ?? null) === $turnType;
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

    /**
     * Phone turns may not make the root app-server read a local file. The UserInput variants of the Codex 0.172.0 protocol
     * (app-server-protocol v2/turn.rs, `enum UserInput`) are text, image, localImage, audio, localAudio, skill and mention. The
     * local ones (localImage, localAudio) and the two that carry a `path` (skill, mention) are refused, and so is any item with
     * a `path` key or a file: URL.
     * https://github.com/openai/codex/blob/rust-v0.172.0/codex-rs/app-server-protocol/src/protocol/v2/turn.rs
     */
    public static function hasLocalMediaInput(array $message): bool {
        $params = is_array($message['params'] ?? null) ? $message['params'] : [];
        $input = $params['input'] ?? null;
        if (!is_array($input)) return false;
        // Round 7: an ALLOW-LIST of item shapes. Only `text` (type, text, text_elements) and `image` by URL (type, url, detail) pass.
        // A non-object item, any other type (localImage, localAudio, skill, mention, audio, an unknown one), any other key and a
        // file: URL are refused.
        foreach ($input as $item) {
            if (!is_array($item)) return true;
            $type = $item['type'] ?? null;
            $keys = array_keys($item);
            if ($type === 'text') {
                if (!is_string($item['text'] ?? null) || array_diff($keys, ['type', 'text', 'text_elements', 'textElements']) !== []) return true;
            } elseif ($type === 'image') {
                if (!is_string($item['url'] ?? null) || stripos(ltrim($item['url']), 'file:') === 0
                    || array_diff($keys, ['type', 'url', 'detail']) !== []) return true;
            } else {
                return true;
            }
        }
        return false;
    }

    /**
     * `additionalContext` is a map of entries {value, kind, name} (v2/turn.rs `AdditionalContextEntry`, kind untrusted or
     * application). It carries text, not a path. The phone may send only `untrusted` text entries with those three keys:
     * the `application` kind speaks with the application's authority, and any other key could name a file.
     */
    public static function hasUnsafeAdditionalContext(array $message): bool {
        $params = is_array($message['params'] ?? null) ? $message['params'] : [];
        if (!array_key_exists('additionalContext', $params) || $params['additionalContext'] === null) return false;
        if (!is_array($params['additionalContext'])) return true;
        foreach ($params['additionalContext'] as $entry) {
            if (!is_array($entry) || ($entry['kind'] ?? null) !== 'untrusted' || !is_string($entry['value'] ?? null)) return true;
            foreach (array_keys($entry) as $key) if (!in_array($key, ['value', 'kind', 'name'], true)) return true;
        }
        return false;
    }

    /** Reject local files on every method that carries the Codex UserInput array or an additionalContext map. */
    public static function hasUnsafeLocalMediaRequest(array $message): bool {
        $params = is_array($message['params'] ?? null) ? $message['params'] : [];
        return (array_key_exists('input', $params) && self::hasLocalMediaInput($message)) || self::hasUnsafeAdditionalContext($message);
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
        // #1176: the router asks "is this terminal running" for every request; reuse the answer for one second.
        CodexRemoteService::$runningCacheSeconds = 1.0;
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

    /** Read the supported open permission requests of one checked Codex chat binding. */
    public static function chatApprovalState(string $workspaceId, string $threadId, int $revision, int $runtimeEpoch): array {
        return self::chatControlRequest([
            'op' => 'chat_approval_state', 'workspaceId' => $workspaceId, 'threadId' => $threadId,
            'bindingRevision' => $revision, 'runtimeEpoch' => $runtimeEpoch,
        ]) ?? ['status' => 'unavailable', 'permissionRequests' => [], 'fallbackAction' => 'Open terminal'];
    }

    /** Answer one supported approval request through its existing workspace app-server route. */
    public static function answerChatApproval(string $workspaceId, string $threadId, int $revision, int $runtimeEpoch, string $requestToken, string $decision): array {
        return self::chatControlRequest([
            'op' => 'chat_approval_answer', 'workspaceId' => $workspaceId, 'threadId' => $threadId,
            'bindingRevision' => $revision, 'runtimeEpoch' => $runtimeEpoch,
            'requestId' => $requestToken, 'decision' => $decision,
        ]) ?? ['status' => 'error', 'message' => 'The permission request is not available. Open terminal.', 'fallbackAction' => 'Open terminal'];
    }

    /** Send a small request through the private local router socket. */
    private static function chatControlRequest(array $request): ?array {
        $dir = CodexRemoteProcess::controlDir();
        $socket = @stream_socket_client('unix://' . $dir . '/router-control.sock', $errno, $error, 1.0);
        if (!is_resource($socket)) return null;
        stream_set_timeout($socket, 2);
        $bytes = json_encode($request, JSON_UNESCAPED_SLASHES) . "\n";
        if (@fwrite($socket, $bytes) !== strlen($bytes)) { @fclose($socket); return null; }
        $line = @fgets($socket, 32768);
        @fclose($socket);
        $reply = is_string($line) ? json_decode($line, true) : null;
        return is_array($reply) ? $reply : null;
    }

    /**
     * #1176: true when this router runs from an older plugin generation than the active one. A dev-set or promote flip
     * changes the active generation but leaves a running daemon on its old code. $ownPath is a path of this code.
     */
    public static function runsOldGeneration(string $ownPath, string $activeGeneration): bool {
        $own = ProcessManager::parseGenerationFromCommandLine($ownPath . '/');
        return $own !== '' && $activeGeneration !== '' && $own !== $activeGeneration;
    }

    /** #1176: the router may end for a new generation only when no phone is connected or connecting. */
    public static function idleForReplacement(array $listeners, array $peers, array $controlClients): bool {
        return $listeners === [] && $peers === [] && $controlClients === [];
    }

    /** @param resource $control */
    private static function eventLoop($control, string $user, string $dir): void {
        $listeners = [];
        $controlClients = [];
        $peers = [];
        $nextGenerationCheck = microtime(true) + 10.0;
        // @phpstan-ignore-next-line The router is a daemon: the loop ends only when the process gets a stop signal.
        while (true) {
            if (microtime(true) >= $nextGenerationCheck) {
                $nextGenerationCheck = microtime(true) + 10.0;
                // #1176: after a version switch, an idle router ends; the next phone connection starts the new code.
                if (self::idleForReplacement($listeners, $peers, $controlClients)
                    && self::runsOldGeneration(__DIR__, ProcessManager::activeGeneration())) {
                    LogService::log('The phone router ends: a newer plugin version is active and no phone is connected. The next phone connection starts it again.', LogService::LOG_INFO, 'CodexRemoteRouter');
                    @fclose($control);
                    @unlink($dir . '/router-control.sock');
                    exit(0);
                }
            }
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
                    if (!$peer['close_after_flush'] && self::workspaceBackendWantsRead($peer, (string)$backendKey)) {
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
            if (isset($peers[$id])) {
                self::expireLookups($peers[$id], $now);
                self::syncWorkspaceBackends((string)$id, $peers);
            }
        }
        self::releaseHeldRequests($peers, $now);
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

    /**
     * True when the event loop must watch a workspace app-server socket for readable bytes.
     * The socket is watched from the moment its connect completes, not only after the route is ready:
     * the WebSocket upgrade answer and the initialize answer arrive on this socket and must be read
     * before the route can become ready. Gating this on `ready` deadlocked every workspace route (#1105).
     */
    public static function workspaceBackendWantsRead(array $peer, string $backendKey): bool {
        $backend = $peer['workspace_backends'][$backendKey] ?? null;
        return is_array($backend) && empty($backend['connecting']) && self::canReadWorkspaceBackend($peer, $backendKey);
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
        $op = is_array($data) ? (string)($data['op'] ?? '') : '';
        if (in_array($op, ['chat_approval_state', 'chat_approval_answer'], true)) {
            $reply = self::handleChatApprovalControl($op, $data, $peers);
            $clients[$id]['out'] = json_encode($reply, JSON_UNESCAPED_SLASHES) . "\n";
            $clients[$id]['reading'] = false;
            return;
        }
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
            (int)$defaults['max_connections'], (int)(CodexRemoteService::deviceLimits($fingerprint)['connections'] ?? $defaults['max_connections_per_device']), $pending)) {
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

    /** Handle a local chat request after rechecking its binding and effective protection. */
    private static function handleChatApprovalControl(string $op, array $data, array &$peers): array {
        $workspaceId = is_string($data['workspaceId'] ?? null) ? $data['workspaceId'] : '';
        $threadId = is_string($data['threadId'] ?? null) ? $data['threadId'] : '';
        $revision = $data['bindingRevision'] ?? null;
        $runtimeEpoch = $data['runtimeEpoch'] ?? null;
        if (preg_match('/^[A-Za-z0-9_.-]{1,128}$/D', $workspaceId) !== 1
            || $threadId === '' || strlen($threadId) > 256 || str_contains($threadId, "\0")
            || !is_int($revision) || $revision < 1 || !is_int($runtimeEpoch) || $runtimeEpoch < 1) {
            return ['status' => 'error', 'message' => 'Refresh the chat before using permission answers.', 'fallbackAction' => 'Open terminal'];
        }

        $binding = (new WorkspaceBindingService())->read($workspaceId, $workspaceId, $threadId, $revision, $runtimeEpoch);
        if (($binding['status'] ?? '') !== 'ok') {
            return ['status' => 'error', 'message' => (string)($binding['reason'] ?? 'The conversation changed. Refresh the chat.'), 'fallbackAction' => 'Open terminal'];
        }
        if (($binding['state'] ?? '') !== 'bound' || ($binding['agent'] ?? '') !== 'codex-cli'
            || ($binding['conversationId'] ?? null) !== $threadId
            || ($binding['bindingRevision'] ?? null) !== $revision
            || ($binding['runtimeEpoch'] ?? null) !== $runtimeEpoch) {
            return ['status' => 'error', 'message' => 'This permission request is no longer linked to this Codex conversation. Open terminal.', 'fallbackAction' => 'Open terminal'];
        }
        if (!self::chatPermissionEnabled($workspaceId)) {
            return $op === 'chat_approval_state'
                ? ['status' => 'ok', 'permissionAnswersEnabled' => false, 'permissionRequests' => [], 'fallbackAction' => 'Open terminal']
                : ['status' => 'error', 'message' => 'Allow permission answers from chat is Off. Open terminal.', 'fallbackAction' => 'Open terminal'];
        }

        if ($op === 'chat_approval_state') {
            $cards = [];
            $seen = [];
            foreach ($peers as $peer) {
                if (!is_array($peer) || empty($peer['workspace_backends'][$workspaceId]['ready'])
                    || ($peer['thread_owners'][$threadId] ?? null) !== $workspaceId
                    || !self::workspaceRouteAvailable($workspaceId)
                    || !self::approvalResponseAllowed($threadId, (array)($peer['thread_cwds'] ?? []),
                        CodexRemoteService::conversationMode(), [CodexRemoteService::class, 'conversationCwdAllowed'])) continue;
                foreach (self::chatApprovalCards((array)($peer['server_requests'] ?? []), $workspaceId, $threadId) as $card) {
                    $identity = (string)($card['requestId'] ?? '');
                    if ($identity === '' || isset($seen[$identity])) continue;
                    $seen[$identity] = true;
                    $cards[] = $card;
                    if (count($cards) >= 10) break 2;
                }
            }
            return ['status' => 'ok', 'permissionAnswersEnabled' => true, 'permissionRequests' => $cards, 'fallbackAction' => null];
        }

        $requestToken = is_string($data['requestId'] ?? null) ? $data['requestId'] : '';
        $decision = is_string($data['decision'] ?? null) ? $data['decision'] : '';
        if (preg_match('/^[a-f0-9]{32}$/D', $requestToken) !== 1
            || !in_array($decision, ['accept', 'decline', 'cancel'], true)) {
            return ['status' => 'error', 'message' => 'That permission answer is not valid. Refresh the chat.', 'fallbackAction' => 'Open terminal'];
        }

        foreach (array_keys($peers) as $peerId) {
            if (empty($peers[$peerId]['workspace_backends'][$workspaceId]['ready'])
                || ($peers[$peerId]['thread_owners'][$threadId] ?? null) !== $workspaceId
                || !self::workspaceRouteAvailable($workspaceId)
                || !self::approvalResponseAllowed($threadId, (array)($peers[$peerId]['thread_cwds'] ?? []),
                    CodexRemoteService::conversationMode(), [CodexRemoteService::class, 'conversationCwdAllowed'])) continue;
            $approval = self::consumeChatApprovalResponse($peers[$peerId]['server_requests'], $requestToken, $workspaceId, $threadId, $decision);
            if ($approval === null) continue;
            $response = json_encode([
                'jsonrpc' => '2.0', 'id' => $approval['backend_id'], 'result' => ['decision' => $decision],
            ], JSON_UNESCAPED_SLASHES) . "\n";
            if (!self::queueBackendResponse((string)$peerId, $workspaceId, $response, $peers)) {
                return ['status' => 'error', 'message' => 'The permission answer could not reach Codex. Open terminal.', 'fallbackAction' => 'Open terminal'];
            }
            self::logPeer($peers[$peerId], 'chat/permissionAnswer', self::safeId($approval['backend_id']), 'chat_approval_answered', $threadId);
            return ['status' => 'ok', 'resolved' => true, 'requestId' => $requestToken];
        }

        return ['status' => 'error', 'message' => 'This permission request is no longer open. Refresh the chat.', 'fallbackAction' => 'Open terminal'];
    }

    private static function chatPermissionEnabled(string $workspaceId): bool {
        try {
            foreach (ConfigService::getWorkspaces()['sessions'] ?? [] as $workspace) {
                if (!is_array($workspace) || (string)($workspace['id'] ?? '') !== $workspaceId) continue;
                $protections = GuardPolicy::effectiveForLaunch($workspace);
                return !empty($protections['permissionAnswers']);
            }
        } catch (\Throwable $error) {
            return false;
        }
        return false;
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
    /** @var array<string,array<string,string>>|null the last answer of eligibleWorkspaceDestinations() and the time that it was made */
    private static ?array $eligibleCache = null;
    private static float $eligibleCacheAt = 0.0;
    /** How long one answer of eligibleWorkspaceDestinations() is reused (seconds). */
    public const ELIGIBLE_CACHE_SECONDS = 1.0;
    /** @var (callable():float)|null test seam: the clock of the cache */
    public static $eligibleClockForTests = null;
    /** @var int how many times the full computation ran (tests count it) */
    public static int $eligibleComputeCount = 0;

    /**
     * #1176 (investigation of 1 Dec 2026): every request and every owner answer asks which workspaces are eligible, and the full
     * computation costs about 0.13 s on prod02 (it asks the process manager about every shared workspace). A phone that opens a
     * conversation sends 40 or more requests at once, so the single router loop spent more than its 10 second lookup deadline on
     * that question, and thread/list timed out (deny_lookup_timeout); the owners' late answers were then dropped. One answer is now
     * reused for one second. A workspace that stops or changes its policy is seen within that second, and a revoked route still
     * closes at the next loop pass after it.
     * @return array<string,array<string,string>>
     */
    private static function eligibleWorkspaceDestinations(): array {
        if (self::$workspaceDestinationsForTests !== null) return self::$workspaceDestinationsForTests;
        $now = self::$eligibleClockForTests !== null ? (self::$eligibleClockForTests)() : microtime(true);
        if (self::$eligibleCache !== null && $now >= self::$eligibleCacheAt && $now - self::$eligibleCacheAt < self::ELIGIBLE_CACHE_SECONDS) {
            return self::$eligibleCache;
        }
        self::$eligibleComputeCount++;
        self::$eligibleCache = self::computeEligibleWorkspaceDestinations();
        self::$eligibleCacheAt = $now;
        return self::$eligibleCache;
    }

    /** Forget the reused answer (a test, or a change that must show at once). */
    public static function forgetEligibleCache(): void {
        self::$eligibleCache = null;
    }

    private static function computeEligibleWorkspaceDestinations(): array {
        $out = [];
        foreach (CodexRemoteService::sharedRunningWorkspaces() as $workspace) {
            $id = (string)($workspace['id'] ?? '');
            $cwd = (string)($workspace['path'] ?? '');
            if ($id === '' || $cwd === '') continue;
            $status = CodexRemoteProcess::workspaceStatus($id);
            $socket = CodexRemoteProcess::workspaceSocket($id);
            if (empty($status['available']) || !CodexRemoteProcess::isWorkspaceSocketEndpoint($socket)) continue;
            // The terminal went local because its arguments no longer match this server's policy: the server keeps the old
            // policy, so the phone is not routed to it (a live phone connection is closed as a revoked share).
            // Round 4: the router also decides by itself. When the pair that the server runs with is not the pair that the
            // workspace's arguments map to now (or cannot be mapped), the route is closed, even if the terminal's mark was not written.
            $recordedPolicy = CodexRemoteProcess::workspacePolicy($id);
            if (CodexRemoteProcess::workspacePolicyBlocked($id) || $recordedPolicy === null || $recordedPolicy !== CodexRemoteService::workspaceMappedPolicy($workspace)) continue;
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
        // #1105: Codex 0.172 reads a params struct from a JSON object only. This choke point decodes a message
        // to a PHP array and encodes it again, so an empty JSON object would come back as "params":[] and the
        // app-server refused it ("invalid length 0, expected struct ThreadLoadedListParams with 2 elements").
        // Every params of this protocol is an object, so an empty one goes out as {}.
        if (array_key_exists('params', $message) && $message['params'] === []) $message['params'] = (object)[];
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
        if (array_key_exists($method, self::LOCAL_EMPTY_ANSWERS)) {
            self::queueClientMessage($p, ['jsonrpc' => '2.0', 'id' => $message['id'], 'result' => self::localEmptyAnswer($method)]);
            self::logPeer($p, $method, self::safeId($message['id']), 'answer_local');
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
            // #1105: Codex 0.172 hydrates the full history on a resume that does not exclude it, and a long thread
            // left the ChatGPT app spinning on "connecting". The app pages with thread/turns/list and
            // thread/items/list right after the resume, so the resume asks for metadata and live state only.
            if (is_array($message['params'] ?? null) && ($message['params']['excludeTurns'] ?? null) !== true) {
                $message['params']['excludeTurns'] = true;
                unset($message['params']['initialTurnsPage']);
                self::logPeer($p, $method, self::safeId($clientRequestId), 'pin_exclude_turns');
            }
            if (self::hasUnsafeThreadOptions($message, $method)) {
                self::queueClientError($p, $clientRequestId, -32602, 'The requested policy or thread source is not allowed.');
                self::logPeer($p, $method, self::safeId($clientRequestId), 'deny_policy');
                return;
            }
        } else {
            // Every method except thread/resume refuses a policy, permission, config, environment, root or plugin field that it was not
            // given (master did this for all of them; round 2 dropped it for all but two). For thread/start and turn/start the owner
            // is not known yet (a lookup may come first): forwardClientRequest() compares the values with the owner's own pair.
            if (!in_array($method, ['thread/start', 'turn/start'], true) && self::hasUnsafeThreadOptions($message, $method)) $message = null;
            if ($message === null) {
                self::queueClientError($p, $clientRequestId, -32602, 'The requested policy or thread source is not allowed.');
                self::logPeer($p, $method, self::safeId($clientRequestId), 'deny_policy');
                return;
            }
        }
        // Round 5: an ALLOW-LIST of params per method. A field that is not on the list (collaborationMode, multiAgentMode,
        // cyberAccessProgram, developerInstructions, baseInstructions, modelProvider, ...) refuses the request with a fixed error.
        // #1105: a collaborationMode is the one exception, and only when it is exactly the owning server's own mode
        // for that thread. The phone may echo it; it may not change the mode or its developer instructions.
        if ($method === 'turn/start' && is_array($message['params'] ?? null) && array_key_exists('collaborationMode', $message['params'])) {
            $modeThreadId = (string)($message['params']['threadId'] ?? '');
            $knownMode = $p['thread_modes'][$modeThreadId] ?? null;
            $difference = self::collaborationModeDifference($knownMode, $message['params']['collaborationMode']);
            if ($difference !== null) {
                self::queueClientError($p, $clientRequestId, -32602, 'The requested policy or thread source is not allowed.');
                // The reason is a fixed word (unknown, shape, mode, instructions); no value is logged.
                self::logPeer($p, $method, self::safeId($clientRequestId), 'deny_collaboration_mode_' . $difference, $modeThreadId);
                return;
            }
            // The owner's own mode goes on, so the server keeps its stored mode and its built-in instructions.
            $message['params']['collaborationMode'] = $knownMode;
        }
        if (self::hasUnknownParams($message, $method)) {
            self::queueClientError($p, $clientRequestId, -32602, 'The request holds a field that is not allowed.');
            self::logPeer($p, $method, self::safeId($clientRequestId), 'deny_param');
            return;
        }
        if (self::hasUnsafeLocalMediaRequest($message)) {
            self::queueClientError($p, $message['id'], -32602, 'Local image and audio files are not available from the phone.');
            self::logPeer($p, $method, self::safeId($message['id']), 'deny_local_media');
            return;
        }
        if ($method === 'thread/start') {
            $cwd = (string)($message['params']['cwd'] ?? '');
            $workspaceId = self::sharedWorkspaceForCwd($cwd);
            if (!self::safeThreadStart($message, CodexRemoteService::conversationMode()) || $workspaceId === null) {
                self::queueClientError($p, $message['id'], -32602, 'The requested shared workspace is not available.');
                self::logPeer($p, $method, self::safeId($message['id']), 'deny_cwd');
                return;
            }
            if (!isset($p['workspace_backends'][$workspaceId]) || empty($p['workspace_backends'][$workspaceId]['ready'])) {
                if (self::holdRequest($p, $message, 'start')) return;
                self::queueClientError($p, $message['id'], -32602, 'The requested shared workspace is not available.');
                self::logPeer($p, $method, self::safeId($message['id']), 'workspace_not_ready');
                return;
            }
            $message['params']['cwd'] = (string)$p['workspace_backends'][$workspaceId]['cwd'];
            self::forwardClientRequest($p, $message, $method, null, $workspaceId);
            return;
        }
        if (in_array($method, ['thread/list', 'thread/search'], true)) {
            // Round 5: never the history server. Each eligible workspace server lists the saved threads of its own folder.
            self::beginListDiscovery($id, $message, $peers);
            return;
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
                // The cached owner is re-checked before every forward: the folder must still be that owner's alone (round 7).
                if (($owner !== 'history' && (empty($p['workspace_backends'][$owner]['ready']) || !self::workspaceRouteAvailable((string)$owner)
                        || !self::cwdIsOwnerFolder((string)($p['thread_cwds'][$threadId] ?? ''), (string)$owner)))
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
        // Round 5: the history server answers only the handshake and the account and model reads. Nothing that names a thread,
        // a folder or a policy goes there; every other method is refused.
        if (!in_array($method, self::HISTORY_METHODS, true)) {
            self::queueClientError($p, $message['id'], -32601, 'Method not found.');
            self::logPeer($p, $method, self::safeId($message['id']), 'deny_history');
            return;
        }
        self::forwardClientRequest($p, $message, $method, $threadId, 'history');
    }

    public static function safeThreadStart(array $message, string $mode): bool {
        $params = is_array($message['params'] ?? null) ? $message['params'] : [];
        $cwd = $params['cwd'] ?? null;
        if (!is_string($cwd) || $cwd === '' || str_contains($cwd, "\0")) return false;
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
        if (self::refuseAtLookupCap($peers[$id], $message)) return;
        self::syncWorkspaceBackends($id, $peers);
        if (!isset($peers[$id])) return;
        $eligible = self::eligibleWorkspaceDestinations();
        $targets = [];
        foreach ((array)$peers[$id]['workspace_backends'] as $workspaceId => $backend) {
            if (!empty($backend['ready']) && self::workspaceRouteAvailable((string)$workspaceId)) $targets[] = (string)$workspaceId;
        }
        if (count($targets) !== count($eligible)) {
            if ($eligible === []) self::denyNoWorkspace($peers[$id], $message, $threadId);
            else {
                if (self::holdRequest($peers[$id], $message, 'routing')) return;
                self::queueClientError($peers[$id], $message['id'], -32001, 'Live workspace routing is not ready.');
                self::logPeer($peers[$id], (string)$message['method'], self::safeId($message['id']), 'workspace_not_ready', $threadId);
            }
            return;
        }
        if ($targets === []) { self::denyNoWorkspace($peers[$id], $message, $threadId); return; }
        $lookupId = self::newBackendId($peers[$id]);
        $peers[$id]['route_discovery'][$lookupId] = ['kind' => 'owner', 'message' => $message, 'client_id' => $message['id'],
            'thread_id' => $threadId, 'remaining' => count($targets), 'claims' => [], 'failed' => false, 'deadline' => self::lookupDeadline($peers[$id])];
        foreach ($targets as $workspaceId) {
            $requestId = self::newBackendId($peers[$id]);
            $peers[$id]['lookup_requests'][self::idKey($requestId)] = ['kind' => 'owner_scan', 'lookup_id' => $lookupId, 'backend_key' => $workspaceId];
            self::queueBackend($peers[$id], $workspaceId, json_encode(['jsonrpc' => '2.0', 'id' => $requestId,
                'method' => 'thread/loaded/list', 'params' => []], JSON_UNESCAPED_SLASHES) . "\n");
        }
    }

    /** A lookup (owner scan, cwd read, list, loaded list, owner confirmation) must be answered by this time: the setup timeout, 10 s when it is off. */    private static function lookupDeadline(array $peer): float {
        $seconds = (int)($peer['limits']['setup_timeout'] ?? 10);
        return microtime(true) + min(self::LOOKUP_DEADLINE_MAX_SECONDS, $seconds > 0 ? $seconds : 10);
    }

    /** No lookup waits longer than this, whatever the setup timeout (round 8). */
    public const LOOKUP_DEADLINE_MAX_SECONDS = 30;
    /** At most this many open lookups (owner scans, cwd reads, lists, loaded lists, confirmations) on one phone connection. */
    public const LOOKUP_CAP = 64;

    /**
     * #1105: a phone request that arrives before the shared-workspace route has finished its handshake is held,
     * not refused. The ChatGPT app opens a conversation immediately after it reconnects and does not retry the
     * first refusal, so it showed "This conversation is not available.". A held request is replayed when every
     * eligible workspace backend is ready, or answered with the fixed text when its deadline expires.
     */
    public const HELD_REQUEST_CAP = 16;

    /** Hold one request until the shared-workspace route is ready. False when the hold list is full. */
    private static function holdRequest(array &$peer, array $message, string $reason): bool {
        $held = (array)($peer['held_requests'] ?? []);
        if (count($held) >= self::HELD_REQUEST_CAP) return false;
        $timeout = (int)($peer['limits']['setup_timeout'] ?? 10);
        $held[] = ['message' => $message, 'reason' => $reason,
            'deadline' => microtime(true) + max(3, min(10, $timeout > 0 ? $timeout : 10))];
        $peer['held_requests'] = $held;
        self::logPeer($peer, (string)($message['method'] ?? ''), self::safeId($message['id'] ?? ''), 'hold_not_ready', $reason);
        return true;
    }

    /** Replay held requests when every eligible workspace route is ready; answer the fixed text at a deadline. */
    public static function releaseHeldRequests(array &$peers, ?float $now = null): void {
        $now ??= microtime(true);
        foreach (array_keys($peers) as $id) {
            if (!isset($peers[$id])) continue;
            $held = (array)($peers[$id]['held_requests'] ?? []);
            if ($held === []) continue;
            if (!is_array($peers[$id]['initialize_params'] ?? null)) { $peers[$id]['held_requests'] = []; continue; }
            $eligible = self::eligibleWorkspaceDestinations();
            $ready = 0;
            foreach ((array)$peers[$id]['workspace_backends'] as $workspaceId => $backend) {
                if (!empty($backend['ready']) && isset($eligible[$workspaceId])) $ready++;
            }
            $allReady = $eligible !== [] && $ready === count($eligible);
            $keep = [];
            foreach ($held as $request) {
                if (!isset($peers[$id])) break;
                if ($allReady) {
                    self::clientMessage((string)$id, (array)$request['message'], $peers);
                    continue;
                }
                if ($now >= (float)$request['deadline']) {
                    $reason = (string)($request['reason'] ?? 'routing');
                    self::queueClientError($peers[$id], $request['message']['id'] ?? null, -32001,
                        $reason === 'discovery' ? 'Live workspace discovery is not ready.' : ($reason === 'start' ? 'The requested shared workspace is not available.' : 'Live workspace routing is not ready.'));
                    self::logPeer($peers[$id], (string)($request['message']['method'] ?? ''), self::safeId($request['message']['id'] ?? ''), 'hold_expired', $reason);
                    continue;
                }
                $keep[] = $request;
            }
            if (isset($peers[$id])) $peers[$id]['held_requests'] = $keep;
        }
    }

    /** Refuse a new lookup at the cap: the fixed text to the phone, true when refused. */
    private static function refuseAtLookupCap(array &$peer, array $message): bool {
        if (!self::lookupCapReached($peer)) return false;
        self::queueClientError($peer, $message['id'], -32001, 'This conversation is not available.');
        self::logPeer($peer, (string)($message['method'] ?? ''), self::safeId($message['id']), 'deny_lookup_cap');
        return true;
    }

    /** True when the connection already holds the most open lookups that it may. A new one is refused with the fixed text. */
    public static function lookupCapReached(array $peer): bool {
        return count((array)($peer['route_discovery'] ?? [])) + count((array)($peer['internal'] ?? [])) + count((array)($peer['lookup_requests'] ?? [])) >= self::LOOKUP_CAP;
    }

    /**
     * Round 7: a server that never answers a lookup must not leave the phone waiting. At the deadline the phone gets the fixed
     * refusal, and the lookup is forgotten, so a late answer is dropped as unmatched.
     */
    public static function expireLookups(array &$peer, ?float $now = null): int {
        $now ??= microtime(true);
        $expired = 0;
        foreach ((array)($peer['route_discovery'] ?? []) as $lookupId => $lookup) {
            if (!isset($lookup['deadline']) || $now < (float)$lookup['deadline']) continue;
            unset($peer['route_discovery'][$lookupId]);
            foreach ((array)($peer['lookup_requests'] ?? []) as $key => $request) {
                if ((string)($request['lookup_id'] ?? '') === (string)$lookupId) unset($peer['lookup_requests'][$key]);
            }
            self::queueClientError($peer, $lookup['client_id'], -32001, 'This conversation is not available.');
            self::logPeer($peer, (string)($lookup['message']['method'] ?? $lookup['method'] ?? ''), self::safeId($lookup['client_id']), 'deny_lookup_timeout');
            $expired++;
        }
        foreach ((array)($peer['internal'] ?? []) as $key => $lookup) {
            if (!isset($lookup['deadline']) || $now < (float)$lookup['deadline']) continue;
            unset($peer['internal'][$key]);
            self::queueClientError($peer, $lookup['client_id'], -32001, 'This conversation is not available.');
            self::logPeer($peer, 'thread/read', self::safeId($lookup['client_id']), 'deny_lookup_timeout');
            $expired++;
        }
        foreach ((array)($peer['lookup_requests'] ?? []) as $key => $request) {
            if (($request['kind'] ?? '') !== 'validate_owner' || !isset($request['deadline']) || $now < (float)$request['deadline']) continue;
            unset($peer['lookup_requests'][$key]);
            self::queueClientError($peer, $request['client_id'], -32001, 'This conversation is not available.');
            self::logPeer($peer, 'thread/read', self::safeId($request['client_id']), 'deny_lookup_timeout');
            $expired++;
        }
        return $expired;
    }

    private static function denyNoWorkspace(array &$peer, array $message, string $threadId): void {
        self::queueClientError($peer, $message['id'], -32001, 'No running shared workspace serves this conversation.');
        self::logPeer($peer, (string)$message['method'], self::safeId($message['id']), 'deny_no_workspace', $threadId);
    }

    /**
     * Round 5: a saved thread that no running server has loaded. The phone is never routed to the history server for it. Any ready
     * eligible workspace server reads the thread (the servers share one Codex home) to learn its cwd; the request then goes to
     * the eligible workspace whose folder equals that cwd, and that server resumes the thread and owns it. No match: refused.
     */
    private static function startWorkspaceThreadRead(string $id, array $message, string $threadId, array &$peers): void {
        if (!isset($peers[$id])) return;
        if (self::refuseAtLookupCap($peers[$id], $message)) return;
        $reader = null;
        foreach ((array)$peers[$id]['workspace_backends'] as $workspaceId => $backend) {
            if (!empty($backend['ready']) && self::workspaceRouteAvailable((string)$workspaceId)) { $reader = (string)$workspaceId; break; }
        }
        if ($reader === null) { self::denyNoWorkspace($peers[$id], $message, $threadId); return; }
        $internalId = self::newBackendId($peers[$id]);
        $peers[$id]['internal'][self::idKey($internalId)] = ['message' => $message, 'client_id' => $message['id'],
            'thread_id' => $threadId, 'backend_key' => $reader, 'deadline' => self::lookupDeadline($peers[$id])];
        self::queueBackend($peers[$id], $reader, json_encode(['jsonrpc' => '2.0', 'id' => $internalId,
            'method' => 'thread/read', 'params' => ['threadId' => $threadId, 'includeTurns' => false]], JSON_UNESCAPED_SLASHES) . "\n");
    }

    /** True when $cwd is the real folder of the eligible workspace $workspaceId: a thread belongs to the folder of its owner only. */
    public static function cwdIsOwnerFolder(string $cwd, string $workspaceId): bool {
        $all = self::eligibleWorkspaceDestinations();
        $dest = $all[$workspaceId] ?? null;
        if ($dest === null || $cwd === '') return false;
        $canonical = CodexRemoteService::canonicalWorkspaceCwd($cwd);
        $folder = CodexRemoteService::canonicalWorkspaceCwd((string)$dest['cwd']);
        if ($canonical === '' || $canonical !== $folder) return false;
        // A folder that two eligible workspaces share has no single owner: refused, like the owner lookup by cwd does.
        foreach ($all as $otherId => $other) {
            if ((string)$otherId !== $workspaceId && CodexRemoteService::canonicalWorkspaceCwd((string)$other['cwd']) === $folder) return false;
        }
        return true;
    }

    /** The ready, eligible workspace whose real folder equals $cwd (a protected one is never eligible). Null when none or two match. */
    public static function eligibleWorkspaceForCwd(string $cwd, array $backends, array $eligible): ?string {
        $canonical = CodexRemoteService::canonicalWorkspaceCwd($cwd);
        if ($canonical === '' || CodexRemoteService::insideProtectedWorkspace($cwd)) return null;
        $match = null;
        foreach ($eligible as $workspaceId => $dest) {
            if (CodexRemoteService::canonicalWorkspaceCwd((string)($dest['cwd'] ?? '')) !== $canonical) continue;
            if (empty($backends[$workspaceId]['ready'])) continue;
            if ($match !== null) return null;
            $match = (string)$workspaceId;
        }
        return $match;
    }

    private static function resolveOwnerLookup(string $id, string $lookupId, array &$peers): void {
        if (!isset($peers[$id]['route_discovery'][$lookupId])) return;
        $lookup = $peers[$id]['route_discovery'][$lookupId];
        unset($peers[$id]['route_discovery'][$lookupId]);
        // Round 7: the scan fails CLOSED. A server whose answer was an error, malformed or only one page of several cannot
        // be trusted to say "not loaded here", so the thread is not routed by its folder.
        if (!empty($lookup['failed'])) {
            self::queueClientError($peers[$id], $lookup['client_id'], -32001, 'This conversation is not available.');
            self::logPeer($peers[$id], (string)$lookup['message']['method'], self::safeId($lookup['client_id']), 'deny_scan_incomplete', (string)$lookup['thread_id']);
            return;
        }
        $owner = self::uniqueThreadOwner((array)$lookup['claims']);
        if (count(array_unique((array)$lookup['claims'])) > 1) {
            $threadId = (string)$lookup['thread_id'];
            $peers[$id]['ambiguous_threads'][$threadId] = true;
            unset($peers[$id]['thread_owners'][$threadId], $peers[$id]['thread_cwds'][$threadId]);
            self::queueClientError($peers[$id], $lookup['client_id'], -32001, 'This conversation has more than one live owner.');
            self::logPeer($peers[$id], (string)$lookup['message']['method'], self::safeId($lookup['client_id']), 'duplicate_owner', $threadId);
            return;
        }
        if ($owner === null) { self::startWorkspaceThreadRead($id, $lookup['message'], (string)$lookup['thread_id'], $peers); return; }
        if (empty($peers[$id]['workspace_backends'][$owner]['ready']) || !self::workspaceRouteAvailable($owner)) {
            self::queueClientError($peers[$id], $lookup['client_id'], -32001, 'This conversation is not available.');
            return;
        }
        $requestId = self::newBackendId($peers[$id]);
        $peers[$id]['lookup_requests'][self::idKey($requestId)] = ['kind' => 'validate_owner', 'backend_key' => $owner,
            'message' => $lookup['message'], 'client_id' => $lookup['client_id'], 'thread_id' => $lookup['thread_id'],
            'deadline' => self::lookupDeadline($peers[$id])];
        self::queueBackend($peers[$id], $owner, json_encode(['jsonrpc' => '2.0', 'id' => $requestId,
            'method' => 'thread/read', 'params' => ['threadId' => $lookup['thread_id'], 'includeTurns' => false]], JSON_UNESCAPED_SLASHES) . "\n");
    }

    private static function beginLoadedDiscovery(string $id, array $message, array &$peers): void {
        if (!isset($peers[$id])) return;
        if (self::refuseAtLookupCap($peers[$id], $message)) return;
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
                if (self::holdRequest($peers[$id], $message, 'discovery')) return;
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
        $peers[$id]['route_discovery'][$lookupId] = ['kind' => 'loaded', 'client_id' => $message['id'], 'remaining' => count($targets), 'ids' => [], 'deadline' => self::lookupDeadline($peers[$id])];
        foreach ($targets as $workspaceId) {
            $requestId = self::newBackendId($peers[$id]);
            $peers[$id]['lookup_requests'][self::idKey($requestId)] = ['kind' => 'loaded_scan', 'lookup_id' => $lookupId, 'backend_key' => $workspaceId];
            self::queueBackend($peers[$id], $workspaceId, json_encode(['jsonrpc' => '2.0', 'id' => $requestId,
                'method' => 'thread/loaded/list', 'params' => []], JSON_UNESCAPED_SLASHES) . "\n");
        }
    }

    /**
     * thread/list and thread/search (round 5): the phone's list is the union of what each eligible workspace server finds in its
     * own folder. The history server is not asked. The answer has no cursor (a cursor of one server means nothing to another).
     */
    private static function beginListDiscovery(string $id, array $message, array &$peers): void {
        if (!isset($peers[$id])) return;
        if (self::refuseAtLookupCap($peers[$id], $message)) return;
        self::syncWorkspaceBackends($id, $peers);
        if (!isset($peers[$id])) return;
        $mode = CodexRemoteService::conversationMode();
        $empty = ['jsonrpc' => '2.0', 'id' => $message['id'], 'result' => ['data' => [], 'nextCursor' => null, 'backwardsCursor' => null]];
        $params = is_array($message['params'] ?? null) ? $message['params'] : [];
        $requested = null;
        if ((string)$message['method'] === 'thread/list' && array_key_exists('cwd', $params) && $params['cwd'] !== null) {
            $list = is_array($params['cwd']) ? $params['cwd'] : [$params['cwd']];
            $requested = [];
            foreach ($list as $item) if (is_string($item) && $item !== '') $requested[CodexRemoteService::canonicalWorkspaceCwd($item)] = true;
        }
        $allowed = [];
        $destinations = self::eligibleWorkspaceDestinations();
        $perFolder = [];
        foreach ($destinations as $dest) $perFolder[(string)$dest['cwd']] = ($perFolder[(string)$dest['cwd']] ?? 0) + 1;
        foreach ($destinations as $workspaceId => $dest) {
            // Two eligible workspaces on one folder: nobody owns it with certainty, so it is not listed (a resume refuses it too).
            if (($perFolder[(string)$dest['cwd']] ?? 0) > 1) continue;
            if (!CodexRemoteService::conversationCwdAllowed((string)$dest['cwd'], $mode)) continue;
            if ($requested !== null && !isset($requested[(string)$dest['cwd']])) continue;
            $allowed[(string)$workspaceId] = $dest;
        }
        if ($allowed === []) { self::queueClientMessage($peers[$id], $empty); return; }
        $targets = [];
        foreach ($allowed as $workspaceId => $dest) {
            if (!empty($peers[$id]['workspace_backends'][$workspaceId]['ready'])) $targets[$workspaceId] = $dest;
        }
        if (count($targets) !== count($allowed)) {
            if (self::holdRequest($peers[$id], $message, 'discovery')) return;
            self::queueClientError($peers[$id], $message['id'], -32001, 'Live workspace discovery is not ready.');
            return;
        }
        $lookupId = self::newBackendId($peers[$id]);
        $peers[$id]['route_discovery'][$lookupId] = ['kind' => 'list', 'client_id' => $message['id'], 'method' => (string)$message['method'],
            'remaining' => count($targets), 'rows' => [], 'limit' => max(0, (int)($params['limit'] ?? 0)), 'deadline' => self::lookupDeadline($peers[$id]),
            // #1173: Codex lists only threads with a first message; a workspace whose only thread is not saved is added from its loaded threads.
            'unsaved' => (string)$message['method'] === 'thread/list' && ($params['archived'] ?? false) !== true && (string)($params['searchTerm'] ?? '') === ''];
        $configured = [];
        foreach (CodexRemoteService::codexWorkspaces() as $w) $configured[(string)($w['id'] ?? '')] = (string)($w['path'] ?? '');
        unset($params['cursor']);
        foreach ($targets as $workspaceId => $dest) {
            $scan = $params;
            if ((string)$message['method'] === 'thread/list') {
                $scan['cwd'] = array_values(array_unique(array_filter([(string)$dest['cwd'], $configured[$workspaceId] ?? ''], static fn($v): bool => $v !== '')));
            }
            $requestId = self::newBackendId($peers[$id]);
            $peers[$id]['lookup_requests'][self::idKey($requestId)] = ['kind' => 'list_scan', 'lookup_id' => $lookupId, 'backend_key' => $workspaceId];
            self::queueBackend($peers[$id], $workspaceId, json_encode(['jsonrpc' => '2.0', 'id' => $requestId,
                'method' => (string)$message['method'], 'params' => $scan], JSON_UNESCAPED_SLASHES) . "\n");
        }
    }

    private static function finishListDiscovery(string $id, string $lookupId, array &$peers): void {
        if (!isset($peers[$id]['route_discovery'][$lookupId])) return;
        $lookup = $peers[$id]['route_discovery'][$lookupId];
        if ((int)$lookup['remaining'] > 0) return;
        unset($peers[$id]['route_discovery'][$lookupId]);
        $rows = array_values((array)$lookup['rows']);
        $stamp = static function ($row) use ($lookup): int {
            $thread = (string)$lookup['method'] === 'thread/search' && is_array($row) ? ($row['thread'] ?? []) : $row;
            return is_array($thread) ? (int)($thread['updatedAt'] ?? $thread['createdAt'] ?? 0) : 0;
        };
        usort($rows, static fn($a, $b): int => $stamp($b) <=> $stamp($a));
        if ((int)$lookup['limit'] > 0) $rows = array_slice($rows, 0, (int)$lookup['limit']);
        self::queueClientMessage($peers[$id], ['jsonrpc' => '2.0', 'id' => $lookup['client_id'],
            'result' => ['data' => $rows, 'nextCursor' => null, 'backwardsCursor' => null]]);
    }

    private static function finishLoadedDiscovery(string $id, string $lookupId, array &$peers): void {
        if (!isset($peers[$id]['route_discovery'][$lookupId])) return;
        $lookup = $peers[$id]['route_discovery'][$lookupId];
        if ((int)$lookup['remaining'] > 0) return;
        unset($peers[$id]['route_discovery'][$lookupId]);
        // Round 8: any server that did not give a full valid page refuses the list, and nothing is saved.
        if (!empty($lookup['failed'])) {
            self::queueClientError($peers[$id], $lookup['client_id'], -32001, 'This conversation is not available.');
            self::logPeer($peers[$id], 'thread/loaded/list', self::safeId($lookup['client_id']), 'deny_scan_incomplete');
            return;
        }
        $ids = [];
        foreach ((array)($lookup['claims'] ?? []) as $threadId => $owners) {
            $threadId = (string)$threadId;
            $passes = (array)$owners;
            $owners = array_keys($passes);
            $existing = $peers[$id]['thread_owners'][$threadId] ?? null;
            // Exactly one claimant that passes the folder checks becomes the owner. Two claimants (whatever their folders), a single
            // claimant that fails the folder checks, or a conflict with a known owner: the thread is ambiguous and nothing is saved.
            if (count($owners) !== 1 || empty($passes[$owners[0]]) || !empty($peers[$id]['ambiguous_threads'][$threadId])
                || ($existing !== null && $existing !== 'history' && $existing !== $owners[0])) {
                $peers[$id]['ambiguous_threads'][$threadId] = true;
                unset($peers[$id]['thread_owners'][$threadId], $peers[$id]['thread_cwds'][$threadId]);
                self::log((string)$peers[$id]['marker'], 'thread/loaded/list', '', 'duplicate_owner', $threadId);
                continue;
            }
            $peers[$id]['thread_cwds'][$threadId] = (string)$lookup['cwds'][$threadId];
            $peers[$id]['thread_owners'][$threadId] = $owners[0];
            $ids[] = $threadId;
        }
        self::queueClientMessage($peers[$id], ['jsonrpc' => '2.0', 'id' => $lookup['client_id'],
            'result' => ['data' => $ids, 'nextCursor' => null, 'backwardsCursor' => null]]);
    }

    private static function forwardClientRequest(array &$peer, array $message, string $method, ?string $threadId, string $backendKey = 'history', array $pendingExtra = []): void {
        $clientId = $message['id'];
        if ($backendKey === 'history' && !in_array($method, self::HISTORY_METHODS, true)) {
            self::queueClientError($peer, $clientId, -32601, 'Method not found.');
            self::logPeer($peer, $method, self::safeId($clientId), 'deny_history');
            return;
        }
        if ($backendKey !== 'history' && in_array($method, ['thread/resume', 'turn/start', 'turn/steer', 'thread/queue/add', 'thread/queue/start', 'thread/queue/update', 'thread/queue/delete', 'thread/queue/reorder'], true)) {
            // Round 7: a second Codex terminal on the folder (shared or local, protected, blocked or sharing off) is a second writer
            // of the same thread files. Only the owner's own terminal may be there, so the phone's write is refused.
            $dest = self::eligibleWorkspaceDestinations()[$backendKey] ?? null;
            if ($dest === null || CodexRemoteService::otherTerminalOnFolder((string)$dest['cwd'], $backendKey)) {
                self::queueClientError($peer, $clientId, -32001, 'This conversation is not available.');
                self::logPeer($peer, $method, self::safeId($clientId), 'deny_other_terminal', $threadId ?? '');
                return;
            }
        }
        // The phone's own cwd text is not passed on (a relative path or a symlink would name another folder to the server): the
        // thread keeps the folder that it was started in (round 7).
        if (in_array($method, ['thread/resume', 'turn/start'], true) && is_array($message['params'] ?? null)) unset($message['params']['cwd']);
        if (in_array($method, ['thread/start', 'turn/start'], true)) {
            // Round 3: the owning workspace server's own recorded policy, or no request. Round 5: the history server never
            // receives a thread, a turn or a policy; a request that would go there is refused.
            if ($backendKey === 'history') {
                self::queueClientError($peer, $clientId, -32601, 'Method not found.');
                self::logPeer($peer, $method, self::safeId($clientId), 'deny_history');
                return;
            }
            $policy = self::$workspacePolicyForTests !== null ? (self::$workspacePolicyForTests)($backendKey) : CodexRemoteProcess::workspacePolicy($backendKey);
            $pinned = self::pinEffectivePolicy($message, $method, $policy);
            if ($pinned === null) {
                self::queueClientError($peer, $clientId, -32602, 'The shared workspace policy is not known, so the request is refused.');
                self::logPeer($peer, $method, self::safeId($clientId), 'deny_policy_unknown');
                return;
            }
            $message = $pinned;
        }
        $backendId = self::newBackendId($peer);
        $message['id'] = $backendId;
        $peer['pending'][self::idKey($backendId)] = ['client_id' => $clientId, 'method' => $method, 'thread_id' => $threadId, 'backend_key' => $backendKey,
            'requested_cwd' => (string)($message['params']['cwd'] ?? '')]
            + ($method === 'thread/resume' && is_array($message['params'] ?? null) ? ['orig_params' => $message['params']] : []) + $pendingExtra;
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
            if ($backendKey !== 'history' && isset($p['internal'][$idKey]) && (string)($p['internal'][$idKey]['backend_key'] ?? '') === $backendKey) {
                // Round 5: the cwd read of a saved thread. The thread goes to the eligible workspace whose folder is its cwd.
                $lookup = $p['internal'][$idKey];
                unset($p['internal'][$idKey]);
                if (array_key_exists('error', $message)) {
                    // A fixed answer: the server's own text can hold a saved-file path or tell whether a thread id exists.
                    self::queueClientError($p, $lookup['client_id'], -32001, 'This conversation is not available.');
                    self::logPeer($p, 'thread/read', self::safeId($lookup['client_id']), 'deny_thread', (string)$lookup['thread_id']);
                    return;
                }
                $thread = $message['result']['thread'] ?? null;
                $cwd = self::responseThreadCwd($message);
                $threadId = (string)$lookup['thread_id'];
                $mode = CodexRemoteService::conversationMode();
                $owner = $cwd === null ? null : self::eligibleWorkspaceForCwd($cwd, (array)$p['workspace_backends'], self::eligibleWorkspaceDestinations());
                // cwdIsOwnerFolder also counts the eligible servers that are not ready: a second workspace on the folder refuses.
                if (!is_array($thread) || (string)($thread['id'] ?? '') !== $threadId || $cwd === null || $owner === null
                    || !self::cwdIsOwnerFolder($cwd, $owner)
                    || !CodexRemoteService::conversationCwdAllowed($cwd, $mode)
                    || !self::threadCwdMatches($lookup['message'], $cwd)) {
                    self::queueClientError($p, $lookup['client_id'], -32001, 'This conversation is not available.');
                    self::logPeer($p, 'thread/read', self::safeId($lookup['client_id']), 'deny_thread', $threadId);
                    return;
                }
                $p['thread_cwds'][$threadId] = $cwd;
                $p['thread_owners'][$threadId] = $owner;
                // The phone's own request (a thread/read that asks for turns, too) goes to the owner; the turn-less lookup answer does not.
                self::forwardClientRequest($p, $lookup['message'], (string)$lookup['message']['method'], $threadId, $owner);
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
            // #1105: remember the collaboration mode that the owning server itself reported, so a later turn can
            // accept only that exact mode from the phone (sameCollaborationMode) and never a changed one.
            if (in_array($method, ['thread/resume', 'thread/start'], true) && is_array($message['result']['collaborationMode'] ?? null)) {
                $modeThreadId = (string)($message['result']['thread']['id'] ?? $threadId ?? '');
                if ($modeThreadId !== '') $p['thread_modes'][$modeThreadId] = $message['result']['collaborationMode'];
            }
            $check = $pending['empty_check'] ?? null;
            if (is_array($check)) {
                // #1173: the verification read of a thread whose list read said "not supported yet". Only a thread without a first
                // user message and without turns gives the phone an empty chat; anything else gives it the owner's own error.
                $thread = $message['result']['thread'] ?? null;
                $ownerOk = $threadId !== null && (($p['thread_owners'][$threadId] ?? null) === $backendKey)
                    && self::approvalResponseAllowed($threadId, $p['thread_cwds'], CodexRemoteService::conversationMode(), [CodexRemoteService::class, 'conversationCwdAllowed']);
                $empty = $ownerOk && !array_key_exists('error', $message) && is_array($thread) && (string)($thread['id'] ?? '') === $threadId
                    && ($thread['preview'] ?? null) === '' && ($thread['turns'] ?? []) === [];
                $orig = (string)$check['method'];
                if (!$empty) {
                    self::logPeer($p, $orig, self::safeId($pending['client_id']), 'check_not_empty_' . ($ownerOk ? (array_key_exists('error', $message) ? 'read_error' : 'has_message') : 'owner'), $threadId ?? '');
                    self::queueClientMessage($p, ['jsonrpc' => '2.0', 'id' => $pending['client_id'], 'error' => $check['error']]);
                    return;
                }
                self::logPeer($p, $orig, self::safeId($pending['client_id']), 'check_empty_new_thread', $threadId ?? '');
                if ($orig === 'thread/resume') {
                    // A paginated thread that is not saved yet cannot list its turns, so a resume that excludes the turns fails. A resume that
                    // includes them saves the thread first (Codex persists it), and for a thread without turns it costs nothing.
                    $params = is_array($check['params'] ?? null) ? $check['params'] : ['threadId' => $threadId];
                    $params['excludeTurns'] = false;
                    unset($params['initialTurnsPage']);
                    self::forwardClientRequest($p, ['jsonrpc' => '2.0', 'id' => $pending['client_id'], 'method' => 'thread/resume', 'params' => $params],
                        'thread/resume', $threadId, $backendKey, ['full_resume_retry' => true]);
                    return;
                }
                if ($orig !== 'thread/read') {
                    self::queueClientMessage($p, ['jsonrpc' => '2.0', 'id' => $pending['client_id'], 'result' => self::emptyConversationAnswer($orig)]);
                    self::logPeer($p, $orig, self::safeId($pending['client_id']), 'answer_empty_new_thread', $threadId);
                    return;
                }
                // thread/read: the read without turns is the answer (its turns are empty); it goes through the normal checks below.
            } elseif (array_key_exists('error', $message)) {
                // #1173: the owner's error, as a fixed word (code and a message that holds only words), so the log shows what a phone saw.
                self::logPeer($p, $method, self::safeId($pending['client_id']), 'owner_error_' . self::errorWord($message['error']), $threadId ?? '');
                // #1173: a new conversation has no saved file until its first message. Answer the phone's reads of it as an empty chat.
                if ($threadId !== null && is_array($message['error']) && self::isNoRolloutError($method, $message['error'], $threadId)) {
                    if ($method === 'thread/read') {
                        if (empty($pending['no_rollout_retry'])) {
                            // The read without turns works for a new thread and holds no turns, so the phone gets the thread itself.
                            self::forwardClientRequest($p, ['jsonrpc' => '2.0', 'id' => $pending['client_id'], 'method' => 'thread/read',
                                'params' => ['threadId' => $threadId, 'includeTurns' => false]], 'thread/read', $threadId, $backendKey, ['no_rollout_retry' => true]);
                            return;
                        }
                    } else {
                        self::queueClientMessage($p, ['jsonrpc' => '2.0', 'id' => $pending['client_id'], 'result' => self::emptyConversationAnswer($method)]);
                        self::logPeer($p, $method, self::safeId($pending['client_id']), 'answer_empty_new_thread', $threadId);
                        return;
                    }
                }
                // #1173: Codex 0.172 answers -32601 "... is not supported yet" for a paginated thread that is not saved yet (its first
                // message is missing). The text names no thread, so the router first checks that the thread has no first message.
                if ($threadId !== null && is_array($message['error']) && empty($pending['full_resume_retry']) && self::isNotSavedYetError($method, $message['error'], $threadId)) {
                    self::logPeer($p, $method, self::safeId($pending['client_id']), 'check_not_saved_yet', $threadId);
                    self::forwardClientRequest($p, ['jsonrpc' => '2.0', 'id' => $pending['client_id'], 'method' => 'thread/read',
                        'params' => ['threadId' => $threadId, 'includeTurns' => false]], 'thread/read', $threadId, $backendKey,
                        ['empty_check' => ['method' => $method, 'error' => $message['error'], 'params' => $pending['orig_params'] ?? null]]);
                    return;
                }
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
                    || !self::cwdIsOwnerFolder($cwd, $backendKey)
                    || ($p['thread_cwds'][$threadId] ?? null) !== $cwd
                    || ($p['thread_owners'][$threadId] ?? null) !== $backendKey) {
                    self::queueClientError($p, $pending['client_id'], -32001, 'This conversation is not available.');
                    self::logPeer($p, $method, self::safeId($pending['client_id']), 'deny_thread', (string)$threadId);
                    return;
                }
            }
            // thread/list and thread/search never become a pending request: beginListDiscovery() answers them (round 5).
            if (in_array($method, ['thread/list', 'thread/search'], true)) {
                self::queueClientError($p, $pending['client_id'], -32001, 'This conversation is not available.');
                return;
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
                    || $backendKey === 'history' || !self::workspaceRouteAvailable($backendKey)) {
                    self::logPeer($p, $method, '', 'drop_unknown_thread', $threadId);
                    return;
                }
                // A second server that announces a known thread makes it ambiguous (refused from now on). That is decided
                // BEFORE the folder rule, so a late duplicate is not just dropped (round 7).
                $existingOwner = $p['thread_owners'][$threadId] ?? null;
                if ($existingOwner !== null && $existingOwner !== 'history' && $existingOwner !== $backendKey) {
                    $p['ambiguous_threads'][$threadId] = true;
                    unset($p['thread_owners'][$threadId], $p['thread_cwds'][$threadId]);
                    self::logPeer($p, $method, '', 'duplicate_owner', $threadId);
                    return;
                }
                if (!self::cwdIsOwnerFolder($cwd, $backendKey)) {
                    self::logPeer($p, $method, '', 'drop_unknown_thread', $threadId);
                    return;
                }
                // Round 8: a first announcement from one server makes the folder known, not the owner (like a list row). The first
                // phone write on the thread runs the fail-closed owner scan over every eligible server. The announcement itself is
                // delivered; the live events of the thread follow once the owner is verified.
                $p['thread_cwds'][$threadId] = $cwd;
                if (($p['thread_owners'][$threadId] ?? null) === null) {
                    self::queueClientMessage($p, $message);
                    return;
                }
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
        $approval = ['backend_id' => $backendId, 'backend_key' => $backendKey,
            'thread_id' => $threadId, 'decision_owner' => 'terminal'];
        $chat = self::chatApprovalDetails($message);
        if ($chat !== null) {
            try {
                $approval['chat_token'] = bin2hex(random_bytes(16));
                $approval['chat'] = $chat;
            } catch (\Throwable $error) {
                // The terminal route stays available if a chat token cannot be made.
            }
        }
        $p['server_requests'][self::idKey($clientId)] = $approval;
        self::queueClientMessage($p, $message);
        self::logPeer($p, $method, self::safeId($backendId), 'approval_forward', $threadId ?? '');
    }

    private static function handleLookupResponse(string $id, array $lookupRequest, array $message, array &$peers): void {
        if (!isset($peers[$id])) return;
        $p =& $peers[$id];
        $lookupId = (string)($lookupRequest['lookup_id'] ?? '');
        $kind = (string)($lookupRequest['kind'] ?? '');
        if ($kind === 'list_scan') {
            if (isset($p['route_discovery'][$lookupId])) {
                $workspaceId = (string)$lookupRequest['backend_key'];
                $dest = self::eligibleWorkspaceDestinations()[$workspaceId] ?? null;
                $method = (string)$p['route_discovery'][$lookupId]['method'];
                $mode = CodexRemoteService::conversationMode();
                if (!array_key_exists('error', $message) && $dest !== null && is_array($message['result']['data'] ?? null)) {
                    $folderCache = [];    // one realpath and one protection check for each distinct cwd in this answer
                    $allowedCache = [];
                    foreach ($message['result']['data'] as $row) {
                        $thread = $method === 'thread/search' ? (is_array($row) ? ($row['thread'] ?? null) : null) : $row;
                        if (!is_array($thread)) continue;
                        $threadId = (string)($thread['id'] ?? '');
                        $cwd = (string)($thread['cwd'] ?? '');
                        // Only a thread in this workspace's own folder is listed, and only while the folder is allowed. The row
                        // makes the folder known, not the owner: the live-owner check (thread/loaded/list on every eligible
                        // server) still runs before the first request on the thread (review round 6, item 1).
                        if ($threadId === '' || $cwd === '' || ($folderCache[$cwd] ??= CodexRemoteService::canonicalWorkspaceCwd($cwd)) !== (string)$dest['cwd']
                            || !($allowedCache[$cwd] ??= CodexRemoteService::conversationCwdAllowed($cwd, $mode))) continue;
                        $p['thread_cwds'][$threadId] = $cwd;
                        $p['route_discovery'][$lookupId]['rows'][$threadId] = $row;
                    }
                }
                if (!empty($p['route_discovery'][$lookupId]['unsaved']) && !array_key_exists('error', $message) && $dest !== null) {
                    $requestId = self::newBackendId($p);
                    $p['lookup_requests'][self::idKey($requestId)] = ['kind' => 'list_loaded', 'lookup_id' => $lookupId, 'backend_key' => $workspaceId];
                    self::queueBackend($p, $workspaceId, json_encode(['jsonrpc' => '2.0', 'id' => $requestId, 'method' => 'thread/loaded/list', 'params' => new \stdClass()], JSON_UNESCAPED_SLASHES) . "\n");
                    $p['route_discovery'][$lookupId]['remaining']++;
                }
                $p['route_discovery'][$lookupId]['remaining']--;
                self::finishListDiscovery($id, $lookupId, $peers);
            }
            return;
        }
        if ($kind === 'list_loaded') {
            // The loaded threads of one workspace server: each one that the saved list did not hold is read without turns.
            if (!isset($p['route_discovery'][$lookupId])) return;
            $ids = [];
            $result = $message['result'] ?? null;
            if (!array_key_exists('error', $message) && is_array($result) && is_array($result['data'] ?? null)) {
                $room = self::LOOKUP_CAP - (count((array)($p['route_discovery'] ?? [])) + count((array)($p['internal'] ?? [])) + count((array)($p['lookup_requests'] ?? [])));
                foreach (self::loadedThreadIds($message) as $threadId) {
                    if (isset($p['route_discovery'][$lookupId]['rows'][$threadId]) || count($ids) >= max(0, $room)) continue;
                    $ids[] = $threadId;
                }
            }
            $p['route_discovery'][$lookupId]['remaining'] += count($ids) - 1;
            foreach ($ids as $threadId) {
                $requestId = self::newBackendId($p);
                $p['lookup_requests'][self::idKey($requestId)] = ['kind' => 'list_loaded_item', 'lookup_id' => $lookupId,
                    'backend_key' => (string)$lookupRequest['backend_key'], 'thread_id' => $threadId];
                self::queueBackend($p, (string)$lookupRequest['backend_key'], json_encode(['jsonrpc' => '2.0', 'id' => $requestId,
                    'method' => 'thread/read', 'params' => ['threadId' => $threadId, 'includeTurns' => false]], JSON_UNESCAPED_SLASHES) . "\n");
            }
            self::finishListDiscovery($id, $lookupId, $peers);
            return;
        }
        if ($kind === 'list_loaded_item') {
            if (!isset($p['route_discovery'][$lookupId])) return;
            $threadId = (string)$lookupRequest['thread_id'];
            $thread = $message['result']['thread'] ?? null;
            $dest = self::eligibleWorkspaceDestinations()[(string)$lookupRequest['backend_key']] ?? null;
            $cwd = is_array($thread) ? (string)($thread['cwd'] ?? '') : '';
            // Only a thread without a first message and without turns (that is why the saved list lacks it), in this server's own
            // folder, while the folder is allowed. Anything else stays out of the list, as before.
            if (!array_key_exists('error', $message) && $dest !== null && is_array($thread) && (string)($thread['id'] ?? '') === $threadId
                && ($thread['preview'] ?? null) === '' && ($thread['turns'] ?? []) === [] && $cwd !== ''
                && CodexRemoteService::canonicalWorkspaceCwd($cwd) === (string)$dest['cwd']
                && CodexRemoteService::conversationCwdAllowed($cwd, CodexRemoteService::conversationMode())) {
                $p['thread_cwds'][$threadId] = $cwd;
                $p['route_discovery'][$lookupId]['rows'][$threadId] = $thread;
            }
            $p['route_discovery'][$lookupId]['remaining']--;
            self::finishListDiscovery($id, $lookupId, $peers);
            return;
        }
        if ($kind === 'owner_scan') {
            if (isset($p['route_discovery'][$lookupId])) {
                $result = $message['result'] ?? null;
                if (array_key_exists('error', $message) || !is_array($result) || !is_array($result['data'] ?? null)
                    || ($result['nextCursor'] ?? null) !== null) {
                    $p['route_discovery'][$lookupId]['failed'] = true;   // an error, no data array or a partial page: not an answer
                } elseif (in_array((string)$p['route_discovery'][$lookupId]['thread_id'], self::loadedThreadIds($message), true)) {
                    $p['route_discovery'][$lookupId]['claims'][] = (string)$lookupRequest['backend_key'];
                }
            }
            if (isset($p['route_discovery'][$lookupId])) {
                $p['route_discovery'][$lookupId]['remaining']--;
                if ($p['route_discovery'][$lookupId]['remaining'] <= 0) self::resolveOwnerLookup($id, $lookupId, $peers);
            }
            return;
        }
        if ($kind === 'loaded_scan') {
            if (!isset($p['route_discovery'][$lookupId])) return;
            // Round 8: fails closed. An error, a malformed result or a partial page (non-null nextCursor) is not an answer: the whole
            // list is refused and no owner is saved.
            $result = $message['result'] ?? null;
            if (array_key_exists('error', $message) || !is_array($result) || !is_array($result['data'] ?? null) || ($result['nextCursor'] ?? null) !== null) {
                $p['route_discovery'][$lookupId]['failed'] = true;
                $threadIds = [];
            } else {
                $threadIds = self::loadedThreadIds($message);
                // Round 9: the per-thread reads count against the cap too. Too many loaded threads fail the scan.
                $room = self::LOOKUP_CAP - (count((array)($p['route_discovery'] ?? [])) + count((array)($p['internal'] ?? [])) + count((array)($p['lookup_requests'] ?? [])));
                if (count($threadIds) > max(0, $room)) {
                    $p['route_discovery'][$lookupId]['failed'] = true;
                    $threadIds = [];
                }
            }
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
                if (array_key_exists('error', $message) || !is_array($thread) || (string)($thread['id'] ?? '') !== $threadId || $cwd === null) {
                    $p['route_discovery'][$lookupId]['failed'] = true;   // a loaded thread that cannot be read is not a full answer
                } elseif (!self::workspaceRouteAvailable($owner)) {
                    $p['route_discovery'][$lookupId]['failed'] = true;   // the server stopped being eligible during the scan
                } else {
                    // Round 9: EVERY server that has the thread loaded is a claimant, whatever its folder. The claim stays inside
                    // the lookup, with the result of the folder checks; nothing is saved until every server has answered in full.
                    $passes = CodexRemoteService::conversationCwdAllowed($cwd, CodexRemoteService::conversationMode()) && self::cwdIsOwnerFolder($cwd, $owner);
                    $p['route_discovery'][$lookupId]['claims'][$threadId][$owner] = $passes;
                    if ($passes) $p['route_discovery'][$lookupId]['cwds'][$threadId] = $cwd;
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
                || $cwd === null || !CodexRemoteService::conversationCwdAllowed($cwd, $mode) || !self::workspaceRouteAvailable($owner)
                || !self::cwdIsOwnerFolder($cwd, $owner)) {
                self::queueClientError($p, $lookupRequest['client_id'], -32001, 'This conversation is not available.');
                self::logPeer($p, 'thread/read', self::safeId($lookupRequest['client_id']), 'deny_thread', $threadId);
                return;
            }
            $request = $lookupRequest['message'];
            if (!self::threadCwdMatches($request, $cwd)) {
                self::queueClientError($p, $lookupRequest['client_id'], -32001, 'This conversation is not available.');
                self::logPeer($p, 'thread/read', self::safeId($lookupRequest['client_id']), 'deny_thread', $threadId);
                return;
            }
            $p['thread_cwds'][$threadId] = $cwd;
            $p['thread_owners'][$threadId] = $owner;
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
    /**
     * #1173: does this owner error say "the thread exists but has no saved conversation yet"? Codex 0.171 and 0.172
     * (app-server request_processors/thread_processor.rs) answer a read of a new thread with a JSON-RPC invalid-request
     * error (-32600) whose text is one of two fixed forms; thread/attachment/list answers invalid-params (-32602) with
     * "thread not found: <id>". The match is exact for the thread that the phone asked about. Any other error is a real one.
     * @param array<string,mixed> $error
     */
    public static function isNoRolloutError(string $method, array $error, string $threadId): bool {
        $code = $error['code'] ?? null;
        $text = $error['message'] ?? null;
        if (!is_int($code) || !is_string($text) || $threadId === '') return false;
        $id = strtolower($threadId);
        $text = strtolower($text);
        $noRollout = 'no rollout found for thread id ' . $id;
        $notMaterialized = 'thread ' . $id . ' is not materialized yet; ';
        switch ($method) {
            case 'thread/read':
                return $code === -32600 && $text === $notMaterialized . 'includeturns is unavailable before first user message';
            case 'thread/turns/list':
                return $code === -32600 && ($text === $noRollout || $text === $notMaterialized . 'thread/turns/list is unavailable before first user message');
            case 'thread/items/list':
                return $code === -32600 && $text === $noRollout;
            case 'thread/attachment/list':
                return $code === -32602 && $text === 'thread not found: ' . $id;
        }
        return false;
    }

    /**
     * #1173: the owner's "not saved yet" answer for a paginated thread that has no first message (captured on prod02 with Codex 0.172.0):
     * JSON-RPC -32601 with the thread store's own text. It names no thread, so the caller must check the thread before it
     * trusts it (a read without turns shows an empty preview and no turns).
     * @param array<string,mixed> $error
     */
    /** A fixed word for an owner error: its code and its words (no ids, no paths, no numbers), or "other" when it holds anything else. */
    public static function errorWord($error): string {
        if (!is_array($error)) return 'none';
        $code = is_int($error['code'] ?? null) ? (string)$error['code'] : 'x';
        $text = is_string($error['message'] ?? null) ? preg_replace('/[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}/i', 'ID', $error['message']) : '';
        if ($text === '' || preg_match('/^[A-Za-z_\/ ;.\-]{1,90}$/D', $text) !== 1) return str_replace('-', 'm', $code) . '_other';
        return str_replace('-', 'm', $code) . '_' . trim(preg_replace('/[^a-z]+/', '_', strtolower($text)), '_');
    }

    public static function isNotSavedYetError(string $method, array $error, ?string $threadId = null): bool {
        if (!is_string($error['message'] ?? null)) return false;
        $text = $error['message'];
        // Shape A (a thread that is loaded but has no saved file): a resume says "no rollout found" for exactly this thread.
        if (($error['code'] ?? null) === -32600) {
            return $method === 'thread/resume' && $threadId !== null && $threadId !== '' && strtolower($text) === 'no rollout found for thread id ' . strtolower($threadId);
        }
        if (($error['code'] ?? null) !== -32601) return false;
        return match ($method) {
            'thread/read', 'thread/turns/list', 'thread/resume' => $text === 'list_turns is not supported yet',
            'thread/items/list' => $text === 'thread/items/list is not supported yet',
            default => false,
        };
    }

    /** #1173: the success answer for a list read of a conversation without turns. thread/read is answered by a read without turns instead. */
    public static function emptyConversationAnswer(string $method): array {
        if ($method === 'thread/attachment/list') return ['data' => [], 'nextCursor' => null];
        return ['data' => [], 'nextCursor' => null, 'backwardsCursor' => null];
    }

    /** The empty answer of a start-up read (#1105). An empty map is a JSON object, not an array. */
    public static function localEmptyAnswer(string $method): array {
        $answer = self::LOCAL_EMPTY_ANSWERS[$method] ?? [];
        foreach ($answer as $key => $value) {
            if ($value === [] && in_array($key, ['config', 'origins'], true)) $answer[$key] = new \stdClass();
        }
        return $answer;
    }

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
        $allowedMethods = array_merge(self::CLIENT_REQUESTS, array_keys(self::LOCAL_EMPTY_ANSWERS), self::CLIENT_NOTIFICATIONS, self::SERVER_NOTIFICATIONS, self::SERVER_REQUESTS);
        // #1178: a refused method is logged by name when the name is words and slashes only (at most 64 characters), so a refusal can be traced.
        if (!in_array($method, $allowedMethods, true)) {
            $method = ($outcome === 'deny_method' && strlen($method) <= 64 && preg_match('/^[A-Za-z]+(\/[A-Za-z]+)*$/D', $method) === 1) ? $method : '';
        }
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
