<?php
declare(strict_types=1);

namespace AICliAgents\Services;
/** <module_context>
 * <name>Opencode2ModelCatalogReader</name>
 * <description>Reads OpenCode 2 models from its read-only catalog, then the old models.json file. Keeps a digest-named copy in plugin RAM state.</description>
 * <dependencies>SecretPaths, SQLite3</dependencies>
 * <constraints>Read-only SQLite, 500 ms busy timeout, 8 MB base64 and 64 MB unpacked limits. Bad data falls back to the old file.</constraints>
 * </module_context> */
final class Opencode2ModelCatalogReader
{
    private const MAX_BASE64_BYTES = 8388608; private const MAX_ROW_BYTES = 16777216; private const MAX_JSON_BYTES = 67108864;
    /** @var ?string Test-only cache directory. */ public static ?string $stateDirectoryForTests = null;

    /** @return array<string,array{id:string,name:string,providerName:string,efforts:list<string>,contextSize:?int}> */
    public static function read(?string $databasePath, string $legacyPath): array { return self::database($databasePath) ?? self::legacy($legacyPath); }
    /** Find the per-home OpenCode 2 database without following links. */
    public static function databasePathForHome(string $home): ?string {
        if ($home === '' || is_link($home) || ($root = realpath($home)) === false) return null;
        $path = rtrim($root, '/');
        foreach (['.local', 'share', 'opencode2-xdg', 'data', 'opencode', 'opencode.db'] as $part) { $path .= '/' . $part; if (is_link($path)) return null; }
        $real = realpath($path);
        return is_file($path) && $real !== false && self::within($real, $root) ? $real : null;
    }
    /** @param array<string,array{id:string,name:string,providerName:string,efforts:list<string>,contextSize:?int}> $catalog */
    public static function contextSize(array $catalog, string $modelId): ?int { $size = $catalog[$modelId]['contextSize'] ?? null; return is_int($size) && $size > 0 ? $size : null; }
    /** @return ?array<string,array{id:string,name:string,providerName:string,efforts:list<string>,contextSize:?int}> */
    private static function database(?string $path): ?array {
        if ($path === null || $path === '' || !is_file($path) || is_link($path) || !class_exists(\SQLite3::class)) return null;
        try {
            $db = new \SQLite3($path, SQLITE3_OPEN_READONLY);
            $db->busyTimeout(500);
            $rows = @$db->query("SELECT key FROM kv WHERE key LIKE 'models-dev:v%:catalog'");
            if ($rows === false) return null;
            $versions = [];
            while (($row = $rows->fetchArray(SQLITE3_ASSOC)) !== false) if (preg_match('/^models-dev:v([0-9]+):catalog$/D', (string)($row['key'] ?? ''), $m) === 1) $versions[] = (int)$m[1];
            $rows->finalize();
            if ($versions === []) return null;
            $key = 'models-dev:v' . max($versions) . ':catalog';
            $meta = @$db->querySingle("SELECT value FROM kv WHERE key = '" . $db->escapeString($key . ':meta') . "'", true);
            $metaRow = is_array($meta) && is_string($meta['value'] ?? null) ? json_decode($meta['value'], true) : null;
            $metaDigest = is_array($metaRow) ? self::digest($metaRow['digest'] ?? null) : '';
            if ($metaDigest !== '' && ($cached = self::readCache($metaDigest)) !== null) return $cached;
            $row = @$db->querySingle("SELECT value FROM kv WHERE key = '" . $db->escapeString($key) . "'", true);
            $raw = is_array($row) && is_string($row['value'] ?? null) ? $row['value'] : null;
        } catch (\Throwable) {
            return null;
        } finally {
            if (isset($db)) $db->close();
        }
        if (!is_string($raw) || strlen($raw) > self::MAX_ROW_BYTES) return null;
        $record = json_decode($raw, true);
        if (!is_array($record) || !is_string($record['base'] ?? null) || strlen($record['base']) > self::MAX_BASE64_BYTES) return null;
        $storedDigest = self::digest($record['digest'] ?? null);
        if ($metaDigest !== '' && $storedDigest !== '' && !hash_equals($metaDigest, $storedDigest)) return null;
        $decoded = self::unpack($record['base']);
        $list = is_string($decoded) ? json_decode($decoded, true) : null;
        if (!is_array($list) || !array_is_list($list)) return null;
        $digest = $metaDigest !== '' ? $metaDigest : ($storedDigest !== '' ? $storedDigest : hash('sha256', $record['base']));
        $models = self::fromDatabaseList($list);
        self::writeCache($digest, $models);
        return $models;
    }
    private static function unpack(string $base): ?string {
        if ($base === '' || strlen($base) > self::MAX_BASE64_BYTES) return null;
        $compressed = base64_decode($base, true);
        $inflate = is_string($compressed) && $compressed !== '' ? @inflate_init(ZLIB_ENCODING_GZIP) : false;
        if (!is_string($compressed) || $inflate === false) return null;
        $out = '';
        $length = strlen($compressed);
        for ($offset = 0; $offset < $length; $offset += 256) {
            $chunk = substr($compressed, $offset, 256); $mode = $offset + strlen($chunk) >= $length ? ZLIB_FINISH : ZLIB_SYNC_FLUSH; $part = @inflate_add($inflate, $chunk, $mode);
            if (!is_string($part) || strlen($part) + strlen($out) > self::MAX_JSON_BYTES) return null;
            $out .= $part;
        }
        return inflate_get_status($inflate) === ZLIB_STREAM_END ? $out : null;
    }
    /** @param list<mixed> $providers @return array<string,array{id:string,name:string,providerName:string,efforts:list<string>,contextSize:?int}> */
    private static function fromDatabaseList(array $providers): array {
        $out = [];
        foreach ($providers as $provider) {
            if (!is_array($provider) || !is_array($provider['models'] ?? null)) continue;
            $info = is_array($provider['info'] ?? null) ? $provider['info'] : [];
            $providerName = trim((string)($info['name'] ?? ''));
            foreach ($provider['models'] as $model) {
                if (!is_array($model) || ($model['enabled'] ?? true) === false || strtolower((string)($model['status'] ?? '')) === 'deprecated') continue;
                if (isset($model['type']) && $model['type'] !== 'chat') continue;
                $id = trim((string)($model['providerID'] ?? $info['id'] ?? '')) . '/' . trim((string)($model['modelID'] ?? $model['id'] ?? '')); $name = trim((string)($model['name'] ?? ''));
                if ($name === '' || preg_match(Opencode2ModelState::MODEL_RE, $id) !== 1) continue;
                $efforts = [];
                foreach (is_array($model['variants'] ?? null) ? $model['variants'] : [] as $variant) { $effort = is_array($variant) ? trim((string)($variant['id'] ?? '')) : ''; if ($effort !== '' && preg_match('/^[A-Za-z0-9_-]{1,24}$/D', $effort) === 1 && !in_array($effort, $efforts, true)) $efforts[] = $effort; }
                $limit = is_array($model['limit'] ?? null) ? $model['limit'] : [];
                $context = filter_var($limit['context'] ?? null, FILTER_VALIDATE_INT);
                $out[$id] = ['id' => $id, 'name' => substr($name, 0, 100), 'providerName' => substr($providerName, 0, 80), 'efforts' => $efforts, 'contextSize' => is_int($context) && $context > 0 ? $context : null];
            }
        }
        return $out;
    }
    /** @return array<string,array{id:string,name:string,providerName:string,efforts:list<string>,contextSize:?int}> */
    private static function legacy(string $path): array {
        $raw = $path === '' ? false : @file_get_contents($path);
        $data = is_string($raw) && $raw !== '' ? json_decode($raw, true) : null;
        if (!is_array($data)) return [];
        $out = [];
        foreach ($data as $provider => $row) {
            if (!is_string($provider) || !is_array($row) || !is_array($row['models'] ?? null)) continue;
            foreach ($row['models'] as $modelId => $model) {
                if (!is_array($model) || ($model['enabled'] ?? true) === false || strtolower((string)($model['status'] ?? '')) === 'deprecated' || (isset($model['type']) && $model['type'] !== 'chat')) continue;
                $id = $provider . '/' . (string)$modelId; $name = trim((string)($model['name'] ?? ''));
                if ($name !== '' && preg_match(Opencode2ModelState::MODEL_RE, $id) === 1) $out[$id] = ['id' => $id, 'name' => substr($name, 0, 100), 'providerName' => substr(trim((string)($row['name'] ?? '')), 0, 80), 'efforts' => [], 'contextSize' => null];
            }
        }
        return $out;
    }
    /** @return ?array<string,array{id:string,name:string,providerName:string,efforts:list<string>,contextSize:?int}> */
    private static function readCache(string $digest): ?array {
        $path = self::cachePath($digest);
        if ($path === null || is_link($path) || !is_file($path) || (int)@filesize($path) > self::MAX_ROW_BYTES) return null;
        $data = json_decode((string)@file_get_contents($path), true);
        if (!is_array($data) || !is_string($data['digest'] ?? null) || !hash_equals($digest, $data['digest']) || !is_array($data['models'] ?? null)) return null;
        $models = [];
        foreach ($data['models'] as $id => $entry) {
            if (!is_string($id) || !is_array($entry) || ($entry['id'] ?? null) !== $id || !is_string($entry['name'] ?? null) || !is_string($entry['providerName'] ?? null) || !is_array($entry['efforts'] ?? null) || !(is_int($entry['contextSize'] ?? null) || ($entry['contextSize'] ?? null) === null)) return null;
            $efforts = []; foreach ($entry['efforts'] as $effort) { if (!is_string($effort)) return null; $efforts[] = $effort; }
            $models[$id] = ['id' => $id, 'name' => $entry['name'], 'providerName' => $entry['providerName'], 'efforts' => $efforts, 'contextSize' => $entry['contextSize']];
        }
        return $models;
    }
    /** @param array<string,array{id:string,name:string,providerName:string,efforts:list<string>,contextSize:?int}> $models */
    private static function writeCache(string $digest, array $models): void {
        $path = self::cachePath($digest, true);
        $json = $path === null ? false : json_encode(['digest' => $digest, 'models' => $models], JSON_UNESCAPED_SLASHES);
        if ($path === null || !is_string($json) || strlen($json) > self::MAX_ROW_BYTES) return;
        $tmp = $path . '.tmp-' . getmypid() . '-' . bin2hex(random_bytes(4));
        if (@file_put_contents($tmp, $json, LOCK_EX) === false) { @unlink($tmp); return; }
        @chmod($tmp, 0600);
        if (!@rename($tmp, $path)) { @unlink($tmp); return; }
        // One copy for each list that is in use: a copy that nobody wrote again for two days goes away. The folder is in RAM.
        foreach (glob(dirname($path) . '/*.json') ?: [] as $old) {
            if ($old !== $path && !is_link($old) && (int)@filemtime($old) < time() - 172800) @unlink($old);
        }
    }

    private static function cachePath(string $digest, bool $create = false): ?string {
        $safe = preg_match('/^[A-Za-z0-9_-]{1,128}$/D', $digest) === 1 ? $digest : hash('sha256', $digest);
        $dir = self::$stateDirectoryForTests !== null && defined('AICLI_TEST_TMP') ? self::$stateDirectoryForTests : rtrim(SecretPaths::stateRoot(), '/') . '/opencode-model-catalog';
        if ($create && !is_link($dir) && !is_dir($dir)) @mkdir($dir, 0700, true);
        clearstatcache(true, $dir);
        if (!self::plainFolder($dir)) return null;
        if ($create) @chmod($dir, 0700);
        return rtrim($dir, '/') . '/' . $safe . '.json';
    }
    /** @phpstan-impure */
    private static function plainFolder(string $dir): bool { return !is_link($dir) && is_dir($dir); }
    private static function digest($value): string { return is_string($value) && preg_match('/^[A-Za-z0-9_-]{1,128}$/D', $value) === 1 ? $value : ''; }
    private static function within(string $path, string $root): bool { $root = rtrim($root, '/'); return $path === $root || str_starts_with($path, $root . '/'); }
}
