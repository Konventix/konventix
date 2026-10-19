<?php

declare(strict_types=1);

use Illuminate\Support\Str;
use Konventix\Competition\Actions\CreateTeam;
use Konventix\Competition\Actions\EnterCompetition;
use Konventix\Competition\Actions\JoinTeamByCode;
use Konventix\Competition\Enums\CompetitionStatus;
use Konventix\Competition\Models\Competition;
use Konventix\Competition\Models\Discipline;
use Konventix\Competition\Queries\MyEntrantsQuery;
use Konventix\Competition\Queries\MyTeamsQuery;
use Konventix\Competition\Queries\PublicCompetitionsQuery;
use Konventix\Identity\Models\User;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;

/**
 * The participant Queries of ADR-0015 step 4 (R27): a person's own teams and
 * entries, and the competitions the public pages show. Each reads the brand
 * of the request; a stranger's row is simply not there (R4).
 */
it('reads the teams a person is on, the captained ones on request, and none for a system actor', function (): void {
    $brand = $this->withBrand();
    $brandId = (string) $brand->getKey();
    $eventId = competitionPublicEvent($brandId);
    $captain = User::factory()->create();
    $member = User::factory()->create();
    $other = User::factory()->create();

    foreach ([$captain, $member, $other] as $user) {
        competitionEligibleUser($eventId, $brandId, (string) $user->getKey());
    }

    $team = app(CreateTeam::class)->handle($brandId, $eventId, 'Erste', (string) $captain->getKey());
    app(JoinTeamByCode::class)->handle($brandId, $team->refresh()->invite_code, (string) $member->getKey());
    app(CreateTeam::class)->handle($brandId, $eventId, 'Andere', (string) $other->getKey());

    $this->actingAs($member);
    $dispatcher = app(ActionDispatcher::class);

    expect($dispatcher->query(MyTeamsQuery::class)->pluck('name')->all())->toBe(['Erste'])
        ->and($dispatcher->query(MyTeamsQuery::class, true)->count())->toBe(0);

    $this->actingAs($captain);
    expect($dispatcher->query(MyTeamsQuery::class, true)->pluck('name')->all())->toBe(['Erste'])
        ->and($dispatcher->as(Actor::system('competition:test'))->query(MyTeamsQuery::class)->count())->toBe(0);
});

it('reads a person\'s entries only at a public event', function (): void {
    $brand = $this->withBrand();
    $brandId = (string) $brand->getKey();
    $public = competitionPublicEvent($brandId);
    $hidden = (string) Str::ulid();
    $captain = User::factory()->create();

    foreach ([$public, $hidden] as $eventId) {
        competitionEligibleUser($eventId, $brandId, (string) $captain->getKey());
        $competition = Competition::factory()->create([
            'discipline_id' => Discipline::factory()->teamSize(1)->create()->getKey(),
            'event_id' => $eventId,
        ]);
        $team = app(CreateTeam::class)->handle($brandId, $eventId, 'Team '.substr($eventId, -4), (string) $captain->getKey());
        app(EnterCompetition::class)->handle($competition, $team->refresh());
    }

    $this->actingAs($captain);
    $entries = app(ActionDispatcher::class)->query(MyEntrantsQuery::class)->get();

    expect($entries)->toHaveCount(1)
        ->and(Competition::query()->whereKey($entries->first()->competition_id)->value('event_id'))->toBe($public);

    $this->actingAs(User::factory()->create());
    expect(app(ActionDispatcher::class)->query(MyEntrantsQuery::class)->count())->toBe(0);
});

it('shows the public only competitions that are not drafts, of a public event', function (): void {
    $brand = $this->withBrand();
    $public = competitionPublicEvent((string) $brand->getKey());
    $shown = Competition::factory()->create(['event_id' => $public, 'status' => CompetitionStatus::Running]);
    Competition::factory()->create(['event_id' => $public, 'status' => CompetitionStatus::Draft]);
    Competition::factory()->create(['event_id' => (string) Str::ulid(), 'status' => CompetitionStatus::Published]);

    $guest = app(ActionDispatcher::class)->as(Actor::system('competition:public'));

    expect($guest->query(PublicCompetitionsQuery::class)->pluck('id')->all())->toBe([$shown->id]);
});
