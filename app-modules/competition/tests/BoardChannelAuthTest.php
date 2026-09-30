<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Broadcast;
use Konventix\Competition\Board\Broadcasting\BoardChannel;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\Operator;
use Konventix\Platform\Modules\ModuleGate;
use Konventix\Platform\Realtime\OperatorReverbApp;
use Laravel\Pennant\Feature;

/**
 * The console joins `private-competition-board.{eventId}` through its own
 * route (#374, D-RVB-04): the admin route group has resolved the operator,
 * the signed-in user and `ConsoleScope` before `BoardChannel::join()` runs,
 * and the answer is signed with the operator console's Reverb application.
 */
function boardChannelAuthUrl(string $host = 'admin.tournaments.test'): string
{
    return "http://{$host}/admin/broadcasting/auth";
}

/**
 * @return array{channel_name: string, socket_id: string}
 */
function boardChannelAuthPayload(string $eventId): array
{
    return ['channel_name' => 'private-'.BoardChannel::nameFor($eventId), 'socket_id' => '123.456'];
}

it('registers the board channel on the operator connection and nowhere else', function (): void {
    expect(Broadcast::connection(OperatorReverbApp::CONNECTION)->getChannels()->keys()->all())
        ->toContain(BoardChannel::PATTERN)
        ->and(Broadcast::connection()->getChannels()->keys()->all())
        ->not->toContain(BoardChannel::PATTERN);
});

it('signs a board subscription with the operator app for a console user who may see the board', function (): void {
    $brand = $this->withBrand();
    $eventId = competitionPublicEvent($brand->getKey());
    [, $viewer] = competitionOperator(['platform.access-admin', 'competition.view-competitions']);
    $operatorKey = (string) OperatorReverbApp::fromConfig(config())?->key;
    $operatorSecret = (string) OperatorReverbApp::fromConfig(config())?->secret;

    $payload = boardChannelAuthPayload($eventId);

    $auth = $this->actingAs($viewer)
        ->postJson(boardChannelAuthUrl(), $payload)
        ->assertOk()
        ->json('auth');

    // Pusher's private-channel answer is "<app key>:<HMAC-SHA256 of "<socket id>:<channel>" with the app secret>".
    $signature = hash_hmac('sha256', $payload['socket_id'].':'.$payload['channel_name'], $operatorSecret);

    expect($operatorKey)->not->toBe('')
        ->and($auth)->toBe($operatorKey.':'.$signature);
});

it('refuses the brand-only channels (private user, shoutbox room) on the console route', function (): void {
    $this->withBrand();
    [, $viewer] = competitionOperator(['platform.access-admin', 'competition.view-competitions']);

    $this->actingAs($viewer)
        ->postJson(boardChannelAuthUrl(), ['channel_name' => 'private-Konventix.Identity.Models.User.'.$viewer->getKey(), 'socket_id' => '123.456'])
        ->assertForbidden();
    $this->actingAs($viewer)
        ->postJson(boardChannelAuthUrl(), ['channel_name' => 'private-community.room.01ROOM', 'socket_id' => '123.456'])
        ->assertForbidden();
});

it('refuses a console user without ViewCompetitions', function (): void {
    $brand = $this->withBrand();
    $eventId = competitionPublicEvent($brand->getKey());
    [, $nobody] = competitionOperator(['platform.access-admin']);

    $this->actingAs($nobody)->postJson(boardChannelAuthUrl(), boardChannelAuthPayload($eventId))->assertForbidden();
});

it('refuses an event of another operator\'s brand', function (): void {
    $this->withBrand();
    [, $viewer] = competitionOperator(['platform.access-admin', 'competition.view-competitions']);

    $other = Operator::factory()->create(['admin_host' => 'admin.elsewhere.test']);
    $foreign = Brand::factory()->for($other)->create();
    Feature::for($foreign)->activate(app(ModuleGate::class)->featureName('competition'));
    $foreignEventId = competitionPublicEvent($foreign->getKey());

    $this->actingAs($viewer)->postJson(boardChannelAuthUrl(), boardChannelAuthPayload($foreignEventId))->assertForbidden();
});

it('refuses an event of a brand with competition switched off', function (): void {
    $brand = $this->withBrand();
    $eventId = competitionPublicEvent($brand->getKey());
    [, $viewer] = competitionOperator(['platform.access-admin', 'competition.view-competitions'], activateCompetition: false);

    $this->actingAs($viewer)->postJson(boardChannelAuthUrl(), boardChannelAuthPayload($eventId))->assertForbidden();
});

it('refuses a signed-out request', function (): void {
    $brand = $this->withBrand();
    $eventId = competitionPublicEvent($brand->getKey());
    competitionOperator(['platform.access-admin', 'competition.view-competitions']);

    $this->postJson(boardChannelAuthUrl(), boardChannelAuthPayload($eventId))->assertUnauthorized();
});

it('lets a brand console user join their brand\'s board, and no other brand\'s', function (): void {
    $brand = $this->withBrand();
    $eventId = competitionPublicEvent($brand->getKey());
    $sibling = Brand::factory()->create();
    $siblingEventId = competitionPublicEvent($sibling->getKey());
    // Sets the admin host and switches competition on for both brands of the operator.
    competitionOperator(['platform.access-admin', 'competition.view-competitions']);
    $brandUser = brandConsoleUser($brand, ['platform.access-admin', 'competition.view-competitions']);

    $this->actingAs($brandUser)->postJson(boardChannelAuthUrl(), boardChannelAuthPayload($eventId))->assertOk();
    $this->actingAs($brandUser)->postJson(boardChannelAuthUrl(), boardChannelAuthPayload($siblingEventId))->assertForbidden();
});

it('does not exist on a brand host', function (): void {
    $brand = $this->withBrand();
    $eventId = competitionPublicEvent($brand->getKey());
    [, $viewer] = competitionOperator(['platform.access-admin', 'competition.view-competitions']);

    // EnsureOperatorHost: console routes 404 on a brand host (ADR-0029).
    $this->actingAs($viewer)->postJson('http://localhost/admin/broadcasting/auth', boardChannelAuthPayload($eventId))->assertNotFound();
});
