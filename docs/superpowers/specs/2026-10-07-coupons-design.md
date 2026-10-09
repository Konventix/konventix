# Coupons (discount codes, general and personalised) — design

Date: 2026-10-07 · Target release 0.23.0 (one milestone, three steps) · Modules: Commerce (owner), Registration, Platform (contracts), Admission (attendance contract), Messaging (topic), Extensibility (Token API) · New ADR 0079 (accepted) · Supersedes the "Voucher CRUD + redemption view" backlog row (ROADMAP, Commerce) and `commerce/TODO.md` "Vouchers"

Implemented in 0.23.0 (#440). §14 records the rulings taken while planning.

## 1. Goal

Organisers give discounts through codes: early-bird codes, crew and sponsor codes, partner codes, flyers with single-use codes, and **personalised coupons** issued to named accounts ("everyone who came to the summer LAN gets 15 % on the winter LAN"). A code can lower the price of registrations and of shop products, wherever they are paid.

Gift vouchers (Wertgutscheine — bought, held as a balance, redeemed as payment) are **not** part of this design; §13 records where they will plug in.

## 2. Sequence (one milestone, three steps)

This spec is step 3. It assumes steps 1 and 2 have landed; each of them gets its own short spec and plan.

1. **Commerce adopts ADR-0015.** Every Commerce write becomes an authorising Action, every console read a Query, system paths (webhooks, sweeps, dunning) dispatch with explicit system actors, and an architecture test pins the module — the conversion Agenda, Content, Sponsoring and Gallery already went through. Behaviour-neutral.
2. **The cart is always on.** The Pennant flag `commerce:shop` is retired (ADR amending ADR-0047): every brand has a cart, every `instant` registration settlement becomes a cart line, and the product listing appears when the brand has products. Done in 0.23.0 step 2 (ADR-0080, `2026-10-08-cart-always-on-design.md`).
3. **Coupons** — this document.

## 3. Decisions

| ID | Decision |
|---|---|
| D-CPN-01 | **Naming.** A discount is a **Coupon** (de: "Rabatt", the code "Rabattcode"). **Voucher** is reserved for future stored-value gift vouchers. The unused permission `commerce.manage-vouchers` is renamed `commerce.manage-coupons`. |
| D-CPN-02 | **Discounts only.** No stored value, no balance, no payment-by-coupon. A coupon lowers a price; what it cannot use is lost. |
| D-CPN-03 | **Four kinds:** `percent`, `amount_per_unit`, `amount_per_order`, `target_price`. |
| D-CPN-04 | **Stackable.** An order may carry several codes; each coupon says whether it is `combinable`. A non-combinable coupon stands alone. |
| D-CPN-05 | **Targets ("what"):** events, registration types, products, product variants; none means everything of the brand. |
| D-CPN-06 | **Audience ("who"), optional:** belongs to event X (`EventAudience`: confirmed registration, ticket, accepted shift) or was checked in at event X (new `EventAttendance` contract, answered by Admission). Several rows mean "any of these". |
| D-CPN-07 | **Personalised coupons are bound to an account** (`owner_user_id`), never to an e-mail address. |
| D-CPN-08 | **Personal coupons are offered, not applied:** "Available for you" with an Apply button at every code entry point, and My account → Coupons. |
| D-CPN-09 | **Discount on each line.** The order line keeps its list price; the discount is a line allowance (`discount_net`), recorded per redemption in `order_line_discounts`. `line_net` is what was charged. |
| D-CPN-10 | **A use comes back** when the order never got paid, when it is refunded in full or cancelled after a chargeback, and when an organiser gives it back by hand. Partial refunds and quantity reductions never return a use. |
| D-CPN-11 | **Entry points:** the cart (every instant settlement, every product, every waitlist conversion) and, for `invoice`-settled registration types only, the registration form. The Token API manages coupons but does not check out. |
| D-CPN-12 | **€0 orders settle without a provider** (method `none`), consents still collected. |
| D-CPN-13 | **Coupon notices** go through Messaging topic `commerce.coupons`: in-app + mail by default, push opt-in, suppressible. Every coupon mail carries the topic's opt-out in its footer: the link to the notification preferences page (`/settings/notifications`), where the person switches the topic off per channel (§7 Abs. 3 UWG). There is no one-click endpoint and no `List-Unsubscribe` header (operator ruling 2026-10-08). The organiser is responsible for issuing only to past customers or consenting people; the issue screen says so. |
| D-CPN-14 | **No feature flag.** The code field shows only when the brand has an active shareable code; "Available for you" only when the person holds a usable personal one. |

## 4. Data

All tables carry `brand_id` (`BelongsToBrand`, ADR-0010), ULID ids and timestamps.

| Table | Columns |
|---|---|
| `coupons` | `name` (internal), `kind`, `value` (decimal 12,2; percent as 0–100), `combinable` (bool), `starts_at`, `ends_at` (nullable), `min_order_gross` (nullable), `max_uses` (nullable, across all codes), `max_uses_per_person` (nullable), `max_units_per_order` (nullable; `target_price`, `percent`, `amount_per_unit` only), `disabled_at`, `archived_at` |
| `coupon_targets` | `coupon_id`, `kind` (`event`, `registration_type`, `product`, `product_variant`), `target_id` — plain ULIDs, no FK (ADR-0014) |
| `coupon_audiences` | `coupon_id`, `rule` (`event_audience`, `event_attended`), `event_id` |
| `coupon_codes` | `coupon_id`, `code` (stored uppercase, unique per brand), `owner_user_id` (nullable — set = personalised), `max_uses` (nullable), `disabled_at`; unique (`coupon_id`, `owner_user_id`) where owner set |
| `coupon_redemptions` | `coupon_id`, `coupon_code_id`, `payer_user_id`, `state` (`reserved`, `spent`, `released`), `order_id` (nullable until placement), `registration_id` (nullable — invoice-type reservations before an order), `waitlist_entry_id` (nullable), `discount_net`, `discount_gross`, `currency`, `released_reason`, `released_by_user_id`, `spent_at`, `released_at` |
| `order_line_discounts` | `order_line_id`, `coupon_redemption_id`, `discount_net`, `discount_gross` |
| `cart_coupon_codes` | `cart_id`, `coupon_code_id`, `position` |

Changed tables:

- `order_lines.discount_net` (decimal 10,2, default 0). `unit_amount_net` stays the list price; `line_net = round(unit_amount_net × quantity) − discount_net`.
- `credit_note_lines.discount_net` (decimal 10,2, default 0): the credited units' share.
- Cart and order lines must know what they are for targeting. Registration lines read `event_id` and the registration type from `binding_context['registration_type_ids'][0]` — both already written by `RequestSettlement`, no new key; product lines resolve product and variant from `ref_id`.

## 5. Pricing

Two units, each with one job.

**`ValidateCouponCode`** (a domain service, no writes; callers are already authorised Actions) — in `Konventix\Commerce\Coupons\`, with `CouponPricer`, `CartPricing` and the value objects; `Actions/` holds only authorising Actions — may this code be used here and now? It returns a coupon or a reason code (`unknown`, `disabled`, `not_started`, `expired`, `exhausted`, `per_person_exhausted`, `audience`, `no_eligible_line`, `min_order`, `not_combinable`). A code owned by someone else answers `unknown`: a leaked personal code reveals nothing. Limits count `reserved` and `spent` redemptions. The audience check asks Platform's `EventAudience` (`event_audience`) or the new `Konventix\Platform\Audience\EventAttendance::attended(userId, eventId)` (`event_attended`), which Admission binds from its check-in records; with nothing bound it answers false (fail closed, as D-AUD-01).

**`CouponPricer`** (pure) — input: priced lines (list unit net, quantity, tax rate, price display, targeting subject) and the valid coupons in the order they were applied; output: per line, per coupon, the discount net. `TaxCalculator::calculate()` takes the resulting `discount_net` per line and computes tax on the discounted `line_net`; `lineAtRate()` remains the single rounding point. The cart, the confirm page, the invoice-type form preview and order placement all call the same pricer.

Rules:

1. **Order of application per line:** `target_price` → `percent` → `amount_per_unit` → `amount_per_order`; within one kind, in the order the codes were applied.
2. **`target_price`** lowers the unit price to the target, never raises it.
3. **`percent`** compounds: 20 % then 10 % is 28 %.
4. **`amount_per_order`** is split across eligible lines in proportion to what they still cost; the rounding cents go to the largest remainders (ties: higher line amount, then position).
5. **Floor at zero** per line; an unusable rest is lost.
6. **`max_units_per_order`** (`target_price`, `percent`, `amount_per_unit`) takes the units with the highest list price first, then by line position.
7. **`min_order_gross`** compares against the order total before any coupon.
8. **Basis follows the line's display.** On a gross-displayed line (every cart line — cart orders are `price_display = 'gross'`, ADR-0080; only an invoice-type direct order may carry `net`) an amount is gross — "€5 off" is €5 less to pay — converted to net at the line's rate at bcmath scale 4; on a net-displayed line it is net. A target price likewise. Rounding stays within the calculator's existing one-cent tolerance.
9. **Tax.** A discount is an Entgeltminderung (§10 UStG) of the line it lands on; mixed rates are handled per line. §19 and reverse charge need no special case.

## 6. Entry points

**Cart** (the main way in, ADR-0047 with the cart always on):

- A "Code" field and "Available for you" on the cart and on the confirm step. Applied codes live in `cart_coupon_codes`, re-validated on every render; a code that went invalid is removed with its reason.
- The registration form shows a hint when the person holds personal coupons for the event: apply them in the cart.
- **Reservation at checkout:** `PlaceOrderFromCart` reserves every applied code under lock (§7). A refused code sends the buyer back to the cart with the reason; nobody is charged more than the confirm page showed.

**Invoice-settled registration types** (no cart, invoice at placement):

- The registration form gets the field and "Available for you". The preview runs through the Platform contract **`Konventix\Platform\Pricing\CouponQuote`**, bound by Commerce (the `EndPriceCalculator` inversion); It has two methods, `quote()` (preview, no writes) and `reserve()`; Registration imports no Commerce class (ADR-0004).
- **Reservation at submission:** `SubmitRegistration` calls `CouponQuote::reserve()` inside its transaction, keyed to the registration. A refusal is a form error and nothing is created.
- At placement (`PlaceOrderFromSettlementRequest`, immediately or at approval) Commerce attaches the registration's reservations to the order and prices them. **The reservation pins the right to the coupon; the amount is computed at placement** against the price charged. A coupon that expired meanwhile still applies.
- `RegistrationRejected` / `RegistrationCancelled` before an order exists release the reservation.
- Waitlist (invoice types): codes are reserved at `JoinWaitlist` against the entry, move to the registration at conversion, and are released when the offer expires (`WaitlistOfferExpired`). Nothing withdraws a waitlist entry today; a withdrawal, when it gets a producer, releases the same way — consistent with the waitlist pinning its price (D-0.8.2-2).

**Token API** (management only, `routes/api/v1/commerce.php`, same Actions and Queries as the console, the dispatcher's `commerce.manage-coupons` check — a token holds roles, there are no per-route abilities (ADR-0073), `dryRunSafe` on writes):

| Method | Path | Operation |
|---|---|---|
| GET | `brands/{brand}/coupons` | list (filters: status, event) |
| POST | `brands/{brand}/coupons` | create with targets and audience |
| PUT | `brands/{brand}/coupons/{coupon}` | change |
| POST | `brands/{brand}/coupons/{coupon}/disable` | switch off |
| POST | `brands/{brand}/coupons/{coupon}/codes` | add a shared code, generate N anonymous codes, or issue personal codes by user id |
| GET | `brands/{brand}/coupons/{coupon}/redemptions` | list redemptions |

`POST …/codes` takes `mode` = `shared` (`code`, `maxUses`), `generate` (`count`) or `personal` (`userIds`, `notify`); personal issuing is queued and answers the number of accounts queued.

**My account → Coupons** lists the person's personal codes: usable, used, expired, each with what it applies to and until when.

## 7. Redemption lifecycle

| Transition | Trigger |
|---|---|
| → `reserved` | cart checkout placement; invoice-type submission; invoice-type waitlist join |
| `reserved` → `spent` | `OrderPaid` (including a €0 order settling itself) |
| `reserved` → `released` | registration rejected/cancelled before an order; waitlist offer expired; order cancelled unpaid — `OrderCancelled` with reason `payment_window_expired` or `registration_cancelled` (ADR-0081) |
| `spent` → `released` | `OrderRefunded` with `whole: true` (a whole refund, ADR-0081); `OrderCancelled` after a reversal (`reversal_unpaid`) |
| `spent` → `released` (manual) | "Give use back" in the console or API, with a reason; audited, the row stays |

`OrderCancelled` releases only for `payment_window_expired`, `registration_cancelled` and `reversal_unpaid`; any other reason — an operator cancelling after keeping money — releases nothing. A whole `OrderRefunded` releases a spent use.

Reservation locks the `coupons` row, then the `coupon_codes` row — always in that order, as the quota locks are ordered (#233) — counts, and inserts. The last use goes to one buyer.

Credit notes and quantity reductions on discounted lines: crediting *k* of *n* units credits `line_net × k ÷ n`; the credit that reaches the last uncredited unit takes exactly the rest, so credits sum to `line_net` to the cent. `ResolveCreditNoteLines` and `RefundUnitsOnRegistrationQuantityReduced` switch from `unit_amount_net × units` to this rule, and write the share of `discount_net` onto `credit_note_lines`. A refund pays back what was paid.

Events (public contract, `commerce/SPEC.md`):

- `CouponRedeemed` — `coupon_id`, `coupon_code_id`, `redemption_id`, `order_id`, `discount_net`, `discount_gross`, `currency`, `redeemed_at`; on `spent`. Replaces the proposed `VoucherRedeemed`.
- `CouponRedemptionReleased` — the same plus `reason`.

## 8. €0 orders

New, because a free registration type never creates an order (ADR-0026) but a 100 % coupon does.

- **Cart:** with a total of €0 the choose step offers no payment method; the confirm step still collects the consent slots (ADR-0066 §6.3), says "Nothing to pay", and "Complete order" settles at once: a `Payment` of 0.00 with provider `none` (`SettlementAccount::PROVIDER_NONE`, labelled "No payment needed" — new, not the `null` test provider), then `OrderPaid` and `OrderLineSettled` as for any paid order.
- **Invoice-settled:** a €0 order is marked paid at placement.
- **Stripe:** a line at €0 inside a paid order is left out of the Checkout Session's line items; the total is unchanged.

## 9. Console

Permission `commerce.manage-coupons` (brand-scoped) covers everything here. The order detail page shows per-line discounts and codes under `ViewOrders`.

- **Coupons index** (`admin/coupons`, `ui/table`): name, discount summary, targets, audience, validity, uses (x / y), status (active, scheduled, expired, switched off), total discount granted; filters status and event.
- **Editor:** kind, value, combinable, validity, minimum order, limits; targets and audience through Platform's `TargetDirectory` (Event and Registration already register `event` and `registration_type`; Commerce registers `product` and `product_variant`). A deleted target renders as "Unknown (kind · id)" and stays removable.
- **Codes tab:** add a shared code (≥ 4 characters, typed); generate N anonymous single-use codes (10 characters, unambiguous alphabet) with CSV export; issue personal codes. Each code shows owner, uses, and can be switched off.
- **Issuing personal codes** from any combination of: accounts picked by search (`UserDirectory`); a pasted e-mail list matched to accounts (no account → reported, not invited); the audience of an event (`EventAudienceContributor::userIdsFor(eventId)`, a new method on the existing interface that Admission, Registration and Staffing implement, aggregated by `EventAudience::userIdsFor()`). Runs as a queued job in batches; the unique (`coupon_id`, `owner_user_id`) makes re-issuing add only new people. Optional "Notify recipients".
- **Redemptions tab:** order link, person, amount, state, "Give use back" with reason.

## 10. Messaging

Topic `commerce.coupons` ("My coupons" / "Meine Rabatte"): defaults in-app + mail, push opt-in, suppressible. Template `commerce.coupon-issued` (de/en): coupon name, discount summary, valid until, link to My account → Coupons. Every mail carries the topic's opt-out: the footer link to the notification preferences page (D-CPN-13).

## 11. Documents, mails, bookkeeping

- **E-invoice (Factur-X/ZUGFeRD):** per discounted line, net price BT-146 = list price, one line allowance (BG-27) per redemption with reason code 95 and text "Rabatt CODE", line net BT-131 = `line_net`. The VAT breakdown already sums `line_net` per rate.
- **PDF:** the list-price line, then indented "− Rabatt (CODE) −x,xx €".
- **Credit notes:** the same structure from `credit_note_lines.discount_net`.
- **Totals everywhere a buyer sees money** (cart, confirm, order mails, My orders, console order page): subtotal at list price, one row per code, total.
- **Stripe line items** carry the discounted line gross and name the codes in the description.
- **Bookkeeping export:** unchanged. Buckets come from `line_gross`, already after discount; revenue is booked net of the price reduction. A separate "Erlösschmälerungen" account is out of scope.
- **Metrics:** `coupon_redemptions_total{brand,state}` and `coupon_discount_gross_cents_total{brand,currency}` — no module prefix, the renderer adds `konventix_` (ADR-0059); a "Coupons" row on the sale dashboard (`contrib/observability/src/sale.mjs`, CI `npm run observability:check`).

## 12. Security, GDPR, rollout, tests

**Security.** Code apply and preview throttled per account and per IP (10/min, short lockout after repeated misses). Owner mismatch answers like an unknown code. Every write is an authorising Action (create, change, disable, add/generate/issue codes, give use back, apply/remove a code on one's own cart); reads are Queries; the console and the Token API share them; Commerce's architecture test from step 1 covers the new classes.

**GDPR.** Commerce's exporter adds personal codes and redemptions. On erasure, unused personal codes are deleted; redemptions stay with their orders (§147 AO) and are anonymised as orders are. Redemptions with an order keep their payer link, as orders do (Identity tombstones the account); order-less released uses are deleted, order-less reservations kept. An account merge moves codes and redemptions.

**Rollout.** No flag (D-CPN-14). Migrations add tables and default-0 columns; existing orders are untouched. The rename of `commerce.manage-vouchers` to `commerce.manage-coupons` already happened in step 1.

**Tests** (Pest; each task its own test file):

- `CouponPricer` dataset: stacking order, compounding percent, per-order split across 19 % and 7 %, floor at zero, unit cap most-expensive-first, gross vs net lines, §19, reverse charge.
- `ValidateCouponCode`: every reason code, owner mismatch as `unknown`.
- Concurrency: two reservations of the last use, one wins.
- Lifecycle: each transition from its real trigger event.
- Credit-note pro-rating sums to `line_net`; quantity reduction on a discounted line.
- €0 cart checkout; €0 invoice order.
- Factur-X XML of a discounted invoice and credit note through the existing validator.
- Token API: the permission check, dry run, cross-brand 404.
- Messaging topic and template; GDPR export and erasure.
- Vitest: code field, "Available for you", totals block.

## 13. Out of scope, and where gift vouchers will go

Out of scope: gift vouchers; guest checkout; organisers editing prices on placed orders; checkout through the API; organiser-created registrations taking codes; a discount bookkeeping account.

Gift vouchers will be a **payment method**, not a price change: a voucher is sold (VAT at sale for a single-purpose voucher, at redemption for a multi-purpose one, §3 Abs. 13–15 UStG), held as a liability with a balance, and redeemed as a `Payment` against an order's total. They share the code field and the throttling of this design and nothing of its pricing.

## 14. Rulings taken while planning (2026-10-08)

- R1 Mail opt-out is the topic's footer link to `/settings/notifications` (D-CPN-13).
- R2 Targeting reads `binding_context['registration_type_ids'][0]`; no new key.
- R3 A waitlist reservation is released on `WaitlistOfferExpired` only; nothing sets `WaitlistState::Withdrawn`.
- R4 €0 orders settle through `SettlementAccount::PROVIDER_NONE = 'none'`.
- R5 Metric names carry no module prefix; the panel lives in `contrib/observability/src/sale.mjs`.
- R6 The Token API's gate is the dispatcher's `Permission::ManageCoupons` check (ADR-0073).
- R7 `EventAudienceContributor::userIdsFor()` on the existing interface, aggregated by `EventAudience::userIdsFor()`.
- R8 Cart lines are always gross; only invoice-type direct orders carry `net`.
- R9 `OrderCancelled` releases for `payment_window_expired`, `registration_cancelled`, `reversal_unpaid` only; a whole `OrderRefunded` releases a spent use.
- R10 `ValidateCouponCode`, `CouponPricer`, `CartPricing` and the value objects live in `Konventix\Commerce\Coupons\`.

### Rulings taken while building

- A pay-again order (ADR-0081 `RequestSettlementAgain`) for an invoice-type registration prices from the registration's existing coupon reservations and never reserves a code twice.
- A coupon's kind and value cannot be edited once one of its uses is spent; name, dates, limits and targets stay editable (issued documents carry the old allowance).
- The registration form's slot is `registration.coupons`, one component with the modes `field` (invoice-settled types), `hint` (an `instant` type: the signed-in person's own fitting codes, redeemed in the cart) and none. The hint does not look at the price, so a free instant type with a personal code still shows it.
- My account → Coupons derives a state per code (`switched_off` when the code or its coupon is disabled or archived) and lists switched-off codes last.
- Account merge: the survivor keeps a code it already holds for a coupon; the closed account's duplicate stays with the closed account and is reported as a conflict. Codes kept after an erasure stay bound to the tombstone.
- Personal-code e-mails are matched to accounts through `Platform\Users\UserDirectory::idsForEmails()`; addresses without an account are reported, not invited.
