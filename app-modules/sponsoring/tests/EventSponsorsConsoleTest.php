<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\Operator;
use Konventix\Sponsoring\Actions\SyncEventSponsors;
use Konventix\Sponsoring\Models\EventSponsor;
use Konventix\Sponsoring\Models\EventSummary;
use Konventix\Sponsoring\Models\Sponsor;

/**
 * Event › Sponsors (event sponsors design §4): the brand's sponsors, the
 * event's pick in order, one save. `sponsoring.select-event-sponsors`, then
 * the operator scope; an event Sponsoring has no summary of answers 404
 * like a stranger's, until `event:replay-details` has run.
 */
it('404s with the module off or for an event it never heard of, and 403s without the capability', function (): void {
    $brand = $this->withBrand();
    $eventId = sponsoringEvent($brand);
    [$operator, $admin] = sponsoringConsoleOperator($brand);
    $stranger = brandConsoleUser($brand, ['platform.access-admin']);
    $url = "http://{$operator->admin_host}/admin/events/{$eventId}/sponsors";

    $this->actingAs($admin)->get($url)->assertNotFound();

    $this->activateModule('sponsoring', $brand);

    $this->actingAs($admin)->get("http://{$operator->admin_host}/admin/events/".Str::ulid().'/sponsors')->assertNotFound();
    $this->actingAs($stranger)->get($url)->assertForbidden();
    $this->actingAs($admin)->get($url)->assertOk();
});

it('lists the chosen sponsors in order and the brand\'s others by name', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('sponsoring', $brand);
    $eventId = sponsoringEvent($brand);
    $zulu = Sponsor::factory()->create(['name' => 'Zulu']);
    $alpha = Sponsor::factory()->inactive()->create(['name' => 'Alpha']);
    Sponsor::factory()->create(['name' => 'Mike']);
    Sponsor::factory()->create(['name' => 'Bravo']);
    app(SyncEventSponsors::class)->handle(EventSummary::query()->where('event_id', $eventId)->firstOrFail(), [$zulu->id, $alpha->id]);
    [$operator, $admin] = sponsoringConsoleOperator($brand);

    // Derivation: the event runs until 2026-11-22 17:00Z; noon on the 21st
    // is before its end.
    $this->travelTo(CarbonImmutable::parse('2026-11-21 12:00:00', 'UTC'));

    $this->actingAs($admin)->get("http://{$operator->admin_host}/admin/events/{$eventId}/sponsors")
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('admin/sponsors/EventSponsors')
            ->where('page.eventId', $eventId)
            ->where('page.eventName', 'Kon Fest')
            ->where('page.hasEnded', false)
            ->where('page.selected.0.name', 'Zulu')
            ->where('page.selected.1.name', 'Alpha')
            ->where('page.selected.1.active', false)
            ->has('page.available', 2)
            ->where('page.available.0.name', 'Bravo')
            ->where('page.available.1.name', 'Mike'));
});

it('saves the submitted order and refuses a duplicate or another brand\'s sponsor', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('sponsoring', $brand);
    $eventId = sponsoringEvent($brand);
    [$a, $b] = Sponsor::factory()->count(2)->create()->all();

    $other = Brand::factory()->create(['operator_id' => $brand->operator_id, 'slug' => 'spo-event-page-other']);
    $this->withBrand($other);
    $foreign = Sponsor::factory()->create();
    $this->withBrand($brand);

    [$operator, $admin] = sponsoringConsoleOperator($brand);
    $url = "http://{$operator->admin_host}/admin/events/{$eventId}/sponsors";
    $order = fn (): array => EventSponsor::withoutBrandScope()->where('event_id', $eventId)->orderBy('position')->pluck('sponsor_id')->all();

    $this->actingAs($admin)->put($url, ['sponsorIds' => [$b->id, $a->id]])->assertRedirect();
    expect($order())->toBe([$b->id, $a->id]);

    // A hand-built duplicate is a form error, not a unique-index 500.
    $this->actingAs($admin)->from($url)->put($url, ['sponsorIds' => [$a->id, $a->id]])->assertSessionHasErrors('sponsorIds.1');
    $this->actingAs($admin)->from($url)->put($url, ['sponsorIds' => [$foreign->id]])->assertSessionHasErrors('sponsorIds');

    // An object-shaped body would store its keys as positions: a form error, not a 500.
    $this->actingAs($admin)->from($url)->put($url, ['sponsorIds' => ['x' => $a->id]])->assertSessionHasErrors('sponsorIds');

    expect($order())->toBe([$b->id, $a->id]);
});

it('answers 404 for another operator\'s event, on read and on save', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('sponsoring', $brand);
    $eventId = sponsoringEvent($brand);

    $foreignOperator = Operator::factory()->create();
    $foreignBrand = Brand::factory()->create(['operator_id' => $foreignOperator->id, 'slug' => 'spo-foreign-operator']);
    $this->withBrand($foreignBrand);
    $this->activateModule('sponsoring', $foreignBrand);
    $this->withBrand($brand);

    [$operator, $admin] = sponsoringConsoleOperator($foreignBrand, host: 'admin.sponsoring-foreign.test');
    $url = "http://{$operator->admin_host}/admin/events/{$eventId}/sponsors";

    $this->actingAs($admin)->get($url)->assertNotFound();
    $this->actingAs($admin)->put($url, ['sponsorIds' => []])->assertNotFound();
});

it('answers a save without the capability with 403, and a save with the module off or for an unknown event with 404', function (): void {
    $brand = $this->withBrand();
    $eventId = sponsoringEvent($brand);
    [$operator, $admin] = sponsoringConsoleOperator($brand);
    $stranger = brandConsoleUser($brand, ['platform.access-admin']);
    $url = "http://{$operator->admin_host}/admin/events/{$eventId}/sponsors";

    $this->actingAs($admin)->put($url, ['sponsorIds' => []])->assertNotFound();

    $this->activateModule('sponsoring', $brand);

    $this->actingAs($admin)->put("http://{$operator->admin_host}/admin/events/".Str::ulid().'/sponsors', ['sponsorIds' => []])->assertNotFound();
    $this->actingAs($stranger)->put($url, ['sponsorIds' => []])->assertForbidden();
    $this->actingAs($admin)->put($url, ['sponsorIds' => []])->assertRedirect();
});

it('answers 404 to a brand user whose active brand is not the event\'s brand', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('sponsoring', $brand);
    $eventId = sponsoringEvent($brand);

    $other = Brand::factory()->create(['operator_id' => $brand->operator_id, 'slug' => 'spo-active-other']);
    $this->activateModule('sponsoring', $other);
    $this->withBrand($brand);

    [$operator] = sponsoringConsoleOperator($brand);
    $user = brandConsoleUser($other, ['platform.access-admin', 'sponsoring.select-event-sponsors']);
    $url = "http://{$operator->admin_host}/admin/events/{$eventId}/sponsors";

    // Option A of the console rulings: a brand user works in their one active brand only.
    $this->actingAs($user)->get($url)->assertNotFound();
    $this->actingAs($user)->put($url, ['sponsorIds' => []])->assertNotFound();
});
