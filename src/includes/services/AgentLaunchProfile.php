<?php
/**
 * <module_context>
 *     <name>AgentLaunchProfile</name>
 *     <description>Turns a model, an effort and an "unattended" request into the real launch flags of one
 *     agent, from the `launch_profile` key of the agent entry in AgentRegistry::getDefaultAgents().
 *     The caller of the spawn tool never writes raw flags. Spec: docs/specs/AGENT_SPAWN_WORKSPACE.md R4.</description>
 *     <dependencies>AgentRegistry, ArgsService</dependencies>
 *     <constraints>Pure and static. The profile is read from the BUILT-IN agent entries only, never from a
 *     custom agent manifest: an operator file must not decide which flags lower an agent's own checks. A
 *     missing profile key means "not supported" and the answer is a refusal sentence, never a guess. The
 *     built string must pass ArgsService::validateArgs().</constraints>
 * </module_context>
 */

namespace AICliAgents\Services;

class AgentLaunchProfile
{
    /** A model name: letters, digits and . _ : / - only, 1 to 80 characters. */
    public const MODEL_PATTERN = '/^[A-Za-z0-9._:\/-]{1,80}$/D';

    /** Prompt modes a profile may declare. `flag:--name` is checked by promptModeValid(). */
    public const PROMPT_NONE = 'none';
    public const PROMPT_POSITIONAL = 'positional';

    /** The worktree folder under the repo when the agent's profile names none. The name belongs to no agent. */
    public const DEFAULT_WORKTREE_DIR = '.aicli/worktrees';

    /** Folders that older versions used. They stay recognised by the clean-up and by the Codex trust check (#865). */
    public const LEGACY_WORKTREE_DIRS = ['.claude/worktrees'];

    /** The branch rule when a profile says nothing: commit on the helper branch and push that branch only. */
    public const PUSH_BRANCH = 'branch';
    public const PUSH_NONE = 'none';

    /**
     * True for a safe repo-relative folder: 1 to 3 plain parts. A part starts with a letter, a digit, an underscore or
     * one dot (never a dash), has no `..`, and is never `.git` (any case). A leading slash is refused.
     */
    public static function worktreeDirValid(string $dir): bool
    {
        if (preg_match('#^\.?[A-Za-z0-9_][A-Za-z0-9._-]*(/\.?[A-Za-z0-9_][A-Za-z0-9._-]*){0,2}$#D', $dir) !== 1 || strpos($dir, '..') !== false) return false;
        foreach (explode('/', $dir) as $part) {
            if (strtolower($part) === '.git') return false;
        }
        return true;
    }
    /** The repo-relative folder for the worktrees of one agent: its profile `worktree.dir`, else the neutral default. */
    public static function worktreeDir(string $agentId, ?array $profile = null): string
    {
        $profile = $profile ?? self::profileFor($agentId);
        $dir = rtrim((string)($profile['worktree']['dir'] ?? ''), '/');
        return $dir !== '' && self::worktreeDirValid($dir) ? $dir : self::DEFAULT_WORKTREE_DIR;
    }

    /**
     * Every worktree folder the plugin recognises: the default, the legacy folders and each folder that a profile
     * names. Clean-up and trust checks use this list, so a worktree made by an older version is still handled.
     *
     * @return list<string>
     */
    public static function recognisedWorktreeDirs(): array
    {
        $dirs = array_merge([self::DEFAULT_WORKTREE_DIR], self::LEGACY_WORKTREE_DIRS);
        foreach (AgentRegistry::getDefaultAgents() as $id => $agent) {
            $d = rtrim((string)($agent['launch_profile']['worktree']['dir'] ?? ''), '/');
            if ($d !== '' && self::worktreeDirValid($d)) $dirs[] = $d;
        }
        return array_values(array_unique($dirs));
    }

    /** The branch rule of an agent: 'branch' (push the helper branch only) or 'none' (the profile says do not push). */
    public static function pushRule(string $agentId, ?array $profile = null): string
    {
        $profile = $profile ?? self::profileFor($agentId);
        return ($profile['worktree']['push'] ?? '') === self::PUSH_NONE ? self::PUSH_NONE : self::PUSH_BRANCH;
    }

    /** Admin tools that are tagged "read" but write the caller's own cursor or subscription. A read-only run denies them too. */
    // aicli_get_events moves the caller's read position by default (ack is true).
    public const ADMIN_READ_BUT_WRITES = ['aicli_ack_events', 'aicli_subscribe_events', 'aicli_get_events'];

