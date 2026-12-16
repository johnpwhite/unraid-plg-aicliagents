<?php
/**
 * <module_context>
 *     <name>CodexToolQuestions</name>
 *     <description>When Codex asks before it uses the tools of the plugin: one server setting and one workspace
 *     override (docs/specs/CODEX_TOOL_QUESTIONS.md, #1343). The shared Codex file gets only the general default.
 *     The tools that never ask and the choice of the workspace go to Codex as start options.</description>
 *     <dependencies>ConfigService, AdminMcpTools, RelayMcpTools</dependencies>
 *     <constraints>Only a person writes the values. The plugin writes no per-tool table into the Codex file: each
 *     such table is an answer of a person. The options have no space and no quote, because the start script removes
 *     the options of a server that the Codex file does not have (_aicli_codex_question_filter).</constraints>
 * </module_context>
 */

namespace AICliAgents\Services;

final class CodexToolQuestions {
    public const AGENT_ID = 'codex-cli';
    public const CONFIG_KEY = 'codex_tool_questions';
    public const OVERRIDE_KEY = 'codexToolQuestions';
    public const SERVER_IDS = ['aicli-admin', 'aicli-relay'];
    public const CHOICES = ['changes', 'always', 'never'];

    /** Also with "Always": a helper must be able to report its result. */
    private const REPORT_TOOLS = ['aicli-admin' => ['aicli_finish_task'], 'aicli-relay' => ['relay_send_direct_message']];

    /** Clean an untrusted setting. The default keeps questions on for changes. */
    public static function normalize($value): string {
        $value = is_scalar($value) ? strtolower(trim((string)$value)) : '';
        return in_array($value, self::CHOICES, true) ? $value : 'changes';
    }

    /** The server value, with the safe default when the config is absent or invalid. */
    public static function serverChoice(?array $config = null): string {
        $config = $config ?? ConfigService::getConfig();
        return self::normalize($config[self::CONFIG_KEY] ?? 'changes');
    }

    /** The value that applies to one workspace. */
    public static function effectiveChoice(?string $workspaceChoice, ?array $config = null): string {
        if ($workspaceChoice !== null && in_array($workspaceChoice, self::CHOICES, true)) return $workspaceChoice;
        return self::serverChoice($config);
    }

    /**
     * The general default of one plugin server in Codex. `auto` asks for each tool that is not marked read-only,
     * so a new change tool asks without a list. `writes` does the same, but an older Codex cannot read its file then.
     */
    public static function codexDefault(string $choice): string {
        return self::normalize($choice) === 'never' ? 'approve' : 'auto';
    }

    /** @return array<string,list<string>> server => the tools that change something and still never ask */
    public static function exemptTools(string $choice): array {
        switch (self::normalize($choice)) {
            case 'never':  return array_fill_keys(self::SERVER_IDS, []);
            case 'always': return self::REPORT_TOOLS;
            default:       return [
                'aicli-admin' => AdminMcpTools::CODEX_QUESTION_EXEMPT_TOOLS,
                'aicli-relay' => RelayMcpTools::CODEX_QUESTION_EXEMPT_TOOLS,
            ];
        }
    }

    /** Set the general default on the two plugin servers, for the shared Codex file. */
    public static function projectedServers(array $servers, string $choice): array {
        foreach (self::SERVER_IDS as $id) {
            if (isset($servers[$id]) && is_array($servers[$id])) $servers[$id]['toolsApprovalMode'] = self::codexDefault($choice);
        }
        return $servers;
    }

    /** The start options for one choice. They come last, so they win over the shared file and the saved arguments. */
    public static function launchArgs(string $choice): string {
        $args = [];
        $exempt = self::exemptTools($choice);
        foreach (self::SERVER_IDS as $id) {
            $args[] = "-c mcp_servers.$id.default_tools_approval_mode=" . self::codexDefault($choice);
            foreach ($exempt[$id] as $tool) $args[] = "-c mcp_servers.$id.tools.$tool.approval_mode=approve";
        }
        return implode(' ', $args);
    }

    /** The start options of one workspace, from its saved overrides and the server config. */
    public static function launchArgsForWorkspace(array $overrides, ?array $config = null): string {
        $workspaceChoice = $overrides[self::OVERRIDE_KEY] ?? null;
        return self::launchArgs(self::effectiveChoice(is_string($workspaceChoice) ? $workspaceChoice : null, $config));
    }
}
