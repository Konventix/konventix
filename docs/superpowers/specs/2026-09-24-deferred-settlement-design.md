# Deferred settlement: bank transfer (Vorkasse), pay at entrance (Abendkasse) and SumUp as a booking method

**Date:** 2026-09-24 · **Status:** approved in conversation, awaiting written review · **Decisions:** ADR-0071, ADR-0072

## 1. Intent

The operator wants three ways to settle an order that do not go through a
hosted PSP page, all ending in the existing `OrderPaid` path:

1. **Bank transfer (Vorkasse).** The payer chooses it at online checkout,
   receives the brand's bank details, a Verwendungszweck and a GiroCode, and
   transfers the money. The operator sees the money on the bank statement
   and books it in the console.
2. **Pay at entrance (Abendkasse, Vor-Abendkasse).** The payer chooses it at
   online checkout when the brand offers it, holds quota and a seat, and
   pays at the door. Door staff book the payment on a Commerce POS screen;
   the ticket appears only then.
3. **SumUp.** The club owns an Air/3G reader, which has no server API. SumUp
   is a *booking method* with a reference, not an integration.

Decisions taken by the operator on 2026-09-24, recorded here so the design
can be checked against them:

- A pay-at-entrance order holds quota and may pick a seat at once, but no
  ticket exists until the payment is booked. The door must not be able to
  admit an unpaid person. The quota risk of no-shows is accepted by design.
- A bank transfer order holds quota and may pick a seat; no ticket until
  booked.
- Bank details are held **per brand**.
- The Verwendungszweck contains the invoice number, so a bank transfer order
  issues its Rechnung at placement. The invoice carries a GiroCode.
- Operators and brand admins are notified of new open bank transfer orders.
- Reminder mails to the payer are sent only on an operator's click, never
  by a sweep, because the operator is the one who checks the bank account.
- **No automatic timers.** Providers are switched on and off per brand by
  the brand admin or operator. There is no "offer only N days before the
  event" rule, no window that closes the offer, and no sweep that cancels a
  deferred order. What is overdue is shown; what is cancelled is cancelled
  by a person.
- SumUp integration (Cloud API on a Solo, hosted online checkout) is not
  built; the ADR records it as a future tier.

What stays untouched: hosted checkout and webhook truth for the PSPs
(ADR-0039), one live account per provider per brand and the payer's button
choice (ADR-0046), one Stripe account per instance (ADR-0058), the door
asking only "is this admission valid?" (ADR-0005), reversals (ADR-0057),
documents are immutable once issued (ADR-0031), the bookkeeping export
books documents only (ADR-0040).

## 2. Provider model

### 2.1 Two providers, one new adapter shape

`SettlementAccount` gains two provider constants, `bank_transfer` and
`on_site`. Both adapters implement `SettlementAdapter` and a new interface:

```php
interface ProvidesDeferredSettlement
{
    /** Creates the pending Payment row and answers where the payer goes next (the order's own page). */
    public function startSettlement(SettlementAccount $account, Order $order): CheckoutRedirect;

    public function defaultCheckoutLabel(): string;
}
```

The checkout offers an account when it is live, connected and its adapter is
either `ProvidesHostedCheckout` or `ProvidesDeferredSettlement`; the two
decision points today (`CheckoutController::offeredAccounts()` and
`PlaceOrderFromCart::guardAccountOffered()`) read one shared predicate
instead of `instanceof ProvidesHostedCheckout`. `startSettlement()` is called
where `startCheckout()` is called today; both return a `CheckoutRedirect`,
the deferred one pointing at `commerce.mine.show`. `markOrderPaid()` on both
adapters delegates to `RecordPaymentSuccess` (section 4.3); `refund()`
returns `null` like `manual` (the operator wires the money back).

`manual` stays what it is: the operator-only fallback for a brand with no
rows, never offered to a payer.

### 2.2 The rows

One row per brand per provider, connected from the settlement console like
Mollie and Unzer (one connect route each, `ConnectSettlementAccount`), and
disconnected the same way. Enabling or disabling a provider is exactly
connecting or disconnecting its row. The row is offered whenever it is live
and connected; there is no other condition.

Per-provider fields, stored in a new nullable JSON column
`settlement_accounts.details` (plain, not encrypted — an IBAN is printed on
every invoice) with a spatie Data object per provider as the single source
of validation and props (ADR-0009):

