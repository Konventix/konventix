# ADR-0073: A token API for automation, with tokens that hold roles like users

**Status:** proposed (2026-09-30, decisions by the operator on 2026-09-30;
corrected the same day by the design review, see
`docs/superpowers/specs/2026-09-30-token-api-design.md`)

## Context

Konventix has no machine-to-machine write surface. ADR-0009 keeps Inertia as
the only first-party client and names an external API "a later, separate
contract"; ADR-0019 deleted LanBrackets' REST API and its `ApiToken` auth; the
module map assigns `Api` to Extensibility as post-release work. The only
routes under `routes/api` today are the door devices (Admission's
`entrance.php`, authenticated by `EnsureEntranceDevice`) and the payment
webhooks — both narrow, neither a general API.

The Eventula migration (runbook `docs/runbook-eventula-migration.md`) showed
what that costs. Every step runs as a PHP file copied into the web pod and
executed through `php artisan tinker`: accounts, events, venues, registration
types, seats, quotas, sales. The parts that had no script were done by hand
in the console on staging — seat categories, the seating plan, the grants on
nine registration types (one save per grant, #376), the quota — and would
have to be done by hand again on production, from memory. The tinker route
also needs `kubectl exec` into a production pod, which is the wrong privilege
for "create a quota", and it bypasses every authorization check by
construction.

The operator wants that work automated, and wants the result to be a general
capability rather than a migration tool: the same API should serve the next
import, a staging-to-production copy of an event's setup, or the club's own
scripts.

## Decision

### 1. A versioned JSON API under `/v1` on its own host, owned by Extensibility

- The API has **its own host per operator** (`operators.api_host`, set like
  `admin_host`, not editable in the console): a host is a brand host, the
  admin host or the API host, never two of them. The API host serves nothing
  but `/v1`, with no session, cookies or web middleware; brand and admin
  hosts never serve it. The brand is a path segment,
  `https://<api_host>/v1/brands/{brand}/…`.
- Extensibility owns the token model, the guard, the switch (point 5), the
  middleware that resolves the API host to its operator and role scope on
  every request, and the API's documentation.
- **Each module contributes its own endpoints** in its own `routes/api/`
  file, calling its own Actions and returning its own Data classes (ADR-0004,
  ADR-0009). Extensibility never writes another module's tables. That is the
  shape `admission/routes/api/entrance.php` already has.
- Requests and responses are Laravel Data objects — the same classes the
  console's controllers use where one exists (ADR-0009: one source of
  truth). Errors use Laravel's validation shape (`422`), plus `409` for a
  conflicting external reference (point 6).
- This brings Extensibility's `Api` forward from "post-release". The
  guard-rail of the module map still holds in its intent: `v1` is versioned
  from day one, and a breaking change means `v2`, not an edit.

### 2. Tokens hold roles, exactly like users

