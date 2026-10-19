# ADR-0015 step 4 (0.31.0) — Competition and its dashboard cards

Date: 2026-10-19. Status: Draft 2026-10-19, awaiting the user's review. Addendum to `2026-10-18-adr-0015-completion-design.md` (§3 step 4) and `2026-10-17-console-dashboards-design.md`. Milestone 0.31.0 (GitLab id 105, "ADR-0015 Schritt 4: Competition samt ihren Dashboard-Karten"). Measured on develop 47343760.

**Release numbering (user, 2026-10-19).** The umbrella's step numbers stay; the releases moved up by one: step 4 ships as **0.31.0** (the umbrella table still says 0.30.0), step 5 as **0.32.0**, and 1.0.0 is the tag bump of the last 0.32.x. 0.30.0 is the sign-in release (#533, #534, #535). Wherever the umbrella or an earlier addendum says "0.31.0" for the end state (the guard covering every module, removing `permission` from nav entries, #516's milestone), read **0.32.0**.

Standard unchanged (umbrella §4.1). Rulings R1–R5 (step-1 addendum §1), R6–R12 (step-2 addendum §1) and R13–R20 (step-3 addendum `2026-10-19-adr-0015-step-3-resources-event.md` §1) apply unchanged. This addendum adds the rulings Competition needs (§2), lists what converts (§3–§6), the dashboard cards (§7), every deliberate behaviour change (§8) and what stays the same (§9). The reference implementation of the pattern is the code steps 1–3 left on develop: Staffing for a gateable module's console (`ScopesToOperator` with finder Queries), Event and Resources for console Queries narrowing to the scope, Registration and Admission for participant own-row Queries, and `ResourcesAttention` for an attention provider.

## 1. Inventory

Competition is the largest module and the most event-critical one after Admission: the tournament desk, results, disputes and the board run all weekend at SX31.

| What | Count | Notes |
| --- | --- | --- |
| Classes in `src/Actions` (outside `Concerns/`) | 72 | 4 already `AuthorizingAction` (`CreateDiscipline`, `UpdateDiscipline`, `RecordMatchResult`, `SaveCompetitionPrizes`; only the last has a row rule), 68 not |
| … of which are not operations (R21) | 4 | `AnnounceProjectedEnd`, `ProjectEligibleRegistration`, `ForgetPerson`, `DeletePersonsProofs` move out; two readers leave `FileServerResult` |
| … Actions after the moves | 68 | 42 console, 6 desk-or-participant (R24), 11 participant (R23), 9 inner (R22) |
| Queries in `src/Queries` | 4 | `BrandCompetitionsQuery`, `CompetitionPrizesQuery`, `ConsoleCompetitionsQuery`, `PageEditorCompetitionsQuery`; 19 are added (§4–§7) |
| Controllers | 25 (+3 concerns) | 10 participant/public, 15 console |
| `Gate::` in controllers | 61 | in 13 files |
| `->handle(` in controllers | 60 | in 16 files |
| Static model reads in controllers | 75 | in 21 files (`withoutBrandScope()`, `query()`, model statics such as `Entrant::countSlotHolders`, `ParticipantProfile::displayNamesFor`, `EventSummary::isPublicEvent`) |
| Laravel gate calls outside controllers | 15 | `Data/BoardPowersData` (5), `Desk/TournamentDesk` (5), `Desk/DeskInbox` (2), `Board/Broadcasting/BoardChannel` (1), `Desk/Broadcasting/DeskChannel` (1), `Rooms/Concerns/AnswersForCompetitionRooms` (1) |
| Listeners / commands / jobs reaching an Action | 6 / 3 / 1 | §6 |
| Navigation entries | 3 | Competitions, Competition board, Disciplines (all console) |
| Hub cards | 3 | Next games, My competitions, Prizes — no permission today |
| Broadcast channels / room subjects | 2 / 2 | `BoardChannel`, `DeskChannel`; `CompetitionRoomSubject`, `MatchRoomSubject` |
| Test files | 98 (+ `Helpers.php`) | the regression net |

