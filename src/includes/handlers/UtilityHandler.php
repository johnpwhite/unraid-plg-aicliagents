<?php
/**
 * <module_context>
 *     <name>UtilityHandler</name>
 *     <description>Handles utility AJAX actions: config, workspaces, env, filetree, uploads.</description>
 *     <dependencies>AICliAgentsManager, ValidationService, ConfigService</dependencies>
 *     <constraints>Under 150 lines. Each method returns array for JSON encoding (filetree returns HTML).</constraints>
 * </module_context>
 */

namespace AICliAgents\Handlers;

use AICliAgents\Services\ValidationService;
use AICliAgents\Services\ChatThemesService;
use AICliAgents\Services\ConfigService;
use AICliAgents\Services\EventBus;
use AICliAgents\Services\NchanService;
use AICliAgents\Services\WorkspaceOverrides;

class UtilityHandler {

    public static function handle($action, $id) {
        switch ($action) {
            case 'debug':            return self::debug();
            case 'save':             return self::save();
            case 'save_vault':       return self::saveVault();
            case 'get_workspaces':   return self::getWorkspaces();
            case 'save_workspaces':  return self::saveWorkspaces();
            case 'set_guard_exempt': return self::setGuardExempt();   // the old action, an alias for one release
            case 'set_workspace_protections': return self::setWorkspaceProtections();
            case 'get_workspace_protections': return self::getWorkspaceProtections();
            case 'get_workspace_overrides': return self::getWorkspaceOverrides();
            case 'get_chat_theme': return self::getChatTheme();
            case 'set_chat_theme': return self::setChatTheme();
            case 'save_chat_theme_profile': return self::saveChatThemeProfile();
            case 'remove_chat_theme_profile': return self::removeChatThemeProfile();
            case 'get_move_targets': return self::moveTargets();
            case 'set_workspace_overrides': return self::setWorkspaceOverrides();
            case 'get_env':         return self::getEnv();
            case 'save_env':         return self::saveEnv();
            case 'filetree':         return null; // Handled via rawFiletree()
            case 'list_dir':         return self::listDir();
            case 'create_dir':       return self::createDirectory(
                $_POST['parent'] ?? $_GET['parent'] ?? '',
                $_POST['name'] ?? $_GET['name'] ?? ''
            );
            case 'picker_create_folder': return self::createPickerFolder(
                $_POST['parent'] ?? $_GET['parent'] ?? '',
                $_POST['name'] ?? $_GET['name'] ?? '',
                filter_var($_POST['allow_hidden'] ?? $_GET['allow_hidden'] ?? false, FILTER_VALIDATE_BOOLEAN)
            );
            case 'check_path':       return self::checkPath();
            case 'save_file':        return self::saveFile(
                $_POST['path'] ?? '',
                $_POST['filename'] ?? '',
                $_POST['filedata'] ?? '',
                filter_var($_POST['secret'] ?? false, FILTER_VALIDATE_BOOLEAN)
            );
            case 'save_file_chunk':  return self::saveFileChunk(
                $_POST['path'] ?? '',
                $_POST['filename'] ?? '',
                $_POST['filedata'] ?? '',
                (string)($_POST['uploadId'] ?? ''),
                (int)($_POST['chunkIndex'] ?? -1),
                (int)($_POST['totalChunks'] ?? 0),
                filter_var($_POST['secret'] ?? false, FILTER_VALIDATE_BOOLEAN)
            );
            case 'get_upload_limits': return self::getUploadLimits();
            case 'save_pasted_image': return self::savePastedImage();
            case 'perf_log':          return self::perfLog();
            case 'log_client_error':  return self::clientError();
            case 'get_secrets_dir':   return self::getSecretsDir();
            default:                  return null;
        }
    }

    /** Actions handled by this handler. */
    public static function actions() {
        return ['debug', 'save', 'save_vault', 'get_workspaces', 'save_workspaces', 'set_guard_exempt', 'set_workspace_protections', 'get_workspace_protections', 'set_workspace_overrides', 'get_move_targets', 'get_workspace_overrides',
                'get_chat_theme', 'set_chat_theme', 'save_chat_theme_profile', 'remove_chat_theme_profile', 'get_env', 'save_env',
                'filetree', 'list_dir', 'create_dir', 'picker_create_folder', 'check_path', 'save_file', 'save_file_chunk',
                'get_upload_limits', 'save_pasted_image', 'perf_log', 'log_client_error', 'get_secrets_dir'];
    }

    /**
     * docs/specs/FILE_VIEWER_SECRET_DROP.md R1/R5 — resolve (and, on first
     * use, create) the current workspace user's `.claude/secrets/` directory.
     * The user is the plugin's configured session user (the same one
     * ConfigService::getUserStatePath() and the launch path use), never a
     * value from the request. A missing home mount (array stopped / an
     * emergency session) is reported as `exists:false` — no directory is
     * fabricated under a phantom mount, and the client tells the operator
     * and does nothing further.
     */
    private static function getSecretsDir() {
        $config = \AICliAgents\Services\ConfigService::getConfig();
        $user = (string)($config['user'] ?? 'root');
        if ($user === '') $user = 'root';
        $dir = \AICliAgents\Services\SecretPaths::ensureSecretsDir($user);
        $exists = $dir !== '' && is_dir($dir);
        $normalised = $exists ? \AICliAgents\Services\SecretPaths::normaliseModes($dir) : 0;
        return [
            'status'     => 'ok',
            'path'       => $exists ? $dir : \AICliAgents\Services\SecretPaths::secretsDirForUser($user),
            'exists'     => $exists,
            'normalised' => $normalised,
        ];
    }

    /**
     * Browser-side perf-tracing sink. Appends a line to /tmp/unraid-aicliagents/perf.log
     * in the same format as the shell's perf_log function so timings correlate by session ID.
     * Strict allowlist on stage names prevents log-injection from a hostile page.
     */
    private static function perfLog() {
        $stage = $_REQUEST['stage'] ?? '';
        $agent = $_REQUEST['agent'] ?? 'unknown';
        $session = $_REQUEST['session'] ?? 'unknown';
        // Allowlist: only known browser-side stage names accepted
        if (!preg_match('/^browser\.[a-z0-9._-]{1,40}$/D', $stage)) {
            return ['status' => 'error', 'message' => 'invalid stage'];
        }
        // Sanitize agent + session against the same shell-safe pattern used elsewhere
        $agent = preg_replace('/[^a-zA-Z0-9_-]/', '', substr($agent, 0, 32));
        $session = preg_replace('/[^a-zA-Z0-9_-]/', '', substr($session, 0, 32));
        $ms = (int)floor(microtime(true) * 1000);
        $line = "$ms $stage $agent $session\n";
        @file_put_contents(\AICliAgents\Services\SecretPaths::stateRoot() . '/perf.log', $line, FILE_APPEND);
        return ['status' => 'ok'];
    }

    /**
     * Browser-side error sink. Accepts uncaught JS errors and unhandled promise
     * rejections, logs them via LogService so they appear in the plugin log.
     * Inputs are stripped/truncated to prevent log injection.
     */
    private static function clientError() {
        $type = $_POST['type'] ?? $_REQUEST['type'] ?? '';
        if (!in_array($type, ['uncaught', 'unhandled_rejection'], true)) {
            return ['status' => 'error', 'message' => 'invalid type'];
        }
        $message = substr($_POST['message'] ?? $_REQUEST['message'] ?? '', 0, 500);
        $detail  = substr($_POST['detail']  ?? $_REQUEST['detail']  ?? '', 0, 2000);
        // Strip control characters to prevent log injection
        $message = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', $message);
        $detail  = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', $detail);
        \AICliAgents\Services\LogService::log(
            "Client $type: $message | $detail",
            \AICliAgents\Services\LogService::LOG_ERROR,
            'ClientError'
        );
        return ['status' => 'ok'];
    }

    private static function debug() {
        return self::debugPayload();
    }

    /**
     * Compose the boot payload while treating storage diagnostics as optional.
     * Config and the registry must remain available even if a storage status
     * provider throws, otherwise the React application cannot render recovery.
     * The injectable provider is the regression-test seam for issue #39.
     */
    public static function debugPayload(?callable $storageProvider = null): array {
        $storageProvider = $storageProvider ?? static fn() => aicli_get_storage_status();
        $storageStatus = null;
        $storageError = null;
        try {
            $storageStatus = $storageProvider();
        } catch (\Throwable $e) {
            $storageError = 'Storage diagnostics are temporarily unavailable.';
        }
        return [
            'status' => 'ok',
            'config' => getAICliConfig(),
            'registry' => getAICliAgentsRegistry(),
            'storage_status' => $storageStatus,
            'storage_status_error' => $storageError,
        ];
    }

    private static function save() {
        // WEB_CHAT_VIEW.md (#1329): an agent-facing request cannot write this person-only setting.
        if (!self::isHumanActor() && array_key_exists('chat_permission_answers', $_POST)) {
            return ['status' => 'error', 'message' => 'Only a person can change Allow permission answers from chat.'];
        }
        if (!self::isHumanActor() && array_key_exists('stay_login_days', $_POST)) {
            return ['status' => 'error', 'message' => 'Only a person can change Stay logged in.'];
        }
        // The shared typed-value checks (ConfigService::normaliseTypedValues); saveConfig() runs them again, so a restore gets them too.
        $_POST = \AICliAgents\Services\ConfigService::normaliseTypedValues($_POST);
        // WEB_CHAT_VIEW.md wave 2 (#1405): these settings are the person's. An agent-facing request cannot write any of them,
        // and cannot write the chat engine either (the workspace field `chatEngine` is refused in save_workspaces and the merge keeps it).
        if (!self::isHumanActor()) {
            foreach (['chat_allow_stop', 'chat_confirm_stop', 'chat_allow_model', 'chat_command_level', 'chat_hide_level', 'chat_send_mode', 'chat_theme', 'relay_send_mode', 'relay_message_text', 'relay_notify_all', 'chat_confirm_commands', 'chat_claude_events', 'chat_pictures', 'chat_picture_files', 'chat_agent_pictures', 'chat_activity_output', 'chat_activity_thoughts', 'chat_question_answers', 'chat_allow_files', 'chat_files_keep_days', 'chat_engine_default'] as $chatKey) {
                if (array_key_exists($chatKey, $_POST)) {
                    return ['status' => 'error', 'message' => 'Only a person can change the chat settings.'];
                }
            }
        }
        // AGENT_TEMP_FOLDER.md R2: a refused Agent temporary folder is not saved. The rest of the form still
        // saves, and the answer carries the plain reason for the person.
        $tmpRefusal = '';
        if (array_key_exists('agent_tmp_location', $_POST) || array_key_exists('agent_tmp_path', $_POST)) {
            $tmpCfg = \AICliAgents\Services\ConfigService::getConfig();
            $tmpLoc = is_array($_POST['agent_tmp_location'] ?? '') ? 'ram' : (string)($_POST['agent_tmp_location'] ?? ($tmpCfg['agent_tmp_location'] ?? 'ram'));
            $tmpPath = is_array($_POST['agent_tmp_path'] ?? '') ? '' : trim((string)($_POST['agent_tmp_path'] ?? ($tmpCfg['agent_tmp_path'] ?? '')));
            $tmpChk = \AICliAgents\Services\AgentTempService::checkSetting($tmpLoc, $tmpPath);
            if (!$tmpChk['ok']) {
                $tmpRefusal = $tmpChk['reason'];
                unset($_POST['agent_tmp_location'], $_POST['agent_tmp_path']);
            }
        }
        // Extra allowed folders: each refused line gets one plain message in the answer. The rest of the form still saves.
        $extraNotes = [];
        if (array_key_exists('extra_allowed_paths', $_POST)) {
            $extraCheck = \AICliAgents\Services\ConfigService::checkExtraAllowedPaths(
                $_POST['extra_allowed_paths'],
                \AICliAgents\Services\ConfigService::splitExtraAllowedPaths((string)(\AICliAgents\Services\ConfigService::getConfig()['extra_allowed_paths'] ?? ''))
            );
            $extraNotes = array_merge($extraCheck['notes'], $extraCheck['warnings']);
            $_POST['extra_allowed_paths'] = implode("\n", $extraCheck['kept']);
        }
        $oldChatTheme = (string)(ConfigService::getConfig()['chat_theme'] ?? 'unraid');
        saveAICliConfig($_POST);
        if (array_key_exists('chat_theme', $_POST)
            && (string)(ConfigService::getConfig()['chat_theme'] ?? 'unraid') !== $oldChatTheme) {
            self::publishChatThemeChange('');
        }
        // HOME_BACKUP.md: the Manager UI no longer posts backup_* fields here
        // (#287: each home saves its own settings through
        // set_home_backup_setting, and the Storage tab is outside this form
        // since Bug #710). A caller that still posts the global
        // backup_schedule (the seed for homes with no settings of their own)
        // resyncs the cron; an ordinary save never rewrites the cron file.
        if (array_key_exists('backup_schedule', $_POST)) {
            \AICliAgents\Services\BackupCronService::sync(getAICliConfig());
        }
        if ($tmpRefusal !== '') return ['status' => 'error', 'message' => $tmpRefusal, 'field' => 'agent_tmp'] + ($extraNotes !== [] ? ['notes' => $extraNotes] : []);
        if ($extraNotes !== []) return ['status' => 'ok', 'notes' => $extraNotes];
        return ['status' => 'ok'];
    }

