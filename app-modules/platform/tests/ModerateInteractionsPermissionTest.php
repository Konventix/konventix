<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Konventix\Platform\Enums\Permission;
use Konventix\Platform\Models\Permission as PermissionModel;
use Konventix\Platform\Models\Role;

/**
 * D-INT-08: one capability replaces Content's comment moderation and the
 * report half of Community's; every role that held either keeps moderating.
 */
it('grants the new capability to every role that held either old one', function (): void {
    $brand = $this->withBrand();
    $content = PermissionModel::query()->firstOrCreate(['name' => 'content.moderate-comments', 'guard_name' => 'web']);
    $community = PermissionModel::query()->firstOrCreate(['name' => 'community.moderate-community', 'guard_name' => 'web']);
    $editors = Role::query()->create(['name' => 'Editors', 'guard_name' => 'web', 'brand_id' => $brand->getKey()]);
    $desk = Role::query()->create(['name' => 'Desk', 'guard_name' => 'web', 'brand_id' => $brand->getKey()]);
    $bystanders = Role::query()->create(['name' => 'Bystanders', 'guard_name' => 'web', 'brand_id' => $brand->getKey()]);
    $editors->givePermissionTo($content);
    $desk->givePermissionTo($community);

    $migration = require base_path('app-modules/platform/database/migrations/2026_10_03_110000_grant_moderate_interactions.php');
    $migration->up();
    $migration->up(); // idempotent

    $holders = DB::table('role_has_permissions')
        ->join('permissions', 'permissions.id', '=', 'role_has_permissions.permission_id')
        ->where('permissions.name', Permission::ModerateInteractions->value)
        ->pluck('role_has_permissions.role_id')
        ->sort()->values()->all();

    expect($holders)->toBe(collect([$editors->getKey(), $desk->getKey()])->sort()->values()->all())
        ->and($bystanders->fresh()->hasPermissionTo(Permission::ModerateInteractions->value))->toBeFalse();
});

it('ships a Moderator default role', function (): void {
    $brand = $this->withBrand();
    $this->artisan('permissions:sync')->assertSuccessful();

    $moderator = Role::query()->where('brand_id', $brand->getKey())->where('default_key', 'platform.moderator')->firstOrFail();

    expect($moderator->permissions->pluck('name')->all())->toContain('platform.moderate-interactions');
});
