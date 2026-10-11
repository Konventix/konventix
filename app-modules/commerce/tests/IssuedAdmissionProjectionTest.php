<?php

declare(strict_types=1);

use Illuminate\Support\Str;
use Konventix\Admission\Events\AdmissionIssued;
use Konventix\Admission\Events\AdmissionOwnershipAnnounced;
use Konventix\Admission\Events\AdmissionRevoked;
use Konventix\Commerce\Models\IssuedAdmission;
use Konventix\Commerce\Queries\AdmissionForRegistrationQuery;
use Konventix\Identity\Models\User;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\Exceptions\AuthorizationDenied;
use Konventix\Platform\Models\Brand;

/**
 * #360: Commerce's issued-admission read model, fed by Admission's contract
 * events (ADR-0004), and the Query the POS page polls.
 */
function issuedAdmissionEvent(string $brandId, string $admissionId, ?string $registrationId, ?string $reference = 'AB12-CD34'): AdmissionIssued
{
    return new AdmissionIssued(
        admissionId: $admissionId,
        registrationId: $registrationId,
        eventId: (string) Str::ulid(),
        brandId: $brandId,
        role: 'participant',
        holderUserId: null,
        issuedAt: '2026-10-11T12:00:00+00:00',
        ticketReference: $reference,
    );
}

it('projects an issued admission into one row', function (): void {
    $brand = $this->withBrand();
    $admissionId = (string) Str::ulid();
    $registrationId = (string) Str::ulid();

    event(issuedAdmissionEvent($brand->id, $admissionId, $registrationId));

    $row = IssuedAdmission::withoutBrandScope()->sole();
    // Derivation: the payload's values, stored verbatim.
    expect($row->admission_id)->toBe($admissionId)
        ->and($row->registration_id)->toBe($registrationId)
        ->and($row->brand_id)->toBe($brand->id)
        ->and($row->ticket_reference)->toBe('AB12-CD34')
        ->and($row->issued_at->toIso8601String())->toBe('2026-10-11T12:00:00+00:00');
});

it('stays one row when the same event is delivered twice', function (): void {
    $brand = $this->withBrand();
    $admissionId = (string) Str::ulid();
    $registrationId = (string) Str::ulid();

    event(issuedAdmissionEvent($brand->id, $admissionId, $registrationId));
    event(issuedAdmissionEvent($brand->id, $admissionId, $registrationId));

    expect(IssuedAdmission::withoutBrandScope()->count())->toBe(1);
});

it('projects nothing for a crew admission', function (): void {
    $brand = $this->withBrand();

    event(issuedAdmissionEvent($brand->id, (string) Str::ulid(), null));

    expect(IssuedAdmission::withoutBrandScope()->count())->toBe(0);
});

it('removes the row when the admission is revoked', function (): void {
    $brand = $this->withBrand();
    $admissionId = (string) Str::ulid();
    $registrationId = (string) Str::ulid();
    event(issuedAdmissionEvent($brand->id, $admissionId, $registrationId));

    event(new AdmissionRevoked(
        admissionId: $admissionId,
        registrationId: $registrationId,
        eventId: (string) Str::ulid(),
        brandId: $brand->id,
        revokedByUserId: null,
        reasonCode: 'registration_cancelled',
        revokedAt: now()->toIso8601String(),
    ));

    expect(IssuedAdmission::withoutBrandScope()->count())->toBe(0);
});

it('backfills from the ownership announcement and drops a revoked one', function (): void {
    $brand = $this->withBrand();
    $registrationId = (string) Str::ulid();
    $live = (string) Str::ulid();
    $dead = (string) Str::ulid();

    $announce = fn (string $id, string $state): AdmissionOwnershipAnnounced => new AdmissionOwnershipAnnounced(
        admissionId: $id,
        registrationId: $registrationId,
        eventId: (string) Str::ulid(),
        brandId: $brand->id,
        holderUserId: null,
        buyerUserId: null,
        state: $state,
        ticketReference: 'ZZ99-YY88',
        issuedAt: '2026-10-01T08:00:00+00:00',
    );

    event($announce($live, 'issued'));
    event($announce($live, 'issued'));
    event($announce($dead, 'issued'));
    event($announce($dead, 'revoked'));

    expect(IssuedAdmission::withoutBrandScope()->pluck('admission_id')->all())->toBe([$live]);
});

it('ignores an announcement that predates the additive fields', function (): void {
    $brand = $this->withBrand();

    event(new AdmissionOwnershipAnnounced(
        admissionId: (string) Str::ulid(),
        registrationId: (string) Str::ulid(),
        eventId: (string) Str::ulid(),
        brandId: $brand->id,
        holderUserId: null,
        buyerUserId: null,
        state: 'issued',
    ));

    expect(IssuedAdmission::withoutBrandScope()->count())->toBe(0);
});

it('answers the query with the row or null, within the given brands only', function (): void {
    $brand = $this->withBrand();
    $registrationId = (string) Str::ulid();
    $admissionId = (string) Str::ulid();
    $system = app(ActionDispatcher::class)->as(Actor::system('commerce:test'));

    expect($system->query(AdmissionForRegistrationQuery::class, [$brand->id], $registrationId)->first())->toBeNull();

    event(issuedAdmissionEvent($brand->id, $admissionId, $registrationId));

    $found = $system->query(AdmissionForRegistrationQuery::class, [$brand->id], $registrationId)->first();
    expect($found?->admission_id)->toBe($admissionId)
        ->and($found?->ticket_reference)->toBe('AB12-CD34');

    // Brand isolation: another brand's id list does not see it, nor does an empty list.
    $other = $this->withBrand(Brand::factory()->create());
    expect($system->query(AdmissionForRegistrationQuery::class, [$other->id], $registrationId)->first())->toBeNull()
        ->and($system->query(AdmissionForRegistrationQuery::class, [], $registrationId)->first())->toBeNull();
});

it('refuses the query to a person without the booking capability', function (): void {
    $brand = $this->withBrand();
    $this->actingAs(User::factory()->create());

    expect(fn () => app(ActionDispatcher::class)->query(AdmissionForRegistrationQuery::class, [$brand->id], (string) Str::ulid()))
        ->toThrow(AuthorizationDenied::class);
});
