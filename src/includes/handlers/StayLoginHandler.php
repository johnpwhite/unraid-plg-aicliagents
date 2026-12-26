<?php
declare(strict_types=1);

/**
 * <module_context>
 *     <name>StayLoginHandler</name>
 *     <description>The page actions of "Stay logged in on this device" (docs/specs/STAY_LOGGED_IN.md, #1506).</description>
 *     <dependencies>StayLoginService</dependencies>
 *     <constraints>Thin. A person only: a longer login loosens a protection. AICliAjax has checked the method and the CSRF token and has put the POST fields into $_GET.</constraints>
 * </module_context>
 */

namespace AICliAgents\Handlers;

use AICliAgents\Services\EventActor;
use AICliAgents\Services\StayLoginService;

final class StayLoginHandler
{
    /** @return array<string,mixed>|null */
    public static function handle(mixed $action, mixed $id): ?array
    {
        if (!in_array($action, self::actions(), true)) return null;
        if (!self::personAsks()) return ['status' => 'error', 'reason' => 'person_only', 'message' => 'Only a person can change how long a device stays logged in.'];
        return match ($action) {
            'stay_login_state' => StayLoginService::state(),
            'stay_login_on' => StayLoginService::turnOn(($_GET['renew'] ?? '') === '1'),
            'stay_login_off' => StayLoginService::turnOff(),
            'stay_login_end' => StayLoginService::end(is_string($_GET['device'] ?? null) ? $_GET['device'] : ''),
            default => null,
        };
    }

    private static function personAsks(): bool
    {
        try {
            return (string)(EventActor::current()['type'] ?? '') === 'human';
        } catch (\Throwable $e) {
            return false;
        }
    }

    /** @return list<string> */
    public static function actions(): array
    {
        return ['stay_login_state', 'stay_login_on', 'stay_login_off', 'stay_login_end'];
    }
}
