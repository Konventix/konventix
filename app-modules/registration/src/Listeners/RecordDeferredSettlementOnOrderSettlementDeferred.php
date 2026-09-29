<?php

declare(strict_types=1);

namespace Konventix\Registration\Listeners;

use Konventix\Commerce\Events\OrderSettlementDeferred;
use Konventix\Registration\Actions\RecordDeferredSettlementForRegistration;

/**
 * ADR-0071 point 3 for a direct registration order. A cart order's
 * registrations arrive through `OrderLineSettlementDeferred` instead, the
 * same partition `RecordPaymentOnOrderPaid` / `RecordPaymentOnOrderLineSettled`
 * make. Core module (never gated).
 */
final class RecordDeferredSettlementOnOrderSettlementDeferred
{
    private const string SETTLES_REGISTRATION = 'registration';

    public function __construct(
        private readonly RecordDeferredSettlementForRegistration $action,
    ) {}

    public function handle(OrderSettlementDeferred $event): void
    {
        if ($event->settlesType !== self::SETTLES_REGISTRATION) {
            return;
        }

        $this->action->handle(
            registrationId: $event->settlesId,
            brandId: $event->brandId,
            provider: $event->provider,
        );
    }
}
