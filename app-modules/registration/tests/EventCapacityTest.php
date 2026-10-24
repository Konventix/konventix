<?php

declare(strict_types=1);

use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Konventix\Event\Models\Event;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\StaticPage;
use Konventix\Platform\Sales\EventCapacity;
use Konventix\Registration\Blocks\TicketStatsBlock;
use Konventix\Registration\Models\EventSummary;
use Konventix\Registration\Models\Quota;
use Konventix\Registration\Models\Registration;
use Konventix\Registration\Models\RegistrationType;
use Konventix\Registration\Stats\RegistrationEventCapacity;

/**
 * Registration's binding of Platform's `Sales\EventCapacity` (D-EVT-16,
 * #623): the `event-hero` block's capacity bar reads the `ticket-stats`
 * block's event-wide figures through it. The two must never disagree, so the
 * first test holds them side by side; the rest are the cases that give no
 * bar. Helpers are prefixed: Pest helpers are process-global
 * (.ai/rules/tests.md).
 *
 * @param  array<string, mixed>  $attributes
 */
function eventCapacitySummary(array $attributes = []): EventSummary
{
    return EventSummary::query()->create([
        'event_id' => (string) Str::ulid(),
        'name' => 'Wintercon',
        'slug' => 'wintercon-'.Str::lower(Str::random(6)),
        'visibility' => EventSummary::VISIBILITY_PUBLIC,
        'public_since' => Carbon::now()->subWeek(),
        ...$attributes,
    ]);
}

/** A type of the event drawing on a quota of `$capacity` with `$consumed` units taken, and `$sold` confirmed registrations. */
function eventCapacityType(EventSummary $summary, ?int $capacity, int $consumed, int $sold): RegistrationType
{
    $type = RegistrationType::factory()->forEvent($summary->event_id)->create(['name' => 'Weekend '.Str::random(4)]);

    if ($sold > 0) {
        Registration::factory()->forType($type)->count($sold)->confirmed()->create();
    }

    if ($capacity !== null) {
        $quota = Quota::factory()->withCapacity($capacity)->consumed($consumed)->create();
        $quota->registrationTypes()->attach($type->id);
    }

    return $type;
}

it('is the binding Registration provides for the event hero', function (): void {
    expect(app(EventCapacity::class))->toBeInstanceOf(RegistrationEventCapacity::class);
});

it('answers the ticket-stats block\'s event-wide figures — the same sold and the same total', function (): void {
    $brand = $this->withBrand();
    $summary = eventCapacitySummary();
    // 9 sold; the event capacity is 100 and 3 of its places are blocked: they
    // are no ticket and no seat to sell, so the total is 97 (not 100).
    eventCapacityType($summary, capacity: 100, consumed: 12, sold: 9);

    $figures = app(EventCapacity::class)->forEvent((string) $brand->getKey(), $summary->event_id);
    $row = (new TicketStatsBlock)->resolve([
        'eventId' => $summary->event_id,
        'mode' => 'event',
        'registrationTypeIds' => [],
        'display' => 'numbers',
        'fewLeftThreshold' => 10,
        'label' => null,
    ])['rows'][0];

    expect($figures)->not->toBeNull()
        ->and($figures->taken)->toBe($row['sold'])->toBe(9)
        ->and($figures->total)->toBe($row['total'])->toBe(97)
        ->and($figures->percentTaken())->toBe(9);
});

it('counts a row ticket\'s seats, not its one purchase', function (): void {
    $brand = $this->withBrand();
    $summary = eventCapacitySummary();
    $type = eventCapacityType($summary, capacity: 40, consumed: 8, sold: 0);
    // One purchase of a row of eight (D-REG-28): eight seats taken.
    Registration::factory()->forType($type)->confirmed()->create(['quantity' => 1, 'quota_units' => 8]);

    $figures = app(EventCapacity::class)->forEvent((string) $brand->getKey(), $summary->event_id);

    expect($figures->taken)->toBe(8)
        ->and($figures->total)->toBe(40)
        ->and($figures->percentTaken())->toBe(20);
});

