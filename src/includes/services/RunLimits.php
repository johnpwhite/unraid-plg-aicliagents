<?php
/**
 * <module_context>
 *     <name>RunLimits</name>
 *     <description>The one resolver of the resource and network limits of a restricted script run (docs/specs/SETTINGS_2026_11.md,
 *     S1 and S2, issue #1005). The server defaults are config keys (run_cpu_cores, run_memory_gb, run_max_pids, run_network,
 *     run_network_allow). Each authorised script entry may hold an override of its own (cpuCores, memoryGb, maxPids, network),
 *     and an empty override means "use the server default". resolve() turns both into the exact values that
 *     aicli-run-cgroup.sh and aicli-run-network.sh receive.</description>
 *     <dependencies>None (pure). The host size comes from /proc and has a test seam.</dependencies>
 *     <constraints>Only a person writes a limit: the entry fields are written by the Settings page, and an agent request for
 *     access (aicli-run --request-access) never carries them. A value outside its range becomes the default. The cores and the
 *     memory are capped at the size of the host. The allow-list refuses loopback, the unspecified address, multicast, the
 *     private link range of the run (198.18.0.0/15) and any entry that is not address:port.</constraints>
 * </module_context>
 */

namespace AICliAgents\Services;

final class RunLimits {

    public const DEFAULT_CORES = 2;
    public const DEFAULT_MEMORY_GB = 8;
    public const DEFAULT_PIDS = 256;
    public const PIDS_MIN = 64;
    public const PIDS_MAX = 4096;
    public const MAX_ALLOW_ENTRIES = 16;

    public const NET_INTERNET = 'internet';
    public const NET_LIST = 'list';
    public const NET_NONE = 'none';
    public const NETWORK_MODES = [self::NET_INTERNET, self::NET_LIST, self::NET_NONE];

    /** Test seam: host size [cpus, memory in GB]. Null reads /proc. @var array{0:int,1:int}|null */
    public static ?array $hostForTests = null;

    /** The server keys and their defaults. */
    public const DEFAULTS = [
        'run_cpu_cores'     => '2',
        'run_memory_gb'     => '8',
        'run_max_pids'      => '256',
        'run_network'       => 'internet',
        'run_network_allow' => '',
    ];

    /** @return array{0:int,1:int} CPU cores and memory in whole GB of this host (at least 1 and 1). */
    public static function hostSize(): array {
        if (self::$hostForTests !== null) return self::$hostForTests;
        $cpus = 0;
        $info = @file_get_contents('/proc/cpuinfo');
        if (is_string($info)) $cpus = preg_match_all('/^processor\s*:/m', $info);
        $memGb = 0;
        $mem = @file_get_contents('/proc/meminfo');
        if (is_string($mem) && preg_match('/^MemTotal:\s+(\d+)\s+kB/m', $mem, $m) === 1) $memGb = (int)floor((int)$m[1] / 1048576);
        return [max(1, (int)$cpus), max(1, $memGb)];
    }

    /** A whole number inside [min, max] as an int, or null when the value is not one. @param mixed $raw */
    public static function intInRange($raw, int $min, int $max): ?int {
        if (!is_scalar($raw) || preg_match('/^\d{1,5}$/D', trim((string)$raw)) !== 1) return null;
        $n = (int)trim((string)$raw);
        return ($n >= $min && $n <= $max) ? $n : null;
    }

    /** The server cores key as stored: 1 to 64, else the default. @param mixed $raw */
    public static function cleanCores($raw): string { return (string)(self::intInRange($raw, 1, 64) ?? self::DEFAULT_CORES); }

    /** The server memory key as stored: 1 to 4096 GB, else the default. @param mixed $raw */
    public static function cleanMemoryGb($raw): string { return (string)(self::intInRange($raw, 1, 4096) ?? self::DEFAULT_MEMORY_GB); }

    /** The server process key as stored: 64 to 4096, else the default. @param mixed $raw */
    public static function cleanPids($raw): string { return (string)(self::intInRange($raw, self::PIDS_MIN, self::PIDS_MAX) ?? self::DEFAULT_PIDS); }

    /** A network mode as stored: internet, list or none; anything else is the default (internet). @param mixed $raw */
    public static function cleanNetwork($raw): string {
        $v = is_string($raw) ? strtolower(trim($raw)) : '';
        return in_array($v, self::NETWORK_MODES, true) ? $v : self::NET_INTERNET;
    }

    /**
     * One allow-list line: IPv4 address and port. Returns the clean "a.b.c.d:port", or a sentence that says why not.
     * @return array{0:?string,1:?string} [clean, error]
     */
    public static function checkAllowEntry(string $line): array {
        $line = trim($line);
        if (preg_match('/^(\d{1,3})\.(\d{1,3})\.(\d{1,3})\.(\d{1,3}):(\d{1,5})$/D', $line, $m) !== 1) {
            return [null, "'" . substr($line, 0, 40) . "' is not an address with a port. Write it like 192.168.1.2:4000."];
        }
        $o = [(int)$m[1], (int)$m[2], (int)$m[3], (int)$m[4]];
        foreach ($o as $part) if ($part > 255) return [null, "'" . substr($line, 0, 40) . "' is not a valid address."];
        $port = (int)$m[5];
        if ($port < 1 || $port > 65535) return [null, "The port of '" . substr($line, 0, 40) . "' must be 1 to 65535."];
        if ($o[0] === 0 || $o[0] === 127 || $o[0] >= 224) return [null, "'" . substr($line, 0, 40) . "' is the host itself, a broadcast or a multicast address. A restricted run cannot be given it."];
        if ($o[0] === 198 && ($o[1] === 18 || $o[1] === 19)) return [null, "'" . substr($line, 0, 40) . "' is in the private link range of the run (198.18.0.0/15)."];
        return [sprintf('%d.%d.%d.%d:%d', $o[0], $o[1], $o[2], $o[3], $port), null];
    }

