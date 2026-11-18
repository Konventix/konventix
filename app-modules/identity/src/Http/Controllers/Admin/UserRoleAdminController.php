<?php

declare(strict_types=1);

namespace Konventix\Identity\Http\Controllers\Admin;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Konventix\Identity\Models\User;
use Konventix\Identity\Queries\AccountsInScopeQuery;
use Konventix\Platform\Actions\AssignRoleToUser;
use Konventix\Platform\Actions\RevokeRoleFromUser;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Models\Role;
use Konventix\Platform\Operators\ConsoleSelectionClass;
use Konventix\Platform\Operators\SelectionClass;
use Konventix\Platform\Queries\RolesQuery;

/**
 * Give a role to, or take one from, a person on the account page (#800),
 * through Platform's own Actions and finder so every rule of Konsole › Rollen
 * applies unchanged: the capability `platform.manage-roles`, the team in the
 * viewer's reach (a role out of it does not exist, 404), a role only by someone
 * who holds everything it grants (#734), and the last holder of the operator's
 * admin role stays (R2). Audited by the Actions (`platform.role-assigned`,
 * `platform.role-revoked`). The account is found through the console's reach
 * like every other operation on this page.
 */
#[ConsoleSelectionClass(SelectionClass::BrandBound)]
final class UserRoleAdminController
{
    public function assign(User $user, Request $request, ActionDispatcher $dispatcher): RedirectResponse
    {
        $account = $this->account($dispatcher, $user);
        $dispatcher->query(RolesQuery::class);

        $validated = $request->validate(['role_id' => ['required', 'ulid', 'exists:roles,id']]);

        $dispatcher->dispatch(AssignRoleToUser::class, $this->role($dispatcher, $validated['role_id']), (string) $account->getKey());

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Role assigned.')]);

        return to_route('admin.users.edit', $user);
    }

    public function revoke(User $user, string $role, ActionDispatcher $dispatcher): RedirectResponse
    {
        $account = $this->account($dispatcher, $user);

        $dispatcher->dispatch(RevokeRoleFromUser::class, $this->role($dispatcher, $role), (string) $account->getKey());

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Role revoked.')]);

        return to_route('admin.users.edit', $user);
    }

    /** A role of a team in reach, else 404 (step-5 R50). */
    private function role(ActionDispatcher $dispatcher, string $roleId): Role
    {
        return $dispatcher->query(RolesQuery::class)->whereKey($roleId)->firstOrFail();
    }

    private function account(ActionDispatcher $dispatcher, User $user): User
    {
        return $dispatcher->query(AccountsInScopeQuery::class)->whereKey($user->getKey())->firstOrFail();
    }
}
