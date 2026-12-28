<?php
/**
 * <module_context>
 *     <name>ValidationService</name>
 *     <description>Centralized input validation and sanitization for all user-supplied data.</description>
 *     <dependencies>None</dependencies>
 *     <constraints>Under 150 lines. Pure validation - no side effects, no I/O.</constraints>
 * </module_context>
 */

namespace AICliAgents\Services;

class ValidationService {

    /**
     * Forgejo #422, docs/specs/NOTEBOOK_LEAN_BOOT.md: the Notebook reads the drawer asks for most. They need
     * no terminal, storage or agent code, so AICliAjax.php answers them after loading only the Notebook files
     * (NotebookLeanBoot.php) and not the whole plugin (about 6 MB of PHP that the server compiles again on
     * every request, because the server has no opcache). Read actions only: a write keeps the full load.
     */
    public const LEAN_NOTEBOOK_ACTIONS = ['notebook_info', 'notebook_list', 'notebook_get', 'notebook_search', 'notebook_templates'];

    public static function isLeanNotebookRead($action): bool {
        return is_string($action) && in_array($action, self::LEAN_NOTEBOOK_ACTIONS, true);
    }

    /** Raw media reads cannot send a form token. Every other browser action needs one. */
    public static function isCsrfExemptRead($action): bool {
        return is_string($action) && in_array($action, ['voice_clip', 'notebook_asset'], true);
    }

    /**
     * Forgejo #997 (docs/specs/CSRF_POST_ONLY.md): the actions a browser may send as GET. They change
     * nothing: lists, reads, status polls, previews and the raw media or download reads that the
     * browser loads by address. Every other action, and every action that is not named here, is
     * POST only. A new action is therefore POST only by default. The list is built by reading each
     * handler. The browser helpers keep the same list (CommonLogging.php sends it to the page, and
     * ui-build/src/lib/ajaxActions.ts holds a copy that a guard test compares with this one).
     *
     * A GET read still needs the CSRF token, except the two raw media reads (isCsrfExemptRead).
     * An action that returns a secret (relay_reveal_http_token, notebook_secret_reveal) is NOT
     * here: its token must never sit in a URL.
     */
    public const READ_ACTIONS = [
        // Raw streams and downloads that the browser loads by address.
        'filetree', 'get_install_status', 'get_task_status', 'diag_bundle_download', 'workspace_export_download',
        'voice_clip', 'notebook_asset', 'notebook_export',
        // Activity tray and command rules.
        'list_activities', 'list_command_rules',
        // Workspace move (#982): the status poll of a move. The other move actions are POST only.
        'move_status',
        // Agents and the Store.
        'get_version_cache', 'list_active_installs', 'get_upgrade_backup_estimate', 'get_release_notes',
        'get_agent_args', 'get_workspace_args', 'get_agent_config_surface', 'read_file',
        'get_autocontinue_patterns', 'get_auto_launch', 'get_auto_launch_pending',
        // Relay.
        'relay_get_notice_preview', 'relay_get_session', 'relay_get_inbox', 'relay_get_topics', 'relay_get_settings',
        'relay_get_history', 'relay_get_http_clients', 'relay_get_http_client', 'relay_get_peers', 'relay_get_status',
        'relay_get_http_listener', 'relay_get_actors', 'relay_actor_status', 'pane_input_get_rules', 'pane_input_probe',
        // Boot space, archive, history, diagnostics.
        'boot_archive_plan', 'boot_restore_list', 'boot_restore_plan', 'boot_restore_result', 'get_boot_space',
        'history_measure', 'diag_summary', 'diag_known_issues', 'health_status',
        // Environment and secret names (the secret views show names only, never values).
        'get_agent_envs', 'get_workspace_envs', 'get_agent_secrets', 'get_workspace_secrets', 'get_effective_envs',
        'list_favourites', 'list_keys', 'check_ssh_enabled',
        // Config Hub.
        'hub_git_status', 'hub_git_log', 'hub_git_diff', 'hub_get_state', 'hub_get_instructions', 'hub_list_skills',
        'hub_list_commands', 'hub_get_drift', 'hub_get_drift_detail',
        // Notebook.
        'notebook_info', 'notebook_list', 'notebook_get', 'notebook_search', 'notebook_history', 'notebook_comments',
        'notebook_backlinks', 'notebook_templates', 'notebook_wiki_index', 'notebook_wiki_projects',
        'notebook_settings_get', 'notebook_saved_searches', 'notebook_expire_preview',
        // Run scripts.
        'run_scripts_list', 'run_scripts_user_scripts',
        // Storage status and previews.
        'get_storage_status', 'get_boot_integrity_status', 'get_supervisor_status', 'get_force_reclaim_state',
        'storage_job_status', 'storage_jobs_active', 'enumerate_storage_targets', 'get_array_stop_impact',
        'preflight_storage_backend', 'preflight_upper_mode', 'preflight_migrate', 'get_storage_kind_state',
        'storage_backend_migration_status', 'upper_mode_status', 'list_halts', 'supervisor_halt_retry_status', 'agent_old_versions', 'agent_footprint',
        'get_home_cache_status', 'agent_convert_estimate', 'get_home_sessions', 'graduate_targets', 'backup_status',
        'backup_validate_target', 'get_home_backup_settings', 'list_backups', 'restore_status',
        // Terminal and workspace state.
        'get_chat_session', 'get_session_status', 'get_sessions_running', 'get_asset_version', 'get_resume_id', 'list_conversations', 'switch_agent_options',
        'get_log', 'get_log_contexts', 'list_sessions_for_agent', 'spawn_close_info',
        'tmux_get_settings', 'tmux_get_agent_defaults', 'tmux_get_workspace_overrides', 'tmux_get_effective', 'tmux_capture_history',
        'get_workspaces', 'get_workspace_protections', 'get_workspace_overrides', 'get_chat_theme', 'get_move_targets', 'get_env', 'list_dir', 'check_path', 'get_upload_limits', 'debug',
        // Voice.
        'get_voice_settings', 'list_voices', 'voice_stt_health', 'voicemail_list', 'check_voice_engine', 'voice_engine_status',
        // Stay logged in.
        'stay_login_state',
    ];

