<?php
/**
 * <module_context>
 *     <name>ChatStateSweep</name>
 *     <description>Removes the chat files of a workspace that no longer exists (docs/specs/WEB_CHAT_VIEW.md, "Chat files of a removed workspace",
 *     Forgejo #1421). The chat writes small files for each workspace in the plugin state folder: the Claude event log (`chat-events/`), the person
 *     prompt queue with its locks, results and work markers (`web-chat-queue/`), the Claude model choice (`web-chat-claude-model/`), the Codex model
 *     choice (`web-chat-codex-model/`), the Codex activity cache (`web-chat-codex-activity/`), the list of chat message files (`chat-files/`) and the chat engine folder (`acp/`). sweep() removes
 *     the files of every workspace that is not in the live list.</description>
 *     <dependencies>SecretPaths (the state folder), CodexRemoteProcess::workspaceHash (the name of the Codex and engine files).</dependencies>
 *     <constraints>Only the seven folders above, only under the state folder. A link is never followed and never removed: a link folder is skipped, and
 *     so is a link inside a folder. Only plain files are removed, and an engine folder only when it holds plain files. A file younger than one hour stays
 *     in sweep() (a new workspace may not be saved yet). An empty list of live workspaces removes nothing. Best effort: it never throws.</constraints>
 * </module_context>
 */

namespace AICliAgents\Services;

final class ChatStateSweep
{
    /** A file younger than this (seconds) stays in sweep(): the workspace may be new and not saved yet. */
    public const MIN_AGE_SECONDS = 3600;

    /**
     * Remove the chat files of every workspace that is not in $liveIds.
     *
     * @param list<string> $liveIds ids of the workspaces that exist now
     * @return array{removed:int}
     */
    public static function sweep(array $liveIds, ?string $root = null, ?int $now = null): array
    {
        $ids = [];
        $hashes = [];
        foreach ($liveIds as $id) {
            if (!is_string($id) || !self::plainId($id)) continue;
            $ids[$id] = true;
            $hashes[CodexRemoteProcess::workspaceHash($id)] = true;
        }
        // No list means no knowledge of who lives: remove nothing.
        if ($ids === []) return ['removed' => 0];
        $isOrphan = static fn(string $key, bool $isHash): bool => $isHash ? !isset($hashes[$key]) : !isset($ids[$key]);
        return ['removed' => self::run($root ?? self::stateRoot(), $isOrphan, $now ?? time(), true)];
    }

    /**
     * The sweep with the live workspaces of this server (the saved workspaces and the managed ones). Called by the periodic sweep of the
     * supervisor. When the list cannot be read, nothing is removed.
     *
     * @param ?callable $fileSweeper test seam: fn(list<string> $liveIds, int $now): int. Default: WebChatFileService::sweep().
     * @return array{removed:int}
     */
    public static function sweepLive(?callable $liveLookup = null, ?callable $fileSweeper = null): array
    {
        try {
            if ($liveLookup !== null) {
                $ids = $liveLookup();
            } else {
                $ids = [];
                $workspaces = ConfigService::getWorkspaces();
                if (!is_array($workspaces['sessions'] ?? null)) return ['removed' => 0];
                foreach ($workspaces['sessions'] as $s) if (is_array($s) && (string)($s['id'] ?? '') !== '') $ids[] = (string)$s['id'];
                foreach (array_keys(ConfigService::getManagedWorkspaces()) as $id) $ids[] = (string)$id;
            }
            $ids = is_array($ids) ? array_values($ids) : [];
            $result = self::sweep($ids);
            // The chat files of the workspaces that live: unsent files after 24 hours, sent files after the days of the setting.
            // No list of live workspaces means nothing goes.
            if ($ids !== []) {
                try {
                    $result['removed'] += $fileSweeper !== null ? (int)$fileSweeper($ids, time()) : (new WebChatFileService())->sweep($ids, time());
                } catch (\Throwable $e) {
                    // The file clean-up is best effort.
                }
            }
            return $result;
        } catch (\Throwable $e) {
            return ['removed' => 0];
        }
    }

