# Staffing console: teams, shifts, roster and timeline — design

Date: 2026-09-25. Status: approved in conversation with the operator (2026-09-25), awaiting spec review.
Release: after 0.10.x, together with the Platform change "brand roles in the console"
(`docs/superpowers/specs/2026-09-25-brand-roles-in-the-console-design.md`, #163), which this design
depends on. Issue: #130. Related: #134 (crew badge revocation, first half lands here), #163 (brand roles reach
the console), #334 (dissolves with #163), #328 (door PWA, crew name tag reads what this design creates),
ADR-0003 (module gating), ADR-0004 (events are the only coupling), ADR-0013 (capability enums, data roles),
ADR-0020 (no resource booking from Staffing), ADR-0029 (operator console), ADR-0038 (unsaved changes),
ADR-0045 (default role sets), ADR-0065 (handles on participant surfaces), ADR-0068 (i18n).

## 1. Problem

Slice 9 delivered the Staffing domain: flat teams with an area tag (D-STF-02), shifts with roles and a required
headcount, assignments with a state machine, self-service claiming with per-team approval (D-STF-01), and the
event contract that issues a crew admission when a shift is accepted. Nothing of it can be reached by a person:
no controller, route, page, navigation entry, Data object, default role or translation exists, and the three
actions that do exist have no authorization. A volunteer-run event therefore still plans its shifts outside the
software. The door PWA (#328) also wants a per-event crew list for its operator name tag, which only a used
roster can provide.

## 2. Decisions (operator, 2026-09-25)

| # | Decision |
|---|---|
| D-STF-04 | Crew planning is orga work and lives in the **admin console**, like agenda, attendees and content. Helpers are console users through brand-scoped roles (#163 option A). No public "open shifts" page, no `/my/shifts`, no live-hub card. The brand site carries one **read-only crew section** (D-STF-11); nothing else about shifts. |
| D-STF-05 | **Self-claim** stays: anyone holding `staffing.claim-own-shifts` takes an open slot on the roster board. Per-team approval (`teams.requires_approval`) stays; a lead confirms or declines on the board. |
| D-STF-06 | The roster has two views over the same data and actions: a **grouped list** and a **timeline** with drag to move and resize shifts. Both ship in the first release. |
| D-STF-07 | Staffing keeps its own projections for people and events (Admission's pattern), filled by the existing replay commands. No new cross-module contracts, no reads of other modules' tables. |
| D-STF-08 | Releasing an accepted assignment **revokes the crew admission** for it (first half of #134). The validity window (second half) stays in #134. |
| D-STF-09 | Not in the first release: completed and no-show states, qualifications, availability, reminders or any notification, the public call for volunteers on the landing page, copying a plan from the predecessor event, exports. |
| D-STF-10 | Two brand-scoped default roles per ADR-0045: **Staffing Lead** (every Staffing capability) and **Helper** (`view-roster`, `claim-own-shifts`). Both reach the console once #163 lands. |
| D-STF-11 | *(added 2026-09-28)* The **public event landing page** shows a **Crew** section: every team with its area tag and its members' handles and avatars, plus a "now on duty" marker for members whose published shift covers the current time. Only members whose profile allows being listed (Identity's attendee-list visibility flag) appear; shift times, roles and unpublished or cancelled shifts never do. Visible to anyone who can see the landing page. |

## 3. Architecture

Staffing owns everything here. It already holds `teams`, `shifts`, `shift_roles` and `assignments`
(`app-modules/staffing/database/migrations/2026_08_12_220100_create_staffing_tables.php`), the enums
`AssignmentState` and `Permission`, the actions `ClaimShiftRole`, `ConfirmAssignment` and `ReleaseAssignment`,
the events `AssignmentAccepted`, `AssignmentReleased` and `ShiftUnderstaffed`, and a GDPR exporter.

### 3.1 Read models

Two projections, both additive, both idempotent upserts keyed by (`brand_id`, id):

- **`staffer_profiles`** — operator-global like Admission's people table: `id` (= user ULID), `display_name`,
  `username`, `email`, `listed` (bool, from `listedInAttendees`), timestamps. Projected from Identity's
  `UserRegistered` and `UserProfileUpdated` (listener `ProjectStafferProfile`). *(Amended 2026-09-28: the profile
  event carries no brand, so the row is per user; brand membership lives in the second table.)*
- **`staffer_memberships`** — `brand_id`, `user_id`, `avatar_url` (nullable), `first_seen_at`, timestamps; unique
  (`brand_id`, `user_id`). Projected from Identity's `BrandMembershipProfileUpdated` (listener
  `ProjectStafferMembership`), Community's pattern. It answers "who are this brand's members" for the assign search
  and carries the avatar for the public crew section. Both tables are filled for existing accounts by the existing
  `identity:replay-profiles`, which emits both events.
- **`staffing_event_summaries`** — `brand_id`, `event_id`, `slug`, `name`, `timezone`, `starts_at`, `ends_at`,
  `state`, `days` (JSON list of `{day_id, date, sequence, label}`), timestamps; unique (`brand_id`, `event_id`).
  Projected from the Event module's `EventCreated`, `EventDetailsUpdated`, `EventRescheduled`, `EventDaysChanged`
  and the lifecycle events (listener `ProjectEventSummary`, Agenda's shape, creatable from any of them because
  `event:replay-details` never re-emits `EventCreated`). Existing events are filled by the existing
  `event:replay-details --with-state`.

The projections are deliberately **not** gated on the module (Agenda's precedent): a brand that switches Staffing on
later must find its events and people already there. Gating happens in the console controllers and the landing
slot. Listeners run after commit.


### 3.2 Schema changes (additive)

- `shifts`: `cancelled_at` (nullable timestamp) and `version` (unsigned integer, default 1, incremented on every
  update; §4.4 concurrency).
- `assignments`: `assigned_by_user_id` (nullable ULID, no FK, ADR-0014) — the lead who assigned directly; null for
  a self-claim.

The existing partial unique index `assignments_one_live_per_person` keeps double sign-up impossible.

### 3.3 Actions

Every action is a class with `DB::transaction` inside and events raised via `DB::afterCommit()` (`.ai/rules/src.md`);
the three existing actions move their `event()` calls after commit as part of this work. Actions do not check
capabilities; controllers and policies do (§5).

| Action | Rule |
|---|---|
| `CreateTeam`, `UpdateTeam`, `DeleteTeam` | Delete refused while the team has shifts. |
| `CreateShift` | Draft (`published_at` null) with its roles in one call. Times are half-open, in the event timezone, within the event's span. |
| `UpdateShift` | Title, team, start, end, and the roles list (add, rename, change headcount; a role with live assignments cannot drop `required_headcount` below its filled count, nor be removed). Refused with `ShiftVersionConflict` when the submitted `version` is stale. Emits `ShiftChanged` when a published shift's time or team changed. |
| `PublishShift` | Draft → published; emits `ShiftPublished`. A cancelled shift cannot be published. Unpublishing does not exist; cancel instead. |
| `CancelShift` | Sets `cancelled_at`; releases every slot-occupying assignment with reason `shift_cancelled` (each emits `AssignmentReleased`); emits `ShiftCancelled`. Idempotent. |
| `AssignShiftRole` | A lead puts a named member on a role: same refusals as claim (unpublished, full, already signed up), state `Accepted` regardless of `requires_approval`, stamps `assigned_by_user_id`, emits `AssignmentAccepted`. |
| `ClaimShiftRole` | Unchanged: `Accepted` on an open team, `Offered` on an approval team. |
| `ConfirmAssignment` | Unchanged (Offered → Accepted). |
| `DeclineAssignment` | New: Offered → Declined, emits nothing (no badge was issued). |
| `ReleaseAssignment` | Unchanged (Accepted → Released, emits `AssignmentReleased` and `ShiftUnderstaffed` when a gap opens). |

New events `ShiftPublished`, `ShiftChanged` (`shiftId`, `eventId`, `brandId`, `startsAt`, `endsAt`, `teamId`) and
`ShiftCancelled` carry scalars only, as the SPEC already lists them. No consumer exists yet outside Staffing;
they exist so the audit log and a later reminder listener have something to hear.

### 3.4 Crew badge revocation (D-STF-08)

Admission adds `RevokeCrewAdmissionOnAssignmentReleased`: finds the admission with that `assignment_id` and
`brand_id`, and if it is not already revoked sets `AdmissionState::Revoked`, writes the `KIND_REVOKED` delta entry
and emits `AdmissionRevoked`, exactly as `RevokeAdmissionsForRegistration` does per admission. Idempotent on
replay. Admission may already import `Konventix\Staffing\Events\*` (import-boundary test). A person with two
accepted shifts holds two crew admissions (one per assignment, as `IssueCrewAdmission` works today); releasing one
revokes one, and the door keeps admitting on the other.

## 4. Console surfaces

All pages live under the admin host, routes in `app-modules/staffing/routes/admin/staffing.php`, entry from the
event dashboard next to the agenda and attendees buttons (the Event module's `Dashboard.vue` gains a link driven by
`modules.staffing`), plus a "Staffing" navigation item in `AREA_ADMIN` that opens the roster of the selected event.
Console copy is English; `lang/de.json` carries the German lines (ADR-0068).

### 4.1 Roster board — `/admin/events/{event}/staffing`

One page per event with a **List** / **Timeline** toggle (remembered in localStorage, list by default) and a shared
toolbar: team filter, day filter, **Gaps only**, **Mine**. Both views render the same `RosterData` (event summary,
teams, shifts with roles, assignments with profile names, capability booleans) and share the shift panel and every
action, so the plan has one Data object and one set of routes.

**List view.** Shifts grouped by event day (from `staffing_event_summaries.days`; a shift belongs to the day whose
date its start falls on in the event timezone; before or after the calendar it lands in an "Other" group), ordered
by start. A shift row shows team, title, time, state (Draft / Published / Cancelled) and "filled / required"
across its roles; a gap (accepted below required on a published shift) tints the row. A row expands to its roles;
each role renders one chip per required slot plus one chip per surplus offer:

- filled chip: name (display name, handle beside it) and state; **Give back** on the viewer's own chip, **Release**
  on others (needs `manage-assignments`), both with a confirmation that names the badge consequence;
- offered chip (amber): **Confirm** and **Decline** (needs `manage-assignments`);
- empty chip: **Take this** (needs `claim-own-shifts`; reads "Request" on an approval team) and **Assign** (needs
  `manage-assignments`, opens §4.3).

Per shift: **Edit** (§4.2), **Publish**, **Cancel** (confirmation lists the people who will be released).

**Timeline view.** One event day at a time (day switcher; days from the summary), hours across in the event
timezone (from the earliest shift start floor to the latest end ceiling, at least 08:00–24:00), one lane per team
down the side. A shift is a block spanning its time, coloured by coverage: green when every role is filled, amber
while offers are pending, red for a gap, grey for a draft, struck through for cancelled; the block shows the title
and "filled / required". Overlapping shifts in a team stack into sub-lanes. Clicking a block opens the same shift
panel as the list row (roles, chips, actions). Horizontal scroll on a phone, full width on a laptop. One Vue
component on a CSS grid, no calendar library.

**Drag editing (D-STF-06).** Dragging a block moves it in time and, across lanes, to another team; dragging an
edge changes start or end. Snap 15 minutes, minimum 30 minutes, kept within the displayed day. A drop sends the
ordinary `UpdateShift` request with the block's `version`; the block is drawn optimistically and snapped back with
a toast when the server refuses. Moving or resizing a published shift with accepted helpers asks for confirmation
first. A drag starts after a long-press on touch so the page still scrolls; pointer events throughout. The dialog
in §4.2 is the keyboard path to the same edit.

### 4.2 Shift editor (dialog)

Create and edit share one dialog: team, title, day, start and end time, and an inline roles list (name, admission
role, required headcount) with add and remove. Creating a shift with its roles is one submit; the shift is a draft
until **Publish**. `useForm` + `useUnsavedChanges` (ADR-0038). Server refusals (times outside the event, headcount
below filled, version conflict) come back as form errors; a version conflict additionally reloads the roster after
the toast "Changed by someone else, reloaded".

### 4.3 Assign dialog

A search box over the brand's `staffer_profiles` (display name, handle, email; one field), a result list of at most
20, assign on pick. Refusals (full, already signed up, unpublished) are form errors, as in the check-in dialog.

### 4.4 Teams — `/admin/events/{event}/staffing/teams`

A small list: name, area tag, approval switch, shift count. Create and edit in a dialog; delete only when the team
has no shifts (the button is disabled with the reason).

### 4.5 Event dashboard link and console entry *(amended 2026-09-28)*

Admin-dashboard slots are hidden for every gateable module (the registry gates on the ambient brand, which the
admin host never has), so there is no Staffing card. Instead the Event dashboard shows a **Staffing** button
behind a `modules.staffing` flag (the agenda button's pattern), and the roster header carries the summary line
(published shifts, filled / required, open offers, "your next shift" for the viewer). The "Staffing" navigation
item (admin area, `staffing.view-roster`) opens `/admin/staffing`, a small page listing the scope's events from
`staffing_event_summaries` with team and shift counts, each linking to its roster; navigation URLs are static, so
the page stands in for "the selected event".

### 4.6 Concurrency

`shifts.version` is sent with every roster and editor payload and compared in `UpdateShift`; a stale write is
refused (422 with a form error on `version`), never merged. Assignment actions are already serialised by the row
lock in `ClaimShiftRole`; the same lock pattern applies to `AssignShiftRole`.

### 4.7 Public crew section (D-STF-11)

Staffing contributes a component to the `event.landing` slot when the module is active for the brand and the event has at least one team with a listable, accepted member. `CrewSectionData` carries, per team ordered by name: `name`, `area`, and `members` (ordered by handle): `handle`, `displayName`, `avatarUrl`, `onDutyNow` (bool). A member is listed when they hold an **accepted** assignment on a **published, not cancelled** shift of that team and their `staffer_profiles.listed` flag is true (projected from Identity's `listedInAttendees`). `onDutyNow` is true when one of those shifts covers the request instant in the event timezone; the payload is computed per request from a single query (teams → shifts → assignments → profiles), cached for 60 seconds per event because the landing page is public and unauthenticated. Handles are shown per ADR-0065; emails and shift times never leave the server. The section renders as a card grid (team name, area badge, avatar row with handle and an "on duty" dot), collapsed to a count when a team has more than twelve members, and is hidden entirely when nothing is listable. No links into the console.

## 5. Access and gating

- Every admin route sits behind the console middleware stack (`web`, operator host, `auth`,
  `can:platform.access-admin`). With #163 option A, brand roles resolve on the admin host for the selected brand, so
  a Helper or Staffing Lead reaches these pages without being Operator Admin. Until #163 lands, only Operator
  Admin can open them; the pages must not assume otherwise.
- Controllers gate on the existing enum: `view-roster` (both views, teams list), `manage-teams`, `manage-shifts`
  (create, edit, publish, cancel, drag), `manage-shift-roles` (the roles list inside the editor), `manage-assignments`
  (assign, confirm, decline, release others), `claim-own-shifts` (take, give back own). An `AssignmentPolicy`
  enforces ownership for take and give back.
- Module gate (ADR-0003): controllers check `ModuleGate::isActiveForBrand('staffing', $brandId)` (Agenda's pattern)
  and 404 otherwise; the dashboard link and card, the navigation item and the listeners are gated the same way.
- Operator scoping: a module-local `ScopesToOperator` copy resolves the event through
  `staffing_event_summaries` within the operator's brands (Competition's shape, including the feature check).
  Queries use `withoutBrandScope()` on the admin host (ADR-0029) with an explicit `brand_id` predicate.
- Default roles (D-STF-10) are declared in `StaffingServiceProvider::defaultRoles()` and materialised by
  `permissions:sync` and module activation (ADR-0045). `docs/operations.md` names them and says they need #163
  to be useful.
- Audit: publish, cancel, assign, confirm, decline and release write `AuditableEvent` entries with the actor, as
  console check-ins do. Self-claim and give-back are audited too, actor = holder.

## 6. Data and GDPR

- `StaffingGdprHandler::export()` adds the profile row and `assigned_by_user_id` on assignments the subject
  assigned to others. `delete()` stays a no-op for assignments (roster history is the brand's record); the profile
  row is scrubbed by the replayed profile event and its `email` nulled by the handler.
- `staffer_profiles.email` exists for the assign search only; it is never shown on the board (display name and
  handle are), never sent in `RosterData`. `staffer_profiles.listed` (from `listedInAttendees`) gates the public crew section (§4.7); a member who turns listing off disappears from it on the next profile event.
- Nothing from Staffing reaches the brand site; the crew list for the door name tag (#328) will be read through a
  contract Staffing binds later, not by the PWA reading these tables.

## 7. Testing

Pest, one runner at a time, focused runs during development; the MR pipeline runs the suite.

- **Projections:** profile and event summary upsert from events, ignore inactive brands, and converge on replay.
- **Actions:** every row of §3.3, including version conflict, cancel releasing everyone with the reason, assign
  ignoring `requires_approval`, decline emitting nothing, and events raised only after commit (a listener that
  throws must not roll back the write — the existing rule's test shape).
- **Badge:** release revokes exactly the crew admission of that assignment and writes the delta entry; replay is
  idempotent; two accepted shifts leave the other badge valid.
- **HTTP (admin host):** each route 403s without its capability, 404s for another operator's brand and when the
  module is off, 200 with the expected `RosterData` shape; take and give back refuse another person's chip;
  drag update is the same endpoint as the dialog edit.
- **Front end:** the timeline layout (lane assignment, sub-lanes for overlaps, snap and minimum length) is a pure
  function with a Vitest file; the form-field wiring rule and `TranslationCatalogTest` cover the new pages.
- **Demo seed:** `DemoStaffingSeeder` already builds two teams, three shifts and a pending offer; the runbook adds a
  console walk-through (publish the draft, assign, confirm, cancel).

## 8. Not in this design

Everything in D-STF-09; any attendee-facing side beyond the read-only crew section (D-STF-04, D-STF-11); notifications of any kind; a helper-side
"my shifts" page or hub card; qualifications and availability on the profile; the crew-list contract for the door
PWA (specified with #328); the validity window of crew badges (#134, second half); unpublishing a shift.
