<?php
/**
 * <module_context>
 *     <name>NotifyImportance</name>
 *     <description>The one PHP rule that turns a plugin severity word into an importance
 *     that Unraid's notify script accepts. Unraid knows only normal, warning and alert.
 *     For any other word it finds no setting, so the notice goes to the archive only: no
 *     pop-up, no bell entry, no e-mail. Spec: docs/specs/NOTICE_IMPORTANCE.md (#1319).</description>
 *     <dependencies>none (pure; the standalone script boot-consolidate-relaunch.php loads it by itself)</dependencies>
 *     <constraints>Pure. The bash twin is aicli_notify_importance in
 *     src/scripts/storage/resolve_paths.sh; both must keep the same table.</constraints>
 * </module_context>
 */

namespace AICliAgents\Services;

final class NotifyImportance
{
    /** The values the Unraid notify script accepts for -i. */
    public const ACCEPTED = ['normal', 'warning', 'alert'];

    /**
     * Map a severity word to normal, warning or alert.
     * critical, error, fatal and urgent become alert. warning and warn stay warning.
     * Everything else (tasks, info, an empty word) becomes normal.
     */
    public static function map(string $severity): string
    {
        switch (strtolower(trim($severity))) {
            case 'alert':
            case 'critical':
            case 'error':
            case 'fatal':
            case 'urgent':
                return 'alert';
            case 'warning':
            case 'warn':
                return 'warning';
            default:
                return 'normal';
        }
    }
}
