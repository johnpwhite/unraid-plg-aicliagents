<?php
/**
 * <module_context>
 *     <name>AgentNoticeReader</name>
 *     <description>Tells a notice that the plugin typed from a message of the person, for the chat page and for the line above the terminal
 *     (docs/specs/READABLE_AGENT_NOTICES.md, "How the chat page recognises a notice", package 3).
 *     decorate() takes one page of chat messages and changes the role of each user message that the record of typed notices (AgentNoticeLog)
 *     names. A message that matches no record, and is older than the first record, is checked against the old fixed texts (AgentNoticeTemplates).
 *     A notice keeps its id and its exact typed text and gets a `notice` field with a plain line, a subject and the Relay messages it names.
 *     lineFor() builds the same line for the browser, from the ids of the event `agent_notice`.</description>
 *     <dependencies>AgentNoticeLog (the record), AgentNoticeTemplates (old texts), AgentRelayService (read-only: directMessageRecord, baseDir),
 *     WorkspaceScreenService (mask), PersonPromptQueueService (the folder of the queue of sent messages of the person), RelayPeerStore (server names).</dependencies>
 *     <constraints>A message of a person is never hidden or changed when in doubt: a message with a picture, a message that the chat queue sent, a text that
 *     matches no record and no old template, and a text that only quotes a notice all stay as they are. The exact typed text always stays in `text`
 *     (masked the same way as every other text of the page). The words of a sender are the first non-empty line of the stored message, free of control and
 *     direction characters, masked, at most 100 characters, plain text. The reader opens a Relay message only by the ids of a record and only when the
 *     recipient of the message is this workspace. It never marks anything as read: it does not call inboxMessage(). It writes nothing.</constraints>
 * </module_context>
 */

namespace AICliAgents\Services;

final class AgentNoticeReader
{
    /** A record is matched when it is at most this many seconds before the message. */
    public const WINDOW = 86400;
    /** Equal records that are at most this many seconds apart arrived together: the oldest one belongs to the first message. */
    public const TOGETHER = 60;
    /** ... and at most this many seconds after it. */
    public const AHEAD = 5;
    /** A planned message with no tag of its own matches a record that is at most this many seconds before it (the plugin typed it just now). */
    public const PLANNED_WINDOW = 120;
    /** The most line ends that are tried as the end of a notice. */
    public const MAX_CUTS = 50;
    /** lineFor() adds announced rows that are at most this many seconds old (a row that the event limit held back). */
    public const RECENT = 120;
    /** The most Relay messages that go out for one notice. */
    public const MAX_MESSAGES = 20;
    /** The most message text that goes out for one page, in bytes. */
    public const MAX_PAGE_BYTES = 32768;
    /** The longest line, subject or sender text, in characters. */
    public const LINE_MAX = 100;
    /** An old notice shows a subject only when its message came in this many seconds before the notice. */
    public const OLD_SUBJECT_WINDOW = 600;
    /** The most inbox files that are read to find an old message. */
    private const INBOX_SCAN = 400;
    private const GONE = 'The message is no longer kept.';
    /** Kinds whose text the terminal shows itself, so the subject stays empty on the line above the terminal. */
    private const NO_TERMINAL_SUBJECT = ['planned_person', 'planned_agent', 'parent_text', 'agent_text', 'script_text'];
    /** Kinds that show the first line of the typed words as the subject. */
    private const TYPED_SUBJECT = ['planned_person', 'planned_agent', 'parent_text', 'agent_text', 'script_text', 'notebook_comment'];

    /** Test seam: fn(string $workspaceId): list<string>, the texts that the chat queue sent for the person. Null reads the queue file. */
    public static $sentTexts = null;

    // ------------------------------------------------------------------------------------------------------------
    // The chat page
    // ------------------------------------------------------------------------------------------------------------

    /**
     * Mark the notices of one page of messages. Only `messages` can change: no cursor, tool or task.
     * @param array<string,mixed> $result
     * @return array<string,mixed>
     */
    public static function decorate(array $result, string $workspaceId): array
    {
        try {
            $messages = $result['messages'] ?? null;
            if (!is_array($messages) || $messages === [] || !in_array($result['source'] ?? '', ['history', 'opencode2'], true)) return $result;
            if (!ChatEventLog::validWorkspaceId($workspaceId)) return $result;
            $hasUser = false;
            foreach ($messages as $i => $m) {
                if (!is_array($m) || ($m['role'] ?? '') !== 'user') continue;
                $hasUser = true;
                if (is_string($m['text'] ?? null) && str_contains($m['text'], '<pasted_content id=')) $messages[$i]['text'] = self::withoutPasteMarks($m['text']);
            }
            if (!$hasUser) return $result;
            $result['messages'] = $messages;

            $rows = AgentNoticeLog::rows($workspaceId);
            $ctx = [
                'ws' => $workspaceId,
                'rows' => $rows,
                'oldest' => $rows === [] ? null : (int)$rows[0]['t'],
                'used' => [],
                'sent' => self::sentHashes($workspaceId),
                'budget' => self::MAX_PAGE_BYTES,
                'inbox' => null,
            ];
            // Messages with a time go from the oldest to the newest, so each record belongs to the first equal message at or after its
            // time. Messages without a time go from the newest to the oldest, and the newest takes the newest record.
            $timed = [];
            $untimed = [];
            foreach ($messages as $i => $m) {
                $t = is_array($m) ? self::timeOf($m['timestamp'] ?? null) : null;
                if ($t !== null) $timed[$i] = $t; else $untimed[] = $i;
            }
            asort($timed, SORT_NUMERIC);
            $out = [];
            foreach (array_merge(array_keys($timed), array_reverse($untimed)) as $i) {
                $m = $messages[$i];
                $parts = is_array($m) ? self::convert($m, $ctx) : null;
                $out[$i] = $parts ?? [$m];
            }
            ksort($out);
            $flat = [];
            foreach ($out as $list) foreach ($list as $one) $flat[] = $one;
            $result['messages'] = $flat;
        } catch (\Throwable $e) {
            // A reader that fails shows the page as it was: the person never loses a message.
        }
        return $result;
    }

