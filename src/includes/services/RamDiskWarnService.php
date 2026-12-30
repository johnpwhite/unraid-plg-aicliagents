<?php
/**
 * <module_context>
 *     <name>RamDiskWarnService</name>
 *     <description>Warns a person and the workspace before the memory disk "/" of Unraid is full (docs/specs/AGENT_TEMP_FOLDER.md R16-R19, #1585).
 *     Temporary files of agents are in /tmp, which is memory. The supervisor calls check() every 5 minutes: it reads the fill level, and only
 *     above MEASURE_FROM percent it measures /tmp.</description>
 *     <dependencies>ConfigService, ActivityService, AgentRelayService, AgentTempService, AtomicWriteService, SecretPaths.</dependencies>
 *     <constraints>It never removes a file and never throws. A level that cannot be read shows nothing. It runs in the supervisor job, never in
 *     a web request.</constraints>
 * </module_context>
 */

declare(strict_types=1);

namespace AICliAgents\Services;

final class RamDiskWarnService
{
    public const OP_ID = 'ram_disk_full';
    /** The temporary folders are measured only from this level on: du over /tmp is not free. */
    public const MEASURE_FROM = 70;
    /** The row ends this many points below the limit, so a level at the limit does not make it come and go. */
    public const END_BELOW = 5;
    /** The workspace is told again, and a dismissed row comes back, after this time while the disk stays full. */
    public const AGAIN_SECONDS = 21600;
    /** A dismissed row comes back at once when the level rose this many points. */
    public const AGAIN_POINTS = 5;
    private const DU_SECONDS = 20;

    /** @var ?callable():?array{total:int,free:int} test seam: bytes of "/" */
    public static $levelForTests = null;
    /** @var ?callable(string):array<string,int> test seam: folder => bytes */
    public static $foldersForTests = null;
    /** @var ?callable(string,string):bool test seam: the message to a workspace */
    public static $sendForTests = null;
    /** @var ?callable(string):?array{id:string,name:string} test seam: the owner of a folder */
    public static $ownerForTests = null;
    public static ?string $stateFileForTests = null;

    /** The limit in percent: 0 = never, else 50 to 98. Default 85. */
    public static function normalisePct($value): string
    {
        if (!is_scalar($value) || preg_match('/^\d{1,3}$/D', trim((string)$value)) !== 1) return '85';
        $n = (int)trim((string)$value);
        return $n === 0 ? '0' : (string)max(50, min(98, $n));
    }

    public static function check(?int $now = null): void
    {
        try {
            $now = $now ?? time();
            $config = ConfigService::getConfig();
            $limit = (int)self::normalisePct($config['ram_disk_warn_pct'] ?? '85');
            $level = self::level();
            if ($level === null) return;
            // Up, so 84.2 % is 85: the warning never says less than the real level.
            $pct = (int)ceil(($level['total'] - $level['free']) * 100 / $level['total']);
            $state = self::state();
            if ($limit === 0 || $pct < $limit) {
                if ($state !== [] && ($limit === 0 || $pct <= $limit - self::END_BELOW)) self::end();
                return;
            }
            $top = $pct >= self::MEASURE_FROM ? self::largest(self::folders()) : null;
            $owner = $top === null ? null : (self::$ownerForTests !== null ? (self::$ownerForTests)($top['path']) : self::owner($top['path']));
            self::show($pct, $level, $top, $owner, $state, $now);
            $told = (int)($state['told'] ?? 0);
            if ($owner !== null && $top !== null && (string)($config['ram_disk_tell_agent'] ?? '1') !== '0'
                && ($now - $told >= self::AGAIN_SECONDS || ($state['told_id'] ?? '') !== $owner['id'])
                && self::tell($owner['id'], self::message($pct, $top))) {
                $state = ['told' => $now, 'told_id' => $owner['id']] + self::state();
                self::save($state);
            }
        } catch (\Throwable $e) {
            // A broken check never stops the supervisor.
        }
    }

