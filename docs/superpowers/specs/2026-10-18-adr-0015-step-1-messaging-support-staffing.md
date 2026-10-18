# ADR-0015 step 1 (0.27.0) — Messaging, Support, Staffing, FAQ, Extensibility, platform blocks, dashboard foundation

Date: 2026-10-18. Addendum to `2026-10-18-adr-0015-completion-design.md` (§3 step 1) and `2026-10-17-console-dashboards-design.md`. Milestone 0.27.0. Measured on develop 601b1152.

Standard unchanged (umbrella §4.1). This addendum lists per module what converts, the rulings where the code does not fit the standard as-is, and every deliberate behaviour change (§8).

## 1. Cross-cutting rulings

**R1 — Guests and public callers.** An anonymous write or read dispatches as a named system actor, the way Gallery's and Agenda's public reads already do: `Actor::system('<module>:guest-<what>')` / `'<module>:public'`. The guest's proof (signed link, throttle, form validation) is checked by middleware or the controller before the dispatch, as today. No exemption list in the guard.

**R2 — Services that are not operations move out of `src/Actions`.** A class that writes nothing on its own behalf, or that is the module's send API every other module calls, is not an operation performed for an actor. It moves to a non-`Actions` namespace with its class name unchanged, so the guard's rule 1 holds without exceptions. Callers change only their `use` line.

**R3 — Viewer-wide UI flags without a row.** A flag that is the same for every row on the page (e.g. "may create shifts") reads `$dispatcher->can(<Action>::class, <the page's subject>)` when the Action's subject is on the page (an event, a brand). Where the page has no single subject the Action takes, the flag reads `Actor::can(<Action>::capability())` — still tied to the Action's declared capability.

