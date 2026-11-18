<?php

declare(strict_types=1);

namespace Konventix\Identity\Http\Controllers\Admin;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Konventix\Identity\Actions\ClearEmailUndeliverable;
use Konventix\Identity\Actions\LockUserAccount;
use Konventix\Identity\Actions\MarkEmailUndeliverable;
use Konventix\Identity\Actions\MergeUserAccounts;
use Konventix\Identity\Actions\PreviewAccountMerge;
use Konventix\Identity\Actions\UnlinkConsoleOidcIdentity;
use Konventix\Identity\Actions\UnlockUserAccount;
use Konventix\Identity\Actions\UpdateUserAccount;
use Konventix\Identity\ConsoleSso\OidcIdentity;
use Konventix\Identity\Data\AccountMergeReportData;
use Konventix\Identity\Data\AdminUpdateUserData;
use Konventix\Identity\Data\ConsoleOidcIdentityData;
use Konventix\Identity\Data\MergeUserAccountData;
use Konventix\Identity\Data\UserAccountAbilitiesData;
use Konventix\Identity\Data\UserEditData;
use Konventix\Identity\Data\UserMembershipLineData;
use Konventix\Identity\Data\UserMergedAccountData;
use Konventix\Identity\Data\UserRoleLineData;
use Konventix\Identity\Data\UserRowData;
use Konventix\Identity\Models\User;
use Konventix\Identity\Profile\UndeliverableReason;
use Konventix\Identity\Queries\AccountsInScopeQuery;
use Konventix\Identity\Queries\MergeCandidatesQuery;
use Konventix\Identity\Queries\UsersAdminQuery;
use Konventix\Identity\Support\UserAccountDetailReader;
use Konventix\Identity\Support\UserConsoleReader;
use Konventix\Identity\Support\UserRoleOptions;
use Konventix\Platform\Actions\AssignRoleToUser;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Http\Concerns\HasDataTableQuery;
use Konventix\Platform\Operators\ConsoleScope;
use Konventix\Platform\Operators\ConsoleSelection;
use Konventix\Platform\Operators\ConsoleSelectionClass;
use Konventix\Platform\Operators\SelectionClass;
use Konventix\Platform\Users\UserDirectory;

/**
 * Operator console: user administration (ADR-0029). Accounts are
 * operator-global (ADR-0016), so the list legitimately spans brands; every
 * read goes through a Query, every write through the dispatcher (step-5).
 */
#[ConsoleSelectionClass(SelectionClass::BrandBound)]
class UserAdminController
{
    use HasDataTableQuery;

    private const SEARCH_MIN_CHARACTERS = 2;

    private const SEARCH_LIMIT = 10;

    /**
     * Type-ahead behind the merge card's "other account" field (#486): the
     * same gate as the merge, and only accounts in the searcher's reach.
     * It matches e-mail too, so a closed account is still findable.
     */
    public function search(Request $request, ConsoleScope $scope, UserDirectory $directory, ActionDispatcher $dispatcher): JsonResponse
    {
        // The capability first, as the gate was: a 403 before validation and
        // before the short-term shortcut. Built, never run.
        $dispatcher->query(MergeCandidatesQuery::class, []);

        // `?q[]=x` is a validation error, not a 500.
        $request->validate(['q' => ['nullable', 'string', 'max:100']]);

        $term = trim($request->string('q')->toString());

        if (mb_strlen($term) < self::SEARCH_MIN_CHARACTERS) {
            return response()->json(['users' => []]);
        }

        $hits = $directory->search(
            mb_substr($term, 0, 100),
            $scope->allBrandsAllowed() ? null : $scope->brandIds(),
            self::SEARCH_LIMIT,
        );

        // For an operator user the directory's reach is "everyone", but an
        // account known only to another operator's brands does not exist for
        // them (#370): the hits pass the same tie test as the merge they feed.
        $inScope = $dispatcher->query(MergeCandidatesQuery::class, array_column($hits, 'id'))
            ->pluck('id')
            // map-ok: ids for an in_array test below, not a response
            ->map(fn (mixed $id): string => (string) $id)
            ->all();

        return response()->json(['users' => array_values(array_filter(
            $hits,
            fn (array $hit): bool => in_array($hit['id'], $inScope, true),
        ))]);
    }