    /**
     * Pure: the words of the row.
     * @param array{total:int,free:int} $level
     * @param ?array{path:string,bytes:int} $top
     * @param ?array{id:string,name:string} $owner
     * @return array{label:string,step:string}
     */
    public static function words(int $pct, array $level, ?array $top, ?array $owner): array
    {
        $step = self::size($level['free']) . ' of ' . self::size($level['total']) . ' is free. When it is full, the whole server can stop working. ';
        if ($top !== null) {
            $step .= 'The largest temporary folder has ' . self::size($top['bytes']) . ': ' . $top['path'] . '. ';
            $step .= $owner !== null ? 'It belongs to ' . $owner['name'] . '. Ask that workspace to move or remove the files.' : 'The plugin does not know which workspace wrote it.';
        } else {
            $step .= 'The plugin found no large temporary folder of an agent.';
        }
        return ['label' => 'The memory disk of the server is ' . $pct . ' % full', 'step' => $step];
    }

    /** @param array{path:string,bytes:int} $top */
    public static function message(int $pct, array $top): string
    {
        return 'The memory disk of this server is ' . $pct . ' % full. When it is full, the whole server can stop working. Your temporary files use '
            . self::size($top['bytes']) . ' of it: ' . $top['path'] . '. Please move what you want to keep to a folder on a pool or in your project, '
            . 'and remove the files that you do not need. Write large files there in the future, not under /tmp.';
    }

    /**
     * Pure: the deepest folder that still holds most of the bytes, so the row names "…/opencode/wave-13" and not "/tmp".
     * @param array<string,int> $folders path => bytes, with the parents in it
     * @return ?array{path:string,bytes:int} null when nothing is larger than 100 MB
     */
    public static function largest(array $folders): ?array
    {
        if ($folders === []) return null;
        uksort($folders, static fn(string $a, string $b): int => strlen($a) <=> strlen($b));
        $path = (string)array_key_first($folders);
        $bytes = $folders[$path];
        // The first step always goes down one level: "/tmp" itself says nothing.
        for ($first = true; ; $first = false) {
            $next = null; $most = 0;
            foreach ($folders as $p => $b) {
                if (dirname((string)$p) === $path && $b > $most) { $next = (string)$p; $most = $b; }
            }
            if ($next === null || (!$first && $most * 10 < $bytes * 6)) break;
            $path = $next; $bytes = $most;
        }
        return $bytes >= 100 * 1048576 ? ['path' => $path, 'bytes' => $bytes] : null;
    }

    /**
     * The one workspace whose processes have a file or their working folder in $dir. Two workspaces, or none: null, so nobody gets a wrong message.
     * @param ?array<string,string> $names workspace id => name; null: read them
     * @return ?array{id:string,name:string}
     */
    public static function owner(string $dir, string $proc = '/proc', ?array $names = null): ?array
    {
        $names = $names ?? self::names();
        $found = [];
        foreach (glob($proc . '/[0-9]*', GLOB_ONLYDIR) ?: [] as $p) {
            $env = @file_get_contents($p . '/environ');
            if (!is_string($env) || preg_match('/(?:^|\0)AICLI_SESSION_ID=([A-Za-z0-9_-]{1,64})(?:\0|$)/D', $env, $m) !== 1 || !isset($names[$m[1]]) || isset($found[$m[1]])) continue;
            foreach (array_merge([$p . '/cwd'], glob($p . '/fd/*') ?: []) as $link) {
                $t = @readlink($link);
                if (is_string($t) && ($t === $dir || str_starts_with($t, $dir . '/'))) { $found[$m[1]] = true; break; }
            }
        }
        if (count($found) !== 1) return null;
        $id = (string)array_key_first($found);
        return ['id' => $id, 'name' => $names[$id]];
    }

    /** @return array<string,string> */
    private static function names(): array
    {
        $names = [];
        foreach (ConfigService::getWorkspaces()['sessions'] ?? [] as $w) {
            if (is_array($w) && ($w['id'] ?? '') !== '') $names[(string)$w['id']] = trim((string)($w['name'] ?? '')) ?: 'a workspace with no name';
        }
        return $names;
    }

