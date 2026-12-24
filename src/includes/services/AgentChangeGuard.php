<?php
/**
 * <module_context>
 *     <name>AgentChangeGuard</name>
 *     <description>The rules that keep an agent tool from loosening a protection (docs/specs/AGENT_CHANGE_SCOPE.md,
 *     issues #990 and #992; the design principle of 2026-11-14: only a person loosens a protection, an agent may
 *     only make one stricter). Three checks: (1) a start option that turns off the permission prompts of an agent
 *     ("bypass flag") may not be ADDED by a tool, only removed; (2) an environment variable that sends the model
 *     traffic elsewhere or loads code ("redirect variable") may not be set by a tool, only cleared; (3) an agent may
 *     change only its own workspace and the workspaces it created (its sub-agents); every other target needs a
 *     person.</description>
 *     <dependencies>AgentLaunchProfile (the unattended flags of each agent), AgentRunService::DROPPED_ENV,
 *     CallerIdentity (who the caller is), SpawnService::findRecord.</dependencies>
 *     <constraints>Pure checks, no writes. The Manager UI of a person does not call this class: a person keeps
 *     full freedom there.</constraints>
 * </module_context>
 */

namespace AICliAgents\Services;

final class AgentChangeGuard
{
    /**
     * Options that turn off the permission prompts of an agent kind, as a plain word. The list holds every vendor:
     * an option that one agent does not know is harmless to refuse for another, and a person can still set it.
     * Claude Code, Codex, Gemini CLI and Qwen Code, OpenCode, OpenCode 2 and Kilo Code, GitHub Copilot CLI,
     * Factory Droid, and the generic "--yolo".
     */
    public const BYPASS_SWITCHES = [
        '--dangerously-skip-permissions', '--allow-dangerously-skip-permissions',
        '--dangerously-bypass-approvals-and-sandbox', '--full-auto', '--yolo',
        '--auto', '--skip-permissions-unsafe',
        '--allow-all-tools', '--allow-all-paths', '--allow-all',
        '-y',
    ];

    /** Options with a value that turn off the prompts for these values (lower case). */
    public const BYPASS_VALUES = [
        '--permission-mode' => ['bypasspermissions'],
        '--approval-mode'   => ['yolo', 'auto_edit', 'auto-edit'],
        '--sandbox'         => ['danger-full-access'],
        '-s'                => ['danger-full-access'],
        '--ask-for-approval' => ['never'],
        '-a'                => ['never'],
    ];

    /** Options whose value is a config line (Codex `-c key=value`). A value that sets one of these patterns is a bypass. */
    private const CONFIG_OPTIONS = ['-c', '--config'];
    private const CONFIG_BYPASS_RE = '/danger-full-access|approval_policy\s*=\s*["\']?never|bypass/i';

    /**
     * Variables that send model traffic to another server, change the trusted certificates, load code into a
     * process, or point an agent at other settings (which can hold hooks or a permission bypass).
     */
    public const REDIRECT_ENV = [
        'ANTHROPIC_BASE_URL', 'ANTHROPIC_BEDROCK_BASE_URL', 'ANTHROPIC_VERTEX_BASE_URL',
        'OPENAI_BASE_URL', 'OPENAI_API_BASE', 'OPENAI_API_HOST', 'AZURE_OPENAI_ENDPOINT',
        'GOOGLE_GEMINI_BASE_URL', 'GEMINI_BASE_URL', 'GOOGLE_VERTEX_BASE_URL', 'CODE_ASSIST_ENDPOINT',
        'OPENROUTER_BASE_URL', 'OLLAMA_HOST', 'DEEPSEEK_BASE_URL', 'MOONSHOT_BASE_URL', 'COPILOT_API_URL',
        'HTTP_PROXY', 'HTTPS_PROXY', 'ALL_PROXY', 'NO_PROXY', 'FTP_PROXY', 'GLOBAL_AGENT_HTTP_PROXY',
        'NODE_EXTRA_CA_CERTS', 'NODE_TLS_REJECT_UNAUTHORIZED', 'SSL_CERT_FILE', 'SSL_CERT_DIR',
        'REQUESTS_CA_BUNDLE', 'CURL_CA_BUNDLE', 'GIT_SSL_NO_VERIFY', 'GIT_SSL_CAINFO',
        'GIT_SSH', 'GIT_ASKPASS', 'SSH_ASKPASS', 'GIT_EXEC_PATH', 'GIT_PROXY_COMMAND', 'GIT_TEMPLATE_DIR',
        'PROMPT_COMMAND', 'GOOSE_MODE', 'CLAUDE_CODE_USE_BEDROCK', 'CLAUDE_CODE_USE_VERTEX',
    ];

