# ADR-0012: GameOps orchestration design (carried over from LanCore)

**Status:** accepted, amended (Round 6 resolutions; 2026-10-05 Spawnpoint and TMT2 — D-GOP-05…17 below)

> **Amended by ADR-0019.** The final Decision bullet — tournament trees/match
> logic remaining in LanBrackets, integrated via webhooks — is superseded:
> LanBrackets is absorbed into the Competition module. Everything else in this
> ADR stands unchanged.

> **Amended by ADR-0062.** D-GOP-04 below is narrowed: `Discipline` is the
> source of record for contest defaults (durations, team size, draws,
> eligibility); GameOps' catalogue event carries identity and operational
> fields only. The ownership split itself stands.

## Context

Game server provisioning and match handling for competitions. This was the one
LanCore domain built with clean event-driven boundaries — it is the template
for all Konventix modules.

## Decision

- **Ownership split:** GameOps owns server/handler lifecycle state
  (`Deployment`, `MatchSession`); Competition owns match result state.
  GameOps references `competition_match_id` as a plain value — never an
  Eloquent relation.
- **Provider abstraction:** `GameServerProvider` contract
  (provision/destroy/getStatus); first driver: Pelican Panel. **Superseded
  by D-GOP-05/06 (2026-10-05 amendment): the contract is now
  `ServerProvider` and the driver Spawnpoint.**
- **Handler abstraction:** `MatchHandler` contract
  (configure/start/getState/getResult); first driver: TMT2 via API client.
  **Superseded by D-GOP-06: `start` and `getResult` are dropped, `state`,
  `abort` and `parseWebhook` added; the driver stands.**
- **Resolvers:** `MatchHandlerResolver` picks the handler per game/type;
  `DeploymentStrategyResolver` decides server-to-match cardinality (1:1 or
  shared) per game and handler type. **`DeploymentStrategyResolver`
  superseded by D-GOP-06: it is dropped, always one server per match.**
- **Event flow:** Competition emits `MatchScheduled` → GameOps creates
  MatchSession, provisions, configures, starts → emits `MatchSessionLive`.
  Competition emits `MatchFinished` → GameOps tears down → emits
  `DeploymentDestroyed`.
- **Provisioning modes** per competition: Auto Before Signup / Auto During
  Signup / Auto Before Start / Static. Static pools are defined at Game level,
  scoped by GameMode. Auto pool sizing:
  `floor(max_participants / team_size / 2)` concurrent matches.
  **Superseded by D-GOP-05/09 (2026-10-05 amendment): no per-competition
  provisioning modes, no pools, no sizing formula; a server is leased per
  match from Spawnpoint shortly before it starts.**
- ~~Tournament trees/match logic remain in LanBrackets (external), integrated
  via webhooks.~~ **Superseded by ADR-0019.**

## Open questions — Resolved (Round 6)

The three questions this ADR originally carried as "resolve before porting"
were resolved in the Round 6 gate review. Kept here as a record, not as open
items:

1. ~~Pool reuse between rounds.~~ **Resolved (Round 6), D-GOP-01: configurable
   per server pool.** This was the user's decision over a single fixed
   policy — the inventory's recommendation was one project-wide default, and
   it was overridden in favour of letting each pool declare its own mode.
   **Fresh-per-match is the default mode.** A pool may instead be configured
   for **reuse mode**, in which case its `MatchHandler` must implement a
   reset hook that returns the server to a clean state between matches —
   reuse mode is not available to a handler that cannot prove it can reset
   itself. `DeploymentStrategyResolver` (Decision, above) reads the pool's
   configured mode; it does not infer one. **Moot since 2026-10-05
   (D-GOP-05/06): GameOps keeps no pools and no reuse mode, Spawnpoint
   leases a fresh server per match, and the resolver and the reset hook
   are gone.**
2. ~~Fallback strategy for failed provisioning.~~ **Resolved (Round 6),
   D-GOP-02: bounded retries with backoff, then hand the match to the
   tournament desk via event.** No static-pool rescue tier exists — the
   inventory's Static provisioning mode (Decision, above) is an organizer's
   deliberate per-competition choice, not an automatic fallback a failed Auto
   deployment silently drops into. A match that exhausts its retries produces
   a signal a human acts on, never a second, unannounced sourcing strategy.
3. ~~Match session failure and heartbeat handling.~~ **Resolved (Round 6),
   D-GOP-03: provider status plus handler heartbeats, both watched.** A
   liveness-threshold breach emits `SessionUnhealthy` for the tournament
   desk. It never triggers automatic mid-match teardown — GameOps raises the
   signal, it does not decide unilaterally that a match is over. Tearing
   down a session that is merely lagging, versus one that is genuinely dead,
   is a judgement call left with the desk.

## Game catalogue ownership — Resolved (Round 6)

**D-GOP-04: GameOps owns games, modes, and server requirements. Competition's
`Discipline` (ADR-0024) references a game by ULID and keeps a name/icon read
model projected from GameOps' events — it does not read GameOps' models
directly (ADR-0004).**

This is the resolution ADR-0024 asked for explicitly: "Where the game
catalogue itself lives is a separate question and is not settled here... it
has to be revisited when `Discipline` is designed." It is hereby answered:
GameOps keeps the catalogue.

