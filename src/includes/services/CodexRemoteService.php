<?php
/**
 * <module_context>
 *     <name>CodexRemoteService</name>
 *     <description>ChatGPT Remote for Codex (docs/specs/CODEX_REMOTE_APP.md, #974, #1071, #1072). It makes the SSH key pair of a phone (ECDSA P-384, PKCS#8 PEM, shown once, never kept), writes a device-bound forced command, stores the conversation filter and router limits, holds separate workspace visibility and live-sharing choices, and checks device key lines at startup.</description>
 *     <dependencies>SshKeyService (authorized_keys path), FileLock, AtomicWriteService, ConfigService, SecretPaths, CodexRemoteProcess, ProtectionChangeRecorder, EventLedger, ActivityService, EventActor.</dependencies>
 *     <constraints>The private key is returned once and is never written to a file, a log or the sidecar. Keys are tagged `# aicli-codex-remote`, a tag that SshKeyService never touches. Only a person loosens a setting: every mutating method refuses an agent actor. The server defaults are config keys that ProtectionChangeRecorder::KEYS records; no key here is on the agent settings allow-list.</constraints>
 * </module_context>
 */

namespace AICliAgents\Services;

final class CodexRemoteService {

    public const FORCED_SCRIPT = '/usr/local/emhttp/plugins/unraid-aicliagents/src/scripts/codex-remote-command.sh';
    public const TAG = '# aicli-codex-remote';
    public const AGENT_ID = 'codex-cli';
    public const SIDECAR = 'codex_remote.json';
    public const SAFETY_CEILING_BYTES = 67108864;
    public const DEFAULT_MAX_PHONE_CONNECTIONS = 16;
    public const MAX_PHONE_CONNECTIONS = 64;
    public const DEFAULT_MAX_PHONE_CONNECTIONS_PER_DEVICE = 4;
    public const MAX_PHONE_CONNECTIONS_PER_DEVICE = 16;

    /** Server default keys (plugin config). All are recorded in the Activity tray by ProtectionChangeRecorder. */
    public const DEFAULT_KEYS = ['codex_remote_enabled', 'codex_remote_show_default', 'codex_remote_conversations_default', 'codex_remote_share_default', 'codex_remote_restrict_default', 'codex_remote_ip_pin_default', 'codex_remote_ip_pin_addr',
        'codex_remote_max_message_bytes', 'codex_remote_max_buffer_bytes', 'codex_remote_stalled_timeout', 'codex_remote_setup_timeout',
        'codex_remote_max_connections', 'codex_remote_max_connections_per_device'];

    /** Test seam: replaces the list of workspace records. */
    public static ?array $workspacesForTests = null;
    /** Test seam: selects the conversation filter without changing the test flash config. */
    public static ?string $conversationModeForTests = null;

    // ---- who may change a setting -----------------------------------------------------

    /** True when the actor is an agent tool call. Every mutating method refuses it (R12). */
    private static function agentActor(): bool {
        try {
            $a = EventActor::current();
        } catch (\Throwable $e) {
            return false;
        }
        return (string)($a['type'] ?? '') === 'agent';
    }

    private static function refuseAgent(): ?array {
        return self::agentActor() ? ['status' => 'error', 'message' => 'Only a person can change ChatGPT Remote settings, on the Settings page.'] : null;
    }

    // ---- settings --------------------------------------------------------------------

    /** The master switch (#1010). Off on a fresh install. Only a person turns it on (the Settings card). */
    public static function enabled(): bool {
        return (string)(ConfigService::getConfig()['codex_remote_enabled'] ?? '0') === '1';
    }

    public static function defaults(): array {
        $c = ConfigService::getConfig();
        $maxMessage = self::boundedInteger($c['codex_remote_max_message_bytes'] ?? '16777216', 0, self::SAFETY_CEILING_BYTES) ?? 16777216;
        $maxBuffer = self::boundedInteger($c['codex_remote_max_buffer_bytes'] ?? '33554432', 0, self::SAFETY_CEILING_BYTES) ?? 33554432;
        $stalledTimeout = self::boundedInteger($c['codex_remote_stalled_timeout'] ?? '30', 0, 3600) ?? 30;
        $setupTimeout = self::boundedInteger($c['codex_remote_setup_timeout'] ?? '10', 0, 3600) ?? 10;
        $maxConnections = self::boundedInteger($c['codex_remote_max_connections'] ?? (string)self::DEFAULT_MAX_PHONE_CONNECTIONS, 1, self::MAX_PHONE_CONNECTIONS) ?? self::DEFAULT_MAX_PHONE_CONNECTIONS;
        $maxConnectionsPerDevice = self::boundedInteger($c['codex_remote_max_connections_per_device'] ?? (string)self::DEFAULT_MAX_PHONE_CONNECTIONS_PER_DEVICE,
            1, self::MAX_PHONE_CONNECTIONS_PER_DEVICE) ?? self::DEFAULT_MAX_PHONE_CONNECTIONS_PER_DEVICE;
        return [
            'enabled' => (string)($c['codex_remote_enabled'] ?? '0') === '1',
            'show' => (string)($c['codex_remote_show_default'] ?? '1') !== '0',
            'conversations' => in_array((string)($c['codex_remote_conversations_default'] ?? 'running'), ['running', 'shown', 'all'], true)
                ? (string)($c['codex_remote_conversations_default'] ?? 'running') : 'running',
            'share' => (string)($c['codex_remote_share_default'] ?? '1') !== '0',
            'restrict' => (string)($c['codex_remote_restrict_default'] ?? '1') !== '0',
            'ip_pin' => (string)($c['codex_remote_ip_pin_default'] ?? '0') === '1',
            'ip_addr' => (string)($c['codex_remote_ip_pin_addr'] ?? ''),
            'max_message_bytes' => $maxMessage,
            'max_buffer_bytes' => $maxBuffer,
            'stalled_timeout' => $stalledTimeout,
            'setup_timeout' => $setupTimeout,
            'max_connections' => $maxConnections,
            'max_connections_per_device' => $maxConnectionsPerDevice,
        ];
    }

