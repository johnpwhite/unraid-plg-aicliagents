<?php
/**
 * <module_context>
 *     <name>GithubReleaseSource</name>
 *     <description>Install source backed by GitHub Releases. Downloads an asset matching source.asset_pattern (with {arch}/{version} placeholders), unpacks tar.gz/tar.bz2/zip/raw, and lifts source.binary_in_archive to AGENT_BASE/$id/bin/$executable. #996: the asset is checked against the GitHub asset digest and the release checksum file before it is unpacked; with no published checksum the install stops.</description>
 *     <dependencies>UtilityService, LogService, AgentRegistry</dependencies>
 *     <constraints>No external PHP libs; shells out to curl + tar/unzip. GitHub API is unauthenticated (60 req/hr per IP) which is fine for a single-home install.</constraints>
 * </module_context>
 */

namespace AICliAgents\Services\Sources;

use AICliAgents\Services\AgentRegistry;
use AICliAgents\Services\LogService;

class GithubReleaseSource implements AgentSource {
    /** The download folder: under the state root (the sandbox under test). */
    public static function dlBase(): string { return \AICliAgents\Services\SecretPaths::stateRoot() . '/dl'; }
    const API_BASE = 'https://api.github.com';

    /**
     * #996: agents whose GitHub releases publish no checksum, with the reason. An agent in
     * this list installs with a warning in the log; every other agent needs a published
     * checksum, or its install stops. Empty today: goose (block/goose) has a GitHub asset
     * digest on every release asset (checked 2026-11-16 on v1.59.2), but no checksum file.
     *
     * @return array<string,string> agent id => reason
     */
    public static function noChecksumAgents(): array {
        return [];
    }

    /** The plain reason of the last failed fetch ('' when none). */
    private static string $lastError = '';

    public function lastError(): string { return self::$lastError; }

    /**
     * The names of release assets that can hold the checksum of $assetName, in the order
     * they are tried. source.checksum_asset (an exact name, with {asset} and {version}
     * placeholders) comes first when the registry sets it.
     *
     * @return list<string>
     */
    public static function checksumAssetNames(string $assetName, array $src = [], string $version = ''): array {
        $names = [];
        $custom = (string)($src['checksum_asset'] ?? '');
        if ($custom !== '') $names[] = str_replace(['{asset}', '{version}'], [$assetName, $version], $custom);
        foreach (["$assetName.sha256", "$assetName.sha256sum", "$assetName.sha256.txt",
                  'SHA256SUMS', 'SHA256SUMS.txt', 'sha256sums.txt', 'checksums.txt', 'checksums.sha256'] as $n) {
            if (!in_array($n, $names, true)) $names[] = $n;
        }
        return $names;
    }

