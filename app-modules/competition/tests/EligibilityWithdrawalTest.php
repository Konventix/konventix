<?php

declare(strict_types=1);

use Illuminate\Support\Str;
use Konventix\Admission\Events\AdmissionIssued;
use Konventix\Admission\Events\AdmissionOwnershipAnnounced;
use Konventix\Admission\Events\AdmissionRevoked;
use Konventix\Competition\Actions\CreateTeam;
use Konventix\Competition\Actions\EnterCompetition;
use Konventix\Competition\Actions\ExpressInterest;
use Konventix\Competition\Actions\FillIncompleteEntrant;
use Konventix\Competition\Actions\JoinTeamByCode;
use Konventix\Competition\Enums\EntrantState;
use Konventix\Competition\Exceptions\CompetitionEntryException;
use Konventix\Competition\Models\AdmissionPresence;
use Konventix\Competition\Models\Competition;
use Konventix\Competition\Models\CompetitionTeam;
use Konventix\Competition\Models\Discipline;
use Konventix\Competition\Models\EligibleRegistration;
use Konventix\Competition\Models\ParticipantProfile;
use Konventix\Platform\Brands\BrandContext;
use Konventix\Registration\Events\RegistrationCancelled;
use Konventix\Registration\Events\RegistrationRejected;
use Konventix\Registration\Events\RegistrationStandingAnnounced;

/**
 * The §5.1 gate is a ticket in one's own name (D-CMP-40) and hears that the
 * ticket was revoked (the presence projection deletes the row on
 * `AdmissionRevoked`). A ticket that never emitted its events can be
 * announced into it (`admission:announce-ownership`), and a confirmed
 * registration opens nothing at all.
 *
 * Every refusal below is asked of the same person twice: once while their
 * ticket stands, where the call succeeds or would, and once after it was
 * revoked. So a refusal cannot pass because the setup was broken.
 *
 * Helper names prefixed: Pest helpers are process-global across every
 * module's test files (`.ai/rules/tests.md`).
 */

/**
 * A ticket in the person's own name, the only sanctioned way: Admission's
 * contract event. Returns the admission's ULID.
 */
function eligibilityTestTicket(string $eventId, string $brandId, string $userId): string
{
    $admissionId = (string) Str::ulid();

    event(new AdmissionIssued(
        admissionId: $admissionId,
        registrationId: (string) Str::ulid(),
        eventId: $eventId,
        brandId: $brandId,
        role: 'attendee',
        holderUserId: $userId,
        issuedAt: now()->toIso8601String(),
    ));

    return $admissionId;
}

/** The ticket is revoked, e.g. because the booking behind it was refunded. */
function eligibilityTestRevoke(string $admissionId, string $eventId, string $brandId): void
{
    event(new AdmissionRevoked(
        admissionId: $admissionId,
        registrationId: (string) Str::ulid(),
        eventId: $eventId,
        brandId: $brandId,
        revokedByUserId: null,
        reasonCode: 'registration_cancelled',
        revokedAt: now()->toIso8601String(),
    ));
}

