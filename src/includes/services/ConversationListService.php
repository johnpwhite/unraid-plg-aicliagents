<?php
/**
 * <module_context>
 * Description: The earlier conversations that an agent keeps for one folder, for the "Choose conversation" list of the
 *   workspace picker, and the name and age of the conversation that "Resume" opens
 *   (docs/specs/UX_SAFETY_AND_RECOVERY.md R3).
 * Dependencies: ClaudeSessionNameResolver (the folder key of Claude Code), PoolPathService (the pool form of a folder).
 * Constraints: Read-only. It never writes a file. It lists only the agents whose files it can read for one folder
 *   reliably: Claude Code (one file for each conversation in the folder of the project) and Codex CLI (one file for
 *   each conversation, the folder is in the first record). Every other agent gets supported=false, and the picker
 *   shows nothing new for it. A sub-agent thread is never listed, because the agent cannot resume it.
 * </module_context>
 */

namespace AICliAgents\Services;

class ConversationListService
{
    /** The longest list the picker shows. */
    public const MAX_ITEMS = 12;

    /** Codex: scan at most this many files, newest first. */
    public const CODEX_SCAN_LIMIT = 400;

    /** Read at most this many lines of a file to find its first question. */
    private const TITLE_LINES = 120;

    private const UUID = '/^[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}$/D';

    /** Agents whose conversations this class can list for one folder. */
    public static function supports(string $agentId): bool
    {
        return $agentId === 'claude-code' || $agentId === 'codex-cli';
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
        $home = UtilityService::getWorkDir($user) . '/home';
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
                if ($text !== '') return self::clip($text);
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
                $title = '';
                for ($i = 0; $i < self::TITLE_LINES && ($line = fgets($fh)) !== false; $i++) {
                    if (strpos($line, 'user') === false) continue;
                    $row = json_decode($line, true);
                    if (!is_array($row)) continue;
                    $p = $row['payload'] ?? null;
                    if (!is_array($p)) continue;
                    if (($row['type'] ?? '') === 'event_msg' && ($p['type'] ?? '') === 'user_message') $title = self::textOf($p['message'] ?? '');
                    elseif (($row['type'] ?? '') === 'response_item' && ($p['type'] ?? '') === 'message' && ($p['role'] ?? '') === 'user') $title = self::textOf($p['content'] ?? '');
                    if ($title !== '') break;
                }
                $out[] = ['id' => $id, 'title' => self::clip($title), 'updated' => $mtime];
            } finally {
                fclose($fh);
            }
        }
        return $out;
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
            if ($t === '' || $t[0] === '<' || strncmp($t, 'Caveat:', 7) === 0) continue;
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
