<?php
/**
 * <module_context>
 *     <name>DrizzleConversationReader</name>
 *     <description>Reads the saved conversation of Kilo Code and OpenCode for the chat page. Both keep it in the same three SQLite tables:
 *     `session`, `message` and `part`, with JSON in `data`. Spec: docs/specs/WEB_CHAT_MORE_AGENTS.md (#1543).</description>
 *     <dependencies>ChatToolSummary (the grey line of a tool), SQLite3.</dependencies>
 *     <constraints>Opens a database read only and changes nothing. Gives plain rows only: WebChatService checks the binding, masks, limits and
 *     answers. A conversation of another folder, and the conversation of a sub-agent, is refused.</constraints>
 * </module_context>
 */

namespace AICliAgents\Services;

final class DrizzleConversationReader
{
    /** Agent => the paths of its databases below the home (a glob is allowed). */
    public const DATABASES = [
        'kilocode' => ['.local/share/kilo/kilo.db'],
        'opencode' => ['.local/share/opencode/opencode.db', '.local/share/aicli-opencode/ws-*/opencode/opencode.db'],
    ];
    /** One read looks at no more message rows than this. */
    public const MAX_ROWS = 400;
    private const BUSY_MS = 500;
    private const MAX_PARTS = 400;

    public static function supports(string $agentId): bool
    {
        return isset(self::DATABASES[$agentId]);
    }

    /**
     * One page of a conversation. The cursor is ['after' => key] for the rows after a key, ['before' => key] for older ones, or null for the
     * newest page. A key is "<time>:<message id>".
     *
     * @param list<string> $folders the accepted forms of the workspace folder
     * @param ?array{after?:string,before?:string} $cursor
     * @return array{state:string,messages?:list<array<string,mixed>>,rows?:list<array<string,mixed>>,last?:string,first?:string,older?:bool}
     *         state: ok | missing (no such conversation) | changed (another folder, or a sub-agent) | busy
     */
    public static function page(string $home, string $agentId, string $sessionId, array $folders, string $workspacePath, ?array $cursor, int $limit, int $maxBytes): array
    {
        return self::withSession($home, $agentId, $sessionId, $folders, static fn(\SQLite3 $db): array =>
            self::readPage($db, $sessionId, $workspacePath, $cursor, max(1, $limit), $maxBytes));
    }

    /**
     * The saved data of one part of this conversation, for the details of a grey line. Null: gone, or not of this conversation.
     *
     * @param list<string> $folders
     * @return ?array<string,mixed>
     */
    public static function part(string $home, string $agentId, string $sessionId, array $folders, string $partId): ?array
    {
        $answer = self::withSession($home, $agentId, $sessionId, $folders, static function (\SQLite3 $db) use ($sessionId, $partId): array {
            $row = self::one($db, 'SELECT data FROM part WHERE id = :p AND session_id = :s', [':p' => $partId, ':s' => $sessionId]);
            $data = $row === null ? null : json_decode((string)$row['data'], true);
            return ['state' => 'ok', 'data' => is_array($data) ? $data : null];
        });
        return is_array($answer['data'] ?? null) ? $answer['data'] : null;
    }

    /**
     * Run $read on the database that holds this conversation, after the check of its folder.
     *
     * @param list<string> $folders
     * @param callable(\SQLite3):array<string,mixed> $read
     * @return array<string,mixed>
     */
    private static function withSession(string $home, string $agentId, string $sessionId, array $folders, callable $read): array
    {
        if (!self::supports($agentId) || $sessionId === '' || !class_exists('SQLite3')) return ['state' => 'missing'];
        $state = 'missing';
        foreach (self::databasePaths($home, $agentId) as $path) {
            try {
                $db = new \SQLite3($path, SQLITE3_OPEN_READONLY);
            } catch (\Throwable) {
                continue;
            }
            try {
                $db->enableExceptions(true);
                $db->busyTimeout(self::BUSY_MS);
                $row = self::one($db, 'SELECT directory, parent_id FROM session WHERE id = :id', [':id' => $sessionId]);
                if ($row === null) continue;
                $directory = rtrim((string)($row['directory'] ?? ''), '/');
                if ((string)($row['parent_id'] ?? '') !== '' || !in_array($directory, array_map(static fn(string $f): string => rtrim($f, '/'), $folders), true)) {
                    $state = 'changed';
                    continue;
                }
                return $read($db);
            } catch (\Throwable) {
                $state = 'busy';   // locked, or a form of the tables that this reader does not know
            } finally {
                $db->close();
            }
        }
        return ['state' => $state];
    }

