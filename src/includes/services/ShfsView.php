<?php
/**
 * <module_context>
 *     <name>ShfsView</name>
 *     <description>Layer 1 of the share-filesystem guard (docs/specs/SHFS_RECURSIVE_READ_GUARD.md, Forgejo #972) and inherited-home credential hiding (docs/specs/SUBAGENT_CREDENTIAL_HIDING.md, #1032). A workspace whose effective `view` or `credentials` protection is on starts its tmux server inside a private, persistent mount space. Share view covers guarded roots with empty read-only tmpfs mounts and binds back only the paths the workspace needs. Credential hiding masks existing credential paths with empty unreadable mounts. This class validates paths, plans covers, binds and masks, and builds the command that runs `src/scripts/guard/aicli-guard-view.sh`. The script does the mounts.</description>
 *     <dependencies>GuardPolicy, ShfsGuard (hostContext, normalizePath, rules), RunUserService (viewDir, runtimeToolPath), ConfigService, UtilityService</dependencies>
 *     <constraints>Never runs a mount, unshare or nsenter itself: only TerminalService runs the command that this class builds, and a unit test never runs it. A mask takes precedence over task and host paths. Credential homes, symlink segments and special files are checked before the view starts; an unsafe or incomplete mask plan fails closed. A pool-only share is bound from its pool folder (no I/O through shfs); any other share is bound from the shfs path itself. A path with a pipe or a control character is refused, because the script gets each bind as one word source|target. The mount-space file ends in .gview so that RunUserService::sweepViews (which reads *.mnt) never touches it.</constraints>
 * </module_context>
 */

namespace AICliAgents\Services;

class ShfsView
{
    public const MAX_HOST_PATHS = 16;
    public const MAX_TASK_PATHS = 16;
    /** Credential-bearing paths relative to each home inherited by a normal workspace. */
    // #1248: `.aicli-credentials` is the git login folder (GitLoginFolder), masked as a folder so a rename inside it keeps the mask.
    public const CREDENTIAL_PATHS = ['.git-credentials', '.aicli-credentials', '.claude/secrets', '.config/gh', '.ssh', '.netrc', '.docker/config.json', '.aws'];
    public const CREDENTIAL_GLOB_PATHS = ['.config/forgejo*'];
    /**
     * #1083: the folder, relative to each inherited home, that holds the keys a helper may read (for example the
     * OpenRouter key of the free OpenCode 2 router). The view binds it read-only and does not mask it. The keys in
     * `.claude/secrets` stay masked. A person puts a key here by hand; no plugin code moves a secret.
     */
    public const HELPER_KEYS_REL = '.config/aicli/helper-keys';
    /**
     * Bounding-set capabilities that the view drops (spec R10; #998 added the second line). The first six undo or bypass a
     * mount view. The rest give raw disk reads (sys_rawio), new device nodes (mknod), reboot (sys_boot), the clock (sys_time),
     * the network set-up (net_admin) and file capabilities (setfcap). No helper tool needs them: git, node, npm, the agents and the docker
     * command (it talks to the daemon over a socket) run without them.
     */
    public const DROP_CAPS = ['sys_admin', 'sys_ptrace', 'sys_module', 'sys_chroot', 'dac_override', 'dac_read_search',
        'sys_rawio', 'mknod', 'sys_boot', 'sys_time', 'net_admin', 'setfcap'];

    /**
     * #998: system folders that the view keeps read-only while "Drop admin powers" is on. A host process runs what is in
     * them later, outside the view: the boot disk (/boot/config/go, plugin files, cron files), the cron folders, and the web
     * folder with the plugin code. #1009: the plugin's flash folder stays read-only too. Only its data sub-folder
     * (SecretPaths::DATA_DIR) is bound back read-write, because the plugin tools that a helper calls run INSIDE the view
     * and write there (voice mail, favourites, Relay peers, the Notebook, background jobs, the secret vault of the
     * workspace, `versions.json`), most of them with a temporary file and a rename in the same folder. So a helper cannot
     * create a new `*.cron`, `*.sh`, `*.page` or `*.plg` file at the top of the flash folder. The protection records
     * (SecretPaths::GUARD_DIR) are read-only there as well.
     */
    public const SYSTEM_RO = ['/boot', '/etc/cron.d', '/var/spool/cron', '/usr/local/emhttp'];

    /** @var list<array<string,mixed>>|null the system binds (test seam; null reads the host) */
    public static ?array $systemBindsForTests = null;

    /** @var array<string,mixed>|null context of the host (test seam) */
    public static ?array $ctxForTests = null;
    /** @var array<string,mixed>|null plugin config (test seam) */
    public static ?array $configForTests = null;
    /** @var list<string>|null credential homes for PHPUnit only; an unset seam never reads a real home in tests */
    public static ?array $credentialHomesForTests = null;
    /** @var callable|null fn(string $sourcePath): bool, a test seam for the existence check */
    public static $existsForTests = null;

    private const POOL_FREE_ROOTS = ['user', 'user0', 'remotes'];

    /** The credential homes a workspace can select with HOME or read through the shared overlay. */
    public static function credentialHomes(string $username): array
    {
        if (defined('AICLI_TEST_TMP')) return array_values(array_unique(self::$credentialHomesForTests ?? []));
        $work = rtrim(UtilityService::getWorkDir($username), '/');
        return array_values(array_unique(['/root', $work . '/home']));
    }

    /**
     * HELPER_SECRET_GUARD.md G4 (#1248): a path inside a folder that is masked too is left out. The folder mask hides it, and
     * a bind on it would fail after the tmpfs is on the folder (the view would refuse to start).
     * @param list<string> $paths
     * @return list<string>
     */
    public static function dropInsideMaskedFolders(array $paths): array
    {
        $folders = [];
        foreach ($paths as $p) if (is_dir($p) && !is_link($p)) $folders[] = rtrim($p, '/') . '/';
        $out = [];
        foreach ($paths as $p) {
            $inside = false;
            foreach ($folders as $f) { if ($p !== rtrim($f, '/') && str_starts_with($p, $f)) { $inside = true; break; } }
            if (!$inside) $out[] = $p;
        }
        return $out;
    }

    /**
     * Resolve existing credential paths. Missing paths and dangling links stay missing. Resolve links to their real
     * targets before building the mount plan. A special target or an unavailable home is an error: the caller must
     * not start a workspace whose credential view is incomplete.
     * @param list<string> $homes
     * @param ?callable $glob fn(string $pattern): list<string>
     * @return array{paths:list<string>,errors:list<string>}
     */
    public static function credentialMaskPaths(array $homes, ?callable $glob = null): array
    {
        $glob = $glob ?? static fn(string $p): array => glob($p) ?: [];
        $paths = [];
        $errors = [];
        foreach (array_values(array_unique($homes)) as $home) {
            $home = rtrim((string)$home, '/') ?: '/';
            if (self::badChars($home)) {
                $errors[] = 'credential home has unsafe characters: ' . $home;
                continue;
            }
            $resolvedHome = realpath($home);
            if ($resolvedHome === false) {
                if (self::hasLinkSegment($home)) continue;
                $errors[] = 'credential home could not be resolved: ' . $home;
                continue;
            }
            if (self::badChars($resolvedHome) || !is_dir($resolvedHome)) {
                $errors[] = 'credential home is not a safe, existing folder: ' . $resolvedHome;
                continue;
            }
            $home = $resolvedHome;
            $candidates = [];
            foreach (self::CREDENTIAL_PATHS as $relative) $candidates[] = $home . '/' . $relative;
            foreach (self::CREDENTIAL_GLOB_PATHS as $pattern) {
                foreach ($glob($home . '/' . $pattern) as $match) $candidates[] = (string)$match;
            }
            foreach ($candidates as $path) {
                if (!file_exists($path) && !is_link($path)) continue;
                $resolved = realpath($path);
                if ($resolved === false) {
                    if (self::hasLinkSegment($path)) continue;
                    $errors[] = 'credential path could not be resolved: ' . $path;
                    continue;
                }
                if (self::badChars($resolved)) {
                    $errors[] = 'credential target has unsafe characters: ' . $resolved;
                    continue;
                }
                if (!is_dir($resolved) && !is_file($resolved)) {
                    $errors[] = 'credential target is not a regular file or folder: ' . $resolved;
                    continue;
                }
                $paths[$resolved] = true;
            }
        }
        $out = self::dropInsideMaskedFolders(array_keys($paths));
        sort($out);
        return ['paths' => $out, 'errors' => $errors];
    }

    /**
     * #1083: the helper-keys folders that exist in the given homes. A link is left out (a bind follows it).
     * @param list<string> $homes
     * @return list<string>
     */
    public static function helperKeyPaths(array $homes): array
    {
        $out = [];
        foreach ($homes as $home) {
            $home = rtrim((string)$home, '/');
            if ($home === '' || self::badChars($home)) continue;
            $p = $home . '/' . self::HELPER_KEYS_REL;
            // Check every path segment: a parent such as .config can be a link even when
            // the final helper-keys folder is a directory. A bind then follows that link.
            if (self::hasLinkSegment($p) || !is_dir($p)) continue;
            $out[$p] = true;
        }
        return array_keys($out);
    }

