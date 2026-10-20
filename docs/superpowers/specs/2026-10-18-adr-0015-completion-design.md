# ADR-0015 everywhere, then 1.0.0, before SX31 — design

Date: 2026-10-18. Target: minor releases 0.27.0 → 0.31.0, then 1.0.0 as a tag bump; every step on prod before the SX31 freeze (soft freeze 2026-11-18 00:00 – 2026-11-22 24:00 Europe/Berlin). Standard: Part D of `2026-10-05-release-0-21-0-design.md` (D1, D2, D4), unchanged. Issue: #427 (order of modules), #385 (rest after the token API). Builds with: `2026-10-17-console-dashboards-design.md`.

## 1. Intent

Seven modules already authorize on Actions and Queries (Commerce, Community, Agenda, Sponsoring, Content, Gallery, GameOps), as the token API does. The rest of the app still decides in controllers. After this work every write in every module is an authorizing Action, every read a controller makes is a Query, what the UI offers comes from the same objects that enforce, and one architecture test keeps it that way. The console dashboards are built along the way, in the same steps. All refactoring ships in minor releases; 1.0.0 changes no code — it is the tag bump that marks the app as fully converted.

Agreed with the operator on 2026-10-18:

| Question | Decision |
| --- | --- |
| Scope | Every remaining module plus the code outside controllers (UI flags, channels, rooms, nav, hub) |
| Delivery | Module by module in minor releases 0.27.0 – 0.31.0; **all before SX31**. 1.0.0 is only a tag bump after every module is converted; 1.0.x is what runs at SX31 |
| Order | Event-critical modules early (more time on prod before SX31); platform and the app-wide guard last |
| Dashboards | Each step builds the dashboard cards of the modules it converts; the dashboard spec stays as written |
| Behaviour | Same by default; deliberate changes (permission clean-ups, tightened checks) allowed, listed per step in its addendum |
| End state | One app-wide guard; no Laravel gate anywhere outside the platform's authorization code and the ops-dashboard gates; nav/hub visibility from Query capabilities; the last Laravel policy goes |

Konventix runs one operator per instance; cross-operator cases are not findings.

## 2. Where we stand (measured 2026-10-18, develop 83560943)

| Module | Actions without `AuthorizingAction` | `Gate::`/`->authorize(` in controllers | `->handle(` in controllers | Queries |
| --- | --- | --- | --- | --- |
| competition | 68 of 72 | 61 | 60 | 4 |
| platform | 37 of 46 | 54 | 34 | 2 |
| admission | 33 of 33 | 21 | 25 | 4 |
| resources | 25 of 32 | 30 | 23 | 7 |
| registration | 24 of 32 | 24 | 11 | 3 |
| messaging | 18 of 18 | 14 | 10 | 0 |
| identity | 14 of 17 | 9 | 9 | 2 |
| event | 13 of 17 | 24 | 12 | 1 |
| staffing | 12 of 12 | 22 | 14 | 1 |
| support | 12 of 13 | 16 | 12 | 6 |
| compliance | 8 of 18 | 22 | 1 | 1 |
| faq | 0 of 10 | 3 | 0 | 4 |
| extensibility | 0 of 3 | 2 | 0 | 0 |

