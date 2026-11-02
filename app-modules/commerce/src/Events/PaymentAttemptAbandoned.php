<?php

declare(strict_types=1);

namespace Konventix\Commerce\Events;

/**
 * A payment attempt ended without anybody trying to pay and failing
 * (D-CHK-02, issue #649): the payer closed the hosted page, the PSP session
 * ran out, or the payer started a newer session for the same order. **A
 * checkout that was abandoned is not a payment failure**, so this event is
 * raised *instead of* `PaymentFailed` — never beside it — and nothing that
 * listens to `PaymentFailed` (the payer's "payment failed" mail, the staff
 * notice) hears about it. Before 0.37.0 four abandoned Stripe checkouts on
 * production paged seventeen people 119 times.
 *
 * **Public contract** (SPEC.md "Public contract"). The daily summary of
 * abandoned checkouts (D-NTF-08, slice AP5) counts attempts per payer from
 * it, so the field names and their meaning are stable:
 *
 * - `paymentId`, `orderId`, `brandId` — ULIDs of the attempt, its order and
 *   the order's brand.
 * - `provider` — the attempt's settlement provider (`stripe`, `mollie`,
 *   `unzer`, or `null` for the local development checkout).
 * - `reasonCode` — one of `RecordPaymentFailure::ABANDON_REASONS`:
 *   `checkout_expired` (Stripe session expired), `expired` (Mollie),
 *   `canceled` (Mollie, Unzer: the payer cancelled on the hosted page) or
 *   `superseded` (a newer attempt for the same order started, see
 *   `Settlement\SupersededAttempts`).
 * - `payerUserId` — who owes the order (`orders.payer_user_id`, ADR-0044);
 *   null only for an order that names no payer.
 * - `abandonedAt` — ISO-8601 instant the attempt was closed here (not the
 *   provider's own timestamp).
 * - `amount`, `currency` — what the attempt asked for, the order's gross
 *   at the time (numeric string, two decimals).
 * - `settlementAccountId` — the account the attempt ran through; null where
 *   it had none.
 *
 * The *order* ending as an abandoned checkout is a separate fact with its
 * own signal: `OrderCancelled` with reason
 * `Orders\AbandonedCheckouts::REASON` (`checkout_abandoned`), raised by the
 * checkout-grace sweep once the order's last attempt is over. One order may
 * see several of these events and exactly one of those.
 *
 * Raised after commit, never inside the transaction that wrote the row
 * (`.ai/rules/src.md`). Payload is scalars/ULIDs only (ADR-0004).
 */
final readonly class PaymentAttemptAbandoned
{
    public function __construct(
        public string $paymentId,
        public string $orderId,
        public string $brandId,
        public string $provider,
        public string $reasonCode,
        public ?string $payerUserId,
        public string $abandonedAt,
        public string $amount,
        public string $currency,
        public ?string $settlementAccountId,
    ) {}
}