| provider | `details` keys | validation |
| --- | --- | --- |
| `bank_transfer` | `account_holder`, `iban`, `bic`, `bank_name`, `payment_window_days` | IBAN checksum (ISO 13616 mod-97), BIC 8 or 11 chars optional, window 1–60, default 7 |
| `on_site` | `instructions` (free text shown to the payer, optional) | max 500 chars |

`checkout_label` and `statement_descriptor_suffix` stay as they are; the
descriptor suffix is meaningless for these providers and is not shown for
them.

The settlement console (`settlement-accounts/Index.vue`) lists the two
providers in its "connect another provider" list with a form per provider
(`SettlementAccountCard` gains a details section). `PROVIDERS` in
`SettlementAccountAdminController` grows by two; `SettlementProviderTargetProvider`
picks them up automatically for provider-bound legal texts (ADR-0066).

### 2.3 Where the two providers are offered

Any order of the brand, except a cart order whose lines are all shop
products for `on_site` — there is nothing to collect at an entrance for a
merchandise-only order. Everything else is the brand admin's decision by
switching the row on or off. The checkout page shows the buttons in the
order the rows were connected, as today.

## 3. Order lifecycle

### 3.1 Placement

Choosing a deferred provider runs the same two-step flow (choose, confirm,
start; ADR-0066 §6.3). `start` creates:

- one `Payment` row: `provider` = the row's provider, `status = pending`,
  `settlement_account_id` = the row, `external_id = null`, `amount` =
  `total_gross`;
- a new event **`OrderSettlementDeferred`** (scalars: `order_id`,
  `brand_id`, `settles_type`, `settles_id`, `provider`,
  `settlement_account_id`, `due_on` nullable) — `due_on` is placement day
  plus `payment_window_days` for bank transfer, `null` for on-site;
- for `bank_transfer` only: the Rechnung, issued at placement (section 5.1).

The order stays `OrderStatus::Pending`. `orders` gains `settlement_due_on`
(date, nullable) so the console and `/my/orders` can show the deadline
without joining payments.

### 3.2 Registration, Resources, Admission

- **Registration** listens to `OrderSettlementDeferred` for
  `settles_type = registration` and for cart lines of kind registration
  (Commerce emits one `OrderLineSettlementDeferred` per registration line of
  a cart order, the deferred twin of `OrderLineSettled`). It keeps `status`
  as it is (submitted or approved), keeps `payment_status = pending`, stores
  `settlement_deferred_via` (`bank_transfer` | `on_site`, nullable) and
  emits **`RegistrationAwaitingDeferredSettlement`** (`registration_id`,
  `brand_id`, `event_id`, `registration_type_id`, `provider`). The
  confirmation gate is untouched: the registration confirms on `OrderPaid`
  as every paid type does today.
- **Resources** fulfils the registration's resource claims on
  `RegistrationAwaitingDeferredSettlement` exactly as
  `FulfilClaimsOnRegistrationConfirmed` does, and the seat pick page treats
  such a registration as eligible. Release paths are unchanged
  (`RegistrationCancelled`, `RegistrationRejected`). This amends the
  2026-09-10 seating rule "pick after confirmation" for exactly this case
  (ADR-0071 §4).
- **Admission** does nothing. No listener, no projection field. An awaiting
  registration has no admission; the attendee list shows it through the
  existing `registrationStatus` projection as unconfirmed.
- **Quota** is already held from submission; nothing changes.

### 3.3 Windows, overdue, cancellation

- `PaymentWindow::endsFor()` returns `settlement_due_on` at end of day for a
  bank transfer order and `null` for an on-site order. The 60-minute
  reservation logic never applies to an order with a deferred payment:
  `ExpireCarts` and `ExpireRegistrationOrders` skip orders whose latest
  payment is pending on a deferred provider (the `HostedPaymentProbe` is not
  consulted; the exclusion is a query predicate, cheap and explicit).
- An order past `settlement_due_on` is **overdue**: a computed state (no
  column, no sweep) shown in the console view and counted by a gauge. Nothing
  else happens.
