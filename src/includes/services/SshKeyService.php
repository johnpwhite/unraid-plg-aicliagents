<?php
/**
 * <module_context>
 *     <name>SshKeyService</name>
 *     <description>Manages forced-command SSH key entries in authorized_keys for the configured plugin user. Keys are tagged # aicli-managed. A JSON sidecar on Flash (/boot/config/plugins/unraid-aicliagents/ssh_keys.json) persists label, fingerprint, date, os_hint, and pubkey for root persistence and non-root rebuildOnBoot.</description>
 *     <dependencies>ConfigService, AtomicWriteService</dependencies>
 *     <constraints>Static methods only. NEVER use shell_exec — all subprocess calls use proc_open with array args. Under 150 lines.</constraints>
 * </module_context>
 */

namespace AICliAgents\Services;

class SshKeyService {

    private const ATTACH_SCRIPT = '/usr/local/emhttp/plugins/unraid-aicliagents/src/scripts/ssh-attach.sh';
    private const VALID_TYPES   = ['ssh-ed25519','ssh-rsa','ecdsa-sha2-nistp256','ecdsa-sha2-nistp384','ecdsa-sha2-nistp521','sk-ssh-ed25519@openssh.com','sk-ecdsa-sha2-nistp256@openssh.com'];

    // ---------- Public API ----------

    public static function addKey(string $pubkey, string $label, string $userAgent): array {
        $pubkey = self::normalisePubkey($pubkey) ?? '';
        if ($pubkey === '') {
            return ['status' => 'error', 'message' => 'Invalid public key format'];
        }
        $fp = self::getFingerprint($pubkey);
        if ($fp === '') {
            return ['status' => 'error', 'message' => 'Could not compute fingerprint — is openssh-client installed?'];
        }
        // Sidecar is the source of truth for "is this fingerprint registered" — the
        // SHA256: fingerprint string lives in the JSON, never in authorized_keys
        // (which only has the raw pubkey bytes). An earlier substring scan of
        // authorized_keys could not match the fingerprint and silently allowed
        // duplicate lines — hence the sidecar lookup below.
        if (self::hasKey($fp)) {
            return ['status' => 'error', 'message' => 'Key already registered'];
        }
        $authKeys = self::getAuthorizedKeysPath();
        self::ensureSshDir($authKeys);
        $existing = file_exists($authKeys) ? (string)file_get_contents($authKeys) : '';
        $line = 'command="' . self::ATTACH_SCRIPT . '",no-port-forwarding,no-X11-forwarding,no-agent-forwarding,no-pty ' . $pubkey . ' # aicli-managed' . "\n";
        if ($existing !== '' && substr($existing, -1) !== "\n") $existing .= "\n"; // never glue onto an unterminated last line
        AtomicWriteService::write($authKeys, $existing . $line);
        $sidecar      = self::readSidecar();
        $sidecar[$fp] = ['label' => $label, 'fingerprint' => $fp, 'date' => date('Y-m-d'), 'os_hint' => self::osHint($userAgent), 'pubkey' => $pubkey];
        self::writeSidecar($sidecar);
        LifecycleLogService::log(LifecycleLogService::LEVEL_INFO, 'ssh_keys', 'ssh_key_added', ['label' => $label, 'fingerprint' => $fp, 'os_hint' => self::osHint($userAgent)]);
        return ['status' => 'ok', 'fingerprint' => $fp];
    }