No other module calls a Competition Action, Query or Data class from `src/`: Agenda, Community, GameOps and Sponsoring listen to Competition's events, and Sponsoring's tests call `SaveCompetitionPrizes::handle()` directly (tests are outside the guard). The demo seeder (`database/seeders/Demo/DemoCompetitionSeeder.php`) calls eleven Actions with `->handle()`; `database/` is outside the guard and `handle()` runs no check, so it keeps working unchanged (R30). Competition's own listeners consume Registration, Identity, Event, Admission, Agenda, GameOps and Community events; the projection, merge and GDPR listeners write their own tables and are not affected (D1/D4).

## 2. Rulings added in step 4

**R21 — Services and readers leave `src/Actions` (R2, R17).** Moved with their class names unchanged:

| From | To | Why |
| --- | --- | --- |
| `Actions\AnnounceProjectedEnd` | `Board\AnnounceProjectedEnd` | It tells the outside the board's projected end and stores what it last told (`projected_ends_at_announced`), called by every schedule write, two listeners and `competition:board-tick`; it has a second entry point (`forEvent()`) a dispatcher could not reach |
| `Actions\ProjectEligibleRegistration` | `Projections\ProjectEligibleRegistration` | The eligibility projection's writer (D1); four entry methods, no `handle()` |
| `Actions\ForgetPerson`, `Actions\DeletePersonsProofs` | `Gdpr\` | The erasure paths of `CompetitionGdprHandler`, `ForgetAnonymizedParticipant` and `DeletePersonsProofsJob` (D4) |
| `FileServerResult::playThroughStart()`, `::wasFiledBefore()` | `History\PlayThroughs` (`start()`, `wasFiledBefore()`) | Two reads `RecordReportedResult` asks next to the filing; `FileServerResult` keeps `handle()` and uses the reader |

`CompetitionTeam::normalizeInviteCode()` delegates to the new `Teams\InviteCode::normalize()`, which the join page calls (a controller may not call a model static).

**R22 — Inner Actions (R7).** `RecordMatchHistory`, `AdvanceBracket`, `CalculateStandings`, `EnsureStagePlan`, `SyncEntrantCompleteness`, `ForfeitRetiredEntrants`, `AnnounceSignupOpened`, `EscalateServerResults` and `FileServerResult` are `SystemOnly`: their outer Actions keep calling `->handle()`, listeners and commands dispatch them as named system actors (§6). `RecordMatchResult` keeps `competition.record-results` (the GameOps contract since 0.21.0) and gains the console row rule; its outer Actions keep `->handle()`.

**R23 — Participant authority is membership.** The participant Actions declare `Capability::Authenticated` and put §11's rule in `authorize()` (new concern `Actions\Concerns\ChecksParticipant`): a system actor passes; a person passes when the user-id argument is their own, the row's brand is the ambient brand of the request, and they hold the relation the operation needs — on the team (`LeaveTeam`), on the roster of the entrant they speak for (`ReportMatchResult`, `ConfirmMatchResult`, `ConfirmServerResult`, `DisputeMatchResult`, `StoreProofImage`), captain of the team (`EnterCompetition`). `CreateTeam`, `JoinTeamByCode`, `ExpressInterest` and `WithdrawInterest` need only the first two. Business refusals — signup closed, roster bounds, §5.1 eligibility, linked accounts (§5.6), the self-service window, "not a side of this match" — stay inside `handle()` with their German messages.

**R24 — Desk or participant in one Action (R8 shape).** Six Actions serve both a console capability and a participant (or depend on the row), so they declare `Capability::Authenticated` and decide in `authorize()`:

| Action | Console path | Participant path |
| --- | --- | --- |
| `CheckInEntrant` | no self-service user: `check-in-entrants`, console brand | self-service user = actor, on the entrant's team (captaincy and the window stay in `handle()`) |
| `WithdrawEntrant` | reason `organizer_withdrew`: `manage-entrants`, console brand | reason `captain_withdrew`: captain of the entrant's team |
| `RegenerateInviteCode` | `manage-entrants`, console brand | captain of the team |
| `StartMatch` | `manage-schedule`, console brand | on the roster of a side of the match |
| `SubmitScoreEntry` | `asOrganizer`: `record-results`, console brand | on the entrant's roster |
| `ResolveDispute` | `correct-results` when the match is finished, else `record-results`; console brand | — |

The console path needs a resolved console scope (`ChecksConsoleBrand::mayActOnBrand()`), the participant path the request's ambient brand; a system actor passes. Any other reason or combination is refused.

**R25 — Desk powers in one place (R3).** `Desk\DeskPowers::of(Actor $actor)` reads the desk's flags from the capabilities of the Actions behind them (pinned by a test, so a button and its gate cannot drift): `checkInEntrants` (`UndoCheckIn`), `recordResults` (`RecordResultAtDesk`), `correctResults` (`CorrectMatchResult`), `manageSchedule` (`GenerateBracket`), `manageCompetitions` (`UpdateCompetition`), and `moderateRooms` (Community's `community.moderate-community`, by string, ADR-0004). It feeds `DeskPowersData`, `BoardPowersData`, `DeskInboxData`'s `canRecord`/`canOpenDesk`, the list's `canChatInbox`, the three "any of" page gates (desk page: any desk power; desk inbox: record or moderate; desk proof: record or correct — no power answers 403 before the lookup, as today; precedent `EntranceConsoleController`) and `DeskChannel`. The desk's per-match buttons stay page-wide flags: the Actions take matches and stages, not the competition on the page (R3).

**R26 — Console finders.** Every console endpoint finds its row through a view Query (`competition.view-competitions`, console scope) — `CompetitionsAdminQuery`, `StagesAdminQuery`, `MatchesAdminQuery`, `EntrantsAdminQuery`, `TeamsAdminQuery`, `ScoreEntriesAdminQuery`, `PausesAdminQuery` — and the discipline console through `DisciplinesAdminQuery` (`manage-disciplines`, as every discipline route needs today). One exception: the chat inbox finds its competition through `DeskInboxCompetitionsQuery` (`platform.authenticated`, rows only for an actor whose `DeskPowers` open the inbox), because a community moderator opens the inbox without holding any Competition capability (spec A7.2). After the finder, `ScopesToOperator::ensureOperatorOwns()` keeps answering the console's "module not enabled" page for a brand in scope with `competition` off (#420). Pages whose capability is not the view capability keep their 403 first: the check-in page dispatches `CheckInListQuery` (`check-in-entrants`) before anything else, the create page `ConsoleCompetitionsQuery` (`manage-competitions`), the board page and its JSON `CompetitionsAdminQuery` — each up front, its builder never executed, so the denial is logged (step-3 Task 8 ruling 2). The finder order is the step-2 one (§8 #1).

**R27 — Page readers take proven rows (R12, R18).** Controllers name no model. What they assembled from statics moves into readers that take a row a Query has already proven and carry no capability: `Console\CompetitionListReader`, `Console\CompetitionEditorReader`, `Console\CompetitionTransitions` (the lifecycle labels, moved verbatim), `Console\DisciplineConsoleReader`, `Console\EntrantsPageReader` (incl. the people search), `Console\CheckInPageReader`, `Board\StageCalls`, `Pages\MyTournamentsPage`, `Support\ParticipantNames`, `Support\EntryEligibility`. The public tournament pages resolve their event and competition through `PublicEventQuery` and `PublicCompetitionsQuery` (`Capability::Authenticated`; a visitor reads as `Actor::system('competition:public')`, R1) and `TournamentPages` assembles the page from them; `TournamentPages::event()`, `competition()` and `ownEntrant()` are removed (their rules move into the Queries) and `ownSide()` becomes private (the match page still asks it). Participant writes find their row through own-row Queries (R4): `MyTeamsQuery`, `MyEntrantsQuery`, `MySideQuery`, and the match through `PublicMatchesQuery`. The hub cards and `/live/next-games` render under the hub's authority (`ActiveEventContext`, R18) and keep their readers; they never carried a permission.

**R28 — Channels and rooms (umbrella §4.3).** `BoardChannel::join()` asks `$dispatcher->as(Actor::fromPrincipal($user))->canQuery(CompetitionsAdminQuery::class)`; `DeskChannel::join()` asks `DeskPowers::of(Actor::fromPrincipal($user))->opensChatInbox()`; `AnswersForCompetitionRooms::isStaff()` asks `Actor::fromPrincipal($user)->can(Permission::RecordResults)` (R5's `RoomAccess` shape). The brand, scope and module checks after them stay.

**R29 — After-commit dispatch stays as it is.** Competition raises its events through 42 bare `DB::afterCommit()` closures. None of its events is auditable (`AuditableEvent`) and no consumer in any module reads `ActorContext` or `BrandContext` (checked: Agenda, Community, GameOps, Sponsoring and Competition's own listeners take every id from the payload), so R13's switch to `AfterCommit::dispatch()` buys nothing here and is not part of this step.

**R30 — Demo seeder.** `DemoCompetitionSeeder` keeps calling `->handle()`: `database/` is outside the guard and `handle()` runs no check (Resources' seeder precedent). `tests/Feature/DemoCompetitionSeederTest.php` is the net.

**R31 — An operation nobody calls (R11).** `PairNextSwissRound` has no production caller (only `StandingsPersistenceTest`). It converts as the desk's operation it is: `manage-schedule`, console brand.

**R32 — Permissions.** No permission is added, renamed or regranted. `competition.view-entrant-contacts` still gates nothing (design §14) and is added to #516's list (milestone 0.32.0).

## 3. Moves and inner Actions (R21, R22)

Callers that change only their `use` line: `Board\Listeners\RefreshBoard`, `Listeners\ProjectAgendaPause`, `Console\BoardTickCommand` and the ten Actions that call `AnnounceProjectedEnd` (`AddStage`, `CloseLeaderboardStage`, `CreatePause`, `DeletePause`, `GenerateBracket`, `PublishCompetition`, `RemoveStage`, `ResetStage`, `UpdatePause`, `UpdateStagePlan` — same namespace today, so they gain an import); `Listeners\ProjectEligibilityOnRegistrationEvents`; `Gdpr\CompetitionGdprHandler`, `Listeners\ForgetAnonymizedParticipant`, `Jobs\DeletePersonsProofsJob`; three test files (`CompetitionEndProjectedTest`, `ProjectAgendaPauseTest`, `CompetitionGdprTest`).

## 4. Participant and public surfaces

### 4.1 Actions

| Action | Capability | Rule | Reached by |
| --- | --- | --- | --- |
| `CreateTeam`, `JoinTeamByCode` | `Authenticated` | R23 (own user id, brand argument = ambient brand) | `/my/tournaments/teams`, `/my/tournaments/join` |
| `LeaveTeam` | `Authenticated` | R23 + on the team | `/my/tournaments/teams/{team}/members/me` |
| `EnterCompetition` | `Authenticated` | R23 + captain of the team | `/tournaments/{competition}/entries` |
| `ExpressInterest`, `WithdrawInterest` | `Authenticated` | R23 | `/tournaments/{competition}/interest` |
| `ReportMatchResult`, `ConfirmMatchResult`, `ConfirmServerResult`, `DisputeMatchResult` | `Authenticated` | R23 + on the side's roster | the match page's writes (`DisputeMatchResult` is also inner of `ReportMatchResult`) |
| `StoreProofImage` | `Authenticated` | R23 + on the entrant's roster | `/tournaments/{competition}/proofs` |
| `CheckInEntrant`, `WithdrawEntrant`, `RegenerateInviteCode`, `StartMatch`, `SubmitScoreEntry` | `Authenticated` | R24 | participant and console routes; `StartMatch` also `ProjectMatchSessionLive` |

### 4.2 Queries and controllers

| Controller | Reads through | Notes |
| --- | --- | --- |
| `MyTournamentsController` | `MyTeamsQuery` (teams the actor is on), `MyEntrantsQuery` (entrants of those teams at a public event), then `Pages\MyTournamentsPage` | a team or entry the person is not on stays 404; a member (not captain) regenerating the code or withdrawing stays 403 — now the Action's denial |
| `TeamJoinController` | — (`Teams\InviteCode::normalize()` for the prefilled code) | |
| `InterestController` | `PublicCompetitionsQuery` | a draft, or a competition of a non-public event, stays 404 |
| `CompetitionPageController` | `PublicEventQuery` + `PublicCompetitionsQuery` (page), `PublicCompetitionsQuery` + `MyTeamsQuery` (captained) for the entry, `MyEntrantsQuery` (active, of the competition) for a score | `Support\EntryEligibility` keeps the one German sentence before the Action |
| `MatchPageController` | `PublicEventQuery`, `PublicCompetitionsQuery`, `PublicMatchesQuery`, `MySideQuery` | somebody on no side stays 404 |
| `EventTournamentsController`, `TeamPageController` | `PublicEventQuery` (+ `PublicCompetitionsQuery`) | guest page cache unchanged (the guest key does not depend on the actor) |
| `ProofUploadController` | `PublicCompetitionsQuery`, `MyEntrantsQuery` | route-model binding replaced by the Query (same 404); an entrant of another team answers 404 (§8 #3) |
| `ProofReadController` | `PublicCompetitionsQuery`, then `Proofs\ProofReaders` (R12) | every refusal stays 404, `private, no-store` |
| `NextGamesController` | unchanged (R27, hub authority) | |

`Http\Controllers\Concerns\AnswersTheParticipant` names people through `Support\ParticipantNames` instead of the model.

## 5. Console

### 5.1 Actions

| Capability | Actions (console-brand row rule `ChecksConsoleBrand`) |
| --- | --- |
| `manage-competitions` | `CreateCompetition` (brand id in scope, module on), `UpdateCompetition`, `PublishCompetition`, `UnpublishCompetition`, `CloseSignup` (also `competition:signup-clock`), `ReopenSignup`, `StartCompetition`, `FinishCompetition`, `CancelCompetition`, `AddStage`, `RemoveStage`, `SaveCompetitionPrizes` (unchanged) |
| `manage-disciplines` | `CreateDiscipline` (brand id), `UpdateDiscipline` — both gain the row rule |
| `manage-entrants` | `FillIncompleteEntrant`, `DeclineIncompleteEntrant`, `DisqualifyEntrant`, `RenameTeam`, `AddTeamMember`, `RemoveTeamMember`, `MoveTeamMember` |
| `check-in-entrants` | `UndoCheckIn` |
| `manage-schedule` | `SeedStage`, `GenerateBracket`, `RegenerateBracket`, `ResetStage`, `ScheduleRound`, `ScheduleMatch`, `CloseLeaderboardStage`, `PairNextSwissRound` (R31), `UpdateStagePlan`, `CreatePause` (brand id), `UpdatePause`, `DeletePause`, `CallToPlay` |
| `record-results` | `RecordResultAtDesk`, `ConfirmServerResultAtDesk`, `RejectServerResult`, `VerifyScoreEntry`, `RejectScoreEntry`, `RecordMatchResult` (gains the row rule) |
| `correct-results` | `CorrectMatchResult` |
| R24 | `ResolveDispute` and the console halves of `CheckInEntrant`, `WithdrawEntrant`, `RegenerateInviteCode`, `StartMatch`, `SubmitScoreEntry` |

The console Actions keep their `*ByUserId` parameters (who decided, for history and audit); controllers pass the actor's user id as today.

### 5.2 Queries and controllers

| Controller | Reads through | Notes |
| --- | --- | --- |
| `CompetitionAdminController` | `CompetitionsAdminQuery` (list with search, edit page, finder of update and transition), `ConsoleCompetitionsQuery` (create page gate), `DisciplineChoicesQuery` (form options), `CompetitionPrizesQuery` (unchanged); `Console\CompetitionListReader`, `Console\CompetitionEditorReader`, `Console\CompetitionTransitions` | `canManage` = `$dispatcher->can(AddStage::class, $competition)`; `canChatInbox` from R25; one dispatch per lifecycle target |
| `CompetitionStageController` | `CompetitionsAdminQuery`, `StagesAdminQuery` | |
| `CompetitionPrizesController`, `CompetitionChoicesController` | unchanged (already converted) | `BrandCompetitionsQuery` and `ConsoleCompetitionsQuery` gain the console-scope narrowing (no visible change: callers pass the module-on scope) |
| `DisciplineAdminController` | `DisciplinesAdminQuery` (list, finder); `Console\DisciplineConsoleReader` (competition counts, catalogue) | |
| `EntrantAdminController` | `CompetitionsAdminQuery`, `EntrantsAdminQuery`, `TeamsAdminQuery`; `Console\EntrantsPageReader` | `canManage` and the people search from `Actor::can(FillIncompleteEntrant::capability())` (R3) |
| `CheckInDeskController` | `CheckInListQuery` first (403), `CompetitionsAdminQuery`, `EntrantsAdminQuery`; `Console\CheckInPageReader` | |
| `TournamentDeskController` | R25 gate, `CompetitionsAdminQuery`, `StagesAdminQuery`, `MatchesAdminQuery`; `Desk\TournamentDesk` with the powers | |
| `DeskResultController` | `MatchesAdminQuery`, `StagesAdminQuery`, `EntrantsAdminQuery`, `ScoreEntriesAdminQuery` | `resolve` dispatches `ResolveDispute`, whose `authorize()` picks record or correct |
| `DeskProofController` | R25 gate, `CompetitionsAdminQuery`, then `ProofReaders` | |
| `DeskInboxController` | R25 gate, `DeskInboxCompetitionsQuery`; `Desk\DeskInbox` with the powers | Community's module check stays; a moderator without a Competition capability keeps the inbox |
| `BoardController` | `CompetitionsAdminQuery` up front (page, JSON), `StagesAdminQuery` + `CompetitionsAdminQuery` (modal), `Board\StageCalls` | `BoardPowersData::of(DeskPowers)` |
| `BoardPlanController`, `BoardCallController` | `StagesAdminQuery` | |
| `BoardPauseController` | `PausesAdminQuery`; the event of a new pause from `ConsoleEventSources` as today | |

`Admin\Concerns\ScopesToOperator` gains the finders (Staffing's shape); `Admin\Concerns\AnswersTheDesk` is unchanged.

### 5.3 Navigation

"Competitions" and "Competition board" name `CompetitionsAdminQuery`, "Disciplines" names `DisciplinesAdminQuery` — the capabilities of the old `permission:` strings, no visibility change. The hub cards carry no permission and stay as they are (R27).

## 6. System paths

| Caller | Dispatches | Actor |
| --- | --- | --- |
| `Listeners\RecordReportedResult` | `RecordMatchResult` (already), `FileServerResult`, `RecordMatchHistory` | `competition:game-ops` |
| `Listeners\ProjectMatchSessionLive` | `RecordMatchHistory`, `StartMatch` | `competition:session-live` |
| `Listeners\ProjectSessionState` | `RecordMatchHistory` | `competition:session-state` |
| `Console\SignupWindowTickCommand` | `CloseSignup`, `AnnounceSignupOpened` | `competition:signup-clock` |
| `Console\SignupWindowTickCommand` | `EscalateServerResults` | `competition:escalate-server-results` |
| `Console\BackfillStagePlansCommand` | `EnsureStagePlan` | `competition:backfill-stage-plans` |

`RefreshBoard`, `ProjectAgendaPause` and `BoardTickCommand` call the moved `Board\AnnounceProjectedEnd`; the eligibility, GDPR and merge paths call the moved services (R21). The remaining listeners (projections, metrics, rooms) call no Action.

## 7. Dashboard cards

Competition's figures belong in the "needs attention" list (dashboard design: "competition — open disputes; score entries unconfirmed — competition desk"). They follow `ResourcesAttention`: one provider, grouped reads across the selected brands, live (no cache).

| Item | Query (capability) | Figure | Link | Severity |
| --- | --- | --- | --- | --- |
| `competition.disputes.<competitionId>` | `OpenDisputesQuery` (`record-results`) | per competition in `signup_closed`/`running`: matches with an open dispute (`disputed_at` set, `dispute_resolved_at` null), the oldest `disputed_at` | `admin.competitions.desk?stage=<stageId>` (the stage of the oldest open dispute) | warning (a disputed match holds its bracket) |
| `competition.scores.<stageId>` | `UnverifiedScoresQuery` (`record-results`) | per leaderboard stage of such a competition: score entries neither verified nor rejected, the oldest `updated_at` (the desk queue's "submitted") | `admin.competitions.desk?stage=<stageId>` | warning when the oldest waited longer than 30 minutes, else info |

The provider (`Dashboard\CompetitionAttention`, `query()` = `OpenDisputesQuery`) is offered to holders of `record-results` — the Tournament Admin and the Tournament Desk — and asks only brands with `competition` on. Labels "Open disputes: :competition" and "Unconfirmed scores: :competition, :stage" (one line per stage) with German catalogue entries. Two partial indexes back the reads: `competition_matches (brand_id, competition_id) WHERE disputed_at IS NOT NULL AND dispute_resolved_at IS NULL` and `competition_score_entries (brand_id, stage_id) WHERE verified_at IS NULL AND rejected_at IS NULL`. No card in the next-event or trend zones (the dashboard design names none for Competition).

## 8. Deliberate behaviour changes

| # | Change | Who notices |
| --- | --- | --- |
| 1 | Console endpoints find their row through a view Query before the write capability is checked (step-2 §5 #3, step-3 §5 #4): a custom role holding a desk or write capability without `competition.view-competitions` now gets 403 on every console page and write (the desk page, the check-in page, proofs, the writes; not the chat inbox, R26); a viewer without the write capability gets 404 instead of 403 for an unknown or foreign id | Nobody with the default roles (Tournament Admin and Tournament Desk hold view) or using the UI |
| 2 | Hand-crafted console requests validate before the capability check where they validate at all (step-1 §8 #6): create competition, create discipline, the pause editor, the desk dialogs | Nobody using the UI |
| 3 | A proof upload naming an entrant of another team answers 404 instead of the `file` validation error (R4, own-row Query) | Nobody using the UI (the page only offers the viewer's own entrant) |
| 4 | A direct dispatch of a participant or desk Action without the authority throws `AuthorizationDenied` (logged, audited) before the business guards run; over HTTP the own-row Queries answer 404 first, so no page answer changes | Nobody using the UI |
| 5 | Every denied Action and Query writes `authorization.denied` (step-1 §8 #7) | Operations |
| 6 | The dashboard's attention list gains the competition lines for holders of `record-results` | Tournament Admin and Desk |

No permission is added, renamed or regranted; no route is renamed or removed; flash messages, mails, events and their order are unchanged.

## 9. What stays the same

The routes and their middleware (`throttle:competition-participant`, `competition-proof-read`, `competition-hub`, `guest-page-cache`), the 404-for-strangers rule on every participant route, the 403-for-a-member on captain-only writes, `ModuleInactiveInConsole` for a module-off brand in scope (#420), the German participant refusals (`AnswersTheParticipant`) and the desk's field errors (`AnswersTheDesk`), the board cache and its pings, the channel names and connections, the room answers, the GameOps result modes (spec A8), the event payloads and the bare after-commit dispatch (R29), and the demo seeder (R30).

## 10. Testing

Umbrella §7, per Action: one allow and one denial (audited, logged) — the inner Actions refuse a signed-in person (`SystemOnly`); the R24 Actions are tested on both paths and on the wrong reason; the participant Actions on a stranger, a member and (where it matters) the captain. Per participant Query: a foreign row answers 404. Per console Query: no capability answers 403, a sibling brand's row 404 for a brand user. Per system path: the named actor writes (`competitionActorsWriting()`, Resources' helper shape). Navigation: visible with the Query's capability, hidden without. Channels: join with and without the capability. Dashboard: the provider's items, brand isolation, brand pick, severity boundaries, the capability gate. The guard gains `competition` in the last conversion task. The 98 existing test files are the regression net; tests built on random ULIDs that pinned "403 before any lookup" (`SignupHttpTest` nine endpoints, three `TournamentDeskTest` cases) are rebuilt on real rows (§8 #1); `MultiStageTest`'s viewer sends a valid stage (§8 #2); two `ResultReportingTest` proof uploads upload as a roster member (§8 #3); `CompetitionAdminTest`'s navigation test reads `query` instead of `permission`.

## 11. Out of scope

R13's `AfterCommit::dispatch()` for Competition's events (R29); a Competition API (`/v1`); new permissions or a `view-entrant-contacts` consumer; changing the hub cards; moving the demo seeder onto the dispatcher; Identity, Compliance and Platform (step 5, 0.32.0); the guard covering every module and removing `permission` from nav entries (0.32.0).

## 12. Issues (milestone 0.31.0, id 105)

Drafts in `docs/superpowers/plans/2026-10-19-adr-0015-step-4-issues.md`: #536 moves, inner Actions and system paths (§3, §6, R21, R22); #537 participant teams, entries, interest, check-in (§4, part); #538 participant matches, results, proofs and public pages (§4, part); #539 console competitions and disciplines (§5, part); #540 console entrants and check-in desk (§5, part); #541 console tournament desk and results (§5, part); #542 console board, pauses, desk inbox, channels, rooms and the guard (§5, part, R25, R28); #543 dashboard attention Competition (§7). #427 is ticked off for Competition; #516 gains `view-entrant-contacts` (R32).
