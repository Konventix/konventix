# GameOps review, lens "contract": Competition ↔ GameOps and module boundaries

Reviewer 2 of 3, part of the [GameOps architecture review](README.md). Tree: tag `v0.44.2` (`c259aec03`). Paths are relative to the tree unless they start with `docs/`. Read only: grep, sed and git only. No tests run, no database read. "Verified" means traced in code. "Suspected" means inferred and not exercised.

Naming note: the brief's `MatchConnection` is the bracket edge model (`competition/src/Models/MatchConnection.php:13-16`, "the winner of match A becomes slot 2 of match B") and has nothing to do with GameOps. The player-facing connect payload is `competition/src/Data/MatchConnectData.php`. That file is what I review below.

---

## 1. As built

### 1.1 What crosses the boundary

```
                    GameOps                                         Competition
  game_ops_games ── engine (enum cs2|manual), is_active
  game_ops_game_modes ── key, name, team_size, spawnpoint_template, ttl, lead
        │
        │ GameCatalogued {gameId, brandId, name, slug, iconMediaId,
        │                 engine:string, modes:[{key,name,teamSize}]}
        │ GameRetired {gameId, brandId}
        └──────────────────────────────────────────────▶ competition_game_catalogue (picker read model)
                                                              │ editor: game → mode → map pool
                                                              ▼
                                                        disciplines {kind, game_id, game_mode, map_pool,
                                                                     team_size, requires_linked_provider,
                                                                     game_server_results}
                                                        stages.settings.best_of
                                                              │ ScheduleMatch (only kind=video_game passes game)
        ◀──────────────────────────────────────────────────── │ MatchScheduled {matchId, competitionId, eventId, brandId,
  UpsertMatchSession                                          │   ?gameId, ?gameMode, round, scheduledAt, entrantIds,
   (ignores: null/unknown/retired game or mode, manual)       │   memberUserIds, bestOf, mapPool, entrantNames}
  game_ops_match_sessions (frozen snapshot)                   │ MatchFinished / MatchCancelled
        │                                                     │
        │ MatchSessionLive {host, port, tvPort, serverPassword, startedAt, deploymentId}
        │ MatchSessionFailed {reason:string}  SessionUnhealthy/Recovered  MatchSessionClosed
        │ MatchSessionResultReported {scores: entrant⇒maps won, winner, maps}
        │ DeploymentDestroyed
        └──────────────────────────────────────────────▶ competition_match_servers (badge, connect line)
                                                         RecordReportedResult (per GameServerResultMode)
                                                         StartMatch at startedAt
```

### 1.2 What is data, what is enum, what is hard-coded (contract-relevant only)

| Concept                                         | Owner                               | Form                                                                            | Crosses the boundary as                                   |
| ----------------------------------------------- | ----------------------------------- | ------------------------------------------------------------------------------- | --------------------------------------------------------- |
| Game, its modes, mode key, team-size suggestion | GameOps                             | data                                                                            | `GameCatalogued` (key, name, teamSize)                    |
| Engine (handler selector)                       | GameOps                             | enum `GameEngine` (`cs2`, `manual`)                                             | raw string `engine`                                       |
| "Does Konventix control servers for this game"  | GameOps                             | method `GameEngine::controlsServers()` (`game-ops/src/Enums/GameEngine.php:26`) | **not at all**. Competition re-derives it from the string |
| Spawnpoint template, TTL, lead minutes          | GameOps                             | data per mode                                                                   | not at all (correct)                                      |
| Map pool (the selection)                        | Competition (D-GOP-08)              | data on discipline                                                              | `MatchScheduled.mapPool`                                  |
| Map rules (required, format, ≥ best-of)         | split                               | hard-coded: required + TMT2 regex in Competition, ≥ best-of in GameOps          | nothing                                                   |
| Best-of                                         | Competition (stage)                 | data                                                                            | `MatchScheduled.bestOf`                                   |
| Sides = exactly 2                               | GameOps                             | hard-coded (`SessionSnapshot::sidesProblemFor`)                                 | nothing. A failure at announce                            |
| Steam needed by the handler                     | GameOps                             | hard-coded `'steam'`                                                            | nothing                                                   |
| Steam needed to sign up                         | Competition                         | data `requires_linked_provider`                                                 | n/a                                                       |
| Does a game report results                      | GameOps (implicit: session or none) | implicit                                                                        | nothing. Competition guesses                              |
| What a result does                              | Competition                         | enum `GameServerResultMode`, discipline default + competition override          | n/a                                                       |
| Failure reasons                                 | GameOps                             | enum `FailureReason`                                                            | string, copied by hand into 3 Competition places          |
| Join link scheme                                | GameOps `Servers\JoinLinks`         | hard-coded per `ServerKind`                                                     | nothing. Competition builds `steam://` itself             |

