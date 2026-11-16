<?php
/**
 * <module_context>
 *     <name>WorkspaceMoveArchive</name>
 *     <description>docs/specs/WORKSPACE_MOVE_BETWEEN_SERVERS.md, "Archive and roll-back". The archive of a moved workspace,
 *     on the source (phase 7) and on the target (a roll-back or an abort). store() puts the project folder into
 *     `<pool>/appdata/aicliagents-archive/moved-<name>-<yyyymmdd>-<move_id>/project`, verifies it against the live folder
 *     with the manifest hash, and writes `meta.json` (records, folder, period). Only after that may the caller remove the
 *     live folder. restore() puts the folder back. remove() deletes an expired archive.</description>
 *     <dependencies>WorkspaceMoveService (manifest), WorkspaceMoveStaging (pool rules), WorkspaceMoveHistory (rmrf)</dependencies>
 *     <constraints>Never reads or writes through /mnt/user (R10). Never makes a top-level folder on a pool: the archive
 *     folder is made inside the existing `appdata` share. A move by rename is used only on the same file system; every
 *     other path is copy, hash compare, then the caller removes the original. remove() refuses a path that is not an
 *     archive folder of this class (name check and parent check).</constraints>
 * </module_context>
 */

namespace AICliAgents\Services;

final class WorkspaceMoveArchive {
    /** Same name as BootArchiveService::ARCHIVE_FOLDER (a test pins this). */
    const FOLDER = 'aicliagents-archive';
    const PROJECT = 'project';

    /** Test seam: when true, store() never renames: it always copies and compares (tests the copy path). */
    public static bool $noRename = false;
    /** Test seam: replaces time(). */
    public static ?int $now = null;
    private static function now(): int { return self::$now ?? time(); }

    /** The archive root for a folder, or null. Seams: env AICLI_MOVE_ARCHIVE_ROOT, or beside AICLI_MOVE_STAGING_ROOT. */
    public static function root(string $anyFolder): ?string {
        $a = getenv('AICLI_MOVE_ARCHIVE_ROOT');
        if ($a !== false && $a !== '') return WorkspaceMoveStaging::forbidden(rtrim($a, '/')) ? null : rtrim($a, '/');
        $st = getenv('AICLI_MOVE_STAGING_ROOT');
        if ($st !== false && $st !== '') return dirname(rtrim($st, '/')) . '/' . self::FOLDER;
        $root = WorkspaceMoveStaging::rootFor($anyFolder);   // <pool>/appdata/aicliagents/move-staging
        if ($root === null) return null;
        return dirname(dirname($root)) . '/' . self::FOLDER;
    }

    /** `moved-<workspace name>-<yyyymmdd>-<move_id>` */
    public static function folderName(string $workspaceName, string $moveId): string {
        $slug = trim((string)preg_replace('/[^A-Za-z0-9._-]+/', '-', $workspaceName), '-.');
        if ($slug === '') $slug = 'workspace';
        return 'moved-' . substr($slug, 0, 40) . '-' . gmdate('Ymd', self::now()) . '-' . $moveId;
    }

    public static function validName(string $n): bool {
        return preg_match('/^moved-[A-Za-z0-9._-]{1,40}-\d{8}-mv_[a-f0-9]{16}$/D', $n) === 1;
    }

