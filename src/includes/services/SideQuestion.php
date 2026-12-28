<?php
/**
 * <module_context>
 *     <name>SideQuestion</name>
 *     <description>/btw in the chat: a question to the agent beside its work (docs/specs/WEB_CHAT_SIDE_QUESTION.md, #1569). ask() saves the question and
 *     starts a small background program. run() is that program: it asks the agent in the way of its kind and saves the answer. rows() gives
 *     the questions of one conversation to the chat page.
 *     OpenCode 2: its server answers from the conversation and adds nothing to it. Codex: a copy of the conversation in memory, read-only.
 *     Claude Code: its own /btw in the terminal; the answer is in the conversation file.</description>
 *     <dependencies>Opencode2ServerClient, CodexAppServerClient, CodexChatChannel (the socket), PersonPromptQueueService and ClaudeChatChannel (Claude
 *     Code), TmuxService (closes the side window), QuotaHoldService, ChatToolSummary (hides secrets), AtomicWriteService, FileLock.</dependencies>
 *     <constraints>A person only (the handler checks). A side question never changes the conversation or a file. One question at a time for one
 *     workspace. Every end is saved in plain words, so the chat never waits without an end.</constraints>
 * </module_context>
 */

declare(strict_types=1);

namespace AICliAgents\Services;

final class SideQuestion
{
    public const AGENTS = ['claude-code', 'codex-cli', 'opencode2'];
    public const MAX_ROWS = 40;
    public const MAX_QUESTION = 4000;
    public const MAX_ANSWER = 32768;
    /** The agent has this long for its answer. */
    public const LIMIT_SECONDS = 180;
    private const RULE = 'This is a side question of the person. Answer it in one short reply from what you know in this conversation. Use no tools, change nothing, and do not go on with the work. The question: ';

    /** @var ?callable(string,string):void Test seam: starts the background program. */
    public static $starter = null;
    /** @var ?callable(array<string,mixed>):array{answer?:string,error?:string} Test seam: asks the agent. */
    public static $asker = null;
    /** @var ?callable(array<string,mixed>,string):array<string,mixed> Test seam: gives the /btw command to Claude Code. */
    public static $sender = null;
    /** @var ?callable(array<string,mixed>):string Test seam: the conversation file of Claude Code. */
    public static $fileOf = null;
    /** @var ?callable():int */
    public static $clock = null;

    /** The words after /btw (or /side), or null when the text is no side question. An empty string: the command alone. */
    public static function question(string $text): ?string
    {
        $text = (string)preg_replace('/^[\s\p{Z}\p{Cf}\p{Cc}]+/u', '', $text);
        return preg_match('~^/(?:btw|side)(?:\s+(.*))?$~isuD', $text, $m) === 1 ? trim($m[1] ?? '') : null;
    }

    public static function supports(string $agentId): bool
    {
        return in_array($agentId, self::AGENTS, true);
    }

