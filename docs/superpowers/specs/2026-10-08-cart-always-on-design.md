# The cart is always on — design

Date: 2026-10-08 · Target release 0.23.0, step 2 of 3 (after the Commerce ADR-0015 conversion, before coupons — `2026-10-07-coupons-design.md` §2) · Modules: Commerce, Registration, Platform, Identity · Decision record: ADR-0080 (amends ADR-0047)

## 1. Goal

ADR-0047 put the shop behind a per-brand Pennant feature, `commerce:shop`, because Commerce is Core and cannot be switched off. In practice a brand with the shop off is not a choice anyone makes for its own sake; it only means registrations settle one way and products not at all. Coupons (step 3) need one place where codes live, and that place is the cart.

After this step every brand has a cart: every `instant` registration settlement becomes a cart line, products are sold wherever a brand has them, and the flag is gone from code, data, console and tests.

## 2. Operator rulings (2026-10-08)

| ID | Ruling |
|---|---|
| D-CAO-01 | Retire the flag completely — no "always true" definition left behind. |
| D-CAO-02 | A brand with no payer-selectable settlement account (only `manual`) checks out in the cart with a "Pay as instructed" option; every brand uses the cart. |
| D-CAO-03 | Topbar: "Shop" shows when the brand has at least one published product; "Cart" shows for a signed-in person whose cart has live lines. |
| D-CAO-04 | One hold rule for everyone: the cart's 20-minute hold (`Cart::LIFETIME_MINUTES`), renewed by every cart change; after checkout the order's own window applies. |

## 3. Settlement path

### 3.1 Every instant registration goes through the cart

- `CreateOrderOnSettlementRequested` drops its flag check:
  - `instant` → `PlaceRegistrationLineInCart` (system actor `commerce:settlement-requested`), always;
  - `invoice` → `PlaceOrderFromSettlementRequest`, a direct order, unchanged;
  - no brand context (cannot happen for a real request) → a direct order as today, so the listener never throws.
