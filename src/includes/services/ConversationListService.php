<?php
/**
 * <module_context>
 * Description: The earlier conversations that an agent keeps for one folder, for the "Choose conversation" list of the
 *   workspace picker, and the name and age of the conversation that "Resume" opens
 *   (docs/specs/UX_SAFETY_AND_RECOVERY.md R3).
 * Dependencies: ClaudeSessionNameResolver (the folder key of Claude Code), PoolPathService (the pool form of a folder).
 * Constraints: Read-only. It never writes a file. It lists only the agents whose files it can read for one folder
 *   reliably: Claude Code (one file for each conversation in the folder of the project), Codex CLI (one file for
 *   each conversation, the folder is in the first record), Muse Code (one log for each session, the folder is in the
 *   head of the log; a bounded head is read), Kimi Code (a row in its session index) and Grok Build (one folder for
 *   each session, in a folder named for the workspace). Every other agent gets supported=false, and the picker
 *   shows nothing new for it. A sub-agent thread is never listed, because the agent cannot resume it.
 * </module_context>
 */

namespace AICliAgents\Services;

class ConversationListService
{
    /** Test seam: the home that holds agent files. Null uses the configured plugin user's home. */
    public static ?string $homeOverrideForTests = null;

    /** The longest list the picker shows. */
    public const MAX_ITEMS = 12;

    /** Codex: scan at most this many files, newest first. */
    public const CODEX_SCAN_LIMIT = 400;

    /** Read at most this many lines of a file to find its first question. */
    private const TITLE_LINES = 120;

    /** Muse: scan at most this many session logs, newest first. */
    public const MUSE_SCAN_LIMIT = 400;

    /** Muse: read at most this many bytes from the head of a session log (the log can be many MB). */
    public const MUSE_HEAD_BYTES = 262144;

    /** Muse: also read this many bytes from the end of a log, so a later rename wins. */
    public const MUSE_TAIL_BYTES = 65536;

    /** Kimi: read at most this many lines of the session index. */
    private const KIMI_INDEX_LINES = 20000;

    private const UUID = '/^[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}$/D';

    /** Agents whose conversations this class can list for one folder. */
    public static function supports(string $agentId): bool
    {
        return in_array($agentId, ['claude-code', 'codex-cli', 'muse-code', 'kimi-code', 'grok-build'], true);
    }

    /**
     * The conversations of one folder, newest first.
     *
     * @param string       $home      the home folder that holds the agent's files
     * @param list<string> $folders   the forms of the workspace folder (the path, its pool form, its launch form)
     * @return list<array{id:string,title:string,updated:int}>
     */
    public static function listFor(string $home, string $agentId, array $folders, int $limit = self::MAX_ITEMS): array
    {
        $folders = array_values(array_filter(array_map(static fn($f) => rtrim(str_replace('\\', '/', (string)$f), '/'), $folders), static fn($f) => $f !== ''));
        if ($folders === [] || $limit < 1) return [];
        if ($agentId === 'claude-code') return self::claude($home, array_values(array_unique($folders)), $limit);
        if ($agentId === 'codex-cli') return self::codex($home, array_values(array_unique($folders)), $limit);
        if ($agentId === 'muse-code') return self::muse($home, array_values(array_unique($folders)), $limit);
        if ($agentId === 'kimi-code') return self::kimi($home, array_values(array_unique($folders)), $limit);
        if ($agentId === 'grok-build') return self::grok($home, array_values(array_unique($folders)), $limit);
        return [];
    }

    /**
     * The name and age of one conversation, or null when it is not in the list of the folder.
     *
     * @param list<string> $folders
     * @return array{title:string,updated:int}|null
     */
    public static function describe(string $home, string $agentId, array $folders, string $chatId): ?array
    {
        if ($chatId === '' || !self::supports($agentId)) return null;
        foreach (self::listFor($home, $agentId, $folders, 200) as $c) {
            if ($c['id'] === $chatId) return ['title' => $c['title'], 'updated' => $c['updated']];
        }
        return null;
    }

