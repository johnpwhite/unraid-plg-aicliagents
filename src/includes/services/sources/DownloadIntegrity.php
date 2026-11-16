<?php
/**
 * <module_context>
 *     <name>DownloadIntegrity</name>
 *     <description>Checks that a downloaded agent file is the file its vendor published (#996). Compares a SHA-256 or SHA-512 value that the vendor publishes (a GitHub release asset digest, a SHA256SUMS or checksums.txt file, a .sha256 file, the npm registry dist.integrity) with the bytes on disk. Pure helpers plus one small HTTPS text fetch with a test seam.</description>
 *     <dependencies>UrlValidator</dependencies>
 *     <constraints>Verification is always on. There is no setting that turns it off: an agent may only make a protection stricter, and a person has no reason to install an unchecked file. An agent whose vendor publishes no checksum is named in the source's NO_CHECKSUM list with the reason.</constraints>
 * </module_context>
 */

namespace AICliAgents\Services\Sources;

class DownloadIntegrity {
    /** Test seam: fn(string $url): ?string that stands in for the HTTPS text fetch. Null in production. */
    public static $fetchSeam = null;

    /** The largest checksum or metadata file that fetchText() accepts (bytes). */
    const MAX_TEXT_BYTES = 4194304;

    /** Lower-case hex SHA-256 of a file, or null when the file cannot be read. */
    public static function sha256File(string $path): ?string {
        if (!is_file($path)) return null;
        $h = @hash_file('sha256', $path);
        return is_string($h) ? strtolower($h) : null;
    }

    /** True when $value is a 64-character hex SHA-256. */
    public static function isSha256Hex(string $value): bool {
        return preg_match('/^[0-9a-f]{64}$/Di', $value) === 1;
    }

    /**
     * The hex value of a GitHub release asset digest ("sha256:<hex>"), or null when the
     * asset has no usable digest (GitHub fills it only for assets uploaded since mid-2025).
     */
    public static function githubDigest(array $asset): ?string {
        $d = $asset['digest'] ?? null;
        if (!is_string($d) || stripos($d, 'sha256:') !== 0) return null;
        $hex = strtolower(substr($d, 7));
        return self::isSha256Hex($hex) ? $hex : null;
    }

    /**
     * Find the SHA-256 of $fileName in the text of a checksum file. Accepts the
     * `sha256sum` forms "<hex>  name", "<hex> *name", "<hex>  ./dir/name", the BSD form
     * "SHA256 (name) = <hex>", and a file that holds only one hex value (a "<asset>.sha256"
     * file). Returns null when the file names no hash for $fileName.
     */
    public static function sha256FromChecksumText(string $text, string $fileName): ?string {
        $lines = preg_split('/\r?\n/', trim($text)) ?: [];
        foreach ($lines as $line) {
            $line = trim($line);
            if ($line === '' || $line[0] === '#') continue;
            if (preg_match('/^([0-9a-fA-F]{64})\s+\*?(.+)$/', $line, $m)) {
                if (basename(trim($m[2])) === $fileName) return strtolower($m[1]);
                continue;
            }
            if (preg_match('/^SHA256\s*\((.+)\)\s*=\s*([0-9a-fA-F]{64})$/', $line, $m)) {
                if (basename(trim($m[1])) === $fileName) return strtolower($m[2]);
            }
        }
        // A one-value file (<asset>.sha256): the whole content is the hash.
        if (count($lines) === 1 && preg_match('/^([0-9a-fA-F]{64})\s*$/', trim($lines[0]), $m)) {
            return strtolower($m[1]);
        }
        return null;
    }

    /**
     * True when the file matches a Subresource-Integrity value ("sha512-<base64>" or
     * "sha256-<base64>"), the form the npm registry publishes as dist.integrity. A value
     * with several hashes passes when one hash of the strongest algorithm matches.
     */
    public static function sriMatches(string $path, string $sri): bool {
        if (!is_file($path)) return false;
        $best = [];
        foreach (preg_split('/\s+/', trim($sri)) ?: [] as $part) {
            if (!preg_match('/^(sha512|sha384|sha256)-([A-Za-z0-9+\/=]+)$/D', $part, $m)) continue;
            $best[$m[1]][] = $m[2];
        }
        foreach (['sha512', 'sha384', 'sha256'] as $alg) {
            if (empty($best[$alg])) continue;
            $raw = @hash_file($alg, $path, true);
            if (!is_string($raw)) return false;
            $actual = base64_encode($raw);
            foreach ($best[$alg] as $expected) {
                if (hash_equals($expected, $actual)) return true;
            }
            return false;   // the strongest algorithm decides
        }
        return false;
    }

    /**
     * The npm registry address of one version of a package
     * (https://registry.npmjs.org/<name>/<version>; a scoped name keeps its "@" and its "/"
     * is encoded as the registry expects).
     */
    public static function npmVersionUrl(string $package, string $version, string $registry = 'https://registry.npmjs.org'): string {
        $name = strpos($package, '@') === 0 ? '@' . rawurlencode(substr($package, 1)) : rawurlencode($package);
        $name = str_replace('%2F', '%2f', $name);
        return rtrim($registry, '/') . '/' . $name . '/' . rawurlencode($version);
    }

    /**
     * The npm package name and version that a registry tarball address names, for example
     * https://registry.npmjs.org/@scope/name/-/name-1.2.3.tgz → ['@scope/name', '1.2.3'].
     * Null when the address is not an npm registry tarball.
     *
     * @return array{0:string,1:string}|null
     */
    public static function npmTarballCoordinates(string $url): ?array {
        $host = strtolower((string)parse_url($url, PHP_URL_HOST));
        if ($host !== 'registry.npmjs.org') return null;
        $path = rawurldecode((string)parse_url($url, PHP_URL_PATH));
        if (!preg_match('#^/((?:@[^/]+/)?[^/@]+)/-/([^/]+)\.tgz$#D', $path, $m)) return null;
        $pkg = $m[1];
        $base = basename($pkg);
        if (strpos($m[2], $base . '-') !== 0) return null;
        $version = substr($m[2], strlen($base) + 1);
        return $version !== '' ? [$pkg, $version] : null;
    }

    /** Fetch a small HTTPS text file (a checksum file, registry metadata). Null on any failure. */
    public static function fetchText(string $url): ?string {
        if (!UrlValidator::requireHttps($url, 'DownloadIntegrity::fetchText')) return null;
        if (self::$fetchSeam !== null) {
            $out = (self::$fetchSeam)($url);
            return is_string($out) ? $out : null;
        }
        $out = @shell_exec('curl -fsSL --compressed -m 30 --max-filesize ' . self::MAX_TEXT_BYTES
            . ' -H "User-Agent: unraid-aicliagents" ' . escapeshellarg($url) . ' 2>/dev/null');
        return (is_string($out) && $out !== '') ? $out : null;
    }
}
