<?php

declare(strict_types=1);

use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia;
use Konventix\Event\Blocks\EventHeroBlock;
use Konventix\Event\Data\Blocks\EventHeroBlockData;
use Konventix\Event\Models\Event;
use Konventix\Platform\Blocks\BlockCompositionRenderer;
use Konventix\Platform\Blocks\BlockRegistry;
use Konventix\Platform\Blocks\LimitsCacheTtl;
use Konventix\Platform\Blocks\ValidatesBlockComposition;
use Konventix\Platform\Blocks\ViewerIndependent;
use Konventix\Platform\Models\StaticPage;
use Konventix\Platform\Sales\EventCapacity;
use Konventix\Platform\Sales\EventCapacityFigures;
use Konventix\Platform\Sales\NoEventCapacity;

/**
 * The `event-hero` block's "Show capacity" switch (D-EVT-16, #623): off for
 * every block that predates it and for a new one, and when on the hero
 * carries the percentage of seats taken that Platform's `Sales\EventCapacity`
 * answers (Registration binds it; Event imports nothing of Registration).
 * Event's tests bind a recording stand-in, so what is pinned here is Event's
 * half: when it asks, what it makes of the answer.
 *
 * Helpers are prefixed: Pest helpers are process-global (.ai/rules/tests.md).
 */
function eventHeroCapacityFake(?EventCapacityFigures $figures): object
{
    $fake = new class($figures) implements EventCapacity
    {
        /** @var list<array{string, string}> */
        public array $asked = [];

        public function __construct(private readonly ?EventCapacityFigures $figures) {}

        public function forEvent(string $brandId, string $eventId): ?EventCapacityFigures
        {
            $this->asked[] = [$brandId, $eventId];

            return $this->figures;
        }
    };

    app()->instance(EventCapacity::class, $fake);

    return $fake;
}

/**
 * @param  array<string, mixed>  $extra
 * @return array<string, mixed>
 */
function eventHeroCapacityResolve(Event $event, array $extra = []): array
{
    return (new EventHeroBlock)->resolve(['eventId' => $event->getKey(), ...$extra]);
}

it('reads a stored block without the switch as off — it resolves, validates and saves as false', function (): void {
    $this->withBrand();
    $event = Event::factory()->published()->create();
    $oldPayload = ['eventId' => $event->getKey()];

    $validator = new class
    {
        use ValidatesBlockComposition;

        /** @return list<array{type: string, data: array<string, mixed>}> */
        public function run(array $blocks): array
        {
            return $this->validateBlocks(app(BlockRegistry::class), $blocks);
        }
    };

    expect(EventHeroBlockData::from($oldPayload)->showCapacity)->toBeFalse()
        ->and($validator->run([['type' => 'event-hero', 'data' => $oldPayload]]))
        ->toBe([['type' => 'event-hero', 'data' => ['eventId' => $event->getKey(), 'showCapacity' => false]]])
        ->and(eventHeroCapacityResolve($event, []))->toHaveKey('capacityPercent')
        ->and(eventHeroCapacityResolve($event, [])['capacityPercent'])->toBeNull()
        ->and((new EventHeroBlock)->defaultData())->toBe(['eventId' => '', 'showCapacity' => false]);
});

it('keeps the switch and refuses a value that is not a boolean', function (): void {
    $this->withBrand();
    $event = Event::factory()->published()->create();

    $validator = new class
    {
        use ValidatesBlockComposition;

        /** @return list<array{type: string, data: array<string, mixed>}> */
        public function run(array $blocks): array
        {
            return $this->validateBlocks(app(BlockRegistry::class), $blocks);
        }
    };

    expect($validator->run([['type' => 'event-hero', 'data' => ['eventId' => $event->getKey(), 'showCapacity' => true]]]))
        ->toBe([['type' => 'event-hero', 'data' => ['eventId' => $event->getKey(), 'showCapacity' => true]]]);

    expect(fn () => $validator->run([['type' => 'event-hero', 'data' => ['eventId' => $event->getKey(), 'showCapacity' => 'sometimes']]]))
        ->toThrow(fn (ValidationException $e) => expect($e->errors())->toHaveKey('blocks.0.data.showCapacity'));
});

it('asks nothing and draws no bar while the switch is off', function (): void {
    $this->withBrand();
    $event = Event::factory()->published()->create();
    $fake = eventHeroCapacityFake(new EventCapacityFigures(taken: 73, total: 100));

    expect(eventHeroCapacityResolve($event)['capacityPercent'])->toBeNull()
        ->and(eventHeroCapacityResolve($event, ['showCapacity' => false])['capacityPercent'])->toBeNull()
        ->and($fake->asked)->toBe([]);
});

