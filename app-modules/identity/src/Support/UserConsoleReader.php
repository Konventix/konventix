<?php

declare(strict_types=1);

namespace Konventix\Identity\Support;

use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Konventix\Identity\Models\BrandMembership;
use Konventix\Identity\Models\User;
use Konventix\Platform\Models\Role;
use Konventix\Platform\Operators\ConsoleScope;

/**
 * The account page's side reads (step-5 R12): it is handed an account the
 * console's finder Query already proved reachable, and reads the rest of the
 * page off it — memberships (narrowed for a brand user by the hatch), roles
 * off the pivot across brands (the spatie relation is one team at a time),
 * the merge facts (#81), and the list's membership counts.
 */
final class UserConsoleReader
{
    /** @return Collection<int, BrandMembership> */
    public function memberships(User $user): Collection
    {
        return BrandMembership::withoutBrandScope()->where('user_id', $user->getKey())->get();
    }

    /**
     * Role names across all brands — to an operator user; a brand user sees
     * the roles on their scope's brands only.
     *
     * @return list<array{id: string, name: string, brandId: string}>
     */
    public function roles(User $user, ConsoleScope $scope): array
    {
        return array_values(DB::table('model_has_roles')
            ->join('roles', 'roles.id', '=', 'model_has_roles.role_id')
            ->where('model_has_roles.model_id', $user->getKey())
            ->where('model_has_roles.model_type', $user->getMorphClass())
            ->when(! $scope->allBrandsAllowed(), fn ($query) => $query->whereIn('model_has_roles.brand_id', $scope->brandIds()))
            ->get(['roles.id', 'roles.name', 'roles.brand_id', 'roles.default_key', 'roles.customized_at'])
            ->map(fn (object $role): array => [
                'id' => (string) $role->id,
                'name' => Role::displayNameOf($role->name, $role->default_key, $role->customized_at),
                'brandId' => (string) $role->brand_id,
            ])
            ->all());
    }

    public function mergedInto(User $user): ?User
    {
        return $user->merged_into_user_id === null
            ? null
            : User::query()->find($user->merged_into_user_id, ['id', 'email']);
    }

    /** @return Collection<int, User> */
    public function mergedAccounts(User $user): Collection
    {
        return User::query()
            ->where('merged_into_user_id', $user->getKey())
            ->orderByDesc('updated_at')
            ->get(['id', 'email', 'updated_at']);
    }

    /**
     * @param  array<int, string>  $userIds
     * @return array<string, int>
     */
    public function membershipCounts(array $userIds): array
    {
        return BrandMembership::withoutBrandScope()
            ->whereIn('user_id', $userIds)
            ->selectRaw('user_id, count(*) as brand_count')
            ->groupBy('user_id')
            ->pluck('brand_count', 'user_id')
            ->map(fn (mixed $count): int => (int) $count)
            ->all();
    }
}
