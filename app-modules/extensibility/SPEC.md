# Extensibility — Specification

> Stable document. Describes what this module *is*. Task tracking lives in
> `TODO.md`.

> **Scope.** The token API (ADR-0073, `docs/superpowers/specs/2026-09-30-token-api-design.md`)
> ships in 0.15.0. The MCP server with its OAuth 2.1 authorization server
> (ADR-0096, #651) ships in 0.39.0 and is switched off everywhere until an
> operator has an MCP host and turns it on. Webhooks and third-party OAuth
> applications remain post-release and provisional: no external contract beyond
> `/v1` and MCP is published before the internal event contracts are stable
> (module map, `docs/architecture/overview.md`).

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

- **The MCP server (ADR-0096)** — a second way into the same endpoints, for a
  *person* acting through an AI client:
  - **The MCP host** — `operators.mcp_host` (set at install, like the API host)
    and the operator's switch `operators.mcp_enabled`, **off by default for every
    operator**. `RestrictMcpHost` lets that host serve MCP and its OAuth
    endpoints only; `ResolveMcpHost` makes the host the operator and the audience;
    `EnsureMcpEnabled` answers a switched-off host with one clear 403.
  - **The protocol** — `laravel/mcp` (Streamable HTTP, JSON-RPC, tool listing and
    calls) behind `McpEndpointController`; the `mcp` guard (`McpGuard`) holds the
    person for one request.
  - **The tool contract** — modules register a `McpToolSpec` per `/v1` endpoint with
    Platform's `McpToolRegistry` (`registerMcpTools()`); `EndpointTool` presents
    it (schema from `EndpointDescription`, i.e. from the OpenAPI generator, and
    honest annotations) and `EndpointCaller` runs the endpoint's own controller
    as the person through the `mcp-v1` middleware group (`ResolveMcpScope`
    applies the console's scope rules with the brand as an argument). Two tools
    are the person's own view of a token endpoint: `list_brands` and `whoami`.
    `McpToolCoverageTest` compares the registry with the `/v1` route list.
  - **The OAuth 2.1 authorization server** — Passport's engine
    (league/oauth2-server) with Konventix's routes and tables: dynamic client
    registration of public clients (`ClientRegistrar`, `RedirectUriPolicy`),
    PKCE-only code and refresh grants (`TokenController`), revocation, the
    consent screen on the console host (`ConsentController`, `ConsentRequest`),
    and the checks on every call (`PassportTokenVerifier`: scope, token row,
    client not blocked, client belongs to this operator, account open).
    `GrantRevoker` is every way a grant ends; `GrantReplay` ends a whole grant
    on a replayed code or refresh token and at the absolute lifetime (the
    `Bridge\Guarded*` repositories, row locks inside one transaction);
    consent asks operator-level people for a fresh sign-in and flags look-alike
    redirect hosts (punycode shown, mixed scripts, first-time host).
  - **Connected applications** — the person's own list and the operator's list of
    clients with the block lever; GDPR export and deletion of grants.
  - **Limits, audit, metrics** — rate limits per person and client, per address for
    registration (also per operator) and token endpoints (failures per client and
    address) (configuration in `config/extensibility.php`); audit entries
    `McpToolCalled`, `McpConsentDecided`, `McpTokenIssued`, `McpClientRegistered`,
    `McpPersonalDataRead`, `McpGrantRevoked`, `McpGrantsRevokedForAll` and the
    `via`/`via_id` context on audit entries; the `extensibility_mcp_*` metrics.
    The operator's "Revoke all MCP connections" sits beside the MCP switch
    (Platform's operator settings page posts to `admin.mcp-clients.revoke-all`).

Post-release, still provisional: third-party OAuth applications, webhook
subscriptions and delivery (signing, retries, dead-lettering, delivery log).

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
| `AccountsMerged` (#285) | Identity | `ReportApiTokensOnAccountsMerged`, ungated, inside the merge transaction: moves nothing (`api_tokens` holds only the actor columns `issued_by_user_id` / `revoked_by_user_id`, which stay) and lists every token the closed account issued that is still usable as a merge-report conflict "Still active, review". That listener writes nothing. `MoveExtensibilityDataOnAccountsMerged` (ADR-0096) revokes the closed account's MCP grants (access tokens, refresh tokens, open authorization codes) instead of moving them: the survivor never consented to those applications. |
| `UserCredentialsChanged` (ADR-0096) | Identity | `RevokeMcpGrantsOnCredentialsChanged`, ungated: a changed or reset password, or "log out other sessions", revokes that person's MCP grants. |
| Others: none yet; see Open questions | | |

In principle Extensibility subscribes to every module's public events — that is
what an outbound webhook tier is for. The concrete list cannot be fixed while
those contracts are still moving, which is exactly why this module is scheduled
after release. Any listener it does add must short-circuit when the feature is
off for the brand (ADR-0003).

## Capabilities

Declared in `src/Enums/Permission.php`. Roles that grant them are per-brand
data, not code (ADR-0013).

Administering API tokens and the MCP clients of the operator (see `src/Enums/Permission.php`;
both operator-only). A person's own connected applications need no capability
beyond being signed in. The permissions a
token acts under are the owning modules' capabilities, granted through roles,
never redeclared here. Post-release: administering webhook subscriptions and
reading the delivery log.

**Authorization is ADR-0015 (spec 2026-10-05 Part D).** Token-console writes are authorizing Actions (`RevokeApiToken` checks its row) reached through `ActionDispatcher`; token-console reads are `Query` classes (`ApiTokensQuery`). The `/v1` controllers only dispatch (ADR-0073). The app-wide guard (`tests/Unit/ArchitectureTest.php`) walks every module, this one included; there is no module list.

## Activation

Pennant feature: **`extensibility`**. Registration happens at boot regardless;
the feature gates routes, navigation, UI slots, and listeners (ADR-0003).

Nothing in the first-party product depends on this module. An operator without
an `api_host` serves no `/v1` at all, and one without an `mcp_host` (or with
`mcp_enabled` off, the default) serves no MCP and issues no OAuth tokens.

## Open questions

- Webhook delivery policy: signature scheme, secret rotation, retry and backoff
  schedule, dead-letter handling, replay. Delivery likely needs its own queue.
- How third-party OAuth scopes would map onto module capability enums without
  duplicating them. (MCP has one scope, `mcp:use`; the approving person's roles
  are the permission model.)
- MCP, product decisions left to the operator (ADR-0096, "Open points"):
  narrowing the scope of a connection, a read-only consent, an allowlist of
  redirect hosts (today every host is shown and flagged, none refused), grants
  per brand, and the data processing agreement with the AI provider.
- How a proprietary plugin registers and is discovered, and where the ADR-0011
  licensing line falls for the in-process alternative.
- Whether the offline-capable entrance client uses this tier or a dedicated
  internal channel.
- How LanBrackets' webhook integration (ADR-0012) relates to this tier.
