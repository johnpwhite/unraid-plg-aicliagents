<?php
declare(strict_types=1);

namespace AICliAgents\Services;

/**
 * The integration manifest block and its resolver (#1114, next-gen F1). No behaviour change: an agent entry without the
 * optional `integration` block (every agent today) resolves to today's adapters, and a kind the plugin has no built-in
 * adapter class for is refused with a reason and falls back to the terminal path.
 *
 * Spec: docs/architecture/next-gen/ADAPTER_INTERFACE_DESIGN.md sections 2, 3, 8; ADR 0004.
 */
final class IntegrationResolver
{
    public static ?string $dirForTests = null;
    /** @var array<string,list<string>>|null test seam: pretend a kind has a built-in adapter */
    public static ?array $implementedForTests = null;

    /** Every kind each slot may name. The first is today's default. */
    public const SLOTS = [
        'renderer' => ['terminal', 'webview', 'headless'],
        'runtime'  => ['tmux-process', 'managed-server', 'shared-server'],
        'delivery' => ['paste-notice', 'native-queue', 'channel', 'none'],
        'session'  => ['disk-discovery', 'hook-reported', 'native-api', 'none'],
        'state'    => ['screen', 'hooks', 'native-events', 'combined'],
    ];

    /**
     * The allowlist: kinds the plugin ships an adapter class for, approved at build time. A manifest can only select
     * these; any other kind fails closed. Today it holds only the defaults.
     */
    public const IMPLEMENTED = [
        'renderer' => ['terminal'],
        'runtime'  => ['tmux-process'],
        'delivery' => ['paste-notice'],
        'session'  => ['disk-discovery'],
        'state'    => ['screen'],
    ];

    /** A slot that changes what reaches the agent is write-enabled; the others only observe. */
    private const WRITE_SLOTS = ['runtime', 'delivery'];

    /** @return list<string> problems in plain words; [] when the block is valid or absent */
    public static function validate(array $agent): array
    {
        $block = $agent['integration'] ?? null;
        if ($block === null) return [];
        if (!is_array($block)) return ['integration: must be a map'];
        $errs = [];
        if ((int)($block['schema'] ?? 0) !== 2) $errs[] = 'integration: schema must be 2';
        $caps = is_array($block['capabilities'] ?? null) ? $block['capabilities'] : [];
        $kinds = [];
        foreach (self::SLOTS as $slot => $known) {
            $kind = (string)($block[$slot]['kind'] ?? $known[0]);
            $kinds[$slot] = $kind;
            if (!in_array($kind, $known, true)) { $errs[] = "$slot: unknown kind '$kind'"; continue; }
            if ($kind === $known[0]) continue;
            $cap = $caps["$slot.$kind"] ?? null;
            if (!is_array($cap)) { $errs[] = "$slot.$kind: a non-default kind needs a capabilities entry"; continue; }
            if (($cap['maturity'] ?? 'stable') === 'experimental' && trim((string)($cap['needs_setting'] ?? '')) === '') {
                $errs[] = "$slot.$kind: an experimental capability needs a needs_setting";
            }
        }
        if ($kinds['delivery'] === 'native-queue' && $kinds['runtime'] === 'tmux-process') {
            $errs[] = 'delivery.native-queue needs a runtime other than tmux-process';
        }
        if ($kinds['delivery'] === 'paste-notice' && !in_array($kinds['state'], ['screen', 'combined'], true)) {
            $errs[] = 'delivery.paste-notice needs state screen or combined';
        }
        return $errs;
    }

    /**
     * Pure: manifest + installed version + runtime profile + protocol revision + settings + overrides -> plan.
     * A missing probe (unknown version), a missing grant (setting off), an unknown or unimplemented kind all fail closed
     * to the fallback or the default, with the reason in `refused`.
     *
     * @return array{renderer:string,runtime:string,delivery:string,session:string,state:string,refused:array<string,string>,capabilities:array<string,array<string,mixed>>,cache_key:string}
     */
    public static function plan(string $agentId, array $agent, ?string $installedVersion, array $serverSettings,
                                array $workspaceOverrides, string $runtimeProfile = 'tmux', string $protocolRevision = ''): array
    {
        $block = is_array($agent['integration'] ?? null) ? $agent['integration'] : [];
        $caps = is_array($block['capabilities'] ?? null) ? $block['capabilities'] : [];
        $implemented = self::$implementedForTests ?? self::IMPLEMENTED;
        $plan = ['refused' => [], 'capabilities' => []];
        $settingsUsed = [];
        foreach (self::SLOTS as $slot => $known) {
            $default = $known[0];
            $want = (string)($block[$slot]['kind'] ?? $default);
            $plan[$slot] = $default;
            if ($want === $default) continue;
            $key = "$slot.$want";
            $cap = is_array($caps[$key] ?? null) ? $caps[$key] : [];
            $setting = trim((string)($cap['needs_setting'] ?? ''));
            if ($setting !== '') $settingsUsed[$setting] = self::settingOn($setting, $serverSettings, $workspaceOverrides) ? '1' : '0';
            $reason = self::refusal($slot, $want, $cap, $implemented, $installedVersion, $serverSettings, $workspaceOverrides);
            $plan['capabilities'][$key] = [
                'supported' => $reason === null,
                'evidence'  => (string)($cap['evidence'] ?? ''),
                'authority' => $setting,
                'mode'      => (string)($cap['mode'] ?? (in_array($slot, self::WRITE_SLOTS, true) ? 'write' : 'observe')),
                'reason'    => $reason ?? '',
            ];
            if ($reason === null) { $plan[$slot] = $want; continue; }
            $plan['refused'][$key] = $reason;
            $fb = (string)($cap['fallback'] ?? $default);
            $plan[$slot] = in_array($fb, $implemented[$slot] ?? [], true) ? $fb : $default;
        }
        ksort($settingsUsed);
        // A new executable, runtime profile, protocol revision or policy gives a new key, so a cached result is checked again.
        $plan['cache_key'] = sha1(json_encode([$agentId, (string)$installedVersion, $runtimeProfile, $protocolRevision,
            $settingsUsed, self::settingsFingerprint($serverSettings), $block]) ?: '');
        return $plan;
    }