### 1.3 What is sound (verified, keep it)

- **The import boundary holds.** Competition `src/` imports only `Konventix\GameOps\Events\*` (9 files, grep). GameOps imports only `Competition\Events\*`, plus Identity, Event, Community and Compliance events and Compliance audit/GDPR contracts. No cross-module table reads: grep finds no `game_ops_` in Competition and no `competition_`/`disciplines` table in GameOps. A test guards it: `competition/tests/GameOpsBoundaryTest.php` ("imports GameOps only through its Events namespace") and `game-ops/tests/BoundaryTest.php`.
- **Events are scalars and additive.** New fields arrive as defaulted constructor parameters (`competition/src/Events/MatchScheduled.php:41-56`, `bestOf = 1`, `mapPool = []`, `entrantNames = []`). Every cross-module listener is synchronous and in-process, and there is one deployable. So there is no wire-versioning problem: "additive with defaults" is enough for shape. The gap is semantic versioning of open string vocabularies (CONTRACT-06).
- **The projections are idempotent and ordered.** The catalogue upserts on `game_id` (`competition/src/Listeners/ProjectGameCatalogue.php:26-42`). The session badge orders events by `state_at` and `match_session_id` (`competition/src/Listeners/ProjectSessionState.php`).
- **Drift guards that exist:**
    - A mode key never changes (`game-ops/src/Actions/SaveGame.php:31-35, 225`).
    - A mode with sessions cannot be removed (`SaveGame.php:198-218`).
    - A switch _to_ `manual` is refused while sessions are open (`SaveGame.php:129-148`).
    - Team size is only a suggestion and is frozen once a competition uses the discipline (ADR-0062; `competition/src/Actions/UpdateDiscipline.php:99-115`).
- **The ownership split matches ADR-0062.** Discipline is the source of contest defaults. GameOps keeps templates, TTL and credentials. `game_server_results` is correctly Competition's: it is sporting authority.

---

## 2. Findings

### CONTRACT-01: No capability description crosses the boundary, so "is this automated?" is answered five different ways

- **Severity:** high. **Category:** missing abstraction / misleading generality. **Verified.**
- **Evidence:**
    - The catalogue event carries identity and the raw handler key only: `game-ops/src/Events/GameCatalogued.php:19-27` (`public string $engine, public array $modes` with modes `{key, name, teamSize}`). `GameEngine::controlsServers()` (`game-ops/src/Enums/GameEngine.php:26-29`) is used only inside GameOps (grep: `MatchHandlerResolver.php:39`, `UpsertMatchSession.php:79`, `SaveGame.php:131`).
    - Predicate 1, the discipline form. `competition/resources/js/components/admin/DisciplineIdentityCard.vue:28-33`: `props.catalogue.find(...)?.engine !== 'manual'`. This is a GameOps enum literal in Competition's frontend.
    - Predicate 2, the competition form. `competition/src/Data/DisciplineOptionData.php:35` is `hasGame: $discipline->game_id !== null`, used at `CompetitionEditResultsCard.vue:78` `v-if="selectedDiscipline?.hasGame"`. This form shows "Results from the game server" for a `manual` game and for a tabletop discipline that has a game. `competition/SPEC.md:467` ("Both forms show the setting only when the discipline runs a GameOps game") no longer describes one rule.
    - Predicate 3, the announcement. `competition/src/Actions/ScheduleMatch.php:178-186`: `$automatable = $discipline->kind->isAutomatable(); … gameId: $automatable ? $discipline->game_id : null`.
    - Predicate 4, the snapshot. `game-ops/src/Sessions/SessionSnapshot.php:38-41` returns null when `gameId` or `gameMode` is null.
    - Predicate 5, the upsert. `game-ops/src/Actions/UpsertMatchSession.php:62-80` checks active game, existing mode and `controlsServers()`.
    - #773 (open, for 0.45.0) plans a sixth: "Server: `guardGame()` verlangt den Map-Pool nur für Engines mit Server-Steuerung (`cs2`)", i.e. an engine literal in Competition PHP _and_ Vue.
- **Impact:**
    - Each new engine is a Competition release. Valorant without server control would be a second `manual`-like value, and every `!== 'manual'` silently treats it as server-controlled. Trackmania (track pool, no veto, n sides) or a Minecraft flavour _with_ server control would each need edits in `DisciplineIdentityCard.vue`, `GuardsDisciplineGame`, `DisciplineGameFields.vue` and `CompetitionEditResultsCard.vue`.
    - The operator expects that "a Game defines what it offers". Today the Game defines it only inside GameOps, and the consumer has to guess.
