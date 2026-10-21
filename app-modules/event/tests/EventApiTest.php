<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Konventix\Event\Models\Event;
use Konventix\Event\Models\Venue;
use Konventix\Event\Queries\ManagedVenuesQuery;
use Konventix\Platform\Models\Brand;

function eventApiFixture(array $permissions): string
{
    [$operator, , $secret] = apiTokenFor($permissions);
    Brand::factory()->create(['operator_id' => $operator->getKey(), 'slug' => 'sxlan']);

    return $secret;
}

function eventApiVenue(array $overrides = []): array
{
    return [
        'slug' => 'mensa', 'name' => 'Mensa', 'addressLine1' => 'Zur Schwedenschanze 15', 'addressLine2' => null,
        'postalCode' => '18435', 'city' => 'Stralsund', 'countryCode' => 'DE', 'latitude' => null, 'longitude' => null, 'accessNotes' => null,
        ...$overrides,
    ];
}

function eventApiItem(array $overrides = []): array
{
    return [
        'reference' => 'event:9', 'slug' => 'sx31', 'name' => 'SX31', 'description' => null,
        'startsAt' => '2026-11-20T17:00:00Z', 'endsAt' => '2026-11-22T13:00:00Z', 'timezone' => 'Europe/Berlin',
        'state' => 'published', 'visibility' => 'unlisted', 'publishedAt' => '2025-10-30T17:00:00Z', 'concludedAt' => null,
        ...$overrides,
    ];
}

it('creates a venue and updates it by slug', function (): void {
    $secret = eventApiFixture(['event.manage-venues']);
    $venue = eventApiVenue(['slug' => 'mensa-hochschule-stralsund']);

    $this->postJson(apiUrl('brands/sxlan/venues'), $venue, apiHeaders($secret))->assertStatus(201);
    $this->postJson(apiUrl('brands/sxlan/venues'), [...$venue, 'name' => 'Mensa Hochschule Stralsund'], apiHeaders($secret))->assertOk();

    expect(Venue::withoutGlobalScopes()->where('slug', 'mensa-hochschule-stralsund')->sole()->name)->toBe('Mensa Hochschule Stralsund');
});

it('refuses venue writes without the capability', function (): void {
    $secret = eventApiFixture(['event.view-events']);

    $this->postJson(apiUrl('brands/sxlan/venues'), eventApiVenue(), apiHeaders($secret))->assertForbidden();
});

it('imports concluded and published events idempotently and assigns the venue', function (): void {
    $secret = eventApiFixture(['platform.import-data', 'event.manage-venues', 'event.update-event', 'event.view-events']);
    $this->postJson(apiUrl('brands/sxlan/venues'), eventApiVenue(), apiHeaders($secret))->assertStatus(201);
    $item = eventApiItem();

    $this->postJson(apiUrl('brands/sxlan/imports/events?source=eventula'), ['items' => [$item]], apiHeaders($secret))->assertJsonPath('data.0.status', 'created');
    $this->postJson(apiUrl('brands/sxlan/imports/events?source=eventula'), ['items' => [$item]], apiHeaders($secret))->assertJsonPath('data.0.status', 'existing');
    $this->putJson(apiUrl('brands/sxlan/events/slug:sx31/venues/slug:mensa'), ['isPrimary' => true], apiHeaders($secret))->assertOk();

    $this->getJson(apiUrl('brands/sxlan/events/slug:sx31'), apiHeaders($secret))
        ->assertJsonPath('data.state', 'published')
        ->assertJsonPath('data.visibility', 'unlisted')
        ->assertJsonPath('data.primaryVenue', 'mensa')
        // ADR-0027/0088: the wall clock 18:00 CET the import stored, read back
        // as the ISO 8601 instant it is in the event's zone, beside `timezone`.
        ->assertJsonPath('data.startsAt', '2026-11-20T18:00:00+01:00')
        ->assertJsonPath('data.endsAt', '2026-11-22T14:00:00+01:00')
        ->assertJsonPath('data.timezone', 'Europe/Berlin');
    expect(Event::withoutGlobalScopes()->where('slug', 'sx31')->count())->toBe(1);
});

