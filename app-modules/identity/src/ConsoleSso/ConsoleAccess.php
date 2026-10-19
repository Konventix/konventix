<?php

declare(strict_types=1);

namespace Konventix\Identity\ConsoleSso;

use Illuminate\Support\Facades\DB;
use Konventix\Identity\Models\User;
use Konventix\Platform\Models\Operator;
use Konventix\Platform\Operators\ConsoleScope;

/**
 * Whether an account can enter the console right now (#534, spec §4.7) —
 * the question `ResolveConsoleScope` + `can:platform.access-admin` answer on
 * every console request, asked once after the role sync so a person whose
 * roles open nothing is signed out at once instead of meeting a 403.
 *
 * A fresh `ConsoleScope` instance, not the request's scoped one: the
 * request's scope belongs to the page being served.
 */
final class ConsoleAccess
{
    public function reachable(Operator $operator, User $user): bool
    {
        $scope = new ConsoleScope;
        $scope->resolve($operator, $user);

        if ($scope->kind() === ConsoleScope::KIND_BRAND) {
            return $scope->enterableBrandIds() !== [];
        }

        if ($scope->kind() !== ConsoleScope::KIND_OPERATOR) {
            return false;
        }

        // An operator user enters under the operator team (ADR-0029): one of
        // the roles held there must grant `platform.access-admin`.
        $tables = config('permission.table_names');
        $teamKey = (string) config('permission.column_names.team_foreign_key');

        return DB::table((string) $tables['model_has_roles'].' as mhr')
            ->join((string) $tables['role_has_permissions'].' as rhp', 'rhp.role_id', '=', 'mhr.role_id')
            ->join((string) $tables['permissions'].' as p', 'p.id', '=', 'rhp.permission_id')
            ->where('mhr.model_type', $user->getMorphClass())
            ->where('mhr.model_id', $user->getKey())
            ->where("mhr.{$teamKey}", $operator->getKey())
            ->where('p.name', 'platform.access-admin')
            ->exists();
    }
}
