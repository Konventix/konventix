<?php

declare(strict_types=1);

namespace Konventix\Platform\Permissions;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Konventix\Platform\Models\Role;

/**
 * Who, on one brand, holds a role named by a brand-independent role key — a
 * pure query builder over spatie/laravel-permission's own tables, in the
 * style of {@see PermissionHolders} (no Eloquent `Role` queries, no import of
 * Identity's `User`, ADR-0004).
 *
 * A role key is `default:<default_key>` for a default role and `name:<name>`
 * for a hand-made one (a role without a `default_key`; a default role that
 * happens to carry the same name is a different target). Roles are scoped to
 * one brand, so the same role on two brands is two rows; the key makes them
 * one target ("Support" on two brands is one target, #495).
 *
 * Operator-scope roles (teamed on the operator id) are simply never asked
 * for: callers pass brand ids only. API tokens that carry a role are left
 * out, as in `PermissionHolders`: only the configured user model counts.
 */
final class RoleHolders
{
    public static function keyOf(string $name, ?string $defaultKey): string
    {
        return $defaultKey !== null ? 'default:'.$defaultKey : 'name:'.$name;
    }

    /**
     * Labels and `brandIds` follow the order of the `$brandIds` argument (then
     * the role name), so callers pass a stable order to keep labels from
     * flipping between loads.
     *
     * @param  list<string>  $brandIds
     * @return list<array{key: string, label: string, brandIds: list<string>}>
     */
    public function rolesForBrands(array $brandIds): array
    {
        if ($brandIds === []) {
            return [];
        }

        $teamKey = $this->teamKey();
        $byKey = [];
        $position = array_flip($brandIds);
        $rows = DB::table($this->table('roles'))
            ->whereIn($teamKey, $brandIds)
            ->get(['name', 'default_key', 'customized_at', $teamKey])
            ->sortBy([
                fn (object $a, object $b): int => $position[$a->{$teamKey}] <=> $position[$b->{$teamKey}],
                ['name', 'asc'],
            ]);

        foreach ($rows as $row) {
            $key = self::keyOf((string) $row->name, $row->default_key);
            $byKey[$key]['labels'][] = Role::displayNameOf((string) $row->name, $row->default_key, $row->customized_at);
            $byKey[$key]['brandIds'][] = (string) $row->{$teamKey};
        }

        $roles = [];

        foreach ($byKey as $key => $entry) {
            $roles[] = [
                'key' => (string) $key,
                'label' => implode(' / ', array_values(array_unique($entry['labels']))),
                'brandIds' => array_values(array_unique($entry['brandIds'])),
            ];
        }

        usort($roles, fn (array $a, array $b): int => strnatcasecmp($a['label'], $b['label']));

        return $roles;
    }

    /**
     * @return list<string>
     */
    public function userIdsWithRoleKey(string $brandId, string $key): array
    {
        $roles = $this->table('roles');
        $pivot = $this->table('model_has_roles');
        $query = DB::table($pivot)
            ->join($roles, "{$roles}.id", '=', "{$pivot}.role_id")
            ->where("{$roles}.{$this->teamKey()}", $brandId)
            ->where("{$pivot}.model_type", (string) config('auth.providers.users.model'));

        if (! $this->constrainToKey($query, $roles, $key)) {
            return [];
        }

        return array_values($query->distinct()
            ->pluck("{$pivot}.".(config('permission.column_names.model_morph_key') ?? 'model_id'))
            ->map(fn (mixed $id): string => (string) $id)
            ->all());
    }

    /**
     * The holders of several role keys on several brands in one query: per
     * key, everyone who holds a role of that key on any of the brands. Every
     * requested key is present in the answer; a malformed key or one nobody
     * holds answers an empty list.
     *
     * @param  list<string>  $brandIds
     * @param  list<string>  $keys
     * @return array<string, list<string>>
     */
    public function userIdsWithRoleKeys(array $brandIds, array $keys): array
    {
        $result = array_fill_keys($keys, []);
        $valid = array_values(array_filter(array_unique($keys), fn (string $key): bool => $this->parseKey($key) !== null));

        if ($brandIds === [] || $valid === []) {
            return $result;
        }

        $roles = $this->table('roles');
        $pivot = $this->table('model_has_roles');
        $morphKey = (config('permission.column_names.model_morph_key') ?? 'model_id');
        $rows = DB::table($pivot)
            ->join($roles, "{$roles}.id", '=', "{$pivot}.role_id")
            ->whereIn("{$roles}.{$this->teamKey()}", $brandIds)
            ->where("{$pivot}.model_type", (string) config('auth.providers.users.model'))
            ->where(function (Builder $query) use ($valid, $roles): void {
                foreach ($valid as $key) {
                    $query->orWhere(function (Builder $one) use ($key, $roles): void {
                        $this->constrainToKey($one, $roles, $key);
                    });
                }
            })
            ->distinct()
            ->get(["{$roles}.name", "{$roles}.default_key", "{$pivot}.{$morphKey} as holder_id"]);

        foreach ($rows as $row) {
            $key = self::keyOf((string) $row->name, $row->default_key);

            if (array_key_exists($key, $result)) {
                $result[$key][] = (string) $row->holder_id;
            }
        }

        return array_map(fn (array $ids): array => array_values(array_unique($ids)), $result);
    }

    /**
     * @param  list<string>  $brandIds
     * @return list<string>
     */
    public function brandIdsWhereRoleGrants(string $key, array $brandIds, string $permission): array
    {
        if ($brandIds === []) {
            return [];
        }

        $roles = $this->table('roles');
        $grants = $this->table('role_has_permissions');
        $permissions = $this->table('permissions');
        $teamKey = $this->teamKey();
        $query = DB::table($roles)
            ->join($grants, "{$grants}.role_id", '=', "{$roles}.id")
            ->join($permissions, "{$permissions}.id", '=', "{$grants}.permission_id")
            ->whereIn("{$roles}.{$teamKey}", $brandIds)
            ->where("{$permissions}.name", $permission);

        if (! $this->constrainToKey($query, $roles, $key)) {
            return [];
        }

        return array_values($query->distinct()->pluck("{$roles}.{$teamKey}")->map(fn (mixed $id): string => (string) $id)->all());
    }

    private function constrainToKey(Builder $query, string $roles, string $key): bool
    {
        $parsed = $this->parseKey($key);

        if ($parsed === null) {
            return false;
        }

        [$kind, $value] = $parsed;

        if ($kind === 'default') {
            $query->where("{$roles}.default_key", $value);
        } else {
            $query->whereNull("{$roles}.default_key")->where("{$roles}.name", $value);
        }

        return true;
    }

    /**
     * @return array{0: string, 1: string}|null
     */
    private function parseKey(string $key): ?array
    {
        [$kind, $value] = array_pad(explode(':', $key, 2), 2, '');

        if ($value === '' || ! in_array($kind, ['default', 'name'], true)) {
            return null;
        }

        return [$kind, $value];
    }

    private function table(string $name): string
    {
        return (string) config("permission.table_names.{$name}");
    }

    private function teamKey(): string
    {
        return (string) (config('permission.column_names.team_foreign_key') ?? 'brand_id');
    }
}
