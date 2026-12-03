<?php
namespace AICliAgents\Services;

/**
 * <module_context>
 * Description: Cache folders of a plain-folder home (docs/specs/BOOT_DISK_SPACE.md R5,
 *   #537, fixes #533). A plain home keeps its caches (npm, pip, tool downloads) in RAM
 *   or in a pool folder, not on the boot disk. The shell side does the mounts
 *   (src/scripts/storage/home_cache.sh). This class gives the Storage tab the cache
 *   list, the status of one home, the "Clear caches" action, and the checks for the
 *   three settings.
 * Dependencies: src/scripts/storage/home-cache.sh, TerminalService.
 * Constraints: Pure functions take their input as arguments, so tests need no host.
 * </module_context>
 */
class HomeCacheService
{
    private const SCRIPT = '/usr/local/emhttp/plugins/unraid-aicliagents/src/scripts/storage/home-cache.sh';

    /**
     * A pinned copy of home_cache_dirs (src/scripts/storage/common.sh), the one shell
     * list. HomeCacheTest compares the two, so they cannot drift.
     * Not in the list: .claude/plugins (installed plugins) and .gemini/tmp (chat logs).
     */
    private const CACHE_DIRS = [
        '.npm', '.cache', '.bun/install/cache', '.claude/cache',
        '.claude/shell-snapshots', '.claude/telemetry', 'tmp',
    ];

    public const RAM_MB_MIN = 256;
    public const RAM_MB_MAX = 8192;
    public const RAM_MB_DEFAULT = 1024;

    /** The cache folders of a home, relative to the home. @return string[] */
    public static function cacheDirs(): array
    {
        return self::CACHE_DIRS;
    }

    // ---- settings checks (pure) -------------------------------------------------

    /** "ram" or "pool". Anything else is "ram". */
    public static function normaliseLocation($value): string
    {
        return is_string($value) && trim($value) === 'pool' ? 'pool' : 'ram';
    }

    /** An integer from 256 to 8192. A value that is not a number gives 1024. */
    public static function normaliseRamMb($value): string
    {
        $v = is_scalar($value) ? trim((string)$value) : '';
        if ($v === '' || preg_match('/^\d+$/D', $v) !== 1) return (string)self::RAM_MB_DEFAULT;
        return (string)max(self::RAM_MB_MIN, min(self::RAM_MB_MAX, (int)$v));
    }

    /**
     * "Cache folder on a pool": '' (none) or an absolute folder under a pool, /mnt/<pool>/...
     * Not accepted: the user shares (/mnt/user, /mnt/user0: they go through FUSE and can
     * freeze the host), array disks, unassigned and remote disks, a `..` part, odd
     * characters. A bad value returns $stored. The shell side checks again that the
     * pool is mounted.
     */
    public static function normalisePath($value, string $stored): string
    {
        $v = is_string($value) ? trim($value) : '';
        if ($v === '') return '';
        $v = rtrim($v, '/');
        if ($v === ''
            || preg_match('#^/mnt/[A-Za-z0-9._-]+(/[A-Za-z0-9._ +-]+)*$#D', $v) !== 1
            || strpos($v, '..') !== false
            || preg_match('#(^|/)\.(/|$)#', $v) === 1   // R-123 (#662): a "." segment hides "user" from the next check
            || preg_match('#^/mnt/(user|user0|disks|remotes|rootshare|addons|disk[0-9]+)(/|$)#', $v) === 1) {
            return $stored;
        }
        return $v;
    }

