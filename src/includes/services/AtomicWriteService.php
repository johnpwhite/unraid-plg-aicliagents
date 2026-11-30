<?php
/**
 * <module_context>
 *     <name>AtomicWriteService</name>
 *     <description>Crash-safe, race-safe file writes via temp+rename.</description>
 *     <dependencies>none</dependencies>
 *     <constraints>Pure utility. Routes every offender that previously called naked file_put_contents through this helper.</constraints>
 * </module_context>
 */

namespace AICliAgents\Services;

require_once __DIR__ . '/PerfTrace.php';

class AtomicWriteService {
    /** @var array{stage:string,path:string,warning:string}|null Diagnostic for the most recent write in this request. */
    private static ?array $lastFailure = null;

    /**
     * The I/O boundary normally returns only false, which made an OverlayFS
     * ESTALE indistinguishable from disk-full or a permission failure. Keep a
     * request-local diagnostic for callers and logs without exposing PHP
     * warnings to an AJAX response.
     *
     * @return array{stage:string,path:string,warning:string}|null
     */
    public static function lastFailure(): ?array {
        return self::$lastFailure;
    }

    /** True when the last failed operation was an OverlayFS stale-handle error. */
    public static function lastFailureIsStaleHandle(): bool {
        return self::$lastFailure !== null
            && stripos(self::$lastFailure['warning'], 'stale file handle') !== false;
    }

    /** Execute one I/O operation while retaining (rather than emitting) its warning. */
    private static function captureWarning(callable $operation): array {
        $warning = '';
        set_error_handler(static function (int $_severity, string $message) use (&$warning): bool {
            $warning = $message;
            return true;
        });
        try {
            $result = $operation();
        } finally {
            restore_error_handler();
        }
        return [$result, $warning];
    }

    private static function fail(string $stage, string $path, string $warning = ''): bool {
        self::$lastFailure = ['stage' => $stage, 'path' => $path, 'warning' => $warning];
        return false;
    }