    /**
     * The clean allow-list of a text (one entry on each line or separated by commas or spaces).
     * Returns [clean list, error sentence or null]. One bad entry refuses the whole text, so a typo never silently drops one.
     * @param mixed $raw
     * @return array{0:list<string>,1:?string}
     */
    public static function parseAllowList($raw): array {
        if (!is_scalar($raw) && $raw !== null) return [[], 'The list of local addresses is not text.'];
        $out = [];
        foreach (preg_split('/[\s,]+/', trim((string)$raw), -1, PREG_SPLIT_NO_EMPTY) ?: [] as $part) {
            [$clean, $err] = self::checkAllowEntry($part);
            if ($clean === null) return [[], $err];
            $out[$clean] = $clean;
        }
        if (count($out) > self::MAX_ALLOW_ENTRIES) return [[], 'A restricted run can be given at most ' . self::MAX_ALLOW_ENTRIES . ' local addresses.'];
        return [array_values($out), null];
    }

    /** The allow-list in its stored form: one entry on each line. @param mixed $raw */
    public static function cleanAllowText($raw, string $fallback = ''): string {
        [$list, $err] = self::parseAllowList($raw);
        return $err === null ? implode("\n", $list) : $fallback;
    }

    /**
     * What one restricted run gets: the server defaults, replaced by the override of the entry where it holds one.
     * The cores and the memory are capped at the size of the host.
     *
     * @param array<string,mixed> $entry An authorised script entry (may be empty for a workspace with no entry).
     * @param array<string,mixed> $config The plugin config.
     * @return array{cores:int,memoryGb:int,pids:int,cpuQuotaUs:int,memoryBytes:int,network:string,allow:list<string>}
     */
    public static function resolve(array $entry, array $config): array {
        [$hostCpus, $hostGb] = self::hostSize();
        $cores = self::intInRange($entry['cpuCores'] ?? null, 1, 64) ?? (int)self::cleanCores($config['run_cpu_cores'] ?? null);
        $memGb = self::intInRange($entry['memoryGb'] ?? null, 1, 4096) ?? (int)self::cleanMemoryGb($config['run_memory_gb'] ?? null);
        $pids = self::intInRange($entry['maxPids'] ?? null, self::PIDS_MIN, self::PIDS_MAX) ?? (int)self::cleanPids($config['run_max_pids'] ?? null);
        $cores = max(1, min($cores, $hostCpus));
        $memGb = max(1, min($memGb, $hostGb));
        $override = isset($entry['network']) && is_string($entry['network']) && in_array($entry['network'], self::NETWORK_MODES, true) ? $entry['network'] : '';
        $network = $override !== '' ? $override : self::cleanNetwork($config['run_network'] ?? null);
        [$allow, $err] = self::parseAllowList($config['run_network_allow'] ?? '');
        if ($err !== null) $allow = [];
        // "list" with an empty list is the same as the internet only.
        if ($network === self::NET_LIST && $allow === []) $network = self::NET_INTERNET;
        if ($network !== self::NET_LIST) $allow = [];
        return [
            'cores' => $cores, 'memoryGb' => $memGb, 'pids' => $pids,
            'cpuQuotaUs' => $cores * 100000, 'memoryBytes' => $memGb * 1073741824,
            'network' => $network, 'allow' => $allow,
        ];
    }

    /**
     * Check the override fields of an entry that a person sent. Absent or empty means "use the server default" (null).
     * @param array<string,mixed> $in
     * @return array{0:array<string,mixed>,1:?string} [fields cpuCores, memoryGb, maxPids, network (null when default), error]
     */
    public static function cleanEntryOverrides(array $in): array {
        $out = ['cpuCores' => null, 'memoryGb' => null, 'maxPids' => null, 'network' => null];
        $spec = ['cpuCores' => [1, 64, 'CPU cores'], 'memoryGb' => [1, 4096, 'Memory'], 'maxPids' => [self::PIDS_MIN, self::PIDS_MAX, 'Processes']];
        foreach ($spec as $key => [$min, $max, $label]) {
            $raw = $in[$key] ?? null;
            if ($raw === null || $raw === '' || $raw === 'default') continue;
            $n = self::intInRange($raw, $min, $max);
            if ($n === null) return [$out, "$label for a restricted run is a number from $min to $max, or empty to use the server default."];
            $out[$key] = $n;
        }
        $net = $in['network'] ?? null;
        if ($net !== null && $net !== '' && $net !== 'default') {
            if (!is_string($net) || !in_array($net, self::NETWORK_MODES, true)) return [$out, 'The network of a restricted run is internet, list, none, or empty to use the server default.'];
            $out['network'] = $net;
        }
        return [$out, null];
    }
}
