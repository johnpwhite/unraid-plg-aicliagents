<?php
declare(strict_types=1);

/**
 * <module_context>
 *     <name>UploadChunkWriter</name>
 *     <description>The one writer of the pieces of a chunked upload. The terminal upload (UtilityHandler::saveFileChunk) and the chat files
 *     (WebChatFileService) both use it. It checks the order of the pieces, grows the part, and puts the finished file under its name.
 *     It also chooses the folder for the parts of the chat files: a folder on a disk, or a small folder in RAM when no disk folder is set.</description>
 *     <dependencies>StoragePathResolver and PoolPathService (the disk folder), ValidationService (the target folder), SecretPaths.</dependencies>
 *     <constraints>No write, chmod or chown follows a link. A new part is made exclusive. A growing part is opened, then its inode is compared
 *     with the name before the first byte is written. A part in the private folder is outside every workspace. The finished file is placed by
 *     a hard link or by a copy into a new exclusive file (chat), or by rename (terminal, which replaces its file). Parts in RAM have a limit
 *     in total.</constraints>
 * </module_context>
 */

namespace AICliAgents\Services;

final class UploadChunkWriter
{
    /** The most bytes of parts in the RAM folder, all uploads together. */
    public const RAM_LIMIT = 33554432;
    /** A part that nobody touched for this time (seconds) is removed. */
    public const PART_SECONDS = 3600;
    /** A part in the RAM folder that made no progress for this time (seconds) does not count to the limit and is removed. */
    public const RAM_STALE_SECONDS = 600;
    public const WORDS_NO_SPACE = 'The disk has not enough free space for this upload. Free some space, then add the file again.';
    private const MIN_FREE_BYTES = 1048576;
    private const FOLDER = 'chat-file-parts';

    // ------------------------------------------------------------------ the folder for the parts

    /**
     * The folder for the parts of the chat files. A folder of the home storage on a disk when one is set, else the small RAM folder.
     *
     * @return array{path:string,disk:bool}
     */
    public static function partFolder(): array
    {
        try {
            $config = ConfigService::getConfig();
        } catch (\Throwable $e) {
            $config = [];
        }
        return self::partFolderFor($config, null);
    }

    /**
     * Pure choice. The folder is `<home storage path>/chat-file-parts`. The home storage path, then the agent storage path, must be an
     * existing folder on a disk. It is never /boot or the flash folder, never RAM, never the top of a pool, and never a /mnt/user path:
     * a /mnt/user/<share> path is turned into its pool path, and refused when that is not possible.
     *
     * @param array<string,mixed> $config
     * @param ?callable(string):bool $isDisk test seam: is this folder a disk folder?
     * @return array{path:string,disk:bool}
     */
    public static function partFolderFor(array $config, ?callable $isDisk): array
    {
        $ram = ['path' => rtrim(SecretPaths::stateRoot(), '/') . '/' . self::FOLDER, 'disk' => false];
        $isDisk ??= static fn(string $p): bool => self::looksLikeDisk($p);
        // The home storage folder comes first, then the agent storage folder. The first one that is a disk folder wins.
        foreach (['home_storage_path', 'agent_storage_path'] as $key) {
            $path = self::diskFolderOf(trim((string)($config[$key] ?? '')), $isDisk);
            if ($path !== null) return ['path' => $path . '/' . self::FOLDER, 'disk' => true];
        }
        return $ram;
    }

    /** The real path of a storage folder when it is a usable disk folder, else null. @param callable(string):bool $isDisk */
    private static function diskFolderOf(string $base, callable $isDisk): ?string
    {
        if ($base === '' || $base[0] !== '/' || preg_match('#(^|/)\.\.?(/|$)#', $base) === 1) return null;
        $base = rtrim((string)preg_replace('#/+#', '/', $base), '/');
        if (preg_match('#^/mnt/user0?(/|$)#', $base) === 1) {
            $pool = PoolPathService::resolvePoolPath($base);
            if ($pool === null) return null;
            $base = rtrim($pool, '/');
        }
        $real = realpath($base);
        if ($real === false || !is_dir($real)) return null;
        $real = rtrim($real, '/');
        if (preg_match('#^/mnt/[^/]+$#D', $real) === 1) return null; // the top of a pool or a disk
        if (preg_match('#^/mnt/user0?(/|$)#', $real) === 1) return null;
        return $isDisk($real) ? $real : null;
    }

