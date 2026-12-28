<?php
/**
 * <module_context>
 *     <name>ClaudeChatAskHookProjector</name>
 *     <description>The Claude Code hook that lets a person answer a question in the chat (docs/specs/WEB_CHAT_CLAUDE_QUESTIONS.md, #1559). It owns ONE matcher
 *     group in hooks.PermissionRequest of the user-level ~/.claude/settings.json, found by the command text "aicli-chat-ask-hook.sh". The writing
 *     rules are those of ClaudeChatEventHookProjector. Official docs (28 Dec 2026): https://code.claude.com/docs/en/hooks, PermissionRequest.</description>
 *     <dependencies>ClaudeChatEventHookProjector</dependencies>
 *     <constraints>The hook waits for a person, so its time limit is long. Claude Code shows its own question at the same time.</constraints>
 * </module_context>
 */

namespace AICliAgents\Services\Hub;

class ClaudeChatAskHookProjector extends ClaudeChatEventHookProjector {

    const EVENTS = ['PermissionRequest'];
    const MARKER = 'aicli-chat-ask-hook.sh';
    /** A little more than the time that the hook itself waits. */
    const TIMEOUT = 600;

    public function label(): string     { return 'Claude Code (questions in the chat)'; }
    public function ledgerKey(): string { return '~/' . $this->relPath() . '#chat-asks'; }

    public static function keyFor(string $event): string {
        return 'hooks.' . $event . '.aicli-chat-ask-hook';
    }

    /** Its output is the answer, so stdout stays open. Any problem ends with no output and exit code 0: then only the terminal question counts. */
    public function command(string $event): string {
        return '[ "$AICLI_CHAT_EVENTS" = 1 ] && bash ' . escapeshellarg($this->srcDir() . '/scripts/' . self::MARKER) . ' 2>/dev/null; exit 0';
    }
}
