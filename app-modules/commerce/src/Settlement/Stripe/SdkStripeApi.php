<?php

declare(strict_types=1);

namespace Konventix\Commerce\Settlement\Stripe;

use Illuminate\Support\Str;
use RuntimeException;
use Stripe\Exception\InvalidRequestException;
use Stripe\PaymentIntent;
use Stripe\StripeClient;

/**
 * The real `StripeApi`: a thin pass-through to the Stripe SDK, built on a
 * `StripeClient` instance (never the deprecated global key). Deliberately
 * close to free of logic; everything decidable about *what a provider
 * answer means* lives in `StripeSettlementAdapter` or its callers, tested
 * against a fake of the interface instead of this class. The one exception
 * is exception translation itself (#286): only this file may `use
 * Stripe\Exception\…`, so a vendor failure that is actually a definite
 * answer — "this session does not exist" — is turned into a plain
 * exception here, the same way a session without a hosted URL already
 * became a `RuntimeException` below rather than an SDK oddity leaking out.
 *
 * The client carries this instance's own secret key
 * (`CommerceServiceProvider`'s binding, resolved by `StripeCredentials`),
 * and every call below is made on that account — no `stripe_account`
 * request option anywhere, because there is no connected account to act on
 * (ADR-0058).
 *
 * Both writes carry an idempotency key (0.24.0). The client retries a
 * failed network attempt once (`PspTimeouts`), and the SDK reuses whatever
 * key the request carries for that retry — but it only invents one itself
 * when the deprecated *global* retry count is set, never for a per-client
 * count like ours.
 *
 * A refund's key is derived from its parameters, which name the payment
 * intent, the amount and which refund of the payment this is
 * (`StripeSettlementAdapter::refund()`'s metadata). So it survives more than
 * the SDK's own retry: an operator who presses refund again after a timeout
 * left nothing recorded sends the same key, and Stripe answers with the
 * first refund (for 24 hours, Stripe's key lifetime) instead of sending the
 * money twice.
 *
 * A checkout session's key is per call. The descriptor fallback in
 * `StripeSettlementAdapter` sends a second, different session request,
 * which Stripe would refuse under the first one's key, and a payer who
 * starts checkout again is making a new attempt that should get a new
 * session — what it must not do is make two for one request, which the
 * per-call key already prevents.
 */
final class SdkStripeApi implements StripeApi
{
    public function __construct(
        private readonly StripeClient $client,
    ) {}

    /**
     * @param  array<string, mixed>  $params
     */
    public function createCheckoutSession(array $params): StripeCheckoutSession
    {
        $session = $this->client->checkout->sessions->create($params, ['idempotency_key' => (string) Str::uuid()]);

        if ($session->url === null) {
            throw new RuntimeException(sprintf(
                'Stripe returned checkout session [%s] without a hosted payment URL.',
                $session->id,
            ));
        }

        return new StripeCheckoutSession(id: $session->id, url: $session->url);
    }

    /**
     * @param  array<string, mixed>  $params
     */
    public function createRefund(array $params): string
    {
        return $this->client->refunds->create($params, ['idempotency_key' => self::refundIdempotencyKey($params)])->id;
    }

    /**
     * The same parameters, the same key — see the class comment.
     *
     * @param  array<string, mixed>  $params
     */
    public static function refundIdempotencyKey(array $params): string
    {
        return 'konventix-refund-'.hash('sha256', json_encode(self::sortedRecursively($params), JSON_THROW_ON_ERROR));
    }

    /**
     * @param  array<array-key, mixed>  $values
     * @return array<array-key, mixed>
     */
    private static function sortedRecursively(array $values): array
    {
        ksort($values);

        return array_map(fn (mixed $value): mixed => is_array($value) ? self::sortedRecursively($value) : $value, $values);
    }

