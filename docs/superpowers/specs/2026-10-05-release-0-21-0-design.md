# Release 0.21.0: competition and match chat, with event-day hardening

Date: 2026-10-05. Status: written spec for review. Part A approved section by section in chat (operator, 2026-10-05); A8 and Part B scoped and decided by the operator the same day, remaining choices recorded as **Ruling** for the review.
Release: one minor release (0.21.0) on top of GameOps 0.20.0, after all slices (§C) are green.
Issues: Part A closes #116 (match chats) and #352 (live lock and presence), ticks the covered items of #324; A8 adds the game-server results setting (operator request 2026-10-05, no issue). Part B: #421, #422, #423, #424, #375, #322, #332, #285, #110, #413, #315.
Touches (plus Part D, the ADR-0015 conversion of Community, Agenda, Sponsoring, Content and Gallery): Platform (room-subject registry, private media read path, notification archive), Community (rooms generalised, live state, read markers, profile moderation), Competition (two room kinds, `MatchHistoryRecorded`, desk inbox, proofs, detail-change event, Board leftovers, replay `MatchFinished`), GameOps (chat bridge, hardening), Messaging (archive, reply topic), Identity consumers of `AccountsMerged` in every module that holds a person's rows.
Decisions this rests on: ADR-0003 (activation), ADR-0004 (events are the only coupling), ADR-0009 (typed Data), ADR-0010 (brand scope), ADR-0015 (authorizing Actions, dispatcher), ADR-0021/0025 (Reverb, one app per brand), ADR-0054 ("presence" = brand membership), ADR-0065 (handles on participant surfaces), ADR-0067 (Community owns event-scoped rooms), ADR-0068 (i18n), ADR-0076 (interactions are a platform service), ADR-0077 (protected media), D-COM-01..09, D-CMP-12, D-GOP-05..17.

---

# Part A — Competition and match chat

## A1. Goal

Every competition gets a chat room for its entrants, and every match gets a room for its two rosters and the tournament desk. On a CS2 match with a GameOps session, what players say in the game's all-chat appears in the match room, and what the rosters and the desk write in the match room appears in the game. The match room also shows the match's own timeline as system lines (server ready, match live, result reported, disputed), so a dispute is argued against one record. The desk has an inbox over all rooms of a competition. Lock, close and "who is here" update live everywhere, the event shoutbox included.

## A2. Facts the design rests on

Verified 2026-10-05 on `develop` (fa977e90).

