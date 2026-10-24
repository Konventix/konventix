<?php

declare(strict_types=1);

use Konventix\Content\Enums\Permission;
use Konventix\Content\Providers\ContentServiceProvider;
use Konventix\Platform\Actions\UpdateRole;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\Permission as PermissionModel;
use Konventix\Platform\Models\Role;
use Konventix\Platform\Permissions\MaterializeDefaultRoles;

/**
 * D-CNT-10 (#135): the default "Content Editor" writes entries and does not
 * publish them. Authoring and publishing are separate capabilities
 * (`Permission`), and the shipped role used to hold both because it spread
 * `Permission::cases()`. Publishing stays with Brand Admin and with any role
 * an operator grants it to; `permissions:sync` narrows an editor that still
 * equals the shipped default and leaves one an operator saved alone
 * (ADR-0045).
 *
 * Helper names prefixed: Pest helpers are process-global (.ai/rules/tests.md).
 */
function contentEditorRoleOf(Brand $brand): ?Role
{
    return Role::query()->where('brand_id', $brand->getKey())->where('default_key', 'content.editor')->first();
}

/**
 * A "Content Editor" the way a release before 0.35.5 materialized it: all
 * three Content capabilities and console entry, untouched by any operator.
 */
function contentEditorRoleAsShippedBefore(Brand $brand): Role
{
    $role = Role::query()->create([
        'name' => 'Content Editor',
        'guard_name' => 'web',
        'brand_id' => $brand->getKey(),
        'default_key' => 'content.editor',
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
function contentEditorGrants(Role $role): array
{
    // Sorted by name, because the relation reads without an ORDER BY.
    return $role->refresh()->unsetRelation('permissions')->permissions()->pluck('name')->sort()->values()->all();
}

it('ships Content Editor with view and manage, listed explicitly, and without publish (D-CNT-10)', function (): void {
    $roles = (new ContentServiceProvider(app()))->defaultRoles();

    expect($roles)->toHaveCount(1)
        ->and($roles[0]->key)->toBe('content.editor')
        ->and($roles[0]->name)->toBe('Content Editor')
        ->and($roles[0]->permissions)->toBe(['content.view-entries', 'content.manage-entries']);
});

it('makes a new Content capability a decision: the editor holds every case but the publish one', function (): void {
    // The default set is a list, not `Permission::cases()`, so a case added
    // to the enum reaches no editor by itself. This fails until its author
    // either adds it to the editor or names it here, with the reason.
    $withheld = [Permission::PublishEntries->value];
    $editor = (new ContentServiceProvider(app()))->defaultRoles()[0]->permissions;
    $all = array_map(static fn (Permission $case): string => $case->value, Permission::cases());

    expect(array_values(array_diff($all, $withheld)))->toEqualCanonicalizing($editor);
});

it('lets Brand Admin publish and the shipped Content Editor not', function (): void {
    $brand = Brand::factory()->create(['slug' => 'cnt-role-split']);

    app(MaterializeDefaultRoles::class)->handle($brand);

    $editor = contentEditorRoleOf($brand);
    $admin = Role::query()->where('brand_id', $brand->getKey())->where('default_key', 'platform.brand-admin')->firstOrFail();

    expect($editor)->not->toBeNull()
        ->and($editor->hasPermissionTo('content.view-entries'))->toBeTrue()
        ->and($editor->hasPermissionTo('content.manage-entries'))->toBeTrue()
        ->and($editor->hasPermissionTo('content.publish-entries'))->toBeFalse()
        ->and($admin->hasPermissionTo('content.publish-entries'))->toBeTrue();
});

it('narrows a Content Editor that still equals the old default on permissions:sync, and leaves a saved one alone', function (): void {
    $untouched = Brand::factory()->create(['slug' => 'cnt-sync-untouched']);
    $edited = Brand::factory()->create(['slug' => 'cnt-sync-edited']);

    contentEditorRoleAsShippedBefore($untouched);
    $kept = contentEditorRoleAsShippedBefore($edited);

    // An operator who wants its editors to publish saves the role (renamed,
    // here, to make the "left alone" visible in the name too).
    app(UpdateRole::class)->handle($kept, 'Our Editors', [
        'content.view-entries',
        'content.manage-entries',
        'content.publish-entries',
        'platform.access-admin',
    ]);

    $this->artisan('permissions:sync')
        ->expectsOutputToContain('Default roles for ['.$untouched->name.']')
        ->assertSuccessful();

    $narrowed = contentEditorRoleOf($untouched);
    $left = contentEditorRoleOf($edited);

    expect($narrowed->name)->toBe('Content Editor')
        ->and(contentEditorGrants($narrowed))->toBe(['content.manage-entries', 'content.view-entries', 'platform.access-admin'])
        ->and($narrowed->customized_at)->toBeNull()
        ->and($left->name)->toBe('Our Editors')
        ->and($left->customized_at)->not->toBeNull()
        ->and(contentEditorGrants($left))->toBe(['content.manage-entries', 'content.publish-entries', 'content.view-entries', 'platform.access-admin']);

    // A second run changes nothing: still narrowed, still left alone.
    $this->artisan('permissions:sync')->assertSuccessful();

    expect(contentEditorGrants(contentEditorRoleOf($untouched)))->toBe(['content.manage-entries', 'content.view-entries', 'platform.access-admin'])
        ->and(contentEditorGrants(contentEditorRoleOf($edited)))->toContain('content.publish-entries');
});
