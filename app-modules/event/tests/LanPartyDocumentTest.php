<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Konventix\Event\Models\Event;
use Konventix\Event\Models\EventLanDetails;
use Konventix\Event\Models\LppsBrandSettings;
use Konventix\Event\Models\Venue;
use Konventix\Event\Publishing\LanPartyDocument;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Sales\EventCapacity;
use Konventix\Platform\Sales\EventCapacityFigures;
use Konventix\Platform\Sales\PublicTicketOffer;
use Konventix\Platform\Sales\PublicTicketOffers;
use Konventix\Platform\Sales\TicketAvailability;

/**
 * The LAN Party Publishing Standard v2 document (D-PUB-01, D-PUB-02, #757):
 * what it lists, what it never lists, and that it is valid against the
 * vendored schema. The endpoint's HTTP behaviour is LanPartyEndpointTest;
 * this file builds the document directly.
 *
 * Capacity and tickets come from Platform's contracts, which Registration
 * binds in production; here they are fakes, so Event's side is tested alone.
 * Registration's binding has its own test (PublicTicketOffersTest there).
 */
function lppsBrandOn(Brand $brand, array $settings = []): void
{
    $row = LppsBrandSettings::forBrand((string) $brand->getKey());
    $row->forceFill(['brand_id' => $brand->getKey(), 'enabled' => true, ...$settings])->save();
}

/** @return array<string, mixed> */
function lppsDocument(Brand $brand): array
{
    return app(LanPartyDocument::class)->build($brand);
}

/** @return list<string> the names of every event in the document, in order */
function lppsEventNames(array $document): array
{
    return collect($document['organisation']['venues'])
        ->flatMap(fn (array $venue): array => $venue['events'])
        ->pluck('name')
        ->all();
}

beforeEach(function (): void {
    $this->brand = $this->withBrand();
    lppsBrandOn($this->brand);
});

it('lists a published event under its venue, in the standard\'s shape', function (): void {
    $venue = Venue::factory()->create([
        'name' => 'Messehalle 3',
        'country_code' => 'de',
        'latitude' => '52.5200000',
        'longitude' => '13.4050000',
    ]);
    $event = Event::factory()->published()->forVenue($venue)->create([
        'name' => 'SX31',
        'slug' => 'sx31',
        'description' => 'Three days of LAN.',
        'starts_at' => '2099-11-20 16:00:00',
        'ends_at' => '2099-11-22 12:00:00',
        'timezone' => 'Europe/Berlin',
    ]);

    $document = lppsDocument($this->brand);
    $organisation = $document['organisation'];

    expect($document['$schema'])->toBe(LanPartyDocument::SCHEMA_URL)
        ->and($organisation['apiVersion'])->toBe(2)
        ->and($organisation['apiType'])->toBe('Organisation')
        ->and($organisation['publisherUniqueId'])->toBe($this->brand->getKey())
        ->and($organisation['name'])->toBe($this->brand->name)
        ->and($organisation['venues'])->toHaveCount(1);

    $venueNode = $organisation['venues'][0];
    expect($venueNode['apiType'])->toBe('Venue')
        ->and($venueNode['publisherUniqueId'])->toBe($venue->getKey())
        ->and($venueNode['name'])->toBe('Messehalle 3')
        ->and($venueNode['gpsLatitude'])->toBe(52.52)
        ->and($venueNode['gpsLongitude'])->toBe(13.405)
        ->and($venueNode['countryCode'])->toBe('DE');

    $eventNode = $venueNode['events'][0];
    expect($eventNode['apiType'])->toBe('Event')
        ->and($eventNode['publisherUniqueId'])->toBe($event->getKey())
        ->and($eventNode['name'])->toBe('SX31')
        ->and($eventNode['url'])->toEndWith('/events/sx31')
        ->and($eventNode['eventStatus'])->toBe('https://schema.org/EventScheduled')
        // The organiser's wall clock as promised (ADR-0027): no offset, no conversion.
        ->and($eventNode['startDate'])->toBe('2099-11-20T16:00:00')
        ->and($eventNode['endDate'])->toBe('2099-11-22T12:00:00')
        ->and($eventNode['description'])->toBe('Three days of LAN.')
        // Nothing arranged and no contract answer: the optional fields are absent, not guessed.
        ->and($eventNode)->not->toHaveKeys(['maximumAttendeeCapacity', 'tickets', 'sleeping', 'eventAttendanceMode']);
});

