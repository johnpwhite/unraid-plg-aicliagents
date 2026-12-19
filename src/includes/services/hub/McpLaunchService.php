<?php
/**
 * <module_context>
 *     <name>McpLaunchService</name>
 *     <description>The logic of the Config Hub launcher (src/scripts/mcp-launch.php, docs/specs/HUB_SECRET_LAUNCHER.md, #1126). An agent
 *     file holds a launcher entry for each Config Hub server that uses a vault secret. The agent starts the launcher. The launcher reads the
 *     server list and the vault that its own view gives it, resolves the {KEY} placeholders, and starts the real server with the values in
 *     its environment only (never in argv). A remote server runs through McpHttpBridge.</description>
 *     <dependencies>HubStore (server list), HubProjector (defRev), SecretService and SecretPaths (vault), FeatureSwitches, McpHttpBridge.</dependencies>
 *     <constraints>STDOUT is the JSON-RPC pipe of the agent: nothing is written to it before the server starts. Every message goes to STDERR as one line
 *     "aicli-mcp-launch: server: text" and holds key names only, never a value. The launcher reads only fixed paths. The env seams AICLI_SECRET_VAULT_FILE,
 *     AICLI_HUB_STATE_DIR, AICLI_FLASH_ROOT and AICLI_STATE_ROOT count in test mode only, because the agent controls the environment of the launcher.
 *     It reads the vault with the rights of its own user: in a protected helper the vault path is the filtered copy, so a key the helper was not given is
 *     absent. A user other than root cannot read the vault and gets no secret (spec decision D1). The plugin state is never written.</constraints>
 * </module_context>
 */
namespace AICliAgents\Services\Hub;

use AICliAgents\Services\FeatureSwitches;
use AICliAgents\Services\SecretPaths;
use AICliAgents\Services\SecretService;

class McpLaunchService {

    public const EXIT_USAGE = 64;
    public const EXIT_INTERNAL = 70;
    public const EXIT_CONFIG = 78;
    public const EXIT_NOT_FOUND = 127;

    /** The environment variables that move a path of the plugin. A process that is no test run never honours them (M3). */
    public const SEAM_VARIABLES = ['AICLI_TEST_MODE', 'AICLI_FLASH_ROOT', 'AICLI_STATE_ROOT', 'AICLI_HUB_STATE_DIR', 'AICLI_HUB_HOME',
        'AICLI_SECRET_VAULT_FILE', 'AICLI_BOOT_CONFIG_ROOT', 'AICLI_BOOT_STORAGE_ROOT'];

    /** @var ?bool test seam for seamsAllowed() */
    public static ?bool $seamsForTests = null;
    /** @var ?callable test seam: replaces the inner run, to test the catch-all */
    public static $innerForTests = null;

    /**
     * M3: may a path seam move the launcher's paths? Only when the constant AICLI_TEST_TMP is defined (tests/bootstrap.php, or a
     * `-d auto_prepend_file` option of the test's php command). The environment variable AICLI_TEST_MODE does not count: the process that
     * starts the launcher (the agent) controls its environment.
     */
    public static function seamsAllowed(): bool {
        return self::$seamsForTests ?? defined('AICLI_TEST_TMP');
    }

    /** M3: a process that is no test run removes every path seam from its environment, so no later code can honour one. */
    public static function scrubSeams(): void {
        if (self::seamsAllowed()) return;
        foreach (self::SEAM_VARIABLES as $name) putenv($name);
    }

    /**
     * The vault file that the launcher reads. The env seam counts in a test run only (M3).
     */
    public static function vaultFile(): string {
        if (self::seamsAllowed()) return SecretService::getAgentSecretsPath();
        return SecretPaths::LIVE_FLASH_ROOT . '/secrets.cfg';
    }

