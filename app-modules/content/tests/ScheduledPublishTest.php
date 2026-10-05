<?php

declare(strict_types=1);

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Konventix\Content\Actions\PublishScheduledEntries;
use Konventix\Content\Enums\PublicationState;
use Konventix\Content\Events\AnnouncementPublished;
use Konventix\Content\Events\ContentEntryPublished;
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
        ->and($events->first()->withoutOverlapping)->toBeTrue()
        // A ten-minute mutex, not the default day: a run killed mid-way (OOM,
        // pod eviction) must not hold every later minute's run back until
        // tomorrow, the way competition:board-tick's does not.
        ->and($events->first()->expiresAt)->toBe(10);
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

it('does not announce an entry a person published by hand between the select and the promote', function (): void {
    Event::fake([ContentEntryPublished::class, AnnouncementPublished::class]);
    $this->withBrand();
    $entry = ContentEntry::factory()->announcement()->create(['state' => PublicationState::Scheduled, 'published_at' => now()->subMinute()]);

    // The candidate list is read first; the manual publish lands before the
    // row is promoted. The promote must re-read the row and find it live.
    $raced = false;
    ContentEntry::retrieved(function (ContentEntry $row) use ($entry, &$raced): void {
        if ($raced || $row->getKey() !== $entry->getKey() || $row->state !== PublicationState::Scheduled) {
            return;
        }
        $raced = true;
        DB::table('content_entries')->where('id', $entry->getKey())->update(['state' => PublicationState::Published->value]);
    });

    $promoted = app(PublishScheduledEntries::class)->handle();

    expect($promoted)->toBe(0);
    Event::assertNotDispatched(ContentEntryPublished::class);
    Event::assertNotDispatched(AnnouncementPublished::class);
});