    /** Claude Code puts `<pasted_content id="x">` and `</pasted_content id="x">` around a long paste. The chat shows the text only. */
    private static function withoutPasteMarks(string $text): string
    {
        return preg_replace('~<pasted_content id="([A-Za-z0-9_-]{1,32})">\n?(.*?)\n?</pasted_content id="\1">~s', '$2', $text) ?? $text;
    }

    /**
     * One message as a list of messages, or null when it stays as it is.
     * @param array<string,mixed> $m
     * @param array<string,mixed> $ctx
     * @return list<array<string,mixed>>|null
     */
    private static function convert(array $m, array &$ctx): ?array
    {
        if (($m['role'] ?? '') !== 'user') return null;
        // A notice has no picture: a message with one is of the person.
        if ((int)($m['pictureCount'] ?? 0) > 0 || !empty($m['pictures'])) return null;
        $text = $m['text'] ?? null;
        if (!is_string($text) || trim($text) === '') return null;
        $time = self::timeOf($m['timestamp'] ?? null);
        $id = (string)($m['id'] ?? '');

        $parts = [];
        $rest = $text;
        $first = true;
        while (trim($rest) !== '') {
            $hit = self::findNotice($rest, $time, $ctx);
            if ($hit === null) {
                if ($first && ($tpl = self::oldTemplate($rest, $time, $ctx)) !== null) {
                    $hit = ['cut' => strlen($rest), 'notice' => $tpl['notice'], 'text' => $rest];
                } else {
                    break;
                }
            }
            $first = false;
            $parts[] = ['notice' => $hit['notice'], 'text' => $hit['text']];
            $rest = (string)substr($rest, (int)$hit['cut']);
        }
        if ($parts === []) return null;
        $out = [];
        foreach ($parts as $n => $p) {
            $copy = $m;
            $copy['id'] = $n === 0 ? $id : $id . ':notice' . ($n + 1);
            $copy['role'] = 'notice';
            $copy['text'] = self::block($p['text']);
            $copy['notice'] = self::finish($p['notice'], $p['text'], $ctx);
            $out[] = $copy;
        }
        if (trim($rest) !== '') {
            $person = $m;
            $person['id'] = $id . ':person';
            $person['text'] = ltrim($rest, "\r\n");
            $out[] = $person;
        }
        return $out;
    }

    /**
     * The longest start of $text that one record of the workspace names, or null. The start ends at a line end or at the end of the text.
     * @param array<string,mixed> $ctx
     * @return array{cut:int,notice:array<string,mixed>,text:string}|null
     */
    private static function findNotice(string $text, ?int $time, array &$ctx): ?array
    {
        if ($ctx['rows'] === []) return null;
        $cuts = [];
        $offset = 0;
        while (count($cuts) < self::MAX_CUTS && ($pos = strpos($text, "\n", $offset)) !== false) {
            if ($pos > 0) $cuts[] = $pos;
            $offset = $pos + 1;
        }
        // The whole text first, then the line ends from the longest start to the shortest.
        $candidates = array_merge([strlen($text)], array_reverse($cuts));
        foreach (array_unique($candidates) as $end) {
            $start = ltrim(rtrim((string)substr($text, 0, $end)), "\r\n");
            if ($start === '') continue;
            $hash = AgentNoticeLog::hashOf($start);
            if (isset($ctx['sent'][$hash])) return null;
            $row = self::pickRow($hash, $time, $ctx, $start);
            if ($row === null) continue;
            $ctx['used'][$row['id']] = true;
            return ['cut' => (int)$end, 'notice' => ['row' => $row], 'text' => $start];
        }
        return null;
    }

    /**
     * The nearest unused record with this hash, inside the time window. Without a message time: the newest one.
     * @param array<string,mixed> $ctx
     * @return array<string,mixed>|null
     */
    private static function pickRow(string $hash, ?int $time, array $ctx, string $typed): ?array
    {
        $best = null;
        $inWindow = [];
        foreach ($ctx['rows'] as $r) {
            if ($r['hash'] !== $hash || isset($ctx['used'][$r['id']])) continue;
            // A record may turn a message into a notice only when the typed words have the fixed opening of its kind.
            if (!self::openingFits((string)$r['kind'], $typed, (string)$ctx['ws'])) continue;
            // A planned message with no tag matches by its words alone, so it matches only the seconds in which the plugin typed it. A
            // page that has no time for the message is compared with the clock now.
            $window = ($r['kind'] === 'planned_person' && strncmp(trim($typed), '[Scheduled: ', 12) !== 0) ? self::PLANNED_WINDOW : self::WINDOW;
            $at = $time ?? ($window === self::WINDOW ? null : AgentNoticeLog::clockNow());
            if ($at !== null) {
                if ($r['t'] > $at + self::AHEAD || $r['t'] < $at - $window) continue;
                $inWindow[] = $r;
            } elseif ($best === null || $r['t'] >= $best['t']) {
                $best = $r;
            }
        }
        // The nearest record before the message (#1488). All Relay notices have the same words, and the message of an older record can be
        // in another conversation or on a page that is not loaded. Records that arrived together keep their order.
        usort($inWindow, static fn(array $a, array $b): int => $b['t'] <=> $a['t']);
        foreach ($inWindow as $r) {
            if ($best !== null && $best['t'] - $r['t'] > self::TOGETHER) break;
            $best = $r;
        }
        return $best;
    }

