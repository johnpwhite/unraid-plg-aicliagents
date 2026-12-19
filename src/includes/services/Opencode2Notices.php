<?php
declare(strict_types=1);

namespace AICliAgents\Services;

/**
 * OPENCODE_V2_AGENT.md "Model wait and failing scheduled job notices" (#1406, #1407).
 *
 * Two plain Activity notices for an OpenCode 2 workspace, from its own database (read only):
 *  1. A model step that got no first token for longer than the setting "Warn when a model gives no answer".
 *  2. A scheduled job (automation) whose last N runs all failed.
 * Each notice shows once. It clears when its cause ends. The class never types into a pane and never throws into the poll.
 */
final class Opencode2Notices
{
    public const DEFAULT_WAIT_MINUTES = 5;
    public const WAIT_CEILING = 240;
    public const DEFAULT_FAILED_RUNS = 3;
    public const FAILED_RUNS_CEILING = 20;
    /** A step older than this is not a live wait (the session was left or stopped). */
    public const MAX_STEP_AGE = 86400;

    /** @var ?string test seam: the state folder */
    public static ?string $dirForTests = null;
    /** @var ?callable test seam: fn(string $sid): ?string, the database file of a workspace */
    public static $dbResolver = null;
    /** @var ?list<array<string,mixed>> test seam: the workspace records */
    public static ?array $workspacesForTests = null;
    /** @var ?array<string,mixed> test seam: the server config */
    public static ?array $configForTests = null;
    /** @var ?callable test seam: fn(string $id, string $label, string $text, string $sid): void */
    public static $noticeSink = null;
    /** @var ?callable test seam: fn(string $id): void */
    public static $noticeClear = null;

    public static function dir(): string
    {
        return self::$dirForTests ?? (SecretPaths::stateRoot() . '/opencode2-notices');
    }

    /** @return list<array<string,mixed>> */
    private static function workspaces(): array
    {
        if (self::$workspacesForTests !== null) return self::$workspacesForTests;
        $list = ConfigService::getWorkspaces()['sessions'] ?? [];
        return is_array($list) ? array_values(array_filter($list, 'is_array')) : [];
    }

    /** @return array<string,mixed> */
    private static function config(): array
    {
        return self::$configForTests ?? ConfigService::getConfig();
    }

    /** PURE. A whole number in 0..$ceiling, or $default. @param mixed $v */
    public static function cleanNumber($v, int $ceiling, int $default): int
    {
        if (!is_scalar($v) || preg_match('/^\d{1,5}$/D', trim((string)$v)) !== 1) return $default;
        $n = (int)trim((string)$v);
        return $n <= $ceiling ? $n : $default;
    }

    /** Minutes of silence after which a workspace warns. 0 = off. Override of the workspace, else the server value. @param array<string,mixed> $record */
    public static function waitMinutes(array $record, array $config): int
    {
        $over = WorkspaceOverrides::of($record)['modelWaitWarn'] ?? null;
        if ($over !== null) return self::cleanNumber($over, self::WAIT_CEILING, self::DEFAULT_WAIT_MINUTES);
        return self::cleanNumber($config['oc2_model_wait_minutes'] ?? null, self::WAIT_CEILING, self::DEFAULT_WAIT_MINUTES);
    }

    /** Failed runs in a row that raise a notice. 0 = off. @param array<string,mixed> $config */
    public static function failedRunsLimit(array $config): int
    {
        return self::cleanNumber($config['oc2_failed_runs_notice'] ?? null, self::FAILED_RUNS_CEILING, self::DEFAULT_FAILED_RUNS);
    }

    /** PURE. Seconds from a stored time (milliseconds or seconds). @param mixed $t */
    public static function seconds($t): int
    {
        if (!is_int($t) && !is_float($t) && !(is_string($t) && ctype_digit($t))) return 0;
        $n = (int)$t;
        return $n > 100000000000 ? intdiv($n, 1000) : $n;
    }

    /** The plain notice for a model that has not answered. */
    public static function waitNotice(string $workspace, string $model, int $minutes): string
    {
        $who = $model !== '' ? "the model $model" : 'the model';
        return "$workspace: $who has not answered for $minutes min. The provider may be slow or at a limit. "
            . 'Wait, or press Esc and switch to another model.';
    }

    /** The plain notice for a scheduled job that fails on every run. */
    public static function jobNotice(string $where, string $job, int $runs, string $cause): string
    {
        $name = $job !== '' ? "the scheduled job \"$job\"" : 'a scheduled job';
        $why = $cause !== '' ? " $cause" : '';
        return "$where: $name failed its last $runs runs.$why Choose another model for that session in OpenCode 2, or pause the job.";
    }

    /** PURE. The provider error in a short plain form: no ids, one line, at most 160 characters. */
    public static function plainCause(string $message): string
    {
        $m = trim((string)preg_replace('/\s+/u', ' ', $message));
        $m = (string)preg_replace('/\b(?:ses|msg|aut|prt|req)_[A-Za-z0-9]+\b/', '', $m);
        $m = (string)preg_replace('/\b[0-9a-f]{16,}\b/i', '', $m);
        $m = trim((string)preg_replace('/\s+/', ' ', $m));
        if (mb_strlen($m) > 160) $m = rtrim(mb_substr($m, 0, 157)) . '...';
        if ($m !== '' && !preg_match('/[.!?]$/', $m)) $m .= '.';
        return $m;
    }

