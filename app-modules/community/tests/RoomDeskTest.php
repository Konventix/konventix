<?php

declare(strict_types=1);

use Illuminate\Support\Str;
use Konventix\Community\Models\Message;
use Konventix\Community\Models\Room;
use Konventix\Community\Models\RoomMute;
use Konventix\Community\Models\RoomRead;
use Konventix\Community\Rooms\RoomAccess;
use Konventix\Competition\Enums\MatchState;
use Konventix\Identity\Models\User;
use Konventix\Platform\Brands\BrandContext;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\Operator;
use Konventix\Platform\Operators\ConsoleScope;
use Konventix\Platform\Rooms\RoomSubjectKind;

/**
 * The desk inbox's room panel reaches Community only through these console
 * routes (spec A7.2, Part D): read and post as the desk, remove a line,
 * mute an author, lock and unlock — each through the dispatcher, the room
 * found by a Query that asks the room's subject whether this console user
 * moderates it (`canModerate`: the desk's `competition.record-results` or
 * `community.moderate-community`). Console denials are 403; a room outside
 * the console's scope or a subject that does not exist is 404.
 */
beforeEach(function (): void {
    $this->brand = $this->withBrand();
    ['match' => $this->match, 'sides' => $this->sides] = chatBridgeMatch($this->brand);
    $this->actingAs($this->sides[1])->postJson("/live/rooms/match/{$this->match->id}/messages", ['body' => 'server lag'])->assertSuccessful();
    $this->room = Room::withoutBrandScope()->where('subject_id', $this->match->id)->sole();
    $this->line = Message::withoutBrandScope()->where('room_id', $this->room->id)->sole();
    [$this->operator, $this->desk] = competitionOperator(['platform.access-admin', 'competition.record-results']);
    $this->base = "http://admin.tournaments.test/admin/rooms/match/{$this->match->id}";
});

it('shows the desk the room\'s lines and takes a line from the desk', function (): void {
    $this->actingAs($this->desk)->getJson("{$this->base}/lines")
        ->assertOk()
        ->assertJsonPath('roomId', $this->room->id)
        ->assertJsonPath('canModerate', true)
        ->assertJsonPath('canWrite', true)
        ->assertJsonPath('viewerRole', 'staff')
        ->assertJsonFragment(['body' => 'server lag']);

    $this->actingAs($this->desk)->postJson("{$this->base}/lines", ['body' => 'Restarting the server, 2 minutes'])
        ->assertSuccessful();

    expect(Message::withoutBrandScope()->where('room_id', $this->room->id)->where('author_user_id', $this->desk->getKey())->value('body'))
        ->toBe('Restarting the server, 2 minutes');
});

it('lets the desk post into several match rooms in quick succession (final review M5)', function (): void {
    // The participants' per-user budget (5 per 10 s across rooms) must not
    // bind a desk that tells every running match "server ready".
    $matches = [$this->match];

    for ($i = 0; $i < 7; $i++) {
        $matches[] = chatBridgeMatch($this->brand)['match'];
    }

    foreach ($matches as $match) {
        $this->actingAs($this->desk)
            ->postJson("http://admin.tournaments.test/admin/rooms/match/{$match->id}/lines", ['body' => 'Server ready'])
            ->assertSuccessful();
    }

    expect(Message::withoutBrandScope()->where('author_user_id', $this->desk->getKey())->count())->toBe(8);
});

it('moves the desk\'s read marker', function (): void {
    $this->actingAs($this->desk)->postJson("{$this->base}/read", ['message' => $this->line->id])->assertNoContent();

    expect(RoomRead::withoutBrandScope()->where('room_id', $this->room->id)->where('user_id', $this->desk->getKey())->value('last_read_message_id'))
        ->toBe($this->line->id);
});

