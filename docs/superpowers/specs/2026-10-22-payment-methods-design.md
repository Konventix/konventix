# Payment methods per ticket type — design

> Written 2026-10-22 from the operator's decisions of the same day (decision
> log Round 12, D-REG-32, D-COM-36 … D-COM-39; ADR-0091). Release 0.35.0,
> slices #616 … #618, independent of the row-ticket slices. Ships on
> `feat/0-35-0-plan-rows` with the rest of the 0.35.0 design.

## 1. What this builds

1. A ticket type picks **which payment methods** its buyers may use, from
   the brand's connectable providers plus **invoice**; nothing picked means
   everything the brand offers, as today.
2. **Invoice is one of those methods.** A type that allows only invoice is
   today's invoice type; a type that allows invoice beside card or transfer
   lets the buyer choose it at checkout.
3. **A default, ticked in advance.** The brand sets one, a type may
   override it, and the checkout's first step becomes one choice list with
   the default checked and one Continue.
4. **Mixed carts** offer what every line allows, or refuse with a sentence
   naming what to pay separately.

## 2. What already exists (verified 2026-10-22 on origin/develop 27eff9fc)

- **Accounts.** `SettlementProviders::CONNECTABLE` = `stripe`, `mollie`,
  `unzer`, `bank_transfer`, `on_site`; `manual` is the operator's console
  booking and never offered. `OfferedSettlementAccounts` answers
  `forBrand()`, `displayForCart()`, `forCart()`, `forOrder()`: live and
  payer-selectable accounts (hosted or deferred adapters), narrowed by two
  rules — no `on_site` when every live line is a product, no `bank_transfer`
  for goods collected at the event once a transfer could not be due the day
  before (D-COM-35, `PickupTransferLimits`).
- **Checkout** (D-CPL-07, two steps). Step one lists the accounts as one
  "Continue — :account" button each (`cart/Show.vue` ~510–526,
  `pay/Show.vue` ~302–325, `pay/Order.vue`); the choice is held in the
  session per checkout target (`ChoosesSettlementAccount`); a pay page with
  one offered account skips to step two (`CheckoutController.php` ~145,
  ~408), the cart always shows its basket. Step two lists the legal texts
  bound to the chosen provider (`settlement_provider` binding kind,
  `SettlementProviderTargetProvider`, options from the adapter registry).
