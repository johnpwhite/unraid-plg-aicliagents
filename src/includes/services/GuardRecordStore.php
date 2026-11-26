<?php
/**
 * <module_context>
 *     <name>GuardRecordStore</name>
 *     <description>The protection records of the workspaces (docs/specs/SHFS_RECURSIVE_READ_GUARD.md, "Flash data folder and protection records", Forgejo #1009). One small file for each workspace in the `guard` folder of the plugin's flash folder: whether the workspace is a helper (has a parent), its protection overrides, and the inputs of its view plan (its folder, the host and task paths, the repository of its worktree). The workspace store (`workspaces.json`) is writable by the workspace itself, because the tools run inside its hidden view. So a helper could turn its view off or widen its binds in that store. The hidden view binds the `guard` folder read-only (it is inside the read-only top of the flash folder), so the helper cannot change these files. Only the host side writes them.</description>
 *     <dependencies>SecretPaths (flashRoot, flashTopWritable, GUARD_DIR), GuardPolicy (overrides, NAMES), SpawnService (hasParent), ConfigService (getWorkspaces)</dependencies>
 *     <constraints>The helper mark is written only on the host, and it never goes back to "not a helper" except by a person (clearHelper(), from the Manager): no writer derives helper:false or an `off` override from the workspace store. A write that fails (a read-only folder inside a view) returns false and changes nothing. A missing record for a helper means the strict server default and a strict view plan: the helper's own fields in the workspace store are ignored, except a value `on` (an agent may only make a protection stricter) and the repository of its worktree, which can only add a read-only bind. A record holds names, on/off values and paths, never a secret. Reads never throw.</constraints>
 * </module_context>
 */

namespace AICliAgents\Services;

final class GuardRecordStore
{
    /** @var string|null folder of the records (test seam; null uses the flash folder) */
    public static ?string $dirForTests = null;

    /** The folder of the records. It is read-only inside a hidden view. */
    public static function dir(): string
    {
        return self::$dirForTests ?? (SecretPaths::flashRoot() . '/' . SecretPaths::GUARD_DIR);
    }

    /** The file of one workspace id, or '' when the id is not a plain id. */
    public static function path(string $id): string
    {
        if ($id === '' || preg_match('/^[A-Za-z0-9_-]{1,64}$/D', $id) !== 1) return '';
        return self::dir() . '/' . $id . '.json';
    }

    /**
     * The record of a workspace. Null when there is none, or when the file is not a valid record.
     * `plan` is null when the record holds no view plan inputs.
     * @return array{helper:bool,protections:array<string,string>,plan:?array{path:string,hostPaths:list<mixed>,taskPaths:list<string>,repo:string}}|null
     */
    public static function read(string $id): ?array
    {
        $f = self::path($id);
        if ($f === '' || is_link($f) || !is_file($f)) return null;
        $raw = @file_get_contents($f);
        if (!is_string($raw)) return null;
        $d = json_decode($raw, true);
        if (!is_array($d) || !array_key_exists('helper', $d)) return null;
        $over = [];
        if (is_array($d['protections'] ?? null)) {
            foreach ($d['protections'] as $name => $value) {
                if (!in_array($name, GuardPolicy::NAMES, true)) continue;
                $v = is_string($value) ? strtolower(trim($value)) : '';
                if ($v === 'on' || $v === 'off') $over[$name] = $v;
            }
        }
        $plan = null;
        if (is_array($d['plan'] ?? null)) {
            $p = $d['plan'];
            $plan = [
                'path' => is_string($p['path'] ?? null) ? $p['path'] : '',
                'hostPaths' => is_array($p['hostPaths'] ?? null) ? array_values($p['hostPaths']) : [],
                'taskPaths' => is_array($p['taskPaths'] ?? null) ? array_values(array_filter($p['taskPaths'], 'is_string')) : [],
                'repo' => is_string($p['repo'] ?? null) ? $p['repo'] : '',
            ];
        }
        return ['helper' => (bool)$d['helper'], 'protections' => $over, 'plan' => $plan];
    }

