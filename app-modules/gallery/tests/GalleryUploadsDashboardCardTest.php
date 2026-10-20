<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Log;
use Konventix\Gallery\Models\Gallery;
use Konventix\Gallery\Models\GalleryImage;
use Konventix\Gallery\Queries\GalleryImagesQuery;
use Konventix\Platform\Dashboard\DashboardSelection;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Operators\ConsoleScope;

/**
 * Gallery's uploads card (step-5 §6): images uploaded per bucket, per brand.
 * The clock stands at 2026-10-17 12:00 UTC.
 */
function galleryUploadsCardUrl(): string
{
    return 'http://admin.dash-gallery.test/admin/dashboard/gallery/uploads?period=30d';
}

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-10-17 12:00:00', 'UTC'));
});

it('counts the images uploaded in the period per brand', function (): void {
    [$operator, $curator] = dashboardConsoleOperator(['gallery.manage-galleries'], 'admin.dash-gallery.test');
    $brand = Brand::factory()->create(['operator_id' => $operator->getKey()]);
    $this->activateModule('gallery', $brand);
    $gallery = Gallery::factory()->create(['brand_id' => $brand->getKey()]);
    GalleryImage::factory()->count(2)->create(['gallery_id' => $gallery->getKey(), 'brand_id' => $brand->getKey(), 'created_at' => CarbonImmutable::parse('2026-10-16 10:00:00', 'UTC')]);
    GalleryImage::factory()->create(['gallery_id' => $gallery->getKey(), 'brand_id' => $brand->getKey(), 'created_at' => CarbonImmutable::parse('2026-06-01 10:00:00', 'UTC')]);

    expect(dashboardCardResponse($curator, galleryUploadsCardUrl())->assertOk()->json('total'))->toBe(2);
});

it('refuses the figures without the gallery capability', function (): void {
    Log::spy();
    [$operator, $other] = dashboardConsoleOperator([], 'admin.dash-gallery.test');
    $this->activateModule('gallery', Brand::factory()->create(['operator_id' => $operator->getKey()]));

    dashboardCardResponse($other, galleryUploadsCardUrl())->assertForbidden();
    assertAuthorizationDeniedLogged(GalleryImagesQuery::class);
});

it('reaches no brand for a person whose console scope is not resolved', function (): void {
    // The card passes DashboardSelection's brand ids to GalleryImagesQuery:
    // an unresolved scope selects none, so the card reads nothing (fail closed).
    Brand::factory()->create();

    expect(app(ConsoleScope::class)->isResolved())->toBeFalse()
        ->and(app(DashboardSelection::class)->brandIds())->toBe([]);
});