    /**
     * #496 (CONVERT_LAYERED_TO_PLAIN_FOLDERS.md R6): the value stored for
     * "Work folder for storage jobs". '' = automatic. Otherwise an absolute path
     * of plain characters, with no `..`, that is not under /boot, /tmp, /dev/shm,
     * /run or /var/run. A bad value returns $stored. Pure. The bash side checks
     * again that the folder exists, is writable and is not RAM.
     */
    public static function normaliseStagePath(string $value, string $stored): string {
        return \AICliAgents\Services\ConfigService::normaliseStagePath($value, $stored);
    }

    /**
     * Persist per-agent schema secrets to /boot/config/plugins/unraid-aicliagents/secrets.cfg.
     * Merges submitted env vars over the existing file (so saving one agent's key doesn't
     * wipe another's). Only environment-variable-looking keys pass through the allowlist.
     * File is written with 0600 so only root can read.
     *
     * Empty-value semantics (WP #736 follow-up): the UI sends every schema field
     * (it omits only fields still showing the masked '••••••••' placeholder, i.e.
     * untouched-and-set). A submitted EMPTY value means "the user cleared this
     * field" → delete the key from the vault. (Previously the JS skipped empty
     * fields entirely, so clearing a secret was a silent no-op.)
     */
    private static function saveVault() {
        // #890: read, change and write under the secret lock, so a second save at the same
        // time cannot lose a key.
        $touched = 0; $before = []; $after = [];
        $ok = \AICliAgents\Services\SecretService::updateAgentSecrets(static function (array $existing) use (&$touched, &$before, &$after) {
            $before = array_map('strval', $existing);
            ksort($before);
            $next = self::applyVaultPost($existing, $touched);
            $after = array_map('strval', $next);
            ksort($after);
            return $next;
        });
        if (!$ok) {
            return ['status' => 'error', 'message' => \AICliAgents\Services\SecretService::lastUpdateMessage() ?? 'Failed to write secrets.cfg'];
        }
        // #463: `changed` is false when the save left every stored value as it was
        // (for example a form whose fields all still show the dots).
        $out = ['status' => 'ok', 'updated' => $touched, 'changed' => $after !== $before];
        if (($n = \AICliAgents\Services\SecretService::lastUpdateNotice()) !== null) $out['notice'] = $n;
        return $out;
    }

    /** Apply the POSTed secret fields to the stored map and return the new map (no I/O). */
    private static function applyVaultPost(array $existing, int &$touched): array {
        $resolved = [];
        // First pass: collect literal values keyed by declared env name (or
        // placeholder-containing name). Literal values (e.g. GOOSE_PROVIDER=anthropic)
        // feed the second pass's placeholder substitution.
        foreach ($_POST as $k => $v) {
            if ($k === 'csrf_token' || $k === 'action' || $k === 'agentId') continue;
            // Accept: uppercase identifier, OR one containing a {PLACEHOLDER} token.
            if (!preg_match('/^\{?[A-Z][A-Z0-9_]*\}?[A-Z0-9_]{0,127}$/D', (string)$k)) continue;
            $resolved[$k] = (string)$v;
        }
        // Second pass: resolve {PLACEHOLDER}_API_KEY forms. PLACEHOLDER is itself
        // a key in $resolved (e.g. GOOSE_PROVIDER=anthropic => the resolved env
        // name becomes ANTHROPIC_API_KEY). Missing placeholder = skip that field.
        foreach ($resolved as $k => $v) {
            if (preg_match('/\{([A-Z_][A-Z0-9_]*)\}/', $k, $m)) {
                $placeholder = $m[1];
                $subst = $resolved[$placeholder] ?? '';
                if ($subst === '') continue; // no provider chosen yet — can't resolve the API-key name
                $realEnv = str_replace($m[0], strtoupper($subst), $k);
                if (!preg_match('/^[A-Z][A-Z0-9_]{1,63}$/D', $realEnv)) continue;
                if ($v === '') {                       // user cleared the field → delete the key
                    if (array_key_exists($realEnv, $existing)) { unset($existing[$realEnv]); $touched++; }
                } else {
                    $existing[$realEnv] = $v; $touched++;
                }
                continue;
            }
            // Final guard: only literal names that pass the strict shape persist.
            if (!preg_match('/^[A-Z][A-Z0-9_]{1,63}$/D', $k)) continue;
            if ($v === '') {                           // user cleared the field → delete the key
                if (array_key_exists($k, $existing)) { unset($existing[$k]); $touched++; }
            } else {
                $existing[$k] = $v; $touched++;
            }
        }

        return $existing;
    }

    private static function getWorkspaces() {
        // The rule list `commandAllow` is server-owned and does not go to the browser (it has its own list action).
        return \AICliAgents\Services\ConfigService::stripServerOwned(aicli_get_workspaces());
    }

    private static function saveWorkspaces() {
        $data = json_decode($_POST['workspaces'] ?? '[]', true);
        // WEB_CHAT_VIEW.md (Chat engine): a workspace list from the browser or an agent never carries the field `chatEngine`: the merge keeps the stored value.
        if (is_array($data)) { foreach ($data as $k => $w) { if (is_array($w)) unset($data[$k]["chatEngine"]); } }
        $removedIds = json_decode($_POST['removed_ids'] ?? '[]', true);
        if (is_array($data)) {
            // AGENT_SPAWN_WORKSPACE.md (gap 5): read the helper records among the closed workspaces BEFORE the save
            // removes them, so a helper that a person closed gets the same clean-up as an autoClose helper.
            $closedHelpers = is_array($removedIds) ? \AICliAgents\Services\SpawnService::helperRecordsAmong($removedIds) : [];
            if (!\AICliAgents\Services\ConfigService::saveWorkspacesFromBrowser($data, is_array($removedIds) ? $removedIds : [])) {
                return ['status' => 'error', 'message' => \AICliAgents\Services\ConfigService::lastWorkspaceSaveMessage() ?? 'Could not save workspace state'];
            }
            // The browser saves the list while the close is still under way, so the clean-up is queued and runs when the
            // session has stopped (here when it already has, else at the next supervisor tick).
            foreach ($closedHelpers as $helperRecord) {
                \AICliAgents\Services\SpawnService::queuePersonClosed($helperRecord);
            }
            if ($closedHelpers !== []) \AICliAgents\Services\SpawnService::sweepPersonClosed();
            // #137: a closed (removed) workspace must not linger as a ghost Relay
            // contact — sweep its non-owner relay traces on close.
            if (is_array($removedIds)) {
                foreach ($removedIds as $rid) {
                    if (is_string($rid) && $rid !== '') \AICliAgents\Services\AgentRelayService::forgetSessionRelayTraces($rid);
                }
            }
            // PLUGIN_EVENT_LEDGER_AND_SUBSCRIPTIONS.md: subscriptions and cursors
            // die with the workspace, the same rule #137 already applies to Relay
            // traces above. Pass every still-live workspace id (not just the ones
            // just removed) so a subscription orphaned by any other path — a crash,
            // a Tier 3 delete — is swept here too the next time anyone saves.
            if (class_exists('\\AICliAgents\\Services\\EventSubscriptionStore')) {
                try {
                    $liveIds = array_column(aicli_get_workspaces()['sessions'] ?? [], 'id');
                    \AICliAgents\Services\EventSubscriptionStore::reapStale($liveIds);
                } catch (\Throwable $e) {
                    // Best-effort — a sweep failure must not affect the save that already succeeded.
                }
            }
            // #128: a recreated workspace gets a new id; re-adopt topic ownership by
            // identity so the owner regains its topic the moment the drawer is saved.
            \AICliAgents\Services\AgentRelayService::reAdoptOwnersByIdentity();
            // Return the authoritative registry. In particular this restores a
            // Relay-managed actor immediately if an old drawer tried to close it.
            return ['status' => 'ok', 'workspaces' => \AICliAgents\Services\ConfigService::stripServerOwned(aicli_get_workspaces())];
        }
        return ['status' => 'error', 'message' => 'Invalid Workspace data'];
    }

    /** One stored workspace record by id, or null. @return array<string,mixed>|null */
    private static function workspaceRecordById(string $id): ?array {
        foreach ((\AICliAgents\Services\ConfigService::getWorkspaces()['sessions'] ?? []) as $w) {
            if (is_array($w) && (string)($w['id'] ?? '') === $id) return $w;
        }
        return null;
    }

    /**
     * SHFS_RECURSIVE_READ_GUARD.md R18 (#972): what the "Rights and protections" dialog needs. The overrides of the workspace,
     * the server default of each protection for this kind of workspace (helper or top-level), and the master switch.
     * Read only.
     */
    private static function getWorkspaceProtections() {
        $id = trim((string)($_GET['id'] ?? $_POST['id'] ?? ''));
        if ($id === '' || !preg_match('/^[A-Za-z0-9_.-]{1,128}$/D', $id)) {
            return ['status' => 'error', 'message' => 'Workspace id is required'];
        }
        $record = self::workspaceRecordById($id);
        if ($record === null) return ['status' => 'error', 'message' => 'Workspace not found'];
        // #1009: show what the launch trusts (the protection record), not the fields the workspace can edit itself.
        $trusted = \AICliAgents\Services\GuardPolicy::trustedView($record);
        $guardRecord = \AICliAgents\Services\GuardRecordStore::trustedRecord($record);
        return [
            'status' => 'ok',
            'protections' => (object)$trusted['overrides'],
            // HELPER_SECRET_GUARD.md R6: the names this helper may get from the vault (from the host-side record).
            'secretAllow' => array_values((array)$guardRecord['_guardSecretAllow']),
            'secretScope' => !empty($guardRecord['_guardSecretScope']),
            'defaults' => \AICliAgents\Services\GuardPolicy::serverDefaults($trusted['hasParent']),
            'masterOn' => \AICliAgents\Services\GuardPolicy::masterOn(),
            'secretMcpFallback' => \AICliAgents\Services\SecretGuardService::shellFallbackNotice((string)($record['agentId'] ?? '')),
            'relayDmMode' => \AICliAgents\Services\ConfigService::getWorkspaceRelayDmMode($id),
            'relayDmDefault' => (string)(\AICliAgents\Services\ConfigService::getConfig()['relay_dm_mode'] ?? 'act'),
        ];
    }

