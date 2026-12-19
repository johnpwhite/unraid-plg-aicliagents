<?php
/**
 * <module_context>
 *     <name>ScreenChatChannel</name>
 *     <description>The ChatChannel of every agent that has no structured source (docs/specs/WEB_CHAT_VIEW.md, "Stop" and "Channel per
 *     agent", Forgejo #1405). Stop presses one Escape through the guarded terminal path, and only while the agent works: the gate says agent-busy (OpenCode 2), or the screen shows the hint "esc to interrupt" (Claude Code, Codex; the gate reads those as ready during a turn). The pane must also be
 *     not waiting for an answer. Send stays the guarded paste of the queue. The model is read from the terminal screen and is read only.
 *     There is no event source for the activity.</description>
 *     <dependencies>TmuxService (paneAcceptsInput, sendKey, capturePaneTail, plainPaneText), WorkspaceScreenService (detectModel, mask).</dependencies>
 *     <constraints>The only key is Escape, at most twice, and a second one only after the screen shows "esc again". Never a control key. Never changes
 *     the key allow-list of TmuxService. A question, a menu, a permission prompt, a capture failure or a stopped pane gets no key. Tests inject
 *     the four callables, so no pane, no tmux and no sleep is real.</constraints>
 * </module_context>
 */

namespace AICliAgents\Services;

use Closure;

final class ScreenChatChannel implements ChatChannel
{
    /** Seconds between a key and the next read of the screen. */
    private const SETTLE_SECONDS = 1.5;

    /** Readiness reasons that mean "no running turn here": nothing to stop, and not a question. */
    private const NOT_RUNNING_REASONS = [
        'no-session', 'no-live-agent', 'invalid-id', 'pane-blank', 'idle', 'box-idle', 'box-typing', 'box-typed-input', 'typed-input',
        'unknown-idle-shape', 'idle-history-above', 'idle-unprofiled-stable', 'gate-ready', 'ready',
    ];

    /** @var Closure(string,string):array<string,mixed> */
    private Closure $readiness;
    /** @var Closure(string,string,string):array<string,mixed> */
    private Closure $sendKey;
    /** @var Closure(string,string):string */
    private Closure $capture;
    /** @var Closure(float):void */
    private Closure $sleep;

    public function __construct(?callable $readiness = null, ?callable $sendKey = null, ?callable $capture = null, ?callable $sleep = null)
    {
        $this->readiness = $readiness !== null
            ? Closure::fromCallable($readiness)
            : static fn(string $agent, string $workspace): array => TmuxService::paneAcceptsInput($agent, $workspace);
        $this->sendKey = $sendKey !== null
            ? Closure::fromCallable($sendKey)
            : static fn(string $agent, string $workspace, string $key): array => TmuxService::sendKey($agent, $workspace, $key);
        $this->capture = $capture !== null
            ? Closure::fromCallable($capture)
            : static function (string $agent, string $workspace): string {
                $raw = TmuxService::capturePaneTail($agent, $workspace, 40);
                return $raw === null ? '' : TmuxService::plainPaneText($raw, $agent);
            };
        $this->sleep = $sleep !== null
            ? Closure::fromCallable($sleep)
            : static function (float $seconds): void { usleep((int)round($seconds * 1000000)); };
    }

    public function stop(array $binding): array
    {
        $agent = (string)($binding['agent'] ?? '');
        $workspace = (string)($binding['workspaceId'] ?? '');
        if ($agent === '' || $workspace === '') return self::answer('unavailable');

        $now = $this->read($agent, $workspace);
        if ($now['busy'] !== true) return self::answer($now['result']);

        if (!$this->press($agent, $workspace)) return self::answer('unavailable');
        ($this->sleep)(self::SETTLE_SECONDS);
        $again = $this->read($agent, $workspace);
        if ($again['busy'] !== true) return self::answer('stopped');

        // One more Escape only when the screen itself asks for it ("esc again to interrupt").
        $screen = (string)($this->capture)($agent, $workspace);
        // Only "esc again to interrupt" asks for a second key. Codex also shows "Esc again to edit previous message": that is not a stop.
        if (preg_match('/\besc(?:ape)?\s+again\s+to\s+interrupt\b/i', $screen) !== 1) return self::answer('sent');
        if (!$this->press($agent, $workspace)) return self::answer('sent');
        ($this->sleep)(self::SETTLE_SECONDS);
        $last = $this->read($agent, $workspace);
        return self::answer($last['busy'] === true ? 'sent' : 'stopped');
    }