    /** A person saves the server defaults. A bad address is refused. The change is recorded by ConfigService::saveConfig(). */
    public static function setDefaults(array $in): array {
        if (($r = self::refuseAgent()) !== null) return $r;
        $save = [];
        foreach (['enabled' => 'codex_remote_enabled', 'show' => 'codex_remote_show_default', 'share' => 'codex_remote_share_default', 'restrict' => 'codex_remote_restrict_default', 'ip_pin' => 'codex_remote_ip_pin_default'] as $field => $key) {
            if (array_key_exists($field, $in)) $save[$key] = ((string)$in[$field] === '1') ? '1' : '0';
        }
        if (array_key_exists('conversations', $in)) {
            if (!in_array((string)$in['conversations'], ['running', 'shown', 'all'], true)) return ['status' => 'error', 'message' => 'Choose a valid conversation setting.'];
            $save['codex_remote_conversations_default'] = (string)$in['conversations'];
        }
        foreach (['max_message_bytes' => 'codex_remote_max_message_bytes', 'max_buffer_bytes' => 'codex_remote_max_buffer_bytes'] as $field => $key) {
            if (array_key_exists($field, $in)) {
                $value = self::boundedInteger($in[$field], 0, self::SAFETY_CEILING_BYTES);
                if ($value === null) return ['status' => 'error', 'message' => 'Enter a byte limit from 0 to ' . self::SAFETY_CEILING_BYTES . '. Use 0 for No limit.'];
                $save[$key] = (string)$value;
            }
        }
        foreach (['max_connections' => 'codex_remote_max_connections', 'max_connections_per_device' => 'codex_remote_max_connections_per_device'] as $field => $key) {
            if (!array_key_exists($field, $in)) continue;
            $max = $field === 'max_connections' ? self::MAX_PHONE_CONNECTIONS : self::MAX_PHONE_CONNECTIONS_PER_DEVICE;
            $value = self::boundedInteger($in[$field], 1, $max);
            if ($value === null) return ['status' => 'error', 'message' => 'Enter a connection limit from 1 to ' . $max . '.'];
            $save[$key] = (string)$value;
        }
        foreach (['stalled_timeout' => 'codex_remote_stalled_timeout', 'setup_timeout' => 'codex_remote_setup_timeout'] as $field => $key) {
            if (array_key_exists($field, $in)) {
                $value = self::boundedInteger($in[$field], 0, 3600);
                if ($value === null) return ['status' => 'error', 'message' => 'Enter a timeout from 0 to 3600 seconds. Use 0 for No timeout.'];
                $save[$key] = (string)$value;
            }
        }
        if (array_key_exists('ip_addr', $in)) {
            $addr = self::cleanFrom((string)$in['ip_addr']);
            if ($addr === null) return ['status' => 'error', 'message' => 'The address is not valid. Use an IP address or a range like 192.168.1.0/24. Separate more than one with a comma.'];
            $save['codex_remote_ip_pin_addr'] = $addr;
        }
        $merged = $save + ['codex_remote_ip_pin_default' => (string)(ConfigService::getConfig()['codex_remote_ip_pin_default'] ?? '0'),
            'codex_remote_ip_pin_addr' => (string)(ConfigService::getConfig()['codex_remote_ip_pin_addr'] ?? '')];
        if ($merged['codex_remote_ip_pin_default'] === '1' && $merged['codex_remote_ip_pin_addr'] === '') {
            return ['status' => 'error', 'message' => 'Turn the address restriction on only with an address.'];
        }
        $wasOn = self::enabled();
        if ($save !== [] && !ConfigService::saveConfig($save)) return ['status' => 'error', 'message' => 'Could not save the settings.'];
        // Off stops the managed app-server at once (no start block: the switch itself refuses a start).
        if ($wasOn && !self::enabled()) CodexRemoteProcess::stop('disabled');
        // A device that follows the server default gets its key line again, so the line and the new default agree.
        // Without this, the self-check would take a tighter default for a lost option and remove the key.
        self::withLock(static function (): bool {
            $side = self::readSidecar();
            foreach ((array)($side['devices'] ?? []) as $d) {
                self::removeLines(self::body((string)$d['pubkey']));
                self::installLine($d);
            }
            return true;
        });
        return ['status' => 'ok'];
    }

    /** Parse one unsigned decimal setting without accepting signs, fractions or overflow. */
    private static function boundedInteger($raw, int $min, int $max): ?int {
        $text = is_int($raw) ? (string)$raw : (is_string($raw) ? trim($raw) : '');
        if (!preg_match('/^\d{1,10}$/D', $text)) return null;
        $value = (int)$text;
        return $value >= $min && $value <= $max ? $value : null;
    }

    /** Effective connection limits: zero means no configured cap. */
    public static function deviceLimits(string $fingerprint): array {
        $defaults = self::defaults();
        $device = self::readSidecar()['devices'][$fingerprint] ?? null;
        if (!is_array($device)) return ['ok' => false];
        $values = [];
        foreach (['message_bytes' => ['max_message_bytes', 'max_message_mode', self::SAFETY_CEILING_BYTES], 'buffer_bytes' => ['max_buffer_bytes', 'max_buffer_mode', self::SAFETY_CEILING_BYTES],
            'stalled_timeout' => ['stalled_timeout', 'stalled_mode', 3600], 'setup_timeout' => ['setup_timeout', 'setup_mode', 3600]] as $name => [$defaultKey, $modeKey, $max]) {
            $mode = (string)($device[$modeKey] ?? 'default');
            $fallback = (int)$defaults[$defaultKey];
            $custom = self::boundedInteger($device[$name] ?? null, 1, $max);
            $values[$name] = $mode === 'none' ? 0 : ($mode === 'value' && $custom !== null ? $custom : $fallback);
        }
        return ['ok' => true] + $values;
    }

    /** Save one person's per-device transport limits. A field is "default", "none" or a positive decimal value. */
    public static function setDeviceLimits(string $fingerprint, array $limits): array {
        if (($r = self::refuseAgent()) !== null) return $r;
        $spec = ['message_bytes' => ['max_message_mode', self::SAFETY_CEILING_BYTES], 'buffer_bytes' => ['max_buffer_mode', self::SAFETY_CEILING_BYTES],
            'stalled_timeout' => ['stalled_mode', 3600], 'setup_timeout' => ['setup_mode', 3600]];
        $parsed = [];
        foreach ($spec as $field => [$modeKey, $max]) {
            if (!array_key_exists($field, $limits)) continue;
            $raw = (string)$limits[$field];
            if ($raw === 'default') $parsed[$modeKey] = 'default';
            elseif ($raw === 'none') $parsed[$modeKey] = 'none';
            else {
                $value = self::boundedInteger($raw, 1, $max);
                if ($value === null) return ['status' => 'error', 'message' => 'A device limit is not valid.'];
                $parsed[$modeKey] = 'value';
                $parsed[$field] = $value;
            }
        }
        if ($parsed === []) return ['status' => 'error', 'message' => 'No device limits were sent.'];
        $out = self::withLock(static function () use ($fingerprint, $parsed): array {
            $side = self::readSidecar();
            if (!is_array($side['devices'][$fingerprint] ?? null)) return ['status' => 'error', 'message' => 'Key not found'];
            $device = $side['devices'][$fingerprint];
            $auditFrom = self::deviceLimitAuditValue($device, $fingerprint);
            foreach ($parsed as $key => $value) {
                $device[$key] = $value;
                if ($value !== 'value') {
                    $rawField = ['max_message_mode' => 'message_bytes', 'max_buffer_mode' => 'buffer_bytes',
                        'stalled_mode' => 'stalled_timeout', 'setup_mode' => 'setup_timeout'][$key] ?? null;
                    if ($rawField !== null) unset($device[$rawField]);
                }
            }
            $side['devices'][$fingerprint] = $device;
            self::writeSidecar($side);
            return ['status' => 'ok', 'audit_from' => $auditFrom, 'audit_to' => self::deviceLimitAuditValue($device, $fingerprint)];
        });
        if (!is_array($out)) return ['status' => 'error', 'message' => 'Could not save. Try again.'];
        if (($out['status'] ?? '') !== 'ok') return $out;
        $from = (string)($out['audit_from'] ?? '');
        $to = (string)($out['audit_to'] ?? '');
        ProtectionChangeRecorder::recordChangeLabelled('codex_remote_device_limits', 'Device router limits', $from, $to);
        return ['status' => 'ok'];
    }

