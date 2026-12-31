<?php
/**
 * <module_context>
 *     <name>AdminService</name>
 *     <description>Data layer for the Plugin Management Tools catalogue
 *     (docs/specs/PLUGIN_MANAGEMENT_TOOLS.md). Tier 1 (read-only, 2026-09-08) answers
 *     a question about plugin state; Tier 2 (change, 2026-09-09) executes a routine,
 *     reversible mutation. Every method — both tiers — calls the SAME service
 *     functions the Manager UI already calls (ArgsService, EnvService, SecretService,
 *     ConfigService, AgentRegistry): this class adds no new state, no new file
 *     format, and no new mutation path of its own. It mirrors RelayMcpTools: a thin,
 *     curated surface a stdio MCP adapter (admin-mcp.php) and CLI (admin-agent.php)
 *     can both call, the way relay-mcp.php and relay-agent.php both call
 *     RelayMcpTools. It does NOT itself require_once its dependencies — like
 *     RelayMcpTools, it assumes the caller has already loaded
 *     AICliAgentsManager.php, which registers the class loader (includes/Autoload.php),
 *     so each service and handler loads when the request first uses it.</description>
 *     <dependencies>ConfigService, ProcessManager, SupervisorService, StorageMetricsService,
 *     AgentRegistry, VersionCheckService, ActivityService, ArgsService, EnvService,
 *     SecretService, ValidationService, LifecycleLogService, RedactionService,
 *     UtilityService, LogService, Handlers\StorageHandler, VoiceService (speak(),
 *     AGENT_VOICE.md), TmuxService (sendInput(), WORKSPACE_SEND_INPUT.md),
 *     EventLedger (sendInput()'s workspace.input event), FavouritesService and
 *     Handlers\FavouritesHandler (listFavourites()/addFavourite()/
 *     removeFavourite()/createWorkspace()'s favouriteId, WORKSPACE_FAVOURITES.md)</dependencies>
 *     <constraints>Tier 1 methods are read-only — no file write, no process
 *     start/stop, no state change. Tier 2 methods (2026-09-09, PLUGIN_MANAGEMENT_TOOLS.md
 *     "Tier 2 — change") DO write, but only by calling the exact same service method
 *     the matching AJAX handler calls (ArgsHandler/EnvHandler/AutoLaunchHandler/
 *     AgentHandler/ConfigService::saveConfig) — never a bypass, never new validation
 *     that contradicts the UI's own. Secrets never round-trip in EITHER tier: a
 *     value from the vault or an env file must never appear in a return array, only
 *     key names — aicli_set_workspace_env writes a value but never echoes it back,
 *     the same discipline aicli_get_workspace already applies to reads. Every method
 *     is defensive — a missing class, a throw, or a corrupt on-disk file must come
 *     back as a well-formed array carrying an 'error' string, never an uncaught
 *     exception, because this class is called from an MCP stdio transport where an
 *     exception kills the whole connection, not just one tool call. A Tier 2 method
 *     signals "refused, nothing changed" the same way a Tier 1 method signals "could
 *     not answer": an 'error' key, never a thrown exception — AdminMcpTools::call()
 *     turns that into status=>'error' for a mutating tool (see its own doc comment).
 *     SINGLE-WRAPPER RULE (2026-09-08): AdminMcpTools::call() already wraps every
 *     result under the tool's own key (e.g. 'workspaces' => AdminService::listWorkspaces()).
 *     A method here must therefore return its payload UNWRAPPED, the way overview() always
 *     has, never re-wrapped under a second key of the same name. Three methods did
 *     that by mistake (listWorkspaces/listAgents/listActivities each returned
 *     ['name' => $list], and storageStatus() named its own metrics sub-key 'storage',
 *     colliding with the tool wrap key of the same name) and the JSON came out
 *     double-nested. Fixed here; wrapping stays in AdminMcpTools alone, on purpose,
 *     so there is exactly one place a caller has to unwrap.</constraints>
 * </module_context>
 */

namespace AICliAgents\Services;

class AdminService {

    /** Test seam for a failed backup target lookup. Unset in production. */
    public static ?\Closure $backupTargetResolverForTests = null;

    /** Test seams for storage reads and migration approval. Unset in production. */
    public static ?\Closure $storageJobStateReaderForTests = null;
    public static ?\Closure $storageTargetValidatorForTests = null;
    public static ?\Closure $storageMigrationPreflightForTests = null;
    public static ?\Closure $storageMigrationStartForTests = null;

    /**
     * getLogs() hard cap on returned lines. TerminalHandler::getLog() (the
     * Debug Console's backing call) allows up to 2000 — that is a scrollable
     * pane a human can skim. An MCP answer becomes part of a model's context
     * window, so this tool caps far tighter regardless of what the caller asks
     * for; see the min() clamp in getLogs().
     */
    private const MAX_LOG_LINES = 500;

    /**
     * The plugin writes to exactly four log files. This mirrors
     * TerminalHandler::resolveLogFile() (private, so not callable from a
     * service) rather than reusing it — the four paths are a hard-coded
     * switch there too, and a fifth log type has never shipped without a
     * matching UI change this file would need to track anyway. getLogs()
     * only ever reads 'debug' (the operational log every service writes to
     * via LogService::log()); the other three are named here for completeness
     * and so a future Tier-1 addition does not have to rediscover the paths.
     */
    private static function logFiles(): array {
        return [
            'install'   => SecretPaths::flashRoot() . '/install.log',
            'uninstall' => SecretPaths::flashRoot() . '/uninstall.log',
            'migration' => SecretPaths::stateRoot() . '/migration.log',
            'debug'     => SecretPaths::stateRoot() . '/debug.log',
        ];
    }

    /**
     * Plugin version, active code generation, supervisor state, and headline
     * counts — the "what is this box even running" answer from
     * PLUGIN_MANAGEMENT_TOOLS.md's problem statement. Every field here is a
     * read the Manager UI already performs on page load; this method just
     * collects them in one place instead of the four separate AJAX round
     * trips the browser makes.
     *
     * @return array<string,mixed>
     */
    public static function overview(): array {
        try {
            $sessions = ConfigService::getWorkspaces()['sessions'] ?? [];
            $runningCount = 0;
            foreach ($sessions as $w) {
                $sid = is_array($w) ? (string)($w['id'] ?? '') : '';
                if ($sid !== '' && ProcessManager::isRunning($sid)) $runningCount++;
            }

            // AgentRegistry::getRegistry() always carries a synthetic 'terminal'
            // entry (a bare shell fallback, not a real CLI agent — see the
            // is_installed=true special-case at AgentRegistry::getRegistry()).
            // Every other agent-facing count in this file excludes it the same
            // way AgentHandler's own loops do.
            $registry = AgentRegistry::getRegistry();
            $agentsKnown = 0;
            $agentsInstalled = 0;
            foreach ($registry as $id => $agent) {
                if ($id === 'terminal') continue;
                $agentsKnown++;
                if (!empty($agent['is_installed'])) $agentsInstalled++;
            }

            $workState = SupervisorService::getWorkState();
            $supervisorRunning = SupervisorService::isRunning();
            $supervisorState = is_array($workState) && ($workState['state'] ?? '') !== ''
                ? (string)$workState['state']
                : ($supervisorRunning ? 'idle' : 'stopped');

            // WORKSPACE_FAVOURITES.md R7: a saved-count headline, the same
            // "one place instead of four round trips" reasoning as every other
            // field here. FavouritesService::list() is used directly (not
            // listFavourites()'s decorated shape) — a count needs no
            // agentInstalled/openWorkspaceId lookup.
            if (!class_exists('\AICliAgents\Services\FavouritesService')) {
                require_once __DIR__ . '/FavouritesService.php';
            }
            $favouritesCount = count(\AICliAgents\Services\FavouritesService::list());

            return [
                'plugin_version'     => ConfigService::getVersion(),
                'active_generation'  => ProcessManager::activeGeneration(),
                'supervisor_running' => $supervisorRunning,
                'supervisor_state'   => $supervisorState,
                'workspaces'         => count($sessions),
                'workspaces_running' => $runningCount,
                'agents_known'       => $agentsKnown,
                'agents_installed'   => $agentsInstalled,
                'favourites'         => $favouritesCount,
            ];
        } catch (\Throwable $e) {
            return self::failure('overview', $e);
        }
    }

    /**
     * Every saved workspace with its live running state — the drawer's own
     * list, backed by the same ConfigService::getWorkspaces() call and the
     * same ProcessManager::isRunning() probe TerminalHandler::
     * getSessionsRunning() uses for the drawer's live dot.
     *
     * @return list<array<string,mixed>>|array{error:string}
     */
    public static function listWorkspaces(): array {
        try {
            $sessions = ConfigService::getWorkspaces()['sessions'] ?? [];
            $out = [];
            foreach ($sessions as $w) {
                if (!is_array($w)) continue;
                $id = (string)($w['id'] ?? '');
                if ($id === '') continue;
                $out[] = [
                    'id'         => $id,
                    'name'       => (string)($w['name'] ?? ''),
                    'path'       => (string)($w['path'] ?? ''),
                    'agentId'    => (string)($w['agentId'] ?? ''),
                    'running'    => ProcessManager::isRunning($id),
                    'lastActive' => $w['lastActive'] ?? null,
                    // VOICE_SWITCHES.md R5: default true when the record has no
                    // 'voice' field at all (an older registry, or never muted).
                    'voice'      => self::workspaceVoiceEnabled($w),
                    // VOICE_MAIL.md R14 / AGENT_VOICE.md R14: '' = not set.
                    'spokenName' => (string)($w['spoken_name'] ?? ''),
                    'voiceId'    => VoiceService::workspaceVoiceFor($w),
                ] + self::spawnFields($w) + self::announcedFields($w);
            }
            // Single-wrapper rule (see class doc): return the list directly.
            // AdminMcpTools::call() supplies the one and only 'workspaces' key.
            return $out;
        } catch (\Throwable $e) {
            return self::failure('listWorkspaces', $e);
        }
    }

    /**
     * One workspace's full Tier-1 record: its saved fields, its effective CLI
     * args (agent default, overridden by any workspace-level args — the same
     * precedence ArgsService::getEffectiveArgs() applies for a real launch),
     * every env KEY the session would see (never a value — see the class
     * doc), and its agent-level auto-launch preference.
     *
     * With $id === '' this resolves the caller's OWN workspace from
     * AICLI_SESSION_ID, exactly the way RelayMcpTools/relay-agent.php resolve
     * Relay identity — so "what am I running as" needs no argument from the
     * calling agent.
     *
     * @return array<string,mixed>
     */
    public static function getWorkspace(string $id = ''): array {
        try {
            if ($id === '') {
                $id = CallerIdentity::sessionId();
            }
            if ($id === '') {
                return ['error' => 'No workspace id was given, and AICLI_SESSION_ID is not set for this process. Pass an id, or call this from inside a workspace session.'];
            }

            $sessions = ConfigService::getWorkspaces()['sessions'] ?? [];
            $record = null;
            foreach ($sessions as $w) {
                if (is_array($w) && (string)($w['id'] ?? '') === $id) { $record = $w; break; }
            }
            if ($record === null) {
                return ['error' => "No workspace with id '$id' was found."];
            }

            $path    = (string)($record['path'] ?? '');
            $agentId = (string)($record['agentId'] ?? '');

            $args = '';
            if ($path !== '' && $agentId !== '') {
                try { $args = ArgsService::getEffectiveArgs($path, $agentId, $id); }
                catch (\Throwable $e) { /* args are best-effort; a workspace with no saved args file is normal, not a failure */ }
            }

            // EnvService::buildEffectiveEnv() layers agent defaults, the agent
            // secrets vault, workspace secrets, and both general-env tiers into
            // one KEY => VALUE map — the exact set of vars a real launch would
            // export. We take array_keys() only; the values (several of which
            // ARE secret values by construction) never leave this scope.
            // HELPER_SECRET_GUARD.md R9: $id makes it the same filter as the real launch.
            $envKeys = [];
            if ($path !== '' && $agentId !== '') {
                try { $envKeys = array_values(array_keys(EnvService::buildEffectiveEnv($path, $agentId, null, $id))); }
                catch (\Throwable $e) { /* env is best-effort; never fail the whole lookup for it */ }
            }
            sort($envKeys, SORT_NATURAL | SORT_FLAG_CASE);

            $autoLaunch = ['autoLaunch' => null, 'freshIfNoResume' => null];
            if ($agentId !== '') {
                try { $autoLaunch = ConfigService::getAgentAutoLaunch($agentId); }
                catch (\Throwable $e) { /* leave the null placeholder — a missing preference file just means "never set" */ }
            }

            return [
                'id'          => $id,
                'name'        => (string)($record['name'] ?? ''),
                'path'        => $path,
                'agentId'     => $agentId,
                'running'     => ProcessManager::isRunning($id),
                'lastActive'  => $record['lastActive'] ?? null,
                'args'        => $args,
                'env_keys'    => $envKeys,
                'auto_launch' => $autoLaunch,
                // VOICE_SWITCHES.md R5: default true when the record has no
                // 'voice' field at all (an older registry, or never muted).
                'voice'       => self::workspaceVoiceEnabled($record),
                // VOICE_MAIL.md R14 / AGENT_VOICE.md R14: '' = not set.
                'spokenName'  => (string)($record['spoken_name'] ?? ''),
                'voiceId'     => VoiceService::workspaceVoiceFor($record),
            ] + self::spawnFields($record) + self::announcedFields($record);
        } catch (\Throwable $e) {
            return self::failure('getWorkspace', $e);
        }
    }

    /**
     * AGENT_SPAWN_WORKSPACE.md section 6: who made a workspace and, for a helper, its parent, task, state and
     * report. `createdBy` is a workspace id, or `human` when a person made the workspace. A workspace made
     * before the field existed shows ''.
     *
     * @param array<string,mixed> $record
     * @return array<string,mixed>
     */
    private static function spawnFields(array $record): array
    {
        $out = [
            'createdBy' => (string)($record['createdBy'] ?? ''),
            'createdAt' => $record['createdAt'] ?? null,
        ];
        if ((string)($record['createdVia'] ?? '') !== '') $out['createdVia'] = (string)$record['createdVia'];
        $view = SpawnService::view($record);
        if ($view !== null) $out['spawn'] = $view;
        return $out;
    }

    /**
     * AGENT_SELF_SERVICE.md R3: what the listener really hears for one workspace.
     * `announcedAs` is the spoken name, or the display name when none is set.
     * `effectiveVoiceId` is the workspace's own voice, or the Settings voice.
     *
     * @param array<string,mixed> $record
     * @return array{announcedAs:string,effectiveVoiceId:string,speed:string,effectiveSpeed:string}
     */
    private static function announcedFields(array $record): array {
        $own = VoiceService::workspaceVoiceFor($record);
        if ($own === '') {
            $own = trim((string)(ConfigService::getConfig()['tts_voice'] ?? ''));
        }
        $speed = VoiceService::workspaceSpeedFor($record);
        if ($speed === '') {
            $speed = VoiceService::normaliseSpeed((string)(ConfigService::getConfig()['tts_speed'] ?? '1.0')) ?? '1';
        }
        return [
            'announcedAs'      => VoiceMailService::spokenNameFor($record),
            'effectiveVoiceId' => $own,
            // AGENT_SELF_SERVICE.md R8: '' in `speed` = not set; this is what is used.
            'speed'            => VoiceService::workspaceSpeedFor($record),
            'effectiveSpeed'   => $speed,
        ];
    }

    /**
     * AGENT_SELF_SERVICE.md R2: an empty $id means "the workspace I am running
     * in", found from AICLI_SESSION_ID exactly as getWorkspace('') finds it.
     * A given id passes through unchanged (the caller's own lookup then decides
     * whether it exists).
     *
     * @return array{id:string}|array{error:string}
     */
    public static function resolveOwnWorkspaceId(string $id): array {
        $id = trim($id);
        if ($id !== '') return ['id' => $id];
        $sid = CallerIdentity::sessionId();
        if ($sid === '') {
            return ['error' => 'No workspace id was given, and AICLI_SESSION_ID is not set for this process. Pass an id, or call this from inside a workspace session.'];
        }
        if (self::findSession($sid) === null) {
            return ['error' => "This session ('$sid') is not a known workspace. Pass an id from aicli_list_workspaces."];
        }
        return ['id' => $sid];
    }

    /**
     * AGENT_SELF_SERVICE.md R1: the voices the engine offers, plus the Settings
     * default. Wraps VoiceService::listVoices(), so the engine key never leaves
     * the server.
     *
     * @return array<string,mixed>
     */
    public static function listVoices(): array {
        try {
            $r = VoiceService::listVoices();
            $r['default'] = trim((string)(ConfigService::getConfig()['tts_voice'] ?? ''));
            return $r;
        } catch (\Throwable $e) {
            return self::failure('listVoices', $e);
        }
    }

    /**
     * Installed agents with their version/channel/update state — the same
     * three facts AgentHandler's dropdown builder assembles per agent
     * (AgentRegistry::getRegistry() + ::getChannel() + VersionCheckService::
     * hasUpdate()), narrowed to agents that are actually installed and with
     * the synthetic 'terminal' entry excluded (see the note in overview()).
     *
     * hasUpdate() reads ONLY the version-check cache written by the existing
     * cron/manual check — it makes no network call itself, so this stays a
     * pure read with no side effect and no rate-limit risk from a looping
     * caller.
     *
     * @return list<array<string,mixed>>|array{error:string}
     */
    public static function listAgents(): array {
        try {
            $registry = AgentRegistry::getRegistry();
            $out = [];
            foreach ($registry as $id => $agent) {
                if ($id === 'terminal') continue;
                if (empty($agent['is_installed'])) continue;

                $update = null;
                try { $update = VersionCheckService::hasUpdate((string)$id); }
                catch (\Throwable $e) { /* an agent with no cache entry yet is normal, not a failure */ }

                $out[] = [
                    'id'                => (string)$id,
                    'name'              => (string)($agent['name'] ?? $id),
                    'version'           => (string)($agent['version'] ?? 'unknown'),
                    'channel'           => (string)($agent['channel'] ?? 'stable'),
                    'update_available'  => $update !== null,
                    'update_to_version' => $update['available'] ?? null,
                ];
            }
            // Single-wrapper rule (see class doc): return the list directly.
            // AdminMcpTools::call() supplies the one and only 'agents' key.
            return $out;
        } catch (\Throwable $e) {
            return self::failure('listAgents', $e);
        }
    }

    /**
     * Storage + supervisor summary — the same two calls the React "isSyncing"
     * overlay polls (StorageMetricsService::getStatus() for per-entity layer
     * counts and dirty state, SupervisorService for the daemon's live work),
     * plus the plain-English "baking" flag StorageHandler::
     * describeSupervisorBake() derives from the raw work state for the
     * Manager Store cards. Two independent try/catches: a storage read
     * failure (e.g. a share unmounted mid-call) should not also blank out an
     * otherwise-healthy supervisor read, and vice versa.
     *
     * @return array<string,mixed>
     */
    public static function storageStatus(): array {
        try {
            $storage = StorageMetricsService::getStatus();
        } catch (\Throwable $e) {
            $storage = ['error' => 'storage metrics unavailable: ' . $e->getMessage()];
        }

        try {
            $work = SupervisorService::getWorkState();
            $bake = \AICliAgents\Handlers\StorageHandler::describeSupervisorBake($work);
            $supervisor = [
                'running'      => SupervisorService::isRunning(),
                'tick_age_s'   => SupervisorService::getTickAge(),
                'status'       => SupervisorService::getStatus(),
                'work'         => $work,
                'baking'       => $bake['baking'],
                'baking_label' => $bake['label'],
            ];
        } catch (\Throwable $e) {
            $supervisor = ['error' => 'supervisor status unavailable: ' . $e->getMessage()];
        }

        // Single-wrapper rule (see class doc): the AdminMcpTools tool wrap key for
        // this tool is ALSO literally 'storage' (aicli_get_storage_status), so a
        // same-named sub-key here read as double-nested JSON even though nothing
        // was actually wrapped twice. Named 'metrics' instead of 'storage' so the
        // two payload sections (metrics, supervisor) sit directly under the one
        // real 'storage' wrap key AdminMcpTools::call() applies.
        return ['metrics' => $storage, 'supervisor' => $supervisor];
    }

    /**
     * HOME_RESTORE.md R6 read tool. One user's backup snapshots plus the
     * last backup and last restore records, so an agent can see what a
     * restore proposal would act on before it calls aicli_restore_home.
     * Loads StorageHandler on demand, the same "CLI bootstrap loads the
     * handler, not the AJAX dispatcher" pattern backup-home --scheduled and
     * executeApprovedBackupHome() already use (BackupCliBootstrapTest pins
     * that pattern for backup; this is its restore sibling).
     *
     * @return array{list_backups?:array<string,mixed>,last_backup?:array<string,mixed>|null,last_restore?:array<string,mixed>|null,error?:string}
     */
    public static function listBackups(string $user): array {
        $user = trim($user);
        if ($user === '') return ['error' => 'A user is required.'];
        try {
            if (!class_exists('\AICliAgents\Handlers\StorageHandler')) { require_once __DIR__ . '/../handlers/StorageHandler.php'; }
            $backups = \AICliAgents\Handlers\StorageHandler::listBackups($user);
            $backupStatus = \AICliAgents\Handlers\StorageHandler::backupStatusFor($user);
            $restoreStatus = \AICliAgents\Handlers\StorageHandler::restoreStatusFor($user);
            return [
                'list_backups' => $backups,
                'last_backup'  => $backupStatus['last_backup'] ?? null,
                'last_restore' => $restoreStatus['last_restore'] ?? null,
            ];
        } catch (\Throwable $e) {
            return self::failure('listBackups', $e);
        }
    }

    /**
     * Every saved favourite — a bookmark of one workspace's agent and folder
     * (docs/specs/WORKSPACE_FAVOURITES.md R1/R2) — decorated with whether its
     * agent is installed and any open workspace's id. Reuses
     * FavouritesHandler::decorateAll() (the SAME decoration `list_favourites`
     * itself returns) rather than a second copy of that lookup.
     *
     * @return list<array<string,mixed>>|array{error:string}
     */
    public static function listFavourites(): array {
        try {
            if (!class_exists('\AICliAgents\Services\FavouritesService')) {
                require_once __DIR__ . '/FavouritesService.php';
            }
            if (!class_exists('\AICliAgents\Handlers\FavouritesHandler')) {
                require_once __DIR__ . '/../handlers/FavouritesHandler.php';
            }
            $favourites = \AICliAgents\Services\FavouritesService::list();
            return \AICliAgents\Handlers\FavouritesHandler::decorateAll($favourites);
        } catch (\Throwable $e) {
            return self::failure('listFavourites', $e);
        }
    }

    /**
     * The Activity tray, newest first — including anything a Tier-3 tool will
     * eventually leave "waiting" for human approval. ActivityService::
     * listAll() IS the tray's watchdog (it evaluates + persists stalled/failed
     * transitions on every call, per its own doc comment), so calling it here
     * has the same side effect the tray's own poll already has; it is not a
     * new one this method introduces. SupervisorService::syncJobActivities()
     * mirrors any bash-supervisor job-ledger change into a tray entry first,
     * matching ActivityHandler::listActivities() exactly.
     *
     * @param int $limit Most-recent entries to return (clamped to 1..200).
     * @return list<array<string,mixed>>|array{error:string}
     */
    public static function listActivities(int $limit = 25): array {
        try {
            try { SupervisorService::syncJobActivities(); }
            catch (\Throwable $e) { /* best-effort mirror; a stale storage_job_* entry beats no list at all */ }

            $limit = max(1, min(200, $limit));
            $all = ActivityService::listAll();
            // Single-wrapper rule (see class doc): return the list directly.
            // AdminMcpTools::call() supplies the one and only 'activities' key.
            return array_slice($all, 0, $limit);
        } catch (\Throwable $e) {
            return self::failure('listActivities', $e);
        }
    }

    /**
     * The plugin's config keys (ConfigService::getConfig() — defaults merged
     * with the saved .cfg), grouped the way a human would scan the
     * Configuration tab, each with a one-line description. There is no
     * existing grouped/described view of these keys to reuse — the
     * Configuration tab (ui/ManagerConfigTab.php) is hand-built HTML with the
     * descriptions embedded as page text, not as data — so the grouping and
     * descriptions below are curated here, sourced from the inline comments
     * already next to each default in ConfigService::getConfig().
     *
     * @return array<string,mixed>
     */
    public static function getSettings(): array {
        try {
            $config = ConfigService::getConfig();
        } catch (\Throwable $e) {
            return self::failure('getSettings', $e, ['groups' => []]);
        }

        $meta = self::settingDescriptions();
        $groups = [];
        foreach ($config as $key => $value) {
            $key = (string)$key;
            $entry = $meta[$key] ?? ['group' => 'other', 'description' => 'A plugin setting with no admin description yet.'];
            $groups[$entry['group']][] = ['key' => $key]
                + self::redactSettingValue($key, is_scalar($value) || $value === null ? $value : json_encode($value))
                + ['description' => $entry['description']];
        }
        return ['groups' => $groups];
    }

    /** Key names that hold a secret (#1196). Matched case-insensitively. */
    private const SECRET_NAME_PATTERN = '/(api_?key|key$|key\d|token|secret|passw(or)?d|pass$|credential|auth|bearer|cookie|private)/i';

    /**
     * Known non-secret switches whose names match the secret pattern. They keep their value only
     * when it is a bool, an int or a short enum word (#1196).
     */
    private const SECRET_NAMED_SWITCHES = [
        'guard_helper_secrets', 'guard_hide_credentials_helpers', 'hub_secret_launcher',
        'notebook_allow_prod_secrets', 'secret_live_sweep', 'secret_mcp_only', 'secret_request_enabled',
        'secret_snapshot_limit_seconds', 'secret_snapshot_redaction',
        'secret_sweep_interval_minutes', 'secret_sweep_limit_seconds',
        'secret_sweep_speed', 'secret_sweep_file_budget', 'secret_sweep_offpeak_start', 'secret_sweep_offpeak_end',
    ];

    /**
     * The one place that decides what an agent may see of a config value (#1196).
     * Returns the field 'value', plus 'redacted' and 'set' when the value is hidden.
     * A key whose name looks secret gets no value. Any other string passes through the
     * redaction service. If redaction fails, the string is hidden (fail closed).
     *
     * @param callable|null $knownSecretsLoader test seam; returns the known-secret map
     * @return array<string,mixed>
     */
    public static function redactSettingValue(string $key, $value, ?callable $knownSecretsLoader = null): array {
        $set = $value !== null && $value !== '' && $value !== false;
        $hide = ['value' => null, 'redacted' => true, 'set' => $set];
        $secretName = (bool)preg_match(self::SECRET_NAME_PATTERN, $key);
        $isSwitch = in_array(strtolower($key), self::SECRET_NAMED_SWITCHES, true);
        if (!is_string($value)) {
            return (!$secretName || $isSwitch || $value === null) ? ['value' => $value] : $hide;
        }
        if ($secretName) {
            if ($isSwitch && preg_match('/^(0|1|on|off|yes|no|true|false|\d{1,9})$/iD', $value)) return ['value' => $value];
            return $hide;
        }
        if ($value === '') return ['value' => $value];
        try {
            require_once __DIR__ . '/RedactionService.php';
            $known = $knownSecretsLoader !== null ? $knownSecretsLoader() : RedactionService::loadKnownSecrets();
            return ['value' => RedactionService::redact($value, $known)];
        } catch (\Throwable $e) {
            return $hide;
        }
    }

