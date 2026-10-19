<?php

declare(strict_types=1);

namespace Konventix\Resources\Listeners;

use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Registration\Events\RegistrationRejected;
use Konventix\Resources\Actions\ReleaseBookingsForRegistration;
use Konventix\Resources\Actions\ReleaseSeatClaims;
use Konventix\Resources\Enums\BookingState;

/**
 * A reviewer rejected the registration (SPEC.md "Consumes" —
 * `RegistrationRejected`): same release as a cancellation, with its own
 * reason so history and metrics can tell the two apart, and — since this
 * slice — every live seat claim released too. Ungated for the same reason
 * as `ReleaseBookingsOnRegistrationCancelled`. Registered in
 * `ResourcesServiceProvider::registerListeners()`.
 */
final class ReleaseBookingsOnRegistrationRejected
{
    private const string ACTOR = 'resources:registration-release';

    public function handle(RegistrationRejected $event): void
    {
        $system = app(ActionDispatcher::class)->as(Actor::system(self::ACTOR));

        $system->dispatch(
            ReleaseBookingsForRegistration::class,
            registrationId: $event->registrationId,
            to: BookingState::Cancelled,
            reason: ReleaseBookingsForRegistration::REASON_REGISTRATION_REJECTED,
        );

        $system->dispatch(ReleaseSeatClaims::class, $event->registrationId, ReleaseSeatClaims::REASON_REJECTED);
    }
}