it('removes a line with a reason, mutes its author, and locks and unlocks the room', function (): void {
    $this->actingAs($this->desk)->deleteJson("{$this->base}/lines/{$this->line->id}", ['reason' => 'Insult'])->assertNoContent();
    $this->actingAs($this->desk)->postJson("{$this->base}/mutes/{$this->sides[1]->getKey()}", ['reason' => 'Insults', 'minutes' => 15])->assertNoContent();
    $this->actingAs($this->desk)->postJson("{$this->base}/lock", ['reason' => 'Cool down'])->assertNoContent();

    expect($this->line->refresh()->deleted_at)->not->toBeNull()
        ->and(RoomMute::withoutBrandScope()->where('room_id', $this->room->id)->where('user_id', $this->sides[1]->getKey())->exists())->toBeTrue()
        ->and($this->room->refresh()->locked_at)->not->toBeNull();

    $this->actingAs($this->desk)->deleteJson("{$this->base}/lock")->assertNoContent();

    expect($this->room->refresh()->locked_at)->toBeNull();
});

it('lets a community moderator read the room, and the desk of a finished match read but not write', function (): void {
    [, $moderator] = competitionOperator(['platform.access-admin', 'community.moderate-community']);

    $this->actingAs($moderator)->getJson("{$this->base}/lines")
        ->assertOk()
        ->assertJsonPath('canModerate', true)
        ->assertJsonPath('canWrite', false);

    $this->match->forceFill(['state' => MatchState::Finished])->save();

    $this->actingAs($this->desk)->getJson("{$this->base}/lines")->assertOk()->assertJsonPath('canWrite', false);
    $this->actingAs($this->desk)->postJson("{$this->base}/lines", ['body' => 'Too late'])->assertUnprocessable();
});

it('refuses a console user who moderates neither', function (): void {
    [, $viewer] = competitionOperator(['platform.access-admin', 'competition.view-competitions']);

    $this->actingAs($viewer)->getJson("{$this->base}/lines")->assertForbidden();
    $this->actingAs($viewer)->postJson("{$this->base}/lines", ['body' => 'hi'])->assertForbidden();
    $this->actingAs($viewer)->deleteJson("{$this->base}/lines/{$this->line->id}", ['reason' => 'x'])->assertForbidden();
    $this->actingAs($viewer)->postJson("{$this->base}/lock")->assertForbidden();

    expect($this->line->refresh()->deleted_at)->toBeNull()
        ->and($this->room->refresh()->locked_at)->toBeNull();
});

it('answers 404 for another operator\'s room, an unknown subject and an event room', function (): void {
    $other = Operator::factory()->create(['admin_host' => 'admin.elsewhere.test']);
    $foreign = Brand::factory()->for($other)->create();
    $this->withBrand($foreign);
    ['match' => $foreignMatch] = chatBridgeMatch($foreign);

    $this->actingAs($this->desk)->getJson("http://admin.tournaments.test/admin/rooms/match/{$foreignMatch->id}/lines")->assertNotFound();
    $this->actingAs($this->desk)->getJson('http://admin.tournaments.test/admin/rooms/match/'.Str::ulid().'/lines')->assertNotFound();
    $this->actingAs($this->desk)->getJson("http://admin.tournaments.test/admin/rooms/event/{$this->match->id}/lines")->assertNotFound();

    expect(Room::withoutBrandScope()->where('subject_id', $foreignMatch->id)->exists())->toBeFalse();
});

