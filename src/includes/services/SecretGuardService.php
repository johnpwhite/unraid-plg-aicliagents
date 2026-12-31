<?php
/**
 * <module_context>
 *     <name>SecretGuardService</name>
 *     <description>Keeps vault credentials out of agent shells and redacts secret-shaped values from agent home artifacts before storage, backup, and scheduled live-home sweeps (docs/specs/SECRET_GUARD.md, Forgejo #1017).</description>
 *     <dependencies>GuardPolicy, SecretService, RedactionService, ConfigService, ProcessManager, ActivityService, EventLedger</dependencies>
 *     <constraints>Never logs a matched value. Snapshot redaction only touches a detached tree. A live artifact is not changed while it is open or its owner agent runs. Durable snapshot callers fail closed.</constraints>
 * </module_context>
 */

namespace AICliAgents\Services;

require_once __DIR__ . '/RedactionService.php';

final class SecretGuardService
{
    public static ?array $knownSecretsForTests = null;
    /** @var callable(string):bool|null */
    public static $agentRunningProbeForTests = null;
    /** @var callable(string):bool|null */
    public static $sqliteHeaderProbeForTests = null;
    /** @var callable(string,array):array|null */
    public static $sqliteScrubProbeForTests = null;
    /** @var callable(string):bool|null */
    public static $sqliteOwnerRunningProbeForTests = null;
    /** @var callable(string):?resource|null */
    public static $homeLockProbeForTests = null;
    /** @var callable():array|null Maps "device:inode" to true for open files. */
    public static $openFileInodesProbeForTests = null;
    /** @var callable(string):array|false|null */
    public static $fileStatProbeForTests = null;
    /** @var callable():bool|null */
    public static $runningAsRootProbeForTests = null;
    /** @var callable(string,int,int,int):bool|null */
    public static $fileMetadataRestoreProbeForTests = null;
    /** @var callable():int|null */
    public static $clockProbeForTests = null;

    private const SWEEP_LIMIT_KEY = 'secret_sweep_limit_seconds';
    // SECRET_GUARD.md "Sweep speed" (#1214): how fast the live sweep runs, how many files one run reads, and the off-peak hours.
    private const SPEED_KEY = 'secret_sweep_speed';
    private const BUDGET_KEY = 'secret_sweep_file_budget';
    private const OFFPEAK_START_KEY = 'secret_sweep_offpeak_start';
    private const OFFPEAK_END_KEY = 'secret_sweep_offpeak_end';
    /** @var int|null Test seam: the file budget of one sweep run, below the smallest real setting. */
    public static ?int $sweepFileBudgetForTests = null;
    private static int $scrubFilesRead = 0;
    private static ?int $scrubFileBudget = null;
    private const SNAPSHOT_LIMIT_KEY = 'secret_snapshot_limit_seconds';
    /** Increment when the secret matching or redaction rules change. */
    private const REDACTION_RULE_VERSION = 2;
    private const REDACTION_PATTERNS = [
        'private_key' => '/-----BEGIN [A-Z0-9 ]*PRIVATE KEY(?: BLOCK)?-----.*?(?:-----END [A-Z0-9 ]*PRIVATE KEY(?: BLOCK)?-----|\\z)/s',
        'github_pat' => '/\\bgithub_pat_[A-Za-z0-9_]{8,}\\b/',
        'ghp' => '/\\bghp_[A-Za-z0-9_]{8,}\\b/',
        'gho' => '/\\bgho_[A-Za-z0-9_]{8,}\\b/',
        'ghu' => '/\\bghu_[A-Za-z0-9_]{8,}\\b/',
        'ghs' => '/\\bghs_[A-Za-z0-9_]{8,}\\b/',
        'ghr' => '/\\bghr_[A-Za-z0-9_]{8,}\\b/',
        'sk_ant' => '/\\bsk-ant-[A-Za-z0-9_-]{8,}\\b/',
        'sk' => '/\\bsk-[A-Za-z0-9_-]{8,}\\b/',
        'slack' => '/\\bxox[abpr]-[A-Za-z0-9-]{8,}\\b/',
        'aws' => '/\\bAKIA[0-9A-Z]{16}\\b/',
        'glpat' => '/\\bglpat-[A-Za-z0-9_-]{8,}\\b/',
    ];
    private const REDACTION_PATTERN_MARKERS = [
        'private_key' => '-----BEGIN ', 'github_pat' => 'github_pat_', 'ghp' => 'ghp_', 'gho' => 'gho_',
        'ghu' => 'ghu_', 'ghs' => 'ghs_', 'ghr' => 'ghr_', 'sk_ant' => 'sk-ant-', 'sk' => 'sk-',
        'slack' => 'xox', 'aws' => 'AKIA', 'glpat' => 'glpat-',
    ];
    private static ?int $scrubStartedAt = null;
    private static ?int $scrubLimitSeconds = null;
    private static ?int $sweepRunStartedAt = null;
    /** @var callable():array|null The workspace sessions (each with id and agentId), in place of ConfigService::getWorkspaces(). */
    public static $workspacesProbeForTests = null;
    /**
     * #1136: the agent ids of the workspaces that run, found once for each live scrub. Without it each file under an agent
     * folder read the workspace list and asked ProcessManager about every workspace (about 0.3 s on prod02), so a full
     * rescan of a large home could not finish in its time limit.
     * @var array<string,true>|null
     */
    private static ?array $runningAgentsMemo = null;
    private static bool $runningAgentsMemoActive = false;
    private const INTERVAL_KEY = 'secret_sweep_interval_minutes';
    private const CONFIG_MCP_PATHS = [
        '.claude.json', '.gemini/settings.json', '.qwen/settings.json',
        '.config/opencode/opencode.json', '.local/share/opencode2-xdg/config/opencode/opencode.json',
        '.config/kilo/kilo.jsonc', '.gemini/config/mcp_config.json', '.factory/mcp.json',
        '.config/nanocoder/.mcp.json', '.pi/agent/mcp.json', '.copilot/mcp-config.json',
        '.codex/config.toml', '.config/goose/config.yaml', '.grok/config.toml', '.kimi-code/mcp.json',
        '.config/muse/settings.json',
    ];

    /** The ends that make a file a copy of a config file ("settings.json.bak", ".claude.json.backup.1700000000000", "config.toml.orig"). */
    private const CONFIG_COPY_SUFFIX_RE = '/^(?:bak|backup[^\/]*|orig|old|save|saved|corrupted[^\/]*|\d{6,})$/iD';

    /**
     * #1126 M1: is this path (relative to the home) an agent's own copy of a config file of CONFIG_MCP_PATHS? Claude Code keeps
     * `~/.claude.json.backup`, `~/.claude.json.corrupted.<time>` and `~/.claude/backups/.claude.json.backup.<time>`; other agents leave
     * `.bak`, `.orig` and like files next to the file. A resolved vault value that the Config Hub wrote earlier can sit in such a copy.
     * Only the name is looked at; nothing is read.
     */
    public static function isConfigCopy(string $relative): bool
    {
        $relative = ltrim(str_replace('\\', '/', $relative), '/');
        if (preg_match('#^\.claude/backups/[^/]*\.claude\.json[^/]*$#D', $relative) === 1) return true;
        $dir = dirname($relative);
        $base = basename($relative);
        foreach (self::CONFIG_MCP_PATHS as $path) {
            if (dirname($path) !== $dir) continue;
            $name = basename($path);
            if (strlen($base) <= strlen($name) + 1 || strncmp($base, $name . '.', strlen($name) + 1) !== 0) continue;
            if (preg_match(self::CONFIG_COPY_SUFFIX_RE, substr($base, strlen($name) + 1)) === 1) return true;
        }
        return false;
    }

    /**
     * #1126 M1: the copies of config files that exist in a home, as paths relative to it. Looks at the folders of CONFIG_MCP_PATHS and
     * `.claude/backups` one level deep. No link is followed.
     * @return list<string>
     */
    public static function configCopyFiles(string $root): array
    {
        $root = rtrim($root, '/');
        $dirs = ['.claude/backups' => true];
        foreach (self::CONFIG_MCP_PATHS as $path) $dirs[dirname($path)] = true;
        $out = [];
        foreach (array_keys($dirs) as $dir) {
            $abs = $dir === '.' ? $root : $root . '/' . $dir;
            if (!is_dir($abs) || is_link($abs)) continue;
            foreach (@scandir($abs) ?: [] as $entry) {
                if ($entry === '.' || $entry === '..') continue;
                $relative = $dir === '.' ? $entry : $dir . '/' . $entry;
                if (!self::isConfigCopy($relative)) continue;
                $file = $root . '/' . $relative;
                if (is_file($file) && !is_link($file)) $out[$relative] = true;
            }
        }
        return array_keys($out);
    }

    /**
     * #1126 M1: scrub the copies of config files in a home: the exact vault values and the token patterns, like the live sweep. The
     * Config Hub migration calls it, because it rewrites only the live files. It does not look at the sweep switch: it removes what an
     * older version of the plugin wrote. A copy with an old, since changed value is not found (the vault holds only the current values).
     * @return array{ok:bool,changed:list<string>,failed:list<string>}
     */
    public static function scrubConfigCopies(string $root): array
    {
        $known = self::knownSecrets();
        $changed = [];
        $failed = [];
        foreach (self::configCopyFiles($root) as $relative) {
            $file = rtrim($root, '/') . '/' . $relative;
            $stat = self::fileStat($file);
            if ($stat === false) { $failed[] = $relative; continue; }
            $r = self::scrubTextFile($file, $known, $stat, false);
            if (empty($r['ok'])) $failed[] = $relative;
            elseif (!empty($r['changed'])) $changed[] = $relative;
        }
        return ['ok' => $failed === [], 'changed' => $changed, 'failed' => $failed];
    }

    /** Find the protection policy for one workspace path. Unknown workspaces use the server default. */
    public static function enabledForPath(string $protection, ?string $path, string $agentId): bool
    {
        $config = ConfigService::getConfig();
        foreach ((ConfigService::getWorkspaces()['sessions'] ?? []) as $workspace) {
            if (!is_array($workspace) || (string)($workspace['agentId'] ?? '') !== $agentId) continue;
            if (self::normalPath((string)($workspace['path'] ?? '')) !== self::normalPath((string)$path)) continue;
            $effective = GuardPolicy::effectiveForLaunch($workspace, $config);
            return (bool)($effective[$protection] ?? false);
        }
        $defaults = GuardPolicy::serverDefaults(false, $config);
        return (bool)($defaults[$protection] ?? false);
    }

    /**
     * Words that make a general variable look like a secret (HELPER_SECRET_GUARD.md R4). A name is split into words at an
     * underscore and at a lower-to-upper letter change, and a word matches as a whole word (a trailing S is allowed:
     * TOKENS, CREDENTIALS). So GIT_AUTHOR_NAME (the word AUTHOR) does not match, and MY_AUTH_KEY (the word AUTH) does.
     * A pair of words (API KEY, PRIVATE KEY) matches as one.
     */
    public const SECRET_WORDS = ['TOKEN', 'SECRET', 'PASSWORD', 'PASSWD', 'APIKEY', 'CREDENTIAL', 'AUTH', 'OAUTH'];
    public const SECRET_WORD_PAIRS = [['API', 'KEY'], ['PRIVATE', 'KEY']];
    /** A vault value shorter than this is not matched against a general variable (too many false hits). */
    public const MIN_VAULT_MATCH_LEN = 6;

    /**
     * HELPER_SECRET_GUARD.md R3, R5: the vault key names that one workspace may get, or null when the protection `helperSecrets`
     * does not apply to it. With a workspace id the record of THAT id decides (its protection record on the host, even when the
     * store record is missing or edited); without an id, every record with the same path and agent is used. The strictest record
     * wins: any record with the protection on filters, and the lists intersect. The list comes from the protection record on the
     * host (`_guardSecretAllow`), never from the workspace store.
     * @return list<string>|null
     */
    /**
     * #1284: the names of the workspace's OWN secrets that a person let the agent use (a request fill, or the switch "Agent may use
     * this now"). It is a separate list from the shared-store list (helperSecretFilter): a name here passes the filter of the
     * workspace's own secret file and never opens the shared vault or a general variable.
     * @return list<string>
     */
    public static function helperOwnSecretAllow(?string $path, string $agentId, ?string $workspaceId = null): array
    {
        $out = null;
        foreach ((array)(ConfigService::getWorkspaces()['sessions'] ?? []) as $workspace) {
            if (!is_array($workspace)) continue;
            $match = ($workspaceId !== null && $workspaceId !== '')
                ? (string)($workspace['id'] ?? '') === $workspaceId
                : ((string)($workspace['agentId'] ?? '') === $agentId && self::normalPath((string)($workspace['path'] ?? '')) === self::normalPath((string)$path));
            if (!$match) continue;
            $trusted = GuardRecordStore::trustedRecord($workspace);
            $list = array_values(array_filter((array)($trusted['_guardSecretOwnAllow'] ?? []), 'is_string'));
            $out = $out === null ? $list : array_values(array_intersect($out, $list));
        }
        return $out ?? [];
    }

    public static function helperSecretFilter(?string $path, string $agentId, ?string $workspaceId = null): ?array
    {
        $config = ConfigService::getConfig();
        $records = null;
        $sessions = (array)(ConfigService::getWorkspaces()['sessions'] ?? []);
        if ($workspaceId !== null && $workspaceId !== '' && GuardRecordStore::path($workspaceId) !== '') {
            foreach ($sessions as $workspace) {
                if (is_array($workspace) && (string)($workspace['id'] ?? '') === $workspaceId) { $records = [$workspace]; break; }
            }
            // The store record is gone or renamed: the host-side protection record still decides.
            if ($records === null && GuardRecordStore::read($workspaceId) !== null) {
                $records = [['id' => $workspaceId, 'path' => (string)$path, 'agentId' => $agentId]];
            }
        }
        if ($records === null) {
            $records = [];
            foreach ($sessions as $workspace) {
                if (!is_array($workspace)) continue;
                if ((string)($workspace['agentId'] ?? '') === $agentId && self::normalPath((string)($workspace['path'] ?? '')) === self::normalPath((string)$path)) $records[] = $workspace;
            }
        }
        $allow = null;
        foreach ($records as $workspace) {
            $trusted = GuardRecordStore::trustedRecord($workspace);
            $effective = GuardPolicy::effectiveForLaunch($workspace, $config);
            if (empty($effective['helperSecrets'])) continue;
            $list = array_values(array_filter((array)($trusted['_guardSecretAllow'] ?? []), 'is_string'));
            $allow = $allow === null ? $list : array_values(array_intersect($allow, $list));
        }
        return $allow;
    }

    /** The words of a variable name: split at "_" and at a lower-to-upper letter change, upper case. @return list<string> */
    public static function nameWords(string $name): array
    {
        $spaced = (string)preg_replace('/([a-z0-9])([A-Z])/', '$1_$2', $name);
        $out = [];
        foreach (explode('_', strtoupper($spaced)) as $w) if ($w !== '') $out[] = $w;
        return $out;
    }

    /** Does the NAME alone look like a secret (R4)? */
    public static function secretLookingName(string $name): bool
    {
        $words = self::nameWords($name);
        foreach ($words as $i => $w) {
            $base = (strlen($w) > 3 && substr($w, -1) === 'S') ? substr($w, 0, -1) : $w;
            if (in_array($w, self::SECRET_WORDS, true) || in_array($base, self::SECRET_WORDS, true)) return true;
            foreach (self::SECRET_WORD_PAIRS as [$a, $b]) {
                if ($w === $a && isset($words[$i + 1]) && ($words[$i + 1] === $b || $words[$i + 1] === $b . 'S')) return true;
            }
        }
        return false;
    }

