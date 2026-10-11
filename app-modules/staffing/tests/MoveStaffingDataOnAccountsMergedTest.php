<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Konventix\Admission\Actions\IssueCrewAdmission;
use Konventix\Admission\Enums\AdmissionState;
use Konventix\Admission\Models\Admission;
use Konventix\Admission\Models\CheckIn;
use Konventix\Identity\Actions\MergeUserAccounts;
use Konventix\Identity\Events\BrandMembershipProfileUpdated;
use Konventix\Identity\Models\User;
use Konventix\Platform\Models\Brand;
use Konventix\Staffing\Enums\AssignmentState;
use Konventix\Staffing\Events\AssignmentReleased;
use Konventix\Staffing\Events\RosterActionRecorded;
use Konventix\Staffing\Events\ShiftUnderstaffed;
use Konventix\Staffing\Models\Assignment;
use Konventix\Staffing\Models\ShiftRole;
use Konventix\Staffing\Models\StafferMembership;
use Konventix\Staffing\Public\CrewSection;

/**
 * #285 (spec B8): crew memberships and shift assignments follow the
 * person. Both accounts live in the same shift role
 * (`assignments_one_live_per_person`): the survivor keeps theirs, the
 * closed account's is released. Who assigned it (`assigned_by_user_id`)
 * stays.
 */
function staffingMergeMembership(string $userId, string $brandId): void
{
    event(new BrandMembershipProfileUpdated($userId, $brandId, null, null, '2026-01-01T00:00:00+00:00', now()->toIso8601String()));
}

it('moves crew memberships and assignments, keeping who assigned them', function (): void {
    $brand = $this->withBrand();
    $survivor = (string) Str::ulid();
    $closed = (string) Str::ulid();
    $lead = (string) Str::ulid();
    staffingMergeMembership($closed, $brand->getKey());
    $assignment = Assignment::factory()->create(['user_id' => $closed, 'assigned_by_user_id' => $lead]);

    // The merge runs on the operator host, where BrandScope reads nothing:
    // a second brand's membership and assignment must move as well.
    $other = Brand::factory()->create();
    $this->withBrand($other);
    staffingMergeMembership($closed, $other->getKey());
    $otherAssignment = Assignment::factory()->create(['user_id' => $closed]);
    $this->withBrand($brand);

    $report = identityMergeDispatch($survivor, $closed);

    expect(StafferMembership::withoutBrandScope()->where('user_id', $survivor)->count())->toBe(2)
        ->and(StafferMembership::withoutBrandScope()->where('user_id', $closed)->exists())->toBeFalse()
        ->and($assignment->refresh()->user_id)->toBe($survivor)
        ->and($assignment->assigned_by_user_id)->toBe($lead)
        ->and($assignment->state)->toBe(AssignmentState::Accepted)
        ->and(Assignment::withoutBrandScope()->find($otherAssignment->getKey())->user_id)->toBe($survivor)
        ->and(collect(identityMergeLines($report, 'staffing'))->pluck('count', 'what')->all())->toBe([
            'Crew memberships' => 2,
            'Shift assignments' => 2,
        ]);
});

it('releases the closed account assignment in a shift role the survivor already holds', function (): void {
    $brand = $this->withBrand();
    $survivor = (string) Str::ulid();
    $closed = (string) Str::ulid();
    staffingMergeMembership($survivor, $brand->getKey());
    staffingMergeMembership($closed, $brand->getKey());
    $role = ShiftRole::factory()->create();
    $kept = Assignment::factory()->create(['shift_role_id' => $role->getKey(), 'shift_id' => $role->shift_id, 'user_id' => $survivor]);
    $double = Assignment::factory()->create(['shift_role_id' => $role->getKey(), 'shift_id' => $role->shift_id, 'user_id' => $closed]);

    $report = identityMergeDispatch($survivor, $closed);

    expect($kept->refresh()->state)->toBe(AssignmentState::Accepted)
        ->and($double->refresh()->state)->toBe(AssignmentState::Released)
        ->and($double->responded_at)->not->toBeNull()
        ->and($double->user_id)->toBe($survivor)
        ->and(StafferMembership::withoutBrandScope()->where('user_id', $closed)->exists())->toBeFalse()
        ->and(array_column(identityMergeLines($report, 'staffing', 'conflicts'), 'what'))->toBe(['Crew membership on the same brand', 'Shift role both accounts were assigned to']);
});

