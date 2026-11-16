<?php
/**
 * <module_context>
 *     <name>HistoryCarryBase</name>
 *     <description>Shared helpers of the chat-history adapters: the part folder (stageDir with files/ and
 *     meta.json), the safe copy of one file or folder, the path map for one move, atomic writes. An
 *     adapter extends this class.</description>
 *     <dependencies>HistoryCarry, HistoryCarryGuard, WorkspaceMovePathMap</dependencies>
 *     <constraints>Every file copy goes through copyIn() or copyTreeIn(), which refuse a credential path,
 *     a symlink and a path with "..". No function here reads the plugin config or the live home: the
 *     home comes from the context.</constraints>
 * </module_context>
 */

namespace AICliAgents\Services;

abstract class HistoryCarryBase implements HistoryCarry {
    /** Chat ids that mean "no conversation". */
    private const NO_CHAT = ['', '_fresh_'];

    // ---------- context helpers ----------

    /** @param array<string,mixed> $ctx */
    protected function home(array $ctx): string {
        return rtrim((string)($ctx['home'] ?? ''), '/');
    }

    /** @param array<string,mixed> $ctx */
    protected function sessionId(array $ctx): string {
        $id = (string)($ctx['sessionId'] ?? '');
        return in_array($id, self::NO_CHAT, true) ? '' : $id;
    }

    /** @param array<string,mixed> $ctx */
    protected function stage(array $ctx): string {
        return rtrim((string)($ctx['stageDir'] ?? ''), '/');
    }

    /** @param array<string,mixed> $ctx */
    protected function version(array $ctx): ?string {
        $v = $ctx['agentVersion'] ?? null;
        return is_string($v) && $v !== '' ? $v : null;
    }

    /** The path map of this move plus source launch folder to target launch folder. */
    protected function mapFor(WorkspaceMovePathMap $map, string $sourceLaunch, string $targetLaunch): WorkspaceMovePathMap {
        $m = WorkspaceMovePathMap::fromArray($map->all());
        if ($sourceLaunch !== '' && $targetLaunch !== '') $m->add($sourceLaunch, $targetLaunch);
        return $m;
    }

    // ---------- result shapes ----------

    /** @param list<string> $notes @return array<string,mixed> */
    protected function nothing(string $reason, array $notes = []): array {
        return ['ok' => true, 'carried' => false, 'agent_id' => $this->agentId(), 'session_id' => '', 'agent_version' => null,
                'files' => [], 'notes' => $notes, 'reason' => $reason];
    }

    /** @return array<string,mixed> */
    protected function failed(string $error): array {
        return ['ok' => false, 'carried' => false, 'agent_id' => $this->agentId(), 'session_id' => '', 'agent_version' => null,
                'files' => [], 'notes' => [], 'error' => $error];
    }

    /** @return array<string,mixed> */
    protected function placeFailed(string $error, string $chatId = ''): array {
        return ['ok' => false, 'placed' => false, 'chat_id' => $chatId, 'notes' => [], 'error' => $error];
    }