    /**
     * SHFS_RECURSIVE_READ_GUARD.md R18 (#972) and WEB_CHAT_VIEW.md (#1329): a person sets the full map of workspace
     * protection choices. An agent save is a patch: it changes only named choices and the server refuses the whole save if
     * any trusted effective protection becomes looser. Relay direct-message mode keeps its existing save rules. The post
     * holds `id` and `protections`: a JSON object (or a form array) of protection name => default, on or off. A missing
     * choice clears an override for a person and leaves it unchanged for an agent. Most protection changes apply on start;
     * permission answers apply at once. Relay mode applies to the next notice or inbox read. Each real change gets one tray row.
     */
    private static function setWorkspaceProtections() {
        $id = trim((string)($_POST['id'] ?? ''));
        if ($id === '' || !preg_match('/^[A-Za-z0-9_.-]{1,128}$/D', $id)) {
            return ['status' => 'error', 'message' => 'Workspace id is required'];
        }
        $record = self::workspaceRecordById($id);
        if ($record === null) return ['status' => 'error', 'message' => 'Workspace not found'];
        $raw = $_POST['protections'] ?? null;
        if (is_string($raw)) $raw = json_decode($raw, true);
        [$requested, $err] = \AICliAgents\Services\GuardPolicy::validateOverrides($raw);
        if ($err !== null) return ['status' => 'error', 'message' => $err];
        $actorType = (string)(\AICliAgents\Services\EventActor::current()['type'] ?? '');
        $isAgent = $actorType === 'agent';
        $isHuman = $actorType === 'human';
        $namedKeys = is_array($raw) ? array_keys($raw) : [];
        if (!$isHuman && !$isAgent && is_array($raw) && array_key_exists('permissionAnswers', $raw)) {
            return ['status' => 'error', 'message' => 'Only a person or an agent making a stricter save can change Allow permission answers from chat.'];
        }
        $before = \AICliAgents\Services\ConfigService::getWorkspaceProtections($id);
        $new = $requested;
        // WEB_CHAT_VIEW.md wave 2 (#1405): an actor that is not a person (an agent, or the system, such as the CLI) may change the chat
        // rows only to a stricter value. A system actor that names one of them gets the same patch and the same check as an agent.
        // A system actor that names none of them keeps the stored chat rows as they are, so a full map cannot clear one.
        $chatRows = ['chatStop', 'chatStopConfirm', 'chatModel', 'chatCommandConfirm', 'chatClaudeEvents', 'chatPictures', 'chatPictureFiles', 'chatAgentPictures', 'chatActivityOutput', 'chatActivityThoughts', 'chatQuestions', 'chatFiles'];
        $namesChatRow = array_intersect($namedKeys, $chatRows) !== [];
        $strictPatch = $isAgent || (!$isHuman && $namesChatRow);
        if (!$isHuman && !$strictPatch) {
            foreach ($chatRows as $chatRow) {
                if (isset($before[$chatRow]) && !array_key_exists($chatRow, $requested)) $new[$chatRow] = $before[$chatRow];
            }
        }
        if ($strictPatch) {
            // An agent patch keeps every unnamed override. `default` is still a named choice and clears that one override.
            $new = $before;
            foreach ($namedKeys as $name) {
                if (array_key_exists($name, $requested)) $new[$name] = $requested[$name];
                else unset($new[$name]);
            }

            // Check the trusted values before any other field in this request can be written. ConfigService repeats this
            // check under the workspace lock, so a concurrent save cannot race this preflight.
            $trustedRecord = \AICliAgents\Services\GuardRecordStore::trustedRecord($record);
            $config = \AICliAgents\Services\ConfigService::getConfig();
            $afterRecord = $trustedRecord;
            unset($afterRecord['guardExempt']);
            if ($new === []) unset($afterRecord['protections']); else $afterRecord['protections'] = $new;
            if (\AICliAgents\Services\GuardPolicy::wouldLoosen($trustedRecord, $afterRecord, $config)) {
                return ['status' => 'error', 'message' => 'An agent can only keep or tighten workspace protections. No changes were saved.'];
            }
        }
        // HELPER_SECRET_GUARD.md R6: the list of vault names a helper may get. Only this person's POST writes it. A missing field
        // leaves the list as it is; an empty list clears it. A name that is not a valid vault key name refuses the whole save, before anything else is saved (M9).
        $allowNew = null;
        $allowBefore = array_values((array)\AICliAgents\Services\GuardRecordStore::trustedRecord($record)['_guardSecretAllow']);
        if (array_key_exists('secretAllow', $_POST)) {
            $rawAllow = $_POST['secretAllow'];
            if (is_string($rawAllow)) {
                $decoded = json_decode($rawAllow, true);
                $rawAllow = is_array($decoded) ? $decoded : (trim($rawAllow) === '' ? [] : preg_split('/[\s,]+/', trim($rawAllow)));
            }
            if (!is_array($rawAllow)) return ['status' => 'error', 'message' => 'The list of secrets must be a list of vault key names.'];
            $allowNew = [];
            foreach ($rawAllow as $n) {
                $n = is_string($n) ? trim($n) : '';
                if ($n === '') continue;
                if (!\AICliAgents\Services\GuardRecordStore::validName($n)) return ['status' => 'error', 'message' => "'" . substr($n, 0, 60) . "' is not a valid vault key name (capital letters, digits and underscores)."];
                $allowNew[$n] = true;
            }
            $allowNew = array_keys($allowNew);
            sort($allowNew, SORT_STRING);
            $sortedBefore = $allowBefore;
            sort($sortedBefore, SORT_STRING);
            if ($sortedBefore === $allowNew) $allowNew = null;
        }
        $clearHelper = ((string)($_POST['clearHelper'] ?? '')) === '1';
        // Keep the person path at its existing point in the save. An agent reaches this only after the strictness preflight.
        if ($clearHelper && !$isAgent) {
            if (!\AICliAgents\Services\GuardRecordStore::clearHelper($id)) return ['status' => 'error', 'message' => 'Could not clear the helper mark of this workspace. Retry in a moment.'];
            \AICliAgents\Services\GuardEventService::recordProtectionChange($id, 'helper', 'helper', 'top-level');
            $clearHelper = false;
        }
        $relayDmMode = null;
        $relayDmChanged = false;
        $relayDmBefore = \AICliAgents\Services\ConfigService::getWorkspaceRelayDmMode($id);
        if (array_key_exists('relayDmMode', $_POST)) {
            $relayDmMode = strtolower(trim((string)$_POST['relayDmMode']));
            if (!in_array($relayDmMode, ['default', 'act', 'data'], true)) return ['status' => 'error', 'message' => 'Direct-message handling must be default, act or data.'];
            $relayDmChanged = $relayDmBefore !== $relayDmMode;
        }
        // A record that still holds the old `guardExempt` is written in the new form even when no value changes.
        $legacy = ($record["guardExempt"] ?? null) !== null;
        // #1009: a helper whose protection record has no folder yet (an upgrade, or a parent that ran in a view) is saved once, so that
        // the save writes the plan from the saved record. The start of such a helper is refused until then.
        $guardRec = \AICliAgents\Services\GuardRecordStore::read($id);
        $needsPlan = \AICliAgents\Services\SpawnService::hasParent($record) && ($guardRec === null || $guardRec["plan"] === null || $guardRec["plan"]["path"] === "");
        if ($needsPlan) $legacy = true;
        $changed = [];
        foreach (\AICliAgents\Services\GuardPolicy::NAMES as $name) {
            if (($before[$name] ?? 'default') !== ($new[$name] ?? 'default')) $changed[] = $name;
        }
        if ($changed === [] && !$legacy && !$relayDmChanged && $allowNew === null) {
            if ($clearHelper) {
                if (!\AICliAgents\Services\GuardRecordStore::clearHelper($id)) return ['status' => 'error', 'message' => 'Could not clear the helper mark of this workspace. Retry in a moment.'];
                \AICliAgents\Services\GuardEventService::recordProtectionChange($id, 'helper', 'helper', 'top-level');
            }
            return ['status' => 'ok', 'protections' => (object)$new, 'relayDmMode' => $relayDmBefore, 'changed' => []];
        }
        $saveDetails = null;
        $saveError = null;
        $saveInput = $isAgent ? $requested : $new;
        if (!\AICliAgents\Services\ConfigService::setWorkspaceProtections($id, $saveInput, $relayDmMode, $isAgent ? $namedKeys : null, $saveDetails, $saveError)) {
            return ['status' => 'error', 'message' => $saveError ?? 'Could not save the protection settings for this workspace. Retry in a moment.'];
        }
        if (is_array($saveDetails)) {
            $before = $saveDetails['before'] ?? $before;
            $new = $saveDetails['protections'] ?? $new;
            $changed = [];
            foreach (\AICliAgents\Services\GuardPolicy::NAMES as $name) {
                if (($before[$name] ?? 'default') !== ($new[$name] ?? 'default')) $changed[] = $name;
            }
        }
        foreach ($changed as $name) {
            \AICliAgents\Services\GuardEventService::recordProtectionChange($id, $name, $before[$name] ?? 'default', $new[$name] ?? 'default');
        }
        if ($clearHelper) {
            if (!\AICliAgents\Services\GuardRecordStore::clearHelper($id)) return ['status' => 'error', 'message' => 'Could not clear the helper mark of this workspace. Retry in a moment.'];
            \AICliAgents\Services\GuardEventService::recordProtectionChange($id, 'helper', 'helper', 'top-level');
        }
        if ($allowNew !== null) {
            $helperNow = \AICliAgents\Services\SpawnService::hasParent(self::workspaceRecordById($id));
            if (!\AICliAgents\Services\GuardRecordStore::setSecretAllow($id, $allowNew, $helperNow)) {
                return ['status' => 'error', 'message' => 'Could not save the list of secrets for this workspace. Retry in a moment.'];
            }
            \AICliAgents\Services\GuardEventService::recordProtectionChange($id, 'secretAllow', $allowBefore === [] ? 'none' : implode(', ', $allowBefore), $allowNew === [] ? 'none' : implode(', ', $allowNew));
            $changed[] = 'secretAllow';
        }
        if ($relayDmChanged) {
            \AICliAgents\Services\GuardEventService::recordProtectionChange($id, 'relay_dm_mode', $relayDmBefore, $relayDmMode);
            $changed[] = 'relayDmMode';
        }
        return ['status' => 'ok', 'protections' => (object)$new, 'relayDmMode' => $relayDmMode ?? $relayDmBefore, 'changed' => $changed];
    }

    /**
     * WORKSPACE_MOVE_BETWEEN_SERVERS.md (#982) slice 5. Read only. What the move dialog needs before it asks a server: the linked
     * boxes it may offer, the server defaults for "Keep the source copy for" and the bandwidth limit, and the server switch.
     * Whether a box gave "Receive moved workspaces" is a setting of the TARGET, so the pre-check on the box answers it.
     */
    private static function moveTargets() {
        $cfg = \AICliAgents\Services\ConfigService::getConfig();
        $targets = [];
        foreach (\AICliAgents\Services\RelayPeerStore::peers() as $p) {
            if (!is_array($p) || (string)($p['state'] ?? '') !== 'linked') continue;
            $host = (string)(parse_url((string)($p['url'] ?? ''), PHP_URL_HOST) ?: '');
            $targets[] = ['id' => (string)$p['id'], 'name' => \AICliAgents\Services\RelayPeerStore::displayName($p), 'boxId' => (string)$p['box_id'],
                'openBase' => $host !== '' ? 'http://' . $host : ''];
        }
        return ['status' => 'ok', 'enabled' => (string)($cfg['move_enabled'] ?? '1') !== '0', 'keepDays' => (int)($cfg['move_keep_days'] ?? 14),
            'bandwidthMbps' => (int)($cfg['move_bandwidth_mbps'] ?? 0), 'targets' => $targets];
    }

    /**
     * SETTINGS_2026_11.md S4, S7, V4: what the rows of the "Rights and protections" dialog need beyond the guard: for each
     * per-workspace override, its label, text, choices, the stored choice and the server value behind "use the server default".
     * Read only.
     */
    private static function getWorkspaceOverrides() {
        $id = trim((string)($_GET['id'] ?? $_POST['id'] ?? ''));
        if ($id === '' || !preg_match('/^[A-Za-z0-9_.-]{1,128}$/D', $id)) {
            return ['status' => 'error', 'message' => 'Workspace id is required'];
        }
        $record = self::workspaceRecordById($id);
        if ($record === null) return ['status' => 'error', 'message' => 'Workspace not found'];
        return ['status' => 'ok', 'rows' => \AICliAgents\Services\WorkspaceOverrides::rows($record)];
    }