    /** True when the action may be sent as GET (it changes nothing). */
    public static function isReadAction($action): bool {
        return is_string($action) && in_array($action, self::READ_ACTIONS, true);
    }

    /**
     * Forgejo #997: the refusal message for an action that must be POST, or null when the request may go on.
     * Every action that is not on READ_ACTIONS needs POST, so the token travels in the body or in the
     * X-CSRF-TOKEN header and never appears in a URL, a proxy log or the browser history.
     * A request with no method (a command line caller, a test) is not a web request and is let through.
     */
    public static function methodRefusal($action, ?string $method): ?string {
        if (self::isReadAction($action)) return null;
        if ($method === null || $method === '') return null;
        return strtoupper($method) === 'POST' ? null : 'This action needs a POST request.';
    }

    /**
     * Read the X-CSRF-TOKEN header from a header map (case does not matter), or ''. Unraid's
     * local_prepend.php unsets $_SERVER['HTTP_X_CSRF_TOKEN'] after it checks a POST, so the
     * dispatcher passes the raw request headers (getallheaders) too.
     */
    public static function headerToken(array $server, array $headers = []): string {
        $found = $server['HTTP_X_CSRF_TOKEN'] ?? '';
        if ($found === '') {
            foreach ($headers as $name => $value) {
                if (strtolower((string)$name) === 'x-csrf-token') { $found = $value; break; }
            }
        }
        if (is_array($found)) $found = end($found);
        return trim((string)$found);
    }

    /**
     * Forgejo #997: the token a request sends, by the rule of its method.
     * A POST takes the token ONLY from the body or from the X-CSRF-TOKEN header. A copy in the query
     * string is ignored: $get lists the query keys, so a token that is in the query and not in the
     * body does not count. Any other method (a read by GET, and a caller with no method) keeps the
     * old rule: the request fields or the header.
     */
    /**
     * Forgejo #1011: Unraid's local_prepend.php checks the body token of a POST and then unsets
     * $_POST['csrf_token']. receivedToken() then falls back to $_REQUEST, but only when the address has no
     * token: with a token in both places $_REQUEST cannot tell them apart. In that one case this puts the
     * token of the raw form body back into the POST fields, so the body token counts and the address token
     * still does not (CSRF_POST_ONLY.md R3). The raw body is read only in that case ($readBody is lazy).
     *
     * @param array<string,mixed> $post
     * @param array<string,mixed> $get the query keys before the dispatcher copied the body fields in
     * @param callable():string   $readBody
     * @return array<string,mixed>
     */
    public static function postWithBodyToken(array $post, ?string $method, array $get, array $server, array $headers, callable $readBody): array {
        if ($method === null || strtoupper($method) !== 'POST') return $post;
        if (isset($post['csrf_token']) || !array_key_exists('csrf_token', $get)) return $post;
        if (self::headerToken($server, $headers) !== '') return $post;
        $token = self::rawBodyToken((string)$readBody());
        if ($token !== null) $post['csrf_token'] = $token;
        return $post;
    }

