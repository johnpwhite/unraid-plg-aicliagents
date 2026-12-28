<?php
/**
 * <module_context>
 *     <name>RelayMessageText</name>
 *     <description>The text of a waiting direct message inside the Relay notice (docs/specs/RELAY_MESSAGE_TEXT.md, #1570). The receiver then
 *     needs no extra step to read its inbox. The frame of the notice stays: the tag, the name of the sender and the rules about the content.
 *     The message stays in the inbox and is marked as read when the notice reached the agent.</description>
 *     <dependencies>AgentRelayService (the saved message, the read mark), RelayNoticeWording (tag and rules), WorkspaceOverrides (the setting),
 *     RelayPeerStore (is a linked server still linked), AtomicWriteService.</dependencies>
 *     <constraints>Only a person switches it on. Never the text of a remote client (a phone app) or of a server that is no longer linked. The text
 *     of the sender cannot end its own frame: the quote marks of the frame are taken out of it. One line, no control characters. Any doubt
 *     gives null, and the short notice goes out as before.</constraints>
 * </module_context>
 */

declare(strict_types=1);

namespace AICliAgents\Services;

final class RelayMessageText
{
    /** More waiting messages, or more text, than this: the short notice, and the agent reads its inbox. */
    public const MAX_MESSAGES = 5;
    public const MAX_BYTES = 6144;
    private const OPEN = '«';
    private const CLOSE = '»';

    /** Test seam: the folder of the small state files. Null means the Relay folder. */
    public static ?string $dir = null;

    /**
     * The notice with the text of the messages, or null when the short notice must go out.
     *
     * @param list<array<string,mixed>> $entries waiting senders: id, name, count, messages (message id => thread id)
     * @param callable(string,string):string $label the name of a sender for the notice
     * @return array{text:string,messages:array<string,string>}|null
     */
    public static function notice(string $sessionId, array $entries, string $dmMode, callable $label): ?array
    {
        try {
            if ($entries === [] || !self::enabled($sessionId)) return null;
            $found = [];
            foreach ($entries as $entry) {
                $sender = (string)($entry['id'] ?? '');
                $messages = is_array($entry['messages'] ?? null) ? $entry['messages'] : [];
                if (!self::ownServer($sender) || $messages === [] || (int)($entry['count'] ?? 1) > count($messages)) return null;
                foreach ($messages as $id => $thread) {
                    $m = AgentRelayService::directMessageRecord((string)$thread, (string)$id);
                    if (!is_array($m) || (string)($m['recipient_session'] ?? '') !== $sessionId || (string)($m['sender_session'] ?? '') !== $sender) return null;
                    $text = self::clean((string)($m['summary'] ?? ''));
                    if ($text === '') return null;
                    $found[] = ['id' => (string)$id, 'thread' => (string)$thread, 'sender' => $sender, 'name' => $label($sender, (string)($entry['name'] ?? '')),
                        'text' => $text, 'at' => (string)($m['created_at'] ?? '')];
                }
            }
            if (count($found) > self::MAX_MESSAGES || array_sum(array_map(static fn(array $f): int => strlen($f['text']), $found)) > self::MAX_BYTES) return null;
            usort($found, static fn(array $a, array $b): int => strcmp($a['at'], $b['at']));
            $parts = [];
            foreach ($found as $n => $f) {
                $parts[] = (count($found) > 1 ? 'Message ' . ($n + 1) . ' of ' . count($found) . ' from ' : 'A message from ') . $f['name'] . ': '
                    . self::OPEN . $f['text'] . self::CLOSE . ($f['sender'] === AgentRelayService::PLUGIN_SENDER ? '' : ' (to answer: thread ' . $f['thread'] . ', workspace ' . $f['sender'] . ')');
            }
            $rules = $dmMode === 'data' ? '. ' . RelayNoticeWording::SHORT_ENDING : RelayNoticeWording::customEnding(RelayNoticeWording::DEFAULT_DM_ACT_CUSTOM);
            return ['text' => RelayNoticeWording::MARKER . ' ' . implode('. ', $parts) . $rules, 'messages' => array_column($found, 'thread', 'id')];
        } catch (\Throwable $e) {
            return null;
        }
    }

    public static function enabled(string $sessionId): bool
    {
        $record = SpawnService::findRecord($sessionId);
        return WorkspaceOverrides::relayMessageText(is_array($record) ? $record : []) === 'text';
    }

    /** A workspace of this server or of a server that is linked now, or the plugin itself. */
    private static function ownServer(string $sender): bool
    {
        if (preg_match('/^[A-Za-z0-9_-]{1,128}$/D', $sender) !== 1 || str_starts_with($sender, 'remote_')) return false;
        if (preg_match('/^(peer_[a-f0-9]{12})__/', $sender, $m) !== 1) return true;
        $row = RelayPeerStore::find($m[1]);
        return is_array($row) && !in_array((string)($row['state'] ?? ''), ['unlinked', 'unlinked_by_peer'], true);
    }

    /** One line of plain text that cannot end the frame, hide a part of itself, or name a file with @ for the agent to load. */
    public static function clean(string $text): string
    {
        $text = (string)preg_replace('/\x1b(?:\[[0-?]*[ -\/]*[@-~]|\][^\x07\x1b]*(?:\x07|\x1b\\\\)|.)/s', '', $text);
        $text = (string)preg_replace('/[\x{200B}-\x{200F}\x{2028}-\x{202E}\x{2060}-\x{2069}\x{FEFF}]/u', '', $text);
        $text = (string)preg_replace('/\s*\R\s*/u', ' | ', trim($text));
        $text = (string)preg_replace('/[\x00-\x1F\x7F]+/', ' ', $text);
        $text = strtr($text, [self::OPEN => '"', self::CLOSE => '"', RelayNoticeWording::MARKER => '(Relay)', RelayNoticeWording::FULL_MARKER => '(notice)']);
        return trim((string)preg_replace('/(^|[\s"\'(\[])@(?=\S)/u', '$1(at)', $text));
    }

    /**
     * The messages whose text is in the last notice of this workspace. A notice that still waits in the input box or in the queue of the agent
     * covers only these, and the short notice ([]) covers the whole inbox.
     *
     * @param array<string,string> $messages
     */
    public static function remember(string $sessionId, array $messages): void
    {
        $file = self::file($sessionId);
        if ($file === null) return;
        if ($messages === []) { @unlink($file); return; }
        if (!is_dir(dirname($file))) @mkdir(dirname($file), 0775, true);
        AtomicWriteService::writeJson($file, ['messages' => $messages]);
    }

    /** @return array<string,string> */
    public static function last(string $sessionId): array
    {
        $file = self::file($sessionId);
        $data = $file !== null && is_file($file) ? json_decode((string)@file_get_contents($file), true) : null;
        return is_array($data) && is_array($data['messages'] ?? null) ? array_map('strval', $data['messages']) : [];
    }

    private static function file(string $sessionId): ?string
    {
        if (preg_match('/^[A-Za-z0-9_-]{1,128}$/D', $sessionId) !== 1) return null;
        return (self::$dir ?? AgentRelayService::baseDir() . '/notice-text') . '/' . $sessionId . '.json';
    }
}