it('runs no statistics query for a hero with the switch off, even with Registration bound', function (): void {
    $this->withBrand();
    $event = Event::factory()->published()->create();

    // Warm the brand's own reads, then measure the resolve alone.
    eventHeroCapacityResolve($event);
    $queries = queryBudgetQueries(fn () => eventHeroCapacityResolve($event));

    $asksRegistration = fn (string $query): bool => str_contains($query, 'registration');

    expect(array_filter($queries, $asksRegistration))->toBe([]);

    // The control: with the switch on, the same resolve does reach Registration's tables.
    $queries = queryBudgetQueries(fn () => eventHeroCapacityResolve($event, ['showCapacity' => true]));

    expect(array_filter($queries, $asksRegistration))->not->toBe([]);
});

it('carries the percentage of seats taken when the switch is on', function (): void {
    $brand = $this->withBrand();
    $event = Event::factory()->published()->create();
    $fake = eventHeroCapacityFake(new EventCapacityFigures(taken: 73, total: 100));

    $props = eventHeroCapacityResolve($event, ['showCapacity' => true]);

    expect($props['capacityPercent'])->toBe(73)
        ->and($props['found'])->toBeTrue()
        ->and($fake->asked)->toBe([[(string) $brand->getKey(), (string) $event->getKey()]]);
});

it('rounds down and caps at a full bar, so only a full house reads 100', function (int $taken, int $total, int $percent): void {
    $this->withBrand();
    $event = Event::factory()->published()->create();
    eventHeroCapacityFake(new EventCapacityFigures(taken: $taken, total: $total));

    expect(eventHeroCapacityResolve($event, ['showCapacity' => true])['capacityPercent'])->toBe($percent);
})->with([
    'one seat short of 200' => [199, 200, 99],
    'a third' => [1, 3, 33],
    'sold out' => [200, 200, 100],
    'overbooked' => [230, 200, 100],
    'empty' => [0, 200, 0],
]);

it('draws no bar when the contract has no figures — no ceiling, not listed, no types, or no Registration', function (): void {
    $this->withBrand();
    $event = Event::factory()->published()->create();
    $fake = eventHeroCapacityFake(null);

    expect(eventHeroCapacityResolve($event, ['showCapacity' => true])['capacityPercent'])->toBeNull()
        ->and($fake->asked)->toHaveCount(1);

    // An instance without Registration keeps Platform's default, which knows nothing.
    app()->instance(EventCapacity::class, new NoEventCapacity);

    expect(eventHeroCapacityResolve($event, ['showCapacity' => true])['capacityPercent'])->toBeNull();
});

it('asks nothing for an event that does not resolve', function (): void {
    $this->withBrand();
    $fake = eventHeroCapacityFake(new EventCapacityFigures(taken: 5, total: 10));

    $props = (new EventHeroBlock)->resolve(['eventId' => (string) Str::ulid(), 'showCapacity' => true]);

    expect($props['found'])->toBeFalse()
        ->and($props['capacityPercent'])->toBeNull()
        ->and($fake->asked)->toBe([]);
});

it('stays viewer-independent and shares the figure through the composition cache', function (): void {
    $brand = $this->withBrand();
    $event = Event::factory()->published()->create();
    $fake = eventHeroCapacityFake(new EventCapacityFigures(taken: 40, total: 100));
    $blocks = [['type' => 'event-hero', 'data' => ['eventId' => $event->getKey(), 'showCapacity' => true]]];
    $renderer = app(BlockCompositionRenderer::class);

    $first = $renderer->renderCached($brand->getKey(), $blocks);
    $second = $renderer->renderCached($brand->getKey(), $blocks);

    // The block does not flip at a known moment, so it does not shorten any cache.
    expect(app(BlockRegistry::class)->all()['event-hero'])->toBeInstanceOf(ViewerIndependent::class)
        ->and(app(BlockRegistry::class)->all()['event-hero'])->not->toBeInstanceOf(LimitsCacheTtl::class)
        ->and($first[0]['props']['capacityPercent'])->toBe(40)
        ->and($second[0]['props']['capacityPercent'])->toBe(40)
        ->and($fake->asked)->toHaveCount(1);
});

it('reaches the static page with the percentage, and without it while the switch is off', function (): void {
    $this->withBrand();
    $event = Event::factory()->published()->create(['name' => 'Capacity Con']);
    eventHeroCapacityFake(new EventCapacityFigures(taken: 3, total: 4));

    StaticPage::factory()->published()->create([
        'slug' => 'capacity',
        'blocks' => [
            ['type' => 'event-hero', 'data' => ['eventId' => $event->getKey(), 'showCapacity' => true]],
            ['type' => 'event-hero', 'data' => ['eventId' => $event->getKey()]],
        ],
    ]);

    $this->get('/pages/capacity')
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('blocks.0.component', 'event/blocks/EventHeroBlock')
            ->where('blocks.0.props.capacityPercent', 75)
            ->where('blocks.1.props.capacityPercent', null));
});
