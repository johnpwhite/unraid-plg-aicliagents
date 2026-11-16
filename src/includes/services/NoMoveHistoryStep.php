<?php
/**
 * <module_context>
 *     <name>NoMoveHistoryStep</name>
 *     <description>The default MoveHistoryStep of slice 2 (#982): carries no chat history and writes nothing. The
 *     workspace arrives with no resume record, so it starts a new conversation. Slice 3 replaces it.</description>
 *     <dependencies>MoveHistoryStep</dependencies>
 *     <constraints>No write of any kind.</constraints>
 * </module_context>
 */

namespace AICliAgents\Services;

final class NoMoveHistoryStep implements MoveHistoryStep {
    public function place(array $ctx): array {
        return ['ok' => true, 'placed' => [], 'note' => 'history_not_carried'];
    }

    public function undo(array $placed): void {}
}
