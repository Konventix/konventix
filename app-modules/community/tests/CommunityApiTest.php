<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Konventix\Community\Actions\HideProfile;
use Konventix\Community\Models\CommunityMember;
use Konventix\Community\Models\EventSummary;
use Konventix\Community\Models\Message;
use Konventix\Community\Models\Room;
use Konventix\Community\Models\RoomMute;
use Konventix\Identity\Models\User;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Brands\BrandContext;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Modules\ModuleGate;
use Laravel\Pennant\Feature;

/**
 * Community's moderation desk through the token API (#737): the console's
 * Queries and Actions, the reach check inside the Query, the writes audited
 * with the token. Helper names are prefixed `communityApi`.
 */
/**
 * @param  list<string>|null  $permissions
 * @return array{secret: string, brand: Brand, event: string, room: Room}
 */
function communityApiWorld(?array $permissions = null): array
{
    [$operator, , $secret] = apiTokenFor($permissions ?? ['community.moderate-community', 'platform.moderate-interactions']);
    $brand = Brand::factory()->create(['operator_id' => $operator->getKey(), 'slug' => 'sxlan']);
    app(BrandContext::class)->set($brand);
    test()->activateModule('community', $brand);
    $event = communityApiEvent($brand);

    return ['secret' => $secret, 'brand' => $brand, 'event' => $event, 'room' => Room::factory()->create(['subject_id' => $event])];
}

/** An event Community knows (its projection); the event room's subject must exist. */
function communityApiEvent(Brand $brand): string
{
    $event = (string) Str::ulid();
    EventSummary::withoutEvents(static fn () => EventSummary::withoutBrandScope()->forceCreate(['brand_id' => $brand->getKey(), 'event_id' => $event]));

    return $event;
}

/** @return list<string> */
function communityApiAudited(): array
{
    return DB::table('audit_log_entries')->where('action', 'like', 'community.%')->orderBy('occurred_at')->orderBy('id')->pluck('action')->all();
}

it('reads the desk with its lines and mutes, and records the personal-data read', function (): void {
    ['secret' => $secret, 'brand' => $brand, 'event' => $event, 'room' => $room] = communityApiWorld();
    $author = communityWallMakeAccount((string) $brand->getKey(), 'ada');
    Message::factory()->for($room)->create(['author_user_id' => $author->getKey(), 'body' => 'Hello wall']);
    RoomMute::factory()->create(['room_id' => $room->id, 'user_id' => $author->getKey()]);

    $this->getJson(apiUrl("brands/sxlan/events/{$event}/shoutbox"), apiHeaders($secret))
        ->assertOk()
        ->assertJsonPath('data.room.id', $room->id)
        ->assertJsonPath('data.lines.0.body', 'Hello wall')
        ->assertJsonPath('data.mutes.0.userId', $author->getKey());

    expect(DB::table('audit_log_entries')->where('action', 'extensibility.api.personal-data-read')->exists())->toBeTrue();
});

it('shows an empty desk, not an error, for an event with no wall or one of another brand', function (): void {
    ['secret' => $secret, 'brand' => $brand] = communityApiWorld();
    $other = Brand::factory()->create(['operator_id' => $brand->operator_id, 'slug' => 'other']);
    $this->activateModule('community', $other);
    app(BrandContext::class)->set($other);
    $foreign = Room::factory()->create(['subject_id' => communityApiEvent($other)]);
    Message::factory()->for($foreign)->create(['body' => 'Secret']);

    $this->getJson(apiUrl("brands/sxlan/events/{$foreign->subject_id}/shoutbox"), apiHeaders($secret))
        ->assertOk()->assertJsonPath('data.room', null)->assertJsonPath('data.lines', []);
    $this->getJson(apiUrl('brands/sxlan/events/'.Str::ulid().'/shoutbox'), apiHeaders($secret))
        ->assertOk()->assertJsonPath('data.room', null);
});