    /**
     * Has the typed text the fixed opening of the kind that a record names? A helper in a hidden view can write the record file of
     * another workspace, so a record alone never turns a message of the person into a notice. A kind with no fixed opening needs the
     * exact text of the plugin (a Continue) or a planned message that the plugin saved for this workspace (a plan with no reason).
     * In doubt the message stays a message of the person.
     */
    private static function openingFits(string $kind, string $typed, string $workspaceId): bool
    {
        $t = trim((string)preg_replace('/\s+/u', ' ', $typed));
        $starts = static function (array $list) use ($t): bool {
            foreach ($list as $o) if (strncmp($t, $o, strlen($o)) === 0) return true;
            return false;
        };
        switch ($kind) {
            case 'relay_direct': case 'secret_answer': case 'helper_report': case 'helper_task': case 'helper_overdue': case 'helper_closed': case 'parent_changed':
            case 'command_answer': case 'helper_job': case 'notebook_shared': case 'topic_event': case 'topic_request':
                return $starts(['[Relay] ', '[SYSTEM RELAY NOTIFICATION] ']);
            case 'continue':
                // The prompt of the plugin, alone or after the tag of a planned wake-up of the usage-limit feature.
                return preg_match('/^(?:\[Scheduled: [^\]]{1,80}\] )?' . preg_quote(trim((string)preg_replace('/\s+/u', ' ', TmuxService::CONTINUE_PROMPT)), '/') . '$/Du', $t) === 1;
            case 'continue_error':
                return $starts(['The previous model call failed with a temporary provider error']);
            case 'planned_person':
                return $starts(['[Scheduled: ']) || ConfigService::plannedTextKnown($workspaceId, $typed);
            case 'planned_agent': case 'agent_text':
                return $starts(['[from ']);
            case 'parent_text':
                return $starts(['[from parent ']);
            case 'first_task':
                return $starts(['Your task is in ', "Script run '"]);
            case 'script_text':
                return $starts(['Follow-up from the script for this run:']);
            case 'run_limit':
                return $starts(['The time limit for this run has passed.']);
            case 'run_more_time':
                return $starts(['A person gave you more time']);
            case 'job':
                return $starts(['[aicli job notice', '[aicli background job notice']);
            case 'notebook_answer':
                return $starts(['The person ']);
            case 'notebook_comment':
                return $starts(['A person commented on your Notebook note']);
            case 'notebook_refresh':
                return $starts(['Please refresh the Notebook note']);
        }
        return false;
    }

    /**
     * The old fixed text of a message that is older than the first record. Never for a newer message.
     * @param array<string,mixed> $ctx
     * @return array{notice:array<string,mixed>}|null
     */
    private static function oldTemplate(string $text, ?int $time, array $ctx): ?array
    {
        if ($ctx['oldest'] !== null && ($time === null || $time >= $ctx['oldest'])) return null;
        if (isset($ctx['sent'][AgentNoticeLog::hashOf($text)])) return null;
        $tpl = AgentNoticeTemplates::match($text);
        if ($tpl === null) return null;
        return ['notice' => ['template' => $tpl, 'time' => $time]];
    }

    /**
     * The `notice` field of a message.
     * @param array<string,mixed> $source
     * @param array<string,mixed> $ctx
     * @return array{kind:string,line:string,about:string,messages:list<array<string,mixed>>}
     */
    private static function finish(array $source, string $typed, array &$ctx): array
    {
        if (isset($source['row'])) {
            $row = self::withTopicItem((string)$ctx['ws'], $source['row']);
            $messages = self::loadMessages((string)$ctx['ws'], $row['messages'], $ctx['budget']);
            [$line, $about] = self::describe($row['kind'], $row['from'], max(1, count($row['messages'])), $row['facts'], $row['topic'], $messages, self::typedBody((string)$row['kind'], $typed));
            return ['kind' => $row['kind'], 'line' => $line, 'about' => $about, 'messages' => self::publicMessages($messages, $row['from'])];
        }
        $tpl = $source['template'];
        $time = $source['time'];
        $senders = [];
        $messages = [];
        if ($tpl['kind'] === 'relay_direct') {
            [$senders, $messages] = self::oldDirect((string)$ctx['ws'], $tpl, $time, $ctx);
        } else {
            foreach ($tpl['senders'] as $s) {
                $name = self::strictName((string)$s['name']);
                if ($name !== '') $senders[] = ['name' => $name, 'server' => '', 'remote' => false];
            }
        }
        $facts = $tpl['facts'];
        [$line, $about] = self::describe($tpl['kind'], $senders, max(1, (int)$tpl['count']), $facts, (string)$tpl['topic'], $messages,
            (string)$tpl['body'] !== '' ? (string)$tpl['body'] : self::typedBody((string)$tpl['kind'], $typed));
        return ['kind' => $tpl['kind'], 'line' => $line, 'about' => $about, 'messages' => self::publicMessages($messages, $senders)];
    }

    /**
     * A topic notice holds no sender and no title when it is typed. The reader opens the item by its id: the sender (of a request) and the
     * first line of the summary. The item must be for this workspace and for the topic of the row. Nothing is marked as read.
     * @param array<string,mixed> $row
     * @return array<string,mixed>
     */
    private static function withTopicItem(string $workspaceId, array $row): array
    {
        if (!in_array($row['kind'], ['topic_event', 'topic_request'], true) || (string)$row['item'] === '') return $row;
        try {
            if ($row['kind'] === 'topic_request') {
                $r = AgentRelayService::requestRecord((string)$row['item']);
                if ($r === null || (string)($r['topic'] ?? '') !== (string)$row['topic'] || (string)($r['actor_session'] ?? '') !== $workspaceId) return $row;
                $info = TmuxService::relaySenderInfo((string)($r['sender_session'] ?? ''), (string)($r['sender_name'] ?? ''));
                if ($row['from'] === []) $row['from'] = [['name' => $info['name'], 'server' => $info['server'], 'remote' => $info['remote']]];
            } else {
                $r = AgentRelayService::topicEventRecord((string)$row['item']);
                if ($r === null || (string)($r['topic'] ?? '') !== (string)$row['topic']) return $row;
            }
            $title = self::firstLine((string)($r['summary'] ?? ''));
            if ($title !== '' && !isset($row['facts']['title'])) $row['facts']['title'] = $title;
        } catch (\Throwable $e) {
            // The line stays plain: it names the topic only.
        }
        return $row;
    }