    /**
     * SETTINGS_2026_11.md: a person sets the overrides of #1005 for one workspace. The post holds `id` and `overrides`: a JSON
     * object of name => default or a value. It is the whole set: a name that is left out goes back to the server default.
     * This browser action is the only caller of ConfigService::setWorkspaceOverrides(): no MCP tool and no admin-agent.php verb
     * reaches it. Each real change gets one tray record and one ledger event.
     */
    private static function setWorkspaceOverrides() {
        $id = trim((string)($_POST['id'] ?? ''));
        if ($id === '' || !preg_match('/^[A-Za-z0-9_.-]{1,128}$/D', $id)) {
            return ['status' => 'error', 'message' => 'Workspace id is required'];
        }
        $raw = $_POST['overrides'] ?? null;
        if (is_string($raw)) $raw = json_decode($raw, true);
        [$new, $err] = \AICliAgents\Services\WorkspaceOverrides::validate($raw);
        if ($err !== null) return ['status' => 'error', 'message' => $err];
        if (self::workspaceRecordById($id) === null) return ['status' => 'error', 'message' => 'Workspace not found'];
        $before = \AICliAgents\Services\ConfigService::getWorkspaceOverrides($id);
        // WEB_CHAT_VIEW.md wave 2 (#1405): an agent may only make the chat command level stricter (all, then safe, then none).
        if (!self::isHumanActor()) {
            $levelBefore = $before['chatCommandLevel'] ?? 'default';
            $levelAfter = $new['chatCommandLevel'] ?? 'default';
            if ($levelBefore !== $levelAfter) {
                $cfg = \AICliAgents\Services\ConfigService::getConfig();
                $server = \AICliAgents\Services\ChatCommandPolicy::serverLevel($cfg);
                $effBefore = $levelBefore === 'default' ? $server : $levelBefore;
                $effAfter = $levelAfter === 'default' ? $server : $levelAfter;
                if (!\AICliAgents\Services\ChatCommandPolicy::agentMayChange($effBefore, $effAfter)) {
                    return ['status' => 'error', 'message' => 'Only a person can allow more chat commands. An agent can only make the setting stricter.'];
                }
            }
        }
        // WEB_CHAT_HIDE_SECRETS.md R4: an agent may only make the chat hide more.
        if (!self::isHumanActor() && ($before['chatHideSecrets'] ?? 'default') !== ($new['chatHideSecrets'] ?? 'default')) {
            $server = \AICliAgents\Services\ChatSecretPolicy::serverLevel(\AICliAgents\Services\ConfigService::getConfig());
            $was = $before['chatHideSecrets'] ?? 'default';
            $will = $new['chatHideSecrets'] ?? 'default';
            if (!\AICliAgents\Services\ChatSecretPolicy::agentMayChange($was === 'default' ? $server : $was, $will === 'default' ? $server : $will)) {
                return ['status' => 'error', 'message' => 'Only a person can let the chat show more. An agent can only make the setting stricter.'];
            }
        }
        // WEB_CHAT_SEND_WHILE_WORKING.md: an agent may only make "When the agent works" stricter (wait), never looser (now).
        if (!self::isHumanActor()) {
            $sendBefore = $before['chatSendMode'] ?? 'default';
            $sendAfter = $new['chatSendMode'] ?? 'default';
            if ($sendBefore !== $sendAfter) {
                $cfg = \AICliAgents\Services\ConfigService::getConfig();
                $server = (string)($cfg['chat_send_mode'] ?? 'now') === 'wait' ? 'wait' : 'now';
                $effAfter = $sendAfter === 'default' ? $server : $sendAfter;
                if ($effAfter !== 'wait') {
                    return ['status' => 'error', 'message' => 'Only a person can let chat messages go to a working agent. An agent can only make the setting stricter.'];
                }
            }
        }
        // WEB_CHAT_SEND_WHILE_WORKING.md R12: the same for the Relay setting.
        if (!self::isHumanActor()) {
            $relayBefore = $before['relaySendMode'] ?? 'default';
            $relayAfter = $new['relaySendMode'] ?? 'default';
            if ($relayBefore !== $relayAfter) {
                $cfg = \AICliAgents\Services\ConfigService::getConfig();
                $server = (string)($cfg['relay_send_mode'] ?? 'now') === 'wait' ? 'wait' : 'now';
                $effAfter = $relayAfter === 'default' ? $server : $relayAfter;
                if ($effAfter !== 'wait') {
                    return ['status' => 'error', 'message' => 'Only a person can let Relay messages go to a working agent. An agent can only make the setting stricter.'];
                }
            }
            // RELAY_MESSAGE_TEXT.md: the same for the text of a message in the terminal.
            $textBefore = $before['relayMessageText'] ?? 'default';
            $textAfter = $new['relayMessageText'] ?? 'default';
            if ($textBefore !== $textAfter) {
                $effAfter = $textAfter === 'default' ? \AICliAgents\Services\WorkspaceOverrides::serverRelayMessageText(\AICliAgents\Services\ConfigService::getConfig()) : $textAfter;
                if ($effAfter !== 'notice') {
                    return ['status' => 'error', 'message' => 'Only a person can let the text of Relay messages into the terminal. An agent can only make the setting stricter.'];
                }
            }
            // RELAY_NOTICE_TO_ALL.md: the same for the right to send a notice to all.
            $allBefore = $before['relayNotifyAll'] ?? 'default';
            $allAfter = $new['relayNotifyAll'] ?? 'default';
            if ($allBefore !== $allAfter && $allAfter !== 'off') {
                return ['status' => 'error', 'message' => 'Only a person can allow notices to all workspaces. An agent can only make the setting stricter.'];
            }
            // WORK_WHEN_STOPPED.md S2: an agent may only keep its workspace open.
            if (($before['waitingTasks'] ?? 'default') !== ($new['waitingTasks'] ?? 'default') && ($new['waitingTasks'] ?? 'default') !== 'never') {
                return ['status' => 'error', 'message' => 'Only a person can allow a restart for waiting tasks. An agent can only choose Never.'];
            }
            if (($before['chatTheme'] ?? 'default') !== ($new['chatTheme'] ?? 'default')) {
                return ['status' => 'error', 'message' => 'Only a person can change the chat theme.'];
            }
        }
        $changed = [];
        foreach (\AICliAgents\Services\WorkspaceOverrides::names() as $name) {
            if (($before[$name] ?? 'default') !== ($new[$name] ?? 'default')) $changed[] = $name;
        }
        if ($changed === []) return ['status' => 'ok', 'overrides' => (object)$new, 'changed' => []];
        if (!\AICliAgents\Services\ConfigService::setWorkspaceOverrides($id, $new)) {
            return ['status' => 'error', 'message' => 'Could not save the settings for this workspace. Retry in a moment.'];
        }
        foreach ($changed as $name) {
            \AICliAgents\Services\WorkspaceOverrides::recordChange($id, $name, $before[$name] ?? 'default', $new[$name] ?? 'default');
        }
        if (in_array('chatTheme', $changed, true)) self::publishChatThemeChange($id);
        return ['status' => 'ok', 'overrides' => (object)$new, 'changed' => $changed];
    }

    /** WEB_CHAT_THEMES.md R1/R5: read one workspace's effective palette and the available profiles. */
    private static function getChatTheme(): array {
        $id = trim((string)($_GET['id'] ?? $_POST['id'] ?? ''));
        $server = ChatThemesService::normaliseChoice((string)(ConfigService::getConfig()['chat_theme'] ?? 'unraid'));
        $override = 'default';
        if ($id !== '') {
            if (!preg_match('/^[A-Za-z0-9_.-]{1,128}$/D', $id)) return ['status' => 'error', 'message' => 'Workspace id is not valid.'];
            $record = self::workspaceRecordById($id);
            if ($record === null) return ['status' => 'error', 'message' => 'Workspace not found.'];
            $raw = is_array($record['overrides'] ?? null) ? ($record['overrides']['chatTheme'] ?? 'default') : 'default';
            if ($raw !== 'default' && WorkspaceOverrides::valueAllowed('chatTheme', $raw)) $override = (string)$raw;
        }
        $effective = $override === 'default' ? $server : $override;
        return [
            'status' => 'ok',
            'server' => $server,
            'override' => $override,
            'effective' => $effective,
            'profile' => $effective === 'unraid' ? null : ChatThemesService::getProfile($effective),
            'profiles' => ChatThemesService::allProfiles(),
            'uses' => array_map(static fn(array $profile): array => [
                'id' => $profile['id'],
                'name' => $profile['name'],
                'uses' => ChatThemesService::uses($profile['id']),
            ], ChatThemesService::listProfiles()),
        ];
    }

    /** Only a person changes the server or workspace visual setting. A theme is not a protection and needs no confirm step. */
    private static function setChatTheme(): array {
        if (!self::isHumanActor()) return ['status' => 'error', 'message' => 'Only a person can change the chat theme.'];
        $choice = (string)($_POST['theme'] ?? '');
        $scope = (string)($_POST['scope'] ?? '');
        $useServerSetting = $choice === 'default' && $scope === 'workspace';
        if (!$useServerSetting && ChatThemesService::normaliseChoice($choice) !== $choice) {
            return ['status' => 'error', 'message' => 'Choose Follow Unraid or a saved profile.'];
        }
        if ($scope === 'server') {
            $before = (string)(ConfigService::getConfig()['chat_theme'] ?? 'unraid');
            if ($before !== $choice) {
                ConfigService::saveConfig(['chat_theme' => $choice]);
                self::publishChatThemeChange('');
            }
            return ['status' => 'ok', 'theme' => $choice];
        }
        if ($scope !== 'workspace') return ['status' => 'error', 'message' => 'Choose all workspaces or this workspace.'];
        $id = trim((string)($_POST['id'] ?? ''));
        if ($id === '' || !preg_match('/^[A-Za-z0-9_.-]{1,128}$/D', $id)) return ['status' => 'error', 'message' => 'Workspace id is required.'];
        if (self::workspaceRecordById($id) === null) return ['status' => 'error', 'message' => 'Workspace not found.'];
        $before = ConfigService::getWorkspaceOverrides($id);
        $next = $before;
        $hadOverride = array_key_exists('chatTheme', $before);
        $old = (string)($next['chatTheme'] ?? 'default');
        if ($useServerSetting) unset($next['chatTheme']);
        else $next['chatTheme'] = $choice;
        $changed = $useServerSetting ? $hadOverride : $old !== $choice;
        if ($changed) {
            if (!ConfigService::setWorkspaceOverrides($id, $next)) return ['status' => 'error', 'message' => 'Could not save the setting for this workspace. Try again.'];
            WorkspaceOverrides::recordChange($id, 'chatTheme', $old, $choice);
            self::publishChatThemeChange($id);
        }
        return ['status' => 'ok', 'theme' => $choice];
    }

    /** Save one own profile. The server validates every value before it reaches a style. */
    private static function saveChatThemeProfile(): array {
        if (!self::isHumanActor()) return ['status' => 'error', 'message' => 'Only a person can save chat profiles.'];
        $raw = $_POST['colours'] ?? '';
        $colours = is_string($raw) ? json_decode($raw, true) : null;
        if (!is_array($colours)) return ['status' => 'error', 'message' => 'The profile colours are not valid.'];
        $saved = ChatThemesService::saveProfile((string)($_POST['profileId'] ?? ''), (string)($_POST['name'] ?? ''), $colours);
        if (isset($saved['error'])) return ['status' => 'error', 'message' => $saved['error']];
        self::publishChatThemeChange('');
        return ['status' => 'ok', 'profile' => $saved['profile']];
    }

    /** Remove one own profile after its server and workspace choices go back to their defaults. */
    private static function removeChatThemeProfile(): array {
        if (!self::isHumanActor()) return ['status' => 'error', 'message' => 'Only a person can remove chat profiles.'];
        $id = trim((string)($_POST['profileId'] ?? ''));
        $profile = ChatThemesService::getProfile('own:' . $id);
        if ($profile === null) return ['status' => 'error', 'message' => 'The profile was not found. Refresh the page and try again.'];
        $choice = 'own:' . $id;
        if ((string)(ConfigService::getConfig()['chat_theme'] ?? 'unraid') === $choice) {
            ConfigService::saveConfig(['chat_theme' => 'unraid']);
        }
        foreach ((ConfigService::getWorkspaces()['sessions'] ?? []) as $workspace) {
            if (!is_array($workspace)) continue;
            $workspaceId = (string)($workspace['id'] ?? '');
            $overrides = ConfigService::getWorkspaceOverrides($workspaceId);
            if (($overrides['chatTheme'] ?? '') !== $choice) continue;
            unset($overrides['chatTheme']);
            if (!ConfigService::setWorkspaceOverrides($workspaceId, $overrides)) {
                return ['status' => 'error', 'message' => 'The profile is still used by a workspace. It was not removed.'];
            }
        }
        if (!ChatThemesService::removeProfile($id)) return ['status' => 'error', 'message' => 'The profile could not be removed. Try again.'];
        self::publishChatThemeChange('');
        return ['status' => 'ok'];
    }

    /** One signal makes every open chat page read the current saved choice again. */
    private static function publishChatThemeChange(string $workspaceId): void {
        EventBus::publish('chat.theme', [], [
            'workspaceId' => $workspaceId,
            'changedAt' => NchanService::nowMs(),
        ]);
    }

    /**
     * The old single exemption, kept for one release as an alias of setWorkspaceProtections(): `exempt=1` sets the shell
     * guard and the agent tool guard to off, `exempt=0` sets both back to the server default.
     */
    private static function setGuardExempt() {
        $id = trim((string)($_POST['id'] ?? ''));
        if ($id === '' || !preg_match('/^[A-Za-z0-9_.-]{1,128}$/D', $id)) {
            return ['status' => 'error', 'message' => 'Workspace id is required'];
        }
        $on = ((string)($_POST['exempt'] ?? '0')) === '1';
        $over = \AICliAgents\Services\ConfigService::getWorkspaceProtections($id);
        if ($on) { $over['shell'] = 'off'; $over['hooks'] = 'off'; } else { unset($over['shell'], $over['hooks']); }
        $_POST['protections'] = $over;
        $r = self::setWorkspaceProtections();
        if (($r['status'] ?? '') === 'ok') {
            $r['guardExempt'] = $on;
            $r['changed'] = !empty($r['changed']);
        }
        return $r;
    }

