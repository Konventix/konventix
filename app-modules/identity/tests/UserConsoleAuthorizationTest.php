<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Konventix\Identity\Actions\LockUserAccount;
use Konventix\Identity\Actions\MergeUserAccounts;
use Konventix\Identity\Actions\PreviewAccountMerge;
use Konventix\Identity\Actions\UnlockUserAccount;
use Konventix\Identity\Actions\UpdateUserAccount;
use Konventix\Identity\Data\AdminUpdateUserData;
use Konventix\Identity\Enums\AccountState;
use Konventix\Identity\Models\BrandMembership;
use Konventix\Identity\Models\User;
use Konventix\Identity\Queries\AccountsInScopeQuery;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Exceptions\AuthorizationDenied;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\Operator;
use Konventix\Platform\Models\Permission as PermissionModel;
use Konventix\Platform\Models\Role;
use Konventix\Platform\Operators\ConsoleScope;
use Spatie\Permission\PermissionRegistrar;

/**
 * Step-5 R54/R55: the console's "may this person touch this account" (#370)
 * is one SQL constraint. The legacy PHP answer is kept here, verbatim, so
 * the dataset proves the SQL answers exactly what the controller answered
 * for every tie shape, for an operator user and for a brand user.
 */
function userConsoleLegacyTie(User $user, ConsoleScope $scope): bool
{
    $roles = fn () => DB::table('model_has_roles')
        ->where('model_id', $user->getKey())
        ->where('model_type', $user->getMorphClass());

    if ($scope->allBrandsAllowed()) {
        $own = [...$scope->brandIds(), (string) $scope->operatorId()];

        if (BrandMembership::withoutBrandScope()->where('user_id', $user->getKey())->whereIn('brand_id', $scope->brandIds())->exists()
            || $roles()->whereIn('brand_id', $own)->exists()) {
            return true;
        }

        return ! BrandMembership::withoutBrandScope()->where('user_id', $user->getKey())->exists()
            && ! $roles()->exists();
    }

    // `withoutBrandScope()` narrows to the scope's brands for a brand user
    // inside a request; this helper states that narrowing explicitly so it
    // does not depend on how the test resolved the request.
    return BrandMembership::withoutBrandScope()->where('user_id', $user->getKey())->whereIn('brand_id', $scope->brandIds())->exists()
        || $roles()->whereIn('brand_id', $scope->brandIds())->exists();
}

/**
 * @return array{0: Operator, 1: Brand, 2: Brand, 3: array<string, User>}
 */
function userConsoleTieShapes(): array
{
    [$operator] = identityConsoleAdmin(['platform.access-admin', 'identity.view-users']);
    $alpha = Brand::factory()->for($operator)->create(['slug' => 'tie-alpha']);
    $beta = Brand::factory()->for($operator)->create(['slug' => 'tie-beta']);
    $elsewhere = Operator::factory()->create();
    $elsewhere->forceFill(['admin_host' => 'admin.tie-elsewhere.test'])->save();
    $foreign = Brand::factory()->for($elsewhere)->create(['slug' => 'tie-foreign']);

    $role = function (string $team): Role {
        app(PermissionRegistrar::class)->setPermissionsTeamId($team);

        return Role::query()->create(['name' => 'Tie '.uniqid(), 'guard_name' => 'web', 'brand_id' => $team]);
    };
    $member = fn (Brand $brand): User => tap(User::factory()->create(), fn (User $user) => BrandMembership::factory()->create(['user_id' => $user->getKey(), 'brand_id' => $brand->getKey()]));
    $holder = function (string $team) use ($role): User {
        $user = User::factory()->create();
        app(PermissionRegistrar::class)->setPermissionsTeamId($team);
        $user->assignRole($role($team));

        return $user;
    };

    $shapes = [
        'member of alpha' => $member($alpha),
        'member of beta' => $member($beta),
        'member elsewhere only' => $member($foreign),
        'role on alpha' => $holder((string) $alpha->getKey()),
        'role on the operator' => $holder((string) $operator->getKey()),
        'role elsewhere only' => $holder((string) $foreign->getKey()),
        'no tie anywhere' => User::factory()->create(),
    ];
    app(PermissionRegistrar::class)->setPermissionsTeamId(null);

    return [$operator, $alpha, $beta, $shapes];
}

it('reaches exactly the accounts the PHP tie test reached, for an operator user', function (): void {
    [$operator, , , $shapes] = userConsoleTieShapes();
    [, $admin] = identityConsoleAdmin(['platform.access-admin', 'identity.view-users']);
    identityConsoleSignIn($operator, $admin);
    $scope = app(ConsoleScope::class);

    foreach ($shapes as $shape => $user) {
        $sql = app(ActionDispatcher::class)->query(AccountsInScopeQuery::class)->whereKey($user->getKey())->exists();

        expect($sql)->toBe(userConsoleLegacyTie($user, $scope), "operator user, {$shape}");
    }
});