    public function index(Request $request, ConsoleSelection $selection, ActionDispatcher $dispatcher, UserConsoleReader $reader): Response
    {
        $perPage = $this->resolvePerPage($request);
        $sort = $this->resolveSort($request, allowedSorts: ['name', 'username', 'email', 'created_at'], default: 'name');

        // Accounts are operator-global (ADR-0016), so the console's pick
        // narrows this list through brand membership rather than through the
        // account itself. A default, cleared per list with `brand=all`.
        $brand = $this->resolveSelectionFilter($request, 'brand', $selection->brandId());

        // #529: accounts whose address no longer receives mail.
        $filters = $this->resolveFilters($request, ['undeliverable' => ['1']]);

        $users = $dispatcher->query(
            UsersAdminQuery::class,
            $brand,
            $filters['undeliverable'] === '1',
            $request->filled('search') ? $request->string('search')->trim()->toString() : null,
        )
            ->orderBy($sort['column'], $sort['direction'])
            ->paginate($perPage)
            ->withQueryString();

        $membershipCounts = $reader->membershipCounts(
            // map-ok: ids handed to the reader's count query, not a response
            $users->getCollection()->pluck('id')->map(fn (mixed $id): string => (string) $id)->all(),
        );

        return Inertia::render('admin/users/Index', [
            'users' => $users->through(fn (User $user): array => UserRowData::ofUser($user, $membershipCounts[(string) $user->getKey()] ?? 0)->toArray()),
            'brands' => $this->brandOptions(),
            'filters' => $this->currentFilters($request, $sort, $perPage, ['brand' => $brand, 'undeliverable' => $filters['undeliverable']]),
        ]);
    }

    public function edit(User $user, ConsoleScope $scope, Request $request, ActionDispatcher $dispatcher, UserConsoleReader $reader, UserAccountDetailReader $details, UserRoleOptions $roleOptions): Response
    {
        $account = $this->account($dispatcher, $user);

        $brandNames = $scope->brandNames();
        $mergedInto = $reader->mergedInto($account);
        $actor = Actor::fromPrincipal($request->user());

        // #800: the operator's own team names its roles too ("Operator"), not a bare ULID.
        $teamNames = $scope->isOperatorUser() ? [...$brandNames, (string) $scope->operatorId() => __('Operator')] : $brandNames;
        $roles = $reader->roles($account, $scope);

        return Inertia::render('admin/users/Edit', [
            'user' => UserEditData::ofUser($account, $mergedInto),
            // #800: everything the person set, how they sign in, what is linked and what they did.
            'details' => $details->read($account, $actor, $scope),
            'abilities' => UserAccountAbilitiesData::of($dispatcher, $account),
            'mergedAccounts' => UserMergedAccountData::ofModels($reader->mergedAccounts($account)),
            'memberships' => UserMembershipLineData::ofMemberships($reader->memberships($account), $brandNames),
            'roles' => UserRoleLineData::ofRoles($roles, $teamNames),
            // #800: what the viewer may give this person, and whether they may take a role away at all.
            'roleOptions' => $roleOptions->for($dispatcher, $actor, array_column($roles, 'id'), $teamNames),
            'canManageRoles' => $actor->can(AssignRoleToUser::capability()),
            // #285: the preview the operator asked for, and after a merge
            // what moved — one request each, read from the session flash.
            'canMerge' => $actor->can(MergeUserAccounts::capability()),
            'canManage' => $dispatcher->can(UpdateUserAccount::class, $account),
            // #534: the console's single sign-on identity, read-only, and
            // whether this operator may remove it (operator-only capability).
            'consoleOidc' => ConsoleOidcIdentityData::ofIdentity(
                $account->socialIdentities()->where('provider', OidcIdentity::PROVIDER)->first(),
            ),
            'canManageConsoleSso' => $actor->can(UnlinkConsoleOidcIdentity::capability()),
            'mergePreview' => $request->session()->get('accountMergePreview'),
            'mergeResult' => $request->session()->get('accountMergeResult'),
        ]);
    }

