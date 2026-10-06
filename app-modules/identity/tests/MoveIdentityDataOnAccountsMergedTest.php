<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Konventix\Identity\Models\BrandMembership;
use Konventix\Identity\Models\User;
use Konventix\Platform\Media\MediaLibrary;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\MediaItem;
use Konventix\Platform\Models\MediaUsage;
use Konventix\Platform\Models\Permission;
use Konventix\Platform\Models\Role;

/**
 * #285 (spec B8, operator 2026-10-05): brand memberships and role
 * assignments move. Memberships: the survivor's row stays, its missing
 * avatar/banner is filled from the closed account's. Roles: the union.
 */
function identityMoveMembership(string $userId, Brand $brand, array $attributes = []): BrandMembership
{
    $membership = new BrandMembership(['user_id' => $userId, 'first_seen_at' => now(), ...$attributes]);
    $membership->forceFill(['brand_id' => $brand->getKey()])->save();

    return $membership;
}

function identityMoveRoleRow(string $roleId, string $userId, string $brandId): void
{
    DB::table(config('permission.table_names.model_has_roles'))->insert([
        'role_id' => $roleId,
        'model_type' => (new User)->getMorphClass(),
        'model_id' => $userId,
        'brand_id' => $brandId,
    ]);
}

function identityMoveRolesOf(string $userId): array
{
    return DB::table(config('permission.table_names.model_has_roles'))
        ->where('model_type', (new User)->getMorphClass())
        ->where('model_id', $userId)
        ->orderBy('role_id')
        ->pluck('role_id')
        ->all();
}

it('moves a membership on a brand only the closed account visited', function (): void {
    $brand = $this->withBrand();
    $survivor = User::factory()->create();
    $closed = User::factory()->create();
    $membership = identityMoveMembership($closed->getKey(), $brand);

    $report = identityMergeDispatch($survivor->getKey(), $closed->getKey());

    expect($membership->refresh()->user_id)->toBe($survivor->getKey())
        ->and($report->toArray()['moved'])->toContain(['module' => 'identity', 'what' => 'Brand memberships', 'count' => 1]);
});

it('keeps the survivor membership on a shared brand and fills its missing avatar from the closed one', function (): void {
    $brand = $this->withBrand();
    $survivor = User::factory()->create();
    $closed = User::factory()->create();
    $avatar = MediaItem::factory()->create();
    $kept = identityMoveMembership($survivor->getKey(), $brand, ['first_seen_at' => now()->subDay()]);
    $dropped = identityMoveMembership($closed->getKey(), $brand, ['avatar_media_id' => $avatar->getKey(), 'first_seen_at' => now()->subYear()]);
    app(MediaLibrary::class)->recordUsage($avatar->getKey(), 'identity', 'membership', $dropped->getKey());

    $report = identityMergeDispatch($survivor->getKey(), $closed->getKey());

    $kept->refresh();
    expect(BrandMembership::withoutBrandScope()->whereKey($dropped->getKey())->exists())->toBeFalse()
        ->and($kept->avatar_media_id)->toBe($avatar->getKey())
        ->and($kept->first_seen_at->toDateString())->toBe(now()->subYear()->toDateString())
        ->and(MediaUsage::withoutBrandScope()->where('media_item_id', $avatar->getKey())->pluck('entity_id')->all())->toBe([$kept->getKey()])
        ->and($report->toArray()['conflicts'])->toBe([[
            'module' => 'identity',
            'what' => 'Brand membership on the same brand',
            'resolution' => "Kept the surviving account's membership and took over the closed account's images where it had none.",
        ]]);
});

it('never overwrites an image the survivor already has and releases the closed one', function (): void {
    $brand = $this->withBrand();
    $survivor = User::factory()->create();
    $closed = User::factory()->create();
    $mine = MediaItem::factory()->create();
    $theirs = MediaItem::factory()->create();
    $kept = identityMoveMembership($survivor->getKey(), $brand, ['banner_media_id' => $mine->getKey()]);
    $dropped = identityMoveMembership($closed->getKey(), $brand, ['banner_media_id' => $theirs->getKey()]);
    app(MediaLibrary::class)->recordUsage($theirs->getKey(), 'identity', 'membership', $dropped->getKey());

    identityMergeDispatch($survivor->getKey(), $closed->getKey());

    expect($kept->refresh()->banner_media_id)->toBe($mine->getKey())
        ->and(MediaUsage::withoutBrandScope()->where('media_item_id', $theirs->getKey())->exists())->toBeFalse();
});

it('gives the survivor the union of both accounts roles and keeps a shared role once', function (): void {
    $brand = $this->withBrand();
    $survivor = User::factory()->create();
    $closed = User::factory()->create();
    $crew = Role::query()->create(['name' => 'Crew', 'guard_name' => 'web', 'brand_id' => $brand->getKey()]);
    $desk = Role::query()->create(['name' => 'Desk', 'guard_name' => 'web', 'brand_id' => $brand->getKey()]);
    identityMoveRoleRow($crew->getKey(), $survivor->getKey(), $brand->getKey());
    identityMoveRoleRow($crew->getKey(), $closed->getKey(), $brand->getKey());
    identityMoveRoleRow($desk->getKey(), $closed->getKey(), $brand->getKey());

    $report = identityMergeDispatch($survivor->getKey(), $closed->getKey());

    expect(identityMoveRolesOf($survivor->getKey()))->toEqualCanonicalizing([$crew->getKey(), $desk->getKey()])
        ->and(identityMoveRolesOf($closed->getKey()))->toBe([])
        ->and($report->toArray()['moved'])->toContain(['module' => 'identity', 'what' => 'Role assignments', 'count' => 1])
        ->and($report->toArray()['conflicts'])->toContain([
            'module' => 'identity',
            'what' => 'Role held by both accounts',
            'resolution' => 'The surviving account keeps the role once.',
        ]);
});