it('caps an overbooked event at a full bar', function (): void {
    $brand = $this->withBrand();
    $summary = eventCapacitySummary();
    // The capacity was cut below what had already sold.
    eventCapacityType($summary, capacity: 10, consumed: 12, sold: 12);

    $figures = app(EventCapacity::class)->forEvent((string) $brand->getKey(), $summary->event_id);

    expect($figures->taken)->toBe(12)
        ->and($figures->percentTaken())->toBe(100);
});

it('gives no figures for an event that is not listed publicly', function (array $attributes): void {
    $brand = $this->withBrand();
    $summary = eventCapacitySummary($attributes);
    eventCapacityType($summary, capacity: 50, consumed: 5, sold: 5);

    expect(app(EventCapacity::class)->forEvent((string) $brand->getKey(), $summary->event_id))->toBeNull();
})->with([
    'a draft' => [['public_since' => null]],
    'an unlisted event' => [['visibility' => EventSummary::VISIBILITY_UNLISTED]],
    'an archived event' => [['archived_at' => Carbon::now()->subDay()]],
    'an event nobody told the visibility' => [['visibility' => null]],
]);

it('gives no figures for an event without registration types', function (): void {
    $brand = $this->withBrand();
    $summary = eventCapacitySummary();

    expect(app(EventCapacity::class)->forEvent((string) $brand->getKey(), $summary->event_id))->toBeNull();
});

it('gives no figures for an event without a ceiling — a type that draws on no quota', function (): void {
    $brand = $this->withBrand();
    $summary = eventCapacitySummary();
    eventCapacityType($summary, capacity: null, consumed: 0, sold: 4);

    expect(app(EventCapacity::class)->forEvent((string) $brand->getKey(), $summary->event_id))->toBeNull();
});

it('gives figures for an event whose only quota-less type grants neither an admission nor a seat — SX31 on prod', function (): void {
    $brand = $this->withBrand();
    $summary = eventCapacitySummary();
    // The seat quota "Sitzplätze" is drawn on by every type that sells a seat; one type also by a row cap quota.
    $seats = Quota::factory()->withCapacity(120)->consumed(44)->create();
    $early = RegistrationType::factory()->forEvent($summary->event_id)->create(['name' => 'Early']);
    $regular = RegistrationType::factory()->forEvent($summary->event_id)->create(['name' => 'Regular']);
    $rowType = RegistrationType::factory()->forEvent($summary->event_id)->create(['name' => 'Row']);
    $seats->registrationTypes()->attach([$early->id, $regular->id, $rowType->id]);
    $rowCap = Quota::factory()->withCapacity(50)->consumed(4)->create();
    $rowCap->registrationTypes()->attach($rowType->id);
    Registration::factory()->forType($early)->count(30)->confirmed()->create();
    Registration::factory()->forType($regular)->count(10)->confirmed()->create();
    Registration::factory()->forType($rowType)->count(4)->confirmed()->create();
    // Invite-only, sale ended, 1 EUR net, `grants: []`, on no quota, with one approved registration (the type cannot be deleted).
    $test = RegistrationType::factory()->forEvent($summary->event_id)->inviteOnly()->create([
        'name' => 'test',
        'grants' => [],
        'sales_end' => Carbon::now()->subWeek(),
    ]);
    Registration::factory()->forType($test)->approved()->create();

    $figures = app(EventCapacity::class)->forEvent((string) $brand->getKey(), $summary->event_id);
    $statsRow = (new TicketStatsBlock)->resolve([
        'eventId' => $summary->event_id,
        'mode' => 'event',
        'registrationTypeIds' => [],
        'display' => 'numbers',
        'fewLeftThreshold' => 10,
        'label' => null,
    ])['rows'][0];

    // 44 of the 120 seats: the test type's registration is no seat, and its missing quota is no missing ceiling.
    expect($figures)->not->toBeNull()
        ->and($figures->taken)->toBe($statsRow['sold'])->toBe(44)
        ->and($figures->total)->toBe($statsRow['total'])->toBe(120)
        ->and($figures->percentTaken())->toBe(36);
});

