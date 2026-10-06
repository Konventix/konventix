<?php

declare(strict_types=1);

use Inertia\Testing\AssertableInertia;
use Konventix\Competition\Enums\MatchState;
use Konventix\Competition\Models\CompetitionMatch;
use Konventix\Platform\Models\Operator;
use Konventix\Platform\Modules\ModuleGate;
use Konventix\Platform\Rooms\RoomActivity;
use Konventix\Platform\Rooms\RoomActivitySummary;
use Konventix\Platform\Rooms\RoomSubjectKind;
use Laravel\Pennant\Feature;

/**
 * The desk inbox (spec A7.2, D-CHT-11): `admin/competitions/{competition}/chat`
 * for `competition.record-results` or `community.moderate-community`; the
 * competition room first, then match rooms live → scheduled → pending →
 * finished; per row the last line, unread and "waiting for desk", from
 * Community through Platform's `RoomActivity`.
 */
beforeEach(function (): void {
    $this->travelTo('2026-11-21 19:00:00');
    $this->brand = $this->withBrand();
});

it('opens for the desk and for community moderators, never for a viewer', function (array $permissions, int $status): void {
    ['competition' => $competition] = chatBridgeMatch($this->brand);
    [, $user] = competitionOperator(['platform.access-admin', ...$permissions]);

    $this->actingAs($user)->get("http://admin.tournaments.test/admin/competitions/{$competition->id}/chat")->assertStatus($status);
})->with([
    'the desk' => [['competition.record-results'], 200],
    'a community moderator' => [['community.moderate-community'], 200],
    'a viewer' => [['competition.view-competitions'], 403],
]);

it('says the module is off when the brand runs no Community', function (): void {
    ['competition' => $competition] = chatBridgeMatch($this->brand);
    Feature::for($this->brand)->deactivate(app(ModuleGate::class)->featureName('community'));
    [, $desk] = competitionOperator(['platform.access-admin', 'competition.record-results']);

    $this->actingAs($desk)->get("http://admin.tournaments.test/admin/competitions/{$competition->id}/chat")->assertNotFound();
});

it('lists the competition room first, then match rooms by state, each with its activity', function (): void {
    ['competition' => $competition, 'match' => $match, 'sides' => $sides] = chatBridgeMatch($this->brand);
    $match->forceFill(['state' => MatchState::Live])->save();
    $this->actingAs($sides[1])->postJson("/live/rooms/match/{$match->id}/messages", ['body' => 'We need an admin'])->assertSuccessful();
    $this->travel(4)->minutes();
    [, $desk] = competitionOperator(['platform.access-admin', 'competition.record-results']);

    $rooms = $this->actingAs($desk)
        ->getJson("http://admin.tournaments.test/admin/competitions/{$competition->id}/chat/data")
        ->assertOk()
        ->json('rooms');

    expect(array_column($rooms, 'kind'))->toBe(['competition', 'match'])
        ->and($rooms[0]['subjectId'])->toBe($competition->id)
        ->and($rooms[1]['subjectId'])->toBe($match->id)
        ->and($rooms[1]['state'])->toBe('live')
        ->and($rooms[1]['preview'])->toBe('We need an admin')
        ->and($rooms[1]['unread'])->toBe(1)
        ->and($rooms[1]['lastAuthorRole'])->toBe('side_a')
        ->and($rooms[1]['waitingForDesk'])->toBeTrue()
        ->and($rooms[1]['sideNames'])->toHaveCount(2);
});

