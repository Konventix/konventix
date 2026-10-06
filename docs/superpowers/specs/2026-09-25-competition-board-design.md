# The Competition Board: planning and running an event's tournament programme (#117)

Date: 2026-09-25. Status: approved design (operator decisions 2026-09-25, recorded in §12). Not yet planned; release placement is the operator's 26.10 decision (post-1.0 as scoped on 2026-09-22).
Issue: #117 (Competition Board). Touchpoints, not scope: #179 (GameOps consolidation, §8), #116 (match chats), #106 (timetable, shipped as Agenda).
Touches: Competition (owner), Agenda (a flag and a read model), Event (nothing; two more fields projected from events it already emits), Messaging (one template), GameOps (one listener, later).
Decisions this rests on: ADR-0003 (module activation), ADR-0004 (events and published APIs are the only coupling), ADR-0008 (semantic tokens), ADR-0009 (typed Data), ADR-0013 (capabilities), ADR-0014 (ULIDs, no cross-module FKs), ADR-0015 (an Action per write), ADR-0021 (Reverb), ADR-0024 (disciplines), ADR-0027 (event time is wall clock plus zone), ADR-0029 (operator console), ADR-0038 (unsaved-changes guard), ADR-0055 (console owes keyboard reachability and contrast), ADR-0059 (metrics and alerts), ADR-0062 (the discipline is the source of contest defaults), ADR-0068 (locales), D-CMP-15..25 (`2026-09-18-competition-design.md`), D-AGD-01..09 (`2026-09-23-timetable-design.md`).

Predecessor material read for this design: LanCore's `competition-board.md` (the full vision: backwards mapping, slack triple, breaks, scoring, locks, Play Next), its SRS COMP-SCH-001..010 (what was built: stage schedules, a match-count estimator, a conflict detector, a three-column Gantt with Reverb), and `docs/inventory/competition-gameops.md`. This design takes the forward-projected shape LanCore built, adds the live reconciliation and the per-person layer the vision described, and drops backwards mapping, slack triples and locks.

---

## 1. Goal

The Competition Board is the competition orga team's main tool before and during an event: one row per competition, one block per stage, the rounds inside, laid over the event's hours with the non-playing time drawn in. Before the event the organizer places the blocks from experience and sees whether the programme fits between the first match on Friday night and the hard end on Sunday morning. During the event the blocks fill from the results as they land, the projection sharpens, and the board answers the two questions the orga actually has: **how far behind are we**, and **who do we have to ask to play**. Slack ahead means the orga can relax; slack gone means the board names the stage, the round, the match and the person.

The constraint the design serves is SXLAN's: doors Friday 18:00, first matches around 22:00, every competition finished by Sunday 10:00, a night in between, and 15 to 30 competitions with a median multi-competition player in five to seven of them. Match length is not the variable. The gaps are: people playing another competition, attending a programme item, sleeping, hanging around. The board measures the gaps.

## 2. Facts the design rests on

Verified 2026-09-25 on `develop` (469681c2) and in `worktrees/competition`.

- **Scheduling today (D-CMP-21).** `competitions.starts_at` is an instant; a match carries `scheduled_at`, set by `ScheduleMatch` (one match) or `ScheduleRound` (every open match of a `(bracket, round)` at one instant). Both write `scheduled` / `rescheduled` history rows; `ScheduleMatch::announce()` emits `MatchScheduled` only once a timed match has both sides. The desk's `MatchBoard.vue` leaves later rounds empty "because only the desk knows how long the one before will run (the estimator is #117)". Nothing estimates anything.
- **No competition has an end.** There is no deadline column and no planned duration anywhere. Agenda renders a competition as an open-ended block (D-AGD-03: "the end is computed later (#117's estimator)").
- **`MatchState::Live` exists and nothing sets it.** A match goes `pending` → `scheduled` → `finished`. There is no `started_at`; `finished_at` exists. `MatchHistoryKind` already has `session_live` and `session_failed` for GameOps, unwritten.
- **Best-of and maps.** Every bracket format's typed settings carry `best_of` (default 1). A finished match stores one score per slot, so a Bo3 recorded 2:1 already says three maps were played.
- **Disciplines** carry `avg_match_minutes` (default 30), `team_size`, `allow_draws`, `requires_linked_provider` (ADR-0062). No min or max.
- **Stages.** `stages` has `sequence`, `format`, typed `settings`, `entry_source` (`signup` default), `advance_count` (nullable) and the `SeedSource` seam (`SignupField`, `RandomSeedSource`, `ManualSeedSource`). The console creates exactly one stage per competition; §7.3 says "modelled now, built later", and §14 records that "what 'the previous stage is done' means is not decided".
- **The generators are pure** (`Brackets/Formats/*Generator.php`) and run on any list of entrants; the standings calculators likewise.
- **Event summary.** `competition_event_summaries` carries `event_id, slug, name, state, timezone`, projected from `EventCreated` / `EventRescheduled` / the lifecycle events; `event:replay-details --with-state` backfills it. `EventCreated` and `EventRescheduled` both carry start, end and timezone. The summary does not store the times.
- **Console patterns.** Admin routes in `routes/admin/competition.php` on the operator host; the competitions index takes its event from `ConsoleSelection` and `ConsoleEventSources`; navigation through `NavigationRegistry` with `NavigationItem::AREA_ADMIN`; every admin controller checks `OperatorContext` (cross-operator 404). Desk components live in `resources/js/components/admin/desk/` (`MatchBoard`, `ResultDialog`, `ScheduleMatchDialog`, `SeedingPanel`, `VerificationQueue`, `DisputeList`); the bracket renderer in `components/bracket/` (`BracketView`, `BracketCanvas`, `BracketTable`).
- **Notices.** `Actions\Concerns\NotifiesRosterMembers` calls Messaging's published `SendMessage` API after commit, gated on the module, one message per user, failures logged. Templates are keyed strings; participant copy is German (ADR-0001, ADR-0068).
- **Agenda's contract out.** `AgendaItemPublished(agendaItemId, eventId, brandId, title, startsAt?, endsAt?)`, `AgendaItemRescheduled(…, startsAt?, endsAt?)`, `AgendaItemCancelled(…, reason?)`. Nothing consumes them. Agenda's competition read model (`agenda_competitions`) is projected from `CompetitionPublished` / `CompetitionRescheduled` / `CompetitionAnnounced`, ungated since #331.
- **Cache.** `CACHE_STORE=redis` (Valkey); precedents `Platform\Hub\HubLayoutResolver`, `Support\Queries\KnownIssues`, `Admission\Actions\ProjectEventPresence`.
- **Reverb.** Community's `ShoutboxMessagePosted` / `BroadcastToRoom` are the broadcast precedent; its card refetches a JSON endpoint on the ping and catches up on reconnect.
- **Capabilities and roles (D-CMP-23).** `ViewCompetitions`, `ManageCompetitions`, `ManageDisciplines`, `ManageEntrants`, `ViewEntrantContacts`, `CheckInEntrants`, `RecordResults`, `CorrectResults`, `ManageSchedule`. Tournament Desk = View, CheckIn, Record, ManageSchedule; Tournament Admin adds the rest.