it('moves a released, declined or no-show assignment in a role the survivor holds without a conflict', function (): void {
    $this->withBrand();
    $survivor = (string) Str::ulid();
    $closed = (string) Str::ulid();
    $role = ShiftRole::factory()->create();
    Assignment::factory()->create(['shift_role_id' => $role->getKey(), 'shift_id' => $role->shift_id, 'user_id' => $survivor]);
    $past = Assignment::factory()->create(['shift_role_id' => $role->getKey(), 'shift_id' => $role->shift_id, 'user_id' => $closed, 'state' => AssignmentState::Declined]);

    $report = identityMergeDispatch($survivor, $closed);

    expect($past->refresh()->user_id)->toBe($survivor)
        ->and($past->state)->toBe(AssignmentState::Declined)
        ->and(identityMergeLines($report, 'staffing', 'conflicts'))->toBe([]);
});

it('announces the release once the merge commits, but never a gap or an audit entry, and forgets the crew section cache', function (): void {
    $brand = $this->withBrand();
    $survivor = (string) Str::ulid();
    $closed = (string) Str::ulid();
    $role = ShiftRole::factory()->create();
    Assignment::factory()->create(['shift_role_id' => $role->getKey(), 'shift_id' => $role->shift_id, 'user_id' => $survivor]);
    $double = Assignment::factory()->create(['shift_role_id' => $role->getKey(), 'shift_id' => $role->shift_id, 'user_id' => $closed]);
    $eventId = $role->shift()->withoutGlobalScopes()->firstOrFail()->event_id;
    $key = CrewSection::cacheKey($brand->getKey(), $eventId);
    Cache::put($key, 'warm');
    Event::fake([AssignmentReleased::class, ShiftUnderstaffed::class, RosterActionRecorded::class]);

    identityMergeDispatch($survivor, $closed);

    Event::assertDispatchedTimes(AssignmentReleased::class, 1);
    Event::assertDispatched(AssignmentReleased::class, fn (AssignmentReleased $e): bool => $e->assignmentId === $double->getKey()
        && $e->shiftId === $role->shift_id
        && $e->eventId === $eventId
        && $e->brandId === $brand->getKey()
        && $e->userId === $survivor
        && $e->reason === 'account_merged');
    Event::assertNotDispatched(ShiftUnderstaffed::class);
    Event::assertNotDispatched(RosterActionRecorded::class);
    expect(Cache::has($key))->toBeFalse();
});

it('revokes the crew badge of the released assignment and leaves the survivor one live badge for the role', function (): void {
    $brand = $this->withBrand();
    $survivor = (string) Str::ulid();
    $closed = (string) Str::ulid();
    $role = ShiftRole::factory()->create();
    $eventId = $role->shift()->withoutGlobalScopes()->firstOrFail()->event_id;
    $kept = Assignment::factory()->create(['shift_role_id' => $role->getKey(), 'shift_id' => $role->shift_id, 'user_id' => $survivor]);
    $double = Assignment::factory()->create(['shift_role_id' => $role->getKey(), 'shift_id' => $role->shift_id, 'user_id' => $closed]);
    $keptBadge = app(IssueCrewAdmission::class)->handle($kept->getKey(), $eventId, $brand->getKey(), $survivor, 'crew');
    $orphanBadge = app(IssueCrewAdmission::class)->handle($double->getKey(), $eventId, $brand->getKey(), $closed, 'crew');

    identityMergeDispatch($survivor, $closed);

    expect($orphanBadge->refresh()->state)->toBe(AdmissionState::Revoked)
        ->and($orphanBadge->holder_user_id)->toBe($survivor)
        ->and($keptBadge->refresh()->state)->toBe(AdmissionState::Assigned)
        ->and(Admission::withoutBrandScope()->where('holder_user_id', $survivor)->where('state', '!=', AdmissionState::Revoked->value)->pluck('id')->all())->toBe([$keptBadge->getKey()]);
});

it('revokes the badge in the brand of each released assignment', function (): void {
    $brand = $this->withBrand();
    $survivor = (string) Str::ulid();
    $closed = (string) Str::ulid();
    $other = Brand::factory()->create();
    $this->withBrand($other);
    $role = ShiftRole::factory()->create();
    $eventId = $role->shift()->withoutGlobalScopes()->firstOrFail()->event_id;
    Assignment::factory()->create(['shift_role_id' => $role->getKey(), 'shift_id' => $role->shift_id, 'user_id' => $survivor]);
    $double = Assignment::factory()->create(['shift_role_id' => $role->getKey(), 'shift_id' => $role->shift_id, 'user_id' => $closed]);
    $badge = app(IssueCrewAdmission::class)->handle($double->getKey(), $eventId, $other->getKey(), $closed, 'crew');
    $this->withBrand($brand);

    identityMergeDispatch($survivor, $closed);

    expect($badge->refresh()->state)->toBe(AdmissionState::Revoked);
});

