<?php
/**
 * <module_context>
 *     <name>WorkspaceMovePathMap</name>
 *     <description>docs/specs/WORKSPACE_MOVE_BETWEEN_SERVERS.md, "Staging and paths": the map
 *     {old path => new path} of one move. A folder that has two names (`/mnt/user/&lt;share&gt;/x` and
 *     `/mnt/&lt;pool&gt;/&lt;share&gt;/x`) maps both names, because some agents record one and some the other.
 *     Every rewrite of a record, a history file or a git link uses this one map.</description>
 *     <dependencies>PoolPathService (share config lookup, read only)</dependencies>
 *     <constraints>A prefix matches only at a path boundary (`/a/b` does not match `/a/bc`). The longest
 *     prefix wins. Pure apart from the share config read. No write.</constraints>
 * </module_context>
 */

namespace AICliAgents\Services;

final class WorkspaceMovePathMap {
    /** @var array<string,string> old => new */
    private array $map = [];

    /** The names of one folder: the user-share name and the pool name, when both are known. @return list<string> */
    public static function namesOf(string $path): array {
        $path = rtrim($path, '/');
        $names = [$path];
        if (preg_match('#^/mnt/user/([^/]+)(/.*)?$#D', $path)) {
            $pool = PoolPathService::resolvePoolPath($path);
            if ($pool !== null && $pool !== $path) $names[] = $pool;
        } elseif (preg_match('#^/mnt/([A-Za-z0-9_.-]+)/([^/]+)(/.*)?$#D', $path, $m)
            && !in_array($m[1], ['user', 'user0', 'remotes', 'disks', 'addons', 'rootshare'], true)) {
            $cfg = PoolPathService::readShareCfg($m[2]);
            if ($cfg !== null && ($cfg['shareUseCache'] ?? '') === 'only') $names[] = '/mnt/user/' . $m[2] . ($m[3] ?? '');
        }
        return array_values(array_unique($names));
    }

    /**
     * Map every name of the old folder to the matching name of the new folder. When the new folder has
     * only one name, every old name maps to it (same files). $oldNames and $newNames are optional
     * overrides (the target may not have the folder yet, so it passes its own names).
     *
     * @param list<string>|null $oldNames
     * @param list<string>|null $newNames
     */
    public function addFolder(string $old, string $new, ?array $oldNames = null, ?array $newNames = null): self {
        $oldNames = $oldNames ?? self::namesOf($old);
        $newNames = $newNames ?? self::namesOf($new);
        $newNames = $newNames === [] ? [rtrim($new, '/')] : $newNames;
        foreach ($oldNames as $o) {
            $kind = self::kind($o);
            $pick = null;
            foreach ($newNames as $n) if (self::kind($n) === $kind) { $pick = $n; break; }
            $this->add($o, $pick ?? $newNames[0]);
        }
        return $this;
    }

    public function add(string $old, string $new): self {
        $old = rtrim($old, '/'); $new = rtrim($new, '/');
        if ($old !== '' && $old !== $new) $this->map[$old] = $new;
        return $this;
    }

    private static function kind(string $p): string {
        return strpos($p, '/mnt/user/') === 0 ? 'user' : 'pool';
    }

    /** @return array<string,string> */
    public function all(): array { return $this->map; }

    public static function fromArray(array $a): self {
        $m = new self();
        foreach ($a as $o => $n) if (is_string($o) && is_string($n)) $m->add($o, $n);
        return $m;
    }

    /** Longest-first list of [old, new]. */
    private function sorted(): array {
        $k = array_keys($this->map);
        usort($k, static fn($a, $b) => strlen($b) <=> strlen($a));
        return $k;
    }

    /** Rewrite one path (exact or below an old folder). Null when no old folder contains it. */
    public function rewritePath(string $path): ?string {
        foreach ($this->sorted() as $old) {
            if ($path === $old) return $this->map[$old];
            if (strpos($path, $old . '/') === 0) return $this->map[$old] . substr($path, strlen($old));
        }
        return null;
    }

    /**
     * Rewrite every old path inside a text (a record, a history line, a git link file). Handles the
     * JSON form with escaped slashes (`\/mnt\/user\/x`) too.
     */
    public function rewriteText(string $text): string {
        if ($this->map === []) return $text;
        $alts = [];
        $to = [];
        foreach ($this->sorted() as $old) {
            $alts[] = preg_quote($old, '#');
            $to[$old] = $this->map[$old];
            $esc = str_replace('/', '\\/', $old);
            $alts[] = preg_quote($esc, '#');
            $to[$esc] = str_replace('/', '\\/', $this->map[$old]);
        }
        $re = '#(?:' . implode('|', $alts) . ')(?![A-Za-z0-9_.\-])#';
        return (string)preg_replace_callback($re, static fn(array $m) => $to[$m[0]] ?? $m[0], $text);
    }
}
