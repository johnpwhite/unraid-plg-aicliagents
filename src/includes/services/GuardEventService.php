<?php
/**
 * <module_context>
 *     <name>GuardEventService</name>
 *     <description>Events of the share-filesystem guard (docs/specs/SHFS_RECURSIVE_READ_GUARD.md R13 and R14, Forgejo #972). raiseRefusal() turns one refusal (from the shell wrapper or the agent hook) into the ledger event `guard.refused` and one Activity tray record, at most once for each workspace in 60 seconds. recordProtectionChange() (R18) writes one tray record and one ledger event for each workspace protection change, with the real actor name.</description>
 *     <dependencies>EventLedger, ActivityService, ConfigService (workspace name), SecretPaths (state folder), LogService.</dependencies>
 *     <constraints>Never throws to its caller: a refusal must not fail because an event could not be written. The rate limit uses one small file for each workspace in the guard state folder (RAM). allowEvent() is a pure decision over a folder, a key and a clock, so a test can drive it. The command text is cut to 200 characters and passes the ledger's own secret scrub.</constraints>
 * </module_context>
 */

namespace AICliAgents\Services;

class GuardEventService
{
    /** At most one event for each workspace in this many seconds (R14). */
    public const RATE_WINDOW_SECONDS = 60;

    /** The command text in an event is cut to this many characters (R14). */
    public const COMMAND_MAX_CHARS = 200;

    /** The folder of the rate-limit files (RAM, under the state root). */
    public static function stateDir(): string
    {
        return rtrim(SecretPaths::stateRoot(), '/') . '/guard';
    }

    /** One line of text for an event or a tray row: control characters become spaces, then it is cut to 200 characters. */
    public static function cutCommand(string $cmd): string
    {
        $cmd = (string)preg_replace('/[\x00-\x1f\x7f]+/', ' ', $cmd);
        return function_exists('mb_substr') ? mb_substr($cmd, 0, self::COMMAND_MAX_CHARS) : substr($cmd, 0, self::COMMAND_MAX_CHARS);
    }

    /**
     * The rate-limit decision. True (and the stamp is written) when no event for $key was allowed in the last
     * $window seconds. $now is the clock (a test passes its own). A folder that cannot be written allows the event:
     * a lost limit gives one extra event, never a lost one.
     */
    public static function allowEvent(string $dir, string $key, int $now, int $window = self::RATE_WINDOW_SECONDS): bool
    {
        $safe = preg_replace('/[^A-Za-z0-9_-]/', '_', $key);
        $safe = $safe === '' ? 'none' : substr((string)$safe, 0, 80);
        $file = rtrim($dir, '/') . '/refused-' . $safe . '.ts';
        $last = 0;
        if (is_file($file)) {
            $raw = @file_get_contents($file);
            if ($raw !== false && ctype_digit(trim($raw))) $last = (int)trim($raw);
        }
        if ($last > 0 && $now >= $last && ($now - $last) < $window) {
            return false;
        }
        if (!is_dir($dir)) @mkdir($dir, 0700, true);
        @file_put_contents($file, (string)$now, LOCK_EX);
        return true;
    }

    /** The display name of a workspace, or its id when it has none. */
    private static function workspaceName(string $id): string
    {
        if ($id === '') return '';
        try {
            foreach ((ConfigService::getWorkspaces()['sessions'] ?? []) as $w) {
                if (is_array($w) && (string)($w['id'] ?? '') === $id) {
                    $n = trim((string)($w['name'] ?? ''));
                    return $n !== '' ? $n : $id;
                }
            }
        } catch (\Throwable $e) {
            // Fall through to the id.
        }
        return $id;
    }