ADR-0024's own field-level evidence, however, is not fully satisfied by a
"name/icon read model" and this needs stating plainly rather than glossed
over. ADR-0024 measured that Competition's `DurationEstimator` reads
`avg_match_minutes` and `avg_stage_minutes` directly off the game catalogue,
that `signup_rules` drives Competition's default eligibility tree, and that
`GameMode.team_size` defaults the competition form — none of that is display
data. D-GOP-04's own chosen wording ("owns games/modes/server requirements...
a name/icon read model") reads narrower than what ADR-0024 found Competition
actually needs. Read together: GameOps remains the source of record for
duration hints, eligibility defaults, and mode metadata exactly as ADR-0024
describes; the *read model* Competition projects from GameOps' events must
carry those fields, not only a name and an icon, or the estimator and
eligibility defaults ADR-0024 documented have nowhere to live. This ADR
records the ownership split; it does not shrink the read model's contents
below what Competition was already shown to need.

## Amendment (2026-10-05) — Spawnpoint leases, TMT2 matches, the contract with Competition

Design: `docs/superpowers/specs/2026-10-05-gameops-design.md`. Issues #179,
#114, #115, #33; #303 is superseded. Where this amendment and the text above
disagree, this amendment wins.

- **D-GOP-05 — Spawnpoint is the server provider**, plus a desk action that
  attaches a hand-run server. GameOps keeps no server pools, no reuse mode
  and no node placement: Spawnpoint owns pooling, builds and storage. This
  supersedes the 2026-09-22 `StaticPoolProvider`/Pelican-first ruling, makes
  D-GOP-01 (pool reuse) moot, and supersedes #303.
- **Supersedes the per-competition provisioning modes** (Auto Before Signup,
  Auto During Signup, Auto Before Start, Static) **and the pool-sizing
  formula** of the Decision section: servers are leased per match
  (D-GOP-09). `GameServerProvider` is now `ServerProvider` (D-GOP-06).
- **D-GOP-06 — Contracts.** `ServerProvider` (`acquire`, `status`,
  `credentials`, `release`, plus `leasesLabelled` and `templates` for resync
  and the console) with an optional `RenewsLeases`; `MatchHandler`
  (`configure`, `state`, `abort`, `parseWebhook`). Dropped: `start` (TMT2
  starts on create), `getResult` (the webhook carries it), the `reset` hook
  (no reuse) and `DeploymentStrategyResolver` (always 1:1). The handler is
  chosen by the typed `Game.engine`.
- **D-GOP-07 — Connections are encrypted per-brand rows** (D-BATCH-7,
  ADR-0028), one per brand and kind. Spawnpoint's single webhook URL is
  verified against every configured brand secret, and the matching brand
  must equal the lease's `konventix.brand-id` label.
- **D-GOP-08 — Sporting configuration stays in Competition.** The
  discipline holds `game_mode` and `map_pool`; `best_of` stays on the stage.
  `MatchScheduled` carries `bestOf`, `mapPool` and `entrantNames` as
  additive scalars; GameOps only translates them into TMT2 election steps.
- **D-GOP-09 — Lead-time acquisition.** A scheduler tick leases a server
  `lead_minutes` (per mode, default 10) before `scheduled_at`; the desk can
  start one at once.
- **D-GOP-10 — Event contract.** `GameCatalogued`/`GameRetired`,
  `MatchSessionLive` (with `serverPassword` and `tvPort`),
  `MatchSessionFailed` with a reason (folding in `DeploymentProvisioningFailed`),
  `SessionUnhealthy`/`SessionRecovered`, `MatchSessionResultReported`
  (renamed: Competition owns a `MatchResultReported`), `DeploymentDestroyed`
  without `returned_to_pool`.
- **D-GOP-11 — `MatchCancelled` is a Competition contract event**, emitted
  for redraws, emptied slots, voids that re-announce (cancel first, then
  announce) and cancelled competitions, and only for matches Competition
  announced (`competition_matches.announced_at`).
- **D-GOP-12 — Results.** TMT2's `MATCH_END` becomes
  `MatchSessionResultReported` and the lease is released at once. Competition
  records it as a handler result (D-CMP-11) only while the match is
  `scheduled` or `live`; otherwise it writes a history note for the desk.
- **D-GOP-13 — Failure handling.** Two allocation retries (30 s, 2 min), then
  `MatchSessionFailed(provisioning_failed)` to the desk (D-GOP-02). Missing
  Steam accounts fail the session with a "configure anyway" action. A lease
  expiring or failing mid-match stops the TMT2 match first, then fails the
  session (`lease_expired`, `server_lost`). A match stopped in TMT2
  (`MATCH_STOP`) releases the lease and fails the session (`handler_lost`).
  No handler sign for 10 minutes emits `SessionUnhealthy`; nothing is ever
  torn down automatically after `live` (D-GOP-03).
- **D-GOP-14 — Webhook authentication.** Spawnpoint by HMAC over the raw
  body plus a dedupe table; TMT2 by a random per-session token sent back in
  a header, stored hashed, dead once the session is terminal. A ULID in the
  URL authenticates nothing.
- **D-GOP-15 — ADR-0015 throughout GameOps.** Every write an
  `AuthorizingAction` through the dispatcher, every console read a `Query`,
  no `Gate::authorize` in GameOps controllers, named system actors for
  non-HTTP entry points; enforced by an architecture test.
- **D-GOP-16 — Connection details** (host, port, server password) go to the
  match's roster members on "Next games" and the match page, and to the
  desk.
- **D-GOP-17 — Idempotency key** `konventix-<sessionId>-<attempt>`; labels
  `konventix.match-id`, `konventix.session-id`, `konventix.brand-id`.

The "Game catalogue ownership" section above stands as narrowed by ADR-0062:
the catalogue event carries identity and modes only (name, slug, icon,
engine, modes with a suggested team size), and Competition projects a picker
from it (`competition_game_catalogue`).