    private static function getEnv() {
        $path = $_GET['path'] ?? '';
        if (empty($path)) {
            return ['status' => 'error', 'message' => 'Workspace path is required'];
        }
        // This one REFUSES rather than degrades: an empty env map would read as
        // "nothing is set", and the editor could then save that emptiness over the
        // user's real values. The env editor always knows its agent, so an
        // unresolved agent here is a caller fault worth surfacing.
        $agentId = \AICliAgents\Services\ConfigService::resolveAgentId($_GET['agentId'] ?? null, (string)($_GET['id'] ?? ''), (string)($_GET['path'] ?? ''));
        if ($agentId === '') return \AICliAgents\Services\ConfigService::agentIdUnresolvedError('get_env', (string)($_GET['id'] ?? ''), (string)($_GET['path'] ?? ''));
        $envs = \AICliAgents\Services\ConfigService::getWorkspaceEnvs($path, $agentId);
        return ['status' => 'ok', 'envs' => $envs];
    }

    private static function saveEnv() {
        $path = $_POST['path'] ?? $_GET['path'] ?? '';
        // Never default the agent: this WRITES env vars, and defaulting saved
        // them into a different agent's file where they silently never applied.
        $agentId = \AICliAgents\Services\ConfigService::resolveAgentId($_POST['agentId'] ?? $_GET['agentId'] ?? null, (string)($_POST['id'] ?? $_GET['id'] ?? ''), (string)($_POST['path'] ?? $_GET['path'] ?? ''));
        if ($agentId === '') return \AICliAgents\Services\ConfigService::agentIdUnresolvedError('save_env', (string)($_POST['id'] ?? $_GET['id'] ?? ''), (string)($_POST['path'] ?? $_GET['path'] ?? ''));
        $envs = json_decode($_POST['envs'] ?? $_GET['envs'] ?? '{}', true);
        if (empty($path)) {
            return ['status' => 'error', 'message' => 'Workspace path is required'];
        }
        // D-403: Use the wrapper function which triggers immediate home persistence
        if (!saveWorkspaceEnvs($path, $agentId, $envs)) {
            // #890: a failed save (busy lock, write error) is shown, not reported as saved.
            return ['status' => 'error', 'message' => 'The variables could not be saved: the variable store is busy or could not be written. Retry in a moment.'];
        }
        return ['status' => 'ok'];
    }

    /** Outputs HTML directly for jqueryFileTree (not JSON). */
    public static function rawFiletree() {
        $rawDir = $_POST['dir'] ?? '/mnt/user/';
        $dir = ValidationService::validatePath($rawDir);
        if ($dir === false) {
            echo "<ul class=\"jqueryFileTree\"><li>Access denied</li></ul>";
            return;
        }
        if (!file_exists($dir)) return;
        $scanDir = \AICliAgents\Services\PoolPathService::resolvePoolPath($dir) ?? $dir;
        $listing = self::readDirectoryPage($scanDir, $dir, 1, self::DIRECTORY_PAGE_MAX);
        if (($listing['error'] ?? '') !== '') return;

        echo "<ul class=\"jqueryFileTree\" style=\"display: none;\">";
        if ($dir !== '/') {
            $up = dirname(rtrim($dir, '/')) . '/';
            echo "<li class=\"directory collapsed\"><a href=\"#\" rel=\"" . htmlentities($up) . "\"><i class=\"fa fa-level-up-alt\" style=\"margin-right:8px; opacity:0.6;\"></i>..</a></li>";
        }
        foreach ($listing['items'] as $item) {
            echo "<li class=\"directory collapsed\"><a href=\"#\" rel=\"" . htmlentities($item['path']) . "/\">" . htmlentities($item['name']) . "</a></li>";
        }
        if (!empty($listing['has_more'])) {
            echo '<li class="directory"><span>More folders are available in the paged workspace picker.</span></li>';
        }
        echo "</ul>";
    }

    private const DIRECTORY_PAGE_DEFAULT = 50;
    private const DIRECTORY_PAGE_MAX = 100;
    private const DIRECTORY_PAGE_MAX_NUMBER = 10;
    private const DIRECTORY_SCAN_MAX = 1000;
    private const DIRECTORY_SORT_MODES = ['name-asc', 'name-desc', 'newest', 'oldest'];
    /** The filter starts at this many characters (same rule as ui-build/src/lib/dirListControls.ts). */
    private const DIRECTORY_FILTER_MIN_CHARS = 3;

    private static function listDir() {
        $rawPath = $_GET['path'] ?? '/mnt';
        $page = max(1, min(self::DIRECTORY_PAGE_MAX_NUMBER, (int)($_GET['page'] ?? 1)));
        $limit = max(1, min(self::DIRECTORY_PAGE_MAX, (int)($_GET['limit'] ?? self::DIRECTORY_PAGE_DEFAULT)));
        // Resolve canonical path first (prevent traversal), then choose a safe
        // direct pool scan only for a proven cache-only user share. The logical
        // path is retained in the response and in every child item.
        // A non-text value or a NUL byte makes realpath() throw; refuse both before any filesystem call.
        if (!is_string($rawPath) || ValidationService::containsNulByte($rawPath)) {
            return ['status' => 'error', 'message' => 'Path not found or access denied'];
        }
        $path = realpath($rawPath);
        if ($path === false || !is_dir($path) || !is_readable($path)) {
            return ['status' => 'error', 'message' => 'Path not found or access denied'];
        }
        // #762 (GitHub #31, PR #32 by Joly0): a folder that is not allowed but sits above an
        // allowed base (for example "/") shows only the children that lead to a base. The
        // folder itself is never read. Each entry has "selectable"; false means "open only".
        $sortMode = $_GET['sort'] ?? '';
        $filterText = $_GET['filter'] ?? '';
        $waypoints = self::allowedChildren($path);
        if ($waypoints !== null) {
            $waypoints = self::arrangeWaypoints($waypoints, is_string($sortMode) ? $sortMode : '', is_string($filterText) ? $filterText : '');
            $items = [];
            if ($path !== '/') $items[] = ['name' => '..', 'path' => dirname($path)];
            return [
                'status' => 'ok', 'path' => $path, 'items' => array_merge($items, $waypoints),
                'page' => 1, 'limit' => $limit, 'has_more' => false,
                'next_page' => null, 'truncated' => false, 'selectable' => false,
            ];
        }
        if (ValidationService::validatePath($rawPath) === false) {
            return ['status' => 'error', 'message' => 'Path not found or access denied'];
        }
        $scanPath =\AICliAgents\Services\PoolPathService::resolvePoolPath($path) ?? $path;
        // #474: with a sort, the server filters and sorts the whole folder (up to the
        // scan limit) and then cuts the page. Without a sort, the old paging holds.
        $sort = $_GET['sort'] ?? '';
        $filter = $_GET['filter'] ?? '';
        if (is_string($sort) && in_array($sort, self::DIRECTORY_SORT_MODES, true)) {
            $listing = self::readDirectorySorted($scanPath, $path, $page, $limit, $sort, is_string($filter) ? $filter : '');
        } else {
            $listing = self::readDirectoryPage($scanPath, $path, $page, $limit);
        }
        if (($listing['error'] ?? '') !== '') {
            return ['status' => 'error', 'message' => 'Directory is temporarily unavailable'];
        }
        $items = [];
        if ($path !== '/') $items[] = ['name' => '..', 'path' => dirname($path)];
        $items = array_merge($items, $listing['items']);
        $hasMore = (bool)$listing['has_more'] && $page < self::DIRECTORY_PAGE_MAX_NUMBER;
        $response = [
            'status' => 'ok',
            'path' => $path,
            'items' => $items,
            'page' => $page,
            'limit' => $limit,
            'has_more' => $hasMore,
            'next_page' => $hasMore ? $page + 1 : null,
            'truncated' => !empty($listing['scan_capped']) || ((bool)$listing['has_more'] && !$hasMore),
        ];
        // FILE_VIEWER_SECRET_DROP.md R3: a listing of the secrets directory
        // fixes any loose (e.g. 0775) modes it finds on existing files and
        // reports how many — the files themselves never appear in $items
        // (they are not directories), only the count is surfaced.
        if (\AICliAgents\Services\SecretPaths::isSecretDir($path)) {
            $response['normalised'] = \AICliAgents\Services\SecretPaths::normaliseModes($path);
            // #764: the picker lists folders only, so a secrets folder looked empty and a
            // token file in it could not be opened. Name and size only, never a value.
            $secretTruncated = false;
            $response['secret_files'] = \AICliAgents\Services\SecretPaths::listFiles($path, $secretTruncated);
            $response['secret_files_truncated'] = $secretTruncated;
        }
        return $response;
    }

    /**
     * #762: for a folder that is NOT inside the allow-list but lies above an allowed
     * base, the existing child folders that lead to a base. Returns null when $path is
     * allowed itself (list it normally) or leads to no base, so the caller refuses it
     * as before (/usr, /etc, /var).
     *
     * Names come only from the allow-list. The folder is never scanned, so nothing
     * outside the allow-list is disclosed and a huge folder is never read.
     *
     * @return array<int,array{name:string,path:string,mtime:int,selectable:bool}>|null
     */
    private static function allowedChildren(string $path): ?array {
        if (ValidationService::validatePath($path) !== false) return null;
        $prefix = rtrim($path, '/') . '/';
        $children = [];
        foreach (ValidationService::allowedPathBases() as $base) {
            if (strpos($base, $prefix) !== 0) continue;
            $name = explode('/', substr($base, strlen($prefix)))[0];
            if ($name === '' || isset($children[$name])) continue;
            $full = $prefix . $name;
            if (!is_dir($full) || !is_readable($full)) continue;
            $mtime = @filemtime($full);
            $children[$name] = [
                'name' => $name,
                'path' => $full,
                'mtime' => $mtime === false ? 0 : $mtime,
                'selectable' => ValidationService::validatePath($full) !== false,
            ];
        }
        if (!$children) return null;
        return array_values($children);
    }

    /**
     * #762 with #474: apply the sort and the name filter of the picker to the few
     * waypoint entries. Same rules as readDirectorySorted: natural order without case,
     * the filter starts at DIRECTORY_FILTER_MIN_CHARS characters, and no sort means name
     * ascending.
     *
     * @param array<int,array{name:string,path:string,mtime:int,selectable:bool}> $entries
     * @return array<int,array{name:string,path:string,mtime:int,selectable:bool}>
     */
    private static function arrangeWaypoints(array $entries, string $sort, string $filter): array {
        $needle = trim($filter);
        if ((function_exists('mb_strlen') ? mb_strlen($needle) : strlen($needle)) >= self::DIRECTORY_FILTER_MIN_CHARS) {
            $entries = array_values(array_filter($entries, static function (array $e) use ($needle): bool {
                $hit = function_exists('mb_stripos') ? mb_stripos($e['name'], $needle) : stripos($e['name'], $needle);
                return $hit !== false;
            }));
        }
        $byName = static fn(array $a, array $b): int => strnatcasecmp($a['name'], $b['name']);
        if ($sort === 'name-desc') usort($entries, static fn(array $a, array $b): int => $byName($b, $a));
        elseif ($sort === 'newest') usort($entries, static fn(array $a, array $b): int => ($b['mtime'] <=> $a['mtime']) ?: $byName($a, $b));
        elseif ($sort === 'oldest') usort($entries, static fn(array $a, array $b): int => ($a['mtime'] <=> $b['mtime']) ?: $byName($a, $b));
        else usort($entries, $byName);
        return $entries;
    }

    /**
     * Read at most DIRECTORY_SCAN_MAX directory entries. This deliberately
     * uses readdir rather than scandir: the picker must never materialise an
     * arbitrarily large directory before returning a bounded page.
     *
     * @return array{items:array<int,array{name:string,path:string,mtime:int}>,has_more:bool,scan_capped:bool,error:string}
     */
    private static function readDirectoryPage(string $scanPath, string $logicalPath, int $page, int $limit): array {
        $handle = @opendir($scanPath);
        if ($handle === false) return ['items' => [], 'has_more' => false, 'scan_capped' => false, 'error' => 'open'];
        $skip = ($page - 1) * $limit;
        $matching = 0;
        $scanned = 0;
        $items = [];
        $hasMore = false;
        $scanCapped = false;
        while (($file = readdir($handle)) !== false) {
            if ($file === '.' || $file === '..') continue;
            if (++$scanned > self::DIRECTORY_SCAN_MAX) {
                $hasMore = true;
                $scanCapped = true;
                break;
            }
            $full = rtrim($scanPath, '/') . '/' . $file;
            if (!is_dir($full) || !is_readable($full)) continue;
            if ($matching++ < $skip) continue;
            if (count($items) >= $limit) {
                $hasMore = true;
                break;
            }
            // WORKSPACE_PICKER_LIST_CONTROLS.md R4: the modified time (Unix seconds) lets
            // the picker sort by newest or oldest. A failed stat gives 0.
            $mtime = @filemtime($full);
            $items[] = ['name' => $file, 'path' => rtrim($logicalPath, '/') . '/' . $file, 'mtime' => $mtime === false ? 0 : $mtime];
        }
        closedir($handle);
        return ['items' => $items, 'has_more' => $hasMore, 'scan_capped' => $scanCapped, 'error' => ''];
    }

