<?php
declare(strict_types=1);

namespace AICliAgents\Services;

/**
 * HELPER_SECRET_GUARD.md "The git login folder" (#1248, #1149; John, 2026-12-09).
 *
 * git saves ~/.git-credentials by a rename onto the file, and a rename removes a single-file mask in every running view.
 * The login therefore lives in the folder ~/.aicli-credentials/ (masked as a folder, which survives a rename inside it), and
 * ~/.git-credentials is a relative link into that folder. git follows the link before it takes its lock, so it writes and
 * renames inside the folder and the link stays.
 *
 * ensure() runs host side at each start of a view with the protection `credentials` on, before the mask list is built. It
 * never throws and never stops a start: on any problem it leaves the files as they are and the old file mask applies.
 */
final class GitLoginFolder
{
    public const FOLDER = '.aicli-credentials';
    public const FILE = 'git-credentials';
    public const LINK = '.git-credentials';
    /** The relative link target, so the link works in every mount space that shows the home at another path. */
    public const TARGET = self::FOLDER . '/' . self::FILE;

    /**
     * Move a regular ~/.git-credentials into the folder and make the link.
     * @return string one of: absent, linked, moved, foreign-link, unsafe-folder, failed
     */
    public static function ensure(string $home): string
    {
        $home = rtrim($home, '/');
        if ($home === '' || !is_dir($home) || is_link($home)) return 'failed';
        $link = $home . '/' . self::LINK;
        $folder = $home . '/' . self::FOLDER;
        $target = $folder . '/' . self::FILE;

        if (is_link($link)) {
            return (string)@readlink($link) === self::TARGET ? 'linked' : 'foreign-link';
        }
        if (!file_exists($link)) return 'absent';
        if (!is_file($link)) return 'failed';

        // The folder must be a real folder of this home, never a link (a link could send the login elsewhere).
        if (is_link($folder) || (file_exists($folder) && !is_dir($folder))) return 'unsafe-folder';
        if (!is_dir($folder)) {
            if (!@mkdir($folder, 0700) && !is_dir($folder)) return 'failed';
        }
        @chmod($folder, 0700);
        if (is_link($target)) return 'unsafe-folder';

        // Up to two rounds: a git write between the rename and the link puts a new regular file at the link path again.
        for ($round = 0; $round < 2; $round++) {
            // A regular file at the link path is always the newer login (a tool wrote it over the link), so it replaces
            // an older copy in the folder. rename() in one file system is atomic.
            if (!@rename($link, $target)) return 'failed';
            @chmod($target, 0600);
            if (@symlink(self::TARGET, $link)) return 'moved';
            if (!self::isPlainFile($link)) break;
        }
        return self::pointsIntoFolder($link) ? 'moved' : 'failed';
    }

    /**
     * Reads the disk again (another program can write the path at any time).
     * @phpstan-impure
     */
    private static function isPlainFile(string $path): bool
    {
        clearstatcache(true, $path);
        return is_file($path) && !is_link($path);
    }

    /**
     * Reads the disk again.
     * @phpstan-impure
     */
    private static function pointsIntoFolder(string $link): bool
    {
        clearstatcache(true, $link);
        return is_link($link) && (string)@readlink($link) === self::TARGET;
    }
}
