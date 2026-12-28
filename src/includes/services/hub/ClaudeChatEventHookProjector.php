<?php
/**
 * <module_context>
 *     <name>ClaudeChatEventHookProjector</name>
 *     <description>The Claude Code hook that lets the chat page see what the agent does now (docs/specs/WEB_CHAT_VIEW.md, "Backend: the Claude event hook",
 *     package W2-2, Forgejo #1405). Read-modify-write of the user-level ~/.claude/settings.json, like ClaudeHookProjector. It owns ONE matcher
 *     group in each of the five lists hooks.UserPromptSubmit, hooks.PreToolUse, hooks.PostToolUse, hooks.Stop and hooks.Notification. A group is
 *     found by the command text "aicli-chat-event-hook.php" and holds one command hook that runs
 *     `php &lt;plugin src&gt;/scripts/aicli-chat-event-hook.php --event=&lt;Event&gt;` with a short timeout. The hook only observes (see that script).
 *     Every other key and every other hook, for example the person's own hooks and the share guard hook, passes through untouched.
 *     Removal takes out only these groups, and the empty lists or empty hooks object that it leaves.
 *     Official docs (cited in ClaudeHookProjector, 2026-11-14): https://code.claude.com/docs/en/hooks. The events UserPromptSubmit, PostToolUse, Stop and
 *     Notification and their input fields are UNVERIFIED on the installed Claude Code; the script reads the event name from its command line,
 *     so it does not depend on the input.</description>
 *     <dependencies>VendorProjector, AgentRelayService::PLUGIN_SRC</dependencies>
 *     <constraints>Never rewrites an unparseable file. A hooks value or an event list of the wrong type is never replaced: write() returns false and writes nothing.
 *     It has its own ledger row (the file name with "#chat-events"), so it never treats the keys of the share guard hook as its own.</constraints>
 * </module_context>
 */

namespace AICliAgents\Services\Hub;

class ClaudeChatEventHookProjector extends VendorProjector {

    /** The five events that the hook records. Same list as ChatEventLog::EVENTS. */
    const EVENTS = ['UserPromptSubmit', 'PreToolUse', 'PostToolUse', 'Stop', 'Notification'];
    /** Text that marks the managed hook command. */
    const MARKER = 'aicli-chat-event-hook.php';
    /** Seconds that Claude Code waits for the hook, at most. */
    const TIMEOUT = 2;

    /** @var string */
    private $srcDir;

    public function __construct(?string $srcDir = null) {
        $this->srcDir = $srcDir ?? \AICliAgents\Services\AgentRelayService::PLUGIN_SRC;
    }

    protected function srcDir(): string { return rtrim($this->srcDir, '/'); }

    public function agentId(): string { return 'claude-code'; }
    public function relPath(): string { return '.claude/settings.json'; }
    public function label(): string   { return 'Claude Code (chat activity hook)'; }
    /** A hook in the project settings is the person's own business: the plugin writes the user file only. */
    public function projectRelPath(): ?string { return null; }
    /** The share guard hook uses the same file. Its ledger row is separate, so neither one removes the keys of the other. */
    public function ledgerKey(): string { return '~/' . $this->relPath() . '#chat-events'; }

    /** The managed key of one event. */
    public static function keyFor(string $event): string {
        return 'hooks.' . $event . '.aicli-chat-event-hook';
    }

    /** The hook command of one event. */
    public function command(string $event): string {
        // A shell guard: PHP starts only when the launch variable is 1, so a workspace that has the hook off pays for one shell, not
        // for two PHP starts on every tool call. Output goes nowhere and the exit code is always 0. stdin stays open for the script.
        return '[ "$AICLI_CHAT_EVENTS" = 1 ] && php -d display_errors=0 -d display_startup_errors=0 '
            . escapeshellarg(rtrim($this->srcDir, '/') . '/scripts/' . static::MARKER) . ' --event=' . $event . ' >/dev/null 2>&1; exit 0';
    }

