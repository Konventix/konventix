<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Konventix\Agenda\Events\AgendaItemAnnounced;
use Konventix\Agenda\Events\AgendaItemCancelled;
use Konventix\Agenda\Events\AgendaItemPublished;
use Konventix\Agenda\Events\AgendaItemRescheduled;
use Konventix\Competition\Actions\AnnounceProjectedEnd;
use Konventix\Competition\Board\Events\BoardInputChanged;
use Konventix\Competition\Enums\PauseKind;
use Konventix\Competition\Models\CompetitionPause;

function agendaPauseOf(string $itemId): ?CompetitionPause
{
    return CompetitionPause::withoutBrandScope()->where('agenda_item_id', $itemId)->first();
}

it('projects a published flagged item, moves it on reschedule and drops it on cancel — Competition off', function (): void {
    // No activateModule(): the projection is ungated (#331 precedent).
    $brand = $this->withBrand();
    $itemId = (string) Str::ulid();
    $eventId = (string) Str::ulid();

    event(new AgendaItemPublished($itemId, $eventId, $brand->getKey(), 'Quiz', '2026-11-21T19:00:00+00:00', '2026-11-21T20:00:00+00:00', 'stop', null));

    expect(agendaPauseOf($itemId)?->kind)->toBe(PauseKind::Stop)
        ->and(agendaPauseOf($itemId)?->label)->toBe('Quiz')
        ->and(agendaPauseOf($itemId)?->event_id)->toBe($eventId);

    event(new AgendaItemRescheduled($itemId, $eventId, $brand->getKey(), '2026-11-21T20:00:00+00:00', '2026-11-21T21:30:00+00:00', 'slow', 0.5, 'Quiz'));

    expect(agendaPauseOf($itemId)?->kind)->toBe(PauseKind::Slow)
        ->and((float) agendaPauseOf($itemId)?->slow_factor)->toBe(0.5)
        ->and(agendaPauseOf($itemId)?->ends_at->toIso8601String())->toBe('2026-11-21T21:30:00+00:00');

    event(new AgendaItemCancelled($itemId, $eventId, $brand->getKey(), 'Rain'));

    expect(agendaPauseOf($itemId))->toBeNull();
});

it('drops the pause when the flag is cleared and ignores unflagged or open-ended items', function (): void {
    $brand = $this->withBrand();
    $itemId = (string) Str::ulid();
    $eventId = (string) Str::ulid();

    event(new AgendaItemPublished($itemId, $eventId, $brand->getKey(), 'Night', '2026-11-21T01:00:00+00:00', '2026-11-21T08:00:00+00:00', 'slow', 0.3));
    event(new AgendaItemRescheduled($itemId, $eventId, $brand->getKey(), '2026-11-21T01:00:00+00:00', '2026-11-21T08:00:00+00:00', null, null, 'Night'));

    expect(agendaPauseOf($itemId))->toBeNull();

    event(new AgendaItemPublished((string) Str::ulid(), $eventId, $brand->getKey(), 'Talk', '2026-11-21T15:00:00+00:00', '2026-11-21T16:00:00+00:00'));
    event(new AgendaItemPublished((string) Str::ulid(), $eventId, $brand->getKey(), 'Open end', '2026-11-21T15:00:00+00:00', null, 'stop', null));

    expect(CompetitionPause::withoutBrandScope()->count())->toBe(0);
});

/**
 * Final review, M3: `changed()` runs the re-announce synchronously, inside
 * the same request that just saved Agenda's item — a failure in
 * `CompetitionTimeline` (slice 2's I3 already wraps its own shape in the
 * tick) must not surface there as a 500, nor abort `agenda:announce-items`
 * partway through a backfill. The pause write and `BoardInputChanged` stay
 * unconditional; only the projection that follows them is allowed to fail
 * quietly.
 */
it('reports a Competition failure while re-announcing instead of failing Agenda\'s save', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('competition');
    $itemId = (string) Str::ulid();
    $eventId = (string) Str::ulid();

    Event::fake([BoardInputChanged::class]);

    app()->bind(AnnounceProjectedEnd::class, fn () => new class
    {
        public function forEvent(string $brandId, string $eventId, bool $onlyOnDrift = false): int
        {
            throw new RuntimeException('boom');
        }
    });

    event(new AgendaItemPublished($itemId, $eventId, $brand->getKey(), 'Quiz', '2026-11-21T19:00:00+00:00', '2026-11-21T20:00:00+00:00', 'stop', null));

    // The pause was written and the board was told, despite the projection
    // blowing up right after.
    expect(agendaPauseOf($itemId)?->kind)->toBe(PauseKind::Stop);
    Event::assertDispatched(BoardInputChanged::class, fn (BoardInputChanged $e): bool => $e->eventId === $eventId);
});

it('backfills from the announcement and forgets an unpublished item', function (): void {
    $brand = $this->withBrand();
    $itemId = (string) Str::ulid();
    $eventId = (string) Str::ulid();

    event(new AgendaItemAnnounced($itemId, $eventId, $brand->getKey(), 'Quiz', '2026-11-21T19:00:00+00:00', '2026-11-21T20:00:00+00:00', 'stop', null, true));
    expect(agendaPauseOf($itemId))->not->toBeNull();

    event(new AgendaItemAnnounced($itemId, $eventId, $brand->getKey(), 'Quiz', '2026-11-21T19:00:00+00:00', '2026-11-21T20:00:00+00:00', 'stop', null, false));
    expect(agendaPauseOf($itemId))->toBeNull();
});