    /**
     * Writes $content to $path atomically (temp+rename). Concurrent writers
     * produce distinct tmp paths via getmypid() + microtime, so two PHP-FPM
     * workers racing on the same target file cannot corrupt each other's bytes.
     *
     * Mode and owner (#637): when the target exists, its mode and owner are kept on the
     * replacement file. When it does not exist, $mode (if given, for example 0600 for a
     * vault) is the mode of the new file; without $mode the umask decides. An explicit
     * $mode also wins over the mode of an existing file.
     *
     * Returns true on success, false on any I/O failure (caller should log).
     */
    public static function write(string $path, string $content, ?int $mode = null): bool {
        self::$lastFailure = null;
        // #151 (mvp-dmoe): rename() REPLACES a symlink target rather than writing
        // through it, so a managed file the user linked into their config repo (e.g.
        // ~/.claude/CLAUDE.md -> dotfiles repo) silently becomes a plain file the first
        // time a projector writes it, and the repo quietly stops receiving edits.
        // Resolve a live link to its real target so the temp file lands beside the
        // target and renames ONTO it, keeping the link. A dangling link (realpath
        // false) falls through and is replaced, matching the previous behaviour.
        // #1009: a path in the flash data folder (a helper can write there) is never resolved through a link and never
        // written through one: refuse when the folder, a folder below it or the target is a link.
        $inData = SecretPaths::isUnderFlashData($path);
        if ($inData && SecretPaths::linkInFlashDataPath($path)) {
            return self::fail('link', $path, 'a link in the flash data folder path');
        }
        if (!$inData && is_link($path)) {
            $real = realpath($path);
            if ($real !== false) $path = $real;
        }
        $dir = dirname($path);
        if (!is_dir($dir)) {
            [$made, $warning] = self::captureWarning(static fn() => mkdir($dir, 0755, true));
            if (!$made && !is_dir($dir)) return self::fail('mkdir', $path, $warning);
        }

        $tmpPath = $path . '.tmp.' . getmypid() . '.' . str_replace('.', '', (string)microtime(true));

        // Bug #770 channel-persist flake: file_put_contents is fine in theory
        // (it doesn't return until all bytes are in the kernel), but on a
        // load-stressed Flash FS we still saw cross-process visibility lag
        // after a successful save. The explicit fopen + stream_set_write_buffer
        // path makes the buffer policy unambiguous (no userland buffer at all,
        // bytes go straight to the kernel on every fwrite), and pairing it
        // with an explicit fflush+fsync before close gives durability before
        // the rename.
        // #637: remember what the replaced file looked like. Read before the rename.
        $keepMode = null; $keepUid = null; $keepGid = null;
        if (is_file($path)) {
            $st = @stat($path);
            if (is_array($st)) {
                $keepMode = $st['mode'] & 07777;
                $keepUid = $st['uid'];
                $keepGid = $st['gid'];
            }
        }
        // A file that must be private never exists with a loose mode, not even for the
        // moment between fopen and chmod.
        $oldUmask = ($mode !== null || $keepMode !== null) ? umask(0077) : null;
        // In the data folder the temporary file is created exclusively ('x' never follows a link at the temp name).
        [$fh, $warning] = self::captureWarning(static fn() => fopen($tmpPath, $inData ? 'x' : 'w'));
        if ($oldUmask !== null) umask($oldUmask);
        if ($fh === false) {
            return self::fail('fopen', $path, $warning);
        }
        if ($inData && (is_link($tmpPath) || SecretPaths::linkInFlashDataPath($path))) {
            fclose($fh);
            @unlink($tmpPath);
            return self::fail('link', $path, 'a link appeared in the flash data folder path');
        }
        stream_set_write_buffer($fh, 0);
        [$written, $warning] = self::captureWarning(static fn() => fwrite($fh, $content));
        if ($written === false || $written !== strlen($content)) {
            fclose($fh);
            @unlink($tmpPath);
            return self::fail('fwrite', $path, $warning);
        }
        [$flushed, $warning] = self::captureWarning(static fn() => fflush($fh));
        if (!$flushed) {
            fclose($fh);
            @unlink($tmpPath);
            return self::fail('fflush', $path, $warning);
        }
        if (function_exists('fsync')) {
            @fsync($fh); // Best effort: some supported filesystems do not implement it.
        }
        fclose($fh);

        $finalMode = $mode ?? $keepMode;
        if ($finalMode !== null) @chmod($tmpPath, $finalMode);
        if ($keepUid !== null && function_exists('posix_geteuid') && posix_geteuid() === 0) {
            @chown($tmpPath, $keepUid);
            @chgrp($tmpPath, $keepGid);
        }

        [$renamed, $warning] = self::captureWarning(static fn() => rename($tmpPath, $path));
        if (!$renamed) {
            @unlink($tmpPath);
            return self::fail('rename', $path, $warning);
        }

        // Flash durability: writes under /boot/ (the FAT32 USB) otherwise sit in
        // the OS page cache and have been lost across reboots that didn't cleanly
        // flush — e.g. secrets.cfg / the plugin .cfg / the .plg reverting to an
        // older state on the test box. fsync above flushed the temp file's data;
        // the rename + directory metadata still need flushing, and FAT32 has no
        // journal to recover from. Flush the whole filesystem the file lives on
        // (cheap — /boot is tiny). RAM-overlay writes (~/.aicli/... under /tmp)
        // are deliberately excluded — syncing RAM is pointless and they're frequent.
        if (strncmp($path, '/boot/', 6) === 0) {
            self::syncFilesystem($path);
        }

        return true;
    }


    /** @var int|null test seam: fail the write after this many bytes, as a full disk does (honoured in test mode only) */
    public static ?int $failAfterBytesForTests = null;
    /** @var bool test seam: skip the final cut, to read the file in its in-between state (honoured in test mode only) */
    public static bool $skipCutForTests = false;

