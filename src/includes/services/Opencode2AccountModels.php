<?php
/**
 * <module_context>
 *     <name>Opencode2AccountModels</name>
 *     <description>The models that the accounts of a person can use in OpenCode 2, from the server of the workspace (docs/specs/WEB_CHAT_MODEL_ACCOUNTS.md, #1547).
 *     GET /api/model lists each usable model with its account (providerID), its price and its effort levels; GET /api/provider names the accounts.</description>
 *     <dependencies>Opencode2ServerClient.</dependencies>
 *     <constraints>Read only. The rows of the server hold keys in `settings` and `headers`: only the id, the name, the price and the levels leave this class.</constraints>
 * </module_context>
 */

namespace AICliAgents\Services;

final class Opencode2AccountModels
{
    /** The own accounts of OpenCode come first, in this order, with the words that a person knows. */
    private const ACCOUNTS = ['opencode-go' => 'OpenCode Go', 'opencode' => 'OpenCode console account'];

    /**
     * @param array{port:int,password:string} $server
     * @return ?list<array{id:string,label:string,efforts:list<string>,account:string,free:bool}> null when the server gives no usable answer
     */
    public static function read(array $server, string $folder): ?array
    {
        $where = $folder === '' ? '' : '?location%5Bdirectory%5D=' . rawurlencode($folder);
        $rows = self::data(Opencode2ServerClient::get($server, '/api/model' . $where));
        if ($rows === null) return null;
        $names = [];
        foreach (self::data(Opencode2ServerClient::get($server, '/api/provider' . $where)) ?? [] as $p) {
            if (is_array($p) && is_string($p['id'] ?? null) && is_string($p['name'] ?? null)) $names[$p['id']] = self::plain($p['name'], 60);
        }
        $out = [];
        foreach ($rows as $m) {
            if (!is_array($m) || !is_string($m['id'] ?? null) || !is_string($m['providerID'] ?? null) || $m['id'] === '' || $m['providerID'] === '') continue;
            // A model that the account has switched off, or that is not active any more.
            if (($m['enabled'] ?? true) === false || !in_array($m['status'] ?? 'active', ['active', 'beta', 'alpha'], true)) continue;
            $id = $m['providerID'] . '/' . $m['id'];
            if (preg_match('#^[A-Za-z0-9_.-]{1,60}/[^\x00-\x20\x7F"\'<>\\\\]{1,160}$#D', $id) !== 1) continue;
            $account = self::ACCOUNTS[$m['providerID']] ?? ($names[$m['providerID']] ?? self::plain($m['providerID'], 60));
            $efforts = [];
            foreach (is_array($m['variants'] ?? null) ? $m['variants'] : [] as $v) {
                $level = is_array($v) ? ($v['id'] ?? '') : '';
                if (is_string($level) && preg_match('/^[a-z][a-z0-9_-]{0,19}$/D', $level) === 1) $efforts[] = $level;
            }
            $price = is_array($m['cost'] ?? null) ? ($m['cost'][0] ?? $m['cost']) : [];
            $free = is_array($price) && is_numeric($price['input'] ?? null) && is_numeric($price['output'] ?? null) && (float)$price['input'] === 0.0 && (float)$price['output'] === 0.0;
            $name = self::plain(is_string($m['name'] ?? null) ? $m['name'] : '', 100);
            $out[] = ['id' => $id, 'label' => $name !== '' ? $name : $m['id'], 'efforts' => array_values(array_unique($efforts)), 'account' => $account, 'free' => $free];
        }
        $rank = array_flip(array_values(self::ACCOUNTS));
        usort($out, static fn(array $a, array $b): int => [$rank[$a['account']] ?? 9, mb_strtolower($a['account']), mb_strtolower($a['label'])] <=> [$rank[$b['account']] ?? 9, mb_strtolower($b['account']), mb_strtolower($b['label'])]);
        return $out;
    }

    /** @param ?array<string,mixed> $answer @return ?array<mixed> */
    private static function data(?array $answer): ?array
    {
        if ($answer === null || ($answer['status'] ?? 0) !== 200 || !is_array($answer['json'] ?? null)) return null;
        return is_array($answer['json']['data'] ?? null) ? $answer['json']['data'] : null;
    }

    private static function plain(string $text, int $max): string
    {
        return mb_substr(trim((string)preg_replace('/[\p{C}<>]+/u', ' ', $text)), 0, $max);
    }
}