    /** @param array<string,mixed> $state */
    private static function show(int $pct, array $level, ?array $top, ?array $owner, array $state, int $now): void
    {
        $row = ActivityService::get(self::OP_ID);
        $shown = (int)($state['shown'] ?? 0);
        // The person dismissed the row: it stays away until time passed or the level rose clearly.
        if ($row === null && $shown > 0 && $now - $shown < self::AGAIN_SECONDS && $pct < (int)($state['pct'] ?? 0) + self::AGAIN_POINTS) return;
        $words = self::words($pct, $level, $top, $owner);
        if ($row !== null && ($row['status'] ?? '') === ActivityService::STATUS_WAITING && ($row['label'] ?? '') === $words['label'] && ($row['step'] ?? '') === $words['step']) return;
        ActivityService::register(self::OP_ID, 'storage', $words['label'], ['meta' => ['problem' => true, 'action' => 'clean_agent_tmp']]);
        ActivityService::wait(self::OP_ID, $words['step']);
        self::save(['shown' => $row === null ? $now : ($shown ?: $now), 'pct' => $pct] + $state);
    }

    private static function end(): void
    {
        if (ActivityService::get(self::OP_ID) !== null) {
            ActivityService::register(self::OP_ID, 'storage', 'The memory disk of the server has room again', ['meta' => ['kind' => 'record']]);
            ActivityService::finish(self::OP_ID);
        }
        @unlink(self::stateFile());
    }

    private static function tell(string $id, string $text): bool
    {
        if (self::$sendForTests !== null) return (bool)(self::$sendForTests)($id, $text);
        AgentRelayService::$pluginSend = true;
        try {
            return AgentRelayService::isAccepted(AgentRelayService::directMessage(AgentRelayService::PLUGIN_SENDER, $id, $text));
        } finally {
            AgentRelayService::$pluginSend = false;
        }
    }

    /** @return ?array{total:int,free:int} */
    private static function level(): ?array
    {
        $l = self::$levelForTests !== null ? (self::$levelForTests)() : ['total' => (int)@disk_total_space('/'), 'free' => (int)@disk_free_space('/')];
        return is_array($l) && $l['total'] > 0 && $l['free'] >= 0 && $l['free'] <= $l['total'] ? $l : null;
    }

    /** @return array<string,int> */
    private static function folders(): array
    {
        $root = AgentTempService::tmpRoot();
        if (self::$foldersForTests !== null) return (self::$foldersForTests)($root);
        // -x: a pool or a home that is mounted below /tmp is not in memory.
        $out = (string)@shell_exec('timeout ' . self::DU_SECONDS . ' nice -n 19 du -x -B1 -d 6 -- ' . escapeshellarg($root) . ' 2>/dev/null');
        $rows = [];
        foreach (explode("\n", $out) as $line) {
            if (preg_match('/^(\d+)\t(\/.+)$/D', $line, $m) === 1 && (int)$m[1] >= 50 * 1048576) $rows[$m[2]] = (int)$m[1];
        }
        return $rows;
    }

    /** @return array<string,mixed> */
    private static function state(): array
    {
        $s = json_decode((string)@file_get_contents(self::stateFile()), true);
        return is_array($s) ? $s : [];
    }

    /** @param array<string,mixed> $state */
    private static function save(array $state): void
    {
        AtomicWriteService::write(self::stateFile(), (string)json_encode($state), 0600);
    }

    private static function stateFile(): string
    {
        return self::$stateFileForTests ?? SecretPaths::stateRoot() . '/ram-disk-warn.json';
    }

    private static function size(int $bytes): string
    {
        return $bytes >= 1073741824 ? rtrim(rtrim(number_format($bytes / 1073741824, 1, '.', ''), '0'), '.') . ' GB' : (int)round($bytes / 1048576) . ' MB';
    }
}
