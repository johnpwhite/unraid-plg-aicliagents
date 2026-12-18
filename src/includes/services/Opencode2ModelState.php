<?php
declare(strict_types=1);

namespace AICliAgents\Services;

/**
 * #1150: the model an OpenCode 2 workspace starts with.
 *
 * OpenCode 2 reads the `model` key of its config files, but its terminal screen starts on the first entry of `recent`
 * in the SHARED state file `<home>/.local/share/opencode2-xdg/state/opencode/model.json` (the model any workspace used
 * last), and on the `variant` that the same file keeps for each model. So a helper did not start on the model set for
 * it. Just before the start, the plugin moves the wanted model to the front of `recent` (and sets its variant).
 *
 * The state folder stays shared on purpose: it also holds `service.json`, the record of the one OpenCode 2 server that
 * every workspace uses. A state folder for each helper would start a separate server for each helper.
 *
 * The wanted model, in order: the model given at the spawn (`aicli_spawn_workspace` model and effort), the `model` of
 * the workspace folder's own `opencode.json`, and for a sub-agent the `model` of the global OpenCode 2 config.
 * A workspace a person made, with no model of its own, is left as it is.
 *
 * #1352: a `model` key in a config file wins over `recent`, and the last config wins. So a model given at the spawn also
 * goes along as the last config of this one start (startConfig, exported as OPENCODE_CONFIG_CONTENT by aicli-shell.sh).
 *
 * Spec: docs/specs/OPENCODE_V2_AGENT.md ("The model of a workspace").
 */
final class Opencode2ModelState
{
    /** provider/model, as OpenCode 2 writes it. The model part may hold more slashes (openrouter/openrouter/free). */
    public const MODEL_RE = '#^[A-Za-z0-9._-]{1,40}/[A-Za-z0-9._:/-]{1,80}$#D';
    /** The reasoning variants OpenCode 2 shows with /variants. */
    public const VARIANTS = ['minimal', 'low', 'medium', 'high', 'xhigh', 'max'];

    public static function stateFile(string $home): string
    {
        return rtrim($home, '/') . '/.local/share/opencode2-xdg/state/opencode/model.json';
    }

    public static function globalConfigFile(string $home): string
    {
        return rtrim($home, '/') . '/.local/share/opencode2-xdg/config/opencode/opencode.json';
    }

