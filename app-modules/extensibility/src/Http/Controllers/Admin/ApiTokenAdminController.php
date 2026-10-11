<?php

declare(strict_types=1);

namespace Konventix\Extensibility\Http\Controllers\Admin;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;
use Konventix\Extensibility\Actions\ChangeApiTokenRoles;
use Konventix\Extensibility\Actions\IssueApiToken;
use Konventix\Extensibility\Actions\RevokeApiToken;
use Konventix\Extensibility\Data\ApiTokenRowData;
use Konventix\Extensibility\Data\IssueApiTokenData;
use Konventix\Extensibility\Enums\Permission;
use Konventix\Extensibility\Models\ApiToken;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Models\Role;
use Konventix\Platform\Operators\ConsoleScope;
use Konventix\Platform\Operators\ConsoleSelectionClass;
use Konventix\Platform\Operators\SelectionClass;

#[ConsoleSelectionClass(SelectionClass::OperatorLevel)]
final class ApiTokenAdminController
{
    public function index(Request $request, ConsoleScope $scope): Response
    {
        // A read: the console keeps Gate::authorize for reads until ADR-0015's
        // Query objects reach this module; the writes below dispatch.
        Gate::authorize(Permission::ManageApiTokens->value);

        $operatorId = (string) $scope->operatorId();
        $user = $request->user();
        $heldRoleIds = DB::table('model_has_roles')
            ->where('model_type', $user->getMorphClass())
            ->where('model_id', $user->getAuthIdentifier())
            ->where('brand_id', $operatorId)
            ->pluck('role_id');

        // The secret is pulled into this render; an encrypted history entry
        // keeps back-navigation from replaying it out of the browser cache.
        Inertia::encryptHistory();

        return Inertia::render('admin/api-tokens/Index', [
            'tokens' => ApiToken::query()->where('operator_id', $operatorId)->latest()->get()
                ->map(fn (ApiToken $token): ApiTokenRowData => ApiTokenRowData::ofModel($token))
                ->all(),
            'roles' => Role::query()->where('brand_id', $operatorId)->whereKey($heldRoleIds)->orderBy('name')->get(['id', 'name', 'default_key', 'customized_at'])
                ->map(fn (Role $role): array => ['id' => (string) $role->getKey(), 'name' => $role->displayName()])
                ->all(),
            'issuedSecret' => $request->session()->pull('issuedSecret'),
            'defaultExpiresAt' => now()->addDays(30)->toDateString(),
        ]);
    }

    public function store(Request $request, ConsoleScope $scope, ActionDispatcher $dispatcher): RedirectResponse
    {
        // Through validation, so the Data's rules (the expiry must lie in the
        // future) run; a failure redirects back with the errors.
        $data = IssueApiTokenData::validateAndCreate($request->all());

        $issued = $dispatcher->dispatch(IssueApiToken::class, (string) $scope->operatorId(), $data);

        // Put into the session once and pulled on the next render: the
        // secret is never shown again (spec §2.3).
        $request->session()->put('issuedSecret', $issued->secret);

        return redirect()->route('admin.api-tokens.index');
    }

    public function roles(Request $request, ApiToken $token, ConsoleScope $scope, ActionDispatcher $dispatcher): RedirectResponse
    {
        $this->ownedBy($token, $scope);

        $roleIds = $request->validate(['roleIds' => ['array'], 'roleIds.*' => ['string']])['roleIds'] ?? [];

        $dispatcher->dispatch(ChangeApiTokenRoles::class, $token, array_values($roleIds));

        return back();
    }

    public function revoke(ApiToken $token, ConsoleScope $scope, ActionDispatcher $dispatcher): RedirectResponse
    {
        $this->ownedBy($token, $scope);

        $dispatcher->dispatch(RevokeApiToken::class, $token);

        return back();
    }

    private function ownedBy(ApiToken $token, ConsoleScope $scope): void
    {
        abort_unless($token->operator_id === (string) $scope->operatorId(), 404);
    }
}