    private static function looksLikeDisk(string $path): bool
    {
        foreach (['/boot', '/tmp', '/dev', '/run', '/var', '/proc', '/sys', '/usr', '/etc', '/root', '/home'] as $no) {
            if ($path === $no || str_starts_with($path, $no . '/')) return false;
        }
        foreach ([SecretPaths::flashRoot(), SecretPaths::stateRoot(), SecretPaths::LIVE_FLASH_ROOT, SecretPaths::LIVE_STATE_ROOT] as $no) {
            $no = rtrim((string)$no, '/');
            if ($no !== '' && ($path === $no || str_starts_with($path, $no . '/'))) return false;
        }
        return true;
    }

    /** Remove the parts in a private folder that nobody touched for an hour. Only the exact part names go. */
    public static function sweepParts(string $partDir, int $now): void
    {
        $partDir = rtrim($partDir, '/');
        if ($partDir === '' || is_link($partDir) || !is_dir($partDir)) return;
        foreach (scandir($partDir) ?: [] as $entry) {
            if (preg_match('/^[0-9a-f]{16}\.(part|idx)$/D', $entry) !== 1) continue;
            $path = $partDir . '/' . $entry;
            if (is_link($path)) { @unlink($path); continue; }
            $m = @filemtime($path);
            if ($m !== false && $m < $now - self::PART_SECONDS) @unlink($path);
        }
    }

    /** The owner and group of $like. Only root can do it. lchown never follows a link. */
    public static function matchOwner(string $path, string $like): void
    {
        if (!function_exists('posix_geteuid') || posix_geteuid() !== 0) return;
        $s = @stat($like);
        if ($s === false) return;
        @lchown($path, (int)$s['uid']);
        @lchgrp($path, (int)$s['gid']);
    }

    // ------------------------------------------------------------------ one piece

