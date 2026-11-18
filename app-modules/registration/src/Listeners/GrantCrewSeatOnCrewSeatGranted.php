<?php

declare(strict_types=1);

namespace Konventix\Registration\Listeners;

use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Registration\Actions\GrantCrewSeat;
use Konventix\Staffing\Events\CrewSeatGranted;

/**
 * Staffing gave a crew member a seat (#803): Registration keeps the free,
 * system-managed registration that carries it (`GrantCrewSeat`).
 * `Konventix\Staffing\Events\CrewSeatGranted` is a sanctioned cross-module
 * import (ADR-0004, the `Events\` sub-namespace); everything past this line
 * sees scalars. Dispatched as `registration:crew-seat` (`.ai/rules/listeners.md`).
 */
final class GrantCrewSeatOnCrewSeatGranted
{
    public function handle(CrewSeatGranted $event): void
    {
        app(ActionDispatcher::class)->as(Actor::system('registration:crew-seat'))->dispatch(
            GrantCrewSeat::class,
            $event->brandId,
            $event->eventId,
            $event->userId,
            $event->resourceTypeId,
            $event->resourceTypeName,
        );
    }
}
