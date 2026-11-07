<?php

declare(strict_types=1);

namespace Konventix\Platform\Http\Controllers\Api;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Arr;
use Illuminate\Validation\ValidationException;
use Konventix\Platform\Actions\AssignRoleToUser;
use Konventix\Platform\Actions\CreateRole;
use Konventix\Platform\Actions\RevokeRoleFromUser;
use Konventix\Platform\Actions\UpdateRole;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Data\Api\PlatformRoleCandidatesData;
use Konventix\Platform\Data\Api\PlatformRoleData;
use Konventix\Platform\Data\Api\PlatformRoleInput;
use Konventix\Platform\Data\Api\PlatformRoleMemberInput;
use Konventix\Platform\DryRun\DryRunContext;
use Konventix\Platform\Http\Api\Attributes\Endpoint;
use Konventix\Platform\Http\Api\Attributes\Returns;
use Konventix\Platform\Http\Api\ListEnvelope;
use Konventix\Platform\Models\Role;
use Konventix\Platform\Operators\OperatorContext;
use Konventix\Platform\Permissions\RoleCandidateSearch;
use Konventix\Platform\Permissions\RoleConsoleReader;
use Konventix\Platform\Permissions\RoleTeams;
use Konventix\Platform\Queries\RolesQuery;

/**
 * Roles and who holds them through the token API (#741): the console's role
 * pages (`Admin\RoleAssignmentController`) over the same Query and Actions, all
 * under `platform.manage-roles` (operator-only). A role is the team's, a brand
 * or the operator, and a team out of the caller's reach does not exist (404).
 *
 * What a caller may hand out is the Actions' rule (`GuardsRoleWrites`, #695 and
 * #734): never a capability it does not hold itself, whether by creating or
 * editing a role or by giving one to somebody, and never an operator-only
 * capability on a brand role. A controller here only dispatches. Members are
 * people: the id of an API token is refused (422) and no route of this API
 * issues or changes a token.
 */
final class RoleApiController
{
    #[Endpoint(summary: 'List the roles of a brand, or of every team in reach, by name', errors: ['not_found'], query: ['brand' => 'string'])]
    #[Returns(list: true, data: PlatformRoleData::class)]
    public function index(Request $request, ActionDispatcher $dispatcher, RoleTeams $teams, RoleConsoleReader $reader, OperatorContext $operators): JsonResponse
    {
        $brand = $request->query('brand');
        $arguments = [];

        if (is_string($brand) && $brand !== '') {
            $arguments = [$teams->teamIdFor($brand) ?? abort(404)];
        }

        $page = $dispatcher->query(RolesQuery::class, ...$arguments)
            ->with('permissions')
            ->orderBy('name')
            ->orderBy('id')
            ->cursorPaginate(max(1, min((int) $request->query('limit', 50), 100)));

        $operatorId = (string) $operators->current()?->getKey();

        return ListEnvelope::from($page, fn (Role $role): array => PlatformRoleData::ofModel($role, $reader->memberIds($role), $operatorId)->toArray());
    }

    #[Endpoint(summary: 'Show a role with its capabilities and the people who hold it', errors: ['not_found'])]
    #[Returns(data: PlatformRoleData::class)]
    public function show(string $role, ActionDispatcher $dispatcher, RoleConsoleReader $reader, OperatorContext $operators): JsonResponse
    {
        return response()->json(['data' => $this->data($this->find($dispatcher, $role), $reader, $operators)->toArray()]);
    }

    #[Endpoint(summary: 'Create a role of a brand (or of the operator when no brand is named) with its capabilities', errors: ['not_found', 'validation_failed'], request: PlatformRoleInput::class)]
    #[Returns(data: PlatformRoleData::class, status: 201)]
    public function store(Request $request, ActionDispatcher $dispatcher, RoleTeams $teams, RoleConsoleReader $reader, OperatorContext $operators): JsonResponse
    {
        $input = PlatformRoleInput::validateAndCreate($request->all());

        // A team out of reach does not exist for this caller (404), as in the console.
        $teamId = $teams->teamIdFor($input->brand) ?? abort(404);

        $role = $dispatcher->dispatch(CreateRole::class, $teamId, $input->name, $input->permissions);

        return response()->json(['data' => $this->data($role, $reader, $operators)->toArray()], 201);
    }