    /**
     * Write one piece.
     *
     * @param ?string $partDir the private folder for the part (0700, outside every workspace); null: the part sits next to the file (terminal)
     * @param ?int $partLimit most bytes of parts in $partDir (RAM folder); null: no limit
     * @param bool $replace true: an existing file with the name is replaced by rename (terminal); false: a taken name is an error (chat)
     * @param bool $secret true: the part and the file are 0600
     * @param ?string $ownerLike a folder whose owner and group the finished file gets (root only)
     * @return array{status:string,message?:string,filename?:string,bytes?:int,complete?:bool}
     */
    public static function write(
        ?string $partDir,
        string $dir,
        string $name,
        string $b64,
        string $uploadId,
        int $index,
        int $total,
        int $maxBytes = 0,
        bool $linkIntoPlace = true,
        ?int $partLimit = null,
        bool $replace = false,
        bool $secret = false,
        ?string $ownerLike = null
    ): array {
        $fail = static fn(string $message): array => ['status' => 'error', 'message' => $message];
        if (preg_match('/^[0-9a-f]{16}$/iD', $uploadId) !== 1) return $fail('Invalid upload id');
        if ($total < 1 || $index < 0 || $index >= $total) return $fail('Invalid chunk index');
        if ($name === '' || $name === '.' || $name === '..' || strpbrk($name, "/\0") !== false || strlen($name) > 255) return $fail('Invalid filename');
        $dir = rtrim($dir, '/');
        $ds = @lstat($dir);
        if ($ds === false || ((int)$ds['mode'] & 0170000) !== 0040000) return $fail('Path validation failed: ' . $dir);

        $id = strtolower($uploadId);
        $dest = $dir . '/' . $name;
        if ($partDir === null) {
            $part = $dest . '.part-' . $uploadId;
            $idx = $part . '.idx';
            $holder = $dir;
        } else {
            $partDir = rtrim($partDir, '/');
            if ($partDir === '' || is_link($partDir)) return $fail('Failed to open the upload for writing');
            if (!is_dir($partDir) && !@mkdir($partDir, 0700, true) && !is_dir($partDir)) return $fail('Failed to open the upload for writing');
            $ps = @lstat($partDir);
            if ($ps === false || ((int)$ps['mode'] & 0170000) !== 0040000) return $fail('Failed to open the upload for writing');
            if (function_exists('posix_geteuid') && (int)$ps['uid'] !== posix_geteuid()) return $fail('Failed to open the upload for writing');
            @chmod($partDir, 0700);
            $part = $partDir . '/' . $id . '.part';
            $idx = $partDir . '/' . $id . '.idx';
            $holder = $partDir;
        }
        $drop = static function () use ($part, $idx): void { @unlink($part); @unlink($idx); };

        $data = null;
        if ($index === 0) {
            if ($partDir !== null) self::sweepParts($partDir, time());
            $drop();
            $data = base64_decode($b64, true);
            if ($data === false) return $fail('Invalid base64 data in chunk');
            // The disk must hold the whole file before the first piece. The file is at least (pieces - 1) full pieces and one byte.
            $need = ($total - 1) * strlen($data) + 1;
            if ($partLimit !== null && $need > $partLimit) return $fail(self::ramWords());
            $free = @disk_free_space($holder);
            if ($partLimit === null && $free !== false && $free < $need + self::MIN_FREE_BYTES) {
                return $fail(self::WORDS_NO_SPACE);
            }
        } else {
            $raw = is_file($idx) && !is_link($idx) ? trim((string)@file_get_contents($idx)) : '';
            if ($raw === '' || !ctype_digit($raw) || $index !== (int)$raw + 1) {
                $drop();
                return $fail('Chunk received out of order. Restart the upload.');
            }
            $data = base64_decode($b64, true);
            if ($data === false) { $drop(); return $fail('Invalid base64 data in chunk'); }
        }
        if ($partLimit !== null && $partDir !== null) {
            $used = 0;
            foreach (scandir($partDir) ?: [] as $entry) {
                if (preg_match('/^[0-9a-f]{16}\.part$/D', $entry) !== 1 || $entry === $id . '.part') continue;
                $other = $partDir . '/' . $entry;
                $m = @filemtime($other);
                if (is_link($other) || ($m !== false && $m < time() - self::RAM_STALE_SECONDS)) {
                    // No progress for 10 minutes: the upload is stopped. Its part goes and does not count.
                    @unlink($other);
                    @unlink(substr($other, 0, -5) . '.idx');
                    continue;
                }
                $used += (int)@filesize($other);
            }
            $mine = $index === 0 ? 0 : (int)@filesize($part);
            if ($used + $mine + strlen($data) > $partLimit) { $drop(); return $fail(self::ramWords()); }
        }

        // The part opens without a link. A new part is exclusive. A growing part must be the file that its name shows now.
        if ($index > 0) {
            // Never open a name that is not a normal file: an open of a link to a missing file would make that file.
            $pre = @lstat($part);
            if ($pre === false || ((int)$pre['mode'] & 0170000) !== 0100000) { $drop(); return $fail('Failed to open the upload for writing'); }
            // A part next to the file (terminal upload) must have one name only. A second name is a hard link to or from another file.
            if ($partDir === null && (int)$pre['nlink'] !== 1) { $drop(); return $fail('Failed to open the upload for writing'); }
        }
        $oldUmask = umask();
        umask($secret || $partDir !== null ? 0077 : $oldUmask);
        $fp = $index === 0 ? @fopen($part, 'xb') : @fopen($part, 'ab');
        umask($oldUmask);
        if (!is_resource($fp)) { $drop(); return $fail('Failed to open the upload for writing'); }
        $fs = fstat($fp);
        $pl = @lstat($part);
        if ($fs === false || $pl === false || ((int)$pl['mode'] & 0170000) !== 0100000 || $fs['ino'] !== $pl['ino'] || $fs['dev'] !== $pl['dev']
            || ($partDir === null && (int)$fs['nlink'] !== 1)) {
            fclose($fp);
            // The name is not the file that was opened (a link, or a swapped file). Nothing was written. Only an own part is removed.
            if ($pl !== false) @unlink($part);
            @unlink($idx);
            return $fail('Failed to open the upload for writing');
        }
        $written = fwrite($fp, $data);
        fclose($fp);
        if ($written === false || $written !== strlen($data)) { $drop(); return $fail('Failed to write chunk to disk'); }
        clearstatcache(true, $part);
        if ($maxBytes > 0 && (int)@filesize($part) > $maxBytes) {
            $drop();
            return $fail('This upload is larger than the configured limit.');
        }
        @unlink($idx);
        $ih = @fopen($idx, 'xb');
        if (!is_resource($ih)) { $drop(); return $fail('Failed to write chunk to disk'); }
        fwrite($ih, (string)$index);
        fclose($ih);
        if ($index + 1 < $total) return ['status' => 'ok', 'filename' => $name, 'complete' => false];

        // The last piece. In the private folder the mode and the owner are set before the file moves.
        if ($partDir !== null) {
            @chmod($part, $secret ? 0600 : 0644);
            if ($ownerLike !== null) self::matchOwner($part, $ownerLike);
        }
        if ($replace) {
            if (!@rename($part, $dest)) { $drop(); return $fail('Failed to finalize the upload'); }
            @unlink($idx);
        } else {
            if (@lstat($dest) !== false) { $drop(); return $fail('A file with this name is already in the folder chat-files. Add the file again.'); }
            $placed = ($linkIntoPlace && @link($part, $dest)) || self::copyExclusive($part, $dest, $ownerLike, $secret);
            if (!$placed) { $drop(); return $fail('Failed to finalize the upload'); }
            $drop();
        }
        clearstatcache(true, $dest);
        return ['status' => 'ok', 'filename' => $name, 'bytes' => (int)@filesize($dest), 'complete' => true];
    }

