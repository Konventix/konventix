<?php

declare(strict_types=1);

use Illuminate\Support\Str;
use Konventix\Agenda\Models\CompetitionEntry;
use Konventix\Agenda\Models\ProgrammeCompetition;
use Konventix\Agenda\Programme\ProgrammeEntry;
use Konventix\Competition\Events\CompetitionEndProjected;
use Konventix\Competition\Events\CompetitionRescheduled;

it('closes the open-ended block with the projected end and keeps it through a start move', function (): void {
    $brand = $this->withBrand();
    $eventId = (string) Str::ulid();
    $competitionId = agendaPublishedCompetition($brand, $eventId, ['startsAt' => '2026-11-20T18:00:00+00:00']);

    event(new CompetitionEndProjected($competitionId, $eventId, $brand->getKey(), '2026-11-20T22:00:00+00:00', '2026-11-20T22:30:00+00:00', now()->toIso8601String()));

    $row = ProgrammeCompetition::withoutBrandScope()->where('competition_id', $competitionId)->firstOrFail();
    expect($row->ends_at?->toIso8601String())->toBe('2026-11-20T22:30:00+00:00');

    event(new CompetitionRescheduled($competitionId, $eventId, $brand->getKey(), '2026-11-20T18:00:00+00:00', '2026-11-20T19:00:00+00:00', now()->toIso8601String()));

    $row->refresh();
    expect($row->starts_at?->toIso8601String())->toBe('2026-11-20T19:00:00+00:00')
        ->and($row->ends_at?->toIso8601String())->toBe('2026-11-20T22:30:00+00:00');

    $entry = CompetitionEntry::factory()->create(['event_id' => $eventId, 'competition_id' => $competitionId]);
    expect(ProgrammeEntry::ofCompetition($row, $entry, null)->endsAt?->toIso8601String())->toBe('2026-11-20T22:30:00+00:00')
        ->and(ProgrammeEntry::ofCompetition($row, $entry, null)->cell('Europe/Berlin', 1)->endsAt)->toBe('23:30');
});

it('ignores an end for a competition it never heard of', function (): void {
    $brand = $this->withBrand();

    event(new CompetitionEndProjected((string) Str::ulid(), (string) Str::ulid(), $brand->getKey(), null, '2026-11-20T22:30:00+00:00', now()->toIso8601String()));

    expect(ProgrammeCompetition::withoutBrandScope()->count())->toBe(0);
});

/**
 * P3 (board design §14, slice 2) means a start move is always followed by a
 * fresh `CompetitionEndProjected` for the new timeline — but the two events
 * are not one transaction, so a stale end computed under the old start can
 * still arrive after the move lands. The guard makes sure the programme
 * never shows an end earlier than the block's own start while that is in
 * flight: it keeps the old end rather than overwrite it with one that would
 * violate the invariant, and the fresh end that follows brings the block
 * current again.
 */
it('ignores a projected end earlier than the block\'s own start, and keeps the later one honest', function (): void {
    $brand = $this->withBrand();
    $eventId = (string) Str::ulid();
    $competitionId = agendaPublishedCompetition($brand, $eventId, ['startsAt' => '2026-11-20T18:00:00+00:00']);

    event(new CompetitionEndProjected($competitionId, $eventId, $brand->getKey(), null, '2026-11-20T22:00:00+00:00', now()->toIso8601String()));

    // The start jumps well past the end just projected.
    event(new CompetitionRescheduled($competitionId, $eventId, $brand->getKey(), '2026-11-20T18:00:00+00:00', '2026-11-21T09:00:00+00:00', now()->toIso8601String()));

    $row = ProgrammeCompetition::withoutBrandScope()->where('competition_id', $competitionId)->firstOrFail();

    // Final review, M1: the reschedule itself already nulled the stored end
    // rather than leave it standing before the block's new start — the
    // inverted state (a 20.11 22:00 end before a 21.11 09:00 start) a start
    // move used to leave behind whenever nothing else happened to
    // re-announce a fresh one.
    expect($row->ends_at)->toBeNull();

    // A stale end, still earlier than the new start, arrives late: ignored.
    event(new CompetitionEndProjected($competitionId, $eventId, $brand->getKey(), null, '2026-11-21T08:00:00+00:00', now()->toIso8601String()));
    $row->refresh();
    expect($row->ends_at)->toBeNull();

    // The fresh end P3 re-announces for the new start lands after it.
    event(new CompetitionEndProjected($competitionId, $eventId, $brand->getKey(), null, '2026-11-21T10:00:00+00:00', now()->toIso8601String()));
    $row->refresh();

    expect($row->starts_at?->toIso8601String())->toBe('2026-11-21T09:00:00+00:00')
        ->and($row->ends_at?->toIso8601String())->toBe('2026-11-21T10:00:00+00:00')
        ->and($row->ends_at->greaterThanOrEqualTo($row->starts_at))->toBeTrue();
});

