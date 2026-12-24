<?php
/**
 * <module_context>
 *     <name>SecretRequestService</name>
 *     <description>An agent asks the person for a secret (docs/specs/SECRET_REQUEST.md, #1284). The agent calls
 *     the tool aicli_request_secret (or the verb request-secret). The plugin keeps the request (never a value), shows
 *     it in the Activity tray and in the Notebook of the workspace, and only a person answers it. A person saves the
 *     value into the workspace secrets (SecretService, the existing workspace tier), lets one request use its saved
 *     workspace or shared-vault value, declines, confirms a removal or keeps the secret. The plugin never restarts the agent for a secret: the agent uses a saved value at once through
 *     `admin-agent.php secret-env self -- command` (SecretEnvCommand), and the value is in its environment at its next
 *     start.</description>
 *     <dependencies>SecretService, EnvService, ActivityService, NotebookService, AgentRelayService, WorkspaceOverrides,
 *     FeatureSwitches, FileLock, AtomicWriteService, SpawnService, QuotaDetectionService (the provider of a model).</dependencies>
 *     <constraints>A value passes through fill() only. It is never stored in a request, never logged, never put in a
 *     notice, a tray entry or a Notebook card. fill, useSaved, decline, confirmRemove, keep and refresh are for a
 *     person: an agent actor is refused. An agent may only request and cancel its own request. A request has no end date and no
 *     limit; it stays open until it is answered or cancelled.</constraints>
 * </module_context>
 */

namespace AICliAgents\Services;

final class SecretRequestService {

    /** The agent tool and the tag of the Activity entry. */
    public const TOOL = 'aicli_request_secret';
    /** The plugin sends its notices to the agent under this Relay sender. */
    public const NOTICE_SENDER = 'aicli-plugin';
    public const NAME_PATTERN = '/^[A-Z][A-Z0-9_]{1,63}$/D';
    public const PURPOSES = ['create', 'refresh', 'remove'];
    public const REASON_MAX = 300;
    public const HOWTO_MAX = 1000;
    /** One limit for the service and the dialog: the same as the store (EnvService::VALUE_MAX). */
    public const VALUE_MAX = EnvService::VALUE_MAX;
    /** A closed request stays in the file for the history; at most this many. */
    private const KEEP_CLOSED = 100;

    /** Test seam: replaces the Relay notice. fn(string $workspaceId, string $text): void. @var callable|null */
    public static $notifier = null;
    /** Test seam: replaces the Notebook card writer. fn(string $event, array $record): void. @var callable|null */
    public static $cardWriter = null;

    // ------------------------------------------------------------------ the words (pure, pinned by tests)

    public static function refusalText(): string {
        return 'This workspace may not ask for secrets. A person can allow it in the workspace dialog.';
    }

    public static function goneText(): string {
        return 'This workspace no longer exists. Decline the request.';
    }

    public static function tooLongText(): string {
        return 'The value is too long. A secret can have at most ' . self::VALUE_MAX . ' characters.';
    }

    public static function lineBreakText(): string {
        return 'The value has a line break inside it. A secret must be one line. Remove the line break and try again.';
    }

    public static function requestSentText(): string {
        return 'Request sent. The person sees it in the Activity tray. You get a Relay notice when they answer. Do not ask for the value in chat.';
    }

    public static function headline(string $workspaceName, string $name, string $purpose): string {
        if ($purpose === 'refresh') return "$workspaceName asks for a new value: $name";
        if ($purpose === 'remove') return "$workspaceName no longer needs $name";
        return "$workspaceName asks for a secret";
    }

    public static function savedText(string $workspaceName, string $name, string $purpose): string {
        return $purpose === 'refresh'
            ? "$name has a new value in $workspaceName. The agent can use it now."
            : "$name is saved for $workspaceName. The agent can use it now.";
    }

    public static function declinedText(string $workspaceName, string $name): string {
        return "You declined the request for $name from $workspaceName.";
    }

    public static function removedText(string $workspaceName, string $name): string {
        return "$name is removed from $workspaceName. Delete the token at the provider too.";
    }

    public static function keptText(string $workspaceName, string $name): string {
        return "You kept $name in $workspaceName.";
    }

    public static function cancelledText(string $workspaceName, string $name): string {
        return "$workspaceName cancelled its request for $name.";
    }

    /**
     * The notice to the agent after a save. It names the command, never the value. The person agreed that the agent can
     * read this value. $later is true for a workspace with a hidden view: the view holds a copy that is made at start.
     */
    public static function savedNotice(string $name, string $purpose, bool $later = false): string {
        $use = $later
            ? 'It is usable after the next start of this workspace, with: $AICLI_ADMIN_COMMAND secret-env self -- <your command>.'
            : 'Use it now with: $AICLI_ADMIN_COMMAND secret-env self -- <your command>. Check it with one read-only call.';
        $lead = $purpose === 'refresh' ? "$name has a new value." : "$name is saved.";
        return "$lead You can read it: the person agreed. $use";
    }

    public static function declinedNotice(string $name): string {
        return "The person declined your request for $name. Continue without it, or tell the person in chat what you cannot do without it. Do not ask for the value in chat.";
    }

    public static function removedNotice(string $name): string {
        return "$name is removed.";
    }

    public static function keptNotice(string $name): string {
        return "The person kept $name.";
    }

    // ------------------------------------------------------------------ settings

    /**
     * May the agent in this workspace ask for secrets? The override of the workspace (on or off) decides. Without
     * one, the server default decides (secret_request_enabled, on unless a person turned it off).
     * @param array<string,mixed> $record a saved workspace record
     * @param array<string,mixed>|null $config
     */
    public static function allowedFor(array $record, ?array $config = null, int $depth = 0): bool {
        $over = (string)(WorkspaceOverrides::of($record)['secretRequest'] ?? 'default');
        $self = $over === 'on' ? true : ($over === 'off' ? false : FeatureSwitches::enabled('secret_request', $config));
        if (!$self) return false;
        // A helper can edit its own record, so an override of On in it counts only while its parent may ask too: a helper
        // can never have more than its parent. (Its own Off always counts.)
        $parentId = (string)($record['spawn']['parent'] ?? '');
        if ($parentId !== '' && $depth < 5) {
            $parent = SpawnService::findRecord($parentId);
            if ($parent !== null && !self::allowedFor($parent, $config, $depth + 1)) return false;
        }
        return true;
    }

    // ------------------------------------------------------------------ files

    /**
     * #1323: the requests (no values) live at the top of the flash folder. They stay after a restart of the server, and a
     * hidden view mounts that folder read-only, so a helper cannot write, change or remove a request.
     */
    public static function requestsPath(): string { return SecretPaths::flashRoot() . '/secret-requests.json'; }
    /** #1323: a helper in its view writes signed submissions here (the flash data folder); the host takes them in. */
    public static function outboxDir(): string { return SecretPaths::flashData('secret-requests') . '/outbox'; }
    /**
     * #1323: the request key of each workspace (host, root only). Every view start binds a folder with only the own key over
     * this folder (ShfsView), so in a view the folder shows one key: the workspace's own.
     */
    public static function requestKeyDir(): string { return SecretPaths::stateRoot() . '/secret-request-keys'; }
    private const SUBMISSION_MAX_BYTES = 16384;
    private const INTAKE_MAX = 50;
    /** A submission older than this (seconds) is a replay. */
    private const SUBMISSION_MAX_AGE = 600;
    /** The most open requests that one asker may have at a time (a flood stops here). */
    public const OPEN_MAX_PER_ASKER = 10;
    /** The request arguments that a submission carries; the host builds the record from them again. */
    private const ARG_KEYS = ['name', 'reason', 'how_to', 'how_to_refresh', 'how_to_remove', 'read_only', 'purpose', 'workspace'];
    private static bool $inIntake = false;
    /** The names that an agent may use with secret-env, for each workspace (no values). Top level of the flash folder: a hidden view cannot write it. */
    public static function usablePath(): string { return SecretPaths::flashRoot() . '/secret-usable.json'; }
    private static function howToLockPath(): string { return SecretPaths::stateRoot() . '/secret-howto.lock'; }
    private static function lockPath(): string { return SecretPaths::stateRoot() . '/secret-requests.lock'; }
    public static function howToPath(): string { return SecretPaths::flashRoot() . '/secret-howto.json'; }

    /** @return array<string,array<string,mixed>> */
    private static function readAll(): array {
        $raw = @file_get_contents(self::requestsPath());
        $d = is_string($raw) ? json_decode($raw, true) : null;
        return is_array($d['requests'] ?? null) ? $d['requests'] : [];
    }