    /** A safe, short before-or-after summary for the Activity tray and event ledger. */
    private static function deviceLimitAuditValue(array $device, string $fingerprint): string {
        $spec = [
            'message' => ['max_message_mode', 'message_bytes', self::SAFETY_CEILING_BYTES],
            'buffer' => ['max_buffer_mode', 'buffer_bytes', self::SAFETY_CEILING_BYTES],
            'stalled' => ['stalled_mode', 'stalled_timeout', 3600],
            'setup' => ['setup_mode', 'setup_timeout', 3600],
        ];
        $parts = ['device=' . substr(hash('sha256', $fingerprint), 0, 12)];
        foreach ($spec as $label => [$modeKey, $valueKey, $max]) {
            $parts[] = $label . '=' . self::deviceLimitOverride($device, $modeKey, $valueKey, $max);
        }
        return implode('; ', $parts);
    }

    private static function deviceLimitOverride(array $device, string $modeKey, string $valueKey, int $max): string {
        $mode = (string)($device[$modeKey] ?? 'default');
        if ($mode === 'none') return 'none';
        if ($mode !== 'value') return 'default';
        $value = self::boundedInteger($device[$valueKey] ?? null, 1, $max);
        return $value === null ? 'default' : (string)$value;
    }

    /** A registered key fingerprint identifies its own connection settings to the phone router. */
    public static function hasDevice(string $fingerprint): bool {
        return is_array(self::readSidecar()['devices'][$fingerprint] ?? null);
    }

    /** One safe list of IP addresses or ranges for an OpenSSH `from=` option, or null when a part is not valid. '' stays ''. */
    public static function cleanFrom(string $text): ?string {
        $text = trim($text);
        if ($text === '') return '';
        $parts = [];
        foreach (explode(',', $text) as $p) {
            $p = trim($p);
            if ($p === '' || strlen($p) > 64 || !preg_match('/^[0-9A-Fa-f:.]+(\/\d{1,3})?$/D', $p)) return null;
            [$ip, $bits] = array_pad(explode('/', $p, 2), 2, null);
            $v6 = str_contains($ip, ':');
            if (filter_var($ip, FILTER_VALIDATE_IP, $v6 ? FILTER_FLAG_IPV6 : FILTER_FLAG_IPV4) === false) return null;
            if ($bits !== null && (int)$bits > ($v6 ? 128 : 32)) return null;
            $parts[] = $p;
        }
        return implode(',', $parts);
    }

    // ---- the workspaces --------------------------------------------------------------

    /** @return array<string,string> workspace id => 'on'|'off' (a missing id uses the server default) */
    public static function workspaceOverrides(): array {
        $d = self::readSidecar()['workspaces'] ?? [];
        return is_array($d) ? array_filter($d, static fn($v) => $v === 'on' || $v === 'off') : [];
    }

    public static function setWorkspaceOverride(string $id, string $value): array {
        if (($r = self::refuseAgent()) !== null) return $r;
        if (!preg_match('/^[A-Za-z0-9_.-]{1,128}$/D', $id)) return ['status' => 'error', 'message' => 'Workspace id is required'];
        if (!in_array($value, ['default', 'on', 'off'], true)) return ['status' => 'error', 'message' => 'The value must be default, on or off.'];
        $ok = self::withLock(static function () use ($id, $value): bool {
            $side = self::readSidecar();
            $was = (string)($side['workspaces'][$id] ?? 'default');
            if ($was === $value) return true;
            if ($value === 'default') unset($side['workspaces'][$id]); else $side['workspaces'][$id] = $value;
            if (empty($side['workspaces'])) unset($side['workspaces']);
            self::writeSidecar($side);
            self::record('Show in ChatGPT Remote changed', 'Workspace ' . $id . ': ' . $was . ' is now ' . $value . '. The server default is ' . (self::defaults()['show'] ? 'On' : 'Off') . '.');
            return true;
        });
        return $ok === true ? ['status' => 'ok'] : ['status' => 'error', 'message' => 'Could not save the choice. Try again.'];
    }

    /** @return array<string,string> workspace id => 'on'|'off' for live terminal sharing. */
    public static function workspaceShareOverrides(): array {
        $d = self::readSidecar()['workspace_shares'] ?? [];
        return is_array($d) ? array_filter($d, static fn($v) => $v === 'on' || $v === 'off') : [];
    }

    /** Save the independent live-sharing override. It never changes conversation visibility. */
    public static function setWorkspaceShareOverride(string $id, string $value): array {
        if (($r = self::refuseAgent()) !== null) return $r;
        if (!preg_match('/^[A-Za-z0-9_.-]{1,128}$/D', $id)) return ['status' => 'error', 'message' => 'Workspace id is required'];
        if (!in_array($value, ['default', 'on', 'off'], true)) return ['status' => 'error', 'message' => 'The value must be default, on or off.'];
        $ok = self::withLock(static function () use ($id, $value): bool {
            $side = self::readSidecar();
            $was = (string)($side['workspace_shares'][$id] ?? 'default');
            if ($was === $value) return true;
            if ($value === 'default') unset($side['workspace_shares'][$id]); else $side['workspace_shares'][$id] = $value;
            if (empty($side['workspace_shares'])) unset($side['workspace_shares']);
            self::writeSidecar($side);
            self::record('Share Codex workspace changed', 'Workspace ' . $id . ': live sharing ' . $was . ' is now ' . $value . '. The server default is ' . (self::defaults()['share'] ? 'On' : 'Off') . '.');
            return true;
        });
        return $ok === true ? ['status' => 'ok'] : ['status' => 'error', 'message' => 'Could not save the sharing choice. Try again.'];
    }

    /** Return the effective person-set live-sharing choice for one unrestricted Codex workspace. */
    public static function workspaceShareEnabled(array $ws, ?array $overrides = null, ?bool $shareDefault = null): bool {
        if (!self::workspaceIsUnrestrictedCodex($ws)) return false;
        $overrides ??= self::workspaceShareOverrides();
        $shareDefault ??= self::defaults()['share'];
        $value = $overrides[(string)($ws['id'] ?? '')] ?? 'default';
        return $value === 'on' ? true : ($value === 'off' ? false : $shareDefault);
    }

