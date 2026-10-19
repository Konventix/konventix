<?php

declare(strict_types=1);

namespace Konventix\Identity\Http\Controllers\Admin;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Konventix\Identity\Actions\ClearEmailUndeliverable;
use Konventix\Identity\Actions\LockUserAccount;
use Konventix\Identity\Actions\MarkEmailUndeliverable;
use Konventix\Identity\Actions\MergeUserAccounts;
use Konventix\Identity\Actions\UnlockUserAccount;
use Konventix\Identity\Actions\UpdateUserAccount;
use Konventix\Identity\ConsoleSso\OidcIdentity;
use Konventix\Identity\Data\AccountMergeReportData;
use Konventix\Identity\Data\AdminUpdateUserData;
use Konventix\Identity\Data\ConsoleOidcIdentityData;
use Konventix\Identity\Data\MergeUserAccountData;
use Konventix\Identity\Enums\Permission;
use Konventix\Identity\Models\BrandMembership;
use Konventix\Identity\Models\User;
use Konventix\Identity\Profile\UndeliverableReason;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Http\Concerns\HasDataTableQuery;
use Konventix\Platform\Models\Role;
use Konventix\Platform\Operators\ConsoleScope;
use Konventix\Platform\Operators\ConsoleSelection;
use Konventix\Platform\Operators\ConsoleSelectionClass;
use Konventix\Platform\Operators\SelectionClass;
use Konventix\Platform\Users\UserDirectory;