    /** The csrf_token field of a URL-encoded form body, or null when the body has none (#1011). The last one wins, as in PHP. */
    public static function rawBodyToken(string $body): ?string {
        if ($body === '' || preg_match_all('/(?:^|&)csrf_token=([^&]*)/', $body, $m) < 1) return null;
        $token = trim(urldecode((string)end($m[1])));
        return $token === '' ? null : $token;
    }

    public static function receivedToken(?string $method, array $request, array $server, array $post = [], array $get = [], array $headers = []): string {
        $header = self::headerToken($server, $headers);
        if ($method !== null && strtoupper($method) === 'POST') {
            $body = $post['csrf_token'] ?? null;
            // local_prepend.php unsets the body token after its own check; $_REQUEST keeps it. It is a
            // body token only when the query string does not carry a token of its own.
            if ($body === null && !array_key_exists('csrf_token', $get)) $body = $request['csrf_token'] ?? null;
            if (is_array($body)) $body = end($body);
            $body = $body === null ? '' : trim((string)$body);
            return $body !== '' ? $body : $header;
        }
        $received = $request['csrf_token'] ?? $header;
        if (is_array($received)) $received = end($received);
        return trim((string)$received);
    }

    /** Return the dispatcher refusal when the request token does not match the server token. */
    public static function csrfTokenRefusal(string $expected, array $request, array $server, ?string $method = null, array $post = [], array $get = [], array $headers = []): ?string {
        $expected = trim($expected);
        $received = self::receivedToken($method, $request, $server, $post, $get, $headers);
        // hash_equals: a compare that takes the same time for a wrong and a right token.
        return $expected === '' || $received === '' || !hash_equals($expected, $received) ? 'Invalid CSRF Token' : null;
    }

    /**
     * The CSRF decision of the AJAX dispatcher, as pure data (Forgejo #669).
     * An exempt read (a raw media stream) is never refused. Every other action needs a token that
     * matches the server token (see receivedToken for where a POST may carry it).
     * When it refuses, 'log' is the line for the debug log. S10: that line names the action and
     * says only whether a token arrived. It never holds the expected or the received token.
     *
     * @return array{refusal:?string,log:?string}
     */
    public static function csrfDecision($action, string $expected, array $request, array $server, ?string $method = null, array $post = [], array $get = [], array $headers = []): array {
        if (self::isCsrfExemptRead($action)) return ['refusal' => null, 'log' => null];
        $refusal = self::csrfTokenRefusal($expected, $request, $server, $method, $post, $get, $headers);
        if ($refusal === null) return ['refusal' => null, 'log' => null];
        $gotToken = self::receivedToken($method, $request, $server, $post, $get, $headers) !== '' ? 'yes' : 'no';
        $name = is_scalar($action) ? (string)$action : '';
        return ['refusal' => $refusal, 'log' => "CSRF check failed for action: $name (token received: $gotToken)"];
    }
    /** The four actions that carry an uploaded file body (oversize guard and enc=b64url decode). */
    public const UPLOAD_ACTIONS = ['save_file', 'save_file_chunk', 'notebook_asset_upload', 'notebook_import'];

    /**
     * WORKSPACE_UPLOAD_MULTI_CHUNKED.md R5, as pure data (Forgejo #669). PHP drops a POST body that is
     * bigger than post_max_size and leaves $_POST empty. That would look like a CSRF failure, so the
     * dispatcher asks this first, for the four upload actions only. It answers only when a body was
     * announced (Content-Length), PHP kept no field, and the length is over a limit that is set.
     *
     * @return array{log:string,message:string}|null
     */
    public static function uploadOversizeRefusal($action, array $server, array $post, int $postMaxBytes): ?array {
        if (!is_string($action) || !in_array($action, self::UPLOAD_ACTIONS, true)) return null;
        if (empty($server['CONTENT_LENGTH']) || !empty($post)) return null;
        $contentLength = (int)$server['CONTENT_LENGTH'];
        if ($postMaxBytes <= 0 || $contentLength <= $postMaxBytes) return null;
        $limitMb = round($postMaxBytes / 1048576, 1);
        return [
            'log' => "Upload overflow: Content-Length $contentLength exceeds post_max_size $postMaxBytes bytes (action=$action)",
            'message' => "This upload is too large for one request. The server accepts up to {$limitMb} MB per request (post_max_size). Retry — the overlay should split large files into smaller chunks.",
        ];
    }