    /** Options of the agent that take a list of values. Each one is written with `=`, so it never takes the prompt after it. */
    public const VARIADIC_OPTIONS = ['--tools', '--allowedTools', '--disallowedTools', '--mcp-config', '--add-dir', '--plugin-dir'];

    /**
     * The comma list for `--disallowedTools` of a read-only run: the built-in tools in `deny_tools`, and, with
     * `deny_plugin_tools`, every plugin tool of the tiers change and destructive (except the report tool
     * aicli_finish_task), the read tools that write a cursor, and the changing Relay tools
     * (docs/specs/AGENT_RUN_ENTRY_POINT.md R13). The allow list (`tools`) and the MCP file are the main fence;
     * this list is the second one.
     *
     * @param array<string,mixed> $readonly The `readonly` key of a launch profile.
     */
    public static function denyList(array $readonly): string
    {
        $names = [];
        foreach ((array)($readonly['deny_tools'] ?? []) as $tool) {
            if (is_string($tool) && preg_match('/^[A-Za-z][A-Za-z0-9_]*$/D', $tool) === 1) $names[] = $tool;
        }
        if (!empty($readonly['deny_plugin_tools'])) {
            foreach (AdminMcpTools::TIERS as $tool => $tier) {
                if ((in_array($tier, ['change', 'destructive'], true) && $tool !== 'aicli_finish_task') || in_array($tool, self::ADMIN_READ_BUT_WRITES, true)) {
                    $names[] = 'mcp__aicli-admin__' . $tool;
                }
            }
            foreach (RelayMcpTools::changingTools() as $tool) $names[] = 'mcp__aicli-relay__' . $tool;
        }
        return implode(',', array_values(array_unique($names)));
    }

    /** The read-only options need a version that supports every option the profile adds. */
    public static function versionError(string $agentId, ?string $installed, ?array $profile = null): ?string
    {
        $profile = $profile ?? self::profileFor($agentId);
        if (!AgentCapabilityVersions::hasCapability($agentId, 'launch.readonly')) return null;
        $installed = $installed ?? AgentRegistry::getInstalledVersion($agentId);
        $decision = AgentCapabilityVersions::evaluate($agentId, 'launch.readonly', $installed);
        if ($decision['supported']) return null;
        $min = (string)($decision['range']['min'] ?? '');
        $options = '--tools, --strict-mcp-config, --setting-sources and --restricted';
        if ($decision['version'] === null) {
            return "A read-only run needs a known installed version so the plugin can check support for $options. It requires version $min or newer. Upgrade the agent, or ask for may-change (a person must approve it).";
        }
        $version = (string)$decision['version'];
        return "A read-only run needs the agent '$agentId' in version $min or newer: it uses the options $options, and the installed version $version may stop with \"unknown option\". Upgrade the agent, or ask for may-change (a person must approve it).";
    }

    /** @return list<string> Version-gated features whose flags are saved for a later start. */
    public static function savedCapabilitiesForSpawn(
        string $agentId,
        ?string $model,
        ?string $effort,
        bool $unattended,
        bool $readOnly,
        ?array $profile = null,
        ?string $promptMode = null
    ): array {
        $profile = $profile ?? self::profileFor($agentId) ?? [];
        $selected = [
            'model' => $model !== null && $model !== '',
            'effort' => $effort !== null && $effort !== '',
            'unattended' => $unattended,
        ];
        $capabilities = [];
        foreach ($selected as $feature => $used) {
            $entry = is_array($profile[$feature] ?? null) ? $profile[$feature] : [];
            $capability = trim((string)($entry['capability'] ?? ''));
            if ($used && $capability !== '') $capabilities[] = $capability;
        }
        if ($readOnly && AgentCapabilityVersions::hasCapability($agentId, 'launch.readonly')) {
            $capabilities[] = 'launch.readonly';
        }
        if ($promptMode === 'flag:--prompt' && AgentCapabilityVersions::hasCapability($agentId, 'launch.prompt')) {
            $capabilities[] = 'launch.prompt';
        }
        return array_values(array_unique($capabilities));
    }

