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

    // A stale end, still earlier than the new start, arrives late: ignored.
    event(new CompetitionEndProjected($competitionId, $eventId, $brand->getKey(), null, '2026-11-21T08:00:00+00:00', now()->toIso8601String()));
    $row->refresh();
    expect($row->ends_at?->toIso8601String())->toBe('2026-11-20T22:00:00+00:00');

    // The fresh end P3 re-announces for the new start lands after it.
    event(new CompetitionEndProjected($competitionId, $eventId, $brand->getKey(), null, '2026-11-21T10:00:00+00:00', now()->toIso8601String()));
    $row->refresh();

    expect($row->starts_at?->toIso8601String())->toBe('2026-11-21T09:00:00+00:00')
        ->and($row->ends_at?->toIso8601String())->toBe('2026-11-21T10:00:00+00:00')
        ->and($row->ends_at->greaterThanOrEqualTo($row->starts_at))->toBeTrue();
});