    /**
     * One look, called by the limit poll after the stall capture.
     * @param array<int,array{id:string,agentId:string}> $sessions the running workspaces
     * @return int the number of notices raised
     */
    public static function tick(array $sessions, int $now): int
    {
        $raised = 0;
        try {
            $dir = self::dir();
            if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) return 0;
            if (is_link($dir)) return 0;
            $file = $dir . '/state.json';
            $state = json_decode((string)@file_get_contents($file), true);
            $state = is_array($state) ? $state : [];
            $config = self::config();
            $records = [];
            foreach (self::workspaces() as $w) $records[(string)($w['id'] ?? '')] = $w;
            $evaluated = []; // scope => true: a scope that was read this tick
            $active = [];    // notice id => scope
            $dbSeen = [];
            foreach ($sessions as $s) {
                $sid = (string)($s['id'] ?? '');
                if ($sid === '' || (string)($s['agentId'] ?? '') !== 'opencode2') continue;
                $record = $records[$sid] ?? ['id' => $sid, 'name' => $sid, 'path' => ''];
                $db = self::$dbResolver !== null ? call_user_func(self::$dbResolver, $sid) : self::databaseOf($record);
                if (!is_string($db) || $db === '' || !is_file($db) || !class_exists('SQLite3')) continue;
                $handle = self::open($db);
                if ($handle === null) continue;
                try {
                    $name = (string)(($record['name'] ?? '') ?: $sid);
                    $wait = self::waitMinutes($record, $config);
                    $scope = 'ws:' . $sid;
                    $evaluated[$scope] = true;
                    $step = $wait > 0 ? self::waitingStep($handle, (string)($record['path'] ?? ''), $now) : null;
                    if ($step !== null && $now - $step['created'] >= $wait * 60) {
                        $id = 'oc2_wait_' . preg_replace('/[^A-Za-z0-9]/', '', $sid);
                        $active[$id] = $scope;
                        $fingerprint = $step['id'];
                        if (($state[$id]['fp'] ?? null) !== $fingerprint) {
                            self::raise($id, 'Model is slow to answer', self::waitNotice($name, $step['model'], intdiv($now - $step['created'], 60)), $sid);
                            $state[$id] = ['fp' => $fingerprint, 'scope' => $scope];
                            $raised++;
                        }
                    }
                    $real = (string)(realpath($db) ?: $db);
                    $limit = self::failedRunsLimit($config);
                    if (!isset($dbSeen[$real])) {
                        $dbSeen[$real] = true;
                        $scope = 'db:' . $real;
                        $evaluated[$scope] = true;
                        if ($limit > 0) {
                            foreach (self::failingJobs($handle, $limit) as $job) {
                                $id = 'oc2_job_' . preg_replace('/[^A-Za-z0-9]/', '', $job['id']);
                                $active[$id] = $scope;
                                if (isset($state[$id])) continue;
                                $where = self::workspaceNameForFolder($records, $job['directory']) ?? ($job['directory'] !== '' ? $job['directory'] : 'OpenCode 2');
                                self::raise($id, 'Scheduled job keeps failing', self::jobNotice($where, $job['name'], $limit, $job['cause']), $sid);
                                $state[$id] = ['fp' => $job['id'], 'scope' => $scope];
                                $raised++;
                            }
                        }
                    }
                } finally {
                    $handle->close();
                }
            }
            foreach ($state as $id => $row) {
                $scope = is_array($row) ? (string)($row['scope'] ?? '') : '';
                if (isset($active[$id]) || !isset($evaluated[$scope])) continue;
                self::clear((string)$id);
                unset($state[$id]);
            }
            @file_put_contents($file, (string)json_encode($state));
            @chmod($file, 0600);
        } catch (\Throwable $e) {
            // Advisory only: the poll result never depends on this.
        }
        return $raised;
    }

    private static function raise(string $id, string $label, string $text, string $sid): void
    {
        if (self::$noticeSink !== null) { call_user_func(self::$noticeSink, $id, $label, $text, $sid); return; }
        ActivityService::register($id, 'system', $label, ['meta' => ['kind' => 'notice', 'workspaceId' => $sid]]);
        ActivityService::finish($id, $text);
    }

    private static function clear(string $id): void
    {
        if (self::$noticeClear !== null) { call_user_func(self::$noticeClear, $id); return; }
        if (ActivityService::get($id) !== null) ActivityService::dismiss($id);
    }

    /** @param array<string,mixed> $record */
    private static function databaseOf(array $record): ?string
    {
        $path = (string)($record['path'] ?? '');
        return $path === '' ? null : WebChatService::opencode2DatabasePath(['workspacePath' => $path]);
    }

    private static function open(string $db): ?\SQLite3
    {
        try {
            $h = new \SQLite3($db, SQLITE3_OPEN_READONLY);
            $h->busyTimeout(300);
            return $h;
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * The newest step of the current session of a workspace, when it has a start time and neither a first token nor an end.
     * @return ?array{id:string,created:int,model:string}
     */
    private static function waitingStep(\SQLite3 $db, string $path, int $now): ?array
    {
        $forms = $path !== '' ? TerminalService::opencodeFolderForms($path) : [];
        if ($forms === []) return null;
        $marks = implode(',', array_fill(0, count($forms), '?'));
        $q = @$db->prepare("SELECT id FROM session_v2 WHERE directory IN ($marks) AND (parent_id IS NULL OR parent_id = '') ORDER BY time_updated DESC LIMIT 1");
        if ($q === false) return null;
        foreach ($forms as $i => $f) $q->bindValue($i + 1, rtrim($f, '/'), SQLITE3_TEXT);
        $r = @$q->execute();
        $session = $r === false ? false : $r->fetchArray(SQLITE3_ASSOC);
        if (!is_array($session)) return null;
        $m = @$db->prepare("SELECT id, data FROM session_message WHERE session_id = :s AND type = 'assistant' ORDER BY seq DESC LIMIT 1");
        if ($m === false) return null;
        $m->bindValue(':s', (string)$session['id'], SQLITE3_TEXT);
        $r = @$m->execute();
        $row = $r === false ? false : $r->fetchArray(SQLITE3_ASSOC);
        if (!is_array($row)) return null;
        $data = json_decode((string)($row['data'] ?? ''), true);
        if (!is_array($data) || !is_array($data['time'] ?? null)) return null;
        $t = $data['time'];
        $created = self::seconds($t['created'] ?? null);
        if ($created <= 0 || !empty($t['firstToken']) || !empty($t['completed'])) return null;
        if (!empty($data['finish']) || !empty($data['error'])) return null;
        if ($now - $created > self::MAX_STEP_AGE) return null;
        $model = is_array($data['model'] ?? null) ? (string)($data['model']['id'] ?? '') : '';
        return ['id' => (string)$row['id'], 'created' => $created, 'model' => $model];
    }

    /**
     * Active scheduled jobs whose newest $limit runs all failed.
     * @return list<array{id:string,name:string,directory:string,cause:string}>
     */
    private static function failingJobs(\SQLite3 $db, int $limit): array
    {
        $q = @$db->prepare('SELECT id, session_id, directory, name, status FROM automation');
        if ($q === false) return [];
        $r = @$q->execute();
        if ($r === false) return [];
        $jobs = [];
        while (is_array($a = $r->fetchArray(SQLITE3_ASSOC))) $jobs[] = $a;
        $out = [];
        foreach ($jobs as $a) {
            if (in_array(strtolower((string)($a['status'] ?? '')), ['paused', 'disabled', 'inactive', 'stopped', 'deleted', 'archived'], true)) continue;
            $sid = (string)($a['session_id'] ?? '');
            if ($sid === '') continue;
            $s = @$db->prepare("SELECT data FROM session_message WHERE session_id = :s AND type = 'idle' ORDER BY seq DESC LIMIT :n");
            if ($s === false) continue;
            $s->bindValue(':s', $sid, SQLITE3_TEXT);
            $s->bindValue(':n', $limit, SQLITE3_INTEGER);
            $rr = @$s->execute();
            if ($rr === false) continue;
            $runs = [];
            while (is_array($row = $rr->fetchArray(SQLITE3_ASSOC))) {
                $d = json_decode((string)($row['data'] ?? ''), true);
                $runs[] = is_array($d) ? $d : [];
            }
            if (count($runs) < $limit) continue;
            $all = true;
            foreach ($runs as $d) if (($d['outcome'] ?? '') !== 'failed') { $all = false; break; }
            if (!$all) continue;
            $err = is_array($runs[0]['error'] ?? null) ? $runs[0]['error'] : [];
            $cause = self::plainCause((string)($err['message'] ?? ''));
            if ($cause === '' && (string)($err['type'] ?? '') !== '') $cause = 'The error was: ' . self::plainCause((string)$err['type']);
            $out[] = ['id' => (string)$a['id'], 'name' => trim((string)($a['name'] ?? '')), 'directory' => rtrim((string)($a['directory'] ?? ''), '/'), 'cause' => $cause];
        }
        return $out;
    }

    /** @param array<string,array<string,mixed>> $records */
    private static function workspaceNameForFolder(array $records, string $folder): ?string
    {
        if ($folder === '') return null;
        foreach ($records as $w) {
            if ((string)($w['agentId'] ?? '') !== 'opencode2' || (string)($w['path'] ?? '') === '') continue;
            $forms = array_map(static fn(string $f): string => rtrim($f, '/'), TerminalService::opencodeFolderForms((string)$w['path']));
            if (in_array($folder, $forms, true)) return (string)(($w['name'] ?? '') ?: ($w['id'] ?? ''));
        }
        return null;
    }
}