    /** Infer capabilities from legacy saved flags that predate the capabilities field. */
    public static function savedCapabilitiesForArgs(string $agentId, string $args, string $promptMode = '', ?array $profile = null): array
    {
        $profile = $profile ?? self::profileFor($agentId) ?? [];
        $capabilities = [];
        foreach (['model', 'effort', 'unattended'] as $feature) {
            $entry = is_array($profile[$feature] ?? null) ? $profile[$feature] : [];
            $capability = trim((string)($entry['capability'] ?? ''));
            if ($capability === '' || !AgentCapabilityVersions::hasCapability($agentId, $capability)) continue;
            $configuredFlags = array_merge((array)($entry['flags'] ?? []), isset($entry['flag']) ? [(string)$entry['flag']] : []);
            foreach ($configuredFlags as $configured) {
                $flag = preg_split('/\s+/', trim((string)$configured))[0] ?? '';
                if ($flag !== '' && strpos($flag, '{') === false && preg_match('/(?<!\S)' . preg_quote($flag, '/') . '(?!\S)/', $args) === 1) {
                    $capabilities[] = $capability;
                    break;
                }
            }
        }
        if ($promptMode === 'flag:--prompt' && AgentCapabilityVersions::hasCapability($agentId, 'launch.prompt')) {
            $capabilities[] = 'launch.prompt';
        }
        if ($agentId === 'claude-code' && AgentCapabilityVersions::hasCapability($agentId, 'launch.readonly')
            && preg_match('/(?<!\S)--restricted(?!\S)/', $args) === 1) {
            $capabilities[] = 'launch.readonly';
        }
        return array_values(array_unique($capabilities));
    }

    /** Explain why a saved launch cannot be reused with the currently active version. */
    public static function savedCapabilityError(string $agentId, array $capabilities, ?string $installedVersion): ?string
    {
        foreach (array_values(array_unique($capabilities)) as $capability) {
            if (!is_string($capability) || $capability === '' || !AgentCapabilityVersions::hasCapability($agentId, $capability)) {
                return "The saved launch flags for '$agentId' have an unknown version requirement. Start a new workspace to rebuild them safely.";
            }
            $decision = AgentCapabilityVersions::evaluate($agentId, $capability, $installedVersion);
            if (!$decision['supported']) return $decision['reason'];
        }
        return null;
    }

    /**
     * The content of the MCP file for a read-only run: only the two plugin servers, started the way the Config Hub
     * starts them. With `--strict-mcp-config` the agent reads no other MCP server.
     *
     * @return array<string,mixed>
     */
    public static function readOnlyMcpConfig(): array
    {
        return ['mcpServers' => [
            'aicli-admin' => ['command' => '/usr/bin/php', 'args' => [AdminMcpTools::mcpScriptPath()]],
            'aicli-relay' => ['command' => '/usr/bin/php', 'args' => [AgentRelayService::mcpScriptPath()]],
        ]];
    }

    /**
     * The launch profile of one built-in agent, or null when the agent has none.
     *
     * @return array<string,mixed>|null
     */
    public static function profileFor(string $agentId): ?array
    {
        $defaults = AgentRegistry::getDefaultAgents();
        $profile = $defaults[$agentId]['launch_profile'] ?? null;
        return is_array($profile) ? $profile : null;
    }

    /** R20: how the agent pre-trusts a folder: 'codex_toml', 'claude_json' (#967), or '' when the agent has no such way. */
    public static function trustMode(string $agentId, ?array $profile = null): string
    {
        $profile = $profile ?? self::profileFor($agentId);
        $mode = (string)($profile['trust']['mode'] ?? '');
        return in_array($mode, ['codex_toml', 'claude_json', 'muse_json'], true) ? $mode : '';
    }

    /** True for 'none', 'positional' and 'flag:--name' (lower-case letters and dashes after the two dashes). */
    public static function promptModeValid(string $mode): bool
    {
        return $mode === self::PROMPT_NONE
            || $mode === self::PROMPT_POSITIONAL
            || preg_match('/^flag:--[a-z][a-z-]{0,30}$/D', $mode) === 1;
    }

    /**
     * The first-prompt mode of an agent: what its profile declares, or 'none' when it declares nothing.
     * With 'none' the spawn tool types the first line into the pane instead (R22).
     */
    public static function promptMode(string $agentId, ?array $profile = null): string
    {
        return self::promptModeDecision($agentId, $profile)['mode'];
    }

