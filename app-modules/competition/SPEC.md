# Competition — Specification

> Stable document. Describes what this module *is*. Task tracking lives in
> `TODO.md`.

## Purpose

Competition owns the contests a brand runs at an event: the competition itself,
its entrants, its schedule, and its matches — specifically the **match result
state**. It absorbs LanCore's Competition and CompetitionSchedule domains. Two
boundaries define it. Tournament trees, seeding and pairing logic were absorbed
from LanBrackets (ADR-0019) and are module-internal; and the
machinery that actually runs a match — game servers, match handlers — belongs to
GameOps, which owns server and handler *lifecycle* state while Competition owns
*result* state (ADR-0012). What is left here is the sporting truth of the event:
who entered, who played whom, when, and what the score was.

The surfaces built on the engine — lifecycle, signup, check-in, results
reported by participants, the tournament desk and the public pages — are
specified in `docs/superpowers/specs/2026-09-18-competition-design.md`
(D-CMP-15 to D-CMP-25). This document carries the model; that one carries
the flows.

## Owns

- **Competition** — a contest under an event: its `Discipline` (ADR-0024 —
  a video game is one kind of discipline; a pinball table, a quiz format or a
  judged contest are others), participant limit, signup window, ruleset
  text, its check-in and result-submission policy, and its **lifecycle
  status** (D-CMP-15): `Draft → Published → SignupClosed → Running →
  Finished`, `Cancelled` from anything but `Finished`, transitions enforced
  by the enum (`Published → Draft` unpublishes, `SignupClosed → Published`
  reopens). The **format is not here**: it belongs to the stage (design
  §7.1), and `competitions.format` was dropped with the lifecycle. `SignupClosed` exists so an organizer can close signups and
  resolve incomplete teams before anything starts. Where the discipline is a
  video game, `Discipline` references the game by GameOps game ULID and is
  itself the source of record for team size, duration hints and draws
  (ADR-0062).
- **Entrant** — a team or a solo participant taking part, with its roster of
  members referenced by Identity user ULID (one of them `captain`), its
  seed, and its signup state — including **`incomplete`** for a roster
  below the discipline's team size, which holds a slot until the organizer
  fills it from the interested list or declines it at signup close
  (D-CMP-17). Teams join by **invite code**. A person has **one live entry
  per competition** (D-CMP-48); entering before the event is the same
  signup window (see "Pre-signup").
- **Entry tickets** (`competition_entry_tickets`, 0.34.0, D-CMP-39,
  ADR-0085) — which admission each player of a live entry stands on, one row
  per person and live entrant: Competition's own record of the ticket lock
  it asked Admission for, unique on (competition, person) as D-CMP-48's
  database guarantee. See "Pre-signup".
- **Interest** — a person's public "interested to play" entry on a
  competition, shown next to the entered teams so people can find each
  other, and the organizer's pool for filling incomplete teams (D-CMP-17).