    /** @param array<string,array<string,mixed>> $all */
    private static function writeAll(array $all): bool {
        $closed = array_filter($all, static fn($r) => (string)($r['state'] ?? 'open') !== 'open');
        if (count($closed) > self::KEEP_CLOSED) {
            uasort($closed, static fn($a, $b) => (int)($a['answeredAt'] ?? 0) <=> (int)($b['answeredAt'] ?? 0));
            foreach (array_slice(array_keys($closed), 0, count($closed) - self::KEEP_CLOSED) as $old) unset($all[$old]);
        }
        $dir = dirname(self::requestsPath());
        if (!is_dir($dir)) @mkdir($dir, 0755, true);
        ConfigService::refuseLiveStateInTests(self::requestsPath());
        return AtomicWriteService::writeJson(self::requestsPath(), ['requests' => $all]);
    }

    /**
     * Read, change and write the request file under one lock. $fn gets the map and returns the new map or null for no change.
     * @return bool false when the lock stayed busy or the write failed
     */
    private static function mutate(callable $fn): bool {
        $busy = false;
        $ok = false;
        FileLock::run(self::lockPath(), 5.0, static function () use ($fn, &$ok) {
            $next = $fn(self::readAll());
            $ok = $next === null ? true : self::writeAll($next);
        }, $busy);
        return !$busy && $ok;
    }

    /** @return array<string,mixed>|null */
    public static function get(string $id): ?array {
        self::intake();
        $r = self::readAll()[$id] ?? null;
        return is_array($r) ? $r : null;
    }

    /** @return list<array<string,mixed>> the open requests, oldest first, optionally of one workspace */
    public static function listOpen(string $workspaceId = ''): array {
        self::intake();
        $out = [];
        foreach (self::readAll() as $r) {
            if (!is_array($r) || (string)($r['state'] ?? 'open') !== 'open') continue;
            if ($workspaceId !== '' && (string)($r['workspaceId'] ?? '') !== $workspaceId) continue;
            $out[] = $r;
        }
        usort($out, static fn($a, $b) => (int)($a['askedAt'] ?? 0) <=> (int)($b['askedAt'] ?? 0));
        return $out;
    }

    // ------------------------------------------------------------------ the steps kept beside each secret (R12)

    /**
     * The steps of one workspace: NAME => {create, refresh, remove, writtenAt, askedByAgent}. Never a value.
     * @return array<string,array<string,mixed>>
     */
    public static function howToFor(string $workspaceId): array {
        $raw = @file_get_contents(self::howToPath());
        $d = is_string($raw) ? json_decode($raw, true) : null;
        $ws = is_array($d[$workspaceId] ?? null) ? $d[$workspaceId] : [];
        $out = [];
        foreach ($ws as $name => $row) if (is_array($row) && preg_match(self::NAME_PATTERN, (string)$name) === 1) $out[(string)$name] = $row;
        return $out;
    }

    /** @param array<string,string> $steps create/refresh/remove, only the ones the agent wrote */
    private static function saveHowTo(string $workspaceId, string $name, array $steps, ?int $askedAt = null): void {
        $busy = false;
        FileLock::run(self::howToLockPath(), 5.0, static function () use ($workspaceId, $name, $steps, $askedAt) { self::saveHowToLocked($workspaceId, $name, $steps, $askedAt); }, $busy);
    }

    private static function saveHowToLocked(string $workspaceId, string $name, array $steps, ?int $askedAt): void {
        try {
            if (!SecretPaths::flashTopWritable()) return;
            $raw = @file_get_contents(self::howToPath());
            $d = is_string($raw) ? json_decode($raw, true) : null;
            if (!is_array($d)) $d = [];
            $row = is_array($d[$workspaceId][$name] ?? null) ? $d[$workspaceId][$name] : [];
            $changed = false;
            foreach (['create', 'refresh', 'remove'] as $k) {
                if (isset($steps[$k]) && $steps[$k] !== '') { $row[$k] = $steps[$k]; $changed = true; }
            }
            if ($askedAt !== null) { $row['askedByAgent'] = true; $row['askedAt'] = $askedAt; }
            if ($changed) $row['writtenAt'] = time();
            if (!$changed && $askedAt === null) return;
            $d[$workspaceId][$name] = $row;
            AtomicWriteService::writeJson(self::howToPath(), $d);
        } catch (\Throwable $e) {
            LogService::log('Secret request: the steps of ' . $name . ' were not saved.', LogService::LOG_WARN, 'SecretRequestService');
        }
    }

    public static function forgetHowTo(string $workspaceId, string $name): void {
        $busy = false;
        FileLock::run(self::howToLockPath(), 5.0, static function () use ($workspaceId, $name) { self::forgetHowToLocked($workspaceId, $name); }, $busy);
    }

    private static function forgetHowToLocked(string $workspaceId, string $name): void {
        try {
            $raw = @file_get_contents(self::howToPath());
            $d = is_string($raw) ? json_decode($raw, true) : null;
            if (!is_array($d) || !isset($d[$workspaceId][$name])) return;
            unset($d[$workspaceId][$name]);
            if ($d[$workspaceId] === []) unset($d[$workspaceId]);
            AtomicWriteService::writeJson(self::howToPath(), $d);
        } catch (\Throwable $e) { /* best effort */ }
    }

    // ------------------------------------------------------------------ the agent side

    /**
     * Create a request, or return the open one with the same name. The agent never gives a value.
     * @param array<string,mixed> $args name, reason, how_to, how_to_refresh, how_to_remove, read_only, purpose, workspace
     * @return array<string,mixed> ['status'=>'ok','requestId','message'] or ['error'=>sentence]
     */
    public static function request(array $args, string $callerId): array {
        return self::requestAs($args, $callerId, '');
    }

    /**
     * The checks and the record of a request. $fixedId is set only by the host intake of a signed submission: the host builds
     * the record from the signed arguments again, so the name, agent and workspace name that the person sees are the host's.
     * @param array<string,mixed> $args
     * @return array<string,mixed>
     */
    private static function requestAs(array $args, string $callerId, string $fixedId): array {
        try {
            if ($callerId === '') return ['error' => 'Call this from inside a workspace. A request needs a workspace to answer to.'];
            $caller = SpawnService::findRecord($callerId);
            if ($caller === null) return ['error' => "This session ('$callerId') is not a known workspace."];

            $targetId = trim((string)($args['workspace'] ?? ''));
            if ($targetId === '' || $targetId === $callerId) {
                $targetId = $callerId;
                $target = $caller;
            } else {
                $target = SpawnService::findRecord($targetId);
                if ($target === null) return ['error' => "There is no workspace with id '$targetId'."];
                if ((string)($target['spawn']['parent'] ?? '') !== $callerId) {
                    return ['error' => 'An agent can ask for a secret for its own workspace, or for a sub-agent that it started. A helper can ask only for itself.'];
                }
            }
            if (!self::allowedFor($target)) return ['error' => self::refusalText()];

            $name = trim((string)($args['name'] ?? ''));
            if (preg_match(self::NAME_PATTERN, $name) !== 1) {
                return ['error' => 'The name must be an environment variable name: capital letters, digits and underscores, 2 to 64 characters, starting with a letter. Example: HA_READONLY_TOKEN.'];
            }
            if (EnvService::isReservedKey($name) || EnvService::isLoaderKey($name)) return ['error' => "$name is a name that the plugin or the shell keeps for itself. Choose another name."];

            $purpose = trim((string)($args['purpose'] ?? 'create'));
            if ($purpose === '') $purpose = 'create';
            if (!in_array($purpose, self::PURPOSES, true)) return ['error' => 'purpose must be create, refresh or remove.'];

            $reason = self::cleanText((string)($args['reason'] ?? ''), self::REASON_MAX);
            if ($reason === '') return ['error' => 'Give a reason in one sentence: why you need this secret.'];

            $steps = [];
            $howTo = $args['how_to'] ?? '';
            if (is_array($howTo)) {
                foreach (['create', 'refresh', 'remove'] as $k) $steps[$k] = self::cleanText((string)($howTo[$k] ?? ''), self::HOWTO_MAX);
            } else {
                $steps['create'] = self::cleanText((string)$howTo, self::HOWTO_MAX);
            }
            foreach (['refresh', 'remove'] as $k) {
                if (isset($args['how_to_' . $k])) $steps[$k] = self::cleanText((string)$args['how_to_' . $k], self::HOWTO_MAX);
            }
            $steps = array_filter($steps, static fn($v) => $v !== '');

            $exists = array_key_exists($name, SecretService::getWorkspaceSecrets((string)($target['path'] ?? ''), (string)($target['agentId'] ?? '')));
            if ($purpose === 'remove' && !$exists) return ['error' => "$name is not saved in this workspace. There is nothing to remove."];

            $record = [
                'id' => $fixedId !== '' ? $fixedId : 'sr_' . bin2hex(random_bytes(6)),
                'workspaceId' => $targetId,
                'workspaceName' => (string)($target['name'] ?? $targetId),
                'agentId' => (string)($target['agentId'] ?? ''),
                'askedBy' => $callerId,
                'name' => $name,
                'purpose' => $purpose,
                'reason' => $reason,
                'readOnly' => !empty($args['read_only']) && filter_var($args['read_only'], FILTER_VALIDATE_BOOLEAN),
                'replaces' => $exists,
                'state' => 'open',
                'askedAt' => time(),
                'answeredAt' => null,
                'opId' => '',
                'noteId' => '',
            ];
            $record['opId'] = 'secret_' . $record['id'];
            // #1323: in a hidden view the flash root is read-only. The view signs a submission with its own request key, and
            // the host takes it in at its next read of the requests.
            if ($fixedId === '' && !SecretPaths::flashTopWritable()) return self::submitRequest($args, (string)$record['id'], $callerId);
            return self::admit($record, $steps);
        } catch (\Throwable $e) {
            LogService::log('Secret request failed: ' . $e->getMessage(), LogService::LOG_ERROR, 'SecretRequestService');
            return ['error' => 'The request could not be made.'];
        }
    }


