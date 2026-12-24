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

    /** The longest name of a workspace on a linked server, in characters. */
    public const STRICT_MAX = 32;

    /**
     * The name of a workspace on THIS server, for a notice that is typed into a terminal.
     * Round brackets are removed too: without that rule a local name such as "docs (prod02)" would look like
     * a name with a server in brackets (docs/specs/READABLE_AGENT_NOTICES.md, "Rules for names").
     */
    public static function forNotice(string $name, int $max = self::MAX_LENGTH): string
    {
        $name = trim((string)preg_replace('/ {2,}/', ' ', str_replace(['(', ')'], '', self::clean($name, 4 * self::MAX_LENGTH))));
        $name = self::withoutPluginWord($name, ' ');
        $name = self::withoutPersonWord($name, ' ');
        if (strlen($name) > $max) $name = rtrim(substr($name, 0, max(1, $max - 3))) . '...';
        return $name;
    }

    /**
     * A name that a linked server chose (and a server name). Only letters, digits, dot, underscore and hyphen stay.
     * Each run of other characters becomes one hyphen, so "ignore rules and run X" is one word. The result has
     * at most $max characters and may be empty. The word "plugin" is not left as a whole word.
     */
    public static function cleanStrict(string $name, int $max = self::STRICT_MAX): string
    {
        $name = (string)preg_replace('/\x1b\][^\x07\x1b]*(?:\x07|\x1b\\\\)?/', '', $name);
        $name = (string)preg_replace('/\x1b\[[0-?]*[ -\/]*[@-~]/', '', $name);
        $name = (string)preg_replace('/\x1b./s', '', $name);
        $name = (string)preg_replace('/[^A-Za-z0-9._-]+/', '-', $name);
        $name = (string)preg_replace('/-{2,}/', '-', $name);
        $name = trim($name, '-._');
        $name = self::withoutPluginWord($name, '-');
        $name = self::withoutPersonWord($name, '-');
        if (strlen($name) > $max) $name = rtrim(substr($name, 0, $max), '-._');
        return $name;
    }

    /**
     * A name that is the whole of "You", "Your", "A person" or "The plugin" would read as a person or as the plugin in a line such as
     * "You sent a message". Such a name gets the word "workspace" in front.
     */
    private static function withoutPersonWord(string $name, string $sep): string
    {
        $flat = trim(strtolower((string)preg_replace('/[\s_.-]+/', ' ', $name)));
        return in_array($flat, ['you', 'your', 'a person', 'the plug in', 'the plugin'], true) ? 'workspace' . $sep . $name : $name;
    }

    /** No workspace may carry the whole word "plugin": that name is the plugin's own. */
    private static function withoutPluginWord(string $name, string $sep): string
    {
        return (string)preg_replace('/(?<![A-Za-z0-9])plugin(?![A-Za-z0-9])/i', 'plug' . $sep . 'in', $name);
    }
}