    /**
     * R4: does a general variable look like a secret? Its name holds a secret word (see SECRET_WORDS), its value has a token shape
     * of redactText(), or its value equals a vault value of at least MIN_VAULT_MATCH_LEN characters.
     * @param array<string,bool> $vaultValues value => true
     */
    public static function looksLikeSecretVar(string $name, string $value, array $vaultValues = []): bool
    {
        if (self::secretLookingName($name)) return true;
        if ($value === '') return false;
        if (strlen($value) >= self::MIN_VAULT_MATCH_LEN && isset($vaultValues[$value])) return true;
        return self::redactText($value, [])['counts'] !== [];
    }

    /**
     * The vault values (global vault and the workspace vault) that a general variable is compared with. Host side, full vault.
     * Values shorter than MIN_VAULT_MATCH_LEN are left out.
     * @return array<string,bool> value => true
     */
    public static function vaultValueSet(?string $path, string $agentId): array
    {
        $out = [];
        $add = static function (array $map) use (&$out): void {
            foreach ($map as $v) {
                $v = (string)$v;
                if (strlen($v) >= self::MIN_VAULT_MATCH_LEN) $out[$v] = true;
            }
        };
        $add(SecretService::getAgentSecrets());
        if ($path !== null && $path !== '' && $agentId !== '') $add(SecretService::getWorkspaceSecrets($path, $agentId));
        return $out;
    }

    /**
     * Drop the general variables that look like a secret and are not in the allow list.
     * @param array<string,mixed> $map
     * @param list<string> $allow
     * @param array<string,bool> $known
     * @return array<string,mixed>
     */
    public static function filterGeneralVars(array $map, array $allow, array $known): array
    {
        $out = [];
        foreach ($map as $k => $v) {
            if (!in_array((string)$k, $allow, true) && self::looksLikeSecretVar((string)$k, is_scalar($v) ? (string)$v : '', $known)) continue;
            $out[$k] = $v;
        }
        return $out;
    }

    /** A home is shared by several workspaces. Keep the strictest stored workspace policy for that home. */
    public static function enabledForHome(string $protection, string $user = ''): bool
    {
        $config = ConfigService::getConfig();
        $found = false;
        foreach ((ConfigService::getWorkspaces()['sessions'] ?? []) as $workspace) {
            if (!is_array($workspace)) continue;
            if ($user !== '' && isset($workspace['user']) && (string)$workspace['user'] !== $user) continue;
            $found = true;
            $effective = GuardPolicy::effectiveForLaunch($workspace, $config);
            if (!empty($effective[$protection])) return true;
        }
        if ($found) return false;
        return (bool)(GuardPolicy::serverDefaults(false, $config)[$protection] ?? false);
    }

    /** A supported local MCP projector carries a per-server environment map. Unknown future vendors use the warned fallback. */
    public static function supportsMcpEnvironment(string $agentId): bool
    {
        if ($agentId === '' || $agentId === 'terminal') return false;
        $vendors = Hub\HubProjector::supportedVendors();
        return isset($vendors[$agentId])
            && !Hub\HubProjector::isMcpExempt($agentId)
            && $vendors[$agentId]->supportsServerEnvironment();
    }

    public static function shellFallbackNotice(string $agentId): bool
    {
        return $agentId !== '' && $agentId !== 'terminal' && !self::supportsMcpEnvironment($agentId);
    }

    /**
     * #1133: the key names whose VALUE is redacted when it is a non-empty string (case-insensitive, exact names only: `token_type`
     * and `password_hint` are not keys of this list).
     */
    public const SECRET_FIELD_KEYS = ['client_secret', 'api_token', 'auth_token', 'access_token', 'refresh_token', 'private_key',
        'api_key', 'apikey', 'password', 'passwd', 'secret', 'token', 'pass'];
    public const SECRET_FIELD_MARKER = '[REDACTED:secret_field]';

    /**
     * #1133: does the secret-field rule apply to this file of a home (a path relative to the home)? Only to a chat store:
     * a `.jsonl`, a log, a `.out` file, a Codex shell snapshot, and a `.json` under sessions, chats or conversations. Never to a
     * file of CONFIG_MCP_PATHS and never to any other agent configuration or unknown file: their literal keys are live settings
     * (an `apiKey` of OpenCode, an `api_key` of a Codex profile), and a restored home must still start the agent. SQLite stores are
     * chat stores and use the rule in scrubSqlite().
     */
    public static function fieldRedactionApplies(string $relative): bool
    {
        $relative = ltrim(str_replace('\\', '/', $relative), '/');
        if (in_array($relative, self::CONFIG_MCP_PATHS, true) || self::isConfigCopy($relative)) return false;
        if (strpos($relative, '.codex/shell_snapshots/') === 0) return true;
        $base = basename($relative);
        if (substr($base, -6) === '.jsonl' || substr($base, -4) === '.out' || substr($base, -4) === '.log') return true;
        return substr($relative, -5) === '.json' && preg_match('#/(?:sessions|chats|conversations)/#', '/' . $relative) === 1;
    }

    /** Values that are no secret: a placeholder, a variable reference, an earlier marker, or an empty word. */
    private static function fieldValueIsPlaceholder(string $value): bool
    {
        $v = trim($value, " \t\"'");
        if ($v === '') return true;
        if (strncmp($v, '[REDACTED', 9) === 0 || strncmp($v, '{', 1) === 0 || strncmp($v, '${', 2) === 0 || $v[0] === '$' || $v[0] === '<' || $v[0] === '%') return true;
        if (stripos($v, 'env:') === 0) return true;
        // GitHub #60: a YAML reference such as `!secret wifi_password` (Home Assistant, ESPHome) names a secret and is none; a row of stars is an earlier mask.
        if (preg_match('/^!(?:secret|env_var|env|include|vault|ref|reference)(?:\s|$)/i', $v) === 1 || trim($v, '*') === '') return true;
        return in_array(strtolower($v), ['null', 'none', 'true', 'false', '~'], true);
    }

    /**
     * #1133: redact the value of a key such as password, api_key or refresh_token in a pasted config. Forms: JSON `"key": "value"`
     * (also with single quotes), the same JSON inside a JSON string (`\"key\":\"value\"`, any number of backslashes), YAML
     * `key: value` and INI or env `key=value`. A value that is a placeholder or a number or a boolean is kept. Returns the text and
     * the number of values that were replaced. With $keepLength the text keeps its exact number of bytes (see redactBlob()).
     * @return array{0:string,1:int}
     */
    public static function redactSecretFields(string $text, bool $keepLength = false): array
    {
        $count = 0;
        $keys = implode('|', array_map(static fn(string $k): string => preg_quote($k, '~'), self::SECRET_FIELD_KEYS));
        $marker = static fn(int $length): string => $keepLength ? self::maskOfLength(self::SECRET_FIELD_MARKER, $length) : self::SECRET_FIELD_MARKER;
        $apply = static function (string $pattern, callable $cb) use (&$text): void {
            $out = preg_replace_callback($pattern, $cb, $text);
            if (is_string($out)) $text = $out;
        };
        // JSON (or a Python dict) on one line: "key": "value" with escapes inside the value.
        $apply('~(?<q>["\'])(?<k>' . $keys . ')\k<q>(?<sep>\s*:\s*)\k<q>(?<v>(?:(?!\k<q>)[^\\\\\n]|\\\\.)+)\k<q>~i',
            static function (array $m) use (&$count, $marker): string {
                if (self::fieldValueIsPlaceholder($m['v'])) return $m[0];
                $count++;
                return $m['q'] . $m['k'] . $m['q'] . $m['sep'] . $m['q'] . $marker(strlen($m['v'])) . $m['q'];
            });
        // The same JSON inside a JSON string: \"key\":\"value\" (one or more backslashes before each quote).
        $apply('~(?<pre>\\\\+")(?<k>' . $keys . ')(?<mid>\\\\+"\s*:\s*\\\\+")(?!\\\\+")(?<v>[^\n]+?)(?<post>\\\\+")~i',
            static function (array $m) use (&$count, $marker): string {
                if (self::fieldValueIsPlaceholder($m['v'])) return $m[0];
                $count++;
                return $m['pre'] . $m['k'] . $m['mid'] . $marker(strlen($m['v'])) . $m['post'];
            });
        // YAML, INI and env lines: key: value, key = value (the value may be quoted).
        $apply('~(?<pre>^|[\s,{(;])(?<k>' . $keys . ')(?<sep>[ \t]*[:=][ \t]*)(?<v>"[^"\n]+"|\'[^\'\n]+\'|[^\s"\',}\];#<{$\[%][^\s,}\];#]*)~im',
            static function (array $m) use (&$count, $marker): string {
                if (self::fieldValueIsPlaceholder($m['v'])) return $m[0];
                $count++;
                $q = ($m['v'][0] === '"' || $m['v'][0] === "'") ? $m['v'][0] : '';
                return $m['pre'] . $m['k'] . $m['sep'] . $q . $marker(strlen($m['v']) - 2 * strlen($q)) . $q;
            });
        return [$text, $count];
    }

    /**
     * Redact token shapes and exact vault values. Return the safe text and counts by marker type. With $fields true (a chat store:
     * SQLite rows, sessions, .jsonl, logs, shell snapshots; see fieldRedactionApplies()) the value of a plain secret key such as
     * password or api_key is redacted too (#1133). The default is false: an agent configuration file keeps its literal keys.
     * Exact secret values are treated as literal strings, never as regular expressions.
     * @return array{text:string,counts:array<string,int>}
     */
    public static function redactText(string $text, ?array $knownSecrets = null, bool $fields = false): array
    {
        $knownSecrets = $knownSecrets ?? self::knownSecrets();
        return self::redactTextWithValues($text, self::knownSecretValues($knownSecrets), $fields);
    }

    /** @param array<string,true> $values @return array{text:string,counts:array<string,int>} */
    private static function redactTextWithValues(string $text, array $values, bool $fields = false, bool $keepLength = false): array
    {
        /** @var array<string,int> $counts */
        $counts = [];
        foreach (self::REDACTION_PATTERNS as $type => $pattern) {
            if (strpos($text, self::REDACTION_PATTERN_MARKERS[$type]) === false) continue;
            $n = 0;
            $marker = '[REDACTED:' . $type . ']';
            $text = $keepLength
                ? (string)preg_replace_callback($pattern, static fn(array $m): string => self::maskOfLength($marker, strlen($m[0])), $text, -1, $n)
                : (string)preg_replace($pattern, $marker, $text, -1, $n);
            if ($n > 0) $counts[$type] = ($counts[$type] ?? 0) + $n;
        }
        // #1133: the value of a key such as password, api_key or refresh_token in a pasted config (its own marker type).
        if ($fields && self::mayContainSecretField($text)) {
            [$text, $fieldCount] = self::redactSecretFields($text, $keepLength);
            if ($fieldCount > 0) $counts['secret_field'] = ($counts['secret_field'] ?? 0) + $fieldCount;
        }

        foreach (array_keys($values) as $value) {
            // A clean line needs no replacement allocation. This keeps each known value from
            // copying a long session line when its marker does not occur in that line.
            if (strpos($text, $value) === false) continue;
            $n = 0;
            $value = (string)$value;
            $text = str_replace($value, $keepLength ? self::maskOfLength('[REDACTED:vault]', strlen($value)) : '[REDACTED:vault]', $text, $n);
            if ($n > 0) $counts['vault'] = ($counts['vault'] ?? 0) + $n;
        }
        return ['text' => $text, 'counts' => $counts];
    }

    /** The marker with stars up to the wanted length, or only stars when the marker does not fit. */
    private static function maskOfLength(string $marker, int $length): string
    {
        return strlen($marker) <= $length ? str_pad($marker, $length, '*') : str_repeat('*', max(0, $length));
    }

    /**
     * GitHub #60: redact a binary value of a database without a change of its length. Antigravity CLI keeps its conversations as
     * Protocol Buffers: each text has its length in front of it. A longer marker made such a value unreadable, and the conversation
     * could not go on. So every mask here has the exact length of what it replaces, and in a Protocol Buffers value it stays inside
     * one text: a guess such as "password: ..." must not run into the bytes that follow the text.
     * @param array<string,true> $values @return array{text:string,counts:array<string,int>}
     */
    private static function redactBlob(string $data, array $values): array
    {
        /** @var array<string,int> $counts */
        $counts = [];
        $text = self::redactProtoMessage($data, $values, $counts, 0) ?? self::redactBlobPart($data, $values, $counts);
        // A known secret is exact, so it is safe anywhere: also when a text looked like a message by chance.
        foreach (array_keys($values) as $value) {
            $value = (string)$value;
            if (strpos($text, $value) === false) continue;
            $n = 0;
            $text = str_replace($value, self::maskOfLength('[REDACTED:vault]', strlen($value)), $text, $n);
            $counts['vault'] = ($counts['vault'] ?? 0) + $n;
        }
        // The rule of this method. If it is ever broken, the value stays as it was: a readable conversation goes first.
        return strlen($text) === strlen($data) ? ['text' => $text, 'counts' => $counts] : ['text' => $data, 'counts' => []];
    }

    /** One part of a binary value that is no message: plain text gets every rule, other bytes only the token shapes and the known secrets. */
    private static function redactBlobPart(string $data, array $values, array &$counts): string
    {
        $isText = preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', $data) === 0 && preg_match('//u', $data) === 1;
        $r = self::redactTextWithValues($data, $values, $isText, true);
        foreach ($r['counts'] as $kind => $n) $counts[$kind] = ($counts[$kind] ?? 0) + $n;
        return $r['text'];
    }

    /** The value with its texts redacted, or null when the bytes are not one complete Protocol Buffers message. */
    private static function redactProtoMessage(string $data, array $values, array &$counts, int $depth): ?string
    {
        $end = strlen($data);
        if ($end === 0 || $depth > 40) return null;
        // First the frame alone, so that a text is refused before any work is done on it.
        $parts = [];
        $at = 0;
        while ($at < $end) {
            $tag = self::protoVarint($data, $at, $end);
            if ($tag === null || ($tag >> 3) < 1 || ($tag >> 3) > 536870911) return null;
            switch ($tag & 7) {
                case 0: if (self::protoVarint($data, $at, $end) === null) return null; break;
                case 1: $at += 8; break;
                case 5: $at += 4; break;
                case 2:
                    $length = self::protoVarint($data, $at, $end);
                    if ($length === null || $length < 0 || $length > $end - $at) return null;
                    if ($length > 0) $parts[] = [$at, $length];
                    $at += $length;
                    break;
                default: return null;
            }
        }
        if ($at !== $end) return null;
        $out = '';
        $from = 0;
        foreach ($parts as [$start, $length]) {
            $part = substr($data, $start, $length);
            $out .= substr($data, $from, $start - $from)
                . (self::redactProtoMessage($part, $values, $counts, $depth + 1) ?? self::redactBlobPart($part, $values, $counts));
            $from = $start + $length;
        }
        return $out . substr($data, $from);
    }

    /** The number at $at (moved past it), or null when it is not complete. */
    private static function protoVarint(string $data, int &$at, int $end): ?int
    {
        $value = 0;
        for ($shift = 0; $shift < 70; $shift += 7) {
            if ($at >= $end) return null;
            $byte = ord($data[$at++]);
            if ($shift < 63) $value |= ($byte & 0x7F) << $shift;
            if ($byte < 0x80) return $value;
        }
        return null;
    }

