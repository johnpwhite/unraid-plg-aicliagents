<?php
declare(strict_types=1);

/**
 * <module_context>
 *     <name>ForegroundWork</name>
 *     <description>Moves a running command of an agent to the background, so the agent can read a message (docs/specs/WEB_CHAT_MOVE_TO_BACKGROUND.md,
 *     Forgejo #1592). The screen of the agent says whether a command can move now. OpenCode 2 gets the call of its server, Claude Code one ctrl+b.</description>
 *     <dependencies>TmuxService (the screen and the key), Opencode2ServerClient (the call)</dependencies>
 *     <constraints>Called only by WebChatControlService and WebChatActivityService, for a person. No key is pressed when the screen does not show the text.</constraints>
 * </module_context>
 */

namespace AICliAgents\Services;

final class ForegroundWork
{
    /** What each agent writes on its screen while a command runs that can move. Compared without spaces and line breaks: a phone wraps the text. */
    private const HINTS = [
        'opencode2' => '/ctrl\+btomoverunningworktothebackground/i',
        'claude-code' => '/\(ctrl\+b(?:ctrl\+b|twice)?torun(?:in)?(?:the)?background\)/i',
    ];
    private const MESSAGES = [
        'moved' => 'The command goes on in the background. The agent can read your messages now.',
        'sent' => 'The agent was asked to move the command to the background. It has not answered yet.',
        'nothing' => 'No command runs now that can move to the background.',
        'unavailable' => 'The plugin could not reach the agent. Open the terminal and press ctrl+b.',
    ];

    /** @var ?callable(string,string):string test seam: the plain text of the last rows of the screen */
    public static $screen = null;
    /** @var ?callable(string,string):bool test seam: press ctrl+b once */
    public static $press = null;
    /** @var ?callable(string,string,string):?int test seam: the answer code of the OpenCode 2 server for (workspace, conversation, folder), null when it was not called */
    public static $call = null;
    /** @var ?callable(int):void test seam: wait for microseconds */
    public static $wait = null;

    /**
     * Reads the screen now: two calls after each other can differ.
     * @phpstan-impure
     */
    public static function canMove(string $agent, string $workspaceId): bool
    {
        if (!isset(self::HINTS[$agent]) || $workspaceId === '') return false;
        try {
            $text = self::$screen !== null ? (string)(self::$screen)($agent, $workspaceId) : self::readScreen($agent, $workspaceId);
        } catch (\Throwable) {
            return false;
        }
        return self::hintIn($agent, $text);
    }

    /** PURE: does this screen show the text of the agent? */
    public static function hintIn(string $agent, string $screen): bool
    {
        $re = self::HINTS[$agent] ?? null;
        return $re !== null && preg_match($re, (string)preg_replace('/[\s\x{00A0}┃│]+/u', '', $screen)) === 1;
    }

    /**
     * @param array<string,mixed> $binding workspaceId, agent, conversationId, workspacePath
     * @return array{result:string,message:string} result: moved|sent|nothing|unavailable
     */
    public static function move(array $binding): array
    {
        $agent = (string)($binding['agent'] ?? '');
        $workspace = (string)($binding['workspaceId'] ?? '');
        // The look comes right before the key: without a command, ctrl+b does something else or nothing.
        if (!self::canMove($agent, $workspace)) return self::answer('nothing');
        if ($agent === 'opencode2') {
            $code = self::$call !== null
                ? (self::$call)($workspace, (string)($binding['conversationId'] ?? ''), (string)($binding['workspacePath'] ?? ''))
                : self::callServer($workspace, (string)($binding['conversationId'] ?? ''));
            if ($code === null || $code < 200 || $code > 299) return self::answer('unavailable');
        } else {
            $pressed = self::$press !== null ? (bool)(self::$press)($agent, $workspace) : TmuxService::pressBackgroundKey($agent, $workspace);
            if (!$pressed) return self::answer('unavailable');
        }
        foreach ([700000, 1300000] as $us) {
            if (self::$wait !== null) (self::$wait)($us); else usleep($us);
            if (!self::canMove($agent, $workspace)) return self::answer('moved');
        }
        return self::answer('sent');
    }

    private static function callServer(string $workspace, string $conversation): ?int
    {
        if (preg_match('/^ses_[A-Za-z0-9]{8,64}$/D', $conversation) !== 1) return null;
        $server = Opencode2ServerClient::find($workspace);
        if ($server === null) return null;
        $r = Opencode2ServerClient::fetch('POST', (int)$server['port'], (string)$server['password'], '/api/session/' . rawurlencode($conversation) . '/background', null);
        return $r === null ? null : (int)($r['status'] ?? 0);
    }

    private static function readScreen(string $agent, string $workspace): string
    {
        $raw = TmuxService::capturePaneTail($agent, $workspace, 40);
        return $raw === null ? '' : TmuxService::plainPaneText($raw, $agent);
    }

    /** @return array{result:string,message:string} */
    private static function answer(string $result): array
    {
        return ['result' => $result, 'message' => self::MESSAGES[$result]];
    }
}
