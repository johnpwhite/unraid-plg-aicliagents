<?php
/**
 * <module_context>
 *     <name>TarballSource</name>
 *     <description>Install source for agents distributed as a versioned URL template (e.g. https://example.com/foo-{version}-linux.tar.gz) outside GitHub Releases. Version resolution requires either a pinned target_version or a source.version_index_url returning plain text. #996: the download is checked against the npm registry dist.integrity or source.checksum_url before it is unpacked.</description>
 *     <dependencies>GithubReleaseSource (reused for archive extraction behavior), LogService, AgentRegistry</dependencies>
 *     <constraints>Beta channel is unsupported — logs WARN and falls back to latest.</constraints>
 * </module_context>
 */

namespace AICliAgents\Services\Sources;

use AICliAgents\Services\AgentRegistry;
use AICliAgents\Services\LogService;

class TarballSource implements AgentSource {
    /** The download folder: under the state root (the sandbox under test). */
    public static function dlBase(): string { return \AICliAgents\Services\SecretPaths::stateRoot() . '/dl'; }

    /** Test seam: a callable(string $cmd): ?string that stands in for shell_exec in the download step. */
    public static $shellSeam = null;

    /** Test seam: a download folder that replaces dlBase() (null keeps dlBase()). */
    public static ?string $dlBaseOverride = null;

    /**
     * #996: agents of this source whose vendor publishes no checksum, with the reason. An agent
     * in this list installs with a warning in the log; every other agent needs an npm registry
     * dist.integrity value or a source.checksum_url, or its install stops. Empty today: no
     * registered agent uses this source.
     *
     * @return array<string,string> agent id => reason
     */
    public static function noChecksumAgents(): array {
        return [];
    }

    private static string $lastError = '';

    /** The plain reason of the last failed fetch ('' when none). */
    public function lastError(): string { return self::$lastError; }

    /**
     * #996: check a downloaded tarball against what its vendor published, before it is unpacked.
     *   1. An npm registry tarball (source.npm_package, or a registry.npmjs.org/<pkg>/-/<file>.tgz
     *      address): the registry's dist.integrity (SHA-512) for that version must match.
     *   2. Otherwise source.checksum_url ({version}, {arch} and {file} placeholders): a
     *      SHA256SUMS-style file that must name this file with a matching SHA-256.
     *   3. Otherwise the install stops, unless the agent is in noChecksumAgents().
     * Returns null when the file is good, else the plain reason the install stopped.
     */
    public static function verifyDownload(string $agentId, array $src, string $url, string $version, string $arch, string $file): ?string {
        $fileName = basename((string)(parse_url($url, PHP_URL_PATH) ?: $file));
        $pkg = (string)($src['npm_package'] ?? '');
        $npmVersion = $version;
        if ($pkg === '') {
            $coords = DownloadIntegrity::npmTarballCoordinates($url);
            if ($coords !== null) [$pkg, $npmVersion] = $coords;
        }
        if ($pkg !== '') {
            $metaUrl = DownloadIntegrity::npmVersionUrl($pkg, $npmVersion);
            $meta = json_decode((string)DownloadIntegrity::fetchText($metaUrl), true);
            $sri = is_array($meta) ? (string)($meta['dist']['integrity'] ?? '') : '';
            if ($sri === '') {
                return "The npm registry gives no integrity value for $pkg $npmVersion, so the download cannot be checked. Nothing was installed. Try again later.";
            }
            if (!DownloadIntegrity::sriMatches($file, $sri)) {
                return "The download of $pkg $npmVersion does not match the integrity value of the npm registry. "
                    . 'The file may be damaged or changed. Nothing was installed. Try again later.';
            }
            LogService::log("TarballSource: $agentId: $pkg $npmVersion matches the npm registry integrity value.", LogService::LOG_INFO, "TarballSource");
            return null;
        }
        $sumsTpl = (string)($src['checksum_url'] ?? '');
        if ($sumsTpl !== '') {
            $sumsUrl = str_replace(['{version}', '{arch}', '{file}'], [$version, $arch, $fileName], $sumsTpl);
            $text = DownloadIntegrity::fetchText($sumsUrl);
            $expected = $text !== null ? DownloadIntegrity::sha256FromChecksumText($text, $fileName) : null;
            if ($expected === null) {
                return "The checksum file of $fileName could not be read or does not name it, so the download cannot be checked. Nothing was installed. Try again later.";
            }
            $actual = DownloadIntegrity::sha256File($file);
            if ($actual === null || !hash_equals($expected, $actual)) {
                return "The download of $fileName does not match its published checksum. "
                    . 'The file may be damaged or changed. Nothing was installed. Try again later.';
            }
            LogService::log("TarballSource: $agentId: $fileName matches its published checksum.", LogService::LOG_INFO, "TarballSource");
            return null;
        }
        $why = self::noChecksumAgents()[$agentId] ?? null;
        if ($why !== null) {
            LogService::log("TarballSource: $agentId: $fileName is not checked: $why", LogService::LOG_WARN, "TarballSource");
            return null;
        }
        return "The vendor publishes no checksum for $fileName, so the download cannot be checked. Nothing was installed.";
    }