    /**
     * One-line, human-facing description + group for every key
     * ConfigService::getConfig() ships a default for. Kept as a plain map
     * (not a config-key registry service) because Tier 1 is read-only and
     * this is the only method that needs it; if Tier 2's aicli_set_setting
     * grows an allow-list, that allow-list should probably become the single
     * source both draw from instead of duplicating this map.
     *
     * @return array<string,array{group:string,description:string}>
     */
    private static function settingDescriptions(): array {
        return [
            // ---- general ----
            'root_path'      => ['group' => 'general', 'description' => 'The default folder offered when a user creates a new workspace.'],
            'user'           => ['group' => 'general', 'description' => 'The Unraid user account that runs agent sessions.'],
            'theme'          => ['group' => 'general', 'description' => 'The terminal color theme.'],
            'font_size'      => ['group' => 'general', 'description' => 'The terminal font size, in pixels.'],
            'enable_tab'     => ['group' => 'general', 'description' => "Shows or hides the AI Cli Agents tab in Unraid's top menu."],
            'workspace_cwd'  => ['group' => 'general', 'description' => 'Where a session runs from: the share path (default), or the pool path for a cache-only share.'],
            'first_run_done' => ['group' => 'general', 'description' => 'Marks the first-run setup wizard as already complete.'],

            // ---- storage paths ----
            'home_storage_path'    => ['group' => 'storage', 'description' => "Where the plugin stores each user's persistent home data."],
            'agent_storage_path'   => ['group' => 'storage', 'description' => "Where the plugin stores each agent's persistent install data."],
            'storage_backend_homes' => ['group' => 'storage', 'description' => 'Home storage: layering keeps homes in compressed layers, passthrough keeps them in plain folders. A change from the Configuration tab converts the homes that are not on the new kind. Setting it here changes only the saved value and converts nothing.'],
            'storage_backend_agents' => ['group' => 'storage', 'description' => 'Agent storage: layering keeps agents in compressed layers, passthrough keeps them in plain folders. New installs use this kind. A change from the Configuration tab converts the agents that are not on the new kind. Setting it here changes only the saved value and converts nothing.'],
            // BOOT_DISK_SPACE.md R4
            'keep_previous_version' => ['group' => 'storage', 'description' => 'Each agent keeps its last version so you can roll back. Turn this off to keep only the version in use and save space on the boot disk.'],

            // ---- schedules ----
            'version_check_schedule'                => ['group' => 'schedules', 'description' => 'How often the plugin checks online for new agent versions.'],
            'version_check_months'                  => ['group' => 'schedules', 'description' => 'How many months of release history the update check keeps.'],
            'health_check_schedule'                 => ['group' => 'schedules', 'description' => 'How often the plugin runs its own health check.'],
            'graceful_close_timeout'                => ['group' => 'schedules', 'description' => 'Seconds the plugin waits for a session to close cleanly before it forces the close.'],

            // ---- storage durability supervisor ----
            'supervisor_enabled'          => ['group' => 'supervisor', 'description' => 'Turns the storage durability supervisor on or off.'],
            'supervisor_tick_seconds'     => ['group' => 'supervisor', 'description' => 'How often the supervisor checks for work, in seconds.'],
            'bake_schedule_minutes'       => ['group' => 'supervisor', 'description' => 'How often the plugin saves unsaved home directory changes automatically, in minutes.'],
            'emergency_bake_compression'  => ['group' => 'supervisor', 'description' => 'Compression method used for an emergency save.'],
            'storage_target_wait_s'       => ['group' => 'supervisor', 'description' => 'Seconds the supervisor waits for a storage device to finish mounting.'],

            // ---- dirty-data pressure thresholds ----
            'dirty_threshold_soft_mb'      => ['group' => 'dirty_pressure', 'description' => 'Unsaved-data size, in MB, that starts a normal save.'],
            'dirty_threshold_soft_pct'     => ['group' => 'dirty_pressure', 'description' => 'Unsaved-data size, as a percent of the layer budget, that starts a normal save.'],
            'dirty_threshold_hard_mb'      => ['group' => 'dirty_pressure', 'description' => 'Unsaved-data size, in MB, that forces an urgent save.'],
            'dirty_threshold_hard_pct'     => ['group' => 'dirty_pressure', 'description' => 'Unsaved-data size, as a percent of the layer budget, that forces an urgent save.'],
            'dirty_threshold_critical_mb'  => ['group' => 'dirty_pressure', 'description' => 'Unsaved-data size, in MB, that blocks new writes until a save finishes.'],
            'dirty_threshold_critical_pct' => ['group' => 'dirty_pressure', 'description' => 'Unsaved-data size, as a percent of the layer budget, that blocks new writes until a save finishes.'],

            // ---- consolidation ----
            'consolidate_max_layers'            => ['group' => 'consolidate', 'description' => 'How many saved layers of a home directory can build up before the plugin must merge them into one.'],

            'consolidate_stage_path'            => ['group' => 'consolidate', 'description' => 'Work folder for storage jobs: a folder on a pool or array disk for temporary copies during a merge or a conversion to plain folders when the boot disk has no room. Empty means the plugin chooses one. Never RAM, never the boot disk.'],

            // BOOT_DISK_SPACE.md R5: caches of plain-folder homes
            'home_cache_location' => ['group' => 'consolidate', 'description' => 'Cache location for plain-folder homes: ram (default) keeps the npm, pip and tool caches of a plain-folder home in RAM, so they do not fill the boot disk; pool keeps them in a folder on a mounted pool. An agent can only propose a change; a person approves it.'],
            'home_cache_path'     => ['group' => 'consolidate', 'description' => 'Cache folder on a pool: the folder under /mnt/<pool> that holds the caches of plain-folder homes when the cache location is pool. When the pool is not mounted, the caches use RAM.'],
            'home_cache_ram_mb'   => ['group' => 'consolidate', 'description' => 'RAM cache size per home, in MB (256 to 8192, default 1024): the most RAM the caches of one plain-folder home can use.'],
            // BOOT_DISK_SPACE.md R6
            'history_move_path'                 => ['group' => 'consolidate', 'description' => 'Folder for moved sessions: a folder under a pool (/mnt/<pool>/...) that receives old conversation sessions moved out of a home. Empty means none is chosen yet. Moved sessions cannot be resumed, and are not reachable while the array is stopped.'],
            'boot_space_early_pct'              => ['group' => 'storage', 'description' => 'Boot drive early warning level, in percent full (50 to 95, default 80). An agent may lower it to warn earlier.'],
            'boot_space_warn_pct'               => ['group' => 'storage', 'description' => 'Boot drive warning level, in percent full (55 to 97, default 85). An agent may lower it to warn earlier.'],
            'boot_space_critical_pct'           => ['group' => 'storage', 'description' => 'Boot drive critical level, in percent full (60 to 99, default 95). An agent may lower it to warn earlier.'],
            'secret_sweep_file_budget'          => ['group' => 'general', 'description' => 'Files one timed secret sweep reads before it pauses (50 to 10000, default 500). The next sweep continues where it stopped. An agent may lower it to be stricter on the CPU, but only a person can raise it.'],
            'boot_write_limit_pct'              => ['group' => 'storage', 'description' => 'Boot disk write limit, in percent full (80 to 99, default 95): the plugin starts no large write to the boot disk, such as an agent upgrade, that would push the use above this. An agent may lower it to be stricter, but only a person can raise it.'],
            'approval_max_open_per_workspace'   => ['group' => 'general', 'description' => 'The most approval requests that one agent workspace may have open at the same time, 0 to 50 (default 5; 0 means no limit). The next request is refused. An identical request joins the open one. An agent may lower it, but only a person can raise it or set 0. A workspace can override it.'],
            'approval_expiry_days'              => ['group' => 'general', 'description' => 'Days after which an approval request that nobody answered ends as Expired and nothing is done, 0 to 365 (default 7; 0 means never). Only a person can change it: an agent cannot, not even to a shorter time. A workspace can override it.'],
            'oc2_model_wait_minutes'            => ['group' => 'general', 'description' => 'Minutes that an OpenCode 2 model may give no answer before the Activity tray shows a notice, 0 to 240 (default 5; 0 turns the notice off). Only a person can change it, in the Settings page.'],
            'oc2_failed_runs_notice'            => ['group' => 'general', 'description' => 'Failed scheduled OpenCode 2 runs in a row before the Activity tray shows a notice about the job, 0 to 20 (default 3; 0 turns the notice off). Only a person can change it, in the Settings page.'],
            'boot_fill_warn_hours'              => ['group' => 'storage', 'description' => 'Warn when the boot drive may fill within this many hours (0 to 72, default 12; 0 turns the warning off). An agent may raise the value but cannot turn the warning off.'],

            // RESPONSIVE_PRIORITY.md
            'opencode2_session_tabs'            => ['group' => 'general', 'description' => 'OpenCode 2 session tabs: off (default) shows one conversation per workspace; on lets OpenCode 2 open its saved tabs again at each start. Applies at the next start. A workspace can override it.'],
            'responsive_priority'               => ['group' => 'general', 'description' => 'Keep the terminal responsive: 1 gives the Unraid web page (nginx, php-fpm, emhttpd) and the plugin terminals (ttyd, tmux) a higher priority, and the plugin background work a lower one. 0 is off (default) and puts every changed process back. Docker containers, virtual machines and array services are never changed. Changes only on the Settings page — an agent cannot change it.'],

            // AGENT_TEMP_FOLDER.md
            'agent_tmp_location'               => ['group' => 'general', 'description' => 'Agent temporary folder: where agent sessions keep temporary files. ram (default) is /tmp, which is memory on Unraid. pool uses the folder agent_tmp_path on a mounted pool or disk (never under /mnt/user). boot uses a folder on the boot disk and only works when the boot disk is internal, not a USB stick. An agent can only propose a change; a person approves it.'],
            'agent_tmp_path'                   => ['group' => 'general', 'description' => 'Agent temporary folder on a pool: a full path under a mounted pool or disk, for example /mnt/cache/agent-tmp. Used when agent_tmp_location is pool. A path under /mnt/user or /mnt/user0 is refused.'],
            'agent_tmp_warn_mb'                => ['group' => 'general', 'description' => 'Warn when agent temporary files in RAM pass this size, in MB (default 1024). The Boot disk space card then shows a warning with a clean-up button.'],
            'ram_disk_warn_pct'                => ['group' => 'general', 'description' => 'Warn when the memory disk "/" of the server is this full, in percent (50 to 98, 0 = never, default 85). An Activity row names the largest temporary folder.'],
            'ram_disk_tell_agent'              => ['group' => 'general', 'description' => '1 (default) sends a Relay message to the workspace whose temporary files fill the memory disk, so it can move or remove them. 0 is off.'],

            // ---- boot integrity ----
            'boot_integrity_strict' => ['group' => 'boot_integrity', 'description' => 'Blocks boot when a storage integrity check fails, instead of only warning.'],

            // ---- logging ----
            'debug_log_max_bytes'      => ['group' => 'logging', 'description' => 'Maximum size of the debug log, in bytes, before it rotates.'],
            'debug_log_format'         => ['group' => 'logging', 'description' => 'Debug log format: plain text, or one JSON record per line.'],
            'perf_trace'               => ['group' => 'logging', 'description' => 'Writes timing lines for slow steps (slow requests, Notebook scans, mount checks) to the performance log and the debug log. Off by default.'],
            'syslog_keep_location'     => ['group' => 'logging', 'description' => 'Where the plugin keeps its copy of the system log, so that it survives a reboot: auto (default: off when Unraid already keeps the syslog with its syslog server or its mirror to the boot disk, else flash), flash (/boot/logs on the boot disk), pool (the folder in syslog_keep_path) or off (no copy).'],
            'syslog_keep_path'         => ['group' => 'logging', 'description' => 'Folder on a pool for the copy of the system log when syslog_keep_location is pool, for example /mnt/cache/system/aicli-logs. The folder must exist. The plugin skips the copy while the pool is not mounted.'],
            'syslog_keep_interval_s'   => ['group' => 'logging', 'description' => 'Seconds between two copies of the system log, 60 to 86400 (default 300). Each copy rewrites up to the last 2 MB of the log.'],

            // ---- agent voice (AGENT_VOICE.md, VOICE_SWITCHES.md) ----
            'voice_enabled' => ['group' => 'voice', 'description' => 'The global voice switch. Off by default. When off, the aicli_speak tool and the speak command both refuse.'],
            'tts_url'       => ['group' => 'voice', 'description' => 'Text-to-speech engine URL. Empty uses the browser\'s own voice; set to switch every tab to engine audio. Changes only on the Settings page, Agent voice — an agent cannot change it.'],
            'tts_voice'     => ['group' => 'voice', 'description' => 'The voice id to ask the engine for (ignored in browser mode).'],
            'tts_speed'     => ['group' => 'voice', 'description' => 'Speech speed, 0.5 (slower) to 2.0 (faster).'],

            // ---- voice input (VOICE_INPUT.md) — the dictation counterpart of the group above ----
            'stt_url'       => ['group' => 'voice', 'description' => 'Speech-to-text (transcription) engine URL. Empty uses the browser\'s own speech recognition; set to send recordings to a transcription server instead. Changes only on the Settings page, Dictation — an agent cannot change it.'],
            'stt_model'     => ['group' => 'voice', 'description' => 'The model name to ask the transcription engine for (ignored in browser mode). Must match a model the engine actually has installed.'],
            'stt_language'  => ['group' => 'voice', 'description' => 'Language hint for transcription. Empty lets the engine detect the language on its own.'],
            'stt_stream_url' => ['group' => 'voice', 'description' => 'Live transcription endpoint: a streaming (websocket) engine, ws:// or wss://. The browser streams the microphone to it and types the words while you speak, with corrections. Empty turns live dictation off. Changes only on the Settings page, Dictation.'],

            // ---- voice mail (VOICE_MAIL.md R8) ----
            'voicemail_max_per_workspace' => ['group' => 'voice', 'description' => 'How many voice mail messages to keep for each workspace, 1 to 500. When a workspace has more, the oldest heard messages go first. Changes only on the Settings page — an agent cannot change it.'],
            'voicemail_max_age_days'      => ['group' => 'voice', 'description' => 'How many days to keep a voice mail message, 1 to 90. Older messages are removed whether they were heard or not. Changes only on the Settings page — an agent cannot change it.'],

            // ---- sub-agent workspaces (AGENT_SPAWN_WORKSPACE.md) — a person changes these on Settings; an agent cannot raise its own limits ----
            'spawn_enabled'          => ['group' => 'spawn', 'description' => 'Let agents start sub-agent workspaces: 1 turns on aicli_spawn_workspace. 0 is off (default). This switch affects only sub-agent creation. Existing workspaces can still report, and aicli_start_workspace can start a closed workspace. Changes only on the Settings page, Sub-agent workspaces — an agent cannot change it.'],
            'spawn_max_children'     => ['group' => 'spawn', 'description' => 'The most sub-agent workspaces that run for one parent workspace at the same time, 1 to 10 (default 8). Changes only on the Settings page.'],
            'spawn_max_total'        => ['group' => 'spawn', 'description' => 'The most sub-agent workspaces that run on this server at the same time, 1 to 20 (default 16). Changes only on the Settings page.'],
            'spawn_max_per_agent'    => ['group' => 'spawn', 'description' => 'The most sub-agent workspaces of one agent kind that run at the same time, 1 to 10 (default 8). Changes only on the Settings page.'],
            'spawn_close_wait_minutes' => ['group' => 'spawn', 'description' => 'Close a reported sub-agent after: the minutes to wait, 1 to 120 (default 10), for a sub-agent that reported but whose screen still looks busy; after that it closes anyway. Changes only on the Settings page.'],
            'spawn_close_force_minutes' => ['group' => 'spawn', 'description' => 'Hard limit for a reported sub-agent: the minutes after its report when the plugin closes it even if its screen looks busy or a close failed, 1 to 120 (default 15). Changes only on the Settings page.'],
            'spawn_allow_unattended' => ['group' => 'spawn', 'description' => 'Let sub-agents run without asking: 1 lets a spawn use the unattended flags of the agent (for example the Codex sandbox bypass), and only in a worktree that the spawn tool made. 0 is off (default). Changes only on the Settings page.'],
            // ---- background jobs (AGENT_BACKGROUND_JOBS.md, #1076) ----
            'background_jobs_enabled' => ['group' => 'background_jobs', 'description' => 'Let workspaces start and control durable background jobs. Default on. A workspace may turn this off. Only a person changes the server setting.'],
            'background_jobs_max_total' => ['group' => 'background_jobs', 'description' => 'Maximum jobs running on this server at one time, 1 to 64 (default 16).'],
            'background_jobs_max_per_workspace' => ['group' => 'background_jobs', 'description' => 'Maximum jobs running for one workspace at one time, 1 to 16 (default 4).'],
            'background_jobs_default_timeout_minutes' => ['group' => 'background_jobs', 'description' => 'Default time limit for a job, 1 to 1440 minutes (default 30).'],
            'background_jobs_max_timeout_minutes' => ['group' => 'background_jobs', 'description' => 'Maximum job time limit, 0 to 1440 minutes (default 120); 0 has no server maximum.'],
            'background_jobs_max_log_bytes' => ['group' => 'background_jobs', 'description' => 'Maximum bytes kept in one job log, 0 to 104857600 (default 20971520); 0 keeps no output.'],
            'background_jobs_retention_days' => ['group' => 'background_jobs', 'description' => 'Days to keep finished job records and logs, 0 to 365 (default 7); 0 keeps them.'],
            'background_jobs_notice_interval_seconds' => ['group' => 'background_jobs', 'description' => 'Minimum seconds between job notices for one workspace, 0 to 3600 (default 30).'],
            'background_jobs_max_regex_chars' => ['group' => 'background_jobs', 'description' => 'Maximum line trigger length, 1 to 256 characters (default 256).'],
            'background_jobs_regex_budget_ms' => ['group' => 'background_jobs', 'description' => 'Time budget for matching one output line, 1 to 50 milliseconds (default 10).'],
            'background_jobs_stop_at_log_cap' => ['group' => 'background_jobs', 'description' => 'Stop a job when its log reaches the cap. Off by default.'],
            'background_jobs_stop_on_close' => ['group' => 'background_jobs', 'description' => 'Stop jobs when the workspace closes. On by default.'],
            'background_jobs_block_finish' => ['group' => 'background_jobs', 'description' => 'Refuse helper task completion while that helper has a running job. On by default.'],
            'background_jobs_allow_parent_notices' => ['group' => 'background_jobs', 'description' => 'Allow a child to request safe status notices for its parent. Off by default.'],
            'background_jobs_voice_notices' => ['group' => 'background_jobs', 'description' => 'Speak a coalesced job completion notice. Off by default.'],
            'background_jobs_quote_line' => ['group' => 'background_jobs', 'description' => 'Quote one redacted matched output line in a notice. On by default.'],
            'background_jobs_ci_enabled' => ['group' => 'background_jobs', 'description' => 'Let helpers run allow-listed CI stages through their parent. Off by default.'],
            'background_jobs_ci_lock_deadline_minutes' => ['group' => 'background_jobs', 'description' => 'Minutes a CI job waits for another CI run on this plugin, 1 to 120 (default 30).'],
            // ---- script runs (AGENT_RUN_ENTRY_POINT.md, #745) — a person changes these on Settings, Script runs; an agent cannot ----
            'run_enabled'            => ['group' => 'run', 'description' => 'Let scripts start agent runs: 1 lets a script on the Authorised scripts list start an agent with aicli-run. 0 is off (default). Changes only on the Settings page, Script runs.'],
            'run_max_concurrent'     => ['group' => 'run', 'description' => 'The most script runs that are open at the same time, 1 to 10 (default 2). Changes only on the Settings page.'],
            'run_daily_budget'       => ['group' => 'run', 'description' => 'The most script runs that start in 24 hours, 1 to 500 (default 6). Changes only on the Settings page.'],
            'run_cooldown_hours'     => ['group' => 'run', 'description' => 'Hours to wait before a run with the same key starts again, 0 to 720 (default 24). Changes only on the Settings page.'],
            'run_approval_hours'     => ['group' => 'run', 'description' => 'Hours that a person has to approve a run that may change things, 1 to 168 (default 24). Changes only on the Settings page.'],
            'run_max_minutes'        => ['group' => 'run', 'description' => 'Minutes before the plugin asks an unreported run to stop, 1 to 1440 (default 60). A script entry can set its own limit. Changes only on the Settings page.'],
            'run_keep_open'          => ['group' => 'run', 'description' => 'Keep a script run workspace open after it reports by default (default on). Changes only on the Settings page.'],
            'run_keep_open_hours'    => ['group' => 'run', 'description' => 'Hours after a report or time limit before the plugin closes a retained run workspace, 0 to 720 (default 24; 0 means never). Changes only on the Settings page.'],
            'run_notify_routine'     => ['group' => 'run', 'description' => 'Raise an Unraid notification when a run starts and reports done: 1 is on (default), 0 is off. Warnings are always sent. Changes only on the Settings page.'],
            'run_stray_sweep'        => ['group' => 'run', 'description' => 'Stop a process of the run user (aicli-run) that runs outside every restricted view: 1 is on (default), 0 is off. Changes only on the Settings page, Script runs.'],
            'run_temp_root'          => ['group' => 'run', 'description' => 'Folder that holds the temporary folders of aicli-run --temp. Empty (default) means the appdata folder of Unraid on its pool, plus /_tmp/aicliagents-runs. Never under /mnt/user. Changes only on the Settings page.'],
            'run_temp_keep_hours'    => ['group' => 'run', 'description' => 'Hours that a temporary run folder stays after its run closed, 1 to 720 (default 24). Changes only on the Settings page.'],
            // HUMAN_ACTOR_IDENTITY.md
            'human_display_name'    => ['group' => 'general', 'description' => 'The name shown after the Unraid login in the records of who acted, for example "root (John)". Empty shows the login only. Changes only on the Settings page, General, Advanced.'],

            // ---- notebook (ARTEFACTS.md) — a person changes these on Settings, Notebook; an agent cannot ----
            'notebook_enabled'            => ['group' => 'notebook', 'description' => 'The Notebook drawer and the artefact tools. 1 is on (default), 0 is off. Changes only on the Settings page, Notebook — an agent cannot change it.'],
            'wiki_page_enabled'           => ['group' => 'notebook', 'description' => 'Show the Wiki as its own page in the Unraid Tasks menu. 0 is off (default). Changes only on the Settings page, Notebook — an agent cannot change it.'],
            'notebook_auto_open'          => ['group' => 'notebook', 'description' => 'Open the Notebook drawer by itself when an agent asks (open:true on create). 0 is off (default). Changes only on the Settings page, Notebook.'],
            'notebook_folder'             => ['group' => 'notebook', 'description' => 'The folder name of the notebook inside each project folder (default notebook). Changes only on the Settings page, Notebook.'],
            'notebook_allow_prod_secrets' => ['group' => 'notebook', 'description' => 'Allow a connection card to hold a value that looks like a production key. 0 is off (default). Changes only on the Settings page, Notebook.'],
            'notebook_spoken_notice'      => ['group' => 'notebook', 'description' => 'Speak a short notice when an agent adds something that needs the person. 0 is off (default). Changes only on the Settings page, Notebook.'],
            // ---- notices (NOTICE_ROUTING.md, #1310) — a person changes these on Settings; an agent cannot ----
            'notice_push_level'           => ['group' => 'notices', 'description' => 'Which notices of the plugin also go to Unraid (a pop-up and a bell entry): urgent_and_needs_me (default), urgent_only, everything or none. Every notice is in the Activity tray whatever this says. Changes only on the Settings page — an agent cannot change it.'],
            'notice_push_approvals'       => ['group' => 'notices', 'description' => 'Send an Unraid notification when an agent or a script waits for Approve or Reject: 1 is on (default), 0 is off. The item is always in the Activity tray. Changes only on the Settings page — an agent cannot change it.'],
            // ---- Activity tray (NOTICE_TRAY_SETTINGS.md, #1311) — a person changes these on Settings, Notices and Activity tray; an agent cannot ----
            'tray_scope'                  => ['group' => 'notices', 'description' => 'What the Activity tray shows: needs_me (default: only approvals, secret requests, urgent warnings and the tasks that the person starts, until they end well) or all (all activity). Each tray_ key below is an exception, or auto. A workspace can override it. Changes only on the Settings page — an agent cannot change it.'],
            'tray_agent_changes'          => ['group' => 'notices', 'description' => 'Which agent changes the Activity tray shows: auto (default, as tray_scope says), show, settings (only settings and protections) or hide. A workspace can override it. Changes only on the Settings page — an agent cannot change it.'],
            'tray_agent_cross_workspace'  => ['group' => 'notices', 'description' => 'Which agent actions on a workspace that is not a helper of that agent (typing into it or stopping it) the Activity tray shows: auto (default, as tray_scope says), show (always) or follow (use the choice of Changes made by agents). They stay in the event history in every case. A workspace can override it. Changes only on the Settings page — an agent cannot change it.'],
            'tray_notebook_updates'       => ['group' => 'notices', 'description' => 'Which Notebook updates by agents the Activity tray shows: auto (default, as tray_scope says), follow (the Notebook notice setting), all, needs_you or none. A workspace can override it. Changes only on the Settings page — an agent cannot change it.'],
            'tray_background_jobs'        => ['group' => 'notices', 'description' => 'Which background jobs the Activity tray shows: auto (default, as tray_scope says), show, problems (only a failed, timed out or interrupted job) or hide. A workspace can override it. Changes only on the Settings page — an agent cannot change it.'],
            'tray_continues'              => ['group' => 'notices', 'description' => 'Which Continue and wake-up rows the Activity tray shows: auto (default, as tray_scope says), problems (a missed or dropped wake-up and a workspace that stopped again), show or hide. A workspace can override it. Changes only on the Settings page — an agent cannot change it.'],
            'tray_quota_holds'            => ['group' => 'notices', 'description' => 'Which usage-limit hold rows the Activity tray shows: auto (default, as tray_scope says), show, problems or hide. A workspace can override it. Changes only on the Settings page — an agent cannot change it.'],
            'tray_relay_waiting'          => ['group' => 'notices', 'description' => 'Whether the Activity tray shows a Relay message that waits for a busy workspace: auto (default, as tray_scope says), show or hide. The message is delivered as before. A workspace can override it. Changes only on the Settings page — an agent cannot change it.'],
            'tray_helpers'                => ['group' => 'notices', 'description' => 'Which helper workspace rows the Activity tray shows: auto (default, as tray_scope says), show, problems (only a helper that passed its time limit) or hide. A workspace can override it. Changes only on the Settings page — an agent cannot change it.'],
            'tray_guard_routine'          => ['group' => 'notices', 'description' => 'Which routine protection records the Activity tray shows: auto (default, as tray_scope says), show, daily (one line a day with the count) or hide. A workspace can override it. Changes only on the Settings page — an agent cannot change it.'],
            'tray_starts'                 => ['group' => 'notices', 'description' => 'Which workspace start rows the Activity tray shows: auto (default, as tray_scope says), slow (a slow or unattended start) or failures (only a start that failed). Changes only on the Settings page — an agent cannot change it.'],
            'tray_maintenance'            => ['group' => 'notices', 'description' => 'Which automatic maintenance rows the Activity tray shows: auto (default, as tray_scope says), show or problems. A job that a person starts always shows. Changes only on the Settings page — an agent cannot change it.'],
            'tray_remote'                 => ['group' => 'notices', 'description' => 'Which rows about the phone app and linked boxes the Activity tray shows: auto (default, as tray_scope says), show, problems or hide. Changes only on the Settings page — an agent cannot change it.'],
            'notebook_change_notices'     => ['group' => 'notebook', 'description' => 'Which Notebook changes tell the person (banner, tab label, spoken notice, opening by itself): all (default), needs_you (only items that need the person) or none. Changes only on the Settings page, Notebook.'],
            'notebook_draft_expiry_days'  => ['group' => 'notebook', 'description' => 'Days a page in the Working area can stay idle before it moves to the Archive (never deleted). 14 is the default, 0 turns it off. Pinned, kept and locked pages never move. Changes only on the Settings page, Notebook.'],
            'notebook_draft_expiry_enabled' => ['group' => 'notebook', 'description' => 'Switch for the draft expiry: 1 (default) lets idle Working pages move to the Archive, 0 turns it off. Changes only on the Settings page, Notebook.'],
            'notebook_saved_searches_enabled' => ['group' => 'notebook', 'description' => 'Switch for saved searches in the Notebook: 1 is on (default), 0 is off. Changes only on the Settings page, Notebook.'],
            'notebook_share_enabled'      => ['group' => 'notebook', 'description' => 'Switch for sharing pages with other workspaces: 1 is on (default), 0 is off. Changes only on the Settings page, Notebook.'],
            'notebook_history_diff_enabled' => ['group' => 'notebook', 'description' => 'Switch for the diff between two revisions of a page: 1 is on (default), 0 is off. Changes only on the Settings page, Notebook.'],
            'notebook_preview_mode'       => ['group' => 'notebook', 'description' => 'Which addresses a link card may preview: lan (default: your own network, localhost and .local), list (only the allow-list) or off. Changes only on the Settings page, Notebook.'],
            'notebook_preview_allow'      => ['group' => 'notebook', 'description' => 'Extra hosts a link card may preview: host names, *.suffix, IP addresses or ranges like 10.0.0.0/8, separated by commas. Changes only on the Settings page, Notebook.'],
            'notebook_journal'            => ['group' => 'notebook', 'description' => 'The agent journal: 1 lets agents add short "what I did and why" lines to the page Agent journal with aicli_journal_artefact. 0 is off (default) and the tool refuses. Changes only on the Settings page, Notebook.'],
            'notebook_quiet_hours'        => ['group' => 'notebook', 'description' => 'Quiet hours for the spoken notice, written HH:MM-HH:MM in server local time, for example 22:00-07:00 (it may cross midnight). Empty means no quiet hours. During quiet hours no notebook notice is spoken. Changes only on the Settings page, Notebook.'],

            // ---- SETTINGS_2026_11.md (#1005), SHFS_RECURSIVE_READ_GUARD.md (#972), WORKSPACE_MOVE_BETWEEN_SERVERS.md (#982), CODEX_REMOTE_APP.md (#974), AGENT_RUN_ENTRY_POINT.md: a person changes these on Settings; an agent cannot loosen them ----
            'spawn_max_minutes'            => ['group' => 'spawn', 'description' => 'Time limit for a sub-agent, in minutes: 0 is no limit (default), 1 to 1440. Changes only on the Settings page.'],
            'spawn_on_timeout'             => ['group' => 'spawn', 'description' => 'What happens when a sub-agent passes its time limit: notify (default) tells the parent, stop closes it and keeps its worktree, close closes it. Changes only on the Settings page.'],
            'spawn_allowed_agents'         => ['group' => 'spawn', 'description' => 'The agent kinds that may run as sub-agents, as a comma list of agent ids. Empty (default) allows every installed agent. Changes only on the Settings page.'],
            'spawn_allow_nested'           => ['group' => 'spawn', 'description' => 'Let a sub-agent start its own sub-agents: 1 allows it, 0 is off (default). Changes only on the Settings page.'],
            'spawn_command_level'          => ['group' => 'spawn', 'description' => 'Commands a parent may send its sub-agents without asking the person: all, safe (default: a model or effort switch, a read-only view, or the trust answer for a folder the plugin made), ask (every command asks) or none (every command is refused). Changes only on the Settings page.'],
        ] + FeatureSwitches::settingDescriptions(); // FEATURE_SWITCHES.md (#1010): the switches of the non-core features
    }

    /**
     * A bounded, filtered tail of the debug log — the log every service
     * writes to via LogService::log() — returned as STRUCTURED records
     * rather than raw text. The plugin writes this log itself and knows its
     * exact shape (see LogService::log()), so the tool should let a caller
     * query around that known structure instead of handing a model a wall of
     * text to re-parse itself.
     *
     * Each record is shaped:
     *   ['ts' => '2026-09-08 22:24:07', 'level' => 'INFO', 'context' => 'ConfigService',
     *    'trace' => 'a916e8bb'|null, 'message' => 'saveWorkspaces ok: ...']
     * for a line matching LogService::log()'s text format ("[ts] [LEVEL]
     * [context] [t:id] message", trace tag optional) or its JSONL format
     * (debug_log_format=jsonl). A line matching neither shape — a raw
     * multi-line continuation (a stack trace, spliced command output), or
     * anything written by something other than LogService::log() — is never
     * dropped and never throws parseLogLine(): it comes back with
     * ts/level/context/trace all null and the WHOLE raw line as 'message',
     * so it still survives readably instead of vanishing or crashing the
     * tool.
     *
     * The $context filter now matches the PARSED context field
     * (case-insensitive substring) — the whole point of parsing — rather
     * than a regex re-extraction of the same tag on every call.
     *
     * Every record's message is scrubbed through RedactionService::redact()
     * before it leaves this method — the same known-secret + pattern scrub
     * the diagnostics support bundle applies — because an agent's own log
     * line can legitimately contain a value that matches a vault entry (e.g.
     * a failed-auth line echoing what was sent), and secrets must never
     * round-trip through an admin tool.
     *
     * @param string $context Case-insensitive substring match on the parsed
     *                        'context' field. Empty = no filter.
     * @param int    $lines   Records to return after filtering, hard-capped
     *                        at MAX_LOG_LINES regardless of what is requested.
     * @return array<string,mixed>
     */
    public static function getLogs(string $context = '', int $lines = 100): array {
        try {
            $lines = max(1, min(self::MAX_LOG_LINES, $lines ?: 100));
            $logFile = self::logFiles()['debug'];
            if (!file_exists($logFile)) {
                return ['records' => [], 'count' => 0];
            }

            // Same 2000-raw-line scan bound TerminalHandler::getLog() uses: a
            // context filter never forces a read of the whole (rotated, so
            // already size-bounded) file.
            $raw = UtilityService::tail($logFile, 2000);
            $records = array_map([self::class, 'parseLogLine'], $raw);

            $context = trim($context);
            if ($context !== '') {
                $needle = strtolower($context);
                $records = array_values(array_filter($records, function (array $rec) use ($needle): bool {
                    return $rec['context'] !== null && str_contains(strtolower($rec['context']), $needle);
                }));
            }

            $records = array_slice($records, -$lines);

            // Loaded once for the whole batch rather than per record —
            // loadKnownSecrets() reads the vault + every workspace secrets
            // file from disk.
            $knownSecrets = RedactionService::loadKnownSecrets();
            foreach ($records as &$rec) {
                $rec['message'] = RedactionService::redact(
                    mb_convert_encoding($rec['message'], 'UTF-8', 'UTF-8'),
                    $knownSecrets
                );
            }
            unset($rec);

            return [
                'records' => $records,
                'count'   => count($records),
            ];
        } catch (\Throwable $e) {
            return self::failure('getLogs', $e, ['records' => [], 'count' => 0]);
        }
    }

    /**
     * Parse one raw debug-log line into a structured record. Handles both
     * formats LogService::log() can write:
     *   text  — "[ts] [LEVEL] [context] [t:traceId] message" (trace tag optional;
     *            LEVEL is one of INFO / ERR! / WARN / DBUG — the exact strings
     *            LogService::log() emits, not a guess)
     *   jsonl — {"ts","lvl","ctx","trace","msg"} (debug_log_format=jsonl)
     * A line matching neither shape is NEVER dropped and NEVER throws: it
     * comes back with ts/level/context/trace all null and the whole raw line
     * as 'message' — see the getLogs() doc comment for why that matters.
     *
     * @return array{ts:?string,level:?string,context:?string,trace:?string,message:string}
     */
    private static function parseLogLine(string $line): array {
        $line = rtrim($line, "\r\n");

        if ($line !== '' && $line[0] === '{') {
            $j = json_decode($line, true);
            if (is_array($j) && array_key_exists('msg', $j)) {
                return [
                    'ts'      => isset($j['ts']) ? (string)$j['ts'] : null,
                    'level'   => isset($j['lvl']) ? (string)$j['lvl'] : null,
                    'context' => isset($j['ctx']) ? (string)$j['ctx'] : null,
                    'trace'   => !empty($j['trace']) ? (string)$j['trace'] : null,
                    'message' => (string)$j['msg'],
                ];
            }
            // Not the expected JSONL shape — falls through to the raw
            // fallback below, same as any other unparseable line.
        }

        // Text format: "[timestamp] [LEVL] [Context] [t:id] message" — the
        // trace tag is optional (TraceContext::getId() may be null).
        if (preg_match('/^\[([^\]]*)\]\s\[(INFO|ERR!|WARN|DBUG)\]\s\[([^\]]*)\](?:\s\[t:([a-z0-9]{4,16})\])?\s(.*)$/s', $line, $m)) {
            return [
                'ts'      => $m[1],
                'level'   => $m[2],
                'context' => $m[3],
                'trace'   => $m[4] !== '' ? $m[4] : null,
                'message' => $m[5],
            ];
        }

        return ['ts' => null, 'level' => null, 'context' => null, 'trace' => null, 'message' => $line];
    }

    // ------------------------------------------------------------------
    // EVENTS (read) — docs/specs/PLUGIN_EVENT_LEDGER_AND_SUBSCRIPTIONS.md
    // (2026-09-11), R3/R4/R5/R8. All three tools are TIER 1 (read): a
    // subscription writes only the caller's own file, never plugin state,
    // and a read never deletes — ack only advances the calling session's own
    // cursor. Every method resolves the session from AICLI_SESSION_ID; there
    // is no caller-supplied session id, the same rule the Relay tools use.
    // ------------------------------------------------------------------

    /**
     * Register the event kinds (and optional filter) this session wants to
     * see. `kinds: []` clears the subscription. `replace: false` merges
     * `kinds` into whatever is already subscribed.
     *
     * @return array<string,mixed>
     */
    public static function subscribeEvents(array $kinds, array $filter = [], bool $replace = true): array {
        try {
            $sid = CallerIdentity::sessionId();
            if ($sid === '') return ['error' => 'No session id — this tool can only be called from a running workspace.'];
            if (!class_exists('\\AICliAgents\\Services\\EventSubscriptionStore')) {
                return ['error' => 'The event subscription store is unavailable.'];
            }

            $result = EventSubscriptionStore::subscribe($sid, $kinds, $filter, $replace);
            if (!($result['ok'] ?? false)) {
                return ['error' => (string)($result['error'] ?? 'Could not save the subscription.')];
            }

            $head = class_exists('\\AICliAgents\\Services\\EventLedger') ? EventLedger::headSeq() : 0;
            return ['subscription' => $result['subscription'], 'head_seq' => $head];
        } catch (\Throwable $e) {
            return self::failure('subscribeEvents', $e);
        }
    }

    /**
     * Events after `sinceSeq` (default: this session's stored cursor)
     * matching `kinds` (default: the stored subscription) and the stored
     * filter, oldest first. `ack` (default true) advances the cursor to the
     * last event scanned, including non-matching events. A reboot reset is
     * acknowledged on the first read, even when no event matches. An
     * unsubscribed session with no explicit `kinds`
     * gets an empty result, never the whole ledger.
     *
     * @param string[]|null $kinds
     * @return array<string,mixed>
     */
    public static function getEvents(?int $sinceSeq = null, ?array $kinds = null, int $limit = 100, bool $ack = true): array {
        $empty = ['events' => [], 'next_seq' => 0, 'truncated' => false, 'gap' => false, 'oldest_seq' => 0, 'head_seq' => 0, 'reset' => false];
        try {
            $sid = CallerIdentity::sessionId();
            if ($sid === '') return ['error' => 'No session id — this tool can only be called from a running workspace.'];
            if (!class_exists('\\AICliAgents\\Services\\EventLedger') || !class_exists('\\AICliAgents\\Services\\EventSubscriptionStore')) {
                return $empty;
            }

            $sub = EventSubscriptionStore::load($sid);
            $effectiveKinds = $kinds !== null ? array_values(array_filter($kinds, 'is_string')) : $sub['kinds'];
            $filter = $sub['filter'];

            $liveBoot = EventLedger::bootId();
            $storedBoot = (string)($sub['cursor']['boot_id'] ?? '');
            $reset = $storedBoot !== '' && $storedBoot !== $liveBoot;
            $since = $sinceSeq ?? ($reset ? 0 : (int)($sub['cursor']['seq'] ?? 0));

            if ($effectiveKinds === []) {
                if ($ack && $reset) EventSubscriptionStore::ack($sid, $since, $liveBoot);
                return [
                    'events' => [], 'next_seq' => $since, 'truncated' => false, 'gap' => false,
                    'oldest_seq' => EventLedger::oldestSeq(), 'head_seq' => EventLedger::headSeq(), 'reset' => $reset,
                ];
            }

            $filterFn = function (array $event) use ($effectiveKinds, $filter): bool {
                $kind = (string)($event['kind'] ?? '');
                $matched = false;
                foreach ($effectiveKinds as $pattern) {
                    if (EventLedger::kindMatches($pattern, $kind)) { $matched = true; break; }
                }
                if (!$matched) return false;
                if (isset($filter['workspaceId']) && (string)($event['subject']['workspaceId'] ?? '') !== $filter['workspaceId']) return false;
                if (isset($filter['agentId'])) {
                    $agentMatch = (string)($event['subject']['agentId'] ?? '') === $filter['agentId']
                        || (string)($event['actor']['agentId'] ?? '') === $filter['agentId'];
                    if (!$agentMatch) return false;
                }
                if (isset($filter['actor']) && (string)($event['actor']['type'] ?? '') !== $filter['actor']) return false;
                return true;
            };

            $limit = max(1, min(500, $limit ?: 100));
            $result = EventLedger::read($since, $limit, $filterFn);
            $result['reset'] = $reset;

            if ($ack && ((int)$result['next_seq'] > $since || $reset)) {
                EventSubscriptionStore::ack($sid, (int)$result['next_seq'], $liveBoot);
            }

            return $result;
        } catch (\Throwable $e) {
            return self::failure('getEvents', $e, $empty);
        }
    }

    /**
     * Set this session's cursor directly (read-then-commit, for a caller
     * that peeked with `ack: false` and now wants to commit what it acted on).
     *
     * @return array<string,mixed>
     */
    public static function ackEvents(int $seq): array {
        try {
            $sid = CallerIdentity::sessionId();
            if ($sid === '') return ['error' => 'No session id — this tool can only be called from a running workspace.'];
            if (!class_exists('\\AICliAgents\\Services\\EventSubscriptionStore') || !class_exists('\\AICliAgents\\Services\\EventLedger')) {
                return ['error' => 'The event subscription store is unavailable.'];
            }

            $bootId = EventLedger::bootId();
            $seq = max(0, $seq);
            if (!EventSubscriptionStore::ack($sid, $seq, $bootId)) {
                return ['error' => 'Could not save the cursor.'];
            }
            return ['cursor' => ['boot_id' => $bootId, 'seq' => $seq]];
        } catch (\Throwable $e) {
            return self::failure('ackEvents', $e);
        }
    }

