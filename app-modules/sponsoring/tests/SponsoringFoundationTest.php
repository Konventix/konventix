<?php

declare(strict_types=1);

use Konventix\Platform\Actions\UpdateBrandModules;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\Role;
use Konventix\Platform\Permissions\MaterializeDefaultRoles;
use Konventix\Sponsoring\Models\Sponsor;

/**
 * The module's footing (event sponsors design §3, D-SPO-01, D-SPO-08): a
 * sponsor is a brand's row, and switching the module on hands the brand two
 * starting roles (ADR-0045).
 */
it('materialises Sponsor Manager and Event Sponsors with console entry when the module is switched on', function (): void {
    $brand = $this->withBrand();

    app(UpdateBrandModules::class)->handle($brand, ['sponsoring' => true]);

    $manager = Role::query()->where('brand_id', $brand->getKey())->where('default_key', 'sponsoring.sponsor-manager')->firstOrFail();
    $picker = Role::query()->where('brand_id', $brand->getKey())->where('default_key', 'sponsoring.event-sponsors')->firstOrFail();

    // Derivation: each default carries its own capabilities plus the
    // `platform.access-admin` Platform appends to every brand default
    // (ADR-0045, amendment 2026-09-25); the Sponsor Manager also reads the
    // media library to pick a logo (#664); sorted as strings.
    expect($manager->name)->toBe('Sponsor Manager')
        ->and($manager->permissions->pluck('name')->sort()->values()->all())
        ->toBe(['platform.access-admin', 'platform.view-media', 'sponsoring.manage-sponsors', 'sponsoring.select-event-sponsors'])
        ->and($picker->name)->toBe('Event Sponsors')
        ->and($picker->permissions->pluck('name')->sort()->values()->all())
        ->toBe(['platform.access-admin', 'sponsoring.select-event-sponsors']);
});

it('hands platform.view-media to an untouched Sponsor Manager on the next sync and leaves a customised one alone (#664)', function (): void {
    $untouched = $this->withBrand();
    $customised = Brand::factory()->create(['operator_id' => $untouched->operator_id, 'slug' => 'spo-media-custom']);
    app(UpdateBrandModules::class)->handle($untouched, ['sponsoring' => true]);
    app(UpdateBrandModules::class)->handle($customised, ['sponsoring' => true]);

    $roleOf = fn (Brand $brand): Role => Role::query()->where('brand_id', $brand->getKey())->where('default_key', 'sponsoring.sponsor-manager')->firstOrFail();

    // What a brand had before this release: the role without the media grant.
    $roleOf($untouched)->revokePermissionTo('platform.view-media');
    $roleOf($customised)->revokePermissionTo('platform.view-media');
    $roleOf($customised)->forceFill(['customized_at' => now()])->save();

    app(MaterializeDefaultRoles::class)->handle($untouched);
    app(MaterializeDefaultRoles::class)->handle($customised);

    expect($roleOf($untouched)->hasPermissionTo('platform.view-media'))->toBeTrue()
        ->and($roleOf($customised)->hasPermissionTo('platform.view-media'))->toBeFalse();
});

it('stamps the brand on a new sponsor and keeps other brands\' sponsors out of reach', function (): void {
    $home = $this->withBrand();
    $mine = Sponsor::factory()->create(['name' => 'Hexatech']);

    $other = Brand::factory()->create(['operator_id' => $home->operator_id, 'slug' => 'spo-foundation-other']);
    $this->withBrand($other);
    Sponsor::factory()->create(['name' => 'Northwind']);

    $this->withBrand($home);

    expect($mine->brand_id)->toBe($home->getKey())
        ->and($mine->active)->toBeTrue()
        ->and(Sponsor::query()->pluck('name')->all())->toBe(['Hexatech']);
});
