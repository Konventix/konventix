<?php

declare(strict_types=1);

use Illuminate\Support\Str;
use Konventix\Admission\Events\AdmissionHolderAssigned;
use Konventix\Admission\Events\AdmissionIssued;
use Konventix\Admission\Events\AdmissionOwnershipAnnounced;
use Konventix\Admission\Models\Admission;
use Konventix\Competition\Gdpr\CompetitionGdprHandler;
use Konventix\Competition\Models\AdmissionPresence;
use Konventix\Competition\Models\EligibleRegistration;
use Konventix\Competition\Models\ParticipantProfile;
use Konventix\Compliance\Enums\DeletionMode;
use Konventix\Compliance\Gdpr\SubjectRef;
use Konventix\Identity\Events\UserAnonymized;
use Konventix\Identity\Events\UserProfileUpdated;
use Konventix\Registration\Events\RegistrationConfirmed;
use Konventix\Registration\Events\RegistrationStandingAnnounced;
use Konventix\Registration\Events\RegistrationSubmitted;

/**
 * Competition forgets an erased person for good (#336).
 *
 * Before this, `CompetitionGdprHandler::delete()` deleted the
 * `ParticipantProfile` row outright, and the two backfills that restate a
 * person by ULID for a row this module may never have projected —
 * `registration:announce-standing` (eligibility) and
 * `admission:announce-ownership` (door presence) — recreated exactly what
 * the deletion removed on their next run. The fix is a tombstone
 * (`anonymized_at` set) that every writer of a `user_id`/`holder_user_id` in
 * this module checks first (`ParticipantProfile::isErased()`), reached two
 * ways: Identity's `UserAnonymized` (`Listeners\ForgetAnonymizedParticipant`)
 * and this module's own GDPR handler, both through the shared
 * `Gdpr\ForgetPerson::forever()`.
 *
 * Helpers reused from the module's existing suite: `competitionEligibleUser()`
 * and `competitionParticipantName()` (`tests/Helpers.php`, also used by
 * `EligibilityWithdrawalTest`, `ClaimedTicketEligibilityTest` and
 * `CheckInTest`). `erasedParticipantTestAdmission()` below is this file's own
 * shape of the ordinary-attendee admission `CheckInTest::checkInTestAttendeeScan()`
 * uses, minus the door scan, which none of these tests need.
 */

/**
 * The ordinary-attendee shape (design §6): issued anonymous, then named on
 * `AdmissionHolderAssigned` — the main path `ProjectAdmissionPresence` names.
 * Returns the admission's ULID.
 */
function erasedParticipantTestAdmission(string $brandId, string $eventId, string $holderUserId): string
{
    $registrationId = (string) Str::ulid();

    // The gate asks Admission (ADR-0085): the ticket is a real row too.
    $admissionId = Admission::factory()->forRegistration($registrationId)->assigned($holderUserId)->create([
        'brand_id' => $brandId,
        'event_id' => $eventId,
        'buyer_user_id' => $holderUserId,
    ])->id;

    event(new AdmissionIssued(
        admissionId: $admissionId,
        registrationId: $registrationId,
        eventId: $eventId,
        brandId: $brandId,
        role: 'attendee',
        holderUserId: null,
        issuedAt: now()->toIso8601String(),
        buyerUserId: $holderUserId,
    ));

    event(new AdmissionHolderAssigned(
        admissionId: $admissionId,
        registrationId: $registrationId,
        eventId: $eventId,
        brandId: $brandId,
        holderUserId: $holderUserId,
        viaClaimLink: true,
        assignedAt: now()->toIso8601String(),
    ));

    return $admissionId;
}

