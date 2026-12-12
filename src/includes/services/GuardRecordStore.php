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
     * `secretScope` is true for a helper that was made from the version of HELPER_SECRET_GUARD.md on; `secretAllow` is the list of
     * vault key names that the spawning agent granted (or a person set).
     * @return array{helper:bool,protections:array<string,string>,plan:?array{path:string,hostPaths:list<mixed>,taskPaths:list<string>,repo:string},secretScope:bool,secretAllow:list<string>,secretOwn:list<string>, sameAsParent: bool}|null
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
        return ['helper' => (bool)$d['helper'], 'protections' => $over, 'plan' => $plan,
            'secretScope' => !empty($d['secretScope']), 'secretAllow' => self::cleanNames($d['secretAllow'] ?? []),
            // #1284: the names of the workspace's OWN secrets that a person let the agent use. They never open the shared store.
            'secretOwn' => self::cleanNames($d['secretOwn'] ?? []),
            // John, 9 Dec 2026: the helper runs the same agent and provider as its parent (decided at spawn, host side).
            'sameAsParent' => !empty($d['sameAsParent'])];
    }

    /** A vault key name has the shape that SecretService accepts. */
    public static function validName(string $name): bool
    {
        return preg_match('/^[A-Z][A-Z0-9_]{1,127}$/D', $name) === 1;
    }

    /**
     * The valid, unique key names of a list. Anything else is dropped.
     * @param mixed $raw
     * @return list<string>
     */
    public static function cleanNames($raw): array
    {
        $out = [];
        if (is_array($raw)) {
            foreach ($raw as $n) {
                if (is_string($n) && self::validName($n)) $out[$n] = true;
            }
        }
        return array_keys($out);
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
     * the record that is there. $secretScope and $secretAllow null keep the values of the record that is there (false and an
     * empty list when there is none).
     * @param array<string,string> $overrides name => 'on'|'off'
     * @param array<string,mixed>|null $plan
     * @param list<string>|null $secretAllow
     */
    public static function write(string $id, bool $helper, array $overrides, ?array $plan = null, ?bool $secretScope = null, ?array $secretAllow = null, ?bool $sameAsParent = null, ?array $secretOwn = null): bool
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
        $old = self::read($id);
        if ($plan === null) $plan = $old['plan'] ?? null;
        $scope = $secretScope ?? ($old['secretScope'] ?? false);
        $allow = $secretAllow !== null ? self::cleanNames($secretAllow) : ($old['secretAllow'] ?? []);
        $same = $sameAsParent ?? ($old['sameAsParent'] ?? false);
        $own = $secretOwn !== null ? self::cleanNames($secretOwn) : ($old['secretOwn'] ?? []);
        $doc = ['version' => 3, 'id' => $id, 'helper' => $helper, 'protections' => (object)$clean];
        if ($plan !== null) $doc['plan'] = $plan;
        if ($scope) $doc['secretScope'] = true;
        if ($allow !== []) $doc['secretAllow'] = $allow;
        if ($own !== []) $doc['secretOwn'] = $own;
        if ($same) $doc['sameAsParent'] = true;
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
     * The spawn passes $secretScope true and the allow list (HELPER_SECRET_GUARD.md R2, R5): they are written only when a
     * record is made or raised here, never for a record that is a helper already.
     * @param array<string,mixed>|null $plan
     * @param list<string>|null $secretAllow
     */
    public static function markHelper(string $id, ?array $plan = null, ?bool $secretScope = null, ?array $secretAllow = null, ?bool $sameAsParent = null): bool
    {
        $old = self::read($id);
        // A record that THIS version creates has the secret scope (a helper made now is a "new helper"). A helper that was made
        // before this version already has a seeded record and keeps no scope (HELPER_SECRET_GUARD.md R2, I3).
        if ($old === null) return self::write($id, true, [], $plan, $secretScope ?? true, $secretAllow, $sameAsParent);
        if ($old['helper']) return true;
        return self::write($id, true, $old['protections'], $old['plan'] ?? $plan, $secretScope, $secretAllow, $sameAsParent);
    }

    /**
     * I2: a top-level workspace that an agent made (aicli_create_workspace, aicli_create_and_start_workspace) gets the same secret
     * scope as a helper, with an empty list. Only a missing record is written: a record that is there is never changed. Host side.
     */
    public static function markAgentCreated(string $id): bool
    {
        if (self::read($id) !== null) return true;
        return self::write($id, false, [], null, true, []);
    }

    /**
     * The person sets the allow list of a helper (Rights and protections in the Manager). Not an agent path. Keeps everything else
     * of the record. Returns false when the record cannot be written.
     * @param list<string> $names
     */
    public static function setSecretAllow(string $id, array $names, bool $helperIfNew = false): bool
    {
        $old = self::read($id);
        if ($old === null) return self::cleanNames($names) === [] ? true : self::write($id, $helperIfNew, [], null, false, $names);
        return self::write($id, $old['helper'], $old['protections'], $old['plan'], null, self::cleanNames($names));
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
        if (!$helper && $overrides === [] && ($old === null || ($old['plan'] === null && $old['secretAllow'] === [] && $old['secretOwn'] === [] && !$old['secretScope']))) { self::remove($id); return self::read($id) === null; }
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
        $scope = false;
        $allow = [];
        $own = [];
        $same = false;
        if ($file !== null) {
            $same = $file['sameAsParent'];
            $helper = $file['helper'];
            $over = $file['protections'];
            $plan = $file['plan'];
            // The scope is not tied to the helper mark: an agent-made top-level workspace has it too (I2).
            $scope = $file['secretScope'];
            $allow = $file['secretAllow'];
            $own = $file['secretOwn'];
        } elseif (SpawnService::hasParent($record)) {
            $helper = true;
            $over = [];
            // A helper with no protection record is a helper that was made where the guard folder could not be written (a
            // parent in a view). It gets the strict default, and that includes the secret scope with an empty list (I3). The
            // first host-side start writes the record, with the names that its spawn asked for.
            $scope = true;
        } else {
            $helper = false;
            $over = $store;
            // #1132: a top-level workspace that an agent made (`createdVia`) and that has no record yet (the creator ran in a view)
            // is filtered at once, with an empty list. The field can only make the workspace stricter.
            if ((string)($record['createdVia'] ?? '') !== '') $scope = true;
        }
        foreach ($store as $name => $value) {
            // #1009 + GitHub #46: a value from the store may only make a name stricter (On for a protection, Off for an allowance).
            if ($value === GuardPolicy::stricterValue((string)$name)) $over[$name] = $value;
        }
        unset($record['guardExempt']);
        $record['protections'] = $over;
        $record['_guardHelper'] = $helper;
        $record['_guardPlan'] = $helper ? $plan : null;
        // HELPER_SECRET_GUARD.md R2, R5: the helper's own store cannot set these; only the host-side record counts.
        $record['_guardSecretScope'] = $scope;
        $record['_guardSecretAllow'] = $allow;
        $record['_guardSecretOwnAllow'] = $own;
        // Only the host-side record counts: a helper that edits its own store cannot claim to be like its parent.
        $record['_guardSameAsParent'] = $same;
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
            foreach (GuardPolicy::overrides($w) as $name => $v) if ($v === GuardPolicy::stricterValue((string)$name)) $on[$name] = $v;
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