    /**
     * True when $user is safe to put in the task-status file name (get_task_status).
     * Accepts only a POSIX-like user name or the sentinel "agents". The `D` flag
     * stops a trailing newline from passing. "../x" and an empty value fail.
     */
    public static function isTaskStatusUser($user): bool {
        return is_string($user) && preg_match('/^[a-zA-Z0-9._-]{1,64}$/D', $user) === 1;
    }

    /**
     * Fatal-error shutdown handler of the AJAX dispatcher, as pure data.
     * Give it the result of error_get_last(). It returns null when the error is
     * not fatal. Otherwise it returns the debug log line and the JSON body the
     * browser receives: status=error, a fixed message, and the details.
     *
     * @return array{log:string,body:array<string,string>}|null
     */
    public static function fatalErrorResponse(?array $error): ?array {
        if ($error === null) return null;
        $fatal = [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR];
        if (!in_array($error['type'] ?? null, $fatal, true)) return null;
        $msg = "FATAL PHP ERROR: {$error['message']} in {$error['file']} on line {$error['line']}";
        return [
            'log' => $msg,
            'body' => ['status' => 'error', 'message' => 'PHP Fatal Error: Check debug.log', 'details' => $msg],
        ];
    }

    /**
     * Allowed base directories for filesystem operations. The plugin folders are the live roots in
     * production, and the test sandbox roots under test (SecretPaths), so a test writes only into the sandbox.
     *
     * Public so that the workspace picker can list the folders that LEAD to an allowed
     * base (#762, UtilityHandler::allowedChildren). The caller gets a copy of the list and
     * cannot add a base.
     */
    public static function allowedPathBases(): array {
        $bases = self::fixedPathBases();
        foreach (self::extraPathBases() as $real) {
            if (!in_array($real, $bases, true)) $bases[] = $real;
        }
        return $bases;
    }

    /** The parts of the state folder that a person works in: the homes, the mounted agents, the files of the chat and the agents' scratch folders. */
    private const STATE_FOLDERS_FOR_PEOPLE = ['work', 'mnt', 'chat-files', 'agent-tmp'];

    /**
     * The bases that always exist: the three home trees, and only those parts of the plugin's own folders that a person works in. The
     * settings, the secrets and the state files beside them are not in the list (#1469).
     */
    private static function fixedPathBases(): array {
        $bases = ['/mnt', '/home', '/root', rtrim(SecretPaths::flashRoot(), '/') . '/persistence'];
        foreach (self::STATE_FOLDERS_FOR_PEOPLE as $name) $bases[] = rtrim(SecretPaths::stateRoot(), '/') . '/' . $name;
        return $bases;
    }

    /**
     * The real folders of the setting "Extra allowed folders" (Config tab, set by a person only): each folder is resolved through links,
     * and a missing folder or a refused folder is skipped. A hand-edited config file gets the same check.
     * @return list<string>
     */
    private static function extraPathBases(): array {
        $out = [];
        try {
            $setting = (string)(ConfigService::getConfig()['extra_allowed_paths'] ?? '');
        } catch (\Throwable $e) {
            $setting = '';
        }
        foreach (ConfigService::splitExtraAllowedPaths($setting) as $extra) {
            $extra = trim($extra);
            if ($extra === '' || $extra[0] !== '/' || self::containsNulByte($extra)) continue;
            $real = realpath($extra);
            if ($real !== false && is_dir($real) && !self::isRefusedExtraBase($real) && !in_array($real, $out, true)) $out[] = $real;
        }
        return $out;
    }

    /**
     * THE use-time check of every reader of the allowed bases (validatePath, validateIntendedPath, the folder picker).
     * $resolved is a real path. It is allowed when a fixed base holds it. A path that only an extra folder holds is also
     * refused when it is, or is below, one of the plugin's own folders (see isOwnPluginPath).
     */
    private static function resolvedPathIsAllowed(string $resolved, ?array $override = null): bool {
        $hold = static fn(string $base): bool => $resolved === $base || strpos($resolved, $base . '/') === 0;
        if ($override !== null) {
            foreach ($override as $base) if ($hold($base)) return true;
            return false;
        }
        foreach (self::fixedPathBases() as $base) if ($hold($base)) return true;
        foreach (self::extraPathBases() as $base) {
            if ($hold($base)) return !self::isOwnPluginPath($resolved);
        }
        return false;
    }

