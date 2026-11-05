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
  text, reduced to plain single-line text), the host the browser returns to (in
  punycode, `redirect_uri` is required) and that the client acts with the
  person's rights; every connection asks, a previous grant never skips it. The request is validated when shown and again from the
  stored parameters when decided; the stored request is single-use, bound to the
  person and expires. A person with no role gets no consent screen. The page
  cannot be framed.
- **Lifetimes.** Access tokens 30 minutes, refresh tokens 14 days (sliding),
  rotated at every use, authorization codes 5 minutes (never more than the
  library's ten) and single-use, and a grant 90 days in total from the
  consent, however often it was refreshed (see "Review round"). All
  configurable.
- **Storage.** Passport stores token ids and never the token (an access token is
  a signed JWT, a refresh token an encrypted payload the database row does not
  reveal). Revocation is a database flag read on every call, so it takes effect
  at once. Clients that never got a token are pruned after 24 hours
  (`mcp:prune`, hourly).
- **Limits.** Registration per address and hour and per operator and hour; the
  token and revoke endpoints per address, the token endpoint's FAILURES also
  per client and address; the MCP endpoint per person and client; tool calls per
  person and client; failed token checks per address in the same bucket as the
  token API (#383). A cap on registrations waiting for approval that makes room
  instead of refusing.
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

## Review round (an independent security review of the finished server, no critical or high findings)

Findings fixed before the release, each with a test that failed on the code as it was.
Where there was a choice, the stricter option was taken.

- **Consent names where it goes.** `redirect_uri` is required at authorize (the
  library would fall back to the client's single registered URI and the page
  showed an empty host). The host is shown in punycode, with the decoded name
  beside it when it differs. An internationalised host, a host or client name
  that mixes Latin, Cyrillic and Greek letters, and a redirect host this person
  has no earlier grant for are flagged on the page. There is no domain
  allowlist (see open points).
- **Fresh sign-in for operator-level people.** A person with an operator-level
  role (a client would act on the whole instance) must have confirmed their
  sign-in within 15 minutes: Fortify's `password.confirm`, or, for a person
  signed in through the console's single sign-on, a new sign-in at the identity
  provider (`prompt=login`; the callback records `auth.console_oidc_at`). A
  person with neither a password nor single sign-on is not locked out: a gate
  nobody can pass is not a stronger gate. Brand-level people are not asked.
- **Replay ends the grant.** A second redemption of an authorization code, or
  a rotated refresh token presented again, revokes every token, refresh token and
  open code of that person and client (`GrantReplay`, through
  `GrantRevoker::revokeForUserAndClient`), is counted and audited with its
  reason. The code and refresh-token rows are read `FOR UPDATE` inside one
  transaction around the grant, so two simultaneous redemptions run one after the
  other and the second is a replay. A client that races itself loses its grant
  and the person approves again; the alternative is two valid successors.
- **Absolute grant lifetime.** `grant_lifetime_days` (default 90): the start is
  stamped on every access token (`grant_started_at`) and inherited at each
  refresh, so refreshing never extends it and pruning old rows does not reset it.
- **`auth_code_minutes` is real** (default 5): the library hardcodes ten minutes
  into the code, so the shorter lifetime is stored on the row and enforced when
  the code is redeemed.
- **Token endpoint.** The client id is read from the body exactly as the library
  reads it, and HTTP Basic credentials are refused. The per-client allowance is
  replaced by a bucket on FAILED requests per client and address: a success never
  counts and no other address shares the bucket, so naming someone's client id
  cannot lock them out. No per-client bucket across addresses exists on purpose:
  any ceiling that all addresses share can be used to lock the client out; the
  per-address ceiling (`mcp-token`) bounds the rest, and a stolen code is
  useless without the PKCE verifier. A `resource` (RFC 8707) other than this
  server is `invalid_target`.
- **Registration cap.** Per-address and per-operator rates; an unused client
  lives 24 hours (it is not removed while its consent is open); when 500 unused
  clients exist the oldest are dropped to make room. The table stays bounded,
  registration keeps working for everyone, and a client dropped is older than an
  attacker limited to the operator rate could have filled the ceiling with in
  minutes. `extensibility_mcp_oauth_total{event="registration_cap_evicted"}` shows a
  ceiling under pressure.
- **Audit.** Consent approved or declined, token issued (client and grant type,
  never a token), client registered, and every call of a tool that returns
  personal data (`McpToolSpec::$personalData`: the `list_imported_*` tools) leave
  entries with the person and the client, not the data; "who connected which
  application, when" survives the pruning of token rows.
- **Annotations.** Every upsert and import is `destructive` (it may overwrite
  existing data): the FAQ, policy, venue and resource-type creations, all
  `import_*`, `grant_imported_consents` and `link_imported_account_social_identity`.
- **Switch and grants.** Switching MCP off does not revoke anything; the operator
  settings page says so and offers "Revoke all MCP connections" beside the
  switch (audited). A password change, a password reset and "log out other
  sessions" revoke the person's grants through Identity's contract event
  `UserCredentialsChanged` (ADR-0004).
- **RFC 9207.** The authorization response (code and error) carries `iss`, and
  the metadata advertises `authorization_response_iss_parameter_supported`.
- **Smaller.** The MCP host is checked against the cached host set before any
  query; arrays where strings belong in client metadata or in the authorization
  request are a 400; Telescope hides `refresh_token`, `code`, `code_verifier`,
  `token`. The certificate for `mcp_host` is issued while the switch is off on
  purpose: a disabled host only answers 403, and the switch then takes effect at
  once.

### Open points for the operator (product decisions, not taken)

- **Scope narrowing.** One scope, `mcp:use`, means everything the person may
  do. A per-connection narrowing (brands, modules, read-only) would need a
  consent design.
- **Read-only consent.** A connection that may read but never write.
- **A redirect allowlist.** Only known AI clients' redirect hosts (claude.ai,
  localhost, ...). Today every host is shown and flagged, never refused.
- **The data processing agreement with the AI provider.** What a person has an
  AI client read leaves the instance; the operator, not the software, decides
  with which provider and under which contract that is allowed.
- **Per-brand grants.** A grant today covers every brand where the person holds
  a role.

## Amendment 2026-11-05: each person is listed only the tools they may use (#667)

The list had grown from 51 tools to 66, and was to reach about 110 and 170, with
no filtering. Measured through the real server for an operator-level person: 912
bytes per tool, 60 KB for 66 tools, about 15,000 to 20,000 tokens (JSON at 4 to 3
characters per token), so 100 KB and 155 KB at 110 and 170 tools. A person with a
narrow role was listed 10 tools in 6 KB.

- **Filtering only shortens the list.** `tools/list` is answered by
  `ListVisibleTools` over `ToolVisibility`; a call is never filtered and keeps
  the endpoint's own authorization and its `forbidden` answer. `laravel/mcp`'s
  `shouldRegister()` was not used: it also runs on `tools/call`, where a hidden
  tool would answer "Tool not found" and every call would evaluate the filter
  for all tools.
- **Read per call, like the rights.** Roles are read at each list (the permission
  cache is dropped first, as `ResolveMcpScope` does), so a removed role is gone
  from the next list. A person with no role at all is listed nothing; every call of
  theirs is refused anyway.
- **Which brand.** An operator-level person is judged on their operator-scope roles
  and may name any brand of the operator. A brand-scoped person is listed a tool if
  any brand they can enter grants it, judged with that brand's own roles, because
  the brand arrives only in the call.
- **Module activation per brand.** A tool of a gateable module is hidden only when
  the module is off for every brand the person could name with that capability, the
  one case where the call's brand cannot change the answer. On for one brand
  is enough to list it. With no brand to ask about, the tool stays.
- **Capabilities are derived, not listed.** `ToolCapabilities` reads them off the
  endpoint's controller: the `AuthorizingAction`s it dispatches (else its `Query`s),
  each with its `capability()`; a person holding any one is listed the tool, since
  the call checks all of them. `McpToolSpec::$capabilities` is `null` (derive) by
  default; `[]` means "no capability needed" (`list_brands`, `whoami`), a list
  overrides. A tool whose controller hides its dispatches from the scan and says
  nothing fails `McpToolCoverageTest`, so the list never silently widens.
- **Grouping is not needed yet.** 155 KB at 170 tools is large for clients that load
  every definition, but the list stays one page under the 200 limit and most people
  are listed far fewer. Revisit when the measured size per operator-level person
  passes about 100 KB or the tool count approaches 200.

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