    /**
     * Save the question and start its answer.
     *
     * @param array<string,mixed> $binding a checked binding (workspaceId, agent, workspacePath, conversationId, bindingRevision, runtimeEpoch)
     * @return array<string,mixed>
     */
    public static function ask(array $binding, string $question, string $requestId): array
    {
        $ws = (string)($binding['workspaceId'] ?? '');
        $agent = (string)($binding['agent'] ?? '');
        $refuse = static fn(string $message): array => ['status' => 'error', 'message' => $message];
        if (!ChatEventLog::validWorkspaceId($ws) || (string)($binding['conversationId'] ?? '') === '') return $refuse('Refresh the chat, then send the question again.');
        if (!self::supports($agent)) return $refuse('This agent has no side questions. Send the question as a normal message.');
        if ($question === '') return $refuse('Write your question after /btw, for example: /btw how far are you?');
        if (mb_strlen($question) > self::MAX_QUESTION) return $refuse('The question is too long. Use at most ' . self::MAX_QUESTION . ' characters.');
        if (QuotaHoldService::refusal($ws, $agent) !== null) return $refuse('The agent is at its usage limit. Ask again when the limit has reset.');
        // Claude Code takes the question in its terminal, and only the request of the person may send there. The program then waits for the answer.
        $from = 0;
        if ($agent === 'claude-code') {
            $file = self::claudeFile($binding);
            if ($file === '' || !is_file($file)) return $refuse('The conversation has no saved text yet. Send a first message, then ask again.');
            clearstatcache(true, $file);
            $from = (int)filesize($file);
        }
        $id = hash('sha256', $ws . '|' . $requestId);
        $id = substr($id, 0, 32);
        $why = '';
        $new = false;
        $row = self::update($ws, static function (array $rows) use ($id, $binding, $question, $from, &$why, &$new): array {
            foreach ($rows as $r) {
                if ($r['id'] === $id) return $rows;   // the same send again
                if ($r['state'] === 'asking') $why = 'The agent still answers your last side question.';
            }
            if ($why !== '') return $rows;
            $new = true;
            $rows[] = ['id' => $id, 'from' => $from, 'conversation' => (string)$binding['conversationId'], 'agent' => (string)$binding['agent'], 'question' => $question, 'answer' => '', 'error' => '',
                'state' => 'asking', 'askedAt' => self::now(), 'answeredAt' => 0,
                'binding' => array_intersect_key($binding, array_flip(['workspaceId', 'agent', 'workspacePath', 'conversationId', 'bindingRevision', 'runtimeEpoch']))];
            return array_slice($rows, -self::MAX_ROWS);
        }, $id);
        if ($why !== '') return $refuse($why);
        if ($row === null) return $refuse('The question could not be saved. Try again in a moment.');
        if ($new && $agent === 'claude-code') {
            $sent = self::sendToClaude($binding, self::oneLine($question), $id);
            if (($sent['status'] ?? '') !== 'ok') {
                self::update($ws, static fn(array $rows): array => array_values(array_filter($rows, static fn(array $r): bool => $r['id'] !== $id)));
                return $refuse((string)($sent['message'] ?? '') ?: 'The question was not sent. Try again in a moment.');
            }
        }
        if ($new) self::start($ws, $id);
        return ['status' => 'ok', 'side' => self::shown($row)];
    }

    /** @return list<array<string,mixed>> the side questions of one conversation, oldest first */
    public static function rows(string $ws, string $conversation): array
    {
        if ($conversation === '') return [];
        $out = [];
        foreach (self::load($ws) as $row) if ($row['conversation'] === $conversation) $out[] = self::shown($row);
        return $out;
    }

    /** The background program: ask the agent and save the answer. */
    public static function run(string $ws, string $id): void
    {
        $row = null;
        foreach (self::load($ws) as $r) if ($r['id'] === $id && $r['state'] === 'asking') $row = $r;
        if ($row === null) return;
        try {
            $result = self::$asker !== null ? (self::$asker)($row) : match ($row['agent']) {
                'opencode2' => self::askOpencode2($row),
                'codex-cli' => self::askCodex($row),
                default => self::askClaude($row),
            };
        } catch (\Throwable $e) {
            $result = [];
        }
        $answer = trim((string)($result['answer'] ?? ''));
        $error = $answer !== '' ? '' : ((string)($result['error'] ?? '') ?: 'The agent gave no answer. Ask again, or ask in the terminal.');
        self::update($ws, static function (array $rows) use ($id, $answer, $error): array {
            foreach ($rows as &$r) {
                if ($r['id'] !== $id) continue;
                $r['answer'] = mb_strcut($answer, 0, self::MAX_ANSWER, 'UTF-8');
                $r['error'] = $error;
                $r['state'] = $answer !== '' ? 'done' : 'failed';
                $r['answeredAt'] = self::now();
            }
            return $rows;
        });
    }

