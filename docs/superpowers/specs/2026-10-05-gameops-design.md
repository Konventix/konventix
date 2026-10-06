# GameOps: game servers from Spawnpoint, matches through TMT2 (#114, #115, #179)

Date: 2026-10-05. Status: approved design (operator decisions 2026-10-05, recorded in §3). Release: one minor release (0.20.0) after all five slices (§13) are green.
Issues: #179 (SPEC consolidation, closed by this design plus slice 1), #114 (server orchestration), #115 (CS2 match integration via TMT2), #33 (catalogue read model, second criterion), #303 (node placement, superseded by Spawnpoint).
Touches: GameOps (owner), Competition (discipline fields, catalogue picker, a widened `MatchScheduled`, the new `MatchCancelled`, consumers of GameOps events, connect details), Identity (one widened backfill event), Platform (nothing new; the dispatcher, metrics, nav), konventix-helm (one optional NetworkPolicy rule).
Decisions this rests on: ADR-0003 (activation), ADR-0004 (events are the only coupling), ADR-0009 (typed Data), ADR-0010 (brand scope), ADR-0012 amended (GameOps orchestration, D-GOP-01..04), ADR-0013 (capabilities), ADR-0014 (ULIDs), ADR-0015 amended 2026-09-30 (authorizing Actions, Queries, dispatcher), ADR-0028 (encrypted per-brand rows), ADR-0029 (operator console), ADR-0059 (metrics and alerts), ADR-0062 (the discipline is the source of contest defaults), ADR-0068 (i18n), ADR-0075 (tables), D-BATCH-7, D-CMP-11, D-CMP-12.

External contracts: Spawnpoint `api/openapi/spawnpoint.yaml` at tag `api-v0.2.2` (no schema change against 0.2.1, only server URLs) and `docs/konventix-integration.md` (repo `~/git/Spawnpoint/Spawnpoint`); TMT2 backend API 2.0.0 (OpenAPI copy in LanCore `docs/tmt2-backend.json`).

---

## 1. Goal

A brand with GameOps switched on runs a CS2 tournament without anyone at the desk touching a server. When a match's time comes near, GameOps leases a fresh CS2 server from Spawnpoint, creates the match in TMT2 with both rosters' Steam IDs, the map pool and a veto derived from the stage's best-of, and tells Competition the match is live with the address and password. Players see `connect host:port` on their "Next games" card. When TMT2 reports the end, the result lands in Competition, the bracket advances and the server goes back. When something breaks — no server, a player without Steam linked, a lease running out, TMT2 going quiet — the match lands on the desk with a reason, and the desk has buttons to retry, attach a hand-run server, or release.

Competition keeps working exactly as today for a brand without GameOps. GameOps adds nothing to the sporting truth; it reports what the handler saw.

## 2. Facts the design rests on

Verified 2026-10-05 on `develop` (f46a9286).

