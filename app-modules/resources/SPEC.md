# Resources — Specification

> Stable document. Describes what this module *is*. Task tracking lives in
> `TODO.md`. Seating (plans, places, seat claims, the picker) was merged
> into this document from `docs/superpowers/specs/2026-09-10-seating-design.md`;
> ADR-0060 records why it lives here.

## Purpose

Resources owns everything an event has a limited amount of and that somebody can
hold for a period of time: seats, rooms, booth space, loanable devices. It
generalizes LanCore's Seating domain, and the generalization is the point — a
seat is **one resource type with a time dimension**, not a special case with a
booking layer bolted on. Every resource type goes through the same entity, the
same availability model, and the same booking state machine. A booking always
occupies an interval, even when that interval is "the whole event", which is
how LanCore's implicit seat model reappears here without its assumptions.

Domain language (ADR-0060): a **Place** is a unit-mode `Resource` projected from
a plan; a **Kategorie** (category) is a `ResourceType`; a seat booking is a
`ResourceBooking`; a registrant's entitlement to pick is a `ResourceClaim`.

## Owns

- **ResourceType** (= Kategorie) — what kind of thing is bookable and the rules
  that apply: capacity mode (`unit` or `quantity`, ADR-0034), `hold_minutes`
  for clocked holds, and for seat categories the presentation the picker
  needs: `token` (a semantic colour token, never a hex), `symbol` (a lucide
  icon key, mandatory so state is never conveyed by colour alone), a
  description, a sort order and a default shape.
