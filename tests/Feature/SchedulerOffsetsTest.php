<?php

declare(strict_types=1);

use Illuminate\Console\Scheduling\Schedule;

it('offsets the fifteen minute sweeps from each other and from the five minute jobs', function (): void {
    $events = collect(app(Schedule::class)->events());
    $minutes = fn (string $command): array => array_map('intval', explode(',', explode(' ', (string) $events
        ->first(fn ($e): bool => str_contains((string) $e->command, $command))->expression)[0]));

    $carts = $minutes('commerce:expire-carts');
    $orders = $minutes('commerce:expire-registration-orders');
    $waitlist = $minutes('registration:expire-waitlist-offers');
    $pickups = $minutes('commerce:remind-pickups');
    $rowReminders = $minutes('resources:remind-row-seats');

    expect($carts)->toBe([3, 18, 33, 48])
        ->and($orders)->toBe([8, 23, 38, 53])
        ->and($waitlist)->toBe([13, 28, 43, 58])
        // F5c: the pickup reminder sweep takes the next free offsets.
        ->and($pickups)->toBe([11, 26, 41, 56])
        // #614: the row-seat reminder sweep takes the next free ones.
        ->and($rowReminders)->toBe([6, 21, 36, 51]);

    foreach ([...$carts, ...$orders, ...$waitlist, ...$pickups, ...$rowReminders] as $minute) {
        expect($minute % 5)->not->toBe(0);
    }
});
