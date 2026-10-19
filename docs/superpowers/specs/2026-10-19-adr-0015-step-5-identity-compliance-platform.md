# ADR-0015 step 5 (0.32.0) — Identity, the Compliance remainder, Platform, the final guard and the step-5 dashboard cards

Date: 2026-10-19. Status: **Draft 2026-10-19, awaiting the user's review.** Addendum to `2026-10-18-adr-0015-completion-design.md` (§3 step 5, §4, §5) and `2026-10-17-console-dashboards-design.md`. Milestone **0.32.0** (GitLab id 106; renumbered on 2026-10-19: step 4 Competition = 0.31.0, step 5 = 0.32.0, 1.0.0 = tag bump of the last 0.32.x). Measured on develop `47343760`.

Standard unchanged (umbrella §4.1). Rulings R1–R5 (step-1 addendum §1), R6–R12 (step-2 addendum §1) and R13–R20 (step-3 addendum §1) apply unchanged; the step-4 addendum (`2026-10-19-adr-0015-step-4-competition.md`, drafted in parallel) continues the numbering below R50. This addendum adds R50–R72 (§1), lists per module what converts (§2–§4), the guard's final form (§5), the dashboard cards (§6), every deliberate behaviour change (§7), what stays the same (§8), testing (§9), out of scope (§10) and the open questions (§11).

## 0. Starting point and the 0.30.0 sign-in work

0.30.0 lands before this step and changes Identity. Both of its plans write new code in the ADR-0015 standard already; this step converts only what they leave unconverted, and every task that edits a file they touch re-reads it first and anchors on content, not line numbers.