    private static function hasLinkSegment(string $path): bool
    {
        if ($path === '' || $path[0] !== '/') return false;
        $current = '';
        foreach (explode('/', ltrim($path, '/')) as $segment) {
            if ($segment === '') continue;
            $current .= '/' . $segment;
            if (is_link($current)) return true;
        }
        return false;
    }

    /**
     * #1009: the cron files the plugin itself writes in its flash folder (ConfigService::writePluginCron and
     * BackupCronService). Unraid's update_cron joins every `*.cron` file of that folder into the crontab. A helper in
     * the hidden view can create a new one there, because the folder stays writable for the plugin tools. Any other
     * `*.cron` file is held back by quarantineUnknownCronFiles().
     */
    public const KNOWN_CRON_NAMES = ['agent-check', 'health-check', 'backup-home'];

    /** Folder (in the flash folder) that holds a cron file taken out of the crontab path. Its files do not end in .cron. */
    public const HELD_CRON_DIR = 'held-cron';

    /**
     * #1009: move each unknown `*.cron` file of the plugin's flash folder to HELD_CRON_DIR, under a name that ends in
     * `.held`, so update_cron does not read it. A move, never a delete (the file is kept for the person to look at). It runs
     * on the host, outside the view, at each start and each close of a hidden view. It narrows the time a planted cron file
     * can be read, it does not remove the route (see the spec, "Open decisions for John").
     * @param ?callable $log fn(string $message): void
     * @return list<string> the names that were held back
     */
    public static function quarantineUnknownCronFiles(?string $flashDir = null, ?callable $log = null): array
    {
        $dir = rtrim($flashDir ?? SecretPaths::flashRoot(), '/');
        if ($dir === '' || $dir[0] !== '/' || !is_dir($dir)) return [];
        $held = [];
        foreach (glob($dir . '/*.cron') ?: [] as $file) {
            $name = basename($file, '.cron');
            if (in_array($name, self::KNOWN_CRON_NAMES, true)) continue;
            $sub = $dir . '/' . self::HELD_CRON_DIR;
            if (is_link($sub) || (!is_dir($sub) && !@mkdir($sub, 0700, true) && !is_dir($sub))) continue;
            $target = $sub . '/' . gmdate('YmdHis') . '-' . preg_replace('/[^A-Za-z0-9_.-]/', '_', $name) . '.held';
            if (@rename($file, $target)) {
                $held[] = basename($file);
                if ($log) $log("held back an unknown cron file '" . basename($file) . "' from the plugin flash folder (#1009)");
            }
        }
        return $held;
    }

    /** The setting shfs_guard. On when absent; off only for 0, false, off or no. */
    public static function enabled(): bool
    {
        $config = self::$configForTests;
        if ($config === null) {
            try {
                $config = \function_exists('getAICliConfig') ? getAICliConfig() : ConfigService::getConfig();
            } catch (\Throwable $e) {
                $config = [];
            }
        }
        $v = strtolower(trim((string)($config['shfs_guard'] ?? '1')));
        return !in_array($v, ['0', 'false', 'off', 'no'], true);
    }

    /** @return array{roots:array<string,string>,pools:array<string,?string>,allow:list<string>} */
    public static function context(): array
    {
        return self::$ctxForTests ?? ShfsGuard::hostContext();
    }

    /** @param array<string,mixed> $ctx @return array<string,string> root => fstype, with the fixed roots added */
    private static function roots(array $ctx): array
    {
        $roots = [];
        foreach ((array)($ctx['roots'] ?? []) as $r => $t) {
            $r = rtrim((string)$r, '/');
            if ($r !== '' && $r !== '/') $roots[$r] = (string)$t;
        }
        foreach ((array)(ShfsGuard::rules()['fixedRoots'] ?? []) as $r) {
            if (!isset($roots[$r])) $roots[$r] = 'fixed';
        }
        return $roots;
    }

    /**
     * The guarded roots that the view covers: the outermost ones only (a mount below a covered root is hidden by it).
     * @param array<string,mixed> $ctx
     * @return list<string>
     */
    public static function coverRoots(array $ctx): array
    {
        $all = array_keys(self::roots($ctx));
        sort($all);
        $out = [];
        foreach ($all as $r) {
            foreach ($out as $o) {
                if (strncmp($r, $o . '/', strlen($o) + 1) === 0) continue 2;
            }
            $out[] = $r;
        }
        return $out;
    }

    /**
     * Where a path is. Null when it is not under a guarded root. 'depth0' is true for the root itself.
     * @param array<string,mixed> $ctx
     * @return array{root:string,source:string,sourcePath:string,depth0:bool}|null source is pool, shfs or network
     */
    public static function locate(string $path, array $ctx): ?array
    {
        $best = null;
        foreach (self::roots($ctx) as $r => $t) {
            if (($path === $r || strncmp($path, $r . '/', strlen($r) + 1) === 0) && ($best === null || strlen($r) > strlen($best))) $best = $r;
        }
        if ($best === null) return null;
        $type = self::roots($ctx)[$best];
        $network = in_array($type, ['nfs', 'nfs4', 'cifs', 'smb3', 'fuse.sshfs', 'fuse.rclone'], true)
            || $best === '/mnt/remotes' || strncmp($best, '/mnt/remotes/', 13) === 0;
        $rest = ltrim(substr($path, strlen($best)), '/');
        if ($network) return ['root' => $best, 'source' => 'network', 'sourcePath' => $path, 'depth0' => $rest === ''];
        $parts = $rest === '' ? [''] : explode('/', $rest, 2);
        $pool = $best === '/mnt/user' ? (((array)($ctx['pools'] ?? []))[$parts[0]] ?? null) : null;
        if (is_string($pool) && $pool !== '' && $rest !== '') {
            return ['root' => $best, 'source' => 'pool', 'sourcePath' => rtrim($pool, '/') . (isset($parts[1]) ? '/' . $parts[1] : ''), 'depth0' => false];
        }
        return ['root' => $best, 'source' => 'shfs', 'sourcePath' => $path, 'depth0' => $rest === ''];
    }

    private static function badChars(string $p): bool
    {
        return $p === '' || $p[0] !== '/' || preg_match('/[\x00-\x1F\x7F|]/', $p) === 1 || in_array('..', explode('/', $p), true);
    }

    /**
     * Check the spawn field hostPaths. Each entry is {path, mode} (mode ro or rw, default ro) or a plain path (ro).
     * The path is absolute, has no "..", and is under a guarded root or on a pool (/mnt/<pool>/...).
     * @param mixed $raw
     * @param array<string,mixed> $ctx
     * @return array{0:list<array{path:string,mode:string}>,1:?string} the clean list, and an error sentence
     */
    public static function validateHostPaths($raw, array $ctx): array
    {
        if ($raw === null || $raw === []) return [[], null];
        if (!is_array($raw) || array_keys($raw) !== range(0, count($raw) - 1)) return [[], 'hostPaths must be a list of {path, mode} entries.'];
        if (count($raw) > self::MAX_HOST_PATHS) return [[], 'hostPaths holds at most ' . self::MAX_HOST_PATHS . ' paths.'];
        $out = [];
        foreach ($raw as $e) {
            $path = is_array($e) ? (string)($e['path'] ?? '') : (is_string($e) ? $e : '');
            $mode = is_array($e) ? strtolower(trim((string)($e['mode'] ?? 'ro'))) : 'ro';
            if ($mode === '') $mode = 'ro';
            if (!in_array($mode, ['ro', 'rw'], true)) return [[], "hostPaths: the mode of '$path' must be ro or rw."];
            $path = trim($path);
            if (self::badChars($path)) return [[], "hostPaths: '$path' must be an absolute path with no '..', no pipe and no control character."];
            $path = ShfsGuard::normalizePath($path, '/');
            $loc = self::locate($path, $ctx);
            if ($loc !== null) {
                if ($loc['depth0']) return [[], "hostPaths: '$path' is a whole guarded root. Name a folder inside it."];
            } else {
                $segs = explode('/', ltrim($path, '/'));
                if (count($segs) < 3 || $segs[0] !== 'mnt' || in_array($segs[1], self::POOL_FREE_ROOTS, true)) {
                    return [[], "hostPaths: '$path' must be under /mnt/user, /mnt/user0, /mnt/remotes or on a pool (/mnt/<pool>/<folder>)."];
                }
            }
            $out[$path] = ($out[$path] ?? 'ro') === 'rw' ? 'rw' : $mode;
        }
        $list = [];
        foreach ($out as $p => $m) $list[] = ['path' => $p, 'mode' => $m];
        return [$list, null];
    }

    /**
     * The absolute paths under a guarded root that a task text names. A mention of a bare root (/mnt/user) is ignored.
     * @return list<string>
     */
    public static function extractTaskPaths(string $task): array
    {
        $found = [];
        if (preg_match_all('~(?<![A-Za-z0-9_./-])(/mnt/(?:user0?|remotes)/[^\s\'"`<>()\[\]{}|;,*?!#$\\\\]+)~', $task, $m) !== false) {
            foreach ($m[1] as $raw) {
                $raw = rtrim($raw, '.:/-');
                if ($raw === '' || self::badChars($raw)) continue;
                $p = ShfsGuard::normalizePath($raw, '/');
                $segs = explode('/', ltrim($p, '/'));
                if (count($segs) < 3) continue;
                $found[$p] = true;
                if (count($found) >= self::MAX_TASK_PATHS) break;
            }
        }
        return array_keys($found);
    }

