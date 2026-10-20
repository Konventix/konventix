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
 * The merge card's type-ahead (#486): of the directory's hits (argument
 * `list<string> $ids`), only accounts in the searcher's reach (#370, step-5
 * R54).
 *
 * @implements Query<User>
 */
final class MergeCandidatesQuery implements Query
{
    use ScopesAccounts;

    public static function capability(): BackedEnum
    {
        return Permission::ManageUsers;
    }

    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        /** @var list<string> $ids */
        $ids = $arguments[0] ?? [];
        $scope = app(ConsoleScope::class);
        $users = User::query()->whereIn('id', $ids);

        if ($actor->type === ActorType::System) {
            return $users;
        }

        if (! $scope->isResolved()) {
            return $users->whereRaw('false');
        }

        return $this->whereAccountInScope($users, $scope);
    }
}
