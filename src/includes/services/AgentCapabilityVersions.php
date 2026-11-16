<?php

namespace AICliAgents\Services;

use AICliAgents\Services\Sources\NpmPackageLayout;

/**
 * Version rules for agent features whose support changes between releases.
 * The installed value is read from the active agent's versions.json record.
 */
final class AgentCapabilityVersions
{
    /** @var array<string,array<string,array>>|null Test-only capability ranges. */
    private static ?array $capabilitiesForTests = null;

    /** A minimum is inclusive. A maximum is exclusive. */
    private const CAPABILITIES = [
        'claude-code' => [
            // This floor is owner policy. The tagged 2.1.302 release notes do
            // not verify these CLI flags, so exact support is not verified.
            'launch.readonly' => [
                'min' => '2.1.302',
                'feature' => 'the read-only launch options',
                'unknownAllowed' => true,
                'prereleaseCore' => true,
            ],
        ],
        'pi-coder' => [
            // Pi 1.x reads MCP servers from ~/.pi/agent/mcp.json (official docs/mcp.md of the pi repository).
            // Pi 0.73.1 and 0.74.x are not known to read it, so the Config Hub skips Pi below 1.0.0 (#958).
            'hub.mcp' => ['min' => '1.0.0', 'feature' => 'MCP servers'],
        ],
        'opencode2' => [
            'launch.unattended' => ['min' => '2.0.0', 'feature' => '--auto'],
            'launch.prompt' => ['min' => '2.0.0', 'feature' => '--prompt'],
        ],
    ];

    /**
     * Owner-selected maintained-package boundary. npm metadata lists 0.73.1
     * in the old package and 0.74.0 in the current package:
     * https://registry.npmjs.org/%40mariozechner%2fpi-coding-agent
     * https://registry.npmjs.org/%40earendil-works%2fpi-coding-agent
     * Package names still come only from the agent registry entry.
     */
    private const PI_OLD_PACKAGE_BEFORE = '0.74.0';

    private const AGENT_NAMES = [
        'claude-code' => 'Claude Code',
        'opencode2' => 'OpenCode 2',
        'pi-coder' => 'Pi Coder',
    ];

    public static function hasCapability(string $agentId, string $capability): bool
    {
        $capabilities = self::$capabilitiesForTests ?? self::CAPABILITIES;
        return isset($capabilities[$agentId][$capability]);
    }

    /** Replace ranges in PHPUnit only so projection can exercise a future-gated capability. */
    public static function setCapabilitiesForTests(?array $capabilities): void
    {
        if (!defined('AICLI_TEST_TMP')) throw new \LogicException('Capability test overrides are disabled outside PHPUnit.');
        self::$capabilitiesForTests = $capabilities;
    }

    /**
     * Decide whether one range-gated feature is safe for the installed version.
     * OpenCode beta/dev builds use npm's published synthetic version forms and
     * are newer than release versions. Claude read-only mode keeps its exception:
     * unknown versions do not block it, and a matching prerelease core counts.
     *
     * @return array{supported:bool,version:?string,range:?array,reason:string}
     */
    public static function evaluate(string $agentId, string $capability, ?string $installedVersion): array
    {
        $capabilities = self::$capabilitiesForTests ?? self::CAPABILITIES;
        $range = $capabilities[$agentId][$capability] ?? null;
        if (!is_array($range)) {
            return ['supported' => true, 'version' => self::releaseVersion($installedVersion), 'range' => null, 'reason' => ''];
        }

        $version = self::releaseVersion($installedVersion);
        $isOpenCodePreview = $agentId === 'opencode2' && self::isOpenCodePreview($installedVersion);
        $required = self::rangeText($range);
        $name = self::AGENT_NAMES[$agentId] ?? $agentId;
        $feature = (string)($range['feature'] ?? 'this feature');
        if ($version === null && !$isOpenCodePreview) {
            if (!empty($range['unknownAllowed'])) {
                return ['supported' => true, 'version' => null, 'range' => $range, 'reason' => ''];
            }
            return [
                'supported' => false,
                'version' => null,
                'range' => $range,
                'reason' => "The installed version of $name is unknown, so the plugin cannot safely use $feature. It requires $required.",
            ];
        }

        if ($isOpenCodePreview) {
            // Synthetic beta builds are later than every release. They meet every
            // minimum, and therefore also exceed any release maximum.
            if (isset($range['max'])) {
                return [
                    'supported' => false,
                    'version' => trim((string)$installedVersion),
                    'range' => $range,
                    'reason' => "$name version " . trim((string)$installedVersion) . " cannot use $feature. It requires $required.",
                ];
            }
            return ['supported' => true, 'version' => trim((string)$installedVersion), 'range' => $range, 'reason' => ''];
        }

        $comparisonVersion = $version;
        if (!empty($range['prereleaseCore'])) $comparisonVersion = explode('-', $version, 2)[0];
        if (isset($range['min']) && version_compare($comparisonVersion, (string)$range['min'], '<')) {
            return [
                'supported' => false,
                'version' => $version,
                'range' => $range,
                'reason' => "$name version $version cannot use $feature. It requires $required.",
            ];
        }
        if (isset($range['max']) && version_compare($comparisonVersion, (string)$range['max'], '>=')) {
            return [
                'supported' => false,
                'version' => $version,
                'range' => $range,
                'reason' => "$name version $version cannot use $feature. It requires $required.",
            ];
        }

        return ['supported' => true, 'version' => $version, 'range' => $range, 'reason' => ''];
    }

