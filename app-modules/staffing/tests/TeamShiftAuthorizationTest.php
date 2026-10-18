<?php

declare(strict_types=1);

use Illuminate\Database\Eloquent\ModelNotFoundException;
use Konventix\Identity\Models\User;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\Exceptions\AuthorizationDenied;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\Operator;
use Konventix\Staffing\Actions\CancelShift;
use Konventix\Staffing\Actions\CreateShift;
use Konventix\Staffing\Actions\CreateTeam;
use Konventix\Staffing\Actions\DeleteTeam;
use Konventix\Staffing\Actions\PublishShift;
use Konventix\Staffing\Actions\UpdateShift;
use Konventix\Staffing\Actions\UpdateTeam;
use Konventix\Staffing\Exceptions\ShiftVersionConflict;
use Konventix\Staffing\Models\EventSummary;
use Konventix\Staffing\Models\Shift;
use Konventix\Staffing\Models\Team;

/**
 * ADR-0015 for the team and shift Actions (addendum §5): one denial per
 * Action (audited and logged, nothing written), one allow per Action through
 * the dispatcher inside a resolved console scope, the row half (module off,
 * scope not resolved, foreign brand, system actor) and the roles sub-rule of
 * CreateShift / UpdateShift. The console behaviour itself stays pinned by
 * TeamEndpointsTest and ShiftEndpointsTest.
 *
 * Helpers are prefixed `staffingTs`: Pest helpers are process-global
 * (.ai/rules/tests.md).
 */

/**
 * A brand with Staffing on, an operator-level holder of `$permissions` (all
 * of Staffing's by default), the event's summary, one team and one draft
 * shift with one role.
 *
 * @param  list<string>|null  $permissions
 * @return array{0: Operator, 1: User, 2: EventSummary, 3: Team, 4: Shift}
 */
function staffingTsWorld(?array $permissions = null): array
{
    $brand = test()->withBrand();
    test()->activateModule('staffing', $brand);
    [$operator, $holder] = staffingConsoleOperator($brand, $permissions);
    $summary = staffingSummary();
    $team = app(CreateTeam::class)->handle($summary, 'Entrance', null, false);
    $shift = app(CreateShift::class)->handle($summary, $team, staffingInput($team->id));

    return [$operator, $holder, $summary, $team, $shift];
}

/**
 * The shift's stored roles as the editor submits them back.
 *
 * @return list<array{id: string, name: string, admissionRole: string, requiredHeadcount: int}>
 */
function staffingTsStoredRoles(Shift $shift): array
{
    return $shift->shiftRoles()->withoutGlobalScopes()->get()
        ->map(fn ($role): array => ['id' => $role->id, 'name' => $role->name, 'admissionRole' => $role->admission_role, 'requiredHeadcount' => $role->required_headcount])
        ->values()->all();
}

it('refuses CreateTeam without the capability, audited', function (): void {
    $this->withBrand();
    $summary = staffingSummary();

    staffingAssertDenied(CreateTeam::class, $summary, 'Entrance', null, false);

    expect(Team::withoutBrandScope()->count())->toBe(0);
});

it('refuses UpdateTeam without the capability, audited', function (): void {
    $this->withBrand();
    $team = app(CreateTeam::class)->handle(staffingSummary(), 'Entrance', null, false);

    staffingAssertDenied(UpdateTeam::class, $team, 'Door', null, true);

    expect($team->refresh()->name)->toBe('Entrance');
});

it('refuses DeleteTeam without the capability, audited', function (): void {
    $this->withBrand();
    $team = app(CreateTeam::class)->handle(staffingSummary(), 'Entrance', null, false);

    staffingAssertDenied(DeleteTeam::class, $team);

    expect(Team::withoutBrandScope()->whereKey($team->id)->exists())->toBeTrue();
});

it('refuses CreateShift without the capability, audited', function (): void {
    $this->withBrand();
    $summary = staffingSummary();
    $team = app(CreateTeam::class)->handle($summary, 'Entrance', null, false);

    staffingAssertDenied(CreateShift::class, $summary, $team, staffingInput($team->id));

    expect(Shift::withoutBrandScope()->count())->toBe(0);
});

it('refuses UpdateShift without the capability, audited', function (): void {
    $this->withBrand();
    $summary = staffingSummary();
    $team = app(CreateTeam::class)->handle($summary, 'Entrance', null, false);
    $shift = app(CreateShift::class)->handle($summary, $team, staffingInput($team->id));

    staffingAssertDenied(UpdateShift::class, $shift, staffingInput($team->id, roles: staffingTsStoredRoles($shift)), $shift->version);

    expect($shift->refresh()->version)->toBe(1);
});