it('locks and unlocks a wall, removes a line, mutes and unmutes, each audited with the token', function (): void {
    ['secret' => $secret, 'brand' => $brand, 'event' => $event, 'room' => $room] = communityApiWorld();
    $headers = apiHeaders($secret);
    $person = communityWallMakeAccount((string) $brand->getKey(), 'ada');
    $line = Message::factory()->for($room)->create(['author_user_id' => $person->getKey(), 'body' => 'Bad']);
    $base = "brands/sxlan/events/{$event}/shoutbox";

    $this->postJson(apiUrl("{$base}/lock"), ['reason' => 'Calm down'], $headers)->assertOk()->assertJsonPath('data.lockedReason', 'Calm down');
    expect($room->fresh()->locked_at)->not->toBeNull()->and($room->fresh()->locked_by_user_id)->toBeNull();
    $this->deleteJson(apiUrl("{$base}/lock"), [], $headers)->assertOk()->assertJsonPath('data.lockedAt', null);

    $this->deleteJson(apiUrl("{$base}/messages/{$line->id}"), [], $headers)->assertStatus(422);
    $this->deleteJson(apiUrl("{$base}/messages/{$line->id}"), ['reason' => 'Insult'], $headers)->assertNoContent();
    expect($line->fresh()->deleted_reason)->toBe('Insult');

    $this->postJson(apiUrl("{$base}/mutes/{$person->getKey()}"), ['reason' => 'Spam', 'minutes' => 10], $headers)->assertNoContent();
    expect(RoomMute::withoutBrandScope()->where('user_id', $person->getKey())->sole()->muted_by_user_id)->toBeNull();
    $this->deleteJson(apiUrl("{$base}/mutes/{$person->getKey()}"), [], $headers)->assertNoContent();

    expect(communityApiAudited())->toBe(['community.room-locked', 'community.room-unlocked', 'community.message-removed', 'community.participant-muted', 'community.participant-unmuted']);
    expect(DB::table('audit_log_entries')->where('action', 'community.room-locked')->value('actor_type'))->toBe('api_token');
});

it('refuses a mute for an account Community does not know, and a reason that is too long or missing', function (): void {
    ['secret' => $secret, 'event' => $event] = communityApiWorld();
    $headers = apiHeaders($secret);

    $this->postJson(apiUrl("brands/sxlan/events/{$event}/shoutbox/mutes/".Str::ulid()), ['reason' => 'x'], $headers)->assertNotFound();
    $this->postJson(apiUrl("brands/sxlan/events/{$event}/shoutbox/mutes/".Str::ulid()), [], $headers)->assertStatus(422);
    $this->postJson(apiUrl("brands/sxlan/events/{$event}/shoutbox/lock"), ['reason' => str_repeat('a', 256)], $headers)->assertStatus(422);
    expect(RoomMute::withoutBrandScope()->count())->toBe(0);
});

it('refuses the writes without the capability and changes nothing', function (): void {
    ['secret' => $secret, 'event' => $event, 'room' => $room] = communityApiWorld(['platform.moderate-interactions']);
    $headers = apiHeaders($secret);

    $this->getJson(apiUrl("brands/sxlan/events/{$event}/shoutbox"), $headers)->assertForbidden();
    $this->postJson(apiUrl("brands/sxlan/events/{$event}/shoutbox/lock"), [], $headers)->assertForbidden();
    expect($room->fresh()->locked_at)->toBeNull()->and(communityApiAudited())->toBe([]);
});

it('treats another brand\'s room as not found even where the token reaches both brands', function (): void {
    ['secret' => $secret, 'brand' => $brand] = communityApiWorld();
    $other = Brand::factory()->create(['operator_id' => $brand->operator_id, 'slug' => 'other']);
    $this->activateModule('community', $other);
    app(BrandContext::class)->set($other);
    $foreign = Room::factory()->create(['subject_id' => communityApiEvent($other)]);
    $line = Message::factory()->for($foreign)->create();
    $headers = apiHeaders($secret);

    $this->postJson(apiUrl("brands/sxlan/events/{$foreign->subject_id}/shoutbox/lock"), [], $headers)->assertNotFound();
    $this->deleteJson(apiUrl("brands/sxlan/events/{$foreign->subject_id}/shoutbox/messages/{$line->id}"), ['reason' => 'x'], $headers)->assertNotFound();
    // And the other brand's own path is fine: the token reaches it.
    $this->postJson(apiUrl("brands/other/events/{$foreign->subject_id}/shoutbox/lock"), [], $headers)->assertOk();

    expect(Room::withoutBrandScope()->whereKey($foreign->id)->value('locked_at'))->not->toBeNull()
        ->and(Message::withoutBrandScope()->whereKey($line->id)->value('deleted_at'))->toBeNull();
});

