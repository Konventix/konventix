# GameOps review: runtime lifecycle and operational risk (RUN)

Part of the [GameOps architecture review](README.md). Tree: tag `v0.44.2` (production). Paths are relative to the tree.
GameOps paths are shortened: `src/…` = `app-modules/game-ops/src/…`, `res/…` = `app-modules/game-ops/resources/js/…`.
Read only. "Verified" means I read the code path end to end. "Suspected" means it depends on runtime behaviour I could not see (Laravel internals, TMT2/Spawnpoint behaviour, load).

---

## 1. As built

### 1.1 The life of a session and its server

```
Competition                GameOps (Actions under row locks; jobs call out, never inside a transaction)            External
─────────────              ─────────────────────────────────────────────────────────────────────────            ────────
MatchScheduled ──► UpsertMatchSession ── engine manual? → no session at all (D-GOP-28)
                     │ sides/pool problem → failed(configure_failed) at announce
                     ▼
                  [waiting] ◄─ game-ops:tick (1/min): scheduled_at − mode.lead_minutes ≤ now ≥ now − 60 min floor
                     │ AcquireServer (also desk "Start", Retry, ConfigureAnyway w/o server)
                     ▼        always Deployment(provider=spawnpoint, requested)
               [provisioning] ── RequestLease job ──────────────────────────────► POST /v1/leases (Spawnpoint)
                     │   fail → RecordAllocationFailed: 2 more keys (30 s, 120 s) → failed(provisioning_failed)
                     │   Spawnpoint webhook │ reconcile 1/min │ resync 5/min ──► ApplyLeasePhase(phase)
                     ▼ Ready (or desk AttachManualServer from waiting/provisioning/failed)
               [configuring] ── ConfigureMatch job (3 tries 5/20/60 s, WithoutOverlapping 300 s)
                     │   Steam ids missing → failed(missing_game_accounts)   (server kept)
                     │   GET credentials (Spawnpoint) or manual_secrets ──────► Spawnpoint
                     │   GET /api/matches?passthrough (reuse) / POST /api/matches ► TMT2
                     ▼ MarkSessionLive (token hash, deployment in_use)  → MatchSessionLive
                  [live] ◄── TMT2 webhooks (progress, chat, MAP_END) ◄────────────── TMT2
                     │   reconcile: TMT2 probe; 2× 404 → failed(handler_lost); 10 min silence → unhealthy flag
                     │   reconcile: lease 404/Expired/Failed → abort TMT2 match, failed(lease_expired|server_lost)
                     │   MATCH_STOP → failed(handler_lost) + release
                     ▼ MATCH_END → RecordHandlerReport → MatchSessionResultReported, release
                  [ended]            MatchFinished → EndSession (never-live → cancelled)
                  [cancelled]        MatchCancelled / desk Abandon → CancelSession, release, abort
                  [failed] ── desk: Retry (release + new Spawnpoint lease), Attach manual server,
                                    Configure anyway (missing accounts only), Release, Abandon
                              reconcile: reclaim the server after 30 min if the session was never live
```

### 1.2 Who moves a session

| Transition                                                                                   | Code path (actor)                                                                                                                                                                       |
| -------------------------------------------------------------------------------------------- | --------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| (new) → waiting, terminal → waiting (reopen), failed → waiting (announce-time failure fixed) | `UpsertMatchSession` (system `game-ops:match-scheduled`), `src/Actions/UpsertMatchSession.php:92-115`                                                                                   |
| waiting/failed → provisioning                                                                | `AcquireServer` (lead tick, desk Start, `RetrySession`, `ConfigureAnyway`), `src/Actions/AcquireServer.php:58`                                                                          |
| waiting/provisioning/failed → configuring                                                    | `ApplyLeasePhase::ready` `src/Actions/ApplyLeasePhase.php:146-151`, `AttachManualServer` `:95-97`, `ConfigureAnyway` `:53-56`                                                           |
| configuring → live                                                                           | `MarkSessionLive` `src/Actions/MarkSessionLive.php:50`                                                                                                                                  |
| live → ended                                                                                 | `RecordHandlerReport` (MATCH_END) `:122`, `EndSession` (MatchFinished) `:53`                                                                                                            |
| * → failed                                                                                   | `FailSession`, called by `RecordAllocationFailed`, `ConfigureMatch`, `ApplyLeasePhase::ended`, `RecordHandlerMiss`, `RecordHandlerReport` (stop), `ReleaseServer`, `UpsertMatchSession` |
| * → cancelled                                                                                | `CancelSession` (MatchCancelled, desk Abandon, `EndSession` of a never-live session)                                                                                                    |

The session state machine is genuinely central: one table (`src/Enums/MatchSessionState.php:34-44`), one mover (`src/Sessions/SessionTransitions.php:17-24`), one lock order (`src/Actions/Concerns/LocksSessions.php`). The deployment state machine is not (RUN-12).

