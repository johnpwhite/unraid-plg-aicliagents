<?php
/**
 * <module_context>
 *     <name>ChatSlashCatalog</name>
 *     <description>The list of slash commands that the chat page shows in its command palette (docs/specs/WEB_CHAT_VIEW.md,
 *     "Command palette", Forgejo #1405). A fixed list for each agent kind, plus the commands of Config Hub when the agent is a
 *     target of the Hub commands. The level of the workspace filters the list: All, Safe commands only (HelperCommandLevel::SAFE_SLASH
 *     through ChatCommandPolicy) or None. The palette is only a help: ChatCommandPolicy::check() decides on the server for every send.</description>
 *     <dependencies>ChatCommandPolicy (levels, safe and confirm lists), HubStore (command names and targets).</dependencies>
 *     <constraints>A name comes from the fixed list or from a Hub file name that matches NAME_RE. It never comes from text that an agent wrote or from a screen read.
 *     The fixed entries are not yet checked live on prod02 (spec W2-6, live check).</constraints>
 * </module_context>
 */

namespace AICliAgents\Services;

final class ChatSlashCatalog
{
    private const NAME_RE = '/^[A-Za-z0-9_-]{1,64}$/D';

    /** The commands that every agent kind has. */
    private const COMMON = [
        ['/help', 'Show what the agent can do.', 'view'],
    ];

    /**
     * The fixed list of each agent kind: name, one line of help, kind. The list is the documented built-in commands of the
     * agent. A kind that is not here gets only the common list.
     */
    private const BY_AGENT = [
        'claude-code' => [
            ['/btw', 'Ask a side question while the agent works.', 'other'],
            ['/status', 'Show the agent status.', 'view'],
            ['/usage', 'Show the plan usage.', 'view'],
            ['/context', 'Show how full the context is.', 'view'],
            ['/model', 'Choose the model.', 'model'],
            ['/effort', 'Choose the effort level.', 'model'],
            ['/compact', 'Shorten the conversation to free room.', 'conversation'],
            ['/clear', 'Start a new conversation.', 'conversation'],
            ['/resume', 'Open another conversation.', 'session'],
            ['/logout', 'Sign the agent out.', 'session'],
            ['/exit', 'Close the agent.', 'session'],
        ],
        'codex-cli' => [
            ['/btw', 'Ask a side question while the agent works.', 'other'],
            ['/status', 'Show the agent status.', 'view'],
            ['/model', 'Choose the model and effort.', 'model'],
            ['/compact', 'Shorten the conversation to free room.', 'conversation'],
            ['/new', 'Start a new conversation.', 'conversation'],
            ['/resume', 'Open another conversation.', 'session'],
            ['/quit', 'Close the agent.', 'session'],
            ['/exit', 'Close the agent.', 'session'],
        ],
        'gemini-cli' => [
            ['/stats', 'Show the usage of this conversation.', 'view'],
            ['/model', 'Choose the model.', 'model'],
            ['/clear', 'Clear the screen and the conversation.', 'conversation'],
            ['/compact', 'Shorten the conversation to free room.', 'conversation'],
            ['/resume', 'Open another conversation.', 'session'],
            ['/quit', 'Close the agent.', 'session'],
            ['/exit', 'Close the agent.', 'session'],
        ],
        'opencode' => [
            ['/models', 'Choose the model.', 'model'],
            ['/new', 'Start a new conversation.', 'conversation'],
            ['/compact', 'Shorten the conversation to free room.', 'conversation'],
            ['/exit', 'Close the agent.', 'session'],
        ],
        'opencode2' => [
            ['/btw', 'Ask a side question while the agent works.', 'other'],
            ['/models', 'Choose the model.', 'model'],
            ['/new', 'Start a new conversation.', 'conversation'],
            ['/compact', 'Shorten the conversation to free room.', 'conversation'],
            ['/exit', 'Close the agent.', 'session'],
        ],
        'kilocode' => [
            ['/models', 'Choose the model.', 'model'],
            ['/new', 'Start a new conversation.', 'conversation'],
            ['/compact', 'Shorten the conversation to free room.', 'conversation'],
            ['/exit', 'Close the agent.', 'session'],
        ],
        'muse-code' => [
            ['/models', 'Choose the model.', 'model'],
            ['/new', 'Start a new conversation.', 'conversation'],
            ['/exit', 'Close the agent.', 'session'],
        ],
    ];

    /**
     * #1581: the commands of an agent that take a free text after the name, seen in the installed program. Claude Code: "/compact <optional custom
     * summarization instructions>". For every other agent the text would be lost, or would reach the model as words, so it is not offered.
     */
    private const TAKES_TEXT = ['claude-code' => ['/compact']];

