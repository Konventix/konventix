<?php

declare(strict_types=1);

namespace Konventix\GameOps\Sessions;

use Konventix\GameOps\Enums\MatchSessionState;
use Konventix\GameOps\Models\MatchSession;

/**
 * The one place a session's state changes (spec §4.4): LanCore declared
 * allowed transitions and never enforced them. Callers hold the session row
 * under `lockForUpdate()` and save afterwards; neither method saves.
 */
final class SessionTransitions
{
    public static function move(MatchSession $session, MatchSessionState $to): void
    {
        if (! $session->state->canTransitionTo($to)) {
            throw IllegalSessionTransition::between($session->state, $to);
        }

        $session->state = $to;
    }

    /**
     * A terminal session announced again (void-and-replay, spec §9.3): the
     * next attempt starts from a clean slate, with a new webhook token issued
     * when it is configured.
     */
    public static function reopen(MatchSession $session): void
    {
        if (! $session->state->isTerminal()) {
            throw IllegalSessionTransition::between($session->state, MatchSessionState::Waiting);
        }

        $session->forceFill([
            'state' => MatchSessionState::Waiting,
            'attempt' => $session->attempt + 1,
            'allocation_failures' => 0,
            'handler_match_id' => null,
            'webhook_token_hash' => null,
            'failure_reason' => null,
            'failure_detail' => null,
            'allow_missing_accounts' => false,
            'handler_misses' => 0,
            'last_handler_seen_at' => null,
            'unhealthy_since' => null,
            'live_at' => null,
            'ended_at' => null,
            'failed_at' => null,
            'result' => null,
        ]);
    }
}
