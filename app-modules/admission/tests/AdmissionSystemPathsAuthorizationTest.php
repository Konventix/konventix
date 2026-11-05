<?php

declare(strict_types=1);

use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Konventix\Admission\Actions\CancelCheckIn;
use Konventix\Admission\Actions\EnsureEntranceSigningKey;
use Konventix\Admission\Actions\IssueAdmissionClaimLink;
use Konventix\Admission\Actions\IssueAdmissionsForRegistration;
use Konventix\Admission\Actions\IssueCrewAdmission;
use Konventix\Admission\Actions\RecordCheckIn;
use Konventix\Admission\Actions\RecordScan;
use Konventix\Admission\Actions\RevokeAdmissionsForRegistration;
use Konventix\Admission\Actions\RevokeCrewAdmission;
use Konventix\Admission\Actions\RevokeUnitsForRegistration;
use Konventix\Admission\Actions\RotateEntranceSigningKey;
use Konventix\Admission\Enums\AdmissionState;
use Konventix\Admission\Exceptions\NotEnoughFreeAdmissionsException;
use Konventix\Admission\Listeners\IssueAdmissionsOnRegistrationAmended;
use Konventix\Admission\Listeners\IssueAdmissionsOnRegistrationConfirmed;
use Konventix\Admission\Listeners\IssueCrewAdmissionOnCrewMemberAdded;
use Konventix\Admission\Listeners\MintEntranceSigningKeyOnBrandCreated;
use Konventix\Admission\Listeners\RevokeAdmissionsOnRegistrationCancelled;
use Konventix\Admission\Listeners\RevokeCrewAdmissionOnCrewMemberRemoved;
use Konventix\Admission\Listeners\RevokeUnitsOnRegistrationQuantityReduced;
use Konventix\Admission\Models\Admission;
use Konventix\Admission\Tokens\ClaimLinkUrl;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\ActorContext;
use Konventix\Platform\Authorization\Capability;
use Konventix\Platform\Events\BrandCreated;
use Konventix\Registration\Events\RegistrationAmended;
use Konventix\Registration\Events\RegistrationCancelled;
use Konventix\Registration\Events\RegistrationConfirmed;
use Konventix\Registration\Events\RegistrationQuantityReduced;
use Konventix\Staffing\Events\CrewMemberAdded;
use Konventix\Staffing\Events\CrewMemberRemoved;

/**
 * ADR-0015 step 2 for Admission's services, inner Actions and system paths
 * (addendum §3.1, R7, §3.4): the classes that are not operations left
 * src/Actions; nobody may run an inner or system-path Action on their own;
 * every listener and the signing-key command reach theirs as the named
 * system actor; and the refusal that rolls back Registration's reduction
 * still reaches Registration. Helper names prefixed `admissionSystemPath`:
 * Pest helpers are process-global.
 */

/**
 * The id of the actor in whose context the first write to `$table` ran
 * while `$act` executed — read from the dispatcher's `ActorContext` inside
 * the Action's own transaction.
 */
function admissionSystemPathActor(string $table, Closure $act): ?string
{
    $actor = null;
    $seen = false;

    DB::listen(function (QueryExecuted $query) use ($table, &$actor, &$seen): void {
        if (! $seen && preg_match('/^(insert into|update) "'.$table.'"/', $query->sql) === 1) {
            $seen = true;
            $actor = app(ActorContext::class)->current()?->id;
        }
    });

    $act();

    return $actor;
}

/** One admission grant, the payload shape `RegistrationConfirmed` carries. */
function admissionSystemPathGrant(int $quantity = 1): array
{
    return [['kind' => 'admission', 'role' => 'visitor', 'quantity' => $quantity, 'resource_type_id' => null, 'resource_type_ids' => null, 'seating_mode' => null]];
}

/*
 * The ten Actions only another Action, a listener or a command may run.
 * The arguments are placeholders on purpose: the refusal (and `can()`)
 * is decided before `handle()` sees any of them.
 */
dataset('admission system-only actions', [
    'RecordCheckIn' => [RecordCheckIn::class, ['admission', 'event', 'scan-1', '2026-10-16T20:00:00+02:00']],
    'RecordScan' => [RecordScan::class, ['token', 'brand', 'event', 'scan-1']],
    'CancelCheckIn' => [CancelCheckIn::class, ['device', ['client_cancel_id' => 'c-1', 'client_scan_id' => 's-1', 'requested_at' => '2026-10-16T20:00:00+02:00']]],
    'IssueAdmissionsForRegistration' => [IssueAdmissionsForRegistration::class, ['registration', 'event', 'brand', 'registrant', []]],
    'IssueCrewAdmission' => [IssueCrewAdmission::class, ['event', 'brand', 'user', 'crew']],
    'RevokeCrewAdmission' => [RevokeCrewAdmission::class, ['event', 'brand', 'user']],
    'RevokeAdmissionsForRegistration' => [RevokeAdmissionsForRegistration::class, ['registration']],
    'RevokeUnitsForRegistration' => [RevokeUnitsForRegistration::class, ['registration', 'reduction', 1]],
    'EnsureEntranceSigningKey' => [EnsureEntranceSigningKey::class, ['brand']],
    'RotateEntranceSigningKey' => [RotateEntranceSigningKey::class, ['brand']],
]);