it('never touches the role rows of an API token', function (): void {
    $brand = $this->withBrand();
    $closed = User::factory()->create();
    $role = Role::query()->create(['name' => 'Api', 'guard_name' => 'web', 'brand_id' => $brand->getKey()]);
    DB::table(config('permission.table_names.model_has_roles'))->insert([
        'role_id' => $role->getKey(),
        'model_type' => 'Konventix\Extensibility\Models\ApiToken',
        'model_id' => $closed->getKey(),
        'brand_id' => $brand->getKey(),
    ]);

    $survivor = User::factory()->create();

    identityMergeDispatch($survivor->getKey(), $closed->getKey());

    expect(DB::table(config('permission.table_names.model_has_roles'))->where('model_id', $closed->getKey())->count())->toBe(1)
        ->and(DB::table(config('permission.table_names.model_has_roles'))->where('model_id', $survivor->getKey())->count())->toBe(0);
});

it('changes nothing when the merge is delivered again', function (): void {
    $brand = $this->withBrand();
    $survivor = User::factory()->create();
    $closed = User::factory()->create();
    identityMoveMembership($closed->getKey(), $brand);
    $role = Role::query()->create(['name' => 'Crew', 'guard_name' => 'web', 'brand_id' => $brand->getKey()]);
    identityMoveRoleRow($role->getKey(), $closed->getKey(), $brand->getKey());

    identityMergeDispatch($survivor->getKey(), $closed->getKey());
    $again = identityMergeDispatch($survivor->getKey(), $closed->getKey());

    expect($again->toArray())->toBe(['moved' => [], 'conflicts' => []])
        ->and(BrandMembership::withoutBrandScope()->where('user_id', $survivor->getKey())->count())->toBe(1)
        ->and(identityMoveRolesOf($survivor->getKey()))->toBe([$role->getKey()]);
});

it('moves direct permissions and reports a shared one as a permission, not a role', function (): void {
    $brand = $this->withBrand();
    $survivor = User::factory()->create();
    $closed = User::factory()->create();
    $table = config('permission.table_names.model_has_permissions');
    $shared = Permission::query()->create(['name' => 'shared.thing', 'guard_name' => 'web']);
    $own = Permission::query()->create(['name' => 'closed.thing', 'guard_name' => 'web']);

    foreach ([[$shared, $survivor], [$shared, $closed], [$own, $closed]] as [$permission, $user]) {
        DB::table($table)->insert([
            'permission_id' => $permission->getKey(),
            'model_type' => (new User)->getMorphClass(),
            'model_id' => $user->getKey(),
            'brand_id' => $brand->getKey(),
        ]);
    }

    $report = identityMergeDispatch($survivor->getKey(), $closed->getKey());

    expect(DB::table($table)->where('model_id', $survivor->getKey())->count())->toBe(2)
        ->and(DB::table($table)->where('model_id', $closed->getKey())->count())->toBe(0)
        ->and(identityMergeLines($report, 'identity'))->toContain(['module' => 'identity', 'what' => 'Direct permissions', 'count' => 1])
        ->and(identityMergeLines($report, 'identity', 'conflicts'))->toBe([[
            'module' => 'identity',
            'what' => 'Permission held by both accounts',
            'resolution' => 'The surviving account keeps the permission once.',
        ]]);
});

it('keeps the overlapping brand once and moves the other when the closed account holds a role on two brands', function (): void {
    $brand = $this->withBrand();
    $other = Brand::factory()->create();
    $survivor = User::factory()->create();
    $closed = User::factory()->create();
    $crew = Role::query()->create(['name' => 'Crew', 'guard_name' => 'web', 'brand_id' => $brand->getKey()]);
    identityMoveRoleRow($crew->getKey(), $survivor->getKey(), $brand->getKey());
    identityMoveRoleRow($crew->getKey(), $closed->getKey(), $brand->getKey());
    identityMoveRoleRow($crew->getKey(), $closed->getKey(), $other->getKey());

    $report = identityMergeDispatch($survivor->getKey(), $closed->getKey());

    $table = config('permission.table_names.model_has_roles');

    expect(DB::table($table)->where('model_id', $survivor->getKey())->orderBy('brand_id')->pluck('brand_id')->all())
        ->toEqualCanonicalizing([$brand->getKey(), $other->getKey()])
        ->and(DB::table($table)->where('model_id', $closed->getKey())->count())->toBe(0)
        ->and(identityMergeLines($report, 'identity'))->toContain(['module' => 'identity', 'what' => 'Role assignments', 'count' => 1])
        ->and(identityMergeLines($report, 'identity', 'conflicts'))->toHaveCount(1);
});

it('forgets the cached permissions once the roles moved, but not in a dry run', function (): void {
    $brand = $this->withBrand();
    $survivor = User::factory()->create();
    $closed = User::factory()->create();
    $role = Role::query()->create(['name' => 'Crew', 'guard_name' => 'web', 'brand_id' => $brand->getKey()]);
    identityMoveRoleRow($role->getKey(), $closed->getKey(), $brand->getKey());
    $key = config('permission.cache.key');

    Cache::put($key, 'warm');
    identityMergeDispatch($survivor->getKey(), $closed->getKey(), dryRun: true);

    expect(Cache::get($key))->toBe('warm');

    identityMoveRoleRow($role->getKey(), $closed->getKey(), $brand->getKey());
    identityMergeDispatch($survivor->getKey(), $closed->getKey());

    expect(Cache::has($key))->toBeFalse();
});
