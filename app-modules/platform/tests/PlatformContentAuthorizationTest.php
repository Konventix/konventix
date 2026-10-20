<?php

declare(strict_types=1);

use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\UploadedFile;
use Konventix\Identity\Models\User;
use Konventix\Platform\Actions\AddAdminFavorite;
use Konventix\Platform\Actions\AssignRoleToUser;
use Konventix\Platform\Actions\CreateRole;
use Konventix\Platform\Actions\CreateStaticPage;
use Konventix\Platform\Actions\DeleteMediaItem;
use Konventix\Platform\Actions\DeleteStaticPage;
use Konventix\Platform\Actions\RemoveAdminFavorite;
use Konventix\Platform\Actions\RevokeRoleFromUser;
use Konventix\Platform\Actions\SaveStaticPage;
use Konventix\Platform\Actions\UpdateRole;
use Konventix\Platform\Actions\UploadMediaItem;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\Exceptions\AuthorizationDenied;
use Konventix\Platform\Data\AdminFavoriteData;
use Konventix\Platform\Data\CreateStaticPageData;
use Konventix\Platform\Models\AdminFavorite;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\MediaItem;
use Konventix\Platform\Models\Permission as PermissionModel;
use Konventix\Platform\Models\Role;
use Konventix\Platform\Models\StaticPage;
use Konventix\Platform\Navigation\NavigationItem;
use Konventix\Platform\Navigation\NavigationRegistry;
use Konventix\Platform\Queries\MediaItemsQuery;
use Konventix\Platform\Queries\RolesQuery;
use Konventix\Platform\Queries\StaticPagesAdminQuery;
use Spatie\Permission\PermissionRegistrar;

/**
 * Step-5 R50/R52/R58/R64: pages, media, favourites and roles authorize on their Actions; the role list and the
 * finder stay inside the console scope (brands in reach, the operator team
 * for an operator user only); the console entry names its Query.
 */
function platformContentNavigationEntry(string $url): NavigationItem
{
    $items = (new ReflectionProperty(NavigationRegistry::class, 'items'))->getValue(app(NavigationRegistry::class));

    return collect($items)->first(fn (NavigationItem $item): bool => $item->module === 'platform' && $item->url === $url);
}

function platformContentRole(string $teamId): Role
{
    return Role::query()->create(['name' => 'R '.uniqid(), 'guard_name' => 'web', 'brand_id' => $teamId]);
}

it('refuses each role Action without its capability', function (string $action, Closure $arguments): void {
    platformAssertDenied($action, ...$arguments());
})->with([
    'create role' => [CreateRole::class, fn (): array => [(string) instanceOperator()->getKey(), 'X', []]],
    'update role' => [UpdateRole::class, fn (): array => [platformContentRole((string) instanceOperator()->getKey()), 'X', []]],
    'assign role' => [AssignRoleToUser::class, fn (): array => [platformContentRole((string) instanceOperator()->getKey()), (string) User::factory()->create()->getKey()]],
    'revoke role' => [RevokeRoleFromUser::class, fn (): array => [platformContentRole((string) instanceOperator()->getKey()), (string) User::factory()->create()->getKey()]],
]);

// The dispatcher's brand guard answers a role row out of reach with a 404
// (Task 1); the row rule of the Actions refuses a bare team id (create).
it('keeps the operator team out of a brand user\'s reach and in an operator user\'s', function (): void {
    $operator = instanceOperator();
    $mine = Brand::factory()->create(['operator_id' => $operator->getKey()]);
    $sibling = Brand::factory()->create(['operator_id' => $operator->getKey()]);
    $ownRole = platformContentRole((string) $mine->getKey());
    $siblingRole = platformContentRole((string) $sibling->getKey());
    $operatorRole = platformContentRole((string) $operator->getKey());
    $dispatcher = app(ActionDispatcher::class);

    $brandUser = brandConsoleUser($mine, ['platform.access-admin', 'platform.manage-roles']);
    platformConsoleSignIn($operator, $brandUser, (string) $mine->getKey());

    expect($dispatcher->query(RolesQuery::class)->pluck('id')->all())
        ->toContain($ownRole->getKey())
        ->not->toContain($siblingRole->getKey(), $operatorRole->getKey());

    foreach ([$siblingRole, $operatorRole] as $foreign) {
        expect(fn () => $dispatcher->dispatch(UpdateRole::class, $foreign, 'X', []))->toThrow(ModelNotFoundException::class)
            ->and(fn () => $dispatcher->dispatch(AssignRoleToUser::class, $foreign, (string) $brandUser->getKey()))->toThrow(ModelNotFoundException::class);
    }

    expect(fn () => $dispatcher->dispatch(CreateRole::class, (string) $operator->getKey(), 'Sneaky', []))
        ->toThrow(AuthorizationDenied::class);
});

