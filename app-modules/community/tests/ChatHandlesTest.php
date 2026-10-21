<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Konventix\Community\Actions\PostMessage;
use Konventix\Community\Actions\RecordGameLine;
use Konventix\Community\Data\PostMessageData;
use Konventix\Community\Models\CommunityProfile;
use Konventix\Community\Models\Message;
use Konventix\Community\Models\Room;
use Konventix\Community\Rooms\ModerationDesk;
use Konventix\Identity\Models\User;
use Konventix\Platform\Models\Brand;

/**
 * ADR-0065, D-CMM-09: a participant's room names a person by handle, never by
 * name. The chat panel on the competition and match pages, the event room at
 * `/live/shoutbox`, the hub card and the presence list read from Community's
 * profile read model's `username`; the real name is not in the Inertia props,
 * the JSON answers or the Reverb payloads at all, whether or not a template
 * would print it. The console (the desk inbox, the moderation page) keeps
 * real names (ADR-0029).
 *
 * Every case asserts the ABSENCE of the display name and the e-mail in the
 * payload, not just the presence of the handle. The names are distinctive on
 * purpose, and the e-mail differs from the handle, so a stray field cannot
 * hide behind a substring of something harmless.
 *
 * Helpers are prefixed `chatHandles*` (Pest helpers are process-global,
 * `.ai/rules/tests.md`).
 */

/**
 * A member admitted to `$eventId` with a real name, an e-mail that is not the
 * handle, and a handle on Community's profile read model.
 */
function chatHandlesAdmitted(Brand $brand, string $eventId, string $handle, string $name): User
{
    $user = User::factory()->create(['name' => $name, 'email' => $handle.'.private@example.test']);

    CommunityProfile::query()->create(['id' => $user->id, 'username' => $handle, 'display_name' => $name]);

    event(hubAdmitted($brand->getKey(), $user->id, $eventId));

    return $user;
}

/**
 * Fails when the payload carries somebody's name or e-mail anywhere.
 */
function chatHandlesExpectNoRealNames(mixed $payload, User ...$people): void
{
    $text = is_string($payload) ? $payload : (string) json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

    foreach ($people as $person) {
        expect($text)->not->toContain($person->name)->not->toContain($person->email);
    }
}

it('prints the handle on the event room page and in its JSON, and never the name or the e-mail', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('community', $brand);

    $eventId = (string) Str::ulid();
    $ada = chatHandlesAdmitted($brand, $eventId, 'ada', 'Ada Lovelace');
    $bob = chatHandlesAdmitted($brand, $eventId, 'bob', 'Bob Builder');

    // The author's own answer carries their handle, not their name either.
    $posted = $this->actingAs($ada)
        ->postJson('/live/shoutbox/messages', ['body' => 'Wo ist der Lötkurs?'])
        ->assertCreated()
        ->assertJsonPath('authorUsername', 'ada')
        ->assertJsonMissingPath('authorDisplayName');

    chatHandlesExpectNoRealNames($posted->getContent(), $ada, $bob);

    $cursor = (string) Message::withoutBrandScope()->sole()->id;
    app(PostMessage::class)->handle(Room::withoutBrandScope()->sole(), $bob->id, new PostMessageData('Gleich um drei.'));

    // The page Bob opens: Ada's line, by handle, inside the Inertia props.
    $this->actingAs($bob)
        ->get('/live/shoutbox')
        ->assertOk()
        ->assertInertia(function (Assert $page): void {
            $page->component('community/live/Room')
                ->has('room.wall.lines', 2)
                ->where('room.wall.lines.0.authorUsername', 'ada')
                ->missing('room.wall.lines.0.authorDisplayName')
                ->where('room.wall.lines.1.authorUsername', 'bob')
                ->missing('room.wall.lines.1.authorDisplayName');

            // Ada is not Bob: nothing about her but the handle is in the props.
            chatHandlesExpectNoRealNames($page->toArray()['props']['room'], User::query()->where('email', 'ada.private@example.test')->sole());
        });

    // The reconciliation and the scroll-up page: the same shape.
    $after = $this->actingAs($ada)->getJson('/live/shoutbox/messages?after='.$cursor)->assertOk();

    expect($after->json('lines.0.authorUsername'))->toBe('bob')
        ->and($after->json('lines.0'))->not->toHaveKey('authorDisplayName');

    chatHandlesExpectNoRealNames($after->getContent(), $ada, $bob);

    $before = $this->actingAs($bob)->getJson('/live/shoutbox/messages?before='.Message::withoutBrandScope()->orderByDesc('id')->value('id'))->assertOk();

    expect($before->json('lines.0.authorUsername'))->toBe('ada');

    chatHandlesExpectNoRealNames($before->getContent(), $ada, $bob);
});