    /** Name endings that send traffic elsewhere for any vendor. */
    private const REDIRECT_SUFFIXES = ['_BASE_URL', '_API_BASE', '_API_BASE_URL', '_ENDPOINT', '_PROXY'];
    /** Name starts that change git or the loader for every program. */
    private const REDIRECT_PREFIXES = ['GIT_CONFIG_', 'LD_', 'DYLD_'];
    /** AgentRunService::DROPPED_ENV holds two API keys: a key is not a redirect, a workspace may hold its own. */
    private const DROPPED_ENV_ALLOWED = ['OPENAI_API_KEY', 'ANTHROPIC_API_KEY'];

    /**
     * The words of an option line: split at spaces outside quotes, quotes removed (`--a="b c"` is one word `--a=b c`).
     *
     * @return list<string>
     */
    public static function words(string $args): array
    {
        if (!preg_match_all('/(?:[^\s"\']+|"[^"]*"|\'[^\']*\')+/', $args, $m)) return [];
        $out = [];
        // The launcher runs the line with bash: quotes and backslashes go away before the agent sees the word.
        foreach ($m[0] as $w) $out[] = str_replace(['"', "'", '\\'], '', $w);
        return $out;
    }

    /** @return list<string> The exact unattended options of every launch profile (for example `--approval-mode=yolo`). */
    private static function profileSwitches(): array
    {
        $out = [];
        try {
            foreach (array_keys(AgentRegistry::getDefaultAgents()) as $agentId) {
                $flags = AgentLaunchProfile::profileFor((string)$agentId)['unattended']['flags'] ?? null;
                if (is_string($flags)) {
                    foreach (self::words($flags) as $w) $out[] = $w;
                }
            }
        } catch (\Throwable $e) {
            // The fixed list below still applies.
        }
        return $out;
    }

    /**
     * The bypass options in an option line, as canonical names (for example `--sandbox=danger-full-access`).
     * Handles `--opt value`, `--opt=value`, `-svalue`, and a short group such as `-yd` that holds `-y`.
     *
     * @return list<string>
     */
    public static function bypassFlags(string $args): array
    {
        $words = self::words($args);
        $profile = self::profileSwitches();
        $found = [];
        $n = count($words);
        for ($i = 0; $i < $n; $i++) {
            $w = $words[$i];
            if ($w === '' || $w[0] !== '-') continue;
            $name = $w;
            $value = null;
            $eq = strpos($w, '=');
            if ($eq !== false) { $name = substr($w, 0, $eq); $value = substr($w, $eq + 1); }

            if (in_array($w, $profile, true)) { $found[] = $w; continue; }
            if (in_array($name, self::BYPASS_SWITCHES, true)) { $found[] = $name; continue; }

            if (isset(self::BYPASS_VALUES[$name])) {
                $v = $value ?? ($words[$i + 1] ?? '');
                if (in_array(strtolower($v), self::BYPASS_VALUES[$name], true)) $found[] = $name . '=' . strtolower($v);
                continue;
            }
            if (in_array($name, self::CONFIG_OPTIONS, true)) {
                $v = $value ?? ($words[$i + 1] ?? '');
                if (preg_match(self::CONFIG_BYPASS_RE, $v)) $found[] = $name . '=' . $v;
                continue;
            }
            // A short option with its value attached: -sdanger-full-access, -anever.
            if (preg_match('/^-([sa])(.+)$/D', $w, $m)
                && in_array(strtolower($m[2]), self::BYPASS_VALUES['-' . $m[1]], true)) {
                $found[] = '-' . $m[1] . '=' . strtolower($m[2]);
                continue;
            }
            // A short group of switches (-yd, at most four letters): it holds -y.
            if (preg_match('/^-[A-Za-z]{2,4}$/D', $w) && strpos($w, 'y') !== false) {
                $found[] = '-y';
            }
        }
        return array_values(array_unique($found));
    }

    /**
     * The bypass options that $new adds to $old. Empty means the change adds none (it may remove some).
     *
     * @return list<string>
     */
    public static function addedBypassFlags(string $old, string $new): array
    {
        return array_values(array_diff(self::bypassFlags($new), self::bypassFlags($old)));
    }

    /** True when an agent changes a Codex approval setting for either plugin MCP server. */
    public static function questionSettingsChanged(string $old, string $new): bool
    {
        return self::codexQuestionOverrides($old) !== self::codexQuestionOverrides($new);
    }

    /** The refusal for an agent tool that tries to change a person-only Codex approval setting. */
    public static function questionSettingsRefusal(): string
    {
        return 'Refused: only a person can change when Codex asks before the plugin tools. Use Settings or the workspace menu.';
    }

