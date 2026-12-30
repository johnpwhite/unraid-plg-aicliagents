<?php
declare(strict_types=1);

namespace AICliAgents\Services;

/**
 * #1279 (John, 11 Dec 2026): a parent workspace's own record of the helpers it started.
 *
 * A context reset makes an agent forget which helpers and worktrees it made; every helper also committed under the
 * parent's git name, so the parent took its own work for an unknown actor. The plugin now appends one line to
 * `<parent folder>/.aicli/worktrees/HELPERS.md` at each helper start, report and close (that folder is ignored by git),
 * and gives each helper its own git name. `admin-agent.php helpers` prints the log and the worktrees with no helper.
 */
final class HelperLog
{
    public static function file(string $parentPath): string
    {
        return rtrim($parentPath, '/') . '/.aicli/worktrees/HELPERS.md';
    }

    /** @param array<string,string> $info id, name, branch, worktree, task (all optional but id and name) */
    public static function append(string $parentPath, string $event, array $info, ?int $now = null): bool
    {
        if ($parentPath === '' || !is_dir($parentPath)) return false;
        try {
            $file = self::file($parentPath);
            $dir = dirname($file);
            if (!is_dir($dir) && !@mkdir($dir, 0775, true)) return false;
            // #1598: the log must never go into the project's git. An ignore file of somebody else that does not cover it: no log.
            $ignore = "$dir/.gitignore";
            if (!is_file($ignore) && @file_put_contents($ignore, "*\n") === false) return false;
            $rules = array_map('trim', @file($ignore) ?: []);
            if (!in_array('*', $rules, true) && !in_array(basename($file), $rules, true) && !in_array('/' . basename($file), $rules, true)) return false;
            $clean = static fn($v): string => trim((string)preg_replace('/[\r\n`]+/', ' ', (string)$v));
            $line = '- ' . date('Y-m-d H:i T', $now ?? time()) . ' — ' . $clean($event)
                . ' — **' . $clean($info['name'] ?? '?') . '** (' . $clean($info['id'] ?? '?') . ')';
            if (($info['branch'] ?? '') !== '') $line .= ' · branch `' . $clean($info['branch']) . '`';
            if (($info['worktree'] ?? '') !== '') $line .= ' · worktree `' . $clean($info['worktree']) . '`';
            if (($info['task'] ?? '') !== '') $line .= ' · task: ' . mb_substr($clean($info['task']), 0, 200);
            $head = is_file($file) ? '' : "# Helpers this workspace started\n\nWritten by the plugin at each helper start, report and close. "
                . "A worktree under `.aicli/worktrees/` that is not named here was made by this workspace itself.\n\n";
            return @file_put_contents($file, $head . $line . "\n", FILE_APPEND | LOCK_EX) !== false;
        } catch (\Throwable $e) {
            return false;
        }
    }

    /** The log plus every worktree folder with no helper behind it, for the `helpers` command. */
    public static function summary(string $parentPath): string
    {
        $out = [];
        $dir = rtrim($parentPath, '/') . '/.aicli/worktrees';
        foreach ((array)glob($dir . '/*', GLOB_ONLYDIR) as $wt) {
            if (!is_dir("$wt/.aicli-task")) $out[] = '- ' . basename((string)$wt) . ' — no helper ever ran here: this worktree is your own work';
        }
        $log = @file_get_contents(self::file($parentPath));
        $text = $out === [] ? '' : "Worktrees you made yourself:\n" . implode("\n", $out) . "\n\n";
        return $text . (is_string($log) && $log !== '' ? $log : "No helper was started from this workspace.\n");
    }

    /** @return array<string,string> */
    public static function gitNames(string $helperName, string $parentName): array
    {
        $n = trim($helperName) . ($parentName !== '' ? ' (helper of ' . trim($parentName) . ')' : ' (helper)');
        return ['GIT_AUTHOR_NAME' => $n, 'GIT_COMMITTER_NAME' => $n];
    }

    /** Add the helper's git names to a workspace env map; a value the person set wins. @param array<string,string> $env */
    public static function withGitNames(array $env, string $helperName, string $parentName): array
    {
        foreach (self::gitNames($helperName, $parentName) as $k => $v) if (!isset($env[$k]) || $env[$k] === '') $env[$k] = $v;
        return $env;
    }
}