it('prints the handle in the hub card and keeps the name out of it', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('community', $brand);

    $eventId = (string) Str::ulid();
    $ada = chatHandlesAdmitted($brand, $eventId, 'ada', 'Ada Lovelace');
    $bob = chatHandlesAdmitted($brand, $eventId, 'bob', 'Bob Builder');

    $this->actingAs($ada)->postJson('/live/shoutbox/messages', ['body' => 'Hallo Hub'])->assertCreated();

    $card = null;

    $this->actingAs($bob)->get('/live')->assertOk()->assertInertia(function (Assert $page) use (&$card): void {
        /** @var list<array<string, mixed>> $cards */
        $cards = $page->toArray()['props']['hub']['cards'];
        $card = collect($cards)->firstWhere('key', 'community.shoutbox');
    });

    expect($card)->not->toBeNull()
        ->and($card['payload']['wall']['lines'][0]['authorUsername'])->toBe('ada')
        ->and($card['payload']['wall']['lines'][0])->not->toHaveKey('authorDisplayName');

    chatHandlesExpectNoRealNames($card, $ada);
});

it('prints the handle in the competition and the match room, in the snapshot and in the feeds', function (): void {
    $brand = $this->withBrand();
    ['competition' => $competition, 'match' => $match, 'sides' => $sides] = chatBridgeMatch($brand);

    // The fixture's profiles share one display name ('Ada Lovelace'): the
    // thing that must never reach another player.
    foreach ([$match->id => 'match', $competition->id => 'competition'] as $subject => $kind) {
        $this->actingAs($sides[1])->postJson("/live/rooms/{$kind}/{$subject}/messages", ['body' => 'Server lag in '.$kind])->assertCreated()
            ->assertJsonMissingPath('authorDisplayName');

        $snapshot = $this->actingAs($sides[2])->getJson("/live/rooms/{$kind}/{$subject}/messages")->assertOk();
        $handle = (string) CommunityProfile::query()->whereKey($sides[1]->getKey())->value('username');

        expect($snapshot->json('lines.0.authorUsername'))->toBe($handle)
            ->and($snapshot->json('lines.0'))->not->toHaveKey('authorDisplayName')
            ->and($snapshot->json('lines.0.body'))->toBe('Server lag in '.$kind);

        chatHandlesExpectNoRealNames($snapshot->getContent(), $sides[1], $sides[2]);
        expect($snapshot->getContent())->not->toContain('Ada Lovelace');

        $feed = $this->actingAs($sides[2])->getJson("/live/rooms/{$kind}/{$subject}/messages?after=".str_repeat('0', 26))->assertOk();

        expect($feed->json('lines.0.authorUsername'))->toBe($handle);
        expect($feed->getContent())->not->toContain('Ada Lovelace');
        chatHandlesExpectNoRealNames($feed->getContent(), $sides[1], $sides[2]);
    }
});

it('carries a handle and no name in the presence list, the heartbeat and the presence delta', function (): void {
    if (! communityLiveRedisReachable()) {
        $this->markTestSkipped('Redis is not reachable from this test process.');
    }

    $brand = $this->withBrand();
    $this->activateModule('community', $brand);

    $eventId = (string) Str::ulid();
    $ada = chatHandlesAdmitted($brand, $eventId, 'ada', 'Ada Lovelace');
    $bob = chatHandlesAdmitted($brand, $eventId, 'bob', 'Bob Builder');
    $spy = communityLiveSpy();

    try {
        $this->actingAs($ada)->postJson('/live/shoutbox/presence', ['status' => 'online'])->assertOk();
        $beat = $this->actingAs($bob)->postJson('/live/shoutbox/presence', ['status' => 'online'])->assertOk();

        // Bob's heartbeat answer lists both, by handle.
        expect(array_column($beat->json('presence'), 'username'))->toBe(['ada', 'bob'])
            ->and($beat->json('presence.0'))->not->toHaveKey('displayName');

        chatHandlesExpectNoRealNames($beat->getContent(), $ada, $bob);

        // The delta that went to every subscriber of the channel.
        $deltas = $spy->named('presence.changed');

        expect($deltas)->toHaveCount(2)
            ->and($deltas[1]['payload']['person']['username'])->toBe('bob')
            ->and($deltas[1]['payload']['person'])->not->toHaveKey('displayName');

        chatHandlesExpectNoRealNames($spy->sent, $ada, $bob);

        // The room page opens with the same list.
        $this->actingAs($bob)->get('/live/shoutbox')->assertOk()->assertInertia(function (Assert $page) use ($ada): void {
            $page->has('room.presence', 2)
                ->where('room.presence.0.username', 'ada')
                ->missing('room.presence.0.displayName');

            chatHandlesExpectNoRealNames($page->toArray()['props']['room'], $ada);
        });

        // The panel's snapshot on a competition page carries the list too.
        $snapshot = $this->actingAs($bob)->getJson("/live/rooms/event/{$eventId}/messages")->assertOk();

        expect(array_column($snapshot->json('presence'), 'username'))->toBe(['ada', 'bob']);
        chatHandlesExpectNoRealNames($snapshot->getContent(), $ada, $bob);
    } finally {
        communityLiveRedisCleanup($brand->getKey(), Room::withoutBrandScope()->first(), $ada, $bob);
    }
});