it('validates against the vendored v2 schema', function (): void {
    lppsBrandOn($this->brand, ['steam_group_url' => 'https://steamcommunity.com/groups/sxlan', 'discord_invite_url' => 'https://discord.gg/sxlan']);
    $event = Event::factory()->published()->forVenue()->create(['ends_at' => '2099-01-02 12:00:00', 'starts_at' => '2099-01-01 12:00:00']);
    EventLanDetails::withoutBrandScope()->forceCreate([
        'brand_id' => $this->brand->getKey(), 'event_id' => $event->getKey(),
        'attendance_mode' => 1, 'sleeping' => 12, 'has_showers' => true, 'alcohol_policy' => 10,
        'smoking_policy' => 2, 'age_policy' => 5, 'food_policy' => 10,
        'network_mbps' => 1000, 'internet_mbps' => 250, 'wifi_mbps' => 300,
    ]);
    app()->instance(EventCapacity::class, new class implements EventCapacity
    {
        public function forEvent(string $brandId, string $eventId): EventCapacityFigures
        {
            return new EventCapacityFigures(taken: 120, total: 200);
        }
    });
    app()->instance(PublicTicketOffers::class, new class implements PublicTicketOffers
    {
        public function forEvent(string $brandId, string $eventId): array
        {
            return [
                new PublicTicketOffer('Weekend', '45.00', 'EUR', TicketAvailability::OnSale, CarbonImmutable::parse('2098-12-01 10:00:00', 'UTC'), null),
                new PublicTicketOffer('Free guest', '0.00', 'EUR', TicketAvailability::SoldOut, null, null),
            ];
        }
    });

    $json = json_encode(lppsDocument($this->brand), JSON_THROW_ON_ERROR);

    expect(lppsSchemaErrors($json))->toBe([]);

    // And the validator is not vacuous: a wrong api version is caught.
    expect(lppsSchemaErrors(str_replace('"apiVersion":2', '"apiVersion":1', $json)))->not->toBe([]);
});

it('carries the organisation\'s community links and no description the brand does not have', function (): void {
    lppsBrandOn($this->brand, ['steam_group_url' => 'https://steamcommunity.com/groups/sxlan', 'discord_invite_url' => 'https://discord.gg/sxlan']);

    $organisation = lppsDocument($this->brand)['organisation'];

    expect($organisation['steamGroupUrl'])->toBe('https://steamcommunity.com/groups/sxlan')
        ->and($organisation['discordInviteUrl'])->toBe('https://discord.gg/sxlan')
        ->and($organisation)->not->toHaveKey('description')
        ->and($organisation['venues'])->toBe([]);
});

it('takes capacity and remaining places from the contract the public page uses', function (): void {
    Event::factory()->published()->forVenue()->create(['ends_at' => '2099-01-02 12:00:00']);
    app()->instance(EventCapacity::class, new class implements EventCapacity
    {
        public function forEvent(string $brandId, string $eventId): EventCapacityFigures
        {
            return new EventCapacityFigures(taken: 230, total: 200);
        }
    });

    $node = lppsDocument($this->brand)['organisation']['venues'][0]['events'][0];

    // Over-sold reads as none left, never negative.
    expect($node['maximumAttendeeCapacity'])->toBe(200)
        ->and($node['remainingAttendeeCapacity'])->toBe(0);
});

it('maps ticket availability and gives the sale window in the event\'s own clock', function (): void {
    Event::factory()->published()->forVenue()->create(['ends_at' => '2099-01-02 12:00:00', 'timezone' => 'Europe/Berlin']);
    app()->instance(PublicTicketOffers::class, new class implements PublicTicketOffers
    {
        public function forEvent(string $brandId, string $eventId): array
        {
            $start = CarbonImmutable::parse('2098-06-01 08:00:00', 'UTC');

            return [
                new PublicTicketOffer('Early', '30.00', 'EUR', TicketAvailability::BeforeSale, $start, $start->addMonth()),
                new PublicTicketOffer('Regular', '45.5', 'EUR', TicketAvailability::OnSale, null, null),
                new PublicTicketOffer('Gone', '45.00', 'EUR', TicketAvailability::SoldOut, null, null),
                new PublicTicketOffer('Over', '45.00', null, TicketAvailability::SaleOver, null, null),
            ];
        }
    });

    $tickets = collect(lppsDocument($this->brand)['organisation']['venues'][0]['events'][0]['tickets'])->keyBy('name');

    expect($tickets['Early']['availability'])->toBe('https://schema.org/PreSale')
        // 08:00 UTC in June is 10:00 in Berlin.
        ->and($tickets['Early']['availabilityStarts'])->toBe('2098-06-01T10:00:00')
        ->and($tickets['Early']['availabilityEnds'])->toBe('2098-07-01T10:00:00')
        ->and($tickets['Early']['price'])->toBe(30.0)
        ->and($tickets['Early']['priceCurrency'])->toBe('EUR')
        ->and($tickets['Regular']['availability'])->toBe('https://schema.org/InStock')
        ->and($tickets['Regular']['price'])->toBe(45.5)
        ->and($tickets['Regular'])->not->toHaveKeys(['availabilityStarts', 'availabilityEnds'])
        ->and($tickets['Gone']['availability'])->toBe('https://schema.org/SoldOut')
        ->and($tickets['Over']['availability'])->toBe('https://schema.org/Discontinued')
        ->and($tickets['Over'])->not->toHaveKey('priceCurrency');
});

