<?php

declare(strict_types=1);

/**
 * spawn-sweep-gate.php - Forgejo #1216, AGENT_SPAWN_WORKSPACE.md (R14, update block "Cheap empty tick").
 *
 * The supervisor starts spawn-sweep.php about every 30 s. Loading the plugin bootstrap costs far more than the sweep's
 * work when nothing is due. This gate reads only a few small files and folders (no bootstrap, no subprocess) and says
 * whether a full sweep is needed now. It fails open: a missing or unreadable marker means "run".
 *
 * A full sweep is needed when ANY of these holds:
 *  - the helper index (written by SpawnService::refreshSweepIndex) is missing, or a helper is due (`due` has passed);
 *  - a "soft" helper check is due (`soft` has passed) and the last full sweep was more than SOFT_SECONDS ago;
 *  - a queued clean-up of a helper that a person closed exists (spawn-cleanup/*.json);
 *  - a script run record that is not closed exists (runs/*.json with no closedAt);
 *  - a restricted view file exists (aicli-view/*.mnt);
 *  - a process of the run user exists (the stray-process sweep);
 *  - the last full sweep was more than FULL_SECONDS ago (a safety net for the slow clean-ups).
 */
final class AICliSpawnSweepGate
{
    public const INDEX_FILE = 'spawn-sweep-index.json';
    public const STAMP_FILE = 'spawn-sweep-stamp';
    public const FULL_SECONDS = 600;
    public const SOFT_SECONDS = 300;
    public const RUN_USER = 'aicli-run';

    /** @var array<string,string> */
    private array $paths;

    /** @param array<string,string> $paths Test seams: stateRoot, viewDir, passwd, procRoot. */
    public function __construct(array $paths = [])
    {
        $root = rtrim((string)(getenv('AICLI_STATE_ROOT') ?: '/tmp/unraid-aicliagents'), '/');
        $this->paths = $paths + [
            'stateRoot' => $root,
            'viewDir' => '/var/run/aicli-view',
            'passwd' => '/etc/passwd',
            'procRoot' => '/proc',
        ];
    }

    public function stampFile(): string
    {
        return $this->paths['stateRoot'] . '/' . self::STAMP_FILE;
    }

    /** True when a full sweep must run now. A true answer also records the time of this sweep. */
    public function shouldRun(?int $now = null): bool
    {
        $now ??= time();
        $reason = $this->reason($now);
        if ($reason !== '') {
            @file_put_contents($this->stampFile(), (string)$now);
            return true;
        }
        return false;
    }

    /** The first reason for a full sweep, or '' when nothing is due. */
    public function reason(int $now): string
    {
        $last = (int)@filemtime($this->stampFile());
        // The stamp holds the time as text, so a test clock can set it. The file time is the fallback.
        $stamp = (int)trim((string)@file_get_contents($this->stampFile()));
        if ($stamp > 0) $last = $stamp;
        if ($last <= 0 || $now - $last >= self::FULL_SECONDS) return 'periodic';

        $index = json_decode((string)@file_get_contents($this->paths['stateRoot'] . '/' . self::INDEX_FILE), true);
        if (!is_array($index) || !array_key_exists('due', $index)) return 'no index';
        if ($index['due'] !== null && $now >= (int)$index['due']) return 'helper due';
        if (($index['soft'] ?? null) !== null && $now >= (int)$index['soft'] && $now - $last >= self::SOFT_SECONDS) return 'helper check';

        if (glob($this->paths['stateRoot'] . '/spawn-cleanup/*.json')) return 'person close queued';
        foreach (glob($this->paths['stateRoot'] . '/runs/*.json') ?: [] as $file) {
            $record = json_decode((string)@file_get_contents($file), true);
            if (!is_array($record) || empty($record['closedAt'])) return 'open run record';
        }
        if (glob(rtrim($this->paths['viewDir'], '/') . '/*.mnt')) return 'view file';
        if ($this->runUserHasProcess()) return 'run user process';
        return '';
    }

    private function runUserHasProcess(): bool
    {
        $uid = null;
        foreach (@file($this->paths['passwd'], FILE_IGNORE_NEW_LINES) ?: [] as $line) {
            $f = explode(':', $line);
            if (($f[0] ?? '') === self::RUN_USER && isset($f[2]) && ctype_digit($f[2])) { $uid = (int)$f[2]; break; }
        }
        if ($uid === null || $uid === 0) return false;
        $proc = rtrim($this->paths['procRoot'], '/');
        foreach (@scandir($proc) ?: [] as $name) {
            // The owner of /proc/<pid> is the effective user of the process. One stat each; no file is read.
            if (ctype_digit($name) && @fileowner($proc . '/' . $name) === $uid) return true;
        }
        return false;
    }
}
