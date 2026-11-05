# Commerce — Specification

> Stable document. Describes what this module *is*. Task tracking lives in
> `TODO.md`.

## Purpose

Commerce owns **money**: what was ordered, what it costs, what was invoiced,
what was paid, and what still is not. Its `Order` and `Invoice` entities are
the **source of truth**, not a mirror of a payment provider's state (ADR-0006).
Stripe, Mollie, PayPal, and bank transfer are **settlement adapters behind one
contract** — replaceable, non-authoritative, and never the place where order
truth lives. Invoice-settled exhibitor business has no checkout session to hang
state on, and the association's bookkeeping needs proper invoices; both
requirements point at the same answer, which is that the domain model leads and
the provider follows.

The platform **never holds funds** (ADR-0007). Money flows directly from the
participant to the operator running this instance, through that operator's own
PSP account — Stripe's since ADR-0058, Mollie's and Unzer's through the brand's
own key. Anything else would make Konventix a payment service and trigger
BaFin/ZAG licensing.

## Owns

- **`Product` and `ProductVariant`** — the shop's catalogue (ADR-0047,
  roadmap slice 24). A `Product` belongs to a brand and optionally names one
  event by plain ULID (ADR-0014, never a foreign key — Commerce never reads
  Event's tables for it). `SaveProduct` accepts only an event of the
  product's own brand — the list the editor offers, Platform's
  `ConsoleEventSources::eventsFor()` — or the event the product already
  names, so one archived since does not block an unrelated save (#597);
  `unit_amount_net`, `tax_class` and `price_display` are its defaults. A `ProductVariant` is the purchasable line — a size, a
  colour, or, for a product without variation, the single implicit row
  `SaveProduct` creates so every product has exactly one stock counter. The
  operator console for both lives at `/admin/products`
  (`ProductAdminController`), gated on `commerce.view-products`/
  `commerce.manage-products`. The public storefront is `/shop` and
  `/shop/{slug}` (`ShopController`), on every brand (ADR-0080:
  the shop is no longer a feature, there is no switch and no module gate; the
  navigation entry and the welcome mail's shop link appear once the brand has
  a published product). Only published products are listed; a sold-out one
  (every variant at `remaining() === 0`) still shows, badged, rather than
  disappearing. The product page's buy button posts straight to
  `commerce.cart.lines.store`; a guest sees a sign-in link in its place.
  **Stock is a quota in the Registration sense**: `stock_capacity` and
  `stock_consumed` are counters only, copied from `Quota`'s contract rather
  than imported (ADR-0004) — `consumeStock()`/`releaseStock()` never lock or
  open a transaction themselves, callers do that under their own Action's
  `DB::transaction`. `sku` is unique per brand only when set, so many
  implicit variants with no sku never collide.
- **The shop catalogue's pre-order layer — categories, youth protection,
  pre-order deadline, deposit (F5a, #566; D-COM-26, D-COM-27, D-COM-30,
  D-COM-33).** The first step of the drinks pre-order (SX31); fulfillment,
  pickup code, ticket binding and handover are F5b and are *not* here.
  - **`ProductCategory`** (`product_categories`) is a brand-scoped entity of
    its own — name, slug (unique per brand), `position`, an optional
    description and an optional **default pre-order deadline** (an instant,
    like a registration type's sales window: ISO-8601 with an offset in and
    out, `SaveProductCategoryData::defaultPreOrderDeadlineInstant()`
    normalises to UTC). A product belongs to **at most one** category
    (`products.category_id`, nullable, a within-module foreign key without
    `ON DELETE SET NULL`). Existing products stay **uncategorised** (the
    migration invents nothing) and the shop lists them under one default
    heading, "Other", after every category; a shop none of whose products has
    a category keeps its plain list without headings. `DeleteProductCategory`
    **refuses while any product still belongs to the category**: a deleted
    category's default deadline would silently stop applying and goods that
    were closed for ordering would open again. Tax stays on the product —
    drinks at 19 % and food at 7 % share a category. The console is
    `/admin/product-categories` (`ProductCategoryAdminController`, Queries
    `ProductCategoriesQuery`/`ManagedProductCategoriesQuery`, Actions
    `SaveProductCategory`/`DeleteProductCategory`), gated **exactly like the
    products** (`commerce.view-products` / `commerce.manage-products`, no new
    capability), ordered by position then name, brand-bound in the console
    selection; the product editor takes the category from the product's own
    brand's categories and `SaveProduct` refuses another brand's. The shop
    (`/shop`) orders categories by `position` (ties by name, then id) and
    products by name inside each; the order is part of the cached snapshot,
    and any category write bumps the brand's `shop` scope
    (`InvalidateShopCatalogue`).
  - **`products.age_restriction`** (`AgeRestriction`: `none`, `16`, `18`) is a
    **mark, not a gate**: the shop listing, the product page and the cart line
    show it (`AgeRestrictionBadge`) and nothing refuses a purchase on it. The
    confirmation that the person collecting is old enough is the handover's
    (D-COM-33, F5b).
  - **The pre-order deadline** is `products.pre_order_deadline_at`; a product
    without one inherits its category's default (`Product::preOrderDeadline()`:
    the product's own wins in both directions — it can reopen a closed
    category or close an open one early). The deadline instant itself is
    closed. It is enforced where the buyer commits: `AddProductToCart` and an
    *increase* in `ChangeCartLineQuantity` refuse with
    `PreOrderClosedException` (the controller shows its message — product name
    and the moment on the brand's clock in the operator's date format — as a
    refusal of `quantity`), `PlaceOrderFromCart` refuses a cart that still
    holds a closed product (the controller sends the buyer back to the cart
    with the reason; the cart page marks the line, `CartLineData::$preOrderClosed`,
    and the buyer removes it). Giving units back is always allowed, and a
    resumed pending order is not re-checked: it was placed legitimately and is
    owed. The shop shows the effective deadline; `preOrderClosed` is **never
    cached** — `ShopProductCache::withLiveStock()` recomputes it per response
    from the cached deadline — so only the guest page cache (10 s) can show a
    stale state, and the server refuses regardless. No per-person limit
    (D-COM-30): the limit is the variant stock.
  - **Deposit (Pfand, D-COM-26, D-COM-34).** `deposit_gross` per unit on a
    product and, optionally, on a variant — **gross**, VAT included: the
    amount the buyer pays (D-COM-34, #597). A fixed gross deposit — 0,25 EUR
    for a single-use bottle, § 31 VerpackG — cannot be hit across quantities
    from a two-decimal net amount (0,21 × 100 = 24,99 EUR), so the operator
    types the gross and Commerce derives the rest. The variant's own amount
    wins, an explicit `0.00` on a variant means "none on this size", zero or
    empty on a product means none (`ProductVariant::effectiveDepositGross()`);
    the editor's fields are "Pfand (brutto)" and "Pfand überschreiben
    (brutto)". `AddProductToCart` snapshots it on the new cart line
    (`cart_lines.deposit_gross`, kept on a merge like the price). The cart
    shows it as **its own row** right under the goods ("Pfand — <item>", same
    quantity, no controls) — derived on every render by `CartPricing` from
    the goods line, never a second `cart_lines` row, so it cannot drift from
    the quantity and needs no soft-removal, restore or expiry of its own. It
    is calculated **behind the goods in the same `TaxCalculator` pass at the
    goods' tax class, as a gross-entered line** (`unit_amount_gross`): the
    line's gross is exactly quantity × the deposit, its net
    `round(gross × 100 ÷ (100 + rate), 2)` (scale 4, half up — the
    conversion `CouponPricer::toNet()` makes for a gross-displayed line) and
    its VAT the rest, so net + VAT is the gross to the cent and the line is
    rounded once, like every other. The per-unit net the order line, the
    Rechnung and the Gutschrift print is the same conversion of one unit —
    the closest two-decimal figure, not a factor of the line (0,25 at 19 %
    and 100 units: 0,21 per unit, 21,01 + 3,99 = 25,00 for the line), the way
    the cart's per-unit gross is; BT-131 is the line net, the VAT breakdown
    (BG-23) and the totals are sums of the lines exactly as before, and no
    EN 16931 rule multiplies BT-146 by BT-129. Under reverse charge the buyer
    pays the net the gross contains, under § 19 UStG the amount as entered
    (there is no VAT in it). The deposit is never a `PricedLine`: no coupon
    discounts it, it does not count towards a coupon's minimum order, it is
    part of the subtotal and the total. The shop shows the entered gross
    (`ShopProductData`/`ShopVariantData::$depositGross`) and, on a
    net-displayed product, the net it contains (`$depositNet`).
    `PlaceOrderFromCart` writes it as an **order line of its own** right after
    the goods line (`settles_kind = 'deposit'`, `settles_ref` = the variant id
    the goods line carries, `OrderLine::KIND_DEPOSIT`), with the goods' class
    and snapshotted rate — so it is on the order page, in the mails and on the
    Rechnung (`InvoiceDocumentRenderer` renders order lines: one more
    position in the same gapless series, one tax group per rate, totals and
    ZUGFeRD summation unchanged in shape). Registration ignores the kind;
    `OfferedSettlementAccounts` treats an order of goods and deposits as goods
    only (no payment at the door). **A refund of the goods refunds the
    deposit**: `ResolveCreditNoteLines` adds, for every picked product line
    that has a deposit line, the same number of units of the deposit line
    (capped at what it has left, not doubled when the deposit was picked too),
    so the provider amount and the credit note's lines agree for both callers
    of `handle()`; picking only the deposit line (a deposit given back alone)
    stays possible, and the refund dialog says the deposit follows
    (`OrderCreditLineData::$hasDeposit`). A deposit line is **credited on its
    gross**: k units credit `round(line gross × (credited + k) ÷ n)` less what
    earlier notes took — exactly k × the deposit — the VAT share the same way
    (cumulative, never below zero) and the net the rest; the note that
    reaches the last unit takes the rest of all three, as for every line.
    Returns of empties are out of scope.
    The migration `2026_10_30_100000_enter_deposits_gross` renamed
    `deposit_net` to `deposit_gross` on `products`, `product_variants` and
    `cart_lines` and converted what was there: net × (1 + the class's
    statutory rate), half up to cents (0,21 at 19 % → 0,25; 0,50 at 7 % →
    0,54; a variant takes its product's class, a cart line its own snapshot).
    Order lines, invoices and credit notes keep what they charged. No
    released version carried deposits (F5a ships with 0.34.0).
  - **Sizes and crates (D-COM-27)** are variants, no new concept: the editor
    now says to label them with the size ("0,33 l", "Kasten 20 × 0,5 l") and
    each variant carries its own price, deposit and stock; the shop's variant
    select shows them.
- **The shop's fulfillment model — one way of handing over per order,
  pickup at the event, the line status (F5b, #587; ADR-0087; D-COM-21,
  D-COM-22, D-COM-24, D-COM-25, D-COM-28, D-COM-31, D-COM-33).** The second
  step of the drinks pre-order; the pickup code, its QR, the pickup mails and
  the reminder are the next bullet (F5c), the pickup point's console and the
  picking list F5d, the entrance PWA's handover (Platform's `PickupHandover`,
  ADR-0087 points 6 and 10) F5e.
  - **`products.fulfillment_type`** (`FulfillmentType`: `none`,
    `pickup_at_event`, `pickup`, `shipping`; not nullable, every existing
    product is `none`) sits beside `age_restriction`, is written by
    `SaveProduct` (`SaveProductData::$fulfillmentType`) and shown by
    `ProductData`, `ShopProductData` and the editor's own field
    (`ProductFulfillmentField`). `SaveProduct` refuses `shipping` (an enum
    case only, D-COM-28 — the editor offers it disabled, "soon") and a
    `pickup_at_event` product without an event.
  - **One target per cart and order (D-COM-21).** Every live cart line names
    a target — its product's type, and for `pickup_at_event` the event too;
    a registration line is `none` — and `Fulfillment\CartFulfillment` keeps a
    cart to one: `AddProductToCart` refuses a product of another target under
    the cart's row lock (`FulfillmentRefusedException`, reason `mixed` or
    `other_event`; the store endpoint shows its message on `quantity`, and it
    says "complete or empty your cart first" because a payer has one open
    cart). The registration form places its line without asking — refusing it
    would fail the registration — so `PlaceOrderFromCart` asks again and
    refuses a mixed cart before the order exists; the controller sends the
    buyer back to the cart with the reason (a toast), and the cart page says it
    first (`CartData::$fulfillmentProblem`, the Continue buttons disabled and
    described by it). The type is read from the products when asked, never
    snapshotted on the cart line. The order carries it:
    `orders.fulfillment_type` (`none` for every order of tickets and every
    order placed before).
  - **`pickup_at_event` needs a ticket the buyer holds (D-PLT-23, ADR-0085).**
    `CartFulfillment::guardOrderable()` asks Platform's `TicketHolding` when
    the goods go into the cart and again at checkout (a ticket revoked
    meanwhile refuses the checkout, reason `no_ticket`), together with the
    event's pickup point (below; reason `no_pickup_point`) and the product's
    event (reason `no_event`). The order is bound to the product's event
    (`orders.event_id`) and to the ticket the buyer held at checkout
    (`orders.admission_id`, `TicketHolding::admissionIdFor()`); the ticket is
    **not locked** — the pickup code is the credential, the admission only a
    hint for the console (D-COM-23). A product order of another type takes
    `event_id` from its products' event (`Orders\OrderEventLink`: a product
    naming an event votes, one without abstains; a product of two events, or
    a registration the read model does not know, leaves the order unlinked).
  - **The pickup point (D-COM-25)** is Commerce's own projection of
    Resources' stations: `ProjectEventStation` upserts
    `commerce_event_stations` (`EventStation`, brand-scoped, one row per
    station, every type, `removed` kept as a flag) from `StationChanged`;
    `resources:replay-stations` is the backfill. `Fulfillment\PickupPoints`
    resolves an event's pickup point as its one station of type `pickup` that
    is published, active and not removed — none or several resolve nothing,
    and the goods cannot be bought: the shop shows them without a buy button
    (`ShopProductData::$pickupPointMissing`), the cart and the checkout
    refuse. The product editor lists every event's state
    (`PickupPointStatusData`: `none`, `one`, `several` with the competing
    names) and warns. The order binds to the event, not to the station: the
    order page names the event's pickup point as it is now
    (`Fulfillment\DescribeFulfillment`). The projection bumps the brand's
    `shop` cache scope, which caches each product's pickup point.
  - **`pickup` (D-COM-28)** is collected at the operator's postal address
    (`Fulfillment\OperatorPickupAddress`, through Platform's
    `OperatorSettings`): the shop names it once on the listing and on the
    product page (a page prop, never cached with the products), the cart and
    its confirmation step, the order page and the confirmation mails name it
    too.
  - **Where the buyer reads it:** `FulfillmentNote` on the product page, the
    cart, the confirmation step and the order page ("Collected at the event,
    at “Infopoint”", the ticket rule in the shop, and that goods not collected
    by the end of the event are forfeited, D-COM-29); a short line per product
    on the listing. `commerce.order-confirmation` and
    `commerce.order-confirmation-bank-transfer` carry `fulfillmentType`,
    `pickupPointName` and `pickupAddress` and render one shared block
    (`CommerceServiceProvider::FULFILLMENT_MAIL_DE`/`_EN`); the bank-transfer
    mail's "your ticket follows" sentence is said for `none` only.
  - **The line status (D-COM-24, ADR-0087 point 4).** A goods line of a
    pickup order (`pickup_at_event` or `pickup`; never a deposit or
    registration line) carries `order_lines.fulfillment_status`
    (`FulfillmentStatus`): `paid` the moment the order is paid
    (`Fulfillment\PaidHandoverLines`, in `RecordPaymentSuccess`'s
    transaction; a line already further keeps its state on a repayment), then
    `prepared`, then `handed_over`, never back; `handed_over_quantity`,
    `prepared_at` and `handed_over_at` beside it. **`MarkLinePrepared`** (one
    line; a second prepare is a no-op) and **`HandOverLines`** (one order, a
    quantity per line; partial handovers keep the line `prepared` until its
    last unit; credited units are not left to hand over; a line marked 16 or
    18 needs `ageConfirmed`, D-COM-33; a line never prepared is prepared on
    the way) are the only writers. Both lock the order row before its lines,
    refuse with `HandoverRefusedException` before writing (an order not
    `paid`, a line without a status, of another order, already handed over,
    more units than are left), and announce every move after the commit as an
    `AuditableEvent` — `OrderLinePrepared` (`commerce.order-line.prepared`)
    and `OrderLineHandedOver` (`commerce.order-line.handed-over`, one per
    line) — as the person who dispatched them (D-COM-31). Capability:
    `commerce.manage-products`, the shop's management capability its starting
    role holds — D-COM-31's "existing order-management permission"; no new
    one. The pickup point's console (F5d, below) is the screen that calls
    them; the entrance app follows later.
  - **Bank transfer before the event (D-COM-35, #597).** A transfer for a
    `pickup_at_event` order is due at the latest on the calendar day before
    the event's first day, read on the event's own clock
    (`Settlement\PickupTransferLimits`, from Commerce's `EventSchedule` read
    model — Commerce never reads Event's tables): `BankTransferSettlementAdapter`
    writes the earlier of the account's payment window and that day as
    `settlement_due_on`, so an order placed on the day before the event is due
    that same day. Once that day has passed in the brand's calendar — and
    while Commerce does not know when the event starts (an event older than
    the projection before `event:replay-details` ran) — bank transfer is
    **not offered** for the order: `OfferedSettlementAccounts` drops it from
    the cart (`displayForCart()`, `forCart()`, `fitsCart()`, so
    `PlaceOrderFromCart` refuses it too) and from an order's pay page
    (`forOrder()`, `StartOrderPayment`), leaving the methods that settle at
    once, and the cart page says why (`CartData::$transferNotice`). An order
    still unpaid lapses through the existing cancellation of overdue
    transfers (`CancelOverdueBankTransferOrders`, an operator's decision,
    ADR-0071 point 7) — overdue from the event's first day on. A deadline an
    operator extends by hand (`ExtendSettlementDeadline`) is not capped.
  - **Metrics:** `konventix_fulfillment_refusals_total{brand, reason}`
    (every refusal of `CartFulfillment` except the cart page's own preview)
    and `konventix_pickup_lines_total{brand, outcome}` (`prepared`, `partial`,
    `handed_over`, `RecordPickupMetrics`), on the sale dashboard's "Waiting
    room and stock" row.
- **The pickup code, its QR, the pickup mails and the reminder (F5c, #589;
  ADR-0087 point 5; D-COM-22, D-COM-23, D-COM-29, D-COM-32, D-COM-33).** The
  third step of the drinks pre-order.
  - **The pickup code** (`orders.pickup_code`, `Fulfillment\PickupCode`) is the
    opaque `XXXX-XXXX` code of a paid order that has goods to collect —
    `pickup_at_event`, and `pickup` at the operator's address too, the same
    mechanism. Eight characters from an alphabet without 0/O and 1/I/L (31^8
    codes per brand), unique per brand (`orders` has a unique index on
    `(brand_id, pickup_code)`; `Fulfillment\PickupCodes` draws again before it
    writes and survives a race in a savepoint, so the payment's transaction is
    never aborted). **Drawn when the order is paid, never before** —
    `RecordPaymentSuccess` calls `PickupCodes::assign()` beside
    `PaidHandoverLines`, in the same transaction, so a paid pickup order
    without a code cannot exist; null for an unpaid order and for every order
    of type `none`; kept when an order is repaid after a reversal. The code
    identifies the order and nothing else: not a KVX1 token, not signed, not
    derived from the ticket, never known to Admission. **Whoever shows it
    collects (D-COM-23).**
  - **The QR** encodes `KVXP1.<code>` (`PickupCode::qrPayload()`): the prefix
    is what the entrance app's prefix dispatch (ADR-0087 point 6) recognises —
    `PickupCode::isScan()` — so a pickup QR is never taken for a `KVX1.`
    ticket token and the other way round; no secret in it, the lookup is online
    only. `PickupCodeImage` renders it server-side (bacon-qr-code,
    error correction M, four-module quiet zone) as SVG for the order page and
    as a **PNG embedded in the mails' HTML body** (`<img src="cid:…">`, inline
    part `pickup-code.png`, base64 in the delivery log's JSON column —
    Messaging's `AttachmentData` `contentId` and `base64` options, SPEC.md of
    Messaging): Gmail and Outlook do not render an SVG attachment. The code is
    in the text beside the image, so a client that blocks images loses nothing
    but the picture. `PickupCode::normalise()` reads a typed, pasted or scanned
    string back to the canonical code: case, any whitespace, every kind of dash
    (hyphen, en and em dash, non-breaking hyphen, minus sign, soft hyphen),
    zero-width characters and the prefix are all forgiven; a character outside
    the alphabet is not.
  - **The order page** (`MyOrderDetailData::$pickup`, `MyPickupData`,
    `PickupCodeCard.vue`) shows, for a `paid` order only, the code in large
    type beside the QR, a line saying who shows it collects, the photo-ID
    line while a 16/18 line has units left (D-COM-33), and where each goods
    line stands (`PickupLineData`: paid, prepared, handed over, units
    collected). The pickup point and the forfeit note (D-COM-29) are the card
    above it (`FulfillmentNote`). Nothing before the payment, after a refund
    or for a `none` order.
  - **The mails.** `commerce.pickup-code` (`SendPickupCodeMailOnOrderPaid`, queued
    after the commit, once per order by `MessageAlreadyLogged`) goes to the
    payer the moment a pickup order is paid, whichever way — a card payment
    gets no other mail with the code, a free order's confirmation is queued
    with the placement, before its payment settles. It carries the code, the
    ordered lines, the event's name and start on the event's own clock, and
    the QR attached. `commerce.payment-received`, a paid
    `commerce.order-confirmation` and the unpaid confirmations render the same
    passage (`CommerceServiceProvider::FULFILLMENT_MAIL_DE`/`_EN`, one block):
    the pickup point (or the operator's address), the forfeit note, **the code
    — or, before the payment, the promise that it follows in a mail of its own**
    — and the photo-ID line when any good is marked 16 or 18. The payment-received
    mail now names the pickup point (F5b's open item). Pickup at the organiser
    says no forfeit (there is no event). Transactional: no topic, no opt-out.
  - **Event schedule read model.** `commerce_event_schedules` (`EventSchedule`,
    brand-scoped, one row per event: name, `starts_at` as the organiser's wall
    clock, `timezone`, `cancelled_at`) is fed by `ProjectEventSchedule` from
    `EventCreated`, `EventRescheduled`, `EventDetailsUpdated` and
    `EventCancelled` — each handler writes only what its event carries, the
    way Admission's summary does, and a replay (`event:replay-details
    --with-state`, which includes the cancellation) rebuilds it. `startsAtInstant()`
    reads the wall clock in the zone (ADR-0027).
  - **The reminder (D-COM-32).** `commerce:remind-pickups`, every quarter hour
    (`11,26,41,56`; `withoutOverlapping(15)` — a killed run frees its mutex after
    a quarter hour, not a day, and overlap is harmless since the stamp is taken
    under the order's lock), dispatches `RemindPickupOrders` as the system actor of
    that name. `PickupReminderClock` says when an event's reminder is due:
    09:00 on the calendar day before the event's first day, read in the
    event's zone (the day is subtracted from the wall-clock date, so the hour
    is 09:00 on both sides of a clock change), until the event starts; never
    for a cancelled event or one whose start is unknown. It reminds **paid
    `pickup_at_event` orders of that event that still have a unit left to hand
    over** (`PickupStanding`: handed-over and credited units do not count),
    have a payer, and were paid **before** the reminder's morning, compared as
    instants (the sweep binds `paid_at <= due` in UTC; an order paid later got
    its code mail within the day). Exactly once per order:
    `orders.pickup_reminder_sent_at` is set under the order's row lock before
    the mail is queued, so overlapping runs cannot both send, and a moved date
    does not re-arm it; a send that threw gives the stamp back (the next tick
    retries), one refused for want of an address keeps it. `commerce.pickup-reminder`
    names what is still to collect and repeats the code, the point, the forfeit
    note and the ID line, with the QR embedded. Transactional, like the code
    mail (it repeats what the guest needs for goods they paid for). Counted by
    `konventix_pickup_reminders_total{brand, outcome}` (`sent`, `refused`,
    `failed`; the module-internal `PickupReminderSent`), on the sale
    dashboard.
  - **A buyer without a ticket in their own name is told how to get one.**
    Most buyers who meet `no_ticket` do hold a ticket they never assigned to
    themselves (a ticket is issued without a holder and assigned under "My
    tickets"). The refusal says so and names the way: `FulfillmentRefusedException::noTicket()`
    and `ticketsUrl()` (`admission.tickets.mine`). `Fulfillment\BoughtTickets`
    detects the case "you bought a ticket for this event" from Commerce's own
    rows — a paid order of this payer for the event (`orders.event_id`) whose
    registration still has an admission in `commerce_issued_admissions`, which
    `TicketHolding` did not find in their name — and the message then says it
    outright; asked only on the refusal path. The product page shows the link
    (the error bag's `ticketsUrl`), the cart page too (`CartData::$fulfillmentProblemUrl`),
    and the shop note says it before anyone is refused.
  - **The lookup (for F5d and the entrance app).** `Queries\PickupOrdersQuery`
    (capability `commerce.manage-products`, the one the handover needs; the
    system actor may read it for the contract) returns the paid orders with
    goods to collect of the given brands (`[0]`), optionally of one event
    (`[1]`), optionally matching a term (`[2]`: the code, however typed or
    scanned, or its first characters; the order reference; the buyer's name or
    e-mail, billing party and account), optionally only those with a line not
    handed over (`[3]`). `Fulfillment\PickupOrderViews::forOrders()` turns them
    into `PickupOrderData`: the code, the reference, `PickupLineData` per goods
    line (ordered, handed over, credited, **left**, status, age mark), `open`,
    the highest age mark among the units left, and the two hints of D-COM-23 —
    `buyerName` (the account that bought and, at checkout, held the ticket;
    Commerce keeps no holder of its own and the ticket is not locked, so it may
    have changed hands) and `ticketCheckedIn` (the bound admission has a row in
    `commerce_checked_in_admissions`; null for an order bound to no ticket).
    **Neither hint gates anything: whoever shows the code collects.** A code of
    another brand or event is simply not found.
- **The pickup point's console and the picking list (F5d, #592; ADR-0087
  point 9; D-COM-23, D-COM-24, D-COM-31, D-COM-33).** The fifth and sixth step
  of the drinks pre-order: the screen at the infopoint and the list for the
  buying and the packing. Event-addressed
  (`/admin/events/{event}/pickups`, `PickupAdminController`, selection class
  `EventAddressed` like the cash desk), reached from the Event dashboard's
  Commerce card ("Pickups (n)", once a pickup order is paid, for whoever holds
  the capability). **Every Query and Action is the F5b/F5c one — the console
  has no write path of its own**, and the capability is `commerce.manage-products`
  on every route (a person who may only view products or orders gets 403 on
  the page, both writes, the picking list and its CSV; the Query is asked
  first, so 403 comes before any 404, and an order or event of a brand
  outside the console's selection is simply not found).
  - **The list** (`Fulfillment\PickupConsole`, `PickupConsoleData`) is the
    event's paid orders with goods to collect and a pickup code, oldest paid
    first, narrowed by a **status filter** — `open` (default: anything with a
    unit left), `paid` (still to pack), `prepared` (packed, waiting for the
    guest), `partial` (some units left with a guest, some still here), `done`,
    `all` (`Enums\PickupListFilter`) — and a **search** (`PickupOrdersQuery`:
    the pickup code however typed or scanned, the buyer's name or e-mail, the
    order reference, and since F5d the **ticket reference** — the last eight
    characters of the admission id the order was bound to, as the ticket and
    the attendee list print them, with or without the hyphen). A step is
    `Enums\PickupProgress::of()` over `PickupStanding`'s lines (the arithmetic
    `HandOverLines` refuses on: credited units are not left), carried on
    `PickupOrderData::$progress`, never stored. The numbers on the filter
    (`PickupCountsData`) are over every order the search matches; one page is
    50 orders (`limit`, "show more" in steps of 50 up to 500, `truncated` says
    more match). The search and the filter are the server's: nothing is
    filtered on the client.
  - **The panel** is the order being served: the one the request names
    (`?order=`, wherever it stands — a handover that finishes an order does
    not pull it from under the person's hands) or, with a search and no named
    order, the only match, so typing or scanning a whole code opens the order.
    It shows the buyer, the code, the paid time, the ticket holder's name and
    check-in state **as a hint that says so — whoever shows the code collects**
    (D-COM-23: never a gate), each goods line with ordered / handed over /
    refunded / left, its status and age mark, and the actions: **prepared** per
    line or for all unpacked lines (`prepare`: each line one `MarkLinePrepared`;
    a repeat is a no-op) and **hand over** (`hand-over`: a quantity per line
    through one `HandOverLines`, defaulting to everything left; the rest
    stays). Where a line to be handed over is marked 16 or 18 the panel asks
    the person at the counter to confirm they checked the collector's ID
    (D-COM-33) and does not send without it; the server refuses the same
    without `ageConfirmed` whatever the client does. A refusal of an Action
    (`HandoverRefusedException`) comes back as the form's `handover` error,
    never a 500. Every move is audited as the signed-in person by F5b's events.
    Console-only and online-only (D-COM-33): no on-site sale, no offline mode.
  - **Refresh.** The page asks the server again every 15 s while the tab is
    visible and no request of the panel is on its way
    (`usePollWhileVisible`, a partial reload of the list, the panel's order and
    the numbers), so two counters see each other's handovers; what was typed in
    the panel survives a refresh unless that line's left quantity changed.
  - **The picking list** (`Fulfillment\PickingListReader`, `PickingListData`;
    `/pickups/picking-list` and `.csv`) adds the goods of the event's paid
    pickup orders up **per product variant** (and currency): `total` (ordered
    less credited units, never below what already left), `prepared` (every unit
    of a line that is `prepared` or `handed_over`), `open` (the rest, the
    packers' queue — `total = prepared + open`), `handedOver`, the SKU, and
    the deposit (Pfand, D-COM-26) charged for those units, gross, after the
    credit notes that took some back. The CSV is the console's Excel dialect
    (`Platform\Exports\ExcelCsv`: BOM, `;`, formula-guarded text; the deposit
    with a decimal comma, like the journal export) with the same numbers as
    the page. **The download is audited** (`ExportPickingList`,
    `commerce.picking-list.exported`, one row per brand with the event, the
    order and row counts, never a row), before the stream starts and not at all
    for a refused request or for an event with nothing to list.
  - **Throttle.** Every route spends the `commerce-pickups` budget (240 a
    minute per person: the refresh, a search and a handover share it at a busy
    counter).
  - **Not here:** the entrance app's scan mode (F5e, the next bullet); a
    console list for `pickup` at the operator's address without an event;
    handing back deposits (D-COM-26: returns are out of scope).
- **The entrance app's handover — Commerce's binding of Platform's
  `PickupHandover` (F5e, #607, 0.34.1; ADR-0087 points 6 and 10; D-COM-22,
  D-COM-23, D-COM-24, D-COM-31, D-COM-33).** The seventh step: the door tablet
  at the pickup point hands over what the console hands over, through
  `Fulfillment\CommercePickupHandover` (tagged `PickupHandover::TAG`), which
  has no read or write path of its own — the F5c lookup and the F5b Action.
  - **By the whole code only.** `lookup(brand, event, code)` finds the paid
    pickup order whose code `PickupCode::normalise()` makes of what was typed
    or scanned (`KVXP1.<code>`), through `PickupOrdersQuery` without a term
    plus an exact match, at that brand and event; anything else — half a
    code, a reference, a name or an e-mail, a code of another event or brand,
    an order that is not paid — is not found. The view
    (`PickupHandoverViewData`) is `PickupOrderViews`' order in Platform's
    shape: code, reference, buyer name and ticket hint (D-COM-23, a hint),
    `open`, the highest age mark, and per line ordered / handed over /
    credited / left, `prepared` and the age mark; never the order id.
  - **The handover** dispatches `HandOverLines` as the system actor
    `commerce:pickup-handover` with the quantities, the age confirmation and
    two new, optional arguments: `$expectedHandedOver`, each chosen line's
    handed-over count as the device saw it — checked first, under the row
    lock, refused as `HandoverRefusedException::changedMeanwhile()`, so a
    resend after a lost answer or a second tablet on the same order hands
    nothing out twice — and `$via`, the `HandoverActor`. Every refusal is a
    result (`PickupHandoverResultData`, the exception's `reason` as the
    `PickupHandoverRefusal` code, its message, and the order as it now
    stands); the console passes neither argument and is unchanged.
  - **The audit** stays `OrderLineHandedOver` per line (D-COM-31), now with
    `via` (`entrance_device`), `via_id` (the device), `operator_user_id` and
    `operator_label` in the context: the crew member Admission's name tag
    names is the actor, otherwise the device's system actor
    `admission:entrance-device`. The code is never written to the trail.
    Handovers count on `konventix_pickup_lines_total` like the console's.
- **`Cart` and cart lines** — a person-owned reservation with **two
  lifetimes** (ADR-0047): the first Commerce root that belongs to a person
  before any order exists. While `open`, it locks stock as a quota for
  twenty minutes (`Cart::LIFETIME_MINUTES`); the moment checkout moves it to
  `checked_out`, that same `expires_at` column is reset to a second, longer
  window — sixty minutes (`Cart::CHECKOUT_GRACE_MINUTES`, Task 11 fix round
  1) — the grace a payer gets to finish a hosted checkout page before the
  reservation and the pending order behind it are given up on. A cart is
  never both `open` and `checked_out` at once, so the one column serves
  both windows rather than needing a second. A `registration`-kind line
  also carries `sale_starts_at`/`sale_ends_at` — the sales window
  snapshotted from the settlement request, kept for audit. Frozen at
  creation; a later edit of the type's window does not reach it, and the
  checkout deliberately does not enforce it (#218). The type's payment
  methods, default and terms are snapshotted beside it (ADR-0091, #616).
  `OpenCart::handle(brandId, payerUserId)` finds a payer's open cart or opens
  one, `brand_id` set explicitly rather than from ambient context (a queue
  or admin caller has none) — the partial unique index
  `carts_one_open_per_payer` makes a second concurrent one for the same
  payer impossible, the same read-then-write race `entrants_one_live_per_team`
  closes elsewhere. A `CartLine` is either `product` (locks a
  `ProductVariant`'s stock, keyed by its id, merged rather than duplicated
  on a second add of the same variant) or `registration` (ADR-0047 point 3
  — Task 10 creates these, keyed by the settlement request's own
  `request_key` since a person may hold more than one pending registration
  at once). `AddProductToCart`, `ChangeCartLineQuantity` and
  `RemoveCartLine` all lock the variant row under their own transaction and
  call `Cart::touchExpiry()`, so continued activity keeps the reservation
  alive; `ChangeCartLineQuantity` refuses a registration line with a
  `LogicException`, since its quantity is fixed by the registration itself:
  `PlaceRegistrationLineInCart` takes it from the settlement request (the
  buyer chose it on the registration form, bugfix round 2026-09-21 Task 19)
  and keeps `unit_amount_net` per unit, so the cart shows "3 × 50,00" and
  the checkout multiplies — but the registration holds exactly that many
  quota units, so changing the number here would move the money without
  moving the hold.
  **One lock order for every cart write** (#233,
  `Actions\Concerns\LocksTheCartBeforeItsLines`): the `ProductVariant` row
  where there is one, then the `carts` row, then the `cart_lines` writes.
  `PlaceRegistrationLineInCart`, `AddProductToCart`,
  `ChangeCartLineQuantity` and `RemoveCartLine` all take the parent lock
  inside their own transaction, before the first child write — on Postgres
  the foreign key makes every `cart_lines` write take `FOR KEY SHARE` on the
  parent and `touchExpiry()` then asks the same row for `FOR NO KEY UPDATE`,
  so two concurrent writes on one cart each held a share the other's
  escalation waited for. `OpenCart::handle()` runs outside the transaction, so
  two settlement requests of one buyer really do arrive on the same row.
  The sweep's own order is the opposite pair — the cart first, then the
  variants its lines name, which it cannot know before it has read them —
  and it locks those variants in one pass in `product_variants.id` order,
  after reading the lines in `position` order.
  **The sweep** (`commerce:expire-carts`, scheduled every fifteen minutes
  with `->withoutOverlapping()`, mirroring
  `Registration\Actions\ExpireWaitlistOffers`) is two passes over the same
  `expires_at` deadline, each in its own per-cart transaction: the
  **shopping pass** expires every `open` cart past `expires_at` — a
  product line's stock is released silently, a registration line emits
  `CartLineExpired` so Registration can cancel what it was holding, and the
  cart itself moves to `expired`. A line the buyer soft-removed (#219)
  emits `CartLineRemoved` here instead: the cart's own `expires_at` is the
  deadline of the undo window, so this sweep is what closes an unused one —
  no second schedule was added for it. The **checkout-grace pass** (Task 11 fix
  round 1) does the same release, plus one more step first, for every
  `checked_out` cart past `expires_at` whose order is still `pending` — a
  payer who closed the PSP tab, or whose hosted session lapsed, without
  either the webhook or a return visit ever landing: the order is marked
  `Cancelled` before its lines are released, so the stock and registration
  holds a checkout claimed do not sit there forever waiting for a payment
  that is never coming. **Since 0.37.0 (D-CHK-01, ADR-0094, #649) an order
  that was never more than a checkout — no money, no document, no booking,
  every hosted attempt ended for an abandon reason or still open — is
  marked `Abandoned` instead** (`Orders\AbandonedCheckouts`, `abandoned_at`
  stamped), and its `OrderCancelled`/`OrderLineCancelled` carry
  `checkout_abandoned` instead of `payment_window_expired`; a real payment
  failure or a release valve that fired (#231) stays `Cancelled`. Lists
  hide abandoned checkouts behind their own view (D-CHK-05), the metrics
  count them as `abandoned`, `commerce:purge-abandoned-checkouts` deletes
  them daily after thirty days unless money, an invoice or a credit note
  turned up (D-CHK-06), and `commerce:reclassify-abandoned-orders
  {--dry-run}` moves the ones cancelled before the release (D-CHK-07).
  `ExpireRegistrationOrders` keeps `Cancelled`: its legacy direct orders'
  one consumer, Registration, keys the quota release on
  `payment_window_expired`. A newer hosted attempt for the same order
  supersedes the older pending ones (`PaymentStatus::Superseded`,
  `Settlement\SupersededAttempts`; Stripe's session is ended at the
  provider). A `checked_out` cart whose order is already `paid`
  is never selected by this pass at all — filtered at the query itself, not
  merely skipped once fetched — so it is left alone for good, however long
  `expires_at` has been in the past. A PSP success that lands *after* this
  pass has cancelled the order is refused by
  `RecordPaymentSuccess::settleOrder()`'s existing not-pending guard
  (logged as a warning with the order id and provider, never silently
  dropped) — a refund path for that late-arriving money is a known gap,
  `TODO.md`.
  `GuardsProductVariantReferences::isReferenced()` (Task 7) now also
  refuses to delete a product or drop a variant still held by an *open*
  cart's line — an expired cart's line does not count, since its stock was
  already released. A refund does not return a product line's stock by
  itself: the goods may have left the shelf, so the operator names the
  product lines whose units were not handed out yet and only those go back
  (#190, `Refunds\ReleaseOrderStock`, inside the refund's or the
  cancellation's transaction; the order keeps the "stock not released" note
  until nothing is left, and "Return to stock" deals with it later,
  `ReturnOrderStock`). **Units the shop recorded as handed over never go
  back** (#597): a line's releasable stock is
  `quantity − handed_over_quantity − stock_released`
  (`OrderLine::stockReleasable()`), checked strictly before the money moves,
  clamped under the lock, and the note counts only those units — putting a
  bottle back that left with the buyer would sell it twice.

  **The cart page and its checkout** (ADR-0047 point 4, Task 11), on the
  brand's own domain behind `auth` (every brand has a cart, ADR-0080)
  (`CartController`): `GET /cart` (`commerce.cart.show`) lists the payer's
  open cart, a tax preview of its totals, and one settlement-account button
  per offered account (ADR-0046) — an empty state linking to `/shop` when
  there is none. `POST /cart/lines` (`commerce.cart.lines.store`), `PATCH
  /cart/lines/{line}` (`commerce.cart.lines.update`) and `DELETE
  /cart/lines/{line}` (`commerce.cart.lines.destroy`) wrap
  `AddProductToCart`/`ChangeCartLineQuantity`/`RemoveCartLine`; `{line}` is
  resolved through the payer's own open cart, never a bare `CartLine`
  lookup, so another payer's line 404s. `POST /cart/checkout`
  (`commerce.cart.checkout`) is `PlaceOrderFromCart::handle()`: it turns
  the cart into one `Order` (`settles_type = 'cart'`, `settles_id`/
  `request_key` the cart's own id), one `OrderLine` per cart line carrying
  `settles_kind`/`settles_ref` from the line's own `kind`/`ref_id`, moves
  the cart to `checked_out` (resetting `expires_at` to the checkout-grace
  window above), and starts the chosen account's hosted checkout exactly
  like `CheckoutController::start()` does for a direct registration order —
  idempotently: a cart already `checked_out` with a still-pending order
  resumes that order instead of placing a second one, extending its own
  grace window again in the process. Every guard the Action enforces —
  cart open and non-empty, account offered and hosted-checkout-capable —
  throws `CartCheckoutRefusedException`, which the controller alone
  catches and turns into a 409; a genuine PSP adapter failure past those
  guards is left uncaught, reaching the payer the way
  `CheckoutController::start()` already lets one. `Cart::isOpen()` reads
  the status column only — a cart past `expires_at` that the
  fifteen-minute sweep has not reached yet still holds its stock, so
  checking it out is settling a reservation that is genuinely still in
  force; the sweep, not the clock, is the authority.
  **No payer-facing manual option** (ADR-0081): a brand without any payment
  option cannot check out paid items. Its cart says so, its organizers see a
  warning on the settlement page, and `commerce:brands-without-payment` lists
  such brands.
  **The settlement route (ADR-0081).** The route of a pending order is its
  open payment row (hosted provider, `bank_transfer`, `on_site`, legacy
  `manual`) or its invoice; brand configuration decides only what is offered
  at the moment of choice. `SettlementAccount::PERSON_SETTLED_PROVIDERS`
  (`bank_transfer`, `on_site`, `manual`) names the rows a person settles.
  **The clock rule:** a pending order is on the clock exactly when it has no
  open person-settled payment and no invoice (`Order::scopeOnTheClock()`;
  `PaymentWindow::policyFor()`). Both sweeps, the pay pages and the mails
  read only the order, never the brand's current accounts. `BookPayment`
  settles a pending person-settled row through `RecordPaymentSuccess`. The
  migration `2026_10_08_200000_record_the_settlement_route_of_orders_waiting_for_a_person.php`
  gave pending *registration* orders without a payment row and invoice, at
  brands without hosted checkout, a pending `manual` row.
  **Cancellation and withdrawal:** every automatic cancellation emits
  `OrderCancelled` with a reason (and `OrderLineCancelled` per line for a
  cart order); `ExpireCarts` emits `payment_window_expired`. Cancelling or
  rejecting a registration withdraws its live cart line, or a pending order
  settling only it (`registration_cancelled`); a mixed cart order stays
  pending and the case is logged. `CancelUnpaidReversals` skips an order
  with a pending person-settled repayment. One payable per registration: a
  live/undo-window cart line, a pending cart order line or a pending legacy
  direct order. The guard applies only to a re-request (`RequestSettlementAgain`,
  the registrant's "Pay now" after a lapsed payable, see Registration's SPEC
  on `payment_window_expired`); a priced amendment's delta always gets its
  own line.
  The topbar badges the "Cart" nav entry from the shared `cart.count` prop
  (`HandleInertiaRequests`, resolved through Commerce's own `CartSummary`
  service so the host layer never reads a `Cart` row itself).
- **The waiting room** (ADR-0047 point 5, Task 12) — a Redis queue and a
  signed ticket cookie in front of the shop, the cart and Registration's
  public form, applied through Platform's `ensure-waiting-room` route
  middleware alias (Platform owns the alias and the `WaitingRoomGate`
  contract; Commerce binds `CommerceWaitingRoomGate`, the only
  implementation). `WaitingRoomStore` (`src/WaitingRoom/`) is Redis in
  every real environment (`RedisWaitingRoomStore`, bound by
  `config('commerce.waiting_room.store')`) and PHP arrays only for the
  test suite (`ArrayWaitingRoomStore`, `WAITING_ROOM_STORE=array`,
  `phpunit.xml`) — a singleton because it holds no request-scoped state,
  never bound outside tests. Redis keys, per brand: `waiting-room:{brand}
  :queue` (a sorted set, score = arrival `microtime(true)`, `ZPOPMIN` for
  atomic admission), `waiting-room:{brand}:ticket:{id}` (a hash: `url`,
  `user`, `admitted_at`, `expires_at`; 2h TTL), `waiting-room:{brand}:user
  :{userId}` (a ticket id, so a signed-in visitor's second visit reuses
  the same ticket instead of queueing twice), `waiting-room:{brand}:client
  :{clientId}` (a counter, 1h TTL: new tickets per browser, capped at
  `commerce.waiting_room.client_cap`, default 5) and `waiting-room:{brand}
  :ip:{network key}` (a counter, 1h TTL: the network ceiling
  `commerce.waiting_room.ip_cap`, default 200, charged for cookie-less
  arrivals and each browser's first ticket of the hour — the raw IP is
  never stored). The network is the IPv4 address, or the /64 of an IPv6
  address (a subscriber is handed a whole /64, so every address of one
  line shares a counter; an IPv4-mapped IPv6 address is the IPv4 address
  it wraps), and the network key is `hash_hmac('sha256', 'network:'.brandId
  .':'.bucket, config('app.key'))` (`NetworkKey`, #367): its own HMAC
  domain, so a key can neither be recomputed from an address without the
  app key nor linked across brands. Counter keys of the unsalted
  SHA-256 era simply expire within the hour; a deploy resets the hourly
  network counters once.
  Both caps count per brand in a fixed one-hour window from the first
  arrival; zero or non-numeric falls back to the default. Every browser
  window is opened by a network charge (`incrementOpenClientAttempts()` is
  asked first and opens nothing, so a network refusal leaves it unopened),
  hence the effective bound per network (an IPv4 address or an IPv6 /64)
  is `ip_cap × client_cap` new tickets an hour (200 × 5 = 1,000 by
  default). Each counter's seed-with-TTL and `INCR` run in one
  MULTI/EXEC, so no counter is ever left without its deadline. A browser
  already inside a running window is counted by
  `incrementOpenClientAttempts()`, a one-key Lua script ("`INCR` only if
  the key exists, else 0"): the question "is the window running?" and the
  count are one atomic step, so a window that lapses between them cannot be
  re-seeded uncharged to the network (#367). Only an answer of 0 sends the
  request on to charge the network and open the window with
  `incrementClientAttempts()`. The browser cookie (`ClientCookie`) is `wr_client`,
  `httpOnly`, `sameSite: lax`, one year: a random ULID signed as
  `id.hash_hmac('sha256', 'client:'.brandId.':'.id, config('app.key'))`,
  its own HMAC domain bound to the brand, so neither a ticket cookie, a
  handoff token nor another brand's `wr_client` passes as one. It has no
  issue time and no server-side record; its age buys nothing, because
  each window's first ticket is charged to the network anyway. It
  never admits and never names a ticket; it only decides which counter a
  new ticket is charged to, so a LAN party behind one NAT address is many
  browsers rather than one visitor (#133). It is minted only for a new
  ticket whose request passed the network ceiling, and set on the gate's
  redirect; a reused ticket (cookie or user mapping) charges nothing and
  hands out no cookie, and a refused request gets none, because the 429
  aborts before the redirect exists. The network ceiling counts
  `$request->ip()`, which is the forwarded address only when the peer is
  in `TRUSTED_PROXIES` (`config/trustedproxy.php`): a spoofed
  `X-Forwarded-For` from an untrusted sender counts as the sender's real
  address, and a spoofer behind a trusted proxy is capped at the ceiling
  of whatever address the proxy list lets it claim. The chart now
  requires that list rather than defaulting it (#178).
  `tests/Load/ticket-rush.js` relies on a trusted forwarded address to
  simulate a thousand distinct arrivals. The cookie
  (`TicketCookie`) is
  `waiting_room_{brandId}`, `httpOnly`, `sameSite: lax`, 30 minutes:
  `id.hash_hmac('sha256', id, config('app.key'))`, parsed back with a
  constant-time signature check — a forged or tampered cookie reads as no
  ticket at all. Declared to the cookie dialog as the necessary,
  pattern-named `waiting_room_*` ("Your place in the queue while a sale
  is busy"), next to the necessary `wr_client` ("Recognises this browser
  in the waiting room …", 1 year).
  `CommerceWaitingRoomGate::guard()`'s order: the brand's
  `commerce:waiting-room` feature off → pass; a signed-in user holding
  `commerce.manage-products` on this brand → pass (an operator must never
  queue behind their own rush); an admitted, unexpired ticket → pass;
  otherwise `IssueWaitingRoomTicket::handle()` reuses a still-known ticket
  (from the cookie, then from the user mapping) or mints a new one after
  the network ceiling (cookie-less arrivals and each browser's first ticket
  of the hour) and the per-browser cap,
  sets the ticket cookie — and `wr_client` when the browser had none — on
  the response, and redirects to
  `route('commerce.waiting-room.show')`. A signed-in user's ticket from
  the user mapping is only ever reused when it is still known — admitted
  and unexpired, or still queued; between an expired admission and the
  mapping's own two-hour TTL it re-enqueues instead of handing back a
  ticket that is neither queued nor admitted (#230).
  `AdmitFromWaitingRoom::handle(Brand, count)` pops up to `count` tickets
  off the head under `Cache::lock("waiting-room:{brand}", 10)` and stamps
  each one admitted until `now() + WaitingRoomSettings::forBrand()->
  admission_ttl_minutes` — the lock closes the gap between the atomic pop
  and the (separate) stamp, so two overlapping admission ticks cannot
  double-admit a batch. `WaitingRoomSettings` (`admit_per_interval`
  default 50, `admission_ttl_minutes` default 30, one row per brand,
  `forBrand()` the `BookkeepingSettings::forOperator()` idiom) has its own
  small save form — `PUT /admin/brands/{brand}/waiting-room`
  (`WaitingRoomSettingsAdminController`, `commerce.manage-products`, the
  same capability the gate's operator bypass checks) — deliberately not
  folded into `UpdateBrandFeatures`. The brand edit page's Waiting room
  card reaches it through `BrandFeature`'s `settingsComponent`/
  `settingsProps` (Platform's extension point, not a `SlotRegistry` slot —
  see Platform's `SPEC.md`), rendered only while the feature is active.
  **Task 13** built the holding page and the scheduled admission tick.
  `GET /waiting-room` (`commerce.waiting-room.show`, Inertia
  `waiting-room/Show`) and `GET /waiting-room/status`
  (`commerce.waiting-room.status`, JSON `{position, admitted, redirectTo,
  depth}`) — `WaitingRoomController` — sit behind
  `ensure-feature:commerce:waiting-room` only: **not**
  `ensure-waiting-room` (the page IS the waiting room; gating it behind
  itself would loop) and **not** `auth` (a guest queues like anyone
  else). A visitor with no valid ticket cookie is sent to `/shop`, which
  the gate re-issues one from; one already holding an admitted, unexpired
  ticket who revisits is sent straight on to its `intendedUrl` rather than
  shown a stale position. The page polls `status` every five seconds (a
  local `fetchJson` copied from `NotificationBell.vue`, GET only) and
  navigates away the moment it reports `admitted`; a `<noscript>` meta
  refresh covers a visitor with JavaScript disabled. `AdmitWaitingRoomBatch`
  (`src/Jobs/`, queue `waiting-room`, `ShouldBeUnique`, `uniqueFor` 5s)
  resolves the brand, checks `commerce:waiting-room` is still active, calls
  `AdmitFromWaitingRoom` with `WaitingRoomSettings::forBrand()->
  admit_per_interval`, writes `waiting-room:{brand}:last_admission` via
  the store's `recordAdmissionRun()`/`lastAdmissionAt()` (added to
  `WaitingRoomStore` alongside the rest, both implementations) whether or
  not anyone was admitted, and records `Pulse::record('waiting_room_admitted',
  $brandId, $count)->sum()` when `$count > 0`. Its `uniqueId()` folds the
  job's own `->delay()` into the lock key rather than the brand id alone
  — Laravel checks a `ShouldBeUnique` job's lock at dispatch time, before
  any delay elapses, so a literal brand-only key would let only the first
  of a tick's twelve staggered dispatches through; see the class's own
  docblock. `commerce:waiting-room-tick` (`src/Console/WaitingRoomTick.php`,
  scheduled `everyMinute()->withoutOverlapping()` beside the cart sweep)
  walks every brand — no `BrandContext`, there is none outside a request —
  and for each with the feature active and `depth() > 0` dispatches twelve
  batches five seconds apart, spreading one minute's admission instead of
  bursting it. Horizon's `waiting-room` supervisor (`config/horizon.php`,
  `maxProcesses` 2 in `local`/`production`) drains that queue on its own,
  away from `supervisor-1`'s traffic. `WaitingRoomCheck`
  (`src/Health/`, a `Spatie\Health\Checks\Check`, registered in
  `App\Providers\ObservabilityServiceProvider::registerHealthChecks()`
  the same way `HorizonCheck` is) fails when some feature-on brand has
  `depth() > 0` and no admission run in the last two minutes — proof the
  tick is still ticking, not merely scheduled. A Pulse dashboard card was
  scoped out this task: it would need a Livewire component, its own view,
  a Livewire registration, and a publish-and-edit of `dashboard.blade.php`
  (never published in this app), past the "one class, one view" bar the
  task set — the recording exists, the card is `TODO.md` backlog.
- **`Order` and order lines** — the authoritative record of what was ordered,
  at what price, with which tax treatment, in which currency. Orders reference
  what they settle (a registration, a resource booking, a shop item) by ULID.
  **Settled (ADR-0026): a `settlement: free` registration produces no
  `Order` at all** — no row, no order lines, no events. Commerce participates
  exactly when a registration type declares a settlement that moves money
  (`instant`, `invoice`, `external`), which is when Registration emits
  `RegistrationSettlementRequested`. "Every registration has an order" is
  false by design; reporting on free registrations (counts, quotas,
  conversion) is Registration's job, not a zero-total order kept in sync here
  for symmetry.

  **"One order per registration" is equally false (ADR-0036).** A registration
  maps to N orders over its lifetime — the initial settlement plus one per
  priced amendment — so idempotency is keyed on `request_key` (the ULID of
  whatever requested settlement), unique per `settles_type, settles_id,
  request_key`, not on `settles_id` alone. A replayed request still finds its
  existing order; a genuinely new request against the same registration gets
  its own. "What did this exhibitor pay" is therefore a sum over orders, and
  the orders index groups by `settles_id`.

  **`orders.billing_party`** (ADR-0048, nullable JSON `BillingPartyData`
  cast) — who an invoice for this order would address, snapshotted at
  placement: `PlaceOrderFromSettlementRequest` stores the settlement
  request's own party for every settlement kind, not only `invoice`;
  `PlaceOrderFromCart` stores `BillingPartyData::ofAccount()` — always the
  payer's account name and email, plus a postal address whenever the
  cart's computed gross exceeds `GermanVat::requiresBillingAddress()`'s
  250 € small-amount ceiling (§33 UStDV vs §14 Abs. 4 UStG, #4):
  `guardBillingAddress()` refuses the checkout with a `ValidationException`
  on the missing address fields when it is over that ceiling and none was
  given, checked against the cart's actual computed total at submit time,
  not a page-load estimate. Null on an order placed before ADR-0048, or one
  an operator books manually with no billing information — `IssueInvoiceOnOrderPaid`
  treats that as nothing to issue, logged, not guessed at — and the same
  listener withholds the Rechnung (logged, distinguishably) for any order
  paid over the threshold whose party still carries no address, since an
  issued invoice can never be corrected in place (ADR-0031). The operator's
  retrofit is `OrderAdminController::addBillingAddress()` /
  `AddBillingAddressToOrder` (`POST /admin/orders/{order}/billing-address`,
  `commerce.issue-invoices`): a whole-party edit, refused once an invoice
  already exists, that issues the Rechnung immediately when the order is
  already paid.
- **Pricing and tax calculation** — line totals, tax rates, and the net-vs-gross
  *display* decision, which Commerce applies from the flag declared on the
  `RegistrationType` (ADR-0006). Every public end price on the instance is
  still computed here (#234, D-COM-20): what changed is who asks.
  `Pricing\TaxCalculatorEndPrices` answers Platform's
  `Pricing\EndPriceCalculator`, so a landing page, a static-page block and
  `/shop` get the same amount from the same `TaxCalculator` without a
  Commerce controller in the request — `ShopController` no longer
  post-processes a `shop.index` contributor's payload.
- **`Invoice`, credit notes, and cancellations** — including **per-brand
  invoice number ranges**, which are legally cleaner when brands appear as
  separate identities (ADR-0001).

  **Every paid order gets a Rechnung, at the moment it is paid (ADR-0048).**
  `IssueInvoiceOnOrderPaid` listens to `OrderPaid` and issues an invoice in
  the same gapless per-brand series `IssueInvoice` already draws for
  invoice-settled registrations — `due_on = issued_on` (nothing is still
  owed) and a payment snapshot (`paid_at`, `paid_via`, `paid_provider`,
  `payment_reference`) written at the same moment as every other field
  (ADR-0031 immutability). `IssueInvoice::handle()` is idempotent per
  `order_id`: it locks the order row (`lockForUpdate`) *inside* its own
  transaction before checking for an existing invoice, so two concurrent
  calls for the same order — a replayed `OrderPaid`, or two manual-booking
  double-submits, which take no lock of their own before calling in —
  serialize instead of both drawing a number; the listener repeats the
  same existence check itself as a second line of defence. An order with
  no `billing_party` is logged and skipped: pre-ADR-0048 data, or an
  operator-booked order with nothing to address an invoice to. `paid_via`
  is the human-readable settlement label (`Settlement\ProviderLabels`:
  `stripe → 'Stripe'`, `manual → 'Überweisung / manuell'`, `null →
  'Testzahlung'` — the `local`/`testing`-only no-PSP-connected adapter,
  …); `paid_provider` is the raw settlement key it was derived from
  (`Payment::provider` / `OrderPaid::settlementMethod`), kept alongside it
  because `InvoiceDocumentRenderer` needs a stable key to match against,
  not a translated, operator-overridable label. The rendered document
  states that it is paid — `InvoiceDocumentRenderer`'s Blade half prints
  "Bezahlt am … via …" instead of "Zahlbar bis …" (or "Fällig am …"), the
  Factur-X XML carries `addDocumentPaymentMean()` (SEPA credit transfer
  for `manual`, bank card for `stripe`/`mollie`/`unzer`, matched off
  `paid_provider`) and `setDocumentSummation()`'s `totalPrepaidAmount`
  equal to the gross total with `duePayableAmount` zero, and drops
  `addDocumentPaymentTerm()`'s due term entirely rather than let the XML
  disagree with the PDF. It is archived and mailed exactly like an open
  invoice — one series, one renderer, no separate receipt document type.
  The invoice mail is **two message template keys sharing one payload**
  (`Data\InvoiceMailData`) rather than one template branching on `$paid`:
  `commerce.invoice-issued` (open, unchanged wording) and
  `commerce.invoice-paid` (ADR-0048) — a paid Rechnung's subject reads
  "…– bezahlt" / "…– paid" and its body thanks the payer for the payment
  already received instead of naming a due date. `SendInvoiceMail` picks
  the key from `Invoice::isPaid()`; a per-brand override of either wording
  stays a plain template with no conditional of its own.

  **A Gutschrift gets a document too, at the moment it is issued
  (ADR-0048 point 2).** `IssueCreditNote` dispatches
  `Jobs\GenerateCreditNoteDocument` `afterCommit()`, mirroring
  `IssueInvoice`'s document dispatch exactly: `Documents\CreditNoteDocumentRenderer`
  renders the same hybrid-ZUGFeRD shape (`ZugferdInvoiceType::CREDITNOTE`,
  code 381), archived once to the `credit_notes.document_*` columns
  (idempotent on `document_path`, same as an invoice) on the same
  `invoices_disk` an invoice archives to — one archive, one retention rule,
  for both document kinds. `commerce:verify-invoice-documents`
  (`{--json}`, ADR-0070, #167) reconciles that archive on demand and after
  any restore: every `Invoice`/`CreditNote` with a `document_path` is
  checked against the disk, and a file the disk holds that no row
  references is reported as an orphan — counts always printed, exit
  `FAILURE` on any missing document, `SUCCESS` otherwise, logged like
  `commerce:invoice-retention` is. It never reads `Order`/`OrderLine`: what a
  **partial** credit note credits is the credit note's own snapshot,
  `credit_note_lines` (#7, D-0.8.2-1), so both halves render the credited
  subset line by line — the visual table like the invoice's, with each
  line's own VAT rate, plus a per-rate breakdown wherever more than one rate
  is credited, and the Factur-X document with one position per line and one
  `BG-23` tax group per rate. A credit note that names **no** lines — a
  whole-invoice one, and every note issued before that table existed —
  renders the single summary position it always did ("Gutschrift zu Rechnung
  Nr. …") at the rate derived from its two totals, which is exact where
  there is nothing to allocate. `addDocumentInvoiceReferencedDocument()`
  carries the corrected invoice's number and issue date whenever
  `invoice_id` is set. `Actions\SendCreditNoteMail`
  mails the sealed archive through `commerce.credit-note-issued`
  (`Data\CreditNoteMailData`) — one template for both reasons
  (`IssueCreditNote::REASON_REFUND`/`REASON_TRANSFER`): the payload carries
  `reasonLabelDe`/`reasonLabelEn` as two already-localised strings rather
  than a raw `reasonCode` the template branches on, so the body stays
  branch-free the same way the invoice templates do. The payer's own copy
  is `GET /my/credit-notes/{creditNote}/document`
  (`commerce.my.credit-note.document`, `MyCreditNoteDocumentController`) —
  `auth` + `signed:relative` like the invoice route, but with an *explicit*
  `payer_user_id` ownership check inside the controller: a credit note has
  no per-render minting site that has already proven ownership the way
  `RegistrationSettlementData::ofOrder()` does for an invoice, since
  `MyOrderData::ofOrder()` mints every credit note's link from the same
  "my orders" list every payer can reach. `MyOrderData.creditNotes`
  (`Data\MyCreditNoteData`, additive) lists every Gutschrift issued against
  an order, oldest first, each with its own `documentUrl`; the operator
  console's twin, `admin.credit-notes.document`
  (`Admin\CreditNoteDocumentController`), is gated on `ViewOrders` — Commerce
  has no separate "view credit notes" capability, and the order admin page
  already lists credit notes under that same permission.
- **Payment terms, due dates, and dunning levels** as domain concepts, not as
  provider callbacks.
- **Payment records**, including **first-class manual payment booking** — an
  organizer marking a bank transfer as received is a normal, supported flow,
  not a workaround.
- **Refunds and partial credit notes** as domain flows, with PSP calls as side
  effects. Refund is an operator action in the console:
  `POST /admin/orders/{order}/refund`, capability `commerce.issue-refunds`,
  reason from `RefundReason` plus a free-text note, both recorded in the
  audit trail. Neither is printed on the credit note, which always says
  "Grund: Erstattung".

  **A partial refund is expressed by picking lines and quantities**
  (D-0.8.2-1, #7) — never by typing a gross sum, and the form has no amount
  field. `Data\CreditNoteLineSelectionData` is the pick;
  `Refunds\ResolveCreditNoteLines` computes each line's net, VAT and gross
  through `TaxCalculator::lineAtRate()` at the line's **own snapshotted
  rate** (ADR-0017), never a re-resolution of its `TaxClass`; and
  `IssueCreditNote` writes both the totals and the lines themselves onto
  `credit_note_lines`. Inheriting the invoice's allocation for a gross was
  the defect: on an invoice mixing 19% and 7%, crediting the reduced-rate
  line produced the invoice's blend — 45.00 on 300.00, a 15% rate nobody
  charged. A gross alone cannot be un-blended because it does not say which
  line it came from. Rounding is the calculator's and only the calculator's:
  per line, half-up to cents at intermediate scale 4, then summed, so the
  totals are exactly the sum of the printed lines. Fractions of a unit are
  not expressible and are refused rather than approximated.

  A line-selected partial leaves the order **`paid`** — the buyer keeps what
  was not credited and a second partial is legitimate — unless the selection
  comes to the whole gross, which takes the ordinary road (`refunded`, the
  per-line cancellations, `OrderRefunded.whole = true`). A partial *amount*
  with no lines keeps its older meaning and still moves the order to
  `refunded`: an operator typing a sum, and a provider reporting one
  dashboard refund back in instalments, both mean the sale is over.

  **The per-unit refund** (D-REG-15) is the same mechanism driven by
  Registration rather than by an operator.
  `RefundUnitsOnRegistrationQuantityReduced` finds the order line by
  `settles_kind = 'registration'` and `settles_ref` (both order shapes write
  the pair) and hands `RefundOrder` that line and `removed_units` as an
  ordinary selection, so one computation produces the gross the provider is
  asked for and the net/tax the document states — and the units it credits
  join the per-line ledger.

  **Two guards, both refusals rather than clamps.** The sum of an invoice's
  credit notes can never exceed its gross (#7's third criterion), and no
  line is credited beyond what was sold. The second is the stricter: an
  invoice of 200.00 + 100.00 still has 100.00 of room after its first line
  is credited whole, so only `credit_note_lines` can say that the *line* is
  exhausted. Both are checked inside the transaction that draws the number,
  since a credit note is immutable (ADR-0031), and `RefundOrder` checks the
  selection once more **before** the provider is called so a refusal never
  leaves money returned with no Gutschrift to explain it. On that branch the **order stays `paid`**: the sale
  still stands for the units the buyer kept, a second reduction of the same
  order is legitimate, and no `OrderLineCancelled` goes out because
  Registration has already released what it released. Every money write is
  idempotent on the reduction's ULID (`credit_notes.reduction_key`, unique
  per brand), read before the provider is called and again under the order
  lock. The check-in guard is **per admission** there rather than per
  registration — ADR-0037's own consequence — so one attendee among five no
  longer blocks the money for four people who never came; what is refused is
  a refund of more units than the registration has admissions nobody used.
  The listener is queued with `$afterCommit`, which is load-bearing:
  Admission's synchronous listener on the same event throws when too few
  admissions are free, and the rollback that follows drops this job's push.
  A provider or guard refusal after that point reaches nobody's request, so
  it becomes a `commerce.operations` notice (`unit-refund-failed`, ADR-0057
  point 8) and the money is sent back by hand; the refund that did go through
  writes a `commerce.order.units-refunded` audit entry carrying the units and
  the amount. #7's *general* per-line allocation across mixed rates stays
  open: one line at one rate is the only case this flow can produce. A whole-order refund releases the seat for both kinds of
  order: a direct registration order through `OrderRefunded` with
  `whole: true`, a cart order through one `OrderLineCancelled` per
  registration-kind line with reason `order_refunded`. A partial refund
  releases nothing (#73). The same path is reached from outside the
  console: an external refund the operator issued in the PSP's own
  dashboard (`ReversalKind::ExternalRefund`, `RecordPaymentReversal` ->
  `RecordRefund`) cancels a cart order's registrations through
  `OrderLineCancelled` (`order_refunded`) exactly as above, and — because
  that path does not run `guardNotCheckedIn()` — without ADR-0037's
  check-in guard, consistent with how a direct order's whole refund has
  always been able to reach an already checked-in registration.

  **The provider's reference for the refund is kept** (#247). Every adapter's
  `refund()` returns the identifier the provider assigns — `re_…` at Stripe
  and Mollie, the cancellation id at Unzer, null for `manual` — and
  `RecordRefund` writes it on a `payment_reversals` row of kind `refund`
  inside the refund's own transaction. It shows on the order page's reversals
  card and in the `commerce.order.refunded` audit entry, and it is what makes
  the provider's own notification of that same refund converge on one row
  instead of undoing the sale twice. The row is kept out of the console's
  "reversals & unapplied money" work list: a refund an operator made is not
  an open task.

  **The order row is the claim.** The domain leg — credit note, `refunded`,
  `OrderRefunded` — is decided under `lockForUpdate()` on the order, because
  a credit note is immutable (ADR-0031/0048) and the bookkeeping export books
  it (ADR-0040). Two console POSTs, and a console refund racing the
  provider's own `charge.refunded` for it, both collapse onto that lock: the
  second one in finds the order already `refunded` and writes nothing.

  **Unapplied money is refunded from the console too** (#6, ADR-0057 point
  9): a `cancelled` order holding a succeeded payment nobody could apply gets
  `RefundOrder`'s provider leg without a document — no credit note, no
  `OrderRefunded`, the order stays `cancelled`. The payment is locked for the
  provider call and leaves `succeeded` in the same transaction, which takes
  it off the unapplied list and refuses a second press. **Every** unapplied
  refund writes a reversal row, including the `manual` one no provider names
  (D-0.8.2-3, #250): where the provider gave no reference the row is keyed on
  the synthetic `manual:<order>` (`RefundOrder::manualReference()`). Before
  that the payment left the unapplied list with nothing written behind it and
  reconciliation could not see where the money had gone.
  `provider_reference` stays NOT NULL on purpose: the unique
  `(provider, provider_reference)` key is what makes two writers of one
  refund converge, and NULLs are distinct in Postgres, so a nullable column
  would drop the guarantee for exactly the rows that cannot key. That is also
  why the synthetic value carries a colon — every identifier Stripe, Mollie
  and Unzer assign is `[A-Za-z0-9_-]` only, so a real reference can never
  collide with a synthetic one — and why it is derived from the order rather
  than generated: a repeated run converges on the row instead of writing a
  second.

  **The refund's audit entry is the Action's, not the console's** (#250).
  `RefundOrder` writes `commerce.order.refunded` itself — reason, note,
  amount, currency, the provider reference (or the synthetic one),
  `unapplied` and `announcement_failed` — and a caller contributes only the
  actor. A refund from the reconcile sweep or a console command used to leave
  no trail at all. D-REG-15's unit refund is the one refund that does not
  write it: it leaves the order `paid` and has its own
  `commerce.order.units-refunded` entry, with the units, the reduction and
  the net/tax split.

  **One lock order for every money path**: the order row, then the payment,
  then the reversal row (`Actions\Concerns\LocksMoneyRowsInOneOrder`). The
  console's refund and the provider's own notification reach the same three
  rows from opposite sides, and taking them in opposite orders is a deadlock
  Postgres resolves by killing one — with SQLSTATE 40P01, which is not a
  unique violation and which the convergence catch therefore never sees.

  **The record commits before the announcement, and the announcement is a
  queued job** (#236). The provider is called first, then the credit note,
  the `refunded` status and the events are written in one transaction, and
  `RelayRefundEvents` is dispatched with `->afterCommit()` — which fires on
  the **outermost** transaction, so the `RecordPaymentReversal` caller is
  covered too, and runs immediately when there is none. The money has
  already moved by then: a consumer that throws must be an error somebody
  sees, never a rollback of a refund the provider has executed. Order
  `01m1zv9ryqhh04qnx7e3szpb78` on dev sat at `paid` with 11.90 EUR back on
  the payer's card because it used to be one transaction. Inside the relay
  every event is dispatched before any failure is raised, as one
  `RefundEventRelayFailedException`, so a broken consumer on a cart order's
  first line cannot silence the remaining lines.

  *The residual window.* The relay being a queued job puts Horizon's retries
  behind it, and a fan-out that keeps failing lands in `failed_jobs` where an
  operator can see and replay it. A replay is *safe* rather than *complete*:
  it re-dispatches the whole list, and the consumers' own idempotence guards
  (`CancelRegistrationForUndoneOrder` leaves an already-cancelled registration
  alone) make the parts that took effect no-ops — which also means work
  downstream of one of them, a waitlist promotion that failed after the quota
  had been released, is not recovered by the replay. Treat `failed_jobs` as
  the place the failure is visible, not as the remedy. What is still unowned is the moment between
  the commit and the push: an OOM or a worker recycle in that window leaves
  an order `refunded` with its registration confirmed and its quota consumed,
  and nothing to retry it. This is accepted rather than solved — an outbox
  table is the solution and is not worth its weight yet. The backstop is
  reconciliation: an order that is `refunded` while the registration it
  settles is not cancelled is a detectable state, and a
  `commerce:reconcile-refunded-orders` sweep is owed for it. Until it exists,
  `failed_jobs` and the Pulse exception rows are where such a refund shows up.
- **`Settlement\PayLink`** answers where an unpaid order is paid: a
  registration order's public checkout, every other order's own
  `/pay/order/{order}` page (`CheckoutController::showOrder()`), which
  authorizes on the order's buyer. The order confirmation, the
  payment-failed mail and `MyOrderData` all read it. A retry there never
  renews the reservation the first placement fixed. The page it points at
  states the deadline and refuses past it; the link itself is
  unconditional on purpose (#5).
- **`Settlement\PaymentWindow`** — the one answer to how long an unpaid
  order stays payable. A cart order's window is its checked-out cart's
  `expires_at`; a direct registration order's is
  `Cart::CHECKOUT_GRACE_MINUTES` from placement, and only where
  `ExpireRegistrationOrders` would really take it (still pending, never
  invoiced, brand offers a hosted checkout). Read by both pay pages, the
  order confirmation, the payment-failed mail (`payBy`, nullable) and the
  sweep itself, so no page can promise a deadline the sweep does not keep
  (#131).
- **Payment reversals and their reconciliation** (ADR-0057): the
  `payment_reversals` row, `PaymentStatus::Reversed`,
  `OrderStatus::PaymentReversed`, and `RecordPaymentReversal`, called from
  Stripe's `charge.dispute.*`/`charge.refunded` webhooks and from Mollie's
  and Unzer's fetch-back adapters. `commerce:reconcile-payments` — hourly
  (#71). Asks each PSP what really happened to a `pending` payment between
  15 minutes and 7 days old — Stripe by checkout session, Mollie by payment
  id and Unzer by `UnzerApi::fetchPaymentByOrderId()`, which starts from the
  `orderId` the Paypage carries, our own `Payment` ULID (#191) — and
  re-reads every settled Mollie/Unzer payment of the last 90 days for
  chargebacks and dashboard refunds. Corrections go through the same
  Actions the webhooks use and are logged at warning with "found by
  reconciliation"; each one raises the `payment-reconciled` operator
  notice. A Stripe dispute the sweep finds *closed* closes the open
  reversal row this deployment already holds for it, to the status
  `StripeReversalCatchUp::CLOSING_STATUSES` names — the same map
  `charge.dispute.closed` reads, through the same `RecordPaymentReversal`
  (#249). `commerce:cancel-unpaid-reversals` — daily at 07:05
  (ADR-0057 point 4). Cancels every order whose final `return`/`dispute`
  reversal passed its `repay_due_on` unpaid, issuing a credit note with
  reason `cancellation` where an invoice exists. An order with a
  checked-in admission is never cancelled: its invoice's `overdue_at` is
  set to the missed deadline and the dunning ladder takes it from there.
  That hand-off **writes over** an `overdue_at` the invoice already had and
  **resets `dunning_level` to 0** (#196): the column has two authors, the
  repayment deadline is the later fact about the same debt, and a payer
  holding a mail that promises a fresh window gets that window's first
  reminder rather than the step an earlier, unrelated overdue period had
  reached.
  The deadline itself is a per-brand setting,
  `commerce_brand_settings.reversal_repayment_days` (1..60, default 7, set
  beside the brand's settlement accounts). The orders console carries the
  reversal surface of ADR-0057 point 8: a "Reversals & unapplied money"
  view listing every order with an open or final reversal beside every
  order holding a succeeded payment its status cannot take, and an order
  page that shows every reversal row (withdrawn ones included), the
  repayment deadline, and the unapplied-payment callout of ADR-0057
  point 9. A withdrawn dispute is deliberately absent from the list: it
  moved no money and is no operator task.
  The Commerce GDPR export lists every reversal, withdrawn ones included,
  under the payment it reversed, and erasure keeps them like the invoice
  (#189).
- **Settlement adapters** behind a single contract, **account-scoped from
  day one** (ADR-0007): each brand or operator connects its own Mollie or
  Unzer account, and every adapter call carries that account. Stripe is the
  exception since ADR-0058: the instance settles into **one** Stripe
  account — the operator's own — and a brand's Stripe row is the flag that
  says it sells through it. ADR-0039 pins the mechanics: hosted checkout
  only, settlement truth exclusively from verified webhooks, per-brand
  credentials encrypted on the account row, Stripe's own key operator-level
  (`stripe_settings`) or from the environment. The webhook routes
  (`routes/api/commerce.php`) sit behind `WebhookThrottle`, a limit per
  provider per source address (`commerce.webhooks.rate_limit`, 120 a
  minute) that answers 429 with `Retry-After` and counts the refusal as
  `payment_webhooks_total{outcome="throttled"}` (#178). Since ADR-0071 a
  third adapter shape beside hosted and manual: `ProvidesDeferredSettlement`
  (`bank_transfer`, `on_site`) — payer-selectable, settled by a person's
  booking through the same `RecordPaymentSuccess`, offered through
  `Settlement\OfferedSettlementAccounts`, excluded from every sweep, from
  `payments_pending` and from the reconcile sweep; bank details per brand in
  `settlement_accounts.details`.
- **`SettlementAccount`** — one live account per provider per brand
  (ADR-0046): a brand may connect Stripe for cards and Mollie for PayPal
  and iDEAL at once, and the checkout page offers every account that is
  live, connected, and — for Stripe — backed by a Stripe secret key on this
  instance (ADR-0058). A Stripe row additionally carries an optional
  `statement_descriptor_suffix`, which names the brand on the payer's card
  statement. The payer chooses which account settles their order;
  `settlement_method` on the settlement events is always the provider, and
  the events also carry the account id.
- **Coupons** (ADR-0079, #440): discount codes — shared, generated
  single-use and personal (bound to an account, D-CPN-07) — with targets
  (events, registration types, products, variants), an optional audience
  (`EventAudience`, Platform's `EventAttendance`), limits, and one
  redemption row per use (`reserved` → `spent` → `released`). A discount is
  a line allowance: `order_lines.unit_amount_net` stays the list price,
  `discount_net` is what coupons took off and `line_net` what was charged;
  `order_line_discounts` says which redemption took how much, and
  `credit_note_lines.discount_net` the credited share. Codes are entered in
  the cart and, for `invoice`-settled registration types, on the
  registration form through Platform's `Pricing\CouponQuote`, which
  `Coupons\CommerceCouponQuote` binds. Code entry has a short lockout (#444, `Coupons\CouponMissLimiter`): a code that does not exist for the person (`CouponRefusal::Unknown`) is a miss on the account, five misses in 15 minutes lock entry for 15 minutes (a valid code is turned away unchecked meanwhile), an unknown and a foreign personal code count alike, and every other refusal (expired, exhausted, minimum order, per person, no eligible line, switched off) and accepted codes never count. A pay-again order (ADR-0081) for an
  invoice-type registration prices from the registration's existing
  reservations and never reserves a code twice. A coupon's kind and value
  are locked once one of its uses is spent. A €0 order settles through
  provider `none`. Managed in the console (`admin/coupons`,
  `commerce.manage-coupons`) and the Token API
  (`/v1/brands/{brand}/coupons…`); the owner sees their codes, with a
  derived state (`switched_off` when the code or its coupon is disabled or
  archived), on My account → Coupons. On an account merge the survivor keeps
  a code it already holds for a coupon and the closed account's duplicate is
  reported as a conflict (`MoveCommerceDataOnAccountsMerged`). Stored-value
  gift vouchers are not coupons (coupons spec §13).
- **Bookkeeping exports** for the tax advisor (ADR-0040): a DATEV
  Buchungsstapel plus a readable journal, one export per operator and month,
  all of the operator's brands in one file (D-COM-05), invoices and credit
  notes only — payments are booked by the advisor from bank and PSP
  statements. Account mapping (`BookkeepingSettings`) is per operator with
  SKR03 Automatikkonten defaults. Each document row names the settlement
  provider (ADR-0046: the latest succeeded payment on its order) as
  metadata — a `Zahlungsanbieter` column in the readable journal, the
  `Beleginfo – Art 1`/`Inhalt 1` pair in the DATEV batch; the export still
  books documents only.

## Does not own

| Nearby concept | Owned by |
|---|---|
| Registration status, confirmation, approval, quotas | **Registration**. Commerce **never touches Registration models** — it emits `OrderPaid` and Registration decides what that means for its own status (ADR-0006) |
| The rule that payment confirms a registration | **Registration** — `confirmation_gate` decides that, and for `on_approval` or `on_submit` types payment is irrelevant to confirmation (ADR-0005) |
| Admissions, badges, ticket tokens, check-in | **Admission** — paying grants no access; a confirmed registration does |
| The net-vs-gross flag itself, and the price declaration | **Registration** — it hangs on the `RegistrationType`, never on a global Commerce setting. Commerce applies it |
| Custody of participants' money | **Nobody here.** The platform never sits in the flow of funds; the organizer's own PSP account receives it (ADR-0007) |
| Platform SaaS fees and their billing | **Out of scope for this module** — platform monetization is billed separately and is never deducted from ticket revenue (ADR-0007) |
| The customer's account, profile, and address of record | **Identity** — the payer is recorded on every order as a user ULID by the module that requests settlement (ADR-0044); Commerce keeps no profile read model |
| The brand itself, its domains, and its onboarding UI shell | **Platform** — Commerce owns the settlement account behind that onboarding step |
| Sending invoices, payment reminders, and receipts | **Messaging** |
| The resource, seat, or booth being paid for | **Resources** |
| Sponsorship contracts and their billing terms | **Sponsoring** |
| GDPR export and deletion orchestration | **Compliance** — Commerce contributes its own `src/Gdpr/` exporter, constrained by statutory retention for invoices |

## Public contract (events)

Events are the only way other modules may react to this one (ADR-0004).
Payloads carry ULIDs and scalars — never Eloquent models.

Rows still marked **(proposed)** have no code yet; the unmarked rows are
implemented and their payloads are the contract.

| Event | Emitted when | Payload |
|---|---|---|
| `OrderPlaced` | An order is created from a settlement request — directly from `PlaceOrderFromSettlementRequest`, or from `PlaceOrderFromCart` at the end of a cart checkout (`settles_type = 'cart'`, ADR-0047 point 4, Task 11) | `order_id`, `brand_id`, `settles_type`, `settles_id`, `total_net`, `total_gross`, `currency`, `placed_at`, `settlement_provider` (nullable — set only by `PlaceOrderFromCart`, ADR-0071: a deferred value is what tells `SendOrderConfirmationOnOrderPlaced` to stay silent and let `ConfirmDeferredSettlementOnOrderSettlementDeferred` confirm instead) |
| `OrderPaid` | An order is fully settled, by any adapter or by manual booking. **The event Registration consumes for a direct (non-cart) order** (ADR-0006) — a cart order's registration lines are `OrderLineSettled`'s job instead, below. **Commerce also listens to its own event** (`IssueInvoiceOnOrderPaid`, ADR-0048): issues the paid Rechnung, synchronously inside `RecordPaymentSuccess::settleOrder()`'s own transaction | `order_id`, `brand_id`, `settles_type`, `settles_id`, `amount_paid`, `currency`, `paid_at`, `settlement_method`, `settlement_account_id` (nullable — manual bookings have none) |
| `OrderPartiallyPaid` (proposed) | A payment lands that does not cover the balance | `order_id`, `amount_paid`, `balance_due`, `currency`, `received_at` |
| `PaymentReceived` | Any payment is recorded — a webhook-confirmed PSP payment or a manually booked bank transfer. Distinct from `OrderPaid`: this is about the money that arrived, that one about what it means for the order | `payment_id`, `order_id`, `brand_id`, `amount`, `currency`, `settlement_method`, `external_reference` (nullable — manual bookings have none), `received_at`, `settlement_account_id` (nullable — manual bookings have none) |
| `PaymentFailed` | An adapter reports a **real** failure (ADR-0039) — Stripe `async_payment_failed`, Mollie `failed`. Since 0.37.0 (D-CHK-02, #649) an attempt that merely ended — `checkout_expired`, `expired`, `canceled`, `superseded` (`RecordPaymentFailure::ABANDON_REASONS`), or any attempt of an order already `abandoned` — raises `PaymentAttemptAbandoned` instead, never this. The order stays pending — a new checkout may follow | `payment_id`, `order_id`, `brand_id`, `settlement_method`, `reason_code`, `failed_at`, `settlement_account_id` (nullable — manual bookings have none) |
| `PaymentAttemptAbandoned` (D-CHK-02, #649) | A hosted attempt ended without anybody trying to pay and failing: the PSP session ran out or the payer cancelled on the hosted page (`RecordPaymentFailure` with one of `ABANDON_REASONS`), or a newer attempt for the same order superseded it (`Settlement\SupersededAttempts`). Raised after commit, *instead of* `PaymentFailed`: no payer mail, no operator notice, its own metric outcome. One order may raise several; the order ending as an abandoned checkout is `OrderCancelled` with `checkout_abandoned`. Consumed by the daily summary of abandoned checkouts (D-NTF-08) | `payment_id`, `order_id`, `brand_id`, `provider`, `reason_code` (`checkout_expired`, `expired`, `canceled`, `superseded`; `provider_session_not_found` for an attempt of an order already abandoned), `payer_user_id` (nullable), `abandoned_at`, `amount`, `currency`, `settlement_account_id` (nullable) |
| `SettlementAccountConnected` | A brand starts settling through a provider (ADR-0007) — for Mollie and Unzer that is the brand's own key arriving, for Stripe the flag that says this brand sells through the instance's own account (ADR-0058 point 3) | `settlement_account_id`, `brand_id`, `provider`, `connected_at` |
| `OrderCancelled` (ADR-0057 point 4) | An order is cancelled before or after settlement. Two producers: `CancelOrderForUnpaidReversal` (`reason_code: 'reversal_unpaid'`), reached either from the daily `commerce:cancel-unpaid-reversals` sweep once `repay_due_on` has passed, or from an operator cancelling by hand before it; and `ExpireRegistrationOrders` (`reason_code: 'payment_window_expired'`, #131) — the `commerce:expire-registration-orders` sweep, hosted-population only (see `TODO.md`). **Registration consumes this** — it cancels the registration through `CancelRegistration`, releasing the quota (ADR-0057 point 5) | `order_id`, `brand_id`, `settles_type`, `settles_id`, `cancelled_by_user_id` (nullable — the sweep has none), `reason_code`, `credit_note_id` (nullable — an uninvoiced order has no document), `cancelled_at` |
| `OrderLineCancelled` (ADR-0057 points 4 and 5) | One order line's sale was undone by the order's cancellation — the mirror of `OrderLineReversed`, emitted per `registration`-kind line alongside `OrderCancelled`, **only for an order whose `settles_type` is `cart`**. Two producers: `CancelOrderForUnpaidReversal` (`reversal_unpaid`) and `RecordRefund` (`order_refunded`, whole refunds of a cart order only, #73). Without it a cancelled or refunded cart order would leave its registration lines confirmed and their quota held: `OrderCancelled`/`OrderRefunded` alone cannot say which lines it undid, and Registration may not read the lines (ADR-0004). **Registration consumes this** (`CancelRegistrationOnOrderLineCancelled`) | `order_id`, `brand_id`, `kind`, `ref_id`, `order_request_key`, `reason_code`, `cancelled_by_user_id` (nullable), `cancelled_at` |
| `OrderRefunded` | Money went back to the payer. Distinct from `CreditNoteIssued`: that is the document, this is the money. An ADR-0036 transfer issues the first without the second, so a consumer counting refunds must listen here | `order_id`, `brand_id`, `settles_type`, `settles_id`, `amount_refunded`, `currency`, `credit_note_id` (nullable — an uninvoiced order has no document), `reason_code`, `refunded_at`, `whole` (ADR-0057 point 5: the amount alone cannot say whether the whole order was refunded, and Registration cancels the registration only when it was) |
| `PaymentReversed` (ADR-0057) | Money that had settled left again and the reversal is final — a `return` on arrival, a `dispute` on loss. Emitted once from `RecordPaymentReversal`; never for an open or withdrawn dispute. **Registration consumes this** to set `payment_status` back to `pending` while leaving `status` and the held quota alone (ADR-0057 point 5). **Admission never listens** — ADR-0057 point 6 | `reversal_id`, `payment_id`, `order_id`, `brand_id`, `settles_type`, `settles_id`, `kind`, `amount`, `currency`, `settlement_method`, `settlement_account_id` (nullable), `provider_reference`, `reason_code` (nullable — the provider's own string), `repay_due_on` (nullable), `reversed_at` |
| `OrderLineReversed` (ADR-0057) | One order line's settlement was undone — the mirror of `OrderLineSettled`, emitted per `registration`-kind line alongside `PaymentReversed`, **only for an order whose `settles_type` is `cart`**, for the same reason `OrderLineSettled` exists. **Registration consumes this** (`RecordReversalOnOrderLineReversed`) | `order_id`, `brand_id`, `kind`, `ref_id`, `order_request_key`, `amount_gross`, `currency`, `reversed_at`, `settlement_account_id` (nullable) |
| `PaymentReversalRecorded` (ADR-0057) | **Module-internal.** A `payment_reversals` row was created or moved — every reversal, every transition, including an opened dispute, a won one and a partial return, none of which crosses the module boundary. Carries the operator notice (ADR-0057 point 8), not a contract | `reversal_id`, `payment_id`, `order_id`, `brand_id`, `kind`, `status`, `amount`, `currency`, `provider`, `provider_reference`, `reason_code` (nullable), `occurred_at` |
| `PaymentUnapplied` (ADR-0057 point 9, #6) | **Module-internal.** A PSP success arrived for an order the checkout-grace sweep had already cancelled: the money moved and the order cannot take it. What happens next is the operator's decision, which this event does not make. The data definition is `Payment.status = succeeded AND order.status = cancelled`, queried by `Payment::scopeUnapplied()` — a `refunded` order's payment also stays `succeeded`, but that money went back on purpose (ADR-0037) and is nothing to apply | `payment_id`, `order_id`, `brand_id`, `amount`, `currency`, `provider`, `settlement_account_id` (nullable), `received_at` |
| `InvoiceIssued` | An invoice number is drawn from the brand's range and the invoice is finalized — immutable from this moment (ADR-0031) | `invoice_id`, `order_id`, `brand_id`, `invoice_number`, `issued_on`, `due_on`, `total_gross`, `currency` |
| `InvoiceOverdue` | An issued invoice passes its due date with its order unpaid. Emitted **once per invoice**, not once per sweep — the sweep runs daily and re-emitting would make one unpaid invoice a daily notification about the same fact | `invoice_id`, `invoice_number`, `order_id`, `brand_id`, `total_gross`, `currency`, `due_on`, `days_overdue`, `detected_at` | implemented |
| `DunningLevelRaised` | An overdue invoice reached the next days-overdue threshold. Commerce declares *that* a level was reached; Messaging decides what a level means to a recipient — the same split D-CNT-08 draws for announcements, which is why no mail is sent from here | `invoice_id`, `invoice_number`, `order_id`, `brand_id`, `level`, `days_overdue`, `raised_at`, `billing_name`, `billing_email` (nullable — the contact may have no account), `total_gross`, `currency`, `due_on` (billing scalars added for ADR-0041 point 8: Messaging's listener must not read this module's models) | implemented |
| `CreditNoteIssued` | A credit note was issued against an order. `reason_code` distinguishes a refund (ADR-0037) from a post-invoice transfer (ADR-0036) — a transfer is immediately followed by a new invoice for the same amount, so treating it as a refund would double-count | `credit_note_id`, `credit_note_number`, `order_id`, `invoice_id`, `brand_id`, `total_gross`, `currency`, `reason_code`, `issued_at` | implemented |
| `CouponRedeemed` (#440) | A coupon use became `spent` — the order carrying it was paid (a €0 order settles itself) | `coupon_id`, `coupon_code_id`, `redemption_id`, `order_id`, `brand_id`, `discount_net`, `discount_gross`, `currency`, `redeemed_at` |
| `CouponRedemptionReleased` (#440) | A reserved or spent use came back — the order was never paid or was cancelled for `payment_window_expired`, `registration_cancelled` or `reversal_unpaid`, refunded in full, the registration or waitlist offer ended before an order, or an organiser gave it back | `coupon_id`, `coupon_code_id`, `redemption_id`, `order_id` (nullable), `brand_id`, `discount_net`, `discount_gross`, `currency`, `released_at`, `reason` |
| `StockExhausted` | A `ProductVariant`'s `remaining()` reaches zero from a `consumeStock()` call — the transition into sold-out, not every purchase against an already-exhausted variant | `variant_id`, `product_id`, `brand_id`, `exhausted_at` |
| `CartExpired` (ADR-0047) | The sweep moves an open cart past `expires_at` to `expired`, after every one of its lines has been released or announced | `cart_id`, `brand_id`, `payer_user_id`, `expired_at` |
| `RegistrationLinePlacedInCart` (ADR-0047, #210) | `PlaceRegistrationLineInCart` took a registration's `instant` settlement into the registrant's cart instead of placing an order — on the placement that creates the line, never on the idempotent replay. **Registration consumes this** to store the hold's deadline on its own row, so its confirmation mail can name the cart and say how long the reservation lasts without reading `cart_lines` | `cart_id`, `brand_id`, `registration_id`, `request_key`, `hold_expires_at` |
| `CartLineExpired` (ADR-0047) | The sweep expires a registration-kind cart line — a product line releases its stock silently instead. **Registration consumes this** to cancel the still-pending registration the line was holding | `cart_id`, `brand_id`, `kind`, `ref_id`, `request_key` (nullable), `expired_at` |
| `CartLineRemoved` (ADR-0047, #219) | A person removed a registration-kind cart line **and did not take it back** — a product line releases its stock silently on the click instead. Since #219 the click only soft-removes (`cart_lines.removed_at`, `Cart::lines()` filters it out while `Cart::removedLines()` sees it) and nothing is emitted; this fires when the undo window closes without an undo, from `ResolveRemovedCartLines` at checkout or from the expiry sweep when the cart hold runs out. `removed_at` is the click, not the close. **Registration consumes this**, the same way it consumes `CartLineExpired`, but with its own reason code `cart_line_removed` (#220) | `cart_id`, `brand_id`, `kind`, `ref_id`, `request_key` (nullable), `removed_at` |
| `CartCheckedOut` (ADR-0047, Task 11) | `PlaceOrderFromCart` moves a cart from `open` to `checked_out` and names the `Order` it produced. Fired alongside `OrderPlaced`, inside the same transaction — nothing consumes it yet; it exists for "this cart is spoken for" without reading `Cart` | `cart_id`, `brand_id`, `payer_user_id`, `order_id`, `checked_out_at` |
| `OrderLineSettled` (ADR-0047, Task 11) | One order line was paid — emitted per line from `RecordPaymentSuccess::settleOrder()`, alongside `OrderPaid`, **only for an order whose `settles_type` is `cart`**. A direct order (`settles_type: 'registration'`) has exactly one thing to confirm and `OrderPaid` already says which; only a cart checkout's order settles more than one thing at once, so only it needs a per-line event. **Registration consumes this** (`RecordPaymentOnOrderLineSettled`) to confirm exactly the `kind: 'registration'` lines that were paid — a `kind: 'product'` line, and the `kind: 'deposit'` line of its Pfand (F5a, D-COM-26), are Commerce's own business | `order_id`, `brand_id`, `kind`, `ref_id`, `order_request_key` (the *order's own* `request_key`, ADR-0036 — the checked-out cart's id, not the per-line settlement request key `CartLineExpired`/`CartLineRemoved` carry), `amount_gross`, `currency`, `paid_at`, `settlement_account_id` (nullable) |
| `OrderSettlementDeferred` (ADR-0071) | The payer chose a deferred provider — `bank_transfer` or `on_site` — and `StartDeferredSettlement` wrote the pending payment, or chose invoice at checkout and `StartInvoiceSettlement` issued the Rechnung (`provider = invoice`, no account, #619). The order stays `pending` (or `payment_reversed`), holds its quota and seat, and no sweep cancels it; a person books the money later. Once per start, never for an idempotent repeat; dispatched after commit. **Registration consumes this** for a direct registration order. **Commerce also listens to its own event** (`ConfirmDeferredSettlementOnOrderSettlementDeferred`): for `bank_transfer` it issues the open placement Rechnung (`IssueInvoiceAtPlacement`) and sends the transfer confirmation, for `on_site` the on-site confirmation (mail table below). For a `payment_reversed` order `due_on` is capped at the reversal's `repay_due_on`, so it never names a later day than `commerce:cancel-unpaid-reversals` honours | `order_id`, `brand_id`, `settles_type`, `settles_id`, `provider`, `settlement_account_id` (nullable — null for `invoice`), `due_on` (`Y-m-d`, bank transfer and invoice; null on site) |
| `OrderLinePrepared` (F5b, ADR-0087) | **Module-internal, audited.** `MarkLinePrepared` moved a goods line of a pickup order from `paid` to `prepared` (D-COM-24). After the commit, as the dispatching person (`commerce.order-line.prepared`) | `order_line_id`, `order_id`, `brand_id`, `quantity`, `prepared_at` |
| `OrderLineHandedOver` (F5b, ADR-0087) | **Module-internal, audited.** `HandOverLines` gave out units of a goods line — one event per line per call (D-COM-24, D-COM-31). After the commit, as the dispatching person (`commerce.order-line.handed-over`); a handover from the entrance app (F5e) names the device and its name tag instead (`via`, ADR-0087 point 10) | `order_line_id`, `order_id`, `brand_id`, `quantity` (this time), `handed_over_quantity` (running total), `line_quantity`, `completed`, `age_confirmed`, `handed_over_at`, `via`, `via_id`, `via_actor`, `operator_user_id`, `operator_label` (all five nullable, null for the console) |
| `PickupReminderSent` (F5c, D-COM-32) | **Module-internal.** `RemindPickupOrders` attempted the day-before reminder for an order — once per order, with the outcome `sent`, `refused` (no address) or `failed` (the day was given back). Counted by `RecordPickupReminderMetrics`; nothing else listens | `order_id`, `brand_id`, `outcome` |
| `OrderLineSettlementDeferred` (ADR-0071) | The deferred twin of `OrderLineSettled`: one per `registration`-kind line of a **cart** order whose payer chose a deferred provider or invoice (#619). **Registration consumes this** | `order_id`, `brand_id`, `kind`, `ref_id`, `order_request_key`, `provider`, `settlement_account_id` (nullable — null for `invoice`), `due_on` |

## Consumes

Events from other modules that this module listens to, and the read models it
maintains from them.

| Event | Owning module | Why |
|---|---|---|
| `RegistrationSettlementRequested` | Registration | Create the order (and, for `settlement: invoice`, the invoice) from the lines and billing party in the payload — without reading a single Registration model. Lines carry the declared tax *class*; the rate and treatment (reverse charge, §19 UStG) are resolved here at settlement time (ADR-0017, ADR-0030) and snapshotted onto the order lines. **Every `instant` settlement is a cart line (ADR-0047 point 3 as amended by ADR-0080):** an `instant` settlement becomes one `registration`-kind `CartLine` in the registrant's own cart, on every brand — the registration already exists and already holds its quota, only where the money settles changes; an `invoice` settlement still gets the direct order this listener always produced |
| `RegistrationCancelled` (proposed) | Registration | Cancel the open order, or issue a credit note if an invoice was already issued |
| `RegistrationQuantityReduced` (D-REG-15) | Registration | The registration bought fewer units, so the money for exactly those goes back — see the refund section above. Queued `afterCommit` so a refusal in Admission, whose listener runs synchronously inside Registration's transaction, drops this job before it is pushed. No order (a `free` or `external` registration, ADR-0026) and an order that is not `paid` are both no-ops: the reduction stands either way |
| `RegistrationCancelled` / `RegistrationRejected` (#440) | Registration | `ReleaseCouponRedemptionsOnRegistrationEnded`: release a reservation held for the registration before any order |
| `WaitlistOfferExpired` (#440) | Registration | `ReleaseCouponRedemptionsOnWaitlistOfferExpired`: release the entry's reservations |
| `WaitlistEntryConverted` (#440) | Registration | `MoveCouponReservationsOnWaitlistEntryConverted`: move the entry's reservations to the registration |
| `OrderPaid` / `OrderCancelled` / `OrderRefunded` (own events, #440) | Commerce | `SpendCouponRedemptionsOnOrderPaid`, `ReleaseCouponRedemptionsOnOrderCancelled` (only for `payment_window_expired`, `registration_cancelled`, `reversal_unpaid`), `ReleaseCouponRedemptionsOnOrderRefunded` (a whole refund releases a spent use) |
| `UserAnonymizationRequested` (proposed) | Compliance | Hand the request to this module's `src/Gdpr/` handler, which must reconcile deletion with statutory invoice retention |
| `StationChanged` (ADR-0086) | Resources | `ProjectEventStation` keeps `commerce_event_stations`, the read model an event's pickup point resolves from (F5b, D-COM-25, ADR-0087 point 3). Synchronous, upsert by `stationId`, `brand_id` from the payload; bumps the brand's `shop` cache scope. Backfilled by `resources:replay-stations` |
| `EventCreated` / `EventRescheduled` / `EventDetailsUpdated` / `EventCancelled` | Event | `ProjectEventSchedule` keeps `commerce_event_schedules`, the read model the day-before pickup reminder takes an event's start, zone and name from (F5c, D-COM-32, ADR-0004). Synchronous, one upsert by `event_id`, `brand_id` from the payload; a reschedule without a brand is ignored. Backfilled by `event:replay-details --with-state` |
| `TicketHolding` (Platform contract, ADR-0085) | Admission binds it | Not an event: asked at call time whether the buyer of a `pickup_at_event` product holds a valid ticket to its event, at add-to-cart and at checkout, and which admission the order binds to (F5b, D-COM-21) |
| `PickupHandover` (Platform contract, ADR-0087 point 6) | Commerce binds it, Admission calls it | Not an event, and the other direction: Commerce *answers* it (`CommercePickupHandover`) so Admission's entrance app hands pickups over without reading Commerce (F5e) |
| `AdmissionCheckedIn` / `AdmissionCheckInCancelled` | Admission | Maintain the checked-in read model that blocks a refund on a checked-in admission (ADR-0037, D-COM-15). A cancelled check-in lifts the block only when `remains_checked_in` is false |
| `BrandCreated` (proposed) | Platform | Initialize the brand's invoice number range and its (unconnected) settlement account |
| `EventPublished` (proposed) | Event | Maintain the event read model used to group and report revenue |

## Dashboard

`commerce.revenue` (trends zone, `RevenueQuery`, `RefundedRevenueQuery` and `OpenDeferredRevenueQuery`, capability `commerce.view-invoices`): paid revenue, refunds (credit notes, counted once on their issue day in the brand's zone) and the open deferred amount (today's outstanding Vorkasse/Abendkasse, not the period's), per currency, never summed across currencies or brands. Two "needs attention" items per brand: `OverdueSettlementAttention` (Vorkasse past due) and `PendingSettlementAttention` (payments pending).

## Capabilities

Declared in `src/Enums/Permission.php`. Roles that grant them are per-brand
data, not code (ADR-0013).

The catalog covers: viewing orders and invoices, issuing and cancelling
invoices, booking payments manually, issuing refunds and credit notes, running
dunning, managing coupons, connecting and managing the brand's settlement
account, viewing and managing the product catalogue (which covers its
categories, F5a, D-COM-33, and — F5b, D-COM-31 — preparing and handing over
the goods of pickup orders, `MarkLinePrepared`/`HandOverLines`, and — F5d —
the pickup point's console and picking list built on them), and
exporting bookkeeping data. Manual payment booking and settlement account management
are deliberately separate capabilities — one is day-to-day treasury work, the
other changes where a brand's money goes. `commerce.shop-manager` (ADR-0045)
is the shop's own starting role: the two product capabilities, the waiting-room settings and viewing
orders, without invoicing, refunds or settlement access. Brand commerce
settings (`commerce.manage-brand-settings`) are brand-holdable; settlement
accounts and bookkeeping stay operator-only. Console credit-note PDFs follow
`commerce.view-invoices`. `commerce.manage-coupons` covers the coupon console and
the Token API's coupon endpoints and is in no default role.

## Mail

ADR-0048 point 3: the module that owns an event owns its mail — every key
below is a Commerce listener calling Messaging's `SendMessage` (never a
Messaging-owned trigger). Money in a payload is a preformatted string
(`"35.70"` + a separate `currency` field); dates are `d.m.Y`/`d.m.Y H:i`
strings, never Carbon. `commerce.operations` and `commerce.coupons` are the topics Commerce
declares (`registerMessageTopics()`); `commerce.operations` is suppressible and digestable, though
both current triggers send `urgent: true` for an immediate nudge rather than
the topic's own 30-minute coalescing window. `commerce.coupons` ("My coupons":
in-app + mail default, push opt-in) is suppressible, not digestable.

| Key | Trigger | Recipient | Topic |
|---|---|---|---|
| `commerce.invoice-issued` | `SendInvoiceMail`, called by `GenerateInvoiceDocument` once an open invoice's ZUGFeRD archive seals — except an open invoice whose order awaits a bank transfer, which mails as `commerce.order-confirmation-bank-transfer` instead (ADR-0071 point 5). Where that confirmation cannot go out (no payer account, no resolvable address), `commerce.invoice-issued` is still sent to the billing email as the fallback, so the Rechnung is never left undelivered | The invoice's billing party, by address (no account required) | — (plain mail) |
| `commerce.invoice-paid` | `SendInvoiceMail`, same call site, when `Invoice::isPaid()` | The invoice's billing party, by address | — |
| `commerce.credit-note-issued` | `SendCreditNoteMail`, called by `GenerateCreditNoteDocument` once a credit note's ZUGFeRD archive seals | The credit note's billing party, by address | — |
| `commerce.order-confirmation` | `SendOrderConfirmationOnOrderPlaced` on `OrderPlaced`, only for `settlesType === 'cart'` and a non-deferred `settlementProvider` (ADR-0071: a deferred choice hears from the confirmation below instead). Since 0.37.0 not for a hosted PSP either — `stripe`, `mollie`, `unzer` (D-CHK-04, #649): the payer is on the provider's page that second, and what follows the payment (`commerce.invoice-paid`) is unchanged; a €0 cart (`none`) and the local development checkout (`null`) keep it | The order's payer (`payer_user_id`) | — |
| `commerce.order-confirmation-bank-transfer` | `SendSettlementInstructions::handle()` with `CONFIRM_BANK_TRANSFER` — from `SendInvoiceMail` once the placement invoice's archive is sealed (with the PDF), or from `ConfirmDeferredSettlementOnOrderSettlementDeferred` when the invoice is held (§14 UStG address missing), already existed, or will not exist at all (a repayment after a reversal: the old invoice is paid, so the mail names the order reference and attaches only the GiroCode) (ADR-0071 point 5) | The order's payer | — (contractual) |
| `commerce.order-confirmation-on-site` | `ConfirmDeferredSettlementOnOrderSettlementDeferred` on `OrderSettlementDeferred` with `provider = on_site` | The order's payer | — (contractual) |
| `commerce.payment-reminder` | `SendSettlementInstructions::handle()` with `REMIND_BANK_TRANSFER`, only from a person's click (#359; ADR-0071 point 7, never a sweep) | The order's payer | — (contractual) |
| `commerce.payment-received` | `SendPaymentReceivedMailOnOrderPaid` on `OrderPaid`: whenever this payment marked an order's existing open invoice paid (any settlement method — names the invoice number and how it was paid), and for a `bank_transfer` booking that marked no open invoice paid (a reversal repayment, or a Rechnung still withheld for a missing address — names the order reference, no invoice number). `commerce.invoice-paid` is never sent for an invoice this listener's `OrderPaid` marked paid | The order's payer | — (contractual) |
| `commerce.pickup-code` | `SendPickupCodeMailOnOrderPaid` on `OrderPaid`, for an order with goods to collect (`pickup_at_event`, `pickup`) — queued after the commit, once per order (F5c, D-COM-22): the code, the lines, the pickup point or address, the forfeit note (D-COM-29), the photo-ID line (D-COM-33), the QR embedded as `pickup-code.png` | The order's payer | — (contractual) |
| `commerce.pickup-reminder` | `RemindPickupOrders` (`commerce:remind-pickups`): the morning before the event at 09:00 in its zone, once per order, for a paid pickup order with units left (F5c, D-COM-32): what is still to collect, the same passage, the QR embedded | The order's payer | — (transactional) |
| `commerce.payment-failed` | `SendPaymentFailedMailOnPaymentFailed` on `PaymentFailed` — a real failure only, and at most once per order (correlation key `order:{id}:payment-failed`, D-CHK-03) | The order's payer | — |
| `commerce.payment-reversed` / `commerce.payment-reversed-manual` | `SendPaymentReversedMailOnPaymentReversed` on `PaymentReversed`, only for an order now `payment_reversed` (ADR-0057 point 8): `-manual` where there is no pay link (a cart order). Both carry the amount, the reason, the `repay_due_on` deadline and, when the brand has a live `bank_transfer` row, its bank details with the order reference (#188) | The order's payer | — |
| `commerce.coupon-issued` | `IssuePersonalCouponCodesJob` (via `Coupons\CouponIssuedNotices`), only with "Notify recipients" ticked on the issue screen; once per newly issued code | The code's owner | `commerce.coupons` |
| `commerce.operations-notice` | Since 0.37.0 sent by Messaging's notice chains, never by Commerce directly (D-NTF-09, ADR-0095, #649): every `OperationsNoticeKind` is a notice type `commerce.<kind>` raised through `Notices\OperationsNotices` with a dedupe key per kind (its class docblock has the table) — `NotifyOperatorsOnStockExhausted`, `NotifyOperatorsOnPaymentFailed`, `NotifyOperatorsOnPaymentReversalRecorded`, `NotifyOperatorsOnPaymentUnapplied`, `NotifyOperatorsOnOrderSettlementDeferred`, `RefundUnitsOnRegistrationQuantityReduced`, `RecordPaymentReversal` (legacy sale), `ReconcilePayments` and the sweeps' `AsksThePspBeforeCancelling` | The type's chain; by default the operator's admins (`platform.access-admin`) at once, then the brand's `commerce.manage-products` holders after 240 minutes with the night pause (D-NTF-06). Visibility: `Notices\CommerceNoticeSubject` | `commerce.operations` |
| `commerce.checkout-abandoned-summary` | Messaging's `messaging:send-notice-summaries` at 08:00 in the brand's zone, built by `Notices\AbandonedCheckoutSummary` from the `commerce.checkout-abandoned` entries `RaiseCheckoutAbandonedNoticeOnOrderCancelled` records once per abandoned order (D-NTF-08): count, total, the buyers with ≥ 2 abandoned checkouts or ≥ 3 payment attempts and no purchase since, a link to `?view=abandoned`. Nothing on a day without abandons | Stage 1 of the `commerce.checkout-abandoned` chain (D-NTF-07) | `commerce.operations` |

`ProviderLabels` returns German labels ('Überweisung / manuell', 'Testzahlung') stored in
`invoices.paid_via` and echoed by both locales of `commerce.invoice-paid` and by the PDF —
deliberate for the DACH release, not a translation gap.

`commerce.payment-failed`'s payload (`Data\PaymentFailedMailData`) carries `payBy` — the
same `Settlement\PaymentWindow` deadline the retry page enforces, already formatted
`d.m.Y H:i`, nullable for a bank-transfer brand's order (#131).

The bank transfer mails carry the transfer block as text (the accessible
form, ADR-0055 point 3), the sealed invoice PDF where one exists, and
`girocode.svg` — SVG because an inline attachment is logged into a JSON
column and PNG bytes are not UTF-8. `Settlement\GiroCodePayload` is the only
place the EPC069-12 format lives; the invoice PDF prints the same payload as
PNG. `commerce.payment-reversed` and `commerce.payment-reversed-manual` print
the brand's bank details when it has a live `bank_transfer` row (#188).

An invoice issued open (at placement for a bank transfer, or for an
`invoice`-settled order) is marked paid by `MarkInvoicePaid` when the order is
paid — the payment snapshot only, never a re-render (ADR-0031) — and no
`commerce.invoice-paid` is sent for it. `RaiseDunningLevel` never duns an
order that awaits a deferred settlement (ADR-0071 point 7).

The pay pages (`pay/Show.vue`, `pay/Order.vue`) read the same facts as the
mails above rather than repeating the hosted-checkout "waiting for the
provider" banner for an order awaiting a deferred settlement: their
`awaitingSettlementVia`/`settlementDueOn` props drive "Pay by
{due day}" for a bank transfer or the on-site note for a door payment, with
no provider banner underneath either.

## UI slots

Slots this module **declares** for others to fill (`Platform\Slots\SlotRegistry`,
ADR-0003 enforcement point 3):

- `shop.index` — the public shop page's extension point. Registration
  contributes its public registration types to it (#240, ADR-0047 point 3).
  A contribution prices itself through Platform's `Pricing\EndPriceCalculator`,
  which `Pricing\TaxCalculatorEndPrices` binds (#234): the contributor sends a
  net amount and a tax class as scalars and gets an `EndPriceData` back with
  both amounts, the resolved rate, the currency and `smallBusinessScheme` —
  the §19 UStG treatment the calculation resolved, which is what decides the
  buyer-facing tax note (#244). Registration declares and Commerce
  calculates (ADR-0017), across a boundary crossed only by scalars.
- `admin.settlement-accounts` — the settlement console's notice region.
  Compliance contributes its missing-checkout-text warning to it (#222).
- `checkout.consent` — the legal control every purchase path renders before
  its order button (#2). Since ADR-0066 it is asked **in context**
  (D-CPL-06): `Settlement\CheckoutConsentSlots::contributions()` hands over
  the union of the order's (or the cart's) lines' opaque `binding_context`
  bags, plus the two facts Commerce owns — the provider the payer chose in
  step one and the order id. Commerce interprets no key of any bag; it
  carries foreign ULIDs, which ADR-0004 permits, and Compliance is the only
  module that knows what they mean. A line with no bag (every line placed
  before ADR-0066 — there was no backfill) contributes nothing and resolves
  the unbound policies only.

Slots this module **fills**: `registration.mine.show` (what a registration
cost and whether it is settled), `registration.coupons` (`commerce/RegistrationCouponCodes`, #440: one component, mode `field` — the code field and
"Available for you" on an `invoice` type's form — or `hint` — the personal coupons an `instant` registrant holds for the event, redeemed in the cart; props from `Coupons\RegistrationCouponOffer`) and `event.landing` (`ShopLandingCard`, what
a visitor can buy for this edition).

## The checkout has two steps (ADR-0066 §6.3, D-CPL-07)

Which legal texts apply to a purchase may depend on the **settlement
provider**, so the provider is chosen first and the texts are shown after.

1. **Step one — choose.** `/pay/registration/{registration}`,
   `/pay/order/{order}` and `/cart` name the order, its deadline and its
   status, and offer the accounts as one choice list with the default ticked
   and one Continue (ADR-0091, below). They name **no legal text at all**.
   The choice posts to `…/choose` and is held in the session per checkout
   target — not on a column, because the cart path has no order yet — and it
   is not a declaration of anything.
2. **Step two — confirm.** `…/confirm` (`pay/Confirm.vue`,
   `cart/Confirm.vue`) renders the order summary, the chosen provider, the
   texts that apply to this purchase *through that provider*, and the one
   accept control. *Back* returns to step one, which un-makes the choice and
   with it the acceptance — a payer may not be held to a list they never
   saw.
3. **Start.** `…/start` and `/cart/checkout` validate `account` against the
   provider on record and `accept_terms` where something applies, emit
   `CheckoutConsentGiven` with the full binding context and the order id (on
   the cart, once `PlaceOrderFromCart` has placed or reused the order and
   before the provider is called), and hand the payer to the provider.

**A brand with a single offered account skips step one** on both pay pages:
there is no choice to make, so the payer lands on the confirmation with that
provider already resolved, and the page carries the deadline and the payment
status step one would have shown. The cart is the exception — step one there
*is* the basket, which the payer has to see regardless, so it shows the single
method as text beside its Continue.

`EXEMPTION_NOTICE` is unchanged and still not a policy.

**Authorization (ADR-0015, converted in 0.23.0, #427).** Every write is an
authorising Action reached through `ActionDispatcher` or from another Action;
every read a controller makes is a `Query`. Console Actions check the brand
against the resolved console scope (`Actions/Concerns/ChecksConsoleBrand`),
buyer Actions and Queries declare `Capability::Authenticated` and check the
payer (`Actions/Concerns/ChecksPayer`) — a row that is not the buyer's is a
404. Webhooks, sweeps, listeners and jobs dispatch as named system actors
(`commerce:webhook-stripe`, `commerce:dunning`, …). Projection listeners,
`MoveCommerceDataOnAccountsMerged` and the waiting-room store write directly
by design. `tests/Unit/ArchitectureTest.php` pins it.

## Payment methods per ticket type (0.35.0 — ADR-0091)

Decision log Round 12 (D-COM-36 … D-COM-39), design
`docs/superpowers/specs/2026-10-22-payment-methods-design.md`, slices #616
… #619. The line columns and the catalogue (#616), the intersection with
its refusal (#618), the default and the choice list (#617) and invoice at
checkout (#619) are built. Amends ADR-0046, ADR-0071, ADR-0080 point 2 and
ADR-0081 point 3.

- **What a line allows** (built, #616). `cart_lines` carry the type's
  `payment_methods`, `default_payment_method` and `terms_days` from
  `RegistrationSettlementRequested` (`PlaceRegistrationLineInCart`, a
  snapshot like the sales window), and `PlaceOrderFromCart` copies them to
  the order line; Commerce never reads the type. A null list — every product
  and deposit line, a type without a list of its own, every line from before
  the columns, an old payload — allows every account and not invoice
  (`allowedPaymentMethods()` on both models). A direct order (an
  invoice-only type's, whose route is its invoice) keeps its lines bare, so
  its pay page offers what it offers today.
- **The offer** (built, #618; `OfferedSettlementAccounts`): the brand's
  payer-selectable accounts ∩ every live line's list (a removed line, #219,
  does not count), together with the existing narrowings (no `on_site` for
  products only, D-COM-35). `displayForCart()`, `forCart()` and `fitsCart()`
  read the cart's lines, `forOrder()` the order lines that carry a list, so
  the pay pages and `StartOrderPayment` offer and re-vet what the checkout
  did; `PlaceOrderFromCart::guardAccountOffered()` re-asks `fitsCart()`.
  A list narrows accounts by provider key: a key the brand has not connected
  is simply not there, `invoice` is never an account. Invoice is offered
  beside the accounts when every live line lists it
  (`offersInvoiceForCart()`; `offersInvoiceForOrder()` for a pending cart
  order that holds no invoice yet), so it settles registration lines only —
  no product line ever lists it — and it needs no account, so a brand with
  none can still be paid by invoice. One order per checkout, one route per
  order.
- **The refusal** (built, #618): an offer the lists emptied, while the brand
  has accounts that the cart's other narrowings leave, is ADR-0081 point 3's
  refusal with a sentence that names the items
  (`OfferedSettlementAccounts::conflictForCart()`, worded by
  `PaymentMethodConflict`). Items that each allow something and nothing in
  common are grouped by what they allow — “These items share no payment
  method, so they cannot be paid in one order: “Aussteller-Paket” (Invoice);
  “Getränke” (Stripe, …). Please check them out separately.” An item whose
  list holds nothing the cart could offer (a method the brand has not
  connected, a transfer D-COM-35 withheld) is told apart, because splitting
  does not help it: “What these items allow is not offered for this order …
  Please contact the organizer.” The cart page shows the sentence as
  `CartData::$paymentMethodsProblem` (`CartPaymentMethodsProblem.vue`, an
  alert beside where the Continue buttons would be, in place of the “no way
  to pay” note), `CartController::choose()` answers a stale choice with it
  and `PlaceOrderFromCart` refuses with it
  (`CartCheckoutRefusedException::noSharedPaymentMethod()`, a 409). A brand
  with no account at all, and a €0 cart (spec §8, no method is chosen), keep
  their old behaviour. The pay pages of an existing order give no such
  sentence: an order is not split, and an empty offer there reads as before.
  `CartData::$transferNotice` blames D-COM-35 only when the lines' lists
  allow the transfer.
- **The default** (built, #617, D-COM-37) is pre-selected:
  `Settlement\DefaultPaymentMethod` answers over the offer it is handed —
  the type default the lines agree on among the offered methods (a line
  without one, a product or a type that left it to the brand, is neutral;
  the default most lines name wins, a tie goes to the brand default when it
  is among the tied, else to offer order — operator, 2026-10-23), else
  `commerce_brand_settings.default_payment_method`
  when it is offered, else the first offered in `PaymentMethodKeys::ALL`
  order (the connectable providers, invoice last). It never offers anything
  itself: `choiceFor()` answers a method key over the accounts and, where
  offered, invoice (#619) — a type default of `invoice` wins only then; the
  local `null` account of a demo brand answers to every hosted provider's
  key, as it does for the lines' lists
  (`OfferedSettlementAccounts::methodKeysOf()`). In a mixed cart (#618's
  offer) the same three rules apply to whatever is left on offer. The brand's default is a connectable provider
  or nothing — never `invoice`, which a ticket type opts into — set on
  `CommerceBrandSettingsCard` (the brand page) from the providers the brand
  has connected; disconnecting the account leaves the value in place and the
  card lists it as not connected until it is changed.
  Step one is one choice list on `cart/Show.vue`, `pay/Show.vue` and
  `pay/Order.vue` (`components/PaymentChoiceList.vue`): a `fieldset` with a
  `legend`, one native radio per method with the account's label and an
  icon, the default checked, one Continue (the arrow keys, the space bar and
  Enter are the browser's); the page props carry the offer in that same
  order and `defaultChoice`, the id of the radio to tick. A single offered
  method skips step one on the pay pages as before; the cart, whose step one
  is the basket, shows it as text beside Continue.
  `ChoosesSettlementAccount` remembers a **method key** — an account id or
  `invoice` (`Settlement\InvoiceRoute::KEY`) — and resolves it against the
  offer as it stands at step two and again at the start, so a manipulated or
  outdated key is refused (a validation error on `account`) and a payer is
  never held to a list they were not shown.
- **Invoice at checkout** (built, #619, D-COM-36, design §6). The choice
  list's last entry where every line allows it, labelled with the terms
  (“Invoice (payable within 14 days)”, `CheckoutAccountData::ofInvoice()`).
  Choosing it asks, at step one and whatever the total, for a complete
  billing address — street, postal code, city, country — plus an optional
  organisation and VAT id for the Rechnung (`CartBillingFields` in the
  choice list's `details` slot; `InvoiceRoute::guardBillingParty()`, the
  `guardBillingAddress()` refusal shape keyed to the field). The address
  waits in the session beside the choice (`ChoosesSettlementAccount`) and
  is asked again at the checkout. `PlaceOrderFromCart` takes `InvoiceRoute`
  in place of an account: it re-vets the offer, places the order as for any
  route (`OrderPlaced` with `settlement_provider = invoice`) and, where a
  provider would be called, `StartInvoiceSettlement` issues the Rechnung —
  `IssueInvoice` with the **shortest** `terms_days` of the lines (design
  Q3; 14 when none names any), the way an invoice type's direct order gets
  it — writes the typed party onto the order, expires a superseded on-site
  row and emits `OrderSettlementDeferred` / `OrderLineSettlementDeferred`
  with `provider = invoice`, `settlement_account_id` null and `due_on` the
  invoice's due date. No payment row, no `settlement_due_on` (the
  transfer's); idempotent per order (an order with an invoice is handed it
  back, nothing is emitted again). The payer lands on the order page; the
  Rechnung is mailed by `SendInvoiceMail` once sealed
  (`commerce.invoice-issued`) and the order confirmation stays silent, as
  for an invoice type. The invoice takes the order off every clock: the
  checkout-grace pass of `ExpireCarts` skips an invoiced order
  (`Order::invoiceExists()`), `PaymentWindow` answers route `invoice`
  without a deadline, and the dunning ladder chases it like any open
  invoice; nothing cancels it automatically. The pay page of such an order
  stays payable online past the cart hold (`PaymentWindow::isInvoiced()`).
  Registration records `settlement_deferred_via = invoice` and the type's
  gate decides when the registration confirms; a row ticket's row is
  confirmed without a clock on the awaiting event (ADR-0090). The pay page
  of a pending cart order offers invoice the same way (`StartOrderPayment`
  with `InvoiceRoute`, the address from its step one), and never skips its
  step one beside it. The cart's tax treatment is not recomputed from the
  organisation or VAT id: they are printed, ADR-0030's domestic treatment
  stands as for every cart (reverse charge remains the invoice type's).
  An invoice-only type keeps its direct order (ADR-0080 point 2) and its
  lines carry no list, so its pay page never offers invoice. The
  `settlement_provider` binding kind lists `invoice`
  (`SettlementProviderTargetProvider`), and step two resolves texts with
  `settlement_provider = invoice` when invoice was chosen.
- `Pricing\PaymentMethodCatalogue` (Platform contract, bound here by
  `Pricing\SettlementPaymentMethodCatalogue`, built in #616) gives the type
  editor every connectable provider (`ProviderLabels`) plus invoice, each
  `connected` when `OfferedSettlementAccounts::forBrand()` offers it now —
  invoice never. `Platform\Pricing\PaymentMethodKeys::ACCOUNTS` is pinned
  equal to `SettlementProviders::CONNECTABLE`.

## Abandoned checkouts (0.37.0 — ADR-0094)

An unpaid cart order whose attempts only lapsed ends as `abandoned`, not
`cancelled`; a lapse raises `PaymentAttemptAbandoned`, not `PaymentFailed`; no
buyer mail, hidden from the lists by default, purged after 30 days. Operator
notices of this module go through Messaging's chains: see ADR-0095. Details:
ADR-0094 and decision log Round 20 (D-CHK, D-NTF).

**Commands.** `commerce:purge-abandoned-checkouts` (daily 03:17, system-only
`Actions\PurgeAbandonedCheckouts`, audited as
`commerce.order.abandoned-checkout-purged`; Registration's half is
`registration:purge-abandoned`, daily 03:40) and the one-off
`commerce:reclassify-abandoned-orders {--dry-run}` (idempotent, run once per
instance after the rollout).

**Notice types (D-NTF-06, -08, -09).** Commerce registers one Messaging notice
type per `OperationsNoticeKind`, `commerce.<kind>` (eleven: the ten former
operations notices plus `commerce.checkout-abandoned`), about three subject types (order, payment,
variant), all answered by `CommerceNoticeSubject` (viewers: operator admins and the brand's
`commerce.manage-products` holders; no reaction of its own, so acknowledging
applies) and all on topic `commerce.operations` and template
`commerce.operations-notice`. The default chain is `OperationsNotices::defaultChain()`:
operator admins at once, then the brand's `commerce.manage-products` holders
after 240 minutes with the night pause. `commerce.checkout-abandoned` defaults to
the daily summary built by `Notices\AbandonedCheckoutSummary`. Call sites raise
through `Notices\OperationsNotices` with a dedupe key per kind (its class
docblock holds the table); no call site fans out to role holders any more.

## Console search (0.41.0 — ADR-0099)

Orders, invoice numbers (an exact-hit row that opens the order), products, categories, coupons and coupon codes are searchable from the console (#677, `Search/`): each source reads its list's own Query (`OrdersQuery`, `OrderInvoicesQuery`, `ProductsQuery`, `ProductCategoriesQuery`, `CouponsQuery`, and `CouponCodeSearchQuery` for the codes across coupons) under that list's capability, with `LikeTerm` escaping; order and invoice rows are `personal`, and a coupon code row never names its owner.

## Activation

**Core tier: always active.** Every brand needs Commerce and no Pennant feature
gates it. The module self-registers through `CommerceServiceProvider` at boot
(ADR-0003).

Always active does not mean always used: a brand running only `settlement:
free` registration types — which is exactly the Phase 1 PoC scope — never
causes an order to exist. Commerce stays dormant until a registration type
declares a settlement that needs money to move.

## Open questions

Zero-value orders are no longer open — see ADR-0026 and the settled note
under "Owns" — `Order`.

1. ~~**Where the price lives.**~~ **Settled by ADR-0017:** the type keeps the
   declaration (value object), Commerce computes line totals, tax and rounding
   and snapshots them onto the order. The catalogue alternative was rejected
   for release; the value object keeps that path open.
2. ~~**Tax model scope.** Which German VAT cases must be supported at release —
   standard and reduced rates, reverse charge for B2B exhibitors, the small
   business exemption, and whether cross-border sales need OSS handling.~~
   **Settled by ADR-0030 (decision log Round 6, D-COM-13):** standard +
   reduced rates, reverse charge for B2B exhibitors holding a VAT ID, §19 UStG
   as an operator flag. OSS is out of release scope.
3. ~~**Invoice document integrity.** PDF rendering, immutability, archival, and
   GoBD-compliant retention — including whether e-invoicing formats (ZUGFeRD /
   XRechnung) are release scope or later.~~ **Settled by ADR-0031 (decision log
   Round 6, D-COM-14):** GoBD-compliant immutable PDF plus archival, issued as
   hybrid ZUGFeRD. XRechnung deferred.
4. ~~**Bank reconciliation.** Whether CAMT.053 / MT940 import is built, or
   manual booking remains the only path for bank transfers until after
   release.~~ **Decision log Round 6 (D-BATCH):** manual booking only at
   release — no CAMT.053 / MT940 import.
5. ~~**Refund policy interaction.** What a refund means when the associated
   admissions have already been checked in — and whether Commerce may express
   any opinion about that, or only report the refund and let Registration
   decide. **The remaining open Commerce question** after the Round 6 gate
   review — every other item on this list is now settled.~~ **Settled by
   ADR-0037 (decision log Round 7, D-COM-15):** a checked-in admission blocks
   the refund. Commerce answers from its own check-in read model, fed by
   Admission events carrying `registration_id` — never by reading Admission
   tables. This was the last open Commerce question; nothing on this list
   remains open.
6. ~~**Instalments.** Whether exhibitor invoices support partial payment plans,
   and how dunning behaves against a plan rather than a single due date.~~
   **Decision log Round 6 (D-BATCH):** not at release.
7. ~~**Multi-currency.** Whether a brand may sell in more than one currency, or
   currency is fixed per brand.~~ **Decision log Round 6 (D-BATCH):** fixed
   per brand.
