# ADR-0079: Coupons are line allowances, and the cart carries them

**Status:** accepted (2026-10-08; implemented in 0.23.0, #440; design
`docs/superpowers/specs/2026-10-07-coupons-design.md`). Reverses the
ROADMAP's "the cart carries no vouchers" (second build order, tranche 3);
builds on D-COM-02 (Registration owns access, Commerce owns price) and
ADR-0017 (Registration declares, Commerce computes and snapshots).

## Context

Organisers need discount codes — shared, generated single-use, and
personalised to an account — on registrations and shop products. Commerce
has no discount concept: every amount (tax calculation, invoice and credit
note documents, Stripe line items, unit refunds, the bookkeeping buckets)
assumes a line costs `unit_amount_net × quantity`, and money columns hold
whole cents. LanCore's voucher was a loose string on the cart with a bare
counter, no redemption record and no reversal on refund.

Three ways to record a discount were weighed: a separate negative line per
code and rate (Stripe Checkout refuses negative line items, Registration's
per-line settlement events would carry the undiscounted amount, every
partial credit note would have to split the negative line); overwriting the
unit price (the invoice can no longer show the discount, and a per-order
amount spread over units needs sub-cent prices); and an allowance on each
line.

## Decision

- **A discount is a line allowance.** `order_lines.unit_amount_net` stays
  the list price — what was offered — and `discount_net` records what
  coupons took off; `line_net` is what was charged. `order_line_discounts`
  says which redemption took how much from which line. The Factur-X line
  allowance (BG-27, reason code 95) is the document form.
- **Everything downstream reads `line_net` / `line_gross`,** which is why
  Stripe, `OrderLineSettled`, `OrderPaid` and the bookkeeping export need no
  change. Unit-based credits switch from `unit_amount_net × units` to the
  units' share of `line_net`, the last unit taking the remainder.
- **Coupon, not voucher.** "Coupon" is a price reduction; "Voucher" is
  reserved for stored-value gift vouchers, which will be a payment method,
  not a price change. `commerce.manage-vouchers` becomes
  `commerce.manage-coupons`.
- **The cart carries codes** (`cart_coupon_codes`) and the use is reserved
  when the order is placed; `invoice`-settled registration types reserve at
  submission through a Platform contract (`CouponQuote`) that Commerce binds.
- **Every redemption is a row** with a lifecycle (`reserved`, `spent`,
  `released`); a use returns when the brand keeps no money from the order.
- **A €0 order settles without a provider** (payment method `none`:
  `SettlementAccount::PROVIDER_NONE = 'none'`, labelled "No payment needed";
  not the `null` test provider), since
  a 100 % coupon creates an order where a free registration type does not
  (ADR-0026 unchanged).

## Consequences

- Credit notes gain `credit_note_lines.discount_net`; the unit-credit rule
  changes in `ResolveCreditNoteLines` and
  `RefundUnitsOnRegistrationQuantityReduced`.
- Registration lines are matched by the `event_id` and
  `registration_type_ids[0]` `RequestSettlement` already writes into
  `binding_context`; no new key.
- Revenue is booked net of discounts; a separate discount account in the
  bookkeeping export is not provided.
- Gift vouchers, when they come, reuse the code field and throttling and
  nothing of the pricing.
