<?php

declare(strict_types=1);

namespace Konventix\Registration\Http\Controllers\Admin;

use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Dashboard\DashboardCache;
use Konventix\Platform\Dashboard\DashboardPeriod;
use Konventix\Platform\Dashboard\DashboardSelection;
use Konventix\Platform\Operators\ConsoleSelectionClass;
use Konventix\Platform\Operators\SelectionClass;
use Konventix\Registration\Dashboard\SalesCurves;
use Konventix\Registration\Data\SalesCurveCardData;
use Konventix\Registration\Queries\ConfirmedTicketsQuery;

/**
 * The "Verkaufskurve" dashboard card's figures (#514, step-2 addendum §4):
 * for one selected brand, its next event's cumulative confirmed tickets by
 * days before start against the previous event's, cached five minutes.
 * With more than one brand selected the card asks for one.
 *
 * The Query is dispatched first, so a person without
 * `registration.view-registrations` gets 403 even on a warm cache. The
 * curve does not depend on the period; the cache key carries it only
 * because `DashboardCache` keys on it. The cache key carries the day in the
 * brand's zone, so the days-to-start count turns over at midnight, not up to
 * five minutes after it. Every dependency is method-injected
 * (Octane).
 */
#[ConsoleSelectionClass(SelectionClass::BrandBound)]
final class SalesCurveCardController
{
    public function __invoke(
        Request $request,
        ActionDispatcher $dispatcher,
        DashboardSelection $selection,
        DashboardCache $cache,
        SalesCurves $curves,
    ): JsonResponse {
        $brandIds = $selection->brandIds();
        $confirmed = $dispatcher->query(ConfirmedTicketsQuery::class, $brandIds);
        $timezone = $selection->timezone();

        if (count($brandIds) !== 1) {
            return response()->json(SalesCurveCardData::noBrandPicked($timezone));
        }

        $period = DashboardPeriod::fromRequest($request, $timezone);
        $now = CarbonImmutable::now();

        $perBrand = $cache->remember(
            'registration',
            'sales-curve:'.$now->setTimezone($timezone)->toDateString(),
            $brandIds,
            $period,
            fn (string $brandId): array => $curves->forBrand($confirmed, $brandId, $timezone, $now),
        );

        return response()->json(SalesCurveCardData::of($timezone, $perBrand[$brandIds[0]]));
    }
}
