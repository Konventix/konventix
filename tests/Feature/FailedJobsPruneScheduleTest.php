<?php

declare(strict_types=1);

use Illuminate\Console\Scheduling\Schedule;

/**
 * Failed jobs may hold (encrypted) chat payloads; they are kept 14 days and
 * pruned daily (#430).
 */
test('failed jobs are pruned daily after fourteen days', function (): void {
    $event = collect(app(Schedule::class)->events())
        ->first(fn ($event): bool => str_contains((string) $event->command, 'queue:prune-failed'));

    expect($event)->not->toBeNull()
        ->and((string) $event->command)->toContain('--hours=336')
        ->and($event->expression)->toBe('0 0 * * *');
});
