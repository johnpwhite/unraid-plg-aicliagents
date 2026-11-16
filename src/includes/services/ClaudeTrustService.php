<?php
/**
 * <module_context>
 *     <name>ClaudeTrustService</name>
 *     <description>Pre-trust of a helper workspace's worktree for Claude Code (docs/specs/AGENT_SPAWN_WORKSPACE.md R20,
 *     #967, #981). Claude Code asks "Is this a project you trust?" the first time it opens a folder, and "No, exit" is
 *     the highlighted answer. A helper has no person at the keyboard, so the spawn tool sets
 *     `projects["&lt;worktree&gt;"].hasTrustDialogAccepted = true` in `~/.claude.json` of the overlay home before the helper
 *     starts, and removes it when the helper closes. The overlay home is the HOME that the launcher gives the helper
 *     (AICLI_HOME in aicli-shell.sh); the plugin sets no CLAUDE_CONFIG_DIR, so this is the file that Claude reads.</description>
 *     <dependencies>CodexTrustService (path rules), HubProjector (home path), LogService</dependencies>
 *     <constraints>The edit is a text splice, not a re-encode: every byte outside the one entry stays as it is, so the
 *     OAuth state and the other settings of the file are untouched. A file that is not a JSON object is never written.
 *     A path that is not a worktree made by the spawn tool is refused. The file is written under a lock that is taken
 *     without blocking (a poll with a deadline), by temp file and rename. The plugin never uses trustedFolders in
 *     ~/.claude/settings.json: Claude does not read it for this question.</constraints>
 * </module_context>
 */

namespace AICliAgents\Services;

use AICliAgents\Services\Hub\HubProjector;

class ClaudeTrustService
{
    public const KEY = 'hasTrustDialogAccepted';

    /** Test seam: the overlay home to use instead of the real one (CodexTrustService::$homeForTests also works). */
    public static ?string $homeForTests = null;

    // ======================================================================
    // A small JSON scanner: positions only, no re-encode
    // ======================================================================

    private static function skipWs(string $t, int $i): int
    {
        $n = strlen($t);
        while ($i < $n && ($t[$i] === ' ' || $t[$i] === "\t" || $t[$i] === "\r" || $t[$i] === "\n")) $i++;
        return $i;
    }

    /** Index after the closing quote of the string that starts at $i. */
    private static function endOfString(string $t, int $i): int
    {
        $n = strlen($t);
        for ($i++; $i < $n; $i++) {
            if ($t[$i] === '\\') { $i++; continue; }
            if ($t[$i] === '"') return $i + 1;
        }
        return $n;
    }

    /** Index after the value that starts at $i. */
    private static function endOfValue(string $t, int $i): int
    {
        $n = strlen($t);
        $c = $t[$i] ?? '';
        if ($c === '"') return self::endOfString($t, $i);
        if ($c === '{' || $c === '[') {
            $depth = 0;
            for (; $i < $n; $i++) {
                $d = $t[$i];
                if ($d === '"') { $i = self::endOfString($t, $i) - 1; continue; }
                if ($d === '{' || $d === '[') $depth++;
                elseif ($d === '}' || $d === ']') { $depth--; if ($depth === 0) return $i + 1; }
            }
            return $n;
        }
        while ($i < $n && strpos(",}] \t\r\n", $t[$i]) === false) $i++;
        return $i;
    }

    /**
     * The members of the object that starts at $open.
     *
     * @return array{members:list<array{key:string,ks:int,vs:int,ve:int}>,close:int}
     */
    private static function members(string $t, int $open): array
    {
        $out = [];
        $i = self::skipWs($t, $open + 1);
        $n = strlen($t);
        while ($i < $n && $t[$i] !== '}') {
            if ($t[$i] === ',') { $i = self::skipWs($t, $i + 1); continue; }
            $ks = $i;
            $ke = self::endOfString($t, $i);
            $key = json_decode(substr($t, $ks, $ke - $ks));
            $i = self::skipWs($t, $ke);
            $i = self::skipWs($t, $i + 1);   // the colon
            $vs = $i;
            $ve = self::endOfValue($t, $vs);
            $out[] = ['key' => is_string($key) ? $key : '', 'ks' => $ks, 'vs' => $vs, 've' => $ve];
            $i = self::skipWs($t, $ve);
        }
        return ['members' => $out, 'close' => $i];
    }

    /** @param list<array{key:string,ks:int,vs:int,ve:int}> $members */
    private static function find(array $members, string $key): ?array
    {
        foreach ($members as $m) {
            if ($m['key'] === $key) return $m;
        }
        return null;
    }

    private static function lineIndent(string $t, int $pos): string
    {
        $nl = strrpos(substr($t, 0, $pos), "\n");
        $start = $nl === false ? 0 : $nl + 1;
        preg_match('/^[ \t]*/', substr($t, $start, $pos - $start), $m);
        return $m[0] ?? '';
    }

    private static function unit(string $t): string
    {
        return preg_match('/\n([ \t]+)"/', $t, $m) === 1 ? $m[1] : '  ';
    }

