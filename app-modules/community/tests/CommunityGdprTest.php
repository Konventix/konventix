<?php

declare(strict_types=1);

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Konventix\Community\Gdpr\CommunityGdprHandler;
use Konventix\Community\Models\CommunityEventParticipation;
use Konventix\Community\Models\CommunityMember;
use Konventix\Community\Models\CommunityProfile;
use Konventix\Compliance\Enums\DeletionMode;
use Konventix\Compliance\Gdpr\SubjectRef;
use Konventix\Identity\Events\BrandMembershipProfileUpdated;
use Konventix\Identity\Events\UserProfileUpdated;
use Konventix\Identity\Events\UserRegistered;
use Konventix\Registration\Events\RegistrationConfirmed;
use Konventix\Registration\Events\RegistrationSubmitted;

/**
 * Community's contribution to the GDPR fan-out — the profile, membership
 * and event-participation shapes of ADR-0052 §3, read/erased through the
 * same `GdprHandler` contract every other module implements (ADR-0003).
 * Comments and likes are Platform's since ADR-0076; the one thing Community
 * does about them is purging the deleted person's own wall.
 *
 * Rows are arranged by emitting Identity/Registration events, never by
 * inserting the projected read models directly (ProfileProjectionTest /
 * EventParticipationProjectionTest precedent) — except wall comments, which
 * the projections never touch and are written to the interactions table
 * directly.
 */