    /**
     * Health: the RAM caps of the mounted plain homes together. Over 25% of the RAM is a
     * warning. Pure. $capsBytes is home id => cap in bytes.
     * @param array<string,int> $capsBytes
     * @return array{status:string,message:string}
     */
    public static function evalRamCaps(array $capsBytes, int $ramBytes): array
    {
        $sum = (int)array_sum($capsBytes);
        $mb = static function (int $b): string { return (string)(int)round($b / 1048576); };
        if ($ramBytes <= 0 || $sum <= 0) {
            return ['status' => 'ok', 'message' => 'No RAM cache is set.'];
        }
        $pct = $sum * 100.0 / $ramBytes;
        if ($pct > 25.0) {
            return ['status' => 'warn', 'message' => sprintf(
                'The RAM caches of %d plain-folder home(s) can use up to %s MB together: %.0f%% of the RAM (over 25%%). Lower "Memory for caches, per home" in the Configuration tab, or move the caches to a pool.',
                count($capsBytes), $mb($sum), $pct)];
        }
        return ['status' => 'ok', 'message' => sprintf('RAM caches may use up to %s MB together (%.0f%% of the RAM).', $mb($sum), $pct)];
    }


    // ---- stale per-version cache folders of an agent (#1188) -----------------------

    public const FULL_PERCENT = 90;
    private const NOTICE_THROTTLE_SECONDS = 3600;
    private const NOTICE_MAX = 3;
    private const RESET_PERCENT = 85;

    /** The base folder of the RAM caches and of the state records of the homes. */
    public static function cacheBase(): string
    {
        return getenv('AICLI_HOME_CACHE_BASE') ?: SecretPaths::stateRoot() . '/cache';
    }

    /**
     * The folders (relative to a home) in which an agent unpacks one folder per version, from the
     * registry field `version_cache_dirs`. A value that is absolute, has a `..` part, an empty part
     * or odd characters is dropped. Pure. @return string[]
     */
    public static function versionCacheDirs(array $agent): array
    {
        $out = [];
        foreach ((array)($agent['version_cache_dirs'] ?? []) as $rel) {
            if (!is_string($rel) || $rel === '' || $rel[0] === '/' || str_contains($rel, '//')) continue;
            if (preg_match('#^[A-Za-z0-9._-]+(/[A-Za-z0-9._-]+)*$#D', $rel) !== 1) continue;
            if (in_array('..', explode('/', $rel), true) || in_array('.', explode('/', $rel), true)) continue;
            $out[] = $rel;
        }
        return $out;
    }

    /** True when $base/$rel, or a part of the chain, is a symlink. */
    private static function chainHasSymlink(string $base, string $rel): bool
    {
        $cur = rtrim($base, '/');
        if (is_link($cur)) return true;
        foreach (explode('/', $rel) as $part) {
            if ($part === '') continue;
            $cur .= '/' . $part;
            if (is_link($cur)) return true;
        }
        return false;
    }

    /** The allocated bytes of a folder (0 when unknown). */
    private static function folderBytes(string $path): int
    {
        $out = trim((string)@shell_exec('timeout 30 du -s -B1 -- ' . escapeshellarg($path) . ' 2>/dev/null'));
        return preg_match('/^(\d+)/', $out, $m) === 1 ? (int)$m[1] : 0;
    }

    /** True when a folder name is the installed version, or the same release with a suffix ("1.0.87" and "1.0.87-0"). */
    private static function sameRelease(string $name, string $installed): bool
    {
        if ($name === $installed) return true;
        foreach ([[$name, $installed], [$installed, $name]] as [$a, $b]) {
            if (str_starts_with($a, $b) && in_array($a[strlen($b)] ?? '', ['-', '+'], true)) return true;
        }
        return false;
    }

    /** Test seam: a replacement for /proc when the code looks for a process that uses a folder. */
    public static ?string $procRootForTests = null;
    /** Test seam: called with the folder path after the plan and before the last safety check of a removal. */
    public static $beforeRemoveForTests = null;
    /** Test seam: replaces the sweep after an install (called with the agent id and the home id). */
    public static $sweepHookForTests = null;

    /**
     * The shell command that removes one version folder. A home that belongs to a user is cleaned as that
     * user, so a folder in the user's cache cannot be swapped for a link by the user between the last check
     * and the removal while root deletes it. Null when the owner name is not a plain user name.
     */
    public static function removeCommand(string $path, ?string $owner): ?string
    {
        $rm = 'rm -rf --one-file-system -- ' . escapeshellarg($path);
        if ($owner === null || $owner === '' || $owner === 'root') return $rm . ' 2>/dev/null';
        if (preg_match('/^[A-Za-z_][A-Za-z0-9_.-]{0,31}$/D', $owner) !== 1) return null;
        return 'runuser -u ' . $owner . ' -- ' . $rm . ' 2>/dev/null';
    }