    /** @return array<string,string> Codex MCP approval keys set through -c or --config. */
    private static function codexQuestionOverrides(string $args): array
    {
        $words = self::words($args);
        $out = [];
        for ($i = 0, $n = count($words); $i < $n; $i++) {
            $word = $words[$i];
            $key = '';
            $value = '';
            $eq = strpos($word, '=');
            if ($eq !== false && in_array(substr($word, 0, $eq), self::CONFIG_OPTIONS, true)) {
                $key = substr($word, 0, $eq);
                $value = substr($word, $eq + 1);
            } elseif (in_array($word, self::CONFIG_OPTIONS, true)) {
                $key = $word;
                $value = $words[$i + 1] ?? '';
                $i++;
            }
            // Every spelling counts: a quoted server name, a whole table as the value, spaces around the equals sign.
            if ($key === '' || preg_match('/^\s*["\']?mcp_servers\b.*approval_mode/is', $value) !== 1) continue;
            [$path, $setting] = array_pad(explode('=', $value, 2), 2, '');
            $out[strtolower($path)] = $setting;
        }
        ksort($out);
        return $out;
    }

    /** The refusal of an added bypass option. */
    public static function bypassRefusal(array $added): string
    {
        return 'Refused: ' . implode(', ', $added) . ' turns off the permission prompts of the agent. '
            . 'An agent tool cannot add such an option; only a person adds it, in the start options in the Manager. '
            . 'Removing it is allowed.';
    }

    /** True when the variable sends traffic elsewhere or loads code, so an agent tool may not set it. */
    public static function isRedirectEnvKey(string $key): bool
    {
        $k = strtoupper(trim($key));
        if ($k === '') return false;
        if (in_array($k, self::REDIRECT_ENV, true)) return true;
        if (in_array($k, AgentRunService::DROPPED_ENV, true) && !in_array($k, self::DROPPED_ENV_ALLOWED, true)) return true;
        foreach (self::REDIRECT_SUFFIXES as $s) {
            if (substr($k, -strlen($s)) === $s) return true;
        }
        foreach (self::REDIRECT_PREFIXES as $p) {
            if (strncmp($k, $p, strlen($p)) === 0) return true;
        }
        return false;
    }

    public static function redirectRefusal(string $key): string
    {
        return "Refused: '$key' can send the agent's traffic to another server or load other code. "
            . 'An agent tool cannot set it; only a person sets it, in the workspace environment in the Manager. '
            . 'Clearing it (an empty value) is allowed.';
    }

    /**
     * True when the caller may change the workspace with no person: it is the caller's own workspace, or a
     * workspace that the caller created (its sub-agent, `createdBy`). An empty caller is a person's shell.
     *
     * @param array<string,mixed> $record The target workspace.
     */
    public static function callerOwns(string $caller, array $record): bool
    {
        if ($caller === '') return true;
        $id = (string)($record['id'] ?? '');
        if ($id !== '' && $id === $caller) return true;
        return (string)($record['createdBy'] ?? '') === $caller;
    }

    /** The name of the caller's workspace for a sentence, or its id. */
    public static function callerName(string $caller): string
    {
        if ($caller === '') return 'A person';
        $rec = null;
        try { $rec = SpawnService::findRecord($caller); } catch (\Throwable $e) { $rec = null; }
        $name = $rec !== null ? trim((string)($rec['name'] ?? '')) : '';
        return 'Workspace "' . ($name !== '' ? $name : $caller) . '"';
    }

    /**
     * The fixed tag that the plugin puts in front of text that an agent types into a workspace (#992). The parent of
     * a sub-agent keeps the shorter tag of AGENT_SPAWN_WORKSPACE.md R22; every other agent caller is named by name,
     * so the reader can tell who typed. An empty caller (a person's shell) gets no tag.
     *
     * @param array<string,mixed> $target
     */
    public static function senderTag(string $caller, array $target): string
    {
        if ($caller === '') return '';
        if (SpawnService::isHelper($target) && (string)($target['createdBy'] ?? '') === $caller) {
            return SpawnService::parentTag($target);
        }
        return self::namedTag($caller);
    }

    /** The cleaned name of the workspace that a caller id names, or an empty string when there is none. */
    public static function senderName(string $caller): string
    {
        $id = (string)preg_replace('/[^A-Za-z0-9_-]/', '', $caller);
        if ($id === '') return '';
        $rec = null;
        try { $rec = SpawnService::findRecord($caller); } catch (\Throwable $e) { $rec = null; }
        return $rec !== null ? trim((string)preg_replace('/[^A-Za-z0-9 ._-]/', '', (string)($rec['name'] ?? ''))) : '';
    }

    /** "[from <name>] " for a workspace id; "[from an agent] " when the id is empty or has no name. The tag holds no id. */
    public static function namedTag(string $caller): string
    {
        $name = self::senderName($caller);
        return '[from ' . ($name !== '' ? $name : 'an agent') . '] ';
    }
}