    /** @param array<string,mixed> $row @return array{answer?:string,error?:string} */
    private static function askOpencode2(array $row): array
    {
        $server = Opencode2ServerClient::find((string)$row['binding']['workspaceId']);
        if ($server === null) return ['error' => 'OpenCode 2 is not running in this workspace. Start it, then ask again.'];
        $r = Opencode2ServerClient::post($server, '/api/session/' . rawurlencode((string)$row['conversation']) . '/generate', ['prompt' => self::RULE . $row['question']], self::LIMIT_SECONDS);
        if ($r !== null && $r['status'] === 404) return ['error' => 'This version of OpenCode 2 has no side questions. Update it in the Agent Store.'];
        $text = $r !== null && $r['status'] >= 200 && $r['status'] < 300 ? ($r['json']['data']['text'] ?? null) : null;
        return is_string($text) ? ['answer' => $text] : [];
    }

    /** @param array<string,mixed> $row @return array{answer?:string,error?:string} */
    private static function askCodex(array $row): array
    {
        $at = CodexChatChannel::endpointFor((string)$row['binding']['workspaceId'], (string)($row['binding']['workspacePath'] ?? ''));
        if (($at['status'] ?? '') !== 'ok') return ['error' => 'Codex is not running in this workspace. Start it, then ask again.'];
        $client = new CodexAppServerClient(null, null, 10.0);
        if (!$client->open((string)$at['socket'])) return [];
        try {
            $client->extend((float)self::LIMIT_SECONDS);
            // A copy of the conversation in memory. It can read files and nothing else, and it asks for no permission.
            $fork = $client->request('thread/fork', ['threadId' => (string)$row['conversation'], 'ephemeral' => true, 'sandbox' => 'read-only', 'approvalPolicy' => 'never', 'excludeTurns' => true]);
            $thread = (string)($fork['result']['thread']['id'] ?? '');
            if (empty($fork['ok']) || $thread === '' || $thread === (string)$row['conversation']) return ['error' => 'This version of Codex gave no side conversation. Ask in the terminal with /side.'];
            $turn = $client->request('turn/start', ['threadId' => $thread, 'input' => [['type' => 'text', 'text' => self::RULE . $row['question'], 'text_elements' => []]],
                'approvalPolicy' => 'never', 'sandboxPolicy' => ['type' => 'readOnly']]);
            if (empty($turn['ok'])) return [];
            $answer = '';
            $client->listen(static function (string $method, array $params) use ($thread, &$answer): bool {
                if ((string)($params['threadId'] ?? '') !== $thread) return false;
                if ($method === 'item/completed' && ($params['item']['type'] ?? '') === 'agentMessage') $answer = (string)($params['item']['text'] ?? '');
                return $method === 'turn/completed';
            });
            return ['answer' => $answer];
        } finally {
            $client->close();
        }
    }

    /** @param array<string,mixed> $row @return array{answer?:string,error?:string} */
    private static function askClaude(array $row): array
    {
        $b = $row['binding'];
        $ws = (string)$b['workspaceId'];
        $file = self::claudeFile($b);
        if ($file === '') return [];
        $question = self::oneLine((string)$row['question']);
        $until = time() + self::LIMIT_SECONDS;
        while (time() < $until) {
            usleep(700000);
            $answer = self::claudeAnswer($file, (int)($row['from'] ?? 0), $question);
            if ($answer !== null) {
                TmuxService::leaveSideWindow('claude-code', $ws);
                return ['answer' => $answer];
            }
        }
        return [];
    }

    /** @param array<string,mixed> $b */
    private static function claudeFile(array $b): string
    {
        return self::$fileOf !== null ? (string)(self::$fileOf)($b) : (string)ClaudeChatChannel::conversationFile($b);
    }

    /** One line: a line break would end the command. */
    private static function oneLine(string $question): string
    {
        return trim((string)preg_replace('/\s+/u', ' ', $question));
    }

    /** @param array<string,mixed> $b @return array<string,mixed> */
    private static function sendToClaude(array $b, string $question, string $id): array
    {
        if (self::$sender !== null) return (self::$sender)($b, '/btw ' . $question);
        $ws = (string)$b['workspaceId'];
        return (new PersonPromptQueueService())->submitCommand($ws, $ws, 'side' . substr($id, 0, 24), '/btw ' . $question, (string)$b['conversationId'], (int)($b['bindingRevision'] ?? 0), (int)($b['runtimeEpoch'] ?? 0));
    }

