<?php

declare(strict_types=1);

namespace Konventix\Registration\Listeners;

use Konventix\Commerce\Events\OrderLineSettlementDeferred;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Registration\Actions\RecordDeferredSettlementForRegistration;

/**
 * ADR-0071 point 3 for a cart order's registration line. A `product` line is
 * Commerce's own business. Core module (never gated).
 *
 * Dispatches as `registration:order-deferred` (ADR-0015 step 2 §2.4); the dispatcher is
 * resolved in `handle()` (`.ai/rules/listeners.md`).
 */
final class RecordDeferredSettlementOnOrderLineSettlementDeferred
{
    private const string KIND_REGISTRATION = 'registration';

    public function handle(OrderLineSettlementDeferred $event): void
    {
        if ($event->kind !== self::KIND_REGISTRATION) {
            return;
        }

        app(ActionDispatcher::class)
            ->as(Actor::system('registration:order-deferred'))
            ->dispatch(
                RecordDeferredSettlementForRegistration::class,
                registrationId: $event->refId,
                brandId: $event->brandId,
                provider: $event->provider,
                dueOn: $event->dueOn,
            );
    }
}