- **Recommendation (after SX31):**
    - Add a `capabilities` shape per mode to `GameCatalogued` (additive, defaulted so the backfill fills it):
        - `automated` (= `controlsServers`), `reportsResults`;
        - `mapPool: none|required` plus `minMapsFor(bestOf)` or a simple `mapsPerBestOf` rule;
        - `sides: 2|n`, `requiredAccount: steam|null`, `joinScheme: steam|address|null`.
    - Build it in one GameOps place, next to `CatalogueAnnouncement::of()`, from the engine and the handler.
    - Competition projects it into `competition_game_catalogue.modes` and exposes one helper, e.g. `GameCatalogueEntry::capabilitiesOf(modeKey)`, which every predicate above reads, including the TS option data.
    - Implement #773 with this flag instead of `engine === 'cs2'`. If #773 must ship first, keep the literal in one helper per side, not four.

### CONTRACT-02: A re-announcement without a usable game never retracts the existing session, so an orphaned session still leases a server and starts the Competition match

- **Severity:** high (correctness), with low likelihood at SX31. **Category:** correctness risk. **Verified by tracing; not exercised.**
- **Evidence:**
    - `game-ops/src/Listeners/UpsertSessionOnMatchScheduled.php:31-35`: `$snapshot = SessionSnapshot::ofMatchScheduled($event); if ($snapshot === null) { return; }`. A null `gameId`/`gameMode` happens when the discipline was unlinked or its `kind` changed away from `video_game` (`ScheduleMatch.php:178-186`).
    - `game-ops/src/Actions/UpsertMatchSession.php:62-75`: for an unknown or retired game or mode it logs `'GameOps ignored a scheduled match …'` and returns null _before_ the transaction, so an existing session is neither updated nor cancelled. Its `scheduled_at`, sides and pool stay as they were.
    - `game-ops/src/Console/LeadTickCommand.php:49-56`: due `waiting` sessions are selected by state and lead time only. There is no check of `game.is_active` or of the latest announcement.
    - `game-ops/src/Actions/RetireGame.php:35-40`: retiring only flips `is_active`. There is no open-session guard, unlike `SaveGame::guardEngine` (`SaveGame.php:129-148`), which refuses the comparable "stop automating" move to `manual`.
    - Downstream, `competition/src/Listeners/ProjectMatchSessionLive.php:112` dispatches `StartMatch` at the session's `startedAt`.
- **Impact:**
    - Unlink a CS2 discipline's game, switch its kind, or retire the CS2 game while matches are announced, and those matches' old sessions still lease a Spawnpoint server and configure TMT2. When the session goes live it starts the Competition match. If the match was rescheduled meanwhile, this happens at the _old_ time, because the reschedule was ignored.
    - The design's "ignored → no automation" rule (`docs/superpowers/specs/2026-10-05-gameops-design.md:234`) was written for the first announcement. Applied to a re-announcement it leaves stale state behind.
- **Recommendation:**
    - Before SX31, a runbook line: "If you unlink or retire a game, or change a discipline's kind, abandon its waiting sessions in GameOps → Sessions."
    - After SX31, two changes:
        - In `UpsertMatchSession`, when a non-terminal session exists for `competitionMatchId` and the new snapshot is null, unknown, retired or `manual`, cancel it the way `CancelSession` does (abort, release, `MatchSessionClosed(cancelled)`). The listener has to pass the match id even when the snapshot is null.
        - Give `RetireGame` the same open-session guard as `guardEngine`, or have it cancel waiting sessions. Optionally join `game_ops_games.is_active` in the lead tick.

### CONTRACT-03: The session snapshot is frozen at announcement; discipline and stage edits never reach GameOps, there is no replay, and the desk's Retry cannot repair a pool failure

- **Severity:** medium-high. **Category:** ops risk / projection goes stale silently. **Verified.**
- **Evidence:**
    - Only three callers ever emit `MatchScheduled`: `TournamentDeskController.php:165` (schedule), `CorrectMatchResult.php:424`, `AdvanceBracket.php:109` (grep `->announce(` / `ScheduleMatch::class`). `UpdateDiscipline::handle()` writes `game_id`, `game_mode`, `map_pool`, `kind` (`UpdateDiscipline.php:64-78`) and re-announces nothing. Stage `best_of` edits re-announce nothing either.
    - ADR-0062 (`docs/decisions/0062-…md:78-79`) promises that a discipline can be "created before its GameOps game exists … and linked to one later". Linking later does not reach matches that are already announced.
    - There is no backfill for matches: the console commands are `competition:announce-competitions`, `competition:announce-entrants` and `game-ops:announce-catalogue`, but no `announce-matches`. The listener is gated (`UpsertSessionOnMatchScheduled.php:27-29`). So turning GameOps on after the desk has scheduled leaves every scheduled match without a session. ADR-0004 asks for projections that are "idempotent and replayable" (`docs/decisions/0004-…md:37`). This one is idempotent, but nothing can replay it.
    - The desk offers Retry for every failed session (`game-ops/src/Sessions/DeskAffordances.php:30`). `RetrySession.php:64` acquires a server, and `game-ops/src/Jobs/ConfigureMatch.php:155-161` then re-checks the **stored** pool and fails again (`'The discipline has no map pool.'`, `SessionSnapshot.php:87`). Result: a lease is wasted and the same badge comes back.