    /**
     * The notice fields of a planned message that the agent program (OpenCode 2) sent by itself. Its own database marks the message,
     * so no record of the plugin is needed.
     * @return array{role:string,text:string,notice:array{kind:string,line:string,about:string,messages:list<array<string,mixed>>}}
     */
    public static function automation(string $name, string $text): array
    {
        $title = self::lineText($name, 80);
        return ['role' => 'notice', 'text' => self::block($text), 'notice' => [
            'kind' => 'automation', 'line' => 'Planned message' . ($title !== '' ? ' "' . $title . '"' : ''), 'about' => '', 'messages' => [],
        ]];
    }

    /**
     * The line for a conversation that the agent program compacted: it replaced the older messages by a summary (#1481).
     * @return array{role:string,text:string,notice:array{kind:string,line:string,about:string,messages:list<array<string,mixed>>}}
     */
    public static function compaction(bool $asked): array
    {
        return ['role' => 'notice', 'text' => 'The agent replaced the older messages by a summary, so there is room again. It goes on from that summary. The older messages stay in this chat.', 'notice' => [
            'kind' => 'compaction', 'line' => $asked ? 'The conversation was compacted, as you asked' : 'The agent compacted the conversation by itself', 'about' => '', 'messages' => [],
        ]];
    }

    /**
     * The grey line for an action on a goal (WEB_CHAT_GOAL.md R7): "Goal set: \"first words\"", "Goal paused", "The agent goes on with its goal".
     * `$text` is the goal text, or '' when there is none to show. Both are plain text, masked like every other notice, never Markdown or HTML.
     * @return array{role:string,text:string,notice:array{kind:string,line:string,about:string,messages:list<array<string,mixed>>}}
     */
    public static function goal(string $line, string $text = ''): array
    {
        $shown = self::lineText($line, 100);
        return ['role' => 'notice', 'text' => self::block($text !== '' ? $text : $line), 'notice' => [
            'kind' => 'goal', 'line' => $shown, 'about' => '', 'messages' => [],
        ]];
    }

    /**
     * The grey line for events of background work (WEB_CHAT_BACKGROUND_EVENTS.md, #1556). Every word is plain text and masked.
     * @param list<array{type:string,name:string,state:string,text:string}> $events
     * @return array{role:string,text:string,notice:array<string,mixed>}
     */
    public static function background(array $events): array
    {
        $rows = [];
        foreach ($events as $e) {
            $rows[] = ['type' => $e['type'], 'name' => self::lineText($e['name'], 80), 'state' => $e['state'], 'text' => self::lineText($e['text'], 300)];
        }
        $text = implode("\n", array_map(static fn(array $e): string => trim(($e['name'] !== '' ? $e['name'] . ': ' : '') . $e['text']), $rows));
        return ['role' => 'notice', 'text' => $text, 'notice' => [
            'kind' => 'background', 'line' => self::lineText($text, 100), 'about' => '', 'messages' => [], 'events' => $rows,
        ]];
    }

    /** The typed words that a notice of a tagged or comment kind shows as its subject. Other kinds have none. */
    private static function typedBody(string $kind, string $typed): string
    {
        if (!in_array($kind, self::TYPED_SUBJECT, true)) return '';
        if ($kind === 'notebook_comment') {
            $tpl = AgentNoticeTemplates::match($typed);
            if ($tpl !== null && $tpl['body'] !== '') return $tpl['body'];
            return preg_match('/\): "(.+)"\. (?:Do what|Answer|Read)/us', $typed, $m) === 1 ? $m[1] : '';
        }
        return $typed;
    }

    // ------------------------------------------------------------------------------------------------------------
    // The line above the terminal
    // ------------------------------------------------------------------------------------------------------------

    /**
     * The line for the ids of the event `agent_notice`. Only ids of rows of this workspace give a line.
     * @param list<string> $noticeIds
     * @return array<string,mixed> `{"status":"none"}` or `{"status":"ok","line","about","count","at"}`
     */
    public static function lineFor(string $workspaceId, array $noticeIds): array
    {
        try {
            if (!ChatEventLog::validWorkspaceId($workspaceId)) return ['status' => 'none'];
            $want = [];
            foreach ($noticeIds as $id) {
                if (is_string($id) && preg_match('/^[a-f0-9]{32}$/D', $id) === 1) $want[$id] = true;
                if (count($want) >= 20) break;
            }
            if ($want === []) return ['status' => 'none'];
            // The asked rows, and the announced rows after the oldest asked one that are at most 2 minutes old: the event of such a
            // row can be held back by the two-second limit, so the page never got its id.
            $rows = AgentNoticeLog::rows($workspaceId);
            $first = null;
            foreach ($rows as $i => $row) {
                if (isset($want[$row['id']]) && $row['announce']) { $first = $i; break; }
            }
            if ($first === null) return ['status' => 'none'];
            $now = AgentNoticeLog::clockNow();
            $found = [];
            foreach ($rows as $i => $row) {
                if ($i < $first || !$row['announce']) continue;
                if (isset($want[$row['id']]) || ($now - (int)$row['t'] >= 0 && $now - (int)$row['t'] <= self::RECENT)) $found[] = $row;
            }
            if ($found === []) return ['status' => 'none'];
            $at = 0;
            foreach ($found as $r) $at = max($at, (int)$r['t']);
            if (count($found) === 1) {
                $row = self::withTopicItem($workspaceId, $found[0]);
                $budget = self::MAX_PAGE_BYTES;
                $messages = self::loadMessages($workspaceId, $row['messages'], $budget);
                [$line, $about] = self::describe($row['kind'], $row['from'], max(1, count($row['messages'])), $row['facts'], $row['topic'], $messages, '');
                if (in_array($row['kind'], self::NO_TERMINAL_SUBJECT, true)) $about = '';
                return ['status' => 'ok', 'line' => $line, 'about' => $about, 'count' => max(1, count($row['messages'])), 'at' => $at];
            }
            $allDirect = true;
            $count = 0;
            $from = [];
            foreach ($found as $r) {
                if ($r['kind'] !== 'relay_direct') $allDirect = false;
                $count += max(1, count($r['messages']));
                foreach ($r['from'] as $f) if (!in_array($f, $from, true)) $from[] = $f;
            }
            $line = $allDirect
                ? $count . ' messages from ' . self::joinNames(self::fromLabels($from) ?: ['a workspace on this server'])
                : count($found) . ' new notices';
            return ['status' => 'ok', 'line' => $line, 'about' => '', 'count' => $allDirect ? $count : count($found), 'at' => $at];
        } catch (\Throwable $e) {
            return ['status' => 'none'];
        }
    }