    /**
     * Save a checked request in the store under the lock, then write its tray entry, card and steps (host only).
     * @param array<string,mixed> $record
     * @param array<string,string> $steps
     * @return array<string,mixed>
     */
    private static function admit(array $record, array $steps): array {
        $targetId = (string)$record['workspaceId'];
        $name = (string)$record['name'];
        // The check for an open request of the same name and the write are one step under the lock (two calls at once make one request).
        $dupId = '';
        $superseded = [];
        $refused = '';
        if (!self::mutate(static function (array $all) use ($record, &$dupId, &$superseded, &$refused): ?array {
            // #1323: an id is used once. A submission that reuses the id of a request (open or answered) is refused, so a helper
            // cannot replace or reopen another request.
            if (isset($all[$record['id']])) { $refused = 'used_id'; return null; }
            $openByAsker = 0;
            foreach ($all as $o) if (is_array($o) && (string)($o['state'] ?? '') === 'open' && (string)($o['askedBy'] ?? '') === (string)$record['askedBy']) $openByAsker++;
            foreach ($all as $oid => $o) {
                if ((string)($o['state'] ?? '') !== 'open' || (string)$o['workspaceId'] !== $record['workspaceId'] || (string)$o['name'] !== $record['name']) continue;
                if ((string)$o['purpose'] === $record['purpose']) { $dupId = (string)$oid; return null; }
                // A new purpose for the same name replaces the older open request.
                $all[$oid]['state'] = 'cancelled';
                $all[$oid]['answeredAt'] = time();
                $superseded[] = $all[$oid];
            }
            if ($dupId === '' && $openByAsker >= self::OPEN_MAX_PER_ASKER) { $refused = 'too_many'; return null; }
            $all[$record['id']] = $record;
            return $all;
        })) {
            return ['error' => 'The request could not be saved. Try again in a moment.'];
        }
        if ($refused === 'used_id') return ['error' => 'This request id is used already.', 'refused' => 'used_id'];
        if ($refused === 'too_many') return ['error' => 'You have ' . self::OPEN_MAX_PER_ASKER . ' open secret requests. Wait for the person to answer them, or cancel one.', 'refused' => 'too_many'];
        if ($dupId !== '') {
            if ($steps !== []) self::saveHowTo($targetId, $name, $steps);
            return ['status' => 'ok', 'requestId' => $dupId, 'duplicate' => true, 'message' => 'This request is open already. ' . self::requestSentText()];
        }
        foreach ($superseded as $old) self::afterClose($old, 'cancelled', null, null);
        if ($steps !== []) self::saveHowTo($targetId, $name, $steps);
        self::saveHowTo($targetId, $name, [], (int)$record['askedAt']);
        self::publishTray($record);
        self::writeCard('open', $record);
        return ['status' => 'ok', 'requestId' => $record['id'], 'message' => self::requestSentText()];
    }

    /** The agent cancels its own open request (or the parent cancels the request of its sub-agent). */
    public static function cancel(string $id, string $callerId): array {
        $r = self::get($id);
        if ($r === null || (string)$r['state'] !== 'open') return ['error' => 'There is no open request with this id.'];
        $mine = (string)$r['askedBy'] === $callerId && $callerId !== '';
        if (!$mine) return ['error' => 'An agent can cancel only its own request.'];
        if (!SecretPaths::flashTopWritable()) return self::submitCancel($id, $callerId);
        self::closeRecord($id, 'cancelled', null);
        return ['status' => 'ok', 'message' => 'The request is cancelled.'];
    }

    // ------------------------------------------------------------------ #1323: request keys, submissions and the intake