    /**
     * #1148: write a file IN PLACE, on the same inode. Use it ONLY for a file that a protected helper's view binds over as a
     * single file (the vault, `secrets.cfg`). A rename onto such a file removes the bind in every other mount space
     * (Linux 3.18 and later), so the helper would see the real file again. write() above renames; this method never does.
     *
     * Order of the steps, so that no state of the file is wrong and a full disk cannot damage it:
     *   1. Take an exclusive lock on the file (readers of the vault take a shared lock, SecretService::readIniFile).
     *   2. Keep the old text in memory.
     *   3. Size the file to the longer of the old and the new length BEFORE any byte changes. A full disk fails here, and the
     *      old text is still whole. (On the boot flash, a grown file is reserved at once.)
     *   4. Write the new text, padded to the old length with spaces when it is shorter. So the file reads as the NEW map in
     *      every state: no old tail stays behind a shorter text, and a value that was removed does not come back.
     *   5. Cut the file to the new length and flush.
     * When a step 3 or 4 fails, the old text is written back and the old length is restored. The result is false.
     * The caller holds the secret-store lock. A link at the path or in the folder is refused (the view's bind follows a
     * link; the preparation of the view refuses one too). Mode 0600 from the first byte.
     */
    public static function writeInPlace(string $path, string $content, int $mode = 0600): bool {
        self::$lastFailure = null;
        $dir = dirname($path);
        if (is_link($path) || is_link($dir)) return self::fail('link', $path, 'a link in the path of an in-place write');
        if (!is_dir($dir)) {
            [$made, $warning] = self::captureWarning(static fn() => mkdir($dir, 0700, true));
            if (!$made && !is_dir($dir)) return self::fail('mkdir', $path, $warning);
        }
        $oldUmask = umask(0077);
        [$fh, $warning] = self::captureWarning(static fn() => fopen($path, 'c+b'));
        umask($oldUmask);
        if ($fh === false) return self::fail('fopen', $path, $warning);
        // The handle must be a regular file, and the same file as the path (no swap between the check and the open).
        $byHandle = @fstat($fh);
        $byPath = @lstat($path);
        if (!is_array($byHandle) || !is_array($byPath) || ($byHandle['mode'] & 0170000) !== 0100000
            || $byHandle['ino'] !== $byPath['ino'] || $byHandle['dev'] !== $byPath['dev']) {
            fclose($fh);
            return self::fail('kind', $path, 'the path is not the regular file that was opened');
        }
        // 1. The exclusive lock, never a blocking one: poll until a deadline.
        $deadline = microtime(true) + 5.0;
        while (!@flock($fh, LOCK_EX | LOCK_NB)) {
            if (microtime(true) >= $deadline) { fclose($fh); return self::fail('lock', $path, 'the file stayed locked'); }
            usleep(10000);
        }
        @chmod($path, $mode);
        stream_set_write_buffer($fh, 0);

        // 2. The old text.
        $oldLen = (int)$byHandle['size'];
        $old = '';
        if ($oldLen > 0) {
            rewind($fh);
            $old = (string)stream_get_contents($fh, $oldLen);
            if (strlen($old) !== $oldLen) { fclose($fh); return self::fail('read', $path, 'the old text could not be read'); }
        }
        $newLen = strlen($content);
        $keep = max($oldLen, $newLen);

        $restore = static function () use ($fh, $old, $oldLen): void {
            if ($oldLen > 0) { @rewind($fh); @fwrite($fh, $old); }
            @ftruncate($fh, $oldLen);
            @fflush($fh);
        };

        // 3. Size first. A full disk fails here and nothing was changed.
        if ($keep > $oldLen) {
            [$grown, $warning] = self::captureWarning(static fn() => ftruncate($fh, $keep));
            if (!$grown) { $restore(); fclose($fh); return self::fail('grow', $path, $warning); }
        }

        // 4. The new text, padded to the old length with spaces. Whitespace lines are blank lines in the INI format.
        $padded = $newLen < $oldLen ? str_pad($content, $oldLen, ' ') : $content;
        $total = strlen($padded);
        rewind($fh);
        $done = 0;
        $limit = (SecretPaths::testMode() && self::$failAfterBytesForTests !== null) ? self::$failAfterBytesForTests : null;
        while ($done < $total) {
            if ($limit !== null && $done >= $limit) { $n = false; $warning = 'test: no space left on device'; }
            else {
                $chunk = substr($padded, $done, $limit !== null ? max(1, $limit - $done) : null);
                [$n, $warning] = self::captureWarning(static fn() => fwrite($fh, $chunk));
            }
            if ($n === false || $n === 0) {
                $restore();
                fclose($fh);
                return self::fail('fwrite', $path, (string)$warning);
            }
            $done += $n;
        }

        // 5. Cut to the new length, flush.
        if ($total > $newLen && !(SecretPaths::testMode() && self::$skipCutForTests)) {
            [$cut, $warning] = self::captureWarning(static fn() => ftruncate($fh, $newLen));
            if (!$cut) {
                $restore();
                fclose($fh);
                return self::fail('ftruncate', $path, $warning);
            }
        }
        [$flushed, $warning] = self::captureWarning(static fn() => fflush($fh));
        if (!$flushed) {
            fclose($fh);
            return self::fail('fflush', $path, $warning);
        }
        if (function_exists('fsync')) @fsync($fh);
        fclose($fh);
        if (strncmp($path, '/boot/', 6) === 0) self::syncFilesystem($path);
        return true;
    }