function communityGdprWallComment(string $brandId, string $wallOwnerId, string $authorId): string
{
    $id = (string) Str::ulid();

    DB::table('interaction_comments')->insert([
        'id' => $id,
        'brand_id' => $brandId,
        'module' => 'community',
        'subject_type' => 'profile',
        'subject_id' => $wallOwnerId,
        'author_user_id' => $authorId,
        'body' => 'Welcome to the wall!',
        'state' => 'visible',
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    return $id;
}

function communityGdprMakeAccount(string $brandId, string $username, string $visibility = 'internal'): string
{
    $userId = (string) Str::ulid();

    event(new UserRegistered(
        userId: $userId,
        brandId: $brandId,
        email: $username.'@example.test',
        displayName: 'Ada Lovelace',
        username: $username,
        locale: 'en',
        registeredAt: now()->toIso8601String(),
    ));

    event(new UserProfileUpdated(
        userId: $userId,
        email: $username.'@example.test',
        displayName: 'Ada Lovelace',
        username: $username,
        tagline: 'Enchantress of numbers',
        statusEmoji: '💡',
        socialLinks: ['mastodon' => 'https://example.test/@'.$username],
        visibility: $visibility,
        listedInAttendees: false,
        locale: 'en',
        updatedAt: now()->toIso8601String(),
    ));

    event(new BrandMembershipProfileUpdated(
        userId: $userId,
        brandId: $brandId,
        avatarUrl: 'https://example.test/'.$username.'/avatar.png',
        bannerUrl: 'https://example.test/'.$username.'/banner.png',
        firstSeenAt: now()->subDays(3)->toIso8601String(),
        updatedAt: now()->toIso8601String(),
    ));

    return $userId;
}

function communityGdprMakeParticipation(string $brandId, string $userId, bool $confirmed = false): string
{
    $registrationId = (string) Str::ulid();
    $eventId = (string) Str::ulid();

    event(new RegistrationSubmitted(
        registrationId: $registrationId,
        registrationTypeId: (string) Str::ulid(),
        eventId: $eventId,
        brandId: $brandId,
        registrantUserId: $userId,
        settlement: 'free',
        confirmationGate: 'automatic',
        submittedAt: now()->toIso8601String(),
    ));

    if ($confirmed) {
        event(new RegistrationConfirmed(
            registrationId: $registrationId,
            registrationTypeId: (string) Str::ulid(),
            eventId: $eventId,
            brandId: $brandId,
            registrantUserId: $userId,
            confirmedAt: now()->toIso8601String(),
            grants: [],
        ));
    }

    return $eventId;
}

it('exports the profile, membership and event participations', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('community', $brand);

    // Frozen so `member_since` (set from `now()->subDays(3)` inside the
    // helper) has a value the assertion below can compare against exactly,
    // rather than merely asserting the key is present.
    Carbon::setTestNow(Carbon::parse('2026-02-01T12:00:00Z'));
    $expectedMemberSince = now()->subDays(3)->toIso8601String();

    $subjectId = communityGdprMakeAccount($brand->getKey(), 'ada-lovelace', 'public');
    communityGdprMakeAccount($brand->getKey(), 'grace-hopper');

    Carbon::setTestNow();

    $eventId = communityGdprMakeParticipation($brand->getKey(), $subjectId, confirmed: true);

    $handler = app(CommunityGdprHandler::class);
    $export = $handler->exportFor(SubjectRef::forUser($subjectId));

    expect($export['profile']['username'])->toBe('ada-lovelace')
        ->and($export['profile']['visibility'])->toBe('public')
        ->and($export['memberships'])->toHaveCount(1)
        ->and($export['memberships'][0]['brand_id'])->toBe($brand->getKey())
        ->and($export['memberships'][0]['member_since'])->toBe($expectedMemberSince)
        ->and($export['memberships'][0]['avatar_url'])->toBe('https://example.test/ada-lovelace/avatar.png')
        ->and($export['memberships'][0]['banner_url'])->toBe('https://example.test/ada-lovelace/banner.png')
        ->and($export)->not->toHaveKeys(['comments', 'reactions'])
        ->and($export['event_participations'])->toHaveCount(1)
        ->and($export['event_participations'][0]['brand_id'])->toBe($brand->getKey())
        ->and($export['event_participations'][0]['event_id'])->toBe($eventId)
        ->and($export['event_participations'][0]['confirmed'])->toBeTrue();
});

it('purges the wall of the deleted person, keeps their comments on other walls, and removes participations, membership and profile', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('community', $brand);

    $subjectId = communityGdprMakeAccount($brand->getKey(), 'ada-lovelace');
    $otherId = communityGdprMakeAccount($brand->getKey(), 'grace-hopper');

    communityGdprMakeParticipation($brand->getKey(), $subjectId);

    $onSubjectsWall = communityGdprWallComment($brand->getKey(), $subjectId, $otherId);
    $onOthersWall = communityGdprWallComment($brand->getKey(), $otherId, $subjectId);

    $handler = app(CommunityGdprHandler::class);
    $handler->delete(SubjectRef::forUser($subjectId), DeletionMode::Erase);

    // The wall goes with the profile; the person's own comment elsewhere is
    // Platform's handler to anonymise, so Community leaves it alone.
    expect(DB::table('interaction_comments')->where('id', $onSubjectsWall)->exists())->toBeFalse()
        ->and(DB::table('interaction_comments')->where('id', $onOthersWall)->exists())->toBeTrue();

    expect(CommunityEventParticipation::withoutBrandScope()->where('user_id', $subjectId)->exists())->toBeFalse()
        ->and(CommunityMember::withoutBrandScope()->where('user_id', $subjectId)->exists())->toBeFalse()
        ->and(CommunityProfile::query()->find($subjectId))->toBeNull();

    // Idempotent: calling again touches nothing further and raises nothing.
    $handler->delete(SubjectRef::forUser($subjectId), DeletionMode::Erase);

    expect(CommunityProfile::query()->find($subjectId))->toBeNull()
        ->and(CommunityMember::withoutBrandScope()->where('user_id', $subjectId)->exists())->toBeFalse();
});

it('no-ops both ways for an email-only subject', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('community', $brand);

    $otherId = communityGdprMakeAccount($brand->getKey(), 'grace-hopper');
    $comment = communityGdprWallComment($brand->getKey(), $otherId, $otherId);

    $handler = app(CommunityGdprHandler::class);
    $subject = SubjectRef::forEmail('nobody@example.test');

    expect($handler->exportFor($subject))->toBe([]);

    $handler->delete($subject, DeletionMode::Erase);

    expect(CommunityProfile::query()->find($otherId))->not->toBeNull()
        ->and(DB::table('interaction_comments')->where('id', $comment)->exists())->toBeTrue();
});
