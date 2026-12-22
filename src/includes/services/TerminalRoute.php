<?php
/**
 * <module_context>
 *     <name>TerminalRoute</name>
 *     <description>Decides which web address reaches a workspace terminal on this server, and keeps the socket links that the newer route needs. The decision comes from the ACTIVE nginx rules of Unraid, not from the version number. Route "web" is the general rule of Unraid 7.4.1 and older: /webterminal/aicliterm-ID/ passes to /var/run/aicliterm-ID.sock. Route "log" is the rule of Unraid 7.4.2: /logterminal/aicliterm-ID/ passes to /var/tmp/webgui-terminal-aicliterm-ID.sock, so the plugin makes that link to the real ttyd socket.</description>
 *     <dependencies>ProcessManager (socket paths), LogService.</dependencies>
 *     <constraints>/var/tmp is writable for everyone and the link name belongs to the plugin. A link is made under a temporary name and moved with one atomic rename, which replaces anything at the link name that is not a folder (a socket that another user put there first is replaced, never followed). A removal touches only our own links (root owned, pointing at one of our ttyd sockets). When the right link is not in place, the start gives an error and no address. The link target lies in the socket folder that a hidden view covers, so a helper workspace reaches no other terminal through it. Under PHPUnit the folders come from seams: with no seam, nothing is written. Spec: docs/specs/TERMINAL_ROUTE_UNRAID_742.md (#1434).</constraints>
 * </module_context>
 */

namespace AICliAgents\Services;

final class TerminalRoute
{
    /** The nginx rules that Unraid generates and includes in every server block. */
    public const LOCATIONS_FILE = '/etc/nginx/conf.d/locations.conf';
    /** The folder where the 7.4.2 rule looks for the socket of a terminal. */
    public const LINK_DIR = '/var/tmp';
    public const LINK_PREFIX = 'webgui-terminal-';
    public const ROUTE_WEB = 'web';
    public const ROUTE_LOG = 'log';
    public const BASE_WEB = '/webterminal/';
    public const BASE_LOG = '/logterminal/';
    /** The 7.4.2 name rule: a letter or digit first, then at most 127 of A-Z a-z 0-9 _ . - . */
    public const NAME_PATTERN = '/^[A-Za-z0-9][A-Za-z0-9_.-]{0,127}$/D';
    /**
     * The most characters of an id. The name is `aicliterm-` (10 characters) plus the id, and a name has at most 128.
     * The temporary terminal id is `temp-terminal-<workspace id>`, so it needs room. One limit for the link and for the socket check.
     */
    public const MAX_ID = 118;

    /** @var string|null PHPUnit seam: the rules file. */
    public static ?string $locationsFileForTests = null;
    /** @var string|null PHPUnit seam: the folder of the links. Null: no link is made under test. */
    public static ?string $linkDirForTests = null;
    /** @var string|null PHPUnit seam: the folder that holds `aicliterm-ID.sock` of an older ttyd (default /var/run). */
    public static ?string $legacyRunDirForTests = null;

    /** @var array{0:string,1:string}|null [file state key, route] */
    private static ?array $cache = null;

    private static function testing(): bool { return defined('AICLI_TEST_TMP'); }

    private static function locationsFile(): string
    {
        return (self::testing() && self::$locationsFileForTests !== null) ? self::$locationsFileForTests : self::LOCATIONS_FILE;
    }

    /** The folder of the links as configured (it may be a link), or '' when none may be used (under test with no seam). */
    private static function linkDir(): string
    {
        if (self::testing()) return self::$linkDirForTests ?? '';
        return self::LINK_DIR;
    }

    /**
     * The real folder of the links. The configured folder may be a link when root owns the link (/var/tmp is a link on some hosts);
     * then its real path is used. A link of any other owner is refused.
     */
    private static function realLinkDir(): string
    {
        $dir = rtrim(self::linkDir(), '/');
        if ($dir === '') return '';
        clearstatcache(true, $dir);
        if (is_link($dir)) {
            $st = @lstat($dir);
            if ($st === false || !self::ownerAllowed((int)$st['uid'])) return '';
            $real = realpath($dir);
            if ($real === false) return '';
            $dir = $real;
        }
        return is_dir($dir) ? $dir : '';
    }

    private static function legacyRunDir(): string
    {
        return (self::testing() && self::$legacyRunDirForTests !== null) ? self::$legacyRunDirForTests : '/var/run';
    }

    public static function resetForTests(): void { self::$cache = null; }

