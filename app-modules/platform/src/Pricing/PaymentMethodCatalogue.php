<?php

declare(strict_types=1);

namespace Konventix\Platform\Pricing;

use Konventix\Platform\Data\PaymentMethodOptionData;

/**
 * The payment methods a brand can put on a ticket type (ADR-0091 point 5,
 * D-REG-32): the connectable providers, with their labels and whether the
 * brand offers each one now, plus invoice.
 *
 * `EndPriceCalculator`'s inversion again: Platform owns the contract,
 * Commerce binds the one implementation (it owns the settlement accounts),
 * and the registration-type editor asks it without reading a Commerce table
 * (ADR-0004). The default, `NoPaymentMethodCatalogue`, lists the keys
 * without labels, so the editor still works if nothing is bound — every
 * method shown as not connected.
 *
 * Read-only and narrowed to the brand it is asked about; the caller is the
 * operator console, which resolves no brand (ADR-0029), so an implementation
 * reads by the given id and escapes its own brand scope.
 */
interface PaymentMethodCatalogue
{
    /**
     * Every key of `PaymentMethodKeys::ALL`, once, in that order.
     *
     * @return list<PaymentMethodOptionData>
     */
    public function forBrand(string $brandId): array;
}