- Cancellation is always a person's action: the existing console cancel for
  a pending order (reason `not_paid`, new reason code), with the payer mail
  Registration already sends on `RegistrationCancelled`. The orders console
  offers a bulk "cancel all overdue bank transfer orders" and, per event, a
  bulk "cancel all uncollected on-site orders", each behind a confirmation
  that lists what it will cancel. A cancelled deferred Payment row becomes
  `expired`.
- A bank transfer that arrives for a cancelled order is the existing
  `PaymentUnapplied` case (ADR-0057 point 9): the operator books it against
  the cancelled order, the notice fires, the operator refunds by hand.
- Refund of a deferred-settled order: `RefundOrder` runs unchanged with the
  adapter's `refund()` answering `null`; the credit note says the money is
  returned by bank transfer, as for `manual` today.

### 3.4 Repaying a reversal

ADR-0057 point 3 lists "a bank transfer" and "the door POS" as ways a
`payment_reversed` order is repaid. Both now exist: the pay page offers the
brand's deferred providers for a reversed order like any pending one, and
the POS screen lists reversed on-site orders too.

## 4. Booking the money

### 4.1 `BookPayment` replaces `BookManualPayment`

Signature:

```php
public function handle(
    Order $order,
    PaymentMethod $method,        // enum: BankTransfer, Cash, CardTerminal, Other
    string $amount,               // must equal total_gross until #35 lands
    CarbonImmutable $receivedAt,
    ?string $reference,           // bank statement text, SumUp transaction code, …
    ?string $note,
    string $bookedByUserId,
): Order
```

Behaviour: refuses legacy orders; allows `Pending` and `PaymentReversed`; if
the order has a pending deferred Payment it is the one that succeeds,
otherwise a Payment row is created with `provider = manual` (a brand without
rows) — so `manual` keeps meaning "no row behind it". The Payment row gains
columns `method` (string 16), `reference` (string 140), `note` (text),
`booked_by_user_id` (ulid). `external_id` stays `null`; the partial unique
index is unaffected. The route and permission stay
(`admin.orders.book-payment`, `Permission::BookManualPayment`), the enum case
is renamed `BookPayment` with its string value unchanged so no role row
moves.

### 4.2 Method labels

`PaymentMethod` carries its own label: bank transfer "Überweisung", cash
"Bar", card terminal "Kartenterminal (SumUp)", other "Sonstige". The provider
label stays the provider's (`ProviderLabels`: `bank_transfer` "Überweisung
(Vorkasse)", `on_site` "Vor Ort"). Invoice, `/my/orders`, the orders console
and the bookkeeping export show provider and, where a method was booked, the
method. The bookkeeping export's `Zahlungsanbieter` column keeps the provider
and gains `Zahlungsart` for the method (ADR-0040: still documents only; both
are metadata columns).

### 4.3 One settle path

`BookPayment` hands the succeeded Payment to `RecordPaymentSuccess`, which
already emits `PaymentReceived`, moves the order to `Paid`, emits `OrderPaid`
and, for cart orders, `OrderLineSettled` per line. This retires
`ManualSettlementAdapter::markOrderPaid()`'s own transaction and closes the
gap the survey found: a manual booking on a cart order never confirmed its
registrations because `OrderLineSettled` was never emitted.
`IssueInvoiceOnOrderPaid` marks an already issued invoice paid (`paid_at`,
`paid_via`, `payment_reference`) instead of leaving it open, and the paid
mail goes out; the PDF is not re-rendered (ADR-0031).

`PaymentReceived` and `OrderPaid` carry `settlement_method` = provider as
ADR-0046 rules; the booked method travels on `PaymentReceived` as a new
scalar `payment_method` (nullable) for the export and the metrics.

## 5. Payer surfaces

### 5.1 Bank transfer

- **Order page** (`commerce.mine.show`, and the pay page after `start`):
  a "How to pay" block with account holder, IBAN (grouped in fours), BIC,
  bank name, amount, deadline (`settlement_due_on`), Verwendungszweck and
  the GiroCode. Copy buttons for IBAN and Verwendungszweck.
- **Verwendungszweck** = the invoice number, nothing else (the number is
  unique per brand series and is what the bookkeeper matches on).