    /** @var list<string>|null Test only: replaces the two approved trees. */
    public static ?array $extraAllowedTreesForTests = null;
    /** @var string|null Test only: replaces the installed code folder of the plugin. */
    public static ?string $pluginCodeDirForTests = null;
    /** @var string|null Test only: replaces the plugin's flash folder. */
    public static ?string $pluginFlashDirForTests = null;

    /** The installed code folder of the plugin in the webGUI. */
    public const PLUGIN_CODE_DIR = '/usr/local/emhttp/plugins/unraid-aicliagents';

    /**
     * The only trees where an extra allowed folder may sit in a place that the sub-agent limits refuse. A person may add them.
     * @return list<string>
     */
    public static function extraAllowedTrees(): array {
        return self::$extraAllowedTreesForTests ?? ['/boot/config', '/usr/local/emhttp/plugins'];
    }

    /**
     * The plugin's own folders, each as written and with its real path: the flash folder (settings and secrets), the state
     * folder and the installed code folder.
     * @return list<string>
     */
    private static function ownPluginFolders(): array {
        $roots = [
            SecretPaths::flashRoot(), SecretPaths::liveFlashRoot(), SecretPaths::stateRoot(), SecretPaths::liveStateRoot(),
            self::$pluginCodeDirForTests ?? self::PLUGIN_CODE_DIR,
        ];
        if (self::$pluginFlashDirForTests !== null) $roots[] = self::$pluginFlashDirForTests;
        $out = [];
        foreach ($roots as $root) {
            $root = rtrim($root, '/');
            if ($root === '') continue;
            $out[] = $root;
            $real = SecretPaths::resolveReal($root);
            if ($real !== '' && $real !== $root) $out[] = $real;
        }
        return array_values(array_unique($out));
    }

    /** True when the path is, or is below, an own folder of the plugin (the path as written and its real path). */
    private static function isOwnPluginPath(string $path): bool {
        $candidates = [rtrim($path, '/')];
        $real = SecretPaths::resolveReal($candidates[0]);
        if ($real !== '' && $real !== $candidates[0]) $candidates[] = $real;
        foreach (self::ownPluginFolders() as $own) {
            foreach ($candidates as $p) {
                if ($p === $own || strpos($p, $own . '/') === 0) return true;
                // /boot is a vfat disk: its names ignore letter case, so Unraid-AICliAgents is the same folder.
                if (strncmp($own, '/boot/', 6) === 0 && (strcasecmp($p, $own) === 0 || strncasecmp($p, $own . '/', strlen($own) + 1) === 0)) return true;
            }
        }
        return false;
    }

    /** True when the path is, or is below, one of the two approved trees. */
    private static function isInExtraAllowedTree(string $path): bool {
        foreach (self::extraAllowedTrees() as $tree) {
            $tree = rtrim($tree, '/');
            if ($path === $tree || strpos($path, $tree . '/') === 0) return true;
        }
        return false;
    }

    /** The warning kind for a path in one of the approved trees: 'settings' (the first tree, /boot/config), 'programs' (the second), or null. */
    public static function extraBaseWarningKind(string $path): ?string {
        $path = rtrim($path, '/');
        foreach (array_values(self::extraAllowedTrees()) as $i => $tree) {
            $tree = rtrim($tree, '/');
            if ($path === $tree || strpos($path, $tree . '/') === 0) return $i === 0 ? 'settings' : 'programs';
        }
        return null;
    }

    /** System folders that can never be an extra allowed folder: each folder here with all that is below it (and "/" itself). */
    public const REFUSED_SYSTEM_TREES = ['/proc', '/sys', '/dev', '/run', '/etc', '/bin', '/sbin', '/lib', '/lib64', '/usr', '/var', '/boot'];

    /**
     * Folders that a helper (sub-agent) may never use as a workspace folder, and that an extra allowed folder may never be, equal to,
     * inside or above: the system trees, and the plugin's own flash and state folders. One list for both (SpawnService uses it).
     * @return list<string>
     */
    public static function refusedTrees(): array {
        $trees = self::REFUSED_SYSTEM_TREES;
        foreach ([SecretPaths::flashRoot(), SecretPaths::liveFlashRoot(), SecretPaths::stateRoot(), SecretPaths::liveStateRoot()] as $root) {
            $root = rtrim($root, '/');
            if ($root === '') continue;
            $trees[] = $root;
            $real = SecretPaths::resolveReal($root);
            if ($real !== $root && $real !== '') $trees[] = $real;
        }
        return array_values(array_unique($trees));
    }

