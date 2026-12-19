<?php
declare(strict_types=1);

namespace AICliAgents\Services;

use AICliAgents\Services\Hub\GitHomeService;

/**
 * The changes in a workspace folder that are not committed yet, for the chat's Files tab
 * (WEB_CHAT_VIEW.md, "Changed files").
 *
 * Read only. The plugin runs as root and an agent can write the folder, so git is never trusted here:
 * - it runs with an argument array (no shell), a minimal environment (no GIT_* variable of the web request, no system
 *   or global config), the shared program-free pins of GitHomeService, `--no-textconv` and `--no-ext-diff`, and
 *   `safe.directory` for this one folder only;
 * - a repository whose own config or attributes name a filter, diff driver, fsmonitor, include or work tree is not
 *   read at all;
 * - git may not look above the workspace folder (GIT_CEILING_DIRECTORIES), and the top folder and the git folder must
 *   sit in the workspace folder, never on /mnt/user, /mnt/user0 or /mnt/remotes;
 * - it runs on the pool path, with a time limit and an output limit, and makes no Activity entry.
 */
final class WebChatChangesService
{
    public const MAX_FILES = 500;
    public const GIT_TIMEOUT_MS = 3000;
    public const LIST_BYTES = 262144;
    public const DIFF_BYTES = 65536;
    private const MAX_CONFIG_BYTES = 1048576;
    private const MAX_ATTRIBUTE_FILES = 500;
    public const TOO_LARGE_MESSAGE = 'This folder has too many files to check quickly, so the plugin does not show its changes.';
    public const UNREADABLE_MESSAGE = "The plugin cannot read this folder's changes safely.";
    public const UNSAFE_MESSAGE = "This folder's git settings run programs, so the plugin does not read its changes.";

    /** @var \Closure(string):?string */
    private \Closure $workspaceFolder;
    /** @var \Closure(string,list<string>,int,int):?array{0:int,1:string} */
    private \Closure $git;
    /** @var \Closure(string):?string */
    private \Closure $folderResolver;
    /** @var \Closure(string):?string */
    private \Closure $repoInspector;
    /** @var \Closure(string,\Closure):?string */
    private \Closure $attributeScanner;

    /**
     * The callbacks keep tests on fixtures. In production the folder comes from the workspace list, the folder
     * resolver gives the pool path, the inspector checks the repository's config and attributes, and git runs as a
     * child process.
     */
    public function __construct(?callable $workspaceFolder = null, ?callable $git = null, ?callable $folderResolver = null, ?callable $repoInspector = null, ?callable $attributeScanner = null)
    {
        $this->workspaceFolder = $workspaceFolder !== null
            ? \Closure::fromCallable($workspaceFolder)
            : static fn(string $id): ?string => self::findWorkspaceFolder($id);
        $this->git = $git !== null
            ? \Closure::fromCallable($git)
            : static fn(string $dir, array $args, int $timeoutMs, int $maxBytes): ?array => self::runGit($dir, $args, $timeoutMs, $maxBytes);
        $this->folderResolver = $folderResolver !== null
            ? \Closure::fromCallable($folderResolver)
            : static fn(string $path): ?string => self::resolveFolder($path);
        $this->repoInspector = $repoInspector !== null
            ? \Closure::fromCallable($repoInspector)
            : static fn(string $dir): ?string => self::inspectRepo($dir);
        $this->attributeScanner = $attributeScanner !== null
            ? \Closure::fromCallable($attributeScanner)
            : static fn(string $dir, \Closure $git): ?string => self::scanAttributes($dir, $git);
    }

    /**
     * The route entry (ChatHandler calls this after it checked the binding).
     *
     * @return array<string,mixed>
     */
    public static function read(string $workspaceId, string $file = ''): array
    {
        return (new self())->readFor($workspaceId, $file);
    }

