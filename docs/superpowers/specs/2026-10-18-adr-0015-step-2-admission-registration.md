# ADR-0015 step 2 (0.28.0) — Registration, Admission and their dashboard cards

Date: 2026-10-18. Addendum to `2026-10-18-adr-0015-completion-design.md` (§3 step 2) and `2026-10-17-console-dashboards-design.md`. Milestone 0.28.0. Measured on develop bb2f41cf (= v0.27.0).

Standard unchanged (umbrella §4.1). Rulings R1–R5 of the step-1 addendum (`2026-10-18-adr-0015-step-1-messaging-support-staffing.md` §1) apply unchanged. This addendum adds the rulings step 2 needs (§1), lists per module what converts (§2–§3), the dashboard cards (§4) and every deliberate behaviour change (§5).

## 1. Rulings added in step 2

**R6 — Entrance devices dispatch as a named system actor.** The door API (`/api/entrance/*`) is authorised by the device bearer token (`EnsureEntranceDevice`); a device is neither a user nor an API token. Its controllers dispatch as `Actor::system('admission:entrance-device')`, with the device row passed to the Action as today. No new `ActorType` (umbrella §9). The middleware, its uniform 401 and the `last_seen_at` write stay as they are.

**R7 — Inner Actions.** An Action that only runs inside other Actions (umbrella §4.1) stays in `src/Actions`, implements `AuthorizingAction` and is called with `->handle()` by its outer Action. It declares the capability of the operation it serves when there is exactly one; when several operations with different capabilities share it, it declares `Capability::Authenticated` and its `authorize()` admits only `ActorType::System`, so it can never be dispatched as a standalone user operation. Listeners and commands that call such an Action dispatch it as their system actor.

**R8 — Two kinds of authority in one Action stay one Action.** `AssignHolder` / `UnassignHolder` accept the buyer (ownership) or a console user holding `admission.assign-holder` / `admission.reassign-holder` for the admission's brand. They become `Capability::Authenticated` + `AuthorizesRows`; `authorize()` carries today's `GuardsHolderActor` rule unchanged. `RevokeEntranceDevice` likewise: capability `ManageCheckpoints` for console users, the device's self-revoke dispatches under R6; `revokedBy` is derived from the actor type.

**R9 — Audits written in controllers move into Actions.** The two CSV exports get an Action that records the audit row: `ExportRegistrations` (capability `registration.export-registrations`) and `ExportAttendees` (capability `admission.check-in-attendees`, subject the event summary). The controller dispatches the Action, then streams the rows read through the export Query. The reduce-quantity audit moves into `ReduceRegistrationQuantity`, recorded after its transaction commits (it must not roll back with the write, as the controller comment says today).

**R10 — The next and the previous event come from Event, through a platform contract.** Registration and Admission only know events through their own summary tables, which hold no lifecycle state (draft, running, cancelled, concluded) and no predecessor. A Platform contract `Konventix\Platform\Dashboard\EventTimeline` answers the dashboard's event questions; Platform binds a default that knows no events (`singletonIf`), Event rebinds it in `booted()` to an implementation over its `events` table (the `BrandTimezones` pattern of step 1). Step 3's "next event" card reuses it.

```php
interface EventTimeline
{
    /** The brand's running event (earliest end first), else its published event with the earliest end that has not ended. */
    public function next(string $brandId, CarbonImmutable $now): ?TimelineEvent;

    /** The event's predecessor (`predecessor_event_id`), else the brand's latest non-draft, non-cancelled event that started before it. */
    public function previous(string $brandId, string $eventId): ?TimelineEvent;

    /** @return list<TimelineEvent> the brand's non-cancelled events whose end lies in [$from, $to), by end */
    public function endedBetween(string $brandId, CarbonImmutable $from, CarbonImmutable $to): array;
}

final readonly class TimelineEvent
{
    public function __construct(
        public string $id,
        public string $brandId,
        public string $name,
        public CarbonImmutable $startsAt,
        public CarbonImmutable $endsAt,
        public bool $running,
    ) {}
}
```