    /** @param array<string,string> $knownSecrets @return array<string,true> */
    private static function knownSecretValues(array $knownSecrets): array
    {
        $values = [];
        foreach ($knownSecrets as $value) {
            $value = (string)$value;
            if ($value === '') continue;
            $values[$value] = true;
            foreach (preg_split('/\R/', $value) ?: [] as $line) {
                if (strlen($line) >= RedactionService::MIN_VALUE_LEN) $values[$line] = true;
            }
            // SQLite .dump doubles apostrophes inside SQL string literals.
            $escaped = str_replace("'", "''", $value);
            if ($escaped !== $value) $values[$escaped] = true;
        }
        uksort($values, static fn(string $a, string $b): int => strlen($b) <=> strlen($a));
        return $values;
    }

    private static function mayContainSecretField(string $text): bool
    {
        $keys = implode('|', array_map(static fn(string $key): string => preg_quote($key, '~'), self::SECRET_FIELD_KEYS));
        return preg_match('~(?:' . $keys . ')~i', $text) === 1;
    }

    /** Scrub a detached snapshot tree. A failure means its caller must not persist it. */
    public static function scrubSnapshot(string $root, string $user = '', array $initialSkipped = [], string $scope = 'snapshot'): array
    {
        if (!self::enabledForHome('secretSnapshot', $user)) {
            return ['ok' => true, 'changed' => [], 'counts' => [], 'skipped' => []];
        }
        if (!in_array($scope, ['snapshot', 'backup'], true)) $scope = 'snapshot';
        $result = self::scrubTree($root, true, $scope, $user);
        foreach ($initialSkipped as $file) {
            $file = (string)$file;
            if ($file !== '' && !in_array($file, $result['skipped'], true)) $result['skipped'][] = $file;
        }
        if ($initialSkipped !== []) self::recordSummary($scope, ['ok' => (bool)$result['ok'], 'changed' => $result['changed'], 'counts' => $result['counts'], 'skipped' => $result['skipped']], $user);
        return $result;
    }

    /** Scrub one live home. Open SQLite stores are skipped; no live database is opened or changed. */
    public static function sweepLiveHome(string $root, string $user = ''): array
    {
        if (!self::enabledForHome('secretSweep', $user)) {
            return ['ok' => true, 'changed' => [], 'counts' => [], 'skipped' => []];
        }
        $locks = self::acquireSweepLocks($user);
        if ($locks === false) {
            $result = ['ok' => true, 'changed' => [], 'counts' => [], 'skipped' => ['home (storage lock held)']];
            self::recordSummary('sweep', $result);
            return $result;
        }
        try {
            return self::scrubTree($root, false, 'sweep', $user);
        } finally {
            foreach (array_reverse($locks) as $lock) {
                if (is_resource($lock)) { flock($lock, LOCK_UN); fclose($lock); }
            }
        }
    }

    /** Take the same per-home mount and bake locks as storage operations, without waiting. */
    private static function acquireSweepLocks(string $user): array|false
    {
        if (self::$homeLockProbeForTests !== null) {
            $lock = (self::$homeLockProbeForTests)($user);
            return is_resource($lock) ? [$lock] : false;
        }
        $safe = preg_replace('/[^A-Za-z0-9_.-]/', '_', $user) ?: 'root';
        $paths = [
            rtrim(SecretPaths::stateRoot(), '/') . '/home_mount_' . $safe . '.lock',
            '/var/run/aicli-bake-home-' . $safe . '.lock',
        ];
        $locks = [];
        foreach ($paths as $path) {
            $fp = @fopen($path, 'c');
            if (!$fp || !flock($fp, LOCK_EX | LOCK_NB)) {
                if ($fp) fclose($fp);
                foreach (array_reverse($locks) as $held) { flock($held, LOCK_UN); fclose($held); }
                return false;
            }
            $locks[] = $fp;
        }
        return $locks;
    }

    /** Stage changed text candidates from a mounted home view for a pseudo-file bake. */
    public static function stageTextFiles(string $root, string $stage, string $user = ''): array
    {
        $realRoot = realpath($root);
        if ($realRoot === false || !is_dir($realRoot) || is_link($root) || !is_dir($stage)) {
            return self::textStageFailure($user, 'home', 'home_unavailable');
        }
        self::beginScrub('snapshot');
        $known = self::knownSecrets();
        $knownValues = self::knownSecretValues($known);
        $files = [];
        $counts = [];
        foreach (self::candidateFiles($realRoot) as $file) {
            $rel = substr($file, strlen($realRoot) + 1);
            // A database path is known from its store path or suffix. Do not
            // open it here; the SQLite staging pass owns detached copies.
            // #1064: an extensionless file under a store counts as a database only
            // when its 16-byte header says SQLite; a text file there (OWNERS) is text.
            if (self::isSqliteCandidate($rel, $file)) {
                if (preg_match('/\.(?:db|sqlite|sqlite3)$/i', basename($rel)) !== 1) {
                    return self::textStageFailure($user, $rel, 'sqlite_unstaged');
                }
                continue;
            }
            if (strpbrk($rel, "\r\n") !== false) return self::textStageFailure($user, $rel, 'unsafe_filename');
            if (self::deadlineExceeded()) return self::textStageFailure($user, $rel, 'scrub_deadline_exceeded');
            $stat = self::fileStat($file);
            if ($stat === false || (($stat['mode'] & 0170000) !== 0100000)) continue;
            $dest = rtrim($stage, '/') . '/' . $rel;
            if (!is_dir(dirname($dest)) && !@mkdir(dirname($dest), 0700, true)) {
                return self::textStageFailure($user, $rel, 'stage_write_failed');
            }
            $tmp = @tempnam(dirname($dest), '.secret-guard-');
            if ($tmp === false) return self::textStageFailure($user, $rel, 'stage_write_failed');
            $result = self::redactTextFileToPath($file, $tmp, $known, $stat, self::fieldRedactionApplies($rel), $knownValues);
            if (empty($result['ok'])) {
                @unlink($tmp);
                return self::textStageFailure($user, $rel, self::deadlineExceeded() ? 'scrub_deadline_exceeded' : 'text_read_failed');
            }
            if (empty($result['changed'])) {
                @unlink($tmp);
                continue;
            }
            if (!@chmod($tmp, $stat['mode'] & 07777) || !@rename($tmp, $dest)) {
                @unlink($tmp);
                return self::textStageFailure($user, $rel, 'stage_write_failed');
            }
            $after = self::fileStat($file);
            if ($after === false || $after['ino'] !== $stat['ino'] || $after['size'] !== $stat['size'] || $after['mtime'] !== $stat['mtime']) {
                @unlink($dest);
                return self::textStageFailure($user, $rel, 'text_changed_during_scan');
            }
            $files[] = $rel;
            foreach ($result['counts'] as $type => $count) $counts[$type] = ($counts[$type] ?? 0) + $count;
        }
        if (self::deadlineExceeded()) {
            return self::textStageFailure($user, $rel ?? 'home', 'scrub_deadline_exceeded');
        }
        self::recordSummary('snapshot', ['ok' => true, 'changed' => $files, 'skipped' => [], 'counts' => $counts], $user);
        return ['ok' => true, 'files' => $files, 'counts' => $counts];
    }

    /** Redact a detached SQLite file supplied by an Online Backup API stage. */
    public static function scrubDetachedSqlite(string $file, string $relative = '', string $user = ''): array
    {
        if (!is_file($file) || is_link($file)) {
            $name = $relative !== '' ? $relative : basename($file);
            self::recordSummary('snapshot', ['ok' => false, 'changed' => [], 'skipped' => [$name], 'counts' => [], 'error' => 'sqlite_file_unavailable'], $user);
            return ['ok' => false, 'changed' => false, 'counts' => [], 'error' => 'sqlite_file_unavailable'];
        }
        self::beginScrub('snapshot');
        if (!self::isSqlite($file)) {
            $result = ['ok' => false, 'changed' => false, 'counts' => [], 'error' => 'sqlite_invalid'];
            self::recordSummary('snapshot', ['ok' => false, 'changed' => [], 'skipped' => [$relative !== '' ? $relative : basename($file)], 'counts' => [], 'error' => $result['error']], $user);
            return $result;
        }
        $result = self::scrubSqlite($file, self::knownSecrets());
        if (!empty($result['changed']) || empty($result['ok'])) {
            $name = $relative !== '' ? $relative : basename($file);
            self::recordSummary('snapshot', ['ok' => (bool)$result['ok'], 'changed' => !empty($result['changed']) ? [$name] : [], 'skipped' => empty($result['ok']) ? [$name] : [], 'counts' => $result['counts'] ?? [], 'error' => $result['error'] ?? 'sqlite_redaction_failed'], $user);
        }
        return $result;
    }

    /** @return array{ok:bool,changed:list<string>,counts:array<string,int>,skipped:list<string>,error?:string} */
    public static function scrubTree(string $root, bool $detached, string $scope = 'snapshot', string $user = ''): array
    {
        $realRoot = realpath($root);
        if ($realRoot === false || !is_dir($realRoot) || is_link($root)) {
            $failure = ['ok' => false, 'changed' => [], 'counts' => [], 'skipped' => ['home'], 'error' => 'home_unavailable'];
            self::recordSummary($scope, $failure, $user);
            return $failure;
        }
        $known = self::knownSecrets();
        $knownValues = self::knownSecretValues($known);
        self::beginScrub($detached ? 'snapshot' : 'sweep');
        // One /proc snapshot per live sweep. Detached save copies do not need it.
        $openInodes = $detached ? [] : self::openFileInodes();
        $changed = [];
        $skipped = [];
        $total = [];
        $failure = null;
        // The cache keeps completed files, verified file prefixes, and partial scan progress.
        $cacheKey = null;
        $cacheFp = $user !== '' ? self::cleanCacheFingerprint($known, $cacheKey) : null;
        $cacheData = $cacheFp !== null ? self::loadCleanCache($user, $cacheFp) : ['files' => [], 'append' => [], 'progress' => []];
        $cache = $cacheData['files'];
        $appendCache = $cacheData['append'];
        $progressCache = $cacheData['progress'];
        $clean = [];
        $cleanAppend = [];
        $cleanProgress = [];
        $visited = [];
        $candidates = self::candidateFiles($realRoot);
        // #1070: a detached copy (backup) can name the live home it was copied from,
        // so a hit also proves the live file was not changed since the live scan.
        $liveRoot = $detached ? self::liveRootForDetached() : null;
        // #1136: one look at the running workspaces for this whole live scrub.
        self::$runningAgentsMemo = null;
        self::$runningAgentsMemoActive = !$detached;
        try {
        $partialStop = null;
        foreach ($candidates as $index => $file) {
            $rel = substr($file, strlen($realRoot) + 1);
            $stat = @lstat($file);
            if ($stat === false || (($stat['mode'] & 0170000) !== 0100000)) continue;
            if (isset($cache[$rel]) && self::cleanCacheHit($cache[$rel], $file, $rel, $detached, $liveRoot)) {
                $clean[$rel] = $cache[$rel];
                if (isset($appendCache[$rel])) $cleanAppend[$rel] = $appendCache[$rel];
                continue;
            }
            if (self::deadlineExceeded()) {
                $failure = 'scrub_deadline_exceeded';
                $skipped[] = $rel;
                break;
            }
            if (!$detached) {
                if ($openInodes === false) {
                    $failure = 'open_file_scan_failed';
                    $skipped[] = $rel;
                    break;
                }
                $inode = self::inodeKey($stat);
                if (($inode !== null && isset($openInodes[$inode])) || self::knownOwnerAgentRunning($rel)) {
                    $skipped[] = $rel;
                    continue;
                }
            }
            // #1214: one run reads a set number of files, then yields. A file that the run skips above is not read and
            // does not count (#1368): else the files of one running agent use up every run. The clean cache keeps the files that finished,
            // so the next run continues after them. The stop point is saved, never dropped.
            if (self::$scrubFileBudget !== null && self::$scrubFilesRead >= self::$scrubFileBudget) {
                $partialStop = ['rel' => $rel, 'remaining' => count($candidates) - (int)$index];
                break;
            }
            self::$scrubFilesRead++;
            $visited[$rel] = true;
            $sqliteCandidate = false;
            if (($sqliteCandidate = self::isSqliteCandidate($rel, $file))) {
                $result = self::isSqlite($file)
                    ? self::scrubSqlite($file, $known)
                    : ['ok' => false, 'changed' => false, 'counts' => [], 'error' => 'sqlite_invalid'];
            } else {
                $fields = self::fieldRedactionApplies($rel);
                $resume = $progressCache[$rel] ?? null;
                $tail = null;
                if ($detached && $cacheKey !== null && isset($appendCache[$rel])
                    && self::isAppendOnlyTextArtifact($rel)
                    && (int)$stat['size'] > (int)$appendCache[$rel]['size']) {
                    $tail = self::scanAppendedTextFile($file, $knownValues, $stat, $fields, $appendCache[$rel], $cacheKey);
                }
                if (is_array($tail) && !empty($tail['ok']) && empty($tail['changed'])) {
                    $result = $tail;
                    $resume = null;
                } elseif (is_array($tail) && !empty($tail['ok']) && !empty($tail['changed'])) {
                    // The prefix remains clean, but a new secret needs the normal full-file rewrite.
                    $result = self::scrubTextFile($file, $known, $stat, $fields, $knownValues, (string)$cacheKey);
                    $resume = null;
                } elseif (is_array($tail) && ($tail['error'] ?? '') === 'scrub_deadline_exceeded') {
                    $result = $tail;
                } else {
                    $result = self::scrubTextFile($file, $known, $stat, $fields, $knownValues, (string)($cacheKey ?? ''), $resume);
                    if (($result['error'] ?? '') === 'progress_invalid') {
                        $result = self::scrubTextFile($file, $known, $stat, $fields, $knownValues, (string)($cacheKey ?? ''));
                    }
                }
            }
            if (!$result['ok']) {
                $failure = (string)($result['error'] ?? ($sqliteCandidate ? 'sqlite_redaction_failed' : 'text_redaction_failed'));
                $skipped[] = $rel;
                if ($failure === 'scrub_deadline_exceeded' && is_array($result['progress'] ?? null)) {
                    $cleanProgress[$rel] = $result['progress'];
                }
                if ($failure === 'scrub_deadline_exceeded' && isset($appendCache[$rel])) $cleanAppend[$rel] = $appendCache[$rel];
                break;
            }
            if (!empty($result['changed'])) $changed[] = $rel;
            foreach (($result['counts'] ?? []) as $type => $count) $total[$type] = ($total[$type] ?? 0) + (int)$count;
            // A detached copy that was redacted is not recorded: the live file still
            // holds the value and may have the same size and mtime as this copy.
            // A database signature also holds its -wal and -journal size and mtime: in WAL
            // mode new rows go to the -wal file while the main file keeps its size and mtime.
            if ($cacheFp !== null && (!$detached || empty($result['changed']))) {
                $entry = self::cleanCacheEntry($file, $rel, $detached, $liveRoot);
                if ($entry !== null) {
                    $clean[$rel] = $entry;
                    $sourceHmac = $result['source_hmac'] ?? null;
                    if (self::isAppendOnlyTextArtifact($rel) && empty($result['changed'])
                        && is_string($sourceHmac) && preg_match('/^[a-f0-9]{64}$/D', $sourceHmac) === 1) {
                        $cleanAppend[$rel] = ['size' => (int)$stat['size'], 'hmac' => $sourceHmac];
                    }
                }
            }
        }
        } finally {
            self::$runningAgentsMemoActive = false;
            self::$runningAgentsMemo = null;
            if ($cacheFp !== null) {
                // Keep earlier entries for candidates this run did not reach.
                foreach ($candidates as $file) {
                    $rel = substr($file, strlen($realRoot) + 1);
                    if (isset($visited[$rel])) continue;
                    if (!isset($clean[$rel]) && isset($cache[$rel])) $clean[$rel] = $cache[$rel];
                    if (!isset($cleanAppend[$rel]) && isset($appendCache[$rel])) $cleanAppend[$rel] = $appendCache[$rel];
                    if (!isset($cleanProgress[$rel]) && isset($progressCache[$rel])) $cleanProgress[$rel] = $progressCache[$rel];
                }
                self::saveCleanCache($user, $cacheFp, $clean, $cleanAppend, $cleanProgress);
            }
        }
        $summary = ['ok' => $failure === null, 'changed' => $changed, 'counts' => $total, 'skipped' => $skipped];
        if ($failure !== null) $summary['error'] = $failure;
        self::recordSummary($scope, $summary, $user);
        if ($scope === 'sweep' && !$detached) {
            if ($partialStop !== null && $failure === null) {
                $summary['partial'] = true;
                $summary['stopped_at'] = $partialStop['rel'];
                $summary['deferred'] = $partialStop['remaining'];
                self::saveSweepProgress($user, $partialStop['rel'], $partialStop['remaining']);
            } elseif ($failure === null) {
                self::clearSweepProgress($user);
            }
        }
        return $summary;
    }

