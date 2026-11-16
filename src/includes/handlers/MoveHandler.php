<?php
/**
 * <module_context>
 *     <name>MoveHandler</name>
 *     <description>AJAX handler for "Move a workspace to another server" (docs/specs/WORKSPACE_MOVE_BETWEEN_SERVERS.md, #982, "Slice 4 API"):
 *     move_precheck, move_start, move_rollback (POST only) and move_status (a read, on ValidationService::READ_ACTIONS).</description>
 *     <dependencies>WorkspaceMoveService, WorkspaceMoveRetire, WorkspaceMoveProgress, ValidationService</dependencies>
 *     <constraints>A person only: the service refuses an agent actor, and no agent tool, MCP verb or admin CLI reaches these
 *     actions. The answers hold no secret value, no key and no log text.</constraints>
 * </module_context>
 */

namespace AICliAgents\Handlers;

use AICliAgents\Services\WorkspaceMoveProgress;
use AICliAgents\Services\WorkspaceMoveRetire;
use AICliAgents\Services\WorkspaceMoveService;

class MoveHandler {

    public static function actions(): array {
        return ['move_precheck', 'move_start', 'move_status', 'move_rollback'];
    }

    public static function handle(string $action, string $id): ?array {
        switch ($action) {
            case 'move_precheck':
                return WorkspaceMoveService::precheck(self::text('peer_id'), self::text('workspace_id'), ['target_folder' => self::text('target_folder')]);
            case 'move_start':
                if (self::refused()) return self::refusal();
                return WorkspaceMoveService::launchMove(self::text('peer_id'), self::text('workspace_id'), [
                    'target_folder' => self::text('target_folder'),
                    'keep_days' => self::text('keep_days') !== '' ? self::text('keep_days') : null,
                    'allow_without_history' => self::text('allow_without_history') === '1',
                    'carry_secrets' => self::text('carry_secrets') !== '0',
                ]);
            case 'move_status': return self::status();
            case 'move_rollback':
                if (self::refused()) return self::refusal();
                return WorkspaceMoveRetire::launchRollback(self::text('move_id'));
            default: return null;
        }
    }

    private static function refused(): bool {
        try { return (string)(\AICliAgents\Services\EventActor::current()['type'] ?? '') === 'agent'; } catch (\Throwable $e) { return false; }
    }

    private static function refusal(): array {
        return ['status' => 'error', 'error' => 'agent_cannot_start_move', 'message' => 'Only a person starts, or rolls back, a move.'];
    }

    /** @return array<string,mixed> */
    private static function status(): array {
        $moveId = self::text('move_id'); $ws = self::text('workspace_id');
        if ($moveId !== '') {
            $s = WorkspaceMoveService::readState($moveId);
            return $s === null ? ['status' => 'error', 'error' => 'unknown_move', 'message' => 'This move is not known on this server.'] : ['status' => 'ok', 'move' => WorkspaceMoveProgress::view($s)];
        }
        $all = WorkspaceMoveService::listStates();
        if ($ws !== '') {
            foreach ($all as $s) if (in_array($ws, (array)($s['workspace_ids'] ?? []), true) || in_array($ws, array_values((array)($s['install']['ids'] ?? [])), true)) return ['status' => 'ok', 'move' => WorkspaceMoveProgress::view($s)];
            return ['status' => 'error', 'error' => 'unknown_move', 'message' => 'This workspace has no move.'];
        }
        return ['status' => 'ok', 'moves' => array_map([WorkspaceMoveProgress::class, 'view'], array_slice($all, 0, 20))];
    }

    private static function text(string $key): string {
        $v = $_POST[$key] ?? $_GET[$key] ?? '';
        return is_string($v) ? trim($v) : '';
    }
}
