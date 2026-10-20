<?php

declare(strict_types=1);

namespace Konventix\Platform\Http\Controllers\Admin;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Konventix\Platform\Actions\AssignRoleToUser;
use Konventix\Platform\Actions\CreateRole;
use Konventix\Platform\Actions\RevokeRoleFromUser;
use Konventix\Platform\Actions\UpdateRole;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Enums\Permission;
use Konventix\Platform\Models\Role;
use Konventix\Platform\Operators\ConsoleScope;
use Konventix\Platform\Operators\ConsoleSelection;
use Konventix\Platform\Operators\ConsoleSelectionClass;
use Konventix\Platform\Operators\OperatorContext;
use Konventix\Platform\Operators\SelectionClass;
use Konventix\Platform\Permissions\PermissionCatalog;
use Konventix\Platform\Permissions\RoleConsoleReader;
use Konventix\Platform\Queries\RolesQuery;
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

    public function index(Request $request, ConsoleSelection $selection, ConsoleScope $scope, OperatorContext $operators, UserDirectory $directory, ActionDispatcher $dispatcher, RoleConsoleReader $reader): Response
    {
        $dispatcher->query(RolesQuery::class);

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
        $brandId = $requested !== '' && in_array($requested, $reader->reachableTeamIds($scope), true)
            ? $requested
            : ($selection->brandId() ?? ($brands[0]['id'] ?? null));

        $memberIds = [];

        $roles = $brandId === null ? collect() : $dispatcher->query(RolesQuery::class, $brandId)
            ->with('permissions')
            ->orderBy('name')
            ->get()
            ->map(function (Role $role) use ($reader, &$memberIds): array {
                $members = $reader->memberIds($role);

                array_push($memberIds, ...$members);

                return [
                    'id' => $role->getKey(),
                    'name' => $role->name,
                    'displayName' => $role->displayName(),
                    'permissions' => $role->permissions->pluck('name')->sort()->values()->all(),
                    'members' => $members,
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
    public function searchUsers(Request $request, ConsoleScope $scope, UserDirectory $directory, ActionDispatcher $dispatcher): JsonResponse
    {
        $dispatcher->query(RolesQuery::class);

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

    public function store(Request $request, ConsoleScope $scope, ActionDispatcher $dispatcher, RoleConsoleReader $reader): RedirectResponse
    {
        $dispatcher->query(RolesQuery::class);

        $validated = $request->validate([
            // A brand or, for an operator user, the operator itself: the
            // scope check below stands in for `exists:brands,id`, which would
            // refuse the operator scope.
            'brand_id' => ['required', 'ulid'],
            'name' => ['required', 'string', 'max:255'],
        ]);

        // A team out of reach does not exist for this console (404, as
        // before); `CreateRole`'s row rule refuses it on a direct dispatch.
        abort_unless(in_array($validated['brand_id'], $reader->reachableTeamIds($scope), true), 404);

        // A brand role starts with console entry, or its holders could never
        // reach the capabilities granted next; operator-scope roles start empty.
        $role = $dispatcher->dispatch(
            CreateRole::class,
            $validated['brand_id'],
            $validated['name'],
            $validated['brand_id'] === $scope->operatorId() ? [] : [Permission::AccessAdmin->value],
        );

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Role created — now grant its capabilities.')]);

        return to_route('admin.roles.edit', $role);
    }

    public function edit(Role $role, PermissionCatalog $catalog, ConsoleScope $scope, ActionDispatcher $dispatcher): Response
    {
        $role = $this->role($dispatcher, (string) $role->getKey());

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

    public function update(Role $role, Request $request, ActionDispatcher $dispatcher): RedirectResponse
    {
        $role = $this->role($dispatcher, (string) $role->getKey());

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'permissions' => ['array'],
            'permissions.*' => ['string'],
        ]);

        $dispatcher->dispatch(UpdateRole::class, $role, $validated['name'], array_values($validated['permissions'] ?? []));

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Role saved.')]);

        return to_route('admin.roles.edit', $role);
    }

    public function assign(Request $request, ActionDispatcher $dispatcher): RedirectResponse
    {
        $dispatcher->query(RolesQuery::class);

        $validated = $request->validate([
            'role_id' => ['required', 'ulid', 'exists:roles,id'],
            'user_id' => ['required', 'ulid', 'exists:users,id'],
        ]);

        $dispatcher->dispatch(AssignRoleToUser::class, $this->role($dispatcher, $validated['role_id']), $validated['user_id']);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Role assigned.')]);

        return back();
    }

    public function revoke(Request $request, ActionDispatcher $dispatcher): RedirectResponse
    {
        $dispatcher->query(RolesQuery::class);

        $validated = $request->validate([
            'role_id' => ['required', 'ulid', 'exists:roles,id'],
            'user_id' => ['required', 'ulid'],
        ]);

        $dispatcher->dispatch(RevokeRoleFromUser::class, $this->role($dispatcher, $validated['role_id']), $validated['user_id']);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Role revoked.')]);

        return back();
    }

    /** A role of a team in reach, else 404 (step-5 R50). */
    private function role(ActionDispatcher $dispatcher, string $roleId): Role
    {
        return $dispatcher->query(RolesQuery::class)->whereKey($roleId)->firstOrFail();
    }
}
