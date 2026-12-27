<?php
declare(strict_types=1);

/**
 * <module_context>
 *     <name>StayLoginService</name>
 *     <description>"Stay logged in on this device" (docs/specs/STAY_LOGGED_IN.md, #1506). It gives the login cookie of Unraid an end date, and it ends
 *     that login on the server when the time is over.</description>
 *     <dependencies>ConfigService (stay_login_days), FileLock, AtomicWriteService</dependencies>
 *     <constraints>A session id is a login. It is never written, logged or put in an answer: only its SHA-256. The list is in memory (state root, 0600).
 *     The service removes only the one session file whose name has the stored hash. It never creates or changes a session.</constraints>
 * </module_context>
 */

namespace AICliAgents\Services;

final class StayLoginService
{
    public const DAYS = [0, 1, 7, 30];
    public const DEFAULT_DAYS = 7;
    private const LOCK_WAIT_SECONDS = 3.0;

    public static ?string $listPathForTests = null;
    public static ?string $sessionFolderForTests = null;
    public static ?string $shadowForTests = null;
    /** @var (callable(): int)|null */
    public static $clock = null;
    /** @var (callable(string, string, array<string,mixed>): bool)|null fn(cookie name, value, options) */
    public static $cookieSender = null;
    /** @var (callable(): bool)|null fn: the session of this request holds a login */
    public static $loginProbe = null;

    private static function now(): int
    {
        return self::$clock !== null ? (int)(self::$clock)() : time();
    }

    public static function listPath(): string
    {
        return self::$listPathForTests ?? rtrim(SecretPaths::stateRoot(), '/') . '/stay-login.json';
    }

    private static function sessionFolder(): string
    {
        if (self::$sessionFolderForTests !== null) return self::$sessionFolderForTests;
        // PHP also allows "N;MODE;/path".
        $parts = explode(';', (string)ini_get('session.save_path'));
        return rtrim((string)end($parts), '/');
    }

    /** The server setting. A value that is not on the list counts as Off, so a damaged value never makes a login longer. */
    public static function days(): int
    {
        $days = (int)(ConfigService::getConfig()['stay_login_days'] ?? self::DEFAULT_DAYS);
        return in_array($days, self::DAYS, true) ? $days : 0;
    }

    public static function normaliseDays(mixed $value): string
    {
        $text = is_scalar($value) ? trim((string)$value) : '';
        return ctype_digit($text) && in_array((int)$text, self::DAYS, true) ? (string)(int)$text : '0';
    }

    // ---- The login of this request -----------------------------------------------------------------------------------

    /** '' = this server can do it, else the reason in words. */
    private static function unsupportedReason(): string
    {
        if (!str_starts_with((string)session_name(), 'unraid_') || ini_get('session.save_handler') !== 'files' || !is_dir(self::sessionFolder())) {
            return 'This version of Unraid keeps its logins in another way. The plugin cannot do this here.';
        }
        return '';
    }

    /** The session id of a request that is logged in, else ''. */
    private static function sessionId(): string
    {
        $id = $_COOKIE[(string)session_name()] ?? '';
        if (!is_string($id) || preg_match('/^[A-Za-z0-9,-]{16,256}$/D', $id) !== 1) return '';
        $file = self::sessionFolder() . '/sess_' . $id;
        if (!is_file($file) || is_link($file)) return '';
        if (self::$loginProbe !== null) return (self::$loginProbe)() ? $id : '';
        // PHP takes the id from the cookie. Do not call session_id() here: PHP would then send the cookie again without its end date.
        if (session_status() !== PHP_SESSION_ACTIVE && !isset($_SESSION['unraid_login'])) @session_start(['read_and_close' => true]);
        return session_id() === $id && isset($_SESSION['unraid_login']) ? $id : '';
    }

    /**
     * Send the cookie of Unraid again. Unraid's own attributes stay (webGui/include/local_prepend.php), except the end and, while the
     * switch is on, SameSite. With Strict a browser does not send the cookie when a page opens from another app or site, or when a phone
     * brings back an old page: Unraid then showed its login page on a device that was logged in. Lax sends it when a page opens, and still
     * not with a form or a request of another site. John agreed on 27 Dec 2026; only a person turns the switch on.
     */
    private static function sendCookie(string $id, int $until): bool
    {
        $options = ['expires' => $until, 'path' => '/', 'secure' => array_key_exists('HTTPS', $_SERVER), 'httponly' => true, 'samesite' => $until > 0 ? 'Lax' : 'Strict'];
        if (self::$cookieSender !== null) return (self::$cookieSender)((string)session_name(), $id, $options);
        return setcookie((string)session_name(), $id, $options);
    }