    /**
     * The inputs of the view plan of a workspace record (its folder, the host and task paths and the repository of its
     * worktree), as the spawn tool keeps them in the store. Host side, at spawn.
     * @param array<string,mixed> $record
     * @return array{path:string,hostPaths:list<mixed>,taskPaths:list<string>,repo:string}
     */
    public static function planOf(array $record): array
    {
        $spawn = is_array($record['spawn'] ?? null) ? $record['spawn'] : [];
        $view = is_array($spawn['view'] ?? null) ? $spawn['view'] : [];
        return [
            'path' => (string)($record['path'] ?? ''),
            'hostPaths' => is_array($view['hostPaths'] ?? null) ? array_values($view['hostPaths']) : [],
            'taskPaths' => is_array($view['taskPaths'] ?? null) ? array_values(array_filter($view['taskPaths'], 'is_string')) : [],
            'repo' => (string)($spawn['worktree']['repo'] ?? ''),
        ];
    }

    /**
     * Write the record of a workspace (temporary file, then rename). Host side only. Returns false when the folder or the
     * file cannot be written (inside a view the folder is read-only), and then changes nothing. $plan null keeps the plan of
     * the record that is there.
     * @param array<string,string> $overrides name => 'on'|'off'
     * @param array<string,mixed>|null $plan
     */
    public static function write(string $id, bool $helper, array $overrides, ?array $plan = null): bool
    {
        $f = self::path($id);
        if ($f === '') return false;
        $dir = dirname($f);
        if (is_link($dir) || (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir))) return false;
        if (is_link($f)) return false;
        $clean = [];
        foreach (GuardPolicy::NAMES as $name) {
            if (isset($overrides[$name]) && ($overrides[$name] === 'on' || $overrides[$name] === 'off')) $clean[$name] = $overrides[$name];
        }
        if ($plan === null) {
            $old = self::read($id);
            $plan = $old['plan'] ?? null;
        }
        $doc = ['version' => 2, 'id' => $id, 'helper' => $helper, 'protections' => (object)$clean];
        if ($plan !== null) $doc['plan'] = $plan;
        $json = json_encode($doc, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        if (!is_string($json)) return false;
        $tmp = $dir . '/.' . $id . '.' . getmypid() . '.tmp';
        if (@file_put_contents($tmp, $json . "\n") === false) { @unlink($tmp); return false; }
        @chmod($tmp, 0644);
        if (!@rename($tmp, $f)) { @unlink($tmp); return false; }
        return true;
    }

    /** Remove the record of a workspace. A removal inside a view fails and is ignored. */
    public static function remove(string $id): void
    {
        $f = self::path($id);
        if ($f !== '' && is_file($f) && !is_link($f)) @unlink($f);
    }

    /**
     * Host side: mark a workspace as a helper. With no record, a helper record with the plan is written. A record that says
     * `helper: false` is RAISED to `helper: true` (its overrides and plan are kept); only a person's clearHelper() lowers it
     * again. A record that is a helper already is not changed: a later call never adds or replaces its plan from the store.
     * The marker is written by the spawn (a parent without a view), by ShfsView::prepare() and by the first host-side start of
     * a workspace that has a parent. Returns true when a helper record exists after the call.
     * @param array<string,mixed>|null $plan
     */
    public static function markHelper(string $id, ?array $plan = null): bool
    {
        $old = self::read($id);
        if ($old === null) return self::write($id, true, [], $plan);
        if ($old['helper']) return true;
        return self::write($id, true, $old['protections'], $old['plan'] ?? $plan);
    }

    /**
     * Keep the record in step with a save by a PERSON (the Manager). The helper mark never goes back to false here: a
     * helper stays a helper whatever the workspace store says. Only clearHelper() lowers it. $plan is the plan inputs of the
     * record that the person saved; it is written for a helper whose record has no folder yet (the way out of a refused start
     * after the upgrade), and never replaces a plan that is there.
     * @param array<string,string> $overrides
     * @param array<string,mixed>|null $plan
     */
    public static function savePersonSetting(string $id, bool $storeSaysHelper, array $overrides, ?array $plan = null): bool
    {
        $old = self::read($id);
        $helper = ($old !== null && $old['helper']) || $storeSaysHelper;
        if (!$helper && $overrides === [] && ($old === null || $old['plan'] === null)) { self::remove($id); return self::read($id) === null; }
        $keep = $old['plan'] ?? null;
        if ($helper && ($keep === null || $keep['path'] === '') && is_array($plan) && is_string($plan['path'] ?? null) && ($plan['path'][0] ?? '') === '/') $keep = $plan;
        return self::write($id, $helper, $overrides, $keep);
    }

