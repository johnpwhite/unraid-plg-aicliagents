<?php
/**
 * <module_context>
 *     <name>HelperCommandLevel</name>
 *     <description>How much a parent workspace may send its own helpers as a command without asking the person
 *     (docs/specs/HELPER_COMMAND_APPROVAL_LEVEL.md, Forgejo #1393). Four levels: all, safe, ask, none. A server default
 *     (`spawn_command_level`, default safe) and a per-workspace override (`commandLevel`) on the parent. A parent that is
 *     itself a helper never gets more than the workspaces above it. The safe list is fixed here, per agent kind.</description>
 * </module_context>
 */

namespace AICliAgents\Services;

class HelperCommandLevel
{
    public const CONFIG_KEY = 'spawn_command_level';
    public const OVERRIDE = 'commandLevel';
    /** From the loosest to the strictest. */
    public const LEVELS = ['all', 'safe', 'ask', 'none'];
    public const DEFAULT = 'safe';
    /** The words a person sees for each level. */
    public const WORDS = ['all' => 'All', 'safe' => 'Safe commands only', 'ask' => 'Ask every time', 'none' => 'None'];

    /** Slash commands that only switch the model or show a view. The first word of the line, lower case. */
    public const SAFE_SLASH = ['/models', '/model', '/effort', '/help', '/status', '/usage', '/cost', '/context'];

    /**
     * Folder trust questions that the plugin recognises, and the words of the option that trusts the folder. The
     * option number is read from the screen, never guessed.
     */
    private const TRUST_QUESTIONS = [
        'muse-code'   => ['question' => '/Do you trust this workspace\?/i', 'option' => '/^\W*(\d)\W+Trust and continue\b/iu'],
        'codex-cli'   => ['question' => '/Do you trust the contents of this directory\?|trust this (?:folder|directory)/i', 'option' => '/^\W*(\d)\W+Yes,? (?:continue|allow|trust)\b/iu'],
        'claude-code' => ['question' => '/Do you trust the files in this folder\?|trust this folder/i', 'option' => '/^\W*(\d)\W+Yes,? (?:proceed|I trust this folder)\b/iu'],
    ];

    /** The server level, from the config. A value that is not a level reads as the default. @param array<string,mixed> $config */
    public static function serverLevel(array $config): string
    {
        $v = strtolower(trim((string)($config[self::CONFIG_KEY] ?? self::DEFAULT)));
        return in_array($v, self::LEVELS, true) ? $v : self::DEFAULT;
    }

    /** A clean level for a posted value: a level, or the default. @param mixed $value */
    public static function normalize($value): string
    {
        $v = is_scalar($value) ? strtolower(trim((string)$value)) : '';
        return in_array($v, self::LEVELS, true) ? $v : self::DEFAULT;
    }

    /** The stricter of two levels. Pure. */
    public static function stricter(string $a, string $b): string
    {
        $ia = array_search($a, self::LEVELS, true);
        $ib = array_search($b, self::LEVELS, true);
        if ($ia === false) return $b;
        if ($ib === false) return $a;
        return self::LEVELS[max((int)$ia, (int)$ib)];
    }

    /**
     * The level of one workspace on its own: its override, or the server level. Pure.
     *
     * @param array<string,mixed> $record
     * @param array<string,mixed> $config
     */
    public static function ownLevel(array $record, array $config): string
    {
        $o = WorkspaceOverrides::of($record)[self::OVERRIDE] ?? '';
        return in_array($o, self::LEVELS, true) ? $o : self::serverLevel($config);
    }

    /**
     * R3, R6: the level that applies to commands that $parentId sends: its own level, made stricter by each workspace
     * above it (a helper that starts helpers never gets more than its parent).
     *
     * @param callable(string):?array<string,mixed> $find Finds a workspace record by id.
     * @param array<string,mixed> $config
     */
    public static function levelFor(string $parentId, callable $find, array $config): string
    {
        $level = null;
        $id = $parentId;
        $seen = [];
        for ($depth = 0; $depth < 8 && $id !== '' && $id !== 'human' && !isset($seen[$id]); $depth++) {
            $seen[$id] = true;
            $rec = $find($id);
            if ($rec === null) break;
            $own = self::ownLevel($rec, $config);
            $level = $level === null ? $own : self::stricter($level, $own);
            $id = (string)($rec['createdBy'] ?? '');
        }
        return $level ?? self::serverLevel($config);
    }

    /**
     * R2: why a command is safe, or null when it is not. Pure: the caller reads the helper's screen.
     *
     * @param array<string,mixed> $target The helper's workspace record.
     */
    public static function safeReason(string $agentId, string $line, array $target, string $screen): ?string
    {
        $line = trim($line);
        if ($line === '' || $line[0] === '!') return null;
        if ($line[0] === '/') {
            $first = strtolower((string)(preg_split('/\s+/', $line)[0] ?? ''));
            return in_array($first, self::SAFE_SLASH, true) ? "$first only switches the model or shows a view" : null;
        }
        // A menu answer: safe only for the trust option of a recognised trust question, for a folder that the plugin made.
        $option = self::trustOption($agentId, $screen);
        if ($option === null || $line !== $option) return null;
        $spawn = is_array($target['spawn'] ?? null) ? $target['spawn'] : [];
        $wt = is_array($spawn['worktree'] ?? null) ? $spawn['worktree'] : null;
        $path = (string)($target['path'] ?? '');
        if ($wt === null || (string)($wt['path'] ?? '') !== $path || !CodexTrustService::isToolMadeWorktree($wt, $path)) return null;
        return 'it answers the folder trust question for the worktree that the plugin made for this helper';
    }

    /** The option number that trusts the folder, when the screen shows a recognised trust question. Pure. */
    public static function trustOption(string $agentId, string $screen): ?string
    {
        $q = self::TRUST_QUESTIONS[$agentId] ?? null;
        if ($q === null || preg_match($q['question'], $screen) !== 1) return null;
        foreach (preg_split('/\R/u', $screen) ?: [] as $row) {
            if (preg_match($q['option'], $row, $m) === 1) return $m[1];
        }
        return null;
    }
}