Besides: 65 job/listener/command files call Actions with `->handle()`; about 38 Laravel gate calls sit outside controllers (§4.3); one Laravel policy remains (Staffing `AssignmentPolicy`, registered through `ModuleServiceProvider`'s policy hook). `ModuleGate` and `WaitingRoomGate` match `Gate::` in a grep but are module switches and the waiting room, not permission checks; they are untouched.

## 3. Steps

| Step | Release | Conversion | Dashboard (per `2026-10-17-console-dashboards-design.md`) | On prod by |
| --- | --- | --- | --- | --- |
| 1 | 0.27.0 | messaging, support, staffing (policy removed), faq and extensibility (guard only); platform building blocks §4.1, §4.2, §6.1 | Platform foundation: `DashboardPeriod`, `AttentionRegistry`, `DashboardCache`, the four slots, `DashboardCard`, `PeriodPicker`, `AttentionList`, `LineChart` multi-series, `BarChart`, `Sparkline`, `ProgressList`. Cards: support (open requests, oldest unseen), messaging (mails sent, quota this month) | 2026-10-22 |
| 2 | 0.28.0 | admission, registration | registration (tickets vs. capacity, confirmed per bucket, sales curve vs. previous event), admission (turnout per event, checked in now) | 2026-10-27 |
| 3 | 0.29.0 | resources (incl. #385 `ExportPlan`, `SavePlan`), event | resources (places booked/held/free/unplaced, claims without a place), event (next event) | 2026-10-31 |
| 4 | 0.30.0 | competition | competition (open disputes, unconfirmed scores) | 2026-11-05 |
| 5 | 0.31.0 | identity, compliance remainder (incl. #385 `UpdatePolicyVersion`), platform; the guard covers all modules (§5) | operator zone (mail quota per brand, data-subject requests, system links), identity (new members), the already converted modules' cards: commerce (revenue/refunds, Vorkasse past due, payments pending), community, gallery | 2026-11-09 |
| — | 0.31.x | SX31 run-through and fixes (§6.3) | — | 2026-11-10 – 11-15 |
| — | **1.0.0** | tag bump only (§3.1) | — | 2026-11-17 |

**Cut-off.** A step not on prod by 2026-11-11 moves to after SX31. When a step runs late, its dashboard cards slip before its conversion does. 0.26.x hotfixes may interleave at any time.

### 3.1 1.0.0

1.0.0 is a release of the last 0.31.x code with only the version and the changelog changed — no feature, fix or migration of its own. It is cut when:

- every step (0.27.0 – 0.31.0) is on prod;
- the guard (§5) covers every module with no list;
- the run-through (§6.3) has no open blocker.

It rolls out like any release (dev and staging automatically, prod after the operator's go) and must be on prod before the freeze. If a step misses the cut-off, SX31 runs on the latest 0.x and 1.0.0 follows after SX31, once the last step has shipped. Fixes after 1.0.0 are 1.0.x.

## 4. The pattern applied

### 4.1 Converted (Part D, unchanged)

- Every class in `src/Actions` (except `Concerns/`) implements `AuthorizingAction`, plus `AuthorizesRows` when its subject is a row, and is reached through `ActionDispatcher::dispatch()` or from another Action. Actions that only run inside another Action keep being called with `->handle()` there and declare the capability of the operation they serve.
- Jobs, listeners, commands and webhooks dispatch as `Actor::system('<module>:<what>')`.
- Every console, participant and public read a controller makes is a `Query` run through `$dispatcher->query()`; public reads without an account dispatch as `Actor::system('<module>:public')`.
- Participant operations declare `Capability::Authenticated` with the real rule in `authorize()` / `for()`; their denials answer **404**, console denials **403**. Business refusals keep their own exceptions.
- Brand isolation: console Actions use the `ChecksConsoleBrand` shape; the dispatcher's brand guard turns a foreign row into a 404.
- Read-model projection listeners and `Move<Module>DataOnAccountsMerged` listeners write their own tables directly (D1, D4).
- A class in `src/Actions` that writes nothing moves out of `src/Actions` (a calculator, not an operation), as `ResolveCreditNoteLines` did.

### 4.2 `ActionDispatcher::canQuery()`

```php
/** @param class-string<Query<Model>> $query */
public function canQuery(string $query): bool
```

True when the resolved actor holds `$query::capability()`; false without an actor. It does not run `for()` — the row narrowing is not a yes/no. Combined with `as(Actor::fromPrincipal($user))` it answers where no request user is resolved (channel joins). Added in step 1; the dashboard spec's card filter and attention registry use it.

### 4.3 Laravel gate calls outside controllers

| Today | Where | After |
| --- | --- | --- |
| UI flags via `Gate::allows` in Data, Queries, desk classes | `BoardPowersData`, `TournamentDesk`, `DeskInbox` (competition); `RosterQuery` (staffing); `RegistrationSeatCardQuery` (resources); `EntranceTabs` (admission); the sponsor link in `SponsoringServiceProvider` | Buttons: `$dispatcher->can(<Action>::class, …)`; links and tabs: `$dispatcher->canQuery(<Query>::class)` |
| Channel and room access via `Gate::forUser` | `BoardChannel`, `DeskChannel`, `AnswersForCompetitionRooms` (competition); `RoomAccess` (community) | `$dispatcher->as(Actor::fromPrincipal($user))->canQuery(…)` for reads, `->can(…)` for writes |
| Nav and hub entries with a `permission:` string, checked via `->can()` / `Gate::forUser` | `NavigationRegistry`, `HubRegistry`, the module providers that register entries | An entry names the Query of its target page (`query: OrdersQuery::class`); visible when `canQuery()` holds. Both fields are accepted until 0.31.0; 0.31.0 removes `permission` |
| Module-activation notice | `ModuleInactiveInConsole` (platform) | `canQuery`/`can` of the module-activation operation |
| Diagnostics links | `PlatformServiceProvider::diagnosticsLinks()` | `Actor::fromPrincipal($user)->can(Permission::ViewDiagnostics / ViewRequestLog)` — external tools, no Query |
| Pulse, Horizon, Telescope gates | `ObservabilityServiceProvider` (`Gate::define`, `Gate::check`) | Stays: the packages require a Laravel gate. The rule body becomes `Actor::fromPrincipal($user)->can(…)`. The only allowed `Gate::` outside Platform's authorization code |
| Policy hook | `ModuleServiceProvider` (`Gate::policy`), Staffing `AssignmentPolicy` | Removed in step 1 |

`Actor::can()` stays the capability primitive. UI visibility prefers `can()` / `canQuery()` so a button and its gate cannot drift; plain `Actor::can()` is for checks with no operation behind them (external tools).

## 5. The app-wide guard

`tests/Unit/ArchitectureTest.php` has the authorization section, built in step 1 over a list of converted modules that each step extended. Since 0.32.0 the guard covers every module and `app/` with no list; the per-module `AuthorizationArchitectureTest.php` copies are folded in (step-5 addendum R67). It pins `app/` and `app-modules/*/src`, not tests:

1. every file in `src/Actions` (except `Concerns/`) implements `AuthorizingAction`; every file in `src/Queries` implements `Query`;
2. no file in `src/Http/Controllers` (webhooks included) or `app/Http/Controllers` contains `Gate::`, `->authorize(`, `->handle(`, or reaches a model statically (`Model::…`, `new Model`); naming a model as a type (route-model binding, a parameter, a Query result) is allowed (#507, step-5 R68);
3. no file in `src/Jobs`, `src/Listeners` or `src/Console` calls an Action with `->handle(` (they dispatch);
4. no file imports `Illuminate\Support\Facades\Gate` or `Illuminate\Contracts\Auth\Access\Gate`, calls `Gate::policy`, or calls `->can(` / `->cannot(` / `->hasPermissionTo(` on a user — except `platform/src/Authorization/Actor.php` and `app/Providers/ObservabilityServiceProvider.php`, each listed with its reason;
5. `NavigationItem`, `HubCard` and `HubLink` carry no `permission` (0.32.0);
6. every system actor a module names is `<module>:<what>`.

Rule 3 covers Actions only; projection and merge listeners write their own tables and are not affected.

## 6. Process

### 6.1 Per step

1. **Addendum** `docs/superpowers/specs/2026-10-18-adr-0015-step-<n>-<modules>.md`, written from the code: per module the controllers with the Actions and Queries they dispatch, system paths with their actor names, Actions that only run inside other Actions, nav/hub entries with their Query and any visibility difference to the old `permission:`, the dashboard cards, and every **deliberate behaviour change** (new or split permission with a grant migration in the style of `platform/database/migrations/2026_10_03_110000_grant_moderate_interactions.php`; a tightened check; a changed status code).
2. The operator reviews addendum and plan together, one round per step.
3. SDD: one task per module, one per dashboard part; per-task reviews; pushed per slice; the pipeline runs the suite.
4. Release app and chart in lockstep; dev and staging roll automatically; prod after the operator's go; shipped issues to Review and assigned.

**Denial log (step 1).** Besides the compliance audit entry, a denied Action or Query writes a structured `WARNING` log record `authorization.denied` with the Action or Query class, the capability, the actor type and the actor id. Today denied Queries are not audited (ADR-0015 "Denials"); they get the log record only, not an audit row.

### 6.2 After each prod rollout

A 30-minute watch in VictoriaLogs: 403 and 404 counts from `http.request`, `authorization.denied` grouped by capability, and ERROR records. A denial that is a missing grant gets a grant migration as a hotfix; broken behaviour gets the rehearsed rollback (`docs/operations.md`, 2–3 minutes).

### 6.3 SX31 run-through (2026-11-10 – 11-17, staging)

A checklist of the event-day flows: door app check-in and re-entry, ticket purchase with Vorkasse/Abendkasse, seat pick and move, tournament desk with results and disputes, match chat and shoutbox, support requests, shift claims, the dashboard during a running event (60 s refresh). The agent runs what can be checked over HTTP; the operator walks the rest in the browser. Findings are fixed in 0.31.x before the 1.0.0 tag.

### 6.4 GitLab

Milestones 0.27.0, 0.28.0, 0.29.0, 0.30.0, 0.31.0, each with German issues: one per module conversion, one per dashboard part; milestone 1.0.0 holds one release issue (the tag bump and its criteria, §3.1). #427 is ticked off per step and closed with 0.31.0; #385's three points close in steps 3 and 5.

## 7. Testing

- Per Action: one allow, one denial (audited `authorization.denied` and logged).
- Per participant Query: a foreign row answers 404; per console Query: no capability answers 403.
- Per nav/hub entry: visible with its Query's capability, hidden without.
- Per system path: dispatches under its named actor (audit shows the actor).
- `canQuery()`: capability held / not held / no actor.
- The guard (§5), proven to fail on a planted violation once per rule.
- Dashboard cards and platform pieces: as in the dashboard spec §Testing.
- The existing module suites are the regression net.

## 8. Risks

- **False denials on prod** — a role missing a permission the old code never checked. Mitigated by the denial log and the post-rollout watch (§6.2); every known permission difference is in the addendum with a grant migration.
- **Schedule** — competition is the largest step; the cut-off (§3) decides, dashboard cards slip first.
- **Menus** — an entry whose Query capability differs from its old `permission:` disappears or appears; every difference is listed in the addendum.
- **Event critical path** — admission and registration convert in step 2, three weeks on prod before SX31.

## 9. Out of scope

Multi-operator isolation; new permissions beyond the clean-ups an addendum lists; API token actors gaining `Capability::Authenticated`; converting `ModuleGate` or the waiting-room store; the dashboard features themselves (`2026-10-17-console-dashboards-design.md`).
