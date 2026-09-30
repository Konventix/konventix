<?php

declare(strict_types=1);

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;
use Konventix\Identity\Models\User;
use Konventix\Platform\Actions\StoreMediaUpload;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\Operator;
use Konventix\Platform\Models\Permission as PermissionModel;
use Konventix\Platform\Models\Role;
use Konventix\Sponsoring\Data\SponsorInput;
use Konventix\Sponsoring\Enums\Permission as SponsoringPermission;
use Spatie\Permission\PermissionRegistrar;

/*
 * Sponsoring's shared test helpers. Here rather than in a *Test.php because
 * more than one file calls them, and under `--parallel` a worker loads only
 * the test files it was handed (.ai/rules/tests.md). Prefixed: helper names
 * are process-global across every module's tests.
 */

/**
 * A real image in `$brand`'s media library, `$width` × `$height` pixels,
 * uploaded through Platform's own action so `MediaLibrary::dimensionsOf()`
 * has bytes to measure. The caller fakes the media disk first
 * (`Storage::fake('media')`).
 */
function sponsoringLogo(Brand $brand, int $width = 400, int $height = 200): string
{
    return (string) app(StoreMediaUpload::class)->handle(
        brandId: (string) $brand->getKey(),
        file: UploadedFile::fake()->image('sponsor-'.Str::lower(Str::random(6)).'.png', $width, $height),
        altText: null,
        uploadedByUserId: null,
    )->getKey();
}

/**
 * A valid sponsor form for `$logoMediaId`, with any field overridden.
 *
 * @param  array<string, mixed>  $overrides
 */
function sponsoringInput(string $logoMediaId, array $overrides = []): SponsorInput
{
    return SponsorInput::from([
        'name' => 'Hexatech',
        'url' => 'https://hexatech.example',
        'logoMediaId' => $logoMediaId,
        'logoDarkMediaId' => null,
        'description' => null,
        'active' => true,
        ...$overrides,
    ]);
}

/**
 * The operator that owns `$brand`, given an admin host and a user holding
 * the given capabilities on it, granted the way `permissions:sync`
 * materialises them — `staffingConsoleOperator()`'s shape, with every
 * Sponsoring capability as the default. The host is distinct from every
 * other module's: `operators.admin_host` is unique.
 *
 * @param  list<string>|null  $permissions
 * @return array{0: Operator, 1: User}
 */
function sponsoringConsoleOperator(Brand $brand, ?array $permissions = null, string $host = 'admin.sponsoring.test'): array
{
    $permissions ??= ['platform.access-admin', ...array_map(static fn (SponsoringPermission $case): string => $case->value, SponsoringPermission::cases())];

    $operator = Operator::query()->findOrFail($brand->operator_id);
    $operator->forceFill(['admin_host' => $host])->save();

    $registrar = app(PermissionRegistrar::class);
    $registrar->setPermissionsTeamId($operator->getKey());

    foreach ($permissions as $name) {
        PermissionModel::query()->firstOrCreate(['name' => $name, 'guard_name' => 'web']);
    }

    $role = Role::query()->create([
        'name' => 'Sponsoring Admin',
        'guard_name' => 'web',
        'brand_id' => $operator->getKey(),
    ]);
    $role->givePermissionTo($permissions);

    $admin = User::factory()->create();
    $admin->assignRole($role);

    $registrar->setPermissionsTeamId(null);

    return [$operator, $admin];
}