it('keeps a console user of one brand out of a sibling brand\'s room, moderator permission or not', function (): void {
    $sibling = Brand::factory()->create(['operator_id' => $this->operator->getKey(), 'slug' => 'desk-sibling']);
    $this->withBrand($sibling);
    ['match' => $siblingMatch, 'sides' => $siblingSides] = chatBridgeMatch($sibling);
    $siblingRoom = Room::factory()->create(['subject_type' => RoomSubjectKind::MatchRoom, 'subject_id' => $siblingMatch->id]);
    $siblingLine = Message::factory()->create(['room_id' => $siblingRoom->id, 'author_user_id' => $siblingSides[1]->getKey(), 'body' => 'sibling line']);
    $this->withBrand($this->brand);

    $user = brandConsoleUser($this->brand, ['platform.access-admin', 'competition.record-results', 'community.moderate-community']);
    $foreign = "http://admin.tournaments.test/admin/rooms/match/{$siblingMatch->id}";

    // Their own brand's room is theirs …
    $this->actingAs($user)->getJson("{$this->base}/lines")->assertOk();

    // … the sibling's is not, for any verb.
    $this->actingAs($user)->getJson("{$foreign}/lines")->assertNotFound();
    $this->actingAs($user)->postJson("{$foreign}/lines", ['body' => 'hello'])->assertNotFound();
    $this->actingAs($user)->postJson("{$foreign}/read", ['message' => $siblingLine->id])->assertNotFound();
    $this->actingAs($user)->deleteJson("{$foreign}/lines/{$siblingLine->id}", ['reason' => 'x'])->assertNotFound();
    $this->actingAs($user)->postJson("{$foreign}/mutes/{$siblingSides[1]->getKey()}", ['reason' => 'x'])->assertNotFound();
    $this->actingAs($user)->postJson("{$foreign}/lock")->assertNotFound();

    // A line of the sibling's room is nothing in this brand's room.
    $this->actingAs($user)->deleteJson("{$this->base}/lines/{$siblingLine->id}", ['reason' => 'x'])->assertNotFound();

    // The brand user's console scope outlives the request in a test and
    // would narrow `withoutBrandScope()` below to their own brand.
    $this->app->forgetScopedInstances();
    expect($siblingLine->refresh()->deleted_at)->toBeNull()
        ->and($siblingRoom->refresh()->locked_at)->toBeNull()
        ->and(Message::withoutBrandScope()->where('room_id', $siblingRoom->id)->count())->toBe(1);

    // The operator's own desk reaches both brands.
    $this->actingAs($this->desk)->getJson("{$foreign}/lines")->assertOk()->assertJsonFragment(['body' => 'sibling line']);
});

it('tells a community moderator who is not the match\'s staff that the room is read-only for them, not that it is forbidden', function (): void {
    [, $moderator] = competitionOperator(['platform.access-admin', 'community.moderate-community']);

    $this->actingAs($moderator)->postJson("{$this->base}/lines", ['body' => 'hello'])
        ->assertUnprocessable()
        ->assertJsonPath('cause', 'read_only');

    expect(Message::withoutBrandScope()->where('room_id', $this->room->id)->count())->toBe(1);
});

it('mutes only an account that exists, and writes nothing for a stranger\'s id', function (): void {
    $this->actingAs($this->desk)->postJson('http://admin.tournaments.test/admin/rooms/match/'.$this->match->id.'/mutes/'.Str::ulid(), ['reason' => 'Insults', 'minutes' => 15])
        ->assertNotFound();

    expect(RoomMute::withoutBrandScope()->where('room_id', $this->room->id)->exists())->toBeFalse();

    $this->actingAs($this->desk)->postJson("{$this->base}/mutes/{$this->sides[2]->getKey()}", ['reason' => 'Insults', 'minutes' => 15])->assertNoContent();

    expect(RoomMute::withoutBrandScope()->where('room_id', $this->room->id)->where('user_id', $this->sides[2]->getKey())->exists())->toBeTrue();
});

it('opens the console branch of RoomAccess only to a resolved console scope', function (): void {
    $access = app(RoomAccess::class);

    // A console request: no resolved brand, the console scope resolved.
    app(BrandContext::class)->forget();
    $this->actingAs($this->desk)->getJson("{$this->base}/lines")->assertOk();
    expect(app(ConsoleScope::class)->isResolved())->toBeTrue()
        ->and($access->mayRead($this->desk, $this->room))->toBeTrue()
        ->and($access->mayWrite($this->desk, $this->room))->toBeTrue();

    // No resolved brand and no console scope (a queue worker, a request that
    // never ran `ResolveConsoleScope`): the branch stays shut, even for the
    // desk, even for a community moderator.
    $this->app->forgetScopedInstances();
    app(BrandContext::class)->forget();

    expect(app(ConsoleScope::class)->isResolved())->toBeFalse()
        ->and($access->mayRead($this->desk, $this->room))->toBeFalse()
        ->and($access->mayWrite($this->desk, $this->room))->toBeFalse();

    // A brand host resolves the room's brand and keeps the participant rule:
    // a side writes, a stranger reads nothing.
    $this->withBrand($this->brand);

    expect($access->mayWrite($this->sides[1], $this->room))->toBeTrue()
        ->and($access->mayRead(User::factory()->create(), $this->room))->toBeFalse();
});
