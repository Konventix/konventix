<?php

declare(strict_types=1);

namespace Konventix\GameOps\Listeners;

use Konventix\Competition\Events\MatchFinished;
use Konventix\GameOps\Actions\EndSession;
use Konventix\GameOps\Models\MatchSession;
use Konventix\GameOps\Providers\GameOpsServiceProvider;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Modules\Concerns\ShortCircuitsInactiveModule;

/**
 * `MatchFinished` fires exactly once per play-through (D-CMP-12): the teardown
 * half of ADR-0012's contract. Gated on the event's brand.
 */
final class EndSessionOnMatchFinished
{
    use ShortCircuitsInactiveModule;

    public function handle(MatchFinished $event): void
    {
        if (! $this->moduleActiveForBrand($event->brandId)) {
            return;
        }

        $session = MatchSession::withoutBrandScope()->where('competition_match_id', $event->matchId)->first();

        if ($session === null) {
            return;
        }

        app(ActionDispatcher::class)->as(Actor::system('game-ops:match-finished'))->dispatch(EndSession::class, $session);
    }

    protected function moduleName(): string
    {
        return GameOpsServiceProvider::moduleName();
    }
}