it('writes the LAN details of an event that has them', function (): void {
    $event = Event::factory()->published()->forVenue()->create(['ends_at' => '2099-01-02 12:00:00']);
    EventLanDetails::withoutBrandScope()->forceCreate([
        'brand_id' => $this->brand->getKey(), 'event_id' => $event->getKey(),
        'attendance_mode' => 1, 'sleeping' => 12, 'has_showers' => true, 'alcohol_policy' => 10,
        'smoking_policy' => 2, 'age_policy' => 5, 'food_policy' => 10,
        'network_mbps' => 1000, 'internet_mbps' => null, 'wifi_mbps' => 300,
    ]);

    $node = lppsDocument($this->brand)['organisation']['venues'][0]['events'][0];

    expect($node['eventAttendanceMode'])->toBe(1)
        ->and($node['sleeping'])->toBe(12)
        ->and($node['hasShowers'])->toBeTrue()
        ->and($node['alcoholPolicy'])->toBe(10)
        ->and($node['smokingPolicy'])->toBe(2)
        ->and($node['agePolicy'])->toBe(5)
        ->and($node['foodPolicy'])->toBe(10)
        ->and($node['networkConnectionMbps'])->toBe(1000)
        ->and($node['wifiConnectionMbps'])->toBe(300)
        ->and($node)->not->toHaveKey('internetConnectionMbps');
});

it('lists announced, running and cancelled events and says so for a cancelled one', function (): void {
    $future = ['starts_at' => '2099-05-01 10:00:00', 'ends_at' => '2099-05-02 10:00:00'];
    $venue = Venue::factory()->create();
    Event::factory()->announced()->forVenue($venue)->create(['name' => 'Announced', ...$future]);
    Event::factory()->running()->forVenue($venue)->create(['name' => 'Running', ...$future]);
    Event::factory()->cancelled()->forVenue($venue)->create(['name' => 'Cancelled', ...$future]);
    app()->instance(PublicTicketOffers::class, new class implements PublicTicketOffers
    {
        public function forEvent(string $brandId, string $eventId): array
        {
            return [new PublicTicketOffer('Weekend', '45.00', 'EUR', TicketAvailability::OnSale, null, null)];
        }
    });

    $events = collect(lppsDocument($this->brand)['organisation']['venues'][0]['events'])->keyBy('name');

    expect($events->keys()->sort()->values()->all())->toBe(['Announced', 'Cancelled', 'Running'])
        ->and($events['Cancelled']['eventStatus'])->toBe('https://schema.org/EventCancelled')
        // A cancelled event sells nothing, so it advertises no tickets.
        ->and($events['Cancelled'])->not->toHaveKey('tickets')
        ->and($events['Running']['eventStatus'])->toBe('https://schema.org/EventScheduled')
        ->and($events['Running'])->toHaveKey('tickets');
});

it('never lists a draft, an unlisted, a concluded, an archived, a past or a marked event', function (): void {
    $venue = Venue::factory()->create();
    $future = ['starts_at' => '2099-05-01 10:00:00', 'ends_at' => '2099-05-02 10:00:00'];

    Event::factory()->published()->forVenue($venue)->create(['name' => 'Listed', ...$future]);
    Event::factory()->forVenue($venue)->create(['name' => 'Draft', ...$future]);
    Event::factory()->published()->unlisted()->forVenue($venue)->create(['name' => 'Private link', ...$future]);
    Event::factory()->concluded()->forVenue($venue)->create(['name' => 'Concluded', ...$future]);
    Event::factory()->archived()->forVenue($venue)->create(['name' => 'Archived', ...$future]);
    Event::factory()->published()->forVenue($venue)->create(['name' => 'Over', 'starts_at' => '2020-05-01 10:00:00', 'ends_at' => '2020-05-02 10:00:00']);
    Event::factory()->cancelled()->forVenue($venue)->create(['name' => 'Cancelled and over', 'starts_at' => '2020-05-01 10:00:00', 'ends_at' => '2020-05-02 10:00:00']);
    $marked = Event::factory()->published()->forVenue($venue)->create(['name' => 'Not listed', ...$future]);
    EventLanDetails::withoutBrandScope()->forceCreate(['brand_id' => $this->brand->getKey(), 'event_id' => $marked->getKey(), 'not_listed' => true]);

    expect(lppsEventNames(lppsDocument($this->brand)))->toBe(['Listed']);
});