    /**
     * A folder that can never be an extra allowed folder, whatever the setting says. A folder is refused when it is equal to, inside,
     * or above a refused tree: "/", the system trees in REFUSED_SYSTEM_TREES (so also /usr/local and /usr/local/emhttp/plugins, and
     * a folder that holds /usr/local/bin), "/tmp" itself, and the plugin's own flash and state folders with each folder above them
     * (a base lets a workspace reach all below it). The path is checked as written AND after links are resolved, so a link to /etc is refused.
     */
    public static function isRefusedExtraBase(string $path): bool {
        if (self::containsNulByte($path)) return true;
        $candidates = [rtrim($path, '/')];
        $real = SecretPaths::resolveReal($candidates[0]);
        if ($real !== $candidates[0]) $candidates[] = $real;
        $trees = self::refusedTrees();
        foreach ($candidates as $p) {
            if ($p === '' || $p === '/' || $p === '/tmp') return true;
            // The two approved trees: accepted, except the plugin's own folders (checked again at use time).
            if (self::isInExtraAllowedTree($p)) {
                if (self::isOwnPluginPath($p)) return true;
                continue;
            }
            foreach ($trees as $tree) {
                // Equal, inside, or above the tree.
                if ($p === $tree || strpos($p, $tree . '/') === 0 || strpos($tree . '/', $p . '/') === 0) return true;
            }
        }
        return false;
    }

    /**
     * True when a value holds a NUL byte (chr 0). PHP 8 makes realpath(), fopen(),
     * scandir(), mkdir() and similar calls throw ValueError on one, which would crash
     * the request. Path checks call this before any filesystem call. Check the raw
     * value: trim() removes a NUL at either end and would hide it.
     */
    public static function containsNulByte($value): bool {
        return is_string($value) && strpos($value, "\0") !== false;
    }

    /**
     * Validates a filesystem path against a whitelist of allowed base directories.
     * Resolves symlinks and prevents traversal attacks.
     *
     * @param string $path The user-supplied path to validate.
     * @param array|null $allowedBases Override the default whitelist.
     * @return string|false The resolved canonical path, or false if invalid.
     */
    public static function validatePath($path, $allowedBases = null) {
        if (empty($path) || !is_string($path) || self::containsNulByte($path)) {
            return false;
        }

        // Resolve to canonical path (eliminates ../ and symlinks)
        $resolved = realpath($path);
        if ($resolved === false) {
            // Path doesn't exist yet - validate the parent directory instead
            $parent = realpath(dirname($path));
            if ($parent === false) {
                return false;
            }
            $resolved = $parent . '/' . basename($path);
        }

        // Match exact path or path with trailing separator (prevents /mnt/users matching /mnt/user)
        return self::resolvedPathIsAllowed($resolved, $allowedBases) ? $resolved : false;
    }

    /**
     * #368 (docs/specs/TERMINAL_URL_LINKS.md): agent scratch files live under
     * /tmp (Claude Code prints /tmp/claude-0/...). The viewer may READ them;
     * nothing may write there. Only read actions call validateReadPath(); every
     * write action still calls validatePath(), which refuses /tmp outside
     * /tmp/unraid-aicliagents. realpath() is applied first, so a /tmp symlink
     * that points into a refused place resolves there and is refused.
     */
    private static $READ_ONLY_EXTRA_BASES = ['/tmp'];

    /** File names never shown from a scratch folder, even read-only (login copies, keys, tokens). */
    private static $READ_DENY_NAMES = [
        'storagestate.json', '.git-credentials', '.netrc', 'id_rsa', 'id_ed25519', 'id_ecdsa',
        'secrets.cfg', 'credentials', 'credentials.json', '.env',
    ];

