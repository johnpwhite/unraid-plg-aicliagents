<?php
/**
 * <module_context>
 *     <name>CodexRemoteHandler</name>
 *     <description>AJAX handler for ChatGPT Remote (Codex) on the Settings page (docs/specs/CODEX_REMOTE_APP.md, #974, #1071, #1072): status, server defaults, workspace visibility and sharing choices, device keys and per-device router limits.</description>
 *     <dependencies>CodexRemoteService</dependencies>
 *     <constraints>Every action is POST only: none is on ValidationService::READ_ACTIONS, so the CSRF token never sits in a URL. No agent tool, MCP verb or admin CLI reaches these actions, and the service refuses an agent actor as well. The private key of a new device is in the answer of codex_remote_add_device only, with a no-store header; it is never logged and never stored.</constraints>
 * </module_context>
 */

namespace AICliAgents\Handlers;

use AICliAgents\Services\CodexRemoteService;

class CodexRemoteHandler {

    public static function actions(): array {
        return ['codex_remote_status', 'codex_remote_add_device', 'codex_remote_remove_device', 'codex_remote_set_defaults',
            'codex_remote_set_device', 'codex_remote_set_device_limits', 'codex_remote_set_workspace', 'codex_remote_set_workspace_share', 'codex_remote_set_workspace_upgrade', 'codex_remote_set_workspace_upgrade_block', 'codex_remote_dismiss_revoked'];
    }

    public static function handle(string $action, string $id): ?array {
        switch ($action) {
            case 'codex_remote_status':           return CodexRemoteService::status();
            case 'codex_remote_add_device':       return self::addDevice();
            case 'codex_remote_remove_device':    return CodexRemoteService::removeDevice(self::text('fingerprint'));
            case 'codex_remote_set_defaults':     return CodexRemoteService::setDefaults(self::defaultsFromPost());
            case 'codex_remote_set_device':
                return CodexRemoteService::setDevice(self::text('fingerprint'), self::text('restrict_mode'), self::text('from_mode'), self::text('from_addr'));
            case 'codex_remote_set_device_limits':
                // Only the fields that the page sent: the card saves one control at a time (#1212).
                $limits = [];
                foreach (['message_bytes', 'buffer_bytes', 'stalled_timeout', 'setup_timeout', 'connections'] as $k) {
                    if (array_key_exists($k, $_POST) && is_string($_POST[$k])) $limits[$k] = self::text($k);
                }
                return CodexRemoteService::setDeviceLimits(self::text('fingerprint'), $limits);
            case 'codex_remote_set_workspace':    return CodexRemoteService::setWorkspaceOverride(self::text('workspace'), self::text('value'));
            case 'codex_remote_set_workspace_share': return CodexRemoteService::setWorkspaceShareOverride(self::text('workspace'), self::text('value'));
            case 'codex_remote_set_workspace_upgrade': return CodexRemoteService::setWorkspaceUpgradeStopOverride(self::text('workspace'), self::text('value'));
            case 'codex_remote_set_workspace_upgrade_block': return CodexRemoteService::setWorkspaceUpgradeBlockOverride(self::text('workspace'), self::text('value'));
            case 'codex_remote_dismiss_revoked':  return CodexRemoteService::dismissRevoked();
            default:                              return null;
        }
    }

    private static function text(string $key): string {
        $v = $_POST[$key] ?? $_GET[$key] ?? '';
        return is_string($v) ? trim($v) : '';
    }

    /** @return array<string,string> only the fields that the page sent */
    private static function defaultsFromPost(): array {
        $out = [];
        // #1028: `enabled` is the server switch of the card; without it here, On from the page was never saved.
        foreach (['enabled', 'show', 'share', 'restrict', 'ip_pin', 'ip_addr', 'conversations', 'max_message_bytes', 'max_buffer_bytes', 'max_connections', 'max_connections_per_device', 'stalled_timeout', 'setup_timeout', 'upgrade_stop', 'upgrade_block_seconds'] as $k) {
            if (array_key_exists($k, $_POST) && is_string($_POST[$k])) $out[$k] = trim($_POST[$k]);
        }
        return $out;
    }

    private static function addDevice(): array {
        $r = CodexRemoteService::addDevice(self::text('label'), (string)($_SERVER['HTTP_USER_AGENT'] ?? ''));
        if (isset($r['private_key']) && !headers_sent()) {
            header('Cache-Control: no-store');
            header('Pragma: no-cache');
        }
        return $r;
    }
}
