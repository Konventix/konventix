<?php

declare(strict_types=1);

use Illuminate\Support\Str;
use Konventix\Platform\Seating\NoSeatUnitLedger;
use Konventix\Platform\Seating\SeatUnitAdjustment;
use Konventix\Platform\Seating\SeatUnitLedger;

/**
 * Platform's `Seating\SeatUnitLedger` (#611, ADR-0090): Platform owns the
 * contract and binds only the default; Registration binds the real ledger,
 * and its `bind()` wins over this `singletonIf()` whichever order the two
 * providers register in. The default fails closed — a row move that cannot
 * correct the quota must not happen.
 */
it('refuses every adjustment when nobody binds the ledger', function (): void {
    $result = (new NoSeatUnitLedger)->adjust((string) Str::ulid(), (string) Str::ulid(), 10, (string) Str::ulid());

    expect($result->ok)->toBeFalse()
        ->and($result->refusal)->toBe(SeatUnitAdjustment::REFUSED_UNAVAILABLE)
        ->and($result->previousUnits)->toBeNull()
        ->and($result->seatUnits)->toBeNull();
});

it('is the binding Registration replaces, never the one the application resolves', function (): void {
    expect(app(SeatUnitLedger::class))->not->toBeInstanceOf(NoSeatUnitLedger::class);
});
