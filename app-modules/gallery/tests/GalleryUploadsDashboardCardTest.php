<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Konventix\Gallery\Http\Controllers\Admin\GalleryUploadsCardController;
use Konventix\Gallery\Models\Gallery;
use Konventix\Gallery\Models\GalleryImage;
use Konventix\Gallery\Queries\GalleryImagesQuery;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Dashboard\DashboardCache;
use Konventix\Platform\Dashboard\DashboardSelection;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Operators\ConsoleScope;
use Spatie\Permission\PermissionRegistrar;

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

it('reads no uploads for a person whose console scope is not resolved', function (): void {
    // The controller runs without the console middleware, so the scope stays
    // unresolved for a signed-in person who holds the capability: the card
    // must answer with nothing, not with every brand's images.
    [$operator, $curator] = dashboardConsoleOperator(['gallery.manage-galleries'], 'admin.dash-gallery.test');
    $brand = Brand::factory()->create(['operator_id' => $operator->getKey()]);
    $gallery = Gallery::factory()->create(['brand_id' => $brand->getKey()]);
    GalleryImage::factory()->create(['gallery_id' => $gallery->getKey(), 'brand_id' => $brand->getKey(), 'created_at' => CarbonImmutable::parse('2026-10-16 10:00:00', 'UTC')]);
    $this->actingAs($curator);
    // The capability is held on the operator's team; the scope stays unresolved.
    app(PermissionRegistrar::class)->setPermissionsTeamId($operator->getKey());

    expect(app(ConsoleScope::class)->isResolved())->toBeFalse();

    $response = app(GalleryUploadsCardController::class)(Request::create('/', 'GET', ['period' => '30d']), app(ActionDispatcher::class), app(DashboardSelection::class), app(DashboardCache::class), app(ConsoleScope::class));

    expect($response->getData(true)['total'])->toBe(0)
        ->and($response->getData(true)['breakdown'])->toBe([]);
});

it('shows a brand user only their brand', function (): void {
    [$operator] = dashboardConsoleOperator([], 'admin.dash-gallery.test');
    $mine = Brand::factory()->create(['operator_id' => $operator->getKey(), 'name' => 'Mine']);
    $sibling = Brand::factory()->create(['operator_id' => $operator->getKey(), 'name' => 'Sibling']);
    $this->activateModule('gallery', $mine);
    $this->activateModule('gallery', $sibling);
    $at = CarbonImmutable::parse('2026-10-16 10:00:00', 'UTC');

    foreach ([[$mine, 1], [$sibling, 3]] as [$brand, $images]) {
        $gallery = Gallery::factory()->create(['brand_id' => $brand->getKey()]);
        GalleryImage::factory()->count($images)->create(['gallery_id' => $gallery->getKey(), 'brand_id' => $brand->getKey(), 'created_at' => $at]);
    }

    $user = brandConsoleUser($mine, ['platform.access-admin', 'gallery.manage-galleries']);

    $response = dashboardCardResponse($user, galleryUploadsCardUrl())->assertOk();

    expect($response->json('total'))->toBe(1)
        ->and(collect($response->json('breakdown'))->pluck('brandId')->all())->toBe([$mine->getKey()]);
});
