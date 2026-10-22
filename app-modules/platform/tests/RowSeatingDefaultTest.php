<?php

declare(strict_types=1);

use Illuminate\Support\Str;
use Konventix\Platform\Seating\NoRowSeating;
use Konventix\Platform\Seating\RowHoldRequest;
use Konventix\Platform\Seating\RowSeating;

/**
 * Platform's `Seating\RowSeating` (#612, ADR-0090): Platform owns the
 * contract and binds only the default; Resources binds the real one, and its
 * `bind()` wins over this `singletonIf()` whichever order the two providers
 * register in. The default fails closed — no row is ever counted or taken,
 * so a row ticket without Resources is sold out.
 */
it('counts and takes no row when nobody binds the contract', function (): void {
    $seating = new NoRowSeating;

    expect($seating->fittingRows((string) Str::ulid(), (string) Str::ulid(), [(string) Str::ulid()], 6, 10))->toBe(0)
        ->and($seating->holdRow(new RowHoldRequest(
            brandId: (string) Str::ulid(),
            eventId: (string) Str::ulid(),
            registrationId: (string) Str::ulid(),
            registrantUserId: null,
            resourceTypeIds: [(string) Str::ulid()],
            minSeats: 6,
            maxSeats: 10,
        )))->toBeNull();
});

it('runs a hold on the clock only without approval', function (): void {
    $request = fn (bool $clocked, bool $awaitingApproval): RowHoldRequest => new RowHoldRequest(
        brandId: (string) Str::ulid(),
        eventId: (string) Str::ulid(),
        registrationId: (string) Str::ulid(),
        registrantUserId: null,
        resourceTypeIds: [],
        minSeats: 2,
        maxSeats: 4,
        clocked: $clocked,
        awaitingApproval: $awaitingApproval,
    );

    expect($request(true, false)->runsOnClock())->toBeTrue()
        ->and($request(true, true)->runsOnClock())->toBeFalse()
        ->and($request(false, false)->runsOnClock())->toBeFalse();
});

it('is the binding Resources replaces, never the one the application resolves', function (): void {
    expect(app(RowSeating::class))->not->toBeInstanceOf(NoRowSeating::class);
});
