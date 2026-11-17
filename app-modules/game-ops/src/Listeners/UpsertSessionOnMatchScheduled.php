<?php

declare(strict_types=1);

namespace Konventix\GameOps\Listeners;

use Konventix\Competition\Events\MatchScheduled;
use Konventix\GameOps\Actions\RetractMatchSession;
use Konventix\GameOps\Actions\UpsertMatchSession;
use Konventix\GameOps\Providers\GameOpsServiceProvider;
use Konventix\GameOps\Sessions\SessionSnapshot;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Modules\Concerns\ShortCircuitsInactiveModule;

/**
 * The trigger of the whole flow (spec §6.1). Gated on the event's own brand
 * (ADR-0003): an ungated listener here would lease real servers for a brand
 * that never switched GameOps on. Scoped bindings are resolved in `handle()`
 * (Octane, `.ai/rules/listeners.md`).
 */
final class UpsertSessionOnMatchScheduled
{
    use ShortCircuitsInactiveModule;

    public function handle(MatchScheduled $event): void
    {
        if (! $this->moduleActiveForBrand($event->brandId)) {
            return;
        }

        $snapshot = SessionSnapshot::ofMatchScheduled($event);
        $system = app(ActionDispatcher::class)->as(Actor::system('game-ops:match-scheduled'));

        // The match no longer names a game and mode (the discipline left its
        // game): an open session of an earlier announcement gives up (C1, #784).
        if ($snapshot === null) {
            $system->dispatch(RetractMatchSession::class, $event->brandId, $event->matchId, RetractMatchSession::NO_GAME);

            return;
        }

        $system->dispatch(UpsertMatchSession::class, $snapshot);
    }

    protected function moduleName(): string
    {
        return GameOpsServiceProvider::moduleName();
    }
}
