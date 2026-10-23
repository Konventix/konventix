<?php

declare(strict_types=1);

namespace Konventix\Commerce\Actions;

use BackedEnum;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Facades\DB;
use Konventix\Commerce\Actions\Concerns\ChecksPayer;
use Konventix\Commerce\Data\BillingPartyData;
use Konventix\Commerce\Enums\OrderStatus;
use Konventix\Commerce\Enums\PaymentStatus;
use Konventix\Commerce\Events\OrderLineSettlementDeferred;
use Konventix\Commerce\Events\OrderSettlementDeferred;
use Konventix\Commerce\Exceptions\OrderNotAwaitingPaymentException;
use Konventix\Commerce\Models\Invoice;
use Konventix\Commerce\Models\Order;
use Konventix\Commerce\Models\OrderLine;
use Konventix\Commerce\Models\Payment;
use Konventix\Commerce\Models\SettlementAccount;
use Konventix\Commerce\Settlement\InvoiceRoute;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\AfterCommit;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\Capability;
use Konventix\Platform\Operators\OperatorSettings;

/**
 * What choosing invoice at checkout does (ADR-0091 point 2, D-COM-36, design
 * §6, #619): the order's route becomes its invoice — the Rechnung with
 * payment terms, issued now, as an invoice type's direct order gets it at
 * placement (`PlaceOrderFromSettlementRequest`) — and the order waits for the
 * money like any deferred settlement (ADR-0071 as amended). Nothing else: no
 * payment row (ADR-0081 point 1 reads the invoice as the route), no
 * `settlement_due_on` (the transfer's deadline; the invoice carries its own
 * `due_on`), no confirmation of its own — `GenerateInvoiceDocument` mails the
 * Rechnung once its archive is sealed (`SendInvoiceMail`,
 * `commerce.invoice-issued`).
 *
 * - **Terms**: the shortest `terms_days` of the order's lines
 *   (`InvoiceRoute::termsDaysOf()`, design §10 Q3), counted from today the
 *   way `IssueInvoice` counts an invoice type's.
 * - **Billing party**: a complete postal address is required
 *   (`InvoiceRoute::guardBillingParty()`). The party the caller hands in —
 *   the address the payer typed at step one — replaces the order's snapshot
 *   before the invoice freezes it (ADR-0031); without one, the order's own
 *   must already be complete.
 * - **Idempotent.** An order that already holds an invoice is returned that
 *   invoice and nothing is emitted: a double submit, a retried checkout
 *   (`PlaceOrderFromCart`'s reuse branch) issue no second Rechnung
 *   (ADR-0048) and announce nothing twice.
 * - **One deferred route at a time.** A payment pending at the entrance is
 *   expired as superseded, as `StartDeferredSettlement` does for a switch
 *   between the two deferred providers.
 * - **Events after commit**: `OrderSettlementDeferred` with `provider =
 *   invoice`, no account and the invoice's due date, and for a cart order one
 *   `OrderLineSettlementDeferred` per registration line — Registration records
 *   `settlement_deferred_via = invoice` and the type's gate decides when the
 *   registration confirms (design §6, Q2); a row ticket's row is kept without
 *   a clock from here on (ADR-0090, #612).
 *
 * The dunning ladder takes the invoice like any other open one
 * (`RaiseDunningLevel`), and nothing ever cancels the order on a clock: the
 * invoice takes it off every sweep (ADR-0081 point 2, `Order::onTheClock()`,
 * `ExpireCarts`). Ending it stays a person's act.
 *
 * Authorization (ADR-0015): a buyer Action like `StartDeferredSettlement` —
 * the order's payer, or the system.
 */
final class StartInvoiceSettlement implements AuthorizesRows, AuthorizingAction
{
    use ChecksPayer;

    private const string SETTLES_CART = 'cart';

    private const string KIND_REGISTRATION = 'registration';

    public function __construct(
        private readonly IssueInvoice $issueInvoice,
        private readonly OperatorSettings $operatorSettings,
    ) {}

    /**
     * A buyer operation: no permission a payer holds, so the capability only
     * says "signed in" and `authorize()` carries the rule.
     */
    public static function capability(): BackedEnum
    {
        return Capability::Authenticated;
    }

    /**
     * Arguments are `handle()`'s: `[$order, $billingParty]`.
     */
    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        $order = $arguments[0] ?? null;

