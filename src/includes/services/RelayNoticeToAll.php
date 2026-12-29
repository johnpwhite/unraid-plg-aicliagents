<?php

declare(strict_types=1);

namespace AICliAgents\Services;

/**
 * docs/specs/RELAY_NOTICE_TO_ALL.md (#1578): one call that tells every running main workspace something, on this server and on the
 * linked servers. It is a direct message to each of them, so the delivery, the text in the terminal and the inbox are the same.
 */
final class RelayNoticeToAll
{
    /** One notice of a workspace in this time (seconds). */
    public const INTERVAL = 600;
    public const PREFIX = 'Notice to all workspaces. For information only, no answer is needed. ';
    public const CONFIG_KEY = 'relay_notify_all';

    /** @var callable(string):list<array<string,mixed>>|null Test seam: the contact list. */
    public static $contactsForTests = null;
    /** @var callable(string,string,string):array<string,mixed>|null Test seam: the send of one message. */
    public static $sendForTests = null;
    public static ?int $nowForTests = null;

    /** May this workspace send a notice to all? A sub-agent only when a person allowed exactly this workspace. @param array<string,mixed> $record */
    public static function allowed(array $record, ?array $config = null): bool
    {
        $over = WorkspaceOverrides::relayNotifyAllOverride($record);
        if ($over !== '') return $over === 'on';
        return WorkspaceOverrides::serverRelayNotifyAll($config ?? ConfigService::getConfig()) && !SpawnService::hasParent($record);
    }

    /** @return array<string,mixed> */
    public static function send(string $sender, string $summary): array
    {
        $error = static fn(string $message): array => ['status' => 'error', 'message' => $message];
        $summary = trim($summary);
        $max = AgentRelayService::MAX_SUMMARY - strlen(self::PREFIX);
        if ($summary === '') return $error("Empty notice. Put the whole text in summary (1 to $max bytes).");
        if (strlen($summary) > $max) return $error('The notice is too long: ' . strlen($summary) . " bytes (max $max).");
        $record = SpawnService::findRecord($sender);
        if ($record === null) return $error('Only an open workspace of this server can send a notice to all.');
        if (!self::allowed($record)) {
            return $error(SpawnService::hasParent($record)
                ? 'A sub-agent cannot send a notice to all workspaces. Tell the workspace that started you.'
                : 'A person turned off notices to all for this workspace. Send a direct message to the workspaces that need to know.');
        }
        $wait = self::take($sender);
        if ($wait === null) return $error('The Relay is busy. Try again in a minute.');
        if ($wait > 0) return $error('This workspace sent a notice to all a short time ago. The next one is possible in ' . max(1, (int)ceil($wait / 60)) . ' min. For one workspace, send a direct message.');

        $sent = []; $failed = []; $closed = [];
        foreach (self::recipients($sender) as $row) {
            $name = (string)($row['name'] ?? $row['session_id']);
            if (($row['online'] ?? null) !== true) { $closed[] = $name; continue; }
            $reply = self::$sendForTests !== null
                ? (self::$sendForTests)($sender, (string)$row['session_id'], self::PREFIX . $summary)
                : AgentRelayService::directMessage($sender, (string)$row['session_id'], self::PREFIX . $summary);
            if (AgentRelayService::isAccepted($reply)) $sent[] = $name;
            else $failed[] = ['name' => $name, 'message' => (string)($reply['message'] ?? 'Not sent.')];
        }
        if ($sent === []) {
            self::release($sender);
            return $error($failed === [] ? 'No other workspace is running, so nobody got the notice.' : 'Nobody got the notice. First reason: ' . $failed[0]['message']);
        }
        return ['status' => 'ok', 'sent_to' => $sent, 'failed' => $failed, 'not_running' => $closed,
            'message' => 'The notice is saved for ' . count($sent) . ' workspace' . (count($sent) === 1 ? '' : 's') . '. Do not send it again.'];
    }

    /** Every main workspace that this one can write to: no phone app, no sub-agent, no address that is gone. @return list<array<string,mixed>> */
    private static function recipients(string $sender): array
    {
        $rows = self::$contactsForTests !== null ? (self::$contactsForTests)($sender) : AgentRelayService::agentContacts($sender);
        return array_values(array_filter($rows, static function (array $row): bool {
            $id = (string)($row['session_id'] ?? '');
            if ($id === '' || ($row['agent_id'] ?? '') === 'remote' || ($row['state'] ?? '') === 'gone' || !empty($row['helper'])) return false;
            if (RelayPeerService::isPeerContactId($id)) return true;
            $record = SpawnService::findRecord($id);
            return $record !== null && !SpawnService::hasParent($record);
        }));
    }

    private static function stateFile(string $sender): string
    {
        return AgentRelayService::noticeToAllPath(preg_replace('/[^A-Za-z0-9_-]/', '_', $sender) . '.json');
    }

    private static function now(): int { return self::$nowForTests ?? time(); }

    /** Take the one place of this interval. 0 = taken; else the seconds to wait; null = the lock is busy. */
    private static function take(string $sender): ?int
    {
        return AgentRelayService::lockedForNoticeToAll(static function () use ($sender): int {
            $last = (int)(json_decode((string)@file_get_contents(self::stateFile($sender)), true)['at'] ?? 0);
            $left = $last + self::INTERVAL - self::now();
            if ($last > 0 && $left > 0 && $left <= self::INTERVAL) return $left;
            AtomicWriteService::writeJson(self::stateFile($sender), ['at' => self::now()]);
            return 0;
        });
    }

    private static function release(string $sender): void { @unlink(self::stateFile($sender)); }
}
