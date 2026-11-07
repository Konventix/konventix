<?php

declare(strict_types=1);

namespace Konventix\Identity\Queries;

use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Konventix\Identity\Concerns\ScopesAccounts;
use Konventix\Identity\Enums\Permission;
use Konventix\Identity\Models\BrandMembership;
use Konventix\Identity\Models\User;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\ActorType;
use Konventix\Platform\Authorization\Query;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Operators\ConsoleScope;

/**
 * The finder of the account page and every console write on an account
 * (step-5 R54): an account out of the console's reach does not exist (404).
 * A system actor reaches every account; a person whose scope is not
 * resolved reaches none (fail closed).
 *
 * The token API's account list is this Query too (#742), never
 * `UsersAdminQuery`, which skips the membership tie (ADR-0016). Optional
 * arguments narrow it: `?string $brandSlug` (a membership of that brand;
 * a brand the scope does not reach matches nobody),
 * `bool $undeliverableOnly`, `?string $search` (name, address, username).
 *
 * @implements Query<User>
 */
final class AccountsInScopeQuery implements Query
{
    use ScopesAccounts;

    public static function capability(): BackedEnum
    {
        return Permission::ViewUsers;
    }

    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        $scope = app(ConsoleScope::class);

        if ($actor->type === ActorType::System) {
            return $this->narrowed($actor, User::query(), $arguments);
        }

        if (! $scope->isResolved()) {
            return User::query()->whereRaw('false');
        }

        return $this->narrowed($actor, $this->whereAccountInScope(User::query(), $scope), $arguments);
    }

    /**
     * @param  Builder<User>  $users
     * @param  array<int|string, mixed>  $arguments
     * @return Builder<User>
     */
    private function narrowed(Actor $actor, Builder $users, array $arguments): Builder
    {
        $brandSlug = $arguments[0] ?? null;
        $search = $arguments[2] ?? null;

        if (is_string($brandSlug)) {
            $brand = Brand::query()->where('slug', $brandSlug)->first();

            if ($brand === null || ! ($actor->type === ActorType::System || app(ConsoleScope::class)->allows($brand->getKey()))) {
                return $users->whereRaw('false');
            }

            $users->whereIn('id', BrandMembership::withoutBrandScope()->forBrand((string) $brand->getKey())->select('user_id'));
        }

        return $users
            ->when((bool) ($arguments[1] ?? false), fn (Builder $query) => $query->whereNotNull('email_undeliverable_at'))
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