    /**
     * Write meta.json and add the file list of the stage folder. Returns the meta.
     *
     * @param array<string,mixed> $meta
     * @return array<string,mixed>
     */
    protected function finishPart(string $stage, array $meta): array {
        $meta['files'] = $this->listFiles($stage, ['meta.json']);
        $meta['ok'] = true;
        $meta['carried'] = true;
        $meta['agent_id'] = $this->agentId();
        $meta['notes'] = $meta['notes'] ?? [];
        $this->writeAtomic($stage . '/meta.json', (string)json_encode($meta, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
        return $meta;
    }

    /** @return array<string,mixed>|null */
    protected function readMeta(string $stage): ?array {
        $raw = @file_get_contents($stage . '/meta.json');
        $j = is_string($raw) ? json_decode($raw, true) : null;
        return is_array($j) && ($j['agent_id'] ?? '') === $this->agentId() ? $j : null;
    }

    // ---------- file helpers ----------

    /** Make a folder (mode 0700: a chat is private). */
    protected function mkdir(string $dir): bool {
        return is_dir($dir) || @mkdir($dir, 0700, true) || is_dir($dir);
    }

    /** Atomic write: temp file in the same folder, then rename. */
    protected function writeAtomic(string $path, string $data): bool {
        if (!$this->mkdir(dirname($path))) return false;
        $tmp = $path . '.tmp-' . bin2hex(random_bytes(4));
        if (@file_put_contents($tmp, $data) === false) return false;
        @chmod($tmp, 0600);
        if (!@rename($tmp, $path)) { @unlink($tmp); return false; }
        return true;
    }

    /**
     * Copy one file from the home into the part: $home/$rel becomes $stage/files/$rel.
     * Refuses a credential path, a symlink and a path with "..". True when copied.
     */
    protected function copyIn(string $home, string $rel, string $stage): bool {
        if (!HistoryCarryGuard::isSafeRel($rel) || HistoryCarryGuard::isForbiddenPath($rel)) return false;
        $src = $home . '/' . $rel;
        if (is_link($src) || !is_file($src)) return false;
        $dst = $stage . '/files/' . $rel;
        if (!$this->mkdir(dirname($dst))) return false;
        return @copy($src, $dst) && @chmod($dst, 0600);
    }

    /** Copy a folder tree from the home into the part. Returns the number of files copied. */
    protected function copyTreeIn(string $home, string $relDir, string $stage): int {
        if (!HistoryCarryGuard::isSafeRel($relDir) || HistoryCarryGuard::isForbiddenPath($relDir)) return 0;
        $base = $home . '/' . $relDir;
        if (is_link($base) || !is_dir($base)) return 0;
        $n = 0;
        $it = new \RecursiveIteratorIterator(new \RecursiveCallbackFilterIterator(
            new \RecursiveDirectoryIterator($base, \FilesystemIterator::SKIP_DOTS),
            static function (\SplFileInfo $c) { return !$c->isLink(); }
        ));
        /** @var \SplFileInfo $f */
        foreach ($it as $f) {
            if (!$f->isFile()) continue;
            $rel = $relDir . '/' . ltrim(substr($f->getPathname(), strlen($base)), '/');
            if ($this->copyIn($home, $rel, $stage)) $n++;
        }
        return $n;
    }

    /**
     * Put a part file into the home: $stage/files/$rel becomes $home/$rel. $transform (optional) maps the
     * file content line by line to the new content. Returns true when written.
     *
     * @param null|callable(string):?string $lineFn returns the new line, or null to drop the line
     */
    protected function copyOut(string $stage, string $rel, string $home, ?string $newRel = null, ?callable $lineFn = null): bool {
        $newRel = $newRel ?? $rel;
        if (!HistoryCarryGuard::isSafeRel($rel) || !HistoryCarryGuard::isSafeRel($newRel)) return false;
        if (HistoryCarryGuard::isForbiddenPath($rel) || HistoryCarryGuard::isForbiddenPath($newRel)) return false;
        $src = $stage . '/files/' . $rel;
        if (is_link($src) || !is_file($src)) return false;
        $dst = $home . '/' . $newRel;
        if (!$this->mkdir(dirname($dst))) return false;
        $tmp = $dst . '.tmp-' . bin2hex(random_bytes(4));
        if ($lineFn === null) {
            if (!@copy($src, $tmp)) return false;
        } else {
            $in = @fopen($src, 'rb');
            $out = @fopen($tmp, 'wb');
            if ($in === false || $out === false) { if ($in) fclose($in); if ($out) fclose($out); @unlink($tmp); return false; }
            while (($line = fgets($in)) !== false) {
                $new = $lineFn($line);
                if ($new !== null) fwrite($out, $new);
            }
            fclose($in);
            fclose($out);
        }
        @chmod($tmp, 0600);
        if (!@rename($tmp, $dst)) { @unlink($tmp); return false; }
        $this->notePlaced($stage, $dst);
        return true;
    }

    /** Remember a file place() wrote, in stageDir/placed.json, so remove() can undo exactly it. */
    protected function notePlaced(string $stage, string $path): void {
        $file = $stage . '/placed.json';
        $list = json_decode((string)@file_get_contents($file), true);
        $list = is_array($list) ? $list : [];
        if (!in_array($path, $list, true)) $list[] = $path;
        $this->writeAtomic($file, (string)json_encode(array_values($list), JSON_UNESCAPED_SLASHES));
    }

    /**
     * Undo place(): unlink every file noted by copyOut (only below the home), remove the folders that
     * became empty, then let the adapter remove its rows and index entries.
     */
    public function remove(array $ctx): void {
        try {
            $home = $this->home($ctx);
            $stage = $this->stage($ctx);
            if ($home === '' || $stage === '') return;
            $list = json_decode((string)@file_get_contents($stage . '/placed.json'), true);
            foreach (is_array($list) ? $list : [] as $path) {
                $path = (string)$path;
                if (strpos($path, $home . '/') !== 0 || strpos($path, '..') !== false) continue;
                if (is_file($path) || is_link($path)) @unlink($path);
                for ($d = dirname($path); strlen($d) > strlen($home) && strpos($d, $home . '/') === 0; $d = dirname($d)) {
                    if (!@rmdir($d)) break;   // stops at the first folder that is not empty
                }
            }
            @unlink($stage . '/placed.json');
            $this->removeExtra($ctx);
        } catch (\Throwable $e) {
            // best effort
        }
    }

    /** Hook for remove(): rows and index entries that are not plain files. */
    protected function removeExtra(array $ctx): void {}

    /** Files of a part folder: [{rel, size, sha256}] relative to the stage folder. @param list<string> $skip @return list<array{rel:string,size:int,sha256:string}> */
    protected function listFiles(string $stage, array $skip = []): array {
        $out = [];
        if (!is_dir($stage)) return $out;
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($stage, \FilesystemIterator::SKIP_DOTS));
        /** @var \SplFileInfo $f */
        foreach ($it as $f) {
            if (!$f->isFile() || $f->isLink()) continue;
            $rel = ltrim(substr($f->getPathname(), strlen($stage)), '/');
            if (in_array($rel, $skip, true)) continue;
            $out[] = ['rel' => $rel, 'size' => (int)$f->getSize(), 'sha256' => (string)hash_file('sha256', $f->getPathname())];
        }
        usort($out, static fn($a, $b) => strcmp($a['rel'], $b['rel']));
        return $out;
    }

    /** Replace every `"<key>":"<path>"` string value in one JSON line, with the path map. */
    protected function rewriteJsonStringField(string $line, string $key, WorkspaceMovePathMap $map): string {
        if (strpos($line, '"' . $key . '"') === false) return $line;
        $re = '#"' . preg_quote($key, '#') . '":"((?:[^"\\\\]|\\\\.)*)"#';
        return (string)preg_replace_callback($re, function (array $m) use ($key, $map): string {
            $val = json_decode('"' . $m[1] . '"');
            if (!is_string($val)) return $m[0];
            $new = $map->rewritePath($val);
            if ($new === null) return $m[0];
            return '"' . $key . '":' . json_encode($new, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        }, $line);
    }

    /** Replace the strings of `"<key>":[ "a", "b" ]` in one JSON line, with the path map. */
    protected function rewriteJsonStringList(string $line, string $key, WorkspaceMovePathMap $map): string {
        if (strpos($line, '"' . $key . '"') === false) return $line;
        $re = '#"' . preg_quote($key, '#') . '":\[((?:[^\[\]"]|"(?:[^"\\\\]|\\\\.)*")*)\]#';
        return (string)preg_replace_callback($re, function (array $m) use ($key, $map): string {
            $arr = json_decode('[' . $m[1] . ']', true);
            if (!is_array($arr)) return $m[0];
            foreach ($arr as $i => $v) {
                if (is_string($v)) $arr[$i] = $map->rewritePath($v) ?? $v;
            }
            return '"' . $key . '":' . json_encode($arr, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        }, $line);
    }

    /** Is this id a safe chat id (no slash, no dots-only)? */
    protected function isUuid(string $id): bool {
        return preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/Di', $id) === 1;
    }
}
