# ADR-0097: Races with n drivers: the Grand Prix stage format

**Status:** accepted (2026-11-04, operator; decision log Round 23,
D-CMP-52 … D-CMP-56; GitLab #652, #646). Supplements ADR-0019 (FormatRegistry)
and the format part of the Competition design (section 7). Builds on D-CMP-16
(Leaderboard), ADR-0004 and ADR-0015.

## Context

Competition knew two kinds of stage. Five formats play matches between two
sides and are drawn by a pure generator registered in `FormatRegistry`. The
Leaderboard has no matches at all, only scored entries. A racing or party game
(Mario Kart, go-karting, F1) is neither: several drivers race in one heat,
the order of arrival earns points from a table, and the field shrinks from
stage to stage.

#646 built the Mario Kart championship in the showcase as a Leaderboard with
four heats. That has no lobbies, no finishing order and no points table; every
driver reports their own sum. It also showed a flaw that any "cut the field at
k" rule has: with the field cut at 12, the 12th and 13th driver were level, and
the ranking separated them by their entrant ID, which nobody had chosen.

The data model already fits. A match has a list of participants with a slot
position and a score (`competition_match_slots`), not a fixed home and away
side. What was missing is the drawing of lobbies, the scoring of an order, and
the advancing.

## Decision

1. **A new stage format `grand_prix` (D-CMP-52).** A race is a match with n
   slots (n from 2 to 16). Its `round` is the race number and its `position`
   the lobby. The table sums the points of all races. It is registered in
   `FormatRegistry` (`GrandPrixGenerator`) and in `StandingsCalculatorRegistry`
   (`GrandPrixStandingsCalculator`), has no progression graph, and is decided
   by its table like a league. A field that does not divide evenly gets
   `ceil(F / n)` lobbies of at most n drivers whose sizes differ by at most one.

2. **The result unit is chosen per stage (D-CMP-53).** *Placement per race*:
   the finishing order is reported, the slot score is the place, the points
   come from the stage's points table. *Points per Grand Prix*: the point sum
   of a cup is reported per driver, as on the Mario Kart result screen, the slot
   score is the points. The points table is a list by place; templates exist for
   Mario Kart 8, Formula 1 and linear (n … 1), or it is free. A place beyond the
   table scores 0. An empty score is a driver who did not start or finish:
   last place, 0 points. **DNS and DNF are one status** (changed from the
   proposal of two): the report carries a score per slot and nothing else, and a
   second status would have needed a second column in reports, history and
   desk without changing any point.

3. **The lobby composition is chosen per stage (D-CMP-54).** *Fixed groups*:
   drawn once, by snake over the seeding or at random, and all races of the stage
   are planned at the draw. *Reshuffled for every race*: random, or by the
   current standings (equally strong drivers race together; race one is
   seeded). The generator plans only the first race; `DrawNextRace` draws race
   r+1 inside the settle of race r, as `PairNextSwissRound` does for Swiss.

4. **Advancing: the best k of each lobby plus fill-ups from the best of the
   rest (D-CMP-55).** k (`advance_per_lobby`) and the number of fill-ups
   (`advance_fill`) are settings of the stage. For reshuffled lobbies the overall
   table decides: the best `k × lobbies + fill`. `PreviousStageField` uses
   `GrandPrixAdvancement`, one pure class that the console and the public page
   use for their marks too.

5. **The tiebreakers of the table are fixed and end in a person.** Points, wins,
   count-back of the places, the place in the last race, then the organizers'
   ruling (`tie_order`, written by `DecideStageTie`). There is no sixth rule:
   drivers still level share a placement. If the cut runs through them,
   `GrandPrixAdvancement` reports them as tied and advances none of them, and
   `GenerateBracket` refuses to draw the next stage until the organizers have
   ruled. This is the answer to the finding of #646.

6. **Reporting uses the existing path.** A driver of the lobby or the desk
   reports; every other driver confirms by reporting the same, or the match is
   disputed and the desk decides. The winner of a race is read off the line
   (place one, or the single leader on cup points) and never named, in report,
   desk record, dispute resolution and correction alike. A placement line must be
   a valid order (1, 2, 3 … without gaps or repeats). A driver who retires
   leaves the lobby; a lobby left with one driver is finished, its last driver
   the winner.

7. **Release 0.39.0 (D-CMP-56).** In the same release #646 moves the showcase to
   the format: 24 drivers in six lobbies of four and four cups, the best two of
   each lobby into an intermediate round of 12 drivers in three lobbies, whose
   lobby winners and the best of the rest (one fill-up) make a final of four.

## Consequences

- No migration. Settings live in `competition_stages.settings`, the race result
  in the slot scores and the reports' `scores`, the table in
  `competition_standings` (`group` is the lobby letter of a fixed stage, `wins`
  the race wins, `losses` the races without a win).
- `MatchOutcome` carries the match position, because a lobby is a position.
- The calculators still skip every match that is not head-to-head; the Grand
  Prix calculator is the first that ranks n sides.
- The public competition page shows one stage at a time for every format with
  several stages: the running one (the latest started) by default, the others
  through a switcher (`?stage=<id>`). Added after the first cut, which showed
  only the first stage.
- Reshuffled lobbies are drawn when a race is settled. A correction of an
  earlier race after that does not redraw lobbies that already exist.
- Out of scope: results taken from games or servers (GameOps, TMT2), lap
  times (stay a Leaderboard), team classification.