    /**
     * #474: one page of the whole folder, filtered by name and sorted.
     * It reads at most DIRECTORY_SCAN_MAX entries, like readDirectoryPage.
     * The order is the one the picker shows: natural order, case does not
     * matter. "newest" and "oldest" use the modified time, then the name.
     * The filter keeps names that contain the text. Text shorter than
     * DIRECTORY_FILTER_MIN_CHARS filters nothing.
     *
     * @return array{items:array<int,array{name:string,path:string,mtime:int}>,has_more:bool,scan_capped:bool,error:string}
     */
    private static function readDirectorySorted(string $scanPath, string $logicalPath, int $page, int $limit, string $sort, string $filter): array {
        $handle = @opendir($scanPath);
        if ($handle === false) return ['items' => [], 'has_more' => false, 'scan_capped' => false, 'error' => 'open'];
        $needle = trim($filter);
        $useFilter = (function_exists('mb_strlen') ? mb_strlen($needle) : strlen($needle)) >= self::DIRECTORY_FILTER_MIN_CHARS;
        $names = [];
        $scanned = 0;
        $scanCapped = false;
        while (($file = readdir($handle)) !== false) {
            if ($file === '.' || $file === '..') continue;
            if (++$scanned > self::DIRECTORY_SCAN_MAX) {
                $scanCapped = true;
                break;
            }
            $full = rtrim($scanPath, '/') . '/' . $file;
            if (!is_dir($full) || !is_readable($full)) continue;
            if ($useFilter) {
                $hit = function_exists('mb_stripos') ? mb_stripos($file, $needle) : stripos($file, $needle);
                if ($hit === false) continue;
            }
            $names[] = $file;
        }
        closedir($handle);
        $mtimes = [];
        if ($sort === 'newest' || $sort === 'oldest') {
            foreach ($names as $name) {
                $m = @filemtime(rtrim($scanPath, '/') . '/' . $name);
                $mtimes[$name] = $m === false ? 0 : $m;
            }
        }
        $byName = static fn(string $a, string $b): int => strnatcasecmp($a, $b);
        if ($sort === 'name-desc') usort($names, static fn(string $a, string $b): int => $byName($b, $a));
        elseif ($sort === 'newest') usort($names, static fn(string $a, string $b): int => ($mtimes[$b] <=> $mtimes[$a]) ?: $byName($a, $b));
        elseif ($sort === 'oldest') usort($names, static fn(string $a, string $b): int => ($mtimes[$a] <=> $mtimes[$b]) ?: $byName($a, $b));
        else usort($names, $byName);
        $skip = ($page - 1) * $limit;
        $slice = array_slice($names, $skip, $limit);
        $hasMore = count($names) > $skip + $limit;
        $items = [];
        foreach ($slice as $name) {
            if (!isset($mtimes[$name])) {
                $m = @filemtime(rtrim($scanPath, '/') . '/' . $name);
                $mtimes[$name] = $m === false ? 0 : $m;
            }
            $items[] = ['name' => $name, 'path' => rtrim($logicalPath, '/') . '/' . $name, 'mtime' => $mtimes[$name]];
        }
        return ['items' => $items, 'has_more' => $hasMore, 'scan_capped' => $scanCapped, 'error' => ''];
    }

    /**
     * Create one child directory for the workspace browser.
     *
     * The optional base list is a test seam; production callers use
     * ValidationService's standard filesystem allowlist.
     */
    public static function createDirectory($rawParent, $rawName, ?array $allowedBases = null): array {
        if (!is_string($rawParent) || !is_string($rawName)) {
            return ['status' => 'error', 'message' => 'Folder parent and name must be text.'];
        }

        $parent = ValidationService::validatePath($rawParent, $allowedBases);
        if ($parent === false || !is_dir($parent)) {
            return ['status' => 'error', 'message' => 'Parent folder was not found or is not allowed.'];
        }

        $name = trim($rawName);
        if ($name === '' || $name === '.' || $name === '..' || strlen($name) > 255
            || preg_match('/[\x00-\x1F\x7F\\/\\\\]/', $name)) {
            return ['status' => 'error', 'message' => 'Enter a valid single folder name (maximum 255 bytes).'];
        }

        if (!is_writable($parent)) {
            return ['status' => 'error', 'message' => 'The selected parent folder is not writable.'];
        }

        $destination = rtrim($parent, '/') . '/' . $name;
        if (file_exists($destination) || is_link($destination)) {
            return ['status' => 'error', 'message' => 'A file or folder with that name already exists.'];
        }

        error_clear_last();
        if (!@mkdir($destination, 0777, false)) {
            $phpError = error_get_last();
            $detail = $phpError !== null ? ': ' . $phpError['message'] : '';
            aicli_log("Folder creation failed under $parent$detail", AICLI_LOG_ERROR, 'UtilityHandler');
            return ['status' => 'error', 'message' => 'The folder could not be created. Check the parent folder permissions.'];
        }

        $created = realpath($destination);
        if ($created === false || dirname($created) !== $parent) {
            aicli_log("Folder was created but canonical verification failed under $parent", AICLI_LOG_ERROR, 'UtilityHandler');
            return ['status' => 'error', 'message' => 'The folder was created but could not be verified safely.'];
        }

        aicli_log("Workspace folder created: $created", AICLI_LOG_INFO, 'UtilityHandler');
        return ['status' => 'ok', 'path' => $created];
    }

    /**
     * Roots the folder browser may create a folder under: the browser's own
     * roots (ValidationService) without the flash drive.
     */
    public static function pickerCreateBases(): array {
        return ['/mnt', '/home', '/root', \AICliAgents\Services\SecretPaths::stateRoot()];
    }

    /** Folders that only hold mount points: a folder made here would sit in RAM, not on a disk. */
    private const PICKER_MOUNT_HOLDERS = ['/mnt', '/mnt/disks', '/mnt/remotes', '/mnt/addons', '/mnt/rootshare', '/mnt/user', '/mnt/user0'];

    /**
     * The rules for a new folder's name. '' when the name is good, else the
     * reason in plain words. One path segment, 1-64 characters of letters,
     * digits, space and . _ - + @ , ( ) ; no leading dot unless $allowHidden;
     * no leading dash or space; no trailing dot or space.
     */
    public static function pickerFolderNameError(string $name, bool $allowHidden = false): string {
        if ($name === '') return 'Type a name for the new folder.';
        if (strlen($name) > 64) return 'Use a name of 64 characters or fewer.';
        if ($name === '.' || $name === '..' || strpos($name, '/') !== false || strpos($name, '\\') !== false) {
            return 'Type one folder name, not a path.';
        }
        if ($name[0] === '.' && !$allowHidden) return 'A name that starts with a dot makes a hidden folder. Use another name.';
        if (!preg_match('/^[A-Za-z0-9 ._+@,()-]+$/D', $name)) {
            return 'Use only letters, digits, spaces and . _ - + @ , ( ) in the name.';
        }
        if ($name[0] === '-' || $name[0] === ' ') return 'The name cannot start with a dash or a space.';
        $last = substr($name, -1);
        if ($last === '.' || $last === ' ') return 'The name cannot end with a dot or a space.';
        return '';
    }

    /**
     * HOME_BACKUP.md "2026-09-24 follow-up" — the "New folder" action of the
     * shared folder browser (openPathPicker). Makes ONE folder under a parent
     * inside pickerCreateBases(). A /mnt/user share parent is created on its
     * pool path when the share lives only on a pool (the same rule list_dir and
     * the backup target use); any other /mnt/user or /mnt/user0 parent, and any
     * FUSE parent, is refused, so the browser never writes through the share.
     *
     * @param array|null    $allowedBases test seam (null = pickerCreateBases())
     * @param callable|null $fstype       test seam: fn(string $path): string
     * @param callable|null $poolResolver test seam: fn(string $userPath): ?string
     * @return array{status:string,message?:string,path?:string,resolved?:string}
     */
    public static function createPickerFolder($rawParent, $rawName, bool $allowHidden = false,
                                              ?array $allowedBases = null, ?callable $fstype = null,
                                              ?callable $poolResolver = null): array {
        if (!is_string($rawParent) || !is_string($rawName)) {
            return ['status' => 'error', 'message' => 'The folder and the name must be text.'];
        }
        $nameError = self::pickerFolderNameError($rawName, $allowHidden);
        if ($nameError !== '') return ['status' => 'error', 'message' => $nameError];

        $parent = rtrim($rawParent, '/');
        if ($parent === '' || $rawParent[0] !== '/' || strlen($rawParent) > 4096
            || preg_match('/[\x00-\x1F\x7F]/', $rawParent) || preg_match('#(^|/)\.{1,2}(/|$)#', $parent)
            || strpos($parent, '//') !== false) {
            return ['status' => 'error', 'message' => 'The folder you are in is not a valid path.'];
        }

        // /mnt/user (FUSE): never write through the share. A cache-only share
        // is created on its pool path; everything else is refused.
        $logicalParent = $parent;
        if (preg_match('#^/mnt/user0?(/|$)#', $parent)) {
            $resolver = $poolResolver ?? static fn(string $p): ?string => \AICliAgents\Services\PoolPathService::resolvePoolPath($p);
            $pool = preg_match('#^/mnt/user/[^/]+#', $parent) ? $resolver($parent) : null;
            if ($pool === null || $pool === '') {
                return ['status' => 'error', 'message' => 'A folder cannot be made here: ' . $parent
                    . ' is on a /mnt/user share, which can freeze the server under heavy use. Open the pool or disk path instead (for example /mnt/cache/...).'];
            }
            $parent = rtrim($pool, '/');
        }

        $bases = $allowedBases ?? self::pickerCreateBases();
        $realParent = ValidationService::validatePath($parent, $bases);
        if ($realParent === false || !is_dir($realParent)) {
            return ['status' => 'error', 'message' => 'A folder can only be made inside /mnt, /home or /root, in a folder that exists.'];
        }
        if (in_array($realParent, self::PICKER_MOUNT_HOLDERS, true) || preg_match('#^/mnt/user0?(/|$)#', $realParent)) {
            return ['status' => 'error', 'message' => 'A folder cannot be made directly in ' . $realParent . '. Open a disk, a pool or a share first.'];
        }
        $fs = $fstype !== null ? (string)$fstype($realParent) : \AICliAgents\Services\StorageTargetService::fstypeAt($realParent);
        if ($fs !== '' && stripos($fs, 'fuse') === 0) {
            return ['status' => 'error', 'message' => 'A folder cannot be made here: ' . $realParent . ' is a FUSE share mount. Open the pool or disk path instead.'];
        }
        if (!is_writable($realParent)) {
            return ['status' => 'error', 'message' => 'You cannot write to ' . $realParent . '.'];
        }
        $destination = $realParent . '/' . $rawName;
        if (file_exists($destination) || is_link($destination)) {
            return ['status' => 'error', 'message' => 'A file or folder named "' . $rawName . '" already exists here.'];
        }
        error_clear_last();
        if (!@mkdir($destination, 0777, false)) {
            $phpError = error_get_last();
            aicli_log("Folder browser: could not create $destination" . ($phpError !== null ? ': ' . $phpError['message'] : ''), AICLI_LOG_ERROR, 'UtilityHandler');
            return ['status' => 'error', 'message' => 'The folder could not be made. Check the permissions of ' . $realParent . '.'];
        }
        $created = realpath($destination);
        if ($created === false || dirname($created) !== $realParent) {
            aicli_log("Folder browser: created $destination but could not verify it", AICLI_LOG_ERROR, 'UtilityHandler');
            return ['status' => 'error', 'message' => 'The folder was made but could not be checked safely.'];
        }
        aicli_log("Folder browser: folder created: $created", AICLI_LOG_INFO, 'UtilityHandler');
        $logical = ($logicalParent !== $parent) ? $logicalParent . '/' . $rawName : $created;
        return ['status' => 'ok', 'path' => $logical, 'resolved' => $created];
    }

