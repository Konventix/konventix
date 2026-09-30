# Console Reverb app — design (#374)

Date: 2026-09-30 · Release: 0.14.0 · Follows #117 (plan ruling 9, controller ruling P6) · Issue: #374

## 1. Goal

The Competition Board in the admin console updates live again: a board change reaches every open console board of that event within seconds, the 60-second poll stays as fallback, and a missing Reverb connection degrades to "Live off" without breaking anything.

## 2. Decisions

| ID | Decision |
|---|---|
| D-RVB-01 | One operator Reverb app for the admin host, next to the per-brand apps (ADR-0025 stays). Its `app_id`, `key` and `secret` are **derived from `APP_KEY`** with HMAC-SHA256 over fixed labels (`konventix.reverb.operator.id`, `.key`, `.secret`), truncated to the lengths Reverb expects. Optional env overrides `REVERB_OPERATOR_APP_ID/KEY/SECRET` win when set. Operator ruling was "environment from the chart"; the chart has no secret generation (every secret is `existingSecret`/OpenBao via fleet-workloads), so derivation gives the same result with no chart or fleet change and rotates with `APP_KEY`. |
| D-RVB-02 | `BrandApplicationProvider` also answers for the operator app (`findById`, `findByKey`, `all`), with `allowed_origins` = the configured admin host only. Brand apps unchanged. |
| D-RVB-03 | The console hands the operator key to the page the same way brand pages get theirs (Inertia prop `reverb.key` on the admin host), so `configureEcho()` connects with it. The Echo auth endpoint on the admin host is the new console route (D-RVB-04). |
| D-RVB-04 | Channel authorisation on the admin host: a console route (`POST /broadcasting/auth` under the admin host's middleware stack: operator-host guard, `auth`, `ResolveConsoleScope`) calling the broadcaster's auth, so `ConsoleScope` is resolved when `BoardChannel::join()` runs. Brand-host `/broadcasting/auth` unchanged. |
| D-RVB-05 | `CompetitionBoardChanged` becomes `ShouldBroadcast` (queued) and is coalesced: all triggers within one request (or one job) collapse to one broadcast per event, dispatched after commit. |
| D-RVB-06 | `useBoardFeed` subscribes to `private-competition-board.{eventId}` again; on a ping it refetches like the poll does; the 60-s poll stays; the "Live" indicator shows on/off from the connection state. |
| D-RVB-07 | No new metric. Correction: board pings are NOT covered by `KonventixShoutboxBroadcastFailing` (that alert is fed by a shoutbox metric); a failed ping shows only as a failed Horizon job and a reported exception. Alerting on lost board pings is a follow-up in the Competition TODO (ADR-0059). `docs/operations.md` gets a section: how the operator app is derived, the overrides, and what to check when "Live" stays off. |

## 3. Components

- Platform `Realtime`: `OperatorReverbApp` (derivation + overrides, pure, unit-tested), provider changes (D-RVB-02), admin-host Inertia share of the key (D-RVB-03), the console auth route (D-RVB-04).
- Competition: `CompetitionBoardChanged` queued; a request-scoped coalescer (scoped binding, Octane-safe — never a singleton) that records event ids and dispatches once per event after commit; `RefreshBoard` listener dispatches through it again; `useBoardFeed` subscription.
- Docs: `docs/operations.md` section; Competition `SPEC.md`/`TODO.md` updated; ADR-0025 gets a short amendment noting the operator app.

## 4. Error handling

- Reverb down or unreachable: the queued broadcast fails in the worker (`tries` 1, so the failed job is not retried; see the ops section in `docs/operations.md`), the request is unaffected; the board keeps polling; the indicator reads "Live off".
- Channel auth refused (foreign brand, missing permission, module off): 403 from the console auth route; the board keeps polling.
- `APP_KEY` rotation: operator app credentials change with it; open consoles reconnect on reload.

## 5. Tests

Derivation is stable and distinct from brand keys, overrides win; provider finds the operator app by id and key with the admin origin only; console auth route: allowed (permission + brand in scope + module on), 403 for foreign brand / no permission / module off, unauthenticated refused; brand-host auth unchanged; admin pages share the operator key, brand pages their brand key; coalescing: many triggers in one request → one queued broadcast per event, none when the transaction rolls back; `CompetitionBoardChanged` implements `ShouldBroadcast`; Vitest for any pure helper in the feed; DryRun unchanged; ArchitectureTest green.

## 6. Out of scope

Live updates on other console pages, presence channels, per-brand operator apps, a console screen for Reverb credentials.
