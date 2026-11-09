# GameOps — TODO

> Living document. Update it in the same PR that changes the code: check off
> what you completed, add follow-ups you discovered. Do not generate status
> dashboards, percentages, or summary tables here.

## Next

- [ ] Try the status poll against a real CS2 server (UDP on the game port) and
      a Minecraft Java server (TCP) on staging, and check that the cluster
      reaches both (#760 slice 2, ADR-0103).
- [ ] The per-event history view (the player curve of every server assigned
      to an event) waits for the event assignment of slice 1; the per-server
      view and the API are done.

- [ ] Hand the drafted answers to the Spawnpoint side (design §16): webhook
      URL, labels, key format, template, TMT2 network. The operator sends
      them; the module needs nothing more from it.
- [ ] Tournament lead's review of the desk hand-off paths on dev before
      #179 is closed (retry, manual server, configure anyway, release,
      abandon).
- [ ] Verify TMT2's `POST /api/matches` bearer handling and an empty-body
      `state` answer against a real TMT2 (the handler is tested against its
      documented API only).

- [ ] 0.43.0 (#760): a competition picker in the catalogue server form (the
      assignment exists as `competition_id`, set through the API; the Minecraft
      chat of ADR-0104 uses it, the console cannot set it yet).
- [ ] 0.43.0 (#760): try the Minecraft chat on staging with a real Paper server
      and its plugin (`konventix/minecraft-chat`): token, webhook, a line into
      the competition room, a room line back over RCON.
- [x] 0.43.0 (#760, D-GOP-26): the client version per game with a per-server
      override, "latest" as default and choice, the player's chip and the
      console's reported-version mismatch flag.
- [x] 0.43.0 (#760): server kinds, event assignments, join links, the player's
      server page, the hub link and the probe list (ADR-0102).
- [x] 0.43.0 (#760): the Minecraft chat relay: token per server, webhook,
      encrypted console copy with prune, the competition room both ways, RCON
      back into the game, the console chat view (ADR-0104).

## Backlog

Product follow-ups (design §15):

- [ ] Public CSTV link for spectators on the match page (the event's server page lists the TV links of running match servers for ticket holders since 0.43.0).
- [ ] A catalogue server's reachability check (RCON ping from the console)
- [ ] Hiding a Minecraft chat line in the console does not hide its copy in the competition room (moderated there, `admin.rooms`); one action for both if it is wanted.
- [ ] Chat for a Minecraft server assigned to several competitions, or a per-server reply into the room.
      and a gauge of free versus held catalogue servers.
- [ ] Reverb push for the sessions console; polling is the contract today.
- [ ] Restore TMT2 round backups onto the replacement server after
      `lease_expired`.
- [x] 0.21.0: chat bridge both ways (#116): in-game all-chat into the match room, match-room lines said in the server.
- [ ] Per-stage map pools or veto schemes (a stage `settings` override).
- [ ] Reservations / `placement` once Spawnpoint offers them (its §11
      "second capability"); more engines and handlers.
- [ ] A competition name on `MatchScheduled`, so the sessions console can
      filter by competition (it filters by brand, event, state and team
      search today).

Found while building, not yet done:

- [x] A session that goes `failed -> waiting` now emits `MatchSessionClosed` (reason `reset`), as do `AbandonSession` and `CancelSession`; Competition clears the badge on it (#423).
- [x] Competition compares the `match_session_id` of a late `Failed` /
      `Unhealthy` / `Closed` with the row's (#423).
- [ ] A `Destroyed` that arrives before its own `Live` leaves a dead
      server's details.
- [x] A retry reuses an open TMT2 match on the same server (and stops
      others) and reconfigures it when the roster or pool changed, but only
      while TMT2 lists it before the map election (`ELECTION`, the only state before the maps, per TMT2's source, #424);
      a running match only gets the new webhook headers (#430).
- [ ] A `PATCH` refusal on a reused match leaves it with the old token (the
      desk's configure anyway heals this); aborting a match on an old server
      runs TMT2's end commands there.
- [x] The reconcile's liveness pass now runs after the lease, renewal, reclaim and resume passes (#424).
- [x] `ProjectPlayerAccount` projects only `steam` (`PROVIDERS`), so a
      second provider with long ids never reaches the short columns (final
      review F-STEAM).
- [ ] `KonventixGameOpsWebhookRejected` fires on one scanner probe; the
      gauge decrypts every Spawnpoint connection on each scrape.
- [ ] A connection's `base_url` may name any `*.svc.cluster.local` Service
      (design §8.4 behaviour); `manage-connections` is operator-only since
      the final review (M1), so only operator-scope roles can point it.
- [x] Authentik's token request records the client id in Telescope (no
      longer: GameOps' provider calls are recorded without bodies, SEC-T).

## Done

- [x] Static server catalogue and desk picker (#114, spec B12, 0.21.0): the
      `game_ops_static_servers` table, the `manage-servers` capability, the
      "Game servers" console page, `AttachManualServer` by catalogue id with
      the double-booking refusal and the "From catalogue" picker in the
      manual-server dialog. Nothing is leased from the catalogue.
- [x] TMT2 handler, election steps, TMT2 webhook with per-session token, Competition consumers and connect details (#115, slice 4)
- [x] `SpawnpointDriver` against the pinned contract `api-v0.2.2`, Authentik
      token cache, the signed Spawnpoint webhook with receipts, template
      list and cap on renewal, the five-minute `game-ops:resync` and receipt
      pruning — slice 3 (#114)
- [x] Contracts `Servers\ServerProvider` (+ `RenewsLeases`) and
      `Matches\MatchHandler` with in-memory fakes and engine/kind-keyed
      resolvers — slice 2 (#114)
- [x] Migrations for `match_sessions` and `deployments` (the catalogue,
      connections and player-account tables are slice 1's) — slice 2 (#114)
- [x] The `MatchScheduled` listener and the provisioning pipeline: lead tick,
      lease, configure, live — slice 2 (#114)
- [x] The teardown path on `MatchFinished`, `MatchCancelled`, a handler stop,
      a lost or expired lease and the desk's abandon — slice 2 (#114)
- [x] Reconcile every minute: liveness, lease phases (incl. `releasing`),
      renewal, reclaim of never-live failed sessions — slice 2 (#114)
- [x] GDPR for session rosters: the export lists a person's sessions and an
      erasure strips the ULID from every snapshot — slice 2 (#114)
- [x] End-to-end lifecycle test on the fakes (`LifecycleTest`) — slice 2
      (#114)
- [x] Write `SPEC.md` — purpose, ownership boundary, event contract.
- [x] Rewrite `SPEC.md` for Spawnpoint and TMT2 (#179, 2026-10-05).
- [x] Slice 1 (#179, #33): permissions and the GameOps Operator role,
      config, queue, architecture tests; the game catalogue and its console;
      connections; player game accounts; Competition's picker, widened
      `MatchScheduled`, `MatchCancelled`; the `GameCatalogued` /
      `GameRetired` events (ADR-0062) and `game-ops:announce-catalogue`
- [x] Slice 5 (#114, #115): the sessions console (list, page, start, retry,
      manual server, configure anyway, release, abandon, confirmations for a
      live match), the template list and the server-time cap warning,
      metrics, the platform dashboard row, four alerts with their runbook,
      the `game-ops` queue and the chart's NetworkPolicy ingress
- [x] `SPEC.md`, this file, Competition's TODO and the module map describe
      the module as shipped (#114, #115, #179)