- `RegistrationController::store` sends an instant registrant whose settlement was requested to `commerce.cart.show` with the "Added to your cart" toast, always. The branch that redirected to `/pay/registration/{ulid}` goes. Free, `invoice` and approval-pending registrations keep going to `registration.mine.show`.
- The registration's cart hold (`registrations.cart_hold_expires_at`, `RecordCartHoldOnLinePlaced`), the confirmation mail's cart fields (#210) and the cancellation on `CartLineExpired`/`CartLineRemoved` apply to every brand, unchanged in shape.

### 3.2 Manual checkout in the cart (D-CAO-02)

Today a brand without any connected account settles through `manual` (no `SettlementAccount` row; "the honest description of booking a bank transfer by hand"). With the shop off its instant registrations get a direct order that is never swept, and `pay/Show.vue` tells the payer their details arrive with the confirmation. A cart cannot check out there, because checkout needs an account the payer can pick (`OfferedSettlementAccounts::isPayerSelectable`: hosted or deferred).

- **When it is offered.** Exactly when `OfferedSettlementAccounts::forCart($cart)` is empty for the brand. As soon as one selectable account exists (hosted, bank transfer, on-site), "Pay as instructed" is not offered and is refused if posted.
- **What the payer sees.** The choose step shows one option, "Pay as instructed", with the same explanation `pay/Show.vue` gives a manual order today (details follow with the confirmation; the ticket follows once the payment has been received). The confirm step, its contract-consent gate (ADR-0066 §6.3) and the billing fields are unchanged.
- **What checkout does.** `PlaceOrderFromCart` accepts "no account" (the `manual` provider) under the rule above, places the order exactly as a direct manual order is placed today (same order and payment state, so the console's `BookManualPayment` books it the same way), starts no payment, marks the cart `checked_out`, and redirects to the order page.
- **No sweep.** `ExpireCarts::expireCheckedOutCarts()` must not cancel such an order: like a deferred order (ADR-0071 point 7) it holds its lines until a person books or cancels it. The predicate is the same population `ExpireRegistrationOrders` already exempts ("only orders that had a hosted payment window to miss").
- **Authorization.** `PlaceOrderFromCart` stays a `Capability::Authenticated` buyer Action with the payer rule; the manual branch adds no capability.

### 3.3 Hold time (D-CAO-04)

The 20-minute cart hold applies to every brand until checkout. After checkout the order's window applies: hosted 60 minutes (`Cart::CHECKOUT_GRACE_MINUTES`), deferred until the due day, manual none. A brand that had the shop off moves from "direct order, 60-minute window" to "cart hold, then the order's window"; the confirmation mail already names the cart deadline.

### 3.4 Old direct orders keep working

Brands that had the shop off may hold unpaid direct `instant` registration orders (`settles_type = 'registration'`) with pay links in mails already sent. These stay served, unchanged:

- the order-first branch of `CheckoutController` (`/pay/registration/{ulid}`) and `/pay/order/{ulid}`;
- `PayLink`'s preference for `commerce.pay.show` on registration-settled orders;
- `ExpireRegistrationOrders` and its schedule (`commerce:expire-registration-orders`), which also sweeps nothing new after the deploy.

The sweep and the order-first pay branch can be retired in a later release once no pending direct `instant` order remains; that is a TODO note, not part of this step.

## 4. What people see

### 4.1 Routes

- `/shop`, `/shop/{slug}` and the `/cart*` group drop `ensure-feature:commerce:shop`.
- Platform gains a middleware alias `ensure-brand` (`EnsureBrandContext`): 404 when `BrandContext::current()` is null, nothing else. It replaces the brand check `ensure-feature` performed, so the shop and cart still 404 on hosts without a brand (admin host, operator host).
- `ensure-waiting-room` stays after it. The waiting room (`commerce:waiting-room`) is still a per-brand feature and now guards `/shop` and `/cart` on every brand that switches it on.

### 4.2 Navigation (D-CAO-03)

- `Platform\Navigation\NavigationItem` gains an optional `?Closure $visible` (resolved per request in `NavigationRegistry::visible()`, after the existing filters, like `badge`). The `feature` field stays: it is a Platform mechanism, and other modules may use it.
- "Shop" (`/shop`): visible when the current brand has at least one published product. One `exists()` query per render.
- "Cart" (`/cart`): visible when `CartSummary` counts live lines for the signed-in person (the badge's own number); hidden for guests and empty carts.

### 4.3 Surfaces that read the flag today

| Surface | After |
|---|---|
| `/shop` page (`ShopController::index`) | Reachable on every brand; lists registration offers (#240) and products, "No merchandise yet." without products — unchanged page. |
| `ShopLandingCard` (`event.landing` slot) | Registered without `feature`; already renders nothing for an event without products. |
| Welcome mail (`AuthMailer`, `WelcomeMailData::$shopUrl`) | `shopUrl` set when the brand has at least one published product, else null. |
| `ProductPageUrls` | No flag check; product links on My orders, cart and pay pages wherever products exist. |
| `CartSummary` | No flag check; 0 for no brand or a guest, as before. |
| Brand edit page, Features card | "Shop" toggle gone (registry entry removed); the waiting room stays. |

## 5. Rollout and records

- **Data.** A Commerce migration deletes the stored Pennant rows for `commerce:shop` from `features`. Nothing is backfilled.
- **In-flight work.** None needed: a registration submitted before the deploy has its order or its cart line; new instant registrations go to the cart from the deploy on.
- **ADR-0080 "The cart is always on"** amends ADR-0047 points 1 and 3, adds the manual checkout and the navigation rule. ADR-0047's status line gains "Amended by ADR-0080"; its text stays as decided (as with its #133 amendment).
- **Docs.** Commerce, Registration and Identity `SPEC.md`, the Commerce and Registration `TODO.md` lines describing shop on/off, and the coupons spec §2 (step 2 done).
- **Seeders.** `DemoCommerceSeeder` and `DemoRushSeeder` stop activating `commerce:shop` (the rush seeder keeps the waiting room).
- **Release.** Ships in 0.23.0 with steps 1 and 3. Release note: every brand now has a cart; brands without a payment account check out with "Pay as instructed".

## 6. Tests

- **Removed or rewritten:** the ~130 `activateFeature('commerce:shop')` calls go; tests that pinned shop-off behaviour change to the new rule — `/shop` and `/cart` 404 without the flag (now: 404 only without a brand), `InstantCartHandoffTest`'s pay-page branch, `ProductPageUrls` empty, welcome mail without a link, `SeedDemoDataCommandTest`'s "fair stays off", `DryRunTest`'s shop route-prefix mapping.
- `BrandFeaturesTest` uses `commerce:shop` as its example; it moves to a test-only feature it registers itself, so it no longer depends on a Commerce feature.
- **New:**
  - every instant settlement lands in the cart on a brand that never had the flag; `invoice` stays a direct order;
  - manual checkout: offered only without a selectable account, refused when one exists, places the order without a payment, the console books it with `BookManualPayment`, `ExpireCarts` leaves it alone;
  - navigation: "Shop" with and without published products, "Cart" with and without live lines, hidden for guests;
  - `ensure-brand`: 404 without brand context, passes with one;
  - an old direct `instant` order created before the change is still payable at `/pay/registration/{ulid}` and still swept by `ExpireRegistrationOrders`;
  - the migration removes `commerce:shop` rows and leaves `commerce:waiting-room` rows.
- The Commerce ADR-0015 architecture test and `tests/Unit/ArchitectureTest.php` stay green; new or changed Actions follow the step-1 pattern.

## 7. Out of scope

- Coupons (step 3).
- Retiring `ExpireRegistrationOrders` and the order-first pay branch (later, once no old direct orders remain).
- Any change to the waiting room, the cart's undo window, one-order-per-checkout or the refund rules.
- Brand-role UI for `commerce.manage-brand-settings` (#434).
