<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Konventix\Event\Models\Event;
use Konventix\Sponsoring\Models\EventSponsor;
use Konventix\Sponsoring\Models\Sponsor;

function eventLandingSponsorNames(TestResponse $response): array
{
    $slot = collect($response->viewData('page')['props']['slotsAfter'])->firstWhere('component', 'sponsoring/EventSponsorsSection');

    return array_column($slot['props']['sponsors'] ?? [], 'name');
}

it('caches the sponsor wall and follows a rename, a new pick and a removed selection', function (): void {
    Storage::fake('media');
    $brand = $this->withBrand();
    $this->activateModule('sponsoring', $brand);
    $event = Event::factory()->published()->create();
    sponsoringEvent($brand, $event->getKey());
    $sponsors = [];
    foreach (range(1, 2) as $i) {
        $sponsors[$i] = Sponsor::factory()->create(['name' => "S$i", 'logo_media_id' => sponsoringLogo($brand)]);
    }
    EventSponsor::create(['event_id' => $event->getKey(), 'sponsor_id' => $sponsors[1]->getKey(), 'position' => 1]);
    $url = '/events/'.$event->slug;

    $this->get($url)->assertOk();
    app()->forgetScopedInstances();
    $warm = queryBudgetQueries(fn () => $this->get($url)->assertOk());
    expect(count(array_filter($warm, fn (string $q): bool => str_contains($q, '"sponsors"'))))->toBe(0);

    $sponsors[1]->update(['name' => 'Renamed']);
    app()->forgetScopedInstances();
    expect(eventLandingSponsorNames($this->get($url)))->toBe(['Renamed']);

    EventSponsor::create(['event_id' => $event->getKey(), 'sponsor_id' => $sponsors[2]->getKey(), 'position' => 2]);
    app()->forgetScopedInstances();
    expect(eventLandingSponsorNames($this->get($url)))->toBe(['Renamed', 'S2']);

    EventSponsor::query()->where('event_id', $event->getKey())->first()->delete();
    app()->forgetScopedInstances();
    expect(eventLandingSponsorNames($this->get($url)))->toBe(['S2']);
});