    /**
     * Resolve the prompt mode and explain a version-gated fallback.
     *
     * @param array<string,mixed>|null $profile
     * @return array{mode:string,reason:string}
     */
    public static function promptModeDecision(string $agentId, ?array $profile = null, ?string $installedVersion = null): array
    {
        $profile = $profile ?? self::profileFor($agentId);
        $entry = is_array($profile['prompt'] ?? null) ? $profile['prompt'] : [];
        $mode = (string)($entry['mode'] ?? self::PROMPT_NONE);
        if (!self::promptModeValid($mode)) $mode = self::PROMPT_NONE;

        $capability = (string)($entry['capability'] ?? '');
        if ($mode !== self::PROMPT_NONE && $capability !== '') {
            $version = $installedVersion ?? AgentRegistry::getInstalledVersion($agentId);
            $decision = AgentCapabilityVersions::evaluate($agentId, $capability, $version);
            if (!$decision['supported']) return ['mode' => self::PROMPT_NONE, 'reason' => $decision['reason']];
        }
        return ['mode' => $mode, 'reason' => ''];
    }

    /**
     * Build the launch flags for one helper workspace.
     *
     * @param string|null $model  A model name, or null for the agent's own default.
     * @param string|null $effort One of the profile's effort values, or null.
     * @param bool        $unattended True when the caller asks for the profile's unattended flags. The
     *                    caller has already checked the setting and the worktree rule; this method only
     *                    refuses an agent that has no such flags or whose installed version does not support them.
     * @param array<string,mixed>|null $profile Test seam: a profile to use instead of the registry's.
     * @param bool        $readOnly True for a script run in read-only mode (docs/specs/AGENT_RUN_ENTRY_POINT.md R13).
     *                    The profile key `readonly.flags` makes the agent unable to change files. An agent without
     *                    that key is refused: the plugin never runs a read-only request without a way to enforce it.
     * @return array{args:string}|array{error:string}
     */
    public static function flags(string $agentId, ?string $model, ?string $effort, bool $unattended, ?array $profile = null, bool $readOnly = false, string $mcpConfigPath = "", string $dataDir = "", bool $restrictedUser = false, ?string $installedVersion = null): array
    {
        $profile = $profile ?? self::profileFor($agentId);
        $parts = [];

        // #1150: an agent whose model is set through its state file (OpenCode 2) takes model and effort with no flag;
        // the start writes them (Opencode2ModelState). Here they are only checked.
        if ($model !== null && $model !== '' && ($profile['model']['via'] ?? '') === 'state') {
            if (preg_match(Opencode2ModelState::MODEL_RE, $model) !== 1) {
                return ['error' => "Give the OpenCode 2 model as provider/model, for example opencode-go/deepseek-v4.1-flash."];
            }
            $model = null;
        }
        if ($effort !== null && $effort !== '' && ($profile['effort']['via'] ?? '') === 'state') {
            if (!in_array($effort, Opencode2ModelState::VARIANTS, true)) {
                return ['error' => "The effort '$effort' is not one of: " . implode(', ', Opencode2ModelState::VARIANTS) . '.'];
            }
            $effort = null;
        }

        if ($model !== null && $model !== '') {
            $rule = $profile['model']['flag'] ?? null;
            if (!is_string($rule) || strpos($rule, '{model}') === false) {
                $note = $profile['model']['note'] ?? '';
                $note = is_string($note) && $note !== '' ? ' ' . $note : '';
                return ['error' => "The agent '$agentId' has no model flag in its launch profile, so a model cannot be chosen for it. Leave out the model." . $note];
            }
            $versionError = self::featureVersionError($agentId, $profile['model'], $installedVersion);
            if ($versionError !== null) return ['error' => $versionError];
            if (preg_match(self::MODEL_PATTERN, $model) !== 1) {
                return ['error' => 'The model name may use letters, digits and the characters . _ : / - only, up to 80 characters.'];
            }
            $parts[] = str_replace('{model}', $model, $rule);
        }

        if ($effort !== null && $effort !== '') {
            $rule = $profile['effort']['flag'] ?? null;
            if (!is_string($rule) || strpos($rule, '{effort}') === false) {
                return ['error' => "The agent '$agentId' has no effort flag in its launch profile, so an effort cannot be chosen for it. Leave out the effort."];
            }
            $versionError = self::featureVersionError($agentId, $profile['effort'], $installedVersion);
            if ($versionError !== null) return ['error' => $versionError];
            $allowed = is_array($profile['effort']['values'] ?? null) ? $profile['effort']['values'] : [];
            if (!in_array($effort, $allowed, true)) {
                return ['error' => "The effort '$effort' is not one of: " . implode(', ', $allowed) . '.'];
            }
            $parts[] = str_replace('{effort}', $effort, $rule);
        }

        if ($unattended) {
            $flags = $profile['unattended']['flags'] ?? null;
            if (!is_string($flags) || trim($flags) === '') {
                return ['error' => "The agent '$agentId' has no unattended flags in its launch profile. Leave out the unattended request."];
            }
            $versionError = self::featureVersionError($agentId, $profile['unattended'], $installedVersion);
            if ($versionError !== null) return ['error' => $versionError];
            $parts[] = trim($flags);
        }

        if ($readOnly) {
            $versionError = self::versionError($agentId, $installedVersion, $profile);
            if ($versionError !== null) return ['error' => $versionError];
            $flags = $profile['readonly']['flags'] ?? null;
            if (!is_string($flags) || trim($flags) === '') {
                return ['error' => "The agent '$agentId' has no read-only mode in its launch profile, so it cannot run read-only. Use another agent, or ask for may-change (a person must approve it)."];
            }
            if ($restrictedUser) {
                // Finding 8: the run user has no plugin report tool and, in a read-only run, no shell. Its allowed list names
                // the one tool of the small report server (scripts/run-report-mcp.php). An agent without that list is refused.
                $flags = $profile['readonly']['run_user_flags'] ?? null;
                if (!is_string($flags) || trim($flags) === '') {
                    return ['error' => "The agent '$agentId' has no way to report from a read-only run as the restricted user. Use may-change (a person must approve it), --user=root, or another agent."];
                }
            }
            if ($unattended) {
                return ['error' => 'A read-only run cannot also be unattended.'];
            }
            // An allow list of the built-in tools, then only the two plugin MCP servers, then the deny list. Every option
            // that takes a list is written with `=`, and the plain flags (plan mode) come LAST, so the first prompt that
            // the shell appends is a positional word and never a value of an option (finding A of the second review).
            $ro = $profile['readonly'];
            if (is_string($ro['tools'] ?? null) && preg_match('/^[A-Za-z][A-Za-z0-9_,]*$/D', $ro['tools']) === 1) {
                $parts[] = '--tools=' . $ro['tools'];
            }
            if (!empty($ro['mcp_servers'])) {
                // A real file is required (finding B2): no empty path and no made-up fallback.
                if (preg_match('#^/[A-Za-z0-9/._-]+$#D', $mcpConfigPath) !== 1 || strpos($mcpConfigPath, '..') !== false) {
                    return ['error' => 'A read-only run needs a safe path for its MCP file.'];
                }
                $parts[] = '--strict-mcp-config';
                $parts[] = '--mcp-config=' . $mcpConfigPath;
            }
            // The folder of the run holds the settings files of a person (hooks, statusLine, apiKeyHelper run commands
            // as root). Only the user's own settings are read, and the restricted mode ignores the files of the folder,
            // removes the tools that run code and keeps the file tools inside the working folders (finding B1).
            // The 2.1.302 threshold is policy; its tagged release notes do not
            // verify these options: https://github.com/anthropics/claude-code/releases/tag/v2.1.302
            if (is_string($ro['setting_sources'] ?? null) && preg_match('/^[a-z,]+$/D', $ro['setting_sources']) === 1) {
                $parts[] = '--setting-sources=' . $ro['setting_sources'];
            }
            if (!empty($ro['restricted'])) {
                $parts[] = '--restricted';
                // The data file of the run sits outside the working folder, in a folder of its own for this run.
                if ($dataDir !== '') {
                    if (preg_match('#^/[A-Za-z0-9/._-]+$#D', $dataDir) !== 1 || strpos($dataDir, '..') !== false) {
                        return ['error' => 'A read-only run needs a safe path for its data folder.'];
                    }
                    $parts[] = '--add-dir=' . $dataDir;
                }
            }
            $deny = self::denyList($ro);
            if ($deny !== '') $parts[] = '--disallowedTools=' . $deny;
            $parts[] = trim($flags);
        }

        $args = implode(' ', $parts);
        $bad = ArgsService::validateArgs($args);
        if ($bad !== []) {
            return ['error' => 'The launch flags hold characters that are not allowed: ' . implode(', ', $bad) . '.'];
        }
        return ['args' => $args];
    }

    /** @param array<string,mixed> $profileEntry */
    private static function featureVersionError(string $agentId, array $profileEntry, ?string $installedVersion): ?string
    {
        $capability = trim((string)($profileEntry['capability'] ?? ''));
        if ($capability === '') return null;
        $installedVersion = $installedVersion ?? AgentRegistry::getInstalledVersion($agentId);
        $decision = AgentCapabilityVersions::evaluate($agentId, $capability, $installedVersion);
        return $decision['supported'] ? null : $decision['reason'];
    }
}