    public function deliver(array $binding, array $item): array
    {
        return ['supported' => false];
    }

    public function modelState(array $binding): array
    {
        $agent = (string)($binding['agent'] ?? '');
        $workspace = (string)($binding['workspaceId'] ?? '');
        $current = null;
        if ($agent !== '' && $workspace !== '') {
            try {
                $screen = (string)($this->capture)($agent, $workspace);
                $lines = preg_split('/\R/', $screen) ?: [];
                $model = WorkspaceScreenService::detectModel($lines)['model'] ?? null;
                if (is_string($model) && $model !== '') {
                    $label = substr(WorkspaceScreenService::mask($model), 0, 80);
                    $current = ['model' => $label, 'label' => $label, 'effort' => null, 'source' => 'screen'];
                }
            } catch (\Throwable $e) {
                $current = null;
            }
        }
        return ['current' => $current, 'choices' => [], 'canChange' => false, 'reason' => 'Change the model in the terminal.'];
    }

    public function setModel(array $binding, string $model, string $effort): array
    {
        return ['result' => 'refused', 'message' => 'Change the model in the terminal.'];
    }

    public function activity(array $binding): ?array
    {
        return null;
    }

    /**
     * One Escape. True when the key went in.
     *
     * @phpstan-impure Each call sends a key to the live pane, and the answer can differ between two calls.
     */
    private function press(string $agent, string $workspace): bool
    {
        try {
            $r = ($this->sendKey)($agent, $workspace, 'Escape');
        } catch (\Throwable $e) {
            return false;
        }
        return is_array($r) && ($r['status'] ?? '') === 'ok';
    }

    /** @return array{busy:bool,result:string} busy when the gate says agent-busy, or when the screen shows a running turn. */
    private function read(string $agent, string $workspace): array
    {
        try {
            $r = ($this->readiness)($agent, $workspace);
        } catch (\Throwable $e) {
            return ['busy' => false, 'result' => 'unavailable'];
        }
        if (!is_array($r)) return ['busy' => false, 'result' => 'unavailable'];
        if (($r['ready'] ?? false) === true) return ['busy' => $this->screenShowsATurn($agent, $workspace), 'result' => 'not_running'];
        $reason = (string)($r['reason'] ?? '');
        if ($reason === 'agent-busy') return ['busy' => true, 'result' => 'sent'];
        if ($reason === 'capture-failed' || $reason === '') return ['busy' => false, 'result' => 'unavailable'];
        if (in_array($reason, self::NOT_RUNNING_REASONS, true)) {
            // Claude Code and Codex read as ready during a turn, because the hint "esc to interrupt" is not a blocking rule of the input
            // gate (PaneInputRules). So the screen itself says whether a turn runs: the busy patterns of the transient-error rules.
            return ['busy' => $this->screenShowsATurn($agent, $workspace), 'result' => 'not_running'];
        }
        // Any other reason is a block rule: a question, a menu, a permission prompt or a pager. Stop does not answer those.
        return ['busy' => false, 'result' => 'waiting'];
    }

    /** True when the last rows of the screen show a running turn ("esc to interrupt", a retry, "Working (8s"). */
    private function screenShowsATurn(string $agent, string $workspace): bool
    {
        try {
            $screen = (string)($this->capture)($agent, $workspace);
            return $screen !== '' && (TransientErrorService::analyse($agent, $screen)['busy'] ?? false) === true;
        } catch (\Throwable $e) {
            return false;
        }
    }

    /** @return array{result:string,message:string} */
    private static function answer(string $result): array
    {
        $words = [
            'stopped' => 'Stopped. The agent is ready for a new message.',
            'sent' => 'Stop was sent. The agent is finishing the current step.',
            'not_running' => 'The agent had already finished. Nothing was stopped.',
            'waiting' => 'The agent waits for your answer. Stop does not answer questions. Answer it or open the terminal.',
            'unavailable' => 'The plugin could not reach the agent to stop it. Open the terminal and press Esc.',
        ];
        return ['result' => $result, 'message' => $words[$result] ?? $words['unavailable']];
    }
}