    /** The databases that exist, below the real home and with no link on the way. @return list<string> */
    private static function databasePaths(string $home, string $agentId): array
    {
        $homeReal = realpath($home);
        if ($homeReal === false) return [];
        $out = [];
        foreach (self::DATABASES[$agentId] ?? [] as $relative) {
            foreach (glob($homeReal . '/' . $relative) ?: [] as $path) {
                if (is_file($path) && realpath($path) === $path) $out[] = $path;
            }
        }
        return $out;
    }

    /** @param ?array{after?:string,before?:string} $cursor @return array<string,mixed> */
    private static function readPage(\SQLite3 $db, string $sessionId, string $workspacePath, ?array $cursor, int $limit, int $maxBytes): array
    {
        $forward = isset($cursor['after']);
        [$time, $id] = self::splitKey((string)($cursor['after'] ?? $cursor['before'] ?? ''));
        $where = $cursor === null ? '' : ($forward
            ? ' AND (time_created > :t OR (time_created = :t AND id > :m))'
            : ' AND (time_created < :t OR (time_created = :t AND id < :m))');
        $order = $forward ? 'ASC' : 'DESC';
        $statement = $db->prepare("SELECT id, time_created, data FROM message WHERE session_id = :s$where ORDER BY time_created $order, id $order LIMIT " . (self::MAX_ROWS + 1));
        $statement->bindValue(':s', $sessionId, SQLITE3_TEXT);
        if ($cursor !== null) {
            $statement->bindValue(':t', $time, SQLITE3_INTEGER);
            $statement->bindValue(':m', $id, SQLITE3_TEXT);
        }
        $result = $statement->execute();
        $entries = [];
        $shown = $bytes = $scanned = 0;
        $more = false;
        while (is_array($row = $result->fetchArray(SQLITE3_ASSOC))) {
            if ($scanned >= self::MAX_ROWS) { $more = true; break; }
            $data = json_decode((string)$row['data'], true);
            $data = is_array($data) ? $data : [];
            // A reply that is still being written comes with its end. A later message shows that it was stopped and left.
            if (self::isUnfinished($data) && ($forward ? !self::hasLater($db, $sessionId, $row) : $entries === [] && $cursor === null)) {
                if ($forward) break;
                continue;
            }
            $entry = self::entry($db, $row, $data, $workspacePath);
            $size = $entry['message'] === null ? 0 : strlen($entry['message']['text']);
            if ($entry['message'] !== null && $entries !== [] && ($shown >= $limit || $bytes + $size > $maxBytes)) { $more = true; break; }
            $scanned++;
            $bytes += $size;
            if ($entry['message'] !== null) $shown++;
            $entries[] = $entry;
        }
        if (!$forward) $entries = array_reverse($entries);
        $messages = $tools = [];
        foreach ($entries as $position => $entry) {
            if ($entry['message'] !== null) $messages[] = $entry['message'] + ['_seq' => $position];
            foreach ($entry['tools'] as $tool) $tools[] = $tool + ['_seq' => $position, '_pos' => $position];
        }
        $first = $entries === [] ? null : $entries[0]['key'];
        $last = $entries === [] ? null : $entries[count($entries) - 1]['key'];
        return ['state' => 'ok', 'messages' => $messages, 'rows' => $tools, 'older' => !$forward && $more]
            + ($first !== null ? ['first' => $first, 'last' => $last] : []);
    }