- **Impact:**
    - At SX31, an organiser who notices a short or missing CS2 map pool after scheduling and fixes the discipline has fixed nothing. Every announced match must be rescheduled to re-announce it.
    - The same holds for a best-of change, a mode change and team renames: the sides' names are in the snapshot.
- **Recommendation:**
    - Before SX31 (no code):
        - a pre-flight check of the SX31 CS2 disciplines (see §5);
        - "GameOps on for the brand before the desk schedules";
        - a runbook line: "after changing a discipline's game, mode or pool or a stage's best-of, reschedule the announced matches; Retry does not pick up the change".
    - After SX31:
        - Competition re-announces every announced, unplayed match of a discipline when `kind`, `game_id`, `game_mode` or `map_pool` changes, and of a stage when `best_of` changes. One `announce()` loop after commit.
        - Add `competition:announce-matches` (chunked, like `announce-entrants`) as the replay.
        - In GameOps, refuse Retry, or answer "re-announce in Competition", for an announce-time failure (`failedAtAnnounce()` already exists in `UpsertMatchSession.php`).

### CONTRACT-04: The map pool's selection is Competition's by decision, but the map rules are TMT2's and are hard-coded on the wrong side

- **Severity:** medium. **Category:** boundary leak / duplicated rule. **Verified.**
- **Evidence:**
    - The ownership decision: D-GOP-08 (`docs/superpowers/specs/2026-10-05-gameops-design.md:52`) says "Sporting configuration stays in Competition. The discipline gains `game_mode` and `map_pool`". This part is deliberate and right.
    - Rule 1, required for every mode. `competition/src/Actions/Concerns/GuardsDisciplineGame.php:65-69` (`'A game mode needs a map pool.'`) and `DisciplineGameFields.vue:139` (`v-if="gameMode !== null"`). The design wrote this when only `cs2` existed (`gameops-design.md:366`).
    - Rule 2, TMT2's naming. `competition/src/Data/DisciplineData.php:88-96` reads "Each map as TMT2 names it: a map name, or a workshop id with a label". The editor's placeholder `de_mirage` and its help text (`DisciplineGameFields.vue:32, 172`) are CS2-specific.
    - Rule 3, pool ≥ best-of. Only GameOps checks it, at announce time (`SessionSnapshot.php:85-94`), against a best-of that Competition owns. The stage editor never sees it.
