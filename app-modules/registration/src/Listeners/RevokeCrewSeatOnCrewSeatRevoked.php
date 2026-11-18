<?php

declare(strict_types=1);

namespace Konventix\Registration\Listeners;

use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Registration\Actions\RevokeCrewSeat;
use Konventix\Staffing\Events\CrewSeatRevoked;

/**
 * The reverse of {@see GrantCrewSeatOnCrewSeatGranted} (#803): the seat was
 * taken back, or the person left the crew, so the registration that carried it
 * is cancelled and the place is released.
 */
final class RevokeCrewSeatOnCrewSeatRevoked
{
    public function handle(CrewSeatRevoked $event): void
    {
        app(ActionDispatcher::class)->as(Actor::system('registration:crew-seat-revoke'))->dispatch(
            RevokeCrewSeat::class,
            $event->brandId,
            $event->eventId,
            $event->userId,
        );
    }
}
