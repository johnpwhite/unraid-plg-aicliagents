<?php
/**
 * <module_context>
 *     <name>MuseConversationReader</name>
 *     <description>Reads the saved conversation of Muse Code for the chat page: one JSON line for each record in `session.jsonl`.
 *     Spec: docs/specs/WEB_CHAT_MORE_AGENTS.md (#1543).</description>
 *     <dependencies>ChatToolSummary (the grey line of a tool).</dependencies>
 *     <constraints>Opens the file read only. Reads from the end, and never the whole file: a real one has 41 MB. Gives the same rows as
 *     DrizzleConversationReader. A conversation of another folder, and one of a sub-agent, is refused.</constraints>
 * </module_context>
 */

namespace AICliAgents\Services;

final class MuseConversationReader
{
    private const ID = '/^[0-9A-Fa-f]{8}(?:-[0-9A-Fa-f]{4}){3}-[0-9A-Fa-f]{12}$/D';
    /** One read looks at no more bytes than this. The rest comes with "Load earlier". */
    public const MAX_SCAN = 12582912;
    private const CHUNK = 1048576;
    private const MAX_LINE = 4194304;
    private const HEAD = 262144;
    /** The words that a line of interest holds. All other lines are passed over before they are decoded. */
    private const WANTED = '/"(?:runtime\.user_intent\.accepted|assistant_message_committed|reasoning_summary_committed|assistant_tool_calls_committed|tool_batch\.effect\.terminal)"|"terminal":"failed"/';
    /** Muse tool => the name and the argument names that ChatToolSummary knows. */
    private const TOOLS = ['read_file' => 'read', 'edit_file' => 'edit', 'write_file' => 'write', 'write_todos' => 'todowrite', 'search' => 'grep',
        'web_fetch' => 'webfetch', 'web_search' => 'websearch', 'muse.edit' => 'edit'];

    public static function supports(string $agentId): bool { return $agentId === 'muse-code'; }

    /**
     * One page. The same contract as DrizzleConversationReader::page(). A key is "<first byte>:<byte after the last>" of a line.
     *
     * @param list<string> $folders
     * @param ?array{after?:string,before?:string} $cursor
     * @return array{state:string,messages?:list<array<string,mixed>>,rows?:list<array<string,mixed>>,last?:string,first?:string,older?:bool}
     */
    public static function page(string $home, string $agentId, string $sessionId, array $folders, string $workspacePath, ?array $cursor, int $limit, int $maxBytes): array
    {
        [$state, $file] = self::find($home, $agentId, $sessionId, $folders);
        if ($file === null) return ['state' => $state];
        $handle = @fopen($file, 'rb');
        if ($handle === false) return ['state' => 'busy'];
        try {
            $size = (int)(fstat($handle)['size'] ?? 0);
            if (isset($cursor['after'])) return self::forward($handle, self::position((string)$cursor['after'], 1), $size, $workspacePath, max(1, $limit), $maxBytes);
            $end = isset($cursor['before']) ? min($size, self::position((string)$cursor['before'], 0)) : $size;
            return self::backward($handle, $end, $cursor === null, $workspacePath, max(1, $limit), $maxBytes);
        } finally {
            fclose($handle);
        }
    }