    /** Extract a release version and prerelease label; sentinels and malformed values are unknown. */
    public static function releaseVersion(?string $version): ?string
    {
        $version = trim((string)$version);
        if ($version === '' || in_array(strtolower($version), ['unknown', 'installed', '0.0.0'], true)) return null;
        if (preg_match('/^v?(\d+(?:\.\d+)*)(?:-([0-9A-Za-z.-]+))?(?:\\+([0-9A-Za-z.-]+))?(?:\\s+\\([^)]*\\))?$/D', $version, $m) !== 1 || $m[1] === '0.0.0') return null;
        return $m[1] . (empty($m[2] ?? '') ? '' : '-' . $m[2]);
    }

    private static function isOpenCodePreview(?string $version): bool
    {
        // The npm CLI registry publishes beta/dev tags in this form:
        // https://registry.npmjs.org/%40opencode%2fcli
        // Other synthetic labels are not verified as CLI builds and stay unknown.
        return preg_match('/^0\\.0\\.0-(?:beta|dev)-\\d+$/D', trim((string)$version)) === 1;
    }

    /**
     * Resolve an install package from the target release and the registry entry.
     * Dist-tags such as latest and beta use the registry's current package.
     * Package names are read from the registry entry. Owner decision (2026-11-11):
     * old Pi pins are refused; the deprecated package is not an install target.
     *
     * @param array<string,mixed> $agent
     * @return array{package:string,error:?string}
     */
    public static function npmPackageForTarget(string $agentId, ?string $targetVersion, array $agent): array
    {
        $default = NpmPackageLayout::currentPackage($agent);
        if ($default === '') return ['package' => '', 'error' => null];
        if ($targetVersion === null || trim($targetVersion) === '') return ['package' => $default, 'error' => null];

        $target = trim($targetVersion);
        $version = self::releaseVersion($target);
        if ($version === null) {
            // A valid npm dist-tag is a package selector, not a version. Use the
            // registry package and let npm resolve the tag.
            if (preg_match('/^[A-Za-z][A-Za-z0-9._-]{0,63}$/D', $target) === 1) {
                return ['package' => $default, 'error' => null];
            }
            return ['package' => '', 'error' => "Cannot select an npm package for $agentId because target '$target' is neither a release version nor a valid dist-tag."];
        }

        if ($agentId === 'pi-coder' && version_compare($version, self::PI_OLD_PACKAGE_BEFORE, '<')) {
            return [
                'package' => '',
                'error' => '0.73.x is only in the old, deprecated package, which has a known flaw; the oldest maintained version is 0.74.0.',
            ];
        }

        return ['package' => $default, 'error' => null];
    }

    /** @param array{min?:string,max?:string} $range */
    private static function rangeText(array $range): string
    {
        if (isset($range['min'], $range['max'])) return 'version ' . $range['min'] . ' or newer and before ' . $range['max'];
        if (isset($range['min'])) return 'version ' . $range['min'] . ' or newer';
        if (isset($range['max'])) return 'a version before ' . $range['max'];
        return 'a supported version';
    }
}
