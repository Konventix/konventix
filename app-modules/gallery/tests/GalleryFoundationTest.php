<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use Konventix\Event\Events\EventCreated;
use Konventix\Gallery\Enums\GalleryState;
use Konventix\Gallery\Enums\GalleryVisibility;
use Konventix\Gallery\Models\EventSummary;
use Konventix\Gallery\Models\Gallery;
use Konventix\Gallery\Models\GalleryImage;
use Konventix\Platform\Actions\UpdateBrandModules;
use Konventix\Platform\Enums\CommentMode;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\Role;

it('materialises the Gallery Editor role when the module is switched on', function (): void {
    $brand = $this->withBrand();

    app(UpdateBrandModules::class)->handle($brand, ['gallery' => true]);

    $role = Role::query()->where('brand_id', $brand->getKey())->where('default_key', 'gallery.gallery-editor')->firstOrFail();

    expect($role->name)->toBe('Gallery Editor')
        ->and($role->permissions->pluck('name')->sort()->values()->all())->toBe(['gallery.manage-galleries', 'platform.access-admin']);
});

it('creates a draft, public, open gallery scoped to its brand with a unique slug per brand', function (): void {
    $home = $this->withBrand();
    $gallery = Gallery::factory()->create(['slug' => 'summer']);

    expect($gallery->brand_id)->toBe($home->getKey())
        ->and($gallery->state)->toBe(GalleryState::Draft)
        ->and($gallery->visibility)->toBe(GalleryVisibility::Public)
        ->and($gallery->comment_mode)->toBe(CommentMode::Open)
        ->and($gallery->storage_epoch)->toBe(1);

    $this->withBrand(Brand::factory()->create(['operator_id' => $home->operator_id, 'slug' => 'gal-foundation-other']));

    expect(Gallery::factory()->create(['slug' => 'summer'])->slug)->toBe('summer');
});

it('orders capture-timed images before undated ones and manual order before both', function (): void {
    $id = (string) Str::ulid();

    expect(GalleryImage::sortKeyFor(CarbonImmutable::parse('2026-07-18 21:15:03'), $id))->toBe('n20260718211503'.$id)
        ->and(GalleryImage::sortKeyFor(null, $id))->toBe('n99999999999999'.$id)
        ->and(GalleryImage::manualSortKey(7))->toBe('m00000007')
        ->and(strcmp(GalleryImage::manualSortKey(99999), GalleryImage::sortKeyFor(null, $id)))->toBeLessThan(0);
});

it('projects the event read model from Event\'s contract events', function (): void {
    $brand = $this->withBrand();
    $eventId = (string) Str::ulid();

    event(new EventCreated(
        eventId: $eventId,
        brandId: (string) $brand->getKey(),
        slug: 'kon-fest',
        name: 'Kon Fest',
        startsAt: '2026-11-20 10:00:00',
        endsAt: '2026-11-22 18:00:00',
        timezone: 'Europe/Berlin',
        predecessorEventId: null,
    ));

    $summary = EventSummary::query()->where('event_id', $eventId)->firstOrFail();

    expect($summary->name)->toBe('Kon Fest')
        ->and($summary->slug)->toBe('kon-fest')
        ->and($summary->ends_at?->toIso8601String())->toBe('2026-11-22T17:00:00+00:00');
});
