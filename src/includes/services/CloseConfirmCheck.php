<?php
/**
 * <module_context>
 *     <name>CloseConfirmCheck</name>
 *     <description>Tells whether an agent still has background work that a close would stop.
 *     Two signals, both from the agent's own screen, both per agent in the registry:
 *     (1) the PASSIVE footer, read before any key is sent (`close_busy_patterns`, for example
 *     Claude Code's "auto mode on · 1 shell · ↓ to manage"); (2) the confirmation MENU that the
 *     second Ctrl-C opens (`close_confirm_patterns`, "The following will stop when you exit:").
 *     Pure: it reads screen texts and returns the agent's own words. Spec:
 *     docs/specs/CLOSE_CONFIRMATION_CHECK.md (#1286).</description>
 *     <dependencies>AgentRegistry (the per-agent patterns).</dependencies>
 *     <constraints>No I/O except reading the registry defaults. No generic keyword pattern: a
 *     redrawn transcript line must never refuse a close. An agent with no patterns is never
 *     refused (today's behaviour).</constraints>
 * </module_context>
 */

namespace AICliAgents\Services;

class CloseConfirmCheck
{
    /** Without a prompt box on the screen, the footer is the last lines of the screen. */
    public const FOOTER_LINES = 3;

    /** With a prompt box, the footer is the rows below its bottom rule, and no more than this many. */
    public const FOOTER_REGION_MAX = 8;

    /** The log line cuts the last screen line to this length. */
    public const LOG_LINE = 200;

    /** A menu line counts as new only in the bottom rows of the screen. */
    public const MENU_LINES = 15;

    /** The agent's own words are cut to this length in a message. */
    public const MAX_LINE = 160;

    /**
     * PASSIVE: the background work the footer shows, or null. Reads the last FOOTER_LINES non-empty lines.
     * A pattern has two groups: the count and the kind ("shell", "task").
     *
     * @return array{count:int,kind:string,what:string,items:list<string>}|null
     */
    public static function busyFooter(string $screen, string $agentId): ?array
    {
        $patterns = self::patterns($agentId, 'close_busy_patterns');
        if ($patterns === []) return null;
        foreach (array_reverse(self::footerLines($screen)) as $line) {
            foreach ($patterns as $re) {
                if (@preg_match($re, $line, $m) === 1) {
                    $count = (int)($m[1] ?? 0);
                    $kind = strtolower(rtrim((string)($m[2] ?? 'task'), 'sS'));
                    if ($count < 1) continue;
                    $kind = $kind !== '' ? $kind : 'task';
                    return [
                        'count' => $count,
                        'kind'  => $kind,
                        'what'  => $count . ' background ' . $kind . ($count === 1 ? '' : 's'),
                        'items' => self::listedItems($screen),
                    ];
                }
            }
        }
        return null;
    }

    /**
     * The footer rows of a screen, in screen order. Real screens of Claude Code (2.1.340, #1286) have a prompt box
     * (a rule, the prompt, a rule) with the footer below it, and then up to three more rows: the tmux hint, the
     * "/rc" mark and a wrapped line. So the footer is every non-blank row below the LAST rule (at most
     * FOOTER_REGION_MAX), and the transcript above the box can never match. A screen with no rule, or with nothing
     * below the last rule, uses its last FOOTER_LINES non-blank rows.
     *
     * @return list<string>
     */
    public static function footerLines(string $screen): array
    {
        $all = self::lines($screen);
        $rule = null;
        foreach ($all as $i => $line) {
            if (preg_match('/^[─━═]{10,}$/uD', $line) === 1) $rule = $i;
        }
        if ($rule !== null && $rule < count($all) - 1) return array_slice($all, $rule + 1, self::FOOTER_REGION_MAX);
        return array_slice($all, -self::FOOTER_LINES);
    }

    /**
     * What the check saw, for the log: whether the footer matched, and the footer rows it read (the non-blank rows
     * below the prompt box, joined with " | ", cut to LOG_LINE). Null for an agent with no patterns (nothing is
     * checked, nothing is logged).
     *
     * @return array{matched:bool,footer:string}|null
     */
    public static function describe(string $screen, string $agentId): ?array
    {
        if (self::patterns($agentId, 'close_busy_patterns') === []) return null;
        $rows = implode(' | ', self::footerLines($screen));
        if (mb_strlen($rows) > self::LOG_LINE) $rows = mb_substr($rows, 0, self::LOG_LINE - 1) . '…';
        return ['matched' => self::busyFooter($screen, $agentId) !== null, 'footer' => $rows];
    }

    /**
     * ACTIVE: the menu line the agent printed after a key, or null. A line counts only when it is NEW in the
     * bottom MENU_LINES rows compared with the previous screen, and matches a pattern of this agent.
     */
    public static function detect(string $before, string $after, string $agentId): ?string
    {
        $patterns = self::patterns($agentId, 'close_confirm_patterns');
        if ($patterns === []) return null;
        $seen = [];
        foreach (self::lines($before) as $line) $seen[$line] = true;
        foreach (array_slice(self::lines($after), -self::MENU_LINES) as $line) {
            if (isset($seen[$line])) continue;
            foreach ($patterns as $re) {
                if (@preg_match($re, $line) === 1) return self::cut($line);
            }
        }
        return null;
    }

    /**
     * The names of the running items the screen lists, for example "shell · sleep 900" (the menu of Claude Code).
     * Lines that start with a kind word, a middle dot and a name, in the bottom MENU_LINES rows.
     *
     * @return list<string>
     */
    public static function listedItems(string $screen): array
    {
        $items = [];
        foreach (array_slice(self::lines($screen), -self::MENU_LINES) as $line) {
            if (preg_match('/^(?:shell|task|agent|monitor|subagent)s? · \S/iu', $line) === 1) $items[] = self::cut($line);
        }
        return array_slice($items, 0, 5);
    }

    /**
     * The plain sentence for the person. $what is "1 background shell" or "background work"; $items are the names.
     * $action is the verb the person chose: 'restart', 'close' or 'upgrade'.
     *
     * @param list<string> $items
     */
    public static function message(string $agentName, string $what, array $items, string $action = 'restart'): string
    {
        $who = $agentName !== '' ? $agentName : 'The agent';
        $named = $items !== [] ? ' (' . implode('; ', array_map(static fn(string $i): string => preg_replace('/^\S+ · /u', '', $i) ?? $i, $items)) . ')' : '';
        $verb = $action === 'close' ? 'Closing' : ($action === 'upgrade' ? 'Upgrading' : 'Restarting');
        return $who . ' has ' . $what . ' running' . $named . '. ' . $verb . ' now stops it.';
    }

    /** @return list<string> the registry regexes of one kind for an agent */
    public static function patterns(string $agentId, string $key): array
    {
        $list = AgentRegistry::getDefaultAgents()[$agentId][$key] ?? [];
        return is_array($list) ? array_values(array_filter($list, 'is_string')) : [];
    }

    /** @return list<string> the non-empty lines, trimmed, in screen order */
    private static function lines(string $screen): array
    {
        $out = [];
        foreach (preg_split('/\R/', $screen) ?: [] as $raw) {
            $line = trim(preg_replace('/\s+/u', ' ', $raw) ?? '');
            if ($line !== '') $out[] = $line;
        }
        return $out;
    }

    private static function cut(string $line): string
    {
        return mb_strlen($line) > self::MAX_LINE ? mb_substr($line, 0, self::MAX_LINE - 1) . '…' : $line;
    }
}
