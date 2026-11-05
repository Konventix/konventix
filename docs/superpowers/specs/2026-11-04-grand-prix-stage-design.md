# Grand Prix stage format: design (#652, ADR-0097)

Status: implemented in 0.39.0. Decisions D-CMP-52 … D-CMP-56 (decision log
Round 23); why it is like this is ADR-0097. This note is the map.

## Model

No new table. A race is a `competition_matches` row of the stage: `round` is
the race (or cup) number, `position` the lobby, its `competition_match_slots`
the drivers (slot position 1 … m, m at most n). The slot `score` is the finishing
place (`result_unit = placement`) or the cup's points (`cup_points`); an empty
score is a driver without a result. The stage's `settings`:

| Key | Meaning | Default |
|---|---|---|
| `lobby_size` | drivers per race, 2 … 16 | 4 |
| `races` | races (placement) or cups (cup points) per stage, 1 … 64 | 4 |
| `result_unit` | `placement` or `cup_points` | `placement` |
| `lobby_mode` | `fixed` or `reshuffled` | `fixed` |
| `lobby_draw` | `seeded` (snake), `random`, `standings` (reshuffled only) | `seeded` |
| `points_table` / `points_preset` | points by place | linear n … 1 |
| `advance_per_lobby`, `advance_fill` | k and the fill-ups | 0, 0 |
| `tie_order` | the organizers' ruling on level drivers | empty |

`GrandPrixSettings` types and validates them (`errors()`), `StageFactory::grandPrix()`
builds one in tests.

## Generator

`GrandPrixGenerator` (`FormatRegistry`, key `grand_prix`) cuts the field into
`ceil(F / n)` lobbies: snake, shuffled blocks or blocks by standings. Fixed: all
races planned at the draw. Reshuffled: race one at the draw, `DrawNextRace` plans
race r+1 inside the settle of race r (and after a retirement).

## Result and table

The report, confirm, dispute, desk record, resolve and correct paths are the
head-to-head ones, with three differences kept in `ReadsRaceResults` and
`SettlesAMatch`: a placement line must be a valid order, the winner is read off
the line, and a draw is allowed. `GrandPrixStandingsCalculator` sums the points
and ranks by points, wins, count-back, last race, ruling. Rows land in
`competition_standings` (`group` = lobby letter on a fixed stage).

## Advancing

`GrandPrixAdvancement` (pure) returns who advances, who as a fill-up, and who is
tied across a cut. `PreviousStageField` hands on the decided ones; `GenerateBracket`
refuses to draw while any are tied; `DecideStageTie` (desk) writes `tie_order`.

## Surfaces

Console: stage settings on the competition form and **Add stage**
(`GrandPrixSettingsFields`), desk with lobbies as races, a result dialog with
place or points per driver, the standings with marks and the ruling form
(`GrandPrixStandings`). Public: races with their finishing order
(`GrandPrixRaces`), overall table, table per lobby, marks; the match page takes
place or points per driver. The page of a competition shows the running stage (the latest started) and a switcher (`?stage=<id>`) to the others, for every format.

## Showcase (#646)

"Mario Kart Grand-Prix-Meisterschaft": Vorrunde (24 drivers, 6 lobbies of 4, 4
cups, best 2 per lobby), Zwischenrunde (12, 3 lobbies, 2 cups, best 1 + 1 fill-up),
Finale (4, 2 cups). Live edition: cups 1 to 3 settled everywhere, cup 4 settled in
lobbies B and C, one report waiting in D, a dispute in E, and lobby A's second and
third level in every tiebreaker.
