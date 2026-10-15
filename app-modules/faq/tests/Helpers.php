<?php

declare(strict_types=1);

use Konventix\Faq\Data\FaqCategoryInput;
use Konventix\Faq\Data\FaqEntryInput;
use Konventix\Faq\Enums\Permission as FaqPermission;
use Konventix\Faq\Models\FaqCategory;
use Konventix\Faq\Models\FaqEntry;
use Konventix\Identity\Models\User;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\Operator;
use Konventix\Platform\Models\Permission as PermissionModel;
use Konventix\Platform\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/*
 * FAQ's shared test helpers. Here rather than in a *Test.php because more
 * than one file calls them, and under `--parallel` a worker loads only the
 * test files it was handed (.ai/rules/tests.md). Prefixed: helper names are
 * process-global across every module's tests.
 */

/**
 * The operator that owns `$brand`, given an admin host and a user holding
 * the given capabilities on it, granted the way `permissions:sync`
 * materialises them. The host is distinct from every other module's:
 * `operators.admin_host` is unique.
 *
 * @param  list<string>|null  $permissions
 * @return array{0: Operator, 1: User}
 */
function faqConsoleOperator(Brand $brand, ?array $permissions = null, string $host = 'admin.faq.test'): array
{
    $permissions ??= ['platform.access-admin', ...array_map(static fn (FaqPermission $case): string => $case->value, FaqPermission::cases())];

    $operator = Operator::query()->findOrFail($brand->operator_id);
    $operator->forceFill(['admin_host' => $host])->save();

    $registrar = app(PermissionRegistrar::class);
    $registrar->setPermissionsTeamId($operator->getKey());

    foreach ($permissions as $name) {
        PermissionModel::query()->firstOrCreate(['name' => $name, 'guard_name' => 'web']);
    }

    $role = Role::query()->create([
        'name' => 'FAQ Admin',
        'guard_name' => 'web',
        'brand_id' => $operator->getKey(),
    ]);
    $role->givePermissionTo($permissions);

    $admin = User::factory()->create();
    $admin->assignRole($role);

    $registrar->setPermissionsTeamId(null);

    return [$operator, $admin];
}

function faqSystem(): ActionDispatcher
{
    return app(ActionDispatcher::class)->as(Actor::system('faq:test'));
}

/** @param array<string, mixed> $attributes */
function faqCategory(array $attributes = []): FaqCategory
{
    return FaqCategory::factory()->create($attributes);
}

/** @param array<string, mixed> $attributes */
function faqEntry(FaqCategory $category, array $attributes = []): FaqEntry
{
    return FaqEntry::factory()->create(['category_id' => $category->getKey(), ...$attributes]);
}

/** @param array<string, mixed> $overrides */
function faqCategoryInput(array $overrides = []): FaqCategoryInput
{
    return FaqCategoryInput::from(['title' => 'Tickets', 'slug' => null, 'description' => null, 'published' => false, ...$overrides]);
}

/** @param array<string, mixed> $overrides */
function faqEntryInput(array $overrides = []): FaqEntryInput
{
    return FaqEntryInput::from([
        'question' => 'Wo parke ich?', 'slug' => null, 'answer' => 'Auf dem **Parkplatz**.',
        'visibility' => 'public', 'published' => false, 'categoryId' => null, ...$overrides,
    ]);
}