/**
 * Operator console: user administration (ADR-0029). Accounts are
 * operator-global (ADR-0016), so this list legitimately spans brands — the
 * membership lookup states that with the explicit withoutBrandScope() escape
 * hatch (ADR-0010).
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
    public function search(Request $request, ConsoleScope $scope, UserDirectory $directory): JsonResponse
    {
        Gate::authorize(Permission::ManageUsers->value);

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
        // them (#370): the hits are the answer here, so they pass the same
        // check as the merge they feed.
        $inScope = User::query()
            ->whereIn('id', array_column($hits, 'id'))
            ->get()
            ->filter(fn (User $user): bool => $this->accountInScope($user, $scope))
            ->map(fn (User $user): string => (string) $user->getKey())
            ->all();

        return response()->json(['users' => array_values(array_filter(
            $hits,
            fn (array $hit): bool => in_array($hit['id'], $inScope, true),
        ))]);
    }

    public function index(Request $request, ConsoleSelection $selection, ConsoleScope $scope): Response
    {
        Gate::authorize(Permission::ViewUsers->value);

        $perPage = $this->resolvePerPage($request);
        $sort = $this->resolveSort($request, allowedSorts: ['name', 'email', 'created_at'], default: 'name');

        // Accounts are operator-global (ADR-0016), so the console's pick
        // narrows this list through brand membership rather than through the
        // account itself. A default, cleared per list with `brand=all`.
        $brand = $this->resolveSelectionFilter($request, 'brand', $selection->brandId());

        // #529: accounts whose address no longer receives mail.
        $filters = $this->resolveFilters($request, ['undeliverable' => ['1']]);

        // A brand user never sees the unscoped account list (#163): the
        // membership filter always applies, and the hatch keeps it on the
        // brand they work in even if no filter value came through.
        $users = User::query()
            ->when($brand !== null || ! $scope->allBrandsAllowed(), fn ($query) => $query->whereIn(
                'id',
                BrandMembership::withoutBrandScope()
                    ->when($brand !== null, fn ($memberships) => $memberships->forBrand((string) $brand))
                    ->select('user_id'),
            ))
            ->when($filters['undeliverable'] === '1', fn ($query) => $query->whereNotNull('email_undeliverable_at'))
            ->when($request->filled('search'), function ($query) use ($request): void {
                $search = $request->string('search')->trim();
                $term = '%'.$search.'%';
                $usernameTerm = '%'.ltrim((string) $search, '@').'%';

                $query->where(function ($inner) use ($term, $usernameTerm): void {
                    $inner->where('name', 'ilike', $term)
                        ->orWhere('email', 'ilike', $term)
                        ->orWhere('username', 'ilike', $usernameTerm);
                });
            })
            ->orderBy($sort['column'], $sort['direction'])
            ->paginate($perPage)
            ->withQueryString();

        $membershipCounts = BrandMembership::withoutBrandScope()
            ->whereIn('user_id', $users->getCollection()->pluck('id'))
            ->selectRaw('user_id, count(*) as brand_count')
            ->groupBy('user_id')
            ->pluck('brand_count', 'user_id');

        return Inertia::render('admin/users/Index', [
            'users' => $users->through(fn (User $user): array => [
                'id' => $user->getKey(),
                'name' => $user->name,
                'email' => $user->email,
                'state' => $user->state->value,
                'verified' => $user->hasVerifiedEmail(),
                'undeliverable' => $user->isEmailUndeliverable(),
                'brandCount' => (int) ($membershipCounts[$user->getKey()] ?? 0),
            ]),
            'brands' => $this->brandOptions(),
            'filters' => $this->currentFilters($request, $sort, $perPage, ['brand' => $brand, 'undeliverable' => $filters['undeliverable']]),
        ]);
    }

    public function edit(User $user, ConsoleScope $scope, Request $request): Response
    {
        Gate::authorize(Permission::ViewUsers->value);
        $this->ensureAccountInScope($user, $scope);

        // For a brand user the hatch narrows this to the brand they work in
        // (#163); an operator user sees every membership.
        $memberships = BrandMembership::withoutBrandScope()
            ->where('user_id', $user->getKey())
            ->get();

        // The console scope's brands (#163): an operator user sees every
        // brand's name; a brand user only the active brand's.
        $brandNames = $scope->brandNames();

        // Role names across all brands, read directly off the pivot: the
        // spatie relation is scoped to one team at a time, and this page
        // deliberately shows the whole account (ADR-0016) — to an operator
        // user. A brand user sees the roles on their active brand only.
        $roles = DB::table('model_has_roles')
            ->join('roles', 'roles.id', '=', 'model_has_roles.role_id')
            ->where('model_has_roles.model_id', $user->getKey())
            ->where('model_has_roles.model_type', $user->getMorphClass())
            ->when(! $scope->allBrandsAllowed(), fn ($query) => $query->whereIn('model_has_roles.brand_id', $scope->brandIds()))
            ->get(['roles.name', 'roles.brand_id', 'roles.default_key', 'roles.customized_at']);

        // An account with no tie to the brand a brand user works in does
        // not exist for them (404, not 403).
        abort_if(! $scope->allBrandsAllowed() && $memberships->isEmpty() && $roles->isEmpty(), 404);

        // #81: the two merge-adjacent facts the edit page needs — whether
        // this account was itself closed into another one, and which
        // accounts this one has absorbed. Both are plain queries against
        // Identity's own table, not a relation on `User` (its class docblock
        // asks that every such addition be justified, and a one-off lookup
        // used in exactly one place does not earn a permanent method).
        $mergedInto = $user->merged_into_user_id === null
            ? null
            : User::query()->find($user->merged_into_user_id, ['id', 'email']);

        $mergedAccounts = User::query()
            ->where('merged_into_user_id', $user->getKey())
            ->orderByDesc('updated_at')
            ->get(['id', 'email', 'updated_at']);

        return Inertia::render('admin/users/Edit', [
            'user' => [
                'id' => $user->getKey(),
                'name' => $user->name,
                'email' => $user->email,
                'locale' => $user->locale,
                'timezone' => $user->timezone,
                'state' => $user->state->value,
                'verified' => $user->hasVerifiedEmail(),
                'emailUndeliverableAt' => $user->email_undeliverable_at?->toIso8601String(),
                'emailUndeliverableReason' => $user->email_undeliverable_reason,
                'twoFactor' => $user->two_factor_confirmed_at !== null,
                'createdAt' => $user->created_at?->toDateString(),
                'mergedInto' => $mergedInto === null ? null : [
                    'id' => $mergedInto->getKey(),
                    'email' => $mergedInto->email,
                ],
            ],
            'mergedAccounts' => $mergedAccounts
                ->map(fn (User $merged): array => [
                    'id' => $merged->getKey(),
                    'email' => $merged->email,
                    // Best available marker: merging is the last write a
                    // closed account's row gets under ordinary operation.
                    'mergedAt' => $merged->updated_at?->toIso8601String(),
                ])
                ->values()
                ->all(),
            'memberships' => $memberships
                ->map(fn (BrandMembership $membership): array => [
                    'brand' => $brandNames[$membership->brand_id] ?? $membership->brand_id,
                    'firstSeenAt' => $membership->first_seen_at->toDateString(),
                ])
                ->values()
                ->all(),
            'roles' => $roles
                ->map(fn (object $role): array => [
                    'name' => Role::displayNameOf($role->name, $role->default_key, $role->customized_at),
                    'brand' => $brandNames[$role->brand_id] ?? $role->brand_id,
                ])
                ->values()
                ->all(),
            // #285: the preview the operator asked for, and after a merge
            // what moved — one request each, read from the session flash.
            'canMerge' => Gate::allows(Permission::ManageUsers->value),
            'canManage' => Gate::allows(Permission::ManageUsers->value),
            // #534: the console's single sign-on identity, read-only, and
            // whether this operator may remove it (operator-only capability).
            'consoleOidc' => ConsoleOidcIdentityData::ofIdentity(
                $user->socialIdentities()->where('provider', OidcIdentity::PROVIDER)->first(),
            ),
            'canManageConsoleSso' => Gate::allows(Permission::ManageConsoleSso->value),
            'mergePreview' => $request->session()->get('accountMergePreview'),
            'mergeResult' => $request->session()->get('accountMergeResult'),
        ]);
    }

    public function update(User $user, AdminUpdateUserData $data, UpdateUserAccount $action, ConsoleScope $scope): RedirectResponse
    {
        Gate::authorize(Permission::ManageUsers->value);
        $this->ensureAccountInScope($user, $scope);

        $action->handle($user, $data);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Account saved.')]);

        return to_route('admin.users.edit', $user);
    }

    public function lock(User $user, Request $request, LockUserAccount $action, ConsoleScope $scope): RedirectResponse
    {
        Gate::authorize(Permission::LockUser->value);
        $this->ensureAccountInScope($user, $scope);

        $data = $request->validate([
            'reason' => ['required', 'string', 'max:255'],
        ]);

        $action->handle($user, $data['reason']);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Account locked.')]);

        return to_route('admin.users.edit', $user);
    }

    public function unlock(User $user, UnlockUserAccount $action, ConsoleScope $scope): RedirectResponse
    {
        Gate::authorize(Permission::UnlockUser->value);
        $this->ensureAccountInScope($user, $scope);

        $action->handle($user);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Account unlocked.')]);

        return to_route('admin.users.edit', $user);
    }

    /**
     * #529: mark the account's address as no longer receiving mail. The
     * operator's reason is required and travels as the note of the mark (code
     * `operator`, so a lifted bounce suppression never clears it); the audit
     * row comes from `MarkEmailUndeliverable`'s event.
     */
    public function markUndeliverable(User $user, Request $request, ActionDispatcher $dispatcher, ConsoleScope $scope): RedirectResponse
    {
        Gate::authorize(Permission::ManageUsers->value);
        $this->ensureAccountInScope($user, $scope);

        $data = $request->validate([
            'reason' => ['required', 'string', 'max:255'],
        ]);

        $dispatcher->dispatch(MarkEmailUndeliverable::class, $user, UndeliverableReason::Operator->value, $data['reason']);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Address marked as undeliverable.')]);

        return to_route('admin.users.edit', $user);
    }

    public function clearUndeliverable(User $user, ActionDispatcher $dispatcher, ConsoleScope $scope): RedirectResponse
    {
        Gate::authorize(Permission::ManageUsers->value);
        $this->ensureAccountInScope($user, $scope);

        $dispatcher->dispatch(ClearEmailUndeliverable::class, $user);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Mark cleared.')]);

        return to_route('admin.users.edit', $user);
    }

    /**
     * #285: what merging `$data->email` into `$user` would move and where it
     * would collide — the same transaction, rolled back. `ManageUsers`, like
     * the merge itself: a preview reads across every module's rows.
     */
    public function previewMerge(User $user, MergeUserAccountData $data, MergeUserAccounts $action, Request $request, ConsoleScope $scope): RedirectResponse
    {
        Gate::authorize(Permission::ManageUsers->value);
        $this->ensureAccountInScope($user, $scope);
        $this->ensureClosedAccountInScope($data->email, $scope);

        /** @var User $operator */
        $operator = $request->user();

        $report = $action->preview($user, $data->email, $operator);

        $request->session()->flash('accountMergePreview', AccountMergeReportData::ofReport($data->email, $report)->toArray());

        return to_route('admin.users.edit', $user);
    }

    /**
     * #81: `$user` is the account that survives — see `MergeUserAccounts`'s
     * docblock for why the direction is "whichever account this page is
     * open on" rather than something this method infers. `ManageUsers` is
     * the same capability `update()`/`lock()` already gate; merging two
     * accounts is account administration, not a new capability of its own.
     */
    public function merge(User $user, MergeUserAccountData $data, MergeUserAccounts $action, Request $request, ConsoleScope $scope): RedirectResponse
    {
        Gate::authorize(Permission::ManageUsers->value);
        $this->ensureAccountInScope($user, $scope);
        $this->ensureClosedAccountInScope($data->email, $scope);

        /** @var User $operator */
        $operator = $request->user();

        $report = $action->handle($user, $data->email, $operator);

        $request->session()->flash('accountMergeResult', AccountMergeReportData::ofReport($data->email, $report)->toArray());
        Inertia::flash('toast', ['type' => 'success', 'message' => __('Accounts merged.')]);

        return to_route('admin.users.edit', $user);
    }

    /**
     * An account with no tie to the brand a brand user works in does not
     * exist for them (404, not 403) — the same guard `edit()` applies, so a
     * write cannot reach what the page could not show (#370). An operator
     * user reaches every account.
     */
    private function ensureAccountInScope(User $user, ConsoleScope $scope): void
    {
        abort_unless($this->accountInScope($user, $scope), 404);
    }

    /**
     * The account a merge would close is named by address, so it needs the
     * same tie test as the surviving one — otherwise a brand user could
     * absorb (or preview absorbing) an account outside their console reach.
     * Out of reach answers like an unknown address, so the form is no oracle
     * for accounts of other brands.
     */
    private function ensureClosedAccountInScope(string $email, ConsoleScope $scope): void
    {
        $closed = User::query()->where('email', $email)->first();

        if ($closed !== null && ! $this->accountInScope($closed, $scope)) {
            throw ValidationException::withMessages([
                'email' => [__('No account was found with that address.')],
            ]);
        }
    }

    /**
     * Whether the account is one this console may touch (#370). A brand user
     * needs a tie to the brand they work in. An operator user needs a tie to a
     * brand of their own operator (membership or role, or a role on the
     * operator itself); an account known only to another operator's brands
     * does not exist for them. An account with no tie anywhere yet (just
     * registered, not yet a member of any brand) is nobody's and stays
     * reachable.
     */
    private function accountInScope(User $user, ConsoleScope $scope): bool
    {
        $roles = fn () => DB::table('model_has_roles')
            ->where('model_id', $user->getKey())
            ->where('model_type', $user->getMorphClass());

        if ($scope->allBrandsAllowed()) {
            $own = [...$scope->brandIds(), (string) $scope->operatorId()];

            if (BrandMembership::withoutBrandScope()->where('user_id', $user->getKey())->whereIn('brand_id', $scope->brandIds())->exists()
                || $roles()->whereIn('brand_id', $own)->exists()) {
                return true;
            }

            return ! BrandMembership::withoutBrandScope()->where('user_id', $user->getKey())->exists()
                && ! $roles()->exists();
        }

        return BrandMembership::withoutBrandScope()->where('user_id', $user->getKey())->exists()
            || $roles()->whereIn('brand_id', $scope->brandIds())->exists();
    }
}
