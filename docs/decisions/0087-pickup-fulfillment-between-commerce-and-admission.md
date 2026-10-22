# ADR-0087: Pickup fulfillment lives in Commerce; Admission's entrance app hands over through a Platform contract

**Status:** accepted (2026-10-21; decision log Round 11, D-COM-21, D-COM-22,
D-COM-23, D-COM-24, D-COM-25, D-COM-28, D-COM-29, D-COM-31, D-COM-32,
D-COM-33; GitLab #587, #589). Amended 2026-10-22 by the PWA slice (F5e,
#607, milestone 0.34.1 per D-PLT-24): point 10 states the contract as built,
which adds one parameter and records the device actor differently from
point 6's sketch.
Builds on ADR-0004, ADR-0033, ADR-0047, ADR-0085, ADR-0086.

## Context

The drinks pre-order of SX31 (20.11.2026) sells goods that are collected at
the event: a guest orders Club-Mate in the shop, the organiser packs it, and
someone at the infopoint hands it over. Three modules touch that path and none
may read another's tables (ADR-0004):

- **Commerce** owns the order, its lines, the money and the shop.
- **Admission** owns tickets and the entrance PWA, the only app that scans
  at the door (ADR-0033: offline-capable, no attendee data on devices, a
  device token rather than a person's session).
- **Resources** owns the hall plan, and since ADR-0086 the stations drawn on
  it — one of whose types is `pickup`.

The operator settled the shape in Round 11: one fulfillment type per order
with `none` included (D-COM-21), `pickup_at_event` only for a buyer who
already holds a ticket (D-PLT-23, ADR-0085), Commerce owning the pickup code
and the line status with the console its own, the PWA calling a Platform
contract `PickupHandover` that Commerce binds (D-COM-22), whoever shows the
code collects (D-COM-23), paid → prepared → handed over with partial
handovers (D-COM-24), one active pickup point per event (D-COM-25), `pickup`
at the operator's address working and `shipping` an enum case only
(D-COM-28), the existing order-management permission for the handover with
every handover audited (D-COM-31), and the age confirmation at the handover
(D-COM-33). This ADR states how those pieces fit, for the slices that build
them: F5b (the model), F5c (pickup code, QR, mails, reminder), F5d (the
console, the picking list) and the PWA handover, which may slip to 0.34.x
(D-PLT-24).

## Decision

1. **The fulfillment type is a product attribute, and an order has exactly
   one.** `products.fulfillment_type` is `none` (every product sold before,
   tickets, digital goods), `pickup_at_event`, `pickup` or `shipping`
   (`Enums\FulfillmentType`; additive). A product of `pickup_at_event` must
   name its event (`SaveProduct` refuses otherwise); `shipping` is refused by
   the console and never orderable. Every cart line names a *target* — its
   product's type, and for `pickup_at_event` also the event, because the
   order binds to one event and one ticket; a registration line is always
   `none`. `Fulfillment\CartFulfillment` refuses a product whose target
   differs from the cart's, under the cart's row lock, with a message that
   names the way out ("complete or empty your cart first": a payer has one
   open cart, `carts_one_open_per_payer`, so there is no second cart to
   start). The registration form places its line without asking — a
   refusal there would fail the registration itself, which Commerce may not
   do — so `PlaceOrderFromCart` asks again and refuses a mixed cart; the cart
   page says why before the buyer tries (`CartData::$fulfillmentProblem`).
   The type is read from the product when asked, not snapshotted on the cart
   line: it is a property of the goods, not a promise like the price, and the
   checkout re-validates anyway. The order keeps it (`orders.fulfillment_type`).

2. **`pickup_at_event` needs a ticket the buyer already holds, asked twice.**
   `TicketHolding::holds()` (ADR-0085, resolved at call time) when the goods
   go into the cart and again at checkout, because a ticket can be revoked
   while the goods wait. The order is bound to the product's event
   (`orders.event_id`) and to the ticket the buyer held at checkout
   (`orders.admission_id`, `TicketHolding::admissionIdFor()`). **The ticket
   is not locked.** D-COM-23 makes the code, not the ticket, the credential:
   the admission is a hint the console shows (the holder's name, their
   check-in state), never a gate, and a lock would only stop the buyer from
   handing their ticket on for the sake of that hint. A ticket refunded
   after the order is paid leaves the order standing; refunding the drinks is
   the organiser's call (D-COM-29). Product orders of the other types take
   `orders.event_id` from their products' event the way registration orders
   take it from their registrations (`Orders\OrderEventLink`; a product
   without an event abstains).

3. **The pickup point is Commerce's projection of Resources' stations,
   resolved per event when read.** `ProjectEventStation` keeps
   `commerce_event_stations` from `StationChanged` alone (one upsert by
   `stationId`, every type kept, `removed` kept as a flag;
   `resources:replay-stations` is the backfill). An event's pickup point is
   its one station of type `pickup` that is published, active and not
   removed (`Fulfillment\PickupPoints`). None, or more than one, resolves
   nothing: `pickup_at_event` goods of that event cannot be bought (the shop
   shows them without a buy button, the cart and the checkout refuse with a
   message), and the product editor names the competing stations — D-COM-25
   allows one, and Resources does not enforce it (ADR-0086 point 4). **The
   order binds to the event, not to the station**: nothing about the station
   is stored on the order, so a pickup point renamed or replaced before the
   event moves every open pickup with it; the confirmation mail names the
   point as it was when the mail was written, the order page as it is now.
   The projection bumps the brand's shop cache, which caches each product's
   pickup point with it.

4. **Commerce owns the line status.** A goods line of a pickup order
   (`fulfillment_type` `pickup_at_event` or `pickup`; never a deposit line,
   never a registration line) carries `order_lines.fulfillment_status`:
   `paid` when the order is paid (`Fulfillment\PaidHandoverLines`, inside
   `RecordPaymentSuccess`'s transaction), then `prepared`, then
   `handed_over`, never back. `handed_over_quantity` counts the units that
   left, so a partial handover keeps the line `prepared` until its last unit;
   units a refund credited back are not left to hand over. Two Actions are the
   only writers: `MarkLinePrepared` (one line) and `HandOverLines` (one order,
   a quantity per line, an age confirmation where a line's product is marked
   16 or 18 — D-COM-33, the confirmation is on the person collecting). Both
   lock the order row before the lines (the money path's order, so a refund
   of the same order waits), refuse with `HandoverRefusedException` before
   writing, and announce every move as an `AuditableEvent`
   (`OrderLinePrepared`, `OrderLineHandedOver`) after the commit, as the
   person who dispatched them (D-COM-31: user and time). **The capability is
   `commerce.manage-products`**: D-COM-31 names "the existing
   order-management permission" and the interview's "shop/order-management
   permission"; Commerce has no `manage-orders`, and the one that manages
   the shop and its orders is the shop's, held by its starting role
   `commerce.shop-manager` (ADR-0045). No new capability, as decided.

5. **Commerce owns the pickup code** (F5c). It is an opaque short code
   (`XXXX-XXXX`, an unambiguous alphabet) plus a QR of it, one per pickup
   order, stored on the order, shown on the order page and in the
   confirmation and reminder mails. It identifies the order and nothing
   else: it is not a KVX1 token, not signed, not derived from the ticket, and
   Admission never stores it. Whoever shows it collects (D-COM-23).

6. **The entrance PWA hands over through `Platform\Fulfillment\PickupHandover`,
   which Commerce binds** (the PWA slice; may slip to 0.34.x). Admission's
   entrance API stays the only thing the PWA talks to; its pickup mode calls
   the contract, never Commerce. The contract, in `EventAudience`'s and
   `TicketHolding`'s shape (a Platform class over one tagged binding, failing
   closed when Commerce is not bound):
   - `lookup(string $brandId, string $eventId, string $code): ?PickupHandoverView`
     — the order's lines with what is left of each, their age marks, the
     buyer's name and whether the bound ticket is checked in (the D-COM-23
     hint; the PWA shows it, never blocks on it). Null for an unknown code, a
     code of another event or brand, an unpaid order.
   - `handOver(string $brandId, string $eventId, string $code, array $quantities, bool $ageConfirmed, HandoverActor $actor): PickupHandoverResult`
     — Commerce dispatches `HandOverLines` as the actor; the result names
     what was handed over or the refusal's message.
   Payloads are scalars and Platform Data classes (ADR-0004). The PWA is
   online-only for the handover (D-COM-33): it holds no order data offline,
   in keeping with ADR-0033. **The actor** is the person behind the device:
   the entrance device is bound to its checkpoint and an operator name tag
   (ADR-0033 has no user session at the door), so `HandoverActor` carries
   `type: entrance_device`, the device id and the name tag, and Commerce
   records them in the audit row (`actorType`/`actorId`, the name tag in the
   context). Admission vouches that the device is live and bound to the
   event; Commerce trusts the call because only Admission's authenticated
   entrance route reaches it. The console's handover (F5d) runs as the
   signed-in person through `HandOverLines` directly.

7. **What crosses which boundary.** Commerce reads Resources only through
   `StationChanged`, Admission only through `TicketHolding` (and, for the
   console hint in F5d, Admission's check-in events into its existing
   `commerce_checked_in_admissions` read model, ADR-0037). Admission reads
   Commerce only through `PickupHandover`. Resources knows nothing about
   pickups beyond the `pickup` station type.

8. **What the pickup code is, and what reads it** (F5c, #589). Point 5
   stated the intent; this is how it is built, for the slices that read it.
   - **The code** is `XXXX-XXXX` over `ABCDEFGHJKMNPQRSTUVWXYZ23456789` (no
     0/O, no 1/I/L; 31^8 per brand), `orders.pickup_code`, unique per brand by
     an index and by a check before the write. It is drawn by
     `RecordPaymentSuccess` in the transaction that marks the order paid —
     **never before the payment, never for an order of type `none`**, kept
     when the order is repaid — and exists for `pickup` at the operator's
     address as well as for `pickup_at_event`: one mechanism, so the lookup
     and the console treat both alike.
   - **The QR** encodes `KVXP1.<code>`. The prefix is the entrance app's
     dispatch key (point 6): the `KVX1.` tokens of tickets and `KVXP1.` pickup
     codes can never be taken for one another, and a later change of what the
     QR carries is a new prefix beside this one. No secret, no signature —
     the lookup is online only and behind a device's or a person's authority
     (D-COM-23: whoever shows the code collects). Rendered server-side: SVG for
     the order page, a PNG embedded in the body of the mails (Gmail and
     Outlook do not render an SVG attachment), the typed code beside it.
   - **The mails.** `commerce.pickup-code` goes to the payer when a pickup
     order is paid, whichever way (a card payment gets no other mail with the
     code); `commerce.payment-received` and the confirmations render the same
     passage — point or address, forfeit note (D-COM-29), the code or the
     promise of it, the photo-ID line for 16/18 goods (D-COM-33). All
     transactional: no topic, no opt-out, because they carry what the guest
     needs to collect what they paid for.
   - **The reminder** (D-COM-32) is Commerce's own sweep. Commerce needs an
     event's start, and keeps `commerce_event_schedules` from Event's ID-only
     events (ADR-0004) rather than asking Event: wall clock plus IANA zone
     (ADR-0027), a name and a cancellation flag. It is due at 09:00 on the
     calendar day before the event's first day, on the event's clock, until
     the event starts; sent once per paid `pickup_at_event` order with a unit
     left to hand over, not to an order paid after that morning (its code mail
     is hours old). The stamp is `orders.pickup_reminder_sent_at`.
   - **The lookup** is `Queries\PickupOrdersQuery` plus
     `Fulfillment\PickupOrderViews`: by code (any typing, the QR payload, a
     prefix), order reference, or buyer; per brand and optionally per event;
     lines with what is left of each, the highest age mark, the buyer's name
     and whether the bound ticket is checked in. F5d's console and the future
     `PickupHandover::lookup()` (point 6) read it; the hints never gate.

9. **The console and the picking list** (F5d, #592). The pickup point's
   screen is Commerce's and writes nothing of its own.
   - **Event-addressed, one capability.** `/admin/events/{event}/pickups` and
     the picking list under it are addressed by the event (the cash desk's
     shape), every Query and Action is the F5b/F5c one
     (`PickupOrdersQuery`, `PickupLinesQuery`, `MarkLinePrepared`,
     `HandOverLines`) and every route needs `commerce.manage-products`
     (D-COM-31); an order or event outside the console's brands is not found.
     The handover runs as the signed-in person, so the audit rows of point 4
     name them.
   - **An order's step is derived, never stored.** `PickupProgress` — paid
     (something left is not packed), prepared (all left is packed), partly
     handed over, done — is read off `PickupStanding`'s lines, the arithmetic
     `HandOverLines` refuses on, so the filter, its numbers and the Action
     cannot count differently. The filter and the search are the server's
     (the numbers cover all matches, one page of 50 is built in full), and
     the ticket reference — the tail of the admission id the order is bound
     to — joins the code, the name and the order reference as a search key.
   - **The hint is a hint.** The panel prints the ticket holder's name and
     check-in state under a sentence that says whoever shows the code
     collects (D-COM-23); the age confirmation is a checkbox on the person
     collecting, asked while a restricted line is among the units going out
     now and enforced by `HandOverLines` regardless (D-COM-33).
   - **The picking list adds goods up per variant** (total, prepared, still
     to prepare, handed over, deposit gross after credit notes), reading
     credits the way point 4 does; its CSV is the console's Excel dialect and
     its download is an audited record (`commerce.picking-list.exported`),
     like the other exports — not a domain event, nothing listens.

10. **The entrance app's pickup mode, as built** (F5e, #607). Point 6's
    shape holds; these are the details it left open, and two that differ.
    - **The contract** is `Platform\Fulfillment\PickupHandover` over the
      providers tagged `konventix.pickup-handover` (`PickupHandoverProvider`;
      the first one answers), bound `scoped()`. `available()` says whether
      anything is bound; unbound, `lookup()` is null and `handOver()` refuses
      as `unavailable`. **`handOver()` takes one more, optional argument than
      point 6 named:** `$expectedHandedOver`, each chosen line's handed-over
      count as the caller last saw it. `HandOverLines` checks it first, under
      the row lock, and refuses with `changed` when a line moved — so a
      request resent after a lost answer, or a second tablet built on the
      same view, is refused instead of handing the units out twice, without
      an idempotency table. The console sends none and is unchanged. The
      result is `PickupHandoverResultData` (`handedOver`, `refusal` — the
      `PickupHandoverRefusal` codes, which `HandoverRefusedException` now
      carries as `reason` —, `message`, `units`, and `order`, the
      `PickupHandoverViewData` as it stands after the call, on a refusal
      too). The view carries the code, the order reference, the buyer's name,
      the ticket hint, `open`, the highest age mark and per line ordered,
      handed over, credited, left, `prepared` and the age mark — never the
      order id.
    - **A device finds an order by its whole code only**
      (`PickupCode::normalise()`, typed in any form or as `KVXP1.<code>`), at
      its brand and the event of its checkpoint, through `PickupOrdersQuery`
      without a search term plus an exact match. The console's other keys
      (name, e-mail, order or ticket reference, half a code) are not a
      device's: it can neither browse orders nor find a person through them.
      `CommercePickupHandover` reads and dispatches as the system actor
      `commerce:pickup-handover`.
    - **Which device may.** A checkpoint carries `hands_over_pickups`
      (a door only; switched in the console's Checkpoints tab under
      `admission.manage-checkpoints`, off for every existing door). Every
      device enrolled at such a pickup point may look up and hand over; any
      other device is refused by the dispatcher (`HandsOverAtPickupPoint`,
      403, audited as a denial). No user capability at the door, as
      ADR-0033 has none, and none was added (D-COM-31). The flag is
      Admission's: it is about what the devices there are trusted with, while
      D-COM-25's pickup station is where the shop tells guests to go.
    - **The actor in the audit row differs from point 6's sketch.**
      `actor_type` values are a contract (`ActorType`: user, api token,
      system), so there is no `entrance_device` actor type. `HandoverActor`
      carries `type: entrance_device`, the device id, the device's system
      actor name (`admission:entrance-device`) and the name tag Admission
      resolved through `OperatorAttribution` exactly as on a scan; Commerce's
      `OrderLineHandedOver` records the crew member the tag names as the
      actor (as `AdmissionCheckInCancelled` does) and otherwise the system
      actor `admission:entrance-device` (as `EntranceSearchPerformed` does),
      with `via`, `via_id` and the tag in the context.
    - **Names on a door screen.** The view names the buyer (D-COM-23's hint),
      so the lookup is the second place ADR-0033's 2026-09-30 amendment
      covers: on screen, online, `no-store`, never stored on the device, and
      every lookup audited (`admission.entrance-pickup-lookup`: device,
      checkpoint, event, name tag, found — never the code, which is the
      credential).
    - **The endpoints** are `POST /api/entrance/pickups/lookup` and
      `/pickups/hand-over` (POST so the code never sits in a URL), one
      throttle `admission-entrance-pickup` of 60 a minute per device. An
      unknown, foreign or unpaid code is one 404; a refused handover is a 200
      with the refusal and the current order.
    - **The app** dispatches on the `KVXP1.` prefix before evaluating
      anything: a pickup QR is never evaluated, buffered or written to the
      history. At a pickup point it opens the pickup sheet (the order lives in
      the component and nowhere else); anywhere else it shows a red "pickup
      code" screen. Preparing lines stays the console's.

## Alternatives considered

**Snapshot the fulfillment type on the cart line.** Consistent with the
price snapshot, but the type is a property of the goods: an organiser who
switches a product to pickup at the event wants the next checkout to follow
it, and the checkout re-checks anyway. Rejected.

**Refuse the registration line in a goods cart.** It would make "a cart
holds one type" literally true, but `PlaceRegistrationLineInCart` runs inside
the registration's own transaction; a refusal there fails the person's
registration with a server error (Registration only converts a refusal into a
form error for a sales window that closed in between). Rejected for the
checkout refusal and the cart page's notice.

**Lock the ticket for the order's lifetime (ADR-0085's lock).** It would keep
`admission_id` pointing at a ticket the buyer still holds, but D-COM-23 makes
the code the credential and the ticket a hint; a lock would stop holder
changes for no gain and need a release path on every handover and refund.
Rejected; the hint may be stale and says so.

**Store the pickup station on the order.** It would pin each order to where
it was bought, but D-COM-25 has one pickup point per event and an organiser
who moves it before the event wants every order to follow. Rejected; the
event is the binding.

**The PWA talks to Commerce, or Commerce to the PWA's API.** Either puts a
second module behind the door device's token and breaks ADR-0033's "the
devices talk to Admission". Rejected for the Platform contract, the same
shape as `TicketHolding` in the other direction.

**A new `commerce.hand-over` capability.** Asked in the interview and turned
down (D-COM-31). Not taken.

**Bind the device's right to the event's pickup station (F5e).** D-COM-25's
station would name where the tablet stands, but Admission would need its own
projection of Resources' stations to ask it, a plan would have to be
published before a tablet could hand anything over, and a second tablet at the
infopoint would need the same binding anyway. Rejected for the checkpoint
flag of point 10.

**An idempotency key per handover (F5e).** A client-chosen handover id, as the
door's scans carry, would make a resend replay the first answer, but needs a
table Commerce does not have and still lets a second tablet on the same order
hand out what the first already did. Rejected for the seen counts of point 10,
which refuse both.

## Consequences

- `orders.fulfillment_type`, `orders.admission_id`, the four line columns and
  `commerce_event_stations` are new; existing rows read `none`, null and 0.
  `resources:replay-stations` must run once after the deploy so plans drawn
  before it have their pickup points in Commerce.
- Product orders whose products name one event now appear on that event's
  order lists and revenue, which before only registration orders did.
- `konventix_fulfillment_refusals_total{brand, reason}` and
  `konventix_pickup_lines_total{brand, outcome}` are on the sale dashboard's
  "Waiting room and stock" row (ADR-0059). A run
  of `no_pickup_point` on the sale day is an organiser with no, or two,
  pickup points; buyers are told, so no alert.
- F5c (#589) adds the pickup code, its mails, the reminder and the lookup on
  top of this model without a new status: `orders.pickup_code`,
  `orders.pickup_reminder_sent_at` and `commerce_event_schedules` are new;
  `event:replay-details --with-state` must run once after the deploy so
  events created before Commerce listened have their start and zone, and
  `konventix_pickup_reminders_total{brand, outcome}` joins the sale
  dashboard's "Waiting room and stock" row. Orders paid as pickup orders
  before the migration get their code from it.
- F5d (#592) adds the console (open pickups of the event's point, search,
  manual handover, picking list and its CSV) on `MarkLinePrepared`/
  `HandOverLines` and the F5c lookup; it adds no table, no event and no
  capability, one throttle (`commerce-pickups`) and one audit action
  (`commerce.picking-list.exported`). The PWA slice (F5e, #607, 0.34.1) adds
  `PickupHandover` and its Data classes, Commerce's binding, the column
  `checkpoints.hands_over_pickups`, two entrance endpoints with one throttle
  (`admission-entrance-pickup`), one audit action
  (`admission.entrance-pickup-lookup`) and the app's pickup mode; no table, no
  capability, no metric (handovers count on `konventix_pickup_lines_total`
  like the console's). An operator makes a checkpoint a pickup point before
  its tablets hand anything over (`docs/operations.md`).
- `shipping` stays an enum case: selling it needs an address, shipping costs
  and a carrier, none of which this ADR decides.