    /**
     * The plugin settings that the launcher needs (the session user and the Config Hub switch), read WITHOUT ConfigService::getConfig():
     * that call can write the config file (a migration), and the launcher runs in a view where flash is read only. This only reads.
     * @return array<string,string>
     */
    public static function readConfig(): array {
        $file = (self::seamsAllowed() ? SecretPaths::flashRoot() : SecretPaths::LIVE_FLASH_ROOT) . '/unraid-aicliagents.cfg';
        if (!is_file($file)) return [];
        $parsed = @parse_ini_string((string)@file_get_contents($file), false, INI_SCANNER_NORMAL);
        if (!is_array($parsed)) return [];
        $out = [];
        foreach ($parsed as $k => $v) if (is_scalar($v)) $out[(string)$k] = (string)$v;
        return $out;
    }

    /**
     * Resolve {KEY} placeholders from the vault. A value that still holds an unresolved placeholder is dropped, never sent as the literal {KEY}.
     * @param array<string,mixed> $values
     * @param array<string,string> $vault
     * @return array{values:array<string,string>,missing:list<string>}
     */
    public static function resolve(array $values, array $vault): array {
        $out = [];
        $missing = [];
        foreach ($values as $k => $v) {
            $gone = false;
            $text = (string)preg_replace_callback('/\{([A-Z][A-Z0-9_]{1,127})\}/', static function (array $m) use ($vault, &$gone, &$missing): string {
                if (array_key_exists($m[1], $vault) && !SecretService::isInternalKey($m[1])) return (string)$vault[$m[1]];
                $gone = true;
                $missing[$m[1]] = true;
                return $m[0];
            }, (string)$v);
            if (!$gone) $out[(string)$k] = $text;
        }
        return ['values' => $out, 'missing' => array_map('strval', array_keys($missing))];
    }

    /**
     * Read the vault that this process is given. Warnings go to $warn as plain words.
     * @return array<string,string>
     */
    private static function readVault(callable $warn): array {
        if (!self::seamsAllowed()) putenv('AICLI_SECRET_VAULT_FILE'); // the seam is the agent's to set, so it is not honoured
        $file = self::vaultFile();
        if (!file_exists($file)) return [];
        if (!is_readable($file)) {
            $user = function_exists('posix_getpwuid') && function_exists('posix_geteuid')
                ? (string)((posix_getpwuid(posix_geteuid()) ?: [])['name'] ?? posix_geteuid()) : 'this user';
            $warn("the secret vault cannot be read as user $user; secret values are not set");
            return [];
        }
        $raw = SecretService::readIniFileOrNull($file);
        if ($raw === null) {
            $warn('the secret vault cannot be read; secret values are not set');
            return [];
        }
        $out = [];
        foreach ($raw as $k => $v) {
            if (!SecretService::isInternalKey((string)$k)) $out[(string)$k] = (string)$v;
        }
        return $out;
    }

    /** @return list<string> every vault key that a definition names (in env, headers or url), internal ones too */
    private static function placeholderKeysOf(array $def): array {
        $values = [];
        foreach (['env', 'headers'] as $map) {
            if (is_array($def[$map] ?? null)) foreach ($def[$map] as $v) $values[] = (string)$v;
        }
        if (is_string($def['url'] ?? null)) $values[] = $def['url'];
        $keys = [];
        foreach ($values as $v) {
            if (preg_match_all('/\{([A-Z][A-Z0-9_]{1,127})\}/', $v, $m)) foreach ($m[1] as $k) $keys[$k] = true;
        }
        return array_map('strval', array_keys($keys));
    }

