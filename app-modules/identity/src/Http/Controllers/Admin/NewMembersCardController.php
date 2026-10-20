<?php

declare(strict_types=1);

namespace Konventix\Identity\Http\Controllers\Admin;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Konventix\Identity\Queries\NewMembersQuery;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Dashboard\CountsPerBucket;
use Konventix\Platform\Dashboard\DashboardCache;
use Konventix\Platform\Dashboard\DashboardPeriod;
use Konventix\Platform\Dashboard\DashboardSelection;
use Konventix\Platform\Data\DashboardCountsCardData;
use Konventix\Platform\Operators\ConsoleScope;
use Konventix\Platform\Operators\ConsoleSelectionClass;
use Konventix\Platform\Operators\SelectionClass;

/**
 * `GET /admin/dashboard/identity/new-members` (step-5 §6): new brand members
 * per bucket (first visit, ADR-0016) and the members in all, per brand of
 * the selection. Cached per brand for five minutes.
 */
#[ConsoleSelectionClass(SelectionClass::BrandBound)]
final class NewMembersCardController
{
    public function __invoke(Request $request, ActionDispatcher $dispatcher, DashboardSelection $selection, DashboardCache $cache, ConsoleScope $scope): JsonResponse
    {
        $brandIds = $selection->brandIds();
        $members = $dispatcher->query(NewMembersQuery::class, $brandIds);
        $period = DashboardPeriod::fromRequest($request, $selection->timezone());

        $perBrand = $cache->remember(
            'identity',
            'new-members',
            $brandIds,
            $period,
            fn (string $brandId): array => [
                'joined' => CountsPerBucket::of((clone $members)->where('brand_id', $brandId), 'first_seen_at', $period),
                'members' => (clone $members)->where('brand_id', $brandId)->count(),
            ],
        );

        return response()->json(DashboardCountsCardData::of(
            $period,
            array_map(fn (array $figures): array => $figures['joined'], $perBrand),
            $scope->brandNames(),
            array_map(fn (array $figures): int => $figures['members'], $perBrand),
        ));
    }
}
