<?php

declare(strict_types=1);

namespace Konventix\Resources\Listeners;

use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Modules\Concerns\ShortCircuitsInactiveModule;
use Konventix\Registration\Events\RegistrationConfirmed;
use Konventix\Resources\Actions\ConfirmRowClaim;
use Konventix\Resources\Actions\CreateSeatClaims;
use Konventix\Resources\Actions\FulfilResourceClaims;

/**
 * Materializes a confirmed registration's grants (seating design §7.2):
 * `resource_claim` grants become first-fit bookings, `seating` grants
 * become unplaced seat claims. Admission grants are Admission's business.
 *
 * Gated on the payload's brand rather than the ambient one: a paid type
 * confirms from Commerce's webhook, which runs without a brand in context.
 * A brand without Resources still registers people correctly — their claims
 * simply stay unfulfilled, and their seat claims are never created.
 */
final class FulfilClaimsOnRegistrationConfirmed
{
    use ShortCircuitsInactiveModule;

    private const string ACTOR = 'resources:claim-fulfilment';

    protected function moduleName(): string
    {
        return 'resources';
    }

    public function handle(RegistrationConfirmed $event): void
    {
        if (! $this->moduleActiveForBrand($event->brandId)) {
            return;
        }

        $system = app(ActionDispatcher::class)->as(Actor::system(self::ACTOR));

        $system->dispatch(
            FulfilResourceClaims::class,
            registrationId: $event->registrationId,
            eventId: $event->eventId,
            brandId: $event->brandId,
            grants: $event->grants,
        );

        // A row ticket's row (ADR-0090, design §6.4): held since the
        // checkout, confirmed now — or taken again if its clock ran out.
        // Before CreateSeatClaims, which leaves a row grant to it.
        $system->dispatch(
            ConfirmRowClaim::class,
            registrationId: $event->registrationId,
            eventId: $event->eventId,
            brandId: $event->brandId,
            registrantUserId: $event->registrantUserId,
            grants: $event->grants,
        );

        $system->dispatch(
            CreateSeatClaims::class,
            registrationId: $event->registrationId,
            eventId: $event->eventId,
            brandId: $event->brandId,
            registrantUserId: $event->registrantUserId,
            grants: $event->grants,
        );
    }
}