    /**
     * The commands for one workspace, as chat_commands returns them.
     *
     * @return list<array{name:string,help:string,kind:string,source:string,confirm:bool,effect:string,takesText?:bool,args?:list<array{name:string,label:string,help:string,send:bool}>}>
     */
    public static function commands(string $workspaceId, string $agentId, string $level): array
    {
        $names = [];
        $targeted = false;
        try {
            $targeted = in_array($agentId, Hub\HubStore::getCommandsTargets(), true);
            if ($targeted) $names = array_map('strval', array_keys(Hub\HubStore::listCommands()));
        } catch (\Throwable $e) {
            $names = [];
            $targeted = false;
        }
        return self::build($agentId, $level, $names, $targeted);
    }

    /**
     * Pure: the list for an agent kind and a level.
     *
     * @param list<string> $hubNames        file names of the Config Hub commands, without the slash
     * @param bool         $hubTargeted     true when the agent is a target of the Hub commands
     * @return list<array{name:string,help:string,kind:string,source:string,confirm:bool,effect:string,takesText?:bool,args?:list<array{name:string,label:string,help:string,send:bool}>}>
     */
    public static function build(string $agentId, string $level, array $hubNames, bool $hubTargeted): array
    {
        if ($level === 'none') return [];
        $out = [];
        $seen = [];
        foreach (array_merge(self::COMMON, self::BY_AGENT[$agentId] ?? []) as [$name, $help, $kind]) {
            if (isset($seen[$name])) continue;
            $seen[$name] = true;
            $out[] = ['name' => $name, 'help' => $help, 'kind' => $kind, 'source' => 'agent', 'confirm' => self::confirms($name), 'effect' => self::effectIfConfirm($name)]
                + (in_array($name, self::TAKES_TEXT[$agentId] ?? [], true) ? ['takesText' => true] : []);
        }
        // WEB_CHAT_GOAL.md R1, R2: /goal for the four agents that have it, with its second step (args).
        if (ChatGoalCommand::supports($agentId) && !isset($seen[ChatGoalCommand::COMMAND])) {
            $seen[ChatGoalCommand::COMMAND] = true;
            $out[] = ['name' => ChatGoalCommand::COMMAND, 'help' => ChatGoalCommand::HELP, 'kind' => 'other', 'source' => 'agent', 'confirm' => false, 'effect' => '',
                'args' => ChatGoalCommand::args($agentId)];
        }
        if ($hubTargeted) {
            foreach ($hubNames as $raw) {
                if (!is_string($raw) || preg_match(self::NAME_RE, $raw) !== 1) continue;
                $name = '/' . $raw;
                if (isset($seen[$name])) continue;
                $seen[$name] = true;
                $out[] = ['name' => $name, 'help' => 'A command from your Config Hub.', 'kind' => 'other', 'source' => 'hub', 'confirm' => self::confirms($name), 'effect' => self::effectIfConfirm($name)];
            }
        }
        if ($level === 'safe') {
            $out = array_values(array_filter($out, static fn(array $c): bool => in_array($c['name'], ChatCommandPolicy::SAFE_COMMANDS, true)));
        }
        return $out;
    }

    /** What a command does, in plain words, for the confirm step. The same words show in the palette and in the send confirm. */
    public const EFFECTS = [
        '/clear' => 'Starts a new, empty conversation. The agent forgets this one.',
        '/new' => 'Starts a new, empty conversation. The agent forgets this one.',
        '/reset' => 'Starts a new, empty conversation. The agent forgets this one.',
        '/exit' => 'Closes the agent. The workspace stays open; start the agent again to continue.',
        '/quit' => 'Closes the agent. The workspace stays open; start the agent again to continue.',
        '/q' => 'Closes the agent. The workspace stays open; start the agent again to continue.',
        '/logout' => 'Signs the agent out. You must log in again in the terminal.',
        '/compact' => 'Shortens the conversation to a summary. Older details are lost.',
        '/summarize' => 'Shortens the conversation to a summary. Older details are lost.',
        '/resume' => 'Switches to another saved conversation.',
        '/continue' => 'Switches to another saved conversation.',
        '/sessions' => 'Switches to another saved conversation.',
        '/undo' => 'Changes the last step of the conversation.',
        '/redo' => 'Changes the last step of the conversation.',
    ];
    public const EFFECT_UNKNOWN = 'This command can change or end the conversation.';

    /** The plain words for the effect of one command (first word, with the slash). A command that is not in the map gets the general text. */
    public static function effectFor(string $name): string
    {
        return self::EFFECTS[strtolower($name)] ?? self::EFFECT_UNKNOWN;
    }

    private static function effectIfConfirm(string $name): string
    {
        return self::confirms($name) ? self::effectFor($name) : '';
    }

    private static function confirms(string $name): bool
    {
        return in_array($name, ChatCommandPolicy::CONFIRM_COMMANDS, true);
    }
}
