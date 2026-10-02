<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Konventix\Community\Models\Message;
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
