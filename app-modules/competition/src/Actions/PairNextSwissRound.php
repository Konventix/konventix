<?php

declare(strict_types=1);

namespace Konventix\Competition\Actions;

use BackedEnum;
use Illuminate\Support\Facades\DB;
use Konventix\Competition\Actions\Concerns\ChecksConsoleBrand;
use Konventix\Competition\Actions\Concerns\GuardsCompetitionLifecycle;
use Konventix\Competition\Board\AnnounceProjectedEnd;
use Konventix\Competition\Board\Events\BoardInputChanged;
use Konventix\Competition\Brackets\Formats\SwissGenerator;
use Konventix\Competition\Brackets\Plan\BracketPlan;
use Konventix\Competition\Brackets\PlanWriter;
use Konventix\Competition\Enums\Permission;
use Konventix\Competition\Exceptions\StageDrawRefusedException;
use Konventix\Competition\Models\Stage;
use Konventix\Competition\Models\Standing;
use Konventix\Competition\Seeding\SwissRounds;
use Konventix\Competition\Standings\Calculators\SwissStandingsCalculator;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\DryRunSafe;

/**
 * Pairs the next round of a Swiss stage from the current standings.
 *
 * This is the piece a Swiss stage cannot exist without and a bracket does not
 * need: an elimination bracket is drawn once and every later match is implied
 * by the graph, whereas a Swiss round only becomes knowable when the previous
 * one finishes. `GenerateBracket` plans round one; each round after it is this.
 *
 * Refusals, all of them about pairing a round that would be wrong rather
 * than pairing it anyway:
 *
 * - a stage that is not Swiss — the formats that hold a graph must not have
 *   rounds appended to them;
 * - a stage that is not drawn, or has played its last round — there is no
 *   round to pair, and a round that already exists is never paired twice;
 * - an unfinished previous round — pairing on partial standings produces a
 *   draw that the remaining results immediately invalidate.
 *
 * Standings must be current. Rather than trusting that someone recomputed
 * them, this recomputes first: the pairing is only as good as the order it
 * reads, so reading a stale table is the one failure that would be invisible.
 *
 * Called by the desk ("Pair the next round") and by the token API
 * (`POST /competition-stages/{stage}:pair-next-round`, #792). Both refusals
 * above are `StageDrawRefusedException`s, so they answer as a field error and
 * a 409 rather than a 500. A bye goes to the lowest-placed entrant who has not
 * had one and scores a win (D-CMP-65); `CalculateStandings` reads it off the
 * draw.
 */
final class PairNextSwissRound implements AuthorizesRows, AuthorizingAction, DryRunSafe
{
    use ChecksConsoleBrand;
    use GuardsCompetitionLifecycle;

    public function __construct(
        private readonly CalculateStandings $standings,
        private readonly PlanWriter $writer,
        private readonly SwissRounds $rounds,
    ) {}

    public static function capability(): BackedEnum
    {
        return Permission::ManageSchedule;
    }

    /**
     * The console row rule (ADR-0015 step 4, §5.1): every row's brand inside
     * the console scope with Competition on (`ChecksConsoleBrand`); a system
     * actor passes.
     */
    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        return $this->mayActOnRows($actor, $arguments);
    }

    public function handle(Stage $stage): BracketPlan
    {
        if ($stage->format !== 'swiss') {
            throw new StageDrawRefusedException(sprintf(
                'Stage [%s] is a %s stage; only a Swiss stage pairs rounds one at a time.',
                $stage->id,
                $stage->format,
            ));
        }

        return DB::transaction(function () use ($stage): BracketPlan {
            // Locks the competition row, so two desks pressing the button
            // together cannot both see "round done" and both pair round r+1;
            // and a competition that is over is not played on.
            $this->guardStillBeingPlayed($stage->competition_id);
            $competition = $this->lockedCompetition($stage->competition_id);

            $progress = $this->rounds->progress($stage);

            match ($progress->reason) {
                'not_drawn' => throw new StageDrawRefusedException(sprintf(
                    'Stage [%s] has no round one yet; generate the stage before pairing round two.',
                    $stage->id,
                )),
                'round_open' => throw new StageDrawRefusedException(sprintf(
                    'Round %d of stage [%s] has %d unfinished match(es); pairing now would draw on partial standings.',
                    $progress->round,
                    $stage->id,
                    $progress->openMatches,
                )),
                'last_round_played' => throw new StageDrawRefusedException(sprintf(
                    'Stage [%s] has played all %d of its rounds.',
                    $stage->id,
                    $progress->totalRounds,
                )),
                default => null,
            };

            $outcomes = $this->standings->outcomes($stage);

            $this->standings->handle($stage);

            $order = Standing::withoutBrandScope()
                ->where('stage_id', $stage->id)
                ->orderBy('placement')
                ->orderBy('entrant_id')
                ->pluck('entrant_id')
                ->all();

            $byed = [];

            foreach ($outcomes as $outcome) {
                if (! $outcome->isHeadToHead()) {
                    array_push($byed, ...$outcome->entrantIds());
                }
            }

            $plan = new BracketPlan(matches: (new SwissGenerator)->pairNextRound(
                array_values(array_map(strval(...), $order)),
                SwissStandingsCalculator::playedMatchups($outcomes),
                $progress->round + 1,
                $byed,
            )->matches);

            $this->writer->write($stage, $plan);

            // The board shows the new round and re-projects the end, as after the draw.
            DB::afterCommit(static function () use ($competition): void {
                event(new BoardInputChanged($competition->brand_id, $competition->event_id));
                app(AnnounceProjectedEnd::class)->handle($competition);
            });

            return $plan;
        });
    }
}