    /** @return array<string,mixed> */
    public function readFor(string $workspaceId, string $file = ''): array
    {
        $path = ($this->workspaceFolder)($workspaceId);
        if (!is_string($path) || $path === '') {
            return self::error('This workspace was not found.');
        }
        $dir = ($this->folderResolver)($path);
        if ($dir === null) {
            return self::none('user_share', 'Changes are not shown for a folder that is only on the array (/mnt/user).');
        }

        // Look at the repository's own files before git runs anything.
        $refusal = ($this->repoInspector)($dir);
        if ($refusal === 'unsafe_git') return self::none('unsafe_git', self::UNSAFE_MESSAGE);
        if ($refusal === 'outside') return self::none('outside', 'Changes are not shown for this folder.');
        if ($refusal !== null) return self::none('not_git', 'This folder is not a git repository, so the plugin cannot list changes.');

        $inside = ($this->git)($dir, ['rev-parse', '--is-inside-work-tree', '--show-toplevel', '--absolute-git-dir'], self::GIT_TIMEOUT_MS, 4096);
        if ($inside === null) return self::none('timeout', 'The plugin could not read the changes in time. Try Refresh.');
        $lines = preg_split('/\R/', trim($inside[1])) ?: [];
        if ($inside[0] !== 0 || ($lines[0] ?? '') !== 'true') {
            return self::none('unreadable', self::UNREADABLE_MESSAGE);
        }
        if (!self::topAndGitDirAreInside($dir, (string)($lines[1] ?? ''), (string)($lines[2] ?? ''))) {
            return self::none('outside', 'Changes are not shown for this folder.');
        }

        // Every .gitattributes file of the tree (found by git, as the unprivileged account).
        $scan = ($this->attributeScanner)($dir, $this->git);
        if ($scan === 'unsafe_git') return self::none('unsafe_git', self::UNSAFE_MESSAGE);
        if ($scan === 'too_large') return self::none('too_large', self::TOO_LARGE_MESSAGE);
        if ($scan === 'timeout') return self::none('timeout', 'The plugin could not read the changes in time. Try Refresh.');
        if ($scan !== null) return self::none('unreadable', self::UNREADABLE_MESSAGE);

        $status = ($this->git)($dir, ['status', '--porcelain=v2', '-z', '--ignore-submodules=all'], self::GIT_TIMEOUT_MS, self::LIST_BYTES);
        if ($status === null) return self::none('timeout', 'The plugin could not read the changes in time. Try Refresh.');
        if ($status[0] !== 0) return self::none('git_failed', 'The plugin could not read the changes. Try Refresh.');
        $numstat = ($this->git)($dir, ['diff', '--numstat', '-z', '--no-ext-diff', '--no-textconv', '--ignore-submodules=all', 'HEAD'], self::GIT_TIMEOUT_MS, self::LIST_BYTES);
        if ($numstat === null) return self::none('timeout', 'The plugin could not read the changes in time. Try Refresh.');

        $truncated = strlen($status[1]) >= self::LIST_BYTES;
        $files = self::parseStatus($status[1], $truncated);
        if ($numstat[0] === 0) self::applyNumstat($files, $numstat[1]);
        $list = array_values($files);

        $shown = array_map(static function (array $entry): array { unset($entry['untracked']); return $entry; }, $list);
        $reply = ['status' => 'ok', 'source' => 'git', 'reason' => '', 'message' => '', 'files' => $shown, 'truncated' => $truncated];
        if ($file === '') return $reply;

        // A diff is given only for a path that the list holds. The path then goes after "--".
        $found = null;
        foreach ($list as $entry) {
            if ($entry['path'] === $file) { $found = $entry; break; }
        }
        if ($found === null) return self::error('That file is not in the list of changes. Refresh the list.');
        if ($found['change'] === 'binary') {
            return $reply + ['diff' => null, 'diffReason' => 'binary'];
        }
        $args = ($found['untracked'] ?? false) === true
            ? ['diff', '--no-color', '--no-ext-diff', '--no-textconv', '--no-index', '--', '/dev/null', $file]
            : ['diff', '--no-color', '--no-ext-diff', '--no-textconv', '--ignore-submodules=all', 'HEAD', '--', $file];
        $diff = ($this->git)($dir, $args, self::GIT_TIMEOUT_MS, self::DIFF_BYTES + 1);
        if ($diff === null) return self::none('timeout', 'The plugin could not read the changes in time. Try Refresh.');
        if ($diff[0] > 1 || ($diff[0] === 1 && !($found['untracked'] ?? false))) {
            return self::error('The plugin could not read this diff. Try Refresh.');
        }
        if (strlen($diff[1]) > self::DIFF_BYTES) {
            return [
                'status' => 'ok', 'source' => 'git', 'reason' => 'too_large',
                'message' => 'The diff is too large to show here (over 64 KiB). Open the terminal to read it.',
                'files' => $shown, 'truncated' => $truncated,
            ];
        }
        $text = str_replace("\0", '', $diff[1]);
        if (preg_match('//u', $text) !== 1) $text = (string)mb_convert_encoding($text, 'UTF-8', 'UTF-8');
        $reply['diff'] = ChatToolSummary::mask($text);
        return $reply;
    }

