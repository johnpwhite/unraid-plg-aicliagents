<?php
/**
 * <module_context>
 *     <name>ClaudeAskCards</name>
 *     <description>A permission question of Claude Code in words for the card of the chat, and the answer of a person in the words of the hook
 *     (docs/specs/WEB_CHAT_CLAUDE_QUESTIONS.md, #1559).</description>
 *     <dependencies>ChatToolSummary hides secrets as in the rest of the chat.</dependencies>
 *     <constraints>Pure. A text that is too long for the card can only be declined there: a person never allows what the card does not show.</constraints>
 * </module_context>
 */

declare(strict_types=1);

namespace AICliAgents\Services;

final class ClaudeAskCards
{
    public const MAX_DETAIL = 20000;
    /** Its own question tool has its own card with choices. */
    public const QUESTION_TOOL = 'AskUserQuestion';

    /**
     * @param array{id:string,tool:string,input:array<string,mixed>,at:int} $ask
     * @return ?array{requestId:string,method:string,title:string,detail:string,cwd:string,grantRoot:string,at:int,decisions:list<array{value:string,label:string}>}
     */
    public static function card(array $ask): ?array
    {
        if ($ask['tool'] === self::QUESTION_TOOL) return null;
        [$title, $detail] = self::words($ask['tool'], $ask['input']);
        $detail = ChatToolSummary::mask($detail);
        $decisions = [['value' => 'accept', 'label' => 'Yes'], ['value' => 'decline', 'label' => 'No']];
        if (mb_strlen($detail) > self::MAX_DETAIL) {
            $detail = mb_substr($detail, 0, self::MAX_DETAIL) . "\n\nThe rest is too long to show here. Open the terminal to read all of it and to say Yes.";
            array_shift($decisions);
        }
        return ['requestId' => $ask['id'], 'method' => 'claude/PermissionRequest', 'title' => ChatToolSummary::mask($title), 'detail' => $detail,
            'cwd' => '', 'grantRoot' => '', 'at' => $ask['at'], 'decisions' => $decisions];
    }

    /**
     * The `decision` of the hook for the answer of a person, or null for an answer that the card did not offer.
     * @param array{id:string,tool:string,input:array<string,mixed>,at:int} $ask
     * @return ?array<string,mixed>
     */
    public static function decision(array $ask, string $answer): ?array
    {
        $card = self::card($ask);
        if ($card === null || !in_array($answer, array_column($card['decisions'], 'value'), true)) return null;
        if ($answer === 'decline') return ['behavior' => 'deny', 'message' => 'A person answered No in the chat.'];
        // Claude Code needs the input back for a plan (hooks documentation, PermissionRequest decision control).
        return ['behavior' => 'allow'] + ($ask['tool'] === 'ExitPlanMode' ? ['updatedInput' => $ask['input'] === [] ? new \stdClass() : $ask['input']] : []);
    }

    /** @param array<string,mixed> $input @return array{0:string,1:string} */
    private static function words(string $tool, array $input): array
    {
        $text = static fn(string $key): string => is_string($input[$key] ?? null) ? trim((string)$input[$key]) : '';
        $file = $text('file_path') !== '' ? $text('file_path') : $text('notebook_path');
        switch ($tool) {
            case 'Bash':
            case 'Monitor':
                return [$text('description') !== '' ? $text('description') : 'Run a command', $text('command')];
            case 'Edit':
                return ["Change the file $file", "Old text:\n" . $text('old_string') . "\n\nNew text:\n" . $text('new_string')];
            case 'Write':
                return ["Write the file $file", $text('content')];
            case 'Read':
                return ["Read the file $file", $file];
            case 'WebFetch':
                return ['Open a web page', $text('url')];
            case 'ExitPlanMode':
                return ['Start the work with this plan?', $text('plan')];
        }
        $json = json_encode($input, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR);
        return ['Use the tool ' . $tool, $input === [] ? '' : (string)$json];
    }
}