    /**
     * One message row with its parts: the message of the chat (or null when it has no words) and the grey lines of its work.
     *
     * @param array<string,mixed> $row
     * @param array<string,mixed> $data
     * @return array{key:string,message:?array<string,mixed>,tools:list<array<string,mixed>>}
     */
    private static function entry(\SQLite3 $db, array $row, array $data, string $workspacePath): array
    {
        $id = (string)$row['id'];
        $time = (int)$row['time_created'];
        $role = (string)($data['role'] ?? '');
        $words = $tools = [];
        $attached = false;
        $statement = $db->prepare('SELECT id, time_created, data FROM part WHERE message_id = :m ORDER BY time_created, id LIMIT ' . self::MAX_PARTS);
        $statement->bindValue(':m', $id, SQLITE3_TEXT);
        $parts = $statement->execute();
        while (is_array($partRow = $parts->fetchArray(SQLITE3_ASSOC))) {
            $part = json_decode((string)$partRow['data'], true);
            if (!is_array($part)) continue;
            $partId = (string)$partRow['id'];
            switch ((string)($part['type'] ?? '')) {
                case 'text':
                    $text = is_string($part['text'] ?? null) ? trim($part['text']) : '';
                    if ($text !== '' && empty($part['synthetic']) && empty($part['ignored'])) $words[] = $text;
                    break;
                case 'reasoning':
                    if (trim((string)($part['text'] ?? '')) === '') break;
                    $start = (int)($part['time']['start'] ?? 0);
                    $end = (int)($part['time']['end'] ?? 0);
                    $duration = $start > 0 && $end >= $start ? $end - $start : null;
                    $seconds = $duration === null ? 0 : (int)round($duration / 1000);
                    $tools[] = ['kind' => 'tool', 'id' => 'drz:' . $partId, 'tool' => 'thought', 'title' => $seconds > 0 ? "Thought for $seconds s" : 'Thought', 'state' => 'done',
                        'detailId' => 'drz:' . $partId, 'time' => (int)$partRow['time_created'], 'durationMs' => $duration, '_own' => $words !== []];
                    break;
                case 'tool':
                    $tool = ChatToolSummary::opencode2Part($part, 'drz:' . $partId, $workspacePath);
                    if ($tool === null) break;
                    $tools[] = ['after' => null, 'detailId' => 'drz:' . $partId, 'time' => (int)$partRow['time_created'], '_own' => $words !== []] + $tool;
                    break;
                case 'file':
                    $attached = true;
                    break;
                default:   // step-start, step-finish, patch, snapshot and types of later versions: nothing to show
                    break;
            }
        }
        $text = implode("\n", $words);
        $shownRole = $role === 'user' ? 'user' : 'assistant';
        if ($text === '' && $role === 'user' && $attached) $text = 'A file was attached (not shown here).';
        if ($text === '' && $role === 'assistant' && is_array($data['error'] ?? null) && ($data['error']['name'] ?? '') !== 'MessageAbortedError') {
            $shownRole = 'system';
            $cause = $data['error']['data']['message'] ?? '';
            $text = is_string($cause) && trim($cause) !== '' ? 'The reply ended with an error: ' . trim($cause) : 'The reply ended with an error.';
        }
        return [
            'key' => $time . ':' . $id,
            'message' => $text === '' || !in_array($role, ['user', 'assistant'], true) ? null : ['id' => 'drz-' . $id, 'role' => $shownRole, 'format' => 'text', 'text' => $text, 'timestamp' => $time],
            'tools' => $tools,
        ];
    }

    /** @param array<string,mixed> $data */
    private static function isUnfinished(array $data): bool
    {
        return ($data['role'] ?? '') === 'assistant' && empty($data['time']['completed']) && empty($data['error']) && empty($data['finish']);
    }

    /** @param array<string,mixed> $row */
    private static function hasLater(\SQLite3 $db, string $sessionId, array $row): bool
    {
        return self::one($db, 'SELECT 1 AS yes FROM message WHERE session_id = :s AND (time_created > :t OR (time_created = :t AND id > :m)) LIMIT 1',
            [':s' => $sessionId, ':t' => (int)$row['time_created'], ':m' => (string)$row['id']]) !== null;
    }

    /** @param array<string,int|string> $values @return ?array<string,mixed> */
    private static function one(\SQLite3 $db, string $sql, array $values): ?array
    {
        $statement = $db->prepare($sql);
        foreach ($values as $name => $value) $statement->bindValue($name, $value, is_int($value) ? SQLITE3_INTEGER : SQLITE3_TEXT);
        $row = $statement->execute()->fetchArray(SQLITE3_ASSOC);
        return is_array($row) ? $row : null;
    }

    /** True for a key that this reader made. A cursor of a browser is checked with this before it is used. */
    public static function isKey(mixed $key): bool
    {
        return is_string($key) && preg_match('/^\d{1,16}:[A-Za-z0-9_-]{1,80}$/D', $key) === 1;
    }

    /** @return array{0:int,1:string} */
    private static function splitKey(string $key): array
    {
        if (!self::isKey($key)) return [0, ''];
        [$time, $id] = explode(':', $key, 2);
        return [(int)$time, $id];
    }
}
