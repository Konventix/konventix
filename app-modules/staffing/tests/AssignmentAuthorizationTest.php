<?php

declare(strict_types=1);

use Database\Seeders\Demo\DemoStaffingSeeder;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Konventix\Identity\Models\User;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\Exceptions\AuthorizationDenied;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\Operator;
use Konventix\Platform\Modules\ModuleServiceProvider;
use Konventix\Staffing\Actions\AssignShiftRole;
use Konventix\Staffing\Actions\ClaimShiftRole;
use Konventix\Staffing\Actions\ConfirmAssignment;
use Konventix\Staffing\Actions\DeclineAssignment;
use Konventix\Staffing\Actions\GiveBackShift;
use Konventix\Staffing\Actions\ReleaseAssignment;
use Konventix\Staffing\Enums\AssignmentState;
use Konventix\Staffing\Exceptions\NotABrandMember;
use Konventix\Staffing\Models\Assignment;
use Konventix\Staffing\Models\EventSummary;
use Konventix\Staffing\Models\ShiftRole;
use Konventix\Staffing\Models\StafferMembership;

/**
 * ADR-0015 for the assignment Actions (addendum §5): one denial per Action
 * (audited and logged, nothing written), one allow per Action through the
 * dispatcher, the own-row rules of ClaimShiftRole and GiveBackShift (which
 * replaces AssignmentPolicy::giveBack), the brand-membership rule that moved
 * into AssignShiftRole, the removed policy hook, and the seeder's named
 * actor. Console behaviour stays pinned by AssignmentEndpointsTest.
 *
 * Helpers are prefixed `staffingAs`: Pest helpers are process-global
 * (.ai/rules/tests.md).
 */

/**
 * A brand with Staffing on, a lead (all capabilities), a helper (view-roster
 * and claim-own-shifts, operator-level like the lead so `staffingConsoleSignIn()`
 * resolves it), the event, and a published role with
 * `$headcount` places on an approval team when asked.
 *
 * @return array{0: Operator, 1: User, 2: User, 3: EventSummary, 4: ShiftRole}
 */
function staffingAsWorld(bool $requiresApproval = false, int $headcount = 2): array
{
    $brand = test()->withBrand();
    test()->activateModule('staffing', $brand);
    [$operator, $lead] = staffingConsoleOperator($brand);
    [, $helper] = staffingConsoleOperator($brand, ['platform.access-admin', 'staffing.view-roster', 'staffing.claim-own-shifts']);
    $summary = staffingSummary();
    $role = staffingPublishedRole($summary, $requiresApproval, $headcount);

    return [$operator, $lead, $helper, $summary, $role];
}

function staffingAsMember(string $userId): void
{
    StafferMembership::query()->create(['user_id' => $userId]);
}

it('refuses AssignShiftRole without the capability, audited', function (): void {
    $this->withBrand();
    $role = staffingTestRole();
    $person = (string) Str::ulid();
    staffingAsMember($person);

    staffingAssertDenied(AssignShiftRole::class, $role, $person, (string) Str::ulid());

    expect(Assignment::withoutBrandScope()->count())->toBe(0);
});

it('refuses ClaimShiftRole without the capability, audited', function (): void {
    $this->withBrand();
    $role = staffingTestRole();

    staffingAssertDenied(ClaimShiftRole::class, $role, (string) Str::ulid());

    expect(Assignment::withoutBrandScope()->count())->toBe(0);
});

it('refuses ConfirmAssignment, DeclineAssignment and ReleaseAssignment without the capability, audited', function (): void {
    $this->withBrand();
    $offer = app(ClaimShiftRole::class)->handle(staffingTestRole(requiresApproval: true, headcount: 3), (string) Str::ulid());

    staffingAssertDenied(ConfirmAssignment::class, $offer, null);
    staffingAssertDenied(DeclineAssignment::class, $offer, (string) Str::ulid());
    staffingAssertDenied(ReleaseAssignment::class, $offer, 'released', null);

    expect($offer->refresh()->state)->toBe(AssignmentState::Offered);
});

it('refuses GiveBackShift without the capability, audited', function (): void {
    $this->withBrand();
    $assignment = app(ClaimShiftRole::class)->handle(staffingTestRole(), (string) Str::ulid());

    staffingAssertDenied(GiveBackShift::class, $assignment);

    expect($assignment->refresh()->state)->toBe(AssignmentState::Accepted);
});

it('lets a lead assign, confirm, decline and release through the dispatcher', function (): void {
    [$operator, $lead, , , $role] = staffingAsWorld(requiresApproval: true, headcount: 3);
    $person = (string) Str::ulid();
    staffingAsMember($person);
    $offerA = app(ClaimShiftRole::class)->handle($role, (string) Str::ulid());
    $offerB = app(ClaimShiftRole::class)->handle($role, (string) Str::ulid());
    staffingConsoleSignIn($operator, $lead);
    $dispatcher = app(ActionDispatcher::class);

    $placed = $dispatcher->dispatch(AssignShiftRole::class, $role, $person, (string) $lead->getKey());
    expect($placed->state)->toBe(AssignmentState::Accepted);

    $dispatcher->dispatch(ConfirmAssignment::class, $offerA, (string) $lead->getKey());
    expect($offerA->refresh()->state)->toBe(AssignmentState::Accepted);

    $dispatcher->dispatch(DeclineAssignment::class, $offerB, (string) $lead->getKey());
    expect($offerB->refresh()->state)->toBe(AssignmentState::Declined);

    $dispatcher->dispatch(ReleaseAssignment::class, $placed, 'released', (string) $lead->getKey());
    expect($placed->refresh()->state)->toBe(AssignmentState::Released);
});