    /**
     * Best-effort ledger append for a Tier 2 setter that has no nchan channel
     * of its own (PLUGIN_EVENT_LEDGER_AND_SUBSCRIPTIONS.md R1/R7 — "settings
     * changed" and "one env var changed" are facts with no publisher today).
     * Never throws, and a missing EventLedger (a unit test that loads
     * AdminService in isolation) is silently skipped — the setter's own
     * success is never affected by this being best-effort.
     */
    private static function emitEvent(string $kind, array $subject, string $summary, array $data = []): void {
        if (!class_exists('\\AICliAgents\\Services\\EventLedger')) return;
        try {
            EventLedger::append($kind, $subject, $summary, $data);
        } catch (\Throwable $e) {
            // Best-effort — see doc comment above.
        }
    }

    // ------------------------------------------------------------------
    // TIER 2 — change (docs/specs/PLUGIN_MANAGEMENT_TOOLS.md, 2026-09-09).
    // Every method below WRITES, but only through the exact service call its
    // matching AJAX handler already uses (see the class doc's "Tier 2" note).
    // A refusal returns ['error' => '...'] — the same convention as failure()
    // — never a thrown exception and never a partial write.
    // ------------------------------------------------------------------

    /**
     * The Tier 2 allow-list for aicli_set_setting, spelled out as a constant per
     * PLUGIN_MANAGEMENT_TOOLS.md's non-negotiable #4: "Only keys that are safe for
     * an agent to change." Every key has a fixed enum, range or path rule. The
     * storage paths in A6 are limited to folders under mounted pools. Changes to
     * home_cache_location and agent_tmp_location require a person-approved proposal.
     * Other allowed keys include:
     *   - theme / font_size: terminal display only (font_size bounds mirror the
     *     Configuration tab's own <input min="8" max="32">, ManagerConfigTab.php).
     *   - debug_log_format: log shape only.
     * Deliberately EXCLUDED, per the spec's own examples and beyond: the main
     * persistence paths (home_storage_path/agent_storage_path), the user account (user), anything
     * that starts a storage/consolidate operation or changes a dirty-data
     * threshold, the supervisor switch/cadence, boot-integrity checks, and BOTH
     * cron-schedule keys — the latter are written verbatim into a crontab file
     * (ConfigService::updateVersionCheckCron/updateHealthCheckCron) with no
     * shell-metacharacter filtering, so accepting a schedule string from a model
     * would be a cron-injection vector, not merely a "coarse-grained" setting.
     * Each value is either an enum (exact string match), a ['min','max'] integer
     * range, a ['minf','maxf'] float range, or a ['regex'=>...,'hint'=>...] pattern
     * (AGENT_VOICE.md R3's three cfg keys — a URL and a voice id are not enum- or
     * integer-range-shaped); enforced by settingAllowedValue() below.
     *
     * AGENT_VOICE.md R3: tts_url/tts_voice/tts_speed are here; tts_api_key is
     * DELIBERATELY absent — it lives only in secrets.cfg and is reachable only
     * from the Manager Settings `save_voice_settings` AJAX action, never from
     * this Tier 2 tool or the CLI.
     *
     * REVIEW_2026-09-13_EVENTS_AND_SECURITY.md S1: `tts_url` MUST stay on this
     * allow-list — VoiceHandler::saveVoiceSettings() (the Settings page's own
     * `save_voice_settings` AJAX action, operator, CSRF-checked) calls THIS
     * method, `AdminService::setSetting('tts_url', …)`, directly, and must
     * keep working exactly as before. The refusal an AGENT sees lives one
     * layer UP, in AdminMcpTools' dispatch of `aicli_set_setting` (and the
     * CLI `set-setting` verb routes through that same dispatch) — it refuses
     * `tts_url` by name, before ever calling this method, so the Settings
     * page's own direct call here is never touched. Do not add a `tts_url`
     * special case in THIS method — a 2026-09-13 attempt to do exactly that
     * broke `save_voice_settings` (VoiceHandlerTest), since it calls this
     * method directly, not through the tool dispatch.
     *
     * VOICE_SWITCHES.md R1: voice_enabled joins the same group — a plain
     * '0'/'1' switch, so it uses the enum-array rule shape like theme,
     * not tts_url's regex or tts_speed's float-range.
     *
     * VOICE_INPUT.md R1: stt_url/stt_model/stt_language are the input-side
     * counterparts — stt_url mirrors tts_url's own regex+hint shape exactly
     * (same URL grammar, same allowEmpty=browser-mode meaning). stt_model
     * WIDENS the plain `\w`/`.`/`-` shape the requirement first named to also
     * allow a `/` (2026-09-13, after verifying the recommended engine): a
     * self-hosted transcription engine such as Speaches names its models
     * with a vendor path, e.g. `Systran/faster-whisper-small` — that is the
     * exact, real value the README tells an operator to type into the Model
     * field, and it must round-trip through this SAME allow-list
     * `save_voice_settings` (the Settings page) calls, so the regex must
     * accept it; still no whitespace or shell/HTML metacharacters. `#...#`
     * delimiters (not `/.../`) because the pattern itself now contains a
     * literal `/`. stt_language a short IETF-ish tag or empty (detect). Like
     * tts_url (S1 above), stt_url STAYS on this allow-list for the Settings
     * page's own direct `AdminService::setSetting('stt_url', …)` call — the
     * AGENT-facing refusal is a TOOL-layer check in AdminMcpTools' dispatch
     * of `aicli_set_setting`, mirroring the tts_url refusal exactly.
     *
     * @var array<string,array<int,string>|array{min:int,max:int}|array{minf:float,maxf:float}|array{regex:string,hint:string,allowEmpty?:bool}>
     */
    private const SETTINGS_ALLOWLIST = [
        'theme'            => ['dark', 'light', 'solarized'],
        'font_size'        => ['min' => 8, 'max' => 32],
        'debug_log_format' => ['text', 'jsonl'],
        'voice_enabled'    => ['0', '1'],
        'tts_url'          => ['regex' => '#^https?://[^\s/]+(/v1)?/?$#iD', 'allowEmpty' => true, 'hint' => "empty (browser mode), or an http(s) URL with no path beyond an optional '/v1'"],
        'tts_voice'        => ['regex' => '/^[a-z][a-z0-9_]{0,63}$/D', 'hint' => 'a lowercase voice id (letters, digits, underscore)'],
        'tts_speed'        => ['minf' => 0.5, 'maxf' => 2.0],
        'stt_url'          => ['regex' => '#^https?://[^\s/]+(/v1)?/?$#iD', 'allowEmpty' => true, 'hint' => "empty (browser mode), or an http(s) URL with no path beyond an optional '/v1'"],
        'stt_model'        => ['regex' => '#^[\w.\-/]{1,64}$#D', 'hint' => "a model name the engine lists (letters, digits, . _ - and, for a vendor-style id, /, e.g. Systran/faster-whisper-small)"],
        'stt_language'     => ['regex' => '/^[a-z]{2,3}(-[A-Za-z]{2,4})?$/D', 'allowEmpty' => true, 'hint' => 'empty (detect), or a short language tag such as en or en-US'],
        // VOICE_LIVE_ENGINE.md R1 (#731).
        'stt_stream_url'   => ['regex' => '#^wss?://[^\s/]+(/[\w./-]*)?$#iD', 'allowEmpty' => true, 'hint' => "empty (off), or a ws:// or wss:// URL such as ws://192.168.1.9:8012"],
        // VOICE_MAIL.md R8: a retention POLICY for kept messages (text only, a few
        // hundred bytes each). The upper bounds keep the store small on Flash;
        // VoiceMailService::HARD_MAX_TOTAL still caps the whole store at 2000.
        'voicemail_max_per_workspace' => ['min' => 1, 'max' => 500],
        'voicemail_max_age_days'      => ['min' => 1, 'max' => 90],

        // HOME_BACKUP.md #287: since the per-home redesign these six global keys
        // are only the SEED a home with no settings file of its own inherits
        // once (HomeBackupSettingsService); they never overwrite a home's own
        // settings.
        // HOME_BACKUP.md "Settings (cfg keys)": these six are lower-risk than the
        // EXCLUDED home_storage_path/agent_storage_path above — a backup target is
        // a DESTINATION for a copy, never where live data lives, so a bad value
        // here cannot strand a session's real home the way a bad storage path
        // could. backup_schedule is deliberately NOT a raw cron string (unlike
        // version_check_schedule/health_check_schedule, which this class's own
        // header comment excludes for exactly that reason) — its tight regex
        // accepts only 'off'/'daily:HH:MM'/'weekly:D:HH:MM', which
        // BackupCronService::parseScheduleToCron() then turns into the real cron
        // expression server-side, so there is no cron-injection surface here.
        'backup_target'       => ['regex' => '#^/\S+$#D', 'allowEmpty' => true, 'hint' => "empty, or an absolute path with no whitespace to a non-FUSE backup target (the default a home without backup settings of its own inherits once; each home's own folder is set with Backup on its Home card)"],
        'backup_quiesce'      => ['cold', 'warm'],
        'backup_keep'         => ['min' => 1, 'max' => 50],
        'backup_schedule'     => ['regex' => '#^(off|daily:([01]\d|2[0-3]):([0-5]\d)|weekly:[0-6]:([01]\d|2[0-3]):([0-5]\d))$#D', 'hint' => "'off', 'daily:HH:MM', or 'weekly:D:HH:MM' (D is 0-6, Sunday=0)"],
        'backup_excludes'     => ['regex' => "#^[A-Za-z0-9_./*\r\n -]*$#D", 'allowEmpty' => true, 'hint' => 'a newline-separated list of relative glob patterns (letters, digits, . / * - _ and spaces only)'],
        'backup_nudge_working' => ['0', '1'],

        // GitHub #37: the copy of the system log. Like backup_target, a destination for a copy,
        // never where live data lives. setSetting() also applies the cache-folder rule of
        // HomeCacheService::normalisePath() to syslog_keep_path, so a refused folder is reported.
        'syslog_keep_location'   => ['auto', 'flash', 'pool', 'off'],
        'syslog_keep_path'       => ['regex' => '#^/mnt/\S+$#D', 'allowEmpty' => true, 'hint' => 'empty, or a folder under /mnt/<pool>, for example /mnt/cache/system/aicli-logs (not /mnt/user, an array disk, or an unassigned or remote disk)'],
        'syslog_keep_interval_s' => ['min' => 60, 'max' => 86400],

        // WORKSPACE_UPLOAD_MULTI_CHUNKED.md R3: a size POLICY only — it never
        // moves data or changes where it lives, so it belongs in this
        // cosmetic/verbosity-style group. A whole number of bytes, or '0' for
        // no cap (the Settings page shows/edits it in MB and converts).
        'upload_max_bytes' => ['regex' => '/^[0-9]+$/D', 'hint' => 'a whole number of bytes, or 0 for no limit'],

        // AGENT_SELF_SERVICE.md R6: preferences with no effect on where data lives.
        // NOT here, on purpose: admin_tools_enabled (an agent must not widen or
        // switch off its own tool surface), storage paths, the user, schedules and
        // every *_API_KEY.
        'auto_continue_on_restart'        => ['0', '1'],
        // QUOTA_INJECTION_HOLD.md: an agent may turn the hold on; it may not turn it off (see SETTING_DIRECTION).
        'quota_injection_hold'            => ['0', '1'],
        'transient_error_continue'        => ['recommended', 'all', 'off'],
        'transient_error_backoff_minutes' => ['regex' => '/^(?:[1-9]\d?|1[01]\d|120)(?:,(?:[1-9]\d?|1[01]\d|120)){0,2}$/D', 'hint' => 'one to three whole minutes from 1 to 120, separated by commas (for example 1,5,15)'],
        'transient_error_max_continues'   => ['min' => 0, 'max' => 10],
        'relay_gate_sampling_enabled'     => ['0', '1'],
        // STORAGE_AGENT_TOOLS.md A6: paths must point inside a mounted pool.
        'home_cache_path'                 => ['regex' => '#^$|^/mnt/[A-Za-z0-9._-]+/[A-Za-z0-9._ /+-]+$#D', 'allowEmpty' => true, 'hint' => 'empty, or a folder under a mounted pool; not /boot or /mnt/user'],
        'home_cache_ram_mb'               => ['min' => 256, 'max' => 8192],
        'agent_tmp_path'                  => ['regex' => '#^$|^/mnt/[A-Za-z0-9._-]+/[A-Za-z0-9._ /+-]+$#D', 'allowEmpty' => true, 'hint' => 'empty, or a folder under a mounted pool; not /boot or /mnt/user'],
        'history_move_path'               => ['regex' => '#^$|^/mnt/[A-Za-z0-9._-]+/[A-Za-z0-9._ /+-]+$#D', 'allowEmpty' => true, 'hint' => 'empty, or a folder under a mounted pool; not /boot or /mnt/user'],
        // STORAGE_AGENT_TOOLS.md A6: Part B owns the settings page behaviour.
        'boot_space_early_pct'            => ['min' => 50, 'max' => 95],
        'boot_space_warn_pct'             => ['min' => 55, 'max' => 97],
        'boot_space_critical_pct'         => ['min' => 60, 'max' => 99],
        'boot_fill_warn_hours'            => ['min' => 0, 'max' => 72],
        'boot_write_limit_pct'            => ['min' => 80, 'max' => 99],
        // APPROVAL_LIMITS.md (#1321): 0 turns the rule off, so only a person may set it (see SETTING_DIRECTION).
        'approval_max_open_per_workspace' => ['min' => 0, 'max' => 50],
        'approval_expiry_days'            => ['min' => 0, 'max' => 365],
        'oc2_model_wait_minutes'          => ['min' => 0, 'max' => 240],
        'oc2_failed_runs_notice'          => ['min' => 0, 'max' => 20],
        // SECRET_GUARD.md "Sweep speed" (#1214): a smaller budget reads fewer files per run.
        'secret_sweep_file_budget'        => ['min' => 50, 'max' => 10000],
    ];

    /** AGENT_SELF_SERVICE.md R6: the one dynamic key family, `node_memory_<agentId>` (Store tab bounds). */
    private const NODE_MEMORY_RULE = ['min' => 512, 'max' => 65536];

    /**
     * The rule for $key: a static allow-list entry, or the node_memory rule for
     * an agent that exists. Null = not allowed.
     *
     * @return array<int|string,mixed>|null
     */
    private static function settingRule(string $key): ?array {
        if (array_key_exists($key, self::SETTINGS_ALLOWLIST)) return self::SETTINGS_ALLOWLIST[$key];
        if (preg_match('/^node_memory_([a-z0-9-]+)$/D', $key, $m) && self::agentExists($m[1])) return self::NODE_MEMORY_RULE;
        return null;
    }

    /**
     * Every workspace record ConfigService::getWorkspaces() knows about, keyed by
     * id, or null if $id is empty/unknown. Shared by every Tier 2 workspace method
     * so "no such workspace" is refused the same way everywhere — this is also
     * what testCreate/UpdateWorkspaceRefuseUnknownTarget-style tests exercise.
     *
     * @phpstan-impure Reads the workspace file from disk on each call.
     * @return array<string,mixed>|null
     */
    private static function findSession(string $id): ?array {
        if ($id === '') return null;
        foreach ((ConfigService::getWorkspaces()['sessions'] ?? []) as $w) {
            if (is_array($w) && (string)($w['id'] ?? '') === $id) return $w;
        }
        return null;
    }

    /**
     * VOICE_SWITCHES.md: a workspace's own voice switch — `voice` on its
     * record, default true when absent (an older registry, or a workspace
     * nobody has ever muted). Strict `=== false` on purpose: only a real,
     * explicit false mutes — any other stored shape (missing, true, or a
     * malformed value from a hand-edited file) stays enabled.
     *
     * @param array<string,mixed> $record
     */
    private static function workspaceVoiceEnabled(array $record): bool {
        return ($record['voice'] ?? true) !== false;
    }

    /** True when $agentId names a real entry in the registry (installed or not — a channel/auto-launch preference may legitimately be set before install). */
    private static function agentExists(string $agentId): bool {
        if ($agentId === '') return false;
        return array_key_exists($agentId, AgentRegistry::getRegistry());
    }

    /**
     * The calling agent's own identity, resolved from AICLI_SESSION_ID exactly the
     * way getWorkspace('') resolves "myself" — used ONLY for Activity-tray
     * attribution (PLUGIN_MANAGEMENT_TOOLS.md "Audit": "naming the workspace and
     * agent that asked"), never for authorization. Best-effort: an unresolvable
     * caller (no session id, e.g. a remote client) still gets a tray entry, just
     * with 'unknown' fields, rather than blocking the audit write entirely.
     *
     * @return array{workspaceId:string,agentId:string,name:string}
     */
    public static function callerIdentity(): array {
        $sid = CallerIdentity::sessionId();
        if ($sid === '') return ['workspaceId' => '', 'agentId' => '', 'name' => ''];
        try {
            $record = self::findSession($sid);
        } catch (\Throwable $e) {
            return ['workspaceId' => $sid, 'agentId' => '', 'name' => ''];
        }
        if ($record === null) return ['workspaceId' => $sid, 'agentId' => '', 'name' => ''];
        return [
            'workspaceId' => $sid,
            'agentId'     => (string)($record['agentId'] ?? ''),
            'name'        => (string)($record['name'] ?? ''),
        ];
    }

    /**
     * Create a new workspace. Reuses ConfigService::saveWorkspaces() — the SAME
     * merge-based writer UtilityHandler::saveWorkspaces() (the drawer's own
     * save_workspaces AJAX action) calls; only the one new record is submitted,
     * relying on mergeWorkspaceSnapshot()'s documented union semantics ("omission
     * is not a deletion") to leave every other workspace untouched.
     *
     * PATH VALIDATION (non-negotiable #3): $path is a filesystem path from a
     * MODEL, not a human clicking a picker the way the UI's own create flow works.
     * It is routed through ValidationService::validatePath() — the same allowlist
     * (`/mnt`, `/home`, `/root`, the plugin's own flash/tmp dirs) UtilityHandler
     * uses for checkPath()/createDirectory()/rawFiletree() — AND, unlike a
     * not-yet-created path, must already exist as a real, readable directory: the
     * WorkspacePicker only ever lets a human "Open" a folder that is already
     * there, never a path that doesn't exist yet, so a tool speaking for a human
     * refuses rather than guessing whether an absent path was a typo or an attempt
     * to reach outside the allowlist.
     *
     * WORKSPACE_FAVOURITES.md R7: $favouriteId is optional. When given, it fills
     * $agentId, $path, $name (and the new record's own voice switch) from the
     * saved favourite — any of $agentId/$path/$name the caller ALSO passed
     * explicitly wins over the favourite's own value, the same "explicit
     * argument overrides" rule VOICE_SWITCHES.md's own setters follow. An
     * unknown $favouriteId refuses before any path/agent validation runs. A
     * successful create from a favourite calls FavouritesService::touch() —
     * the SAME bump `touch_favourite` gives it when a human opens it from the
     * drawer — so "most recently opened" ordering treats a tool-driven open
     * exactly like a click.
     *
     * @return array<string,mixed>
     */
    public static function createWorkspace(string $path, string $agentId, string $name = '', ?string $favouriteId = null, bool $asChild = false, bool $markCreator = false): array {
        try {
            $callerId = self::callerIdentity()['workspaceId'];
            // One level only: a workspace with a parent cannot create workspaces (WORKSPACE_REPARENT.md R14, a parent can change).
            $callerIsHelper = static fn(): bool => $callerId !== '' && SpawnService::hasParent(SpawnService::findRecord($callerId));
            if ($callerIsHelper()) {
                return ['error' => 'A sub-agent workspace cannot create another workspace. Only a workspace that a person opened may do that.'];
            }
            // WORKSPACE_REPARENT.md R15: the new workspace is top-level unless the caller asks for a child. Only a
            // child carries the caller in `createdBy`, because `createdBy` is the parent tie (the drawer nests by it,
            // and it gives the parent its close powers). The Activity tray and the action ledger still name the caller.
            if ($asChild && $callerId === '') {
                return ['error' => 'asChild needs a workspace behind the call: the new workspace would have no parent. Nothing was created.'];
            }
            $createdBy = $asChild ? $callerId : '';
            $favourite = null;
            $voice = null;
            if ($favouriteId !== null && $favouriteId !== '') {
                if (!class_exists('\AICliAgents\Services\FavouritesService')) {
                    require_once __DIR__ . '/FavouritesService.php';
                }
                $favourite = \AICliAgents\Services\FavouritesService::get($favouriteId);
                if ($favourite === null) {
                    return ['error' => "No favourite with id '$favouriteId' was found."];
                }
                if ($agentId === '') $agentId = (string)$favourite['agentId'];
                if ($path === '') $path = (string)$favourite['path'];
                if ($name === '') $name = (string)$favourite['name'];
                $voice = (bool)($favourite['voice'] ?? true);
            }

            if (!self::agentExists($agentId)) {
                return ['error' => "Unknown agent '$agentId'. Ask aicli_list_agents for valid ids."];
            }
            $resolved = ValidationService::validatePath($path);
            if ($resolved === false || !is_dir($resolved) || !is_readable($resolved)) {
                return ['error' => "'$path' does not resolve to an existing, readable folder inside an allowed location. Create the folder first (e.g. from the Manager UI), then try again."];
            }
            // A child is a helper: it gets the folder block of SpawnService. A person's own top-level workspace is not limited.
            if ($asChild) {
                $blocked = SpawnService::blockedFolderError($resolved, "'$path'");
                if ($blocked !== null) return ['error' => $blocked];
            }

            $name = trim($name);
            if ($name === '') {
                $name = $resolved === '/' ? 'Root' : (basename($resolved) ?: 'Workspace');
            }

            $id = 's' . bin2hex(random_bytes(4));
            // Astronomically unlikely, but a colliding id would silently overwrite
            // another workspace's record via the merge — regenerate once rather
            // than trust randomness blindly.
            if (self::findSession($id) !== null) $id = 's' . bin2hex(random_bytes(4));

            // WORKSPACE_LIFECYCLE_EVENTS.md R5: every workspace record names who
            // created it and when. The caller is either the agent behind
            // AICLI_SESSION_ID, or 'human' when this runs with no session (a
            // remote client, or a test). ConfigService::mergeWorkspaceSnapshot()
            // would stamp the same defaults for a browser-created record that
            // omits them; setting them here means an admin-tool creation never
            // depends on that fallback running first.
            $record = [
                'id' => $id, 'name' => $name, 'path' => $resolved, 'agentId' => $agentId, 'lastActive' => null,
                'createdBy' => $createdBy !== '' ? $createdBy : 'human', 'createdAt' => time(),
            ];
            if ($voice !== null) $record['voice'] = $voice;
            // #937: a top-level workspace that a tool made records the workspace that made it. It is not a parent tie
            // (createdBy stays 'human'); the drawer, the close powers and the sub-agent caps never read this field.
            // #1132: aicli_create_workspace records the creator too (not only aicli_create_and_start_workspace). A caller that runs in a
            // view cannot write the guard folder; the first host-side start sees `createdVia` and writes the secret scope.
            if (!$asChild && $callerId !== '') $record['createdVia'] = $callerId;
            $helperNow = false;
            $lockBusy = false;
            $ok = ConfigService::withWorkspacesLock(static function () use ($record, $callerIsHelper, &$helperNow): bool {
                if ($callerIsHelper()) { $helperNow = true; return false; }
                return (bool)ConfigService::saveWorkspaces(['sessions' => [$record]], []);
            }, $lockBusy);
            if ($helperNow) {
                return ['error' => 'A sub-agent workspace cannot create another workspace. Only a workspace that a person opened may do that.'];
            }
            if (!$ok) {
                return ['error' => $lockBusy ? 'The workspace list is busy with another save, so this change was not saved. Retry in a moment.' : (ConfigService::lastWorkspaceSaveMessage() ?? 'Could not save the new workspace.')];
            }
            // HELPER_SECRET_GUARD.md I2: a top-level workspace that an AGENT made gets the same secret scope as a helper, with an
            // empty list, so an agent cannot get the full vault for a new workspace. (An asChild workspace is a helper: its record
            // is made with the scope when the workspace is saved.) Best effort on the host; a person's tool call is not affected.
            if ($callerId !== '' && !$asChild) GuardRecordStore::markAgentCreated($id);
            if ($favourite !== null) {
                \AICliAgents\Services\FavouritesService::touch($favouriteId);
            }
            return $record;
        } catch (\Throwable $e) {
            return self::failure('createWorkspace', $e);
        }
    }

    /**
     * Rename a workspace, move it to a different path, switch its agent, and/or
     * reorder it among the other workspaces — one tool for all four, since they
     * are all just fields on the same saved record. Unlike createWorkspace(), a
     * reorder needs the FULL session list submitted in the desired order (the
     * merge in ConfigService::mergeWorkspaceSnapshot() only respects the order of
     * entries actually present in the write), so this method always writes the
     * whole list back — simpler than branching on "did the caller ask to
     * reorder" and correct either way.
     *
     * $order is a zero-based target index among all workspaces; out-of-range
     * values clamp rather than refuse (an agent asking for "move to the end" by
     * passing a large number is a reasonable, harmless request).
     *
     * VOICE_SWITCHES.md R5: $voice sets the workspace's own voice switch — a
     * plain bool, already parsed from `on|off|true|false|1|0` by the caller
     * (AdminMcpTools::call(), the same filter_var(FILTER_VALIDATE_BOOLEAN)
     * convention aicli_set_auto_launch's autoLaunch/freshIfNoResume already
     * use). null leaves the field untouched, same as every other parameter.
     *
     * VOICE_MAIL.md R14: $spokenName sets the name the workspace is announced by
     * before each spoken message; '' clears it (the display name is used).
     *
     * AGENT_VOICE.md R14: $voiceId sets the workspace's own engine voice; '' clears
     * it (the Settings default is used). A value with the wrong shape is refused.
     *
     * @return array<string,mixed>
     */
    public static function updateWorkspace(string $id, ?string $name = null, ?string $path = null, ?string $agentId = null, ?int $order = null, ?bool $voice = null, ?string $spokenName = null, ?string $voiceId = null, ?string $speed = null): array {
        try {
            $sessions = ConfigService::getWorkspaces()['sessions'] ?? [];
            $index = null;
            foreach ($sessions as $i => $w) {
                if (is_array($w) && (string)($w['id'] ?? '') === $id) { $index = $i; break; }
            }
            if ($index === null) {
                return ['error' => "No workspace with id '$id' was found."];
            }

            $record = $sessions[$index];
            if ($name !== null) {
                $name = trim($name);
                if ($name === '') return ['error' => 'name cannot be blank.'];
                $record['name'] = $name;
            }
            if ($path !== null) {
                $resolved = ValidationService::validatePath($path);
                if ($resolved === false || !is_dir($resolved) || !is_readable($resolved)) {
                    return ['error' => "'$path' does not resolve to an existing, readable folder inside an allowed location."];
                }
                if (SpawnService::hasParent($record)) {
                    $blocked = SpawnService::blockedFolderError($resolved, "'$path'");
                    if ($blocked !== null) return ['error' => $blocked];
                }
                $record['path'] = $resolved;
            }
            if ($agentId !== null) {
                if (!self::agentExists($agentId)) {
                    return ['error' => "Unknown agent '$agentId'. Ask aicli_list_agents for valid ids."];
                }
                $record['agentId'] = $agentId;
            }
            if ($voice !== null) {
                $record['voice'] = $voice;
                // VOICE_MAIL.md R11: a stored voice_mode wins over the old flag
                // (VoiceMailService::modeFor), so writing only the flag would leave
                // a workspace set to Speak still speaking after "voice off". Move
                // the mode with it: off is Off, on is Speak.
                $record['voice_mode'] = $voice ? 'speak' : 'off';
            }
            if ($spokenName !== null) {
                // VOICE_MAIL.md R14 (Forgejo #376): the name the workspace is
                // announced by ("<spoken name> says:"). '' clears it.
                $record['spoken_name'] = VoiceMailService::normaliseSpokenName($spokenName);
            }
            if ($voiceId !== null) {
                // AGENT_VOICE.md R14 (Forgejo #377): the workspace's own engine
                // voice, the same id rule as the Settings field. '' clears it.
                $voiceId = trim($voiceId);
                if ($voiceId !== '' && !VoiceService::isValidVoiceId($voiceId)) {
                    return ['error' => "'$voiceId' is not a valid voice id. Use lowercase letters, digits and underscores, starting with a letter (for example af_heart)."];
                }
                $record['tts_voice'] = $voiceId;
            }
            if ($speed !== null) {
                // AGENT_SELF_SERVICE.md R8: the workspace's own speech speed. '' clears it.
                $speed = trim($speed);
                if ($speed !== '') {
                    $norm = VoiceService::normaliseSpeed($speed);
                    if ($norm === null) {
                        return ['error' => "'$speed' is not a valid speed. Use a number from 0.5 (slower) to 2.0 (faster), for example 1.2."];
                    }
                    $speed = $norm;
                }
                $record['tts_speed'] = $speed;
            }

            // Remove the (unmodified-position) old entry, then reinsert the updated
            // $record either back at its own index (no reorder asked for — this
            // reproduces its original position exactly, since removing first and
            // reinserting at the same index shifts nothing relative to its
            // neighbours) or at the clamped target index (reorder asked for).
            $sessions = array_values($sessions);
            array_splice($sessions, $index, 1);
            $target = $order === null ? $index : max(0, min(count($sessions), $order));
            array_splice($sessions, $target, 0, [$record]);

            $workspaces = ConfigService::getWorkspaces();
            $ok = ConfigService::saveWorkspaces(['sessions' => $sessions, 'activeId' => $workspaces['activeId'] ?? null], []);
            if (!$ok) {
                return ['error' => ConfigService::lastWorkspaceSaveMessage() ?? 'Could not save the workspace change.'];
            }
            // AGENT_SELF_SERVICE.md R4: warn, never block, when the listener could
            // confuse this workspace with another one.
            $warnings = self::voiceCollisionWarnings($record, $sessions, $spokenName !== null || $name !== null, $voiceId !== null);
            if ($warnings) $record['warnings'] = $warnings;
            return $record;
        } catch (\Throwable $e) {
            return self::failure('updateWorkspace', $e);
        }
    }

    /**
     * @param array<string,mixed> $record the workspace just saved
     * @param array<int,mixed> $sessions every saved workspace (including $record)
     * @return list<string>
     */
    private static function voiceCollisionWarnings(array $record, array $sessions, bool $checkName, bool $checkVoice): array {
        $out = [];
        $id = (string)($record['id'] ?? '');
        $mine = mb_strtolower(VoiceMailService::spokenNameFor($record));
        $myVoice = VoiceService::workspaceVoiceFor($record);
        foreach ($sessions as $w) {
            if (!is_array($w) || (string)($w['id'] ?? '') === $id) continue;
            $other = (string)($w['name'] ?? $w['id'] ?? '');
            if ($checkName && $mine !== '' && mb_strtolower(VoiceMailService::spokenNameFor($w)) === $mine) {
                $out[] = "Workspace '$other' is also announced as '" . VoiceMailService::spokenNameFor($w) . "'. The listener cannot tell them apart.";
            }
            if ($checkVoice && $myVoice !== '' && VoiceService::workspaceVoiceFor($w) === $myVoice) {
                $out[] = "Workspace '$other' already uses the voice '$myVoice'. Pick another (aicli_list_voices).";
            }
        }
        return $out;
    }

    /** #1032: an agent can only set this protection to On, for itself or a child workspace. */
    public static function setWorkspaceCredentialsProtection(string $id, string $value): array
    {
        if ($value !== 'on') {
            return ['error' => 'An agent can only set Hide credentials from sub-agents to On. A person can choose Off or the server default in the workspace menu, Rights and protections, Share protections.'];
        }
        try {
            $record = null;
            foreach (ConfigService::getWorkspaces()['sessions'] ?? [] as $w) {
                if (is_array($w) && (string)($w['id'] ?? '') === $id) { $record = $w; break; }
            }
            if ($record === null) return ['error' => "No workspace with id '$id' was found."];
            $caller = CallerIdentity::sessionId();
            if (!AgentChangeGuard::callerOwns($caller, $record)) {
                return ['error' => 'Refused: an agent can turn on Hide credentials from sub-agents only for its own workspace or a sub-agent it started.'];
            }
            $before = ConfigService::getWorkspaceProtections($id)['credentials'] ?? 'default';
            if ($before !== 'on' && !ConfigService::setWorkspaceCredentialsOnByAgent($id)) {
                return ['error' => 'Could not turn on Hide credentials from sub-agents for this workspace. Retry in a moment.'];
            }
            $record['protections'] = ConfigService::getWorkspaceProtections($id);
            return ['workspace' => $record, 'protection' => 'credentials', 'value' => 'on', 'changed' => $before !== 'on'];
        } catch (\Throwable $e) {
            return self::failure('setWorkspaceCredentialsProtection', $e);
        }
    }

    /** #1082: an agent can set direct-message handling to Information only, never to Act or the server default. */
    public static function setWorkspaceRelayDmMode(string $id, string $value): array
    {
        if ($value !== 'data') {
            return ['error' => 'An agent can only set direct-message handling to Information only. A person can choose Act if it fits or the server default in the workspace menu, Rights and protections, Share protections.'];
        }
        try {
            $record = null;
            foreach (ConfigService::getWorkspaces()['sessions'] ?? [] as $w) {
                if (is_array($w) && (string)($w['id'] ?? '') === $id) { $record = $w; break; }
            }
            if ($record === null) return ['error' => "No workspace with id '$id' was found."];
            $caller = CallerIdentity::sessionId();
            if (!AgentChangeGuard::callerOwns($caller, $record)) {
                return ['error' => 'Refused: an agent can set direct-message handling to Information only for its own workspace or a sub-agent it started.'];
            }
            $before = ConfigService::getWorkspaceRelayDmMode($id);
            if ($before !== 'data' && !ConfigService::setWorkspaceRelayDmModeDataByAgent($id)) {
                return ['error' => 'Could not set direct-message handling to Information only for this workspace. Retry in a moment.'];
            }
            $record['relayDmMode'] = 'data';
            return ['workspace' => $record, 'mode' => 'data', 'changed' => $before !== 'data'];
        } catch (\Throwable $e) {
            return self::failure('setWorkspaceRelayDmMode', $e);
        }
    }

