# Token API for automation — design

**Date:** 2026-09-30 · **ADR:** ADR-0073 (token API), amends ADR-0015
(action-based authorization) · **Status:** design approved section by section
by the operator on 2026-09-30; written spec awaiting review.

## 0. Intent

**Outcome.** A general, versioned JSON API that lets the operator's own scripts
do what today needs the console or `kubectl exec … php artisan tinker`. The
first consumer is the Eventula → production migration: every step the
staging rehearsal did by script or by hand (accounts, events, venue,
registration types, seat categories, seating plan, grants, quotas, legal
texts, consents, sales, read-model backfills) becomes an API call with one
token, so the production run is a replay of the signed-off staging state.

**Not the goal.** A migration-only surface, a public third-party API with
stability promises (not before the operator declares it), OAuth apps,
webhooks.

**Success.**
1. The Eventula migration runs through the API against staging and produces
   the numbers the tinker scripts produce today (253 accounts, 6 events,
   64 registration types, 486 registrations, 449 orders, 0 deviations in every
   verify step, 0 messages queued, 0 invoices).
2. Every write through the API is authorized on the Action (ADR-0015) and
   audited with the token as actor.
3. The console can migrate to the same authorization, module by module,
   without a second mechanism.

**Operator decisions (2026-09-30).** Operator admins issue tokens for now;
tokens hold roles like users; default expiry 30 days, no technical maximum;
audited like every interaction; the API stays and an operator setting
switches it off; general API, useful for but not tailored to the migration;
a separate API host; Action-based authorization introduced through the API
(approach A); a hand-written guard instead of Sanctum; RFC 9457 errors and
the other conventions in §1.4; an OpenAPI generator in the spec, which the
plan may schedule late; one spec for the whole scope.

## 1. Hosts, routing, request path

### 1.1 The API host

- New column `operators.api_host` (nullable, unique), set at install and by
  deploy configuration like `admin_host`, **not editable in the console**.
  `konventix:install` gets `--api-host`; the Helm chart gets an ingress host
  for it and an `install.apiHost` value; the fleet values name it per
  instance (dev, staging, production).
- A host is exactly one of: a brand host, the admin host, the API host.
  `BrandHostResolver::operatorForApiHost(string $host): ?Operator`. A brand
  host or the admin host never serves `/v1`; the API host serves nothing but
  `/v1`.
- The brand is a path segment: `https://<api_host>/v1/brands/{brand}/…`.
  Operator-wide resources (tokens, policies, the operator) sit directly under
  `/v1`.

### 1.2 Route mounting

- New per-module convention `routes/api/v1/*.php`. `ModuleServiceProvider`
  mounts these files with the API middleware stack (§1.3) and the prefix
  `v1`, sorted and required like the existing groups. They are not
  module-gated by Pennant (the caller authenticates itself), but each
  controller may refuse a brand whose module is off (`404`).
- The existing `routes/api/*.php` files (Admission's door devices, Commerce's
  payment webhooks) are unchanged and not part of the token API.
- Extensibility owns the shell pieces: the middleware, the guard, the token
  model and console, the OpenAPI route. Every other module owns its own
  `routes/api/v1/<module>.php`, controllers and Data classes; Extensibility
  never writes another module's tables.

### 1.3 Middleware stack for `/v1` (in this order)

