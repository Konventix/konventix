<?php

declare(strict_types=1);

namespace Konventix\Competition\Actions;

use BackedEnum;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Konventix\Competition\Actions\Concerns\ChecksConsoleBrand;
use Konventix\Competition\Actions\Concerns\GuardsCompetitionLifecycle;
use Konventix\Competition\Board\Events\BoardInputChanged;
use Konventix\Competition\Enums\Permission;
use Konventix\Competition\Models\Competition;
use Konventix\Competition\Models\Stage;
use Konventix\Competition\Models\Standing;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;

/**
 * The organizers rule on drivers a Grand Prix table cannot separate
 * (D-CMP-55, ADR-0097): points, wins, count-back and the last race are level,
 * and the next stage's field is cut right through them.
 *
 * The ruling is the order of the tied drivers, best first. It is written into
 * the stage's `tie_order`, which the calculator reads as its last tiebreaker,
 * and the stage is recomputed: the tie is gone because the table now says who
 * is ahead, not because anything was drawn behind it. Only drivers that really
 * stand level in the table can be ruled on; a ruling for anybody else is a
 * stale screen and is refused rather than silently reordering a decided table.
 * A later ruling on the same drivers replaces the earlier one.
 *
 * `ManageSchedule`, like the draw it unlocks.
 */
final class DecideStageTie implements AuthorizesRows, AuthorizingAction
{
    use ChecksConsoleBrand;
    use GuardsCompetitionLifecycle;

    public function __construct(
        private readonly CalculateStandings $standings,
    ) {}

    public static function capability(): BackedEnum
    {
        return Permission::ManageSchedule;
    }

    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        return $this->mayActOnRows($actor, $arguments);
    }

    /**
     * @param  list<string>  $orderedEntrantIds  the tied drivers, best first
     */
    public function handle(Stage $stage, array $orderedEntrantIds): Stage
    {
        return DB::transaction(function () use ($stage, $orderedEntrantIds): Stage {
            $this->guardStillBeingPlayed($stage->competition_id);

            /** @var Stage $locked */
            $locked = Stage::withoutBrandScope()->whereKey($stage->id)->lockForUpdate()->firstOrFail();

            if (! $locked->isGrandPrix()) {
                throw ValidationException::withMessages(['order' => __('Only a Grand Prix stage has ties to rule on.')]);
            }

            $ordered = array_values(array_unique($orderedEntrantIds));

            $placements = Standing::withoutBrandScope()
                ->where('brand_id', $locked->brand_id)
                ->where('stage_id', $locked->id)
                ->whereIn('entrant_id', $ordered)
                ->pluck('placement', 'entrant_id');

            // Level, and every driver level with them is named: a ruling on part
            // of a tie would leave the rest tied with the ruled ones.
            $level = $ordered !== [] && $placements->count() === count($ordered) && $placements->unique()->count() === 1
                && Standing::withoutBrandScope()
                    ->where('brand_id', $locked->brand_id)
                    ->where('stage_id', $locked->id)
                    ->where('placement', $placements->first())
                    ->count() === count($ordered);

            if (! $level) {
                throw ValidationException::withMessages(['order' => __('These drivers are not tied. Reload the table.')]);
            }

            $settings = $locked->settings ?? [];
            $earlier = array_values(array_filter(
                array_map(strval(...), (array) ($settings['tie_order'] ?? [])),
                static fn (string $id): bool => ! in_array($id, $ordered, true),
            ));

            $locked->forceFill(['settings' => array_merge($settings, ['tie_order' => [...$earlier, ...$ordered]])])->save();

            $this->standings->handle($locked);

            $competition = Competition::withoutBrandScope()->findOrFail($locked->competition_id);

            DB::afterCommit(static function () use ($competition): void {
                event(new BoardInputChanged($competition->brand_id, $competition->event_id));
            });

            return $locked->refresh();
        });
    }
}