    /**
     * The bind plan. Pure but for the existence check of a source (seam: $exists).
     * @param list<string> $extraRw read-write paths the plugin adds (the git folder of a worktree's repository)
     * @param list<array{path:string,mode:string}> $hostPaths
     * @param list<string> $taskPaths
     * @param array<string,mixed> $ctx
     * @param callable|null $exists fn(string $sourcePath): bool
     * @return array{covers:list<string>,binds:list<array<string,mixed>>,masks:list<string>,skipped:list<array{path:string,reason:string}>,errors:list<string>}
     */
    public static function plan(string $folder, array $extraRw, array $hostPaths, array $taskPaths, array $ctx, ?callable $exists = null,
        array $maskPaths = [], bool $includeShareView = true, array $maskErrors = [], string $parentRepo = '', array $helperKeyPaths = []): array
    {
        $exists = $exists ?? self::$existsForTests ?? static fn(string $p): bool => file_exists($p);
        $errors = array_values(array_map('strval', $maskErrors));
        $skipped = [];
        /** @var array<string,array{mode:string,origin:string}> $want */
        $want = [];
        $add = static function (string $p, string $mode, string $origin) use (&$want): void {
            if (!isset($want[$p])) { $want[$p] = ['mode' => $mode, 'origin' => $origin]; return; }
            if ($mode === 'rw') $want[$p]['mode'] = 'rw';
        };
        if ($includeShareView) {
            if ($folder !== '') $add(ShfsGuard::normalizePath($folder, '/'), 'rw', 'folder');
            foreach ($extraRw as $p) if (!self::badChars((string)$p)) $add(ShfsGuard::normalizePath((string)$p, '/'), 'rw', 'git');
            foreach ($hostPaths as $h) $add((string)$h['path'], (string)$h['mode'], 'hostPaths');
            foreach ($taskPaths as $p) $add((string)$p, 'rw', 'task');
        }

        // #1074: the parent repository is bound read-only. Its own worktree folder and its .git folder (and any other
        // read-write path inside it) are bound back read-write on top, so git commit and push still work.
        $parentRepo = $parentRepo !== '' ? rtrim(ShfsGuard::normalizePath($parentRepo, '/'), '/') : '';
        $parentRo = $includeShareView && $parentRepo !== '' && !self::badChars($parentRepo) && self::locate($parentRepo, $ctx) === null
            && count(explode('/', ltrim($parentRepo, '/'))) >= 3 && $exists($parentRepo);
        $items = [];
        if ($parentRo) {
            $items[] = ['path' => $parentRepo, 'mode' => 'ro', 'source' => 'pool', 'from' => $parentRepo, 'origin' => 'parentRepo', 'apply' => true];
        }
        if ($includeShareView) {
            foreach ($helperKeyPaths as $hk) {
                $hk = (string)$hk;
                if (self::badChars($hk) || self::locate($hk, $ctx) !== null || !$exists($hk)) continue;
                if (!isset($want[$hk])) $items[] = ['path' => $hk, 'mode' => 'ro', 'source' => 'pool', 'from' => $hk, 'origin' => 'helperKeys', 'apply' => true];
            }
        }
        foreach ($want as $p => $w) {
            if (self::badChars($p)) { $errors[] = "A path to bind is not safe: $p"; continue; }
            $loc = self::locate($p, $ctx);
            if ($loc === null) {
                // Visible already (a pool or a plain folder). A read-only request is enforced with a bind onto itself.
                $inside = $parentRo && strncmp($p, $parentRepo . '/', strlen($parentRepo) + 1) === 0;
                $items[] = ['path' => $p, 'mode' => $w['mode'], 'source' => 'pool', 'from' => $p, 'origin' => $w['origin'],
                    'apply' => ($w['mode'] === 'ro' && $w['origin'] === 'hostPaths') || ($inside && $w['mode'] === 'rw')];
                continue;
            }
            if ($loc['depth0']) { $skipped[] = ['path' => $p, 'reason' => 'a whole guarded root is never bound']; continue; }
            $ok = $loc['source'] === 'network' ? true : (bool)$exists($loc['sourcePath']);
            if (!$ok) {
                if ($w['origin'] === 'folder') $errors[] = 'The folder of the workspace does not exist: ' . $loc['sourcePath'];
                else $skipped[] = ['path' => $p, 'reason' => 'missing'];
                continue;
            }
            $items[] = ['path' => $p, 'mode' => $w['mode'], 'source' => $loc['source'], 'from' => $loc['sourcePath'], 'origin' => $w['origin'], 'apply' => true];
        }
        // Order by depth, then name. A child that its applied parent already gives with the same or a wider mode is dropped.
        usort($items, static fn(array $a, array $b): int => [substr_count($a['path'], '/'), $a['path']] <=> [substr_count($b['path'], '/'), $b['path']]);
        $kept = [];
        foreach ($items as $it) {
            foreach ($kept as $k) {
                if ($k['apply'] && $it['apply'] && strncmp($it['path'], $k['path'] . '/', strlen($k['path']) + 1) === 0
                    && ($k['mode'] === 'rw' || $it['mode'] === 'ro') && $k['source'] === $it['source']) {
                    $skipped[] = ['path' => $it['path'], 'reason' => 'inside ' . $k['path']];
                    continue 2;
                }
            }
            $kept[] = $it;
        }
        $masks = [];
        foreach ($maskPaths as $p) {
            $p = (string)$p;
            if (self::badChars($p)) { $errors[] = 'A credential path is not safe to mask: ' . $p; continue; }
            if (is_link($p)) { $errors[] = 'A credential path changed to a link before the view was planned: ' . $p; continue; }
            if (!$exists($p)) { $skipped[] = ['path' => $p, 'reason' => 'missing']; continue; }
            if (!is_dir($p) && !is_file($p)) { $errors[] = 'A credential target is not a regular file or folder: ' . $p; continue; }
            $masks[] = $p;
        }
        return ['covers' => $includeShareView ? self::coverRoots($ctx) : [], 'binds' => $kept, 'masks' => array_values(array_unique($masks)), 'skipped' => $skipped, 'errors' => $errors];
    }

    /**
     * #1143: the repository of a worktree folder from the shape of the folder: <repo>/.aicli/worktrees/<name> or
     * <repo>/.claude/worktrees/<name> (a folder inside the worktree also counts), when <repo>/.git exists. '' otherwise.
     */
    public static function repoFromWorktreeFolder(string $folder): string
    {
        if ($folder === '' || self::badChars($folder)) return '';
        if (preg_match('#^(/[^|]+?)/\.(?:aicli|claude)/worktrees/[^/]+(?:/.*)?$#D', $folder, $m) !== 1) return '';
        $repo = rtrim(ShfsGuard::normalizePath($m[1], '/'), '/');
        $exists = self::$existsForTests ?? static fn(string $p): bool => file_exists($p);
        if ($repo === '' || self::badChars($repo) || !$exists($repo . '/.git')) return '';
        return $repo;
    }

