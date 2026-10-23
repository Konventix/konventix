<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Konventix\Platform\Models\Brand;
use Konventix\Resources\Enums\BookingState;
use Konventix\Resources\Enums\ClaimState;
use Konventix\Resources\Models\ResourceBooking;
use Konventix\Resources\Models\ResourceClaim;
use Konventix\Resources\Models\ResourceType;

/**
 * The concurrency half of the seat picker (seating design §11, optional):
 * Pest is single-threaded and cannot make two picks actually race, so
 * `resources:probe-seat-race` spawns real processes and this test runs it,
 * the way `InvoiceNumberingProbeTest` runs `commerce:probe-invoice-numbering`.
 */
beforeEach(function (): void {
    // Leave RefreshDatabase's transaction so the children, on their own PDO
    // handles, see the rows this test creates (.ai/rules/tests.md).
    DB::rollBack();
});

afterEach(function (): void {
    RefreshDatabaseState::$migrated = false;
});

it('proves that parallel picks of one place have exactly one winner', function (): void {
    // A fresh brand, not TestCase's cached $this->testBrand: that one was
    // created in setUp(), inside the transaction the beforeEach above just
    // rolled back, so $this->withBrand() alone would hand back a Brand
    // whose row no longer exists (the same trap InvoiceNumberingProbeTest's
    // plain Brand::factory()->create() sidesteps).
    $brand = $this->withBrand(Brand::factory()->create());
    $eventId = (string) Str::ulid();
    seatingWindow($eventId, $brand->id);
    $type = ResourceType::factory()->forEvent($eventId)->create();
    $place = seatingPlaceRow(seatingPlan($eventId, ['published_at' => now()]), $type, 'R-01');

    $exit = Artisan::call('resources:probe-seat-race', [
        'place' => $place->id,
        '--workers' => 3,
    ]);

    expect($exit)->toBe(0)
        ->and(Artisan::output())->toContain('exactly one winner');

    // Without --keep the probe cleans up: the winner's booking is released
    // and the probe claims are closed.
    expect(ResourceBooking::withoutBrandScope()->where('resource_id', $place->id)->where('state', BookingState::Confirmed->value)->count())->toBe(0)
        ->and(ResourceBooking::withoutBrandScope()->where('resource_id', $place->id)->where('state', BookingState::Released->value)->count())->toBe(1)
        ->and(ResourceClaim::withoutBrandScope()->where('event_id', $eventId)->where('state', ClaimState::Released->value)->count())->toBe(3);
});

it('proves that row tickets racing single picks for one row end with the whole row or none of it', function (): void {
    // ADR-0090 point 5, design §6.6: four row takers and two singles at the
    // same instant — exactly one row winner with every place and no single
    // winner, or no row winner; never a place twice, never part of a row.
    $brand = $this->withBrand(Brand::factory()->create());
    $eventId = (string) Str::ulid();
    seatingWindow($eventId, $brand->id);
    $type = ResourceType::factory()->forEvent($eventId)->create();
    $row = seatingRowOfPlaces(seatingPlan($eventId, ['published_at' => now()]), $type, 6, 'Reihe 1');

    $exit = Artisan::call('resources:probe-seat-race', [
        '--row' => $row['row']->id,
        '--workers' => 4,
        '--singles' => 2,
    ]);
    $output = Artisan::output();

    expect($exit)->toBe(0, $output)
        ->and($output)->toContain('at most one row winner')
        ->and($output)->toContain('no place booked twice')
        ->and($output)->toContain('no partial row')
        ->and($output)->not->toContain('FAILED');

    // Without --keep the probe gives every place back and closes its claims.
    expect(ResourceBooking::withoutBrandScope()->whereIn('resource_id', collect($row['places'])->pluck('id'))->whereIn('state', BookingState::occupyingValues())->count())->toBe(0)
        ->and(ResourceClaim::withoutBrandScope()->where('event_id', $eventId)->where('state', '!=', ClaimState::Released->value)->count())->toBe(0);
});

it('refuses to race for a row that is not empty', function (): void {
    $brand = $this->withBrand(Brand::factory()->create());
    $eventId = (string) Str::ulid();
    seatingWindow($eventId, $brand->id);
    $type = ResourceType::factory()->forEvent($eventId)->create();
    $row = seatingRowOfPlaces(seatingPlan($eventId, ['published_at' => now()]), $type, 3, 'Reihe 1');
    seatingOccupy($row['places'][1]);

    expect(Artisan::call('resources:probe-seat-race', ['--row' => $row['row']->id, '--workers' => 1, '--singles' => 0]))->not->toBe(0)
        ->and(Artisan::output())->toContain('not empty');
});

it('fails loudly for a place that does not exist', function (): void {
    $exit = Artisan::call('resources:probe-seat-race', [
        'place' => '01JZZZZZZZZZZZZZZZZZZZZZZZ',
        '--workers' => 1,
    ]);

    expect($exit)->not->toBe(0)
        ->and(ResourceClaim::withoutBrandScope()->count())->toBe(0);
});
