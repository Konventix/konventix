<?php

declare(strict_types=1);

namespace Konventix\Commerce\Actions;

use BackedEnum;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Konventix\Commerce\Actions\Concerns\ChecksConsoleBrand;
use Konventix\Commerce\Data\AddOrderBillingAddressData;
use Konventix\Commerce\Data\BillingPartyData;
use Konventix\Commerce\Data\PaymentSnapshotData;
use Konventix\Commerce\Enums\OrderStatus;
use Konventix\Commerce\Enums\PaymentStatus;
use Konventix\Commerce\Enums\Permission;
use Konventix\Commerce\Events\CommerceActionRecorded;
use Konventix\Commerce\Exceptions\OrderRefusedException;
use Konventix\Commerce\Models\Invoice;
use Konventix\Commerce\Models\Order;
use Konventix\Commerce\Models\Payment;
use Konventix\Commerce\Models\SettlementAccount;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Operators\OperatorSettings;
use RuntimeException;

/**
 * The operator's retrofit for the gap `IssueInvoiceOnOrderPaid` deliberately
 * leaves open (#4): a paid order over `GermanVat::requiresBillingAddress()`'s
 * threshold with no postal address gets no Rechnung at all. An issued
 * invoice is immutable (ADR-0031), so "add the address, then invoice" can
 * only ever mean the invoice did not exist yet — this Action completes the
 * party (a whole-form replace, mirroring Registration's former
 * billing-party edit (deleted in 0.28.0), never a field-by-field merge)
 * and, if the order is
 * already paid, issues the Rechnung immediately in the same transaction —
 * the exact snapshot `IssueInvoiceOnOrderPaid` would have built at
 * `OrderPaid` time, had the address been there already. An order still
 * `pending` just gets its address stored; the listener issues the invoice
 * itself once the order actually pays — unless it awaits a bank transfer,
 * whose open placement invoice (ADR-0071 point 5) was held for exactly
 * this address and is issued here through `IssueInvoiceAtPlacement`.
 *
 * Refuses once an invoice exists (ADR-0031): the party a sealed document
 * printed is frozen for good, the same freeze Registration's former billing-party edit applied
 * once a registration's `invoiced_at` is set — correcting it from there
 * needs a credit note and a re-issued invoice, not an edit here.
 *
 * Refuses a sale settled outside this instance (#295) with a
 * `RuntimeException`: its invoice, if any, was Eventula's, and completing
 * the party here would only lead into `IssueInvoice`'s own legacy refusal.
 *
 * The order row is locked (`lockForUpdate`) before either check, so two
 * concurrent submissions for the same order serialize rather than racing
 * the "does an invoice already exist" check the way `IssueInvoice` itself
 * already guards against a double-issued number.
 */
final class AddBillingAddressToOrder implements AuthorizesRows, AuthorizingAction
{
    use ChecksConsoleBrand;

    public static function capability(): BackedEnum
    {
        return Permission::IssueInvoices;
    }

    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        return $this->mayActOnRows($actor, $arguments);
    }

    public function __construct(
        private readonly IssueInvoice $issueInvoice,
        private readonly OperatorSettings $operatorSettings,
        private readonly IssueInvoiceAtPlacement $issueInvoiceAtPlacement,
    ) {}

    public function handle(Order $order, AddOrderBillingAddressData $data): Order
    {
        return DB::transaction(function () use ($order, $data): Order {
            /** @var Order $locked */
            $locked = Order::withoutBrandScope()->whereKey($order->id)->lockForUpdate()->firstOrFail();

            if ($locked->isLegacy()) {
                throw OrderRefusedException::because("Order [{$locked->id}] was settled outside this instance ({$locked->legacy_source}); no invoice may be issued for it, so there is no billing address to add.");
            }

            if (Invoice::withoutBrandScope()->where('order_id', $locked->id)->exists()) {
                throw ValidationException::withMessages([
                    'billing' => __('An invoice has already been issued for this order; the billing party is frozen. Correcting it now needs a credit note and a re-issued invoice.'),
                ]);
            }

            if ($data->organizationName === null && $data->recipientName === null) {
                throw ValidationException::withMessages([
                    'recipientName' => __('Name a recipient or an organization for the invoice.'),
                ]);
            }

            $existing = $locked->billing_party;

            $party = new BillingPartyData(
                organizationName: $data->organizationName,
                recipientName: $data->recipientName,
                email: $existing?->email,
                addressLine: $data->addressLine,
                postalCode: $data->postalCode,
                city: $data->city,
                countryCode: $data->countryCode,
                vatId: $data->vatId,
            );

            $locked->forceFill(['billing_party' => $party])->save();

            if ($locked->status === OrderStatus::Paid) {
                $seller = $this->operatorSettings->sellerForBrand($locked->brand_id);

                // The same lookup `IssueInvoiceOnOrderPaid` makes — the
                // latest succeeded payment is the settlement truth
                // (ADR-0039), not the order's own `paid_at` alone.
                $payment = Payment::withoutBrandScope()
                    ->where('order_id', $locked->id)
                    ->where('status', PaymentStatus::Succeeded)
                    ->latest('received_at')
                    ->first();

                $provider = $payment === null ? SettlementAccount::PROVIDER_MANUAL : $payment->provider;

                $this->issueInvoice->handle(
                    $locked,
                    $party,
                    $seller,
                    termsDays: 0,
                    paid: new PaymentSnapshotData(
                        paidAt: ($locked->paid_at ?? now())->toIso8601String(),
                        provider: $provider,
                        paymentReference: $payment === null ? null : ($payment->reference ?? $payment->external_id),
                        method: $payment?->method?->value,
                    ),
                );
            }

            // ADR-0071 point 5: a bank transfer order whose placement
            // invoice waited for this address gets it now — open, due on
            // the order's own deadline, which the late address does not
            // move. Its mail then names the invoice number as the reference.
            if ($locked->status !== OrderStatus::Paid) {
                $this->issueInvoiceAtPlacement->handle($locked);
            }

            CommerceActionRecorded::dispatch('commerce.order.billing-address-added', (string) $locked->getKey(), (string) $locked->brand_id, ['status' => $locked->status->value]);

            return $locked->fresh();
        });
    }
}
