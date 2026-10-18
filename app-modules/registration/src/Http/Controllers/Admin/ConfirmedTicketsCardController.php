<?php

declare(strict_types=1);

namespace Konventix\Registration\Http\Controllers\Admin;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Dashboard\DashboardCache;
use Konventix\Platform\Dashboard\DashboardPeriod;
use Konventix\Platform\Dashboard\DashboardSelection;
use Konventix\Platform\Operators\ConsoleScope;
use Konventix\Platform\Operators\ConsoleSelectionClass;
use Konventix\Platform\Operators\SelectionClass;
use Konventix\Registration\Dashboard\ConfirmedTicketsPerBucket;
use Konventix\Registration\Data\ConfirmedTicketsCardData;
use Konventix\Registration\Queries\ConfirmedTicketsQuery;

/**
 * The "Bestätigte Tickets" dashboard card's figures (#514): confirmed units
 * per bucket for the dashboard's selected brands, cached five minutes per
 * brand.
 *
 * The Query is dispatched before the period is read or the cache is asked,
 * so a person without `registration.view-registrations` gets 403 even when
 * another reader has warmed the cache. Every dependency is method-injected
 * (Octane).
 */
#[ConsoleSelectionClass(SelectionClass::BrandBound)]
final class ConfirmedTicketsCardController
{
    public function __invoke(
        Request $request,
        ActionDispatcher $dispatcher,
        DashboardSelection $selection,
        DashboardCache $cache,
        ConfirmedTicketsPerBucket $perBucket,
        ConsoleScope $scope,
    ): JsonResponse {
        $brandIds = $selection->brandIds();
        $confirmed = $dispatcher->query(ConfirmedTicketsQuery::class, $brandIds);
        $period = DashboardPeriod::fromRequest($request, $selection->timezone());

        $perBrand = $cache->remember(
            'registration',
            'confirmed',
            $brandIds,
            $period,
            fn (string $brandId): array => $perBucket->forBrand($confirmed, $brandId, $period),
        );

        return response()->json(ConfirmedTicketsCardData::of($period, $perBrand, $scope->brandNames()));
    }
}
