<?php
/**
 * <module_context>
 *     <name>HistoryCarry</name>
 *     <description>docs/specs/WORKSPACE_MOVE_BETWEEN_SERVERS.md, "Chat history" (R4, R5). One adapter for each
 *     agent kind carries the conversation of one moved workspace in three steps. extract() runs on the
 *     source and writes a package part. place() runs on the target and puts the part into the target home,
 *     with every path rewritten. verify() runs on the target and checks that the agent can find the
 *     conversation.</description>
 *     <dependencies>WorkspaceMovePathMap</dependencies>
 *     <constraints>A context is a plain array so no adapter reads the live config. Keys: home (the agent
 *     home folder, required), agentId, sessionId (the chat id of the workspace; empty or `_fresh_` = no
 *     conversation), workspacePath, launchDir (the folder the agent sees as its working folder), user,
 *     agentVersion (installed version on this side, or null), stageDir (extract: an empty folder the part
 *     is written to; place: the folder that holds the received part). An adapter never copies a
 *     credential file or a credential table (HistoryCarryGuard).</constraints>
 * </module_context>
 */

namespace AICliAgents\Services;

interface HistoryCarry {
    /** The registered agent id this adapter serves. */
    public function agentId(): string;

    /**
     * The carry decision. `carry`: yes. `partial`: carried with a limit named in `reason`. `none`: not
     * carried. `needs_same_version`: a SQLite-backed agent; the target must run the source version. `moves_data`: false when extract() copies nothing (unverified layout, no SQLite support).
     *
     * @return array{carry:string,reason:string,needs_same_version:bool,moves_data:bool}
     */
    public function decision(): array;

    /**
     * Source side. Write the part into $sourceContext['stageDir'] and return its description.
     * Nothing is changed in the source home.
     *
     * @param array<string,mixed> $sourceContext
     * @return array{ok:bool,carried:bool,agent_id:string,session_id:string,agent_version:?string,files:list<array{rel:string,size:int,sha256:string}>,notes:list<string>,error?:string,reason?:string}
     *         `files` lists the files of the part, relative to stageDir. Other keys are adapter data that
     *         place() reads back (the part meta); the whole array is also stored as stageDir/meta.json.
     */
    public function extract(array $sourceContext): array;

    /**
     * Target side. Put the part of $targetContext['stageDir'] into the target home. Every old path is
     * rewritten with $pathMap (plus source launch folder to target launch folder).
     *
     * @param array<string,mixed> $targetContext
     * @return array{ok:bool,placed:bool,chat_id:string,notes:list<string>,error?:string}
     *         `chat_id` is the id the workspace record and the resume records must hold.
     */
    public function place(array $targetContext, WorkspaceMovePathMap $pathMap): array;

    /**
     * Target side. Does the agent store hold the conversation for the target folder? Reads only.
     *
     * @param array<string,mixed> $targetContext needs home, sessionId, launchDir (and user for OpenCode)
     */
    public function verify(array $targetContext): bool;

    /**
     * Target side. Undo place(): remove the files and rows that place() wrote for this conversation (a later
     * install step failed). Best effort, never throws, a repeat is harmless. Reads stageDir/placed.json that
     * place() wrote, and removes only the paths and rows named there or derived from the part. Never removes
     * a file that place() did not write.
     *
     * @param array<string,mixed> $targetContext needs home and stageDir (and the keys place() used)
     */
    public function remove(array $targetContext): void;
}