it('gives no figures for an event whose types all take no place', function (): void {
    $brand = $this->withBrand();
    $summary = eventCapacitySummary();
    $test = RegistrationType::factory()->forEvent($summary->event_id)->create(['name' => 'test', 'grants' => []]);
    Registration::factory()->forType($test)->approved()->create();

    expect(app(EventCapacity::class)->forEvent((string) $brand->getKey(), $summary->event_id))->toBeNull();
});

it('still gives no figures when a type that grants an admission draws on no quota, next to a grantless one', function (): void {
    $brand = $this->withBrand();
    $summary = eventCapacitySummary();
    eventCapacityType($summary, capacity: 50, consumed: 5, sold: 5);
    eventCapacityType($summary, capacity: null, consumed: 0, sold: 2);
    RegistrationType::factory()->forEvent($summary->event_id)->create(['name' => 'test', 'grants' => []]);

    expect(app(EventCapacity::class)->forEvent((string) $brand->getKey(), $summary->event_id))->toBeNull();
});

it('gives no figures when the quotas can sell nothing at all', function (): void {
    $brand = $this->withBrand();
    $summary = eventCapacitySummary();
    // Capacity 5 with every place blocked: a total of zero, which is no ceiling to draw.
    eventCapacityType($summary, capacity: 5, consumed: 5, sold: 0);

    expect(app(EventCapacity::class)->forEvent((string) $brand->getKey(), $summary->event_id))->toBeNull();
});

it('gives no figures for an event of another brand', function (): void {
    $brand = $this->withBrand();
    $summary = eventCapacitySummary();
    eventCapacityType($summary, capacity: 50, consumed: 5, sold: 5);

    $other = Brand::factory()->withDomain('other-capacity.test')->create();

    expect(app(EventCapacity::class)->forEvent((string) $other->getKey(), $summary->event_id))->toBeNull()
        ->and(app(EventCapacity::class)->forEvent((string) $brand->getKey(), $summary->event_id))->not->toBeNull();
});

it('puts the same figure on the event hero and on the ticket-stats block of one page', function (): void {
    $this->withBrand();
    $event = Event::factory()->published()->create();
    // A factory event fires no projection: the listed summary is written by hand.
    eventCapacitySummary(['event_id' => $event->getKey(), 'name' => $event->name, 'slug' => $event->slug]);
    $type = RegistrationType::factory()->forEvent($event->getKey())->create(['name' => 'Weekend']);
    Registration::factory()->forType($type)->count(7)->confirmed()->create();
    $quota = Quota::factory()->withCapacity(30)->consumed(7)->create();
    $quota->registrationTypes()->attach($type->id);

    StaticPage::factory()->published()->create([
        'slug' => 'capacity',
        'blocks' => [
            ['type' => 'event-hero', 'data' => ['eventId' => $event->getKey(), 'showCapacity' => true]],
            ['type' => 'ticket-stats', 'data' => ['eventId' => $event->getKey(), 'mode' => 'event', 'registrationTypeIds' => [], 'display' => 'numbers', 'fewLeftThreshold' => 10, 'label' => null]],
        ],
    ]);

    $this->get('/pages/capacity')
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('blocks.0.component', 'event/blocks/EventHeroBlock')
            // 7 of 30 seats: 23.3 % rounds down to 23.
            ->where('blocks.0.props.capacityPercent', 23)
            ->where('blocks.1.props.rows.0.sold', 7)
            ->where('blocks.1.props.rows.0.total', 30));
});