    private static function plainId(string $id): bool
    {
        return preg_match('/^[A-Za-z0-9_-]{1,64}$/D', $id) === 1;
    }

    private static function stateRoot(): string
    {
        try {
            return rtrim(SecretPaths::stateRoot(), '/');
        } catch (\Throwable $e) {
            return '';
        }
    }

    /**
     * @param callable(string,bool):bool $isOrphan true when the files of this key (an id, or a hash when the flag is true) may go
     */
    private static function run(string $root, callable $isOrphan, int $now, bool $checkAge): int
    {
        $root = rtrim($root, '/');
        if ($root === '' || !is_dir($root)) return 0;
        $removed = 0;
        try {
            // name pattern => [key group, is a hash]. The key of a queue file is the id before the first dot.
            $folders = [
                'chat-events' => ['~^([A-Za-z0-9_-]{1,64})\.jsonl$~D', false],
                'web-chat-queue' => ['~^([A-Za-z0-9_-]{1,64})\.(?:json|lock|[a-z]{1,16}\.json|[a-z]{1,16}\.lock)$~D', false],
                'web-chat-queue/pending' => ['~^([A-Za-z0-9_-]{1,64})\.work$~D', false],
                'web-chat-claude-model' => ['~^([A-Za-z0-9_-]{1,64})\.json$~D', false],
                'web-chat-codex-model' => ['~^([a-f0-9]{24})\.json$~D', true],
                'web-chat-codex-activity' => ['~^([a-f0-9]{24})\.json$~D', true],
                // The list of the files that a person added to chat messages. The files themselves stay: they are in the project folder.
                'chat-files' => ['~^([A-Za-z0-9_-]{1,64})\.(?:json|lock|pending|pending\.work)$~D', false],
            ];
            foreach ($folders as $rel => [$pattern, $isHash]) {
                $dir = $root . '/' . $rel;
                if (!self::realDir($dir)) continue;
                foreach (self::names($dir) as $name) {
                    if (preg_match($pattern, $name, $m) !== 1 || !$isOrphan($m[1], $isHash)) continue;
                    if (self::removeFile($dir . '/' . $name, $now, $checkAge)) $removed++;
                }
            }
            // The chat engine folder of each workspace: one folder named by the hash, with plain files.
            $acp = $root . '/acp';
            if (self::realDir($acp)) {
                foreach (self::names($acp) as $name) {
                    if (preg_match('~^[a-f0-9]{24}$~D', $name) !== 1 || !$isOrphan($name, true)) continue;
                    $dir = $acp . '/' . $name;
                    if (!self::realDir($dir)) continue;
                    if ($checkAge && !self::oldEnough($dir, $now)) continue;
                    foreach (self::names($dir) as $file) {
                        if (self::removeFile($dir . '/' . $file, $now, false)) $removed++;
                    }
                    @rmdir($dir); // stays when a link or a folder is left inside
                }
            }
        } catch (\Throwable $e) {
            // Best effort: a failure here must never fail the caller.
        }
        return $removed;
    }

    /** A folder that is a real folder, not a link. */
    private static function realDir(string $dir): bool
    {
        $s = @lstat($dir);
        return $s !== false && ((int)$s['mode'] & 0170000) === 0040000;
    }

    /** @return list<string> */
    private static function names(string $dir): array
    {
        $out = [];
        $h = @opendir($dir);
        if ($h === false) return $out;
        while (($n = readdir($h)) !== false) {
            if ($n !== '.' && $n !== '..') $out[] = $n;
        }
        closedir($h);
        return $out;
    }

    private static function oldEnough(string $path, int $now): bool
    {
        $s = @lstat($path);
        return $s !== false && $now - (int)$s['mtime'] >= self::MIN_AGE_SECONDS;
    }

    /** Remove one plain file. A link, a folder and anything else stay. */
    private static function removeFile(string $path, int $now, bool $checkAge): bool
    {
        $s = @lstat($path);
        if ($s === false || ((int)$s['mode'] & 0170000) !== 0100000) return false;
        if ($checkAge && $now - (int)$s['mtime'] < self::MIN_AGE_SECONDS) return false;
        return @unlink($path);
    }
}
