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
  zones, groups, places, fixtures, annotations and stations. `resource_plan_versions`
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
- **Two hold kinds** (ADR-0060 narrows the earlier "every hold has a
  deadline"): a *clocked* direct hold carries `hold_expires_at` and is
  released by `resources:expire-holds`; a registrant's seat booking is held
  and confirmed in one transaction and never has a clock.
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
  Event's models.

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
| Public brand pages that embed a seat plan | **Platform** / **Content**. |
| Notifying a holder that a booking expired or a seat was released | **Messaging**. No mail is sent for a plan-conflict release in v1 (operator decision 2026-09-10). |
| Which roles may book on someone else's behalf | **Platform** (per-brand role data, ADR-0013) |
| Raster backgrounds of a plan | **Platform** media library (`MediaPicker`); Resources stores a media id. |

## Public contract (events)

Events are the only way other modules may react to this one (ADR-0004).
Payloads carry ULIDs and scalars — never Eloquent models.

| Event | Emitted when | Payload |
|---|---|---|
| `ResourceBookingHeld` | A provisional hold is placed; nothing irreversible may react to it | `bookingId`, `resourceId`, `brandId`, `eventId`, `resourceTypeId`, `holderType`, `holderId`, `registrationId?`, `claimId?`, `label`, `ref`, `quantity`, `startsAt`, `endsAt`, `holdExpiresAt?`, `admissionId` (nullable, #292 §6.2 — the admission this place seats) |
| `ResourceBookingConfirmed` | A hold becomes firm — **the event other modules act on** (a badge, a bill) | as above plus `confirmedAt`, without `holdExpiresAt`, `admissionId` (nullable, #292 §6.2 — the admission this place seats) |
| `ResourceBookingReleased` | A booking gives its interval back | `bookingId`, `resourceId`, `brandId`, `eventId`, `resourceTypeId`, `holderType`, `holderId`, `registrationId?`, `claimId?`, `label`, `ref`, `reason`, `releasedAt`; reasons `registration_cancelled`, `registration_rejected`, `plan_conflict`, `repicked`, `operator_released`, `expired`, `admissionId` (nullable, #292 §6.2 — the admission this place seats) |
| `PlanSaved` | A plan save committed | `planId`, `eventId`, `brandId`, `version`, `changedPlaceIds` |
| `PlanPublished` / `PlanUnpublished` | A plan reaches or leaves the picker | `planId`, `eventId`, `brandId` |
| `StationChanged` (ADR-0086) | A station appears in a saved plan, comes back, is renamed, retyped, switched on or off, leaves the document, or its plan is published or withdrawn — after the commit, once per station and change; a move or a turn announces nothing. Commerce's pickup point (D-COM-25) is a station with `type = pickup`, offered while `published && active && ! removed`; `resources:replay-stations` announces every live station again for a late consumer | `stationId`, `planId`, `eventId`, `brandId`, `name`, `type` (`checkin\|infopoint\|tournament_desk\|coffee_bar\|pickup`), `active`, `published`, `removed` |
| `SeatClaimCreated` | A confirmed registration with a `seating` grant may pick | `claimId`, `registrationId`, `eventId`, `brandId` |
| `SeatClaimPlaced` | The registrant's places are confirmed | `claimId`, `registrationId`, `eventId`, `brandId`, `placeIds` |
| `SeatClaimReleased` | The claim ended with its registration | `claimId`, `registrationId`, `eventId`, `brandId` |
| `PlaceSupplyChanged` | A category's bookable supply moves for a reason that is not a sale (design §12b, #282): a place blocked/unblocked, or reserved for or released from the organisation — emitted from `SavePlan`'s projection, `ReservePlaceForOperator` and `ReleaseOperatorReservation`, the only places that change these states. `PublishPlan`/`UnpublishPlan` deliberately do not emit it (§13, #282 correction): each snapshots the plan's current unblocked count, and the two snapshots need not match | `changeId`, `brandId`, `eventId`, `resourceTypeId`, `reason` (`blocked`\|`unblocked`\|`reserved`\|`released`), `direction` (`consumed`\|`released`), `places` |

Admission's SPEC once referred to `ResourceBookingCreated`; the settled name is
`ResourceBookingConfirmed` — a hold is provisional and must never reach a badge.

### Internal events (observability only)

Not part of the cross-module contract; other modules must not listen to them.

| Event | Emitted when | Payload |
|---|---|---|
| `ResourceBookingRefused` | `AssignPlacesToRegistration` lost the race for a place (23P01 or 40P01) and wrote nothing | `brandId`, `eventId`, `registrationId`, `reason` (`unavailable|deadlock`) |
| `PlanSaveRefused` | `SavePlan` refused before writing: stale version, invalid document, unresolved conflict | `planId`, `eventId`, `brandId`, `outcome` (`stale|invalid|conflict`) |

## Consumes

| Event | Owning module | Listener and behaviour |
|---|---|---|
| `RegistrationConfirmed` | Registration | `FulfilClaimsOnRegistrationConfirmed`, gated per brand: `resource_claim` grants become first-fit bookings, `seating` grants become one `unplaced` claim each with `registrant_user_id` from the payload; idempotent on `(registration_id, amendment_id null)` |
| `RegistrationAwaitingDeferredSettlement` (ADR-0071 point 4) | Registration | `FulfilClaimsOnRegistrationAwaitingDeferredSettlement`, gated per brand: exactly what `RegistrationConfirmed` does — the one exception to "pick after confirmation". The later confirmation adds nothing (same idempotency key); release paths unchanged |
| `RegistrationAmended` | Registration | `FulfilClaimsOnRegistrationAmended`, the same keyed on `amendment_id` |
| `RegistrationCancelled` | Registration | `ReleaseBookingsOnRegistrationCancelled`, **ungated** (see Activation): every active booking of the registration released with `registration_cancelled`, claims → `released` |
| `RegistrationQuantityReduced` (D-REG-15) | Registration | `ReduceSeatClaimOnRegistrationQuantityReduced`, **ungated** for the same reason: `resource_claims.quantity` drops by the `seating` grants' own quantity (already multiplied by the removed units), and whatever the claim now occupies above that cap is released through `ReleaseResourceBooking` with reason `registration_quantity_reduced` — unattended bookings first, newest first inside each group, so a place bound to a ticket stays and the seats picked earliest are kept. Never the whole claim: the quantity is floored at one, because a reduction always leaves a unit standing and an entitlement of zero would leave the picker with nothing to offer. Idempotent per `resource_claim_reduction_receipts.(claim_id, reduction_id)` — a decrement is not a state a replay converges on |
| `RegistrationRejected` | Registration | `ReleaseBookingsOnRegistrationRejected`, ungated, reason `registration_rejected` |
| `EventCreated`, `EventRescheduled`, `EventDetailsUpdated` | Event | `ProjectEventWindow`, ungated: upsert of `resource_event_windows` by `(brand_id, event_id)` with timezone-aware instants (ADR-0027), name and slug, and on a reschedule moves the event's occupying bookings from the old to the new window (#28); `event:replay-details` backfills existing events |
| `AdmissionRevoked` | Admission | `ReleaseBookingOnAdmissionRevoked`, ungated like the other release listeners (#292 §6.5): releases the booking bound to the admission (`admission_revoked`). A holder change (`AdmissionHolderUnassigned`) deliberately keeps the seat — the next holder inherits it |
| `AdmissionIssued`, `AdmissionHolderAssigned`, `AdmissionHolderUnassigned`, `AdmissionRevoked`, `AdmissionOwnershipAnnounced` | Admission | `ProjectAdmission`, ungated (#292 §6.1): upsert of `resource_admissions` by the admission's own id — registration, event, holder, buyer, state — so the per-admission seat picker knows who may seat a ticket without reading Admission's table; `admission:announce-ownership` backfills rows older than the table |
| `AccountsMerged` (#285) | Identity | `MoveResourcesDataOnAccountsMerged`, ungated, inside the merge transaction: `resource_claims.registrant_user_id`, `resource_admissions.holder_user_id` / `buyer_user_id` and `resource_bookings.holder_id` where `holder_type = 'operator'` move to the surviving account. A registration-held booking names a registration and a plan's `created_by` is authorship: both stay. Writes its own tables directly (design spec Part D4) |
| `DataExportRequested` / `UserDeletionRequested` | Compliance | `ResourcesGdprHandler` via the registry: exports claims, bookings, operator reservations, the plans the subject created and the versions they saved; erasure nulls `registrant_user_id`, `created_by` on plans and versions, and the `holder_id` of the subject's operator reservations |

Resources does **not** listen to Commerce: payment reaches Registration, which
confirms, and Resources reacts to Registration only (ADR-0006). It keeps no
read model of people — a holder is a ULID plus a holder type.

## Surfaces

- **Console** (operator host, `routes/admin/resources.php`): categories
  (`admin/resource-types`), plans (`admin/plans`: index, create, import,
  export, publish, occupancy, operator reservations) and the plan editor
  (`admin/plans/{plan}/edit`, SVG, `SavePlan` through `useHttp` with
  `expectedVersion`; 409 stale, 422 conflicts or invalid). Console code runs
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
- **Slots**: `registration.mine.show` → `SeatSummarySlot` (with a row per
  ticket once admissions exist); `admission.ticket.show` →
  `TicketSeatSlot` (the way into the per-ticket picker, when the viewer may
  act on the ticket's claim);
  `registration.type-editor.seating-fields` → `SeatingGrantFields`;
  `registration.quota-form.categories` (design §12b, #282) → props only, the
  quota console's own category select reads them and renders no foreign
  component; all three carry `module: 'resources'` and no feature.
- **Commands**: `resources:expire-holds` (every minute), `resources:plan-import`,
  `resources:plan-export`, `resources:assign-place`, `resources:replay-seats`,
  `resources:replay-stations`.

## Capabilities

Declared in `src/Enums/Permission.php`; roles that grant them are per-brand
data (ADR-0013), with the module's defaults in
`ResourcesServiceProvider::defaultRoles()` (ADR-0045): `resources.planner` and
`resources.desk`.

- `ViewResources` — view the booking list of an event, including holder ids.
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

Booking one's own places is not a capability: the claim authorises.

**Authorization is ADR-0015 (spec 2026-10-05 Part D; step-3 addendum 2026-10-19).** Writes are authorizing Actions reached through `ActionDispatcher`; reads are `Query` classes under `Queries/`. The console Actions take the capability of the page that offers them and the console-brand row rule (`Actions\Concerns\ChecksConsoleBrand`; system actors and API tokens pass without a console scope, because a token's brand is fixed by `ResolveApiBrand`, unlike Registration and Event whose tokens resolve the scope): `SavePlan` and `UnpublishPlan` `manage-plans`; `ExportPlan` `view-resources` (the plan download of the console, the token API and `resources:plan-export` — plan geometry is no personal data, so the Resource Desk role may download it, #385); `ReservePlaceForOperator`, `ReleaseOperatorReservation`, `TransferResourceBooking` and `PlaceClaimForOperator` `book-on-behalf` (the last also needs `release-bookings` when it releases admissions); `ReleaseSeatForOperator` `release-bookings`. `Actor::can()` resolves brand-team and operator-team grants on the console, so no capability helper of the module's own is left. `AssignPlacesToRegistration` and `AssignPlaceToAdmission` are `Capability::Authenticated` with a row rule on the actor: the claim's registrant (or the admission's holder) in registrant mode, `book-on-behalf` in operator mode, system actors pass; their mode argument still selects the business rules. The booking and claim machinery (`HoldResourceBooking`, `ConfirmResourceBooking`, `ReleaseResourceBooking`, `CreateSeatClaims`, `FulfilResourceClaims`, `ReleaseSeatClaims`, `ReleaseBookingsForRegistration`, `ReduceSeatClaim`, `ShiftEventBookings`, `ExpireResourceHolds`) are inner Actions only the system may dispatch (`SystemOnly`). Readers and helpers are no Actions: `Support\ComputePlanAvailability`, `Support\HasFreePlaceForClaim`, `Support\ClaimAdmissions`, `Support\EligiblePlaces`, `Support\SeatRace` (the race constants and `isRaceFailure()`), `Support\SeatPickerReader`, `Support\BuildRegistrationSeatCard`, `Support\SeatingCategoryOptions`, `Support\BuildSeatSummary` and `Support\BuildTicketSeat` (the participant slot bodies, empty without an actor), `Support\PlanConsoleReader`, `Support\SeatAssignmentReader` and `Support\ResourceTypeConsoleReader` (console relation readers that take a row already proven by a Query and carry no capability) and `Planning\ValidatePlan`. A person's own seat is read through `MySeatClaimQuery` and `MyAdmissionSeatQuery` (`Capability::Authenticated`; a stranger's claim or ticket answers 404); the slot readers render under the authority of their host page and carry no capability of their own. The console reads through `PlansAdminQuery`, `PlanForExportQuery`, `ResourceTypesAdminQuery` (now bounded to the console scope), `SeatClaimsAdminQuery`, `SeatBookingsAdminQuery`, `UnplacedClaimsQuery` and `EventStationsQuery` (`view-resources`: an event's stations, optionally of one type and only those on offer, ADR-0086); the token API finds the event window and the row through Queries carrying the route's capability (`ApiPlanEventWindowQuery`, `ApiTypeEventWindowQuery`, `ManagedPlansQuery`, `ManagedResourceTypesQuery`; the list alone keeps `ApiEventWindowQuery`), so a token without the route's capability gets 403 before 404. The navigation entries "Seating plans" and "Categories" name `PlansAdminQuery` and `ResourceTypesAdminQuery`. Background work runs as named system actors: `resources:claim-fulfilment`, `resources:registration-release`, `resources:claim-reduction`, `resources:admission-revoked`, `resources:event-reschedule`, `resources:hold-expiry`, `resources:assign-place`, `resources:probe-seat-race`, `resources:plan-export` and `resources:plan-import`. Events raised after commit (`PlanSaved`, `PlanUnpublished`, the operator seat events, the seat events) go through `Platform\Authorization\AfterCommit`, which keeps both the dispatching actor and the ambient brand for the listeners. The app-wide guard (`tests/Unit/ArchitectureTest.php`) walks every module, this one included; there is no module list.

## Console dashboard

Two cards and one attention item on the console start page (step-3 addendum §4), each behind a Query with `resources.view-resources`. **Seats of the next event** (`resources.seats`, live, next-event zone, `EventPlanSeatsQuery`): for each brand whose next event — Event answers through Platform's `Dashboard\EventTimeline` — has a published plan, one bar of the places booked, held and free (summed over the event's published plans; blocked places are left out of the bar and named in the caption, as on the event desk's seats card), and below it the seats still without a place, linking to the unplaced page. Unplaced seats are demand, not a share of the supply, so they are a figure beside the bar and not a segment of it. A brand whose next event has no published plan shows no row. **Needs attention** (`Dashboard\ResourcesAttention`, one item per event keyed `resources.unplaced.{event}`, read through `UnplacedClaimsOverviewQuery`): one item per event whose window has not ended and that has claims without a place — the number of claims as the unplaced page lists them, a link to `admin.events.seating.unplaced`; a warning when the event starts within seven days. One grouped query across the selected brands, on `resource_claims (brand_id, event_id, state)`.

## Observability (ADR-0059)

Catalogue in `src/Metrics/ResourcesMetrics.php`, recorders in
`src/Listeners/Metrics/`, gauges in `ResourcesGauges`:
`resource_bookings_total{brand,outcome=held|confirmed|released|expired|refused}`,
`resource_plan_saves_total{brand,outcome=saved|conflict|invalid|stale}`,
`resource_seat_claims_unplaced{brand}`,
`resource_hold_sweep_last_run_timestamp_seconds`. Dashboard row "Seating" on
`konventix-sale`; alert `KonventixResourceHoldSweepStale` (warning, sweep older
than ten minutes; runbook in `docs/operations.md`). The unplaced-claims gauge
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
- **Out of this slice** (wave 2, D-RES-03/04): stations as viewpoints, named
  presets per plan, remembering the last view per device, the read-only
  organiser plan view, the view in the URL, and the embeddings.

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
  view centre, editor unrotated (D-RES-02).
- When a registrant picks: after confirmation, never in the registration
  form and never with a hold at submit (operator decision 2026-09-10).
