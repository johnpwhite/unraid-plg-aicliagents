<?php
/**
 * <module_context>
 *     <name>ArgsService</name>
 *     <description>Two-tier CLI args storage: agent-wide defaults and per-workspace overrides. Server-side metachar validation.</description>
 *     <dependencies>ConfigService</dependencies>
 *     <constraints>Static methods only. Follows TmuxService path-hashing conventions.</constraints>
 * </module_context>
 */

namespace AICliAgents\Services;

class ArgsService {

    // ---------- Paths ----------

    public static function getAgentArgsPath(string $agentId): string {
        return ConfigService::getUserStatePath() . "/args/args_agent_{$agentId}.json";
    }

    public static function getWorkspaceArgsPath(string $path, string $agentId): string {
        $hash = md5($path);
        return ConfigService::getUserStatePath() . "/args/args_ws_{$hash}_{$agentId}.json";
    }

    // ---------- Agent-level ----------

    public static function getAgentArgs(string $agentId): string {
        $file = self::getAgentArgsPath($agentId);
        if (!file_exists($file)) return '';
        $data = json_decode(file_get_contents($file), true);
        return is_array($data) ? ($data['args'] ?? '') : '';
    }

    public static function saveAgentArgs(string $agentId, string $args): bool {
        $file = self::getAgentArgsPath($agentId);
        if ($args === '') {
            @unlink($file);
            return true;
        }
        return AtomicWriteService::writeJson($file, ['args' => $args]);
    }

    // ---------- Workspace-level ----------

    public static function getWorkspaceArgs(string $path, string $agentId): string {
        $file = self::getWorkspaceArgsPath($path, $agentId);
        if (!file_exists($file)) return '';
        $data = json_decode(file_get_contents($file), true);
        return is_array($data) ? ($data['args'] ?? '') : '';
    }

    public static function saveWorkspaceArgs(string $path, string $agentId, string $args): bool {
        $file = self::getWorkspaceArgsPath($path, $agentId);
        if ($args === '') {
            @unlink($file);
            return true;
        }
        return AtomicWriteService::writeJson($file, ['args' => $args]);
    }

    // ---------- Workspace-id level (helper workspaces) ----------
    //
    // docs/specs/AGENT_SPAWN_WORKSPACE.md R5. The folder file above is shared by every workspace of one
    // agent in one folder. A helper workspace made by the spawn tool has its own file, named by the
    // workspace id. aicli-shell.sh reads it first. The file holds `args` and, for a helper, `prompt_mode`.

    /** Same character rule as every other session-id file name in this plugin. */
    public static function safeWorkspaceId(string $workspaceId): string {
        return (string)preg_replace('/[^A-Za-z0-9_-]/', '', $workspaceId);
    }

    public static function getIdArgsPath(string $workspaceId): string {
        return ConfigService::getUserStatePath() . '/args/args_id_' . self::safeWorkspaceId($workspaceId) . '.json';
    }

    /** True when this workspace has its own flags file. */
    public static function hasIdArgs(string $workspaceId): bool {
        return self::safeWorkspaceId($workspaceId) !== '' && is_file(self::getIdArgsPath($workspaceId));
    }

    public static function getIdArgs(string $workspaceId): string {
        if (!self::hasIdArgs($workspaceId)) return '';
        $data = json_decode((string)@file_get_contents(self::getIdArgsPath($workspaceId)), true);
        return is_array($data) ? (string)($data['args'] ?? '') : '';
    }

    /** The first-prompt mode saved with the flags: 'positional', 'flag:--name', 'none' or ''. */
    public static function getIdPromptMode(string $workspaceId): string {
        if (!self::hasIdArgs($workspaceId)) return '';
        $data = json_decode((string)@file_get_contents(self::getIdArgsPath($workspaceId)), true);
        return is_array($data) ? (string)($data['prompt_mode'] ?? '') : '';
    }

    /** Version-gated profile features stored with a helper's launch flags. */
    public static function getIdCapabilities(string $workspaceId): array {
        if (!self::hasIdArgs($workspaceId)) return [];
        $data = json_decode((string)@file_get_contents(self::getIdArgsPath($workspaceId)), true);
        if (!is_array($data) || !is_array($data['capabilities'] ?? null)) return [];
        return array_values(array_filter($data['capabilities'], static fn($v): bool => is_string($v) && preg_match('/^[a-z][a-z0-9_.-]{0,63}$/D', $v) === 1));
    }