    /**
     * Set a workspace's saved CLI arguments — reuses ArgsService::saveWorkspaceArgs(),
     * the exact call ArgsHandler::saveWorkspaceArgs() (the `save_workspace_args`
     * AJAX action) makes, including its own char-allowlist validation
     * (ArgsService::validateArgs()) so this tool cannot accept anything the UI's
     * own editor would reject.
     *
     * @return array<string,mixed>
     */
    public static function setWorkspaceArgs(string $id, string $args): array {
        try {
            $session = self::findSession($id);
            if ($session === null) {
                return ['error' => "No workspace with id '$id' was found."];
            }
            $path = (string)($session['path'] ?? '');
            $agentId = (string)($session['agentId'] ?? '');
            if ($path === '' || $agentId === '') {
                return ['error' => "Workspace '$id' has no path/agent on record; cannot set args."];
            }

            $args = trim($args);
            $errors = ArgsService::validateArgs($args);
            if ($errors) {
                return ['error' => 'Rejected characters: ' . implode(', ', $errors)];
            }

            if (AgentChangeGuard::questionSettingsChanged(self::currentWorkspaceArgs($id, $path, $agentId), $args)) {
                return ['error' => AgentChangeGuard::questionSettingsRefusal()];
            }

            // #990 (AGENT_CHANGE_SCOPE.md R1): a tool never ADDS an option that turns off the permission prompts.
            $added = AgentChangeGuard::addedBypassFlags(self::currentWorkspaceArgs($id, $path, $agentId), $args);
            if ($added !== []) return ['error' => AgentChangeGuard::bypassRefusal($added)];

            // #990 R3: an agent changes only its own workspace and the sub-agents it created. Any other target is a
            // proposal that a person approves in the Activity tray.
            $caller = CallerIdentity::sessionId();
            if (!AgentChangeGuard::callerOwns($caller, $session)) {
                $name = (string)($session['name'] ?? $id);
                $shown = $args !== '' ? $args : '(none)';
                return self::proposeChange('aicli_set_workspace_args',
                    AgentChangeGuard::callerName($caller) . " asks to set the start options of workspace \"$name\" to: $shown. Approve to save them; they apply at the next start of that workspace.",
                    ['id' => $id, 'args' => $args]);
            }
            return self::writeWorkspaceArgs($id, $path, $agentId, $args);
        } catch (\Throwable $e) {
            return self::failure('setWorkspaceArgs', $e);
        }
    }

    /** The saved options of a workspace that a write would replace (the id file of a helper wins, R5). */
    private static function currentWorkspaceArgs(string $id, string $path, string $agentId): string {
        return ArgsService::hasIdArgs($id) ? ArgsService::getIdArgs($id) : ArgsService::getWorkspaceArgs($path, $agentId);
    }

    /** @return array<string,mixed> */
    private static function writeWorkspaceArgs(string $id, string $path, string $agentId, string $args): array {
        // AGENT_SPAWN_WORKSPACE.md R5: a helper workspace keeps its flags in a file named by its id, and that
        // file wins over the folder file. Save the new flags there, or the change would have no effect.
        if (ArgsService::hasIdArgs($id)) {
            $ok = ArgsService::saveIdArgs($id, $args, null, []);
        } else {
            $ok = ArgsService::saveWorkspaceArgs($path, $agentId, $args);
        }
        if (!$ok) return ['error' => 'Write failed.'];
        // Args are not secrets — the value is safe to carry in the ledger.
        self::emitEvent('agent.args', ['workspaceId' => $id, 'agentId' => $agentId], "Arguments changed for workspace '$id'", ['args' => $args]);
        return ['id' => $id, 'args' => $args];
    }

    /**
     * #990 (AGENT_CHANGE_SCOPE.md R3): a change that an agent may not make alone becomes a Tier 3 pending item. The
     * result has 'pendingApproval' => true; AdminMcpTools answers it with the status pending_approval.
     *
     * @param array<string,mixed> $params
     * @return array<string,mixed>
     */
    private static function proposeChange(string $tool, string $description, array $params): array {
        $r = self::proposePending($tool, $description, $params);
        if (isset($r['error'])) return $r;
        return ['pendingApproval' => true] + $r;
    }

    /**
     * Set the start options (command-line arguments) that every workspace of one agent uses (issue #542,
     * docs/specs/AGENT_SPAWN_WORKSPACE.md "Start without the helper switch"). Reuses ArgsService::saveAgentArgs(),
     * the call ArgsHandler::saveAgentArgs() (the `save_agent_args` AJAX action) makes, and the same rule check
     * ArgsService::validateArgs() as setWorkspaceArgs(), so this tool cannot accept anything the Manager editor
     * would refuse. A workspace's own options still replace this default (ArgsService::getEffectiveArgs()).
     * An empty $args clears the agent-wide options.
     *
     * @return array<string,mixed>
     */
    public static function setAgentArgs(string $agentId, string $args): array {
        try {
            $agentId = trim($agentId);
            if (!self::agentExists($agentId)) {
                return ['error' => "Unknown agent '$agentId'. Ask aicli_list_agents for valid ids."];
            }
            if (ValidationService::validateId($agentId) === false) {
                return ['error' => "'$agentId' is not a valid agent id."];
            }
            $args = trim($args);
            $errors = ArgsService::validateArgs($args);
            if ($errors) {
                return ['error' => 'Rejected characters: ' . implode(', ', $errors)];
            }
            if (AgentChangeGuard::questionSettingsChanged(ArgsService::getAgentArgs($agentId), $args)) {
                return ['error' => AgentChangeGuard::questionSettingsRefusal()];
            }
            // #990 R1: never ADD an option that turns off the permission prompts.
            $added = AgentChangeGuard::addedBypassFlags(ArgsService::getAgentArgs($agentId), $args);
            if ($added !== []) return ['error' => AgentChangeGuard::bypassRefusal($added)];
            // #990 R3: these options reach every workspace of the agent, also workspaces of other people and
            // agents. An agent proposes; a person approves.
            $caller = CallerIdentity::sessionId();
            if ($caller !== '') {
                $agentName = (string)(AgentRegistry::getRegistry()[$agentId]['name'] ?? $agentId);
                $shown = $args !== '' ? $args : '(none)';
                return self::proposeChange('aicli_set_agent_args',
                    AgentChangeGuard::callerName($caller) . " asks to set the start options of EVERY $agentName workspace to: $shown. Approve to save them; they apply at the next start of each workspace that has no options of its own.",
                    ['agentId' => $agentId, 'args' => $args]);
            }
            return self::writeAgentArgs($agentId, $args);
        } catch (\Throwable $e) {
            return self::failure('setAgentArgs', $e);
        }
    }

    /** @return array<string,mixed> */
    private static function writeAgentArgs(string $agentId, string $args): array {
        if (!ArgsService::saveAgentArgs($agentId, $args)) return ['error' => 'Write failed.'];
        if (ArgsService::getAgentArgs($agentId) !== $args) return ['error' => 'The start options did not persist.'];
        // Args are not secrets — the value is safe to carry in the ledger.
        self::emitEvent('agent.args', ['agentId' => $agentId], "Start options changed for agent '$agentId'", ['args' => $args, 'scope' => 'agent']);
        return ['agentId' => $agentId, 'args' => $args];
    }

    /**
     * Set (or clear, with an empty $value) one environment variable for a
     * workspace. $secret routes the write to the vault (SecretService::
     * saveWorkspaceSecrets(), UPPER_SNAKE keys only — the same shape
     * EnvHandler::saveWorkspaceSecrets() enforces) instead of the general env
     * store (EnvService::saveWorkspaceEnvs()) — both are wholesale-replace
     * writers, so this method reads the current map, applies the one-key delta,
     * and writes the whole map back, exactly like EnvHandler's own handlers do
     * for a single free-form key.
     *
     * SECRETS NEVER ROUND-TRIP (non-negotiable #2): the return value never
     * carries $value back, for EITHER $secret=true or $secret=false — an admin
     * tool result goes straight into a model's context, and this codebase's rule
     * (AdminService class doc; AdminToolsTest's
     * testGetWorkspaceNeverReturnsASecretValueOnlyItsKeyName) is that no tool
     * echoes a value, not just a secret one.
     *
     * @return array<string,mixed>
     */
    public static function setWorkspaceEnv(string $id, string $key, string $value, bool $secret = false): array {
        try {
            $session = self::findSession($id);
            if ($session === null) {
                return ['error' => "No workspace with id '$id' was found."];
            }
            $path = (string)($session['path'] ?? '');
            $agentId = (string)($session['agentId'] ?? '');
            if ($path === '' || $agentId === '') {
                return ['error' => "Workspace '$id' has no path/agent on record; cannot set an env var."];
            }

            // #990 R2: a variable that sends traffic elsewhere or loads code is never SET by a tool (clearing is allowed).
            if ($value !== '' && AgentChangeGuard::isRedirectEnvKey($key)) {
                return ['error' => AgentChangeGuard::redirectRefusal($key)];
            }
            // #990 R3: an agent changes only its own workspace and the sub-agents it created.
            $caller = CallerIdentity::sessionId();
            if (!AgentChangeGuard::callerOwns($caller, $session)) {
                $name = (string)($session['name'] ?? $id);
                if ($secret) {
                    return ['error' => "Refused: an agent sets a secret only for its own workspace and the sub-agents it started. A person sets secrets of workspace \"$name\" in the Manager."];
                }
                if (!EnvService::validateKey($key)) {
                    return ['error' => "Invalid or reserved name '$key' — see aicli_get_workspace's env_keys for what is already set."];
                }
                $what = $value === '' ? "to clear the variable $key" : "to set the variable $key to \"" . EnvService::sanitiseValue($value) . '"';
                return self::proposeChange('aicli_set_workspace_env',
                    AgentChangeGuard::callerName($caller) . " asks $what for workspace \"$name\". Approve to save it; it applies at the next start of that workspace.",
                    ['id' => $id, 'key' => $key, 'value' => $value]);
            }
            return self::writeWorkspaceEnv($id, $path, $agentId, $key, $value, $secret);
        } catch (\Throwable $e) {
            return self::failure('setWorkspaceEnv', $e);
        }
    }

    /** @return array<string,mixed> */
    private static function writeWorkspaceEnv(string $id, string $path, string $agentId, string $key, string $value, bool $secret): array {
        if ($secret) {
            if (!preg_match('/^[A-Z][A-Z0-9_]{1,127}$/D', $key)) {
                return ['error' => "Invalid secret name '$key' — secrets must be UPPER_SNAKE (A-Z, 0-9, _)."];
            }
            if (EnvService::isReservedKey($key)) {
                return ['error' => "'$key' is a reserved name managed by the plugin runtime."];
            }
            // #890: read, change and write under the secret lock.
            $ok = SecretService::updateWorkspaceSecrets($path, $agentId, static function (array $current) use ($key, $value) {
                if ($value === '') { unset($current[$key]); } else { $current[$key] = EnvService::sanitiseValue($value); }
                return $current;
            });
            if (!$ok) return ['error' => SecretService::lastUpdateMessage() ?? 'Write failed.'];
        } else {
            if (!EnvService::validateKey($key)) {
                return ['error' => "Invalid or reserved name '$key' — see aicli_get_workspace's env_keys for what is already set."];
            }
            // #890: read, change and write under the env lock.
            $ok = EnvService::updateWorkspaceEnvs($path, $agentId, static function (array $current) use ($key, $value) {
                if ($value === '') { unset($current[$key]); } else { $current[$key] = EnvService::sanitiseValue($value); }
                return $current;
            });
            if (!$ok) return ['error' => EnvService::lastUpdateMessage() ?? 'Write failed.'];
        }

        // #1284: a secret that is cleared leaves the usable list and the own allow list at once.
        if ($secret && $value === '') SecretRequestService::dropName($id, $key);
        // Key NAME and a changed flag only — never the value, secret or not.
        self::emitEvent('agent.env', ['workspaceId' => $id, 'agentId' => $agentId], "Environment variable '$key' changed for workspace '$id'", ['key' => $key, 'changed' => true]);
        return ['id' => $id, 'key' => $key, 'secret' => $secret, 'action' => $value === '' ? 'cleared' : 'set'];
    }

    /**
     * #990: a person approved a start-option change that an agent proposed. Runs with the recorded params only and
     * re-checks that the workspace still exists. The bypass-flag check ran before the proposal was written.
     *
     * @param array<string,mixed> $params
     * @return array<string,mixed>
     */
    public static function executeApprovedSetWorkspaceArgs(array $params): array {
        try {
            $id = (string)($params['id'] ?? '');
            $session = self::findSession($id);
            if ($session === null) return ['error' => "Workspace '$id' no longer exists; nothing to change."];
            $r = self::writeWorkspaceArgs($id, (string)($session['path'] ?? ''), (string)($session['agentId'] ?? ''), (string)($params['args'] ?? ''));
            if (isset($r['error'])) return $r;
            return $r + ['finishText' => 'start options saved'];
        } catch (\Throwable $e) {
            return self::failure('executeApprovedSetWorkspaceArgs', $e);
        }
    }

    /** @param array<string,mixed> $params @return array<string,mixed> */
    public static function executeApprovedSetAgentArgs(array $params): array {
        try {
            $agentId = (string)($params['agentId'] ?? '');
            if (!self::agentExists($agentId)) return ['error' => "Unknown agent '$agentId'."];
            $r = self::writeAgentArgs($agentId, (string)($params['args'] ?? ''));
            if (isset($r['error'])) return $r;
            return $r + ['finishText' => 'start options saved'];
        } catch (\Throwable $e) {
            return self::failure('executeApprovedSetAgentArgs', $e);
        }
    }

    /** @param array<string,mixed> $params @return array<string,mixed> */
    public static function executeApprovedSetWorkspaceEnv(array $params): array {
        try {
            $id = (string)($params['id'] ?? '');
            $session = self::findSession($id);
            if ($session === null) return ['error' => "Workspace '$id' no longer exists; nothing to change."];
            $r = self::writeWorkspaceEnv($id, (string)($session['path'] ?? ''), (string)($session['agentId'] ?? ''),
                (string)($params['key'] ?? ''), (string)($params['value'] ?? ''), false);
            if (isset($r['error'])) return $r;
            return $r + ['finishText' => 'variable saved'];
        } catch (\Throwable $e) {
            return self::failure('executeApprovedSetWorkspaceEnv', $e);
        }
    }

    /**
     * Set an agent's auto-launch preference. Auto-launch is AGENT-level, not
     * per-workspace (AutoLaunchHandler's own "R-C1" note: the flag governs every
     * workspace of that agent) — reuses ConfigService::setAgentAutoLaunch(), the
     * exact call AutoLaunchHandler::saveAutoLaunch() (the `save_auto_launch` AJAX
     * action) makes.
     *
     * @return array<string,mixed>
     */
    public static function setAutoLaunch(string $agentId, bool $autoLaunch, bool $freshIfNoResume = false): array {
        try {
            if (!self::agentExists($agentId)) {
                return ['error' => "Unknown agent '$agentId'. Ask aicli_list_agents for valid ids."];
            }
            $ok = ConfigService::setAgentAutoLaunch($agentId, $autoLaunch, $freshIfNoResume);
            if (!$ok) return ['error' => 'Write failed.'];
            self::emitEvent('agent.autolaunch', ['agentId' => $agentId], "Auto-launch " . ($autoLaunch ? 'enabled' : 'disabled') . " for '$agentId'", ['autoLaunch' => $autoLaunch, 'freshIfNoResume' => $freshIfNoResume]);
            return ['agentId' => $agentId, 'autoLaunch' => $autoLaunch, 'freshIfNoResume' => $freshIfNoResume];
        } catch (\Throwable $e) {
            return self::failure('setAutoLaunch', $e);
        }
    }

    /**
     * SCHEDULED_CONTINUE.md (#234, #831) Tier 2. ADD a scheduled Continue to a workspace at
     * a wall-clock time, one-shot or recurring. `at` is a unix epoch (the caller
     * resolves "3pm" etc.); `repeat` is none|daily|weekly. A workspace holds a list of
     * entries; this call adds one and returns its `id`. The supervisor tick fires every
     * due entry through the readiness-gated Continue path. Stored in a sidecar so a
     * browser workspaces.json save can never drop it.
     *
     * @param string $source `user` for a person's schedule, `agent` for the agent tool (#992: stored with
     *                       `createdBy`, own workspace and sub-agents only), `quota-detect` for a terminal
     *                       quota detector.
     * @param string $reason Short tag (at most 80 characters). The typed text starts with `[Scheduled: <reason>] `.
     * @return array<string,mixed>
     */
    public static function setScheduledContinue(string $sessionId, int $at, string $repeat = 'none', string $message = '', string $source = 'user', string $reason = ''): array {
        try {
            $sessionId = trim($sessionId);
            if ($sessionId === '') return ['error' => 'A workspace id is required.'];
            if (self::findSession($sessionId) === null) {
                return ['error' => "No workspace '$sessionId'. Ask aicli_list_workspaces for valid ids."];
            }
            if ($at <= time()) return ['error' => 'The scheduled time must be in the future (pass a unix epoch).'];
            if (!in_array($repeat, ['none', 'daily', 'weekly'], true)) {
                return ['error' => "'$repeat' is not a valid repeat. Use none, daily or weekly."];
            }
            if (!in_array($source, ['user', 'agent', 'quota-detect'], true)) {
                return ['error' => "'$source' is not a valid schedule source."];
            }
            // #992 R7: an entry from an agent is stored as source 'agent' with its creator, and only for the
            // caller's own workspace or a sub-agent it started. A person's entry (the menu, a shell) stays 'user'.
            $caller = CallerIdentity::sessionId();
            $createdBy = '';
            if ($source === 'agent' || ($source === 'user' && $caller !== '')) {
                if ($caller === '') {
                    $source = 'user';
                } else {
                    $target = self::findSession($sessionId) ?? [];
                    if (!AgentChangeGuard::callerOwns($caller, $target)) {
                        return ['error' => 'Refused: an agent schedules a Continue only for its own workspace and the sub-agents it started. A person sets one for another workspace in its menu.'];
                    }
                    $source = 'agent';
                    $createdBy = $caller;
                }
            }
            $reason = trim(preg_replace('/\s+/u', ' ', $reason) ?? '');
            if (function_exists('mb_substr')) $reason = mb_substr($reason, 0, 80);
            else $reason = substr($reason, 0, 80);
            $entry = ['at' => $at, 'repeat' => $repeat, 'source' => $source, 'created_at' => time(), 'last_fired_at' => 0];
            if ($createdBy !== '') $entry['createdBy'] = $createdBy;
            if ($message !== '') $entry['message'] = $message;
            if ($reason !== '') $entry['reason'] = $reason;
            $error = null;
            $entryId = ConfigService::addScheduledContinue($sessionId, $entry, $error);
            if ($entryId === null) return ['error' => $error ?? 'Write failed.'];
            self::emitEvent('workspace.scheduled_continue', ['id' => $sessionId], "Wake-up set for '$sessionId'", ['at' => $at, 'repeat' => $repeat, 'entryId' => $entryId]);
            return ['workspaceId' => $sessionId, 'entryId' => $entryId, 'at' => $at, 'at_local' => TimezoneService::localWords($at), 'repeat' => $repeat, 'scheduled' => true];
        } catch (\Throwable $e) {
            return self::failure('setScheduledContinue', $e);
        }
    }

    /**
     * SCHEDULED_CONTINUE.md (#831) Tier 1 read. The scheduled Continues of one workspace, or of every workspace.
     *
     * @return array<string,mixed>
     */
    public static function listScheduledContinues(string $sessionId = ''): array {
        try {
            $sessionId = trim($sessionId);
            $map = ConfigService::getScheduledContinueMap();
            // #1260: each time also in words in the zone of the setting, so an agent never converts seconds itself.
            foreach ($map as $sid => $entries) {
                if (!is_array($entries)) continue;
                foreach ($entries as $i => $e) {
                    if (!is_array($e)) continue;
                    foreach (['at', 'created_at', 'last_fired_at'] as $k) {
                        if ((int)($e[$k] ?? 0) > 0) $map[$sid][$i][$k . '_local'] = TimezoneService::localWords((int)$e[$k]);
                    }
                }
            }
            if ($sessionId !== '') {
                return ['workspaceId' => $sessionId, 'entries' => $map[$sessionId] ?? []];
            }
            return ['workspaces' => $map];
        } catch (\Throwable $e) {
            return self::failure('listScheduledContinues', $e);
        }
    }

    /**
     * SCHEDULED_CONTINUE.md (#234, #831) Tier 2. Remove one scheduled Continue (`$entryId`) or, with no
     * id, every scheduled Continue of the workspace.
     *
     * @return array<string,mixed>
     */
    public static function clearScheduledContinue(string $sessionId, string $entryId = ''): array {
        try {
            $sessionId = trim($sessionId);
            $entryId = trim($entryId);
            if ($sessionId === '') return ['error' => 'A workspace id is required.'];
            $removed = ConfigService::clearScheduledContinue($sessionId, $entryId !== '' ? $entryId : null);
            self::emitEvent('workspace.scheduled_continue', ['id' => $sessionId], "Wake-up cancelled for '$sessionId'", ['cleared' => true, 'entryId' => $entryId, 'removed' => $removed]);
            return ['workspaceId' => $sessionId, 'cleared' => true, 'removed' => $removed] + ($entryId !== '' ? ['entryId' => $entryId] : []);
        } catch (\Throwable $e) {
            return self::failure('clearScheduledContinue', $e);
        }
    }

    /**
     * HOME_PERSIST_CONSOLIDATE_TOOLS.md Tier 2 (2026-09-17). Queue a persist
     * (bake) of one user's home: the unsaved changes are written to a new
     * layer on the persistence target now and, once no session holds the home,
     * the RAM/upper copy is reclaimed. Closes NO session — which is exactly why
     * this is a change tool and aicli_consolidate_home is not. Hands off to
     * StorageHandler::persistHome(), the SAME entry point the Storage tab's
     * Persist button uses, so the job and its tray pill are identical.
     *
     * @return array<string,mixed>
     */
    public static function persistHome(string $user = ''): array {
        try {
            $resolved = self::resolveHomeUser($user);
            if (isset($resolved['error'])) return $resolved;
            $u = (string)$resolved['user'];
            if (!class_exists('\\AICliAgents\\Services\\ConsolidateState')) { require_once __DIR__ . '/ConsolidateState.php'; }
            if (ConsolidateState::isHomeConsolidating($u)) {
                return ['error' => "$u's home is being consolidated right now; a persist would only queue behind it. Wait for the consolidate to finish (aicli_list_activities shows it)."];
            }
            if (!class_exists('\\AICliAgents\\Handlers\\StorageHandler')) { require_once __DIR__ . '/../handlers/StorageHandler.php'; }
            $result = \AICliAgents\Handlers\StorageHandler::persistHome($u);
            if (($result['status'] ?? '') !== 'ok') {
                return ['error' => (string)($result['message'] ?? 'The persist could not be queued.')];
            }
            return [
                'user'    => $u,
                'jobId'   => (string)($result['job_id'] ?? ''),
                'queued'  => true,
                'message' => 'Persist queued. The supervisor saves the home to its storage layers shortly. If a session still holds the home, the data is saved but the RAM copy is only reclaimed once every session on it closes — do not call this again in a loop; watch the Activity tray.',
            ];
        } catch (\Throwable $e) {
            return self::failure('persistHome', $e);
        }
    }

    /**
     * Resolve '' / '0' to the configured home user and confirm that home
     * exists in the storage status (the same `homes` map the Storage tab
     * draws its cards from). Shared by the persist and consolidate tools.
     *
     * @return array{user:string,home:array<string,mixed>}|array{error:string}
     */
    private static function resolveHomeUser(string $user): array {
        $user = trim($user);
        if ($user === '' || $user === '0') {
            $cfg = ConfigService::getConfig();
            $user = (string)($cfg['user'] ?? 'root');
            if ($user === '' || $user === '0') $user = 'root';
        }
        if (!preg_match('/^[A-Za-z0-9._-]+$/D', $user)) {
            return ['error' => "'$user' is not a valid user name."];
        }
        try {
            $status = StorageMetricsService::getStatus();
            $homes = is_array($status['homes'] ?? null) ? $status['homes'] : [];
        } catch (\Throwable $e) {
            return self::failure('resolveHomeUser', $e);
        }
        if (!array_key_exists($user, $homes)) {
            return ['error' => "'$user' has no home to persist or consolidate."];
        }
        return ['user' => $user, 'home' => is_array($homes[$user]) ? $homes[$user] : []];
    }

    /**
     * Set an agent's release channel (and, for 'pinned', which version). Mirrors
     * AgentHandler::setAgentChannel() (the `set_agent_channel` AJAX action) step
     * for step, including its own channel-name validation and its
     * pin-to-currently-installed fallback, and the same clearNotification() +
     * LifecycleLogService audit line it already writes — this tool does not
     * invent a second history of channel changes.
     *
     * @return array<string,mixed>
     */
    public static function setAgentChannel(string $agentId, string $channel, ?string $pinned = null): array {
        try {
            if (!self::agentExists($agentId)) {
                return ['error' => "Unknown agent '$agentId'. Ask aicli_list_agents for valid ids."];
            }
            $channel = strtolower(trim($channel));
            if ($pinned === '') $pinned = null;
            if (!in_array($channel, ['stable', 'latest', 'beta', 'pinned'], true)) {
                return ['error' => 'Unsupported release channel.'];
            }
            $channel = AgentRegistry::normalizeChannel($channel);
            if ($channel === 'pinned' && $pinned === null) {
                $installed = AgentRegistry::getInstalledVersion($agentId);
                if (in_array($installed, ['', '0.0.0', 'unknown', 'installed'], true)) {
                    return ['error' => 'Choose an installed version before pinning.'];
                }
                $pinned = $installed;
            }

            if (!AgentRegistry::setChannel($agentId, $channel, $pinned)) {
                return ['error' => 'Could not save the release channel.'];
            }
            if (AgentRegistry::getChannel($agentId) !== $channel
                || ($channel === 'pinned' && AgentRegistry::getPinned($agentId) !== $pinned)) {
                return ['error' => 'The release channel did not persist.'];
            }
            VersionCheckService::clearNotification($agentId);
            LifecycleLogService::log(LifecycleLogService::LEVEL_INFO, 'agent_registry', 'agent_channel_set', ['agent' => $agentId, 'channel' => $channel, 'pinned' => $pinned, 'via' => 'admin_tool']);

            self::emitEvent('agent.channel', ['agentId' => $agentId], "Release channel for '$agentId' set to '$channel'", ['channel' => $channel, 'pinned' => $pinned]);
            return ['agentId' => $agentId, 'channel' => $channel, 'pinned' => $pinned];
        } catch (\Throwable $e) {
            return self::failure('setAgentChannel', $e);
        }
    }

    /**
     * Trigger the same version-availability check the Store tab's "Check for
     * updates" button runs (AgentHandler::checkUpdates() -> the global
     * checkAgentUpdates() wrapper -> AgentRegistry::checkUpdates()). Reads only
     * from each source's own update-check path (npm dist-tags / GitHub releases
     * / a custom index) — no plugin state changes as a result of asking; the
     * result is cached the same way the UI's own check already caches it.
     *
     * @return array<string,mixed>
     */
    public static function checkUpdates(): array {
        try {
            $result = AgentRegistry::checkUpdates();
            return is_array($result) ? $result : ['updates' => []];
        } catch (\Throwable $e) {
            return self::failure('checkUpdates', $e, ['updates' => []]);
        }
    }

    /** Human-readable allow-list, used both by the refusal message and by tests. @return string[] */
    public static function allowedSettingKeys(): array {
        return array_keys(self::SETTINGS_ALLOWLIST);
    }

    /**
     * #994: the direction of every limit or protection on SETTINGS_ALLOWLIST. A tool call (an agent) may only
     * move a value toward "stricter". A move toward "looser" is refused: only a person loosens a protection, on
     * the Settings page (root CLAUDE.md, design principle of 2026-11-14). A key that is not in this table is
     * neutral: a tool may change it as before. The table is in docs/specs/PLUGIN_MANAGEMENT_TOOLS.md.
     *
     * Kinds:
     *  - flag_off    '0' is stricter than '1' (a switch that grants a power when on).
     *  - lower       a lower number is stricter; `zero_is_unlimited` makes 0 the loosest value.
     *  - higher      a higher number is stricter.
     *  - rank        `order` lists the values from loosest to strictest.
     *  - backoff     comma-separated waits in minutes: longer waits are stricter.
     *  - subset      a newline-separated list where fewer entries are stricter (exclusions from a backup).
     *  - schedule    backup schedule: off, then weekly, then daily (more often is stricter).
     *  - person_only a tool may not change the value at all.
     *
     * @var array<string,array<string,mixed>>
     */
    private const SETTING_DIRECTION = [
        'voice_enabled'                   => ['kind' => 'flag_off', 'message' => 'Voice is off. Turn it on with the speaker icon in the drawer.'],
        'relay_gate_sampling_enabled'     => ['kind' => 'flag_off'],
        'auto_continue_on_restart'        => ['kind' => 'flag_off'],
        'quota_injection_hold'            => ['kind' => 'rank', 'order' => ['0', '1']],
        // #1393 (HELPER_COMMAND_APPROVAL_LEVEL.md): from the loosest to the strictest.
        'upload_max_bytes'                => ['kind' => 'lower', 'zero_is_unlimited' => true],
        'transient_error_max_continues'   => ['kind' => 'lower'],
        'transient_error_continue'        => ['kind' => 'rank', 'order' => ['all', 'recommended', 'off']],
        'transient_error_backoff_minutes' => ['kind' => 'backoff'],
        'backup_keep'                     => ['kind' => 'higher'],
        'backup_quiesce'                  => ['kind' => 'rank', 'order' => ['warm', 'cold']],
        'backup_schedule'                 => ['kind' => 'schedule'],
        'backup_excludes'                 => ['kind' => 'subset'],
        'backup_target'                   => ['kind' => 'person_only'],
        // PR #51 port: extra folders that workspaces may use widen what a workspace can reach. A person sets them on the Config tab.
        'extra_allowed_paths'             => ['kind' => 'person_only'],
        // GitHub #37: fewer writes to the boot flash is stricter. An agent may move the copy of the system log
        // away from the flash, or make it less often. Only a person moves it back to the flash.
        'syslog_keep_location'            => ['kind' => 'rank', 'order' => ['flash', 'auto', 'pool', 'off']],
        'syslog_keep_interval_s'          => ['kind' => 'higher'],
        // John, 16 Nov 2026 (#994 follow-up): how long voice mail is kept and how much RAM an agent's node process
        // may use are person-only. node_memory_<agentId> is matched by settingDirectionRule().
        'voicemail_max_per_workspace'     => ['kind' => 'person_only'],
        'voicemail_max_age_days'          => ['kind' => 'person_only'],
        'home_cache_ram_mb'               => ['kind' => 'person_only'],
        // #1209: plain digits only from an agent, and the EFFECTIVE values are compared (the value the plugin reads:
        // a bad stored value reads as the default). A lower level warns sooner, so lower is stricter. The fill-hours
        // warning is stricter when higher, and 0 (off) is the loosest.
        'boot_space_early_pct'            => ['kind' => 'lower', 'whole_number' => true, 'effective' => 'boot_levels'],
        'boot_space_warn_pct'             => ['kind' => 'lower', 'whole_number' => true, 'effective' => 'boot_levels'],
        'boot_space_critical_pct'         => ['kind' => 'lower', 'whole_number' => true, 'effective' => 'boot_levels'],
        'boot_fill_warn_hours'            => ['kind' => 'higher', 'whole_number' => true, 'effective' => 'boot_fill_hours'],
        // #1203: a lower limit refuses more writes, so lower is stricter.
        // The agent path takes plain digits only and compares the EFFECTIVE values (writeLimitPct), so a stored value that the plugin reads as 95 counts as 95.
        'boot_write_limit_pct'            => ['kind' => 'lower', 'whole_number' => true, 'effective' => 'boot_write_limit_pct'],
        // #1214: a lower file budget makes the sweep gentler, so lower is stricter. Plain digits only from an agent.
        'secret_sweep_file_budget'        => ['kind' => 'lower', 'whole_number' => true],
        // #1321 (APPROVAL_LIMITS.md): fewer open proposals are stricter, and 0 turns the rule off (the loosest). The EFFECTIVE
        // values are compared (a stored value that the plugin reads as the default counts as the default).
        'approval_max_open_per_workspace' => ['kind' => 'lower', 'whole_number' => true, 'zero_is_unlimited' => true, 'effective' => 'approval_max_open'],
        // John, 12 Dec 2026: no tool may change the expiry, not even shorter. A shorter server expiry would end requests
        // of other workspaces that no person has decided yet.
        'approval_expiry_days'            => ['kind' => 'person_only'],
        // #1406, #1407: 0 turns the notice off, and a notice is a protection of the person's attention: only a person changes it.
        'oc2_model_wait_minutes'          => ['kind' => 'person_only'],
        'oc2_failed_runs_notice'          => ['kind' => 'person_only'],
    ];

    /**
     * The direction rule of $key: a SETTING_DIRECTION row, or the person-only rule of the node_memory_<agentId> family.
     *
     * @return array<string,mixed>|null
     */
    private static function settingDirectionRule(string $key): ?array {
        if (isset(self::SETTING_DIRECTION[$key])) return self::SETTING_DIRECTION[$key];
        if (preg_match('/^node_memory_[a-z0-9-]+$/D', $key)) return ['kind' => 'person_only'];
        return null;
    }

    /** The one sentence an agent sees when a tool call tries to loosen a limit. */
    public const LOOSEN_REFUSAL = 'Only a person can loosen this. Change it on the Settings page.';

    /** The key's direction kind, or null when the key is neutral. */
    public static function settingDirectionKind(string $key): ?string {
        $rule = self::settingDirectionRule($key);
        return $rule !== null ? (string)$rule['kind'] : null;
    }

    /** @return string[] The keys that have a direction rule. */
    public static function directedSettingKeys(): array {
        return array_keys(self::SETTING_DIRECTION);
    }

    /**
     * #994: how strict a stored value is, as one comparable number (higher = stricter), or null when the value
     * has no meaning for the kind (then a change to it is never called a loosening).
     */
    private static function settingStrictness(string $key, string $value): ?float {
        $rule = self::SETTING_DIRECTION[$key] ?? null;
        if ($rule === null) return null;
        switch ($rule['kind']) {
            case 'flag_off':
                return $value === '0' ? 1.0 : ($value === '1' ? 0.0 : null);
            case 'lower':
                if (!ctype_digit($value)) return null;
                if (!empty($rule['zero_is_unlimited']) && (int)$value === 0) return -INF;
                return -(float)(int)$value;
            case 'higher':
                return ctype_digit($value) ? (float)(int)$value : null;
            case 'rank':
                $i = array_search($value, (array)$rule['order'], true);
                return $i === false ? null : (float)$i;
            case 'schedule':
                if ($value === 'off') return 0.0;
                if (strpos($value, 'weekly:') === 0) return 1.0;
                if (strpos($value, 'daily:') === 0) return 2.0;
                return null;
        }
        return null;
    }

    /** @return int[]|null Minutes of a backoff list, or null when it does not parse. */
    private static function parseBackoff(string $value): ?array {
        $out = [];
        foreach (explode(',', $value) as $part) {
            $part = trim($part);
            if ($part === '' || !ctype_digit($part)) return null;
            $out[] = (int)$part;
        }
        return $out;
    }

