<?php
declare(strict_types=1);

/**
 * <module_context>
 *     <name>HistoryArchiveOpencode2</name>
 *     <description>Old conversations of OpenCode 2 are rows in one database (docs/specs/WORK_WHEN_STOPPED.md A5 to A7, Forgejo #1599). This class
 *     moves them to the archive folder with the commands of OpenCode 2 itself: export, check the export, delete. Bring back is its import.
 *     The deletes need no stop. The file gets smaller later (HistoryShrinkTask).</description>
 *     <dependencies>HistoryStoreService (what a person keeps), AgentRegistry (the program), AtomicWriteService, jq, gzip</dependencies>
 *     <constraints>The database is only read here; every change is a command of OpenCode 2. Nothing is deleted before its export is in the archive and
 *     has the same number of messages. A delete also takes the child conversations, so each child is exported first.</constraints>
 * </module_context>
 */

namespace AICliAgents\Services;

final class HistoryArchiveOpencode2
{
    public const AGENT = 'opencode2';
    private const DB = '.local/share/opencode2-xdg/data/opencode/opencode.db';
    private const ID = '/^ses_[A-Za-z0-9_-]{1,80}$/D';
    /** One command may take this long, in seconds. */
    private const COMMAND_SECONDS = 180;
    /** A larger conversation stays: the check of its export would need too much memory. */
    private const MAX_BYTES = 268435456;

    /** @var ?callable(list<string>,string):bool test seam: run OpenCode 2 with these arguments; its output goes to the file */
    public static $commandForTests = null;

    /**
     * The conversations older than $days: a top conversation with all its children counts as one, and is as old as its newest part.
     * @return list<array{id:string,ids:list<string>,title:string,updated:int,messages:array<string,int>,bytes:int}>
     */
    public static function selectOld(string $home, int $days, ?int $now = null): array
    {
        $now = $now ?? time();
        $before = $now - max(1, $days) * 86400;
        $kept = array_fill_keys(HistoryStoreService::keptChats($home), true);
        $out = [];
        foreach (self::trees($home) ?? [] as $tree) {
            if ($tree['updated'] >= $before || $tree['busy']) continue;
            foreach ($tree['ids'] as $id) if (isset($kept[$id])) continue 2;
            unset($tree['busy']);
            $out[] = $tree;
        }
        return $out;
    }

    /** @return array{files:int,bytes:int,sessions:int} the same form as HistoryStoreService::summarize() per agent */
    public static function summarize(string $home, int $days, ?int $now = null): array
    {
        $old = self::selectOld($home, $days, $now);
        return ['files' => count($old), 'bytes' => (int)array_sum(array_column($old, 'bytes')), 'sessions' => count($old)];
    }

    /**
     * Move the old conversations to "$base/opencode2/conversations/<id>/". It stops between two conversations at the deadline.
     * @return array{status:string,message:string,moved:int,bytes:int,skipped:list<array{path:string,reason:string}>,left:int}
     */
    public static function archive(string $home, int $days, string $base, int $deadline, ?int $now = null): array
    {
        $res = ['status' => 'ok', 'message' => '', 'moved' => 0, 'bytes' => 0, 'skipped' => [], 'left' => 0];
        $list = self::selectOld($home, $days, $now);
        if ($list === []) return $res;
        $why = self::cannotRun($home);
        if ($why !== null) return ['status' => 'error', 'message' => $why] + $res;
        foreach ($list as $i => $tree) {
            if (time() >= $deadline) { $res['left'] = count($list) - $i; break; }
            $free = (int)@disk_free_space(is_dir($base) ? $base : dirname($base));
            if ($free > 0 && $free < $tree['bytes'] * 3 + 67108864) return ['status' => 'error', 'message' => 'The archive folder has not enough free space for the conversations of OpenCode 2.', 'left' => count($list) - $i] + $res;
            $why = self::archiveOne($home, $tree, self::folder($base) . '/' . $tree['id']);
            if ($why === null) { $res['moved']++; $res['bytes'] += $tree['bytes']; }
            else $res['skipped'][] = ['path' => 'OpenCode 2: ' . ($tree['title'] !== '' ? $tree['title'] : $tree['id']), 'reason' => $why];
        }
        return $res;
    }

