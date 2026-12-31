<?php
declare(strict_types=1);

/**
 * <module_context>
 *     <name>HistoryArchiveCodex</name>
 *     <description>Codex keeps each conversation twice: as a file, and as rows in its databases. The file goes to the archive with the other files
 *     (HistoryMoveService). This class then lets Codex delete the rows of those conversations (docs/specs/WORK_WHEN_STOPPED.md A5, Forgejo #1599).
 *     Bring back needs nothing here: Codex builds the rows again from the file.</description>
 *     <dependencies>HistoryMoveService (what is in the archive), HistoryStoreService (what a person keeps), AgentRegistry (the program)</dependencies>
 *     <constraints>The databases are only read here; every change is the command `codex delete`. That command also deletes the FILES of the conversation and of
 *     its children, so it runs only when the file of each of them is in the archive and no longer in the home.</constraints>
 * </module_context>
 */

namespace AICliAgents\Services;

final class HistoryArchiveCodex
{
    public const AGENT = 'codex-cli';
    private const LIST = '.codex/state_5.sqlite';
    private const ROWS = '.codex/thread_history_1.sqlite';
    private const UUID = '[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}';
    private const COMMAND_SECONDS = 60;
    /** So many failed deletes one after the other end the run. */
    private const MAX_FAILURES = 3;

    /** @var ?callable(string):bool test seam: `codex delete --force <id>` */
    public static $commandForTests = null;

    /** The database that holds the text, and that becomes smaller. */
    public static function database(string $home): string
    {
        return rtrim($home, '/') . '/' . self::ROWS;
    }

    /**
     * PURE: which conversations can go. Each one is in the archive, has no file in the home, is not kept, and the same is true for all its children.
     * @param array<string,bool> $threads id => its file is still in the home
     * @param array<string,list<string>> $children parent => its children
     * @param array<string,true> $archived
     * @param array<string,true> $kept
     * @return list<string> only the topmost ones: a delete takes the children with it
     */
    public static function choose(array $threads, array $children, array $archived, array $kept): array
    {
        $free = static function (string $id, array $seen) use (&$free, $threads, $children, $archived, $kept): bool {
            if (isset($seen[$id])) return false;
            // A child that Codex does not list can still have a file. So it must be in the archive too.
            if (($threads[$id] ?? false) || !isset($archived[$id]) || isset($kept[$id])) return false;
            foreach ($children[$id] ?? [] as $child) if (!$free($child, $seen + [$id => true])) return false;
            return true;
        };
        $ok = [];
        foreach (array_keys($threads) as $id) if ($free((string)$id, [])) $ok[(string)$id] = true;
        foreach (array_keys($ok) as $id) foreach ($children[$id] ?? [] as $child) unset($ok[$child]);
        return array_map('strval', array_keys($ok));
    }

    /**
     * Delete the rows of the archived conversations. It stops between two of them at the deadline; the next run goes on.
     * @return array{status:string,message:string,deleted:int,left:int}
     */
    public static function clean(string $home, string $base, int $deadline): array
    {
        $res = ['status' => 'ok', 'message' => '', 'deleted' => 0, 'left' => 0];
        $list = self::ready($home, $base);
        if ($list === []) return $res;
        if (self::$commandForTests === null) {
            if (!is_executable(self::program())) return $res;   // the files are in the archive; only the space in the database waits
            if (@fileowner(self::database($home)) !== 0) return $res;
        }
        $failures = 0;
        foreach ($list as $i => $id) {
            if (time() >= $deadline) { $res['left'] = count($list) - $i; break; }
            if (self::command($home, $id) && self::rowsGone($home, $id)) { $res['deleted']++; $failures = 0; continue; }
            if (++$failures >= self::MAX_FAILURES) {
                return ['status' => 'error', 'message' => 'Codex did not delete the old conversations from its database. Their files are safe in the archive.', 'left' => count($list) - $i] + $res;
            }
        }
        return $res;
    }

    /** @return list<string> */
    private static function ready(string $home, string $base): array
    {
        $archived = [];
        foreach (HistoryMoveService::readState($base) as $file => $e) {
            if (($e['t'] ?? '') === 'removed' && ($e['agent'] ?? '') === self::AGENT && ($id = self::idOf((string)$file)) !== null) $archived[$id] = true;
        }
        if ($archived === []) return [];
        $db = self::open(rtrim($home, '/') . '/' . self::LIST);
        if ($db === null) return [];
        $threads = $children = [];
        try {
            $q = $db->query('SELECT id, rollout_path FROM threads');
            while (is_array($r = $q->fetchArray(SQLITE3_NUM))) $threads[(string)$r[0]] = self::fileThere($home, (string)$r[1]);
            $q = $db->query('SELECT parent_thread_id, child_thread_id FROM thread_spawn_edges');
            while (is_array($r = $q->fetchArray(SQLITE3_NUM))) $children[(string)$r[0]][] = (string)$r[1];
        } catch (\Throwable $e) {
            return [];   // another layout of the database: leave it alone
        } finally {
            $db->close();
        }
        return self::choose($threads, $children, $archived, array_fill_keys(HistoryStoreService::keptChats($home), true));
    }

    /** The list holds a full path. The same file under this home counts too, and so does its packed form. */
    private static function fileThere(string $home, string $path): bool
    {
        if ($path === '') return true;
        $here = preg_match('#/(\.codex/(?:archived_)?sessions/.+)$#D', $path, $m) === 1 ? rtrim($home, '/') . '/' . $m[1] : $path;
        foreach ([$path, $here] as $p) if (is_file($p) || is_file("$p.zst")) return true;
        return false;
    }

    /** The conversation id is the last part of the file name. */
    public static function idOf(string $rel): ?string
    {
        return preg_match('#/rollout-[^/]*-(' . self::UUID . ')\.jsonl(?:\.zst)?$#D', $rel, $m) === 1 ? $m[1] : null;
    }

    private static function rowsGone(string $home, string $id): bool
    {
        foreach ([[self::LIST, 'threads', 'id'], [self::ROWS, 'thread_items', 'thread_id']] as [$file, $table, $column]) {
            $db = self::open(rtrim($home, '/') . '/' . $file);
            if ($db === null) return false;
            try {
                $q = $db->prepare("SELECT 1 FROM $table WHERE $column = ? LIMIT 1");
                $q->bindValue(1, $id, SQLITE3_TEXT);
                if (is_array($q->execute()->fetchArray(SQLITE3_NUM))) return false;
            } catch (\Throwable $e) {
                return false;
            } finally {
                $db->close();
            }
        }
        return true;
    }

    private static function program(): string
    {
        return (string)(AgentRegistry::getRegistry()[self::AGENT]['binary'] ?? '');
    }

    private static function command(string $home, string $id): bool
    {
        if (preg_match('/^' . self::UUID . '$/D', $id) !== 1) return false;
        if (self::$commandForTests !== null) return (bool)(self::$commandForTests)($id);
        $home = rtrim($home, '/');
        exec('cd / && umask 077 && env -i HOME=' . escapeshellarg($home) . ' CODEX_HOME=' . escapeshellarg("$home/.codex") . ' PATH=/usr/local/bin:/usr/bin:/bin timeout -k 5 '
            . self::COMMAND_SECONDS . ' ' . escapeshellarg(self::program()) . ' delete --force ' . escapeshellarg($id) . ' > /dev/null 2>&1 < /dev/null', $lines, $rc);
        return $rc === 0;
    }

    private static function open(string $file): ?\SQLite3
    {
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
