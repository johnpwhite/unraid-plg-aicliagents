<?php
/**
 * <module_context>
 *     <name>InstallerScriptTrust</name>
 *     <description>Records the SHA-256 of each vendor install script that ran (#996), in installer-hashes.json on flash next to versions.json. An install that a person starts runs the script and records its hash. An automatic install (the silent self-heal of a lost agent) runs a script only when its hash is the recorded one; a changed or unrecorded script is not run, and the install puts a pending item in the Activity tray for a person to approve.</description>
 *     <dependencies>SecretPaths, AtomicWriteService, ActivityService, HumanIdentity, LogService, AgentRegistry</dependencies>
 *     <constraints>There is no setting that turns the hash check off. The setting `auto_update_script_agents` (off by default) stops every automatic install of a script-installed agent before the check runs. Only a person's Approve in the Activity tray (AdminService::approvePending) starts the changed script. No MCP tool or CLI action proposes or approves this item for an agent.</constraints>
 * </module_context>
 */

namespace AICliAgents\Services;

final class InstallerScriptTrust {
    /** The pending-item tool name. It is not an agent tool: only an automatic install writes it. */
    public const TOOL = 'aicli_approve_agent_installer';

    /** The config key of the setting that allows an automatic install to run a vendor install script (#996). */
    public const SETTING = 'auto_update_script_agents';

    /**
     * True while an AUTOMATIC install runs in this process (the self-heal of a lost agent).
     * The install paths that a person starts leave it false.
     */
    public static bool $automatic = false;

    /** The record file, on flash beside versions.json, so it survives a reboot. */
    public static function storePath(): string {
        return SecretPaths::flashRoot() . '/installer-hashes.json';
    }

    /** @return array<string,array<string,mixed>> agent id => {sha256, url, recordedAt, by} */
    public static function all(): array {
        $data = json_decode((string)@file_get_contents(self::storePath()), true);
        return is_array($data) ? $data : [];
    }

    /** The recorded SHA-256 of the agent's install script, or null when none is recorded. */
    public static function recorded(string $agentId): ?string {
        $h = (string)(self::all()[$agentId]['sha256'] ?? '');
        return preg_match('/^[0-9a-f]{64}$/D', $h) ? $h : null;
    }

    /** Record the hash of a script that ran (or that a person approved). */
    public static function record(string $agentId, string $sha256, string $url, string $by): bool {
        if (!preg_match('/^[0-9a-f]{64}$/D', $sha256)) return false;
        $all = self::all();
        $all[$agentId] = ['sha256' => $sha256, 'url' => $url, 'recordedAt' => gmdate('c'), 'by' => $by];
        @mkdir(dirname(self::storePath()), 0755, true);
        $ok = AtomicWriteService::writeJson(self::storePath(), $all);
        if (!$ok) LogService::log("InstallerScriptTrust: could not record the installer hash of $agentId.", LogService::LOG_WARN, 'InstallerScriptTrust');
        return $ok;
    }

    /**
     * May this install run the script with this hash? A person's install always may. An
     * automatic install may only when the hash is the recorded one.
     */
    public static function mayRun(string $agentId, string $sha256, bool $automatic): bool {
        if (!$automatic) return true;
        $known = self::recorded($agentId);
        return $known !== null && hash_equals($known, $sha256);
    }

    /**
     * The setting "Automatic updates for script-installed agents" (config key SETTING). Off by
     * default. When it is Off, an automatic install never runs a vendor install script: a person
     * installs or upgrades a script-installed agent in the Store. The version check still shows
     * that an update exists.
     */
    public static function automaticUpdatesEnabled(): bool {
        try {
            return (string)(ConfigService::getConfig()[self::SETTING] ?? '0') === '1';
        } catch (\Throwable $e) {
            return false;
        }
    }

    /** The tray question for a changed installer. */
    public static function question(string $agentName): string {
        return "The installer of $agentName changed since the last install. Approve to run it.";
    }

    /** The id of the pending item for one agent and one script hash (one item, however often the install retries). */
    public static function opId(string $agentId, string $sha256): string {
        return 'pending_installer_' . preg_replace('/[^A-Za-z0-9_.-]/', '_', $agentId) . '_' . substr($sha256, 0, 16);
    }

    /**
     * Put the pending item in the Activity tray (or keep the one that waits already).
     * Returns the item id, or null when it could not be written.
     */
    public static function propose(string $agentId, string $sha256, string $url, string $version = '', string $agentName = ''): ?string {
        $opId = self::opId($agentId, $sha256);
        $existing = ActivityService::get($opId);
        if ($existing !== null && (string)($existing['status'] ?? '') === ActivityService::STATUS_PENDING_APPROVAL) {
            return $opId;
        }
        $name = $agentName !== '' ? $agentName : $agentId;
        if ($agentName === '') try {
            $name = (string)(AgentRegistry::getRegistry()[$agentId]['name'] ?? $agentId);
        } catch (\Throwable $e) { /* keep the id */ }
        $old = self::recorded($agentId);
        $statement = self::question($name)
            . ' An automatic install found that the install script from ' . $url . ' is not the one that ran last time'
            . ($old === null ? ' (no earlier script is recorded)' : '')
            . ', so it did not run it. The script runs as root. Approve runs it now and records it as the trusted script.'
            . ' Reject keeps the current state. New SHA-256: ' . $sha256 . ($old !== null ? '; recorded SHA-256: ' . $old : '') . '.';
        $entry = ActivityService::propose($opId, self::TOOL, $statement,
            ['agentId' => $agentId, 'sha256' => $sha256, 'url' => $url, 'oldSha256' => (string)$old, 'version' => $version],
            [], ['label' => self::question($name)]);
        if ($entry === null) return null;
        LogService::log("InstallerScriptTrust: the installer of $agentId changed (new $sha256, recorded " . ($old ?? 'none') . "); an automatic install did not run it and asks a person.", LogService::LOG_WARN, 'InstallerScriptTrust');
        return $opId;
    }

    /** Test seam: fn(string $agentId, string $version): array that stands in for AgentHandler::installCore. Null in production. */
    public static $installer = null;

    /**
     * A person approved the changed installer. Record its hash as trusted, then start the
     * install the same way a person's Store click does (a person's install runs the script
     * and records the hash it ran).
     *
     * @param array<string,mixed> $params
     * @return array<string,mixed>
     */
    public static function executeApproved(array $params): array {
        $agentId = (string)($params['agentId'] ?? '');
        $sha = (string)($params['sha256'] ?? '');
        if ($agentId === '' || !preg_match('/^[0-9a-f]{64}$/D', $sha)) return ['error' => 'This pending item has no agent or script hash recorded.'];
        if (self::$installer !== null && !class_exists('PHPUnit\\Framework\\TestCase', false)) {
            self::$installer = null;
            throw new \RuntimeException('InstallerScriptTrust::$installer is a test seam: it is refused outside a unit run, and nothing was installed.');
        }
        self::record($agentId, $sha, (string)($params['url'] ?? ''), 'approved:' . HumanIdentity::name());
        $result = self::$installer !== null
            ? (self::$installer)($agentId, (string)($params['version'] ?? ''))
            : \AICliAgents\Handlers\AgentHandler::installCore($agentId, (string)($params['version'] ?? ''), '', false);
        if (($result['status'] ?? '') !== 'ok') {
            return ['error' => (string)($result['message'] ?? 'The install could not be started.')];
        }
        return ['agentId' => $agentId, 'finishText' => 'install started'];
    }
}