    /**
     * The details of one grey line, in the form of a part of OpenCode. The id is "<first byte>-<place in the line>".
     *
     * @param list<string> $folders
     * @return ?array<string,mixed>
     */
    public static function part(string $home, string $agentId, string $sessionId, array $folders, string $partId): ?array
    {
        if (preg_match('/^(\d{1,12})-(\d{1,3})$/D', $partId, $m) !== 1) return null;
        [, $file] = self::find($home, $agentId, $sessionId, $folders);
        $handle = $file === null ? false : @fopen($file, 'rb');
        if ($handle === false) return null;
        try {
            $offset = (int)$m[1];
            if ($offset > 0 && (fseek($handle, $offset - 1) !== 0 || fgetc($handle) !== "\n")) return null;
            fseek($handle, $offset);
            $record = self::decode((string)fgets($handle, self::MAX_LINE));
            $event = $record['payload']['event'] ?? null;
            if (!is_array($event)) return null;
            $time = self::time($record);
            if (($event['kind'] ?? '') === 'reasoning_summary_committed') {
                return ['type' => 'reasoning', 'text' => (string)($event['text'] ?? ''), 'time' => ['start' => $time, 'end' => null]];
            }
            $call = ($event['kind'] ?? '') === 'assistant_tool_calls_committed' ? ($event['tool_calls'][(int)$m[2]] ?? null) : null;
            if (!is_array($call)) return null;
            $part = self::toolPart($call, $time, null);
            // The answer follows in the next records.
            $id = (string)($call['call_id'] ?? '');
            $read = 0;
            while ($id !== '' && $read < self::MAX_SCAN && ($line = fgets($handle, self::MAX_LINE)) !== false) {
                $read += strlen($line);
                if (strpos($line, $id) === false) continue;
                $next = self::decode($line);
                if (($next['payload_type'] ?? '') === 'tool_batch.effect.terminal' && ($next['payload']['record']['call_id'] ?? '') === $id) {
                    $part = self::toolPart($call, $time, self::end($next)) + $part;
                }
                foreach (($next['payload']['event']['kind'] ?? '') === 'tool_result_batch_committed' ? ($next['payload']['event']['results'] ?? []) : [] as $result) {
                    if (!in_array((string)($result['tool_call_id'] ?? ''), [$id, (string)($call['id'] ?? '')], true)) continue;
                    $part['state']['output'] = (string)($result['text'] ?? '');
                    return $part;
                }
            }
            return $part;
        } finally {
            fclose($handle);
        }
    }

    /** The log of this conversation, after the check of its folder. @param list<string> $folders @return array{0:string,1:?string} */
    private static function find(string $home, string $agentId, string $sessionId, array $folders): array
    {
        $homeReal = realpath($home);
        if (!self::supports($agentId) || $homeReal === false || preg_match(self::ID, $sessionId) !== 1) return ['missing', null];
        // The glob has one place for the id, so the log of a sub-agent (…/subagent/<id>/session.jsonl) never matches.
        foreach (glob($homeReal . '/.local/share/muse/sessions/[0-9]*/[0-9]*/[0-9]*/' . $sessionId . '/session.jsonl') ?: [] as $file) {
            if (!is_file($file) || realpath($file) !== $file) continue;
            $head = (string)@file_get_contents($file, false, null, 0, self::HEAD);
            $wanted = array_map(static fn(string $f): string => rtrim($f, '/'), $folders);
            if (preg_match_all('/"workspace_root\\\\*"\s*:\s*\\\\*"([^"\\\\]+)/', $head, $m)) {
                foreach ($m[1] as $root) if (in_array(rtrim($root, '/'), $wanted, true)) return ['ok', $file];
            }
            return ['changed', null];
        }
        return ['missing', null];
    }

    /** @param resource $handle @return array<string,mixed> */
    private static function backward($handle, int $end, bool $newest, string $workspacePath, int $limit, int $maxBytes): array
    {
        $entries = $ends = [];
        $shown = $bytes = $scanned = 0;
        $position = $end;
        $tail = '';          // the first, still incomplete line of the chunks that were read
        $more = false;
        while ($position > 0 && !$more) {
            if ($scanned >= self::MAX_SCAN) { $more = true; break; }
            $take = min(self::CHUNK, $position);
            fseek($handle, $position - $take);
            $chunk = (string)stream_get_contents($handle, $take);
            if (strlen($chunk) !== $take) break;
            $position -= $take;
            $scanned += $take;
            $data = $chunk . $tail;
            $cut = $position === 0 ? 0 : strpos($data, "\n");
            if ($cut === false) { $tail = strlen($data) > self::MAX_LINE ? '' : $data; continue; }
            $start = $position === 0 ? 0 : $cut + 1;
            $tail = substr($data, 0, $start);
            $lines = [];
            foreach (explode("\n", substr($data, $start)) as $line) {
                $lines[] = [$position + $start, $line];
                $start += strlen($line) + 1;
            }
            foreach (array_reverse($lines) as [$offset, $line]) {
                if ($line === '' || preg_match(self::WANTED, $line) !== 1) continue;
                $entry = self::entry(self::decode($line), $offset, strlen($line), $workspacePath, $ends, $newest && $entries === []);
                if ($entry === null) continue;
                $size = $entry['message'] === null ? 0 : strlen($entry['message']['text']);
                if ($entry['message'] !== null && $entries !== [] && ($shown >= $limit || $bytes + $size > $maxBytes)) { $more = true; break; }
                $bytes += $size;
                if ($entry['message'] !== null) $shown++;
                $entries[] = $entry;
            }
        }
        // A page that starts in the middle of the work of a turn is fine: "Load earlier" gives the rest.
        return self::answer(array_reverse($entries), $more, $newest ? null : $end);
    }