it('broadcasts a posted line and a game line with the handle and no name', function (): void {
    $brand = $this->withBrand();
    $spy = communityLiveSpy();
    ['match' => $match, 'sides' => $sides] = chatBridgeMatch($brand);

    $this->actingAs($sides[1])->postJson("/live/rooms/match/{$match->id}/messages", ['body' => 'gl hf'])->assertCreated();

    $room = Room::withoutBrandScope()->where('subject_id', $match->id)->sole();

    // A linked player's line from the game server rides the same wire.
    communityLiveDispatch(RecordGameLine::class, $room, $sides[2]->getKey(), 'alpha1', 'glhf', 'chat-handles-1');

    $wire = $spy->named('shoutbox.message.posted');

    expect($wire)->toHaveCount(2)
        ->and($wire[0]['payload']['authorUsername'])->toBe(communityLiveHandle($sides[1]))
        ->and($wire[0]['payload']['body'])->toBe('gl hf')
        ->and($wire[1]['payload']['authorUsername'])->toBe(communityLiveHandle($sides[2]))
        ->and($wire[1]['payload']['body'])->toBe('glhf');

    foreach ($wire as $message) {
        expect($message['payload'])->not->toHaveKey('authorDisplayName');
    }

    chatHandlesExpectNoRealNames($spy->sent, $sides[1], $sides[2]);
    expect(json_encode($spy->sent))->not->toContain('Ada Lovelace');
});

it('prints a neutral placeholder, not a name, for an author Community has no handle for', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('community', $brand);
    $spy = communityLiveSpy();

    $eventId = (string) Str::ulid();
    $reader = chatHandlesAdmitted($brand, $eventId, 'reader', 'Rita Reader');

    // Admitted, but Community never projected a profile for this account.
    $stranger = User::factory()->create(['name' => 'Sam Unprojected', 'email' => 'sam.unprojected@example.test']);
    event(hubAdmitted($brand->getKey(), $stranger->id, $eventId));

    $this->actingAs($stranger)->postJson('/live/shoutbox/messages', ['body' => 'Hallo?'])
        ->assertCreated()
        ->assertJsonPath('authorUsername', null)
        ->assertJsonMissingPath('authorDisplayName');

    $feed = $this->actingAs($reader)->getJson('/live/shoutbox/messages?after='.str_repeat('0', 26))->assertOk();

    expect($feed->json('lines.0.authorUsername'))->toBeNull();

    chatHandlesExpectNoRealNames($feed->getContent(), $stranger);
    chatHandlesExpectNoRealNames($spy->sent, $stranger);
    expect($spy->named('shoutbox.message.posted')[0]['payload']['authorUsername'])->toBeNull();
});

it('resolves the handle when a line is read, and stores no name beside the line', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('community', $brand);

    $eventId = (string) Str::ulid();
    $ada = chatHandlesAdmitted($brand, $eventId, 'ada', 'Ada Lovelace');
    $bob = chatHandlesAdmitted($brand, $eventId, 'bob', 'Bob Builder');

    $this->actingAs($ada)->postJson('/live/shoutbox/messages', ['body' => 'Vor der Umbenennung'])->assertCreated();

    CommunityProfile::query()->whereKey($ada->id)->update(['username' => 'ada.l']);

    $feed = $this->actingAs($bob)->getJson('/live/shoutbox/messages?after='.str_repeat('0', 26))->assertOk();

    expect($feed->json('lines.0.authorUsername'))->toBe('ada.l');

    // The row holds the author's id and nothing that reads as a name or an
    // address: an old line cannot print a name the author no longer wants.
    $columns = Schema::getColumnListing((new Message)->getTable());

    expect(array_filter($columns, fn (string $column): bool => str_contains($column, 'name') || str_contains($column, 'email')))->toBe([]);
});

