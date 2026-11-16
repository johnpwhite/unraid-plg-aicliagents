<?php
/**
 * <module_context>
 *     <name>HistoryCarrySqlite</name>
 *     <description>A small SQLite connection for the chat-history carry. It uses PHP PDO sqlite. When PDO
 *     sqlite is missing it uses the SQLite3 class. When neither exists, available() is false and the
 *     carry decision of a database agent drops to "partial: no SQLite support".</description>
 *     <dependencies>pdo_sqlite or sqlite3 (PHP extensions)</dependencies>
 *     <constraints>Row copies run inside SQLite (ATTACH, INSERT ... SELECT), so blob values never pass
 *     through PHP strings. Positional `?` parameters only.</constraints>
 * </module_context>
 */

namespace AICliAgents\Services;

final class HistoryCarrySqlite {
    /** @var \PDO|\SQLite3|null */
    private $db;
    private bool $pdo;

    private function __construct($db, bool $pdo) {
        $this->db = $db;
        $this->pdo = $pdo;
    }

    public static function available(): bool {
        return extension_loaded('pdo_sqlite') || class_exists('SQLite3');
    }

    /** Open a database file (created when missing and $create is true). Null on failure. */
    public static function open(string $path, bool $create = false): ?self {
        if (!$create && !is_file($path)) return null;
        if ($create && !is_dir(dirname($path))) @mkdir(dirname($path), 0775, true);
        try {
            if (extension_loaded('pdo_sqlite')) {
                $pdo = new \PDO('sqlite:' . $path);
                $pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
                $pdo->exec('PRAGMA busy_timeout=5000');
                return new self($pdo, true);
            }
            if (class_exists('SQLite3')) {
                $db = new \SQLite3($path, $create ? SQLITE3_OPEN_READWRITE | SQLITE3_OPEN_CREATE : SQLITE3_OPEN_READWRITE);
                $db->enableExceptions(true);
                $db->busyTimeout(5000);
                return new self($db, false);
            }
        } catch (\Throwable $e) {
            return null;
        }
        return null;
    }

    /** @param list<mixed> $params @return list<array<string,mixed>> */
    public function query(string $sql, array $params = []): array {
        if ($this->pdo) {
            $st = $this->db->prepare($sql);
            $st->execute($params);
            return $st->fetchAll(\PDO::FETCH_ASSOC) ?: [];
        }
        $st = $this->db->prepare($sql);
        foreach (array_values($params) as $i => $v) $st->bindValue($i + 1, $v);
        $res = $st->execute();
        $rows = [];
        while ($res !== false && ($r = $res->fetchArray(SQLITE3_ASSOC)) !== false) $rows[] = $r;
        return $rows;
    }

    /** @param list<mixed> $params */
    public function exec(string $sql, array $params = []): void {
        if ($params === []) {
            $this->db->exec($sql);
            return;
        }
        if ($this->pdo) {
            $this->db->prepare($sql)->execute($params);
            return;
        }
        $st = $this->db->prepare($sql);
        foreach (array_values($params) as $i => $v) $st->bindValue($i + 1, $v);
        $st->execute();
    }

    /** Table names of a schema ('main' or an attached name), without SQLite's own tables. @return list<string> */
    public function tables(string $schema = 'main'): array {
        $out = [];
        foreach ($this->query("SELECT name FROM {$schema}.sqlite_master WHERE type='table' AND name NOT LIKE 'sqlite_%' ORDER BY name") as $r) {
            $out[] = (string)$r['name'];
        }
        return $out;
    }

    /** Column names of a table. @return list<string> */
    public function columns(string $table, string $schema = 'main'): array {
        $out = [];
        foreach ($this->query("PRAGMA {$schema}.table_info(" . self::q($table) . ")") as $r) $out[] = (string)$r['name'];
        return $out;
    }

    /** Quote an identifier. */
    public static function q(string $name): string {
        return '"' . str_replace('"', '""', $name) . '"';
    }

    /** Close the connection. Safe to call twice. */
    public function close(): void {
        if ($this->db === null) return;
        if (!$this->pdo) $this->db->close();
        $this->db = null;
    }
}