it('refuses PublishShift without the capability, audited', function (): void {
    $this->withBrand();
    $summary = staffingSummary();
    $team = app(CreateTeam::class)->handle($summary, 'Entrance', null, false);
    $shift = app(CreateShift::class)->handle($summary, $team, staffingInput($team->id));

    staffingAssertDenied(PublishShift::class, $shift, null);

    expect($shift->refresh()->isPublished())->toBeFalse();
});

it('refuses CancelShift without the capability, audited', function (): void {
    $this->withBrand();
    $summary = staffingSummary();
    $team = app(CreateTeam::class)->handle($summary, 'Entrance', null, false);
    $shift = app(CreateShift::class)->handle($summary, $team, staffingInput($team->id));

    staffingAssertDenied(CancelShift::class, $shift, null);

    expect($shift->refresh()->isCancelled())->toBeFalse();
});

it('lets a console lead write teams through the dispatcher', function (): void {
    [$operator, $lead, $summary] = staffingTsWorld();
    staffingConsoleSignIn($operator, $lead);
    $dispatcher = app(ActionDispatcher::class);

    $team = $dispatcher->dispatch(CreateTeam::class, $summary, 'Bar', 'back-of-house', true);
    expect($team->name)->toBe('Bar')->and($team->requires_approval)->toBeTrue();

    $dispatcher->dispatch(UpdateTeam::class, $team, 'Taproom', null, false);
    expect($team->refresh()->name)->toBe('Taproom');

    $dispatcher->dispatch(DeleteTeam::class, $team);
    expect(Team::withoutBrandScope()->whereKey($team->id)->exists())->toBeFalse();
});

it('lets a console lead write shifts through the dispatcher', function (): void {
    [$operator, $lead, $summary, $team, $shift] = staffingTsWorld();
    staffingConsoleSignIn($operator, $lead);
    $dispatcher = app(ActionDispatcher::class);

    $created = $dispatcher->dispatch(CreateShift::class, $summary, $team, staffingInput($team->id, '2026-11-21T10:00:00', '2026-11-21T12:00:00'));
    expect(Shift::withoutBrandScope()->count())->toBe(2)->and($created->isPublished())->toBeFalse();

    $dispatcher->dispatch(UpdateShift::class, $shift, staffingInput($team->id, roles: staffingTsStoredRoles($shift)), $shift->version);
    expect($shift->refresh()->version)->toBe(2);

    $dispatcher->dispatch(PublishShift::class, $shift, (string) $lead->getKey());
    expect($shift->refresh()->isPublished())->toBeTrue();

    $dispatcher->dispatch(CancelShift::class, $shift, (string) $lead->getKey());
    expect($shift->refresh()->isCancelled())->toBeTrue();
});

it('refuses a console lead on a brand whose Staffing module is off', function (): void {
    $brand = $this->withBrand();
    [$operator, $lead] = staffingConsoleOperator($brand);
    $summary = staffingSummary();
    staffingConsoleSignIn($operator, $lead);

    expect(fn () => app(ActionDispatcher::class)->dispatch(CreateTeam::class, $summary, 'Entrance', null, false))
        ->toThrow(AuthorizationDenied::class);
    expect(Team::withoutBrandScope()->count())->toBe(0);
});

it('refuses a person whose request never resolved a console scope', function (): void {
    [$operator, $lead, $summary] = staffingTsWorld();
    staffingConsoleSignIn($operator, $lead, resolveScope: false);

    expect(fn () => app(ActionDispatcher::class)->dispatch(CreateTeam::class, $summary, 'Bar', null, false))
        ->toThrow(AuthorizationDenied::class);
});

it('answers a row of a brand outside the console scope with a not-found', function (): void {
    [$operator, $lead] = staffingTsWorld();
    $foreign = Brand::factory()->create(['operator_id' => Operator::factory()->create()->getKey(), 'slug' => 'ts-foreign']);
    $this->withBrand($foreign);
    $foreignSummary = staffingSummary();
    staffingConsoleSignIn($operator, $lead);

    expect(fn () => app(ActionDispatcher::class)->dispatch(CreateTeam::class, $foreignSummary, 'Bar', null, false))
        ->toThrow(ModelNotFoundException::class);
});

it('lets the named system actor publish without a session', function (): void {
    [, , , , $shift] = staffingTsWorld();

    app(ActionDispatcher::class)->as(Actor::system('staffing:test'))->dispatch(PublishShift::class, $shift, null);

    expect($shift->refresh()->isPublished())->toBeTrue();
});

