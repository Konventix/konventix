<?php

declare(strict_types=1);

namespace Konventix\Competition\Actions;

use Illuminate\Support\Facades\DB;
use Konventix\Competition\Board\AnnounceProjectedEnd;
use Konventix\Competition\Board\Events\BoardInputChanged;
use Konventix\Competition\Brackets\FormatRegistry;
use Konventix\Competition\Brackets\Formats\GrandPrixGenerator;
use Konventix\Competition\Brackets\Plan\BracketPlan;
use Konventix\Competition\Brackets\PlanWriter;
use Konventix\Competition\Enums\EntrantState;
use Konventix\Competition\Enums\MatchState;
use Konventix\Competition\Models\Competition;
use Konventix\Competition\Models\CompetitionMatch;
use Konventix\Competition\Models\Entrant;
use Konventix\Competition\Models\Stage;
use Konventix\Competition\Models\Standing;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\SystemOnly;

/**
 * Draws the next race of a reshuffled Grand Prix stage (D-CMP-54, ADR-0097).
 *
 * A fixed stage plans all its races when it is drawn. A reshuffled one can
 * only plan the first: the lobbies of race r+1 come from a table that does not
 * exist before race r is in — the same reason a Swiss round is paired when the
 * previous one finishes (`PairNextSwissRound`). So this runs inside every
 * settle (`SettlesAMatch`), and again after a retirement
 * (`ForfeitsOpenMatches`), and does nothing unless the stage's last race is
 * completely over and a race is still owed.
 *
 * Idempotent, which is what lets those callers be careless: a second call finds
 * the race already drawn. The standings it reads are recomputed first, because
 * the draw is only as good as the order it reads and a stale table would be
 * the one failure nobody could see. An inner Action (ADR-0015 step 4):
 * `SystemOnly`.
 */
final class DrawNextRace implements AuthorizesRows, AuthorizingAction
{
    use SystemOnly;

    public function __construct(
        private readonly CalculateStandings $standings,
        private readonly FormatRegistry $formats,
        private readonly PlanWriter $writer,
    ) {}

    public function handle(Stage $stage): ?BracketPlan
    {
        if (! $stage->isGrandPrix() || ! $stage->isGenerated() || $stage->grandPrixSettings()->isFixed()) {
            return null;
        }

        return DB::transaction(function () use ($stage): ?BracketPlan {
            $rules = $stage->grandPrixSettings();

            $matches = CompetitionMatch::withoutBrandScope()
                ->where('brand_id', $stage->brand_id)
                ->where('stage_id', $stage->id);

            $last = (int) (clone $matches)->max('round');

            if ($last === 0 || $last >= $rules->races) {
                return null;
            }

            $open = (clone $matches)
                ->where('round', $last)
                ->whereNotIn('state', [MatchState::Finished->value, MatchState::Cancelled->value])
                ->exists();

            if ($open) {
                return null;
            }

            $competition = Competition::withoutBrandScope()->whereKey($stage->competition_id)->first();

            if ($competition === null || $competition->status->isTerminal()) {
                return null;
            }

            $this->standings->handle($stage);

            $active = Entrant::withoutBrandScope()
                ->where('brand_id', $stage->brand_id)
                ->whereIn('id', $stage->drawn_entrant_ids ?? [])
                ->whereIn('state', [EntrantState::Registered->value, EntrantState::CheckedIn->value])
                ->pluck('seed', 'id');

            // Table order, then seed, then id: the order a `standings` draw
            // cuts into lobbies. Drivers without a row yet (none, in practice)
            // trail.
            $ranked = Standing::withoutBrandScope()
                ->where('brand_id', $stage->brand_id)
                ->where('stage_id', $stage->id)
                ->whereIn('entrant_id', $active->keys())
                ->orderBy('placement')
                ->pluck('entrant_id')
                ->map(strval(...))
                ->all();

            $order = array_values(array_unique([...$ranked, ...$active->keys()->map(strval(...))->all()]));

            if (count($order) < 2) {
                return null;
            }

            $generator = $this->formats->get('grand_prix');
            assert($generator instanceof GrandPrixGenerator);

            $race = $last + 1;
            $planned = [];

            foreach ($generator->lobbiesFor($order, $rules, firstRace: false) as $index => $drivers) {
                $planned[] = $generator->match($race, $index + 1, $drivers);
            }

            $plan = new BracketPlan(matches: $planned);
            $this->writer->write($stage, $plan);

            DB::afterCommit(static function () use ($competition): void {
                event(new BoardInputChanged($competition->brand_id, $competition->event_id));
                app(AnnounceProjectedEnd::class)->handle($competition);
            });

            return $plan;
        });
    }
}