    /**
     * Like validatePath() for READ actions: also accepts /tmp, except credential
     * files under the extra base. Returns the resolved path or false.
     */
    public static function validateReadPath($path) {
        $resolved = self::validatePath($path);
        if ($resolved !== false) return $resolved;
        if (empty($path) || !is_string($path) || self::containsNulByte($path)) return false;
        $canon = realpath($path);
        if ($canon === false) {
            $parent = realpath(dirname($path));
            if ($parent === false) return false;
            $canon = $parent . '/' . basename($path);
        }
        $resolved = self::validatePath($canon, self::$READ_ONLY_EXTRA_BASES);
        if ($resolved === false) return false;
        // #1469: the state folder is below /tmp. Of its own files only a log at the top is shown.
        if (self::isOwnPluginPath($resolved) && !(in_array(dirname($resolved), self::ownPluginFolders(), true) && substr($resolved, -4) === '.log')) return false;
        $name = strtolower(basename($resolved));
        if (in_array($name, self::$READ_DENY_NAMES, true)
            || substr($name, -6) === '.token' || substr($name, -4) === '.pem' || substr($name, -4) === '.key') {
            return false;
        }
        return $resolved;
    }

    /**
     * True when $resolved is readable through the viewer but not writable: it is
     * under /tmp and outside every write allow-list base.
     */
    public static function isReadOnlyPath($resolved): bool {
        return is_string($resolved) && $resolved !== '' && self::validatePath($resolved) === false
            && self::validatePath($resolved, self::$READ_ONLY_EXTRA_BASES) !== false;
    }

    /**
     * Like validatePath(), but tolerant of a not-yet-created path at ANY depth.
     * validatePath() only accepts a missing file whose PARENT dir exists; this
     * walks up to the nearest EXISTING ancestor, canonicalises THAT against the
     * allowlist, then re-appends the missing tail. Used for "intended" paths —
     * a "+ Add <file>" placeholder or a file about to be created whose parent
     * dir(s) don't exist yet (e.g. a project with no .claude/ directory).
     * Symlink-safe: only the existing ancestor is realpath()-canonicalised; a
     * non-existent tail segment cannot be a symlink. Returns the intended
     * absolute path, or false if it resolves outside the allowlist (or nothing
     * in the chain exists / it escapes via ..).
     *
     * @param string $path
     * @return string|false
     */
    public static function validateIntendedPath($path) {
        if (empty($path) || !is_string($path) || self::containsNulByte($path)) {
            return false;
        }
        $tail = [];
        $cur = rtrim($path, '/');
        // Reject traversal outright — the existing-ancestor realpath below
        // would collapse ".." but only AFTER we've split; refuse it up front.
        if (strpos($cur, '/../') !== false || substr($cur, -3) === '/..') {
            return false;
        }
        while ($cur !== '' && $cur !== '/' && realpath($cur) === false) {
            $tail[] = basename($cur);
            $parent = dirname($cur);
            if ($parent === $cur) {
                return false; // reached the top with nothing existing
            }
            $cur = $parent;
        }
        $baseReal = realpath($cur);
        if ($baseReal === false) {
            return false;
        }
        $intended = $baseReal . (empty($tail) ? '' : '/' . implode('/', array_reverse($tail)));
        return self::resolvedPathIsAllowed($intended) ? $intended : false;
    }

    /**
     * Sanitizes a filename to prevent directory traversal and special character injection.
     *
     * @param string $filename The user-supplied filename.
     * @return string Safe filename (basename only, dangerous chars stripped).
     */
    public static function sanitizeFilename($filename) {
        // Strip directory components
        $clean = basename($filename);
        // Remove null bytes and control characters
        $clean = preg_replace('/[\x00-\x1F\x7F]/', '', $clean);
        // Remove path separators that survived basename (edge cases)
        $clean = str_replace(['/', '\\', '..'], '', $clean);
        return $clean;
    }

    /**
     * Validates an identifier (agent ID, session ID, user ID) against a safe pattern.
     *
     * @param string $id The identifier to validate.
     * @param string $pattern Regex pattern (default: alphanumeric + hyphen + underscore).
     * @param int $maxLen Maximum length (default: 64).
     * @return string|false The validated ID, or false if invalid.
     */
    public static function validateId($id, $pattern = '/^[a-zA-Z0-9_-]+$/D', $maxLen = 64) {
        if (empty($id) || !is_string($id) || strlen($id) > $maxLen) {
            return false;
        }
        return preg_match($pattern, $id) ? $id : false;
    }