    /**
     * The command for proc_open: an array, so no shell reads it. Every pin that stops git from starting a program is
     * there, and safe.directory names this one folder only (never "*").
     *
     * @param list<string> $args
     * @return list<string>
     */
    public static function gitCommand(string $dir, array $args): array
    {
        return array_merge(
            ['git', '-c', 'safe.directory=' . $dir, '-C', $dir],
            GitHomeService::programFreeArgs(),
            ['-c', 'core.attributesFile=/dev/null', '-c', 'submodule.recurse=false', '-c', 'diff.ignoreSubmodules=all'],
            $args
        );
    }

    /**
     * A minimal environment. No GIT_* variable of the web request passes through, git reads no system or global
     * config, and git may not look above the folder that holds the workspace folder.
     *
     * @return array<string,string>
     */
    public static function gitEnv(string $dir = ''): array
    {
        $env = [
            'PATH' => '/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin',
            'HOME' => '/nonexistent',
            'LC_ALL' => 'C',
            'GIT_OPTIONAL_LOCKS' => '0',
            'GIT_TERMINAL_PROMPT' => '0',
            'GIT_PAGER' => 'cat',
        ] + GitHomeService::programFreeEnv();
        if ($dir !== '') {
            $env['GIT_CEILING_DIRECTORIES'] = dirname(rtrim($dir, '/'));
            // Git does not search for the repository: it is told where the git folder and the work tree are.
            $gitDir = self::expectedGitDir($dir);
            if ($gitDir !== null) {
                $env['GIT_DIR'] = $gitDir;
                $env['GIT_WORK_TREE'] = realpath($dir) ?: $dir;
            }
        }
        return $env;
    }

    /** True when the path is, or is below, a place that this service never reads (the array share and remote mounts). */
    private static function isForbiddenPlace(string $path): bool
    {
        return preg_match('#^/mnt/(user0?|remotes)(/|$)#', $path) === 1;
    }

    /**
     * The git folder that this workspace folder owns: its ".git" folder (with a HEAD and an objects folder), or the
     * folder a ".git" file points to (a linked worktree). Null when there is none, or when the folder itself has
     * the layout of a bare repository: git would then use the folder as its git folder.
     */
    private static function expectedGitDir(string $dir): ?string
    {
        $base = realpath($dir) ?: $dir;
        // The layout of a bare repository (what git itself tests for): the folder would be its own git folder.
        if (is_file($base . '/HEAD') && is_dir($base . '/objects') && is_dir($base . '/refs')) return null;
        $dotGit = $base . '/.git';
        if (is_link($dotGit)) return null;
        if (is_dir($dotGit)) {
            return is_file($dotGit . '/HEAD') && is_dir($dotGit . '/objects') ? (realpath($dotGit) ?: null) : null;
        }
        if (is_file($dotGit)) {
            $pointer = (string)@file_get_contents($dotGit, false, null, 0, 4096);
            if (preg_match('/^gitdir:\s*(.+)$/m', $pointer, $m) !== 1) return null;
            $target = trim($m[1]);
            if ($target === '') return null;
            if ($target[0] !== '/') $target = $base . '/' . $target;
            $real = realpath($target);
            return $real !== false && is_file($real . '/HEAD') ? $real : null;
        }
        return null;
    }