it('previews a merge without announcing a release or revoking a badge', function (): void {
    $brand = $this->withBrand();
    $survivor = User::factory()->create(['email' => 'kept@staffingbadge.test']);
    $closed = User::factory()->create(['email' => 'closed@staffingbadge.test']);
    $admin = User::factory()->create();
    $role = ShiftRole::factory()->create();
    $eventId = $role->shift()->withoutGlobalScopes()->firstOrFail()->event_id;
    Assignment::factory()->create(['shift_role_id' => $role->getKey(), 'shift_id' => $role->shift_id, 'user_id' => $survivor->getKey()]);
    $double = Assignment::factory()->create(['shift_role_id' => $role->getKey(), 'shift_id' => $role->shift_id, 'user_id' => $closed->getKey()]);
    $badge = app(IssueCrewAdmission::class)->handle($double->getKey(), $eventId, $brand->getKey(), (string) $closed->getKey(), 'crew');

    app(MergeUserAccounts::class)->preview($survivor, 'closed@staffingbadge.test', $admin);

    expect($badge->refresh()->state)->toBe(AdmissionState::Assigned)
        ->and($badge->holder_user_id)->toBe((string) $closed->getKey());
});

it('previews a merge without dispatching AssignmentReleased', function (): void {
    $this->withBrand();
    $survivor = User::factory()->create(['email' => 'kept@staffingfake.test']);
    $closed = User::factory()->create(['email' => 'closed@staffingfake.test']);
    $admin = User::factory()->create();
    $role = ShiftRole::factory()->create();
    Assignment::factory()->create(['shift_role_id' => $role->getKey(), 'shift_id' => $role->shift_id, 'user_id' => $survivor->getKey()]);
    Assignment::factory()->create(['shift_role_id' => $role->getKey(), 'shift_id' => $role->shift_id, 'user_id' => $closed->getKey()]);
    Event::fake([AssignmentReleased::class]);

    app(MergeUserAccounts::class)->preview($survivor, 'closed@staffingfake.test', $admin);

    Event::assertNotDispatched(AssignmentReleased::class);
});

it('declines an offer the closed account holds in a role the survivor already holds, as a decline would, with no announcement', function (): void {
    $this->withBrand();
    $survivor = (string) Str::ulid();
    $closed = (string) Str::ulid();
    $role = ShiftRole::factory()->create();
    Assignment::factory()->create(['shift_role_id' => $role->getKey(), 'shift_id' => $role->shift_id, 'user_id' => $survivor]);
    $offer = Assignment::factory()->offered()->create(['shift_role_id' => $role->getKey(), 'shift_id' => $role->shift_id, 'user_id' => $closed]);
    Event::fake([AssignmentReleased::class]);

    $report = identityMergeDispatch($survivor, $closed);

    expect($offer->refresh()->state)->toBe(AssignmentState::Declined)
        ->and($offer->responded_at)->not->toBeNull()
        ->and($offer->user_id)->toBe($survivor)
        ->and(array_column(identityMergeLines($report, 'staffing', 'conflicts'), 'what'))->toBe(['Shift role both accounts were assigned to']);
    Event::assertNotDispatched(AssignmentReleased::class);
});

it('leaves a completed assignment alone: it moves untouched, or stays on the closed account where the survivor holds the role', function (): void {
    $this->withBrand();
    $survivor = (string) Str::ulid();
    $closed = (string) Str::ulid();
    $free = ShiftRole::factory()->create();
    $held = ShiftRole::factory()->create();
    Assignment::factory()->create(['shift_role_id' => $held->getKey(), 'shift_id' => $held->shift_id, 'user_id' => $survivor]);
    $moves = Assignment::factory()->create(['shift_role_id' => $free->getKey(), 'shift_id' => $free->shift_id, 'user_id' => $closed, 'state' => AssignmentState::Completed]);
    $stays = Assignment::factory()->create(['shift_role_id' => $held->getKey(), 'shift_id' => $held->shift_id, 'user_id' => $closed, 'state' => AssignmentState::Completed]);

    $report = identityMergeDispatch($survivor, $closed);

    expect($moves->refresh()->user_id)->toBe($survivor)
        ->and($moves->state)->toBe(AssignmentState::Completed)
        ->and($stays->refresh()->user_id)->toBe($closed)
        ->and($stays->state)->toBe(AssignmentState::Completed)
        ->and(array_column(identityMergeLines($report, 'staffing', 'conflicts'), 'what'))->toBe(['Shift role both accounts were assigned to']);
});