    /** True when a whole text is a known old or current notice text. Used to skip a notice as the title of a conversation. */
    public static function isNoticeText(string $text): bool
    {
        try {
            return AgentNoticeTemplates::isKnown($text);
        } catch (\Throwable $e) {
            return false;
        }
    }

    // ------------------------------------------------------------------------------------------------------------
    // Lines
    // ------------------------------------------------------------------------------------------------------------

    /**
     * The plain line and the subject of a notice.
     * @param list<array{name:string,server:string,remote:bool}> $from
     * @param array<string,string> $facts
     * @param list<array<string,mixed>> $messages
     * @return array{0:string,1:string}
     */
    private static function describe(string $kind, array $from, int $count, array $facts, string $topic, array $messages, string $typedBody): array
    {
        $names = self::fromLabels($from);
        if ($names === [] && $messages !== []) {
            foreach ($messages as $m) if (($m['from'] ?? '') !== '') $names[] = (string)$m['from'];
            $names = array_values(array_unique($names));
        }
        $who = $names !== [] ? self::joinNames($names) : '';
        $first = $names[0] ?? '';
        $fact = static fn(string $k): string => self::lineText((string)($facts[$k] ?? ''));
        $title = $fact('title');
        $helper = $fact('helper');
        $quoted = static fn(string $s): string => $s !== '' ? '"' . $s . '"' : '';
        $status = strtolower(str_replace('_', ' ', $fact('status')));
        $subject = '';
        $first_message = self::firstLine($messages !== [] ? (string)($messages[0]['text'] ?? '') : '');
        if ($messages !== [] && ($messages[0]['gone'] ?? false)) $first_message = '';
        $typedSubject = self::firstLine(self::stripTags($typedBody));

        switch ($kind) {
            case 'relay_direct':
                $n = max($count, count($names));
                if ($n <= 1) {
                    $line = ($who !== '' ? $who : 'A workspace on this server') . ' sent a message';
                    $subject = $first_message;
                } else {
                    $line = $n . ' messages from ' . ($who !== '' ? $who : 'a workspace on this server');
                }
                break;
            case 'secret_answer':
                $secret = $fact('secret');
                $s = $secret !== '' ? $secret : 'a secret';
                // A parent that asked for its sub-agent reads the name of that sub-agent.
                $for = $helper !== '' ? "sub-agent $helper" : 'this agent';
                $line = match ($status) {
                    'saved' => "You saved $s for $for",
                    'new value' => $helper !== '' ? "You gave a new value for $s for $for" : "You gave a new value for $s",
                    'declined' => "You declined the request for $s",
                    'removed' => "You removed $s",
                    'kept' => "You kept $s as it was",
                    default => "You answered the request for $s",
                };
                break;
            case 'helper_report':
                $h = $helper !== '' ? "Sub-agent $helper" : 'A sub-agent';
                $line = match ($status) {
                    'blocked' => "$h is blocked",
                    'failed' => "$h failed",
                    default => "$h finished its task",
                };
                // The title of the task. Without one, the words after the status, so the line is not repeated in its own subject.
                $subject = $title !== '' ? $title : (string)preg_replace("/^Sub-agent '[^']{1,80}' reports [a-z]{1,12}: /", '', $first_message);
                break;
            case 'helper_task':
                $line = ($helper !== '' ? "Sub-agent $helper" : 'A sub-agent') . ($status === 'missing' ? ' did not get its task' : ' has its task now');
                break;
            case 'helper_overdue':
                $h = $helper !== '' ? "Sub-agent $helper" : 'A sub-agent';
                $m = $fact('minutes');
                $line = "$h passed its time limit" . ($m !== '' ? " of $m minutes" : '');
                break;
            case 'helper_closed':
                $line = ($helper !== '' ? "Sub-agent $helper" : 'A sub-agent') . ' closed. Its work folder is kept.';
                $subject = $fact('reason');
                break;
            case 'parent_changed':
                $h = $helper !== '' ? $helper : 'a workspace';
                $line = match (strtolower(str_replace('_', ' ', $fact('change')))) {
                    'moved', 'moved here', 'move' => "You moved $h under this workspace",
                    'top level', 'promoted', 'promote' => "You made $h a top-level workspace",
                    'moved you' => "You moved this workspace under $h",
                    'promoted you' => 'You made this workspace a top-level workspace',
                    default => "You changed which workspace is the parent of $h",
                };
                break;
            case 'command_answer':
                $h = $helper !== '' ? $helper : 'a sub-agent';
                $line = match ($status) {
                    'allowed' => "You allowed a command for sub-agent $h",
                    'blocked' => "You blocked a command for sub-agent $h",
                    'expired', 'not answered' => "Nobody answered the command for sub-agent $h",
                    'failed', 'not typed' => "The command for sub-agent $h was not typed",
                    default => "A command for sub-agent $h has an answer",
                };
                break;
            case 'helper_job':
                $h = $helper !== '' ? $helper : 'a sub-agent';
                $line = 'Job ' . ($title !== '' ? $quoted($title) . ' ' : '') . "of $h " . self::jobState($status, $fact('exit'), '', $fact('reason'));
                break;
            case 'notebook_shared':
                $line = ($who !== '' ? $who : 'A workspace') . ' shared the Notebook page' . ($title !== '' ? ' ' . $quoted($title) : '');
                break;
            case 'topic_event':
                $line = 'News on the topic ' . self::lineText($topic !== '' ? $topic : 'of this workspace');
                $subject = $title;
                break;
            case 'topic_request':
                $line = ($first !== '' ? $first . ' asks for help on the topic ' : 'A request on the topic ') . self::lineText($topic !== '' ? $topic : 'of this workspace');
                $subject = $title;
                break;
            case 'continue':
                $line = match ($fact('cause')) {
                    'button' => 'You pressed Continue',
                    'restart' => 'The plugin asked the agent to continue after a restart',
                    'upgrade' => 'The plugin asked the agent to continue after an update',
                    'backup' => 'The plugin asked the agent to continue after a backup',
                    'limit' => 'The plugin asked the agent to continue after the usage limit',
                    default => 'The plugin asked the agent to continue',
                };
                break;
            case 'continue_error':
                $line = 'The plugin asked the agent to continue after a short model error';
                break;
            case 'planned_person':
                $reason = $fact('reason');
                $line = $reason !== '' ? 'Your planned message ' . $quoted($reason) : 'Your planned message';
                $subject = $typedSubject;
                break;
            case 'planned_agent':
                $reason = $fact('reason');
                $line = ($who !== '' ? $who : 'An agent') . ' planned this message' . ($reason !== '' ? ' ' . $quoted($reason) : '');
                $subject = $typedSubject;
                break;
            case 'first_task':
                $line = $title !== '' ? 'The agent got its first task: ' . $quoted($title) : 'The agent got its first task';
                break;
            case 'parent_text':
                $line = 'The parent ' . ($who !== '' ? $who : 'workspace') . ' wrote';
                $subject = $typedSubject;
                break;
            case 'agent_text':
                // "Itself" only when the plugin saw that the caller and the target are the same workspace.
                $line = $status === 'itself' ? 'The agent wrote to itself' : ($who !== '' ? $who . ' wrote' : 'An agent wrote');
                $subject = $typedSubject;
                break;
            case 'script_text':
                $script = $fact('script');
                $line = 'The script ' . ($script !== '' ? $quoted($script) : '') . ' sent a follow-up';
                $line = str_replace('script  sent', 'script sent', $line);
                $subject = $typedSubject;
                break;
            case 'run_limit':
                $line = 'This run reached its time limit. The plugin asked the agent to stop.';
                break;
            case 'run_more_time':
                $line = 'You gave this run more time';
                break;
            case 'job':
                $line = 'Job ' . ($title !== '' ? $quoted($title) . ' ' : '') . self::jobState($status, $fact('exit'), $fact('minutes'), $fact('reason'));
                break;
            case 'notebook_answer':
                $t = $title !== '' ? ' ' . $quoted($title) : '';
                $counts = $fact('counts');
                $line = match ($status) {
                    'checklist done', 'checklist', 'finished' => 'You finished the checklist' . $t . ($counts !== '' ? ': ' . $counts : ''),
                    'checklist fail', 'failed' => 'You marked an item as failed on the checklist' . $t,
                    'comment', 'commented' => 'You commented on' . $t,
                    'connection', 'login' => 'You saved the login' . $t,
                    default => 'You answered' . $t,
                };
                break;
            case 'notebook_comment':
                $line = 'You commented on' . ($title !== '' ? ' ' . $quoted($title) : ' a Notebook note');
                $subject = self::lineText($typedBody);
                break;
            case 'notebook_refresh':
                $line = 'You asked for a fresh version of' . ($title !== '' ? ' ' . $quoted($title) : ' a Notebook note');
                break;
            default:
                $line = 'The plugin sent a notice';
        }
        $line = self::lineText($line);
        if (str_starts_with($line, 'a workspace')) $line = ucfirst($line);
        return [$line, self::lineText($subject)];
    }

