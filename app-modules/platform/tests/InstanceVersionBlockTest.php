<?php

declare(strict_types=1);

use Illuminate\Cache\Events\KeyWritten;
use Illuminate\Support\Facades\Event;
use Inertia\Testing\AssertableInertia;
use Konventix\Identity\Models\User;
use Konventix\Platform\Actions\UpdateFooterColumns;
use Konventix\Platform\Blocks\BlockRegistry;
use Konventix\Platform\Blocks\Types\InstanceVersionBlock;
use Konventix\Platform\Blocks\ViewerIndependent;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\FooterColumn;
use Konventix\Platform\Models\Operator;
use Konventix\Platform\Models\Permission as PermissionModel;
use Konventix\Platform\Models\Role;
use Konventix\Platform\Models\StaticPage;
use Spatie\Permission\PermissionRegistrar;

/**
 * The `instance-version` block (D-PLT-18): the version line `AppFooter.vue`
 * used to hard-code, as a block in a footer column. It shows what a
 * brand-facing page may know about the build (D-PLT-16) and nothing else.
 */

/** The current brand, under an operator, with one operator-wide column holding the block. */
function instanceVersionFooter(Brand $brand, array $blockData = ['prefix' => null]): Operator
{
    $operator = Operator::factory()->create();
    $brand->forceFill(['operator_id' => $operator->getKey()])->save();

    FooterColumn::factory()->create([
        'operator_id' => $operator->getKey(),
        'heading' => null,
        'blocks' => [['type' => 'instance-version', 'data' => $blockData]],
        'position' => 0,
    ]);

    return $operator;
}

/**
 * A console user who may edit the footer, and the operator whose admin host
 * to reach it on.
 *
 * @return array{0: Operator, 1: User}
 */
function instanceVersionFooterEditor(string $host): array
{
    $operator = Operator::factory()->create();
    $operator->forceFill(['admin_host' => $host])->save();

    $registrar = app(PermissionRegistrar::class);
    $registrar->setPermissionsTeamId($operator->getKey());

    $permissions = ['platform.access-admin', 'platform.manage-footer-links'];

    foreach ($permissions as $name) {
        PermissionModel::query()->firstOrCreate(['name' => $name, 'guard_name' => 'web']);
    }

    $role = Role::query()->create(['name' => 'Footer Editor', 'guard_name' => 'web', 'brand_id' => $operator->getKey()]);
    $role->givePermissionTo($permissions);

    $admin = User::factory()->create();
    $admin->assignRole($role);
    $registrar->setPermissionsTeamId(null);

    return [$operator, $admin];
}

/** The footer's blocks as the shell hands them to the page. */
function instanceVersionFooterBlocks(AssertableInertia $page): array
{
    return collect($page->toArray()['props']['footer']['columns'])->pluck('blocks')->flatten(1)->all();
}

/*
|--------------------------------------------------------------------------
| The type
|--------------------------------------------------------------------------
*/

it('registers the block as Platform\'s own, with an editor and without a viewer', function (): void {
    $this->withBrand();
    $type = app(BlockRegistry::class)->all()['instance-version'] ?? null;

    expect($type)->toBeInstanceOf(InstanceVersionBlock::class)
        ->and($type->module())->toBe('platform')
        ->and($type->component())->toBe('platform/blocks/InstanceVersionBlock')
        ->and($type->editorComponent())->toBe('platform/blocks/editors/InstanceVersionEditor')
        ->and($type->defaultData())->toBe(['prefix' => null])
        // Declared, not assumed (D-PLT-15): one rendering serves every viewer.
        ->and($type)->toBeInstanceOf(ViewerIndependent::class)
        ->and(app(BlockRegistry::class)->editable())->toHaveKey('instance-version');
});

/*
|--------------------------------------------------------------------------
| What it shows: Major.Minor and nothing else (D-PLT-16)
|--------------------------------------------------------------------------
*/