it('changes nothing when the merge is delivered again', function (): void {
    $this->withBrand();
    $survivor = (string) Str::ulid();
    $closed = (string) Str::ulid();
    Assignment::factory()->create(['user_id' => $closed]);

    identityMergeDispatch($survivor, $closed);

    expect(identityMergeDispatch($survivor, $closed)->toArray())->toBe(['moved' => [], 'conflicts' => []]);
});

it('previews a merge without moving, releasing or forgetting anything', function (): void {
    $brand = $this->withBrand();
    $survivor = User::factory()->create(['email' => 'kept@staffingmerge.test']);
    $closed = User::factory()->create(['email' => 'closed@staffingmerge.test']);
    $admin = User::factory()->create();
    staffingMergeMembership((string) $survivor->getKey(), $brand->getKey());
    staffingMergeMembership((string) $closed->getKey(), $brand->getKey());
    $role = ShiftRole::factory()->create();
    Assignment::factory()->create(['shift_role_id' => $role->getKey(), 'shift_id' => $role->shift_id, 'user_id' => $survivor->getKey()]);
    $double = Assignment::factory()->create(['shift_role_id' => $role->getKey(), 'shift_id' => $role->shift_id, 'user_id' => $closed->getKey()]);
    $key = CrewSection::cacheKey($brand->getKey(), $role->shift()->withoutGlobalScopes()->firstOrFail()->event_id);
    Cache::put($key, 'warm');

    $report = app(MergeUserAccounts::class)->preview($survivor, 'closed@staffingmerge.test', $admin);

    expect(array_column(identityMergeLines($report, 'staffing', 'conflicts'), 'what'))->toBe(['Crew membership on the same brand', 'Shift role both accounts were assigned to'])
        ->and(identityMergeLines($report, 'staffing'))->toBe([['module' => 'staffing', 'what' => 'Shift assignments', 'count' => 1]])
        ->and($double->refresh()->user_id)->toBe((string) $closed->getKey())
        ->and($double->state)->toBe(AssignmentState::Accepted)
        ->and(StafferMembership::withoutBrandScope()->where('user_id', $closed->getKey())->count())->toBe(1)
        ->and(Cache::get($key))->toBe('warm');
});

it('leaves the crew badge and its scans with a completed shift that stays on the closed account (#432)', function (): void {
    $brand = $this->withBrand();
    $survivor = (string) Str::ulid();
    $closed = (string) Str::ulid();
    $held = ShiftRole::factory()->create();
    $free = ShiftRole::factory()->create();
    $eventId = $held->shift()->withoutGlobalScopes()->firstOrFail()->event_id;
    Assignment::factory()->create(['shift_role_id' => $held->getKey(), 'shift_id' => $held->shift_id, 'user_id' => $survivor]);
    $stays = Assignment::factory()->create(['shift_role_id' => $held->getKey(), 'shift_id' => $held->shift_id, 'user_id' => $closed, 'state' => AssignmentState::Completed]);
    $moves = Assignment::factory()->create(['shift_role_id' => $free->getKey(), 'shift_id' => $free->shift_id, 'user_id' => $closed, 'state' => AssignmentState::Completed]);
    $stayingBadge = app(IssueCrewAdmission::class)->handle($stays->getKey(), $eventId, $brand->getKey(), $closed, 'crew');
    $movingBadge = app(IssueCrewAdmission::class)->handle($moves->getKey(), $eventId, $brand->getKey(), $closed, 'crew');
    $scan = CheckIn::factory()->create(['admission_id' => $stayingBadge->getKey(), 'holder_user_id' => $closed]);
    $movingScan = CheckIn::factory()->create(['admission_id' => $movingBadge->getKey(), 'holder_user_id' => $closed]);

    identityMergeDispatch($survivor, $closed);

    expect($stays->refresh()->user_id)->toBe($closed)
        ->and($stayingBadge->refresh()->holder_user_id)->toBe($closed)
        ->and($scan->refresh()->holder_user_id)->toBe($closed)
        ->and($moves->refresh()->user_id)->toBe($survivor)
        ->and($movingBadge->refresh()->holder_user_id)->toBe($survivor)
        ->and($movingScan->refresh()->holder_user_id)->toBe($survivor);
});