it('refuses a person whose ticket was revoked everywhere the §5.1 gate stands: enter, join, interest, fill-up and the person search', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('competition', $brand);
    $eventId = (string) Str::ulid();

    // Team size 2, so one captain enters as `incomplete` and the desk has a
    // slot to fill.
    $competition = Competition::factory()->create([
        'discipline_id' => Discipline::factory()->teamSize(2)->create()->getKey(),
        'event_id' => $eventId,
    ]);

    $captain = competitionEligibleUser($eventId, $brand->id);

    $guest = (string) Str::ulid();
    $admissionId = eligibilityTestTicket($eventId, $brand->id, $guest);
    competitionParticipantName($guest, 'Revoked Rita', 'rita');

    // Standing: the gate lets the guest in, and the search finds her.
    expect(EligibleRegistration::userMayEnter($brand->id, $eventId, $guest))->toBeTrue()
        ->and(ParticipantProfile::searchEligible($brand->id, $eventId, 'Rita')->pluck('user_id')->all())->toBe([$guest]);

    $team = app(CreateTeam::class)->handle($brand->id, $eventId, 'Kellerkinder', $captain);
    $entrant = app(EnterCompetition::class)->handle($competition, $team, [$captain]);
    expect($entrant->state)->toBe(EntrantState::Incomplete);

    // Her own team, formed while the ticket stood, entered only after the refund.
    $ownTeam = app(CreateTeam::class)->handle($brand->id, $eventId, 'Ritas Team', $guest);

    eligibilityTestRevoke($admissionId, $eventId, $brand->id);

    expect(EligibleRegistration::userMayEnter($brand->id, $eventId, $guest))->toBeFalse()
        ->and(ParticipantProfile::searchEligible($brand->id, $eventId, 'Rita')->all())->toBe([]);

    expect(fn () => app(EnterCompetition::class)->handle($competition, $ownTeam, $ownTeam->memberUserIds()))
        ->toThrow(CompetitionEntryException::class);
    expect(fn () => app(CreateTeam::class)->handle($brand->id, $eventId, 'Noch ein Team', $guest))
        ->toThrow(CompetitionEntryException::class);
    expect(fn () => app(JoinTeamByCode::class)->handle($brand->id, (string) $team->refresh()->invite_code, $guest))
        ->toThrow(CompetitionEntryException::class);
    expect(fn () => app(ExpressInterest::class)->handle($competition, $guest, 'Suche Team'))
        ->toThrow(CompetitionEntryException::class);
    expect(fn () => app(FillIncompleteEntrant::class)->handle($entrant->refresh(), [$guest]))
        ->toThrow(CompetitionEntryException::class);

    // Nothing of it landed: one member on the captain's team, no entry for hers.
    expect(CompetitionTeam::query()->whereKey($team->id)->firstOrFail()->memberUserIds())->toBe([$captain])
        ->and($entrant->refresh()->state)->toBe(EntrantState::Incomplete)
        ->and($competition->entrants()->where('competition_team_id', $ownTeam->id)->exists())->toBeFalse();
});

it('lets nobody in, and nothing happen, on a confirmed registration alone, and opens everything once a ticket stands (D-CMP-40)', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('competition', $brand);
    $eventId = (string) Str::ulid();

    $competition = Competition::factory()->create(['event_id' => $eventId]);
    $userId = competitionConfirmedRegistrant($eventId, $brand->id);

    expect(EligibleRegistration::withoutBrandScope()->where('user_id', $userId)->where('is_confirmed', true)->exists())->toBeTrue()
        ->and(EligibleRegistration::userMayEnter($brand->id, $eventId, $userId))->toBeFalse();

    expect(fn () => app(CreateTeam::class)->handle($brand->id, $eventId, 'Ohne Ticket', $userId))
        ->toThrow(CompetitionEntryException::class)
        ->and(fn () => app(ExpressInterest::class)->handle($competition, $userId, null))
        ->toThrow(CompetitionEntryException::class);

    eligibilityTestTicket($eventId, $brand->id, $userId);

    $team = app(CreateTeam::class)->handle($brand->id, $eventId, 'Mit Ticket', $userId);

    expect($team->captain()?->user_id)->toBe($userId)
        ->and(app(EnterCompetition::class)->handle($competition, $team)->state)->toBe(EntrantState::Registered);
});

it('keeps a person eligible through another ticket for the same event after one is revoked', function (): void {
    // The gate is "a ticket in their own name" (§5.1): revoking one of two
    // leaves the other standing.
    $brand = $this->withBrand();
    $this->activateModule('competition', $brand);
    $eventId = (string) Str::ulid();
    $userId = (string) Str::ulid();

    $first = eligibilityTestTicket($eventId, $brand->id, $userId);
    eligibilityTestTicket($eventId, $brand->id, $userId);

    eligibilityTestRevoke($first, $eventId, $brand->id);

    expect(EligibleRegistration::userMayEnter($brand->id, $eventId, $userId))->toBeTrue();
});