- **Community owns the only chat** (0.9.0 shoutbox). `community_rooms` has `subject_type` enum `event|match|competition` (the last two reserved, ADR-0067 "Consequences"), unique `(subject_type, subject_id)`, `locked_*`, `closed_at`. `community_messages`: `author_user_id`, `body` varchar(500), tombstone `deleted_*`. `community_room_mutes` is a per-room log with `expires_at`. Reports moved to Platform interactions (`ShoutboxMessageSubjectType`, reports only).
- **Access is decided in Community today.** `Broadcasting/RoomChannel::join()` checks room, module gate, resolved brand = room brand, then `community.moderate-community` or admission via Platform's `ActiveEventContext`. Non-event subjects refuse everyone but moderators. `Actions/PostMessage` throws for non-event subjects, then checks closed/locked, mute, 1..500 chars, 5 per 10 s per user per room.
- **Broadcast** on `private community.room.{roomId}` through `Listeners/BroadcastToRoom` (catch, report, count), signed per brand by `BrandBroadcasting::useBrand()`. Domain events carry no body; the broadcast payload is read at send time.
- **Presence** is Redis-only with TTL (ADR-0067 decision 3), fed by a 60 s heartbeat; the list ships with the page and is never refreshed (#352). Lock and unmute are not pushed (#324).
- **Retention:** `CloseRoomOnEventClosed` stamps `closed_at` on `EventConcluded`/`EventCancelled`; `community:sweep-shoutbox` deletes lines, mutes and interactions 30 days after `closed_at`.
- **Platform interactions** already use a module-registered `SubjectType` with a `SubjectTypeRegistry` and the provider hook `registerSubjectTypes()` — the precedent for a module answering access for its own subject.
- **Architecture test:** a module may import only its own classes, Platform, and other modules' `Events\*`.
- **Competition:** `Entrant` (`state` incomplete|registered|checked_in|withdrawn|disqualified; active = registered|checked_in; roster through `CompetitionTeam` members), `MatchSlot` (the sides), `MatchState` pending|scheduled|live|finished|cancelled, `CompetitionStatus` … finished|cancelled. The match page (`Match.vue`) knows the viewer's side (`MatchViewerData.position`). `competition_match_history` (`MatchHistoryEntry`, 15 kinds, append-only) is the match timeline, shown to side members and the desk. No event announces a history append.
- **GameOps:** the TMT2 webhook already receives `CHAT` (`player.steamId64`, `player.name`, `message`, `isTeamChat`; fixture `tests/Fixtures/tmt2/chat.json`) and reduces it to a body-less `Progress` report. `PlayerGameAccount` maps SteamID64 → user. `MatchHandler` has `configure/state/abort/parseWebhook/probe`; no outbound chat.
- **TMT2 API 2.0.0:** `POST /api/matches/{id}/server/rcon` takes an array of command strings; `CHAT` events carry `player` (null for console), `message`, `isTeamChat`. TMT2's own chat commands start with `.`.

## A3. Architecture

### A3.1 Room subjects are answered by their module (D-CHT-01)

Platform gains `Konventix\Platform\Rooms\RoomSubjectType` and `RoomSubjectRegistry`, registered through a new `ModuleServiceProvider::registerRoomSubjects()` hook, shaped like the interactions registry:

```php
interface RoomSubjectType
{
    public function module(): string;          // owning module name, gates the kind (ADR-0003)
    public function kind(): RoomSubjectKind;   // Platform enum: event | competition | match
    public function exists(string $subjectId): bool;
    public function describe(string $subjectId): RoomSubjectDescription; // brandId, eventId, title, url, retentionDays
    public function canRead(Authenticatable $user, string $subjectId): bool;
    public function canWrite(Authenticatable $user, string $subjectId): bool;      // includes subject state
    public function canModerate(Authenticatable $user, string $subjectId): bool;
    public function roleOf(Authenticatable $user, string $subjectId): ?string;      // display label: 'side_a' | 'side_b' | 'staff' | null
}
```

- `RoomSubjectRegistry::forBrand(kind, brandId)` returns null when no module registered the kind or its module is off for the brand. Every Community entry point (channel join, post, history fetch, presence, moderation) treats null, `exists() === false` or a refused `canRead` as 404 — the hard gate #324 asks for.
- **Community registers `event`** as `EventRoomSubject`, carrying today's rule unchanged (admission via `ActiveEventContext`, pinned user, D-COM-03/04). The shoutbox behaves exactly as before; its existing tests are the regression net.
- **Competition registers `competition` and `match`** (A3.2). Competition imports only Platform; Community imports only Platform. Neither knows the other.
- `community.moderate-community` moderates every room on its brand (D-COM-04 kept); `canModerate()` adds the subject's own staff.
- `RoomSubject` moves from Community's enum to Platform's `RoomSubjectKind` (same string values; Community's enum becomes an alias or is replaced, no data migration).

ADR-0078 "Rooms are answered by their subject's module" records this and amends ADR-0067's "sub-project B decides".

### A3.2 Competition's two kinds (D-CHT-02)

| | Competition room | Match room |
|---|---|---|
| Subject id | competition id | competition match id |
| Exists | competition exists and is not `draft` | match exists and both slots hold an entrant |
| Read | members of active entrants of the competition; staff | roster members of the two sides' active entrants; staff |
| Write | readers, while competition not `finished`/`cancelled` | readers, while match not `finished`/`cancelled` |
| Moderate | staff | staff |
| Retention | 30 days after the event concludes | 90 days after the event concludes |
| Role label | `staff` or null | `side_a`, `side_b` (slot position), `staff` |

- **Staff** = `competition.record-results` (the desk), checked brand-scoped like every capability.
- Spectators and other entrants never see a match room; non-entrants never see the competition room (operator, 2026-10-05: "entrants only").
- **Live answers:** nothing is projected. A withdrawal, a disqualification or a roster change applies on the next request, heartbeat or channel join. An open socket of someone who just lost access keeps receiving until the next heartbeat (≤ 60 s), when the heartbeat answer tells the client to leave and the server refuses the next auth. Accepted window, recorded as D-CHT-03.
- A voided and replayed match becomes writable again because its state leaves `finished`; Community learns it through `MatchScheduled` (A3.4) and pushes `room.reopened`.

### A3.3 Messages gain a source (D-CHT-04)

`community_messages` gains:

- `source` enum `web|game|system` (default `web`, backfilled),
- `author_user_id` becomes nullable (game lines of unlinked players, system lines),
- `author_label` varchar(64) nullable (in-game name of an unlinked player — never the SteamID),
- `system_kind` varchar(40) nullable and `params` json nullable (system lines; rendered and translated on the client from a closed catalogue).

`community_rooms` gains `event_id` (ULID, nullable for safety, filled from `describe()` on lazy creation and backfilled for event rooms) so the close-and-sweep clock follows `EventConcluded` for every kind.

Rules per source:

- `web`: today's `PostMessage` path — `canWrite`, lock, close, mute, 1..500 chars, 5 per 10 s.
- `game`: written by a listener, no mute or rate check (it mirrors a fact said in the game), capped at 500 chars, refused on a closed room (a line arriving after close is dropped and counted).
- `system`: written by a listener from `MatchHistoryRecorded`; never reportable.

### A3.4 Events across modules (D-CHT-05)

| Event | Owner | Payload | Consumer |
|---|---|---|---|
| `MatchHistoryRecorded` (new) | Competition | `matchId, competitionId, brandId, entryId, kind, params (non-personal: scores, side positions, map, reason), recordedAt` | Community: system line in the match room (idempotent on `entryId`) |
| `MatchScheduled` (existing) | Competition | — | Community: lazily ensures the match room, clears `closed_at`/pushes `room.reopened` when the room was closed by a finish |
| `MatchFinished`, `MatchCancelled` (existing) | Competition | — | Community: pushes `room.closed` (the room stays readable; writes are refused by `canWrite`) |
| `GameChatReceived` (new) | GameOps | `matchId, brandId, sessionId, ?userId, playerName, message (≤500), saidAt` | Community: game line |
| `MatchRoomMessagePosted` (new) | Community | `matchId, brandId, roomId, messageId, authorHandle, isStaff, body` | GameOps: relay into the server |

`MatchRoomMessagePosted` and `GameChatReceived` are the only domain events in the codebase that carry message text; both are added to the Telescope hidden-events list and dispatched after commit. `params` of `MatchHistoryRecorded` carries no user ids or names; the client resolves side positions to the side names it already has.

## A4. CS2 bridge (GameOps)

### A4.1 Game → web (D-CHT-06)

- `Tmt2MatchHandler::parseWebhook` maps `CHAT` to a new `HandlerReportKind::ChatLine` with `steamId64`, `playerName`, `message`, `isTeamChat`; the controller path is unchanged (token, per-session throttle 300/min, queued job sees only the parsed report). It still counts as a sign of life.
- **Dropped, counted, never stored:** team chat (would leak tactics to the opponent — operator chose no per-side channels), `player === null` (console, and TMT2's own `say`, which is also the loop guard for relayed lines), lines starting with `.` (TMT2 commands; `!` too, common plugin prefix), empty after trim.
- The job resolves `steamId64` through `PlayerGameAccount` to a user id (linked) or none; emits `GameChatReceived` with the in-game name truncated to 64. The SteamID never leaves GameOps.
- Lines for a session that is not `live`/`configuring` are dropped (warm-up chat before configure is noise; after end the room is closed).

### A4.2 Web → game (D-CHT-07)

- `MatchHandler::say(MatchSession $session, string $line): SayOutcome` — TMT2: `POST /api/matches/{handler_match_id}/server/rcon` with `["say <line>"]`, bearer token from the brand's TMT2 connection, same timeouts and no-redirect client as the other calls. A session without a TMT2 match (configure failed, not yet configured) has no relay; manual servers are configured through TMT2 (`AttachManualServer` → TMT2 match), so the relay and the hint apply to them.
- Listener `RelayRoomMessageToServer` on `MatchRoomMessagePosted` queues `RelayChatLine` on `game-ops` when a session for the match is `live` with a TMT2 match; otherwise skip (counted `skipped_not_live`).
- **Format:** `[Web] <handle>: <text>`, staff as `[Orga] <handle>: <text>`.
- **Injection guard** (`ChatLineSanitizer`, unit-tested table): Unicode-normalise (NFKC), drop every character outside letters, digits, spaces and `.,!?:()+-_/'#@&%*=<>[]` — which removes `"`, `;`, `\`, newlines, control and format characters; collapse whitespace; cut to 120 characters on a grapheme boundary with `…`. An empty result is not sent. Rationale: rcon executes `;`-separated commands and a quote ends the `say` argument (`"; quit`).
- **Relay limit per room:** 1 line per 2 s and 20 per minute (`RateLimiter` keyed by session). Excess is not sent (counted `throttled`); the web line stays.
- **Failures:** one retry after 3 s, then dropped and counted `failed`; never touches session state.
- **Composer hint** (A6): the match page shows "Also shown in the game server" while the session is live with TMT2, else nothing. The page learns it from Competition's existing `MatchServer` projection (session state + `handler` presence), not from GameOps.

### A4.3 Contract and observability

- Contract test of the rcon call against TMT2's OpenAPI copy (same harness as the other TMT2 calls).
- `game_ops_chat_lines_total{direction="in|out", outcome}` with outcomes `relayed|dropped_team|dropped_console|dropped_command|dropped_empty|dropped_not_live|throttled|failed|skipped_not_live`; histogram `game_ops_chat_relay_seconds`.
- Community: `community_room_lines_total{kind, source}` and the existing broadcast counter, now labelled by kind.

## A5. Live state for every room (#352, D-CHT-08)

- Broadcasts on the room channel: `room.locked`, `room.unlocked`, `room.closed`, `room.reopened` (payload: state and the hint text key). The composer switches without reload.
- `room.mute.changed` on the muted user's private user channel (`Konventix.Identity.Models.User.{id}`) when a mute is set, lifted or expires early by moderator action; the composer reacts. (Expiry by time is computed client-side from `expires_at`.)
- **Who is here:** the heartbeat response returns the room's current list; join, leave and status change broadcast `presence.changed` (list delta, no body) on the room channel. The list contains only users the registry lets read the room, re-checked on each heartbeat. Redis-only, TTL as today (ADR-0067 decision 3).
- **Hub visitors:** `/live` sends the same heartbeat with scope `hub`; the event shoutbox lists them as a second group "on the hub". Competition and match rooms do not show hub visitors.
- **Heartbeat throttle** (`throttle:community-presence`, 6/min per user) and the N² Redis read replaced by one `MGET` (both #324 items).

## A6. Participant surfaces (D-CHT-09)

- **`RoomWall`** replaces the shoutbox wall components (`useShoutboxWall` → `useRoomWall`, `WallLine`, `RoomCompose`) and keeps optimistic send, catch-up on `subscribed`/reconnect and the 15 s poll fallback. Line looks: web (as today, plus a role chip `A`/`B`/`Orga` in match rooms), game (controller icon; handle when linked, else italic in-game name with "(in game)"), system (centred, muted, client-rendered from `system_kind` + `params`, catalogue in de/en). Removed lines show the tombstone as today.
- **Competition page:** a "Chat" tab for readers only; for everyone else the tab does not exist.
- **Match page:** a chat panel beside `ConnectDetails` for readers; finished/cancelled shows "This chat is read-only" instead of the composer; the bridge hint per A4.2.
- **Next games** (`/live/next-games` and the hub card): each row gets a "Chat" link to the match page anchor and an unread dot from read markers (A7.1).
- **Accessibility:** `aria-live="polite"` on a dedicated region that announces only lines arriving live, never a catch-up batch (#324); the wall fills its panel instead of `h-[60vh]` (#324); all controls keyboard-reachable; system and game lines carry text alternatives for their icons.
- **Shoutbox page** (`/live/shoutbox`) uses the same component; nothing else changes for it.

## A7. Desk inbox, read markers, moderation

### A7.1 Read markers (D-CHT-10)

`community_room_reads (room_id, user_id, last_read_message_id, updated_at)`, unique `(room_id, user_id)`. Written by `POST /live/rooms/{room}/read` when the wall is visible, debounced client-side to one write per 10 s, server-side monotonic (never moves backwards). A durable record of what a person has read — not connection state, so ADR-0067 decision 3 does not apply. GDPR: exported and deleted with the account; swept with the room.

### A7.2 Desk inbox (D-CHT-11)

- Route `admin/competitions/{competition}/chat` in the brand admin console, linked from the competition desk beside Board and matches. Access: `competition.record-results` or `community.moderate-community`.
- Read model for the list: Competition owns the page and its list of match rooms (it knows its matches); unread and last-line data come from Community through a Platform query contract `RoomActivity` (`summaries(kind, subjectIds[], viewerId)` → last line time, preview ≤ 80 chars, unread count, `lastAuthorRole`). Registered by Community, consumed by Competition — same registry pattern, no cross-module table read.
- List: the competition room first, then match rooms ordered live → scheduled → pending → finished, each with round, side names, state badge, last-line preview and unread count. **"Waiting for desk"** when the newest `web` line is from a side member and no `staff` line followed for 3 minutes. Filters: Live, Waiting, Unread, All.
- Panel: `RoomWall` in desk mode — role chips, inline remove (reason), mute author (reason, duration), lock/unlock. Staff lines carry a "Turnierleitung" badge in every view and relay as `[Orga]`.
- Live list: private channel `competition-desk.{competitionId}` on the brand's Reverb app, authorised by Competition (`record-results` or `moderate-community`), carrying "room X changed" pings without text, emitted by Community through a `RoomActivityPinged` event that Competition rebroadcasts (Community does not know desk channels). The open room subscribes to its own channel. Poll fallback 15 s.

### A7.3 Moderation and reports

- Remove and mute as in the shoutbox, scoped by `canModerate`. Mutes stay per room (operator, 2026-10-05).
- `ShoutboxMessageSubjectType` becomes `RoomMessageSubjectType`; its `canView` asks the room's registry entry, its `describe()` names the room ("Match · Quarterfinal A vs B"). Reports of all kinds land in the one Platform queue.
- Game lines are removable and reportable; system lines are neither. A mute cannot silence someone in the game; the desk acts in the game through TMT2 or the server (out of scope).

### A7.4 Retention and GDPR (D-CHT-12)

- `EventConcluded`/`EventCancelled` closes every room with that `event_id`. The sweep (renamed `community:sweep-rooms`, old name kept as an alias for one release) deletes lines, mutes, read markers and interactions per `describe()->retentionDays` after `closed_at`: event 30, competition 30, match 90 (operator, 2026-10-05). Room rows stay as tombstones.
- Account erasure deletes the person's lines in every room, as today — match-room evidence included; the match timeline in Competition keeps the reported result. Unlinked game lines hold only an in-game name and expire with the room.
- GDPR export includes lines from all rooms with the room's title.

## A8. Results from the game server (D-CHT-13)

Operator request 2026-10-05: a competition decides whether a result the game server reports (GameOps `MatchSessionResultReported`, today always recorded directly per D-CMP-11) is taken over.

- **Setting** `GameServerResultMode` enum: `automatic` (today's behaviour, default), `sides_confirm`, `desk_confirm`, `off`. **Discipline** carries the default (`disciplines.game_server_results`, ADR-0062: the discipline is the source of contest defaults); **competition** carries an override (`competitions.game_server_results`, nullable = follow the discipline). Edited in both admin forms, shown only when the discipline has a GameOps game. D-CMP-11 is amended: "directly" becomes "per the competition's mode".
- **`automatic`:** unchanged (`RecordReportedResult` → `RecordMatchResult` with `Actor::system('competition:game-ops')`).
- **`sides_confirm`:** the server result becomes a `MatchResultReport` with `source = game_server` (new column, `entrant_id` and `reported_by_user_id` null for this source). Both sides see "The game server reported 2:1 — confirm or dispute" on the match page and as a system line in the match room. The result is recorded when **both** sides confirm; a dispute from either side opens the existing dispute flow (desk resolves). If both confirmations are not in after **10 minutes** (`competitions.game_server_confirm_minutes`, default 10), the report moves to the desk's queue as "Server result awaiting desk" — nothing records automatically (operator, 2026-10-05). A match in this state does not block participants' own reports; a participant report replaces the pending server report and the history keeps both.
- **`desk_confirm`:** the same report lands directly in the desk queue: the desk match board and the desk inbox show "Server result 2:1 — Confirm / Reject". Confirm records through `RecordResultAtDesk`; reject writes a history note and leaves the match to normal reporting.
- **`off`:** the server result is written only as a `session_result` history entry (and thus a system line), never as a report.
- Every mode keeps today's guards (sides must match, draw guard, terminal match = note). The 10-minute escalation runs in the existing competition scheduler tick; idempotent on the report id.
- Match timeline gains kinds `server_result_pending`, `server_result_confirmed`, `server_result_escalated`, `server_result_rejected` (each also a system line via `MatchHistoryRecorded`).
- Tests: one feature test per mode, the both-sides rule, dispute from a server report, escalation after 10 minutes (`travel`), participant report superseding, desk confirm/reject, discipline default vs competition override.

## A9. Out of scope

Per-side (team) channels and in-game team chat; @mentions; push or mail notifications for new lines; chat for manual servers' in-game chat; muting or kicking in the game; attachments and images; editing a sent line.

---

# Part B — Event-day hardening and community items

Each item below lists the change, its tests, and the rulings taken while writing this spec (marked **Ruling**; overridable in the spec review). Research 2026-10-05 against `develop` fa977e90.

## B1. #421 — a replayed match finishes again (operator: option a)

- `RecordMatchResult` (`competition/src/Actions/RecordMatchResult.php` ~L95) owes `MatchFinished` when `finished_event_emitted_at` is null **or** `announced_at` is newer than it (a void that re-announced). It advances `finished_event_emitted_at` as today. Corrections still emit nothing. D-CMP-12 reads "once per play-through" (amend SPEC.md, design §, event and model docblocks).
- Listeners checked: GameOps `EndSessionOnMatchFinished` (idempotent, the intended consumer), Competition `RefreshBoard` (idempotent), `RecordCompetitionMetrics` (counts a replay twice — consistent with `MatchScheduled`, which already counts re-announces). `AdvanceBracket` is called inside the settlement, not from the event. **Ruling:** no guard needed; the metric counts play-throughs.
- Tests: void-then-replay emits `MatchFinished` twice; a void without `scheduled_at` emits once; GameOps lifecycle test — re-announced after `ended`, desk-recorded replay ends the session. Timestamp precision (`timestamp` vs `timestampTz`) handled with `travelTo`.

## B2. #422 — reconcile resumes lost jobs

- `game-ops:reconcile` gains two passes: a `Requested` deployment without `lease_id`, session `provisioning`, older than **10 minutes** → `RequestLease::dispatch` (same idempotency key, safe); a `configuring` session older than **10 minutes** with a `Ready` deployment → `ConfigureMatch::dispatch`. `ConfigureMatch` additionally gets `WithoutOverlapping` keyed by session so a re-dispatch can never race a running attempt into a second TMT2 match. **Ruling:** 10 minutes (above the 30/120 s allocation retries and the 5/20/60 s configure backoff), config keys `game-ops.resume_after_minutes`.
- Tests in `ReconcileTest`: old → pushed, fresh → not pushed, for both passes.

## B3. #423 — desk badge follows the session

- New GameOps contract event `MatchSessionClosed { matchSessionId, competitionMatchId, brandId, reason: abandoned|cancelled|reset, at }`, emitted by `AbandonSession`, `CancelSession` and the `failed → waiting` branch of `UpsertMatchSession`.
- Competition clears `competition_match_servers.session_state` (stamping `state_at`) on `MatchSessionClosed`, `MatchFinished` and `MatchCancelled`; the ordering guard keeps a late older `Failed`/`Unhealthy` from re-badging, and it now also compares `match_session_id` (the GameOps TODO item for late events after a replay). **Ruling:** a finished match drops its badge; the timeline keeps what happened.
- Board "blocked" counter (`Board/Metrics/Blocking`) counts matches whose `session_state` is a failure reason or `unhealthy`.
- Tests: badge cleared on each of the three events; late older event ignored; `Blocking` counts a failed session; GameOps emits the event on all three paths; `GameOpsBoundaryTest` lists the new event.

## B4. #424 — final-review hardenings

1. Runbook line in `docs/operations.md`: never point two instances (cloned DB) at one Spawnpoint; resync would release each other's servers. Instance label deferred.
2. `SessionSnapshot::sidesProblem()` beside `mapPoolProblem()`: a match without exactly two sides fails at announce time (`configure_failed` with the same detail), not after leasing.
3. Lead tick floor: sessions whose `scheduled_at` is more than **60 minutes** in the past are not leased automatically (`game-ops.lead_floor_minutes`); they stay `waiting` and show "Too late for automatic start" on the desk, where retry still works. **Ruling:** 60 minutes.
4. Desk view of the join password: `DeskMatchData` gains `serverPassword` for holders of `competition.record-results`, shown masked with reveal/copy on the desk match board.
5. Liveness pass after lease/renew/reclaim in `ReconcileCommand`.
6. Real-TMT2 verification stays an operator task (GameOps TODO "Next"); reconfiguring a reused TMT2 match stays deferred.
- Tests for 2, 3, 4, 5 in the existing GameOps/Competition test files.

## B5. #375 — Competition Board leftovers (quick bundle)

- `must_finish_by` must be after `starts_at` (validation + test).
- A call to play that reaches nobody neither counts nor locks the 15-minute window (`CallToPlay`).
- GDPR: forget the board cache after the tombstone.
- "No snapshot, no series" test for the scrape snapshots; alert summary wording.
- Hide "Call to play" when a round has only live matches.
- **Ruling:** everything else in #375 stays open (design changes, UI features, refactors); the issue keeps those items unticked.

## B6. #322 — proofs become protected media

- Reuse ADR-0077's `ProtectedMedia` (no new Platform route, no private disk): `StoreProofImage` stores through `ProtectedMedia::store(..., MediaAccess::Protected, uploader)`; `/media/{id}` already answers 404 for protected items. GIF is added to the protected extension map (the proof upload accepts it).
- Read paths owned by Competition (checks its own tables, 404 on every refusal, `Cache-Control: private, no-store`):
  - participant: `GET /tournaments/{competition}/proofs/{media}` (`auth`, `throttle:competition-participant`) — roster members of either side of the match the proof belongs to;
  - desk: `GET admin/competitions/{competition}/proofs/{media}` — `competition.record-results` or `competition.correct-results`.
- `TournamentDesk::proofUrl()`, the match page and history payloads link to these routes. The upload control hidden by `MatchPowers` is shown again (the ruling "no upload control while readable by ULID" is lifted).
- One-off command `competition:protect-proofs` restricts every media item referenced by a `proof_media_id` (idempotent; run by the migrate job's backfill list per `docs/operations.md`).
- GDPR: erasure of the uploader deletes the proof object (`ProtectedMedia::delete`) and nulls the reference; the report's scores stay. **Ruling.**
- Tests: proof stored protected; `/media/{id}` 404; side member 200, outsider/guest/other brand/other competition 404; desk with and without permission; throttle; the backfill command; architecture assertion that Competition never builds `platform.media.show` for a proof.

## B7. #332 — detail changes of a published competition

- New contract event `CompetitionDetailsChanged { competitionId, brandId, eventId, previousEventId, name, slug, status, startsAt, at }`, emitted after commit by `UpdateCompetition` when name, slug or event changed on a non-draft competition. `CompetitionRescheduled` stays as is.
- Agenda's `ProjectProgrammeCompetition::handleDetailsChanged` updates name, slug and `event_id` of an existing row (never creates one). On an event move the organiser's selection in the old programme is deleted. **Ruling:** delete, not re-key — an event move is only possible before entrants exist, and the new programme's organiser decides placement.
- Board refresh listens to it (both events on an event move).
- Tests: rename, slug change, event move (row and selection), draft emits nothing, unchanged save emits nothing, replay idempotent.

## B8. #285 — an account merge moves the person's data (operator decisions 2026-10-05)

`AccountsMerged { survivingUserId, mergedUserId, performedByUserId, mergedAt }` is dispatched inside the merge transaction, so every listener runs in it and a failure rolls the merge back. Listeners are ungated (the event has no brand). Shape per module: `Move<Module>DataOnAccountsMerged`, set-based, conflict rule first, then `update … where user = merged`; re-delivery is a no-op. Each module's GDPR handler is its checklist of per-person tables.

- **Moves (the person's data):** Registration (registrations, waitlist, invitation tokens, condition assertions), Commerce (`orders.payer_user_id`, open carts), Admission (holder/buyer, claim links, presence), Compliance (consents), Competition (team members, interests, participant profile, eligibility, admission presence, score-entry submitter), Community (participations, presence, mutes, members, **authored lines** — operator: authored content moves), Platform (interaction comments and reactions, hub access, theme choice, admin favourites), Content (reactions, **authored entries and comments**), Messaging (notifications, messages, push subscriptions, preferences), Staffing (memberships, assignments), Resources (claims, admissions, user-held bookings), Support (requests), Identity (**brand memberships and role assignments** — operator: both move).
- **Stay:** every actor/audit column (approved_by, moderated_by, issued_by, audit log), invoices and credit notes (immutable snapshots, ADR-0031 — only the live `orders` link moves), messaging suppressions (they belong to the address), open data-subject requests (flagged in the report).
- **Conflict rules:** unique per-person rows (presence, interests, preferences, push endpoints, theme choice, reactions, staffer memberships, brand memberships) keep the survivor's row and drop the closed account's; reactions and report counters are recounted. Same team: survivor's row stays, the better role (captain) wins. Open carts: the closed cart is abandoned. Live staffing assignment in the same shift role: the closed account's is cancelled. Brand memberships: survivor's row stays, avatar/banner filled from the closed account where the survivor has none. Roles: the survivor gets the union. Duplicate registration for the same event: both are kept and flagged — never deleted. **Rulings** except where marked operator.
- **Closed account's profile:** Community deletes its profile and member projection rows so `/u/{old}` answers 404.
- **Merge report:** listeners write to an `AccountMergeReport` collector (counts per module + conflicts); the console shows it after the merge and `AccountsMerged` becomes an auditable event carrying the report (counts, no ids of other people). The checkbox "history stays behind" and its parameter are removed; the confirmation now names what moves and that it is irreversible. A read-only preview ("what will move, what conflicts") is computed by the same collector in dry-run mode inside a rolled-back transaction.
- Tests: one per module (move + each conflict rule + redelivery no-op), the report contents, the rollback when a listener throws, and an architecture test that every module whose GDPR handler declares per-person tables registers an `AccountsMerged` listener.

## B9. #110 — profile reports and moderation

- **Report:** `ProfileSubjectType::allows()` permits `Report`; a "Report" button on `/u/{username}` for signed-in members who are not the owner (self-report refused in `canInteract`), reusing `ReportDialog`. Rows appear in the existing Platform moderation queue with label `@username`, link and an excerpt of the profile fields.
- **Block profile (per brand, ruling 2026-10-05):** `community_members.hidden_at`, `hidden_by_user_id`, `hidden_reason` (projection updates never touch them). `ProfileAccess` answers 404 on that brand for everyone, the owner's public view included; the owner's settings page shows "Your profile is hidden by moderation" with the reason. Implemented as `ProfileSubjectType::removeSubject()` (`describe()->removable = true`, queue label "Block profile"); unblock from a Community console page "Blocked profiles" (ruling: the brandless user admin host cannot render module slots). Wall comments are hidden with the page; the attendee-list entry stays (it is Registration's/Admission's opt-in, not the profile).
- **Reset fields:** new `ReportResolution::FieldsReset` with a field choice: tagline, status emoji, social links, avatar, banner. **Ruling:** username and display name are not resettable here (unique NOT NULL; renaming someone is a support case). Community emits `ProfileFieldsResetRequested { userId, brandId, fields[], moderatorUserId }`; Identity resets the columns and images and emits its existing profile events so the projections converge.
- **Notify the owner** in-app on block or reset (Community topic `community.profile-moderated`, reason + where to appeal); reporters get no feedback. **Ruling.**
- Audit: block, unblock and reset write audit entries with field names, never values; `ReportResolved` stays the report record.
- Also from #110: the emoji picker (`vue3-emoji-picker`, popover, clear, Escape, client-only import) and a "View your profile as others see it" link in profile settings.
- Tests: report rules, queue row, block → 404 for public/member/owner, projection replay does not unhide, unblock, reset through Identity, media usage removed, notification queued, audit rows; Vitest for the picker.

## B10. #413 — reply notifications

- Messaging owns topic `interactions.replies` (in-app on by default, mail available but off by default, digestable) and listener `NotifyAuthorOfReply` on `CommentPosted` (visible) and `CommentModerated` (became visible). Platform exposes a read contract `ReplyNotices::forComment($id)` (Messaging may not import Platform's interaction models directly).
- Recipient: the root comment's author (threads are one level deep). No notice to oneself, to an erased author, for a hidden/removed root, or when the recipient may no longer view the subject (`canView` at send time). Link: the subject's `describe()->url` + `#comment-{id}`. Payload: replier handle, subject label, 200-character excerpt; idempotent per reply. **Rulings:** root author only; mail off by default.
- Tests per rule above, preference off, idempotence across post and approval.

## B11. #315 — notification archive

- `messaging_notifications.archived_at` + index `(recipient_id, archived_at, created_at)`. Actions `ArchiveNotification` (sets `read_at` too when unread), `UnarchiveNotification` (stays read), `ArchiveReadNotifications` (bulk: archives everything already read). Contract event `NotificationArchived`. **Ruling:** bulk archive covers read items only; "Mark all as read" stays the other bulk action.
- Feed, page and unread count exclude archived rows; `GET /notifications?view=archive` lists them. Bell: per-row archive, "Archive read"; page: tabs Inbox/Archive, row and bulk actions. A broadcast on the user channel keeps other tabs in step.
- Retention unchanged (archived rows age out with the rest).
- Tests: archive/unarchive semantics, exclusions, archive view, other user's row 404, idempotence, bulk; Vitest reducers.

## B12. Static server catalogue with a desk picker (operator, 2026-10-05)

Today the desk types host, port, RCON password and join password into the manual-server dialog for every match (`AttachManualServer`, 0.20.0). The operator chose a catalogue plus a desk picker, without automatic leasing (Spawnpoint stays the only automatic provider).

- **Table** `game_ops_static_servers` (GameOps, brand-scoped): `name` (unique per brand), `game_id` nullable (FK `game_ops_games`, null = any game), `host`, `port`, `tv_port` nullable, `secrets` `encrypted:array` (`rcon_password`, `server_password`), `is_enabled` bool, `notes` nullable, timestamps. Host rules as for manual servers today.
- **Permission** `game-ops.manage-servers` (new, added to the GameOps operator default role, synced by `permissions:sync`). Using a catalogue server at the desk needs `game-ops.operate-sessions` as today.
- **Console** "Servers" page under GameOps (list with name, game, address, enabled, "in use by" match; create, edit, enable/disable, delete). Secrets are write-only ("set" / "not set", clearable), like connection secrets. Delete is refused while the server is attached to a non-terminal deployment.
- **Desk picker:** the manual-server dialog gains "From catalogue" — a select of enabled servers for the session's game (plus "any game" servers), each showing whether it is in use. Picking sends only the static server id; `AttachManualServer` gains an optional `staticServerId` and copies host, port and secrets server-side (secrets never reach the browser). The deployment records `static_server_id` (nullable column on `game_ops_deployments`).
- **Double booking:** attaching a catalogue server that holds a non-terminal deployment of another session is refused with the other match named. **Ruling.**
- ADR-0015: all new Actions (`SaveStaticServer`, `ToggleStaticServer`, `DeleteStaticServer`) and reads (`StaticServersQuery`) dispatcher-only like the rest of GameOps; GDPR: no personal data.
- Tests: CRUD and permissions, secrets write-only, picker list filtering (game, enabled, in use), attach by id copies secrets server-side, double-booking refusal, delete refused while in use, architecture test unchanged.

---

# Part D — ADR-0015 conversion (operator, 2026-10-05)

Scope: **Community** (converted inside the chat slices, so the new code is born in the pattern) and **Agenda, Sponsoring, Content, Gallery** (slice 10). The other modules follow in later releases; an issue lists them in order (Messaging, Staffing, Support, Identity, Event, Resources, Registration, Compliance remainder, Admission, Commerce, Platform, Competition — smallest and least event-critical first).

## D1. What "converted" means (the GameOps standard)

- Every class in the module's `src/Actions` implements `AuthorizingAction` (plus `AuthorizesRows` when the subject is a row) and is reached only through `ActionDispatcher::dispatch()` or from another Action; jobs, listeners and commands dispatch as `Actor::system('<module>:<what>')`.
- Every console and participant read the controllers make is a `Query` run through `$dispatcher->query()`; UI affordances come from `$dispatcher->can()`.
- Controllers never call `Gate::authorize`, `->authorize(`, `->handle(` and never query a model directly. A per-module `tests/AuthorizationArchitectureTest.php` (copy of GameOps') pins it.
- Read-model projection listeners keep writing their own read model directly (the established projection convention; not an Action).
- Behaviour, routes, responses and permissions stay the same; the existing feature tests are the regression net, plus a denial test per Action (audited `authorization.denied`).

## D2. Participant operations (amends ADR-0015, D-CHT-14)

ADR-0015's capability check assumes a console permission; until now no participant-facing Action was converted. Participant writes (post a line, mark read, heartbeat) and reads (room history) have no permission a participant holds. **Ruling:** Platform adds `Konventix\Platform\Authorization\Capability::Authenticated = 'platform.authenticated'`; `Actor::can()` grants it to every `user`-type actor (system actors pass as today; `api_token` actors do not unless a later ADR says so). Participant Actions and Queries declare it and put the real rule in `authorize()` / `for()` — for rooms, the registry's `canRead`/`canWrite`/`canModerate`. A participant-surface denial answers **404** (the room and gallery rules already require it); console denials stay 403. Business refusals (muted, locked, rate-limited, too long) are not authorization denials and keep their own exceptions and messages. ADR-0015 gets a dated amendment paragraph recording this.

## D3. Slice 10 — Agenda, Sponsoring, Content, Gallery

One task per module (Agenda 7, Sponsoring 4, Content 7, Gallery 11 Actions after counting only real Actions and adding the missing `DeleteAgendaItem` / `SendEntryTestMail`, their controllers and console reads), each with its architecture test; then the push task. Gallery's protected-media reads (`GalleryMediaController`) become a participant Query under D2.

## D4. Merge listeners write their module's tables directly

The `Move<Module>DataOnAccountsMerged` listeners of B8 are not Actions. Like the read-model projection listeners (D1), a merge listener writes its own module's primary tables directly — a set-based `update … where <user column> = merged` — inside the merge transaction, and is not reached through `ActionDispatcher`. Converted modules that hold person columns (Community and Content) keep this; Agenda, Sponsoring and Gallery hold no person column and register no merge listener: the merge is an operator-gated whole-person operation whose gate (`identity.manage-users`) is checked once, on the merge route. The per-module `AuthorizationArchitectureTest` pins Actions and controllers only, so a listener's own-table write is not a violation.

---

# Part C — Slices, testing, release

## C1. Slices (one release, pushed per slice)

| Slice | Content | Spec |
|---|---|---|
| 1 Rooms foundation | Platform room registry + hook, `EventRoomSubject` (shoutbox unchanged), room/message columns, per-kind retention and sweep, `RoomMessageSubjectType`, GDPR, ADR-0078 | A3, A7.3, A7.4 |
| 2 Competition rooms | Competition and match kinds, `MatchHistoryRecorded` + system lines, `RoomWall`, panels on competition and match pages, chat link + unread dot in Next games, read markers | A3.2, A3.4, A6, A7.1 |
| 3 Live state | lock/close/reopen broadcasts, pushed mute changes, presence list + `presence.changed`, hub visitors, heartbeat throttle and MGET, aria-live | A5 |
| 4 Game bridge | CHAT parsing and filters, `GameChatReceived`, `MatchHandler::say` + sanitizer + relay limits, metrics, Telescope | A4 |
| 5 Desk inbox + results mode | desk inbox, desk channel, `RoomActivity` contract, inline moderation, staff badge; `GameServerResultMode` with all four modes | A7.2, A8 |
| 6 GameOps/Competition hardening | #421, #422, #423, #424, #375 bundle, #332 | B1–B5, B7 |
| 7 Protected proofs | #322 | B6 |
| 8 Account merge | #285 | B8 |
| 9 Profiles and notifications | #110, #413, #315 | B9–B11 |
| 10 ADR-0015 conversion | Agenda, Sponsoring, Content, Gallery (Community is converted inside slices 1–5 and 9) | D |
| 11 Static server catalogue | GameOps catalogue + desk picker | B12 |

Slices 6–9 do not depend on 1–5 and may be ordered by risk; 8 touches every module and runs last before the final review.

## C2. Testing and working mode

- Pest feature tests per action, channel and listener as named in each section; Vitest for `RoomWall`, live-state transitions, the emoji picker and the inbox reducers; contract test for the TMT2 rcon call.
- Architecture tests: no module answers room access for another module's kind; Competition never builds a public media URL for a proof; every per-person module listens to `AccountsMerged`.
- Working mode (operator, 2026-10-05): implementers run only the test files they touch, reviewers start as soon as a task is committed and overlap the next task, findings return as fix-ups or a later re-review, push after every slice, the MR pipeline runs the full suite. Final whole-branch review on the most capable model, one fix wave.

## C3. Docs, issues, release

- ADR-0078 (rooms answered by their subject's module; amends ADR-0067). SPEC amendments: Community (rooms, sources, retention per kind), Competition (#116 scope, results mode, D-CMP-11/12 wording, proofs), GameOps (bridge), Identity (merge moves data), Messaging (archive, reply topic). `docs/operations.md`: desk inbox, relay metrics and throttling, `competition:protect-proofs`, merge report, runbook line from B4.
- Issues: close #116, #352, #421, #422, #423, #332, #322, #285, #110, #413, #315; tick the covered items of #324, #375, #424 and leave them open with what remains.
- Release 0.21.0 (app + chart lockstep) only on operator request, after 0.20.0.