    /**
     * #40 (docs/specs/TMUX_PATH_LINKS.md): read-only existence check for a
     * terminal path-link candidate. The path rides in the POST body (never the
     * query string → never nginx access logs). validatePath() canonicalises and
     * enforces the allowlisted bases; anything outside them reports exists=false
     * rather than leaking whether the path is real.
     */
    private static function checkPath() {
        // #544: a list form. `paths` is a JSON array of strings; the answer is one
        // boolean per path, in order, and nothing else (no resolved path, no content).
        if (isset($_POST['paths'])) {
            return self::checkPaths($_POST['paths']);
        }
        $rawPath = $_POST['path'] ?? '';
        if (!is_string($rawPath) || $rawPath === '' || strlen($rawPath) > 4096) {
            return ['status' => 'error', 'message' => 'Missing or invalid path'];
        }
        $rawPath = \AICliAgents\Services\UtilityService::expandAgentHome($rawPath);
        $resolved = ValidationService::validateReadPath($rawPath);
        if ($resolved === false) {
            // A REFUSED location is not a missing file, and the caller must be able to
            // say so. Both used to answer exists:false, so the UI reported "File not
            // found: /tmp/x.md" about a file plainly sitting there — sending the
            // operator to hunt for a typo instead of telling them the location is
            // outside the allowlist. The allowlist itself does not move; only the
            // wording does. Spec: docs/specs/TERMINAL_URL_LINKS.md
            return [
                'status' => 'ok',
                'exists' => false,
                'isFile' => false,
                'path'   => '',
                'reason' => 'outside_allowed_bases',
            ];
        }
        $exists = file_exists($resolved);
        return [
            'status' => 'ok',
            'exists' => $exists,
            'isFile' => $exists && is_file($resolved),
            'path'   => $exists ? $resolved : '',
            'reason' => $exists ? '' : 'not_found',
            'readOnly' => $exists && ValidationService::isReadOnlyPath($resolved),
        ];
    }

    /** #544: most paths one batched check_path request may carry. */
    public const CHECK_PATHS_MAX = 50;
    /** #544: longest path one batched check may carry. A longer one answers false. */
    public const CHECK_PATH_MAX_LEN = 4096;

    /**
     * #544 (docs/specs/TMUX_PATH_LINKS.md): batched existence check for the paths
     * on one terminal row. Each answer is true only when the path is inside the
     * allowed folders AND is a regular file. A refused, missing, directory, odd
     * or too-long entry is false. The caller cannot tell these apart.
     *
     * @param mixed $raw the `paths` POST value (JSON array of strings)
     */
    public static function checkPaths($raw) {
        $list = is_string($raw) ? json_decode($raw, true) : null;
        if (!is_array($list) || $list === [] || !array_is_list($list) || count($list) > self::CHECK_PATHS_MAX) {
            return ['status' => 'error', 'message' => 'Missing or invalid paths'];
        }
        $out = [];
        foreach ($list as $p) {
            $ok = false;
            if (is_string($p) && $p !== '' && strlen($p) <= self::CHECK_PATH_MAX_LEN && strpos($p, "\0") === false) {
                $expanded = \AICliAgents\Services\UtilityService::expandAgentHome($p);
                $resolved = ValidationService::validateReadPath($expanded);
                $ok = $resolved !== false && is_file($resolved);
            }
            $out[] = $ok;
        }
        return ['status' => 'ok', 'exists' => $out];
    }

    /**
     * D-405: Save a file from base64-encoded POST data (avoids multipart which hangs on Unraid nginx).
     *
     * docs/specs/FILE_VIEWER_SECRET_DROP.md R3: a save is treated as a SECRET
     * write when the caller sets $secretFlag (the "New secret file" client
     * flow) OR the resolved target directory is itself a secrets path
     * (SecretPaths::isSecretDir) — the second check is defense in depth, so
     * overwriting an existing secret file through the normal editor Save
     * button is covered even without the flag. For a secret write: the
     * directory is created 0700 (never 0777), the "make writable" fallback
     * never loosens it to 0777, and the file is chmod'd 0600 immediately
     * after the atomic write lands.
     *
     * Public + explicit-args so it has the same test seam as
     * createDirectory() above; production callers still just pass the
     * $_POST values (see the `save_file` case in handle()).
     */
    public static function saveFile($rawPath, $rawFilename, $b64data, bool $secretFlag = false, ?int $maxFileBytesOverride = null) {
        aicli_log("[Upload/SaveFile] Received: '$rawFilename' to '$rawPath' (" . strlen((string)$b64data) . " b64 chars)", AICLI_LOG_DEBUG, "UtilityHandler");

        $rawPath = \AICliAgents\Services\UtilityService::expandAgentHome($rawPath);
        $targetPath = ValidationService::validatePath($rawPath);
        // #846: a new file in folders that do not exist yet (the asset tree's "+ Add"); the
        // mkdir below creates them, still inside the allow-list.
        if ($targetPath === false) $targetPath = ValidationService::validateIntendedPath($rawPath);
        $filename = ValidationService::sanitizeFilename($rawFilename);

        if ($targetPath === false) {
            aicli_log("[Upload/SaveFile] REJECTED: Path validation failed for '$rawPath'", AICLI_LOG_ERROR, "UtilityHandler");
            return ['status' => 'error', 'message' => 'Path validation failed: ' . $rawPath];
        }
        if (empty($filename)) {
            aicli_log("[Upload/SaveFile] REJECTED: Empty filename after sanitization", AICLI_LOG_ERROR, "UtilityHandler");
            return ['status' => 'error', 'message' => 'Invalid filename'];
        }
        if (empty($b64data)) {
            aicli_log("[Upload/SaveFile] REJECTED: No file data received", AICLI_LOG_ERROR, "UtilityHandler");
            return ['status' => 'error', 'message' => 'No file data received'];
        }

        if (!\AICliAgents\Services\StorageMountService::isBackingMountAvailable($targetPath)) {
            return ['status' => 'error', 'message' => 'Target storage is not mounted'];
        }

        $data = base64_decode($b64data, true);
        if ($data === false) {
            aicli_log("[Upload/SaveFile] REJECTED: base64_decode failed", AICLI_LOG_ERROR, "UtilityHandler");
            return ['status' => 'error', 'message' => 'Invalid base64 data'];
        }

        $isSecret = $secretFlag || \AICliAgents\Services\SecretPaths::isSecretDir($targetPath);

        if (!is_dir($targetPath)) @mkdir($targetPath, $isSecret ? 0700 : 0777, true);
        // Ensure writable — user share dirs created by root (mode 755) may be
        // unwritable for the nobody:users PHP process. chmod is a best-effort
        // attempt; if the caller is nobody and doesn't own the dir it silently
        // no-ops, but for world-writable shares it works. NEVER for a secrets
        // directory: R3 forbids loosening it to 0777 even when it's not
        // writable by this process — the save simply fails instead.
        if (!$isSecret && !is_writable($targetPath)) @chmod($targetPath, 0777);

        // $targetPath is validated by ValidationService::validatePath (whitelisted
        // bases, rejects ../ and prefix-impersonation). $filename is sanitised by
        // ValidationService::sanitizeFilename. Destination cannot escape the
        // allowlisted bases.
        $dest = rtrim($targetPath, '/') . '/' . $filename;

        // #648: the directory is checked above, the file name is not. A link at the
        // file name must not carry the write outside the allowed places (an agent
        // can plant notes.md -> /etc/shadow, and this process may run as root). A
        // live link is allowed only when its real target passes the same allow-list
        // and is not under /boot. A dangling link is replaced by the atomic write.
        if (is_link($dest)) {
            $real = ValidationService::validatePath($dest);
            if ($real === false || strpos($real, '/boot/') === 0) {
                aicli_log("[Upload/SaveFile] REJECTED: '$dest' is a link that leaves the allowed folders", AICLI_LOG_ERROR, "UtilityHandler");
                return ['status' => 'error', 'message' => 'The file name is a link that points outside the allowed folders.'];
            }
        }

        // #648: whole-file saves obey the same size cap as chunked uploads (0 = no cap).
        $maxFileBytes = $maxFileBytesOverride ?? self::getUploadLimits()['max_file_bytes'];
        if ($maxFileBytes > 0 && strlen($data) > $maxFileBytes) {
            aicli_log("[Upload/SaveFile] REJECTED: " . strlen($data) . " bytes exceed the upload_max_bytes limit ($maxFileBytes bytes)", AICLI_LOG_ERROR, "UtilityHandler");
            return ['status' => 'error', 'message' => 'This file is larger than the configured limit.'];
        }

        // #648: temp file + rename, so a full disk cannot leave a truncated file. The
        // rename makes a new inode, so keep the mode of the file it replaces.
        $oldMode = @fileperms($dest);
        error_clear_last();
        $ok = \AICliAgents\Services\AtomicWriteService::write($dest, $data);
        $bytes = $ok ? strlen($data) : false;
        if ($ok && $oldMode !== false && !$isSecret) @chmod($dest, $oldMode & 07777);
        if ($bytes !== false) {
            if ($isSecret) @chmod($dest, 0600);
            aicli_log("[Upload/SaveFile] Complete: $filename ($bytes bytes) saved to $targetPath", AICLI_LOG_INFO, "UtilityHandler");
            return ['status' => 'ok', 'filename' => $filename, 'bytes' => $bytes];
        }
        $failure = \AICliAgents\Services\AtomicWriteService::lastFailure();
        $errDetail = $failure ? ($failure['stage'] . ': ' . ($failure['warning'] !== '' ? $failure['warning'] : 'failed')) : 'unknown error';
        aicli_log("[Upload/SaveFile] FAILED: Could not write to $dest — $errDetail", AICLI_LOG_ERROR, "UtilityHandler");
        return ['status' => 'error', 'message' => 'Failed to write file to ' . $dest . ' (' . $errDetail . ')'];
    }

    /**
     * #515: URL-safe base64 ('-' '_', no '=' padding, as the browser sends
     * upload data with enc=b64url) back to standard padded base64, for the
     * strict base64_decode of the upload handlers. URL encoding leaves '-' and
     * '_' as they are, so the form is no larger than the base64 text that R3
     * sizes the chunk for.
     */
    public static function fromBase64Url(string $s): string {
        $s = strtr($s, '-_', '+/');
        $pad = strlen($s) % 4;
        return $pad === 0 ? $s : $s . str_repeat('=', 4 - $pad);
    }

    /**
     * #515, as pure data (Forgejo #669): the dispatcher turns the URL-safe base64 of an upload body
     * back into standard base64. It does so for the four upload actions only, and only when the
     * request says enc=b64url. A request without enc is left alone.
     * Returns the fields that changed (name => new value). The caller writes them to $_POST and $_REQUEST.
     *
     * @return array<string,string>
     */
    public static function decodeUploadBody($action, array $post): array {
        if (!is_string($action) || !in_array($action, \AICliAgents\Services\ValidationService::UPLOAD_ACTIONS, true)) return [];
        if (($post['enc'] ?? '') !== 'b64url') return [];
        $changed = [];
        foreach (['filedata', 'data'] as $key) {
            if (isset($post[$key]) && is_string($post[$key])) {
                $changed[$key] = self::fromBase64Url($post[$key]);
            }
        }
        return $changed;
    }

    /**
     * docs/specs/WORKSPACE_UPLOAD_MULTI_CHUNKED.md R3 — the client asks this
     * once per overlay open to size its chunks. `chunk_bytes` is the biggest
     * RAW (pre-base64) chunk that still fits the server's `post_max_size`
     * after base64 inflation (base64 grows data by 4/3) and a 256 KiB margin
     * for the other POST fields, rounded down to a 64 KiB multiple so chunk
     * boundaries stay tidy. `max_file_bytes` is the `upload_max_bytes`
     * plugin setting (0 = no cap).
     *
     * $postMaxSizeIni is a test seam (an ini_get('post_max_size')-shaped
     * string, e.g. '8M') — production callers omit it and the real php.ini
     * value is read. $maxFileBytesOverride is the same kind of seam for the
     * `upload_max_bytes` setting.
     */
    public static function getUploadLimits(?string $postMaxSizeIni = null, ?int $maxFileBytesOverride = null): array {
        $ini = $postMaxSizeIni ?? (string) ini_get('post_max_size');
        $postMaxBytes = self::parseIniBytes($ini);
        if ($postMaxBytes <= 0) {
            // '0' (or unparseable) means PHP places no limit — fall back to a
            // sane chunk size instead of advertising an unbounded/zero chunk.
            $postMaxBytes = 8 * 1024 * 1024;
        }

        $overheadBytes = 262144; // 256 KiB for the other POST fields + multipart-ish overhead
        $rawAvailable = $postMaxBytes - $overheadBytes;
        $chunkBytes = $rawAvailable > 0 ? (int) floor($rawAvailable * 3 / 4) : 65536;
        $chunkBytes = intdiv($chunkBytes, 65536) * 65536;
        if ($chunkBytes < 65536) $chunkBytes = 65536; // never advertise a useless chunk size

        if ($maxFileBytesOverride !== null) {
            $maxFileBytes = max(0, $maxFileBytesOverride);
        } else {
            $config = \AICliAgents\Services\ConfigService::getConfig();
            $raw = $config['upload_max_bytes'] ?? 536870912;
            $maxFileBytes = (is_numeric($raw) && (int)$raw >= 0) ? (int)$raw : 536870912;
        }

        return [
            'status'         => 'ok',
            'post_max_bytes' => $postMaxBytes,
            'chunk_bytes'    => $chunkBytes,
            'max_file_bytes' => $maxFileBytes,
        ];
    }

