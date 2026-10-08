# One settlement route per order — design

Date: 2026-10-08 · Target release 0.23.0, step 2b (after the cart always on, before coupons — `2026-10-07-coupons-design.md` §2) · Modules: Commerce, Registration · Decision record: ADR-0081 (amends ADR-0080 point 3) · Issues: #438, #439 · Investigation: "why does payability feel so complicated" (2026-10-08, findings F1–F11 below)

## 1. Goal

Holds, payment windows and sweeps grew one correct local fix at a time (#131, #211, #231, #249, #357, ADR-0071, ADR-0080) and no longer agree:

- whether an order runs on a clock is recomputed from the brand's *current* accounts, a pending deferred payment, and whether an invoice exists — never stored on the order (F1, #438);
- a confirmed registration whose cart line lapses stays confirmed, unpaid, and has no way left to pay (F2);
- "payment lapsed" ends in three different Registration outcomes (F3);
- the cart sweep cancels orders without emitting `OrderCancelled` (F4), so coupons would have nothing to release on;
- a cancelled registration can still be paid (F9); a pending repayment by bank transfer is cancelled on its repay date anyway (F8).

After this step every order carries its settlement route, every clock reads only the order, every automatic cancellation looks the same, and a confirmed registrant can always pay. Coupons (step 3) then hook into one lifecycle: reserve at placement, spend on `OrderPaid`, release on `OrderCancelled`/whole refund.

## 2. Operator rulings (2026-10-08)

| ID | Ruling |
|---|---|
| D-SRO-01 | One hold rule for everyone (#439 variant A): leaving the page before reaching the cart earns no privilege. |
| D-SRO-02 | Per-order marker (#438): an order's clock never depends on what the brand configures later. |
| D-SRO-03 | "Pay as instructed" goes. Bank transfer and on-site (Abendkasse) already cover paying outside a hosted checkout; `manual` is no payer-facing option, only a person's console booking. Reverses ADR-0080 point 3 before it ships. |
| D-SRO-04 | A brand with no payer-selectable account cannot check out paid items; the console warns its organizers, and a rollout command lists such brands before deploy. |
| D-SRO-05 | A confirmed registration whose payable lapsed gets "Pay now" back. |
| D-SRO-06 | Cancelling or rejecting a registration withdraws its open cart line or pending order automatically. |
| D-SRO-07 | A pending bank-transfer repayment of a reversed order holds it past `repay_due_on`. |
| D-SRO-08 | All of this lands in 0.23.0, before coupons. |

## 3. The model

### 3.1 Settlement route — recorded on the order

An order's route is its open payment row, written when the payer chooses (or, for an invoice, the invoice row):

| Route | Record | Deadline | Enforced by |
|---|---|---|---|
| hosted | pending payment, hosted provider (Stripe, Mollie, Unzer) | checkout grace (`Cart::CHECKOUT_GRACE_MINUTES`) for a cart order; placement + `PaymentWindow::MINUTES` for a legacy direct order; #231 probe valves | `ExpireCarts`, `ExpireRegistrationOrders` (after asking the PSP) |
| bank_transfer | pending payment `bank_transfer` | due day (brand zone) | shown, never enforced (ADR-0071 point 7) |
| on_site | pending payment `on_site` | none | — |
| manual | pending payment `manual` — **legacy only** (§5.2 backfill) | none | — |
| invoice | `invoices` row | `due_on` | dunning; never cancelled automatically |
| none yet | no payment row, no invoice | as hosted | as hosted |

The brand's accounts decide only **what is offered at the moment of choice** (`OfferedSettlementAccounts`). Nothing reads them afterwards.

### 3.2 The clock rule

> A pending order is on the clock **iff** it has no open person-settled payment (`bank_transfer`, `on_site`, `manual`) and no invoice.

- `SettlementAccount::PERSON_SETTLED_PROVIDERS = [bank_transfer, on_site, manual]` — a **new, narrow** constant used only by the clock rule. `DEFERRED_PROVIDERS` keeps its other meanings (bank details, Rechnung at placement, the awaiting event, mail suppression) and does **not** gain `manual`.
- One Eloquent scope `Order::scopeOnTheClock()` and one `PaymentWindow::policyFor(Order): SettlementPolicy` (`route`, `endsAt`, `enforced`). `ExpireCarts`, `ExpireRegistrationOrders`, the pay pages, `PayLink`, the confirmation and payment-failed mails read these and nothing else.
- `PaymentWindow::brandOffersHostedCheckout()` / `brandIdsOfferingHostedCheckout()` leave every deadline decision (they may stay for "what is offered").

### 3.3 One cancellation shape

Every automatic cancellation of an order emits `OrderCancelled` with a reason and, for a cart order, `OrderLineCancelled` per line, after commit:

| Canceller | Reason |
|---|---|
| `ExpireCarts`, checked-out pass (today silent, F4) | `payment_window_expired` |
| `ExpireRegistrationOrders` (already emits) | `payment_window_expired` |
| `CancelOrderForUnpaidReversal` (already emits) | `reversal_unpaid` |
| new: withdrawal on registration end (§4.4) | `registration_cancelled` |

Registration's existing listeners must not double-handle the cart case: the cart line's own `CartLineExpired` already reaches Registration; the new events on a cart order are for Commerce-side consumers (coupons) and are ignored by Registration for `settles_type = cart`.

### 3.4 Registration: one rule for "the payable thing went away"

Whatever produced it (`CartLineExpired`, `CartLineRemoved`, `OrderCancelled(payment_window_expired)` on a legacy direct order):

- **provisional** registration (submitted / approved, not confirmed) → cancelled, quota released (as today);
- **confirmed** registration → stays confirmed; Registration records the fact `payable_lapsed_at` (new nullable timestamp) and reports it to the operator as #211 does today. The registrant's page shows "Pay now" (§4.3).

The legacy direct-order arm that cancels a *confirmed* registration (`CancelRegistrationOnOrderUndone`) adopts the same rule. The reversal path ("cancel unless checked in") is a different fact — money taken back — and stays as it is.

`registrations.cart_hold_expires_at` stays for the confirmation mail only; no decision reads it (F6).

## 4. Behaviour

### 4.1 "Pay as instructed" is removed (D-SRO-03)

Everything ADR-0080 point 3 added for the payer goes: `OfferedSettlementAccounts::offersManualCheckout()`, the `manual` choice in `CartController::choose()/confirm()/checkout()`, `PlaceOrderFromCart`'s null-account branch and `manualCheckoutNotOffered()`, `CheckoutAccountData::manual()`/`MANUAL_ID`, the confirmation listener's manual `payUrl` special case, the `cart/Show.vue` button and its `de.json` key, `ManualCartCheckoutTest`. `CheckoutRedirect::$paymentId` may stay nullable only if something else needs it; otherwise it returns to `string`. `ExpireCarts`' brand-level narrowing (ADR-0080 Task 3) is replaced by §3.2's order-level rule.

Kept: the `OrderLineSettled` emission on `ManualSettlementAdapter::markOrderPaid()` (a console booking of a cart order must confirm its registrations, whatever the brand).

### 4.2 A brand without any payment option (D-SRO-04)

- Cart page and pay pages: no options; the note says the organizer has not set up payment yet, so the order cannot be checked out (replacing "will tell you how to pay", which promised something no one delivers). New copy in `purchaseTexts.ts` and `de.json`.
- The cart line still expires after its hold; a provisional registration is cancelled by §3.4. No silent dead end for the brand: the console's settlement-accounts page shows a warning card when the brand has no payer-selectable account ("Paid registrations and products cannot be checked out until bank transfer, on-site or an online provider is connected").
- Rollout: `php artisan commerce:brands-without-payment` lists every brand that has no payer-selectable account, with its count of published products and of registration cart lines and registration orders in the last 90 days. Run on staging and production before the 0.23.0 deploy; the operator connects an account or accepts the result.

### 4.3 "Pay now" for a confirmed registration (D-SRO-05)

- Registration Action `RequestSettlementAgain` (participant operation, `Capability::Authenticated`, registrant only): for a confirmed registration with `payment_status = pending` and `payable_lapsed_at` set, emit `RegistrationSettlementRequested` with a **fresh request key**, not window-bound (no `saleStartsAt/EndsAt`), and clear `payable_lapsed_at` when the line is placed (`RegistrationLinePlacedInCart`).
- Commerce guard in `PlaceRegistrationLineInCart`: refuse (no-op) while a live cart line or a pending order line settles the same registration — no second payable.
- UI: `registration.mine.show` shows "Pay now" when the slot reports no open payable for a confirmed, unpaid registration; the button posts to the new route and lands in the cart.
- The new line gets the normal 20-minute hold (D-SRO-01).

### 4.4 Withdraw the payable when its registration ends (D-SRO-06)

A Commerce listener on `RegistrationCancelled` and `RegistrationRejected` (as system actor `commerce:registration-ended`):

- removes a live cart line for that registration (no undo window, no `CartLineRemoved` back to Registration — the registration already ended);
- cancels a pending order whose only settled thing is that registration (`settles_type = registration`, or a cart order whose every line is that registration) with `OrderCancelled(registration_cancelled)`;
- leaves a cart order with other lines pending and removes nothing from it (the order's other lines are still owed); the registration line's money becomes unapplied if it is paid later — logged.

### 4.5 Repayment by bank transfer holds a reversed order (D-SRO-07)

`CancelUnpaidReversals` skips an order that has a pending `bank_transfer` payment started after the reversal (same order-level predicate as §3.2). The repayment date stays shown on the pay page.

### 4.6 Bookings settle one way

`BookManualPayment` settles any pending person-settled payment (`bank_transfer`, `on_site`, `manual`) through `RecordPaymentSuccess`; only an order with no such row goes through `ManualSettlementAdapter::markOrderPaid()`. `RecordPaymentSuccess` expires stray person-settled rows when another provider pays.

## 5. Data and rollout

### 5.1 Schema

- `registrations.payable_lapsed_at` (nullable timestamp).
- No new Commerce column: the route is the payment row.

### 5.2 Backfill (#438)

A Commerce data migration writes a pending `manual` payment (amount = order gross, currency = order currency) for every **pending** order that has **no payment row and no invoice** and whose brand offered **no hosted checkout at migration time**. This freezes today's answer for legacy direct manual orders, which would otherwise start being swept under §3.2. The migration logs the count; run `--pretend`-style dry count on staging first (the plan provides the query).

### 5.3 Release note

Every brand has a cart; paid items need online payment, bank transfer or on-site to be checked out; an approved registrant who misses the 20 minutes pays from their registration page.

## 6. Tests

- Clock rule: hosted cart order swept after grace; bank-transfer / on-site / backfilled-manual order never swept; invoice order never swept; a brand **connecting** a hosted account later does not sweep a backfilled manual order; a brand **disconnecting** its hosted account still sweeps a pending hosted cart order (both #438 criteria); `PaymentWindow::policyFor` for each route.
- Cancellation shape: `ExpireCarts` emits `OrderCancelled(payment_window_expired)` and `OrderLineCancelled` per line; Registration does not double-cancel.
- Registration rule: provisional → cancelled; confirmed → kept, `payable_lapsed_at` set, operator notice; legacy direct-order arm follows the same rule.
- "Pay now": confirmed + lapsed → new line, 20-minute hold, `payable_lapsed_at` cleared; refused while a line or pending order is live; refused for another person (404).
- Withdrawal: cancel/reject removes the live line; cancels a single-registration pending order with `registration_cancelled`; a mixed cart order is left pending.
- Reversal: pending bank-transfer repayment survives `repay_due_on`; without it the order is cancelled as today.
- No-account brand: cart shows the new note and no options; checkout posts are refused; console warning card; the rollout command's output.
- "Pay as instructed" gone: no `manual` option at any step; posting `account=manual` is refused.
- Backfill migration: writes rows only for the exact population; idempotent.
- Architecture tests stay green (ADR-0015 rules from step 1).

## 7. Out of scope

- Folding the duplicated deadline code (reversal deadline in `PayLink` vs `CancelUnpaidReversals`, due-day rule, the 60-minute constant) — after 0.23.0.
- Retiring `ExpireRegistrationOrders` and the order-first pay branch — once no pending direct `instant` order remains.
- The console's cancel action for unpaid orders — #359.
- Per-line holds in the cart; the waiting room; resource holds; waitlist offers.