- **Resource** (= Place) — one bookable unit, belonging to an event and
  referencing a venue by ULID. A plan-placed resource carries `plan_id`,
  `ref` (unique per plan), the derived `zone_id`/`group_id`, `accessible`,
  `blocked` (operator lock), `neighbors` and soft deletion, and its
  `is_published` is derived from the plan on every save. Plan-less resources
  (booths, devices) keep the manual flag. `Resource::scopeBookable()`
  (published, not blocked) is the count an operator sizes a seat category's
  Registration quota against (#282). The ceiling itself is a Registration
  `Quota`, not a Resources concept — Resources has no quota of its own to
  enforce — but blocking a place or reserving it for the organisation
  *moves* that ceiling's ledger exactly as a sale would: `PlaceSupplyChanged`
  carries the category and how many places changed in which direction, and
  Registration consumes or releases the linked quota's unit from it.
  Unblocking or releasing already drains the waitlist through the existing
  `QuotaReleased` path, so a freed seat is offered to the queue with no
  further work here.
- **Plan and plan versions** — `resource_plans` holds one hall plan per
  event and name: dimensions in millimetres, optional raster background,
  display unit, snap step, a `version` incremented per save, `published_at`,
  and the plan **document** (`konventix.plan/v1`, `PlanDocumentData`) with
  zones, groups, places, fixtures, annotations, stations and seat rows. `resource_plan_versions`
  keeps one row per save (source `editor|import|copy`), pruned to the last
  50 per plan.
- **Geometry projection** — `SavePlan` projects every `place` element of the
  document into a `resources` row whose id equals the element id, recomputes
  the derived columns, soft-deletes removed places and detects conflicts
  with occupied places. The document is the only home of geometry; booking
  logic reads only the projection and never the document.
- **Station** (ADR-0086, D-RES-01) — a check-in desk, infopoint, tournament
  desk, coffee bar or pickup point drawn on the plan: a `station` element of
  the document (name = `label`, `stationType`, position, `active`, and its
  `rotation` as the **heading**: degrees clockwise from the top edge of the
  plan as drawn, 0 looking up, 90 right, 180 down, 270 left), at the root or
  in a zone, shaped as a point. `SavePlan` projects each one into
  `resource_stations` (id = element id; `brand_id`, `plan_id`, `event_id`,
  `name`, `type`, the *world* position `x_mm`/`y_mm`, the *world*
  `heading_degrees` in `[0, 360)`, `active`, `is_published` carried from the
  plan by `PublishPlan`/`UnpublishPlan`, soft deletion) through
  `Plans\StationProjector`, its only writer. A station is offered only while
  published, active and not deleted (`Station::scopeAvailable()`). Not a
  place: it is no row of `resources`, so no availability, occupancy, claim or
  booking ever sees it, and it names no person. `EventStationsQuery` lists an
  event's stations for the console; other modules build their own read model
  from `StationChanged`.
- **Plan view preset** (F3b, D-RES-03) — a named view of one plan the organiser
  saved ad hoc from the plan view: `resource_plan_views` (`brand_id`,
  `plan_id`, `name` of up to 80 characters, `quarter_turns` 0..3, `pan_x` /
  `pan_y` in whole plan millimetres, `zoom`, `station_id` of the station it was
  taken from, `created_by`). **Not part of the plan document**: the document,
  the projection and the export format never see one, a plan keeps its
  `version` when views are added, and `station_id` is a plain ULID so a view
  outlives a removed station (it only stops ringing it). Written only by
  `CreatePlanViewPreset`, `RenamePlanViewPreset` and `DeletePlanViewPreset`.
  The name is unique per plan, compared without regard to case, and a plan
  holds at most 50.
- **ResourceClaim** — the Resources-owned snapshot of a `seating` grant
  (decision log D-EVT-06): event, registration, `registrant_user_id`,
  amendment, the category ids the registrant may choose from, the seating
  mode (`pick|assign`), the maximum quantity and a state
  (`unplaced|placed|released`). An unplaced claim is a row, never a fake
  booking.
- **ResourceBooking** — a claim on a resource for a half-open interval by a
  holder referenced by ULID (`registration` or `operator`), plus its state:
  held, confirmed, released, cancelled, expired. Seat bookings carry
  `claim_id`, `amendment_id` and a `label` snapshot.
- **Three hold kinds** (ADR-0060 narrows the earlier "every hold has a
  deadline"; ADR-0090 adds the third): a *clocked* direct hold carries
  `hold_expires_at` and is released by `resources:expire-holds`; a
  registrant's seat booking is held and confirmed in one transaction and never
  has a clock; a row ticket's row is held at checkout — on the
  `resources.row_hold_minutes` clock (30) for an `instant` type without
  approval, without one for an approval or invoice type — until the payment or
  the deferral confirms it (#612), and the sweep expires a row claim's places
  together.
- **Conflict prevention** — two bookings never overlap on the same resource
  beyond its capacity. In unit mode the PostgreSQL exclusion constraint
  `resource_bookings_no_overlap` decides (ADR-0020); in quantity mode a
  locked, summed check inside the Action does (ADR-0034). A lost race is
  `ResourceUnavailableException` (23P01) or a deadlock (40P01), translated by
  the Action into a domain or validation error.
- **Claim fulfilment** — turning `resource_claim` grants into first-fit
  bookings (`n` unit bookings for quantity `n`, ordered by plan, zone, group,
  ref) and `seating` grants into claims, idempotently per
  `(registration_id, amendment_id)`; releasing all of it when the
  registration is cancelled or rejected.
- **Event window read model** — `resource_event_windows`, projected from
  Event's events with timezone-aware instants, name and slug, so whole-event
  bookings have an interval and the console can name events without reading
  Event's models. Since D-RES-07 it also holds whether the event may be
  *named* on a public page — `public_since` (has left `Draft`), `visibility`
  and `archived_at`, the projection of `Event::scopeListedPublicly()` that
  `ResourceEventWindow::scopeListedPublicly()` applies — kept from
  `EventAnnounced`, `EventPublished`, `EventArchived` and the visibility on
  `EventCreated`/`EventDetailsUpdated`. A window never told its visibility
  reads as not listed. And, since ADR-0089, whether the organizer lets people
  who opted in be *named* on the plan — `seat_names_public`, off by default,
  from `EventSeatNamesPolicyChanged`. And, since 0.35.1 (D-RES-15, ADR-0092),
  whether the event is **closed** for self-service seat changes —
  `concluded_at` (from `EventConcluded`), `archived_at` and `cancelled_at`;
  `ResourceEventWindow::isClosed()` is true when any of the three is set.
- **Seat people read model** (F2c, D-RES-08, ADR-0089) — who may be named on
  the public seat plan, without reading Identity (ADR-0004):
  `resource_seat_people`, keyed by the account's own ULID (accounts are
  operator-wide, so no `brand_id`), holding the handle (`username`), the
  person's opt-in (`shows_seat_publicly`) and a tombstone (`anonymized_at`)
  and nothing else of them — no display name, no e-mail. A row exists for
  every account Identity announced (#817; `identity:replay-profiles` fills
  older ones), `shows_seat_publicly` false for those who never agreed, and
  for a person who was erased. Written by `Listeners\ProjectSeatPerson` (from
  `UserProfileUpdated`) and, as a tombstone, by `Support\PublicSeatNames::
  forget()`; read by `Models\SeatPerson::handlesOfThoseSharing()` for the
  public occupancy, and by `SeatPerson::handlesOf()` for the attendees' view
  of an event that switched `seat_names_attendees` on (ADR-0089's amendment),
  which reaches only a signed-in viewer with a seat claim or ticket of the
  event, on their own "my seat" answer.
- **Competition read models** (F3d, D-RES-05) — who plays where, for the
  plan view's team and status overlays, without reading Competition's
  tables (ADR-0004): `resource_competitions` (one row per competition, the
  row's id **is** the competition's id: event, name, `CompetitionStatus`
  value) and `resource_competition_entrants` (one row per entry, id = the
  entry's id: competition, event, team id and name, `EntrantState` value and
  `member_user_ids`, the roster as a JSON list of account ULIDs). Written only
  by `Listeners\ProjectCompetition` and `Listeners\ProjectCompetitionEntrant`
  from Competition's contract events (see Consumes); read only by
  `Support\SeatCompetitionReader`. Each row carries `fact_at`, the instant of
  the last fact applied, so the events converge in any order (below).
- **The public seat plan** (D-RES-07) — the `public-seatplan` page-builder
  block Resources registers itself, the two public JSON answers it fetches
  and the signed-in viewer's own seats; see "The public seat plan block"
  below. Where the event and the person both agreed, the occupancy also
  carries the handle of the person on a place (ADR-0089).
- **Seat row** (D-RES-09, D-RES-11, ADR-0090, #610) — a row the organiser
  formed by hand from any places of the plan, independent of the layout
  `group`: an entry of the document's `seatRows` (`SeatRowData`: `id`, `label`
  of 1 to 40 characters, `groupsOnly`) whose members are the `place` elements
  that name it in `seatRowId` — one field, so a place is in at most one row and
  may also be in a group. `SavePlan` projects each row into
  `resource_seat_rows` (id = entry id; `brand_id`, `plan_id`, `event_id`,
  `label`, `groups_only`, `seat_count`, soft deletion; the label is unique per
  plan among live rows ignoring case) through `Plans\SeatRowProjector`, its
  only writer, and each member's `resources.seat_row_id` and 1-based
  `seat_row_position` — the natural order of its `ref` (text before the
  trailing digit run, the run as a number, then label and id; `A-2` before
  `A-10`) — in the place's own upsert. A row holds no personal data and names
  no person.
- **Row claims** (D-RES-10, D-REG-27, ADR-0090; built in #612, see "Row
  tickets" below) — the claim of a row ticket that books every place of one
  row: `row_seats_min`/`row_seats_max` (the grant's size range, set from the
  start — `ResourceClaim::scopeRowClaims()`), `seat_row_id` (the row it holds
  or last held), `quantity` = the row's seat count, `confirmed_at` (when the
  payment or the deferral reached it), `group_name` (40 characters, #615) and
  the projection of what the registration still waits for (#614): `awaiting`
  (`approval`, `bank_transfer`, `on_site`, `invoice`, or null), `awaiting_since`
  and the transfer's `settlement_due_on`.
  Created at checkout by `HoldRowForRegistration`, never by `CreateSeatClaims`.
  A row is **booked** when a claim that is not `released` names it
  (`Plans\RowBookings::heldRows()`, one definition for the conflicts, the
  warnings and the editor's row states).

## Does not own

| Nearby concept | Owned by |
|---|---|
| What was bought, by whom, and under which registration type — including the `resource_claim` and `seating` grants that entitle a booking or a pick | **Registration** (ADR-0005). Resources fulfils grants; it does not grant them. Registration status is never touched by Resources. |
| Prices, orders, invoices, refunds for a booked resource | **Commerce** (ADR-0006). Resources never prices anything and never emits money-shaped events. |
| A person's right to be on site, badge, check-in | **Admission**. A booking is not an access right. |
| The event and the venue as lifecycle entities | **Event**. Resources references `venue_id` and `event_id` as plain ULIDs. |
| Who works when and where | **Staffing**. |
| Game servers and match sessions | **GameOps** (ADR-0012). |
| Matches, brackets, tournament schedules that need a room | **Competition** |
| A brand's static pages, the page composer, the block registry and the page caches | **Platform**. The block that shows a seat plan on such a page is Resources' own (`public-seatplan`, D-RES-07): Platform keeps no list of other modules' blocks (ADR-0003). |
| Notifying a holder that a booking expired or a seat was released | **Messaging**. No mail is sent for a plan-conflict release in v1 (operator decision 2026-09-10). Since 0.35.0 (D-RES-13, #614) the row-ticket seat reminders (`resources.row-seat-reminder`) and the "your row moved" notice (`resources.row-seat-unpicked`, sent by #613's move) are Resources' own templates and triggers (ADR-0048 point 3), delivered by Messaging; see "Row tickets" below. |
| Which roles may book on someone else's behalf | **Platform** (per-brand role data, ADR-0013) |
| Raster backgrounds of a plan | **Platform** media library (`MediaPicker`); Resources stores a media id. |

## Public contract (events)

Events are the only way other modules may react to this one (ADR-0004).
Payloads carry ULIDs and scalars — never Eloquent models.

| Event | Emitted when | Payload |
|---|---|---|
| `ResourceBookingHeld` | A provisional hold is placed; nothing irreversible may react to it | `bookingId`, `resourceId`, `brandId`, `eventId`, `resourceTypeId`, `holderType`, `holderId`, `registrationId?`, `claimId?`, `label`, `ref`, `quantity`, `startsAt`, `endsAt`, `holdExpiresAt?`, `admissionId` (nullable, #292 §6.2 — the admission this place seats), `seatRowId` / `seatRowLabel` (nullable, trailing, #615 — the row of the plan the place is in and its label, so a ticket can say "Reihe 3, Platz 4" without reading this module) |
| `ResourceBookingConfirmed` | A hold becomes firm — **the event other modules act on** (a badge, a bill) | as above plus `confirmedAt`, without `holdExpiresAt`, `admissionId` (nullable, #292 §6.2 — the admission this place seats), `seatRowId` / `seatRowLabel` (nullable, trailing, #615) |
| `ResourceBookingReleased` | A booking gives its interval back | `bookingId`, `resourceId`, `brandId`, `eventId`, `resourceTypeId`, `holderType`, `holderId`, `registrationId?`, `claimId?`, `label`, `ref`, `reason`, `releasedAt`; reasons `registration_cancelled`, `registration_rejected`, `plan_conflict`, `repicked`, `operator_released`, `expired`, `admissionId` (nullable, #292 §6.2 — the admission this place seats), `seatRowId` / `seatRowLabel` (nullable, trailing, #615) |
| `PlanSaved` | A plan save committed | `planId`, `eventId`, `brandId`, `version`, `changedPlaceIds` |
| `PlanPublished` / `PlanUnpublished` | A plan reaches or leaves the picker | `planId`, `eventId`, `brandId` |
| `StationChanged` (ADR-0086) | A station appears in a saved plan, comes back, is renamed, retyped, switched on or off, leaves the document, or its plan is published or withdrawn — after the commit, once per station and change; a move or a turn announces nothing. Commerce's pickup point (D-COM-25) is a station with `type = pickup`, offered while `published && active && ! removed`; `resources:replay-stations` announces every live station again for a late consumer | `stationId`, `planId`, `eventId`, `brandId`, `name`, `type` (`checkin\|infopoint\|tournament_desk\|coffee_bar\|pickup`), `active`, `published`, `removed` |
| `SeatClaimCreated` | A confirmed registration with a `seating` grant may pick | `claimId`, `registrationId`, `eventId`, `brandId` |
| `SeatClaimPlaced` | The registrant's places are confirmed | `claimId`, `registrationId`, `eventId`, `brandId`, `placeIds` |
| `SeatClaimReleased` | The claim ended with its registration | `claimId`, `registrationId`, `eventId`, `brandId` |
| `PlaceSupplyChanged` | A category's bookable supply moves for a reason that is not a sale (design §12b, #282): a place blocked/unblocked, or reserved for or released from the organisation — emitted from `SavePlan`'s projection, `ReservePlaceForOperator` and `ReleaseOperatorReservation`, the only places that change these states. `PublishPlan`/`UnpublishPlan` deliberately do not emit it (§13, #282 correction): each snapshots the plan's current unblocked count, and the two snapshots need not match | `changeId`, `brandId`, `eventId`, `resourceTypeId`, `reason` (`blocked`\|`unblocked`\|`reserved`\|`released`), `direction` (`consumed`\|`released`), `places` |

Admission's SPEC once referred to `ResourceBookingCreated`; the settled name is
`ResourceBookingConfirmed` — a hold is provisional and must never reach a badge.

`ResourceBookingStanding` (the `resources:replay-seats` backfill, #103) carries
the confirmed booking's current values in the shape of
`ResourceBookingConfirmed`, `seatRowId` / `seatRowLabel` included. The label is
read from `resource_seat_rows` with its soft-deleted rows (`Support\PlaceSeatRow`):
a row dissolved after a booking still names the booking's history.

### Internal events (observability only)

Not part of the cross-module contract; other modules must not listen to them.

| Event | Emitted when | Payload |
|---|---|---|
| `ResourceBookingRefused` | `AssignPlacesToRegistration` lost the race for a place (23P01 or 40P01) and wrote nothing | `brandId`, `eventId`, `registrationId`, `reason` (`unavailable|deadlock`) |
| `PlanSaveRefused` | `SavePlan` refused before writing: stale version, invalid document, unresolved conflict | `planId`, `eventId`, `brandId`, `outcome` (`stale|invalid|conflict`) |
| `RowSeatReminderSent` (#614) | `RemindRowSeats` attempted a reminder for one person of one row claim | `brandId`, `claimId`, `stage` (`7d|1d`), `outcome` (`sent|refused|failed`) |
| `RowHoldRecorded` (#612) | What became of a row ticket's row at checkout, confirmation or expiry | `brandId`, `eventId`, `registrationId`, `outcome`, `claimId?`, `seatRowId?` |
| `RowClaimMoved` (#613) | A row ticket moved to another row (`moved`, after the commit) or a move was refused (`refused`, `busy`, `lost_race`, `quota_refused`, `deadlock`, once the attempt has ended) — the metric, and the mail to the holders it unpicked | `brandId`, `eventId`, `registrationId`, `claimId`, `actorType`, `outcome`, `fromSeatRowId?`, `toSeatRowId?`, `unpickedAdmissionIds` |

## Consumes

| Event | Owning module | Listener and behaviour |
|---|---|---|
| `RegistrationConfirmed` | Registration | `FulfilClaimsOnRegistrationConfirmed`, gated per brand: `resource_claim` grants become first-fit bookings, a row grant's row is confirmed or taken again (`ConfirmRowClaim`, #612), every other `seating` grant becomes one `unplaced` claim with `registrant_user_id` from the payload; idempotent on `(registration_id, amendment_id null)` |
| `RegistrationAwaitingDeferredSettlement` (ADR-0071 point 4) | Registration | `FulfilClaimsOnRegistrationAwaitingDeferredSettlement`, gated per brand: exactly what `RegistrationConfirmed` does — the one exception to "pick after confirmation"; a row ticket's held row is confirmed here and kept without a clock while the transfer or the door payment is open (#612). The later confirmation adds nothing (same idempotency key); release paths unchanged — an unpaid deferral ends only by an operator's `cancelled_unpaid` |
| `RegistrationAmended` | Registration | `FulfilClaimsOnRegistrationAmended`, the same keyed on `amendment_id` |
| `RegistrationCancelled` | Registration | `ReleaseBookingsOnRegistrationCancelled`, **ungated** (see Activation): every active booking of the registration released with `registration_cancelled`, claims → `released` |
| `RegistrationQuantityReduced` (D-REG-15) | Registration | `ReduceSeatClaimOnRegistrationQuantityReduced`, **ungated** for the same reason: `resource_claims.quantity` drops by the `seating` grants' own quantity (already multiplied by the removed units), and whatever the claim now occupies above that cap is released through `ReleaseResourceBooking` with reason `registration_quantity_reduced` — unattended bookings first, newest first inside each group, so a place bound to a ticket stays and the seats picked earliest are kept. Never the whole claim: the quantity is floored at one, because a reduction always leaves a unit standing and an entitlement of zero would leave the picker with nothing to offer. Idempotent per `resource_claim_reduction_receipts.(claim_id, reduction_id)` — a decrement is not a state a replay converges on |
| `RegistrationRejected` | Registration | `ReleaseBookingsOnRegistrationRejected`, ungated, reason `registration_rejected` |
| `EventCreated`, `EventRescheduled`, `EventDetailsUpdated` | Event | `ProjectEventWindow`, ungated: upsert of `resource_event_windows` by `(brand_id, event_id)` with timezone-aware instants (ADR-0027), name and slug, and on a reschedule moves the event's occupying bookings from the old to the new window (#28); `event:replay-details` backfills existing events. The visibility they carry is projected too (a payload without one leaves it alone) and bumps the event's `seating:{event}` cache scope |
| `EventCancelled` (#614) | Event | `ProjectEventWindow::handleCancelled`, ungated: `resource_event_windows.cancelled_at`, so a cancelled event is not reminded about — and, since 0.35.1, closed for self-service seat changes (D-RES-15). `EventCreated` and `EventRescheduled` also project the event's IANA `timezone` (the reminders are due at 09:00 in it); the migration copied both once from `events`, `event:replay-details --with-state` rebuilds them |
| `EventConcluded` (D-RES-15, ADR-0092, #622) | Event | `ProjectEventWindow::handleConcluded`, ungated: `resource_event_windows.concluded_at`, the instant the payload names; the first value stays, so a replay or a second delivery moves nothing. It only updates a window that exists (a window needs times, which only the schedule carries) and bumps no cache scope: nothing the public plan shows changes. With `archived_at` and `cancelled_at` it closes the event for buyers and holders (see "A closed event's seats are locked for self-service"). The migration copied the fact once from `events`; `event:replay-details --with-state` rebuilds it |
| `RegistrationApproved`, `RegistrationAwaitingDeferredSettlement`, `RegistrationConfirmed` (#614) | Registration | `ProjectRowClaimAwaiting`, ungated read-model upkeep after the fulfilment listeners, writing through `SetRowClaimAwaiting` as `resources:claim-fulfilment`: the claim's `awaiting`, `awaiting_since` and `settlement_due_on` — an application ends with its approval, an unpaid deferral is named (`bank_transfer` with the day `dueOn` carries, `on_site` without), the confirmation clears all. It only shows an open payment and releases nothing (ADR-0071 point 7) |
| `EventAnnounced`, `EventPublished`, `EventArchived` (D-RES-07) | Event | `ProjectEventWindow`, ungated: `public_since` (the first time the event left `Draft`; nothing clears it, because `UnpublishEvent` returns an event to `Announced`) and `archived_at` on the window, each bumping the event's `seating:{event}` cache scope after commit. A window the event has none for is left alone — only `EventCreated` makes one. `archived_at` also closes the event (D-RES-15): an event archived without this module ever hearing `EventConcluded` — which is what a replay of an archived event emits — is closed all the same |
| `EventSeatNamesPolicyChanged` (ADR-0089 §2) | Event | `ProjectEventWindow::handleSeatNamesPolicyChanged`, ungated: `resource_event_windows.seat_names_public` — the complete current value, so a replay converges; at creation and on every change; `event:replay-details` restates it. It only updates a window that exists, and bumps the event's `seating:{event}` cache scope after commit, which is how a switch turned off takes the names out of the cached occupancy on the next read |
| `UserProfileUpdated` (ADR-0089 §1) | Identity | `ProjectSeatPerson`, ungated: `resource_seat_people` — handle and `show_seat_publicly`. No row is created for a person who has not opted in; a tombstone is never revived. When what a plan would print changes (the person agrees, withdraws, or renames while agreeing) the `seating:{event}` scope of every event they hold a place in is bumped after commit (`PublicSeatNames::forgetEventsOf()`: found through `resource_admissions.holder_user_id` and `resource_claims.registrant_user_id`); a save that changes nothing visible bumps nothing. `identity:replay-profiles` restates it |
| `UserAnonymized` (ADR-0089 §4) | Identity | `ForgetAnonymizedSeatPerson`, ungated: `PublicSeatNames::forget()` — the same tombstone and bump the GDPR handler writes, so an anonymization that reaches Resources by event alone (or after the handler) removes the name too, and a later replay cannot bring it back |
| `AdmissionRevoked` | Admission | `ReleaseBookingOnAdmissionRevoked`, ungated like the other release listeners (#292 §6.5): releases the booking bound to the admission (`admission_revoked`) — for a row ticket's live claim it unbinds instead (`UnbindRowSeat`: the place goes back to the row, #613). A holder change (`AdmissionHolderUnassigned`) deliberately keeps the seat — the next holder inherits it |
| `AdmissionIssued`, `AdmissionHolderAssigned`, `AdmissionHolderUnassigned`, `AdmissionRevoked`, `AdmissionOwnershipAnnounced` | Admission | `ProjectAdmission`, ungated (#292 §6.1): upsert of `resource_admissions` by the admission's own id — registration, event, holder, buyer, state — so the per-admission seat picker knows who may seat a ticket without reading Admission's table; `admission:announce-ownership` backfills rows older than the table |
| `CompetitionCreated`, `CompetitionPublished`, `CompetitionDetailsChanged`, `CompetitionUnpublished`, `CompetitionStarted`, `CompetitionFinished`, `CompetitionCancelled`, `CompetitionAnnounced` (F3d, D-RES-05) | Competition | `ProjectCompetition`, ungated: `resource_competitions` — name, event and status — found by the competition's id **alone** (the primary key is the unique key, the #589 lesson: never look a projection's row up by more columns than its unique index). The payload's brand wins; a rival insert between the read and the write is met by the unique violation in a savepoint and updated instead. A fact older than the row's `fact_at` is dropped, the same event twice writes nothing, one of the same second is taken in arrival order (Competition's instants are whole seconds), and a finished or cancelled competition stays so against anything but another closing word or the backfill. `CompetitionAnnounced` (the backfill, `competition:announce-competitions`) has no instant and counts as now. Signup opening and closing are not followed: before its start a competition reads as a field still forming either way |
| `EntrantRegistered`, `EntrantUpdated`, `EntrantCheckedIn`, `EntrantWithdrawn`, `EntrantAnnounced` (F3d, D-RES-05) | Competition | `ProjectCompetitionEntrant`, ungated: `resource_competition_entrants` — team, team name, roster and state — by the entry's id alone, with the same rules: the payload's brand wins, a rival insert is absorbed, an older fact is dropped, a redelivery writes nothing. A withdrawn or disqualified entry stays so (Competition never reinstates one) against anything but another final word or `EntrantAnnounced`, the backfill (`competition:announce-entrants`), which reads Competition's own rows. An `EntrantRegistered` without `teamName` (built before it carried one) leaves the name alone |
| `AccountsMerged` (#285) | Identity | `MoveResourcesDataOnAccountsMerged`, ungated, inside the merge transaction: `resource_claims.registrant_user_id`, `resource_admissions.holder_user_id` / `buyer_user_id` and `resource_bookings.holder_id` where `holder_type = 'operator'` move to the surviving account, and the merged-away id is replaced in every `resource_competition_entrants.member_user_ids` (once, if both accounts were on the roster: Competition moves its own memberships and announces nothing). The merged-away account's seat-person row is tombstoned (it is never named again; the places are the survivor's, whose consent alone decides) and the `seating:{event}` scope of every event either account sat in is bumped after commit. A registration-held booking names a registration, and a plan's (and a saved view's) `created_by` is authorship: they stay — a merged-away author's saved view is then changed by `manage-plans` only (`TODO.md`). Writes its own tables directly (design spec Part D4) |
| `DataExportRequested` / `UserDeletionRequested` | Compliance | `ResourcesGdprHandler` via the registry: exports claims (a row ticket's `group_name` with them), bookings, operator reservations, the plans the subject created, the versions they saved, the named plan views they saved, the competition entries whose roster names them (team, state — never the other members) and what the public seat plan may print of them (`public_seat_name`: their handle and their own choice); erasure first tombstones the seat-person row and bumps the public plan's cached answers of their events, then nulls `registrant_user_id` and clears the claims' `group_name`, `created_by` on plans, versions and plan views, and the `holder_id` of the subject's operator reservations, and takes the subject off every copied roster (the entry stays) |

Resources does **not** listen to Commerce: payment reaches Registration, which
confirms, and Resources reacts to Registration only (ADR-0006). It keeps no
read model of people beyond the seat-plan one — a holder is a ULID plus a
holder type, a roster a list of ULIDs; the console's names come from
`UserDirectory` at read time, and the only read model of a person
(`resource_seat_people`) holds a handle and a consent for the public plan.

## Surfaces

- **Console** (operator host, `routes/admin/resources.php`): categories
  (`admin/resource-types`), plans (`admin/plans`: index, create, import,
  export, publish, occupancy, operator reservations) and the plan editor
  (`admin/plans/{plan}/edit`, SVG, `SavePlan` through `useHttp` with
  `expectedVersion`; 409 stale, 422 conflicts or invalid) and, for
  `view-resources`, the organiser's plan view (`admin/events/{event}/seating/plan`,
  its chooser `admin/seating/plan`, its beamer and print variant
  `admin/events/{event}/seating/beamer`, the occupancy poll
  `admin/seating/plans/{plan}/occupancy` and the saved views
  `admin/seating/plans/{plan}/views`, `admin/seating/views/{preset}`; see
  "Console: the organiser's plan view"), embedded where the organiser works
  (F3c): the seat assignment's page (`admin/events/{event}/seating/unplaced`),
  the plan data as JSON (`admin/events/{event}/seating/plan-data`) and the
  places of some tickets or people (`admin/events/{event}/seating/seats`; see
  "The plan view where the organiser works"). Console code runs
  without a brand: `withoutBrandScope()` at every query level, `brand_id`
  forceFilled from the plan or event window row.
- **Picker** (brand host, `routes/web/resources.php`, module gate):
  `GET|POST /my/registrations/{registration}/seat` and the availability poll.
  Ownership of the claim authorises (`registrant_user_id === auth()->id()`);
  no capability is needed. Only published plans reach the picker. A category
  with nothing free is its own explicit page state (#282, 2026-09-24), not a
  bare validation error: `categoryFullTitle()` and
  `noFreePlacesMessage(categoryNames)` (`components/plan/labels.ts`) name the
  claim's categories (`SeatClaimData.categoryNames` /
  `SeatSummaryData.categoryNames`, read from `ResourceType`) and say what
  happens next — the organisers see the shortage, a freed place is offered
  automatically — announced with `role="status"`. `Pick.vue` and
  `SeatSummarySlot.vue` render the same pair of functions so the wording
  cannot drift.
  **Per ticket** (#292 §6.4): `GET|POST|DELETE /my/admissions/{admission}/seat`
  and its availability poll render the same page for one admission of
  `resource_admissions` — one place, bound through
  `resource_bookings.admission_id` by `AssignPlaceToAdmission` — for the
  claim's registrant (the buyer who manages the group) or the admission's
  holder (`Queries\MyAdmissionSeatQuery`), 404 for anybody else; DELETE gives
  the seat up. The registration-level picker stays for a claim whose
  registration has no admissions in the read model. The claim's `quantity`
  caps the group across bound and unbound bookings; picking a place the
  group already holds unbound rebinds it.
  **The group name** of a row ticket (#615, D-RES-14): `PUT
  /my/registrations/{registration}/seat/group-name` for the claim's registrant
  (the same ownership rule, 404 for anybody else) and, in the console, `PUT
  admin/seating/claims/{claim}/group-name` for `book-on-behalf`; both are
  `Actions\SetRowGroupName`.
- **Public seat plan** (D-RES-07; brand host, module gate): the `lean`
  routes `GET /seatplans/{event}/{plan}` (the plan's public subset and the
  categories it uses) and `GET /seatplans/{event}/{plan}/occupancy`
  (`routes/lean/resources.php`: no session, no cookie, no account), and behind
  `auth` `GET /my/seatplans/{event}/{plan}` (the viewer's own seats) and `GET
  /my/seatplans/{event}/{plan}/profile-links?handles[]=…` (the seat card's
  per-viewer profile links, throttled `seatplan-profile-links`: 60 a minute per
  account; D-RES-18). The block page itself is a static page of the brand's.
  See "The public seat plan block".
- **Slots**: `registration.mine.show` → `SeatSummarySlot` (with a row per
  ticket once admissions exist) and `RowGroupNameSlot` (a row ticket's group
  name field, #615); `admission.ticket.show` →
  `TicketSeatSlot` (the way into the per-ticket picker, when the viewer may
  act on the ticket's claim);
  `registration.type-editor.seating-fields` → `SeatingGrantFields` (since
  #611 with the "Whole row" switch and the row size range of a row grant;
  the host hands in `admissions`, the grant row's `errors` and its
  `fieldPrefix`);
  `registration.quota-form.categories` (design §12b, #282) → props only, the
  quota console's own category select reads them and renders no foreign
  component; all three carry `module: 'resources'` and no feature.
  The check-in desks (F3c, D-RES-04) are hosts' slots this module fills:
  `admission.entrance.check-in` and `competition.desk.check-in` →
  `SeatLocatorPanel`, props from `Support\BuildSeatLocatorSlot` (`eventId`,
  `kind` `admission` or `user`, `surface`, `available`).
- **Commands**: `resources:expire-holds` (every minute), `resources:plan-import`,
  `resources:plan-export`, `resources:assign-place`, `resources:replay-seats`,
  `resources:replay-stations`.

## Capabilities

Declared in `src/Enums/Permission.php`; roles that grant them are per-brand
data (ADR-0013), with the module's defaults in
`ResourcesServiceProvider::defaultRoles()` (ADR-0045): `resources.planner` and
`resources.desk`.

- `ViewResources` — view the booking list of an event, including holder ids, and
  the organiser's plan view (F3b): the event's published plans with their live
  occupancy and the holders' names, the stations, the saved views — and saving
  a view of one's own.
- `ManageResourceTypes` — categories and their booking rules.
- `ManagePlans` — plans, the editor, import, export, publish.
- `BookOnBehalf` — pick or reserve for somebody else (operator reservations,
  `resources:assign-place`, the reseat in the console).
- `ReleaseBookings` — release another holder's booking.

Reseating (#279): `TransferResourceBooking` moves one seat to another place
in a single transaction; the old booking is released with reason `reseated`,
the new one is confirmed with claim, registration and ticket binding carried
over. `PlaceClaimForOperator` seats an unplaced claim, `ReleaseSeatForOperator`
gives a seat up (release reason `operator_released_seat`, the claim goes back
to unplaced). All three set `resource_claims.operator_changed_at`, which
"Meine Registrierung" shows as a short hint until the registrant picks
again. The console lists claims without a seat on the page "Ohne Sitzplatz".

Saved plan views (F3b, D-RES-03): **saving** one needs `view-resources`, the
capability to look — an organiser on the stage should not need the planner role
to keep "Stage" — and changing one is the author's, or any holder of
`manage-plans`. **Renaming and deleting** another person's view needs
`manage-plans`; a view whose author was erased belongs to nobody and also only
`manage-plans` reaches it.

Booking one's own places is not a capability: the claim authorises.

**Authorization is ADR-0015 (spec 2026-10-05 Part D; step-3 addendum 2026-10-19).** Writes are authorizing Actions reached through `ActionDispatcher`; reads are `Query` classes under `Queries/`. The console Actions take the capability of the page that offers them and the console-brand row rule (`Actions\Concerns\ChecksConsoleBrand`; system actors and API tokens pass without a console scope, because a token's brand is fixed by `ResolveApiBrand`, unlike Registration and Event whose tokens resolve the scope): `SavePlan` and `UnpublishPlan` `manage-plans`; `ExportPlan` `view-resources` (the plan download of the console, the token API and `resources:plan-export` — plan geometry is no personal data, so the Resource Desk role may download it, #385); `ReservePlaceForOperator`, `ReleaseOperatorReservation`, `TransferResourceBooking` and `PlaceClaimForOperator` `book-on-behalf` (the last also needs `release-bookings` when it releases admissions); `ReleaseSeatForOperator` `release-bookings`; `CreatePlanViewPreset` `view-resources`, and `RenamePlanViewPreset` / `DeletePlanViewPreset` `view-resources` plus the row rule of the author or `manage-plans` (`Actions\Concerns\ChecksPlanViewPresetAuthor`). `Actor::can()` resolves brand-team and operator-team grants on the console, so no capability helper of the module's own is left. `AssignPlacesToRegistration` and `AssignPlaceToAdmission` are `Capability::Authenticated` with a row rule on the actor: the claim's registrant (or the admission's holder) in registrant mode, `book-on-behalf` in operator mode, system actors pass; their mode argument still selects the business rules. The booking and claim machinery (`HoldResourceBooking`, `ConfirmResourceBooking`, `ReleaseResourceBooking`, `CreateSeatClaims`, `FulfilResourceClaims`, `ReleaseSeatClaims`, `ReleaseBookingsForRegistration`, `ReduceSeatClaim`, `ShiftEventBookings`, `ExpireResourceHolds`, and for row tickets `HoldRowForRegistration`, `ConfirmRowClaim`, `SetRowClaimAwaiting` and `RemindRowSeats`) are inner Actions only the system may dispatch (`SystemOnly`). Readers and helpers are no Actions: `Support\ComputePlanAvailability`, `Support\HasFreePlaceForClaim`, `Support\ClaimAdmissions`, `Support\EligiblePlaces`, `Support\FittingSeatRows` (which rows a row ticket can take), `Support\SeatRace` (the race constants and `isRaceFailure()`), `Support\SeatPickerReader`, `Support\BuildRegistrationSeatCard`, `Support\SeatingCategoryOptions`, `Support\BuildSeatSummary` and `Support\BuildTicketSeat` (the participant slot bodies, empty without an actor), `Support\PlanConsoleReader`, `Support\PlanOrganiserViewReader`, `Support\SeatLocationReader`, `Support\BuildSeatLocatorSlot` (the check-in desks' slot props: the viewer's `view-resources` through `canQuery()` and a published plan, no capability of its own), `Support\SeatAssignmentReader`, `Support\RowTicketListsReader` and `Support\ResourceTypeConsoleReader` (console relation readers that take a row already proven by a Query and carry no capability), `Support\UnseatedTickets`, `Support\RowReminderRecipients`, `Support\RowReminderClock` and `Support\RowSeatMails` (the row-seat reminders' definition of a ticket without a seat, its recipients, its clock and its mails, #614) and `Planning\ValidatePlan`. A crew ticket (no registration) finds its crew member's seat through `MyCrewTicketSeatQuery`: the live claim with `source = crew_seat` (set from the `source` Registration adds to the grant of its crew-seat type, #803) of the signed-in holder of that ticket; `BuildTicketSeat` and the hub's "My seat" lead into that registration's picker (`resources.seating.pick`). A person's own seat is read through `MySeatClaimQuery` and `MyAdmissionSeatQuery` (`Capability::Authenticated`; a stranger's claim or ticket answers 404), and on a public plan through `MyEventSeatClaimsQuery` and `MyEventSeatTicketsQuery` (the same two rules across one event; `Support\MySeatplanReader` turns them into the viewer's places and picker link); the public seat plan's own answers carry no actor at all (`Support\PublicSeatplanReader`, `Support\PublicSeatplanDocument`, `ComputePlanAvailability::publicStates()` — pure readers over the ambient brand); the slot readers render under the authority of their host page and carry no capability of their own. The console reads through `PlansAdminQuery`, `PlanForExportQuery`, `ResourceTypesAdminQuery` (now bounded to the console scope), `SeatClaimsAdminQuery`, `SeatBookingsAdminQuery`, `UnplacedClaimsQuery`, `UnpickedRowHoldersQuery` and `PendingRowTicketsQuery` (`view-resources`: the row tickets' two lists, #614, and with `UnplacedClaimsOverviewQuery` the grouped `UnpickedRowHoldersOverviewQuery` and `PendingRowTicketsOverviewQuery` behind the attention line), `EventStationsQuery` (`view-resources`: an event's stations, optionally of one type and only those on offer, ADR-0086), `PlansViewQuery` (`view-resources`: the plans of the organiser's plan view, the same rows as `PlansAdminQuery` for the capability to look), `PlanViewPresetsQuery` (`view-resources`: saved views, the finder of the rename and delete endpoints) and `SeatLocationQuery` (`view-resources`: an event's occupying bookings of claims, which `Support\SeatLocationReader` narrows to the tickets or people a check-in desk asks about); the token API finds the event window and the row through Queries carrying the route's capability (`ApiPlanEventWindowQuery`, `ApiTypeEventWindowQuery`, `ManagedPlansQuery`, `ManagedResourceTypesQuery`; the list alone keeps `ApiEventWindowQuery`), so a token without the route's capability gets 403 before 404. The navigation entries "Seating plans", "Plan view" and "Categories" name `PlansAdminQuery`, `PlansViewQuery` and `ResourceTypesAdminQuery`. Background work runs as named system actors: `resources:claim-fulfilment`, `resources:registration-release`, `resources:claim-reduction`, `resources:admission-revoked`, `resources:event-reschedule`, `resources:hold-expiry`, `resources:assign-place`, `resources:row-hold` (the checkout's row hold, from `Seating\ResourcesRowSeating`), `resources:row-reminders` (the row-seat reminders, from `resources:remind-row-seats`), `resources:probe-seat-race`, `resources:plan-export` and `resources:plan-import`. Events raised after commit (`PlanSaved`, `PlanUnpublished`, the operator seat events, the seat events) go through `Platform\Authorization\AfterCommit`, which keeps both the dispatching actor and the ambient brand for the listeners. The app-wide guard (`tests/Unit/ArchitectureTest.php`) walks every module, this one included; there is no module list.

## Console dashboard

Two cards and one attention item on the console start page (step-3 addendum §4), each behind a Query with `resources.view-resources`. **Seats of the next event** (`resources.seats`, live, next-event zone, `EventPlanSeatsQuery`): for each brand whose next event — Event answers through Platform's `Dashboard\EventTimeline` — has a published plan, one bar of the places booked, held and free (summed over the event's published plans; blocked places are left out of the bar and named in the caption, as on the event desk's seats card), and below it the seats still without a place, linking to the unplaced page. Unplaced seats are demand, not a share of the supply, so they are a figure beside the bar and not a segment of it. A brand whose next event has no published plan shows no row. **Needs attention** (`Dashboard\ResourcesAttention`, one item per event keyed `resources.unplaced.{event}`, read through `UnplacedClaimsOverviewQuery`): one item per event whose window has not ended and that has claims without a place — the number of claims as the unplaced page lists them, a link to `admin.events.seating.unplaced`; a warning when the event starts within seven days. One grouped query across the selected brands, on `resource_claims (brand_id, event_id, state)`. Since #614 the same item also counts the tickets of a row ticket without a seat (`UnpickedRowHoldersOverviewQuery`) and the row tickets' bank transfers past their due day (`PendingRowTicketsOverviewQuery`, compared with the brand's own today); an event whose only open case is one of those has its line too.

## Observability (ADR-0059)

Catalogue in `src/Metrics/ResourcesMetrics.php`, recorders in
`src/Listeners/Metrics/`, gauges in `ResourcesGauges`:
`resource_bookings_total{brand,outcome=held|confirmed|released|expired|refused}`,
`resource_plan_saves_total{brand,outcome=saved|conflict|invalid|stale}`,
`resource_seat_claims_unplaced{brand}`,
`resource_hold_sweep_last_run_timestamp_seconds`, and for row tickets (#612)
`resource_row_holds_total{brand,outcome=held|confirmed|retaken|none_free|lost_race|deadlock|expired}`
(from the internal `RowHoldRecorded`; `none_free`, `lost_race` and `deadlock`
are recorded through Platform's `AfterSettlement` once the caller's transaction
has ended either way) and the gauge `resource_row_claims_without_row{brand}`
(row claims with `confirmed_at` and no row); for the row moves (#613)
`resource_row_moves_total{brand,actor=registrant|operator,outcome=moved|refused|busy|lost_race|quota_refused|deadlock}`
(from the internal `RowClaimMoved`, refusals through `AfterSettlement`). For the reminders and the
organiser's lists (#614): `resource_row_reminders_total{brand,stage=7d|1d,
outcome=sent|refused|failed}` (from the internal `RowSeatReminderSent`) and the
gauges `resource_row_holders_unpicked{brand}`, `resource_row_tickets_pending{brand,
reason}` and `resource_row_tickets_overdue{brand}`. Dashboard row "Seating" on
`konventix-sale`; alerts `KonventixResourceHoldSweepStale` (warning, sweep older
than ten minutes) and `KonventixRowTicketWithoutRow` (warning, a paid or
deferred row ticket without a row for five minutes); runbooks in
`docs/operations.md`. The unplaced-claims gauge
is the operator's substitute for a category-versus-quota check Resources cannot
perform.

## Activation

Pennant feature `module:resources`, gated per brand at the four enforcement
points (ADR-0003): the brand-host route group carries `ensure-module:resources`
(added by the base provider), Platform's nav registry filters the module's
entries, the two slots pass `module: 'resources'`, and the fulfilment listeners
short-circuit through `ModuleGate::isActiveForBrand($brandId)` because
`RegistrationConfirmed` may arrive without an ambient brand (a Stripe webhook).
Admin routes carry no module gate; `BrandScope` hardens their queries instead.

Two listener kinds are deliberately **not** gated, recorded in ADR-0060 as the
explicit exception to ADR-0003: `ReleaseBookingsOnRegistrationCancelled`,
`ReduceSeatClaimOnRegistrationQuantityReduced` and
`ReleaseBookingsOnRegistrationRejected` release bookings for a brand that has
switched the module off — a release is safe and idempotent, and a brand that
switches Resources off must not keep seats parked for cancelled registrations;
and `ProjectEventWindow` keeps the event-window read model current so a brand
switching Resources on mid-event finds its windows already projected.

With the feature off a brand sells registrations but allocates nothing. A type
that grants claims still registers people correctly — the claims stay
unfulfilled rather than failing the registration, and switching the module on
later fulfils them retroactively through `event:replay-details` and a replayed
confirmation.

Console search (#677): `Search\PlanSearchSource` and `Search\ResourceTypeSearchSource` find seating plans and categories by name through `PlansAdminQuery` and `ResourceTypesAdminQuery`, show the list's event, floor or slug and place count, link to the editors, and narrow to a picked event.

## Console: plan editor

`admin/plans/{plan}/edit` renders `PlanEditorData` (the plan as the viewer
sees it, the version the next save must name, the grid step, the event's
categories, the occupancy). The editor saves whole documents through
`PUT admin/plans/{plan}` as JSON `PlanSaveData { expectedVersion, document,
resolutions }` and gets one of three answers: `200 PlanSaveResultData`,
`409 { currentVersion }` when the version moved, `422 { conflicts,
errors: { conflicts } }` when an occupied place would be deleted,
recategorised or blocked without a `release` resolution (the list is
mirrored under `errors` because Inertia's `useHttp` hands a 422's `errors`
key to the page and nothing else). `POST admin/plans/{plan}/validate` is
the same pipeline without the write and answers `PlanValidationData`.
Geometry is edited only in the document; occupancy is read from the
projection and never from the document. Operator reservations go through
the `reserve`/`unreserve` actions behind `BookOnBehalf`.

Stations (ADR-0086): the toolbar's station tool (`T`, with a type select
while it is active) drops a station named after its type at the root of the
plan; the inspector edits its name, type, heading (a number, four quick
buttons and the direction in words) and the active switch. The scene draws
it through `PlanStation.vue` from `PlanBackdrop.vue` — a disc with the
type's icon, the name once labels are legible and an arrow that turns by the
world heading (`stations.ts`, vitest-pinned against the backend's
normalisation). A switched-off station is muted, dashed and says "Inactive".
A station needs a name and a type, is a point, and sits at the root or in a
zone (`PlanInvariants`, mirrored by `invariants.ts`); a station id that
belongs to another plan or brand is refused like a place id.

Rows (ADR-0090, D-RES-09, D-RES-11): with two or more places selected, the
toolbar's "Form row" button or `R` makes a row of exactly those places — "Row
N" with the next free number, editable — taking any of them out of the row
they were in; "Dissolve row" frees the places of the rows the selection is in.
A row left with no place is dropped with its last one (undo brings it back),
so nothing unreachable stays in the document. A single place's inspector names
its row and its position there (the natural ref order, the same as the
projection's), moves it to another row or out of every row, and has "Select
row"; a selection of exactly a row's places is that row, whose panel edits the
label and the groups-only switch, lists the places in position order and says
whether a row claim holds it (`PlanEditorData::$rowStates`: absent = empty,
`held` while a claim's booking is on its clock, `booked` otherwise, with the
registrant, the registration link for a viewer who may open registrations and
the group name). The element tree lists the rows as buttons (`aria-pressed`
while exactly the row is selected) — the keyboard path to a row. The scene
outlines each row through `PlanRowOutlines.vue` with its label at the top-left,
upright under every turn of the view (D-RES-02), and writes "Groups only", "Held"
and "Booked" as text after it, never colour alone; a booked row's outline is
solid, a free row's dashed, only design tokens. A row needs a label (unique in
the plan ignoring case), at least two places, and a `seatRowId` only on a
place that names a row of the document (`PlanInvariants`, mirrored rule for
rule by `invariants.ts`); a row id that belongs to another plan or brand is
refused like a place id. The save warns, without blocking it, about a row of
mixed categories (`row_mixed_categories`) and about singles already seated in
a row marked groups-only (`row_groups_only_occupied`; they stay — the switch
only keeps the next single out). Changing a booked row — a place added to or
taken from it, the row dissolved, a member deleted, blocked or recategorised —
is a `row_booked` conflict: one per row, 422, **no `release` resolution**
(the dialog offers none and the save refuses even a hand-sent one), because
releasing a place would thin a row ticket. A label or groups-only change is
never a conflict. `SavePlan` locks the rows it touches (`FOR UPDATE`, id
order) before it re-detects conflicts, so a checkout holding one and a save
changing it never decide on the same stale picture.

## The seat plan scene: transform, orientation and labels

One renderer draws every plan (`components/plan/SeatPlanScene.vue`, plain
SVG): the booking picker, the plan editor and, in the next wave, the
organiser's plan view and the public block. It keeps a fixed viewBox of the
plan page in millimetres and one world `<g>` whose `transform` is the whole
view. The math is pure and lives in `transform.ts`; with `c` the viewBox
centre and `R` the orientation:

    svg   = R · (world − pan) · zoom + c
    world = R⁻¹ · (svg − c) / zoom + pan

`pan` is the plan point shown at the centre, so **a turn pivots about the
view centre** (D-RES-02). `R` is `Orientation { quarterTurns: 0|1|2|3 }`,
clockwise quarter turns on screen: **90° steps only, no mirror** (D-RES-02).
It is a pure view transform: the document, the projection and the export
format are never rotated. It is not part of `View` — the host owns it
(`v-model:orientation` on the scene, or nothing for the identity) — and the
default identity renders the picker, the editor and any other host exactly
as before, down to the `transform` string (`translate() scale()`); a turn is
one exact `matrix()`.

- **Where `R⁻¹` applies:** `svgToWorld` (the tap's world point and the wheel
  anchor), `panFrom` (a drag's screen delta, so dragging right moves the plan
  right whichever way it is turned) and `pinch` (the drift of the midpoint).
  `zoomAt` is world-space and needs no `R`. Hit testing (`hitTestPlaces`)
  therefore works on plan coordinates unchanged.
- **Viewport and fit:** `viewport` is always the rendered viewBox; a quarter
  or three-quarter turn swaps its width and height (`orientedViewport`). The
  fit functions (`fitZoom`, `minZoomFor`, `fitToBbox`) compare it with the
  *rotated* extent of the content, so they give the same zoom for all four
  turns and a turn keeps pan and zoom as they are.
- **Labels stay horizontal and are never mirrored** (D-RES-02). Every text and
  glyph is counter-rotated about its anchor (`counterRotation`,
  `uprightFrame` in `labels.ts`) and the anchor moves so the label keeps its
  place *on screen*: a group's name sits above the group at its left edge,
  a zone's name in its top-left corner (`orientedCorner` in `geometry.ts`),
  a fixture's name on its middle, the category symbol on the place's middle,
  the "mine" badge in the corner that is top-right on screen. A station
  (ADR-0086) is a disc with its type's icon and an arrow: the disc and the
  arrow turn with the plan, because the arrow must keep pointing where the
  station looks, while the icon and the name sit in one group counter-rotated
  about the station's centre, the name on the screen side away from the
  arrow. A free-text annotation runs along the plan's x axis and cannot be kept in place by one
  upright anchor, so a turned one is centred on the estimated middle of its
  text (0.55 em per glyph) with `text-anchor: middle`. Unturned, the markup is
  unchanged. Labels still sit on the *unrotated* box of an element that is
  itself rotated in the document (an older limitation, `TODO.md`).
- **Controls and a11y:** `SceneZoomControls` shows rotate left, rotate right
  and reset (to the plan's own orientation) only when the host passes
  `rotatable` — the picker and the editor do not. They are native 44 px
  buttons in a named group, and the new orientation is spoken in a polite
  `role="status"` region ("View rotated by 180°"; not on first render). The
  editor stays in plan orientation: no editing in a turned view.
- **The scene as the organiser's plan** (F3b): besides `v-model:orientation`
  the scene takes `v-model:view` — the pan and zoom a host keeps, `null` while
  the view is the default one (the whole plan fitted) — and `showUnavailable`
  (a blocked place drawn unavailable instead of free; the editor keeps its look),
  `fill` (the parent's height instead of `60vh`), `description` (what the image
  announces; the public plan's as well) and a `place` event for every tap that
  hits a place. The picker and the editor pass none of
  them and render as before.
- **Highlights** (F3c): `PlanViewScene`'s `highlightedPlaceIds` rings the
  places a desk or a dialog points at, in the overlay the scene hands its scale
  to (`px-per-unit` and `zoom` as slot props, so a mark in plan millimetres can
  be sized in pixels); see "The plan view where the organiser works".
- **Not in the scene** (wave 2 of F3, later slices): names, teams and
  competition status on the seats (F3d, D-RES-05). The public seat plan block
  (D-RES-07) uses the same scene in plan orientation, with `readonly` and no
  rotation controls; see below.

## Console: the organiser's plan view

A read-only page of an event's published plans for **`view-resources`**, not
only `manage-plans` (D-RES-04): the Resource Desk can open it, the editor stays
the planner's. `GET admin/events/{event}/seating/plan` is event-addressed
(`EventAddressed`, the console's event switch follows it); the navigation entry
"Plan view" (`admin/seating/plan`, named by `PlansViewQuery`) goes straight to
the selected event's page or lists the events that have a published plan, and
the event desk's seats card links to it. Every plan, saved view and occupancy
is found through `PlansViewQuery` / `PlanViewPresetsQuery` (`PlanViewController`
dispatches the three Actions and decides nothing); `PlanOrganiserViewReader`
builds the one prop `PlanOrganiserViewData` — the event's published plans in tab
order, its categories, the **stations on offer** (`StationData`: published,
active, world position and heading, from `EventStationsQuery`), the saved views,
`canManagePresets` (`manage-plans`) and the occupancy of the plan the URL names.
Other plans' occupancy is fetched when their tab is opened.

- **Live occupancy.** `usePlanOccupancy` polls
  `admin/seating/plans/{plan}/occupancy` every 15 s for the plan on screen, through
  `usePollWhileVisible` — a background tab asks nothing, a tab coming back asks
  at once — and keeps the last occupancy on screen, with a note, when a refresh
  fails. The endpoint is `PlanConsoleReader::occupancy()`, the editor's, behind
  `view-resources` instead of `manage-plans` (the editor keeps its own endpoint
  and capability): holder names where the editor shows them, and a link to the
  registration only for a viewer who holds `registration.view-registrations`.
  The scene draws free, taken (booked or held) and unavailable (blocked); the
  details of a tapped place and the list say which, in words.
- **Rotation and viewpoints** (D-RES-02/03). The scene's turn buttons turn the
  view in quarter turns. **Every active station of the plan is a viewpoint**:
  choosing it turns the view so the station's heading points *up* on screen
  and pans to the station. The turn is `round(-heading / 90)` quarter turns
  (`viewpoints.ts`): the heading goes to the **nearest quarter**, and the four
  ties — headings at odd multiples of 45° — round clockwise, which puts every
  one of them 45° left of up (a station looking up-right is shown looking
  up-left). The station keeps its exact heading; its arrow on the plan still
  shows it. The pan puts the station in the middle as far as the plan allows
  (`panWithin`: where the view is wider than the drawing it stays centred on
  the drawing, otherwise the station is clamped so no edge of the plan leaves
  the view) and the **zoom stays as it was** — the whole plan when none was
  chosen — because a viewpoint is where one stands, not how close one looks:
  "stand on the stage and look into the hall" shows the whole hall, turned. The
  station is ringed on the plan.
- **Saved views per plan** (`resource_plan_views`, see Owns). "Save this view"
  names the turn, the section and the zoom on screen (and the station, when the
  view came from one); the viewpoint select lists the plan's stations and saved
  views; rename and delete are offered on the active saved view to its author
  and to `manage-plans` (see Capabilities). A saved view is a *label* on the
  numbers, not a second source of truth — see below.
- **The view is in the URL and on the device** (`usePlanViewState`,
  `planViewParams.ts`, `planViewMemory.ts`). Query parameters `plan`, `turns`
  (0..3), `x`, `y` (whole millimetres), `zoom` (three decimals), the labels
  `preset` / `station`, and `overlay` (`name`, `team` or `status`; absent is
  none, and a link naming one is a view of its own the device's memory does
  not replace, F3d): `turns` alone is an orientation on the default view,
  `x`, `y` and `zoom` come together; the labels name where the numbers came
  from and only count while the view still is what they produce (a pan or a
  turn afterwards drops the label, a link to a deleted saved view still opens
  the view it was). The page reads the URL it arrived with in setup — on the
  server as in the browser, so the first paint is the linked view — and, a
  quarter second after the last change, rewrites the address bar with
  `history.replaceState` (no visit; other parameters kept). Anything malformed
  is dropped. **The last view is remembered per device**: one `localStorage`
  key per event (`konventix.functional.plan-view.{event}`, the same query
  string, validated by the same parser), written and read **only while
  functional storage is allowed** (`functionalCookiesAllowed()`, WP194 §3.6;
  refused, nothing is read, nothing is written and an earlier "yes" is
  removed), **read in `onMounted`** — the server render has no storage — and
  only when the URL names neither a plan nor a view (a bare link from the
  navigation or the event desk). Withdrawing the consent clears every key under
  the prefix through `clearFunctionalStorage()`. Switching plan fits the new
  plan whole and keeps the turn; stations and saved views belong to one plan,
  so the label goes.
- **Beamer and print** (D-RES-04, D-RES-06). `admin/events/{event}/seating/beamer`
  is the same prop and the same URL state in a shell with no console around it
  (`PlanScreenShell`, as the attendee print view does): a toolbar (back, the
  viewpoint select, the Fullscreen API on the page's own root element, print),
  the plan's name, the viewpoint, the turn and the time over the plan itself,
  and a large legend. A link to it carries the view, so a tablet on the stage
  and the projector in the back open the same one. **Printing is the browser's**
  (no server-side PDF or PNG): the toolbar and the zoom buttons are
  `print:hidden`, `usePrintSheet` adds `@page { size: landscape }` for as long
  as the page is mounted and prints in the light theme whatever the screen showed,
  and the plan is held to one landscape page (A4 and A3 alike).
- **Who sits there: the seat overlays** (F3d, D-RES-05). "Show on seats"
  (`PlanOverlaySelect`, beside the viewpoint select on the page, the beamer
  page and the embeddings) writes one of three things into every occupied
  seat, or nothing (the default): the occupant's **name**, their **team**, or
  their **competition status**. The data rides on the occupancy the page
  already polls — `PlanOccupancyPlaceData.holderName` and, since F3d,
  `competitionEntries` (`SeatCompetitionEntryData`: competition, team name,
  `SeatCompetitionStatus`), filled by `PlanConsoleReader::occupancy(…,
  withCompetitionEntries: true)` from Resources' own competition read models
  (`SeatCompetitionReader`) for the same person the name is (the ticket's
  holder, else the registrant). Only the plan view's `view-resources` path
  asks for them (page, beamer, `plan-data`, the poll); the editor's
  occupancy (`manage-plans`) keeps an empty list, and no public answer ever
  carries this class. **The console shows the display name** (ADR-0065 §1:
  the real name is the console's), on the beamer page too — a projector in
  the hall shows what the organiser chose to show, so the overlay is off by
  default and chosen per view; the public seat plan is identity-free except
  for the handle of a person who opted in, at an event that allows it
  (D-RES-08, ADR-0089). The **statuses** are what Competition
  publishes, nothing more: `incomplete` (short roster holding a slot),
  `entered`, `checked_in`, `playing` (the competition is running and the
  entry stands), `finished`, `withdrawn`, `disqualified`, `cancelled` (the
  competition will not be played); an entry that left says so whatever became
  of its competition. "Eliminated" is not among them — Competition announces
  no knock-out per entry — and "not entered" is no status but no entry: the
  seat stays blank under the team and status overlays. A person in several
  competitions has their entries ranked most current first
  (`SeatCompetitionStatus::rank()`: playing, checked in, entered, incomplete,
  finished, disqualified, withdrawn, cancelled; then by name); the seat shows
  the first one's status, and the team of the first entry the person still
  plays for. **The labels** (`PlanSeatLabels`) hang on the seat's centre and
  are counter-rotated about it, so they read horizontally under every turn
  (D-RES-02); they are sized from the seat as drawn (a quarter turn swaps its
  width and height on screen): at most 42 % of its height, never so large
  that fewer than seven average characters fit across it, cut with an
  ellipsis or reduced to initials (`seatOverlays.ts`), dark text on a halo of
  the surface token so they read on any fill. A label smaller than 9 px on
  screen is hidden there and printed all the same. The status carries a
  marker before the word — a filled dot while the entry is in play or still
  to come, a ring once it is over, in semantic tokens — and the overlay's
  legend (`PlanOverlayLegend`) names the overlay, every marker and what a
  blank occupied seat means; it is printed with the sheet. The chosen
  overlay is part of the view the URL and the device keep (below), never of
  a saved view, and never makes a view "turned or moved".
- **Accessibility.** The SVG is an image with a pointer; the keyboard and screen
  reader path is the same page: the rotate and zoom buttons (44 px, named), the
  viewpoint select, an "Accessibility" toggle that lists every place as a button
  (zone → group → place, state and holder in words, ignoring the orientation
  like the picker's list) and opens the place's details in a polite live
  region, an `aria-live` line for the chosen viewpoint beside the scene's own
  announcement of the new orientation. Full screen and the print view are
  buttons. The state is never colour alone: taken and unavailable are hatched,
  the details and the list say the word. The seat labels are decorative
  (`aria-hidden`): every list button's name carries the occupant's
  competitions in words (team, competition, status) whatever the overlay, the
  button shows the chosen overlay's text under the state, and the details
  list every entry (F3d).

## The plan view where the organiser works

D-RES-04 puts the turnable, read-only plan in three more places (F3c): the seat
assignment, the admission check-in desk and the competition check-in desk.
All three are the plan view page's own parts in a smaller frame —
`usePlanViewState`, `PlanViewScene`, the viewpoint select, the saved views, the
occupancy poll — behind two components: `EventPlanEmbed` loads the event's plan
data when it is mounted (a skeleton meanwhile, a sentence when it fails, an
event without a published plan says so, nothing at all for a 403) and
`EmbeddedPlanView` is the parts. There is no second viewer.

- **Data.** `GET admin/events/{event}/seating/plan-data` is
  `PlanOrganiserViewData`, the page's prop as JSON, from the same Queries
  (`PlansViewQuery`, `PlanViewPresetsQuery`, `EventStationsQuery`;
  `view-resources`, 403 before 404). An embedding fetches it instead of
  receiving it with the page: a page that is mostly a table, or a desk with
  nobody selected yet, must not ship every plan document of the event.
- **An embedding is not the page.** It reads and writes no URL (the page's
  address belongs to the page that hosts it: a search, a ticket) and keeps its
  last view under a key of its own, `konventix.functional.plan-view.{event}.{surface}`
  with the surface `assign`, `admission-desk` or `competition-desk` — same
  parser, same consent (`functionalCookiesAllowed()`, read in `onMounted`), same
  prefix, so withdrawing the consent clears them with the page's. A zoomed-in
  view of the beamer page therefore never hides the seat a desk was asked
  about. The occupancy is polled only when the host says so (`poll`): the seat
  assignment does like the page, a desk looks once.
- **Highlights.** The places a host points at (`highlightedPlaceIds`) are
  ringed with the accent token and a non-scaling stroke, and the ring is never
  smaller than 18 px on screen whatever the zoom (`ringRadiusMm`), so one seat
  in a whole hall can be found. The view keeps them in sight (`highlights.ts`):
  on mount — after the state has restored the device's view — and whenever the
  places change, the plan that draws them is chosen (the first plan with one of
  them, unless the current plan has one), and a view that would hide one goes
  back to the whole plan (`viewRevealing`: every middle must be inside the part
  of the plan shown; the turn stays). "Zoom to the highlighted seats" fits the
  union of their boxes grown to at least 8 m, so a single seat is not the whole
  screen. A ring is never the only cue: the panel names the places in words.
- **Seat assignment** (`admin/seating/Unplaced.vue`). While a claim waits, the
  plan stands above the table (viewpoints, saved views and their "Save this
  view", the legend, the place list as the keyboard path; surface `assign`). A
  tap on a place opens its details like the page's; for a **free** place, and
  for a viewer who may place (`book-on-behalf`, the page's `canPlace`), the
  details carry `PlaceAssignControl`: "Give this place to" the person (a claim
  of the table; with one waiting there is nothing to choose, and the person
  stays chosen from one tap to the next, so a group is seated place after
  place) and "Assign this place…", which opens the **existing**
  `PlaceClaimDialog` for that claim with `prefillPlaceId`. The dialog puts the
  place on the first row without one once its options are in (`prefillPlace`,
  pure, `lib/placement.ts`); a place the claim cannot have — another category,
  or taken since the plan was drawn — and a claim with a place on every row
  leave the rows alone and say why above them (`role="status"`), never silently.
  The dialog and `PlaceClaimForOperator` stay the one way a seat is assigned:
  the plan adds a way to choose, no write of its own, and the table's "Assign
  seat" and the combobox stay. A place somebody holds shows its holder as the
  plan view page does (the same occupancy: the name where the editor shows it,
  the registration link only for a viewer with `registration.view-registrations`).
  The occupancy is asked again as soon as the dialog closes.
- **The check-in desks, and how they reach Resources (ADR-0004, ADR-0003).**
  Admission and Competition may not read this module's tables, and a place id
  and a plan are Resources' facts: Admission's `admission_seats` keeps a
  place's label, not its id, and Competition knows people, not places. So the
  desk is a **host with a slot** and Resources the contributor — the way the
  registration page already shows the seat card: `admission.entrance.check-in`
  (context `eventId`, `brandId`) on Einlass → Check-in and
  `competition.desk.check-in` (context `eventId`, `brandId`, `competitionId`)
  on the competition check-in list, both filled with `resources/SeatLocatorPanel`.
  The host resolves the slot with the row's brand (`Platform\Slots\ConsoleSlots`:
  the admin host has no brand), binds what it has selected as `subject-ids`
  (ticket ids, or the roster's user ids) and `subject-names`, and renders what
  comes back; it reads nothing of the panel. `BuildSeatLocatorSlot` sets
  `available` from the viewer's `view-resources` (`canQuery()`, which never
  audits) and a published plan for the event; `ConsoleSlots` drops a
  contribution that says `available: false`, so a desk account that may check
  guests in but not look at the hall gets no panel, no button for one, no
  error and no denied read in the log. Not a Platform contract and not a read
  model in the hosts: an event for this question would have to carry places
  and plans, and a copy of them in Admission would need a replay for every plan
  change to answer what a read of this module's own tables answers at once.
- **The panel** (`SeatLocatorPanel`). When the host has selected somebody it
  asks `GET admin/events/{event}/seating/seats?admissions[]=…` (tickets) or
  `?users[]=…` (people) — ULIDs only, at most 40 of each — through
  `SeatLocationController`: `SeatLocationQuery` first (`view-resources`, 403),
  then the event inside the console scope (404), then `SeatLocationReader`;
  the answer is `SeatLocationData`, one `LocatedSeatData` per id asked in the
  order asked, each with its `LocatedPlaceData` (the place id the scene rings,
  the plan, ref, zone label and category name; no holder name — the desk knows
  whom it asked about). It says the answer in words first (the guest or player,
  their place with zone and category, or **"No seat assigned"**) in a polite
  live region, and only when there is a place does it load the plan and draw it
  with the places ringed (`EventPlanEmbed`, surface `admission-desk` or
  `competition-desk`, no poll, compact). The plan folds away (`aria-expanded`);
  the words stay. An answer that arrives after the desk moved on is dropped. A
  403 hides the panel; any other failure is one quiet sentence.
- **Which places are whose.** A *ticket's* places are the ones bound to it
  (`resource_bookings.admission_id`) and, when it has none of its own, the
  places its registration holds without a ticket binding — the rule the
  attendee list applies to its Seat column (`admission_seats`,
  `admission_registration_seats`, #103), so the plan and the list never name
  different places for one guest; those are flagged `fromRegistration` and the
  panel says they are the registration's, not the ticket's. A *person's* places
  are decided as the occupancy overlay decides who holds a place
  (`PlanConsoleReader::occupancy()`): a ticket-bound booking is the ticket
  holder's, any other the claim's registrant's — a team's highlight is exactly
  what the plan view shows as theirs. A ticket or person the event does not know
  (another event, another brand, nobody) is an entry with no places, never an
  error and never a hint that it exists elsewhere; a place that left its plan
  is not listed; an operator reservation is nobody's seat.

## The public seat plan block (D-RES-07)

A visitor to a brand's page sees one plan of one event, read-only: which
places are free, taken or not available, in the categories' colours, with an
accessible list of every place; a signed-in ticket holder also sees their own
place and the way to the booking picker. **One plan per block** — several
floors are several blocks.

**The block.** `Blocks\PublicSeatplanBlock`, key `public-seatplan`, module
`resources` (gateable: a brand with the module off neither offers nor renders
it), registered from `ResourcesServiceProvider::registerBlockTypes()`. The
stored payload is `PublicSeatplanBlockData { eventId, planId, showLegend,
showStations, showAnnotations }`; `resolve()` returns
`PublicSeatplanResolvedData` — the plan's name and floor, the three switches
and the addresses of the three answers below — never geometry or a count, so
the block is small enough for the page composition cache and the guest page
cache and costs nothing in SSR. It is `ViewerIndependent` (Platform's block
contract, D-PLT-15): the shared rendering holds nothing of the viewer, and
the viewer's own seat is a client fetch. It implements `ProvidesEditorContext`:
the editor gets the brand's published plans, each with whether its event is
listed yet, and offers those of the chosen event.

**What resolves.** Only a *published* plan of an event that may be *named*
publicly, in the page's brand: out of `Draft`, `public` rather than
`unlisted`, not archived — the listing rule `/shop` owes
(`ResourceEventWindow::scopeListedPublicly()`, `PublicSeatplanReader::
openPlan()`). A draft, unlisted, archived or foreign event, an unpublished,
unknown or mismatched plan resolve to `found: false` and the component renders
nothing; the endpoints answer the same 404 for all of them. The listing state
is Resources' own projection of Event's events (ADR-0004), backfilled once from
`events` by the migration.

**The two public answers** (`PublicSeatplanController`, `lean` group: no
session, no cookie, no account, so a guest page that holds the block stays
cookie-free and cacheable). Both are one cached JSON string each, in the
event's `seating:{event}` scope of `BrandCache` (stale-while-revalidate with
one refill, so 10k viewers are reads of two strings), with the body's MD5 as
ETag so a returning browser's `If-None-Match` is a 304, and `Cache-Control:
public` (they opt out of the group's `no-store`):

- **The plan** — `PublicSeatplanData { eventId, plan: PlanViewData,
  categories }`; fresh five minutes server-side, two in the browser, bumped at
  once by `Observers\InvalidatePublicSeatplan` when a plan or a category is
  saved or deleted (publish, withdraw and import all end in a model save) and
  by `ProjectEventWindow` when the event's listing changes. The document is the
  **public subset** (`Support\PublicSeatplanDocument`): a whitelist by kind —
  zone, group, place, fixture, annotation and station, an inactive station
  never — and by field — each element is rebuilt without the editor's
  bookkeeping (lock, generator origin, "moved by hand", a group's layout and
  label schema, layer). The rows are the console's (ADR-0090): the public
  document has none and the answer does not even carry the `seatRows` and
  `seatRowId` keys. No background (a media id of the library), and the
  categories are those the plan's places use, without their description.
  Whether stations and annotations are *shown* is the block's switch, applied
  in the browser.
- **The occupancy** — `PublicSeatplanOccupancyData { eventId, planId, places }`,
  `free | occupied | blocked` per place (`Enums\PublicPlaceState`), derived
  from the picker's own three-second shared map
  (`ComputePlanAvailability::publicStates()`, same cache entry, one
  computation per event for both audiences), ten seconds in the browser. A held
  place reads as occupied; **no registration, claim, admission or user id** is
  in the body (`PublicSeatplanEndpointTest` pins it). The listing check runs
  when an entry is built, not on every read, and a refusal builds nothing, so
  guessing ids neither reads much nor fills the cache. The body also says
  `namesEnabled` (the event's switch alone) and `names` (see below).

**Names on the seats** (F2c, D-RES-08, ADR-0089). Two consents, both off by
default: the event's (`events.seat_names_public`, the organizer's checkbox in
the event editor, projected into `resource_event_windows.seat_names_public`)
and the person's (`users.show_seat_publicly`, a checkbox on the profile
settings, projected into `resource_seat_people`). A place is named only when
**both** are in, its booking is **confirmed** (a hold lapses and names nobody),
and the person has a handle. *Who* is on a place is the organizer's plan view's
rule (`PlanConsoleReader::occupancy()`): the ticket's holder, else the claim's
registrant — so a ticket handed to a friend names the friend and the buyer's
consent is not the friend's; an orga reservation is never named. What is
printed is the **handle** (`PublicSeatNameData { username, profileUrl }`,
ADR-0065): never the display name, the e-mail or an id; a person without a
handle has no entry at all, never a placeholder. `profileUrl` is `/u/{username}`
only while Community is active for the brand and the profile is one a visitor
with no account may open (`Platform\Users\OpenableProfiles` asked for no
viewer — the answer is shared, so it is the guest's), else null; a signed-in
viewer's own links come from the seat card's endpoint (below).
`Support\PublicSeatNames` builds it in the same cache entry as the occupancy,
under the same TTL, so a name cannot outlast the seat it belongs to, and with
the event's switch off nothing about who sits where is even read. The block's
props, the plan answer and the page cache never carry a name.

*Invalidation.* The names sit in the cached occupancy string of
`seating:{event}`, so every change of what may be printed bumps that scope
after commit: the event's switch (`ProjectEventWindow`), a person's opt-in,
withdrawal or new handle (`ProjectSeatPerson`), an erasure (the GDPR handler
and `ForgetAnonymizedSeatPerson`, tombstoning first) and an account merge. The
next read rebuilds the entry; nothing waits for the TTL, and the old string is
unreachable because the key carries the scope version. The longest a
withdrawn name can outlive that is the occupancy answer's browser/proxy
`max-age` of ten seconds, the same bound a withdrawn plan has.

**The viewer's own seat.** `GET /my/seatplans/{event}/{plan}` (`auth`,
`private, no-store`) → `MySeatplanData { placeIds, pickerUrl }`: the occupying
bookings, on that plan, of the claims the viewer is registrant of and of the
tickets they hold or manage (`MyEventSeatClaimsQuery`,
`MyEventSeatTicketsQuery`), and the per-ticket picker of their first ticket —
else the registration-level picker of a claim the read model has no ticket for.
A person with nothing for the event gets an empty list and no link; an
unpublished or unknown plan is a 404. The block asks only when the page's
`auth.user` is set, shows the place as `mine` (a check badge, not colour
alone), says "Your place: …" in a polite status and links "Go to the seat
picker".

**The client.** `components/blocks/PublicSeatplanBlock.vue` fetches after mount
(`components/plan/usePublicSeatplan.ts`: plan and occupancy in parallel, the
viewer's seats best-effort, a 404 as "not available right now", a failure with
a retry), draws `SeatPlanScene` with `readonly` in plan orientation (no
rotation controls), a key (`PublicSeatplanLegend.vue`: categories and place
status with counts, every state a word beside a swatch that differs in
pattern), a summary line ("12 of 300 places are free"), a "Refresh" button and
the time of the answer — **no polling**: the occupancy is as of the page view.
The pure rules (what a block shows, the state map, the counts) are
`components/plan/publicSeatplan.ts`. A mobile visitor keeps the page's
scrolling: the scene's `readonly` mode leaves the wheel to the page unless Ctrl
or Cmd is held and the plan takes touch gestures only once zoomed in. The
alternative to the picture is `PlanListView` without a claim: the same
zone → group → place tree as plain list items with state and category as text,
behind a "Show as list" button before the picture. A blocked place is
cross-hatched (`seat-blocked`), a taken one hatched.

**The seat card** (D-RES-16, D-RES-17, D-RES-18, ADR-0093). A click or tap on a
place — Enter or Space on a focused one, or the label of a place in the list —
opens a card: the place's label and category, its state (Free, Taken,
Unavailable, Yours, or "Blocked by row ticket"), the handle of whoever has it
when the occupancy names the place (so only under the event's switch **and** the
person's opt-in, ADR-0089; otherwise a taken place is just "Taken"), and for a
place of a booked row "Row ticket" with the row's label and the buyer's group
name (the name only under the event's switch, D-RES-14), plus the handle of a
picked seat. It is built in the browser from the answers the plan is drawn from
(`publicSeatplan.ts`: `seatCardOf()`), holds nothing of its own and so says no
more than the tooltip and the list. `PublicSeatCard.vue` is a popover anchored
at the place from the `sm` breakpoint (640 px) up and a bottom sheet below it;
`PublicSeatCardBody.vue` is the content they share. Both close on Escape, on the
close button and on a press outside, and give the focus back to the element they
were opened from. The scene's `inspectable` mode (`SeatPlanScene`, with
`readonly`) makes the places keyboard-reachable with a roving tab stop
(`usePlaceKeyboard.ts`: one place in the tab order, arrow keys to the neighbour
on screen via `placeNavigation.ts`, Home and End, a focus ring drawn in the
scene) and turns the image into a group of buttons; `PlanListView` with
`inspectable` puts a button on each label. The console's `PlanPlaceDetails` is
unchanged.

- *The row label* (D-RES-17). `PublicRowBlockData` has `rowLabel`, read by
  `Support\PublicRowLabels` in two batched reads (the blocks' claims' row ids,
  then the rows' labels) and printed whatever the names switch says: a booked
  row's label is public, an unbooked row is never named, and the plan document
  still carries no `seatRows`, no `seatRowId` and no label.
- *The profile link per viewer* (D-RES-18). The shared occupancy keeps its
  guest links. A signed-in viewer's browser asks `profile-links` for the handles
  on the card (`Support\PublicSeatProfileLinks`, `PublicSeatProfileLinksController`,
  request `PublicSeatProfileLinksRequestData`: at most 25 handles of at most 64
  characters; answer `PublicSeatProfileLinksData { links: handle => "/u/handle" |
  null }`, `private, no-store`) and its answer replaces the guest link for those
  handles. The rule is `OpenableProfiles::among($ids, $viewer, …)` — the attendee
  list's: public, brand members, the same confirmed event (ADR-0052), a profile
  hidden by moderation never, nothing while Community is off. **It answers only
  for handles the plan's cached occupancy already names** (it reads them from that
  entry, not from a lookup), and a handle that is not there is absent from the
  answer rather than null, so it reveals no one the public payload does not. A
  handle two `resource_seat_people` rows claim is ambiguous and gets null. The
  client (`usePublicSeatplan.requestProfileLinks()`) asks once per handle per
  occupancy, never as a guest, keeps the guest link on any failure and
  forgets the answers when the names are replaced.
- *The same rule in the list view* (D-RES-19, 0.35.4). While the list is open the
  block asks the same endpoint for every handle on it — the open card's handle
  first — and `viewerSeatNames()` puts the viewer's answer on the list's names
  by the rule the card uses (`seatCardProfileUrl()`: the answer replaces the
  guest link, `null` included; no answer, the guest link). The endpoint takes 25
  handles a call, so `requestProfileLinks()` asks in chunks of
  `PROFILE_LINKS_CHUNK` (25), one after the other; a failed chunk (429 included)
  ends the chain, keeps the guest links and frees its handles and the unasked
  ones to be asked again when the list is opened again. A refresh that replaces
  the names asks again for the list's handles and for the open card's, which the
  card had not done before. No server change: the endpoint, its limit of 25 and
  its throttle (60 calls a minute) are as D-RES-18 made them; a list of more than
  1,500 named handles would meet the throttle and keep guest links for the rest.
  Tests: vitest for `viewerSeatNames()`, `requestProfileLinks()`'s chunks and
  failures (`usePublicSeatplan.test.ts`) and the list through the block
  (`PublicSeatplanBlockCard.test.ts`).
- Tests: `PublicSeatProfileLinksTest` (visibility matrix, omitted handles, switch
  off, consent withdrawn, ambiguity, validation, headers and no identity, query
  count, throttle), `RowDisplayPublicTest` (the label, one query), vitest for
  `seatCardOf()`, the scene's keyboard and tap, the list's button and the card
  through the block (`PublicSeatplanBlockCard.test.ts`).

**On an ended event's own page.** Resources contributes
`resources/EventSeatplansSection` to Event's `event.landing.after` slot: every
published plan of the event, oldest first, each drawn by this block, above the
photos. It renders nothing until the event has ended
(`ResourceEventWindow::hasEnded()`: concluded, or past `ends_at`, and never when
cancelled), because a page that is still selling keeps its plan on the picker.
It owes the listing rule above: an unlisted event, reachable by its link, shows
no plan. The props are the block's own (`PublicSeatplanReader::endedEventPlans()`)
and are read per request like every slot, so the query selects no `document`.

`ended` on the plan answer (`PublicSeatplanData`) tells the client, on any page
the block stands on: the summary says how many places were taken, the key and
the summary disappear when none were, and there is nothing to refresh. It is on
the answer rather than in the props because it flips on the clock. Places of a
past event are marked taken the same way as any other, with an operator
reservation (`ReservePlaceForOperator`), which names nobody.

**Not here.** Real names, e-mails, teams or tournament status of the people on
the seats (the handle is the one thing said of them), a switch per block or
per plan (the endpoints know no block; the switch is the event's), several
plans in one block,
choosing or booking a seat on the public page (the picker stays in the
purchase flow), rotating the public plan, a card on the console's plan (its own
panel stays).

## Row tickets (planned for 0.35.0 — ADR-0090)

Decision log Round 12 (D-REG-27 … D-RES-14), design
`docs/superpowers/specs/2026-10-22-row-tickets-design.md`, slices in milestone
0.35.0 (#610 … #615). The rows are built (#610), and so are the checkout's
row hold with its confirmation, expiry and race probe (#612), the seats inside
the row with the moves and the organiser's tab (#613), the reminders and the
organiser's lists (#614) and how a booked row is displayed (#615) — "As built"
below; this section says what the module is with all of them.

- **Rows** (D-RES-09, D-RES-11; built in #610). The editor's "Form row" turns
  any selected places into a `seatRow` of the document (label, groups-only); a
  place is in at most one row and may also be in a layout group. `SavePlan`
  projects rows into `resource_seat_rows` and `resources.seat_row_id` /
  `seat_row_position` (natural ref order). A save that would add to, take from,
  delete, block or recategorise a *booked* row is refused without a `release`
  resolution: a row ticket is moved, never thinned.
- **Row claims** (D-REG-27, D-RES-10). A row ticket's seating grant carries a
  size range; its claim holds **every place of one completely empty row**, one
  booking per place under `resource_bookings_no_overlap`, and its `quantity` is
  the row's seat count — more places than admissions on purpose. The checkout
  takes the smallest fitting empty row through `Platform\Seating\RowSeating`
  (`HoldRowForRegistration`: `SKIP LOCKED` on the row, all-or-nothing in a
  savepoint, a clocked hold of 30 minutes that `resources:expire-holds`
  expires per claim, no clock on a type with approval); confirmation
  confirms it or takes a row again, a deferred settlement (bank transfer or
  the entrance, ADR-0071) confirms it too, and only the registration's end
  releases it — rejection, withdrawal, or an unpaid order an operator cancels
  by hand from Commerce's lists, which the pending list of row tickets links
  to. Moving a
  row (`MoveRowClaim`, the buyer's switch or the organiser's move) maps picks
  by position and corrects the quota through `Platform\Seating\SeatUnitLedger`.
  `AssignPlacesToRegistration`'s re-pick refuses a row claim.
- **Seats inside the row** (D-RES-12). Only a ticket's holder picks (or an
  organiser), only in the claim's row; a move or a given-up seat re-holds the
  place unbound, so the row never has a free place. Organisers swap holders
  and move rows from the seat assignment page.
- **Reminders and the lists** (D-RES-13; built in #614, "As built" below):
  `resources:remind-row-seats` at 09:00 event time 7 days and 1 day before the
  start, to unpicked holders and to a buyer with tickets not handed out; an
  organiser list of the tickets without a seat and one of the open row tickets.
- **Display** (D-RES-14; built in #615, "As built" below). A row claim's places read `blocked` on the public
  plan, with `rowBlocks` in the cached occupancy (and, since D-RES-17, the
  row's label on each block); hover "Blocked by row
  ticket" and, only while the event's seat-names switch is on, the group name
  and, for a picked seat, the handle ADR-0089 allows. An unbound row seat names
  nobody (ADR-0089 §2 narrowed); the console always shows the group name and
  the holders' real names. The group name (`resource_claims.group_name`, 40
  characters, no word filter) is set by the buyer until the event starts;
  organisers edit or clear any. Booking events carry
  `seatRowId`/`seatRowLabel` for Admission's tickets and check-in.

### As built: the checkout's row hold (#612)

- **The contract.** Platform's `Seating\RowSeating` is bound here by
  `Seating\ResourcesRowSeating`, gated per brand at call time (a brand without
  the module has no rows: none fit, none is taken — Platform's `NoRowSeating`
  says the same). `fittingRows()` counts through `Support\FittingSeatRows`;
  `holdRow(RowHoldRequest)` dispatches `HoldRowForRegistration` as
  `resources:row-hold` and answers `RowHoldResult` (claim, row, label, seat
  count, hold deadline) or null.
- **Which rows fit** (`FittingSeatRows`, D-RES-10): rows of the event's
  published plans, not dissolved, with a seat count in the grant's range,
  every live place published, unblocked and in one of the grant's categories,
  and no place with an occupying booking overlapping the event window — a seat
  of another ticket, an operator's reservation or another row's hold rules the
  row out. Groups-only rows are offered. First fit, **smallest fitting row
  first**, then plan, the row's zone and the natural order of the label.
  Emptiness is the bookings', not the claims': a row whose hold ran out is
  free for the next buyer even while the expired claim still names it.
- **The hold** (`HoldRowForRegistration`, in the submission's transaction, as
  its own savepoint): the row claim is created (`pick`, the grant's
  categories and range, `unplaced`), then `Actions\Concerns\TakesSeatRows`
  takes a row — the candidate locked `FOR UPDATE OF resource_seat_rows SKIP
  LOCKED` (a row another checkout or a plan save holds is skipped, never
  waited for), re-checked under the lock (`emptyMembers()`), every place held
  in **ascending id order** inside a savepoint with `holdMinutes` (the
  request's clock or none). A `23P01` on any place rolls the savepoint back —
  never half a row — and the next candidate is tried, five rows at most. Then
  the claim is `placed`, names the row and holds its seat count;
  `SeatClaimCreated`, `SeatClaimPlaced` and the `ResourceBookingHeld`s go out
  after the commit. No row: the savepoint rolls the claim back, the answer is
  null and nothing is written.
- **Deadlocks** (design §6.3). A `40P01`/`40001` is not caught: Laravel
  rethrows it as `DeadlockException` through every level without returning to
  a savepoint, and the transaction is aborted. `HoldRowForRegistration`
  records `ResourceBookingRefused` (`deadlock`) and the row metric through
  `AfterSettlement` — delivered once the outermost transaction has rolled
  back — and rethrows; Registration's controller answers "please try again".
- **Confirmation** (`ConfirmRowClaim`, before `CreateSeatClaims` in both
  fulfilment listeners): the held places are confirmed (clock cleared);
  already confirmed adds nothing; a place past its clock or released means
  the rest is released (`row_retaken`) and a row taken again without a clock —
  the same row if it still fits, else the first fitting one — a different size
  through `SeatUnitLedger` (`changeId` = the claim id), a refusal rolling the
  re-take back. Without a row the claim stays `unplaced` with `confirmed_at`
  set: `UnplacedClaimsQuery` lists it first, `resource_row_claims_without_row`
  counts it and `KonventixRowTicketWithoutRow` fires. A confirmation that
  finds no claim (an import) creates the row claim and takes a row. A row
  grant never becomes a plain claim (`CreateSeatClaims` skips it).
- **Expiry** (`ExpireResourceHolds`): a row claim's held places past their
  clock are released together, one transaction per claim (claim locked first,
  then its held places), and the claim goes back to `unplaced`, keeping
  `seat_row_id`. The cart's own end (`CartLineExpired` → `RegistrationCancelled`)
  usually comes first and releases through the ungated listener.
- **Lock order.** A seat row is only locked without waiting; every
  multi-place writer inserts in ascending id order (`FulfilResourceClaims`
  too: it chooses in natural order and holds each batch by id); quotas are
  locked last (Registration's #454).
- **The probe.** `resources:probe-seat-race --row=<seatRowId> --workers=N
  --singles=K` races N row takers (each the checkout's hold narrowed to the
  row, inside a transaction of its own) against K single picks of the row's
  places, all started at one instant with a little jitter; it holds when there
  is exactly one row winner with every place and no single winner, or no row
  winner, no place is booked twice, no row claim holds part of the row, and
  the claims match their bookings. `SeatRaceProbeTest` runs four plus two.

### As built: how a booked row is displayed (#615)

- **The public plan** (`Support\PublicSeatplanReader::buildOccupancy()`, one
  cached entry with the states and the names). A place a row claim holds,
  **held or confirmed**, is `blocked` in `places`
  (`ComputePlanAvailability::publicStates()`; the shared map carries the
  claim's id as an internal key, never an answer) and `rowBlocks:
  list<PublicRowBlockData { placeIds, groupName, rowLabel }>` says which blocked places
  are one row ticket's, one block per claim, in place-id order. **With the
  event's seat-names switch off `groupName` is null and
  `resource_claims.group_name` is not even read**; with it on the name is there
  once the claim's places are confirmed (`PublicSeatNames::groupNamesOf()`, the
  one read). The booked row's label (`rowLabel`, D-RES-17, ADR-0093) is there
  whatever the switch says, read by `Support\PublicRowLabels`; no claim,
  registration or user id, no seat count —
  the public document stays without rows. The picked seats of such a row may
  carry a handle like any occupied place (ADR-0089: switch on, holder opted in,
  confirmed, a handle): `PublicSeatNames` names a seat's **bound ticket's
  holder**, never the registrant of a row claim — an unpicked seat, or one bound
  to a ticket nobody holds, names nobody (ADR-0089 §2 narrowed by ADR-0090).
  The client words the hover "Blocked by row ticket", then ` · Clan XY`, then
  ` · @handle`; with the switch off only the first part (`publicSeatplan.ts`
  `rowBlockTitles`), in the list as the state text with the handle on its own
  line, the legend as "Blocked by row ticket (n)".
- **The viewer's row.** `MySeatplanData::$rowPlaceIds` is the whole row of the
  row ticket the viewer bought or holds a ticket of (found through their own
  claims and tickets only); `placeIds` stays the places **bound to a ticket**
  of theirs — an unpicked place of the row is not claimed as theirs. The block
  outlines the row (`PlanPlacesOutline`, a solid accent outline with "Your row"
  as text) and says so in a line.
- **The picker** (`ComputePlanAvailability::handle()`). Two new
  `PlaceState`s, only the picker's map produces them: `row-reserved` for a
  place a row ticket's claim holds (to everybody who does not own it) and
  `groups-reserved` for a free place of an empty groups-only row, to a single
  ticket (a row ticket may take it); a seat a single already holds in a row that
  became groups-only stays `booked`. The scene draws both as blocked, the
  words are "Reserved for a row ticket" / "Reserved for groups". Whether a
  single may *pick* there is the pick Actions' rule, not this map's.
- **The console** (`PlanConsoleReader::occupancy()`). `PlanOccupancyPlaceData::
  $seatRow` — the row's id and label, the group name (always, whatever the
  public switch says), the claim and `picked` (the booking is bound to a
  ticket) — on every place a row claim holds. The occupant is the holder of the
  bound ticket; an unpicked place names nobody ("Seat not picked", never the
  buyer — who bought the row, not that seat). The plan view draws these places
  blocked and outlines each booked row (`PlanRowOutlines`: label, state and the
  group name as text); the hover is "A-1: Reihe 3 · Row ticket · Clan XY · Anna
  Beispiel", the details panel says the same and offers an organiser with
  `book-on-behalf` the group name field (`seatRow.canEditGroupName`).
  `SeatLocationReader` follows the same rule for the check-in desks: a ticket
  with a seat gets the seat and its row (`LocatedSeatData::$row`), a holder who
  has not picked gets the row alone with every place of it to ring, and a
  buyer's unbound row places are never "their seats".
- **The group name** (`Actions\SetRowGroupName`, `resource_claims.group_name`).
  Plain text, trimmed, 1 to 40 characters (an empty value clears it), no
  control characters, line breaks, tabs, format characters (bidirectional
  overrides, zero-width joiners) or line/paragraph separators, valid UTF-8; **no
  word filter** (the chat has none; length and the organisers' moderation are the
  control). Written by the claim's registrant **until the event window starts**
  (`ResourceEventWindow::hasStarted()`), or by an organiser with
  `book-on-behalf` inside their console scope at any time, to change or clear
  any name; only a row ticket's live claim has one. The write locks the claim,
  and a change bumps the event's `seating:{event}` scope after the commit, so
  the next read shows it. `ResourcesGdprHandler` exports it and clears it with
  the registrant (which also drops the cached answers of their events).
  "Meine Registrierung" carries it as `RowGroupNameSlot` (until the event
  starts, then as text), the plan view's details as the organiser's field.
- **The events.** `ResourceBookingHeld`, `Confirmed`, `Released` and
  `Standing` carry trailing, nullable `seatRowId` / `seatRowLabel`
  (`Support\PlaceSeatRow`); Admission projects them into `admission_seats` and
  `admission_registration_seats`, and `resources:replay-seats` backfills.
  Admission words them (`Support\SeatWording`, `TicketSeats`): "Reihe 3, Platz
  4" for a seat picked in a row, "Reihe 3 – Platz noch nicht gewählt" for a
  ticket of a row ticket whose registration holds one whole named row unbound —
  on the ticket page, in the PDF, in the attendee list (and print and export)
  and in the manager's rows; the desk's `SeatLocatorPanel` says the same and
  rings the row. A registration whose unbound places are not one named row
  keeps the list of places as before.

### As built: the reminders and the organiser's lists (#614)

- **The sweep** (`Actions\RemindRowSeats`, system actor `resources:row-reminders`,
  `resources:remind-row-seats` every quarter hour at 6/21/36/51, `withoutOverlapping(15)`).
  `Support\RowReminderClock` is the clock: 09:00 on the event's own clock (the
  window's `timezone`), seven and one calendar days before the day the event
  starts on, the days subtracted from the date as the organiser wrote it so the
  hour holds across a clock change; of the two mornings already past only the
  **latest** counts (an outage does not send both), none from the start on.
  Windows that are cancelled, archived, without a zone or whose brand has the
  module off are skipped.
- **Whom** (`Support\RowReminderRecipients`). For each claim that holds a row
  (`placed`, a `seat_row_id`, a row claim — single claims are never reminded)
  the live tickets without a seat (`Support\UnseatedTickets`: not revoked, no
  occupying booking bound to them): each **holder** with the number of their
  tickets to seat (the first opens `resources.admission-seat.show`), and the
  **buyer** with the number of unseated tickets that have no holder (a link to
  `registration.mine.show`); somebody who is both is one recipient. Only tickets
  unchanged since the stage's morning count (`resource_admissions.updated_at`), so
  a ticket handed out or a registration confirmed after the morning waits for the
  next stage instead of being mailed at once. A ticket exists only for a confirmed
  registration (ADR-0071 point 3): an unpaid transfer has none and gets no
  reminder, a cancelled registration's claim is `released`.
- **Once** (`resource_row_reminders`, unique `(claim_id, user_id, stage)`). The
  claim is locked, the recipients recomputed under the lock, the receipts written
  and committed, then the mails queued (`Support\RowSeatMails`, transactional,
  no topic, correlation key `row-seat-reminder:{claim}:{stage}`); a send that threw
  deletes its receipt (the next tick retries), a refusal (no address) keeps it.
  `RowSeatReminderSent` counts `resource_row_reminders_total`.
- **Mail.** `resources.row-seat-reminder` (payload `RowSeatReminderMailData`:
  recipient name, event name and start on its own clock with the zone, row
  label, group name, `seatsToPick`, `notHandedOut`, `pickUrl`, `ticketsUrl`;
  two optional paragraphs, de/en) and `resources.row-seat-unpicked` (payload
  `RowSeatUnpickedMailData`; registered here, **sent by #613's `MoveRowClaim`
  through `RowSeatMails::sendUnpicked()`** to each holder whose seat has no
  counterpart in the new row). Resources' first `registerMessageTemplates()`.
- **The projection** (`resource_claims.awaiting`, `awaiting_since`,
  `settlement_due_on`): `HoldRowForRegistration` writes `approval` for an
  application and `invoice` for a hold with neither clock nor approval (a free
  type confirms in the same transaction and clears it); `ProjectRowClaimAwaiting`
  carries it on through `SetRowClaimAwaiting` (see Consumes). `settlement_due_on` comes from Registration's
  `RegistrationAwaitingDeferredSettlement.dueOn`. Known limits: the deferral is
  announced once, so a payer who switches provider afterwards leaves the list on
  the first one; an approved registration whose payment is still to come online is
  not listed (the order sweeps end it by themselves), nor is an approved invoice
  type that still waits for its payment.
- **The lists** on the seat assignment page (`SeatAssignmentAdminController::index`
  props `unpickedRowHolders`, `pendingRowTickets`; tabs in `Unplaced.vue`, panels
  `UnpickedRowHoldersPanel.vue`, `PendingRowTicketsPanel.vue`, tab strip
  `SeatAssignmentTabs.vue`; the strip appears once there is a row ticket to look
  at). `UnpickedRowHoldersQuery` (`view-resources`): one line per unseated ticket
  of a placed row claim — row, group, holder or "not handed out", buyer, the last
  reminder to the person who was asked (holder, else buyer), filter by row.
  `PendingRowTicketsQuery` (`view-resources`): every non-released row claim with
  `awaiting` set — row, seats, group, buyer, reason, the transfer's due day (overdue,
  computed on the brand's calendar, first), since — with a link to the registration
  (`registration.view-registrations`) and to Commerce's hand-cancellation lists:
  `admin.orders.index` narrowed to the event's awaiting bank transfers
  (`commerce.view-orders`), `admin.events.pos.index` for the entrance
  (`commerce.book-manual-payment`). `Support\RowTicketListsReader` builds the Data
  (`UnpickedRowHolderData`, `PendingRowTicketData`); **nothing on either list cancels
  or assigns anything**.
- **GDPR and merge.** `row_reminders` is exported and deleted with the subject;
  an account merge moves the receipts to the survivor (the closed account's
  duplicate of the unique key is dropped).

### As built: seats inside the row, moves and the organiser's screens (#613)

- **A holder picks** (`AssignPlaceToAdmission` on a row claim, D-RES-12). In
  `registrant` mode only the ticket's holder — `authorize()` and `handle()`
  both refuse the buyer for a ticket somebody else holds and anybody for a
  ticket not handed out; `operator` mode as before. `EligiblePlaces` keeps a
  row claim to its own row (none while it holds no row), and only a place the
  claim holds **unbound** is free: the rebind is the pick, a place bound to
  another holder is refused (the swap is the organiser's). The claim must be
  `placed` with a row. Moving re-holds the old place unbound first, giving up
  does the same, and picking the own place again changes nothing — the row
  never has a free place, and the cap is never reached by a pick.
- **Unbinding** (`UnbindRowSeat`, system-only): release plus a fresh hold
  of the same place for the same claim without `admission_id`, same interval,
  confirmed if the old one was, in one transaction, claim locked first. Every
  path that takes a seat away from a ticket of a live row claim goes through
  it: the holder's move and give-up, `ReleaseSeatForOperator`, the cleared and
  moving tickets of `PlaceClaimForOperator`, and `AdmissionRevoked`. An
  unbound place of a row cannot be released by hand ("move the whole row").
- **Paths that would thin a row.** `AssignPlacesToRegistration` refuses a row
  claim whole ("a row ticket is moved, not re-picked") — the picker's post,
  the console's registration-level path and `resources:assign-place` with it.
  `TransferResourceBooking` moves a holder's seat only onto another unbound
  place of the same row (through the pick's rebind) and refuses anything
  outside it; `SeatAssignmentReader::bookingOptions()` offers exactly those
  places. `PlaceClaimForOperator` takes ticket rows inside the row only,
  unbinds every ticket that moves or is cleared before it seats them again
  (so two holders trade in one save) and never drops an unpicked place.
- **Singles stay out** (D-RES-11): `EligiblePlaces` drops for a single claim
  every place of a groups-only row and of a booked row (`RowBookings`'
  definition: a row claim naming it that is not released), and the picker's
  availability says so with #615's states: a groups-only row's free places
  `groups-reserved`, a held row's places and the free places of a row an
  expired row claim still names `row-reserved` (`ComputePlanAvailability`'s
  shared map carries the latter as entry 6, read with a default). A row
  claim's per-ticket picker reads its own row only: the ticket's seat `mine`,
  unbound places `free`, another holder's `booked`, a place another row ticket
  holds `row-reserved`, everything else `unavailable` unless occupied.
- **Moving a row** (`MoveRowClaim`, the outermost transaction, `attempts: 3`).
  The target row `FOR UPDATE NOWAIT` (busy → "being booked right now"), then
  the claim; the target must be completely empty and whole under the lock
  (`FittingSeatRows::emptyMembers()`) on a published plan of the event. The
  **buyer** (`registrant`) moves after confirmation — Admission has issued
  the tickets (`resource_admissions`); a deferred payment has none yet — and
  before the event window starts, into a row of the type's size range,
  groups-only or not. The **organiser** (`operator`, `book-on-behalf`, console
  scope) moves any time, down to the number of people (the tickets, or the
  range's minimum while none exist) and without an upper bound, also a row
  ticket without a row (R1). A row still on its checkout clock is not moved.
  Every old booking is released (`row_moved`), then every target place is held
  in ascending id order inside a savepoint, the place at position *p*
  (`seat_row_position`, then ref and id) bound to the ticket that sat at
  position *p* of the old row, confirmed if the old row was; a lost race rolls
  everything back. The claim takes the row and its seat count, and
  `SeatUnitLedger::adjust()` (change id = the move's own ULID) is asked when
  the size changes or the claim had no row — a refusal rolls the whole move
  back. After the commit `RowClaimMoved` (metric, mail), `SeatClaimPlaced`
  and, for the organiser, `SeatAssignedByOperator` and `operator_changed_at`;
  the buyer's own move clears it.
- **The holders it unpicks are told**: `NotifyHoldersOnRowClaimMoved`
  (ungated) sends #614's `resources.row-seat-unpicked` through
  `RowSeatMails::sendUnpicked()` (the old and the new row's label, the
  ticket's picker on the brand's host) to each holder of a ticket whose
  position the new row lacks; a ticket without a holder has nobody to tell.
- **Swapping** (`SwapRowSeats`, `book-on-behalf`): two tickets that both sit
  in the row trade places crosswise in one transaction — both released, then
  held again in ascending place id order. A holder cannot swap.
- **The organiser's screens.** The seat assignment page
  (`admin/events/{event}/seating/unplaced`) gains a "Row tickets" tab in
  #614's strip (`SeatAssignmentTabs`, shown while the event has a row
  ticket): "Seat claims" as before — a row ticket listed there offers "Move
  row" instead of "Assign seat", and the plan's "Give this place to" leaves it
  out — and "Row tickets" (`RowTicketsPanel`, data from `RowClaimsAdminQuery`
  through `Support\RowTicketsReader`, `view-resources`): per row ticket the
  row and group name, the buyer, "6 people · 10 seats", how many picked, where
  it stands in words (`RowTicketStatus`: held in a checkout until …, waiting
  for approval, for the invoice, for the transfer with its due day and
  "overdue", for the payment at the entrance — #614's `awaiting` projection —
  or no row) and every ticket with its holder or "not handed out" and its
  seat. With
  `book-on-behalf`: the group name field (#615's `RowGroupNameForm`, `PUT
  admin.seating.claims.group-name`, `SetRowGroupName` in operator mode — edit
  or clear, at any time), "Change seats" (`PlaceClaimDialog` in row mode: one row
  per ticket, the row's places, no extra seats), "Swap seats"
  (`RowSwapDialog`) and "Move row" (`RowMoveDialog`: the targets from
  `admin.seating.claims.row-targets` as a radio group, the embedded plan
  under its own surface key `row-move` with the offered rows highlighted).
  The tab's own embedded plan (surface `row-tickets`) offers "Seat a holder
  here…" on a place of a row ticket's row, which opens the row-mode dialog
  with that place on the first ticket without a seat.
- **The buyer's screens.** "Meine Registrierung" (`SeatSummarySlot`) shows a
  row card (`SeatSummaryRowData`: label, seats, people, picks, group name) with
  "Change row" while the buyer may switch, and per ticket "Choose seat" only
  for a ticket the buyer holds (`AdmissionSeatRowData::$heldByViewer`). The
  picker's own route renders `seating/RowSwitch` for a row ticket
  (`SeatPickerReader::rowSwitchData()`): the current row, the empty rows of
  the size range as a radio group with seats in words, the plan with them
  outlined (`PlanRowOutlines`), a tap on a seat of an offered row choosing it;
  the post is `resources.seating.row.store`. The per-ticket picker opens on
  the row's plan and, for a viewer who does not hold the ticket, explains
  instead of picking (`SeatPickerData::$mayPick`). The picker keeps the
  document's `seatRows` and `seatRowId`: both pages draw the rows, and a row
  label is what the buyer is meant to see.

### A closed event's seats are locked for self-service (D-RES-15, ADR-0092, #622)

- **What closes an event.** The lifecycle, nothing else: `concluded`,
  `archived` or `cancelled` (`ResourceEventWindow::isClosed()`). Not the end
  date — a past event that is still `published` is closed by concluding it in
  the console — and not how the event arrived: an imported past event arrives
  `concluded`, an imported upcoming one stays open until it concludes. An event
  never reopens, so any one of the three facts is enough, and the *current*
  state alone must close: `event:replay-details --with-state` re-announces only
  the one lifecycle event of the state an event is in now, so an archived event
  closes on `EventArchived` without a conclusion ever being replayed.
- **The lock is computed, not stored.** There is no `locked` flag on a claim or
  a booking; every guard asks the window at the moment of the change
  (`Support\ClosedEventSeats`), inside the Action's own transaction after the
  claim's row lock. The sentence is one — "This event is over, so its seats can
  no longer change." (de: "Die Veranstaltung ist vorbei, deshalb lassen sich
  ihre Plätze nicht mehr ändern.") — and is what the picker's field shows.
- **Refused: the buyer and the holder** (the Actions' `registrant` mode):
  `AssignPlacesToRegistration` (pick or change a seat at registration level),
  `AssignPlaceToAdmission` (pick, change or give up a ticket's seat, inside a
  row too: the holder's pick, move and unbind), `MoveRowClaim` (the buyer's
  switch of the row, on `seatRowId`) and `SetRowGroupName` (the buyer's group
  name, on `groupName`, with "This event is over, so the group name can no
  longer change."). The refusal wins over every other rule of the Action
  except a released claim; nothing is written, nothing is dispatched.
- **Passing: the organiser and the system.** `operator` mode — the console's
  `PlaceClaimForOperator`, `ReservePlaceForOperator`, `ReleaseSeatForOperator`,
  `TransferResourceBooking`, `SwapRowSeats`, `MoveRowClaim` and
  `SetRowGroupName` as an organiser, `resources:assign-place` — never asks the
  window, because that is how a closed event is corrected ("organisers may
  correct"). So do the system paths that give places back: the releases on a
  cancelled, rejected or reduced registration, `ReleaseBookingOnAdmissionRevoked`
  (an unbind inside a row) and the hold sweep. `ConfirmRowClaim` and
  `HoldRowForRegistration` are the sale's and are not a seat change by a
  participant; whether an event still sells is Registration's rule.
- **The participant's pages.** `SeatPickerData::$eventClosed` makes
  `seating/Pick` show the plan read-only under the sentence (the viewer's own
  seats marked `mine`, no selection, no list, no save form, no availability
  poll; `SeatPickPanel`'s `readonly` drives the scene's read-only mode). The
  row switch (`RowSwitchData`) refuses with the same sentence (`mayChange`
  false, no targets). `SeatSummaryData::$eventClosed` and
  `TicketSeatActionData::$eventClosed` take "Choose / Change / Give up seat"
  and "Change row" off "Meine Registrierung" and the ticket page and print the
  sentence; the "category full" note is not computed for a closed event.
  `RowGroupFormData::$canEdit` is false. The viewer's own answer on the public
  seat plan (`MySeatplanData::$pickerUrl`) is null, so the block offers no link.
  **The public plan itself is unchanged**: a concluded event is not an
  archived one, and the listing rule stays Event's `archived_at`.
- **Rollout.** The migration adds `resource_event_windows.concluded_at` and
  copies, once and read-only from `events` (the precedent of #614 and D-RES-07),
  the closing of every event that is `concluded`, `archived` or `cancelled` by
  state — the stored instant, else `updated_at`, the fallback the replay takes
  too — so a deploy locks them without a manual step. After the deploy run
  `event:replay-details --with-state` once (`docs/operations.md`): it restates
  the same facts from the contract and is idempotent against them.

## Settled questions

- Capacity greater than one: per type, `unit` or `quantity` mode (ADR-0034).
- No-overlap enforcement: a PostgreSQL exclusion constraint over a range
  type (ADR-0020); the suite runs on PostgreSQL.
- Waitlists belong to Registration (D-REG-04); a waitlist conversion is an
  ordinary confirmation followed by a pick.
- Interval granularity: minute-precision half-open ranges; the whole event
  is the degenerate case (D-BATCH-7).
- Transfers follow the registration's amendment rules (ADR-0036); a seat
  belongs to the registration, Umschreibung is not modelled (#16).
- Resources exist per event only (D-EVT-13); floors and templates are
  deferred.
- Where a seat plan lives: in this module as a document behind a typed cast,
  projected into `resources`; element id equals resource id (ADR-0060).
- The organiser's point of view of a plan: a view-only quarter-turn
  orientation of the shared renderer, no mirror, labels upright, pivot at the
  view centre, editor unrotated (D-RES-02); every active station is a
  viewpoint and named views are saved per plan, ad hoc, outside the plan
  document (D-RES-03); the view lives in the URL and, per device, in
  `localStorage` (D-RES-03/04); printing is the browser's (D-RES-06).
- Who may save a plan view: `view-resources` (the capability to look); who may
  change one: its author or `manage-plans`.
- The plan view where the organiser works (D-RES-04, F3c): the same parts in
  embeddings with a view and a device key of their own and no URL; the seat
  assignment's tap asks for the existing placement dialog with the place
  prefilled and writes nothing itself; the check-in desks are slot hosts,
  Resources fills the slot and answers the seats from its own tables (ADR-0003,
  ADR-0004), and a viewer without `view-resources` sees no panel and no error.
- When a registrant picks: after confirmation, never in the registration
  form and never with a hold at submit (operator decision 2026-09-10). The
  one exception from 0.35.0 is a row ticket's row, held by the system at
  checkout on a clock (ADR-0090); nobody picks before confirmation even then.
- The public seat plan (D-RES-07): one plan per block, read-only, occupancy as
  free / occupied / blocked without identity, from cached lazy endpoints and
  never an SSR prop; Resources registers the block itself; the signed-in
  holder's own seat is a client fetch so the block stays viewer-independent.
- The seat plans of an ended event on its own page, through `event.landing.after`,
  with the same listing rule as the block; `ended` on the plan answer makes the
  block speak of what was taken instead of what is free.
- Names on the public seat plan (D-RES-08, ADR-0089): opt-in on both sides,
  default off — the organizer's switch per event and the person's
  `show_seat_publicly` (a consent of its own, not `listed_in_attendees`); the
  handle and nothing else, a profile link only for a guest-openable profile;
  built into the cached occupancy so a name never outlives its seat, and every
  change of either consent bumps `seating:{event}`.
- The seats of a closed event (D-RES-15, ADR-0092): the lock follows the
  event's lifecycle — concluded, archived or cancelled — and uses no clock
  rule and no import rule; it covers the buyer's and the holder's own paths
  (pick, change, give up, row switch, group name) and nothing an organiser or
  the system does; it is computed from the window, never stored.
