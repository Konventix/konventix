<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Str;
use Konventix\Community\Models\Room;
use Konventix\Competition\Events\CompetitionCancelled;
use Konventix\Competition\Events\CompetitionFinished;
use Konventix\Competition\Events\MatchCancelled;
use Konventix\Competition\Events\MatchFinished;
use Konventix\Competition\Events\MatchScheduled;
use Konventix\Platform\Rooms\RoomSubjectKind;

/**
 * Controller ruling (0.21.0): a room records that its match or competition
 * ended in `subject_closed_at` — display and broadcast state, written per
 * model through `save()` so slice 3's observer sees it — and never touches
 * `closed_at`, the event's retention clock.
 */
function subjectStateFinished(string $brandId, string $matchId, string $at): MatchFinished
{
    return new MatchFinished(matchId: $matchId, competitionId: (string) Str::ulid(), brandId: $brandId, winnerEntrantId: null, scores: [], finishedAt: $at);
}

function subjectStateScheduled(string $brandId, string $matchId): MatchScheduled
{
    return new MatchScheduled(
        matchId: $matchId,
        competitionId: (string) Str::ulid(),
        eventId: (string) Str::ulid(),
        brandId: $brandId,
        gameId: null,
        gameMode: null,
        round: 1,
        scheduledAt: now()->toIso8601String(),
        entrantIds: [(string) Str::ulid(), (string) Str::ulid()],
    );
}

it('marks a match room ended once, through the model, and open again when the match is announced anew', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('community', $brand);
    $this->activateModule('competition', $brand);

    $matchId = (string) Str::ulid();
    roomsFreshRegistry(roomsFakeSubjectType(RoomSubjectKind::MatchRoom, 'competition', [$matchId], new ArrayObject));
    $room = Room::factory()->create(['subject_type' => RoomSubjectKind::MatchRoom, 'subject_id' => $matchId]);

    $saves = 0;
    Event::listen('eloquent.updated: '.Room::class, function () use (&$saves): void {
        $saves++;
    });

    event(subjectStateFinished($brand->getKey(), $matchId, '2026-11-20T15:00:00+00:00'));
    event(subjectStateFinished($brand->getKey(), $matchId, '2026-11-20T16:00:00+00:00'));

    expect($room->refresh()->subject_closed_at?->toIso8601String())->toBe('2026-11-20T15:00:00+00:00')
        ->and($room->closed_at)->toBeNull()
        ->and($saves)->toBe(1);

    event(subjectStateScheduled($brand->getKey(), $matchId));

    expect($room->refresh()->subject_closed_at)->toBeNull()
        ->and($saves)->toBe(2);

    event(new MatchCancelled(matchId: $matchId, competitionId: (string) Str::ulid(), brandId: $brand->getKey(), reason: 'voided', cancelledAt: '2026-11-20T17:00:00+00:00'));

    expect($room->refresh()->subject_closed_at?->toIso8601String())->toBe('2026-11-20T17:00:00+00:00');
});

it('marks a competition room ended when the competition finishes or is cancelled', function (string $class): void {
    $brand = $this->withBrand();
    $this->activateModule('community', $brand);

    $competitionId = (string) Str::ulid();
    $room = Room::factory()->create(['subject_type' => RoomSubjectKind::Competition, 'subject_id' => $competitionId]);

    event(new $class(
        competitionId: $competitionId,
        eventId: (string) Str::ulid(),
        disciplineId: (string) Str::ulid(),
        brandId: $brand->getKey(),
        status: 'finished',
        at: '2026-11-22T18:00:00+00:00',
    ));

    expect($room->refresh()->subject_closed_at?->toIso8601String())->toBe('2026-11-22T18:00:00+00:00')
        ->and($room->closed_at)->toBeNull();
})->with([CompetitionFinished::class, CompetitionCancelled::class]);

it('creates no room for an end and does nothing while community is off', function (): void {
    $brand = $this->withBrand();

    $matchId = (string) Str::ulid();
    event(subjectStateFinished($brand->getKey(), $matchId, '2026-11-20T15:00:00+00:00'));

    $room = Room::factory()->create(['subject_type' => RoomSubjectKind::MatchRoom, 'subject_id' => $matchId]);
    event(subjectStateFinished($brand->getKey(), $matchId, '2026-11-20T15:00:00+00:00'));

    expect(Room::withoutBrandScope()->count())->toBe(1)
        ->and($room->refresh()->subject_closed_at)->toBeNull();
});

it('reports a failing room write and leaves the transition and the listeners behind it alone', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('community', $brand);
    Exceptions::fake();

    $matchId = (string) Str::ulid();
    $competitionId = (string) Str::ulid();
    $match = Room::factory()->create(['subject_type' => RoomSubjectKind::MatchRoom, 'subject_id' => $matchId]);
    $competition = Room::factory()->create(['subject_type' => RoomSubjectKind::Competition, 'subject_id' => $competitionId]);

    // The write the listener makes fails (a database hiccup, slice 3's observer).
    Room::updating(static fn () => throw new RuntimeException('The room write failed.'));

    $later = [];
    Event::listen(MatchFinished::class, function () use (&$later): void {
        $later[] = 'match';
    });
    Event::listen(CompetitionFinished::class, function () use (&$later): void {
        $later[] = 'competition';
    });

    event(subjectStateFinished($brand->getKey(), $matchId, '2026-11-20T15:00:00+00:00'));
    event(new CompetitionFinished(
        competitionId: $competitionId,
        eventId: (string) Str::ulid(),
        disciplineId: (string) Str::ulid(),
        brandId: $brand->getKey(),
        status: 'finished',
        at: '2026-11-22T18:00:00+00:00',
    ));

    expect($later)->toBe(['match', 'competition'])
        ->and($match->refresh()->subject_closed_at)->toBeNull()
        ->and($competition->refresh()->subject_closed_at)->toBeNull();

    Exceptions::assertReportedCount(2);
});