    public function fetch(string $agentId, array $agent, ?string $targetVersion, $progress): bool {
        self::$lastError = '';
        $src = $agent['source'] ?? [];
        $urlTpl = (string)($src['url'] ?? '');
        if ($urlTpl === '') {
            LogService::log("TarballSource: missing url template for $agentId", LogService::LOG_ERROR, "TarballSource");
            return false;
        }

        $version = $targetVersion && $targetVersion !== 'latest' ? $targetVersion : $this->resolveLatest($src);
        if (!$version) {
            LogService::log("TarballSource: could not resolve a version for $agentId (no version_index_url, no pinned target)", LogService::LOG_ERROR, "TarballSource");
            return false;
        }

        $url = str_replace(['{version}', '{arch}'], [$version, $this->arch()], $urlTpl);
        // WP #1083: HTTPS-only validation on the resolved download URL.
        if (!UrlValidator::requireHttps($url, "TarballSource::fetch url ($agentId)")) {
            return false;
        }
        $agentDir = AgentRegistry::agentInstallPath($agentId);
        @mkdir("$agentDir/pkg", 0755, true);

        if (is_callable($progress)) $progress("Downloading {$version}...", 35);
        $dlDir = (self::$dlBaseOverride ?? self::dlBase()) . "/$agentId";
        @mkdir($dlDir, 0755, true);
        $dlPath = $dlDir . '/' . basename(parse_url($url, PHP_URL_PATH) ?: 'tarball.bin');
        // R-120 (#662): curl must end with exit code 0. A download cut short by the 300 s limit
        // leaves a partial file and exit code 28 (or 18); it is deleted, never extracted.
        $dl = 'curl -fL -m 300 -o ' . escapeshellarg($dlPath) . ' ' . escapeshellarg($url) . ' 2>&1; echo __RC=$?';
        $dlOut = (string)(self::$shellSeam !== null ? (self::$shellSeam)($dl) : @shell_exec($dl));
        $dlOk = preg_match('/__RC=(\d+)\s*$/', $dlOut, $dm) === 1 && (int)$dm[1] === 0;
        if (!$dlOk || !file_exists($dlPath) || filesize($dlPath) === 0) {
            @unlink($dlPath);
            LogService::log("TarballSource: download failed for $agentId from $url", LogService::LOG_ERROR, "TarballSource");
            return false;
        }

        // #996: the file must be the file the vendor published, before it is unpacked.
        $bad = self::verifyDownload($agentId, $src, $url, (string)$version, $this->arch(), $dlPath);
        if ($bad !== null) {
            self::$lastError = $bad;
            LogService::log("TarballSource: $agentId: $bad", LogService::LOG_ERROR, "TarballSource");
            @unlink($dlPath);
            return false;
        }

        if (is_callable($progress)) $progress("Extracting…", 55);
        if (!self::extractArchive($dlPath, "$agentDir/pkg")) return false;
        @unlink($dlPath);

        @file_put_contents("$agentDir/VERSION", $version);
        return true;
    }

    public function stage(string $agentId, array $agent): string {
        return (new GithubReleaseSource())->stage($agentId, $agent);
    }

