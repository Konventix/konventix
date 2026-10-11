<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Event;
use Illuminate\Validation\ValidationException;
use Konventix\Competition\Actions\CreateCompetition;
use Konventix\Competition\Data\CompetitionData;
use Konventix\Competition\Events\CompetitionCreated;
use Konventix\Competition\Models\Discipline;

/*
 * Competition sponsors and prizes design §3 (ruling R1): a read model of
 * every competition — Sponsoring's — must learn a draft the moment it
 * exists, because its console page is reachable before publication.
 * `CompetitionCreated` says so after commit, with the competition's
 * identity; a refused create says nothing.
 */
it('announces a new draft after commit with its identity', function (): void {
    $brand = $this->withBrand();
    $discipline = Discipline::factory()->create();
    $eventId = competitionPublicEvent($brand->getKey());
    Event::fake([CompetitionCreated::class]);

    $competition = app(CreateCompetition::class)->handle($brand->getKey(), CompetitionData::validateAndCreate(
        competitionAdminPayload($eventId, $discipline->getKey(), ['name' => 'Night Cup', 'slug' => 'night-cup']),
    ));

    Event::assertDispatchedTimes(CompetitionCreated::class, 1);
    Event::assertDispatched(CompetitionCreated::class, fn (CompetitionCreated $event): bool => $event->competitionId === $competition->id
        && $event->brandId === $brand->getKey()
        && $event->eventId === $eventId
        && $event->disciplineId === $discipline->getKey()
        && $event->name === 'Night Cup'
        && $event->slug === 'night-cup'
        && $event->status === 'draft');
});

it('announces nothing when the create is refused', function (): void {
    $brand = $this->withBrand();
    $discipline = Discipline::factory()->create();
    $eventId = competitionPublicEvent($brand->getKey());
    Event::fake([CompetitionCreated::class]);
    $create = fn () => app(CreateCompetition::class)->handle($brand->getKey(), CompetitionData::validateAndCreate(
        competitionAdminPayload($eventId, $discipline->getKey(), ['slug' => 'main-cup']),
    ));

    $create();

    expect($create)->toThrow(ValidationException::class);
    Event::assertDispatchedTimes(CompetitionCreated::class, 1);
});
