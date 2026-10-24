<?php

declare(strict_types=1);

use Konventix\Competition\Enums\Permission;
use Konventix\Competition\Providers\CompetitionServiceProvider;
use Konventix\Platform\Actions\UpdateRole;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\Permission as PermissionModel;
use Konventix\Platform\Models\Role;
use Konventix\Platform\Modules\ModuleGate;
use Konventix\Platform\Permissions\MaterializeDefaultRoles;
use Laravel\Pennant\Feature;

/**
 * D-CMP-51 (#135): the default "Tournament Admin" no longer holds
 * `competition.correct-results`. A correction cascades through the bracket
 * and standings derive from it, so it stays with Brand Admin and with any
 * role an operator grants it to (the Tournament Desk already lacked it).
 * `permissions:sync` narrows an admin that still equals the shipped default
 * and leaves one an operator saved alone (ADR-0045).
 *
 * Helper names prefixed: Pest helpers are process-global (.ai/rules/tests.md).
 */
function tournamentAdminRoleOf(Brand $brand): ?Role
{
    return Role::query()->where('brand_id', $brand->getKey())->where('default_key', 'competition.tournament-admin')->first();
}

/**
 * A "Tournament Admin" the way a release before 0.35.5 materialized it: all
 * nine Competition capabilities and console entry, untouched by any operator.
 */
function tournamentAdminRoleAsShippedBefore(Brand $brand): Role
{
    $role = Role::query()->create([
        'name' => 'Tournament Admin',
        'guard_name' => 'web',
        'brand_id' => $brand->getKey(),
        'default_key' => 'competition.tournament-admin',
    ]);

    $role->syncPermissions(array_map(
        static fn (string $name): PermissionModel => PermissionModel::query()->firstOrCreate(['name' => $name, 'guard_name' => 'web']),
        [...array_map(static fn (Permission $case): string => $case->value, Permission::cases()), 'platform.access-admin'],
    ));

    return $role;
}

/**
 * @return list<string>
 */
function tournamentAdminGrants(Role $role): array
{
    // Sorted by name, because the relation reads without an ORDER BY.
    return $role->refresh()->unsetRelation('permissions')->permissions()->pluck('name')->sort()->values()->all();
}

it('makes a new Competition capability a decision: the admin holds every case but the correction', function (): void {
    // The default set is a list, not `Permission::cases()`, so a case added
    // to the enum reaches no admin by itself. This fails until its author
    // either adds it to the admin or names it here, with the reason.
    $withheld = [Permission::CorrectResults->value];
    $admin = (new CompetitionServiceProvider(app()))->defaultRoles()[0]->permissions;
    $all = array_map(static fn (Permission $case): string => $case->value, Permission::cases());

    expect(array_values(array_diff($all, $withheld)))->toEqualCanonicalizing($admin);
});

it('lets Brand Admin correct a result and neither default competition role', function (): void {
    $brand = Brand::factory()->create(['slug' => 'cmp-role-split']);
    Feature::for($brand)->activate(app(ModuleGate::class)->featureName('competition'));

    app(MaterializeDefaultRoles::class)->handle($brand);

    $admin = tournamentAdminRoleOf($brand);
    $desk = Role::query()->where('brand_id', $brand->getKey())->where('default_key', 'competition.tournament-desk')->firstOrFail();
    $brandAdmin = Role::query()->where('brand_id', $brand->getKey())->where('default_key', 'platform.brand-admin')->firstOrFail();

    expect($admin)->not->toBeNull()
        ->and($admin->hasPermissionTo('competition.manage-competitions'))->toBeTrue()
        ->and($admin->hasPermissionTo('competition.record-results'))->toBeTrue()
        ->and($admin->hasPermissionTo('competition.correct-results'))->toBeFalse()
        ->and($desk->hasPermissionTo('competition.correct-results'))->toBeFalse()
        ->and($brandAdmin->hasPermissionTo('competition.correct-results'))->toBeTrue();
});

it('narrows a Tournament Admin that still equals the old default on permissions:sync, and leaves a saved one alone', function (): void {
    $untouched = Brand::factory()->create(['slug' => 'cmp-sync-untouched']);
    $edited = Brand::factory()->create(['slug' => 'cmp-sync-edited']);

    foreach ([$untouched, $edited] as $brand) {
        Feature::for($brand)->activate(app(ModuleGate::class)->featureName('competition'));
    }

    tournamentAdminRoleAsShippedBefore($untouched);
    $kept = tournamentAdminRoleAsShippedBefore($edited);

    // An operator who wants its admins to correct saves the role (renamed,
    // here, to make the "left alone" visible in the name too).
    app(UpdateRole::class)->handle($kept, 'Our Tournament Leads', [
        ...array_map(static fn (Permission $case): string => $case->value, Permission::cases()),
        'platform.access-admin',
    ]);

    $this->artisan('permissions:sync')
        ->expectsOutputToContain('Default roles for ['.$untouched->name.']')
        ->assertSuccessful();

    $narrowed = tournamentAdminRoleOf($untouched);
    $left = tournamentAdminRoleOf($edited);
    $expectedNarrow = [
        'competition.check-in-entrants',
        'competition.manage-competitions',
        'competition.manage-disciplines',
        'competition.manage-entrants',
        'competition.manage-schedule',
        'competition.record-results',
        'competition.view-competitions',
        'competition.view-entrant-contacts',
        'platform.access-admin',
    ];

    expect($narrowed->name)->toBe('Tournament Admin')
        ->and($narrowed->customized_at)->toBeNull()
        ->and(tournamentAdminGrants($narrowed))->toBe($expectedNarrow)
        ->and($left->name)->toBe('Our Tournament Leads')
        ->and($left->customized_at)->not->toBeNull()
        ->and(tournamentAdminGrants($left))->toContain('competition.correct-results')
        ->and(tournamentAdminGrants($left))->toHaveCount(count($expectedNarrow) + 1);

    // A second run changes nothing: still narrowed, still left alone.
    $this->artisan('permissions:sync')->assertSuccessful();

    expect(tournamentAdminGrants(tournamentAdminRoleOf($untouched)))->toBe($expectedNarrow)
        ->and(tournamentAdminGrants(tournamentAdminRoleOf($edited)))->toContain('competition.correct-results');
});
