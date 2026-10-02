<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Storage;
use Konventix\Event\Models\Event;
use Konventix\Gallery\Models\Gallery;

beforeEach(function (): void {
    Storage::fake('media');
    $this->brand = $this->withBrand();
    $this->activateModule('gallery', $this->brand);
    $this->event = Event::factory()->published()->create(['slug' => 'kon-fest', 'starts_at' => '2026-11-20 10:00:00', 'ends_at' => '2026-11-22 18:00:00', 'timezone' => 'Europe/Berlin']);
    galleryProjectEvent($this->brand, $this->event);
    $this->gallery = Gallery::factory()->published()->forEvent($this->event->getKey())->create(['name' => 'Kon Fest photos', 'slug' => 'kon-fest-photos']);
    galleryReadyImage($this->gallery);
});

it('shows the event\'s visible galleries once the event has ended', function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-11-23 12:00:00', 'UTC'));

    $this->get('/events/kon-fest')->assertOk()->assertInertia(fn ($page) => $page
        ->where('slotsAfter', fn ($slots) => collect($slots)->contains(
            fn (array $slot): bool => $slot['component'] === 'gallery/EventGalleriesSection'
                && collect($slot['props']['galleries'])->pluck('name')->all() === ['Kon Fest photos'],
        )));
});

it('shows nothing while the event is still running', function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-11-21 12:00:00', 'UTC'));

    $this->get('/events/kon-fest')->assertInertia(fn ($page) => $page
        ->where('slotsAfter', fn ($slots) => collect($slots)->every(
            fn (array $slot): bool => $slot['component'] !== 'gallery/EventGalleriesSection' || $slot['props']['galleries'] === [],
        )));
});
