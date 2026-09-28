# Brand roles in the console — design

Date: 2026-09-25. Status: approved in conversation with the operator (2026-09-25), awaiting spec review.
Release: the slice before the Staffing console (`2026-09-25-staffing-console-design.md`, #130) and the door
PWA devices page (#328). Issue: #163 (option A, ruled 2026-09-25). Closes #334. Related: ADR-0013 (capability
enums, data roles), ADR-0015 (reads are filters), ADR-0016 (global accounts, brand-filtered admin views),
ADR-0029 (operator admin host), ADR-0045 (default role sets), ADR-0010 (brand scope).

## 1. Problem

All orga work belongs in the admin console: competition desks, entrance, moderation, content, crew planning.
The brand site carries information and interaction for attendees only. But the console resolves capabilities
against the operator's ULID as the spatie team id (`ResolveBrand::handleAsOperator`), so a role granted at brand
scope, including the default "Brand Admin", never resolves there: a brand-role user who logs in on the admin host
gets a bare 403 on every URL (#163). The only way into the console today is the seeded "Operator Admin", which
holds every capability. Consequences seen in practice: door staff cannot get the attendee list without becoming
operators (#334), and every orga account is an Operator Admin.

Two things make option A more than "open the gate": console controllers assume operator scope and list across
brands behind `withoutBrandScope()`, and "Brand Admin" is materialised as *everything*, including operator-only
capabilities such as the request log and the operator settings.

## 2. Decisions (operator, 2026-09-25)

| # | Decision |
|---|---|
| D-CON-01 | Option A of #163: brand-scoped roles resolve on the admin host. The console is the one place for orga work; there is no brand-host admin surface (option B is dropped). |
| D-CON-02 | A console user is either an **operator user** (holds a role at operator scope) or a **brand user** (holds roles only at brand scope). No merging of the two scopes in one request; spatie's one-team-per-request model stays (ADR-0029). |
| D-CON-03 | A brand user always works inside one selected brand; the selection is limited to brands where the user holds a role, and switching the brand switches the resolved capabilities. |
| D-CON-04 | `withoutBrandScope()` on the admin host means "the console's visible brands", not "everything". Existing controllers keep working; an operator user sees what they see today. |
| D-CON-05 | Capabilities that only make sense for an operator are marked in their enums; brand roles cannot hold them, and "Brand Admin" loses them (option C of #163 rides along). |
| D-CON-06 | Console entry stays `platform.access-admin`; Platform appends it to every module default role at brand scope when materialising, so modules keep declaring only their own enum (ADR-0045). |
| D-CON-07 | #334 closes through this mechanism: Admission declares an "Einlass" default role; "Tournament Desk" already exists. No operator-level default roles. |

## 3. Console scope resolution

A new `ConsoleScope` (Platform, request-scoped) is resolved by middleware `ResolveConsoleScope`, registered in the
admin route group after `auth` and before `can:platform.access-admin`:

1. Load the user's role rows for this operator: roles whose `brand_id` is the operator ULID, and roles whose
   `brand_id` is one of the operator's brands (one query over `model_has_roles` joined to `roles` and `brands`).
2. **Operator user** (any operator-scope role): `kind = operator`, `brandIds = all brands of the operator`,
   `allBrandsAllowed = true`, team id stays the operator ULID (set by `ResolveBrand`).
3. **Brand user** (brand-scope roles only): `kind = brand`, `brandIds = brands where a role is held`,
   `allBrandsAllowed = false`. The console selection (`ConsoleSelection`) is coerced: if the session's brand is not
   in `brandIds`, the first visible brand is selected and stored; `setPermissionsTeamId(selectedBrandId)`.
   Ruling (final review, 2026-09-28): a brand user's data reach — `brandIds()`, `allows()`, `brand()`, `brands()`,
   `brandOptions()`, `brandNames()` and the hatch — is the selected brand only; the brands they hold a role on
   (`heldBrandIds()`, narrowed to those granting `platform.access-admin` for coercion and the selection bar) exist
   only to choose that brand, and a user with no such brand gets the `no-role` 403.
4. **No role in scope**: 403 rendered as an Inertia page `platform/errors/Forbidden` with the hint "Your account has
   no console role for this operator. Ask your operator for a role." Same page for any `AuthorizationException` on
   the admin host, with the generic text "You do not hold the capability for this page."

`ConsoleScope` exposes `kind()`, `brandIds()`, `brands()` (ordered `Brand` rows), `allows(string $brandId)`,
`allBrandsAllowed()`. It is the single source for "which brands may this console user see".

`ConsoleSelectionController` and `ConsoleSelectionData` validate the brand against `ConsoleScope::allows()` and
refuse "all" for a brand user (422). The selection bar shows only `ConsoleScope::brands()` and hides "All brands"
for a brand user. `HandleInertiaRequests::consoleSelection()` and `HasDataTableQuery::brandOptions()` read the
same list. `ConsoleEventSources::eventsFor()` filters by the scope's brands when called without a brand.

The queue restore is untouched: a job dispatched from the console carries the brand id and restores the brand
team, which is right for both kinds of user. `PropagatesBrandContextToQueue` needs no change.

## 4. Query scoping on the admin host

`BelongsToBrand::withoutBrandScope()` becomes:

- outside an operator request (commands, jobs, brand hosts): unchanged, drops the global scope;
- on the admin host: drops the global scope and adds `whereIn(brand_id, ConsoleScope::brandIds())`. For an
  operator user that is every brand of the operator (today: every brand); for a brand user it is their brands.
  Ruling (final review, 2026-09-28): for a brand user "their brands" means the one selected brand — the held
  brands are for the selection bar only, never a data scope.

The docblock keeps the rule "callers check a capability first"; the hatch now guarantees the second half of
ADR-0016 ("admin views are brand-filtered from day one") mechanically. `BrandScope` itself is unchanged
(`1 = 0` on the admin host without the hatch).

Sweep, mechanical, one plan task per module:

- The admin controllers that call `withoutGlobalScope(BrandScope::class)` directly (Event, Media, Storage
  settings, Static pages, Brands) switch to `withoutBrandScope()`, or to `ConsoleScope::brands()` where the model is
  `Brand` itself. Direct escapes in actions, GDPR handlers and commands are not request paths and stay.
- Every `Brand::query()` / `Brand::all()` used to build a picker, a name map or a count in a console controller,
  the dashboard, the roles console and `HandleInertiaRequests` goes through `ConsoleScope::brands()`. An
  architecture test (`tests/Unit/ArchitectureTest.php`) forbids `Brand::query()` and `Brand::all()` under
  `src/Http/Controllers/Admin` from then on.
- Data-table filters: `resolveSelectionFilter` with `brand=all` means "all visible brands" and is only reachable
  for operator users; for a brand user the selected brand is always applied.
- Controllers that already scope through a `ScopesToOperator` copy (Admission, Competition, the Staffing one to
  come) replace "operator's brands" with `ConsoleScope::allows()` inside `ensureOperatorOwns()`; the module feature
  check stays.
- Models without `brand_id` (users, audit log, subject requests, operator settings, settlement account, bookkeeping)
  are reachable only through capabilities that §5 marks operator-only, so no scoping change is needed there. The
  user list keeps its membership filter by the selected brand.

## 5. Capabilities and roles

**Operator-only marking.** Each module's `Enums\Permission` may implement `operatorOnly(): bool` (Platform
provides an interface and a default `false` through the catalogue). Marked cases:

- Platform: `manage-operator`, `view-cross-brand`, `view-request-log`, `view-diagnostics`, `manage-brands`,
  `manage-brand-domains`, `manage-module-activation`, `manage-storage-settings`, `manage-roles`.
- Commerce: `manage-settlement-account`, `export-bookkeeping`.
- Compliance: `view-audit-log`, `view-subject-requests`, `handle-subject-requests`, `download-subject-export`.
- Identity: `manage-users`, `lock-user`, `unlock-user`, `reset-user-two-factor`, `view-user-sessions`,
  `revoke-user-sessions`, `manage-social-providers`, `impersonate-user` (accounts are operator-global,
  ADR-0016); `view-users` stays grantable because the list is membership-filtered by brand.

`PermissionCatalog::forBrandRoles()` returns the catalogue without marked cases. `DefaultRole::everything` and
`MaterializeDefaultRoles::rowsFor()` use it, so "Brand Admin" re-materialises without operator powers on the
next `permissions:sync` (its `customized_at` is null on every brand today; a customised one is left alone and
the sync output names it). `SaveRole` refuses a marked case on a brand role (422). `PermissionHolders` and the
three "who are the operators" lookups (Messaging topics, Support triage and notification) continue to resolve
`platform.access-admin` at operator scope for operator-wide concerns and additionally at brand scope where the
concern is brand-bound (Support triage assignees for a brand's request).

**Console entry.** `platform.access-admin` stays the route-group gate. `MaterializeDefaultRoles` appends it to
every module default role at brand scope (Platform's own capability, added by Platform, not declared by the
module). Roles editor: for a brand role the capability is pre-ticked on create and shown with the note
"needed to open the console"; it can be unticked for a role that only matters on the brand site (for example a
future participant-facing moderator).

**Roles console.** `RoleAssignmentController` lists `ConsoleScope::brands()`; `store`, `edit`, `update`, `assign`
and `revoke` verify the role's brand through `ConsoleScope::allows()` (404 otherwise). The operator scope's
own role ("Operator Admin") is listed and editable only for operator users holding `manage-roles`, in its own
"Operator" group in the picker, so an operator can finally assign it without tinker. The editor renders marked
cases only in the operator group.

**Einlass (#334).** Admission declares `DefaultRole::of('admission.entrance-desk', 'Einlass', [CheckInAttendees])`.
With D-CON-06 the role enters the console and opens the attendee list and ticket pages, nothing else. Competition's
`tournament-desk` works the same way. `docs/operations.md` §"Checking a guest in at the console desk" and
§"A console page answers 403" are rewritten; the "do not give door staff a brand role" sentence goes.

## 6. Navigation and layout

- `NavigationRegistry::visible(AREA_ADMIN)` is unchanged in mechanism: `can()` now resolves against the selected
  brand for a brand user, so the sidebar shows only pages they can open. Items whose `feature` needs a brand stay
  hidden on the admin host (unchanged).
- The dashboard shows brand and page counts only to operator users; for a brand user it shows the selected brand's
  name and the module cards (`admin.dashboard` slot) that the modules gate themselves.
- The selection bar: brand picker limited to visible brands; the event picker unchanged; the running-event pill
  unchanged.
- The 403 page from §3 replaces Laravel's default on the admin host.

## 7. Documentation

- ADR-0029 gets an amendment "Brand roles resolve on the admin host (2026-09-25)": the team id follows the console
  selection for brand users; `withoutBrandScope()` is console-scoped; the "per-brand admin remains future work"
  sentence is superseded.
- ADR-0045 amendment: Platform appends `platform.access-admin` to brand defaults; operator-only capabilities are
  excluded from `everything`.
- ADR-0016 unchanged; this design implements its "brand-filtered from day one".
- `docs/operations.md`: the two sections in §5, plus a note in the release steps that `permissions:sync` narrows
  "Brand Admin" and that existing orga accounts should be moved from Operator Admin to brand roles.

## 8. Testing

- `ConsoleScope`: operator user, brand user with one and with two brands, user without roles (403 page), coerced
  selection, refused foreign selection, refused "all" for a brand user.
- `withoutBrandScope()`: unchanged outside operator requests; on the admin host constrained to visible brands
  (a model factory across two brands, assert rows).
- Per console module (one HTTP test each, using the existing helpers with a new `brandConsoleUser($brand, $caps)`
  helper in `platform/tests/Helpers.php`): list shows only own brand's rows, foreign row by URL 404s, page
  200s with the module capability at brand scope.
- Roles: Brand Admin materialises without marked cases; `SaveRole` refuses a marked case on a brand role; the
  Einlass role opens the attendee list and 403s on `/admin/orders`; operator user can edit "Operator Admin".
- Architecture test for `Brand::query()` under admin controllers.
- Existing console tests stay green unchanged (operator users are unaffected), which is the regression net.

## 9. Not in this design

Merging operator and brand capabilities in one request; brand-host admin surfaces; per-brand narrowing of the
operator-wide tables (audit log, subject requests) for brand users; role deletion; changing how brand hosts
resolve roles; the queue restore. Notification "who are the operators" lookups beyond the brand-bound Support case.