    private static function jobState(string $status, string $exit = '', string $minutes = '', string $reason = ''): string
    {
        $s = $status !== '' ? $status : 'ended';
        $out = $s;
        if ($s === 'failed') {
            $out = 'failed' . ($reason !== '' ? ': ' . $reason : ($exit !== '' ? ', exit code ' . $exit : ''));
        } elseif ($s === 'finished' && $minutes !== '') {
            $out = 'finished after ' . $minutes . ' min';
        } elseif ($s === 'still running') {
            $out = 'is still running';
        } elseif ($s === 'ended' && $reason !== '') {
            $out = 'ended: ' . $reason;
        }
        return $out;
    }

    /** The typed words of a tagged text, without the tags. */
    private static function stripTags(string $text): string
    {
        $text = (string)preg_replace('/^(?:\[from [^\]]{1,120}\] )?(?:\[Scheduled: [^\]]{1,80}\] )?/u', '', trim($text));
        return $text;
    }

    /**
     * The sender names as the page shows them.
     * @param list<array{name:string,server:string,remote:bool}> $from
     * @return list<string>
     */
    private static function fromLabels(array $from): array
    {
        $out = [];
        foreach ($from as $f) {
            $name = self::lineText((string)($f['name'] ?? ''));
            if ($name === '') continue;
            $server = self::lineText((string)($f['server'] ?? ''));
            $label = $name . ($server !== '' ? " ($server)" : (!empty($f['remote']) ? ' (remote client)' : ''));
            if (!in_array($label, $out, true)) $out[] = $label;
        }
        return $out;
    }

    /** One name; two names with "and"; three names; four or more: two names "and N others". @param list<string> $names */
    private static function joinNames(array $names): string
    {
        $n = count($names);
        if ($n === 0) return '';
        if ($n === 1) return $names[0];
        if ($n === 2) return $names[0] . ' and ' . $names[1];
        if ($n === 3) return $names[0] . ', ' . $names[1] . ' and ' . $names[2];
        return $names[0] . ', ' . $names[1] . ' and ' . ($n - 2) . ' others';
    }