    /** Run the due live-home sweeps. Called from the supervisor work tick. */
    public static function runDueSweep(?int $now = null): array
    {
        $now = $now ?? time();
        if (self::sweepDeferredBySpeed($now)) return ['status' => 'off_peak'];
        if (self::sweepPausedUntil($now) > 0) return ['status' => 'paused']; // #1346: a release check runs
        $config = ConfigService::getConfig();
        $minutes = self::normaliseInterval($config[self::INTERVAL_KEY] ?? 60);
        $state = rtrim(SecretPaths::stateRoot(), '/') . '/secret-guard-sweep.ts';
        $lock = rtrim(SecretPaths::stateRoot(), '/') . '/secret-guard-sweep.lock';
        $fp = @fopen($lock, 'c');
        if (!$fp || !flock($fp, LOCK_EX | LOCK_NB)) {
            if ($fp) fclose($fp);
            return ['status' => 'busy'];
        }
        // One supervisor child is one live sweep, even when it checks several
        // due homes. Keep the service deadline aligned with its outer timeout.
        try {
            self::$sweepRunStartedAt = self::now();
            $results = [];
            $storageLockBusy = false;
            foreach (StorageMetricsService::homeUserIds() as $user) {
                $user = (string)$user;
                $safeUser = preg_replace('/[^A-Za-z0-9_-]/', '_', $user);
                $userState = rtrim(SecretPaths::stateRoot(), '/') . '/secret-guard-sweep-' . $safeUser . '.ts';
                $last = is_file($userState) ? (int)trim((string)@file_get_contents($userState)) : 0;
                if ($last > 0 && $now - $last < $minutes * 60) continue;
                if (!self::enabledForHome('secretSweep', $user)) continue;
                $home = StoragePathResolver::homeMount($user);
                if (!is_dir($home)) {
                    $results[$user] = ['ok' => false, 'error' => 'home_unavailable'];
                    continue;
                }
                $result = self::sweepLiveHome($home, $user);
                $results[$user] = $result;
                if (self::sweepCanAdvanceInterval($result)) {
                    @file_put_contents($userState, (string)$now, LOCK_EX);
                } elseif (self::storageLockBlockedSweep($result)) {
                    $storageLockBusy = true;
                }
            }
            if ($results === []) return ['status' => 'not_due'];
            $partial = false;
            foreach ($results as $result) if (!empty($result['partial'])) $partial = true;
            foreach ($results as $result) if (empty($result['ok'])) return ['status' => 'failed', 'homes' => $results];
            // A storage operation may be holding the home mount or bake lock.
            // Do not advance the global "last sweep" marker or that home's
            // interval; the supervisor will retry on its next work tick.
            if ($storageLockBusy) return ['status' => 'busy', 'homes' => $results];
            // #1214: a run that reached its file budget continues on the next tick; the progress file says where it stopped.
            if ($partial) return ['status' => 'partial', 'homes' => $results];
            $changedFiles = 0;
            foreach ($results as $result) $changedFiles += count($result['changed'] ?? []);
            @file_put_contents($state, json_encode(['at' => $now, 'files' => $changedFiles]), LOCK_EX);
            return ['status' => 'swept', 'homes' => $results];
        } finally {
            self::$sweepRunStartedAt = null;
            self::$scrubStartedAt = null;
            self::$scrubLimitSeconds = null;
            flock($fp, LOCK_UN);
            fclose($fp);
        }
    }

    /** A busy storage lock is an incomplete sweep and must be retried promptly. */
    private static function storageLockBlockedSweep(array $result): bool
    {
        return in_array('home (storage lock held)', $result['skipped'] ?? [], true);
    }

    /**
     * #1136: a sweep that reached its time limit also waits one interval. It saved the files it found clean, so the next
     * run continues from there. Before, it started again at once and, on a large home, ran without end.
     */
    private static function sweepCanAdvanceInterval(array $result): bool
    {
        if (self::storageLockBlockedSweep($result)) return false;
        if (!empty($result['partial'])) return false;
        return !empty($result['ok']) || ($result['error'] ?? '') === 'scrub_deadline_exceeded';
    }

    public static function normaliseInterval($value): int
    {
        if (!is_scalar($value) || preg_match('/^\\d{1,4}$/D', (string)$value) !== 1) return 60;
        $minutes = (int)$value;
        return ($minutes >= 1 && $minutes <= 1440) ? $minutes : 60;
    }

    /** The sweep speed: 'low' (default, any hour, low priority) or 'offpeak' (only inside the off-peak hours). */
    public static function normaliseSweepSpeed($value): string
    {
        return (is_string($value) && $value === 'offpeak') ? 'offpeak' : 'low';
    }

    public static function sweepSpeed(): string
    {
        return self::normaliseSweepSpeed(ConfigService::getConfig()[self::SPEED_KEY] ?? null);
    }

    /** Files one sweep run reads before it yields: 50 to 10000, default 500. */
    public static function normaliseSweepFileBudget($value): int
    {
        if (!is_scalar($value) || preg_match('/^\d{1,5}$/D', (string)$value) !== 1) return 500;
        $n = (int)$value;
        return ($n >= 50 && $n <= 10000) ? $n : 500;
    }

    public static function sweepFileBudget(): int
    {
        if (self::$sweepFileBudgetForTests !== null) return self::$sweepFileBudgetForTests;
        return self::normaliseSweepFileBudget(ConfigService::getConfig()[self::BUDGET_KEY] ?? null);
    }

    /** An hour of the day, 0 to 23. A bad value keeps the default. */
    public static function normaliseOffPeakHour($value, int $default): int
    {
        if (!is_scalar($value) || preg_match('/^\d{1,2}$/D', (string)$value) !== 1) return $default;
        $h = (int)$value;
        return ($h >= 0 && $h <= 23) ? $h : $default;
    }

    /** True when $now (local server time) is inside the off-peak hours. A window that crosses midnight is allowed; start = end means all day. */
    public static function inOffPeakWindow(?int $now = null, ?array $config = null): bool
    {
        $config = $config ?? ConfigService::getConfig();
        $start = self::normaliseOffPeakHour($config[self::OFFPEAK_START_KEY] ?? null, 1);
        $end = self::normaliseOffPeakHour($config[self::OFFPEAK_END_KEY] ?? null, 5);
        if ($start === $end) return true;
        $hour = (int)date('G', $now ?? self::now());
        return $start < $end ? ($hour >= $start && $hour < $end) : ($hour >= $start || $hour < $end);
    }

    /** #1346: the longest pause one call may set (minutes). The pause file ends by itself. */
    public const SWEEP_PAUSE_MAX_MINUTES = 120;

    /** #1346: the file that pauses the timed sweep until the unix time it holds. */
    public static function sweepPauseFile(): string
    {
        return rtrim(SecretPaths::stateRoot(), '/') . '/secret-guard-sweep-paused-until';
    }

    /**
     * #1346: the unix time the pause ends, or 0 when the sweep may run. A pause that has ended, or that reaches
     * further than the longest pause, is ignored.
     */
    public static function sweepPausedUntil(?int $now = null): int
    {
        $now = $now ?? time();
        $file = self::sweepPauseFile();
        if (!is_file($file)) return 0;
        $until = (int)trim((string)@file_get_contents($file));
        if ($until <= $now || $until > $now + self::SWEEP_PAUSE_MAX_MINUTES * 60) return 0;
        return $until;
    }

    /**
     * #1346: pause the timed sweep for a release check on the test server, for 1 to 120 minutes. A call while paused
     * moves the end. The start of a pause is one protection change in the Activity log. Returns the end, or 0.
     */
    public static function pauseSweep(int $minutes, ?int $now = null): int
    {
        if ($minutes < 1 || $minutes > self::SWEEP_PAUSE_MAX_MINUTES) return 0;
        $now = $now ?? time();
        $wasPaused = self::sweepPausedUntil($now) > 0;
        $until = $now + $minutes * 60;
        if (@file_put_contents(self::sweepPauseFile(), (string)$until) === false) return 0;
        if (!$wasPaused) {
            ProtectionChangeRecorder::recordChangeLabelled('secret_sweep_pause', 'Timed secret sweep (paused for a release check)', 'Runs', 'Paused, ends by itself at ' . date('H:i', $until));
        }
        return $until;
    }

    /** #1346: end a pause now. Records the resume when a pause was on. */
    public static function resumeSweep(): void
    {
        $file = self::sweepPauseFile();
        $wasPaused = self::sweepPausedUntil() > 0;
        if (is_file($file)) @unlink($file);
        if ($wasPaused) {
            ProtectionChangeRecorder::recordChangeLabelled('secret_sweep_pause', 'Timed secret sweep (paused for a release check)', 'Paused', 'Runs');
        }
    }

    /** True when the speed is "offpeak" and it is not off-peak now: the sweep waits for its hours. */
    public static function sweepDeferredBySpeed(?int $now = null): bool
    {
        $config = ConfigService::getConfig();
        if (self::normaliseSweepSpeed($config[self::SPEED_KEY] ?? null) !== 'offpeak') return false;
        return !self::inOffPeakWindow($now, $config);
    }

    /**
     * Make this process low priority: nice 19 and I/O class idle. The helper script does it for a launched sweep;
     * the CLI calls this too, so a sweep started by hand is as gentle.
     */
    public static function lowerPriority(): void
    {
        if (function_exists('proc_nice')) @proc_nice(19);
        $pid = (int)getmypid();
        if ($pid > 0) @exec('ionice -c3 -p ' . $pid . ' >/dev/null 2>&1');
    }

    /** Configured maximum time for one live-home sweep. Bad values keep the safe default. */
    public static function sweepLimitSeconds(): int
    {
        $config = ConfigService::getConfig();
        return self::normaliseSweepLimitSeconds($config[self::SWEEP_LIMIT_KEY] ?? null);
    }

    /** Configured maximum time for one detached save, backup, or bake scrub. */
    public static function snapshotLimitSeconds(): int
    {
        $config = ConfigService::getConfig();
        return self::normaliseSnapshotLimitSeconds($config[self::SNAPSHOT_LIMIT_KEY] ?? null);
    }

    public static function normaliseSweepLimitSeconds($value): int
    {
        return self::normaliseLimitSeconds($value, 300, 60, 3600);
    }

    public static function normaliseSnapshotLimitSeconds($value): int
    {
        return self::normaliseLimitSeconds($value, 1800, 60, 7200);
    }

    private static function normaliseLimitSeconds($value, int $default, int $minimum, int $maximum): int
    {
        if (!is_scalar($value) || preg_match('/^\\d{1,4}$/D', (string)$value) !== 1) return $default;
        $seconds = (int)$value;
        return ($seconds >= $minimum && $seconds <= $maximum) ? $seconds : $default;
    }

    /** Last completed timed sweep, with no file contents or secret values. */
    public static function sweepStatus(): array
    {
        $path = rtrim(SecretPaths::stateRoot(), '/') . '/secret-guard-sweep.ts';
        $raw = is_file($path) ? @file_get_contents($path) : false;
        $status = is_string($raw) ? json_decode($raw, true) : null;
        if (!is_array($status)) return ['at' => 0, 'files' => 0];
        return ['at' => max(0, (int)($status['at'] ?? 0)), 'files' => max(0, (int)($status['files'] ?? 0))];
    }

    /** @return array<string,string> */
    private static function knownSecrets(): array
    {
        if (self::$knownSecretsForTests !== null) return self::$knownSecretsForTests;
        return RedactionService::loadKnownSecrets();
    }

    private static function normalPath(string $path): string
    {
        return rtrim(str_replace('\\', '/', trim($path)), '/');
    }

