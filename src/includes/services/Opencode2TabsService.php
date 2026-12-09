<?php
/**
 * <module_context>
 *     <name>Opencode2TabsService</name>
 *     <description>#1228: writes the OpenCode 2 session tabs switch (tabs.mode in cli.json) at each start of an OpenCode 2 workspace.</description>
 *     <dependencies>WorkspaceOverrides, ConfigService, AtomicWriteService, LogService</dependencies>
 *     <constraints>Keeps every other key. Never overwrites a file that is not valid JSON. Never follows a link.</constraints>
 * </module_context>
 *
 * OpenCode 2 opens every new session in a tab and opens the saved tabs again at the next start. A helper that the plugin
 * starts, restarts or continues then shows the old conversation next to the new one (John, 5 and 8 Dec 2026). OpenCode 2
 * reads `tabs.mode` (auto, on, off) from <XDG_CONFIG_HOME>/opencode/cli.json. The server default is Off; a workspace can
 * override it. Spec: docs/specs/OPENCODE2_SESSION_TABS.md.
 */

namespace AICliAgents\Services;

final class Opencode2TabsService
{
    /** HOME-relative: the TUI config that OpenCode 2 reads (the XDG config folder of aicli-shell.sh, Opencode2Projector::CONFIG_DIR). */
    public const CLI_REL = '.local/share/opencode2-xdg/config/opencode/cli.json';

    /** 'on' or 'off' for one workspace: its override, else the server default (Off). @param array<string,mixed> $record */
    public static function mode(array $record, ?array $config = null): string
    {
        return WorkspaceOverrides::opencode2TabsMode($record, $config);
    }

    /**
     * Set tabs.mode in the cli.json under $home and keep every other key. Writes nothing when the value is already right.
     * False (and the file untouched) when the file is not valid JSON, the path holds a link, or the write fails.
     */
    public static function apply(string $home, string $mode): bool
    {
        $mode = $mode === 'on' ? 'on' : 'off';
        $home = rtrim($home, '/');
        if ($home === '' || !is_dir($home)) return false;
        $file = $home . '/' . self::CLI_REL;
        // Never write through a link: each folder from the home down to the file must be a real folder.
        $path = $home;
        foreach (explode('/', dirname(self::CLI_REL)) as $part) {
            $path .= '/' . $part;
            if (is_link($path)) return false;
            if (!is_dir($path) && !@mkdir($path, 0755)) return false;
        }
        if (is_link($file)) return false;
        $cur = [];
        if (is_file($file)) {
            $cur = json_decode((string)@file_get_contents($file), true);
            if (!is_array($cur)) {
                LogService::log('OpenCode 2 session tabs: ' . $file . ' is not valid JSON, so it was not changed.', LogService::LOG_WARN, 'Opencode2Tabs');
                return false;
            }
            if (is_array($cur['tabs'] ?? null) && ($cur['tabs']['mode'] ?? null) === $mode) return true;
        }
        $tabs = is_array($cur['tabs'] ?? null) ? $cur['tabs'] : [];
        $tabs['mode'] = $mode;
        $cur['tabs'] = $tabs;
        return AtomicWriteService::writeJson($file, $cur);
    }

    /** Called by the launcher (scripts/opencode2-tabs.php) with the workspace id and the user's home. Never throws. */
    public static function applyForWorkspace(string $sessionId, string $home): bool
    {
        foreach ((ConfigService::getWorkspaces()['sessions'] ?? []) as $s) {
            if (!is_array($s) || (string)($s['id'] ?? '') !== $sessionId) continue;
            if ((string)($s['agentId'] ?? '') !== 'opencode2') return false;
            return self::apply($home, self::mode($s));
        }
        return false;
    }
}
