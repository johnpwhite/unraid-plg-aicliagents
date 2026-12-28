<?php
/**
 * <module_context>
 *     <name>MemoryGuardService</name>
 *     <description>Is there enough free memory to start or to wake one more agent (docs/specs/LOW_MEMORY_PROTECTION.md, #1465 #1554)?
 *     It reads /proc/meminfo and the ZFS cache, counts the starts of the last two minutes, and compares with the limit of the person.</description>
 *     <dependencies>ConfigService, SecretPaths, AtomicWriteService.</dependencies>
 *     <constraints>It starts no program and never stops a workspace. When the memory cannot be read, the answer is "enough": a broken
 *     check never stops the work.</constraints>
 * </module_context>
 */

namespace AICliAgents\Services;

final class MemoryGuardService
{
    public const MIN_KEEP_MB = 1024;
    /** A new agent needs some time before its memory shows, so each start of the last two minutes counts with this much. */
    public const RESERVE_MB = 400;
    public const RESERVE_SECONDS = 120;

    /** @var ?callable(string):string test seam: reads one file of /proc */
    public static $reader = null;
    public static ?string $startsFileForTests = null;
    public static ?string $waitingFileForTests = null;
    /** @var ?callable():int */
    public static $clock = null;

    /**
     * @param ?array<string,mixed> $config
     * @return array{known:bool,low:bool,free:int,total:int,keep:int,swapUsed:int} sizes in MB
     */
    public static function state(?array $config = null): array
    {
        $none = ['known' => false, 'low' => false, 'free' => 0, 'total' => 0, 'keep' => 0, 'swapUsed' => 0];
        try {
            $config = $config ?? ConfigService::getConfig();
            $mem = self::meminfo(self::read('/proc/meminfo'));
            if (($mem['MemTotal'] ?? 0) <= 0 || !isset($mem['MemAvailable'])) return $none;
            $total = intdiv($mem['MemTotal'], 1024);
            $free = intdiv($mem['MemAvailable'], 1024) + self::freeableZfsMb(self::read('/proc/spl/kstat/zfs/arcstats')) - self::reservedMb();
            $swapUsed = intdiv(max(0, ($mem['SwapTotal'] ?? 0) - ($mem['SwapFree'] ?? 0)), 1024);
            $pct = (string)($config['low_memory_keep_pct'] ?? '10');
            $keep = max(self::MIN_KEEP_MB, intdiv($total * (ctype_digit($pct) ? min(50, max(1, (int)$pct)) : 10), 100));
            // Swap in use of more than a quarter of the memory: the server is already past its size, so the limit doubles.
            if ($swapUsed * 4 > $total) $keep *= 2;
            $on = (string)($config['low_memory_protect'] ?? '1') !== '0';
            return ['known' => true, 'low' => $on && $free < $keep, 'free' => max(0, $free), 'total' => $total, 'keep' => $keep, 'swapUsed' => $swapUsed];
        } catch (\Throwable $e) {
            return $none;
        }
    }

    /** Remember a start or a wake-up, so the next one in the same two minutes counts its memory already. Best effort. */
    public static function noteStart(): void
    {
        try {
            $now = self::now();
            $starts = array_values(array_filter(self::starts(), static fn(int $t): bool => $t <= $now && $now - $t < self::RESERVE_SECONDS));
            $starts[] = $now;
            AtomicWriteService::write(self::startsFile(), (string)json_encode(array_slice($starts, -50)), 0600);
        } catch (\Throwable $e) {
            // The limit still counts the memory that shows.
        }
    }

    /** "900 MB of 12 GB is free". @param array{free:int,total:int} $state */
    public static function words(array $state): string
    {
        return self::size($state['free']) . ' of ' . self::size($state['total']) . ' is free';
    }

    private static function size(int $mb): string
    {
        return $mb >= 1024 ? rtrim(rtrim(number_format($mb / 1024, 1, '.', ''), '0'), '.') . ' GB' : $mb . ' MB';
    }