    /** "iPhone, Chrome": what a person needs to know a device again. Only fixed words, never the text of the browser. */
    public static function deviceKind(string $agent): string
    {
        $first = static function (array $words) use ($agent): string {
            foreach ($words as $find => $name) if (stripos($agent, (string)$find) !== false) return $name;
            return '';
        };
        $device = $first(['iPhone' => 'iPhone', 'iPad' => 'iPad', 'Android' => 'Android', 'Windows' => 'Windows', 'Macintosh' => 'Mac', 'CrOS' => 'Chromebook', 'Linux' => 'Linux']);
        $browser = $first(['Edg' => 'Edge', 'OPR/' => 'Opera', 'CriOS' => 'Chrome', 'FxiOS' => 'Firefox', 'Firefox' => 'Firefox', 'Chrome' => 'Chrome', 'Safari' => 'Safari']);
        return implode(', ', array_filter([$device !== '' ? $device : 'Unknown device', $browser]));
    }

    // ---- The list ----------------------------------------------------------------------------------------------------

    /** Changes when the root password changes. The stored value is a hash of the password hash, so it tells nothing. */
    private static function rootMark(): string
    {
        foreach (@file(self::$shadowForTests ?? '/etc/shadow', FILE_IGNORE_NEW_LINES) ?: [] as $line) {
            if (str_starts_with($line, 'root:')) return hash('sha256', 'stay-login|' . explode(':', $line)[1]);
        }
        return '';
    }

    /** @return array{root:string,devices:list<array{hash:string,kind:string,since:int,until:int}>} */
    private static function load(): array
    {
        $path = self::listPath();
        $data = is_file($path) && !is_link($path) ? json_decode((string)@file_get_contents($path), true) : null;
        $devices = [];
        foreach (is_array($data) && is_array($data['devices'] ?? null) ? $data['devices'] : [] as $d) {
            if (!is_array($d) || preg_match('/^[a-f0-9]{64}$/D', (string)($d['hash'] ?? '')) !== 1) continue;
            $devices[] = ['hash' => (string)$d['hash'], 'kind' => (string)($d['kind'] ?? ''), 'since' => (int)($d['since'] ?? 0), 'until' => (int)($d['until'] ?? 0)];
        }
        return ['root' => is_array($data) ? (string)($data['root'] ?? '') : '', 'devices' => $devices];
    }

    /**
     * The one way to change the list. It first ends what is over (time, server setting, new root password) and drops a login that is gone.
     *
     * @param (callable(list<array{hash:string,kind:string,since:int,until:int}>): list<array{hash:string,kind:string,since:int,until:int}>)|null $change
     * @return list<array{hash:string,kind:string,since:int,until:int}>|null null = the list could not be saved
     */
    private static function update(?callable $change = null, ?int $days = null): ?array
    {
        $path = self::listPath();
        if ($change === null && !is_file($path)) return [];
        $saved = FileLock::run($path . '.lock', self::LOCK_WAIT_SECONDS, static function () use ($path, $change, $days): ?array {
            $list = self::load();
            $before = $list;
            $files = self::sessionFiles();
            $root = self::rootMark();
            $newPassword = $list['root'] !== '' && $root !== '' && !hash_equals($list['root'], $root);
            $limit = ($days ?? self::days()) * 86400;
            $keep = [];
            foreach ($list['devices'] as $d) {
                $file = $files[$d['hash']] ?? null;
                if ($file === null) continue;
                $d['until'] = min($d['until'], $d['since'] + $limit);
                if ($newPassword || $d['until'] <= self::now()) @unlink($file);
                else $keep[] = $d;
            }
            if ($change !== null) $keep = $change($keep);
            $new = ['root' => $root, 'devices' => $keep];
            if ($new === $before) return $keep;
            if ($keep === []) {
                @unlink($path);
                return is_file($path) ? null : [];
            }
            return AtomicWriteService::write($path, (string)json_encode($new), 0600) ? $keep : null;
        }, $busy);
        return $busy ? null : $saved;
    }

    /** @return array<string,string> hash of the session id => its file. Links are left out. */
    private static function sessionFiles(): array
    {
        $out = [];
        foreach (glob(self::sessionFolder() . '/sess_*') ?: [] as $file) {
            if (is_file($file) && !is_link($file)) $out[hash('sha256', substr(basename($file), 5))] = $file;
        }
        return $out;
    }

    // ---- What the page and the supervisor call -------------------------------------------------------------------------

