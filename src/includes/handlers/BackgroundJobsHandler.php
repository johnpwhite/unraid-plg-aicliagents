<?php
/**
 * <module_context>
 *     <name>BackgroundJobsHandler</name>
 *     <description>POST-only Manager actions for the durable background-job list, bounded log reads, and stop control.</description>
 *     <dependencies>BackgroundJobService</dependencies>
 *     <constraints>The AJAX dispatcher has checked POST and CSRF before this handler runs. Job access checks stay in BackgroundJobService.</constraints>
 * </module_context>
 */

namespace AICliAgents\Handlers;

use AICliAgents\Services\BackgroundJobService;

final class BackgroundJobsHandler
{
    public static function actions(): array
    {
        return ['background_jobs_list', 'background_jobs_read_log', 'background_jobs_stop', 'background_jobs_clear_finished'];
    }

    public static function handle(string $action, string $id): ?array
    {
        switch ($action) {
            case 'background_jobs_list':
                return ['status' => 'ok'] + BackgroundJobService::listForManager([
                    'status' => self::postString('status'), 'limit' => self::postInt('limit', 30),
                    'workspaceId' => self::postString('workspaceId'),
                ]);
            case 'background_jobs_read_log':
                $result = BackgroundJobService::readLogForCaller(self::postString('jobId'), self::postInt('offset', 0), self::postInt('maxBytes', 8192), true,
                    isset($_POST['before']) ? self::postInt('before', -1) : null);
                return isset($result['error']) ? ['status' => 'error', 'message' => (string)$result['error']] : $result;
            case 'background_jobs_stop':
                $result = BackgroundJobService::stopForCaller(self::postString('jobId'), true);
                return isset($result['error']) ? ['status' => 'error', 'message' => (string)$result['error']] : $result;
            case 'background_jobs_clear_finished':
                $result = BackgroundJobService::clearFinishedForWorkspace(self::postString('workspaceId'));
                return isset($result['error']) ? ['status' => 'error', 'message' => (string)$result['error']] : $result;
            default:
                return null;
        }
    }

    private static function postString(string $key): string
    {
        return isset($_POST[$key]) && is_scalar($_POST[$key]) ? trim((string)$_POST[$key]) : '';
    }

    private static function postInt(string $key, int $default): int
    {
        return isset($_POST[$key]) && is_scalar($_POST[$key]) && preg_match('/^-?\d+$/D', (string)$_POST[$key]) === 1 ? (int)$_POST[$key] : $default;
    }
}