// Addendum §5: `authorize()` adds "roles given or changed -> manage-shift-roles".
it('creates a shift with roles only for a planner who may manage shift roles', function (): void {
    [$operator, $planner, $summary, $team] = staffingTsWorld(['platform.access-admin', 'staffing.view-roster', 'staffing.manage-shifts']);
    staffingConsoleSignIn($operator, $planner);
    $dispatcher = app(ActionDispatcher::class);

    expect(fn () => $dispatcher->dispatch(CreateShift::class, $summary, $team, staffingInput($team->id)))
        ->toThrow(AuthorizationDenied::class);

    $dispatcher->dispatch(CreateShift::class, $summary, $team, staffingInput($team->id, '2026-11-21T10:00:00', '2026-11-21T12:00:00', roles: []));

    expect(Shift::withoutBrandScope()->count())->toBe(2);
});

it('lets a planner without manage-shift-roles save a shift only while its roles stay as stored', function (): void {
    [$operator, $planner, , $team, $shift] = staffingTsWorld(['platform.access-admin', 'staffing.view-roster', 'staffing.manage-shifts']);
    staffingConsoleSignIn($operator, $planner);
    $dispatcher = app(ActionDispatcher::class);
    $stored = staffingTsStoredRoles($shift);

    $dispatcher->dispatch(UpdateShift::class, $shift, staffingInput($team->id, roles: $stored), $shift->version);
    expect($shift->refresh()->version)->toBe(2);

    $changed = [[...$stored[0], 'requiredHeadcount' => 5]];
    expect(fn () => $dispatcher->dispatch(UpdateShift::class, $shift, staffingInput($team->id, roles: $changed), $shift->version))
        ->toThrow(AuthorizationDenied::class);

    $added = [...$stored, ['name' => 'Runner', 'admissionRole' => 'crew', 'requiredHeadcount' => 1]];
    expect(fn () => $dispatcher->dispatch(UpdateShift::class, $shift, staffingInput($team->id, roles: $added), $shift->version))
        ->toThrow(AuthorizationDenied::class);
});

// Review Focus 2: a brand-role console user (no operator-level role) writes in
// the brand they work in and gets 404 for an event of a sibling brand.
it('lets a brand-role console user create a team in their brand and answers 404 for a sibling brand', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('staffing', $brand);
    [$operator] = staffingConsoleOperator($brand);
    $user = brandConsoleUser($brand, ['platform.access-admin', 'staffing.view-roster', 'staffing.manage-teams']);
    $own = staffingSummary();

    $sibling = Brand::factory()->create(['operator_id' => $brand->operator_id, 'slug' => 'ts-sibling']);
    $this->withBrand($sibling);
    $this->activateModule('staffing', $sibling);
    $other = staffingSummary();
    $this->withBrand($brand);

    $this->actingAs($user)
        ->post("http://{$operator->admin_host}/admin/events/{$own->event_id}/staffing/teams", ['name' => 'Entrance', 'area' => null, 'requiresApproval' => false])
        ->assertRedirect()->assertSessionHasNoErrors();
    expect(Team::withoutBrandScope()->where('event_id', $own->event_id)->count())->toBe(1);

    $this->actingAs($user)
        ->post("http://{$operator->admin_host}/admin/events/{$other->event_id}/staffing/teams", ['name' => 'Entrance', 'area' => null, 'requiresApproval' => false])
        ->assertNotFound();
    expect(Team::withoutBrandScope()->where('event_id', $other->event_id)->count())->toBe(0);
});

// Addendum §8 #4: the capability is checked before the version.
it('answers the missing manage-shift-roles capability before a stale version', function (): void {
    [$operator, $planner, , $team, $shift] = staffingTsWorld(['platform.access-admin', 'staffing.view-roster', 'staffing.manage-shifts']);
    staffingConsoleSignIn($operator, $planner);
    $dispatcher = app(ActionDispatcher::class);
    $stored = staffingTsStoredRoles($shift);
    $added = [...$stored, ['name' => 'Runner', 'admissionRole' => 'crew', 'requiredHeadcount' => 1]];

    expect(fn () => $dispatcher->dispatch(UpdateShift::class, $shift, staffingInput($team->id, roles: $added), $shift->version + 1))
        ->toThrow(AuthorizationDenied::class);

    expect(fn () => $dispatcher->dispatch(UpdateShift::class, $shift, staffingInput($team->id, roles: $stored), $shift->version + 1))
        ->toThrow(ShiftVersionConflict::class);
});
