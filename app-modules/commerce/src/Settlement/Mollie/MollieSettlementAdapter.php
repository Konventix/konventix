<?php

declare(strict_types=1);

namespace Konventix\Commerce\Settlement\Mollie;

use Illuminate\Support\Facades\Log;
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
use Mollie\Api\Exceptions\ApiException as MollieApiException;
use Mollie\Api\Exceptions\InvalidAuthenticationException;
use Mollie\Api\Exceptions\MissingAuthenticationException;
use Mollie\Api\Exceptions\MollieException;
use RuntimeException;
use Throwable;

/**
 * Mollie, per ADR-0039: hosted payment page against the brand's own API key
 * (decrypted just-in-time from `SettlementAccount.credentials`), settlement
 * truth from the fetch-back webhook only. The webhook URL carries our
 * `Payment` ULID — Mollie's notification body is an untrusted hint, so the
 * handler re-reads the payment from the API and follows *that*.
 */
final class MollieSettlementAdapter implements ProvidesHostedCheckout, SettlementAdapter
{
    public function __construct(
        private readonly MollieApi $mollie,
    ) {}

    public function startCheckout(
        SettlementAccount $account,
        Order $order,
        string $returnUrl,
    ): CheckoutRedirect {
        $apiKey = $this->apiKeyOf($account);

        $payment = new Payment([
            'order_id' => $order->id,
            'settlement_account_id' => $account->id,
            'provider' => SettlementAccount::PROVIDER_MOLLIE,
            'status' => PaymentStatus::Pending,
            'amount' => $order->total_gross,
            'currency' => $order->currency,
        ]);
        // brand_id from the order, not ambient context (ADR-0010).
        $payment->forceFill(['brand_id' => $order->brand_id])->save();

        $created = $this->mollie->createPayment([
            'amount' => [
                'currency' => $order->currency,
                // Mollie wants exactly two decimals as a string — the
                // domain's decimal:2 cast already guarantees that shape.
                'value' => $order->total_gross,
            ],
            'description' => sprintf('Order %s', $order->id),
            'redirectUrl' => $returnUrl,
            'webhookUrl' => route('api.commerce.webhooks.mollie', ['payment' => $payment->id]),
            'metadata' => [
                'konventix_payment_id' => $payment->id,
                'konventix_order_id' => $order->id,
            ],
        ], $apiKey);

        if ($created->checkoutUrl === null) {
            throw new RuntimeException(sprintf(
                'Mollie returned payment [%s] without a checkout URL.',
                $created->id,
            ));
        }

        $payment->forceFill([
            'external_id' => $created->id,
            // Mollie refunds against the same id that correlates webhooks.
            'provider_transaction_id' => $created->id,
        ])->save();

        // D-CHK-02 (#649): only once the new payment exists at Mollie, so a
        // refusal above leaves the older attempt as it was.
        app(SupersededAttempts::class)->supersedeOlderThan($payment);

        return new CheckoutRedirect(paymentId: $payment->id, url: $created->checkoutUrl);
    }

    /**
     * #231: the sweep asks before it cancels. `paid` is the same status
     * `MollieWebhookController` settles on. `open`, `failed`, `canceled`
     * and `expired` are decided against the money; `pending` and
     * `authorized` are money still on its way, which is not a reason to
     * cancel and not a settlement either — the next sweep asks again.
     *
     * Every failure is `Unreachable` rather than `NotPaid`: a rejected key
     * or an unreachable Mollie means "we do not know", and not knowing must
     * not cancel an order somebody paid for. Money Mollie says is still on
     * its way is `InFlight`, which the sweep holds for a fortnight rather
     * than a day (fix round 2, review NEW-2).
     */
    public function hostedPaymentState(Payment $payment): HostedPaymentState
    {
        $account = $payment->settlement_account_id === null
            ? null
            : SettlementAccount::withoutBrandScope()->find($payment->settlement_account_id);

        if ($payment->external_id === null || $payment->external_id === '' || $account === null) {
            return HostedPaymentState::Unanswerable;
        }

        try {
            $snapshot = $this->mollie->fetchPayment($payment->external_id, $this->apiKeyOf($account));
        } catch (Throwable $e) {
            Log::warning('Mollie could not be asked whether a pending hosted payment was paid (#231).', [
                'payment_id' => $payment->id,
                'order_id' => $payment->order_id,
                'external_id' => $payment->external_id,
                'reason' => $e->getMessage(),
            ]);

            return HostedPaymentState::Unreachable;
        }

        return match ($snapshot->status) {
            'paid' => HostedPaymentState::Paid,
            'pending', 'authorized' => HostedPaymentState::InFlight,
            default => HostedPaymentState::NotPaid,
        };
    }