    /**
     * #996: check a downloaded release asset against what the vendor published. Two
     * sources count, and every one that exists must match:
     *   1. the GitHub asset digest ("sha256:<hex>" in the release data);
     *   2. a checksum file in the same release (checksumAssetNames(), or any asset whose
     *      name ends in "checksums.txt" / "sha256sums").
     * When neither exists, the install stops, unless the agent is in noChecksumAgents().
     * Returns null when the file is good, else the plain reason the install stopped.
     */
    public static function verifyAsset(string $agentId, array $release, array $asset, string $file, array $src = []): ?string {
        $name = (string)($asset['name'] ?? basename($file));
        $tag = (string)($release['tag_name'] ?? '?');
        $actual = DownloadIntegrity::sha256File($file);
        if ($actual === null) return "The downloaded file $name could not be read, so it was not checked.";
        $checked = 0;

        $digest = DownloadIntegrity::githubDigest($asset);
        if ($digest !== null) {
            if (!hash_equals($digest, $actual)) {
                return "The download of $name ($tag) does not match the checksum that GitHub publishes for it. "
                    . 'The file may be damaged or changed. Nothing was installed. Try again later.';
            }
            $checked++;
        }

        $byName = [];
        foreach ((is_array($release['assets'] ?? null) ? $release['assets'] : []) as $a) {
            $n = is_array($a) ? (string)($a['name'] ?? '') : '';
            if ($n !== '' && $n !== $name) $byName[$n] = $a;
        }
        $candidates = [];
        foreach (self::checksumAssetNames($name, $src, ltrim($tag, 'v')) as $n) {
            if (isset($byName[$n])) $candidates[$n] = $byName[$n];
        }
        foreach ($byName as $n => $a) {
            $l = strtolower($n);
            if (!isset($candidates[$n]) && (substr($l, -13) === 'checksums.txt' || substr($l, -10) === 'sha256sums')) {
                $candidates[$n] = $a;
            }
        }
        foreach ($candidates as $n => $c) {
            $url = (string)($c['browser_download_url'] ?? '');
            if ($url === '') continue;
            $text = DownloadIntegrity::fetchText($url);
            if ($text === null) continue;
            $expected = DownloadIntegrity::sha256FromChecksumText($text, $name);
            if ($expected === null) continue;
            if (!hash_equals($expected, $actual)) {
                return "The download of $name ($tag) does not match the checksum in $n. "
                    . 'The file may be damaged or changed. Nothing was installed. Try again later.';
            }
            $checked++;
            break;
        }

        if ($checked > 0) {
            LogService::log("GithubReleaseSource: $agentId: $name ($tag) matches the published checksum ($checked check(s)).", LogService::LOG_INFO, "GithubReleaseSource");
            return null;
        }
        $why = self::noChecksumAgents()[$agentId] ?? null;
        if ($why !== null) {
            LogService::log("GithubReleaseSource: $agentId: $name ($tag) is not checked: " . $why, LogService::LOG_WARN, "GithubReleaseSource");
            return null;
        }
        return "The release $tag publishes no checksum for $name, so the download cannot be checked. "
            . 'Nothing was installed. Choose a newer version, or report this to the plugin author.';
    }

    public function fetch(string $agentId, array $agent, ?string $targetVersion, $progress): bool {
        self::$lastError = '';
        $src = $agent['source'] ?? [];
        $repo = (string)($src['repo'] ?? '');
        $pattern = (string)($src['asset_pattern'] ?? '');
        if ($repo === '' || $pattern === '') {
            LogService::log("GithubReleaseSource: missing repo or asset_pattern for $agentId", LogService::LOG_ERROR, "GithubReleaseSource");
            return false;
        }

        if (is_callable($progress)) $progress("Resolving release…", 22);
        $release = $this->resolveRelease($repo, $targetVersion, $pattern);
        if (!$release) {
            LogService::log("GithubReleaseSource: no release found for $repo (target=$targetVersion)", LogService::LOG_ERROR, "GithubReleaseSource");
            self::$lastError = 'Could not find ' . (string)($agent['name'] ?? $agentId) . ' '
                . (($targetVersion && $targetVersion !== 'latest') ? "version $targetVersion" : 'a release')
                . ' on GitHub. Check that this server can reach github.com, then try again.';
            return false;
        }

        $version = ltrim((string)($release['tag_name'] ?? ''), 'v');
        $resolvedPattern = $this->interpolate($pattern, ['arch' => $this->arch(), 'version' => $version]);
        $asset = $this->matchAsset($release['assets'] ?? [], $resolvedPattern);
        if (!$asset) {
            $names = array_map(fn($a) => $a['name'] ?? '', $release['assets'] ?? []);
            LogService::log("GithubReleaseSource: no asset matching '$resolvedPattern' in $repo@" . ($release['tag_name'] ?? '?') . ". Present: " . implode(', ', $names), LogService::LOG_ERROR, "GithubReleaseSource");
            // #1236: say what is wrong and what to do, not "Check logs".
            self::$lastError = (string)($agent['name'] ?? $agentId) . " $version has no download for this server ($resolvedPattern). "
                . 'Choose an older version in the version list, or try again later.';
            return false;
        }

        $dlDir = self::dlBase() . "/$agentId";
        if (!is_dir($dlDir)) @mkdir($dlDir, 0755, true);
        $dlPath = $dlDir . '/' . basename($asset['name']);

        if (is_callable($progress)) $progress("Downloading " . $asset['name'] . "…", 35);
        if (!$this->download($asset['browser_download_url'], $dlPath, (int)($asset['size'] ?? 0))) return false;

        // #996: the file must be the file the vendor published, before anything unpacks or runs it.
        if (is_callable($progress)) $progress("Checking the download…", 50);
        $bad = self::verifyAsset($agentId, $release, $asset, $dlPath, $src);
        if ($bad !== null) {
            self::$lastError = $bad;
            LogService::log("GithubReleaseSource: $agentId: $bad", LogService::LOG_ERROR, "GithubReleaseSource");
            @unlink($dlPath);
            return false;
        }

        if (is_callable($progress)) $progress("Extracting…", 55);
        $agentDir = AgentRegistry::agentInstallPath($agentId);
        $pkgDir = "$agentDir/pkg";
        @mkdir($pkgDir, 0755, true);
        if (!$this->extractArchive($dlPath, $pkgDir)) return false;
        @unlink($dlPath);

        @file_put_contents("$agentDir/VERSION", $version);
        return true;
    }