- **Rechnung at placement.** `PlaceOrderFromSettlementRequest` already
  issues an invoice at placement for `settlement: invoice`; the same
  `IssueInvoice` call runs for a deferred `bank_transfer` start on any order
  (registration or cart), with `termsDays = payment_window_days`, open, not
  paid. The invoice PDF template gets the "How to pay" block and the
  GiroCode; the Factur-X XML carries the payee IBAN/BIC/holder
  (`PayeePartyCreditorFinancialAccount`, BT-84..86), payment means code `58`
  (SEPA credit transfer) and the due date. A B2C order above the §33 UStDV
  threshold without a postal address is held exactly as today
  (`IssueInvoiceOnOrderPaid`'s rule moves into a shared guard); the payer is
  told the invoice follows once the address is complete, and the
  Verwendungszweck falls back to the order reference for that case only.
- **GiroCode.** EPC QR code per EPC069-12 version 002: `BCD`, `002`, `1`
  (UTF-8), `SCT`, BIC (may be empty), holder, `EUR<amount>`, purpose empty,
  structured reference empty, unstructured remittance = Verwendungszweck,
  information empty. Rendered with `bacon/bacon-qr-code` (already a
  dependency), error correction M, as SVG on the page and as PNG in the
  PDF. One `GiroCodePayload` value object with its own unit test is the
  single place the format lives.
- **Mails.** The order confirmation (`commerce.order-confirmation`, extended
  to registration orders that were started with a deferred provider) carries
  the "How to pay" block, the deadline and the invoice PDF. On booking,
  `commerce.payment-received` (new template, contractual, no topic) confirms
  the amount, date and that the ticket follows; Registration's own confirmed
  mail and the ticket follow from `OrderPaid`.
- **Reminder** (`commerce.payment-reminder`, new, contractual): the same
  "How to pay" block, sent only from the console (section 6.1). The
  reversal mail (`commerce.payment-reversed`) gains the block where the
  brand has a live `bank_transfer` row (closes #188).

### 5.2 Pay at entrance

- **Order page and confirmation mail**: "Pay at the entrance", the amount,
  the order reference to give at the desk, the brand's optional
  `instructions` text, and the seat if picked. No invoice until paid; then
  the paid Rechnung of ADR-0048 exactly as for any door sale.
- Nothing on the page suggests the order is a ticket. The ticket link
  appears only after `OrderPaid` confirms the registration.

## 6. Operator surfaces

### 6.1 Orders console

- New view `?view=awaiting-settlement` on `/admin/orders`: orders whose
  latest payment is pending on a deferred provider, filter by provider,
  overdue first. Columns: reference, payer, event, amount, provider,
  deadline, days overdue.
- Row actions: **Book payment** (dialog of section 4.1: method, amount,
  date, reference, note), **Send reminder** (bank transfer only; a dated
  entry on the order's timeline, rate-limited to one per day per order),
  **Extend deadline** (sets `settlement_due_on`, bank transfer only, no mail),
  **Cancel** (existing cancel, reason `not_paid`, with the payer mail).
- Bulk actions behind a confirmation listing the orders: cancel all overdue
  bank transfer orders; cancel all uncollected on-site orders of an event.
- **Notice** on `OrderSettlementDeferred` for `bank_transfer`: an operator
  notice "Neue Vorkasse-Bestellung <reference>, <amount>, fällig <date>" and
  a mail on the `commerce.operations` topic (mutable, ADR-0048 point 3),
  routed to the brand's operations recipients the reversal notices already
  use.

### 6.2 Door POS

- Route `/admin/events/{event}/pos`, page `admin/pos/Index.vue`, nav entry
  "Kasse" under the event, gated on `Permission::BookPayment` and the
  operator scope, separate from `admission.check-in-attendees` as ADR-0018
  requires. Rate limiter as the console check-in has.
- Lists the event's orders with a pending deferred Payment on `on_site` and
  the event's `payment_reversed` orders; search by payer name, order
  reference, registration short id, e-mail. A row shows amount, seat if
  picked, and the two booking buttons **Bar** and **Karte (SumUp)**; the
  card button asks for the SumUp transaction code (optional, four to twelve
  characters as printed on the receipt).
- After booking, the row shows "confirming…" and polls (Inertia polling,
  every 2 s, at most 30 s) until Commerce's `CheckedInAdmission`-style read
  model sees an admission for the registration — Commerce already keeps a
  read model of admissions for the ADR-0037 check-in guard; it gains
  `issued_at` from `AdmissionIssued`. Then the row shows the ticket
  reference and "go to the scanner". If no admission appears within 30 s the
  row says so and links to the attendee list; the payment stands.
- Optional slice: a **Pay by phone** button that renders the order's pay
  link (`Settlement\PayLink`) as a QR code the payer scans; settlement then
  comes through the Stripe webhook and the row polls the same way.
- Walk-ins without an order are #101's scope; the screen links to it and
  shows an empty-state hint until #101 lands.

## 7. Observability

- `payments_total{brand,provider,outcome}` covers the new providers with no
  change (labelled by `settlement_method`). New label `method` on
  `payments_total` is **not** added (cardinality); the method goes to the
  export only.
- New gauges (`CommerceGauges`): `deferred_orders_open{brand,provider}` and
  `deferred_orders_overdue{brand,provider}`; two panels on the sales
  dashboard (`contrib/observability/src/sale.mjs`). No alert; an overdue
  transfer is a console matter, not an incident.
- `payments_pending{brand}` excludes deferred providers, so open transfers
  cannot keep `KonventixWebhookSilence` lit. `WEBHOOK_PROVIDERS` and
  `ReconcilePayments` do not learn the new providers; the reconcile sweep
  skips them by provider list.
- `ObservabilityCoverageTest` enforces the panels.

## 8. Testing

- **Commerce:** each adapter offers/starts and creates the pending row; the
  shared offered predicate; `PaymentWindow` for both providers; both sweeps
  skip deferred orders; `BookPayment` on a registration order, a cart order
  (asserts `OrderLineSettled`), a reversed order, a cancelled order
  (`PaymentUnapplied`), amount must equal total; invoice at placement with
  due date, IBAN in XML, code `58`; `GiroCodePayload` unit test against a
  known-good string; `IssueInvoiceOnOrderPaid` marks an existing invoice
  paid; console view, reminder rate limit, extend, bulk cancels; POS page
  authorisation, search, booking, polling endpoint; mails with and without a
  bank transfer row; `ProviderLabels`, export columns.
- **Registration:** `OrderSettlementDeferred` and the cart-line twin set
  `settlement_deferred_via` and emit the awaiting event; `OrderPaid`
  confirms as before; cancel clears it.
- **Resources:** claims fulfilled on the awaiting event; released on
  cancellation; seat pick page eligibility.
- **Admission:** no admission before `OrderPaid`; attendee list shows the
  registration as unconfirmed.
- Existing tests to adjust: `SettlementAccountAdminTest` (two providers),
  `MultiProviderSettlementTest` (deferred button), the manual booking tests
  (renamed action, `OrderLineSettled`).

## 9. Out of scope, recorded

- Partial payments (#35) — `BookPayment` records the amount but requires
  the full total.
- Walk-in order creation at the door (#101).
- Cash book, day close, Kassenrecht (#260, narrowed to those).
- SumUp Cloud API / hosted checkout (ADR-0072 future tiers).
- CAMT.053 / MT940 import (SPEC open question 4, unchanged).
- Operator-level bank details defaults; operator chose per brand.

## 10. Decomposition into issues

| # | Scope | Milestone (proposed) |
| --- | --- | --- |
| 1 | Deferred settlement core: providers, rows and console forms, offered predicate, `startSettlement`, `OrderSettlementDeferred` (+ line twin), `PaymentWindow`, sweep exclusion, Registration awaiting state, Resources seat pick, gauges and panels | Phase 4 - Hypercare |
| 2 | Vorkasse payer side: how-to-pay block, GiroCode, invoice at placement with IBAN/due date/QR, confirmation, payment-received, reminder and reversal mails | Phase 4 - Hypercare |
| 3 | `BookPayment` and the awaiting-settlement console: dialog, view, reminder, extend, bulk cancels, operator notice, labels and export columns, invoice marked paid, `OrderLineSettled` on manual booking | Phase 4 - Hypercare |
| 4 | Door POS for on-site orders: page, search, cash/SumUp booking, confirming state, uncollected bulk cancel, optional pay-by-phone QR | Phase 5 - Eventtag-Funktionen |

Related issues to update: #101 (links to the POS, keeps walk-in creation),
#260 (narrowed to cash book/day close; SumUp decision moves to ADR-0072),
#188 (closed by 2), #35 (`BookPayment` signature prepares it), #162 (closed;
its Vorkasse criteria are now 1–3).
