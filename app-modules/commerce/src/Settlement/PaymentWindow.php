<?php

declare(strict_types=1);

namespace Konventix\Commerce\Settlement;

use Carbon\Carbon;
use Carbon\CarbonInterface;
use Konventix\Commerce\Enums\OrderStatus;
use Konventix\Commerce\Models\Cart;
use Konventix\Commerce\Models\Order;
use Konventix\Commerce\Models\Payment;
use Konventix\Commerce\Models\SettlementAccount;
use Konventix\Messaging\Sending\ResolveBrandTimezone;
use Throwable;

/**
 * How long an unpaid order stays payable, for every kind of order there is
 * (GitLab #131, whole-branch review finding 2).
 *
 * One answer, because four callers ask it — the two pay pages, the order
 * confirmation, the payment-failed mail — and the sweep that acts on it
 * (`Actions\ExpireRegistrationOrders`). Before this class the sweep knew
 * the deadline and nothing the payer could see did, so a registration
 * order was invited to be paid right up to the minute it was cancelled and
 * past it: `RecordPaymentSuccess` then refuses to settle the cancelled
 * order and records `PaymentUnapplied`, and the money sits stranded until
 * an operator notices (the hazard filed as #231 for the cart sweep).
 *
 * One rule, read off the order alone (ADR-0081, #438) — never off the
 * brand's current accounts, which change after the order was placed:
 *
 * - an order with an open **person-settled** payment (a pending
 *   `bank_transfer`, `on_site` or legacy `manual` row) answers the end of
 *   the transfer's due day in the brand's own timezone, or no deadline at
 *   all. That deadline is shown to the payer and never enforced: no sweep
 *   cancels such an order, so for it "stops being payable" below reads
 *   "is due".
 * - an **invoiced** order has no window: an invoice is a receivable with
 *   payment terms (ADR-0031) and the dunning ladder owns it.
 * - a **cart** order's window is its checked-out cart's `expires_at`, set
 *   when the payer was sent to the PSP — and **renewed by a retry**:
 *   `PlaceOrderFromCart` reuses a checked-out cart's still-pending order
 *   and pushes `expires_at` a fresh grace forward every time the payer
 *   starts another attempt, so the deadline this class states is always the
 *   current attempt's (ADR-0047 point 4, `ExpireCarts`). Read whatever the
 *   order's status is — the pay pages check the status separately and a
 *   reversed order's revived receivable must not be refused for a cart that
 *   expired long ago.
 * - a **direct registration** order's window is `MINUTES` from placement,
 *   while it is pending.
 *
 * The rules are deliberately the sweeps' own predicate (`Order::onTheClock()`)
 * rather than a restatement of it, so a page can never promise a deadline
 * the sweep does not keep, or hide one it does.
 *
 * Stateless apart from the adapter registry — safe as a plain container
 * resolution under Octane.
 */
final class PaymentWindow
{
    /**
     * The window a direct registration order gets: the carts' own checkout
     * grace (#131, "dieselbe Frist wie Warenkoerbe"), read off `Cart`
     * rather than restated so the two cannot drift.
     */
    public const int MINUTES = Cart::CHECKOUT_GRACE_MINUTES;

    private const string SETTLES_REGISTRATION = 'registration';

    private ?Order $pendingFor = null;

    private ?Payment $pending = null;

    public function __construct(
        private readonly SettlementAdapterRegistry $registry,
        private readonly ResolveBrandTimezone $brandTimezone,
        private readonly DeferredDueDay $dueDay,
    ) {}

    /**
     * ADR-0081: the order's route and the deadline that follows from it.
     * Read off the order alone — its open payment rows and its invoice —
     * never off the brand's current accounts, so a brand connecting or
     * disconnecting a provider cannot move an order on or off the clock.
     *
     * `withoutBrandScope()` throughout (ADR-0010): the mails and the sweep
     * reach this from a queued job and a console command, where no brand is
     * resolved from a host.
     */
    public function policyFor(Order $order): SettlementPolicy
    {
        $personSettled = $order->pendingPersonSettledPayment();

        if ($personSettled !== null) {
            return new SettlementPolicy(
                route: $personSettled->provider,
                endsAt: $personSettled->provider === SettlementAccount::PROVIDER_BANK_TRANSFER ? $this->dueDay->endsAt($order) : null,
                enforced: false,
            );
        }

        if ($this->isInvoiced($order)) {
            return new SettlementPolicy(route: 'invoice', endsAt: null, enforced: false);
        }

        if ($order->settles_type !== self::SETTLES_REGISTRATION) {
            return new SettlementPolicy(
                route: 'hosted',
                endsAt: Cart::withoutBrandScope()->where('checked_out_order_id', $order->getKey())->first()?->expires_at,
                enforced: true,
            );
        }

        $endsAt = $order->status === OrderStatus::Pending && $order->created_at !== null
            ? $order->created_at->copy()->addMinutes(self::MINUTES)
            : null;

        return new SettlementPolicy(route: 'hosted', endsAt: $endsAt, enforced: true);
    }

    /**
     * The moment this order stops being payable, or null when it has no
     * window at all: `policyFor()`'s deadline. The brand is not consulted.
     */
    public function endsFor(Order $order): ?CarbonInterface
    {
        return $this->policyFor($order)->endsAt;
    }

