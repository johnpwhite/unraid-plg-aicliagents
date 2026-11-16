<?php
/**
 * <module_context>
 *     <name>WorkspaceMoveHistory</name>
 *     <description>docs/specs/WORKSPACE_MOVE_BETWEEN_SERVERS.md, "Chat history" (slices 2+3 joined). The source
 *     and target helpers of the chat-history carry of a move: the pre-check entries (HistoryCarryRegistry), the
 *     answer of the target, the list of workspaces that cannot carry, the extract of every carried workspace into
 *     a per-workspace folder of the package, and the member list that puts those folders into the tar stream.
 *     The adapters themselves are the HistoryCarry classes; the install side is RegistryMoveHistoryStep.</description>
 *     <dependencies>HistoryCarryRegistry, HistoryCarry, AgentRegistry, SecretPaths, PoolPathService, ConfigService</dependencies>
 *     <constraints>The part of workspace X is in `&lt;package folder&gt;/.aicli-move-history/X/` on the source and in
 *     `&lt;staging folder&gt;/.aicli-move-history/X/` on the target; it never goes into the project folder. A part
 *     holds no login file (HistoryCarryGuard). The source home is read only. Test seams: $homeForTests,
 *     $versionForTests.</constraints>
 * </module_context>
 */

namespace AICliAgents\Services;

final class WorkspaceMoveHistory {
    /** Folder name of the parts, in the package folder, in the tar stream and in the staging folder. */
    public const DIR = '.aicli-move-history';

    /** Test seam: callable(string $user): string, the agent home of the plugin user. */
    public static $homeForTests = null;
    /** Test seam: callable(string $agentId): ?string, the installed agent version. */
    public static $versionForTests = null;

    /**
     * The setting "Carry chat history" (config key move_carry_history, default on). Only a person sets it, on
     * Settings; it is in ProtectionChangeRecorder::KEYS and not on the agent allow-list.
     *
     * @param array<string,mixed>|null $config
     */
    public static function carryHistory(?array $config = null): bool {
        if ($config === null) {
            try { $config = ConfigService::getConfig(); } catch (\Throwable $e) { $config = []; }
        }
        return (string)($config['move_carry_history'] ?? '1') !== '0';
    }

    public static function validWorkspaceId(string $id): bool {
        return preg_match('/^[A-Za-z0-9_-]{1,64}$/D', $id) === 1;
    }

    public static function partDir(string $base, string $workspaceId): string {
        return rtrim($base, '/') . '/' . self::DIR . '/' . $workspaceId;
    }

    /** The agent home of the plugin user. */
    public static function home(string $user): string {
        if (self::$homeForTests !== null) return rtrim((string)(self::$homeForTests)($user), '/');
        return SecretPaths::stateRoot() . '/work/' . ($user !== '' ? $user : 'root') . '/home';
    }

    /** The installed version of an agent, or null when unknown. */
    public static function version(string $agentId): ?string {
        if (self::$versionForTests !== null) {
            $v = (self::$versionForTests)($agentId);
            return is_string($v) && $v !== '' ? $v : null;
        }
        try { $v = (string)AgentRegistry::getInstalledVersion($agentId); } catch (\Throwable $e) { $v = ''; }
        return ($v === '' || $v === '0.0.0') ? null : $v;
    }

    /** The conversation id of a workspace record, or '' when it has none. */
    public static function chatId(array $record): string {
        $c = (string)($record['chatSessionId'] ?? '');
        return ($c === '' || $c === '_fresh_') ? '' : $c;
    }

    /** The folder the agent sees as its working folder. @param array<string,mixed> $config */
    public static function launchDir(array $record, array $config): string {
        $l = rtrim((string)($record['launchDir'] ?? ''), '/');
        if ($l !== '') return $l;
        return rtrim(PoolPathService::launchDirectory((string)($record['path'] ?? ''), $config), '/');
    }

    public static function user(array $config): string {
        $u = (string)($config['user'] ?? 'root');
        return $u !== '' ? $u : 'root';
    }

    /**
     * Source side, phase 1: one line for each workspace that has a conversation.
     *
     * @param list<array<string,mixed>> $workspaces
     * @return array<string,array<string,mixed>> workspace id => HistoryCarryRegistry::precheckEntry() + workspace_id
     */
    public static function precheckEntries(array $workspaces): array {
        $out = [];
        foreach ($workspaces as $w) {
            $id = (string)($w['id'] ?? '');
            if ($id === '' || self::chatId($w) === '') continue;
            $agent = (string)($w['agentId'] ?? '');
            $out[$id] = HistoryCarryRegistry::precheckEntry($agent, self::version($agent)) + ['workspace_id' => $id];
        }
        return $out;
    }