- **GameOps is scaffolding.** `app-modules/game-ops` has `SPEC.md`, `TODO.md`, a `GameOpsServiceProvider` with `moduleName() = 'game-ops'`, a comment-only `routes/web/game-ops.php` and empty directories. No contracts, migrations, tests or config.
- **`MatchScheduled`** (`competition/src/Events/MatchScheduled.php`) carries `matchId, competitionId, eventId, brandId, ?gameId, ?gameMode, round, scheduledAt, entrantIds, memberUserIds`. It is emitted after commit by `ScheduleMatch::announceWith()` only when every slot holds a side, re-emitted on reschedule, on the last slot filling, and on a void that re-opens a timed match. Consumers upsert on `match_id`. **`gameMode` is always null today**: no caller passes it and `Discipline` has no mode column.
- **`MatchFinished`** fires exactly once per match (D-CMP-12); a correction emits `MatchResultCorrected`.
- **No retraction exists.** `MatchCancelled` is proposed in the Competition SPEC only. Three paths retract an announced match silently: a redraw (`RegenerateBracket` / `ResetStage`), a correction emptying a slot of an announced unplayed match, and a void that re-announces (competition design §14, 2026-09-23).
- **Discipline** has `game_id` (nullable ULID, no FK), typed by hand in `admin/disciplines/Edit.vue` ("GameOps publishes no catalogue event yet"), plus `kind`, `avg_match_minutes`, `team_size`, `allow_draws`, `requires_linked_provider`. No `game_mode`, no maps.
- **Best-of** lives in each stage's typed `settings.best_of` (default 1, validated 1..99 in `StageData`).
- **Steam IDs.** Identity's `social_identities.provider_user_id` is the SteamID64. `SocialIdentityLinked(userId, provider, providerUserId)` carries it; `SocialIdentityAnnounced(userId, provider, linkedAt)` (the backfill event) deliberately does not, and its docblock says GameOps should widen it on purpose. Identity events carry no brand.
- **Reserved seams in Competition.** `MatchHistoryKind::SessionLive` / `SessionFailed` (unwritten), `DeskMatchData.sessionState` (nullable string, unwritten), `StartMatch::handle($match, ?$startedByUserId, ?$at)` earmarked for GameOps' `MatchSessionLive`, `labels.ts` already has "Server started".
- **Boundaries.** `tests/Unit/ArchitectureTest.php` lets a module import only its own classes, Platform, and other modules' `Events\*`. `competition/tests/GameOpsBoundaryTest.php` forbids any `use Konventix\GameOps\` in Competition.
- **Authorization.** ADR-0015 as amended: `AuthorizingAction` (+ `AuthorizesRows`), `Query`, `ActionDispatcher::dispatch/can/query`, `Actor::system(name)`; denials audited as `authorization.denied`. The token API's controllers are dispatcher-only (arch test "keeps /v1 controllers on the dispatcher"). Console controllers converted so far still call `Gate::authorize` beside the dispatcher.
- **Encrypted per-brand rows** (ADR-0028): `BrandMailSettings` (`encrypted:array`), `SettlementAccount` (provider discriminator + `encrypted:array credentials`); write-only secret forms (`MailSettingsAdminController`, "whether, never what").
- **Webhooks.** Only Commerce's PSP webhooks exist (`routes/api/commerce.php`, throttle + `RecordWebhookMetrics`). `api` routes resolve no brand from the host (`ResolveBrand` fronts only `web`), so in-cluster Service hostnames work. No dedupe table exists anywhere.
- **Queues.** `default`, `waiting-room`, `messaging`; adding one touches `config/horizon.php` (every environment arm), `ObservabilityServiceProvider::QUEUES`, `HorizonQueueCoverageTest` (supervisor timeout < `retry_after` 90) and `docs/helm-chart-requirements.md`.
- **Spawnpoint** (contract 0.2.2): leases `Pending → Allocating → Ready → Released | Expired`, `Allocating → Failed`; `POST /v1/leases` with required `Idempotency-Key` (lease id = `lease-` + 16 hex of SHA-256 of the key; same key + same body = 200 replay, different body = 422, while releasing = 409); `GET/DELETE /v1/leases/{id}`; `GET …/credentials` (only `Ready`, audited, `rconPassword` + `serverPassword`); `POST …/renew` (new total TTL, grow-only, capped by the template's `maxTTLSeconds`); `GET /v1/leases?label=k=v&phase=…`; `GET /v1/templates[/{name}]` (`defaultTTLSeconds`, `maxTTLSeconds`, `readyServers`, `activeBuild`). Auth: Authentik client credentials (`client_id` + service account `username` + app-password `password`, scopes `spawnpoint:leases spawnpoint:credentials`), token cached until shortly before expiry, one refresh on 401. Webhooks: one URL per Spawnpoint install, `X-Spawnpoint-Signature: sha256=<hex HMAC of raw body>`, `X-Spawnpoint-Event-Id`, at least once, only the current phase, no ordering. Base URLs (2026-10-05): the internal ingress, TLS, reachable from 10.0.0.0/8 only, `/v1/...` routed: production `https://spawnpoint-api.example.org`, development `https://spawnpoint-api-dev.example.org` (the in-cluster Service is no longer the way in). Staging reaches it like any other instance on 10/8.
- **TMT2** (API 2.0.0): `POST /api/matches` with `passthrough`, `mapPool`, `teamA/teamB {name, passthrough, playerSteamIds64}`, `electionSteps`, `gameServer {ip, port, rconPassword}`, `webhookUrl`, `webhookHeaders`, `matchEndAction`, `mode`; `GET/DELETE /api/matches/{id}`; webhooks carry `type` (`MATCH_END` with `wonMapsTeamA/B`, `winnerTeam`, `mapResults`; `MAP_END`, `ROUND_END`, …) and `matchPassthrough`. Bearer token auth. TMT2 cannot sign webhooks; it can send headers we choose. Its log address is configured cluster-wide (`http://tmt2.cs2.svc.cluster.local:8080`).
- **Spawnpoint guide §4.6 (TMT2 handling)**: always pass `gameServer` explicitly (never TMT2's own server pool); `matchEndAction: NONE` (`QUIT_SERVER` looks like a crash to Agones and fails the lease with `GameServerLost`); leave `tmtLogAddress` unset; TMT2 `MATCH_END` **and `MATCH_STOP`** release the lease; `lease.expired` **or `lease.failed`** while a TMT2 match runs means the server is gone: stop the TMT2 match, then let Competition decide; release the lease on every exit path. TMT2 is at `http://tmt2.cs2.svc.cluster.local:8080` in-cluster and `https://tmt.example.org` on the internal ingress; Konventix needs its own TMT2 admin token.
- **LanCore's TMT2 integration** (`app/Domain/Orchestration`) is the reference and the warning: its webhook route authenticated nothing (the job ULID was the "secret"), its handler matched on a `metadata['engine']` column that did not exist, and its state machine was never enforced.


> **Note 2026-10-05 (final review M5):** the Spawnpoint guide was updated the same day with a namespace split. TMT2 runs in its own namespace: production `tmt2` (`http://tmt2.tmt2.svc.cluster.local:8080`, ingress `https://tmt.example.org`), development `tmt2-dev` (`http://tmt2.tmt2-dev.svc.cluster.local:8080`, ingress `https://tmt-dev.example.org`). Spawnpoint runs in its release namespace `spawnpoint` / `spawnpoint-dev` (base URLs unchanged); only the game servers are in `cs2` / `cs2-dev`. Wherever this design says TMT2 is in `cs2`, or that the webhook senders are `cs2`/`cs2-dev`, read the namespaces above: the senders listed in `networkPolicy.extraIngress` are Spawnpoint's release namespace(s) and TMT2's.

## 3. Decisions at a glance

Decision IDs continue ADR-0012's series. ADR-0012 gets an amendment block listing them.

| ID | Decision | Section |
|---|---|---|
| D-GOP-05 | **Spawnpoint is the server provider**, plus a desk action that attaches a hand-run server. GameOps keeps no server pools, no reuse mode and no node placement; Spawnpoint owns pooling, builds and storage. Supersedes the 2026-09-22 `StaticPoolProvider`/Pelican-first ruling, the pool parts of D-GOP-01 and #303. | §4, §6 |
| D-GOP-06 | **Contracts**: `ServerProvider` (`acquire`, `status`, `credentials`, `release`) with an optional `RenewsLeases`; `MatchHandler` (`configure`, `state`, `abort`, `parseWebhook`). Dropped: `start` (TMT2 starts on create), `getResult` (the webhook carries it), the `reset` hook (no reuse), `DeploymentStrategyResolver` (always 1:1). The handler is chosen by the typed `Game.engine`. | §5 |
| D-GOP-07 | **Connections are encrypted per-brand rows** (D-BATCH-7, ADR-0028), one per brand and kind (`spawnpoint`, `tmt2`). Spawnpoint's single webhook URL is verified against every configured brand secret; the matching brand must equal the lease's `konventix.brand-id` label. | §4, §8 |
| D-GOP-08 | **Sporting configuration stays in Competition.** The discipline gains `game_mode` and `map_pool`; `best_of` stays on the stage. `MatchScheduled` gains `bestOf`, `mapPool` and `entrantNames` (additive scalars). GameOps only translates them into TMT2 election steps. | §6.4, §9 |
| D-GOP-09 | **Lead-time acquisition**: a scheduler tick acquires a server `lead_minutes` (per mode, default 10) before `scheduled_at`; the desk can start one at once. | §6.2 |
| D-GOP-10 | **Event contract**: `GameCatalogued`/`GameRetired`, `MatchSessionLive` (with `serverPassword` and `tvPort`), `MatchSessionFailed` (with a reason; folds in the SPEC's `DeploymentProvisioningFailed`), `SessionUnhealthy`/`SessionRecovered`, `MatchSessionResultReported` (renamed: Competition already owns a `MatchResultReported`), `DeploymentDestroyed` (without `returned_to_pool`). | §5.3 |
| D-GOP-11 | **`MatchCancelled` is a Competition contract event** emitted for redraws, emptied slots, voids that re-announce (cancel first, then announce) and a cancelled competition. Competition records `announced_at` so it retracts only what it announced. | §9.3 |
| D-GOP-12 | **Results**: TMT2's `MATCH_END` becomes `MatchSessionResultReported`; the lease is released at once. Competition records it as a handler result (D-CMP-11) only if the match is `scheduled` or `live`; otherwise it writes a history note for the desk. | §6.5, §9.4 |
| D-GOP-13 | **Failure handling**: two allocation retries (30 s, 2 min), then `MatchSessionFailed(provisioning_failed)` to the desk (D-GOP-02). Missing Steam accounts fail the session (`missing_game_accounts`) with a "configure anyway" action. A lease expiring or failing mid-match (`lease_expired`, `server_lost`) first stops the TMT2 match, then fails the session; a desk retry starts a fresh server and TMT2 match. A match stopped in TMT2 (`MATCH_STOP`) releases the lease and fails the session (`handler_lost`). Liveness: no handler sign for 10 min emits `SessionUnhealthy`, the next sign `SessionRecovered`; never an automatic teardown after `live` (D-GOP-03). | §6 |
| D-GOP-14 | **Webhook authentication**: Spawnpoint by HMAC over the raw body plus a dedupe table on the event id; TMT2 by a random per-session token sent back in a header we set, stored hashed, dead once the session is terminal. A ULID in the URL authenticates nothing. | §8 |
| D-GOP-15 | **ADR-0015 throughout GameOps**: every write is an `AuthorizingAction` dispatched through `ActionDispatcher`, every console read a `Query`, affordances from `$dispatcher->can()`. No `Gate::authorize` in GameOps controllers. Non-HTTP entry points dispatch as named system actors. An arch test enforces it. | §10 |
| D-GOP-16 | **Connection details** (host, port, server password) are shown to the match's roster members on "Next games" and the match page, and to the desk. A public CSTV link is a follow-up. | §9.5 |
| D-GOP-17 | **Idempotency key** `konventix-<sessionId>-<attempt>`; labels `konventix.match-id`, `konventix.session-id`, `konventix.brand-id`. A per-attempt key keeps retries after a release clear of `409 lease-releasing`. | §6.2 |

## 4. Domain model

All tables ULID-keyed (ADR-0014). Brand-owned models use `BelongsToBrand`. Cross-module references are plain `ulid` columns without a foreign key.

### 4.1 Catalogue

**`game_ops_games`**: `id, brand_id, name, slug (unique per brand), icon_media_id (nullable ULID), engine (string enum GameEngine: cs2), is_active, timestamps`.

**`game_ops_game_modes`**: `id, brand_id, game_id (FK, cascade), key (unique per game; the string Competition stores as game_mode), name, team_size (suggestion), spawnpoint_template (RFC 1123 name), ttl_seconds (default 7200), lead_minutes (default 10), sort_order, timestamps`.

`GameEngine` resolves the handler: `cs2 → Tmt2MatchHandler`. A new engine is a new enum case and a new driver.

### 4.2 Connections

**`game_ops_connections`**: `id, brand_id, kind (spawnpoint | tmt2; unique per brand), base_url, secrets (text, encrypted:array), last_tested_at, last_test_outcome, timestamps`.

| Kind | `secrets` keys |
|---|---|
| `spawnpoint` | `token_url`, `client_id`, `username`, `password` (app password), `webhook_hmac` (optional: an instance that is not Spawnpoint's webhook target runs on reconcile alone, §8.4) |
| `tmt2` | `token`, `webhook_base_url` (the in-cluster Konventix URL TMT2 posts to) |

The console never returns a secret; it returns whether each one is set. A blank field on save keeps the stored value (the `UpdateBrandMailSettings` rule).

### 4.3 Player game accounts

**`game_ops_player_accounts`**: `id, user_id, provider (steam), provider_user_id, linked_at`; unique `(user_id, provider)` and `(provider, provider_user_id)`. Not brand-scoped (accounts are operator-wide, ADR-0016). Projected, ungated (Identity events carry no brand), idempotent and replayable from:

- `SocialIdentityLinked` → upsert.
- `SocialIdentityUnlinked` → delete.
- `SocialIdentityAnnounced` → upsert; the event is **widened** with `providerUserId` (nullable for compatibility), and `identity:announce-social-identities` fills it.
- `AccountsMerged` → move the merged user's rows to the survivor unless the survivor already has that provider.
- `UserAnonymized` → delete. The GDPR exporter lists the user's rows.

### 4.4 Match sessions

**`game_ops_match_sessions`**: one per Competition match.

`id, brand_id, competition_match_id (ulid, unique), competition_id, event_id, game_id (FK), game_mode_id (FK), state, scheduled_at, best_of, map_pool (json), sides (json: [{entrant_id, name, member_user_ids}] in slot order), attempt (int), handler_match_id (nullable), webhook_token_hash (nullable), failure_reason (nullable enum), failure_detail (nullable, operator-facing, never secrets), allow_missing_accounts (bool), last_handler_seen_at, unhealthy_since, live_at, ended_at, result (nullable json), timestamps`.

States (`MatchSessionState`, transitions enforced by one `TransitionSession` guard; an illegal transition throws):

```
waiting ──▶ provisioning ──▶ configuring ──▶ live ──▶ ended
   │             │                 │            │
   │             ▼                 ▼            ▼
   │          failed ◀─────────────┴────────────┘   (desk: retry ⇒ provisioning)
   ▼
cancelled  (from every non-terminal state)
```

- `ended` and `cancelled` are terminal. A new `MatchScheduled` for a terminal session reopens it to `waiting` with `attempt + 1`, a cleared result and a new token (the void-and-replay path, §9.3).
- `failed` is not terminal: the desk retries, attaches a manual server, configures anyway, or abandons (→ `cancelled`).
- Health is a flag (`unhealthy_since`), not a state: an unhealthy session is still `live`.

### 4.5 Deployments

**`game_ops_deployments`**: one per server a session used.

`id, brand_id, match_session_id (FK), provider (spawnpoint | manual), attempt, lease_id (nullable), state, host, port, tv_port, manual_secrets (nullable, encrypted:array: rcon_password, server_password; wiped on release), allocated_at, expires_at, released_at, failure_detail, timestamps`.

```
requested ──▶ allocating ──▶ ready ──▶ in_use ──▶ releasing ──▶ released
                  │                       │
                  ▼                       ▼
                failed                 expired
```

`failed` is reached from `allocating` (no server in time) and from `ready`/`in_use` (the server was lost, Spawnpoint `lease.failed` with `GameServerLost`).

Spawnpoint credentials are never stored; they are fetched when configuring and handed straight to TMT2.

**Reclaim rule (#179).** A deployment is released automatically while its session was never `live`. After `live` it is released only on `MATCH_END`, `MatchFinished`, `MatchCancelled`, or a confirmed desk action.

### 4.6 Webhook receipts

**`game_ops_webhook_receipts`**: `id, source (spawnpoint), event_id, received_at`; unique `(source, event_id)`. Pruned after 7 days by the reconcile command.

## 5. Contracts

### 5.1 Provider

```php
interface ServerProvider
{
    /** Idempotent per request key; returns the lease in its current phase. */
    public function acquire(GameOpsConnection $connection, LeaseRequestData $request): LeaseData;

    /** Null when the lease no longer exists (404) — treated as released. */
    public function status(GameOpsConnection $connection, string $leaseId): ?LeaseData;

    /** Only for a Ready lease. Never logged, persisted or put in a job payload. */
    public function credentials(GameOpsConnection $connection, string $leaseId): ServerCredentials;

    /** 202, 204 and 404 all mean done. */
    public function release(GameOpsConnection $connection, string $leaseId): void;

    /** @return list<LeaseData> every lease carrying the label, all phases */
    public function leasesLabelled(GameOpsConnection $connection, string $key, string $value): array;
}

interface RenewsLeases
{
    /** $totalTtlSeconds is the new total, grow-only. */
    public function renew(GameOpsConnection $connection, string $leaseId, int $totalTtlSeconds): LeaseData;
}
```

Drivers: `Spawnpoint\SpawnpointDriver` (implements both), `Testing\FakeServerProvider`. Errors map to typed exceptions: `ProviderUnavailable` (timeout, 5xx, 503 with `Retry-After`; retryable), `ProviderMisconfigured` (401 after one refresh, 403, 422 `unknown-template`; not retryable), `ProviderRejected` (other 4xx problem types; a bug, not retryable). Messages carry the problem `type` and `title`, never a body or a secret.

`ServerCredentials` is a final class with private properties and a `__debugInfo()`/`__serialize()` that refuse to expose the values, so a stray `dump()` or serialization cannot leak them.

### 5.2 Handler

```php
interface MatchHandler
{
    /** Creates and starts the match; returns the handler's match id. */
    public function configure(GameOpsConnection $connection, MatchSpec $spec, ServerEndpoint $server, ServerCredentials $credentials, WebhookTarget $webhook): string;

    /** A cheap liveness probe; a successful answer counts as a handler sign. */
    public function state(GameOpsConnection $connection, string $handlerMatchId): HandlerState;

    /** Stops the match; unknown ids are success. */
    public function abort(GameOpsConnection $connection, string $handlerMatchId): void;

    /** Normalises one webhook body; null for event types GameOps does not use. */
    public function parseWebhook(array $payload): ?HandlerReport;
}
```

`MatchSpec` carries the session id, sides (entrant ULID, name, Steam IDs), `best_of` and map pool. `HandlerReport` is `kind (progress | map_end | match_end | stopped)`, `scores (entrant ULID ⇒ maps won)`, `winnerEntrantId`, `maps [{name, scores}]`, `occurredAt`. Sides are identified by the team `passthrough` (the entrant ULID), never by position, so swapped sides cannot misreport.

Drivers: `Tmt2\Tmt2MatchHandler`, `Testing\FakeMatchHandler`. `MatchHandlerResolver` maps `GameEngine` to a driver.

### 5.3 Events GameOps emits

All in `Konventix\GameOps\Events`, `final readonly`, ULIDs and scalars, dispatched after commit.

| Event | Emitted when | Payload |
|---|---|---|
| `GameCatalogued` | A game or one of its modes is created or changed; also by `game-ops:announce-catalogue` (backfill) | `gameId, brandId, name, slug, ?iconMediaId, engine, modes: list<{key, name, teamSize}>` |
| `GameRetired` | A game is deactivated or deleted | `gameId, brandId` |
| `MatchSessionLive` | TMT2 accepted the match on a ready server | `matchSessionId, competitionMatchId, brandId, deploymentId, connectHost, connectPort, ?tvPort, ?serverPassword, startedAt` |
| `MatchSessionFailed` | The session entered `failed` | `matchSessionId, competitionMatchId, brandId, reason (provisioning_failed, configure_failed, missing_game_accounts, lease_expired, server_lost, handler_lost), failedAt` |
| `SessionUnhealthy` | No handler sign past the threshold while `live` | `matchSessionId, competitionMatchId, brandId, lastSeenAt, detectedAt` |
| `SessionRecovered` | The next handler sign after `SessionUnhealthy` (a failed session that goes live again announces itself with `MatchSessionLive`) | `matchSessionId, competitionMatchId, brandId, recoveredAt` |
| `MatchSessionResultReported` | TMT2 reported `MATCH_END` for a `live` session | `matchSessionId, competitionMatchId, brandId, scores: array<entrantId, int>, ?winnerEntrantId, maps: list<{name, scores}>, reportedAt` |
| `DeploymentDestroyed` | A deployment reached `released` or `expired` | `deploymentId, competitionMatchId, brandId, destroyedAt` |

`MatchSessionResultReported` is a report: Competition decides what becomes the result (ADR-0012).

### 5.4 Events GameOps consumes

| Event | Owner | Gate | Effect |
|---|---|---|---|
| `MatchScheduled` (widened, §9.2) | Competition | `game-ops` for the event's brand | Upsert the session (§6.1) |
| `MatchFinished` | Competition | same | End the session; abort the handler and release if still running |
| `MatchCancelled` (new, §9.3) | Competition | same | Cancel the session; abort and release |
| `SocialIdentityLinked/Unlinked/Announced`, `AccountsMerged` | Identity | ungated (no brand) | `game_ops_player_accounts` (§4.3) |
| `UserAnonymized` | Compliance | ungated | Delete the user's player accounts |

`MatchResultCorrected` is deliberately not consumed: a correction changes the sporting record, not a server.

## 6. Flows

Every write below is an `AuthorizingAction` (§10). Jobs run on the `game-ops` queue, carry only ULIDs, are unique per session (`ShouldBeUnique` + `uniqueId = session id`) and take a `WithoutOverlapping` lock on the session id. External calls never run inside a database transaction or under a row lock (`.ai/rules/app-modules-src.md`): an Action reads and transitions, the job calls out, a second Action records the answer.

### 6.1 Announce

`MatchScheduled` → `UpsertMatchSession` (system actor `game-ops:match-scheduled`):

- Ignored when `gameId` or `gameMode` is null, or the game or mode is unknown or inactive for the brand. Unknown game or mode writes a warning log with the match id (the desk sees no session, which is the "no automation" state).
- No session yet → create in `waiting`.
- `waiting` → update `scheduled_at`, `sides`, `best_of`, `map_pool`.
- `provisioning`, `configuring`, `live`, `failed` with changed sides → the sides are updated on the record; a running TMT2 match is not touched (a side change on a running match is a desk matter; Competition retracts with `MatchCancelled` when it removes a side, §9.3).
- Terminal → reopen (§4.4).
- A mode with an empty map pool or `map_pool` shorter than `best_of` fails the session at once (`configure_failed`, detail names the problem), so the desk sees it before the lead time, not at match time.

### 6.2 Acquire

The **lead tick** (`game-ops:tick`, every minute, `withoutOverlapping(10)`) finds `waiting` sessions with `scheduled_at − mode.lead_minutes ≤ now`, per brand with the module active, and dispatches `AcquireServer` as `game-ops:lead-tick`. The desk's **Start server now** dispatches the same Action as the operator.

`AcquireServer`:

1. Transition `waiting|failed → provisioning`; create `Deployment(provider: spawnpoint, attempt: session.attempt, state: requested)`; queue `RequestLease`.
2. `RequestLease` job: `POST /v1/leases` with `Idempotency-Key: konventix-<sessionId>-<attempt>`, body `{template, ttlSeconds, labels: {konventix.match-id, konventix.session-id, konventix.brand-id}}` built deterministically from the session (no timestamps). `ttlSeconds` is the mode's, clamped to the template's `maxTTLSeconds` (template cached 10 min).
3. `202`/`200` → `RecordLeaseRequested` stores `lease_id`, deployment `allocating`. If the replay already says `Ready`, go straight to §6.3.
4. `ProviderUnavailable` → the job retries with the identical request (3 tries, backoff 5 s, 20 s, 60 s); exhausted → step 6.
5. `ProviderMisconfigured` / `ProviderRejected` → `FailSession(provisioning_failed, detail: problem type)` at once.
6. Failed allocation (`lease.failed`, or retries exhausted): `ReleaseDeployment` (waits for 204/404 via the job), then while `attempt` retries remain (2, after 30 s and 2 min) `attempt + 1` and back to step 1; otherwise `FailSession(provisioning_failed)` → `MatchSessionFailed`.

### 6.3 Configure and go live

Triggered by `lease.ready` (§8.1), the reconcile tick seeing `Ready`, or the replay above. `ConfigureMatch` job:

1. `GET` lease (endpoint, `expiresAt`); `GET` credentials.
2. Resolve Steam IDs for every roster member from `game_ops_player_accounts`. Members without one → `FailSession(missing_game_accounts, detail: count per side, no names)` unless `allow_missing_accounts` (desk: **Configure anyway**), in which case those players are left out of `playerSteamIds64`.
3. Generate the webhook token (40 random bytes, base64url), store its SHA-256.
4. `configure()` on TMT2 (§7.2). Success → `MarkSessionLive` (session `live`, deployment `in_use`, `live_at`, `last_handler_seen_at`) → `MatchSessionLive` with host, port, tvPort and the server password (empty string → null).
5. TMT2 unavailable → job retries (3 tries, 5 s / 20 s / 60 s); exhausted or a 4xx → `FailSession(configure_failed)`. The lease stays held while the session is `failed` and never went live, until the desk acts or the reclaim timeout (`game-ops.reclaim_after_minutes`, default 30) releases it (§4.5 rule: never live ⇒ automatic release allowed).

The credentials exist only in the job's memory between step 1 and step 4.

A manual server skips steps 1 and the lease: **Attach manual server** (host, port, RCON password, optional server password) creates `Deployment(provider: manual, state: ready)` with `manual_secrets`, releases any Spawnpoint deployment of the session, and queues `ConfigureMatch`.

### 6.4 TMT2 match shape and veto

`Tmt2MatchHandler::configure()` sends:

- `passthrough`: the session id; `teamA`/`teamB`: slot order, `name` from `entrantNames`, `passthrough` = entrant ULID, `playerSteamIds64`.
- `mapPool`: the discipline's pool as given (TMT2's `name/label` form passes through untouched).
- `electionSteps` from `best_of` (`b`) and pool size (`n ≥ b`), teams alternating, `TEAM_A` (slot 1) first:
  1. Ban, ban (A, B) while more than `b + 1` maps would remain after them; skip when `n − b < 2`.
  2. `b − 1` picks alternating A, B, each with the side picked by the other team.
  3. Further bans alternating until one map remains (`n − b − 2` bans if step 1 ran).
  4. The decider: `{map: {mode: RANDOM_PICK}, side: {mode: KNIFE}}` (one map left, so the random pick is deterministic).
  - BO1 with 7 maps: six bans A, B, A, B, A, B, then the decider. BO3: ban A, ban B, pick A, pick B, ban A, ban B, decider. BO5: ban A, ban B, pick A, pick B, pick A, pick B, decider.
- `gameServer`: `{ip: host, port, rconPassword}`.
- `webhookUrl`: `<webhook_base_url>/api/game-ops/webhooks/tmt2/<sessionId>`; `webhookHeaders`: `{X-Konventix-Session-Token: <token>}`.
- `mode: SINGLE`, `canClinch: true`, `matchEndAction: NONE` (the lease goes back anyway). No `tmtLogAddress` (cluster-wide).

The step builder is a pure class with a table-driven test for `b ∈ {1, 3, 5}` and `n ∈ {b … 9}`.

### 6.5 Running, ending

- Every TMT2 webhook for a `live` session stamps `last_handler_seen_at` and clears `unhealthy_since` (→ `SessionRecovered` if it was set).
- `MATCH_END` → `RecordHandlerReport` stores `result`, session `ended`, emits `MatchSessionResultReported`, queues `ReleaseDeployment`.
- `MAP_END` → stored on the session's result log (the console shows it); no event.
- `MATCH_STOP` (stopped or aborted in TMT2) → `FailSession(handler_lost, "stopped in TMT2")` and release the lease: a stop in TMT2 is a person's decision and counts as the confirmation the reclaim rule asks for.
- A report for a session that is not `live` is kept on the session (`late_reports` inside `result`) and changes nothing else.
- `MatchFinished` for a non-terminal session (the desk recorded by hand) → `EndSession`: `abort()` on TMT2, release, `ended`.
- `MatchCancelled` → `CancelSession`: `abort()`, release, `cancelled`.

### 6.6 Reconcile, liveness, renewal

`game-ops:reconcile` (every minute, `withoutOverlapping(10)`, per brand with the module active and a Spawnpoint connection, as `game-ops:reconcile`):

- **Liveness.** For each `live` session: `state()` on TMT2; success stamps `last_handler_seen_at`. `now − last_handler_seen_at > game-ops.unhealthy_after_minutes` (default 10) and not yet flagged → `SessionUnhealthy`. TMT2 answering `404` for the session's match on two consecutive ticks (it lost the match, e.g. a TMT2 restart) → `FailSession(handler_lost)`; the lease is kept and the desk retries. Never a teardown.
- **Lease status.** For each deployment in `allocating`, `ready` or `in_use`: `status()`. Phase changes are fed to the same handler as webhooks (§8.1), so a lost webhook costs at most a minute.
- **Renewal.** `in_use` with `expires_at − now < 30 min` → renew to `(now − allocated_at) + mode.ttl_seconds`, capped at the template max. At the cap the console shows "server time ends at HH:MM" on the session.
- **Reclaim.** A session `failed` and never live for longer than `reclaim_after_minutes` → release its deployment.

Every 5 minutes the same command runs the **resync** (guide §7): `leasesLabelled('konventix.brand-id', <brand>)`; a `Ready` lease whose session is terminal or unknown → `release`; a deployment expecting a lease that is missing, `Expired` or `Failed` → handled as that webhook. Old webhook receipts are pruned here.

`lease.expired` (or `lease.failed`, the server lost) while `ready`/`in_use` → deployment `expired`/`failed`, `DeploymentDestroyed`, then a job stops the TMT2 match (`abort()`) and `FailSession(lease_expired | server_lost)`. The desk's retry acquires a fresh server and creates a fresh TMT2 match (restoring round backups is out of scope).

## 7. Drivers

### 7.1 SpawnpointDriver

- Built on Laravel's `Http` client: `baseUrl`, `timeout(10)`, `connectTimeout(3)`, `acceptJson()`, bearer token.
- **Token.** `SpawnpointToken` posts `grant_type=client_credentials&client_id&username&password&scope=spawnpoint:leases spawnpoint:credentials` to the connection's token URL, caches the access token under `game-ops:spawnpoint-token:<connectionId>:<secrets-hash>` until `expires_in − 60 s`, guarded by a `Cache::lock` against stampedes. A `401` drops the cache entry and retries once; a second `401` is `ProviderMisconfigured`. Changing the secrets changes the key.
- Problem responses (`application/problem+json`) are parsed by `type`; the exception message carries `type`, `title`, status. `503` honours `Retry-After` for the job's release delay.
- No request or response body ever reaches a log or exception.

### 7.2 Tmt2MatchHandler

- `Http` with the connection's bearer token, `timeout(10)`.
- `configure` → `POST /api/matches`, returns `id`. `state` → `GET /api/matches/{id}` (a 404 while `live` counts as no sign). `abort` → `DELETE /api/matches/{id}` (404 = success).
- `parseWebhook`: `MATCH_END` → `match_end` with `wonMapsTeamA/B` mapped through the team passthroughs; `MAP_END` → `map_end`; `MATCH_STOP` → `stopped`; `ROUND_END`, `MAP_START`, `KNIFE_END`, election events → `progress`; anything else → null.
- Test connection: `GET /api/matches` with the token (a 401 is "token wrong", a connection error "unreachable").

## 8. Webhooks and security

Both receivers live in `game-ops/routes/api/game-ops.php` (the `api` group: no session, no CSRF, no brand from the host), behind a GameOps throttle (`RateLimiter::for('game-ops-webhooks')`, 300/min per source and IP) and a metrics middleware. They answer within milliseconds and queue the work.

### 8.1 Spawnpoint: `POST /api/game-ops/webhooks/spawnpoint`

1. Read the raw body and `X-Spawnpoint-Signature`. For each brand connection of kind `spawnpoint` with a `webhook_hmac`, compare `'sha256='.hash_hmac('sha256', $raw, $secret)` with `hash_equals`. No match → `401`, warning log (event id prefix only), counter `reason=signature`.
2. Parse; `lease` must name a deployment of the matching brand (`labels.konventix.brand-id` equal to it). Otherwise → `401` (`reason=brand`). An unknown lease that is not ours → `200`, ignored.
3. Insert into `game_ops_webhook_receipts`; a duplicate → `200`, nothing else.
4. Queue `HandleLeaseChanged(deploymentId)` and answer `200`. The job `GET`s the lease and acts on the phase it finds (events are "this lease changed", guide §6). `build.*` events → `200`, ignored.

The URL to give the Spawnpoint side is either the public brand host (`https://<brand host>/api/game-ops/webhooks/spawnpoint`) or the in-cluster Service (`http://<release>-web.<namespace>.svc.cluster.local:8000/api/game-ops/webhooks/spawnpoint`); the route answers on any host.

### 8.2 TMT2: `POST /api/game-ops/webhooks/tmt2/{session}`

1. Find the session (`withoutBrandScope`); none, or no token hash → `404`.
2. Compare `hash('sha256', X-Konventix-Session-Token)` with the stored hash using `hash_equals`; mismatch → `401`.
3. Session terminal → `410` (TMT2 stops caring; replay of an old token gets nothing).
4. `matchPassthrough` must equal the session id; else `422`.
5. Queue `HandleHandlerWebhook(sessionId, payload)` with the parsed `HandlerReport` only (no raw body in the job), answer `200`. Transitions are idempotent, so a replayed `MATCH_END` changes nothing.

### 8.3 Secrets

- RCON and server passwords: never logged, never in exceptions, never in job payloads, never in the session's JSON columns. The server password reaches players only through `MatchSessionLive` (operator ruling 2026-09-22) and Competition's projection.
- Connection secrets: `encrypted:array`, write-only in the console, field names (`password`, `webhookHmac`, `token`, `rconPassword`, `serverPassword`) added to `dontFlash` in `bootstrap/app.php`.
- The webhook token is stored as a hash only and dies with the session.

### 8.4 Reachability

- **Konventix → Spawnpoint**: the connection's `base_url` is the internal ingress (`https://spawnpoint-api.example.org`, dev `https://spawnpoint-api-dev.example.org`). Plain `http` is accepted only for `*.svc.cluster.local` hosts and `localhost` (the Prism mock); anything else must be `https`.
- **Spawnpoint → Konventix**: Spawnpoint posts every event to one URL. Exactly one Konventix instance (production, or dev while it is the target) receives webhooks; every other instance (staging, a second dev) leaves `webhook_hmac` empty and learns lease phases from the one-minute reconcile (§6.6). The cost is up to a minute of extra latency per phase change, nothing else.
- **TMT2 → Konventix**: `webhook_base_url` on the TMT2 connection is the URL TMT2 can reach: the public brand host or the in-cluster Service.

> **Note 2026-10-05 (final review M5):** in-cluster, the senders are Spawnpoint in `spawnpoint` / `spawnpoint-dev` and TMT2 in `tmt2` / `tmt2-dev` (§2 note), not `cs2`. The in-cluster URLs are `http://<release>-web.<namespace>.svc.cluster.local:8000/api/game-ops/webhooks/spawnpoint` and `.../api/game-ops/webhooks/tmt2/<session>`.

## 9. Competition changes

### 9.1 Catalogue picker and discipline

- **`competition_game_catalogue`**: `id (ULID pk), game_id (unique), brand_id, name, slug, icon_media_id, engine, modes (json [{key, name, teamSize}]), retired_at`. Projected ungated, like every other Competition projection (a read model must be complete when the module is switched on later), from `GameCatalogued` / `GameRetired`. Idempotent; `game-ops:announce-catalogue` backfills.
- **Disciplines** gain `game_mode` (string 64, nullable) and `map_pool` (json list of strings, nullable).
- **Editor.** The hand-typed game id becomes a game picker over the brand's catalogue (empty state for a brand without GameOps), a mode picker for the chosen game (picking prefills `team_size` as a suggestion, ADR-0062), and a map-pool tag list (one map per entry, `name` or `id/label`). Validation: `game_mode` must be a mode of `game_id`; `map_pool` required when `game_mode` is set; entries match `^[A-Za-z0-9_./-]{1,64}$`. A retired game shows as "retired" and keeps its value.

### 9.2 `MatchScheduled` widened

Additive, defaulted constructor parameters, so existing producers and tests keep working:

- `bestOf: int = 1` — the match's stage `settings.best_of`.
- `mapPool: list<string> = []` — the discipline's pool (empty unless the discipline is a video game with a mode).
- `entrantNames: array<string, string> = []` — entrant ULID ⇒ display name (team or player), same order as `entrantIds`.

`gameMode` now comes from `discipline.game_mode`; the unused `$gameMode` parameter of `ScheduleMatch::announce()` is removed. `competition_matches.announced_at` (nullable `timestampTz`) is set whenever the event is emitted.

### 9.3 `MatchCancelled`

`final readonly class MatchCancelled(matchId, competitionId, brandId, reason, cancelledAt)`, `reason ∈ redrawn, side_removed, voided, cancelled`, emitted after commit and **only for a match with `announced_at` set** (then `announced_at` is cleared):

| Path | Emission |
|---|---|
| `RegenerateBracket` / `ResetStage` deletes announced matches | one `MatchCancelled(redrawn)` per announced match, before the delete commits |
| A correction empties a slot of an announced, unplayed match | `MatchCancelled(side_removed)` |
| A void re-opens a timed match that will be re-announced | `MatchCancelled(voided)` first, then the new `MatchScheduled` in the same commit order |
| A competition is cancelled (`CancelCompetition`; nothing moves a single match to `MatchState::Cancelled` today) | `MatchCancelled(cancelled)` for every announced match still `scheduled` or `live` |

The Competition SPEC's "proposed" row becomes the contract; `MatchRescheduled` stays unbuilt (a re-emitted `MatchScheduled` is the reschedule).

### 9.4 Consumers of GameOps events

New listeners in Competition, gated on `competition` for the event's brand, idempotent, dispatching as `Actor::system('competition:game-ops')` where they write through an Action:

| Event | Competition does |
|---|---|
| `MatchSessionLive` | Upserts `competition_match_servers` (`match_id pk, brand_id, connect_host, connect_port, tv_port, server_password (encrypted), session_state 'live', live_at`); writes `session_live` history; calls `StartMatch` with `at: startedAt` unless the match is already `live` (a hand start stays). |
| `MatchSessionResultReported` | Match `scheduled` or `live` → `RecordMatchResult` as a handler result (D-CMP-11, no desk gate; scores are maps won, keyed by entrant). Otherwise → a `session_failed`-kind history note "result reported for a match that was not running" for the desk. |
| `MatchSessionFailed` | `session_state` = reason; `session_failed` history row. |
| `SessionUnhealthy` / `SessionRecovered` | `session_state` = `unhealthy` / `live`. |
| `DeploymentDestroyed` | Clears host, port, password; keeps `session_state`. |

`DeskMatchData.sessionState` reads `competition_match_servers.session_state`; the board's badge and "blocked" count use it (board design §8.4).

Whether `StartMatch` and `RecordMatchResult` become `AuthorizingAction`s now is decided by the size of the conversion cascade at implementation time: converting an Action converts all its callers (ADR-0015 amendment). If the cascade stays inside the desk controllers and these listeners, convert; otherwise the listeners call them as today and the conversion is a follow-up issue.

### 9.5 Connection details for players

`NextGameData` and the match page's data gain `?connectHost, ?connectPort, ?serverPassword`, filled from `competition_match_servers` **only when the viewer is on the match's roster** (and in the desk views). The card and match page render `connect host:port; password …` with a copy button. Spectators see nothing new; a public CSTV link is a follow-up.

### 9.6 Boundary test

`GameOpsBoundaryTest`'s first case narrows from "no `Konventix\GameOps\`" to "no `Konventix\GameOps\` outside `Konventix\GameOps\Events\`". A mirror test in GameOps asserts it imports no Competition or Identity class outside their `Events` namespaces.

## 10. Authorization (ADR-0015)

Capabilities, `game-ops/src/Enums/Permission.php`:

| Case | Value | Grants |
|---|---|---|
| `ManageCatalogue` | `game-ops.manage-catalogue` | Games and modes |
| `ManageConnections` | `game-ops.manage-connections` | Spawnpoint/TMT2 connections, test connection (the most sensitive) |
| `ViewSessions` | `game-ops.view-sessions` | Sessions, deployments, connection details |
| `OperateSessions` | `game-ops.operate-sessions` | Start now, retry, attach manual server, configure anyway, release server, abandon |

Default role `game-ops.operator` ("GameOps Operator") with all four.

> **Note 2026-10-05 (final review M1):** `ManageConnections` became operator-only (`Permission::operatorOnly()`, #163/D-CON-05): a brand role holding it could repoint a connection at its own host and have "Test connection" send the stored secret there. The default role holds the other three. A stored write-only secret is also cleared when the base URL or token URL changes and the field is left blank.

- **Writes**: every class in `game-ops/src/Actions` implements `AuthorizingAction` (row checks via `AuthorizesRows` where the subject is a session or game), reached only through `ActionDispatcher::dispatch()` or another Action.
- **Reads**: `GamesQuery`, `ConnectionsQuery`, `SessionsQuery`, `SessionDetailQuery` through `$dispatcher->query()`.
- **Affordances**: `can` props from `$dispatcher->can(Action::class, $row)`.
- **System actors**: `game-ops:match-scheduled`, `game-ops:match-finished`, `game-ops:match-cancelled`, `game-ops:lead-tick`, `game-ops:reconcile`, `game-ops:webhook-spawnpoint`, `game-ops:webhook-tmt2`, `game-ops:jobs`.
- **Arch test** (`game-ops/tests/AuthorizationArchitectureTest.php`): GameOps controllers contain no `Gate::authorize`, `->authorize(`, `->handle(` or direct model query; every `src/Actions` class implements `AuthorizingAction`.
- Cross-brand rows answer 404; denials are audited by the dispatcher.

## 11. Console

Operator console (`routes/admin/game-ops.php`), nav group "GameOps" with a new unique icon in `navIcons.ts`. Tables use ADR-0075's `DataTable`; forms the unsaved-changes guard; semantic tokens only.

- **Games** (`/admin/game-ops/games`, BrandBound): list and editor with modes inline (key, name, team-size suggestion, Spawnpoint template chosen from the brand's live `GET /v1/templates`, TTL, lead minutes). Save emits `GameCatalogued`.
- **Connections** (`/admin/game-ops/connections`, BrandBound): one card per kind with write-only secret fields ("set" / "not set"), **Test connection** (Spawnpoint: token + `GET /v1/templates`; TMT2: `GET /api/matches`), last test outcome. The Spawnpoint card lists templates with `readyServers`, `activeBuild`, `buildPolicy`, `defaultTTLSeconds`, `maxTTLSeconds` (the informational build view of the guide §10).
- **Sessions** (`/admin/game-ops/sessions`, EventBound): match label from the snapshot, competition, scheduled at, state badge, health, provider, endpoint, expires at, failure reason. Filters: state, competition. Polls every 15 s while visible.
- **Session page**: sides with Steam coverage ("4/5 linked"), deployment history, handler reports (map results), timestamps, and the actions allowed by `can`: Start server now, Retry, Attach manual server (dialog), Configure anyway, Release server, Abandon session. Release and abandon on a `live` session ask for confirmation (`useConfirm`): that is the desk confirmation of the reclaim rule.

German strings go in `game-ops/lang/de.json` (du-form, glossary terms).

## 12. Operations

- **Queue `game-ops`**: Horizon supervisor (all environment arms), `timeout` 60 (every job is a bounded HTTP call; stays under `retry_after` 90), `maxProcesses` 2 in production; `QUEUES`, `HorizonQueueCoverageTest` and `docs/helm-chart-requirements.md` updated.
- **Config** `config/game-ops.php`: `unhealthy_after_minutes` (10), `reclaim_after_minutes` (30), `renew_below_minutes` (30), `acquire_retries` (2), `http_timeout` (10).
- **Metrics** (`GameOpsMetrics`, labels bounded: brand slug, provider, source, outcome, reason, state): `game_ops_leases_total{brand,outcome}`, `game_ops_provider_calls_total{provider,outcome}`, `game_ops_webhooks_total{source,outcome}`, `game_ops_sessions_failed_total{brand,reason}`, `game_ops_results_reported_total{brand}`; gauges `game_ops_sessions{brand,state}`, `game_ops_sessions_unhealthy{brand}`, `game_ops_spawnpoint_webhook_last_received_timestamp`.
- **Dashboard**: a GameOps row in `contrib/observability/src/platform.mjs`.
- **Alerts** (`konventix.rules.yaml` + tests, runbook anchors in `docs/operations.md`): `KonventixGameOpsProvisioningFailing` (failed sessions with reason `provisioning_failed` in 15 min > 0, warning), `KonventixGameOpsWebhookRejected` (rejects > 0 in 10 min, warning), `KonventixGameOpsSpawnpointSilent` (live sessions > 0 and no Spawnpoint webhook for 30 min, warning), `KonventixGameOpsSessionsUnhealthy` (> 0 for 10 min, warning).
- **Helm** (konventix-helm): `networkPolicy.extraIngress` (list of `from` selectors, port 8000) so namespaces `cs2`/`cs2-dev` can reach the two webhooks in-cluster when the policy is on (not needed when they post to the public host). No new secrets: connections are database rows.
- *Note 2026-10-05 (final review M5):* the Helm bullet's `cs2`/`cs2-dev` is superseded — the namespaces to list are `spawnpoint`/`spawnpoint-dev` and `tmt2`/`tmt2-dev` (§2 note).
- **Runbook** (`docs/operations.md`): set up a brand (enable module, role, connections, test, game + mode with template), the webhook URL to give Spawnpoint, what each alert means, the manual-server fallback.

## 13. Slices

One release (0.20.0). Each slice ends with a commit pushed to `develop` and a green pipeline.

1. **Contracts and the Competition side.** GameOps migrations for catalogue and connections; catalogue Actions, Queries and console; `GameCatalogued`/`GameRetired` + backfill command; connections console with test connection; `Permission`, default role, nav. Competition: `competition_game_catalogue`, discipline `game_mode`/`map_pool` and the editor, widened `MatchScheduled`, `announced_at`, `MatchCancelled` on all four paths. Identity: widened `SocialIdentityAnnounced`. Player accounts projection + GDPR. Boundary tests. SPEC/ADR-0012 amendment written first.
2. **Orchestration core against fakes.** Sessions, deployments, transitions; `MatchScheduled`/`MatchFinished`/`MatchCancelled` listeners; `AcquireServer`, `ConfigureMatch`, `RecordHandlerReport`, `FailSession`, `EndSession`, `CancelSession`, `ReleaseDeployment`; lead tick and reconcile commands; contract events; the queue. Full lifecycle tests on `FakeServerProvider`/`FakeMatchHandler`, including every failure path and the module-off short-circuit.
3. **SpawnpointDriver.** Token cache, driver, problem mapping, the signed webhook with receipts, resync, renewal, expiry. Contract tests (§14).
4. **TMT2 handler and Competition consumers.** `Tmt2MatchHandler`, election-step builder, the TMT2 webhook; Competition's `competition_match_servers`, the five consumers, `StartMatch`/`RecordMatchResult` wiring, `sessionState` on the board, connect details on "Next games" and the match page.
5. **Console and operations.** Sessions list and page with all desk actions and manual servers; metrics, dashboard, alerts, runbook; Horizon; Helm NetworkPolicy; TODO/SPEC final pass; issue hygiene.

## 14. Testing

- **Core (slice 2)**: Pest feature tests per transition and per failure reason; `MatchScheduled` → `MatchSessionLive` → `MatchSessionResultReported` → `DeploymentDestroyed` end to end on the fakes; reschedule, reopen after cancel, manual server, configure anyway, reclaim, unhealthy/recovered; listeners short-circuit with the module off for the brand; jobs unique per session.
- **Spawnpoint contract tests**: `spawnpoint.yaml` at `api-v0.2.2` vendored into `game-ops/tests/Fixtures/spawnpoint/`; every request the driver sends (captured from `Http::fake`) and every fixture response it handles is validated against it with `league/openapi-psr7-validator` (**new dev dependency, operator approval required**). Problem types: 401 refresh-once, 403, 409 `lease-releasing`, 422 `idempotency-key-mismatch`/`unknown-template`/`ttl-exceeds-max`, 503 `Retry-After`. The guide's HMAC example (`example-secret`) is the signature fixture.
- **TMT2**: fixtures derived from TMT2's OpenAPI 2.0.0 (create, get, delete, `MATCH_END`, `MAP_END`); passthrough mapping with swapped sides; election-step table test.
- **Webhooks**: valid, invalid and missing signatures; wrong brand label; duplicate event id; TMT2 wrong token, terminal session (`410`), wrong passthrough; nothing secret in logs (log fake assertion).
- **Competition**: each `MatchCancelled` path emits exactly once and only when announced; widened `MatchScheduled` fields; each consumer, including a hand-started match and a report on a voided match; connect details visible to roster members only.
- **Authorization**: the arch test of §10; a denied console action is audited and 403s; cross-brand session 404s.
- Locally: lint, phpstan and the touched module test directories only; the full suite runs in the MR pipeline.

## 15. Out of scope and follow-ups

- Public CSTV link for spectators.
- Reverb push for the sessions console (polling is the contract).
- Restoring TMT2 round backups onto a replacement server after `lease_expired`.
- In-game chat capture (LanCore's `SupportsChatFeature`), deferred to Community.
- More engines/handlers; Pelican; reservations (`placement`, Spawnpoint §11 "second capability").
- Per-stage map pools or veto schemes (a stage `settings` override), per-competition match settings.
- Competition `MatchRescheduled` as a distinct event.

## 16. To agree with the Spawnpoint side

Answers to its guide §11 and §4.6, to post on the integration thread once slice 3 lands:

- Webhook URL: the production (or, for `cs2-dev`, the dev) Konventix at `/api/game-ops/webhooks/spawnpoint`, public host or in-cluster Service, whichever the Spawnpoint side prefers.
- Server password per match: not needed; Konventix reads it from `credentials` and shows it to the roster.
- Labels: `konventix.match-id`, `konventix.session-id`, `konventix.brand-id`. Idempotency-Key: `konventix-<sessionId>-<attempt>` (not `konventix-match-<id>`, see D-GOP-17).
- TMT2 network: Konventix's TMT2 webhook is `/api/game-ops/webhooks/tmt2/<session>` on the web Service, port 8000 (or the public brand host).
- Templates: one `cs2-competitive` with `defaultTTLSeconds` 7200 and `maxTTLSeconds` 21600 is enough; the mode stores the template name, so more can come without code.

> **Note 2026-10-05 (final review M5):** "for `cs2-dev`" above means the development Spawnpoint (namespace `spawnpoint-dev`); TMT2's NetworkPolicy point concerns namespaces `tmt2` / `tmt2-dev` (§2 note), not `cs2`.
