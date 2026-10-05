# GameOps — TODO

> Living document. Update it in the same PR that changes the code: check off
> what you completed, add follow-ups you discovered. Do not generate status
> dashboards, percentages, or summary tables here.

## Next (0.20.0, plan `docs/superpowers/plans/2026-10-05-gameops.md`)

- [x] Slice 1 (#179, #33): permissions, role, config, queue, architecture
      tests; the game catalogue and its console; connections; player game
      accounts; Competition's picker, widened `MatchScheduled`,
      `MatchCancelled`.
- [x] Slice 2 (#114): sessions and deployments against the fake provider
      and handler, the lead tick, reconcile.
- [x] Slice 3 (#114): `SpawnpointDriver`, the signed Spawnpoint webhook,
      the `game-ops:resync` command (list-based, every 5 min) and the
      template-maximum cap on renewal (`ReconcileCommand::renewalTotal()`,
      which must also stop renewing a lease already at its cap).
- [x] Slice 4 (#115): `Tmt2MatchHandler`, the TMT2 webhook, Competition's
      consumers and connection details.
- [ ] Slice 5 (#114, #115): the sessions console, metrics, alerts, runbook,
      Helm.

## Backlog

- [ ] Post the spec §16 answers and the public-endpoint proposal on the
      Spawnpoint side once the operator confirms (webhook URL, labels, key
      format, template).
- [ ] Public CSTV link for spectators (spec §15).
- [ ] Reverb push for the sessions console (polling is the contract).
- [ ] Restoring TMT2 round backups onto a replacement server after
      `lease_expired`.
- [ ] In-game chat capture (LanCore's `SupportsChatFeature`), with Community.
- [ ] More engines and handlers; reservations (Spawnpoint `placement`).
- [ ] Per-stage map pools or veto schemes (a stage `settings` override).

## Done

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
