<?php
/**
 * <module_context>
 *     <name>CodexRemoteCommand</name>
 *     <description>The classifier of the forced command for a ChatGPT Remote (Codex) SSH key (docs/specs/CODEX_REMOTE_APP.md R6, #974). It reads the text that the phone sent (SSH_ORIGINAL_COMMAND) as untrusted data and returns ONE of five fixed verdict words: posix_probe, version_probe, server_check, proxy or refused. The text is compared with the captured allowlist, character for character. The text is never run, never passed to a shell and never put in a log.</description>
 *     <dependencies>None.</dependencies>
 *     <constraints>Pure. No eval, no shell, no process. The caller (src/scripts/codex-remote-command.sh) acts on the verdict word only, with fixed commands. A refusal carries a short hash and the length of the text, never the text. The allowlist for the version probe, the server check and the proxy request is in src/scripts/codex-remote-commands.json (the captured texts); an empty list refuses that type.</constraints>
 * </module_context>
 */

namespace AICliAgents\Services;

final class CodexRemoteCommand {

    public const POSIX_PROBE   = 'posix_probe';
    public const VERSION_PROBE = 'version_probe';
    public const SERVER_CHECK  = 'server_check';
    public const PROXY         = 'proxy';
    public const REFUSED       = 'refused';

    /** The verdict words that the forced command script accepts. Anything else is a refusal there. */
    public const VERDICTS = [self::POSIX_PROBE, self::VERSION_PROBE, self::SERVER_CHECK, self::PROXY, self::REFUSED];

    /** The longest text that is compared at all. A longer text is refused without a comparison. */
    public const MAX_LENGTH = 8192;

    /** The fixed answer of the POSIX shell probe. */
    public const POSIX_PROBE_REPLY = "\n__CODEX_REMOTE_POSIX_SHELL_READY__\nLinux\n";

    /**
     * #974 (captured 21 Nov 2026): the proxy request carries a new marker ID on every connection and expects that
     * marker back, with no newline, before the proxy starts. The classifier replaces exactly one marker ID with
     * PROXY_MARKER_SLOT and compares the whole text with the stored template; the ID must be a UUID.
     */
    public const PROXY_MARKER_PATTERN = '/__CODEX_REMOTE_PROXY_STDOUT_MARKER_([0-9A-F]{8}-[0-9A-F]{4}-[0-9A-F]{4}-[0-9A-F]{4}-[0-9A-F]{12})__/';
    public const PROXY_MARKER_SLOT = '__CODEX_REMOTE_PROXY_STDOUT_MARKER_{UUID}__';

    /**
     * The captured POSIX shell-ready probe, byte for byte, as the ChatGPT app sends it over SSH (captured on prod02,
     * 21 Nov 2026, #974). The spec once listed it without the shell quoting ('"'"'), and that text never matched.
     */
    private const POSIX_PROBE_TEXT = <<<'TXT'
/bin/sh -c 'export PATH=/usr/bin:/bin; printf '"'"'\n%s\n'"'"' '"'"'__CODEX_REMOTE_POSIX_SHELL_READY__'"'"'; uname -s'
TXT;

    /** The path of the file with the captured texts of the other three types. */
    public static function allowlistPath(): string {
        return dirname(__DIR__, 2) . '/scripts/codex-remote-commands.json';
    }

    /**
     * The allowlist: verdict word => list of exact texts. The POSIX probe is built in. The other types come from the
     * JSON file (or $override in a test). A missing or damaged file gives empty lists: those types are refused.
     * @return array<string,list<string>>
     */
    public static function allowlist(?array $override = null): array {
        $lists = [
            self::POSIX_PROBE => [self::POSIX_PROBE_TEXT],
            self::VERSION_PROBE => [],
            self::SERVER_CHECK => [],
            self::PROXY => [],
        ];
        $data = $override;
        if ($data === null) {
            $raw = @file_get_contents(self::allowlistPath());
            $data = is_string($raw) ? json_decode($raw, true) : null;
        }
        if (is_array($data)) {
            foreach ($lists as $type => $already) {
                $more = $data[$type] ?? [];
                if (!is_array($more)) continue;
                foreach ($more as $text) {
                    if (is_string($text) && $text !== '') $lists[$type][] = $text;
                }
            }
        }
        return $lists;
    }

    /**
     * Classify one command text. $command is null when the client sent no command at all (a shell request).
     * @param array<string,list<string>>|null $override test seam: the allowlist
     * @return array{verdict:string,hash:string,length:int,marker?:string}
     */
    public static function classify(?string $command, ?array $override = null): array {
        $length = $command === null ? 0 : strlen($command);
        $hash = $command === null ? '' : substr(hash('sha256', $command), 0, 16);
        $refused = ['verdict' => self::REFUSED, 'hash' => $hash, 'length' => $length];
        if ($command === null || $command === '' || $length > self::MAX_LENGTH) return $refused;
        // #974: the proxy text is compared with the marker ID replaced by the slot; exactly one marker is allowed.
        $proxyText = null;
        $marker = '';
        if (preg_match_all(self::PROXY_MARKER_PATTERN, $command, $m) === 1) {
            $marker = $m[1][0];
            $proxyText = (string)preg_replace(self::PROXY_MARKER_PATTERN, self::PROXY_MARKER_SLOT, $command, 1);
        }
        foreach (self::allowlist($override) as $type => $texts) {
            $candidate = $type === self::PROXY ? $proxyText : $command;
            if ($candidate === null) continue;
            foreach ($texts as $text) {
                if (hash_equals($text, $candidate)) {
                    $v = ['verdict' => $type, 'hash' => $hash, 'length' => $length];
                    if ($type === self::PROXY) $v['marker'] = '__CODEX_REMOTE_PROXY_STDOUT_MARKER_' . $marker . '__';
                    return $v;
                }
            }
        }
        return $refused;
    }

    /** The one line that a refusal puts in the log: a hash and a length, never the text. */
    public static function refusalSummary(array $verdict): string {
        return 'refused command sha256:' . (string)($verdict['hash'] ?? '') . ' length:' . (int)($verdict['length'] ?? 0);
    }
}