    private static function enc(string $s): string
    {
        return (string)json_encode($s, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    /**
     * Add one member to the object that starts at $open. $memberText is a ready "key": value text; $depthIndent is the
     * indent of the object's own line.
     */
    private static function insertMember(string $t, int $open, string $memberText, string $unit): string
    {
        $m = self::members($t, $open);
        $close = $m['close'];
        $base = self::lineIndent($t, $open);
        if ($m['members'] === []) {
            $multi = strpos(substr($t, $open, $close - $open), "\n") !== false || $open === self::skipWs($t, 0);
            if ($multi) return substr($t, 0, $open + 1) . "\n" . $base . $unit . $memberText . "\n" . $base . substr($t, $close);
            return substr($t, 0, $open + 1) . $memberText . substr($t, $close);
        }
        $last = end($m['members']);
        $sepIndent = self::lineIndent($t, $last['ks']);
        $inline = strpos(substr($t, $open, $last['ks'] - $open), "\n") === false;
        $sep = $inline ? ', ' : ",\n" . $sepIndent;
        return substr($t, 0, $last['ve']) . $sep . $memberText . substr($t, $last['ve']);
    }

    /** Remove member $idx of the object that starts at $open. */
    private static function removeMember(string $t, int $open, int $idx): string
    {
        $m = self::members($t, $open);
        $list = $m['members'];
        if (count($list) === 1) {
            return substr($t, 0, $open) . '{}' . substr($t, $m['close'] + 1);
        }
        if ($idx > 0) return substr($t, 0, $list[$idx - 1]['ve']) . substr($t, $list[$idx]['ve']);
        return substr($t, 0, $list[0]['ks']) . substr($t, $list[1]['ks']);
    }

    // ======================================================================
    // The pure text edit
    // ======================================================================

    /** True when the text is a JSON object. */
    private static function isObjectText(string $t): bool
    {
        $d = json_decode($t);
        return $d instanceof \stdClass && self::skipWs($t, 0) < strlen($t) && $t[self::skipWs($t, 0)] === '{';
    }

    /**
     * Return the text with projects[$path].hasTrustDialogAccepted set to true. A missing file text ('') gets a new
     * object. Nothing else changes. Text that is not a JSON object is returned unchanged ('invalid' is true).
     *
     * @return array{text:string,changed:bool,invalid?:bool}
     */
    public static function addTrust(string $text, string $path): array
    {
        if (!CodexTrustService::isSafePath($path)) return ['text' => $text, 'changed' => false];
        $member = self::enc($path) . ': {"' . self::KEY . '": true}';
        if (trim($text) === '') {
            return ['text' => "{\n  \"projects\": {\n    " . self::enc($path) . ": {\n      \"" . self::KEY . "\": true\n    }\n  }\n}\n", 'changed' => true];
        }
        if (!self::isObjectText($text)) return ['text' => $text, 'changed' => false, 'invalid' => true];
        $unit = self::unit($text);
        $root = self::skipWs($text, 0);
        $top = self::members($text, $root)['members'];
        $projects = self::find($top, 'projects');
        if ($projects === null) {
            $block = '"projects": {' . "\n" . self::lineIndent($text, $root) . $unit . $unit . self::enc($path) . ': {' . "\n"
                . self::lineIndent($text, $root) . $unit . $unit . $unit . '"' . self::KEY . '": true' . "\n"
                . self::lineIndent($text, $root) . $unit . $unit . '}' . "\n" . self::lineIndent($text, $root) . $unit . '}';
            return ['text' => self::insertMember($text, $root, $block, $unit), 'changed' => true];
        }
        if ($text[$projects['vs']] !== '{') return ['text' => $text, 'changed' => false, 'invalid' => true];
        $entries = self::members($text, $projects['vs'])['members'];
        $entry = self::find($entries, $path);
        if ($entry === null) {
            $pad = self::lineIndent($text, $projects['vs']) . $unit;
            $block = self::enc($path) . ': {' . "\n" . $pad . $unit . '"' . self::KEY . '": true' . "\n" . $pad . '}';
            return ['text' => self::insertMember($text, $projects['vs'], $block, $unit), 'changed' => true];
        }
        if ($text[$entry['vs']] !== '{') return ['text' => $text, 'changed' => false, 'invalid' => true];
        $inner = self::members($text, $entry['vs'])['members'];
        $flag = self::find($inner, self::KEY);
        if ($flag === null) {
            return ['text' => self::insertMember($text, $entry['vs'], '"' . self::KEY . '": true', $unit), 'changed' => true];
        }
        if (substr($text, $flag['vs'], $flag['ve'] - $flag['vs']) === 'true') return ['text' => $text, 'changed' => false];
        return ['text' => substr($text, 0, $flag['vs']) . 'true' . substr($text, $flag['ve']), 'changed' => true];
    }

    /**
     * Return the text without the trust of this path. The entry loses the one key; an entry that is empty after
     * that is removed. An entry that has other keys keeps them.
     *
     * @return array{text:string,changed:bool}
     */
    public static function removeTrust(string $text, string $path): array
    {
        if (!CodexTrustService::isSafePath($path) || !self::isObjectText($text)) return ['text' => $text, 'changed' => false];
        $root = self::skipWs($text, 0);
        $projects = self::find(self::members($text, $root)['members'], 'projects');
        if ($projects === null || $text[$projects['vs']] !== '{') return ['text' => $text, 'changed' => false];
        $entries = self::members($text, $projects['vs'])['members'];
        foreach ($entries as $ei => $entry) {
            if ($entry['key'] !== $path) continue;
            if ($text[$entry['vs']] !== '{') return ['text' => $text, 'changed' => false];
            $inner = self::members($text, $entry['vs'])['members'];
            foreach ($inner as $ii => $m) {
                if ($m['key'] !== self::KEY) continue;
                if (count($inner) === 1) return ['text' => self::removeMember($text, $projects['vs'], $ei), 'changed' => true];
                return ['text' => self::removeMember($text, $entry['vs'], $ii), 'changed' => true];
            }
            return ['text' => $text, 'changed' => false];
        }
        return ['text' => $text, 'changed' => false];
    }

    // ======================================================================
    // The file
    // ======================================================================

    /** @return array{ok:true,file:string,home:string}|array{ok:false,reason:string} */
    public static function configFile(): array
    {
        $seam = self::$homeForTests ?? CodexTrustService::$homeForTests;
        if ($seam !== null) {
            $home = rtrim($seam, '/');
        } else {
            $resolved = HubProjector::resolveHome();
            if (empty($resolved['ok'])) return ['ok' => false, 'reason' => 'home_unavailable'];
            $home = rtrim((string)$resolved['home'], '/');
        }
        return ['ok' => true, 'file' => $home . '/.claude.json', 'home' => $home];
    }

    /**
     * @param callable(string):array{text:string,changed:bool,invalid?:bool} $edit
     * @return array{ok:bool,changed?:bool,reason?:string}
     */
    private static function apply(callable $edit): array
    {
        $cfg = self::configFile();
        if (!$cfg['ok']) return $cfg;
        $file = $cfg['file'];
        $lockPath = $cfg['home'] . '/.aicli/claude-config.lock';
        @mkdir(dirname($lockPath), 0700, true);
        $lock = @fopen($lockPath, 'c');
        if ($lock === false) return ['ok' => false, 'reason' => 'cannot_lock'];
        try {
            $deadline = microtime(true) + 2.0;
            while (!flock($lock, LOCK_EX | LOCK_NB)) {
                if (microtime(true) > $deadline) return ['ok' => false, 'reason' => 'lock_busy'];
                usleep(50000);
            }
            $old = is_file($file) ? (string)@file_get_contents($file) : '';
            $res = $edit($old);
            if (!empty($res['invalid'])) return ['ok' => false, 'reason' => 'config_not_json_object'];
            if (!$res['changed']) return ['ok' => true, 'changed' => false];
            $tmp = $file . '.aicli-tmp.' . getmypid();
            if (@file_put_contents($tmp, $res['text']) === false) { @unlink($tmp); return ['ok' => false, 'reason' => 'write_failed']; }
            @chmod($tmp, is_file($file) ? (fileperms($file) & 0777) : 0600);
            if (!@rename($tmp, $file)) { @unlink($tmp); return ['ok' => false, 'reason' => 'write_failed']; }
            return ['ok' => true, 'changed' => true];
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /**
     * Trust the worktree before the Claude Code helper starts.
     *
     * @param array<string,mixed> $wt the `worktree` block of the helper's `spawn` data
     * @return array{ok:bool,changed?:bool,reason?:string}
     */
    public static function trustWorktree(array $wt): array
    {
        $path = (string)($wt['path'] ?? '');
        if (!CodexTrustService::isToolMadeWorktree($wt, $path)) return ['ok' => false, 'reason' => 'not_a_tool_made_worktree'];
        $r = self::apply(static fn(string $t): array => self::addTrust($t, $path));
        if (empty($r['ok'])) LogService::log("Claude trust for '$path' failed: " . (string)($r['reason'] ?? 'unknown'), LogService::LOG_WARN, 'ClaudeTrustService');
        return $r;
    }

    /**
     * Remove the trust again when the helper closes.
     *
     * @param array<string,mixed> $wt
     * @return array{ok:bool,changed?:bool,reason?:string}
     */
    public static function untrustWorktree(array $wt): array
    {
        $path = (string)($wt['path'] ?? '');
        if (!CodexTrustService::isToolMadeWorktree($wt, $path)) return ['ok' => false, 'reason' => 'not_a_tool_made_worktree'];
        $r = self::apply(static fn(string $t): array => self::removeTrust($t, $path));
        if (empty($r['ok'])) LogService::log("Claude trust removal for '$path' failed: " . (string)($r['reason'] ?? 'unknown'), LogService::LOG_WARN, 'ClaudeTrustService');
        return $r;
    }
}