it('reaches exactly the accounts the PHP tie test reached, for a brand user', function (): void {
    [$operator, $alpha, , $shapes] = userConsoleTieShapes();
    $console = brandConsoleUser($alpha, ['platform.access-admin', 'identity.view-users']);
    app(PermissionRegistrar::class)->setPermissionsTeamId($alpha->getKey());
    $this->actingAs($console);
    app(ConsoleScope::class)->resolve($operator, $console);
    app(ConsoleScope::class)->activate($alpha->getKey());
    $scope = app(ConsoleScope::class);

    foreach ($shapes as $shape => $user) {
        $sql = app(ActionDispatcher::class)->query(AccountsInScopeQuery::class)->whereKey($user->getKey())->exists();

        expect($sql)->toBe(userConsoleLegacyTie($user, $scope), "brand user, {$shape}");
    }
});

it('refuses each account Action without its capability', function (string $action, Closure $arguments): void {
    $account = User::factory()->create();

    identityAssertDenied($action, ...$arguments($account));
})->with([
    'update' => [UpdateUserAccount::class, fn (User $account): array => [$account, AdminUpdateUserData::from(['name' => 'X', 'email' => 'x@example.test', 'locale' => null, 'timezone' => null])]],
    'lock' => [LockUserAccount::class, fn (User $account): array => [$account, 'reason']],
    'unlock' => [UnlockUserAccount::class, fn (User $account): array => [$account]],
    'merge' => [MergeUserAccounts::class, fn (User $account): array => [$account, 'other@example.test', $account]],
    'preview' => [PreviewAccountMerge::class, fn (User $account): array => [$account, 'other@example.test', $account]],
]);

it('previews a merge through the dispatcher without moving anything', function (): void {
    [$operator, $admin] = identityConsoleAdmin(['platform.access-admin', 'identity.view-users', 'identity.manage-users']);
    identityConsoleSignIn($operator, $admin);
    $survivor = User::factory()->create();
    $other = User::factory()->create();

    $report = app(ActionDispatcher::class)->dispatch(PreviewAccountMerge::class, $survivor, $other->email, $admin);

    expect($report->isDryRun())->toBeTrue()
        ->and($other->refresh()->state)->toBe(AccountState::Active);
});

it('lets a console user change the address of, lock or unlock only an account whose every right they hold (#747)', function (): void {
    [$operator, $manager] = identityConsoleAdmin(['platform.access-admin', 'identity.view-users', 'identity.manage-users', 'identity.lock-user', 'identity.unlock-user']);
    $registrar = app(PermissionRegistrar::class);
    $registrar->setPermissionsTeamId($operator->getKey());
    $registrar->forgetCachedPermissions();

    // An account holding a right the manager lacks (a role) and one holding it directly (A2).
    PermissionModel::query()->firstOrCreate(['name' => 'platform.manage-api-tokens', 'guard_name' => 'web']);
    $stronger = User::factory()->create();
    $stronger->assignRole(Role::query()->create(['name' => 'Stronger', 'guard_name' => 'web', 'brand_id' => $operator->getKey()])->givePermissionTo('platform.manage-api-tokens'));
    $direct = User::factory()->create(['email' => 'direct@example.test']);
    $direct->givePermissionTo('platform.manage-api-tokens');
    $equal = User::factory()->create();
    $equal->assignRole(Role::query()->create(['name' => 'Equal', 'guard_name' => 'web', 'brand_id' => $operator->getKey()])->givePermissionTo('identity.view-users'));
    $plain = User::factory()->create();
    foreach ([$stronger, $equal, $plain, $direct] as $account) {
        BrandMembership::factory()->create(['user_id' => $account->getKey(), 'brand_id' => Brand::factory()->for($operator)->create()->getKey()]);
    }
    $registrar->setPermissionsTeamId(null);

    identityConsoleSignIn($operator, $manager);
    $dispatcher = app(ActionDispatcher::class);
    $data = fn (): AdminUpdateUserData => AdminUpdateUserData::from(['name' => 'X', 'email' => 'new@example.test', 'locale' => null, 'timezone' => null]);

    foreach ([$stronger, $direct] as $account) {
        expect($dispatcher->can(UpdateUserAccount::class, $account, $data()))->toBeFalse()
            ->and($dispatcher->can(LockUserAccount::class, $account, 'x'))->toBeFalse()
            ->and($dispatcher->can(UnlockUserAccount::class, $account))->toBeFalse();
    }

    foreach ([$equal, $plain] as $account) {
        expect($dispatcher->can(UpdateUserAccount::class, $account, $data()))->toBeTrue()
            ->and($dispatcher->can(LockUserAccount::class, $account, 'x'))->toBeTrue()
            ->and($dispatcher->can(UnlockUserAccount::class, $account))->toBeTrue();
    }

    $before = $stronger->email;
    expect(fn () => $dispatcher->dispatch(UpdateUserAccount::class, $stronger, $data()))->toThrow(AuthorizationDenied::class);
    expect($stronger->fresh()->email)->toBe($before);
});