    public function refund(
        string $accountId,
        Order $order,
        string $amount,
        string $currency,
    ): string {
        $payment = Payment::withoutBrandScope()
            ->where('order_id', $order->id)
            ->where('provider', SettlementAccount::PROVIDER_MOLLIE)
            ->where('status', PaymentStatus::Succeeded)
            ->latest('received_at')
            ->first();

        $account = SettlementAccount::withoutBrandScope()->find($accountId);

        if ($payment?->external_id === null || $account === null) {
            throw OrderRefusedException::because(sprintf(
                'Order [%s] has no refundable Mollie payment on account [%s].',
                $order->id,
                $accountId,
            ));
        }

        // Translated at the seam (#236 fix round 1): `ApiException` extends
        // `Exception`, so an unrefundable payment used to reach the console
        // as a 500 rather than as Mollie's own sentence in the form.
        try {
            // Mollie's own `re_…`, carried back for the reversal row (#247).
            return $this->mollie->refundPayment($payment->external_id, [
                'amount' => [
                    'currency' => $currency,
                    'value' => $amount,
                ],
            ], $this->apiKeyOf($account));
        } catch (MollieException $e) {
            // **Only an answer that rejects the refund is a refusal (#744).**
            // A refusal gives the token's money room back and invites a retry;
            // a connection that broke, a timeout or a 5xx may have come after
            // Mollie carried the refund out, and a retry would pay again
            // (Mollie stamps a new idempotency key per request). Those are
            // "outcome unknown" and keep the reservation.
            //
            // What the SDK throws: `ApiException` (and its 401/403/404/405/422/
            // 429 subclasses) for an HTTP answer, whose status says which
            // kind; `RequestTimeoutException`/`NetworkRequestException`
            // (connection, DNS, timeout, a 408) and `ServerException` (503)
            // for no usable answer. The two authentication exceptions are
            // raised before anything is sent.
            // `getPlainMessage()` is Mollie's own text; `getMessage()` wraps
            // it in a timestamp, the documentation URL and the request body.
            if (! self::rejectedByMollie($e)) {
                throw RefundOutcomeUnclearException::providerSilent(SettlementAccount::PROVIDER_MOLLIE, $e);
            }

            throw ProviderRefusedRefundException::refused(
                SettlementAccount::PROVIDER_MOLLIE,
                $e instanceof MollieApiException ? $e->getPlainMessage() : $e->getMessage(),
                $e,
            );
        }
    }

    /**
     * Mollie answered and said no (a 4xx), or the request never left (no or
     * invalid credentials). Anything else — no answer, a 5xx, an answer the
     * SDK could not read — leaves open whether the refund happened.
     */
    private static function rejectedByMollie(MollieException $e): bool
    {
        if ($e instanceof MollieApiException) {
            return $e->getStatusCode() < 500;
        }

        return $e instanceof MissingAuthenticationException || $e instanceof InvalidAuthenticationException;
    }

    /**
     * Never called for Mollie: settlement truth comes exclusively from the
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
            'Mollie settlement is webhook-driven; nothing may mark a Mollie order paid by hand through this adapter.',
        );
    }

    public function defaultCheckoutLabel(): string
    {
        return __('PayPal, iDEAL, SEPA, cards');
    }

    private function apiKeyOf(SettlementAccount $account): string
    {
        $apiKey = $account->credentials['api_key'] ?? null;

        if ($account->provider !== SettlementAccount::PROVIDER_MOLLIE || ! is_string($apiKey) || $apiKey === '') {
            throw new RuntimeException(sprintf(
                'Settlement account [%s] is not a connected Mollie account.',
                $account->id,
            ));
        }

        return $apiKey;
    }
}