    /** @return list<string> */
    private static function candidateFiles(string $root): array
    {
        $roots = [
            '.codex', '.claude', '.gemini', '.qwen', '.factory', '.pi', '.copilot', '.kimi-code', '.grok',
            '.config/opencode', '.config/kilo', '.config/nanocoder', '.config/goose', '.config/muse',
            '.local/share/opencode2-xdg/data/opencode', '.local/share/opencode', '.local/share/aicli-opencode',
            '.local/share/kilo', '.local/share/goose', '.local/share/nanocoder', '.local/share/muse',
        ];
        $out = [];
        $seen = [];
        foreach ($roots as $relative) {
            $dir = $root . '/' . $relative;
            if (!is_dir($dir) || is_link($dir)) continue;
            $it = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::SELF_FIRST
            );
            foreach ($it as $entry) {
                if ($entry->isLink() || !$entry->isFile()) continue;
                $path = $entry->getPathname();
                if (!self::candidateRelative(substr($path, strlen($root) + 1), $path)) continue;
                if (isset($seen[$path])) continue;
                $seen[$path] = true;
                $out[] = $path;
            }
        }
        foreach (self::CONFIG_MCP_PATHS as $relative) {
            $path = $root . '/' . $relative;
            if (is_file($path) && !is_link($path) && !isset($seen[$path])) $out[] = $path;
        }
        foreach (self::configCopyFiles($root) as $relative) { // #1126 M1
            $path = $root . '/' . $relative;
            if (!isset($seen[$path])) { $seen[$path] = true; $out[] = $path; }
        }
        return $out;
    }

    private static function candidateRelative(string $relative, string $file): bool
    {
        if (self::isTextArtifact($relative)) return true;
        if (!self::isPotentialSqlitePath($relative)) return false;
        if (preg_match('/\\.(?:db|sqlite|sqlite3)$/i', basename($relative)) === 1) return true;
        return !self::isOtherBinary($file);
    }

    /**
     * #1440 (GitHub #53): true for binary data that is not SQLite: a NUL byte in the first 8 KiB, the rule git uses.
     * Codex keeps its own program without an extension in .codex/packages; a scrub as text made it shorter and it
     * crashed. A file that cannot be read stays a candidate, so a save still reports it.
     */
    private static function isOtherBinary(string $file): bool
    {
        $fp = @fopen($file, 'rb');
        if (!$fp) return false;
        $head = fread($fp, 8192);
        fclose($fp);
        return is_string($head) && strpos($head, "\0") !== false && strncmp($head, "SQLite format 3\0", 16) !== 0;
    }

    private static function isTextArtifact(string $relative): bool
    {
        if (in_array($relative, self::CONFIG_MCP_PATHS, true) || self::isConfigCopy($relative)) return true;
        if (strpos($relative, '.codex/shell_snapshots/') === 0) return true;
        if (strpos($relative, '.local/share/opencode2-xdg/data/opencode/shell/') === 0 && substr($relative, -4) === '.out') return true;
        $base = basename($relative);
        if (preg_match('/(?:^|[-_.])(?:opencode|agent|session|debug).*\\.log$/i', $base) === 1 || substr($base, -4) === '.log') return true;
        if (substr($relative, -6) === '.jsonl' || substr($relative, -4) === '.out') return true;
        return substr($relative, -5) === '.json'
            && preg_match('#/(?:sessions|chats|conversations)/#', '/' . $relative) === 1;
    }

    private static function isAppendOnlyTextArtifact(string $relative): bool
    {
        return self::isTextArtifact($relative) && preg_match('/\.(?:jsonl|log|out)$/iD', $relative) === 1;
    }

    private static function isPotentialSqlitePath(string $relative): bool
    {
        $base = basename($relative);
        if (preg_match('/\\.(?:db|sqlite|sqlite3)$/i', $base) === 1) return true;
        // Known SQLite stores may use an extensionless database. Select text
        // artifacts first, then protect any uncertain file under these stores.
        foreach ([
            '.codex/', '.local/share/opencode/', '.local/share/aicli-opencode/',
            '.local/share/opencode2-xdg/data/opencode/', '.local/share/kilo/',
            '.local/share/goose/', '.local/share/kilocode/',
        ] as $prefix) {
            if (strpos($relative, $prefix) === 0 && strpos($base, '.') === false) return true;
        }
        return false;
    }

    /**
     * #1064: whether to handle a candidate file as a database. A *.db, *.sqlite
     * or *.sqlite3 file always is (an invalid one fails as sqlite_invalid). An
     * extensionless file under a known store is one only when its header says
     * SQLite: plugin caches there hold text files such as OWNERS or LICENSE,
     * and each one failed the whole save as "sqlite_invalid".
     */
    private static function isSqliteCandidate(string $relative, string $file): bool
    {
        if (preg_match('/\\.(?:db|sqlite|sqlite3)$/i', basename($relative)) === 1) return true;
        return self::isPotentialSqlitePath($relative) && self::isSqlite($file);
    }

    private static function isSqlite(string $file): bool
    {
        if (self::$sqliteHeaderProbeForTests !== null) return (bool)(self::$sqliteHeaderProbeForTests)($file);
        $fp = @fopen($file, 'rb');
        if (!$fp) return false;
        $header = fread($fp, 16);
        fclose($fp);
        return $header === "SQLite format 3\0";
    }

    /** @param array<string,string> $known @param array<string,int> $stat @param array<string,true>|null $knownValues */
    private static function scrubTextFile(
        string $file,
        array $known,
        array $stat,
        bool $fields = false,
        ?array $knownValues = null,
        string $hmacKey = '',
        ?array $resume = null
    ): array {
        $tmp = @tempnam(dirname($file), '.secret-guard-');
        if ($tmp === false) return ['ok' => false, 'changed' => false, 'counts' => [], 'error' => 'stage_write_failed'];
        $result = self::redactTextFileToPath($file, $tmp, $known, $stat, $fields, $knownValues, $hmacKey, $resume);
        if (empty($result['ok'])) {
            @unlink($tmp);
            return [
                'ok' => false,
                'changed' => false,
                'counts' => [],
                'error' => (string)($result['error'] ?? (self::deadlineExceeded() ? 'scrub_deadline_exceeded' : 'text_read_failed')),
                'progress' => $result['progress'] ?? null,
            ];
        }
        if (empty($result['changed'])) {
            @unlink($tmp);
            return ['ok' => true, 'changed' => false, 'counts' => [], 'source_hmac' => $result['source_hmac'] ?? null];
        }
        $current = self::fileStat($file);
        if ($current === false || $current['ino'] !== $stat['ino'] || $current['size'] !== $stat['size'] || $current['mtime'] !== $stat['mtime']) {
            @unlink($tmp);
            return ['ok' => false, 'changed' => false, 'counts' => [], 'error' => 'text_changed_during_scan'];
        }
        $ok = self::restoreFileMetadata($tmp, $stat) && @rename($tmp, $file);
        if (!$ok) @unlink($tmp);
        return [
            'ok' => $ok,
            'changed' => $ok,
            'counts' => $ok ? $result['counts'] : [],
            'error' => $ok ? '' : 'stage_write_failed',
            'source_hmac' => $result['source_hmac'] ?? null,
        ];
    }

    /** Stream one line at a time. A PEM block is held only until its end marker. */
    private static function redactTextFileToPath(
        string $file,
        string $output,
        array $known,
        array $stat,
        bool $fields = false,
        ?array $knownValues = null,
        string $hmacKey = '',
        ?array $resume = null
    ): array {
        $in = @fopen($file, 'rb');
        $out = @fopen($output, 'wb');
        if (!$in || !$out) {
            if (is_resource($in)) fclose($in);
            if (is_resource($out)) fclose($out);
            return ['ok' => false, 'changed' => false, 'counts' => [], 'error' => 'text_read_failed'];
        }
        $values = $knownValues ?? self::knownSecretValues($known);
        $hash = $hmacKey !== '' ? hash_init('sha256', HASH_HMAC, $hmacKey) : null;
        $processedOffset = 0;
        if (is_array($resume) && $hash !== null) {
            $resumeOffset = max(0, (int)($resume['offset'] ?? 0));
            $remaining = $resumeOffset;
            if ($resumeOffset < 1 || $resumeOffset >= (int)$stat['size'] || strlen((string)($resume['hmac'] ?? '')) !== 64) {
                fclose($in);
                fclose($out);
                return ['ok' => false, 'changed' => false, 'counts' => [], 'error' => 'progress_invalid'];
            }
            while ($remaining > 0) {
                $chunk = fread($in, min(65536, $remaining));
                if (!is_string($chunk) || $chunk === '') {
                    fclose($in);
                    fclose($out);
                    return ['ok' => false, 'changed' => false, 'counts' => [], 'error' => 'progress_invalid'];
                }
                hash_update($hash, $chunk);
                $written = 0;
                while ($written < strlen($chunk)) {
                    $n = @fwrite($out, substr($chunk, $written, 65536));
                    if (!is_int($n) || $n < 1) {
                        fclose($in);
                        fclose($out);
                        return ['ok' => false, 'changed' => false, 'counts' => [], 'error' => 'text_read_failed'];
                    }
                    $written += $n;
                }
                $remaining -= strlen($chunk);
            }
            $prefixHmac = hash_final(hash_copy($hash));
            if (!hash_equals((string)$resume['hmac'], $prefixHmac)) {
                fclose($in);
                fclose($out);
                return ['ok' => false, 'changed' => false, 'counts' => [], 'error' => 'progress_invalid'];
            }
            $processedOffset = $resumeOffset;
        } elseif ($resume !== null) {
            fclose($in);
            fclose($out);
            return ['ok' => false, 'changed' => false, 'counts' => [], 'error' => 'progress_invalid'];
        }

        $counts = [];
        $changed = false;
        $pem = '';
        $inPem = false;
        $ok = true;
        $expired = false;
        while (!feof($in)) {
            if (self::deadlineExceeded()) { $ok = false; $expired = true; break; }
            $line = fgets($in);
            if ($line === false) {
                if (!feof($in)) $ok = false;
                break;
            }
            if (self::deadlineExceeded()) { $ok = false; $expired = true; break; }
            $lineEnd = ftell($in);
            if ($inPem) {
                $pem .= $line;
                if (strpos($line, '-----END ') !== false && preg_match('/-----END [A-Z0-9 ]*PRIVATE KEY(?: BLOCK)?-----/', $line) === 1) {
                    $ok = self::writeRedactedChunk($out, $pem, $values, $counts, $changed, $fields);
                    if ($ok && $hash !== null) hash_update($hash, $pem);
                    $pem = '';
                    $inPem = false;
                    if ($ok) $processedOffset = is_int($lineEnd) ? $lineEnd : $processedOffset;
                    if (!$ok) break;
                }
                continue;
            }
            if (strpos($line, '-----BEGIN ') !== false && preg_match('/-----BEGIN [A-Z0-9 ]*PRIVATE KEY(?: BLOCK)?-----/', $line) === 1
                && (strpos($line, '-----END ') === false || preg_match('/-----END [A-Z0-9 ]*PRIVATE KEY(?: BLOCK)?-----/', $line) !== 1)) {
                $pem = $line;
                $inPem = true;
                continue;
            }
            $ok = self::writeRedactedChunk($out, $line, $values, $counts, $changed, $fields);
            if ($ok && $hash !== null) hash_update($hash, $line);
            if ($ok) $processedOffset = is_int($lineEnd) ? $lineEnd : $processedOffset;
            if (!$ok) break;
        }
        if ($ok && $inPem) {
            $ok = self::writeRedactedChunk($out, $pem, $values, $counts, $changed, $fields);
            if ($ok && $hash !== null) hash_update($hash, $pem);
            if ($ok) $processedOffset = is_int(ftell($in)) ? (int)ftell($in) : $processedOffset;
        }
        if (!$expired && self::deadlineExceeded()) { $ok = false; $expired = true; }
        if (!fflush($out)) $ok = false;
        fclose($in);
        fclose($out);
        $after = self::fileStat($file);
        if ($after === false || $after['ino'] !== $stat['ino'] || $after['size'] !== $stat['size'] || $after['mtime'] !== $stat['mtime']) {
            $ok = false;
            $error = 'text_changed_during_scan';
        } else {
            $error = $expired ? 'scrub_deadline_exceeded' : 'text_read_failed';
        }
        $progress = null;
        if (!$ok && $expired && !$changed && !$inPem && $hash !== null && $processedOffset > 0) {
            $progress = ['offset' => $processedOffset, 'hmac' => hash_final(hash_copy($hash))];
        }
        return [
            'ok' => $ok,
            'changed' => $changed,
            'counts' => $counts,
            'error' => $ok ? '' : $error,
            'progress' => $progress,
            'source_hmac' => ($ok && $hash !== null) ? hash_final($hash) : null,
        ];
    }

    /** @param array<string,true> $values @param array<string,int> $counts */
    private static function writeRedactedChunk($out, string $chunk, array $values, array &$counts, bool &$changed, bool $fields = false): bool
    {
        $redacted = self::redactTextWithValues($chunk, $values, $fields);
        if ($redacted['text'] !== $chunk) $changed = true;
        foreach ($redacted['counts'] as $type => $count) $counts[$type] = ($counts[$type] ?? 0) + $count;
        $length = strlen($redacted['text']);
        $written = 0;
        while ($written < $length) {
            $n = @fwrite($out, substr($redacted['text'], $written, 65536));
            if (!is_int($n) || $n < 1) return false;
            $written += $n;
        }
        return true;
    }

    /** Restore the original mode and, for root, the original owner and group. */
    private static function restoreFileMetadata(string $file, array $stat): bool
    {
        $uid = (int)($stat['uid'] ?? -1);
        $gid = (int)($stat['gid'] ?? -1);
        $mode = (int)($stat['mode'] ?? 0) & 07777;
        if (self::runningAsRoot()) {
            $restored = self::$fileMetadataRestoreProbeForTests !== null
                ? (bool)(self::$fileMetadataRestoreProbeForTests)($file, $uid, $gid, $mode)
                : (@chown($file, $uid) && @chgrp($file, $gid));
            return $restored && @chmod($file, $mode);
        }
        return @chmod($file, $mode);
    }

    /** Sanitize each matching text value in a detached SQLite copy. */
    private static function scrubSqlite(string $database, array $known): array
    {
        if (self::$sqliteScrubProbeForTests !== null) return (self::$sqliteScrubProbeForTests)($database, $known);
        if (!class_exists('SQLite3')) return ['ok' => false, 'changed' => false, 'counts' => [], 'error' => 'sqlite_extension_unavailable'];
        $db = null;
        $counts = [];
        $changed = false;
        $inTransaction = false;
        $knownValues = self::knownSecretValues($known);
        // #1064: a corrupt copy made each SQLite3 call print a PHP warning ("file is not
        // a database") into the log. Every call is checked by its return value below, so
        // only SQLite3 warnings are silenced, for this scrub only; others pass through.
        set_error_handler(static fn(int $no, string $message): bool => strpos($message, 'SQLite3') === 0);
        try {
            $db = new \SQLite3($database, SQLITE3_OPEN_READWRITE);
            $db->busyTimeout(5000);
            if (!$db->exec('PRAGMA temp_store=FILE')) throw new \RuntimeException('sqlite_temp_store_failed');
            if (!self::registerSqliteCandidateFunction($db, $known)) throw new \RuntimeException('sqlite_candidate_function_failed');
            if (!$db->exec('BEGIN IMMEDIATE')) throw new \RuntimeException('sqlite_begin_failed');
            $inTransaction = true;
            $tables = $db->query("SELECT name, sql FROM sqlite_master WHERE type='table' AND name NOT LIKE 'sqlite_%' ORDER BY name");
            if (!$tables) throw new \RuntimeException('sqlite_table_scan_failed');
            $tableRows = [];
            while (($table = $tables->fetchArray(SQLITE3_ASSOC)) !== false) $tableRows[] = $table;
            $tables->finalize();
            $shadow = self::sqliteShadowTables($db, $tableRows);
            $allTables = [];
            foreach ($tableRows as $table) {
                $knownName = strtolower((string)($table['name'] ?? ''));
                if ($knownName !== '') $allTables[$knownName] = true;
            }
            $rebuildIndexes = [];
            $tableNumber = 0;
            foreach ($tableRows as $table) {
                if (self::deadlineExceeded()) throw new \RuntimeException('scrub_deadline_exceeded');
                $tableName = (string)($table['name'] ?? '');
                if ($tableName === '') continue;
                // #1065: a full-text index keeps its data in shadow tables. SQLite refuses an
                // UPDATE there ("may not be modified"), and their binary index blobs must not be
                // rewritten. The virtual table itself is scrubbed; SQLite keeps its index in step.
                if (isset($shadow[strtolower($tableName)])) continue;
                $tableSql = (string)($table['sql'] ?? '');
                // #1066: the columns of a full-text search table have no declared type, so the
                // type filter below never saw them. An internal-content index holds its text in
                // the virtual table itself, so the scrub changes it there. An external-content
                // index ("content=<table>") copies the terms of its source table, so it is
                // rebuilt from that scrubbed source after this pass.
                $searchIndex = self::sqliteSearchIndexContent($tableName, $tableSql, $allTables);
                if ($searchIndex === 'contentless') continue;
                if ($searchIndex === 'external') {
                    $rebuildIndexes[] = $tableName;
                    continue;
                }
                $quotedTable = self::quoteSqliteIdentifier($tableName);
                $info = $db->query('PRAGMA table_info(' . $quotedTable . ')');
                if (!$info) throw new \RuntimeException('sqlite_table_info_failed');
                $columns = [];
                while (($column = $info->fetchArray(SQLITE3_ASSOC)) !== false) {
                    $columns[] = ['name' => (string)($column['name'] ?? ''), 'type' => strtoupper((string)($column['type'] ?? '')), 'pk' => (int)($column['pk'] ?? 0)];
                }
                $info->finalize();
                $primary = array_values(array_filter($columns, static fn(array $column): bool => $column['pk'] > 0));
                usort($primary, static fn(array $a, array $b): int => $a['pk'] <=> $b['pk']);
                $rowid = preg_match('/\\bWITHOUT\\s+ROWID\\b/i', $tableSql) !== 1 ? self::availableRowidAlias($columns) : null;
                if ($rowid === null && $primary === []) throw new \RuntimeException('sqlite_row_identity_unavailable');
                $keyColumns = $rowid !== null ? [$rowid] : array_column($primary, 'name');
                foreach ($columns as $column) {
                    if ($searchIndex !== 'internal' && !preg_match('/(?:TEXT|CHAR|CLOB|BLOB)/', $column['type'])) continue;
                    if (self::deadlineExceeded()) throw new \RuntimeException('scrub_deadline_exceeded');
                    $quotedColumn = self::quoteSqliteIdentifier($column['name']);
                    $quotedTemp = self::quoteSqliteIdentifier('secret_guard_candidates_' . $tableNumber++);
                    $keySelect = [];
                    foreach ($keyColumns as $index => $keyColumn) {
                        $keyExpression = $rowid !== null ? $rowid : self::quoteSqliteIdentifier($keyColumn);
                        $keySelect[] = $keyExpression . ' AS ' . self::quoteSqliteIdentifier('k' . $index);
                        $keySelect[] = 'typeof(' . $keyExpression . ') AS ' . self::quoteSqliteIdentifier('t' . $index);
                    }
                    $create = $db->prepare('CREATE TEMP TABLE ' . $quotedTemp . ' AS SELECT ' . implode(', ', $keySelect) . ' FROM ' . $quotedTable . ' WHERE ' . self::SQLITE_CANDIDATE_FUNCTION . '(' . $quotedColumn . ') = 1');
                    if (!$create) throw new \RuntimeException('sqlite_candidate_scan_failed');
                    $createResult = $create->execute();
                    if (!$createResult) throw new \RuntimeException('sqlite_candidate_scan_failed');
                    $createResult->finalize();
                    $create->close();
                    if (self::deadlineExceeded()) throw new \RuntimeException('scrub_deadline_exceeded');
                    $keys = $db->query('SELECT * FROM ' . $quotedTemp);
                    if (!$keys) throw new \RuntimeException('sqlite_candidate_read_failed');
                    $where = [];
                    foreach ($keyColumns as $index => $keyColumn) $where[] = self::quoteSqliteIdentifier($keyColumn) . ' = :key' . $index;
                    $whereSql = implode(' AND ', $where);
                    $read = $db->prepare('SELECT ' . $quotedColumn . ', typeof(' . $quotedColumn . ') FROM ' . $quotedTable . ' WHERE ' . $whereSql . ' LIMIT 1');
                    $write = $db->prepare('UPDATE ' . $quotedTable . ' SET ' . $quotedColumn . ' = :value WHERE ' . $whereSql);
                    if (!$read || !$write) throw new \RuntimeException('sqlite_row_prepare_failed');
                    while (($keyRow = $keys->fetchArray(SQLITE3_NUM)) !== false) {
                        if (self::deadlineExceeded()) throw new \RuntimeException('scrub_deadline_exceeded');
                        foreach ($keyColumns as $index => $_keyColumn) {
                            $keyValue = $keyRow[$index] ?? null;
                            $keyKind = (string)($keyRow[count($keyColumns) + $index] ?? 'text');
                            $read->bindValue(':key' . $index, $keyValue, self::sqliteBindType($keyValue, $keyKind));
                        }
                        $rowResult = $read->execute();
                        if (!$rowResult) throw new \RuntimeException('sqlite_row_read_failed');
                        $row = $rowResult->fetchArray(SQLITE3_NUM);
                        $rowResult->finalize();
                        if ($row === false || $row[0] === null || !in_array((string)($row[1] ?? ''), ['text', 'blob'], true)) continue;
                        $original = (string)$row[0];
                        // A SQLite store is a chat store (#1133). A binary value keeps its length (GitHub #60).
                        $redacted = (string)$row[1] === 'blob' || strpos($original, "\0") !== false
                            ? self::redactBlob($original, $knownValues)
                            : self::redactTextWithValues($original, $knownValues, true);
                        if ($redacted['text'] === $original) continue;
                        $write->bindValue(':value', $redacted['text'], (string)$row[1] === 'blob' ? SQLITE3_BLOB : SQLITE3_TEXT);
                        foreach ($keyColumns as $index => $_keyColumn) {
                            $keyValue = $keyRow[$index] ?? null;
                            $keyKind = (string)($keyRow[count($keyColumns) + $index] ?? 'text');
                            $write->bindValue(':key' . $index, $keyValue, self::sqliteBindType($keyValue, $keyKind));
                        }
                        $updateResult = $write->execute();
                        if (!$updateResult) throw new \RuntimeException('sqlite_row_update_failed');
                        $updateResult->finalize();
                        $changed = true;
                        foreach ($redacted['counts'] as $kind => $count) $counts[$kind] = ($counts[$kind] ?? 0) + $count;
                    }
                    $keys->finalize();
                    $read->close();
                    $write->close();
                    if (!$db->exec('DROP TABLE ' . $quotedTemp)) throw new \RuntimeException('sqlite_candidate_cleanup_failed');
                }
            }
            // #1066: an external-content index keeps its own copy of the terms. Rebuild it from
            // the source table that this pass scrubbed, after every table is done. Without the
            // rebuild the old terms stay matched by MATCH.
            foreach ($rebuildIndexes as $indexName) {
                if (self::deadlineExceeded()) throw new \RuntimeException('scrub_deadline_exceeded');
                $quotedIndex = self::quoteSqliteIdentifier($indexName);
                if (!$db->exec('INSERT INTO ' . $quotedIndex . ' (' . $quotedIndex . ") VALUES ('rebuild')")) {
                    throw new \RuntimeException('sqlite_index_rebuild_failed');
                }
            }
            if (self::deadlineExceeded()) throw new \RuntimeException('scrub_deadline_exceeded');
            if (!$db->exec('COMMIT')) throw new \RuntimeException('sqlite_commit_failed');
            $inTransaction = false;
            $check = $db->query('PRAGMA quick_check');
            if (!$check) throw new \RuntimeException('sqlite_quick_check_failed');
            $checkRow = $check->fetchArray(SQLITE3_NUM);
            $check->finalize();
            if (self::deadlineExceeded()) throw new \RuntimeException('scrub_deadline_exceeded');
            if (($checkRow[0] ?? '') !== 'ok') throw new \RuntimeException('sqlite_quick_check_failed');
            $db->close();
            return ['ok' => true, 'changed' => $changed, 'counts' => $counts];
        } catch (\Throwable $e) {
            if ($db instanceof \SQLite3) {
                if ($inTransaction) @$db->exec('ROLLBACK');
                @$db->close();
            }
            $reason = $e->getMessage();
            if (!preg_match('/^(?:sqlite_[a-z_]+|scrub_deadline_exceeded)$/D', $reason)) $reason = 'sqlite_redaction_failed';
            return ['ok' => false, 'changed' => false, 'counts' => [], 'error' => $reason];
        } finally {
            restore_error_handler();
        }
    }

    /**
     * #1065: the shadow tables of every virtual table (FTS3/4/5 and others), lower-case
     * name => true. PRAGMA table_list (SQLite 3.37+) marks them as type "shadow". When the
     * pragma is missing, the known FTS3/4/5 shadow names of each virtual table are used.
     *
     * @param list<array<string,mixed>> $tableRows rows of sqlite_master (name, sql)
     * @return array<string,true>
     */
    private static function sqliteShadowTables(\SQLite3 $db, array $tableRows): array
    {
        $shadow = [];
        $list = $db->query('PRAGMA table_list');
        if ($list) {
            while (($row = $list->fetchArray(SQLITE3_ASSOC)) !== false) {
                if ((string)($row['type'] ?? '') === 'shadow' && (string)($row['schema'] ?? 'main') === 'main') {
                    $shadow[strtolower((string)($row['name'] ?? ''))] = true;
                }
            }
            $list->finalize();
        }
        foreach ($tableRows as $table) {
            if (preg_match('/^\s*CREATE\s+VIRTUAL\s+TABLE\b/i', (string)($table['sql'] ?? '')) !== 1) continue;
            $base = strtolower((string)($table['name'] ?? ''));
            foreach (['data', 'idx', 'content', 'docsize', 'config', 'segments', 'segdir', 'stat'] as $suffix) {
                $shadow[$base . '_' . $suffix] = true;
            }
        }
        return $shadow;
    }

    /**
     * #1066: how a full-text search table (FTS3/4/5) keeps its text, or null for any other
     * table. The table's own columns have no declared type, so the scrub type filter never
     * reached them.
     * - internal: the table owns a "<name>_content" shadow table with the text. The scrub
     *   changes its columns through the virtual table, and SQLite keeps the index in step.
     * - external ("content=<table>"): the source table holds the text. The scrub changes the
     *   source table, then rebuilds the index from it.
     * - contentless ("content=''"): only the index terms exist, so they cannot be rewritten.
     *
     * @param array<string,true> $tables lower-case names of every table in the file
     */
    private static function sqliteSearchIndexContent(string $tableName, string $tableSql, array $tables): ?string
    {
        if (preg_match('/^\s*CREATE\s+VIRTUAL\s+TABLE\b.*?\bUSING\s+["\'`\[]?fts[345]\b/is', $tableSql) !== 1) return null;
        // The _content shadow table exists only for an internal-content index. Use it first:
        // FTS3 reads "content='docs'" as a second column, not as the content option.
        if (isset($tables[strtolower($tableName) . '_content'])) return 'internal';
        if (preg_match('/\bcontent\s*=\s*(?:[\'"]\s*[\'"])/i', $tableSql) === 1) return 'contentless';
        return 'external';
    }

    /** @param list<array{name:string,type:string,pk:int}> $columns */
    private static function availableRowidAlias(array $columns): ?string
    {
        $names = array_map(static fn(array $column): string => strtolower($column['name']), $columns);
        foreach (['_rowid_', 'rowid', 'oid'] as $alias) if (!in_array($alias, $names, true)) return $alias;
        return null;
    }

    private static function sqliteBindType($value, string $kind): int
    {
        if ($kind === 'blob') return SQLITE3_BLOB;
        if ($kind === 'integer') return SQLITE3_INTEGER;
        if ($kind === 'float' || $kind === 'real') return SQLITE3_FLOAT;
        if ($value === null || $kind === 'null') return SQLITE3_NULL;
        return SQLITE3_TEXT;
    }

    /** The SQL name of the function that registerSqliteCandidateFunction() adds to a connection. */
    private const SQLITE_CANDIDATE_FUNCTION = 'secret_guard_candidate';

    /**
     * The token shapes and the names of secret keys (#1133) that make a value a candidate, in one search that ignores the case.
     * It may find too much, never too little: redactText() decides.
     */
    private const SQLITE_CANDIDATE_RE = '/github_pat_|gh[pousr]_|sk-|xox[abpr]-|AKIA|glpat-|-----BEGIN |pass|secret|token|api_key|apikey|private_key/i';

    /**
     * #1276: add the function that says if a value can hold a secret. It reads each value once. Before, SQLite searched each
     * value once for every pattern and every known secret, about 40 times slower, and it stopped at the first zero byte of a
     * binary value.
     *
     * @param array<array-key,mixed> $known
     */
    private static function registerSqliteCandidateFunction(\SQLite3 $db, array $known): bool
    {
        $needles = [];
        foreach ($known as $secret) {
            $secret = (string)$secret;
            if ($secret === '') continue;
            $needles[$secret] = true;
            foreach (preg_split('/\R/', $secret) ?: [] as $line) {
                if (strlen($line) >= RedactionService::MIN_VALUE_LEN) $needles[$line] = true;
            }
        }
        $needles = array_map('strval', array_keys($needles));
        $calls = 0;
        $late = false;
        return $db->createFunction(self::SQLITE_CANDIDATE_FUNCTION, static function ($value) use ($needles, &$calls, &$late): int {
            // After the time limit the rest of the table is passed over at once; the caller checks the limit and stops the scrub.
            if (!$late && (++$calls % 256) === 0) $late = self::deadlineExceeded();
            if ($late || $value === null) return 0;
            $value = (string)$value;
            // A failed search (false) counts as a candidate.
            if (preg_match(self::SQLITE_CANDIDATE_RE, $value) !== 0) return 1;
            foreach ($needles as $needle) {
                if (strpos($value, $needle) !== false) return 1;
            }
            return 0;
        }, 1);
    }

    private static function quoteSqliteIdentifier(string $value): string
    {
        return '"' . str_replace('"', '""', $value) . '"';
    }

    /** A one-pass stat seam lets tests exercise sizes above the former cap. */
    private static function fileStat(string $file): array|false
    {
        if (self::$fileStatProbeForTests !== null) {
            $stat = (self::$fileStatProbeForTests)($file);
            return is_array($stat) ? $stat : false;
        }
        $stat = @lstat($file);
        return is_array($stat) ? $stat : false;
    }

    /** Read open inode identities once for one live sweep. */
    private static function openFileInodes(): array|false
    {
        if (self::$openFileInodesProbeForTests !== null) {
            $inodes = (self::$openFileInodesProbeForTests)();
            if (array_is_list($inodes)) return array_fill_keys(array_map('strval', $inodes), true);
            return $inodes;
        }
        if (!is_dir('/proc')) return false;
        $descriptors = glob('/proc/[0-9]*/fd/[0-9]*');
        if (!is_array($descriptors) || $descriptors === []) return false;
        $inodes = [];
        foreach ($descriptors as $descriptor) {
            $stat = @stat($descriptor);
            $key = is_array($stat) ? self::inodeKey($stat) : null;
            if ($key !== null) $inodes[$key] = true;
        }
        return $inodes;
    }

    private static function inodeKey(array $stat): ?string
    {
        if (!isset($stat['dev'], $stat['ino'])) return null;
        return (string)$stat['dev'] . ':' . (string)$stat['ino'];
    }

    private static function knownOwnerAgentRunning(string $relative): bool
    {
        if (self::$sqliteOwnerRunningProbeForTests !== null) return self::owningAgentRunning($relative);
        return self::ownerAgentsForSqlite($relative) !== null && self::owningAgentRunning($relative);
    }

    private static function runningAsRoot(): bool
    {
        if (self::$runningAsRootProbeForTests !== null) return (bool)(self::$runningAsRootProbeForTests)();
        return function_exists('posix_geteuid') && posix_geteuid() === 0;
    }

    private static function now(): int
    {
        return self::$clockProbeForTests !== null ? (int)(self::$clockProbeForTests)() : time();
    }

    /**
     * The clock and test probe can change between calls.
     * @phpstan-impure
     */
    private static function deadlineExceeded(): bool
    {
        $limit = self::$scrubLimitSeconds ?? self::snapshotLimitSeconds();
        return self::$scrubStartedAt !== null && self::now() - self::$scrubStartedAt >= $limit;
    }

    /** The random, private key for cache fingerprints and file-prefix proofs. */
    private static function cleanCacheKey(): ?string
    {
        $dir = rtrim(SecretPaths::stateRoot(), '/');
        $keyFile = $dir . '/secret-guard-cache.key';
        $key = is_file($keyFile) ? @file_get_contents($keyFile) : false;
        if (!is_string($key) || strlen($key) !== 64) {
            $fresh = bin2hex(random_bytes(32));
            $fp = @fopen($keyFile, 'x');
            if ($fp !== false) {
                @chmod($keyFile, 0600);
                fwrite($fp, $fresh);
                fclose($fp);
            }
            $key = @file_get_contents($keyFile);
            if (!is_string($key) || preg_match('/^[a-f0-9]{64}$/D', $key) !== 1) return null;
        }
        return $key;
    }

    /**
     * HMAC only the rules that affect the result. Unrelated service edits do
     * not force another scan. Known values and file-prefix proofs stay keyed.
     */
    private static function cleanCacheFingerprint(array $known, ?string &$cacheKey = null): ?string
    {
        $cacheKey = self::cleanCacheKey();
        if ($cacheKey === null) return null;
        $values = array_map('strval', array_values($known));
        sort($values, SORT_STRING);
        $rules = json_encode([
            self::REDACTION_RULE_VERSION,
            self::REDACTION_PATTERNS,
            self::REDACTION_PATTERN_MARKERS,
            self::SECRET_FIELD_KEYS,
            RedactionService::MIN_VALUE_LEN,
        ], JSON_UNESCAPED_SLASHES);
        if (!is_string($rules)) return null;
        return hash_hmac('sha256', 'v2' . "\0" . $rules . "\0" . implode("\0", $values), $cacheKey);
    }

    /**
     * #1069: remove the per-home files of a deleted home from the state folder: its
     * clean-scan cache, its sweep time and its save-failure marker. A later home with
     * the same name then starts with a full scan and no stale alert.
     */
    public static function forgetHome(string $user): void
    {
        if ($user === '') return;
        $safe = preg_replace('/[^A-Za-z0-9_-]/', '_', $user) ?: 'root';
        @unlink(self::cleanCachePath($user));
        @unlink(rtrim(SecretPaths::stateRoot(), '/') . '/secret-guard-sweep-' . $safe . '.ts');
        @unlink(rtrim(SecretPaths::stateRoot(), '/') . '/secret-guard-sweep-progress-' . $safe . '.json');
        @unlink(self::saveFailureMarker($user));
    }

    private static function cleanCachePath(string $user): string
    {
        $safe = preg_replace('/[^A-Za-z0-9_-]/', '_', $user) ?: 'root';
        return rtrim(SecretPaths::stateRoot(), '/') . '/secret-guard-clean-' . $safe . '.json';
    }

    /** @return array{files:array<string,string>,append:array<string,array{size:int,hmac:string}>,progress:array<string,array{offset:int,hmac:string}>} */
    private static function loadCleanCache(string $user, string $fingerprint): array
    {
        $raw = @file_get_contents(self::cleanCachePath($user));
        $data = is_string($raw) ? json_decode($raw, true) : null;
        if (!is_array($data) || ($data['v'] ?? 0) !== 2 || ($data['fp'] ?? '') !== $fingerprint || !is_array($data['files'] ?? null)) {
            return ['files' => [], 'append' => [], 'progress' => []];
        }
        $out = ['files' => [], 'append' => [], 'progress' => []];
        foreach ($data['files'] as $rel => $sig) {
            if (is_string($rel) && is_string($sig) && preg_match('/^\d+:\d+(?:;(?:\d+:\d+|-)){0,2}\|(?:\d+:\d+(?:;(?:\d+:\d+|-)){0,2})?$/D', $sig) === 1) {
                $out['files'][$rel] = $sig;
            }
        }
        foreach (($data['append'] ?? []) as $rel => $proof) {
            if (is_string($rel) && is_array($proof) && (int)($proof['size'] ?? 0) > 0
                && preg_match('/^[a-f0-9]{64}$/D', (string)($proof['hmac'] ?? '')) === 1) {
                $out['append'][$rel] = ['size' => (int)$proof['size'], 'hmac' => (string)$proof['hmac']];
            }
        }
        foreach (($data['progress'] ?? []) as $rel => $progress) {
            if (is_string($rel) && is_array($progress) && (int)($progress['offset'] ?? 0) > 0
                && preg_match('/^[a-f0-9]{64}$/D', (string)($progress['hmac'] ?? '')) === 1) {
                $out['progress'][$rel] = ['offset' => (int)$progress['offset'], 'hmac' => (string)$progress['hmac']];
            }
        }
        return $out;
    }

    private static function sweepProgressPath(string $user): string
    {
        $safe = preg_replace('/[^A-Za-z0-9_-]/', '_', $user !== '' ? $user : 'root');
        return rtrim(SecretPaths::stateRoot(), '/') . '/secret-guard-sweep-progress-' . $safe . '.json';
    }

    /** #1214: where a sweep that reached its file budget stopped. It holds a relative file name and a count, never a value. */
    private static function saveSweepProgress(string $user, string $relative, int $remaining): void
    {
        $path = self::sweepProgressPath($user);
        $tmp = $path . '.tmp-' . getmypid();
        $json = json_encode(['at' => self::now(), 'stopped_at' => $relative, 'remaining' => $remaining, 'reason' => 'file_budget'], JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
        if (!is_string($json) || @file_put_contents($tmp, $json, LOCK_EX) === false) { @unlink($tmp); return; }
        @chmod($tmp, 0600);
        if (!@rename($tmp, $path)) @unlink($tmp);
    }

    private static function clearSweepProgress(string $user): void
    {
        @unlink(self::sweepProgressPath($user));
    }

    /** @param array<string,string> $files @param array<string,array{size:int,hmac:string}> $append @param array<string,array{offset:int,hmac:string}> $progress */
    private static function saveCleanCache(string $user, string $fingerprint, array $files, array $append, array $progress): void
    {
        $path = self::cleanCachePath($user);
        $tmp = $path . '.tmp-' . getmypid();
        $json = json_encode(['v' => 2, 'fp' => $fingerprint, 'files' => $files, 'append' => $append, 'progress' => $progress], JSON_UNESCAPED_SLASHES);
        if (!is_string($json) || @file_put_contents($tmp, $json, LOCK_EX) === false) { @unlink($tmp); return; }
        @chmod($tmp, 0600);
        if (!@rename($tmp, $path)) @unlink($tmp);
    }

    /**
     * #1067: "size:mtime" of a file. For a database it is followed by ";size:mtime" (or
     * ";-" when absent) of its -wal and -journal files: in WAL mode new rows go to the
     * -wal file while the main file keeps its size and mtime. With $forRecord, null when
     * any part changed in the last 2 s (it may still be written; scan it next time).
     */
    /**
     * #1070: "ino:ctime" of a live file (plus ";ino:ctime" or ";-" for -wal and -journal
     * of a database). ctime cannot be set back by touch, so a rewrite that restores the
     * old size and mtime still changes this part. A copy (rsync) gets a new inode and
     * ctime, so this part is only ever compared on the live file itself.
     */
    private static function liveSignature(string $file, bool $database): ?string
    {
        $parts = [];
        foreach ($database ? ['', '-wal', '-journal'] : [''] as $suffix) {
            $path = $file . $suffix;
            clearstatcache(true, $path);
            $stat = @lstat($path);
            if ($stat === false || (($stat['mode'] & 0170000) !== 0100000)) {
                if ($suffix === '') return null;
                $parts[] = '-';
                continue;
            }
            $parts[] = $stat['ino'] . ':' . $stat['ctime'];
        }
        return implode(';', $parts);
    }

    /** #1070: the live home that a detached copy came from (AICLI_SECRET_GUARD_LIVE_ROOT), or null. */
    private static function liveRootForDetached(): ?string
    {
        $root = getenv('AICLI_SECRET_GUARD_LIVE_ROOT');
        if (!is_string($root) || $root === '' || is_link($root)) return null;
        $real = realpath($root);
        return ($real !== false && is_dir($real)) ? $real : null;
    }

    /**
     * #1070: whether a cache entry ("portable|live") still describes a clean file.
     * - Live sweep: the file's size:mtime AND its ino:ctime must match; an entry
     *   without a live part is scanned again (and then gets one).
     * - Detached copy with its live home: the copy's size:mtime must match, and the
     *   live file must still have the same size:mtime and ino:ctime as the live scan
     *   recorded. An entry without a live part is not trusted.
     * - Detached copy without a live home (a bake of a layer): size:mtime only.
     */
    private static function cleanCacheHit(string $entry, string $file, string $rel, bool $detached, ?string $liveRoot): bool
    {
        [$portable, $live] = array_pad(explode('|', $entry, 2), 2, '');
        $database = self::isPotentialSqlitePath($rel);
        if (self::cleanSignature($file, $database, false) !== $portable) return false;
        if (!$detached) return $live !== '' && self::liveSignature($file, $database) === $live;
        if ($liveRoot === null) return true;
        if ($live === '') return false;
        $liveFile = $liveRoot . '/' . $rel;
        return self::cleanSignature($liveFile, $database, false) === $portable
            && self::liveSignature($liveFile, $database) === $live;
    }

    /**
     * #1070: the cache entry to record after a clean scan, or null. The live part is
     * always taken from the live file: the file itself in a live sweep, or the live
     * home's copy source in a backup, when it still has the copy's size:mtime. A bake
     * without a live home records the portable part only.
     */
    private static function cleanCacheEntry(string $file, string $rel, bool $detached, ?string $liveRoot): ?string
    {
        $database = self::isPotentialSqlitePath($rel);
        $portable = self::cleanSignature($file, $database, true);
        if ($portable === null) return null;
        if (!$detached) {
            $live = self::liveSignature($file, $database);
            return $live === null ? null : $portable . '|' . $live;
        }
        if ($liveRoot === null) return $portable . '|';
        $liveFile = $liveRoot . '/' . $rel;
        if (self::cleanSignature($liveFile, $database, false) !== $portable) return null;
        $live = self::liveSignature($liveFile, $database);
        return $live === null ? null : $portable . '|' . $live;
    }

    /** Scan an appended tail after a keyed proof confirms that its old prefix is unchanged. */
    private static function scanAppendedTextFile(
        string $file,
        array $knownValues,
        array $stat,
        bool $fields,
        array $proof,
        string $hmacKey
    ): array {
        $oldSize = (int)($proof['size'] ?? 0);
        if ($oldSize < 1 || $oldSize >= (int)$stat['size'] || strlen((string)($proof['hmac'] ?? '')) !== 64) {
            return ['ok' => false, 'changed' => false, 'counts' => [], 'error' => 'append_untrusted'];
        }
        $in = @fopen($file, 'rb');
        if (!$in) return ['ok' => false, 'changed' => false, 'counts' => [], 'error' => 'text_read_failed'];
        $hash = hash_init('sha256', HASH_HMAC, $hmacKey);
        $remaining = $oldSize;
        while ($remaining > 0) {
            if (self::deadlineExceeded()) {
                fclose($in);
                return ['ok' => false, 'changed' => false, 'counts' => [], 'error' => 'scrub_deadline_exceeded'];
            }
            $chunk = fread($in, min(1048576, $remaining));
            if (!is_string($chunk) || $chunk === '') {
                fclose($in);
                return ['ok' => false, 'changed' => false, 'counts' => [], 'error' => 'append_untrusted'];
            }
            hash_update($hash, $chunk);
            $remaining -= strlen($chunk);
        }
        if (!hash_equals((string)$proof['hmac'], hash_final(hash_copy($hash)))) {
            fclose($in);
            return ['ok' => false, 'changed' => false, 'counts' => [], 'error' => 'append_untrusted'];
        }
        if ($fields && self::lastLineMayHoldSecretField($in, $oldSize)) {
            fclose($in);
            return ['ok' => false, 'changed' => false, 'counts' => [], 'error' => 'append_untrusted'];
        }

        $overlap = 64;
        foreach (array_keys($knownValues) as $value) $overlap = max($overlap, strlen($value));
        $scanStart = max(0, $oldSize - $overlap);
        if (fseek($in, $scanStart) !== 0) {
            fclose($in);
            return ['ok' => false, 'changed' => false, 'counts' => [], 'error' => 'append_untrusted'];
        }
        while (!feof($in)) {
            if (self::deadlineExceeded()) {
                fclose($in);
                return ['ok' => false, 'changed' => false, 'counts' => [], 'error' => 'scrub_deadline_exceeded'];
            }
            $lineStart = ftell($in);
            $line = fgets($in);
            if ($line === false) {
                if (!feof($in)) {
                    fclose($in);
                    return ['ok' => false, 'changed' => false, 'counts' => [], 'error' => 'text_read_failed'];
                }
                break;
            }
            if (self::deadlineExceeded()) {
                fclose($in);
                return ['ok' => false, 'changed' => false, 'counts' => [], 'error' => 'scrub_deadline_exceeded'];
            }
            $checked = self::redactTextWithValues($line, $knownValues, $fields);
            if ($checked['text'] !== $line) {
                fclose($in);
                return ['ok' => true, 'changed' => true, 'counts' => $checked['counts']];
            }
            $lineEnd = ftell($in);
            if ($hash !== null && is_int($lineStart) && is_int($lineEnd) && $lineEnd > $oldSize) {
                $skip = max(0, $oldSize - $lineStart);
                hash_update($hash, substr($line, $skip));
            }
        }
        if (self::deadlineExceeded()) {
            fclose($in);
            return ['ok' => false, 'changed' => false, 'counts' => [], 'error' => 'scrub_deadline_exceeded'];
        }
        fclose($in);
        $after = self::fileStat($file);
        if ($after === false || $after['ino'] !== $stat['ino'] || $after['size'] !== $stat['size'] || $after['mtime'] !== $stat['mtime']) {
            return ['ok' => false, 'changed' => false, 'counts' => [], 'error' => 'text_changed_during_scan'];
        }
        return ['ok' => true, 'changed' => false, 'counts' => [], 'source_hmac' => hash_final($hash)];
    }

    /** A field key in the unfinished last line can become a match after append. */
    private static function lastLineMayHoldSecretField($in, int $end): bool
    {
        if ($end < 1 || fseek($in, 0) !== 0) return true;
        $position = $end;
        $lineStart = 0;
        while ($position > 0) {
            $chunkStart = max(0, $position - 65536);
            if (fseek($in, $chunkStart) !== 0) return true;
            $chunk = fread($in, $position - $chunkStart);
            if (!is_string($chunk)) return true;
            $newline = strrpos($chunk, "\n");
            if ($newline !== false) {
                $lineStart = $chunkStart + $newline + 1;
                break;
            }
            $position = $chunkStart;
        }
        $keys = implode('|', array_map(static fn(string $key): string => preg_quote($key, '~'), self::SECRET_FIELD_KEYS));
        if (fseek($in, $lineStart) !== 0) return true;
        $carry = '';
        $remaining = $end - $lineStart;
        while ($remaining > 0) {
            $chunk = fread($in, min(65536, $remaining));
            if (!is_string($chunk) || $chunk === '') return true;
            $probe = $carry . $chunk;
            if (preg_match('~(?:' . $keys . ')~i', $probe) === 1) return true;
            $carry = substr($probe, -32);
            $remaining -= strlen($chunk);
        }
        return false;
    }

    private static function cleanSignature(string $file, bool $database, bool $forRecord): ?string
    {
        $parts = [];
        foreach ($database ? ['', '-wal', '-journal'] : [''] as $suffix) {
            $path = $file . $suffix;
            clearstatcache(true, $path);
            $stat = @lstat($path);
            if ($stat === false || (($stat['mode'] & 0170000) !== 0100000)) {
                if ($suffix === '') return null;
                $parts[] = '-';
                continue;
            }
            if ($forRecord && self::now() - (int)$stat['mtime'] < 2) return null;
            $parts[] = $stat['size'] . ':' . $stat['mtime'];
        }
        return implode(';', $parts);
    }

    private static function beginScrub(string $scope): void
    {
        $started = getenv('AICLI_SECRET_GUARD_STARTED_AT');
        self::$scrubStartedAt = $scope === 'sweep' && self::$sweepRunStartedAt !== null
            ? self::$sweepRunStartedAt
            : ((is_string($started) && ctype_digit($started)) ? (int)$started : self::now());
        self::$scrubLimitSeconds = $scope === 'sweep' ? self::sweepLimitSeconds() : self::snapshotLimitSeconds();
        self::$scrubFilesRead = 0;
        self::$scrubFileBudget = $scope === 'sweep' ? self::sweepFileBudget() : null;
    }

    private static function textStageFailure(string $user, string $relative, string $reason): array
    {
        $result = ['ok' => false, 'changed' => [], 'counts' => [], 'skipped' => [$relative], 'error' => $reason];
        self::recordSummary('snapshot', $result, $user);
        return ['ok' => false, 'files' => [], 'counts' => [], 'skipped' => [$relative], 'error' => $reason];
    }

    /** Call after the layer or backup is durable. It clears the one alert for this save cycle. */
    public static function saveCompleted(string $user): void
    {
        $id = self::saveFailureActivityId($user);
        if (class_exists(ActivityService::class)) ActivityService::dismiss($id);
        @unlink(self::saveFailureMarker($user));
    }

    /**
     * #1364: remove a save card that an older version made with its old text. Its marker goes too, so a fault that is
     * still there makes a card with the new text. The caller passes only a card without the healthCard mark.
     */
    public static function dropOldSaveCard(string $opId): bool
    {
        if (preg_match('/^secret_guard_save_([0-9a-f]{24})$/D', $opId, $m) !== 1) return false;
        ActivityService::dismiss($opId);
        @unlink(rtrim(SecretPaths::stateRoot(), '/') . '/secret-guard-save-failure-' . $m[1] . '.json');
        return true;
    }

    private static function saveFailureActivityId(string $user): string
    {
        return 'secret_guard_save_' . substr(hash('sha256', $user !== '' ? $user : 'root'), 0, 24);
    }

    private static function saveFailureMarker(string $user): string
    {
        return rtrim(SecretPaths::stateRoot(), '/') . '/secret-guard-save-failure-' . substr(hash('sha256', $user !== '' ? $user : 'root'), 0, 24) . '.json';
    }

    private static function raiseSaveFailure(string $user, string $relative, string $reason): void
    {
        $marker = self::saveFailureMarker($user);
        if (is_file($marker)) return;
        $root = dirname($marker);
        if (!is_dir($root) && !@mkdir($root, 0700, true)) return;
        $safeName = self::redactText($relative, self::knownSecrets())['text'];
        $scheduled = false;
        try {
            // Only a home on a flash drive is saved on a timer; a home in plain folders has no scheduled save.
            $scheduled = FileStorage::backendForPath((string)StoragePathResolver::homePersistPath($user))['supportsBake'];
        } catch (\Throwable $e) {
            $scheduled = false;
        }
        $title = $scheduled ? 'Changes in your home are not saved yet' : 'The secret check needs attention';
        $message = self::failureNoticeText($reason) . ($scheduled
            ? ' The plugin tries again at the next save.'
            : ' Review the details, then try again.');
        try {
            if (class_exists(ActivityService::class)) {
                ActivityService::fail(self::saveFailureActivityId($user), $message, 'Review the details and try again.', [
                    'type' => 'storage',
                    'label' => $title,
                    'meta' => [
                        'tool' => 'secret_guard', 'kind' => 'notice', 'user' => $user,
                        'healthCard' => true, 'tone' => 'attention', 'text' => $message, 'action' => '',
                        'details' => [
                            ['label' => 'File', 'value' => $safeName, 'mono' => true],
                            ['label' => 'Cause', 'value' => $reason],
                        ],
                    ],
                ]);
            }
            @file_put_contents($marker, json_encode(['file' => $safeName, 'reason' => $reason, 'at' => self::now()], JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE), LOCK_EX);
        } catch (\Throwable $e) {
            if (class_exists(LogService::class)) LogService::log('secret guard failure notice could not be recorded', LogService::LOG_WARN, 'SecretGuardService');
        }
    }

    private static function failureNoticeText(string $reason): string
    {
        if ($reason === 'scrub_deadline_exceeded') return 'The check for saved secrets took too long.';
        return 'The check for saved secrets did not finish. ' . ucfirst(self::failureReason($reason)) . '.';
    }

    private static function failureReason(string $reason): string
    {
        return [
            'home_unavailable' => 'the home is not available',
            'text_read_failed' => 'a text file could not be read',
            'text_redaction_failed' => 'a text file could not be redacted',
            'stage_write_failed' => 'the staged file could not be written',
            'text_write_failed' => 'the redacted file could not be written',
            'text_changed_during_scan' => 'a file changed during the scan',
            'sqlite_unstaged' => 'a SQLite file has no checked backup copy',
            'sqlite_file_unavailable' => 'a checked SQLite copy is not available',
            'sqlite_invalid' => 'a SQLite file is invalid',
            'sqlite_extension_unavailable' => 'SQLite support is unavailable',
            'sqlite_temp_store_failed' => 'temporary SQLite storage could not be prepared',
            'sqlite_quick_check_failed' => 'the SQLite integrity check failed',
            'sqlite_index_rebuild_failed' => 'a full-text search index could not be rebuilt',
            'scrub_deadline_exceeded' => 'the configured secret check time limit was reached',
        ][$reason] ?? 'the secret check could not finish';
    }

    private static function owningAgentRunning(string $relative): bool
    {
        if (self::$sqliteOwnerRunningProbeForTests !== null) return (self::$sqliteOwnerRunningProbeForTests)($relative);
        $agents = self::ownerAgentsForSqlite($relative);
        $running = self::runningAgents();
        if ($agents === null) return $running !== [];
        foreach ($agents as $agent) if (isset($running[$agent])) return true;
        return false;
    }

    /**
     * #1136: the agent ids of the running workspaces. A live scrub finds them once (scrubTree resets the memo); a call
     * outside a scrub asks each time.
     * @return array<string,true>
     */
    private static function runningAgents(): array
    {
        if (self::$runningAgentsMemo !== null) return self::$runningAgentsMemo;
        $sessions = self::$workspacesProbeForTests !== null
            ? (self::$workspacesProbeForTests)()
            : (ConfigService::getWorkspaces()['sessions'] ?? []);
        $running = [];
        foreach ($sessions as $workspace) {
            if (!is_array($workspace)) continue;
            $agent = (string)($workspace['agentId'] ?? '');
            $id = (string)($workspace['id'] ?? '');
            if ($id === '' || isset($running[$agent])) continue;
            if (self::$agentRunningProbeForTests !== null ? (self::$agentRunningProbeForTests)($id) : ProcessManager::isRunning($id)) {
                $running[$agent] = true;
            }
        }
        if (self::$runningAgentsMemoActive) self::$runningAgentsMemo = $running;
        return $running;
    }

    /** @return list<string>|null */
    private static function ownerAgentsForSqlite(string $relative): ?array
    {
        $map = [
            '.claude.json' => ['claude-code'],
            'opencode2-xdg' => ['opencode2'], 'aicli-opencode2' => ['opencode2'],
            '.config/opencode/' => ['opencode'], '.local/share/opencode/' => ['opencode'], 'aicli-opencode' => ['opencode'], '/opencode/' => ['opencode'],
            '.local/share/kilo/' => ['kilocode'], '.local/share/goose/' => ['goose'],
            '.codex/' => ['codex-cli'], '.claude/' => ['claude-code'], '.gemini/' => ['gemini-cli', 'antigravity-cli'],
            '.qwen/' => ['qwen-code'], '.factory/' => ['factory-cli'], '.pi/' => ['pi-coder'],
            '.copilot/' => ['gh-copilot'], '.kimi-code/' => ['kimi-code'], '.grok/' => ['grok-build'],
            '.config/goose/' => ['goose'], '.config/kilo/' => ['kilocode'], '.config/nanocoder/' => ['nanocoder'],
        ];
        foreach ($map as $needle => $agents) {
            if (strpos($relative, $needle) !== false) return $agents;
        }
        return null;
    }

    /**
     * #1184: one summary of a secret check. The event ledger keeps every check, with the file lists as data.
     * The Activity tray gets a record only when the check removed a secret, and a notice only when a check
     * could not look at a file. A check that only skipped files in use (the normal case) shows nothing.
     *
     * @param array<string,mixed> $summary
     */
    private static function recordSummary(string $scope, array $summary, string $user = ''): void
    {
        $ok = !empty($summary['ok']);
        if ($ok && $scope === 'sweep' && class_exists(ActivityService::class)) {
            try { ActivityService::dismiss(self::checkGapActivityId($user)); } catch (\Throwable $e) { /* the next check tries again */ }
        }
        if (($summary['changed'] ?? []) === [] && ($summary['skipped'] ?? []) === [] && $ok) return;
        $changedAll = array_values($summary['changed'] ?? []);
        $skippedAll = array_values($summary['skipped'] ?? []);
        $changed = self::safeRelativeNames(array_slice($changedAll, 0, 40));
        $skipped = self::safeRelativeNames(array_slice($skippedAll, 0, 40));
        $counts = $summary['counts'] ?? [];
        $matches = (int)array_sum($counts);
        $summaryText = 'Secret guard ' . $scope . ': ' . $matches . ' match(es) in ' . count($changedAll) . ' file(s)';
        if ($skippedAll !== []) $summaryText .= '; ' . count($skippedAll) . ' skipped';
        $error = (string)($summary['error'] ?? '');
        if (!$ok) $summaryText .= ($scope === 'backup' ? '; backup check stopped' : '; save refused') . ($error !== '' ? ': ' . $error : '');
        $data = ['scope' => $scope, 'user' => $user, 'counts' => $counts, 'changed' => $changed, 'skipped' => $skipped, 'ok' => $ok];
        if ($error !== '') $data['error'] = $error;
        try {
            if (class_exists(EventLedger::class)) EventLedger::append('secret_guard.scrubbed', [], $summaryText, $data, ['type' => 'system', 'user' => 'secret-guard']);
            if (!$ok && $scope === 'backup') {
                // The backup's own health card reads this event. A backup scrub must not create a save card.
            } elseif (!$ok && $scope === 'snapshot') {
                $relative = (string)($skipped[0] ?? 'home');
                self::raiseSaveFailure($user, $relative, $error !== '' ? $error : 'text_redaction_failed');
            } elseif (!$ok) {
                self::raiseCheckGap($user, count($skippedAll), $error);
            } elseif (($matches > 0 || $changedAll !== []) && class_exists(ActivityService::class)) {
                self::recordRemoval($scope, $user, $matches, $changed, count($changedAll));
            }
        } catch (\Throwable $e) {
            if (class_exists(LogService::class)) LogService::log('secret guard activity record failed', LogService::LOG_WARN, 'SecretGuardService');
        }
    }

    /**
     * The place of a file for a person: "Codex sessions", "Claude Code projects", "Home files". It names an agent and
     * its top folder, never a file. A name that could carry a value is not used.
     */
    private static function fileGroup(string $relative): string
    {
        $names = ['.codex' => 'Codex', '.claude' => 'Claude Code', '.gemini' => 'Gemini', '.qwen' => 'Qwen', '.factory' => 'Factory',
            '.pi' => 'Pi', '.copilot' => 'Copilot', '.kimi-code' => 'Kimi', '.grok' => 'Grok', '.aicli' => 'AI Cli Agents'];
        $parts = explode('/', ltrim(str_replace('\\', '/', $relative), '/'));
        $safe = static fn(string $s): bool => (bool)preg_match('/^[A-Za-z][A-Za-z0-9_-]{0,23}$/D', $s);
        if (isset($names[$parts[0]])) {
            return $names[$parts[0]] . ' ' . (count($parts) > 2 && $safe($parts[1]) ? $parts[1] : 'files');
        }
        if (in_array($parts[0], ['.config', '.local'], true)) {
            $i = $parts[0] === '.local' ? 2 : 1;
            $app = $parts[$i] ?? '';
            if (count($parts) > $i + 1 && $safe($app)) return ucfirst($app) . ' files';
        }
        return count($parts) === 1 ? 'Home files' : 'Other files';
    }

    /**
     * @param list<string> $changed relative names, already redacted
     * @return list<array{label:string,count:int,paths:list<string>}>
     */
    private static function groupChanged(array $changed, int $total): array
    {
        $groups = [];
        foreach ($changed as $rel) {
            $label = self::fileGroup($rel);
            $groups[$label]['paths'][] = $rel;
        }
        $out = [];
        foreach ($groups as $label => $g) $out[] = ['label' => $label, 'count' => count($g['paths']), 'paths' => $g['paths']];
        usort($out, static fn(array $a, array $b): int => $b['count'] <=> $a['count']);
        // A check that changed more files than the list holds: the biggest group carries the rest, so the counts add up.
        $rest = $total - count($changed);
        if ($rest > 0 && $out !== []) $out[0]['count'] += $rest;
        return $out;
    }

    private static function plural(int $n, string $one, string $many): string
    {
        return $n . ' ' . ($n === 1 ? $one : $many);
    }

    /** One tray record per kind of check. A repeat check updates it: same record, a count, a new time. */
    private static function recordRemoval(string $scope, string $user, int $matches, array $changed, int $changedTotal): void
    {
        $op = 'secret_guard_record_' . preg_replace('/[^A-Za-z0-9]/', '', $scope);
        $groups = self::groupChanged($changed, $changedTotal);
        $lead = $matches > 0 ? self::plural($matches, 'secret', 'secrets') . ' removed' : 'Secrets removed';
        $where = count($groups) === 1 ? ' in ' . $groups[0]['label'] : (count($groups) > 1 ? ' in ' . count($groups) . ' places' : '');
        $sentence = $lead . ' from ' . self::plural($changedTotal, 'file', 'files') . $where . '.';
        $prior = ActivityService::get($op);
        $count = (int)(($prior['meta']['count'] ?? 0)) + 1;
        $step = $count > 1 ? $sentence . ' Found in ' . $count . ' checks; this is the newest.' : $sentence;
        ActivityService::register($op, 'admin', 'Secrets removed from agent files', ['meta' => ['tool' => 'secret_guard', 'kind' => 'record', 'count' => $count, 'files' => $groups]]);
        ActivityService::finish($op, $step);
    }

    private static function checkGapActivityId(string $user): string
    {
        return 'secret_guard_gap_' . substr(hash('sha256', $user !== '' ? $user : 'root'), 0, 24);
    }

    /** A check that could not look at a file for a real reason. It gives the count and the reason, never the names. */
    private static function raiseCheckGap(string $user, int $files, string $reason): void
    {
        if ($reason === 'scrub_deadline_exceeded' || !class_exists(ActivityService::class)) return; // the next check continues where this one stopped
        $files = max(1, $files);
        $message = self::plural($files, 'file', 'files') . ' could not be checked for secrets: ' . self::failureReason($reason) . '.';
        ActivityService::fail(self::checkGapActivityId($user), $message, 'The next check tries again.', [
            'type' => 'admin',
            'label' => 'Secret check needs attention',
            'meta' => ['tool' => 'secret_guard', 'kind' => 'notice', 'user' => $user],
        ]);
    }

    /** Remove token-shaped or vault values from paths before they enter activity records. */
    private static function safeRelativeNames(array $paths): array
    {
        return array_map(static fn($path): string => self::redactText((string)$path, self::knownSecrets())['text'], $paths);
    }
}
