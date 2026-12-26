<?php
declare(strict_types=1);

/**
 * <module_context>
 *     <name>ConversationExportService</name>
 *     <description>Saves the conversation of a workspace as a readable text file in its task folder, so another agent can read it (docs/specs/SWITCH_AGENT.md, #976).</description>
 *     <dependencies>WebChatService (the reader), RedactionService, SpawnService (the safe task folder writer), TimezoneService</dependencies>
 *     <constraints>Reads only through the chat reader. Each part is masked before it is counted or cut. Writes only in `.aicli-task`.</constraints>
 * </module_context>
 */

namespace AICliAgents\Services;

final class ConversationExportService
{
    public const MAX_BYTES = 1048576;
    public const KEEP_FILES = 5;
    /** Older pages are read only for their number after the file is full, and not longer than this. */
    public const MAX_SECONDS = 25.0;

    /** @var (callable(string, ?string): array<string,mixed>)|null Test seam: fn(workspaceId, cursor) gives one page of the reader. */
    public static $reader = null;
    /** Test seams: the real reader with the bindings and the store of a test. */
    public static ?WebChatService $chat = null;
    public static ?WorkspaceBindingService $bindings = null;

    /** @return array<string,mixed> */
    private static function page(string $workspaceId, ?string $cursor): array
    {
        if (self::$reader !== null) return (self::$reader)($workspaceId, $cursor);
        // The chat reader answers only a request that names the conversation, its revision and the run of the agent.
        $b = (self::$bindings ?? new WorkspaceBindingService())->read($workspaceId, $workspaceId);
        $bound = ($b['status'] ?? '') === 'ok' && ($b['state'] ?? '') === 'bound';
        return (self::$chat ?? new WebChatService())->read($workspaceId, $workspaceId, $bound ? (string)$b['conversationId'] : null,
            $bound ? (int)$b['bindingRevision'] : null, $bound && isset($b['runtimeEpoch']) ? (int)$b['runtimeEpoch'] : null, $cursor);
    }

    /**
     * Whether there is a conversation that can be saved. '' = yes, else the reason in words.
     */
    public static function unavailableReason(string $workspaceId): string
    {
        try {
            $page = self::page($workspaceId, null);
        } catch (\Throwable $e) {
            LogService::log('Conversation check failed for ' . $workspaceId . ': ' . $e->getMessage(), LogService::LOG_WARN, 'ConversationExportService');
            return 'The plugin cannot read the conversation now.';
        }
        if (($page['status'] ?? '') === 'ok' && ($page['state'] ?? '') === 'bound') {
            return ($page['messages'] ?? []) === [] ? 'This workspace has no conversation yet.' : '';
        }
        $message = trim((string)($page['message'] ?? ''));
        return $message !== '' ? $message : 'The plugin has no conversation to read for this workspace.';
    }

    /**
     * @return array{ok:true,file:string,messages:int,leftOut:int}|array{ok:false,message:string}
     */
    public static function export(string $workspaceId, string $folder, string $agentId, string $agentName): array
    {
        $secrets = RedactionService::loadKnownSecrets();
        $started = microtime(true);
        $parts = [];
        $bytes = 0;
        $messages = 0;
        $leftOut = 0;
        $full = false;
        $complete = false;
        $seen = [];
        $cursor = null;
        for ($round = 0; $round < 5000; $round++) {
            try {
                $page = self::page($workspaceId, $cursor);
            } catch (\Throwable $e) {
                LogService::log('Conversation export failed for ' . $workspaceId . ': ' . $e->getMessage(), LogService::LOG_WARN, 'ConversationExportService');
                $page = [];
            }
            if (($page['status'] ?? '') !== 'ok' || ($page['state'] ?? '') !== 'bound') {
                if ($cursor !== null && $parts !== []) break; // An older page cannot be read: the newer part is still good.
                return ['ok' => false, 'message' => 'The conversation could not be read. Nothing was closed.'];
            }
            $blocks = self::blocks($page, $agentName, $secrets, $seen);
            // Newest first, so the end of the conversation always stays.
            for ($i = count($blocks) - 1; $i >= 0; $i--) {
                [$text, $count] = $blocks[$i];
                if (!$full && $bytes + strlen($text) > self::MAX_BYTES - 1024) $full = true;
                if ($full) { $leftOut += $count; continue; }
                array_unshift($parts, $text);
                $bytes += strlen($text);
                $messages += $count;
            }
            $next = $page['beforeCursor'] ?? null;
            if (!is_string($next) || $next === '' || $next === $cursor) { $complete = true; break; }
            $cursor = $next;
            if (microtime(true) - $started > self::MAX_SECONDS) break;
        }
        if ($messages === 0) return ['ok' => false, 'message' => 'This workspace has no conversation yet. Nothing was closed.'];

        $head = '# The conversation of the ' . $agentName . " agent in this workspace\n\n"
            . 'Saved by the plugin on ' . TimezoneService::localWords(time()) . ". It is a record to read, oldest message first. Passwords and tokens are masked.\n";
        if ($leftOut > 0 || !$complete) {
            $head .= $leftOut > 0
                ? ($complete ? $leftOut : 'At least ' . $leftOut) . " older messages are left out, because the file has a size limit.\n"
                : "Older messages are left out.\n";
        }
        $name = 'conversation-' . preg_replace('/[^A-Za-z0-9_-]/', '-', $agentId) . '-' . gmdate('Ymd-His') . '.md';
        $error = SpawnService::writeTaskFolderFiles($folder, [$name => $head . "\n" . implode('', $parts), '.gitignore' => SpawnService::IGNORE_ALL]);
        if ($error !== null) return ['ok' => false, 'message' => 'The conversation could not be saved. ' . $error . ' Nothing was closed.'];
        self::prune($folder);
        return ['ok' => true, 'file' => SpawnService::TASK_DIR . '/' . $name, 'messages' => $messages, 'leftOut' => $leftOut];
    }

