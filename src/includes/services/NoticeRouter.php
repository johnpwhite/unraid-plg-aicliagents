<?php
/**
 * <module_context>
 *     <name>NoticeRouter</name>
 *     <description>The one place that decides how a notice of the plugin reaches the person. Each notice has a key
 *     and a class (urgent, needs_me, approval, routine). The server setting notice_push_level decides which classes
 *     also go to Unraid (a pop-up and a bell entry, and e-mail or a phone agent if the owner set that up). Every
 *     notice also becomes a sticky Activity tray notice that stays until the person dismisses it, unless the caller
 *     already writes its own tray row. This is the only PHP file that runs the Unraid notify program.
 *     Spec: docs/specs/NOTICE_ROUTING.md (#1310). Importance rules: docs/specs/NOTICE_IMPORTANCE.md (#1319).</description>
 *     <dependencies>NotifyImportance, ConfigService (settings), ActivityService (tray notice). All optional and guarded.</dependencies>
 *     <constraints>Best effort: send() never throws and never fails its caller. The bash twin is aicli_notice_send in
 *     src/scripts/storage/resolve_paths.sh; both keep the same table of classes (a guard test compares them). Only a
 *     person changes the two settings: the keys are not on the Tier 2 allow-list of the agent tools. AICLI_NOTIFY_BIN
 *     replaces the notify program in tests (AICLI_NOTIFY_SCRIPT is read second, for older tests).</constraints>
 * </module_context>
 */

namespace AICliAgents\Services;

require_once __DIR__ . '/NotifyImportance.php';

final class NoticeRouter
{
    public const LEVEL_URGENT_AND_NEEDS_ME = 'urgent_and_needs_me';
    public const LEVEL_URGENT_ONLY         = 'urgent_only';
    public const LEVEL_EVERYTHING          = 'everything';
    public const LEVEL_NONE                = 'none';
    public const LEVELS = [self::LEVEL_URGENT_AND_NEEDS_ME, self::LEVEL_URGENT_ONLY, self::LEVEL_EVERYTHING, self::LEVEL_NONE];
    public const DEFAULT_LEVEL = self::LEVEL_URGENT_AND_NEEDS_ME;

    public const CLASS_URGENT   = 'urgent';
    public const CLASS_NEEDS_ME = 'needs_me';
    public const CLASS_APPROVAL = 'approval';
    public const CLASS_ROUTINE  = 'routine';

    /** The Unraid notify program. Fixed: only a test variable replaces it. */
    private const NOTIFY_PROGRAM = '/usr/local/emhttp/plugins/dynamix/scripts/notify';

    /**
     * The notice table: key => class. Data loss or data at risk, a protection that stopped, work that cannot go on:
     * urgent. A script run that failed: needs_me. A decision that waits: approval. Everything else is news: routine.
     * Keep it in step with aicli_notice_class in resolve_paths.sh.
     */
    public const CATALOG = [
        'consolidation_disabled'     => self::CLASS_URGENT,
        'storage_path_drift'         => self::CLASS_URGENT,
        'missing_layer'              => self::CLASS_URGENT,
        'layer_corruption'           => self::CLASS_URGENT,
        'bake_no_space'              => self::CLASS_URGENT,
        'storage_target_timeout'     => self::CLASS_URGENT,
        'storage_pressure_critical'  => self::CLASS_URGENT,
        'boot_disk_critical'         => self::CLASS_URGENT,
        'layer_damaged_at_mount'     => self::CLASS_URGENT,
        'fat32_refused'              => self::CLASS_URGENT,
        'health_fail'                => self::CLASS_URGENT,
        'saved_file_damaged'         => self::CLASS_URGENT,
        'relay_owner_down'           => self::CLASS_URGENT,
        'boot_integrity_loss'        => self::CLASS_URGENT,
        'run_failed'                 => self::CLASS_NEEDS_ME,
        'run_ended_unreported'       => self::CLASS_NEEDS_ME,
        'run_script_wants'           => self::CLASS_APPROVAL,
        'run_access_asked'           => self::CLASS_APPROVAL,
        'run_needs_approval'         => self::CLASS_APPROVAL,
        'command_approval'           => self::CLASS_APPROVAL,
        'op_timeout'                 => self::CLASS_ROUTINE,
        'agent_update_not_activated' => self::CLASS_ROUTINE,
        'convert_done'               => self::CLASS_ROUTINE,
        'convert_failed'             => self::CLASS_ROUTINE,
        'consolidate_incomplete'     => self::CLASS_ROUTINE,
        'storage_pressure_high'      => self::CLASS_ROUTINE,
        'maintenance_waiting'        => self::CLASS_ROUTINE,
        'boot_disk_warning'          => self::CLASS_ROUTINE,
        'boot_tidy_started'          => self::CLASS_ROUTINE,
        'boot_tidy_postponed'        => self::CLASS_ROUTINE,
        'boot_tidy_finished'         => self::CLASS_ROUTINE,
        'health_warning'             => self::CLASS_ROUTINE,
        'agent_update_available'     => self::CLASS_ROUTINE,
        'hub_instructions_changed'   => self::CLASS_ROUTINE,
        'run_refused'                => self::CLASS_ROUTINE,
        'run_done'                   => self::CLASS_ROUTINE,
        'run_started'                => self::CLASS_ROUTINE,
        'run_keepopen_ended'         => self::CLASS_ROUTINE,
        'helper_closed'              => self::CLASS_ROUTINE,
        'boot_integrity_recovery'    => self::CLASS_ROUTINE,
        'convert_offer'              => self::CLASS_ROUTINE,
    ];

