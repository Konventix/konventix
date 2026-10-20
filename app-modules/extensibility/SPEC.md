# Extensibility — Specification

> Stable document. Describes what this module *is*. Task tracking lives in
> `TODO.md`.

> **Scope.** The token API (ADR-0073, `docs/superpowers/specs/2026-09-30-token-api-design.md`)
> ships in 0.15.0. Webhooks and OAuth applications remain post-release and
> provisional: no external contract beyond `/v1` is published before the
> internal event contracts are stable (module map, `docs/architecture/overview.md`).

## Purpose

Extensibility is the **out-of-process tier**: how automation that does not run
inside the monolith — an operator's script, a migration, a third-party
integration — talks to Konventix. Today that is a versioned JSON API under
`/v1`, served on its own per-operator host and authenticated by API tokens that
hold roles exactly like users. First-party features stay in-process modules
communicating over internal events (ADR-0002, ADR-0004). This module owns
transport and authorization plumbing. It owns no domain behaviour and no
endpoint's logic.

ADR-0011 keeps this tier load-bearing for the commercial model: proprietary
plugins talk to the AGPL core only over it, or across clearly separated module
boundaries.

## Owns

- **The API host** — `operators.api_host`; the global `RestrictApiHost`
  middleware serves `/v1` only there, and `ResolveApiHost` resolves the host to
  its operator and sets the spatie team per request.
- **The token principal** — `ApiToken` (authenticatable, holds roles under the
  operator team with guard `web`), its issuing, expiry and revocation, and the
  console for it.
- **The API conventions** — the error format (RFC 9457 Problem Details,
  `application/problem+json`: `type`, `title`, `status`, `detail`, a stable
  `code`, and `errors` keyed by field for `422`; the error codes table lives in
  the design spec §6.1), idempotency keys, rate limits,
  the `routes/api/v1` convention each module follows, and the generated OpenAPI
  document.

Post-release, still provisional: OAuth applications, webhook subscriptions and
delivery (signing, retries, dead-lettering, delivery log).

## Does not own

This is the section that matters most for this module. Extensibility is a pipe.

- **Any endpoint's domain logic.** Each module contributes its own
  `routes/api/v1` file and its own Actions and Data; `/v1` controllers only
  dispatch (ADR-0073).
- **Any domain state or domain decision.** It never decides whether a
  registration is confirmed, an order is paid, or an admission grants entry.
  Those belong to Registration, Commerce, and Admission respectively. An inbound
  API call authenticates here and is then executed by the owning module's own
  Action, with that module's rules and transactions.
- **The internal event contract** — each emitting module owns its own events
  (ADR-0004). Extensibility subscribes and projects outward. It never redefines
  a payload, never enriches one by reading another module's models, and never
  becomes the place where cross-module logic quietly accumulates.
- **Capability definitions** — every module's `src/Enums/Permission.php` is the
  authoritative catalog for what it owns (ADR-0013). OAuth scopes map onto those
  capabilities; Extensibility does not invent domain permissions of its own
  beyond administering apps and subscriptions.
- **Roles and grants** — per-brand data via spatie/laravel-permission
  (ADR-0013).
- **First-party frontend payloads** — Inertia plus laravel-data (ADR-0009).
  There is no REST API for our own frontend, and first-party pages must not be
  built on the external API: it is a separate contract with a separate
  versioning promise.
- **Human-facing notifications** — Messaging. A webhook is a machine delivery,
  not a notification channel.
- **Brand resolution, Pennant gating, the plugin registry** — Platform.
- **End-user authentication and sessions** — Identity. OAuth here authorizes
  *applications*; a person logging in is Identity's concern.
- **Anything that could be a first-party module.** If a feature can live
  in-process as a module, it is a module (ADR-0002). This tier is not a
  shortcut around module boundaries.

## Public contract (events)

Events are the only way other modules may react to this one (ADR-0004).
Payloads carry ULIDs and scalars — never Eloquent models.

| Event | Emitted when | Payload |
|---|---|---|
| None yet; see Open questions | | |

This module's outward contract is HTTP, not internal events. If it ever emits
anything, it will be operational (a delivery permanently failed, an app was
revoked) — never domain events, which belong to the modules that own the domain.

## Consumes

Events from other modules that this module listens to, and the read models it
maintains from them.

| Event | Owning module | Why |
|---|---|---|
| `AccountsMerged` (#285) | Identity | `ReportApiTokensOnAccountsMerged`, ungated, inside the merge transaction: moves nothing (`api_tokens` holds only the actor columns `issued_by_user_id` / `revoked_by_user_id`, which stay) and lists every token the closed account issued that is still usable as a merge-report conflict "Still active, review". It is a report-only listener, so it is not a `Move<Module>DataOnAccountsMerged` and the coverage test allow-lists the module. Writes nothing |
| Others: none yet; see Open questions | | |

In principle Extensibility subscribes to every module's public events — that is
what an outbound webhook tier is for. The concrete list cannot be fixed while
those contracts are still moving, which is exactly why this module is scheduled
after release. Any listener it does add must short-circuit when the feature is
off for the brand (ADR-0003).

## Capabilities

Declared in `src/Enums/Permission.php`. Roles that grant them are per-brand
data, not code (ADR-0013).

Administering API tokens (see `src/Enums/Permission.php`). The permissions a
token acts under are the owning modules' capabilities, granted through roles,
never redeclared here. Post-release: administering webhook subscriptions and
reading the delivery log.

**Authorization is ADR-0015 (spec 2026-10-05 Part D).** Token-console writes are authorizing Actions (`RevokeApiToken` checks its row) reached through `ActionDispatcher`; token-console reads are `Query` classes (`ApiTokensQuery`). The `/v1` controllers only dispatch (ADR-0073). The app-wide guard (`tests/Unit/ArchitectureTest.php`) walks every module, this one included; there is no module list.

## Activation

Pennant feature: **`extensibility`**. Registration happens at boot regardless;
the feature gates routes, navigation, UI slots, and listeners (ADR-0003).

Nothing in the first-party product depends on this module. An operator without
an `api_host` serves no `/v1` at all.

## Open questions

- Webhook delivery policy: signature scheme, secret rotation, retry and backoff
  schedule, dead-letter handling, replay. Delivery likely needs its own queue.
- How OAuth scopes would map onto module capability enums without duplicating
  them.
- How a proprietary plugin registers and is discovered, and where the ADR-0011
  licensing line falls for the in-process alternative.
- Whether the offline-capable entrance client uses this tier or a dedicated
  internal channel.
- How LanBrackets' webhook integration (ADR-0012) relates to this tier.
