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

## The authorization guard has no module list; console-scope narrowing is fail-closed
Since 0.32.0 the ADR-0015 guard in `tests/Unit/ArchitectureTest.php` iterates every directory under `app-modules/` plus `app/` (controllers, console, rule 4 everywhere). A new module is covered the moment it exists: its Actions must be `AuthorizingAction`s, its Queries `Query`, its controllers free of `Gate::`/`->authorize(`/`->handle(`/static model access, its listeners and commands dispatching as `'<module>:<what>'`, its navigation entries naming a Query (the `permission` field is gone). There is no list to append to and no per-module copy to keep. Narrowing to the console scope (`NarrowsToConsoleScope` and any Query) is fail-closed app-wide: a non-system actor whose `ConsoleScope` is unresolved gets nothing. `ConsoleScope::brandIds()` on a guest scope returns ALL brands, so never pass it to a query unguarded.