it('imports a concluded event with its wall-clock times and dates', function (): void {
    $secret = eventApiFixture(['platform.import-data']);
    $item = eventApiItem(['reference' => 'event:3', 'slug' => 'sx30', 'state' => 'concluded', 'visibility' => 'public', 'concludedAt' => '2025-03-10T12:00:00Z', 'publishedAt' => null]);

    $this->postJson(apiUrl('brands/sxlan/imports/events?source=eventula'), ['items' => [$item]], apiHeaders($secret))->assertJsonPath('data.0.status', 'created');

    $event = Event::withoutGlobalScopes()->where('slug', 'sx30')->sole();
    expect($event->state->value)->toBe('concluded')
        ->and($event->visibility->value)->toBe('public')
        ->and($event->starts_at->format('Y-m-d H:i:s'))->toBe('2026-11-20 18:00:00')
        ->and($event->timezone)->toBe('Europe/Berlin')
        ->and($event->published_at)->not->toBeNull()
        ->and($event->concluded_at?->toIso8601ZuluString())->toBe('2025-03-10T12:00:00Z');
});

it('fails an event whose slug is taken without this reference', function (): void {
    $secret = eventApiFixture(['platform.import-data']);
    $headers = apiHeaders($secret);
    $this->postJson(apiUrl('brands/sxlan/imports/events?source=eventula'), ['items' => [eventApiItem()]], $headers)->assertJsonPath('data.0.status', 'created');

    $this->postJson(apiUrl('brands/sxlan/imports/events?source=eventula'), ['items' => [eventApiItem(['reference' => 'event:10'])]], $headers)
        ->assertJsonPath('data.0.status', 'failed');
});

it('resolves events by id and slug and never across brands', function (): void {
    $secret = eventApiFixture(['platform.import-data', 'event.view-events']);
    $other = Brand::query()->where('slug', 'sxlan')->sole();
    $this->postJson(apiUrl('brands/sxlan/imports/events?source=eventula'), ['items' => [eventApiItem()]], apiHeaders($secret));
    $event = Event::withoutGlobalScopes()->where('slug', 'sx31')->sole();

    $this->getJson(apiUrl("brands/sxlan/events/{$event->id}"), apiHeaders($secret))->assertOk()->assertJsonPath('data.slug', 'sx31');
    $this->getJson(apiUrl('brands/sxlan/events'), apiHeaders($secret))->assertOk()->assertJsonPath('data.0.slug', 'sx31');

    Brand::factory()->create(['operator_id' => $other->operator_id, 'slug' => 'other']);
    $this->getJson(apiUrl('brands/other/events/slug:sx31'), apiHeaders($secret))->assertNotFound();
    $this->getJson(apiUrl("brands/other/events/{$event->id}"), apiHeaders($secret))->assertNotFound();
    $this->getJson(apiUrl('brands/sxlan/events/not-a-ref'), apiHeaders($secret))->assertNotFound();
});

it('reads offset-less times in the event timezone and converts offset times into it', function (): void {
    $secret = eventApiFixture(['platform.import-data']);
    $items = [
        eventApiItem(['reference' => 'a', 'slug' => 'a', 'startsAt' => '2026-11-20T18:00:00', 'endsAt' => '2026-11-21T18:00:00', 'publishedAt' => '2025-10-30T18:00:00']),
        eventApiItem(['reference' => 'b', 'slug' => 'b', 'startsAt' => '2026-11-20T17:00:00Z', 'endsAt' => '2026-11-21T17:00:00+00:00', 'publishedAt' => '2025-10-30T17:00:00Z']),
    ];

    $this->postJson(apiUrl('brands/sxlan/imports/events?source=eventula'), ['items' => $items], apiHeaders($secret))->assertJsonPath('data.1.status', 'created');

    foreach (['a', 'b'] as $slug) {
        $event = Event::withoutGlobalScopes()->where('slug', $slug)->sole();
        expect($event->starts_at->format('Y-m-d H:i:s'))->toBe('2026-11-20 18:00:00')
            ->and($event->ends_at->format('Y-m-d H:i:s'))->toBe('2026-11-21 18:00:00')
            ->and($event->published_at->toIso8601ZuluString())->toBe('2025-10-30T17:00:00Z');
    }
});

it('requires a slug to create a venue', function (): void {
    $secret = eventApiFixture(['event.manage-venues']);
    $venue = eventApiVenue();
    unset($venue['slug']);

    $this->postJson(apiUrl('brands/sxlan/venues'), $venue, apiHeaders($secret))->assertStatus(422)->assertJsonPath('code', 'validation_failed');
    expect(Venue::withoutGlobalScopes()->count())->toBe(0);
});

