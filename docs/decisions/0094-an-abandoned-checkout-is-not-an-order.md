# ADR-0094: An abandoned checkout is not an order

**Status:** accepted (2026-11-02, operator interview; decision log Round 20,
D-CHK-01 … D-CHK-07; GitLab #649). Amends ADR-0047 (the cart sweep ends an
unpaid cart order as `abandoned`, not `cancelled`) and ADR-0057 point 9 (the
late success also reaches an `abandoned` order). Builds on ADR-0004, ADR-0048
and ADR-0081. Its operator-facing half is ADR-0095.

## Context

Someone who clicks a ticket type and does not pay is not a customer who
failed. Today that click starts a chain: a `submitted` registration and its
cart line (mail `registration.submitted`), then an order (mail
`commerce.order-confirmation`), then one new PSP session per click on "Pay".
When a session lapses (Stripe `checkout_expired`, Mollie `expired`/`canceled`,
Unzer `canceled`) `RecordPaymentFailure` raises `PaymentFailed`, which mails
the buyer and sends an urgent `commerce.operations-notice` to every holder of
`commerce.manage-products`. The grace sweep (`commerce:expire-carts`, 60 min)
then cancels the order and the registration, and the buyer gets a third mail.

A read-only look at one production instance (2026-10-14 to 2026-11-02) found 26
orders, 22 paid, 4 cancelled, and every one of the four cancellations was an
abandoned Stripe checkout. They produced 119 operator mails and 119 in-app
notices to 17 people. One buyer made four payment attempts in nine minutes
(68 mails); another bought successfully two minutes after an abandon and was
still told an hour later that the first registration was cancelled and a day
later that the payment failed. Removing or switching a ticket type in the cart
also mails "registration cancelled" seconds before the purchase. The pattern is
the one Support had before #464.

## Decision

1. **`abandoned` is its own end state (D-CHK-01).** `OrderStatus::Abandoned`,
   separate from `cancelled`. The grace pass of `ExpireCarts` sets it when the
   order is `pending`, has no successful payment, no invoice and no payment
   booked by a person (ADR-0081), and every payment attempt ended with an
   abandon reason (Stripe `checkout_expired`, Mollie `expired`/`canceled`,
   Unzer `canceled`, `superseded`) or there was none. A real failure (Stripe
   `async_payment_failed`, Mollie `failed`) still ends as `cancelled`. The
   sweep keeps emitting `OrderCancelled` / `OrderLineCancelled`, now with the
   reason `checkout_abandoned`, so coupons, quota and registration release
   exactly as before. Legacy direct registration orders from before ADR-0080,
   swept by `ExpireRegistrationOrders`, keep ending as `cancelled` with
   `payment_window_expired`, because Registration releases the quota only for
   that reason; switching them is a follow-up.

2. **An abandon is not a failure (D-CHK-02).** The abandon reasons raise
   `PaymentAttemptAbandoned` instead of `PaymentFailed`: no buyer mail, no
   operator notice, its own metric. A new session for the same order marks the
   previous attempt `PaymentStatus::Superseded`; for Stripe the session is
   also ended through the API (failure only logged), for Mollie and Unzer it is
   only marked. A later `checkout.session.expired` for it is silent.

3. **No buyer mail for an abandon (D-CHK-03).** `commerce.payment-failed` is
   not sent for abandon reasons, and `registration.cancelled` is not sent for
   `cart_expired` / `cart_line_removed` when the registration was never paid.
   A real failure mails the buyer at most once per order.

4. **No mail before an instant payment (D-CHK-04).** `registration.submitted`
   is skipped when the next step is `pay` (`on_payment` + `instant`), and
   `commerce.order-confirmation` is skipped for hosted PSPs. After payment
   `registration.confirmed` and `commerce.invoice-paid` stay. Invoice, transfer,
   on-site and approval flows are unchanged.

5. **Hidden by default (D-CHK-05).** The admin order list, "My orders" and the
   registration lists hide abandoned checkouts and the never-paid registrations
   the cart ended; the filter "Abandoned checkouts" shows them. Statistics do
   not count them as cancelled; the metric counts them apart.

6. **Kept 30 days, then deleted (D-CHK-06).** A daily job deletes, in Commerce,
   the order, lines, discount lines, payment attempts, cart and cart lines; in
   Registration the matching never-paid registrations, announced as
   `RegistrationPurged`, which Admission, Commerce, Competition, Resources and
   Community answer by deleting their projection rows (ADR-0004). Nothing is
   deleted once money arrived (also unapplied), an invoice or a credit note
   exists. 30 days exceeds the 7-day window of the payment reconciliation
   (`PENDING_MAX_AGE_DAYS`), so no late success meets a deleted order.

7. **Existing data (D-CHK-07).** An idempotent one-off command with `--dry-run`
   moves cancelled cart orders that meet point 1 and have neither invoice nor
   credit note to `abandoned`. On the production instance that is exactly four
   orders.

8. **A late success on an abandoned order (amends ADR-0057 point 9).**
   `RecordPaymentSuccess::announceUnapplied` and
   `ReconcilePayments::TERMINAL_ORDER_STATUSES` treat `abandoned` like
   `cancelled`: the money is recorded as `succeeded` and listed as unapplied.

## Alternatives considered

**Keep `cancelled` and filter on the reason.** Rejected: every list, statistic
and metric would need the same filter, and a real failure would stay
indistinguishable from a lapse at the status level.

**Suppress only the operator notices.** Rejected by the operator: the buyer's
three mails are the same defect, and "cancelled" in their account is false.

**Remind the buyer to finish.** Out of scope (legal review, UWG section 7).

## Consequences

- An unpaid cart order no longer ends as `cancelled` unless a payment really
  failed; anything that counts cancelled orders must decide whether it also
  means `abandoned`.
- A new PSP adapter must map its lapse and cancel codes to the abandon reasons
  and its error codes to failures, and a test pins the mapping per PSP.
- A purge job exists in two modules; a projection added later must listen to
  `RegistrationPurged`.
- The operator's view of abandons is the daily summary of ADR-0095
  (`commerce.checkout-abandoned`), not a notice per abandon.
- Rollout: run the reclassification command per instance, first with
  `--dry-run`, then check that `commerce.operations-notice` no longer comes from
  abandons one week later.