    /**
     * Raise `guard.refused` for one refusal. Layer is `shell` (the wrapper) or `hook` (the agent pre-tool hook).
     * $workspaceId defaults to env AICLI_SESSION_ID, $agent to env AGENT_ID. Returns true when an event was written,
     * false when the rate limit or an error held it back.
     */
    public static function raiseRefusal(string $layer, string $agent, string $kind, string $command, ?string $workspaceId = null, ?int $now = null, ?string $dir = null): bool
    {
        try {
            $ws = $workspaceId ?? CallerIdentity::attributedId();
            $agentId = (string)(getenv('AGENT_ID') ?: $agent);
            $now = $now ?? time();
            if (!self::allowEvent($dir ?? self::stateDir(), $ws === '' ? 'none' : $ws, $now)) {
                return false;
            }
            $cmd = self::cutCommand($command);
            $name = self::workspaceName($ws);
            $summary = 'The share guard refused a command' . ($name !== '' ? " in $name" : '') . ': ' . $cmd;
            $data = ['workspaceId' => $ws, 'agent' => $agentId, 'layer' => $layer, 'kind' => $kind, 'command' => $cmd];
            if (class_exists(EventLedger::class)) {
                EventLedger::append('guard.refused', ['workspaceId' => $ws], $summary, $data, ['type' => 'system', 'user' => 'shfs-guard']);
            }
            if (class_exists(ActivityService::class)) {
                $opId = 'guard_refused_' . preg_replace('/[^A-Za-z0-9]/', '', $ws === '' ? 'none' : $ws) . '_' . intdiv($now, self::RATE_WINDOW_SECONDS);
                ActivityService::register($opId, 'admin', 'The share guard refused a command', ['meta' => [
                    'tool' => 'shfs_guard', 'kind' => 'record', 'agentId' => $agentId, 'workspaceId' => $ws,
                    'by' => ['agentName' => $agentId !== '' ? $agentId : 'An agent', 'workspaceName' => $name],
                ]]);
                ActivityService::finish($opId, $cmd . ' (use the pool path or a smaller folder)');
            }
            return true;
        } catch (\Throwable $e) {
            return false;
        }
    }

    /** The plain-words name of a protection, for the tray. */
    public const PROTECTION_LABELS = [
        'shell' => 'shell guard',
        'hooks' => 'agent tool guard',
        'view' => 'hidden share view',
        'viewSsh' => 'hidden ssh keys',
        'viewDocker' => 'docker mount check',
        'viewCaps' => 'dropped admin powers',
        'viewPidns' => 'separate process list',
        'viewParentCheckout' => 'read-only parent checkout',
        'gitIndex' => 'git index reads through the guard',
        'secretMcp' => 'vault secrets stay out of agent shells',
        'secretSnapshot' => 'saved agent files redact secrets',
        'secretSweep' => 'live-home secret sweep',
        'credentials' => 'hide credentials from sub-agents',
        'helperSecrets' => 'keep shared secrets from helpers',
        'permissionAnswers' => 'allow permission answers from chat',
        'chatStop' => 'allow Stop from chat',
        'chatStopConfirm' => 'confirm Stop in chat',
        'chatModel' => 'allow model change from chat',
        'chatCommandConfirm' => 'confirm commands that clear or end a conversation',
        'chatClaudeEvents' => 'live activity from Claude Code hooks',
        'chatPictures' => 'show pictures in chat',
        'chatPictureFiles' => 'show picture files from the workspace folder',
        'chatAgentPictures' => 'show pictures that the agent read or made',
        'chatQuestions' => 'answer questions of the agent from chat',
        'chatFiles' => 'add pictures and files from chat',
        'secretAllow' => 'shared secrets this helper may get',
        'relay_dm_mode' => 'direct-message handling',
    ];

