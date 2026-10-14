<?php

declare(strict_types=1);

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Konventix\Content\Actions\PublishEntry;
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

it('publishes an entry long past due silently and announces one that is only just due', function (): void {
    Event::fake([ContentEntryPublished::class, AnnouncementPublished::class]);
    $this->withBrand();
    $stale = ContentEntry::factory()->announcement()->create(['state' => PublicationState::Scheduled, 'published_at' => now()->subDays(2)]);
    $fresh = ContentEntry::factory()->announcement()->create(['state' => PublicationState::Scheduled, 'published_at' => now()->subMinute()]);

    $promoted = app(PublishScheduledEntries::class)->handle();

    // Both are live: the operator scheduled them.
    expect($promoted)->toBe(2)
        ->and($stale->fresh()->state)->toBe(PublicationState::Published)
        ->and($fresh->fresh()->state)->toBe(PublicationState::Published);

    // Only the fresh one is announced: no wave for a backlog (a scheduler
    // that never ran before this release must not mail old news).
    Event::assertDispatched(AnnouncementPublished::class, 1);
    Event::assertDispatched(AnnouncementPublished::class, fn (AnnouncementPublished $event): bool => $event->entryId === $fresh->id);
    Event::assertNotDispatched(AnnouncementPublished::class, fn (AnnouncementPublished $event): bool => $event->entryId === $stale->id);
});

it('logs one info line per silent publish, with the id and no content', function (): void {
    Log::spy();
    $this->withBrand();
    $stale = ContentEntry::factory()->announcement()->create(['title' => 'Stale secret title', 'state' => PublicationState::Scheduled, 'published_at' => now()->subDays(2)]);

    app(PublishScheduledEntries::class)->handle();

    Log::shouldHaveReceived('info')
        ->once()
        ->withArgs(fn (string $message, array $context = []): bool => ($context['entry_id'] ?? null) === $stale->id
            && ! str_contains($message.json_encode($context), 'Stale secret title'));
});

it('keeps the editor\'s "do not notify" until a scheduled announcement goes live', function (): void {
    Event::fake([ContentEntryPublished::class, AnnouncementPublished::class]);
    $this->withBrand();
    $silent = ContentEntry::factory()->announcement()->create();
    $loud = ContentEntry::factory()->announcement()->create();

    app(PublishEntry::class)->handle($silent, now()->addMinutes(5), notify: false);
    app(PublishEntry::class)->handle($loud, now()->addMinutes(5));
    expect($silent->fresh()->state)->toBe(PublicationState::Scheduled);
    Event::assertNotDispatched(AnnouncementPublished::class);

    $this->travel(6)->minutes();
    app(PublishScheduledEntries::class)->handle();

    Event::assertDispatched(AnnouncementPublished::class, 1);
    Event::assertDispatched(AnnouncementPublished::class, fn (AnnouncementPublished $event): bool => $event->entryId === $loud->id);
});
