<?php
/**
 * <module_context>
 *     <name>MoveHistoryStep</name>
 *     <description>docs/specs/WORKSPACE_MOVE_BETWEEN_SERVERS.md (#982), "Chat history": the call point of the
 *     install phase for the chat history of one moved workspace. Slice 2 defines this interface and the no-op
 *     default NoMoveHistoryStep. Slice 3 gives each agent kind a real adapter and returns it from
 *     WorkspaceMoveInstall::historyStep().</description>
 *     <dependencies>WorkspaceMovePathMap</dependencies>
 *     <constraints>place() runs AFTER the new workspace record exists. It is the ONLY code that writes resume
 *     records (session_&lt;new id&gt;.json, folder pointer) and the conversation id of a moved workspace. It must
 *     record every file or row it placed in `placed`, so that undo() can remove exactly those if a later step
 *     fails. It never copies a login or token file.</constraints>
 * </module_context>
 */

namespace AICliAgents\Services;

interface MoveHistoryStep {
    /**
     * Place the history of one moved workspace on the target.
     *
     * $ctx keys: move_id, old_id, new_id, agent_id, old_record (the source record, with its chatSessionId),
     * new_record (the target record, paths rewritten), staging_dir, install_dir (the real folder on the target),
     * path_map (WorkspaceMovePathMap).
     *
     * Answer: {ok:bool, error?:string, placed?:list<string>, record_patch?:array, note?:string}.
     * `record_patch` is merged into the new record by the installer (for example chatSessionId).
     *
     * @param array<string,mixed> $ctx
     * @return array<string,mixed>
     */
    public function place(array $ctx): array;

    /**
     * Remove what place() put down. $placed is the list place() returned. Best effort, never throws.
     *
     * @param list<string> $placed
     */
    public function undo(array $placed): void;
}