    /**
     * The request key of a workspace (32 bytes), from the host key folder. $create makes it when it is missing (host only).
     * In a view the folder holds only the workspace's own key (ShfsView::prepareRequestKeyBind).
     */
    public static function requestKey(string $workspaceId, bool $create = false): ?string {
        if (preg_match('/^[A-Za-z0-9_-]{1,64}$/D', $workspaceId) !== 1) return null;
        $dir = self::requestKeyDir();
        $path = $dir . '/' . $workspaceId . '.key';
        if (is_file($path) && !is_link($path) && !is_link($dir)) {
            $k = (string)@file_get_contents($path);
            if (strlen($k) === 32) return $k;
        }
        if (!$create || is_link($dir)) return null;
        if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) return null;
        @chmod($dir, 0700);
        ConfigService::refuseLiveStateInTests($path);
        $key = random_bytes(32);
        $tmp = $path . '.' . bin2hex(random_bytes(4));
        $old = umask(0077);
        try { $ok = @file_put_contents($tmp, $key) === 32; } finally { umask($old); }
        if (!$ok || !@rename($tmp, $path)) { @unlink($tmp); return null; }
        @chmod($path, 0600);
        return $key;
    }

    /** @param mixed $v @return mixed */
    private static function canonical($v) {
        if (!is_array($v)) return $v;
        if (array_is_list($v)) return array_map([self::class, 'canonical'], $v);
        ksort($v);
        foreach ($v as $k => $x) $v[$k] = self::canonical($x);
        return $v;
    }

    /**
     * The signature of a submission body: {id, askedBy, at, args} for a request, {requestId, askedBy, at} for a cancel.
     * @param array<string,mixed> $body
     */
    public static function signSubmission(string $kind, array $body, string $key): string {
        $text = json_encode(self::canonical(['kind' => $kind, 'body' => $body]), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        return hash_hmac('sha256', (string)$text, $key);
    }

    /** @param array<string,mixed> $doc */
    private static function writeSubmission(string $kind, string $requestId, array $doc): bool {
        $dir = self::outboxDir();
        if (is_link($dir) || is_link(dirname($dir))) return false;
        if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) return false;
        $file = $dir . '/' . $kind . '_' . $requestId . '_' . bin2hex(random_bytes(4)) . '.json';
        ConfigService::refuseLiveStateInTests($file);
        return AtomicWriteService::writeJson($file, $doc);
    }

    /** @param array<string,mixed> $args @return array<string,mixed> only the known request arguments */
    private static function submittedArgs(array $args): array {
        return array_intersect_key($args, array_flip(self::ARG_KEYS));
    }

    /**
     * In a view: write the checked request as a submission signed with the view's own key. The host builds the record again.
     * @param array<string,mixed> $args
     * @return array<string,mixed>
     */
    private static function submitRequest(array $args, string $id, string $callerId): array {
        $key = self::requestKey($callerId, false);
        if ($key === null) return ['error' => 'The request could not be signed in this workspace. Restart the workspace, then ask again.'];
        $body = ['id' => $id, 'askedBy' => $callerId, 'at' => time(), 'args' => self::submittedArgs($args)];
        $doc = ['kind' => 'request', 'body' => $body, 'sig' => self::signSubmission('request', $body, $key)];
        if (!self::writeSubmission('request', $id, $doc)) return ['error' => 'The request could not be saved. Try again in a moment.'];
        return ['status' => 'ok', 'requestId' => $id, 'message' => self::requestSentText()];
    }

    /** @return array<string,mixed> */
    private static function submitCancel(string $id, string $callerId): array {
        $key = self::requestKey($callerId, false);
        if ($key === null) return ['error' => 'The cancel could not be signed in this workspace. Restart the workspace, then try again.'];
        $body = ['requestId' => $id, 'askedBy' => $callerId, 'at' => time()];
        $doc = ['kind' => 'cancel', 'body' => $body, 'sig' => self::signSubmission('cancel', $body, $key)];
        if (!self::writeSubmission('cancel', $id, $doc)) return ['error' => 'The cancel could not be saved. Try again in a moment.'];
        return ['status' => 'ok', 'message' => 'The request is cancelled.'];
    }

    /**
     * Take the signed submissions of the outbox in (host only). Each file is first claimed by a rename, so two host readers
     * never take the same file. A submission counts only with a valid, fresh signature by the key of the workspace that asked;
     * the host then runs the same checks as a request on the host and builds the record itself. Any other file is removed and
     * logged with its reason. Also retires the old request file of the flash data folder once.
     */
    public static function intake(): void {
        if (self::$inIntake || !SecretPaths::flashTopWritable()) return;
        self::$inIntake = true;
        try {
            self::retireLegacyStore();
            $dir = self::outboxDir();
            if (!is_dir($dir) || is_link($dir) || is_link(dirname($dir))) return;
            $h = @opendir($dir);
            if ($h === false) return;
            $names = [];
            while (($n = readdir($h)) !== false && count($names) < self::INTAKE_MAX * 4) {
                if ($n !== '.' && $n !== '..') $names[] = $n;
            }
            closedir($h);
            sort($names);
            $taken = 0;
            foreach ($names as $n) {
                $file = $dir . '/' . $n;
                if (strpos($n, '.taking-') !== false) {
                    // A claim of a reader that stopped: remove it after ten minutes.
                    $st = @lstat($file);
                    if (!is_array($st) || time() - (int)$st['mtime'] > self::SUBMISSION_MAX_AGE) @unlink($file);
                    continue;
                }
                if (preg_match('/^(request|cancel)_sr_[0-9a-f]{12}_[0-9a-f]{8}\.json$/D', $n) !== 1) {
                    @unlink($file);
                    LogService::log('Secret request: a file that is not a submission was removed from the outbox: ' . substr($n, 0, 80), LogService::LOG_WARN, 'SecretRequestService');
                    continue;
                }
                if ($taken >= self::INTAKE_MAX) break;
                $claim = $file . '.taking-' . bin2hex(random_bytes(4));
                if (!@rename($file, $claim)) continue; // another reader has it
                $taken++;
                $why = self::takeIn($claim);
                @unlink($claim);
                if ($why !== null) {
                    LogService::log('Secret request: a submission was refused (' . $why . '): ' . $n, LogService::LOG_WARN, 'SecretRequestService');
                }
            }
        } finally {
            self::$inIntake = false;
        }
    }

    /**
     * #1323: the request file of the flash data folder (before this fix) is never read: a helper could write it. Once, on the
     * host, its open requests are closed in the Activity tray (so no tray entry stays that cannot be answered), the count is
     * logged, and the file is renamed. Its records are not taken over.
     * #1454: the flash move also put the host store itself there (`data/secret-requests.json`); that file is retired the same way.
     */
    private static function retireLegacyStore(): void {
        self::retireStoreFile(SecretPaths::flashDataRoot() . '/secret-requests/requests.json');
        self::retireStoreFile(SecretPaths::flashDataRoot() . '/' . basename(self::requestsPath()));
    }

    private static function retireStoreFile(string $old): void {
        if (!is_file($old) || is_link($old)) return;
        $raw = @file_get_contents($old);
        $d = is_string($raw) ? json_decode($raw, true) : null;
        $open = 0;
        $known = self::readAll(); // a helper can write the data folder: its file must not close the card of a real request
        foreach ((is_array($d['requests'] ?? null) ? $d['requests'] : []) as $id => $r) {
            if (!is_array($r) || (string)($r['state'] ?? '') !== 'open' || preg_match('/^sr_[0-9a-f]{12}$/D', (string)$id) !== 1 || isset($known[$id])) continue;
            $open++;
            self::closeLostCard((string)$id);
        }
        ConfigService::refuseLiveStateInTests($old);
        @rename($old, $old . '.retired-' . date('Ymd-His'));
        LogService::log("Secret request: the old request file was retired; $open open request(s) were closed. The agents can ask again.", LogService::LOG_INFO, 'SecretRequestService');
    }

    /** #1454: close the Activity card of a request that the store does not know. @return bool true when an open card was closed */
    private static function closeLostCard(string $id): bool {
        if (preg_match('/^sr_[0-9a-f]{12}$/D', $id) !== 1) return false;
        try {
            $e = ActivityService::get('secret_' . $id);
            if (!is_array($e) || (string)($e['status'] ?? '') !== ActivityService::STATUS_PENDING_APPROVAL) return false;
            ActivityService::update('secret_' . $id, ['status' => 'done', 'progress' => 100, 'error' => null,
                'step' => 'The plugin no longer has this request, so it is closed. The agent can ask again.',
                'meta' => ['kind' => 'notice', 'secretState' => 'cancelled']]);
            return true;
        } catch (\Throwable $e) { return false; /* the tray entry may be gone */ }
    }

    /** @return string|null null when the submission was taken in, else the reason of the refusal */
    private static function takeIn(string $file): ?string {
        $h = @fopen($file, 'rb');
        if ($h === false) return 'not readable';
        try {
            $st = @fstat($h);
            if (!is_array($st) || ($st['mode'] & 0170000) !== 0100000) return 'not a plain file';
            if ((int)$st['size'] > self::SUBMISSION_MAX_BYTES) return 'too large';
            $raw = stream_get_contents($h, self::SUBMISSION_MAX_BYTES + 1);
        } finally { fclose($h); }
        $doc = is_string($raw) ? json_decode($raw, true) : null;
        if (!is_array($doc) || !is_array($doc['body'] ?? null)) return 'not a submission';
        $kind = (string)($doc['kind'] ?? '');
        $body = $doc['body'];
        $by = (string)($body['askedBy'] ?? '');
        $key = self::requestKey($by, false);
        if ($key === null || !in_array($kind, ['request', 'cancel'], true)
            || !hash_equals(self::signSubmission($kind, $body, $key), (string)($doc['sig'] ?? ''))) return 'bad signature';
        $age = time() - (int)($body['at'] ?? 0);
        if ($age > self::SUBMISSION_MAX_AGE || $age < -60) return 'too old';
        if ($kind === 'request') {
            $id = (string)($body['id'] ?? '');
            if (preg_match('/^sr_[0-9a-f]{12}$/D', $id) !== 1 || !is_array($body['args'] ?? null)) return 'bad fields';
            $out = self::requestAs(self::submittedArgs($body['args']), $by, $id);
            if (isset($out['error'])) return 'refused: ' . (string)$out['error'];
            if (!empty($out['duplicate'])) return null;
            return null;
        }
        $rid = (string)($body['requestId'] ?? '');
        $r = self::readAll()[$rid] ?? null;
        if (!is_array($r) || (string)($r['state'] ?? '') !== 'open') return null;
        if ((string)($r['askedBy'] ?? '') !== $by) return 'not the asker';
        self::closeRecord($rid, 'cancelled', null);
        return null;
    }

    // ------------------------------------------------------------------ the person side

    private static function actorIsAgent(): bool {
        try { return (string)(EventActor::current()['type'] ?? '') === 'agent'; } catch (\Throwable $e) { return false; }
    }

    private static function agentRefusal(): array {
        return ['status' => 'error', 'error' => 'agent_cannot_answer', 'message' => 'Only a person answers a secret request.'];
    }

    /**
     * What the dialog shows. Never a value.
     * @return array<string,mixed>
     */
    public static function view(string $id): array {
        $r = self::get($id);
        if ($r === null || !self::relationOk($r)) return ['status' => 'error', 'error' => 'not_found', 'message' => 'This request is not known. It may be old, or another window answered it.'];
        $howTo = self::howToFor((string)$r['workspaceId'])[(string)$r['name']] ?? [];
        $ws = SpawnService::findRecord((string)$r['workspaceId']);
        $source = self::savedSourceForRecord($r, $ws);
        $agentName = (string)($r['agentId'] ?? '');
        try { $agentName = (string)(AgentRegistry::getRegistry()[$agentName]['name'] ?? $agentName); } catch (\Throwable $e) { /* keep the id */ }
        return ['status' => 'ok', 'request' => [
            'id' => (string)$r['id'], 'workspaceId' => (string)$r['workspaceId'], 'workspaceName' => (string)$r['workspaceName'],
            'agentId' => (string)$r['agentId'], 'agentName' => $agentName,
            'name' => (string)$r['name'], 'purpose' => (string)$r['purpose'], 'reason' => (string)$r['reason'],
            'readOnly' => !empty($r['readOnly']), 'replaces' => !empty($r['replaces']),
            'state' => (string)$r['state'], 'askedAt' => (int)$r['askedAt'], 'answeredAt' => $r['answeredAt'] === null ? null : (int)$r['answeredAt'],
            'howTo' => ['create' => (string)($howTo['create'] ?? ''), 'refresh' => (string)($howTo['refresh'] ?? ''), 'remove' => (string)($howTo['remove'] ?? '')],
            'howToWrittenAt' => (int)($howTo['writtenAt'] ?? 0),
            'allowed' => $ws !== null && self::allowedFor($ws),
            'workspaceExists' => $ws !== null,
            'savedValueSource' => $source,
            'otherProvider' => $ws !== null ? self::otherProvider($ws) : null,
        ]];
    }

    /** Find the source of one saved value without returning the value itself. Only open, answerable requests qualify. */
    public static function savedValueSource(string $id): ?string {
        $r = self::get($id);
        if ($r === null || !self::relationOk($r)) return null;
        return self::savedSourceForRecord($r, SpawnService::findRecord((string)($r['workspaceId'] ?? '')));
    }

    /** @param array<string,mixed> $r @param array<string,mixed>|null $ws */
    private static function savedSourceForRecord(array $r, ?array $ws): ?string {
        if ((string)($r['state'] ?? '') !== 'open' || (string)($r['purpose'] ?? '') !== 'create' || $ws === null || !self::allowedFor($ws)) return null;
        return self::savedSourceForWorkspace($ws, (string)($r['name'] ?? ''));
    }

    /** A workspace value takes precedence over the shared vault. This returns a source label only, never a value. @param array<string,mixed> $ws */
    private static function savedSourceForWorkspace(array $ws, string $name): ?string {
        if (preg_match(self::NAME_PATTERN, $name) !== 1 || EnvService::isReservedKey($name) || EnvService::isLoaderKey($name) || SecretService::isInternalKey($name)) return null;
        $own = SecretService::getWorkspaceSecrets((string)($ws['path'] ?? ''), (string)($ws['agentId'] ?? ''));
        if (isset($own[$name]) && (string)$own[$name] !== '') return 'workspace';
        $vault = SecretService::getAgentFacingSecrets();
        if (isset($vault[$name]) && (string)$vault[$name] !== '') return 'vault';
        return null;
    }

    /** The steps of every secret of one workspace for the secrets list (R12). */
    public static function howToView(string $workspaceId): array {
        $ws = SpawnService::findRecord($workspaceId);
        if ($ws === null) return ['status' => 'error', 'error' => 'not_found', 'message' => 'This workspace is not known.'];
        $items = [];
        foreach (self::howToFor($workspaceId) as $name => $row) {
            $items[$name] = [
                'create' => (string)($row['create'] ?? ''), 'refresh' => (string)($row['refresh'] ?? ''), 'remove' => (string)($row['remove'] ?? ''),
                'writtenAt' => (int)($row['writtenAt'] ?? 0), 'askedByAgent' => !empty($row['askedByAgent']), 'askedAt' => (int)($row['askedAt'] ?? 0),
            ];
        }
        return ['status' => 'ok', 'workspaceName' => (string)($ws['name'] ?? $workspaceId), 'items' => $items,
            'usable' => self::usableNames($workspaceId), 'otherProvider' => self::otherProvider($ws)];
    }

    /**
     * A request file lives where a helper can write (the flash data folder). A request counts only when the workspace that
     * asked is the workspace itself or its parent, so an edited record cannot send a value to another workspace.
     * @param array<string,mixed> $r
     */
    private static function relationOk(array $r): bool {
        $ws = SpawnService::findRecord((string)($r['workspaceId'] ?? ''));
        $by = (string)($r['askedBy'] ?? '');
        if ($ws === null) return true; // the workspace is gone: the dialog says so
        if ($by === '') return false;
        if ($by === (string)$r['workspaceId']) return true;
        // The parent that asked for its sub-agent: the asker must exist and must be the parent of this workspace.
        return SpawnService::findRecord($by) !== null && (string)($ws['spawn']['parent'] ?? '') === $by;
    }

    // ------------------------------------------------------------------ the secrets that an agent may use (John, 11 Dec 2026)

    /** @return array<string,list<string>> workspace id => names (no values) */
    private static function readUsable(): array {
        $raw = @file_get_contents(self::usablePath());
        $d = is_string($raw) ? json_decode($raw, true) : null;
        return is_array($d) ? $d : [];
    }

    /** The names that a person agreed the agent may read and use with secret-env. */
    public static function usableNames(string $workspaceId): array {
        $out = [];
        foreach ((array)(self::readUsable()[$workspaceId] ?? []) as $n) if (is_string($n) && preg_match(self::NAME_PATTERN, $n) === 1) $out[$n] = true;
        return array_keys($out);
    }

    private static function changeUsable(string $workspaceId, callable $fn): bool {
        if ($workspaceId === '' || !SecretPaths::flashTopWritable()) return false;
        $ok = false;
        $busy = false;
        FileLock::run(self::lockPath() . '.usable', 5.0, static function () use ($workspaceId, $fn, &$ok) {
            $all = self::readUsable();
            $list = array_values(array_filter((array)($all[$workspaceId] ?? []), 'is_string'));
            $next = array_values(array_unique($fn($list)));
            sort($next);
            if ($next === []) unset($all[$workspaceId]); else $all[$workspaceId] = $next;
            ConfigService::refuseLiveStateInTests(self::usablePath());
            $ok = AtomicWriteService::writeJson(self::usablePath(), $all);
        }, $busy);
        return !$busy && $ok;
    }

    public static function markUsable(string $workspaceId, string $name): bool {
        return self::changeUsable($workspaceId, static fn(array $l): array => array_merge($l, [$name]));
    }

    public static function unmarkUsable(string $workspaceId, string $name): bool {
        return self::changeUsable($workspaceId, static fn(array $l): array => array_values(array_diff($l, [$name])));
    }

    /** Keep only the names that still have a value. Called after a save of the workspace secrets. @param list<string> $existing */
    public static function pruneUsable(string $workspaceId, array $existing): void {
        $gone = array_values(array_diff(self::usableNames($workspaceId), $existing));
        $ws = SpawnService::findRecord($workspaceId);
        $own = $ws !== null ? (GuardRecordStore::read($workspaceId)['secretOwn'] ?? []) : [];
        foreach (array_diff($own, $existing) as $n) $gone[] = $n;
        foreach (array_unique($gone) as $n) self::dropName($workspaceId, (string)$n);
    }

    /**
     * The person's switch "Agent may use this now" for one saved secret. A person turns it on or off. An agent can only
     * turn it off. Each change is written to the activity log of the workspace (never the value).
     * @return array<string,mixed>
     */
    public static function setUsable(string $workspaceId, string $name, bool $on): array {
        $agent = self::actorIsAgent();
        if ($agent && $on) return ['status' => 'error', 'error' => 'agent_cannot_allow', 'message' => 'Only a person can let an agent use a secret.'];
        if (preg_match(self::NAME_PATTERN, $name) !== 1) return ['status' => 'error', 'error' => 'bad_name', 'message' => 'The name of the secret is not valid.'];
        $ws = SpawnService::findRecord($workspaceId);
        if ($ws === null) return ['status' => 'error', 'error' => 'not_found', 'message' => 'This workspace no longer exists.'];
        if ($on && self::savedSourceForWorkspace($ws, $name) === null) {
            return ['status' => 'error', 'error' => 'no_secret', 'message' => "$name has no value in this workspace."];
        }
        $was = in_array($name, self::usableNames($workspaceId), true);
        // Off ALWAYS revokes the own list, even when the visible list says Off already (a list that was reset or damaged).
        $ownRevoked = $on ? true : self::revokeOwn($ws, $name);
        if (!$ownRevoked) {
            return ['status' => 'error', 'error' => 'save_failed', 'message' => "The choice was not saved: the protection record of this workspace could not be written, so $name may still be usable by the agent after its next start. Try again."];
        }
        if ($was === $on) return ['status' => 'ok', 'usable' => $on, 'later' => false, 'message' => $on ? '' : self::revokedText($name, (string)($ws['name'] ?? $workspaceId))];
        if (!($on ? self::markUsable($workspaceId, $name) : self::unmarkUsable($workspaceId, $name))) {
            // On Off the own list was revoked already (the safe order): say so, so that the screen matches what the plugin holds.
            return ['status' => 'error', 'error' => 'save_failed', 'message' => $on
                ? 'The choice was not saved. Try again.'
                : "The agent can no longer use $name after its next start, but the list on this screen could not be updated. Reload the page and check the switch."];
        }
        $later = false;
        if ($on) $later = self::grantFiltered($ws, $name);
        try {
            EventLedger::append('secret.usable.changed', ['workspaceId' => $workspaceId],
                $on ? 'Agent may use ' . $name . ' now: On for ' . (string)($ws['name'] ?? $workspaceId) : self::revokedText($name, (string)($ws['name'] ?? $workspaceId)),
                ['workspaceId' => $workspaceId, 'secret' => $name, 'to' => $on ? 'on' : 'off', 'by' => $agent ? 'agent' : 'person']);
        } catch (\Throwable $e) { /* the log line below is the record */ }
        LogService::log("Secret $name of workspace " . (string)($ws['name'] ?? $workspaceId) . ' is now ' . ($on ? 'usable' : 'not usable') . ' by the agent (' . ($agent ? 'agent' : 'person') . ').', LogService::LOG_INFO, 'SecretRequestService');
        return ['status' => 'ok', 'usable' => $on, 'later' => $later, 'message' => $on ? '' : self::revokedText($name, (string)($ws['name'] ?? $workspaceId))];
    }

    /** A person lets one open request use its saved value. The name comes from the request, never from the caller. */
    public static function useSaved(string $id): array {
        if (self::actorIsAgent()) return self::agentRefusal();
        $r = self::get($id);
        if ($r === null || (string)($r['state'] ?? '') !== 'open' || !self::relationOk($r)) return self::closedError();
        if ((string)($r['purpose'] ?? '') === 'remove') return ['status' => 'error', 'error' => 'wrong_purpose', 'message' => 'This request asks to remove the secret. Use Remove, or Keep it.'];
        // A refresh asks for a NEW value: the saved one no longer works for the agent.
        if ((string)($r['purpose'] ?? '') === 'refresh') return ['status' => 'error', 'error' => 'wrong_purpose', 'message' => 'This request asks for a new value, because the saved one no longer works. Use Fill in.'];
        $workspaceId = (string)$r['workspaceId'];
        $ws = SpawnService::findRecord($workspaceId);
        if ($ws === null) return ['status' => 'error', 'error' => 'not_found', 'message' => self::goneText()];
        if (!self::allowedFor($ws)) {
            return ['status' => 'error', 'error' => 'not_allowed',
                'message' => (string)($r['workspaceName'] ?? $ws['name'] ?? 'This workspace') . ' may no longer ask for secrets, so nothing was saved. You can still add the secret by hand in the workspace dialog.'];
        }
        $name = (string)$r['name'];
        if (self::savedSourceForWorkspace($ws, $name) === null) {
            return ['status' => 'error', 'error' => 'no_secret', 'message' => "$name has no saved value this workspace can use. Nothing changed."];
        }
        $grant = self::setUsable($workspaceId, $name, true);
        if (($grant['status'] ?? '') !== 'ok') return $grant;
        $later = !empty($grant['later']);
        self::closeRecord($id, 'filled', self::savedText((string)$r['workspaceName'], $name, (string)$r['purpose']), self::savedNotice($name, (string)$r['purpose'], $later), $later);
        return ['status' => 'ok', 'usable' => true, 'later' => $later];
    }

    /** What a revoke does and does not do. A running agent keeps the value in its environment until it starts again; nothing restarts it. */
    public static function revokedText(string $name, string $workspaceName): string {
        return "$name is no longer usable by $workspaceName. A running agent keeps it until its next start.";
    }

    /** True when the workspace runs with the filtered copy of the secrets (a protected helper). @param array<string,mixed> $ws */
    public static function filteredWorkspace(array $ws): bool {
        try {
            return !empty(GuardPolicy::effectiveForLaunch($ws, null)['helperSecrets']) && GuardRecordStore::read((string)($ws['id'] ?? '')) !== null;
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * A protected workspace gets a filtered, read-only copy of its secrets when it starts. A person who lets the agent use
     * a name adds the name to the host-side allow list, so the next start of the view holds it. The view that runs now keeps
     * its copy: a live refresh of a running view is not possible, so the answer is true (usable after the next start).
     * @param array<string,mixed> $ws
     */
    private static function grantFiltered(array $ws, string $name): bool {
        if (!self::filteredWorkspace($ws)) return false;
        $id = (string)$ws['id'];
        $old = GuardRecordStore::read($id);
        if ($old === null) return false;
        // The workspace's OWN list (secretOwn): it passes the filter of the workspace's own secret file only. The list of the
        // shared store (secretAllow) is a person's choice in Protection settings and is never changed here (#1284 re-check).
        if (!in_array($name, $old['secretOwn'], true)) {
            GuardRecordStore::write($id, $old['helper'], $old['protections'], $old['plan'], null, null, null, array_merge($old['secretOwn'], [$name]));
            GuardEventService::recordOwnSecretChange($id, $name, true);
        }
        return true;
    }

    /** Take a name off the own list of a protected workspace. Names only in the log. @param array<string,mixed> $ws */
    private static function revokeOwn(array $ws, string $name): bool {
        $id = (string)($ws['id'] ?? '');
        $old = $id !== '' ? GuardRecordStore::read($id) : null;
        if ($old === null || !in_array($name, $old['secretOwn'], true)) return true;
        $ok = GuardRecordStore::write($id, $old['helper'], $old['protections'], $old['plan'], null, null, null, array_values(array_diff($old['secretOwn'], [$name])));
        if ($ok) GuardEventService::recordOwnSecretChange($id, $name, false);
        return $ok;
    }

    /** A secret is gone (cleared, removed): it leaves the usable list and the own list at once. */
    public static function dropName(string $workspaceId, string $name): void {
        self::unmarkUsable($workspaceId, $name);
        $ws = SpawnService::findRecord($workspaceId);
        if ($ws !== null) self::revokeOwn($ws, $name);
    }

    /**
     * R8: when the workspace is a helper that runs on a model of another provider than its parent, the words for the
     * warning. Null for a workspace that sees what its parent sees.
     * @param array<string,mixed> $ws
     * @return array{helperName:string,provider:string,model:string}|null
     */
    public static function otherProvider(array $ws): ?array {
        $parentId = (string)($ws['spawn']['parent'] ?? '');
        if ($parentId === '') return null;
        $parent = SpawnService::findRecord($parentId);
        $model = (string)($ws['spawn']['model'] ?? '');
        if (SpawnService::sameAgentAndProvider((string)($ws['agentId'] ?? ''), (string)($parent['agentId'] ?? ''), $model)) return null;
        $provider = QuotaDetectionService::providerOfModel($model);
        $niceProvider = $provider === 'openrouter' ? 'OpenRouter' : ($provider !== '' ? ucfirst($provider) : 'another provider');
        $modelName = $model;
        if (($p = strpos($model, '/')) !== false) $modelName = substr($model, $p + 1);
        return ['helperName' => (string)($ws['name'] ?? ''), 'provider' => $niceProvider, 'model' => $modelName];
    }

    /**
     * A person saves the value. $id names the request. Without a request ($id empty) a person refreshes a saved secret:
     * the workspace and the name must be given, and the name must have a value now.
     * @return array<string,mixed>
     */
    public static function fill(string $id, string $value, string $workspaceId = '', string $name = ''): array {
        if (self::actorIsAgent()) return self::agentRefusal();
        try {
            $r = null;
            if ($id !== '') {
                $r = self::get($id);
                if ($r === null || (string)$r['state'] !== 'open' || !self::relationOk($r)) return self::closedError();
                if ((string)$r['purpose'] === 'remove') return ['status' => 'error', 'error' => 'wrong_purpose', 'message' => 'This request asks to remove the secret. Use Remove, or Keep it.'];
                $workspaceId = (string)$r['workspaceId'];
                $name = (string)$r['name'];
            }
            if (preg_match(self::NAME_PATTERN, $name) !== 1) return ['status' => 'error', 'error' => 'bad_name', 'message' => 'The name of the secret is not valid.'];
            $ws = SpawnService::findRecord($workspaceId);
            if ($ws === null) return ['status' => 'error', 'error' => 'not_found', 'message' => self::goneText()];
            if (!self::allowedFor($ws)) {
                return ['status' => 'error', 'error' => 'not_allowed',
                    'message' => (string)($r['workspaceName'] ?? $ws['name'] ?? 'This workspace') . ' may no longer ask for secrets, so nothing was saved. You can still add the secret by hand in the workspace dialog.'];
            }
            if (EnvService::isReservedKey($name) || EnvService::isLoaderKey($name)) return ['status' => 'error', 'error' => 'bad_name', 'message' => "$name is a name that the plugin or the shell keeps for itself."];

            $trimmed = false;
            $clean = $value;
            if (preg_match('/(\r\n|\n|\r)+$/D', $clean) === 1) { $clean = (string)preg_replace('/(\r\n|\n|\r)+$/D', '', $clean); $trimmed = true; }
            if ($clean === '' || trim($clean) === '') return ['status' => 'error', 'error' => 'empty', 'message' => 'Type or paste the value first.'];
            if (preg_match('/[\r\n\0]/', $clean) === 1) return ['status' => 'error', 'error' => 'line_break', 'message' => self::lineBreakText()];
            if (strlen($clean) > self::VALUE_MAX) return ['status' => 'error', 'error' => 'too_long', 'message' => self::tooLongText()];

            $path = (string)($ws['path'] ?? '');
            $agentId = (string)($ws['agentId'] ?? '');
            $had = false;
            if ($r === null) {
                $had = array_key_exists($name, SecretService::getWorkspaceSecrets($path, $agentId));
                if (!$had) return ['status' => 'error', 'error' => 'no_secret', 'message' => "$name has no value in this workspace to refresh."];
            }
            // A refresh by a person with no request keeps the switch as it is: only a real open request from this workspace, or a
            // name that is usable already, lets the agent read the new value.
            $wasUsable = in_array($name, self::usableNames($workspaceId), true);
            $answers = [];
            if ($r === null) {
                foreach (self::listOpen($workspaceId) as $open) {
                    if ((string)$open['name'] === $name && (string)$open['purpose'] !== 'remove' && self::relationOk($open)) $answers[] = $open;
                }
            }
            $ok = SecretService::updateWorkspaceSecrets($path, $agentId, static function (array $cur) use ($name, $clean, &$had): array {
                $had = $had || array_key_exists($name, $cur);
                $cur[$name] = EnvService::sanitiseValue($clean);
                return $cur;
            });
            if (!$ok) return ['status' => 'error', 'error' => 'save_failed', 'message' => 'The secret was not saved: ' . (SecretService::lastUpdateMessage() ?? 'the store could not be written') . '. Try again.'];
            LogService::log("Secret $name of workspace " . (string)($ws['name'] ?? $workspaceId) . ' saved by a person' . ($r !== null ? ' (request ' . $id . ')' : ' (refresh)') . '.', LogService::LOG_INFO, 'SecretRequestService');

            $purpose = $r !== null ? (string)$r['purpose'] : 'refresh';
            $later = false;
            if ($r !== null || $answers !== [] || $wasUsable) {
                // The person agreed that the agent can read this value: the name joins the list of usable names.
                self::markUsable($workspaceId, $name);
                $later = self::grantFiltered($ws, $name);
            }
            if ($r !== null) {
                self::closeRecord($id, 'filled', self::savedText((string)$r['workspaceName'], $name, $purpose), self::savedNotice($name, $purpose, $later), $later);
            } elseif ($answers !== []) {
                foreach ($answers as $open) self::closeRecord((string)$open['id'], 'filled', self::savedText((string)$open['workspaceName'], $name, $purpose), self::savedNotice($name, $purpose, $later), $later);
            } elseif ($wasUsable) {
                self::notify($workspaceId, self::savedNotice($name, 'refresh', $later), $name, 'new_value');
            }
            return ['status' => 'ok', 'replaced' => $had, 'noteTrimmed' => $trimmed, 'later' => $later];
        } catch (\Throwable $e) {
            LogService::log('Secret request: the save failed: ' . get_class($e), LogService::LOG_ERROR, 'SecretRequestService');
            return ['status' => 'error', 'error' => 'save_failed', 'message' => 'The secret was not saved. Try again.'];
        }
    }

    public static function decline(string $id): array {
        if (self::actorIsAgent()) return self::agentRefusal();
        $r = self::get($id);
        // #1454: a card whose request is gone could never be closed. The person wants it away: close it.
        if ($r === null && self::closeLostCard($id)) return ['status' => 'ok'];
        if ($r === null || (string)$r['state'] !== 'open' || !self::relationOk($r)) return self::closedError();
        $name = (string)$r['name'];
        if ((string)$r['purpose'] === 'remove') {
            self::closeRecord($id, 'kept', self::keptText((string)$r['workspaceName'], $name), self::keptNotice($name));
        } else {
            self::closeRecord($id, 'declined', self::declinedText((string)$r['workspaceName'], $name), self::declinedNotice($name));
        }
        return ['status' => 'ok'];
    }

    public static function keep(string $id): array {
        if (self::actorIsAgent()) return self::agentRefusal();
        $r = self::get($id);
        if ($r === null || (string)$r['state'] !== 'open' || !self::relationOk($r)) return self::closedError();
        $name = (string)$r['name'];
        self::closeRecord($id, 'kept', self::keptText((string)$r['workspaceName'], $name), self::keptNotice($name));
        return ['status' => 'ok'];
    }

    /** A person confirmed the removal that the agent asked for. */
    public static function confirmRemove(string $id): array {
        if (self::actorIsAgent()) return self::agentRefusal();
        $r = self::get($id);
        if ($r === null || (string)$r['state'] !== 'open' || !self::relationOk($r)) return self::closedError();
        if ((string)$r['purpose'] !== 'remove') return ['status' => 'error', 'error' => 'wrong_purpose', 'message' => 'This request does not ask to remove the secret.'];
        $ws = SpawnService::findRecord((string)$r['workspaceId']);
        if ($ws === null) return ['status' => 'error', 'error' => 'not_found', 'message' => self::goneText()];
        $name = (string)$r['name'];
        $ok = SecretService::updateWorkspaceSecrets((string)($ws['path'] ?? ''), (string)($ws['agentId'] ?? ''), static function (array $cur) use ($name): array {
            unset($cur[$name]);
            return $cur;
        });
        if (!$ok) return ['status' => 'error', 'error' => 'save_failed', 'message' => "$name was not removed: " . (SecretService::lastUpdateMessage() ?? 'the store could not be written') . '. Try again.'];
        LogService::log("Secret $name of workspace " . (string)$r['workspaceName'] . ' removed by a person.', LogService::LOG_INFO, 'SecretRequestService');
        self::forgetHowTo((string)$r['workspaceId'], $name);
        self::dropName((string)$r['workspaceId'], $name);
        self::closeRecord($id, 'removed', self::removedText((string)$r['workspaceName'], $name), self::removedNotice($name));
        return ['status' => 'ok'];
    }

    /**
     * The person saved a secret by hand in the workspace secrets list (EnvHandler). An open request with that name is
     * answered: it closes as filled and the agent gets the notice. The name joins the usable list (the person answered the
     * request). Names that are gone from the list leave the usable list. Never takes a value.
     * @param list<string> $changedNames names whose value is new or changed
     * @param list<string> $existing all names that have a value now
     */
    public static function afterManualSave(string $path, string $agentId, array $changedNames, array $existing, string $workspaceId = ''): void {
        try {
            foreach ((array)(ConfigService::getWorkspaces()['sessions'] ?? []) as $w) {
                if (!is_array($w) || (string)($w['path'] ?? '') !== $path || (string)($w['agentId'] ?? '') !== $agentId) continue;
                $wid = (string)($w['id'] ?? '');
                if ($wid === '') continue;
                // Every workspace that shares this secret file loses a name that is gone ...
                self::pruneUsable($wid, $existing);
                // ... but only the workspace that the person saved in, and only while it may ask, can answer a request. A request
                // counts only when its asker is that exact workspace or its parent.
                if ($workspaceId === '' || $wid !== $workspaceId || !self::allowedFor($w)) continue;
                foreach (self::listOpen($wid) as $open) {
                    $n = (string)$open['name'];
                    if (!in_array($n, $changedNames, true) || (string)$open['purpose'] === 'remove' || !self::relationOk($open)) continue;
                    self::markUsable($wid, $n);
                    $later = self::grantFiltered($w, $n);
                    $purpose = (string)$open['purpose'];
                    self::closeRecord((string)$open['id'], 'filled', self::savedText((string)$open['workspaceName'], $n, $purpose), self::savedNotice($n, $purpose, $later), $later);
                }
            }
        } catch (\Throwable $e) {
            LogService::log('Secret request: a manual save was not matched to a request.', LogService::LOG_WARN, 'SecretRequestService');
        }
    }

    private static function closedError(): array {
        return ['status' => 'error', 'error' => 'closed', 'message' => 'This request is closed. The agent cancelled it, or someone answered it in another window. Nothing was saved.'];
    }

    // ------------------------------------------------------------------ closing a request

    /** Close a request: the file, the tray entry, the Notebook card and (when $notice is not null) the Relay notice. */
    private static function closeRecord(string $id, string $state, ?string $trayText, ?string $notice = null, bool $later = false): void {
        $closed = null;
        self::mutate(static function (array $all) use ($id, $state, &$closed): ?array {
            if (!isset($all[$id]) || (string)($all[$id]['state'] ?? '') !== 'open') return null;
            $all[$id]['state'] = $state;
            $all[$id]['answeredAt'] = time();
            $closed = $all[$id];
            return $all;
        });
        if ($closed === null) return;
        self::afterClose($closed, $state, $trayText, $notice, $later);
    }

    /**
     * What follows a close: the tray entry, the Notebook card and the notice. The notice goes to the agent that asked
     * (a parent that asked for its sub-agent gets it, not the sub-agent).
     * @param array<string,mixed> $closed
     */
    private static function afterClose(array $closed, string $state, ?string $trayText, ?string $notice, bool $later = false): void {
        try {
            $text = $trayText ?? self::cancelledText((string)$closed['workspaceName'], (string)$closed['name']);
            ActivityService::update((string)$closed['opId'], [
                'status' => 'done', 'progress' => 100, 'step' => $text, 'error' => null,
                'meta' => ['kind' => 'notice', 'secretState' => $state],
            ]);
        } catch (\Throwable $e) { /* the file is the record */ }
        self::writeCard($state, $closed);
        if ($notice !== null) {
            $to = (string)($closed['askedBy'] ?? '');
            // The subject of the notice: a checked name and a word from a closed list.
            $secret = preg_match(self::NAME_PATTERN, (string)$closed['name']) === 1 ? (string)$closed['name'] : '';
            $status = $state === 'filled' ? ((string)($closed['purpose'] ?? '') === 'refresh' ? 'new_value' : 'saved') : $state;
            if ($to === '' || $to === (string)$closed['workspaceId']) {
                self::notify((string)$closed['workspaceId'], $notice, $secret, $status);
            } else {
                self::notify($to, self::parentNotice($state, (string)$closed['name'], (string)$closed['workspaceName'], $later), $secret, $status, (string)$closed['workspaceName']);
            }
        }
    }

    /** The notice to a parent that asked for a secret of its sub-agent. It never says how to read the value. */
    public static function parentNotice(string $state, string $name, string $workspaceName, bool $later = false): string {
        switch ($state) {
            case 'filled': return "The person saved $name for the sub-agent \"$workspaceName\". The agent in that workspace can use it with secret-env self" . ($later ? ' after the next start of that workspace' : '') . '. You cannot read it from here.';
            case 'declined': return "The person declined the request for $name for the sub-agent \"$workspaceName\".";
            case 'removed': return "$name is removed from the sub-agent \"$workspaceName\".";
            case 'kept': return "The person kept $name in the sub-agent \"$workspaceName\".";
            default: return "The request for $name for the sub-agent \"$workspaceName\" is closed.";
        }
    }

    // ------------------------------------------------------------------ tray, card and notice

    /** @param array<string,mixed> $r */
    private static function publishTray(array $r): void {
        try {
            $howTo = self::howToFor((string)$r['workspaceId'])[(string)$r['name']] ?? [];
            $label = self::headline((string)$r['workspaceName'], (string)$r['name'], (string)$r['purpose']);
            $entry = ActivityService::propose((string)$r['opId'], self::TOOL, $label, [
                'requestId' => (string)$r['id'], 'workspaceId' => (string)$r['workspaceId'],
            ], ['workspaceId' => (string)$r['askedBy'], 'agentId' => (string)$r['agentId']], ['label' => $label]);
            if ($entry === null) return;
            ActivityService::update((string)$r['opId'], [
                'step' => 'Waiting for you',
                'meta' => [
                    'requestId' => (string)$r['id'], 'purpose' => (string)$r['purpose'], 'secretName' => (string)$r['name'],
                    'reason' => (string)$r['reason'], 'readOnly' => !empty($r['readOnly']), 'replaces' => !empty($r['replaces']),
                    'workspaceName' => (string)$r['workspaceName'], 'askedAt' => (int)$r['askedAt'],
                    'howTo' => ['create' => (string)($howTo['create'] ?? ''), 'refresh' => (string)($howTo['refresh'] ?? ''), 'remove' => (string)($howTo['remove'] ?? '')],
                ],
            ]);
        } catch (\Throwable $e) {
            LogService::log('Secret request: the tray entry was not written.', LogService::LOG_WARN, 'SecretRequestService');
        }
    }

    /** The Notebook card of the workspace (the type secret-request). Best effort: the tray is the main place. */
    private static function writeCard(string $event, array $r): void {
        try {
            if (self::$cardWriter !== null) { (self::$cardWriter)($event, $r); return; }
            if ((string)(ConfigService::getConfig()['notebook_enabled'] ?? '1') !== '1') return;
            $ctx = NotebookService::contextFor((string)$r['workspaceId']);
            if (isset($ctx['error'])) return;
            $author = ['kind' => 'human', 'name' => 'Plugin'];
            $data = [
                'requestId' => (string)$r['id'], 'workspace' => (string)$r['workspaceName'], 'name' => (string)$r['name'],
                'purpose' => (string)$r['purpose'], 'reason' => (string)$r['reason'], 'readOnly' => !empty($r['readOnly']),
                'status' => $event === 'open' ? 'open' : $event, 'answeredAt' => $event === 'open' ? '' : gmdate('c'),
            ];
            if ($event === 'open') {
                $res = NotebookService::create($ctx, [
                    'type' => 'secret-request', 'area' => 'inbox', 'title' => 'Secret request: ' . (string)$r['name'],
                    'content' => $data, 'tags' => ['secret-request', 'sr:' . (string)$r['id']], 'needsYou' => true,
                ], $author);
                $noteId = (string)($res['artefact']['id'] ?? '');
                if ($noteId !== '') self::mutate(static function (array $all) use ($r, $noteId): ?array {
                    if (!isset($all[$r['id']])) return null;
                    $all[$r['id']]['noteId'] = $noteId;
                    return $all;
                });
                return;
            }
            $noteId = (string)($r['noteId'] ?? '');
            if ($noteId === '') return;
            NotebookService::patch($ctx, $noteId, [
                ['op' => 'setField', 'field' => 'status', 'value' => $data['status']],
                ['op' => 'setField', 'field' => 'answeredAt', 'value' => $data['answeredAt']],
                ['op' => 'setField', 'field' => 'needsYou', 'value' => false],
            ], null, $author);
        } catch (\Throwable $e) {
            LogService::log('Secret request: the Notebook card was not updated.', LogService::LOG_WARN, 'SecretRequestService');
        }
    }

    /** The Relay notice to the agent. It never holds a value. */
    private static function notify(string $workspaceId, string $text, string $name = '', string $status = '', string $helper = ''): void {
        try {
            if (self::$notifier !== null) { (self::$notifier)($workspaceId, $text, $name, $status, $helper); return; }
            // $helper is the name of the sub-agent that the answer is for, when the parent asked for it.
            $about = ['kind' => 'secret_answer', 'facts' => ['secret' => $name, 'status' => $status] + ($helper !== '' ? ['helper' => self::cleanText($helper, 60)] : [])];
            AgentRelayService::$pluginSend = true;
            try { AgentRelayService::directMessageWithAbout(self::NOTICE_SENDER, $workspaceId, $text, $about); } finally { AgentRelayService::$pluginSend = false; }
        } catch (\Throwable $e) { /* the tray is the record */ }
    }

    /** One line of plain text with no control characters, cut to $max characters. A token-shaped run is replaced. */
    private static function cleanText(string $text, int $max): string {
        $t = trim((string)preg_replace('/[^\P{C}\n\t]+/u', '', $text));
        $t = RedactionService::patternScrub($t);
        return mb_strlen($t) > $max ? rtrim(mb_substr($t, 0, $max - 1)) . '…' : $t;
    }
}
