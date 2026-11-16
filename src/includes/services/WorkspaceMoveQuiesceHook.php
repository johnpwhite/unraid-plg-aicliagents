<?php
/**
 * <module_context>
 *     <name>WorkspaceMoveQuiesceHook</name>
 *     <description>docs/specs/WORKSPACE_MOVE_BETWEEN_SERVERS.md, phase 2 "Quiesce". The move calls this
 *     interface to stop the agents of the move at a stable point (the clean hand-over of #976) and to
 *     start them again when the move fails before the target confirms. Slice 1 has only the stub
 *     WorkspaceMoveNoQuiesce; the real hook is built in a later slice.</description>
 *     <dependencies>none</dependencies>
 *     <constraints>quiesce() must stop children first, then the parent. restart() must bring back exactly
 *     what quiesce() stopped. Neither may throw for an agent that is already stopped.</constraints>
 * </module_context>
 */

namespace AICliAgents\Services;

interface WorkspaceMoveQuiesceHook {
    /**
     * Stop the workspaces (children first). Returns {ok, stopped:[ids], error?}.
     *
     * @param list<string> $workspaceIds children first, parent last
     * @return array{ok:bool,stopped:list<string>,error?:string}
     */
    public function quiesce(array $workspaceIds): array;

    /**
     * Start again what quiesce() stopped. Returns {ok, started:[ids]}.
     *
     * @param list<string> $stoppedIds
     * @return array{ok:bool,started:list<string>}
     */
    public function restart(array $stoppedIds): array;
}