    /**
     * The folders of $paths that a process uses: the program file (exe), the working folder (cwd), an open
     * file (fd) or a mapped file (maps) lies inside. A process sees the cache through the home bind path, not
     * through the cache-root path, so the match is by device and inode of the folder, not by name: each
     * path of a process is walked up until a parent is the same folder.
     * @param string[] $paths
     * @return array<string,true> the paths in use
     */
    public static function foldersInUse(array $paths): array
    {
        $keys = [];
        foreach ($paths as $p) {
            $st = @stat($p);
            if (is_array($st)) $keys[$st['dev'] . ':' . $st['ino']] = $p;
        }
        $used = [];
        if ($keys === []) return $used;
        $all = static function () use ($paths): array {
            $u = [];
            foreach ($paths as $p) $u[$p] = true;
            return $u;
        };
        $proc = self::$procRootForTests ?? '/proc';
        $memo = [];   // path => matched folder path or ''
        $match = static function (string $target, string $stop) use (&$memo, $keys): string {
            $target = preg_replace('/ \(deleted\)$/', '', $target);
            if ($target === '' || $target[0] !== '/') return '';
            $chain = [];
            $p = $target;
            $found = '';
            while (true) {
                if (isset($memo[$p])) { $found = $memo[$p]; break; }
                $chain[] = $p;
                $st = @stat($p);
                if (is_array($st) && isset($keys[$st['dev'] . ':' . $st['ino']])) { $found = $keys[$st['dev'] . ':' . $st['ino']]; break; }
                $parent = dirname($p);
                if ($parent === $p || $parent === '.' || $parent === '/' || $p === $stop) break;
                $p = $parent;
            }
            foreach ($chain as $c) $memo[$c] = $found;
            return $found;
        };
        $procDirs = @glob($proc . '/[0-9]*', GLOB_ONLYDIR);
        // A failed scan (no process folder at all) proves nothing: keep every folder. A real list always has pid 1.
        if (!is_array($procDirs) || $procDirs === []) return $all();
        foreach ($procDirs as $pd) {
            // A zombie (Z) or dead (X) process has no root link and uses no file; one of them must not keep every folder.
            $st = @file_get_contents("$pd/stat");
            $rp = is_string($st) ? strrpos($st, ')') : false;
            $state = $rp !== false ? (ltrim(substr($st, $rp + 1))[0] ?? '') : '';
            if ($state === 'Z' || $state === 'X') continue;
            // A process may have its own mount space (unshare --mount, restricted runs): its paths are valid
            // under /proc/<pid>/root, not under ours. When that root cannot be read, keep every folder.
            $prefix = '';
            if (is_link("$pd/root") || file_exists("$pd/root")) {
                if (!@is_dir("$pd/root")) {
                    if (!is_dir($pd)) continue;   // the process ended while we looked
                    return $all();
                }
                $prefix = "$pd/root";
            }
            $targets = [];
            foreach (['exe', 'cwd'] as $l) { $t = @readlink("$pd/$l"); if (is_string($t)) $targets[] = $t; }
            foreach (@glob("$pd/fd/*") ?: [] as $fd) { $t = @readlink($fd); if (is_string($t)) $targets[] = $t; }
            $maps = @file("$pd/maps", FILE_IGNORE_NEW_LINES);
            foreach (is_array($maps) ? $maps : [] as $line) {
                $pos = strpos($line, '/');
                if ($pos !== false && preg_match('/^[0-9a-f]+-[0-9a-f]+ /', $line) === 1) $targets[] = substr($line, $pos);
            }
            foreach ($targets as $t) {
                if ($t !== '' && $t[0] === '/' && !self::mayBeInHomeCache($t)) continue;
                $m = $match($t === '' || $t[0] !== '/' ? $t : $prefix . $t, $prefix);
                if ($m !== '') $used[$m] = true;
            }
        }
        return $used;
    }

