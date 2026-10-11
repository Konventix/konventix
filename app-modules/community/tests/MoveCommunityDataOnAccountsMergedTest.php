<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Konventix\Community\Models\CommunityEventParticipation;
use Konventix\Community\Models\CommunityMember;
use Konventix\Community\Models\CommunityProfile;
use Konventix\Community\Models\EventPresence;
use Konventix\Community\Models\Message;
use Konventix\Community\Models\Room;
use Konventix\Community\Models\RoomMute;
use Konventix\Identity\Actions\MergeUserAccounts;
use Konventix\Identity\Models\User;
use Konventix\Platform\Models\Brand;

/**
 * #285 (spec B8, operator 2026-10-05: authored content moves): the
 * person's participations, presence, mutes, member rows, chat lines and
 * read markers move to the survivor. The closed account's profile row is
 * deleted — its wall goes with it, as on erasure — so `/u/{old}` answers
 * 404 for everyone.
 */
function communityMergeParticipation(string $brandId, string $userId, string $eventId): CommunityEventParticipation
{
    $participation = new CommunityEventParticipation(['id' => (string) Str::ulid(), 'user_id' => $userId, 'event_id' => $eventId, 'confirmed' => true]);
    $participation->forceFill(['brand_id' => $brandId])->save();

    return $participation;
}

function communityMergeReadMarker(Room $room, string $userId, string $messageId): void
{
    DB::table('community_room_reads')->insert([
        'id' => (string) Str::ulid(),
        'brand_id' => $room->brand_id,
        'room_id' => $room->getKey(),
        'user_id' => $userId,
        'last_read_message_id' => $messageId,
        'updated_at' => now(),
    ]);
}

it('moves participations, presence, mutes, lines and read markers', function (): void {
    $brand = $this->withBrand();
    $survivor = (string) Str::ulid();
    $closed = (string) Str::ulid();
    $participation = communityMergeParticipation($brand->getKey(), $closed, (string) Str::ulid());
    $presence = EventPresence::factory()->create(['user_id' => $closed]);
    $mute = RoomMute::factory()->create(['user_id' => $closed]);
    $line = Message::factory()->create(['author_user_id' => $closed]);
    communityMergeReadMarker($line->room, $closed, $line->getKey());

    $report = identityMergeDispatch($survivor, $closed);

    expect($participation->refresh()->user_id)->toBe($survivor)
        ->and($presence->refresh()->user_id)->toBe($survivor)
        ->and($mute->refresh()->user_id)->toBe($survivor)
        ->and($line->refresh()->author_user_id)->toBe($survivor)
        ->and(DB::table('community_room_reads')->where('user_id', $survivor)->count())->toBe(1)
        ->and(collect(identityMergeLines($report, 'community'))->pluck('count', 'what')->all())->toBe([
            'Event presence' => 1,
            'Read markers' => 1,
            'Event participations' => 1,
            'Room mutes' => 1,
            'Chat lines' => 1,
        ]);
});

it('moves the rows of a second brand too and leaves actor columns and other lines alone', function (): void {
    $brand = $this->withBrand();
    $other = Brand::factory()->create();
    $survivor = (string) Str::ulid();
    $closed = (string) Str::ulid();
    $moderator = (string) Str::ulid();

    $otherParticipation = communityMergeParticipation($other->getKey(), $closed, (string) Str::ulid());
    $otherPresence = EventPresence::factory()->create(['user_id' => $closed, 'brand_id' => $other->getKey()]);
    $otherRoom = Room::factory()->create(['brand_id' => $other->getKey()]);
    $otherLine = Message::factory()->create(['room_id' => $otherRoom->getKey(), 'brand_id' => $other->getKey(), 'author_user_id' => $closed]);
    $otherMute = RoomMute::factory()->create(['room_id' => $otherRoom->getKey(), 'brand_id' => $other->getKey(), 'user_id' => $closed]);
    communityMergeReadMarker($otherRoom, $closed, $otherLine->getKey());

    $systemLine = Message::factory()->system('match_started')->create();
    $strangerLine = Message::factory()->create();
    $mutedByClosed = RoomMute::factory()->create(['muted_by_user_id' => $closed]);
    $moderated = Message::factory()->create();
    $moderated->forceFill(['deleted_by_user_id' => $closed, 'deleted_at' => now(), 'deleted_reason' => 'spam'])->save();

    identityMergeDispatch($survivor, $closed);

    expect($otherParticipation->refresh()->user_id)->toBe($survivor)
        ->and($otherPresence->refresh()->user_id)->toBe($survivor)
        ->and($otherLine->refresh()->author_user_id)->toBe($survivor)
        ->and($otherMute->refresh()->user_id)->toBe($survivor)
        ->and(DB::table('community_room_reads')->where('room_id', $otherRoom->getKey())->value('user_id'))->toBe($survivor)
        ->and($systemLine->refresh()->author_user_id)->toBeNull()
        ->and($strangerLine->refresh()->author_user_id)->not->toBe($survivor)
        ->and($mutedByClosed->refresh()->muted_by_user_id)->toBe($closed)
        ->and($mutedByClosed->user_id)->not->toBe($survivor)
        ->and($moderated->refresh()->deleted_by_user_id)->toBe($closed)
        ->and($moderated->author_user_id)->not->toBe($survivor);
});

