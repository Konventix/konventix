# ADR-0091: A ticket type chooses its payment methods, and invoice is one of them

**Status:** accepted (2026-10-22, operator decisions; decision log Round 12,
D-REG-32, D-COM-36 … D-COM-39; design at
docs/superpowers/specs/2026-10-22-payment-methods-design.md). Amends ADR-0046,
ADR-0071, ADR-0080 point 2 and ADR-0081 point 3. Keeps ADR-0004, ADR-0017 and
ADR-0066 point 3 (Commerce never reads a `RegistrationType`), ADR-0047 point 4
(one order per checkout) and D-CPL-07 (two-step checkout).

## Context

Today the payer of a paid ticket sees every account the brand has connected
(ADR-0046) — card through Stripe, Mollie or Unzer, bank transfer, payment at
the entrance (ADR-0071) — as one "Continue — :account" button each, with
nothing chosen in advance (`cart/Show.vue`, `pay/Show.vue`). Only the brand
decides what is offered. The operator wants the ticket type to decide too: an
exhibitor package payable only by invoice, a door-only ticket, a weekend pass
without the entrance option — and a default the checkout already has ticked.

Invoice is not an account. It is a settlement axis value of the type
(`RegistrationSettlement::Invoice`): `RegistrationSettlementRequested` with
`settlement: invoice` makes Commerce place a **direct order** with a Rechnung
at placement, payment terms (`terms_days`) and the dunning ladder
(`CreateOrderOnSettlementRequested` → `PlaceOrderFromSettlementRequest`,
ADR-0080 point 2), and the registration form demands a full billing party.
The payer never chooses it. ADR-0071 rejected "Vorkasse as the invoice
settlement" because every transfer order would become a receivable with a
dunning ladder "only for registrations, never for carts".

Commerce may not read `RegistrationType` (ADR-0004, ADR-0017, ADR-0066 point
3): whatever the type says must travel as scalars, the way the sales window
(`saleStartsAt/EndsAt`) and the binding context already do.

## Decision

1. **A ticket type enables a list of payment methods.**
   `registration_types.payment_methods` holds keys from
   `SettlementProviders::CONNECTABLE` (`stripe`, `mollie`, `unzer`,
   `bank_transfer`, `on_site`) **plus `invoice`**; `manual` and `none` are
   never payer-facing and never listed. **An empty list means every method
   the brand offers** — the accounts, not invoice — which is exactly today's
   behaviour. The list is not a frozen axis (`GuardsTypeConfiguration` leaves
   it editable); it is snapshotted on every settlement request, so a change
   reaches the checkouts requested after it and never a line already in a
   cart or an order already placed.

