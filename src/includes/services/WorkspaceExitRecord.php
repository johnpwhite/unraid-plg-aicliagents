<?php
declare(strict_types=1);

namespace AICliAgents\Services;

/**
 * The last way each workspace's agent ended (#1191, #1249).
 *
 * The exit recorder of a session writes an exit (code, how it ended, how long it ran). The orphan sweep writes a
 * "lost" entry when a session disappeared and the plugin did not stop it. A failed start then says, in words, how the
 * agent ended last time. The file is small (one entry for each workspace) and holds no screen text.
 *
 * Spec: docs/specs/WORKSPACE_LIFECYCLE_EVENTS.md ("Why a workspace ended").
 */
final class WorkspaceExitRecord
{
    /** A test sets this to a private folder. */
    public static ?string $dirForTests = null;

    /** An exit older than this is not the cause of a new start problem. */
    private const TELL_SECONDS = 7200;

    private static function file(): string
    {
        $dir = self::$dirForTests ?? SecretPaths::stateRoot();
        return rtrim($dir, '/') . '/workspace-exits.json';
    }

    /** @return array<string,array<string,mixed>> */
    private static function all(): array
    {
        $raw = @file_get_contents(self::file());
        $data = is_string($raw) ? json_decode($raw, true) : null;
        return is_array($data) ? $data : [];
    }

    /** @param array<string,array<string,mixed>> $data */
    private static function save(array $data): void
    {
        $file = self::file();
        $dir = dirname($file);
        if (!is_dir($dir)) @mkdir($dir, 0700, true);
        $tmp = $file . '.' . getmypid() . '.tmp';
        if (@file_put_contents($tmp, (string)json_encode($data, JSON_UNESCAPED_SLASHES)) !== false) {
            @chmod($tmp, 0600);
            @rename($tmp, $file);
        } else {
            @unlink($tmp);
        }
    }

    /** @return array<string,mixed>|null */
    public static function get(string $id): ?array
    {
        $all = self::all();
        return isset($all[$id]) && is_array($all[$id]) ? $all[$id] : null;
    }

    public static function recordExit(string $id, int $rc, string $termination, int $duration, int $now): void
    {
        if ($id === '') return;
        $all = self::all();
        $all[$id] = ['kind' => 'exit', 'at' => $now, 'rc' => $rc, 'termination' => $termination, 'duration' => max(0, $duration)];
        self::save(self::trim($all));
    }

    /** Record a session that disappeared without a stop. Returns false when this loss is already recorded. */
    public static function recordLost(string $id, int $now): bool
    {
        if ($id === '') return false;
        $all = self::all();
        if (($all[$id]['kind'] ?? '') === 'lost') return false;
        $all[$id] = ['kind' => 'lost', 'at' => $now];
        self::save(self::trim($all));
        return true;
    }

    /** One plain sentence about the last end of this workspace's agent, or '' when there is none that matters now. */
    public static function sentence(string $id, int $now): string
    {
        $r = self::get($id);
        if ($r === null) return '';
        $at = (int)($r['at'] ?? 0);
        if ($at <= 0 || $now - $at > self::TELL_SECONDS) return '';
        $ago = self::ago($now - $at);
        if (($r['kind'] ?? '') === 'lost') {
            return "The agent ended $ago: its terminal session disappeared, and the plugin did not stop it.";
        }
        $rc = (int)($r['rc'] ?? 0);
        $term = (string)($r['termination'] ?? '');
        $ran = self::span((int)($r['duration'] ?? 0));
        if (preg_match('/^signal \d+ \(([A-Z0-9]+)\)$/D', $term, $m)) {
            $how = "the system stopped it (signal {$m[1]})";
        } elseif ($rc === 0) {
            $how = 'it quit normally';
        } else {
            $how = "it quit with error code $rc";
        }
        return "The agent ended $ago: $how after $ran.";
    }

    private static function ago(int $s): string
    {
        if ($s < 60) return 'less than a minute ago';
        $m = intdiv($s, 60);
        if ($m < 120) return $m === 1 ? '1 minute ago' : "$m minutes ago";
        return intdiv($m, 60) . ' hours ago';
    }

    private static function span(int $s): string
    {
        if ($s < 120) return $s === 1 ? '1 second' : "$s seconds";
        $m = intdiv($s, 60);
        if ($m < 120) return "$m minutes";
        return intdiv($m, 60) . ' hours';
    }

    /**
     * Keep the newest 500 entries, so the file of a box with many old helpers stays small.
     * @param array<string,array<string,mixed>> $all
     * @return array<string,array<string,mixed>>
     */
    private static function trim(array $all): array
    {
        if (count($all) <= 500) return $all;
        uasort($all, fn($a, $b) => ((int)($b['at'] ?? 0)) <=> ((int)($a['at'] ?? 0)));
        return array_slice($all, 0, 500, true);
    }
}