    // ------------------------------------------------------------------------------------------------------------
    // Relay messages
    // ------------------------------------------------------------------------------------------------------------

    /**
     * The Relay messages that a record names, for this workspace only. Nothing is marked as read.
     * @param array<string,string> $ids message id => thread id
     * @return list<array{from:string,at:string,text:string,cut?:bool,gone?:bool}>
     */
    private static function loadMessages(string $workspaceId, array $ids, int &$budget): array
    {
        $out = [];
        foreach ($ids as $id => $thread) {
            if (count($out) >= self::MAX_MESSAGES) break;
            $record = AgentRelayService::directMessageRecord((string)$thread, (string)$id);
            if ($record === null) {
                $out[] = ['from' => '', 'at' => '', 'text' => self::GONE, 'gone' => true];
                continue;
            }
            // Only a message that came to this workspace is opened.
            if ((string)($record['recipient_session'] ?? '') !== $workspaceId) continue;
            $out[] = self::publicMessage($record, $budget);
        }
        return $out;
    }

    /**
     * @param array<string,mixed> $record
     * @return array{from:string,at:string,text:string,cut?:bool}
     */
    private static function publicMessage(array $record, int &$budget): array
    {
        $text = self::block((string)($record['summary'] ?? ''));
        $entry = ['from' => self::recordSender($record), 'at' => self::lineText((string)($record['created_at'] ?? ''), 40), 'text' => $text];
        if (strlen($text) > $budget) {
            $entry['text'] = '';
            $entry['cut'] = true;
        } else {
            $budget -= strlen($text);
        }
        return $entry;
    }

    /**
     * The sender of a stored message as a plain label: a name without the " @ server" part, with the server from the link record in brackets.
     * @param array<string,mixed> $record
     */
    private static function recordSender(array $record): string
    {
        $name = self::strictName((string)preg_replace('/ @ .*$/s', '', (string)($record['sender_name'] ?? '')));
        $sender = (string)($record['sender_session'] ?? '');
        if ($sender === 'aicli-plugin') return 'The plugin';
        $server = '';
        if (RelayPeerService::isPeerContactId($sender)) {
            [$peerId] = RelayPeerService::splitContactId($sender);
            $row = RelayPeerStore::find($peerId);
            $server = $row !== null ? self::strictName(RelayPeerStore::displayName($row), 24) : '';
            if ($name === '') return $server !== '' ? "a workspace on $server" : 'a workspace on a server that is no longer linked';
            return $server !== '' ? "$name ($server)" : $name;
        }
        return $name !== '' ? $name : 'a workspace on this server';
    }

    /**
     * The messages of a notice, as the page gets them: sender, time, text.
     * @param list<array<string,mixed>> $messages
     * @param list<array{name:string,server:string,remote:bool}> $from
     * @return list<array<string,mixed>>
     */
    private static function publicMessages(array $messages, array $from): array
    {
        $labels = self::fromLabels($from);
        $out = [];
        foreach ($messages as $i => $m) {
            $entry = ['from' => (string)($m['from'] ?? ''), 'at' => (string)($m['at'] ?? ''), 'text' => (string)($m['text'] ?? '')];
            // The record holds the cleaned name as the plugin typed it: it wins over the name in the stored message.
            if (!($m['gone'] ?? false)) {
                if (count($labels) === 1) $entry['from'] = $labels[0];
                elseif (count($labels) === count($messages) && isset($labels[$i])) $entry['from'] = $labels[$i];
            } elseif ($entry['from'] === '' && count($labels) === 1) {
                $entry['from'] = $labels[0];
            }
            if (!empty($m['cut'])) $entry['cut'] = true;
            $out[] = $entry;
        }
        return $out;
    }

    // ------------------------------------------------------------------------------------------------------------
    // Old notices: the messages come from the inbox files
    // ------------------------------------------------------------------------------------------------------------

    /**
     * The senders and the one message of an old direct notice. The subject shows only when exactly one message from the sender came in before the notice.
     * @param array<string,mixed> $tpl
     * @param array<string,mixed> $ctx
     * @return array{0:list<array{name:string,server:string,remote:bool}>,1:list<array<string,mixed>>}
     */
    private static function oldDirect(string $workspaceId, array $tpl, ?int $time, array &$ctx): array
    {
        $files = self::inboxFiles($workspaceId, $ctx);
        $senders = [];
        $messages = [];
        foreach ($tpl['senders'] as $s) {
            $code = (string)$s['code'];
            $name = self::strictName((string)$s['name']);
            $server = '';
            $record = null;
            $near = [];
            foreach ($files as $f) {
                $r = $f['record'];
                if ($code === '' || (string)($r['sender_session'] ?? '') !== $code) continue;
                if ($record === null) $record = $r;
                if ($time !== null && $f['t'] >= $time - self::OLD_SUBJECT_WINDOW && $f['t'] <= $time + self::AHEAD) $near[] = $r;
            }
            if ($record !== null) {
                // The code gives the name and the server of the sender at the time of its newest message.
                $label = self::recordSender($record);
                if (preg_match('/^(.+) \(([^()]+)\)$/D', $label, $m) === 1) { if ($name === '') $name = $m[1]; $server = $m[2]; }
                elseif ($name === '') $name = $label;
            }
            if ($name === '') {
                $name = RelayPeerService::isPeerContactId($code) ? self::peerFallback($code) : 'a workspace on this server';
            } elseif ($server === '' && RelayPeerService::isPeerContactId($code)) {
                $server = self::peerServer($code);
            }
            $senders[] = ['name' => $name, 'server' => $server, 'remote' => false];
            if (count($tpl['senders']) === 1 && count($near) === 1) {
                $b = self::MAX_PAGE_BYTES;
                $messages[] = self::publicMessage($near[0], $b);
            }
        }
        return [$senders, $messages];
    }