it('shows only Major.Minor, however much the build is known to be', function (): void {
    config([
        'app.version' => '0.34.2',
        'app.commit' => 'f3b9c2a17d6e4a58b0c1d2e3f4a5b6c7d8e9f012',
        'app.build_date' => '2026-10-21T12:03:09Z',
    ]);
    instanceVersionFooter($this->withBrand());

    $this->get('/')
        ->assertOk()
        ->assertInertia(function (AssertableInertia $page): void {
            $blocks = instanceVersionFooterBlocks($page);
            $everything = json_encode($page->toArray()['props'], JSON_THROW_ON_ERROR);

            expect($blocks)->toHaveCount(1)
                ->and($blocks[0]['key'])->toBe('instance-version')
                ->and($blocks[0]['component'])->toBe('platform/blocks/InstanceVersionBlock')
                ->and($blocks[0]['props'])->toBe(['prefix' => 'Version', 'version' => '0.34'])
                // Nowhere on the page, not just in the block.
                ->and($everything)->not->toContain('0.34.2')
                ->and($everything)->not->toContain('f3b9c2a1')
                ->and($everything)->not->toContain('2026-10-21T12:03:09');
        });
});

it('shows dev for anything that is not a SemVer, a commit hash included, and never the value itself', function (string $configured): void {
    config(['app.version' => $configured]);
    instanceVersionFooter($this->withBrand());

    $this->get('/')
        ->assertOk()
        ->assertInertia(function (AssertableInertia $page) use ($configured): void {
            expect(instanceVersionFooterBlocks($page)[0]['props']['version'])->toBe('dev')
                ->and(json_encode($page->toArray()['props'], JSON_THROW_ON_ERROR))->not->toContain($configured);
        });
})->with([
    'a commit hash' => 'f3b9c2a17d6e4a58b0c1d2e3f4a5b6c7d8e9f012',
    'a branch' => 'feat/f4b-version-block',
    'a nightly label' => 'nightly-build-4711',
]);

it('shows dev on an instance that was given no version', function (): void {
    config(['app.version' => null]);
    instanceVersionFooter($this->withBrand());

    $this->get('/')->assertInertia(fn (AssertableInertia $page) => expect(instanceVersionFooterBlocks($page)[0]['props']['version'])->toBe('dev'));
});

it('words the line with the operator\'s prefix, and with the localized "Version" without one', function (?string $prefix, string $expected): void {
    config(['app.version' => '1.7.3']);
    instanceVersionFooter($this->withBrand(), ['prefix' => $prefix]);

    $this->get('/')
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => expect(instanceVersionFooterBlocks($page)[0]['props'])->toBe(['prefix' => $expected, 'version' => '1.7']));
})->with([
    'none' => [null, 'Version'],
    'blank' => ['   ', 'Version'],
    'empty' => ['', 'Version'],
    'their own' => ['Release', 'Release'],
    'trimmed' => ['  Build ', 'Build'],
]);

it('shows the new version at once after a deploy, because the cache is keyed by the full version', function (): void {
    config(['app.version' => '0.34.2']);
    instanceVersionFooter($this->withBrand());

    $this->get('/')->assertInertia(fn (AssertableInertia $page) => expect(instanceVersionFooterBlocks($page)[0]['props']['version'])->toBe('0.34'));

    config(['app.version' => '0.35.0']);

    $this->get('/')->assertInertia(fn (AssertableInertia $page) => expect(instanceVersionFooterBlocks($page)[0]['props']['version'])->toBe('0.35'));
});

it('puts the line on a static page too, because the block registry offers a type on every composer', function (): void {
    config(['app.version' => '0.34.2']);
    $this->withBrand();
    StaticPage::factory()->published()->create([
        'slug' => 'about',
        'blocks' => [['type' => 'instance-version', 'data' => ['prefix' => 'Running']]],
    ]);

    $this->get('/pages/about')
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('blocks.0.component', 'platform/blocks/InstanceVersionBlock')
            ->where('blocks.0.props', ['prefix' => 'Running', 'version' => '0.34']));
});

