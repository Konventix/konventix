<?php

declare(strict_types=1);

namespace Konventix\Commerce\Settlement;

use Illuminate\Support\Carbon;
use Konventix\Commerce\Actions\StartDeferredSettlement;
use Konventix\Commerce\Data\BankTransferDetailsData;
use Konventix\Commerce\Models\Order;
use Konventix\Commerce\Models\Payment;
use Konventix\Commerce\Models\SettlementAccount;
use Konventix\Commerce\Settlement\Concerns\SettlesDeferredPaymentByBooking;
use Konventix\Messaging\Sending\ResolveBrandTimezone;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\ActorContext;

/**
 * Bank transfer (Vorkasse), ADR-0071: the payer transfers to the brand's
 * own account and a person books it from the statement. The due day is
 * placement plus the row's `payment_window_days` — shown, never enforced —
 * counted in the brand's own calendar (`ResolveBrandTimezone`, the setting
 * the payer-facing mails already use), so a start late in the evening in
 * Berlin is not dated by the UTC day.
 *
 * A repayment after a reversal (ADR-0057) is capped at the reversal's
 * `repay_due_on`: `commerce:cancel-unpaid-reversals` cancels on that day,
 * so a "Pay by" beyond it would promise time the sweep does not grant.
 * `PayLink::deadlineReversalFor()` is the sweep's own pick of the reversal.
 *
 * An order of goods collected at an event is capped at the day before the
 * event's first day (D-COM-35, `PickupTransferLimits`), so an order placed
 * the day before the event is due that day. Whether a transfer may be chosen
 * at all is `OfferedSettlementAccounts`' question, asked before this runs;
 * this only writes the day.
 */
final class BankTransferSettlementAdapter implements ProvidesDeferredSettlement, SettlementAdapter
{
    use SettlesDeferredPaymentByBooking;

    public function __construct(
        private readonly ActionDispatcher $dispatcher,
        private readonly ResolveBrandTimezone $brandTimezone,
        private readonly PayLink $payLink,
        private readonly PickupTransferLimits $transferLimits,
    ) {}

    public function startSettlement(SettlementAccount $account, Order $order): CheckoutRedirect
    {
        $details = BankTransferDetailsData::ofDetails($account->details ?? []);
        $zone = $this->brandTimezone->handle($order->brand_id);

        $dueOn = now($zone)->addDays($details->paymentWindowDays)->startOfDay();
        $repayDueOn = $this->payLink->deadlineReversalFor($order)?->repay_due_on;

        if ($repayDueOn !== null && $repayDueOn->toDateString() < $dueOn->toDateString()) {
            $dueOn = Carbon::parse($repayDueOn->toDateString(), $zone);
        }

        $lastDueDay = $this->transferLimits->forOrder($order)?->lastDueDay;

        if ($lastDueDay !== null && $lastDueDay < $dueOn->toDateString()) {
            $dueOn = Carbon::parse($lastDueDay, $zone);
        }

        /** @var Payment $payment */
        $payment = $this->dispatcher
            ->as(app(ActorContext::class)->current() ?? Actor::system('commerce:deferred-start'))
            ->dispatch(StartDeferredSettlement::class, $account, $order, $dueOn);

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