it('dry-runs an event import without writing anything', function (): void {
    $secret = eventApiFixture(['platform.import-data']);

    $this->postJson(apiUrl('brands/sxlan/imports/events?source=eventula&dryRun=true'), ['items' => [eventApiItem()]], apiHeaders($secret))->assertOk();

    expect(Event::withoutGlobalScopes()->count())->toBe(0)
        ->and(DB::table('external_references')->where('entity_type', 'event.event')->count())->toBe(0);
});

it('fails an item with a state other than published or concluded', function (): void {
    $secret = eventApiFixture(['platform.import-data']);

    $this->postJson(apiUrl('brands/sxlan/imports/events?source=eventula'), ['items' => [eventApiItem(['state' => 'draft'])]], apiHeaders($secret))
        ->assertJsonPath('data.0.status', 'failed');
    expect(Event::withoutGlobalScopes()->count())->toBe(0);
});

it('reports a duplicate reference within one batch as existing', function (): void {
    $secret = eventApiFixture(['platform.import-data']);

    $this->postJson(apiUrl('brands/sxlan/imports/events?source=eventula'), ['items' => [eventApiItem(), eventApiItem()]], apiHeaders($secret))
        ->assertJsonPath('data.0.status', 'created')
        ->assertJsonPath('data.1.status', 'existing');
    expect(Event::withoutGlobalScopes()->count())->toBe(1);
});

it('announces an imported event so other modules know it, and not again when it already exists', function (): void {
    $secret = eventApiFixture(['platform.import-data']);
    $url = apiUrl('brands/sxlan/imports/events?source=eventula');

    $this->postJson($url, ['items' => [eventApiItem()]], apiHeaders($secret))->assertJsonPath('data.0.status', 'created');

    $eventId = Event::withoutGlobalScopes()->where('slug', 'sx31')->sole()->getKey();
    expect(DB::table('registration_event_summaries')->where('event_id', $eventId)->count())->toBe(1);

    DB::table('registration_event_summaries')->where('event_id', $eventId)->delete();
    $this->postJson($url, ['items' => [eventApiItem()]], apiHeaders($secret))->assertJsonPath('data.0.status', 'existing');

    expect(DB::table('registration_event_summaries')->where('event_id', $eventId)->count())->toBe(0);
});

it('never freezes the import clock in the future for an unpublished upcoming event', function (): void {
    $secret = eventApiFixture(['platform.import-data']);
    $item = eventApiItem(['reference' => 'up', 'slug' => 'up', 'startsAt' => '2099-11-20T18:00:00', 'endsAt' => '2099-11-21T18:00:00', 'publishedAt' => null]);

    $this->postJson(apiUrl('brands/sxlan/imports/events?source=eventula'), ['items' => [$item]], apiHeaders($secret))->assertJsonPath('data.0.status', 'created');

    $event = Event::withoutGlobalScopes()->where('slug', 'up')->sole();
    expect($event->created_at->lessThanOrEqualTo(now()))->toBeTrue();
});

it('freezes the clock at an offset-less start read in the event timezone', function (): void {
    $secret = eventApiFixture(['platform.import-data']);
    $item = eventApiItem(['reference' => 'old', 'slug' => 'old', 'startsAt' => '2020-06-01T20:00:00', 'endsAt' => '2020-06-02T20:00:00', 'publishedAt' => null, 'state' => 'concluded']);

    $this->postJson(apiUrl('brands/sxlan/imports/events?source=eventula'), ['items' => [$item]], apiHeaders($secret))->assertJsonPath('data.0.status', 'created');

    $event = Event::withoutGlobalScopes()->where('slug', 'old')->sole();
    expect($event->created_at->toIso8601ZuluString())->toBe('2020-06-01T18:00:00Z')
        ->and($event->published_at->toIso8601ZuluString())->toBe('2020-06-01T18:00:00Z');
});

it('refuses the venue slug probe to a token without manage-venues, logs the Query denial and writes nothing', function (): void {
    $secret = eventApiFixture(['event.view-events']);
    Log::spy();

    $this->postJson(apiUrl('brands/sxlan/venues'), eventApiVenue(), apiHeaders($secret))->assertForbidden();

    expect(Venue::withoutGlobalScopes()->where('slug', 'mensa')->exists())->toBeFalse();
    Log::shouldHaveReceived('warning')
        ->withArgs(fn (mixed $message, mixed $context = []): bool => $message === 'authorization.denied'
            && is_array($context)
            && ($context['kind'] ?? null) === 'query'
            && ($context['class'] ?? null) === ManagedVenuesQuery::class)
        ->once();
});