/*
|--------------------------------------------------------------------------
| The same for every viewer (D-PLT-15)
|--------------------------------------------------------------------------
*/

it('renders the same for a guest and a signed-in user, from one shared cache entry', function (): void {
    config(['app.version' => '0.34.2']);
    instanceVersionFooter($this->withBrand());

    $written = [];
    Event::listen(KeyWritten::class, function (KeyWritten $event) use (&$written): void {
        if (str_contains($event->key, ':blocks:')) {
            $written[] = $event->value;
        }
    });

    $guest = null;
    $this->get('/')->assertInertia(function (AssertableInertia $page) use (&$guest): void {
        $guest = instanceVersionFooterBlocks($page);
    });

    $signedIn = null;
    $this->actingAs(User::factory()->create())->get('/')->assertInertia(function (AssertableInertia $page) use (&$signedIn): void {
        $signedIn = instanceVersionFooterBlocks($page);
    });

    expect($guest)->not->toBeEmpty()
        ->and($signedIn)->toBe($guest)
        // Rendered once for the brand, not once per viewer ...
        ->and($written)->toHaveCount(1)
        // ... and stored as a finished rendering, not as a placeholder to
        // resolve for each request (what a type nobody classified gets).
        ->and($written[0]['value']['template'][0]['live'])->toBeFalse()
        ->and($written[0]['value']['template'][0]['rendered']['props'])->toBe(['prefix' => 'Version', 'version' => '0.34']);
});

/*
|--------------------------------------------------------------------------
| The footer's one whitelist
|--------------------------------------------------------------------------
*/

it('lets a footer column hold the block, and keeps refusing the types that are not footer blocks', function (): void {
    [$operator, $admin] = instanceVersionFooterEditor('admin.versionblock.test');
    $url = 'http://admin.versionblock.test/admin/settings/footer/columns';

    $this->actingAs($admin)
        ->put($url, [
            'brandId' => null,
            'columns' => [['heading' => 'About', 'blocks' => [['type' => 'instance-version', 'data' => ['prefix' => 'Release']]]]],
        ])
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    $column = FooterColumn::query()->where('operator_id', $operator->getKey())->sole();

    expect($column->blocks->toArray())->toBe([['type' => 'instance-version', 'data' => ['prefix' => 'Release']]]);

    $this->actingAs($admin)
        ->from('http://admin.versionblock.test/admin/settings/footer')
        ->put($url, ['brandId' => null, 'columns' => [['heading' => null, 'blocks' => [['type' => 'hero', 'data' => ['heading' => 'x']]]]]])
        ->assertSessionHasErrors('columns.0.blocks.0.type');
});

it('refuses a prefix that is too long, and keeps it out of the exact version\'s reach', function (): void {
    [, $admin] = instanceVersionFooterEditor('admin.versionblocklong.test');

    $this->actingAs($admin)
        ->from('http://admin.versionblocklong.test/admin/settings/footer')
        ->put('http://admin.versionblocklong.test/admin/settings/footer/columns', [
            'brandId' => null,
            'columns' => [['heading' => null, 'blocks' => [['type' => 'instance-version', 'data' => ['prefix' => str_repeat('v', 31)]]]]],
        ])
        ->assertSessionHasErrors('columns.0.blocks.0.data.prefix');
});

it('offers the footer editor exactly the types the write accepts', function (): void {
    [, $admin] = instanceVersionFooterEditor('admin.versionblocktypes.test');

    $this->actingAs($admin)
        ->get('http://admin.versionblocktypes.test/admin/settings/footer')
        ->assertOk()
        ->assertInertia(function (AssertableInertia $page): void {
            $offered = collect($page->toArray()['props']['types'])->pluck('key')->sort()->values()->all();
            $accepted = collect(UpdateFooterColumns::FOOTER_BLOCKS)->sort()->values()->all();

            expect($offered)->toBe($accepted)
                ->and($offered)->toContain('instance-version');
        });
});