    /**
     * The masked text blocks of one page, oldest first: a message with the tool rows after it.
     *
     * @param array<string,mixed> $page
     * @param array<int|string,mixed> $secrets
     * @param array<string,true> $seen ids that a newer page gave already
     * @return list<array{0:string,1:int}> text and the number of messages in it
     */
    private static function blocks(array $page, string $agentName, array $secrets, array &$seen): array
    {
        $after = [];
        foreach (is_array($page['tools'] ?? null) ? $page['tools'] : [] as $row) {
            if (!is_array($row)) continue;
            $id = (string)($row['id'] ?? '');
            $title = trim((string)($row['title'] ?? ''));
            if ($title === '' || ($id !== '' && isset($seen['t:' . $id]))) continue;
            if ($id !== '') $seen['t:' . $id] = true;
            $after[(string)($row['after'] ?? '')][] = '- ' . $title . (($row['state'] ?? '') === 'failed' ? ' (failed)' : '') . "\n";
        }
        $out = [];
        $first = implode('', $after[''] ?? []);
        if ($first !== '') $out[] = [RedactionService::redact($first . "\n", $secrets), 0];
        foreach (is_array($page['messages'] ?? null) ? $page['messages'] : [] as $message) {
            if (!is_array($message)) continue;
            $id = (string)($message['id'] ?? '');
            if ($id !== '' && isset($seen['m:' . $id])) continue;
            if ($id !== '') $seen['m:' . $id] = true;
            $who = match ((string)($message['role'] ?? '')) { 'user' => 'Person', 'assistant' => $agentName, default => 'Notice' };
            $when = self::seconds($message['timestamp'] ?? null);
            $text = '## ' . $who . ($when > 0 ? ', ' . TimezoneService::localWords($when) : '') . "\n\n" . trim((string)($message['text'] ?? '')) . "\n\n";
            $rows = implode('', $after[$id] ?? []);
            if ($id !== '' && $rows !== '') $text .= $rows . "\n";
            $out[] = [RedactionService::redact($text, $secrets), 1];
        }
        return $out;
    }

    private static function seconds(mixed $value): int
    {
        if (is_string($value) && !ctype_digit($value)) $value = strtotime($value);
        $n = is_numeric($value) ? (int)$value : 0;
        return $n > 100000000000 ? intdiv($n, 1000) : $n;
    }

    /** Keep the newest files of this feature. A link is never touched. */
    private static function prune(string $folder): void
    {
        $files = array_values(array_filter(glob(rtrim($folder, '/') . '/' . SpawnService::TASK_DIR . '/conversation-*-????????-??????.md') ?: [],
            static fn(string $f): bool => is_file($f) && !is_link($f)));
        usort($files, static fn(string $a, string $b): int => strcmp(substr($b, -18), substr($a, -18)));
        foreach (array_slice($files, self::KEEP_FILES) as $old) @unlink($old);
    }
}