    /**
     * The home folder and the forms of the folder for the plugin user. Used by the handler only.
     *
     * @return array{0:string,1:list<string>}
     */
    public static function context(string $path): array
    {
        $config = ConfigService::getConfig();
        $user = (string)(($config['user'] ?? 'root') ?: 'root');
        $home = self::$homeOverrideForTests ?? (UtilityService::getWorkDir($user) . '/home');
        $forms = [$path];
        try {
            $forms[] = (string)PoolPathService::launchDirectory($path, $config);
            $forms[] = (string)PoolPathService::resolvePoolPath($path);
        } catch (\Throwable $e) {
            // The path alone is still a valid place to look.
        }
        return [$home, $forms];
    }

    /** @return list<array{id:string,title:string,updated:int}> */
    private static function claude(string $home, array $folders, int $limit): array
    {
        $rows = [];
        foreach ($folders as $folder) {
            foreach (ClaudeSessionNameResolver::projectKeys($folder) as $key) {
                $dir = $home . '/.claude/projects/' . $key;
                if (!is_dir($dir)) continue;
                foreach (glob($dir . '/*.jsonl') ?: [] as $file) {
                    $id = basename($file, '.jsonl');
                    // A sub-agent transcript is not a conversation that can resume.
                    if (strncmp($id, 'agent-', 6) === 0 || preg_match(self::UUID, $id) !== 1) continue;
                    $rows[$id] = ['file' => $file, 'updated' => (int)@filemtime($file)];
                }
            }
        }
        uasort($rows, static fn($a, $b) => $b['updated'] <=> $a['updated']);
        $out = [];
        foreach (array_slice($rows, 0, $limit, true) as $id => $r) {
            $named = (@filesize($r['file']) ?: 0) < 2097152 ? ClaudeSessionNameResolver::currentTitle($r['file']) : null;
            $out[] = ['id' => (string)$id, 'title' => $named !== null && trim($named) !== '' ? self::clip($named) : self::claudeFirstQuestion($r['file']), 'updated' => $r['updated']];
        }
        return $out;
    }

    private static function claudeFirstQuestion(string $file): string
    {
        $fh = @fopen($file, 'rb');
        if ($fh === false) return '';
        try {
            for ($i = 0; $i < self::TITLE_LINES && ($line = fgets($fh)) !== false; $i++) {
                if (strpos($line, '"user"') === false) continue;
                $row = json_decode($line, true);
                if (!is_array($row) || ($row['type'] ?? '') !== 'user') continue;
                $text = self::textOf($row['message']['content'] ?? '');
                // A message that the plugin typed (a notice) is no question of the person: a later text gives the title.
                if ($text !== '' && !AgentNoticeReader::isNoticeText($text)) return self::clip($text);
            }
        } finally {
            fclose($fh);
        }
        return '';
    }