it('refuses a brand outside the token\'s scope and a brand with Community off', function (): void {
    ['secret' => $secret, 'brand' => $brand, 'event' => $event, 'room' => $room] = communityApiWorld();
    $headers = apiHeaders($secret);

    $this->postJson(apiUrl("brands/nowhere/events/{$event}/shoutbox/lock"), [], $headers)->assertNotFound();

    Feature::for($brand)->deactivate(app(ModuleGate::class)->featureName('community'));
    $this->postJson(apiUrl("brands/sxlan/events/{$event}/shoutbox/lock"), [], $headers)->assertForbidden();
    $this->getJson(apiUrl("brands/sxlan/events/{$event}/shoutbox"), $headers)->assertForbidden();
    expect($room->fresh()->locked_at)->toBeNull();
});

it('writes nothing in a dry run', function (): void {
    ['secret' => $secret, 'event' => $event, 'room' => $room] = communityApiWorld();

    $this->postJson(apiUrl("brands/sxlan/events/{$event}/shoutbox/lock?dryRun=true"), [], apiHeaders($secret))->assertOk();
    expect($room->fresh()->locked_at)->toBeNull()->and(communityApiAudited())->toBe([]);
});

it('lists the blocked profiles of the path\'s brand and unblocks one, audited', function (): void {
    ['secret' => $secret, 'brand' => $brand] = communityApiWorld();
    $headers = apiHeaders($secret);
    $owner = communityWallMakeAccount((string) $brand->getKey(), 'blocked');
    $owner2 = communityWallMakeAccount((string) $brand->getKey(), 'other-block');
    $other = Brand::factory()->create(['operator_id' => $brand->operator_id, 'slug' => 'other']);
    $this->activateModule('community', $other);
    event(communityWallMembershipFor((string) $owner2->getKey(), (string) $other->getKey()));
    $moderator = (string) User::factory()->create()->getKey();
    $hide = fn (User $user, string $brandId) => app(ActionDispatcher::class)->as(Actor::system('test'))->dispatch(HideProfile::class, (string) $user->getKey(), $brandId, 'Reason', $moderator);
    $hide($owner, (string) $brand->getKey());
    $hide($owner2, (string) $other->getKey());

    $this->getJson(apiUrl('brands/sxlan/community/profiles/hidden'), $headers)
        ->assertOk()->assertJsonPath('meta.count', 1)->assertJsonPath('data.0.id', $owner->getKey())->assertJsonPath('data.0.hiddenReason', 'Reason');

    // The other brand's block is not reachable through this brand's path.
    $this->deleteJson(apiUrl("brands/sxlan/community/profiles/{$owner2->getKey()}/hidden"), [], $headers)->assertNoContent();
    expect(CommunityMember::withoutBrandScope()->where('user_id', $owner2->getKey())->where('brand_id', $other->getKey())->value('hidden_at'))->not->toBeNull();

    $this->deleteJson(apiUrl("brands/sxlan/community/profiles/{$owner->getKey()}/hidden"), [], $headers)->assertNoContent();
    expect(CommunityMember::withoutBrandScope()->where('user_id', $owner->getKey())->where('brand_id', $brand->getKey())->value('hidden_at'))->toBeNull()
        ->and(DB::table('audit_log_entries')->where('action', 'community.profile.unhidden')->value('actor_type'))->toBe('api_token');
});

it('refuses the blocked-profile list and unblock without the moderation capability', function (): void {
    ['secret' => $secret, 'brand' => $brand] = communityApiWorld(['community.moderate-community']);
    $owner = communityWallMakeAccount((string) $brand->getKey(), 'blocked');
    app(ActionDispatcher::class)->as(Actor::system('test'))->dispatch(HideProfile::class, (string) $owner->getKey(), (string) $brand->getKey(), 'Reason', (string) Str::ulid());

    $this->getJson(apiUrl('brands/sxlan/community/profiles/hidden'), apiHeaders($secret))->assertForbidden();
    $this->deleteJson(apiUrl("brands/sxlan/community/profiles/{$owner->getKey()}/hidden"), [], apiHeaders($secret))->assertForbidden();
    expect(CommunityMember::withoutBrandScope()->where('user_id', $owner->getKey())->value('hidden_at'))->not->toBeNull();
});