    public function stage(string $agentId, array $agent): string {
        $src = $agent['source'] ?? [];
        $inArchive = (string)($src['binary_in_archive'] ?? '');
        $executable = (string)($src['executable'] ?? basename($inArchive));
        if ($inArchive === '' || $executable === '') {
            LogService::log("GithubReleaseSource::stage: missing binary_in_archive/executable for $agentId", LogService::LOG_ERROR, "GithubReleaseSource");
            return '';
        }
        $agentDir = AgentRegistry::agentInstallPath($agentId);
        $pkgBin = "$agentDir/pkg/$inArchive";
        if (!file_exists($pkgBin)) {
            $glob = glob("$agentDir/pkg/*/$inArchive") ?: [];
            if (count($glob) > 0) $pkgBin = $glob[0];
        }
        if (!file_exists($pkgBin)) {
            LogService::log("GithubReleaseSource::stage: binary_in_archive '$inArchive' not found under $agentDir/pkg", LogService::LOG_ERROR, "GithubReleaseSource");
            return '';
        }

        @mkdir("$agentDir/bin", 0755, true);
        $binPath = "$agentDir/bin/$executable";
        if (!@copy($pkgBin, $binPath)) {
            LogService::log("GithubReleaseSource::stage: copy failed: $pkgBin -> $binPath", LogService::LOG_ERROR, "GithubReleaseSource");
            return '';
        }
        @chmod($binPath, 0755);
        return $binPath;
    }