    /**
     * R18, #1032 and #1329: one ledger event for one changed protection. A person may change any value. An agent may save
     * only named choices that keep or tighten every effective protection. Best effort.
     */
    public static function recordProtectionChange(string $workspaceId, string $protection, string $from, string $to, ?string $actorName = null, bool $recordActivity = true): void
    {
        try {
            $actorName = $actorName ?? self::currentActorName();
            $name = self::workspaceName($workspaceId);
            $label = self::PROTECTION_LABELS[$protection] ?? $protection;
            $word = ['default' => 'the server default', 'on' => 'On', 'off' => 'Off', 'act' => 'Act if it fits', 'data' => 'Information only'];
            $title = ucfirst($label) . ' changed for a workspace';
            $when = $protection === 'relay_dm_mode'
                ? ' It applies to the next Relay notice or inbox read.'
                : (in_array($protection, ['permissionAnswers', 'chatStop', 'chatStopConfirm', 'chatModel', 'chatCommandConfirm', 'chatPictures', 'chatPictureFiles', 'chatAgentPictures', 'chatQuestions', 'chatFiles'], true)
                    ? ' It applies at once.'
                    : ' It applies when the workspace starts again.');
            $detail = ucfirst($label) . ' is now ' . ($word[$to] ?? $to) . ' for this workspace (was ' . ($word[$from] ?? $from) . ').' . $when;
            if (class_exists(EventLedger::class)) {
                EventLedger::append('guard.protection.changed', ['workspaceId' => $workspaceId], "$title: $name", ['workspaceId' => $workspaceId, 'protection' => $protection, 'from' => $from, 'to' => $to, 'by' => $actorName]);
            }
            if ($recordActivity && class_exists(ActivityService::class)) {
                $opId = 'guard_exempt_' . preg_replace('/[^A-Za-z0-9]/', '', $workspaceId) . '_' . bin2hex(random_bytes(3));
                ActivityService::register($opId, 'admin', $title, ['meta' => [
                    'tool' => 'shfs_guard_protection', 'kind' => 'record', 'workspaceId' => $workspaceId,
                    'by' => ['agentName' => $actorName, 'workspaceName' => $name],
                ]]);
                ActivityService::finish($opId, $detail);
            }
        } catch (\Throwable $e) {
            LogService::log('guard protection record failed: ' . $e->getMessage(), LogService::LOG_WARN, 'GuardEventService');
        }
    }

    /** The display name used by a protection event when its caller did not pass one. */
    private static function currentActorName(): string
    {
        try {
            $actor = EventActor::current();
        } catch (\Throwable $e) {
            $actor = ['type' => 'system'];
        }
        $type = (string)($actor['type'] ?? 'system');
        if ($type === 'agent') {
            $name = (string)($actor['agentId'] ?? '') !== '' ? 'agent ' . $actor['agentId'] : 'an agent';
            return $name . ' (agent tool)';
        }
        if ($type === 'human') return 'You';
        return 'Plugin';
    }

    /**
     * #1284: a person (or the plugin, for a person's answer) lets the agent of a protected workspace use one of its OWN secrets, or
     * takes that away. One ledger event and one Activity entry; the NAME only, never a value. Best effort.
     */
    public static function recordOwnSecretChange(string $workspaceId, string $secretName, bool $granted): void
    {
        try {
            $name = self::workspaceName($workspaceId);
            $title = 'A secret the agent may use changed for a workspace';
            $detail = $granted
                ? $secretName . ': the agent of this workspace may use it (after the next start).'
                : SecretRequestService::revokedText($secretName, $name);
            if (class_exists(EventLedger::class)) {
                EventLedger::append('guard.protection.changed', ['workspaceId' => $workspaceId], "$title: $name",
                    ['workspaceId' => $workspaceId, 'protection' => 'secretOwn', 'secret' => $secretName, 'to' => $granted ? 'on' : 'off', 'by' => 'person']);
            }
            if (class_exists(ActivityService::class)) {
                $opId = 'guard_own_' . preg_replace('/[^A-Za-z0-9]/', '', $workspaceId) . '_' . bin2hex(random_bytes(3));
                ActivityService::register($opId, 'admin', $title, ['meta' => [
                    'tool' => 'shfs_guard_protection', 'kind' => 'record', 'workspaceId' => $workspaceId,
                    'by' => ['agentName' => 'You', 'workspaceName' => $name],
                ]]);
                ActivityService::finish($opId, $detail);
            }
        } catch (\Throwable $e) {
            LogService::log('own secret record failed: ' . $e->getMessage(), LogService::LOG_WARN, 'GuardEventService');
        }
    }