    /**
     * The top folder and the git folder that git reports must be the ones that this workspace folder owns, and
     * neither may be on the array share or a remote mount.
     */
    private static function topAndGitDirAreInside(string $dir, string $top, string $gitDir): bool
    {
        if ($top === '' || $gitDir === '') return false;
        $base = realpath($dir) ?: $dir;
        $top = realpath($top) ?: $top;
        $gitDir = realpath($gitDir) ?: $gitDir;
        if (self::isForbiddenPlace($top) || self::isForbiddenPlace($gitDir) || self::isForbiddenPlace($base)) return false;
        if ($top !== $base) return false;
        $expected = self::expectedGitDir($dir) ?? $base . '/.git';
        return $gitDir === $expected;
    }

    /**
     * True when a git config file holds only what this service understands: comments, section headers with nothing
     * after them, and "key = value" lines. A byte order mark, a line continuation, a carriage return on its own, a
     * NUL byte or any other line makes it false, so a file that git reads differently from this scan is refused.
     */
    public static function configIsPlain(string $text): bool
    {
        if (strlen($text) > self::MAX_CONFIG_BYTES) return false;
        if (preg_match('/[\x00\x0B\x0C]/', $text) === 1 || preg_match('/\r(?!\n)/', $text) === 1) return false;
        foreach (explode("\n", str_replace("\r\n", "\n", $text)) as $line) {
            if (preg_match('/^[ \t]*$/D', $line) === 1) continue;
            if (preg_match('/^[ \t]*[#;]/', $line) === 1) {
                if (str_ends_with($line, '\\')) return false;
                continue;
            }
            if (str_ends_with(rtrim($line, " \t"), '\\')) return false;
            if (preg_match('/^[ \t]*\[[A-Za-z0-9.-]+(?:[ \t]+"(?:[^"\\\\\n]|\\\\.)*")?\][ \t]*(?:[#;].*)?$/D', $line) === 1) continue;
            if (preg_match('/^[ \t]+[A-Za-z][A-Za-z0-9-]*[ \t]*(?:=.*)?$/D', $line) === 1 || preg_match('/^[A-Za-z][A-Za-z0-9-]*[ \t]*(?:=.*)?$/D', $line) === 1) continue;
            return false;
        }
        return true;
    }

    /** One git config file: refused when it is not plain or when it names a program. */
    private static function configFileIsSafe(string $file): bool
    {
        if (!is_file($file)) return true;
        $text = @file_get_contents($file, false, null, 0, self::MAX_CONFIG_BYTES + 1);
        if (!is_string($text) || !self::configIsPlain($text)) return false;
        return GitHomeService::unsafeConfigEntries($text) === [];
    }

    private static function attributesFileIsSafe(string $file): bool
    {
        $text = @file_get_contents($file, false, null, 0, self::MAX_CONFIG_BYTES + 1);
        if (!is_string($text) || strlen($text) > self::MAX_CONFIG_BYTES) return false;
        return GitHomeService::unsafeAttributeEntries($text) === [];
    }