    /**
     * B5: a secret from a header or from the URL must not go over plain http, except to the machine itself (localhost, 127.0.0.1, ::1).
     * Returns the plain refusal text, or null. $url is the address AFTER the secret placeholders are filled in (a placeholder in the
     * scheme, the user name or the host is refused before that, see plan()). $pin gets the checked addresses of a host name, so the
     * connection can be held to them (McpHttpBridge pins them with CURLOPT_RESOLVE).
     * @param ?array{host:string,port:int,addresses:list<string>} $pin
     */
    private static function plainHttpProblem(string $url, array $def, ?array &$pin = null): ?string {
        $pin = null;
        $p = parse_url($url);
        if (!is_array($p) || strtolower((string)($p['scheme'] ?? '')) !== 'http') return null;
        if (self::placeholderKeysOf($def) === []) return null;
        $host = strtolower(trim((string)($p['host'] ?? ''), '[]'));
        if (in_array($host, ['localhost', '127.0.0.1', '::1'], true)) return null;
        // Opt-in for this one server (PR #50 by Joly0), and only for a host on the local network. A public host never gets a secret over http.
        if (!empty($def['allowPlainHttp'])) {
            $addresses = self::localNetworkAddresses($host);
            if ($addresses !== null) {
                // A name is held to the addresses that were just checked: a changed DNS answer cannot lead the secret to a public host.
                if (filter_var(trim($host, '[]'), FILTER_VALIDATE_IP) === false) {
                    $pin = ['host' => $host, 'port' => (int)($p['port'] ?? 80), 'addresses' => $addresses];
                }
                return null;
            }
            if (self::$lookupEmptyFor === $host) {
                self::$lookupEmptyFor = null;
                return "the name $host could not be looked up, so the secret stays unused; check the name, or use the IP address of the server";
            }
            return "a secret would be sent over plain http to $host; the plain http choice works only for a server on your own local network (an address such as 192.168.1.5, or a name that points to one), so use an https address, or the secret stays unused";
        }
        return "a secret would be sent over plain http to $host; use an https address, or the secret stays unused";
    }

    /**
     * True when a {SECRET} placeholder sits in the user name, the host or the port of a plain http address (before the first / ? or #).
     * An https address may hold a secret there (https://user:{PASS}@host, https://{TENANT}.example.com): its scheme is fixed, and the
     * plain http check runs on the filled address anyway.
     */
    private static function placeholderInAddressStart(string $url): bool {
        if (strpos($url, '{') === false || preg_match('#^http://#i', $url) !== 1) return false;
        $start = preg_match('#^[^/?\#]*(//[^/?\#]*)?#', $url, $m) === 1 ? $m[0] : $url;
        return preg_match('/\{[A-Z][A-Z0-9_]{1,127}\}/', $start) === 1;
    }

    /** @var ?string the last name that had no address at the lookup (so the refusal can say that) */
    private static ?string $lookupEmptyFor = null;
    /** Seconds after which the lookup of a name stops asking for more addresses. */
    private const LOOKUP_BUDGET_SECONDS = 4.0;

    /** One trailing dot of the host is the same name: the plan, the check and the pin all use the host without it. */
    private static function withoutHostDot(string $url): string {
        return (string)preg_replace('#^(http://(?:[^/?\#@]*@)?[^/?\#:@\[]+)\.((?::\d+)?(?:[/?\#]|$))#i', '$1$2', $url);
    }

    /** @var ?callable test seam: fn(string $host): list<string> replaces the name lookup (counts only when seamsAllowed()) */
    public static $resolverForTests = null;

    /**
     * True when $host is an address or a name that belongs to the local network. See localNetworkAddresses().
     */
    public static function isLocalNetworkHost(string $host): bool {
        return self::localNetworkAddresses($host) !== null;
    }

