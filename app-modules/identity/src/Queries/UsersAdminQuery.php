<?php

declare(strict_types=1);

namespace Konventix\Identity\Queries;

use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Konventix\Identity\Enums\Permission;
use Konventix\Identity\Models\BrandMembership;
use Konventix\Identity\Models\User;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\Query;
use Konventix\Platform\Operators\ConsoleScope;

/**
 * The console's account list (ADR-0016: accounts are operator-global).
 * Arguments: `?string $brandId` (the brand filter), `bool $undeliverableOnly`
 * (#529), `?string $search` (name, address, username without its `@`).
 * The console's pick narrows the list through brand membership; a brand user
 * never sees the unscoped list (#163) — `BrandMembership::withoutBrandScope()`
 * narrows to their brands. Exactly the list `UserAdminController::index()`
 * built before step 5; it does not apply the tie test (the list never did).
 *
 * @implements Query<User>
 */
final class UsersAdminQuery implements Query
{
    public static function capability(): BackedEnum
    {
        return Permission::ViewUsers;
    }

    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        $brandId = $arguments[0] ?? null;
        $undeliverableOnly = (bool) ($arguments[1] ?? false);
        $search = $arguments[2] ?? null;
        $scope = app(ConsoleScope::class);

        return User::query()
            ->when($brandId !== null || ! $scope->allBrandsAllowed(), fn (Builder $query) => $query->whereIn(
                'id',
                BrandMembership::withoutBrandScope()
                    ->when($brandId !== null, fn ($memberships) => $memberships->forBrand((string) $brandId))
                    ->select('user_id'),
            ))
            ->when($undeliverableOnly, fn (Builder $query) => $query->whereNotNull('email_undeliverable_at'))
            ->when(is_string($search) && $search !== '', function (Builder $query) use ($search): void {
                $term = '%'.$search.'%';
                $usernameTerm = '%'.ltrim($search, '@').'%';

                $query->where(function (Builder $inner) use ($term, $usernameTerm): void {
                    $inner->where('name', 'ilike', $term)
                        ->orWhere('email', 'ilike', $term)
                        ->orWhere('username', 'ilike', $usernameTerm);
                });
            });
    }
}
