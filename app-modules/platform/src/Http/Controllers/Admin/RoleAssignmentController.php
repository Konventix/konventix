<?php

declare(strict_types=1);

namespace Konventix\Platform\Http\Controllers\Admin;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;
use Konventix\Platform\Actions\AssignRoleToUser;
use Konventix\Platform\Actions\RevokeRoleFromUser;
use Konventix\Platform\Actions\SaveRole;
use Konventix\Platform\Enums\Permission;
use Konventix\Platform\Models\Role;
use Konventix\Platform\Operators\ConsoleScope;
use Konventix\Platform\Operators\ConsoleSelection;
use Konventix\Platform\Operators\ConsoleSelectionClass;
use Konventix\Platform\Operators\OperatorContext;
use Konventix\Platform\Operators\SelectionClass;
use Konventix\Platform\Permissions\PermissionCatalog;
use Konventix\Platform\Users\UserDirectory;

/**
 * Operator console: per-brand role assignment (decision log Round 6,
 * D-BATCH — Platform owns this screen outright; users are ULIDs here and
 * get their name and email, and the assign field its type-ahead, from the
 * `UserDirectory` contract Identity binds — never an Identity model import,
 * ADR-0004/ADR-0013, #377).
 */
#[ConsoleSelectionClass(SelectionClass::BrandBound)]
class RoleAssignmentController
{
    private const SEARCH_MIN_CHARACTERS = 2;

    private const SEARCH_LIMIT = 10;

    public function index(Request $request, ConsoleSelection $selection, ConsoleScope $scope, OperatorContext $operators, UserDirectory $directory): Response
    {
        Gate::authorize(Permission::ManageRoles->value);

        // Only the brands this user may see (#163); an operator user also
        // gets the operator scope itself, whose roles are edited here too.
        $brands = $scope->brandOptions();

        if ($scope->isOperatorUser()) {
            $brands[] = [
                'id' => (string) $scope->operatorId(),
                'name' => __('Operator: :name', ['name' => $operators->current()->name ?? '']),
                'operator' => true,
            ];
        }

        // This page requires a brand, so the console's pick is a default and
        // not a filter — there is no "all brands" role list to fall back to.
        // A requested scope outside the user's reach falls back silently.
        $requested = $request->string('brand')->toString();
        $brandId = $requested !== '' && $this->scopeAllows($scope, $requested)
            ? $requested
            : ($selection->brandId() ?? ($brands[0]['id'] ?? null));

        $teamKey = (string) config('permission.column_names.team_foreign_key');

        $memberIds = [];

        $roles = $brandId === null ? collect() : Role::query()
            ->where($teamKey, $brandId)
            ->with('permissions')
            ->orderBy('name')
            ->get()
            ->map(function (Role $role) use ($teamKey, &$memberIds): array {
                $members = DB::table(config('permission.table_names.model_has_roles'))
                    ->where('role_id', $role->getKey())
                    ->where($teamKey, $role->getAttribute($teamKey))
                    // API tokens hold roles in the same pivot (ADR-0073); the
                    // member list is people only.
                    ->where('model_type', (string) config('auth.providers.users.model'))
                    ->pluck('model_id')
                    ->map(strval(...));

                array_push($memberIds, ...$members->all());

                return [
                    'id' => $role->getKey(),
                    'name' => $role->name,
                    'displayName' => $role->displayName(),
                    'permissions' => $role->permissions->pluck('name')->sort()->values()->all(),
                    'members' => $members->all(),
                    'defaultKey' => $role->default_key,
                    'customized' => $role->customized_at !== null,
                ];
            });

        // One directory call for the whole page. A member whose account no
        // longer exists keeps the ULID and gets no name.
        $names = $directory->namesFor(
            array_values(array_unique($memberIds)),
            $scope->allBrandsAllowed() ? null : $scope->brandIds(),
        );

        return Inertia::render('admin/roles/Index', [
            'brands' => $brands,
            'selectedBrandId' => $brandId,
            'roles' => $roles->map(fn (array $role): array => [
                ...$role,
                'members' => array_map(fn (string $id): array => [
                    'id' => $id,
                    'name' => ($names[$id]['name'] ?? '') !== '' ? $names[$id]['name'] : null,
                    'email' => $names[$id]['email'] ?? null,
                ], $role['members']),
            ])->all(),
        ]);
    }

    /**
     * Type-ahead behind the assign field (#377): same gate as assigning, and
     * only accounts in the searcher's reach — every account for an operator
     * user, the active brand's members for a brand user.
     */
    public function searchUsers(Request $request, ConsoleScope $scope, UserDirectory $directory): JsonResponse
    {
        Gate::authorize(Permission::ManageRoles->value);

        // `?q[]=x` is a validation error, not a 500.
        $request->validate(['q' => ['nullable', 'string', 'max:100']]);

        $term = trim($request->string('q')->toString());

        if (mb_strlen($term) < self::SEARCH_MIN_CHARACTERS) {
            return response()->json(['users' => []]);
        }

        return response()->json(['users' => $directory->search(
            mb_substr($term, 0, 100),
            $scope->allBrandsAllowed() ? null : $scope->brandIds(),
            self::SEARCH_LIMIT,
        )]);
    }

