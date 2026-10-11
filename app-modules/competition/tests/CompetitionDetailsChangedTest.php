<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Event;
use Konventix\Competition\Actions\UpdateCompetition;
use Konventix\Competition\Data\CompetitionData;
use Konventix\Competition\Enums\CompetitionStatus;
use Konventix\Competition\Events\CompetitionDetailsChanged;
use Konventix\Competition\Events\CompetitionRescheduled;
use Konventix\Competition\Models\Competition;
use Konventix\Competition\Models\Discipline;
use Konventix\Competition\Models\Stage;

/*
 * #332: name, slug and event of a published competition are facts other
 * modules hold (Agenda's programme block). `UpdateCompetition` announces a
 * change after commit — drafts included since 0.23.4 (competition sponsors design, R1), once per save,
 * and not for a start move, which `CompetitionRescheduled` already owns.
 *
 * Helper names prefixed: Pest helpers are process-global (.ai/rules/tests.md).
 */
function detailsChangedCompetition(object $test, CompetitionStatus $status): Competition
{
    $competition = Competition::factory()
        ->forEvent($test->eventId)
        ->status($status)
        ->create([
            'name' => 'Main Cup',
            'slug' => 'main-cup',
            'discipline_id' => $test->discipline->getKey(),
            'starts_at' => '2026-11-20 18:00:00',
        ]);
    Stage::factory()->create(['competition_id' => $competition->getKey()]);

    return $competition;
}

/**
 * @param  array<string, mixed>  $overrides
 */
function detailsChangedSave(Competition $competition, array $overrides = []): void
{
    app(UpdateCompetition::class)->handle($competition, CompetitionData::validateAndCreate(competitionAdminPayload(
        $competition->event_id,
        (string) $competition->discipline_id,
        ['name' => 'Main Cup', 'slug' => 'main-cup', 'maxEntrants' => null, 'startsAt' => '2026-11-20T18:00:00+00:00', ...$overrides],
    )));
}

beforeEach(function (): void {
    $this->brand = $this->withBrand();
    $this->discipline = Discipline::factory()->create();
    $this->eventId = competitionPublicEvent($this->brand->getKey());
    Event::fake([CompetitionDetailsChanged::class, CompetitionRescheduled::class]);
});

it('announces a rename and a new slug of a published competition, once, with the whole truth', function (): void {
    $competition = detailsChangedCompetition($this, CompetitionStatus::Published);

    detailsChangedSave($competition, ['name' => 'Main Cup 2027', 'slug' => 'main-cup-2027', 'eventId' => $this->eventId]);

    Event::assertDispatchedTimes(CompetitionDetailsChanged::class, 1);
    Event::assertDispatched(CompetitionDetailsChanged::class, fn (CompetitionDetailsChanged $event): bool => $event->competitionId === $competition->id
        && $event->brandId === $this->brand->getKey()
        && $event->eventId === $this->eventId
        && $event->previousEventId === null
        && $event->name === 'Main Cup 2027'
        && $event->slug === 'main-cup-2027'
        && $event->status === 'published'
        && $event->startsAt === '2026-11-20T18:00:00+00:00');
    Event::assertNotDispatched(CompetitionRescheduled::class);
});

it('names the previous event when a competition without entrants moves to another event', function (): void {
    $competition = detailsChangedCompetition($this, CompetitionStatus::Published);
    $other = competitionPublicEvent($this->brand->getKey());

    detailsChangedSave($competition, ['eventId' => $other]);

    Event::assertDispatchedTimes(CompetitionDetailsChanged::class, 1);
    Event::assertDispatched(CompetitionDetailsChanged::class, fn (CompetitionDetailsChanged $event): bool => $event->eventId === $other
        && $event->previousEventId === $this->eventId);
});

it('announces a draft\'s rename too, so a read model of every competition stays current', function (): void {
    $draft = detailsChangedCompetition($this, CompetitionStatus::Draft);

    detailsChangedSave($draft, ['name' => 'Renamed Draft', 'slug' => 'renamed-draft']);

    Event::assertDispatchedTimes(CompetitionDetailsChanged::class, 1);
    Event::assertDispatched(CompetitionDetailsChanged::class, fn (CompetitionDetailsChanged $event): bool => $event->competitionId === $draft->id
        && $event->name === 'Renamed Draft'
        && $event->slug === 'renamed-draft'
        && $event->status === 'draft'
        && $event->previousEventId === null);
    Event::assertNotDispatched(CompetitionRescheduled::class);
});

it('announces nothing for an unchanged save or a start move', function (): void {
    $published = Competition::factory()->forEvent($this->eventId)->status(CompetitionStatus::Published)->create([
        'name' => 'Second Cup',
        'slug' => 'second-cup',
        'discipline_id' => $this->discipline->getKey(),
        'starts_at' => '2026-11-20 18:00:00',
    ]);
    Stage::factory()->create(['competition_id' => $published->getKey()]);

    detailsChangedSave($published, ['name' => 'Second Cup', 'slug' => 'second-cup']);
    detailsChangedSave($published, ['name' => 'Second Cup', 'slug' => 'second-cup', 'startsAt' => '2026-11-20T19:00:00+00:00']);

    Event::assertNotDispatched(CompetitionDetailsChanged::class);
    Event::assertDispatchedTimes(CompetitionRescheduled::class, 1);
});
