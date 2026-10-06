<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Konventix\Community\Events\RoomActivityPinged;
use Konventix\Competition\Desk\Broadcasting\DeskChannel;
use Konventix\Competition\Desk\Events\DeskRoomChanged;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\Operator;
use Konventix\Platform\Modules\ModuleGate;
use Konventix\Platform\Realtime\OperatorReverbApp;
use Laravel\Pennant\Feature;

/**
 * The desk inbox's live list (spec A7.2): Community pings "room X changed"
 * without text, Competition — which knows which competition a match room
 * belongs to — rebroadcasts it on `competition-desk.{competitionId}`, a
 * console channel on the operator's Reverb app (the console joins through
 * `/admin/broadcasting/auth`, like the board, #374), open to
 * `competition.record-results` or `community.moderate-community`, inside
 * the console's scope.
 */
function deskChannelPayload(string $competitionId): array
{
    return ['channel_name' => 'private-'.DeskChannel::nameFor($competitionId), 'socket_id' => '123.456'];
}

it('registers the desk channel on the operator connection only', function (): void {
    expect(Broadcast::connection(OperatorReverbApp::CONNECTION)->getChannels()->keys()->all())->toContain(DeskChannel::PATTERN)
        ->and(Broadcast::connection()->getChannels()->keys()->all())->not->toContain(DeskChannel::PATTERN);
});

it('lets the desk and community moderators listen, and nobody else', function (array $permissions, int $status): void {
    $brand = $this->withBrand();
    ['competition' => $competition] = serverResultMatch($brand);
    [, $user] = competitionOperator(['platform.access-admin', ...$permissions]);

    $this->actingAs($user)
        ->postJson('http://admin.tournaments.test/admin/broadcasting/auth', deskChannelPayload($competition->id))
        ->assertStatus($status);
})->with([
    'the desk' => [['competition.record-results'], 200],
    'a community moderator' => [['community.moderate-community'], 200],
    'a viewer' => [['competition.view-competitions'], 403],
]);

it('refuses a competition of another operator\'s brand', function (): void {
    $this->withBrand();
    [, $desk] = competitionOperator(['platform.access-admin', 'competition.record-results']);
    $other = Operator::factory()->create(['admin_host' => 'admin.elsewhere.test']);
    $foreign = Brand::factory()->for($other)->create();
    Feature::for($foreign)->activate(app(ModuleGate::class)->featureName('competition'));
    $this->withBrand($foreign);
    ['competition' => $competition] = serverResultMatch($foreign);

    $this->actingAs($desk)
        ->postJson('http://admin.tournaments.test/admin/broadcasting/auth', deskChannelPayload($competition->id))
        ->assertForbidden();
});

it('lets a brand console user listen to their brand\'s competition desk, and no sibling brand\'s', function (): void {
    $brand = $this->withBrand();
    ['competition' => $competition] = serverResultMatch($brand);
    $sibling = Brand::factory()->create();
    $this->withBrand($sibling);
    ['competition' => $siblingCompetition] = serverResultMatch($sibling);
    $this->withBrand($brand);
    // Sets the admin host and switches competition on for both brands of the operator.
    competitionOperator(['platform.access-admin', 'competition.record-results']);
    $brandUser = brandConsoleUser($brand, ['platform.access-admin', 'competition.record-results']);

    $this->actingAs($brandUser)->postJson('http://admin.tournaments.test/admin/broadcasting/auth', deskChannelPayload($competition->id))->assertOk();
    $this->actingAs($brandUser)->postJson('http://admin.tournaments.test/admin/broadcasting/auth', deskChannelPayload($siblingCompetition->id))->assertForbidden();
});

it('refuses an unknown competition and a brand with competition switched off', function (): void {
    $brand = $this->withBrand();
    ['competition' => $competition] = serverResultMatch($brand);
    [, $desk] = competitionOperator(['platform.access-admin', 'competition.record-results']);

    $this->actingAs($desk)->postJson('http://admin.tournaments.test/admin/broadcasting/auth', deskChannelPayload((string) Str::ulid()))->assertForbidden();

    Feature::for($brand)->deactivate(app(ModuleGate::class)->featureName('competition'));

    $this->actingAs($desk)->postJson('http://admin.tournaments.test/admin/broadcasting/auth', deskChannelPayload($competition->id))->assertForbidden();
});

it('rebroadcasts a match room\'s and the competition room\'s ping to the competition\'s desk', function (): void {
    Event::fake([DeskRoomChanged::class]);
    $brand = $this->withBrand();
    ['competition' => $competition, 'match' => $match] = serverResultMatch($brand);

    event(new RoomActivityPinged('01JROOMA000000000000000000', (string) $brand->getKey(), 'match', $match->id, '2026-11-21T19:00:00+00:00'));
    event(new RoomActivityPinged('01JROOMB000000000000000000', (string) $brand->getKey(), 'competition', $competition->id, '2026-11-21T19:00:01+00:00'));
    event(new RoomActivityPinged('01JROOMC000000000000000000', (string) $brand->getKey(), 'match', (string) Str::ulid(), '2026-11-21T19:00:02+00:00'));

    Event::assertDispatchedTimes(DeskRoomChanged::class, 2);
    Event::assertDispatched(DeskRoomChanged::class, fn (DeskRoomChanged $changed): bool => $changed->competitionId === $competition->id
        && $changed->roomId === '01JROOMA000000000000000000'
        && $changed->broadcastOn()->name === 'private-competition-desk.'.$competition->id
        && $changed->broadcastAs() === 'desk.room.changed'
        && $changed->broadcastWith() === ['roomId' => '01JROOMA000000000000000000', 'kind' => 'match', 'subjectId' => $match->id, 'at' => '2026-11-21T19:00:00+00:00']);
});

it('rebroadcasts nothing while competition is off for the brand', function (): void {
    Event::fake([DeskRoomChanged::class]);
    $brand = $this->withBrand();
    ['match' => $match] = serverResultMatch($brand);
    Feature::for($brand)->deactivate(app(ModuleGate::class)->featureName('competition'));

    event(new RoomActivityPinged('01JROOMA000000000000000000', (string) $brand->getKey(), 'match', $match->id, '2026-11-21T19:00:00+00:00'));

    Event::assertNotDispatched(DeskRoomChanged::class);
});