    /**
     * HELPER_SECRET_GUARD.md R5: one Activity entry (and one ledger event) for the vault names that an agent gave to the helper
     * that it started. The names only, never a value. Best effort.
     * @param list<string> $names
     */
    public static function recordSecretGrant(string $callerId, string $callerName, string $helperId, string $helperName, array $names): void
    {
        try {
            $names = array_values(array_unique(array_filter(array_map('strval', $names), static fn(string $n): bool => $n !== '')));
            if ($helperId === '' || $names === []) return;
            sort($names, SORT_STRING);
            $title = 'Shared secrets given to a helper';
            $detail = "'$callerName' gave the helper '$helperName' these vault secrets: " . implode(', ', $names) . '.';
            if (class_exists(EventLedger::class)) {
                EventLedger::append('guard.secret.granted', ['workspaceId' => $helperId], $title . ': ' . $helperName,
                    ['workspaceId' => $helperId, 'by' => $callerId, 'names' => $names, 'count' => count($names)]);
            }
            if (class_exists(ActivityService::class)) {
                $opId = 'guard_secret_grant_' . preg_replace('/[^A-Za-z0-9]/', '', $helperId) . '_' . bin2hex(random_bytes(3));
                ActivityService::register($opId, 'admin', $title, ['meta' => [
                    'tool' => 'helper_secret_grant', 'kind' => 'record', 'workspaceId' => $helperId,
                    'by' => ['agentName' => $callerName, 'workspaceName' => $callerName],
                ]]);
                ActivityService::finish($opId, $detail);
            }
        } catch (\Throwable $e) {
            LogService::log('secret grant record failed: ' . $e->getMessage(), LogService::LOG_WARN, 'GuardEventService');
        }
    }

    /** #1032: record each successful view that masks inherited-home credentials. The event has paths, never values. */
    public static function recordCredentialsMasked(string $workspaceId, array $paths): void
    {
        try {
            $paths = array_values(array_unique(array_filter(array_map('strval', $paths), static fn(string $p): bool => $p !== '')));
            if ($workspaceId === '') return;
            sort($paths);
            $name = self::workspaceName($workspaceId);
            $title = 'Credentials hidden in a workspace view';
            $summary = $title . ($name !== '' ? ': ' . $name : '');
            $data = ['workspaceId' => $workspaceId, 'paths' => $paths, 'count' => count($paths)];
            if (class_exists(EventLedger::class)) {
                EventLedger::append('guard.credentials.masked', ['workspaceId' => $workspaceId], $summary, $data, ['type' => 'system', 'user' => 'credential-view']);
            }
            if (class_exists(ActivityService::class)) {
                // #1313: one row for each workspace and day, with a count ("Credentials hidden in a workspace view 5 times").
                $opId = 'guard_credentials_masked_' . preg_replace('/[^A-Za-z0-9]/', '', $workspaceId) . '_' . date('Ymd', TrayGrouping::now());
                TrayGrouping::within($opId, 3600, static function (array $g) use ($opId, $title, $workspaceId, $name, $paths): void {
                    ActivityService::register($opId, 'admin', $g['count'] > 1 ? $title . ' ' . TrayGrouping::times($g['count']) : $title, ['meta' => [
                        'tool' => 'credential_view', 'kind' => 'record', 'workspaceId' => $workspaceId,
                        'by' => ['agentName' => 'Plugin', 'workspaceName' => $name],
                        'thisCall' => ['title' => $title, 'paths' => count($paths)],
                    ] + TrayGrouping::stamp($g['count'], $g['now'], 3600)]);
                    ActivityService::finish($opId, $paths === [] ? 'No listed credential paths existed to mask.' : 'Masked ' . count($paths) . ' credential path(s) in the workspace view.');
                });
            }
        } catch (\Throwable $e) {
            LogService::log('credential view record failed: ' . $e->getMessage(), LogService::LOG_WARN, 'GuardEventService');
        }
    }
}