    /**
     * The plan of one workspace record at start time. The spawn tool keeps hostPaths and the task paths in spawn.view.
     * @param array<string,mixed> $record
     * @return array{covers:list<string>,binds:list<array<string,mixed>>,masks:list<string>,skipped:list<array{path:string,reason:string}>,errors:list<string>}
     */
    public static function planForRecord(array $record, string $folder, ?array $ctx = null, ?array $credentialHomes = null): array
    {
        $ctx = $ctx ?? self::context();
        $protections = GuardPolicy::effectiveForLaunch($record);
        $shareView = !empty($protections['view']);
        // #1009: for a helper the plan inputs come from its protection record (written on the host at spawn), not from the
        // workspace store that the helper can edit. A helper with no plan in its record gets a strict plan: no host paths, no
        // task paths, and the repository is read from the shape of its folder (<repo>/.aicli/worktrees/<name>), so the
        // read-only parent checkout cannot be dropped by editing the store.
        $trusted = GuardRecordStore::trustedRecord($record);
        $spawn = is_array($record['spawn'] ?? null) ? $record['spawn'] : [];
        $view = is_array($spawn['view'] ?? null) ? $spawn['view'] : [];
        $repo = (string)($spawn['worktree']['repo'] ?? '');
        $hostRaw = $view['hostPaths'] ?? [];
        $taskRaw = (array)($view['taskPaths'] ?? []);
        if (!empty($trusted['_guardHelper'])) {
            $tp = $trusted['_guardPlan'] ?? null;
            if ((!is_array($tp) || (string)($tp['path'] ?? '') === '') && !$shareView) {
                // A credentials-only view binds no share paths: it needs no plan, and takes none from the store.
                $hostRaw = [];
                $taskRaw = [];
                $repo = '';
            } elseif (!is_array($tp) || (string)($tp['path'] ?? '') === '') {
                // A helper whose record has no folder is not started with a folder, host paths or a repository from its own
                // store. The start is refused. A person can save its Rights and protections in the Manager: the save writes the
                // plan from the saved record.
                return ['covers' => [], 'binds' => [], 'masks' => [], 'skipped' => [],
                    'errors' => ['this helper has no folder in its protection record; a person must open its Share protections (workspace menu, Rights and protections) in the Manager and save them once']];
            } else {
                $folder = $tp['path'];
                $hostRaw = $tp['hostPaths'];
                $taskRaw = $tp['taskPaths'];
                $repo = $tp['repo'];
            }
        }
        // #1143: a helper whose worktree was NOT made by the spawn tool (a person or another agent made it, also a sparse one) has no
        // `spawn.worktree.repo`. Its parent checkout is then read from the shape of its folder, <repo>/.aicli/worktrees/<name>
        // (or .claude/worktrees), when <repo>/.git exists. Without it the parent checkout would stay writable.
        if ($repo === '') $repo = self::repoFromWorktreeFolder($folder);
        $extra = [];
        if ($repo !== '' && $repo[0] === '/') $extra[] = rtrim($repo, '/') . '/.git';
        $parentRepo = (!empty($protections['viewParentCheckout']) && $repo !== '' && $repo[0] === '/') ? $repo : '';
        [$hostPaths] = self::validateHostPaths($hostRaw, $ctx);
        $task = [];
        foreach ($taskRaw as $p) if (is_string($p) && !self::badChars($p)) $task[] = $p;
        if (!empty($protections['credentials'])) {
            // HELPER_SECRET_GUARD.md G3 (#1248, #1149): move a plain ~/.git-credentials into the masked login folder first.
            // It never stops the start; on any problem the file mask applies as before.
            foreach (($credentialHomes ?? self::credentialHomes((string)(ConfigService::getConfig()['user'] ?? 'root'))) as $h) {
                GitLoginFolder::ensure((string)$h);
            }
        }
        $maskInfo = !empty($protections['credentials'])
            ? self::credentialMaskPaths($credentialHomes ?? self::credentialHomes((string)(ConfigService::getConfig()['user'] ?? 'root')))
            : ['paths' => [], 'errors' => []];
        $homes = $credentialHomes ?? self::credentialHomes((string)(ConfigService::getConfig()['user'] ?? 'root'));
        $plan = self::plan($folder, $extra, $hostPaths, $task, $ctx, null, $maskInfo['paths'], $shareView, $maskInfo['errors'], $parentRepo, self::helperKeyPaths($homes));
        // HELPER_SECRET_GUARD.md R7, C1-C3, I1: filtered read-only copies of the vault, the workspace secret folder and the
        // general variable files; the folder of the copies is hidden; other workspaces' run scripts are masked.
        $plan['shareView'] = $shareView;
        if (!empty($protections['helperSecrets'])) {
            $plan = self::addSecretBinds($plan, (string)($record['id'] ?? ''), $folder, (string)($record['agentId'] ?? ''),
                array_values(array_filter((array)($trusted['_guardSecretAllow'] ?? []), 'is_string')),
                array_values(array_filter((array)($trusted['_guardSecretOwnAllow'] ?? []), 'is_string')));
        }
        return $plan;
    }

    /**
     * Vault keys that stay in the filtered vault copy of a view because a plugin tool INSIDE the view reads them (M5). Checked
     * against the code: the Relay CLI signs a call to a linked box with the link key (RelayPeerStore::linkKey, the prefix
     * AICLI_RELAY_PEER_, also with the suffix _OLD); `aicli_speak` runs in the view and reads the speech key
     * (VoiceService::apiKey, TTS_API_KEY). Not kept: HUB_GIT_TOKEN (the agent-home sync runs on the host), STT_API_KEY (the
     * browser handler transcribes on the host), AICLI_RELAY_PAIRING and the Relay HTTP tokens (the host server uses them).
     */
    public const VIEW_INTERNAL_KEYS = ['TTS_API_KEY'];
    public const VIEW_INTERNAL_PREFIXES = ['AICLI_RELAY_PEER_'];

    /** Does the filtered vault copy keep this plugin key? */
    public static function viewKeepsInternalKey(string $key): bool
    {
        if (in_array($key, self::VIEW_INTERNAL_KEYS, true)) return true;
        foreach (self::VIEW_INTERNAL_PREFIXES as $p) if (strpos($key, $p) === 0) return true;
        return false;
    }

    /** The folder (in the view folder) that holds the filtered secret copies of one workspace before a start. '' for a bad id. */
    public static function secretCopyDir(string $id): string
    {
        return preg_match('/^[A-Za-z0-9_-]{1,64}$/D', $id) === 1 ? RunUserService::viewDir() . '/' . $id . '.secrets' : '';
    }

    /**
     * R7: add the read-only binds of the filtered copies to a plan: the vault file, the workspace secret folder and the folder of
     * the general variable files (I1). The binds are ALWAYS made (I4), also when the real file or folder is missing: the host
     * makes an empty one before the view starts, so a file that appears later cannot show through. The plan also holds
     * `secretCopies` (what to write before the view starts) and `hide`: the folder of the copies, which the view covers with an
     * empty read-only tmpfs AFTER the sources are bound (C1, C2). Run scripts of other workspaces and the restricted-run
     * private folder are masked (C3). A plan with a bad workspace id gets an error: the start fails closed.
     * @param array<string,mixed> $plan
     * @param list<string> $allow
     * @return array<string,mixed>
     */
    public static function addSecretBinds(array $plan, string $id, string $folder, string $agentId, array $allow, array $ownAllow = []): array
    {
        $dir = self::secretCopyDir($id);
        if ($dir === '' || self::badChars($dir)) {
            $plan['errors'][] = 'the protection for shared secrets needs a valid workspace id';
            return $plan;
        }
        $vault = SecretService::getAgentSecretsPath();
        $wsDir = SecretService::getWorkspaceSecretsDir();
        $envsDir = dirname(EnvService::getAgentEnvPath($agentId));
        foreach ([$vault, $wsDir, $envsDir] as $target) {
            if (self::badChars($target)) { $plan['errors'][] = 'a secret path is not safe to bind: ' . $target; return $plan; }
        }
        $plan['secretCopies'] = [
            'id' => $id, 'dir' => $dir, 'allow' => $allow, 'ownAllow' => $ownAllow, 'vault' => $vault, 'folder' => $folder, 'agentId' => $agentId,
            'wsFile' => SecretService::getWorkspaceSecretsPath($folder, $agentId), 'wsDir' => $wsDir, 'envsDir' => $envsDir,
            'agentEnv' => EnvService::getAgentEnvPath($agentId), 'wsEnv' => EnvService::getWorkspaceEnvPath($folder, $agentId),
            'agentSeed' => EnvService::getSeededSidecarPath($agentId),
        ];
        $item = static fn(string $path, string $rel): array => ['path' => $path, 'mode' => 'ro', 'source' => 'system', 'from' => $dir . '/' . $rel,
            'origin' => 'secretCopy', 'copyRel' => $rel, 'apply' => true];
        $plan['binds'][] = $item($vault, 'secrets.cfg');
        $plan['binds'][] = $item($wsDir, 'secrets');
        $plan['binds'][] = $item($envsDir, 'envs');
        $viewDir = RunUserService::viewDir();
        if (!self::badChars($viewDir)) $plan['hide'] = array_values(array_unique(array_merge((array)($plan['hide'] ?? []), [$viewDir])));
        $soft = [];
        foreach (self::otherRunScripts($id) as $p) $soft[] = $p;
        $private = rtrim(SecretPaths::stateRoot(), '/') . '/run-private';
        if (is_dir($private) && !is_link($private) && !self::badChars($private)) $soft[] = $private;
        // #1171: a copy of a damaged vault holds every value. Copies from before the fix lay next to the vault: move them
        // into the root-only damaged-copy folder, and mask that whole folder (a folder mask survives a file rename inside).
        $damaged = SecretService::damagedCopyDir();
        if (!self::badChars($damaged)) {
            foreach (glob($vault . '.corrupt-*') ?: [] as $old) {
                if (is_link($old) || !is_file($old)) continue;
                if (!is_dir($damaged)) @mkdir($damaged, 0700, true);
                @chmod($damaged, 0700);
                $to = $damaged . '/' . basename($old);
                if (!file_exists($to) && @rename($old, $to)) @chmod($to, 0600);
            }
            $soft[] = $damaged;
        }
        $plan['softMasks'] = array_values(array_unique(array_merge((array)($plan['softMasks'] ?? []), $soft)));
        return $plan;
    }

    /**
     * C3: the run scripts of the OTHER workspaces (`<state>/work/<user>/aicli-run-<id>.sh`). Each holds `export NAME='value'`
     * lines for the whole session. The view masks every one but its own. A link is left out.
     * @return list<string>
     */
    public static function otherRunScripts(string $ownId): array
    {
        $users = ['root'];
        try {
            $u = (string)(ConfigService::getConfig()['user'] ?? 'root');
            if ($u !== '' && preg_match('/^[A-Za-z0-9._-]{1,32}$/D', $u) === 1) $users[] = $u;
        } catch (\Throwable $e) { /* root only */ }
        $out = [];
        foreach (array_unique($users) as $user) {
            $work = UtilityService::getWorkDir($user);
            foreach (glob($work . '/aicli-run-*.sh') ?: [] as $f) {
                if (basename($f) === 'aicli-run-' . $ownId . '.sh' || is_link($f) || !is_file($f) || self::badChars($f)) continue;
                $out[] = $f;
            }
        }
        return $out;
    }

