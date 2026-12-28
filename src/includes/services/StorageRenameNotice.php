<?php
/**
 * <module_context>
 *     <name>StorageRenameNotice</name>
 *     <description>The words about plugin storage in /boot/config (docs/specs/STORAGE_OUTSIDE_BOOT_CONFIG.md R4 and R7, #1549): the plugin renames
 *     data in plain folders by itself at a server start, and this class says so, or says why it could not.</description>
 *     <dependencies>SecretPaths, StoragePathResolver. The installer writes the reason to <state>/storage-rename.txt.</dependencies>
 *     <constraints>Read only. No program is started.</constraints>
 * </module_context>
 */

namespace AICliAgents\Services;

final class StorageRenameNotice
{
    /**
     * @param array<string,mixed> $config
     * @return ?array{auto:bool,text:string} null when no storage is in /boot/config. auto = the next server start does it, so no button is needed.
     */
    public static function forConfig(array $config, ?string $answer = null, ?bool $plain = null): ?array
    {
        $home = StoragePathResolver::homePersistPathFromConfig($config);
        $agent = StoragePathResolver::agentPersistPathFromConfig($config);
        if (!SecretPaths::isUnderBootConfig($home) && !SecretPaths::isUnderBootConfig($agent)) return null;
        $path = SecretPaths::isUnderBootConfig($home) ? $home : $agent;
        $plain = $plain ?? is_dir(rtrim($path, '/') . '/passthrough');
        $new = SecretPaths::bootStorageRoot();
        $answer = $answer ?? (string)@file_get_contents(SecretPaths::stateRoot() . '/storage-rename.txt');
        $why = preg_match('/^kept [^:]+: (.{1,200})$/m', $answer, $m) === 1 ? trim($m[1]) : '';
        $start = 'Plugin storage is in ' . SecretPaths::bootConfigRoot() . '. ';
        if (!$plain) {
            return ['auto' => false, 'text' => $start . 'After a reboot the Unraid API can take very long to start, and the array waits for it. Move it to ' . $new . '.'];
        }
        $cost = 'Unraid checks every folder there every few seconds. That costs processor time all day, and a server start can take long. ';
        if ($why === '' || str_starts_with($why, 'it is in use')) {
            return ['auto' => true, 'text' => $start . $cost . 'The plugin renames the folder to ' . $new . ' by itself at the next update of the plugin or the next server start. Nothing is copied, and you do not have to do anything.'];
        }
        return ['auto' => false, 'text' => $start . $cost . 'The plugin could not rename the folder to ' . $new . ' by itself: ' . rtrim($why, '.') . '.'];
    }
}