it('orders match rooms live, scheduled, pending, finished, and leaves out matches whose sides are not both known', function (): void {
    ['competition' => $competition, 'match' => $first] = serverResultMatch($this->brand);
    $second = CompetitionMatch::withoutBrandScope()
        ->where('competition_id', $competition->id)->where('round', 1)->where('position', 2)->sole();
    $first->forceFill(['state' => MatchState::Finished])->save();
    $second->forceFill(['state' => MatchState::Live])->save();
    Feature::for($this->brand)->activate(app(ModuleGate::class)->featureName('community'));
    [, $desk] = competitionOperator(['platform.access-admin', 'competition.record-results']);

    $rooms = $this->actingAs($desk)
        ->getJson("http://admin.tournaments.test/admin/competitions/{$competition->id}/chat/data")
        ->json('rooms');

    // The final's slots wait on both semi-finals: no room yet.
    expect(array_column($rooms, 'subjectId'))->toBe([$competition->id, $second->id, $first->id])
        ->and(array_column($rooms, 'state'))->toBe([$competition->status->value, 'live', 'finished']);
});

it('shows a game-server result waiting for the desk on its match row', function (): void {
    ['competition' => $competition, 'match' => $match, 'sides' => $sides] = serverResultMatch($this->brand, disciplineMode: 'desk_confirm');
    [$a, $b] = array_values($sides);
    event(serverResultReported($match, [$a => 2, $b => 1], $a));
    Feature::for($this->brand)->activate(app(ModuleGate::class)->featureName('community'));
    [, $desk] = competitionOperator(['platform.access-admin', 'competition.record-results']);

    $this->actingAs($desk)
        ->get("http://admin.tournaments.test/admin/competitions/{$competition->id}/chat")
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('admin/competitions/desk/Chat')
            ->where('inbox.rooms.1.serverResult.matchId', $match->id)
            ->where('inbox.rooms.1.serverResult.scores.1', 2)
            ->whereType('inbox.rooms.1.serverResult.reportId', 'string')
            ->where('inbox.canRecord', true));
});

it('can not confirm for a console user who may only moderate the chat', function (): void {
    ['competition' => $competition] = chatBridgeMatch($this->brand);
    [, $moderator] = competitionOperator(['platform.access-admin', 'community.moderate-community']);

    $this->actingAs($moderator)
        ->get("http://admin.tournaments.test/admin/competitions/{$competition->id}/chat")
        ->assertInertia(fn (AssertableInertia $page) => $page->where('inbox.canRecord', false));
});

it('asks Community once per room kind, however many matches the competition has', function (): void {
    ['competition' => $competition] = serverResultMatch($this->brand);
    Feature::for($this->brand)->activate(app(ModuleGate::class)->featureName('community'));
    [, $desk] = competitionOperator(['platform.access-admin', 'competition.record-results']);

    $calls = [];
    $this->app->instance(RoomActivity::class, new class($calls) implements RoomActivity
    {
        /** @param  list<array{0: string, 1: list<string>}>  $calls */
        public function __construct(private array &$calls) {}

        public function summaries(RoomSubjectKind $kind, string $brandId, array $subjectIds, string $viewerUserId): array
        {
            $this->calls[] = [$kind->value, $subjectIds];

            return array_combine($subjectIds, array_map(
                fn (string $id): RoomActivitySummary => new RoomActivitySummary($id, null, null, null, 0, null, false),
                $subjectIds,
            ));
        }
    });

    $this->actingAs($desk)->getJson("http://admin.tournaments.test/admin/competitions/{$competition->id}/chat/data")->assertOk();

    // Two first-round matches in one call: not one call per room.
    expect(array_column($calls, 0))->toBe(['competition', 'match'])
        ->and($calls[1][1])->toHaveCount(2);
});

it('does not open another brand\'s competition to a console user of this one', function (): void {
    ['competition' => $competition] = chatBridgeMatch($this->brand);
    $other = Operator::factory()->create(['admin_host' => 'admin.elsewhere.test']);
    [, $stranger] = competitionOperator(['platform.access-admin', 'competition.record-results'], $other, 'admin.elsewhere.test');

    $this->actingAs($stranger)->get("http://admin.elsewhere.test/admin/competitions/{$competition->id}/chat")->assertNotFound();
    $this->actingAs($stranger)->getJson("http://admin.elsewhere.test/admin/competitions/{$competition->id}/chat/data")->assertNotFound();
});