it('moves the services that are not operations out of src/Actions, names unchanged', function (): void {
    foreach ([
        'Konventix\Admission\Tokens\IssueAdmissionToken' => 'Konventix\Admission\Actions\IssueAdmissionToken',
        'Konventix\Admission\Tokens\VerifyAdmissionToken' => 'Konventix\Admission\Actions\VerifyAdmissionToken',
        'Konventix\Admission\Support\EvaluateAdmissionValidity' => 'Konventix\Admission\Actions\EvaluateAdmissionValidity',
        'Konventix\Admission\Projections\ProjectEntranceEventProfile' => 'Konventix\Admission\Actions\ProjectEntranceEventProfile',
        'Konventix\Admission\Projections\ProjectEventPresence' => 'Konventix\Admission\Actions\ProjectEventPresence',
        'Konventix\Admission\Doors\ResolveScannedAdmission' => 'Konventix\Admission\Actions\ResolveScannedAdmission',
        'Konventix\Admission\Lookups\AttendeeFilterOptions' => 'Konventix\Admission\Queries\AttendeeFilterOptions',
    ] as $new => $old) {
        expect(class_exists($new))->toBeTrue($new)
            ->and(class_exists($old))->toBeFalse($old);
    }
});

it('builds the claim URL outside the Action that issues the link', function (): void {
    $this->withBrand();
    $link = app(IssueAdmissionClaimLink::class)->handle(Admission::factory()->create([
        'holder_user_id' => null,
        'state' => AdmissionState::Issued,
    ]));

    $url = app(ClaimLinkUrl::class)->urlFor($link);
    parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

    expect(ClaimLinkUrl::LIFETIME_HOURS)->toBe(168)
        ->and(method_exists(IssueAdmissionClaimLink::class, 'urlFor'))->toBeFalse()
        ->and($url)->toContain('/admissions/claim/'.$link->id)
        ->and((int) $query['expires'])->toBe($link->expires_at->getTimestamp());
});

it('refuses a system-only Action to a signed-in person, audited and logged', function (string $action, array $arguments): void {
    $this->withBrand();

    admissionAssertDenied($action, ...$arguments);
})->with('admission system-only actions');

it('lets a system actor run a system-only Action, under the Authenticated capability', function (string $action, array $arguments): void {
    expect($action::capability())->toBe(Capability::Authenticated)
        ->and(app(ActionDispatcher::class)->as(Actor::system('admission:test'))->can($action, ...$arguments))->toBeTrue();
})->with('admission system-only actions');

it('issues the admissions of a confirmed registration as admission:issue-for-registration', function (): void {
    $brand = $this->withBrand();

    $actor = admissionSystemPathActor('admissions', fn () => app(IssueAdmissionsOnRegistrationConfirmed::class)->handle(new RegistrationConfirmed(
        registrationId: (string) Str::ulid(),
        registrationTypeId: (string) Str::ulid(),
        eventId: (string) Str::ulid(),
        brandId: $brand->id,
        registrantUserId: (string) Str::ulid(),
        confirmedAt: now()->toIso8601String(),
        grants: admissionSystemPathGrant(),
    )));

    expect($actor)->toBe('admission:issue-for-registration');
});

it('issues the admissions of an amendment as admission:issue-for-registration', function (): void {
    $brand = $this->withBrand();

    $actor = admissionSystemPathActor('admissions', fn () => app(IssueAdmissionsOnRegistrationAmended::class)->handle(new RegistrationAmended(
        registrationId: (string) Str::ulid(),
        amendmentId: (string) Str::ulid(),
        registrationTypeId: (string) Str::ulid(),
        eventId: (string) Str::ulid(),
        brandId: $brand->id,
        registrantUserId: (string) Str::ulid(),
        grants: admissionSystemPathGrant(),
        amendedAt: now()->toIso8601String(),
    )));

    expect($actor)->toBe('admission:issue-for-registration');
});

it('revokes a cancelled registration\'s admissions as admission:revoke-for-registration', function (): void {
    $this->withBrand();
    $registrationId = (string) Str::ulid();
    $admission = Admission::factory()->forRegistration($registrationId)->create();

    $actor = admissionSystemPathActor('admissions', fn () => app(RevokeAdmissionsOnRegistrationCancelled::class)->handle(new RegistrationCancelled(
        registrationId: $registrationId,
        cancelledByUserId: null,
        reasonCode: 'payment_reversed',
        cancelledAt: now()->toIso8601String(),
    )));

    expect($actor)->toBe('admission:revoke-for-registration')
        ->and($admission->refresh()->state)->toBe(AdmissionState::Revoked);
});