2. **Invoice becomes one option in that list.** The type editor's settlement
   axis reads *free / paid / external*, and "paid" carries the list.
   `RegistrationSettlement` keeps its four stored values, now derived on
   save: a list that is exactly `[invoice]` stores `invoice`, any other paid
   list stores `instant`. So:
   - **Invoice as the only option** is today's organiser-only invoice mode,
     unchanged in every path: billing party on the form, the direct order
     (ADR-0080 point 2 holds for it), the Rechnung at placement with the
     type's `terms_days`, dunning, the gate as configured.
   - **Invoice among other options** puts the line in the cart like every
     `instant` line. Choosing invoice at checkout requires a complete billing
     address, places the order with a Rechnung at placement due placement
     plus `terms_days` (the shortest of the lines'), and leaves the money to
     the dunning ladder: an invoiced order has no payment window
     (`PaymentWindow`, ADR-0081 point 2 unchanged). It is a **deferred
     settlement** in ADR-0071's sense: Commerce emits
     `OrderSettlementDeferred`/`OrderLineSettlementDeferred` with `provider =
     invoice` and `settlementAccountId` null (widened to nullable), so
     Registration waits under the type's own gate — with `on_payment` the
     tickets come when the invoice is booked paid — and seats and rows are
     kept as for a transfer.
   - ADR-0071's rejected alternative stays rejected: bank transfer is still
     Vorkasse without dunning and never an invoice. What no longer holds is
     its premise "invoice only for registrations, never for carts": an
     invoice may now settle a cart whose lines all allow it — registration
     lines only, because no product line ever allows invoice.

3. **A default, pre-selected.** The brand sets a default payment method
   (`commerce_brand_settings.default_payment_method`, one of the connectable
   providers, on `CommerceBrandSettingsCard`); a type may override it with
   one of its own list (`registration_types.default_payment_method`, invoice
   allowed). Step one of the checkout (D-CPL-07) becomes **one choice list
   with the default checked and one Continue** instead of a button per
   account (ADR-0046 amended). `ChoosesSettlementAccount` remembers a method
   key — an account id or `invoice` — per checkout target as today; a pay
   page with one offered method still skips step one, and the cart still
   shows its basket.

4. **A mixed cart offers the intersection.** The offer is the brand's
   payer-selectable accounts, narrowed by each live line's list (a product
   line, and a line whose list is empty, allow every account but not
   invoice), then by the existing narrowings of `OfferedSettlementAccounts`
   (no `on_site` for products only, D-COM-35's pickup transfer limit);
   invoice is offered only when every line allows it. The default is the
   type default the lines agree on among the offered methods (a line
   without one is neutral; the default most lines name wins; a tie goes to
   the brand default when it is among the tied, else to offer order —
   operator, 2026-10-23), else the brand default if offered, else the first
   offered. **An
   empty intersection is refused with a hint** naming the items and what
   each allows, so the payer can pay them separately — the "no selectable
   account" path of ADR-0081 point 3, which now also covers this case. One
   order per checkout (ADR-0047 point 4) and one route per order (ADR-0046,
   ADR-0081 point 1) are unchanged. The pay pages of an existing order apply
   the order lines' snapshots the same way.

5. **The type's choice travels as scalars.** `RegistrationSettlementRequested`
   gains trailing `paymentMethods: ?list<string>` and `defaultPaymentMethod:
   ?string` (null: no narrowing, so an old payload replays as today), which
   Commerce stores on `cart_lines` and `order_lines` with the line's
   `terms_days`. The type editor learns the brand's methods through a
   Platform contract Commerce binds (`Pricing\PaymentMethodCatalogue`:
   key, label, connected), never from Commerce's tables. Policy bindings keep
   their meaning: the `settlement_provider` binding kind gains the key
   `invoice`, and a binding on a provider a type does not allow simply never
   matches, because that provider never reaches step two for it.

### Alternatives rejected

**Invoice as a settlement account** (a connectable `invoice` row). It would
put invoice in ADR-0046's account list for every brand and need an adapter
for something that hosts nothing and settles nothing itself. Rejected: an
invoice is a route of the order (ADR-0081 point 1 already records "its
invoice"), not an account.

**Renaming the settlement axis** (`instant` → `paid`, `invoice` retired).
Cleaner words, but every payload, projection and test that carries
`settlement` would change, and Commerce branches on it today. Rejected for a
derived stored value that keeps the wire as it is.

**Splitting a mixed cart into several orders.** It would avoid the refusal,
but break one order per checkout and one route per order, and turn a single
payment into several. Rejected; the payer is told which items to pay apart.

**Commerce reading the type's list.** Forbidden (ADR-0004, ADR-0017).

## Consequences

- Registration: two columns on `registration_types`, the derived settlement,
  the editor's method picker over `PaymentMethodCatalogue`, `terms_days`
  shown whenever invoice is enabled, two trailing fields on
  `RegistrationSettlementRequested`; existing types migrate unchanged
  (`invoice` → list `[invoice]`, everything else → empty list).
- Commerce: `default_payment_method` on the brand settings; the lists and
  `terms_days` on cart and order lines; `OfferedSettlementAccounts`
  intersects and resolves the default; the invoice route of
  `PlaceOrderFromCart` with `IssueInvoiceAtPlacement`; `OrderSettlementDeferred`
  with `provider = invoice` and a nullable account id; the choice list in
  `cart/Show.vue`, `pay/Show.vue` and `pay/Order.vue`; the `invoice` key for
  policy bindings.
- ADR-0046's "a button per live account" is now a pre-selected choice list
  narrowed per line; ADR-0071 gains invoice as a deferred route; ADR-0080
  point 2 holds only for invoice-only types; ADR-0081 point 3's refusal
  covers an empty intersection.
- A row ticket (ADR-0090) on any of these routes keeps its row from
  placement without a clock unless it waits for a cart checkout.
