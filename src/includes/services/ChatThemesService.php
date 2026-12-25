<?php
/**
 * <module_context>
 * <name>ChatThemesService</name>
 * <description>Resolves ready and own chat themes and validates profile changes.</description>
 * <dependencies>ChatThemePalette, ChatThemeProfileStore, ConfigService, SecretPaths.</dependencies>
 * <constraints>Only checked own profiles can be selected; ready profiles cannot be changed.</constraints>
 * </module_context>
 */

namespace AICliAgents\Services;

require_once __DIR__ . '/ChatThemePalette.php';
require_once __DIR__ . '/ChatThemeProfileStore.php';

/** @phpstan-import-type ChatThemeProfile from ChatThemePalette */
final class ChatThemesService
{
    public const SCHEMA_VERSION = ChatThemeProfileStore::VERSION;
    public const MAX_PROFILES = ChatThemeProfileStore::MAX_PROFILES;
    /** @var list<string> */
    public const COLOUR_KEYS = ChatThemePalette::COLOUR_KEYS;
    public static ?string $path = null;
    public static ?string $lockPath = null;

    public static function path(): string { return self::$path ?? SecretPaths::flashData('chat-themes.json'); }
    public static function lockPath(): string { return self::$lockPath ?? SecretPaths::stateRoot() . '/chat-themes.lock'; }
    /** @return list<ChatThemeProfile> */
    public static function readyProfiles(): array { return ChatThemePalette::ready(); }
    /** @return list<ChatThemeProfile> */
    public static function listProfiles(): array { return ChatThemeProfileStore::load(self::path())['profiles']; }
    /** @return list<ChatThemeProfile> */
    public static function allProfiles(): array { return array_merge(self::readyProfiles(), self::listProfiles()); }

    /** Resolve a ready id or own:<id>. */
    public static function getProfile(string $choice): ?array
    {
        $own = strncmp($choice, 'own:', 4) === 0;
        $id = $own ? substr($choice, 4) : $choice;
        foreach ($own ? self::listProfiles() : self::readyProfiles() as $profile) if ($profile['id'] === $id) return $profile;
        return null;
    }

    /** Accept Follow Unraid, a ready id, or an existing own profile. @param mixed $value */
    public static function normaliseChoice($value): string
    {
        if (!is_string($value)) return 'unraid';
        $value = trim($value);
        if ($value === 'unraid' || self::getProfile($value) !== null) return $value;
        return 'unraid';
    }

    /** @param array<string,mixed> $colours @return array{profile:ChatThemeProfile}|array{error:string} */
    public static function saveProfile(string $id, string $name, array $colours): array
    {
        $name = trim($name);
        if (preg_match('/^.{1,40}$/usD', $name) !== 1 || preg_match('/[\x00-\x1F\x7F]/', $name) === 1) return ['error'=>'Enter a profile name from 1 to 40 characters.'];
        if ($id !== '' && preg_match('/^t[a-z0-9]{6}$/D', $id) !== 1) return ['error'=>'Ready profiles cannot be changed. Save a copy with a new name.'];
        /** @var ChatThemeProfile $profile */
        $profile = ['id'=>$id,'name'=>$name,'bg'=>'','text'=>'','mine'=>'','accent'=>'','panel'=>'','border'=>'','error'=>''];
        foreach (self::COLOUR_KEYS as $key) {
            $value = $colours[$key] ?? null;
            if (!is_string($value) || preg_match('/^#[0-9a-fA-F]{6}$/D', $value) !== 1) return ['error'=>'Each colour must use the form #rrggbb.'];
            $profile[$key] = strtolower($value);
        }
        return ChatThemeProfileStore::withLock(self::lockPath(), static function () use ($id, $profile): array {
            $profiles = self::listProfiles();
            $index = null;
            foreach ($profiles as $i => $item) if ($item['id'] === $id && $id !== '') { $index = $i; break; }
            if ($id !== '' && $index === null) return ['error'=>'The profile was not found. Refresh the page and try again.'];
            if ($index === null) {
                if (count($profiles) >= self::MAX_PROFILES) return ['error'=>'You already have 30 profiles. Remove one before you add another.'];
                $profile['id'] = ChatThemeProfileStore::mintId($profiles);
                $profiles[] = $profile;
            } else $profiles[$index] = $profile;
            if (!ChatThemeProfileStore::save(self::path(), $profiles)) return ['error'=>'The profile could not be saved. Check the boot drive and try again.'];
            return ['profile'=>$profile];
        });
    }

    public static function removeProfile(string $id): bool
    {
        if (preg_match('/^t[a-z0-9]{6}$/D', $id) !== 1) return false;
        return ChatThemeProfileStore::withLock(self::lockPath(), static function () use ($id): bool {
            $profiles = self::listProfiles();
            $next = array_values(array_filter($profiles, static fn(array $profile): bool => $profile['id'] !== $id));
            return count($next) !== count($profiles) && ChatThemeProfileStore::save(self::path(), $next);
        }, false) === true;
    }

    /** Places that use one profile. @return list<string> */
    public static function uses(string $id): array
    {
        $choice = 'own:' . $id; $places = [];
        if ((string)(ConfigService::getConfig()['chat_theme'] ?? 'unraid') === $choice) $places[] = 'All workspaces';
        foreach (ConfigService::getWorkspaces()['sessions'] ?? [] as $workspace) {
            if (!is_array($workspace)) continue;
            $overrides = is_array($workspace['overrides'] ?? null) ? $workspace['overrides'] : [];
            if (($overrides['chatTheme'] ?? '') === $choice) $places[] = (string)($workspace['name'] ?? $workspace['id'] ?? 'A workspace');
        }
        return $places;
    }

    /** @param array<string,mixed> $profile @return list<string> */
    public static function contrastWarnings(array $profile): array { return ChatThemePalette::contrastWarnings($profile); }
}
