<?php

declare(strict_types=1);

namespace Konventix\Registration\Listeners;

use Konventix\Commerce\Events\OrderLineSettlementDeferred;
use Konventix\Registration\Actions\RecordDeferredSettlementForRegistration;

/**
 * ADR-0071 point 3 for a cart order's registration line. A `product` line is
 * Commerce's own business. Core module (never gated).
 */
final class RecordDeferredSettlementOnOrderLineSettlementDeferred
{
    private const string KIND_REGISTRATION = 'registration';

    public function __construct(
        private readonly RecordDeferredSettlementForRegistration $action,
    ) {}

    public function handle(OrderLineSettlementDeferred $event): void
    {
        if ($event->kind !== self::KIND_REGISTRATION) {
            return;
        }

        $this->action->handle(
            registrationId: $event->refId,
            brandId: $event->brandId,
            provider: $event->provider,
        );
    }
}
