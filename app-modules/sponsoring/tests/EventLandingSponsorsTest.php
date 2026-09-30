<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Storage;
use Konventix\Event\Models\Event;
use Konventix\Sponsoring\Actions\CreateSponsor;
use Konventix\Sponsoring\Actions\SyncEventSponsors;
use Konventix\Sponsoring\Models\EventSummary;
use Konventix\Sponsoring\Models\Sponsor;

/**
 * The public event page's Sponsors section (event sponsors design §5
 * "Event page", D-SPO-06): Sponsoring's contribution to Event's
 * `event.landing` slot, props resolved on the server so the first paint
 * carries the logos. The slot's module gate hides it where Sponsoring is
 * off (ADR-0003 point 3).
 */
function sponsoringLandingEvent(string $slug): Event
{
    return Event::factory()->published()->create([
        'name' => 'Kon Fest',
        'slug' => $slug,
        'starts_at' => '2026-11-20 10:00:00',
        'ends_at' => '2026-11-22 18:00:00',
        'timezone' => 'Europe/Berlin',
    ]);
}

it('adds the event\'s visible sponsors to its public page', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('sponsoring', $brand);
    $event = sponsoringLandingEvent('kon-fest-sponsors');
    sponsoringEvent($brand, $event->getKey());
    Storage::fake('media');
    $create = app(CreateSponsor::class);
    $hexatech = $create->handle((string) $brand->getKey(), sponsoringInput(sponsoringLogo($brand), ['name' => 'Hexatech']));
    $retired = $create->handle((string) $brand->getKey(), sponsoringInput(sponsoringLogo($brand), ['name' => 'Retired', 'active' => false]));
    app(SyncEventSponsors::class)->handle(EventSummary::query()->where('event_id', $event->getKey())->firstOrFail(), [$retired->id, $hexatech->id]);

    // Derivation: running at noon on 21 Nov, so the inactive sponsor waits
    // for the end (2026-11-22 17:00Z).
    $this->travelTo(CarbonImmutable::parse('2026-11-21 12:00:00', 'UTC'));

    $this->get("/events/{$event->slug}")
        ->assertOk()
        ->assertInertia(fn ($page) => $page->where('slots', fn ($slots) => collect($slots)->contains(
            fn (array $slot): bool => $slot['component'] === 'sponsoring/EventSponsorsSection'
                && array_column($slot['props']['sponsors'], 'name') === ['Hexatech'],
        )));
});

it('contributes nothing to the page of a brand with Sponsoring off', function (): void {
    $brand = $this->withBrand();
    $event = sponsoringLandingEvent('kon-fest-sponsoring-off');
    sponsoringEvent($brand, $event->getKey());
    app(SyncEventSponsors::class)->handle(EventSummary::query()->where('event_id', $event->getKey())->firstOrFail(), [Sponsor::factory()->create()->id]);

    $this->get("/events/{$event->slug}")
        ->assertOk()
        ->assertInertia(fn ($page) => $page->where('slots', fn ($slots) => ! collect($slots)->contains(
            fn (array $slot): bool => $slot['module'] === 'sponsoring',
        )));
});
