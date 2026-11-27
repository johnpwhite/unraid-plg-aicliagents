<?php
/**
 * <module_context>
 *     <name>CodexRemotePolicy</name>
 *     <description>Maps the Codex launch arguments (plugin defaults, agent arguments, workspace arguments) to the sandbox and approval policy that the shared workspace app-server must start with. The result equals what a local Codex terminal would use from the same arguments.</description>
 *     <dependencies>None.</dependencies>
 *     <constraints>A pure function of two strings. It never guesses: an argument that it cannot map with certainty makes the result not ok, and the terminal stays local with its original arguments. Precedence is the one of Codex 0.172 (docs/specs/CODEX_REMOTE_APP.md, "Policy mapping"): the dedicated flags (--sandbox, --ask-for-approval, --dangerously-bypass-approvals-and-sandbox) win over any -c override; among -c overrides the last one wins.</constraints>
 * </module_context>
 */

namespace AICliAgents\Services;

final class CodexRemotePolicy {

    public const SANDBOXES = ['read-only', 'workspace-write', 'danger-full-access'];
    /** "untrusted" is left out on purpose: Codex 0.172 refuses it as a config value, and the app-server takes its policy only from -c. */
    public const APPROVALS = ['on-request', 'on-failure', 'never'];

    /** Config keys that change the effective permissions in a way this mapper does not model. */
    private const UNMAPPED_KEY_PATTERN = '/^(approvals_reviewer|default_permissions|permission_profile|profile|sandbox_workspace_write|permissions|network)(\.|$)/';

    /**
     * @return array{ok:bool,sandbox:string,approval:string,reason:string}
     */
    public static function fromArgs(string $effectiveArgs, string $pluginArgs): array {
        $a = self::split($effectiveArgs);
        $b = self::split($pluginArgs);
        if ($a === null || $b === null) return self::no('the arguments cannot be split safely');
        $tokens = array_merge($a, $b);

        $dedSandbox = null;
        $dedApproval = null;
        $cSandbox = null;
        $cApproval = null;
        $bypass = false;
        $addDir = false;
        $n = count($tokens);
        for ($i = 0; $i < $n; $i++) {
            $t = $tokens[$i];
            if ($t === '--') break;
            if ($t === '' || $t[0] !== '-') continue;
            if ($t === '-s' || $t === '--sandbox') {
                if ($dedSandbox !== null || !isset($tokens[$i + 1])) return self::no('the sandbox flag is repeated or has no value');
                $dedSandbox = $tokens[++$i];
            } elseif (str_starts_with($t, '--sandbox=')) {
                if ($dedSandbox !== null) return self::no('the sandbox flag is repeated');
                $dedSandbox = substr($t, 10);
            } elseif ($t === '-a' || $t === '--ask-for-approval') {
                if ($dedApproval !== null || !isset($tokens[$i + 1])) return self::no('the approval flag is repeated or has no value');
                $dedApproval = $tokens[++$i];
            } elseif (str_starts_with($t, '--ask-for-approval=')) {
                if ($dedApproval !== null) return self::no('the approval flag is repeated');
                $dedApproval = substr($t, 19);
            } elseif ($t === '--dangerously-bypass-approvals-and-sandbox' || $t === '--yolo') {
                $bypass = true;
            } elseif (in_array($t, ['--full-auto', '--approve-for-me', '--not-so-yolo', '-p', '--profile'], true) || str_starts_with($t, '--profile=')) {
                return self::no("the option $t sets permissions in a way that is not mapped");
            } elseif ($t === '-c' || $t === '--config' || str_starts_with($t, '--config=')) {
                if ($t === '-c' || $t === '--config') {
                    if (!isset($tokens[$i + 1])) return self::no('the -c flag has no value');
                    $kv = $tokens[++$i];
                } else {
                    $kv = substr($t, 9);
                }
                $eq = strpos($kv, '=');
                if ($eq === false) return self::no('a -c value has no key=value form');
                $key = substr($kv, 0, $eq);
                // The shell filter compares the raw key. A key with a space is not mapped, so both sides always agree.
                if ($key === '' || preg_match('/\s/', $key) === 1) return self::no('a config key with a space is not mapped');
                $val = trim(substr($kv, $eq + 1));
                if (strlen($val) >= 2 && (($val[0] === '"' && substr($val, -1) === '"') || ($val[0] === "'" && substr($val, -1) === "'"))) $val = substr($val, 1, -1);
                if ($key === 'sandbox_mode') $cSandbox = $val;
                elseif ($key === 'approval_policy') $cApproval = $val;
                elseif (preg_match(self::UNMAPPED_KEY_PATTERN, $key) === 1) return self::no("the config key $key changes permissions in a way that is not mapped");
            } elseif ($t === '--add-dir') {
                $addDir = true;
                $i++;
            } elseif (str_starts_with($t, '--add-dir=')) {
                $addDir = true;
            } elseif ($t[0] === '-' && (strlen($t) < 2 || $t[1] !== '-') && strlen($t) > 2 && strpos('sacp', $t[1]) !== false) {
                return self::no("the glued short option $t is not mapped");
            }
        }

        if ($bypass && ($dedSandbox !== null || $dedApproval !== null)) return self::no('the bypass flag together with a sandbox or approval flag is not mapped');
        if ($bypass) {
            $sandbox = 'danger-full-access';
            $approval = 'never';
        } else {
            $sandbox = $dedSandbox ?? $cSandbox;
            $approval = $dedApproval ?? $cApproval;
        }
        if ($sandbox === null || $approval === null) return self::no('the arguments do not set both sandbox and approval, so Codex would read its config file');
        if (!in_array($sandbox, self::SANDBOXES, true)) return self::no("the sandbox value $sandbox is not mapped");
        if (!in_array($approval, self::APPROVALS, true)) return self::no("the approval value $approval is not mapped");
        if ($addDir && $sandbox !== 'danger-full-access') return self::no('--add-dir with a limited sandbox is not mapped');
        return ['ok' => true, 'sandbox' => $sandbox, 'approval' => $approval, 'reason' => ''];
    }