    public function discoverVersion(string $agentId, array $agent): ?string {
        $agentDir = AgentRegistry::agentInstallPath($agentId);
        // The staged generation's binary, not the one in service (2026-09-24).
        $bin = AgentRegistry::installBinaryPath($agentId, (string)($agent['binary'] ?? ''));
        if ($bin !== '' && file_exists($bin)) {
            // #1084/#1085: the probe runs with the agent's default_envs.
            $cmd = AgentRegistry::versionProbeCommand($agent, $bin);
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
        $repo = (string)($agent['source']['repo'] ?? '');
        if ($repo === '') return null;

        if ($channel === 'beta') {
            $pre = $this->resolvePrerelease($repo);
            $release = $pre ?: $this->resolveLatestStable($repo);
            if ($pre === null) LogService::log("GithubReleaseSource: no prerelease in $repo; falling back to latest stable.", LogService::LOG_INFO, "GithubReleaseSource");
        } else {
            $release = $this->resolveLatestStable($repo, (string)($agent['source']['asset_pattern'] ?? ''));
        }
        if (!$release) return null;

        $latest = ltrim((string)($release['tag_name'] ?? ''), 'v');
        $installed = AgentRegistry::getInstalledVersion($agentId);
        $cmp = version_compare($latest, $installed);
        return [
            'installed_version' => $installed,
            'latest_version'    => $latest,
            'channel'           => $channel,
            'has_update'        => ($cmp > 0),
            'has_downgrade'     => ($cmp < 0),
            'version_mismatch'  => ($cmp !== 0),
        ];
    }

    /**
     * Build a version-cache entry compatible with the npm-shaped cache.
     *
     * Returns ['dist_tags' => ['latest' => v, 'prerelease' => v?], 'versions' => [...]].
     * Each version entry has shape {version, timestamp, tags, date}. Versions are
     * sorted ASCENDING by timestamp to match NpmSource's convention (the dropdown
     * filter calls array_reverse to walk newest-first).
     */
    public function populateCache(string $agentId, array $agent): array
    {
        $repo = (string)($agent['source']['repo'] ?? '');
        if ($repo === '') return ['dist_tags' => [], 'versions' => []];

        $releases = $this->apiGet("/repos/$repo/releases?per_page=30");
        if (!is_array($releases)) return ['dist_tags' => [], 'versions' => []];
        $pattern = (string)($agent['source']['asset_pattern'] ?? '');

        // Walk releases in API order (newest-first per GitHub default) so we can
        // pick up the freshest stable + prerelease in one pass.
        $latestStable = null;
        $latestPre    = null;
        $entries      = [];

        foreach ($releases as $r) {
            if (!empty($r['draft'])) continue;
            $tag = ltrim((string)($r['tag_name'] ?? ''), 'v');
            if ($tag === '') continue;

            $ts = isset($r['published_at']) ? strtotime((string)$r['published_at']) : 0;
            $isPre = !empty($r['prerelease']);
            $tags  = [];

            if ($isPre && $latestPre === null) {
                $latestPre = $tag;
                $tags[]    = 'prerelease';
            }
            // #1236: a release without this server's download is listed, but is never "latest".
            if (!$isPre && $latestStable === null && ($pattern === '' || $this->releaseHasAsset($r, $pattern))) {
                $latestStable = $tag;
                $tags[]       = 'latest';
            }

            $entries[] = [
                'version'   => $tag,
                'timestamp' => $ts ?: 0,
                'date'      => isset($r['published_at']) ? substr((string)$r['published_at'], 0, 10) : null,
                'tags'      => $tags,
            ];
        }

        // npm cache stores ascending; mirror that for consistency.
        usort($entries, fn($a, $b) => $a['timestamp'] - $b['timestamp']);

        $distTags = [];
        if ($latestStable !== null) $distTags['latest']     = $latestStable;
        if ($latestPre    !== null) $distTags['prerelease'] = $latestPre;

        return [
            'dist_tags' => $distTags,
            'versions'  => $entries,
        ];
    }

    private function resolveRelease(string $repo, ?string $targetVersion, string $pattern = ''): ?array {
        if (!$targetVersion || $targetVersion === 'latest') return $this->resolveLatestStable($repo, $pattern);
        if ($targetVersion === 'beta') return $this->resolvePrerelease($repo) ?: $this->resolveLatestStable($repo);
        foreach (["v$targetVersion", $targetVersion] as $tag) {
            $r = $this->apiGet("/repos/$repo/releases/tags/" . rawurlencode($tag));
            if ($r) return $r;
        }
        return null;
    }

    /**
     * #1236: the newest stable release that has this server's download. Goose 1.62.0 shipped no Linux CLI file,
     * so GitHub's own "latest" could not install. Without a pattern (or when no listed release has the file) it is
     * GitHub's "latest", as before.
     */
    private function resolveLatestStable(string $repo, string $pattern = ''): ?array {
        if ($pattern !== '') {
            $releases = $this->apiGet("/repos/$repo/releases?per_page=30");
            if (is_array($releases)) {
                foreach ($releases as $r) {
                    if (!is_array($r) || !empty($r['draft']) || !empty($r['prerelease'])) continue;
                    if ($this->releaseHasAsset($r, $pattern)) return $r;
                }
            }
        }
        return $this->apiGet("/repos/$repo/releases/latest");
    }

    /** @param array<string, mixed> $release */
    private function releaseHasAsset(array $release, string $pattern): bool {
        $version = ltrim((string)($release['tag_name'] ?? ''), 'v');
        $resolved = $this->interpolate($pattern, ['arch' => $this->arch(), 'version' => $version]);
        return $this->matchAsset(is_array($release['assets'] ?? null) ? $release['assets'] : [], $resolved) !== null;
    }

    private function resolvePrerelease(string $repo): ?array {
        $releases = $this->apiGet("/repos/$repo/releases?per_page=20");
        if (!is_array($releases)) return null;
        foreach ($releases as $r) {
            if (!empty($r['prerelease'])) return $r;
        }
        return null;
    }

    /** Test seam (#1236): a callable(string $path): mixed that stands in for the GitHub API. */
    public static $apiSeam = null;

    private function apiGet(string $path) {
        if (is_callable(self::$apiSeam)) return (self::$apiSeam)($path);
        $url = self::API_BASE . $path;
        // WP #1083: HTTPS-only validation. API_BASE is hardcoded https today,
        // but the check defends against future refactor regressions.
        if (!UrlValidator::requireHttps($url, 'GithubReleaseSource::apiGet')) {
            return null;
        }
        $cmd = 'curl -fsSL -m 15 -H "Accept: application/vnd.github+json" -H "User-Agent: unraid-aicliagents" '
             . escapeshellarg($url) . ' 2>/dev/null';
        $out = @shell_exec($cmd);
        if (empty($out)) return null;
        return json_decode($out, true);
    }

    private function matchAsset(array $assets, string $pattern): ?array {
        $re = '/^' . str_replace(['\\*', '\\?'], ['.*', '.'], preg_quote($pattern, '/')) . '$/i';
        foreach ($assets as $a) {
            $name = $a['name'] ?? '';
            if ($name !== '' && preg_match($re, $name)) return $a;
        }
        return null;
    }

    /** Test seam: a callable(string $cmd): ?string that stands in for shell_exec in download(). */
    public static $shellSeam = null;

    /**
     * R-120 (#662): a file cut short by the curl time limit is not accepted. curl must end
     * with exit code 0, and the size must match the size in the release data when it is known.
     * A partial file is deleted.
     */
    private function download(string $url, string $dest, int $expectedSize = 0): bool {
        // WP #1083: validate the asset URL — comes from GitHub API response,
        // which today returns https URLs, but a compromised release could
        // theoretically embed a non-HTTPS browser_download_url.
        if (!UrlValidator::requireHttps($url, 'GithubReleaseSource::download')) {
            return false;
        }
        $cmd = 'curl -fL -m 300 -o ' . escapeshellarg($dest) . ' ' . escapeshellarg($url) . ' 2>&1; echo __RC=$?';
        $out = (string)(self::$shellSeam !== null ? (self::$shellSeam)($cmd) : @shell_exec($cmd));
        $rcOk = preg_match('/__RC=(\d+)\s*$/', $out, $m) === 1 && (int)$m[1] === 0;
        $size = file_exists($dest) ? (int)filesize($dest) : 0;
        if (!$rcOk || $size === 0 || ($expectedSize > 0 && $size !== $expectedSize)) {
            LogService::log("GithubReleaseSource::download failed (size $size of $expectedSize): $out", LogService::LOG_ERROR, "GithubReleaseSource");
            @unlink($dest);
            return false;
        }
        return true;
    }

    private function extractArchive(string $archive, string $destDir): bool {
        $lower = strtolower($archive);
        $cmd = null;
        if (preg_match('/\.tar\.gz$|\.tgz$/', $lower))       $cmd = 'tar -xzf ' . escapeshellarg($archive) . ' -C ' . escapeshellarg($destDir);
        elseif (preg_match('/\.tar\.bz2$|\.tbz2$/', $lower)) $cmd = 'tar -xjf ' . escapeshellarg($archive) . ' -C ' . escapeshellarg($destDir);
        elseif (preg_match('/\.tar\.xz$|\.txz$/', $lower))   $cmd = 'tar -xJf ' . escapeshellarg($archive) . ' -C ' . escapeshellarg($destDir);
        elseif (preg_match('/\.zip$/', $lower))              $cmd = 'unzip -q ' . escapeshellarg($archive) . ' -d ' . escapeshellarg($destDir);

        if ($cmd === null) {
            // Raw binary — just copy it into the staging dir.
            return @copy($archive, $destDir . '/' . basename($archive));
        }

        // Run through shell_exec + exit-code sentinel — matches codebase idiom elsewhere.
        $out = @shell_exec($cmd . ' 2>&1; echo __RC=$?');
        if (!preg_match('/__RC=(\d+)/', (string)$out, $m) || (int)$m[1] !== 0) {
            LogService::log("GithubReleaseSource::extract failed: " . trim((string)$out), LogService::LOG_ERROR, "GithubReleaseSource");
            return false;
        }
        return true;
    }

    private function interpolate(string $tpl, array $vars): string {
        foreach ($vars as $k => $v) $tpl = str_replace('{' . $k . '}', (string)$v, $tpl);
        return $tpl;
    }

    private function arch(): string {
        $m = trim((string)@shell_exec('uname -m 2>/dev/null'));
        return $m ?: 'x86_64';
    }
}
