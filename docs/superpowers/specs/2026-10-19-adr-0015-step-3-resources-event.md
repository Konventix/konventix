# ADR-0015 step 3 (0.29.0) — Resources, Event and their dashboard cards

Date: 2026-10-19. Addendum to `2026-10-18-adr-0015-completion-design.md` (§3 step 3) and `2026-10-17-console-dashboards-design.md`. Milestone 0.29.0. Measured on develop 409a9701 (= v0.28.0 + one test fix).

Standard unchanged (umbrella §4.1). Rulings R1–R5 (step-1 addendum §1) and R6–R12 (step-2 addendum `2026-10-18-adr-0015-step-2-admission-registration.md` §1) apply unchanged. This addendum adds the rulings step 3 needs (§1), lists per module what converts (§2–§3), the dashboard cards (§4), every deliberate behaviour change (§5) and the clean-ups carried over from 0.27.0/0.28.0 (§6).

Both modules are partly converted already (token-API work): Resources has 7 of 32 Actions and 4 Queries in the standard, Event 4 of 17 Actions and 1 Query. No other module calls a Resources or Event Action, Query or Data class; the coupling is domain events, slots and the `EventTimeline` contract. Every Action of both modules can therefore change shape without touching another module's `src/`.

## 1. Rulings added in step 3