    /** @return list<array{id:string,title:string,updated:int}> */
    private static function codex(string $home, array $folders, int $limit): array
    {
        $files = [];
        foreach (glob($home . '/.codex/sessions/*/*/*/rollout-*.jsonl') ?: [] as $file) {
            $files[$file] = (int)@filemtime($file);
        }
        arsort($files);
        $names = self::codexNames($home);
        $seen = [];
        $out = [];
        $scanned = 0;
        foreach ($files as $file => $mtime) {
            if (++$scanned > self::CODEX_SCAN_LIMIT || count($out) >= $limit) break;
            $fh = @fopen($file, 'rb');
            if ($fh === false) continue;
            try {
                $first = fgets($fh);
                $meta = $first === false ? null : json_decode($first, true);
                $payload = is_array($meta) && ($meta['type'] ?? '') === 'session_meta' && is_array($meta['payload'] ?? null) ? $meta['payload'] : null;
                if ($payload === null) continue;
                $id = (string)($payload['id'] ?? '');
                $cwd = rtrim(str_replace('\\', '/', (string)($payload['cwd'] ?? '')), '/');
                if (preg_match(self::UUID, $id) !== 1 || !in_array($cwd, $folders, true)) continue;
                // A sub-agent or forked thread cannot resume (the same rule as the resume discovery).
                if (\AICliAgents\Handlers\TerminalHandler::codexRecordIsSubThread($payload)) continue;
                // A resume can start a new file for the same thread: the newest file stands for it.
                if (isset($seen[$id])) continue;
                $seen[$id] = true;
                $title = $names[$id] ?? '';
                for ($i = 0; $title === '' && $i < self::TITLE_LINES && ($line = fgets($fh)) !== false; $i++) {
                    if (strpos($line, 'user') === false) continue;
                    $row = json_decode($line, true);
                    if (!is_array($row)) continue;
                    $p = $row['payload'] ?? null;
                    if (!is_array($p)) continue;
                    if (($row['type'] ?? '') === 'event_msg' && ($p['type'] ?? '') === 'user_message') $title = self::textOf($p['message'] ?? '');
                    elseif (($row['type'] ?? '') === 'response_item' && ($p['type'] ?? '') === 'message' && ($p['role'] ?? '') === 'user') $title = self::textOf($p['content'] ?? '');
                    // A message that the plugin typed (a notice) is no question of the person.
                    if ($title !== '' && AgentNoticeReader::isNoticeText($title)) $title = '';
                    if ($title !== '') break;
                }
                $out[] = ['id' => $id, 'title' => self::clip($title), 'updated' => $mtime];
            } finally {
                fclose($fh);
            }
        }
        return $out;
    }

    /** @return array<string,string> thread id => the name Codex gave the thread; the last line of a thread wins. */
    private static function codexNames(string $home): array
    {
        $names = [];
        $fh = @fopen($home . '/.codex/session_index.jsonl', 'rb');
        if ($fh === false) return $names;
        while (($line = fgets($fh)) !== false) {
            $row = json_decode($line, true);
            if (is_array($row) && is_string($row['id'] ?? null) && is_string($row['thread_name'] ?? null)) $names[$row['id']] = trim($row['thread_name']);
        }
        fclose($fh);
        return $names;
    }

    /**
     * Muse Code: `<home>/.local/share/muse/sessions/YYYY/MM/DD/<uuid>/session.jsonl`. The folder is in `workspace_root`
     * or `cwd` near the start of the log (the same match as TerminalService::museCodeResumeId). Only a bounded head of
     * each log is read. A link is never followed.
     *
     * @return list<array{id:string,title:string,updated:int}>
     */
    private static function muse(string $home, array $folders, int $limit): array
    {
        $wanted = array_flip($folders);
        $logs = [];
        foreach (glob($home . '/.local/share/muse/sessions/[0-9]*/[0-9]*/[0-9]*/*/session.jsonl') ?: [] as $log) {
            $dir = dirname($log);
            if (is_link($log) || is_link($dir) || !is_file($log) || preg_match(self::UUID, basename($dir)) !== 1) continue;
            $logs[$log] = (int)@filemtime($log);
        }
        arsort($logs);
        $out = [];
        $scanned = 0;
        foreach ($logs as $log => $mtime) {
            if (++$scanned > self::MUSE_SCAN_LIMIT || count($out) >= $limit) break;
            $head = (string)@file_get_contents($log, false, null, 0, self::MUSE_HEAD_BYTES);
            if ($head === '') continue;
            $match = false;
            if (preg_match_all('/"(?:workspace_root|cwd)\\\\*"\s*:\s*\\\\*"([^"\\\\]+)/', $head, $m)) {
                foreach ($m[1] as $root) {
                    if (isset($wanted[rtrim(str_replace('\\', '/', $root), '/')])) { $match = true; break; }
                }
            }
            if (!$match) continue;
            $out[] = ['id' => basename(dirname($log)), 'title' => self::museTitle($log, $head), 'updated' => $mtime];
        }
        return $out;
    }

