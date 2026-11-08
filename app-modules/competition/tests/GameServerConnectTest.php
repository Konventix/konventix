<?php

declare(strict_types=1);

use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Konventix\Competition\Data\NextGamesCardData;
use Konventix\Competition\Enums\CompetitionStatus;
use Konventix\Competition\Enums\EntrantState;
use Konventix\Competition\Enums\MatchState;
use Konventix\Competition\Enums\TeamRole;
use Konventix\Competition\Hub\NextGamesCard;
use Konventix\Competition\Models\CompetitionMatch;
use Konventix\Competition\Models\CompetitionTeamMember;
use Konventix\Competition\Models\Entrant;
use Konventix\Competition\Models\Stage;
use Konventix\GameOps\Events\DeploymentDestroyed;
use Konventix\GameOps\Events\MatchSessionLive;
use Konventix\Identity\Models\User;
use Konventix\Platform\Models\Brand;

/**
 * Where to play (spec §9.5, D-GOP-16): `connect host:port; password …` for
 * the players of a match — on their "Next games" card and on the match
 * page — and for nobody else. The password is GameOps' to hand out to the
 * roster (operator ruling 2026-09-22); a spectator's page never carries it.
 */
beforeEach(function (): void {
    $this->travelTo('2026-11-21 18:00:00');
});

/**
 * A public event, a running competition with its first match live on a
 * GameOps server, and a user on side 1's roster.
 *
 * @return array{0: Brand, 1: string, 2: CompetitionMatch, 3: User}
 */
function gameServerConnectMatch(): array
{
    $brand = test()->withBrand();
    test()->activateModule('competition', $brand);
    $eventId = competitionPublicEvent((string) $brand->getKey());

    [$competition] = competitionFieldWithRosters(4, ['event_id' => $eventId, 'slug' => 'main-cup']);
    $stage = competitionGeneratedStage($competition);
    $competition->forceFill(['status' => CompetitionStatus::Running])->save();

    $match = competitionMatchAt($stage, 1, 1);
    $match->forceFill(['state' => MatchState::Scheduled, 'scheduled_at' => now()->addMinutes(5)])->save();

    $player = User::factory()->create();
    $entrant = Entrant::withoutBrandScope()->whereKey(array_values(competitionSidesOf($match))[0])->sole();
    $member = new CompetitionTeamMember([
        'competition_team_id' => $entrant->competition_team_id,
        'user_id' => (string) $player->getKey(),
        'role' => TeamRole::Member,
    ]);
    $member->forceFill(['brand_id' => $entrant->brand_id])->save();

    event(new MatchSessionLive(
        matchSessionId: '01JSESSION0000000000000000',
        competitionMatchId: $match->id,
        brandId: $match->brand_id,
        deploymentId: '01JDEPLOYMENT0000000000000',
        connectHost: '10.99.142.111',
        connectPort: 27015,
        tvPort: 27020,
        serverPassword: 'sxlan-4711',
        startedAt: '2026-11-21T18:05:00+00:00',
    ));

    return [$brand, $eventId, $match->refresh(), $player];
}

function gameServerConnectUrl(string $eventId, CompetitionMatch $match): string
{
    return '/events/event-'.strtolower($eventId).'/tournaments/main-cup/matches/'.$match->id;
}

function gameServerConnectCard(Brand $brand, User $viewer, string $eventId): NextGamesCardData
{
    return app(NextGamesCard::class)(hubActiveEventFor($brand, $viewer, $eventId, (string) Str::ulid()), $viewer);
}

it('gives a roster member the connect line on the match page', function (): void {
    [, $eventId, $match, $player] = gameServerConnectMatch();

    $this->actingAs($player)->get(gameServerConnectUrl($eventId, $match))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('competition/Match')
            ->where('page.connect.host', '10.99.142.111')
            ->where('page.connect.port', 27015)
            ->where('page.connect.password', 'sxlan-4711')
            ->where('page.connect.steamUrl', 'steam://connect/10.99.142.111:27015/sxlan-4711'));
});

it('gives a guest and a member of no side no connect line and no password', function (): void {
    [, $eventId, $match] = gameServerConnectMatch();

    $guest = $this->get(gameServerConnectUrl($eventId, $match))->assertOk();
    $this->app->forgetScopedInstances();
    $this->withBrand();
    $stranger = $this->actingAs(User::factory()->create())->get(gameServerConnectUrl($eventId, $match))->assertOk();

    foreach ([$guest, $stranger] as $response) {
        $response->assertInertia(fn (AssertableInertia $page) => $page->where('page.connect', null));
        expect($response->getContent())->not->toContain('sxlan-4711')
            ->and($response->getContent())->not->toContain('10.99.142.111');
    }
});

