<?php

declare(strict_types=1);

namespace Konventix\Identity\Http\Controllers\Api;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Konventix\Identity\Actions\ClearEmailUndeliverable;
use Konventix\Identity\Actions\LockUserAccount;
use Konventix\Identity\Actions\MarkEmailUndeliverable;
use Konventix\Identity\Actions\UnlockUserAccount;
use Konventix\Identity\Actions\UpdateUserAccount;
use Konventix\Identity\Data\AdminUpdateUserData;
use Konventix\Identity\Data\IdentityAccountData;
use Konventix\Identity\Data\IdentityAccountEmailInput;
use Konventix\Identity\Data\IdentityAccountReasonInput;
use Konventix\Identity\Models\User;
use Konventix\Identity\Profile\UndeliverableReason;
use Konventix\Identity\Queries\AccountsInScopeQuery;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Http\Api\Attributes\Endpoint;
use Konventix\Platform\Http\Api\Attributes\Returns;
use Konventix\Platform\Http\Api\ListEnvelope;

/**
 * Accounts through the token API (#742): the console's account list and page
 * (`Admin\UserAdminController`) over the same Actions. Accounts are
 * operator-global (ADR-0016), so there is no `{brand}` segment; what a token
 * reaches is what the console reaches, through `AccountsInScopeQuery` (an
 * account with no tie to the token's operator is a 404, not a 403). Not here,
 * on purpose: merging accounts (it needs a person to name as the one who
 * merged, and moves everything between two accounts, irreversibly).
 */
final class AccountApiController
{
    #[Endpoint(summary: 'List the accounts the token reaches, by name', query: ['brand' => 'string', 'undeliverable' => 'bool', 'search' => 'string', 'limit' => 'int', 'cursor' => 'string'])]
    #[Returns(list: true, data: IdentityAccountData::class)]
    public function index(Request $request, ActionDispatcher $dispatcher): JsonResponse
    {
        $page = $dispatcher->query(
            AccountsInScopeQuery::class,
            $request->filled('brand') ? $request->string('brand')->toString() : null,
            $request->boolean('undeliverable'),
            $request->filled('search') ? $request->string('search')->trim()->toString() : null,
        )
            ->orderBy('name')
            ->orderBy('id')
            ->cursorPaginate(max(1, min((int) $request->query('limit', 50), 200)));

        return ListEnvelope::from($page, fn (User $user): array => IdentityAccountData::ofModel($user)->toArray());
    }

    #[Endpoint(summary: 'Show one account', errors: ['not_found'])]
    #[Returns(data: IdentityAccountData::class)]
    public function show(string $user, ActionDispatcher $dispatcher): JsonResponse
    {
        return $this->answer($this->account($dispatcher, $user));
    }

    #[Endpoint(summary: 'Lock an account: it can no longer sign in', errors: ['validation_failed', 'not_found'], request: IdentityAccountReasonInput::class)]
    #[Returns(data: IdentityAccountData::class)]
    public function lock(string $user, ActionDispatcher $dispatcher): JsonResponse
    {
        $account = $this->account($dispatcher, $user);
        $input = IdentityAccountReasonInput::validateAndCreate(request()->all());

        return $this->answer($dispatcher->dispatch(LockUserAccount::class, $account, $input->reason));
    }

    #[Endpoint(summary: 'Unlock a locked account', errors: ['not_found'])]
    #[Returns(data: IdentityAccountData::class)]
    public function unlock(string $user, ActionDispatcher $dispatcher): JsonResponse
    {
        return $this->answer($dispatcher->dispatch(UnlockUserAccount::class, $this->account($dispatcher, $user)));
    }

    #[Endpoint(summary: 'Mark an account\'s address as no longer receiving mail', errors: ['validation_failed', 'not_found'], request: IdentityAccountReasonInput::class)]
    #[Returns(data: IdentityAccountData::class)]
    public function markUndeliverable(string $user, ActionDispatcher $dispatcher): JsonResponse
    {
        $account = $this->account($dispatcher, $user);
        $input = IdentityAccountReasonInput::validateAndCreate(request()->all());

        $dispatcher->dispatch(MarkEmailUndeliverable::class, $account, UndeliverableReason::Operator->value, $input->reason);

        return $this->answer($account);
    }

    #[Endpoint(summary: 'Lift the undeliverable mark of an account\'s address', errors: ['not_found'])]
    #[Returns(data: IdentityAccountData::class)]
    public function clearUndeliverable(string $user, ActionDispatcher $dispatcher): JsonResponse
    {
        $account = $this->account($dispatcher, $user);

        $dispatcher->dispatch(ClearEmailUndeliverable::class, $account);

        return $this->answer($account);
    }

    #[Endpoint(summary: 'Change an account\'s sign-in address, optionally marking it verified', errors: ['validation_failed', 'not_found'], request: IdentityAccountEmailInput::class)]
    #[Returns(data: IdentityAccountData::class)]
    public function changeEmail(string $user, ActionDispatcher $dispatcher): JsonResponse
    {
        $account = $this->account($dispatcher, $user);
        $input = IdentityAccountEmailInput::validateAndCreate(request()->all());

        // The console's account form sends the whole profile; only the address
        // changes here, so the rest is handed back as it is.
        $changed = $dispatcher->dispatch(UpdateUserAccount::class, $account, new AdminUpdateUserData(
            name: $account->name,
            email: $input->email,
            locale: $account->locale,
            timezone: $account->timezone,
            markVerified: $input->markVerified,
        ));

        return $this->answer($changed);
    }

    private function answer(User $account): JsonResponse
    {
        return response()->json(['data' => IdentityAccountData::ofModel($account->refresh())->toArray()]);
    }

    /** The account, re-found through the token's reach: out of it, it does not exist (404). */
    private function account(ActionDispatcher $dispatcher, string $id): User
    {
        return $dispatcher->query(AccountsInScopeQuery::class)->whereKey($id)->firstOrFail();
    }
}
