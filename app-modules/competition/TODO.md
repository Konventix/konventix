# Competition — TODO

> Living document. Update it in the same PR that changes the code: check off
> what you completed, add follow-ups you discovered. Do not generate status
> dashboards, percentages, or summary tables here.

## Next

Design settled 2026-09-18 in
`docs/superpowers/specs/2026-09-18-competition-design.md` (D-CMP-15..25,
ADR-0062). The build order for #32, each item its own merge request:

- [x] Lifecycle and admin CRUD (D-CMP-15, #296): `CompetitionStatus` with
      enforced transitions and `SignupClosed`; `competitions.format`
      dropped in favour of the first stage; `starts_at`, `max_entrants`,
      description and rules, the check-in and result knobs; discipline
      CRUD; the admin pages behind `ManageDisciplines` /
      `ManageCompetitions`. Left for the slices that own them:
      `EntrantState::Incomplete` exists but nothing moves an entrant into
      it yet (§5.4 is signup's), the scheduler tick that closes signup when
      `signup_closes_at` passes and opens it when the window arrives (§4),
      and the automatic `Finished` when the last stage's final result lands
      (§8).
- [x] Signup (D-CMP-17, #297): captain `role`, `invite_code`, the interested
      list, `incomplete` entrants, `FillIncompleteEntrant` /
      `DeclineIncompleteEntrant` at close, `/my/tournaments` and join-by-code;
      `ParticipantProfile` from `UserProfileUpdated`.
- [x] Check-in (D-CMP-18, #298): the presence read model from Admission's
      events, `CheckInEntrant` / `UndoCheckIn`, self-service window, desk
      list.
- [x] The check-in desk's UI slot (F3c, #593, D-RES-04):
      `competition.desk.check-in` on the check-in list, resolved by
      `Platform\Slots\ConsoleSlots`; a "Show seats" toggle per team binds the
      roster to the panel (`subject-ids`, `subject-names`, heading), Resources
      fills it with the members' seats on the plan. `CheckInSeatSlotTest`, vitest
      for the page.
- [x] The seat overlay's contract (F3d, D-RES-05): `EntrantRegistered`
      carries `teamName`; `EntrantUpdated` restates every live entry of a team
      after a roster change (`MaintainsTeamRoster`, `AnnouncesEntrants`), a
      rename (`RenameTeam`) and an undone check-in (`UndoCheckIn`);
      `competition:announce-entrants` restates every entry as the
      projection-only `EntrantAnnounced`. Resources projects them into its own
      read model. `EntrantUpdatedTest`.
- [x] Leaderboard format (D-CMP-16, #299): `competition_score_entries`,
      `LeaderboardSettings`, `LeaderboardStandingsCalculator`,
      `SubmitScoreEntry` / `VerifyScoreEntry`; `entry_source` /
      `advance_count` on stages and the `SeedSource` seam
      (`SignupField` + `RandomSeedSource` / `ManualSeedSource`,
      `SeedStage`), plus `RegenerateBracket` — §7.5's "regeneration is
      allowed until the first result", which `GenerateBracket`'s flat
      refusal could not express. `StageFormat` is now the closed set of
      stage formats, since `FormatRegistry` holds only the five that draw a
      bracket and a leaderboard draws none. Left for the slices that own
      them: rejecting a score entry with a note and the dispute it shares a
      screen with (§8.3 is results'), the desk's verification queue and the
      seed-order drag (§9 is the desk's), the `Tournament Desk` role (§11),
      and GDPR export plus the `competition_score_entries_unverified`
      metric for the new table (§13).
- [x] Results (D-CMP-19, #300): `match_result_reports` and
      `competition_match_history`; `ReportMatchResult` / `ConfirmMatchResult`
      / `DisputeMatchResult` / `ResolveDispute`, plus `RejectScoreEntry`,
      which §8.3 owed and the leaderboard slice left here; the cascading
      correction that re-routes the progression graph and voids every
      downstream result played on the old one, with
      `finished_event_emitted_at` surviving the void so a replay emits no
      second `MatchFinished` (D-CMP-12). **Both of §8.1's knobs are now
      enforced in Actions, not only offered on the form**: `proof_policy`
      through `Proofs\ProofGate`, and `result_submission_mode`, which nothing
      had checked — a `desk_only` competition now refuses a participant score
      entry as well as a participant report.
      Left for the slices that own them: the console dialogs and the
      participant match page that drive all of this (§9, §10 — the Actions
      and the upload endpoint are here, no screen is); the `Tournament Desk`
      role and the capability checks at the routes (§11); GDPR export for
      the two new tables (erasure is done: `CompetitionGdprHandler` nulls
      every user ULID on score entries, reports and history rows and keeps
      the rows) plus `competition_disputes_open`,
      its 30-minute alert and the dashboard row (§13); `MatchCancelled` and
      `MatchRescheduled` as events — `ScheduleMatch` writes the history rows
      but emits neither, and a match cancellation has no Action at all.
- [x] **Proofs are protected media (design §8.7, #322, 0.21.0).** `StoreProofImage`
      stores through Platform's `ProtectedMedia` as `protected`; `/media/{id}`
      answers 404 for it. Competition reads it itself: `ProofReadController`
      (roster of either side, `auth` + `throttle:competition-participant`) and
      `Admin\DeskProofController` (`RecordResults` or `CorrectResults`), both
      through `Proofs\ProofReaders`, every refusal a 404, `private, no-store`.
      The upload control is back on the report and score forms
      (`ProofUpload.vue`); the desk still has none. Proofs written before
      0.21.0 are restricted and re-keyed by `competition:protect-proofs`
      (run by `konventix:migrate`, docs/operations.md). Left: an upload nobody
      attaches stays as an unreferenced protected item, there is no sweep.
- [x] Tournament desk (D-CMP-20, D-CMP-21, #301 first half):
      `…/{competition}/desk` with the open disputes and their resolve dialog,
      the seed-order drag and shuffle, generate / draw again / reset
      (`ResetStage`, which `RegenerateBracket` now composes), the matches
      round by round with per-round "schedule all at" (`ScheduleRound`) and
      per-match times, record (`RecordResultAtDesk`) / correct / resolve
      dialogs, the standings, and a leaderboard's verification queue with
      the desk's own verified score entry. The entrants screen gained the
      §5.2 roster powers (rename, add by person search, remove, move) and
      both it and the check-in list now use Wayfinder routes. Every console
      controller is held to the admin host's own brands
      (`ScopesToOperator`). Left: the check-in list keeps its own screen and
      the desk links to it (§14); `MatchRescheduled` is not emitted, because a
      reschedule re-emits `MatchScheduled` (#302's reconciliation); the desk views
      proofs but has no upload of its own (#322).
- [x] Public pages (D-CMP-22, #301 second half): LanBrackets' canvas
      bracket ported onto semantic tokens (`components/bracket/`) with the
      table view as its accessible alternative, both from one `BracketData`;
      the event tournament index, competition, match and team pages under
      `/events/{slug}/tournaments`, polled every 30 s while `Running`; the
      participant writes routed at last — enter a team, report, confirm,
      dispute, a leaderboard score — `auth` and the named
      `competition-participant` budget, the side
      always derived from the roster; "Meine Turniere" lists the reports
      waiting on the person's side and their score entries.
      `ReportMatchResult` now refuses a report while the other side is still
      to come, as the desk does. Competition keeps its own
      `competition_event_summaries` (slug and name) for the `{slug}` routes,
      backfilled by `event:replay-details`. Left: the refusal causes were still English (German since #302); the
      hub cards followed.
- [x] Hub cards (§10a, D-HUB-07): *Nächste Spiele* — the viewer's open
      matches at the running event, soonest first, five at most, each with
      one nudge (Streitfall offen / Ergebnis bestätigen / Wartet auf
      Bestätigung / Jetzt dran / Ergebnis melden) from `Pages\MatchPowers`,
      the rule the match page's buttons now read too — and *Meine
      Competitions*, the viewer's entries with status and check-in. The
      card refreshes itself from `GET /live/next-games` (its own JSON, not a
      hub reload); match times on the card and the match page are on the
      event's wall clock, from the projected `timezone`. Left: a knocked-out
      entrant keeps polling until the competition ends, because there is
      no eliminated state (review M2); the `v-for` key in
      `MyCompetitionsCard.vue` (M3) and the duplicated `eventSlug()` (M4),
      both also under "Deferred review minors" below.
- [x] Linked-account signup rule (§5.6, operator decision 2026-09-22):
      `disciplines.requires_linked_provider` (None / Steam on the console
      form), checked by `EnterCompetition` on the whole roster and by
      `MaintainsTeamRoster` on every join against the contests the team
      holds a slot in, answered in German with a link to the account
      settings. Competition keeps `competition_linked_identities`,
      projected from Identity's link, unlink, announcement and merge events.
      It is global, stores no provider id, and is ungated like the other
      brand-less projections. The new `identity:announce-social-identities`
      backfills it once after the deploy (docs/operations.md). Nothing is
      retroactive, and unlinking removes nobody. Left: GameOps' catalogue
      event may suggest the value one day (ADR-0062); check-in does not ask
      for the link.
- [x] Capabilities, observability, GDPR and the definition of done (#302):
      `ViewEntrantContacts` and the **Tournament Desk** default role beside
      Tournament Admin (§11); the console honours the module gate through
      `ScopesToOperator`, and `CompetitionActivationTest` proves both hosts go
      quiet with the module off; §12 reconciled against the code (design §14),
      which changed `MatchScheduled` to wait for every side and to be
      re-announced when the bracket fills a timed match or a correction voids
      one; every refusal a participant can reach answers in German
      (`participantMessage()`), the join form's single sentence included; the
      four §13 metrics, the dashboard's *Tournaments* row and
      `KonventixCompetitionDisputeWaiting`; GDPR export of reports, score
      entries and history rows, and erasure on the eligibility read model; the
      two definition-of-done flows (a 2v2 CS cup, a Trackmania leaderboard),
      which found that a leaderboard competition could never start.

## Owed

Found on the way and not built. Each one is still true as of #302.

- [x] **The signup scheduler tick** (§4, final review fix wave B):
      `competition:signup-tick` every minute closes a `Published`
      competition once `signup_closes_at` passes (`CloseSignup`) and
      announces `SignupOpened` once per window (`AnnounceSignupOpened`,
      `competitions.signup_opened_at`), gated per brand (design §14).
- [x] **Eligibility unlearns a refund** (final review fix wave B, part 2,
      I1): `RegistrationCancelled` and `RegistrationRejected` clear the
      confirmation, and `registration:announce-standing` is the backfill for
      registrations written without events (design §14).
- [x] **A ticket in one's own name opens the signup gate** (#330, design §5.1
      addendum): `EligibleRegistration::userMayEnter()` also asks
      `AdmissionPresence::holdsAdmission()`, and the console's person search
      unions `AdmissionPresence::holderIdsQuery()`. Not retroactive, crew
      badges count, and `admission:announce-ownership` is the backfill, to be
      run after every enable of the module. **Since 0.34.0 (D-CMP-40, #571)
      it is the only leg**: the registration leg is gone from the gate and
      the search.
- [x] **Pre-signup, wave 1** (Round 11, D-CMP-37 to D-CMP-48, #571), `SPEC.md`
      "Pre-signup": the gate is a ticket only (D-CMP-40); one live entry per
      person per competition in every door onto a roster (D-CMP-48); after
      the close only the organizer adds (`JoinTeamByCode` refuses a team
      entered in a closed competition) and the form suggests the event start
      as the close (D-CMP-42); the mails `competition.entry-confirmed`,
      "team complete" on `competition.roster-filled` and the reminder
      `RemindSignupClosing` (D-CMP-43); the demand overview per event and the
      CSV per competition (D-CMP-45); the captain's QR code of the join link
      (D-CMP-47).
- [x] **Pre-signup, wave 2: the ticket lock** (Round 11, D-CMP-39, D-CMP-40,
      D-CMP-43, D-CMP-48, D-CMP-49, ADR-0085, #590), `SPEC.md` "Pre-signup":
      the gate asks Platform's `TicketHolding` (the `TODO(ADR-0085)` markers
      are gone; `AdmissionPresence` stays for the door, the person search,
      the CSV reference and the D-CMP-49 offer); every path onto a live entry
      locks the player's ticket and every path off it releases it, finished
      and cancelled competitions included (`LocksEntryTickets`,
      `competition_entry_tickets`); a lost ticket takes the member out
      (`RemoveLostTicketHolder` on `AdmissionUnlocked`: another valid ticket
      is locked instead; a solo entry is withdrawn with `ticket_lost`, in a
      team only the member leaves) and sends
      `competition.entry-withdrawn-by-system`; D-CMP-48 is a unique index;
      the signup page and the join form offer "Dieses Ticket mir zuweisen"
      on Admission's `admission.holder.store`; the system's withdrawal mail is
      transactional on the non-suppressible `competition.ticket-lost`
      (in-app and mail); `competition:lock-entry-tickets`
      backfills entries made before the lock; metric
      `competition_ticket_losses_total`.
- [ ] **Lock labels outlive a brand's language change** (ADR-0085 point 7):
      the label is worded in the brand's language when the lock is asked for,
      and only a rename (or `competition:lock-entry-tickets`) asks again.
- [ ] **Drop the dormant registration projection** (D-CMP-40 follow-up):
      `competition_eligible_registrations` is still projected from
      Registration's five events and erased on GDPR and merge, but nothing
      reads it for a decision. Remove the model, `ProjectEligibleRegistration`,
      `ProjectEligibilityOnRegistrationEvents` and its five listeners, the
      steps in `Gdpr\ForgetPerson` and `MoveCompetitionDataOnAccountsMerged`, the
      table (a migration), `competitionConfirmedRegistrant()` and the tests
      that start from it, the `registration:announce-standing` paragraph
      of `docs/operations.md`, and the docblock of Registration's
      `RegistrationStandingAnnounced` that still names Competition's table as
      the §5.1 gate.
- [ ] **No knock-out per entry is announced** (F3d follow-up): Resources' seat
      overlay can say "playing" and "finished" but not "eliminated", because
      a knocked-out entry is a standing here and no contract event. A narrow
      `EntrantEliminated` (entry, competition, stage, round) from the bracket
      advance would let it, once somebody needs it.
- [ ] **The demand CSV has no seat column** (D-CMP-45): the seat lives in
      Resources and Competition has no read model of it; it needs a new
      contract. The ticket column is empty for an admission projected before
      `ticket_reference` existed until `admission:announce-ownership` has run.
- [x] **One live entry per person is checked, not constrained** (D-CMP-48):
      since #590 `competition_entry_tickets` is unique on (competition,
      person), so of two simultaneous joins of one person into one
      competition only one commits.
- [ ] **Expiry and the ticket leg** (design §5.1 addendum, point 7): since
      ADR-0085 the gate asks `TicketHolding`, which counts no `expired`
      admission, but an entry's lock is only released — and its player only
      taken out (D-CMP-39) — on `AdmissionRevoked`. Whoever builds expiry
      must emit it (ADR-0085, Consequences). `AdmissionState::Expired` has no
      producing Action yet.
- [x] **`CompetitionUnpublished`** before Agenda's competition half ships
      (design §14; Agenda's `TODO.md` names it as its precondition).
      Emitted by `UnpublishCompetition` from 0.9.1 (#331), and
      `CompetitionPublished` carries the `slug` beside it.
      `competition:announce-competitions` backfills a read model built after
      the fact with the narrow, projection-only `CompetitionAnnounced`.
- [x] **Two notices §12 names** (fix round): `competition.match-disputed`
      to the other side of a dispute, `competition.checked-in` to the roster.
- [x] **A retraction for `MatchScheduled`** (#179): redraws, a correction
      that empties a slot and a re-announced void went unannounced.
      GameOps 0.20.0 slice 1 added `MatchCancelled` (design §14,
      "`MatchScheduled` has no retraction yet"): emitted on redraws, emptied
      slots, voids (before the re-announcement) and cancelled competitions,
      keyed on `announced_at`.
- [ ] **A contact view** behind `ViewEntrantContacts`, once a read model
      carries contact data (design §14).
- [ ] **The admin navigation's module gate**: the console entries stay
      visible with the module off everywhere and lead to empty lists. Hiding
      them is a Platform change to admin navigation (design §14).
- [ ] **Door presence after a mid-event enable**: `AdmissionOwnershipAnnounced`
      carries no scan time, so `checked_in_at` cannot be backfilled. Until
      Admission adds a backfill that carries the first `in` scan, operators
      leave `requires_event_check_in` off (docs/operations.md).
- [ ] **Multi-stage preconditions** (design §14): when a stage counts as
      complete, the tie policy at the advancement cut, and seeds per stage
      rather than on `entrants.seed`.
- [ ] **Free text on erasure**: a note that names its own author survives
      the author's erasure (design §14).
- [x] Final review fix wave B, the rest (design §14): participant writes
      refuse a draft competition or a non-public event; the proof upload,
      interest and score bounds (part 2, M3–M5); savepoints around the
      best-effort writes (M2); the GDPR export keeps a submitter's note to
      the submitter (M1); refusals shown on the list and on withdraw;
      Wayfinder routes on *Meine Turniere* and the join page; one term per
      thing (*Streitfall*, *Turnierleitung*), a German default unit and a
      decimal comma; the readers ask the Actions' current-side rule; a
      confirm is offered during a dispute; the hub card's timer stops on
      unmount.
- [x] Destructive clicks ask first on the dialog primitive (final review
      fix wave B, part 3, I2): a participant's withdraw and leave; the
      console's decline, withdraw and disqualify, *Cancel competition* and
      *Finish*, and the desk's redraw and reset (no `window.confirm` left).
- [x] Every time on the tournament pages is on the event's wall clock
      (§10a, final review fix wave B): the schedule, the bracket table, the
      team page, both start times and *Meine Turniere*'s check-in time.
- [ ] A knocked-out entrant keeps polling *Nächste Spiele* until the
      competition ends: there is no eliminated state.
- [x] **Final review, fix wave A** (bracket and result correctness): every
      settle and correction path checks the winner and refuses an impossible
      draw; a disqualification never dead-ends the bracket; the match is
      re-read under the lock on every write; signup does not reopen over a
      draw and `start` refuses a drifted field; settling a disputed match
      closes the dispute; a leaderboard's non-scorer shows no value; a
      correction drops the claims of a re-paired match; erasing a captain
      hands the team on (design §14, the fix-wave entries).
- [ ] A disqualified entrant's emptied slot is a bye the desk settles by
      hand once the opponent arrives, like every bye (design §14); nothing
      prompts the desk for it. And a later correction that makes a
      disqualified entrant the winner of a match it lost routes it on again:
      `AdvanceBracket` does not look at entrant states.
- [ ] **M-h: a correction that voids a match with no winner does not re-open
      the bye-settled match below it.** A match with no winner (a closed empty
      match, or a lone disqualification forfeit) feeds nobody, so when a
      correction voids it `reroute()` touches nothing downstream — but the
      match below may already have been settled as a bye on the strength of
      that finished feeder, and it stays finished. When the voided match is
      replayed, `AdvanceBracket` writes its winner into the *finished* match
      below (walk: SE5 with two disqualifications, then the desk corrects r1 p2
      to s5; r2 p1 is voided, and its winner lands in the finished final's
      slot 1). Needs a disqualification plus a correction; without the round-2
      closing the same brackets dead-ended instead. Fix: after a void, add the
      edge targets that are finished and whose fed slot is empty to the
      cascade's touched set, or have `AdvanceBracket` refuse to fill a finished
      match (final review, fix wave A round 3).
- [ ] **The signup tick's close does not re-check `signup_closes_at` under the
      lock**: `SignupWindowTickCommand::dueToClose()` reads the date outside
      the lock, and `TransitionsCompetitionStatus::transition()` re-checks
      only that `Published → SignupClosed` is legal, not the date itself — a
      window reopened between the query and the lock still closes.
- [ ] **Withdraw and check-in gate on the event but not on a `Draft`
      competition**: `WithdrawEntrant` and `CheckInEntrant` refuse `Running`
      or a terminal state respectively, and neither refuses a competition
      still in `Draft`.
- [ ] **The score bound `Between(±999999999)` accepts values that round past
      `decimal(12,3)`**: `ScoreEntryData::MAX_VALUE` bounds the whole part
      only; a float that carries more than three fractional digits at the
      boundary can still round the column past its 12-digit capacity.
- [ ] **`withoutOverlapping()` keeps the default 24 h lock**: a killed
      `competition:signup-tick` run leaves the schedule's lock standing, so
      the next minute's run is skipped until it expires — signup can stall
      closed or unannounced for up to a day.
- [ ] **The signup tick has no metric**: `competition:signup-tick` closes and
      announces windows unobserved; `CompetitionMetrics` has nothing for it
      (`.ai/rules/observability.md`).
- [ ] **`registration:announce-standing` has a small replay race with a live
      confirmation**: a `RegistrationConfirmed` landing mid-replay can
      interleave with the backfill's own write to
      `competition_eligible_registrations`.
- [ ] **The console desk times and `MatchHistory` still show the reader's
      time zone**: only the hub card and the public tournament pages read the
      event's wall clock so far (§10a, ADR-0027).
- [ ] Deferred review minors, each small: the invite-code retry loop cannot
      retry under Postgres (a unique violation aborts the transaction) though
      its docblock says it does; ~~`ExpressInterest::enteredTeamOf()` is N+1~~
      (one query since 0.24.0 Task 6, `ExpressInterestQueryTest`);
      `my/Tournaments.vue` declares a `brandId` prop it never uses; decline
      is possible before signup closes; `ScheduleRound` silently does nothing
      for a round with no open match; the default time on the desk's round
      form is set for the first round only; the console scope test walks a hand-written route
      list; a replayed `AdmissionIssued` out of order can null an existing
      holder; the deferred `afterCommit()` dispatches do not restore the
      brand context a later listener might read; the console's person
      search finds only people with a `ParticipantProfile`, and the issue
      for it is still owed (Task 6); the two "first operator" rules can
      diverge (Task 6 M-6); `FillIncompleteEntrant` names only the first
      unlinked person in its refusal (7c M4); the discipline is loaded twice
      per page view (7c M6); the `v-for` key in `MyCompetitionsCard.vue` and
      the duplicated `eventSlug()` of the two hub cards (7b M3, M4); the
      correction cascade never leaves its stage (Task 5 M-3);
      `usePollWhile()` leaves a `Poll` in the SSR process per server render
      of a polled page (final review, part 3, M1).
- [ ] Final review minors not taken in fix wave B: the
      invite code renders under `ViewCompetitions` (M7); the Tournaments
      dashboard stats `sum` a per-replica gauge (M8); German `detail` inside
      English notice bodies (M9); a re-report mails the other roster again
      (M10); profile visibility is projected and never read (M11); brand
      validation before the operator check (M12); the canvas signals some
      states by colour alone and zooms on every wheel (part 3, M5); "Alle
      Spiele in Meine Turniere" promises a list that does not exist (M7);
      the team page says "Runde n" without the section (M8); hand-written
      prop types on three pages (M9); "Meine Competitions", "Event" and the
      S / N / U column order (M6's remaining rows); a leaderboard value on
      *Meine Turniere* and the desk still prints with a decimal point.
- [ ] **`competition-prizes` is the odd block out**: it still fetches its
      choices over HTTP (`CompetitionChoicesController`, `useCompetitionChoices`,
      the `admin.competitions.choices` route; Platform's TODO names it too) and
      keeps the tournament pages' looser rule, so it shows the prizes of an
      `unlisted` event the four new blocks refuse. Move it onto
      `CompetitionBlockOptions` and `CompetitionBlockReader::listedCompetition()`,
      then delete the controller, the route, the composable and (if nothing else
      asks) `CompetitionChoiceData`.
- [ ] **A block's signup button goes to the page, not to the signup panel**: the
      competition page has no stable anchor for its "Play" panel, so the button
      cannot land on the form. Give the panel an `id` and link to it.

## Backlog

- [ ] Competition Board projection of prizes and sponsors (out of scope in 0.23.4, D-CSP-09).
- [ ] Multilingual prize texts (ADR-0068 content locales).
- [ ] A prize picture is not measured: the picker offers images only, a hand-built id of a non-image library item renders as a broken picture (R7).

- [ ] Convert StartMatch to an AuthorizingAction once participants have an
      authorization path (a roster-member row check): `ProjectMatchSessionLive`
      (GameOps, #115) left it plain because `MatchPageController` starts
      matches for side members who hold no capability.
- [ ] Count a match whose sessionState is a failure or unhealthy as blocked in the board's metrics (board design §8.4 point 3); today only the badge shows it — Blocking measures people busy elsewhere.
- [ ] Swiss pairing: greedy first-fit stays (D-CMP-24). Replacing it with a
      minimum-weight perfect matching (Edmonds' blossom) pairs some rounds
      differently for identical input, so it needs a decision when a Swiss
      competition is actually planned. The greedy failure mode is pinned by
      a test, so the swap has a target to beat.
- [ ] Multi-stage in the UI: a second stage with `entry_source =
      previous_stage`, `PreviousStageSeedSource`, cross-group ranking of
      runners-up (D-CMP-16 modelled it; nothing builds it yet).
- [x] Free-for-all heats as matches with N slots — the `grand_prix` stage
      format (0.39.0, ADR-0097, #652): generator, points-table calculator,
      advancing with fill-ups, console and public pages.
- [x] GameOps catalogue picker read model (ADR-0062): `competition_game_
      catalogue` from GameOps' `GameCatalogued` (0.20.0 slice 1, #33,
      #179). Not needed to run a tournament; needed to link a video-game
      discipline to its game. The editor's game/mode/map-pool picker reads
      it.
- [x] Consume GameOps' `MatchSessionLive`, `MatchSessionResultReported`,
      `MatchSessionFailed`, `SessionUnhealthy`, `SessionRecovered` and
      `DeploymentDestroyed` (0.20.0 slice 4, #115): `competition_match_servers`,
      the desk badge, direct result recording (D-CMP-11); a result for a
      voided, finished or cancelled match becomes a history note (§9.4).
- [x] A GameOps session that recovers `failed -> waiting` (and one that is abandoned or cancelled) emits `MatchSessionClosed`; `ProjectSessionState` clears `session_state` on it, on `MatchFinished` and on `MatchCancelled` (#423, 0.21.0).
- [ ] Reverb broadcasting for the desk and the public bracket; polling is
      the contract until then (D-CMP-22).
- [ ] OBS overlay with a public `share_token` route surviving brand
      resolution (ADR-0019) — with #117.
- [ ] Zone-aware `DateTimeField` for board instants (board plan ruling 11,
      #362).
- [ ] Per-group `advance_per_group` (board plan ruling 2, #362): a group
      stage advances the top `advance_count` by placement then group today,
      not a fixed number per group.
- [ ] Board Tree tab: live/next-up/blocked marks and the side check-in panel
      (board design §7.4, #362 follow-up).
- [ ] Board block modals at narrow layout widths (board design §7.5, #362
      follow-up).
- [ ] Board seed with more bracket formats (board design §11, #362
      follow-up).
- [x] Operator-level Reverb application for the console (board plan ruling 9,
      #363): done in #374 — the operator app is derived from `APP_KEY`,
      shared on console pages, authorised at `/admin/broadcasting/auth`, and
      `RefreshBoard` pings through `BoardPingCoalescer` again.
- [ ] Alert on lost board pings (#374, ADR-0059): a failed
      `CompetitionBoardChanged` is one failed Horizon job and a reported
      exception, with no metric and no alert; add a counter and a rule if
      silent loss ever matters.
- [ ] Enforce that console broadcasts use the operator app (#374): nothing
      stops a future console channel from registering on the default
      connection or an event from omitting `broadcastConnections()`; an
      architecture test for "console broadcast => `reverb-operator`".
- [ ] Live drag tooltip under the pointer while dragging a board block (board
      plan ruling 20, board design §7.3, #363 follow-up): the pending-changes
      bar naming each block's new start and end is the feedback today.
- [ ] Per-format settings validation for a later stage's typed settings,
      server-side (#363 follow-up, carried from the slice 1 final review):
      `StageData::rules()` validates every format's settings the same loose
      way; a format-specific validator is owed.
- [ ] Editing an undrawn later stage's settings (board design §9.3, #363
      follow-up, carried from the slice 1 final review, I7): only the first
      stage's settings are editable on the competition form today; a later
      stage's are fixed once added.
- [x] #375 quick bundle (0.21.0): deadline after start, uncounted calls, hidden
      call button, GDPR cache order, no-snapshot test, alert wording. The rest
      of #375 stays open.

- [x] 0.21.0: game-server results mode (spec A8, #116): the setting and its
      console forms (5.1), filing per mode (5.2), both sides confirming and the
      clock (5.3) and the desk's queue with confirm and reject (5.4) are in.
      The inbox reuses the queue in 5.7.

## Done

- [x] **The default "Tournament Admin" no longer corrects results** (0.35.5,
      D-CMP-51, #135): `CompetitionServiceProvider::defaultRoles()` lists the
      admin's eight capabilities explicitly, without `CorrectResults`; the
      correction stays with Brand Admin and with roles an operator grants it
      to (the Tournament Desk already lacked it). `permissions:sync` narrows
      an untouched admin and leaves a saved one alone
      (`TournamentAdminRoleTest`). A brand whose tournament leads should
      correct saves the role once with the capability.
- [x] **Call to play with Messaging unavailable** (#365): `CallToPlayTest`
      pins that a send that fails, or a `SendMessage` the container cannot
      resolve, neither throws nor delivers anything and logs one warning per
      person (`NotifiesRosterMembers` swallows it). The call itself is still
      recorded and its 15-minute window still starts, because the notices run
      after the commit and the Action never learns whether they arrived.

- [x] **Handles, not real names, on the participant pages** (0.34.0, D-CMP-50,
      #598, ADR-0065), `SPEC.md` "Personal data": the competition page, the
      team page and *Meine Turniere* print `@username` (a profile link where
      Community is on and the viewer may open it, "Player" without a handle),
      their props carry no display name, e-mail or account ULID
      (`Support\ParticipantHandles`, `Data\RosterMemberData`), and the
      linked-account and "not admitted yet" refusals name teammates by handle.
      The console keeps real names. Also closes the *Meine Turniere*
      `members[].userId` leak (final review part 2, M6). Follow-up: once the
      page-builder blocks (#595) are on develop, their `ParticipantMemberData`
      and `RosterMemberData` are the same shape under two names; fold them into
      one.

- [x] ADR-0015 everywhere, step 4 (0.31.0, `docs/superpowers/specs/2026-10-19-adr-0015-step-4-competition.md`, plan `docs/superpowers/plans/2026-10-19-adr-0015-step-4.md`): every write an authorizing Action, every controller read a Query, listeners and commands under named system actors, desk flags from `DeskPowers`, channels and rooms without a gate, the module in the app-wide guard; dashboard lines for open disputes and unconfirmed scores. Follow-up: `competition.view-entrant-contacts` still gates nothing (#516).

- [x] Competition sponsors and prizes (0.23.4, `docs/superpowers/plans/2026-10-11-competition-sponsors-and-prizes.md`): prizes, `CompetitionCreated`, draft `CompetitionDetailsChanged`, page/overview/hub/block surfaces.
- [x] **Page-builder blocks** (0.34.0, D-CMP-46, #595), `SPEC.md` "Page-builder
      blocks": `competition-list`, `competition-widget`,
      `competition-participants` and `competition-signup-countdown`, all
      `ViewerIndependent` with their editor options from
      `ProvidesEditorContext` (no HTTP fetch), the three that flip on the clock
      `LimitsCacheTtl`; they name only publicly listed events
      (`competition_event_summaries.visibility`, `scopeListedPublicly()`) and
      never a draft; the participant list shows handles (ADR-0065), never
      real names, through the same `ParticipantHandles` as the participant
      pages; the shared `CountdownTimer` moved to the host's components and
      got an after-state (`finished` slot); the demo seeds a `tournaments` page
      holding all four.

- [x] #116 the desk's chat inbox (0.21.0 slice 5): `admin/competitions/{competition}/chat`
      with filters, live pings, the open room in Community's desk panel and a
      waiting game-server result per match (`Desk\DeskInbox`, `Chat.vue`).
      The activity reader answers a page with one grouped query per fact
      (775 queries for a 64-room inbox became ~210; what is left is
      `MatchRoomSubject::roleOf`, 3 per room: a batch `roleOf` on the
      room-subject contract would remove it). Pings, subscription and refocus
      coalesce into one refetch (1.5 s trailing debounce, aborting the one in
      flight).
- [x] Desk inbox: the Chat inbox link on the desk shows for `competition.record-results`
      or `community.moderate-community` (`DeskPowersData.chatInbox`); the desk
      page stays closed to a moderator without a desk power, who reaches the inbox
      from the competitions list ("Chat inbox" row action, `canChatInbox`) (#429).
- [x] #116 competition and match chats (0.21.0 slice 2): rooms, timeline lines,
      page panels, Next games chat link and unread dot. Bridge, live state and
      desk inbox follow in slices 3–5.

- [x] **Board slice 4 — Personen-Schicht** (#365, board design §5.3, §7.4,
      §8.5, §9.4). The lens: `Board\People\PersonLens` (pure) lists every
      person with at least one open match across the event's competitions
      (plan ruling 18, not every roster member), each with their open
      matches and next-up; `BoardData::$lens` (`list<BoardPersonData>`, each
      with `list<BoardPersonMatchData>`) carries it, rendered by the new
      right-hand `LensDrawer.vue`, which can focus a match on the desk's Tree
      tab. Demand and collision: `Board\People\DemandSlicer` (pure) cuts the
      window into `box`-wide boxes and sums each box's participant-minutes
      and person-overlap, rated by `ProgressClock`, into
      `BoardData::$demand`. Call to play (board design §8.5):
      `Actions\CallToPlay` notifies every roster member of every side of
      every match not yet being played (`pending`/`scheduled`, plan ruling
      19) in a scope, each side addressed with its opponent's name, gated on
      `competition` being on for the brand since Messaging is a kernel
      module that cannot be off (plan ruling 7); race-safe inside one
      transaction that locks the competition row
      (`GuardsCompetitionLifecycle::guardStillBeingPlayed()`) then the stage
      row before checking and writing the 15-minute window, so two
      concurrent calls to the same scope serialise. Gauges (ADR-0059):
      `competition_slack_minutes` and `competition_stages_stalled` are
      evaluated at scrape time from `BoardCache::gaugeSnapshot()`, the
      tick's own per-event snapshot, never a live projection (plan ruling
      8, ruling P2 carried forward); the `competition` label is the slug.
      GDPR (design §13, §9.4): `CompetitionGdprHandler` exports and nulls
      `competition_play_calls.issued_by` on erasure (the call stays, its
      issuer does not; `started_by` needed nothing new, ruling 13);
      `Gdpr\ForgetPerson::forever()` now also forgets the cached board
      (`BoardCache::forget()`, all three box sizes) of every event the
      person holds a roster place in, since the cache carries their display
      name in the lens and in team/opponent names — the per-event gauge
      snapshot holds only slugs and counts and needs no erasure. Every new
      `Board*Data` class this slice added (`BoardPersonData`,
      `BoardPersonMatchData`, `BoardDemandBoxData`) went onto
      `config/cache.php`'s `serializable_classes` allowlist (ruling P5
      carried forward).

- [x] **Board slice 3 — Agenda coupling** (#364, board design §8.2, §8.3).
      `Listeners\ProjectAgendaPause` consumes Agenda's four programme-item
      events (ADR-0004), ungated (the #331 precedent), and upserts
      `competition_pauses` keyed on `agenda_item_id` from the flag Agenda's
      programme editor sets on a published item; a cancel, a cleared flag or
      an unpublished announcement deletes the row. Every write or delete
      re-announces the event's projected ends through
      `AnnounceProjectedEnd::forEvent()` when the module is on for the brand
      (controller ruling P7), so a pause change reaches the board without
      waiting for the five-minute tick. `CompetitionEndProjected` closes
      Agenda's own open-ended block for a published competition
      (`agenda_competitions.ends_at`), guarded on Agenda's side against a
      projected end that arrives earlier than the block's own current start
      — the ordering hazard a start move and its own re-announced end
      (ruling P3) can cross in flight (controller ruling P8).

- [x] The catalogue shipped in slice 10a with six cases (`ViewCompetitions`,
      `ManageDisciplines`, `ManageCompetitions`, `ManageEntrants`,
      `RecordResults`, `CorrectResults`); the item's "manage schedule",
      "enter a competition" and "view entrant contact data" are not cases
      and are owed with the screens that need them. Tournament Admin is the
      module's default role (ADR-0045).

- [x] Slice 10c — standings (the inventory's "absorb, then persist"). Five
      calculators behind one contract, pure like the generators, plus a
      `competition_standings` projection and `CalculateStandings` as the only
      writer — a full recompute per stage, never a row at a time, because a
      late correction moves Buchholz for everyone who faced anyone involved.
      `PairNextSwissRound` closes the loop 10b left open: Swiss rounds after
      the first are paired off the recomputed table, with refusals for a
      non-Swiss stage, an unfinished previous round, and pairing past the
      round count.
      **Four deviations from the absorbed engine, all in `SPEC.md`:** tied
      entrants now share a placement (standard competition ranking) instead of
      being separated by seed, which was reporting a 3rd and a 4th that no
      match decided; Buchholz gives a bye a FIDE-style virtual opponent rather
      than counting real opponents only, which was quietly costing the bye
      taker a place; brackets are identified by the `bracket` column rather
      than sentinel round numbers 100/200/202; and the table is persisted
      rather than computed at query time.
      One design gap found and closed: a calculator sees finished matches
      only, so a half-played bracket looked exactly like a finished one and
      would have crowned whoever won the deepest match so far. The stage's
      `final_round` is passed in settings.

- [x] Slice 10b — bracket engine absorbed from LanBrackets (ADR-0019). Five
      formats behind one `FormatGenerator` contract, plus `Stage` and the
      `match_connections` progression graph. Dropped the REST API, `ApiToken`
      auth, webhooks, the duplicate `User` table and the
      `(source_system, external_reference_id)` mapping as the ADR directs.
      **Generators are pure functions** — `list<string>` seed order in, a
      `BracketPlan` value object out — where the predecessor's took a stage and
      mutated the database. That is what lets `BracketMathematicsTest` prove
      every correctness property without a database, and it leaves
      `GenerateBracket` as the only writer.
      Each construction is a published one and `SPEC.md` names it: standard
      recursive seeding, the circle method as a 1-factorization of `K_n`
      (Kirkman 1847), serpentine partition, the `2(k-1)` losers structure, and
      Swiss as minimum-weight perfect matching.
      **Two deliberate deviations, both documented in `SPEC.md`:** the
      predecessor's single-elimination seeding is mathematically wrong (seed 1
      versus seed 5 in an eight-bracket; its tests only ever asserted that
      seeds 1 and 2 were separated, never the pairing), so the standard
      construction replaced it; and its double elimination has no crossover at
      all, so drop-in order is now reversed on alternate rounds. Swiss pairing
      was *not* corrected — greedy first-fit is kept, its forced-rematch
      failure mode pinned by a test rather than hidden, because swapping in a
      blossom matching changes tournament behaviour and needs a decision.
      Also fixed a 10a bug this slice exposed: `competition_matches` was unique
      on `(competition_id, round, position)`, which a winners *and* losers
      round 1 position 1 both violate. Now scoped to the bracket, with
      `COALESCE` so the stage-less matches 10a created stay constrained.
- [x] Slice 10a — Competition domain (bracket engine deferred to 10b).
      `Discipline` per ADR-0024: a video game is one *kind*, and duration,
      team size and scoring hang off the discipline uniformly so no consumer
      needs a null-game fallback chain. Shipped **without** the GameOps
      catalogue read model — its producer does not exist and neither does its
      contract (GameOps' SPEC lists no catalogue event even as proposed, and
      disagrees with D-GOP-04 on the fields). ADR-0024 sanctions exactly this:
      "ship `Discipline` with exactly one kind and add the rest later".
      Per-event teams (D-CMP-14) with a solo entrant as a team of one
      (D-CMP-13), so the bracket engine never branches on whether a side is a
      person or a squad. Entry gated on a confirmed Registration and nothing
      else (D-CMP-05) — admission possession is verified later, at check-in,
      and a test asserts `EnterCompetition` never mentions Admission.
      Eligibility comes from a read model fed by *two* Registration events,
      since submission knows who and confirmation knows they are entitled.
      `MatchScheduled` / `MatchFinished` emitted exactly as ADR-0012
      specifies, plus `MatchResultCorrected`. `MatchFinished` fires **once**
      per match, guarded by `finished_event_emitted_at` rather than by state
      alone, which is what stops GameOps tearing one deployment down twice
      (D-CMP-12). Arch test proves Competition imports no GameOps class — the
      only thing keeping that dependency one-way while GameOps is unbuilt.

<!-- Move completed items here with the PR that finished them. -->

- [x] Write `SPEC.md` — purpose, ownership boundary, event contract.
