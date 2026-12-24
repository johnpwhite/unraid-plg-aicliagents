<?php
declare(strict_types=1);

/**
 * <module_context>
 *     <name>QuestionForm</name>
 *     <description>The pure rules for one question form of an agent (docs/specs/WEB_CHAT_QUESTIONS.md, "Kinds of fields" and "What each
 *     field sends"). fromServer() turns the form as OpenCode 2 gave it into the public question of the chat page: plain text only, the
 *     choices as numbers, the limits as plain fields. toAnswer() turns the choices of the person back into the real values, from the
 *     form that the server has just read, so the browser cannot send a value that was not offered. stampOf() names the exact form.</description>
 *     <dependencies>None. It reads no server, no setting and no file. The text cleaner (for example the secret mask) comes in as a callback.</dependencies>
 *     <constraints>A form with a part that the page does not know is never shown in part: it is not showable and holds text only. The
 *     pattern of the agent is never run here, because a bad pattern can block PHP. Every text of the agent leaves as plain text without
 *     control characters and direction characters. Limits: 20 fields, 50 choices for each field, 64 KiB for each form.</constraints>
 * </module_context>
 */

namespace AICliAgents\Services;

final class QuestionForm
{
    public const MAX_FIELDS = 20;
    public const MAX_OPTIONS = 50;
    public const MAX_FORM_BYTES = 65536;
    public const MAX_OWN = 4000;
    private const MAX_TEXT = 4000;

    /** @var array<string,string> the type of the agent => the type of the page */
    private const TYPES = ['multiselect' => 'choices', 'number' => 'number', 'integer' => 'integer', 'boolean' => 'yesno', 'external' => 'link'];
    private const FORMATS = ['email', 'uri', 'date', 'date-time'];