**R13 — `AfterCommit` keeps the ambient brand.** `Konventix\Platform\Authorization\AfterCommit::dispatch()` captures the current `BrandContext` brand next to the actor and restores both around the deferred `event()` (`BrandContext::withBrand()` inside `ActorContext::runAs()`; either may be null). Resources hand-rolls exactly that at 16 sites (11 restore the brand, 5 are bare `DB::afterCommit`, among them `SavePlan` — #385 — and `UnpublishPlan`); all 16 switch to `AfterCommit::dispatch`. Downstream listeners (Admission `ProjectAdmissionSeat`, Registration `AdjustQuotaOnPlaceSupplyChanged`, metrics) keep their brand; audited events now carry the dispatching actor. The 32 existing callers in other modules are unaffected (they restore the brand that was ambient when they raised the event).

**R14 — Plan export is a read for viewers (#385).** `ExportPlan` becomes an `AuthorizingAction` with capability `resources.view-resources` on the `Plan` row (console brand). The console download, the token-API document and `resources:plan-export` (as `resources:plan-export`) all dispatch it. Plan geometry carries no personal data; the console download loosens from `manage-plans` to `view-resources` (§5 #1).

**R15 — Operator seat operations.** `TransferResourceBooking`, `ReservePlaceForOperator`, `ReleaseOperatorReservation` and `PlaceClaimForOperator` take capability `resources.book-on-behalf`; `ReleaseSeatForOperator` takes `resources.release-bookings`. `ReleaseOperatorReservation` keeps `book-on-behalf` (today's gate; the `Permission` docblock that says otherwise is corrected — no tightening). `PlaceClaimForOperator` additionally requires `release-bookings` in `authorize()` when its data releases admissions (R8 shape; today's conditional check). `Support\OnBehalfCapability` is deleted: `Actor::can()` resolves brand-team and operator-team grants on the console; a test pins that a holder on the operator team keeps every seat operation.

**R16 — Participant seat Actions.** `AssignPlacesToRegistration` and `AssignPlaceToAdmission` become `Capability::Authenticated` + `AuthorizesRows`. Their mode argument (registrant vs operator) stays — it selects business rules — but authority comes from the actor: a system actor passes; a user in registrant mode must be the claim's registrant (or, for an admission, its holder); a user in operator mode must hold `book-on-behalf`. `PlaceClaimForOperator` keeps calling them with `->handle()` inside its own authorised operation. `isRaceFailure` and the `ACTOR_*`/`REASON_*` constants move to `Konventix\Resources\Support\SeatRace` (R2).

**R17 — Readers and helpers leave `src/Actions` and `src/Queries`.** Pure readers move (R2): `ComputePlanAvailability`, `HasFreePlaceForClaim` → `Support`; `ValidatePlan` → `Konventix\Resources\Planning\ValidatePlan` (the editor first reads the plan through its `manage-plans` Query, then calls it — R12); `ClaimAdmissions`, `EligiblePlaces` → `Support` (they are not `Query` implementations, guard rule 1). `FindSeatClaimForRegistrant` / `FindSeatClaimForAdmission` become own-row Queries `MySeatClaimQuery` / `MyAdmissionSeatQuery` (`Authenticated`; foreign or missing row → 404 as today). The picker's reads of categories, published plans and the claim's bookings move into `Support\SeatPickerReader`, which takes the claim the Query already proved.

**R18 — Slot readers render under the host page's authority.** A slot's props are part of the host page, which already authorised the viewer (step-2 precedent: Admission's `BuildTicketManager` on `registration.mine.show`). Resources' slot readers therefore carry no capability of their own and live in `Support`, not `src/Queries`: `RegistrationSeatCardQuery` → `Support\BuildRegistrationSeatCard` (its three flags from `$dispatcher->can(TransferResourceBooking|ReleaseSeatForOperator|PlaceClaimForOperator)` on the card's rows instead of `Gate::allows`); the reads of `registration.type-editor.seating-fields` and `registration.quota-form.categories` → `Support\SeatingCategoryOptions`; the participant slots (`registration.mine.show`, `admission.ticket.show`) and the "My seat" hub link go through `MySeatClaimQuery` / `MyAdmissionSeatQuery` as the signed-in user. No visibility changes.

**R19 — Event rows: one view finder, Actions per transition.** Console endpoints find their event through `EventsAdminQuery` (`event.view-events`, console scope) and venues through `VenuesAdminQuery` (`event.view-venues`), then dispatch the Action — the step-2 finder order (step-2 §5 #3). Edit pages read through `EditableEventQuery` (`event.update-event`) and `EditableVenueQuery` (`event.manage-venues`), so a page that today answers 403 keeps answering 403. `AnnounceEvent`, `PublishEvent`, `UnpublishEvent`, `StartEvent`, `ConcludeEvent` take `event.publish-event`; `CancelEvent` `cancel-event`; `ArchiveEvent` `archive-event`; `UpdateEventDetails`, `UnassignVenue`, `SaveEventHubLayout` `update-event`; `CreateEvent` `create-event`. `CreateEvent` and `CreateVenue` take a brand id, not a row: their `authorize()` checks the id against the console scope (system actors and API tokens pass; the token's brand is fixed by `ResolveApiBrand`), and the `VisibleBrand` validation stays first so a sibling brand keeps answering the `brand_id` form error. The same-brand check for a venue assignment moves from `EventVenueController` into `AssignVenue` (same `venue_id` validation error).

**R20 — Event days and the dead reschedule path.** `SyncEventDays` becomes an inner Action (R7, `SystemOnly`). `CreateEvent` calls it as today; `UpdateEventDetails` takes the days and calls it in its own transaction, so the console update saves details and days atomically (§5 #9). `RescheduleEvent` has no production caller (date changes run through `UpdateEventDetails`, which raises `EventRescheduled` itself) and is deleted with its tests, as `UpdateBillingParty` was (R11). The `reschedule` transition the event dashboard offers today posts to a route that does not exist; it is removed. `event.reschedule-event` keeps existing and is added to #516.

## 2. Resources

### 2.1 Moves (R2, R17)

| From | To |
| --- | --- |
| `Actions\ComputePlanAvailability`, `Actions\HasFreePlaceForClaim` | `Support\` (same names) |
| `Actions\ValidatePlan` | `Planning\ValidatePlan` |
| `Queries\ClaimAdmissions`, `Queries\EligiblePlaces` | `Support\` |
| `Queries\RegistrationSeatCardQuery` | `Support\BuildRegistrationSeatCard` (R18) |
| `AssignPlacesToRegistration::isRaceFailure`, `ACTOR_*`, `REASON_*` | `Support\SeatRace` |
| `Support\OnBehalfCapability` | deleted (R15) |

### 2.2 Actions

| Action | Capability | Row rule | Reached by |
| --- | --- | --- | --- |
| `AssignPlacesToRegistration`, `AssignPlaceToAdmission` | `Authenticated` | R16 | picker (`SeatPickController`, `AdmissionSeatController`); `resources:assign-place`, `resources:probe-seat-race`; inner of `PlaceClaimForOperator` |
| `SavePlan`, `UnpublishPlan` | `manage-plans` | console brand | plan editor; `SavePlan` inner of `ImportPlan` |
| `ExportPlan` | `view-resources` | console brand | console download, token API document, `resources:plan-export` (R14) |
| `ReservePlaceForOperator`, `ReleaseOperatorReservation`, `TransferResourceBooking` | `book-on-behalf` | console brand | plan editor, seat assignment |
| `PlaceClaimForOperator` | `book-on-behalf` (+ `release-bookings` when releasing, R15) | console brand | seat assignment |
| `ReleaseSeatForOperator` | `release-bookings` | console brand | seat assignment; inner of `PlaceClaimForOperator` |
| `HoldResourceBooking`, `ConfirmResourceBooking`, `ReleaseResourceBooking` | R7 (`SystemOnly`) | — | inner of the seat Actions; listeners §2.4 |
| `CreateSeatClaims`, `FulfilResourceClaims`, `ReleaseSeatClaims`, `ReleaseBookingsForRegistration`, `ReduceSeatClaim`, `ShiftEventBookings`, `ExpireResourceHolds` | R7 | — | system paths §2.4 (`ExpireResourceHolds::lastRunAt()` stays a static read for the gauge) |
| `CreatePlan`, `ChangePlanVenue`, `ImportPlan`, `ImportPlanDocument`, `PublishPlan`, `CreateResourceType`, `UpdateResourceType` | unchanged (already authorizing) | gain the console-brand row rule where they take a row; the `brandId` ones check it against the console scope (R19 shape) | console, API |

The console plan import stops writing the canvas size in the controller: `ImportPlan` gains `bool $fitCanvas = false` and, when set, grows the canvas to the document bounds with today's formula (bounds rounded up to the next metre plus a metre, at least 1 m) inside its transaction. The console passes `true`; `ImportPlanDocument` switches from its own copy of the formula to the flag; `PlanImportCommand` sizes the plan when it creates the row and stays as it is. The console keeps its two dispatches (`CreatePlan`, then `ImportPlan`) because its upload carries no category map.

### 2.3 Queries and controllers

| Controller | Reads through | Notes |
| --- | --- | --- |
| `SeatPickController`, `SeatAvailabilityController` | `MySeatClaimQuery`, then `Support\SeatPickerReader`, `Support\ComputePlanAvailability` | 404 before validation as today |
| `AdmissionSeatController` | `MyAdmissionSeatQuery` (holder of the admission or registrant of its claim) | as above |
| `Admin/PlanAdminController` | `PlansAdminQuery` (`manage-plans`; list, finder of the editor endpoints), `PlanForExportQuery` (`view-resources`, finder of the download); occupancy, venue/category/window options through `Support\PlanConsoleReader`, which takes the proven plan (R12) | `canReserve` from `$dispatcher->can(ReservePlaceForOperator::class, $plan)`; the registration link from `Actor::can('registration.view-registrations')` (cross-module string, step-1 precedent) |
| `Admin/PlanStatsController` | unchanged (`EventPlanSeatsQuery`, `UnplacedClaimsQuery`) | already in the standard |
| `Admin/ResourceTypeAdminController` | `ResourceTypesAdminQuery` (`manage-resource-types`, console scope), options through `Support\ResourceTypeConsoleReader` | gains the console-scope bound it lacks today (§5 #2) |
| `Admin/SeatAssignmentAdminController` | `UnplacedClaimsQuery` (page), `SeatClaimsAdminQuery` / `SeatBookingsAdminQuery` (`view-resources`, finders of the write and option endpoints), lookups through `Support\SeatAssignmentReader` | `canPlace` / `canRelease` and the registration link via `can()` / `Actor::can()` |
| `Api/PlanController`, `Api/ResourceTypeController` | event-window and row Queries carrying the route's capability (`ApiPlanEventWindowQuery`, `ManagedPlansQuery` — `manage-plans`; `ApiTypeEventWindowQuery`, `ManagedResourceTypesQuery` — `manage-resource-types`; `ApiEventWindowQuery`, `PlansQuery`, `ResourceTypesQuery` — `view-resources`) | a token that may write but not view keeps working (§5 #3) |

Every new console Query narrows its brand ids to the console scope (a copy of `NarrowsToConsoleScope`, as Registration, Admission and Staffing have).

### 2.4 System paths

| Caller | Actor |
| --- | --- |
| `FulfilClaimsOnRegistrationConfirmed`, `…Amended`, `…AwaitingDeferredSettlement` | `resources:claim-fulfilment` |
| `ReleaseBookingsOnRegistrationCancelled`, `…Rejected` | `resources:registration-release` |
| `ReduceSeatClaimOnRegistrationQuantityReduced` | `resources:claim-reduction` |
| `ReleaseBookingOnAdmissionRevoked` | `resources:admission-revoked` |
| `ProjectEventWindow` (reschedule branch only) | `resources:event-reschedule` |
| `ExpireResourceHoldsCommand` | `resources:hold-expiry` |
| `AssignPlaceCommand` | `resources:assign-place` |
| `ProbeSeatRace` (prod-blocked test tool; one actor per forked child) | `resources:probe-seat-race` |
| `PlanExportCommand` | `resources:plan-export` |
| `PlanImportCommand` | `resources:plan-import` (exists) |

Projection and merge listeners (`ProjectAdmission`, `ProjectEventVenue`, the window projection branches, `MoveResourcesDataOnAccountsMerged`, metrics) write their own tables and are not affected. The demo seeder keeps calling `->handle()` (outside the guard), as in step 2.

### 2.5 Navigation

"Seating plans" names `PlansAdminQuery` (`manage-plans`), "Categories" names `ResourceTypesAdminQuery` (`manage-resource-types`) — the same capabilities as the old `permission:` strings, no visibility change. The "My seat" hub link resolves through `MyAdmissionSeatQuery`.

## 3. Event

### 3.1 Actions

| Action | Capability | Row rule | Reached by |
| --- | --- | --- | --- |
| `AnnounceEvent`, `PublishEvent`, `UnpublishEvent`, `StartEvent`, `ConcludeEvent` | `publish-event` | console brand | `EventLifecycleController` |
| `CancelEvent` | `cancel-event` | console brand | lifecycle |
| `ArchiveEvent` | `archive-event` | console brand | lifecycle |
| `CreateEvent` | `create-event` | brand id in console scope (R19) | console |
| `UpdateEventDetails` (now with the days, R20) | `update-event` | console brand | console |
| `SaveEventHubLayout`, `UnassignVenue` | `update-event` | console brand | hub editor, venue unassign |
| `AssignVenue` | `update-event` (unchanged) | console brand + venue of the event's brand (moved in, R19) | console, API |
| `CreateVenue`, `UpdateVenue` | `manage-venues` (unchanged) | `CreateVenue`: brand id in console scope | console, API |
| `SyncEventDays` | R7 | — | inner of `CreateEvent`, `UpdateEventDetails` |
| `RescheduleEvent` | deleted (R20) | — | — |
| `Imports/ImportEvent` | unchanged | — | API |

### 3.2 Queries and controllers

| Controller | Reads through | Notes |
| --- | --- | --- |
| `Admin/EventAdminController` | `EventsAdminQuery` (`view-events`; list, show, finder of update), `EditableEventQuery` (`update-event`; edit page with days, venues, assignable venues) | `transitions` lists only the transitions the user may run (`$dispatcher->can(<Action>::class, $event)`, §5 #8); the foreign flags `can.attendees`, `can.entrance` (OR of three), `can.pos`, `can.sponsors` via `Actor::can('<string>')` (ADR-0004: strings, no imports); module switches stay `ModuleGate` |
| `Admin/EventLifecycleController` | `EventsAdminQuery` finder | one dispatch per endpoint; an illegal transition keeps surfacing as today |
| `Admin/EventHubLayoutController` | `EditableEventQuery`, layout as a relation of the row | |
| `Admin/EventVenueController` | `EventsAdminQuery` + `VenuesAdminQuery` finders | the duplicate `Gate::authorize` goes (the Action checks) |
| `Admin/VenueAdminController` | `VenuesAdminQuery` (`view-venues`; list, finder of update), `EditableVenueQuery` (`manage-venues`; edit page) | |
| `Api/EventController` | `EventsQuery` (unchanged) | |
| `Api/VenueController` | `ManagedVenuesQuery` (`manage-venues`; the slug upsert probe) | today the probe ran before the capability; a token without it already got 403 from the write |
| `EventLandingController` | `PublicEventsQuery` (`Authenticated`; listed events, legacy slug) dispatched as `Actor::system('event:public')` for guests (precedent `agenda` `ProgrammeController`) | `show`, `calendar` and `VenueLandingController` keep route-model binding; `EventLandingQueryBudgetTest` and the guest page cache key stay unchanged |

`EventsQuery` stays the API's brand-scoped Query; the console Queries are new because the admin host has no ambient brand.

### 3.3 System paths

None inside the module (no Jobs, listeners or scheduler; `event:replay-details` only re-emits domain events). The demo seeders and `LoadTestFixture` dispatch through `ActionDispatcher` as `event:demo-seed` / `load-test:fixture` once the Actions authorise (they already do for venues).

### 3.4 Navigation

"Events" names `EventsAdminQuery`, "Venues" names `VenuesAdminQuery` — same capabilities as today. The public "Events" entry stays permission-less.

## 4. Dashboard cards

Step-2 template (§4 there): authorizing Query, invokable `BrandBound` JSON endpoint `admin.dashboard.<module>.<card>` that dispatches the Query first (capability checked even when no brand has a next event, as `admission.checked-in`), Data class, registration in `registerDashboardCards` / `registerAttentionProviders`, Vue card under `<module>/resources/js/components/dashboard/`, keys in `<module>/lang/de.json`. "All brands" shows one row per brand.

| Card | Zone | Query (capability) | Figure |
| --- | --- | --- | --- |
| `event.next` | next-event (live), order 10 | `EventsAdminQuery` (`view-events`) | per brand its `EventTimeline::next()` event: name, start and end in the brand's zone (`BrandTimezones`), and either "läuft" (`running`) or the days to start (calendar days in the brand's zone, `TimelineEvent::daysToStart()`) |
| `resources.seats` | next-event (live), order 30 | `EventPlanSeatsQuery` (`view-resources`) | per brand with a published plan for its next event: segment bar of places booked / held / free (summed over the event's published plans; blocked places are left out of the bar and named in the caption, as `EventSeatsCard`), and below it the seats still without a place (sum of the open claims' quantities minus their held and confirmed bookings) linking to the unplaced page. A brand whose next event has no published plan shows no row |
| `resources.unplaced` | needs attention (live) | `UnplacedClaimsOverviewQuery` (`view-resources`, new; brand ids, console scope) | one item per event whose window has not ended and that has claims without a place: count of claims (rows, as the unplaced page lists them), oldest claim's age, link `admin.events.seating.unplaced`; severity warning when the event starts within 7 days. One grouped query across the selected brands, not one per event |

**Ruling on the segment bar.** The dashboards design lists "booked / held / free / unplaced" as one segment bar. Unplaced is demand without a place, not a share of the places: putting it in the bar would make the bar sum to more than the plan holds. The bar shows supply (booked, held, free); unplaced seats are a linked figure under it.

`TimelineEvent` gains `daysToStart(CarbonImmutable $now, string $timezone): int` (calendar days in the given zone, never negative); Registration's `SalesCurves` uses it instead of its private copy. The event card is visible only to holders of `event.view-events`: Event declares no default roles, so today that is the Brand Admin and the Operator Admin (and hand-built roles). No new index: the claim overview uses `resource_claims (brand_id, event_id, state)`, the seat figure the existing plan/booking indexes.

## 5. Deliberate behaviour changes

| # | Module | Change | Who notices |
| --- | --- | --- | --- |
| 1 | Resources | The console plan download (`/admin/plans/{plan}/export`) needs `view-resources` instead of `manage-plans` (#385, R14): the Resource Desk role can now download a plan's JSON; the token-API document already needed only `view-resources` | Resource Desk staff (a new download) |
| 2 | Both | The category console (`/admin/resource-types`, edit, update) and the event and venue console pages (show, edit, update, lifecycle, hub) are bounded to the console scope: a brand user no longer lists or opens a sibling brand's categories, events or venues (404); operator users see what they saw | Brand users of a multi-brand operator |
| 3 | Both | Token API: a token without the route's capability gets 403 instead of 404 for an unknown event or plan id (the finder Query carries the capability); a denied finder is logged, not audited (as step-2 §5 #6), which also applies to Event's venue upsert probe | API clients without the capability |
| 4 | Both | Console write endpoints find their row through the page's view Query before the write capability is checked (step-2 §5 #3): a custom role holding a write capability without the view capability now gets 403; a viewer without the write capability gets 404 for an unknown or foreign id instead of 403; a brand user naming a sibling brand's venue in a venue assignment gets 404 instead of the `venue_id` error (operator users keep the error, now raised by `AssignVenue`) | Nobody with the default roles or using the UI |
| 5 | Resources | Audit entries and listeners of events raised after commit (`PlanSaved`, `PlanUnpublished`, the operator seat events) carry the dispatching actor, including the named system actors of §2.4 (R13) | Operations reading the audit trail |
| 6 | Resources | A direct call of a seat Action without authority throws `AuthorizationDenied` (logged) instead of `AuthorizationException`. One HTTP answer changes: placing a claim in a way that frees other tickets' seats without `release-bookings` answers 403 instead of the `placeIds` validation error (R15; the check moved into the Action's `authorize()`) | Custom roles with `book-on-behalf` but without `release-bookings` (Resource Desk and Planner hold both) |
| 7 | Both | Hand-crafted requests: the console create, update and lifecycle endpoints validate before the capability check where they validate at all (step-1 §8 #6); the plan venue endpoint finds its plan before validating (404 before 422); `unreserve` keeps answering 403 before its "no reservation" error | Nobody using the UI |
| 8 | Event | The event dashboard shows only the lifecycle buttons the user may use; the dead "reschedule" button (it posted to a route that does not exist) is gone | Console users without publish, cancel or archive |
| 9 | Event | Saving an event writes details and days in one transaction: an invalid day list no longer leaves the details saved | Organisers: a failed save changes nothing |
| 10 | Event | `RescheduleEvent` (no caller) is deleted; date changes keep running through the event form | Nobody |
| 11 | Both | Every denied Action and Query writes `authorization.denied` (step-1 §8 #7) | Operations |

No permission is added, renamed or regranted in step 3. `resources.manage-resources` and `event.reschedule-event` have no consumer and are added to #516.

## 6. Clean-ups carried into 0.29.0

The small findings of 0.27.0 (#508) and 0.28.0 (#519) are done in this release: the guard's receiver list and comment filter, `SegmentBar` keys, `ProgressList` edge cases, `DashboardCard` tests and accessibility (`aria-busy`, `role="alert"`), `EventsTimeline` narrowing in SQL, merging `SalesCurveQuery` / `ConfirmedTicketsQuery`, the Query-side sort direction check, bulk approve skipping a row whose Action finds no model, the reduce audit's error field, the missing tests and docblock wrapping. The `EXPLAIN` of the entrance-device delta query is run on staging after the rollout.

## 7. Issues (milestone 0.29.0)

#520 Platform: `AfterCommit` with the brand, `TimelineEvent::daysToStart` (R13, §4); #521 Resources participant and system paths incl. #385 `SavePlan` (§2.1, §2.2, §2.4); #522 Resources console and token API incl. #385 `ExportPlan` (§2.3, §2.5); #523 Event console, API and public pages (§3); #524 dashboard cards Resources (§4); #525 dashboard card Event (§4); #508 and #519 (§6). #427 is ticked off for Resources and Event; #385 keeps only `UpdatePolicyVersion` (step 5).
