<?php
/**
 * <module_context>
 *     <name>NoHistoryCarry</name>
 *     <description>The default HistoryCarry of slice 2 (#982): carries no chat history and writes nothing. The
 *     workspace arrives with no resume record, so it starts a new conversation. Slice 3 replaces it.</description>
 *     <dependencies>HistoryCarry</dependencies>
 *     <constraints>No write of any kind.</constraints>
 * </module_context>
 */

namespace AICliAgents\Services;

final class NoHistoryCarry implements HistoryCarry {
    public function place(array $ctx): array {
        return ['ok' => true, 'placed' => [], 'note' => 'history_not_carried'];
    }

    public function undo(array $placed): void {}
}