it('blocks a profile with a reason the owner is told, audits the token, keeps the first block, and lists it', function (): void {
    ['secret' => $secret, 'brand' => $brand] = communityApiWorld();
    $headers = apiHeaders($secret);
    $owner = communityWallMakeAccount((string) $brand->getKey(), 'target');
    $url = "brands/sxlan/community/profiles/{$owner->getKey()}/hidden";

    $this->postJson(apiUrl($url), [], $headers)->assertStatus(422);
    $this->postJson(apiUrl($url), ['reason' => str_repeat('a', 256)], $headers)->assertStatus(422);
    $this->postJson(apiUrl($url), ['reason' => 'Harassment'], $headers)->assertNoContent();
    $this->postJson(apiUrl($url), ['reason' => 'Second'], $headers)->assertNoContent();

    $member = CommunityMember::withoutBrandScope()->where('user_id', $owner->getKey())->where('brand_id', $brand->getKey())->sole();
    expect($member->hidden_at)->not->toBeNull()
        ->and($member->hidden_reason)->toBe('Harassment')
        ->and($member->hidden_by_user_id)->toBeNull()
        ->and(DB::table('audit_log_entries')->where('action', 'community.profile.hidden')->sole()->actor_type)->toBe('api_token');

    $this->getJson(apiUrl('brands/sxlan/community/profiles/hidden'), $headers)->assertJsonPath('data.0.hiddenReason', 'Harassment');
});

it('refuses a block without the capability, for an unknown or another brand\'s person, with Community off, and writes nothing in a dry run', function (): void {
    ['secret' => $secret, 'brand' => $brand] = communityApiWorld();
    $headers = apiHeaders($secret);
    $owner = communityWallMakeAccount((string) $brand->getKey(), 'target');
    $other = Brand::factory()->create(['operator_id' => $brand->operator_id, 'slug' => 'other']);
    $this->activateModule('community', $other);
    $stranger = communityWallMakeAccount((string) $other->getKey(), 'stranger');
    $body = ['reason' => 'Nope'];
    $hiddenAt = fn (User $user) => CommunityMember::withoutBrandScope()->where('user_id', $user->getKey())->value('hidden_at');

    // Another brand's person through this brand's path, and an unknown id: 404.
    $this->postJson(apiUrl("brands/sxlan/community/profiles/{$stranger->getKey()}/hidden"), $body, $headers)->assertNotFound();
    $this->postJson(apiUrl('brands/sxlan/community/profiles/'.Str::ulid().'/hidden'), $body, $headers)->assertNotFound();

    $this->postJson(apiUrl("brands/sxlan/community/profiles/{$owner->getKey()}/hidden?dryRun=true"), $body, $headers)->assertNoContent();
    expect($hiddenAt($owner))->toBeNull()->and(DB::table('audit_log_entries')->where('action', 'community.profile.hidden')->exists())->toBeFalse();

    Feature::for($brand)->deactivate(app(ModuleGate::class)->featureName('community'));
    $this->postJson(apiUrl("brands/sxlan/community/profiles/{$owner->getKey()}/hidden"), $body, $headers)->assertForbidden();
    expect($hiddenAt($owner))->toBeNull();
});

it('refuses a block without the moderation capability', function (): void {
    ['secret' => $secret, 'brand' => $brand] = communityApiWorld(['community.moderate-community']);
    $owner = communityWallMakeAccount((string) $brand->getKey(), 'target');

    $this->postJson(apiUrl("brands/sxlan/community/profiles/{$owner->getKey()}/hidden"), ['reason' => 'Nope'], apiHeaders($secret))->assertForbidden();
    expect(CommunityMember::withoutBrandScope()->where('user_id', $owner->getKey())->value('hidden_at'))->toBeNull();
});