**R4 — Participant denials answer 404.** Participant controllers fetch the row through an own-row Query first (`firstOrFail()` → 404 for someone else's row), then dispatch; an `AuthorizationDenied` cannot then surface as 403 for a foreign row.

**R5 — Already converted modules join the guard now.** Agenda, Commerce, Community, Content, Gallery, GameOps and Sponsoring enter the guard's module list in step 1. Two of them break rule 4 today and are fixed here: `SponsoringServiceProvider.php:257` (the competition-sponsors link: `Gate::allows(SelectEventSponsors)` → `Actor::can(SyncCompetitionSponsors::capability())` per R3, the slot has no row the Action takes) and `community/src/Rooms/RoomAccess.php:191` (`Gate::forUser($user)->allows(ModerateCommunity)` → `Actor::fromPrincipal($user)->can(Permission::ModerateCommunity)`). The per-module `AuthorizationArchitectureTest.php` copies stay until 0.31.0.

## 2. Platform

| Piece | Decision |
| --- | --- |
| `ActionDispatcher::canQuery(string $query): bool` | After `can()`. `InvalidArgumentException` when the class is not a `Query` (as `query()`); `false` on `MissingActor`; otherwise `$actor->can($query::capability())`. No audit, no log |
| Denial log | One private `logDenial()` in the dispatcher, called on every denied `dispatch()` and every denied `query()`: `Log::warning('authorization.denied', ['kind' => 'action'\|'query', 'class' => …, 'capability' => …, 'actor_type' => …, 'actor_id' => …])`. The compliance audit row for denied Actions stays as is; denied Queries get no audit row (ADR-0015 "Denials") |
| `NavigationItem::$query` | New `?string $query` (class-string of a `Query`). `NavigationRegistry` shows an entry with a `query` when `canQuery()` holds; an entry without one still uses `permission` until 0.31.0. Step-1 modules switch their entries: Messaging (3), Support (2 console + 1 account), Staffing (1), FAQ, Extensibility |
| Guard | `tests/Unit/ArchitectureTest.php` gets the authorization section of umbrella §5, rules 1–4, over `CONVERTED_MODULES` = agenda, commerce, community, content, gallery, game-ops, sponsoring, messaging, support, staffing, faq, extensibility. Rule 4's allowlist: `platform/src/Authorization/Actor.php`, `app/Providers/ObservabilityServiceProvider.php`. Each rule is proven once on a planted violation (a fixture under `tests/Fixtures/`) |
| Policy hook | `ModuleServiceProvider::policies()` / `registerPolicies()` (`Gate::policy`) removed together with Staffing's `AssignmentPolicy` (§5) |
| `BrandTimezones` contract | `Konventix\Platform\Brands\BrandTimezones::for(string $brandId): string`. Platform binds a default returning `config('app.timezone')`; Messaging rebinds it to its `ResolveBrandTimezone`. Needed by the dashboard (Platform may not import Messaging) |

## 3. Messaging

**R2 applied.** `SendMessage`, `MessageAlreadyLogged`, `ResolveBrandTimezone`, `SummariseMailWave` and `SendAnnouncementTestMail` move from `Konventix\Messaging\Actions\` to `Konventix\Messaging\Sending\`. They are the send API (≈45 callers in nine modules, a public form among them) or readers; making them authorizing would put an actor on every mail. The ArchitectureTest cross-module allowlist (`ArchitectureTest.php:101`) gains the segment `Sending`; the old segment stays for the console Actions nobody outside imports. The messaging SPEC's "send API" paragraph names the new namespace.

| Surface | Actions (capability) | Queries |
| --- | --- | --- |
| Mail settings console | `UpdateBrandMailSettings`, `SendTestMail` (`ManageSenderIdentity`, brand row) | `MailSettingsQuery` (rows narrowed to the console scope instead of loading all and filtering in PHP) |
| Message log console | `ResendMessage` (`ResendMessage`, row brand in scope) | `MessageLogQuery` (index and template options, narrowed to the console scope), `MessageQuery` (detail and resends), `MessageContentQuery` (`ViewMessageContent`; the `canViewContent` flag becomes `canQuery(MessageContentQuery)`) |
| Templates console | `SaveTemplateOverride`, `ResetTemplateOverride` (`ManageMessageTemplates`, brand) | `TemplateOverridesQuery`; the code catalogue is not a table and stays in `TemplateRegistry`; preview stays a read (no Action) |
| Suppressions (no UI yet) | `AddSuppression`, `LiftSuppression` (`ManageSuppressionList`) | — |
| Notifications (participant) | `MarkNotificationRead`, `MarkAllNotificationsRead`, `ArchiveNotification`, `UnarchiveNotification`, `ArchiveReadNotifications` (`Capability::Authenticated`, own row) | `InboxQuery` (wraps `InboxScope`, host-aware as today) |
| Preferences and push (participant) | **new** `UpdateNotificationPreferences`, **new** `RegisterPushSubscription`, **new** `RemovePushSubscription` (today direct writes in the controllers) | `NotificationPreferencesQuery` |
| System | `FlushHeldMessages` as `messaging:flush-held` (system-only rule: capability `ManageSenderIdentity`, `authorize()` passes only system actors, the precedent of Commerce's `ExpireCarts`) | — |

The message detail's `recipientUrl` gate on `identity.view-users` becomes `Actor::can('identity.view-users')` until Identity converts in 0.31.0. Merge, projection, GDPR and prune listeners stay direct (D1/D4).

## 4. Support

`SupportRequest` carries `filed_on_brand_id` (null = filed from the console), which the dispatcher's brand guard does not see. **Ruling:** a row rule `Actions/Concerns/ChecksSupportScope` — system passes; otherwise the console scope allows all brands, or allows `filed_on_brand_id`, or the row is a console report filed by the actor — the rule `visibleRequests()` applies today. Every console Action and `SupportRequestsQuery` use it; a foreign row stays a 404.

| Surface | Actions (capability) | Queries |
| --- | --- | --- |
| Request console | `AssignSupportRequest` (the "assignee holds triage" check and the `support.request.assigned` audit move into the Action), `MarkKnownIssue`, `PostSupportMessage`, `SetExternalReference` (audit moves in), `TransitionSupportRequest` — all `TriageRequests`; **new** `MarkSupportRequestSeen` (`ViewRequests`) for the automatic Received → Seen on opening a request, which a viewer without triage performs today | `SupportRequestsQuery` (inbox with its filters and assignee options), `SupportRequestQuery` (detail with messages and escalations) |
| Escalation (operator-level) | `SaveEscalationGroup` splits into **`CreateEscalationGroup`** and **`UpdateEscalationGroup`** (it has no `handle()`); `DeleteEscalationGroup`, `SaveEscalationStages` — all `ManageEscalation`, row rule "group or stages belong to the current operator" (`OperatorContext`) | `EscalationSettingsQuery` |
| System | `EscalateSupportRequest` as `support:escalate`; its `opened()` entry becomes **`StartEscalation`**, dispatched by `EscalateOnRequestOpened` as `support:escalate-on-open` (the listener's direct `next_escalation_at` write in its catch moves into the Action); `PurgeSupportRequests` as `support:purge-requests` — system-only rule, capability `ManageEscalation` | — |
| Reporter (participant) | `OpenSupportRequest` (`Capability::Authenticated`, a signed-in person opens for themselves; the guest form dispatches as `support:guest-open`, R1), `PostReporterReply` (own row; the signed guest link as `support:guest-reply`), `ReissueSupportLink` (guest only, `support:guest-link`) | `MySupportRequestsQuery` (own rows, R4); guest link reads as `support:guest` |

The six helper classes in `src/Queries` (`EscalationGroups`, `EscalationStages`, `KnownIssues`, `RequestViewers`, `SupportNoticeRecipients`, `TriageHolders`) are permission-holder and settings lookups used by Actions and system code, not reads for an actor. They move to `src/Lookups/` (R2) so `src/Queries` holds only `Query` classes. `KnownIssues` stays the public cached read it is.

## 5. Staffing

| Surface | Actions (capability) | Queries |
| --- | --- | --- |
| Teams | `CreateTeam`, `UpdateTeam`, `DeleteTeam` (`ManageTeams`) | — |
| Shifts | `CreateShift`, `UpdateShift` (`ManageShifts`; `authorize()` adds "roles given or changed → `ManageShiftRoles`", today two `Gate::authorize` calls in the controller), `PublishShift`, `CancelShift` (`ManageShifts`; `CancelShift` keeps calling `ReleaseAssignment` inside) | — |
| Assignments | `AssignShiftRole` (`ManageAssignments`; the "target is a brand member" check moves from the controller into the Action, same validation message), `ConfirmAssignment`, `DeclineAssignment`, `ReleaseAssignment` (`ManageAssignments`) | `AssignableMembersQuery` (the assign picker's member search) |
| Own shifts | `ClaimShiftRole` (`ClaimOwnShifts`, only for oneself); **new** `GiveBackShift` (`ClaimOwnShifts`, holder only; calls `ReleaseAssignment` inside) replaces `AssignmentPolicy::giveBack` | — |
| Roster pages | — | `StaffingEventsQuery` (event chooser with team and shift counts), `RosterQuery` becomes a real `Query` (`ViewRoster`, `for(Actor, EventSummary)` returning the teams builder); assembling `RosterData` moves to `src/Roster/RosterAssembler.php` |

Row rule: `Actions/Concerns/ChecksConsoleBrand` with the module gate, as `ScopesToOperator` checks today. The five `roster.can.*` flags and `canManageTeams` come from `$dispatcher->can(<Action>::class, $event)` (R3); `manageShiftRoles` and `claimOwnShifts` read `Actor::can(Permission::ManageShiftRoles)` / `Actor::can(ClaimShiftRole::capability())` (R3, no single row). `DemoStaffingSeeder` dispatches as `staffing:demo-seed`. `AssignmentPolicy` and the provider's `policies()` go.

## 6. FAQ and Extensibility

- **FAQ**: `Api/FaqEntryApiController.php:61` reads `FaqCategory` directly in a subselect; the subselect moves into the entries Query. Joins the guard.
- **Extensibility**: `ApiTokenAdminController::index` (`Gate::authorize` :33, `DB::table('model_has_roles')` :37, `ApiToken::query()` :48, `Role::query()` :51) reads through **new** `ApiTokensQuery` and `AssignableTokenRolesQuery`; `RevokeApiToken` gets `AuthorizesRows` (the token belongs to the current operator). Joins the guard.

## 7. Dashboard foundation and the step-1 cards

Built per `2026-10-17-console-dashboards-design.md`, with these rulings where the code differs from what that spec assumed:

| Spec assumed | Code | Ruling |
| --- | --- | --- |
| Cards register into `admin.dashboard.*` slots via `SlotRegistry` | `SlotRegistry` gates on the ambient brand (none on the admin host) and has no query or endpoint field | A dedicated `Konventix\Platform\Dashboard\DashboardCards` registry, filled through a new `ModuleServiceProvider::registerDashboardCards()` hook. A card names `key`, `module`, `zone` (`operator`\|`next-event`\|`trends`\|`community`), `component`, `endpoint` (route name), `query` (class-string), `order`. The page offers a card when its module is active for one of the selected brands (`ModuleGate::isActiveForBrand`) and `canQuery($card->query)` holds |
| Selection from `ConsoleScope` | `ConsoleScope::brandIds()` is the user's reach; the selection is `ConsoleSelection::brandId()` (null = all brands) | Selected brands = `[ConsoleSelection::brandId()]`, or `ConsoleScope::brandIds()` when null |
| "All brands" uses the operator's time zone | Operators have no time zone; brand zones live in Messaging | Via `BrandTimezones` (§2). One brand → its zone. All brands → their shared zone if they share one, otherwise UTC, and the period picker says "Zeiten in UTC" |
| `DashboardCache` keyed by sorted brand ids | `BrandCache` is per brand | One entry per brand: `BrandCache::rememberIn($brandId, 'dashboard', "{module}:{card}:{period->key()}", …, 300)`; "All brands" combines the per-brand entries, which is also the per-brand breakdown |
| Messaging: "mail quota used this month" | No monthly quota; budgets are per hour and per day (`MailQuota::usage`), and brands without their own SMTP share one budget | The card shows the current hour and today against their limits, per **budget** (a shared budget appears once, labelled as shared), plus mails sent per bucket from `messaging_messages.sent_at` |
| Polling helper | None combines an interval with a visibility pause | New composable `resources/js/composables/usePollWhileVisible.ts`; "an event of the brand runs" comes from the shared prop `admin.selection.running` |

Step-1 cards:

- **Attention — support:** open requests (count; link `/admin/support-requests`) and the age of the oldest unseen (link `?state=received&sort=created_at&dir=asc`), through `SupportRequestsQuery`. The `(state, created_at)` index covers both.
- **Community & reach — messaging:** mails sent per bucket (`channel = mail`, `status = sent`, `sent_at` in the period) and the quota budgets. New index `messaging_messages (brand_id, channel, sent_at)`.

The operator zone keeps today's `DiagnosticsCard` and count tiles until 0.31.0. Platform ships `DashboardPeriod`, `DashboardCards`, `AttentionRegistry` with `AttentionProvider`/`AttentionItem` and the failure guard, `DashboardCache`, the page's zones, `DashboardCard.vue`, `PeriodPicker.vue`, `AttentionList.vue` (deferred prop), and the charts `LineChart` (multi-series, existing single-series props kept), `BarChart`, `Sparkline`, `ProgressList`. More than five series (brands) fold into "Weitere" because the theme has five chart colours.

## 8. Deliberate behaviour changes

| # | Module | Change | Who notices |
| --- | --- | --- | --- |
| 1 | Messaging | The message log's Queries (list, template filter options, detail, resend) narrow to the console scope explicitly. Brand users were already limited by the brand scope (404 for another brand's message, pinned in `MessageLogAdminTest`); the template filter options were not and now list only the person's brands | Brand-role console users see only their brands' template names in the filter |
| 2 | Messaging | Template preview checks the selected brand against the console scope like edit/save/reset do | Nobody in normal use |
| 3 | Support | The nav badge counts only requests the person may see (as the queue does), not all open requests | Brand-role console users: the badge matches their queue |
| 4 | Staffing | Saving a shift whose roles changed, without `staffing.manage-shift-roles`, on a stale version answers 403 before 409 (the capability is checked before the version) | Nobody in normal use (the UI hides role editing without the permission) |
| 6 | Staffing | The write endpoints find their rows through Queries that need `staffing.view-roster`; a role holding a manage capability without view-roster now gets 403. In the converted write endpoints the finder Queries (view-roster) and the request validation also run before the write Action's capability check, so a person with view-roster but without the write capability gets 404 (unknown or foreign id, module off) or a validation error instead of 403 for a hand-crafted request, and 403 for a valid request (re-establishing 403-first would need one finder Query per write capability, nine classes, or a controller-side check that ADR-0015 removes; the refusal still happens, only the status code differs for requests the UI never sends) | Nobody with the default roles (Staffing Lead and Helper both hold view-roster) and nobody using the UI; only a custom role built without view-roster, or a hand-crafted request |
| 7 | All | Every denied Action and Query writes an `authorization.denied` WARNING log record | Operations (VictoriaLogs) |

No permission is added, renamed or regranted in step 1.

## 9. Issues (milestone 0.27.0)

One German issue each: platform blocks (§2), Messaging (§3), Support (§4), Staffing (§5), FAQ + Extensibility (§6), dashboard foundation and charts (§7), dashboard cards support + messaging (§7). #427 is ticked off for Messaging, Support and Staffing.