    /** Keys whose caller already writes its own Activity tray row (a run card, the boot disk row, an approval). */
    public const OWN_TRAY_ROW = [
        'bake_no_space', 'boot_disk_critical', 'relay_owner_down', 'run_failed', 'run_script_wants', 'run_access_asked',
        'run_needs_approval', 'command_approval', 'maintenance_waiting', 'boot_disk_warning', 'run_refused', 'run_done',
        'run_started', 'helper_closed',
    ];

    /** @var array{level:string,approvals:bool}|null test seam: replaces the stored settings */
    public static ?array $settingsForTests = null;

    /** @var callable|null test seam: fn(string $message, string $subject): void replaces the Relay post */
    public static $relayPosterForTests = null;

    /**
     * The id of the tray row of a notice: stable for the notice key and its identity (an entity, a rate key), so a
     * repeat with other numbers updates the same row and adds none. Safe characters only, at most 128 long.
     */
    public static function trayId(string $key, string $identity = ''): string
    {
        $safeKey = preg_replace('/[^A-Za-z0-9_]/', '', $key) ?? '';
        $id = 'notice_' . $safeKey;
        if ($identity === '') return $id;
        $s = preg_replace('/[^A-Za-z0-9_]/', '_', $identity) ?? '';
        if (strlen($s) > 60) $s = substr($s, 0, 40) . '_' . substr(sha1($identity), 0, 10);
        return $id . '_' . $s;
    }

    /** The class of a key. An unknown key is urgent when its severity maps to alert, else routine: never hidden by mistake. */
    public static function classOf(string $key, string $severity = 'normal'): string
    {
        if (isset(self::CATALOG[$key])) return self::CATALOG[$key];
        return NotifyImportance::map($severity) === 'alert' ? self::CLASS_URGENT : self::CLASS_ROUTINE;
    }

    public static function hasOwnTrayRow(string $key): bool
    {
        return in_array($key, self::OWN_TRAY_ROW, true);
    }

    /** A stored level, or the default for any other value. */
    public static function cleanLevel($value): string
    {
        $v = is_string($value) ? trim($value) : '';
        return in_array($v, self::LEVELS, true) ? $v : self::DEFAULT_LEVEL;
    }

    /** @return array{level:string,approvals:bool} */
    public static function settings(): array
    {
        if (self::$settingsForTests !== null) return self::$settingsForTests;
        try {
            $c = ConfigService::getConfig();
            return [
                'level'     => self::cleanLevel($c['notice_push_level'] ?? ''),
                'approvals' => (string)($c['notice_push_approvals'] ?? '1') !== '0',
            ];
        } catch (\Throwable $e) {
            return ['level' => self::DEFAULT_LEVEL, 'approvals' => true];
        }
    }

    /** Does a notice of this class go to Unraid at this level? Pure. */
    public static function shouldPush(string $class, string $level, bool $approvals): bool
    {
        switch (self::cleanLevel($level)) {
            case self::LEVEL_NONE:
                return false;
            case self::LEVEL_URGENT_ONLY:
                return $class === self::CLASS_URGENT;
            case self::LEVEL_EVERYTHING:
                return $class !== self::CLASS_APPROVAL || $approvals;
            default:
                return $class === self::CLASS_URGENT || $class === self::CLASS_NEEDS_ME
                    || ($class === self::CLASS_APPROVAL && $approvals);
        }
    }

    /** The notify program. AICLI_NOTIFY_BIN first, AICLI_NOTIFY_SCRIPT second (older tests), else the fixed path. */
    public static function program(bool $fixed = false): string
    {
        // A caller that can run in the environment of an untrusted script (aicli-run, an agent tool) asks for the
        // fixed path: no variable may point it at another program (finding 7 of AGENT_RUN_ENTRY_POINT.md).
        if ($fixed) return self::NOTIFY_PROGRAM;
        foreach (['AICLI_NOTIFY_BIN', 'AICLI_NOTIFY_SCRIPT'] as $var) {
            $v = getenv($var);
            if (is_string($v) && $v !== '') return $v;
        }
        return self::NOTIFY_PROGRAM;
    }

    /**
     * The notify command line. -e names the plugin (or $event), -s the subject, -d the text (never empty),
     * -i one of normal|warning|alert, -l a page link, -x one ticket for each event name. Pure.
     */
    public static function pushCommand(string $program, string $subject, string $description, string $severity,
                                       ?string $link = null, ?string $event = null, bool $once = false): string
    {
        $text = $description !== '' ? $description : $subject;
        $cmd = escapeshellarg($program)
            . ' -e ' . escapeshellarg($event !== null && $event !== '' ? $event : 'AICliAgents')
            . ' -s ' . escapeshellarg($subject)
            . ' -d ' . escapeshellarg($text)
            . ' -i ' . escapeshellarg(NotifyImportance::map($severity));
        if ($link !== null && $link !== '') $cmd .= ' -l ' . escapeshellarg($link);
        if ($once) $cmd .= ' -x';
        return $cmd;
    }

