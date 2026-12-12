<?php
declare(strict_types=1);

namespace AICliAgents\Services;

/**
 * #1283 (John, 11 Dec 2026): the argument guard of every MCP tool call (Relay and admin). Pure.
 *
 * A small model called relay_send_direct_message with a short `summary` and the real text in an argument `message`
 * that the tool does not have. The server dropped the unknown argument without a word and sent half a message. Now an
 * unknown argument, or a missing required one, is refused with one plain sentence that names the right argument, and
 * nothing runs. Keys that start with "_" (protocol metadata) are ignored. Spec: docs/specs/MCP_ARGUMENT_GUARD.md.
 */
final class McpArgumentGuard
{
    /** Words a model uses for the whole text of a message, request or event. */
    private const TEXT_WORDS = ['message', 'text', 'body', 'content', 'details', 'detail', 'msg', 'description', 'note_text'];

    /**
     * @param list<array<string,mixed>> $definitions the tool list of the server (name + inputSchema)
     * @param array<string,mixed> $args
     * @return string|null the refusal, or null when the call may run (an unknown tool is left to the dispatcher)
     */
    public static function check(array $definitions, string $name, array $args): ?string
    {
        $schema = null;
        foreach ($definitions as $d) {
            if (is_array($d) && (string)($d['name'] ?? '') === $name) { $schema = is_array($d['inputSchema'] ?? null) ? $d['inputSchema'] : []; break; }
        }
        if ($schema === null) return null;
        $props = $schema['properties'] ?? [];
        $known = is_array($props) ? array_map('strval', array_keys($props)) : [];
        $required = is_array($schema['required'] ?? null) ? array_map('strval', $schema['required']) : [];
        $listed = $known === [] ? 'It takes no arguments.' : 'Its arguments are: ' . implode(', ', $known) . '.';

        foreach (array_keys($args) as $k) {
            $k = (string)$k;
            if ($k === '' || $k[0] === '_' || in_array($k, $known, true)) continue;
            $hint = self::hint($k, $known);
            return "$name has no argument '$k'. $listed" . ($hint !== '' ? " $hint" : '') . ' Nothing was done. Call it again with the right argument.';
        }
        foreach ($required as $r) {
            if (!array_key_exists($r, $args) || (is_string($args[$r]) && trim($args[$r]) === '')) {
                $what = $r === 'summary' ? " (the WHOLE text, not a title)" : '';
                return "$name needs the argument '$r'$what. $listed Nothing was done.";
            }
        }
        return null;
    }

    /** @param list<string> $known */
    private static function hint(string $bad, array $known): string
    {
        $low = strtolower($bad);
        if (in_array($low, self::TEXT_WORDS, true) && in_array('summary', $known, true)) {
            return "Put the whole text in 'summary' (it is the full message, up to 2048 bytes; there is no separate body field).";
        }
        $best = ''; $dist = 3;
        foreach ($known as $k) {
            // A shortened or lengthened name ("recipient_session" for "recipient_session_id") is a near miss too.
            if (strlen($low) >= 4 && (str_starts_with(strtolower($k), $low) || str_starts_with($low, strtolower($k)))) return "Did you mean '$k'?";
        }
        foreach ($known as $k) {
            $d = levenshtein($low, strtolower($k));
            if ($d < $dist) { $dist = $d; $best = $k; }
        }
        return $best !== '' ? "Did you mean '$best'?" : '';
    }
}
