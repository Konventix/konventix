<?php

declare(strict_types=1);

namespace Konventix\Registration\Listeners;

use Konventix\Commerce\Events\OrderSettlementDeferred;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Registration\Actions\RecordDeferredSettlementForRegistration;

/**
 * ADR-0071 point 3 for a direct registration order. A cart order's
 * registrations arrive through `OrderLineSettlementDeferred` instead, the
 * same partition `RecordPaymentOnOrderPaid` / `RecordPaymentOnOrderLineSettled`
 * make. Core module (never gated).
 *
 * Dispatches as `registration:order-deferred` (ADR-0015 step 2 §2.4); the dispatcher is
 * resolved in `handle()` (`.ai/rules/listeners.md`).
 */
final class RecordDeferredSettlementOnOrderSettlementDeferred
{
    private const string SETTLES_REGISTRATION = 'registration';

    public function handle(OrderSettlementDeferred $event): void
    {
        if ($event->settlesType !== self::SETTLES_REGISTRATION) {
            return;
        }

        app(ActionDispatcher::class)
            ->as(Actor::system('registration:order-deferred'))
            ->dispatch(
                RecordDeferredSettlementForRegistration::class,
                registrationId: $event->settlesId,
                brandId: $event->brandId,
                provider: $event->provider,
                dueOn: $event->dueOn,
            );
    }
}
