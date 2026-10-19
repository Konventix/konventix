<?php

declare(strict_types=1);

namespace Konventix\Identity\Queries;

use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Konventix\Identity\Concerns\ScopesAccounts;
use Konventix\Identity\Enums\Permission;
use Konventix\Identity\Models\User;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\ActorType;
use Konventix\Platform\Authorization\Query;
use Konventix\Platform\Operators\ConsoleScope;

/**
 * The finder of the account page and every console write on an account
 * (step-5 R54): an account out of the console's reach does not exist (404).
 * A system actor or an unresolved scope reaches every account.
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

        if ($actor->type === ActorType::System || ! $scope->isResolved()) {
            return User::query();
        }

        return $this->whereAccountInScope(User::query(), $scope);
    }
}