    /**
     * Route one notice.
     *
     * $opts: severity (normal|warning|alert|critical, default normal), link (a page address), event (a custom -e),
     * once (-x), push (callable fn(string $subject, string $description, string $importance): void that replaces
     * the notify program: a test seam), tray (false = write no tray notice), trayId (a fixed tray row id),
     * fixedProgram (true = ignore AICLI_NOTIFY_BIN: for a caller in the environment of an untrusted script),
     * identity (the entity or rate key: the tray row id is stable for the key and this identity), trayRunning (true =
     * the row is in progress, a later notice with the same trayId closes it), relay (true = also post the notice to
     * the Relay topic, as the old notify path did).
     *
     * @param array<string,mixed> $opts
     * @return array{push:bool,tray:bool,class:string}
     */
    public static function send(string $key, string $subject, string $description, array $opts = []): array
    {
        $severity = (string)($opts['severity'] ?? 'normal');
        $class = self::classOf($key, $severity);
        $out = ['push' => false, 'tray' => false, 'class' => $class];
        try {
            $s = self::settings();
            if (self::shouldPush($class, $s['level'], $s['approvals'])) {
                $out['push'] = self::push($subject, $description, $severity, $opts);
            }
        } catch (\Throwable $e) {
            // Best effort.
        }
        try {
            if (($opts['tray'] ?? true) !== false && !self::hasOwnTrayRow($key)) {
                $id = self::trayNotice($key, $severity, $subject, $description,
                    isset($opts['trayId']) ? (string)$opts['trayId'] : null, !empty($opts['trayRunning']), (string)($opts['identity'] ?? ''));
                $out['tray'] = $id !== null;
            }
        } catch (\Throwable $e) {
            // Best effort.
        }
        // The old notify path also posted the notice to the Relay topic. A notice that asks for it keeps that post.
        // A caller with its own push seam is a test; it posts nothing. The Relay must never block a notice.
        if (!empty($opts['relay']) && !isset($opts['push'])) {
            try {
                if (self::$relayPosterForTests !== null) {
                    call_user_func(self::$relayPosterForTests, $description !== '' ? $description : $subject, $subject);
                } else {
                    AgentRelayService::publishUnraidNotification($description !== '' ? $description : $subject, $subject);
                }
            } catch (\Throwable $e) {
                // Best effort.
            }
        }
        return $out;
    }

    /** Run the program (or the seam). True when a push was handed on. */
    private static function push(string $subject, string $description, string $severity, array $opts): bool
    {
        $text = $description !== '' ? $description : $subject;
        if (isset($opts['push']) && is_callable($opts['push'])) {
            call_user_func($opts['push'], $subject, $text, NotifyImportance::map($severity));
            return true;
        }
        $program = self::program(!empty($opts['fixedProgram']));
        if (!is_file($program)) return false;
        $cmd = self::pushCommand($program, $subject, $text, $severity,
            isset($opts['link']) ? (string)$opts['link'] : null,
            isset($opts['event']) ? (string)$opts['event'] : null,
            !empty($opts['once']));
        // nosemgrep: php.lang.security.exec-use.exec-use
        @exec($cmd . ' >/dev/null 2>&1');
        return true;
    }

    /**
     * The sticky tray notice: it stays until the person dismisses it. A warning or an alert is a failed row (the text
     * is the error); a normal notice is a finished row (the text is the step). The id is stable for the key and its
     * identity (see trayId), so a repeat with other text updates the same row. $running writes a row that is still in
     * progress (a tidy-up that started); a later notice with the same id closes it.
     * Returns the row id, or null when no row could be written.
     */
    public static function trayNotice(string $key, string $severity, string $subject, string $description, ?string $id = null,
                                      bool $running = false, string $identity = ''): ?string
    {
        if (!class_exists(ActivityService::class)) return null;
        $safeKey = preg_replace('/[^A-Za-z0-9_]/', '', $key) ?? '';
        $opId = ($id !== null && $id !== '') ? $id : self::trayId($key, $identity);
        $text = $description !== '' ? $description : $subject;
        $meta = ['kind' => 'notice', 'noticeKey' => $safeKey];
        if ($running) {
            $entry = ActivityService::register($opId, 'storage', $subject, ['meta' => $meta]);
            if ($entry === null) return null;
            ActivityService::wait($opId, $text);
            return $opId;
        }
        if (NotifyImportance::map($severity) === 'normal') {
            $extra = ['status' => 'done', 'progress' => 100, 'step' => $text, 'meta' => $meta];
        } else {
            $extra = ['status' => 'failed', 'error' => $text, 'recovery' => null, 'meta' => $meta];
        }
        return ActivityService::register($opId, 'system', $subject, $extra) === null ? null : $opId;
    }
}
