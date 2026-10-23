<?php

declare(strict_types=1);

use Illuminate\Support\Str;
use Konventix\Platform\Sales\EventCapacity;
use Konventix\Platform\Sales\EventCapacityFigures;
use Konventix\Platform\Sales\NoEventCapacity;

/**
 * Platform's `Sales\EventCapacity` (D-EVT-16, #623): Platform owns the
 * contract and binds only the default; Registration binds the real one, and
 * its `bind()` wins over this `singletonIf()` whichever order the two
 * providers register in. The default fails closed — no event has figures, so
 * the event hero draws no capacity bar without Registration.
 */
it('knows the capacity of no event when nobody binds the contract', function (): void {
    expect((new NoEventCapacity)->forEvent((string) Str::ulid(), (string) Str::ulid()))->toBeNull();
});

it('is the binding Registration replaces, never the one the application resolves', function (): void {
    expect(app(EventCapacity::class))->not->toBeInstanceOf(NoEventCapacity::class);
});

it('reads the share taken as a whole percent, rounded down — only a full house reads 100', function (int $taken, int $total, int $percent): void {
    expect((new EventCapacityFigures(taken: $taken, total: $total))->percentTaken())->toBe($percent);
})->with([
    'nothing taken' => [0, 40, 0],
    'a third' => [1, 3, 33],
    'two thirds round down' => [2, 3, 66],
    'three quarters' => [73, 100, 73],
    'one seat short rounds down, not up' => [199, 200, 99],
    'a seat short of a thousand' => [999, 1000, 99],
    'every seat taken' => [200, 200, 100],
    'overbooked is capped' => [250, 200, 100],
    'a negative count reads empty' => [-3, 10, 0],
]);

it('divides by nothing when a breached contract hands over a zero total', function (): void {
    expect((new EventCapacityFigures(taken: 5, total: 0))->percentTaken())->toBe(0);
});
