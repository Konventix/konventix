<?php

declare(strict_types=1);

namespace Konventix\Commerce\Actions;

use BackedEnum;
use Illuminate\Validation\ValidationException;
use Konventix\Commerce\Actions\Concerns\ChecksPayer;
use Konventix\Commerce\Data\BillingPartyData;
use Konventix\Commerce\Exceptions\OrderNotAwaitingPaymentException;
use Konventix\Commerce\Models\Order;
use Konventix\Commerce\Models\SettlementAccount;
use Konventix\Commerce\Settlement\CheckoutRedirect;
use Konventix\Commerce\Settlement\InvoiceRoute;
use Konventix\Commerce\Settlement\OfferedSettlementAccounts;
use Konventix\Commerce\Settlement\ProvidesDeferredSettlement;
use Konventix\Commerce\Settlement\ProvidesHostedCheckout;
use Konventix\Commerce\Settlement\SettlementAdapterRegistry;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\Capability;

/**
 * Starts the settlement the payer chose on the pay page of an existing order
 * (ADR-0066 §6.3, ADR-0071): a deferred provider writes its pending row and
 * answers with the order's own page, a hosted one opens its session with the
 * order page as the return URL. What `CheckoutController::beginSettlement()`
 * did before the ADR-0015 conversion, as an Action because both adapter
 * shapes write a `Payment` row.
 *
 * A buyer operation (spec D2): `Capability::Authenticated`, and the real rule
 * is that the signed-in person is the order's payer and the account belongs
 * to the order's brand. The refusals are the pay page's own:
 *
 * - an account the brand does not offer for this order — or that a line's
 *   list of payment methods leaves out (ADR-0091 point 4,
 *   `OfferedSettlementAccounts::forOrder()`) — is the `account` validation
 *   error the controller already raised for an unknown choice;
 * - an order a sweep cancelled between the refusal check and the start's lock
 *   (final review M3, #357) reads "no longer awaiting payment";
 * - a brand that takes no online payment stays a 409 — unreachable in
 *   practice, since only offered accounts get here.
 *
 * **Invoice** (ADR-0091 point 2, #619): `InvoiceRoute` in place of an account
 * for a pending cart order every line of which lists invoice and that holds no
 * invoice yet (`OfferedSettlementAccounts::offersInvoiceForOrder()`).
 * `StartInvoiceSettlement` writes the address the payer typed at step one
 * onto the order, issues the Rechnung and emits the deferred events; the
 * payer lands on the order's own page. A missing address is the field error
 * of the pay page's billing fields.
 */
final class StartOrderPayment implements AuthorizesRows, AuthorizingAction
{
    use ChecksPayer;

    public function __construct(
        private readonly SettlementAdapterRegistry $registry,
        private readonly OfferedSettlementAccounts $offered,
        private readonly StartInvoiceSettlement $startInvoice,
    ) {}

    public static function capability(): BackedEnum
    {
        return Capability::Authenticated;
    }

    /**
     * Arguments are `handle()`'s: `[$order, $account, $billingParty]`.
     */
    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        $order = $arguments[0] ?? null;
        $account = $arguments[1] ?? null;

        return $order instanceof Order
            && ($account instanceof InvoiceRoute
                || ($account instanceof SettlementAccount && (string) $account->brand_id === (string) $order->brand_id))
            && $this->mayActAsPayer($actor, $order->payer_user_id);
    }

    /**
     * @param  BillingPartyData|null  $billingParty  the invoice route's address from step one; ignored for an account
     */
    public function handle(Order $order, SettlementAccount|InvoiceRoute $account, ?BillingPartyData $billingParty = null): CheckoutRedirect
    {
        if ($account instanceof InvoiceRoute) {
            return $this->startInvoice($order, $billingParty);
        }

        $isOffered = $this->offered->forOrder($order)
            ->contains(fn (SettlementAccount $offered): bool => (string) $offered->getKey() === (string) $account->getKey());

        if (! $isOffered) {
            throw ValidationException::withMessages([
                'account' => __('Choose one of the offered payment options.'),
            ]);
        }

        $adapter = $this->registry->forProvider($account->provider);

        // The refusal check already passed, but a sweep may cancel the
        // order before the start takes its lock (final review M3, #357):
        // the payer reads the same sentence the pay page gives.
        if ($adapter instanceof ProvidesDeferredSettlement) {
            try {
                return $adapter->startSettlement($account, $order);
            } catch (OrderNotAwaitingPaymentException) {
                throw ValidationException::withMessages([
                    'account' => __('This order is no longer awaiting payment.'),
                ]);
            }
        }

        abort_unless($adapter instanceof ProvidesHostedCheckout, 409, 'This brand takes no online payment.');

        return $adapter->startCheckout(
            $account,
            $order,
            route('commerce.mine.show', ['order' => $order->getKey()]),
        );
    }

    private function startInvoice(Order $order, ?BillingPartyData $billingParty): CheckoutRedirect
    {
        if (! $this->offered->offersInvoiceForOrder($order)) {
            throw ValidationException::withMessages([
                'account' => __('Choose one of the offered payment options.'),
            ]);
        }

        try {
            $this->startInvoice->handle($order, $billingParty);
        } catch (OrderNotAwaitingPaymentException) {
            throw ValidationException::withMessages([
                'account' => __('This order is no longer awaiting payment.'),
            ]);
        }

        return new CheckoutRedirect(paymentId: null, url: route('commerce.mine.show', ['order' => $order->getKey()]));
    }
}