it('puts the connect line on the player\'s Next games row', function (): void {
    [$brand, $eventId, $match, $player] = gameServerConnectMatch();

    $card = gameServerConnectCard($brand, $player, $eventId);
    $row = collect($card->games)->firstWhere('matchId', $match->id);

    expect($row?->connect?->host)->toBe('10.99.142.111')
        ->and($row->connect->port)->toBe(27015)
        ->and($row->connect->password)->toBe('sxlan-4711');
});

it('takes the line away once the server is gone', function (): void {
    [$brand, $eventId, $match, $player] = gameServerConnectMatch();

    event(new DeploymentDestroyed('01JDEPLOYMENT0000000000000', $match->id, $match->brand_id, '2026-11-21T20:00:00+00:00'));

    $row = collect(gameServerConnectCard($brand, $player, $eventId)->games)->firstWhere('matchId', $match->id);

    expect($row?->connect)->toBeNull();

    $this->actingAs($player)->get(gameServerConnectUrl($eventId, $match))
        ->assertInertia(fn (AssertableInertia $page) => $page->where('page.connect', null));
});

it('shows no connect line for a finished match even if the server row still has one', function (): void {
    [, $eventId, $match, $player] = gameServerConnectMatch();
    $match->forceFill(['state' => MatchState::Finished])->save();

    $this->actingAs($player)->get(gameServerConnectUrl($eventId, $match))
        ->assertInertia(fn (AssertableInertia $page) => $page->where('page.connect', null));
});

it('gives a member of a side of another match no connect line on this match\'s page', function (): void {
    [, $eventId, $match] = gameServerConnectMatch();

    $stage = Stage::query()->whereKey($match->stage_id)->sole();
    $other = competitionMatchAt($stage, 1, 2);
    $entrant = Entrant::withoutBrandScope()->whereKey(array_values(competitionSidesOf($other))[0])->sole();
    $neighbour = User::factory()->create();
    $member = new CompetitionTeamMember([
        'competition_team_id' => $entrant->competition_team_id,
        'user_id' => (string) $neighbour->getKey(),
        'role' => TeamRole::Member,
    ]);
    $member->forceFill(['brand_id' => $entrant->brand_id])->save();

    $response = $this->actingAs($neighbour)->get(gameServerConnectUrl($eventId, $match))->assertOk();

    $response->assertInertia(fn (AssertableInertia $page) => $page->where('page.connect', null));
    expect($response->getContent())->not->toContain('sxlan-4711');
});

it('applies the same rule to the Next games JSON refresh', function (): void {
    [$brand, $eventId, , $player] = gameServerConnectMatch();
    $stranger = User::factory()->create();

    foreach ([$player, $stranger] as $viewer) {
        event(hubAdmitted((string) $brand->getKey(), (string) $viewer->getKey(), $eventId));
    }

    $this->app->forgetScopedInstances();
    $this->withBrand();

    $own = $this->actingAs($player)->getJson('/live/next-games')->assertOk();

    expect($own->json('games.0.connect.host'))->toBe('10.99.142.111')
        ->and($own->json('games.0.connect.password'))->toBe('sxlan-4711');

    $this->app->forgetScopedInstances();
    $this->withBrand();

    $other = $this->actingAs($stranger)->getJson('/live/next-games')->assertOk();

    expect($other->json('games'))->toBe([])
        ->and($other->getContent())->not->toContain('sxlan-4711');
});

it('gives a member of a withdrawn entrant no connect line and no password', function (): void {
    [, $eventId, $match, $player] = gameServerConnectMatch();

    $entrant = Entrant::withoutBrandScope()->whereKey(array_values(competitionSidesOf($match))[0])->sole();
    $entrant->forceFill(['state' => EntrantState::Withdrawn])->save();

    $response = $this->actingAs($player)->get(gameServerConnectUrl($eventId, $match))->assertOk();

    // Still on a side of the match (position set): the gate is the entrant's state.
    $response->assertInertia(fn (AssertableInertia $page) => $page->where('page.connect', null)->whereNot('page.viewer.position', null));
    expect($response->getContent())->not->toContain('sxlan-4711')
        ->and($response->getContent())->not->toContain('10.99.142.111');
});
