# Row tickets — design

> Written 2026-10-22 from the operator discussion of the same day (decision
> log Round 12, D-REG-27 … D-RES-14; ADR-0090). Release 0.35.0, slices
> #610 … #615. The design package ships on `feat/0-35-0-plan-rows` with
> slice 1's code. Style and depth follow the 2026-09-18 ticket-claims design.

## 1. What this builds

A **row ticket** is a ticket type a clan or team buys once: it grants N
admissions (six, say) and books **one whole row** of the hall plan, which may
have more seats than people (ten); the whole row is blocked for the group.
The organiser forms rows by hand in the editor (§4); the type declares a size
range and shares seats, plan and quota with singles, the quota counting seats
(§5); the checkout holds a fitting empty row and payment confirms it (§6);
holders pick their own seat inside the row, organisers move whole rows (§7);
reminders and a list get everyone seated (§8); a booked row reads as blocked
everywhere, with the group name and the occupant on hover (§9).

## 2. What already exists (verified 2026-10-22 on origin/develop 27eff9fc)

- **Plan document** (`PlanDocumentData`: `schema`, `elements`). A `group`
  (`layout` linear|grid, `labelSchema` `{row}`) is projected as
  `resources.group_id`; grid rows are no entities, group labels are not
  projected. `SavePlan` projects places, soft-deletes removed ones, refuses an
  occupied place's delete, recategorisation or block without `release`
  (`PlanConflicts`) and runs `PlanInvariants` (= `invariants.ts`);
  `PublicSeatplanDocument` whitelists the public plan field by field.