    public static function ramWords(): string
    {
        return 'This file is too big to upload now. The plugin has no disk folder for the parts of an upload, and its memory folder holds only 32 MB. '
            . 'A person can set a home storage folder on a pool in Settings (Storage). Then add the file again.';
    }

    /** Copy a finished part to a new file that does not exist yet. A name that is taken, also a link, fails. */
    private static function copyExclusive(string $from, string $dest, ?string $ownerLike, bool $secret): bool
    {
        $oldUmask = umask($secret ? 0077 : 0022);
        $out = @fopen($dest, 'xb');
        umask($oldUmask);
        if (!is_resource($out)) return false;
        $os = fstat($out);
        $ol = @lstat($dest);
        $in = @fopen($from, 'rb');
        $ok = is_resource($in) && $os !== false && $ol !== false && ((int)$ol['mode'] & 0170000) === 0100000
            && $os['ino'] === $ol['ino'] && $os['dev'] === $ol['dev'];
        if ($ok) {
            $copied = stream_copy_to_stream($in, $out);
            clearstatcache(true, $from);
            $ok = $copied !== false && $copied === (int)@filesize($from);
        }
        if (is_resource($in)) fclose($in);
        $closed = fclose($out);
        if (!$ok || !$closed) {
            // Remove the new file only when the name still holds the file that this call made.
            $now = @lstat($dest);
            if ($os !== false && $now !== false && $now['ino'] === $os['ino'] && $now['dev'] === $os['dev']) @unlink($dest);
            return false;
        }
        if ($ownerLike !== null) self::matchOwner($dest, $ownerLike);
        return true;
    }
}