    /** @param resource $handle @return array<string,mixed> */
    private static function forward($handle, int $from, int $size, string $workspacePath, int $limit, int $maxBytes): array
    {
        $entries = [];
        if ($from >= $size) return self::answer([], false, null);
        fseek($handle, $from);
        $data = (string)stream_get_contents($handle, min(self::MAX_SCAN, $size - $from));
        $last = strrpos($data, "\n");
        if ($last === false) return self::answer([], false, null);
        $data = substr($data, 0, $last);
        $ends = [];
        $lines = [];
        $offset = $from;
        foreach (explode("\n", $data) as $line) {
            if ($line !== '' && preg_match(self::WANTED, $line) === 1) {
                $record = self::decode($line);
                if (($record['payload_type'] ?? '') === 'tool_batch.effect.terminal') $ends[(string)($record['payload']['record']['call_id'] ?? '')] = self::end($record);
                else $lines[] = [$offset, strlen($line), $record];
            }
            $offset += strlen($line) + 1;
        }
        $shown = $bytes = 0;
        foreach ($lines as $i => [$start, $length, $record]) {
            // A tool that still runs comes with its end. Muse goes on only after its tools, so a later line shows that it is over: real logs
            // hold calls without an end.
            if ($i === count($lines) - 1 && self::runs($record, $ends)) break;
            $entry = self::entry($record, $start, $length, $workspacePath, $ends, false);
            if ($entry === null) continue;
            $length = $entry['message'] === null ? 0 : strlen($entry['message']['text']);
            if ($entry['message'] !== null && $entries !== [] && ($shown >= $limit || $bytes + $length > $maxBytes)) break;
            $bytes += $length;
            if ($entry['message'] !== null) $shown++;
            $entries[] = $entry;
        }
        return self::answer($entries, false, null);
    }

    /** @param array<string,mixed> $record @param array<string,array{state:string,time:int}> $ends */
    private static function runs(array $record, array $ends): bool
    {
        foreach (($record['payload']['event']['kind'] ?? '') === 'assistant_tool_calls_committed' ? ($record['payload']['event']['tool_calls'] ?? []) : [] as $call) {
            if (is_array($call) && !isset($ends[(string)($call['call_id'] ?? '')])) return true;
        }
        return false;
    }

    /** @param list<array<string,mixed>> $entries oldest first @return array<string,mixed> */
    private static function answer(array $entries, bool $older, ?int $end): array
    {
        $messages = $rows = [];
        foreach ($entries as $place => $entry) {
            if ($entry['message'] !== null) $messages[] = $entry['message'] + ['_seq' => $place];
            foreach ($entry['tools'] as $tool) $rows[] = $tool + ['_seq' => $place, '_pos' => $place];
        }
        return ['state' => 'ok', 'messages' => $messages, 'rows' => $rows, 'older' => $older]
            + ($entries === [] ? [] : ['first' => $entries[0]['key'], 'last' => $entries[count($entries) - 1]['key']]);
    }