    /** Running and sharing workspaces are the only destinations for new live phone threads. */
    public static function sharedRunningWorkspaces(?callable $runningCheck = null): array {
        $out = [];
        $overrides = self::workspaceShareOverrides();
        $default = self::defaults()['share'];
        foreach (self::codexWorkspaces() as $workspace) {
            $id = (string)($workspace['id'] ?? '');
            if ($id === '' || !self::workspaceShareEnabled($workspace, $overrides, $default)) continue;
            try {
                $running = $runningCheck !== null ? (bool)$runningCheck($id) : ProcessManager::isRunning($id);
            } catch (\Throwable $e) { $running = false; }
            if ($running) $out[] = $workspace;
        }
        return $out;
    }

    /** The effective value for one Codex workspace record: server default unless an override says on or off. R13: a restricted run is never shown. */
    public static function workspaceVisible(array $ws, ?array $overrides = null, ?bool $showDefault = null): bool {
        if (!self::workspaceIsUnrestrictedCodex($ws)) return false;
        $overrides ??= self::workspaceOverrides();
        $showDefault ??= self::defaults()['show'];
        $o = $overrides[(string)($ws['id'] ?? '')] ?? 'default';
        return $o === 'on' ? true : ($o === 'off' ? false : $showDefault);
    }

    private static function workspaceIsUnrestrictedCodex(array $ws): bool {
        if ((string)($ws['agentId'] ?? '') !== self::AGENT_ID) return false;
        if ((string)($ws['runAs'] ?? '') !== '' && (string)$ws['runAs'] !== 'root') return false;
        return !is_array($ws['spawn']['run'] ?? null) || (string)($ws['spawn']['run']['runAs'] ?? 'root') === 'root';
    }

    /** True only for a known Codex workspace that does not run with restricted-user rights. */
    public static function isManagedWorkspaceCwd(string $cwd): bool {
        if ($cwd === '') return false;
        $canonical = self::canonicalWorkspaceCwd($cwd);
        foreach (self::codexWorkspaces() as $workspace) {
            $path = (string)($workspace['path'] ?? '');
            if ($path !== '' && self::canonicalWorkspaceCwd($path) === $canonical && self::workspaceIsUnrestrictedCodex($workspace)) return true;
        }
        return false;
    }

    /** @return list<array<string,mixed>> */
    public static function codexWorkspaces(): array {
        $all = self::$workspacesForTests ?? (array)(ConfigService::getWorkspaces()['sessions'] ?? []);
        return array_values(array_filter($all, static fn($w) => is_array($w) && (string)($w['agentId'] ?? '') === self::AGENT_ID && (string)($w['id'] ?? '') !== ''));
    }

    public static function anyVisible(): bool {
        $over = self::workspaceOverrides();
        $def = self::defaults()['show'];
        foreach (self::codexWorkspaces() as $w) {
            if (self::workspaceVisible($w, $over, $def)) return true;
        }
        return false;
    }

    /** The conversation filter used by every phone request. */
    public static function conversationMode(): string {
        return self::$conversationModeForTests ?? (string)self::defaults()['conversations'];
    }

    /** Whether the selected conversation mode can use the managed history service. */
    public static function hasEligibleConversationWorkspace(?callable $runningCheck = null): bool {
        $mode = self::conversationMode();
        if ($mode === 'all') return true;
        if ($mode === 'shown') return self::anyVisible();
        return self::conversationCwds('running', $runningCheck) !== [];
    }

    /** @return list<string> exact working directories allowed by the selected filter; null means all saved history */
    public static function conversationCwds(?string $mode = null, ?callable $runningCheck = null): ?array {
        $mode ??= self::conversationMode();
        if ($mode === 'all') return null;
        if (!in_array($mode, ['running', 'shown'], true)) return [];
        $paths = [];
        $overrides = self::workspaceOverrides();
        $showDefault = self::defaults()['show'];
        foreach (self::codexWorkspaces() as $workspace) {
            $id = (string)($workspace['id'] ?? '');
            $path = (string)($workspace['path'] ?? '');
            if ($id === '' || $path === '' || !self::workspaceIsUnrestrictedCodex($workspace)) continue;
            if ($mode === 'shown' && !self::workspaceVisible($workspace, $overrides, $showDefault)) continue;
            if ($mode === 'running') {
                try {
                    $running = $runningCheck !== null ? (bool)$runningCheck($id) : ProcessManager::isRunning($id);
                    if (!$running) continue;
                } catch (\Throwable $e) {
                    continue;
                }
            }
            $paths[self::canonicalWorkspaceCwd($path)] = true;
        }
        return array_keys($paths);
    }

    /** Use the same launch path for workspace identity and Codex thread CWD comparisons. */
    public static function canonicalWorkspaceCwd(string $cwd): string {
        if ($cwd === '' || str_contains($cwd, "\0")) return '';
        $path = rtrim($cwd, '/');
        if ($path === '') $path = '/';
        $canonical = PoolPathService::launchDirectory($path, ConfigService::getConfig());
        return rtrim($canonical, '/') ?: '/';
    }

    /** Include configured and launch paths in exact Codex queries, then authorize rows by the canonical path. */
    public static function conversationDiscoveryCwds(?string $mode = null, ?callable $runningCheck = null): ?array {
        $allowed = self::conversationCwds($mode, $runningCheck);
        if ($allowed === null) return null;
        $set = array_fill_keys($allowed, true);
        foreach (self::codexWorkspaces() as $workspace) {
            $configured = (string)($workspace['path'] ?? '');
            $canonical = self::canonicalWorkspaceCwd($configured);
            if ($configured !== '' && isset($set[$canonical])) $set[$configured] = true;
        }
        return array_keys($set);
    }

    /** A thread's recorded cwd must match an eligible workspace, except All saved conversations in this user's Codex home. */
    public static function conversationCwdAllowed(string $cwd, ?string $mode = null, ?callable $runningCheck = null): bool {
        if ($cwd === '' || str_contains($cwd, "\0")) return false;
        $canonicalCwd = self::canonicalWorkspaceCwd($cwd);
        $mode ??= self::conversationMode();
        foreach (self::codexWorkspaces() as $workspace) {
            $path = (string)($workspace['path'] ?? '');
            if ($path === '' || self::canonicalWorkspaceCwd($path) !== $canonicalCwd) continue;
            $runAs = (string)($workspace['runAs'] ?? ($workspace['spawn']['run']['runAs'] ?? 'root'));
            if ($runAs !== '' && $runAs !== 'root') return false;
            if ($mode === 'all') return true;
        }
        if ($mode === 'all') return true;
        return in_array($canonicalCwd, self::conversationCwds($mode, $runningCheck) ?? [], true);
    }

    // ---- key pair ---------------------------------------------------------------------

