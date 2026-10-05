# GameOps — Specification

> Stable document. Describes what this module *is*. Task tracking lives in
> `TODO.md`. The design of record is
> `docs/superpowers/specs/2026-10-05-gameops-design.md`; the decisions are
> ADR-0012 as amended (D-GOP-01…17).

## Purpose

GameOps runs the machinery behind a match. A few minutes before a scheduled
match it leases a game server from **Spawnpoint**, creates the match in
**TMT2** with both rosters' Steam IDs, the map pool and a veto derived from
the stage's best-of, and tells Competition the match is live with the
address and password. When TMT2 reports the end it hands the observed score
to Competition and returns the server. When something breaks it hands the
match to the tournament desk with a reason.

It owns server and handler **lifecycle** state — `Deployment` and
`MatchSession` — while Competition owns match **result** state (ADR-0012).
It is the explicitly LAN-specific plugin: nothing else in Konventix knows
what a Counter-Strike server is, a majority of brands never switch it on,
and it couples to the rest of the platform through nothing but events.

## Owns

- **Game** (`game_ops_games`, brand-owned): a title — name, slug, icon, and
  a typed `engine` (`cs2`) that selects the match handler (D-GOP-06).
- **GameMode** (`game_ops_game_modes`): a playable variant of a game. Its
  `key` is the `game_mode` string Competition stores on a discipline. Its
  provisioning settings are the Spawnpoint template, the lease TTL and the
  lead time (minutes before `scheduled_at` a server is leased; D-GOP-09).
  `team_size` is a suggestion Competition's form may prefill (ADR-0062).
- **GameOpsConnection** (`game_ops_connections`, brand-owned, one per kind):
  the base URL and the encrypted secrets of the brand's Spawnpoint and TMT2
  (ADR-0028 pattern, D-BATCH-7, D-GOP-07). Write-only in the console.
- **PlayerGameAccount** (`game_ops_player_accounts`, operator-wide): the
  provider account ids (SteamID64) a handler needs, projected from
  Identity's social-identity events.
- **MatchSession** (`game_ops_match_sessions`): one per Competition match,
  keyed by `competition_match_id` as a **plain ULID — never an Eloquent
  relation, no foreign key** (ADR-0012, ADR-0014). It snapshots what
  `MatchScheduled` delivered and holds the handler state.
- **Deployment** (`game_ops_deployments`): one per server a session used — a
  Spawnpoint lease or a hand-entered manual server.
- **Webhook receipts** (`game_ops_webhook_receipts`): the dedupe of
  Spawnpoint's at-least-once deliveries.
- **The contracts and their drivers** (D-GOP-06):
  - `Servers\ServerProvider` — `acquire`, `status`, `credentials`,
    `release`, `leasesLabelled`, `templates`; optional `RenewsLeases`.
    Driver: `SpawnpointDriver`; `Testing\FakeServerProvider` for tests.
  - `Matches\MatchHandler` — `configure`, `state`, `abort`, `parseWebhook`.
    Driver: `Tmt2MatchHandler`; `Testing\FakeMatchHandler` for tests.
  - `MatchHandlerResolver` picks the handler by `GameEngine`.
  - There is no `DeploymentStrategyResolver`: CS2/TMT2 is always one
    server per match, and Spawnpoint gives a fresh server per lease, so
    there is no reuse and no reset hook.

## Does not own

| Nearby concept | Owned by |
|---|---|
| Match results, scores, winners, standings, forfeits | **Competition** (ADR-0012). GameOps reports what a handler observed (`MatchSessionResultReported`); Competition decides what becomes the result. |
| Map pool, best-of, the sporting rules of a discipline | **Competition** (D-GOP-08, ADR-0062). GameOps translates them into TMT2 election steps and nothing else. |
| Competitions, entrants, rosters, the match schedule | **Competition** |
| Server pools, builds, node placement, storage | **Spawnpoint** (D-GOP-05). GameOps leases; it never sizes or places. |
| Player accounts and Steam as an identity | **Identity**. GameOps keeps the provider account id only. |
| Telling a player their server is ready | **Competition** renders it on "Next games" and the match page from `MatchSessionLive`. |
| Which brands may use the module | **Platform** (Pennant, ADR-0003) |
| Queue worker topology | The host application. GameOps names its queue, `game-ops`. |