    /**
     * One line: a message, the grey lines of its tools, or a thought. Null: nothing to show, or a tool that still runs at the end of the log.
     *
     * @param array<string,mixed> $record
     * @param array<string,array{state:string,time:int}> $ends call id => its end. Backward reading meets the end first and puts it here.
     * @return ?array{key:string,message:?array<string,mixed>,tools:list<array<string,mixed>>}
     */
    private static function entry(array $record, int $offset, int $length, string $workspacePath, array &$ends, bool $atEnd): ?array
    {
        $payload = is_array($record['payload'] ?? null) ? $record['payload'] : [];
        $event = is_array($payload['event'] ?? null) ? $payload['event'] : [];
        $time = self::time($record);
        $key = $offset . ':' . ($offset + $length + 1);
        $message = static fn(string $role, string $text): array => ['key' => $key, 'tools' => [],
            'message' => ['id' => 'mus-' . $offset, 'role' => $role, 'format' => 'text', 'text' => $text, 'timestamp' => $time]];
        switch ((string)($record['payload_type'] ?? '')) {
            case 'tool_batch.effect.terminal':
                $ends[(string)($payload['record']['call_id'] ?? '')] = self::end($record);
                return null;
            case 'runtime.user_intent.accepted':
                $words = [];
                foreach ((array)($payload['refill_blocks'] ?? []) as $block) if (is_array($block) && is_string($block['text'] ?? null)) $words[] = trim($block['text']);
                $text = trim(implode("\n", array_filter($words, static fn(string $w): bool => $w !== '')));
                return $text === '' ? null : $message('user', $text);
        }
        $text = is_string($event['text'] ?? null) ? trim($event['text']) : '';
        switch ((string)($event['kind'] ?? '')) {
            case 'assistant_message_committed':
                return $text === '' ? null : $message('assistant', $text);
            case 'terminal':
                if (($event['terminal'] ?? '') !== 'failed') return null;
                $cause = is_string($event['reason'] ?? null) ? trim((string)preg_replace('/ ?\[request_id=[^\]]*\]/', '', $event['reason'])) : '';
                return $message('system', 'The reply ended with an error' . ($cause === '' ? '.' : ': ' . $cause));
            case 'reasoning_summary_committed':
                if ($text === '') return null;
                $id = 'mus:' . $offset . '-0';
                return ['key' => $key, 'message' => null, 'tools' => [['kind' => 'tool', 'id' => $id, 'tool' => 'thought', 'title' => 'Thought', 'state' => 'done',
                    'detailId' => $id, 'time' => $time, 'durationMs' => null, '_own' => false]]];
            case 'assistant_tool_calls_committed':
                if ($atEnd && self::runs($record, $ends)) return null;
                $tools = [];
                foreach (array_values((array)($event['tool_calls'] ?? [])) as $place => $call) {
                    if (!is_array($call)) continue;
                    $id = 'mus:' . $offset . '-' . $place;
                    $row = ChatToolSummary::opencode2Part(self::toolPart($call, $time, $ends[(string)($call['call_id'] ?? '')] ?? null), $id, $workspacePath);
                    if ($row !== null) $tools[] = ['after' => null, 'detailId' => $id, 'time' => $time, '_own' => false] + $row;
                }
                return $tools === [] ? null : ['key' => $key, 'message' => null, 'tools' => $tools];
        }
        return null;
    }

    /**
     * A tool call of Muse in the form of an OpenCode part.
     *
     * @param array<string,mixed> $call
     * @param ?array{state:string,time:int} $end
     * @return array<string,mixed>
     */
    private static function toolPart(array $call, int $time, ?array $end): array
    {
        $input = json_decode((string)($call['args'] ?? ''), true);
        $input = is_array($input) ? $input : [];
        if (isset($input['find'])) $input['oldString'] = $input['find'];
        if (isset($input['replace'])) $input['newString'] = $input['replace'];
        $name = (string)($call['name'] ?? '');
        $times = ['created' => $time, 'completed' => $end['time'] ?? null];
        return ['type' => 'tool', 'tool' => self::TOOLS[$name] ?? $name, 'time' => $times,
            // A call without an end that is not the newest one was left. Only then this state shows.
            'state' => ['status' => $end['state'] ?? 'completed', 'input' => $input, 'time' => ['start' => $time, 'end' => $end['time'] ?? null]]];
    }

    /** @param array<string,mixed> $record @return array{state:string,time:int} */
    private static function end(array $record): array
    {
        $outcome = $record['payload']['record']['outcome'] ?? [];
        $kinds = [(string)($outcome['kind'] ?? ''), (string)($outcome['task_completion']['terminal']['kind'] ?? '')];
        return ['state' => array_intersect($kinds, ['failed', 'aborted', 'cancelled']) === [] ? 'completed' : 'error', 'time' => self::time($record)];
    }

    /** recorded_at has microseconds; the chat uses milliseconds. @param array<string,mixed> $record */
    private static function time(array $record): int
    {
        return intdiv((int)($record['recorded_at'] ?? 0), 1000);
    }

    /** @return array<string,mixed> */
    private static function decode(string $line): array
    {
        $record = json_decode($line, true);
        return is_array($record) ? $record : [];
    }

    private static function position(string $key, int $place): int
    {
        return preg_match('/^(\d{1,16}):(\d{1,16})$/D', $key, $m) === 1 ? (int)$m[$place + 1] : 0;
    }
}