it('leaves out an event without a venue, which cannot sit in the standard\'s hierarchy', function (): void {
    Event::factory()->published()->create(['name' => 'Online only', 'ends_at' => '2099-05-02 10:00:00']);

    expect(lppsDocument($this->brand)['organisation']['venues'])->toBe([]);
});

it('groups events by venue and nests an event under its primary venue only', function (): void {
    $second = Venue::factory()->create(['name' => 'B Hall']);
    $first = Venue::factory()->create(['name' => 'A Hall']);
    $future = ['ends_at' => '2099-05-02 10:00:00'];

    Event::factory()->published()->forVenue($second)->create(['name' => 'One', ...$future]);
    $two = Event::factory()->published()->forVenue($first)->create(['name' => 'Two', ...$future]);
    // A second, non-primary venue must not duplicate the event.
    $two->venues()->attach($second->getKey(), ['is_primary' => false, 'brand_id' => $this->brand->getKey()]);

    $venues = lppsDocument($this->brand)['organisation']['venues'];

    expect(collect($venues)->pluck('name')->all())->toBe(['A Hall', 'B Hall'])
        ->and(collect($venues[0]['events'])->pluck('name')->all())->toBe(['Two'])
        ->and(collect($venues[1]['events'])->pluck('name')->all())->toBe(['One']);
});

it('never lists another brand\'s event', function (): void {
    Event::factory()->published()->forVenue()->create(['name' => 'Mine', 'ends_at' => '2099-05-02 10:00:00']);

    $other = Brand::factory()->create();
    $this->withBrand($other);
    Event::factory()->published()->forVenue()->create(['name' => 'Theirs', 'ends_at' => '2099-05-02 10:00:00']);
    $this->withBrand($this->brand);

    expect(lppsEventNames(lppsDocument($this->brand)))->toBe(['Mine']);
});

it('says nothing but the standard\'s own fields, so no person\'s data can be in it', function (): void {
    $event = Event::factory()->published()->forVenue()->create(['ends_at' => '2099-05-02 10:00:00']);
    EventLanDetails::withoutBrandScope()->forceCreate(['brand_id' => $this->brand->getKey(), 'event_id' => $event->getKey(), 'sleeping' => 4]);
    app()->instance(PublicTicketOffers::class, new class implements PublicTicketOffers
    {
        public function forEvent(string $brandId, string $eventId): array
        {
            return [new PublicTicketOffer('Weekend', '45.00', 'EUR', TicketAvailability::OnSale, CarbonImmutable::now(), CarbonImmutable::now()->addDay())];
        }
    });
    lppsBrandOn($this->brand, ['steam_group_url' => 'https://steamcommunity.com/groups/x', 'discord_invite_url' => 'https://discord.gg/x']);

    $schema = json_decode((string) file_get_contents(__DIR__.'/Fixtures/lan-party-publishing-standard-v2.schema'), true);
    $known = array_keys($schema['properties']);

    foreach ($schema['definitions'] as $definition) {
        $properties = $definition['properties'] ?? [];

        foreach ($definition['allOf'] ?? [] as $part) {
            $properties = [...$properties, ...($part['properties'] ?? [])];
        }

        $known = [...$known, ...array_keys($properties)];
    }

    $used = lppsKeysOf(lppsDocument($this->brand));

    expect($used)->not->toBe([])
        ->and(array_values(array_diff($used, $known)))->toBe([]);
});

it('uses the brand\'s id as its stable publisher id, whatever its host', function (): void {
    $before = lppsDocument($this->brand)['organisation'];

    $this->brand->domains()->update(['host' => 'moved.example.test']);

    $after = lppsDocument($this->brand->fresh())['organisation'];

    expect($before['publisherUniqueId'])->toBe($this->brand->getKey())
        ->and($after['publisherUniqueId'])->toBe($before['publisherUniqueId'])
        ->and($after['websiteUrl'])->toContain('moved.example.test');
});