it('keeps real names on the console: the desk inbox and the moderation page', function (): void {
    $brand = $this->withBrand();
    ['match' => $match, 'sides' => $sides] = chatBridgeMatch($brand);

    // Participant requests first: a request to the admin host leaves no brand
    // resolved (`.ai/rules/tests.md`).
    $this->actingAs($sides[1])->postJson("/live/rooms/match/{$match->id}/messages", ['body' => 'server lag'])->assertCreated();
    $this->actingAs($sides[2])->postJson("/live/rooms/match/{$match->id}/messages", ['body' => 'same here'])->assertCreated();

    // The same room, read by a player, has no real-name key.
    $this->actingAs($sides[2])->getJson("/live/rooms/match/{$match->id}/messages")
        ->assertOk()
        ->assertJsonMissingPath('lines.0.authorDisplayName');

    $room = Room::withoutBrandScope()->where('subject_id', $match->id)->sole();
    [, $desk] = competitionOperator(['platform.access-admin', 'competition.record-results']);
    $base = "http://admin.tournaments.test/admin/rooms/match/{$match->id}";
    $handle = (string) CommunityProfile::query()->whereKey($sides[1]->getKey())->value('username');

    // The desk's snapshot carries the handle and, because it is the console,
    // the real name beside it.
    $snapshot = $this->actingAs($desk)->getJson("{$base}/lines")
        ->assertOk()
        ->assertJsonPath('lines.0.authorUsername', $handle)
        ->assertJsonPath('lines.0.authorDisplayName', 'Ada Lovelace');

    $cursor = (string) $snapshot->json('lines.0.id');

    $this->actingAs($desk)->getJson("{$base}/lines?after={$cursor}")
        ->assertOk()
        ->assertJsonPath('lines.0.authorDisplayName', 'Ada Lovelace');

    $this->actingAs($desk)->getJson("{$base}/lines?before=".Message::withoutBrandScope()->orderByDesc('id')->value('id'))
        ->assertOk()
        ->assertJsonPath('lines.0.authorDisplayName', 'Ada Lovelace');

    // The desk's own post comes back with the key (null: the operator has no profile).
    expect($this->actingAs($desk)->postJson("{$base}/lines", ['body' => 'Restarting'])->assertSuccessful()->json())
        ->toHaveKey('authorDisplayName');

    // The shoutbox moderation page's read side is the console's too.
    $desk = app(ModerationDesk::class)->for((string) $room->event_id, $room);

    expect($desk->lines)->not->toBeEmpty()
        ->and($desk->lines[count($desk->lines) - 1]->authorDisplayName)->toBe('Ada Lovelace')
        ->and($desk->lines[count($desk->lines) - 1]->username)->toBe($handle);
});

it('answers a room 404 with no payload while Community is off for the brand', function (): void {
    $brand = $this->withBrand();

    $eventId = (string) Str::ulid();
    $ada = chatHandlesAdmitted($brand, $eventId, 'ada', 'Ada Lovelace');

    foreach (['/live/shoutbox/messages?after='.str_repeat('0', 26), "/live/rooms/event/{$eventId}/messages"] as $url) {
        $response = $this->actingAs($ada)->getJson($url)->assertNotFound();

        chatHandlesExpectNoRealNames($response->getContent(), $ada);
    }

    expect(Room::withoutBrandScope()->count())->toBe(0);
});

it('reads handles for a set of ids and ignores what is no id', function (): void {
    CommunityProfile::query()->create(['id' => '01J00000000000000000000001', 'username' => 'ada', 'display_name' => 'Ada Lovelace']);

    expect(CommunityProfile::usernamesFor([]))->toBe([])
        ->and(CommunityProfile::usernamesFor([null, 7, '01J00000000000000000000009']))->toBe([])
        ->and(CommunityProfile::usernamesFor(['01J00000000000000000000001', '01J00000000000000000000001', null]))
        ->toBe(['01J00000000000000000000001' => 'ada']);
});
