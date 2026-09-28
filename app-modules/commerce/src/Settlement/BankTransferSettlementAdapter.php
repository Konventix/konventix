<?php

declare(strict_types=1);

namespace Konventix\Commerce\Settlement;

use Konventix\Commerce\Actions\StartDeferredSettlement;
use Konventix\Commerce\Data\BankTransferDetailsData;
use Konventix\Commerce\Models\Order;
use Konventix\Commerce\Models\SettlementAccount;
use Konventix\Commerce\Settlement\Concerns\SettlesDeferredPaymentByBooking;
use Konventix\Messaging\Actions\ResolveBrandTimezone;

/**
 * Bank transfer (Vorkasse), ADR-0071: the payer transfers to the brand's
 * own account and a person books it from the statement. The due day is
 * placement plus the row's `payment_window_days` — shown, never enforced —
 * counted in the brand's own calendar (`ResolveBrandTimezone`, the setting
 * the payer-facing mails already use), so a start late in the evening in
 * Berlin is not dated by the UTC day.
 */
final class BankTransferSettlementAdapter implements ProvidesDeferredSettlement, SettlementAdapter
{
    use SettlesDeferredPaymentByBooking;

    public function __construct(
        private readonly StartDeferredSettlement $start,
        private readonly ResolveBrandTimezone $brandTimezone,
    ) {}

    public function startSettlement(SettlementAccount $account, Order $order): CheckoutRedirect
    {
        $details = BankTransferDetailsData::ofDetails($account->details ?? []);
        $zone = $this->brandTimezone->handle($order->brand_id);

        $payment = $this->start->handle($account, $order, now($zone)->addDays($details->paymentWindowDays));

        return new CheckoutRedirect(
            paymentId: $payment->id,
            url: route('commerce.mine.show', ['order' => $order->getKey()]),
        );
    }

    public function defaultCheckoutLabel(): string
    {
        return __('Bank transfer (prepayment)');
    }

    protected function deferredProvider(): string
    {
        return SettlementAccount::PROVIDER_BANK_TRANSFER;
    }
}
