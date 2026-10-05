<?php

declare(strict_types=1);

use Illuminate\Console\Scheduling\Schedule;
use Konventix\Content\Enums\PublicationState;
use Konventix\Content\Models\ContentEntry;

/**
 * A scheduled news entry or page goes live at its moment (ruling CN9):
 * `content:publish-scheduled` runs every minute and dispatches
 * `PublishScheduledEntries` as `content:scheduled-publish`.
 */
it('runs the scheduled publish every minute, without overlapping', function (): void {
    $events = collect(app(Schedule::class)->events())
        ->filter(fn ($event): bool => str_contains($event->command ?? '', 'content:publish-scheduled'));

    expect($events)->toHaveCount(1)
        ->and($events->first()->expression)->toBe('* * * * *')
        ->and($events->first()->withoutOverlapping)->toBeTrue();
});

it('publishes the entries whose moment has come and leaves the rest scheduled', function (): void {
    $this->withBrand();
    $due = ContentEntry::factory()->create(['state' => PublicationState::Scheduled, 'published_at' => now()->subMinute()]);
    $later = ContentEntry::factory()->create(['state' => PublicationState::Scheduled, 'published_at' => now()->addHour()]);

    $this->artisan('content:publish-scheduled')
        ->expectsOutputToContain('Published 1 scheduled entry(ies).')
        ->assertSuccessful();

    expect($due->fresh()->state)->toBe(PublicationState::Published)
        ->and($later->fresh()->state)->toBe(PublicationState::Scheduled);
});
