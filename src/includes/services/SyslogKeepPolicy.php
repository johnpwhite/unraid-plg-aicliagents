<?php
namespace AICliAgents\Services;

/**
 * <module_context>
 * Description: Decides where the plugin keeps its copy of the system log (docs/specs/SYSLOG_COPY_SETTINGS.md,
 *   GitHub #37). The shell side (src/scripts/supervisor/syslog-keep.sh) makes the same decision when it
 *   copies. This class gives the Settings page one plain sentence that says what "Automatic" means now.
 * Dependencies: none. Reads /boot/config/rsyslog.cfg (the Unraid syslog settings) and never writes.
 * Constraints: Pure functions take the config and the Unraid file text as arguments, so tests need no host.
 *   The three keys that mean "Unraid already keeps the syslog" are local_server (its syslog server),
 *   remote_server (it sends the log to another server) and syslog_flash (it mirrors the log to the boot disk).
 *   The same list is in syslog-keep.sh (_syslog_keep_unraid_keeps). SyslogCopySettingsTest keeps the two equal.
 * </module_context>
 */
final class SyslogKeepPolicy
{
    /** The keys of /boot/config/rsyslog.cfg that mean that Unraid already keeps the system log. */
    public const UNRAID_KEYS = ['local_server', 'remote_server', 'syslog_flash'];

    public const LOCATIONS = ['auto', 'flash', 'pool', 'off'];

    /** The Unraid syslog settings file. A test sets AICLI_RSYSLOG_CFG. */
    public static function unraidCfgPath(): string
    {
        $e = getenv('AICLI_RSYSLOG_CFG');
        return ($e !== false && $e !== '') ? $e : '/boot/config/rsyslog.cfg';
    }

    /**
     * Does the text of rsyslog.cfg say that Unraid keeps the syslog? A key counts when its value is not empty.
     * The file is a shell file of key="value" lines. A line that is a comment or has another shape counts for nothing.
     */
    public static function unraidKeeps(string $cfgText): bool
    {
        foreach (preg_split('/\R/', $cfgText) ?: [] as $line) {
            if (preg_match('/^\s*([a-z_]+)=(?:"([^"]*)"|\'([^\']*)\'|(\S*))\s*$/D', $line, $m) !== 1) continue;
            if (!in_array($m[1], self::UNRAID_KEYS, true)) continue;
            $v = trim((string)($m[2] ?? '') . (string)($m[3] ?? '') . (string)($m[4] ?? ''));
            if ($v !== '') return true;
        }
        return false;
    }

    /** Reads the Unraid file. A missing or unreadable file means that Unraid keeps nothing. */
    public static function unraidKeepsFromDisk(): bool
    {
        $p = self::unraidCfgPath();
        $t = is_readable($p) ? @file_get_contents($p) : false;
        return is_string($t) && self::unraidKeeps($t);
    }

    /**
     * The place that the copy goes to now: 'off', 'flash' or 'pool'.
     * @param array<string,mixed> $config
     */
    public static function effectiveLocation(array $config, bool $unraidKeeps): string
    {
        $loc = (string)($config['syslog_keep_location'] ?? 'auto');
        if (!in_array($loc, self::LOCATIONS, true)) $loc = 'auto';
        if ($loc === 'auto') return $unraidKeeps ? 'off' : 'flash';
        return $loc;
    }

    /** One plain sentence for the Settings page. @param array<string,mixed> $config */
    public static function effectiveSentence(array $config, ?bool $unraidKeeps = null): string
    {
        $unraidKeeps = $unraidKeeps ?? self::unraidKeepsFromDisk();
        $loc = (string)($config['syslog_keep_location'] ?? 'auto');
        $eff = self::effectiveLocation($config, $unraidKeeps);
        if ($loc === 'auto') {
            return $eff === 'off'
                ? 'Now: no copy, because Unraid already keeps the system log (its syslog server or its copy to the boot disk).'
                : 'Now: a copy on the boot disk, because Unraid does not keep the system log.';
        }
        if ($eff === 'pool' && trim((string)($config['syslog_keep_path'] ?? '')) === '') {
            return 'Now: no copy yet. Enter a folder on a pool below.';
        }
        return $eff === 'off' ? 'Now: no copy.' : ($eff === 'flash' ? 'Now: a copy on the boot disk.' : 'Now: a copy in the folder on the pool.');
    }
}