1. **`ResolveApiHost`** — host → operator via `operatorForApiHost`, else
   `404`. Sets `OperatorContext` and **`setPermissionsTeamId($operator->id)`
   on every request** (spatie's team id is process state; `ResolveBrand` does
   this for web requests only, and an Octane worker must never carry the
   previous request's team).
2. **`AuthenticateApiToken`** — `Authorization: Bearer <secret>` → `ApiToken`
   by `hash('sha256', $secret)` (one indexed lookup, the `EnsureEntranceDevice`
   pattern). Unknown, revoked or expired → the same `401 invalid_token` with
   `WWW-Authenticate: Bearer error="invalid_token"`. On success
   `Auth::guard('api')->setUser($token)` and `Auth::shouldUse('api')` for
   this request only; `last_used_at` written with `saveQuietly()` at most once
   a minute per token.
3. **`EnsureApiEnabled`** — operator setting `api_enabled` off →
   `403 api_disabled` (after authentication, so an unauthenticated caller
   learns nothing beyond `401`).
4. **`ResolveConsoleScope`** — reused unchanged; an operator-scope token
   resolves as `kind = operator`.
5. **`ResolveApiBrand`** — for routes with `{brand}`: the brand must belong
   to the operator and be in the scope, else `404`; sets `BrandContext`.
6. **`throttle:api-token`** (keyed on the token ULID) and for import routes
   additionally **`throttle:api-import`**. Limits come from
   `config/extensibility.php` (defaults 600 requests/min, 60 import calls/min).
7. **`NoStoreResponses`** and **`EnsureJson`** (an `Accept` that excludes JSON
   → `406`; responses are always `application/json` or
   `application/problem+json`).

No session, cookies, CSRF, locale or Inertia middleware. No CORS headers
(server-to-server only). HTTPS only (ingress). A secret in a query string is
never read.

### 1.4 Conventions

| Topic | Rule |
|---|---|
| Versioning | `/v1` in the path; a breaking change is `/v2`, never an edit of `v1` |
| Payload keys | camelCase, the Laravel Data classes' own shape (ADR-0009) |
| IDs | ULIDs; external references as `source` + `reference` (§4.2) |
| Time | ISO 8601 with offset, always UTC in responses |
| Errors | RFC 9457 Problem Details, `application/problem+json`: `type`, `title`, `status`, `detail`, plus `code` (stable, see §6.1) and for `422` an `errors` object keyed by field |
| Lists | `{ "data": [...], "meta": {...}, "links": { "next": ... } }`, cursor pagination, `limit` ≤ 200 |
| Non-CRUD actions | colon suffix, `POST /plans/{id}:publish` (Google AIP-136) |
| Rate limits | `RateLimit-Limit`, `RateLimit-Remaining`, `RateLimit-Reset` on every response; `429 rate_limited` with `Retry-After` |
| Idempotency | creating `POST`s accept `Idempotency-Key` (any string ≤ 255); the same key and token within 24 h returns the stored response; the same key with a different body → `409 idempotency_key_reused`. Import endpoints are idempotent through external references instead (§4.2) |
| Batches | `{ "items": [...] }`, ≤ 500; `200` with one result per item (`created` / `existing` / `failed` + Problem Details) |
| Dry run | `?dryRun=true` (or `dryRun` in the JSON body) on write endpoints that support it (§4.5); header `Konventix-Dry-Run: true` on the response |
| Documentation | OpenAPI 3.1 at `GET /v1/openapi.json` (§7) |

## 2. Tokens as principal, console, audit

### 2.1 Model `Konventix\Extensibility\Models\ApiToken`

| Column | Type | Notes |
|---|---|---|
| `id` | ULID | |
| `operator_id` | ULID | the owning operator |
| `name` | string(120) | unique per operator among non-revoked tokens |
| `token_hash` | char(64), unique | `hash('sha256', $secret)` |
| `issued_by_user_id` | ULID, nullable | nulled when the issuer is erased |
| `expires_at` | timestamp, nullable | null = no expiry |
| `last_used_at` | timestamp, nullable | |
| `revoked_at` | timestamp, nullable | |
| `revoked_by_user_id` | ULID, nullable | |
| timestamps | | |

- Implements `Authenticatable` and `Authorizable`, uses spatie's `HasRoles`
  with `protected $guard_name = 'web'` so it holds **the existing roles**;
  role rows in `model_has_roles` with `model_type` = the token class and
  `brand_id` = the operator (operator scope).
- The secret: `kvx_` + 48 characters from `Str::random`, shown once. The
  prefix lets GitLab/GitHub secret detection recognise leaked tokens (a custom
  rule for `kvx_[A-Za-z0-9]{48}` is part of the delivery).
- A new guard `api` in `config/auth.php` with a request-less driver that
  only ever receives the token from `AuthenticateApiToken`; it is never used
  on web routes.
- `isUsableAt(CarbonInterface $at): bool` — not revoked, and `expires_at`
  null or in the future.

### 2.2 Actions (Extensibility)

- `IssueApiToken(Actor, name, roleIds, ?expiresAt): IssuedApiToken` — the
  actor must hold `extensibility.manage-api-tokens`; every role must be an
  operator-scope role the actor holds; `expiresAt` must be in the future or
  null; default offered by the form is now + 30 days. Returns the model and
  the plain secret once. Event `ApiTokenIssued`.
- `ChangeApiTokenRoles(Actor, token, roleIds)` — same role rule. Event
  `ApiTokenRolesChanged` (before/after role keys).
- `RevokeApiToken(Actor, token)` — sets `revoked_at`/`revoked_by_user_id`
  under `lockForUpdate`, idempotent. Event `ApiTokenRevoked`.
- No renewal: a new token replaces an old one.
- All three are `AuthorizingAction`s (§3) — the first Actions converted.

### 2.3 Console — Settings → API tokens

Extensibility's `routes/admin`, capability `extensibility.manage-api-tokens`
(new Extensibility `Permission` enum, declared operator-only; granted to the
Operator Admin role by `permissions:sync`).

- **Issue:** name; roles (checkbox list of operator-scope roles the viewer
  holds); expiry: "30 days" preselected, "date", "never" (with a warning
  that the token then stays valid until revoked). After saving, the secret
  in a one-time panel with a copy button and the note that it is not shown
  again.
- **List:** name, issuer, roles, created, expires, last used, status
  (active / expired / revoked).
- **Change roles**, **Revoke** (confirm dialog, irreversible).

### 2.4 Places that assume a `User` role holder

- `RoleAssignmentController`'s member list filters `model_type` to the user
  model; tokens appear only on the token page.
- `AssignRoleToUser` stays user-only; tokens use `ChangeApiTokenRoles`.
- `PermissionHolders` already filters to the user model — unchanged.
- Console controllers that pass `$request->user()->getKey()` as
  `actorUserId` are console-only and untouched; `/v1` goes through the
  dispatcher and `Actor` (§3).

### 2.5 Audit

- Migration on `audit_log_entries`: `actor_type` string(16) not null default
  `user` (`user` | `api_token` | `system`), `actor_id` ULID nullable,
  `on_behalf_of_user_id` ULID nullable. `actor_user_id` stays and keeps being
  written for users.
- `AuditEntry` gains `actorType`, `actorId`, `onBehalfOfUserId` with defaults
  that keep every existing event unchanged.
- `AuditRecorder` resolves the actor from `ActorContext` (§3.1) when the
  entry names none, instead of `Auth::id()`. For a token: `actor_type =
  api_token`, `actor_id` = token, `on_behalf_of_user_id` = issuer, and
  `actor_user_id` null.
- For events that already carry an explicit `actorUserId` (dozens today),
  nothing changes on the console. Every Action reached through `/v1` runs
  under the dispatcher, which sets `ActorContext`; the recorder fills the
  type and id from it whenever the entry's actor is null.
- New audited events: `ApiTokenIssued`, `ApiTokenRolesChanged`,
  `ApiTokenRevoked`, `OperatorApiSwitched` (a change event from
  `UpdateOperatorSettings`, which emits none today), and
  `authorization.denied` from the dispatcher.
- The audit page shows the actor type; a token is named with its issuer.
- GDPR: a token is not a person. Erasing the issuer nulls
  `api_tokens.issued_by_user_id`, `revoked_by_user_id` and
  `audit_log_entries.on_behalf_of_user_id` through Extensibility's and
  Compliance's `Gdpr/` handlers; the token and its entries remain.

### 2.6 The switch

- Migration `operators.api_enabled boolean default true`; `Operator`
  fillable/cast; `OperatorSettingsData` property, `ofModel`, rule;
  `UpdateOperatorSettings` writes it and dispatches `OperatorApiSwitched`
  when it changes; checkbox on `admin/settings/Operator.vue`;
  `OperatorSettings::apiEnabled(): bool` for `EnsureApiEnabled`.
- Off: every `/v1` request answers `403 api_disabled`; tokens persist.

## 3. Dispatcher, Actor, Queries (ADR-0015, approach A)

### 3.1 Platform types (`Konventix\Platform\Authorization`)

- **`Actor`** — value object: `type` (`user` | `api_token` | `system`),
  `id` (ULID; for `system` the name), `label`, and `can(BackedEnum
  $capability): bool` (delegates to the principal's spatie check under the
  current team; `system` answers true). Constructors
  `Actor::fromPrincipal(Authenticatable)`, `Actor::system(string $name)`.
  A missing actor is an error, never a silent pass.
- **`AuthorizingAction`** (interface) — `public static function capability():
  BackedEnum`. The behaviour stays in `handle(...)`.
- **`AuthorizesRows`** (optional interface) — `authorize(Actor $actor,
  mixed ...$arguments): bool`, receives the same arguments as `handle`.
- **`Query`** (interface) — `static capability(): BackedEnum`,
  `for(Actor $actor): Builder`. The builder's scope is the row check; reads
  are not audited.
- **`DryRunSafe`** (marker interface, §4.5).
- **`ActionDispatcher`** — `as(Actor): static`, `dispatch(string $action,
  mixed ...$arguments): mixed`, `can(string $action, mixed ...$arguments):
  bool`, `query(string $query): Builder`.
- **`ActorContext`** — scoped binding; `current(): ?Actor`, set by the
  dispatcher for the duration of `handle`.

### 3.2 `dispatch()` flow

1. Actor: the one from `as()`, else `Actor::fromPrincipal(Auth::user())`,
   else throw `MissingActor`.
2. Brand guard: if an argument is a model with `brand_id` outside the actor's
   `ConsoleScope` → `404` (`ModelNotFoundException`); an operator actor
   passes (ADR-0015 "cross-brand responses").
3. Capability: `$actor->can($action::capability())`.
4. Row check: `authorize(...)` when the Action implements `AuthorizesRows`.
5. Denial → `AuthorizationDenied` (`403 forbidden`) and an audit entry
   `authorization.denied` with the Action class, capability, actor and the
   first model argument's id.
6. Set `ActorContext`, `app($action)->handle(...$arguments)`, restore the
   previous context in `finally`. Transactions stay inside `handle`.

`Actor::system(...)` skips steps 3–4 and is audited as the system, by name.

### 3.3 Rules (architecture tests)

- `handle()` of a class implementing `AuthorizingAction` is called only by
  the dispatcher or from another Action (composition inside an authorized
  operation).
- Converting an Action converts all its callers: controllers call
  `$dispatcher->dispatch(...)`, listeners/commands/jobs call
  `$dispatcher->as(Actor::system('<name>'))->dispatch(...)`.
- `/v1` controllers call only the dispatcher: no `Gate::authorize`, no direct
  `handle()`.
- Extensibility does not import `Konventix\Identity\Models\User` (it already
  may not; the test gains the token model's namespace).

### 3.4 Scope of conversion in this project

Only the Actions the `/v1` endpoints need (§5) plus Extensibility's own. The
console keeps `Gate::authorize` for everything else and migrates module by
module afterwards — one follow-up issue per module, each removing the
controller checks and declaring capabilities on the Actions. Pages that use
converted Actions switch their buttons to `$dispatcher->can(...)`; no global
permission map in shared props (lessons-from-lancore #5).

### 3.5 ADR-0015 amendment (delivered with slice 1)

`handle()` instead of `execute()`; the `api_token` actor; the composition
rule; incremental conversion per module with the architecture test as the
ratchet; the denial audit is implemented by the dispatcher.

## 4. Import semantics

### 4.1 Capability and Actions

- New capability `platform.import-data`, operator-only
  (`Platform\Enums\Permission::operatorOnly()`), granted to Operator Admin.
- Imports are **separate Actions in the owning module** (`ImportAccounts`,
  `ImportEvents`, `ImportRegistrationTypes`, `ImportRegistrations`, `ImportOrders`, `ImportConsents`,
  …). They declare `ImportData` as capability and may compose live Actions
  (`ConfirmRegistration`, `AssignVenue`, `CreateVenue`). Live Actions keep
  every guard for live traffic.

### 4.2 External references (Platform)

- Table `external_references`: `id` ULID, `brand_id` ULID nullable (null for
  operator-wide entities), `source` string(32), `reference` string(191),
  `entity_type` string(64) (the owning module's alias, e.g.
  `identity.account`, `event.event`, `registration.type`,
  `registration.registration`, `commerce.order`, `compliance.policy-version`),
  `entity_id` ULID, `created_at`. Unique `(source, brand_id, entity_type,
  reference)`; index `(entity_type, entity_id)`.
- Contract `Konventix\Platform\ExternalReferences\ExternalReferences`:
  `find(source, entityType, reference): ?string` and `claim(source,
  entityType, reference, callable $create): ClaimResult` — takes a row lock
  inside the caller's transaction, returns `existing` with the id or runs
  `$create` and records it (`created`).
- Semantics: the same reference again → the existing entity, `status:
  existing`, the payload **not** re-applied (changes go through the normal
  update endpoints); a reference already bound to a different entity of the
  same type → `409 external_reference_conflict`.
- Commerce's `orders.legacy_source`/`legacy_reference` (#295) stay; the
  order import registers orders in both. A one-off command registers the
  Eventula rows already on staging (accounts from `map/users.tsv`, events and
  types from `map/events.tsv`, tickets and orders from `map/sales.tsv`) so a
  rerun through the API finds them.

### 4.3 Backdating — `ImportClock`

- Each import payload names the timestamps it may set (listed per endpoint in
  §5); everything else is server-set.
- The import Action runs its per-item work inside `ImportClock::at($utc,
  fn)`: `Carbon::setTestNow($utc)`, the callable, `Carbon::setTestNow()` in
  `finally`. A listener on Octane's `RequestTerminated` resets it again as a
  safety net. This is the mechanism `apply-sales.php` proved on staging, now
  in one place.

### 4.4 No mail — `ImportContext`

- Scoped binding `Konventix\Platform\Imports\ImportContext` with `active():
  bool` and `run(callable)`. Import controllers activate it for the request;
  artisan commands and scripts use `run()`.
- `Messaging\Actions\SendMessage::refusalFor()` checks it **first** (resolved
  in `handle()`, never constructor-injected — `.ai/rules/listeners.md`): an
  active import context returns `suppressed_import`, logged with status
  `suppressed` and reason `suppressed_import`, before preferences and before
  any hold, so `FlushHeldMessages` can never release it later.
- `SendMessage` is the single funnel to the wire today (no `Mail::` calls in
  module code); a test pins that. An import that queues a message is a bug.

### 4.5 Dry run

- `?dryRun=true` wraps the controller call in a transaction that is always
  rolled back; the response carries `Konventix-Dry-Run: true`.
- Allowed only when every Action the endpoint dispatches implements
  `DryRunSafe` (no side effects outside the database except `afterCommit`
  dispatches, which the rollback discards). Otherwise
  `400 dry_run_unsupported`.
- Import endpoints run dry runs inside `ImportContext` too.

### 4.6 Batches

- `{ "items": [...] }`, 1–500 items; each item in its own transaction
  (partial success); response `{ "data": [ { "index", "status", "id",
  "reference", "problem" } ] }`. A rerun is safe through the references, so
  there is no all-or-nothing mode.

## 5. Endpoint catalogue

Paths are relative to `https://<api_host>/v1`. "Kind": A = Action through the
dispatcher, I = import Action (`platform.import-data`, `ImportContext`,
external references), Q = Query. Capabilities name the owning module's enum.

### 5.1 Extensibility and Platform

| Method | Path | Kind | Capability | Notes |
|---|---|---|---|---|
| GET | `/me` | Q | — (any valid token) | token name, roles, capabilities, expiry, issuer |
| GET | `/openapi.json` | — | — (any valid token) | §7 |
| GET | `/operator` | Q | `platform.manage-operator` | name, currency, `smallBusinessScheme` (read-only), `apiEnabled` |
| GET | `/brands` · `/brands/{brand}` | Q | `platform.view-brands` | id, slug, name, domains |
| POST | `/brands/{brand}/roles:sync` | A | `platform.manage-roles` | `permissions:sync` for the brand; returns roles with `defaultKey` |
| POST | `/brands/{brand}/backfills/{name}` | A (system) | `platform.import-data` | allowlist: `identity:replay-profiles`, `identity:announce-social-identities`, `event:replay-details` (`withState`), `registration:announce-ownership`, `registration:announce-standing`, `admission:announce-ownership`; returns the count |

### 5.2 Identity — accounts

| Method | Path | Kind | Payload (per item) |
|---|---|---|---|
| POST | `/brands/{brand}/imports/accounts` | I, batch | `reference`, `username`, `name`, `email` (nullable → placeholder, `emailVerifiedAt` null), `passwordHash` (bcrypt taken as is; cost must be ≤ `hashing.bcrypt.rounds`, else `422`), `createdAt`, `lastLoginAt`, `firstSeenAt`. Server: e-mail lowercased, `locale` null, brand membership, `UserRegistered` |
| POST | `/brands/{brand}/imports/accounts/{reference}/social-identities` | I | `provider` (`steam`), `providerUserId`, `nickname`, `avatarUrl`, `linkedAt` |
| PUT | `/brands/{brand}/imports/accounts/{reference}/roles` | I | `roles: [defaultKey]` (e.g. `platform.brand-admin`) |
| GET | `/brands/{brand}/imports/accounts?source=` | Q | per reference: id, username, name, email, password hash present, Steam id, verified, membership, roles — the input of the verify step |

### 5.3 Event — venues and events

| Method | Path | Kind | Payload |
|---|---|---|---|
| POST | `/brands/{brand}/venues` | A (`event.manage-venues`) | create or update by `slug`: `name`, `addressLine1/2`, `postalCode`, `city`, `countryCode`, … (`VenueData`) |
| POST | `/brands/{brand}/imports/events` | I, batch | `reference`, `slug`, `name`, `description`, `startsAt`, `endsAt`, `timezone`, `state` (`published` / `concluded`), `visibility`, `publishedAt`, `concludedAt` |
| PUT | `/brands/{brand}/events/{event}/venues/{venue}` | A (`event.update-event`) | `isPrimary` (`AssignVenue`) |
| GET | `/brands/{brand}/events` · `/{event}` | Q (`event.view-events`) | incl. primary venue slug |

### 5.4 Registration — types and quotas

| Method | Path | Kind | Payload |
|---|---|---|---|
| POST | `/brands/{brand}/imports/events/{event}/registration-types` | I, batch | `reference`, `name`, `settlement`, `visibility`, `approval`, `confirmationGate`, `unitAmountNet`, `taxClass`, `salesStart`, `salesEnd`, `maxQuantityPerRegistration`, `grants[]` |
| PUT | `/brands/{brand}/registration-types/{type}` | A (`registration.manage-registration-types`) | full update through `UpdateRegistrationType`; `grants[]` as a whole list, in `GrantData`'s own shape: `{ "kind": "seating", "role": "Normal", "quantity": 1, "resourceTypeIds": ["<ULID>"], "seatingMode": "pick" }`. Categories are **this environment's ULIDs**: Registration never reads Resources' tables (design §9.3), so translating a category slug into its ULID is the client's job (§5.6) |
| DELETE | `/brands/{brand}/registration-types/{type}` | A (`registration.manage-registration-types`) | only without registrations, quota links and invitations, else `409 in_use` |
| GET | `/brands/{brand}/events/{event}/registration-types` | Q | price, settlement, visibility, grants with category slugs, linked quotas |
| POST | `/brands/{brand}/quotas` | A (`registration.manage-quotas`) | `name`, `capacity`, `resourceTypeId` (ULID, nullable) |
| PUT | `/brands/{brand}/quotas/{quota}/registration-types` | A (`registration.manage-quotas`) | `registrationTypes: [id or reference]` |
| GET | `/brands/{brand}/quotas` | Q | capacity, consumed, category, linked types |

### 5.5 Resources — categories and plans

| Method | Path | Kind | Payload |
|---|---|---|---|
| POST | `/brands/{brand}/events/{event}/resource-types` | A (`resources.manage-resource-types`) | create or update by `slug`: `name`, `mode`, `description`, `symbol`, `sortOrder` |
| POST | `/brands/{brand}/events/{event}/plans` | A (`resources.manage-plans`) | `name`, `document` (`konventix.plan/v1`), `categoryMap: { "<source resourceTypeId>": "<slug>" }` — every category in the document must map, unlike `resources:plan-import --category` |
| POST | `/brands/{brand}/plans/{plan}:publish` | A (`resources.manage-plans`) | `PublishPlan` |
| GET | `/brands/{brand}/plans/{plan}/document` | Q | canonical JSON (`ExportPlan`) |

### 5.6 Event setup — composed by the client, not by an endpoint

The architecture test allows a module to import only its own code, the
Platform kernel, other modules' Events and the published Messaging and
Compliance surfaces. An endpoint that composes Resources' and Registration's
Actions would cross that line, so there is **no `setup` endpoint**. The
migration wrapper (slice 6) composes it:

- **Export (staging):** `GET …/events/{event}/resource-types` (id → slug),
  `GET …/plans/{plan}/document`, `GET …/events/{event}/registration-types`,
  `GET …/quotas`; category ULIDs replaced by slugs in the written file.
- **Apply (production):** categories (§5.5, by slug, idempotent) → their
  ULIDs by `GET` → plans with `categoryMap` → `PUT` each type's grants with
  the translated ULIDs → quotas and their links → a final export compared to
  the input, 0 differences or stop.

### 5.7 Compliance — legal texts and consents

| Method | Path | Kind | Payload |
|---|---|---|---|
| POST | `/policies` | A (`compliance.manage-policies`) | create or update by `slug`, `brand` nullable (operator-wide) |
| POST | `/policies/{policy}/versions` | A | `version`, `contentMarkdown`, `requiresConsent`, `lawfulBasis`, `effectiveAt`, `reference` |
| POST | `/policies/{policy}/versions/{version}:publish` | A (`compliance.publish-policy`) | `PublishPolicyVersion` (fires `PolicyPublished`) |
| PUT | `/policies/{policy}/bindings` | A (`compliance.manage-policy-bindings`) | `bindings[]` (ADR-0066) |
| POST | `/brands/{brand}/imports/consents` | I, batch | `policy` (slug), `version` (`current` or a reference), `grantedAt`, `accounts: [reference]`; never over an existing or withdrawn consent (the rule of `GrantImportedConsentsCommand`); `captureContext` = the source |
| POST | `/brands/{brand}/consents:grant-imported` | I | `grantedAt`, `joinedBy` — the #350 command |
| GET | `/brands/{brand}/consents/summary` | Q (`compliance.view-consents`) | consents per version by capture context, outstanding per version |

The purchase-AGB consent for buyers only depends on **#380** (the signup and
login gate ignores bindings): the endpoint is built regardless; the migration
uses it for `terms` only once #380 is resolved.

### 5.8 Platform — imprint and footer

| Method | Path | Kind | Notes |
|---|---|---|---|
| PUT | `/brands/{brand}/footer-links` | A (`platform.manage-footer-links`) | the footer's link list, e.g. imprint and privacy pointing at the policy pages |
| PUT | `/brands/{brand}/static-pages/{slug}` | A (`platform.manage-static-pages`) | the `imprint` static page |

### 5.9 Sales — two imports, one per module

Registration and Commerce may not use each other's Actions or models, so a
purchase is imported in two calls the wrapper makes in sequence. A rerun
after a failure between them completes the second, because both are
idempotent on their references.

| Method | Path | Kind | Payload (per item) |
|---|---|---|---|
| POST | `/brands/{brand}/imports/registrations` | I (Registration), batch | `reference` (`ticket:<id>`), `account` (account reference), `registrationType` (type reference), `at` (UTC), `paymentStatus` (`paid` / `none`) |
| POST | `/brands/{brand}/imports/orders` | I (Commerce), batch | `reference` (`purchase:<id>`), `payer` (account reference), `at` (UTC), `provider` (`paypal` / `stripe` / `cash`), `transactionId`, `expectedGross`, `lines[]: { registration (ticket reference), label, unitAmountNet, taxClass }` |
| GET | `/brands/{brand}/imports/registrations?source=` | Q | per reference: registration id, type, registrant, status, payment status |
| GET | `/brands/{brand}/imports/orders?source=` | Q | per reference: order id, payer, status, gross, provider, payment count |
| GET | `/brands/{brand}/imports/summary` | Q (`platform.import-data`, Platform) | counts the wrapper stops on, read through each module's own summary contract: registrations by status and payment status, orders and gross, payments by provider, admissions, seat claims by state, quota consumption, invoices, messages queued since the first import call (must be 0) |

`ImportRegistrations` (Registration) does per ticket what `apply-sales.php`
does today: registration written directly, `RegistrationSubmitted`,
`ConfirmRegistration` (admissions, seat claims, projections), quotas
consumed, `paymentStatus` as sent — inside `ImportClock::at($at)` and
`ImportContext`. `ImportOrders` (Commerce) resolves each line's registration
through `ExternalReferences`, refuses a line whose registration is not
imported yet (`422 registration_not_imported`), and writes the order with
the external marker, lines through `TaxCalculator` with the operator's §19
flag, one succeeded payment with `externalId` null — no `OrderPaid`, no
invoice; `422 gross_mismatch` when the computed gross differs from
`expectedGross`.

The summary is Platform's: each module binds a small contract
(`Platform\Imports\ImportSummaryContributor`) that returns its own counts,
the pattern `BrandMemberLookup` already uses.

### 5.10 Deliberately not in the API

Pinning or unpausing the HelmOp; the §19 flag (read-only via `/operator`);
taking an event live (event public, types `instant`/`public`); the welcome
mail (the migration's point of no return). `…/plans/{plan}:publish` exists,
but the migration wrapper does not call it.

## 6. Errors, tests

### 6.1 Error codes

| Status | `code` | When |
|---|---|---|
| 400 | `dry_run_unsupported` | `dryRun` on an endpoint with a non-`DryRunSafe` Action |
| 401 | `invalid_token` | unknown, revoked or expired token (indistinguishable) |
| 403 | `api_disabled` | operator switch off |
| 403 | `forbidden` | capability or row check denied (audited) |
| 404 | `not_found` | unknown resource, another brand's resource, module off for the brand |
| 406 | `not_acceptable` | `Accept` excludes JSON |
| 409 | `external_reference_conflict` · `idempotency_key_reused` · `in_use` | §4.2, §1.4, §5.4 |
| 422 | `validation_failed` | with `errors` per field |
| 429 | `rate_limited` | with `Retry-After` |
| 500 | `internal_error` | anything else; no trace unless `APP_DEBUG` |

### 6.2 Tests

- **Host and stack:** `/v1` answers only on the API host; brand and admin
  hosts do not serve it and the API host serves nothing else; switch;
  `401` identical for unknown/expired/revoked; `WWW-Authenticate`;
  **two consecutive requests with different tokens in one worker keep their
  own team id and scope**; rate-limit headers and `429`; `406`; Problem
  Details shape; `Idempotency-Key` replay and reuse conflict.
- **Tokens:** issue with role subset rule, secret shown once and stored
  hashed, expiry default and "never", change roles, revoke, `last_used_at`
  throttling, audit events, GDPR nulling of the issuer.
- **Dispatcher:** capability, row check, cross-brand `404` vs operator,
  denial audited, system actor audited by name, `ActorContext` restored after
  nested dispatch, audit rows with `actor_type`.
- **Architecture:** the rules of §3.3.
- **Module boundaries:** the architecture test stays green; no import Action
  uses another module's Actions or models (§5.6, §5.9).
- **Imports:** every import endpoint returns `existing` on a second call and
  `409` on a conflicting reference; backdating reaches admissions and seat
  claims; no `queued` message; dry run leaves the database unchanged; batch
  partial failure.
- **Contract (§7):** every `/v1` route appears in `openapi.json`; the
  committed file equals the generated one.
- **Acceptance:** the Eventula migration through the API against staging —
  the numbers of §0.

## 7. OpenAPI generator

- `php artisan api:openapi` builds OpenAPI 3.1 from the registered `/v1`
  routes and the Data classes their controllers take and return, reading the
  same type information `typescript-transformer` already reads (no new
  dependency). Controllers declare their Data classes, summaries and error
  codes with PHP attributes where the signature does not say enough (the
  grant union, batch results, Problem Details).
- Output committed as `docs/api/openapi.json`, served at `/v1/openapi.json`.
- The pipeline regenerates and fails on a difference (the `generated.d.ts`
  pattern).
- The plan may schedule the generator after the endpoints; until then the
  contract test checks that every `/v1` route has an entry in a hand-kept
  `openapi.json`.

## 8. Delivery slices

1. **Authorization core:** `Actor`, `AuthorizingAction`, `AuthorizesRows`,
   `Query`, `DryRunSafe`, `ActionDispatcher`, `ActorContext`; audit columns
   and `AuditRecorder`; architecture tests; ADR-0015 amendment.
2. **API shell and tokens:** `api_host` (migration, install flag, chart),
   middleware stack, `api` guard, `ApiToken` with roles, token Actions and
   console, `api_enabled` switch, Problem Details renderer, rate limiters,
   `Idempotency-Key`, `/v1/me`.
3. **Import foundation:** `platform.import-data`, `external_references` and
   the contract, `ImportContext` + `SendMessage` check, `ImportClock`, dry
   run, batch envelope, the staging backfill of references.
4. **Endpoints:** accounts → venues/events/types → categories/plans/quotas
   (event setup composed by the wrapper) → policies/consents → registrations and orders → summary and backfills.
5. **OpenAPI generator** (may move behind 4 or later).
6. **Migration wrapper** `run-migration.sh` against the API; the runbook
   switches over; the tinker scripts stay as fallback until the production
   run is signed off.

## 9. Documentation and operations

- **ADR-0073:** corrected in the same change as this spec — API host instead
  of the admin host, `403 api_disabled`, hand-written guard instead of
  Sanctum, authorization through the dispatcher.
- **ADR-0015:** amendment with slice 1 (§3.5).
- **Extensibility `SPEC.md` / `TODO.md`, `docs/architecture/module-map.md`:**
  "post-release" and the OAuth-app model replaced by ADR-0073 (slice 2).
- **Helm chart and fleet:** `api_host` ingress and install value per instance
  (slice 2).
- **Runbook:** switches to the API with slice 6.

## 10. Open points carried into the plan

- #380 must be resolved before the migration uses the purchase-AGB consent
  import for buyers only.
- The DNS name of the API host per instance (e.g. `api.staging.sxlan.de`)
  and its TLS certificate are the platform team's; the chart only needs the
  name.