    /**
     * Put $model first in `recent` and, when $variant is given, set its variant. Keeps every other key and entry.
     * Returns false when nothing was written (a bad name, or the state folder does not exist).
     */
    public static function prefer(string $stateFile, string $model, string $variant = ''): bool
    {
        if (preg_match(self::MODEL_RE, $model) !== 1) return false;
        if ($variant !== '' && !in_array($variant, self::VARIANTS, true)) return false;
        $dir = dirname($stateFile);
        if (!is_dir($dir)) return false;
        $raw = @file_get_contents($stateFile);
        $data = is_string($raw) && $raw !== '' ? json_decode($raw, true) : [];
        if (!is_array($data)) return false; // an unreadable file is OpenCode's own: never overwrite it
        [$provider, $modelId] = explode('/', $model, 2);
        $recent = [['providerID' => $provider, 'modelID' => $modelId]];
        foreach ((array)($data['recent'] ?? []) as $r) {
            if (!is_array($r)) continue;
            if ((string)($r['providerID'] ?? '') === $provider && (string)($r['modelID'] ?? '') === $modelId) continue;
            $recent[] = $r;
        }
        $data['recent'] = $recent;
        if ($variant !== '') {
            $v = is_array($data['variant'] ?? null) ? $data['variant'] : [];
            $v[$model] = $variant;
            $data['variant'] = $v;
        }
        $json = json_encode($data, JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
        if (!is_string($json)) return false;
        $tmp = $stateFile . '.aicli-' . getmypid() . '.tmp';
        if (@file_put_contents($tmp, $json) === false) { @unlink($tmp); return false; }
        $perm = @fileperms($stateFile);
        @chmod($tmp, is_int($perm) ? ($perm & 0777) : 0644);
        if (!@rename($tmp, $stateFile)) { @unlink($tmp); return false; }
        return true;
    }

    /** The `model` key of a JSON config file, or '' (no file, no key, or a name OpenCode would not take). */
    public static function configModel(string $file): string
    {
        $raw = @file_get_contents($file);
        if (!is_string($raw) || $raw === '') return '';
        $data = json_decode($raw, true);
        $m = is_array($data) ? trim((string)($data['model'] ?? '')) : '';
        return preg_match(self::MODEL_RE, $m) === 1 ? $m : '';
    }

    /**
     * The model this workspace should start on: ['model' => ..., 'variant' => ..., 'source' => spawn|project|global]
     * or null to leave the shared choice as it is.
     * @param array<string,mixed>|null $record the workspace record
     */
    public static function wanted(?array $record, string $path, string $home): ?array
    {
        $spawn = is_array($record['spawn'] ?? null) ? $record['spawn'] : [];
        $m = trim((string)($spawn['model'] ?? ''));
        $v = trim((string)($spawn['effort'] ?? ''));
        if ($m !== '' && preg_match(self::MODEL_RE, $m) === 1) {
            return ['model' => $m, 'variant' => in_array($v, self::VARIANTS, true) ? $v : '', 'source' => 'spawn'];
        }
        if ($path !== '') {
            foreach (['/opencode.json', '/.opencode/opencode.json'] as $rel) {
                $pm = self::configModel(rtrim($path, '/') . $rel);
                if ($pm !== '') return ['model' => $pm, 'variant' => '', 'source' => 'project'];
            }
        }
        $by = (string)($record['createdBy'] ?? '');
        // #1288: a top-level workspace that an agent made with a tool (`createdVia`) is not a person's workspace: it
        // has `createdBy` human, but it gets the global model like a helper does.
        $viaTool = $record !== null && (string)($record['createdVia'] ?? '') !== '';
        if ($record !== null && (($by !== '' && $by !== 'human') || $viaTool)) {
            $gm = self::configModel(self::globalConfigFile($home));
            if ($gm !== '') return ['model' => $gm, 'variant' => '', 'source' => 'global'];
        }
        return null;
    }

    /**
     * #1288: the display names that the footer of the OpenCode 2 screen shows for a model, read from its models cache
     * (`<home>/.cache/opencode/models.json`: `.<provider>.models.<modelId>.name` and `.<provider>.name`).
     * Returns the names that are known, in the order model, provider. An unknown name is left out.
     *
     * @return list<string>
     */
    public static function displayNames(string $home, string $model): array
    {
        if (preg_match(self::MODEL_RE, $model) !== 1) return [];
        $raw = @file_get_contents(rtrim($home, '/') . '/.cache/opencode/models.json');
        $data = is_string($raw) && $raw !== '' ? json_decode($raw, true) : null;
        if (!is_array($data)) return [];
        [$provider, $modelId] = explode('/', $model, 2);
        $p = $data[$provider] ?? null;
        if (!is_array($p)) return [];
        $m = trim((string)($p['models'][$modelId]['name'] ?? ''));
        $pn = trim((string)($p['name'] ?? ''));
        if ($m === '') return [];
        return $pn === '' ? [$m] : [$m, $pn];
    }

    /**
     * #1288: the model text of the footer line of an OpenCode 2 screen ("Build auto · Iceman Contributor Free OpenCode Go"),
     * read from the bottom rows. Null when no footer line shows. The screen starts on a built-in default and switches to
     * the saved model a few seconds later, and a message sent before the switch runs on the default.
     */
    public static function footerModel(string $screen): ?string
    {
        $lines = preg_split('/\R/', rtrim($screen)) ?: [];
        foreach (array_slice(array_reverse($lines), 0, 8) as $line) {
            if (preg_match('/\bBuild(?: auto)?\s*·\s*(\S.*?)\s*$/u', $line, $m) === 1) {
                return (string)preg_replace('/\s+/u', ' ', $m[1]);
            }
        }
        return null;
    }

    /**
     * #1341: the model the screen should end on: the workspace's own, else the one of the global config, else ''.
     * @param array<string,mixed>|null $record the workspace record
     */
    public static function expected(?array $record, string $path, string $home): string
    {
        return self::wanted($record, $path, $home)['model'] ?? self::configModel(self::globalConfigFile($home));
    }

    /** #1341: whether a footer text names a model that can run. OpenCode 2 marks one it does not know "(unavailable)". */
    /** #1388: the provider labels that the footer shows after the model name, longest first, and their provider ids. */
    private const FOOTER_PROVIDERS = ['OpenCode Go' => 'opencode-go', 'OpenCode API' => 'opencode', 'OpenCode Zen' => 'opencode', 'OpenRouter' => 'openrouter', 'OpenCode' => 'opencode'];

    /**
     * #1388: the provider id of the model that the footer shows ("DeepSeek V4.1 Flash 1214 OpenCode Go · max" gives "opencode-go"), or ''
     * when the label is not known. Pure.
     */
    public static function footerProvider(string $footer): string
    {
        $text = trim((string)preg_replace('/\s*·\s*\S+\s*$/u', '', trim($footer)));
        foreach (self::FOOTER_PROVIDERS as $label => $id) {
            if ($text === $label || str_ends_with($text, ' ' . $label)) return $id;
        }
        return '';
    }

    public static function footerUsable(string $footer): bool
    {
        return preg_match('/\(unavailable\)|No (?:model|provider) selected|Connect a provider/i', $footer) !== 1;
    }

    /**
     * #1352: the config text that makes the model given at the spawn win over the global config, or '' when there is no
     * such model (a project or global model is in a config file already, so it wins by itself).
     * @param array<string,mixed>|null $record the workspace record
     */
    public static function startConfig(?array $record, string $path, string $home): string
    {
        $want = self::wanted($record, $path, $home);
        if ($want === null || $want['source'] !== 'spawn') return '';
        $model = $want['model'] . ($want['variant'] !== '' ? '#' . $want['variant'] : '');
        return (string)json_encode(['model' => $model], JSON_UNESCAPED_SLASHES);
    }

    /** startConfig() for a saved workspace. @return string '' when the workspace is not found */
    public static function startConfigFor(string $id, string $home): string
    {
        foreach (ConfigService::getWorkspaces()['sessions'] ?? [] as $w) {
            if ((string)($w['id'] ?? '') === $id) return self::startConfig($w, (string)($w['path'] ?? ''), $home);
        }
        return '';
    }

    /** Called by the start of an OpenCode 2 workspace. Best effort: a failure never stops the start. */
    public static function applyForStart(string $id, string $path, string $home): void
    {
        try {
            $record = null;
            foreach (ConfigService::getWorkspaces()['sessions'] ?? [] as $w) {
                if ((string)($w['id'] ?? '') === $id) { $record = $w; break; }
            }
            $want = self::wanted(is_array($record) ? $record : null, $path, $home);
            if ($want === null) return;
            if (self::prefer(self::stateFile($home), $want['model'], $want['variant'])) {
                LogService::log("OpenCode 2 workspace $id starts on the model {$want['model']}" . ($want['variant'] !== '' ? " ({$want['variant']})" : '') . " (from the {$want['source']} setting).", LogService::LOG_INFO, 'Opencode2ModelState');
            }
        } catch (\Throwable $e) { /* best effort */ }
    }
}
