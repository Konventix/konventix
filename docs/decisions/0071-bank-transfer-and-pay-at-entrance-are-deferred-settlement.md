# ADR-0071: Bank transfer and pay at entrance are deferred settlement providers the payer chooses and a person books

**Status:** accepted (2026-09-28, points 3 and 4 implemented for #357;
design in `docs/superpowers/specs/2026-09-24-deferred-settlement-design.md`).
Amended by ADR-0091 (planned for 0.35.0): an invoice chosen at checkout is a
deferred route without an account; the rejection of "Vorkasse as invoice"
stands, its premise "never for carts" does not.

## Context

Every way a payer can settle an order today ends on a PSP's hosted page
(ADR-0039). The only non-PSP path is `manual`: an operator books a payment
against an existing order from the console, the payer never chooses it, and
a brand that has no settlement rows "settles manually" without ever telling
the payer how. The UI promises otherwise — the pay page says "payment
details arrive with your confirmation" — and no bank details exist anywhere
in the repo (#188). Unpaid direct orders of a brand with a hosted account
are cancelled after sixty minutes, which is right for a card and wrong for a
transfer.

The door is designed (ADR-0018: a Commerce point of sale, separately
authorised, two steps) and not built; the entrance screen deliberately takes
no money. The 08.09.2026 meeting decided there is an Abendkasse, that
SumUp's API is low priority, and that a manual "mark as paid" is enough to
start (#101, #260). The operator has now asked for three things: a payer
selectable bank transfer (Vorkasse), a payer selectable "pay at entrance"
for the Abendkasse and Vor-Abendkasse phases, and a lightweight SumUp story
(ADR-0072).

Constraints already on record that this decision has to hold inside:
modules talk through events only (ADR-0004); the door asks "is this
admission valid?", never "is it paid?" (ADR-0005); the platform is never in
the flow of funds (ADR-0007 — cash and transfers to the club's own account
never touch it); one live account per provider per brand, the payer picks
(ADR-0046); every paid order gets a Rechnung, exactly one per order
(ADR-0048); a reversed order is repaid by "the pay link, the door POS or a
bank transfer" (ADR-0057); seat pick after confirmation (2026-09-10 seating
decision, ADR-0060).

## Decision

1. **Two providers, one new adapter shape.** `bank_transfer` and `on_site`
   are settlement providers beside `stripe`, `mollie` and `unzer`. They
   implement `SettlementAdapter` and a new `ProvidesDeferredSettlement`
   contract: `startSettlement()` creates the pending `Payment` row and sends
   the payer to the order's own page instead of to a PSP. A brand offers a
   provider by connecting its `SettlementAccount` row and stops offering it
   by disconnecting the row — the rule ADR-0046 and ADR-0058 already
   established, with nothing added: **no offering window, no timer, no
   sweep decides for the brand admin.** (Where a type wants methods only
   from a moment on, that window is the *type's* door phase, ADR-0017's 2026-11-21
   amendment, #823 — not an offering window of the payment method.) The `manual` provider stays what it
   is, the operator's fallback for a brand with no rows, never shown to a
   payer.

2. **The settlement truth for a deferred provider is a person's booking.**
   ADR-0039 point 2 made the webhook the only source of settlement truth for
   a PSP. For a transfer the bank statement is the truth and only the
   operator reads it; for the door the cash in hand is the truth and only
   the cashier sees it. So `BookPayment` (the grown-up `BookManualPayment`:
   method, amount, received date, reference, booking user) is to these
   providers what the signed webhook is to Stripe, and it settles through
   the same `RecordPaymentSuccess` the webhooks use — one path, `OrderPaid`
   and `OrderLineSettled` alike, which also ends the manual path's habit of
   never emitting `OrderLineSettled` for a cart order.

3. **A deferred order holds quota and a seat, and has no ticket.** On
   `start`, Commerce emits `OrderSettlementDeferred` (and a per-line twin for
   carts). Registration keeps the registration unconfirmed with
   `payment_status = pending`, records what it is waiting for and emits
   `RegistrationAwaitingDeferredSettlement`. Admission ignores the event
   entirely: no admission exists until `OrderPaid` confirms the
   registration, so the door cannot admit an unpaid person and ADR-0005 is
   kept without the door learning a thing about money. The quota risk of
   a no-show holding a place is accepted by the operator by design.

4. **Seat pick opens on the awaiting event.** Resources fulfils the
   registration's claims on `RegistrationAwaitingDeferredSettlement` exactly
   as it does on `RegistrationConfirmed`. This is the one amendment to the
   2026-09-10 seating rule "pick after confirmation": a person who chose to
   pay at the entrance or by transfer picks their place now and loses it
   only if the order is cancelled. Release paths are unchanged.

5. **A bank transfer order issues its Rechnung at placement, open, with a
   due date.** ADR-0048 rules one Rechnung per order and "an invoice-settled
   order paid later gets no second document"; this is that case, chosen
   deliberately so the Verwendungszweck can be the invoice number — the
   number the bookkeeper matches on. The document carries the brand's bank
   details, the due date and an EPC QR code (GiroCode, EPC069-12), and the
   Factur-X XML carries payee IBAN, due date and payment means `58`. On
   booking, the existing invoice is marked paid; it is not re-rendered
   (ADR-0031). An on-site order gets its paid Rechnung at the door, the
   ADR-0048 shape for every door sale.

6. **Bank details are per brand.** They live on the brand's `bank_transfer`
   row (`details`: holder, IBAN, BIC, bank name, payment window in days),
   plain, because they are printed on every invoice. There is no
   operator-level default; the operator chose per brand. The reversal mail
   of ADR-0057 point 8 reads them from the same row (#188).

7. **Deadlines are shown, never enforced.** A bank transfer order carries
   `settlement_due_on` (placement plus the brand's window); past it the
   order is *overdue* — a computed state in the console and a gauge, not a
   column and not a sweep. An on-site order has no deadline. Cancellation is
   always a person's action: per order, or in bulk ("all overdue transfer
   orders", "all uncollected on-site orders of this event") behind a
   confirmation that lists them. Reminder mails to the payer are sent only
   from a console click, because the person clicking is the one who has
   looked at the bank account. The sixty-minute reservation sweeps skip any
   order whose payment is pending on a deferred provider.

8. **The door POS is a Commerce screen that books an on-site Payment.**
   ADR-0018 is implemented as decided: a separate screen, the
   `commerce.book-manual-payment` capability (renamed `BookPayment`, value
   unchanged) rather than any scanning capability, two operations in causal
   order — book, then the admission appears, then the scan. The screen
   shows "confirming…" until Commerce's own admission read model reports
   the admission, the deliberate UX for the event-driven hop ADR-0018's
   consequences ask for. Cash and card terminal are the two methods; the
   card method is SumUp with the terminal's transaction code as reference
   (ADR-0072). Walk-in order creation remains #101.

9. **Provider and method are two labels.** `settlement_method` on the
   events stays the provider (ADR-0046). The booked method (`bank_transfer`,
   `cash`, `card_terminal`, `other`) is a column on `payments` and a scalar
   on `PaymentReceived`, shown on invoice, account page, console and the
   bookkeeping export's new `Zahlungsart` column beside `Zahlungsanbieter`.
   ADR-0040 is untouched: both are metadata, the export books documents.

### Alternatives rejected

- **Vorkasse as the `invoice` settlement.** Every transfer order would be a
  receivable with a dunning ladder, only for registrations, never for
  carts, and a B2C prepayment is not a Rechnung mit Zahlungsziel in the
  operator's practice. Rejected; the two share `IssueInvoice` at placement
  and nothing else.
- **Bank transfer as a Stripe method (`customer_balance`).** Money would
  settle at Stripe with fees; the cutover chose the club's own account for
  transfers. Rejected.
- **Pay at entrance confirms the registration at once.** The door would
  scan a valid ticket of an unpaid person and, by ADR-0005, could not
  refuse. Rejected by the operator.
- **Pay at entrance with no seat pick until paid (pure ADR-0018).** Sound,
  but the Vor-Abendkasse case — deciding days ahead to pay at the door —
  would hold a place without a seat. The operator chose seat pick with the
  quota risk accepted; point 4 is the price.
- **Offering windows and cancellation sweeps** ("offer on-site only from N
  days before the event", "cancel a transfer order after the window"). The
  operator asked for none of it: providers are switched by hand, and
  cancelling a transfer order the operator has not yet checked against the
  bank statement would be a mistake made by a timer. Rejected; overdue is a
  display state.
- **Operator-level bank details with per-brand override.** The ADR-0058
  shape for Stripe, but the operator wants the details per brand, and a
  brand may well collect on a different account of the same e.V. Rejected.

## Consequences

- Added: `ProvidesDeferredSettlement`, `BankTransferSettlementAdapter`,
  `OnSiteSettlementAdapter`, `settlement_accounts.details`,
  `orders.settlement_due_on`, `payments.method/reference/note/booked_by_user_id`,
  events `OrderSettlementDeferred`, `OrderLineSettlementDeferred`,
  `RegistrationAwaitingDeferredSettlement`, `PaymentMethod` enum,
  `GiroCodePayload`, `BookPayment`, the awaiting-settlement console view,
  the POS page, three mail templates (`commerce.payment-received`,
  `commerce.payment-reminder`, an operations notice), two gauges and their
  panels. Removed: `ManualSettlementAdapter`'s own settle transaction.
- ADR-0018 gains its implementation; ADR-0039 gains a third adapter shape
  beside hosted and manual; ADR-0048 gains the "Rechnung at placement for a
  transfer" case; ADR-0060's seating rule gains its one exception; ADR-0057
  points 3 and 8 get their missing producers.
- `payments_pending` and the reconcile sweep exclude deferred providers so
  the webhook-silence alert stays truthful.
- `#162`'s uncommissioned Vorkasse criteria are commissioned by this ADR;
  `#188` closes with it; `#101` keeps walk-in creation; `#260` narrows to
  cash book and day close; `#35` inherits a `BookPayment` that already
  records an amount.
- Left open on purpose: partial payments (#35); CAMT/MT940 import (SPEC
  open question 4); a cash book (#260); whether a brand should ever have
  more than one bank account (it should not: one row per provider).