    /**
     * Flush the OS page cache for the filesystem containing $path (falls back to
     * a global sync). Uses proc_open array form — no shell, no injection surface.
     * Best-effort: any failure is swallowed (the write already succeeded).
     */
    private static function syncFilesystem(string $path): void {
        // NOTEBOOK_HANG_OBSERVABILITY R7: time the whole flush. The wait is NOT shortened.
        $t0 = PerfTrace::start();
        try {
            self::syncFilesystemUntraced($path);
        } finally {
            PerfTrace::point('atomic.sync', $t0, 2000, "path=$path");
        }
    }

    private static function syncFilesystemUntraced(string $path): void {
        $attempts = [['sync', '-f', $path], ['sync']];
        foreach ($attempts as $argv) {
            $proc = @proc_open($argv, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
            if (!is_resource($proc)) continue;
            foreach ([1, 2] as $i) {
                if (isset($pipes[$i]) && is_resource($pipes[$i])) {
                    @stream_get_contents($pipes[$i]);
                    @fclose($pipes[$i]);
                }
            }
            $rc = @proc_close($proc);
            if ($rc === 0) return; // `sync -f <path>` worked — skip the global fallback
        }
    }

    /**
     * JSON convenience: encode + write atomically. Returns false on encode or
     * I/O failure. Callers needing to distinguish should call write() directly.
     */
    /**
     * The managed home root ("…/work/<user>/home") a path sits under, at any depth.
     * Falls back to the nearest ancestor named "home". Null when there is none (#666 R-162).
     */
    public static function homeRootOf(string $path): ?string {
        if (preg_match('#^(.*?/work/[^/]+/home)(?:/|$)#', $path, $m)) return $m[1];
        $probe = dirname($path);
        while ($probe !== '/' && $probe !== '' && $probe !== '.') {
            if (basename($probe) === 'home') return $probe;
            $probe = dirname($probe);
        }
        return null;
    }

    /** The directories above $file that do not exist yet, outermost first. */
    public static function missingAncestors(string $file): array {
        $missing = [];
        $dir = dirname($file);
        while ($dir !== '/' && $dir !== '' && $dir !== '.' && !is_dir($dir)) {
            array_unshift($missing, $dir);
            $dir = dirname($dir);
        }
        return $missing;
    }

    /**
     * A root web request writes into a home that belongs to the session user. Give the
     * file itself, and each directory this write created, to the home owner so the agent
     * can rewrite its own config. Best-effort, never fatal; a root-owned home needs nothing.
     */
    public static function chownToHomeOwner(string $file, array $createdDirs = []): void {
        if (!function_exists('posix_geteuid') || posix_geteuid() !== 0) return;
        $home = self::homeRootOf($file);
        if ($home === null) return;
        $st = @stat($home);
        if (!is_array($st) || (int)$st['uid'] === 0) return;
        $uid = (int)$st['uid']; $gid = (int)$st['gid'];
        foreach ($createdDirs as $d) { @chown($d, $uid); @chgrp($d, $gid); }
        @chown($file, $uid); @chgrp($file, $gid);
    }

    public static function writeJson(string $path, $data, int $flags = JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE): bool {
        $json = json_encode($data, $flags);
        if ($json === false) {
            return false;
        }
        return self::write($path, $json);
    }
}
