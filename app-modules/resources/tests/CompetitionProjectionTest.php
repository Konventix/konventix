<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Konventix\Competition\Events\CompetitionAnnounced;
use Konventix\Competition\Events\CompetitionCancelled;
use Konventix\Competition\Events\CompetitionCreated;
use Konventix\Competition\Events\CompetitionDetailsChanged;
use Konventix\Competition\Events\CompetitionFinished;
use Konventix\Competition\Events\CompetitionStarted;
use Konventix\Competition\Events\CompetitionUnpublished;
use Konventix\Competition\Events\EntrantCheckedIn;
use Konventix\Competition\Events\EntrantWithdrawn;
use Konventix\Platform\Models\Brand;
use Konventix\Resources\Enums\SeatCompetitionStatus;
use Konventix\Resources\Listeners\ProjectCompetition;
use Konventix\Resources\Models\ResourceCompetition;
use Konventix\Resources\Models\ResourceCompetitionEntrant;
use Konventix\Resources\Support\SeatCompetitionReader;

/**
 * F3d (D-RES-05, ADR-0004): Resources keeps its own copy of the event's
 * competitions and entries — what the plan view's team and status overlays
 * read — fed by Competition's contract events only. The projections are
 * keyed on the foreign id alone (the row's primary key, the unique key): a
 * replayed or re-announced event never inserts twice (the F5c lesson, #589),
 * a rival insert is absorbed, and the events converge in any order.
 * Helpers are prefixed `competitionProjection`; the event builders shared
 * with the plan view's tests are `seatingEntrant*` in Helpers.php.
 */
function competitionProjectionEntrant(string $entrantId): ResourceCompetitionEntrant
{
    return ResourceCompetitionEntrant::withoutBrandScope()->whereKey($entrantId)->sole();
}

function competitionProjectionCompetition(string $competitionId): ResourceCompetition
{
    return ResourceCompetition::withoutBrandScope()->whereKey($competitionId)->sole();
}

/**
 * @return array{entrantId: string, competitionId: string, teamId: string, eventId: string}
 */
function competitionProjectionIds(): array
{
    return [
        'entrantId' => (string) Str::ulid(),
        'competitionId' => (string) Str::ulid(),
        'teamId' => (string) Str::ulid(),
        'eventId' => (string) Str::ulid(),
    ];
}

it('learns an entry, its team, its roster and its state from EntrantRegistered', function (): void {
    $brand = $this->withBrand();
    $ids = competitionProjectionIds();

    seatingEntrantRegistered($brand->getKey(), $ids, ['u1', 'u2'], state: 'incomplete', teamName: 'Fragzone');

    $row = competitionProjectionEntrant($ids['entrantId']);

    expect($row->brand_id)->toBe($brand->getKey())
        ->and($row->competition_id)->toBe($ids['competitionId'])
        ->and($row->event_id)->toBe($ids['eventId'])
        ->and($row->team_id)->toBe($ids['teamId'])
        ->and($row->team_name)->toBe('Fragzone')
        ->and($row->member_user_ids)->toBe(['u1', 'u2'])
        ->and($row->state)->toBe('incomplete');
});

it('takes the same event twice without a second row and without a write', function (): void {
    $brand = $this->withBrand();
    $ids = competitionProjectionIds();

    seatingEntrantRegistered($brand->getKey(), $ids, ['u1'], at: '2026-11-20T18:00:00+00:00');
    $updatedAt = competitionProjectionEntrant($ids['entrantId'])->updated_at;

    $this->travel(5)->minutes();
    seatingEntrantRegistered($brand->getKey(), $ids, ['u1'], at: '2026-11-20T18:00:00+00:00');

    expect(ResourceCompetitionEntrant::withoutBrandScope()->whereKey($ids['entrantId'])->count())->toBe(1)
        ->and(competitionProjectionEntrant($ids['entrantId'])->updated_at->equalTo($updatedAt))->toBeTrue();
});