    /**
     * Look at the repository's own files before git runs. This is the second layer: git itself runs as an
     * unprivileged account. Returns null when it is safe to read, "not_git" when the folder has no repository,
     * "outside" for a place that is never read, and "unsafe_git" when the config or attributes can start a program.
     */
    private static function inspectRepo(string $dir): ?string
    {
        $base = realpath($dir) ?: $dir;
        if (self::isForbiddenPlace($base)) return 'outside';
        $gitDir = self::expectedGitDir($dir);
        if ($gitDir === null) {
            // A folder that has a ".git" entry or its own HEAD or config but no valid layout is not read.
            return file_exists($base . '/.git') || file_exists($base . '/HEAD') || file_exists($base . '/config') ? 'unsafe_git' : 'not_git';
        }
        if (self::isForbiddenPlace($gitDir)) return 'outside';
        $configs = [$gitDir . '/config', $gitDir . '/config.worktree'];
        $commonDir = $gitDir;
        $common = @file_get_contents($gitDir . '/commondir', false, null, 0, 4096);
        if (is_string($common) && trim($common) !== '') {
            $commonDir = trim($common);
            if ($commonDir[0] !== '/') $commonDir = $gitDir . '/' . $commonDir;
            $commonDir = realpath($commonDir) ?: $commonDir;
            if (self::isForbiddenPlace($commonDir)) return 'outside';
            $configs[] = $commonDir . '/config';
            $configs[] = $commonDir . '/config.worktree';
        }
        // The config of every submodule that is kept inside the git folder.
        foreach (glob($commonDir . '/modules/*/config') ?: [] as $file) $configs[] = $file;
        foreach (array_unique($configs) as $file) {
            if (!self::configFileIsSafe($file)) return 'unsafe_git';
        }
        if (is_file($gitDir . '/info/attributes') && !self::attributesFileIsSafe($gitDir . '/info/attributes')) return 'unsafe_git';
        return null;
    }

    /**
     * Find every .gitattributes file with git itself (it honours .gitignore, so node_modules and nested checkouts do
     * not count) and refuse the folder when one names a filter, diff or merge driver. ls-files runs no filter and no
     * textconv. A cap gives "too_large", never "unsafe_git".
     *
     * @param \Closure(string,list<string>,int,int):?array{0:int,1:string} $git
     * @return ?string null when safe, else "unsafe_git", "too_large", "unreadable" or "timeout"
     */
    private static function scanAttributes(string $dir, \Closure $git): ?string
    {
        $limit = self::MAX_ATTRIBUTE_FILES * 300;
        $list = $git($dir, ['ls-files', '-z', '--cached', '--others', '--exclude-standard', '--', ':(glob)**/.gitattributes', '.gitattributes'], self::GIT_TIMEOUT_MS, $limit);
        if ($list === null) return 'timeout';
        if ($list[0] !== 0) return 'unreadable';
        if (strlen($list[1]) >= $limit) return 'too_large';
        $paths = array_values(array_unique(array_filter(explode("\0", $list[1]), static fn(string $p): bool => $p !== '')));
        if (count($paths) > self::MAX_ATTRIBUTE_FILES) return 'too_large';
        $base = realpath($dir) ?: $dir;
        foreach ($paths as $path) {
            if ($path[0] === '/' || preg_match('#(^|/)\.\.(/|$)#', $path) === 1 || basename($path) !== '.gitattributes') return 'unsafe_git';
            $file = $base . '/' . $path;
            if (is_link($file) || !is_file($file)) continue; // git does not read a link as an attributes file
            $size = @filesize($file);
            if ($size === false) return 'unreadable';
            if ($size > self::MAX_CONFIG_BYTES) return 'too_large';
            if (!self::attributesFileIsSafe($file)) return 'unsafe_git';
        }
        return null;
    }

    /**
     * The account that git runs as: "nobody" from the password file. Null when the file cannot be read, has no such
     * account, or the account has a uid or gid of 0.
     *
     * @return ?array{0:int,1:int}
     */
    private static function unprivilegedAccount(): ?array
    {
        $text = @file_get_contents('/etc/passwd', false, null, 0, 262144);
        if (!is_string($text)) return null;
        foreach (explode("\n", $text) as $line) {
            $parts = explode(':', $line);
            if (($parts[0] ?? '') === 'nobody' && ctype_digit((string)($parts[2] ?? '')) && ctype_digit((string)($parts[3] ?? ''))) {
                $uid = (int)$parts[2];
                $gid = (int)$parts[3];
                return $uid > 0 && $gid > 0 ? [$uid, $gid] : null;
            }
        }
        return null;
    }

