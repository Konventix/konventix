<?php

declare(strict_types=1);

namespace Konventix\Extensibility\Mcp;

use Illuminate\Contracts\Auth\Access\Authorizable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Modules\ModuleGate;
use Konventix\Platform\Operators\ConsoleScope;
use Konventix\Platform\Operators\OperatorContext;
use Laravel\Mcp\Server\Tool;
use Spatie\Permission\PermissionRegistrar;

/**
 * Which tools to list for a person (#667, ADR-0096 amendment). Listing only
 * shortens what an AI client has to read; every call is still authorized by
 * its endpoint, and nothing here is consulted on a call.
 *
 * It asks the same questions `ResolveMcpScope` asks per call, in the same way
 * and at the same time (per list, nothing kept between requests), so a removed
 * role is gone from the next list as it is from the next call:
 *
 * - **Operator-level person** (a role at the operator): their capabilities are
 *   the operator-scope roles' and they may name any brand of the operator.
 * - **Brand-scoped person** (roles only on brands): the brand arrives only in
 *   the call, so a tool is listed if ANY brand they can enter grants it — the
 *   union over their enterable brands, each with that brand's own roles.
 * - **Module activation**: a tool of a module that can be switched off is
 *   listed if the module is on for at least one brand the person could name
 *   with that capability (for an operator-level person: any brand of the
 *   operator). Hidden only when it is off for all of them, which is the one
 *   case where the answer is the same whichever brand the call names. With no
 *   brand to ask about (a fresh operator) nothing is known, so the tool stays.
 * - **No role at all**: every call is refused, so nothing is listed.
 *
 * Capabilities come from `ToolCapabilities`; a tool that asks for none is
 * listed for everyone with a role. Anything that is not an `EndpointTool` is
 * listed.
 */
final class ToolVisibility
{
    public function __construct(
        private readonly OperatorContext $operators,
        private readonly ConsoleScope $scope,
        private readonly PermissionRegistrar $permissions,
        private readonly ModuleGate $modules,
    ) {}

    /**
     * @param  Collection<int, Tool>  $tools
     * @return Collection<int, Tool>
     */
    public function filter(Collection $tools, McpPrincipal $principal): Collection
    {
        $operator = $this->operators->current();
        $user = $principal->user;

        if ($operator === null || ! $user instanceof Authorizable) {
            return new Collection;
        }

        $operatorId = (string) $operator->getKey();

        // As ResolveMcpScope: read the roles now, not from a cache that outlives a removal.
        $this->permissions->setPermissionsTeamId($operatorId);
        $this->permissions->forgetCachedPermissions();
        $this->scope->resolve($operator, $user);

        if (! $this->scope->isResolved()) {
            return new Collection;
        }

        /** @var array<string, list<string>> $groups team id => the brands a call in that team may name */
        $groups = $this->scope->kind() === ConsoleScope::KIND_OPERATOR
            ? [$operatorId => $this->scope->operatorBrandIds()]
            : array_map(static fn (string $brandId): array => [$brandId], array_combine($this->scope->enterableBrandIds(), $this->scope->enterableBrandIds()));

        $wanted = [];

        foreach ($tools as $tool) {
            foreach ($tool instanceof EndpointTool ? ToolCapabilities::of($tool->spec()) : [] as $capability) {
                $wanted[$capability] = true;
            }
        }

        $actor = Actor::fromPrincipal($user);
        $held = [];

        foreach (array_keys($groups) as $team) {
            $this->permissions->setPermissionsTeamId($team);

            if ($user instanceof Model) {
                $user->unsetRelation('roles');
                $user->unsetRelation('permissions');
            }

            foreach (array_keys($wanted) as $capability) {
                $held[$team][$capability] = $actor->can($capability);
            }
        }

        $this->permissions->setPermissionsTeamId($operatorId);

        if ($user instanceof Model) {
            $user->unsetRelation('roles');
            $user->unsetRelation('permissions');
        }

        return $tools->filter(function (Tool $tool) use ($groups, $held): bool {
            if (! $tool instanceof EndpointTool) {
                return true;
            }

            $capabilities = ToolCapabilities::of($tool->spec());

            foreach ($groups as $team => $brandIds) {
                $granted = $capabilities === [] || array_filter($capabilities, static fn (string $c): bool => $held[$team][$c] ?? false) !== [];

                if ($granted && $this->moduleOn($tool->spec()->module, $brandIds)) {
                    return true;
                }
            }

            return false;
        })->values();
    }

    /**
     * @param  list<string>  $brandIds
     */
    private function moduleOn(string $module, array $brandIds): bool
    {
        if ($brandIds === [] || ! $this->modules->isGateable($module)) {
            return true;
        }

        foreach ($brandIds as $brandId) {
            if ($this->modules->isActiveForBrand($module, $brandId)) {
                return true;
            }
        }

        return false;
    }
}
