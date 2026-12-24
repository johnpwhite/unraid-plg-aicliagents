<?php
/**
 * <module_context>
 *     <name>ChatGoalCommand</name>
 *     <description>The command "/goal" in the chat (docs/specs/WEB_CHAT_GOAL.md, Forgejo #1483). A goal tells an agent to keep working until
 *     the goal is met. This class knows which agents have the command, which sub-commands each one has, how a typed text reads (a goal text
 *     or one of the words pause, resume, clear, edit), the plain words of a refusal, and the second step of the command list (`args`).</description>
 *     <dependencies>None. It is pure: no screen, no server, no config.</dependencies>
 *     <constraints>The facts of the table of agents were measured live on 24 Dec 2026 (the spec); Qwen Code is from its program text and not tried live. A sub-command
 *     word is only the whole text after "/goal": "/goal clear the cache" is a goal text. A text that this class refuses is never sent to an agent:
 *     it would reach the model as words (R9). Texts of a goal are plain text and never Markdown.</constraints>
 * </module_context>
 */

namespace AICliAgents\Services;

final class ChatGoalCommand
{
    /** @var ?\Closure test seam: fn(string $agentId): bool, replaces the look at the commands of the Config Hub */
    public static ?\Closure $hubHasGoalForTests = null;

    public const COMMAND = '/goal';
    public const HELP = 'Keep working until a goal is met.';
    /** The words that act on a goal. Any other text after "/goal" is the goal text. */
    public const WORDS = ['pause', 'resume', 'clear', 'edit'];

    /** The agents that have the command, and the words of each that the chat sends (the others are refused). Qwen Code was not tried live. */
    private const AGENTS = [
        'opencode2' => ['pause', 'resume', 'clear'],
        'codex-cli' => ['pause', 'resume', 'clear'],
        'claude-code' => ['clear'],
        'qwen-code' => ['pause', 'resume', 'clear'],
    ];

    /** The name of each agent in plain English, for the words of a refusal. */
    private const NAMES = [
        'opencode2' => 'OpenCode 2', 'codex-cli' => 'Codex', 'claude-code' => 'Claude Code', 'qwen-code' => 'Qwen Code',
        'gemini-cli' => 'Gemini CLI', 'opencode' => 'OpenCode', 'kilocode' => 'Kilo Code', 'muse-code' => 'Muse Code',
        'copilot-cli' => 'GitHub Copilot', 'goose' => 'Goose', 'grok-build' => 'Grok Build', 'kimi-code' => 'Kimi Code',
        'factory-cli' => 'Factory CLI', 'nanocoder' => 'NanoCoder', 'pi-coder' => 'Pi Coder', 'antigravity-cli' => 'Antigravity CLI',
    ];

    private const ARG_TEXT = [
        'pause' => ['Pause', 'Stop working on the goal. Keep it for later.'],
        'resume' => ['Resume', 'Go on with the goal that was paused.'],
        'clear' => ['Clear', 'Remove the goal.'],
    ];

    /**
     * True when the first word of the text is "/goal" (any case), whatever follows. The text is read with the clean-up of ChatCommandPolicy
     * (invisible characters, a no-break space, a space in front), so "/goal" + no-break space is a goal, as the check of the level sees it.
     */
    public static function isGoal(string $text): bool
    {
        $t = ChatCommandPolicy::normalised($text);
        return $t !== null && preg_match('~^/goal(?=\s|$)~iuD', $t) === 1;
    }

    /** True when the Config Hub gives this agent a command named goal (a command of the person, not the /goal of the agent). */
    public static function hubHasGoal(string $agentId): bool
    {
        if (self::$hubHasGoalForTests !== null) return (bool)(self::$hubHasGoalForTests)($agentId);
        try {
            if (!in_array($agentId, Hub\HubStore::getCommandsTargets(), true)) return false;
            return in_array('goal', array_map('strval', array_keys(Hub\HubStore::listCommands())), true);
        } catch (\Throwable) {
            return false;
        }
    }

    /** True for an agent that has the command. */
    public static function supports(string $agentId): bool
    {
        return isset(self::AGENTS[$agentId]);
    }

    /** The agent in plain English ("Codex"); a kind that is not known reads "This agent". */
    public static function agentName(string $agentId): string
    {
        return self::NAMES[$agentId] ?? 'This agent';
    }

    /**
     * How a text after "/goal" reads. `sub` is: none (nothing after it), set (a goal text), or one of WORDS (the whole text is that
     * word). `objective` is the goal text of a set, trimmed (line breaks inside stay).
     *
     * @return array{sub:string,objective:string}
     */
    public static function parse(string $text): array
    {
        if (!self::isGoal($text)) return ['sub' => 'none', 'objective' => ''];
        // The words of the person are cut at the start only: an invisible character inside the goal (an emoji joiner) stays.
        $rest = (string)preg_replace('~^[\s\p{Z}\p{Cf}\p{Cc}]*/\p{Cf}*g\p{Cf}*o\p{Cf}*a\p{Cf}*l~iu', '', $text);
        $rest = (string)preg_replace('~^[\s\p{Z}]+|[\s\p{Z}]+$~uD', '', $rest);
        if ($rest === '') return ['sub' => 'none', 'objective' => ''];
        $word = strtolower(trim((string)ChatCommandPolicy::normalised($rest)));
        if (in_array($word, self::WORDS, true)) return ['sub' => $word, 'objective' => ''];
        return ['sub' => 'set', 'objective' => $rest];
    }