    /**
     * @param list<array{hash:string,kind:string,since:int,until:int}>|null $devices
     * @return array<string,mixed>
     */
    public static function state(?array $devices = null): array
    {
        $devices ??= self::update() ?? self::load()['devices'];
        $id = self::sessionId();
        $mine = $id === '' ? '' : hash('sha256', $id);
        $here = ['on' => false, 'id' => substr($mine, 0, 16), 'until' => 0];
        $rows = [];
        foreach ($devices as $d) {
            if ($d['hash'] === $mine) $here = ['on' => true, 'until' => $d['until']] + $here;
            $rows[] = ['id' => substr($d['hash'], 0, 16), 'kind' => $d['kind'], 'since' => $d['since'], 'until' => $d['until'], 'current' => $d['hash'] === $mine];
        }
        $reason = self::unsupportedReason();
        if ($reason === '' && self::days() === 0) $reason = 'Stay logged in is Off for this server.';
        return ['status' => 'ok', 'days' => self::days(), 'supported' => self::unsupportedReason() === '', 'reason' => $reason, 'thisDevice' => $here, 'devices' => $rows];
    }

    /** @return array{status:string,reason:string,message:string} */
    private static function no(string $reason, string $message): array
    {
        return ['status' => 'error', 'reason' => $reason, 'message' => $message];
    }

    private const NOT_SAVED = 'The plugin could not save the list of devices, so nothing changed. Try again.';
    private const NOT_LOGGED_IN = 'This page has no login that the plugin can use. Log in to Unraid again, then try once more.';

    /** @return array<string,mixed> */
    public static function turnOn(bool $renew): array
    {
        $why = self::unsupportedReason();
        if ($why !== '') return self::no('not_supported', $why);
        $days = self::days();
        if ($days === 0) return self::no('off', 'Stay logged in is Off for this server. Turn it on in Settings first.');
        $id = self::sessionId();
        if ($id === '') return self::no('not_logged_in', self::NOT_LOGGED_IN);
        $hash = hash('sha256', $id);
        $now = self::now();
        $until = $now + $days * 86400;
        $kind = self::deviceKind((string)($_SERVER['HTTP_USER_AGENT'] ?? ''));
        // The list comes first: without it nothing would end the login on the server.
        $devices = self::update(static function (array $list) use ($renew, $hash, $kind, $now, &$until): array {
            foreach ($list as $d) {
                if ($d['hash'] !== $hash) continue;
                if ($renew) { $until = $d['until']; return $list; }
            }
            $list = array_values(array_filter($list, static fn(array $d): bool => $d['hash'] !== $hash));
            $list[] = ['hash' => $hash, 'kind' => $kind, 'since' => $now, 'until' => $until];
            return $list;
        });
        if ($devices === null) return self::no('not_saved', self::NOT_SAVED);
        if (!self::sendCookie($id, $until)) {
            self::update(static fn(array $list): array => array_values(array_filter($list, static fn(array $d): bool => $d['hash'] !== $hash)));
            return self::no('not_saved', 'The server could not send the new login cookie, so nothing changed. Try again.');
        }
        return self::state($devices);
    }

    /** The person stays logged in until the browser closes, as without this feature. */
    public static function turnOff(): array
    {
        $id = self::sessionId();
        if ($id === '') return self::no('not_logged_in', self::NOT_LOGGED_IN);
        $hash = hash('sha256', $id);
        $devices = self::update(static fn(array $list): array => array_values(array_filter($list, static fn(array $d): bool => $d['hash'] !== $hash)));
        if ($devices === null) return self::no('not_saved', self::NOT_SAVED);
        self::sendCookie($id, 0);
        return self::state($devices);
    }

    /** @return array<string,mixed> */
    public static function end(string $device): array
    {
        $id = self::sessionId();
        if ($id === '') return self::no('not_logged_in', self::NOT_LOGGED_IN);
        $mine = hash('sha256', $id);
        $files = self::sessionFiles();
        $found = $device === 'all';
        $devices = self::update(static function (array $list) use ($device, $mine, $files, &$found): array {
            $keep = [];
            foreach ($list as $d) {
                $hit = $device === 'all' ? $d['hash'] !== $mine : substr($d['hash'], 0, 16) === $device;
                if (!$hit) { $keep[] = $d; continue; }
                $found = true;
                if (isset($files[$d['hash']])) @unlink($files[$d['hash']]);
            }
            return $keep;
        });
        if ($devices === null) return self::no('not_saved', self::NOT_SAVED);
        if (!$found) return self::no('unknown_device', 'This device is not on the list any more.');
        return self::state($devices);
    }

    /** One step of the supervisor, and the moment after a change of the server setting ($days is the new value). */
    public static function sweep(?int $days = null): void
    {
        if (self::update(null, $days) === null) LogService::log('Stay logged in: the list of devices could not be saved.', LogService::LOG_WARN, 'StayLoginService');
    }
}