    /**
     * Target side, phase 1: the answer for each entry (HistoryCarryRegistry::compare with the version here).
     * When the setting is off here, nothing carries.
     *
     * @param array<string,mixed> $entries
     * @return array<string,array{state:string,reason:string,target_version:?string}>
     */
    public static function targetAnswer(array $entries, ?array $config = null): array {
        $on = self::carryHistory($config);
        $out = [];
        foreach (array_slice($entries, 0, 100, true) as $id => $e) {
            $id = (string)$id;
            if (!self::validWorkspaceId($id) || !is_array($e)) continue;
            $agent = (string)($e['agent_id'] ?? '');
            if (preg_match('/^[a-z0-9._-]{1,40}$/D', $agent) !== 1) continue;
            $tv = self::version($agent);
            if (!$on) {
                $out[$id] = ['state' => 'not_carried', 'reason' => 'This server does not carry chat history (setting off).', 'target_version' => $tv];
                continue;
            }
            $out[$id] = HistoryCarryRegistry::compare($e, $tv) + ['target_version' => $tv];
        }
        return $out;
    }

    /**
     * Source side: which workspaces carry and which cannot.
     *
     * @param list<array<string,mixed>> $workspaces
     * @param array<string,array<string,mixed>> $entries from precheckEntries()
     * @param array<string,mixed> $answer the `history` answer of the target
     * @return array{carry:list<string>,blocked:list<array{workspace_id:string,name:string,agent_id:string,state:string,reason:string}>}
     */
    public static function evaluate(array $workspaces, array $entries, array $answer): array {
        $names = [];
        foreach ($workspaces as $w) $names[(string)($w['id'] ?? '')] = (string)($w['name'] ?? '');
        $carry = [];
        $blocked = [];
        foreach ($entries as $id => $e) {
            $a = is_array($answer[$id] ?? null) ? $answer[$id] : ['state' => 'not_carried', 'reason' => 'The target gave no answer for this workspace.'];
            if (($a['state'] ?? '') === 'carried') { $carry[] = (string)$id; continue; }
            $blocked[] = ['workspace_id' => (string)$id, 'name' => $names[$id] ?? '', 'agent_id' => (string)($e['agent_id'] ?? ''),
                'state' => (string)($a['state'] ?? 'not_carried'), 'reason' => (string)($a['reason'] ?? '')];
        }
        return ['carry' => $carry, 'blocked' => $blocked];
    }

    /**
     * Source side, phase 3: extract the part of each carried workspace into `$packageDir/.aicli-move-history/<id>/`.
     * Nothing is changed in the source home. A part that carries nothing is removed again.
     *
     * @param list<array<string,mixed>> $workspaces
     * @param list<string> $carryIds
     * @param array<string,mixed> $config
     * @return array{extracted:list<array{old_id:string,agent_id:string}>,failed:list<array{old_id:string,agent_id:string,error:string}>}
     */
    public static function extractAll(string $packageDir, array $workspaces, array $carryIds, array $config): array {
        $home = self::home(self::user($config));
        $out = ['extracted' => [], 'failed' => []];
        foreach ($workspaces as $w) {
            $id = (string)($w['id'] ?? '');
            if (!in_array($id, $carryIds, true) || !self::validWorkspaceId($id)) continue;
            $agent = (string)($w['agentId'] ?? '');
            $adapter = HistoryCarryRegistry::forAgent($agent);
            $part = self::partDir($packageDir, $id);
            self::rmrf($part);
            if ($adapter === null || !@mkdir($part, 0700, true)) { $out['failed'][] = ['old_id' => $id, 'agent_id' => $agent, 'error' => 'no_adapter_or_folder']; continue; }
            try {
                $r = $adapter->extract([
                    'home' => $home, 'agentId' => $agent, 'sessionId' => self::chatId($w), 'workspacePath' => (string)($w['path'] ?? ''),
                    'launchDir' => self::launchDir($w, $config), 'user' => self::user($config), 'agentVersion' => self::version($agent), 'stageDir' => $part,
                ]);
            } catch (\Throwable $e) {
                $r = ['ok' => false, 'error' => 'extract_threw'];
            }
            if (empty($r['ok'])) { self::rmrf($part); $out['failed'][] = ['old_id' => $id, 'agent_id' => $agent, 'error' => (string)($r['error'] ?? 'extract_failed')]; continue; }
            if (empty($r['carried'])) { self::rmrf($part); continue; }   // nothing to carry (no conversation yet)
            $out['extracted'][] = ['old_id' => $id, 'agent_id' => $agent];
        }
        return $out;
    }

    /**
     * The tar member list (NUL separated, relative to the package folder) of every part: folders and files.
     * Empty string when there is no part.
     */
    public static function memberList(string $packageDir): string {
        $base = rtrim($packageDir, '/') . '/' . self::DIR;
        if (!is_dir($base)) return '';
        $list = '';
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($base, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::SELF_FIRST);
        /** @var \SplFileInfo $f */
        foreach ($it as $f) {
            if ($f->isLink()) continue;
            $list .= self::DIR . '/' . ltrim(substr($f->getPathname(), strlen($base)), '/') . "\0";
        }
        return $list === '' ? '' : self::DIR . "\0" . $list;
    }

    public static function rmrf(string $p): void {
        if (is_link($p) || is_file($p)) { @unlink($p); return; }
        if (!is_dir($p)) return;
        foreach (scandir($p) ?: [] as $n) if ($n !== '.' && $n !== '..') self::rmrf($p . '/' . $n);
        @rmdir($p);
    }
}