- **Invoice.** `RegistrationSettlement` = `free|instant|invoice|external`.
  `CreateOrderOnSettlementRequested` puts an `instant` request in the cart
  (ADR-0080 point 2) and anything else — `invoice` — on a direct order
  (`PlaceOrderFromSettlementRequest`), Rechnung at placement
  (`IssueInvoiceAtPlacement`) with the type's `terms_days` (default 14),
  dunning (`RunDunningSweep`, `InvoiceOverdue`). The registration form
  demands a full billing party for an invoice type
  (`SubmitRegistration::guardBillingParty()`); the cart checkout demands an
  address only above the small-amount threshold (`PlaceOrderFromCart::
  guardBillingAddress()`, #4). `PaymentWindow`: an invoiced order has no
  window; ADR-0081 point 2 keeps it off every clock.
- **Payload.** `RegistrationSettlementRequested` carries `settlement`,
  `billingParty`, `lines`, `priceDisplay`, `termsDays`, `requestKey`,
  `saleStartsAt/EndsAt`, `bindingContext`, `payAgain`; Commerce copies the
  window and the binding context onto `cart_lines` and order lines.
- **Brand settings.** `commerce_brand_settings` holds
  `reversal_repayment_days`, edited on `CommerceBrandSettingsCard.vue` on the
  brand page.
- **Deferred settlement** (ADR-0071). `OrderSettlementDeferred` carries
  `provider` and a non-null `settlementAccountId` and `dueOn`; Registration
  records `settlement_deferred_via` and announces
  `RegistrationAwaitingDeferredSettlement`.

## 3. Registration: the type's list (#616)

- `registration_types.payment_methods` (json list, default `[]`) and
  `default_payment_method` (nullable string). Validation: keys from
  `CONNECTABLE` plus `invoice`, distinct; the default, when set, is in the
  list (or, with an empty list, any connectable provider — never invoice,
  which an empty list does not include).
- **The settlement axis** in the editor: *free / paid / external*. "Paid"
  shows the method picker (checkboxes in `CONNECTABLE` order, then
  "Invoice"), the default select, and `terms_days` whenever invoice is
  ticked. Saving derives `settlement`: list exactly `[invoice]` → `invoice`,
  any other paid list → `instant`. `GuardsTypeConfiguration` does **not**
  freeze the list or the default; it keeps freezing what it freezes (a
  change from paid to free stays a frozen settlement change).
- **Options** come from `Platform\Pricing\PaymentMethodCatalogue::forBrand(
  brandId): list<{key, label, connected}>`, bound by Commerce
  (`ProviderLabels`, the brand's live accounts; invoice always present, never
  "connected"); default binding `NoPaymentMethodCatalogue` lists the keys
  without labels. A method the brand has not connected may be ticked and is
  marked "not connected — not offered until it is".
- **Migration:** `invoice` types get `["invoice"]`, every other type `[]`.
  Nothing else changes for an existing type.
- **Billing.** An invoice-only type keeps `guardBillingParty()` on the form.
  A type with invoice among others asks for the address at checkout, only
  when invoice is chosen (§6).
- **Payload.** `RegistrationSettlementRequested` gains trailing
  `paymentMethods: ?array` and `defaultPaymentMethod: ?string`, set from the
  type at the moment of every request — submission, confirmation, waitlist
  conversion, amendment delta, "Pay now" (`RequestSettlementAgain`). An
  empty list travels as null (no narrowing).

## 4. Commerce: storage and the offer (#616, #618)

- `cart_lines` and `order_lines` gain `payment_methods` (json, nullable),
  `default_payment_method` (nullable) and `terms_days` (nullable), copied
  from the request by `PlaceRegistrationLineInCart` and onward to the order
  line at placement, like the sales window. Product lines carry none.
- `OfferedSettlementAccounts` returns **offered methods**
  (`OfferedMethodData { key, accountId?, label }`) instead of bare accounts:
  1. the brand's payer-selectable accounts;
  2. intersected with each live line's list — a null list allows every
     account and not invoice;
  3. the existing narrowings (products-only → no `on_site`; D-COM-35);
  4. `invoice` appended when every live line lists it.
  `forOrder()` does the same over the order's lines, so "Pay now" and the pay
  link offer what the checkout offered.
- **Default** (`DefaultMethod::for(lines, offered, brandSettings)`): the
  type default the lines agree on among the offered methods (a line without
  one is neutral; most lines win; a tie goes to the brand default when it is
  among the tied, else to offer order — operator, 2026-10-23); else the brand's `default_payment_method` if offered; else the
  first offered (`CONNECTABLE` order, invoice last). A single-line cart is the
  first rule.
- **Empty offer** → the refusal ADR-0081 point 3 already shows for "no
  selectable account", with a sentence that names the lines and what each
  allows ("'Aussteller-Paket' can only be paid by invoice, 'Getraenke' not by
  invoice — check them out separately"), computed from the lines' lists; the
  Continue control is absent. A brand with no account at all keeps today's
  sentence.

## 5. The choice list (#617)

- **Brand default:** `commerce_brand_settings.default_payment_method`
  (nullable, a connectable key), a select on `CommerceBrandSettingsCard.vue`
  listing the brand's connected providers; disconnecting the account leaves
  the value and it simply stops matching.
- **Step one** on `cart/Show.vue`, `pay/Show.vue` and `pay/Order.vue`: a
  `fieldset` with a `legend` ("How do you want to pay?") and one radio per
  offered method (the account's `checkout_label` or the adapter default, the
  icon beside the word, never colour alone), the default checked, one
  "Continue" button posting the chosen key to the existing `…/choose`
  routes. Keyboard: arrows move, space selects, Continue is the next tab
  stop; the radio group carries the deadline and status text by
  `aria-describedby` as the buttons did. `ChoosesSettlementAccount`
  remembers a **method key** (account id or `invoice`) and validates it
  against the offer at step two and at start.
- **One offered method:** the pay pages skip to step two as today; the cart
  shows the single method as text beside its Continue.
- Step two and the start are unchanged apart from the invoice route (§6).

## 6. Invoice chosen at checkout (#619)

- **Billing address.** Choosing invoice requires a complete billing party
  (name, address line, postal code, city, country; VAT id optional) at step
  two, whatever the total — the `guardBillingAddress()` refusal shape, keyed
  to the field.
- **Placement.** `PlaceOrderFromCart` (and the pay pages' start) with route
  `invoice`: no payment row, `IssueInvoiceAtPlacement` with the due date
  placement + `terms_days` — the **shortest** of the lines' (§10, Q3) —
  the invoice mail, and `OrderSettlementDeferred` /
  `OrderLineSettlementDeferred` with `provider = invoice`,
  `settlementAccountId = null` (the property becomes nullable; Registration's
  listener does not read it) and `dueOn` = the due date. The checked-out
  cart's sweep and `PaymentWindow` already leave an invoiced order alone.
- **Registration** records `settlement_deferred_via = invoice` and announces
  `RegistrationAwaitingDeferredSettlement` as for a transfer; the type's gate
  decides confirmation — `on_payment` confirms when the invoice is booked
  paid (`MarkInvoicePaid`/`BookPayment` → `OrderPaid`), `on_submit` and
  `on_approval` have confirmed already. Seats and rows are kept as for a
  transfer (ADR-0071 point 4, ADR-0090).
- **Unpaid** invoices follow the dunning ladder; ending one stays a person's
  act (credit note on cancellation, `CancelsAnUnpaidOrder`), never a sweep.
- **Policies:** `SettlementProviderTargetProvider` lists `invoice` beside the
  registered adapters, so payment-terms texts can be bound to it; step two
  resolves texts with `settlement_provider = invoice`.

## 7. Boundaries and what is amended

- Commerce never reads `RegistrationType`: the list, the default and the
  terms travel on `RegistrationSettlementRequested` and live on the lines
  (ADR-0004, ADR-0017, ADR-0066 point 3).
- ADR-0046: a choice list per order, narrowed by its lines, default checked;
  "one account per order" reads "one route per order" (ADR-0081 point 1).
- ADR-0071: invoice joins bank transfer and the entrance as a deferred route
  (without an account); its rejection of "Vorkasse as invoice" stands.
- ADR-0080 point 2: the direct invoice order remains only for invoice-only
  types.
- ADR-0081 point 3: the refusal covers an empty intersection.
- ADR-0047 point 4 (one order per checkout): unchanged.
- D-CPL bindings on `settlement_provider` × `registration_type`: unchanged in
  meaning; an excluded provider never reaches step two.

## 8. Testing

Registration: list validation, derived settlement both ways, migration,
payload fields on every request path, editor with an unconnected method.
Commerce: the offer per line and in mixed carts (products, empty lists,
invoice on all or some lines, the two narrowings), the default rules, the
refusal text, step one's radios with the default checked (feature test and
vitest), single-method skip, invoice route (address demanded, Rechnung with
the shortest terms, deferred event without an account, no sweep), `forOrder`
on "Pay now", the `invoice` binding option. Pay pages' a11y (fieldset,
legend, keyboard) in vitest; `DryRunTest` with a demo type limited to
invoice and one to card.

## 9. Slices

| Slice | Contents | Needs | Parallel with |
|---|---|---|---|
| #616 | type list and default, derived settlement, migration, `PaymentMethodCatalogue`, payload, line storage | — | row slices |
| #617 | brand default, choice list on cart and pay pages, method key in `ChoosesSettlementAccount`, default resolution for one line | #616 | #618 |
| #618 | intersection in `OfferedSettlementAccounts` (cart and order), mixed-cart default, refusal hint | #616 | #617 |
| #619 | invoice as a checkout route: address, Rechnung with terms, deferred event, policy key | #617, #618 | — |

#617 and #618 touch `OfferedSettlementAccounts` and the cart page from two
sides: #618 owns the class, #617 the page; whichever lands second rebases.

## 10. Interpretations to confirm

- **Q1 Snapshot.** The list is taken when the settlement is requested: a
  line already in a cart keeps the list it came with.
- **Q2 Gate.** Invoice chosen at checkout waits under the type's gate: with
  `on_payment` the tickets come when the invoice is paid. An organiser who
  wants tickets on invoice sets `on_submit` or `on_approval`, as invoice types
  do today.
- **Q3 Terms.** Several invoice lines in one cart: the shortest `terms_days`.
- **Q4 Empty list** means the brand's accounts and not invoice; the brand
  default is one of the connectable providers, never invoice.
- **Q5 Unconnected methods** may be ticked on a type and are offered once the
  brand connects them.
- **Q6 Fallback order** for "the first offered": `CONNECTABLE` order, invoice
  last.

## 11. Out of scope

Splitting a cart into several orders, methods per product, a surcharge or
discount per method, method lists on amendments other than the type's,
choosing the PSP's own method (card versus PayPal) on our side (ADR-0046),
invoice for shop products.