    /**
     * False for a path on a user share or a remote or unassigned mount (/mnt/user, /mnt/user0, /mnt/remotes,
     * /mnt/disks, /mnt/rootshare, /mnt/addons). The home cache is never there, and a stat on a hung remote mount
     * would stall the scan, so the scan does not look at such a path.
     */
    public static function mayBeInHomeCache(string $path): bool
    {
        return preg_match('#^/mnt/(user0?|remotes|disks|rootshare|addons)(/|$)#', $path) !== 1;
    }

    /**
     * The folder $dir is still the folder planned, and $dir/$name still lies inside it with no link on the way.
     * @phpstan-impure Reads the disk on each call.
     */
    private static function stillSafe(string $dir, string $expected, string $name): bool
    {
        clearstatcache(true);
        if (is_link($dir) || realpath($dir) !== $expected) return false;
        $path = $dir . '/' . $name;
        return !is_link($path) && realpath($path) === $expected . '/' . $name;
    }

    /**
     * Remove the unpacked folders of versions that are not the installed one from one folder
     * ($dir = a per-version cache folder such as .../pkg/linux-x64). Only a direct child that is a
     * real folder (never a link) and whose name starts with a version number (1.2.3) is a candidate.
     * The installed version stays. When the installed version is not a real release ("", "0.0.0",
     * "installed", "latest") nothing is removed. A folder that a process uses stays (decided for each
     * folder, not for the home). Right before each removal the folder is checked again with realpath, and
     * the removal runs as the home owner when one is given.
     * @param string|null $expectedDir the real path $dir must have (null: the real path now)
     * @return array{removed:string[],freed_bytes:int,skipped_in_use:string[]}
     */
    public static function pruneStaleVersions(string $dir, string $installed, ?string $owner = null, ?string $expectedDir = null): array
    {
        $none = ['removed' => [], 'freed_bytes' => 0, 'skipped_in_use' => []];
        $installed = trim($installed);
        if (preg_match('/^\d+\.\d+\.\d+/', $installed) !== 1 || $installed === '0.0.0') return $none;
        if ($dir === '' || is_link($dir) || !is_dir($dir)) return $none;
        $expected = realpath($dir);
        if ($expected === false || ($expectedDir !== null && $expected !== $expectedDir)) return $none;
        $names = @scandir($dir);
        if (!is_array($names)) return $none;
        $cands = [];
        foreach ($names as $name) {
            if ($name === '.' || $name === '..') continue;
            if (preg_match('/^\d+\.\d+\.\d+/', $name) !== 1 || preg_match('/^[A-Za-z0-9._+-]+$/D', $name) !== 1) continue;
            if (self::sameRelease($name, $installed)) continue;
            $path = $dir . '/' . $name;
            if (is_link($path) || !is_dir($path)) continue;
            $cands[$name] = $path;
        }
        if ($cands === []) return $none;
        $inUse = self::foldersInUse(array_values($cands));
        $removed = [];
        $skipped = [];
        $freed = 0;
        foreach ($cands as $name => $path) {
            if (isset($inUse[$path])) { $skipped[] = $path; continue; }
            if (!self::stillSafe($dir, $expected, $name)) continue;
            $bytes = self::folderBytes($path);   // after the first check, so the size is of the checked folder
            if (is_callable(self::$beforeRemoveForTests)) (self::$beforeRemoveForTests)($path);
            if (!self::stillSafe($dir, $expected, $name)) continue;
            $cmd = self::removeCommand($path, $owner);
            if ($cmd === null) continue;
            @exec($cmd);
            if (!file_exists($path)) {
                $removed[] = $name;
                $freed += $bytes;
            }
        }
        return ['removed' => $removed, 'freed_bytes' => $freed, 'skipped_in_use' => $skipped];
    }

