<?php
/**
 * <module_context>
 *     <name>RelayNameSanitizer</name>
 *     <description>Makes a workspace name safe to type into another workspace's terminal.
 *     An agent can choose its own workspace name, so the name is untrusted text. Spec:
 *     docs/specs/AGENT_RELAY_POC.md (R6, issue #1001).</description>
 *     <dependencies>None. Pure.</dependencies>
 *     <constraints>Keeps only ASCII letters, digits, space and . - _ @ ( ). Removes escape
 *     sequences, control characters, newlines, backticks and all other symbols. Collapses
 *     runs. Caps the length.</constraints>
 * </module_context>
 */

namespace AICliAgents\Services;

final class RelayNameSanitizer
{
    public const MAX_LENGTH = 64;

    public static function clean(string $name, int $max = self::MAX_LENGTH): string
    {
        // Remove whole terminal escape sequences first, so no "[2J" stays behind.
        $name = (string)preg_replace('/\x1b\][^\x07\x1b]*(?:\x07|\x1b\\\\)?/', '', $name);   // OSC
        $name = (string)preg_replace('/\x1b\[[0-?]*[ -\/]*[@-~]/', '', $name);               // CSI
        $name = (string)preg_replace('/\x1b./s', '', $name);                                 // other ESC pairs
        // Keep only the allowed characters. Newlines and tabs are removed, not turned into spaces.
        $name = (string)preg_replace('/[^A-Za-z0-9 .@()_-]/', '', $name);
        // Runs of three or more of one symbol (for example "-----" or "...") become one.
        $name = (string)preg_replace('/([.\-_@()])\1{2,}/', '$1', $name);
        $name = trim((string)preg_replace('/ {2,}/', ' ', $name));
        // The name aicli-plugin is the sender of the plugin's own notices (#1284): no workspace may show it.
        $name = (string)str_ireplace('aicli-plugin', 'aicli plugin', $name);
        if (strlen($name) > $max) {
            $name = rtrim(substr($name, 0, max(1, $max - 3))) . '...';
        }
        return $name;
    }
}