    /**
     * The addresses of a local-network host, or null when the host is not on the local network.
     * An IP address is on the local network when it is IPv4 10/8, 172.16/12, 192.168/16 or 169.254/16 (also as IPv4-mapped IPv6,
     * ::ffff:192.168.1.5), or IPv6 fc00::/7 or fe80::/10. A host written as a number (134744072, 0x08080808, 010.8.8.8, 8.8.2056) is
     * refused: only a dotted address of four plain numbers counts. A name counts only when it has one label (no dot) or ends in .local,
     * .lan or .home.arpa, AND the name is looked up and EVERY address it has is on the local network. A name that has no address is refused.
     * @return ?list<string>
     */
    public static function localNetworkAddresses(string $host): ?array {
        $host = strtolower(trim($host, "[] \t"));
        if ($host !== '' && substr($host, -1) === '.') $host = substr($host, 0, -1); // one trailing dot is the same name
        if ($host === '' || substr($host, -1) === '.') return null;
        if (strpos($host, ':') !== false) {
            return (filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false && self::isLocalAddress($host)) ? [$host] : null;
        }
        // Every label a number (decimal, octal or 0x hex): an address in a short or odd form, which a connection may read as a public one.
        if (preg_match('/^(0x[0-9a-f]*|[0-9]+)(\.(0x[0-9a-f]*|[0-9]+))*$/D', $host) === 1) {
            return (filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false && self::isLocalAddress($host)) ? [$host] : null;
        }
        if (!preg_match('/^[a-z0-9]([a-z0-9-]*[a-z0-9])?(\.[a-z0-9]([a-z0-9-]*[a-z0-9])?)*$/D', $host)) return null;
        if (strpos($host, '.') !== false && preg_match('/\.(local|lan)$|\.home\.arpa$/D', $host) !== 1) return null;
        $found = self::lookupAddresses($host);
        self::$lookupEmptyFor = null;
        if ($found === []) { self::$lookupEmptyFor = $host; return null; }
        foreach ($found as $address) {
            if (!self::isLocalAddress($address)) return null;
        }
        return $found;
    }

