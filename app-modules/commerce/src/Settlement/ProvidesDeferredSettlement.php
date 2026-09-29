<?php

declare(strict_types=1);

namespace Konventix\Commerce\Settlement;

use Konventix\Commerce\Models\Order;
use Konventix\Commerce\Models\SettlementAccount;

/**
 * The third adapter shape beside hosted and manual (ADR-0071 point 1): a
 * provider the payer chooses at checkout whose money a person books later —
 * a bank transfer read off the statement, cash or a card terminal at the
 * door. There is no provider page to send anyone to, so `startSettlement()`
 * writes the pending `Payment` and answers with the order's own page.
 *
 * Settlement truth is the booking (ADR-0071 point 2), which ends in the
 * same `RecordPaymentSuccess` the webhooks use.
 */
interface ProvidesDeferredSettlement
{
    /**
     * Creates the pending `Payment` row (or returns the one this account
     * already started) and answers where the payer goes next: the order's
     * own page, `commerce.mine.show`.
     */
    public function startSettlement(SettlementAccount $account, Order $order): CheckoutRedirect;

    /**
     * What the checkout button says when the brand wrote nothing (ADR-0046).
     */
    public function defaultCheckoutLabel(): string;
}