/**
 * Final review, M1, the dedicated case: a start move that stays short of the
 * stored end keeps it, and one that reaches or passes it clears it rather
 * than leave a block that reads as closing before it opens.
 */
it('clears the stored end only once a start move reaches or passes it', function (): void {
    $brand = $this->withBrand();
    $eventId = (string) Str::ulid();
    $competitionId = agendaPublishedCompetition($brand, $eventId, ['startsAt' => '2026-11-20T18:00:00+00:00']);

    event(new CompetitionEndProjected($competitionId, $eventId, $brand->getKey(), null, '2026-11-20T22:00:00+00:00', now()->toIso8601String()));
    $row = ProgrammeCompetition::withoutBrandScope()->where('competition_id', $competitionId)->firstOrFail();

    // Still short of the end: kept.
    event(new CompetitionRescheduled($competitionId, $eventId, $brand->getKey(), '2026-11-20T18:00:00+00:00', '2026-11-20T19:00:00+00:00', now()->toIso8601String()));
    $row->refresh();
    expect($row->ends_at?->toIso8601String())->toBe('2026-11-20T22:00:00+00:00');

    // The new start lands exactly on the stored end — "at or after" clears it.
    event(new CompetitionRescheduled($competitionId, $eventId, $brand->getKey(), '2026-11-20T19:00:00+00:00', '2026-11-20T22:00:00+00:00', now()->toIso8601String()));
    $row->refresh();
    expect($row->starts_at?->toIso8601String())->toBe('2026-11-20T22:00:00+00:00')
        ->and($row->ends_at)->toBeNull();
});

/**
 * Final review, M4: an unrounded projected end ("22:37") reads oddly on a
 * public grid built from wall-clock rows — rounding happens on the way to
 * the grid (`ProgrammeEntry::ofCompetition`), never on the stored `ends_at`,
 * so a later comparison against that column (the stale-end guard above, a
 * drift check) still reasons about the instant Competition actually told.
 */
it('rounds the projected end up to the next five minutes on the way to the grid, and leaves an exact one alone', function (): void {
    $brand = $this->withBrand();
    $eventId = (string) Str::ulid();
    $competitionId = agendaPublishedCompetition($brand, $eventId, ['startsAt' => '2026-11-20T18:00:00+00:00']);
    $entry = CompetitionEntry::factory()->create(['event_id' => $eventId, 'competition_id' => $competitionId]);

    event(new CompetitionEndProjected($competitionId, $eventId, $brand->getKey(), null, '2026-11-20T22:37:12+00:00', now()->toIso8601String()));
    $row = ProgrammeCompetition::withoutBrandScope()->where('competition_id', $competitionId)->firstOrFail();

    // Stored exactly as announced — the rounding is only on the way out.
    expect($row->ends_at?->toIso8601String())->toBe('2026-11-20T22:37:12+00:00');

    expect(ProgrammeEntry::ofCompetition($row, $entry, null)->endsAt?->toIso8601String())->toBe('2026-11-20T22:40:00+00:00')
        ->and(ProgrammeEntry::ofCompetition($row, $entry, null)->cell('Europe/Berlin', 1)->endsAt)->toBe('23:40');

    // Already on a five-minute mark: left alone.
    event(new CompetitionEndProjected($competitionId, $eventId, $brand->getKey(), null, '2026-11-20T23:00:00+00:00', now()->toIso8601String()));
    $row->refresh();

    expect(ProgrammeEntry::ofCompetition($row, $entry, null)->endsAt?->toIso8601String())->toBe('2026-11-20T23:00:00+00:00');
});