    /**
     * Two list calls, both filtered by the intent — the cheapest way to ask
     * "did anything take this money back?" (#235). Neither list is paged:
     * one payment intent carries at most a handful of disputes and refunds,
     * and a page of a hundred is far more than any real payment has.
     *
     * @return array{
     *     disputes: list<array{id: string, status: string, amount: int, currency: string, reason: ?string, fee: ?int, created: ?int}>,
     *     refunds: list<array{id: string, amount: int, currency: string, reason: ?string, charge: ?string, created: ?int}>,
     * }
     */
    public function fetchPaymentIntentReversals(string $paymentIntentId): array
    {
        $disputes = [];

        foreach ($this->client->disputes->all(['payment_intent' => $paymentIntentId, 'limit' => 100])->data as $dispute) {
            $fee = $dispute->balance_transactions[0]->fee ?? null;

            $disputes[] = [
                'id' => $dispute->id,
                'status' => $dispute->status,
                'amount' => (int) $dispute->amount,
                'currency' => (string) $dispute->currency,
                // Typed non-null by the SDK, unlike a refund's reason.
                'reason' => $dispute->reason,
                'fee' => is_int($fee) ? $fee : null,
                'created' => $dispute->created,
            ];
        }

        $refunds = [];

        foreach ($this->client->refunds->all(['payment_intent' => $paymentIntentId, 'limit' => 100])->data as $refund) {
            $refunds[] = [
                'id' => $refund->id,
                'amount' => (int) $refund->amount,
                'currency' => (string) $refund->currency,
                'reason' => is_string($refund->reason) ? $refund->reason : null,
                // The charge the refund belongs to, so the catch-up can tell
                // that `charge.refunded` already recorded this money under
                // the charge id (fix round 1, review finding 3).
                'charge' => is_string($refund->charge) ? $refund->charge : null,
                'created' => $refund->created,
            ];
        }

        return ['disputes' => $disputes, 'refunds' => $refunds];
    }

    /**
     * The intent is expanded rather than left as an id: a delayed
     * notification method (SEPA, bank transfer) completes the session while
     * it is still `unpaid`, and only the intent's own status distinguishes
     * "still processing" from "the attempt was refused" — the fact
     * `checkout.session.async_payment_failed` would have carried.
     *
     * A session Stripe no longer holds — "No such checkout.session", the
     * `resource_missing` error code — is a definite answer, not a transport
     * failure, so it is translated into `StripeSessionNotFoundException`
     * rather than left as the SDK's `InvalidRequestException` (#286). Any
     * other invalid-request error is a real fault and travels on unchanged.
     *
     * @return array{status: string, payment_status: string, payment_intent: ?string, payment_intent_status: ?string}
     *
     * @throws StripeSessionNotFoundException when Stripe no longer holds the session.
     */
    public function fetchCheckoutSession(string $sessionId): array
    {
        try {
            $session = $this->client->checkout->sessions->retrieve(
                $sessionId,
                ['expand' => ['payment_intent']],
            );
        } catch (InvalidRequestException $exception) {
            if ($exception->getStripeCode() !== 'resource_missing') {
                throw $exception;
            }

            throw StripeSessionNotFoundException::forSession($sessionId, $exception);
        }

        $intent = $session->payment_intent;

        return [
            // The SDK types `status` nullable (a session that has not been
            // categorised yet); `payment_status` is always one of `paid`,
            // `unpaid`, `no_payment_required`.
            'status' => $session->status ?? 'unknown',
            'payment_status' => $session->payment_status,
            // Expanded it is the object; a session Stripe declined to
            // expand still carries the plain id, which is what a refund
            // needs.
            'payment_intent' => $intent instanceof PaymentIntent ? $intent->id : (is_string($intent) ? $intent : null),
            'payment_intent_status' => $intent instanceof PaymentIntent ? $intent->status : null,
        ];
    }

    /**
     * Not idempotency-keyed: expiring a session twice is refused by Stripe
     * on the second call, which the caller logs and ignores.
     */
    public function expireCheckoutSession(string $sessionId): void
    {
        $this->client->checkout->sessions->expire($sessionId);
    }
}
