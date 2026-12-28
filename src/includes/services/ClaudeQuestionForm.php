<?php
/**
 * <module_context>
 *     <name>ClaudeQuestionForm</name>
 *     <description>A question of the question tool of Claude Code (AskUserQuestion) in the shape of a question form, and the answer of the person in the
 *     shape that Claude Code reads (docs/specs/WEB_CHAT_CLAUDE_QUESTIONS.md, #1559). So the chat has one card and one set of checks for every agent.</description>
 *     <dependencies>None. QuestionForm reads the form.</dependencies>
 *     <constraints>Pure. Official shape: https://code.claude.com/docs/en/hooks, AskUserQuestion and PermissionRequest decision control.</constraints>
 * </module_context>
 */

declare(strict_types=1);

namespace AICliAgents\Services;

final class ClaudeQuestionForm
{
    public const PREFIX = 'frm_';

    /**
     * @param array{id:string,tool:string,input:array<string,mixed>,at:int} $ask
     * @return ?array<string,mixed> null when it is no question that the card can show
     */
    public static function form(array $ask, string $conversationId): ?array
    {
        $questions = $ask['input']['questions'] ?? null;
        if ($ask['tool'] !== ClaudeAskCards::QUESTION_TOOL || !is_array($questions) || !array_is_list($questions) || $questions === []) return null;
        $fields = [];
        $seen = [];
        foreach ($questions as $i => $q) {
            $text = is_array($q) && is_string($q['question'] ?? null) ? $q['question'] : '';
            // The answer goes back under the text of the question, so two equal texts cannot both have an answer.
            if ($text === '' || isset($seen[$text]) || !is_array($q['options'] ?? null)) return null;
            $seen[$text] = true;
            $options = [];
            foreach ($q['options'] as $o) {
                if (!is_array($o) || !is_string($o['label'] ?? null) || $o['label'] === '') return null;
                $options[] = ['value' => $o['label'], 'label' => $o['label']] + (is_string($o['description'] ?? null) && $o['description'] !== '' ? ['description' => $o['description']] : []);
            }
            $fields[] = ['key' => 'q' . $i, 'title' => is_string($q['header'] ?? null) ? $q['header'] : '', 'description' => $text,
                'type' => !empty($q['multiSelect']) ? 'multiselect' : 'string', 'options' => $options, 'custom' => true, 'required' => true];
        }
        return ['id' => self::PREFIX . $ask['id'], 'sessionID' => $conversationId, 'title' => 'Questions', 'metadata' => ['kind' => 'question'], 'fields' => $fields];
    }

    /**
     * The `decision` of the hook for the checked values of the form.
     * @param array{id:string,tool:string,input:array<string,mixed>,at:int} $ask
     * @param array<string,mixed> $values field key => a text or a list of texts
     * @return array<string,mixed>
     */
    public static function decision(array $ask, array $values): array
    {
        $answers = [];
        foreach ($ask['input']['questions'] as $i => $q) {
            $value = $values['q' . $i] ?? null;
            if ($value !== null) $answers[$q['question']] = is_array($value) ? implode(', ', array_map('strval', $value)) : (string)$value;
        }
        return ['behavior' => 'allow', 'updatedInput' => ['answers' => $answers] + $ask['input']];
    }
}