    /**
     * Prune the version folders of every agent that names some, inside the cache root of one home.
     * @param array<string,array> $agents    agent id => registry entry
     * @param callable            $installed fn(string $agentId): string, the installed version
     * @return array{folders:int,removed:string[],freed_bytes:int,skipped_in_use:string[]}
     */
    public static function pruneHome(string $root, array $agents, callable $installed, ?string $owner = null): array
    {
        $res = ['folders' => 0, 'removed' => [], 'freed_bytes' => 0, 'skipped_in_use' => []];
        if ($root === '' || is_link($root) || !is_dir($root)) return $res;
        $realRoot = realpath($root);
        if ($realRoot === false) return $res;
        foreach ($agents as $id => $agent) {
            if (!is_array($agent)) continue;
            $version = (string)$installed((string)$id);
            foreach (self::versionCacheDirs($agent) as $rel) {
                if (self::chainHasSymlink($root, $rel) || !is_dir($root . '/' . $rel)) continue;
                $r = self::pruneStaleVersions($root . '/' . $rel, $version, $owner, $realRoot . '/' . $rel);
                $res['skipped_in_use'] = array_merge($res['skipped_in_use'], $r['skipped_in_use']);
                if ($r['removed'] === []) continue;
                $res['folders'] += count($r['removed']);
                $res['freed_bytes'] += $r['freed_bytes'];
                foreach ($r['removed'] as $n) $res['removed'][] = "$id:$rel/$n";
            }
        }
        return $res;
    }

    /** The cache records of the homes. @return array<string,array{root:string,owner:string,location:string}> id => record */
    public static function stateRecords(string $base): array
    {
        $out = [];
        foreach (@glob($base . '/.state/*') ?: [] as $f) {
            $kv = @parse_ini_file($f);
            $root = is_array($kv) ? (string)($kv['root'] ?? '') : '';
            if ($root !== '' && is_dir($root) && !is_link($root)) {
                $out[basename($f)] = ['root' => $root, 'owner' => (string)($kv['owner'] ?? ''), 'location' => (string)($kv['location'] ?? '')];
            }
        }
        return $out;
    }

    /**
     * Prune the homes that have a cache record (only $onlyHome when given). A version folder that a process
     * uses is kept; the others go, also while workspaces of the home run.
     * @param callable|null $installed fn(string $agentId): string (default: versions.json)
     * @return array{homes:int,folders:int,freed_bytes:int,skipped_in_use:string[]}
     */
    public static function pruneAll(?string $base = null, ?array $agents = null, ?callable $installed = null, ?string $onlyHome = null): array
    {
        $base = $base ?? self::cacheBase();
        $agents = $agents ?? AgentRegistry::getDefaultAgents();
        $installed = $installed ?? static fn(string $id): string => AgentRegistry::getInstalledVersion($id);
        $withDirs = array_filter($agents, static fn($a): bool => is_array($a) && self::versionCacheDirs($a) !== []);
        $res = ['homes' => 0, 'folders' => 0, 'freed_bytes' => 0, 'skipped_in_use' => []];
        if ($withDirs === []) return $res;
        foreach (self::stateRecords($base) as $id => $rec) {
            if ($onlyHome !== null && $id !== $onlyHome) continue;
            $r = self::pruneHome($rec['root'], $withDirs, $installed, $rec['owner']);
            $res['homes']++;
            $res['folders'] += $r['folders'];
            $res['freed_bytes'] += $r['freed_bytes'];
            $res['skipped_in_use'] = array_merge($res['skipped_in_use'], $r['skipped_in_use']);
            if ($r['folders'] > 0) {
                $mb = (int)round($r['freed_bytes'] / 1048576);
                LogService::log("Home cache of $id: removed " . $r['folders'] . " old agent version folder(s), freed $mb MB: " . implode(', ', $r['removed']), LogService::LOG_INFO, 'HomeCacheService');
                LifecycleLogService::log(LifecycleLogService::LEVEL_INFO, 'home_cache', 'home_cache_old_versions_removed',
                    ['id' => $id, 'folders' => $r['folders'], 'freed_mb' => $mb, 'removed' => $r['removed']]);
            }
            if ($r['skipped_in_use'] !== []) {
                LogService::log("Home cache of $id: kept " . count($r['skipped_in_use']) . ' old version folder(s) that a process uses', LogService::LOG_INFO, 'HomeCacheService');
            }
        }
        return $res;
    }


