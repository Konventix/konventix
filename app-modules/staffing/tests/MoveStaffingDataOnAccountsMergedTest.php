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
use Konventix\Staffing\Models\CrewMember;
use Konventix\Staffing\Models\CrewTeamMembership;
use Konventix\Staffing\Models\ShiftRole;
use Konventix\Staffing\Models\StafferMembership;
use Konventix\Staffing\Models\Team;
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

it('announces nothing about the collision, no gap and no audit entry, and forgets the crew section cache', function (): void {
    $brand = $this->withBrand();
    $survivor = (string) Str::ulid();
    $closed = (string) Str::ulid();
    $role = ShiftRole::factory()->create();
    Assignment::factory()->create(['shift_role_id' => $role->getKey(), 'shift_id' => $role->shift_id, 'user_id' => $survivor]);
    Assignment::factory()->create(['shift_role_id' => $role->getKey(), 'shift_id' => $role->shift_id, 'user_id' => $closed]);
    $eventId = $role->shift()->withoutGlobalScopes()->firstOrFail()->event_id;
    $key = CrewSection::cacheKey($brand->getKey(), $eventId);
    Cache::put($key, 'warm');
    Event::fake([AssignmentReleased::class, ShiftUnderstaffed::class, RosterActionRecorded::class]);

    identityMergeDispatch($survivor, $closed);

    Event::assertNotDispatched(AssignmentReleased::class);
    Event::assertNotDispatched(ShiftUnderstaffed::class);
    Event::assertNotDispatched(RosterActionRecorded::class);
    expect(Cache::has($key))->toBeFalse();
});

it('leaves the survivor one live crew ticket and one crew list row when both accounts were crew of the event', function (): void {
    $brand = $this->withBrand();
    $survivor = (string) Str::ulid();
    $closed = (string) Str::ulid();
    $role = ShiftRole::factory()->create();
    $eventId = $role->shift()->withoutGlobalScopes()->firstOrFail()->event_id;
    $team = Team::withoutBrandScope()->findOrFail($role->shift()->withoutGlobalScopes()->firstOrFail()->team_id);
    Assignment::factory()->create(['shift_role_id' => $role->getKey(), 'shift_id' => $role->shift_id, 'user_id' => $survivor]);
    Assignment::factory()->create(['shift_role_id' => $role->getKey(), 'shift_id' => $role->shift_id, 'user_id' => $closed]);
    $survivorRow = CrewMember::factory()->create(['event_id' => $eventId, 'user_id' => $survivor, 'added_manually' => false]);
    $closedRow = CrewMember::factory()->create(['event_id' => $eventId, 'user_id' => $closed, 'added_manually' => true]);
    CrewTeamMembership::factory()->create(['crew_member_id' => $closedRow->id, 'team_id' => $team->id, 'function' => 'Leitung']);
    $keptTicket = app(IssueCrewAdmission::class)->handle($eventId, $brand->getKey(), $survivor);
    $otherTicket = app(IssueCrewAdmission::class)->handle($eventId, $brand->getKey(), $closed);
    $keptTicket->forceFill(['created_at' => now()->subDay()])->save();

    identityMergeDispatch($survivor, $closed);

    expect(Admission::withoutBrandScope()->crew()->where('holder_user_id', $survivor)->where('state', '!=', AdmissionState::Revoked->value)->pluck('id')->all())->toBe([$keptTicket->getKey()])
        ->and($otherTicket->refresh()->state)->toBe(AdmissionState::Revoked)
        ->and(CrewMember::withoutBrandScope()->where('event_id', $eventId)->pluck('user_id')->all())->toBe([$survivor])
        ->and($survivorRow->refresh()->added_manually)->toBeTrue()
        ->and(CrewTeamMembership::withoutBrandScope()->where('crew_member_id', $survivorRow->id)->sole()->function)->toBe('Leitung');
});

it('moves a crew list row and its ticket to the survivor when only the closed account was crew', function (): void {
    $brand = $this->withBrand();
    $survivor = (string) Str::ulid();
    $closed = (string) Str::ulid();
    $eventId = (string) Str::ulid();
    $row = CrewMember::factory()->create(['event_id' => $eventId, 'user_id' => $closed]);
    $ticket = app(IssueCrewAdmission::class)->handle($eventId, $brand->getKey(), $closed);

    identityMergeDispatch($survivor, $closed);

    expect($row->refresh()->user_id)->toBe($survivor)
        ->and($ticket->refresh()->holder_user_id)->toBe($survivor)
        ->and($ticket->state)->toBe(AdmissionState::Assigned);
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
    $badge = app(IssueCrewAdmission::class)->handle($eventId, $brand->getKey(), (string) $closed->getKey(), 'crew');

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

it('keeps a completed shift on the closed account but moves the crew ticket and its scans to the survivor (#661)', function (): void {
    $brand = $this->withBrand();
    $survivor = (string) Str::ulid();
    $closed = (string) Str::ulid();
    $held = ShiftRole::factory()->create();
    $eventId = $held->shift()->withoutGlobalScopes()->firstOrFail()->event_id;
    Assignment::factory()->create(['shift_role_id' => $held->getKey(), 'shift_id' => $held->shift_id, 'user_id' => $survivor]);
    $stays = Assignment::factory()->create(['shift_role_id' => $held->getKey(), 'shift_id' => $held->shift_id, 'user_id' => $closed, 'state' => AssignmentState::Completed]);
    $ticket = app(IssueCrewAdmission::class)->handle($eventId, $brand->getKey(), $closed);
    $scan = CheckIn::factory()->create(['admission_id' => $ticket->getKey(), 'holder_user_id' => $closed]);

    identityMergeDispatch($survivor, $closed);

    // A crew ticket belongs to the person, not to an assignment: history of the
    // shift stays where it was done, the ticket and the scans follow the person.
    expect($stays->refresh()->user_id)->toBe($closed)
        ->and($ticket->refresh()->holder_user_id)->toBe($survivor)
        ->and($scan->refresh()->holder_user_id)->toBe($survivor);
});