    /**
     * Whether that window has closed. `<=` rather than `<` because the
     * sweep's own predicate is `created_at <= now() - MINUTES`: at the
     * exact boundary the sweep cancels, so the page must already refuse.
     */
    public function hasClosed(?CarbonInterface $endsAt): bool
    {
        return $endsAt !== null && $endsAt->lessThanOrEqualTo(now());
    }

    /**
     * Whether a person, not a webhook, will settle this order (ADR-0071):
     * a pending payment on a deferred provider. The pay pages ask it before
     * they refuse on a deadline, because a deferred order's deadline is
     * never a reason to refuse.
     */
    public function awaitsDeferredSettlement(Order $order): bool
    {
        return $this->pendingDeferredPayment($order) !== null;
    }

    /**
     * Whether the order's route is its invoice (ADR-0081 point 1) — an
     * invoice type's direct order, or an invoice chosen at checkout (#619):
     * the dunning ladder owns it, no clock does. The cart pay page asks it
     * before it refuses on a lapsed hold.
     */
    public function isInvoiced(Order $order): bool
    {
        return $order->hasInvoice();
    }

    /**
     * `Order::pendingDeferredPayment()` read once per Order instance: a pay
     * page asks it for the refusal check and again for its props (#373).
     * Remembers the last instance only (identity, not id), so a fresh
     * instance — every request, every `fresh()` — always asks the database.
     */
    private function pendingDeferredPayment(Order $order): ?Payment
    {
        if ($this->pendingFor !== $order) {
            $this->pending = $order->pendingDeferredPayment();
            $this->pendingFor = $order;
        }

        return $this->pending;
    }

    /**
     * What a pay page needs to word an order that awaits a transfer or a
     * door payment (ADR-0071 point 7, #358): `holdUntil` is then the
     * transfer's due day — shown, never enforced, possibly already past on
     * an order that is still payable — and must not read as a reservation
     * that is released. `settlementDueOn` is that day as a calendar date,
     * null at the entrance; both are null for every other order. The full
     * instructions stay on the order page. (Moved here from
     * `CheckoutController` by the ADR-0015 conversion: a controller names no
     * model class.)
     *
     * @return array{awaitingSettlementVia: string|null, settlementDueOn: string|null}
     */
    public function deferredSettlementProps(Order $order): array
    {
        $via = $this->pendingDeferredPayment($order)?->provider;

        return [
            'awaitingSettlementVia' => $via,
            'settlementDueOn' => $via === SettlementAccount::PROVIDER_BANK_TRANSFER
                ? $order->settlement_due_on?->toDateString()
                : null,
        ];
    }

    /**
     * The transfer's due day has fully passed in the brand's own calendar
     * — `DeferredDueDay::hasPassed()`, the rule `CommerceGauges` shares
     * (today in the brand's zone > due day). The due day itself is not
     * overdue. Display only: nothing here cancels or closes the order.
     * (Moved here from `MyOrdersController::isPastDueDay()`.)
     */
    public function dueDayHasPassed(Order $order): bool
    {
        if ($order->settlement_due_on === null) {
            return false;
        }

        return $this->dueDay->hasPassed($order->brand_id, $order->settlement_due_on->toDateString());
    }

    /**
     * Today's date (Y-m-d) in the brand's own calendar — the console's
     * booking dialog prefills the received date with it (#359).
     */
    public function brandToday(string $brandId): string
    {
        return $this->dueDay->todayFor($brandId);
    }

    /**
     * The instant a booked payment "arrived" when the operator names only a
     * day: now for the brand's today, noon of that day in the brand's zone
     * otherwise. Null for a day that is not a date or lies in the brand's
     * future (#359).
     */
    public function receivedAtOn(string $brandId, string $date): ?CarbonInterface
    {
        $zone = $this->brandTimezone->handle($brandId);

        try {
            $day = Carbon::createFromFormat('!Y-m-d', $date, $zone);
        } catch (Throwable) {
            return null;
        }

        if ($day->toDateString() !== $date) {
            return null;
        }

        $today = now($zone);

        if ($day->toDateString() > $today->toDateString()) {
            return null;
        }

        return $day->toDateString() === $today->toDateString() ? $today : $day->setTime(12, 0);
    }

    /**
     * Which brands offer a hosted checkout right now — "what is offered",
     * never a deadline (ADR-0081). Only the backfill migration reads it, to
     * freeze that answer once.
     *
     * @return list<string>
     */
    public function brandIdsOfferingHostedCheckout(): array
    {
        $brandIds = SettlementAccount::withoutBrandScope()
            ->whereNull('disconnected_at')
            ->whereNotNull('connected_at')
            ->get()
            ->filter(fn (SettlementAccount $account): bool => $this->isHostedCheckoutAccount($account))
            ->map(fn (SettlementAccount $account): string => $account->brand_id)
            ->unique()
            ->values()
            ->all();

        return array_values($brandIds);
    }

    private function isHostedCheckoutAccount(SettlementAccount $account): bool
    {
        return $account->isOffered()
            && $this->registry->forProvider($account->provider) instanceof ProvidesHostedCheckout;
    }
}