    /** Used and total bytes of the filesystem under $root. @return array{0:int,1:int} */
    private static function usageOf(string $root): array
    {
        $total = (int)@disk_total_space($root);
        $free = (int)@disk_free_space($root);
        return [max(0, $total - $free), $total];
    }

    /** The biggest cache folder under a home cache root, as ".cache/copilot" and its bytes. @return array{0:string,1:int} */
    private static function biggestFolder(string $root): array
    {
        $best = ['', 0];
        foreach (self::CACHE_DIRS as $rel) {
            if (!is_dir("$root/$rel") || is_link("$root/$rel")) continue;
            $cands = [$rel];
            if ($rel === '.cache') {
                $cands = [];
                foreach (@scandir("$root/$rel") ?: [] as $n) {
                    if ($n !== '.' && $n !== '..' && is_dir("$root/$rel/$n") && !is_link("$root/$rel/$n")) $cands[] = "$rel/$n";
                }
            }
            foreach ($cands as $c) {
                $b = self::folderBytes("$root/$c");
                if ($b > $best[1]) $best = [$c, $b];
            }
        }
        return $best;
    }

    /**
     * One Activity notice when the RAM cache of a home is over 90% full: it names the biggest
     * folder and the settings. At most one notice an hour for each home, and at most three for the same
     * full state: the count starts again when the cache falls below 85%. A lock file for each home
     * (non-blocking) makes the check and the write one step: a second caller at the same time sends nothing.
     * @param callable|null $usage fn(string $root): array{0:int,1:int} used and total bytes (test seam)
     * @param callable|null $emit  fn(string $label, string $step): void (test seam)
     * @return array{sent:bool,percent:int}
     */
    public static function noticeIfFull(string $homeId, string $root, ?callable $usage = null, ?callable $emit = null, ?string $throttleDir = null, ?int $now = null): array
    {
        [$used, $total] = ($usage ?? [self::class, 'usageOf'])($root);
        $pct = $total > 0 ? (int)floor($used * 100 / $total) : 0;
        $no = ['sent' => false, 'percent' => $pct];
        if ($total <= 0) return $no;
        $dir = $throttleDir ?? (self::cacheBase() . '/.notice');
        $safe = preg_replace('/[^A-Za-z0-9._-]/', '_', $homeId);
        $record = "$dir/$safe.json";
        $over = $used * 100 > $total * self::FULL_PERCENT;
        if (!$over && !is_file($record)) return $no;
        @mkdir($dir, 0700, true);
        $lock = @fopen("$dir/$safe.lock", 'c');
        if ($lock === false) return $no;
        try {
            if (!flock($lock, LOCK_EX | LOCK_NB)) return $no;
            $now = $now ?? time();
            $rec = json_decode((string)@file_get_contents($record), true);
            $count = is_array($rec) ? (int)($rec['count'] ?? 0) : 0;
            $last = is_array($rec) ? (int)($rec['last'] ?? 0) : 0;
            if ($used * 100 < $total * self::RESET_PERCENT) {
                @unlink($record);
                return $no;
            }
            if (!$over || $count >= self::NOTICE_MAX || ($count > 0 && $now - $last < self::NOTICE_THROTTLE_SECONDS)) return $no;
            [$name, $bytes] = self::biggestFolder($root);
            $big = $name !== '' ? sprintf('The biggest folder is %s (%d MB). ', $name, max(1, (int)round($bytes / 1048576))) : '';
            $step = sprintf('The memory cache of home %s is %d%% full. %sA tool gets a "no space" error when it is full. Use Clear caches on the Storage tab, raise "Memory for caches, per home", or choose "A folder on a pool" for "Caches of plain-folder homes" in the Configuration tab.',
                $homeId, $pct, $big);
            $emit = $emit ?? static function (string $label, string $s): void {
                $old = EventActor::$override;
                EventActor::$override = ['type' => 'system'];
                try {
                    $op = 'home_cache_full_' . time();
                    ActivityService::register($op, 'storage', $label);
                    ActivityService::finish($op, $s);
                } finally {
                    EventActor::$override = $old;
                }
            };
            $emit("Home cache of $homeId is almost full", $step);
            @file_put_contents($record, json_encode(['count' => $count + 1, 'last' => $now]));
            return ['sent' => true, 'percent' => $pct];
        } finally {
            fclose($lock);
        }
    }