## 3. Decisions at a glance

| ID | Decision | Section |
|---|---|---|
| D-CMP-26 | **Forward projection only.** A competition keeps its fixed `starts_at`; the board projects each stage's end forward from an organizer's estimate and reconciles it live from match data. No backwards mapping, no slack triple, no locks. | §4, §5 |
| D-CMP-27 | **Row = competition, block = stage, rounds inside the block.** Progress per block is two-dimensional: work done in best-of-aware map units, and dispersion across the bracket. | §5 |
| D-CMP-28 | **Non-progressing time is modelled as pauses**, `stop` or `slow`, owned by Competition per event, entered on the board or projected from a flagged Agenda item. Signup and check-in windows are drawn as phases on the row. | §4.2, §8 |
| D-CMP-29 | **A match is started by a person or a handler**: a side member, the desk or the board, or later GameOps' `MatchSessionLive`. `started_at` and `MatchState::Live` come from `StartMatch`; nothing is inferred for calibration. | §4.4 |
| D-CMP-30 | **The board controls; the desk stays.** The board's modals offer the desk's match actions plus the call to play; the desk remains the surface without the visualization. | §7 |
| D-CMP-31 | **The per-person layer is in scope**: blocking per block, a participant lens, and demand and collision rows. It ships last. | §5.3, §5.4, §11 |
| D-CMP-32 | **Pure projector, cached per event, pinged over Reverb.** Persisted state is what the organizer decides plus `started_at`; everything shown is computed, remembered in the cache, and forgotten by the listeners that broadcast the change. | §5, §6 |
| D-CMP-33 | **Loose coupling with Agenda in both directions**: Agenda flags an item as a pause and Competition projects it; Competition emits `CompetitionEndProjected` and Agenda closes its block. Either module may be off. | §8 |
| D-CMP-34 | **Multi-stage competitions are built now**, with "a stage is done when every match is settled and standings are calculated, or a leaderboard is closed" as the §7.3 answer. | §9.3 |
| D-CMP-35 | **Slack is measured against `must_finish_by`**, a nullable per-competition deadline defaulting to the event's end. | §4.3, §5.2 |
| D-CMP-36 | **No accessible table alternative for the Gantt.** ADR-0055 point 1 applies: the console owes keyboard reachability and contrast, which DOM/SVG on semantic tokens provides; no assistive-technology run is owed. | §7.5 |

## 4. The model

All tables `BelongsToBrand`, ULIDs, no cross-module FKs. Migrations are additive.

### 4.1 `competition_stage_plans`

```
id, brand_id, stage_id (FK within module, unique)
planned_starts_at timestamptz nullable   -- null: first stage → competitions.starts_at;
                                         --       later stage → previous stage's projected end
turnaround_minutes smallint              -- per round: from "playable" to "last result", gaps included
reserve_minutes smallint                 -- per round, on top of the turnaround
entrant_count_override smallint nullable -- before the draw, when max_entrants is not the truth
leaderboard_minutes smallint nullable    -- a leaderboard stage has no rounds; this is its duration
calibrate boolean default true           -- apply the actual/planned ratio to remaining rounds (§5.2)
round_overrides json                     -- typed RoundOverrides: {"<bracket|round>": {turnaround, reserve}}
notes text nullable
timestamps
```

A plan row is created with its stage (defaults from §4.5) so the board never meets a stage without one; `competition:board-backfill-plans` creates rows for stages that predate the table. `turnaround_minutes` is the organizer's experience number and the design's central input: how long a round of this format at this event takes from the moment its matches can be played until the last of them is in, waiting and wandering included. Match length is inside it, not beside it.

### 4.2 `competition_pauses`

```
id, brand_id, event_id (plain ulid)
label string
starts_at timestamptz, ends_at timestamptz   (ends_at > starts_at, check constraint)
kind enum(stop|slow)
slow_factor decimal(3,2) nullable            -- required for slow, 0.05..0.95; the night at 0.30
agenda_item_id ulid nullable unique          -- set when projected from Agenda (§8.2)
timestamps
index (event_id, starts_at)
```