    /** True when one IP address (not a name) is on the local network. */
    private static function isLocalAddress(string $ip): bool {
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
            $o = array_map('intval', explode('.', $ip));
            return $o[0] === 10 || ($o[0] === 172 && $o[1] >= 16 && $o[1] <= 31) || ($o[0] === 192 && $o[1] === 168) || ($o[0] === 169 && $o[1] === 254);
        }
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) === false) return false;
        $bin = @inet_pton($ip);
        if ($bin === false || strlen($bin) !== 16) return false;
        // IPv4-mapped IPv6 (::ffff:a.b.c.d): the address is the IPv4 one.
        if (substr($bin, 0, 12) === "\0\0\0\0\0\0\0\0\0\0\xff\xff") return self::isLocalAddress((string)inet_ntop(substr($bin, 12)));
        $b0 = ord($bin[0]);
        $b1 = ord($bin[1]);
        if (($b0 & 0xFE) === 0xFC) return true;                  // fc00::/7
        return $b0 === 0xFE && ($b1 & 0xC0) === 0x80;            // fe80::/10
    }

    /** @return list<string> every IPv4 and IPv6 address of a name; empty when it has none */
    private static function lookupAddresses(string $host): array {
        if (self::$resolverForTests !== null && self::seamsAllowed()) return array_values(array_map('strval', (self::$resolverForTests)($host)));
        $out = [];
        // Time budget: the launcher runs once, so the resolver reads these limits at its first use (2 seconds, one try for each server).
        // The second lookup (IPv6) is skipped when the first one used up the budget.
        if (getenv('RES_OPTIONS') === false) putenv('RES_OPTIONS=timeout:2 attempts:1');
        $started = microtime(true);
        $v4 = function_exists('gethostbynamel') ? @gethostbynamel($host) : false;
        if (is_array($v4)) foreach ($v4 as $a) $out[$a] = true;
        $v6 = (function_exists('dns_get_record') && microtime(true) - $started < self::LOOKUP_BUDGET_SECONDS) ? @dns_get_record($host, DNS_AAAA) : false;
        if (is_array($v6)) foreach ($v6 as $row) if (is_string($row['ipv6'] ?? null)) $out[$row['ipv6']] = true;
        return array_map('strval', array_keys($out));
    }

    /** Find the command: an absolute path, a path with a slash (relative to the folder), or a search of PATH. */
    private static function findCommand(string $command, string $path): ?string {
        if ($command === '') return null;
        if (strpos($command, '/') !== false) return (is_file($command) && is_executable($command)) ? $command : null;
        foreach (explode(':', $path) as $dir) {
            if ($dir === '') continue;
            $candidate = rtrim($dir, '/') . '/' . $command;
            if (is_file($candidate) && is_executable($candidate)) return $candidate;
        }
        return null;
    }

    /**
     * Decide what to start. No process is started and nothing is written.
     * @param array{server?:string,agent?:string,rev?:string} $opts
     * @param array<string,string> $inheritedEnv
     * @param callable $warn fn(string $text): void, one plain line, never a value
     * @return array<string,mixed> with `exit` and `message` when the launcher must stop; else `kind` stdio (path, argv, env) or http/sse (url, headers, dropped)
     */
    public static function plan(array $opts, array $inheritedEnv, callable $warn): array {
        $name = (string)($opts['server'] ?? '');
        if (preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,63}$/D', $name) !== 1) {
            return ['exit' => self::EXIT_USAGE, 'message' => 'usage: mcp-launch.php --server=<name> --agent=<id> [--rev=<hex>]'];
        }
        $agent = (string)($opts['agent'] ?? '');
        $stop = static fn(string $why, int $code = self::EXIT_CONFIG): array => ['exit' => $code, 'message' => $why];

        $store = HubStore::readMcpForLaunch();
        if ($store['servers'] === null) return $stop((string)$store['problem']);
        $def = $store['servers'][$name] ?? null;
        if (!is_array($def)) return $stop('this server is no longer in the Config Hub');
        if (!empty($def['disabled'])) return $stop('this server is switched off in the Config Hub');
        if (!in_array($agent, $def['enabledFor'] ?? [], true)) return $stop("this server is not enabled for $agent");
        if (!FeatureSwitches::enabled('confighub', self::readConfig())) return $stop('the Config Hub is switched off');

        // M2: the agent file holds the rev of the definition that the plugin projected. The store is in the shared home, so another workspace
        // can edit it. A definition that differs from the projected one takes effect only after the plugin projects it again.
        $rev = (string)($opts['rev'] ?? '');
        if ($rev === '' || $rev !== HubProjector::defRev($def)) {
            return $stop('this server changed after the plugin wrote this agent file; press Apply to agents in the Config Hub, then start it again');
        }
        // M2: the same checks as a save in the Config Hub, on the definition that was read (a raw secret, a bad name, a reserved header ...).
        $problems = [];
        $clean = HubStore::normalizeServer($def, $problems);
        if ($clean === null) return $stop('the Config Hub entry does not pass the Config Hub checks: ' . (string)($problems[0] ?? 'invalid'));
        $def = array_merge($def, $clean);
        foreach (self::placeholderKeysOf($def) as $key) {
            if (SecretService::isInternalKey($key)) return $stop('this server names a plugin-internal secret, which is never given to a server');
        }

        $vault = self::readVault($warn);
        $transport = (string)($def['transport'] ?? 'stdio');
        if ($transport === 'http' || $transport === 'sse') {
            $url = (string)($def['url'] ?? '');
            // A secret never makes up the scheme, the user name or the host name of the address: the plain http check below
            // judges the address AFTER the secrets are filled in, and a secret value must not choose the host.
            if (self::placeholderInAddressStart($url)) {
                return $stop('a secret cannot be part of the user name, the host name or the port of a plain http address; use an https address, or use the secret in the path or in the query');
            }
            $r = self::resolve(['url' => $url], $vault);
            if ($r['missing'] !== []) {
                return $stop('the URL needs secret ' . $r['missing'][0] . ', which this workspace does not have');
            }
            $filled = self::withoutHostDot((string)($r['values']['url'] ?? $url));
            $pin = null;
            $plain = self::plainHttpProblem($filled, $def, $pin);
            if ($plain !== null) return $stop($plain);
            $headers = is_array($def['headers'] ?? null) ? $def['headers'] : [];
            $h = self::resolve($headers, $vault);
            foreach ($h['missing'] as $key) $warn("secret $key is not available to this workspace");
            $plan = ['kind' => $transport, 'url' => $filled, 'headers' => $h['values'], 'dropped' => $h['missing']];
            if ($pin !== null) $plan['pin'] = $pin;
            return $plan;
        }

        $envDef = is_array($def['env'] ?? null) ? $def['env'] : [];
        $e = self::resolve($envDef, $vault);
        foreach ($e['missing'] as $key) $warn("secret $key is not available to this workspace");
        $env = $inheritedEnv;
        unset($env['AICLI_SECRET_VAULT_FILE']);
        foreach ($envDef as $k => $_) unset($env[(string)$k]); // a dropped variable must not fall back to the inherited one
        foreach ($e['values'] as $k => $v) $env[$k] = $v;
        $command = (string)($def['command'] ?? '');
        $path = self::findCommand($command, (string)($env['PATH'] ?? ''));
        if ($path === null) return $stop("the command '$command' was not found", self::EXIT_NOT_FOUND);
        $argv = array_values(array_map('strval', is_array($def['args'] ?? null) ? $def['args'] : []));
        return ['kind' => 'stdio', 'path' => $path, 'command' => $command, 'argv' => $argv, 'env' => $env];
    }

    /**
     * Parse the command line, plan, then start the server. Returns an exit code; on a stdio server it returns only when the start failed.
     * @param list<string> $argv
     * @param array<string,string> $env
     */
    public static function run(array $argv, array $env, $errStream = null): int {
        $err = $errStream ?? STDERR;
        try {
            if (self::$innerForTests !== null) return (int)(self::$innerForTests)();
            return self::runInner($argv, $env, $err);
        } catch (\Throwable $e) {
            // One fixed line: no message of the exception (it can hold a value), no stack trace.
            @fwrite($err, "mcp-launch: internal error\n");
            return self::EXIT_INTERNAL;
        }
    }

    /**
     * @param list<string> $argv
     * @param array<string,string> $env
     * @param resource $err
     */
    private static function runInner(array $argv, array $env, $err): int {
        $opts = [];
        foreach (array_slice($argv, 1) as $arg) {
            if (preg_match('/^--(server|agent|rev)=(.*)$/Ds', $arg, $m) === 1) $opts[$m[1]] = $m[2];
        }
        // The name goes into every message: keep only name characters, so a line break or a control character cannot fake a line.
        $server = (string)preg_replace('/[^A-Za-z0-9._-]/', '?', substr((string)($opts['server'] ?? '?'), 0, 64));
        $say = static function (string $text) use ($server, $err): void {
            fwrite($err, 'aicli-mcp-launch: ' . $server . ': ' . (string)preg_replace('/[\x00-\x1F\x7F]/', ' ', $text) . "\n");
        };
        $plan = self::plan($opts, $env, $say);
        if (isset($plan['exit'])) {
            $say((string)$plan['message']);
            return (int)$plan['exit'];
        }
        if ($plan['kind'] === 'stdio') return self::start($plan, $say);
        return McpHttpBridge::runProcess($plan, $say);
    }

    /** @param array<string,mixed> $plan */
    private static function start(array $plan, callable $say): int {
        $path = (string)$plan['path'];
        $argv = $plan['argv'];
        $env = $plan['env'];
        if (function_exists('pcntl_exec')) {
            @pcntl_exec($path, $argv, $env);
            $say('the server could not be replaced into this process; starting it as a child');
        }
        $p = proc_open(array_merge([$path], $argv), [0 => STDIN, 1 => STDOUT, 2 => STDERR], $pipes, null, $env);
        if (!is_resource($p)) {
            $say("the server '" . $plan['command'] . "' could not be started");
            return self::EXIT_NOT_FOUND;
        }
        if (function_exists('pcntl_async_signals') && function_exists('pcntl_signal')) {
            pcntl_async_signals(true);
            foreach ([SIGTERM, SIGINT, SIGHUP] as $sig) {
                pcntl_signal($sig, static function (int $s) use ($p): void { @proc_terminate($p, $s); });
            }
        }
        $code = -1;
        while (true) {
            $st = proc_get_status($p);
            if (!$st['running']) { $code = (int)$st['exitcode']; break; }
            usleep(50000);
        }
        proc_close($p);
        return $code;
    }
}