it('revokes the units of a reduced registration as admission:revoke-units', function (): void {
    $brand = $this->withBrand();
    $registrationId = (string) Str::ulid();
    Admission::factory()->count(2)->forRegistration($registrationId)->create();

    $actor = admissionSystemPathActor('admissions', fn () => app(RevokeUnitsOnRegistrationQuantityReduced::class)->handle(new RegistrationQuantityReduced(
        registrationId: $registrationId,
        reductionId: (string) Str::ulid(),
        registrationTypeId: (string) Str::ulid(),
        eventId: (string) Str::ulid(),
        brandId: $brand->id,
        registrantUserId: (string) Str::ulid(),
        removedUnits: 1,
        previousQuantity: 2,
        newQuantity: 1,
        removedGrants: admissionSystemPathGrant(),
        reasonCode: 'registrant-request',
        reducedByUserId: null,
        reducedAt: now()->toIso8601String(),
    )));

    expect($actor)->toBe('admission:revoke-units')
        ->and(Admission::query()->where('registration_id', $registrationId)->where('state', AdmissionState::Revoked)->count())->toBe(1);
});

it('lets NotEnoughFreeAdmissionsException through the dispatcher, so Registration rolls its reduction back', function (): void {
    $this->withBrand();
    $registrationId = (string) Str::ulid();
    $held = Admission::factory()->forRegistration($registrationId)->assigned()->create();

    expect(fn () => app(ActionDispatcher::class)
        ->as(Actor::system('admission:revoke-units'))
        ->dispatch(RevokeUnitsForRegistration::class, registrationId: $registrationId, reductionId: (string) Str::ulid(), units: 1))
        ->toThrow(NotEnoughFreeAdmissionsException::class);

    expect($held->refresh()->state)->toBe(AdmissionState::Assigned);
});

it('issues and revokes a crew admission as admission:crew-issue and admission:crew-revoke', function (): void {
    $brand = $this->withBrand();
    $eventId = (string) Str::ulid();
    $userId = (string) Str::ulid();
    // The listeners follow Staffing's list (`CrewRoster`), not the event alone.
    DB::table('crew_members')->insert([
        'id' => (string) Str::ulid(), 'brand_id' => $brand->id, 'event_id' => $eventId, 'user_id' => $userId,
        'added_manually' => true, 'created_at' => now(), 'updated_at' => now(),
    ]);

    $issuedBy = admissionSystemPathActor('admissions', fn () => app(IssueCrewAdmissionOnCrewMemberAdded::class)->handle(new CrewMemberAdded(
        crewMemberId: 'crew-system-path',
        eventId: $eventId,
        brandId: $brand->id,
        userId: $userId,
        addedAt: now()->toIso8601String(),
    )));

    DB::table('crew_members')->where('event_id', $eventId)->delete();

    $revokedBy = admissionSystemPathActor('admissions', fn () => app(RevokeCrewAdmissionOnCrewMemberRemoved::class)->handle(
        new CrewMemberRemoved('crew-system-path', $eventId, $brand->id, $userId, now()->toIso8601String()),
    ));

    expect($issuedBy)->toBe('admission:crew-issue')
        ->and($revokedBy)->toBe('admission:crew-revoke')
        ->and(Admission::query()->crew()->where('holder_user_id', $userId)->sole()->state)->toBe(AdmissionState::Revoked);
});

it('mints a new brand\'s signing key as admission:signing-key', function (): void {
    $brand = $this->withBrand();

    $actor = admissionSystemPathActor('entrance_signing_keys', fn () => app(MintEntranceSigningKeyOnBrandCreated::class)->handle(new BrandCreated(
        brandId: $brand->id,
        operatorId: (string) $brand->operator_id,
        slug: $brand->slug,
        name: $brand->name,
    )));

    expect($actor)->toBe('admission:signing-key');
});

it('rotates one brand and backfills every brand as admission:signing-key', function (): void {
    $brand = $this->withBrand();

    $backfilledBy = admissionSystemPathActor('entrance_signing_keys', fn () => $this->artisan('admission:rotate-signing-key', ['--all' => true])->assertSuccessful()->run());
    $rotatedBy = admissionSystemPathActor('entrance_signing_keys', fn () => $this->artisan('admission:rotate-signing-key', ['brand' => $brand->id])->assertSuccessful()->run());

    expect($backfilledBy)->toBe('admission:signing-key')
        ->and($rotatedBy)->toBe('admission:signing-key');
});
