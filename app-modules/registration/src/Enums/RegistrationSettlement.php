<?php

declare(strict_types=1);

namespace Konventix\Registration\Enums;

use Konventix\Platform\Pricing\PaymentMethodKeys;

/**
 * How a `RegistrationType`'s registrations are settled (ADR-0005, SPEC.md
 * "Owns" — `RegistrationType`).
 *
 * `Free` never touches Commerce at all (ADR-0026): no order, no order lines,
 * no events. `Instant` and `Invoice` emit `RegistrationSettlementRequested`
 * (see `requestsSettlement()`); `External` records that money moves entirely
 * outside the platform, so it produces no Commerce order either.
 */
enum RegistrationSettlement: string
{
    case Free = 'free';
    case Instant = 'instant';
    case Invoice = 'invoice';
    case External = 'external';

    /**
     * Whether registrations of this settlement emit
     * `RegistrationSettlementRequested` so Commerce creates an order.
     * `Free` never does (ADR-0026). `External` doesn't either: money moves
     * outside the platform entirely — door payment, when it comes, is a
     * Commerce point of sale (ADR-0018), not this settlement axis.
     */
    public function requestsSettlement(): bool
    {
        return match ($this) {
            self::Instant, self::Invoice => true,
            self::Free, self::External => false,
        };
    }

    /**
     * A type's payment methods under this settlement (ADR-0091 points 1
     * and 2), deduplicated and in `PaymentMethodKeys::ALL` order.
     *
     * A settlement nobody pays through the platform allows none. An empty
     * list under `invoice` is "invoice only": that is what an `invoice` type
     * meant before the list existed, and what every caller that does not
     * send a list still means by it. Every other empty list stays empty —
     * every account the brand offers, and not invoice.
     *
     * @param  array<int, string>  $methods
     * @return list<string>
     */
    public function paymentMethodsOf(array $methods): array
    {
        if (! $this->requestsSettlement()) {
            return [];
        }

        $methods = PaymentMethodKeys::ordered($methods);

        if ($methods === [] && $this === self::Invoice) {
            return [PaymentMethodKeys::INVOICE];
        }

        return $methods;
    }
}
