<?php

declare(strict_types=1);

namespace Konventix\Resources\Listeners;

use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Modules\Concerns\ShortCircuitsInactiveModule;
use Konventix\Registration\Events\RegistrationAwaitingDeferredSettlement;
use Konventix\Resources\Actions\ConfirmRowClaim;
use Konventix\Resources\Actions\CreateSeatClaims;
use Konventix\Resources\Actions\FulfilResourceClaims;

/**
 * ADR-0071 point 4: a registration awaiting a bank transfer or a payment at
 * the entrance fulfils its claims exactly as a confirmed one does
 * (`FulfilClaimsOnRegistrationConfirmed`) — the one amendment to the
 * 2026-09-10 rule "pick after confirmation". The later
 * `RegistrationConfirmed` finds the claims already there: both Actions are
 * idempotent per `(registration_id, amendment_id)`. Release paths are the
 * existing ones (`RegistrationCancelled`, `RegistrationRejected`).
 *
 * A row ticket's row is confirmed here (ADR-0090 point 4, design §6.5): held
 * since the checkout, it is kept with no clock while the transfer or the door
 * payment is open, and only an operator's cancellation of the unpaid order
 * (`cancelled_unpaid`) releases it — nothing does on a schedule.
 *
 * Gated on the payload's brand, not the ambient one — the deferral may be
 * announced from any host.
 */
final class FulfilClaimsOnRegistrationAwaitingDeferredSettlement
{
    use ShortCircuitsInactiveModule;

    private const string ACTOR = 'resources:claim-fulfilment';

    protected function moduleName(): string
    {
        return 'resources';
    }

    public function handle(RegistrationAwaitingDeferredSettlement $event): void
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