    /** @return string[] The non-empty, trimmed lines of a newline-separated list. */
    private static function parseLines(string $value): array {
        $out = [];
        foreach (preg_split('/\R/', $value) ?: [] as $line) {
            $line = trim($line);
            if ($line !== '') $out[$line] = $line;
        }
        return array_values($out);
    }

    /**
     * #994: the refusal an AGENT sees when it tries to loosen a limit or protection, or null when the change is
     * allowed (a neutral key, a move toward stricter, no change, or a value setSetting() itself refuses and
     * explains). Only the tool path calls this. The Settings page calls setSetting() directly, so a person
     * keeps full control. $current null reads the stored value.
     */
    public static function agentSettingRefusal(string $key, string $new, ?string $current = null): ?string {
        $rule = self::settingDirectionRule($key);
        if ($rule === null) return null;
        // #1203: a limit that the plugin rounds on save takes plain digits only from an agent (not 90.5, 9.9e1 or ' 99').
        $numericRule = in_array((string)($rule['kind'] ?? ''), ['lower', 'higher'], true) && isset((self::settingRule($key) ?? [])['min'], (self::settingRule($key) ?? [])['max']);
        if ((!empty($rule['whole_number']) || $numericRule) && !ctype_digit($new)) return 'Use a whole number, for example 90.';
        // A value the plain validation refuses gets that clearer message from setSetting().
        if (!self::settingValueAllowed($key, $new)) return null;
        if ($current === null) {
            try { $current = (string)(ConfigService::getConfig()[$key] ?? ''); } catch (\Throwable $e) { $current = ''; }
        }
        $message = (string)($rule['message'] ?? self::LOOSEN_REFUSAL);
        $kind = (string)$rule['kind'];
        if ($kind === 'person_only') {
            return $new === $current ? null : 'Only a person can change this. Change it on the Settings page.';
        }
        if ($kind === 'backoff') {
            $n = self::parseBackoff($new);
            $c = self::parseBackoff($current);
            if ($n === null || $c === null) return null;
            // Compare attempt by attempt; the last wait repeats for any later attempt.
            $len = max(count($n), count($c));
            for ($i = 0; $i < $len; $i++) {
                if ($n[min($i, count($n) - 1)] < $c[min($i, count($c) - 1)]) return $message;
            }
            return null;
        }
        if ($kind === 'subset') {
            // A longer or different exclude list protects fewer files. Only a list inside the current one is stricter.
            return array_diff(self::parseLines($new), self::parseLines($current)) === [] ? null : $message;
        }
        if (isset($rule['effective']) && $rule['effective'] === 'boot_levels') {
            // The three levels clamp each other (warn is never below early), so compare all three effective levels.
            try { $base = ConfigService::getConfig(); } catch (\Throwable $e) { $base = []; }
            $curLevels = BootSpaceService::levels([$key => $current] + $base);
            $newLevels = BootSpaceService::levels([$key => $new] + $base);
            foreach (['early', 'warn', 'critical'] as $lv) {
                if ($newLevels[$lv] > $curLevels[$lv]) return $message;
            }
            return null;
        }
        if (isset($rule['effective']) && $rule['effective'] === 'boot_fill_hours') {
            $eff = static function (string $v): int {
                return (ctype_digit($v) && (int)$v <= 72) ? (int)$v : 12;
            };
            $n = $eff($new); $c = $eff($current);
            if ($n === $c) return null;
            if ($n === 0) return $message;           // off is the loosest
            if ($c === 0) return null;                // from off, any hour count is stricter
            return $n < $c ? $message : null;
        }
        if (isset($rule['effective']) && $rule['effective'] === 'approval_max_open') {
            // Compare what the plugin really applies: a stored 99 (out of range) is read as the default 5. 0 (no limit) is the loosest.
            $rank = static fn(string $v): int => ($n = ApprovalLimitService::effectiveMaxOpen($v)) === 0 ? PHP_INT_MAX : $n;
            return $rank($new) > $rank($current) ? $message : null;
        }
        if (isset($rule['effective']) && $rule['effective'] === 'boot_write_limit_pct') {
            // Compare what the plugin really applies: a stored 100 or a bad value is read as 95.
            $newEff = BootSpaceService::writeLimitPct(['boot_write_limit_pct' => $new]);
            $curEff = BootSpaceService::writeLimitPct(['boot_write_limit_pct' => $current]);
            return $newEff > $curEff ? $message : null;
        }
        $ns = self::settingStrictness($key, $new);
        $cs = self::settingStrictness($key, $current);
        if ($ns === null) return null;
        // A stored value that has no meaning (hand-edited) is treated as the loosest one.
        if ($cs === null) return null;
        return $ns < $cs ? $message : null;
    }

    /** True when $value is acceptable for the already-allow-listed $key. */
    private static function settingValueAllowed(string $key, string $value): bool {
        $rule = self::settingRule($key);
        if ($rule === null) return false;
        if (isset($rule['min'], $rule['max'])) {
            return is_numeric($value) && (int)$value >= $rule['min'] && (int)$value <= $rule['max'];
        }
        if (isset($rule['minf'], $rule['maxf'])) {
            return is_numeric($value) && (float)$value >= $rule['minf'] && (float)$value <= $rule['maxf'];
        }
        if (isset($rule['regex'])) {
            if ($value === '') return !empty($rule['allowEmpty']);
            return (bool)preg_match($rule['regex'], $value);
        }
        return in_array($value, $rule, true);
    }

    /** Human-facing "allowed" description for the setSetting() refusal message, matching whichever rule shape $key uses. */
    private static function settingAllowedDescription(array $rule): string {
        if (isset($rule['min'], $rule['max'])) return "an integer {$rule['min']}-{$rule['max']}";
        if (isset($rule['minf'], $rule['maxf'])) return "a number {$rule['minf']}-{$rule['maxf']}";
        if (isset($rule['regex'])) return (string)($rule['hint'] ?? 'a value matching the required pattern');
        return implode('|', $rule);
    }

    /** A storage folder must be below a mounted pool, not on the share view or at its root. */
    private static function storageFolderSettingError(string $value): ?string {
        if ($value === '') return null;
        require_once __DIR__ . '/HistoryMoveService.php';
        if (!HistoryMoveService::destinationShapeOk($value)) return 'The path must be a full folder path with no `..` parts.';
        $root = rtrim(getenv('AICLI_MNT_ROOT') ?: '/mnt', '/');
        $path = rtrim($value, '/');
        if (strpos($path, $root . '/') !== 0 || strpos(substr($path, strlen($root) + 1), '/') === false) {
            return 'Choose a folder under a mounted pool, not the pool itself.';
        }
        if (!HistoryMoveService::destinationMounted($path)) return HistoryMoveService::REFUSE_ARRAY_STOPPED;
        return null;
    }

    /**
     * Change ONE plugin config key — never the whole file (non-negotiable #4).
     * $key must be on SETTINGS_ALLOWLIST; anything else is refused with a message
     * naming the tier, per the spec's instruction that the refusal must say so
     * rather than reading as a generic validation error. Writes via
     * ConfigService::saveConfig() with a SINGLE-key array — saveConfig() merges
     * ($config = array_merge($config, $newConfig)), so passing only the one
     * changed key is sufficient and cannot clobber any other setting, unlike the
     * Configuration tab's own save which posts the whole form.
     *
     * REVIEW_2026-09-13_EVENTS_AND_SECURITY.md S1: this method still ACCEPTS
     * `tts_url` — it is the Settings page's own direct call path
     * (VoiceHandler::saveVoiceSettings()) and must keep working unchanged.
     * The refusal an AGENT tool call sees lives at the TOOL layer, in
     * AdminMcpTools' dispatch of `aicli_set_setting`, one level above this
     * method — see that dispatch case for the one-sentence message.
     *
     * @param scalar $value
     * @return array<string,mixed>
     */
    public static function setSetting(string $key, $value): array {
        try {
            // STORAGE_AGENT_TOOLS.md A6: these two move where live data is written, so they are not on the allow-list.
            if (in_array($key, ['home_cache_location', 'agent_tmp_location'], true)) {
                return ['error' => 'Changing this storage location needs a human-approved proposal. Use aicli_propose_storage_setting.'];
            }
            if (self::settingRule($key) === null) {
                return ['error' => "'$key' is not on the Tier 2 settings allow-list (docs/specs/PLUGIN_MANAGEMENT_TOOLS.md). "
                    . 'Only these keys can be changed by a Plugin Management tool: ' . implode(', ', self::allowedSettingKeys()) . ', node_memory_<agentId>. '
                    . 'Main persistence paths, the user account, and anything that schedules or moves data are not on this Tier 2 allow-list — change them from the Manager UI. Cache and temporary folder paths have a mounted-pool rule; location changes need a person-approved proposal.'];
            }
            $value = (string)$value;
            if (!self::settingValueAllowed($key, $value)) {
                $allowed = self::settingAllowedDescription((array)self::settingRule($key));
                return ['error' => "'$value' is not a valid value for '$key'. Allowed: $allowed."];
            }
            // #1599 A2: an agent never changes an archive rule, and the folder is a part of it.
            if ($key === 'history_move_path' && ArchiveRuleService::active()) {
                return ['error' => 'The archive rule of a person uses this folder. Only a person changes it, in Settings: Folder for moved sessions. No setting was changed.'];
            }
            if (in_array($key, ['home_cache_path', 'agent_tmp_path', 'history_move_path'], true)) {
                $pathError = self::storageFolderSettingError($value);
                if ($pathError !== null) return ['error' => $pathError];
            }

            // GitHub #37: ConfigService::saveConfig() keeps the stored folder when a new one breaks the
            // cache-folder rule. Refuse it here, so the caller is not told about a change that did not happen.
            if ($key === 'syslog_keep_path' && $value !== ''
                && HomeCacheService::normalisePath($value, "\0") === "\0") {
                return ['error' => "'$value' is not a folder under /mnt/<pool>. The copy of the system log can go to a pool, "
                    . 'not to a user share, an array disk, or an unassigned or remote disk. No setting was changed.'];
            }

            // HOME_BACKUP.md: backup_target's regex only checks shape (an absolute
            // path with no whitespace). When the concurrent backend work has landed
            // StorageTargetService::resolveBackupTarget(), defer to its real
            // FUSE/durability verdict too — the same check the card's own 'Check'
            // button calls via backup_validate_target. A lookup failure must
            // refuse this path, while unrelated settings keep working.
            if ($key === 'backup_target' && $value !== '' && method_exists(StorageTargetService::class, 'resolveBackupTarget')) {
                try {
                    $resolved = self::$backupTargetResolverForTests !== null
                        ? (self::$backupTargetResolverForTests)($value)
                        : StorageTargetService::resolveBackupTarget($value);
                    if (!is_array($resolved) || empty($resolved['ok'])) {
                        return ['error' => (string)($resolved['message'] ?? "'$value' is not a usable backup target.")];
                    }
                } catch (\Throwable $e) {
                    return ['error' => 'Could not check the backup target. No setting was changed.'];
                }
            }

            $ok = ConfigService::saveConfig([$key => $value]);
            if (!$ok) return ['error' => 'Write failed.'];

            // HOME_BACKUP.md R1: a schedule change made through this Tier 2 path
            // (aicli_set_setting / the CLI's set-setting) must re-register the cron
            // the same way the Manager UI's own Save does (UtilityHandler::save()).
            if ($key === 'backup_schedule') {
                BackupCronService::sync(ConfigService::getConfig());
            }

            // No key on today's Tier 2 allow-list is secret-shaped, but a future
            // one might be — check by name so this event can never leak a value
            // for a key that looks like a credential, without waiting for
            // RedactionService to grow a settings-key notion of its own.
            $data = ['key' => $key, 'changed' => true];
            if (!preg_match('/token|secret|password|key|credential/i', $key)) {
                $data['value'] = $value;
            }
            self::emitEvent('settings.changed', ['name' => $key], "Setting '$key' changed", $data);
            return ['key' => $key, 'value' => $value];
        } catch (\Throwable $e) {
            return self::failure('setSetting', $e);
        }
    }

    /**
     * WORKSPACE_FAVOURITES.md R7: bookmark $workspaceId's agent and folder as a
     * favourite, or refresh an existing favourite on the same (agentId, path)
     * pair with the workspace's current name and voice switch — the same
     * upsert FavouritesService::addFromWorkspace() already does for the row
     * menu's "Add to favourites"/"Update favourite" action
     * (FavouritesHandler::handle('add_favourite')). This method calls that
     * SAME service method, never a second copy of the workspace-record read.
     *
     * @return array<string,mixed>
     */
    public static function addFavourite(string $workspaceId): array {
        try {
            if (!class_exists('\AICliAgents\Services\FavouritesService')) {
                require_once __DIR__ . '/FavouritesService.php';
            }
            if (!class_exists('\AICliAgents\Handlers\FavouritesHandler')) {
                require_once __DIR__ . '/../handlers/FavouritesHandler.php';
            }
            $result = \AICliAgents\Services\FavouritesService::addFromWorkspace($workspaceId);
            if (isset($result['error'])) {
                return ['error' => (string)$result['error']];
            }
            $favourite = \AICliAgents\Handlers\FavouritesHandler::decorate($result['favourite']);
            $verb = $result['updated'] ? 'Updated' : 'Added';
            self::emitEvent(
                'favourite.added',
                ['id' => $favourite['id'], 'agentId' => $favourite['agentId'], 'workspaceId' => $workspaceId],
                "$verb favourite '{$favourite['name']}'",
                ['updated' => (bool)$result['updated']]
            );
            $favourite['updated'] = (bool)$result['updated'];
            return $favourite;
        } catch (\Throwable $e) {
            return self::failure('addFavourite', $e);
        }
    }

    /**
     * WORKSPACE_FAVOURITES.md R7: remove one favourite by id. Never touches the
     * workspace it was bookmarking, if one is still open — a favourite is a
     * pointer, not a copy (see FavouritesService's own class doc). Refuses,
     * before removing anything, when $id names no favourite, the same
     * "refuse, never guess" convention every other Tier 2 method here follows.
     *
     * @return array<string,mixed>
     */
    public static function removeFavourite(string $id): array {
        try {
            if (!class_exists('\AICliAgents\Services\FavouritesService')) {
                require_once __DIR__ . '/FavouritesService.php';
            }
            $favourite = \AICliAgents\Services\FavouritesService::get($id);
            if ($favourite === null) {
                return ['error' => "No favourite with id '$id' was found."];
            }
            if (!\AICliAgents\Services\FavouritesService::remove($id)) {
                return ['error' => "No favourite with id '$id' was found."];
            }
            self::emitEvent(
                'favourite.removed',
                ['id' => $id, 'agentId' => $favourite['agentId'] ?? ''],
                "Removed favourite '{$favourite['name']}'"
            );
            return ['id' => $id, 'removed' => true, 'name' => (string)($favourite['name'] ?? '')];
        } catch (\Throwable $e) {
            return self::failure('removeFavourite', $e);
        }
    }

    /**
     * AGENT_VOICE.md R1: speak one line of text through the operator's configured
     * path (browser speech, or a configured engine). Thin wrapper: resolves the
     * caller's identity (name/agentId for attribution) via callerIdentity(), lets
     * an explicit $workspaceId override which workspace the clip is attributed
     * to (an agent speaking about a DIFFERENT workspace than its own session —
     * e.g. reporting on a long task in another tab — is a legitimate use), and
     * delegates every limit/mode/transport decision to VoiceService::speak(),
     * the same class this method's own AJAX sibling (VoiceHandler::testVoice())
     * calls directly for a human's Test-button click.
     *
     * @return array<string,mixed>
     */
    public static function speak(string $text, ?string $workspaceId = null, ?string $voice = null, bool $audition = false, ?string $speed = null): array {
        try {
            $caller = self::callerIdentity();
            $wsId = ($workspaceId !== null && trim($workspaceId) !== '') ? trim($workspaceId) : $caller['workspaceId'];
            // VOICE_MAIL.md R13 (Forgejo #375): an explicit workspaceId must name a
            // real workspace. An agent once passed its DISPLAY NAME here; it was used
            // as the id unchecked, so the workspace's own Voice mail mode never
            // applied and its messages played aloud under a second, unknown id. A
            // name that exactly one workspace has resolves to that id; anything
            // else is refused, so nothing is spoken for a workspace we cannot find.
            // VOICE_SWITCHES.md R6 keeps the global switch first: while it is off,
            // VoiceService::speak() below refuses with `global_off` whatever the id.
            $globalOn = (string)(ConfigService::getConfig()['voice_enabled'] ?? '0') === '1';
            if ($globalOn && $workspaceId !== null && trim($workspaceId) !== '') {
                $resolved = VoiceMailService::resolveWorkspace($wsId);
                if ($resolved['record'] === null) {
                    if ($resolved['matches'] !== []) {
                        $ids = implode(', ', array_map(static fn(array $w): string => (string)($w['id'] ?? ''), $resolved['matches']));
                        return ['error' => "More than one workspace is named '$wsId' ($ids). Pass the workspace id, not its name.",
                                'mode' => 'refused', 'reason' => 'ambiguous_workspace'];
                    }
                    return ['error' => "No workspace with id or name '$wsId' was found. Pass the workspace id (aicli_list_workspaces), or leave workspaceId out to speak as your own workspace.",
                            'mode' => 'refused', 'reason' => 'unknown_workspace'];
                }
                $wsId = (string)($resolved['record']['id'] ?? $wsId);
            }
            $session = self::findSession($wsId);
            $actorContext = [
                'workspaceId' => $wsId,
                'agentId'     => $session['agentId'] ?? $caller['agentId'],
                'name'        => $session['name'] ?? $caller['name'],
            ];
            // #664 R-142: keep who really spoke when it is not the workspace named.
            if ($caller['workspaceId'] !== '' && $caller['workspaceId'] !== $actorContext['workspaceId']) {
                $actorContext['spokenBy'] = [
                    'workspaceId' => $caller['workspaceId'],
                    'agentId'     => $caller['agentId'],
                    'name'        => $caller['name'],
                ];
            }
            return VoiceService::speak($text, $actorContext, $voice, false, true, $audition, $speed);
        } catch (\Throwable $e) {
            return self::failure('speak', $e);
        }
    }

    /**
     * AGENT_SELF_SERVICE.md R5: hear one voice before choosing it. Speaks one short
     * line in $voice (the voice asked for, even when this workspace has its own)
     * and saves nothing. Every switch and limit of speak() still applies.
     *
     * @return array<string,mixed>
     */
    public static function previewVoice(string $voice, ?string $workspaceId = null, ?string $text = null, ?string $speed = null): array {
        $voice = trim($voice);
        if ($voice === '' || !VoiceService::isValidVoiceId($voice)) {
            return ['error' => "'$voice' is not a valid voice id. Ask aicli_list_voices for the ids (lowercase letters, digits and underscores, for example af_heart)."];
        }
        $text = trim((string)$text);
        if ($text === '') $text = 'Hello. This is how I would sound.';
        $speed = $speed === null ? null : trim($speed);
        if ($speed !== null && $speed !== '' && VoiceService::normaliseSpeed($speed) === null) {
            return ['error' => "'$speed' is not a valid speed. Use a number from 0.5 (slower) to 2.0 (faster), for example 1.2."];
        }
        return self::speak($text, $workspaceId, $voice, true, $speed === '' ? null : $speed);
    }

    /** WORKSPACE_SEND_INPUT.md R4: hard cap on one send-input call's text length. */
    private const SEND_INPUT_MAX_CHARS = 4000;

    /** WORKSPACE_SEND_INPUT.md R5: redacted excerpt length for the ledger event (same length as VoiceService::EXCERPT_CHARS). */
    private const SEND_INPUT_EXCERPT_CHARS = 80;

    /** REVIEW_2026-09-13_EVENTS_AND_SECURITY.md S7: per-TARGET minimum gap between send-input calls, the same window as VoiceService::MIN_GAP_SECONDS. */
    private const SEND_INPUT_MIN_GAP_SECONDS = 3;

    /** Test seam: overrides the tmpfs dir the S7 gap markers live in. Null uses the real path. */
    public static ?string $sendInputRateDir = null;

    /** Test seam: callable(): int returning "now" (epoch seconds), so a test can move time without sleeping. Null uses time(). */
    public static $sendInputNow = null;

    /** Resolved runtime dir for the S7 gap markers (tmpfs; $sendInputRateDir overrides for tests). */
    private static function sendInputRateDir(): string {
        return self::$sendInputRateDir ?? SecretPaths::stateRoot() . '/send-input';
    }

    /** "Now", in epoch seconds — $sendInputNow overrides for tests. */
    private static function sendInputNow(): int {
        return self::$sendInputNow !== null ? (int)(self::$sendInputNow)() : time();
    }

    /**
     * REVIEW_2026-09-13_EVENTS_AND_SECURITY.md S7: `send_input` had no rate
     * limit — an agent could flood a pane with keystrokes as fast as it could
     * call the tool. This gives it the SAME per-target 3s gap `speak` already
     * has (VoiceService::speak()'s "R2: per-workspace 3s gap"), keyed on the
     * TARGET workspace (the pane being typed into), not the caller, so two
     * different agents typing into the SAME pane still share one gap. One
     * tmpfs marker file per target, named after the workspace id (sanitised
     * the same way VoiceService's gap key is): its mtime is the last
     * ALLOWED call's time.
     *
     * Returns true (and touches the marker to $now) when $workspaceId may
     * send input now. Returns false (leaving the marker untouched) when the
     * last call to this same target was under SEND_INPUT_MIN_GAP_SECONDS
     * ago — the caller must refuse without ever touching tmux, ProcessManager,
     * or the ledger.
     */
    private static function sendInputGateOpen(string $workspaceId): bool {
        $dir = self::sendInputRateDir();
        if (!is_dir($dir)) @mkdir($dir, 0777, true);
        $file = $dir . '/.last-' . preg_replace('/[^A-Za-z0-9_-]/', '_', $workspaceId);
        $now = self::sendInputNow();
        $last = @filemtime($file);
        if ($last !== false && ($now - $last) < self::SEND_INPUT_MIN_GAP_SECONDS) {
            return false;
        }
        @touch($file, $now);
        return true;
    }

    /**
     * The subject of the record for a text that sendInput() types: the one the sender set (a Notebook notice, a run follow-up, a held
     * item that comes back from the queue), or else the sender tag of an agent. The text of a parent starts with its tag and is kind
     * `parent_text`; the text of any other agent is `agent_text`. A text with no tag comes from a person and has no record.
     *
     * @param array<string,mixed> $session
     * @return array<string,mixed>|null
     */
    private static function typedTextAbout(array $session, bool $fromAgentTool, string $caller): ?array
    {
        $set = TmuxService::currentNoticeAbout();
        if ($set !== null) return $set;
        $helper = SpawnService::isHelper($session);
        if (!($fromAgentTool && $caller !== '') && !$helper) return null;
        $callerId = $fromAgentTool ? $caller : SpawnService::callerId();
        if ($helper && $callerId !== '' && (string)($session['createdBy'] ?? '') === $callerId) {
            $name = trim((string)preg_replace('/[^A-Za-z0-9 ._-]/', '', (string)($session['spawn']['parent_name'] ?? '')));
            return TmuxService::noticeAboutFor('parent_text', [], $name !== '' ? [['name' => $name, 'server' => '', 'remote' => false]] : []);
        }
        $name = AgentChangeGuard::senderName($callerId);
        // An agent that types into its own workspace is "itself": the caller and the target are the same workspace.
        $facts = $callerId !== '' && $callerId === (string)($session['id'] ?? '') ? ['status' => 'itself'] : [];
        return TmuxService::noticeAboutFor('agent_text', $facts, $name !== '' ? [['name' => $name, 'server' => '', 'remote' => false]] : []);
    }