### 1.3 Timers and knobs that decide runtime behaviour

| Knob                                               | Value                                                                                    | Where                                                                       |
| -------------------------------------------------- | ---------------------------------------------------------------------------------------- | --------------------------------------------------------------------------- |
| lead time                                          | per mode, default 10 min                                                                 | `game_ops_game_modes.lead_minutes`                                          |
| lead floor (no auto start for sessions older than) | 60 min                                                                                   | `config/game-ops.php` `lead_floor_minutes`, `src/Sessions/LeadFloor.php:23` |
| allocation retries                                 | 2 more keys after 30 s, 120 s                                                            | `config/game-ops.php` `acquire_retries`, `acquire_retry_delays`             |
| job tries / backoff                                | 3, 5/20/60 s (every provider job)                                                        | `src/Jobs/*`                                                                |
| HTTP                                               | connect 3 s, read 10 s                                                                   | `Tmt2MatchHandler.php:595-596`, `SpawnpointToken::timeoutSeconds()`         |
| unhealthy flag / alert                             | 10 min / +10 min                                                                         | `config/game-ops.php`, `konventix.rules.yaml:320-327`                       |
| handler lost                                       | 2 consecutive TMT2 404 probes                                                            | `src/Actions/RecordHandlerMiss.php:44-49`                                   |
| reclaim held server of a never-live failed session | 30 min                                                                                   | `ReconcileCommand.php:280-291`                                              |
| resume a lost job                                  | 10 min                                                                                   | `ReconcileCommand.php:302-327`                                              |
| lease TTL / renewal                                | mode TTL (default 7200 s); renew when `in_use` and < 30 min left, capped at template max | `ReconcileCommand.php:157-203, 263-272`                                     |
| game-ops queue                                     | 2 workers in production, `timeout` 60                                                    | `config/horizon.php:263-269, 302-304`                                       |

### 1.4 What is solid (so the findings are read in proportion)

- External calls never run under a row lock; every Action re-reads state under `lockForUpdate()` and is idempotent against replays (webhooks, reconcile, resync all end in `ApplyLeasePhase`).
- Lease leaks are covered three times: `ReleaseLease` job, the reconcile re-queues `releasing` (`ReconcileCommand.php:251-258`), the resync releases any labelled lease no open deployment owns (`ResyncCommand.php:137-170`). A lease created by a timed-out POST after the desk cancelled is caught by the resync.
- TMT2 configure is idempotent across lost answers (match lookup by `passthrough`, reuse on the same server, abort of strays, `Tmt2MatchHandler.php:81-215`).
- Secrets hygiene is careful (RUN-15).
- Desk races ("two people press at once") are handled as a toast, not a 500 (`src/Sessions/DeskActions.php:59-72`); desk actions never call out synchronously.

---

## 2. Findings

### RUN-01 The CS2 automation path has never run end to end against real TMT2, and the TMT2→Konventix direction is untested and unwatched