it('follows a roster change, a rename, a check-in and an undo', function (): void {
    $brand = $this->withBrand();
    $ids = competitionProjectionIds();

    seatingEntrantRegistered($brand->getKey(), $ids, ['u1', 'u2'], state: 'incomplete', teamName: 'Fragzone', at: '2026-11-20T18:00:00+00:00');
    seatingEntrantUpdated($brand->getKey(), $ids, ['u1', 'u2', 'u3'], state: 'registered', teamName: 'Fragzone', at: '2026-11-20T18:05:00+00:00');

    expect(competitionProjectionEntrant($ids['entrantId']))
        ->member_user_ids->toBe(['u1', 'u2', 'u3'])
        ->state->toBe('registered');

    seatingEntrantUpdated($brand->getKey(), $ids, ['u1', 'u2', 'u3'], state: 'registered', teamName: 'Fragzone Ultras', at: '2026-11-20T18:06:00+00:00');
    event(new EntrantCheckedIn($ids['entrantId'], $ids['competitionId'], $ids['teamId'], $ids['eventId'], $brand->getKey(), ['u1', 'u2', 'u3'], '2026-11-21T09:00:00+00:00', false));

    expect(competitionProjectionEntrant($ids['entrantId']))
        ->team_name->toBe('Fragzone Ultras')
        ->state->toBe('checked_in');

    // The desk undoes the check-in: Competition restates the entry.
    seatingEntrantUpdated($brand->getKey(), $ids, ['u1', 'u2', 'u3'], state: 'registered', teamName: 'Fragzone Ultras', at: '2026-11-21T09:00:30+00:00');

    expect(competitionProjectionEntrant($ids['entrantId'])->state)->toBe('registered');
});

it('keeps a newer fact against an older one that arrives late', function (): void {
    $brand = $this->withBrand();
    $ids = competitionProjectionIds();

    event(new EntrantCheckedIn($ids['entrantId'], $ids['competitionId'], $ids['teamId'], $ids['eventId'], $brand->getKey(), ['u1', 'u2'], '2026-11-21T09:00:00+00:00', true));
    // The entry's registration and a roster change, delivered after it.
    seatingEntrantRegistered($brand->getKey(), $ids, ['u1'], state: 'incomplete', teamName: 'Fragzone', at: '2026-11-20T18:00:00+00:00');
    seatingEntrantUpdated($brand->getKey(), $ids, ['u1', 'u2'], state: 'registered', teamName: 'Fragzone', at: '2026-11-20T18:05:00+00:00');

    $row = competitionProjectionEntrant($ids['entrantId']);

    expect($row->state)->toBe('checked_in')
        ->and($row->member_user_ids)->toBe(['u1', 'u2'])
        // Nothing newer named the team, so the late facts left no name either.
        ->and($row->team_name)->toBeNull()
        ->and($row->fact_at->utc()->format('Y-m-d H:i:s'))->toBe('2026-11-21 09:00:00');
});

it('keeps a withdrawn entry withdrawn against anything but the backfill, in any order', function (): void {
    $brand = $this->withBrand();
    $ids = competitionProjectionIds();

    // Withdrawn first, then a registration of the same second: the final word stands.
    event(new EntrantWithdrawn($ids['entrantId'], $ids['competitionId'], $ids['teamId'], $ids['eventId'], $brand->getKey(), ['u1'], 'captain', 'withdrawn', '2026-11-20T18:00:00+00:00'));
    seatingEntrantRegistered($brand->getKey(), $ids, ['u1'], at: '2026-11-20T18:00:00+00:00');
    seatingEntrantUpdated($brand->getKey(), $ids, ['u1', 'u2'], state: 'registered', teamName: 'Late', at: '2026-11-20T18:10:00+00:00');

    expect(competitionProjectionEntrant($ids['entrantId'])->state)->toBe('withdrawn');

    // A disqualification is another final word and replaces it.
    event(new EntrantWithdrawn($ids['entrantId'], $ids['competitionId'], $ids['teamId'], $ids['eventId'], $brand->getKey(), ['u1'], 'disqualified', 'disqualified', '2026-11-20T18:20:00+00:00'));
    expect(competitionProjectionEntrant($ids['entrantId'])->state)->toBe('disqualified');

    // The backfill reads Competition's own row, so it says what is.
    seatingEntrantAnnounced($brand->getKey(), $ids, ['u1'], state: 'registered', teamName: 'Fragzone', at: '2026-11-20T19:00:00+00:00');
    expect(competitionProjectionEntrant($ids['entrantId']))
        ->state->toBe('registered')
        ->team_name->toBe('Fragzone');
});

