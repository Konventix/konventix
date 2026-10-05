<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Konventix\Community\Models\Message;
use Konventix\Community\Rooms\EventRoomSubject;
use Konventix\Identity\Events\BrandMembershipProfileUpdated;
use Konventix\Identity\Events\UserProfileUpdated;
use Konventix\Identity\Events\UserRegistered;
use Konventix\Identity\Models\User;
use Konventix\Platform\Models\Permission as PermissionModel;
use Konventix\Platform\Models\Role;
use Konventix\Platform\Rooms\RoomSubjectRegistry;
use Konventix\Platform\Rooms\RoomSubjectType;
use Spatie\Permission\PermissionRegistrar;

/**
 * Shared fixtures for this module's tests: a projected community account
 * and an admitted participant. Pest helpers are process-global, so the
 * names keep their original prefixes.
 */
function communityWallProfileUpdatedFor(string $userId, string $username, string $visibility = 'internal'): UserProfileUpdated
{
    return new UserProfileUpdated(
        userId: $userId,
        email: $username.'@example.test',
        displayName: 'Ada Lovelace',
        username: $username,
        tagline: null,
        statusEmoji: null,
        socialLinks: [],
        visibility: $visibility,
        listedInAttendees: false,
        locale: 'en',
        updatedAt: now()->toIso8601String(),
    );
}

function communityWallMembershipFor(string $userId, string $brandId): BrandMembershipProfileUpdated
{
    return new BrandMembershipProfileUpdated(
        userId: $userId,
        brandId: $brandId,
        avatarUrl: null,
        bannerUrl: null,
        firstSeenAt: now()->subDays(3)->toIso8601String(),
        updatedAt: now()->toIso8601String(),
    );
}

/**
 * Registers the account (real `User` row for actingAs()), projects a
 * `CommunityProfile` at the given visibility, and projects a
 * `CommunityMember` row on the given brand — a fully resolvable member, so
 * a comment they post has an `authorUsername` the page can render.
 */
function communityWallMakeAccount(string $brandId, ?string $username = null, string $visibility = 'internal'): User
{
    $user = $username === null ? User::factory()->create() : User::factory()->create(['username' => $username]);
    $username ??= $user->username;

    event(new UserRegistered(
        userId: $user->getKey(),
        brandId: $brandId,
        email: $user->email,
        displayName: 'Ada Lovelace',
        username: $username,
        locale: 'en',
        registeredAt: now()->toIso8601String(),
    ));

    event(communityWallProfileUpdatedFor($user->getKey(), $username, $visibility));
    event(communityWallMembershipFor($user->getKey(), $brandId));

    return $user;
}

/**
 * A member the door let in to `$eventId`, arranged the way production
 * arranges it: Admission's `ParticipantAdmitted` (Platform's shared
 * `hubAdmitted()`), which Platform projects into the hub's access and —
 * only where `community` is on — Community into its badge.
 */
function shoutboxActivationAdmitted(string $brandId, string $eventId): User
{
    $user = User::factory()->create();

    event(hubAdmitted($brandId, $user->id, $eventId));

    return $user;
}

/**
 * A report on a shoutbox line as the interactions service stores it
 * (ADR-0076) — written to the table directly, as Platform's models are off
 * limits to other modules. Returns the report's id.
 */
function communityReportOnLine(Message $message, ?string $reporterId = null, ?string $note = null, string $state = 'open', ?string $resolvedBy = null): string
{
    $id = (string) Str::ulid();

    DB::table('interaction_reports')->insert([
        'id' => $id,
        'brand_id' => $message->brand_id,
        'reporter_user_id' => $reporterId ?? (string) Str::ulid(),
        'module' => 'community',
        'subject_type' => 'message',
        'subject_id' => $message->id,
        'event_id' => null,
        'reason' => 'other',
        'note' => $note,
        'state' => $state,
        'resolution' => $state === 'open' ? null : 'none',
        'resolved_by_user_id' => $resolvedBy,
        'resolved_at' => $state === 'open' ? null : now(),
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    return $id;
}

/**
 * A fresh room registry with Community's own `event` kind plus the given
 * fixture types, bound for the rest of the test. The application's registry
 * already holds Competition's kinds (slice 2), which a fixture of the same
 * kind would collide with; `RoomAccess` and `RoomResolver` resolve the
 * registry per call, so they see this one.
 */
function roomsFreshRegistry(RoomSubjectType ...$types): RoomSubjectRegistry
{
    $registry = new RoomSubjectRegistry;
    $registry->register(new EventRoomSubject);

    foreach ($types as $type) {
        $registry->register($type);
    }

    app()->instance(RoomSubjectRegistry::class, $registry);

    return $registry;
}

/**
 * Grants one brand-scoped capability the way production does: a role row on
 * the brand's team and an assignment carrying the brand (ADR-0013), and the
 * spatie team left on that brand the way `ResolveBrand` leaves it for a
 * request. Without the team every permission check in the test runs on the
 * null team and answers "no" — so the moderator the hard-gate tests expect
 * to be refused would be refused for want of any permission at all, not by
 * the gate (S15-1). This is the one grant helper the room tests use.
 */
function roomsGrant(User $user, string $brandId, string $permission): User
{
    $registrar = app(PermissionRegistrar::class);
    $registrar->setPermissionsTeamId($brandId);

    PermissionModel::query()->firstOrCreate(['name' => $permission, 'guard_name' => 'web']);

    $role = Role::query()->create([
        'name' => 'Rooms '.Str::lower(Str::random(6)),
        'guard_name' => 'web',
        'brand_id' => $brandId,
    ]);
    $role->givePermissionTo([$permission]);

    $user->assignRole($role);
    $user->unsetRelation('roles');
    $registrar->forgetCachedPermissions();

    return $user;
}

/**
 * A projected member whose profile carries content a moderator reads: a
 * tagline, a status emoji and one social link. Shared by the profile
 * report and moderation tests (Pest helpers are process-global, and a
 * helper a second file calls lives here, `.ai/rules/tests.md`).
 */
function communityModeratedAccount(string $brandId, string $username, string $tagline = 'Hello there', string $visibility = 'public'): User
{
    $user = communityWallMakeAccount($brandId, $username, $visibility);

    $user->forceFill(['tagline' => $tagline, 'status_emoji' => '🚀', 'social_links' => ['steam' => 'ada-steam']])->save();

    event(new UserProfileUpdated(
        userId: (string) $user->getKey(),
        email: $user->email,
        displayName: 'Ada Lovelace',
        username: $username,
        tagline: $tagline,
        statusEmoji: '🚀',
        socialLinks: ['steam' => 'ada-steam'],
        visibility: $visibility,
        listedInAttendees: false,
        locale: 'en',
        updatedAt: now()->toIso8601String(),
    ));

    return $user;
}
