<?php
/**
 * <module_context>
 *     <name>SecretRequestHandler</name>
 *     <description>AJAX handler for the secret request (docs/specs/SECRET_REQUEST.md, #1284): secret_request_get,
 *     secret_request_fill, secret_request_decline, secret_request_remove, secret_request_keep, secret_howto_get,
 *     secret_usable_set (the switch "Agent may use this now") and secret_request_use_saved. Every
 *     action is a POST with the CSRF token (AICliAjax); the value of a secret travels in the POST body only.</description>
 *     <dependencies>SecretRequestService, EventActor</dependencies>
 *     <constraints>A person only: SecretRequestService refuses an agent actor, and no agent tool, MCP verb or admin CLI
 *     reaches these actions. No answer holds a secret value. The handler never logs the value.</constraints>
 * </module_context>
 */

namespace AICliAgents\Handlers;

use AICliAgents\Services\SecretRequestService;

class SecretRequestHandler {

    public static function actions(): array {
        return ['secret_request_get', 'secret_request_fill', 'secret_request_decline', 'secret_request_remove', 'secret_request_keep', 'secret_howto_get', 'secret_usable_set', 'secret_request_use_saved'];
    }

    public static function handle(string $action, string $id): ?array {
        switch ($action) {
            case 'secret_request_get':     return SecretRequestService::view(self::text('request_id'));
            case 'secret_request_fill':    return SecretRequestService::fill(self::text('request_id'), self::raw('value'), self::text('workspace_id'), self::text('name'));
            case 'secret_request_decline': return SecretRequestService::decline(self::text('request_id'));
            case 'secret_request_remove':  return SecretRequestService::confirmRemove(self::text('request_id'));
            case 'secret_request_keep':    return SecretRequestService::keep(self::text('request_id'));
            case 'secret_howto_get':       return SecretRequestService::howToView(self::text('workspace_id'));
            case 'secret_usable_set':      return SecretRequestService::setUsable(self::text('workspace_id'), self::text('name'), self::text('on') === '1');
            case 'secret_request_use_saved': return SecretRequestService::useSaved(self::text('request_id'));
            default: return null;
        }
    }

    private static function text(string $key): string {
        $v = $_POST[$key] ?? '';
        return is_string($v) ? trim($v) : '';
    }

    /** The value of a secret: kept as typed (a space can be part of it), read from the POST body only. */
    private static function raw(string $key): string {
        $v = $_POST[$key] ?? '';
        return is_string($v) ? $v : '';
    }
}
