<?php

declare(strict_types=1);

namespace Konventix\Identity\Concerns;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Konventix\Identity\Models\User;
use Konventix\Platform\Operators\ConsoleScope;

/**
 * Whether an account is one this console may touch (#370), as one SQL
 * constraint (step-5 R54) — the list, the finder Queries and the account
 * Actions' row rule all ask it. An operator user reaches an account tied to
 * one of the operator's brands (membership) or holding a role on one of them
 * or on the operator, and an account with no tie anywhere yet (just
 * registered, nobody's); an account known only to another operator does not
 * exist for them. A brand user reaches an account with a membership or a
 * role on a brand of their scope.
 */
trait ScopesAccounts
{
    /**
     * @param  Builder<User>  $users
     * @return Builder<User>
     */
    private function whereAccountInScope(Builder $users, ConsoleScope $scope): Builder
    {
        $accounts = $users->getModel()->qualifyColumn($users->getModel()->getKeyName());
        $morph = $users->getModel()->getMorphClass();
        $roles = (string) config('permission.table_names.model_has_roles', 'model_has_roles');
        $team = (string) config('permission.column_names.team_foreign_key', 'brand_id');

        $membership = static fn (?array $brandIds) => static function (QueryBuilder $query) use ($brandIds, $accounts): void {
            $query->selectRaw('1')
                ->from('brand_memberships')
                ->whereColumn('brand_memberships.user_id', $accounts)
                ->when($brandIds !== null, fn (QueryBuilder $inner) => $inner->whereIn('brand_memberships.brand_id', $brandIds));
        };

        $role = static fn (?array $teamIds) => static function (QueryBuilder $query) use ($teamIds, $accounts, $morph, $roles, $team): void {
            $query->selectRaw('1')
                ->from($roles)
                ->whereColumn("{$roles}.model_id", $accounts)
                ->where("{$roles}.model_type", $morph)
                ->when($teamIds !== null, fn (QueryBuilder $inner) => $inner->whereIn("{$roles}.{$team}", $teamIds));
        };

        $brandIds = $scope->brandIds();

        if ($scope->allBrandsAllowed()) {
            $own = [...$brandIds, (string) $scope->operatorId()];

            return $users->where(function (Builder $tie) use ($membership, $role, $brandIds, $own): void {
                $tie->whereExists($membership($brandIds))
                    ->orWhereExists($role($own))
                    ->orWhere(fn (Builder $nobodys) => $nobodys->whereNotExists($membership(null))->whereNotExists($role(null)));
            });
        }

        return $users->where(function (Builder $tie) use ($membership, $role, $brandIds): void {
            $tie->whereExists($membership($brandIds))
                ->orWhereExists($role($brandIds));
        });
    }
}
