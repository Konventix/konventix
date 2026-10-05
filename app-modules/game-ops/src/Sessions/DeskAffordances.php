<?php

declare(strict_types=1);

namespace Konventix\GameOps\Sessions;

use Konventix\GameOps\Enums\FailureReason;
use Konventix\GameOps\Enums\MatchSessionState;
use Konventix\GameOps\Models\Deployment;
use Konventix\GameOps\Models\MatchSession;

/**
 * Which desk buttons a session's state allows (spec §6, §11). The Actions
 * guard their own transitions and stay the authority; this is what the page
 * offers and what the controller checks first, so a stale button answers
 * with a toast instead of an exception. Capability is the dispatcher's
 * question, asked separately (`$dispatcher->can()`).
 */
final class DeskAffordances
{
    /**
     * @return array{start: bool, retry: bool, manualServer: bool, configureAnyway: bool, release: bool, abandon: bool}
     */
    public static function for(MatchSession $session, ?Deployment $current): array
    {
        $state = $session->state;

        return [
            'start' => $state === MatchSessionState::Waiting,
            'retry' => $state === MatchSessionState::Failed,
            'manualServer' => in_array($state, [MatchSessionState::Waiting, MatchSessionState::Provisioning, MatchSessionState::Failed], true),
            'configureAnyway' => $state === MatchSessionState::Failed
                && $session->failure_reason === FailureReason::MissingGameAccounts,
            'release' => $current !== null && $current->state->holdsServer(),
            'abandon' => ! $state->isTerminal(),
        ];
    }
}
