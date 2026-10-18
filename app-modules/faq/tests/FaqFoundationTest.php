<?php

declare(strict_types=1);

use Konventix\Faq\Enums\Permission;
use Konventix\Faq\Providers\FaqServiceProvider;
use Konventix\Faq\Queries\FaqCategoriesQuery;
use Konventix\Platform\Actions\UpdateBrandModules;
use Konventix\Platform\Models\Role;
use Konventix\Platform\Modules\ModuleGate;
use Konventix\Platform\Navigation\NavigationItem;
use Konventix\Platform\Navigation\NavigationRegistry;

it('is a gateable module discovered without a central list', function (): void {
    expect(FaqServiceProvider::moduleName())->toBe('faq')
        ->and(app(ModuleGate::class)->gateableModuleNames())->toContain('faq');
});

it('materialises the FAQ editor role when the module is switched on', function (): void {
    $brand = $this->withBrand();

    app(UpdateBrandModules::class)->handle($brand, ['faq' => true]);

    $role = Role::query()->where('brand_id', $brand->getKey())->where('default_key', 'faq.editor')->firstOrFail();

    // Platform appends console entry to every default role.
    expect($role->name)->toBe('FAQ-Redaktion')
        ->and($role->permissions->pluck('name')->sort()->values()->all())->toBe(['faq.manage-entries', 'platform.access-admin'])
        ->and(Permission::ManageEntries->value)->toBe('faq.manage-entries');
});

it('registers one console navigation entry guarded by the capability', function (): void {
    $entry = app(NavigationRegistry::class)
        ->all()
        ->first(fn (NavigationItem $item): bool => $item->module === 'faq');

    expect($entry)->not->toBeNull()
        ->and($entry->url)->toBe('/admin/faq')
        ->and($entry->icon)->toBe('circle-question-mark')
        ->and($entry->query)->toBe(FaqCategoriesQuery::class)
        ->and($entry->area)->toBe(NavigationItem::AREA_ADMIN);
});