    /**
     * WORKSPACE_SEND_INPUT.md: type $text into a running workspace's terminal
     * pane and, unless $enter is false, press Enter — through the SAME unified
     * paste path the Relay uses (TmuxService::pasteText() plus the Enter-confirm
     * helper, PASTE_ENTER_CONFIRM.md), via TmuxService::pasteAndConfirm(), which
     * reuses that machinery instead of copying it a third time. The readiness
     * gate of RELAY_DELIVERY_READINESS_GATE.md applies unless $force, exactly
     * like the tray's Force inject (RELAY_WAITING_PILL.md R2): $force swaps
     * TmuxService::paneAcceptsInput() for TmuxService::paneIsAddressable(),
     * which never reads the screen, only proves a live agent is on the pane.
     *
     * R4 refuses, before ever touching tmux: an unknown workspace id, a
     * workspace with no agent on record, a workspace that is not running (the
     * SAME ProcessManager::isRunning() liveness check TerminalHandler's
     * get_sessions_running uses), an empty text (once its trailing newline is
     * stripped — that newline is only the caller's way of saying "press Enter
     * after this"; $enter alone decides that), text over SEND_INPUT_MAX_CHARS,
     * a control character other than newline/tab, or (S7) a call to the SAME
     * target workspace within SEND_INPUT_MIN_GAP_SECONDS of the last one.
     *
     * With $command (AGENT_COMMAND_INJECTION.md) the text is ONE direct command line for a sub-agent that the
     * caller started: no parent tag, and it is typed only when a saved rule matches or a person allows it in the
     * Activity tray. See CommandApprovalService.
     *
     * A refused call (an 'error' key) never reaches the pane and is never
     * ledgered — the same convention every other Tier 2 method here follows.
     * A processed call (delivered or deferred by the readiness gate) always
     * is: see recordSendInputLedger().
     *
     * $fromAgentTool (#992, AGENT_CHANGE_SCOPE.md R5, R6) is true for the agent tool aicli_send_input (MCP and CLI).
     * Then an agent caller types plain text only into its own workspace and the sub-agents it started, and the text
     * always starts with the plugin's sender tag. Text that the plugin itself types (Notebook notices, run
     * follow-ups) passes false and is unchanged.
     *
     * @return array<string,mixed>
     */
    public static function sendInput(string $workspaceId, string $text, bool $enter = true, bool $force = false, bool $answerPrompt = false, bool $command = false, string $key = '', bool $fromAgentTool = false, bool $queueIfHeld = false, bool $preTagged = false): array {
        try {
            $session = self::findSession($workspaceId);
            if ($session === null) {
                return ['error' => "No workspace with id '$workspaceId' was found."];
            }
            // #966: ONE named key (Escape, Enter, Up, Down, Tab) into the pane of a sub-agent that the caller started.
            if ($key !== '') {
                if ($text !== '' || $command || $answerPrompt || $force) return ['error' => 'A key cannot be combined with text, command, answerPrompt or force. Send the key alone.'];
                return SpawnService::pressChildKey($workspaceId, $key);
            }
            // AGENT_COMMAND_INJECTION.md: a direct command line, typed with no parent tag, only to the caller's own
            // sub-agent, and only after a rule matches or a person allows it. It never uses force or a prompt answer.
            if ($command) {
                if ($force) return ['error' => 'A command cannot use force. It always waits for a ready pane.'];
                if ($answerPrompt) return ['error' => 'A command cannot answer a prompt. Use answerPrompt without command for that.'];
                if (!$enter) return ['error' => 'A command always presses Enter. Do not set enter to false.'];
                return CommandApprovalService::submit($workspaceId, $text, fn(): bool => self::sendInputGateOpen($workspaceId));
            }
            // AGENT_SPAWN_WORKSPACE.md R13: a parent answers a permission prompt of a helper that it started. That path
            // has its own rules (allow-once answers only, the pane must show a question now, a deny list for the prompt).
            if ($answerPrompt) {
                return SpawnService::answerChildPrompt($workspaceId, $text);
            }
            $name = (string)($session['name'] ?? $workspaceId);
            // #992 R6: an agent types plain text only into its own workspace and the sub-agents it started. The Relay
            // carries text to any other workspace and never types it into a terminal.
            $caller = $fromAgentTool ? CallerIdentity::sessionId() : '';
            if ($fromAgentTool && !AgentChangeGuard::callerOwns($caller, $session)) {
                return ['error' => "Refused: an agent types only into its own workspace and the sub-agents it started. To reach workspace '$name', send it a Relay direct message (relay_send_direct_message); the Relay never types into a terminal."];
            }
            // SETTINGS_2026_11.md S4: a person may have closed this workspace to typing by other agents. This only restricts
            // further than the rule above.
            if ($fromAgentTool) {
                $typeRefusal = WorkspaceScreenService::reachRefusal($workspaceId, $caller, 'screenType');
                if ($typeRefusal !== null) return ['error' => 'Refused: ' . $typeRefusal];
            }
            $agentId = (string)($session['agentId'] ?? '');
            if ($agentId === '') {
                return ['error' => "Workspace '$name' has no agent on record; cannot type into it."];
            }
            if (!ProcessManager::isRunning($workspaceId)) {
                return ['error' => "Workspace '$name' is not running — start it before typing into it."];
            }

            // The trailing newline (the caller's "press Enter after this") is
            // stripped; $enter alone decides whether Enter is pressed.
            $text = rtrim($text, "\n");
            if ($text === '') {
                return ['error' => 'There is nothing to type — text is empty.'];
            }
            $chars = function_exists('mb_strlen') ? mb_strlen($text) : strlen($text);
            // A queued item (preTagged) passed these checks when it was queued, and the sender tag made it longer: the drain does not check again.
            if (!$preTagged && $chars > self::SEND_INPUT_MAX_CHARS) {
                return ['error' => 'Text is too long — the cap is ' . self::SEND_INPUT_MAX_CHARS . ' characters.'];
            }
            if (!$preTagged && preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $text)) {
                return ['error' => 'Text contains a control character other than newline/tab, which is not allowed.'];
            }
            // QUOTA_INJECTION_HOLD.md: at a usage limit nothing automatic is typed. $queueIfHeld (a caller with no durable source of
            // its own: another agent, a Notebook notice) keeps the tagged text in the small queue of the workspace; the drain types it
            // after the limit clears. A caller that keeps its own item pending gets the held answer and tries again by itself.
            $about = self::typedTextAbout($session, $fromAgentTool, $caller);
            $held = QuotaHoldService::refusal($workspaceId, $agentId);
            if ($held !== null) {
                $queued = false;
                if ($queueIfHeld) {
                    $heldText = ($fromAgentTool && $caller !== '')
                        ? AgentChangeGuard::senderTag($caller, $session) . $text
                        : SpawnService::tagForTarget($session, $text);
                    $queued = QuotaHoldService::enqueue($workspaceId, $heldText, $enter, $fromAgentTool ? 'agent' : 'notice', $caller, null, false, $about)['queued'];
                }
                return ['workspaceId' => $workspaceId, 'delivered' => false, 'deferred' => true, 'held' => true, 'queued' => $queued, 'forced' => $force,
                    'reason' => 'quota-hold', 'reset_at' => (int)$held['reset_at'], 'chars' => $chars];
            }
            if (!self::sendInputGateOpen($workspaceId)) {
                return ['error' => "Typed into workspace '$name' too recently — wait a few seconds and try again."];
            }
            // AGENT_SPAWN_WORKSPACE.md R22: text that the parent of a helper types into it starts with a fixed tag that
            // the plugin writes, so the helper knows the words come from its parent and the terminal shows who typed them.
            // #992 R5: every text from an agent tool starts with the plugin's sender tag, for every target.
            if (!$preTagged) {
                $text = ($fromAgentTool && $caller !== '')
                    ? AgentChangeGuard::senderTag($caller, $session) . $text
                    : SpawnService::tagForTarget($session, $text);
            }

            $gate = $force
                ? TmuxService::paneIsAddressable($agentId, $workspaceId)
                : TmuxService::paneAcceptsInput($agentId, $workspaceId);
            if ($gate['ready'] !== true) {
                self::recordSendInputLedger($workspaceId, $agentId, $name, $chars, $force, false, $text);
                return ['workspaceId' => $workspaceId, 'delivered' => false, 'deferred' => true, 'forced' => $force, 'reason' => $gate['reason'], 'chars' => $chars];
            }

            $delivery = $about !== null
                ? TmuxService::asNotice($about, static fn(): array => TmuxService::pasteAndConfirm($agentId, $workspaceId, $text, $enter))
                : TmuxService::pasteAndConfirm($agentId, $workspaceId, $text, $enter);
            if (($delivery['status'] ?? '') === 'pasted_unsent') {
                // QUOTA_INJECTION_HOLD.md: typed but not sent. A caller that tries again must press Enter only, never type the text twice.
                return ['workspaceId' => $workspaceId, 'delivered' => false, 'deferred' => true, 'pasted' => true, 'forced' => $force, 'reason' => 'enter-not-sent', 'chars' => $chars];
            }
            if (($delivery['status'] ?? '') !== 'ok') {
                return ['error' => (string)($delivery['message'] ?? 'Could not type into that workspace.')];
            }

            self::recordSendInputLedger($workspaceId, $agentId, $name, $chars, $force, true, $text);
            $result = ['workspaceId' => $workspaceId, 'delivered' => true, 'deferred' => false, 'forced' => $force, 'chars' => $chars];
            if ($enter) $result['confirmed'] = $delivery['confirmed'] ?? null;
            return $result;
        } catch (\Throwable $e) {
            return self::failure('sendInput', $e);
        }
    }

    /**
     * WORKSPACE_SEND_INPUT.md R5: one ledger event per non-refused call
     * (delivered or deferred — a hard R4 refusal never reaches here, since it
     * changed nothing). The 'actor' envelope (who typed) resolves through
     * EventLedger::append()'s own EventActor::current() default from
     * AICLI_SESSION_ID; subject names the TARGET workspace/agent so a
     * subscriber can filter on the workspace that was typed into. Never the
     * full text — only a redacted, length-capped excerpt.
     */
    private static function recordSendInputLedger(string $workspaceId, string $targetAgentId, string $name, int $chars, bool $forced, bool $delivered, string $text): void {
        $caller = self::callerIdentity();
        $callerAgentId = $caller['agentId'] !== '' ? $caller['agentId'] : 'an agent';
        $summary = EventLedger::summaryFor('workspace.input', ['agentId' => $callerAgentId, 'name' => $name, 'chars' => $chars]);
        self::emitEvent(
            'workspace.input',
            ['workspaceId' => $workspaceId, 'agentId' => $targetAgentId],
            $summary,
            ['chars' => $chars, 'forced' => $forced, 'delivered' => $delivered, 'excerpt' => self::sendInputExcerpt($text)]
        );
    }

    /** Redacted, length-capped excerpt for the ledger — mirrors VoiceService::excerpt(); never the full text. */
    private static function sendInputExcerpt(string $text): string {
        $safe = $text;
        if (class_exists('\\AICliAgents\\Services\\RedactionService')) {
            try {
                $safe = RedactionService::redact($text, RedactionService::loadKnownSecrets());
            } catch (\Throwable $e) {
                // Fail closed: a broken redaction pass must never let the raw text (which may hold a
                // token) into the ledger. The event keeps its shape with an empty excerpt.
                return '';
            }
        }
        return function_exists('mb_substr') ? mb_substr($safe, 0, self::SEND_INPUT_EXCERPT_CHARS) : substr($safe, 0, self::SEND_INPUT_EXCERPT_CHARS);
    }

    /**
     * AGENT_SPAWN_WORKSPACE.md R1 (Tier 2). Start a helper workspace in one call: make it, set its flags,
     * deliver its task and start it. All rules live in SpawnService::spawn(); this method keeps the
     * AdminService convention (the payload, or an 'error' key) for AdminMcpTools::call().
     *
     * @param array<string,mixed> $p agentId, name, path or worktree, model, effort, task, taskTitle, unattended, autoClose, box
     * @return array<string,mixed>
     */
    public static function spawnWorkspace(array $p): array {
        try {
            return SpawnService::spawn($p);
        } catch (\Throwable $e) {
            return self::failure('spawnWorkspace', $e);
        }
    }

    /**
     * #937 (Tier 2). Create AND start a TOP-LEVEL workspace in one call, with an optional first task. The workspace
     * is not a sub-agent: it has no parent, no auto-close, no report rule and no sub-agent cap, and closing the
     * caller does not affect it. It behaves as if a person made it in the Manager. It only records which workspace
     * made it (`createdVia`, shown in the Activity tray as "created by <workspace>"). The same gate as every Tier 2
     * tool applies (the admin-tools switch); there is no second switch. A sub-agent workspace cannot call it.
     * The first task goes through the same delivery as aicli_spawn_workspace (SpawnService::startNewTopLevel()).
     * The call takes no launch flags and no environment: the workspace starts with the options a person set for the
     * agent and the folder, so a tool cannot add a bypass flag or a redirect variable here (#990, #991).
     *
     * @param array<string,mixed> $p agentId, path, name, task, taskTitle, favouriteId
     * @return array<string,mixed>
     */
    public static function createAndStartWorkspace(array $p): array {
        try {
            $task = rtrim(str_replace("\r\n", "\n", (string)($p['task'] ?? '')));
            if ($task !== '' && ($why = SpawnService::firstTaskError($task)) !== null) return ['error' => $why];
            $agentId = trim((string)($p['agentId'] ?? ''));
            $favouriteId = trim((string)($p['favouriteId'] ?? ''));
            if ($agentId === 'terminal') return ['error' => 'Give an agentId of an installed agent. Ask aicli_list_agents for the ids.'];
            // A favourite supplies the agent when the call names none; createWorkspace() resolves it. Check an agent that was named.
            if ($agentId !== '' && self::agentExists($agentId) && !SpawnService::agentInstalled($agentId)) {
                return ['error' => "The agent '$agentId' is not installed. Install it first, or choose an installed agent."];
            }
            $created = self::createWorkspace(
                (string)($p['path'] ?? ''), $agentId, (string)($p['name'] ?? ''),
                $favouriteId !== '' ? $favouriteId : null, false, true
            );
            if (isset($created['error'])) return $created;
            if (!SpawnService::agentInstalled((string)($created['agentId'] ?? ''))) {
                return ['error' => "The workspace '" . (string)$created['name'] . "' was made, but its agent is not installed, so it did not start.", 'workspaceId' => (string)$created['id']];
            }
            $caller = self::callerIdentity();
            $creatorName = $caller['name'] !== '' ? $caller['name'] : $caller['workspaceId'];
            return SpawnService::startNewTopLevel($created, $task, $creatorName);
        } catch (\Throwable $e) {
            return self::failure('createAndStartWorkspace', $e);
        }
    }

    /**
     * AGENT_SPAWN_WORKSPACE.md R2 (Tier 2). Start a closed workspace that the caller created. A person may start
     * any workspace. The rules are in SpawnService::startWorkspace().
     *
     * @return array<string,mixed>
     */
    public static function startWorkspace(string $id): array {
        try {
            return SpawnService::startWorkspace($id);
        } catch (\Throwable $e) {
            return self::failure('startWorkspace', $e);
        }
    }

    /**
     * AGENT_SPAWN_WORKSPACE.md R2, R14, R17 (Tier 2). Close a workspace that the caller created. A helper with
     * autoClose is closed for good, with no approval step: only its creator or a person gets here. Any other
     * workspace is stopped and kept. The rules are in SpawnService::stopWorkspace().
     *
     * @return array<string,mixed>
     */
    public static function stopWorkspace(string $id): array {
        try {
            return SpawnService::stopWorkspace($id);
        } catch (\Throwable $e) {
            return self::failure('stopWorkspace', $e);
        }
    }

    /**
     * AGENT_SPAWN_WORKSPACE.md R8 (Tier 2). A helper reports that its task is over. It writes RESULT.json, sets the
     * state, records the event and sends the parent a Relay message; it closes nothing. The rules are in
     * SpawnService::finishTask().
     *
     * @return array<string,mixed>
     */
    public static function finishTask(string $status, string $summary): array {
        try {
            return SpawnService::finishTask($status, $summary);
        } catch (\Throwable $e) {
            return self::failure('finishTask', $e);
        }
    }

    // ------------------------------------------------------------------
    // TIER 3 — destructive-proposal (docs/specs/PLUGIN_MANAGEMENT_TOOLS.md
    // "Phase 3 as built", 2026-09-09).
    //
    // The Activity tray proposal is the server-side approval boundary for a
    // destructive action. Codex also asks before plugin MCP tools according to
    // the person's setting, but that client-side prompt does not replace this
    // server-side check.
    //
    // Every method below is one of two shapes:
    //   validate*()  — refuses a bad request NOW (unknown id, nothing to do,
    //                   already at the target state). Pure: no write, no tray
    //                   entry. Called by both proposeX() (below) AND by unit
    //                   tests that want to assert "refused before any pending
    //                   item exists" without going through the tray.
    //   proposeX()   — calls validateX(), and on success writes a PENDING
    //                   Activity tray item (ActivityService::propose()) and
    //                   returns immediately. NEVER executes the action. The
    //                   params recorded in the pending item are EXACTLY what
    //                   executeApprovedX() will act on later — approval never
    //                   re-resolves "what did the caller mean" from scratch.
    //
    // A human approves or rejects via ActivityHandler's approve_activity /
    // reject_activity AJAX actions (Manager UI only — there is deliberately
    // NO MCP tool or CLI action that approves or rejects; exposing one would
    // let the same agent that proposes an action also approve it, which
    // defeats the entire point of this tier). approvePending()/
    // rejectPending() below are what those AJAX actions call.
    // ------------------------------------------------------------------

    /** Tier 3 tool name => AdminService method that executes it once a human approves. Single source of truth for approvePending()'s dispatch. */
    private const TIER3_EXECUTORS = [
        'aicli_delete_workspace' => 'executeApprovedDeleteWorkspace',
        'aicli_upgrade_agent'    => 'executeApprovedUpgradeAgent',
        // HOME_BACKUP.md Tier row: closes every session of the user, so it is
        // destructive-proposal like the other two, never Tier 2.
        'aicli_backup_home'      => 'executeApprovedBackupHome',
        // HOME_RESTORE.md Tier row: same reason as backup, plus it overwrites
        // (or merges into) the home's contents — destructive-proposal, never Tier 2.
        'aicli_restore_home'     => 'executeApprovedRestoreHome',
        // HOME_PERSIST_CONSOLIDATE_TOOLS.md Tier row (2026-09-17): closes every
        // session of the user and relaunches them — destructive-proposal.
        'aicli_consolidate_home' => 'executeApprovedConsolidateHome',
        // ARTEFACTS.md: a purge removes a notebook file. Only a person's Approve runs it.
        'aicli_purge_artefact'   => 'executeApprovedPurgeArtefact',
        // BOOT_DISK_SPACE.md R8 (#724): archive or remove old data of a home on the boot disk.
        // Both run the same detached job; Remove deletes for good, so both need a person's Approve.
        'aicli_archive_boot_data' => 'executeApprovedBootArchive',
        'aicli_remove_boot_data'  => 'executeApprovedBootArchive',
        // WORKSPACE_MOVE_BETWEEN_SERVERS.md (#982) slice 5: the Approve of a move proposal only opens the move dialog. It starts no move.
        'aicli_propose_workspace_move' => 'executeApprovedMoveProposal',
        // AGENT_RUN_ENTRY_POINT.md (#745). These two names are not agent tools: no MCP tool or CLI action proposes
        // them for an agent. AgentRunService::run() writes the pending item when a script asks. Only a person's
        // Approve runs them.
        // AGENT_CHANGE_SCOPE.md (#990): a start-option or variable change that an agent may not make alone.
        'aicli_set_workspace_args' => 'executeApprovedSetWorkspaceArgs',
        'aicli_set_agent_args'     => 'executeApprovedSetAgentArgs',
        'aicli_set_workspace_env'  => 'executeApprovedSetWorkspaceEnv',
        'aicli_run_authorise_script' => 'executeApprovedRunScript',
        'aicli_run_start'            => 'executeApprovedRunStart',
        'aicli_move_sessions'         => 'executeApprovedMoveSessions',
        // WORK_WHEN_STOPPED.md (#1600): the plugin itself asks; no agent tool or CLI verb has this name.
        WhenStoppedQueue::ASK_TOOL    => 'executeApprovedRestartForTasks',
        'aicli_bring_back_sessions'   => 'executeApprovedBringBackSessions',
        'aicli_propose_storage_path_move' => 'executeApprovedStoragePathMove',
        'aicli_propose_storage_conversion' => 'executeApprovedStorageConversion',
        'aicli_propose_storage_setting' => 'executeApprovedStorageSetting',
        // #996: an automatic install found a changed vendor install script and did not run it. Not an agent tool:
        // only InstallerScriptTrust::propose() writes this item. Only a person's Approve runs the script.
        InstallerScriptTrust::TOOL     => 'executeApprovedAgentInstaller',
    ];

    // ------------------------------------------------------------------
    // STORAGE_AGENT_TOOLS.md A1-A6 (#1052). Reads use the last background
    // measurement. Every operation that moves or changes storage waits for a
    // person's approval in the Activity tray.
    // ------------------------------------------------------------------

    /** Current storage paths, engines, destinations and running job state. */
    public static function storageSettings(): array {
        try {
            $config = ConfigService::getConfig();
            require_once __DIR__ . '/StoragePathResolver.php';
            require_once __DIR__ . '/StorageBackendPolicyService.php';
            require_once __DIR__ . '/StorageBackendMigrationService.php';
            require_once __DIR__ . '/StoragePathMoveJobService.php';
            require_once __DIR__ . '/HistoryMoveService.php';
            $migration = StorageBackendMigrationService::status();
            $pathMove = ['pending' => StoragePathMoveJobService::hasPending()];
            if (self::$storageJobStateReaderForTests !== null) {
                $state = (self::$storageJobStateReaderForTests)();
                $work = $state['work'] ?? null;
                $jobs = (array)($state['jobs'] ?? []);
            } else {
                $work = SupervisorService::getWorkState();
                $jobs = SupervisorService::listJobs();
            }
            return [
                'home_storage_path' => StoragePathResolver::homePersistPathFromConfig($config),
                'agent_storage_path' => StoragePathResolver::agentPersistPathFromConfig($config),
                'storage_backend_homes' => StorageBackendPolicyService::kindMode($config, StorageBackendPolicyService::KIND_HOMES),
                'storage_backend_agents' => StorageBackendPolicyService::kindMode($config, StorageBackendPolicyService::KIND_AGENTS),
                'home_cache_location' => (string)($config['home_cache_location'] ?? 'ram'),
                'home_cache_path' => (string)($config['home_cache_path'] ?? ''),
                'home_cache_ram_mb' => (int)($config['home_cache_ram_mb'] ?? 1024),
                'agent_tmp_location' => (string)($config['agent_tmp_location'] ?? 'ram'),
                'agent_tmp_path' => (string)($config['agent_tmp_path'] ?? ''),
                'history_move_path' => (string)($config['history_move_path'] ?? ''),
                'mounted_pools' => HistoryMoveService::mountedPools(),
                'storage_job' => [
                    'migration' => $migration,
                    'path_move' => $pathMove,
                    'supervisor' => is_array($work) ? $work : [],
                    'queued_jobs' => $jobs,
                    'running' => in_array((string)($migration['status'] ?? ''), ['queued', 'running'], true)
                        || !empty($pathMove['pending']) || $jobs !== []
                        || (string)($work['state'] ?? '') === 'running',
                ],
            ];
        } catch (\Throwable $e) {
            return self::failure('storageSettings', $e);
        }
    }

    /** Cached storage usage. This method never starts a measurement or walks a home. */
    public static function storageUsage(string $user = ''): array {
        try {
            $data = BootSpaceService::read();
            $users = array_unique(array_merge(array_keys((array)($data['history'] ?? [])), array_keys((array)($data['caches'] ?? []))));
            sort($users, SORT_STRING);
            if ($user !== '') {
                if (!preg_match('/^[A-Za-z0-9_][A-Za-z0-9._-]{0,127}$/D', $user)) return ['error' => 'Enter a valid home name.'];
                $users = in_array($user, $users, true) ? [$user] : [];
            }
            $homes = [];
            $workspaces = ConfigService::getWorkspaces()['sessions'] ?? [];
            foreach ($users as $name) {
                $history = BootSpaceService::cachedHistory((string)$name, $data) ?? [];
                $cache = BootSpaceService::cachedCache((string)$name, $data);
                $agentRows = [];
                foreach ($history as $agentId => $row) {
                    $store = HistoryStoreService::stores()[$agentId] ?? null;
                    $workspaceUsage = [];
                    foreach ((array)($row['workspace_usage'] ?? []) as $folderKey => $usage) {
                        if (!is_array($usage)) continue;
                        $workspaceUsage[] = [
                            'folder_key' => (string)$folderKey,
                            'workspace' => self::knownWorkspaceForHistoryHint($workspaces, (string)$name, (string)$agentId, (string)$folderKey),
                            'bytes' => (int)($usage['bytes'] ?? 0),
                            'files' => (int)($usage['files'] ?? 0),
                            'sessions' => (int)($usage['sessions'] ?? 0),
                            'older_than' => (array)($usage['older_than'] ?? []),
                        ];
                    }
                    $agentRows[$agentId] = [
                        'label' => (string)($store['label'] ?? $agentId),
                        'kind' => (string)($store['kind'] ?? 'unknown'),
                        'bytes' => (int)($row['bytes'] ?? 0),
                        'files' => (int)($row['files'] ?? 0),
                        'sessions' => (int)($row['sessions'] ?? 0),
                        'index_bytes' => (int)($row['index_bytes'] ?? 0),
                        'older_than' => (array)($row['older_than'] ?? []),
                        'partial' => !empty($row['partial']),
                        'workspace_usage' => $workspaceUsage,
                    ];
                }
                $homes[$name] = ['history' => $agentRows, 'caches' => $cache];
            }
            $agents = [];
            foreach ((array)($data['agents'] ?? []) as $row) {
                if (!is_array($row)) continue;
                $id = (string)($row['id'] ?? '');
                if ($id === '') continue;
                $agents[$id] = [
                    'name' => (string)($row['name'] ?? $id),
                    'storage' => (string)($row['storage'] ?? ''),
                    'current_bytes' => (int)($row['current_bytes'] ?? 0),
                    'previous_bytes' => (int)($row['previous_bytes'] ?? 0),
                    'total_bytes' => (int)($row['total_bytes'] ?? 0),
                ];
            }
            return [
                'measured_at' => (int)($data['measured_at'] ?? 0),
                'has_data' => $data !== null,
                'partial' => !empty($data['partial']),
                'history_ages' => [2, 7, 14, 30],
                'homes' => $homes,
                'agents' => $agents,
                'agent_tmp' => BootSpaceService::cachedAgentTmp($data),
                'message' => $data === null ? 'No storage measurement is available. Ask a person to start one with measure-boot-space.' : '',
            ];
        } catch (\Throwable $e) {
            return self::failure('storageUsage', $e);
        }
    }

    /** Match a history folder key to a current workspace only when its path encoding is known. */
    private static function knownWorkspaceForHistoryHint(array $sessions, string $user, string $agentId, string $folderKey): ?array {
        foreach ($sessions as $session) {
            if (!is_array($session) || (string)($session['user'] ?? 'root') !== $user || (string)($session['agentId'] ?? '') !== $agentId) continue;
            $path = (string)($session['path'] ?? '');
            if ($path === '') continue;
            $slug = preg_replace('/[^A-Za-z0-9]/', '-', $path) ?? '';
            $expected = $agentId === 'claude-code'
                ? 'claude:' . $slug
                : ($agentId === 'pi-coder' ? 'pi:--' . trim($slug, '-') . '--' : '');
            if ($expected !== '' && $expected === $folderKey) {
                return ['id' => (string)($session['id'] ?? ''), 'name' => (string)($session['name'] ?? ''), 'path' => $path];
            }
        }
        return null;
    }

    /** Start the Boot disk space measurement without starting a second worker. */
    public static function measureBootSpace(): array {
        if (BootSpaceService::isMeasuring()) return ['error' => 'A storage measurement is already running.'];
        return BootSpaceService::startMeasure()
            ? ['started' => true, 'message' => 'The storage measurement started. Watch the Boot disk space card for the result.']
            : ['error' => 'A storage measurement is already running.'];
    }

    private static function validStorageUser(string $user): bool {
        return preg_match('/^[A-Za-z0-9_][A-Za-z0-9._-]{0,127}$/D', $user) === 1;
    }

    private static function validateHistoryDestination(string $dest): ?string {
        require_once __DIR__ . '/HistoryMoveService.php';
        if (!HistoryMoveService::destinationShapeOk($dest)) return 'The folder for moved sessions is not valid.';
        $root = rtrim(getenv('AICLI_MNT_ROOT') ?: '/mnt', '/');
        $relative = substr(rtrim($dest, '/'), strlen($root) + 1);
        if (strpos(rtrim($dest, '/'), $root . '/') !== 0 || strpos($relative, '/') === false) {
            return 'Choose a folder inside a mounted pool, not the pool itself.';
        }
        if (!HistoryMoveService::destinationMounted($dest)) return HistoryMoveService::REFUSE_ARRAY_STOPPED;
        return null;
    }

    /** What is wrong with a folder for moved sessions, or null. */
    public static function historyFolderProblem(string $dest): ?string {
        return self::validateHistoryDestination($dest);
    }

    /** WORK_WHEN_STOPPED.md A2 (#1599): the archive rule of a person queues the same job as an approved move. */
    public static function queueArchiveRule(string $user, int $days, string $dest): array {
        return self::queueHistoryJob(HistoryJobService::OP_MOVE, ['user' => $user, 'agent' => 'all', 'days' => $days, 'dest' => $dest, 'databases' => true]);
    }

    private static function historyHomeDir(string $user): string {
        $env = getenv('AICLI_HISTORY_HOME_DIR');
        if ($env !== false && $env !== '') return rtrim($env, '/');
        return UtilityService::getWorkDir($user) . '/home';
    }

    /** Validate a session move and describe the cached selection. */
    public static function validateMoveSessions(string $user, string $agent, int $days, string $folder = ''): array {
        $user = trim($user); $agent = trim($agent); $folder = trim($folder);
        if (!self::validStorageUser($user)) return ['error' => 'Enter a valid home name.'];
        if (!in_array($days, [2, 7, 14, 30], true)) return ['error' => 'Choose an age of 2, 7, 14 or 30 days.'];
        $stores = HistoryStoreService::stores();
        if ($agent !== 'all' && !isset($stores[$agent])) return ['error' => 'Unknown agent.'];
        $config = ConfigService::getConfig();
        $dest = $folder !== '' ? $folder : (string)($config['history_move_path'] ?? '');
        if ($dest === '') return ['error' => 'Choose a folder for moved sessions first.'];
        $destinationError = self::validateHistoryDestination($dest);
        if ($destinationError !== null) return ['error' => $destinationError];
        if (StorageBackendMigrationService::isMigrationInProgress()) return ['error' => 'Wait for the storage migration to finish before moving conversation history.'];
        $history = BootSpaceService::cachedHistory($user);
        if ($history === null) return ['error' => 'No cached history measurement is available for this home. Ask a person to start one with measure-boot-space.'];
        $selected = $agent === 'all' ? array_keys($stores) : [$agent];
        $items = []; $bytes = 0; $files = 0; $sessions = 0;
        foreach ($selected as $id) {
            $store = $stores[$id];
            $row = $history[$id] ?? null;
            if ($store['kind'] !== 'files') {
                $items[$id] = ['label' => $store['label'], 'movable' => false, 'reason' => 'This agent stores history in a database.'];
                continue;
            }
            if (!is_array($row) || !isset($row['older_than'][$days])) {
                return ['error' => 'The last measurement does not include the requested age. Ask a person to start one with measure-boot-space.'];
            }
            $age = $row['older_than'][$days];
            $items[$id] = ['label' => $store['label'], 'movable' => true, 'bytes' => (int)$age['bytes'], 'files' => (int)$age['files'], 'sessions' => (int)$age['sessions']];
            $bytes += (int)$age['bytes']; $files += (int)$age['files']; $sessions += (int)$age['sessions'];
        }
        if ($files < 1) return ['error' => 'The last measurement lists no movable sessions for this request.'];
        $parts = [];
        foreach ($items as $id => $entry) {
            $parts[] = !empty($entry['movable'])
                ? $entry['label'] . ': ' . (int)$entry['sessions'] . ' sessions, ' . BootSpaceService::human((int)$entry['bytes'])
                : $entry['label'] . ': not movable (database history)';
        }
        $description = 'Move sessions older than ' . $days . ' days for ' . $user . ' to ' . $dest . '. ' . implode('; ', $parts)
            . '. About ' . $files . ' files and ' . BootSpaceService::human($bytes) . ' will move. No session closes. A person must approve this request.';
        return ['description' => $description, 'params' => ['user' => $user, 'agent' => $agent, 'days' => $days, 'dest' => $dest, 'items' => $items]];
    }

    public static function proposeMoveSessions(string $user, string $agent, int $days, string $folder = ''): array {
        $check = self::validateMoveSessions($user, $agent, $days, $folder);
        return isset($check['error']) ? $check : self::proposePending('aicli_move_sessions', $check['description'], $check['params']);
    }

    /** Validate a bring-back request and guard the boot disk before proposing. */
    public static function validateBringBackSessions(string $user, string $agent, string $folder = ''): array {
        $user = trim($user); $agent = trim($agent); $folder = trim($folder);
        if (!self::validStorageUser($user)) return ['error' => 'Enter a valid home name.'];
        $stores = HistoryStoreService::stores();
        if ($agent !== 'all' && !isset($stores[$agent])) return ['error' => 'Unknown agent.'];
        $config = ConfigService::getConfig();
        $dest = $folder !== '' ? $folder : (string)($config['history_move_path'] ?? '');
        if ($dest === '') return ['error' => 'Choose a folder for moved sessions first.'];
        $destinationError = self::validateHistoryDestination($dest);
        if ($destinationError !== null) return ['error' => $destinationError];
        if (StorageBackendMigrationService::isMigrationInProgress()) return ['error' => 'Wait for the storage migration to finish before bringing sessions back.'];
        $moved = HistoryMoveService::movedSummary($dest, $user);
        $selected = $agent === 'all' ? $moved : (isset($moved[$agent]) ? [$agent => $moved[$agent]] : []);
        if ($selected === []) return ['error' => 'No moved sessions were found for this request.'];
        $bytes = 0; $files = 0; $items = [];
        foreach ($selected as $id => $row) {
            $label = (string)($stores[$id]['label'] ?? $id);
            $items[$id] = ['label' => $label, 'files' => (int)$row['files'], 'bytes' => (int)$row['bytes']];
            $files += (int)$row['files']; $bytes += (int)$row['bytes'];
        }
        $home = self::historyHomeDir($user);
        $refusal = BootSpaceService::writeGuard($home, $bytes, 'bringing the sessions back', ['no_track' => true]);
        if ($refusal !== null) return ['error' => $refusal];
        $description = 'Bring back ' . $files . ' moved session files (' . BootSpaceService::human($bytes) . ') for ' . $user . ' from ' . $dest
            . '. ' . implode('; ', array_map(static fn($id, $row) => $row['label'] . ': ' . $row['files'] . ' files, ' . BootSpaceService::human($row['bytes']), array_keys($items), array_values($items)))
            . '. Existing files are not overwritten. A person must approve this request.';
        return ['description' => $description, 'params' => ['user' => $user, 'agent' => $agent, 'dest' => $dest, 'items' => $items, 'bytes' => $bytes]];
    }

    public static function proposeBringBackSessions(string $user, string $agent, string $folder = ''): array {
        $check = self::validateBringBackSessions($user, $agent, $folder);
        return isset($check['error']) ? $check : self::proposePending('aicli_bring_back_sessions', $check['description'], $check['params']);
    }

    /** Validate a target for a path move using the Storage tab's target rule. */
    public static function validateStoragePathMove(string $kind, string $path): array {
        $kind = trim($kind); $path = trim($path);
        if (!in_array($kind, ['homes', 'agents'], true)) return ['error' => 'Choose homes or agents.'];
        if ($path === '') return ['error' => 'Enter a storage folder.'];
        if (StorageBackendMigrationService::isMigrationInProgress()) return ['error' => 'A storage job is already running. Wait for it to finish.'];
        if (StoragePathMoveJobService::hasPending()) return ['error' => 'A storage path move is already queued. Wait for it to finish.'];
        $config = ConfigService::getConfig();
        $configKey = $kind === 'homes' ? 'home_storage_path' : 'agent_storage_path';
        $current = $kind === 'homes' ? StoragePathResolver::homePersistPathFromConfig($config) : StoragePathResolver::agentPersistPathFromConfig($config);
        if ($path === $current) return ['error' => 'That is already the current storage folder.'];
        $targetKind = $kind === 'homes' ? 'home' : 'agent';
        $check = self::$storageTargetValidatorForTests !== null
            ? (self::$storageTargetValidatorForTests)($targetKind, $path, $config)
            : StorageTargetService::validateTarget($targetKind, $path, $config);
        if (empty($check['ok'])) return ['error' => (string)($check['message'] ?? 'The storage folder is not available.')];
        $resolved = (string)($check['resolved_path'] ?: $path);
        $data = BootSpaceService::read();
        $bytes = 0;
        foreach ((array)($data['parts'] ?? []) as $part) {
            $key = (string)($part['key'] ?? '');
            if (($kind === 'homes' && strpos($key, 'home:') === 0) || ($kind === 'agents' && strpos($key, 'agents:') === 0)) $bytes += (int)($part['bytes'] ?? 0);
        }
        $size = $data === null ? 'the size is not available from the last measurement' : 'about ' . BootSpaceService::human($bytes) . ' from the last measurement';
        $description = 'Move ' . $kind . ' storage from ' . $current . ' to ' . $resolved . '. The move closes the sessions that use this storage, saves their changes, copies ' . $size . ', then relaunches the sessions. A person must approve this request.';
        return ['description' => $description, 'params' => ['kind' => $kind, 'path' => $resolved, 'old_path' => $current, 'estimated_bytes' => $bytes, 'config_key' => $configKey]];
    }

    public static function proposeStoragePathMove(string $kind, string $path): array {
        $check = self::validateStoragePathMove($kind, $path);
        return isset($check['error']) ? $check : self::proposePending('aicli_propose_storage_path_move', $check['description'], $check['params']);
    }

    /** Run the migration preflight before proposing a backend conversion. */
    public static function validateStorageConversion(string $kind, string $target): array {
        $kind = trim($kind); $target = trim($target);
        if (!in_array($kind, ['homes', 'agents'], true)) return ['error' => 'Choose homes or agents.'];
        if (!in_array($target, ['layering', 'passthrough'], true)) return ['error' => 'Choose layering or passthrough.'];
        $check = self::storageConversionPreflight($target, ConfigService::getConfig(), $kind);
        if (($check['status'] ?? '') !== 'ok') return ['error' => (string)($check['message'] ?? 'The storage conversion is refused.')];
        $wearAcknowledgementRequired = !empty($check['requires_acknowledgement']);
        $description = (string)$check['message'];
        if ($wearAcknowledgementRequired) {
            $description .= ' A person must approve this request to acknowledge the removable-drive wear warning.';
        } else {
            $description .= ' A person must approve this conversion.';
        }
        return ['description' => $description, 'params' => [
            'kind' => $kind,
            'target' => $target,
            'wear_acknowledgement_required' => $wearAcknowledgementRequired,
        ]];
    }

    public static function proposeStorageConversion(string $kind, string $target): array {
        try {
            $check = self::validateStorageConversion($kind, $target);
            return isset($check['error']) ? $check : self::proposePending('aicli_propose_storage_conversion', $check['description'], $check['params']);
        } catch (\Throwable $e) {
            return self::failure('proposeStorageConversion', $e);
        }
    }

    /** Run the migration preflight, with a fixture seam for approval tests. */
    private static function storageConversionPreflight(string $target, array $config, string $kind): array {
        if (self::$storageMigrationPreflightForTests !== null) {
            return (self::$storageMigrationPreflightForTests)($target, $config, $kind);
        }
        return StorageBackendMigrationService::preflight($target, $config, [], $kind);
    }

    /** Only these two storage setting changes can be proposed by an agent. */
    public static function validateStorageSetting(string $key, string $value): array {
        if (!in_array($key, ['home_cache_location', 'agent_tmp_location'], true)) return ['error' => 'Only home_cache_location and agent_tmp_location can be proposed here.'];
        $allowed = $key === 'home_cache_location' ? ['ram', 'pool'] : ['ram', 'pool', 'boot'];
        if (!in_array($value, $allowed, true)) return ['error' => "Choose one of: " . implode(', ', $allowed) . '.'];
        $config = ConfigService::getConfig();
        if ((string)($config[$key] ?? 'ram') === $value) return ['error' => 'That storage location is already set.'];
        if ($value === 'pool') {
            $pathKey = $key === 'home_cache_location' ? 'home_cache_path' : 'agent_tmp_path';
            $path = (string)($config[$pathKey] ?? '');
            if ($path === '' || self::validateHistoryDestination($path) !== null) return ['error' => 'Choose a folder under a mounted pool before changing this location to pool.'];
        }
        if ($key === 'agent_tmp_location' && $value === 'boot' && !AgentTempService::bootAllowed()) return ['error' => 'The boot disk is not an internal disk, so it cannot hold agent temporary files.'];
        $label = $key === 'home_cache_location' ? 'home cache location' : 'agent temporary folder';
        return ['description' => 'Change the ' . $label . ' from ' . (string)($config[$key] ?? 'ram') . ' to ' . $value . '. New sessions will use this location. Existing files are not moved. A person must approve this request.',
            'params' => ['key' => $key, 'value' => $value]];
    }

    public static function proposeStorageSetting(string $key, string $value): array {
        $check = self::validateStorageSetting($key, $value);
        return isset($check['error']) ? $check : self::proposePending('aicli_propose_storage_setting', $check['description'], $check['params']);
    }

    /** Recheck, then queue the same history supervisor job as the Storage card. */
    private static function queueHistoryJob(string $op, array $params): array {
        require_once __DIR__ . '/HistoryJobService.php';
        require_once __DIR__ . '/SupervisorService.php';
        require_once __DIR__ . '/ActivityService.php';
        $user = (string)$params['user']; $agent = (string)$params['agent']; $dest = (string)$params['dest'];
        $jobId = SupervisorService::generateJobId($op, 'home', $user);
        if (!HistoryJobService::writeOptions($jobId, [
            'op' => $op, 'user' => $user, 'agent' => $agent, 'days' => (int)($params['days'] ?? 0),
            'dest' => $dest, 'home' => self::historyHomeDir($user), 'databases' => ($params['databases'] ?? false) === true,
        ])) return ['error' => 'Could not prepare the job. Try again.'];
        if (!SupervisorService::enqueue('home', $user, $op, 'user_history', 5, $jobId)) {
            HistoryJobService::deleteOptions($jobId);
            return ['error' => 'Could not queue the job. Try again.'];
        }
        $label = $op === HistoryJobService::OP_BACK ? "Bringing back old sessions for $user" : 'Moving old sessions of ' . $user . ' to ' . basename($dest);
        ActivityService::register('storage_job_' . $jobId, 'storage', $label, ['step' => 'Queued', 'progress' => 5, 'meta' => ['jobId' => $jobId, 'cancel' => 'none']]);
        SupervisorService::wake();
        return ['job_id' => $jobId, 'message' => 'Queued. Watch the activity tray for progress.'];
    }

    public static function executeApprovedMoveSessions(array $params): array {
        $check = self::validateMoveSessions((string)($params['user'] ?? ''), (string)($params['agent'] ?? ''), (int)($params['days'] ?? 0), (string)($params['dest'] ?? ''));
        if (isset($check['error'])) return $check;
        $fresh = $check['params'];
        $queued = self::queueHistoryJob(HistoryJobService::OP_MOVE, $fresh);
        return isset($queued['error']) ? $queued : ['finishText' => 'The move is queued.', 'job_id' => $queued['job_id']];
    }

    public static function executeApprovedBringBackSessions(array $params): array {
        $check = self::validateBringBackSessions((string)($params['user'] ?? ''), (string)($params['agent'] ?? ''), (string)($params['dest'] ?? ''));
        if (isset($check['error'])) return $check;
        $fresh = $check['params'];
        $queued = self::queueHistoryJob(HistoryJobService::OP_BACK, $fresh);
        return isset($queued['error']) ? $queued : ['finishText' => 'The sessions are coming back.', 'job_id' => $queued['job_id']];
    }

    public static function executeApprovedStoragePathMove(array $params): array {
        $check = self::validateStoragePathMove((string)($params['kind'] ?? ''), (string)($params['path'] ?? ''));
        if (isset($check['error'])) return $check;
        if (isset($params['old_path']) && (string)$params['old_path'] !== (string)$check['params']['old_path']) {
            return ['error' => 'The current storage folder changed after this request. Propose the move again.'];
        }
        $kind = (string)$check['params']['kind']; $config = ConfigService::getConfig();
        require_once __DIR__ . '/../handlers/StorageHandler.php';
        $result = $kind === 'homes'
            ? \AICliAgents\Handlers\StorageHandler::queuePathMove($config, '', (string)$check['params']['path'])
            : \AICliAgents\Handlers\StorageHandler::queuePathMove($config, (string)$check['params']['path'], '');
        if (($result['status'] ?? '') !== 'queued') return ['error' => (string)($result['message'] ?? 'The storage move was not queued.')];
        return ['finishText' => 'The storage move is queued. The sessions will close and relaunch around the move.', 'job_id' => (string)($result['job_id'] ?? '')];
    }

    public static function executeApprovedStorageConversion(array $params): array {
        $check = self::validateStorageConversion((string)($params['kind'] ?? ''), (string)($params['target'] ?? ''));
        if (isset($check['error'])) return $check;
        $kind = (string)$check['params']['kind']; $target = (string)$check['params']['target'];
        $config = ConfigService::getConfig();
        $preflight = self::storageConversionPreflight($target, $config, $kind);
        if (($preflight['status'] ?? '') !== 'ok') return ['error' => (string)($preflight['message'] ?? 'The storage conversion is refused.')];
        $acknowledged = !empty($params['wear_acknowledgement_required']);
        if (!empty($preflight['requires_acknowledgement']) && !$acknowledged) {
            return ['error' => 'The target now needs a removable-drive wear acknowledgement. Propose the conversion again so a person can review and approve the warning.'];
        }
        $result = self::$storageMigrationStartForTests !== null
            ? (self::$storageMigrationStartForTests)($target, $acknowledged, $config, $kind)
            : StorageBackendMigrationService::startAsync($target, $acknowledged, $config, [], $kind);
        if (($result['status'] ?? '') !== 'queued') return ['error' => (string)($result['message'] ?? 'The storage conversion was not queued.')];
        return ['finishText' => 'The storage conversion is queued.', 'job_id' => (string)($result['job_id'] ?? '')];
    }

    public static function executeApprovedStorageSetting(array $params): array {
        $check = self::validateStorageSetting((string)($params['key'] ?? ''), (string)($params['value'] ?? ''));
        if (isset($check['error'])) return $check;
        $key = (string)$check['params']['key']; $value = (string)$check['params']['value'];
        if (!ConfigService::saveConfig([$key => $value])) return ['error' => 'Write failed.'];
        self::emitEvent('settings.changed', ['name' => $key], "Setting '$key' changed", ['key' => $key, 'value' => $value, 'changed' => true]);
        return ['finishText' => 'The storage location setting changed.'];
    }

    /** R10: a person approved an unknown or changed script. Stores its hash on the Authorised scripts list. @param array<string,mixed> $params @return array<string,mixed> */
    public static function executeApprovedRunScript(array $params): array {
        return AgentRunService::approveScript($params);
    }

    /** #996: a person approved a changed vendor install script. Records it as trusted and starts the install. @param array<string,mixed> $params @return array<string,mixed> */
    public static function executeApprovedAgentInstaller(array $params): array {
        return InstallerScriptTrust::executeApproved($params);
    }

    /** R13: a person approved a run that may change things. Starts it now. @param array<string,mixed> $params @return array<string,mixed> */
    public static function executeApprovedRunStart(array $params): array {
        return AgentRunService::startApproved($params);
    }

    /**
     * Validate a workspace deletion and describe its consequence in plain
     * language, WITHOUT writing anything. Refuses only when `id` does not
     * name a known workspace — deleting a running workspace, or a Relay
     * actor, is allowed (the description says what will happen; the human
     * decides).
     *
     * @return array{error:string}|array{description:string,params:array<string,mixed>}
     */
    public static function validateDeleteWorkspace(string $id): array {
        $session = self::findSession($id);
        if ($session === null) {
            return ['error' => "No workspace with id '$id' was found."];
        }
        $name    = (string)($session['name'] ?? $id);
        $path    = (string)($session['path'] ?? '');
        $agentId = (string)($session['agentId'] ?? '');

        $consequence = "Delete workspace \"$name\" ($path, agent: $agentId).";
        if (ProcessManager::isRunning($id)) {
            $consequence .= ' It is currently running; it will be closed first (a graceful close, the same as clicking the tab\'s close button).';
        }
        try {
            $actor = AgentRelayService::actorStatus($id);
            if (!empty($actor['is_actor']) && empty($actor['paused'])) {
                $topics = implode(', ', array_map('strval', $actor['topics'] ?? []));
                $consequence .= " It owns the Relay topic(s) $topics — deleting it pauses automatic Relay restart for those topics.";
            }
        } catch (\Throwable $e) {
            // Best-effort description enrichment only — a Relay read fault must
            // never block a Tier 3 proposal from being described and offered.
        }
        $consequence .= ' The workspace record and its saved arguments/environment are removed. This cannot be undone from the Manager UI.';

        return ['description' => $consequence, 'params' => ['id' => $id]];
    }

    /**
     * Tier 3. Validate, then propose — never executes. See the class doc
     * above this section for the shape every Tier 3 tool follows.
     *
     * @return array<string,mixed>
     */
    public static function proposeDeleteWorkspace(string $id): array {
        try {
            // #866 (John, 2026-10-31): the creator of a workspace closes it for good with no approval; a person gets a
            // notice. Every other caller (a person's shell, another workspace, a workspace a person made) falls
            // through to the Tier 3 proposal below.
            $own = SpawnService::closeOwn($id);
            if ($own !== null) return isset($own['error']) ? $own : ['closed' => true] + $own;
            $validated = self::validateDeleteWorkspace($id);
            if (isset($validated['error'])) return $validated;
            return self::proposePending('aicli_delete_workspace', $validated['description'], $validated['params']);
        } catch (\Throwable $e) {
            return self::failure('proposeDeleteWorkspace', $e);
        }
    }

    /**
     * The validated action itself, run ONLY by approvePending() after a human
     * approves — never by proposeDeleteWorkspace() or any tool call. Re-checks
     * that the target still exists (spec Edge Case: "a workspace is deleted
     * while an agent holds a reference" — here the target may simply have
     * been deleted or renamed between proposal and approval), then reuses the
     * SAME sequence the drawer's own close-and-remove flow uses
     * (AICliAgentsTerminal.tsx closeTab(): pause a live Relay actor, graceful
     * close, forget Relay traces, remove the record, re-adopt owners) — no
     * new holder-check logic invented here.
     *
     * @param array<string,mixed> $params From the pending item's own 'meta.params' (see propose()).
     * @return array<string,mixed>
     */
    public static function executeApprovedDeleteWorkspace(array $params): array {
        try {
            $id = (string)($params['id'] ?? '');
            if ($id === '') return ['error' => 'This pending item has no workspace id recorded.'];
            $session = self::findSession($id);
            if ($session === null) {
                return ['error' => "Workspace '$id' no longer exists; nothing to delete."];
            }

            // #687: mark the delete BEFORE the close. The close takes seconds. A browser
            // tab that still shows the workspace sends `start` in that time, and the
            // session would come back as an untracked one. `start` refuses a marked id.
            ConfigService::markWorkspaceDeleting($id);

            try {
                $actor = AgentRelayService::actorStatus($id);
                if (!empty($actor['is_actor']) && empty($actor['paused'])) {
                    AgentRelayService::pauseActorWorkspace($id);
                }
            } catch (\Throwable $e) {
                // Best-effort — a Relay fault must not block the delete itself.
            }

            if (ProcessManager::isRunning($id)) {
                SpawnService::closeProcess($id, (string)($session['agentId'] ?? ''), (string)($session['path'] ?? ''));
            }

            try { AgentRelayService::forgetSessionRelayTraces($id); }
            catch (\Throwable $e) { /* best-effort cleanup, same as UtilityHandler::saveWorkspaces() */ }

            $workspaces = ConfigService::getWorkspaces();
            $remaining = array_values(array_filter(
                $workspaces['sessions'] ?? [],
                static fn($w): bool => is_array($w) && (string)($w['id'] ?? '') !== $id
            ));
            $ok = ConfigService::saveWorkspaces(['sessions' => $remaining, 'activeId' => $workspaces['activeId'] ?? null], [$id]);
            if (!$ok) {
                ConfigService::clearWorkspaceDeleting($id);   // the record stays, so the workspace may start again
                return ['error' => ConfigService::lastWorkspaceSaveMessage() ?? 'Could not save the workspace removal.'];
            }
            // AGENT_SPAWN_WORKSPACE.md R5: the flags file of a helper workspace goes with its record.
            ArgsService::deleteIdArgs($id);

            // This delete path goes through ConfigService::saveWorkspaces() directly,
            // not the save_workspaces AJAX action — UtilityHandler::saveWorkspaces()'s
            // own event-subscription sweep never runs for it, so sweep here too.
            if (class_exists('\\AICliAgents\\Services\\EventSubscriptionStore')) {
                try { EventSubscriptionStore::reapStale(array_column($remaining, 'id')); }
                catch (\Throwable $e) { /* best-effort, same as the Relay-trace cleanup above */ }
            }

            try { AgentRelayService::reAdoptOwnersByIdentity(); }
            catch (\Throwable $e) { /* best-effort, same as UtilityHandler::saveWorkspaces() */ }

            // #865 item 5: a helper that a person deletes through the tray also loses its worktree when it is merged
            // and clean (and its Codex trust). Unmerged work is kept and the reply names the branch.
            // #865 decision D: when the session still runs after the close, the worktree is NOT touched. The clean-up is
            // queued and runs when the session has stopped (the same queue as a person's close in the drawer).
            $spawnData = is_array($session['spawn'] ?? null) ? $session['spawn'] : [];
            $wtData = is_array($spawnData['worktree'] ?? null) ? $spawnData['worktree'] : null;
            if (ProcessManager::isRunning($id)) {
                $queued = SpawnService::queuePersonClosed($session);
                $worktree = ['removed' => false, 'kept' => $wtData !== null, 'branch' => (string)($wtData['branch'] ?? ''), 'queued' => $queued,
                    'reason' => 'the session did not stop' . ($queued ? ', so the clean-up is queued and runs when it has stopped' : '')];
            } else {
                $worktree = SpawnService::finishRemoval($session);
                SpawnService::reportApprovedRemoval($session, $worktree);
            }
            // #865 decision G: the person sees the outcome in the finish text of the tray row.
            if ($wtData === null) $finish = '';
            elseif (!empty($worktree['removed'])) $finish = 'the worktree was removed';
            elseif (!empty($worktree['kept'])) $finish = 'the worktree is kept (branch ' . $worktree['branch'] . '): ' . $worktree['reason'];
            else $finish = '';
            return ['id' => $id, 'name' => (string)($session['name'] ?? $id), 'worktree' => $worktree, 'finishText' => $finish];
        } catch (\Throwable $e) {
            return self::failure('executeApprovedDeleteWorkspace', $e);
        }
    }

    /**
     * Validate an agent upgrade and describe its consequence, WITHOUT writing
     * anything. Refuses when: the agent id is unknown; the agent is not
     * installed (Tier 3 upgrades an installed agent — installing a new one is
     * a separate, not-yet-built candidate, see the spec's "deferred" list);
     * no target version was given AND none is known from the last update
     * check; or the target version is already what is installed.
     *
     * @return array{error:string}|array{description:string,params:array<string,mixed>}
     */
    public static function validateUpgradeAgent(string $agentId, string $version = ''): array {
        if (!self::agentExists($agentId)) {
            return ['error' => "Unknown agent '$agentId'. Ask aicli_list_agents for valid ids."];
        }
        $registry = AgentRegistry::getRegistry();
        $agent = $registry[$agentId] ?? [];
        if (empty($agent['is_installed'])) {
            return ['error' => "'$agentId' is not installed. Tier 3 upgrade_agent only upgrades an ALREADY-INSTALLED agent."];
        }
        $installed = (string)($agent['version'] ?? 'unknown');

        $version = trim($version);
        if ($version === '') {
            $update = null;
            try { $update = VersionCheckService::hasUpdate($agentId); }
            catch (\Throwable $e) { /* no cache entry yet is normal, not a failure — falls through to the refusal below */ }
            $version = (string)($update['available'] ?? '');
            if ($version === '') {
                return ['error' => "No update is currently known for '$agentId'. Call aicli_check_updates first, or pass an explicit version."];
            }
        }
        if ($version === $installed) {
            return ['error' => "'$agentId' is already at version '$installed'."];
        }

        $name = (string)($agent['name'] ?? $agentId);
        $sessions = TerminalService::listActiveSessionsForAgent($agentId);
        $consequence = "Upgrade $name ($agentId) from $installed to $version.";
        if ($sessions !== []) {
            $n = count($sessions);
            $consequence .= " $n workspace(s) currently run $name; the upgrade will WAIT for them to close on their own "
                . '(the same safe default the Store tab uses) rather than force-closing them. '
                . 'Force-closing running sessions is not offered by this tool — use the Manager UI for that.';
        } else {
            $consequence .= " No workspace is currently running $name, so the upgrade starts immediately on approval.";
        }

        return ['description' => $consequence, 'params' => ['agentId' => $agentId, 'version' => $version]];
    }

    /**
     * Tier 3. Validate, then propose — never executes.
     *
     * @return array<string,mixed>
     */
    public static function proposeUpgradeAgent(string $agentId, string $version = ''): array {
        try {
            $validated = self::validateUpgradeAgent($agentId, $version);
            if (isset($validated['error'])) return $validated;
            return self::proposePending('aicli_upgrade_agent', $validated['description'], $validated['params']);
        } catch (\Throwable $e) {
            return self::failure('proposeUpgradeAgent', $e);
        }
    }

    /**
     * The validated action itself, run ONLY by approvePending(). Reuses
     * AgentHandler::installCore() — the EXACT non-$_GET-dependent core of the
     * Store tab's own "Upgrade" click (AgentHandler::install() is now a thin
     * $_GET-reading wrapper around it) — with $force=false ALWAYS: this tool
     * never force-closes a running session. If sessions are still running at
     * approval time, installCore() queues the upgrade via
     * PendingAgentUpgradeService exactly the way a human's own non-forced
     * click would, and the supervisor picks it up once they close — no new
     * upgrade path, no bypass of #71's queueing safety.
     *
     * @param array<string,mixed> $params From the pending item's own 'meta.params'.
     * @return array<string,mixed>
     */
    public static function executeApprovedUpgradeAgent(array $params): array {
        try {
            $agentId = (string)($params['agentId'] ?? '');
            $version = (string)($params['version'] ?? '');
            if ($agentId === '') return ['error' => 'This pending item has no agent id recorded.'];
            if (!self::agentExists($agentId)) {
                return ['error' => "Agent '$agentId' no longer exists; nothing to upgrade."];
            }
            $result = \AICliAgents\Handlers\AgentHandler::installCore($agentId, $version, '', false);
            if (($result['status'] ?? '') !== 'ok') {
                return ['error' => (string)($result['message'] ?? 'The upgrade could not be started.')];
            }
            return ['agentId' => $agentId, 'version' => $version, 'detail' => $result];
        } catch (\Throwable $e) {
            return self::failure('executeApprovedUpgradeAgent', $e);
        }
    }

    /**
     * HOME_BACKUP.md Tier row. Validate a home-backup request and describe its
     * consequence in plain language, WITHOUT writing anything or closing any
     * session. Refuses when `user` has no home to back up (the same set the
     * Storage tab's Home backup card offers, R12) or when `quiesce` is neither
     * 'cold' nor 'warm'. `target`, when given, gets only a shape check here —
     * the real FUSE/durability/free-space verdict (R2) runs inside
     * StorageHandler::backupHome() itself once approved, the same "validate()
     * is a fast pre-check, the executor does the real work" split
     * validateDeleteWorkspace()/executeApprovedDeleteWorkspace() already use.
     *
     * @return array{error:string}|array{description:string,params:array<string,mixed>}
     */
    public static function validateBackupHome(string $user, array $opts = []): array {
        $user = trim($user);
        if ($user === '') return ['error' => 'A user is required.'];

        $homes = [];
        try {
            $status = StorageMetricsService::getStatus();
            $homes = is_array($status['homes'] ?? null) ? $status['homes'] : [];
        } catch (\Throwable $e) {
            return self::failure('validateBackupHome', $e);
        }
        if (!array_key_exists($user, $homes)) {
            return ['error' => "'$user' has no home to back up."];
        }

        // HOME_BACKUP.md #287: the home's OWN settings (inherits the old global
        // backup_* values once when the home has none yet).
        require_once __DIR__ . '/HomeBackupSettingsService.php';
        $homeSettings = HomeBackupSettingsService::get($user);
        $quiesce = (string)($opts['quiesce'] ?? $homeSettings['quiesce']);
        if (!in_array($quiesce, ['cold', 'warm'], true)) {
            return ['error' => "'$quiesce' is not a valid quiesce mode. Use 'cold' or 'warm'."];
        }

        $target = trim((string)($opts['target'] ?? ''));
        if ($target !== '' && $target[0] !== '/') {
            return ['error' => "'$target' is not an absolute path."];
        }
        $effectiveTarget = $target !== '' ? $target : (string)$homeSettings['target'];
        if ($effectiveTarget === '') {
            return ['error' => "No backup target is set for $user's home. Set one with Backup on the home's card in Settings > Storage, or pass `target`."];
        }

        $mode = $quiesce === 'cold' ? 'cold (closes every running session first)' : 'warm (no close, best effort)';
        $consequence = "Back up $user's home to $effectiveTarget, $mode. "
            . ($quiesce === 'cold'
                ? "$user's running sessions are closed, the home is baked if it is a layer stack, then copied; every session relaunches afterward, and any session that was working gets a Continue nudge. "
                : "Sessions are left running; the snapshot is marked warm. ")
            . 'This does not run on its own — only the operator\'s own schedule runs a backup without a human approval step.';

        return ['description' => $consequence, 'params' => ['user' => $user, 'quiesce' => $quiesce, 'target' => $target]];
    }

    /**
     * Tier 3. Validate, then propose — never executes. See the class doc
     * above this section for the shape every Tier 3 tool follows.
     *
     * @return array<string,mixed>
     */
    public static function proposeBackupHome(string $user, array $opts = []): array {
        try {
            $validated = self::validateBackupHome($user, $opts);
            if (isset($validated['error'])) return $validated;
            return self::proposePending('aicli_backup_home', $validated['description'], $validated['params']);
        } catch (\Throwable $e) {
            return self::failure('proposeBackupHome', $e);
        }
    }

    /**
     * The validated action itself, run ONLY by approvePending() after a human
     * approves — never by proposeBackupHome() or any tool call. Re-checks that
     * `user` still has a home (the target may have been deleted between
     * proposal and approval, the same Edge Case executeApprovedDeleteWorkspace
     * re-checks for a workspace id), then hands off to
     * StorageHandler::backupHome() — the SAME public entry point the
     * `backup_home` AJAX action and the CLI's `backup-home --scheduled` call —
     * so approval never re-implements the close/bake/copy/relaunch sequence.
     *
     * @param array<string,mixed> $params From the pending item's own 'meta.params' (see propose()).
     * @return array<string,mixed>
     */
    public static function executeApprovedBackupHome(array $params): array {
        try {
            $user = (string)($params['user'] ?? '');
            if ($user === '') return ['error' => 'This pending item has no user recorded.'];

            $homes = [];
            try {
                $status = StorageMetricsService::getStatus();
                $homes = is_array($status['homes'] ?? null) ? $status['homes'] : [];
            } catch (\Throwable $e) {
                return self::failure('executeApprovedBackupHome', $e);
            }
            if (!array_key_exists($user, $homes)) {
                return ['error' => "'$user' no longer has a home; nothing to back up."];
            }

            $opts = [];
            if (isset($params['quiesce']) && (string)$params['quiesce'] !== '') $opts['quiesce'] = (string)$params['quiesce'];
            if (isset($params['target']) && (string)$params['target'] !== '') $opts['target'] = (string)$params['target'];

            if (!class_exists('\AICliAgents\Handlers\StorageHandler')) { require_once __DIR__ . '/../handlers/StorageHandler.php'; }
            $result = \AICliAgents\Handlers\StorageHandler::backupHome($user, $opts);
            if (($result['status'] ?? '') === 'error') {
                return ['error' => (string)($result['message'] ?? 'The backup could not be started.')];
            }
            return array_merge(['user' => $user], $result);
        } catch (\Throwable $e) {
            return self::failure('executeApprovedBackupHome', $e);
        }
    }

    /**
     * HOME_PERSIST_CONSOLIDATE_TOOLS.md Tier 3 (2026-09-17). Validate a home
     * consolidate and describe its consequence in plain language, WITHOUT
     * queuing anything, marking anything, or closing any session. The
     * description names the sessions that WILL be closed on approval — the
     * same list the Storage tab's own confirm dialog shows.
     *
     * @return array{error:string}|array{description:string,params:array<string,mixed>}
     */
    public static function validateConsolidateHome(string $user): array {
        $resolved = self::resolveHomeUser($user);
        if (isset($resolved['error'])) return $resolved;
        $u = (string)$resolved['user'];
        $home = $resolved['home'];
        if (!class_exists('\\AICliAgents\\Services\\ConsolidateState')) { require_once __DIR__ . '/ConsolidateState.php'; }
        if (ConsolidateState::isHomeConsolidating($u)) {
            return ['error' => "$u's home is already being consolidated."];
        }
        $layers = (int)($home['layers'] ?? 0);
        $mb     = (int)round((float)($home['physical_mb'] ?? 0));
        $dirty  = (int)($home['dirty_mb'] ?? 0);
        if (!class_exists('\\AICliAgents\\Handlers\\StorageHandler')) { require_once __DIR__ . '/../handlers/StorageHandler.php'; }
        $sessions = \AICliAgents\Handlers\StorageHandler::listHomeSessions($u);
        $n = count($sessions);
        $named = array_map(function (array $s): string {
            $agent = $s['name'] !== '' ? $s['name'] : $s['agentId'];
            return $agent . ' in ' . ($s['path'] !== '' ? $s['path'] : '(no folder)');
        }, array_slice($sessions, 0, 6));
        $list = implode(', ', $named) . ($n > 6 ? ', …' : '');
        // CONSOLIDATE_RELAUNCH_CLOSED_SET.md (2026-09-17): capture the sessions
        // OPEN NOW, at propose time, into the params. The user often closes a
        // session between proposal and approval — the plugin's own "Storage
        // reclaim needed / Close now" banner asks them to — so by the time the
        // approved consolidate runs, listActiveSessionsForHome is empty and the
        // consolidate has nothing to relaunch. This captured set is what the
        // approve path seeds the relaunch manifest from, so a session the user
        // closed on the plugin's prompt still comes back, resumed.
        $relaunchSet = [];
        foreach ($sessions as $s) {
            $sid = (string)($s['id'] ?? '');
            $wp  = (string)($s['path'] ?? '');
            $aid = (string)($s['agentId'] ?? '');
            if ($sid === '') continue;
            $relaunchSet[] = [
                'sessionId'     => $sid,
                'workspacePath' => $wp,
                'agentId'       => $aid,
                'hadResume'     => $wp !== '' && $aid !== '',
                'working'       => true,
            ];
        }
        $consequence = "Consolidate $u's home: merge its $layers saved layer(s) ($mb MB) and $dirty MB of unsaved changes into one layer. "
            . ($n > 0
                ? "This CLOSES EVERY RUNNING SESSION of $u first ($n: $list), then relaunches each one with its conversation resumed; a session that was working gets one Continue. "
                : "No session is open on this home right now, so nothing is closed. ")
            . 'Nothing happens until a human approves this in the Manager UI Activity tray.';
        return ['description' => $consequence, 'params' => ['user' => $u, 'relaunchSet' => $relaunchSet]];
    }

    /**
     * Tier 3. Validate, then propose — never executes.
     *
     * @return array<string,mixed>
     */
    public static function proposeConsolidateHome(string $user): array {
        try {
            $validated = self::validateConsolidateHome($user);
            if (isset($validated['error'])) return $validated;
            return self::proposePending('aicli_consolidate_home', $validated['description'], $validated['params']);
        } catch (\Throwable $e) {
            return self::failure('proposeConsolidateHome', $e);
        }
    }

    /**
     * The validated action itself, run ONLY by approvePending() after a human
     * approves — never by proposeConsolidateHome() or any tool call. Re-checks
     * that the home still exists and is not already consolidating, then hands
     * off to StorageHandler::consolidate('home', …) — the SAME public
     * entry point the `consolidate_storage` AJAX action uses — so approval
     * never re-implements the manifest/mark/enqueue/wake sequence.
     *
     * @param array<string,mixed> $params From the pending item's own 'meta.params'.
     * @return array<string,mixed>
     */
    public static function executeApprovedConsolidateHome(array $params): array {
        try {
            $u = (string)($params['user'] ?? '');
            if ($u === '') return ['error' => 'This pending item has no user recorded.'];
            $resolved = self::resolveHomeUser($u);
            if (isset($resolved['error'])) return ['error' => "'$u' no longer has a home; nothing to consolidate."];
            if (!class_exists('\\AICliAgents\\Services\\ConsolidateState')) { require_once __DIR__ . '/ConsolidateState.php'; }
            if (ConsolidateState::isHomeConsolidating($u)) {
                return ['error' => "$u's home is already being consolidated."];
            }
            if (!class_exists('\\AICliAgents\\Handlers\\StorageHandler')) { require_once __DIR__ . '/../handlers/StorageHandler.php'; }
            $relaunchSet = isset($params['relaunchSet']) && is_array($params['relaunchSet']) ? $params['relaunchSet'] : [];
            $result = \AICliAgents\Handlers\StorageHandler::consolidate('home', $u, $relaunchSet);
            if (($result['status'] ?? '') === 'error') {
                return ['error' => (string)($result['message'] ?? 'The consolidate could not be queued.')];
            }
            return array_merge(['user' => $u], $result);
        } catch (\Throwable $e) {
            return self::failure('executeApprovedConsolidateHome', $e);
        }
    }

    // ------------------------------------------------------------------
    // BOOT DISK SPACE: archive or remove old data (BOOT_DISK_SPACE.md R8, #724)
    //
    // aicli_get_boot_space (read), aicli_archive_boot_data and aicli_remove_boot_data
    // (Tier 3, propose only). The read answers from the last background measurement.
    // The two proposals write a pending Activity tray item; only a person's Approve
    // queues the same detached job that the Boot disk space card queues.
    // ------------------------------------------------------------------

    /**
     * The archive and remove lines of the Boot disk space card, from the last measurement. Reads
     * the measurement file only: it measures nothing.
     * @return array<string,mixed>
     */
    public static function bootSpace(): array {
        $data = BootSpaceService::read();
        $lines = [];
        foreach (($data['parts'] ?? []) as $p) {
            if (strpos((string)($p['key'] ?? ''), 'archive:') !== 0) continue;
            $lines[] = ['kind' => (string)$p['kind'], 'user' => (string)$p['user'], 'label' => (string)$p['label'],
                        'bytes' => (int)$p['bytes'], 'units' => (int)($p['units'] ?? 0), 'files' => (int)($p['files'] ?? 0),
                        'note' => (string)($p['note'] ?? ''), 'info' => (string)($p['info'] ?? '')];
        }
        // #724: the superseded layer images are one more line (kind superseded_layers, user "all").
        $layer = BootArchiveService::lineFor($data, BootArchiveService::KIND_LAYERS, BootArchiveService::LAYER_USER);
        if ($layer !== null && (int)$layer['bytes'] > 0) {
            $d = BootArchiveService::describe(BootArchiveService::KIND_LAYERS);
            $lines[] = ['kind' => BootArchiveService::KIND_LAYERS, 'user' => BootArchiveService::LAYER_USER, 'label' => 'Left over: ' . $d['label'],
                        'bytes' => (int)$layer['bytes'], 'units' => (int)($layer['units'] ?? 0), 'files' => (int)($layer['files'] ?? 0),
                        'note' => (int)($layer['units'] ?? 0) . ' home or agent(s)', 'info' => $d['info']];
        }
        $disk = is_array($data['disk'] ?? null) ? $data['disk'] : null;
        return ['measured_at' => (int)($data['measured_at'] ?? 0), 'has_data' => $data !== null,
                'disk' => $disk === null ? null : ['size' => (int)$disk['size'], 'used' => (int)$disk['used'], 'free' => (int)$disk['free']],
                'archive_folder_rule' => 'Pick a folder that already exists inside a pool (for example /mnt/<pool>/<share>). The plugin makes only "' . BootArchiveService::ARCHIVE_FOLDER . '/<host>/<date>" inside it. It never uses the boot disk, RAM or /mnt/user, and never makes a new top-level folder on a pool.',
                'lines' => $lines];
    }

    /**
     * Validate an archive or remove request WITHOUT writing anything.
     * @return array{error:string}|array{description:string,params:array<string,mixed>}
     */
    public static function validateBootArchive(string $mode, string $kind, string $user, string $folder = ''): array {
        $kind = trim($kind); $user = trim($user); $folder = trim($folder);
        if (!BootArchiveService::isKind($kind)) {
            return ['error' => "'$kind' is not a kind of data. Use one of: " . implode(', ', BootArchiveService::ALL_KINDS) . '.'];
        }
        if (!BootArchiveService::isUser($user)) return ['error' => 'A valid home name is required in `user`.'];
        if ($kind === BootArchiveService::KIND_LAYERS && $user !== BootArchiveService::LAYER_USER) {
            return ['error' => 'For the kind ' . BootArchiveService::KIND_LAYERS . ', `user` must be "' . BootArchiveService::LAYER_USER . '".'];
        }
        $line = BootArchiveService::lineFor(BootSpaceService::read(), $kind, $user);
        if ($line === null || (int)$line['bytes'] < 1) {
            $have = [];
            foreach (self::bootSpace()['lines'] as $l) $have[] = $l['kind'] . '/' . $l['user'];
            return ['error' => "The last measurement lists no $kind data for home '$user'. Lines now: " . ($have ? implode(', ', $have) : 'none') . '. Ask a person to press Measure now on the Boot disk space card if the measurement is old.'];
        }
        $d = BootArchiveService::describe($kind);
        $size = BootSpaceService::human((int)$line['bytes']);
        if ($mode === 'archive') {
            $chk = BootArchiveService::checkTarget($folder);
            if ($chk['error'] !== null) return ['error' => (string)$chk['error']];
            $text = "Archive the " . $d['label'] .  ($kind === BootArchiveService::KIND_LAYERS ? "" : " of home $user") . " ($size, " . (int)($line['units'] ?? 0) . " item(s)) to "
                . BootArchiveService::archiveBase($chk['folder']) . '. Each file is copied and checked with SHA-256, listed in a manifest file, and only then removed from the boot disk. Items that a process uses stay.';
        } else {
            $folder = '';
            $text = "Remove the " . $d['label'] .  ($kind === BootArchiveService::KIND_LAYERS ? "" : " of home $user") . " ($size, " . (int)($line['units'] ?? 0) . " item(s)) from the boot disk for good. Nothing is copied first. Items that a process uses stay.";
        }
        return ['description' => $text, 'params' => ['mode' => $mode, 'kind' => $kind, 'user' => $user, 'folder' => $folder]];
    }

    /**
     * Tier 3. Validate, then propose. Never executes.
     * @return array<string,mixed>
     */
    public static function proposeBootArchive(string $mode, string $kind, string $user, string $folder = ''): array {
        try {
            if (!in_array($mode, ['archive', 'remove'], true)) return ['error' => 'The mode must be archive or remove.'];
            $validated = self::validateBootArchive($mode, $kind, $user, $folder);
            if (isset($validated['error'])) return $validated;
            return self::proposePending($mode === 'archive' ? 'aicli_archive_boot_data' : 'aicli_remove_boot_data', $validated['description'], $validated['params']);
        } catch (\Throwable $e) {
            return self::failure('proposeBootArchive', $e);
        }
    }

    /**
     * Run ONLY by approvePending(). Checks again, then queues the same detached job as the card.
     * @param array<string,mixed> $params From the pending item's own 'meta.params'.
     * @return array<string,mixed>
     */
    public static function executeApprovedBootArchive(array $params): array {
        try {
            if (!class_exists('\\AICliAgents\\Handlers\\BootArchiveHandler')) { require_once __DIR__ . '/../handlers/BootArchiveHandler.php'; }
            require_once __DIR__ . '/StorageBackendMigrationService.php';
            if (StorageBackendMigrationService::isMigrationInProgress()) {
                return ['error' => 'Wait for the storage migration to finish before starting another storage action.'];
            }
            $r = \AICliAgents\Handlers\BootArchiveHandler::queue(
                (string)($params['kind'] ?? ''), (string)($params['user'] ?? ''),
                (string)($params['mode'] ?? ''), (string)($params['folder'] ?? ''));
            if (($r['status'] ?? '') !== 'queued') return ['error' => (string)($r['message'] ?? 'The job could not be queued.')];
            return $r;
        } catch (\Throwable $e) {
            return self::failure('executeApprovedBootArchive', $e);
        }
    }

    /**
     * HOME_RESTORE.md Tier row. Validate a home-restore request and describe
     * its consequence in plain language, WITHOUT writing anything, closing
     * any session, or touching a file. Mirrors validateBackupHome() above:
     * refuses when `user` has no home, when `snapshot` is missing, or when
     * `mode` is neither 'replace' nor 'merge'. The real snapshot-exists /
     * same-user / space / mount pre-flight (R3) runs inside
     * StorageHandler::restoreHome() itself once approved — this is only the
     * fast, pre-write shape check.
     *
     * @return array{error:string}|array{description:string,params:array<string,mixed>}
     */
    public static function validateRestoreHome(string $user, array $opts = []): array {
        $user = trim($user);
        if ($user === '') return ['error' => 'A user is required.'];

        $homes = [];
        try {
            $status = StorageMetricsService::getStatus();
            $homes = is_array($status['homes'] ?? null) ? $status['homes'] : [];
        } catch (\Throwable $e) {
            return self::failure('validateRestoreHome', $e);
        }
        if (!array_key_exists($user, $homes)) {
            return ['error' => "'$user' has no home to restore."];
        }

        $snapshot = trim((string)($opts['snapshot'] ?? ''));
        if ($snapshot === '') {
            return ['error' => 'A snapshot is required — a path from aicli_list_backups, or "latest".'];
        }

        $mode = (string)($opts['mode'] ?? 'replace');
        if (!in_array($mode, ['replace', 'merge'], true)) {
            return ['error' => "'$mode' is not a valid restore mode. Use 'replace' or 'merge'."];
        }

        $safety = array_key_exists('safety_snapshot', $opts) ? (bool)$opts['safety_snapshot'] : true;

        $modeText = $mode === 'replace'
            ? 'replace (the home ends up identical to the snapshot; anything the snapshot does not have is removed)'
            : 'merge (the snapshot\'s files are copied over the home; nothing already there is removed)';
        $consequence = "Restore $user's home from the snapshot '$snapshot', mode $modeText. "
            . "$user's running sessions are closed first; every session relaunches afterward, and any session that was working gets a Continue nudge. "
            . ($safety
                ? "A safety snapshot of the current home is taken first, labelled 'pre-restore', so this restore is itself one more restore away from undone. "
                : "No safety snapshot is taken first, at the caller's request — this restore cannot be undone by restoring a snapshot of its own \"before\" state. ")
            . 'This does not run on its own — only a human\'s approval in the Manager runs a restore.';

        return ['description' => $consequence, 'params' => ['user' => $user, 'snapshot' => $snapshot, 'mode' => $mode, 'safety_snapshot' => $safety]];
    }

    /**
     * Tier 3. Validate, then propose — never executes. See the class doc
     * above this section for the shape every Tier 3 tool follows.
     *
     * @return array<string,mixed>
     */
    public static function proposeRestoreHome(string $user, array $opts = []): array {
        try {
            $validated = self::validateRestoreHome($user, $opts);
            if (isset($validated['error'])) return $validated;
            return self::proposePending('aicli_restore_home', $validated['description'], $validated['params']);
        } catch (\Throwable $e) {
            return self::failure('proposeRestoreHome', $e);
        }
    }

    /**
     * The validated action itself, run ONLY by approvePending() after a human
     * approves — never by proposeRestoreHome() or any tool call. Re-checks
     * that `user` still has a home (it may have been deleted between
     * proposal and approval, the same Edge Case executeApprovedBackupHome
     * re-checks), then hands off to StorageHandler::restoreHome() — the SAME
     * public entry point the `restore_home` AJAX action and the CLI's
     * `restore-home --yes` use, so approval never re-implements the
     * close/safety-snapshot/copy/verify/relaunch sequence.
     *
     * @param array<string,mixed> $params From the pending item's own 'meta.params' (see propose()).
     * @return array<string,mixed>
     */
    public static function executeApprovedRestoreHome(array $params): array {
        try {
            $user = (string)($params['user'] ?? '');
            if ($user === '') return ['error' => 'This pending item has no user recorded.'];

            $homes = [];
            try {
                $status = StorageMetricsService::getStatus();
                $homes = is_array($status['homes'] ?? null) ? $status['homes'] : [];
            } catch (\Throwable $e) {
                return self::failure('executeApprovedRestoreHome', $e);
            }
            if (!array_key_exists($user, $homes)) {
                return ['error' => "'$user' no longer has a home; nothing to restore."];
            }

            $opts = [];
            if (isset($params['snapshot']) && (string)$params['snapshot'] !== '') $opts['snapshot'] = (string)$params['snapshot'];
            if (isset($params['mode']) && (string)$params['mode'] !== '') $opts['mode'] = (string)$params['mode'];
            if (array_key_exists('safety_snapshot', $params)) $opts['safety_snapshot'] = (bool)$params['safety_snapshot'];

            if (!class_exists('\AICliAgents\Handlers\StorageHandler')) { require_once __DIR__ . '/../handlers/StorageHandler.php'; }
            $result = \AICliAgents\Handlers\StorageHandler::restoreHome($user, $opts);
            if (($result['status'] ?? '') === 'error') {
                return ['error' => (string)($result['message'] ?? 'The restore could not be started.')];
            }
            return array_merge(['user' => $user], $result);
        } catch (\Throwable $e) {
            return self::failure('executeApprovedRestoreHome', $e);
        }
    }

    /**
     * The short question a person reads as the title of a pending item
     * (ACTIVITY_TRAY_PLAIN_NOTICES.md R6): `Delete workspace "home-homelab"?`. It names the
     * object by its display name. The full statement stays in meta.statement.
     *
     * @param array<string,mixed> $params
     */
    public static function pendingQuestion(string $tool, string $description, array $params): string {
        $user = trim((string)($params['user'] ?? ''));
        switch ($tool) {
            case 'aicli_delete_workspace':
                $rec = self::findSession((string)($params['id'] ?? ''));
                $name = $rec !== null ? trim((string)($rec['name'] ?? '')) : '';
                if ($name === '' && $rec !== null) $name = basename((string)($rec['path'] ?? ''));
                return $name !== '' ? 'Delete workspace "' . $name . '"?' : 'Delete a workspace?';
            case 'aicli_upgrade_agent':
                $agentId = (string)($params['agentId'] ?? '');
                $agent = $agentId !== '' ? (AgentRegistry::getRegistry()[$agentId]['name'] ?? $agentId) : 'an agent';
                $version = trim((string)($params['version'] ?? ''));
                return 'Upgrade ' . $agent . ($version !== '' ? ' to ' . $version : '') . '?';
            case 'aicli_backup_home':
                return $user !== '' ? "Back up $user's home?" : 'Back up a home?';
            case 'aicli_restore_home':
                $snap = trim((string)($params['snapshot'] ?? ''));
                return ($user !== '' ? "Restore $user's home" : 'Restore a home') . ($snap !== '' ? " from $snap" : '') . '?';
            case 'aicli_consolidate_home':
                return $user !== '' ? "Merge the layers of $user's home?" : 'Merge the layers of a home?';
            case 'aicli_archive_boot_data':
            case 'aicli_remove_boot_data':
                $kindWord = BootArchiveService::isKind((string)($params['kind'] ?? '')) ? BootArchiveService::describe((string)$params['kind'])['label'] : 'old data';
                return ($tool === 'aicli_archive_boot_data' ? 'Archive ' : 'Remove ') . $kindWord . ($user !== '' && $user !== BootArchiveService::LAYER_USER ? " of home $user" : '') . '?';
            case 'aicli_set_workspace_args':
            case 'aicli_set_workspace_env':
                $rec = self::findSession((string)($params['id'] ?? ''));
                $name = $rec !== null ? trim((string)($rec['name'] ?? '')) : '';
                $what = $tool === 'aicli_set_workspace_args' ? 'the start options' : 'the variable ' . (string)($params['key'] ?? '');
                return 'Change ' . $what . ($name !== '' ? ' of workspace "' . $name . '"' : ' of a workspace') . '?';
            case 'aicli_set_agent_args':
                $agentId = (string)($params['agentId'] ?? '');
                $agent = $agentId !== '' ? (AgentRegistry::getRegistry()[$agentId]['name'] ?? $agentId) : 'an agent';
                return 'Change the start options of every ' . $agent . ' workspace?';
            case 'aicli_propose_workspace_move':
                $wsName = trim((string)($params['workspaceName'] ?? ''));
                $boxName = trim((string)($params['targetName'] ?? ''));
                return 'Move ' . ($wsName !== '' ? 'workspace "' . $wsName . '"' : 'a workspace') . ' to ' . ($boxName !== '' ? $boxName : 'another server') . '?';
            case 'aicli_purge_artefact':
                $title = trim((string)($params['title'] ?? ''));
                return $title !== '' ? 'Remove the Notebook file "' . $title . '" for good?' : 'Remove a Notebook file for good?';
        }
        // A tool with no question: the first sentence of the statement, never the whole paragraph.
        $first = (string)preg_split('/(?<=[.?!])\s/', trim($description), 2)[0];
        return mb_strlen($first) > 80 ? mb_substr($first, 0, 79) . '…' : $first;
    }
    /**
     * SECRET_REQUEST.md (#1284), Tier 3. An agent asks the person for a secret. The call takes no value: it writes a request
     * and a tray entry, and only a person answers. `cancel` (an id) cancels the caller's own open request.
     *
     * @param array<string,mixed> $args
     * @return array<string,mixed> the answer, or ['error' => sentence]
     */
    public static function requestSecret(array $args): array {
        try {
            $callerId = CallerIdentity::sessionId();
            $cancel = trim((string)($args['cancel'] ?? ''));
            if ($cancel !== '') return SecretRequestService::cancel($cancel, $callerId);
            return SecretRequestService::request($args, $callerId);
        } catch (\Throwable $e) {
            return self::failure('requestSecret', $e);
        }
    }

    /**
     * WORKSPACE_MOVE_BETWEEN_SERVERS.md (#982) slice 5, Tier 3. Validate a move proposal and write the pending tray item.
     * It never starts a move. A person opens the item, the move dialog opens with the workspace and the server filled in,
     * and only the Move button there starts a move. `$targetBox` is a linked box: its peer id, its box id or its name.
     *
     * @return array<string,mixed>
     */
    public static function proposeWorkspaceMove(string $workspaceId, string $targetBox): array {
        try {
            $v = self::validateWorkspaceMove($workspaceId, $targetBox);
            if (isset($v['error'])) return $v;
            return self::proposePending('aicli_propose_workspace_move', $v['description'], $v['params']);
        } catch (\Throwable $e) {
            return self::failure('proposeWorkspaceMove', $e);
        }
    }

    /**
     * The checks of a move proposal. Writes nothing.
     * @return array{error:string}|array{description:string,params:array<string,mixed>}
     */
    public static function validateWorkspaceMove(string $workspaceId, string $targetBox): array {
        if (!FeatureSwitches::enabled('move')) return ['error' => FeatureSwitches::refusal('move')];
        $workspaceId = trim($workspaceId);
        $targetBox = trim($targetBox);
        if ($workspaceId === '') return ['error' => 'A workspace id is required.'];
        if ($targetBox === '') return ['error' => 'A target box is required: the name of a linked box.'];
        $rec = self::findSession($workspaceId);
        if ($rec === null) return ['error' => "There is no workspace with id '$workspaceId'."];
        if (is_array($rec['spawn'] ?? null) && trim((string)($rec['spawn']['parent'] ?? '')) !== '') {
            return ['error' => 'This workspace is a sub-agent. It moves together with its parent workspace. Propose the move of the parent.'];
        }
        if (!WorkspaceOverrides::moveAllowed($rec)) {
            return ['error' => 'A person turned off moving for this workspace (workspace menu, Rights and protections, Agent rights and limits, Allow moving this workspace).'];
        }
        $peer = null;
        foreach (RelayPeerStore::peers() as $p) {
            if (!is_array($p) || (string)($p['state'] ?? '') !== 'linked') continue;
            if ($targetBox === (string)$p['id'] || $targetBox === (string)$p['box_id']
                || strcasecmp($targetBox, RelayPeerStore::displayName($p)) === 0 || strcasecmp($targetBox, (string)$p['name']) === 0) { $peer = $p; break; }
        }
        if ($peer === null) return ['error' => "'$targetBox' is not a linked box. A person links a box in Settings, Agent Relay, Linked boxes."];
        $wsName = trim((string)($rec['name'] ?? '')) !== '' ? trim((string)$rec['name']) : $workspaceId;
        $boxName = RelayPeerStore::displayName($peer);
        $description = 'Open the move dialog for workspace "' . $wsName . '" with the server "' . $boxName . '" filled in. '
            . 'The workspace and its sub-agents would move to that server. Nothing moves when you approve this item: '
            . 'the dialog shows what moves and the chat history of each agent, and only the Move button there starts the move.';
        return ['description' => $description, 'params' => ['workspaceId' => $workspaceId, 'workspaceName' => $wsName, 'targetBox' => (string)$peer['id'], 'targetName' => $boxName]];
    }

    /**
     * Run ONLY by approvePending() after a person pressed the button in the tray. It starts nothing: the tray opens the move
     * dialog, and the person decides there. It re-checks that the proposal still holds, so a stale item says why.
     *
     * @param array<string,mixed> $params From the pending item's own 'meta.params'.
     * @return array<string,mixed>
     */
    public static function executeApprovedMoveProposal(array $params): array {
        $v = self::validateWorkspaceMove((string)($params['workspaceId'] ?? ''), (string)($params['targetBox'] ?? ''));
        if (isset($v['error'])) return ['error' => $v['error']];
        return ['opened' => true, 'workspaceId' => (string)$params['workspaceId'], 'targetBox' => (string)$params['targetBox'], 'finishText' => 'The move dialog was opened. Nothing moved'];
    }


    /**
     * Shared by every proposeX() above: write the pending Activity tray item
     * and return the "waiting for the user" result a Tier 3 tool hands back
     * to its caller. The opId is prefixed 'pending_' (distinct from Tier 2's
     * 'admin_' audit-entry prefix) so the two kinds of tray entry are
     * grep-able apart.
     *
     * @param array<string,mixed> $params
     * @return array<string,mixed>
     */
    private static function proposePending(string $tool, string $description, array $params): array {
        $caller = self::callerIdentity();
        // APPROVAL_LIMITS.md (#1321): the limit check, the join and the row write happen under one cross-process lock.
        return ApprovalLimitService::guarded((string)$caller['workspaceId'], $tool, $params, $description,
            static function () use ($tool, $description, $params, $caller): array {
                $opId = 'pending_' . preg_replace('/[^a-z0-9_]/', '_', $tool) . '_' . bin2hex(random_bytes(4));
                // ACTIVITY_TRAY_PLAIN_NOTICES.md R6: the title is a short question; the full
                // statement of what approval does stays in meta.statement for the block below it.
                $entry = ActivityService::propose($opId, $tool, $description, $params, $caller,
                    ['label' => self::pendingQuestion($tool, $description, $params)]);
                if ($entry === null) {
                    return ['error' => 'Could not create the pending approval item.'];
                }
                return [
                    'opId'        => $opId,
                    'description' => $description,
                    'message'     => 'Nothing has happened yet. Waiting for a human to Approve or Reject this in the Manager UI, Activity tray.',
                ];
            });
    }

    /** WORK_WHEN_STOPPED.md (#1600): a person approved the restart. The worker closes the workspaces, so this answer comes at once. */
    /** A person pressed Restart now in the tray (WORK_WHEN_STOPPED.md Q10). No agent tool and no command calls this. @return array<string,mixed> */
    public static function restartForTasksNow(string $agentId): array {
        return self::executeApprovedRestartForTasks(['agentId' => $agentId]);
    }

    private static function executeApprovedRestartForTasks(array $params): array {
        $agentId = (string)($params['agentId'] ?? '');
        require_once __DIR__ . '/../handlers/AgentHandler.php';
        // The same rule as an agent update (#1286): background work of an agent is not cut off.
        $busy = \AICliAgents\Handlers\AgentHandler::busyBeforeUpgradeClose(TerminalService::listActiveSessionsForAgent($agentId), $agentId);
        if ($busy !== []) return ['error' => 'A workspace has a background command that still runs. Nothing was closed. The plugin asks again in a week.'];
        $r = WhenStoppedQueue::startRestart($agentId);
        return $r['status'] === 'ok' ? ['finishText' => 'the workspaces restart now'] : ['error' => $r['message']];
    }

    /**
     * A human clicked Approve in the Manager UI (ActivityHandler's
     * approve_activity action — never called from an MCP tool or the CLI: see
     * this section's class doc for why there is deliberately no agent-facing
     * path to this method). Executes using ONLY the params recorded at
     * proposal time (ActivityService::approve()'s own doc comment) and marks
     * the tray entry done/failed accordingly. Works even if the proposing
     * workspace/agent no longer exists — nothing here reads the proposer's
     * identity, only the on-disk pending entry (spec Edge Case).
     *
     * @return array<string,mixed>
     */
    public static function approvePending(string $opId, string $mode = ''): array {
        // AGENT_COMMAND_INJECTION.md: a mode (once | always) belongs to a command request only. It is checked BEFORE the
        // item is claimed, so a wrong mode leaves the request pending. An old request is ended "Expired", not typed.
        $peek = ActivityService::get($opId);
        if ($peek !== null && (string)($peek['status'] ?? '') === ActivityService::STATUS_PENDING_APPROVAL) {
            $peekTool = (string)($peek['meta']['tool'] ?? '');
            if ($peekTool === SecretRequestService::TOOL) {
                // #1336: a tray page from before the secret request feature shows this card as a plain approval. Approve
                // does nothing here: only "Fill in…" saves a value. The request stays open for the person.
                return ['error' => 'This is a secret request. Reload the page, then use Fill in… on its card to enter the value. Nothing was changed.'];
            }
            if ($peekTool !== CommandApprovalService::TOOL && $mode !== '') {
                return ['error' => 'A mode applies only to a command request.'];
            }
            if ($peekTool === CommandApprovalService::TOOL) {
                if ($mode === '') $mode = 'once';
                if (!in_array($mode, CommandApprovalService::MODES, true)) {
                    return ['error' => "'$mode' is not a way to allow a command. Use once or always."];
                }
                if (CommandApprovalService::isExpired($peek)) {
                    CommandApprovalService::expire($peek);
                    return ['error' => 'This request is older than 30 minutes, so it expired. Nothing was typed.'];
                }
            } elseif (ApprovalLimitService::isExpired($peek)) {
                // APPROVAL_LIMITS.md R3: an old proposal ends "Expired" and nothing runs, even when the sweep has not seen it yet.
                ApprovalLimitService::expire($peek);
                return ['error' => 'This request expired because nobody answered it in time. Nothing was done. Ask the agent to send it again if you still want it.'];
            }
        }
        $entry = ActivityService::approve($opId);
        if ($entry === null) {
            return ['error' => "No pending approval item with id '$opId' was found (it may already have been approved, rejected, or dismissed)."];
        }
        $meta   = is_array($entry['meta'] ?? null) ? $entry['meta'] : [];
        $tool   = (string)($meta['tool'] ?? '');
        $params = is_array($meta['params'] ?? null) ? $meta['params'] : [];
        if ($tool === CommandApprovalService::TOOL) {
            // QUOTA_INJECTION_HOLD.md: a person approved this command in the tray, so it is a person's input.
            $result = TmuxService::asOrigin('person', static fn(): array => CommandApprovalService::executeApproved($params, $mode !== '' ? $mode : 'once'));
            if (isset($result['error'])) {
                ActivityService::fail($opId, (string)$result['error'], null, ['step' => '']);
                return ['error' => (string)$result['error']];
            }
            ActivityService::finish($opId, 'Approved and done · ' . (string)($result['finishText'] ?? 'typed'));
            return ['opId' => $opId, 'tool' => $tool, 'result' => $result];
        }
        $method = self::TIER3_EXECUTORS[$tool] ?? null;
        if ($method === null) {
            // The tool name goes to the log; the tray gets one plain sentence (R1, R5).
            LogService::log("Approval $opId: no executor is registered for tool '$tool'.", LogService::LOG_ERROR, 'AdminService');
            ActivityService::fail($opId, 'The plugin has no action for this approval. Details are in the Debug Console.', null, ['step' => '']);
            return ['error' => "No executor is registered for tool '$tool'."];
        }

        $result = self::{$method}($params);
        if (isset($result['error'])) {
            // An empty step: the row must not keep the grey "Approved — running" under the red error.
            ActivityService::fail($opId, (string)$result['error'], null, ['step' => '']);
            return ['error' => (string)$result['error']];
        }
        $finishText = is_string($result['finishText'] ?? null) && $result['finishText'] !== '' ? ' · ' . $result['finishText'] : '';
        ActivityService::finish($opId, 'Approved and done' . $finishText);
        return ['opId' => $opId, 'tool' => $tool, 'result' => $result];
    }

    /**
     * A human clicked Reject. Discards the pending item WITHOUT executing it
     * — see ActivityService::reject() for why this is a distinct action from
     * the generic Dismiss button.
     *
     * @return array<string,mixed>
     */
    public static function rejectPending(string $opId, string $reason = '', string $mode = ''): array {
        // AGENT_COMMAND_INJECTION.md: Block is a reject of a command request. Nothing was typed.
        $peek = ActivityService::get($opId);
        $isCommand = $peek !== null && (string)($peek['status'] ?? '') === ActivityService::STATUS_PENDING_APPROVAL
            && (string)($peek['meta']['tool'] ?? '') === CommandApprovalService::TOOL;
        if ($mode !== '' && (!$isCommand || $mode !== 'block')) {
            return ['error' => 'A mode applies only to a command request, and the only mode of a reject is block.'];
        }
        if ($isCommand && $reason === '') $reason = 'Blocked';
        // #1336: Reject on a secret request (an old tray page) is a Decline, so the request closes and the agent hears it.
        if ($peek !== null && (string)($peek['status'] ?? '') === ActivityService::STATUS_PENDING_APPROVAL
            && (string)($peek['meta']['tool'] ?? '') === SecretRequestService::TOOL) {
            $declined = SecretRequestService::decline((string)($peek['meta']['requestId'] ?? ''));
            if (($declined['status'] ?? '') !== 'ok') return ['error' => (string)($declined['message'] ?? 'The request could not be declined.')];
            return ['opId' => $opId, 'rejected' => true];
        }
        $ok = ActivityService::reject($opId, $reason !== '' ? $reason : 'Rejected');
        if (!$ok) {
            return ['error' => "No pending approval item with id '$opId' was found (it may already have been approved, rejected, or dismissed)."];
        }
        // ACTIVITY_TRAY_PLAIN_NOTICES.md R6: a rejection is a grey "Rejected" record, not a red failure.
        // ActivityService::reject() keeps its signature and writes status failed + the reason as the
        // error, so the row is turned into a finished record here.
        $fields = ['status' => 'done', 'error' => null, 'step' => $isCommand ? 'Blocked' : 'Rejected', 'meta' => ['kind' => 'record']];
        if ($reason !== '') $fields['meta']['rejectReason'] = $reason;
        ActivityService::update($opId, $fields);
        if ($isCommand) CommandApprovalService::recordBlocked(is_array($peek['meta']['params'] ?? null) ? $peek['meta']['params'] : []);
        return ['opId' => $opId, 'rejected' => true];
    }

    // ------------------------------------------------------------------
    // NOTEBOOK / ARTEFACTS (docs/specs/ARTEFACTS.md, ARTEFACTS_CONTRACT.md)
    //
    // Thin wrappers over NotebookService for the aicli_*_artefact tools. Same
    // single-wrapper rule as every method above: an ['error'=>...] array on
    // refusal, the bare payload on success; AdminMcpTools wraps once.
    //
    // Scope rules (this version): a tool reaches the caller's OWN workspace
    // notebook, or the `global` notebook. Another workspace's notebook is
    // refused. Settings notebook_* are NOT on SETTINGS_ALLOWLIST, so an agent
    // cannot change them. There is no method here that reads a secret back.
    // ------------------------------------------------------------------

    /**
     * Resolve the notebook context and the author for one tool call.
     * @return array{ctx:array<string,mixed>,author:array<string,mixed>}|array{error:string}
     */
    private static function notebookGate(string $scope = 'notebook', string $workspaceId = ''): array {
        $config = ConfigService::getConfig();
        if ((string)($config['notebook_enabled'] ?? '1') !== '1') {
            return ['error' => 'The Notebook is turned off. A person turns it on in Settings > Notebook.'];
        }
        if (!class_exists('\AICliAgents\Services\NotebookService')) {
            $file = __DIR__ . '/NotebookService.php';
            if (is_file($file)) require_once $file;
        }
        if (!class_exists('\AICliAgents\Services\NotebookService')) {
            return ['error' => 'The Notebook service is not installed on this server yet.'];
        }
        $scope = $scope === '' ? 'notebook' : $scope;
        if (!in_array($scope, ['notebook', 'global'], true)) {
            return ['error' => "Unknown scope '$scope'. Use 'notebook' (this workspace's notebook, the default) or 'global'."];
        }
        $caller = self::callerIdentity();
        $sid = $caller['workspaceId'];
        if ($sid === '') {
            return ['error' => 'The artefact tools need a workspace session (AICLI_SESSION_ID is not set for this process). Run them from inside a workspace.'];
        }
        $workspaceId = trim($workspaceId);
        if ($workspaceId !== '' && $workspaceId !== $sid && $workspaceId !== 'global') {
            return ['error' => "You can use only your own workspace's notebook, or scope 'global'. Another workspace's notebook is not open to tools in this version."];
        }
        $record = self::findSession($sid);
        $author = [
            'kind'        => 'agent',
            'agentId'     => $caller['agentId'],
            'name'        => VoiceMailService::spokenNameFor($record),
            'workspace'   => (string)($record['name'] ?? ''),
            'workspaceId' => $sid,
        ];
        $ctx = NotebookService::contextFor($scope === 'global' ? 'global' : $sid);
        if (isset($ctx['error'])) return ['error' => (string)$ctx['error']];
        return ['ctx' => $ctx, 'author' => $author];
    }

    /**
     * Run one NotebookService call behind the gate. $fn gets (ctx, author) and
     * returns the service result; an exception becomes a scrubbed failure().
     *
     * @param callable(array<string,mixed>,array<string,mixed>):array<string,mixed> $fn
     * @return array<string,mixed>
     */
    private static function notebookCall(string $method, string $scope, callable $fn): array {
        try {
            $gate = self::notebookGate($scope);
            if (isset($gate['error'])) return $gate;
            $res = $fn($gate['ctx'], $gate['author']);
            return is_array($res) ? $res : ['error' => 'The Notebook service returned no result.'];
        } catch (\Throwable $e) {
            return self::failure($method, $e);
        }
    }

    /** @param array<string,mixed> $filters scope, area, type, tag, q, madeBy, changedSince @return array<string,mixed> */
    public static function listArtefacts(array $filters = []): array {
        $scope = (string)($filters['scope'] ?? 'notebook');
        unset($filters['scope']);
        $keep = [];
        foreach (['area', 'type', 'tag', 'q', 'madeBy', 'changedSince'] as $k) {
            if (isset($filters[$k]) && (string)$filters[$k] !== '') $keep[$k] = (string)$filters[$k];
        }
        return self::notebookCall('listArtefacts', $scope, fn($ctx) => NotebookService::listArtefacts($ctx, $keep));
    }

    /** One artefact: content, meta, committed flag and the unresolved comments. Never a secret value. @return array<string,mixed> */
    public static function getArtefact(string $id, string $scope = 'notebook'): array {
        return self::notebookCall('getArtefact', $scope, function ($ctx) use ($id) {
            $got = NotebookService::get($ctx, $id);
            if (isset($got['error'])) return $got;
            $out = $got;
            $c = NotebookService::comments($ctx, $id);
            $unresolved = [];
            if (!isset($c['error'])) {
                foreach ((array)($c['comments'] ?? []) as $cm) {
                    if (is_array($cm) && empty($cm['resolved'])) $unresolved[] = $cm;
                }
            }
            $out['unresolvedComments'] = $unresolved;
            return $out;
        });
    }

    /** @return array<string,mixed> */
    public static function searchArtefacts(string $q, string $scope = 'notebook'): array {
        $q = trim($q);
        if ($q === '') return ['error' => 'Give a search text (q).'];
        return self::notebookCall('searchArtefacts', $scope, fn($ctx) => NotebookService::search($ctx, $q));
    }

    /** @return array<string,mixed> */
    public static function listArtefactTemplates(): array {
        return self::notebookCall('listArtefactTemplates', 'notebook', fn($ctx) => NotebookService::templates());
    }

    /** @param array<string,mixed> $p title,type,content,area,tags,template,needsYou,open,confirmSecret,scope @return array<string,mixed> */
    public static function createArtefact(array $p): array {
        $scope = (string)($p['scope'] ?? 'notebook');
        unset($p['scope']);
        return self::notebookCall('createArtefact', $scope, function ($ctx, $author) use ($p) {
            $res = NotebookService::create($ctx, $p, $author);
            if (!isset($res['error']) && isset($res['artefact']['id']) && !isset($res['link'])) {
                $res['link'] = 'artefact:' . $res['artefact']['id'];
            }
            return $res;
        });
    }

    /**
     * Whole-file replace ($content, needs $expectedVersion) or a patch ($ops).
     *
     * @param array<int,array<string,mixed>>|null $ops
     * @return array<string,mixed>
     */
    public static function updateArtefact(string $id, ?string $content, ?string $expectedVersion, ?array $ops, ?string $title, ?array $tags, bool $confirmSecret = false, string $scope = 'notebook'): array {
        if ($ops === []) $ops = null;
        $hasMeta = $title !== null || $tags !== null;
        if ($content !== null && ($ops !== null || $hasMeta)) {
            return ['error' => 'Send either `content` (the whole file) or `ops`/`title`/`tags`, not both in one call.'];
        }
        if ($content !== null && ($expectedVersion === null || $expectedVersion === '')) {
            return ['error' => 'Replacing the whole content needs expectedVersion: the `version` you read with aicli_get_artefact. Read it again, then retry.'];
        }
        if ($content === null && $ops === null && !$hasMeta) {
            return ['error' => 'Nothing to change. Send `content` with expectedVersion, or `ops`, or `title`/`tags`.'];
        }
        return self::notebookCall('updateArtefact', $scope, function ($ctx, $author) use ($id, $content, $expectedVersion, $ops, $title, $tags, $confirmSecret) {
            if ($confirmSecret) $author['confirmSecret'] = true;
            if ($content !== null) {
                return NotebookService::save($ctx, $id, $content, (string)$expectedVersion, $author);
            }
            $all = $ops ?? [];
            if ($title !== null) $all[] = ['op' => 'setTitle', 'title' => $title];
            if ($tags !== null) $all[] = ['op' => 'setTags', 'tags' => array_values($tags)];
            if (count($all) > 50) return ['error' => 'At most 50 ops in one call.'];
            return NotebookService::patch($ctx, $id, $all, ($expectedVersion !== null && $expectedVersion !== '') ? $expectedVersion : null, $author);
        });
    }

    /** @return array<string,mixed> */
    public static function moveArtefact(string $id, string $area, string $scope = 'notebook'): array {
        return self::notebookCall('moveArtefact', $scope, fn($ctx, $a) => NotebookService::move($ctx, $id, $area, $a));
    }

    /** @return array<string,mixed> */
    public static function pinArtefact(string $id, bool $pinned, string $scope = 'notebook'): array {
        return self::notebookCall('pinArtefact', $scope, fn($ctx, $a) => NotebookService::pin($ctx, $id, $pinned, $a));
    }

    /** Archive = move to archive/. Nothing is deleted. @return array<string,mixed> */
    public static function archiveArtefact(string $id, string $scope = 'notebook'): array {
        return self::notebookCall('archiveArtefact', $scope, fn($ctx, $a) => NotebookService::archive($ctx, $id, $a));
    }

    /** @return array<string,mixed> */
    public static function restoreArtefact(string $id, ?string $area = null, string $scope = 'notebook'): array {
        return self::notebookCall('restoreArtefact', $scope, fn($ctx, $a) => NotebookService::restore($ctx, $id, ($area !== null && $area !== '') ? $area : null, $a));
    }

    /** Add a comment, or reply to one with $parent. @return array<string,mixed> */
    public static function commentArtefact(string $id, string $kind, string $ref, string $text, ?string $parent = null, string $scope = 'notebook'): array {
        if (trim($text) === '') return ['error' => 'Give the comment text.'];
        return self::notebookCall('commentArtefact', $scope, fn($ctx, $a) => NotebookService::addComment($ctx, $id, $kind, $ref, $text, ($parent !== null && $parent !== '') ? $parent : null, $a));
    }

    /**
     * Store one secret of a connection card in the vault. The value is passed to
     * NotebookService and nowhere else: it is not logged, not audited, not echoed.
     * A global card refuses: it may not hold a secret.
     *
     * @return array<string,mixed>
     */
    public static function setArtefactSecret(string $id, string $field, string $value, string $scope = 'notebook'): array {
        if ($scope === 'global') {
            return ['error' => 'A global card may not hold a secret. Make the connection card in your own workspace notebook.'];
        }
        if (trim($field) === '' || $value === '') {
            return ['error' => 'Give the field (for example password, token or apiKey) and a non-empty value.'];
        }
        $res = self::notebookCall('setArtefactSecret', 'notebook', fn($ctx, $a) => NotebookService::secretSet($ctx, $id, $field, $value, $a));
        if (isset($res['error'])) return ['error' => str_replace($value, '[hidden]', (string)$res['error'])];
        // Whatever the service returned, the value never leaves here.
        return ['ok' => true, 'id' => $id, 'field' => $field, 'stored' => true];
    }

    /** The wiki view: home page, link tree, recent changes, unlinked pages, link graph, Things you should know. @return array<string,mixed> */
    public static function wikiIndex(string $scope = 'notebook'): array {
        return self::notebookCall('wikiIndex', $scope, fn($ctx) => NotebookService::wikiIndex($ctx));
    }

    /**
     * Add one dated "what I did and why" line to the Agent journal page. Refused with a plain
     * sentence when a person has not switched the journal on in Settings > Notebook.
     * @return array<string,mixed>
     */
    public static function journalArtefact(string $text, string $scope = 'notebook'): array {
        if (trim($text) === '') return ['error' => 'Give the journal text: what you did and why, in one or two sentences.'];
        return self::notebookCall('journalArtefact', $scope, fn($ctx, $a) => NotebookService::journalAppend($ctx, $text, $a));
    }

    /** Copy an artefact into another workspace's notebook inbox. @return array<string,mixed> */
    public static function shareArtefact(string $id, string $targetWorkspaceId, string $scope = 'notebook'): array {
        $targetWorkspaceId = trim($targetWorkspaceId);
        if ($targetWorkspaceId === '') return ['error' => 'Give targetWorkspaceId (a workspace id from aicli_list_workspaces).'];
        $gate = self::notebookGate($scope);
        if (isset($gate['error'])) return $gate; // off or no session: say so before the target id is looked up
        if (self::findSession($targetWorkspaceId) === null) return ['error' => "No workspace with id '$targetWorkspaceId' was found."];
        return self::notebookCall('shareArtefact', $scope, fn($ctx, $a) => NotebookService::share($ctx, $id, $targetWorkspaceId, $a));
    }

    /**
     * Tier 3. Ask a person to approve removing the file. Never removes. The
     * pending item is written by NotebookService::purgeRequest(); a person's
     * Approve click reaches executeApprovedPurgeArtefact() through approvePending().
     *
     * @return array<string,mixed>
     */
    public static function proposePurgeArtefact(string $id, string $scope = 'notebook'): array {
        return self::notebookCall('proposePurgeArtefact', $scope, fn($ctx, $a) => NotebookService::purgeRequest($ctx, $id, $a));
    }

    /**
     * Runs ONLY from approvePending(), after a person approves. The params are
     * exactly what purgeRequest() recorded. NotebookService::purgeExecute() does
     * the removal (see the report: the contract has no executor yet).
     *
     * @param array<string,mixed> $params
     * @return array<string,mixed>
     */
    public static function executeApprovedPurgeArtefact(array $params): array {
        try {
            if (!class_exists('\AICliAgents\Services\NotebookService')) {
                $file = __DIR__ . '/NotebookService.php';
                if (is_file($file)) require_once $file;
            }
            if (!class_exists('\AICliAgents\Services\NotebookService') || !method_exists('\AICliAgents\Services\NotebookService', 'purgeExecute')) {
                return ['error' => 'The Notebook service cannot carry out a purge on this server yet.'];
            }
            return NotebookService::purgeExecute($params);
        } catch (\Throwable $e) {
            return self::failure('executeApprovedPurgeArtefact', $e);
        }
    }

    /**
     * Uniform failure shape for every public method: log the real exception
     * server-side (message + class, never a secret — nothing in this file
     * ever holds one long enough to log it) and hand the caller back a
     * well-formed array instead of letting the throw propagate. An uncaught
     * exception here would kill the MCP stdio transport for every OTHER tool
     * call in the same session, not just this one — the same reasoning
     * RelayMcpTools::call() applies by returning ['status'=>'error', ...]
     * instead of throwing.
     *
     * @param array<string,mixed> $shape Extra keys the caller's contract
     *                                   promises even on failure (e.g. an
     *                                   empty 'agents' => [] so a caller can
     *                                   foreach() the result unconditionally).
     * @return array<string,mixed>
     */
    private static function failure(string $method, \Throwable $e, array $shape = []): array {
        try {
            LogService::log("AdminService::$method failed: " . get_class($e) . ': ' . $e->getMessage(), LogService::LOG_ERROR, 'AdminService');
        } catch (\Throwable $ignored) {
            // LogService itself is unavailable — still return a well-formed
            // array rather than compounding the failure.
        }
        // Scrub before returning: an exception string is a classic disclosure
        // vector (a failed env or vault read can carry the offending value) and this
        // result goes straight to a model. The log line above keeps the raw text —
        // that is our own record, and getLogs() scrubs it on the way out.
        $detail = $e->getMessage();
        if (class_exists('\\AICliAgents\\Services\\RedactionService')) {
            $detail = RedactionService::redact($detail);
        }
        return array_merge($shape, ['error' => "$method unavailable: " . $detail]);
    }
}