    /**
     * The route of this server, from the rules text. Pure: reads no file. Comment lines do not count.
     * "web" when the general /webterminal/ rule is there, and when no rule is known. "log" when the general rule is not there and a
     * line passes to /var/tmp/webgui-terminal-... (the checks above or below that line, and the name of the variable, do not matter).
     */
    public static function routeFromRules(string $rules): string
    {
        $code = preg_replace('/^[ \t]*#.*$/m', '', $rules) ?? $rules;
        $general = preg_match('#location\s+~?\s*"?/webterminal/\(\.\*\)/\(\.\*\)\$"?\s*\{#', $code) === 1;
        if ($general) return self::ROUTE_WEB;
        $log = preg_match('#^[ \t]*proxy_pass\s+http://unix:/var/tmp/webgui-terminal-#m', $code) === 1;
        return $log ? self::ROUTE_LOG : self::ROUTE_WEB;
    }

    /** The route of this server: from the active rules file. A missing or unreadable file gives "web". */
    public static function route(): string
    {
        $file = self::locationsFile();
        clearstatcache(true, $file);
        $st = @stat($file);
        if ($st === false || !is_file($file)) return self::ROUTE_WEB;
        $key = $file . '|' . $st['mtime'] . '|' . $st['size'] . '|' . $st['ino'];
        if (self::$cache !== null && self::$cache[0] === $key) return self::$cache[1];
        $text = @file_get_contents($file);
        if ($text === false) return self::ROUTE_WEB;
        $route = self::routeFromRules($text);
        self::$cache = [$key, $route];
        return $route;
    }

    /** The base path of the terminal addresses, with a slash at both ends. */
    public static function basePath(): string
    {
        return self::route() === self::ROUTE_LOG ? self::BASE_LOG : self::BASE_WEB;
    }

    /** The name that nginx sees for a terminal id: aicliterm-ID. Empty when the id has no usable character. */
    public static function terminalName(string $id): string
    {
        $safe = preg_replace('/[^a-zA-Z0-9_-]/', '', $id) ?? '';
        return $safe === '' ? '' : 'aicliterm-' . $safe;
    }

    /** The address of a terminal page, as the replies with `sock` give it: <base>aicliterm-ID/ */
    public static function pagePath(string $id): string
    {
        return self::basePath() . self::terminalName($id) . '/';
    }

    /** The link that the 7.4.2 rule reads for a terminal id, or '' when this server has no such route or the name does not fit. */
    public static function linkPath(string $id): string
    {
        if (self::route() !== self::ROUTE_LOG) return '';
        return self::linkPathUnchecked($id);
    }

    private static function linkPathUnchecked(string $id, ?string $dir = null): string
    {
        $dir = $dir ?? rtrim(self::linkDir(), '/');
        $name = self::terminalName($id);
        if ($dir === '' || $name === '' || preg_match(self::NAME_PATTERN, $name) !== 1) return '';
        return $dir . '/' . self::LINK_PREFIX . $name . '.sock';
    }

    /** True when a path is one of our ttyd sockets (the real folder or the older place). */
    private static function isOurSocketPath(string $target): bool
    {
        $dirs = [rtrim(ProcessManager::ttydSocketDir(), '/'), rtrim(self::legacyRunDir(), '/')];
        foreach ($dirs as $d) {
            if (preg_match('#^' . preg_quote($d, '#') . '/aicliterm-[A-Za-z0-9_-]{1,' . self::MAX_ID . '}\.sock$#D', $target) === 1) return true;
        }
        return false;
    }

    private static function ownerAllowed(int $uid): bool
    {
        return $uid === (self::testing() && function_exists('posix_geteuid') ? posix_geteuid() : 0);
    }

    /** True when the path is a symbolic link made by this plugin: owned by root and pointing at one of our ttyd sockets. */
    private static function isOurLink(string $path): bool
    {
        $st = @lstat($path);
        if ($st === false || !is_link($path)) return false;
        if (!self::ownerAllowed((int)$st['uid'])) return false;
        $t = @readlink($path);
        return $t !== false && self::isOurSocketPath($t);
    }

    /** The socket that serves a terminal now: the real file in the plugin folder, or the socket of an older ttyd process. */
    public static function socketTarget(string $id): string
    {
        $safe = preg_replace('/[^a-zA-Z0-9_-]/', '', $id) ?? '';
        $real = ProcessManager::ttydRealSocket($safe);
        $old = rtrim(self::legacyRunDir(), '/') . '/aicliterm-' . $safe . '.sock';
        if (!file_exists($real) && file_exists($old) && !is_link($old)) return $old;
        return $real;
    }

