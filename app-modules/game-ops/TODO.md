# GameOps — TODO

> Living document. Update it in the same PR that changes the code: check off
> what you completed, add follow-ups you discovered. Do not generate status
> dashboards, percentages, or summary tables here.

## Next (0.20.0, plan `docs/superpowers/plans/2026-10-05-gameops.md`)

- [x] Slice 1 (#179, #33): permissions, role, config, queue, architecture
      tests; the game catalogue and its console; connections; player game
      accounts; Competition's picker, widened `MatchScheduled`,
      `MatchCancelled`.
- [ ] Slice 2 (#114): sessions and deployments against the fake provider
      and handler, the lead tick, reconcile.
- [ ] Slice 3 (#114): `SpawnpointDriver`, the signed Spawnpoint webhook,
      resync and renewal.
- [ ] Slice 4 (#115): `Tmt2MatchHandler`, the TMT2 webhook, Competition's
      consumers and connection details.
- [ ] Slice 5 (#114, #115): the sessions console, metrics, alerts, runbook,
      Helm.

## Backlog

- [ ] A public CSTV link for spectators.
- [ ] Reverb push for the sessions console (polling is the contract).
- [ ] Restoring TMT2 round backups onto a replacement server after
      `lease_expired`.
- [ ] In-game chat capture (LanCore's `SupportsChatFeature`), with Community.
- [ ] More engines and handlers; reservations (Spawnpoint `placement`).
- [ ] Per-stage map pools or veto schemes (a stage `settings` override).

## Done

- [x] Write `SPEC.md` — purpose, ownership boundary, event contract.
- [x] Rewrite `SPEC.md` for Spawnpoint and TMT2 (#179, 2026-10-05).