| 0.30.0 plan | Identity files it creates (already in the standard) | Identity files it modifies (step 5 edits them again) |
| --- | --- | --- |
| A — `docs/superpowers/plans/2026-10-19-social-sign-in-providers.md` (#533, partly on develop: Tasks 1–2 landed as `0a4e7c47`, `023ae750`) | `Actions/SaveSocialProviderSettings`, `Actions/SaveBrandSocialProviderOverrides`, `Actions/Concerns/ActsAsConsoleOperator`, `Actions/Concerns/AuditsSocialSwitches`, `Queries/SocialProviderSettingsQuery`, `Http/Controllers/Admin/SocialProviderSettingsAdminController`, `Http/Controllers/Admin/BrandSocialProviderOverridesAdminController`, `Social/SocialProviderSettings`, `Social/DiscordProvider`, `Settings/Overrides`, the Data classes | `Http/Controllers/SocialAuthController` (Task 3: resolver checks in `redirect`/`callback`/`complete`/`store`, still `$link->handle()` and `$complete->handle()`), `Http/Controllers/LinkedAccountController` (Task 4: `canLink`), `Providers/IdentityServiceProvider` (bindings, nav entry "Sign-in providers" with `query: SocialProviderSettingsQuery`), `routes/admin/identity.php`, `lang/de.json`, `SPEC.md`, `TODO.md` |
| B — `docs/superpowers/plans/2026-10-19-console-oidc.md` (#534, in `.worktrees/console-oidc`) | `Actions/SignInWithConsoleOidc`, `Actions/SyncConsoleOidcRoles` (both `SystemOnly`), `Actions/ResetConsoleOidcSwitches`, `Actions/SaveConsoleOidcSettings`, `Actions/SaveConsoleOidcRoleMappings`, `Actions/UnlinkConsoleOidcIdentity`, `Queries/ConsoleOidcRoleMappingsQuery`, `Queries/ConsoleSsoRoleOptionsQuery`, `Http/Controllers/ConsoleOidcController`, `Http/Controllers/Admin/ConsoleSsoSettingsController`, `Http/Controllers/Admin/ConsoleOidcIdentityAdminController`, `Http/Middleware/EnforceConsoleSsoOnly`, `ConsoleSso/*` | `Actions/UnlinkSocialIdentity` (ignores `oidc`), `Http/Controllers/LinkedAccountController` (`canUnlink()`), `Console/AnnounceSocialIdentitiesCommand`, `Http/Controllers/Admin/UserAdminController` (`edit()` gains `consoleOidc` and `canManageConsoleSso` in the `Gate::allows` style), `Providers/IdentityServiceProvider` (nav entry "Console sign-in" with **`permission:`** `identity.manage-console-sso`), `routes/admin/identity.php`, `resources/js/pages/auth/Login.vue` |

Plan B's `SyncConsoleOidcRoles` calls Platform's `AssignRoleToUser`/`RevokeRoleFromUser` with `->handle()` from inside an Action; that stays legal when those two become authorizing (inner calls, umbrella §4.1).

## 1. Rulings added in step 5

**R50 — Operator-team rows pass the brand guard as operator rows.** spatie's team column `brand_id` holds the operator id for operator roles (`roles`, `model_has_roles`). `ActionDispatcher::guardBrand()` today compares every model's `brand_id` with `ConsoleScope::allows()`, which knows only brand ids, so a `Role` of the operator team would answer 404 to everyone. The guard treats a row whose `brand_id` equals `ConsoleScope::operatorId()` like a row without a brand that only an operator user may touch: allowed when `allBrandsAllowed()`, otherwise `ModelNotFoundException` (404). The denial event's `brandIdOf()` is unchanged.

**R51 — Framework callbacks and non-Query readers leave `src/Actions` and `src/Queries`.** Fortify's contract implementations are called by Fortify, behind its own throttles and proofs, not dispatched for an actor: `CreateNewUser`, `ResetUserPassword` and `AuthenticateUser` move from `Konventix\Identity\Actions\` to `Konventix\Identity\Fortify\` with their names unchanged (R2). `AccountRegistrationController` keeps calling `$creator->create()`. `Queries\ActiveSessionsQuery` is not a `Query` and moves to `Konventix\Identity\Sessions\ActiveSessions`.

**R52 — Self-service writes on the signed-in account are Actions.** Every write a person makes on their own account or their own console preferences becomes an Action with `Capability::Authenticated` + `AuthorizesRows`: a user actor may act only on their own account (the `User`/`Authenticatable` argument is the actor) or on rows they own; a system actor passes. Identity: `UpdateOwnProfile`, `UpdateOwnPassword`, `DeleteOwnAccount`, `RevokeSession`, `RevokeOtherSessions`, `RemovePasskey` (new; today direct writes or a package action in the controllers), `SetAccountEmail`, `SetMembershipImage`, `RemoveMembershipImage`, `CopySteamAvatar`, `LinkSocialIdentity`, `UnlinkSocialIdentity` (converted). Platform: `ChooseTheme` (converted), `AddAdminFavorite`, `ReorderAdminFavorites`, `RemoveAdminFavorite` (new). The signed-in person's own row and its relations read through `$request->user()` need no Query (the request user is the page's subject, as a route-bound model is); a read of another table keyed by the person goes through an own-row Query (`MyMembershipQuery`, `MyPasskeysQuery`, `MyConsentsQuery`, `MySubjectRequestsQuery`, `MyAdminFavoritesQuery`), so a foreign id answers 404 (R4).

**R53 — Guest and public paths of the three modules dispatch as named system actors (R1 applied).**

| Path | Actor | Through |
| --- | --- | --- |
| Social callback: is this provider identity known? | `identity:social-sign-in` | `KnownSocialIdentityQuery` |
| Social sign-up completion | `identity:social-signup` | `CompleteSocialSignup` (`SystemOnly`) |
| Public data request: send the verification mail | `compliance:public-request` | `RequestSubjectRequestVerification` (`SystemOnly`, new) |
| Public data request: confirm the link | `compliance:public-request` | `ConfirmSubjectRequestVerification` (`SystemOnly`, new) |
| Archive download with a one-time token | `compliance:archive-token` | `RedeemArchiveToken` (`SystemOnly`, new; clears the token hash) |
| Public policy page | `compliance:public` | `PublicPolicyVersionsQuery` (the policy itself resolves from `BrandPolicies`' cached rows through `Support\PolicyLookup`, no query) |
| Static page, home page, media file, theme stylesheet, theme font | `platform:public` | `PublicStaticPagesQuery`, `PublicMediaQuery`, `PublicThemesQuery`, `PublicThemeFontsQuery` |
| Caddy's on-demand TLS probe (`/caddy/ask`, outside the `web` group) | `platform:caddy-ask` | `KnownHostsQuery` |

The guest's proof (throttle, signed link, token hash, validation) stays in middleware or the controller before the dispatch, as today. A signed-in person linking a provider dispatches as themselves.

**R54 — One account-scope rule for the console (#370).** The tie test that decides whether a console user may touch an account (`UserAdminController::accountInScope()` and its copy in `Actions/Concerns/ActsOnAccounts`) becomes one SQL constraint, `Konventix\Identity\Concerns\ScopesAccounts::whereAccountInScope(Builder, ConsoleScope)`, with exactly today's semantics (operator user: a membership in one of the operator's brands, or a role on one of them or on the operator, or no tie anywhere; brand user: a membership in one of the scope's brands — what the `withoutBrandScope()` hatch narrowed to — or a role on one of them). `AccountsInScopeQuery` (the finder of the account page and every console write) and `MergeCandidatesQuery` (the merge type-ahead) apply it; `UsersAdminQuery` keeps the list exactly as it is (the list never applied the tie test); `ActsOnAccounts::mayActOnAccounts()` asks it for the row; the controller's private copy goes. The closed account of a merge, named by e-mail, keeps answering "No account was found with that address." when it is out of reach: the check moves from the controller into `MergeUserAccounts` and `PreviewAccountMerge` as a business refusal (a `ValidationException`, not a denial).

**R55 — The merge preview is an operation.** `PreviewAccountMerge` (new, `identity.manage-users`, `ActsOnAccounts`) runs the merge's write path in a transaction it rolls back and returns the report; it calls `MergeUserAccounts::preview()`, which stays a public method that only `PreviewAccountMerge` calls. It is the dry run of the same operation, which is why it stays in `src/Actions` even though nothing survives it (an exception to umbrella §4.1's "writes nothing" clause, recorded here).

**R56 — Membership images split by operation.** `UpdateMembershipImage` has three entry points (`set`, `pointAt`, `remove`) and no `handle()`. It splits into `SetMembershipImage::handle(User, string $kind, UploadedFile)` and `RemoveMembershipImage::handle(User, string $kind)`; the shared `pointAt()`, `membershipFor()` and `announce()` move to the service `Konventix\Identity\Profile\MembershipImages`, which `CopySteamAvatar` and both new Actions call.

**R57 — Platform services leave `src/Actions` (R2 applied to Platform).** Classes every caller uses as a service, readers, and provisioning steps move with their names unchanged; callers change their `use` line:

| From `Konventix\Platform\Actions\` | To | Why | Callers outside Platform |
| --- | --- | --- | --- |
| `StoreMediaUpload` | `Konventix\Platform\Media\` | the storage service three modules use; the console upload gets the new Action `UploadMediaItem` | FAQ `Support\FaqImageUploads`, Identity `CopySteamAvatar`/`SetMembershipImage`, `database/seeders/Demo/DemoMediaSeeder` |
| `CompileThemeStylesheet`, `EnsureBrandTheme` | `Konventix\Platform\Theming\` | a cache fill and an idempotent provisioning step, called from Actions, a command and a public GET (step-2 precedent: the token mint behind a Query) | — |
| `ExportTheme`, `ExportBrandTheme` | `Konventix\Platform\Theming\` | readers the controller calls after its Query proved the row (R12) | — |
| `MaterializeDefaultRoles`, `MaterializeOperatorAdminRole` | `Konventix\Platform\Permissions\` | provisioning called by `CreateBrand`, `UpdateBrandModules`, `permissions:sync`, `install` and the seeders | `app/Console/Commands/InstallCommand`, `database/seeders/Demo/DemoPlatformSeeder` |

**R58 — Two entry points become two Actions.** `SaveRole` (`create`/`update`) → `CreateRole` + `UpdateRole`; `Interactions\React` → `ReactToSubject` + `ReactToComment`; `Interactions\Unreact` → `UnreactToSubject` + `UnreactToComment`; `Interactions\Report` → `ReportSubject` + `ReportComment`. The shared private helpers move into traits under `Actions/Interactions/Concerns/` (`WritesReactions`, `FilesReports`); `Report::MAX_NOTE` moves to `Data\Interactions\ReportInput::MAX_NOTE`. `ResolveReport::$skippedFields` (read after `handle()` today) becomes part of the return value: `handle()` returns `array{closed: int, skippedFields: list<string>}`. `WithdrawConsent::withdrawImmediately()` stays a public method only `ApproveConsentWithdrawal` calls (inside an Action).

**R59 — Interactions keep their authority where it lives.** `Subjects::resolve()` (the subject's read rule, 404) runs before every participant dispatch, as today. The participant Actions (`PostComment`, `DeleteOwnComment`, the six reaction/report Actions) declare `Capability::Authenticated`; `authorize()` admits a system actor, or a user actor who is the `Authenticatable` argument (the author, reactor or reporter). Their `InteractionRefused` checks (mode, `canInteract`, own comment, note length, already reported) are business refusals and stay inside `handle()`. The moderation Actions (`ApproveComment`, `HideComment`, `RemoveComment`, `ResolveReport`) take `platform.moderate-interactions` and the console-brand row rule (`ResolveReport` checks its `brandId` argument).

**R60 — Operator-wide compliance rows stay read-only for brand users, now as a row rule.** `Policy`, `PolicyVersion`, `PolicyBinding` and `RetentionRule` rows with `brand_id = null` are operator-wide. Today a brand user cannot write them only because each endpoint finds its row in a way that hides them (the `withoutBrandScope()` hatch narrows to the user's brands — 404 — on the version, binding and retention endpoints; an explicit `abort_if` answers 403 on the policy update and create endpoints). That knowledge moves into the Actions: a row rule `Konventix\Compliance\Actions\Concerns\ChecksComplianceScope` on every policy, version, binding and retention Action — system passes; a brand row needs `ConsoleScope::allows($brandId)`; a null brand needs `allBrandsAllowed()` (API tokens resolve the operator scope through the API group, so an operator-level token keeps writing operator-wide texts). The finders keep their shapes, so every HTTP answer stays what it is: the list and the policy editor show operator-wide rows to brand users read-only (`PoliciesAdminQuery`), the version, binding and retention write endpoints find their rows through the hatch (`EditablePoliciesQuery`, `PolicyVersionsQuery`, `PolicyBindingsQuery`, `RetentionRulesQuery` in its writable form — 404), the policy update and create endpoints answer the row rule's 403 where the `abort_if` answered 403.

**R61 — `UpdatePolicyVersion` authorizes (#385, last point).** `UpdatePolicyVersion` becomes `AuthorizingAction` + `AuthorizesRows`, capability `compliance.manage-policies` (the capability the endpoint checks today), row rule R60. The console update endpoint finds the version through `PolicyVersionsQuery` (`compliance.view-policies`) and dispatches. #385 closes.

**R62 — Subject requests and consents.**

| Action | Capability | Row rule |
| --- | --- | --- |
| `RedispatchSubjectRequest`, `RefuseSubjectRequest`, `ApproveConsentWithdrawal` | `compliance.handle-subject-requests` (operator-only) | system passes; a user or token needs the operator's resolved console scope (`allBrandsAllowed()`) |
| `DownloadSubjectExport` (new; R9 shape) | `compliance.download-subject-export` | as above; records `compliance.subject-export.downloaded` (moved from the controller) and returns the request, whose archive the controller then streams |
| `OpenSubjectRequest` | `Authenticated` | a user may open only for `SubjectRef::forUser(<actor id>)`; system passes (public confirmation, the withdrawal path inside `WithdrawConsent`, the seeder) |
| `GrantConsent` | `Authenticated` | a user may grant only for their own subject id; system passes (`compliance:signup-agreement` from `PolicySignupLegalTexts`, `compliance:checkout-consent` from `RecordCheckoutConsent`, `compliance:consent-declaration` from `RecordConsentDeclaration`, inner of the imports) |
| `WithdrawConsent` | `Authenticated` | own consent (`subject_id` = actor) |
| `RecordModuleResponse` | R7 (`SystemOnly`) | jobs: `AssembleSubjectExport` as `compliance:subject-export`, `RunSubjectDeletion` as `compliance:subject-deletion` |

**R63 — Retention rules get Actions.** `RetentionRuleController` writes `RetentionRule` rows directly today. New `CreateRetentionRule` and `UpdateRetentionRule` (`compliance.manage-retention-rules`, R60). The controller keeps its validation (`VisibleBrand` first, so a sibling brand answers the `brand_id` form error) and reads through `RetentionRulesQuery`.

**R64 — Platform's row rules.** Platform gets the shared shapes the other modules copied: `Actions/Concerns/ChecksConsoleScope` (`mayActOnBrand(Actor, string)`, `mayActOnRows(Actor, …)`, `mayActAsOperator(Actor)`, `mayWriteScopeRow(Actor, ?string $brandId)`) and `Concerns/NarrowsToConsoleScope` (`withinScope`, `brandsToRead`, as Event's). Operator-level operations (`CreateBrand`, `UpdateOperatorSettings`, the theme catalogue and fonts, the storage settings, `CreateRole`/`UpdateRole` on the operator team) need `mayActAsOperator`; brand-bound ones `mayActOnBrand`/`mayActOnRows`; footer and menu Actions check the brand id their Data names with `mayWriteScopeRow`.

**R65 — Public reads and the stylesheet compile.** The public controllers read through Queries dispatched as `platform:public` (`platform:caddy-ask` for the TLS probe; R53). A theme whose CSS is missing is compiled on that GET by `Theming\CompileThemeStylesheet` after `PublicThemesQuery` found the row — a service write behind a proven read, as the admission token mint (step-2 §3.1). The existing query budgets (`EventLandingQueryBudgetTest`-style pins on the static page and media routes) stay.

**R66 — Console flags, nav and hub (umbrella §4.3 finished).**

| Today | After |
| --- | --- |
| `PlatformServiceProvider::diagnosticsLinks()`: `Gate::forUser($user)->allows(ViewDiagnostics/ViewRequestLog)` | `Actor::fromPrincipal($user)->can(Permission::ViewDiagnostics/ViewRequestLog)` (external tools, no Query) |
| `ModuleInactiveInConsole::settingsUrl()`: `Gate::allows(ManageModuleActivation)` | `Actor::fromPrincipal(auth()->user())->can(UpdateBrandModules::capability())` (R3: no row) |
| `app/Http/Middleware/HandleInertiaRequests`: `$request->user()?->can(ManageMedia)` for `canManageMedia` | `Actor::fromPrincipal($user)->can(UploadMediaItem::capability())` (R3) |
| `NavigationRegistry`: `auth()->user()?->can($item->permission)` fallback | removed with the field (5b) |
| `HubRegistry`: `Gate::forUser($user)->allows($item->permission)` | removed with the field (5b); no hub entry sets `permission` today |
| `UserAdminController` `canMerge`/`canManage`/`canManageConsoleSso` (`Gate::allows`) | `$dispatcher->can(UpdateUserAccount::class, $user)`; `Actor::can(MergeUserAccounts::capability())`; `Actor::can(UnlinkConsoleOidcIdentity::capability())` |
| `PolicyAdminController` `canManageBindings`, `SubjectRequestController` `canHandle`/`canDownload` | `! $inherited && Actor::can(BindPolicy::capability())` (R3; `$inherited` already answers the row's writability); `Actor::can(RefuseSubjectRequest::capability())`, `Actor::can(DownloadSubjectExport::capability())` |

Every `NavigationItem` names the Query of its page (§5 has the list). The three external diagnostics entries (Pulse, Horizon, Health) have no page Query; they keep showing to holders of `platform.view-diagnostics` through `visible: static fn (): bool => <actor>->can(Permission::ViewDiagnostics)`.

**R67 — The guard's final form (§5).** No module list: every directory under `app-modules/` is covered, plus `app/`. The seven per-module `AuthorizationArchitectureTest.php` copies are deleted; their generic checks are what the guard already pins, and their module-specific pins move into `tests/Unit/ArchitectureTest.php` (§5).

**R68 — #507: rule 2 keeps allowing type hints and route-model binding** (recommendation; open question §11.1). A controller may name a model as a type (route-model binding, a Query result, a parameter); it may not reach one statically (`Model::…`, `new Model`). Route binding is how the dispatcher's brand guard receives its rows, and the rows a console reads are already re-found through Queries where the scope matters. The umbrella's §5 rule 2 wording ("names a class from any module's `src/Models`") is amended to that.

**R69 — #516: the unused permissions are removed** (recommendation; open question §11.2). The seven of #516 plus eight found in this inventory with no consumer either (measured: no `Permission::<Case>` and no `'<module>.<name>'` string anywhere in `app-modules/*/src` or `app/` outside the enum): `identity.reset-user-two-factor`, `identity.view-user-sessions`, `identity.revoke-user-sessions`, `identity.impersonate-user`, `platform.view-cross-brand`, `platform.manage-brand-domains`, `commerce.cancel-invoices`, `messaging.view-suppression-list`. `competition.view-entrant-contacts` is unused too but stays: Competition's design declared it ahead on purpose, so its default roles are complete before the contact view exists (its enum docblock, design §11/§14); the consumer test names it as its one documented exception. `admission.scan-check-in` and `resources.manage-resources` are referenced only by a default role's grant list, which is not a consumer. The enum cases go, the two default roles stop granting them, and one Platform migration deletes their grants (`role_has_permissions`, `model_has_permissions`) and then the permission rows. `permissions:sync` only reports orphans, so the migration is what removes them. An architecture test then pins that every `Permission` case has a consumer outside its enum and outside a default role's grant list.

**R70 — The operator zone is the operator's.** `DashboardCards::visibleFor()` offers cards of `ZONE_OPERATOR` only to operator users (`ConsoleScope::isOperatorUser()`). The zone's count tiles (brands, static pages) go; `DiagnosticsCard` stays as the system links (its slot, now fed by R66's `Actor::can`). Two cards join: `compliance.subject-requests` and `messaging.mail-quota` (§6). The operator zone answers for the whole operator, not the brand selection.

**R71 — Commerce money cards and attention.** One trends card `commerce.revenue` (`RevenueQuery`, `commerce.view-invoices`) and two attention providers: Vorkasse past due (`OverdueBankTransferOrdersQuery`, `commerce.book-manual-payment` — the people who can book the payment) and payments pending (`OrdersAwaitingSettlementQuery`, `commerce.view-orders`). Money is summed per currency only (spec §Figures).

**R72 — Community, gallery and identity reach cards read their own data.** `identity.new-members` reads `brand_memberships`; `gallery.uploads` reads `gallery_images`; `community.activity` reads Community's own `community_messages` (room and shoutbox lines, not deleted) and — because profile comments and reactions moved into Platform's interaction service on 2026-10-03 (`community_comments`/`community_reactions` are dropped) — Platform's `interaction_comments`/`interaction_reactions` rows with `module = 'community'`, through Platform's models (the kernel, which every module may read; ADR-0004 forbids only another *domain* module's models). Each card adds the `(brand_id, <time column>)` index it buckets on; the two interaction indexes are Platform migrations.

## 2. Identity

Measured: 19 Action classes (+1 concern), 5 authorizing (`ClearEmailUndeliverable`, `MarkEmailUndeliverable`, the three `Imports/*`), **14 not**; 11 controllers with 12 `Gate::` calls (all in `UserAdminController`), 9 `->handle(` calls, 14 static model sites in 3 controllers, 2 `DB::table` reads, 7 direct writes; 2 classes in `src/Queries` (one is not a `Query`); 1 listener calling an Action with `->handle()`; 1 nav entry with `permission` (+1 from plan B).

### 2.1 Moves (R2, R51, R56)

| From | To |
| --- | --- |
| `Actions\CreateNewUser`, `Actions\ResetUserPassword`, `Actions\AuthenticateUser` | `Fortify\` (same names) |
| `Queries\ActiveSessionsQuery` | `Sessions\ActiveSessions` |
| `Actions\UpdateMembershipImage::pointAt()`, `membershipFor()`, `announce()` | `Profile\MembershipImages` |

### 2.2 Actions

| Action | Capability | Row rule | Reached by |
| --- | --- | --- | --- |
| `UpdateOwnProfile` (new), `UpdateOwnPassword` (new), `DeleteOwnAccount` (new), `RevokeSession` (new), `RevokeOtherSessions` (new), `SetAccountEmail`, `SetMembershipImage` (new, R56), `RemoveMembershipImage` (new), `CopySteamAvatar`, `LinkSocialIdentity`, `UnlinkSocialIdentity` | `Authenticated` | own account (R52) | settings pages; `LinkSocialIdentity` also inner of `CompleteSocialSignup` and `LinkImportedSocialIdentity` |
| `RemovePasskey` (new; wraps Laravel Passkeys' `DeletePasskey`) | `Authenticated` | own passkey | `PasskeyController` (found through `MyPasskeysQuery` first, so a foreign id stays 404) |
| `CompleteSocialSignup` | R7 `SystemOnly` | — | social completion as `identity:social-signup` |
| `ResetProfileFields` | R7 `SystemOnly` | — | `ApplyProfileFieldsReset` as `identity:profile-fields-reset` |
| `UpdateUserAccount` | `identity.manage-users` | `ActsOnAccounts` (R54) | console |
| `LockUserAccount` | `identity.lock-user` | `ActsOnAccounts` | console; demo seeder (`->handle()`, outside the guard) |
| `UnlockUserAccount` | `identity.unlock-user` | `ActsOnAccounts` | console |
| `MergeUserAccounts` | `identity.manage-users` | `ActsOnAccounts` (survivor) + R54 closed-account refusal | console |
| `PreviewAccountMerge` (new, R55) | `identity.manage-users` | as `MergeUserAccounts` | console |
| `ClearEmailUndeliverable`, `MarkEmailUndeliverable`, `Imports/*` | unchanged | unchanged | unchanged |

`ActsOnAccounts::actingUserId()` keeps its fallback to `Auth::id()`: after this step every production caller dispatches (so a context always exists), but tests that call `handle()` directly under `actingAs()` keep their meaning. Its private PHP tie test is replaced by R54's SQL constraint.

### 2.3 Queries and controllers

| Controller | Reads through | Notes |
| --- | --- | --- |
| `Admin/UserAdminController` | `UsersAdminQuery` (`view-users`; list with brand filter, undeliverable filter and search), `AccountsInScopeQuery` (`view-users`; finder of the page and every write), `MergeCandidatesQuery` (`manage-users`; the type-ahead), `Support\UserConsoleReader` (memberships, roles off the pivot, merged-into, merged accounts — takes the proven row, R12) | `brands` options stay `HasDataTableQuery::brandOptions()`; plan B's `consoleOidc` prop reads the proven row's relation |
| `ProfileController` | `MyMembershipQuery` (`Authenticated`; the person's membership of the ambient brand) | `update`, `destroy` dispatch `UpdateOwnProfile`, `DeleteOwnAccount`; logout and session invalidation stay in the controller |
| `SecurityController` | the request user's own relations; `SessionRepository` | `update` dispatches `UpdateOwnPassword` |
| `SessionController`, `PasskeyController`, `AccountEmailController`, `MembershipImageController`, `LinkedAccountController` | `MyPasskeysQuery` (passkeys) | dispatch their Actions; `AccountEmailController`'s `mustChangeEmail()` 403 and marked-address refusal stay |
| `SocialAuthController` (after plan A) | `KnownSocialIdentityQuery` as `identity:social-sign-in` | link dispatches as the user; completion as `identity:social-signup` |
| `AccountRegistrationController` | — | calls `Fortify\CreateNewUser::create()` (R51) |
| `Api/AccountImportController` | unchanged (already in the standard) | |

### 2.4 System paths

`ApplyProfileFieldsReset` → `identity:profile-fields-reset`. The undeliverable listeners already dispatch. Projection, membership, merge, GDPR and mail listeners write their own tables (D1/D4).

### 2.5 Navigation

"Users" names `UsersAdminQuery` (same capability, `identity.view-users`). Plan B's "Console sign-in" switches from `permission: identity.manage-console-sso` to `query: ConsoleOidcRoleMappingsQuery` (same capability). Plan A's "Sign-in providers" already names a Query.

## 3. Compliance

Measured: 18 Actions, 10 authorizing, **8 not** (`ApproveConsentWithdrawal`, `GrantConsent`, `OpenSubjectRequest`, `RecordModuleResponse`, `RedispatchSubjectRequest`, `RefuseSubjectRequest`, `UpdatePolicyVersion`, `WithdrawConsent`); 15 controllers (+1 concern) with 22 `Gate::` calls, one `->handle(` (Messaging's send API in `PublicDataRequestController`), 45 static model sites, 5 direct writes (retention store/update, archive token clear, verification issue/delete); 1 Query; 2 jobs and 2 non-HTTP services call Actions directly; 4 nav entries with `permission`.

### 3.1 Actions

R60–R63 above. The already authorizing policy Actions (`CreatePolicy`, `UpdatePolicy`, `DraftPolicyVersion`, `DraftReferencedPolicyVersion`, `PublishPolicyVersion`, `BindPolicy`, `UnbindPolicy`, `ReplacePolicyBindings`) gain `AuthorizesRows` with R60's rule (`CreatePolicy` on its `?string $brandId` argument). The imports are unchanged.

### 3.2 Queries and controllers

| Controller | Reads through | Notes |
| --- | --- | --- |
| `Admin/PolicyAdminController` | `PoliciesAdminQuery` (`view-policies`; scope rows + operator-wide; list, finder of edit/update); the proven policy's `versions()`/`bindings()` relations and `Support\PolicyConsoleReader` (consent counts, shadow counts, bound ids, binding labels) | `canManageBindings` R66; `store` keeps `VisibleBrand` first and dispatches `CreatePolicy` (its row rule replaces the controller's `abort_unless(...allowsRow)`) |
| `Admin/PolicyVersionController`, `Admin/PolicyBindingController` | `EditablePoliciesQuery`, `PolicyVersionsQuery`, `PolicyBindingsQuery` (`view-policies`; the hatch's rows: a brand user's own brands only) | the version label uniqueness validation stays in the controller |
| `Admin/SubjectRequestController` | `SubjectRequestsQuery` (`view-subject-requests`; list and finder), the proven request's `responses()` relation, `Support\SubjectRequestConsoleReader` (open module counts of a page of requests) | download dispatches `DownloadSubjectExport`, then streams |
| `Admin/AuditLogController` | `AuditLogQuery` (`view-audit-log`) | the action filter options read through the same Query (`->distinct()->pluck('action')`) |
| `Admin/RetentionRuleController` | `RetentionRulesQuery` (`manage-retention-rules`; the list, and in its writable form the update's finder — a brand user's own brands only, 404 as today) | clock count via `RetentionClocksQuery` (`manage-retention-rules`) |
| `ConsentController` | `GrantableVersionsQuery` (`Authenticated`; published, effective versions of the policies resolved for the ambient brand), `MyConsentsQuery` | foreign consent → 404 (§7 #6) |
| `DataRequestController` | `MySubjectRequestsQuery` | foreign request download → 404 (§7 #6); token download dispatches `RedeemArchiveToken` |
| `PrivacyController` | `MyConsentsQuery`, `MySubjectRequestsQuery` | |
| `PolicyController` | `Support\PolicyLookup` (cached), then `PublicPolicyVersionsQuery` as `compliance:public` | `required` reads `OutstandingConsents` (a service) |
| `PublicDataRequestController` | — | `store` dispatches `RequestSubjectRequestVerification`, `verify` `ConfirmSubjectRequestVerification`; the per-address rate limiter stays in the controller |
| `Api/PolicyController`, `Api/PolicyVersionController`, `Api/PolicyBindingApiController` | `ManagedPoliciesQuery` (`manage-policies`), `PublishablePoliciesQuery` (`publish-policy`), `BindablePoliciesQuery` (`manage-policy-bindings`) — one trait `Concerns\ReadsApiVisiblePolicies` behind all three; brand slugs through `Support\OperatorBrandSlugs` | `LocatesPolicies` keeps its parsing and loses its static reads |
| `Api/ConsentImportController` | `ConsentCountsQuery` with its version and policy eager-loaded | |

### 3.3 System paths

`PolicySignupLegalTexts::recordAgreement()` → `compliance:signup-agreement`; `RecordCheckoutConsent` → `compliance:checkout-consent`; `RecordConsentDeclaration` → `compliance:consent-declaration`; `AssembleSubjectExport` → `compliance:subject-export`; `RunSubjectDeletion` → `compliance:subject-deletion`. `GrantImportedConsentsCommand` already dispatches. The retention, deadline-watch and sweep commands write their own tables (no Action exists; unchanged).

### 3.4 Navigation

Policies → `PoliciesAdminQuery`, Subject requests → `SubjectRequestsQuery`, Audit log → `AuditLogQuery`, Retention → `RetentionRulesQuery`. Same capabilities.

## 4. Platform

Measured: 46 Action classes (+1 concern), 8 authorizing, **38 not**; 41 controllers (+3 concerns) with 54 `Gate::` calls, 35 `->handle(` calls, 46 static model sites; 2 Queries; 2 commands calling Actions; 4 non-controller gate sites (+1 in `app/`); 15 nav entries with `permission`.

### 4.1 Moves

R57 (seven classes). `ReadImportSummary` stays (already authorizing).

### 4.2 Actions

| Area | Actions (capability) | Row rule |
| --- | --- | --- |
| Brands | `CreateBrand` (`manage-brands`), `UpdateBrand` (`manage-brands`), `UpdateBrandModules`, `UpdateBrandFeatures` (`manage-module-activation`) | `CreateBrand`: operator user (one operator per instance); others: brand in scope |
| Operator | `UpdateOperatorSettings` (`manage-operator`) | operator user |
| Menu, footer | `UpdateBrandMenu` (`manage-brand-menu`); `UpdateFooterLinks`, `UpdateFooterColumns` (already authorizing; gain the row rule) | menu: the Data's brand in scope (`mayActOnBrand`); footer: the Data's `?brandId` through `mayWriteScopeRow` (null = the operator's own footer: operator users only) |
| Storage | `UpdateBrandStorageSettings` (`manage-storage-settings`) | operator user and brand id in scope |
| Brand theme | `UpdateBrandTheme`, `UpdateBrandThemeSettings`, `ResetBrandThemeChoices` (`manage-brand-theme`) | brand in scope |
| Theme catalogue, fonts | `CreateCatalogueTheme`, `UpdateCatalogueTheme`, `DuplicateTheme`, `DeleteCatalogueTheme`, `StoreThemeFont`, `UpdateThemeFont`, `DeleteThemeFont` (`manage-theme-catalogue`) | operator user |
| Theme choice | `ChooseTheme` (`Authenticated`) | the `userId` argument is the actor (R52) |
| Pages | `CreateStaticPage`, `SaveStaticPage`, `DeleteStaticPage` (already authorizing) | gain console-brand rows |
| Media | `UploadMediaItem` (new, `manage-media`), `DeleteMediaItem` (`manage-media`) | brand id / row in scope |
| Roles | `CreateRole`, `UpdateRole` (R58), `AssignRoleToUser`, `RevokeRoleFromUser` (`manage-roles`) | team in reach: a brand in scope, or the operator team for an operator user (R50) |
| Favourites | `AddAdminFavorite`, `ReorderAdminFavorites`, `RemoveAdminFavorite` (new, `Authenticated`) | own rows |
| Interactions | R58/R59 | R59 |
| Token API | `SyncBrandRoles`, `RunBackfill`, `ReadImportSummary` | unchanged |

### 4.3 Queries and controllers

| Controller | Reads through |
| --- | --- |
| `Admin/BrandAdminController` | `BrandsQuery` (exists; `view-brands`; list and finder), `Brands\BrandConsoleReader` (the picker media of the proven brand). The `Brand::query()` exception in `ArchitectureTest`'s "keeps console controllers off Brand::query()" goes (its allowlist becomes empty) |
| `Admin/BrandMenuAdminController` | `BrandMenuQuery` (`manage-brand-menu`; menu items), the page picker through `Navigation\BrandMenuReader` |
| `Admin/FooterLinksAdminController` | `FooterLinksQuery`, `FooterColumnsQuery` (`manage-footer-links`) |
| `Admin/OperatorAdminController` | `OperatorQuery` (exists; `manage-operator`) |
| `Admin/StorageSettingsAdminController` | `StorageBrandsQuery` (`manage-storage-settings`; the scope's brands, list and finder), the settings rows through `Storage\StorageSettingsReader` |
| `Admin/ThemeAdminController`, `Admin/BrandThemeSettingsController` | `ThemedBrandQuery` (`manage-brand-theme`; finder of the brand), the brand theme document through `Theming\BrandThemeReader` |
| `Admin/ThemeCatalogueAdminController`, `Admin/ThemeFontAdminController` | `CatalogueThemesQuery`, `ThemeFontsQuery` (`manage-theme-catalogue`) |
| `Admin/StaticPageAdminController` | `StaticPagesAdminQuery` (`view-static-pages`, console scope; list and finder of every endpoint), picker media through `Brands\BrandConsoleReader`, the "in menu" marker through `Navigation\BrandMenuReader` |
| `Admin/MediaAdminController` | `MediaItemsQuery` (`view-media`, console scope) |
| `Admin/RoleAssignmentController` | `RolesQuery` (`manage-roles`; roles of the teams in reach; finder of edit, update, assign, revoke), members and the reachable teams through `Permissions\RoleConsoleReader`; the type-ahead keeps `UserDirectory` behind `RolesQuery` as a capability gate |
| `Admin/ModerationController` | `ModerationCommentsQuery` (`moderate-interactions`, console scope); `ModerationQueue` stays the service behind the page's capability gate |
| `Admin/AdminDashboardController` | the static page count tile reads through `Brands\BrandConsoleReader::pageCount()` until 5b removes the tile (R70) |
| `Admin/AdminFavoriteController` | `MyAdminFavoritesQuery` |
| `Interactions/*` | `VisibleCommentQuery` (`Authenticated`; visible, or pending and the viewer's own) replaces `ResolvesComment`'s static read |
| `StaticPageController`, `MediaFileController`, `ThemeStylesheetController`, `ThemeFontFileController`, `CaddyAskController` | `PublicStaticPagesQuery`, `PublicMediaQuery`, `PublicThemesQuery` (+ `Theming\StylesheetCache`), `PublicThemeFontsQuery`, `KnownHostsQuery` (R53/R65) |
| `ThemeChoiceController` | dispatches `ChooseTheme` |
| `Api/StaticPageController` | `EditableStaticPagesQuery` (`manage-static-pages`) |
| `Api/OperatorController` | `OperatorQuery`, the currency through the proven operator's `brands()` relation |

The theme exporters (`Theming\ExportTheme`, `Theming\ExportBrandTheme`) rename their entry from `handle()` to `export()`: guard rule 2 forbids the text `->handle(` in a controller whatever the receiver.

### 4.4 System paths

`BackfillThemesCommand` and `SyncPermissionsCommand` call moved services (R57) and need no actor. `InstallCommand` (app) calls `Permissions\MaterializeOperatorAdminRole`. `GenerateMediaVariants` and `PurgeBrandMedia` write their own tables. Projection and merge listeners unchanged.

### 4.5 Navigation

Brands → `BrandsQuery`, Pages → `StaticPagesAdminQuery`, Menu → `BrandMenuQuery`, Media → `MediaItemsQuery`, Storage → `StorageBrandsQuery`, Moderation → `ModerationCommentsQuery`, Operator → `OperatorQuery`, Footer → `FooterLinksQuery`, Themes → `CatalogueThemesQuery`, Fonts → `ThemeFontsQuery`, Roles → `RolesQuery`; Diagnostics, Queues, Health → `visible:` (R66). Same capabilities as the old strings — no visibility change.

## 5. The guard's final form

`tests/Unit/ArchitectureTest.php`, authorization section (umbrella §5 as amended by R67/R68):

1. every file in `app-modules/*/src/Actions` (except `Concerns/`) is a `final` `AuthorizingAction`; every file in `src/Queries` is a `final` `Query`;
2. no file in `app-modules/*/src/Http/Controllers` or `app/Http/Controllers` contains `Gate::`, `->authorize(`, `->handle(`, or reaches a model statically (`Model::…`, `new Model`) — type hints and route-model binding stay allowed (R68);
3. no file in `src/Jobs`, `src/Listeners`, `src/Console` or `app/Console` runs an authorizing Action with `->handle()`;
4. no file in `app-modules/*/src` or `app/` imports the Gate facade or contract, registers a policy, or asks a user `->can(`/`->cannot(`/`->hasPermissionTo(` — except `platform/src/Authorization/Actor.php` and `app/Providers/ObservabilityServiceProvider.php`;
5. `NavigationItem`, `HubCard` and `HubLink` declare no `permission` property (a source that still passes `permission:` then fails as an unknown named argument — PHPStan and the tests catch it);
6. every literal `Actor::system('<name>')` and every `ACTOR = '<name>'` constant in `app-modules/<m>/src` names `<m>:<what>` (the Commerce copy's rule, made general; `load-test:fixture` and seeders live under `database/`, outside the guard).

Module-specific pins moved from the deleted copies: Agenda, Content, Gallery and Sponsoring keep "every Action also `AuthorizesRows`" (`authorizationRowRuleModules()`); Commerce keeps "no `OpenCart::for(`" (#436); Gallery keeps "the moderation removal dispatches as `gallery:moderation`". Community's "dispatches only as `community:`" is rule 6. `authorizationConvertedModules()` and its "append a module" comment go; the iteration reads `glob('app-modules/*', GLOB_ONLYDIR)`. The non-empty assertions stay. Each new rule is proven on a planted fixture under `tests/Fixtures/AuthorizationGuard/`.

The guard needs Competition converted (step 4). 5b's guard task runs after step 4 is on develop; if Competition is not, the task stops and reports instead of listing an exception.

## 6. Dashboard cards

Step-3 template: authorizing Query, invokable `BrandBound` JSON endpoint `admin.dashboard.<module>.<card>` that dispatches the Query first, a `#[TypeScript]` Data class, registration in `registerDashboardCards()` / `registerAttentionProviders()`, Vue card under `<module>/resources/js/components/dashboard/`, keys in `<module>/lang/de.json`. "All brands" shows one row/series per brand.

| Card | Zone | Query (capability) | Figure |
| --- | --- | --- | --- |
| `compliance.subject-requests` | operator (not cached, no polling) | `SubjectRequestsQuery` (`view-subject-requests`, operator-only) | open requests (received, in progress) of the whole operator: count, how many are past their deadline, the nearest deadline (calendar day), link to the queue (`admin.subject-requests.index`, which sorts by deadline) |
| `messaging.mail-quota` | operator (not cached, no polling) | `MailSettingsQuery` (`manage-sender-identity`) | every sending budget of the operator's brands (not the selection): this hour and today against their limits, shared budgets once with their brands listed (`MailQuotaBudgets::for()` over all operator brands) |
| system links | operator | — (slot, R66/R70) | `DiagnosticsCard` as today |
| `identity.new-members` | community (cached) | `NewMembersQuery` (`identity.view-users`) | new brand members per bucket (`brand_memberships.first_seen_at` in the period's zone), stacked by brand; total members per brand |
| `commerce.revenue` | trends (cached) | `RevenueQuery` (`commerce.view-invoices`) | per currency: paid per bucket (`payments.received_at`, status succeeded, `amount`) and refunds per bucket (`credit_notes.issued_on`, `total_gross`) as two series; totals paid and refunded in the period and open now (deferred orders awaiting settlement, their pending payment amounts); "All brands": per-brand totals table per currency |
| `commerce.overdue` attention | needs attention (live) | `OverdueBankTransferOrdersQuery` (`book-manual-payment`) | Vorkasse orders past their due day in the brand's zone: count per brand, oldest order's age, link `admin.orders.index?view=awaiting-settlement&provider=bank_transfer&brand=<id>`; severity warning |
| `commerce.pending` attention | needs attention (live) | `OrdersAwaitingSettlementQuery` (`view-orders`) | orders awaiting a deferred settlement (any deferred provider): count per brand, oldest, link `admin.orders.index?view=awaiting-settlement&brand=<id>`; severity info |
| `community.activity` | community (cached) | `CommunityActivityQuery` (`community.moderate-community`) | posts per bucket (room messages not deleted + visible comments on community subjects), active members in the period (distinct people who posted a message, commented or reacted on a community subject), per brand |
| `gallery.uploads` | community (cached) | `GalleryImagesQuery` (exists; `gallery.manage-galleries`) | images uploaded per bucket (`gallery_images.created_at`), per brand; total |

New indexes: `brand_memberships (brand_id, first_seen_at)`, `payments (brand_id, status, received_at)`, `credit_notes (brand_id, issued_on)`, `community_messages (brand_id, created_at)`, `interaction_comments (brand_id, module, created_at)`, `interaction_reactions (brand_id, module, created_at)` (Platform), `gallery_images (brand_id, created_at)`.

## 7. Deliberate behaviour changes

| # | Module | Change | Who notices |
| --- | --- | --- | --- |
| 1 | Compliance | None visible: the operator-wide rows' read-only rule for brand users moves from the finders and two `abort_if`s into the Actions' row rule (R60); every status code stays (404 on the version, binding and retention endpoints, 403 on policy create/update). A direct dispatch by a brand user is now refused too | Nobody using the console or the API |
| 2 | Platform | The media library and the static page list are bounded to the console scope: a brand user no longer lists a sibling brand's files or pages (404 on their ids) (step-3 §5 #2 precedent) | Brand users of a multi-brand operator |
| 3 | All three | Console write endpoints find their row through the page's view Query before the write capability is checked (step-2 §5 #3): a custom role holding a write capability without the view capability gets 403; a viewer without the write capability gets 404 for an unknown or foreign id; hand-crafted requests validate before the capability check where they validate at all | Nobody with the default roles or using the UI |
| 4 | Compliance, Platform | Token API: a token without the route's capability gets 403 instead of 404 for an unknown policy or page id (the finder Query carries the capability) | API clients without the capability |
| 5 | Platform | Operator roles (operator team) pass the dispatcher's brand guard for operator users only (R50); a brand user naming an operator role id answers 404, as `reachable()` does today | Nobody in normal use |
| 6 | Identity, Compliance | Another person's passkey, consent and data-request download answer 404 instead of 403 (R4) | Nobody in normal use |
| 7 | Platform | The dashboard's count tiles (brands, static pages) are gone; the operator zone shows the mail budgets, the open data-subject requests and the system links, to operator users only (R70) | Operator users |
| 8 | Platform | `ResolveReport` returns the skipped fields instead of exposing them as a property (R58); the toast is unchanged | Nobody |
| 9 | All three | Audit entries of guest and public writes name their system actors (`identity:social-signup`, `compliance:public-request`, `compliance:archive-token`, `compliance:signup-agreement`, …) | Operations reading the audit trail |
| 10 | Permissions | Fifteen unused permissions are deleted with their grants (R69, if §11.2 is accepted); the Entrance Staff default role loses `admission.scan-check-in`, the Planner default role loses `resources.manage-resources` | Operators reading the role editor (the capabilities disappear from the catalogue); nobody loses an allowed operation (nothing checked them) |
| 11 | All | Every denied Action and Query writes `authorization.denied` (step-1 §8 #7) | Operations |
| 12 | Platform | A nav entry whose capability is held but whose Query differs: none — every entry keeps its capability (§4.5) | — |

No permission is added, renamed or regranted in step 5 (R69 only removes).

## 8. What stays the same

Routes, route names, request and response shapes, flash messages, mails and their order, the status codes not listed in §7, Fortify's flows and throttles, plan A's and plan B's sign-in flows, the signup-consent recording (#350), the merge semantics (#81, #285), the public data-request flow and its rate limit, the guest page cache keys, the theme CSS cache and hashes, the query budgets the tests pin. `ModuleGate` and the waiting-room store stay (umbrella §9).

## 9. Testing

Umbrella §7, per module: one allow and one denial per Action (`authorization.denied` audited and logged, the module's `<module>AssertDenied()` helper); per participant Query a foreign row → 404; per console Query no capability → 403; per system path the audit names its actor; per nav entry visible with the Query's capability, hidden without; R50, R54, R60 each pinned on their edge (operator role for a brand user, the SQL tie test against the old PHP tie test on the same fixtures, operator-wide row for a brand user); the guard's new rules on planted fixtures; the cards as in the dashboard spec §Testing (capability, brand isolation, zone boundary, empty period, all brands, currencies never summed). The existing module suites are the regression net. No local full suite: `vendor/bin/sail artisan test --compact <paths>` per task; the merge-request pipeline runs the suite.

## 10. Out of scope

New permissions; API token actors gaining `Capability::Authenticated`; converting `ModuleGate`, `WaitingRoomGate` or the waiting-room store; the Pulse/Horizon/Telescope gates (they stay Laravel gates with `Actor::can` bodies — already so); the retention, deadline and sweep commands (no Action exists; they write their own tables); the newsletter module (empty, joins the guard trivially); Competition (step 4); the 1.0.0 tag (umbrella §3.1).

## 11. Open questions for the user

1. **#507 — rule 2: keep type hints and route binding, or forbid model names in controllers entirely?** Recommendation: **keep** (R68) and amend the umbrella wording. Forbidding the names would rewrite ~70 converted controllers to pass ids, for no isolation the dispatcher's brand guard and the finder Queries do not already give, two weeks before the SX31 freeze.
2. **#516 — remove the unused permissions?** Recommendation: **remove all fifteen** (R69: #516's seven plus the eight found here — four Identity, two Platform, one each in Commerce and Messaging; Competition's declared-ahead `view-entrant-contacts` stays), with one migration deleting the rows and their grants and an architecture test that keeps new ones from accumulating. Alternative: remove only #516's seven and file the eight as a follow-up (the architecture test then carries them as exceptions until decided). `identity.impersonate-user` and `identity.view-user-sessions` name features that might come later; re-adding a capability with its feature is one enum line.
3. **Operator zone mail card shows the whole operator.** Recommendation: yes (R70) — the operator zone is operator-wide; the community-zone mail card keeps the selected brands' budgets. Alternative: follow the selection like every other zone.
4. **Revenue card capability.** Recommendation: `commerce.view-invoices` (money figures; Brand Admin and the bookkeeping roles hold it). Alternative: `commerce.view-orders` (desk staff would see revenue).
5. **Plan split.** The work is 19 tasks; it ships as two plans (5a conversions, 5b permissions, guard and dashboards) in one release. Recommendation: execute 5a first and push per slice; 5b starts once step 4 is on develop (its guard task needs Competition converted).

## Decisions (operator, 2026-10-20)

The open questions above are settled:

1. **#507:** guard rule 2 stays as written (models as types allowed; static model access in controllers forbidden). The umbrella spec is adjusted accordingly (plan 5b).
2. **#516:** all 15 unused permissions are removed by migration, with an architecture test that every permission has a check; `competition.view-entrant-contacts` stays. Each of the 15 is re-verified as unused against the code at execution time.
3. **Mail budget card:** one operator-wide figure by default; every brand with its own mail transport gets its own dataset in the same card, next to the operator transport's.
4. **Revenue card:** visible with `commerce.view-invoices`.
5. **Order and releases:** 5a ships as 0.32.0, 5b as 0.32.1 (milestones 0.32.0 and 0.32.1); both run overnight 2026-10-20 after 0.31.1. Issues: 5a #546–#554, 5b #555–#559 plus #507, #516.