    /** The notice for each RAM cache that has a state record (only $onlyHome when given). */
    public static function noticeAll(?string $base = null, ?string $onlyHome = null): int
    {
        $n = 0;
        foreach (self::stateRecords($base ?? self::cacheBase()) as $id => $rec) {
            if ($onlyHome !== null && $id !== $onlyHome) continue;
            if ($rec['location'] !== 'ram') continue;
            if (self::noticeIfFull($id, $rec['root'])['sent']) $n++;
        }
        return $n;
    }

    /**
     * After an agent install, upgrade or restore, and at home mount: prune old version folders, then check
     * the 90% notice. $homeId limits it to one home (the mount). Never throws (an install must not fail
     * because of a cache).
     * @return array{freed_bytes:int}
     */
    public static function sweepAfterInstall(string $agentId = '', ?string $homeId = null): array
    {
        if (is_callable(self::$sweepHookForTests)) {
            (self::$sweepHookForTests)($agentId, $homeId);
            return ['freed_bytes' => 0];
        }
        try {
            $r = self::pruneAll(null, null, null, $homeId);
            self::noticeAll(null, $homeId);
            return ['freed_bytes' => $r['freed_bytes']];
        } catch (\Throwable $e) {
            LogService::log('Home cache sweep failed: ' . $e->getMessage(), LogService::LOG_WARN, 'HomeCacheService');
            return ['freed_bytes' => 0];
        }
    }

    // ---- the host (shell) --------------------------------------------------------

    /**
     * The state of the caches of one home.
     * location: ram | pool (caches are bound there), boot (a plain home whose caches are
     * still on the boot disk), none (not a plain home).
     * @return array{location:string,path:string,bytes:int,cap_bytes:int,on_boot_bytes:int}
     */
    public static function status(string $user): array
    {
        $none = ['location' => 'none', 'path' => '', 'bytes' => 0, 'cap_bytes' => 0, 'on_boot_bytes' => 0];
        if (preg_match('/^[A-Za-z0-9._-]+$/D', $user) !== 1) return $none;
        // Background measurement only (#552). The time left on the shared deadline caps the script.
        require_once __DIR__ . '/MeasureDeadline.php';
        $left = MeasureDeadline::remaining(120);
        if ($left < 1) { MeasureDeadline::markPartial(); return $none; }
        $out = self::run(['status', $user], $left);
        $j = json_decode($out, true);
        if (!is_array($j) || !isset($j['location'])) return $none;
        $loc = in_array($j['location'], ['ram', 'pool', 'boot', 'none'], true) ? $j['location'] : 'none';
        return [
            'location'      => $loc,
            'path'          => (string)($j['path'] ?? ''),
            'bytes'         => (int)($j['bytes'] ?? 0),
            'cap_bytes'     => (int)($j['cap_bytes'] ?? 0),
            'on_boot_bytes' => (int)($j['on_boot_bytes'] ?? 0),
        ];
    }