    public function store(Request $request, SaveRole $saveRole, ConsoleScope $scope): RedirectResponse
    {
        Gate::authorize(Permission::ManageRoles->value);

        $validated = $request->validate([
            // A brand or, for an operator user, the operator itself: the
            // scope check below stands in for `exists:brands,id`, which would
            // refuse the operator scope.
            'brand_id' => ['required', 'ulid'],
            'name' => ['required', 'string', 'max:255'],
        ]);

        abort_unless($this->scopeAllows($scope, $validated['brand_id']), 404);

        // A brand role starts with console entry, or its holders could never
        // reach the capabilities granted next; operator-scope roles start empty.
        $role = $saveRole->create(
            $validated['brand_id'],
            $validated['name'],
            $validated['brand_id'] === $scope->operatorId() ? [] : [Permission::AccessAdmin->value],
        );

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Role created — now grant its capabilities.')]);

        return to_route('admin.roles.edit', $role);
    }

    public function edit(Role $role, PermissionCatalog $catalog, ConsoleScope $scope): Response
    {
        Gate::authorize(Permission::ManageRoles->value);
        $this->reachable($role, $scope);

        $brandId = (string) $role->getAttribute('brand_id');
        $operatorScope = $brandId === $scope->operatorId();

        return Inertia::render('admin/roles/Edit', [
            'role' => [
                'id' => $role->getKey(),
                'name' => $role->name,
                'displayName' => $role->displayName(),
                'brandId' => $brandId,
                'brandName' => $operatorScope ? __('Operator') : ($scope->brandNames()[$brandId] ?? $brandId),
                'defaultKey' => $role->default_key,
                'customized' => $role->customized_at !== null,
            ],
            'granted' => $role->permissions->pluck('name')->sort()->values()->all(),
            'operatorScope' => $operatorScope,
            'consoleEntry' => Permission::AccessAdmin->value,
            'catalog' => collect($catalog->grouped(brandRoles: ! $operatorScope))
                ->map(fn (array $permissions, string $module): array => [
                    'module' => $module,
                    'permissions' => $permissions,
                ])
                ->values()
                ->all(),
        ]);
    }

    public function update(Role $role, Request $request, SaveRole $saveRole, ConsoleScope $scope): RedirectResponse
    {
        Gate::authorize(Permission::ManageRoles->value);
        $this->reachable($role, $scope);

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'permissions' => ['array'],
            'permissions.*' => ['string'],
        ]);

        $saveRole->update($role, $validated['name'], array_values($validated['permissions'] ?? []));

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Role saved.')]);

        return to_route('admin.roles.edit', $role);
    }

    public function assign(Request $request, AssignRoleToUser $assignRoleToUser, ConsoleScope $scope): RedirectResponse
    {
        Gate::authorize(Permission::ManageRoles->value);

        $validated = $request->validate([
            'role_id' => ['required', 'ulid', 'exists:roles,id'],
            'user_id' => ['required', 'ulid', 'exists:users,id'],
        ]);

        /** @var Role $role */
        $role = Role::query()->findOrFail($validated['role_id']);
        $this->reachable($role, $scope);

        $assignRoleToUser->handle($role, $validated['user_id']);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Role assigned.')]);

        return back();
    }

    public function revoke(Request $request, RevokeRoleFromUser $revokeRoleFromUser, ConsoleScope $scope): RedirectResponse
    {
        Gate::authorize(Permission::ManageRoles->value);

        $validated = $request->validate([
            'role_id' => ['required', 'ulid', 'exists:roles,id'],
            'user_id' => ['required', 'ulid'],
        ]);

        /** @var Role $role */
        $role = Role::query()->findOrFail($validated['role_id']);
        $this->reachable($role, $scope);

        $revokeRoleFromUser->handle($role, $validated['user_id']);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Role revoked.')]);

        return back();
    }

    /**
     * Whether this console user may manage roles of the given scope: one of
     * their visible brands, or — for an operator user — the operator itself.
     */
    private function scopeAllows(ConsoleScope $scope, string $scopeId): bool
    {
        return $scope->allows($scopeId) || ($scope->isOperatorUser() && $scopeId === $scope->operatorId());
    }

    /**
     * A role outside the user's scope does not exist for them (404, not 403).
     */
    private function reachable(Role $role, ConsoleScope $scope): void
    {
        abort_unless($this->scopeAllows($scope, (string) $role->getAttribute('brand_id')), 404);
    }
}
