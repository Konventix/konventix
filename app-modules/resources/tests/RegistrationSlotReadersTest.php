<?php

declare(strict_types=1);

use Illuminate\Support\Str;
use Konventix\Resources\Models\ResourceType;
use Konventix\Resources\Support\BuildRegistrationSeatCard;
use Konventix\Resources\Support\SeatingCategoryOptions;

/**
 * R18 (addendum §1, Task 5): the readers behind the registration page's slots
 * carry no capability — they render under the authority of the page that
 * hosts them — so nobody is signed in here and they still answer, under the
 * ambient brand the host set.
 */
it('reads the type editor\'s categories with their bookable places, signed out', function (): void {
    $brand = $this->withBrand();
    $eventId = seatingEventWindow($brand);
    $type = ResourceType::factory()->forEvent($eventId)->create(['name' => 'Standard']);
    seatingPublishedPlan($eventId, $type, 3);

    $options = app(SeatingCategoryOptions::class)->forTypeEditor($eventId);

    expect($options['categories'])->toHaveCount(1)
        ->and($options['categories'][0]['id'])->toBe($type->getKey())
        ->and($options['categories'][0]['bookablePlaces'])->toBe(3);
});

it('reads the quota form\'s categories of every event of the brand with the event name, signed out', function (): void {
    $brand = $this->withBrand();
    $first = seatingEventWindow($brand, 'First Event');
    $second = seatingEventWindow($brand, 'Second Event');
    ResourceType::factory()->forEvent($first)->create(['name' => 'Alpha']);
    ResourceType::factory()->forEvent($second)->create(['name' => 'Beta']);

    $options = app(SeatingCategoryOptions::class)->forQuotaForm();

    expect(collect($options['categories'])->pluck('name')->all())->toBe(['Alpha', 'Beta'])
        ->and(collect($options['categories'])->pluck('eventName')->all())->toBe(['First Event', 'Second Event']);
});

it('answers no card for a registration without a live seat claim', function (): void {
    $brand = $this->withBrand();

    expect(app(BuildRegistrationSeatCard::class)->handle((string) Str::ulid(), $brand->getKey()))->toBeNull();
});