- **Impact:**
    - Minecraft Varo or "Tischtennis 1v1" under the `manual` engine is forced into dummy maps or "no mode" (#773's workaround).
    - Trackmania (track pool, no veto, track ids that are not TMT2's) and Valorant (map pool, different veto) both need Competition edits.
    - A best-of 5 stage over a 3-map pool is only found when matches are announced.
- **Recommendation:**
    - Answering the brief's question: the **pool is a discipline thing** (the sporting selection; D-GOP-08 stands). **Whether a mode has maps, how many a best-of needs and what a valid map id looks like is a game-mode thing**, and GameOps should publish it: `mapPool: none|required`, `minMapsFor(bestOf)`, optionally `mapIdPattern` and `suggestedMaps`. These would be part of CONTRACT-01's capabilities.
    - Competition then validates the selection against the published rule. It can warn at stage save when `best_of` exceeds the pool. GameOps keeps its announce-time check as the last line.
    - Per-stage pools stay a follow-up (`game-ops/TODO.md:54`).

### CONTRACT-05: "Requires Steam" is decided twice and never connected; the generic handler contract is Steam-shaped

- **Severity:** medium. **Category:** missing abstraction. **Verified.**
- **Evidence:**
    - Handler side, GameOps:
        - `game-ops/src/Jobs/ConfigureMatch.php:249-252` (`PlayerGameAccount::query()->where('provider', 'steam')`) and `:284` (`"… players have no linked Steam account"`). This applies to every engine that controls servers, not only to the TMT2 handler.
        - `game-ops/src/Listeners/ProjectPlayerAccount.php:46` (`PROVIDERS = ['steam']`).
        - The generic `game-ops/src/Matches/MatchSide.php:15-20` carries `public array $steamIds`.
    - Signup side, Competition: `disciplines.requires_linked_provider`, set by hand with no prefill and no warning (`competition/resources/js/components/admin/DisciplineDefaultsCard.vue:77-99`). A CS2 discipline may require nothing, or Discord.
    - ADR-0062's amendment (`docs/decisions/0062-…md:11-15`) says the "catalogue event may _suggest_ a linked-provider requirement the discipline form prefills from". That was not built: `GameCatalogued.php:19-27` has no such field.
    - Competition's desk wording assumes Steam: `MatchBoard.vue:60` (`missing_game_accounts: 'Steam accounts missing'`) and `ProjectSessionState.php:198`.
- **Impact:**
    - At SX31, a CS2 discipline without the Steam requirement lets teams in without Steam. The session fails `missing_game_accounts` at lead time. The desk's "Configure anyway" then leaves those players out of TMT2's team lists.
    - The next game breaks the generic contract: Valorant needs a Riot ID, Trackmania a Nadeo/Ubisoft account, a Minecraft match server a Microsoft UUID. `MatchSide.steamIds` and the `'steam'` literal in a generic job would have to change.
- **Recommendation:**
    - Answering the brief's question: **the account a handler needs is a property of the engine/handler (GameOps); the signup rule is a property of the discipline (Competition, ADR-0062)**. They must be linked by the catalogue, not by luck.
    - Before SX31: check that every SX31 CS2 discipline has `requires_linked_provider = steam`.
    - After SX31:
        - `MatchHandler::requiredAccountProvider(): ?string`;
        - `ConfigureMatch` reads it instead of the literal;
        - `MatchSide` carries `accountIds` plus a provider;
        - `GameCatalogued` mode capabilities carry `requiredAccount`;
        - the discipline form prefills it and warns when the discipline's rule differs;
        - Competition's badge text comes from the reason plus that provider.

### CONTRACT-06: Open string vocabularies are copied by hand across the boundary, with no test pinning them

- **Severity:** medium. **Category:** anti-pattern. **Verified.**
- **Evidence:**
    - Failure reasons are defined in `game-ops/src/Enums/FailureReason.php:13-18` and re-typed three times in Competition:
        - `competition/src/Models/MatchServer.php:52-55` (`FAILURE_REASONS`, "a plain string, because the set is GameOps' and Competition may not import its enum");
        - `ProjectSessionState.php:189-205` (`noteFor`);
        - `MatchBoard.vue:56-63` (labels).
    - Unknown values degrade silently. `MatchServer::isFailureState()` (`:87-89`) returns false, so `Board\Metrics\Blocking::sessionFailed()` (`:23-25`) does not count the match as blocked, and `sessionBadge()` shows nothing.
    - Engine values: the literal `'manual'` in `DisciplineIdentityCard.vue:31-32`.
    - The mode-key format exists twice: `DisciplineData.php:76` and `game-ops/src/Data/GameModeInput.php:30`.
    - No test compares the copies. A grep of all tests for `FAILURE_REASONS` or `FailureReason::cases` finds nothing, although ADR-0004's 2026-11-02 amendment lets tests import across modules.
- **Impact:** a new reason, for example a "no handler installed" for the next engine, or a renamed engine value, ships without the board noticing. The desk loses its "blocked" count and badge for exactly the new failure.
- **Recommendation:**
    - Cheapest: one contract test per pair that asserts `MatchServer::FAILURE_REASONS` equals `FailureReason` values and that the Vue label keys cover them.
    - Better, and still boundary-legal: move the contract vocabularies (`FailureReason`, the `MatchSessionClosed` reasons, the capability keys of CONTRACT-01) into `Konventix\GameOps\Events\…`, which Competition may import. Alternatively, have `MatchSessionFailed` carry `blocking: bool` and a stable desk message key, additively.

### CONTRACT-07: Match-server join links are built twice, and Competition hard-codes `steam://` for every match server

- **Severity:** low. **Category:** duplicated rule / misleading generality. **Verified.**
- **Evidence:**
    - ADR-0102 says join links are built in one place (`docs/decisions/0102-…md:40`: "`Servers\JoinLinks`"), and that place knows the server kind (`game-ops/src/Servers/JoinLinks.php:56-61`; Minecraft has no deep link).
    - Competition builds its own: `competition/src/Data/MatchConnectData.php:44-50` (`'steam://connect/'.$server->connect_host…`), whatever the game.
    - `MatchSessionLive` (`game-ops/src/Events/MatchSessionLive.php:16-24`) carries host, port and password, but no scheme and no client version. GameOps' own servers page shows the same match server with a TV link and "Version x" (`EventServersPage.php:107-110`). Competition's hub card and match page (`NextGameData`, `MatchPageData`) cannot show the version (ADR-0102 point 10, `:75`).
- **Impact:** none for CS2 at SX31. The first non-Steam match server, for example a Minecraft match server, gets a broken `steam://` link on the hub card.
- **Recommendation (after SX31):** add `joinUrl`, `joinScheme` and `clientVersion` to `MatchSessionLive`, additively, built by `JoinLinks` and `ClientVersion`. The event already carries `serverPassword` to the same reader, so this exposes nothing new. `MatchConnectData` then renders what it was given.

### CONTRACT-08: Two overlapping taxonomies for "not a game we run", and nothing ties `kind` to `game_id`

- **Severity:** medium. **Category:** boundary leak / misleading generality. **Verified.**
- **Evidence:**
    - Competition has `DisciplineKind` (`video_game`, `tabletop`, `quiz`, `judged`; `isAutomatable()` = video game, `competition/src/Enums/DisciplineKind.php:22-34`). GameOps has `GameEngine::Manual` ("no server control"). Both mean "Konventix runs nothing".
    - The game picker is shown for every kind (`DisciplineGameFields.vue:94`, no `v-if` on kind).
    - Neither `CreateDiscipline` nor `UpdateDiscipline` nor `GuardsDisciplineGame` checks `kind` against `game_id` (grep `kind` in them: only the `forceFill` lines). `ScheduleMatch.php:178-186` then drops the game silently for non-video kinds.
    - #773 shows the catalogue already holds a table-tennis "game" with a mode "Tischtennis 1v1". That mode still needs a Spawnpoint template, TTL and lead minutes (`game-ops/src/Data/GameModeInput.php:36-41`).
- **Impact:**
    - The GameOps catalogue is turning into a "discipline template" catalogue, used only for its team-size suggestion.
    - A video game picked under a tabletop kind silently gets no automation. A table-tennis game under `video_game` + `manual` works only because `manual` short-circuits.
    - Every new rule (#773's map pool, CONTRACT-01's capabilities) has to be reasoned about for both axes.
- **Recommendation (after SX31; an operator decision):**
    - Either (a) the game picker only for `kind = video_game`, `game_id` rejected server-side for other kinds, and `manual` meaning "a video game Konventix does not host" (Minecraft Varo), not "any game";
    - or (b) drop the kind gate in `ScheduleMatch` and let CONTRACT-01's `automated` capability decide.
    - I recommend (a): it keeps ADR-0024's "a video game is one kind of discipline" and keeps the GameOps catalogue to games. #773 lists this as "Nicht im Scope", so it needs an issue of its own.

### CONTRACT-09: Catalogue drift is silent on the Competition side (mode removed, game retired, engine switched back)

- **Severity:** medium. **Category:** correctness risk / projection goes stale silently. **Verified.**
- **Evidence:**
    - Mode removed. `SaveGame.php:198-218` deletes a mode that no _session_ references. Disciplines may still reference it, and GameOps cannot know that (ADR-0004). The projection drops the mode, while the discipline keeps `game_mode`. Every announcement is then ignored with only a log warning (`UpsertMatchSession.php:66-74`). Nothing reaches Competition or the desk. The next discipline save fails with "Pick a mode of the chosen game" (`GuardsDisciplineGame.php:59-62`).
    - Game retired. Same silent stop. Competition stores `retired_at` but shows it only inside the discipline picker (`DisciplineConsoleReader.php:43-54`). `guardGame()` does not check `retired_at` (`GuardsDisciplineGame.php:53-63`), so the token API can point a discipline at a retired game's mode.
    - Engine switched `manual → cs2`. Unguarded: `SaveGame.php:131` returns early when the new engine controls servers. Every discipline of that game starts leasing servers at its next announcement. A `manual` discipline that was given a dummy map pool to get past the current guard would configure TMT2 with dummy maps. A rename is harmless: Competition references by id, and the projection updates `name`.
- **Impact:** the organiser believes CS2 matches are automated, and the desk sees "no session", which the design treats as the normal state for non-games. Nobody can tell "not automated by design" from "automation broken by drift".
- **Recommendation (after SX31):**
    - Competition derives an "automation status" per discipline from its own projection: game unknown, retired, mode missing, not automated. It shows the status on the discipline list and on the desk header.
    - GameOps emits `MatchSessionSkipped(competitionMatchId, brandId, reason)`, additively, when it ignores an announcement that _names_ a game (unknown, retired, mode missing, manual), instead of only logging. The desk badge can then say "no server: game retired".
    - Guard the switch to a server-controlled engine the same way as the switch away. `guardGame()` should reject retired games.

### CONTRACT-10: Cross-module listeners run synchronously in the other module's request

- **Severity:** low. **Category:** ops risk / boundary. **Verified (registration); impact suspected.**
- **Evidence:** none of the cross-module listeners is `ShouldQueue` (grep: only `RemoveLostTicketHolders` and `ProjectAdmissionPresenceOnCheckedIn` in either module). `MatchScheduled` is dispatched in `DB::afterCommit` (`ScheduleMatch.php:200`) into `UpsertMatchSession` (`game-ops/src/Providers/GameOpsServiceProvider.php:355`). `GameCatalogued` runs `ProjectGameCatalogue` inside GameOps' save request.
- **Impact:** an exception in GameOps surfaces as a 500 on the desk's "schedule" _after_ the schedule committed. The session is then missing, and only a reschedule repairs it, because there is no replay (CONTRACT-03). The same applies the other way for a catalogue save.
- **Recommendation (after SX31):** pair the replay command of CONTRACT-03 with either queued listeners (`afterCommit`, retries) or a try/report wrapper, so one module's fault never turns into another module's error page.

### CONTRACT-11: A catalogue server's `competition_id` is an unvalidated, hand-typed ULID

- **Severity:** low. **Category:** missing abstraction (no read model). **Verified.**
- **Evidence:** `game-ops/src/Data/StaticServerInput.php:84-85` (`#[Nullable, Ulid] ?string $competitionId`) and `SaveStaticServer.php:171`. ADR-0102 says it is "set through the API … the chat slice adds the picker". GameOps keeps a read model for events (`ProjectEventSummary`) but none for competitions. `game-ops/TODO.md:57` asks for a competition name on `MatchScheduled`.
- **Impact:** a mistyped id routes Minecraft or CS2 fun-server chat into no room. Only a person can catch it. This matters at SX31 only if the chat assignment is used.
- **Recommendation:** for SX31, set it from a copied ULID and test one line in each direction. After SX31, project a small `game_ops_competition_summaries` (id, brand, event, name) from `CompetitionCreated` and `CompetitionDetailsChanged`, the same pattern as `EventSummary`, and validate and pick from it.

### CONTRACT-12: The results contract is two-sided and counted in maps; nothing tells a consumer whether a mode can do anything else

- **Severity:** low. **Category:** misleading generality. **Verified.**
- **Evidence:**
    - `MatchSessionResultReported` scores are "maps won per entrant" (`game-ops/src/Events/MatchSessionResultReported.php`), and `RecordReportedResult` takes them as maps won.
    - GameOps refuses anything but two sides at announce (`SessionSnapshot.php:115-120`). Competition has an n-slot format (`competition/src/Enums/StageFormat.php:36`, `GrandPrix`).
- **Impact:** a CS2 discipline in a Grand Prix stage fails only at announce. A free-for-all engine (Trackmania) or a placement-based one cannot report through this event without changing its meaning.
- **Recommendation (after SX31, when a second engine is real):** add `sides: 2|n` to the capabilities (CONTRACT-01), so the stage editor can refuse or warn. Add a `unit` (`maps`, `rounds`, `points`, `placement`) to the result event, additively, before the second handler is written, not after.

---

## 3. Where the operator's mental model holds (contract lens)

| Operator's model                                 | Holds?                                                           | Evidence and comment                                                                                                                                                                                   |
| ------------------------------------------------ | ---------------------------------------------------------------- | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------ |
| A Game defines its game modes                    | **Yes**                                                          | `game_ops_game_modes` is data. Keys are immutable (`SaveGame.php:225`). Modes reach Competition through `GameCatalogued` (key, name, team-size suggestion).                                            |
| A Game defines its engine                        | **Yes, per game, not per mode**                                  | `Game.engine` is an enum (`cs2`, `manual`). A game cannot mix modes with and without server control, so "Minecraft Varo (manual)" and "Minecraft with a server we run" must be two Games.              |
| The engine selects the match handler             | **Yes, inside GameOps**                                          | `GameOpsServiceProvider.php:241-243` maps `cs2 → Tmt2MatchHandler`. There is one driver. But `ConfigureMatch` hard-codes Steam and the TMT2 connection for every engine (CONTRACT-05).                 |
| The Game selects the server leaser               | **No**                                                           | The provider is the brand's Spawnpoint connection, and a mode only names a template string. Catalogue servers have their own `ServerKind`, not tied to `Game.engine`. The domain reviewer covers this. |
| Consumers learn what a game offers from the Game | **No**                                                           | Only `engine` crosses. Competition guesses from `'manual'`, `kind` and `hasGame` (CONTRACT-01).                                                                                                        |
| The map pool belongs to the game/mode            | **No, by decision (D-GOP-08), and rightly so for the selection** | The selection is on the discipline. The map _rules_ are TMT2's but sit in Competition (CONTRACT-04).                                                                                                   |
| The game decides whether Steam is needed         | **No**                                                           | The handler need is hard-coded for every engine. The discipline's signup rule is set independently. The ADR-0062 suggestion is unbuilt (CONTRACT-05).                                                  |
| The game decides whether results come back       | **Partly**                                                       | `manual` → no session → no result. But the competition form still offers "Results from the game server" (CONTRACT-01).                                                                                 |
| Built generically enough for a non-video game    | **Yes in Competition, muddled across the boundary**              | `DisciplineKind` is the generic mechanism (ADR-0024/0062). The GameOps `manual` engine is now also used for table tennis (#773), which makes two taxonomies (CONTRACT-08).                             |
| Module boundaries (ADR-0004)                     | **Yes for imports and tables; no for rules**                     | No foreign model, no foreign table, enforced by tests. But rules (engine literals, failure-reason sets, map format, Steam, `steam://`) are duplicated on the consumer side (CONTRACT-04/05/06/07).     |

---

## 4. Open questions I could not settle from the code

1. **Data for SX31.** Do the SX31 CS2 disciplines have `kind = video_game`, an active CS2 game, a mode, a map pool of at least the highest `best_of` of their stages, and `requires_linked_provider = steam`? I could not check (no database). §5 turns this into a checklist.
2. Should a non-video discipline ever pick a GameOps game (table tennis in the catalogue), or should `manual` mean "a video game we do not host"? (CONTRACT-08: an operator decision; #773 leaves it out of scope.)
3. Is the engine meant to be per game or per mode? The operator's sentence says "a Game … offers"; a second Minecraft flavour argues for per mode.
4. Should the desk show an explicit "no automation, because …" state? The design accepts "no session" as the signal (`gameops-design.md:234`), and that is what makes drift invisible (CONTRACT-09).
5. Should `MatchSessionLive` carry a ready-built `joinUrl` with the password? Security-wise it equals today's `serverPassword` field, but the 2026-09-22 ruling names only the password (CONTRACT-07).
6. Is CS2 under a Grand Prix stage a real use case, or should the stage editor refuse it (CONTRACT-12)?
7. Are discipline or stage edits during a running event expected at SX31? If so, the re-announce gap (CONTRACT-03) is the one to rehearse.

---

## 5. Before SX31 vs after

**Before SX31: only real risks, no code change needed (the freeze is 11-18)**

1. Pre-flight check of each SX31 CS2 discipline, in the console or with `GET /v1` disciplines plus games:
    - `kind = video_game`;
    - the game is the active CS2 game (engine `cs2`);
    - `game_mode` is set;
    - `map_pool` holds at least the highest `best_of` of its stages;
    - `requires_linked_provider = steam`;
    - the competition's game-server result mode is as intended.
      (CONTRACT-01/03/04/05/08)
2. GameOps is on, and its connections are tested, for the brand **before** the desk schedules any match. No replay exists (CONTRACT-03).
3. Runbook lines:
    - Changing a discipline's game, mode or pool, or a stage's best-of, after scheduling requires rescheduling the announced matches. Retry does not pick up the change, and it leases a server for nothing (CONTRACT-03).
    - Do not retire or unlink a game, or change a discipline's kind, while it has waiting sessions; if it happened, abandon those sessions (CONTRACT-02).
    - For Minecraft Varo and other `manual` games, use #773's workaround (no mode). The competition form's "Results from the game server" select is inert for them (CONTRACT-01).
4. If server chat is tied to competitions: set `competition_id` from a copied ULID and test one line each way (CONTRACT-11).

**After SX31, in this order:**

1. CONTRACT-02 (retract on an unusable re-announcement; guard `RetireGame`).
2. CONTRACT-03 (re-announce on discipline and stage edits, `announce-matches` replay, Retry refusing announce-time failures).
3. CONTRACT-01 + 04 + 05 together: one capabilities shape on `GameCatalogued`, which #773 then uses instead of `engine === 'cs2'`.
4. CONTRACT-06 (contract test, or the vocabulary moved into `GameOps\Events`).
5. CONTRACT-08 (operator decision on kind vs `manual`).
6. CONTRACT-09.
7. CONTRACT-07, 10, 11, 12 when the second engine is real.
