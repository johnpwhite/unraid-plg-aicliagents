<?php
/**
 * <module_context>
 *     <name>NpmSource</name>
 *     <description>NPM-registry-backed install source. Installs the package selected from the registry entry, captures npm output for a plain failure reason, discovers the installed package version and start file, and uses package-specific binary fallbacks when packages have moved.</description>
 *     <dependencies>UtilityService, LogService, VersionCheckService, AgentRegistry, NpmPackageLayout, AgentCapabilityVersions</dependencies>
 *     <constraints>Under 200 lines. The only source type backed by a persistent cache service.</constraints>
 * </module_context>
 */

namespace AICliAgents\Services\Sources;

use AICliAgents\Services\AgentRegistry;
use AICliAgents\Services\AgentCapabilityVersions;
use AICliAgents\Services\LogService;
use AICliAgents\Services\UtilityService;
use AICliAgents\Services\VersionCheckService;

class NpmSource implements AgentSource {
    /** @var callable|null Test-only streaming seam. */
    public static $execStreamingForTests = null;

    /** @var array<string,string> The package selected by this source's fetch, used to locate the staged binary. */
    private array $packagesByAgent = [];
    private string $lastError = '';

    public function fetch(string $agentId, array $agent, ?string $targetVersion, $progress): bool {
        $this->lastError = '';
        $packageResult = self::packageForTarget($agentId, $agent, $targetVersion);
        if ($packageResult['error'] !== null) {
            $this->lastError = $packageResult['error'];
            LogService::log("NpmSource::fetch: " . $this->lastError, LogService::LOG_ERROR, "NpmSource");
            return false;
        }
        $package = $packageResult['package'];
        if ($package === '') {
            LogService::log("NpmSource::fetch: agent $agentId has no npm package specified.", LogService::LOG_ERROR, "NpmSource");
            return false;
        }
        $this->packagesByAgent[$agentId] = $package;

        $agentDir  = AgentRegistry::agentInstallPath($agentId);
        $pluginDir = "/usr/local/emhttp/plugins/unraid-aicliagents";
        $versionSpec = $targetVersion ? "@$targetVersion" : "@latest";

        // #549: a cache folder of its own, removed after the install (not ~/.npm in RAM).
        $npmCache = UtilityService::npmCacheDir("install-$agentId");
        // #1617: an update starts from the files of the old version (its package-lock.json).
        $isUpdate = is_file($agentDir . '/package-lock.json');
        $cmd = "export PATH=$pluginDir/bin:\$PATH; cd " . escapeshellarg($agentDir)
             . " && npm install " . escapeshellarg($package . $versionSpec)
             . " --save-exact --no-audit --no-fund --loglevel info --cache " . escapeshellarg($npmCache) . " 2>&1";

        $currentProgress = 20;
        $tail = [];
        $res = self::execStreaming($cmd, function($line, $isError) use (&$currentProgress, $progress, &$tail) {
            $tail[] = (string)$line;
            if (count($tail) > 200) array_shift($tail);
            if (strpos($line, 'npm http fetch') !== false || strpos($line, 'npm WARN') !== false || $isError) {
                LogService::log("[NPM] $line", LogService::LOG_INFO, "NpmSource");
            } else {
                LogService::log("[NPM] $line", LogService::LOG_DEBUG, "NpmSource");
            }

            if ($currentProgress < 75) {
                $currentProgress += 0.5;
                $msg = "Installing: $line";
                if (strlen($msg) > 60) $msg = substr($msg, 0, 57) . "...";
                if ($currentProgress > 30 && $currentProgress < 35) $msg = "Fetching packages... (Est. 45s)";
                if ($currentProgress > 50 && $currentProgress < 55) $msg = "Linking dependencies... (Est. 20s)";
                if (is_callable($progress)) $progress($msg, (int)$currentProgress);
                usleep(100000);
            }
        });
        if ($res === 0) {
            // #957: the agent moved to a new npm package. Remove the old package, so its tree
            // (and its known-bad dependencies) does not stay in the install. A failure here
            // is logged and does not fail the install: the new package is already in place.
            $uninstall = NpmPackageLayout::uninstallCommand($agent, $agentDir, $pluginDir, $npmCache, $package);
            if ($uninstall !== null) {
                $ures = UtilityService::execStreaming($uninstall, function($line, $isError) {
                    LogService::log("[NPM-uninstall] $line", LogService::LOG_INFO, "NpmSource");
                });
                if ($ures !== 0) {
                    LogService::log("NpmSource::fetch: could not remove the replaced package of $agentId (exit=$ures)", LogService::LOG_WARN, "NpmSource");
                }
            }
            // #1617: npm install keeps each old library that still fits, also one with a known fault. This step renews them
            // inside their allowed ranges. --save-exact above keeps the agent itself at the chosen version. A failure is logged only.
            if ($isUpdate) {
                if (is_callable($progress)) $progress('Renewing the helper libraries...', 76);
                $renew = "export PATH=$pluginDir/bin:\$PATH; cd " . escapeshellarg($agentDir)
                       . " && npm update --no-audit --no-fund --loglevel info --cache " . escapeshellarg($npmCache) . " 2>&1";
                $urc = self::execStreaming($renew, function($line, $isError) {
                    LogService::log("[NPM-update] $line", LogService::LOG_DEBUG, "NpmSource");
                });
                if ($urc !== 0) LogService::log("NpmSource::fetch: the helper libraries of $agentId were not renewed (exit=$urc)", LogService::LOG_WARN, "NpmSource");
            }
        }
        UtilityService::removeNpmCacheDir($npmCache);

        if ($res !== 0) {
            $this->lastError = NpmPackageLayout::failureReason($tail);
            LogService::log("NpmSource::fetch: npm install failed for $agentId (exit=$res)" . ($this->lastError !== '' ? ': ' . $this->lastError : ''), LogService::LOG_ERROR, "NpmSource");
            return false;
        }
        return true;
    }

