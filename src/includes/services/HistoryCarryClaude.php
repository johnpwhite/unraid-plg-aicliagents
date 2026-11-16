<?php
/**
 * <module_context>
 *     <name>HistoryCarryClaude</name>
 *     <description>Chat-history carry for Claude Code (docs/specs/WORKSPACE_MOVE_BETWEEN_SERVERS.md, table A;
 *     research agent-history-paths.md section 2). Moves .claude/projects/&lt;slug&gt;/&lt;uuid&gt;.jsonl, the
 *     folder &lt;uuid&gt;/ (sub-agent threads, tool results), .claude/file-history/&lt;uuid&gt;/ and
 *     .claude/session-env/&lt;uuid&gt;/. On the target the project folder gets the slug of the target launch
 *     folder, every "cwd" field is rewritten, and the bridge-session line is dropped.</description>
 *     <dependencies>HistoryCarryBase</dependencies>
 *     <constraints>Never copies .credentials.json, history.jsonl or session keys: only the four named
 *     places are read. The project memory/ folder is not carried (it is shared by all sessions of a
 *     project, not by one conversation). Close Claude first: a live write can cut the last line.</constraints>
 * </module_context>
 */

namespace AICliAgents\Services;

final class HistoryCarryClaude extends HistoryCarryBase {
    public function agentId(): string { return 'claude-code'; }

    public function decision(): array {
        return ['carry' => 'carry', 'reason' => 'The transcript, its sub-agent folder and its checkpoints move. Remote Control binding is dropped.', 'needs_same_version' => false, 'moves_data' => true];
    }

    /** Claude's folder key: every character that is not a letter or digit becomes "-". */
    public static function slug(string $dir): string {
        return (string)preg_replace('/[^A-Za-z0-9]/', '-', rtrim($dir, '/'));
    }

    /** The folder keys to look for: full rule first, then the older "/" only rule. @return list<string> */
    private static function keys(string $dir): array {
        $dir = rtrim($dir, '/');
        return array_values(array_unique([self::slug($dir), '-' . str_replace('/', '-', ltrim($dir, '/'))]));
    }

    public function extract(array $ctx): array {
        $home = $this->home($ctx);
        $stage = $this->stage($ctx);
        $id = $this->sessionId($ctx);
        if ($id === '') return $this->nothing('no conversation yet');
        if (!$this->isUuid($id)) return $this->failed('chat id is not a Claude session id');
        if ($home === '' || $stage === '' || !$this->mkdir($stage)) return $this->failed('no home or no stage folder');

        $dirs = array_filter([(string)($ctx['launchDir'] ?? ''), (string)($ctx['workspacePath'] ?? '')], static fn($s) => $s !== '');
        $projectRel = null;
        foreach ($dirs as $d) {
            foreach (self::keys($d) as $k) {
                if (is_file($home . '/.claude/projects/' . $k . '/' . $id . '.jsonl')) { $projectRel = '.claude/projects/' . $k; break 2; }
            }
        }
        if ($projectRel === null) return $this->failed('session_not_found');

        $n = 0;
        $n += $this->copyIn($home, $projectRel . '/' . $id . '.jsonl', $stage) ? 1 : 0;
        $n += $this->copyTreeIn($home, $projectRel . '/' . $id, $stage);
        $n += $this->copyTreeIn($home, '.claude/file-history/' . $id, $stage);
        $n += $this->copyTreeIn($home, '.claude/session-env/' . $id, $stage);
        if ($n === 0) return $this->failed('nothing copied');

        return $this->finishPart($stage, [
            'session_id' => $id,
            'agent_version' => $this->version($ctx),
            'project_rel' => $projectRel,
            'source_launch_dir' => (string)($ctx['launchDir'] ?? ''),
            'source_workspace_path' => (string)($ctx['workspacePath'] ?? ''),
            'notes' => ['The bridge-session line is dropped on the target.'],
        ]);
    }

    public function place(array $ctx, WorkspaceMovePathMap $pathMap): array {
        $home = $this->home($ctx);
        $stage = $this->stage($ctx);
        $meta = $this->readMeta($stage);
        $launch = rtrim((string)($ctx['launchDir'] ?? ''), '/');
        if ($meta === null || $home === '' || $launch === '') return $this->placeFailed('part_missing_or_no_target_folder');
        $id = (string)($meta['session_id'] ?? '');
        if (!$this->isUuid($id)) return $this->placeFailed('bad_session_id');
        $map = $this->mapFor($pathMap, (string)($meta['source_launch_dir'] ?? ''), $launch);
        $map->add((string)($meta['source_workspace_path'] ?? ''), (string)($ctx['workspacePath'] ?? ''));

        $srcProject = (string)($meta['project_rel'] ?? '');
        $dstProject = '.claude/projects/' . self::slug($launch);
        $drop = static function (string $line): bool {
            return strpos($line, '"bridge-session"') !== false && ($j = json_decode($line, true)) !== null && is_array($j) && ($j['type'] ?? '') === 'bridge-session';
        };
        $rewrite = function (string $line) use ($map, $drop): ?string {
            if ($drop($line)) return null;
            return $this->rewriteJsonStringField($line, 'cwd', $map);
        };

        $count = 0;
        foreach ((array)($meta['files'] ?? []) as $f) {
            $rel = (string)($f['rel'] ?? '');
            if (strpos($rel, 'files/') !== 0) continue;
            $rel = substr($rel, 6);
            if (strpos($rel, $srcProject . '/') === 0) {
                $newRel = $dstProject . substr($rel, strlen($srcProject));
                $isJsonl = substr($rel, -6) === '.jsonl';
                if (!$this->copyOut($stage, $rel, $home, $newRel, $isJsonl ? $rewrite : null)) return $this->placeFailed('write_failed:' . $newRel, $id);
            } else {
                if (!$this->copyOut($stage, $rel, $home)) return $this->placeFailed('write_failed:' . $rel, $id);
            }
            $count++;
        }
        if ($count === 0) return $this->placeFailed('empty_part', $id);
        return ['ok' => true, 'placed' => true, 'chat_id' => $id, 'notes' => ["files written: $count", 'project folder: ' . $dstProject]];
    }

    public function verify(array $ctx): bool {
        $home = $this->home($ctx);
        $id = $this->sessionId($ctx);
        $launch = rtrim((string)($ctx['launchDir'] ?? ''), '/');
        if ($home === '' || $id === '' || $launch === '') return false;
        $file = $home . '/.claude/projects/' . self::slug($launch) . '/' . $id . '.jsonl';
        $fh = @fopen($file, 'rb');
        if ($fh === false) return false;
        $sawCwd = false;
        for ($i = 0; $i < 400 && ($line = fgets($fh)) !== false; $i++) {
            if (strpos($line, '"type":"bridge-session"') !== false) {
                $j = json_decode($line, true);
                if (is_array($j) && ($j['type'] ?? '') === 'bridge-session') { fclose($fh); return false; }
            }
            if (!$sawCwd && preg_match('#"cwd":"((?:[^"\\\\]|\\\\.)*)"#', $line, $m) === 1) {
                $cwd = json_decode('"' . $m[1] . '"');
                if ($cwd !== $launch && $cwd !== (string)($ctx['workspacePath'] ?? '')) { fclose($fh); return false; }
                $sawCwd = true;
            }
        }
        fclose($fh);
        return filesize($file) > 0;
    }
}
