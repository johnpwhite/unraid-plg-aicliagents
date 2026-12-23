<?php
/**
 * <module_context>
 *     <name>FlashDataMigration</name>
 *     <description>The host-side move of the plugin's writable flash state from the top of the flash folder into its data sub-folder (docs/specs/SHFS_RECURSIVE_READ_GUARD.md, "Flash data folder and protection records", Forgejo #1009). It also reconciles a name that a long-running old process writes at the top again after the move (for example an MCP or Relay process that started before a session-safe promote and keeps its old path until it restarts).</description>
 *     <dependencies>SecretPaths (flashRoot, flashTopWritable, DATA_DIR, GUARD_DIR, DATA_NAMES, RW_DIRS)</dependencies>
 *     <constraints>Runs on the host only. Inside a hidden view the flash folder is read-only and the run does nothing. One run at a time (a non-blocking flock in the guard folder, which the view keeps read-only). A host-only marker `guard/.migrated` holds the boot id of the last complete run: a cheap check (one folder listing and one small read) skips the work when nothing is left at the top. Never deletes data: a replaced copy is renamed to `.pre-reconcile-<time>` or `.legacy-<time>`. Never follows a link. A copy that is the fallback of a rename is checked by sha256, keeps the mode, and counts as moved only when the source was removed. A stale `.migrating-*` file of an earlier run is removed at the start of the next run.</constraints>
 * </module_context>
 */

namespace AICliAgents\Services;

final class FlashDataMigration
{
    /** @var string|null boot id (test seam) */
    public static ?string $bootIdForTests = null;

    public static function bootId(): string
    {
        if (self::$bootIdForTests !== null) return self::$bootIdForTests;
        $id = @file_get_contents('/proc/sys/kernel/random/boot_id');
        return is_string($id) && trim($id) !== '' ? trim($id) : 'no-boot-id';
    }

    /** Is this top-level name one of the moved names, or a sibling of one (`<name>.bak`)? A temporary file of a writer is not. */
    public static function matches(string $entry): bool
    {
        if ($entry === '' || $entry === '.' || $entry === '..' || $entry === SecretPaths::DATA_DIR || $entry === SecretPaths::GUARD_DIR) return false;
        // The temporary names of AtomicWriteService (`<name>.tmp.<pid>.<time>`), of the fallback copy and of other writers.
        if (strpos($entry, '.tmp.') !== false || substr($entry, -4) === '.tmp' || substr($entry, -10) === '.aicli-tmp'
            || strncmp($entry, '.migrating-', 11) === 0 || strpos($entry, '.pre-reconcile-') !== false || strpos($entry, '.legacy-') !== false) return false;
        foreach (SecretPaths::TOP_ONLY_NAMES as $n) {
            if ($entry === $n || strncmp($entry, $n . '.', strlen($n) + 1) === 0) return false; // #1454: host-only, never moved
        }
        foreach (SecretPaths::DATA_NAMES as $n) {
            if ($entry === $n || strncmp($entry, $n . '.', strlen($n) + 1) === 0) return true;
        }
        return false;
    }