    /**
     * Archive a folder. $live is the real (pool) folder. On success the live folder is still there unless the method
     * is `rename` (then it is the archive). The caller removes the live folder after a `copy` result.
     *
     * @param array<string,mixed> $meta kept in meta.json (records, ids, move_id, until)
     * @return array{ok:bool,error?:string,dir?:string,method?:string,manifest_hash?:string}
     */
    public static function store(string $live, string $archiveRoot, string $name, array $meta): array {
        $live = rtrim($live, '/');
        if (!self::validName($name)) return ['ok' => false, 'error' => 'bad_archive_name'];
        if ($live === '' || WorkspaceMoveStaging::forbidden($live) || WorkspaceMoveStaging::forbidden($archiveRoot)) return ['ok' => false, 'error' => 'forbidden_path'];
        if (!is_dir($live)) return ['ok' => false, 'error' => 'folder_missing'];
        $parent = dirname($archiveRoot);
        if (!is_dir($archiveRoot) && !is_dir($parent)) return ['ok' => false, 'error' => 'archive_root_missing'];   // never a new top-level folder
        if (!is_dir($archiveRoot) && !@mkdir($archiveRoot, 0750) && !is_dir($archiveRoot)) return ['ok' => false, 'error' => 'archive_not_writable'];
        $dir = $archiveRoot . '/' . $name;
        if (file_exists($dir)) return ['ok' => false, 'error' => 'archive_exists'];
        if (!@mkdir($dir, 0750)) return ['ok' => false, 'error' => 'archive_not_writable'];
        $dest = $dir . '/' . self::PROJECT;
        $before = WorkspaceMoveService::buildManifest($live, true);
        $method = 'copy';
        if (!self::$noRename && @rename($live, $dest)) {
            $method = 'rename';   // same file system: the data did not move, so there is nothing to compare
        } else {
            if (!@mkdir($dest, 0750) ) { WorkspaceMoveHistory::rmrf($dir); return ['ok' => false, 'error' => 'archive_not_writable']; }
            $cp = self::run(['cp', '-a', '--', $live . '/.', $dest . '/']);
            if ($cp !== 0) { WorkspaceMoveHistory::rmrf($dir); return ['ok' => false, 'error' => 'archive_copy_failed']; }
            $after = WorkspaceMoveService::buildManifest($dest, true);
            if (!hash_equals($before['hash'], $after['hash'])) { WorkspaceMoveHistory::rmrf($dir); return ['ok' => false, 'error' => 'archive_verify_failed']; }
        }
        $meta += ['version' => 1, 'archived_at' => self::now(), 'source_folder' => $live, 'method' => $method, 'manifest_hash' => $before['hash'], 'files_bytes' => $before['files_bytes'], 'verified' => true];
        if (!AtomicWriteService::writeJson($dir . '/meta.json', $meta)) {
            if ($method === 'rename') @rename($dest, $live);
            WorkspaceMoveHistory::rmrf($dir);
            return ['ok' => false, 'error' => 'archive_meta_not_written'];
        }
        @chmod($dir . '/meta.json', 0600);
        return ['ok' => true, 'dir' => $dir, 'method' => $method, 'manifest_hash' => $before['hash']];
    }

    /** @return array<string,mixed>|null */
    public static function meta(string $dir): ?array {
        $m = json_decode((string)@file_get_contents(rtrim($dir, '/') . '/meta.json'), true);
        return is_array($m) ? $m : null;
    }

    /**
     * Put the archived project folder back at $dest (it must not exist). Rename when it can, else copy and compare.
     * The archive's project folder is removed after a verified copy; meta.json stays.
     *
     * @return array{ok:bool,error?:string}
     */
    public static function restore(string $dir, string $dest): array {
        $dest = rtrim($dest, '/');
        $src = rtrim($dir, '/') . '/' . self::PROJECT;
        $m = self::meta($dir);
        if ($m === null || !is_dir($src)) return ['ok' => false, 'error' => 'archive_missing'];
        if ($dest === '' || WorkspaceMoveStaging::forbidden($dest)) return ['ok' => false, 'error' => 'forbidden_path'];
        if (file_exists($dest) || is_link($dest)) return ['ok' => false, 'error' => 'folder_in_use'];
        if (!is_dir(dirname($dest))) return ['ok' => false, 'error' => 'parent_missing'];
        if (!self::$noRename && @rename($src, $dest)) return ['ok' => true];
        if (!@mkdir($dest, 0775)) return ['ok' => false, 'error' => 'folder_not_writable'];
        if (self::run(['cp', '-a', '--', $src . '/.', $dest . '/']) !== 0) { WorkspaceMoveHistory::rmrf($dest); return ['ok' => false, 'error' => 'restore_copy_failed']; }
        $a = WorkspaceMoveService::buildManifest($src, true); $b = WorkspaceMoveService::buildManifest($dest, true);
        if (!hash_equals($a['hash'], $b['hash'])) { WorkspaceMoveHistory::rmrf($dest); return ['ok' => false, 'error' => 'restore_verify_failed']; }
        WorkspaceMoveHistory::rmrf($src);   // verified: the archive copy is no longer the only one
        return ['ok' => true];
    }

    /** Delete an archive folder after its period. Refuses anything that is not an archive folder. */
    public static function remove(string $dir): bool {
        $dir = rtrim($dir, '/');
        if (!self::validName(basename($dir)) || basename(dirname($dir)) !== self::FOLDER || WorkspaceMoveStaging::forbidden($dir)) return false;
        if (!is_file($dir . '/meta.json')) return false;
        WorkspaceMoveHistory::rmrf($dir);
        return !file_exists($dir);
    }

    /** @param list<string> $argv */
    private static function run(array $argv): int {
        $p = @proc_open($argv, [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
        return is_resource($p) ? proc_close($p) : 1;
    }
}
