<?php
/**
 * <module_context>
 *     <name>WorkspaceMoveStaging</name>
 *     <description>docs/specs/WORKSPACE_MOVE_BETWEEN_SERVERS.md, "Transport" and "Staging and paths": the
 *     target side of the chunk protocol. The package is a stream cut into chunks of 8 MiB. Each chunk has an
 *     index and a SHA-256. The target writes a chunk to
 *     `&lt;pool&gt;/appdata/aicliagents/move-staging/&lt;move_id&gt;/chunk-NNNNNNNN.part` and answers with the next
 *     index it needs, so a dropped connection resumes where it stopped. A staging folder that is 24 hours
 *     old is swept.</description>
 *     <dependencies>PoolPathService, AtomicWriteService</dependencies>
 *     <constraints>Never a new top-level folder on a pool (the staging root is inside the existing
 *     `appdata` share). Never `/mnt/user` and never another FUSE or remote path. A chunk is written to a
 *     temporary name and renamed. Test seam: env AICLI_MOVE_STAGING_ROOT replaces the root (the forbidden
 *     paths still apply).</constraints>
 * </module_context>
 */

namespace AICliAgents\Services;

final class WorkspaceMoveStaging {
    const CHUNK_BYTES = 8388608;            // 8 MiB
    const STALE_SECONDS = 86400;            // 24 hours
    const MAX_TOTAL_BYTES = 4398046511104;  // 4 TiB sanity cap
    const FREE_MARGIN = 268435456;          // 256 MiB left free after the staging copy
    const FORBIDDEN = ['user', 'user0', 'remotes', 'disks', 'addons', 'rootshare'];

    public static function validMoveId(string $id): bool { return (bool)preg_match('/^mv_[a-f0-9]{16}$/D', $id); }

    /** True when $path is under a place that staging must never use. */
    public static function forbidden(string $path): bool {
        $mnt = PoolPathService::mntRoot();
        if ($path === '' || $path[0] !== '/' || strpos($path, '..') !== false) return true;
        foreach (self::FORBIDDEN as $f) {
            $p = "$mnt/$f";
            if ($path === $p || strpos($path, $p . '/') === 0) return true;
        }
        foreach (['/mnt/user', '/mnt/user0', '/boot'] as $p) {
            if ($path === $p || strpos($path, $p . '/') === 0) return true;
        }
        return false;
    }

    /**
     * The staging root for a chosen target folder: `<pool>/appdata/aicliagents/move-staging`. The pool is the
     * pool of the folder (a cache-only user share resolves to its pool path); a folder that gives no pool
     * falls back to the `cache` pool. Null when no pool with an existing `appdata` share is found.
     */
    public static function rootFor(string $targetFolder): ?string {
        $seam = getenv('AICLI_MOVE_STAGING_ROOT');
        if ($seam !== false && $seam !== '') {
            $r = rtrim($seam, '/');
            return self::forbidden($r) ? null : $r;
        }
        $mnt = PoolPathService::mntRoot();
        // The folder may not exist yet: the nearest folder above it that resolves to a pool path decides.
        $resolved = $targetFolder;
        for ($p = $targetFolder; $p !== '' && $p !== '/' && $p !== '.'; $p = dirname($p)) {
            $r = PoolPathService::resolvePoolPath($p);
            if ($r !== null) { $resolved = $r; break; }
        }
        $pool = '';
        if (preg_match('#^' . preg_quote($mnt, '#') . '/([A-Za-z0-9_.-]+)(?:/|$)#', $resolved, $m) && !in_array($m[1], self::FORBIDDEN, true)) $pool = $m[1];
        $candidates = $pool !== '' ? [$pool, 'cache'] : ['cache'];
        foreach ($candidates as $p) {
            if (is_dir("$mnt/$p/appdata")) {
                $root = "$mnt/$p/appdata/aicliagents/move-staging";
                return self::forbidden($root) ? null : $root;
            }
        }
        return null;
    }

