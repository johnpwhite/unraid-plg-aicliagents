<?php
/**
 * <module_context>
 *     <name>WorkspaceMoveCrypto</name>
 *     <description>docs/specs/WORKSPACE_MOVE_BETWEEN_SERVERS.md, "Secrets (R6)": the secrets blob of one
 *     workspace move. The key is HKDF-SHA256 over the pairing's link key with the info
 *     `aicli-move-v1|&lt;move_id&gt;|&lt;source box&gt;&gt;&lt;target box&gt;` (the arrow is U+2192). The cipher is
 *     AES-256-GCM through PHP openssl, a 96-bit random nonce, and the additional data
 *     `move id + newline + manifest hash`, so a blob cannot be replayed into another move.</description>
 *     <dependencies>ext-openssl, hash_hkdf (pure otherwise)</dependencies>
 *     <constraints>The link key never crosses; only the derived key encrypts. A wrong key, a changed move
 *     id or manifest hash, or any changed byte makes open() return null. Never logs a value.</constraints>
 * </module_context>
 */

namespace AICliAgents\Services;

final class WorkspaceMoveCrypto {
    const CIPHER = 'aes-256-gcm';
    const VERSION = "\x01";
    const NONCE_BYTES = 12;
    const TAG_BYTES = 16;
    const INFO_PREFIX = 'aicli-move-v1';

    /** HKDF info string. */
    public static function info(string $moveId, string $sourceBox, string $targetBox): string {
        return self::INFO_PREFIX . '|' . $moveId . '|' . $sourceBox . "\u{2192}" . $targetBox;
    }

    /** A 32-byte key (binary) for one move and one direction. Empty string when the link key is bad. */
    public static function deriveKey(string $linkKeyHex, string $moveId, string $sourceBox, string $targetBox): string {
        if (!preg_match('/^[a-f0-9]{64}$/D', $linkKeyHex)) return '';
        return hash_hkdf('sha256', (string)hex2bin($linkKeyHex), 32, self::info($moveId, $sourceBox, $targetBox), '');
    }

    public static function aad(string $moveId, string $manifestHash): string {
        return $moveId . "\n" . $manifestHash;
    }

    /**
     * Encrypt a secrets map. Returns base64 of VERSION . nonce . tag . ciphertext, or '' on failure.
     *
     * @param array<string,mixed> $secrets
     */
    public static function seal(string $linkKeyHex, string $moveId, string $sourceBox, string $targetBox, string $manifestHash, array $secrets, ?string $nonce = null): string {
        $key = self::deriveKey($linkKeyHex, $moveId, $sourceBox, $targetBox);
        if ($key === '' || !function_exists('openssl_encrypt')) return '';
        $nonce = $nonce ?? random_bytes(self::NONCE_BYTES);
        if (strlen($nonce) !== self::NONCE_BYTES) return '';
        $tag = '';
        $plain = json_encode($secrets, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if (!is_string($plain)) return '';
        $cipher = openssl_encrypt($plain, self::CIPHER, $key, OPENSSL_RAW_DATA, $nonce, $tag, self::aad($moveId, $manifestHash), self::TAG_BYTES);
        if ($cipher === false || strlen($tag) !== self::TAG_BYTES) return '';
        return base64_encode(self::VERSION . $nonce . $tag . $cipher);
    }

    /**
     * Decrypt a blob. Returns the secrets map, or null when anything does not match (key, move id,
     * manifest hash, a changed byte, a bad format).
     *
     * @return array<string,mixed>|null
     */
    public static function open(string $linkKeyHex, string $moveId, string $sourceBox, string $targetBox, string $manifestHash, string $blob): ?array {
        $key = self::deriveKey($linkKeyHex, $moveId, $sourceBox, $targetBox);
        if ($key === '' || !function_exists('openssl_decrypt')) return null;
        $raw = base64_decode($blob, true);
        $min = 1 + self::NONCE_BYTES + self::TAG_BYTES;
        if ($raw === false || strlen($raw) < $min || $raw[0] !== self::VERSION) return null;
        $nonce = substr($raw, 1, self::NONCE_BYTES);
        $tag = substr($raw, 1 + self::NONCE_BYTES, self::TAG_BYTES);
        $cipher = substr($raw, $min);
        $plain = openssl_decrypt($cipher, self::CIPHER, $key, OPENSSL_RAW_DATA, $nonce, $tag, self::aad($moveId, $manifestHash));
        if ($plain === false) return null;
        $data = json_decode($plain, true);
        return is_array($data) ? $data : null;
    }
}