it('lets a helper claim for themselves only', function (): void {
    [$operator, , $helper, , $role] = staffingAsWorld();
    staffingConsoleSignIn($operator, $helper);
    $dispatcher = app(ActionDispatcher::class);

    expect(fn () => $dispatcher->dispatch(ClaimShiftRole::class, $role, (string) Str::ulid()))
        ->toThrow(AuthorizationDenied::class);

    $claimed = $dispatcher->dispatch(ClaimShiftRole::class, $role, (string) $helper->getKey());

    expect($claimed->user_id)->toBe((string) $helper->getKey())
        ->and(Assignment::withoutBrandScope()->count())->toBe(1);
});

it('lets only the holder give a shift back, and only while they hold the claim capability', function (): void {
    [$operator, $lead, $helper, , $role] = staffingAsWorld();
    $assignment = app(ClaimShiftRole::class)->handle($role, (string) $helper->getKey());
    [, $viewerOnly] = staffingConsoleOperator(Brand::query()->findOrFail($role->brand_id), ['platform.access-admin', 'staffing.view-roster']);
    $viewersAssignment = app(ClaimShiftRole::class)->handle($role, (string) $viewerOnly->getKey());
    $dispatcher = app(ActionDispatcher::class);

    // A lead holds every capability but not this row.
    staffingConsoleSignIn($operator, $lead);
    expect(fn () => $dispatcher->dispatch(GiveBackShift::class, $assignment))->toThrow(AuthorizationDenied::class);

    // A holder without claim-own-shifts.
    staffingConsoleSignIn($operator, $viewerOnly);
    expect(fn () => $dispatcher->dispatch(GiveBackShift::class, $viewersAssignment))->toThrow(AuthorizationDenied::class);

    // The holder.
    staffingConsoleSignIn($operator, $helper);
    $dispatcher->dispatch(GiveBackShift::class, $assignment);

    expect($assignment->refresh()->state)->toBe(AssignmentState::Released)
        ->and($viewersAssignment->refresh()->state)->toBe(AssignmentState::Accepted);
});

it('refuses a console lead on a brand whose Staffing module is off', function (): void {
    $brand = $this->withBrand();
    [$operator, $lead] = staffingConsoleOperator($brand);
    $role = staffingTestRole(requiresApproval: true);
    $offer = app(ClaimShiftRole::class)->handle($role, (string) Str::ulid());
    staffingConsoleSignIn($operator, $lead);

    expect(fn () => app(ActionDispatcher::class)->dispatch(ConfirmAssignment::class, $offer, (string) $lead->getKey()))
        ->toThrow(AuthorizationDenied::class);
    expect($offer->refresh()->state)->toBe(AssignmentState::Offered);
});

it('refuses to assign someone who is not a member of the role\'s brand, for people and for the system alike', function (): void {
    [$operator, $lead, , , $role] = staffingAsWorld();
    $stranger = (string) Str::ulid();
    staffingConsoleSignIn($operator, $lead);

    expect(fn () => app(ActionDispatcher::class)->dispatch(AssignShiftRole::class, $role, $stranger, (string) $lead->getKey()))
        ->toThrow(NotABrandMember::class);
    expect(fn () => app(ActionDispatcher::class)->as(Actor::system('staffing:test'))->dispatch(AssignShiftRole::class, $role, $stranger, 'system'))
        ->toThrow(NotABrandMember::class);
    expect(Assignment::withoutBrandScope()->count())->toBe(0);
});

it('lets the named system actor claim and confirm without a session', function (): void {
    $this->withBrand();
    $role = staffingTestRole(requiresApproval: true);
    $system = app(ActionDispatcher::class)->as(Actor::system('staffing:test'));

    $offer = $system->dispatch(ClaimShiftRole::class, $role, (string) Str::ulid());
    $system->dispatch(ConfirmAssignment::class, $offer);

    expect($offer->refresh()->state)->toBe(AssignmentState::Accepted);
});

it('seeds the demo roster as the named system actor', function (): void {
    $source = (string) file_get_contents(base_path('database/seeders/Demo/DemoStaffingSeeder.php'));

    expect($source)->toContain("Actor::system('staffing:demo-seed')")
        ->and($source)->not->toContain('->handle(')
        ->and(class_exists(DemoStaffingSeeder::class))->toBeTrue();
});

it('has no Laravel policy for assignments any more', function (): void {
    expect(class_exists('Konventix\\Staffing\\Policies\\AssignmentPolicy'))->toBeFalse()
        ->and(method_exists(ModuleServiceProvider::class, 'policies'))->toBeFalse()
        ->and(method_exists(ModuleServiceProvider::class, 'registerPolicies'))->toBeFalse()
        ->and(Gate::getPolicyFor(Assignment::class))->toBeNull();
});