    /** @param array<string,list<string>> $implemented */
    private static function refusal(string $slot, string $kind, array $cap, array $implemented, ?string $version,
                                    array $serverSettings, array $workspaceOverrides): ?string
    {
        if (!in_array($kind, self::SLOTS[$slot], true)) return 'unknown_kind';
        if ($cap === []) return 'no_capability_entry';
        if (!in_array($kind, $implemented[$slot] ?? [], true)) return 'no_adapter';
        $min = $cap['min_version'] ?? null;
        $max = $cap['max_version'] ?? null;
        if ($min !== null || $max !== null) {
            if ($version === null || $version === '' || $version === 'unknown') return 'version_unknown';
            if ($min !== null && version_compare($version, (string)$min, '<')) return 'version';
            if ($max !== null && version_compare($version, (string)$max, '>=')) return 'version';
        }
        $setting = trim((string)($cap['needs_setting'] ?? ''));
        if (($cap['maturity'] ?? 'stable') === 'experimental' || $setting !== '') {
            if ($setting === '' || !self::settingOn($setting, $serverSettings, $workspaceOverrides)) return 'setting_off';
        }
        return null;
    }

    /** Server default plus a per-workspace override (on / off / anything else = use the server default). */
    private static function settingOn(string $name, array $server, array $overrides): bool
    {
        $o = strtolower((string)($overrides[$name] ?? ''));
        if ($o === 'on') return true;
        if ($o === 'off') return false;
        return in_array(strtolower((string)($server[$name] ?? '')), ['1', 'on', 'yes', 'true'], true);
    }

    private static function settingsFingerprint(array $server): string
    {
        $keep = array_filter($server, static fn($k) => is_string($k) && strpos($k, 'integration_') === 0, ARRAY_FILTER_USE_KEY);
        ksort($keep);
        return sha1((string)json_encode($keep));
    }

    private static function dir(): string
    {
        return self::$dirForTests ?? (rtrim(SecretPaths::stateRoot(), '/') . '/integration');
    }

    /** Write the workspace state record (section 8). Runtime data in the RAM state folder. */
    public static function writeRecord(string $workspaceId, string $agentId, ?string $version, array $plan): bool
    {
        if (preg_match('/^[A-Za-z0-9_-]{1,128}$/D', $workspaceId) !== 1) return false;
        $dir = self::dir();
        if (!is_dir($dir)) @mkdir($dir, 0700, true);
        $rec = [
            'schema' => 1,
            'workspace_id' => $workspaceId,
            'plan' => array_intersect_key($plan, array_flip(['renderer', 'runtime', 'delivery', 'session', 'state', 'refused'])),
            'agent' => ['id' => $agentId, 'version' => (string)$version],
            'cache_key' => (string)($plan['cache_key'] ?? ''),
            'written_at' => time(),
        ];
        $file = $dir . '/' . $workspaceId . '.json';
        $tmp = $file . '.' . getmypid() . '.tmp';
        if (@file_put_contents($tmp, (string)json_encode($rec, JSON_UNESCAPED_SLASHES)) === false) { @unlink($tmp); return false; }
        return @rename($tmp, $file);
    }

    /** The plan part of a workspace's state record, or [] when there is none (no start since boot, or unreadable). */
    public static function recordedPlan(string $workspaceId): array
    {
        if (preg_match('/^[A-Za-z0-9_-]{1,128}$/D', $workspaceId) !== 1) return [];
        $raw = @file_get_contents(self::dir() . '/' . $workspaceId . '.json');
        $rec = is_string($raw) ? json_decode($raw, true) : null;
        return is_array($rec['plan'] ?? null) ? $rec['plan'] : [];
    }

    /** Called by the start of every workspace. Best effort: it never stops a start. */
    public static function recordForStart(string $workspaceId, string $agentId, array $agent): void
    {
        try {
            $version = (string)($agent['version'] ?? '');
            $config = function_exists('getAICliConfig') ? (array)getAICliConfig() : [];
            $plan = self::plan($agentId, $agent, $version !== '' ? $version : null, $config, []);
            self::writeRecord($workspaceId, $agentId, $version, $plan);
        } catch (\Throwable $e) { /* best effort */ }
    }
}