it('tombstones the profile on UserAnonymized and drops the person from eligibility and presence', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('competition', $brand);

    $eventId = (string) Str::ulid();
    $userId = (string) Str::ulid();

    competitionConfirmedRegistrant($eventId, $brand->id, $userId);
    competitionParticipantName($userId, 'Erik Erased', 'erik');
    $admissionId = erasedParticipantTestAdmission($brand->id, $eventId, $userId);

    // Standing before the erasure: eligible, a name, a named admission.
    expect(EligibleRegistration::userMayEnter($brand->id, $eventId, $userId))->toBeTrue()
        ->and(ParticipantProfile::isErased($userId))->toBeFalse()
        ->and(AdmissionPresence::withoutBrandScope()->whereKey($admissionId)->value('holder_user_id'))->toBe($userId);

    event(new UserAnonymized(userId: $userId, anonymizedAt: now()->toIso8601String()));

    $profile = ParticipantProfile::query()->whereKey($userId)->firstOrFail();

    expect(ParticipantProfile::isErased($userId))->toBeTrue()
        ->and($profile->display_name)->toBe('—')
        ->and($profile->username)->toBeNull()
        ->and(EligibleRegistration::userMayEnter($brand->id, $eventId, $userId))->toBeFalse()
        // The row stays with its registration; only the person leaves it.
        ->and(EligibleRegistration::withoutBrandScope()->where('event_id', $eventId)->count())->toBe(1)
        ->and(EligibleRegistration::withoutBrandScope()->where('event_id', $eventId)->value('user_id'))->toBeNull()
        ->and(AdmissionPresence::withoutBrandScope()->whereKey($admissionId)->value('holder_user_id'))->toBeNull();
});

it('does not recreate an eligibility row when registration:announce-standing replays a tombstoned registrant', function (): void {
    $brand = $this->withBrand();
    $eventId = (string) Str::ulid();
    $userId = (string) Str::ulid();

    // Tombstoned before this module ever projected a registration for them —
    // `ForgetPerson::forever()`'s `updateOrCreate` is what makes that
    // possible at all.
    event(new UserAnonymized(userId: $userId, anonymizedAt: now()->toIso8601String()));
    expect(ParticipantProfile::isErased($userId))->toBeTrue();

    $registrationId = (string) Str::ulid();

    event(new RegistrationStandingAnnounced(
        registrationId: $registrationId,
        eventId: $eventId,
        brandId: $brand->id,
        registrantUserId: $userId,
        confirmed: true,
    ));

    expect(EligibleRegistration::withoutBrandScope()->where('registration_id', $registrationId)->count())->toBe(0)
        ->and(EligibleRegistration::userMayEnter($brand->id, $eventId, $userId))->toBeFalse();
});

it('keeps the eligibility row and nulls the registrant when registration:announce-standing replays after erasure, following the replayed standing', function (): void {
    // Reviewer fix round 1 (#336): the live and backfill paths must agree
    // with `Gdpr\ForgetPerson::forever()` about what "forget this person"
    // means here — null the reference, keep the row — so a replay after an
    // erasure cannot disagree with the erasure about whether the row exists.
    $brand = $this->withBrand();
    $eventId = (string) Str::ulid();
    $userId = (string) Str::ulid();
    $registrationId = (string) Str::ulid();

    event(new RegistrationSubmitted(
        registrationId: $registrationId,
        registrationTypeId: (string) Str::ulid(),
        eventId: $eventId,
        brandId: $brand->id,
        registrantUserId: $userId,
        settlement: 'free',
        confirmationGate: 'on_submit',
        submittedAt: now()->toIso8601String(),
    ));

    event(new RegistrationConfirmed(
        registrationId: $registrationId,
        registrationTypeId: (string) Str::ulid(),
        eventId: $eventId,
        brandId: $brand->id,
        registrantUserId: $userId,
        confirmedAt: now()->toIso8601String(),
        grants: [],
    ));

    expect(EligibleRegistration::withoutBrandScope()->where('registration_id', $registrationId)->where('user_id', $userId)->exists())->toBeTrue();

    event(new UserAnonymized(userId: $userId, anonymizedAt: now()->toIso8601String()));

    // `ForgetPerson::forever()` already nulled it; the row stays with its
    // registration.
    expect(EligibleRegistration::withoutBrandScope()->where('registration_id', $registrationId)->count())->toBe(1)
        ->and(EligibleRegistration::withoutBrandScope()->where('registration_id', $registrationId)->value('user_id'))->toBeNull();

    // The backfill replays the registration's current standing — still
    // confirmed, say, because Registration itself does not know the
    // registrant was erased.
    event(new RegistrationStandingAnnounced(
        registrationId: $registrationId,
        eventId: $eventId,
        brandId: $brand->id,
        registrantUserId: $userId,
        confirmed: false,
    ));

    $row = EligibleRegistration::withoutBrandScope()->where('registration_id', $registrationId)->firstOrFail();

    expect($row->user_id)->toBeNull()
        ->and($row->is_confirmed)->toBeFalse()
        ->and(EligibleRegistration::userMayEnter($brand->id, $eventId, $userId))->toBeFalse();
});