"Published" means lifecycle state `published` or `running`. Event stores `starts_at`/`ends_at` as wall clock in the event's zone; the implementation converts them to instants (`Event::startsAtInstant()` style).

**R11 — Operations nobody calls today.** `RejectRegistration` (capability `registration.reject-registrations`), `CancelRegistration` (`registration.cancel-registrations`; also inner, called by the cancellation cascades as their system actor) and `AmendRegistration` (`registration.approve-registrations` — no amend permission exists and no UI calls it; the demo seeder does) convert. `UpdateBillingParty` has no production caller and is deleted with its single test. Permissions without any consumer (`registration.issue-invitation-tokens`, `admission.issue-admissions`, `admission.revoke-admissions`, `admission.manage-badge-templates`, `admission.scan-check-in`) stay untouched; a German issue on milestone 0.31.0 records them.

**R12 — Readers called by controllers.** A controller read that is not a row set of the module (a token resolver, a door search over PII) runs through a `Query` that carries the capability and returns the narrowed builder; the mapping to Data stays in a non-Actions class. Where the reader verifies a proof (a scanned token), the controller first runs the page's Query (capability + event row), then calls the reader.

## 2. Registration

### 2.1 Moves (R2)

`RequestSettlement` and `AnnounceAwaitingDeferredSettlement` emit events only and are called only by other Actions: they move from `Konventix\Registration\Actions\` to `Konventix\Registration\Settlement\`, names unchanged.

### 2.2 Actions

| Action | Capability | Row rule | Reached by |
| --- | --- | --- | --- |
| `SubmitRegistration`, `JoinWaitlist` | `Authenticated` | registrant id = actor; waitlist path: the entry is the actor's | `RegistrationController::store` (Submit, then JoinWaitlist on `QuotaExhaustedException` as a second dispatch), `WaitlistController::claim` |
| `RequestSettlementAgain` | `Authenticated` | registrant = actor | `MyRegistrationsController::pay` |
| `ApproveRegistration` | `approve-registrations` | console brand (`ChecksConsoleBrand` shape, no module gate: Registration is not gateable) | bulk approve |
| `RejectRegistration`, `AmendRegistration` | see R11 | console brand | seeder only |
| `CancelRegistration` | `cancel-registrations` | console brand; system passes | inner (cascades) |
| `ReduceRegistrationQuantity` | `reduce-registration-quantity` | console brand | console |
| `DecideEntryConditionAssertion` | `verify-entry-conditions` | console brand | console; door listener `RecordDoorVerification` as `registration:door-verification` |
| `CreateEntryCondition`, `UpdateEntryCondition`, `ArchiveEntryCondition` | `manage-entry-conditions` | console brand (Create: on its `brandId` argument) | console |
| `CreateQuota`, `UpdateQuota`, `LinkQuotaToTypes`, `CreateRegistrationType`, `UpdateRegistrationType`, `DeleteUnusedRegistrationType` | unchanged (already authorizing) | gain the console-brand row rule (Create*: on the `brandId` argument; API tokens pass through `ResolveApiBrand`, the scope allows that brand) | console, API |
| `ExportRegistrations` (new) | `export-registrations` | console brand of the filter's brands | console export (R9) |
| `ConfirmRegistration` | R7 (`Authenticated`, system only) | — | inner |
| `RecordPayableLapsed`, `RecordOrderPaidForRegistration`, `RecordDeferredSettlementForRegistration`, `RecordPaymentReversedForRegistration`, `CancelRegistrationForUndoneOrder`, `CancelPendingRegistrationForCart`, `PromoteFromWaitlist`, `ExpireWaitlistOffers` | R7 | — | system paths §2.4 |
| `Imports/*` | unchanged | — | API |

The console-side Actions keep their `*ByUserId` parameters (who decided, for the audit); controllers pass the actor's user id as today.

### 2.3 Queries and controllers

| Controller | Reads through | Notes |
| --- | --- | --- |
| `RegistrationController` | `ReachableRegistrationTypeQuery` (`Authenticated`; type of the event, visibility + usable invitation token) | non-public type without a usable token stays **403** (business reachability, not an own-row rule); type not of the event 404 |
| `MyRegistrationsController` | `MyRegistrationsQuery` (`Authenticated`, `registrant_user_id = actor`) | foreign row → 404 (§5 #1). `payAgainUrl` from `$dispatcher->can(RequestSettlementAgain::class, $registration)` (R3) |
| `WaitlistController` | `MyWaitlistOfferQuery` (`Authenticated`, own entry) | foreign entry → 404 (§5 #1); 410 for a spent/expired offer stays |
| `AttendeesController` + `event.landing` attendees slot | `PublicAttendeesQuery` as `Actor::system('registration:public')` (R1) | 404 / login redirect rules unchanged |
| `Admin/RegistrationAdminController` | `RegistrationsQuery` (view; list, show row, finder for decide/reduce/approve), `RegistrationExportQuery` (export), `RegistrationEntryConditionsQuery` (show) | flags `canReduceQuantity`, `canVerifyEntryConditions` per R3; bulk approve dispatches per row and lets `AuthorizationDenied` through (no capability → 403 as today, foreign or unknown ids are skipped as today) |
| `Admin/RegistrationTypeAdminController` | `RegistrationTypesAdminQuery`, `RegistrationTypeQuery` (`manage-registration-types`) | edit-page option lists hang off the type row |
| `Admin/EntryConditionAdminController` | `EntryConditionsQuery`, `EntryConditionQuery` (`manage-entry-conditions`) | |
| `Admin/QuotaAdminController` | `QuotasAdminQuery`, `QuotaQuery` (`manage-quotas`) | the token-API `QuotasQuery` / `RegistrationTypesQuery` keep `view-registrations` (API behaviour unchanged) |
| `Admin/RegistrationStatsController` | `EventRegistrationStatsQuery` (`view-registrations`) | foreign/unknown event keeps answering 200 with zeros |
| `Api/*` | `ApiEventQuery`, `ApiRegistrationTypeQuery`, `ApiQuotaQuery` (capabilities of the route) | the post-write relation reads move into the Action results |

Every console Query narrows caller brand ids to the console scope (the `NarrowsToConsoleScope` shape of step 1). `VisibleBrand` validation on create stays first, so creating under a sibling brand keeps answering the `brand_id` form error.

### 2.4 System paths

| Caller | Actor |
| --- | --- |
| `RecordPaymentOnOrderPaid`, `RecordPaymentOnOrderLineSettled` | `registration:order-paid` |
| `RecordDeferredSettlementOn…` (2) | `registration:order-deferred` |
| `RecordReversalOn…` (2) | `registration:payment-reversed` |
| `CancelRegistrationOnOrderUndone`, `CancelRegistrationOnOrderLineCancelled` | `registration:order-undone` |
| `CancelPendingRegistrationOnCartLineGone` | `registration:cart-line-gone` |
| `PromoteOnQuotaReleased` | `registration:waitlist-promote` |
| `RecordDoorVerification` | `registration:door-verification` |
| `ExpireWaitlistOffersCommand` | `registration:expire-waitlist-offers` |

Projection, merge, mail and metrics listeners and `AdjustQuotaOnPlaceSupplyChanged` write their own tables and are not affected. The demo seeders keep calling `->handle()` (outside the guard).

### 2.5 Navigation

The four console entries switch to `query:`: Registrations → `RegistrationsQuery`, Registration types → `RegistrationTypesAdminQuery`, Entry conditions → `EntryConditionsQuery`, Quotas → `QuotasAdminQuery`. Same capabilities as the old `permission:` strings — no visibility change. "My registrations" names `MyRegistrationsQuery`.

## 3. Admission

### 3.1 Moves (R2)

| Class | New namespace |
| --- | --- |
| `IssueAdmissionToken`, `VerifyAdmissionToken`, `IssueAdmissionClaimLink::urlFor` + `LIFETIME_HOURS` (as `ClaimLinkUrl`) | `Konventix\Admission\Tokens\` |
| `EvaluateAdmissionValidity` | `Konventix\Admission\Support\` |
| `ProjectEntranceEventProfile`, `ProjectEventPresence` | `Konventix\Admission\Projections\` |
| `ResolveScannedAdmission`, `SearchEntranceAdmissions` (mapping part) | `Konventix\Admission\Doors\` |
| `AttendeeFilterOptions` (`src/Queries` → `src/Lookups`) | `Konventix\Admission\Lookups\` |

The token mint called from participant GETs (ticket page, PDFs, badge) stays a service write behind the Query that found the row; it is not an operation the participant performs.

### 3.2 Actions

| Action | Capability | Row rule |
| --- | --- | --- |
| `AssignHolder`, `UnassignHolder` | R8 | buyer, or holder of the assign/reassign permission for the brand |
| `IssueAdmissionClaimLink`, `RevokeClaimLink`, `SendClaimLink` | `Authenticated` | buyer of the admission (`RevokeClaimLink` is also inner of `RevokeUnitsForRegistration`) |
| `ClaimAdmission` | `Authenticated` | the link's own rule (claimable, e-mail match); dead link stays 410 |
| `IssueBadge` | `print-badge` | console brand |
| `CheckInFromConsole` | `check-in-attendees` | console brand |
| `SaveCheckpoint`, `DeleteCheckpoint`, `CreateEntranceDevice`, `SaveEventDoorChecks` | `manage-checkpoints` | console brand (scalar-argument Actions take the event summary row instead of brand/event ids) |
| `RevokeEntranceDevice` | R8 | console brand; device self-revoke under R6 |
| `ExportAttendees` (new) | `check-in-attendees` | console brand (R9) |
| `CheckInFromDevice`, `SynchronizeScanBatch`, `SynchronizeCancellationBatch` | R7 | device paths under R6 |
| `RecordCheckIn`, `RecordScan`, `CancelCheckIn` | R7 | inner |
| `IssueAdmissionsForRegistration`, `IssueCrewAdmission`, `RevokeCrewAdmission`, `RevokeAdmissionsForRegistration`, `RevokeUnitsForRegistration`, `EnsureEntranceSigningKey`, `RotateEntranceSigningKey` | R7 | system paths §3.4 |

`NotEnoughFreeAdmissionsException` must keep propagating through the dispatcher (it rolls back Registration's reduction).

### 3.3 Queries and controllers

| Controller | Reads through | Notes |
| --- | --- | --- |
| `MyTicketsController` | `HeldAdmissionsQuery`, `ManagedAdmissionsQuery` (`Authenticated`) | |
| `TicketPageController` | `OwnAdmissionQuery` (holder or buyer) | stranger → 404 (§5 #2); revoked stays 404 |
| `TicketDownloadController` | `OwnHeldAdmissionQuery`, `BoughtRegistrationAdmissionsQuery` | stranger → 404 (§5 #2); query-count pins hold |
| `HolderController`, `InviteController` | `ManagedAdmissionQuery` (buyer), `LiveClaimLinkQuery` | stranger → 404 (§5 #2) |
| `ClaimController` | `ClaimLinkQuery` (`Authenticated`) | 410 rules unchanged |
| `BadgeController` | `BadgeAdmissionQuery` (`print-badge`) | capability 403 still before the row 404 (the Query checks the capability first) |
| `Admin/AttendeeListController` | `AttendeeEventQuery`, `AttendeeListQuery` (`check-in-attendees`) | `canPrintBadge` per R3 |
| `Admin/TicketDetailController`, `Admin/ConsoleCheckInController` | `AttendeeTicketQuery` (`check-in-attendees`) | `canPrintBadge` from `$dispatcher->can(IssueBadge::class, $admission)` |
| `Admin/EntranceCheckInController` | `AttendeeEventQuery`, then `Doors\ResolveScannedAdmission` (R12) | |
| `Admin/CheckpointController`, `Admin/EntranceDeviceController`, `Admin/DoorCheckController` | `EntranceSetupEventQuery`, `DoorCheckpointsQuery`, `EntranceDevicesQuery` (`manage-checkpoints`) | console/foreign checkpoint stays 404 |
| `Admin/CheckInLogController` | `CheckInLogQuery` (`view-check-in-log`, rewritten on `CheckIn` so `for()` returns an Eloquent builder) | |
| `Admin/AdmissionStatsController` | `EventAdmissionStatsQuery` (`view-admissions`) | |
| `Admin/EntranceConsoleController`, `Support/EntranceTabs` | per tab `$dispatcher->canQuery(<tab's Query>)` (umbrella §4.3) | no tab → 403 before the event lookup, as today |
| `EntranceController`, `EntranceSearchController`, `EntranceAdmissionCheckInController` | device Queries narrowed to the device's brand and checkpoint event (R6), `EntranceAdmissionSearchQuery` (R12) | 401/404/409/422/429 and the `Cache-Control` headers unchanged |

`Admin/Concerns/ScopesToOperator` and `Http/Concerns/FindsManagedAdmission` are removed; `Concerns/GuardsHolderActor` folds into `AssignHolder`/`UnassignHolder`.

### 3.4 System paths

| Caller | Actor |
| --- | --- |
| `IssueAdmissionsOnRegistrationConfirmed`, `IssueAdmissionsOnRegistrationAmended` | `admission:issue-for-registration` |
| `RevokeAdmissionsOnRegistrationCancelled` | `admission:revoke-for-registration` |
| `RevokeUnitsOnRegistrationQuantityReduced` | `admission:revoke-units` |
| `IssueCrewAdmissionOnAssignmentAccepted`, `RevokeCrewAdmissionOnAssignmentReleased` | `admission:crew-issue`, `admission:crew-revoke` |
| `MintEntranceSigningKeyOnBrandCreated`, `RotateEntranceSigningKeyCommand` | `admission:signing-key` |
| Device API (R6) | `admission:entrance-device` |

The presence and event-profile listeners and commands call projections (§3.1), not Actions.

### 3.5 Navigation and hub

"My tickets" names `HeldAdmissionsQuery`; the hub link "My ticket" reads through it. No console nav entries exist. Event's `can.attendees` / `can.entrance` flags (`EventAdminController`, Gate on admission permission strings) convert with Event in step 3.

## 4. Dashboard cards

All cards follow the step-1 template (messaging `MailsSentCard`): an authorizing Query, an invokable `BrandBound` JSON endpoint `admin.dashboard.<module>.<card>` that dispatches the Query first, a Data class, the card registered in `registerDashboardCards`, a Vue card under `<module>/resources/js/components/dashboard/`, keys in `<module>/lang/de.json`. "All brands" shows one row/series per brand. Tickets carry no money, so no currency split.

| Card | Zone | Query (capability) | Figure |
| --- | --- | --- | --- |
| `registration.tickets` | next-event (live) | `TicketAvailabilityQuery` (`view-registrations`) | per brand its `EventTimeline::next()` event: `ProgressList` of ticket types, sold (units of submitted, approved, confirmed) vs capacity (smallest linked quota; no quota = unlimited), as `RegistrationStatsController`. No event-wide total (shared quotas would double count) |
| `registration.confirmed` | trends (cached) | `ConfirmedTicketsQuery` (`view-registrations`) | confirmed units per bucket by `confirmed_at` in the period's zone (cancelled rows drop out, reduced rows count their remaining quantity), stacked by brand; total |
| `registration.sales-curve` | trends (cached) | `SalesCurveQuery` (`view-registrations`) | one brand selected: cumulative confirmed units of the next event and of `EventTimeline::previous()` by days before start (0 = start day, brand zone). Independent of the period. "All brands": a hint to pick a brand |
| `admission.checked-in` | next-event (live) | `EventAdmissionStatsQuery` (`view-admissions`) | per brand, only when its `next()` event is running: guests checked in today vs guest tickets, exactly `AdmissionStatsController`'s `checkedIn` / `issuedGuests` (crew excluded; "checked in today", not "inside now"). No running event: the empty state |
| `admission.turnout` | trends (cached) | `TurnoutQuery` (`view-admissions`) | per event in `EventTimeline::endedBetween()` for the period: guests with any standing check-in vs guest tickets, grouped bars per event |

New index `registrations (brand_id, confirmed_at)`; the per-event reads use the existing `(event_id, status)` and `admissions.event_id` indexes. The default role Entrance Desk lacks `view-admissions` and therefore sees no admission card — visibility follows the Query capability.

## 5. Deliberate behaviour changes

| # | Module | Change | Who notices |
| --- | --- | --- | --- |
| 1 | Registration | Another person's registration (`/my/registrations/{id}`, its pay action) and waitlist claim answer 404 instead of 403 (R4) | Nobody in normal use (links only reach the owner) |
| 2 | Admission | Another person's ticket page, ticket PDFs (holder and buyer), holder and invite routes answer 404 instead of 403 (R4); a stranger's buyer PDF and an all-revoked buyer PDF now both answer 404 | Nobody in normal use |
| 3 | Registration | The console write endpoints find their row through `RegistrationsQuery` (`view-registrations`) before the write capability is checked: a custom role holding a write capability (approve, verify, reduce) without `view-registrations` now gets 403; a person with view but without the write capability gets 404 for an unknown or foreign id instead of 403 (as step 1 §8 #6 for Staffing) | Nobody with the default roles (Registration Desk and Brand Admin hold `view-registrations`) or using the UI |
| 4 | Registration | `UpdateBillingParty` (no caller) is deleted | Nobody |
| 6 | Registration | Token API: a token without the route's write capability gets 403 instead of 404 for an unknown type or quota id (the finder Query carries the capability; a Query denial is logged, not audited) | API clients without the capability |
| 7 | Registration | The console create endpoints validate the request before the Action's capability check (as step 1 §8 #6): a hand-crafted invalid request from someone without the capability gets a validation error instead of 403 | Nobody using the UI |
| 8 | Registration | Bulk approve by someone with view but without approve, whose ids name no row they can see, answers the "0 approved, N skipped" toast instead of 403 (nothing is approved); with any visible row it still answers 403 | Nobody using the UI |
| 9 | Registration | The entry-condition editor's declaration count is correct on the console host (it read 0 because the relation count re-applied the brand scope) | Brand admins: a fixed number |
| 10 | Registration | On the registration detail page, conditions within the declared and the undeclared group are ordered by their position on the type, then name (the order was unspecified) | Desk staff: a stable order |
| 11 | Registration | Hand-crafted requests: bulk approve validates its ids before the capability check (validation error instead of 403); an unknown entry condition id answers 404 before 403; an export whose `?brand=` names a brand outside the console scope answers 403 (it answered 200 with an empty file); brand users keep their forced selection | Nobody using the UI |
| 12 | Registration | Token API: a registration-type import by a token without `platform.import-data` answers 403 for the whole request instead of 200 with a `forbidden` result per item | API clients without the import permission |
| 13 | Admission | Audit entries of the door devices name the system actor `admission:entrance-device`; the device id stays in the event context | Operations reading the audit trail |
| 5 | Both | Every denied Action and Query writes `authorization.denied` (step 1 §8 #7) | Operations |

No permission is added, renamed or regranted in step 2.

## 6. Issues (milestone 0.28.0)

#509 Event timeline contract and `SystemOnly` (R7, R10); #510 Registration participant and system paths (§2.1, §2.2, §2.4); #511 Registration console and API (§2.3, §2.5); #512 Admission participant and system paths (§3.1, §3.2, §3.4, §3.5); #513 Admission console and door API (§3.3); #514 dashboard cards Registration (§4); #515 dashboard cards Admission (§4). On milestone 0.31.0: #516 the unused permissions (R11). #427 is ticked off for Registration and Admission.