    /**
     * "Clear caches": empty the cache folders of a home. Refused while a workspace of the
     * home runs. $sessionsOf is a test seam (default: TerminalService::listActiveSessionsForHome).
     * @return array{status:string,message:string,freed_bytes?:int}
     */
    public static function clear(string $user, ?callable $sessionsOf = null): array
    {
        if (preg_match('/^[A-Za-z0-9._-]+$/D', $user) !== 1) {
            return ['status' => 'error', 'message' => 'invalid_user'];
        }
        $sessionsOf = $sessionsOf ?? static function (string $u): array {
            return TerminalService::listActiveSessionsForHome($u);
        };
        $running = $sessionsOf($user);
        if (!empty($running)) {
            return ['status' => 'error', 'message' => 'Close the workspaces of this home first. A running workspace uses its caches.'];
        }
        // No measuring in a web request (#552): a plain home is a folder under the persistence
        // folder. The script runs with AICLI_HC_NO_MEASURE=1, so it runs no du. The caller
        // reads the freed size from the last background measurement.
        if (!is_dir(self::plainHomeDir($user))) {
            return ['status' => 'error', 'message' => 'This home is not a plain-folder home.'];
        }
        $out = self::run(['clear', $user], 120, true);
        $j = json_decode($out, true);
        if (!is_array($j) || ($j['status'] ?? '') !== 'ok') {
            $msg = is_array($j) && !empty($j['message']) ? (string)$j['message'] : 'The caches could not be cleared.';
            return ['status' => 'error', 'message' => $msg];
        }
        return ['status' => 'ok', 'message' => 'Caches cleared.', 'freed_bytes' => (int)($j['freed_bytes'] ?? 0)];
    }

    /**
     * Health input: the RAM caps (bytes) of the plain homes whose caches are in RAM, read
     * from the state files the mount step writes. @return array<string,int>
     */
    public static function ramCaps(): array
    {
        $base = getenv('AICLI_HOME_CACHE_BASE') ?: SecretPaths::stateRoot() . '/cache';
        $mb = (int)self::normaliseRamMb(ConfigService::getConfig()['home_cache_ram_mb'] ?? '');
        $caps = [];
        foreach (@glob($base . '/.state/*') ?: [] as $f) {
            $kv = @parse_ini_file($f);
            // #949: a record whose cache folder is gone is a left-over of a removed home.
            // It holds no RAM, so it is not counted. This code deletes nothing.
            $root = is_array($kv) ? (string)($kv['root'] ?? '') : '';
            if (is_array($kv) && ($kv['location'] ?? '') === 'ram' && $root !== '' && is_dir($root)) {
                $caps[basename($f)] = $mb * 1048576;
            }
        }
        return $caps;
    }

    /** Total RAM in bytes (0 when unknown). */
    public static function totalRamBytes(): int
    {
        $mi = is_readable('/proc/meminfo') ? (string)@file_get_contents('/proc/meminfo') : '';
        return preg_match('/^MemTotal:\s+(\d+)\s+kB/m', $mi, $m) === 1 ? (int)$m[1] * 1024 : 0;
    }

    /** The folder of a plain-folder home (a cheap is_dir check, no measuring). */
    private static function plainHomeDir(string $user): string
    {
        $base = getenv('AICLI_PERSIST_PATH');
        if ($base === false || $base === '') {
            // R-046 (#624): the one resolver, with the same fall-through as the shell.
            $base = StoragePathResolver::homePersistPath($user);
        }
        return rtrim($base, '/') . '/passthrough/homes/' . $user;
    }

    /**
     * @param string[] $args
     * @param int  $timeout the longest the script may run (seconds); the background
     *        measurement passes the time left on its shared deadline
     * @param bool $noMeasure true: the script runs no du (AICLI_HC_NO_MEASURE=1)
     */
    private static function run(array $args, int $timeout = 120, bool $noMeasure = false): string
    {
        $timeout = max(1, $timeout);
        $cmd = ($noMeasure ? 'AICLI_HC_NO_MEASURE=1 ' : '') . 'timeout ' . $timeout . ' bash ' . escapeshellarg(self::SCRIPT);
        foreach ($args as $a) $cmd .= ' ' . escapeshellarg($a);
        return trim((string)@shell_exec($cmd . ' 2>/dev/null'));
    }
}