    /**
     * One Activity card while wake-ups or starts wait for memory. Two workers report here, each its own kind, and the card names what both
     * hold. It ends by itself when nothing waits and memory is free.
     * @param 'wake'|'start' $kind
     * @param array<string,string> $waiting workspace id => name
     * @param ?array{low:bool,free:int,total:int} $state null: read now, only when something waits or waited
     */
    public static function showWaiting(string $kind, array $waiting, ?array $state = null): void
    {
        try {
            $file = self::waitingFile();
            if ($waiting === [] && !is_file($file)) return;
            $state = $state ?? self::state();
            $all = [$kind => $waiting] + self::waiting();
            $names = array_values(($all['start'] ?? []) + ($all['wake'] ?? []));
            if ($names === [] && !$state['low']) {
                if (ActivityService::get('memory_low') !== null) ActivityService::finish('memory_low', 'Memory is free again');
                @unlink($file);
                return;
            }
            AtomicWriteService::write($file, (string)json_encode($all), 0600);
            if ($names === []) return;
            $list = implode(', ', array_slice($names, 0, 3)) . (count($names) > 3 ? ' and ' . (count($names) - 3) . ' more' : '');
            ActivityService::register('memory_low', 'system', 'Memory is low: ' . self::words($state) . '. Waiting to go on: ' . $list . '.', ['meta' => ['kind' => 'record', 'problem' => true]]);
            $top = self::topWords(self::topWorkspaces(self::workspaceNames()));
            ActivityService::wait('memory_low', ($top !== '' ? 'The most is used by: ' . $top . '. ' : '') . 'They go on one by one when memory is free. Close a workspace that you do not need.');
        } catch (\Throwable $e) {
            // The card is extra: what waits, waits without it too.
        }
    }

    /**
     * The workspaces that use the most memory (R5). Each process of a workspace carries its id in its environment, so no program is started.
     * Memory that processes share counts more than once: the numbers are for a comparison.
     * @param array<string,string> $names workspace id => name
     * @return list<array{name:string,mb:int}>
     */
    public static function topWorkspaces(array $names, int $count = 3, string $proc = '/proc'): array
    {
        $pages = [];
        foreach (glob($proc . '/[0-9]*', GLOB_ONLYDIR) ?: [] as $dir) {
            $env = @file_get_contents($dir . '/environ');
            if (!is_string($env) || preg_match('/(?:^|\0)AICLI_SESSION_ID=([A-Za-z0-9_-]{1,64})(?:\0|$)/D', $env, $m) !== 1 || !isset($names[$m[1]])) continue;
            $pages[$m[1]] = ($pages[$m[1]] ?? 0) + (int)(explode(' ', (string)@file_get_contents($dir . '/statm'))[1] ?? 0);
        }
        arsort($pages);
        $out = [];
        foreach (array_slice($pages, 0, $count, true) as $id => $n) $out[] = ['name' => $names[$id], 'mb' => intdiv($n, 256)];
        return $out;
    }

    /** "website (1.1 GB), research (500 MB)" @param list<array{name:string,mb:int}> $top */
    public static function topWords(array $top): string
    {
        return implode(', ', array_map(static fn(array $t): string => $t['name'] . ' (' . self::size($t['mb']) . ')', $top));
    }

    /** @return array<string,string> */
    private static function workspaceNames(): array
    {
        $names = [];
        foreach (ConfigService::getWorkspaces()['sessions'] ?? [] as $w) {
            if (is_array($w) && ($w['id'] ?? '') !== '') $names[(string)$w['id']] = trim((string)($w['name'] ?? '')) ?: 'A workspace with no name';
        }
        return $names;
    }

    /** What one worker holds back now. @return array<string,string> workspace id => name */
    public static function waitingOf(string $kind): array
    {
        return self::waiting()[$kind] ?? [];
    }

