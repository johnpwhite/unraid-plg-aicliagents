<?php
/**
 * <module_context>
 *     <name>FileMemo</name>
 *     <description>Memo of a parsed file, keyed on the exact text of the file (#1002).</description>
 *     <dependencies>none</dependencies>
 *     <constraints>Pure utility. The text is compared, never the time stamp, so a change is always seen and no write path clears the memo.</constraints>
 * </module_context>
 */

namespace AICliAgents\Services;

/**
 * #1002: memo of a parsed file, keyed on the EXACT text of the file.
 *
 * The settings, the workspace list and the version list are read and parsed again on each call, and
 * one request or one supervisor pass calls them dozens of times. The file is still read on each call
 * (one cheap read of a small file in RAM), but the parse and the build of the result are done only when
 * the text changed. A change by any process, in the same second and with the same size, is seen at once,
 * because the text is compared and not the time stamp. So a long-running PHP program (an MCP server,
 * the Relay HTTP server) never serves stale data, and no write path has to clear the memo.
 */
final class FileMemo
{
    /** @var array<string,array{0:string,1:mixed}> */
    private static array $memo = [];

    /**
     * @param string   $key   what the result belongs to (the path and any other input of $build)
     * @param string   $raw   the text of the file now
     * @param callable $build fn(string $raw): mixed  — runs only when $raw differs from the text of the last call
     * @return mixed
     */
    public static function get(string $key, string $raw, callable $build)
    {
        $hit = self::$memo[$key] ?? null;
        if ($hit !== null && $hit[0] === $raw) return $hit[1];
        $value = $build($raw);
        if (count(self::$memo) >= 64) self::$memo = [];
        self::$memo[$key] = [$raw, $value];
        return $value;
    }

    public static function reset(): void
    {
        self::$memo = [];
    }
}