    public function stage(string $agentId, array $agent): string {
        $package = $this->packagesByAgent[$agentId] ?? NpmPackageLayout::currentPackage($agent);
        foreach (NpmPackageLayout::binaryPathsForPackage($agent, $package) as $binary) {
            if (is_file(AgentRegistry::installBinaryPath($agentId, $binary))) return $binary;
        }
        return NpmPackageLayout::entryPoint(AgentRegistry::agentInstallPath($agentId), $agent, $package);
    }

    private static function execStreaming(string $command, callable $callback): int
    {
        if (defined('AICLI_TEST_TMP') && is_callable(self::$execStreamingForTests)) {
            return (int)(self::$execStreamingForTests)($command, $callback);
        }
        return (int)UtilityService::execStreaming($command, $callback);
    }

    public function discoverVersion(string $agentId, array $agent): ?string {
        $preferredPackage = $this->packagesByAgent[$agentId] ?? '';
        return NpmPackageLayout::installedVersion(
            AgentRegistry::agentInstallPath($agentId),
            $agent,
            $preferredPackage !== '' ? $preferredPackage : null
        );
    }

    public function checkUpdates(string $agentId, array $agent, string $channel): ?array {
        if (AgentRegistry::normalizeChannel($channel) === 'pinned') return null;
        $cache = VersionCheckService::checkAllAgents(true);
        $agentCache = $cache[$agentId] ?? null;
        if (!$agentCache || empty($agentCache['dist_tags'])) return null;

        $installed = AgentRegistry::getInstalledVersion($agentId);
        $resolution = VersionCheckService::resolveChannelTarget(
            $channel,
            AgentRegistry::getPinned($agentId),
            (array)$agentCache['dist_tags']
        );
        $channelVersion = $resolution['target'];
        if ($channelVersion === null || $resolution['error'] !== null) return null;
        if ($resolution['fallback']) {
            LogService::log(
                "NpmSource: $agentId channel {$resolution['channel']} has no primary dist-tag; using {$resolution['resolved_tag']}.",
                LogService::LOG_WARN,
                "NpmSource"
            );
        }

        $cmp = version_compare($channelVersion, $installed);
        return [
            'installed_version' => $installed,
            'latest_version'    => $channelVersion,
            'channel'           => $channel,
            'has_update'        => ($cmp > 0),
            'has_downgrade'     => ($cmp < 0),
            'version_mismatch'  => ($cmp !== 0),
        ];
    }

    /** @return array{package:string,error:?string} */
    public static function packageForTarget(string $agentId, array $agent, ?string $targetVersion): array {
        return AgentCapabilityVersions::npmPackageForTarget($agentId, $targetVersion, $agent);
    }

    public function lastError(): string {
        return $this->lastError;
    }
}