    /** The answer to this question in the part of the conversation file after $from, or null. */
    public static function claudeAnswer(string $file, int $from, string $question): ?string
    {
        clearstatcache(true, $file);
        $h = @fopen($file, 'rb');
        if (!is_resource($h)) return null;
        fseek($h, $from);
        $found = null;
        while (($line = fgets($h)) !== false) {
            if (!str_contains($line, '"cc-plugin-btw"')) continue;
            $row = json_decode($line, true);
            $data = is_array($row) ? ($row['pluginRow']['data'] ?? null) : null;
            foreach (is_array($data) && is_array($data['value'] ?? null) ? $data['value'] : [] as $pair) {
                if (is_array($pair) && trim((string)preg_replace('/\s+/u', ' ', (string)($pair['question'] ?? ''))) === $question && trim((string)($pair['answer'] ?? '')) !== '') $found = (string)$pair['answer'];
            }
        }
        fclose($h);
        return $found;
    }

    /** @param array<string,mixed> $row @return array<string,mixed> */
    private static function shown(array $row): array
    {
        return ['id' => $row['id'], 'question' => ChatToolSummary::mask((string)$row['question']), 'answer' => ChatToolSummary::mask((string)$row['answer']), 'error' => (string)$row['error'],
            'state' => $row['state'], 'askedAt' => (int)$row['askedAt'], 'answeredAt' => (int)$row['answeredAt']];
    }

    private static function start(string $ws, string $id): void
    {
        if (self::$starter !== null) { (self::$starter)($ws, $id); return; }
        aicli_exec_bg('env -u AICLI_SESSION_ID /usr/bin/php ' . escapeshellarg(dirname(__DIR__, 2) . '/scripts/chat-side-question.php') . ' ' . escapeshellarg($ws) . ' ' . escapeshellarg($id) . ' >/dev/null 2>&1');
    }

    private static function now(): int
    {
        return self::$clock !== null ? (int)(self::$clock)() : time();
    }

    private static function file(string $ws): string
    {
        return rtrim(ConfigService::getUserStatePath(), '/') . '/chat-side/' . $ws . '.json';
    }

    /** @return list<array<string,mixed>> a question whose program died counts as failed */
    private static function load(string $ws): array
    {
        if (!ChatEventLog::validWorkspaceId($ws)) return [];
        $data = json_decode((string)@file_get_contents(self::file($ws)), true);
        $out = [];
        foreach (is_array($data) ? $data : [] as $row) {
            if (!is_array($row) || !is_string($row['id'] ?? null) || !isset($row['conversation'], $row['question'], $row['state'], $row['askedAt'], $row['binding'])) continue;
            if ($row['state'] === 'asking' && self::now() - (int)$row['askedAt'] > self::LIMIT_SECONDS + 60) {
                $row['state'] = 'failed';
                $row['error'] = 'The agent gave no answer in time. Ask again, or ask in the terminal.';
            }
            $out[] = $row + ['answer' => '', 'error' => '', 'answeredAt' => 0, 'agent' => ''];
        }
        return $out;
    }

    /**
     * Change the rows under a lock.
     *
     * @param callable(list<array<string,mixed>>):list<array<string,mixed>> $change
     * @return ?array<string,mixed> the row $id after the change
     */
    private static function update(string $ws, callable $change, string $id = ''): ?array
    {
        $file = self::file($ws);
        if (!is_dir(dirname($file)) && !@mkdir(dirname($file), 0700, true) && !is_dir(dirname($file))) return null;
        $busy = false;
        return FileLock::run($file . '.lock', 3.0, static function () use ($ws, $file, $change, $id): ?array {
            $rows = $change(self::load($ws));
            if (!AtomicWriteService::write($file, (string)json_encode($rows, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE), 0600)) return null;
            foreach ($rows as $row) if ($row['id'] === $id) return $row;
            return null;
        }, $busy);
    }
}