    /**
     * The text that goes to the agent, built from parse(): "/goal clear" for "/Goal Clear" or "/goal" + no-break space + "clear", and
     * "/goal " + the goal text. The goal text is the words of the person and is not changed. A text that is no goal, and a goal for an
     * agent that has no /goal of its own (a command of the Config Hub), stays as it is.
     */
    public static function sentText(string $text, string $agentId = ''): string
    {
        if (!self::isGoal($text) || ($agentId !== '' && !self::supports($agentId))) return $text;
        $p = self::parse($text);
        if ($p['sub'] === 'none') return '/goal';
        return '/goal ' . ($p['sub'] === 'set' ? $p['objective'] : $p['sub']);
    }

    /**
     * The check at enqueue (R5, R9): null when the text may go to this agent, else the refusal in plain English. A refusal sends nothing.
     * The same words are the answer of the chat, so the agent is named.
     */
    public static function check(string $agentId, string $text): ?string
    {
        if (!self::isGoal($text)) return null;
        $name = self::agentName($agentId);
        if (!self::supports($agentId)) {
            // A command named goal in the Config Hub goes through as any other command of the Hub.
            if (self::hubHasGoal($agentId)) return null;
            return $name . ' has no /goal command. Nothing was sent.';
        }
        $p = self::parse($text);
        if ($p['sub'] === 'none') {
            $choices = array_values(array_filter(array_map(static fn(array $a): string => $a['name'] === '' ? '' : $a['label'], self::args($agentId))));
            $list = count($choices) > 1 ? implode(', ', array_slice($choices, 0, -1)) . ' or ' . end($choices) : (string)($choices[0] ?? '');
            return $name . ' needs the goal after /goal. Type /goal and your goal, or choose ' . $list . '.';
        }
        if ($p['sub'] === 'edit') {
            return $name . ' changes a goal in its own window. Open the terminal and type /goal edit there. Nothing was sent.';
        }
        if ($p['sub'] !== 'set' && !in_array($p['sub'], self::AGENTS[$agentId], true)) {
            return $name . ' has no ' . $p['sub'] . ' for a goal. Nothing was sent.';
        }
        // Claude Code types the lines of a goal. A goal that is too tall for the check of its input box would stay unsent in the box.
        if ($agentId === 'claude-code' && $p['sub'] === 'set' && TmuxService::claudeLinePlan(self::sentText($text), true)['mode'] !== 'type') {
            return $name . ' takes a goal of about ' . TmuxService::TYPED_MAX_ROWS . ' lines from the chat. Shorten it, or type it in the terminal. Nothing was sent.';
        }
        return null;
    }

    /**
     * The second step of the command list: what a person can choose after "/goal" for this agent. `send` true: the choice goes at once;
     * false: the choice puts the command and a space in the box. `name` is the word that follows the command ('' for the goal text).
     *
     * @return list<array{name:string,label:string,help:string,send:bool}>
     */
    public static function args(string $agentId): array
    {
        if (!self::supports($agentId)) return [];
        $out = [['name' => '', 'label' => 'Set a goal…', 'help' => 'Write what the agent must reach. It goes on until it is done.', 'send' => false]];
        foreach (self::AGENTS[$agentId] as $word) {
            $out[] = ['name' => $word, 'label' => self::ARG_TEXT[$word][0], 'help' => self::ARG_TEXT[$word][1], 'send' => true];
        }
        return $out;
    }

    /** The first words of a goal for a grey line: one line, at most 60 characters, plain text. */
    public static function firstWords(string $objective, int $max = 60): string
    {
        $one = trim((string)preg_replace('/[\s\p{Cc}\p{Cf}]+/u', ' ', $objective));
        if (mb_strlen($one) <= $max) return $one;
        return rtrim(mb_substr($one, 0, $max - 1)) . '…';
    }

    /** The grey line for a goal that was set. The text is plain: the caller masks it as other notices. */
    public static function setLine(string $objective): string
    {
        $words = self::firstWords($objective);
        return $words === '' ? 'Goal set' : 'Goal set: "' . $words . '"';
    }

    /** The grey line for an action on a goal: pause, resume or clear. */
    public static function actionLine(string $sub): string
    {
        return ['pause' => 'Goal paused', 'resume' => 'Goal resumed', 'clear' => 'Goal cleared', 'met' => 'Goal met'][$sub] ?? 'Goal changed';
    }
}
