<?php
/**
 * <module_context>
 *     <name>SecretEnvCommand</name>
 *     <description>`admin-agent.php secret-env <workspace|self> -- <command>` (docs/specs/SECRET_REQUEST.md R10, #1284).
 *     It starts ONE command with some saved secrets of a workspace in the environment of that command. The agent that
 *     asked for a secret uses it at once this way, with no restart. John decided on 11 Dec 2026 which secrets: ONLY the
 *     names that a person filled for a request or let a request use from the workspace secrets or shared vault, and the
 *     names that a person switched on with "Agent may use this now" in the workspace secrets list. Every other saved
 *     secret keeps its protection. The agent CAN read
 *     such a value: the command that it runs can print it. The plugin does not promise otherwise.</description>
 *     <dependencies>SecretService (workspace secrets and the agent-facing shared vault), SecretRequestService (the usable names and the setting),
 *     CallerIdentity (the trusted caller), SpawnService (the record of a workspace), EnvService (names that are never passed).</dependencies>
 *     <constraints>The verb never prints a value itself. The output of the command passes through a filter that replaces each
 *     exact value (also its base64 and URL-encoded forms) with [secret], so an accidental print does not reach the transcript;
 *     it is a safety net, not a boundary. An agent can name only its own workspace. Only root in a process with no workspace
 *     behind it, with no claimed id and no redirected state folder, can name another workspace. A usable name that has no
 *     value here is an error that names it, never a silent gap. The exit code of the command is the exit code of the verb.</constraints>
 * </module_context>
 */

namespace AICliAgents\Services;

final class SecretEnvCommand {

    public const REDACTED = '[secret]';
    /** The exit code when the verb itself refuses or fails (not the code of the command). */
    public const EXIT_REFUSED = 126;
    public const EXIT_NOT_FOUND = 127;
    /** A value shorter than this is not filtered (the same rule as SecretGuardService::MIN_VAULT_MATCH_LEN). */
    public const MIN_FILTER_LEN = 6;
    /** Seconds of silence after which held bytes are written out. */
    public const IDLE_FLUSH_SECONDS = 1;

    /** Test seam, honoured under PHPUnit only: true lets the cross-workspace form pass, false refuses it. @var bool|null */
    public static ?bool $crossForTests = null;

    /**
     * Pure. May this process name another workspace? Only root, with no workspace claimed and none above it in the
     * process tree, with the state folder at its live place, and not in test mode.
     * @param array{uid:int,claimed:string,derived:string,stateRootEnv:string,testMode:bool} $f
     */
    public static function crossAllowed(array $f): bool {
        return $f['uid'] === 0 && $f['claimed'] === '' && $f['derived'] === '' && $f['stateRootEnv'] === '' && !$f['testMode'];
    }

    public static function crossAllowedNow(): bool {
        if (defined('AICLI_TEST_TMP') && self::$crossForTests !== null) return self::$crossForTests;
        $uid = function_exists('posix_geteuid') ? (int)posix_geteuid() : -1;
        return self::crossAllowed([
            'uid' => $uid,
            'claimed' => CallerIdentity::claimedId(),
            'derived' => CallerIdentity::derivedId(),
            'stateRootEnv' => trim((string)(getenv('AICLI_STATE_ROOT') ?: '')),
            'testMode' => SecretPaths::testMode(),
        ]);
    }

    /**
     * Decide which workspace the command may use.
     * @return array{record:array<string,mixed>}|array{error:string}
     */
    public static function resolve(string $target, string $callerId): array {
        $target = trim($target);
        if ($target === '') return ['error' => 'Name a workspace, or use self. Usage: secret-env <workspace|self> -- <command>'];
        if ($target === 'self') {
            if ($callerId === '') return ['error' => 'self works only inside an agent workspace. Name the workspace id.'];
            $target = $callerId;
        }
        if ($callerId !== '' && $target !== $callerId) {
            return ['error' => 'An agent can use the secrets of its own workspace only.'];
        }
        if ($callerId === '' && !self::crossAllowedNow()) {
            return ['error' => 'Only root in a shell outside any workspace can name another workspace. Use self.'];
        }
        $record = SpawnService::findRecord($target);
        if ($record === null) return ['error' => "There is no workspace with id '$target'."];
        return ['record' => $record];
    }

    /**
     * The values that the command gets: the usable names of the workspace (or the names asked for), each with its saved value.
     * A name that is not usable, or has no value here, is an error that names it.
     * @param array<string,mixed> $record
     * @param list<string> $only names asked for with --name (empty: every usable name)
     * @return array{env:array<string,string>}|array{error:string}
     */
    public static function plan(array $record, array $only = []): array {
        if (!SecretRequestService::allowedFor($record)) {
            return ['error' => 'Agents may not ask for secrets in this workspace, so secret-env is off here. A person can allow it in the workspace dialog.'];
        }
        $id = (string)($record['id'] ?? '');
        $usable = SecretRequestService::usableNames($id);
        $names = $only === [] ? $usable : $only;
        if ($names === []) {
            return ['error' => 'No secret is usable here. Ask the person with aicli_request_secret, or a person can switch on "Agent may use this now" for a secret in the workspace secrets.'];
        }
        $notUsable = array_values(array_diff($names, $usable));
        if ($notUsable !== []) {
            return ['error' => 'Not usable by the agent: ' . implode(', ', $notUsable) . '. The person must fill a request for it, or switch on "Agent may use this now".'];
        }
        $store = SecretService::getWorkspaceSecrets((string)($record['path'] ?? ''), (string)($record['agentId'] ?? ''));
        $vault = SecretService::getAgentFacingSecrets();
        $env = [];
        $missing = [];
        $blocked = [];
        foreach ($names as $n) {
            if (EnvService::isLoaderKey($n) || EnvService::isReservedKey($n)) { $blocked[] = $n; continue; }
            $v = $store[$n] ?? null;
            if ($v === null || (string)$v === '') $v = $vault[$n] ?? null;
            if ($v === null || (string)$v === '') { $missing[] = $n; continue; }
            $env[$n] = (string)$v;
        }
        if ($blocked !== []) return ['error' => 'The shell or the plugin keeps these names for itself, so they are not passed: ' . implode(', ', $blocked) . '.'];
        if ($missing !== []) {
            return ['error' => 'No value here for: ' . implode(', ', $missing) . '. They are marked usable. If this workspace runs with a protected copy of its secrets, '
                . 'the copy is made when the workspace starts, so they are usable after the next start of this workspace.'];
        }
        return ['env' => $env];
    }