    /**
     * Sanitizes a log message to prevent log injection and control character abuse.
     *
     * @param string $message The message to sanitize.
     * @param int $maxLen Maximum length (default: 2000).
     * @return string Sanitized message.
     */
    public static function sanitizeLogMessage($message, $maxLen = 2000) {
        if (!is_string($message)) return '';
        // Strip control characters except newline and tab
        $clean = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $message);
        return mb_substr($clean, 0, $maxLen);
    }

    /**
     * Validates an environment variable key (must be safe for shell interpolation).
     *
     * @param string $key The env var key.
     * @return string|false The validated key, or false if invalid.
     */
    public static function validateEnvKey($key) {
        if (empty($key) || !is_string($key) || strlen($key) > 128) {
            return false;
        }
        return preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D', $key) ? $key : false;
    }

    /**
     * Escapes a value for a double-quoted INI string (#636).
     * PHP's INI reader undoes exactly three escapes inside double quotes:
     * backslash, double quote and dollar. It does NOT undo addslashes() output
     * (a quote written as backslash-quote stays two characters), so addslashes
     * must never write an INI file. A dollar is escaped so that ${NAME} is not
     * expanded. A newline is legal inside a double-quoted INI value and is kept
     * (a PEM key is multi-line); only a NUL byte is dropped.
     *
     * @param string $value The value to escape.
     * @return string Safe value for INI format.
     */
    public static function escapeForIni($value) {
        if (!is_string($value)) $value = (string)$value;
        $value = str_replace("\0", '', $value);
        return str_replace(['\\', '"', '$'], ['\\\\', '\\"', '\\$'], $value);
    }

    /** Words the INI reader treats as booleans or null. A key with one of these names breaks the whole file (#636). */
    public const RESERVED_INI_KEYS = ['NO', 'ON', 'OFF', 'YES', 'NONE', 'NULL', 'TRUE', 'FALSE'];

    /** True when $key is a word that PHP's INI reader refuses as a key name. */
    public static function isReservedIniKey($key): bool {
        return in_array(strtoupper((string)$key), self::RESERVED_INI_KEYS, true);
    }

    /**
     * Builds the text of a flat KEY="value" INI file (the vault, the workspace
     * secret files and the plugin .cfg) and proves it reads back (#636).
     *
     * A key that is reserved or has a shape the reader cannot hold is skipped and
     * named in $skipped. Every remaining value is then read back through
     * parse_ini_string and compared; any difference means the file would corrupt a
     * value, so the method returns false and the caller must not write.
     *
     * @param array      $map     key => scalar value
     * @param string[]   $skipped keys left out (out parameter)
     * @return string|false the file content, or false when the round trip fails
     */
    public static function buildIni(array $map, ?array &$skipped = null) {
        $skipped = [];
        $content = '';
        $expect = [];
        foreach ($map as $key => $value) {
            $key = (string)$key;
            if (!preg_match('/^[A-Za-z_][A-Za-z0-9_.-]*$/D', $key) || self::isReservedIniKey($key)
                || (!is_scalar($value) && $value !== null)) {
                $skipped[] = $key;
                continue;
            }
            $value = str_replace("\0", '', (string)$value);
            $content .= $key . '="' . self::escapeForIni($value) . '"' . PHP_EOL;
            $expect[$key] = $value;
        }
        if ($content === '') return '';
        $back = @parse_ini_string($content, false, INI_SCANNER_NORMAL);
        if (!is_array($back) || count($back) !== count($expect)) return false;
        foreach ($expect as $key => $value) {
            if (!array_key_exists($key, $back) || (string)$back[$key] !== $value) return false;
        }
        return $content;
    }

    /**
     * Validates a Unix username against safe conventions.
     *
     * @param string $username The username to validate.
     * @return string|false The validated username, or false if invalid.
     */
    public static function validateUsername($username) {
        if (empty($username) || !is_string($username)) {
            return false;
        }
        // Standard Unix username: lowercase, digits, hyphens, underscores, 1-32 chars
        if (!preg_match('/^[a-z_][a-z0-9_-]{0,31}$/D', $username)) {
            return false;
        }
        // Reject system accounts
        $reserved = ['root', 'daemon', 'bin', 'sys', 'nobody', 'www-data', 'mail'];
        if (in_array($username, $reserved, true)) {
            return false;
        }
        return $username;
    }

    /**
     * Validates a log context tag (alphanumeric + limited special chars).
     *
     * @param string $context The context string.
     * @return string Sanitized context.
     */
    public static function sanitizeContext($context) {
        if (!is_string($context)) return 'Unknown';
        return preg_replace('/[^a-zA-Z0-9_\-\[\].]/', '', mb_substr($context, 0, 64));
    }
}