it('lets an operator user reach the operator team and every brand', function (): void {
    $operator = instanceOperator();
    $registrar = app(PermissionRegistrar::class);
    $registrar->setPermissionsTeamId($operator->getKey());

    foreach (['platform.access-admin', 'platform.manage-roles'] as $name) {
        PermissionModel::query()->firstOrCreate(['name' => $name, 'guard_name' => 'web']);
    }

    $adminRole = platformContentRole((string) $operator->getKey());
    $adminRole->givePermissionTo(['platform.access-admin', 'platform.manage-roles']);
    $admin = User::factory()->create();
    $admin->assignRole($adminRole);
    $registrar->setPermissionsTeamId(null);
    $brand = Brand::factory()->create(['operator_id' => $operator->getKey()]);
    $operatorRole = platformContentRole((string) $operator->getKey());
    $brandRole = platformContentRole((string) $brand->getKey());
    platformConsoleSignIn($operator, $admin);

    expect(app(ActionDispatcher::class)->query(RolesQuery::class)->pluck('id')->all())
        ->toContain($operatorRole->getKey(), $brandRole->getKey());
});

it('refuses each page, media and favourite Action without its capability', function (string $action, Closure $arguments): void {
    platformAssertDenied($action, ...$arguments());
})->with([
    'create page' => [CreateStaticPage::class, fn (): array => [Brand::factory()->create(), CreateStaticPageData::from(['title' => 'T', 'slug' => 't'])]],
    'save page' => [SaveStaticPage::class, fn (): array => [StaticPage::factory()->create(['brand_id' => Brand::factory()->create()->getKey()]), null]],
    'delete page' => [DeleteStaticPage::class, fn (): array => [StaticPage::factory()->create(['brand_id' => Brand::factory()->create()->getKey()])]],
    'upload' => [UploadMediaItem::class, fn (): array => [(string) Brand::factory()->create()->getKey(), UploadedFile::fake()->image('a.png'), null, null]],
    'delete media' => [DeleteMediaItem::class, fn (): array => [MediaItem::factory()->create(['brand_id' => Brand::factory()->create()->getKey()])]],
]);

it('refuses removing and pinning for somebody else\'s favourites', function (): void {
    $owner = User::factory()->create();
    $favorite = AdminFavorite::query()->create(['user_id' => $owner->getKey(), 'url' => '/admin/brands', 'label' => 'Brands', 'position' => 1]);
    $stranger = User::factory()->create();
    $this->actingAs($stranger);
    $dispatcher = app(ActionDispatcher::class);

    expect(fn () => $dispatcher->dispatch(RemoveAdminFavorite::class, $stranger, $favorite))->toThrow(AuthorizationDenied::class)
        ->and(fn () => $dispatcher->dispatch(AddAdminFavorite::class, $owner, AdminFavoriteData::from(['url' => '/admin/x', 'label' => 'X'])))->toThrow(AuthorizationDenied::class);
});

it('lets the system actor unpin any favourite and the owner their own', function (): void {
    $owner = User::factory()->create();
    $dispatcher = app(ActionDispatcher::class);
    $first = AdminFavorite::query()->create(['user_id' => $owner->getKey(), 'url' => '/admin/brands', 'label' => 'Brands', 'position' => 1]);
    $second = AdminFavorite::query()->create(['user_id' => $owner->getKey(), 'url' => '/admin/pages', 'label' => 'Pages', 'position' => 2]);

    $dispatcher->as(Actor::system('test:favorites'))->dispatch(RemoveAdminFavorite::class, $owner, $first);
    $this->actingAs($owner);
    $dispatcher->dispatch(RemoveAdminFavorite::class, $owner, $second);

    expect(AdminFavorite::query()->where('user_id', $owner->getKey())->count())->toBe(0);
});

it('lists only the brand user\'s own brands\' pages and files', function (): void {
    $operator = instanceOperator();
    $mine = Brand::factory()->create(['operator_id' => $operator->getKey()]);
    $sibling = Brand::factory()->create(['operator_id' => $operator->getKey()]);
    $ownPage = StaticPage::factory()->create(['brand_id' => $mine->getKey()]);
    StaticPage::factory()->create(['brand_id' => $sibling->getKey()]);
    $ownFile = MediaItem::factory()->create(['brand_id' => $mine->getKey()]);
    MediaItem::factory()->create(['brand_id' => $sibling->getKey()]);
    $user = brandConsoleUser($mine, ['platform.access-admin', 'platform.view-static-pages', 'platform.view-media']);
    platformConsoleSignIn($operator, $user, (string) $mine->getKey());
    $dispatcher = app(ActionDispatcher::class);

    expect($dispatcher->query(StaticPagesAdminQuery::class)->pluck('id')->all())->toContain($ownPage->getKey())
        ->and($dispatcher->query(StaticPagesAdminQuery::class)->pluck('brand_id')->unique()->all())->toBe([$mine->getKey()])
        ->and($dispatcher->query(MediaItemsQuery::class)->pluck('id')->all())->toContain($ownFile->getKey())
        ->and($dispatcher->query(MediaItemsQuery::class)->pluck('brand_id')->unique()->all())->toBe([$mine->getKey()])
        ->and($dispatcher->query(StaticPagesAdminQuery::class, [(string) $sibling->getKey()])->count())->toBe(0);
});

it('names the page Query of the Pages, Media and Roles entries and no permission', function (string $url, string $query): void {
    $entry = platformContentNavigationEntry($url);

    expect($entry->query)->toBe($query);
})->with([
    'pages' => ['/admin/pages', StaticPagesAdminQuery::class],
    'media' => ['/admin/media', MediaItemsQuery::class],
    'roles' => ['/admin/roles', RolesQuery::class],
]);
