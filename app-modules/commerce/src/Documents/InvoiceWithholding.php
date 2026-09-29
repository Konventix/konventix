<?php

declare(strict_types=1);

namespace Konventix\Commerce\Documents;

use Konventix\Commerce\Models\Order;
use Konventix\Commerce\Tax\GermanVat;

/**
 * Whether a Rechnung may be issued for an order right now, and if not, why
 * — the one rule `IssueInvoiceOnOrderPaid` (ADR-0048) and
 * `IssueInvoiceAtPlacement` (ADR-0071 point 5) share:
 *
 * - a legacy order (#295) never draws a number from the gapless series;
 * - an order with no billing party has no one to address;
 * - above `GermanVat`'s small-amount ceiling (§33 UStDV) §14 Abs. 4 UStG
 *   needs the recipient's postal address (#4), and an issued invoice can
 *   never be corrected in place (ADR-0031), so it waits for
 *   `AddBillingAddressToOrder`.
 */
final class InvoiceWithholding
{
    public const string LEGACY = 'legacy';

    public const string NO_BILLING_PARTY = 'no_billing_party';

    public const string POSTAL_ADDRESS_REQUIRED = 'postal_address_required';

    public function reasonFor(Order $order): ?string
    {
        if ($order->isLegacy()) {
            return self::LEGACY;
        }

        if ($order->billing_party === null) {
            return self::NO_BILLING_PARTY;
        }

        if (GermanVat::requiresBillingAddress((string) $order->total_gross) && ! $order->billing_party->hasPostalAddress()) {
            return self::POSTAL_ADDRESS_REQUIRED;
        }

        return null;
    }
}
