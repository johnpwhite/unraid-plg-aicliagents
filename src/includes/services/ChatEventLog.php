<?php
/**
 * <module_context>
 *     <name>ChatEventLog</name>
 *     <description>The small event log of the Claude Code chat hook (docs/specs/WEB_CHAT_VIEW.md, "Backend: the Claude event hook", package W2-2, Forgejo #1405).
 *     The hook script appends one JSON line for each Claude Code event of a workspace to
 *     `chat-events/&lt;workspace id&gt;.jsonl` in the plugin state folder. ClaudeChatChannel reads the newest lines to tell Working, Waiting for you
 *     and Ready. A line holds the time, the event name, the tool name, the session id and, for a Notification, a known notification type. Nothing else.</description>
 *     <dependencies>SecretPaths (the state folder; one small file with no other dependency). The hook script loads this file without the autoloader, so each tool call stays fast.</dependencies>
 *     <constraints>The hook runs on every tool call of every Claude Code workspace, so append() never throws, never blocks and never waits for a lock.
 *     The folder is 0700 and the file is 0600. A link at the folder or the file is refused. The file is capped at 256 KiB and starts again from
 *     empty when it is full. A tool input, a prompt, a reply and a path are never written: buildLine() copies four named fields and checks each one.</constraints>
 * </module_context>
 */

namespace AICliAgents\Services;

final class ChatEventLog
{
    /** The size cap of one file. */
    public const MAX_BYTES = 262144;
    /** The events that the hook records. */
    public const EVENTS = ['UserPromptSubmit', 'PreToolUse', 'PostToolUse', 'Stop', 'Notification'];
    /** The notification types that the hook keeps (the Claude Code hooks documentation). Any other value is dropped. */
    public const NOTIFICATION_TYPES = ['permission_prompt', 'idle_prompt', 'auth_success', 'elicitation_dialog'];
    private const FOLDER = 'chat-events';
    /** How much of the end of a file one read looks at. */
    private const READ_BYTES = 65536;

    /** The plugin state folder, from SecretPaths (it follows AICLI_STATE_ROOT). SecretPaths is one small file with no other dependency. */
    public static function stateRoot(): string
    {
        require_once __DIR__ . '/SecretPaths.php';
        return SecretPaths::stateRoot();
    }

    /** A workspace id that is plain enough to be a file name. */
    public static function validWorkspaceId(string $id): bool
    {
        return preg_match('/^[A-Za-z0-9_-]{1,64}$/D', $id) === 1;
    }

    /**
     * Is the path a symbolic link now? The re-check after a mkdir must see the disk, not the stat cache or an earlier answer.
     * @phpstan-impure
     */
    private static function isLinkNow(string $path): bool
    {
        clearstatcache(true, $path);
        return is_link($path);
    }

    /** The event file of one workspace, or null for an id that is not plain. */
    public static function path(string $workspaceId, ?string $root = null): ?string
    {
        if (!self::validWorkspaceId($workspaceId)) return null;
        return rtrim($root ?? self::stateRoot(), '/') . '/' . self::FOLDER . '/' . $workspaceId . '.jsonl';
    }

    /**
     * The one JSON line for an event, or null when the event is not one of the five.
     * The event name comes from $eventName (the hook command line) first, else from the hook's own input.
     * @param array<string,mixed> $stdin the hook input; only tool_name, session_id and hook_event_name are looked at
     */
    public static function buildLine(array $stdin, ?string $eventName, int $now): ?string
    {
        $event = $eventName !== null && $eventName !== '' ? $eventName : (is_string($stdin['hook_event_name'] ?? null) ? $stdin['hook_event_name'] : '');
        if (!in_array($event, self::EVENTS, true)) return null;
        $tool = $stdin['tool_name'] ?? null;
        $tool = (is_string($tool) && preg_match('/^[A-Za-z0-9_.:-]{1,64}$/D', $tool) === 1) ? $tool : null;
        $session = $stdin['session_id'] ?? null;
        $session = (is_string($session) && preg_match('/^[A-Za-z0-9_-]{1,64}$/D', $session) === 1) ? $session : null;
        // A Notification carries a type. Only a known value is kept; the message text is never read.
        $ntype = $stdin['notification_type'] ?? null;
        $ntype = ($event === 'Notification' && is_string($ntype) && in_array($ntype, self::NOTIFICATION_TYPES, true)) ? $ntype : null;
        $line = json_encode(['t' => $now, 'event' => $event, 'tool' => $tool, 'session' => $session, 'ntype' => $ntype], JSON_UNESCAPED_SLASHES);
        return is_string($line) ? $line : null;
    }

