<?php
/**
 * <module_context>
 *     <name>MuseTrustService</name>
 *     <description>Pre-trust of a helper workspace's worktree for Muse Code (docs/specs/AGENT_SPAWN_WORKSPACE.md R20, #1391).
 *     Muse Code asks "Do you trust this workspace?" the first time it opens a folder. A helper has no person at the keyboard,
 *     so the spawn tool sets `projects["&lt;worktree&gt;"].decision = "trusted"` in `~/.config/muse/trust.json` of the overlay
 *     home before the helper starts, and removes the entry when the helper closes.</description>
 *     <dependencies>CodexTrustService (path rules), HubProjector (home path), LogService</dependencies>
 *     <constraints>Only a worktree made by the spawn tool. Every other entry and key of the file stays. A file that is not a JSON
 *     object is never written. The file is written under a lock that is taken without blocking (a poll with a deadline), by temp
 *     file and rename.</constraints>
 * </module_context>
 */

namespace AICliAgents\Services;

use AICliAgents\Services\Hub\HubProjector;

class MuseTrustService
{
    public const REL_PATH = '.config/muse/trust.json';

    /** Test seam: the overlay home to use instead of the real one (CodexTrustService::$homeForTests also works). */
    public static ?string $homeForTests = null;

    /**
     * Add or remove the trust of one path in the text of trust.json. Pure.
     *
     * @return array{text:string,changed:bool,invalid?:bool}
     */
    public static function edit(string $text, string $path, bool $trust): array
    {
        $data = trim($text) === '' ? [] : json_decode($text, true);
        if (!is_array($data) || ($data !== [] && array_is_list($data))) return ['text' => $text, 'changed' => false, 'invalid' => true];
        $projects = $data['projects'] ?? [];
        if (!is_array($projects)) return ['text' => $text, 'changed' => false, 'invalid' => true];
        $current = $projects[$path]['decision'] ?? null;
        if ($trust) {
            if ($current === 'trusted') return ['text' => $text, 'changed' => false];
            $projects[$path] = ['decision' => 'trusted'];
        } else {
            if (!array_key_exists($path, $projects)) return ['text' => $text, 'changed' => false];
            unset($projects[$path]);
        }
        $data['schema_version'] = $data['schema_version'] ?? 1;
        $data['projects'] = $projects === [] ? new \stdClass() : $projects;
        return ['text' => (string)json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n", 'changed' => true];
    }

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
        return ['ok' => true, 'file' => $home . '/' . self::REL_PATH, 'home' => $home];
    }

    /** @return array{ok:bool,changed?:bool,reason?:string} */
    private static function apply(string $path, bool $trust): array
    {
        $cfg = self::configFile();
        if (!$cfg['ok']) return $cfg;
        $file = $cfg['file'];
        @mkdir(dirname($file), 0700, true);
        $lockPath = $cfg['home'] . '/.aicli/muse-trust.lock';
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
            $res = self::edit($old, $path, $trust);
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
     * @param array<string,mixed> $wt the `worktree` block of the helper's `spawn` data
     * @return array{ok:bool,changed?:bool,reason?:string}
     */
    public static function trustWorktree(array $wt): array
    {
        $path = (string)($wt['path'] ?? '');
        if (!CodexTrustService::isToolMadeWorktree($wt, $path)) return ['ok' => false, 'reason' => 'not_a_tool_made_worktree'];
        $r = self::apply($path, true);
        if (empty($r['ok'])) LogService::log("Muse trust for '$path' failed: " . (string)($r['reason'] ?? 'unknown'), LogService::LOG_WARN, 'MuseTrustService');
        return $r;
    }

    /**
     * @param array<string,mixed> $wt
     * @return array{ok:bool,changed?:bool,reason?:string}
     */
    public static function untrustWorktree(array $wt): array
    {
        $path = (string)($wt['path'] ?? '');
        if (!CodexTrustService::isToolMadeWorktree($wt, $path)) return ['ok' => false, 'reason' => 'not_a_tool_made_worktree'];
        $r = self::apply($path, false);
        if (empty($r['ok'])) LogService::log("Muse trust removal for '$path' failed: " . (string)($r['reason'] ?? 'unknown'), LogService::LOG_WARN, 'MuseTrustService');
        return $r;
    }
}