    /**
     * The real targets of the binds must exist before the view starts, so a file that appears later cannot show through (I4).
     * Host side. A missing file gets an empty private one; a missing folder is made. A link, or the wrong kind of entry, stops
     * the start. Returns an error word or null.
     * @param array<string,mixed> $copies
     */
    public static function prepareSecretTargets(array $copies): ?string
    {
        $vault = (string)($copies['vault'] ?? '');
        if ($vault === '' || is_link($vault) || (file_exists($vault) && !is_file($vault))) return 'secret_target_vault';
        if (!file_exists($vault)) {
            $d = dirname($vault);
            if (is_link($d) || (!is_dir($d) && !@mkdir($d, 0755, true) && !is_dir($d))) return 'secret_target_vault';
            $h = @fopen($vault, 'xb');
            if ($h === false && !is_file($vault)) return 'secret_target_vault';
            if (is_resource($h)) { fclose($h); @chmod($vault, 0600); }
        }
        foreach (['wsDir' => 0700, 'envsDir' => 0755] as $key => $mode) {
            $p = (string)($copies[$key] ?? '');
            if ($p === '' || is_link($p) || (file_exists($p) && !is_dir($p))) return 'secret_target_folder';
            if (!is_dir($p)) {
                $parent = dirname($p);
                if (is_link($parent) || (!is_dir($parent) && !@mkdir($parent, 0755, true) && !is_dir($parent))) return 'secret_target_folder';
                if (!@mkdir($p, $mode) && !is_dir($p)) return 'secret_target_folder';
            }
        }
        return null;
    }

    /**
     * Remove a folder tree without ever following a link: a link is unlinked, a folder is emptied and removed. Returns true
     * when nothing is left.
     */
    public static function removeTreeNoFollow(string $path): bool
    {
        if (is_link($path)) return @unlink($path);
        if (!file_exists($path)) return true;
        if (!is_dir($path)) return @unlink($path);
        foreach (scandir($path) ?: [] as $name) {
            if ($name === '.' || $name === '..') continue;
            self::removeTreeNoFollow($path . '/' . $name);
        }
        return @rmdir($path);
    }

    /**
     * #1323: make a fresh folder with only this workspace's secret request key, for a bind over the host key folder. Older
     * folders of the same workspace are removed first. Null when the key or the folder cannot be made (the start stops).
     * @return array<string,mixed>|null the bind item
     */
    public static function prepareRequestKeyBind(string $id): ?array
    {
        if (preg_match('/^[A-Za-z0-9_-]{1,64}$/D', $id) !== 1) return null;
        $key = SecretRequestService::requestKey($id, true);
        $hostDir = SecretRequestService::requestKeyDir();
        $viewDir = RunUserService::viewDir();
        if ($key === null || self::badChars($hostDir) || self::badChars($viewDir) || !is_dir($hostDir) || is_link($hostDir)) return null;
        if (is_link($viewDir) || (!is_dir($viewDir) && !@mkdir($viewDir, 0700, true) && !is_dir($viewDir))) return null;
        foreach (glob($viewDir . '/' . $id . '.reqkey.*') ?: [] as $old) {
            if (is_link($old)) { @unlink($old); continue; }
            if (is_dir($old)) self::removeTreeNoFollow($old);
        }
        $dir = $viewDir . '/' . $id . '.reqkey.' . bin2hex(random_bytes(8));
        $old = umask(0077);
        try {
            if (!@mkdir($dir, 0700)) return null;
            $h = @fopen($dir . '/' . $id . '.key', 'xb');
            if ($h === false) { self::removeTreeNoFollow($dir); return null; }
            $ok = fwrite($h, $key) === 32;
            fclose($h);
        } finally { umask($old); }
        if (!$ok) { self::removeTreeNoFollow($dir); return null; }
        return ['path' => $hostDir, 'mode' => 'ro', 'source' => 'system', 'from' => $dir, 'origin' => 'requestKey', 'apply' => true];
    }
    /**
     * R7, C1: write the filtered copies on the host, root only, into a FRESH folder with a random name that this call makes
     * (mode 0700, owner and kind checked with lstat). Each file is created with `x` (O_EXCL), so a link that somebody planted can
     * never be followed. Old folders of this workspace are removed first, without following a link. The vault copy holds the
     * allowed names and the plugin keys that the tools in the view read (viewKeepsInternalKey; never HUB_GIT_TOKEN). The folder
     * copy holds only the own file of the workspace, filtered. The variables folder holds only the own two files of the
     * workspace (and the seed list of the agent), with every secret-looking variable removed, compared with the FULL vault (I1).
     * @param array<string,mixed> $copies the `secretCopies` of a plan
     * @return array{error:?string,dir:string,dropped:list<string>} the folder that holds the copies
     */
    public static function makeSecretCopies(array $copies): array
    {
        $fail = static fn(string $why): array => ['error' => $why, 'dir' => '', 'dropped' => []];
        $id = (string)($copies['id'] ?? '');
        $nominal = self::secretCopyDir($id);
        if ($nominal === '' || self::badChars($nominal)) return $fail('secret_copy_dir');
        $parent = dirname($nominal);
        if (is_link($parent) || (!is_dir($parent) && !@mkdir($parent, 0700, true) && !is_dir($parent))) return $fail('secret_copy_dir');
        self::removeSecretCopies($id);
        $dir = $nominal . '.' . bin2hex(random_bytes(8));
        if (!@mkdir($dir, 0700)) return $fail('secret_copy_dir');
        $st = @lstat($dir);
        if ($st === false || ($st['mode'] & 0170000) !== 0040000 || (int)$st["uid"] !== (function_exists("posix_geteuid") ? (int)posix_geteuid() : (int)getmyuid()) || ($st['mode'] & 0077) !== 0) {
            self::removeTreeNoFollow($dir);
            return $fail('secret_copy_dir');
        }
        $allow = array_values(array_filter((array)($copies['allow'] ?? []), 'is_string'));
        $ownAllow = array_values(array_filter((array)($copies['ownAllow'] ?? []), 'is_string'));
        $write = static function (string $file, string $body): bool {
            $old = umask(0077);
            try { $h = @fopen($file, 'xb'); } finally { umask($old); }
            if ($h === false) return false;
            $ok = fwrite($h, $body) === strlen($body);
            fclose($h);
            $s = @lstat($file);
            if ($s === false || ($s['mode'] & 0170000) !== 0100000) return false;
            @chmod($file, 0600);
            return $ok;
        };
        $mk = static function (string $sub): bool { return @mkdir($sub, 0700) && !is_link($sub); };
        $ini = static function (array $map) {
            $text = ValidationService::buildIni($map);
            return $text === false ? null : $text;
        };

        // The vault file.
        $vaultCopy = [];
        foreach (SecretService::getAgentSecrets() as $k => $v) {
            $k = (string)$k;
            if (SecretService::isInternalKey($k)) {
                if (self::viewKeepsInternalKey($k)) $vaultCopy[$k] = (string)$v;
            } elseif (in_array($k, $allow, true)) {
                $vaultCopy[$k] = (string)$v;
            }
        }
        $text = $ini($vaultCopy);
        if ($text === null || !$write($dir . '/secrets.cfg', $text)) { self::removeTreeNoFollow($dir); return $fail('secret_copy_vault'); }

        // The workspace secret folder: the own file only.
        if (!$mk($dir . '/secrets')) { self::removeTreeNoFollow($dir); return $fail('secret_copy_folder'); }
        $folder = (string)($copies['folder'] ?? '');
        $agent = (string)($copies['agentId'] ?? '');
        if ($folder !== '' && $agent !== '') {
            $wsCopy = [];
            foreach (SecretService::getWorkspaceSecrets($folder, $agent) as $k => $v) {
                $k = (string)$k;
                if (!SecretService::isInternalKey($k) && (in_array($k, $allow, true) || in_array($k, $ownAllow, true))) $wsCopy[$k] = (string)$v;
            }
            $text = $ini($wsCopy);
            if ($text === null || !$write($dir . '/secrets/' . basename((string)($copies['wsFile'] ?? 'ws.cfg')), $text)) {
                self::removeTreeNoFollow($dir);
                return $fail('secret_copy_folder');
            }
        }

        // The general variable files of the workspace: filtered with the full vault values (computed here, on the host).
        if (!$mk($dir . '/envs')) { self::removeTreeNoFollow($dir); return $fail('secret_copy_envs'); }
        $known = SecretGuardService::vaultValueSet($folder !== '' ? $folder : null, $agent);
        $dropped = [];
        foreach (['agentEnv', 'wsEnv'] as $key) {
            $src = (string)($copies[$key] ?? '');
            if ($src === '' || !is_file($src) || is_link($src)) continue;
            $map = json_decode((string)@file_get_contents($src), true);
            if (!is_array($map)) $map = [];
            $kept = SecretGuardService::filterGeneralVars($map, $allow, $known);
            foreach (array_diff_key($map, $kept) as $k => $_) $dropped[] = (string)$k;
            $json = json_encode((object)$kept, JSON_UNESCAPED_SLASHES);
            if (!is_string($json) || !$write($dir . '/envs/' . basename($src), $json)) { self::removeTreeNoFollow($dir); return $fail('secret_copy_envs'); }
        }
        $seed = (string)($copies['agentSeed'] ?? '');
        if ($seed !== '' && is_file($seed) && !is_link($seed)) {
            $body = (string)@file_get_contents($seed);
            if (!$write($dir . '/envs/' . basename($seed), $body)) { self::removeTreeNoFollow($dir); return $fail('secret_copy_envs'); }
        }
        return ['error' => null, 'dir' => $dir, 'dropped' => array_values(array_unique($dropped))];
    }

