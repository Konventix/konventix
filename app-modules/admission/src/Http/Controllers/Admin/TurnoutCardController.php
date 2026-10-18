<?php

declare(strict_types=1);

namespace Konventix\Admission\Http\Controllers\Admin;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Konventix\Admission\Dashboard\TurnoutPerEvent;
use Konventix\Admission\Data\TurnoutCardData;
use Konventix\Admission\Queries\TurnoutQuery;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Dashboard\DashboardCache;
use Konventix\Platform\Dashboard\DashboardPeriod;
use Konventix\Platform\Dashboard\DashboardSelection;
use Konventix\Platform\Operators\ConsoleScope;
use Konventix\Platform\Operators\ConsoleSelectionClass;
use Konventix\Platform\Operators\SelectionClass;

/**
 * The turnout dashboard card's figures (#515, step-2 addendum §4): per
 * event of the selected brands that ended in the period, guests who came
 * against guest tickets, cached five minutes per brand.
 *
 * The Query is dispatched before the period is read or the cache is asked,
 * so a person without `admission.view-admissions` gets 403 even when
 * another reader has warmed the cache. Every dependency is method-injected
 * (Octane).
 */
#[ConsoleSelectionClass(SelectionClass::BrandBound)]
final class TurnoutCardController
{
    public function __invoke(
        Request $request,
        ActionDispatcher $dispatcher,
        DashboardSelection $selection,
        DashboardCache $cache,
        TurnoutPerEvent $turnout,
        ConsoleScope $scope,
    ): JsonResponse {
        $brandIds = $selection->brandIds();
        $admissions = $dispatcher->query(TurnoutQuery::class, $brandIds);
        $period = DashboardPeriod::fromRequest($request, $selection->timezone());

        $perBrand = $cache->remember(
            'admission',
            'turnout',
            $brandIds,
            $period,
            fn (string $brandId): array => $turnout->forBrand($admissions, $brandId, $period),
        );

        return response()->json(TurnoutCardData::of($perBrand, $scope->brandNames()));
    }
}