    /** Parses a php.ini size string ('8M', '512K', '1G', or a plain number) into bytes. */
    private static function parseIniBytes(string $val): int {
        $val = trim($val);
        if ($val === '') return 0;
        $suffix = strtolower(substr($val, -1));
        $num = (float) $val;
        switch ($suffix) {
            case 'g': return (int) ($num * 1024 * 1024 * 1024);
            case 'm': return (int) ($num * 1024 * 1024);
            case 'k': return (int) ($num * 1024);
            default:  return (int) $num;
        }
    }

    /**
     * docs/specs/WORKSPACE_UPLOAD_MULTI_CHUNKED.md R4 — appends one base64
     * chunk to `<dest>.part-<uploadId>`, verifying `chunkIndex` is the next
     * one expected (an `.idx` sidecar holds the last chunk index actually
     * written — never trust the client's own count). Index 0 always resets:
     * it truncates any previous part for this uploadId and sweeps parts
     * older than 1 hour out of the target directory (a client that never
     * came back after chunk 0 must not leak a part file forever) — this
     * script-level sweep is now backed by a supervisor-tick one across every
     * workspace path (activity-sweep.php, REVIEW_2026-09-13_EVENTS_AND_SECURITY.md
     * S6), for a folder that never receives another upload at all. Under a
     * secrets directory the growing part is `chmod 0600` on every chunk, not
     * only at finalize (S9). Each chunk is also refused, and the part
     * removed, once it would grow past the configured `upload_max_bytes`
     * (S6). On the last chunk the part is renamed onto `<dest>` — the same
     * secrets 0600 rule as saveFile() applies. Any failure (bad uploadId
     * shape, chunk out of order, base64 that won't decode, a write that
     * fails, the size cap) removes the in-progress part so a retry starts
     * clean.
     *
     * Public + explicit-args for the same test seam as saveFile() above.
     */
    public static function saveFileChunk($rawPath, $rawFilename, $b64chunk, string $uploadId, int $chunkIndex, int $totalChunks, bool $secretFlag = false): array {
        $logCtx = "UtilityHandler";

        if (!preg_match('/^[0-9a-f]{16}$/iD', $uploadId)) {
            aicli_log("[Upload/Chunk] REJECTED: malformed uploadId", AICLI_LOG_ERROR, $logCtx);
            return ['status' => 'error', 'message' => 'Invalid upload id'];
        }
        if ($totalChunks < 1 || $chunkIndex < 0 || $chunkIndex >= $totalChunks) {
            aicli_log("[Upload/Chunk] REJECTED: chunkIndex $chunkIndex out of range for totalChunks $totalChunks (uploadId $uploadId)", AICLI_LOG_ERROR, $logCtx);
            return ['status' => 'error', 'message' => 'Invalid chunk index'];
        }

        $rawPath = \AICliAgents\Services\UtilityService::expandAgentHome($rawPath);
        $targetPath = ValidationService::validatePath($rawPath);
        $filename = ValidationService::sanitizeFilename($rawFilename);

        if ($targetPath === false) {
            aicli_log("[Upload/Chunk] REJECTED: Path validation failed for '$rawPath'", AICLI_LOG_ERROR, $logCtx);
            return ['status' => 'error', 'message' => 'Path validation failed: ' . $rawPath];
        }
        if (empty($filename)) {
            aicli_log("[Upload/Chunk] REJECTED: Empty filename after sanitization", AICLI_LOG_ERROR, $logCtx);
            return ['status' => 'error', 'message' => 'Invalid filename'];
        }
        if (empty($b64chunk)) {
            aicli_log("[Upload/Chunk] REJECTED: No chunk data received", AICLI_LOG_ERROR, $logCtx);
            return ['status' => 'error', 'message' => 'No chunk data received'];
        }
        if (!\AICliAgents\Services\StorageMountService::isBackingMountAvailable($targetPath)) {
            return ['status' => 'error', 'message' => 'Target storage is not mounted'];
        }

        $isSecret = $secretFlag || \AICliAgents\Services\SecretPaths::isSecretDir($targetPath);
        if (!is_dir($targetPath)) @mkdir($targetPath, $isSecret ? 0700 : 0777, true);
        if (!$isSecret && !is_writable($targetPath)) @chmod($targetPath, 0777);

        $dest = rtrim($targetPath, '/') . '/' . $filename;
        $part = $dest . '.part-' . $uploadId;
        $idxFile = $part . '.idx';

        if ($chunkIndex === 0) {
            self::sweepStaleUploadParts($targetPath);
            aicli_log("[Upload/Chunk] Start: uploadId=$uploadId '$filename' totalChunks=$totalChunks target='$targetPath'", AICLI_LOG_INFO, $logCtx);
        }

        // The one shared writer (UploadChunkWriter): the same order check, size cap and link rules as the chat files. The part sits next to the
        // file here. It is made exclusive, and a growing part is checked before its first byte, so no write follows a link.
        // S6 (REVIEW_2026-09-13_EVENTS_AND_SECURITY.md#S6): the part is refused, and removed, once it would grow past upload_max_bytes.
        // S9: a part under a secrets folder is 0600 from its first byte.
        $result = \AICliAgents\Services\UploadChunkWriter::write(
            null, $targetPath, $filename, $b64chunk, $uploadId, $chunkIndex, $totalChunks,
            self::getUploadLimits()['max_file_bytes'], true, null, true, $isSecret
        );
        if (($result['status'] ?? '') !== 'ok') {
            self::forgetUploadPart($uploadId);
            aicli_log("[Upload/Chunk] REJECTED: " . (string)($result['message'] ?? '') . " (chunk $chunkIndex, uploadId $uploadId)", AICLI_LOG_ERROR, $logCtx);
            return ['status' => 'error', 'message' => (string)($result['message'] ?? 'Failed to write chunk to disk')];
        }
        if ($chunkIndex === 0) self::registerUploadPart($uploadId, $part);
        if (empty($result['complete'])) {
            aicli_log("[Upload/Chunk] Chunk $chunkIndex/$totalChunks written to $part", AICLI_LOG_DEBUG, $logCtx);
            return ['status' => 'ok', 'filename' => $filename, 'complete' => false];
        }
        self::forgetUploadPart($uploadId);
        $finalSize = (int)($result['bytes'] ?? 0);
        aicli_log("[Upload/Chunk] Complete: $filename ($finalSize bytes, $totalChunks chunks) saved to $targetPath", AICLI_LOG_INFO, $logCtx);
        return ['status' => 'ok', 'filename' => $filename, 'bytes' => $finalSize, 'complete' => true];
    }

    /**
     * Part-file index (REVIEW_2026-09-13 S6, as built after the gate found the
     * first version walking every workspace tree on the supervisor tick — a
     * FUSE hazard on /mnt/user and a stall of the supervisor queue). A chunked
     * upload registers its part file here (tmpfs, one small file per
     * uploadId) and forgets it when the part is finalized or removed. The
     * supervisor sweep reads ONLY this index; it never walks a directory.
     * Test seam: $uploadPartsIndexDir.
     */
    public static ?string $uploadPartsIndexDir = null;

    private static function uploadPartsIndexDir(): string {
        return self::$uploadPartsIndexDir ?? \AICliAgents\Services\SecretPaths::stateRoot() . '/upload-parts';
    }

    private static function registerUploadPart(string $uploadId, string $part): void {
        if (!preg_match('/^[0-9a-f]{16}$/D', $uploadId)) return;
        $dir = self::uploadPartsIndexDir();
        if (!is_dir($dir)) @mkdir($dir, 0700, true);
        @file_put_contents("$dir/$uploadId", $part);
    }

    private static function forgetUploadPart(string $uploadId): void {
        if (!preg_match('/^[0-9a-f]{16}$/D', $uploadId)) return;
        @unlink(self::uploadPartsIndexDir() . "/$uploadId");
    }

    /**
     * Removes every registered part file (and its .idx sidecar) whose index
     * entry is older than $ttlSeconds, plus the entry itself. Returns the
     * number of part files removed. Reads only the index directory.
     */
    public static function sweepStaleUploadPartsFromIndex(int $ttlSeconds = 3600, ?int $now = null): int {
        $dir = self::uploadPartsIndexDir();
        if (!is_dir($dir)) return 0;
        $now = $now ?? time();
        $removed = 0;
        foreach ((scandir($dir) ?: []) as $entry) {
            if (!preg_match('/^[0-9a-f]{16}$/D', $entry)) continue;
            $marker = "$dir/$entry";
            $mtime = @filemtime($marker);
            if ($mtime === false || ($now - $mtime) < $ttlSeconds) continue;
            $part = trim((string)@file_get_contents($marker));
            // The recorded path must be this upload's own part file, never anything else.
            if ($part !== '' && substr($part, -22) === '.part-' . $entry && is_file($part)) {
                if (@unlink($part)) $removed++;
                @unlink($part . '.idx');
            }
            @unlink($marker);
        }
        return $removed;
    }

    /**
     * Removes `.part-*` files (and their `.idx` sidecars) older than 1 hour
     * from $dir. Runs on every chunk-0 request so an upload nobody ever
     * finished (browser closed, network dropped before the last chunk)
     * cannot accumulate forever. Errors are best-effort — a sweep that can't
     * read the directory must never block the chunk it was called for.
     */
    private static function sweepStaleUploadParts(string $dir): void {
        $entries = @scandir($dir);
        if ($entries === false) return;
        $cutoff = time() - 3600;
        foreach ($entries as $entry) {
            if (preg_match('/\.part-[0-9a-f]{16}(\.idx)?$/iD', $entry) !== 1) continue;
            $path = rtrim($dir, '/') . '/' . $entry;
            $mtime = @filemtime($path);
            if ($mtime !== false && $mtime < $cutoff) {
                @unlink($path);
                aicli_log("[Upload/Chunk] Swept stale part: $path", AICLI_LOG_DEBUG, "UtilityHandler");
            }
        }
    }

    private static function savePastedImage() {
        $rawPath = $_POST['path'] ?? '';
        $rawFilename = $_POST['filename'] ?? 'pasted_image_' . time() . '.png';
        $data = $_POST['data'] ?? '';
        $targetPath = ValidationService::validatePath($rawPath);
        $filename = ValidationService::sanitizeFilename($rawFilename);
        if (empty($data) || $targetPath === false || empty($filename)) {
            return ['status' => 'error', 'message' => 'Missing image data or invalid path'];
        }
        if (!\AICliAgents\Services\StorageMountService::isBackingMountAvailable($targetPath)) {
            return ['status' => 'error', 'message' => 'Target storage is not mounted'];
        }
        if (!preg_match('/^data:image\/(\w+);base64,/', $data, $type)) {
            return ['status' => 'error', 'message' => 'Invalid image format'];
        }
        $data = substr($data, strpos($data, ',') + 1);
        // base64_decode in non-strict mode returns '' for invalid input (not
        // false), so the empty-string check catches all failure modes.
        $data = base64_decode($data);
        if ($data === '') {
            return ['status' => 'error', 'message' => 'base64_decode failed'];
        }
        if (!is_dir($targetPath)) @mkdir($targetPath, 0755, true);
        // Same protection as saveFile() above: ValidationService::validatePath +
        // sanitizeFilename ran at lines 328-329. Destination can't escape the
        // allowlisted base.
        $dest = rtrim($targetPath, '/') . '/' . $filename;
        // #648: same link rule as saveFile(). A link at the file name must not carry the
        // write outside the allowed folders. The write is temp file + rename.
        if (is_link($dest)) {
            $real = ValidationService::validatePath($dest);
            if ($real === false || strpos($real, '/boot/') === 0) {
                return ['status' => 'error', 'message' => 'The file name is a link that points outside the allowed folders.'];
            }
        }
        if (\AICliAgents\Services\AtomicWriteService::write($dest, $data)) {
            return ['status' => 'ok', 'filename' => $filename];
        }
        return ['status' => 'error', 'message' => 'Failed to save image'];
    }

    private static function isHumanActor(): bool {
        try {
            return (string)(\AICliAgents\Services\EventActor::current()['type'] ?? '') === 'human';
        } catch (\Throwable $e) {
            return false;
        }
    }

}
