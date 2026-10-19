<?php

declare(strict_types=1);

namespace Konventix\Identity\Http\Controllers\Admin;

use Illuminate\Http\RedirectResponse;
use Inertia\Inertia;
use Konventix\Identity\Actions\UnlinkConsoleOidcIdentity;
use Konventix\Identity\Models\User;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Operators\ConsoleSelectionClass;
use Konventix\Platform\Operators\SelectionClass;

/**
 * "Verbindung lösen" on the console user page (#534). ADR-0015: the
 * dispatcher checks `identity.manage-console-sso` and the console scope.
 */
#[ConsoleSelectionClass(SelectionClass::BrandBound)]
final class ConsoleOidcIdentityAdminController
{
    public function destroy(User $user, ActionDispatcher $dispatcher): RedirectResponse
    {
        $dispatcher->dispatch(UnlinkConsoleOidcIdentity::class, $user);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Single sign-on connection removed.')]);

        return to_route('admin.users.edit', $user);
    }
}
