<?php

declare(strict_types=1);

namespace Konventix\Platform\Listeners;

use Illuminate\Database\Eloquent\Builder;
use Konventix\Identity\Events\AccountsMerged;
use Konventix\Platform\Accounts\AccountMergeReport;
use Konventix\Platform\Accounts\AfterMergeCommit;
use Konventix\Platform\Hub\ActiveEventContext;
use Konventix\Platform\Interactions\Counters;
use Konventix\Platform\Models\AdminFavorite;
use Konventix\Platform\Models\HubAccess;
use Konventix\Platform\Models\InteractionComment;
use Konventix\Platform\Models\InteractionReaction;
use Konventix\Platform\Models\InteractionReport;
use Konventix\Platform\Models\UserThemeChoice;

/**
 * #285 (spec B8): what Platform holds about a person follows an account
 * merge — authored comments, likes and reports (ADR-0076), hub access,
 * theme choices (ADR-0074) and console favourites. Moderator and resolver
 * columns stay. Ungated, inside the merge transaction.
 *
 * Unique per-person rows keep the survivor's and drop the closed
 * account's: a like or a report on the same target
 * (`interaction_*_target_unique`), hub access per event, a theme choice
 * per brand, a favourite per url. A dropped like or report changes its
 * target's counters, which are recounted the way the GDPR part does. A
 * moved favourite goes after the survivor's own. Both accounts' hub
 * caches are forgotten after the commit (not in a preview).
 */
final class MovePlatformDataOnAccountsMerged
{
    private const string MODULE = 'platform';

    private const string KEPT = "Kept the surviving account's entry; the closed account's duplicate was removed.";

    public function handle(AccountsMerged $event): void
    {
        $report = app(AccountMergeReport::class);
        $from = $event->mergedUserId;
        $to = $event->survivingUserId;

        $report->record(self::MODULE, 'Comments', InteractionComment::withoutBrandScope()->where('author_user_id', $from)->update(['author_user_id' => $to]));

        $this->moveTargeted(InteractionReaction::class, 'user_id', 'Likes', 'Like on the same item', $from, $to, $report);
        $this->moveTargeted(InteractionReport::class, 'reporter_user_id', 'Reports filed', 'Report on the same item', $from, $to, $report);

        $brands = HubAccess::withoutBrandScope()->whereIn('user_id', [$from, $to])->distinct()->pluck('brand_id')->all();

        $this->moveUnique(HubAccess::withoutBrandScope(), 'event_id', 'Hub access', 'Hub access to the same event', $from, $to, $report);
        $this->moveUnique(UserThemeChoice::withoutBrandScope(), 'brand_id', 'Theme choices', 'Theme choice on the same brand', $from, $to, $report);
        $this->moveFavourites($from, $to, $report);

        if (! $report->isDryRun()) {
            // After the commit: a forget inside the transaction lets a
            // concurrent request re-cache the pre-merge rows before they move.
            AfterMergeCommit::run(static function () use ($brands, $from, $to): void {
                foreach ($brands as $brandId) {
                    ActiveEventContext::forget($brandId, $from);
                    ActiveEventContext::forget($brandId, $to);
                }
            });
        }
    }

    /**
     * @param  class-string<InteractionReaction|InteractionReport>  $model
     */
    private function moveTargeted(string $model, string $column, string $label, string $conflict, string $from, string $to, AccountMergeReport $report): void
    {
        $target = ['module', 'subject_type', 'subject_id'];

        $doubles = $model::withoutBrandScope()
            ->where($column, $from)
            ->whereExists(fn ($query) => $query
                ->selectRaw('1')
                ->from((new $model)->getTable().' as kept')
                ->where('kept.'.$column, $to)
                ->whereColumn('kept.module', (new $model)->getTable().'.module')
                ->whereColumn('kept.subject_type', (new $model)->getTable().'.subject_type')
                ->whereColumn('kept.subject_id', (new $model)->getTable().'.subject_id'))
            ->get([...$target, 'brand_id', 'id']);

        if ($doubles->isNotEmpty()) {
            $model::withoutBrandScope()->whereKey($doubles->pluck('id'))->delete();

            $counters = app(Counters::class);

            foreach ($doubles as $row) {
                $report->conflict(self::MODULE, $conflict, self::KEPT);

                if ($row->module === InteractionComment::PLATFORM_MODULE && $row->subject_type === InteractionComment::COMMENT_TYPE) {
                    $comment = InteractionComment::withoutBrandScope()->whereKey($row->subject_id)->first();

                    if ($comment !== null) {
                        $counters->recountComment($comment);
                    }

                    continue;
                }

                $counters->recountSubject($row->module, $row->subject_type, $row->subject_id, (string) $row->brand_id);
            }
        }

        $report->record(self::MODULE, $label, $model::withoutBrandScope()->where($column, $from)->update([$column => $to]));
    }

    /**
     * @template TModel of HubAccess|UserThemeChoice
     *
     * @param  Builder<TModel>  $query
     */
    private function moveUnique(Builder $query, string $scope, string $label, string $conflict, string $from, string $to, AccountMergeReport $report): void
    {
        $shared = (clone $query)->where('user_id', $to)->pluck($scope)->all();

        $dropped = (clone $query)->where('user_id', $from)->whereIn($scope, $shared)->delete();

        for ($i = 0; $i < $dropped; $i++) {
            $report->conflict(self::MODULE, $conflict, self::KEPT);
        }

        $report->record(self::MODULE, $label, (clone $query)->where('user_id', $from)->update(['user_id' => $to]));
    }

    private function moveFavourites(string $from, string $to, AccountMergeReport $report): void
    {
        $urls = AdminFavorite::query()->where('user_id', $to)->pluck('url')->all();

        $dropped = AdminFavorite::query()->where('user_id', $from)->whereIn('url', $urls)->delete();

        for ($i = 0; $i < $dropped; $i++) {
            $report->conflict(self::MODULE, 'Console favourite for the same page', self::KEPT);
        }

        $next = (int) AdminFavorite::query()->where('user_id', $to)->max('position') + 1;
        $moved = 0;

        foreach (AdminFavorite::query()->where('user_id', $from)->orderBy('position')->orderBy('label')->get() as $favourite) {
            $favourite->forceFill(['user_id' => $to, 'position' => $next++])->save();
            $moved++;
        }

        $report->record(self::MODULE, 'Console favourites', $moved);
    }
}
