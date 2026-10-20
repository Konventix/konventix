<?php

declare(strict_types=1);

namespace Konventix\Community\Http\Controllers\Admin;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Konventix\Community\Dashboard\ActivityPerBucket;
use Konventix\Community\Queries\CommunityActivityQuery;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Dashboard\DashboardCache;
use Konventix\Platform\Dashboard\DashboardPeriod;
use Konventix\Platform\Dashboard\DashboardSelection;
use Konventix\Platform\Data\DashboardCountsCardData;
use Konventix\Platform\Operators\ConsoleScope;
use Konventix\Platform\Operators\ConsoleSelectionClass;
use Konventix\Platform\Operators\SelectionClass;

/**
 * `GET /admin/dashboard/community/activity` (step-5 §6, R72): posts per
 * bucket and the period's active members, per brand of the selection. Cached
 * per brand for five minutes.
 */
#[ConsoleSelectionClass(SelectionClass::BrandBound)]
final class CommunityActivityCardController
{
    public function __invoke(Request $request, ActionDispatcher $dispatcher, DashboardSelection $selection, DashboardCache $cache, ConsoleScope $scope, ActivityPerBucket $activity): JsonResponse
    {
        $brandIds = $selection->brandIds();
        $messages = $dispatcher->query(CommunityActivityQuery::class, $brandIds);
        $actor = Actor::fromPrincipal($request->user() ?? abort(401));
        $period = DashboardPeriod::fromRequest($request, $selection->timezone());

        $perBrand = $cache->remember(
            'community',
            'activity',
            $brandIds,
            $period,
            fn (string $brandId): array => $activity->forBrand($messages, $actor, $brandId, $period),
        );

        return response()->json(DashboardCountsCardData::of(
            $period,
            array_map(fn (array $figures): array => $figures['posts'], $perBrand),
            $scope->brandNames(),
            array_map(fn (array $figures): int => $figures['active'], $perBrand),
        ));
    }
}