    /**
     * Save the flags of one workspace id. The file is written even when $args is empty, because the file
     * itself marks the id as a helper whose flags win over the folder file. Returns false on a bad id or a
     * failed write. The caller has already run validateArgs().
     */
    public static function saveIdArgs(string $workspaceId, string $args, ?string $promptMode = null, ?array $capabilities = null): bool {
        if (self::safeWorkspaceId($workspaceId) === '') return false;
        $data = ['args' => $args];
        $mode = $promptMode ?? self::getIdPromptMode($workspaceId);
        if ($mode !== '') $data['prompt_mode'] = $mode;
        $capabilities = $capabilities ?? self::getIdCapabilities($workspaceId);
        $capabilities = array_values(array_unique(array_filter($capabilities, static fn($v): bool => is_string($v) && preg_match('/^[a-z][a-z0-9_.-]{0,63}$/D', $v) === 1)));
        if ($capabilities !== []) $data['capabilities'] = $capabilities;
        ConfigService::makeStateDir(dirname(self::getIdArgsPath($workspaceId)));
        return AtomicWriteService::writeJson(self::getIdArgsPath($workspaceId), $data);
    }

    /**
     * SWITCH_AGENT.md (#976): the own flags of a workspace belong to one agent. A switch parks them under the name of the old agent and
     * brings the parked flags of the new agent back, so no agent gets the flags of another one.
     */
    public static function switchIdArgs(string $workspaceId, string $fromAgentId, string $toAgentId): void {
        if (self::safeWorkspaceId($workspaceId) === '' || $fromAgentId === $toAgentId) return;
        $file = self::getIdArgsPath($workspaceId);
        $parked = static fn(string $agentId): string => $file . '.' . self::safeWorkspaceId($agentId) . '.parked';
        if (is_file($file)) @rename($file, $parked($fromAgentId));
        if (is_file($parked($toAgentId))) @rename($parked($toAgentId), $file);
    }

    public static function deleteIdArgs(string $workspaceId): void {
        if (self::safeWorkspaceId($workspaceId) === '') return;
        @unlink(self::getIdArgsPath($workspaceId));
        foreach (glob(self::getIdArgsPath($workspaceId) . '.*.parked') ?: [] as $parked) @unlink($parked);
    }

    // ---------- Effective (workspace id wins, then folder, then agent) ----------

    public static function getEffectiveArgs(string $path, string $agentId, string $workspaceId = ''): string {
        if ($workspaceId !== '' && self::hasIdArgs($workspaceId)) return self::getIdArgs($workspaceId);
        $ws = self::getWorkspaceArgs($path, $agentId);
        if ($ws !== '') return $ws;
        return self::getAgentArgs($agentId);
    }

    // ---------- Validation ----------

    /**
     * Returns [] on pass, or list of human-readable rejected char names on fail.
     */
    public static function validateArgs(string $args): array {
        $rejected = [];
        $checks = [
            ';'  => ';',
            '|'  => '|',
            '&'  => '&',
            '`'  => 'backtick',
            '$'  => '$',
            "\n" => 'newline',
            "\r" => 'CR',
            "\0" => 'null byte',
        ];
        foreach ($checks as $char => $label) {
            if (str_contains($args, $char)) {
                $rejected[] = $label;
            }
        }
        // #666 R-153: the launcher runs the text with `bash -c`. A redirect, a
        // subshell, a glob or a comment written OUTSIDE quotes changes what the
        // command does ("--foo > /boot/config/go" writes a file). Walk the text
        // like the shell does: quoted text is plain data, a backslash makes the
        // next character plain.
        $quote = '';
        $len = strlen($args);
        $outside = ['>' => '>', '<' => '<', '(' => '(', ')' => ')', '*' => '*'];
        for ($i = 0; $i < $len; $i++) {
            $c = $args[$i];
            if ($quote === "'") {
                if ($c === "'") $quote = '';
                continue;
            }
            if ($c === '\\') { $i++; continue; }
            if ($quote === '"') {
                if ($c === '"') $quote = '';
                continue;
            }
            if ($c === "'" || $c === '"') { $quote = $c; continue; }
            if (isset($outside[$c])) {
                $rejected[] = $outside[$c];
            } elseif ($c === '#' && ($i === 0 || ctype_space($args[$i - 1]))) {
                $rejected[] = '# (comment)';
            }
        }
        if ($quote !== '') {
            $rejected[] = 'unbalanced quote';
        }
        return array_values(array_unique($rejected));
    }
}