- **Severity:** high (the #1 before-SX31 item). **Category:** ops risk. **Verified** (code and TODO); the real-world outcome is unknown.
- **Evidence:**
    - `app-modules/game-ops/TODO.md:19-25` still open: "Tournament lead's review of the desk hand-off paths on dev" and "Verify TMT2's `POST /api/matches` bearer handling and an empty-body `state` answer against a real TMT2 (the handler is tested against its documented API only)". `git log --grep tmt2` shows no staging/prod match run.
    - "Test connection" for TMT2 only checks Konventix→TMT2: `Tmt2MatchHandler.php:397-410` (`GET /api/matches`). Nothing tests that TMT2 can reach `webhook_base_url`, which silently falls back to `app.url`: `src/Sessions/HandlerWebhookUrl.php:19` (`$tmt2->secret('webhook_base_url') ?? (string) config('app.url')`). In-cluster delivery also needs the chart's `networkPolicy.extraIngress` for namespace `tmt2` (`docs/operations.md`, "The webhook URL to give Spawnpoint").
    - There is a silence alert for Spawnpoint webhooks but none for TMT2 webhooks: `contrib/observability/alerts/konventix.rules.yaml:291-340` (ProvisioningFailing, WebhookRejected, SpawnpointSilent, SessionsUnhealthy, ChatRelayFailing).
- **Impact:** if the webhook path is broken, everything _looks_ fine during play: the session goes live on TMT2's create answer, the one-minute probe keeps it healthy while TMT2 lists the match as running (`ReconcileCommand.php:113-114`). Results then never arrive; the session only turns "Server not responding" 10 min after TMT2 lists `FINISHED` (RUN-05), the alert 20 min after. Chat from the game never reaches the room. Every bracket advance becomes a manual desk entry, and nobody is told why.
- **Recommendation:** before the 11-18 freeze, one dress-rehearsal BO1 on production: real catalogue or Spawnpoint server, real TMT2, through veto → MATCH_END → bracket advance → server released. Watch `konventix_game_ops_webhooks_total{source="tmt2",outcome="accepted"}` rise. After SX31: a `TMT2Silent` alert (live sessions > 0 and no accepted TMT2 webhook for 15 min), and a "webhook self-test" on the TMT2 card (create a throwaway match with a webhook to Konventix, or at least resolve and reach `webhook_base_url` from the cluster).

### RUN-02 A single 404 on a lease status read aborts a running match

- **Severity:** high when SX31 uses Spawnpoint servers. **Category:** correctness risk. **Verified.**
- **Evidence:**
    - Any 404, whatever its body or content type, is accepted as "gone": `src/Servers/Spawnpoint/SpawnpointClient.php:59` (`$response->successful() || in_array($response->status(), $accept, true)`) and `src/Servers/Spawnpoint/SpawnpointDriver.php:73-77` (`return $response->status() === 404 ? null : …`).
    - The reconcile reads every held lease every minute (`ReconcileCommand.php:138-155`) and hands `null` to `ApplyLeasePhase`, whose `vanished()` (`src/Actions/ApplyLeasePhase.php:200-205`) treats a `ready`/`in_use` deployment as `Expired`. `ended()` then queues `AbortHandlerMatch` (`:188`) and fails the session `lease_expired` (`:192`).
    - The other observers are more careful: the resync calls a missing lease "one observation" and confirms it (`ResyncCommand.php:118-134`); TMT2 needs two misses in a row (`RecordHandlerMiss.php:44-49`). The lease path needs one.
- **Impact:** an ingress default-backend 404 for `spawnpoint-api.example.org` while Spawnpoint's Ingress is recreated (Fleet/Helm redeploy), or any Spawnpoint bug that answers 404 for an existing lease, stops every live Spawnpoint-hosted match within a minute. The desk's "Retry" then starts a fresh server and a fresh TMT2 match from 0:0 (RUN-14). A future provider driver inherits the same "one 404 = dead" rule from `ApplyLeasePhase`.
- **Recommendation:** before SX31 (no code): change freeze for Spawnpoint and its ingress during the event. After: treat a 404 as proof only if it is Spawnpoint's problem+json `lease-not-found` (or two consecutive 404s, like handler misses), and never as `expired` while the stored `expires_at` is still in the future.

### RUN-03 Desk "Start", "Retry" and "Configure anyway" are hard-wired to Spawnpoint, also for sessions that run on catalogue servers

- **Severity:** high if SX31 runs CS2 mostly on catalogue servers or without a prod Spawnpoint connection; medium otherwise. **Category:** ops risk (deliberately less generic, see below). **Verified.**
- **Evidence:**
    - Every automatic or desk acquisition creates a Spawnpoint deployment: `src/Actions/AcquireServer.php:77` and `src/Actions/RecordAllocationFailed.php:81` (`'provider' => DeploymentProvider::Spawnpoint`).
    - `RetrySession` releases whatever the session holds (also a catalogue server or a perfectly good ready lease) and calls `AcquireServer`: `src/Actions/RetrySession.php:50, 64`. `ConfigureAnyway` without a ready server goes the same way: `src/Actions/ConfigureAnyway.php:62`.
    - The reclaim releases a failed never-live session's server after 30 min, catalogue servers included (`ReconcileCommand.php:231-238, 280-291`), so "Configure anyway" after 30 min also lands on Spawnpoint.
    - The buttons ignore which connections exist: `src/Sessions/DeskAffordances.php:29-33`. With no Spawnpoint connection the request fails non-retryably: `src/Jobs/RequestLease.php:78-82`, and `KonventixGameOpsProvisioningFailing` fires (`konventix.rules.yaml:291-298`).
    - A configure failure caused by a TMT2 outage has no "configure again on this server" button: Configure anyway is offered only for `missing_game_accounts` (`DeskAffordances.php:32-33`, `ConfigureAnyway.php:45`).
- **Deliberate?** Yes: D-GOP-05 ("Spawnpoint is the server provider, plus a desk action that attaches a hand-run server") and D-GOP-02 ("No static-pool rescue tier"). D-GOP-18 later made catalogue servers first-class for join links and status, but not for provisioning.
- **Impact at SX31:** without a prod Spawnpoint connection (memory 2026-11-08: "Konventix prod ↔ Spawnpoint prod connection not set up yet") every CS2 match fails `provisioning_failed` at lead time, the desk badge says "No game server", the alert fires once per match, and the desk must attach a catalogue server by hand. With Spawnpoint capped at 4 replicas (memory), any round with more than 4 parallel matches goes the same way after three allocation attempts. Pressing the natural button, "Retry", throws away the catalogue server the desk had attached. For the next game (Valorant, Trackmania) with servers that are not on Spawnpoint, the whole automatic path is unusable; only the desk path works.
- **Recommendation:** before SX31: decide per competition "Spawnpoint or catalogue"; brief the desk: on catalogue servers use **Attach manual server** (also to try again), never Retry/Start; attach before the lead time if there is no Spawnpoint connection; tell on-call that ProvisioningFailing will fire per match in that setup. After SX31: make Retry cause-aware (reconfigure on the held ready deployment after `configure_failed`/`handler_lost`) and provider-aware (retry on the same catalogue server); if catalogue servers are to be allocated automatically, that is a new decision that revisits D-GOP-02/05.

### RUN-04 A match announced with an old time never gets a server and nobody is told

- **Severity:** high (LANs run late). **Category:** ops risk. **Verified.**
- **Evidence:**
    - The lead tick skips `waiting` sessions scheduled more than 60 min ago: `src/Console/LeadTickCommand.php:47-58`, `src/Sessions/LeadFloor.php:23` (default 60).
    - Competition announces a match whose last side arrives with the _stored_ time the desk set before the previous round was decided: `app-modules/competition/src/Actions/ScheduleMatch.php:146-155`, called from `AdvanceBracket.php:109`; a void-and-replay does the same (`CorrectMatchResult.php:424`).
    - "Too late for automatic start" is shown only on the GameOps session detail page (`res/pages/admin/game-ops/sessions/Show.vue:128-133`, `src/Data/SessionDetailData.php:112`). The tournament desk's badge knows only failures and `unhealthy` (`app-modules/competition/resources/js/components/admin/desk/MatchBoard.vue:54-66`); `waiting` is not a failure, so no badge, no alert, no metric beyond `game_ops_sessions{state="waiting"}`.
- **Impact:** with "schedule all at" round times and a schedule that slips by more than an hour (normal at a LAN at night), every match of the next rounds stays `waiting` with no server, while the bracket shows it as scheduled. The desk only finds out when teams complain.
- **Recommendation:** before SX31 (env only): set `GAME_OPS_LEAD_FLOOR_MINUTES=0` (or a day) on production for the event; the floor exists for switching the module on late (#424), which will not happen during SX31. Otherwise brief the desk to re-time a round when it runs late (a reschedule re-announces with the new time). After: apply the floor only to sessions created before the module was switched on, and badge "no server yet" on the desk when `now > scheduled_at` and the session is still `waiting`/`provisioning`/`configuring` (RUN-08).

### RUN-05 The probe sees a finished match but leaves the result to a webhook that may never come

- **Severity:** medium. **Category:** dysfunctional (polling/callback mismatch). **Verified.**
- **Evidence:**
    - TMT2's `GET /api/matches/{id}` is read every minute and `FINISHED`/`isStopped` is recognised (`Tmt2MatchHandler.php:286-302`), but a finished match is "neither" a sign of life nor a miss (`ReconcileCommand.php:113-121`); the only consequence is the unhealthy flag 10 min later (`:130-134`).
    - The contract has no way to read a result: `src/Matches/MatchHandler.php:13-16` ("results arrive by webhook, so there is no getResult", D-GOP-06).
    - A MATCH_END that reaches a session that is not `live` (e.g. `failed` after `handler_lost`) is parked: `src/Actions/RecordHandlerReport.php:78-88`, and the console shows only a count, not the score: `Show.vue:256-262` (":count reports arrived after the session had ended and changed nothing").
    - The desk label for the resulting flag is "Server not responding" (`MatchBoard.vue:56`), although the server is fine and the match is over. The runbook knows (`docs/operations.md:4225-4238`, "Check the result in TMT2 and record it").
- **Impact:** one lost MATCH_END (Konventix pod restart, ingress hiccup, Valkey unavailable at dispatch, `Tmt2WebhookController.php:113`) costs 10-20 min plus a manual entry from TMT2's UI, with a misleading badge. Whether TMT2 retries webhooks is unknown (open question 2). Every future handler would face the same gap.
- **Recommendation:** after SX31: on `finished`, build the `MatchEnd` report from the same GET body (TMT2 lists `matchMaps` and the team scores) and run it through `RecordHandlerReport`, or add `result()` to `MatchHandler`; show late reports' scores on the session page; label the flag "No word from the match tracker" and, when TMT2 says finished, "Finished in TMT2, result missing". Before SX31: brief the desk.

### RUN-06 The result and the go-live reach Competition at most once

- **Severity:** medium. **Category:** correctness risk. **Suspected** (needs an infrastructure exception in a Competition listener).
- **Evidence:**
    - Cross-module events are delivered synchronously after commit: `app-modules/platform/src/Authorization/AfterCommit.php:27-41`; Competition's listeners are plain `Event::listen` (`app-modules/competition/src/Providers/CompetitionServiceProvider.php:769-780`). `RecordReportedResult` catches only domain exceptions.
    - If it throws (deadlock, lock timeout with a desk lane editing the same match), `HandleHandlerWebhook` retries (`src/Jobs/HandleHandlerWebhook.php:35`), but the session is already `ended`, so the replay is parked under `late_reports` (`RecordHandlerReport.php:78-88`) and `MatchSessionResultReported` is never emitted again.
    - Same for go-live: `ConfigureMatch.php:208-218` rethrows after `MarkSessionLive` committed; the retry stops at `ConfigureMatch.php:117` (state is `live`). Competition never gets `MatchSessionLive` (no connect line for the players).
- **Impact:** rare, but silent: GameOps says `ended`, Competition's match stays open with no badge.
- **Recommendation:** after SX31: on a replayed MATCH_END for an `ended` session whose stored result matches, re-emit `MatchSessionResultReported` (Competition already recognises redeliveries); or deliver GameOps' cross-module events through queued listeners with retries (an outbox).

### RUN-07 The reclaim rule is keyed on the session, so a retried session can hold a server until its TTL runs out

- **Severity:** medium. **Category:** ops risk (lease leak, bounded). **Verified.**
- **Evidence:** reclaim requires `whereNull('live_at')` (`ReconcileCommand.php:284`); `RetrySession` resets the token, match id and misses but not `live_at` (`RetrySession.php:56-61`), nor do `AcquireServer` or `FailSession`. Renewal only touches `in_use` (`ReconcileCommand.php:267`).
- **Impact:** a session that was live once, lost its server, was retried and then failed again (TMT2 down, missing accounts) keeps the new server until the lease TTL (default 7200 s) expires; a catalogue server stays "in use by …" until the desk acts or the match is finished. With 4 Spawnpoint replicas that is a quarter of the capacity.
- **Recommendation:** decide reclaim per deployment ("this server never reached `in_use`") instead of per session. Low effort.

### RUN-08 Stuck-but-not-failed sessions have no deadline, no desk badge and no alert

- **Severity:** medium. **Category:** ops risk. **Verified** (code); durations depend on Spawnpoint (open question 3).
- **Evidence:**
    - `provisioning` with a lease that stays `Pending`/`Allocating` has no Konventix-side deadline: `ApplyLeasePhase.php:124-129` only records `allocating`; the failure comes only when Spawnpoint fails the lease.
    - `configuring` after a worker timeout: the retried `ConfigureMatch` meets its own overlap lock and is dropped, not failed (`ConfigureMatch.php:110`, `dontRelease()->expireAfter(300)`); the reconcile pushes it again only after `resume_after_minutes` (10) of `updated_at` silence (`ReconcileCommand.php:323-327`). Worst case of one attempt: credentials, list, POST/PATCH at 13 s each ≈ 52 s against Horizon's `timeout` 60 (`config/horizon.php:268`) (suspected).
    - `waiting` past the floor: RUN-04.
    - Alerts cover only `provisioning_failed`, rejected webhooks, Spawnpoint silence, unhealthy and chat (`konventix.rules.yaml:291-340`). `game_ops_provider_calls_total{provider,outcome}` exists (`src/Metrics/GameOpsMetrics.php:38`) but no rule watches TMT2 or Spawnpoint being unreachable. "Needs the desk" is the `failed` label only (`res/lib/labels.ts:18`).
- **Impact:** at 2 a.m. the desk sees a scheduled match without a badge; the GameOps list shows `provisioning`/`configuring`; on-call sees nothing until a session fails or turns unhealthy, 10-20 min later.
- **Recommendation:** after SX31: one gauge of sessions past `scheduled_at` that are not `live` (by state) plus an alert; a desk badge "No server yet" for the same condition; an alert on `rate(game_ops_provider_calls_total{outcome=~"unreachable|server_error"}[5m])` per provider.

### RUN-09 Lifecycle, every TMT2 webhook and all chat relays share one queue with two workers

- **Severity:** medium-low. **Category:** ops risk. **Suspected** (load-dependent).
- **Evidence:** all GameOps jobs are on `game-ops` (`onQueue('game-ops')` in every job, e.g. `src/Jobs/RelayChatLine.php:50`, `RelayServerChatLine.php:51`, `HandleHandlerWebhook.php:45`, `ConfigureMatch.php:82`); production runs 2 processes (`config/horizon.php:302-304`). Every TMT2 event, including each chat line and MATCH_UPDATE, is one job (`Tmt2WebhookController.php:113`); an outbound match-room line is a TMT2 rcon call with a 10 s read timeout and one retry (`RelayChatLine.php:91-95`); Minecraft `tellraw` has 3 s; fun-server log checks run every 5 min (`AssertCs2LogAddressesCommand`). The GameOps scheduler commands run in the foreground with sequential calls (`src/Providers/GameOpsServiceProvider.php:175-198`, no `runInBackground`).
- **Impact:** a slow TMT2 rcon or a dead Minecraft RCON during a chatty evening holds both workers; `ConfigureMatch`, `RequestLease` and the MATCH_END job wait behind chat.
- **Recommendation:** before SX31: watch Horizon wait time for `game-ops` during the rehearsal. After: a separate `game-ops-chat` queue and supervisor, so chat can never delay a match start or a result.

### RUN-10 A cloned database next to production releases production's servers

- **Severity:** medium (conditional). **Category:** ops risk. **Verified**, documented and deferred.
- **Evidence:** the resync releases every live lease labelled with the brand that no open deployment of _its own_ database owns: `ResyncCommand.php:137-170`; brands keep their ULIDs in a restored copy. `docs/operations.md` "Cloned instances and one Spawnpoint" warns; the instance label is deferred (#424).
- **Impact:** if staging is a restore of production (a restore rehearsal ran in November) and its GameOps Spawnpoint connection points at production Spawnpoint, staging's resync releases every production lease every five minutes during SX31.
- **Recommendation:** before SX31: check staging's and dev's Spawnpoint connection rows (base URL, credentials). After: an instance label on leases (`konventix.instance`), and the resync ignores leases of other instances.

### RUN-11 Missing Steam accounts surface only after a server was leased, minutes before the match

- **Severity:** medium. **Category:** ops risk. **Verified.**
- **Evidence:** the pool and the sides are checked at announce (`UpsertMatchSession.php:96-114`), the Steam ids only in `ConfigureMatch` (`ConfigureMatch.php:158-167`, `spec()` from `:245`, `where('provider', 'steam')` at `:251`). Coverage ("4/5 linked") is only on the session detail page (`src/Data/SessionDetailData.php:66-90`). The held server is reclaimed after 30 min (`ReconcileCommand.php:280-291`), after which Configure anyway re-leases (RUN-03).
- **Impact:** with casual LAN players, many matches stop at "Steam accounts missing" at lead time; the desk has to click Configure anyway per match, and within 30 min. For the next engine (a game whose accounts are not Steam) the check is in the wrong place altogether.
- **Recommendation:** before SX31: `requires_linked_provider` on the CS2 discipline, Steam linking at check-in, desk briefing. After: compute coverage at announce and show it as a warning badge early; a per-competition "start without missing players" default.

### RUN-12 The deployment state machine has no guard

- **Severity:** low. **Category:** anti-pattern. **Verified.**
- **Evidence:** the lifecycle exists only as a docblock (`src/Enums/DeploymentState.php:8-15`); states are written with raw `forceFill` in eight places: `AcquireServer.php:79`, `AttachManualServer.php:91`, `RecordLeaseRequested.php:42`, `ReleaseDeployment.php:48`, `ApplyLeasePhase.php:129, 136`, `MarkSessionLive.php:65`, `RecordAllocationFailed.php:57`, `RecordDeploymentReleased.php:50`. "Current deployment" is defined three times (`src/Models/MatchSession.php:138-147`, `src/Queries/SessionsQuery.php` and again in SQL in `src/Metrics/GameOpsGauges.php`).
- **Impact:** correct today because each writer re-checks under the lock; a second provider driver (another fleet API) would have to rediscover every rule.
- **Recommendation:** `DeploymentState::canTransitionTo()` plus `DeploymentTransitions::move()`, like the session.

### RUN-13 The job layer picks connection kinds and the account provider by name

- **Severity:** low (for runtime; the model reviewer goes deeper). **Category:** misleading generality. **Verified.**
- **Evidence:** the resolvers are keyed generically (`ServerProviderResolver` by connection kind, `MatchHandlerResolver` by engine; `GameOpsServiceProvider.php:237-243`), but the jobs decide which connection to hand them: `BrandConnections::spawnpoint()` in `RequestLease.php:76`, `HandleLeaseChanged.php:74`, `ReleaseLease.php:64`, `ReconcileCommand.php:140, 159`, `ConfigureMatch.php:308`; `BrandConnections::tmt2()` in `ConfigureMatch.php:139`, `ReconcileCommand.php:106`, `AbortHandlerMatch.php:52`, `Tmt2MatchHandler.php:333`. Steam is hard-coded in `ConfigureMatch.php:251` and `RecordHandlerReport.php:174`; the webhook route is `tmt2/{session}` (`routes/api/game-ops.php:29`).
- **Impact:** a second match handler (Valorant through another tracker, Trackmania through a plugin) would be handed the TMT2 connection and Steam ids; the reconcile would probe it with TMT2's connection.
- **Recommendation:** let the handler declare its connection kind and account provider (`MatchHandler::connectionKind()`, `::accountProvider()`), and resolve the connection from that.

### RUN-14 A lost server mid-match means a replay from 0:0, and the TTL cap decides how long a match may run

- **Severity:** low (known, out of scope). **Category:** ops risk. **Verified.**
- **Evidence:** a desk Retry or manual attach aborts the old TMT2 match and creates a new one (`RetrySession.php:54`, `AttachManualServer.php:101-103`); TODO backlog "Restore TMT2 round backups onto the replacement server after `lease_expired`". Renewal is capped at the template's `maxTTLSeconds` (`ReconcileCommand.php:170-181`); the console warns via `src/Sessions/ServerTimeLimit.php`.
- **Recommendation:** before SX31: check the CS2 template's `maxTTLSeconds` against a long BO3 with pauses (3.5 h or more), and brief the desk that "Server time ran out" restarts the match.

### RUN-15 Secrets: mostly sound, three soft spots

- **Severity:** low. **Category:** ops risk. **Verified.**
- **Holds:** manual secrets are encrypted, hidden and wiped on release (`src/Models/Deployment.php:55, 73`, `RecordDeploymentReleased.php:50`); Spawnpoint credentials live only in the job's memory (`ConfigureMatch.php:293-325`); jobs carry ids; TMT2 failures never quote a body (`Tmt2MatchHandler.php:549-597`); the webhook token is stored hashed and rotated per configure; Telescope drops webhook bodies (`app/Providers/ObservabilityServiceProvider.php:360`).
- **Soft spots:** the fun-server CS2 log secret is in the URL path (`routes/api/game-ops.php:33`), so it lands in ingress access logs; the TMT2 session token stays valid while the session is `failed` (only terminal answers 410, `Tmt2WebhookController.php:63-65`), which is what parks late reports (RUN-05); the RCON password is also stored by TMT2 itself (outside Konventix).
- **Recommendation:** after SX31: exclude `/api/game-ops/webhooks/cs2-log/` from ingress access logs or log the path without its last segment.

### RUN-16 The `manual` engine (D-GOP-28) is respected by every GameOps runtime path; the residue is outside the runtime

- **Severity:** low. **Category:** misleading generality (residue). **Verified.**
- **Holds:** no session is created (`UpsertMatchSession.php:79-81`); every handler call site is null-safe: `ConfigureMatch.php:128-135` (fails with a clear note), `Tmt2WebhookController.php:74-79` (404), `ReconcileCommand.php:107-110` (skips the probe), `AbortHandlerMatch.php:54-58`, `SayInMatch.php:33-35`; `SaveGame::guardEngine` refuses the switch while sessions are open (`SaveGame.php:129-146`). Catalogue servers (Minecraft status, chat) depend on `ServerKind`, not on the engine, so Minecraft Varo keeps its status and chat without sessions.
- **Residue:**
    - A manual game's modes still require a Spawnpoint template, TTL and lead minutes (`src/Data/GameModeInput.php:26-31`): dummy values for a table-tennis or Varo mode.
    - Competition decides "no game-server results" by the engine string in Vue (`app-modules/competition/resources/js/components/admin/DisciplineIdentityCard.vue:29-33`, `!== 'manual'`), not by a projected capability; a second non-server engine needs that literal changed.
    - Switching a game `manual` → `cs2` mid-event leaves already-announced matches without sessions (sessions are only made on `MatchScheduled`, no backfill).
    - `RetireGame` leaves open sessions running; the lead tick still leases for a retired game (`RetireGame.php:37`, `LeadTickCommand.php:52-58`).
    - If a manual-engine session ever existed live, the reconcile would flag it unhealthy after 10 min (`ReconcileCommand.php:128-134`); unreachable today because of the guard.
- **Recommendation:** after SX31: make the provisioning fields optional when the engine has no server control; project `controlsServers` to Competition's catalogue entry instead of the string.

### RUN-17 The tournament desk's badge does not lead to the action

- **Severity:** low. **Category:** ops risk. **Verified.**
- **Evidence:** the badge is a label only (`MatchBoard.vue:54-66, 242-251`); the buttons live on `/admin/game-ops/sessions/{id}` with capability `game-ops.operate-sessions`; no link or session id reaches the desk view (no `game-ops/sessions` reference in `app-modules/competition/resources/js`).
- **Impact:** at 2 a.m. the desk has to open another console, search the session by team name and open it.
- **Recommendation:** a deep link from the badge to the session page (the session id is already on `competition_match_servers.match_session_id`).

### RUN-18 Configuration-only failure modes that look like bugs on event day

- **Severity:** low each. **Category:** ops risk. **Verified** (code); prod state unknown.
- **Evidence:**
    - Status probes refuse private addresses unless `GAME_OPS_STATUS_ALLOW_CIDRS` lists them (`config/game-ops.php`, `src/Status/ProbeAddress.php:65`): all SX31 servers would read "unknown". Status is display-only, join links are not gated on it (`src/Servers/EventServersPage.php:81-109`).
    - Catalogue servers are probed only while their event's `EventSummary` is `published`/`running` (`src/Servers/ServerTargets.php:111-115`); the 0.43.0 deploy step `event:replay-details --with-state` must have run on prod.
    - A Minecraft server's competition (where its chat goes) can be set only through the token API (`res/components/admin/StaticServerDialog.vue:68`).
    - TMT2's `webhook_base_url` falls back to `app.url` (RUN-01).
- **Recommendation:** put these on the SX31 pre-flight list below.

---

## 3. Before SX31 (2026-11-20), ranked

Only real risks; all but the last need no code.

1. **Dress rehearsal on prod (RUN-01).** One real BO1 through TMT2: veto, MATCH_END, bracket advance, server back. Confirm `game_ops_webhooks_total{source="tmt2",outcome="accepted"}` increases and the connect line appears for the players. If it fails, the fallback is known: desk enters results by hand.
2. **Decide the CS2 server plan and brief the desk (RUN-03, RUN-11, RUN-14, RUN-05).** Spawnpoint (prod connection set up? 4 replicas?) or catalogue servers. Desk card: catalogue → "Attach manual server" (also to retry), never Retry/Start; "Steam accounts missing" → Configure anyway within 30 min; "Server not responding" after a match → read the result in TMT2 and enter it; "Server time ran out" → the match restarts. Tell on-call that `KonventixGameOpsProvisioningFailing` fires per match if there is no Spawnpoint connection.
3. **`GAME_OPS_LEAD_FLOOR_MINUTES=0` on prod for the event (RUN-04)**, or the desk re-times late rounds.
4. **If Spawnpoint is used: change freeze on Spawnpoint and its ingress during the event (RUN-02).** One 404 aborts every live Spawnpoint match.
5. **Check staging/dev GameOps connections do not point at prod Spawnpoint (RUN-10).**
6. **Pre-flight config (RUN-18):** `GAME_OPS_STATUS_ALLOW_CIDRS` on prod, EventSummary replay done, firewall 25565 (or MC on an allowed port), each Minecraft server's `competitionId` via the API, TMT2 `webhook_base_url` set explicitly, NetworkPolicy `extraIngress` for `tmt2`, the CS2 template's `maxTTLSeconds`.
7. **Watch the `game-ops` queue during the rehearsal (RUN-09).** If waits appear, raising `maxProcesses` is a one-line change in `config/horizon.php:302-304`, but it is code under the freeze.

## 4. After SX31

RUN-02 (two-observation 404), RUN-05 (ingest the result by polling), RUN-06 (re-emit on replay), RUN-07 (reclaim per deployment), RUN-08 (stuck gauge, desk badge, provider alerts, TMT2-silent alert), RUN-03 (cause- and provider-aware retry), RUN-09 (chat queue), RUN-10 (instance label), RUN-11 (early Steam coverage), RUN-12, RUN-13, RUN-16, RUN-17, RUN-15.

---

## 5. Where the operator's mental model holds (runtime view)

| The operator's expectation            | At runtime                                                                                                                                                                       | Holds?             |
| ------------------------------------- | -------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- | ------------------ |
| A game defines its game modes         | `GameMode` rows per game; the mode carries the provisioning settings (template, TTL, lead)                                                                                       | yes                |
| A game defines its engine             | `Game.engine` (`cs2`, `manual`), typed enum                                                                                                                                      | yes                |
| The engine picks the match handler    | `MatchHandlerResolver` engine → driver, one entry (`cs2` → TMT2); but jobs hand it the TMT2 connection and Steam ids themselves (RUN-13)                                         | partly             |
| A game defines its game-server leaser | No. The leaser is the brand's Spawnpoint connection, hard-wired in `AcquireServer`/`RetrySession`; catalogue servers are a desk action only (RUN-03, deliberate per D-GOP-02/05) | no                 |
| `manual` means no automation          | No session, no handler call anywhere in GameOps (RUN-16)                                                                                                                         | yes                |
| Status and chat follow the game       | They follow `ServerKind` of a catalogue server (A2S/SLP, TMT2 vs plugin), a separate axis from game and engine                                                                   | no (separate axis) |
| A match session is one state machine  | Yes for sessions (one table, one mover); deployments are guarded ad hoc (RUN-12)                                                                                                 | partly             |
| Results come from the server          | Only by webhook; the probe sees `FINISHED` and does nothing with it (RUN-05)                                                                                                     | partly             |

## 6. Open questions

1. What runs CS2 at SX31: is the prod Spawnpoint connection set up (it was not on 2026-11-08), with how many replicas, and which catalogue servers are registered for the event?
2. Does TMT2 retry a webhook that failed (5xx, timeout, 429)? Does it keep matches across a restart (storage volume)? This weighs RUN-01 and RUN-05.
3. How long does Spawnpoint keep a lease `Pending`/`Allocating` when the fleet is full before it answers `Failed`? That is the time to "No game server" (times three attempts plus 150 s).
4. Can Spawnpoint (or its ingress) answer 404 for a lease that still exists, e.g. during its own redeploy?
5. What does TMT2 do with a player whose SteamID is not in `playerSteamIds64` after "Configure anyway" (kick, spectator, free team choice)?
6. Is staging a restore of production, and where does its Spawnpoint connection point?
7. How will SX31's brackets be timed: "schedule all at" per round in advance, or timed live by the desk? This weighs RUN-04.
8. The CS2 template's `maxTTLSeconds` on prod.