    public function update(User $user, AdminUpdateUserData $data, ActionDispatcher $dispatcher): RedirectResponse
    {
        $account = $this->account($dispatcher, $user);

        $dispatcher->dispatch(UpdateUserAccount::class, $account, $data);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Account saved.')]);

        return to_route('admin.users.edit', $account);
    }

    public function lock(User $user, Request $request, ActionDispatcher $dispatcher): RedirectResponse
    {
        $account = $this->account($dispatcher, $user);

        $data = $request->validate([
            'reason' => ['required', 'string', 'max:255'],
        ]);

        $dispatcher->dispatch(LockUserAccount::class, $account, $data['reason']);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Account locked.')]);

        return to_route('admin.users.edit', $account);
    }

    public function unlock(User $user, ActionDispatcher $dispatcher): RedirectResponse
    {
        $account = $this->account($dispatcher, $user);

        $dispatcher->dispatch(UnlockUserAccount::class, $account);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Account unlocked.')]);

        return to_route('admin.users.edit', $account);
    }

    /**
     * #529: mark the account's address as no longer receiving mail. The
     * operator's reason is required and travels as the note of the mark (code
     * `operator`, so a lifted bounce suppression never clears it); the audit
     * row comes from `MarkEmailUndeliverable`'s event.
     */
    public function markUndeliverable(User $user, Request $request, ActionDispatcher $dispatcher): RedirectResponse
    {
        $account = $this->account($dispatcher, $user);

        $data = $request->validate([
            'reason' => ['required', 'string', 'max:255'],
        ]);

        $dispatcher->dispatch(MarkEmailUndeliverable::class, $account, UndeliverableReason::Operator->value, $data['reason']);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Address marked as undeliverable.')]);

        return to_route('admin.users.edit', $account);
    }

    public function clearUndeliverable(User $user, ActionDispatcher $dispatcher): RedirectResponse
    {
        $account = $this->account($dispatcher, $user);

        $dispatcher->dispatch(ClearEmailUndeliverable::class, $account);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Mark cleared.')]);

        return to_route('admin.users.edit', $account);
    }

    /**
     * #285: what merging `$data->email` into `$user` would move and where it
     * would collide - the same transaction, rolled back. `ManageUsers`, like
     * the merge itself: a preview reads across every module's rows.
     */
    public function previewMerge(User $user, MergeUserAccountData $data, Request $request, ActionDispatcher $dispatcher): RedirectResponse
    {
        $account = $this->account($dispatcher, $user);

        /** @var User $operator */
        $operator = $request->user();

        $report = $dispatcher->dispatch(PreviewAccountMerge::class, $account, $data->email, $operator);

        $request->session()->flash('accountMergePreview', AccountMergeReportData::ofReport($data->email, $report)->toArray());

        return to_route('admin.users.edit', $account);
    }

    /**
     * #81: `$user` is the account that survives - see `MergeUserAccounts`'s
     * docblock for why the direction is "whichever account this page is
     * open on" rather than something this method infers.
     */
    public function merge(User $user, MergeUserAccountData $data, Request $request, ActionDispatcher $dispatcher): RedirectResponse
    {
        $account = $this->account($dispatcher, $user);

        /** @var User $operator */
        $operator = $request->user();

        $report = $dispatcher->dispatch(MergeUserAccounts::class, $account, $data->email, $operator);

        $request->session()->flash('accountMergeResult', AccountMergeReportData::ofReport($data->email, $report)->toArray());
        Inertia::flash('toast', ['type' => 'success', 'message' => __('Accounts merged.')]);

        return to_route('admin.users.edit', $account);
    }

    /**
     * The route-bound account, re-found through the console's reach (#370,
     * step-5 R54): an account with no tie the console may see does not exist
     * for it (404, not 403). The view capability is checked first.
     */
    private function account(ActionDispatcher $dispatcher, User $user): User
    {
        return $dispatcher->query(AccountsInScopeQuery::class)->whereKey($user->getKey())->firstOrFail();
    }
}