it('takes a re-announcement under another brand onto the one row, the writer\'s brand winning', function (): void {
    $brand = $this->withBrand();
    $other = Brand::factory()->create();
    $ids = competitionProjectionIds();

    seatingEntrantRegistered($brand->getKey(), $ids, ['u1'], teamName: 'Fragzone', at: '2026-11-20T18:00:00+00:00');
    seatingEntrantAnnounced($brand->getKey(), $ids, ['u1'], state: 'registered', teamName: 'Fragzone', at: '2026-11-20T18:30:00+00:00');
    seatingEntrantAnnounced($other->getKey(), $ids, ['u1', 'u9'], state: 'registered', teamName: 'Fragzone', at: '2026-11-20T18:40:00+00:00');

    $row = competitionProjectionEntrant($ids['entrantId']);

    expect(ResourceCompetitionEntrant::withoutBrandScope()->whereKey($ids['entrantId'])->count())->toBe(1)
        ->and($row->brand_id)->toBe($other->getKey())
        ->and($row->member_user_ids)->toBe(['u1', 'u9']);
});

it('survives a writer that inserts the entry between the read and the write', function (): void {
    $brand = $this->withBrand();
    $ids = competitionProjectionIds();
    $raced = false;

    // After the projector has read "no row", a rival writer commits one.
    DB::listen(function ($query) use (&$raced, $brand, $ids): void {
        if (! $raced && str_starts_with(strtolower($query->sql), 'select') && str_contains($query->sql, 'resource_competition_entrants')) {
            $raced = true;
            DB::table('resource_competition_entrants')->insert([
                'id' => $ids['entrantId'],
                'brand_id' => $brand->getKey(),
                'competition_id' => $ids['competitionId'],
                'event_id' => $ids['eventId'],
                'team_id' => $ids['teamId'],
                'team_name' => 'Rival',
                'state' => 'incomplete',
                'member_user_ids' => json_encode(['u1']),
                'fact_at' => '2026-11-20 17:00:00+00',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    });

    seatingEntrantRegistered($brand->getKey(), $ids, ['u1', 'u2'], teamName: 'Fragzone', at: '2026-11-20T18:00:00+00:00');

    $row = competitionProjectionEntrant($ids['entrantId']);

    expect($raced)->toBeTrue()
        ->and(ResourceCompetitionEntrant::withoutBrandScope()->whereKey($ids['entrantId'])->count())->toBe(1)
        // The projector's (newer) facts landed on the row the rival left.
        ->and($row->team_name)->toBe('Fragzone')
        ->and($row->member_user_ids)->toBe(['u1', 'u2'])
        ->and($row->state)->toBe('registered');
});

it('learns a competition\'s name and follows its lifecycle', function (): void {
    $brand = $this->withBrand();
    $ids = competitionProjectionIds();

    event(new CompetitionCreated($ids['competitionId'], $ids['eventId'], (string) Str::ulid(), $brand->getKey(), 'CS2 Cup', 'cs2-cup', 'draft', '2026-11-01T10:00:00+00:00'));
    expect(competitionProjectionCompetition($ids['competitionId']))
        ->name->toBe('CS2 Cup')
        ->status->toBe('draft')
        ->event_id->toBe($ids['eventId']);

    event(new CompetitionDetailsChanged($ids['competitionId'], $brand->getKey(), $ids['eventId'], null, 'CS2 Masters', 'cs2', 'published', null, '2026-11-02T10:00:00+00:00'));
    event(new CompetitionStarted($ids['competitionId'], $ids['eventId'], (string) Str::ulid(), $brand->getKey(), 'running', '2026-11-21T12:00:00+00:00'));

    expect(competitionProjectionCompetition($ids['competitionId']))
        ->name->toBe('CS2 Masters')
        ->status->toBe('running');

    event(new CompetitionFinished($ids['competitionId'], $ids['eventId'], (string) Str::ulid(), $brand->getKey(), 'finished', '2026-11-21T20:00:00+00:00'));
    expect(competitionProjectionCompetition($ids['competitionId'])->status)->toBe('finished')
        ->and(ResourceCompetition::withoutBrandScope()->whereKey($ids['competitionId'])->count())->toBe(1);
});

it('drops an older lifecycle fact and keeps a closed competition closed', function (): void {
    $brand = $this->withBrand();
    $ids = competitionProjectionIds();

    event(new CompetitionCancelled($ids['competitionId'], $ids['eventId'], (string) Str::ulid(), $brand->getKey(), 'cancelled', '2026-11-21T12:00:00+00:00'));
    // Older, and of the same second: neither reopens it.
    event(new CompetitionStarted($ids['competitionId'], $ids['eventId'], (string) Str::ulid(), $brand->getKey(), 'running', '2026-11-21T11:00:00+00:00'));
    event(new CompetitionUnpublished($ids['competitionId'], $ids['eventId'], $brand->getKey(), '2026-11-21T12:00:00+00:00'));

    expect(competitionProjectionCompetition($ids['competitionId'])->status)->toBe('cancelled');

    // The created event, late: it brings the name and nothing else.
    event(new CompetitionCreated($ids['competitionId'], $ids['eventId'], (string) Str::ulid(), $brand->getKey(), 'CS2 Cup', 'cs2-cup', 'draft', '2026-11-01T10:00:00+00:00'));
    expect(competitionProjectionCompetition($ids['competitionId']))
        ->status->toBe('cancelled')
        ->name->toBeNull();

    // The backfill restates what is, name included — as of when it runs.
    $this->travelTo(CarbonImmutable::parse('2026-11-22T08:00:00+00:00'));
    event(new CompetitionAnnounced($ids['competitionId'], $ids['eventId'], $brand->getKey(), 'CS2 Cup', 'cs2-cup', 'cancelled', null, true));
    expect(competitionProjectionCompetition($ids['competitionId']))
        ->status->toBe('cancelled')
        ->name->toBe('CS2 Cup');
});

it('takes CompetitionAnnounced twice, under another brand too, onto one row', function (): void {
    $brand = $this->withBrand();
    $other = Brand::factory()->create();
    $ids = competitionProjectionIds();
    // The listener itself: Agenda's programme projection hears the same event
    // and is not this test's subject.
    $project = app(ProjectCompetition::class);

    $project->handleAnnounced(new CompetitionAnnounced($ids['competitionId'], $ids['eventId'], $brand->getKey(), 'CS2 Cup', 'cs2-cup', 'published', null, true));
    $project->handleAnnounced(new CompetitionAnnounced($ids['competitionId'], $ids['eventId'], $brand->getKey(), 'CS2 Cup', 'cs2-cup', 'published', null, true));
    $this->travel(1)->minute();
    $project->handleAnnounced(new CompetitionAnnounced($ids['competitionId'], $ids['eventId'], $other->getKey(), 'CS2 Cup', 'cs2-cup', 'running', null, true));

    expect(ResourceCompetition::withoutBrandScope()->whereKey($ids['competitionId'])->count())->toBe(1)
        ->and(competitionProjectionCompetition($ids['competitionId']))
        ->brand_id->toBe($other->getKey())
        ->status->toBe('running');
});

it('survives a writer that inserts the competition between the read and the write', function (): void {
    $brand = $this->withBrand();
    $ids = competitionProjectionIds();
    $raced = false;

    DB::listen(function ($query) use (&$raced, $brand, $ids): void {
        if (! $raced && str_starts_with(strtolower($query->sql), 'select') && str_contains($query->sql, '"resource_competitions"')) {
            $raced = true;
            DB::table('resource_competitions')->insert([
                'id' => $ids['competitionId'],
                'brand_id' => $brand->getKey(),
                'event_id' => $ids['eventId'],
                'name' => 'Rival',
                'status' => 'draft',
                'fact_at' => '2026-11-01 09:00:00+00',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    });

    event(new CompetitionCreated($ids['competitionId'], $ids['eventId'], (string) Str::ulid(), $brand->getKey(), 'CS2 Cup', 'cs2-cup', 'draft', '2026-11-01T10:00:00+00:00'));

    expect($raced)->toBeTrue()
        ->and(ResourceCompetition::withoutBrandScope()->whereKey($ids['competitionId'])->count())->toBe(1)
        ->and(competitionProjectionCompetition($ids['competitionId'])->name)->toBe('CS2 Cup');
});

it('says where each occupant stands, most current entry first', function (): void {
    $brand = $this->withBrand();
    $eventId = (string) Str::ulid();
    $cup = ['entrantId' => (string) Str::ulid(), 'competitionId' => (string) Str::ulid(), 'teamId' => (string) Str::ulid(), 'eventId' => $eventId];
    $quiz = ['entrantId' => (string) Str::ulid(), 'competitionId' => (string) Str::ulid(), 'teamId' => (string) Str::ulid(), 'eventId' => $eventId];
    $old = ['entrantId' => (string) Str::ulid(), 'competitionId' => (string) Str::ulid(), 'teamId' => (string) Str::ulid(), 'eventId' => $eventId];
    $elsewhere = ['entrantId' => (string) Str::ulid(), 'competitionId' => (string) Str::ulid(), 'teamId' => (string) Str::ulid(), 'eventId' => (string) Str::ulid()];

    event(new CompetitionAnnounced($cup['competitionId'], $eventId, $brand->getKey(), 'CS2 Cup', 'cs2', 'running', null, true));
    event(new CompetitionAnnounced($quiz['competitionId'], $eventId, $brand->getKey(), 'Pub Quiz', 'quiz', 'published', null, true));
    event(new CompetitionAnnounced($old['competitionId'], $eventId, $brand->getKey(), 'Warm-up', 'warm-up', 'finished', null, true));

    seatingEntrantRegistered($brand->getKey(), $quiz, ['anna'], teamName: 'Quizzers');
    seatingEntrantRegistered($brand->getKey(), $cup, ['anna', 'ben'], teamName: 'Fragzone');
    seatingEntrantRegistered($brand->getKey(), $old, ['ben'], teamName: 'Early birds');
    seatingEntrantRegistered($brand->getKey(), $elsewhere, ['anna'], teamName: 'Other event');
    event(new EntrantWithdrawn($quiz['entrantId'], $quiz['competitionId'], $quiz['teamId'], $eventId, $brand->getKey(), ['anna'], 'captain', 'withdrawn', now()->addMinute()->toIso8601String()));

    $entries = app(SeatCompetitionReader::class)->entriesFor($brand->getKey(), $eventId, ['anna', 'ben', 'carl']);

    expect(array_keys($entries))->toEqualCanonicalizing(['anna', 'ben'])
        ->and(array_map(fn ($entry): array => [$entry->competitionName, $entry->teamName, $entry->status], $entries['anna']))->toBe([
            ['CS2 Cup', 'Fragzone', SeatCompetitionStatus::Playing],
            ['Pub Quiz', 'Quizzers', SeatCompetitionStatus::Withdrawn],
        ])
        ->and(array_map(fn ($entry): array => [$entry->competitionName, $entry->status], $entries['ben']))->toBe([
            ['CS2 Cup', SeatCompetitionStatus::Playing],
            ['Warm-up', SeatCompetitionStatus::Finished],
        ]);
});

it('reads an entry\'s own state while its competition is still forming or unknown', function (): void {
    $entrant = new ResourceCompetitionEntrant(['state' => 'checked_in']);
    $forming = new ResourceCompetition(['status' => 'signup_closed']);

    expect(SeatCompetitionReader::statusOf($entrant, $forming))->toBe(SeatCompetitionStatus::CheckedIn)
        ->and(SeatCompetitionReader::statusOf(new ResourceCompetitionEntrant(['state' => 'incomplete']), null))->toBe(SeatCompetitionStatus::Incomplete)
        ->and(SeatCompetitionReader::statusOf(new ResourceCompetitionEntrant(['state' => 'registered']), null))->toBe(SeatCompetitionStatus::Entered)
        ->and(SeatCompetitionReader::statusOf(new ResourceCompetitionEntrant(['state' => 'disqualified']), new ResourceCompetition(['status' => 'running'])))->toBe(SeatCompetitionStatus::Disqualified)
        ->and(SeatCompetitionReader::statusOf(new ResourceCompetitionEntrant(['state' => 'registered']), new ResourceCompetition(['status' => 'cancelled'])))->toBe(SeatCompetitionStatus::Cancelled);
});