it('hears a revocation with no brand in context, the way a refund webhook or the console delivers it', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('competition', $brand);
    $eventId = (string) Str::ulid();
    $userId = (string) Str::ulid();

    $admissionId = eligibilityTestTicket($eventId, $brand->id, $userId);

    app(BrandContext::class)->forget();
    eligibilityTestRevoke($admissionId, $eventId, $brand->id);

    expect(EligibleRegistration::userMayEnter($brand->id, $eventId, $userId))->toBeFalse();
});

it('builds eligibility from the backfill for a ticket that never emitted its events, and unlearns it for a revoked one', function (): void {
    // The hand-run Eventula import writes admissions directly: Competition
    // never heard of them until `admission:announce-ownership` restates them.
    $brand = $this->withBrand();
    $this->activateModule('competition', $brand);
    $eventId = (string) Str::ulid();
    $imported = (string) Str::ulid();
    $refunded = (string) Str::ulid();

    expect(EligibleRegistration::userMayEnter($brand->id, $eventId, $imported))->toBeFalse();

    event(new AdmissionOwnershipAnnounced(
        admissionId: (string) Str::ulid(),
        registrationId: (string) Str::ulid(),
        eventId: $eventId,
        brandId: $brand->id,
        holderUserId: $imported,
        buyerUserId: $imported,
        state: 'assigned',
    ));

    // A ticket the projection saw issued, later revoked while the listener
    // could not hear it: the replay says `revoked`.
    $admissionId = eligibilityTestTicket($eventId, $brand->id, $refunded);

    event(new AdmissionOwnershipAnnounced(
        admissionId: $admissionId,
        registrationId: (string) Str::ulid(),
        eventId: $eventId,
        brandId: $brand->id,
        holderUserId: $refunded,
        buyerUserId: $refunded,
        state: 'revoked',
    ));

    expect(EligibleRegistration::userMayEnter($brand->id, $eventId, $imported))->toBeTrue()
        ->and(EligibleRegistration::userMayEnter($brand->id, $eventId, $refunded))->toBeFalse()
        // Upserted on the admission, never duplicated by a replay.
        ->and(AdmissionPresence::withoutBrandScope()->where('holder_user_id', $imported)->count())->toBe(1);
});

it('still projects the registration rows, ungated, though nothing reads them for a decision any more', function (): void {
    // The dormant projection (D-CMP-40, TODO "Owed"): a cancel or a reject
    // takes the confirmation back, a replay restates the standing and never
    // duplicates the row.
    $brand = $this->withBrand();
    $eventId = (string) Str::ulid();
    $cancelled = (string) Str::ulid();
    $rejected = (string) Str::ulid();

    competitionConfirmedRegistrant($eventId, $brand->id, $cancelled);
    competitionConfirmedRegistrant($eventId, $brand->id, $rejected);

    $registrationOf = fn (string $userId): string => (string) EligibleRegistration::withoutBrandScope()->where('user_id', $userId)->value('registration_id');
    $confirmed = fn (string $userId): bool => (bool) EligibleRegistration::withoutBrandScope()->where('user_id', $userId)->value('is_confirmed');

    expect($confirmed($cancelled))->toBeTrue()->and($confirmed($rejected))->toBeTrue();

    event(new RegistrationCancelled(
        registrationId: $registrationOf($cancelled),
        cancelledByUserId: null,
        reasonCode: 'refunded',
        cancelledAt: now()->toIso8601String(),
    ));
    event(new RegistrationRejected(
        registrationId: $registrationOf($rejected),
        rejectedByUserId: (string) Str::ulid(),
        reasonCode: 'not_eligible',
        rejectedAt: now()->toIso8601String(),
    ));

    expect($confirmed($cancelled))->toBeFalse()->and($confirmed($rejected))->toBeFalse();

    $registrationId = $registrationOf($cancelled);

    event(new RegistrationStandingAnnounced(
        registrationId: $registrationId,
        eventId: $eventId,
        brandId: $brand->id,
        registrantUserId: $cancelled,
        confirmed: true,
    ));

    expect($confirmed($cancelled))->toBeTrue()
        ->and(EligibleRegistration::withoutBrandScope()->where('registration_id', $registrationId)->count())->toBe(1);
});
