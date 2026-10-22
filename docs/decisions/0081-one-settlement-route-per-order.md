# ADR-0081: One settlement route per order

**Status:** accepted (2026-10-08; design
`docs/superpowers/specs/2026-10-08-settlement-route-per-order-design.md`).
Amends ADR-0080 (point 3 is withdrawn before it ships); refines ADR-0071
point 7 and ADR-0047 point 4. Point 3's refusal also covers a cart whose
lines share no payment method (ADR-0091, planned for 0.35.0).

## Context

Whether an order may still be paid, and whether a sweep may cancel it, was
decided in several places from different facts: the brand's current
settlement accounts, a pending deferred payment, an invoice, a value carried
on an event and never stored. A brand that connected a hosted account later
turned orders that were waiting for a person into orders a clock cancels
(#438). Cancellations reported themselves three ways, a confirmed
registration whose cart line lapsed could no longer be paid, and a cancelled
registration could still be.

## Decision

1. **The route is recorded on the order** as its open payment row (hosted,
   `bank_transfer`, `on_site`, legacy `manual`) or its invoice. Brand
   configuration decides only what is offered at the moment of choice.
2. **One clock rule:** a pending order is on the clock exactly when it has
   no open person-settled payment and no invoice. Sweeps, pay pages and mails
   read only the order.
3. **"Pay as instructed" is withdrawn** (ADR-0080 point 3). Bank transfer and
   on-site cover settling outside a hosted checkout; `manual` is a person's
   console booking, not a payer's option. A brand with no selectable account
   cannot check out paid items; its organizers are warned.
4. **Every automatic cancellation emits `OrderCancelled`** with a reason (and
   `OrderLineCancelled` per line for a cart order).
5. **A confirmed registration is a commitment, not a hold:** when its payable
   lapses it stays confirmed and its registrant can pay again; a provisional
   one is cancelled. Ending a registration withdraws its open payable.

### Alternatives rejected

**Keep the brand-level predicate and document the edge.** The edge is a
payer losing a place they may already have paid for by transfer.

**Add `manual` to `DEFERRED_PROVIDERS`.** That constant carries about twenty
unrelated meanings (bank details, Rechnung at placement, seat pick); the
clock needs its own narrow list.

## Consequences

- Legacy pending orders without a payment row at brands without a hosted
  checkout get a pending `manual` row by migration, freezing today's answer.
- Coupons (ADR-0079) release on `OrderCancelled` and a whole refund only.
- `registrations.cart_hold_expires_at` is mail-only; Registration gains
  `payable_lapsed_at`.
