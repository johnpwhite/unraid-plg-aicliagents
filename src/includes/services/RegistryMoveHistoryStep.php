<?php
/**
 * <module_context>
 *     <name>RegistryMoveHistoryStep</name>
 *     <description>docs/specs/WORKSPACE_MOVE_BETWEEN_SERVERS.md, "Chat history" (slices 2+3 joined). The install
 *     side of the chat-history carry. For one moved workspace it finds the adapter of the agent in
 *     HistoryCarryRegistry, builds the target context (the home of the plugin user, the new launch folder, the
 *     part folder in the staging folder), checks the part against its checksums, calls the adapter's place() with
 *     the path map, writes the resume records of the new workspace id (session_&lt;new id&gt;.json and the folder
 *     pointer, owner = the new id) through ConfigService::saveResumeId, and answers record_patch
 *     {chatSessionId}. undo() removes the placed files and rows (adapter remove()) and the resume records.</description>
 *     <dependencies>MoveHistoryStep, HistoryCarryRegistry, HistoryCarry, WorkspaceMoveHistory, ConfigService, WorkspaceMovePathMap</dependencies>
 *     <constraints>The ONLY code that writes the resume records of a moved workspace. A workspace without a
 *     conversation, or without a part in the package, is a no-op (ok, nothing placed). A part with a wrong checksum
 *     fails the install. Test seams: $saveResume, $clearResume, $configForTests.</constraints>
 * </module_context>
 */

namespace AICliAgents\Services;

final class RegistryMoveHistoryStep implements MoveHistoryStep {
    /** Test seam: callable(string $path, string $agentId, string $chatId, string $newId): bool. */
    public static $saveResume = null;
    /** Test seam: callable(string $path, string $agentId, string $newId): void. */
    public static $clearResume = null;
    /** Test seam: replaces the plugin config. */
    public static ?array $configForTests = null;

    /** @var array<string,array{ctx:array<string,mixed>,agent:string,path:string,resume:bool}> placed items by token */
    private array $items = [];

    public function place(array $ctx): array {
        $oldId = (string)($ctx['old_id'] ?? '');
        $newId = (string)($ctx['new_id'] ?? '');
        $agent = (string)($ctx['agent_id'] ?? '');
        $oldRec = (array)($ctx['old_record'] ?? []);
        $newRec = (array)($ctx['new_record'] ?? []);
        if (WorkspaceMoveHistory::chatId($oldRec) === '') return ['ok' => true, 'placed' => [], 'note' => 'no_conversation'];
        if (!WorkspaceMoveHistory::validWorkspaceId($oldId) || $newId === '') return ['ok' => false, 'error' => 'bad_workspace_id'];
        $part = WorkspaceMoveHistory::partDir((string)($ctx['staging_dir'] ?? ''), $oldId);
        if (!is_file($part . '/meta.json')) return ['ok' => true, 'placed' => [], 'note' => 'history_not_in_package'];
        $adapter = HistoryCarryRegistry::forAgent($agent);
        if ($adapter === null) return ['ok' => true, 'placed' => [], 'note' => 'no_adapter'];
        $bad = self::checkPart($part);
        if ($bad !== null) return ['ok' => false, 'error' => 'history_part_corrupt:' . $bad];

        $config = self::$configForTests ?? (function_exists('getAICliConfig') ? getAICliConfig() : []);
        $config = is_array($config) ? $config : [];
        $path = (string)($newRec['path'] ?? '');
        $tctx = [
            'home' => WorkspaceMoveHistory::home(WorkspaceMoveHistory::user($config)),
            'agentId' => $agent, 'sessionId' => WorkspaceMoveHistory::chatId($oldRec),
            'workspacePath' => $path, 'launchDir' => WorkspaceMoveHistory::launchDir($newRec, $config),
            'user' => WorkspaceMoveHistory::user($config), 'agentVersion' => WorkspaceMoveHistory::version($agent), 'stageDir' => $part,
        ];
        $map = $ctx['path_map'] ?? null;
        if (!$map instanceof WorkspaceMovePathMap) $map = new WorkspaceMovePathMap();
        try {
            $r = $adapter->place($tctx, $map);
        } catch (\Throwable $e) {
            $adapter->remove($tctx);
            return ['ok' => false, 'error' => 'place_threw'];
        }
        if (empty($r['ok'])) {
            $adapter->remove($tctx);   // a part of the files may be down
            return ['ok' => false, 'error' => (string)($r['error'] ?? 'place_failed')];
        }
        if (empty($r['placed']) || (string)($r['chat_id'] ?? '') === '') return ['ok' => true, 'placed' => [], 'note' => 'nothing_placed'];

        $chat = (string)$r['chat_id'];
        $token = 'history:' . $newId;
        $this->items[$token] = ['ctx' => $tctx, 'agent' => $agent, 'path' => $path, 'resume' => false];
        $saved = self::$saveResume !== null
            ? (bool)(self::$saveResume)($path, $agent, $chat, $newId)
            : (bool)ConfigService::saveResumeId($path, $agent, $chat, $newId);
        if (!$saved) {
            $this->undo([$token]);
            return ['ok' => false, 'error' => 'resume_not_written'];
        }
        $this->items[$token]['resume'] = true;
        // Keep the exact file written now: the undo removes this path even if the state folder moves meanwhile.
        $this->items[$token]['sessionFile'] = ConfigService::sessionResumeFile($newId);
        $note = $adapter->verify($tctx) ? 'history_carried' : 'history_placed_not_verified';
        return ['ok' => true, 'placed' => [$token], 'record_patch' => ['chatSessionId' => $chat], 'note' => $note];
    }

    public function undo(array $placed): void {
        foreach ($placed as $token) {
            $it = $this->items[(string)$token] ?? null;
            if ($it === null) continue;
            try {
                $adapter = HistoryCarryRegistry::forAgent($it['agent']);
                if ($adapter !== null) $adapter->remove($it['ctx']);
                if ($it['resume']) {
                    $newId = substr((string)$token, strlen('history:'));
                    if (self::$clearResume !== null) (self::$clearResume)($it['path'], $it['agent'], $newId);
                    else ConfigService::clearResumeId($it['path'], $it['agent'], $newId);
                    if (!empty($it['sessionFile']) && is_file($it['sessionFile'])) @unlink($it['sessionFile']);
                }
            } catch (\Throwable $e) {
                // best effort
            }
            unset($this->items[(string)$token]);
        }
    }

    /** Check each file of the part against meta.json (size and SHA-256). Null when all match, else the file. */
    private static function checkPart(string $part): ?string {
        $meta = json_decode((string)@file_get_contents($part . '/meta.json'), true);
        if (!is_array($meta)) return 'meta';
        foreach ((array)($meta['files'] ?? []) as $f) {
            $rel = (string)($f['rel'] ?? '');
            if ($rel === '' || $rel[0] === '/' || preg_match('#(^|/)\.\.(/|$)#', $rel)) return 'bad_path';
            $file = $part . '/' . $rel;
            if (is_link($file) || !is_file($file)) return $rel;
            if ((int)@filesize($file) !== (int)($f['size'] ?? -1) || !hash_equals((string)($f['sha256'] ?? ''), (string)hash_file('sha256', $file))) return $rel;
        }
        return null;
    }
}