    /** True when the link at this path points at $target and root made it. */
    private static function linkIsRight(string $link, string $target): bool
    {
        $st = @lstat($link);
        return $st !== false && is_link($link) && self::ownerAllowed((int)$st['uid']) && @readlink($link) === $target;
    }

    /**
     * Make the link of a terminal on the "log" route. $target is the socket ttyd listens on (default: socketTarget()).
     * The link name belongs to the plugin, and /var/tmp is writable for everyone: another user may have put a file or a socket at
     * that name. The link is made under a temporary name and moved over the name with one atomic rename, so anything there that is
     * not a folder is replaced and never followed. Returns true when the right link is in place afterwards. On the "web" route
     * nothing is made and the answer is true (no link is needed).
     */
    public static function ensureLink(string $id, string $target = ''): bool
    {
        if (self::route() !== self::ROUTE_LOG) return true;
        $dir = self::realLinkDir();
        $link = self::linkPathUnchecked($id, $dir);
        if ($dir === '' || $link === '') return false;
        if ($target === '') $target = self::socketTarget($id);
        if (!self::isOurSocketPath($target)) return false;
        clearstatcache(true);
        if (self::linkIsRight($link, $target)) return true;
        if (is_dir($link) && !is_link($link)) {
            self::note("A folder sits at the terminal link $link. It was left as it is.");
            return false;
        }
        $tmp = $dir . '/.aicli-link-' . bin2hex(random_bytes(6));
        if (!@symlink($target, $tmp)) return false;
        if (!@rename($tmp, $link)) {
            @unlink($tmp);
            return false;
        }
        clearstatcache(true);
        return self::linkIsRight($link, $target);
    }

    /** True when this server needs no link, or the right link of the terminal is in place now. */
    public static function linkReady(string $id): bool
    {
        if (self::route() !== self::ROUTE_LOG) return true;
        $dir = self::realLinkDir();
        $link = self::linkPathUnchecked($id, $dir);
        if ($dir === '' || $link === '') return false;
        clearstatcache(true);
        return self::linkIsRight($link, self::socketTarget($id));
    }

    /** Remove the link of one terminal, when it is our own link. */
    public static function removeLink(string $id): void
    {
        $dir = self::realLinkDir();
        $link = self::linkPathUnchecked($id, $dir);
        if ($dir !== '' && $link !== '' && self::isOurLink($link)) @unlink($link);
    }

    /** Remove every link of ours (an end of the plugin or a boot). Returns how many were removed. */
    public static function removeAllLinks(): int
    {
        $dir = self::realLinkDir();
        if ($dir === '') return 0;
        $n = 0;
        foreach ((array)glob($dir . '/' . self::LINK_PREFIX . 'aicliterm-*.sock') as $l) {
            if (self::isOurLink($l) && @unlink($l)) $n++;
        }
        return $n;
    }

    /**
     * The page load repair: on the "log" route, make the link of each terminal that has a socket now. Missing links come back, a
     * wrong target is corrected. Returns the number of links made or corrected.
     */
    public static function repairRunning(): int
    {
        if (self::route() !== self::ROUTE_LOG) return 0;
        $dir = self::realLinkDir();
        if ($dir === '') return 0;
        $ids = [];
        $patterns = [rtrim(ProcessManager::ttydSocketDir(), '/') . '/aicliterm-*.sock', rtrim(self::legacyRunDir(), '/') . '/aicliterm-*.sock'];
        foreach ($patterns as $p) {
            foreach ((array)glob($p) as $s) {
                if (preg_match('/aicliterm-([A-Za-z0-9_-]{1,' . self::MAX_ID . '})\.sock$/', (string)$s, $m) === 1) $ids[$m[1]] = true;
            }
        }
        $n = 0;
        foreach (array_keys($ids) as $id) {
            $link = self::linkPathUnchecked((string)$id, $dir);
            if ($link === '') continue;
            $want = self::socketTarget((string)$id);
            clearstatcache(true);
            if (self::linkIsRight($link, $want)) continue;
            if (self::ensureLink((string)$id, $want)) $n++;
        }
        return $n;
    }

    private static function note(string $m): void
    {
        try { LogService::log($m, LogService::LOG_WARN, 'TerminalRoute'); } catch (\Throwable $e) { /* a log failure changes nothing */ }
    }
}