    /**
     * Write out the bytes held back for one stream (through the filter) and clear them.
     * @param array<int,string> $carry
     * @param resource $sink
     * @param list<string> $needles
     */
    private static function flushCarry(array &$carry, int $i, $sink, array $needles): void {
        if ((string)($carry[$i] ?? '') !== '') fwrite($sink, self::redact((string)$carry[$i], $needles));
        $carry[$i] = '';
    }

    /** The forms of a value that the output filter replaces: raw, base64 (with and without padding, URL-safe too) and URL-encoded. @param list<string> $values @return list<string> longest first */
    public static function needles(array $values): array {
        $out = [];
        foreach ($values as $v) {
            if (strlen($v) < self::MIN_FILTER_LEN) continue;
            $b64 = base64_encode($v);
            $forms = [$v, $b64, rtrim($b64, '='), strtr($b64, '+/', '-_'), rtrim(strtr($b64, '+/', '-_'), '='), urlencode($v), rawurlencode($v)];
            foreach ($forms as $f) if (strlen($f) >= self::MIN_FILTER_LEN) $out[$f] = true;
        }
        $keys = array_map('strval', array_keys($out));
        usort($keys, static fn($a, $b) => strlen($b) <=> strlen($a));
        return $keys;
    }

    /** Replace each needle in $text. @param list<string> $needles */
    public static function redact(string $text, array $needles): string {
        if ($needles === []) return $text;
        return str_replace($needles, self::REDACTED, $text);
    }

    /**
     * Run the command. Returns its exit code. Output goes to $out and $err (default STDOUT and STDERR) through the filter.
     * @param list<string> $command
     * @param list<string> $only names asked for (empty: every usable name)
     * @param resource|null $out
     * @param resource|null $err
     * @param resource|null $in
     */
    public static function run(string $target, array $command, string $callerId, &$message = null, $out = null, $err = null, $in = null, array $only = []): int {
        $out = $out ?? STDOUT;
        $err = $err ?? STDERR;
        $in = $in ?? STDIN;
        $message = '';
        if ($command === [] || (string)$command[0] === '') {
            $message = 'Give a command after --. Usage: secret-env <workspace|self> [--name=NAME ...] -- <command>';
            return self::EXIT_REFUSED;
        }
        $res = self::resolve($target, $callerId);
        if (isset($res['error'])) { $message = $res['error']; return self::EXIT_REFUSED; }
        $plan = self::plan($res['record'], $only);
        if (isset($plan['error'])) { $message = $plan['error']; return self::EXIT_REFUSED; }
        $secrets = $plan['env'];
        $env = [];
        foreach (array_merge(getenv() ?: [], $_ENV) as $k => $v) if (is_string($k) && is_scalar($v)) $env[$k] = (string)$v;
        foreach ($secrets as $k => $v) $env[$k] = $v;

        $proc = @proc_open($command, [0 => $in, 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $env);
        if (!is_resource($proc)) {
            $message = 'The command could not be started.';
            return self::EXIT_NOT_FOUND;
        }
        $needles = self::needles(array_values($secrets));
        $maxLen = 0;
        foreach ($needles as $n) $maxLen = max($maxLen, strlen($n));
        /** @var array<int,string> $carry the bytes held back for each stream */
        $carry = [1 => '', 2 => ''];
        $open = [1 => $pipes[1], 2 => $pipes[2]];
        $sinks = [1 => $out, 2 => $err];
        foreach ($open as $p) stream_set_blocking($p, false);
        while ($open !== []) {
            $r = array_values($open);
            $w = null; $x = null;
            $n = @stream_select($r, $w, $x, self::IDLE_FLUSH_SECONDS);
            if ($n === false) { foreach (array_keys($open) as $i) self::flushCarry($carry, $i, $sinks[$i], $needles); break; }
            if ($n === 0) { foreach (array_keys($open) as $i) self::flushCarry($carry, $i, $sinks[$i], $needles); continue; }   // idle: the held bytes are written out
            foreach ($r as $stream) {
                $i = array_search($stream, $open, true);
                $chunk = (string)fread($stream, 8192);
                if ($chunk === '' && feof($stream)) {
                    self::flushCarry($carry, $i, $sinks[$i], $needles);
                    fclose($stream);
                    unset($open[$i]);
                    continue;
                }
                // Filter the whole buffer first, then hold back its last bytes: a value may be split across two reads.
                $buf = self::redact($carry[$i] . $chunk, $needles);
                $keep = $maxLen > 1 ? min(strlen($buf), $maxLen - 1) : 0;
                $emit = substr($buf, 0, strlen($buf) - $keep);
                $carry[$i] = $keep > 0 ? substr($buf, strlen($buf) - $keep) : '';
                if ($emit !== '') fwrite($sinks[$i], $emit);
            }
        }
        foreach ($open as $i => $stream) { self::flushCarry($carry, $i, $sinks[$i], $needles); @fclose($stream); }
        $code = proc_close($proc);
        return $code < 0 ? 1 : $code;
    }
}
