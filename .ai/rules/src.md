---
paths:
  - 'app-modules/**'
---

# Modules

## Domain code lives in app-modules/ under Konventix\, not in app/
Every module is a path-repository composer package at `app-modules/<kebab-name>/`
(InterNACHI/modular). `config/app-modules.php` sets `modules_namespace` to `Konventix`,
so `app-modules/game-ops/src/` is `Konventix\GameOps\`. `app/` (`App\`) is the host layer
only: framework wiring, global middleware, the base controller.

Canonical layout: `SPEC.md`, `TODO.md`, `composer.json`, `routes/web/<name>.php`,
`src/{Providers,Models,Data,Enums,Actions,Events,Listeners,Http,Policies,Navigation,Gdpr}`,
`database/{migrations,factories,seeders}`, `resources/js/{pages,components}`, `tests/`.
`app-modules/identity/` is the reference module.

Trap: `php artisan make:*` writes into `app/` unless you pass `--module=<name>`. Scaffold a
whole module with `php artisan make:module <name>` so the stubs in `stubs/app-modules/`
apply — hand-built modules end up missing the `routes/web/` layout.

Trap: never `use` another module's Eloquent model. Reference foreign entities by ULID; if
you need foreign display data, keep a read model in your own module, populated by listening
to the owning module's events (ADR-0004). Events are the only public contract between
modules, and their payloads carry IDs and scalars, never models. This binds `src/`; tests are exempt (amended 2026-11-02, #321) and may import other modules' factories, models and enums to build state. The architecture test judges `src/` by path and fails if a `src/` file goes unscanned.

## Every date this application hands you is a `CarbonImmutable`, and the models' `@property Carbon` lines say otherwise
`AppServiceProvider::configureDefaults()` calls `Date::use(CarbonImmutable::class)`, so a `datetime` cast, `created_at`/`updated_at` and `now()` all return `Carbon\CarbonImmutable`. That is a **sibling** of `Illuminate\Support\Carbon`, not a subclass, so a parameter, property or return typed `Carbon` rejects it at runtime with a TypeError. Meanwhile most models' `@property` blocks still say `Carbon|null`, which means PHPStan sees no mismatch at all and the first sign is a red pipeline — `ReplayEventDetailsCommand`'s `--with-state` helper shipped exactly that way, its `?Carbon` closure parameter surviving only the calls that passed `null`. Type these `Carbon\CarbonInterface` (both implement it), or `CarbonImmutable` where you genuinely mean the immutable one. Note that both kinds really are in circulation: a cast or `now()` answers immutable, while an explicit `Illuminate\Support\Carbon::parse()` bypasses the factory and answers mutable — which is why `Event::startsAtInstant(): Carbon` is correct as written and a `CarbonImmutable` from `$event->starts_at` is too.

## Response headers that must reach the webhooks go on the global stack
`SecurityHeaders` (#251) is appended in `bootstrap/app.php` with
`$middleware->append()`, not `$middleware->web()`. The surfaces that need `nosniff`
and the framing policy most are the ones outside the `web` group:
`GET /media/{media}` (unauthenticated, brand origin), the three PSP webhooks under
`api/`, `/up` and `/health-json`. HSTS is the one header gated on
`$request->isSecure()`, so local HTTP development is unaffected.

## Domain events raised inside a transaction are dispatched via `DB::afterCommit()`
`event()` is not transactional. An Action that calls it inside `DB::transaction()`
and then throws — a later guard, a nested Action refusing — rolls the rows back
while every listener has already been told, so a contract event announces a
result, a correction or a withdrawal that never happened. Build the event where
the data is, and hand the dispatch to `DB::afterCommit()`: it runs at the
outermost commit and is dropped on rollback, including a rollback of a savepoint
the Action was nested in. The reference is Platform's `AfterCommit::dispatch()`, which Resources uses at
every site: it captures the dispatching actor and the ambient brand and
restores both around the deferred dispatch, which an audited event and a
listener that reads `BrandContext` need. Never hand-roll that closure. Outside a transaction `afterCommit()` runs the callback at
once, so the call is safe in a concern whose callers may or may not open one.
Under `RefreshDatabase` the callbacks fire when the Action's own transaction
commits (tests.md), so `Event::fake()` still sees a committed dispatch and a test
can assert `assertNotDispatched` after a refusal. The defect reached review three
times in 0.9.0 before it was written down.

## The token API (`/v1`, ADR-0073): controllers dispatch, tokens are role holders, the host sets the team
- A `/v1` controller dispatches an Action and returns Data, nothing else: no `Gate::authorize`, no `handle()` call on the Action. Authorization is the Action's declared capability, checked by the dispatcher. A controller that authorizes itself or calls `handle()` bypasses the one place the API's checks live.
- An `ApiToken` holds roles through `model_has_roles` (`model_type` = the token class) with guard `web`, under the operator team (`brand_id` = the operator id). There is no second permission system and no abilities list on the token. Anything listing a role's members must filter `model_type`; the role page shows people only.
- `ResolveApiHost` sets the spatie team for the request from the API host's operator. Never set or rely on a team in a `/v1` controller or Action; a token's roles resolve only under that team.
- An Action that authorizes and then announces its result dispatches its after-commit events through Platform's `AfterCommit::dispatch`, so a refused or rolled-back call announces nothing (see the after-commit rule above).
- **A `/v1` endpoint needs the console's own Action or Query behind it** (#735). Logic that sits in a console controller (filters, "seen" marks, audit of a contact) is moved into an Action or Query first, and both controllers use it.
- **Money (#743): a token moves money only within its limit, default 0.** `api_tokens.money_limit_cents` is per rolling 24 hours (not lifetime: it ages badly; not a calendar day: timezone and a midnight cliff). A ledger (`api_token_money_movements`, unique per token and movement key) holds what a token moved; a `released` row counts for nothing, every other row in the window counts.
  - **Closed by default.** Mark an Action that moves money out, attests that money moved, or changes what an order owes with `Platform\Authorization\MovesMoney`: `ActionDispatcher` then refuses an API token (audited `authorization.denied`). Only an Action that also implements `ChecksMoneyLimit` is open to tokens, and it must really call the limit. `commerce/tests/MoneyActionsAreMarkedTest.php` fails for an unmarked Commerce Action under `issue-refunds`, `book-payment` or `issue-credit-notes`. Today only `RefundOrder` is open. `BookPayment`, the cancel Actions, `IssueCreditNote`, the `Record*` Actions and Registration's `ReduceRegistrationQuantity` are `MovesMoney` and closed; opening one is a decision (operator), not an edit.
  - **The check lives in the Action, never in a controller.** `RefundOrder` calls `Platform\Money\MoneyLimit::reserve(MoneyMovement)` after the gross is computed and every guard has passed, before the provider. It returns a `MoneyReservation` (`confirm()` once the provider paid, `release()` only when it definitely refused: `ProviderRefusedRefundException`); any other failure keeps the reservation because money may have moved. A person and the system pass untouched. The actor is the ambient `ActorContext`; a queued listener passes `chargeTo: MoneyActor::token($id)` because its own actor is the system (the event carries `reducedByTokenId`).
  - **Movement key = one movement.** A retry with the same key is not charged twice (`RefundOrder` builds it from the reduction key, or from order, amount, lines and how much was already credited). `reserve()` locks the token row `FOR UPDATE` before it sums, so two refunds cannot both pass on the last of the limit. A repeated `Idempotency-Key` replays the stored answer and never reaches the Action; a 403 is stored like any 4xx, so use a new key after raising a limit.
  - **At the limit:** `MoneyLimitExceeded` (403, code `money_limit_exceeded`, body member `moneyLimit` = `MoneyLimitStatusData`: `limitCents`, `usedCents`, `requestedCents`, `remainingCents` = left before this movement, `windowHours`). Nothing is written, no provider call, the denial is audited as `extensibility.api-token.money-limit-exceeded` with token, amount and remaining.
  - **Dry run:** under `DryRunContext::active()` `RefundOrder` computes, asks the limit (no ledger row, no denial audit), records `DryRunContext::note('moneyLimit', MoneyLimitStatusData)` and returns the order unchanged. The endpoint reads `notes()['moneyLimit']` for its answer; a refusal still throws `MoneyLimitExceeded`. A money endpoint may be `dryRunSafe` only because of this.
  - **Controllers pass no user id to `RefundOrder` for a token** (`actorUserId` stays null, see the actor rule below). The refund endpoint must dispatch `RefundOrder` through `ActionDispatcher` so the ambient actor is the token.
  - **Setting the limit is a person's act:** `SetApiTokenMoneyLimit` (cap `extensibility.manage-api-tokens`) refuses any actor that is not a person at the console (a token, or a person behind an AI client). It has no `/v1` or MCP route; never add one. Audited `extensibility.api-token.money-limit-changed` (before and after cents). `IssueApiToken` refuses a limit above 0 from a non-person too.
- **Who is calling: `use Konventix\Platform\Http\Concerns\ResolvesApiActor;`** in the controller. `$this->actorUserId()` is the person (an MCP call) or null for an API token, `$this->requireActorUserId()` refuses a token with 403 for a NOT NULL user column, `$this->calledByToken()`, `$this->apiActor()`. Never pass `$request->user()->getAuthIdentifier()` into an Action from an API controller: it would put a token ULID into a user column. Prefer a nullable user column; the audit entry names the token from the ambient actor.
- **Audit per module.** A write Action raises its module's recorder event (`SponsoringActionRecorded`, `AgendaActionRecorded`, `RoleActionRecorded` are the pattern) through `AfterCommit::dispatch`; a new module adds the same class (scalars and ULIDs, never content). A write that leaves no audit entry is a finding.
- **Personal data reads are audited on the API, not only on MCP.** A route that returns people's data declares `->defaults('personalData', true)` (next to `dryRunSafe`) and its `McpToolSpec` says `personalData: true`; `McpToolCoverageTest` fails if the two disagree. The `api-v1` middleware `AuditPersonalDataRead` then records `extensibility.api.personal-data-read` (token, issuer, route, brand, record count, never content) on a successful call. Decide per endpoint: attendee, ticket, check-in, registration, order, user, subject request, audit log, support, community message lists are personal.
- **Dry run is honest only where it is declared.** `?dryRun=true` rolls the database back and runs the request inside `Konventix\Platform\DryRun\DryRunContext`, which fakes mail, notifications and queued jobs, puts every disk behind `DryRunFilesystem`, refuses outbound `Http` and binds a refusing Stripe/Mollie/Unzer API (`DryRunBlocked`, answered 409 `dry_run_blocked`). An Action can read `app(DryRunContext::class)->active()` / `unlessDryRun($effect, $simulated)` / `refuseIfActive('what')` to say what it would have done. What stays open: `Process`, raw sockets, a client built with `new`, and plain `event()` listeners that reach the outside (use `AfterCommit::dispatch`). A route declares `->defaults('dryRunSafe', true)` only if all its Actions are `DryRunSafe` (`ApiRouteCouplingTest`) and reach nothing from that list (`DryRunSafeEffectsTest` scans for it). Refund, money and file-writing routes: not `dryRunSafe` unless the Action simulates it.
- **A state change is a colon on the resource (D-V1-01):** `POST users/{user}:lock`, `POST entry-conditions/{entryCondition}:archive`, for a whole collection `POST registrations:approve`. Never a verb as a path segment (`users/{user}/lock`); `ApiPathFormTest` fails on it. A noun below a resource stays a segment (`support-requests/{supportRequest}/notes`, `PUT .../assignee`). So does a marker you set and remove with POST and DELETE on one path (a room's `lock`, `users/{user}/undeliverable`). Only `coupons/{coupon}/disable` keeps the slash, released since 0.23.0. Console routes under `/admin` are not part of this.
- **A route without a tool declares its own exemption** in the owning module's `registerMcpTools()`: `$tools->exempt('api.v1.some.route', 'why it has no tool')` (reason required). There is no central list; `McpToolCoverageTest` still fails for a `/v1` route that is neither a tool nor exempted.
- **Tool list budget (#688).** Every tool is in every MCP client's context. Keep the `McpToolSpec` description to what the summary does not say, no "pass the brand" or "dryRun" boilerplate (the server instructions say it once), and the input schema small; `McpToolListSizeTest` fails for a tool over 2300 bytes or a mean over 780. A bigger tool is a smaller endpoint.
- **Serialization guard (#746, ADR-0009).** A `->map(fn|static fn|function` in any `Http/Controllers` class is a hand-built response and a ratchet counts it: `tests/Unit/ArchitectureTest.php` compares per-file counts with `tests/Baselines/controller-map.txt` and fails when a count rises or a new file appears (answer through a `Data` class, `ListEnvelope::from($page, fn (Foo $f): array => FooData::ofModel($f)->toArray())` for lists), and also when a count falls without the baseline being lowered. A `->map` that is not serialization carries `// map-ok: <reason>` on its line or the line above and is not counted. Lowering after a fix: `UPDATE_GUARD_BASELINES=1 $KVX test <slug> tests/Unit/ArchitectureTest.php --filter="serialization by hand"`, commit the file. Never raise a number.
- **`docs/api/openapi.json` is derived, never hand-merged.** CI runs `php artisan api:openapi --check` (byte comparison). After `git rebase origin/develop`, whether it conflicted or not: `php artisan api:openapi` (through `$KVX artisan <slug> api:openapi`), `git add docs/api/openapi.json`, `git rebase --continue`, then `--check`, then push. On a conflict take either side first (`git checkout --theirs docs/api/openapi.json`), the generator rewrites the whole file from code. Schemas are named by the short class name and a clash throws in the generator: prefix a new Data class with its module (`GalleryAlbumData`). Two agents never work on the same module at once (provider, SPEC.md, lang files collide).

## The authorization guard has no module list; console-scope narrowing is fail-closed
Since 0.32.0 the ADR-0015 guard in `tests/Unit/ArchitectureTest.php` iterates every directory under `app-modules/` plus `app/` (controllers, console, rule 4 everywhere). A new module is covered the moment it exists: its Actions must be `AuthorizingAction`s, its Queries `Query`, its controllers free of `Gate::`/`->authorize(`/`->handle(`/static model access, its listeners and commands dispatching as `'<module>:<what>'`, its navigation entries naming a Query (the `permission` field is gone). There is no list to append to and no per-module copy to keep. Narrowing to the console scope (`NarrowsToConsoleScope` and any Query) is fail-closed app-wide: a non-system actor whose `ConsoleScope` is unresolved gets nothing. `ConsoleScope::brandIds()` on a guest scope returns ALL brands, so never pass it to a query unguarded.