    public static function dir(string $root, string $moveId): ?string {
        if (!self::validMoveId($moveId) || self::forbidden($root)) return null;
        return rtrim($root, '/') . '/' . $moveId;
    }

    private static function metaFile(string $dir): string { return $dir . '/meta.json'; }

    /** @return array<string,mixed>|null */
    public static function meta(string $root, string $moveId): ?array {
        $d = self::dir($root, $moveId);
        if ($d === null || !is_file(self::metaFile($d))) return null;
        $m = json_decode((string)@file_get_contents(self::metaFile($d)), true);
        return is_array($m) ? $m : null;
    }

    private static function saveMeta(string $dir, array $m): bool {
        $m['updated_at'] = time();
        return AtomicWriteService::writeJson(self::metaFile($dir), $m);
    }

    /**
     * Open a staging folder. The size check: the declared bytes plus a margin must fit in the free space of the
     * staging pool. Returns {ok, error?, next_index, dir}.
     *
     * @param array<string,mixed> $info {peer_id, manifest_hash, files_bytes}
     */
    public static function begin(string $root, string $moveId, array $info, ?int $freeBytes = null): array {
        $dir = self::dir($root, $moveId);
        if ($dir === null) return ['ok' => false, 'error' => 'bad_staging_path'];
        $bytes = (int)($info['files_bytes'] ?? -1);
        if ($bytes < 0 || $bytes > self::MAX_TOTAL_BYTES) return ['ok' => false, 'error' => 'bad_size'];
        $existing = self::meta($root, $moveId);
        if ($existing !== null) {
            // The same move asking again (a resume): same peer and same manifest only.
            if (($existing['peer_id'] ?? '') !== ($info['peer_id'] ?? '') || ($existing['manifest_hash'] ?? '') !== ($info['manifest_hash'] ?? '')) {
                return ['ok' => false, 'error' => 'move_id_in_use'];
            }
            return ['ok' => true, 'next_index' => self::nextIndex($dir, $existing), 'dir' => $dir, 'resumed' => true];
        }
        $free = $freeBytes ?? self::freeBytesNear($root);
        if ($free !== null && $free < $bytes + self::FREE_MARGIN) return ['ok' => false, 'error' => 'no_space', 'free_bytes' => $free, 'needed_bytes' => $bytes + self::FREE_MARGIN];
        if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) return ['ok' => false, 'error' => 'staging_not_writable'];
        $meta = [
            'move_id' => $moveId, 'peer_id' => (string)($info['peer_id'] ?? ''), 'manifest_hash' => (string)($info['manifest_hash'] ?? ''),
            'files_bytes' => $bytes, 'chunk_bytes' => self::CHUNK_BYTES, 'next_index' => 0, 'received_bytes' => 0,
            'state' => 'receiving', 'created_at' => time(),
        ];
        if (!self::saveMeta($dir, $meta)) return ['ok' => false, 'error' => 'staging_not_writable'];
        return ['ok' => true, 'next_index' => 0, 'dir' => $dir];
    }

    /** Free bytes of the nearest existing folder of $root, or null when unknown. */
    private static function freeBytesNear(string $root): ?int {
        $p = $root;
        while ($p !== '' && $p !== '/' && !is_dir($p)) $p = dirname($p);
        $f = $p !== '' ? @disk_free_space($p) : false;
        return $f === false ? null : (int)$f;
    }

    private static function chunkFile(string $dir, int $index): string { return sprintf('%s/chunk-%08d.part', $dir, $index); }

    /** The first index that is not on disk, starting from the saved pointer (checked, never trusted). */
    private static function nextIndex(string $dir, array $meta): int {
        $i = max(0, (int)($meta['next_index'] ?? 0) - 1);
        while ($i > 0 && !is_file(self::chunkFile($dir, $i - 1))) $i--;
        while (is_file(self::chunkFile($dir, $i))) $i++;
        return $i;
    }

    /**
     * Store one chunk. Answers {ok, next_index} or {ok:false, error, next_index}. A chunk that arrived before
     * is accepted again when its bytes are the same (idempotent resume). A gap is refused with the index that is
     * needed. A checksum or size mismatch is refused and nothing is written.
     */
    public static function putChunk(string $root, string $moveId, int $index, string $sha256, string $bytes): array {
        $dir = self::dir($root, $moveId);
        $meta = self::meta($root, $moveId);
        if ($dir === null || $meta === null) return ['ok' => false, 'error' => 'unknown_move'];
        if (($meta['state'] ?? '') !== 'receiving') return ['ok' => false, 'error' => 'not_receiving', 'next_index' => self::nextIndex($dir, $meta)];
        $next = self::nextIndex($dir, $meta);
        if ($index < 0) return ['ok' => false, 'error' => 'bad_index', 'next_index' => $next];
        $len = strlen($bytes);
        if ($len < 1 || $len > self::CHUNK_BYTES) return ['ok' => false, 'error' => 'bad_chunk_size', 'next_index' => $next];
        if (!preg_match('/^[a-f0-9]{64}$/D', $sha256) || !hash_equals($sha256, hash('sha256', $bytes))) {
            return ['ok' => false, 'error' => 'checksum_mismatch', 'next_index' => $next];
        }
        if ($index > $next) return ['ok' => false, 'error' => 'gap', 'next_index' => $next];
        if ($index < $next) {
            // Already stored: accept a repeat only when the bytes are the same.
            $same = is_file(self::chunkFile($dir, $index)) && hash_file('sha256', self::chunkFile($dir, $index)) === $sha256;
            return $same ? ['ok' => true, 'next_index' => $next, 'duplicate' => true] : ['ok' => false, 'error' => 'chunk_conflict', 'next_index' => $next];
        }
        $received = (int)($meta['received_bytes'] ?? 0) + $len;
        if ($received > (int)$meta['files_bytes'] + self::tarSlack((int)$meta['files_bytes'])) return ['ok' => false, 'error' => 'over_declared_size', 'next_index' => $next];
        if (!AtomicWriteService::write(self::chunkFile($dir, $index), $bytes, 0600)) return ['ok' => false, 'error' => 'staging_not_writable', 'next_index' => $next];
        $meta['next_index'] = $index + 1;
        $meta['received_bytes'] = $received;
        self::saveMeta($dir, $meta);
        return ['ok' => true, 'next_index' => $index + 1];
    }

    /** The stream is a tar of the files plus headers and the meta files: allow 10 percent and 64 MiB. */
    private static function tarSlack(int $filesBytes): int { return (int)($filesBytes / 10) + 67108864; }

    /** @return array{ok:bool,next_index:int,received_bytes:int,state:string,error?:string} */
    public static function status(string $root, string $moveId): array {
        $dir = self::dir($root, $moveId);
        $meta = self::meta($root, $moveId);
        if ($dir === null || $meta === null) return ['ok' => false, 'error' => 'unknown_move', 'next_index' => 0, 'received_bytes' => 0, 'state' => ''];
        return ['ok' => true, 'next_index' => self::nextIndex($dir, $meta), 'received_bytes' => (int)$meta['received_bytes'], 'state' => (string)$meta['state']];
    }

    /**
     * Commit: the source says how many chunks and bytes the stream has and its SHA-256. The target checks that
     * every chunk is on disk, the byte count, and the hash of the whole stream. State becomes `received`.
     * (Phase 5, install, reads the chunks in order; it is built in a later slice.)
     */
    public static function commit(string $root, string $moveId, int $chunks, int $streamBytes, string $streamSha256): array {
        $dir = self::dir($root, $moveId);
        $meta = self::meta($root, $moveId);
        if ($dir === null || $meta === null) return ['ok' => false, 'error' => 'unknown_move'];
        $next = self::nextIndex($dir, $meta);
        if ($chunks < 1 || $next !== $chunks) return ['ok' => false, 'error' => 'chunks_missing', 'next_index' => $next];
        $ctx = hash_init('sha256');
        $total = 0;
        for ($i = 0; $i < $chunks; $i++) {
            $f = self::chunkFile($dir, $i);
            $size = (int)@filesize($f);
            if ($size < 1 || ($i < $chunks - 1 && $size !== self::CHUNK_BYTES)) return ['ok' => false, 'error' => 'bad_chunk_size', 'next_index' => $i];
            $h = @fopen($f, 'rb');
            if ($h === false) return ['ok' => false, 'error' => 'chunk_unreadable', 'next_index' => $i];
            hash_update_stream($ctx, $h);
            fclose($h);
            $total += $size;
        }
        if ($total !== $streamBytes) return ['ok' => false, 'error' => 'size_mismatch', 'next_index' => $next];
        if (!hash_equals($streamSha256, hash_final($ctx))) return ['ok' => false, 'error' => 'stream_checksum_mismatch', 'next_index' => $next];
        $meta['state'] = 'received';
        $meta['chunks'] = $chunks; $meta['stream_bytes'] = $streamBytes; $meta['stream_sha256'] = $streamSha256;
        self::saveMeta($dir, $meta);
        return ['ok' => true, 'chunks' => $chunks, 'stream_bytes' => $streamBytes];
    }

    /** Set the staging state (`received`, `installing`, ...) and merge extra fields. False when the folder is unknown. */
    public static function setState(string $root, string $moveId, string $state, array $extra = []): bool {
        $dir = self::dir($root, $moveId);
        $meta = self::meta($root, $moveId);
        if ($dir === null || $meta === null) return false;
        return self::saveMeta($dir, ['state' => $state] + $extra + $meta);
    }

    /**
     * The chunk files of a committed stream, in order. Empty when the move is not in state `received` or
     * `installing`, or when a chunk is missing.
     *
     * @return list<string>
     */
    public static function chunkFiles(string $root, string $moveId): array {
        $dir = self::dir($root, $moveId);
        $meta = self::meta($root, $moveId);
        if ($dir === null || $meta === null || !in_array((string)($meta['state'] ?? ''), ['received', 'installing'], true)) return [];
        $out = [];
        for ($i = 0, $n = (int)($meta['chunks'] ?? 0); $i < $n; $i++) {
            $f = self::chunkFile($dir, $i);
            if (!is_file($f)) return [];
            $out[] = $f;
        }
        return $out;
    }

    /** Remove one staging folder (an abort, or the sweep). Only a folder named mv_<16 hex> inside the root. */
    public static function remove(string $root, string $moveId): bool {
        $dir = self::dir($root, $moveId);
        if ($dir === null || !is_dir($dir)) return false;
        foreach (glob($dir . '/*') ?: [] as $f) { if (is_file($f)) @unlink($f); }
        return @rmdir($dir);
    }

    /**
     * Sweep: remove staging folders not touched for 24 hours. A folder in state `installing` stays. Returns the
     * ids removed.
     *
     * @return list<string>
     */
    public static function sweep(string $root, ?int $now = null): array {
        $now = $now ?? time();
        $gone = [];
        if (self::forbidden($root) || !is_dir($root)) return $gone;
        foreach (glob(rtrim($root, '/') . '/mv_*', GLOB_ONLYDIR) ?: [] as $d) {
            $id = basename($d);
            if (!self::validMoveId($id)) continue;
            $m = self::meta($root, $id);
            $updated = (int)($m['updated_at'] ?? @filemtime($d));
            if (($m['state'] ?? '') === 'installing') continue;
            if ($now - $updated >= self::STALE_SECONDS && self::remove($root, $id)) $gone[] = $id;
        }
        return $gone;
    }
}