    /**
     * Put the setpriv wrapper in front of a git command: git never runs as root here. The account is "nobody", the
     * groups are cleared, no new privileges can be gained and no capability stays. When "unshare --net" works, the
     * program also has no network (a program that git might still start cannot send anything out). Null when the
     * unprivileged account cannot be set up.
     *
     * @param list<string> $command
     * @param ?bool $withoutNetwork null: use it when the tool is there and works; true or false: decide (for a test)
     * @return ?list<string>
     */
    public static function dropPrivilegesCommand(array $command, ?bool $withoutNetwork = null): ?array
    {
        $account = self::unprivilegedAccount();
        $setpriv = RunUserService::runtimeToolPath('setpriv');
        if ($account === null || $setpriv === '') return null;
        $wrapped = array_merge(
            [$setpriv, '--reuid=' . $account[0], '--regid=' . $account[1], '--clear-groups', '--no-new-privs', '--bounding-set=-all', '--inh-caps=-all', '--'],
            $command
        );
        $unshare = RunUserService::runtimeToolPath('unshare');
        if ($unshare === '' || $withoutNetwork === false || ($withoutNetwork === null && !self::networkCanBeCut($unshare))) return $wrapped;
        return array_merge([$unshare, '--net', '--'], $wrapped);
    }

    /** Whether "unshare --net" works here (it needs root rights). Tried once per request; no error when it does not. */
    private static function networkCanBeCut(string $unshare): bool
    {
        static $answer = [];
        if (isset($answer[$unshare])) return $answer[$unshare];
        $process = @proc_open([$unshare, '--net', '--', '/bin/true'], [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
        return $answer[$unshare] = is_resource($process) && proc_close($process) === 0;
    }

    /**
     * Parse `git status --porcelain=v2 -z`. Records: "1 XY ... path", "2 XY ... Xscore path NUL origPath",
     * "u ... path" (unmerged), "? path" (untracked). Ignored files are not asked for.
     *
     * @return array<string,array<string,mixed>>
     */
    private static function parseStatus(string $out, bool &$truncated): array
    {
        $files = [];
        $parts = explode("\0", $out);
        // A cut output ends in a partial record: drop it.
        if ($truncated) array_pop($parts);
        for ($i = 0, $n = count($parts); $i < $n; $i++) {
            $record = $parts[$i];
            if ($record === '') continue;
            $type = $record[0];
            if ($type === '?') {
                $path = substr($record, 2);
                $change = 'added';
                $untracked = true;
            } elseif ($type === '1' || $type === 'u') {
                $fields = explode(' ', $record, $type === '1' ? 9 : 11);
                $path = (string)end($fields);
                $xy = $fields[1] ?? '..';
                $change = str_contains($xy, 'D') ? 'deleted' : (str_contains($xy, 'A') ? 'added' : 'modified');
                $untracked = false;
            } elseif ($type === '2') {
                $fields = explode(' ', $record, 10);
                $path = (string)end($fields);
                $i++; // the original path follows as its own record
                $change = 'renamed';
                $untracked = false;
            } else {
                continue;
            }
            if ($path === '') continue;
            if (count($files) >= self::MAX_FILES) { $truncated = true; break; }
            $files[$path] = ['path' => $path, 'change' => $change, 'added' => 0, 'removed' => 0] + ($untracked ? ['untracked' => true] : []);
        }
        return $files;
    }

    /** Add the line counts of `git diff --numstat -z HEAD`. A "-" count marks a binary file. @param array<string,array<string,mixed>> $files */
    private static function applyNumstat(array &$files, string $out): void
    {
        $parts = explode("\0", $out);
        for ($i = 0, $n = count($parts); $i < $n; $i++) {
            $record = $parts[$i];
            if ($record === '') continue;
            $fields = explode("\t", $record, 3);
            if (count($fields) < 3) continue;
            [$added, $removed, $path] = $fields;
            if ($path === '') { // a rename: the old and the new path are the next two records
                $path = $parts[$i + 2] ?? '';
                $i += 2;
            }
            if (!isset($files[$path])) continue;
            if ($added === '-' || $removed === '-') {
                $files[$path]['change'] = 'binary';
                continue;
            }
            $files[$path]['added'] = (int)$added;
            $files[$path]['removed'] = (int)$removed;
        }
    }

    /**
     * The folder to run git in. A path under /mnt/user needs its pool path; a folder that has none, and /mnt/user0
     * and /mnt/remotes, give null.
     */
    private static function resolveFolder(string $path): ?string
    {
        $path = rtrim($path, '/');
        if ($path === '' || $path[0] !== '/' || str_contains($path, "\0")) return null;
        if (preg_match('#^/mnt/(user0?|remotes)(/|$)#', $path) === 1) {
            if (preg_match('#^/mnt/user(/|$)#', $path) !== 1) return null;
            $pool = PoolPathService::resolvePoolPath($path);
            return $pool !== null && is_dir($pool) ? $pool : null;
        }
        return is_dir($path) ? $path : null;
    }

    private static function findWorkspaceFolder(string $workspaceId): ?string
    {
        foreach (ConfigService::getWorkspaces()['sessions'] ?? [] as $workspace) {
            if (is_array($workspace) && (string)($workspace['id'] ?? '') === $workspaceId) {
                $path = (string)($workspace['path'] ?? '');
                return $path !== '' ? $path : null;
            }
        }
        return null;
    }

    /**
     * Run git with a time limit and an output limit. A timeout returns null. This is the same pattern as the
     * Notebook's git helper: an argument array, no shell, optional locks off.
     *
     * @param list<string> $args
     * @return ?array{0:int,1:string}
     */
    private static function runGit(string $dir, array $args, int $timeoutMs, int $maxBytes): ?array
    {
        // Git never runs as root here. Without the unprivileged account the answer is "cannot read safely".
        $command = self::dropPrivilegesCommand(self::gitCommand($dir, $args));
        if ($command === null) return [128, ""];
        $process = @proc_open($command, [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes, null, self::gitEnv($dir));
        if (!is_resource($process)) return null;
        stream_set_blocking($pipes[1], false);
        $out = '';
        $deadline = microtime(true) + $timeoutMs / 1000;
        $cut = false;
        while (!feof($pipes[1])) {
            $left = $deadline - microtime(true);
            if ($left <= 0) {
                @proc_terminate($process, 9);
                fclose($pipes[1]);
                @proc_close($process);
                return null;
            }
            $read = [$pipes[1]];
            $w = null; $x = null;
            if (@stream_select($read, $w, $x, 0, (int)min(200000, $left * 1000000)) > 0) {
                $chunk = fread($pipes[1], 65536);
                if (is_string($chunk) && $chunk !== '') {
                    $out .= $chunk;
                    if (strlen($out) >= $maxBytes) { $out = substr($out, 0, $maxBytes); $cut = true; break; }
                }
            }
        }
        if ($cut) @proc_terminate($process, 9);
        fclose($pipes[1]);
        $code = proc_close($process);
        return [$cut ? 0 : $code, $out];
    }

    /** @return array<string,mixed> */
    private static function none(string $reason, string $message): array
    {
        return ['status' => 'ok', 'source' => 'none', 'reason' => $reason, 'message' => $message, 'files' => [], 'truncated' => false];
    }

    /** @return array<string,mixed> */
    private static function error(string $message): array
    {
        return ['status' => 'error', 'source' => 'none', 'reason' => '', 'message' => $message, 'files' => [], 'truncated' => false];
    }
}