    /**
     * True when a config.toml sets a top-level `profile` (before the first table header). A profile can set its own
     * sandbox and approval, and this mapper does not model how it ranks against -c, so such a config is not shared.
     */
    public static function tomlSetsProfile(string $toml): bool {
        foreach (preg_split('/\R/', $toml) ?: [] as $line) {
            if (preg_match('/^\s*\[/', $line) === 1) return false;
            if (preg_match('/^\s*profile\s*=/', $line) === 1) return true;
        }
        return false;
    }

    /** @return array{ok:bool,sandbox:string,approval:string,reason:string} */
    private static function no(string $reason): array {
        return ['ok' => false, 'sandbox' => '', 'approval' => '', 'reason' => $reason];
    }

    /**
     * Split a shell-style argument line. Quotes group words. Anything that a shell would expand makes the split fail.
     * @return list<string>|null null when the text holds an expansion, an operator or an open quote
     */
    public static function split(string $line): ?array {
        $out = [];
        $cur = '';
        $has = false;
        $q = '';
        $len = strlen($line);
        for ($i = 0; $i < $len; $i++) {
            $c = $line[$i];
            if (strpos('$`\\', $c) !== false || $c === "\n" || $c === "\r" || $c === "\0") return null;
            if ($q !== '') {
                if ($c === $q) $q = '';
                else $cur .= $c;
                continue;
            }
            if ($c === '"' || $c === "'") { $q = $c; $has = true; continue; }
            if (strpos(";|&<>()*?[]{}~#!", $c) !== false) return null;
            if ($c === ' ' || $c === "\t") {
                if ($has || $cur !== '') { $out[] = $cur; $cur = ''; $has = false; }
                continue;
            }
            $cur .= $c;
        }
        if ($q !== '') return null;
        if ($has || $cur !== '') $out[] = $cur;
        return $out;
    }
}
