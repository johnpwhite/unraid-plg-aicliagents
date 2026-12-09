<?php
/**
 * <module_context>
 *     <name>HistoryCarryRegistry</name>
 *     <description>The carry decision for EVERY registered agent, next to HistoryStoreService::stores()
 *     (docs/specs/WORKSPACE_MOVE_BETWEEN_SERVERS.md, "Chat history"). all() returns one HistoryCarry
 *     adapter for each agent id. The guard test HistoryCarryRegistryTest fails when a new agent in
 *     AgentRegistry::getDefaultAgents() has no entry. precheckEntry() and compare() give the move
 *     pre-check (phase 1) the line for the dialog: carried, carried but needs the same version, or not
 *     carried.</description>
 *     <dependencies>HistoryCarry adapters</dependencies>
 *     <constraints>Pure. No file access. Add an agent here in the same commit that registers it.</constraints>
 * </module_context>
 */

namespace AICliAgents\Services;

final class HistoryCarryRegistry {
    private const UNVERIFIED = 'layout not verified on a real install';
    private const TRANSFER_UNVERIFIED = 'history transfer has not been verified';

    /** @return array<string,HistoryCarry> agent id => adapter */
    public static function all(): array {
        $list = [
            new HistoryCarryClaude(),
            new HistoryCarryCodex(),
            new HistoryCarryOpencode2(),
            new HistoryCarryKilo(),
            new HistoryCarryOpencode(),
            new HistoryCarryAntigravity(),
            new HistoryCarryUnverified('gemini-cli', 'partial', 'Not carried: ' . self::UNVERIFIED . ' (Gemini CLI).'),
            new HistoryCarryUnverified('pi-coder', 'partial', 'Not carried: ' . self::UNVERIFIED . ' (Pi Coder).'),
            new HistoryCarryUnverified('qwen-code', 'partial', 'Not carried: ' . self::UNVERIFIED . ' (Qwen Code).'),
            new HistoryCarryUnverified('grok-build', 'partial', 'Not carried: ' . self::UNVERIFIED . ' (Grok Build).'),
            new HistoryCarryUnverified('kimi-code', 'partial', 'Not carried: ' . self::UNVERIFIED . ' (Kimi Code).'),
            new HistoryCarryUnverified('muse-code', 'partial', 'Not carried: ' . self::UNVERIFIED . ' (Muse Code).'),
            new HistoryCarryUnverified('gh-copilot', 'partial', 'Not carried: ' . self::UNVERIFIED . ' (GitHub Copilot CLI).'),
            new HistoryCarryUnverified('goose', 'partial', 'Not carried: ' . self::UNVERIFIED . ' (Goose).'),
            new HistoryCarryUnverified('factory-cli', 'none', 'Not carried: ' . self::TRANSFER_UNVERIFIED . ' (Factory Droid).'),
            new HistoryCarryUnverified('nanocoder', 'none', 'Not carried: ' . self::TRANSFER_UNVERIFIED . ' (NanoCoder).'),
        ];
        $out = [];
        foreach ($list as $a) $out[$a->agentId()] = $a;
        return $out;
    }

    public static function forAgent(string $agentId): ?HistoryCarry {
        return self::all()[$agentId] ?? null;
    }

    /** @return array<string,array{carry:string,reason:string,needs_same_version:bool,moves_data:bool}> */
    public static function decisions(): array {
        $out = [];
        foreach (self::all() as $id => $a) $out[$id] = $a->decision();
        return $out;
    }

    /**
     * One pre-check entry for a moved workspace (phase 1, source side).
     *
     * @return array{agent_id:string,carry:string,reason:string,needs_same_version:bool,moves_data:bool,source_version:?string}
     */
    public static function precheckEntry(string $agentId, ?string $sourceVersion): array {
        $a = self::forAgent($agentId);
        $d = $a !== null ? $a->decision()
            : ['carry' => 'none', 'reason' => 'Not carried: the agent has no chat-history decision.', 'needs_same_version' => false, 'moves_data' => false];
        return ['agent_id' => $agentId] + $d + ['source_version' => $sourceVersion !== '' ? $sourceVersion : null];
    }

    /**
     * Phase 1, target side: what the dialog says for one entry.
     * state: carried | needs_version | not_carried.
     *
     * @param array<string,mixed> $entry a precheckEntry() result
     * @return array{state:string,reason:string}
     */
    public static function compare(array $entry, ?string $targetVersion): array {
        if (empty($entry['moves_data'])) return ['state' => 'not_carried', 'reason' => (string)($entry['reason'] ?? '')];
        if (!empty($entry['needs_same_version'])) {
            $src = (string)($entry['source_version'] ?? '');
            $dst = (string)($targetVersion ?? '');
            if ($src === '' || $dst === '' || $src !== $dst) {
                return ['state' => 'needs_version', 'reason' => 'carried, needs the same agent version (target has ' . ($dst !== '' ? $dst : 'none') . ', this server has ' . ($src !== '' ? $src : 'unknown') . ')'];
            }
        }
        return ['state' => 'carried', 'reason' => (string)($entry['reason'] ?? '')];
    }
}
