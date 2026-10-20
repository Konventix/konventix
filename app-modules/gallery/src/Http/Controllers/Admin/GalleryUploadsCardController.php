<?php

declare(strict_types=1);

namespace Konventix\Gallery\Http\Controllers\Admin;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Konventix\Gallery\Queries\GalleryImagesQuery;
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
 * `GET /admin/dashboard/gallery/uploads` (step-5 §6): images uploaded per
 * bucket, per brand of the selection. Cached per brand for five minutes. The
 * selection is the console scope's reach, which is empty for a person whose
 * scope is not resolved, so the card fails closed.
 */
#[ConsoleSelectionClass(SelectionClass::BrandBound)]
final class GalleryUploadsCardController
{
    public function __invoke(Request $request, ActionDispatcher $dispatcher, DashboardSelection $selection, DashboardCache $cache, ConsoleScope $scope): JsonResponse
    {
        $brandIds = $selection->brandIds();
        $images = $dispatcher->query(GalleryImagesQuery::class, $brandIds);
        $period = DashboardPeriod::fromRequest($request, $selection->timezone());

        $perBrand = $cache->remember(
            'gallery',
            'uploads',
            $brandIds,
            $period,
            fn (string $brandId): array => CountsPerBucket::of((clone $images)->where('brand_id', $brandId), 'created_at', $period),
        );

        return response()->json(DashboardCountsCardData::of($period, $perBrand, $scope->brandNames()));
    }
}