    #[Endpoint(summary: 'Rename a role and replace its capabilities', errors: ['not_found', 'validation_failed'], request: PlatformRoleInput::class)]
    #[Returns(data: PlatformRoleData::class)]
    public function update(Request $request, string $role, ActionDispatcher $dispatcher, RoleConsoleReader $reader, OperatorContext $operators): JsonResponse
    {
        $model = $this->find($dispatcher, $role);
        $input = PlatformRoleInput::validateAndCreate($request->all());

        $model = $dispatcher->dispatch(UpdateRole::class, $model, $input->name, $input->permissions);

        return response()->json(['data' => $this->data($model, $reader, $operators)->toArray()]);
    }

    #[Endpoint(summary: 'Give a role to a person; refused for a role holding a capability the caller does not hold', errors: ['not_found', 'validation_failed'], request: PlatformRoleMemberInput::class)]
    #[Returns(data: PlatformRoleData::class)]
    public function assign(Request $request, string $role, ActionDispatcher $dispatcher, RoleConsoleReader $reader, OperatorContext $operators, DryRunContext $dryRun): JsonResponse
    {
        $model = $this->find($dispatcher, $role);
        $input = PlatformRoleMemberInput::validateAndCreate($request->all());

        try {
            $dispatcher->dispatch(AssignRoleToUser::class, $model, $input->userId);
        } catch (ValidationException $e) {
            // The Action names the console form's field; an API client sent `userId`.
            throw ValidationException::withMessages(['userId' => $e->errors()['user_id'] ?? Arr::flatten($e->errors())]);
        }

        // A dry run attached nobody: the Action says who would hold the role.
        $memberIds = $dryRun->notes()['roleMemberIds'] ?? null;

        return response()->json(['data' => $this->data($model->refresh(), $reader, $operators, is_array($memberIds) ? array_values(array_map('strval', $memberIds)) : null)->toArray()]);
    }

    #[Endpoint(summary: 'Take a role away from a person; refused for a role holding a capability the caller does not hold, and for the last holder of Operator Admin', errors: ['not_found', 'validation_failed'], noContent: true)]
    public function revoke(string $role, string $user, ActionDispatcher $dispatcher): Response
    {
        $model = $this->find($dispatcher, $role);

        try {
            $dispatcher->dispatch(RevokeRoleFromUser::class, $model, $user);
        } catch (ValidationException $e) {
            // The Action names the console form's field; an API client sent `userId`.
            throw ValidationException::withMessages(['userId' => $e->errors()['user_id'] ?? Arr::flatten($e->errors())]);
        }

        return response()->noContent();
    }

    #[Endpoint(summary: 'Search the people a role can be given to (two characters at least; name, address or username)', errors: ['validation_failed'], query: ['q' => 'string'])]
    #[Returns(data: PlatformRoleCandidatesData::class)]
    public function candidates(Request $request, ActionDispatcher $dispatcher, RoleCandidateSearch $search): JsonResponse
    {
        $dispatcher->query(RolesQuery::class);

        $request->validate(['q' => ['nullable', 'string', 'max:100']]);

        return response()->json(['data' => PlatformRoleCandidatesData::ofRows($search->search($request->string('q')->toString()))->toArray()]);
    }

    /** A role of a team in reach, else 404. */
    private function find(ActionDispatcher $dispatcher, string $role): Role
    {
        return $dispatcher->query(RolesQuery::class)->with('permissions')->whereKey($role)->firstOrFail();
    }

    /** @param  list<string>|null  $memberIds  Who holds the role when the database does not say (a dry run). */
    private function data(Role $role, RoleConsoleReader $reader, OperatorContext $operators, ?array $memberIds = null): PlatformRoleData
    {
        return PlatformRoleData::ofModel($role->loadMissing('permissions'), $memberIds ?? $reader->memberIds($role), (string) $operators->current()?->getKey());
    }
}