    /**
     * Append one line. False for any problem; never throws.
     * @param array<string,mixed> $stdin
     */
    public static function append(string $workspaceId, ?string $eventName, array $stdin, int $now, ?string $root = null): bool
    {
        try {
            $file = self::path($workspaceId, $root);
            if ($file === null) return false;
            $line = self::buildLine($stdin, $eventName, $now);
            if ($line === null) return false;
            $dir = dirname($file);
            if (is_link($dir)) return false;
            if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) return false;
            if (self::isLinkNow($dir) || !is_dir($dir)) return false;
            @chmod($dir, 0700);
            // Look at the name first, without following it: only a missing path or a regular file may be opened.
            // A FIFO would block the hook (and Claude Code) until a reader came, and a link could point anywhere.
            $first = @lstat($file);
            if ($first !== false && ((int)$first['mode'] & 0170000) !== 0100000) return false;
            $handle = @fopen($file, 'ab');
            if (!is_resource($handle)) return false;
            try {
                // Never wait: a busy file means this one event is lost, and the activity falls back to the screen.
                if (!@flock($handle, LOCK_EX | LOCK_NB)) return false;
                // Check the opened file, not the name: a link planted after the first check is refused here.
                $stat = @fstat($handle);
                $named = @lstat($file);
                if (!is_array($stat) || !is_array($named) || ($stat['ino'] ?? 0) !== ($named['ino'] ?? -1) || ($stat['dev'] ?? 0) !== ($named['dev'] ?? -1)) return false;
                if ((int)($stat['size'] ?? 0) + strlen($line) + 1 > self::MAX_BYTES) {
                    // The file is full: start again from empty.
                    if (!@ftruncate($handle, 0)) return false;
                    @fseek($handle, 0);
                }
                @chmod($file, 0600);
                $ok = @fwrite($handle, $line . "\n") === strlen($line) + 1;
                return $ok;
            } finally {
                @flock($handle, LOCK_UN);
                @fclose($handle);
            }
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * The newest rows of one workspace, oldest first. Lines that are not valid rows are skipped.
     * @return list<array{t:int,event:string,tool:?string,session:?string,ntype:?string}>
     */
    public static function read(string $workspaceId, ?string $root = null): array
    {
        try {
            $file = self::path($workspaceId, $root);
            if ($file === null || is_link(dirname($file)) || is_link($file) || !is_file($file)) return [];
            $handle = @fopen($file, 'rb');
            if (!is_resource($handle)) return [];
            try {
                $size = (int)(@fstat($handle)['size'] ?? 0);
                $start = max(0, $size - self::READ_BYTES);
                if ($start > 0) @fseek($handle, $start);
                $text = (string)@stream_get_contents($handle, self::READ_BYTES);
            } finally {
                @fclose($handle);
            }
            $lines = explode("\n", $text);
            if ($start > 0) array_shift($lines); // the first line of a tail read can be cut
            $rows = [];
            foreach ($lines as $line) {
                if ($line === '') continue;
                $row = json_decode($line, true);
                if (!is_array($row) || !is_int($row['t'] ?? null) || !in_array($row['event'] ?? null, self::EVENTS, true)) continue;
                $rows[] = [
                    't' => $row['t'],
                    'event' => (string)$row['event'],
                    'tool' => is_string($row['tool'] ?? null) ? $row['tool'] : null,
                    'session' => is_string($row['session'] ?? null) ? $row['session'] : null,
                    'ntype' => (is_string($row['ntype'] ?? null) && in_array($row['ntype'], self::NOTIFICATION_TYPES, true)) ? $row['ntype'] : null,
                ];
            }
            return $rows;
        } catch (\Throwable $e) {
            return [];
        }
    }
}
