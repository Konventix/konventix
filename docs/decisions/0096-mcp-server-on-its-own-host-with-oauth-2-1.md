# ADR-0096: One MCP server on its own host, with OAuth 2.1, and Konventix as the authorization server

**Status:** accepted (2026-11-04, operator; decision log Round 22,
D-MCP-01 … D-MCP-07; GitLab #651, release 0.39.0). Builds on ADR-0073 (the
token API), ADR-0015 (Actions and Queries behind the dispatcher), ADR-0009
(Inertia is the first-party client; this is the second non-Inertia client after
`/v1`), ADR-0004 (module boundaries), ADR-0013 (roles) and ADR-0059
(observability).

## Context

AI clients such as Claude (Desktop, Code, the connectors on claude.ai) can
work with an application's data through the Model Context Protocol. The wish
is to let a person do that with the data of a Konventix instance — events,
registrations, quotas, orders, coupons, seating plans — with exactly the rights
they hold, without anyone copying a token by hand.

Everything such a client would do already exists behind the dispatcher
(ADR-0015), and the token API (ADR-0073) already offers it to machines with
the same Data classes. What was missing is a second way in that is *a person's*:
OAuth sign-in, consent, and their rights per call.

## Decision

1. **Scope: everything the token API covers, reads and writes (D-MCP-01).** No
   mandatory dry run. Where `/v1` knows `dryRun` or an idempotency key, the tool
   takes it as an optional argument. New functions are not invented for MCP:
   what `/v1` cannot do comes first into the token API.
2. **Each module registers its own tools, explicitly (D-MCP-05).** A
   `McpToolSpec` (name, the `/v1` route it stands for, title, destructive and
   idempotent hints) per endpoint, registered in the module's
   `registerMcpTools()` with Platform's `McpToolRegistry`. Nothing is exposed
   automatically, and a test compares the registry with the `/v1` route list, so
   an endpoint without a tool (or without a stated reason) fails the build.
3. **A tool runs its endpoint, as the person.** The tool has no logic and no
   authorization of its own: it builds the request the endpoint would have
   received and runs the endpoint's own controller through the route's own
   middleware, with the `mcp-v1` group instead of `api-v1`. The Data classes,
   validation, `ActionDispatcher` calls and capability checks are therefore the
   endpoint's, by construction, and the input schema is generated from the very
   description that publishes `docs/api/openapi.json`. The Action refuses what
   the person may not do; a removed role takes effect on the next call because
   roles are read per call.
4. **The principal is the consenting person (D-MCP-04).** The real user model,
   with their roles under the operator or the named brand (`ResolveMcpScope`
   applies the console's scope rules; a brand user is limited to a brand where
   a role lets them into the console). Audit: the person is the actor, the
   OAuth client rides beside them (`via`, `via_id`) in every audit entry written
   during the call, and every writing call, refused ones included, leaves an
   `extensibility.mcp.tool-called` entry.
5. **OAuth 2.1 from the start (D-MCP-02), Konventix as authorization server
   (D-MCP-03).** Authorization-code grant with PKCE (S256 only, mandatory) and
   refresh tokens with rotation; dynamic client registration (RFC 7591) for
   public clients only; authorization server metadata (RFC 8414) and protected
   resource metadata (RFC 9728). No implicit, password or client-credentials
   grant is served. The engine is `league/oauth2-server` through Laravel
   Passport; routes, tables, consent and checks are Konventix's.
6. **Its own host per operator (D-MCP-06).** `operators.mcp_host`, set at install
   like `admin_host` and `api_host`, serves MCP and its OAuth endpoints and
   nothing else; brand, console and API hosts serve no MCP; one host is exactly
   one of brand, console, API or MCP. Streamable HTTP transport. Sign-in and
   consent happen on the operator's **console host** (that is where the normal
   sign-in, passkeys and console OIDC live): the MCP host's authorization
   endpoint hands over to it.
7. **Off by default, everywhere.** The operator's switch `mcp_enabled` is false
   for every operator, including every operator that exists before this release;
   the migration adds the column with default false and never sets a host. No host
   means no MCP. Switched off, the MCP host answers everything with one clear
   403. Switching it is audited.
8. **Release 0.39.0 (D-MCP-07).**

## Implementation rulings

Where the issue left a security decision open, the stricter option was taken.

- **`laravel/mcp` for the protocol, not for security.** v0.9 is pre-1.0 and
  official; it speaks Streamable HTTP, JSON-RPC and tool listing and calls, and
  that is all it is used for (pinned `~0.9.4`). Its OAuth helpers (registration
  endpoint, metadata, middleware) are not used: they assume one global server, an
  unbounded registration endpoint, `url('/')` as audience and the `web` guard. A
  thin layer over Passport replaces them (this ADR).
- **Audience.** Every client belongs to one operator (`oauth_clients.operator_id`).
  A token is accepted only on the MCP host of the operator that owns its client,
  and the token endpoint refuses another operator's client. Tokens are accepted
  only by the `mcp` guard: not on `/v1` (which accepts only its own hashed API
  tokens), not on any session or console route, and an API token is not a valid
  MCP token.
- **Redirect URIs.** `https`, or `http` on a loopback host only; no fragment, no
  userinfo, no wildcard, no custom scheme. Exact match (loopback IPs may vary
  the port, RFC 8252). Dynamic clients hold no privilege until a person
  consents.
- **Consent.** On the console host behind sign-in. Shows the client's name (untrusted
  text, reduced to plain single-line text), the host the browser returns to and
  that the client acts with the person's rights; every connection asks, a previous
  grant never skips it. The request is validated when shown and again from the
  stored parameters when decided; the stored request is single-use, bound to the
  person and expires. A person with no role gets no consent screen. The page
  cannot be framed.
- **Lifetimes.** Access tokens 30 minutes, refresh tokens 14 days, rotated at
  every use, authorization codes minutes and single-use. All configurable.
- **Storage.** Passport stores token ids and never the token (an access token is
  a signed JWT, a refresh token an encrypted payload the database row does not
  reveal). Revocation is a database flag read on every call, so it takes effect
  at once. Clients with no consent are pruned after 7 days (`mcp:prune`).
- **Limits.** Registration per address and hour; token and revoke endpoints per
  address and per client; the MCP endpoint per person and client; tool calls per
  person and client; failed token checks per address in the same bucket as the
  token API (#383). A cap on registrations waiting for approval.
- **Browser requests.** A request with an `Origin` header to the MCP endpoint is
  refused (no browser page is a legitimate client), and no CORS headers are sent.
- **Errors.** Tool errors carry a code, a short sentence and the Data
  validation messages. Never a stack trace, an exception message of unknown
  origin or HTML; unexpected failures are reported and answered with a fixed text.
- **Annotations.** `readOnlyHint` true for GET only; `destructiveHint` and
  `idempotentHint` are set per tool by its module, not guessed.
- **Merge and erasure.** The closed account's grants are revoked on a merge
  (never moved); erasure deletes the person's tokens, refresh tokens and codes;
  the export lists the connected applications, never a token.

## Consequences

- A new `/v1` endpoint needs a tool (or a stated exemption) the same day; the
  coverage test enforces it.
- An operator that wants MCP needs: an MCP host (DNS, certificate, ingress), the
  Passport key pair as a secret, and the switch. Until then nothing is reachable.
- Passport's tables live in Extensibility with ULID user and operator columns.
  The OAuth server is Konventix's code over a library; its security rests on the
  library for PKCE and grants and on Konventix for audience, consent and limits.
- Out of scope: a local stdio server, MCP prompts, resource subscriptions,
  sampling, and API tokens as an MCP login.