    /**
     * The name of a Muse session: the new_name of the LAST `session.name.changed` event in the bounded head or in the
     * last 64 KiB of the log (a later rename wins). Without one, the first user message of the head, else "".
     */
    private static function museTitle(string $log, string $head): string
    {
        $name = self::museLastName($head, strlen($head) >= self::MUSE_HEAD_BYTES, false);
        $size = (int)@filesize($log);
        if ($size > self::MUSE_HEAD_BYTES) {
            $from = max(0, $size - self::MUSE_TAIL_BYTES);
            $fh = @fopen($log, 'rb');
            if ($fh !== false) {
                try {
                    if (@fseek($fh, $from) === 0) {
                        $later = self::museLastName((string)fread($fh, self::MUSE_TAIL_BYTES), false, $from > 0);
                        if ($later !== '') $name = $later;
                    }
                } finally {
                    fclose($fh);
                }
            }
        }
        if ($name !== '') return self::clip($name);
        $lines = explode("\n", $head);
        if (strlen($head) >= self::MUSE_HEAD_BYTES) array_pop($lines);
        $n = 0;
        foreach ($lines as $line) {
            if (++$n > self::TITLE_LINES * 4) break;
            if (stripos($line, 'user') === false) continue;
            $row = json_decode($line, true);
            if (!is_array($row)) continue;
            $text = self::museUserText($row, 0);
            if ($text !== '') return self::clip($text);
        }
        return '';
    }

    /** The last `session.name.changed` new_name in a block of log text. A cut last or first line is dropped. */
    private static function museLastName(string $block, bool $lastCut, bool $firstCut): string
    {
        $lines = explode("\n", $block);
        if ($firstCut) array_shift($lines);
        if ($lastCut) array_pop($lines);
        $name = '';
        foreach ($lines as $line) {
            if (strpos($line, 'session.name.changed') === false) continue;
            $row = json_decode($line, true);
            if (!is_array($row) || ($row['payload_type'] ?? '') !== 'session.name.changed') continue;
            $p = $row['payload'] ?? null;
            if (is_string($p) && isset($p[0]) && $p[0] === '{') $p = json_decode($p, true);
            $new = is_array($p) && is_string($p['new_name'] ?? null) ? trim($p['new_name']) : '';
            if ($new !== '') $name = $new;
        }
        return $name;
    }

    /** Find a user message in a decoded record. Muse nests records, some as JSON strings (`record_json`). */
    private static function museUserText($node, int $depth): string
    {
        if ($depth > 8 || !is_array($node)) return '';
        $role = (string)($node['role'] ?? $node['type'] ?? $node['kind'] ?? '');
        if (in_array(strtolower($role), ['user', 'user_message', 'human'], true)) {
            foreach (['content', 'text', 'message', 'prompt'] as $k) {
                if (isset($node[$k])) {
                    $t = self::textOf($node[$k]);
                    if ($t !== '') return $t;
                }
            }
        }
        foreach ($node as $k => $v) {
            if (is_string($v) && ($k === 'record_json' || $k === 'record') && isset($v[0]) && $v[0] === '{') {
                $v = json_decode($v, true);
            }
            if (is_array($v)) {
                $t = self::museUserText($v, $depth + 1);
                if ($t !== '') return $t;
            }
        }
        return '';
    }

