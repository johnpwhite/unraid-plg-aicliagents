<?php
/**
 * <module_context>
 *     <name>TimezoneService</name>
 *     <description>The time zone that every agent process gets as TZ (docs/specs/AGENT_TIMEZONE.md). The server setting agent_timezone is "unraid" (follow the Unraid zone in ident.cfg at each launch) or one IANA zone name. A TZ variable in the agent or workspace environment variables wins over the setting.</description>
 *     <dependencies>ConfigService, EnvService</dependencies>
 *     <constraints>Static methods only. Reads files; writes nothing. A value that is not in DateTimeZone::listIdentifiers() is never returned as a zone.</constraints>
 * </module_context>
 */

namespace AICliAgents\Services;

final class TimezoneService {

    /** The setting value that means "use the Unraid time zone". */
    public const FOLLOW_UNRAID = 'unraid';

    /** @var string|null Test seam: replaces /boot/config/ident.cfg. */
    public static ?string $identCfgForTests = null;
    /** @var string|null Test seam: replaces /var/local/emhttp/var.ini. */
    public static ?string $varIniForTests = null;

    /** @return list<string> every valid zone name */
    public static function zones(): array {
        return \DateTimeZone::listIdentifiers();
    }

    public static function isValid(string $zone): bool {
        return $zone !== '' && in_array($zone, self::zones(), true);
    }

    /** "unraid" or a valid zone; anything else becomes "unraid". */
    public static function normalise(string $value): string {
        return self::isValid($value) ? $value : self::FOLLOW_UNRAID;
    }

    private static function iniZone(string $file): string {
        if (!is_file($file)) return '';
        $ini = @parse_ini_file($file);
        $zone = is_array($ini) ? (string)($ini['timeZone'] ?? '') : '';
        return self::isValid($zone) ? $zone : '';
    }

    /** The zone of Unraid now: ident.cfg, then var.ini, then UTC. */
    public static function unraidZone(): string {
        $zone = self::iniZone(self::$identCfgForTests ?? '/boot/config/ident.cfg');
        if ($zone === '') $zone = self::iniZone(self::$varIniForTests ?? '/var/local/emhttp/var.ini');
        return $zone !== '' ? $zone : 'UTC';
    }

    /** The stored setting: "unraid" or a valid zone. */
    public static function configured(): string {
        return self::normalise((string)(ConfigService::getConfig()['agent_timezone'] ?? self::FOLLOW_UNRAID));
    }

    /**
     * #1260: a Unix time in words in the zone of the setting (or $zone), for example "Tue 9 Dec 08:53 AEDT". Tool replies give
     * this next to the raw seconds, so an agent never has to convert them (and never picks UTC). "" for 0 or less.
     */
    public static function localWords(int $at, ?string $zone = null): string {
        if ($at <= 0) return '';
        $zone = $zone ?? self::effective();
        try { $tz = new \DateTimeZone($zone !== '' ? $zone : 'UTC'); } catch (\Throwable $e) { $tz = new \DateTimeZone('UTC'); }
        return (new \DateTimeImmutable('@' . $at))->setTimezone($tz)->format('D j M H:i T');
    }

    /** The zone that the setting gives now. */
    public static function effective(): string {
        $c = self::configured();
        return $c === self::FOLLOW_UNRAID ? self::unraidZone() : $c;
    }

    /** The zone for one workspace: the workspace TZ variable, then the agent TZ variable, then the setting. */
    public static function effectiveFor(?string $path, string $agentId): string {
        $zone = self::effective();
        if ($agentId !== '') {
            $agentEnv = EnvService::getAgentEnvs($agentId);
            if (array_key_exists('TZ', $agentEnv)) $zone = (string)$agentEnv['TZ'];
            if ($path !== null && $path !== '') {
                $wsEnv = EnvService::getWorkspaceEnvs($path, $agentId);
                if (array_key_exists('TZ', $wsEnv)) $zone = (string)$wsEnv['TZ'];
            }
        }
        return $zone;
    }

    /** @return array{TZ:string} */
    public static function launchEnv(): array {
        return ['TZ' => self::effective()];
    }
}