it('keeps the survivor rows where both accounts have one and the newer read marker', function (): void {
    $brand = $this->withBrand();
    $survivor = (string) Str::ulid();
    $closed = (string) Str::ulid();
    $eventId = (string) Str::ulid();
    EventPresence::factory()->create(['event_id' => $eventId, 'user_id' => $survivor]);
    EventPresence::factory()->create(['event_id' => $eventId, 'user_id' => $closed]);
    $older = Message::factory()->create();
    $newer = Message::factory()->create(['room_id' => $older->room_id]);
    communityMergeReadMarker($older->room, $survivor, $older->getKey());
    communityMergeReadMarker($older->room, $closed, $newer->getKey());

    $report = identityMergeDispatch($survivor, $closed);

    expect(EventPresence::withoutBrandScope()->where('event_id', $eventId)->pluck('user_id')->all())->toBe([$survivor])
        ->and(DB::table('community_room_reads')->where('room_id', $older->room_id)->pluck('last_read_message_id', 'user_id')->all())->toBe([$survivor => $newer->getKey()])
        ->and(array_column(identityMergeLines($report, 'community', 'conflicts'), 'what'))->toBe(['Presence at an event', 'Read marker in the same room']);
});

it('keeps the door state when either account was checked in at the event', function (): void {
    $this->withBrand();
    $survivor = (string) Str::ulid();
    $closed = (string) Str::ulid();
    [$closedIn, $survivorIn, $neither] = [(string) Str::ulid(), (string) Str::ulid(), (string) Str::ulid()];
    $closedAt = now()->subHour()->startOfSecond();

    EventPresence::factory()->create(['event_id' => $closedIn, 'user_id' => $survivor, 'checked_in' => false, 'last_direction' => null]);
    $closedRow = EventPresence::factory()->create(['event_id' => $closedIn, 'user_id' => $closed, 'checked_in' => true, 'last_direction' => 'in']);
    $closedRow->forceFill(['updated_at' => $closedAt])->saveQuietly();
    EventPresence::factory()->create(['event_id' => $survivorIn, 'user_id' => $survivor, 'checked_in' => true, 'last_direction' => 'in']);
    EventPresence::factory()->create(['event_id' => $survivorIn, 'user_id' => $closed, 'checked_in' => false, 'last_direction' => null]);
    EventPresence::factory()->create(['event_id' => $neither, 'user_id' => $survivor, 'checked_in' => false, 'last_direction' => null]);
    EventPresence::factory()->create(['event_id' => $neither, 'user_id' => $closed, 'checked_in' => false, 'last_direction' => null]);

    identityMergeDispatch($survivor, $closed);

    $rows = EventPresence::withoutBrandScope()->get()->keyBy('event_id');

    expect($rows)->toHaveCount(3)
        ->and($rows[$closedIn]->user_id)->toBe($survivor)
        ->and($rows[$closedIn]->checked_in)->toBeTrue()
        ->and($rows[$closedIn]->last_direction)->toBe('in')
        ->and($rows[$closedIn]->updated_at->equalTo($closedAt))->toBeTrue()
        ->and($rows[$survivorIn]->checked_in)->toBeTrue()
        ->and($rows[$neither]->checked_in)->toBeFalse();
});

it('keeps the survivor read marker when it is the newer one', function (): void {
    $this->withBrand();
    $survivor = (string) Str::ulid();
    $closed = (string) Str::ulid();
    $older = Message::factory()->create();
    $newer = Message::factory()->create(['room_id' => $older->room_id]);
    communityMergeReadMarker($older->room, $survivor, $newer->getKey());
    communityMergeReadMarker($older->room, $closed, $older->getKey());

    $report = identityMergeDispatch($survivor, $closed);

    expect(DB::table('community_room_reads')->where('room_id', $older->room_id)->pluck('last_read_message_id', 'user_id')->all())->toBe([$survivor => $newer->getKey()])
        ->and(identityMergeLines($report, 'community'))->toBe([])
        ->and(array_column(identityMergeLines($report, 'community', 'conflicts'), 'what'))->toBe(['Read marker in the same room']);
});