    /**
     * @param ?callable $log fn(string $message): void
     * @return array{moved:list<string>,kept:list<string>,reconciled:list<string>,failed:list<string>,skipped:string}
     */
    public static function run(?callable $log = null): array
    {
        $out = ['moved' => [], 'kept' => [], 'reconciled' => [], 'failed' => [], 'skipped' => ''];
        $say = static function (string $m) use ($log): void { if ($log) $log($m); };
        $root = SecretPaths::flashRoot();
        if ($root === '' || $root[0] !== '/' || !is_dir($root) || is_link($root)) { $out['skipped'] = 'no flash folder'; return $out; }
        if (!SecretPaths::flashTopWritable()) { $out['skipped'] = 'read-only (inside a view)'; return $out; }
        $guard = $root . '/' . SecretPaths::GUARD_DIR;
        if (is_link($guard) || (!is_dir($guard) && !@mkdir($guard, 0755, true) && !is_dir($guard))) { $out['skipped'] = 'no guard folder'; return $out; }
        $lock = @fopen($guard . '/.migrate.lock', 'c');
        if ($lock === false) { $out['skipped'] = 'no lock file'; return $out; }
        if (!@flock($lock, LOCK_EX | LOCK_NB)) { fclose($lock); $out['skipped'] = 'locked'; return $out; }
        try {
            $dir = $root . '/' . SecretPaths::DATA_DIR;
            if (is_link($dir) || (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir))) { $out['skipped'] = 'no data folder'; return $out; }
            // Folders that the tools in a view write at their old paths (links into the flash folder keep resolving).
            foreach (SecretPaths::RW_DIRS as $rw) {
                $p = $root . '/' . $rw;
                if (!is_link($p) && !is_dir($p)) @mkdir($p, 0755, true);
            }
            $todo = [];
            foreach ((array)@scandir($root) as $e) {
                if (is_string($e) && self::matches($e)) $todo[] = $e;
            }
            $marker = $guard . '/.migrated';
            $done = is_file($marker) && trim((string)@file_get_contents($marker)) === self::bootId();
            if ($todo === [] && $done) { $out['skipped'] = 'nothing to do'; return $out; }
            // A copy that an earlier run did not finish. The lock is held, so no other run writes one now.
            foreach ((array)@glob($dir . '/.migrating-*') as $stale) {
                if (is_string($stale) && !is_dir($stale)) { @unlink($stale); $say('removed a stale unfinished copy ' . basename($stale) . ' (#1009)'); }
            }
            $ts = gmdate('YmdHis');
            foreach ($todo as $e) self::one($root . '/' . $e, $dir . '/' . $e, $e, $ts, $out, $say);
            if ($out['failed'] === []) {
                $tmp = $marker . '.tmp.' . getmypid();
                if (@file_put_contents($tmp, self::bootId() . "\n") !== false) @rename($tmp, $marker);
            }
            if ($out['moved'] || $out['reconciled'] || $out['kept'] || $out['failed']) {
                $say('flash data move (#1009): moved ' . count($out['moved']) . ', reconciled ' . count($out['reconciled']) . ', kept ' . count($out['kept']) . ', failed ' . count($out['failed']));
            }
        } finally {
            @flock($lock, LOCK_UN);
            fclose($lock);
        }
        return $out;
    }

    /** @param array{moved:list<string>,kept:list<string>,reconciled:list<string>,failed:list<string>,skipped:string} $out */
    private static function one(string $from, string $to, string $name, string $ts, array &$out, callable $say): void
    {
        if (is_link($from)) { $out['kept'][] = $name; $say("kept the link '$name' at the top; a link is never followed (#1009)"); return; }
        if (is_link($to)) { $out['failed'][] = $name; $say("refused '$name': the target in the data folder is a link (#1009)"); return; }
        if (!file_exists($to)) {
            if (self::moveAny($from, $to)) $out['moved'][] = $name; else { $out['failed'][] = $name; $say("could not move '$name' into the data folder (#1009)"); }
            return;
        }
        if (self::reconcile($from, $to, $ts, $say)) $out['reconciled'][] = $name; else { $out['failed'][] = $name; $say("could not reconcile '$name' (#1009)"); }
    }

    /** Move a file or a folder to a path that does not exist. */
    private static function moveAny(string $from, string $to): bool
    {
        if (@rename($from, $to)) return true;
        if (is_file($from) && !is_link($from)) return self::copyMove($from, $to);
        return false;
    }

    /** The fallback of a failed rename: copy to a temporary name, check sha256, keep the mode, rename, then remove the source. */
    private static function copyMove(string $from, string $to): bool
    {
        $tmp = dirname($to) . '/.migrating-' . basename($to);
        @unlink($tmp);
        if (!@copy($from, $tmp)) { @unlink($tmp); return false; }
        if (hash_file('sha256', $from) !== hash_file('sha256', $tmp)) { @unlink($tmp); return false; }
        $perms = @fileperms($from);
        if ($perms !== false) @chmod($tmp, $perms & 07777);
        if (!@rename($tmp, $to)) { @unlink($tmp); return false; }
        if (!@unlink($from)) { @unlink($to); return false; }
        return true;
    }

    /**
     * The name exists at both places. The newer copy is the live one. The replaced or older copy is renamed, never deleted.
     */
    private static function reconcile(string $from, string $to, string $ts, callable $say): bool
    {
        $label = basename($to);
        if (is_dir($from) && is_dir($to) && !is_link($to)) return self::mergeDir($from, $to, $ts, $say);
        if (is_file($from) && is_file($to)) {
            if ((int)@filemtime($from) > (int)@filemtime($to)) {
                $keep = $to . '.pre-reconcile-' . $ts;
                if (!@rename($to, $keep)) return false;
                $say("reconciled '$label': the newer top copy replaced the data copy; the old data copy is kept as " . basename($keep) . ' (#1009)');
                if (self::moveAny($from, $to)) return true;
                @rename($keep, $to);
                return false;
            }
            $keep = $to . '.legacy-' . $ts;
            $say("reconciled '$label': the top copy is older; it is kept as " . basename($keep) . ' (#1009)');
            return self::moveAny($from, $keep);
        }
        $keep = $to . '.legacy-' . $ts;
        $say("reconciled '$label': the kinds differ (file and folder); the top copy is kept as " . basename($keep) . ' (#1009)');
        return self::moveAny($from, $keep);
    }

    /** Merge a folder of the top into the data folder, file by file. The newer file wins. Nothing is deleted. */
    private static function mergeDir(string $from, string $to, string $ts, callable $say): bool
    {
        $ok = true;
        foreach ((array)@scandir($from) as $c) {
            if (!is_string($c) || $c === '.' || $c === '..') continue;
            $f = $from . '/' . $c;
            $t = $to . '/' . $c;
            if (is_link($f)) { $say("kept the link '" . basename($to) . "/$c' at the top; a link is never followed (#1009)"); continue; }
            if (is_link($t)) { $say("refused '" . basename($to) . "/$c': the target is a link (#1009)"); $ok = false; continue; }
            if (!file_exists($t)) {
                if (!self::moveAny($f, $t)) $ok = false;
                continue;
            }
            if (!self::reconcile($f, $t, $ts, $say)) $ok = false;
        }
        if ($ok) @rmdir($from); // only an empty folder goes
        return $ok;
    }
}
