<?php

declare(strict_types=1);

namespace Konventix\Commerce\Settlement\Unzer;

use Konventix\Commerce\Enums\HostedPaymentState;
use Konventix\Commerce\Enums\PaymentStatus;
use Konventix\Commerce\Exceptions\OrderRefusedException;
use Konventix\Commerce\Exceptions\ProviderRefusedRefundException;
use Konventix\Commerce\Exceptions\RefundOutcomeUnclearException;
use Konventix\Commerce\Models\Order;
use Konventix\Commerce\Models\Payment;
use Konventix\Commerce\Models\SettlementAccount;
use Konventix\Commerce\Settlement\CheckoutRedirect;
use Konventix\Commerce\Settlement\ProvidesHostedCheckout;
use Konventix\Commerce\Settlement\SettlementAdapter;
use Konventix\Commerce\Settlement\SupersededAttempts;
use LogicException;
use RuntimeException;
use UnzerSDK\Exceptions\UnzerApiException;

/**
 * Unzer, per ADR-0039: hosted Paypage (v2, charge mode) against the brand's
 * own private key, settlement truth from the fetch-back webhook only.
 * Unzer notifies per *account*, not per payment, so the Paypage carries our
 * `Payment` ULID as its `orderId` — the correlation key the webhook handler
 * reads back from the fetched payment, never from the notification body.
 *
 * Unzer's SDK bills in float major units; the conversion from the domain's
 * decimal strings happens at this boundary and nowhere else.
 */
final class UnzerSettlementAdapter implements ProvidesHostedCheckout, SettlementAdapter
{
    public function __construct(
        private readonly UnzerApi $unzer,
    ) {}

    public function startCheckout(
        SettlementAccount $account,
        Order $order,
        string $returnUrl,
    ): CheckoutRedirect {
        $privateKey = $this->privateKeyOf($account);

        $payment = new Payment([
            'order_id' => $order->id,
            'settlement_account_id' => $account->id,
            'provider' => SettlementAccount::PROVIDER_UNZER,
            'status' => PaymentStatus::Pending,
            'amount' => $order->total_gross,
            'currency' => $order->currency,
        ]);
        // brand_id from the order, not ambient context (ADR-0010).
        $payment->forceFill(['brand_id' => $order->brand_id])->save();

        $paypage = $this->unzer->createPaypage(
            amount: round((float) $order->total_gross, 2),
            currency: $order->currency,
            orderId: $payment->id,
            returnUrl: $returnUrl,
            privateKey: $privateKey,
        );

        $payment->forceFill(['external_id' => $paypage->id])->save();

        // D-CHK-02 (#649): only once the new Paypage exists, so a refusal
        // above leaves the older attempt as it was.
        app(SupersededAttempts::class)->supersedeOlderThan($payment);

        return new CheckoutRedirect(paymentId: $payment->id, url: $paypage->redirectUrl);
    }

    /**
     * Unzer cannot answer this one (#231). A pending payment's
     * `external_id` is the *Paypage* id, and `UnzerApi::fetchPayment()`
     * takes a payment id that only exists once the payment was charged and
     * is stamped onto `provider_transaction_id` at settlement — the same
     * reason `ReconcilePayments` leaves Unzer out of its pending pass.
     * Correlating one before that needs Unzer's own order-id lookup, which
     * this seam does not carry.
     *
     * `Unanswerable`, deliberately, and not one of the states that hold the
     * order: `Unreachable` and `InFlight` both say "ask again", and there is
     * nothing to ask again — a sweep that waited would hold an abandoned
     * Paypage's seat for ever. `Unprobed` would be a lie of a different
     * kind: this question was reached, it simply has no answer.
     */
    public function hostedPaymentState(Payment $payment): HostedPaymentState
    {
        return HostedPaymentState::Unanswerable;
    }

    public function refund(
        string $accountId,
        Order $order,
        string $amount,
        string $currency,
    ): string {
        $payment = Payment::withoutBrandScope()
            ->where('order_id', $order->id)
            ->where('provider', SettlementAccount::PROVIDER_UNZER)
            ->where('status', PaymentStatus::Succeeded)
            ->latest('received_at')
            ->first();

        $account = SettlementAccount::withoutBrandScope()->find($accountId);

        if ($payment?->provider_transaction_id === null || $account === null) {
            throw OrderRefusedException::because(sprintf(
                'Order [%s] has no refundable Unzer payment on account [%s].',
                $order->id,
                $accountId,
            ));
        }

        // Translated at the seam (#236 fix round 1): `UnzerApiException`
        // extends `Exception`, so a cancellation Unzer refuses used to reach
        // the console as a 500. `getMerchantMessage()` is the sentence
        // written for an operator; the customer-facing one is not.
        try {
            // Unzer's cancellation id, carried back for the reversal row (#247).
            return $this->unzer->refundPayment(
                $payment->provider_transaction_id,
                round((float) $amount, 2),
                $this->privateKeyOf($account),
            );
        } catch (UnzerServerFailure $e) {
            // Unzer failed on its side (#749): it may or may not have cancelled.
            throw RefundOutcomeUnclearException::providerSilent(SettlementAccount::PROVIDER_UNZER, $e);
        } catch (UnzerApiException $e) {
            // **Only an answer that rejects the cancellation is a refusal
            // (#744).** The SDK raises `UnzerApiException` both for an error
            // Unzer sent back (it carries Unzer's error code) and for a
            // transport failure or an empty answer (curl error, timeout,
            // "null response"), which has no code. The second kind may have
            // come after the cancellation was carried out. The refund also
            // fetches the payment first, so a failure there is classed
            // unknown too; the cost is a person checking the dashboard,
            // never a second payment.
            if (! self::rejectedByUnzer($e)) {
                throw RefundOutcomeUnclearException::providerSilent(SettlementAccount::PROVIDER_UNZER, $e);
            }

            throw ProviderRefusedRefundException::refused(
                SettlementAccount::PROVIDER_UNZER,
                $e->getMerchantMessage() !== '' ? $e->getMerchantMessage() : $e->getMessage(),
                $e,
            );
        }
    }

    private static function rejectedByUnzer(UnzerApiException $e): bool
    {
        // Unzer's own codes look like `API.340.100.007` or `COR.400.300.101`. Without one in the answer the SDK
        // fills in the text "No error code provided", which is what a curl error or an empty answer leaves.
        return preg_match('/^[A-Za-z]+\.\d+/', (string) $e->getCode()) === 1;
    }

    /**
     * Never called for Unzer: settlement truth comes exclusively from the
     * fetch-back webhook (ADR-0039). Manual booking goes through
     * `ManualSettlementAdapter` explicitly.
     */
    public function markOrderPaid(
        string $accountId,
        Order $order,
        string $amountPaid,
        string $currency,
        string $settlementMethod,
    ): Order {
        throw new LogicException(
            'Unzer settlement is webhook-driven; nothing may mark an Unzer order paid by hand through this adapter.',
        );
    }

    public function defaultCheckoutLabel(): string
    {
        return __('Cards, PayPal, SEPA');
    }

    private function privateKeyOf(SettlementAccount $account): string
    {
        $privateKey = $account->credentials['private_key'] ?? null;

        if ($account->provider !== SettlementAccount::PROVIDER_UNZER || ! is_string($privateKey) || $privateKey === '') {
            throw new RuntimeException(sprintf(
                'Settlement account [%s] is not a connected Unzer account.',
                $account->id,
            ));
        }

        return $privateKey;
    }
}