## External systems

- **Spawnpoint**, contract `api/openapi/spawnpoint.yaml` at tag
  `api-v0.2.2`. The connection's `base_url` is Spawnpoint's internal
  ingress (production `https://spawnpoint-api.example.org`, development
  `https://spawnpoint-api-dev.example.org`); plain `http` is accepted only
  for `*.svc.cluster.local` hosts and `localhost`. Auth is Authentik client
  credentials, the token cached until shortly before expiry.
- **TMT2**, backend API 2.0.0. Matches are always created with an explicit
  `gameServer` and `matchEndAction: NONE`; TMT2's own server pool and log
  address are never used.

## Public contract (events)

Events are the only way other modules may react to this one (ADR-0004).
`Konventix\GameOps\Events\*`, `final readonly`, ULIDs and scalars, dispatched
after commit, timestamps ISO-8601.

| Event | Emitted when | Payload |
|---|---|---|
| `GameCatalogued` | A game or one of its modes is saved; re-emitted by `game-ops:announce-catalogue` | `gameId`, `brandId`, `name`, `slug`, `iconMediaId`, `engine`, `modes` (list of `key`, `name`, `teamSize`) |
| `GameRetired` | A game is deactivated | `gameId`, `brandId` |
| `MatchSessionLive` | TMT2 accepted the match on a ready server | `matchSessionId`, `competitionMatchId`, `brandId`, `deploymentId`, `connectHost`, `connectPort`, `tvPort`, `serverPassword`, `startedAt` |
| `MatchSessionFailed` | The session entered `failed` | `matchSessionId`, `competitionMatchId`, `brandId`, `reason` (`provisioning_failed`, `configure_failed`, `missing_game_accounts`, `lease_expired`, `server_lost`, `handler_lost`), `failedAt` |
| `SessionUnhealthy` | No handler sign for longer than the threshold while `live` | `matchSessionId`, `competitionMatchId`, `brandId`, `lastSeenAt`, `detectedAt` |
| `SessionRecovered` | The next handler sign after `SessionUnhealthy` | `matchSessionId`, `competitionMatchId`, `brandId`, `recoveredAt` |
| `MatchSessionResultReported` | TMT2 reported `MATCH_END` for a `live` session | `matchSessionId`, `competitionMatchId`, `brandId`, `scores` (entrant ULID ⇒ maps won), `winnerEntrantId`, `maps`, `reportedAt` |
| `DeploymentDestroyed` | A deployment reached `released` or `expired` | `deploymentId`, `competitionMatchId`, `brandId`, `destroyedAt` |

`tvPort` and `serverPassword` are nullable (an empty server password is
sent as `null`). A failed session that goes live again announces itself with
a new `MatchSessionLive`, not `SessionRecovered`.

`MatchSessionResultReported` is deliberately not called `MatchResultReported`:
Competition already owns an event of that name, a participant's claim.

## Consumes

| Event | Owner | Gate | Effect |
|---|---|---|---|
| `MatchScheduled` (with `bestOf`, `mapPool`, `entrantNames`) | Competition | `game-ops` for the event's brand | Upsert the session |
| `MatchFinished` | Competition | same | End the session; abort the handler and release if still running |
| `MatchCancelled` | Competition | same | Cancel the session; abort and release |
| `SocialIdentityLinked` / `Unlinked` / `Announced`, `AccountsMerged` | Identity | ungated — the events carry no brand | `game_ops_player_accounts` |
| `UserAnonymized` | Identity | ungated | Delete the person's player accounts |

`MatchResultCorrected` is not consumed: a correction changes the sporting
record, not a server.

## Lifecycles