it('does not restore a tombstoned holder when admission:announce-ownership replays', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('competition', $brand);

    $eventId = (string) Str::ulid();
    $userId = (string) Str::ulid();

    event(new UserAnonymized(userId: $userId, anonymizedAt: now()->toIso8601String()));

    $admissionId = (string) Str::ulid();

    event(new AdmissionOwnershipAnnounced(
        admissionId: $admissionId,
        registrationId: (string) Str::ulid(),
        eventId: $eventId,
        brandId: $brand->id,
        holderUserId: $userId,
        buyerUserId: $userId,
        state: 'assigned',
    ));

    // The row is written by the backfill regardless — only the holder is
    // refused, the way a revoked admission's row would simply be absent.
    $row = AdmissionPresence::withoutBrandScope()->whereKey($admissionId)->first();

    expect($row)->not->toBeNull()
        ->and($row->holder_user_id)->toBeNull()
        ->and(EligibleRegistration::userMayEnter($brand->id, $eventId, $userId))->toBeFalse();
});

it('keeps the tombstone when a later UserProfileUpdated arrives for the same id', function (): void {
    $this->withBrand();
    $userId = (string) Str::ulid();

    competitionParticipantName($userId, 'Erik Erased', 'erik');
    event(new UserAnonymized(userId: $userId, anonymizedAt: now()->toIso8601String()));

    expect(ParticipantProfile::isErased($userId))->toBeTrue();

    // A replay, or a queued update already in flight when the erasure
    // landed: it must not bring the name back.
    event(new UserProfileUpdated(
        userId: $userId,
        email: 'erik@example.test',
        displayName: 'Erik Wieder Da',
        username: 'erik',
        tagline: null,
        statusEmoji: null,
        socialLinks: [],
        visibility: 'internal',
        listedInAttendees: true,
        locale: 'de',
        updatedAt: now()->toIso8601String(),
    ));

    $profile = ParticipantProfile::query()->whereKey($userId)->firstOrFail();

    expect(ParticipantProfile::isErased($userId))->toBeTrue()
        ->and($profile->display_name)->toBe('—')
        ->and($profile->username)->toBeNull();
});

it('leaves tombstones out of the desk person search', function (): void {
    $brand = $this->withBrand();
    $eventId = (string) Str::ulid();
    $userId = (string) Str::ulid();

    competitionEligibleUser($eventId, $brand->id, $userId);
    competitionParticipantName($userId, 'Findbar Fritz', 'fritz');

    expect(ParticipantProfile::searchEligible($brand->id, $eventId, 'Fritz')->pluck('user_id')->all())
        ->toBe([$userId]);

    event(new UserAnonymized(userId: $userId, anonymizedAt: now()->toIso8601String()));

    expect(ParticipantProfile::searchEligible($brand->id, $eventId, 'Fritz')->all())->toBe([]);
});

it('tombstones rather than deletes on the GDPR handler path', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('competition', $brand);

    $eventId = (string) Str::ulid();
    $userId = (string) Str::ulid();

    competitionConfirmedRegistrant($eventId, $brand->id, $userId);
    competitionParticipantName($userId, 'Gustav Gelöscht', 'gustav');
    $admissionId = erasedParticipantTestAdmission($brand->id, $eventId, $userId);

    (new CompetitionGdprHandler)->delete(SubjectRef::forUser($userId), DeletionMode::Erase);

    $profile = ParticipantProfile::query()->whereKey($userId)->first();

    expect($profile)->not->toBeNull()
        ->and($profile->display_name)->toBe('—')
        ->and($profile->username)->toBeNull()
        ->and($profile->anonymized_at)->not->toBeNull()
        ->and(ParticipantProfile::isErased($userId))->toBeTrue()
        ->and(EligibleRegistration::withoutBrandScope()->where('event_id', $eventId)->value('user_id'))->toBeNull()
        ->and(AdmissionPresence::withoutBrandScope()->whereKey($admissionId)->value('holder_user_id'))->toBeNull();
});