    /**
     * Kimi Code: one row for each session in `<home>/.kimi-code/session_index.jsonl` (`workDir`, `sessionId`, `updatedAt`).
     * The title is the row's `title` or `name` when the row has one.
     *
     * @return list<array{id:string,title:string,updated:int}>
     */
    private static function kimi(string $home, array $folders, int $limit): array
    {
        $index = $home . '/.kimi-code/session_index.jsonl';
        if (is_link($index) || !is_file($index)) return [];
        $fh = @fopen($index, 'rb');
        if ($fh === false) return [];
        $rows = [];
        try {
            for ($i = 0; $i < self::KIMI_INDEX_LINES && ($line = fgets($fh, 65536)) !== false; $i++) {
                $row = json_decode($line, true);
                if (!is_array($row)) continue;
                $dir = rtrim(str_replace('\\', '/', (string)($row['workDir'] ?? $row['work_dir'] ?? '')), '/');
                $id = (string)($row['sessionId'] ?? $row['session_id'] ?? $row['id'] ?? '');
                if (!in_array($dir, $folders, true) || preg_match('/^[A-Za-z0-9_-]{8,}$/D', $id) !== 1) continue;
                $at = (int)($row['updatedAt'] ?? $row['updated_at'] ?? 0);
                if ($at > 100000000000) $at = intdiv($at, 1000);
                $title = is_string($row['title'] ?? null) ? $row['title'] : (is_string($row['name'] ?? null) ? $row['name'] : '');
                if (!isset($rows[$id]) || $at >= $rows[$id]['updated']) $rows[$id] = ['id' => $id, 'title' => self::clip($title), 'updated' => $at];
            }
        } finally {
            fclose($fh);
        }
        uasort($rows, static fn($a, $b) => $b['updated'] <=> $a['updated']);
        return array_slice(array_values($rows), 0, $limit);
    }

    /**
     * Grok Build: `<home>/.grok/sessions/<url-encoded folder>/<id>/`. The age is the newest of the folder and its
     * marker files. The title is the `title` of `summary.json` when it has one (a bounded read).
     *
     * @return list<array{id:string,title:string,updated:int}>
     */
    private static function grok(string $home, array $folders, int $limit): array
    {
        $root = $home . '/.grok/sessions';
        if (is_link($root) || !is_dir($root)) return [];
        $rows = [];
        foreach (glob($root . '/*', GLOB_ONLYDIR) ?: [] as $workspaceDir) {
            if (is_link($workspaceDir)) continue;
            $decoded = rtrim(str_replace('\\', '/', rawurldecode(basename($workspaceDir))), '/');
            if (!in_array($decoded, $folders, true)) continue;
            foreach (glob($workspaceDir . '/*', GLOB_ONLYDIR) ?: [] as $sessionDir) {
                $id = basename($sessionDir);
                if (is_link($sessionDir) || preg_match('/^[A-Za-z0-9_-]{8,}$/D', $id) !== 1) continue;
                $mtime = (int)@filemtime($sessionDir);
                foreach (['summary.json', 'updates.jsonl', 'chat_history.jsonl'] as $marker) {
                    $mtime = max($mtime, (int)@filemtime("$sessionDir/$marker"));
                }
                $title = '';
                $summary = "$sessionDir/summary.json";
                if (!is_link($summary) && is_file($summary)) {
                    $j = json_decode((string)@file_get_contents($summary, false, null, 0, 65536), true);
                    if (is_array($j) && is_string($j['title'] ?? null)) $title = $j['title'];
                }
                if (!isset($rows[$id]) || $mtime >= $rows[$id]['updated']) $rows[$id] = ['id' => $id, 'title' => self::clip($title), 'updated' => $mtime];
            }
        }
        uasort($rows, static fn($a, $b) => $b['updated'] <=> $a['updated']);
        return array_slice(array_values($rows), 0, $limit);
    }

    /** The plain text of a message: a string, or a list of parts with a `text` field. A machine line (it starts with "<") is skipped. */
    private static function textOf($content): string
    {
        $texts = [];
        if (is_string($content)) {
            $texts[] = $content;
        } elseif (is_array($content)) {
            foreach ($content as $part) {
                if (is_string($part)) $texts[] = $part;
                elseif (is_array($part) && is_string($part['text'] ?? null)) $texts[] = $part['text'];
            }
        }
        foreach ($texts as $t) {
            $t = trim($t);
            if ($t === '' || $t[0] === '<' || strncmp($t, 'Caveat:', 7) === 0 || strncmp($t, '# AGENTS.md instructions', 24) === 0) continue;
            return $t;
        }
        return '';
    }

    /** One line, at most 80 characters. */
    private static function clip(string $text): string
    {
        $one = trim((string)preg_replace('/\s+/u', ' ', $text));
        return mb_strlen($one) > 80 ? rtrim(mb_substr($one, 0, 79)) . '…' : $one;
    }
}