    /**
     * Make a new ECDSA P-384 key pair. Returns the PKCS#8 PEM private key (BEGIN PRIVATE KEY), the OpenSSH public key
     * line and its SHA256 fingerprint. Nothing is written anywhere here.
     * @return array{private:string,public:string,fingerprint:string}|null
     */
    public static function generateKeyPair(): ?array {
        if (!function_exists('openssl_pkey_new')) return null;
        $key = @openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'secp384r1']);
        if ($key === false) return null;
        $pem = '';
        if (!@openssl_pkey_export($key, $pem) || !is_string($pem)) return null;
        $pem = self::toPkcs8Pem($pem);
        if ($pem === null) return null;
        $d = openssl_pkey_get_details($key);
        if (!is_array($d) || ($d['ec']['curve_name'] ?? '') !== 'secp384r1') return null;
        $blob = self::sshPublicBlob((string)$d['ec']['x'], (string)$d['ec']['y']);
        return [
            'private' => $pem,
            'public' => 'ecdsa-sha2-nistp384 ' . base64_encode($blob),
            'fingerprint' => self::fingerprintOfBlob($blob),
        ];
    }

    /** The OpenSSH wire blob of a P-384 public key. */
    public static function sshPublicBlob(string $x, string $y): string {
        $x = str_pad($x, 48, "\0", STR_PAD_LEFT);
        $y = str_pad($y, 48, "\0", STR_PAD_LEFT);
        $s = static fn(string $v): string => pack('N', strlen($v)) . $v;
        return $s('ecdsa-sha2-nistp384') . $s('nistp384') . $s("\x04" . $x . $y);
    }

    public static function fingerprintOfBlob(string $blob): string {
        return 'SHA256:' . rtrim(base64_encode(hash('sha256', $blob, true)), '=');
    }

    /** Return a PKCS#8 PEM ("BEGIN PRIVATE KEY"). A SEC1 PEM ("BEGIN EC PRIVATE KEY") is wrapped. Anything else gives null. */
    public static function toPkcs8Pem(string $pem): ?string {
        if (str_contains($pem, '-----BEGIN PRIVATE KEY-----')) return $pem;
        if (!preg_match('/-----BEGIN EC PRIVATE KEY-----\s*(.+?)\s*-----END EC PRIVATE KEY-----/s', $pem, $m)) return null;
        $der = base64_decode(preg_replace('/\s+/', '', $m[1]) ?? '', true);
        if ($der === false || $der === '') return null;
        $len = static function (int $n): string {
            if ($n < 128) return chr($n);
            $b = ltrim(pack('N', $n), "\0");
            return chr(0x80 | strlen($b)) . $b;
        };
        $algo = "\x06\x07\x2A\x86\x48\xCE\x3D\x02\x01" . "\x06\x05\x2B\x81\x04\x00\x22";
        $inner = "\x02\x01\x00" . "\x30" . $len(strlen($algo)) . $algo . "\x04" . $len(strlen($der)) . $der;
        $out = "\x30" . $len(strlen($inner)) . $inner;
        return "-----BEGIN PRIVATE KEY-----\n" . chunk_split(base64_encode($out), 64, "\n") . "-----END PRIVATE KEY-----\n";
    }

    // ---- authorized_keys lines ---------------------------------------------------------

    /**
     * The effective options of a device: restrict (extra channels off) and the from= list, from the server defaults and
     * the device override. R7, R8. The forced command is always there.
     * @param array<string,mixed> $device
     * @return array{restrict:bool,from:string,fingerprint:string}
     */
    public static function effectiveOptions(array $device, ?array $defaults = null): array {
        $defaults ??= self::defaults();
        $rm = (string)($device['restrict_mode'] ?? 'default');
        $restrict = $rm === 'on' ? true : ($rm === 'off' ? false : $defaults['restrict']);
        $fm = (string)($device['from_mode'] ?? 'default');
        $from = '';
        if ($fm === 'on') $from = (string)($device['from_addr'] ?? '');
        elseif ($fm === 'default' && $defaults['ip_pin']) $from = (string)$defaults['ip_addr'];
        return ['restrict' => $restrict, 'from' => (string)(self::cleanFrom($from) ?? ''), 'fingerprint' => (string)($device['fingerprint'] ?? '')];
    }

    /** The authorized_keys line for one device. Its fixed key fingerprint binds the forced command to router settings. */
    public static function keyLine(string $pubkey, array $opts, string $fingerprint = ''): string {
        $parts = [];
        if (($opts['from'] ?? '') !== '') $parts[] = 'from="' . $opts['from'] . '"';
        if (!empty($opts['restrict'])) $parts[] = 'restrict';
        $deviceArg = preg_match('/^SHA256:[A-Za-z0-9+\/]{43}$/D', $fingerprint) ? ' --device ' . $fingerprint : '';
        $parts[] = 'command="' . self::FORCED_SCRIPT . $deviceArg . '"';
        $bits = preg_split('/\s+/', trim($pubkey)) ?: [];
        return implode(',', $parts) . ' ' . ($bits[0] ?? '') . ' ' . ($bits[1] ?? '') . ' ' . self::TAG;
    }

    /** The base64 body of a public key line. */
    public static function body(string $pubkey): string {
        $bits = preg_split('/\s+/', trim($pubkey)) ?: [];
        return (string)($bits[1] ?? '');
    }

    /**
     * Split one authorized_keys line into its options, key type and key body. Options are split on commas that are
     * outside double quotes. Returns null for a comment, an empty line or a line with no known key type.
     * @return array{options:array<string,string|true>,type:string,body:string}|null
     */
    public static function parseLine(string $line): ?array {
        $line = trim($line);
        if ($line === '' || $line[0] === '#') return null;
        if (!preg_match('/(?:^|\s)((?:ssh-ed25519|ssh-rsa|ecdsa-sha2-nistp(?:256|384|521)|sk-ssh-ed25519@openssh\.com|sk-ecdsa-sha2-nistp256@openssh\.com))\s+([A-Za-z0-9+\/]+={0,2})/', $line, $m, PREG_OFFSET_CAPTURE)) return null;
        $typeAt = $m[1][1];
        $prefix = trim(substr($line, 0, $typeAt));
        $options = [];
        if ($prefix !== '') {
            $tokens = [];
            $cur = '';
            $inQuote = false;
            $n = strlen($prefix);
            for ($i = 0; $i < $n; $i++) {
                $c = $prefix[$i];
                if ($c === '\\' && $inQuote && $i + 1 < $n) { $cur .= $c . $prefix[++$i]; continue; }
                if ($c === '"') $inQuote = !$inQuote;
                if ($c === ',' && !$inQuote) { $tokens[] = $cur; $cur = ''; continue; }
                $cur .= $c;
            }
            $tokens[] = $cur;
            foreach ($tokens as $t) {
                $t = trim($t);
                if ($t === '') continue;
                if (preg_match('/^([A-Za-z0-9-]+)="(.*)"$/s', $t, $kv)) $options[strtolower($kv[1])] = stripslashes($kv[2]);
                else $options[strtolower($t)] = true;
            }
        }
        return ['options' => $options, 'type' => $m[1][0], 'body' => $m[2][0]];
    }

    /**
     * Does one parsed line carry every option that this device needs? A line that does not is unsafe.
     * @param array{options:array<string,string|true>,type:string,body:string} $parsed
     * @param array{restrict:bool,from:string,fingerprint:string} $need
     */
    public static function lineIsSafe(array $parsed, array $need): bool {
        $o = $parsed['options'];
        $command = self::FORCED_SCRIPT . ' --device ' . (string)($need['fingerprint'] ?? '');
        if (($o['command'] ?? null) !== $command) return false;
        if (!empty($need['restrict']) && !isset($o['restrict'])) return false;
        if (($need['from'] ?? '') !== '' && ($o['from'] ?? null) !== $need['from']) return false;
        return true;
    }

    /** A phase 1 key line is safe to migrate when it has only the old fixed command and required restrictions. */
    public static function lineNeedsRouterBinding(array $parsed, array $need): bool {
        $options = $parsed['options'];
        if (($options['command'] ?? null) !== self::FORCED_SCRIPT) return false;
        if (array_diff(array_keys($options), ['command', 'restrict', 'from']) !== []) return false;
        if (!empty($need['restrict']) && !isset($options['restrict'])) return false;
        if (($need['from'] ?? '') !== '' && ($options['from'] ?? null) !== $need['from']) return false;
        return true;
    }

    // ---- devices ----------------------------------------------------------------------

    /**
     * R4, R5: add a device. Makes the key pair, writes the line and the sidecar entry, returns the private key ONCE.
     * @return array<string,mixed>
     */
    public static function addDevice(string $label, string $userAgent = ''): array {
        if (($r = self::refuseAgent()) !== null) return $r;
        if (!self::enabled()) return ['status' => 'error', 'message' => 'ChatGPT Remote is off. Turn it on first.'];
        $label = trim((string)preg_replace('/[^A-Za-z0-9 ._@+-]+/', '_', $label));
        if ($label === '') $label = 'Phone';
        $label = substr($label, 0, 60);
        $pair = self::generateKeyPair();
        if ($pair === null) return ['status' => 'error', 'message' => 'Could not make a key. The PHP openssl extension must support the P-384 curve.'];
        $fp = $pair['fingerprint'];
        $result = self::withLock(static function () use ($pair, $label, $fp): array {
            $side = self::readSidecar();
            if (isset($side['devices'][$fp])) return ['status' => 'error', 'message' => 'Key already registered'];
            $device = ['label' => $label, 'fingerprint' => $fp, 'date' => date('Y-m-d'), 'purpose' => 'codex-remote', 'pubkey' => $pair['public'],
                'restrict_mode' => 'default', 'from_mode' => 'default', 'from_addr' => ''];
            $side['devices'][$fp] = $device;
            self::installLine($device);
            self::writeSidecar($side);
            self::record('Device key added', 'ChatGPT Remote device "' . $label . '" (' . $fp . ') was added.');
            return ['status' => 'ok', 'fingerprint' => $fp];
        });
        if (!is_array($result)) return ['status' => 'error', 'message' => 'Could not add the key. Try again.'];
        if (($result['status'] ?? '') === 'ok') {
            $result['label'] = $label;
            $result['private_key'] = $pair['private'];
            $result['public_key'] = $pair['public'];
        }
        unset($pair);
        return $result;
    }

    public static function removeDevice(string $fingerprint): array {
        if (($r = self::refuseAgent()) !== null) return $r;
        $out = self::withLock(static function () use ($fingerprint): array {
            $side = self::readSidecar();
            $d = $side['devices'][$fingerprint] ?? null;
            if (!is_array($d)) return ['status' => 'error', 'message' => 'Key not found'];
            self::removeLines(self::body((string)$d['pubkey']));
            unset($side['devices'][$fingerprint]);
            if (empty($side['devices'])) unset($side['devices']);
            self::writeSidecar($side);
            self::record('Device key removed', 'ChatGPT Remote device "' . (string)$d['label'] . '" (' . $fingerprint . ') was removed.');
            return ['status' => 'ok'];
        });
        return is_array($out) ? $out : ['status' => 'error', 'message' => 'Could not remove the key. Try again.'];
    }

    /** A person changes the two per-device choices. $mode values: default, on, off. */
    public static function setDevice(string $fingerprint, string $restrictMode, string $fromMode, string $fromAddr): array {
        if (($r = self::refuseAgent()) !== null) return $r;
        foreach ([$restrictMode, $fromMode] as $m) {
            if (!in_array($m, ['default', 'on', 'off'], true)) return ['status' => 'error', 'message' => 'The value must be default, on or off.'];
        }
        $addr = self::cleanFrom($fromAddr);
        if ($addr === null) return ['status' => 'error', 'message' => 'The address is not valid. Use an IP address or a range like 192.168.1.0/24.'];
        if ($fromMode === 'on' && $addr === '') return ['status' => 'error', 'message' => 'Turn the address restriction on only with an address.'];
        $out = self::withLock(static function () use ($fingerprint, $restrictMode, $fromMode, $addr): array {
            $side = self::readSidecar();
            $d = $side['devices'][$fingerprint] ?? null;
            if (!is_array($d)) return ['status' => 'error', 'message' => 'Key not found'];
            $before = self::effectiveOptions($d);
            $d['restrict_mode'] = $restrictMode;
            $d['from_mode'] = $fromMode;
            $d['from_addr'] = $fromMode === 'on' ? $addr : '';
            $after = self::effectiveOptions($d);
            $side['devices'][$fingerprint] = $d;
            self::removeLines(self::body((string)$d['pubkey']));
            self::installLine($d);
            self::writeSidecar($side);
            self::record('Device key restrictions changed', 'Device "' . (string)$d['label'] . '": extra SSH channels ' . ($before['restrict'] ? 'blocked' : 'allowed') . ' is now '
                . ($after['restrict'] ? 'blocked' : 'allowed') . '; address ' . ($before['from'] !== '' ? $before['from'] : 'any') . ' is now ' . ($after['from'] !== '' ? $after['from'] : 'any') . '.');
            return ['status' => 'ok'];
        });
        return is_array($out) ? $out : ['status' => 'error', 'message' => 'Could not save. Try again.'];
    }

    /** A person clears the list of keys that the self-check removed. */
    public static function dismissRevoked(): array {
        if (($r = self::refuseAgent()) !== null) return $r;
        self::withLock(static function (): bool {
            $side = self::readSidecar();
            unset($side['revoked']);
            self::writeSidecar($side);
            return true;
        });
        return ['status' => 'ok'];
    }

    // ---- authorized_keys file ----------------------------------------------------------

    private static function authFile(): string {
        return SshKeyService::authorizedKeysFile();
    }

    private static function installLine(array $device): void {
        $file = self::authFile();
        $dir = dirname($file);
        if (!is_dir($dir)) @mkdir($dir, 0700, true);
        $existing = file_exists($file) ? (string)file_get_contents($file) : '';
        if ($existing !== '' && substr($existing, -1) !== "\n") $existing .= "\n";
        AtomicWriteService::write($file, $existing . self::keyLine((string)$device['pubkey'], self::effectiveOptions($device), (string)($device['fingerprint'] ?? '')) . "\n");
    }

    /** Remove every line that holds this key body, tagged or not. @return int the lines removed */
    private static function removeLines(string $body): int {
        $file = self::authFile();
        if ($body === '' || !file_exists($file)) return 0;
        $lines = file($file, FILE_IGNORE_NEW_LINES) ?: [];
        $keep = [];
        $gone = 0;
        foreach ($lines as $l) {
            $p = self::parseLine($l);
            if ($p !== null && $p['body'] === $body) { $gone++; continue; }
            $keep[] = $l;
        }
        if ($gone > 0) AtomicWriteService::write($file, $keep === [] ? '' : implode("\n", $keep) . "\n");
        return $gone;
    }

    // ---- R14: the self-check ------------------------------------------------------------

    /**
     * Read the effective authorized_keys of the plugin user. For each device:
     *  - a line with this key body that lacks `restrict` (when needed), the forced command or the from= pin is REMOVED at once;
     *  - when no safe line is left, the device is taken off the list, recorded in the Activity tray and kept in `revoked`
     *    for the Settings page;
     *  - when no line exists at all, the correct line is written again (the person's own setting, nothing looser).
     * @return array{checked:int,removed:list<array<string,string>>,reinstalled:list<string>}
     */
    public static function selfCheck(): array {
        $out = ['checked' => 0, 'removed' => [], 'reinstalled' => []];
        self::withLock(static function () use (&$out): bool {
            $side = self::readSidecar();
            $devices = is_array($side['devices'] ?? null) ? $side['devices'] : [];
            if ($devices === []) return true;
            $file = self::authFile();
            $lines = file_exists($file) ? (file($file, FILE_IGNORE_NEW_LINES) ?: []) : [];
            $defaults = self::defaults();
            $changedFile = false;
            $changedSide = false;
            foreach ($devices as $fp => $d) {
                $out['checked']++;
                $body = self::body((string)($d['pubkey'] ?? ''));
                if ($body === '') continue;
                $need = self::effectiveOptions($d, $defaults);
                $safe = 0;
                $legacy = 0;
                $keep = [];
                $bad = 0;
                foreach ($lines as $l) {
                    $p = self::parseLine($l);
                    if ($p === null || $p['body'] !== $body) { $keep[] = $l; continue; }
                    if (self::lineIsSafe($p, $need)) { $safe++; $keep[] = $l; }
                    elseif (self::lineNeedsRouterBinding($p, $need)) $legacy++;
                    else $bad++;
                }
                if ($safe > 0) {
                    if ($bad > 0 || $legacy > 0) { $lines = $keep; $changedFile = true; }
                    continue;
                }
                if ($legacy > 0) {
                    $lines = $keep;
                    $lines[] = self::keyLine((string)$d['pubkey'], $need, (string)$fp);
                    $out['reinstalled'][] = (string)$fp;
                    $changedFile = true;
                    continue;
                }
                if ($bad > 0) {
                    $lines = $keep;
                    $changedFile = true;
                    unset($side['devices'][$fp]);
                    $side['revoked'][] = ['label' => (string)$d['label'], 'fingerprint' => (string)$fp, 'time' => date('Y-m-d H:i'),
                        'reason' => 'The SSH options of this key were lost (no restrict or no forced command). The plugin removed the key.'];
                    $side['revoked'] = array_slice($side['revoked'], -20);
                    $out['removed'][] = ['label' => (string)$d['label'], 'fingerprint' => (string)$fp];
                    $changedSide = true;
                    self::record('Device key removed: options were lost', 'ChatGPT Remote device "' . (string)$d['label'] . '" (' . $fp . ') had no restrict or no forced command in the SSH key list. The plugin removed it. Add the device again.', 'system');
                    continue;
                }
                // No line at all: write the correct one again.
                $lines[] = self::keyLine((string)$d['pubkey'], $need, (string)$fp);
                $out['reinstalled'][] = (string)$fp;
                $changedFile = true;
            }
            if ($changedFile) {
                $dir = dirname($file);
                if (!is_dir($dir)) @mkdir($dir, 0700, true);
                AtomicWriteService::write($file, $lines === [] ? '' : implode("\n", $lines) . "\n");
            }
            if ($changedSide) {
                if (empty($side['devices'])) unset($side['devices']);
                self::writeSidecar($side);
            }
            return true;
        });
        return $out;
    }

    // ---- the page --------------------------------------------------------------------

    /** What the Settings section needs. No secret. @return array<string,mixed> */
    public static function status(): array {
        $side = self::readSidecar();
        $defaults = self::defaults();
        $file = self::authFile();
        $lines = file_exists($file) ? (file($file, FILE_IGNORE_NEW_LINES) ?: []) : [];
        $devices = [];
        foreach ((array)($side['devices'] ?? []) as $fp => $d) {
            $need = self::effectiveOptions($d, $defaults);
            $body = self::body((string)$d['pubkey']);
            $state = 'missing';
            foreach ($lines as $l) {
                $p = self::parseLine($l);
                if ($p === null || $p['body'] !== $body) continue;
                if (self::lineIsSafe($p, $need)) { $state = 'ok'; } else { $state = 'unsafe'; break; }
            }
            $devices[] = ['label' => (string)$d['label'], 'fingerprint' => (string)$fp, 'date' => (string)($d['date'] ?? ''),
                'restrict_mode' => (string)($d['restrict_mode'] ?? 'default'), 'from_mode' => (string)($d['from_mode'] ?? 'default'),
                'from_addr' => (string)($d['from_addr'] ?? ''), 'effective_restrict' => $need['restrict'], 'effective_from' => $need['from'], 'state' => $state,
                'router_limits' => self::deviceLimits((string)$fp),
                'limit_overrides' => ['message_bytes' => self::deviceLimitOverride($d, 'max_message_mode', 'message_bytes', self::SAFETY_CEILING_BYTES),
                    'buffer_bytes' => self::deviceLimitOverride($d, 'max_buffer_mode', 'buffer_bytes', self::SAFETY_CEILING_BYTES),
                    'stalled_timeout' => self::deviceLimitOverride($d, 'stalled_mode', 'stalled_timeout', 3600),
                    'setup_timeout' => self::deviceLimitOverride($d, 'setup_mode', 'setup_timeout', 3600)]];
        }
        $over = self::workspaceOverrides();
        $shareOver = self::workspaceShareOverrides();
        $workspaces = [];
        foreach (self::codexWorkspaces() as $w) {
            $id = (string)$w['id'];
            $remoteServer = CodexRemoteProcess::workspaceStatus($id);
            $workspaceRunning = ProcessManager::isRunning($id);
            $launchStatus = CodexRemoteProcess::workspaceLaunchStatus($id);
            $shareValue = $shareOver[$id] ?? 'default';
            $shareEnabled = self::workspaceShareEnabled($w, $shareOver, $defaults['share']);
            $shareUnavailable = $workspaceRunning && (is_array($launchStatus)
                ? (!empty($launchStatus['unavailable']) || (!empty($launchStatus['shared']) && empty($remoteServer['available'])))
                : ($shareEnabled && empty($remoteServer['available'])));
            $shareNeedsRestart = $workspaceRunning && !$shareUnavailable && (is_array($launchStatus)
                ? ($shareEnabled !== !empty($launchStatus['shared'])) : $shareEnabled);
            $workspaces[] = ['id' => $id, 'name' => (string)($w['name'] ?? basename((string)($w['path'] ?? $id))), 'override' => $over[$id] ?? 'default',
                'visible' => self::workspaceVisible($w, $over, $defaults['show']), 'workspace_running' => $workspaceRunning, 'share_override' => $shareValue,
                'share_enabled' => $shareEnabled, 'share_server_running' => !empty($remoteServer['running']),
                'share_available' => !empty($remoteServer['available']), 'share_unavailable' => $shareUnavailable, 'share_needs_restart' => $shareNeedsRestart];
        }
        $user = (string)(ConfigService::getConfig()['user'] ?? 'root');
        return [
            'status' => 'ok',
            'enabled' => $defaults['enabled'],
            'defaults' => $defaults,
            'conversation_mode' => $defaults['conversations'],
            'devices' => $devices,
            'revoked' => array_values((array)($side['revoked'] ?? [])),
            'workspaces' => $workspaces,
            'server_running' => CodexRemoteProcess::isRunning(),
            // #1088: false = the phone connects but sees no conversations (the card says why).
            'eligible_workspace' => self::hasEligibleConversationWorkspace(),
            'ssh_user' => $user === '' ? 'root' : $user,
            'host' => (string)(gethostname() ?: ''),
        ];
    }

    // ---- the app-server ----------------------------------------------------------------

    /** The forced command asks for a running server (type 3 and 4). R1. @return array{ok:bool,message:string} */
    public static function ensureServer(): array {
        $user = (string)(ConfigService::getConfig()['user'] ?? 'root');
        if ($user === '') $user = 'root';
        if (!self::enabled()) return ['ok' => false, 'message' => 'ChatGPT Remote is off.'];
        // #1088 (John, 25 Nov 2026): with no workspace in the conversation setting the phone still connects and
        // gets an empty list. A refusal here made the app show only a bare disconnect. The router answers
        // thread/list and thread/search with an empty list when no folder qualifies, so nothing more is shared.
        if (!self::hasEligibleConversationWorkspace()) {
            LifecycleLogService::log(LifecycleLogService::LEVEL_INFO, 'codex_remote', 'no_eligible_workspace', ['mode' => self::conversationMode()]);
        }
        $r = CodexRemoteProcess::ensure($user);
        return ['ok' => (bool)$r['ok'], 'message' => (string)$r['message']];
    }

    /** The stop for an array stop or an upgrade (R9, R10, R11). */
    public static function stopServer(string $reason): array {
        return CodexRemoteProcess::stop($reason === 'upgrade' ? 'upgrade' : 'array-stop');
    }

    /**
     * R6: record a refused command. The record holds a short hash and the length, never the text. The tray record is
     * limited to one a minute, so a scan cannot flood the tray. The ledger and the lifecycle log get every refusal.
     */
    public static function recordRefusal(array $verdict, ?int $now = null): void {
        $now ??= time();
        $summary = CodexRemoteCommand::refusalSummary($verdict);
        try {
            LifecycleLogService::log(LifecycleLogService::LEVEL_WARN, 'codex_remote', 'command_refused',
                ['hash' => (string)($verdict['hash'] ?? ''), 'length' => (int)($verdict['length'] ?? 0)]);
            if (class_exists(EventLedger::class)) EventLedger::append('codex_remote.refused', [], 'Codex Remote command refused', ['detail' => $summary]);
            $marker = CodexRemoteProcess::ensureControlDir() . '/last-refusal-record';
            $last = (int)@filemtime($marker);
            if ($now - $last >= 60 && class_exists(ActivityService::class)) {
                @touch($marker, $now);
                $opId = 'codexremote_refused_' . bin2hex(random_bytes(3));
                ActivityService::register($opId, 'admin', 'Codex Remote command refused', ['meta' => ['tool' => 'codex_remote', 'kind' => 'record', 'by' => ['agentName' => 'Plugin']]]);
                ActivityService::finish($opId, 'A device key sent a command that the plugin does not allow. The plugin did not run it. (' . $summary . ')');
            }
        } catch (\Throwable $e) {
            // Best effort.
        }
    }

    // ---- storage -----------------------------------------------------------------------

    private static function sidecarPath(): string {
        return SecretPaths::flashRoot() . '/' . self::SIDECAR;
    }

    /** @return array<string,mixed> */
    private static function readSidecar(): array {
        $raw = @file_get_contents(self::sidecarPath());
        $d = is_string($raw) ? json_decode($raw, true) : null;
        return is_array($d) ? $d : [];
    }

    private static function writeSidecar(array $data): void {
        $file = self::sidecarPath();
        ConfigService::refuseLiveStateInTests($file);
        if (!is_dir(dirname($file))) @mkdir(dirname($file), 0755, true);
        AtomicWriteService::writeJson($file, $data);
        @chmod($file, 0600);
    }

    /** @return mixed what $fn returns, or null when the lock was busy */
    private static function withLock(callable $fn) {
        $busy = false;
        $r = FileLock::run(rtrim(SecretPaths::stateRoot(), '/') . '/codex-remote-keys.lock', 5.0, $fn, $busy);
        return $busy ? null : $r;
    }

    /** One tray record and one ledger event. Never a private key. */
    private static function record(string $title, string $detail, string $who = ''): void {
        try {
            if (class_exists(EventLedger::class)) EventLedger::append('codex_remote.changed', [], $title, ['detail' => $detail]);
            if (class_exists(ActivityService::class)) {
                $opId = 'codexremote_' . bin2hex(random_bytes(4));
                $by = $who === 'system' ? ['agentName' => 'Plugin'] : ['agentName' => 'You'];
                ActivityService::register($opId, 'admin', $title, ['meta' => ['tool' => 'codex_remote', 'kind' => 'record', 'by' => $by]]);
                ActivityService::finish($opId, $detail);
            }
        } catch (\Throwable $e) {
            // Best effort: a record never fails the change.
        }
    }
}