- **Claims and bookings.** A `seating` grant (`resourceTypeIds`,
  `seatingMode` pick|assign, `quantity` × the registration's quantity)
  becomes one `resource_claims` row on `RegistrationConfirmed`
  (`CreateSeatClaims`, unique `(registration_id, amendment_id)`).
  `resource_bookings`: one row per place, `resource_bookings_no_overlap`
  (gist, held/confirmed), `resource_bookings_one_place_per_admission`;
  `admission_id` binds a seat to a ticket.
- **Pick paths.** `AssignPlaceToAdmission` lets the buyer or the holder seat
  one ticket; picking a place the claim holds unbound rebinds it (release,
  hold bound — the `$unbound` branch); the cap is the claim's `quantity`
  across bound and unbound bookings; giving up releases the seat.
  `AssignPlacesToRegistration` releases **all** of the claim's live bookings
  (`repicked`) before it books the new set — it would unseat every holder.
  `EligiblePlaces::forClaim()` filters by category, plan, deletion and
  `blocked` only.
- **Holds.** `HoldResourceBooking` takes its clock from the category
  (`hold_minutes > 0`), which is 0 for seat categories; `ExpireResourceHolds`
  (`resources:expire-holds`, every minute) expires clocked holds one booking
  at a time and never touches a claim. `FulfilResourceClaims` books
  `resource_claim` grants first fit (natural order by plan, zone, group,
  ref), skipping a taken unit on `ResourceUnavailableException`.
- **Races.** `SeatRace::isRaceFailure()` knows `23P01`, `40P01` and the
  constraint name; `resources:probe-seat-race {place}` races N processes for
  one place (`SeatRaceProbeTest`, CI). A nested `DB::transaction` returns to
  its savepoint on an ordinary error but rethrows `40P01`/`40001` as
  `DeadlockException` without doing so (`handleTransactionException`), which
  leaves the PostgreSQL transaction aborted.
- **Quota.** `SubmitRegistration` consumes `registrations.quantity` units on
  every quota of the type, last in the transaction (`consumeQuotasAtomically`,
  #454); release paths release `quantity` plus amendments; a refusal waitlists
  (D-REG-12). `quotas.resource_type_id` links a seat category's quota;
  `AdjustQuotaOnPlaceSupplyChanged` consumes or releases on
  `PlaceSupplyChanged` (block, unblock, reserve, release). `PublicTicketStats`
  counts sold as `SUM(quantity)`; `EventRegistrationStats` shows units sold
  per type; `PublicAttendees::count()` counts distinct registrants of
  confirmed registrations (ADR-0064 §2).
- **Projections elsewhere.** Admission's `ProjectAdmissionSeat` writes
  `admission_seats` (bound bookings) and `admission_registration_seats`
  (unbound ones, #103) from `ResourceBookingConfirmed/Released/Standing`; the
  ticket page, PDF and attendee list name the seat from them, falling back to
  the registration's unbound seats. `PlanConsoleReader::occupancy()` and
  `PublicSeatNames` name a booking's ticket holder, **else the claim's
  registrant** (ADR-0089 §2).
- **Commerce.** A cart reserves 20 minutes from its last touch and 60 once
  checked out (`Cart::LIFETIME_MINUTES`, `CHECKOUT_GRACE_MINUTES`); a dying
  cart line cancels its pending registration. A bank transfer (ADR-0071) is
  due placement plus the account's `paymentWindowDays` (default 7, 1–60),
  shown, never enforced; only goods collected at the event are capped at the
  day before it (D-COM-35, `PickupTransferLimits`) — tickets are not.
  Payment at the entrance is the other deferred provider: `OrderSettlementDeferred`
  with `provider = on_site`, `BookPayment` at the door. Nothing cancels an
  unpaid deferral on a schedule; an operator does, by hand from a list —
  `CancelOverdueBankTransferOrders` (`admin.orders.overdue-bank-transfers`,
  ADR-0071 point 7) or, after the event, `CancelUncollectedOnSiteOrders` (the
  POS page, `admin.events.pos.uncollected`) — both reason `cancelled_unpaid`,
  on which Registration cancels a registration not yet confirmed. No approval
  expires; an application ends by approval, rejection or withdrawal.
- **Not there.** Rows, a hold at submission, a Platform contract between
  Registration and Resources, any mail Resources sends, and **a word filter
  in Community chat** (`PostMessage::guardBody()` trims and checks the length;
  the operator chose length and moderation for the group name too, §9.4).

## 3. Vocabulary

| Word in the UI | Model | Meaning |
|---|---|---|
| Reihe / row | `SeatRow` (`resource_seat_rows`) | places the organiser formed into one bookable unit; label, groups-only switch |
| Reihenticket / row ticket | a `RegistrationType` with a row grant | N admissions plus one whole row |
| Gruppe / group name | `resource_claims.group_name` | the clan or team name the buyer shows on the row |
| Platz offen / unpicked | an admission of a row claim without a bound booking | the holder has not chosen a seat in the row yet |
| Nur Gruppen / groups only | `resource_seat_rows.groups_only` | singles may not pick in this row |

The code says `seatRow`, never the layout `group` or a table row.

## 4. Resources: rows in the plan (#610)

### 4.1 Document (additive to `konventix.plan/v1`)

- `PlanDocumentData` gains `seatRows: list<SeatRowData>` (default `[]`):
  `SeatRowData { id: ULID, label: string (1..40), groupsOnly: bool = false }`.
- A `place` element gains `seatRowId: ?string`. **A place is in at most one
  row by construction** — one field, not a member list. Layout groups are
  untouched: a place may be in a group and in a row.
- Generator: regenerating a group keeps existing ids, so their `seatRowId`
  survives; a removed place leaves its row.

### 4.2 Projection

`SavePlan` projects, in the same transaction as places:

| Table / column | Note |
|---|---|
| `resource_seat_rows` | `id` = row id, `brand_id`, `plan_id`, `event_id`, `label`, `groups_only`, `seat_count` (live members), `deleted_at` (soft — booking history keeps its row); unique `(plan_id, lower(label))` where not deleted |
| `resources.seat_row_id` | nullable, the row the place is in |
| `resources.seat_row_position` | 1-based position in the row: natural order of `ref` (fallback `label`, then id) — the order `FulfilResourceClaims` already uses; drives the move mapping (§7.3) and is shown in the editor |

Written only by `SavePlan`'s projection (`Plans\SeatRowProjector`, the
`StationProjector` shape). `PublishPlan`/`UnpublishPlan` need nothing: a row
is offered only while its plan is published, read through the join.
`PlanSaved.changedPlaceIds` includes places whose row or position changed.

### 4.3 Invariants, warnings, conflicts

- `PlanInvariants` (and `invariants.ts`): every `seatRowId` names an entry of
  `seatRows`; a row has at least two places; labels unique per plan ignoring
  case; only `place` elements carry `seatRowId`.
- `PlanWarnings` (non-blocking): `row_mixed_categories`,
  `row_groups_only_occupied` (singles already seated there stay).
- `PlanConflicts`: changing a **booked row** (one a row claim holds, §6) —
  a place added or removed, the row deleted, a place deleted, blocked or
  recategorised — is `row_booked` **without a `release` resolution**: "move
  the row ticket first" (§7.3). Label and groups-only changes never conflict.
- Blocking a place of an *empty* row keeps today's path (`PlaceSupplyChanged`)
  and rules the row out; a row claim's seats are its registration's (§5.3).

### 4.4 Editor

- Selecting places and pressing **Form row** (toolbar button; `R` while places
  are selected — free in `usePlanShortcuts`) creates a `SeatRowData` with the
  next free label ("Reihe N", editable) and sets `seatRowId` on the
  selection, moving any of them out of a previous row. **Dissolve row** clears
  it. A place's inspector names its row and position; a row's inspector (via
  "Select row") edits label and groups-only and lists the places in position
  order.
- The scene outlines a row around its members with the label upright at its
  top-left (D-RES-02) and a text tag "Nur Gruppen"; `PlanEditorData` gives
  each row's state (empty, held, booked, by whom) from the projection.

`resource_claims` gains, in #610's migration and without behaviour yet,
`seat_row_id` (nullable), `row_seats_min`, `row_seats_max` (both null for a
single claim) and `group_name` (string 40, nullable), so #610's conflicts and #612
onwards share one schema.

## 5. Registration: the row grant and seat units (#611)

### 5.1 Grant

`GrantData` gains `rowSeatsMin: ?int` and `rowSeatsMax: ?int` on a `seating`
grant; both set make it a **row grant**. `toEventPayload()` adds trailing
`row_seats_min` / `row_seats_max` (null on every other grant; consumers that
predate them ignore unknown keys). The type editor's
`registration.type-editor.seating-fields` slot (Resources'
`SeatingGrantFields.vue`) gains a "Whole row" switch with the two numbers and
a sentence on what the buyer gets ("6 people, one row of 6 to 10 seats").

### 5.2 Guards (`GuardsSeatingGrants`, at create and update)

A row grant requires: `2 <= rowSeatsMin <= rowSeatsMax`; `rowSeatsMin >=` the
type's admissions (the sum of its admission grants — six people need six
seats); `seatingMode = pick` (holders pick, D-RES-12); grant `quantity` 1;
`max_quantity_per_registration` null (one row per registration — two rows
are two purchases); any settlement but `external` — `free`, `instant` (the
payer may choose bank transfer, the entrance or, with ADR-0091, an invoice)
or `invoice` — with or without approval (§6.5; a switch in the seating grant).
`GuardsTypeConfiguration` freezes the grant once the type has sold.

### 5.3 Quota units

- `registrations.quota_units` (nullable int; null means `quantity`, so every
  existing row keeps its meaning). `Registration::quotaUnits()` is the one
  reader; `ConsumesQuotas`/`ReleasesQuotas` and every release path
  (`CancelRegistration`, `RejectRegistration`, the cart-line listeners) use it.
- `SubmitRegistration` for a row type: create the registration, call
  `RowSeating::holdRow()` (§6.1) — `null` is the sold-out refusal, a
  `quantity` form error "No row for this ticket is free any more", nothing
  written — store `quota_units = seatCount`, continue as today, and consume
  `seatCount` units on **every quota of the type** last (#454). A quota that
  cannot take them refuses the same way; **a row type never waitlists**
  (`JoinWaitlist` refuses it; D-REG-12's queue promises one unit, not a row).
- `SeatUnitLedger` (§6.1), bound here: `adjust(brandId, registrationId,
  seatUnits, changeId)` locks the registration, sets `quota_units` and
  consumes or releases the difference on every quota of the type
  (`ConsumesQuotas`' conditional UPDATE); a growth no quota can take is
  `ok: false`, nothing written; idempotent per `changeId`
  (`registration_seat_unit_receipts`); a release emits `QuotaReleased`.
- `PlaceSupplyChanged` never fires for a row claim; capacity modes are
  untouched (seat categories are unit mode, a row is N unit bookings).

### 5.4 Capacity views count seats, attendance views count people (D-REG-28)

| View | Counts | Change |
|---|---|---|
| Quota consumed/remaining, the registration form's sold-out state | seats | the form also asks `RowSeating::fittingRows()` for a row type: none is sold out |
| `ticket-stats` block (sold, total, available, state) | seats | `SUM(COALESCE(quota_units, quantity))`; a row type with no fitting row reads `sold-out` |
| Seat occupancy (plan views, seats card) | seats | none — they count bookings |
| Check-in counts (Admission) | people | none — a row ticket's admissions are ordinary admissions |
| Console ticket figures (event desk, "Tickets of the next event") | both | a row type's line reads "1 row · 6 people · 10 seats"; the bar is seats |
| Public attendee count (ADR-0064 §2) | registrants | none (operator, 2026-10-22): a row ticket's buyer counts once, like any group purchase |

### 5.5 No partial cancel (D-REG-30)

`ReduceRegistrationQuantity` refuses a row registration
(`row_ticket_indivisible`; quantity one makes it impossible anyway, the guard
says why). Admission revokes a row ticket's admissions only all together
(cancellation). A Commerce refund of a row line is whole (quantity one); an
amount-only goodwill refund revokes nothing and stays possible.
`AmendRegistration` refuses a row registration in 0.35.0.

## 6. Checkout: holding a row (#612)

### 6.1 Contracts (Platform, `Platform\Seating\`)

- **`RowSeating`**, bound by Resources, default `NoRowSeating` (no rows,
  never a hold — fail closed):
  - `fittingRows(brandId, eventId, resourceTypeIds, minSeats, maxSeats): int`
    — read-only count of completely empty fitting rows.
  - `holdRow(RowHoldRequest): ?RowHoldResult` inside the caller's
    transaction (request: brand, event, registration, registrant,
    categories, min, max; result: claim, row, label, seat count, hold
    deadline). Null: none free, or the module is off for the brand.
- **`SeatUnitLedger`**, bound by Registration, default refuses (§5.3).

Scalars only (ADR-0004); the `CouponQuote` precedent — Registration already
reserves Commerce's codes inside its own transaction through Platform.

### 6.2 `HoldRowForRegistration` (Resources, `SystemOnly`)

In the caller's transaction:

1. Create the **row claim** now, before confirmation (the deferred-settlement
   path already creates claims early): registration, registrant, categories,
   `seating_mode = pick`, `row_seats_min/max`, `state = placed`. The unique
   `(registration_id, amendment_id)` makes the later `CreateSeatClaims` on
   `RegistrationConfirmed` a no-op; when no row is found the caller's
   refusal rolls the claim back with everything else.
2. Candidate rows, one query: rows of published plans of the event, not
   deleted, `seat_count` between min and max, no member blocked, every member
   in the categories, no member with an occupying booking overlapping the
   event window. **First fit, smallest fitting row first** (fewest seats
   wasted, fewest quota units spent), then plan, zone and the natural order
   of the label.
3. For the first candidate: `SELECT … FOR UPDATE SKIP LOCKED` on its
   `resource_seat_rows` row — a row another checkout is taking is skipped,
   never waited for — then re-check emptiness under the lock.
4. In a savepoint: `HoldResourceBooking` for every member in **ascending id
   order**, holder `registration`, `claim_id`, no `admission_id`,
   `hold_expires_at = now + resources.row_hold_minutes` (30; new optional
   `holdMinutes` argument, overriding the category's 0) — **no clock** when
   the type requires approval (`RowHoldRequest.awaitingApproval`, §6.5).
5. Set `claim.seat_row_id` and `claim.quantity = seat_count`; return the
   result. `ResourceBookingHeld` × N and `SeatClaimCreated` after commit.

### 6.3 The race

- **Row against row:** with `SKIP LOCKED` two checkouts never wait on or
  collide in one row; the second skips it, or sees it taken in its re-check.
- **Row against single:** a single pick does not lock rows. If it commits on a
  member between step 3 and 4, or races step 4, one of the N inserts fails
  with `23P01` (`ResourceUnavailableException`); the savepoint rolls back the
  partial row (an ordinary error — Laravel returns to the savepoint) and the
  loop tries the next candidate, at most five rows per submission, then
  answers null ("none free right now"). The exclusion constraint stays the
  only judge; the re-check in step 3 only saves work.
- **Deadlock / serialisation failure:** every multi-place writer inserts in
  ascending id order (`FulfilResourceClaims` adds the order), so a cycle needs
  a writer outside that rule (`ShiftEventBookings`). If `40P01`/`40001` comes
  anyway, Laravel rethrows it through every nesting level without returning
  to the savepoint and the transaction is aborted — **no statement may
  follow**. `holdRow()` does not catch it; the registration controller answers
  "The row could not be reserved — please try again" (no retry in place: the
  synchronous listeners already ran); `MoveRowClaim`, an outermost
  transaction, retries (`attempts: 3`). `ResourceBookingRefused` records it.
- **Lock order:** a seat row is only ever locked without waiting (`SKIP
  LOCKED` here and at confirmation, `NOWAIT` on a move), and quotas are
  locked last on every path (#454, and inside `SeatUnitLedger`), so neither
  contract adds a wait cycle.

### 6.4 Confirmation

`FulfilClaimsOnRegistrationConfirmed` (and the deferred-settlement listener,
ADR-0071 point 4) gains `ConfirmRowClaim` before `CreateSeatClaims`:

- all of the claim's bookings still `held` → `ConfirmResourceBooking` each
  (the clock is cleared); already confirmed (the deferred path came first) →
  nothing;
- any of them expired or released (a long hosted checkout outlived the
  clock) → release the rest, take **the same row again** if it is still
  empty, else the first fitting empty row (§6.2 steps 2–4, no clock); a
  different seat count goes through `SeatUnitLedger` with the claim id as
  `changeId`; a refusal or no row at all leaves the claim `unplaced`, the
  registration standing (paid or awaiting a transfer) and the case at the
  top of the organiser list with the `KonventixRowTicketWithoutRow` alert.

A free row type (`on_submit`) confirms inside the submission: the held
bookings are confirmed in the same transaction and never see the sweep.

### 6.5 Expiry and cancellation

- The cart's end comes first: `CartLineExpired`/`CartLineRemoved` →
  `CancelRegistration` → `RegistrationCancelled` → the ungated
  `ReleaseBookingsOnRegistrationCancelled` releases the held row and the
  claim; Registration releases `quota_units`.
- The clock is the backstop: `ExpireResourceHolds` expires a row claim's held
  bookings **together** (grouped by claim, one transaction per claim) and
  sets the claim back to `unplaced`; a confirmation after that takes a row
  again (§6.4). A slow hosted checkout can outlive the 30 minutes (§15, R1).
- **Bank transfer and payment at the entrance** (operator, 2026-10-22; the
  two ADR-0071 providers, `bank_transfer` and `on_site`): the deferral raises
  `RegistrationAwaitingDeferredSettlement`, whose Resources listener runs
  `ConfirmRowClaim` (§6.4) — the places are **confirmed**, no clock, kept
  from placement while the payment is open; the quota has counted since
  placement. The registration stays unconfirmed: no admissions, holders,
  picks, reminders or switch until the money is booked (`BookPayment`, at the
  door for `on_site`); the later `RegistrationConfirmed` adds nothing. **No
  new release logic:** an operator cancels the unpaid order by hand from the
  existing lists — `CancelOverdueBankTransferOrders` for an overdue
  transfer, `CancelUncollectedOnSiteOrders` after the event for the door —
  reason `cancelled_unpaid`; Registration cancels the registration, the
  ungated release listener frees every place, Registration releases
  `quota_units`. The organiser's pending list (§8) points at both (R8).
- **Approval and invoice** (operator, 2026-10-22; D-REG-31): with `approval:
  required`, on an `invoice` type or with an invoice chosen at checkout
  (ADR-0091) the row is held **without a clock** from placement, counted in
  the quota; approval or confirmation keeps it (§6.4). Rejection, withdrawal,
  the cart-line expiry of a type that settles at submission, and an
  organiser cancelling the registration (or the unpaid order of one not yet
  confirmed) release every place and `quota_units`. Pending ones appear in
  the pending list (§8).

### 6.6 The race probe

`resources:probe-seat-race --row=<seatRowId> --workers=N --singles=K` races
row takers against single picks on the row's places. It asserts **exactly one
row winner with all places and no single winner, or no row winner**; no place
booked twice; no partial row; claims matching bookings. `SeatRaceProbeTest`
runs four plus two in CI.

## 7. Seats inside the row (#613)

### 7.1 A holder picks (`AssignPlaceToAdmission` on a row claim)

- **Who:** in `registrant` mode only the ticket's **holder** (the buyer only
  for a ticket they hold; an unassigned ticket is handed out first,
  D-RES-12); `operator` mode as today.
- **Where:** `EligiblePlaces::forClaim()` keeps a row claim to its row; a
  seat is free for the holder while the claim holds it **unbound**; a swap
  is the organiser's (§7.4). Single claims lose every place of a groups-only
  or booked row.
- **How:** the existing rebind branch is the pick. **Moving** first re-holds
  the old place unbound (release, hold without `admission_id`, one
  transaction) — `releaseOwnBooking()` becomes "unbind"; **giving up**
  (DELETE) is the same. The row never has a free place, and the cap (the row's
  seat count) is never reached by a pick.

### 7.2 Paths that must not unseat a row

| Path | Row claim behaviour |
|---|---|
| `AssignPlacesToRegistration` (re-pick, CLI `resources:assign-place`) | refused: "a row ticket is moved, not re-picked" |
| `TransferResourceBooking` (console reseat) | only to another unbound place of the same row (a rebind); outside the row refused |
| `ReleaseSeatForOperator` | unbinds (the place stays the row's) |
| `PlaceClaimForOperator` | seats a holder in the row (operator mode of §7.1) |
| `ReduceSeatClaim` | refused (never reached: quantity one) |
| plan conflicts | refused without `release` (§4.3) |
| `RegistrationCancelled/Rejected`, `AdmissionRevoked` | unchanged release paths; a revoked admission's seat is unbound, not freed, while the claim stands |

### 7.3 Switching and moving the row (`MoveRowClaim`)

`handle(ResourceClaim $claim, SeatRow $target, string $actorType, ?string
$actorUserId)`, an outermost transaction with `attempts: 3`:

1. Lock the target row `FOR UPDATE NOWAIT` (busy → "this row is being booked
   right now"), then the claim.
2. Target rules. **Buyer** (`registrant`, the claim's registrant, after
   confirmation and until the event starts): completely empty, fitting the
   claim's size range and categories, groups-only or not. **Organiser**
   (`operator`, `book-on-behalf`): completely empty, the claim's categories
   (its quota is the category's), at least as many seats as the claim has
   admissions — the size range may be left.
3. Release every old booking (`row_moved`) first — the one-place-per-admission
   index would refuse a holder's new seat while the old one still occupies.
4. Hold and confirm every target place in ascending id order (all-or-nothing,
   §6.3; a lost race rolls the release back too): the place at position *p*
   bound to the admission bound at position *p* of the old row, the rest
   unbound. `claim.seat_row_id` and `quantity` follow the target.
5. `SeatUnitLedger::adjust(…, seatCount, changeId = move id)`; `ok: false`
   throws and rolls back the whole move ("the quota has no seats left for a
   larger row").
6. After commit: the holders whose position does not exist in the target are
   unpicked and get `resources.row-seat-unpicked` (§8); an organiser's move
   sets `operator_changed_at`, which "Meine Registrierung" already shows;
   `RowClaimMoved` (internal, metrics).

### 7.4 Organiser screens

The seat assignment page (`admin/events/{event}/seating/unplaced`) gains a
**Row tickets** tab (`RowTicketsPanel.vue`, `RowClaimsAdminQuery`,
`view-resources`; actions `book-on-behalf`): per row claim the row, group
name, buyer, "6 people · 10 seats", picks, a pending transfer or hold, and
its tickets (holder or "not handed out", seat or "—"). Actions: pick or change
a holder's seat (the embedded plan, D-RES-04, `PlaceClaimDialog` in row mode),
**swap two holders** (`SwapRowSeats`, crosswise in one transaction), **move
the row** (eligible empty rows highlighted, then `MoveRowClaim`), edit or
clear the group name (§9.4).

The buyer's side: "Meine Registrierung" (`SeatSummarySlot`) shows the row card
— label, seats, people, the group name field, "Change row" (the picker in row
mode: only empty fitting rows are choosable, each a single tap target with
its label and seat count in words, the list view as keyboard path) and one
line per ticket. The per-ticket picker opens on the row.

## 8. Getting everyone seated (#614)

Resources sends the mails (ADR-0048 point 3: the claims, bindings and
`resource_admissions` are its facts; its first `registerMessageTemplates()`);
Messaging delivers.

- **`resources.row-seat-reminder`**: `resources:remind-row-seats` every
  quarter hour (the `commerce:remind-pickups` shape), due at **09:00 event
  time 7 days and 1 day before the start** (`resource_event_windows`,
  ADR-0027), never after it. Per row claim of a confirmed registration: each
  **holder without a seat** (`resource_admissions` without a bound occupying
  booking; "pick your seat in Reihe 3", picker link) and the **buyer** while a
  ticket has **no holder**; one mail for somebody who is both. Once per claim,
  person and stage (`resource_row_reminders`, unique, written under the
  claim's lock before queueing, given back when the send threw);
  transactional, no topic.
- **`resources.row-seat-unpicked`**: after a move (§7.3) to each holder left
  without a counterpart.
- **No auto-assign, no blocked check-in** (D-RES-13): an unpicked holder walks
  in; the desk shows the row (§9.3).
- **The pending list** (`PendingRowTicketsPanel.vue`, a third tab,
  `PendingRowTicketsQuery`, `view-resources`): every row claim whose
  registration awaits **approval**, an unpaid **transfer** or **invoice**
  (due day, overdue flagged) or **payment at the entrance** — row, seats, group,
  buyer, since — linking to the registration (with
  `registration.view-registrations`), to `admin.orders.overdue-bank-transfers`
  or to the event's `admin.events.pos.uncollected`. Cancelling stays the
  existing hand action there. Fed by a small projection on the claim
  (`awaiting`, `awaiting_since`, `settlement_due_on`) from `holdRow()`'s
  `awaitingApproval`, `RegistrationApproved`, `RegistrationConfirmed` and
  `RegistrationAwaitingDeferredSettlement`, which gains a trailing `dueOn`
  (Registration passes Commerce's `OrderSettlementDeferred.dueOn` through and
  keeps it beside `settlement_deferred_via` for a later approval).
- **The organiser list** (`UnpickedRowHoldersPanel.vue` on the same page, its
  own tab beside #613's, `UnpickedRowHoldersQuery`, `view-resources`): one line
  per admission of a row ticket without a seat — row, group, holder or "not
  handed out", buyer, last reminder sent — filterable by row; the existing
  attention item (`resources.unplaced.{event}`) adds their count and warns
  within seven days of the start.

## 9. Display (#615)

### 9.1 Public seat plan (D-RES-07, ADR-0089)

- A place a row claim holds (held or confirmed) reads **`blocked`** in
  `PublicSeatplanOccupancyData.places` — drawn and counted as "not available"
  like an operator block.
- The occupancy gains `rowBlocks: list<PublicRowBlockData { placeIds,
  groupName: ?string }>` — which places one row ticket blocks. **The group
  name follows the event's seat-names switch** (F2c, operator 2026-10-22):
  with `seat_names_public` off it is null and not even read; with it on it is
  the name once the places are confirmed. No row label (the whitelist stays
  closed), no claim, registration or user id.
- **Hover** (the block's tooltip and the list's text): switch off — "Blocked
  by row ticket" and nothing else; switch on — " · Clan XY" when a group name
  is set, then " · @handle" when that seat is **picked** by a holder the
  existing ADR-0089 names map names (consent, confirmed, a handle). An
  unpicked seat of a row names **nobody**: `PublicSeatNames` skips a row
  claim's unbound bookings (ADR-0089 §2's "else the registrant" is narrowed by
  ADR-0090).
- Built in the same cached entry as the occupancy and the names, under the
  same TTL; a group-name change bumps `seating:{event}` after commit, and the
  switch already bumps it (`ProjectEventWindow`).

### 9.2 Console and picker

- `PlanOccupancyPlaceData` gains `seatRow: ?{ id, label, groupName, claimId,
  picked }`; the plan view draws the row blocked and outlined, hover "Reihe 3 ·
  Row ticket · Clan XY · Anna Beispiel" (display name, ADR-0065 §1) or "· seat
  not picked". `PlanConsoleReader::occupancy()` and `SeatLocationReader` treat
  an unbound row booking as the row's, never the registrant's.
- Singles' picker: a booked row `unavailable` "Reserved for a row ticket", an
  empty groups-only row "Reserved for groups"; the holder's picker: their row,
  unbound places `free`. `MySeatplanData` gains `rowPlaceIds` (the buyer's
  row, outlined); `placeIds` stays the viewer's own seats.

### 9.3 Ticket and check-in (Admission)

The booking events gain trailing `seatRowId`/`seatRowLabel`;
`admission_seats` and `admission_registration_seats` store them (backfill
`resources:replay-seats`). `Support\SeatWording`: "Reihe 3, Platz 4", or
"Reihe 3 — Platz noch nicht gewählt" for a ticket whose registration's
unbound seats are one row, on the ticket page, PDF, attendee list and console
check-in; `SeatLocatorPanel` says the same and rings the row. The door PWA
shows no seat, as today.

### 9.4 The group name

- `resource_claims.group_name`: plain text, trimmed, 1..40 characters, no
  control characters or line breaks; written only by `SetRowGroupName`
  (buyer = the claim's registrant, until the event window starts; organiser
  with `book-on-behalf`, any time, edit or clear). The field says the name is
  public on the seat plan.
- **No word filter** (operator, 2026-10-22; the chat has none either): the
  length limit and organiser moderation are the control — an organiser edits
  or clears any group name from the Row tickets tab. A filter shared by chat
  and group names is a later follow-up (§16).
- Shown on the public plan under the event's switch (§9.1), always in the
  console and on "Meine Registrierung"; not on tickets. GDPR: the registrant's export lists it; erasure clears it
  and bumps the event's scope.

## 10. Events and contracts touched

| Item | Change |
|---|---|
| `PlanDocumentData`, `PlanElementData` | `seatRows`, `seatRowId` (additive, v1) |
| `ResourceBookingHeld/Confirmed/Released/Standing` | trailing `seatRowId`, `seatRowLabel`; reason `row_moved` |
| `RowClaimMoved` (new, internal); `RegistrationConfirmed/Amended` grants | metrics; trailing `row_seats_min`, `row_seats_max`; `RegistrationAwaitingDeferredSettlement` trailing `dueOn` |
| `Platform\Seating\RowSeating`, `Platform\Seating\SeatUnitLedger` | new; bound by Resources, by Registration |
| `PublicSeatplanOccupancyData`, `PlanOccupancyPlaceData`, `MySeatplanData`, `SeatSummaryData` | `rowBlocks` and row places `blocked`; row fields |
| Mail keys | `resources.row-seat-reminder`, `resources.row-seat-unpicked` |

## 11. Invariants

1. A place is in at most one row; a row has two places or more and a label
   unique in its plan.
2. A row claim holds every live place of its row or none.
3. Only a completely empty row (no occupying booking; no blocked, deleted or
   foreign-category member; published plan) is taken by a row claim.
4. With a row: `claim.quantity = row.seat_count = registration.quota_units`.
5. One place per admission; a row claim's admissions bind only its row's
   places; a row has no free place while its claim stands.
6. A single claim never books a place of a groups-only row.
7. Plan saves never thin a booked row.
8. No public answer names anybody on an unpicked row seat; the group name is
   public only under the event's switch.
9. Consume and release are symmetric: `quota_units` at submission, each
   adjustment by its difference, the cancellation by `quota_units`.

## 12. Observability (ADR-0059) and GDPR

`resource_row_holds_total{brand,outcome=held|confirmed|retaken|none_free|lost_race|deadlock|expired}`,
`resource_row_moves_total{brand,actor,outcome}`, gauge
`resource_row_holders_unpicked{brand}`, `resource_row_reminders_total{brand,stage,outcome}`;
panels on the Seating row of `konventix-sale`; alert
`KonventixRowTicketWithoutRow` (warning, a confirmed row claim without a row
for five minutes). GDPR: `group_name` exported and cleared,
`resource_row_reminders` exported and deleted for the subject;
`resource_seat_rows` holds no personal data.

## 13. Testing

Pest feature tests per slice and vitest for the client rules; each invariant of
§11 has a test that breaks it. Beyond those: a member taken inside the
savepoint, the `SKIP LOCKED` skip, the sweep per claim, a re-take or failure
at confirmation, a bank-transfer row kept and released by `cancelled_unpaid`,
the move mapping with a refused growth, the reminder stages, the public answer
with the switch off and on, the probe in CI (§6.6), `DryRunTest` and
`SeedDemoDataCommandTest` with a demo row ticket.

## 14. Slices

| Slice | Contents | Needs | Parallel with |
|---|---|---|---|
| #610 | rows in document, editor, projection, invariants, conflicts; claim columns; this design package | — | #611 |
| #611 | row grant, guards, `quota_units`, `SeatUnitLedger`, views in seats/people, no partial cancel | — | #610 |
| #612 | `RowSeating`, row hold at checkout, race handling, confirmation, expiry, probe, sold-out | #610, #611 | — |
| #613 | holder picks in the row, paths that must not unseat, `MoveRowClaim`, swap, organiser and buyer screens | #612 | #614, #615 |
| #614 | reminders, unpicked list, attention item | #612 | #613, #615 |
| #615 | public and console display, hover, group name, Admission seat wording | #612 | #613, #614 |

Slices #613 and #614 both add a tab to `Unplaced.vue`; each keeps its panel in its own
component so only the tab strip can conflict.

## 15. Interpretations and open risks

Where the decisions needed reading, the design chose; the operator confirms:

- **I1 Hold length** 30 minutes, configurable, though a cart lives 20 minutes
  from its last touch and 60 once checked out (R1).
- **I2 Which types** (answered: bank transfer, the entrance, approval and
  invoice are allowed); `external` stays out. One row per registration, no
  waitlist. The row hold has a clock only while an `instant` type without
  approval waits for its cart checkout.
- **I3/I4** First fit takes the smallest fitting row first; the buyer cannot
  pick for another holder (they hand the ticket out).
- **I5 Organiser move** keeps the categories, may leave the size range (down
  to the admissions); the buyer's switch may target a groups-only row, is open
  until the event starts and never changes the price.
- **I6 Quota** counts seats on every quota of the type, an event-wide one too.
- **I7 People** (answered: ADR-0064 unchanged): "demand overview" is read as
  the console's ticket figures (rows, people, seats).
- **I8/I9** answered: the group name follows the event's switch; no filter.
- **I10–I12** Reminders cover row tickets only; "at check-in" is the console
  desk; no partial cancel means per admission (goodwill refunds stay, row
  amendments are refused); position is the natural ref order in the row.

Open risks:

- **R1 Paid without a row:** a payment after the hold ran out, with every
  fitting row taken meanwhile, leaves a confirmed row ticket without a row —
  alert, top of the organiser list, the organiser moves or refunds. A hold of
  the checkout grace (70 minutes) removes most of it and parks rows longer.
- **R2 Groups-only versus singles' quota:** the shared quota counts
  groups-only seats singles cannot pick, so singles can sell past their
  pickable seats while those rows stay empty. Mitigation without new
  machinery: a second quota on the single types sized to the open seats
  (D-REG-12's all-or-nothing applies).
- **R3/R4** A deadlock at submission costs the buyer a retry; a row rename
  reaches projected tickets only via `resources:replay-seats`.
- **R5 Rush load:** one candidate query per submission (indexes
  `resources (seat_row_id)`, `resource_bookings (resource_id, state)`).
- **R6 Stale display** (ticket-stats 30 s, map 3 s): the submission decides.
- **R7 Two contracts in one transaction** (Registration → Resources at
  submission, Resources → Registration on a move): the lock order of §6.3 is
  the guard, pinned by a test.
- **R8 Pending rows:** an unpaid transfer or door payment and a pending
  application block a whole row without a clock, and nothing cancels them
  automatically (operator, 2026-10-22: always by hand). Mitigation: the
  pending list (§8) shows every such row with its due day and links to the
  existing cancellation lists.

## 16. Out of scope

Auto-assigning seats, blocking check-in, seats in the door PWA, rows across
plans, several rows per registration, row tickets with `external`
settlement, automatic cancellation of unpaid deferrals, a row waitlist, prices by row size, copying rows between events,
reminders for single tickets, the row label on the public plan, self-service
swaps, amendments of a row registration, a word filter (a shared one for chat
and group names is a later follow-up).

## 17. Amendments

Deviations found during implementation are appended here with a date and the
slice; the body above is never edited.

### 2026-10-22, #610 (rows in the plan)

- **A booked row is one a claim names that is not `released`** (§4.3): an
  `unplaced` claim, such as a hold that ran out, still guards its row because
  §6.4 lets it take the same row again. Reading the claim rather than its
  bookings also makes a row booked the moment the claim exists.
- **`row_booked` is one conflict per row**, not per place: `placeId` is the
  first place the save touches (so the editor can reveal it), `PlanConflictData`
  gains `rowId` and `rowLabel`, and the places of a booked row get no conflict
  of their own. `guardConflicts()` refuses it whatever resolutions arrive.
- **`PlanEditorData::$rowStates`** (§4.4) is a map by row id; a row no claim
  holds is absent, which the editor reads as empty. `held` means a booking of
  the claim is still on its clock.
- **The public plan answer drops the `seatRows` and `seatRowId` keys** instead
  of printing them empty (§4.1 says the answer stays closed).
- **`SavePlan` locks the rows it touches** (`FOR UPDATE`, id order) before it
  re-detects conflicts, so the checkout's `SKIP LOCKED` (§6.3) and a save
  changing the same row see each other.
- **The editor drops a row whose last place left it** (deleted, regenerated
  away, moved to another row) — an empty row has nothing to select. A row with
  one place stays and the invariant names it.
- **No demo row**: the demo plan is an empty "awaiting layout" hall with a pickup
  station; it gets places and a row together with the demo row ticket (§13).

### 2026-10-22, #611 (the row grant and seat units)

- **A row grant also needs an admission grant** (§5.2): "N admissions" with N
  zero seats nobody, so the guard refuses it on `grants`; row bounds on a grant
  that is not `seating` are refused on that grant's `rowSeatsMin`, and an
  amendment never adds a row grant. Every row refusal is collected at once and
  keyed to its field (`grants.N.rowSeatsMin|rowSeatsMax|seatingMode|quantity`,
  `maxQuantityPerRegistration`, `settlement`).
- **`SubmitRegistration` already consumes `quotaUnits()`** (§5.3): #612 only
  sets `quota_units` from the held row before the consumption that is last in
  the transaction.
- **`SeatUnitLedger` answers `SeatUnitAdjustment`** (`ok`, units before and
  after, `refusal`, `replayed`). Refusals: `unavailable` (the default),
  `unknown_registration` (also another brand's), `not_holding` (cancelled or
  rejected), `invalid_units` (below one), `quota_exhausted`. A shrink releases
  **one unit per `QuotaReleased`**, as `ReduceRegistrationQuantity` does, so
  each freed seat makes one waitlist offer to the single tickets on the quota.
  The receipt is read under the registration's row lock.
- **The waitlist refusal is the `quantity` form error** "No row for this ticket
  is free any more" (`JoinWaitlist`), so the form's sold-out fallback lands back
  on the form instead of on a queue.
- **People in the console are the type's admissions per row** (Registration's
  own grant, the count Admission materialises); the sales curve keeps counting
  tickets, not seats.
- **The settlement rule is judged as stored** (rebased onto #616, ADR-0091):
  `guardRowGrant()` reads `storedSettlement()`, the settlement the type's list
  of payment methods derives. Only `external` is refused; a paid row type may
  allow any list — exactly `[invoice]` stores `invoice`, every other list
  (invoice among others included) stores `instant` — and its list and default
  stay editable after sales like any type's.

### 2026-10-22, #612 (the checkout's row hold)

- **Emptiness is the bookings'** (§6.2 step 2): a candidate row is ruled out
  by an occupying booking, a blocked, unpublished or foreign-category place —
  not by a claim that names it. A row whose clock ran out is free for the next
  buyer at once, while the expired claim keeps naming it for §6.4's "the same
  row if it is still empty" (and for #610's booked-row conflicts).
- **One locking query** (§6.2 steps 2–3): the first candidate is read with
  `FOR UPDATE OF resource_seat_rows SKIP LOCKED LIMIT 1` instead of a list
  read first and locked second; the re-check under the lock is a second
  statement (`FittingSeatRows::emptyMembers()`). The zone in the order is the
  smallest `zone_id` of the row's places.
- **The claim rolls back inside the Action** (§6.2 step 1): `holdRow()`
  creates the claim in a savepoint of its own and rolls it back itself when no
  row is found, so a null answer has written nothing whatever the caller does.
- **The clock** (§6.2 step 4, §15 I2): `RowHoldRequest` carries `clocked`
  besides `awaitingApproval`; Registration sets `clocked` for an `instant`
  type without approval only, so an invoice type holds without a clock from
  placement as §6.5 says. An invoice chosen at checkout (#619) is not seen
  here: such a row stays on the clock until #619's path confirms it.
- **Recording what a rollback hides** (§6.3, §12): `none_free`, `lost_race`
  and `deadlock` happen in transactions the caller rolls back as often as it
  commits them. They are dispatched through Platform's new
  `Authorization\AfterSettlement`, which delivers once the outermost
  transaction has ended either way — after the rollback of an aborted one, so
  the metrics listener never queries inside it. A lost race also records
  `ResourceBookingRefused` (`unavailable`), a deadlock `ResourceBookingRefused`
  (`deadlock`).
- **The deadlock answer** is a `quantity` form error on the registration form
  ("The row could not be reserved — please try again"), the field the row
  ticket's other refusals use; a row type has no quantity input, so the form
  shows a `quantity` error at its top. The controller catches it for row types
  only.
- **A quota refusal is sold out** (§5.3): besides the final consumption's
  refusal, `guardQuantity()` refuses a row type before any row is locked when
  a quota has less left than the grant's smallest row.
- **The case without a row** (§6.4): `resource_claims.confirmed_at` marks a
  row claim the confirmation or the deferral reached; with no row it is what
  the new gauge `resource_row_claims_without_row{brand}` counts and
  `KonventixRowTicketWithoutRow` (§12) fires on, and `UnplacedClaimsQuery`
  lists it first. The released remainder of an expired hold carries the
  reason `row_retaken`. A confirmation that finds no claim at all (an import)
  creates the row claim and takes a row; `CreateSeatClaims` never makes a
  plain claim from a row grant.
- **The probe** (§6.6) gives every child the same start instant plus up to
  80 ms of jitter: a single pick is less work than a row hold and otherwise
  won every run. Row takers run the checkout's hold narrowed to the probed row
  (`HoldRowForRegistration`'s `$onlySeatRowId`, never a buyer's input) in a
  transaction of their own that stays open 100 ms; the probe refuses a row
  that is not empty.
- **The demo row** (§13, #610's amendment): the LAN plan gets "Reihe 1", eight
  places of the `Seat` category, groups only, and the "Clan row" type (four
  people, six to eight seats, free) takes it at its demo checkout. The
  booking events' trailing `seatRowId`/`seatRowLabel` (§10) are left to #615,
  which displays them.

### 2026-10-22, #615 (how a booked row is displayed)

- **A row place is blocked whether held or confirmed, and the group name waits
  for the confirmation** (§9.1): the public `places` read `blocked` the moment
  the row is held, but `groupName` is shown only once the claim's places are
  confirmed (`PublicSeatNames::groupNamesOf()`), because a hold is provisional
  exactly as it is for a handle. `rowBlocks` is one block per claim, with its
  place ids and the blocks sorted, so the cached body (and its ETag) does not
  depend on the database's row order.
- **No fallback to the registrant on a row claim — in the console too** (§9.1,
  §9.2): the occupant of a row ticket's place is the holder of the **bound
  ticket**; an unbound place and one bound to a ticket nobody holds name
  nobody, publicly and in the console (`PlanConsoleReader::occupancy()`,
  `SeatLocationReader::ofUsers()` and `PublicSeatNames::forPlaces()` share the
  rule). §9.2 only said the unbound one is "the row's"; a seat bound to an
  unheld ticket (the holder was unassigned after picking) would have named the
  buyer, who is not sitting there.
- **The picker's reasons are `PlaceState`s** (§9.2): `row-reserved` and
  `groups-reserved`, produced only by the availability map, instead of a second
  map of reasons beside the states — every consumer of the map (poll, scene,
  list, `reconcileSelection`) already treats an unknown state as "not
  pickable". A row ticket's own claim sees an empty groups-only row as free; a
  seat a single already holds in a row that became groups-only stays `booked`.
- **`MySeatplanData::$placeIds` excludes a row claim's unbound places** (§9.2):
  they are in `rowPlaceIds`, along with the bound ones. The buyer's `placeIds`
  still holds every seat bound to a ticket they manage, as for any group.
- **The console draws a row ticket's places `unavailable`** (§9.2: "blocked
  pattern") and outlines each booked row, with the group name written after the
  row's tags; the hover is a whole sentence (`SeatPlanScene`'s new `titles`
  prop). `PlanOccupancyPlaceData::$seatRow` carries `canEditGroupName`
  (`book-on-behalf`), so the details panel can offer the organiser's field.
- **Where the group name is edited** (§7.4, §9.4): the buyer's field is its own
  slot component on `registration.mine.show` (`RowGroupNameSlot`, beside the
  seat summary — #613's row card does not have to carry it) and the organiser's
  is the plan view's details; the Row tickets tab (#613) is the organiser's
  list. Both write through `SetRowGroupName`.
- **What the name may not contain** (§9.4): "no control characters or line
  breaks" is read as the Unicode classes `Cc` (also tab), `Cf` (the
  bidirectional overrides and zero-width characters that let a name read as
  another), `Zl` and `Zp`, and a string that is not valid UTF-8. Length counts
  characters, not bytes. There is still no word filter.
- **The unpicked wording is "Reihe 3 – Platz noch nicht gewählt"** (§9.3) with
  a spaced en dash, the German dash; the design's em dash was the document's
  style. It applies only when **all** of a registration's unbound places are in
  one named row — a "+1 table" beside a row keeps the list of places (#103).
- **The desk rings the row for a holder who has not picked** (§9.3): the seat
  locator answers `LocatedSeatData::$row` (label and every place of the row);
  a seat the holder picked is rung alone, and the words carry the row.
- **The demo row ticket's clan is named "Demo Clan"** (§13), so the plan view,
  the buyer's page and — under the event's switch — the public plan have one to
  show.

### 2026-10-22, #614 (the reminders and the organiser's lists)

- **The clock needs the event's zone and its cancellation** (§8). `resource_event_windows`
  holds UTC instants only, so it gains `timezone` (from `EventCreated` and
  `EventRescheduled`) and `cancelled_at` (from `EventCancelled`); the migration
  copies both once from `events`, `event:replay-details --with-state` rebuilds
  them. A cancelled or archived event, and one without a zone, is not reminded
  about.
- **Of the two mornings already past, only the latest counts.** An outage that
  skipped the 7-day morning does not send both mails on the 1-day one. A stage is
  also skipped for a ticket that changed after its morning
  (`resource_admissions.updated_at`, the ticket handed out or issued then): it is
  not mailed within the quarter hour of being handed over, the next stage reaches
  it. The text names the date, not "in a week", so it reads the same at both
  stages.
- **"Without a seat" is one definition** (`Support\UnseatedTickets`): a live ticket
  that no occupying booking is bound to. The buyer's "not handed out" counts the
  unseated tickets that have no holder (a seated ticket whose holder was removed
  needs nobody to pick), so the reminders and the organiser's list agree. A claim
  without a row (`unplaced`) is the unplaced list's case, not this one.
- **Receipts are written and committed before the mail is queued**, not held open
  across the send; the correlation key is per claim and stage
  (`row-seat-reminder:{claim}:{stage}`, the delivery log's column holds 64
  characters), the person being the log row's own recipient. A database error
  inside `SendMessage` is no "refusal" (a `PDOException` is a `RuntimeException`):
  it propagates, the receipt is handed back.
- **The pending list's projection** (`awaiting`, `awaiting_since`,
  `settlement_due_on` on the claim) is written by `HoldRowForRegistration`
  (`approval` for an application; `invoice` for a hold with neither clock nor
  approval, which a free type clears again in the same transaction) and carried on
  by `ProjectRowClaimAwaiting` from `RegistrationApproved`,
  `RegistrationAwaitingDeferredSettlement` and `RegistrationConfirmed`.
  Registration keeps the bank transfer's day beside `settlement_deferred_via`
  (`registrations.settlement_deferred_due_on`, replaced by a new start, cleared on
  cancellation) and `RegistrationAwaitingDeferredSettlement` gains the trailing
  `dueOn`. Limits: the deferral is announced once, so a payer who switches
  provider later leaves the projection on the first; an approved registration
  with its online payment still to come is not listed (the order sweeps end it by
  themselves), nor an approved invoice type waiting for its payment.
- **The links** go to the pages that host Commerce's lists, not to their JSON
  endpoints: `admin.orders.index` with `view=awaiting-settlement&provider=bank_transfer&event=…`
  (the "Cancel all overdue bank transfers" button, `commerce.view-orders`) and
  `admin.events.pos.index` (the uncollected dialog, `commerce.book-manual-payment`),
  each offered only to a viewer who may open it.
- **The lists are page props**, not endpoints of their own: `unpickedRowHolders` and
  `pendingRowTickets` on the seat assignment page, so the tabs carry their counts
  before they are opened. Overdue is computed on the brand's own calendar.
- **The attention line counts the tickets without a seat and the overdue
  transfers** with the claims (`resources.unplaced.{event}`, the label is unchanged:
  the item is the page's "to be seated" count); an application, a transfer not yet
  due and a door payment are the pending tab's and not counted.
- **Three gauges beside `resource_row_holders_unpicked`**: `resource_row_tickets_pending{reason}`
  and `resource_row_tickets_overdue`, because the pending list (R8) is operational
  state with no clock behind it.
- **`resources.row-seat-unpicked` is registered here** with its payload
  (`RowSeatUnpickedMailData`) and sent by #613's `MoveRowClaim` through
  `RowSeatMails::sendUnpicked()`.

### 2026-10-22, #613 (seats inside the row, moves, the organiser's screens)

- **Unbinding is an Action of its own** (§7.1): `UnbindRowSeat` releases a
  ticket's booking and holds the same place for the same claim without a
  ticket, same interval, confirmed if the old one was — `admission_id` stays
  written by `HoldResourceBooking` alone. It locks the claim, then the
  booking, so the revocation listener can dispatch it as well as the seat
  Actions calling it inside their own transaction.
- **The buyer's "after confirmation" is "the tickets exist"** (§7.3 step 2):
  Resources knows no registration status, and a deferred settlement confirms
  the row (`confirmed_at`) without any ticket (§6.5). So the buyer's switch
  needs at least one live `resource_admissions` row of the registration; the
  organiser's floor is the number of those tickets, or the type's
  `row_seats_min` while none exist yet (it is never below the type's people,
  #611's guard). The organiser has no upper bound.
- **A row still on its checkout clock is not moved** (§7.3): nobody has
  confirmed it, and a move would have to decide whether the new places carry
  the clock. Approval and invoice rows (held without a clock) move and stay
  held; confirmed rows move confirmed.
- **The quota is asked only when the size changes** (§7.3 step 5), or when
  the claim held no row (its units are then not known); the change id is a
  fresh ULID per move. The ledger is called after the claim is written, last
  in the transaction, so its quota locks stay last.
- **"Booked" for singles is #610's definition** (§7.1): a single claim loses
  the places of a row that a non-released row claim names — an expired one
  too — and of a groups-only row, in `EligiblePlaces` and in the picker's
  availability (#615's `row-reserved` / `groups-reserved`; the free places of
  an expired claim's row read `row-reserved` through the shared map's entry
  6). A row ticket still finds such a row empty by
  its bookings (#612's amendment).
- **The Row tickets tab's status** (§7.4) is the bookings' and the tickets'
  (`held` with the clock, `seated`, `without_row`), refined by #614's
  `awaiting` projection into approval, invoice, transfer (with `dueOn` and
  `overdue` on the brand's calendar, as the pending list computes them) and
  the entrance; a claim the projection does not name falls back to
  `awaiting_confirmation` / `awaiting_payment`. Each card carries #615's group
  name field, writing through its organiser endpoint (`SetRowGroupName`).
- **The organiser's pick and swap** (§7.4): "Change seats" is
  `PlaceClaimDialog` in row mode — one row per ticket, the row's places, no
  extra seats, a ticket without a pick starting empty — and the server's row
  path unbinds every moving or cleared ticket before it seats them again, so a
  trade needs no `SwapRowSeats`; the swap dialog is the direct way. The Row
  tickets tab carries its own embedded plan (surface `row-tickets`): a tap on
  a place of a row ticket's row opens that dialog with the place on the first
  ticket without a seat; the "Without a seat" tab's plan leaves row tickets
  out of its "Give this place to".
- **The buyer's picker in row mode is a page of its own** (§7.4):
  `seating/RowSwitch`, rendered by the picker's own route for a row ticket
  (`SeatPickController::show()`), so "Meine Registrierung" keeps one link. The
  rows on offer are a radio group (the keyboard path); the plan shows them
  outlined and a tap on one of their seats chooses the row.
- **The mail** `resources.row-seat-unpicked` is #614's template; a listener
  on `RowClaimMoved` sends it after the commit through
  `RowSeatMails::sendUnpicked()`. The Row tickets tab is one more tab in
  #614's `SeatAssignmentTabs` strip.