    public function discoverVersion(string $agentId, array $agent): ?string {
        $agentDir = AgentRegistry::agentInstallPath($agentId);
        // The staged generation's binary, not the one in service (2026-09-24).
        $bin = AgentRegistry::installBinaryPath($agentId, (string)($agent['binary'] ?? ''));
        $probe = $agent['source']['version_probe'] ?? '{binary} --version';
        if ($bin !== '' && file_exists($bin)) {
            $cmd = str_replace('{binary}', escapeshellarg($bin), $probe) . ' 2>&1';
            $out = @shell_exec($cmd) ?: '';
            // Some probes print a tool dependency before the agent version
            // (for example: "curl 8.5.0; agent 1.2.3"). Prefer the labelled
            // agent version, then keep the first-version fallback for legacy
            // output that has no label.
            if (preg_match('/\bagent(?:\s+version)?\s*[:=]?\s*v?(\d+\.\d+\.\d+(?:[-+][\w.]+)?)/i', $out, $m)) return $m[1];
            if (preg_match('/(\d+\.\d+\.\d+(?:[-+][\w.]+)?)/', $out, $m)) return $m[1];
        }
        if (file_exists("$agentDir/VERSION")) {
            $v = trim((string)@file_get_contents("$agentDir/VERSION"));
            if ($v !== '') return $v;
        }
        return null;
    }

    public function checkUpdates(string $agentId, array $agent, string $channel): ?array {
        if ($channel === 'beta') {
            LogService::log("TarballSource: beta channel is unsupported for $agentId; falling back to latest.", LogService::LOG_WARN, "TarballSource");
        }
        $src = $agent['source'] ?? [];
        $latest = $this->resolveLatest($src);
        if (!$latest) return null;

        $installed = AgentRegistry::getInstalledVersion($agentId);
        $cmp = version_compare($latest, $installed);
        return [
            'installed_version' => $installed,
            'latest_version'    => $latest,
            'channel'           => 'latest',
            'has_update'        => ($cmp > 0),
            'has_downgrade'     => ($cmp < 0),
            'version_mismatch'  => ($cmp !== 0),
        ];
    }

    private function resolveLatest(array $src): ?string {
        $indexUrl = (string)($src['version_index_url'] ?? '');
        if ($indexUrl === '') return null;
        // WP #1083: HTTPS-only on the version index endpoint. A non-HTTPS
        // index could be MITM'd to advertise a fake "latest" pointer.
        if (!UrlValidator::requireHttps($indexUrl, 'TarballSource::resolveLatest version_index_url')) {
            return null;
        }
        $cmd = 'curl -fsSL -m 15 ' . escapeshellarg($indexUrl) . ' 2>/dev/null';
        $body = @shell_exec($cmd);
        if (empty($body)) return null;
        $body = trim((string)$body);
        if (preg_match('/^(\d+\.\d+\.\d+(?:[-+][\w.]+)?)$/D', $body, $m)) return $m[1];
        $data = json_decode($body, true);
        if (is_array($data) && !empty($data['latest'])) return (string)$data['latest'];
        return null;
    }

    private function arch(): string {
        $m = trim((string)@shell_exec('uname -m 2>/dev/null'));
        return $m ?: 'x86_64';
    }

    private static function extractArchive(string $archive, string $destDir): bool {
        $lower = strtolower($archive);
        $cmd = null;
        if (preg_match('/\.tar\.gz$|\.tgz$/', $lower))       $cmd = 'tar -xzf ' . escapeshellarg($archive) . ' -C ' . escapeshellarg($destDir);
        elseif (preg_match('/\.tar\.bz2$|\.tbz2$/', $lower)) $cmd = 'tar -xjf ' . escapeshellarg($archive) . ' -C ' . escapeshellarg($destDir);
        elseif (preg_match('/\.tar\.xz$|\.txz$/', $lower))   $cmd = 'tar -xJf ' . escapeshellarg($archive) . ' -C ' . escapeshellarg($destDir);
        elseif (preg_match('/\.zip$/', $lower))              $cmd = 'unzip -q ' . escapeshellarg($archive) . ' -d ' . escapeshellarg($destDir);
        if ($cmd === null) {
            return @copy($archive, $destDir . '/' . basename($archive));
        }
        $out = @shell_exec($cmd . ' 2>&1; echo __RC=$?');
        if (!preg_match('/__RC=(\d+)/', (string)$out, $m) || (int)$m[1] !== 0) {
            LogService::log("TarballSource::extract failed: " . trim((string)$out), LogService::LOG_ERROR, "TarballSource");
            return false;
        }
        return true;
    }
}
