<?php

declare(strict_types=1);

use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Konventix\Competition\Actions\CreateTeam;
use Konventix\Competition\Actions\EnterCompetition;
use Konventix\Competition\Actions\JoinTeamByCode;
use Konventix\Competition\Models\Competition;
use Konventix\Competition\Models\Discipline;
use Konventix\Event\Events\EventCreated;
use Konventix\Event\Events\EventPublished;
use Konventix\Identity\Models\User;

/**
 * #804: before the event the live hub, the only page that linked "My
 * tournaments", does not exist yet, so a team formed ahead of the event had no
 * way to its invite code. The account menu lists "My tournaments", and the
 * competition page that took the entry hands its captain the code and the
 * join link.
 */
beforeEach(function (): void {
    $this->brand = $this->withBrand();
    $this->activateModule('competition', $this->brand);

    $this->eventId = (string) Str::ulid();
    event(new EventCreated(
        eventId: $this->eventId,
        brandId: (string) $this->brand->getKey(),
        slug: 'sx-31',
        name: 'SX 31',
        startsAt: '2026-11-20 10:00:00',
        endsAt: '2026-11-22 18:00:00',
        timezone: 'Europe/Berlin',
        predecessorEventId: null,
    ));
    // A draft event's tournament pages 404.
    event(new EventPublished(
        eventId: $this->eventId,
        brandId: (string) $this->brand->getKey(),
        publishedAt: '2026-10-01T10:00:00+00:00',
    ));
});

/**
 * @return array{competition: Competition, captain: User, mate: User, code: string}
 */
function teamInviteScene(string $brandId, string $eventId, int $teamSize): array
{
    $competition = Competition::factory()->forEvent($eventId)->create([
        'slug' => 'cs2-5v5',
        'discipline_id' => Discipline::factory()->teamSize($teamSize)->create()->getKey(),
    ]);

    $captain = User::factory()->create();
    $mate = User::factory()->create();
    competitionEligibleUser($eventId, $brandId, (string) $captain->getKey());
    competitionEligibleUser($eventId, $brandId, (string) $mate->getKey());

    $team = app(CreateTeam::class)->handle($brandId, $eventId, 'Kellerkinder', (string) $captain->getKey());
    app(EnterCompetition::class)->handle($competition, $team, [(string) $captain->getKey()]);
    $code = (string) $team->refresh()->invite_code;

    if ($teamSize > 1) {
        app(JoinTeamByCode::class)->handle($brandId, $code, (string) $mate->getKey());
    }

    return ['competition' => $competition, 'captain' => $captain, 'mate' => $mate, 'code' => $code];
}

it('hands the captain of an entered team its invite code and join link on the competition page', function (): void {
    ['captain' => $captain, 'code' => $code] = teamInviteScene($this->brand->id, $this->eventId, 5);

    $this->actingAs($captain)
        ->get('/events/sx-31/tournaments/cs2-5v5')
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('page.viewer.enteredTeamName', 'Kellerkinder')
            ->where('page.viewer.teamInviteCode', $code)
            ->where('page.viewer.teamJoinUrl', fn (?string $url): bool => $url !== null
                && str_contains($url, '/my/tournaments/join?code=')));
});

it('gives a teammate who is not the captain neither the code nor the link', function (): void {
    ['mate' => $mate] = teamInviteScene($this->brand->id, $this->eventId, 5);

    $this->actingAs($mate)
        ->get('/events/sx-31/tournaments/cs2-5v5')
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('page.viewer.enteredTeamName', 'Kellerkinder')
            ->where('page.viewer.teamInviteCode', null)
            ->where('page.viewer.teamJoinUrl', null));
});

it('gives nobody a code for a team that has not entered this competition', function (): void {
    Competition::factory()->forEvent($this->eventId)->create([
        'slug' => 'cs2-5v5',
        'discipline_id' => Discipline::factory()->teamSize(5)->create()->getKey(),
    ]);
    $captain = User::factory()->create();
    competitionEligibleUser($this->eventId, $this->brand->id, (string) $captain->getKey());
    app(CreateTeam::class)->handle($this->brand->id, $this->eventId, 'Noch nicht drin', (string) $captain->getKey());

    $this->actingAs($captain)
        ->get('/events/sx-31/tournaments/cs2-5v5')
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('page.viewer.enteredTeamName', null)
            ->where('page.viewer.teamInviteCode', null));
});

it('adds "My tournaments" to the account navigation', function (): void {
    $user = User::factory()->create();

    $this->actingAs($user)
        ->get('/')
        ->assertInertia(function (AssertableInertia $page): void {
            $items = collect($page->toArray()['props']['accountNav']);

            expect($items->pluck('label'))->toContain('My tournaments')
                ->and($items->firstWhere('label', 'My tournaments')['url'] ?? null)->toBe('/my/tournaments');
        });
});
