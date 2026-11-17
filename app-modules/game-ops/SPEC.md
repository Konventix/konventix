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
  a typed `engine` (`cs2`, or `manual` for a game without server control, D-GOP-28) that selects the match handler (D-GOP-06).
- **GameMode** (`game_ops_game_modes`): a playable variant of a game. Its
  `key` is the `game_mode` string Competition stores on a discipline. Its
  `provisioning` says where its servers come from (`none`, `spawnpoint`,
  `catalogue`; A5, D-GOP-29, D-GOP-32, D-GOP-37..39). A `spawnpoint` mode names
  the Spawnpoint template, the lease TTL and the lead time (minutes before
  `scheduled_at` a server is taken; D-GOP-09); a `catalogue` mode claims a free
  catalogue server and may name a lead; a `none` mode gets no session.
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
  `MatchScheduled` delivered (sides with member user ULIDs, best-of, map
  pool) and holds the handler state. A re-announcement refreshes the
  snapshot while no TMT2 match exists yet; it resolves the game and mode
  strictly inside the announcing brand.
- **Deployment** (`game_ops_deployments`): one per server a session used — a
  Spawnpoint lease or a hand-entered manual server.
- **Static server** (`game_ops_static_servers`, brand-scoped, #114): a
  hand-run server a brand keeps in a catalogue — a name (unique per brand), an
  optional game (none means any game), host, port, an optional TV port, the
  RCON and join passwords (encrypted, write-only in the console), an enabled
  flag and notes. The desk picks one when it attaches a manual server; nothing
  is leased from the catalogue, Spawnpoint stays the only automatic provider.
  A server holding a non-terminal deployment is "in use"
  (`Servers\StaticServerUsage`) and cannot be deleted. Since 0.43.0 (#760,
  ADR-0102) it has a `kind` (`ServerKind`: CS2 or Minecraft Java; a Minecraft
  entry has an RCON port and no TV port or join password and is only
  registered, never started or configured), is assigned to events through
  `game_ops_static_server_events` and shown to players while `is_visible`.
  `Servers\JoinLinks` builds the join data on the server and
  `Servers\EventServersPage` decides who sees it: the player's page
  `/events/{slug}/servers` shows servers only to a signed-in holder of a live
  ticket for the event (`TicketHolding`), with the TV links of its running
  match servers. `Servers\ServerTargets` lists what the status poller probes.
  **Client version** (D-GOP-26): a game has `client_version` (null is "latest",
  the default and a choice of its own); a server has `client_version_mode`
  (`game` like its game, the default and what existing rows mean; `latest`;
  `specific`) and `client_version`, and may name a game even when it is a
  Minecraft server, which is where "like the game" reads from.
  `Servers\ClientVersion` is the one place that resolves it (server override,
  else game, else latest). Players see a "Version x" chip only for a specific
  version, on catalogue and match servers alike (a match server uses its game's
  setting); the console list shows the effective version beside the one the
  status poll reports and flags a Minecraft mismatch (the dotted number of the
  reported version against the specific one, a hotfix of the same line is no
  mismatch; CS2 and latest are never compared).
- **Event summary** (`game_ops_event_summaries`, brand-scoped): the slug, name,
  state and window of an event, projected from Event's contract events
  (`Listeners\ProjectEventSummary`).
- **Webhook receipts** (`game_ops_webhook_receipts`): the dedupe of
  Spawnpoint's at-least-once deliveries.
- **Server status and history** (#760, ADR-0103, D-GOP-20, D-GOP-24): the
  current status of every probed server in the cache (`Data\ServerStatusData`,
  `game-ops:status:<type>:<id>`, 120 s) and `game_ops_server_samples`
  (`ServerSample`): one row per target (`static` or `deployment` plus its ULID,
  no foreign key) and minute with online, players, max players and latency,
  pruned after 30 days. Counts only, never a player name. The probes are
  `Status\Probes\A2sInfoSession` (CS2, UDP) and `SlpSession` (Minecraft Java,
  TCP), run all at once by `Status\ProbeRound`; `Status\ServerStatusPoll` ties
  the targets, the brand gate, the cache, the samples and the metrics together.
- **The contracts and their drivers** (D-GOP-06):
  - `Servers\ServerProvider` — `acquire`, `status`, `credentials`,
    `release`, `leasesLabelled`, `templates`; optional `RenewsLeases`.
    Driver: `SpawnpointDriver`; `Testing\FakeServerProvider` for tests.
    `ServerProviderResolver` picks the driver by connection kind.
  - `Matches\MatchHandler` — `configure`, `state`, `abort`, `parseWebhook`.
    Driver: `Tmt2MatchHandler`; `Testing\FakeMatchHandler` for tests.
  - `MatchHandlerResolver` takes the handler from the engine's definition
    (`GameEngine::definition()`, A1 #779): handler, server kind, account
    provider, sides, map rule and result unit in one exhaustive `match`; the
    announce-time rules are the definition's `problemsWith()`.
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
  credentials, the token cached until shortly before expiry (the cache key
  is hidden from Telescope).
  - A lease is requested with `Idempotency-Key: konventix-<sessionId>-<attempt>`
    and the labels `konventix.match-id`, `konventix.session-id`,
    `konventix.brand-id` (D-GOP-17). The key is per attempt because a replay
    of a key whose lease was already released answers `409 lease-releasing`;
    a new attempt after a release must be a new lease. Spawnpoint derives the
    lease id from the key, so GameOps can compute it before the `202` returns
    (`Servers\LeaseKeys`).
  - The requested TTL is clamped to the template's `maxTTLSeconds`; renewal
    (`RenewsLeases`) is grow-only and also capped there (§Reconcile).
  - Templates are read from `GET /v1/templates` through a ten-minute cache;
    a failing Spawnpoint is remembered for a minute (a negative cache keyed
    by connection and secrets, cleared by "Test connection"), so the console
    never repeats a blocking call during an outage and never turns it into a
    500.
- **TMT2**, backend API 2.0.0. Matches are always created with an explicit
  `gameServer`, `matchEndAction: NONE` and `mode: SINGLE`; TMT2's own server
  pool and log address are never used. The `webhookUrl` carries the
  session's ULID and a per-session token (§Webhooks). Konventix uses its own
  TMT2 admin token, entered per brand. A match that already exists for the
  session on the same server is reused (a retry within the window). TMT2
  runs in its own namespace (`tmt2`: `http://tmt2.tmt2.svc.cluster.local:8080`
  or `https://tmt.example.org`; dev `tmt2-dev`:
  `http://tmt2.tmt2-dev.svc.cluster.local:8080` or
  `https://tmt-dev.example.org`), Spawnpoint in `spawnpoint` /
  `spawnpoint-dev`, the game servers in `cs2` / `cs2-dev` (Spawnpoint guide,
  2026-10-05).

## Public contract (events)

Events are the only way other modules may react to this one (ADR-0004).
`Konventix\GameOps\Events\*`, `final readonly`, ULIDs and scalars, dispatched
after commit, timestamps ISO-8601.

| Event | Emitted when | Payload |
|---|---|---|
| `GameCatalogued` | A game or one of its modes is saved; re-emitted by `game-ops:announce-catalogue` | `gameId`, `brandId`, `name`, `slug`, `iconMediaId`, `engine`, `modes` (list of `key`, `name`, `teamSize`, `capabilities`: `automated`, `reportsResults`, `maps`, `sides`, `requiredAccount`, `joinScheme` from `EngineDefinition::capabilities()`, #780) |
| `GameRetired` | A game is deactivated (`RetireGame`; games are never deleted) | `gameId`, `brandId` |
| `MatchSessionLive` | TMT2 accepted the match on a ready server | `matchSessionId`, `competitionMatchId`, `brandId`, `deploymentId`, `connectHost`, `connectPort`, `tvPort`, `serverPassword`, `startedAt` |
| `MatchSessionFailed` | The session entered `failed` | `matchSessionId`, `competitionMatchId`, `brandId`, `reason` (`provisioning_failed`, `configure_failed`, `missing_game_accounts`, `lease_expired`, `server_lost`, `handler_lost`), `failedAt` |
| `SessionUnhealthy` | No handler sign for longer than the threshold while `live` | `matchSessionId`, `competitionMatchId`, `brandId`, `lastSeenAt`, `detectedAt` |
| `SessionRecovered` | The next handler sign after `SessionUnhealthy` | `matchSessionId`, `competitionMatchId`, `brandId`, `recoveredAt` |
| `MatchSessionClosed` | A session stopped being automated: the desk abandoned it, Competition retracted its match or it finished first, or a pool-failed session went back to `waiting` | `matchSessionId`, `competitionMatchId`, `brandId`, `reason` (`abandoned`, `cancelled`, `reset`), `at` |
| `MatchSessionResultReported` | TMT2 reported `MATCH_END` for a `live` session, or the reconcile read the result of a match TMT2 lists as `FINISHED` (D-GOP-34); re-emitted with the stored result when a `MATCH_END` repeating it arrives for the ended session (Competition recognises the redelivery) | `matchSessionId`, `competitionMatchId`, `brandId`, `scores` (entrant ULID ⇒ maps won), `winnerEntrantId`, `maps`, `reportedAt` |
| `GameChatReceived` | A kept all-chat line of a configuring or live session (team chat, console, commands and empty lines are dropped and counted) | `matchId`, `brandId`, `sessionId`, `userId` (linked Steam account or null), `playerName` (≤ 64), `message` (≤ 500), `saidAt` |
| `MinecraftChatReceived` | A line of a Minecraft server's chat was kept and the server is assigned to a competition (D-GOP-22, #760); text, on Telescope's ignore list | `brandId`, `competitionId`, `serverId`, `lineId`, `playerName` (≤ 32), `message` (≤ 256), `saidAt` |
| `DeploymentDestroyed` | A deployment reached `released` or `expired` | `deploymentId`, `competitionMatchId`, `brandId`, `destroyedAt` |

`tvPort` and `serverPassword` are nullable (an empty server password is
sent as `null`). A failed session that goes live again announces itself with
a new `MatchSessionLive`, not `SessionRecovered`. A failed session that goes
back to `waiting` (a re-announcement) emits `MatchSessionClosed` with reason `reset`, so Competition's badge drops the failure (#423).

`GameChatReceived` carries message text and is on Telescope's event ignore list; the SteamID never leaves GameOps.

`MatchSessionResultReported` is deliberately not called `MatchResultReported`:
Competition already owns an event of that name, a participant's claim.

## Consumes

| Event | Owner | Gate | Effect |
|---|---|---|---|
| `MatchScheduled` (with `bestOf`, `mapPool`, `entrantNames`) | Competition | `game-ops` for the event's brand | Upsert the session |
| `MatchFinished` | Competition | same | End the session; abort the handler and release if still running. Emitted once per play-through (#421): a replay after an announced void emits again and ends the reopened session |
| `MatchCancelled` | Competition | same | Cancel the session; abort and release. A terminal session is left alone (Competition also emits it for a voided match whose session ended); a following `MatchScheduled` reopens it |
| `SocialIdentityLinked` / `Unlinked` / `Announced`, `AccountsMerged` | Identity | ungated — the events carry no brand | `game_ops_player_accounts` |
| `UserAnonymized` | Identity | ungated | Delete the person's player accounts and strip the user ULID from every session's `sides.*.member_user_ids` |
| `MatchRoomMessagePosted` | Community | `game-ops` for the brand | Say the line in the live session's server (sanitised, `[Web]`/`[Orga]`, 1 per 2 s and 20 per minute per session, one retry) through `Jobs\RelayChatLine` → `Actions\SayInMatch` as `game-ops:chat-relay` |
| `CompetitionRoomMessagePosted` | Community | `game-ops` for the brand | Say the line, `[Konventix] handle: text` (`[Orga]` for the desk), in every enabled Minecraft server assigned to that competition (sanitised to 256, the per-server budget above), and as `say` in every enabled CS2 fun server assigned to it, through `Jobs\RelayServerChatLine` → `Actions\SayInMinecraft` / `Actions\SayInCs2` as `game-ops:chat-relay` |

The GDPR export (`Gdpr\PlayerAccountsExporter`) lists a person's player
accounts and the sessions they were a member of (match id, `scheduled_at`,
state; no names, no secrets).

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

Also legal: `waiting → configuring` (the desk attaches a manual server before
the lead time) and `waiting → failed` / `failed → waiting` at announce time: a
map pool that cannot carry the best-of fails the session `configure_failed`
before any server exists, and a re-announcement with a pool that now fits
puts it back to `waiting`. A match that does not have exactly two sides fails the same way (`configure_failed`, "A match needs exactly two sides…") and recovers the same way (#424).

- `ended` and `cancelled` are terminal. A new `MatchScheduled` for a
  terminal session reopens it to `waiting` with `attempt + 1`, a cleared
  result and a new token (the void-and-replay path).
- `failed` is not terminal: the desk retries (`failed → provisioning`),
  attaches a manual server or configures anyway (both `failed → configuring`),
  or abandons (`cancelled`). Only a session that failed on its pool, never
  went live and never got a server goes back to `waiting` on a
  re-announcement; any other failure is the desk's, so an attempt's
  idempotency key is never reused.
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
reason `server_lost`). A manual server is a deployment too (provider
`manual`): no lease, its RCON and join passwords stored encrypted and wiped
on release. A manual deployment picked from the catalogue (#114) also records
`static_server_id` and carries a copy of the catalogue server's host, port, TV
port and secrets; while one is non-terminal no other deployment may hold that
server (a partial unique index backs the refusal that names the holding match).

A deployment in `releasing` is not forgotten: `ReleaseLease` that could not
reach Spawnpoint leaves it `releasing`, and the one-minute reconcile reads its
lease again, re-queues the release while the lease is held and ends it when
the lease is gone.

**Reclaim rule (#179):** a deployment is released automatically while its
session was never `live`; after `live` only on `MATCH_END`, `MATCH_STOP`,
`MatchFinished`, `MatchCancelled` or a confirmed desk action. Liveness loss
emits `SessionUnhealthy` and never tears anything down (D-GOP-03). A lease
that expires or fails mid-match first stops the TMT2 match, then fails the
session (`lease_expired`, `server_lost`); `MATCH_STOP` in TMT2 fails it
`handler_lost` and releases the lease.

## Webhooks

The three routes live in `routes/api/game-ops.php`: no session, no CSRF, no brand
from the host, so the public brand host and the in-cluster Service
(`<release>-web.<namespace>.svc.cluster.local:8000`) both work. A metrics
middleware wraps a throttle (300/min per source and IP; for TMT2 per
session and IP, with no address-wide ceiling, so one match's burst never
holds back another's `MATCH_END`); a rejection logs
the reason, source address and a truncated event id, never the body.

- `POST /api/game-ops/webhooks/spawnpoint` — HMAC-SHA256 over the raw body
  (`X-Spawnpoint-Signature`). Spawnpoint signs with one secret per install
  and posts to one URL, and every brand's connection holds a copy of that
  secret, so several brands usually verify the same body
  (`SpawnpointWebhookInbox::brandsFor()` returns all of them; an empty
  secret is skipped, an undecryptable row logged and skipped). The lease's
  `konventix.brand-id` label then picks the brand and must be one of those
  that verified (`401` otherwise): a valid signature never lets one brand
  move another's lease. A lease event without the label is not ours (`200`,
  ignored); `build.*` is informational (`200`). A lease GameOps does not
  track is left to the resync. Otherwise the event id is stored in
  `game_ops_webhook_receipts` (a duplicate does nothing) and
  `HandleLeaseChanged` reads the lease and acts on its phase, delayed five
  seconds when the event outran the `202` that stores the lease id.
  Spawnpoint posts to one URL, so exactly one Konventix instance is its
  target; every other instance leaves `webhook_hmac` empty and learns lease
  phases from the one-minute reconcile and the five-minute resync.
- `POST /api/game-ops/webhooks/tmt2/{session}` — a random per-session token
  TMT2 sends back in `X-Konventix-Session-Token`, stored only as a hash,
  dead (`410`) once the session is terminal. The ULID in the URL
  authenticates nothing (D-GOP-14). The URL TMT2 posts to is the TMT2
  connection's `webhook_base_url` (public brand host or the in-cluster
  web Service). `CHAT` is parsed as a chat line; `ChatLineFilter` drops team
  chat, console lines (TMT2's own `say`, the relay loop guard), lines starting
  with `.` or `!` and empty lines before the job is queued — those are queued
  as `Progress`, without their text. In-cluster delivery behind the chart's NetworkPolicy needs
  the senders' namespaces — Spawnpoint's `spawnpoint`/`spawnpoint-dev` and
  TMT2's `tmt2`/`tmt2-dev`, never `cs2` — in `networkPolicy.extraIngress`.

- `POST /api/game-ops/webhooks/minecraft/{server}` — the Minecraft chat
  plugin (D-GOP-21, ADR-0104, #760). `Authorization: Bearer <token>`, one token
  per catalogue server, generated or rotated in the console and shown once,
  stored as a SHA-256 (`Chat\MinecraftChatToken`, `kvxmc_` prefix; no endpoint
  of the token API reveals it). Answers: `404` unknown or non-Minecraft server,
  `401` token missing, wrong or never generated, `404` disabled server or
  GameOps off for the brand (only after the token, so a stranger learns
  nothing), `413` over 16 KB or 50 lines, `422` malformed (the whole batch),
  `429` throttled (per server and IP, 300/min, `Retry-After`), else
  `202 {"accepted": n}` where `n` counts the lines newly stored (a redelivered
  batch is 202 with 0). Body `{"lines": [{"id": 32 hex, "at": ISO instant,
  "player": ≤ 32, "text": ≤ 256}]}`; nothing else about the player, no UUID.
  Idempotent per (server, line id), also within one batch, through
  `game_ops_webhook_receipts` (source `minecraft`, 7 days). Per line
  `ChatLineFilter::acceptText` (empty, `.`/`!` commands) and
  `ChatLineSanitizer` (allowlist, 256) run, then `RecordServerChatLines`
  keeps the line for the console in `game_ops_minecraft_chat_lines` (text
  encrypted, no user id, pruned after `game-ops.minecraft_chat.retention_days`
  = 30 by `game-ops:prune-minecraft-chat`, daily) and, when the server has a
  `competition_id`, announces `MinecraftChatReceived`. The other way: lines
  of that competition's room (`CompetitionRoomMessagePosted`) and the desk's
  replies in the console chat view go to the Minecraft servers over plain
  Source RCON as `tellraw @a {"text":"[Konventix] name: text"}`
  (`Servers\Rcon`, port and password from the server's settings) through
  `Jobs\RelayServerChatLine` (encrypted, unique, one retry after 3 s, then
  counted and dropped), at most 1 per 2 s and 20 per minute per server. The
  console copy never holds a user id and no line text is logged or put in a
  metric label.

- `POST /api/game-ops/webhooks/cs2-log/{server}/{secret}` — a CS2 fun server's
  HTTP log (D-GOP-27, ADR-0104 addendum, #760). CS2 sends no header, so the URL
  holds a per-server secret (`Chat\Cs2LogSecret`, `kvxcs2_` prefix): its SHA-256
  is in `chat_token_hash` and is what the webhook compares; the secret itself is
  in `chat_log_secret` (encrypted), because Konventix registers the address on
  the server itself and must do so again after a restart. It is shown to nobody.
  The body is the server's whole log; `Chat\Cs2ChatLog` keeps `say` and
  `say_team` of real players (SteamID, console, bots and every other line are
  dropped; only the in-game name and the text are kept, SteamIDs never stored).
  Answers: `404` unknown, non-CS2 or not-fun server, `401` wrong or missing
  secret, `404` disabled server or GameOps off (after the secret), `413` over
  64 KB, else `202 {"accepted": n}` (a log without chat is 202 with 0; at most
  50 chat lines per body). Idempotent per line through `game_ops_webhook_receipts`
  (source `cs2-log`, key = hash of the raw log line). Filter, sanitiser, storage
  and the room announcement as for Minecraft, except that team chat is kept for
  the console only (marked `is_team`) and never announced. Throttle 300/min per
  server and IP.
- **The switch** `static_servers.is_fun_server` ("Server chat (fun server)",
  CS2 only, off by default; `StaticServerInput.isFunServer`, null keeps it). On:
  needs an RCON password and a server no match holds, gets a log secret, the
  server is excluded from `StaticServerOptionsQuery` and refused by
  `AttachManualServer` (TMT2 never manages it), and `Jobs\SyncCs2LogAddress`
  registers the address over RCON (`Servers\Rcon\Cs2Rcon`: `logaddress_list_http`
  first, then `log on` and `logaddress_add_http "<url>"` only when missing; the
  host goes through `Status\ProbeAddress`, `GAME_OPS_STATUS_ALLOW_CIDRS`). Off:
  the secret is dropped and the job removes that exact address with
  `logaddress_del_http` (never `delall`, which would take TMT2's away).
  `game-ops:assert-cs2-log-addresses` (every five minutes) re-asserts it for
  every enabled fun server, because a server restart drops it;
  `chat_log_registered_at` is the last time it was seen on the server. The log
  address's base URL is `GAME_OPS_CS2_LOG_BASE_URL` (`game-ops.cs2_chat.log_base_url`),
  else `app.url`.
- **Match chat on a catalogue server's page** (stage 1 of D-GOP-27, any CS2
  catalogue server, fun or not): `Listeners\RecordMatchChatOnServer` copies each
  `GameChatReceived` onto the chat page of the catalogue server the session's
  current deployment holds (`static_server_id`), `source` = `match`. Nothing new
  is asked of TMT2. Console replies on a CS2 server go out as
  `say [Konventix] [Orga]: text` (`Actions\SayInCs2`, Source RCON on the game
  port or `rcon_port`), also while a match runs: `say` changes no match state.
- The chat table is shared: `game_ops_minecraft_chat_lines` (historical name)
  gained `source` and `is_team`; model `ServerChatLine`.

## Running it

Scheduled by the module, every run gated per brand inside the command (the
scheduler has no brand) and `withoutOverlapping(10)`:

- `game-ops:poll-status` (every `status.poll_seconds`, 30 by default, a
  sub-minute task; `withoutOverlapping(2)`): probes the servers `ServerTargets`
  names, all at once on non-blocking sockets (`probe_timeout` 2 s per probe,
  `round_budget` 6 s per round), caches each answer and upserts the minute's
  sample. It takes no queue slot. A brand with GameOps off is skipped, and a
  host that does not resolve, or resolves to a loopback, link-local,
  unspecified, or private or reserved address outside `status.allow_cidrs`
  (`GAME_OPS_STATUS_ALLOW_CIDRS`, e.g. `10.99.142.96/27,10.99.142.128/27`), is `blocked`. Counted as
  `game_ops_probes_total{kind,brand,outcome}` and timed as
  `game_ops_probe_round_seconds`. The cluster must reach UDP on a CS2 server's
  game port and TCP on a Minecraft server's port.

- `game-ops:tick` (every minute): a `waiting` session whose
  `scheduled_at` is within the mode's lead minutes starts provisioning.
  Configuring takes the roster's Steam IDs from `game_ops_player_accounts`;
  a roster member without one fails the session `missing_game_accounts`
  (the lease is kept) unless the desk configures anyway. A session scheduled more than `lead_floor_minutes` (60; `0` = no floor) ago is not leased; it stays `waiting`, the session page says "Too late for automatic start" and the desk can still start it (#424).
- `game-ops:reconcile` (every minute): liveness probe of every `live`
  session (a known match that is still running is a sign of life — one TMT2
  lists as `FINISHED` or `isStopped` is not, because its `MATCH_END` or
  `MATCH_STOP` was lost, and a `FINISHED` one's result is read through
  `MatchHandler::result()` and recorded by `RecordHandlerReport` like the
  lost webhook, D-GOP-34; two consecutive "unknown match"
  answers fail it `handler_lost`; no sign for `unhealthy_after_minutes`
  flags `SessionUnhealthy`, never a teardown); lease status for every
  deployment that holds, awaits or is returning a server (including
  `releasing`), fed through the same `ApplyLeasePhase` as a webhook (a
  lease is gone only on Spawnpoint's own "lease not found" or on two other
  404s on two ticks in a row, and a server in use counts as expired only
  once its stored `expires_at` has passed, a lost server before; C2, #785);
  renewal of a lease in use with under `renew_below_minutes` left, to the
  time used plus the mode's TTL **capped at the template's `maxTTLSeconds`**
  (a lease at the cap is not asked again, and the session page warns that
  server time cannot be extended); reclaim of a session that failed without
  ever going live after `reclaim_after_minutes`. A lost job is resumed: a `requested` deployment with no lease id of a `provisioning` session gets its `RequestLease` pushed again, and a `configuring` session with a `ready` deployment its `ConfigureMatch`, each after `resume_after_minutes` (10; #422). `ConfigureMatch` runs under a per-session `WithoutOverlapping`, so a resume push can never start a second attempt beside a running one. A manual server attached while an attempt runs has its own push dropped by that lock, so the attempt, once it finds the session moved on (or its server rejected under it), pushes `ConfigureMatch` again with a 10 s delay for the new server instead of failing the session. A killed worker leaves the overlap lock for at most 300 s (`expireAfter`), after which the reconcile resumes the session. The reconcile's re-pushes are deduplicated by the job's unique lock, so a still-queued job is never doubled. The liveness probe runs after the other passes, so a slow TMT2 cannot delay the Spawnpoint work (#424).
- `game-ops:resync` (every five minutes): lists every lease labelled with
  the brand, reconciles both ways (a live lease no open deployment owns is
  released; a deployment whose lease is missing is confirmed by a status
  read, only Spawnpoint's own `404` meaning gone; a brand whose list could not be read to
  the end is skipped whole) and prunes old webhook receipts.
- `game-ops:announce-catalogue`: the catalogue backfill.

Jobs run on the `game-ops` queue and honour a provider's `Retry-After`.
Lease acquisition retries twice (30 s, 120 s) before the session fails
`provisioning_failed`.

**Console.** *Game sessions* (`/admin/game-ops/sessions`, capability
`view-sessions`) lists every session across the operator's brands that have
GameOps on, filterable by brand, event, state and a team search, polled
(no push). A session's page shows its roster, deployments, timeline and the
desk's buttons (`Sessions\DeskAffordances`): start now, retry, attach a
manual server (typed, or picked from the catalogue: only the server's id is
sent, `AttachManualServer` copies the rest server-side), configure anyway, release, abandon; release and abandon of a
live session need an explicit confirmation. Release (`ReleaseServer`) never
strands a session: one still provisioning, configuring or live fails
`server_lost` ("Released by the desk.") after the server goes back, so retry
and manual server are offered, and a live one's TMT2 match is stopped after
commit; a failed or ended session only gives the server back. *Game catalogue*, *Game
servers* (`/admin/game-ops/servers`, capability `manage-servers`: list with
game, address, state and the match that holds each server; create, edit,
enable and disable, delete) and *GameOps connections* complete the console;
the connection card lists the brand's Spawnpoint templates and tests the
connection.

**Observability (ADR-0059).** Counters `game_ops_leases_total`,
`game_ops_provider_calls_total`, `game_ops_webhooks_total`,
`game_ops_sessions_failed_total`, `game_ops_results_reported_total`; gauges
`game_ops_sessions`, `game_ops_sessions_unhealthy`,
`game_ops_webhook_last_received_timestamp_seconds`. Four alerts with
runbook entries in `docs/operations.md` (`KonventixGameOpsProvisioningFailing`,
`…WebhookRejected`, `…SpawnpointSilent`, `…SessionsUnhealthy`) and a
"GameOps" row on the platform dashboard. Secrets stay out of logs and
Telescope (`config/telescope.php`, `ObservabilityServiceProvider`): every
provider call (Authentik, Spawnpoint, TMT2) sends the Platform marker
`Observability\UnrecordedBodies`, and Telescope records it without its
request and response bodies — hidden keys alone miss list responses such as
TMT2's `GET /api/matches` — while an event's password- or secret-named
properties (`MatchSessionLive::$serverPassword`) are masked.

Console search (#677): `Search\GameSearchSource` (name, slug), `Search\ServerSearchSource` (name, host; no secrets, links to the filtered servers list) and `Search\SessionSearchSource` read through the three lists' Queries. Sessions are found by the `name` of each side in the snapshot (`jsonb_array_elements(sides)`), not by `sides::text`, which also matches JSON keys and member ids; a row never carries member ids, and a picked event narrows sessions.

## Capabilities

`src/Enums/Permission.php`; roles are per-brand data (ADR-0013). Default role
`game-ops.operator` ("GameOps Operator") holds the four a brand may hold.

- `game-ops.manage-catalogue` — games and modes.
- `game-ops.manage-connections` — Spawnpoint and TMT2 connections; the most
  sensitive capability in the module and **operator-only** (#163,
  D-CON-05): never in a brand role, because a holder could repoint a
  connection at their own host and have the stored secret sent there. On
  top of that, a stored write-only secret belongs to its endpoint: when the
  base URL or the token URL changes, a blank secret field clears it rather
  than keeping it (`SaveConnection`).
- `game-ops.manage-servers` — the static server catalogue. Brand-grantable
  and in the default role. Its secrets are the RCON and join passwords of
  the brand's own servers, so the connections' endpoint rule applies: when a
  server's host or port changes, a blank secret field clears the stored
  secret instead of keeping it (`SaveStaticServer`).
- `game-ops.view-sessions` — sessions, deployments, connection details.
- `game-ops.operate-sessions` — start now, retry, attach a manual or catalogue
  server, configure anyway, release, abandon.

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