it('keeps both mutes of the same room, so a mute still in force is never lost', function (): void {
    $this->withBrand();
    $survivor = (string) Str::ulid();
    $closed = (string) Str::ulid();
    $room = Room::factory()->create();
    $expired = RoomMute::factory()->create(['room_id' => $room->getKey(), 'user_id' => $survivor, 'expires_at' => now()->subDay()]);
    $inForce = RoomMute::factory()->create(['room_id' => $room->getKey(), 'user_id' => $closed, 'expires_at' => null]);
    $elsewhere = RoomMute::factory()->create(['user_id' => $closed]);

    $report = identityMergeDispatch($survivor, $closed);

    expect($expired->refresh()->user_id)->toBe($survivor)
        ->and($inForce->refresh()->user_id)->toBe($survivor)
        ->and($elsewhere->refresh()->user_id)->toBe($survivor)
        ->and(RoomMute::strongestInForce($room, $survivor, now())?->getKey())->toBe($inForce->getKey())
        ->and(identityMergeLines($report, 'community'))->toBe([['module' => 'community', 'what' => 'Room mutes', 'count' => 2]])
        ->and(identityMergeLines($report, 'community', 'conflicts'))->toBe([[
            'module' => 'community',
            'what' => 'Mute in the same room',
            'resolution' => 'Both mutes were kept; the stronger one applies.',
        ]]);
});

it('keeps the survivor membership on a shared brand, fills its images and makes the old profile answer 404', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('community', $brand);
    $survivor = communityWallMakeAccount($brand->getKey(), 'kept-handle');
    $closed = communityWallMakeAccount($brand->getKey(), 'old-handle');
    CommunityMember::withoutBrandScope()->where('user_id', $closed->getKey())->update(['avatar_url' => 'https://example.test/old-avatar.png']);

    $this->actingAs($survivor)->get('/u/old-handle')->assertOk();
    $this->app->forgetScopedInstances();

    $report = identityMergeDispatch($survivor->getKey(), $closed->getKey());

    expect(CommunityMember::withoutBrandScope()->where('user_id', $closed->getKey())->exists())->toBeFalse()
        ->and(CommunityMember::withoutBrandScope()->where('user_id', $survivor->getKey())->value('avatar_url'))->toBe('https://example.test/old-avatar.png')
        ->and(CommunityProfile::query()->whereKey($closed->getKey())->exists())->toBeFalse()
        ->and(CommunityProfile::query()->whereKey($survivor->getKey())->exists())->toBeTrue()
        ->and(array_column(identityMergeLines($report, 'community', 'conflicts'), 'what'))->toBe(['Community membership on the same brand', 'Profile page of the closed account']);

    $this->actingAs($survivor)->get('/u/old-handle')->assertNotFound();
});

it('carries a profile block on the closed membership onto the survivor on the same brand', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('community', $brand);
    $survivor = communityWallMakeAccount($brand->getKey(), 'kept-block');
    $closed = communityWallMakeAccount($brand->getKey(), 'old-block');
    $moderator = (string) Str::ulid();
    $hiddenAt = now()->subHour()->startOfSecond();
    CommunityMember::withoutBrandScope()->where('user_id', $closed->getKey())->update([
        'hidden_at' => $hiddenAt,
        'hidden_by_user_id' => $moderator,
        'hidden_reason' => 'Impersonation',
    ]);

    $report = identityMergeDispatch($survivor->getKey(), $closed->getKey());

    $kept = CommunityMember::withoutBrandScope()->where('user_id', $survivor->getKey())->sole();

    expect($kept->hidden_at?->equalTo($hiddenAt))->toBeTrue()
        ->and($kept->hidden_by_user_id)->toBe($moderator)
        ->and($kept->hidden_reason)->toBe('Impersonation')
        ->and(CommunityMember::withoutBrandScope()->where('user_id', $closed->getKey())->exists())->toBeFalse()
        ->and(identityMergeLines($report, 'community', 'conflicts')[1])->toBe([
            'module' => 'community',
            'what' => 'Profile block carried over',
            'resolution' => "The closed account's profile block now applies to the surviving account.",
        ]);
});