    private static function peerServer(string $code): string
    {
        [$peerId] = RelayPeerService::splitContactId($code);
        $row = $peerId !== '' ? RelayPeerStore::find($peerId) : null;
        return $row !== null ? self::strictName(RelayPeerStore::displayName($row), 24) : '';
    }

    private static function peerFallback(string $code): string
    {
        $server = self::peerServer($code);
        return $server !== '' ? "a workspace on $server" : 'a workspace on a server that is no longer linked';
    }

    /**
     * The newest inbox files of this workspace, newest first, with the time of their name. Read once for a page.
     * @param array<string,mixed> $ctx
     * @return list<array{t:int,record:array<string,mixed>}>
     */
    private static function inboxFiles(string $workspaceId, array &$ctx): array
    {
        if (is_array($ctx['inbox'])) return $ctx['inbox'];
        $ctx['inbox'] = [];
        if (preg_match('/^[A-Za-z0-9_-]{1,64}$/D', $workspaceId) !== 1) return [];
        $dir = AgentRelayService::baseDir() . '/direct/_inbox/' . $workspaceId;
        if (is_link($dir) || !is_dir($dir)) return [];
        $names = glob($dir . '/*_msg_*.json') ?: [];
        rsort($names);
        $out = [];
        foreach (array_slice($names, 0, self::INBOX_SCAN) as $file) {
            if (is_link($file) || !is_file($file) || (int)@filesize($file) > 131072) continue;
            if (preg_match('/^(\d{8}T\d{6}Z)_msg_[a-f0-9]{24}\.json$/D', basename($file), $m) !== 1) continue;
            $when = \DateTime::createFromFormat('Ymd\THis\Z', $m[1], new \DateTimeZone('UTC'));
            $record = json_decode((string)@file_get_contents($file), true);
            if ($when === false || !is_array($record) || (string)($record['recipient_session'] ?? '') !== $workspaceId) continue;
            $out[] = ['t' => $when->getTimestamp(), 'record' => $record];
        }
        $ctx['inbox'] = $out;
        return $out;
    }

    // ------------------------------------------------------------------------------------------------------------
    // Text safety
    // ------------------------------------------------------------------------------------------------------------

    /** The hashes of the texts that the chat queue sent for the person. */
    private static function sentHashes(string $workspaceId): array
    {
        $texts = [];
        try {
            if (self::$sentTexts !== null) {
                $texts = (self::$sentTexts)($workspaceId);
            } else {
                $dir = PersonPromptQueueService::queueDirectoryPath();
                $file = $dir === '' ? '' : $dir . '/' . $workspaceId . '.json';
                if ($file !== '' && !is_link($file) && is_file($file) && (int)@filesize($file) <= 512000) {
                    $queue = json_decode((string)@file_get_contents($file), true);
                    foreach (is_array($queue['items'] ?? null) ? $queue['items'] : [] as $item) {
                        if (is_array($item) && is_string($item['text'] ?? null)) $texts[] = $item['text'];
                    }
                }
            }
        } catch (\Throwable $e) {
            $texts = [];
        }
        $out = [];
        foreach ((array)$texts as $t) if (is_string($t) && trim($t) !== '') $out[AgentNoticeLog::hashOf($t)] = true;
        return $out;
    }

    /** The time of a chat message in seconds, or null. A number is milliseconds (or seconds when small). */
    private static function timeOf(mixed $t): ?int
    {
        if (is_int($t) || is_float($t)) return $t > 100000000000 ? (int)($t / 1000) : (int)$t;
        if (is_string($t) && $t !== '') {
            if (ctype_digit($t)) return self::timeOf((int)$t);
            $s = strtotime($t);
            return $s === false ? null : $s;
        }
        return null;
    }

    private static function utf8(string $s): string
    {
        return mb_check_encoding($s, 'UTF-8') ? $s : (string)mb_convert_encoding($s, 'UTF-8', 'UTF-8');
    }

    /** Remove control characters (not the line end and the tab), direction and zero-width characters, and line and paragraph separators. */
    private static function plain(string $s): string
    {
        $s = self::utf8($s);
        $s = str_replace("\r\n", "\n", $s);
        $clean = preg_replace('/[^\P{Cc}\n\t]|\p{Cf}|\p{Zl}|\p{Zp}/u', '', $s);
        return $clean ?? '';
    }

    /** Several lines of plain, masked text. The exact typed text of a notice and a message of a sender use it. */
    private static function block(string $s): string
    {
        return ChatToolSummary::mask(self::plain($s));
    }

    /** One plain, masked line of at most $max characters. */
    private static function lineText(string $s, int $max = self::LINE_MAX): string
    {
        $one = trim((string)preg_replace('/\s+/u', ' ', self::plain($s)));
        $one = ChatToolSummary::mask($one);
        return mb_strlen($one) > $max ? rtrim(mb_substr($one, 0, $max - 1)) . '…' : $one;
    }

    /** The first non-empty line of a text, as a plain masked line. */
    private static function firstLine(string $s): string
    {
        foreach (preg_split('/\R/u', self::plain($s)) ?: [] as $line) {
            if (trim($line) !== '') return self::lineText($line);
        }
        return '';
    }

    /** A name in the strict form: letters, digits, dot, underscore, hyphen, space. Other characters go. */
    private static function strictName(string $name, int $max = 64): string
    {
        $name = trim((string)preg_replace('/[^A-Za-z0-9 ._-]+/', '', self::plain($name)));
        $name = trim((string)preg_replace('/ {2,}/', ' ', $name));
        // A name that is the whole of "You", "Your" or "A person" would read as a person in a line such as "You sent a message".
        if (in_array(strtolower((string)preg_replace('/[\s_.-]+/', ' ', $name)), ['you', 'your', 'a person', 'the plugin'], true)) $name = 'workspace ' . $name;
        return strlen($name) > $max ? rtrim(substr($name, 0, $max)) : $name;
    }
}
