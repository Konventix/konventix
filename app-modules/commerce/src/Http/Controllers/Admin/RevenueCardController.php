<?php

declare(strict_types=1);

namespace Konventix\Commerce\Http\Controllers\Admin;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Konventix\Commerce\Dashboard\RevenuePerBucket;
use Konventix\Commerce\Data\RevenueCardData;
use Konventix\Commerce\Queries\OpenDeferredRevenueQuery;
use Konventix\Commerce\Queries\RefundedRevenueQuery;
use Konventix\Commerce\Queries\RevenueQuery;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Dashboard\DashboardCache;
use Konventix\Platform\Dashboard\DashboardPeriod;
use Konventix\Platform\Dashboard\DashboardSelection;
use Konventix\Platform\Operators\ConsoleScope;
use Konventix\Platform\Operators\ConsoleSelectionClass;
use Konventix\Platform\Operators\SelectionClass;

/**
 * `GET /admin/dashboard/commerce/revenue` (step-5 §6, R71): paid and
 * refunded money per bucket and currency, and today's open deferred money,
 * per brand of the selection (cached five minutes per brand). The three
 * Queries (paid, refunded, open) are dispatched first, so a person without
 * `commerce.view-invoices` gets 403 even when another reader has warmed the
 * cache.
 */
#[ConsoleSelectionClass(SelectionClass::BrandBound)]
final class RevenueCardController
{
    public function __invoke(Request $request, ActionDispatcher $dispatcher, DashboardSelection $selection, DashboardCache $cache, RevenuePerBucket $perBucket, ConsoleScope $scope): JsonResponse
    {
        $brandIds = $selection->brandIds();
        $succeeded = $dispatcher->query(RevenueQuery::class, $brandIds);
        $refunds = $dispatcher->query(RefundedRevenueQuery::class, $brandIds);
        $openDeferred = $dispatcher->query(OpenDeferredRevenueQuery::class, $brandIds);
        $period = DashboardPeriod::fromRequest($request, $selection->timezone());

        $perBrand = $cache->remember('commerce', 'revenue', $brandIds, $period, fn (string $brandId): array => $perBucket->forBrand($succeeded, $refunds, $openDeferred, $brandId, $period));

        return response()->json(RevenueCardData::of($period, $perBrand, $scope->brandNames()));
    }
}