    /**
     * Remove the secret copies of a workspace (a close and a new start): every `<id>.secrets*` entry of the view folder,
     * without following a link. Best effort.
     */
    private static function removeSecretCopies(string $id): void
    {
        $nominal = self::secretCopyDir($id);
        if ($nominal === '') return;
        foreach (glob($nominal . '*') ?: [] as $entry) self::removeTreeNoFollow($entry);
        // A planted link with the nominal name is not found by a glob when it is dangling.
        if (is_link($nominal)) @unlink($nominal);
    }

    /**
     * The list for the spawn reply: view.bound. Every wanted path, with its mode and its source.
     * @param array<string,mixed> $plan
     * @return list<array{path:string,mode:string,source:string}>
     */
    public static function bound(array $plan): array
    {
        $out = [];
        foreach ((array)($plan['binds'] ?? []) as $b) $out[] = ['path' => (string)$b['path'], 'mode' => (string)$b['mode'], 'source' => (string)$b['source']];
        return $out;
    }

    // ------------------------------------------------------------------
    // The command (only TerminalService runs it)
    // ------------------------------------------------------------------

    public static function nsFile(string $id): string
    {
        return preg_match('/^[A-Za-z0-9_-]{1,64}$/D', $id) === 1 ? RunUserService::viewDir() . '/' . $id . '.gview' : '';
    }

    /**
     * #1130 (HELPER_SECRET_GUARD.md I5): the PID-namespace file of a workspace's view. The host-side `unshare --pid=<file>` binds
     * the new PID namespace onto it, so the host can find the processes of the view by the inode of this file. It sits beside
     * the mount-space file and follows the same rules (root only, made in prepare(), removed in release()).
     */
    public static function pidNsFile(string $id): string
    {
        return preg_match('/^[A-Za-z0-9_-]{1,64}$/D', $id) === 1 ? RunUserService::viewDir() . '/' . $id . '.gpid' : '';
    }

    /**
     * #1202: the file where the init script of the space writes one line with the reason before it exits. It sits in the tmux folder
     * of the workspace (`<tmux root>/s-<id>/view-init.exit`): the view binds that folder read-write, and the host can read it.
     * The folder is removed when the workspace closes. '' for a bad id.
     */
    public static function initExitFile(string $id): string
    {
        return preg_match('/^[A-Za-z0-9_-]{1,64}$/D', $id) === 1 ? ProcessManager::tmuxRoot() . '/s-' . $id . '/view-init.exit' : '';
    }

    /**
     * #1202: the last line of the init exit file (at most 300 printable characters; the file is written inside the view, so it is
     * data, never an instruction). '' when there is no file or no line.
     */
    /** @var callable|null test seam (PHPUnit only): fn(string $file): void runs between the lstat and the open of readInitExit() (a swap by a helper). */
    public static $afterLstatForTests = null;

    public static function readInitExit(string $id): string
    {
        $f = self::initExitFile($id);
        if ($f === '') return '';
        // The file is written inside the view, so a helper may replace it by a link or a FIFO. Only a regular file is opened, and the
        // open handle must be the very file that lstat saw (fstat compared with lstat): a swap between the check and the open fails.
        $lst = @lstat($f);
        if (!is_array($lst) || ((int)$lst['mode'] & 0170000) !== 0100000) return '';
        if (defined('AICLI_TEST_TMP') && is_callable(self::$afterLstatForTests)) (self::$afterLstatForTests)($f);
        // 'n' = O_NONBLOCK: a FIFO that a helper swapped in after the lstat must not block this open for ever (a read-only open of a FIFO
        // waits for a writer, and PHP's time limit does not count blocked time). The fstat check below then refuses it.
        $h = @fopen($f, 'rbn');
        if (!is_resource($h)) return '';
        $fst = @fstat($h);
        if (!is_array($fst) || (int)$fst['ino'] !== (int)$lst['ino'] || (int)$fst['dev'] !== (int)$lst['dev'] || ((int)$fst['mode'] & 0170000) !== 0100000) { fclose($h); return ''; }
        $size = (int)$fst['size'];
        if ($size > 2000) fseek($h, $size - 2000);
        $raw = (string)stream_get_contents($h, 2000);
        fclose($h);
        $lines = array_values(array_filter(array_map('trim', explode("\n", $raw)), static fn(string $l): bool => $l !== ''));
        if ($lines === []) return '';
        $last = (string)end($lines);
        $last = (string)preg_replace('/[^\x20-\x7E]/', '?', $last);
        return substr($last, 0, 300);
    }

    /** @var list<string>|null test seam: the ttyd sockets that exist (null: read /var/run) */
    public static ?array $ttydSocketsForTests = null;

    /**
     * #1130: the web-terminal sockets of the OTHER workspaces that still sit directly at `/var/run/aicliterm-<id>.sock` (a ttyd
     * process from before the socket folder; a link to the folder is not listed, the folder is covered instead).
     * @return list<string>
     */
    public static function otherTtydSockets(string $id): array
    {
        $all = (defined('AICLI_TEST_TMP') && self::$ttydSocketsForTests !== null) ? self::$ttydSocketsForTests : (glob('/var/run/aicliterm-*.sock') ?: []);
        $own = '/var/run/aicliterm-' . $id . '.sock';
        $out = [];
        foreach ($all as $s) {
            if ($s !== $own && !is_link($s) && preg_match('#^/var/run/aicliterm-[A-Za-z0-9_-]{1,64}\.sock$#D', $s) === 1) $out[] = $s;
        }
        return $out;
    }

    /**
     * #1130: true while the PID space of this workspace's view still has its init process (pid 1 of that space). A view whose
     * space is alive must not be released or remade: its processes would read as gone.
     */
    public static function pidSpaceAlive(string $id): bool
    {
        $f = self::pidNsFile($id);
        if ($f === '' || !is_file($f) || is_link($f)) return false;
        return ProcessManager::hostPidInPidNamespace($f, 1, null, RunUserService::procRoot()) !== null;
    }

    /** @var callable|null test seam (PHPUnit only): fn(int $hostPid): void replaces the kill of pid 1 of a space. Without it a test never kills. */
    public static $spaceKillerForTests = null;

    /**
     * #1130: end the PID space of a view: SIGKILL its pid 1 (the kernel then ends every process of the space) and wait until it is
     * gone. Returns true when no space is left. Used when the space lives but its tmux session is gone, and before the pid file is
     * removed (the file is never removed while the space is alive). #1202: $reason says why, and is logged at WARN.
     */
    public static function endSpace(string $id, int $waitMs = 5000, string $reason = 'no reason given'): bool
    {
        $f = self::pidNsFile($id);
        if ($f === '' || !is_file($f)) return true;
        $proc = RunUserService::procRoot();
        $init = ProcessManager::hostPidInPidNamespace($f, 1, null, $proc);
        if ($init === null) return true;
        // #1202: a space that ended with no trace cost a helper its life. Every kill of a live space is logged with its reason, and
        // with the last line that the init script of the space wrote before it (if it did). The line is read AFTER the kill: a read of a
        // file that a helper controls must never be able to keep the space alive.
        if (defined('AICLI_TEST_TMP')) {
            if (!is_callable(self::$spaceKillerForTests)) return false;
            (self::$spaceKillerForTests)($init);
        } elseif (function_exists('posix_kill')) {
            @posix_kill($init, defined('SIGKILL') ? SIGKILL : 9);
        }
        $ended = false;
        $until = microtime(true) + max(0, $waitMs) / 1000;
        do {
            ProcessManager::flushNsPidCache();
            if (ProcessManager::hostPidInPidNamespace($f, 1, null, $proc) === null) { $ended = true; break; }
            usleep(defined('AICLI_TEST_TMP') ? 1000 : 100000);
        } while (microtime(true) < $until);
        $last = self::readInitExit($id);
        LogService::log("Ended the private process space of $id: $reason" . ($last !== '' ? ' (last line of its init script: ' . $last . ')' : '') . ($ended ? '' : ' (the init process did not go away within ' . $waitMs . ' ms)'), LogService::LOG_WARN, 'ShfsView');
        return $ended;
    }