    /** @param array{id:string,ids:list<string>,title:string,updated:int,messages:array<string,int>,bytes:int} $tree @return ?string why it stays */
    private static function archiveOne(string $home, array $tree, string $dir): ?string
    {
        if ($tree['bytes'] > self::MAX_BYTES) return 'it is larger than 256 MB';
        if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) return 'its archive folder could not be made';
        foreach ($tree['ids'] as $id) {
            $why = self::export($home, $id, $tree['messages'][$id], "$dir/$id.json.gz");
            if ($why !== null) return $why;
        }
        // The list of the folder goes last: a folder without it is no archive, and is made again at the next run.
        $meta = ['format' => 1, 'agent' => self::AGENT, 'id' => $tree['id'], 'ids' => $tree['ids'], 'title' => $tree['title'], 'updated' => $tree['updated'],
            'messages' => $tree['messages'], 'bytes' => $tree['bytes'], 'archived' => time(), 'back' => 0];
        if (!AtomicWriteService::writeJson("$dir/conversation.json", $meta)) return 'its list could not be written in the archive';
        // Someone may have opened it while it was copied. The same ids, times and counts must stand now.
        foreach (self::trees($home) ?? [] as $n) {
            if ($n['id'] !== $tree['id']) continue;
            if ($n['busy'] || $n['ids'] !== $tree['ids'] || $n['updated'] !== $tree['updated'] || $n['messages'] !== $tree['messages']) return 'it was used while it was copied';
            if (!self::command($home, ['session', 'delete', $tree['id']], '/dev/null') || self::present($home, $tree['ids']) !== []) return 'OpenCode 2 did not delete it; a copy is in the archive';
            return null;
        }
        return 'it is not in the database any more';
    }

    private static function export(string $home, string $id, int $messages, string $to): ?string
    {
        $part = "$to.part";
        $ok = self::command($home, ['session', 'export', $id], $part) && self::countOf($part, $id) === $messages;
        @chmod($part, 0600);
        $ok = $ok && self::shell('gzip -nf ' . escapeshellarg($part)) && self::shell('gzip -t ' . escapeshellarg("$part.gz")) && @rename("$part.gz", $to);
        if (!$ok) { @unlink($part); @unlink("$part.gz"); return 'its copy was not complete'; }
        return null;
    }

    /** The number of messages in an export of this conversation; -1 when the file is something else. */
    private static function countOf(string $file, string $id): int
    {
        if (!is_file($file) || filesize($file) === 0) return -1;
        $out = (string)@shell_exec('timeout 120 jq -r --arg i ' . escapeshellarg($id) . ' \'if .info.id == $i and (.messages|type) == "array" then (.messages|length) else -1 end\' ' . escapeshellarg($file) . ' 2>/dev/null');
        return preg_match('/^\d+\s*$/D', $out) === 1 ? (int)$out : -1;
    }

    /**
     * Put archived conversations back with the import of OpenCode 2. The archive keeps its copy.
     * @return array{status:string,message:string,restored:int,bytes:int,skipped:list<array{path:string,reason:string}>}
     */
    public static function bringBack(string $home, string $base, int $deadline): array
    {
        $res = ['status' => 'ok', 'message' => '', 'restored' => 0, 'bytes' => 0, 'skipped' => []];
        $list = self::archived($base);
        if ($list === []) return $res;
        $why = self::cannotRun($home);
        if ($why !== null) return ['status' => 'error', 'message' => $why] + $res;
        foreach ($list as $dir => $meta) {
            if (time() >= $deadline) return ['status' => 'error', 'message' => 'The time was over. Start it again for the other conversations of OpenCode 2.'] + $res;
            $why = null;
            $here = array_fill_keys(self::present($home, $meta['ids']), true);
            foreach ($meta['ids'] as $id) {
                if (isset($here[$id])) continue;
                $plain = "$dir/$id.import.json";
                $ok = self::shell('gzip -dc ' . escapeshellarg("$dir/$id.json.gz") . ' > ' . escapeshellarg($plain)) && self::countOf($plain, $id) === $meta['messages'][$id]
                    && self::command($home, ['session', 'import', $plain], '/dev/null') && self::present($home, [$id]) === [$id];
                @unlink($plain);
                if (!$ok) { $why = 'OpenCode 2 did not take it back; the archive still has it'; break; }
            }
            if ($why !== null) { $res['skipped'][] = ['path' => 'OpenCode 2: ' . $meta['title'], 'reason' => $why]; continue; }
            AtomicWriteService::writeJson("$dir/conversation.json", ['back' => time()] + $meta);
            $res['restored']++;
            $res['bytes'] += $meta['bytes'];
        }
        return $res;
    }

    /** @return ?array{files:int,bytes:int} what the archive holds that is not back; null for nothing */
    public static function archivedSummary(string $base): ?array
    {
        $list = self::archived($base);
        return $list === [] ? null : ['files' => count($list), 'bytes' => (int)array_sum(array_column($list, 'bytes'))];
    }

    /** @return array<string,array{ids:list<string>,title:string,messages:array<string,int>,bytes:int}> folder => its list */
    private static function archived(string $base): array
    {
        $out = [];
        foreach (glob(self::folder($base) . '/ses_*/conversation.json') ?: [] as $file) {
            $m = json_decode((string)@file_get_contents($file), true);
            if (!is_array($m) || (int)($m['back'] ?? 0) > 0 || !is_array($m['ids'] ?? null) || !is_array($m['messages'] ?? null)) continue;
            foreach ($m['ids'] as $id) if (!is_string($id) || preg_match(self::ID, $id) !== 1 || !is_int($m['messages'][$id] ?? null)) continue 2;
            $out[dirname($file)] = ['ids' => array_values($m['ids']), 'title' => (string)($m['title'] ?? ''), 'bytes' => (int)($m['bytes'] ?? 0)] + $m;
        }
        return $out;
    }

    private static function folder(string $base): string
    {
        return rtrim($base, '/') . '/' . self::AGENT . '/conversations';
    }

    public static function database(string $home): string
    {
        return rtrim($home, '/') . '/' . self::DB;
    }

    /** Why no command can run for this home; null when it can. */
    private static function cannotRun(string $home): ?string
    {
        if (self::$commandForTests !== null) return null;
        if (!is_executable(self::program())) return 'OpenCode 2 is not installed, so its old conversations stay.';
        // The commands run as root. In the home of another user they would leave files that this user cannot open.
        if (@fileowner(self::database($home)) !== 0) return 'The old conversations of OpenCode 2 stay: its database belongs to another user than root.';
        return null;
    }

    private static function program(): string
    {
        return (string)(AgentRegistry::getRegistry()[self::AGENT]['binary'] ?? '');
    }

    /** @param list<string> $args */
    private static function command(string $home, array $args, string $output): bool
    {
        if (self::$commandForTests !== null) return (bool)(self::$commandForTests)($args, $output);
        $home = rtrim($home, '/'); $x = "$home/.local/share/opencode2-xdg";
        // The same folders as the start of a workspace (aicli-shell.sh, OPENCODE2_XDG).
        $env = ['HOME' => $home, 'PATH' => '/usr/local/bin:/usr/bin:/bin', 'XDG_DATA_HOME' => "$x/data", 'XDG_STATE_HOME' => "$x/state", 'XDG_CONFIG_HOME' => "$x/config",
            'XDG_CACHE_HOME' => "$home/.cache/opencode2-xdg", 'OPENCODE_DISABLE_AUTOUPDATE' => 'true'];
        $cmd = 'cd / && umask 077 && env -i';
        foreach ($env as $k => $v) $cmd .= ' ' . $k . '=' . escapeshellarg($v);
        $cmd .= ' timeout -k 5 ' . self::COMMAND_SECONDS . ' ' . escapeshellarg(self::program());
        foreach ($args as $a) $cmd .= ' ' . escapeshellarg($a);
        return self::shell("$cmd --standalone > " . escapeshellarg($output) . ' 2>/dev/null < /dev/null');
    }

    private static function shell(string $cmd): bool
    {
        exec($cmd, $lines, $rc);
        return $rc === 0;
    }

    /** @param list<string> $ids @return list<string> those that are in the database now */
    private static function present(string $home, array $ids): array
    {
        $db = self::open($home);
        // A database that cannot be read proves no delete: then every one counts as still there.
        if ($db === null) return $ids;
        try {
            $in = implode(',', array_fill(0, count($ids), '?'));
            $q = $db->prepare("SELECT id FROM session_v2 WHERE id IN ($in)");
            foreach ($ids as $i => $id) $q->bindValue($i + 1, $id, SQLITE3_TEXT);
            $rows = $q->execute();
            $have = [];
            while (is_array($r = $rows->fetchArray(SQLITE3_NUM))) $have[(string)$r[0]] = true;
            return array_values(array_filter($ids, static fn(string $id): bool => isset($have[$id])));
        } catch (\Throwable $e) {
            return $ids;
        } finally {
            $db->close();
        }
    }

    /** @return ?list<array{id:string,ids:list<string>,title:string,updated:int,messages:array<string,int>,bytes:int,busy:bool}> null: another layout */
    private static function trees(string $home): ?array
    {
        $db = self::open($home);
        if ($db === null) return null;
        try {
            $rows = $children = $count = $bytes = [];
            // One moment for all questions.
            $db->exec('BEGIN');
            $q = $db->query('SELECT id, parent_id, title, time_updated, COALESCE(time_busy, 0) > COALESCE(time_idle, 0) AS busy FROM session_v2 ORDER BY id');
            while (is_array($r = $q->fetchArray(SQLITE3_ASSOC))) $rows[(string)$r['id']] = $r;
            foreach (['session_message', 'session_part'] as $table) {
                $q = $db->query("SELECT session_id, COUNT(*) AS n, SUM(LENGTH(data)) AS b FROM $table GROUP BY session_id");
                while (is_array($r = $q->fetchArray(SQLITE3_ASSOC))) {
                    $id = (string)$r['session_id'];
                    if ($table === 'session_message') $count[$id] = (int)$r['n'];
                    $bytes[$id] = ($bytes[$id] ?? 0) + (int)$r['b'];
                }
            }
            // Work that waits for a conversation, or starts in it by the clock, keeps it.
            $waits = [];
            foreach (["SELECT DISTINCT session_id FROM session_inbox", "SELECT DISTINCT session_id FROM automation WHERE status = 'active' AND session_id IS NOT NULL"] as $sql) {
                $q = $db->query($sql);
                while (is_array($r = $q->fetchArray(SQLITE3_NUM))) $waits[(string)$r[0]] = true;
            }
            $db->exec('COMMIT');
        } catch (\Throwable $e) {
            return null;
        } finally {
            $db->close();
        }
        foreach ($rows as $id => $r) if (isset($rows[(string)$r['parent_id']])) $children[(string)$r['parent_id']][] = (string)$id;
        $out = [];
        foreach ($rows as $id => $r) {
            $id = (string)$id;
            if (isset($rows[(string)$r['parent_id']])) continue;
            $tree = ['id' => $id, 'ids' => [], 'title' => trim((string)$r['title']), 'updated' => 0, 'messages' => [], 'bytes' => 0, 'busy' => false];
            $todo = [$id];
            while ($todo !== []) {
                $at = array_shift($todo);
                if (isset($tree['messages'][$at])) continue;
                $tree['ids'][] = $at;
                $tree['messages'][$at] = $count[$at] ?? 0;
                $tree['bytes'] += $bytes[$at] ?? 0;
                $tree['updated'] = max($tree['updated'], intdiv((int)$rows[$at]['time_updated'], 1000));
                $tree['busy'] = $tree['busy'] || (int)$rows[$at]['busy'] === 1 || isset($waits[$at]) || preg_match(self::ID, $at) !== 1;
                array_push($todo, ...($children[$at] ?? []));
            }
            $out[] = $tree;
        }
        return $out;
    }

    private static function open(string $home): ?\SQLite3
    {
        $file = self::database($home);
        if (!is_file($file) || !class_exists('SQLite3')) return null;
        try {
            $db = new \SQLite3($file, SQLITE3_OPEN_READONLY);
            $db->enableExceptions(true);
            $db->busyTimeout(5000);
            return $db;
        } catch (\Throwable $e) {
            return null;
        }
    }
}