- **Results, reports and disputes** (D-CMP-19, design §8) — what each side
  *claims* happened (`match_result_reports`, keyed by slot position so a
  correction that re-routes entrants cannot invalidate a claim's keys), the
  dispute two disagreeing claims open, and the desk's resolution with its
  **mandatory** note. A recorded result is changed only by a correction, and a
  correction **cascades**: downstream slots are re-routed through the
  progression graph and every downstream match that was played on the old
  result is voided. `finished_event_emitted_at` survives a void, and a replay
  is owed a second `MatchFinished` only when the void announced the match again
  (`announced_at` newer, #421): an unannounced void emits nothing, an announced
  one lets GameOps end the session it reopened for the replay (D-CMP-12, once
  per play-through).
- **Match history** (`competition_match_history`, design §8.6) — an
  append-only timeline per match: scheduled, rescheduled, reported, confirmed,
  disputed, resolved, recorded, corrected, voided by correction, cancelled,
  plus `checked_in` and GameOps' `session_live` / `session_failed`, which are
  reserved and written by nothing in 0.9. This is #116's "nachvollziehbare
  Historie pro Match" without the chat, shown to both sides and to the desk.
- **ParticipantProfile** — the module's read model of a person as a competitor
  (display name, tag), populated from Identity events (ADR-0004). Competition
  never reads Identity's `User` model.
- **Match** — the pairing itself and its result state: which entrants, which
  round, when it is scheduled, and once played, the score, the winner, forfeits,
  and the recorded finish. Match status here is sporting status — scheduled,
  live, finished, cancelled — never infrastructure status. Around it:
  **result reports** from the two sides (agreeing reports record the result;
  differing ones make a dispute the desk resolves with a note), optional
  **proof** images in Platform's media library, and a **match history** —
  every report, confirmation, dispute, resolution, correction and voiding as
  a row (D-CMP-19).
- **Score entries** — for a `leaderboard` stage, an entrant's submitted
  time, points or jury score, per heat where the stage has heats, counted
  only once an organizer has verified it (D-CMP-16).
- **Schedule** — when matches happen across rounds and days.
- **Standings** — the ranking derived from recorded results, persisted per
  stage as a projection that `CalculateStandings` recomputes wholesale. See
  "Standings" under "Bracket mathematics" below.
- **Brackets** — structure, seeding and pairing, absorbed from LanBrackets
  (ADR-0019). Module-internal: no external service, no webhook endpoint. A
  **Stage** is one phase of a competition (a group stage feeding a playoff is
  two stages), carries the format and its typed settings, declares where its
  entrants come from (`signup` or `previous_stage`) and how many advance,
  and `match_connections` is the progression graph between matches. The UI
  builds one stage per competition today; the model is ready for more
  (D-CMP-16). The constructions and their guarantees are documented under
  "Bracket mathematics" below.
- **Prizes** (`competition_prizes`, 0.23.4) — a competition's display-only prizes in the organizer's order: placement label (≤ 60), prize text (≤ 160), optional description (≤ 500), optional picture (media-library ULID, usage `competition-prizes`), optional sponsor (Sponsoring's ULID, no FK). Saved as one list by `SaveCompetitionPrizes` (`competition.manage-competitions`), at most 30, editable in every state. Nothing reads them to decide anything (competition sponsors and prizes design D-CSP-03).

## Does not own

| Nearby concept | Owned by |
|---|---|
| Game server provisioning, match handler configuration, `Deployment` and `MatchSession` lifecycle state | **GameOps** (ADR-0012). Competition emits `MatchScheduled`, `MatchFinished` and `MatchCancelled` and never provisions, configures, or tears down anything. |
| The game catalogue, its modes, and server requirements | **GameOps** owns games/modes/server requirements outright (D-GOP-04 as amended by ADR-0062). Competition's `Discipline` references a GameOps game by ULID and keeps a **picker read model** projected from GameOps' catalogue event — name, icon, engine, modes — never a query against a GameOps model. Contest defaults (durations, team size, draws) live on the discipline itself, not in the projection. |
| Proof images and their storage | **Platform** media library (ADR-0035, ADR-0077): a proof is stored as protected media, which `/media/{id}` never serves. Competition stores the media ULID and decides who reads it, from its own tables (#322): the roster of either side of the match, or of the entrant that filed a leaderboard score, through `GET /tournaments/{competition}/proofs/{media}`, and the desk (`competition.record-results` or `competition.correct-results`) through `admin/competitions/{competition}/proofs/{media}`. Every refusal is a 404, every answer `Cache-Control: private, no-store`. Erasing the uploader deletes the proof object and nulls the reference; the report's scores stay (design §14). |
| User accounts, display names, avatars, Steam and other social identities | **Identity**. Competition keeps `ParticipantProfile` as a read model, plus `competition_linked_identities`, which records only *that* a provider is linked, for the signup rule (design §5.6). |
| Whether a competitor may be on site, badge, check-in | **Admission** |
| The entry fee as a commercial act, its order and invoice | **Registration** and **Commerce** (ADR-0006). Prize money and any other movement of funds never touch the platform (ADR-0007). |
| The room, LAN seats, or hardware a match is played on | **Resources** |
| Referees and tournament-desk crew, their shifts and assignments | **Staffing** |
| The public programme entry announcing the tournament | **Agenda**; brand pages and news around it, **Content** |
| Delivery of "your match starts in 10 minutes" | **Messaging** |
| Which roles may edit a result per brand | **Platform** (per-brand role data, ADR-0013) |

## Bracket mathematics

Absorbed from LanBrackets per ADR-0019. Every format here is a named,
published construction rather than an in-house heuristic, and this section
records **which** one, what it provably guarantees, and — where the shipped
code falls short of the proven algorithm — exactly where the gap is. The
guarantees below are asserted as properties in
`tests/BracketMathematicsTest.php`, which runs without a database because the
generators are pure functions from a seed-ordered `list<string>` to a
`BracketPlan`.

### Single elimination — standard (recursive) seeding

A bracket of `2^k` slots is filled by the recursively-defined permutation

```
S(1)  = [1]
S(2n) = for each s in S(n): s, then (2n + 1 - s)
```

giving `S(4) = [1,4,2,3]` and `S(8) = [1,8,4,5,2,7,3,6]`. It is the
bit-reversal permutation: slot `i` holds the seed you get by reversing the bits
of `i`. Two properties follow from the construction, which is why this is the
universal choice rather than one option among several:

1. **Every round-one pairing sums to `bracketSize + 1`.** 1 plays 16, 2 plays
   15. Each first match is as lopsided as the field allows, which is what a
   seeding is for.
2. **Seeds meet as late as the structure permits.** Seeds `i` and `j` cannot
   meet before round `k - floor(log2(max(i,j) - 1))`; 1 and 2 only in the
   final. No other arrangement delays *every* top pairing simultaneously.

**Byes fall out of the same construction.** A field of `n` plays in a bracket
of `2^ceil(log2 n)`; the absent opponents are precisely the highest seed
numbers, so byes land on the top seeds with no separate bye rule to get wrong.

### Round robin — the circle method (Kirkman, 1847)

Scheduling a round robin *is* the problem of decomposing the complete graph
`K_n` into perfect matchings — a **1-factorization**. Each round is one perfect
matching; the schedule is complete when every edge of `K_n` is used exactly
once. `K_{2m}` is 1-factorable and the circle method is the constructive proof:
fix one vertex, arrange the remaining `2m-1` in a circle, rotate.

It produces `2m-1` rounds of `m` matches, and that is **optimal** — a round can
retire at most `m` of the `C(2m,2) = m(2m-1)` edges. Odd `n` gets a virtual
entrant; whoever draws it sits out, and each real entrant takes exactly one bye
across `n` rounds.

Completeness here is structural, not tested into existence. The test asserts it
exhaustively anyway (n ∈ {2,3,4,5,6,7,8,12,15}), which is how a port earns
trust.

### Group stage — serpentine (boustrophedon) distribution

Splitting a seeded field into `g` groups fairly is a **balanced partition**.
Serpentine dealing — left-to-right, then right-to-left — gives every group one
seed from each band of `g`, so group seed-sums differ by at most `g-1`.
Sequential dealing would put seeds 1–4 in one group and 5–8 in another, which
is a sort, not a draw. Each group then plays the circle method, so within a
group every pair still meets exactly once.

### Double elimination — the `2(k-1)` losers structure

With `2^k` entrants the winners bracket is the single-elimination tree above.
The losers bracket must absorb a stream of arrivals while halving its own
field, which forces its shape: **`2(k-1)` rounds**, alternating *minor* rounds
(losers-bracket survivors halve each other) and *major* rounds (survivors meet
the fresh drop-ins). Losers from winners round `r > 1` drop into losers round
`2(r-1)`. The event needs `2n - 2` decisive matches — each of `n-1`
non-winners must lose twice — plus one if the grand final is reset.

Grand-final slot 1 is always the winners-bracket representative. The reset rule
depends on that invariant: if slot 1 wins, they have never lost and the event
is over.

### Swiss — pairing, and the honest gap

The correct formulation of a Swiss round is a **minimum-weight perfect
matching** on a graph whose edge weights punish score differences and forbid
rematches. **Edmonds' blossom algorithm (1965)** solves it exactly in
polynomial time, so an optimal pairing is computable rather than merely
approachable; FIDE's Dutch system is a rule-based specialisation of the same
idea. Round count is `ceil(log2 n)` — the rounds needed for exactly one
entrant to be able to finish undefeated.

**The shipped implementation is not that.** As absorbed, it is a *greedy
first-fit*: walk the standings-sorted list and pair each entrant with the first
later entrant they have not yet played. See "Known limitations" below.

### Deviations from the absorbed engine

ADR-0019 says absorb LanBrackets. It is not a mandate to absorb a defect, so
two behaviours differ deliberately. Both are visible in the seeding of every
event rather than hidden, and both are recorded here because they change
tournament outcomes relative to the predecessor.

| Deviation | Predecessor | Here | Why |
|---|---|---|---|
| **Single-elimination seeding** | Produces seed 1 v 5, 7 v 3, 4 v 8, 6 v 2 in an eight-bracket — pairing sums 6, 10, 12, 8 | The standard construction above — sums always `bracketSize + 1` | The predecessor's variant is simply wrong: it puts the 5 seed against the 1 seed in round one and can meet the 3 seed in a quarter-final. Its tests only assert that seeds 1 and 2 are separated, never the pairing, so the defect never surfaced. |
| **Double-elimination crossover** | None — drop-in `i` is wired to losers match `i` verbatim | Drop-in order is reversed on alternate rounds | Without a crossover, two entrants who just met in the winners bracket can be paired again immediately in the losers bracket. Every mature generator applies some reversal or rotation. |

### Known limitations

- **Swiss pairing is greedy, not optimal.** Greedy first-fit can paint itself
  into a corner: the last two entrants are a forced rematch even when a
  rematch-free pairing of the whole field existed. The code accepts the
  rematch rather than backtracking. This is asserted as a *deliberate* test
  case, not left to be discovered. Replacing it with a blossom matching is a
  change of tournament behaviour, not a refactor — it would pair some rounds
  differently from the predecessor for identical input — so it needs a
  decision, not a commit.
- **The double-elimination crossover reduces immediate rematches; it does not
  eliminate them.** Guaranteeing a rematch-free losers bracket at every field
  size is not achievable by reordering drop-ins alone.
- **The group-stage serpentine repeats a seed at each direction change**
  (A, B, B, A, A… for two groups). That is the predecessor's fill, preserved
  on purpose: a tidier loop would silently redraw every existing group.
- **Swiss plans one round at a time.** Only round one is generated up front;
  later rounds depend on results that do not exist yet. `pairNextRound()` is
  called per round, so a Swiss stage has matches but no progression graph.
- **Late entry into a Swiss stage (#793, D-CMP-68..70).** Off by default.
  `late_entry_until_round` N lets the desk add a single player while the next
  unpaired round is at most N; they join the stage's field from that round
  (`entry_rounds`). Each round they missed scores `missed_round_points` (0 or
  0.5) and counts for Buchholz like a bye (the entrant's own score as the
  virtual opponent). Withdrawn and disqualified entrants are not ranked, not
  paired and never given a bye, but their games stand for their opponents
  (D-CMP-71). A drawn game needs the discipline and the stage's `allow_draws`.

### Standings

A bracket decides itself; a league does not. Round robin, group stage and
Swiss carry no progression graph, so their result *is* their standings table —
and Swiss cannot even pair its next round without one.

Calculators are pure, exactly like the generators: entrants and finished
outcomes in, ordered entries out, no database. `CalculateStandings` is the
only writer, and it recomputes the whole stage rather than adjusting rows as
results land — a correction to a match played three rounds ago changes
Buchholz for everyone who faced anyone involved, and an incremental update
chasing that would be a second, subtly different implementation of the same
rules.

| Format | Ranked on | Then by |
|---|---|---|
| Round robin | Points (`points_win` / `points_draw` / `points_loss`) | Score difference |
| Group stage | The same, once per group | Score difference |
| Swiss | Score, a draw counting a half | **Buchholz** |
| Single elimination | The round you were knocked out in | — |
| Double elimination | The **losers**-bracket round you were knocked out in | — |
| Leaderboard | The aggregate (`best` / `sum` / `average`) of verified score entries, `higher` or `lower` being better per the stage's settings | — |
| Grand Prix | Points: the sum over all races (placement through the stage's points table, or the reported cup points) | Wins, count-back of the places, place in the last race, the organizers' ruling (ADR-0097) |

**Buchholz** (1932) is the sum of an entrant's opponents' final scores. A Swiss
event never pairs everyone against everyone, so no head-to-head table exists to
consult; strength of schedule is the only information the format actually
contains. It is meaningful once the stage is complete — mid-stage it moves as
opponents keep playing, which is inherent to the measure rather than a defect
here.

**Placement uses standard competition ranking** ("1224"): entrants who cannot
be separated share a placement and the next one skips the ties. Two semifinal
losers with no third-place match are both 3rd, and nobody is 4th.

### Deviations from the absorbed engine — standings

| Deviation | Predecessor | Here | Why |
|---|---|---|---|
| **Tied placements** | Strictly increasing; every tie broken by seed, so semifinal losers were reported 3rd and 4th | Ties share a placement; seed orders the rows for display only | A seeding is a prediction made before play. Using it to award a *final* placement lets a pre-tournament guess outrank the games. A brand wanting a decided 3rd plays a third-place match, which ranks like the real match it is. |
| **Buchholz and byes** | Summed real opponents only | A bye contributes a **virtual opponent** worth the entrant's own score | Counted naively, whoever took the bye has one fewer opponent contributing and drops a place — punished for the organiser's arithmetic rather than for anything played. FIDE's virtual opponent is the standard answer. |
| **Bracket identification** | Losers and grand-final matches encoded as round numbers 100, 200 and 202 | The `bracket` column the generator already writes | Sentinel values in an integer column are swept up by any query filtering "rounds 1..n". |
| **Persistence** | Computed at query time, stored nothing | A `competition_standings` projection with `computed_at` | Defensible for a live table, wrong for a finished one: a correction months later would silently rewrite the ranking a prize was awarded on, with no record that it had changed. |

### Leaderboard — a stage without matches

A quarter of SXLAN's real programme is not head-to-head: a jury scores a
casemod, Trackmania ranks best times, Fall Guys and PUBG award points per
heat. Forcing those into a bracket is what Challonge made the organizer do.
A `leaderboard` stage (D-CMP-16) has **no matches and no progression
graph**; its truth is `competition_score_entries` — one value per entrant,
or per entrant per heat — and `LeaderboardStandingsCalculator` ranks the
verified ones with the same standard competition ranking as every other
format. Unverified entries are invisible to the calculator, which is what
makes participant submission safe.

### Grand Prix — races with n drivers

A `grand_prix` stage (D-CMP-52..55, ADR-0097) runs races with up to n drivers
(2 to 16). A race is a match whose `round` is the race (or cup) number and whose
`position` is the lobby; its slots hold the drivers and the slot `score` is the
finishing place or the cup's points, per the stage's `result_unit`. The stage
settings, `GrandPrixGenerator` (fixed lobbies planned at the draw, reshuffled
ones one race at a time through `DrawNextRace`), the table's tiebreakers and
`GrandPrixAdvancement` (the best k of each lobby plus fill-ups; a tie at the cut
advances nobody and blocks the next stage's draw until `DecideStageTie` has
written the organizers' ruling) are described in ADR-0097 and
`docs/superpowers/specs/2026-11-04-grand-prix-stage-design.md`. Reporting uses
the head-to-head path unchanged except that the winner is read off the line.

**The public competition page shows one stage at a time** (`TournamentPages::stageOf()`):
the stage asked for with `?stage=<id>` when it belongs to the competition, else
the running one — the latest stage that has started (drawn, or a leaderboard
whose predecessor is done; the first stage always counts). A switcher lists
every stage when there are several. Score entry is offered only on the running
stage. The page cache is keyed by the shown stage.

### Known limitations — standings

- **Calculators see finished matches only**, so a half-played bracket and a
  finished one are indistinguishable from the results alone. `final_round` is
  passed in settings to close that gap; a pure call that omits it falls back to
  the deepest round played, which is right only for a completed stage.
- **Elimination standings report nothing until the deciding match is played.**
  Placement in a knockout means "where you were knocked out", and until the
  final resolves, nobody's is known.
- **All calculators but the Grand Prix's are head-to-head** and skip any outcome
  without exactly two sides — a bye counts for the entrant who took it but ranks
  nothing else. `GrandPrixStandingsCalculator` is the one that ranks n sides.
- **Group standings do not rank across groups.** Which winners advance, and how
  best runners-up compare, is a qualification question belonging to the playoff
  stage.

### How a plan becomes a bracket

Generators are pure and never touch the database. `GenerateBracket` is the only
writer: it takes the stage's field in seed order from `SignupField`, asks the
registry for the format, and persists the returned plan as matches, slots, and
`match_connections` edges. It refuses to run twice rather than orphaning
recorded results.

**Seeding is its own step** (D-CMP-20, design §7.3/§7.5). `SeedStage` asks a
`SeedSource` for the order and writes `entrants.seed`; `SeedSourceRegistry`
resolves the stage's `entry_source` to one. `RandomSeedSource` is the default
and `ManualSeedSource` carries the desk's drag order as an explicit override.
`PreviousStageSeedSource` — the one that reads the preceding stage's standings
and takes its `advance_count` — is the reason the seam exists and is not built:
adding it is one `register()` call, and no caller changes.

**Regeneration is allowed until the first result.** `ResetStage` deletes a
stage's matches, slots, edges and standings and clears `generated_at`;
`RegenerateBracket` is `ResetStage` and `GenerateBracket` in one transaction,
the desk's "draw again", and the only redraw allowed in `Running`, where a bare
reset would leave a running competition with no bracket. So a desk that spots
a wrong seeding fixes it instead of living with it. All three and `SeedStage`
refuse once any match of the stage is finished, has a winner, or carries a
score, or a leaderboard stage has a verified entry — seeds break ties in every
calculator, so renumbering after a result rewrites the table the results
produced. Regenerating does **not** re-seed: a hand-dragged order survives the
redraw.

**A leaderboard stage is never drawn.** It has no matches, so there is nothing
for `GenerateBracket` to write, and `StartCompetition` counts it as ready
without a draw.

`AdvanceBracket` walks those edges: given a finished match it moves the winner
(and, in double elimination, the loser) into the slot the graph names. It is
idempotent — re-advancing after a correction returns an empty list rather than
duplicating anyone.

Round-robin and Swiss stages carry **zero** edges. They are decided by
standings, not by progression, and the absence of a graph is the encoding of
that. `PairNextSwissRound` is the consequence: a Swiss round only becomes
knowable when the previous one finishes, so each round after the first is
paired from the recomputed standings rather than implied by a graph.

## Public contract (events)

Events are the only way other modules may react to this one (ADR-0004).
Payloads carry ULIDs and scalars — never Eloquent models. Every event is
dispatched after its transaction commits (`DB::afterCommit()`), so a refused
write announces nothing.

`MatchScheduled` and `MatchFinished` are named in ADR-0012 and are the contract
GameOps is built against. The table lists what is emitted today, with its real
payload; design §14 ("§12 reconciled") records where it departs from the
design's §12 and why.

| Event | Emitted when | Payload |
|---|---|---|
| `MatchScheduled` | A match has a time **and** every slot holds a side: when the desk times a full match, when the bracket fills the last slot of a timed match, and when a correction voids a timed match that is then on again between new sides. Never for a bye. Again on a reschedule. Consumers upsert on `match_id`. | `match_id`, `competition_id`, `event_id`, `brand_id`, `game_id`, `game_mode` (both null unless the discipline's game mode is `automated` in the projected catalogue, whatever its kind, D-GOP-30, #780; the mode is the discipline's `game_mode`), `round`, `scheduled_at`, `entrant_ids` (slot order), `member_user_ids` (entrant ULID => roster), `best_of` (the stage's `settings.best_of`, default 1), `map_pool` (the discipline's, empty unless it has a game mode), `entrant_names` (entrant ULID => team name). Stamps `competition_matches.announced_at`. |
| `MatchFinished` | A result is recorded — **once per play-through** (D-CMP-12, amended #421): the first time a match finishes, and again when a void announced it again (`announced_at` newer than `finished_event_emitted_at`) and it finishes again. A correction emits `MatchResultCorrected` instead. Not sent for a match closed because nobody can reach it (no side, every feeder finished): nothing was played and nothing was announced | `match_id`, `competition_id`, `brand_id`, `winner_entrant_id`, `scores` (entrant ULID => score), `finished_at` |
| `MatchCancelled` (GameOps 0.20.0, D-GOP-11) | An **announced** match (`announced_at` set) is taken back: a redraw deletes it (`redrawn`), a correction empties one of its slots before it was played (`side_removed`), a correction voids it and it is about to be announced again (`voided`, always before the new `MatchScheduled`), or its competition is cancelled while it is `scheduled` or `live` (`cancelled`). Once per announcement; clears `announced_at` | `match_id`, `competition_id`, `brand_id`, `reason`, `cancelled_at` |
| `MatchHistoryRecorded` (0.21.0, #116) | A match-history row was written (every kind) — after commit | `match_id`, `competition_id`, `brand_id`, `entry_id`, `kind`, `params` (`side`, `winnerSide`, `previousWinnerSide` as slot positions, `scores` by position, `scheduledAt`, `previousScheduledAt`; never ids, names, notes or proofs), `recorded_at` |
| `MatchResultCorrected` (D-CMP-12) | The desk corrects a recorded result | `match_id`, `competition_id`, `brand_id`, `previous_winner_entrant_id`, `winner_entrant_id`, `scores`, `corrected_by_user_id`, `corrected_at` |
| `CompetitionPublished` (D-CMP-15) | A competition becomes publicly visible | `competition_id`, `event_id`, `discipline_id`, `brand_id`, `name`, `slug` (0.9.1, #331), `status`, `starts_at`, `at` |
| `CompetitionCreated` (0.23.4) | `CreateCompetition` committed a new competition — always a draft. For read models that need every competition from its first moment (Sponsoring's); not a public announcement | `competition_id`, `event_id`, `discipline_id`, `brand_id`, `name`, `slug`, `status`, `at` |
| `CompetitionUnpublished` (0.9.1, #331; design §14) | An announced competition goes back to `Draft`. Only on a successful transition; a refused unpublish sends nothing | `competition_id`, `event_id`, `brand_id`, `unpublished_at` |
| `CompetitionAnnounced` (0.9.1, #331) — **projection-only, backfill** | `competition:announce-competitions`, once per competition of every brand and every status, on demand. Not a lifecycle event and not auditable; only a read model may listen, and a replay changes nothing once every row is projected. Never a replay of `CompetitionPublished` | `competition_id`, `event_id`, `brand_id`, `name`, `slug`, `status`, `starts_at`, `announced` (`status` is not `draft` and `published_at` is set; `false` tells a consumer to forget the competition) |
| `CompetitionRescheduled` | An announced competition's `starts_at` moves | `competition_id`, `event_id`, `brand_id`, `previous_starts_at`, `starts_at`, `at` |
| `CompetitionDetailsChanged` (0.21.0, #332) | A competition is saved by `UpdateCompetition` with a different `name`, `slug` or `event_id`, after commit, once per save — **drafts included since 0.23.4** (R1 of the competition sponsors and prizes design; Agenda ignores ids it has no row for). Nothing for an unchanged save or a start move (`CompetitionRescheduled` stays the start's event). A draft's change no longer refreshes the Competition Board (F12) | `competition_id`, `brand_id`, `event_id`, `previous_event_id` (set only when the event changed), `name`, `slug`, `status`, `starts_at`, `at` |
| `CompetitionEndProjected` (board design §8.3, #362) | A plan or pause write changes a published competition's projected end, and by `competition:board-tick` when reconciliation has moved it by more than 15 minutes since the last emission (`competitions.projected_ends_at_announced`). Not for drafts, finished or cancelled competitions | `competition_id`, `event_id`, `brand_id`, `planned_ends_at` (nullable), `projected_ends_at`, `at` |
| `CompetitionStarted` / `CompetitionFinished` / `CompetitionCancelled` (D-CMP-15) | The lifecycle moves | `competition_id`, `event_id`, `discipline_id`, `brand_id`, `status`, `at` |
| `SignupOpened` / `SignupClosed` (D-CMP-15) | Publish into an open window, reopen, or the window opening (`competition:signup-tick`, once per window); the organizer closes, or the tick once `signup_closes_at` passes | `competition_id`, `event_id`, `brand_id`, `entrant_count`, `at` |
| `EntrantRegistered` | A team enters, complete or not | `entrant_id`, `competition_id`, `competition_team_id`, `event_id`, `brand_id`, `registered_at`, `member_user_ids`, `state` (`registered` or `incomplete`), `team_name` (F3d, additive, the team's name at entry) |
| `EntrantWithdrawn` | An entrant is withdrawn, declined or disqualified — or, since 0.34.0, withdrawn by the system because its only player's ticket was lost (`reason` `ticket_lost`, D-CMP-39) | `entrant_id`, `competition_id`, `competition_team_id`, `event_id`, `brand_id`, `member_user_ids`, `reason`, `final_state`, `withdrawn_at` |
| `EntrantCheckedIn` | The desk or the captain checks a team in | `entrant_id`, `competition_id`, `competition_team_id`, `event_id`, `brand_id`, `member_user_ids`, `checked_in_at`, `via_self_service` |
| `EntrantUpdated` (F3d, D-RES-05) | An entry that holds a slot changed in a way none of the three above says: its **roster** (every add and remove goes through `MaintainsTeamRoster` — a join with the code, the desk's add, move and removal, a leave, a lost ticket — after `SyncEntrantCompleteness`, so the state between `incomplete` and `registered` is the new one), its **team's name** (`RenameTeam`, only when it changed) or an **undone check-in** (`UndoCheckIn`, back to `registered` — the entry restated, not an undo announced). After the commit, once per entry and change, for every entry of the team in `incomplete`, `registered` or `checked_in`; never for one that left. Consumers upsert on `entrant_id` and order by `at`. First consumer: Resources' seat overlay | `entrant_id`, `competition_id`, `competition_team_id`, `event_id`, `brand_id`, `team_name`, `member_user_ids` (after the change), `state`, `at` |
| `EntrantAnnounced` (F3d) — **projection-only, backfill** | `competition:announce-entrants`, once per entry of every brand and every state, on demand. Not a lifecycle event and not auditable; only a read model may listen. Never a replay of `EntrantRegistered`, which the metrics count. The roster is the team's now; `at` is when the chunk was read, so a live change after it wins | `EntrantUpdated`'s payload, `state` any `EntrantState` value |
| `MatchResultReported` / `MatchDisputed` (D-CMP-19) | A side reports; the sides disagree or one disputes | `match_id`, `competition_id`, `brand_id`, `entrant_id`, `user_id`, `at` |
| `MatchDisputeResolved` (D-CMP-19) | A dispute ends: the desk resolves it or corrects the contested result, or the sides agree after all (a confirm, an agreeing re-report) | `match_id`, `competition_id`, `brand_id`, `entrant_id` (the side the result went to, null for a draw), `user_id` (whoever ended it: the organizer, or the member of a side whose agreement settled the match), `at`. Not sent when a disqualification's forfeit ends a dispute: nobody acted on the match |

**Proposed, not emitted.** `MatchRescheduled` (`match_id`, `competition_id`,
`previous_scheduled_at`, `scheduled_at`): a reschedule already re-emits
`MatchScheduled`, which consumers treat as an upsert. `MatchCancelled` is
emitted since GameOps 0.20.0 (row above); it is the retraction the 0.9.0
review asked for (design §14, "`MatchScheduled` has no retraction yet").

**Requests to Admission** (0.34.0, ADR-0085). Competition dispatches
Platform's `AdmissionLockRequested` and `AdmissionLockReleased` after its own
commit — origin `competition`, reason `competition_entry`, reference the
entrant's ULID, the label "the entry to “:name”" in the brand's language — as
"Pre-signup" describes. They are Platform's events, not this module's; no
other module listens to them but Admission.

Competition's own `MatchResultReported` is a participant's claim and waits
for the other side (§8.2). GameOps' handler report is a different event,
`MatchSessionResultReported`, which is taken over per the competition's
results mode (D-CMP-11 as amended by D-CHT-13; `automatic` records directly).

The resolution note of `MatchDisputeResolved` is deliberately **not** on the
payload. §8.4 requires it and both sides are shown it, but it is free text one
participant wrote about another, and a contract event is read by modules with
no business holding it. It lives one row away, in `competition_match_history`.

## Consumes

Events from other modules that this module listens to, and the read models it
maintains from them. Every listener is idempotent and replayable (ADR-0004).

| Event | Owning module | Why |
|---|---|---|
| `RegistrationSubmitted` / `RegistrationConfirmed` / `RegistrationCancelled` / `RegistrationRejected` / `RegistrationStandingAnnounced` | Registration | Maintains `competition_eligible_registrations` (D-CMP-05). **Since D-CMP-40 (Round 11, 0.34.0) nothing reads it for a decision any more**: the §5.1 gate and the console's person search ask tickets only, so a confirmed registration alone opens nothing. The projection is kept, ungated and erasable, until it is dropped (TODO.md, "Owed"). Submit names the registrant, confirm grants, cancel and reject take it back (found by `registration_id`, outside the brand scope, since neither carries a brand), and the announcement restates a registration whole for the backfill `registration:announce-standing`. Ungated, so a brand switching the module on mid-event finds its registrations there. Since #336, `submitted()` and `announced()` refuse to write a tombstoned registrant's id (`ParticipantProfile::isErased()`): an existing row for that registration has `user_id` nulled instead — the row stays, matching `Gdpr\ForgetPerson::forever()`'s own erasure semantics exactly — and nothing is created for a registration this module never projected before the erasure. The backfill can no longer bring an erased person back into eligibility. |
| `UserRegistered` / `UserProfileUpdated` | Identity | Maintains `ParticipantProfile` (`display_name`, `username`, `visibility`). Ungated for the same reason. `identity:replay-profiles` backfills it. Since #336 a tombstoned id (`anonymized_at` set) is never written to again — a replay finds nothing to update. |
| `UserAnonymized` (#336) | Identity | The second way this module learns of an erasure — the first is its own GDPR handler. `Listeners\ForgetAnonymizedParticipant` tombstones `ParticipantProfile` (`display_name` → `'—'`, `username` → `null`, `anonymized_at` → the event's timestamp) and re-runs the eligibility and door-presence nulling statements, through the same `Gdpr\ForgetPerson::forever()` the GDPR handler calls — needed because `registration:announce-standing` and `admission:announce-ownership` are backfills that can restate the person long after the erasure. Ungated: a tombstone is a fact about the person, not about whether the brand runs tournaments. |
| `SocialIdentityLinked` / `SocialIdentityUnlinked` / `SocialIdentityAnnounced` / `AccountsMerged` | Identity | Maintains `competition_linked_identities`, the providers a person has linked, which a discipline's `requires_linked_provider` is checked against on entry and on every roster join (design §5.6). Global rather than per brand, and it stores no provider account id. It is ungated, because the events carry no brand and a brand switching the module on must find the links already there. `identity:announce-social-identities` backfills it. |
| `EventCreated` / `EventDetailsUpdated` / `EventRescheduled` and the seven lifecycle events | Event | Maintains `competition_event_summaries` — slug, name, time zone, lifecycle state and, since 0.34.0 (D-CMP-46), the event's `visibility` — which the public tournament pages resolve by and are gated on, and the page-builder blocks list by ("Page-builder blocks"). Ungated. `event:replay-details --with-state` backfills it. |
| `AdmissionIssued` / `AdmissionHolderAssigned` / `AdmissionHolderUnassigned` / `AdmissionCheckedIn` / `AdmissionCheckInCancelled` / `AdmissionRevoked` / `AdmissionOwnershipAnnounced` | Admission | Maintains the **presence read model** — which person the door has seen at which event. Read by check-in when a competition sets `requires_event_check_in` (D-CMP-18), by the console's person search (`holderIdsQuery()`), and — from #330 until 0.34.0 — by the §5.1 gate, which since ADR-0085 asks Platform's `TicketHolding` instead (row below). The row also keeps the ticket's short reference (`ticket_reference`, from `AdmissionIssued` and `AdmissionOwnershipAnnounced`), which only the demand export reads, and since 0.34.0 its buyer (`buyer_user_id`, from the same two events), which only the "assign this ticket to me" offer reads (D-CMP-49); both stay empty for an admission projected before their column existed until `admission:announce-ownership` restates it. An undone check-in (`AdmissionCheckInCancelled`) drops the person's door presence again, unless `remains_checked_in` says another standing row backs it. Gated on the brand the event names; `admission:announce-ownership` backfills it, but cannot restore a scan time. Since #336 a holder (and since 0.34.0 a buyer) that resolves to a tombstoned `ParticipantProfile` is written as null instead — the backfill can no longer bring an erased person back into the door read model or the person search. |
| `TicketHolding` (Platform contract, ADR-0085, D-PLT-23) | Admission binds it | Not an event: asked at call time, never memoised, whether a person holds a valid ticket for an event — the §5.1 gate (`EligibleRegistration::userMayEnter()`, which also refuses an erased person) — and which admission an entry locks (`admissionIdFor()`, `Actions\Concerns\LocksEntryTickets`). Fails closed when unbound |
| `AdmissionUnlocked` (0.34.0, ADR-0085) — **consumed** | Admission | `Listeners\RemoveLostTicketHolders`: a lock this module asked for (`origin_module` `competition`) stopped holding with reason `revoked` or `refused` (`released` is this module's own doing and ignored; the reason is matched as a string, Admission's enum is not part of the contract). `RemoveLostTicketHolder` (as `competition:ticket-lost`) asks `TicketHolding` again: another valid ticket is locked instead; otherwise the member leaves (D-CMP-39, "Pre-signup"). Queued after commit, three tries, gated on the brand; idempotent on `competition_entry_tickets` |
| `AgendaItemPublished` / `AgendaItemRescheduled` / `AgendaItemCancelled` / `AgendaItemAnnounced` (#364) | Agenda | `Listeners\ProjectAgendaPause` projects a programme item flagged "pauses tournaments" into `competition_pauses` on `agenda_item_id` (board design §8.2): a publish or reschedule that carries both times and the flag upserts the pause; a cancel, a reschedule without the flag, or an unpublished announcement deletes it. Ungated — a brand that switches Competition on later finds its pauses already in place. Every write dispatches `BoardInputChanged` and, if the module is active for that brand, re-announces the event's projected ends via `AnnounceProjectedEnd::forEvent()`. `agenda:announce-items` backfills it. |
| `GameCatalogued` / `GameRetired` (0.20.0) | GameOps | Maintains `competition_game_catalogue`, the discipline editor's game and mode picker (ADR-0062). Ungated like every projection here; `game-ops:announce-catalogue` backfills it (and `konventix:migrate` runs it on every deploy since 0.45.0). Each mode's `capabilities` (#780) are read through `GameCatalogueEntry::capabilities()`: the announce gate (`automated`), the map-pool rule (`maps`, required at discipline save, a warning at stage save), the signup-rule prefill and warning (`requiredAccount`, D-GOP-31) and whether the competition form offers game-server results (`reportsResults`). An unknown game or mode offers nothing. |
| `MatchSessionLive` (0.20.0, slice 4) — **consumed** | GameOps | `Listeners\ProjectMatchSessionLive`: upserts the connection details into `competition_match_servers` (password encrypted, `session_state` `live`), writes `session_live` once per session start, and starts the match at the session's `startedAt` through `StartMatch` unless somebody already started it. Gated on `competition` for the event's brand; idempotent. |
| `MatchSessionResultReported` (0.20.0, slice 4) — **consumed** | GameOps | `Listeners\RecordReportedResult`: takes the result over per the competition's `GameServerResultMode` (D-CMP-11 as amended by D-CHT-13: `automatic` records directly through `RecordMatchResult` as `competition:game-ops`; `sides_confirm` and `desk_confirm` file a game-server report; `off` writes a `session_result` history entry, once per score line however often it is redelivered) while the match is `scheduled` or `live` and the reported sides are the match's. The game-server report (`Actions\FileServerResult`, `source = game_server`, no entrant, no person, scores by slot position) is filed under the match's lock, at most once per match, with a `server_result_pending` history entry; `desk_confirm` files it with `escalated_at` set. A recorded result removes the pending game-server report (`RecordMatchResult`), whichever path recorded it; the timeline keeps what it said. The desk's dispute list shows participant reports only; any other state (voided, finished, cancelled), re-routed sides, a winner who is neither side or a draw the stage cannot carry (`GuardsMatchOutcome::guardDrawIsPossible`, as on every other result path) becomes a `session_failed` history note for the desk, never the result (§9.4). A redelivery of a recorded result does nothing. |
| `MatchSessionFailed` / `SessionUnhealthy` / `SessionRecovered` / `MatchSessionClosed` (0.20.0, slice 4) — **consumed** | GameOps | `Listeners\ProjectSessionState`: the failure reason (every GameOps `FailureReason` value) or `unhealthy` lands in `competition_match_servers.session_state`, which fills `DeskMatchData.sessionState` for the board badge; a failure also writes `session_failed` with a note. A recovery only clears `unhealthy` (to `live`); a failure clears on the next `MatchSessionLive`, on `MatchSessionClosed` (GameOps' abandon, cancel and reset) and on this module's own `MatchFinished` and `MatchCancelled` (#423, 0.21.0); an event older than the row's `state_at`, or of another session at the same instant, is dropped. Every change dispatches `BoardInputChanged`. |
| `DeploymentDestroyed` (0.20.0, slice 4) — **consumed** | GameOps | `Listeners\ClearMatchServer`: clears host, ports and password so nobody is told to connect to a dead server; `session_state` stays for the timeline. |
| `RoomActivityPinged` (0.21.0, #116, spec A7.2) — **consumed** | Community | `Listeners\RebroadcastRoomActivity` (gated on `competition` for the event's brand) finds the competition a competition room or match room belongs to and broadcasts `DeskRoomChanged` (`desk.room.changed`: `roomId`, `kind`, `subjectId`, `at`, no text) on the private `competition-desk.{competitionId}` channel of the operator console's Reverb app. `Desk\Broadcasting\DeskChannel` admits a console user holding `competition.record-results` or `community.moderate-community` whose console scope reaches the competition's brand, with `competition` on for it; it is registered on the operator connection only (`routes/channels.php`), like the board's channel. |
| `EventArchived` *(proposed)* | Event | Freezes competitions, results, and standings as history. Heard today only as a lifecycle state on the event summary. |

### Results from the game server (0.21.0, spec A8, D-CHT-13)

What happens to a result the game server reports is a setting, not a fixed
rule: `GameServerResultMode`, one of four values. The discipline carries the
default (`disciplines.game_server_results`, `automatic` unless changed; ADR-0062:
the discipline is the source of contest defaults) and a competition may
override it (`competitions.game_server_results`, null follows the discipline).
Both forms show the setting only when the discipline runs a GameOps game.

| Mode | The reported result |
|---|---|
| `automatic` | is recorded directly, as since 0.20.0 |
| `sides_confirm` | is filed as a game-server report (`match_result_reports.source = game_server`, no entrant, no person); **both** sides must confirm it. It is never recorded on its own |
| `desk_confirm` | is filed straight into the desk's queue |
| `off` | is kept on the match timeline only (`session_result`), never a report |

A `sides_confirm` report that is not confirmed by both sides within the
competition's window (`competitions.game_server_confirm_minutes`, default 10,
1 to 120) goes to the desk (`server_result_escalated`); the desk confirms or
rejects it, and nothing is recorded without a person's decision. On a
`desk_only` competition the sides may submit nothing, so `sides_confirm` acts
as `desk_confirm` there (`Competition::gameServerResultModeInEffect()`). At
most one game-server report exists per match (a partial unique index); every
reader of the sides' claims ignores it.

**`sides_confirm`, step by step** (0.21.0, Task 5.3):

- **Both sides confirm.** `ConfirmServerResult` keeps each side's confirm on
  the report as `slot position => the entrant that confirmed`
  (`confirmed_positions`) and writes a `server_result_confirmed` entry naming
  the side (the match room reads ":side confirmed the game server result.";
  the desk's confirm names no side and reads "Game server result
  confirmed"). A second confirm by the same side changes nothing, and a
  confirm given by a team a correction has since moved out of its slot no
  longer counts. Once every side standing in the match has confirmed, the
  result is recorded through `settleMatch()`, exactly like two agreeing
  claims (`MatchFinished` once, the bracket advances, the report is
  removed). The match page shows the server's score line to both sides with
  a confirm button
  (`POST /tournaments/{competition}/matches/{match}/server-result/confirm`,
  `competition.matches.server-result.confirm`).
- **Only while the sides own it.** A side may confirm only when the mode in
  effect is `sides_confirm` (`gameServerResultModeInEffect()`, so neither a
  `desk_confirm` competition nor a `desk_only` one) and the report has not
  been escalated. Once escalated, the desk owns the result (operator ruling,
  0.21.0 fix round 1): a side's confirm is refused ("the organizers decide"),
  the match page says the desk decides and offers no confirm
  (`MatchViewerData::$serverReportWithDesk`). A side may still dispute it or
  report its own result, which replaces it.
- **A side disputes.** `DisputeMatchResult` works on a server report as on a
  claim: the match is disputed, the report stays, further confirms are
  refused ("already disputed") and the desk resolves it with
  `ResolveDispute`, whose recording removes the report.
- **A side reports its own result.** `ReportMatchResult` removes the pending
  server report; from there the ordinary report/confirm/dispute flow
  decides. The history keeps `server_result_pending` and `reported` side by
  side. A confirm of the server result after that is refused ("nothing to
  confirm").
- **A redelivery does not undo any of this.** `FileServerResult` does not
  file a result again whose `server_result_pending` entry (same score line,
  same winner, matched in SQL on the jsonb payload) is already on the
  timeline while its report is gone —
  replaced by a side's report, disputed away, or rejected by the desk. A
  different score line is a new result and is filed.
- **The clock.** `EscalateServerResults`, run every minute by
  `competition:signup-tick` and gated per brand, sets `escalated_at` and
  writes `server_result_escalated` on a report older than the competition's
  window. Idempotent on the report id: under the competition and match locks
  the report is re-read, and one that is gone or already escalated is left
  alone, so a confirm and the tick at the same moment record at most once.
  The sides can no longer confirm an escalated report. A report whose match is
  no longer `scheduled`/`live` (cancelled, or closed another way) is dropped
  rather than escalated, and a **disputed** match is skipped (the dispute is
  already the desk's; the server's report is not escalated separately).
  Nothing is recorded by the clock: the desk is the only fallback (operator
  ruling 2026-10-05).
- The desk's dispute list (`TournamentDesk::disputes()`) shows participant
  reports only as the claims; escalated server results have their own queue
  (below). A disputed match's pending game-server report is shown beside the
  claims as read-only evidence (`DeskDisputeData::$serverReport`: score line,
  the winner the server named, when it reported).

**The desk's queue** (0.21.0, Task 5.4): `TournamentDeskData::$serverResults`
lists the stage's escalated game-server reports, oldest escalation first, and
only those whose match is still `scheduled` or `live` (a `desk_confirm` report
is filed already escalated, so the clock never drops it when its match is
cancelled). The competition desk shows them below the dispute list
(`ServerResultQueue`), with two verbs, both `RecordResults`:

- **Confirm** (`POST admin/competition-matches/{match}/server-result/confirm`,
  `ConfirmServerResultAtDesk`): writes `server_result_confirmed` and records
  the server's score line through `RecordResultAtDesk`, so every desk rule
  holds (a disputed match is resolved instead, a side still to come is
  refused) and `RecordMatchResult` removes the report. A second confirm finds
  nothing to confirm.
- **Reject** (`POST admin/competition-matches/{match}/server-result/reject`,
  `RejectServerResult`, optional `note` up to 500 characters): deletes the
  report and writes `server_result_rejected` with the score line and the note.
  The match is left to normal reporting, and a redelivery of the same result
  is not filed again (`FileServerResult::wasFiledBefore()`).

Both verbs post the `reportId` the queue row carries
(`DeskServerResultData::$reportId`). An action whose report is not the match's
current pending one (rejected meanwhile, replaced by a different result, gone)
is refused with a "has changed, reload" error on `desk` and records nothing; a
confirm on a report that has not gone to the desk (`escalated_at` null) is
refused too, the sides still own it. The desk page's reject asks for a
confirmation first and sends no note (the note field is for API callers); a
row's buttons are disabled while its request is in flight.

A disputed match's result in the queue offers no confirm: the dispute decides.

## Capabilities

Declared in `src/Enums/Permission.php`. Roles that grant them are per-brand
data, not code (ADR-0013).

- `ViewCompetitions`, `ManageDisciplines`, `ManageCompetitions` (create,
  publish, close, start, finish, cancel; edit rulesets and policies).
- `ManageEntrants`: fill or decline incomplete teams, rename, add, remove and
  move members, withdraw, disqualify, and enter a person (D-CMP-57).
- `CheckInEntrants` (the check-in list) and `ManageSchedule` (seed order,
  generate, draw again, reset, and the times of matches and rounds) — the
  desk's day-of work (D-CMP-23).
- `RecordResults` (also verifies and rejects score entries and resolves
  disputes before a result exists) and `CorrectResults` — the capability with
  the highest blast radius, since a correction cascades through the bracket
  and standings derive from it; it also resolves a dispute raised against a
  standing result.
- `ViewEntrantContacts` is declared and gates nothing yet: the module holds no
  contact data (design §14).

Two default roles (ADR-0045), materialized when a brand activates the module:
**Tournament Admin** holds eight of the nine, listed explicitly: every
capability except `CorrectResults` (D-CMP-51, #135), which stays with Brand
Admin and with any role an operator grants it to; **Tournament Desk** holds
`ViewCompetitions`, `CheckInEntrants`, `RecordResults` and `ManageSchedule`,
and so runs a tournament end to end except for corrections and roster changes.
`permissions:sync` narrows a Tournament Admin that still equals the shipped
default and leaves one an operator saved through the role editor
(`customized_at`) exactly as it is.

**Authorization is ADR-0015 (step-4 addendum 2026-10-19, 0.31.0).** Writes are authorizing Actions reached through `ActionDispatcher`; reads are `Query` classes under `Queries/`. The console Actions take the capability of their operation and the console-brand row rule (`Actions\Concerns\ChecksConsoleBrand`: the row's brand inside the console scope with Competition on; system actors pass): `manage-competitions` for the competition, its lifecycle, stages and prizes; `manage-disciplines`; `manage-entrants` for the field; `check-in-entrants` for `UndoCheckIn`; `manage-schedule` for the draw, the clock, the plan, pauses and calls (and `PairNextSwissRound`, the desk's "Pair the next round" and the token API's `:pair-next-round`); `record-results` for desk results, the game server's result and the verification queue (and `RecordMatchResult`, the GameOps contract); `correct-results` for `CorrectMatchResult`. Six Actions serve the desk and a participant and declare `platform.authenticated` with the rule in `authorize()`: `CheckInEntrant` (desk without a self-service user, else that user on the team), `WithdrawEntrant` (the reason names the path: organizer or captain), `RegenerateInviteCode` (organizer or captain), `StartMatch` (`manage-schedule` or a player of a side), `SubmitScoreEntry` (as organizer `record-results`, else the entrant's roster) and `ResolveDispute` (`correct-results` once the match is finished, `record-results` before). The participant Actions (`CreateTeam`, `JoinTeamByCode`, `LeaveTeam`, `EnterCompetition`, `ExpressInterest`, `WithdrawInterest`, `ReportMatchResult`, `ConfirmMatchResult`, `ConfirmServerResult`, `DisputeMatchResult`, `StoreProofImage`) are `platform.authenticated` with §11's membership rule in `authorize()` (`Actions\Concerns\ChecksParticipant`); business refusals stay in `handle()` with their German sentences. The inner Actions (`RecordMatchHistory`, `AdvanceBracket`, `CalculateStandings`, `EnsureStagePlan`, `SyncEntrantCompleteness`, `ForfeitRetiredEntrants`, `AnnounceSignupOpened`, `EscalateServerResults`, `FileServerResult`) admit only system actors (`SystemOnly`). Services are no Actions: `Board\AnnounceProjectedEnd`, `Projections\ProjectEligibleRegistration`, `Gdpr\ForgetPerson`, `Gdpr\DeletePersonsProofs`, `History\PlayThroughs`. The console reads through `CompetitionsAdminQuery`, `StagesAdminQuery`, `MatchesAdminQuery`, `EntrantsAdminQuery`, `TeamsAdminQuery`, `ScoreEntriesAdminQuery`, `PausesAdminQuery` (all `view-competitions`, the finders of every console endpoint), `DisciplinesAdminQuery` (`manage-disciplines`), `DisciplineChoicesQuery`, `CheckInListQuery` (`check-in-entrants`, asked first), `ConsoleCompetitionsQuery` (the create page) and `DeskInboxCompetitionsQuery` (the chat inbox, for the desk and community moderators); page assembly lives in `Console\*Reader` classes that take proven rows. The desk's flags come from `Desk\DeskPowers`, each the capability of the Action behind it; the desk page (any desk power), the chat inbox (record or moderate) and the desk proof route (record or correct) ask it before the lookup. Participants read through `MyTeamsQuery`, `MyEntrantsQuery`, `MySideQuery`; the public pages through `PublicEventQuery`, `PublicCompetitionsQuery`, `PublicMatchesQuery` (a visitor as `competition:public`); anything not theirs or not public is a 404. The navigation entries name `CompetitionsAdminQuery` (Competitions, Competition board) and `DisciplinesAdminQuery` (Disciplines). Background work runs as named system actors: `competition:game-ops`, `competition:session-live`, `competition:session-state`, `competition:signup-clock`, `competition:escalate-server-results`, `competition:backfill-stage-plans`. The board and desk channels and the room subjects ask `canQuery()`, `DeskPowers` and `Actor::can()` instead of a gate. The app-wide guard (`tests/Unit/ArchitectureTest.php`) walks every module, this one included; there is no module list.

Entering a competition, joining a team by code, registering interest,
reporting, confirming or disputing a result and self-service check-in are
**not** capabilities: they follow from a ticket in one's own name (D-CMP-40,
amending D-CMP-05 and §5.1 addendum #330), one live entry per person
(D-CMP-48) and membership in a side.

## Activation

Pennant feature name: **`competition`** (the module's kebab-case name), gated
per brand (ADR-0003):

- **Routes.** Every brand-host route carries `ensure-module:competition`,
  added by the base provider. The operator console cannot carry it, because
  that host resolves no brand, so `ScopesToOperator` treats a brand with the
  module off as a stranger: its rows answer 404, the lists leave it out and
  the brand pickers do not offer it.
- **Navigation.** Competition has no brand-area entry. Its two console
  entries are filtered by capability only, as Platform's admin navigation is
  (ADR-0029).
- **UI slots.** The two hub cards are registered at boot and hidden by the
  hub registry wherever the module is off.
- **Listeners.** Door presence short-circuits on the brand the event names.
  The eligibility, name, event-summary and linked-account projections are
  ungated on purpose, so a brand switching the module on mid-event finds them
  filled (design §5.6, §14); the linked-account events carry no brand to gate
  on at all.

With the feature off a brand runs its event without tournaments: no
competitions, no signups, no schedule, no standings. GameOps becomes inert for
that brand as a consequence — every trigger it reacts to originates here — so
enabling `game-ops` without `competition` gives a brand nothing.
`CompetitionActivationTest` proves both hosts go quiet.

With `competition` off the hub card and the block do not render (registry gates); stored prizes stay.

## Surfaces

**The desk's chat inbox** (0.21.0, #116, spec A7.2, D-CHT-11) is
`GET /admin/competitions/{competition}/chat` (`admin.competitions.chat`) and
its JSON refetch `…/chat/data` (`admin.competitions.chat-data`), on the
operator console for `competition.record-results` or
`community.moderate-community` (Community's capability, by name; `DeskPowers`, then `DeskInboxCompetitionsQuery`). The
competition's own brand must run `competition` and `community`
(`ScopesToOperator`, then Community's `ModuleInactiveInConsole`); another
operator's competition answers 404. `Desk\DeskInbox` lists the competition
room, then the match rooms whose two slots hold an entrant — live,
scheduled, pending, finished, cancelled — and asks Community for their
activity once per room kind through Platform's `RoomActivity` (last line,
unread for the console user, "waiting for desk"); a match whose game-server
result waits for the desk carries it as `serverResult`. The open room is
Community's `community/rooms/DeskRoomPanel`, resolved by its registered
name; the page follows `competition-desk.{competitionId}` pings and polls
every 15 seconds.

**The competition board** (board design §117, ADR-0029) is
`/admin/competitions/board`, on the operator console: `CompetitionsAdminQuery` (`ViewCompetitions`) opens the page, its JSON refetch and the block
modal's lazy tabs alike, and `ScopesToOperator` answers 404 for an event of
another operator's brand or of a brand with `competition` off — there is no
brand-area entry, because the operator console resolves no brand at all
(ADR-0029). The board's own writes — the Plan tab's save and both drags
(`BoardPlanController`) and the hand-entered pause editor
(`BoardPauseController`) — sit behind `ManageSchedule` on their own
controllers; adding, editing or removing a stage (`CompetitionStageController`) stays
behind `ManageCompetitions`, the same capability the competition form itself
needs.

The board refreshes live (#374). Every input change reaches `RefreshBoard`,
which forgets the event's cached boards and records the event in the
request-scoped `Board\BoardPingCoalescer`; after commit, once per event and
per request or queue job, that queues one `CompetitionBoardChanged`
(`ShouldBroadcast`, `competition.board.changed`, payload `version`) on
`private-competition-board.{eventId}` over the operator console's own Reverb
application (ADR-0025 amendment). The page joins through
`POST /admin/broadcasting/auth`, where `BoardChannel::join()` makes the page's
own three checks, refetches on every newer version and keeps its 60-second
poll running; its header reads "Live" while connected and subscribed.

**Chat rooms (0.21.0, #116, ADR-0078).** Competition answers for two room
kinds through Platform's room-subject registry (`Rooms\CompetitionRoomSubject`,
`Rooms\MatchRoomSubject`): a competition room for the members of its active
entrants and the desk (`competition.record-results`), a match room for the two
sides' rosters and the desk; read-only once the competition/match is finished
or cancelled; retention 30/90 days after the event. Community owns the rooms.
The chat is shown as a Chat tab on the competition page and a panel on the
match page, for readers only, through the slots `competition.page.chat` and
`competition.match.chat` (`Rooms\ChatSlots`) that Community fills with
`community/rooms/RoomPanel`; for everybody else the tab and the panel do not
exist.
`exists()`/`describe()` answer brand-independently and always name the
competition's event; the `can*()` answers read with `withoutBrandScope()` and
the subject's own brand, reachable through the resolved brand or, on the
admin host, the `ConsoleScope`.

**The check-in desk's seat panel** (F3c, #593, D-RES-04). The desk's check-in
list (`GET /admin/competitions/{competition}/check-in`) carries the UI slot
`competition.desk.check-in` (ADR-0003; context `eventId`, `brandId`,
`competitionId`), resolved with the competition's brand in context
(`Platform\Slots\ConsoleSlots`). Each team has a "Show seats" toggle
(`aria-pressed`, named for its team, offered only when a module fills the
slot); the page binds the selected team's roster to the panels as `subject-ids`
(the members' user ids) and `subject-names` (their display names) and a heading
"Seats of :team", and renders what comes back. Resources fills it with the
members' places on the plan, and says "No seat assigned" for a member without
one. Competition reads nothing of Resources and nothing changes in its own
model: the roster is what `CheckInPageReader` already hands the page, and a
desk account without Resources' `view-resources` gets no panel and no button.

**Prizes and sponsors** (0.23.4, `docs/superpowers/specs/2026-10-11-competition-sponsors-and-prizes-design.md`): the editor's Prizes section; on the competition page a Prizes section and a "Sponsored by" row; on the tournament overview at most three "Presented by" logos, "+N" and a "Prizes to win" hint; the live hub card `competition.prizes` (order 42; the event's published, not cancelled competitions with prizes; withdrawn when none); the page block `competition-prizes` (one competition, optional heading, sponsors switch; nothing for a draft). All read `Prizes\PrizeShowcase`. Sponsors and a prize's sponsor come from Platform's `Sponsors\SponsorDisplay` — Competition never reads Sponsoring; where Sponsoring is off, prizes show without sponsors. Prize pictures are resolved by `Prizes\PrizePictures` only (library access; the architecture test's one doorway). Sponsoring links Competition › Sponsors into the editor through the UI slot `competition.admin.edit` (context `competitionId`, `brandId`), which the editor resolves with the competition's brand set.

**Page-builder blocks** (0.34.0, D-CMP-46, #595). Beside `competition-prizes`, Competition contributes four block types from its `registerBlockTypes()` hook, on the block contract of Platform's SPEC ("The block contract"): each is a `BlockType` with a payload Data class (`Data\Blocks\*BlockData`, validated on save: the event or competition must be the page brand's), `ResolvesBlockProps` into a `*ResolvedData`, `HasBlockEditor`, `ViewerIndependent` and `ProvidesEditorContext`. They are offered in the page editor only where `competition` is on, and render nothing where it is off.

- **`competition-list`** (`CompetitionListBlock`, payload `eventId`, `heading`): the event's competitions that are not drafts, soonest start first (the tournament overview's order), each as a card (`Data\Blocks\CompetitionCardData`): name, discipline, team size, format, start, the signup state, the signup opening and close, `entrants` against `maxEntrants`, and the button to the competition's page.
- **`competition-widget`** (`CompetitionWidgetBlock`, `competitionId`, `heading`): the same card for one competition, under the editor's heading or the competition's name.
- **`competition-participants`** (`CompetitionParticipantsBlock`, `competitionId`, `heading`, `showMembers`): the entries that hold a slot (`incomplete`, `registered`, `checked_in` — the rows the competition page lists; a withdrawn or disqualified entry is not there) by seed and then by team name, at most `CompetitionBlockReader::MAX_LISTED_TEAMS` (100) with `more` counting the rest; a short roster is marked. Under each team its players, unless `showMembers` is off.
- **`competition-signup-countdown`** (`CompetitionSignupCountdownBlock`, `competitionId`, `label`): counts down to `signup_closes_at` while the signup is `open` or `full`, and says "closed" afterwards. The server resolves the state, so a closed, running, finished or called-off competition is a sentence and never a timer; for a page that was open when the clock ran out, the shared `CountdownTimer` (`resources/js/components/countdown/`, moved out of Event, whose own countdown block is unchanged) swaps to the same sentence through its new `finished` slot, announced once as a status. A competition with no close set has nothing to count down to and says the signup is open; one not open yet says when it opens.

**What a block may name.** All four read through `Blocks\CompetitionBlockReader` and owe the *listing* rule `tickets-for-event` owes (Registration's `EventSummary::scopeListedPublicly()`, #240), because a page is addressed by no event: the event is publicly listed — `EventSummary::scopeListedPublicly()`, the tournament pages' own public states (`published`, `running`, `concluded`) **and** `visibility = public`; an `unlisted` event is reachable by link and never listed — and a draft competition is nobody's business. `competition_event_summaries.visibility` is projected from `EventCreated` and `EventDetailsUpdated` (null until heard, which reads as not listed; a payload without it changes nothing; the migration backfills it from `events` once, `event:replay-details` restates it). Anything else — an unknown id, another brand's (the ambient `BrandScope` is the filter), a draft, an unlisted event — resolves to `found: false` and the component renders nothing; an odd stored shape is normalised, never thrown on. `competition-prizes` keeps the tournament pages' looser rule (an unlisted event's prizes show), see TODO.

**The signup state** (`Enums\SignupState`): `upcoming` (`Published`, window not open yet), `open`, `full` (inside the window, `entrants >= max_entrants`, counted as `EnterCompetition` counts them), `closed` (`SignupClosed`, or the window passed — derived from the clock because `competition:signup-tick` moves the status up to a minute late), `running`, `finished`, `cancelled`. There is **no waiting list** (D-CMP-38): a full competition says "full" and the button points at the page, only an `open` one invites a signup. The button is a plain link to the competition's page, where signing in, the ticket check and the entry happen, so no prop depends on the viewer.

**Caching.** All four are `ViewerIndependent` (D-PLT-15): one rendering per brand, locale and URL root, shared by every visitor, signed in or not. The three that flip on the clock are `LimitsCacheTtl` — `cacheTtlFor()` is the time to the next signup opening or close among the `Published` competitions in question (the event's for the list, the competition's for the widget and the countdown), rounded up, at most the renderer's window, at least one second — so the shared rendering and the guest page cache (`GuestPageCache::limitTtl()`) flip "open" to "closed" at the close, not a TTL later. The participant list flips on no clock: an entry that arrives or leaves shows within the renderer's window (60 s) and the page cache's TTL, and the competition's page, one click away, is live. Counts and states are therefore as old as that window; the limit is enforced by the Action, never by a block.

**Who is named.** The participant list shows **no more than the competition's public page**, and names a player exactly the way that page does (D-CMP-50, "Handles, never real names" under Personal data): the rows are the page's; a team's name is the captain's own; a player is a `RosterMemberData` (`username`, `profileUrl`), worked out by the one `Support\ParticipantHandles` the competition page, the team page and "Meine Turniere" use — the handle from `ParticipantProfile.username` (ADR-0065), printed by the shared `PersonHandle` component as `@username`, and a neutral "Player" for a person with no handle (erased, or never projected). The block is `ViewerIndependent`, so its rendering is the guest's: `profileUrl` is `/u/{username}` only while Community is active for the brand **and a guest may open that profile** (`OpenableProfiles`), never merely because Community is on — a brand-internal profile is a plain handle, not a link that answers 404. The props carry no display name, e-mail, account or team ULID, invite code, or interest-list note; an organizer may switch the players off and list team names only. ADR-0064's attendee-list opt-in answers "may I be listed as *attending an event*"; an entry is a different, deliberate act (the captain enters a team under a name, the roster is on the page), so the opt-in does not gate this list.

**Editor options** (`ProvidesEditorContext`, D-PLT-15). The four editors take the page brand's events that have competitions (with whether each would be listed today) and its competitions, drafts included (with their state and the same flag), as `context.options[<key>]` (`Data\Blocks\CompetitionBlockOptionsData`, built by `Blocks\CompetitionBlockOptions`), typed `BlockEditorProps<Payload, Options>`; nothing is fetched. The competitions come through `BrandCompetitionsQuery` or, for a person who composes pages without seeing competitions, `PageEditorCompetitionsQuery`; a person holding neither (the editor also opens for `view-static-pages`) gets no options and nothing is reported. A footer column or an operator-wide composition gets none: these are page blocks. The editors say, before the page goes live, that a draft competition or an unlisted event shows nothing.

**Dates** are instants, printed on the event's clock (ADR-0027) through `formatEventDateTime` with the event's `timezone` in the props. The demo seed ships a `tournaments` page holding all four (`DemoCompetitionSeeder::seedTournamentsPage()`).

## Token API and MCP tools (#666, ADR-0073, ADR-0096)

The planning of the module under `/v1/brands/{brand}/…` (`routes/api/v1/competition.php`),
over the console's finder Queries, `CompetitionData` / `DisciplineData` /
`CompetitionPrizesInput` / `StageData` / `StagePlanData` / `PauseData` and
Actions, so a refusal is the console's: `disciplines` (list, create, update),
`competitions` (list with `event`, `status`, `search`; read; create; update),
`competitions/{id}:publish`, `:unpublish`, `:cancel`, `:close-signup`,
`:reopen-signup`, `:start`, `competitions/{id}/prizes` (read, whole-list
replace), `competitions/{id}/stages` (list, add), `competition-stages/{id}`
(remove) and `competition-stages/{id}/plan` (whole-plan replace), and
`competition-pauses` (list with `event`, create, replace, delete). The console's
`/transition` is not offered: each arrow is its own route, a refused one is a
409 naming where the competition stands; `:start` and `:reopen-signup` have
preconditions beyond the table (a drawn first stage, no incomplete roster, the
drawn field is the field; no drawn bracket) and their 409 gives the Action's
reason. The two lists (stages, pauses) are the only reads the console has no
route for: a client cannot find the ids the writes address otherwise. Finish,
the entrants, the check-in, tournament and chat desks (results, brackets, call
to play) and the self-service routes have no endpoint and no tool; that is an
operator decision.
Reading takes `view-competitions` (disciplines: `manage-disciplines`, the list also
`manage-competitions`, #666), writing
`manage-competitions` (competitions, stages, lifecycle) / `manage-schedule`
(plan, pauses) / `manage-disciplines`; each endpoint checks `ModuleGate`
itself. A competition read carries every field of the form (an update takes it
back whole) plus `entrantCount`; no read returns an entrant, so no tool is
`personalData`. The event of a write is checked by `Support\BrandEvents`
(Platform's `ConsoleEventSources`, as the console's picker), shared with the
console.

What a call does, and does not: every write leaves a `competition.*` audit entry
(`CompetitionPlanningRecorded`, after commit; the console's writes leave it
too, since #666): `discipline-created`, `discipline-updated`, `created`,
`updated`, `published`, `unpublished`, `cancelled`, `prizes-saved`,
`stage-added`, `stage-updated` (console only, D-CMP-58), `stage-removed`, `stage-plan-saved`, `pause-created`,
`pause-updated`, `pause-deleted`, `started`, `signup-closed`, `signup-reopened`,
and the desk's `entry-created` (D-CMP-57; subject the entrant, context ids only)
(the scheduler's close of a lapsed window is audited as the system actor). **No planning
write mails anyone.** `SignupOpened` (publishing into an open window, the tick,
a reopen) has no listener in any module. `:publish` makes the page public and
Agenda, Sponsoring and Resources project it; `:cancel` (also on a running
competition) strikes the Agenda block, closes the Community room, ends every
entrant's ticket lock (Admission), retracts announced matches (`MatchCancelled`:
GameOps ends the session and returns its server, the room and the badge follow);
entrants and the drawn bracket stay. Publishing does arm the scheduled "signup
closes soon" mail (`competition:signup-tick`, D-CMP-43) for a window that closes
within a day, exactly as in the console. All of it follows the commit (`DB::afterCommit`), so every
write is `dryRun`-safe: the rollback drops it all.

The second part (stages, plan, pauses, close, reopen, start), traced through
every module: **none of the nine writes sends mail itself, and none withdraws
anyone.** `:close-signup` emits `SignupClosed`, heard by the board's
forget-and-ping only (incomplete rosters wait for the organizer, §5.4;
`competition.entry-withdrawn-by-system` is the lost ticket's, D-CMP-39).
`:start` emits `CompetitionStarted`: Resources' and Sponsoring's read models
and the board; nobody is told. `:reopen-signup` emits `SignupOpened` (no
listener) but puts the competition on `Published`, which **arms the one
"signup closes soon" reminder** of `competition:signup-tick` (D-CMP-43): when
the close date is under 24 hours away, the window is open and no reminder was
stamped before, the next tick (within a minute) mails the captains of
incomplete teams (`competition.signup-closing-team`) and the interested players
without a team (`competition.signup-closing-interest`), once per competition
(a republish after an unpublish does the same). A reopen over a passed close
date is closed again by the tick without mail. The tool descriptions say so, and
the three moves are `destructive`. A dry run arms nothing: the tick reads
persisted state. A stage, the plan and a pause send nothing; they re-announce
the projected end (`CompetitionEndProjected`, after commit), which Agenda
writes into the block of the public programme (`agenda_competitions.ends_at`)
for a published competition with a start; Agenda's own pauses
(`agenda_item_id`) are listed with `fromAgenda: true` and refused on update and
delete (409), as in the console, and any pause write is refused once the event
is over. Removing a stage is refused unless it is the undrawn last stage behind
the first (the console's rule), so a drawn bracket is never dropped by a
delete; a plan write moves times only, never a bracket, a match or an entrant;
a plan `PUT` replaces the whole plan (what is not sent is cleared, round
overrides included). `:publish` takes a draft only and `:reopen-signup` a
closed one only: the transition table would let either reach the other's
target, which the console avoids by choosing the Action from the state.

## Pre-signup (0.34.0, Round 11, D-CMP-37 to D-CMP-48)

Signing up **before** the event is the ordinary signup window, nothing new:
a **binding entry** with its team and roster (D-CMP-37), the competition
holding the slot, and the organizers seeing the demand in the numbers long
before the doors open. There is **no waiting list** and no promotion
(D-CMP-38: a full competition is refused, as before), **no approval**
(D-CMP-41: passing the ticket check registers the entry, and a team stays
`incomplete` until its roster is full), **no `signup_mode`** (D-CMP-42: the
window says it) and **no feature flag** beyond the module gate (D-CMP-44;
a competition opts in by having a window).

- **The gate is a ticket** (D-CMP-40): a non-revoked admission in the user's own name, crew admissions included, asked of Platform's `TicketHolding` (ADR-0085) through `EligibleRegistration::userMayEnter()` — at call time, never memoised; an erased person (`ParticipantProfile::isErased()`) is never eligible. A confirmed registration alone opens nothing. **Every member of an entering roster** needs one, not only the members the entry adds. The presence projection stays for what the contract cannot answer: the door (§6), the desk's person search, the CSV's ticket reference and the D-CMP-49 offer.
- **A live entry locks every player's ticket** (D-CMP-37, D-CMP-39, ADR-0085; `Actions\Concerns\LocksEntryTickets`). When a person comes onto an entry that holds a slot — the entry itself (`EnterCompetition`, the whole roster), a join with the code, the desk's add, a move, the fill-up (`MaintainsTeamRoster::addRosterMember()`, for every live entry of the team) — Competition asks `TicketHolding::admissionIdFor()` for the admission, writes the row in `competition_entry_tickets` and dispatches `AdmissionLockRequested` after its commit (origin `competition`, reason `competition_entry`, reference the entrant's ULID, label "the entry to “:name”" in the **brand's** language, `LocaleResolver::forBrand()`, so the stored phrase does not depend on who asked). It releases with `AdmissionLockReleased`: the member's own lock when they leave the team (leave, removal, a move, a lost ticket); every lock of the entrant when it leaves the field (`RetiresAnEntrant`: withdrawn, declined, disqualified, `ticket_lost`); every lock of the competition when it is **finished or cancelled** — locks end at the latest with the competition, and an entry in a finished or cancelled competition locks nothing. A team that has entered nothing locks nothing. A rename asks for every lock again, which refreshes the label (`UpdateCompetition`). While locked the ticket's holder cannot change (Admission refuses assign, unassign, claim and claim links and names the tournament); a cancellation, refund, quantity reduction or crew release is never refused.
- **A lost ticket takes the member out** (D-CMP-39, amending D-CMP-05's "removes nobody"). On `AdmissionUnlocked` with reason `revoked` or `refused` for one of its locks, `RemoveLostTicketHolder` first asks `TicketHolding` again: a person who holds another valid ticket for the event stays, and that ticket is locked under the same entry (an answer naming the admission that just stopped holding is logged and left, never asked for again). Otherwise the member leaves: **the only player** of the entry (a solo entry, or the last member of a team) — the entry is withdrawn with `WithdrawalReason::TicketLost` and its open matches forfeited once a result stands, like every withdrawal; **in a team** only the member is taken off the roster — the person leaves the team, so every entry of that team at the event loses them; captaincy rotates; the entry becomes `incomplete`, keeps its slot, and the organizer's fill-up or decline at signup close applies (D-CMP-17). In a `Running` competition the roster changes the same way and the entry's state is left alone (`SyncEntrantCompleteness`). `competition.entry-withdrawn-by-system` goes to the person and, in a team, to its captain, once per entry they left. The row in `competition_entry_tickets` is the idempotency key: a redelivered unlock finds none and does nothing. A brand with `competition` off keeps its entries as they are (the listener is gated). Counted in `competition_ticket_losses_total{brand,outcome}` (`relocked`, `member_removed`, `entry_withdrawn`).
- **Entries made before the lock** have none: `competition:lock-entry-tickets` (docs/operations.md) locks every live entry's players after the deploy and after an enable, counts the players without a valid ticket and never removes them (`LockEntrantTickets`).
- **"Dieses Ticket mir zuweisen"** (D-CMP-49). A booking's tickets have no holder until somebody is named on them, so a buyer who never said "this one is mine" holds nothing. Where the viewer holds no valid ticket for the event and bought one that nobody is named on (`AdmissionPresence::unnamedTicketsBoughtBy()`, the presence projection's `buyer_user_id`, ADR-0004), the competition page's entry panel (`CompetitionViewerData::$unnamedTicketId`) and the join form (`unnamedTickets`, one `UnnamedTicketData` per event of the brand that still runs tournaments, the typed code never looked at) offer one click on Admission's own `admission.holder.store` (`AssignHolder`, "this one is mine"); its answer — success, or the `holder` refusal shown beside the button — comes back to the page, and the signup continues there. Nothing is assigned automatically, there is no new Admission write path, and Competition writes nothing for it (`Teams\UnnamedTicketOffer`).
- **One live entry per person per competition** (D-CMP-48). A person can sit on several teams of an event, but not on two teams that both hold a slot (`incomplete`, `registered`, `checked_in`) in the same competition. Refused in every door onto a roster: `EnterCompetition` (the whole roster), `JoinTeamByCode`, `AddTeamMember`, `MoveTeamMember` and `FillIncompleteEntrant`, through `MaintainsTeamRoster::guardNotPlayingElsewhere()`; a withdrawn or disqualified entry is not live. **Since 0.34.0 also in the database**: `competition_entry_tickets` is unique on (competition, person), so of two joins of one person to two teams of one competition in the same instant — both past the read — only one commits; the other's insert (in a savepoint) becomes the same `alreadyPlayingElsewhere()` refusal. An account merge that leaves the survivor on two entries keeps the survivor's row and drops the closed account's (its lock is released with that entry or the competition). `CompetitionEntryException::alreadyPlayingElsewhere()` carries the person and the team for the console, which names the person; a participant is never told which team. The join form names the person's own reason once the code matches a team (D-CMP-60, below).
- **Only live entries bind a roster** (D-CMP-59, #775). An entry counts for every roster check (the roster bound, one-team-per-person, the signup guard of a join, the linked-account rule, retiring interest, the ticket locks) only while its competition is not `finished` or `cancelled`: one shared query, `MaintainsTeamRoster::liveSlotsOf()`, behind `slotHeldCompetitionIds()` and `liveEntrantsOf()`. A team from a finished 1v1 can enter a 2v2 and grow; before this, the old competition's team size and closed signup refused every join.
- **The join form names the reason once the code matches a team** (D-CMP-60, #776; supersedes the single-sentence rule of design §5.2). An unknown code answers "Diesen Code gibt es nicht. Prüfe die Schreibweise." and nothing else; a code that matches a team answers with the cause (`CompetitionEntryException::joinMessage()`): team full with the competition and its team size, already playing for another team in competition X, no ticket in one's own name, signup of competition X closed, already on the team. The linked-account answer is unchanged. The join is throttled per account (`throttle:competition-participant`) and a code has 40 bits, so this is not an oracle in practice.
- **One team size per team at a time** (D-CMP-61, #777). `RegistersEntrants::guardSameTeamSize()` refuses entering a team that holds a live slot (D-CMP-59) in a competition of a different team size, naming that competition (`teamSizeMismatch()`): the roster bound would otherwise cap the team at the smaller contest and the captain would learn it when a teammate could not join. The player page offers "start a new team" beside the refusal. The desk (`AddEntrant`, hence the console and the token API) runs the same code with the desk's sentence, though it always founds a new team and so cannot meet the case today; MCP has no entry tool. The same team size stays allowed.
- **After the close only the organizer adds** (D-CMP-42). `EnterCompetition` refuses outside the window; `JoinTeamByCode` refuses a team that holds a slot in a competition whose signup is no longer open (`signupClosed`); the organizer's `AddTeamMember`, `MoveTeamMember` and `FillIncompleteEntrant` are not bound by the window. A team that holds no slot anywhere is still being gathered and its code works. The console form suggests the event's start as the signup close: `eventStarts` (from `EventSummary`) on the create and edit pages, a hint with a button, and on create a prefill when an event is picked and the close is empty and untouched.
- **The organizer enters a person** (D-CMP-57, #680; `Actions\AddEntrant`, `ManageEntrants`, `POST /admin/competitions/{competition}/entrants`, "Add an entry" on the participants page). The only way into a solo or F1 tournament that is not the person's own signup, and the one rule `AddTeamMember` states for a roster, now for an entry: a shortcut past the window, never past the eligibility. The rules of `EnterCompetition` are the same code (`Concerns\RegistersEntrants` beside `MaintainsTeamRoster`): a ticket in the person's own name (D-CMP-40), one live entry per competition (D-CMP-48), the linked account (§5.6), the ticket lock (D-CMP-37, D-CMP-39), the participant limit, the interested list and the `EntrantRegistered` announcement the board, Agenda and Resources follow. **When:** `Published` (before, inside or after the window) or `SignupClosed`, and only while no stage is drawn (`stages.generated_at`, asked under the competition's row lock); `Draft`, `Running`, `Finished`, `Cancelled` and a drawn bracket refuse. Self-service stays on the window. A full field refuses as self-service does (D-CMP-38, no waiting list; an incomplete team holds a slot). **Shape:** a team of one with the person as captain (D-CMP-13) for a solo tournament, `registered` at once; for a team tournament a new team the person captains, **named by the organizer** (a team name is public, D-CMP-50, so the real name is never used), `incomplete` until its roster fills by "Add a player" or the invite code. A solo entry may leave the name empty and is named after the person's handle; a name another entry of the competition already uses (trimmed, case-insensitive) is a field error on `name` with a free variant ("Griffins-2"): **team names are unique within a competition, not within the event** (#798, D-CMP-74; `Teams\TeamNames`, checked where a team enters and where it is renamed, the index `(brand_id, event_id, name)` is gone). **A drawn Swiss first stage with late entry switched on also takes the entry while the competition is `SignupClosed`** (#797, D-CMP-73), from the next unpaired round, as in a running one. **The person is told** with the existing `competition.entry-confirmed` (topic `competition.entries`, suppressible, like every roster notice), also for an incomplete team, with a `detail` that says so. The entry is audited as `competition.entry-created`. A refusal writes, sends and audits nothing. Out of scope: issuing tickets, the token API and MCP.
- **A later stage is edited until it has started** (proposed D-CMP-58, #681; `Actions\UpdateStage`, `ManageCompetitions`, `PUT /admin/competition-stages/{stage}`, "Edit stage" on a row of the stages panel). Name, format, entry source, how many advance and the format's settings, under the refusals of `AddStage` (`StageData`, the Grand Prix ruleset, a stage before to read from). **Started** is `Stage::hasStarted()`: drawn (`generated_at`), closed (`closed_at`), or holding a match, a score entry (verified or not), a standing or a call to play; checked under the competition's row lock and on the stage read again `FOR UPDATE`, the lock every draw takes, so a draw that lands first wins. The **first stage** is refused here (it is the competition form's, "First stage"); so is a competition that is over. **Who advances:** the number is asked on the edited stage but written onto the stage before (`AddStage`), and applied when the edited stage is drawn (`PreviousStageField`), not when the stage before finishes, so it may change behind a stage that is drawn or finished; moving the stage to `signup` clears that number (as `RemoveStage` does, #679). Where a Grand Prix's own ruleset fixes what it hands on (D-CMP-55) the number is recomputed down the chain of later stages; leaving that ruleset while a later stage reads from it is refused (`format`). **The plan** follows a changed format as it does for the first stage (`UpdateCompetition`): an unedited plan takes the new format's durations (`EnsureStagePlan::isUnedited()`/`resetToDefaults()`), an edited one stays. The board is pinged and the projected end re-announced after commit, and `competition.stage-updated` is audited with the competition, the name and the format. The panel offers the control on a later stage with `started = false` only, prefilled from the row (the advance count from the row above), one stage at a time, with the fields shared with "Add another stage" (`StageFormFields`). Out of scope: the token API and MCP have no stage update (`PUT competition-stages/{id}/plan` is the schedule plan, a different thing).
- **Mails** (D-CMP-43), sent after the commit where the brand runs `competition`, on `competition.entries` — except the system's withdrawal, which D-CMP-43 calls transactional and which rides its own topic `competition.ticket-lost` (in-app and mail, **not suppressible**, so no preference silences it; no push, since a non-suppressible topic takes no opt-in): `competition.entry-confirmed` when an entry stands at once (a solo player, or every member of a team that entered with a full roster); `competition.roster-filled` when a short roster fills (a join with the code, a person added at the desk; the organizer's fill-up sends its own notice to the people it picked and not this one); `competition.signup-closing-team` and `competition.signup-closing-interest`, one reminder per competition at most 24 hours before `signup_closes_at` (`RemindSignupClosing`, a pass of `competition:signup-tick`, stamped in `competitions.signup_reminder_sent_at` under the competition's lock: the captains of incomplete teams and the interested who play for no team of the competition; the close is worded on the event's wall clock with its zone); `competition.entry-withdrawn-by-system` (transactional: `urgent`, on `competition.ticket-lost`) when a lost ticket takes a player out (D-CMP-39, above), to the player and, in a team, the captain, with a subject that fits both ("A change to your tournament entry") and the sentence in `detail`.
- **The demand overview** (D-CMP-45): `GET /admin/events/{event}/competition-demand` (`admin.events.competition-demand`, linked from the competition list once an event is picked), behind `competition.view-competitions`: per competition the complete and incomplete entries, the players, the interested, the limit used and the signup close; the totals count a person once across competitions. `GET /admin/competitions/{competition}/entrants/export` is the CSV of one competition (German Excel dialect): team, entry state, role, name, username, ticket reference, captain first; the export is recorded in the audit trail (`competition.entrants.exported`, `ExportCompetitionEntrants`) before the stream starts. **The seat is not in the file**: it lives in Resources and Competition has no read model of it, so it would need a new contract. The ticket reference is the one `AdmissionIssued` and `AdmissionOwnershipAnnounced` carry, kept in `competition_admission_presence.ticket_reference`.
- **Joining by QR code** (D-CMP-47): the captain's team on "Meine Turniere" shows the join link `/my/tournaments/join?code=` on the brand's host (`Teams\JoinLink`) and its QR code as server-rendered SVG (`Teams\JoinLinkQr`, `bacon/bacon-qr-code`, the library Admission and Commerce already use); a member gets neither, like the code.

The page-builder blocks (D-CMP-46) are specified under "Page-builder blocks" in Surfaces.

## Console dashboard

Two kinds of line in the console start page's "needs attention" list (step-4 addendum §7, `Dashboard\CompetitionAttention`), behind `competition.record-results`, for brands with Competition on and tournaments in `signup_closed` or `running`: **open disputes** per tournament (`competition.disputes.{competition}`, `OpenDisputesQuery`; the count of matches with an open dispute and the oldest dispute; always a warning, a disputed match holds its bracket) and **unconfirmed scores** per leaderboard stage (`competition.scores.{stage}`, `UnverifiedScoresQuery`; entries neither verified nor rejected and the oldest submission; a warning after 30 minutes). Both link to the tournament desk on the stage in question (a dispute's: the stage of the oldest open dispute), and the scores line is labelled "Unconfirmed scores: :competition, :stage", one line per stage. One grouped query each across the selected brands, on two partial indexes (`competition_matches_open_disputes_index`, `competition_score_entries_unverified_index`).

Console search (#677, ADR-0099, D-SRC-09): `Search\CompetitionSearchSource` (name and slug, through `CompetitionsAdminQuery`, `view-competitions`; shows the event, discipline and state, honours a picked event, links to the editor, which opens on that same Query) and `Search\DisciplineSearchSource` (name and slug, through `DisciplinesAdminQuery`, `manage-disciplines`); registered in `registerSearchSources()`.

## Observability

ADR-0059, design §13. `src/Metrics/CompetitionMetrics.php` declares, among
others, these, all labelled with the brand slug:

- `competition_entrants_total{brand,state}` and
  `competition_matches_total{brand,state}` — counters of transitions,
  recorded by `Listeners\Metrics\RecordCompetitionMetrics` on this module's
  own events. `scheduled` counts every `MatchScheduled`; `finished` counts
  each match once.
- `competition_ticket_losses_total{brand,outcome}` (0.34.0, D-CMP-39) —
  players whose locked ticket stopped holding: `relocked` onto another valid
  ticket, `member_removed` from a team, `entry_withdrawn`; recorded by
  `Listeners\RemoveLostTicketHolders`.
- `competition_disputes_open{brand}` and
  `competition_score_entries_unverified{brand}` — gauges answered at scrape
  time by `CompetitionGauges`, with a zero row for every brand.

They are the *Tournaments* row of the Platform dashboard.
`KonventixCompetitionDisputeWaiting` fires when a brand has had an open
dispute in a running competition for 30 minutes — the desk is told about a
dispute by nothing else (design §8.4). Runbook:
`docs/operations.md#konventixcompetitiondisputewaiting`.

## Personal data

`src/Gdpr/CompetitionGdprHandler.php` exports team memberships, interest rows
and their notes, linked providers, the result reports, score entries,
match-history rows and calls to play (`play_calls`: stage, round, when — board
design §9.4) a person wrote or issued. Since 0.34.0 it exports the entry tickets too (which admission each live entry of theirs stands on); like a membership, the row keeps its ULIDs on erasure and goes with the entry. On erasure it **tombstones** the profile
(#336: `anonymized_at` set, `display_name` → `'—'`, `username` → `null` —
never a delete, since a deleted row let the `registration:announce-standing`
and `admission:announce-ownership` backfills recreate it later), deletes the
interest rows and the linked providers, and nulls the person's ULID on every
row that must survive as the competition's history: score entries, reports,
history, door presence, eligibility and `competition_play_calls.issued_by`
(the call to play stays, the person who issued it does not). Free text on a
surviving row keeps its words (design §14).

The **cached board** (board design §9.4) is not a database row but holds a
person's display name in its lens and in team or opponent names, so it is
never stored beyond its five-minute TTL and is forgotten outright on erasure:
`Gdpr\ForgetPerson::forever()` looks up every event the person holds a
roster place in and calls `BoardCache::forget()` for each, clearing all three
box sizes. The per-event gauge snapshot (`BoardCache::gaugeKey()`) holds only
a competition's slug and slack minutes and a stalled-block count — no person
— so it needs no erasure.

Two paths tombstone a profile — this handler, and `Listeners\ForgetAnonymizedParticipant`
on Identity's `UserAnonymized` — both through the shared
`Gdpr\ForgetPerson::forever()` so they cannot drift apart, and
`ParticipantProfile::isErased()` is what every writer of a `user_id` or
`holder_user_id` in this module checks before writing it again (design §6,
§14; #336).

**Handles, never real names, on a page a participant reads** (0.34.0,
D-CMP-50, #598, ADR-0065). The competition page, the team page and "Meine
Turniere" print another person as `@username` and nothing else: the roster of
an entered team (`EnteredTeamData::$members`, `TeamPageData::$members`), the
"looking for a team" list (`InterestedPersonData`) and a teammate on
`/my/tournaments` carry `username` and `profileUrl` — no display name, no
e-mail and no account ULID in the props, because a name in the JSON of a
public page is the name on the page (ADR-0065 point 4). `Support\ParticipantHandles`
reads them from `ParticipantProfile.username`, this module's own read model.
`profileUrl` is `/u/{username}`, set only while Community is active for the
brand and only for a profile the viewer may open (`OpenableProfiles`: `/u/…`
answers 404 for every denial, so a link the viewer cannot follow is not
printed); otherwise the handle is printed plain. The competition page's public
part is built once for a guest and shared (`BrandCache`, 15 s), so its links
are the guest's and a signed-in viewer's are worked out again from the handles
the part carries (`TournamentPages::competitionPageProps()`); the team page and
"Meine Turniere" are built for their own viewer. A person with no handle —
never projected, or tombstoned (#336 clears `username`) — is a `RosterMemberData`
with a null `username`, printed as "Player", never as the display name. The
two refusals a participant reads that name teammates follow the same rule: the
linked-account refusal (§5.6, `AnswersTheParticipant`) and the self-service
check-in's "not admitted yet" sentence (`CompetitionEntryException::rosterNotAtTheDoor()`
keeps the display names for its English desk message and takes the handles for
`participantMessage()`). **The console is unchanged**: the entrants panel, the
check-in desk, the demand overview, the person search, the board lens and the
desk's own refusals keep real names — an organizer needs them to run the
event. Team names are typed by the players and stay as they are.

## Open questions

- ~~Should LanBrackets be absorbed into this module later?~~ **Settled by
  ADR-0019: absorbed.** No webhook contract needed; bracket logic is
  module-internal now.
- ~~Result authority: is a handler-reported score recorded directly, or does it
  always wait for confirmation at the tournament desk? This decides whether
  `MatchResultReported` writes result state or only proposes it.~~ **Decision
  log Round 6 (D-CMP-11):** handler results record directly and advance the
  bracket; the desk holds a correction capability rather than gating every
  result. **Amended 0.21.0 (D-CHT-13):** "directly" became "per the
  competition's mode" (`GameServerResultMode`).
- ~~Is there a protest or dispute workflow, and does a corrected result emit
  `MatchFinished` a second time or a distinct correction event? GameOps must
  not tear a server down twice.~~ **Decision log Round 6 (D-CMP-12):** a
  distinct `MatchResultCorrected` event; `MatchFinished` fires exactly once
  per match, so GameOps' "no double teardown" concern is satisfied by
  construction.
- ~~Are solo entrants a team of size one, or a second entrant shape? One model
  is simpler; two avoid awkward single-member rosters in the UI.~~ **Decision
  log Round 6 (D-CMP-13):** a team of size one; the roster UI hides itself for
  size-1 teams.
- ~~Do teams persist across events of the same brand? Cross-event identity is
  Community territory (post-release), so Competition should not become the
  long-lived team registry by accident.~~ **Decision log Round 7 (D-CMP-14):**
  teams are per event; cross-event identity stays Community territory, and
  `predecessor_event_id` enables a later roster-import UX.
- ~~Does entering a competition require a confirmed Admission, or only a
  Registration? The strict answer blocks signups until check-in-capable
  admissions exist, which may be too late for a schedule built in advance.~~
  **Decision log Round 6 (D-CMP-05):** confirmed Registration suffices to
  enter; admission possession is verified at check-in / match start, not at
  signup. **Amended 2026-09-23 (#330, design §5.1 addendum):** a
  non-revoked admission held in one's own name opens the gate as well, read
  from the presence read model; being scanned at the door is still not asked
  at signup, and losing either leg later removes nobody from a roster.
  **Amended again, Round 11 (D-CMP-40, 0.34.0):** the registration leg is
  gone: only a non-revoked admission in one's own name (crew included) opens
  the gate. **Amended a third time, Round 11 (D-CMP-39, ADR-0085, 0.34.0):**
  "losing either later removes nobody" no longer holds — a live entry locks
  its players' tickets, and a lost ticket takes the member out (a solo entry
  is withdrawn with `ticket_lost`, in a team only the member leaves and the
  team keeps its slot), unless the person holds another valid ticket.
- ~~How are ranking and points systems configured per brand without
  reintroducing free-form settings blobs (ADR-0009)?~~ **Decision log Round 7
  (D-BATCH-7):** typed per-discipline config Data objects (ADR-0009) — no
  free-form settings blobs.
- ~~Does a handler-reported or participant-reported score need desk
  confirmation, and what happens when the sides disagree?~~ **D-CMP-19
  (2026-09-18):** two agreeing reports record the result; a differing one
  is a dispute the desk resolves with a mandatory note; score entries need
  organizer verification; corrections cascade and void downstream results.
- ~~Which catalogue fields does Competition project from GameOps?~~
  **ADR-0062:** name, icon, engine, modes — a picker. Contest defaults are
  the discipline's own.
- ~~Swiss: greedy or blossom?~~ **D-CMP-24:** Swiss stays available with
  the greedy pairing; blossom is a later decision, still pinned by its test.
- **Open:** multi-stage advancement in the UI (`PreviousStageSeedSource`,
  cross-group ranking of runners-up) — modelled (D-CMP-16), not built. Before
  it is: when a stage counts as complete, how a tie at the advancement cut is
  broken, and seeds per stage rather than per entrant (design §14).
- **Done (0.39.0, ADR-0097):** free-for-all heats as matches with N slots, as the
  Grand Prix stage format (generator, points-table calculator, advancing with
  fill-ups). A tie at the advancement cut is decided by the organizers there.