    /** Remove the mount-space file and the PID-namespace file of a workspace (at a new start and at close). Best effort. */
    public static function release(string $id, string $reason = 'the workspace was closed'): void
    {
        self::holdUnknownCron();
        // HELPER_SECRET_GUARD.md R7: the filtered secret copies go when the view is released.
        self::removeSecretCopies($id);
        // #1323: the folder with the own request key goes too.
        if (preg_match('/^[A-Za-z0-9_-]{1,64}$/D', $id) === 1) {
            foreach (glob(RunUserService::viewDir() . '/' . $id . '.reqkey.*') ?: [] as $k) { if (is_link($k)) @unlink($k); elseif (is_dir($k)) self::removeTreeNoFollow($k); }
        }
        // #1130: the pid file is never removed while its space is alive: the space is ended first, and if that fails the files stay.
        $spaceEnded = self::endSpace($id, 5000, $reason);
        foreach ([self::nsFile($id), self::pidNsFile($id)] as $f) {
            if (!$spaceEnded) continue;
            if ($f === '' || (!file_exists($f) && !is_link($f))) continue;
            if (!defined('AICLI_TEST_TMP')) {
                $proc = @proc_open(['/bin/umount', '--', $f], [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
                if (is_resource($proc)) proc_close($proc);
            }
            if (is_file($f) && !is_link($f)) @unlink($f);
        }
    }

    /** #1009: best effort, never throws. Under test it runs only when a test redirected the flash folder. */
    private static function holdUnknownCron(): void
    {
        if (defined('AICLI_TEST_TMP') && getenv('AICLI_FLASH_ROOT') === false) return;
        try {
            self::quarantineUnknownCronFiles(null, static function (string $m): void {
                if (function_exists('aicli_log')) aicli_log($m, defined('AICLI_LOG_WARN') ? AICLI_LOG_WARN : 1, 'ShfsView');
            });
        } catch (\Throwable $e) { /* best effort */ }
    }

    /**
     * #1009: best effort, never throws. Before a view starts, on the host (outside any view), move the plugin's writable
     * flash state into the data folder, so that the read-write bind of that folder has a folder to bind and the tools in the
     * view find their files. A move is safe to repeat (SecretPaths::migrateFlashData).
     */
    private static function migrateFlashData(): void
    {
        try {
            SecretPaths::migrateFlashData(static function (string $m): void {
                if (function_exists('aicli_log')) aicli_log($m, defined('AICLI_LOG_INFO') ? AICLI_LOG_INFO : 2, 'ShfsView');
            });
        } catch (\Throwable $e) { /* best effort */ }
    }

    /**
     * Make an empty root-only file for `unshare --mount=<file>`. Returns the file, or '' on a fault.
     * #1130: with $pidNs the empty root-only file for `unshare --pid=<file>` is made too (a fault returns '').
     */
    public static function prepare(string $id, ?array $mark = null, bool $pidNs = false): string
    {
        self::holdUnknownCron();
        self::migrateFlashData();
        // #1009: a workspace that has a parent and runs in a view is a helper for good. The mark is written here, on the host,
        // before the view starts, with the plan inputs of the store as they are at this first start. It is never lowered
        // except by a person (GuardRecordStore::clearHelper). Inside a view the guard folder is read-only and the write fails.
        if ($mark !== null) {
            try { GuardRecordStore::markHelper($id, isset($mark['plan']) && is_array($mark['plan']) ? $mark['plan'] : null); } catch (\Throwable $e) { /* best effort */ }
        }
        $f = self::nsFile($id);
        if ($f === '') return '';
        // #1130: never release or remake a view whose process space is alive (the caller must keep that view). Fail closed.
        if (self::pidSpaceAlive($id)) return '';
        $dir = dirname($f);
        if (is_link($dir) || (!is_dir($dir) && !@mkdir($dir, 0700, true))) return '';
        self::release($id, 'a new start of the workspace');
        $old = umask(0077);
        try { $h = @fopen($f, 'x'); } finally { umask($old); }
        if ($h === false) return '';
        fclose($h);
        if ($pidNs) {
            $p = self::pidNsFile($id);
            if ($p === '') { self::release($id, 'the start could not make its files'); return ''; }
            $old = umask(0077);
            try { $h = @fopen($p, 'x'); } finally { umask($old); }
            if ($h === false) { self::release($id, 'the start could not make its files'); return ''; }
            fclose($h);
        }
        return $f;
    }

    /**
     * Wrap the ensure-session command so that it runs in the hidden view. Returns [command, error]. The command is '' on a fault
     * and the start fails closed.
     * @param array<string,mixed> $plan
     * @param list<string> $hide folders that get an empty tmpfs (ssh keys)
     * @param array{ssh?:bool,caps?:bool,pidns?:bool} $flags #1130: pidns = a separate process list (off by default here; TerminalService passes the setting). R18: which protections of the view apply. ssh = hide the ssh keys, caps = drop
     *        the admin powers (setpriv) and keep the system folders read-only (#998, systemBinds()). Both default to on. The docker check is a launch switch of aicli-shell.sh, not of this script.
     * @return array{0:string,1:string}
     */
    public static function wrapCommand(string $activeSrc, string $id, string $ensureCmd, array $plan, array $hide, array $flags = []): array
    {
        $hideSsh = ($flags['ssh'] ?? true) !== false;
        $dropCaps = ($flags['caps'] ?? true) !== false;
        if (!empty($plan['errors'])) return ['', (string)$plan['errors'][0]];
        $unshare = RunUserService::runtimeToolPath('unshare');
        $setpriv = RunUserService::runtimeToolPath('setpriv');
        if ($unshare === '') return ['', 'tool_missing:unshare'];
        if ($dropCaps && $setpriv === '') return ['', 'tool_missing:setpriv'];
        $script = $activeSrc . '/scripts/guard/aicli-guard-view.sh';
        // #1130: the separate process list. Off (the default of this method) = the command of before this fix, exactly.
        $pidNs = !empty($flags['pidns']);
        $ns = self::prepare($id, !empty($flags['helper']) ? ['plan' => $flags['plan'] ?? null] : null, $pidNs);
        if ($ns === '') return ['', 'namespace_file'];
        // R7: the filtered secret copies are written after prepare() (which removes the old ones) and before the view starts.
        // A copy that cannot be written stops the start (fail closed).
        $secretDir = '';
        if (!empty($plan['secretCopies'])) {
            $targetFault = self::prepareSecretTargets((array)$plan['secretCopies']);
            if ($targetFault !== null) return ['', $targetFault];
            $made = self::makeSecretCopies((array)$plan['secretCopies']);
            if ($made['error'] !== null) { self::removeSecretCopies($id); return ['', (string)$made['error']]; }
            $secretDir = $made['dir'];
            // The names of the dropped general variables are logged once for each launch (names only).
            if ($made['dropped'] !== []) {
                try { LogService::log('Launch env: dropped the variables ' . implode(', ', $made['dropped']) . " for helper $id (they look like secrets; HELPER_SECRET_GUARD)", LogService::LOG_INFO, 'ShfsView'); } catch (\Throwable $e) { /* best effort */ }
            }
            // The binds point at the folder that was just made (a random name), never at a path that somebody could have planted.
            foreach ($plan['binds'] as &$pb) {
                if (($pb['origin'] ?? '') === 'secretCopy') $pb['from'] = $secretDir . '/' . (string)$pb['copyRel'];
            }
            unset($pb);
        }
        // #1323: every view gets its own secret request key, and only that one: a fresh folder with the own key is bound over
        // the host key folder, the folder of the per-view copies is hidden, and the view loses the powers to undo a bind.
        $keyBind = self::prepareRequestKeyBind($id);
        if ($keyBind === null) return ['', 'request_key'];
        $plan['binds'][] = $keyBind;
        $viewDirForKeys = RunUserService::viewDir();
        if (!self::badChars($viewDirForKeys)) $plan['hide'] = array_values(array_unique(array_merge((array)($plan['hide'] ?? []), [$viewDirForKeys])));
        $args = '';
        // A plan with no guarded root to cover (the share view is off) still binds the system folders and the secret copies.
        // The flag is only for a plan that was made with the share view off (I7): a share view with no root still fails.
        if (empty($plan['covers']) && array_key_exists('shareView', $plan) && !$plan['shareView']) $args .= ' --allow-no-cover';
        foreach ((array)$plan['covers'] as $c) $args .= ' --cover=' . escapeshellarg((string)$c);
        // #998: with "Drop admin powers" on, the system folders are bound read-only too (systemBinds()).
        // #1009: the plugin flash folder (read-only top, read-write data/ and the agent folders) is bound whenever the view
        // is on, with or without "Drop admin powers".
        $binds = self::orderBinds((array)$plan['binds'], self::systemBinds(null, null, $dropCaps));
        foreach ($binds as $b) {
            if (empty($b['apply'])) continue;
            $args .= ' --bind=' . escapeshellarg($b['mode'] . '|' . $b['from'] . '|' . $b['path']);
        }
        foreach ($hideSsh ? $hide : [] as $h) {
            if (!self::badChars($h)) $args .= ' --hide=' . escapeshellarg($h);
        }
        // C1, C2: the folder of the secret copies is covered with an empty read-only tmpfs after the sources are bound. This
        // does not depend on the ssh switch.
        foreach ((array)($plan['hide'] ?? []) as $h) {
            if (!self::badChars((string)$h)) $args .= ' --hide=' . escapeshellarg((string)$h);
        }
        // C3: other workspaces' run scripts and the restricted-run private folder. A path that is gone at mount time is skipped.
        foreach ((array)($plan['softMasks'] ?? []) as $mask) {
            if (!self::badChars((string)$mask)) $args .= ' --mask-soft=' . escapeshellarg((string)$mask);
        }
        foreach ((array)($plan['masks'] ?? []) as $mask) {
            if (!self::badChars((string)$mask)) $args .= ' --mask=' . escapeshellarg((string)$mask);
        }
        // #1130: a tmux server of another workspace runs `run-shell` as root, in its own process space or on the host. Its socket is
        // a door out of this view, so the folder of all tmux sockets is covered with an empty read-only tmpfs and only the
        // folder of this workspace is bound back. (An agent tool that needs the session of ANOTHER workspace cannot reach it
        // from inside the view; see the spec.)
        if ($pidNs) {
            $tmuxRoot = ProcessManager::tmuxRoot();
            $ownTmux = $tmuxRoot . '/s-' . $id;
            if (!self::badChars($tmuxRoot) && is_dir($tmuxRoot) && !is_link($tmuxRoot)) {
                if (!is_dir($ownTmux) && !is_link($ownTmux)) { $old = umask(0077); @mkdir($ownTmux, 0700); umask($old); }
                if (is_dir($ownTmux) && !is_link($ownTmux)) {
                    $args .= ' --cover=' . escapeshellarg($tmuxRoot) . ' --bind=' . escapeshellarg('rw|' . $ownTmux . '|' . $ownTmux);
                }
            }
            // The web terminal (ttyd) socket of another workspace gives a shell in that workspace's session. The real sockets live
            // in one plugin folder, and the whole folder is covered with an empty tmpfs: a view reaches no ttyd socket, also one that
            // a workspace makes later. (The link `/var/run/aicliterm-<id>.sock` is left; its target is hidden.)
            $ttydDir = ProcessManager::ttydSocketDir();
            if (ProcessManager::ensureTtydSocketDir() && !self::badChars($ttydDir)) $args .= ' --cover=' . escapeshellarg($ttydDir);
            // An older ttyd process (started before this release) still listens on `/var/run/aicliterm-<id>.sock` itself. Those
            // real sockets are masked as before; they go away when that terminal restarts.
            foreach (self::otherTtydSockets($id) as $sock) {
                if (!self::badChars($sock)) $args .= ' --mask-soft=' . escapeshellarg($sock);
            }
        }
        // The agent must not remove a credential mask or bypass its mode-000 target, even when the person has
        // turned off the broader "Drop admin powers" protection for the share view.
        // R8: the same four powers go for the secret copies.
        // #1323: the request key bind follows the person's "Drop admin powers" choice like the share binds: with it off, the
        // agent may undo binds (a person's choice to trust the helper).
        $drop = $dropCaps ? self::DROP_CAPS : ((!empty($plan['masks']) || !empty($plan['secretCopies'])) ? ['sys_admin', 'sys_ptrace', 'dac_override', 'dac_read_search'] : []);
        // #1130: with a separate process list the agent must not keep sys_admin (it could umount its own /proc and get the host
        // list back) or sys_ptrace, whatever "Drop admin powers" says. This only makes the view stricter.
        if ($pidNs) $drop = array_values(array_unique(array_merge($drop, ['sys_admin', 'sys_ptrace'])));
        if ($drop !== [] && $setpriv === '') return ['', 'tool_missing:setpriv'];
        $dropArg = implode(',', array_map(static fn(string $c): string => '-' . $c, $drop));
        $caps = $drop !== [] ? ' --setpriv=' . escapeshellarg($setpriv) . ' --drop-caps=' . escapeshellarg($dropArg) : '';
        if (!$pidNs) {
            $cmd = escapeshellarg($unshare) . ' --mount=' . escapeshellarg($ns) . ' /bin/bash ' . escapeshellarg($script) . $args . $caps
                . ' -- /bin/bash -c ' . escapeshellarg($ensureCmd);
            return [$cmd, ''];
        }
        // #1130 (HELPER_SECRET_GUARD.md I5): ONE host-side unshare makes the mount space and the PID space, so the host sees
        // both files. The guard script is PID 1 and ends with exec of the init script. aicli-view-start.sh waits for the exit
        // code of the ensure command (the init script writes it to a fifo) and returns, because unshare itself waits for PID 1.
        $pidFile = self::pidNsFile($id);
        if ($pidFile === '') return ['', 'namespace_file'];
        $start = $activeSrc . '/scripts/guard/aicli-view-start.sh';
        $init = $activeSrc . '/scripts/guard/aicli-view-init.sh';
        $deadline = max(5, (int)TerminalService::ENSURE_TIMEOUT_SECONDS - 10);
        // #1202: the init script writes its exit reason here (the own tmux folder is bound read-write above). A stale line of an earlier
        // space is removed first, so the host never reads an old reason for a new space.
        $exitFile = self::initExitFile($id);
        if ($exitFile !== '' && is_file($exitFile) && !is_link($exitFile)) @unlink($exitFile);
        $cmd = '/bin/bash ' . escapeshellarg($start) . ' --deadline=' . $deadline . ($exitFile !== '' ? ' --exit-file=' . escapeshellarg($exitFile) : '') . ' -- '
            . escapeshellarg($unshare) . ' --mount=' . escapeshellarg($ns) . ' --pid=' . escapeshellarg($pidFile)
            . ' --fork --kill-child --mount-proc=/proc /bin/bash ' . escapeshellarg($script) . $args . $caps
            . ' --init=' . escapeshellarg($init) . ' -- /bin/bash -c ' . escapeshellarg($ensureCmd);
        return [$cmd, ''];
    }

    /**
     * #998: the read-only system binds of the view. #1009: the plugin's flash folder is bound read-only, and only its data
     * sub-folder is bound back read-write. Each one binds a path onto itself (source 'system'). A path that does not exist
     * is left out. A link is left out (a bind follows it).
     * The flash binds (the read-only top, the read-write data folder and the read-write agent folders) apply whenever the view
     * is on. The four system folders apply with "Drop admin powers" (`$withSystem`).
     * @param callable|null $exists fn(string $path): bool, a test seam
     * @return list<array<string,mixed>>
     */
    public static function systemBinds(?string $flashDir = null, ?callable $exists = null, bool $withSystem = true): array
    {
        if (self::$systemBindsForTests !== null && $flashDir === null) {
            return $withSystem ? self::$systemBindsForTests
                : array_values(array_filter(self::$systemBindsForTests, static fn(array $b): bool => !in_array((string)$b['path'], self::SYSTEM_RO, true)));
        }
        $exists = $exists ?? static fn(string $p): bool => file_exists($p) && !is_link($p);
        $flashDir = rtrim($flashDir ?? SecretPaths::flashRoot(), '/');
        $item = static fn(string $p, string $m): array => ['path' => $p, 'mode' => $m, 'source' => 'system', 'from' => $p, 'origin' => 'system', 'apply' => true];
        $out = [];
        $under = false;
        foreach (self::SYSTEM_RO as $p) {
            if (strncmp($flashDir . '/', $p . '/', strlen($p) + 1) === 0) $under = true;
            if ($withSystem && $exists($p)) $out[] = $item($p, 'ro');
        }
        if ($under && !self::badChars($flashDir) && $exists($flashDir)) {
            // Read-only on its own, so that the top folder is read-only even when /boot is not in the list.
            $out[] = $item($flashDir, 'ro');
            foreach (array_merge([SecretPaths::DATA_DIR], SecretPaths::RW_DIRS) as $sub) {
                $p = $flashDir . '/' . $sub;
                if (!self::badChars($p) && $exists($p)) $out[] = $item($p, 'rw');
            }
        }
        return $out;
    }

    /**
     * Join the binds of the plan and the system binds, in mount order: by depth, then by name. A path that the plan binds
     * already is not bound again by the system list. A deeper bind is mounted later, so a read-write workspace folder inside a
     * read-only system folder stays writable, and the read-write flash data folder stays writable inside the read-only flash folder.
     * @param list<array<string,mixed>> $planBinds
     * @param list<array<string,mixed>> $system
     * @return list<array<string,mixed>>
     */
    public static function orderBinds(array $planBinds, array $system): array
    {
        $seen = [];
        foreach ($planBinds as $b) $seen[(string)$b['path']] = true;
        $all = $planBinds;
        foreach ($system as $b) if (!isset($seen[(string)$b['path']])) $all[] = $b;
        $keyed = [];
        foreach ($all as $i => $b) $keyed[] = [substr_count((string)$b['path'], '/'), (string)$b['path'], $i, $b];
        usort($keyed, static fn(array $a, array $b): int => [$a[0], $a[1], $a[2]] <=> [$b[0], $b[1], $b[2]]);
        return array_map(static fn(array $k): array => $k[3], $keyed);
    }

    /** The folders whose ssh keys the view hides (root's and the overlay home's). @return list<string> */
    public static function sshHideFolders(string $username): array
    {
        $out = [];
        foreach (['/root/.ssh', UtilityService::getWorkDir($username) . '/home/.ssh'] as $d) {
            if (is_dir($d)) $out[] = $d;
        }
        return array_values(array_unique($out));
    }

    /**
     * The status text of the spawn reply: built, off_by_setting or failed:<reason>.
     * @param array<string,mixed>|null $started the result of the start
     */
    public static function statusText(bool $settingOn, ?array $started): string
    {
        if (!$settingOn) return 'off_by_setting';
        if ($started === null) return 'planned';
        if (!empty($started['ok'])) return (string)($started['viewStatus'] ?? 'built');
        $reason = (string)($started['viewReason'] ?? '');
        return $reason !== '' ? 'failed:' . $reason : 'failed:not_started';
    }
}