    public static function removeKey(string $fingerprint): void {
        // The fingerprint string (SHA256:abc…) is never present in authorized_keys —
        // only the raw pubkey bytes are. Look up the pubkey from the sidecar and use
        // THAT to find matching lines. Previous str_contains($line, $fingerprint)
        // never matched, so removed keys stayed valid on the server.
        $sidecar = self::readSidecar();
        $pubkey  = $sidecar[$fingerprint]['pubkey'] ?? '';
        $label   = $sidecar[$fingerprint]['label']  ?? '';
        $authKeys = self::getAuthorizedKeysPath();
        // #639: match on the base64 body as a whole word, not on the whole line text.
        // The comment is free text and may differ between the sidecar and the file.
        $body64 = self::keyBody($pubkey);
        if ($body64 !== '' && file_exists($authKeys)) {
            $lines    = file($authKeys, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
            $filtered = array_filter($lines, fn($l) => !(str_contains($l, '# aicli-managed') && in_array($body64, preg_split('/\s+/', $l) ?: [], true)));
            $body     = count($filtered) ? implode("\n", $filtered) . "\n" : '';
            AtomicWriteService::write($authKeys, $body);
        }
        unset($sidecar[$fingerprint]);
        self::writeSidecar($sidecar);
        LifecycleLogService::log(LifecycleLogService::LEVEL_INFO, 'ssh_keys', 'ssh_key_removed', ['label' => $label, 'fingerprint' => $fingerprint]);
    }

    public static function listKeys(): array {
        $sidecar = self::readSidecar();
        return array_values(array_map(
            fn($e) => ['label' => $e['label'], 'fingerprint' => $e['fingerprint'], 'date' => $e['date'], 'os_hint' => $e['os_hint']],
            $sidecar
        ));
    }

    public static function getFingerprint(string $pubkey): string {
        $tmp   = sys_get_temp_dir() . '/aicli-sshkey-' . uniqid('', true) . '.pub';
        file_put_contents($tmp, $pubkey . "\n");
        $pipes = [];
        $proc  = proc_open(
            ['ssh-keygen', '-l', '-f', $tmp],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes
        );
        $out = '';
        if (is_resource($proc)) {
            fclose($pipes[0]);
            $out = (string)stream_get_contents($pipes[1]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            proc_close($proc);
        }
        @unlink($tmp);
        $parts = explode(' ', trim($out));
        return (isset($parts[1]) && strncmp($parts[1], 'SHA256:', 7) === 0) ? $parts[1] : '';
    }

    public static function validatePubkeyFormat(string $pubkey): bool {
        return self::normalisePubkey($pubkey) !== null;
    }

    /**
     * One safe public key line: "<type> <base64> [comment]", or null (#639).
     * The text must be ONE line: a CR, LF or NUL anywhere is refused, because a
     * second line would reach authorized_keys without the forced command and the
     * UI could never remove it. The type must be a known key type. The body must be
     * strict base64 whose first field names the same type (the SSH wire format). The
     * comment keeps only [A-Za-z0-9._@+-]; any other run of characters becomes "_".
     */
    public static function normalisePubkey(string $pubkey): ?string {
        // Refuse line breaks and NUL before trim(), which strips trailing CR/LF/NUL.
        if (preg_match('/[\r\n\0]/', $pubkey)) return null;
        $pubkey = trim($pubkey);
        if ($pubkey === '') return null;
        $parts = preg_split('/\s+/', $pubkey, 3);
        if (!is_array($parts) || count($parts) < 2) return null;
        [$type, $b64] = $parts;
        if (!in_array($type, self::VALID_TYPES, true)) return null;
        if (!preg_match('/^[A-Za-z0-9+\/]+={0,2}$/D', $b64)) return null;
        $blob = base64_decode($b64, true);
        if ($blob === false || strlen($blob) < 4 + strlen($type)) return null;
        $nameLen = unpack('N', substr($blob, 0, 4))[1];
        if ($nameLen !== strlen($type) || substr($blob, 4, $nameLen) !== $type) return null;
        $line = $type . ' ' . $b64;
        if (isset($parts[2]) && $parts[2] !== '') {
            $comment = trim((string)preg_replace('/[^A-Za-z0-9._@+-]+/', '_', $parts[2]), '_');
            if ($comment !== '') $line .= ' ' . $comment;
        }
        return $line;
    }

    /** The base64 body of a stored public key line, '' when it has none. */
    private static function keyBody(string $pubkey): string {
        $parts = preg_split('/\s+/', trim($pubkey));
        return (is_array($parts) && isset($parts[1])) ? $parts[1] : '';
    }

    public static function hasKey(string $fingerprint): bool {
        $sidecar = self::readSidecar();
        return isset($sidecar[$fingerprint]);
    }

    /** The authorized_keys file of the plugin user. Codex Remote keys (CodexRemoteService, #974) live in the same file. */
    public static function authorizedKeysFile(): string {
        return self::getAuthorizedKeysPath();
    }

    public static function getAttachScript(): string {
        return self::ATTACH_SCRIPT;
    }

    public static function rebuildOnBoot(): void {
        $config = ConfigService::getConfig();
        $user   = $config['user'] ?? 'root';
        if ($user === '' || $user === 'root') return; // Unraid persists root's authorized_keys automatically
        $sidecar = self::readSidecar();
        if (empty($sidecar)) return;
        $authKeys = self::getAuthorizedKeysPath();
        self::ensureSshDir($authKeys);
        $existing = file_exists($authKeys) ? (string)file_get_contents($authKeys) : '';
        $lines    = array_filter(explode("\n", $existing), fn($l) => !str_contains($l, '# aicli-managed'));
        $clean    = rtrim(implode("\n", $lines));
        foreach ($sidecar as $entry) {
            // #639: a sidecar line that is not one safe key line is never written back.
            $key = self::normalisePubkey((string)($entry['pubkey'] ?? ''));
            if ($key === null) continue;
            $clean .= "\n" . 'command="' . self::ATTACH_SCRIPT . '",no-port-forwarding,no-X11-forwarding,no-agent-forwarding,no-pty ' . $key . ' # aicli-managed';
        }
        AtomicWriteService::write($authKeys, $clean . "\n");
    }

    // ---------- Private ----------

    private static function getAuthorizedKeysPath(): string {
        // Test seam: unit tests point this at a temp file. Unset in production.
        $e = getenv('AICLI_SSH_AUTHORIZED_KEYS');
        if ($e !== false && $e !== '') return $e;
        $config = ConfigService::getConfig();
        $user   = $config['user'] ?? 'root';
        if ($user === '' || $user === 'root') return '/root/.ssh/authorized_keys';
        $pw   = function_exists('posix_getpwnam') ? posix_getpwnam($user) : false;
        $home = is_array($pw) ? $pw['dir'] : "/home/$user";
        return "$home/.ssh/authorized_keys";
    }

    private static function ensureSshDir(string $authKeysPath): void {
        $dir = dirname($authKeysPath);
        if (!is_dir($dir)) @mkdir($dir, 0700, true);
    }

    private static function osHint(string $ua): string {
        if (stripos($ua, 'Windows') !== false) return 'windows';
        if (stripos($ua, 'Macintosh') !== false || stripos($ua, 'Mac OS X') !== false) return 'mac';
        return 'linux';
    }

    private static function readSidecar(): array {
        $file = self::sidecarPath();
        if (!file_exists($file)) return [];
        $data = json_decode((string)@file_get_contents($file), true);
        return is_array($data) ? $data : [];
    }

    /** The sidecar lives under the flash root (#646): the live folder in production, a temp folder in tests. */
    private static function sidecarPath(): string {
        return SecretPaths::flashRoot() . '/ssh_keys.json';
    }

    private static function writeSidecar(array $data): void {
        $file = self::sidecarPath();
        ConfigService::refuseLiveStateInTests($file);
        $dir = dirname($file);
        if (!is_dir($dir)) @mkdir($dir, 0755, true);
        AtomicWriteService::writeJson($file, $data);
    }
}
