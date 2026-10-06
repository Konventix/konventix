<?php

declare(strict_types=1);

namespace Konventix\GameOps\Listeners;

use Konventix\Competition\Events\MatchCancelled;
use Konventix\GameOps\Actions\CancelSession;
use Konventix\GameOps\Models\MatchSession;
use Konventix\GameOps\Providers\GameOpsServiceProvider;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Modules\Concerns\ShortCircuitsInactiveModule;

/**
 * Competition retracted an announced match (D-GOP-11: redrawn, side
 * removed, voided, cancelled). The session ends `cancelled` and its server
 * goes back; a later `MatchScheduled` for the same match reopens it.
 */
final class CancelSessionOnMatchCancelled
{
    use ShortCircuitsInactiveModule;

    public function handle(MatchCancelled $event): void
    {
        if (! $this->moduleActiveForBrand($event->brandId)) {
            return;
        }

        $session = MatchSession::withoutBrandScope()->where('competition_match_id', $event->matchId)->first();

        if ($session === null) {
            return;
        }

        app(ActionDispatcher::class)->as(Actor::system('game-ops:match-cancelled'))->dispatch(CancelSession::class, $session);
    }

    protected function moduleName(): string
    {
        return GameOpsServiceProvider::moduleName();
    }
}
