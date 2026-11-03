<?php

declare(strict_types=1);

namespace Konventix\Commerce\Enums;

use Konventix\Commerce\Notices\OperationsNotices;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * What triggered a `commerce.operations-notice` (ADR-0048 point 3) —
 * `title`/`detail`/`url` already say everything the mail/in-app body needs,
 * so nothing renders from this today; it exists for a future per-kind
 * treatment on the in-app inbox side, and so the generated TypeScript type
 * is a real union instead of `unknown`.
 *
 * Since 0.37.0 every kind is also a notice type of its own on Messaging's
 * chains (D-NTF-09, ADR-0095, #649 AP5): `commerce.<value>`, registered by
 * `CommerceServiceProvider::registerNoticeTypes()` from the methods below,
 * raised through `Notices\OperationsNotices` — never by sending to the role
 * holders directly. The operator chooses per type who hears about it and
 * when; without a choice the default chain of D-NTF-06 applies.
 */
#[TypeScript]
enum OperationsNoticeKind: string
{
    case StockExhausted = 'stock-exhausted';
    case PaymentFailed = 'payment-failed';

    /**
     * `commerce:reconcile-payments` (#71) found a payment the webhook never
     * reported and corrected it. Distinct from the settlement events the
     * correction itself raises: this one says the *notification path* is
     * lossy, which is an operations fact rather than a money fact.
     */
    case PaymentReconciled = 'payment-reconciled';

    /**
     * ADR-0057 point 8: a reversal became final — a Rücklastschrift on
     * arrival, a dispute on loss. The receivable revived and the order is
     * waiting for the money again.
     */
    case PaymentReversed = 'payment-reversed';

    /**
     * ADR-0057 point 8: the provider withholds the money and has not
     * decided. Nothing downstream moves; evidence is filed in the
     * provider's own dashboard (ADR-0039 point 5), which is why this
     * notice exists at all.
     */
    case DisputeOpened = 'dispute-opened';

    /**
     * ADR-0057 point 9 / #6: a PSP success arrived for an order the
     * checkout-grace sweep had already cancelled. The money moved and the
     * order cannot take it; what happens next is the operator's decision.
     */
    case PaymentUnapplied = 'payment-unapplied';

    /**
     * D-REG-15: a registration's quantity was reduced and the money for the
     * removed units could not be sent back — the provider refused, or the
     * refund was refused here. The reduction itself stands (the units, the
     * quota and the admissions are already gone), so nobody is watching the
     * console request that started it: the queued refund is the only thing
     * that failed, and this notice is the only thing that says so.
     */
    case UnitRefundFailed = 'unit-refund-failed';

    /**
     * #231: an expiry sweep cancelled an order without the provider ever
     * confirming what happened to its money — it was unreachable for the
     * whole grace, or it reported the payment as still travelling until the
     * long horizon ran out. The seat had to be released; whether the money
     * moved is now the operator's question, and the answer arrives as
     * unapplied money if it did (ADR-0057 point 9).
     */
    case SweepCancelledUnsettled = 'sweep-cancelled-unsettled';

    /**
     * #295: a provider reported a refund or a dispute against a sale
     * settled outside this instance (an Eventula purchase on the same
     * Stripe account, ADR-0058). `RecordPaymentReversal` records nothing
     * for it and moves nothing, so this notice is the only trace, and the
     * operator settles it in the provider's dashboard.
     */
    case LegacyPaymentReversal = 'legacy-payment-reversal';

    /**
     * #359: a payer chose bank transfer, so a new order now waits for money
     * that a person has to book. Informational; nothing is wrong.
     */
    case DeferredOrderPlaced = 'deferred-order-placed';

    /**
     * D-NTF-08 (#649): an order ended as an abandoned checkout
     * (`Orders\AbandonedCheckouts`). Never a notice of its own by default:
     * the type is delivered as a daily summary (`Notices\AbandonedCheckoutSummary`)
     * that counts them, totals them and names the buyers who keep failing to
     * finish a checkout. An operator may still switch it to a chain.
     */
    case CheckoutAbandoned = 'checkout-abandoned';

    /**
     * The Messaging notice type this kind is raised as (D-NTF-09).
     */
    public function noticeTypeKey(): string
    {
        return 'commerce.'.$this->value;
    }

    /**
     * What the notice is about, as `Notices\CommerceNoticeSubject` answers
     * for it: the order for whatever happened to an order as a whole, the
     * payment for money a provider moved or corrected against one attempt,
     * the variant for a sold-out stock. One page per subject and dedupe key.
     */
    public function subjectType(): string
    {
        return match ($this) {
            self::StockExhausted => OperationsNotices::SUBJECT_VARIANT,
            self::PaymentReconciled,
            self::PaymentReversed,
            self::DisputeOpened,
            self::PaymentUnapplied,
            self::LegacyPaymentReversal => OperationsNotices::SUBJECT_PAYMENT,
            self::PaymentFailed,
            self::UnitRefundFailed,
            self::SweepCancelledUnsettled,
            self::DeferredOrderPlaced,
            self::CheckoutAbandoned => OperationsNotices::SUBJECT_ORDER,
        };
    }

    /**
     * The type's name on the chains page (translated there).
     */
    public function label(): string
    {
        return match ($this) {
            self::StockExhausted => 'Product sold out',
            self::PaymentFailed => 'Payment failed',
            self::PaymentReconciled => 'Payment corrected by reconciliation',
            self::PaymentReversed => 'Payment reversed',
            self::DisputeOpened => 'Dispute opened',
            self::PaymentUnapplied => 'Payment without an open order',
            self::UnitRefundFailed => 'Refund for removed units failed',
            self::SweepCancelledUnsettled => 'Order cancelled without an answer from the provider',
            self::LegacyPaymentReversal => 'Reversal of a legacy sale',
            self::DeferredOrderPlaced => 'New prepayment order',
            self::CheckoutAbandoned => 'Abandoned checkouts',
        };
    }
}
