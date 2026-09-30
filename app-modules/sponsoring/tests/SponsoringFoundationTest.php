<?php

declare(strict_types=1);

use Konventix\Platform\Actions\UpdateBrandModules;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\Role;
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
    // (ADR-0045, amendment 2026-09-25); sorted as strings.
    expect($manager->name)->toBe('Sponsor Manager')
        ->and($manager->permissions->pluck('name')->sort()->values()->all())
        ->toBe(['platform.access-admin', 'sponsoring.manage-sponsors', 'sponsoring.select-event-sponsors'])
        ->and($picker->name)->toBe('Event Sponsors')
        ->and($picker->permissions->pluck('name')->sort()->values()->all())
        ->toBe(['platform.access-admin', 'sponsoring.select-event-sponsors']);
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