- A token is its own **principal**: an `ApiToken` model that is
  `Authenticatable` and carries roles through the same role system as users
  (ADR-0013: capability enums per module, roles as data; spatie teams per
  brand/operator scope). Once a request is authenticated, the `ConsoleScope`
  resolution (#163) and every capability check answer for the token exactly
  as they would for a user holding the same roles. There is no second
  permission system and no token "abilities" list beside the roles.
- **Authorization runs on the Actions.** ADR-0015's dispatcher does not
  exist yet — the console authorizes in controllers. The API is where it is
  built: every `/v1` controller dispatches Actions through it, the Actions
  declare their capability, and the console migrates module by module
  afterwards (ADR-0015 amendment).
- **For now only operator admins issue tokens, and a token holds operator-scope
  roles.** It can be given only roles its issuer holds at the moment of
  issuing. Brand-scope tokens (a brand admin issuing a token for one brand)
  are a later extension of the same model, not a new one.
- A token acts as itself, not as its issuer: the issuer can leave, be
  demoted or be erased, and the token's audit trail stays attributable. It
  can be revoked by any operator admin at any time.

### 3. Lifetime: 30 days by default, no technical maximum

- The issuing form defaults to an expiry 30 days out. The issuer may choose
  any other date or none; the platform enforces **no upper bound**. That is
  the operator's call for their own automation, and a stale token is
  handled by revocation and by the visible `last_used_at`, not by a ceiling.
- The secret is shown once at issuing and stored hashed. The console lists
  tokens with name, issuer, roles, created, expires and last used.

### 4. Audited like every other interaction

- Every write through the API goes through the same Actions as the console,
  so it produces the same domain events, and Compliance's audit trail
  (subscribed to those events) records it with the **token as the actor**
  — actor type `api_token`, the token's ULID — and the issuing user alongside.
- Issuing, changing roles of and revoking a token are audited events of their
  own. Denied Actions are audited as ADR-0015 already requires; denied reads
  are not.

### 5. The API stays, and an operator setting switches it off

- An operator setting **"API enabled"** (Platform's operator settings,
  console) gates every token-authenticated route. Switched off, `/v1`
  answers `403 api_disabled` to an authenticated caller (an unauthenticated
  one gets `401`) — a refusal, not the "try again later" of a `503`; tokens
  keep existing and work again when it is switched back on. The door devices and
  the payment webhooks are **not** behind this switch — they are not token
  API routes.
- The setting defaults to **on**; an operator who does not use the API
  switches it off. The switch is audited.

### 6. Import semantics are an explicit capability, not a migration special case

What the Eventula scripts had to work around is a general need of any import,
so the API owns it once:

- **External references.** Import endpoints take `source` and `reference`
  (e.g. `eventula` / `purchase:560`) and are **idempotent** on them: a repeat
  answers `200` with the existing entity, a reference that already points at
  a different entity answers `409`. The mapping is a Platform-owned registry
  (`source`, `reference`, entity type, entity ULID, brand), written by the
  owning module through a Platform contract (the `BrandMemberLookup` shape,
  ADR-0004). Commerce's `orders.legacy_source`/`legacy_reference` (#295) stay
  as they are and are registered there too.
- **A dedicated capability** (`platform.import-data`, operator scope) is
  required for import endpoints, because they may do what no normal endpoint
  may: accept **backdated timestamps** (`created_at`, `submitted_at`,
  `confirmed_at`, `paid_at`, `linked_at`, `first_seen_at`), write a record in
  its **final historical state** (a concluded event, a confirmed and paid
  registration) past guards that exist for live traffic (a closed sales
  window, a `link`-only type, legal texts that did not exist then), and
  create a Commerce order carrying an external marker that therefore issues
  no invoice and fires no `OrderPaid` (#295).
- **Imports send no mail.** An import request runs inside a scoped
  `ImportContext`; Messaging's send path records a message it would have
  sent as `suppressed_import` instead of queuing it. The guarantee lives in
  one place on the server, not in each client unregistering listeners (what
  `apply-sales.php` does today).
- **Dry run.** Every write endpoint accepts `?dry_run=1`: it runs in a
  transaction, returns what it would have done and rolls back.
- **Batches.** Import endpoints accept arrays (bounded, e.g. 500 items) and
  answer per item with `created | existing | failed`.

### 7. Operational limits

- Throttled per token (Laravel rate limiter keyed on the token ULID); the
  limit is configuration, not code.
- Stateless: no session, no cookies, no CSRF on `/v1` — safe under
  Octane by construction (`.ai/rules`: scoped bindings for anything per
  request, including `ImportContext`).
- Authentication through a **hand-written guard**: a hashed bearer secret
  looked up in one indexed query, the pattern Admission's door devices
  already use. Not Sanctum: its integer-keyed token table, its session-first
  guard and its own token model fit a ULID principal that holds roles worse
  than the few lines it would save.
- Errors are RFC 9457 Problem Details; the OpenAPI description is generated
  from the routes and Data classes (details in the design spec).

## Consequences

- The Eventula migration can run from the operator's machine with one token
  instead of `kubectl exec` into a pod, and the staging hand steps (seat
  categories, plan, grants, quota) become an export from staging and an apply
  to production. The runbook moves to the API once the endpoints exist; the
  tinker scripts stay until then.
- Every module that wants to be automatable owns API endpoints and their
  tests; the API grows endpoint by endpoint, starting with what the
  migration needs.
- The `ImportContext` and the external-reference registry are cross-cutting
  and must be honoured by every module's import endpoints and by Messaging.
  An import endpoint that sends mail or ignores its reference is a bug.
- A token with no expiry and operator roles is as powerful as an operator
  admin who never logs out. The mitigations are visibility (`last_used_at`,
  the audit trail), revocation, the kill switch and the default expiry — not
  a hard limit. That trade-off is the operator's, taken knowingly.
- `v1` is a contract: once a third party uses it, removing or reshaping a
  field needs `v2`. Until the operator declares it public, the first
  consumers are the operator's own scripts.

## Alternatives considered

- **Keep tinker scripts per task.** Works, but needs cluster privileges for
  data work, bypasses authorization and audit, and leaves every console-only
  step manual. Rejected.
- **A migration-only API** (a fixed set of `/migration/*` endpoints for
  Eventula). Faster to build, dead after the cutover, and the next import
  starts from zero. Rejected in favour of the general API with an import
  capability.
- **Token abilities instead of roles** (Sanctum's ability strings). A second
  permission vocabulary beside ADR-0013's capability enums, with drift
  between the two guaranteed. Rejected: tokens hold roles.
- **Tokens act as their issuer.** Simpler, but the audit trail would name a
  person for a script's action, and demoting or erasing the person would
  silently change or break the automation. Rejected.
- **A mandatory maximum lifetime.** Rejected by the operator: default 30
  days, no ceiling.

Related: ADR-0004, ADR-0009, ADR-0013, ADR-0015, ADR-0019, ADR-0029, #295,
#376, #380.

## Note (2026-10-25): the dry-run flag as implemented

The dry run in decision 6 is built differently from what the decision text
says; the text above is left as decided.

- The flag is named `dryRun`, not `dry_run`. It is read from the request
  input, so `?dryRun=true` in the query string works, and so does `dryRun` in
  a JSON body.
- Only routes that opted in accept it, not every write endpoint. A request
  with `dryRun` on any other route is answered with a 400 problem,
  `dry_run_unsupported`.
- A dry run executes inside a transaction that is always rolled back (also
  discarding `afterCommit` dispatches) and the response carries the header
  `Konventix-Dry-Run: true`.

The OpenAPI description at `/v1/openapi.json` lists the parameter on exactly
the endpoints that accept it.
