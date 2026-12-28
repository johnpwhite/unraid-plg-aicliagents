<?php
/**
 * <module_context>
 *     <name>ChatBackgroundEvents</name>
 *     <description>The events of background work in words for the chat (docs/specs/WEB_CHAT_BACKGROUND_EVENTS.md, #1556): a watch reported
 *     something, a command in the background ended, a sub-agent of the agent ended. Claude Code writes them as rows that start with
 *     `<task-notification>`.</description>
 *     <dependencies>AgentNoticeReader makes the grey line and hides secrets.</dependencies>
 *     <constraints>Pure. A form that is not known shows its own words; a text that is no such row gives no event.</constraints>
 * </module_context>
 */

declare(strict_types=1);

namespace AICliAgents\Services;

final class ChatBackgroundEvents
{
    public const MAX_EVENTS = 20;

    /** @return list<array{type:string,name:string,state:string,text:string}> */
    public static function parse(string $text): array
    {
        if (!str_starts_with(ltrim($text), '<task-notification>')) return [];
        if (preg_match_all('~<task-notification>(.*?)</task-notification>~s', $text, $rows) < 1) return [];
        $out = [];
        foreach ($rows[1] as $row) {
            foreach (self::row($row) as $event) {
                $out[] = $event;
                if (count($out) >= self::MAX_EVENTS) return $out;
            }
        }
        return $out;
    }

    /** @return list<array{type:string,name:string,state:string,text:string}> */
    private static function row(string $row): array
    {
        $summary = self::tag($row, 'summary');
        $status = self::tag($row, 'status');
        $lines = array_values(array_filter(array_map([self::class, 'clean'], explode("\n", self::tag($row, 'event'))), static fn(string $l): bool => $l !== ''));
        // The name is in quotes and can hold quotes itself, so it goes to the last one.
        if (preg_match('~^(Monitor event|Monitor|Background command|Agent)\b:?\s*"(.*)"(.*)$~sD', $summary, $m) !== 1) {
            $words = self::clean($summary) !== '' ? self::clean($summary) : ($lines[0] ?? '');
            return $words === '' ? [] : [['type' => 'other', 'name' => '', 'state' => self::state($status), 'text' => $words]];
        }
        $type = ['Background command' => 'job', 'Agent' => 'helper'][$m[1]] ?? 'watch';
        $name = self::clean($m[2]);
        $event = static fn(string $state, string $words): array => ['type' => $type, 'name' => $name, 'state' => $state, 'text' => $words];
        if ($type !== 'watch') {
            $state = self::state($status);
            $rest = self::clean($m[3]);
            return [$event($state, $state === 'done' ? 'done' : ($rest !== '' ? $rest : 'ended'))];
        }
        $out = [];
        foreach ($lines as $line) {
            if (preg_match('~^\[Monitor expired after (\d+)\s*(s|m|h)\b~', $line, $t) === 1) {
                $out[] = $event('ended', 'the watch ended after ' . $t[1] . ' ' . ['s' => 's', 'm' => 'min', 'h' => 'h'][$t[2]]);
            } else {
                $out[] = $event('event', $line);
            }
        }
        return $out !== [] ? $out : [$event('ended', 'the watch ended')];
    }

    private static function state(string $status): string
    {
        return ['completed' => 'done', 'failed' => 'failed'][trim($status)] ?? 'ended';
    }

    private static function tag(string $row, string $name): string
    {
        return preg_match('~<' . $name . '>(.*?)</' . $name . '>~s', $row, $m) === 1 ? trim($m[1]) : '';
    }

    /** One line with no colour codes of a terminal. */
    private static function clean(string $s): string
    {
        $s = (string)preg_replace('/\x1b?\[[0-9;]{1,8}m/', '', $s);
        return trim((string)preg_replace('/[\x00-\x1F\x7F\s]+/', ' ', $s));
    }
}