    /** The exact form: SHA-256 in hex of its JSON. The answer is checked against it just before it is sent. */
    public static function stampOf(array $form): string
    {
        $json = json_encode($form, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        return hash('sha256', is_string($json) ? $json : '');
    }

    /** Control characters (except tab and line break), direction characters and bad UTF-8 are removed. */
    public static function plain(string $text): string
    {
        if (!mb_check_encoding($text, 'UTF-8')) $text = (string)mb_scrub($text, 'UTF-8');
        $text = (string)preg_replace('/[\x00-\x08\x0B-\x1F\x7F]/', '', $text);
        $text = (string)preg_replace('/[\x{200E}\x{200F}\x{202A}-\x{202E}\x{2066}-\x{2069}]/u', '', $text);
        return $text;
    }

    /**
     * The public question (the contract `ChatQuestion`, without `from`).
     *
     * @param array<string,mixed> $form the form as GET /api/form gave it
     * @param ?callable $clean fn(string): string, for example the secret mask. It sees every text of the agent.
     * @return array<string,mixed>
     */
    public static function fromServer(array $form, ?callable $clean = null): array
    {
        $text = self::cleaner($clean);
        $parsed = self::parse($form);
        $kind = (is_array($form['metadata'] ?? null) && ($form['metadata']['kind'] ?? null) === 'question') ? 'question' : 'other';
        $base = [
            'questionId' => is_string($form['id'] ?? null) ? $form['id'] : '',
            'stamp' => self::stampOf($form),
            'kind' => $kind,
            'title' => $text(self::str($form['title'] ?? '')),
        ];
        if (!$parsed['ok']) {
            return $base + ['showable' => false, 'text' => self::plainText($form, $clean), 'canSend' => false, 'why' => 'unknown_part', 'fields' => []];
        }
        $fields = [];
        $link = false;
        foreach ($parsed['fields'] as $f) {
            if ($f['hidden']) continue;
            if ($f['type'] === 'link') $link = true;
            $fields[] = self::publicField($f, $parsed['fields'], $text);
        }
        return $base + ['showable' => true, 'text' => '', 'canSend' => !$link, 'why' => $link ? 'link' : '', 'fields' => $fields];
    }

    /**
     * The text of a form for a card that has no fields: the title of each field, its text and its choices, one block for each field.
     */
    public static function plainText(array $form, ?callable $clean = null): string
    {
        $text = self::cleaner($clean);
        $blocks = [];
        $fields = is_array($form['fields'] ?? null) ? array_slice(array_values($form['fields']), 0, self::MAX_FIELDS) : [];
        foreach ($fields as $field) {
            if (!is_array($field)) continue;
            $lines = [];
            foreach (['title', 'description'] as $key) {
                $t = trim($text(self::str($field[$key] ?? '')));
                if ($t !== '') $lines[] = $t;
            }
            if (is_array($field['options'] ?? null)) {
                foreach (array_slice(array_values($field['options']), 0, self::MAX_OPTIONS) as $option) {
                    if (!is_array($option)) continue;
                    $label = trim($text(self::str($option['label'] ?? ($option['value'] ?? ''))));
                    $more = trim($text(self::str($option['description'] ?? '')));
                    if ($label !== '') $lines[] = '- ' . $label . ($more !== '' ? ': ' . $more : '');
                }
            }
            if ($lines !== []) $blocks[] = implode("\n", $lines);
        }
        $out = implode("\n\n", $blocks);
        return mb_strlen($out) > self::MAX_OWN ? mb_substr($out, 0, self::MAX_OWN - 1) . "\u{2026}" : $out;
    }

    /**
     * The values for the answer of the agent, from the choices of the person.
     *
     * @param array<string,mixed> $form the form as the server gave it just now (the real values)
     * @param array<string,mixed> $answers ChatAnswers: the key of a field => {choices:int[],own:string} or {value}
     * @return array{ok:bool,answer:array<string,mixed>,fieldErrors:array<string,string>}
     */
    public static function toAnswer(array $form, array $answers): array
    {
        $parsed = self::parse($form);
        if (!$parsed['ok']) return ['ok' => false, 'answer' => [], 'fieldErrors' => []];
        $fields = $parsed['fields'];
        foreach ($fields as $f) {
            if ($f['type'] === 'link') return ['ok' => false, 'answer' => [], 'fieldErrors' => []];
        }
        $errors = [];
        $values = [];
        foreach ($fields as $f) {
            if ($f['hidden'] || !array_key_exists($f['key'], $answers)) continue;
            $one = self::valueOf($f, $answers[$f['key']], $errors);
            if ($one !== null) $values[$f['key']] = $one;
        }
        $byKey = [];
        foreach ($fields as $f) $byKey[$f['key']] = $f;
        $visible = [];
        $answer = [];
        foreach ($fields as $f) {
            if (!self::isVisible($f, $byKey, $values, $visible, [])) continue;
            $key = $f['key'];
            if (isset($errors[$key])) continue;
            if (!array_key_exists($key, $values)) {
                if ($f['required']) $errors[$key] = 'This question needs an answer.';
                continue;
            }
            $value = $values[$key];
            $error = self::limitError($f, $value);
            if ($error !== '') {
                $errors[$key] = $error;
                continue;
            }
            $answer[$key] = $value;
        }
        // A field that was not visible (or has an answer error that does not show) never goes out.
        foreach ($errors as $key => $_) {
            if (!($visible[$key] ?? false)) unset($errors[$key]);
        }
        return ['ok' => $errors === [], 'answer' => $errors === [] ? $answer : [], 'fieldErrors' => $errors];
    }

    // ---------------------------------------------------------------------------------------------------- parsing

    /**
     * @param array<string,mixed> $form
     * @return array{ok:bool,fields:list<array<string,mixed>>}
     */
    private static function parse(array $form): array
    {
        $fail = ['ok' => false, 'fields' => []];
        $raw = $form['fields'] ?? null;
        if (!is_array($raw) || $raw === [] || !array_is_list($raw) || count($raw) > self::MAX_FIELDS) return $fail;
        $json = json_encode($form, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if (!is_string($json) || strlen($json) > self::MAX_FORM_BYTES) return $fail;
        $fields = [];
        $seen = [];
        foreach ($raw as $field) {
            $f = is_array($field) ? self::parseField($field) : null;
            if ($f === null || isset($seen[$f['key']])) return $fail;
            $seen[$f['key']] = true;
            $fields[] = $f;
        }
        // A condition names a field that exists and shows, and that is not a list of choices.
        $byKey = [];
        foreach ($fields as $f) $byKey[$f['key']] = $f;
        foreach ($fields as $f) {
            foreach ($f['when'] as $cond) {
                $ref = $byKey[$cond['key']] ?? null;
                if ($ref === null || $ref['hidden'] || $ref['key'] === $f['key'] || in_array($ref['type'], ['choices', 'link'], true)) return $fail;
            }
        }
        return ['ok' => true, 'fields' => $fields];
    }

    /**
     * @param array<string,mixed> $field
     * @return ?array<string,mixed> null: a part that the page does not know
     */
    private static function parseField(array $field): ?array
    {
        $key = $field['key'] ?? null;
        $type = $field['type'] ?? null;
        if (!is_string($key) || $key === '' || strlen($key) > 200 || !is_string($type)) return null;
        $hidden = ($field['hidden'] ?? false) === true;
        $required = ($field['required'] ?? false) === true;
        $options = [];
        $own = false;
        if ($type === 'string') {
            if (is_array($field['options'] ?? null) && $field['options'] !== []) {
                $options = self::parseOptions($field['options']);
                if ($options === null) return null;
                $mapped = 'choice';
                $own = ($field['custom'] ?? false) === true;
            } else {
                $mapped = 'text';
            }
        } elseif (isset(self::TYPES[$type])) {
            $mapped = self::TYPES[$type];
            if ($type === 'multiselect') {
                $options = self::parseOptions($field['options'] ?? null);
                if ($options === null || $options === []) return null;
                $own = ($field['custom'] ?? false) === true;
            }
        } else {
            return null;
        }
        $format = '';
        if ($mapped === 'text' && array_key_exists('format', $field)) {
            if (!is_string($field['format']) || !in_array($field['format'], self::FORMATS, true)) return null;
            $format = $field['format'];
        }
        $url = '';
        if ($mapped === 'link') {
            $u = $field['url'] ?? null;
            if (!is_string($u) || strlen($u) > 2000 || preg_match('~^https?://[^/?#@\\\\\s\x00-\x1F\x7F]+([/?#][^\s\x00-\x1F\x7F]*)?$~iD', $u) !== 1) return null;
            $url = $u;
        }
        $when = [];
        if (array_key_exists('when', $field)) {
            if (!is_array($field['when']) || !array_is_list($field['when']) || count($field['when']) > 1) return null;
            foreach ($field['when'] as $cond) {
                if (!is_array($cond) || !is_string($cond['key'] ?? null) || !in_array($cond['op'] ?? null, ['eq', 'neq'], true)) return null;
                if (!array_key_exists('value', $cond) || !(is_string($cond['value']) || is_int($cond['value']) || is_float($cond['value']) || is_bool($cond['value']))) return null;
                $when[] = ['key' => $cond['key'], 'op' => $cond['op'], 'value' => $cond['value']];
            }
        }
        $isChoice = $mapped === 'choices';
        $isNumber = $mapped === 'number' || $mapped === 'integer';
        $default = $field['default'] ?? null;
        if ($required && $hidden && $default === null) return null;
        return [
            'key' => $key,
            'type' => $mapped,
            'title' => self::str($field['title'] ?? ''),
            'text' => self::str($field['description'] ?? ''),
            'placeholder' => ($mapped === 'text' || $mapped === 'choice') ? self::str($field['placeholder'] ?? '') : '',
            'required' => $required,
            'hidden' => $hidden,
            'options' => $options,
            'own' => $own,
            'min' => $isChoice ? self::wholeLimit($field['minItems'] ?? null) : ($isNumber ? self::numberLimit($field['minimum'] ?? null) : null),
            'max' => $isChoice ? self::wholeLimit($field['maxItems'] ?? null) : ($isNumber ? self::numberLimit($field['maximum'] ?? null) : null),
            'minLength' => $mapped === 'text' ? self::wholeLimit($field['minLength'] ?? null) : null,
            'maxLength' => $mapped === 'text' ? self::wholeLimit($field['maxLength'] ?? null) : null,
            'format' => $format,
            'url' => $url,
            'when' => $when,
            'default' => $default,
        ];
    }

    /**
     * @param mixed $options
     * @return ?list<array{value:string,label:string,text:string}>
     */
    private static function parseOptions($options): ?array
    {
        if (!is_array($options) || !array_is_list($options) || count($options) > self::MAX_OPTIONS) return null;
        $out = [];
        foreach ($options as $option) {
            if (!is_array($option) || !is_string($option['value'] ?? null)) return null;
            $out[] = [
                'value' => $option['value'],
                'label' => is_string($option['label'] ?? null) ? $option['label'] : $option['value'],
                'text' => self::str($option['description'] ?? ''),
            ];
        }
        return $out;
    }

    /** A whole limit (a number of choices or characters), or null. */
    private static function wholeLimit($value): ?int
    {
        return is_int($value) && $value >= 0 ? $value : null;
    }

    /** A number limit, or null. NaN and Infinity (as numbers or as the words of the agent) are no limit. */
    private static function numberLimit($value)
    {
        if (is_int($value)) return $value;
        if (is_float($value) && is_finite($value)) return $value;
        return null;
    }

    /** @param mixed $v */
    private static function str($v): string
    {
        return is_string($v) ? $v : '';
    }

    // ----------------------------------------------------------------------------------------------- public shape

    /**
     * @param array<string,mixed> $f
     * @param list<array<string,mixed>> $all
     * @return array<string,mixed>
     */
    private static function publicField(array $f, array $all, callable $text): array
    {
        $options = [];
        foreach ($f['options'] as $o) $options[] = ['label' => $text($o['label']), 'text' => $text($o['text'])];
        return [
            'key' => $f['key'],
            'type' => $f['type'],
            'title' => $text($f['title']),
            'text' => $text($f['text']),
            'placeholder' => $text($f['placeholder']),
            'required' => $f['required'],
            'options' => $options,
            'own' => $f['own'],
            'min' => $f['min'],
            'max' => $f['max'],
            'minLength' => $f['minLength'],
            'maxLength' => $f['maxLength'],
            'format' => $f['format'],
            'url' => $f['url'],
            'when' => self::publicWhen($f, $all),
            'preset' => self::preset($f),
        ];
    }

    /** @return ?array{key:string,op:string,choice?:int,value?:string|int|float|bool} */
    private static function publicWhen(array $f, array $all): ?array
    {
        if ($f['when'] === []) return null;
        $cond = $f['when'][0];
        $ref = null;
        foreach ($all as $other) {
            if ($other['key'] === $cond['key']) $ref = $other;
        }
        if ($ref !== null && $ref['type'] === 'choice') {
            $index = -1;
            foreach ($ref['options'] as $i => $o) {
                if ($o['value'] === $cond['value']) { $index = $i; break; }
            }
            return ['key' => $cond['key'], 'op' => $cond['op'], 'choice' => $index];
        }
        return ['key' => $cond['key'], 'op' => $cond['op'], 'value' => $cond['value']];
    }

    /** @return ?array<string,mixed> the default of the agent as a ChatAnswer */
    private static function preset(array $f): ?array
    {
        $d = $f['default'];
        if ($d === null) return null;
        switch ($f['type']) {
            case 'choice':
                if (!is_string($d)) return null;
                foreach ($f['options'] as $i => $o) {
                    if ($o['value'] === $d) return ['choices' => [$i], 'own' => ''];
                }
                return $f['own'] ? ['choices' => [], 'own' => $d] : null;
            case 'choices':
                if (!is_array($d)) return null;
                $picked = [];
                $own = '';
                foreach ($d as $v) {
                    if (!is_string($v)) continue;
                    $hit = false;
                    foreach ($f['options'] as $i => $o) {
                        if ($o['value'] === $v) { $picked[$i] = $i; $hit = true; break; }
                    }
                    if (!$hit && $f['own'] && $own === '') $own = $v;
                }
                ksort($picked);
                return $picked === [] && $own === '' ? null : ['choices' => array_values($picked), 'own' => $own];
            case 'text':
                return is_string($d) ? ['value' => $d] : null;
            case 'number':
            case 'integer':
                return (is_int($d) || (is_float($d) && is_finite($d))) ? ['value' => $d] : null;
            case 'yesno':
                return is_bool($d) ? ['value' => $d] : null;
        }
        return null;
    }

    // ------------------------------------------------------------------------------------------------- answering

    /**
     * The real value of one field from the answer of the person, before the limits. Null: no answer. A wrong shape sets an error.
     *
     * @param array<string,mixed> $f
     * @param mixed $a
     * @param array<string,string> $errors
     * @return string|int|float|bool|list<string>|null
     */
    private static function valueOf(array $f, $a, array &$errors)
    {
        $key = $f['key'];
        $bad = static function (string $why) use ($key, &$errors): ?bool {
            $errors[$key] = $why;
            return null;
        };
        if (!is_array($a)) return $bad('This answer could not be read. Choose it again.');
        switch ($f['type']) {
            case 'choice':
            case 'choices':
                $choices = $a['choices'] ?? [];
                $own = $a['own'] ?? '';
                if (!is_array($choices) || !is_string($own)) return $bad('This answer could not be read. Choose it again.');
                $picked = [];
                foreach ($choices as $n) {
                    if (!is_int($n) || $n < 0 || $n >= count($f['options']) || isset($picked[$n])) return $bad('Choose an answer from the list.');
                    $picked[$n] = $n;
                }
                ksort($picked);
                if ($own !== '' && !$f['own']) return $bad('Choose an answer from the list.');
                if ($own !== '') {
                    $why = self::ownError($own);
                    if ($why !== '') return $bad($why);
                }
                if ($f['type'] === 'choice') {
                    if (count($picked) > 1 || ($picked !== [] && $own !== '')) return $bad('Choose one answer.');
                    if ($picked !== []) return $f['options'][array_key_first($picked)]['value'];
                    return $own !== '' ? $own : null;
                }
                $list = [];
                foreach ($picked as $n) $list[] = $f['options'][$n]['value'];
                if ($own !== '') $list[] = $own;
                return $list === [] ? null : $list;
            case 'text':
                $v = $a['value'] ?? null;
                if ($v === null) return null;
                if (!is_string($v)) return $bad('This answer could not be read. Enter it again.');
                if (trim($v) === '') return null;
                $why = self::ownError($v);
                return $why !== '' ? $bad($why) : $v;
            case 'number':
            case 'integer':
                $v = $a['value'] ?? null;
                if ($v === null || $v === '') return null;
                $whole = $f['type'] === 'integer';
                if (!(is_int($v) || is_float($v)) || (is_float($v) && !is_finite($v))) return $bad($whole ? 'Enter a whole number.' : 'Enter a number.');
                if ($whole && is_float($v)) {
                    if (floor($v) !== $v || abs($v) > 9.0e15) return $bad('Enter a whole number.');
                    $v = (int)$v;
                }
                return $v;
            case 'yesno':
                $v = $a['value'] ?? null;
                if ($v === null) return null;
                return is_bool($v) ? $v : $bad('Choose Yes or No.');
        }
        return null;
    }

    /** The words for a text that cannot go out, or ''. */
    private static function ownError(string $text): string
    {
        if (!mb_check_encoding($text, 'UTF-8')) return 'Remove the special characters from this answer.';
        if (preg_match('/[\x00-\x08\x0B-\x1F\x7F]/', $text) === 1) return 'Remove the special characters from this answer.';
        if (mb_strlen($text) > self::MAX_OWN) return 'Use ' . self::MAX_OWN . ' characters or fewer.';
        return '';
    }

    /** The words for a value that breaks a limit of the form, or ''. */
    private static function limitError(array $f, $value): string
    {
        switch ($f['type']) {
            case 'choices':
                $n = is_array($value) ? count($value) : 0;
                if ($f['min'] !== null && $n < $f['min']) return 'Choose at least ' . $f['min'] . '.';
                if ($f['max'] !== null && $n > $f['max']) return 'Choose at most ' . $f['max'] . '.';
                return '';
            case 'text':
                $n = mb_strlen((string)$value);
                if ($f['minLength'] !== null && $n < $f['minLength']) return 'Use at least ' . $f['minLength'] . ' characters.';
                if ($f['maxLength'] !== null && $n > $f['maxLength']) return 'Use ' . $f['maxLength'] . ' characters or fewer.';
                return '';
            case 'number':
            case 'integer':
                $below = $f['min'] !== null && $value < $f['min'];
                $above = $f['max'] !== null && $value > $f['max'];
                if (!$below && !$above) return '';
                if ($f['min'] !== null && $f['max'] !== null) return 'Enter a number from ' . self::num($f['min']) . ' to ' . self::num($f['max']) . '.';
                return $below ? 'Enter a number of ' . self::num($f['min']) . ' or more.' : 'Enter a number of ' . self::num($f['max']) . ' or less.';
        }
        return '';
    }

    /** @param int|float $n */
    private static function num($n): string
    {
        if (is_int($n) || (floor($n) === $n && abs($n) < 1.0e15)) return (string)(int)$n;
        return rtrim(rtrim(sprintf('%.10F', $n), '0'), '.');
    }

    /**
     * Does the field show? Its condition is checked against the real value of the other field, and that field must show too.
     *
     * @param array<string,mixed> $f
     * @param array<string,array<string,mixed>> $byKey
     * @param array<string,mixed> $values
     * @param array<string,bool> $memo
     * @param array<string,bool> $path the fields that are being checked (a loop never shows)
     */
    private static function isVisible(array $f, array $byKey, array $values, array &$memo, array $path): bool
    {
        $key = $f['key'];
        if (isset($memo[$key])) return $memo[$key];
        if (isset($path[$key])) return false;
        if ($f['hidden']) return $memo[$key] = false;
        $show = true;
        foreach ($f['when'] as $cond) {
            $ref = $byKey[$cond['key']] ?? null;
            $actual = null;
            if ($ref !== null && self::isVisible($ref, $byKey, $values, $memo, $path + [$key => true])) {
                $actual = $values[$cond['key']] ?? null;
            }
            $equal = $actual !== null && self::same($actual, $cond['value']);
            if ($cond['op'] === 'eq' ? !$equal : $equal) $show = false;
        }
        return $memo[$key] = $show;
    }

    /** @param mixed $a @param mixed $b */
    private static function same($a, $b): bool
    {
        if ((is_int($a) || is_float($a)) && (is_int($b) || is_float($b))) return (float)$a === (float)$b;
        return $a === $b;
    }

    // ------------------------------------------------------------------------------------------------------ text

    /** @return callable(string):string */
    private static function cleaner(?callable $clean): callable
    {
        return static function (string $t) use ($clean): string {
            $t = self::plain($t);
            if ($clean !== null) $t = self::plain((string)$clean($t));
            return mb_strlen($t) > self::MAX_TEXT ? mb_substr($t, 0, self::MAX_TEXT - 1) . "\u{2026}" : $t;
        };
    }
}
