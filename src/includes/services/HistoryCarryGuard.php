<?php
/**
 * <module_context>
 *     <name>HistoryCarryGuard</name>
 *     <description>The one list of what a chat-history carry must never copy: login files and login tables
 *     (docs/specs/WORKSPACE_MOVE_BETWEEN_SERVERS.md, "Never carried"). Every adapter asks this class
 *     before it copies a file or a table.</description>
 *     <dependencies>none</dependencies>
 *     <constraints>Pure. A new credential shape is added here, in one place.</constraints>
 * </module_context>
 */

namespace AICliAgents\Services;

final class HistoryCarryGuard {
    /** A file name (last path part) of a login or secret. */
    private const FILE_RE = '#^(?:\.?credentials?(?:\.json)?|auth\.json|auth\.db|tokens?(?:\.json)?|secrets?(?:\.[A-Za-z]+)?|oauth[^/]*|\.env(?:\..*)?|.*\.(?:key|pem|p12|pfx)|session\.key)$#i';

    /** A table name of a login, account or share secret. */
    private const TABLE_RE = '#(?:credential|account|auth|token|secret|oauth|password|apikey|api_key|share|control_)#i';

    /** Is this home-relative path (or part-relative path) forbidden? */
    public static function isForbiddenPath(string $rel): bool {
        foreach (explode('/', $rel) as $part) {
            if ($part !== '' && preg_match(self::FILE_RE, $part) === 1) return true;
        }
        return false;
    }

    public static function isForbiddenTable(string $table): bool {
        return preg_match(self::TABLE_RE, $table) === 1;
    }

    /** Reject a path that leaves its base folder. */
    public static function isSafeRel(string $rel): bool {
        if ($rel === '' || $rel[0] === '/' || strpos($rel, "\0") !== false) return false;
        foreach (explode('/', $rel) as $p) if ($p === '..') return false;
        return true;
    }
}