    /** The server list is ignored: the hook does not depend on any MCP server. */
    public function desired(array $servers): array {
        $out = [];
        foreach (static::EVENTS as $event) {
            $out[static::keyFor($event)] = [
                'hooks' => [['type' => 'command', 'command' => $this->command($event), 'timeout' => static::TIMEOUT]],
            ];
        }
        return $out;
    }

    public function current(string $file, array $keys): array {
        $data = $this->decode($file);
        if ($data === null) return [];
        $hooks = $data->hooks ?? null;
        if (!($hooks instanceof \stdClass)) return [];
        $out = [];
        foreach (static::EVENTS as $event) {
            if (!in_array(static::keyFor($event), $keys, true)) continue;
            $list = $hooks->$event ?? null;
            if (!is_array($list)) continue;
            $i = static::findIndex($list);
            if ($i !== null) $out[static::keyFor($event)] = self::canonicalize($list[$i]);
        }
        return $out;
    }

    public function write(string $file, array $set, array $remove): bool {
        $data = $this->decode($file);
        if ($data === null) {
            if (is_file($file) && trim((string)@file_get_contents($file)) !== '') return false; // unparseable: never clobber
            $data = new \stdClass();
        }
        // Check every list first, so a wrong type stops the whole write and leaves no half of the groups behind.
        $touched = [];
        foreach (static::EVENTS as $event) {
            $key = static::keyFor($event);
            if (array_key_exists($key, $set) || in_array($key, $remove, true)) $touched[$event] = $key;
        }
        if (isset($data->hooks) && !($data->hooks instanceof \stdClass) && !empty($set)) return false;
        if (isset($data->hooks) && $data->hooks instanceof \stdClass) {
            foreach ($touched as $event => $key) {
                if (isset($data->hooks->$event) && !is_array($data->hooks->$event)) return false;
            }
        }
        $removedAny = false;
        foreach ($touched as $event => $key) {
            if (array_key_exists($key, $set)) {
                if (!isset($data->hooks)) $data->hooks = new \stdClass();
                if (!isset($data->hooks->$event)) $data->hooks->$event = [];
                $group = json_decode(json_encode(self::canonicalize($set[$key]), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
                $i = static::findIndex($data->hooks->$event);
                if ($i === null) $data->hooks->{$event}[] = $group;
                else $data->hooks->{$event}[$i] = $group;
            } else {
                $hooks = $data->hooks ?? null;
                if (!($hooks instanceof \stdClass) || !is_array($hooks->$event ?? null)) continue;
                $i = static::findIndex($hooks->$event);
                if ($i === null) continue;
                array_splice($hooks->$event, $i, 1);
                $removedAny = true;
                if (empty($hooks->$event)) unset($hooks->$event);
            }
        }
        // An empty hooks object goes only when our own removal left it empty. The person's own empty object stays.
        if ($removedAny && isset($data->hooks) && $data->hooks instanceof \stdClass && !get_object_vars($data->hooks)) {
            unset($data->hooks);
        }
        $json = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if ($json === false) return false;
        return $this->atomicWrite($file, $json . "\n");
    }

    /** Index of the matcher group whose hooks hold the managed command, or null. */
    protected static function findIndex(array $list): ?int {
        foreach ($list as $i => $group) {
            if (!($group instanceof \stdClass) || !is_array($group->hooks ?? null)) continue;
            foreach ($group->hooks as $h) {
                if ($h instanceof \stdClass && is_string($h->command ?? null) && strpos($h->command, static::MARKER) !== false) return (int)$i;
            }
        }
        return null;
    }

    private function decode(string $file): ?\stdClass {
        if (!is_file($file)) return null;
        $raw = (string)@file_get_contents($file);
        if (trim($raw) === '') return null;
        $data = json_decode($raw);
        return ($data instanceof \stdClass) ? $data : null;
    }
}