MatchSession, transitions enforced in one place (`Sessions\SessionTransitions`;
an illegal transition throws):

```
waiting ──▶ provisioning ──▶ configuring ──▶ live ──▶ ended
   │             │                 │            │
   │             ▼                 ▼            ▼
   │          failed ◀─────────────┴────────────┘   (desk: retry ⇒ provisioning)
   ▼
cancelled  (from every non-terminal state)
```

- `ended` and `cancelled` are terminal. A new `MatchScheduled` for a
  terminal session reopens it to `waiting` with `attempt + 1`, a cleared
  result and a new token (the void-and-replay path).
- `failed` is not terminal: the desk retries, attaches a manual server,
  configures anyway (both go `failed → configuring`), or abandons
  (`cancelled`).
- Health is a flag (`unhealthy_since`), not a state: an unhealthy session is
  still `live`.

Deployment:

```
requested ──▶ allocating ──▶ ready ──▶ in_use ──▶ releasing ──▶ released
                  │            │          │
                  ▼            ▼          ▼
                failed       failed     expired
```

`failed` is reached from `allocating` (no server in time) and from
`ready`/`in_use` (the server was lost: Spawnpoint `lease.failed`, session
reason `server_lost`).

**Reclaim rule (#179):** a deployment is released automatically while its
session was never `live`; after `live` only on `MATCH_END`, `MATCH_STOP`,
`MatchFinished`, `MatchCancelled` or a confirmed desk action. Liveness loss
emits `SessionUnhealthy` and never tears anything down (D-GOP-03). A lease
that expires or fails mid-match first stops the TMT2 match, then fails the
session (`lease_expired`, `server_lost`); `MATCH_STOP` in TMT2 fails it
`handler_lost` and releases the lease.

## Webhooks

- `POST /api/game-ops/webhooks/spawnpoint` — HMAC-SHA256 over the raw body
  (`X-Spawnpoint-Signature`), verified against every brand's Spawnpoint
  `webhook_hmac`; the matching brand must equal the lease's
  `konventix.brand-id` label; deduplicated by event id. Spawnpoint posts to
  one URL, so exactly one Konventix instance is its target; every other
  instance leaves `webhook_hmac` empty and learns lease phases from the
  one-minute reconcile.
- `POST /api/game-ops/webhooks/tmt2/{session}` — a random per-session token
  TMT2 sends back in `X-Konventix-Session-Token`, stored only as a hash,
  dead once the session is terminal. The ULID in the URL authenticates
  nothing (D-GOP-14).

## Capabilities

`src/Enums/Permission.php`; roles are per-brand data (ADR-0013). Default role
`game-ops.operator` ("GameOps Operator") holds all four.

- `game-ops.manage-catalogue` — games and modes.
- `game-ops.manage-connections` — Spawnpoint and TMT2 connections; the most
  sensitive capability in the module.
- `game-ops.view-sessions` — sessions, deployments, connection details.
- `game-ops.operate-sessions` — start now, retry, attach a manual server,
  configure anyway, release, abandon.

**Authorization is ADR-0015 throughout (D-GOP-15).** Every write is an
`AuthorizingAction` reached through `ActionDispatcher`; every console read
is a `Query`; GameOps controllers never call `Gate::authorize` and never
query a model; non-HTTP entry points dispatch as named system actors. An
architecture test in `tests/` enforces it.

## Activation

Pennant feature `module:game-ops` (`GameOpsServiceProvider::moduleName()`
is `game-ops`), gated per brand at all four enforcement points (ADR-0003).
The listener gate matters most here: an ungated `MatchScheduled` listener
would lease real servers for a brand that never asked for the module. The
player-account projection is ungated on purpose, like every projection of
brand-less Identity facts, and so is Competition's projection of the game
catalogue (a read model must be complete when a module is switched on
later).

With the feature off a brand still runs tournaments — Competition schedules
matches, records results and produces standings — but nothing is leased or
configured. The reverse also holds: GameOps without `competition` gives a
brand nothing, because every trigger originates in Competition.