        return $order instanceof Order && $this->mayActAsPayer($actor, $order->payer_user_id);
    }

    /**
     * @throws OrderNotAwaitingPaymentException when the order is no longer pending
     */
    public function handle(Order $order, ?BillingPartyData $billingParty = null): Invoice
    {
        return DB::transaction(function () use ($order, $billingParty): Invoice {
            $locked = Order::withoutBrandScope()->whereKey($order->getKey())->lockForUpdate()->firstOrFail();

            if ($locked->status !== OrderStatus::Pending) {
                throw OrderNotAwaitingPaymentException::for($locked->id, $locked->status->value);
            }

            $existing = Invoice::withoutBrandScope()
                ->where('order_id', $locked->id)
                ->where('brand_id', $locked->brand_id)
                ->first();

            if ($existing !== null) {
                return $existing;
            }

            $party = $billingParty === null ? $locked->billing_party : self::withEmailOf($billingParty, $locked->billing_party);

            InvoiceRoute::guardBillingParty($party);

            if ($billingParty !== null) {
                $locked->forceFill(['billing_party' => $party])->save();
            }

            $this->expireOpenDeferredPayments($locked);

            $lines = OrderLine::withoutBrandScope()->where('order_id', $locked->id)->orderBy('position')->get();

            /** @var BillingPartyData $party guarded above */
            $invoice = $this->issueInvoice->handle(
                $locked,
                $party,
                $this->operatorSettings->sellerForBrand($locked->brand_id),
                termsDays: InvoiceRoute::termsDaysOf($lines),
            );

            // The caller keeps using the instance it passed.
            $order->setRawAttributes($locked->getAttributes(), true);

            foreach ($this->eventsFor($locked, $lines, $invoice->due_on->toDateString()) as $event) {
                AfterCommit::dispatch($event);
            }

            return $invoice;
        });
    }

    /**
     * The address the payer typed at checkout, with the email the order
     * already carries when the form sent none — the account's (ADR-0048).
     */
    private static function withEmailOf(BillingPartyData $typed, ?BillingPartyData $existing): BillingPartyData
    {
        if ($typed->email !== null || $existing?->email === null) {
            return $typed;
        }

        return new BillingPartyData(
            organizationName: $typed->organizationName,
            recipientName: $typed->recipientName ?? $existing->recipientName,
            email: $existing->email,
            addressLine: $typed->addressLine,
            postalCode: $typed->postalCode,
            city: $typed->city,
            countryCode: $typed->countryCode,
            vatId: $typed->vatId,
        );
    }

    /**
     * The order no longer waits at the entrance once it is invoiced. A
     * pending transfer has its own placement Rechnung, so such an order never
     * gets here (`OfferedSettlementAccounts::offersInvoiceForOrder()`); a
     * hosted session left open is not touched — should it still be paid, the
     * payment settles the order and the invoice is marked paid.
     */
    private function expireOpenDeferredPayments(Order $order): void
    {
        Payment::withoutBrandScope()
            ->where('order_id', $order->id)
            ->where('status', PaymentStatus::Pending)
            ->whereIn('provider', SettlementAccount::DEFERRED_PROVIDERS)
            ->get()
            ->each(fn (Payment $superseded) => $superseded->forceFill([
                'status' => PaymentStatus::Expired,
                'failure_reason' => 'superseded',
                'failed_at' => now(),
            ])->save());
    }

    /**
     * @param  EloquentCollection<int, OrderLine>  $lines
     * @return list<object>
     */
    private function eventsFor(Order $order, EloquentCollection $lines, string $dueOn): array
    {
        $events = [new OrderSettlementDeferred(
            orderId: $order->id,
            brandId: $order->brand_id,
            settlesType: $order->settles_type,
            settlesId: $order->settles_id,
            provider: InvoiceRoute::KEY,
            settlementAccountId: null,
            dueOn: $dueOn,
        )];

        if ($order->settles_type !== self::SETTLES_CART) {
            return $events;
        }

        foreach ($lines as $line) {
            if ($line->settles_kind !== self::KIND_REGISTRATION || $line->settles_ref === null) {
                continue;
            }

            $events[] = new OrderLineSettlementDeferred(
                orderId: $order->id,
                brandId: $order->brand_id,
                kind: self::KIND_REGISTRATION,
                refId: (string) $line->settles_ref,
                orderRequestKey: $order->request_key,
                provider: InvoiceRoute::KEY,
                settlementAccountId: null,
                dueOn: $dueOn,
            );
        }

        return $events;
    }
}
