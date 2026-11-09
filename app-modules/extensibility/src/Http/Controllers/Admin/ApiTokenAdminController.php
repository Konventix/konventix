<?php

declare(strict_types=1);

namespace Konventix\Extensibility\Http\Controllers\Admin;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use InvalidArgumentException;
use Konventix\Extensibility\Actions\ChangeApiTokenRoles;
use Konventix\Extensibility\Actions\IssueApiToken;
use Konventix\Extensibility\Actions\ResolveApiTokenMoneyMovement;
use Konventix\Extensibility\Actions\RevokeApiToken;
use Konventix\Extensibility\Actions\SetApiTokenMoneyLimit;
use Konventix\Extensibility\Data\ApiTokenRoleOptionData;
use Konventix\Extensibility\Data\ApiTokenRowData;
use Konventix\Extensibility\Data\IssueApiTokenData;
use Konventix\Extensibility\Models\ApiToken;
use Konventix\Extensibility\Money\ApiTokenMoneyLimit;
use Konventix\Extensibility\Queries\ApiTokensQuery;
use Konventix\Extensibility\Queries\AssignableTokenRolesQuery;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Money\Cents;
use Konventix\Platform\Operators\ConsoleScope;
use Konventix\Platform\Operators\ConsoleSelectionClass;
use Konventix\Platform\Operators\SelectionClass;

#[ConsoleSelectionClass(SelectionClass::OperatorLevel)]
final class ApiTokenAdminController
{
    public function index(Request $request, ConsoleScope $scope, ActionDispatcher $dispatcher): Response
    {
        $operatorId = (string) $scope->operatorId();

        // The first Query is the capability check: without
        // `extensibility.manage-api-tokens` it answers 403 before anything
        // is read.
        $tokens = $dispatcher->query(ApiTokensQuery::class, $operatorId)->latest()->get();
        $roles = $dispatcher->query(AssignableTokenRolesQuery::class, $operatorId)->orderBy('name')->get(['id', 'name', 'default_key', 'customized_at']);

        // The secret is pulled into this render; an encrypted history entry
        // keeps back-navigation from replaying it out of the browser cache.
        Inertia::encryptHistory();

        $used = ApiTokenMoneyLimit::usedInWindow(array_map(strval(...), $tokens->modelKeys()));

        return Inertia::render('admin/api-tokens/Index', [
            'tokens' => ApiTokenRowData::ofTokens($tokens, $used),
            'roles' => ApiTokenRoleOptionData::ofModels($roles),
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

    /** #743: only a person reaches this; the Action refuses a token as actor. */
    public function moneyLimit(Request $request, ApiToken $token, ConsoleScope $scope, ActionDispatcher $dispatcher): RedirectResponse
    {
        $this->ownedBy($token, $scope);

        $amount = (string) $request->validate([
            'moneyLimit' => ['required', 'string', 'regex:'.Cents::AMOUNT_PATTERN],
        ])['moneyLimit'];

        $dispatcher->dispatch(SetApiTokenMoneyLimit::class, $token, Cents::parse($amount));

        return back();
    }

    /**
     * #749: a person settles an unclear movement after looking at the provider's dashboard.
     * An unknown or already settled movement is a 404; the Action refuses a token as actor.
     */
    public function resolveMovement(Request $request, ApiToken $token, string $movement, ConsoleScope $scope, ActionDispatcher $dispatcher): RedirectResponse
    {
        $this->ownedBy($token, $scope);

        $outcome = (string) $request->validate([
            'outcome' => ['required', 'string', 'in:'.ResolveApiTokenMoneyMovement::PAID.','.ResolveApiTokenMoneyMovement::NOT_PAID],
        ])['outcome'];

        try {
            $dispatcher->dispatch(ResolveApiTokenMoneyMovement::class, $token, $movement, $outcome);
        } catch (InvalidArgumentException) {
            abort(404);
        }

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