it("keeps the survivor's own profile block and does not report a carry", function (): void {
    $brand = $this->withBrand();
    $this->activateModule('community', $brand);
    $survivor = communityWallMakeAccount($brand->getKey(), 'kept-own-block');
    $closed = communityWallMakeAccount($brand->getKey(), 'old-own-block');
    $moderator = (string) Str::ulid();
    CommunityMember::withoutBrandScope()->where('user_id', $survivor->getKey())->update(['hidden_at' => now()->subDay(), 'hidden_by_user_id' => $moderator, 'hidden_reason' => 'Kept reason']);
    CommunityMember::withoutBrandScope()->where('user_id', $closed->getKey())->update(['hidden_at' => now()->subHour(), 'hidden_by_user_id' => (string) Str::ulid(), 'hidden_reason' => 'Lost reason']);

    $report = identityMergeDispatch($survivor->getKey(), $closed->getKey());

    $kept = CommunityMember::withoutBrandScope()->where('user_id', $survivor->getKey())->sole();

    expect($kept->hidden_reason)->toBe('Kept reason')
        ->and($kept->hidden_by_user_id)->toBe($moderator)
        ->and(array_column(identityMergeLines($report, 'community', 'conflicts'), 'what'))->not->toContain('Profile block carried over');
});

it('moves the closed account membership with its block where the survivor has none on that brand', function (): void {
    $brand = $this->withBrand();
    $other = Brand::factory()->create();
    $this->activateModule('community', $brand);
    $this->activateModule('community', $other);
    $survivor = communityWallMakeAccount($brand->getKey(), 'kept-two-brands');
    $closed = communityWallMakeAccount($brand->getKey(), 'old-two-brands');
    event(communityWallMembershipFor($closed->getKey(), $other->getKey()));
    CommunityMember::withoutBrandScope()->where('user_id', $closed->getKey())->where('brand_id', $other->getKey())->update(['hidden_at' => now(), 'hidden_reason' => 'Second brand block']);

    identityMergeDispatch($survivor->getKey(), $closed->getKey());

    $rows = CommunityMember::withoutBrandScope()->where('user_id', $survivor->getKey())->get()->keyBy('brand_id');

    expect($rows)->toHaveCount(2)
        ->and($rows[$brand->getKey()]->hidden_at)->toBeNull()
        ->and($rows[$other->getKey()]->hidden_reason)->toBe('Second brand block');
});

it('changes nothing when the merge is delivered again', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('community', $brand);
    $survivor = communityWallMakeAccount($brand->getKey(), 'kept-again');
    $closed = communityWallMakeAccount($brand->getKey(), 'old-again');
    Message::factory()->create(['author_user_id' => $closed->getKey()]);

    identityMergeDispatch($survivor->getKey(), $closed->getKey());

    expect(identityMergeDispatch($survivor->getKey(), $closed->getKey())->toArray())->toBe(['moved' => [], 'conflicts' => []]);
});

it('previews a merge without moving a row or deleting the profile', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('community', $brand);
    $survivor = communityWallMakeAccount($brand->getKey(), 'kept-preview');
    $closed = communityWallMakeAccount($brand->getKey(), 'old-preview');
    $admin = User::factory()->create();
    $line = Message::factory()->create(['author_user_id' => $closed->getKey()]);
    CommunityMember::withoutBrandScope()->where('user_id', $closed->getKey())->update(['hidden_at' => now(), 'hidden_reason' => 'Preview block']);

    $report = app(MergeUserAccounts::class)->preview($survivor, $closed->email, $admin);

    expect(array_column(identityMergeLines($report, 'community', 'conflicts'), 'what'))->toContain('Profile page of the closed account', 'Profile block carried over')
        ->and($line->refresh()->author_user_id)->toBe((string) $closed->getKey())
        ->and(CommunityMember::withoutBrandScope()->where('user_id', $closed->getKey())->exists())->toBeTrue()
        ->and(CommunityMember::withoutBrandScope()->where('user_id', $survivor->getKey())->value('hidden_at'))->toBeNull()
        ->and(CommunityProfile::query()->whereKey($closed->getKey())->exists())->toBeTrue();
});

it('reports an event both accounts took part in, keeps both participations and stays quiet on a replay (#432)', function (): void {
    $brand = $this->withBrand();
    $survivor = (string) Str::ulid();
    $closed = (string) Str::ulid();
    $shared = (string) Str::ulid();
    communityMergeParticipation($brand->getKey(), $survivor, $shared);
    communityMergeParticipation($brand->getKey(), $closed, $shared);
    communityMergeParticipation($brand->getKey(), $closed, (string) Str::ulid());

    $report = identityMergeDispatch($survivor, $closed);

    expect(CommunityEventParticipation::withoutBrandScope()->where('user_id', $survivor)->count())->toBe(3)
        ->and(identityMergeLines($report, 'community', 'conflicts'))->toBe([[
            'module' => 'community',
            'what' => 'Participation in the same event',
            'resolution' => 'Both participations were kept; the person now has two for this event.',
        ]])
        ->and(identityMergeDispatch($survivor, $closed)->toArray())->toBe(['moved' => [], 'conflicts' => []]);
});