    /** @return array<string,array<string,string>> */
    private static function waiting(): array
    {
        $out = [];
        $data = json_decode((string)@file_get_contents(self::waitingFile()), true);
        foreach (is_array($data) ? $data : [] as $kind => $rows) {
            foreach (is_array($rows) ? $rows : [] as $id => $name) if (is_string($name)) $out[(string)$kind][(string)$id] = $name;
        }
        return $out;
    }

    private static function waitingFile(): string
    {
        return self::$waitingFileForTests ?? SecretPaths::stateRoot() . '/memory-waiting.json';
    }

    /** The answer to an agent that wants to start a helper while memory is low, or null when it may start. */
    public static function refusal(?array $config = null): ?string
    {
        $s = self::state($config);
        if (!$s['low']) return null;
        return 'The sub-agent was not started: memory is low on this server. ' . self::words($s) . '; the plugin keeps ' . self::size($s['keep'])
            . ' free for the rest. Do the work in this session, or close a finished sub-agent and try again later.';
    }

    /** The question to a person who starts a workspace while memory is low (R3), or null when it may start. */
    public static function question(?array $config = null): ?string
    {
        $s = self::state($config);
        if (!$s['low']) return null;
        $top = self::topWords(self::topWorkspaces(self::workspaceNames()));
        return 'Memory is low on this server. ' . self::words($s) . '. ' . ($top !== '' ? 'The most is used by: ' . $top . '. ' : '')
            . 'If you start one more workspace, the server can become very slow or stop answering.';
    }

    /**
     * The order in which due workspaces wake: those of a person first, sub-agents after them, each group as it was. Pure.
     * @param array<string,mixed> $map workspace id => entries
     * @param array<string,array<string,mixed>> $records
     * @return array<string,mixed>
     */
    public static function personFirst(array $map, array $records): array
    {
        $own = []; $helpers = [];
        foreach ($map as $id => $entries) {
            $spawn = $records[$id]['spawn'] ?? null;
            if (is_array($spawn) && (string)($spawn['parent'] ?? '') !== '') $helpers[$id] = $entries; else $own[$id] = $entries;
        }
        return $own + $helpers;
    }

    /** @return array<string,int> kB */
    private static function meminfo(string $text): array
    {
        $out = [];
        foreach (explode("\n", $text) as $line) {
            if (preg_match('/^(\w+):\s+(\d+)/', $line, $m) === 1) $out[$m[1]] = (int)$m[2];
        }
        return $out;
    }

    /** The part of the ZFS cache above its smallest size: Linux does not count it as available, but ZFS gives it back. */
    private static function freeableZfsMb(string $text): int
    {
        if (preg_match('/^size\s+\d+\s+(\d+)/m', $text, $size) !== 1 || preg_match('/^c_min\s+\d+\s+(\d+)/m', $text, $min) !== 1) return 0;
        return (int)max(0, intdiv((int)$size[1] - (int)$min[1], 1048576));
    }

    private static function reservedMb(): int
    {
        $now = self::now();
        return self::RESERVE_MB * count(array_filter(self::starts(), static fn(int $t): bool => $t <= $now && $now - $t < self::RESERVE_SECONDS));
    }

    /** @return list<int> */
    private static function starts(): array
    {
        $data = json_decode((string)@file_get_contents(self::startsFile()), true);
        return is_array($data) ? array_values(array_filter($data, 'is_int')) : [];
    }

    private static function startsFile(): string
    {
        return self::$startsFileForTests ?? SecretPaths::stateRoot() . '/memory-starts.json';
    }

    private static function read(string $path): string
    {
        if (self::$reader !== null) return (string)(self::$reader)($path);
        // The memory of the build server never decides a test. A constant, not a variable of the shell: an agent cannot switch the check off with it.
        return defined('AICLI_TEST_NO_MEMINFO') ? '' : (string)@file_get_contents($path);
    }

    private static function now(): int
    {
        return self::$clock !== null ? (int)(self::$clock)() : time();
    }
}
