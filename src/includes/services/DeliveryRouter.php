<?php
declare(strict_types=1);

namespace AICliAgents\Services;

/**
 * #1115 slice 1 (next-gen F2): the one place that decides how a Relay notice reaches a workspace, and the names of an
 * attempt's outcome. No behaviour change: today every kind resolves to the paste-notice path or to inbox-only exactly
 * as the old checks did. Later slices add native adapters (Codex app-server queue, OpenCode server queue) behind the
 * same decision; until a kind has an implemented adapter, the router fails closed to the paste path.
 *
 * Spec: docs/architecture/next-gen/ADAPTER_INTERFACE_DESIGN.md section 5; MESSAGE_DELIVERY_ARCHITECTURE.md.
 */
final class DeliveryRouter
{
    public const KIND_PASTE = 'paste-notice';
    public const KIND_INBOX = 'inbox-only';

    /** Delivery kinds that have an adapter in this build. A plan that names another kind gets the paste path. */
    private const IMPLEMENTED = [self::KIND_PASTE];

    /** @var array{mode:string,direct_delivery:bool}|null test seam for the Relay rules */
    public static ?array $rulesForTests = null;

    /**
     * How a notice on `$path` (`direct` or `actor`) reaches the workspace.
     * - An agent whose Relay mode is not "paste" reads its own inbox: inbox-only.
     * - A direct message to a workspace whose "direct delivery" switch is off: inbox-only.
     * - Otherwise the kind in the workspace's integration plan, when it has an adapter; else paste-notice.
     * Today the topic-owner notice does not look at the "direct delivery" switch (kept as it is; see the issue that
     * asks whether it should).
     */
    public static function kindFor(string $agentId, string $sessionId, string $path): string
    {
        $mode = self::$rulesForTests['mode'] ?? AgentRelayService::deliveryMode($agentId);
        if ($mode !== 'paste') return self::KIND_INBOX;
        if ($path === 'direct') {
            $direct = self::$rulesForTests !== null
                ? (bool)self::$rulesForTests['direct_delivery']
                : AgentRelayService::shouldPasteTo($agentId, $sessionId);
            if (!$direct) return self::KIND_INBOX;
        }
        $planned = (string)(IntegrationResolver::recordedPlan($sessionId)['delivery'] ?? self::KIND_PASTE);
        return in_array($planned, self::IMPLEMENTED, true) ? $planned : self::KIND_PASTE;
    }

    /**
     * The outcome of one attempt, in the design's terms: ACCEPTED (a native queue acknowledged it), SUBMITTED (typed and
     * sent), DEFERRED (not typed now, or typed without Enter: it stays queued), FAILED, UNKNOWN (typed, no evidence).
     * @param array<string,mixed> $res the result of the paste path or of a future native adapter
     */
    public static function outcomeOf(array $res): string
    {
        $status = (string)($res['status'] ?? '');
        if ($status === 'accepted') return 'ACCEPTED';
        if ($status === 'deferred') return 'DEFERRED';
        if ($status === 'ok') {
            if (($res['confirmed'] ?? null) === true) return 'SUBMITTED';
            if (($res['confirmed'] ?? null) === false) return 'DEFERRED';
            return 'UNKNOWN';
        }
        return 'FAILED';
    }
}
