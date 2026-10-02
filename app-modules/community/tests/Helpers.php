<?php

declare(strict_types=1);

use Konventix\Identity\Events\BrandMembershipProfileUpdated;
use Konventix\Identity\Events\UserProfileUpdated;
use Konventix\Identity\Events\UserRegistered;
use Konventix\Identity\Models\User;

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
