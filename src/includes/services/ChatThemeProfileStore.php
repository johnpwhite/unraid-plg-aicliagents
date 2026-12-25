<?php
/**
 * <module_context>
 * <name>ChatThemeProfileStore</name>
 * <description>Checked, atomic Flash storage for the person's chat profiles.</description>
 * <dependencies>AtomicWriteService, ConfigService, SecretPaths, LogService.</dependencies>
 * <constraints>Only own ids and seven six-digit hex colours load. Locks use TMPFS and never block.</constraints>
 * </module_context>
 */

namespace AICliAgents\Services;

require_once __DIR__ . '/AtomicWriteService.php';

/** @phpstan-import-type ChatThemeProfile from ChatThemePalette */
final class ChatThemeProfileStore
{
    public const VERSION = 1;
    public const MAX_PROFILES = 30;

    /** @return array{version:int,profiles:list<array{id:string,name:string,bg:string,text:string,mine:string,accent:string,panel:string,border:string,error:string}>} */
    public static function load(string $file): array
    {
        if (is_link($file) || SecretPaths::linkInFlashDataPath($file) || !is_file($file)) return ['version'=>self::VERSION,'profiles'=>[]];
        $raw = @file_get_contents($file);
        $data = $raw !== false ? json_decode($raw, true) : null;
        if (!is_array($data) || !is_array($data['profiles'] ?? null)) {
            $aside = $file . '.corrupt-' . time();
            if (@rename($file, $aside)) LogService::log('chat-themes.json was not valid JSON — set aside as ' . basename($aside), LogService::LOG_WARN, 'ChatThemesService');
            return ['version'=>self::VERSION,'profiles'=>[]];
        }
        $profiles = [];
        foreach ($data['profiles'] as $profile) {
            if (!is_array($profile) || preg_match('/^t[a-z0-9]{6}$/D', (string)($profile['id'] ?? '')) !== 1) continue;
            $name = trim((string)($profile['name'] ?? ''));
            if (preg_match('/^.{1,40}$/usD', $name) !== 1 || preg_match('/[\x00-\x1F\x7F]/', $name) === 1) continue;
            /** @var ChatThemeProfile $clean */
            $clean = ['id'=>(string)$profile['id'],'name'=>$name,'bg'=>'','text'=>'','mine'=>'','accent'=>'','panel'=>'','border'=>'','error'=>''];
            foreach (ChatThemePalette::COLOUR_KEYS as $key) {
                if (!is_string($profile[$key] ?? null) || preg_match('/^#[0-9a-fA-F]{6}$/D', $profile[$key]) !== 1) continue 2;
                $clean[$key] = strtolower($profile[$key]);
            }
            $profiles[] = $clean;
            if (count($profiles) >= self::MAX_PROFILES) break;
        }
        return ['version'=>self::VERSION,'profiles'=>$profiles];
    }

    /** @param list<array<string,mixed>> $profiles */
    public static function save(string $file, array $profiles): bool
    {
        ConfigService::makeStateDir(dirname($file));
        return AtomicWriteService::writeJson($file, ['version'=>self::VERSION,'profiles'=>array_values($profiles)]);
    }

    /**
     * @template T
     * @param callable():T $run
     * @param T|null $busy the answer when another save holds the lock
     * @return T|array{error:string}
     */
    public static function withLock(string $path, callable $run, mixed $busy = null): mixed
    {
        ConfigService::makeStateDir(dirname($path));
        $handle = @fopen($path, 'c');
        if ($handle === false) return $busy ?? ['error'=>'Profiles are busy. Try again.'];
        for ($try = 0; $try < 10; $try++) {
            if (@flock($handle, LOCK_EX | LOCK_NB)) {
                try { return $run(); } finally { @flock($handle, LOCK_UN); fclose($handle); }
            }
            usleep(20000);
        }
        fclose($handle);
        return $busy ?? ['error'=>'Profiles are busy. Try again.'];
    }

    /** @param list<array<string,mixed>> $profiles */
    public static function mintId(array $profiles): string
    {
        $taken = array_fill_keys(array_column($profiles, 'id'), true);
        $alphabet = 'abcdefghijklmnopqrstuvwxyz0123456789';
        for ($try = 0; $try < 20; $try++) {
            $id = 't';
            for ($i = 0; $i < 6; $i++) $id .= $alphabet[random_int(0, strlen($alphabet) - 1)];
            if (!isset($taken[$id])) return $id;
        }
        return 't' . substr(bin2hex(random_bytes(4)), 0, 6);
    }
}