    /** The person lowers the helper mark in the Manager. Not an agent path. Keeps the overrides and the plan. */
    public static function clearHelper(string $id): bool
    {
        $old = self::read($id);
        if ($old === null) return true;
        return self::write($id, false, $old['protections'], $old['plan']);
    }

    /**
     * What the launch trusts for one workspace record. The record of the guard folder wins. A helper without a guard record
     * gets the strict server default and a strict view plan. A workspace that is no helper and has no guard record reads its
     * own store, as before. In every case a value `on` in the store still counts, because an agent may only make a protection
     * stricter. The result holds `_guardHelper` and, for a helper, `_guardPlan` (the plan inputs of the record, or null when
     * there are none: the view plan is then strict).
     * @param array<string,mixed> $record a workspace record from the store
     * @return array<string,mixed> the same record with `protections` replaced; never saved
     */
    public static function trustedRecord(array $record): array
    {
        $id = (string)($record['id'] ?? '');
        $file = $id !== '' ? self::read($id) : null;
        $store = GuardPolicy::overrides($record);
        $plan = null;
        if ($file !== null) {
            $helper = $file['helper'];
            $over = $file['protections'];
            $plan = $file['plan'];
        } elseif (SpawnService::hasParent($record)) {
            $helper = true;
            $over = [];
        } else {
            $helper = false;
            $over = $store;
        }
        foreach ($store as $name => $value) {
            if ($value === 'on') $over[$name] = 'on';
        }
        unset($record['guardExempt']);
        $record['protections'] = $over;
        $record['_guardHelper'] = $helper;
        $record['_guardPlan'] = $helper ? $plan : null;
        return $record;
    }

    /**
     * One-time seed (host side, at the plugin init). A workspace that has a parent in the store and no record gets a record
     * with `helper: true` and the view plan inputs of the store. It copies `on` values and never an `off` value: the store is
     * writable by the workspace. A top-level workspace gets none. It runs once: the host-only marker `guard/.seeded` stops the
     * next runs. Returns the number of records written.
     * @param list<array<string,mixed>>|null $sessions the workspace records (null reads the store)
     */
    public static function seedMissing(?array $sessions = null): int
    {
        $marker = self::dir() . '/.seeded';
        if (is_file($marker)) return 0;
        if (self::$dirForTests === null && !SecretPaths::flashTopWritable()) return 0;
        if ($sessions === null) $sessions = (array)(ConfigService::getWorkspaces()['sessions'] ?? []);
        $n = 0;
        $failed = false;
        foreach ($sessions as $w) {
            if (!is_array($w)) continue;
            $id = (string)($w['id'] ?? '');
            if ($id === '' || self::path($id) === '' || self::read($id) !== null) continue;
            if (!SpawnService::hasParent($w)) continue;
            $on = [];
            foreach (GuardPolicy::overrides($w) as $name => $v) if ($v === 'on') $on[$name] = 'on';
            if (self::write($id, true, $on, self::planOf($w))) $n++; else $failed = true;
        }
        if (!$failed) {
            $dir = self::dir();
            if (!is_dir($dir)) @mkdir($dir, 0755, true);
            @file_put_contents($marker, gmdate('c') . "\n");
        }
        return $n;
    }

    /**
     * An agent may only make a protection stricter. Set one value to `on` in the record, when the record can be written
     * here (outside a view). It copies no `off` value from the store and never lowers the helper mark.
     * @param array<string,mixed> $record
     */
    public static function tighten(array $record, string $name): bool
    {
        $id = (string)($record['id'] ?? '');
        if ($id === '' || !in_array($name, GuardPolicy::NAMES, true)) return false;
        $file = self::read($id);
        $helper = ($file !== null && $file['helper']) || SpawnService::hasParent($record);
        $over = $file !== null ? $file['protections'] : [];
        $over[$name] = 'on';
        return self::write($id, $helper, $over);
    }
}