`stop`: no round progresses inside the window (a quiz, an all-visitor PUBG session, the opening). `slow`: rounds progress at `slow_factor` of their pace (the night: matches happen at the participants' own gusto). Pauses are event-wide; a per-competition exemption is not built (a competition the orga wants to keep going through a stop window is planned around it by hand).

### 4.3 `competitions.must_finish_by`

Nullable instant. Null means the event's end from the event summary. Set on the competition form (`ManageCompetitions`). The board reads it for slack (§5.2) and nothing else; the lifecycle does not enforce it.

Beside it, `competitions.projected_ends_at_announced` (nullable instant) remembers the last projected end told to the outside through `CompetitionEndProjected` (§8.3).

### 4.4 `competition_matches.started_at` and `StartMatch`

`started_at timestamptz nullable`. `Actions\StartMatch` moves a `scheduled` (or `pending` with both sides, when the desk starts an untimed match) match to `Live`, sets `started_at`, writes a `started` history row (new `MatchHistoryKind::Started`; `session_live` stays GameOps' own kind and is written beside it when the handler is the starter) and forgets the board cache (§6). Refused for a bye, an empty slot, a finished or cancelled match, a disputed match, and outside `SignupClosed`/`Running`. Callers: `TournamentDeskController::start` and the board's Tree tab (`ManageSchedule`); `MatchPageController::start` for a member of either side (the page's existing side rule, `throttle:competition-participant`); later a GameOps listener on `MatchSessionLive` (§8.4). Starting twice is a no-op, not an error: two sides pressing the button at once is the normal case.

`RecordMatchResult` and `RecordResultAtDesk` accept a match that was never started (a result is a result) and leave `started_at` null; such a match contributes no measured duration.

### 4.5 Defaults

Turnaround and reserve defaults per format and round position, brand-independent, in `Board\Estimation\TurnaroundDefaults` (a pure class, the predecessor's `RoundDurationDefaults` re-read as turnaround rather than duration):

| Format | Early rounds | Quarter-final | Semi-final | Final |
|---|---|---|---|---|
| Single / double elimination | 45 + 10 | 55 + 10 | 65 + 15 | 75 + 20 |
| Swiss | 50 + 10 (flat) | | | |
| Round robin, group stage | 45 + 10 (flat) | | | |

Minutes as turnaround + reserve. Double elimination's losers' rounds take the winners' defaults by distance from their own final. A plan row is created with the format's flat values; the per-position table is applied by the estimator when no override exists. These numbers are starting points for a brand's first event, and the organizer overwrites them on the block; a later "learned defaults per discipline" is deliberately not built here (ADR-0062: better numbers are accepted into the discipline by an organizer, never written by a machine).

The discipline's `avg_match_minutes` is read as **minutes per map**. Expected maps per match by `best_of`: 1 → 1, 3 → 2.5, 5 → 4, 7 → 5.5 (the statistical expectation between two even sides, as the predecessor used); an odd `best_of` outside the table takes `(n + 1) / 2 + (n − 1) / 4`.

## 5. The projection

`Board\BoardProjection::for(eventId)` builds one `BoardData` (typed, ADR-0009) from the module's own tables: competitions and their summary row, stages and plans, matches and slots, entrants, teams and members, participant profiles, pauses. Every number below comes from a pure calculator under `Board\` with an array-in, value-out signature and no facade, tested like the generators (§10).

### 5.1 The estimate per stage (`Board\Estimation\StageEstimator`)

Inputs: format and settings (`best_of`), the entrant count, the discipline's minutes per map, the plan row, the event's pauses, and the stage's anchor (its planned start or, when null, the previous stage's projected end or the competition's `starts_at`).

**Entrant count**, in order: the drawn matches when the stage is drawn (the truth); `entrant_count_override`; for the first stage, ready entrants (registered and, for a check-in competition, checked in) once signup is closed, else `max_entrants`, else the count of registered entrants, else 8; for a later stage, the previous stage's `advance_count`.

**Round shape.** The estimator runs the stage's pure generator on placeholder entrants and counts matches per `(bracket, round)`, byes excluded. The estimate and the draw therefore never disagree on how many rounds exist or how many matches each holds. Swiss, which pairs one round at a time, gets `ceil(log2 n)` rounds of `floor(n / 2)` matches from `SwissGenerator`'s own round rule. A leaderboard stage has no rounds and takes `leaderboard_minutes`.

**Per round**: match count, expected maps, `play_minutes = maps × minutes_per_map`, `turnaround` and `reserve` from the override, else the defaults table, floored at `play_minutes` (a turnaround shorter than the play time is a typo). The three whisker values #117 asked for are derived, not typed: low = `play_minutes`, box = `turnaround`, high = `turnaround + reserve`.

**Laying out.** Rounds run end to end from the anchor, each occupying `turnaround + reserve` of *progress time*. Progress time is mapped onto wall-clock time through the pauses: inside a `stop` window the clock advances and progress does not; inside a `slow` window one minute of progress costs `1 / slow_factor` minutes of clock. A round that starts inside a stop window starts at its end. The result per round is `planned_starts_at` / `planned_ends_at`; per stage the planned window is the first start to the last end.

### 5.2 Reconciliation (`Board\Reconciliation\StageReconciler`)

Runs on the estimate and the stage's actual matches; produces the projected window and per-round actuals.

- A **finished round** (every match settled, byes and cancellations included) takes its actual span: from the earliest `started_at` (else `scheduled_at`, else the previous round's end) to the latest `finished_at`. Its planned span is kept beside it for the drift display.
- The **current round** (the earliest round with an open match) projects its end as the later of its planned end (shifted by the accumulated delay) and `now + remaining_share × turnaround`, where `remaining_share` is the unfinished fraction of its expected maps. A projected end is never earlier than now while a match is open.
- **Later rounds** slide by the accumulated delay, re-laid through the pauses from the current round's projected end.
- **Calibration.** Per competition, the ratio of actual to planned turnaround over its finished rounds (map-weighted), clamped to `[0.5, 2.5]`, multiplies the remaining rounds' turnarounds. On by default; the Plan tab shows the factor and lets the organizer pin it to 1 (`calibrate: false` on the plan row, §4.1).
- A stage that has not started keeps its estimate, anchored to the previous stage's projected end.

The plan is never rewritten by the engine. Only the projection moves.

### 5.3 Metrics per block, row and person

**Per block (stage).**

- *Windows:* planned and projected, both returned; the drift is `projected_end − planned_end`.
- *Work done:* `maps_played / maps_expected`. A finished match counts the sum of its slot scores (a forfeit or a 1:0 walkover counts one map); a live match counts half its expected maps; open matches zero; byes nothing on either side.
- *Dispersion:* `left` = the earliest round with an open match, `right` = the deepest round with a finished match; `dispersion = (right − left) / max(1, rounds − 1)`, clamped to `[0, 1]`. Returned with the two round labels so the box-plot markers can be drawn at their positions.
- *Blocking:* over the block's open matches whose sides are both known, the share whose entrant rosters include a person who is currently live, or due (`scheduled_at ≤ now`, not finished), in a match of **another** competition; plus `entrants_elsewhere`, the count of the block's active entrants with such a person. Drives the fill colour.
- *Status:* `not_started`, `running`, `stalled`, `done`. Stalled: open matches exist, no pause is active, and `now − last_result_at > 1.5 × turnaround` (or `> 1.5 × turnaround` since the round became playable when it has no result yet).

**Per competition (row).**

- *Slack:* `must_finish_by (or event end) − projected end of the last stage`, signed minutes. States: `ahead` (slack ≥ remaining reserves + 60 min), `on_track` (≥ remaining reserves), `behind` (≥ 0), `critical` (< 0). "Remaining reserves" is the sum of `reserve` over unfinished rounds.
- *Phases:* `signup_open` (`signup_opens_at`..`signup_closes_at`), `signup_closed` (..first stage start), `check_in` (`check_in_opens_minutes_before` before `starts_at`..`starts_at`), each with its instants for the thin bands.

**Per person (the lens).** For every person on the roster of any entrant of the event's competitions: `open_matches` (both sides known and `pending`, `scheduled` or `live`) across competitions with competition, stage, round and the other side; `live_match`; `next_up` (the earliest by `scheduled_at`, then round); `load` = the number of open matches playable now (its round is the current round of its stage); `blocks` = the number of distinct stages waiting on them. Sorted by `load`, then `blocks`. Names through `ParticipantProfile`, never Identity.

### 5.4 Demand rows (`Board\Demand\DemandSlicer`)

The event window is cut into boxes (`box_minutes`, 30 by default, a query parameter of 15/30/60). For each planned-or-projected round that is not finished, its expected participant-minutes (`matches × sides × team_size × turnaround`) are spread evenly over its projected window; the sum per box is `demand`. A stop pause zeroes a box, a slow pause multiplies it by the factor. For collisions: for each person, the projected round windows of their open matches; where two overlap, the overlap minutes are `collision`; per box `collision_factor = collision / max(1, demand)`. Finished work contributes nothing: the rows show what is still to be played.

## 6. Freshness: cache, listeners, broadcast, tick

- `BoardProjection::for()` is wrapped in `Cache::remember("competition:board:{eventId}", 300 s)`. The five-minute floor exists because stalled, due and slack move with the clock, not only with events.
- **Forget and ping.** One listener class, `Board\Listeners\RefreshBoard`, registered for: `MatchScheduled` (internal dispatch), `MatchStarted` (new internal event from `StartMatch`), `MatchFinished`, `MatchResultCorrected`, `MatchCancelled` (when it exists), `EntrantRegistered` / withdrawn / disqualified / checked-in, `CompetitionPublished` / `Rescheduled` / lifecycle transitions, the plan and pause Actions, `StageGenerated` / reset, and `ProjectAgendaPause`. It forgets the key and broadcasts `CompetitionBoardChanged(eventId, version)` on the private channel `competition-board.{eventId}`, authorised by `ViewCompetitions` plus `OperatorContext`. The version is `now()->getTimestampMs()`; the client refetches when it sees a version newer than its own.
- **The page** loads `BoardData` as an Inertia prop and refetches `GET admin/competitions/board/data?event=…&box=…` (JSON, the same Data) on the ping; without a socket it polls every 60 s. On reconnect it refetches once.
- **The tick.** `competition:board-tick`, scheduled every five minutes, for every event whose summary state is live and whose competitions are not all finished: recomputes the projection (warming the cache), emits `CompetitionEndProjected` where the projected end moved by more than 15 minutes since the last emission (§8.3), and refreshes the gauges (§9.5). It is a command so it can be run by hand in a test.

## 7. The surface

### 7.1 Placement and access

`GET admin/competitions/board` (`admin.competitions.board`), `routes/admin/competition.php`, operator host, behind `ViewCompetitions`, the module gate and `OperatorContext`. Event from `ConsoleSelection` as on the competitions index, with `?event=` as the explicit filter. Navigation entry "Competition board" in `AREA_ADMIN`, ordered after "Competitions". All writes are Actions behind `ManageSchedule` except `must_finish_by` (`ManageCompetitions`, on the competition form) and the match actions, which keep the desk's capabilities. Pages and components stay under ~300 lines; one `Data` object per endpoint with generated TS types; Wayfinder routes.

### 7.2 Layout

Three regions.

**Left column, per row:** discipline icon, competition name (link to its desk), status badge, and the slack chip (`+1:42` / `−0:18` on the four states' tokens).

**Timeline:** from the event's start to its end (event summary), rendered on the event's wall clock, day boundaries labelled. Zoom: whole event, one day, six hours; horizontal scroll; the visible range is kept in the URL hash so a reload lands where the orga was. Pauses as vertical bands across all rows: stop hatched, slow lighter, labelled at the top. The now cursor as a vertical line with the current time. A row begins with its thin phase bands (signup open, closed, check-in) and then one block per stage, in sequence.

**A block** draws the planned window as an outline and the projected window as a fill; the fill's height is work done; the fill colour follows the blocking ramp (a neutral token through warning to danger, ADR-0008 tokens, never palette values); inside it the two dispersion markers as a box-plot pair (left marker at the earliest open round's position, right marker at the deepest finished round's) joined by a line; a badge in the corner when `stalled` or the row is `critical`; the whiskers only on hover, as a thin line under the block from `play_minutes` to `turnaround + reserve`. A leaderboard block has no markers and shows verified entries over expected.

**Bottom rows:** the demand curve (bars per box) and the collision strip (a heat strip per box) on the same axis.

**Right drawer:** the participant lens (§5.3), collapsed by default, a person expands to their open matches, each a link that opens the block modal on its Tree tab with the match focused.

### 7.3 Interactions

- **Drag a block** horizontally to set `planned_starts_at` (snapped to 5 minutes). **Drag its right edge** to scale the stage's turnarounds and reserves proportionally to the new width, writing per-round overrides (the predecessor's scale-to-minutes rule, minimum `play_minutes`). Both are `UpdateStagePlan`; both run through the unsaved-changes guard (ADR-0038) as a pending change with Save / Discard, not a write per pixel. A drag shows a tooltip with the new start and end.
- **Hover a block:** the tooltip with rounds, planned and projected windows, work done, dispersion, blocking, the calibration factor.
- **Click a block:** the block modal (§7.4).
- **Click the axis** (or the "Pauses" button): the pause editor, a list with add, edit, delete for hand-entered pauses; an Agenda-sourced pause shows the item's title and a link to the programme editor and is not editable here.
- **Right column of the row header:** a link to the desk, and the "must finish by" value (read-only; edited on the form).

### 7.4 The block modal

Four tabs; the modal keeps its tab in the URL query.

- **Plan.** `planned_starts_at` (empty = follows), `turnaround_minutes`, `reserve_minutes`, `entrant_count_override`, `calibrate`, `notes`, and the per-round table: round label, matches, expected maps, play minutes, turnaround, reserve (each editable as an override, with a "reset" per row), planned window, projected window, actual span when known. A button **Apply plan to round** per open round runs `ScheduleRound` at the round's planned (or projected, the orga chooses) start, which is the only path from the plan into `scheduled_at` and therefore into `MatchScheduled`.
- **Tree.** `BracketView` (canvas and table as on the desk) with matches marked `live`, `next up` (current round, both sides known, not started) and `blocked` (a side has a person live elsewhere); per match the desk's dialogs: start (`StartMatch`), schedule (`ScheduleMatchDialog`), record / correct / resolve (`ResultDialog`), and check-in of a side. A leaderboard stage shows `VerificationQueue` instead.
- **People.** The block's active entrants with their rosters, each person's current whereabouts (live in X / due in Y / free), and the count of matches they hold up here.
- **Call to play.** One button per open round and one for the block: "Ask them to play". Sends the notice (§8.5) to the members of every side of every open match in scope; shows the last call's time per round and disables the button for 15 minutes after it. When Messaging is off the tab says so and the button is absent.

### 7.5 What the surface does not do (D-CMP-36)

No table alternative to the Gantt, no screen-reader narrative of the timeline. Blocks are DOM/SVG elements with `tabindex`, a name ("CS2 Cup, Playoffs") and a description (state, slack, work done) so the modal is reachable by keyboard; contrast comes from the token pairs ADR-0008 guards. The board is a desktop tool; below ~1024 px it shows the row list with slack chips and the block modals only.

Console copy is English in Competition's catalog (ADR-0068). The participant-facing notice (§8.5) is German.

## 8. Contracts

### 8.1 Event, in

`competition_event_summaries` gains `starts_at` and `ends_at` (wall clock, interpreted with the row's `timezone`, ADR-0027). `ProjectEventSummary` writes them from `EventCreated` and `EventRescheduled`, which already carry them. `event:replay-details --with-state` backfills; added to operations.md's post-rollout list.

### 8.2 Agenda, in: the pause flag

- `agenda_items.competition_pause` string(8) nullable (`stop` | `slow`) and `competition_pause_factor` decimal(3,2) nullable; set in the programme editor as a select on the item form ("Pauses tournaments: no / fully / slows them (factor)"). Only a published item with both times set can carry the flag (a check in the Action; the open-ended shapes cannot bound a pause).
- `AgendaItemPublished` and `AgendaItemRescheduled` gain `competitionPause` (`?string`) and `competitionPauseFactor` (`?float`). `AgendaItemCancelled` is unchanged. Agenda's SPEC and the timetable design §7 table are amended.
- Competition's `Listeners\ProjectAgendaPause`, **ungated** (a brand that switches Competition on later finds its pauses in place, the #331 precedent), upserts `competition_pauses` on `agenda_item_id` with the item's title, times and kind; a reschedule updates; a cancel, or a publish/reschedule without the flag, deletes.
- Agenda gains `agenda:announce-items`, a projection-only backfill on the `competition:announce-competitions` pattern: it emits `AgendaItemAnnounced(agendaItemId, eventId, brandId, title, startsAt, endsAt, competitionPause, competitionPauseFactor, published)` for every item; only `ProjectAgendaPause` listens; added to operations.md's post-rollout list.

### 8.3 Agenda, out: `CompetitionEndProjected`

New contract event in Competition's SPEC table:

| Event | Emitted when | Payload |
|---|---|---|
| `CompetitionEndProjected` | A plan or pause write changes a published competition's projected end, and by the tick when reconciliation has moved it by more than 15 minutes since the last emission | `competition_id`, `event_id`, `brand_id`, `planned_ends_at`, `projected_ends_at`, `at` |

`competition_stage_plans` is not where the last emission lives; `competitions.projected_ends_at_announced` (nullable instant) is, so the threshold is checked against what was last told, not against the previous computation. Agenda's `ProjectCompetition` listener writes `agenda_competitions.ends_at` from `projected_ends_at` and the public programme closes the block (D-AGD-03 delivered). `CompetitionRescheduled` keeps its meaning (the start moved).

### 8.4 GameOps

Nothing is built for GameOps here. Three things are fixed so #179 and the 0.10 GameOps spec can rely on them:

1. `MatchSessionLive` will be consumed by a Competition listener that calls `StartMatch` with the session's `started_at`, writing `session_live` beside `started`. A match started by hand before the session comes up is left alone.
2. The plan never emits `MatchScheduled`. Only **Apply plan to round** (`ScheduleRound`) does, and it announces exactly as today.
3. `MatchSessionFailed` and `SessionUnhealthy` will show as a badge on the match in the Tree tab and count the match as blocked; the board reserves the field (`DeskMatchData.sessionState`, nullable) and writes nothing to it now. **Delivered 0.21.0 (#423):** `ProjectSessionState` writes the badge, a session that closes or a match that ends clears it, and `Blocking::of()` counts a match whose session failed or is unhealthy as blocked.

### 8.5 Messaging: the call to play

Through `NotifiesRosterMembers` (published API, after commit, module-gated), template key `competition.call-to-play`, payload `EntrantNoticeData` extended with `roundLabel` and `opponentName`, topic and channels as the "scheduled" notice; German copy in the spirit of "Ihr seid dran: {competition}, {round} gegen {opponent}. Bitte meldet euch am Turnier-Desk oder startet das Match." `Actions\CallToPlay(stage, ?bracket, ?round, issuedBy)` writes `competition_play_calls` (`id, brand_id, stage_id, bracket, round nullable, issued_by nullable, issued_at`) for the 15-minute limit and the display, and refuses inside the window.

## 9. Capabilities, activation, multi-stage, time, GDPR, observability

### 9.1 Capabilities and roles

No new capability. `ViewCompetitions`: the page, the JSON endpoint, the channel. `ManageSchedule`: `UpdateStagePlan`, `CreatePause` / `UpdatePause` / `DeletePause`, `CallToPlay`, `StartMatch` from desk or board, **Apply plan to round**. `ManageCompetitions`: `must_finish_by`, the second stage (§9.3). Match actions in the Tree tab: exactly the desk's. The Tournament Desk role runs the board; corrections stay with the Tournament Admin.

### 9.2 Activation (ADR-0003)

Pennant `competition` at every enforcement point: route, navigation, JSON endpoint, channel authorisation, the tick (skips brands with the module off), `CallToPlay`. `ProjectAgendaPause` is ungated (§8.2). Agenda's flag exists regardless of Competition.

### 9.3 Multi-stage, built now (D-CMP-34)

The competition form gains **Add stage**: format, typed settings, `entry_source` (`previous_stage` or `signup`), `advance_count`; stages are ordered by `sequence` and a stage may be removed while undrawn. The §7.3 answer, recorded as a dated §14 entry in the competition design: **a stage is done** when every one of its matches is `finished` or `cancelled` and `CalculateStandings` has run for it, or, for a leaderboard, when the organizer closes it (`CloseLeaderboardStage`, a new Action, behind `ManageSchedule`). The next stage's draw becomes available then; its `SeedSource` is the previous stage's standings top `advance_count`. `StartCompetition` requires the **first** stage drawn; `FinishCompetition` (automatic) fires on the **last** stage's completion. `GuardsCompetitionLifecycle`'s "first result" reading for redraws applies per stage. The desk shows a stage switcher when a competition has more than one.

### 9.4 Time and GDPR

Instants throughout; typed and rendered on the event's wall clock through the existing helpers (ADR-0027). `must_finish_by`, pauses and `planned_starts_at` are typed in the event's zone.

Derived data (the lens, demand rows) is never stored. New stored personal references: `started_by` on the `started` history row (inside the existing payload pattern) and `competition_play_calls.issued_by`; `CompetitionGdprHandler` nulls both on erasure and lists both in the export. `ForgetAnonymizedParticipant` also forgets `competition:board:*` for the person's events, because the cached projection holds display names.

### 9.5 Observability (ADR-0059)

Gauges `competition_slack_minutes{brand,competition}` (running competitions only; cardinality is the event's programme) and `competition_stages_stalled{brand}`; counter `competition_calls_to_play_total{brand}`; all refreshed by the tick and on `RefreshBoard`. One alert: `competition_stages_stalled > 0` for 45 minutes → the desk's alert route. Dashboard: a "Tournament programme" panel with slack per running competition and the stalled count. `ObservabilityCoverageTest` extended.

## 10. Testing

**Pure calculators, no database, small array fixtures** like `Brackets/Formats` tests:

- `StageEstimator`: single elimination with 8 and 13 entrants (byes excluded from match counts), double elimination (winners, losers, grand final rounds and their default positions), round robin, group stage, Swiss, leaderboard; best-of map expectations; the whisker triple; a round crossing a stop window starts after it; a slow window stretches by `1 / factor`; the entrant-count ladder in order.
- `StageReconciler`: a finished round takes its actual span; the current round's projected end is never before now; later rounds slide and re-lay through a pause; the calibration ratio is map-weighted and clamped; `calibrate: false` pins it.
- Progress and dispersion: the "upper half finished, lower half untouched" case yields 50% work and dispersion 1; a Bo3 2:1 counts three maps; a live match counts half; byes count nothing.
- Blocking: a person live in another competition blocks the match here; a person due but not live counts as due; the same person twice on one match counts once.
- The lens: load counts only playable matches; `blocks` counts distinct stages.
- `DemandSlicer`: spread over boxes; stop zeroes; slow scales; collision minutes for one person in two overlapping rounds; the factor's denominator floor.
- Slack states at their thresholds.

**Feature tests (Pest, the module's `tests/`):** plan and pause writes need `ManageSchedule` and refuse on `Finished`/`Cancelled`; `StartMatch` from the desk, from a side member, refused for a stranger, for a bye, for a disputed match, idempotent on the second call; `CallToPlay` sends one message per user, refuses inside 15 minutes, does nothing with Messaging off; the board page and JSON endpoint render the typed shape for a seeded event and 404 cross-operator; every `RefreshBoard` trigger forgets the key and broadcasts once (the after-commit rule); `ProjectAgendaPause` on publish, reschedule, cancel and a cleared flag, and while Competition is off; `CompetitionEndProjected` on a plan write, on drift over 15 minutes, not under it; `ProjectEventSummary` writes the times and the replay backfills them; a second stage draws from the first's standings, `Finished` waits for the last stage, `CloseLeaderboardStage`; the tick warms the cache, emits, and refreshes gauges; export and erasure of the two new references; the feature-off short-circuit at every point; `ObservabilityCoverageTest`; `DryRunTest` walks the new admin routes.

**Frontend (Vitest):** the axis math (x for time, time for x, zoom ranges, day labels), the pause-band geometry, the drag payload (snap, proportional scaling, floors), the version comparison on the ping. No browser tests.

## 11. Definition of done and slicing

**Demo seed:** an event with a night `slow` pause and two `stop` pauses, a multi-stage competition (group stage → single-elimination playoffs), three single-stage brackets of different formats, a leaderboard, and rosters that overlap so the lens has something to say.

**Walkthrough:** plan a Friday night for the seeded event and read the slack chips; start the event; finish the upper half of a single-elimination stage and see 50% work with full dispersion; let a turnaround and a half pass and see the block stalled; send a call to play and find the notice in the message log; move a pause and watch the later blocks shift; watch `CompetitionEndProjected` close the block in the public programme. A full board read from cache on the seed in under 100 ms; a cold build in under 500 ms.

**Slices**, each an issue under #117 and its own merge request, in this order:

1. **Foundations.** Event summary times and backfill (§8.1); multi-stage in the console with the §14 amendment and `CloseLeaderboardStage` (§9.3); `StartMatch` at desk and match page (§4.4); `must_finish_by` (§4.3); `competition_stage_plans` and `competition_pauses` with their Actions and defaults (§4.1, §4.2, §4.5); `StageEstimator` and `StageReconciler` (§5.1, §5.2); `CompetitionEndProjected` with its announced marker (§8.3). No page yet beyond the form changes.
2. **The board.** `BoardProjection` with progress, dispersion, slack, blocking and the phases (§5.3 without the lens); the page, the timeline, blocks, pauses, the now cursor; the Plan, Tree and People tabs and **Apply plan to round**; the pause editor; cache, `RefreshBoard`, the channel, the tick (§6, §7).
3. **Agenda coupling.** The flag, the payloads, `ProjectAgendaPause`, `agenda:announce-items`, Agenda consuming `CompetitionEndProjected` (§8.2, §8.3).
4. **People and demand.** The participant lens, the Call-to-play tab with `CallToPlay` and the Messaging template, the demand and collision rows, gauges, alert and dashboard panel (§5.3 lens, §5.4, §8.5, §9.5).

Slices 1 and 2 are the minimum useful at an event. Slice 3 before 4 by operator decision (2026-09-25): the Agenda coupling integrates the board into the event itself, while the per-person layer is the most demanding slice in implementation and compute.

## 12. Decisions recorded (operator, 2026-09-25)

| # | Decision |
|---|---|
| 1 | The first iteration is **both** planning and live control, planning first as a shippable slice with the live layer designed in from the start. The board is the competition orga team's main tool. |
| 2 | **Forward projection only**, reconciled live from the competitions' own data; the orga estimates from experience and the picture sharpens through the event. Signup phases, night breaks, and stop windows (quiz, all-visitor sessions) are part of plan and view. Multi-phase competitions are in scope. |
| 3 | Pauses are **board-owned and optionally projected from a flagged Agenda item** (option C); Competition and Agenda stay loosely coupled and either may be off. |
| 4 | **Row = competition, block = stage carrying its rounds**; progress per block is multidimensional (maps played over maps expected, best-of aware; dispersion across the tree with its blocking effect). Details on hover, click and in modals with the live tree. |
| 5 | A match is **marked started by participants, the orga, or the GameOps match handler**. Match duration is not the problem; the gaps between matches are what the board measures. |
| 6 | The board offers **plan, observe, nudge and control** (option C); the desk stays as the surface without the visualization. |
| 7 | The **per-person layer** (blocking, lens, demand and collision rows) is in scope. |
| 8 | **Approach 1**, the pure projector computed on read, **with the cache** the platform already relies on. |
| 9 | Sections 1 to 6 approved as presented, with one change: **no accessibility alternative** for the board beyond what ADR-0055 asks of the console. |
| 10 | **Slices 3 and 4 swapped**: Agenda coupling before the per-person layer. |

## 13. Out of scope

Backwards mapping from a deadline, the slack triple, soft or hard locks, a scoring engine for "what to play next" beyond the lens (the Next Games card stays as it is), a player-facing "Play Next" recommendation, station or hardware capacity, per-competition pause exemptions, learned turnaround defaults written into disciplines, a Round entity in the schema (rounds stay derived from matches and the plan's overrides), the OBS overlay, match chats (#116), GameOps (#114, #115, #179).

## 14. Deviations found during implementation

Appended, never edited into the body.

### Slice 1 rulings (2026-09-29, #362)

Finish stays the organizer's button: `FinishCompetition` refuses while a multi-stage competition's last stage is not done, and single-stage competitions keep today's behaviour (plan ruling 1). `advance_count` lives on the stage people advance out of, a group stage advances the top `advance_count` by placement then group so the groups' winners come first, and per-group `advance_per_group` is not built (plan ruling 2). A later stage is seeded by standings, not by `SeedStage`: `GenerateBracket` draws a `previous_stage` stage from `PreviousStageField` in standings order, `SeedStage` refuses such a stage, and no `PreviousStageSeedSource` is registered (plan ruling 3). Parallel rounds are laid out as waves — `RoundShapeReader` collapses `group-*` brackets into one `group|n` round and assigns waves so a winners/one-bracket round *r* is wave *r*, a losers round *r* is wave *r+1*, and the grand final is `round + winnersRounds − 1`, with a wave lasting as long as its longest round (plan ruling 4). The per-position defaults apply to every round without an override while the block's `turnaround_minutes`/`reserve_minutes` still equal the format's flat defaults; once the organizer edits the block numbers, those apply to every round without an override instead (plan ruling 5). Event summary times are stored as strings (`Y-m-d H:i:s`) because they are wall-clock values, and `EventSummary::startsAtInstant()`/`endsAtInstant()` convert with the row's zone (plan ruling 12). `started_by` is the history row's `actor_user_id`, which `CompetitionGdprHandler` already exports and nulls, so no payload field was added (plan ruling 13). `MatchStarted` and `BoardInputChanged` live in `src/Board/Events/` and are not contract events; `CompetitionEndProjected` is a contract event in `src/Events/` (plan ruling 15). Pause writes refuse when the event summary's state is `concluded`, `cancelled` or `archived`, and on an Agenda-sourced pause; plan writes refuse on a terminal competition (plan ruling 17).

Four controller rulings also shaped this slice. **T5**: `PreviousStageField` orders a group stage by the entrant's rank *within its group* (placement, then points, then entrant id) before interleaving the groups, winners first, so advancement order among tied placements is deterministic under ties. **P1**: the `competitionOperator()` test helper makes its role name unique per call, so a test can call it twice without a second operator's 403 becoming a 404. **P4**: a previous stage without an `advance_count` hands its whole field on — the loader estimates a later stage's entrant count from the previous stage's own resolved entrant count, never a flat eight. **Drift**: the admin `Edit.vue` does not grow past its current size — new sections are extracted into their own components; `StagesPanel`'s `canManage` comes from a prop fed by the Gate rather than being hard-coded true; and `FinishCompetition`'s refusal message says "cannot finish".

### Slice 1 final-review fix wave A rulings (2026-09-29, #362)

**I1** (§5.2 last bullet): "a stage that has not started keeps its estimate, anchored to the previous stage's projected end" holds only up to the event running — once the event is running, an undrawn stage with no facts (and not a closed leaderboard) is laid from `max(anchor, now)` through the `ProgressClock` instead of keeping a past anchor, so idle time between stages does not read as headroom. **I2** (§5.1): the entrant-count ladder uses the ready-entrants count once signup is closed only when there are at least two of them; with fewer (a check-in competition between signup close and check-in opening), it falls through to `max_entrants`, then the registered count, then eight, exactly as if signup were still open. **I4** (§5.2): calibration is computed per competition, not per stage — `StageReconciler::reconcile()` inherits the map-weighted evidence (weighted observed/planned sums) from the stages before it in the same competition, adds its own finished waves' evidence, and applies the combined, clamped factor to its own remaining waves and to an unstarted stage's re-lay; `CompetitionTimeline::project()` threads the running evidence from stage to stage in sequence.

### Slice 2 rulings (2026-09-29, #363)

The Tree tab loads the desk's own `TournamentDeskData` for the stage rather than `BracketView`, which needs public slugs the console does not have (plan ruling 6). The console has no operator-level Reverb application yet: `configureEcho()` falls back to `VITE_REVERB_APP_KEY`, `CompetitionBoardChanged` ships on `private-competition-board.{eventId}` exactly as specified, the client subscribes only when a key is present, and the 60-second poll is the guaranteed path meanwhile — a follow-up issue is filed for the operator-level app (plan ruling 9). The board cache key carries the box size — `competition:board:{eventId}:{box}` — and `BoardCache::forget()` forgets all three at once (plan ruling 10). `DateTimeField` stays typed in the reader's zone; the board's axis and tooltips render on the event's wall clock instead, and a zone-aware `DateTimeField` stays a follow-up (plan ruling 11). "Stalled" reads `now − last_result_at` of the block's *current round*, or the moment that round became playable when it has no result yet (plan ruling 16). A drag's feedback is the pending-changes bar, naming each dragged block's new start and end on the event's wall clock; the block itself moves only on Save, and the live tooltip under the pointer (§7.3) stays a follow-up (plan ruling 20).

Two controller rulings narrowed the plan mid-slice. **P2**: `competition:board-tick` also writes a per-event gauge snapshot under `BoardCache::gaugeKey()` (`competition:board-gauges:{eventId}`) — a running competition's slack minutes by slug, and the event's count of stalled blocks across every competition — kept a little past the tick's five-minute interval (15 minutes) so `RefreshBoard`'s forget-and-ping, which only ever touches `BoardCache::key()`'s three box entries, never clears it; a `RefreshBoard` forget leaving the snapshot untouched is pinned by a test (`BoardRefreshTest`). Cost: the stalled alert lags up to five minutes behind a result instead of resetting on every one. **P3, narrowed further**: on top of the final review's restriction to `CompetitionRescheduled` and the five stage actions (Task 18), `competition:board-tick` itself re-announces `CompetitionEndProjected` only `onlyOnDrift`, so a tick is silent unless reconciliation moved a projected end by more than fifteen minutes since the last emission — a tick that finds nothing has moved announces nothing, proven by `BoardTickTest`'s second call.

Every `withoutBrandScope()` query this slice's demo seed (`DemoCompetitionSeeder::seedBoard()`) and `BoardCache`/`BoardTickCommand` add carries its own brand predicate, even where the id set it filters by is already brand-scoped upstream — the module's standing convention, restated in the implementer rules after three earlier slice-1 reviews flagged its absence (Tasks 15, 17, 19). The German catalogue gained `stage`/`stages`, `maps`, `person` and `reserve` on the as-is list across Tasks 19 and 23, and settled "Done" as *Erledigt* (Task 21) for cross-module consistency with the rest of the console. A board write the desk refuses — a plan or pause write `BoardWriteRefusedException` stops — is alerted on the board itself (`Board.vue`, `BlockModal`, `PauseEditor`), not silently swallowed (Task 23 fix round 1).

**Controller ruling P5** (found measuring this slice's read budget): `config/cache.php`'s `serializable_classes` allowlist (`.ai/rules/config.md`) did not name `BoardData` or its six nested `Board*Data` classes, so every *second* read of a cached board — the client's poll, a page reload, the tick's own warm re-read — came back `__PHP_Incomplete_Class` and threw, on real Redis, though never in the suite (the array store never serializes). All seven are added to the allowlist; enums nested inside them (`CompetitionStatus`, `SlackState`, `BlockStatus`) need no entry, because PHP's native enum serialization is exempt from `allowed_classes`. Measured cold/warm reads after the fix, on the dev stack, `BoardCache::remember()` for an event with two competitions: cold (cache forgotten) ≈ 39–40 ms, warm (cache hit) ≈ 0.4 ms — both well inside #363's cold < 500 ms / warm < 100 ms acceptance.

### Slice 2 final review fix wave rulings (2026-09-29, #363)

**Ruling P6**: the live ping is switched off until the console has its own operator-level Reverb application. The channel could never authorise on the admin host (no `/broadcasting/auth` route there) and, even where it could join, a ping would broadcast through whichever Reverb or Pusher app happened to be ambient on the Octane worker rather than an operator-level one — so `RefreshBoard` no longer dispatches `CompetitionBoardChanged`, and `useBoardFeed.ts` no longer subscribes to `competition-board.{eventId}`; it still forgets the event's cached boards on every trigger, and still re-announces the projected end on `CompetitionRescheduled` (ruling P3). The 60-second poll (ruling 9's guaranteed path) becomes the board's only refresh path. `CompetitionBoardChanged`, `BoardChannel` and the `routes/channels.php` registration stay in place, dormant, for the follow-up issue that adds the operator-level Reverb application. Cost: the board can be up to 60 s stale where it could previously refresh within one round trip of a write.

### Slice 3 rulings (2026-09-29, #364)

Only a published item with both times set can carry the pause flag: `SaveAgendaItem` refuses the flag without both times, a draft may carry it inertly, and it projects once the item is published. `SaveAgendaItem` also emits `AgendaItemRescheduled` when only the flag or factor of a published item changes, so a cleared flag deletes the projected pause; `AgendaItemRescheduled` gained a nullable `title`, appended, so a pause created by a flag added after publishing has a label (plan ruling 14).

Two controller rulings shaped this slice. **P7**: `ProjectAgendaPause` re-announces the event's projected ends through `AnnounceProjectedEnd::forEvent()` once per pause write or delete that actually changes `competition_pauses` — a flagged item published, rescheduled or unflagged, or unpublished — not only on the five-minute tick (ruling P3); the dispatch is unconditional on `BoardInputChanged` and gated on `ModuleGate::isActiveForBrand()` for the re-announcement itself, matching the pattern `BoardChannel`/`BoardTickCommand` already use. **P8**: `ProjectProgrammeCompetition::handleEndProjected()` ignores a projected end earlier than the block's own current `starts_at`, silently, keeping the old end rather than showing one before the block's own start. The hazard is real because a competition's start and its projected end are announced by two separate events, not one transaction: P3's re-announcement on `CompetitionRescheduled` means a start move is always followed by a fresh end, but the fresh end can still arrive after a stale one computed under the old start. A row with no start yet has nothing to guard against, and an unscheduled block's end is always taken. Pinned by `ProgrammeCompetitionEndTest`'s third test, which also proves the invariant the guard exists for: a later start followed by the fresh projected end it provokes always leaves `ends_at >= starts_at`.

### Slice 4 rulings (2026-09-29, #365)

"Messaging is off" cannot happen: Messaging is a kernel module (`$gateable = false`), so the call-to-play refusal set is only "inside the 15-minute window" and "Competition off for the brand" — the tab carries no "Messaging off" branch, and with no "scheduled" notice to copy a topic or channel list from, `competition.call-to-play` is sent like every other competition notice, with no topic key (plan ruling 7). Gauges are evaluated at scrape time and compute nothing there: `competition_slack_minutes` and `competition_stages_stalled` read a cached snapshot and report nothing for an event with none, and the `competition` label carries the competition's slug, never its ULID (plan ruling 8; which snapshot, below). The lens lists only people with at least one open match — §5.3's "every person on the roster of any entrant" would ship hundreds of empty, unclickable rows on a large event, so a person with nothing open is left out entirely (plan ruling 18). A call to play addresses only matches not yet being played, `pending` or `scheduled` with both sides known — a live match is already being played — and each side's notice names the *other* side as its opponent (plan ruling 19).

Slice 4 also carried two earlier controller rulings forward onto new code, and added one more. **P2** (Task 32): the two board gauges read `BoardCache::gaugeSnapshot()` — the tick's own per-event snapshot under `BoardCache::gaugeKey()` — never `BoardCache::peek()` on the per-box board cache, so a `RefreshBoard` forget between ticks cannot blank a gauge the way it blanks the board itself. **P5** (Task 29): the two `Board*Data` classes this slice added to `BoardData`'s tree, `BoardPersonData` and `BoardPersonMatchData`, went onto `config/cache.php`'s `serializable_classes` allowlist beside their five `Board*Data` siblings, caught by `BoardProjectionTest`'s allowlist-by-reflection regression test rather than in production. A third, new this slice: `CallToPlay::handle()` is race-safe through two locks taken inside the one transaction that also inserts the `PlayCall` row — `GuardsCompetitionLifecycle::guardStillBeingPlayed()` locks the competition row first (refusing a call on a competition that is not running), then `Stage::lockForUpdate()` locks the stage row before the 15-minute window is checked, so two concurrent calls to the same scope serialise on the stage lock and the second sees the first's freshly committed call before it can also pass the window check.

### Slice 4 final review fix wave rulings (2026-09-29, #365)

**Ruling P9** (I2): a call to play addresses each recipient once, per call. Ruling 19's "every open match in scope" reads literally for a round-scoped call — a round holds at most one open match per entrant — but the whole-block call (no `roundKey`) took it to mean every open match of every round at once, so a round-robin or group-stage entrant with several rounds still open received one notice per round instead of one for the call. The ruling narrows the block scope: it addresses only each entrant's *earliest* open match — `pending` or `scheduled`, both sides known, ordered by round then `scheduled_at` — never every round an entrant still has open. Two entrants paired against each other can be told about different matches when one of them still has an earlier one open elsewhere; a round-scoped call is unaffected. `CallToPlay`'s payload also stopped carrying a pre-rendered `roundLabel` (I1, below) and gained `bracketLabel`/`bracketLabelParams` alongside `roundLabel`/`roundLabelParams` as English catalog keys plus their placeholders, the same shape `support.request-notice`'s `titleParams` uses, so the label distinguishes winners/losers/group brackets in the recipient's own locale.

**Correction to Ruling P5** (final review, documentation drift): the paragraph above undercounts and misnames a lock. `BoardPersonData` and `BoardPersonMatchData` (Task 29) joined `config/cache.php`'s allowlist beside *seven* existing `Board*Data` siblings (`BoardData`, `BoardRowData`, `BoardPhaseData`, `BoardBlockData`, `BoardRoundData`, `BoardPlanData`, `BoardPauseData`), not five, and `BoardDemandBoxData` (Task 31) joined the same list for the same reason — ten `Board*Data` classes in total. `CallToPlay::handle()`'s two concurrent calls to the same scope serialise on the *competition* lock, taken first by `GuardsCompetitionLifecycle::guardStillBeingPlayed()`, not on the stage lock taken after it.

**M9 accepted** (carried from the slice 3 final review): a stale projected end can stand for up to one tick — five minutes — before `competition:board-tick` reconciles it against a fresher `starts_at`/`updated_at`. `competition:board-tick` only runs for a running event, so the window is bounded and the drift never reaches the public programme for longer than that. The real fix — comparing `starts_at`/`updated_at` under the lock before a projected end is written — stays a follow-up.

**Spec gap 2** (§9.5 "→ the desk's alert route"): there is no desk-specific alert route. `KonventixCompetitionStagesStalled` carries only `team: konventix`, the same label the dispute alert uses; a dedicated route is a follow-up if the desk ever needs to be paged separately from the rest of the team.

**Spec gap 3** (§9.5 "a 'Tournament programme' panel"): no separate panel was built. The stat and its timeseries were added to the existing *Tournaments* dashboard row instead, which already carries the programme's other tournament metrics.

### Follow-up #374 (2026-09-30) — ruling P6 lifted

The live ping is back on. The console has its own operator-level Reverb application (`docs/superpowers/specs/2026-09-30-console-reverb-app-design.md`, ADR-0025 amendment): `RefreshBoard` records every trigger in the request-scoped `BoardPingCoalescer`, which queues one `CompetitionBoardChanged` per event per request or job after commit on the `reverb-operator` connection; `useBoardFeed.ts` subscribes through `/admin/broadcasting/auth`. Unlike §6's original shape, the 60-second poll now runs all the time rather than only while the socket is down, and "Live" reflects the connection state as well as the subscription.
