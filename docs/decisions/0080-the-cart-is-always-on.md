# ADR-0080: The cart is always on

**Status:** accepted (2026-10-08; design
`docs/superpowers/specs/2026-10-08-cart-always-on-design.md`). Amends
ADR-0047 points 1 and 3. Point 3 withdrawn by ADR-0081 before release.
Point 2's direct invoice order holds only for invoice-only types from
ADR-0091 (planned for 0.35.0).

## Context

ADR-0047 made the shop a per-brand Pennant feature, `commerce:shop`,
because Commerce is Core and a module switch was not available. A brand
with the feature off settles `instant` registrations as direct orders and
sells no products; a brand with it on settles them as cart lines. Two
settlement paths for the same registration, chosen by a switch nobody
needs for its own sake, and coupons (ADR-0079) need one place where codes
live: the cart.

## Decision

1. **No shop feature.** `commerce:shop` is retired: its definition, its
   brand-feature catalogue entry, the route middleware and every check.
   The stored Pennant rows are deleted. `commerce:waiting-room` stays a
   per-brand feature.
2. **Every `instant` settlement is a cart line** (ADR-0047 point 3 without
   the condition). `invoice` settlements keep their direct order.
3. **A brand without a payer-selectable account checks out "as
   instructed".** When no hosted or deferred account is offered, the cart
   offers the `manual` provider: the order is placed without a payment,
   booked by a person (`BookManualPayment`), and never swept by the
   checked-out-cart sweep — the same treatment a direct manual order has
   today.
4. **Visibility follows content.** The shop and cart routes need a brand
   (`ensure-brand`), nothing else. The topbar shows "Shop" when the brand
   has a published product and "Cart" when the signed-in person's cart has
   live lines.
5. **One hold rule.** The cart's 20-minute hold applies to every brand
   until checkout; after checkout the order's own window applies.

### Alternatives rejected

**Keep the flag, default it to true.** A switch that no longer changes
anything stays in the console and in every test that toggles it.

**Cart only where an account is selectable.** Keeps two settlement paths
alive for manual-only brands, the case this decision exists to remove.

**Require every brand to connect an account.** An operator action on every
manual-only brand before rollout, for a mode `SettlementAccount` calls a legitimate
permanent choice.

## Consequences

- Brands that had the shop off move from "direct order, 60-minute window"
  to "20-minute cart hold, then the order's window" for new registrations.
- Old direct `instant` orders stay payable and swept by
  `ExpireRegistrationOrders`; that sweep and the order-first pay branch can
  retire once none remain.
- Platform gains `ensure-brand` and an optional `visible` closure on
  `NavigationItem`.
