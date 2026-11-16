<?php
/**
 * <module_context>
 *     <name>WorkspaceMoveNoQuiesce</name>
 *     <description>Slice 1 stub of WorkspaceMoveQuiesceHook (docs/specs/WORKSPACE_MOVE_BETWEEN_SERVERS.md).
 *     It stops nothing. A real move needs the real hook, so WorkspaceMoveService refuses a live move
 *     while this stub is the active hook, unless the caller says the workspaces are already stopped.</description>
 *     <dependencies>WorkspaceMoveQuiesceHook</dependencies>
 *     <constraints>No side effect.</constraints>
 * </module_context>
 */

namespace AICliAgents\Services;

final class WorkspaceMoveNoQuiesce implements WorkspaceMoveQuiesceHook {
    public function quiesce(array $workspaceIds): array { return ['ok' => true, 'stopped' => []]; }
    public function restart(array $stoppedIds): array { return ['ok' => true, 'started' => []]; }
}
