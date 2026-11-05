<?php

declare(strict_types=1);

namespace Konventix\Extensibility\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Konventix\Extensibility\Http\Problems\ApiProblem;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Operators\ConsoleScope;
use Konventix\Platform\Operators\OperatorContext;
use Spatie\Permission\PermissionRegistrar;
use Symfony\Component\HttpFoundation\Response;

/**
 * The console's scope rules for an MCP call, with the brand named by the
 * tool's `brand` argument instead of a session selection (D-MCP-04): the
 * person is classified exactly as `ResolveConsoleScope` classifies them in
 * the console —
 *
 * - holding a role at the operator: every brand of the operator, capabilities
 *   from the operator-scope roles;
 * - holding roles only on brands: the one named brand, and only a brand where
 *   a role lets them into the console (`platform.access-admin`), capabilities
 *   from that brand's roles. A brand-scoped person naming no brand (an
 *   operator-level endpoint) is left without a brand and holds no operator
 *   capability, so the Action refuses.
 *
 * A brand the person may not reach does not exist for them: 404, not 403.
 * Roles are read per call (no cache across calls), so a role removed takes
 * effect on the very next one.
 */
final class ResolveMcpScope
{
    public function __construct(
        private readonly OperatorContext $operators,
        private readonly ConsoleScope $scope,
        private readonly PermissionRegistrar $permissions,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        $operator = $this->operators->current() ?? throw new ApiProblem(404, 'not_found', 'Not found.');
        $user = Auth::guard('mcp')->user();

        $this->permissions->setPermissionsTeamId($operator->getKey());
        $this->permissions->forgetCachedPermissions();
        $this->scope->resolve($operator, $user);

        if (! $this->scope->isResolved()) {
            throw new ApiProblem(403, 'forbidden', 'You hold no role at this operator.');
        }

        if ($this->scope->kind() === ConsoleScope::KIND_BRAND) {
            $slug = $request->route('brand');

            if ($slug !== null) {
                $brandId = Brand::query()->where('operator_id', $operator->getKey())->where('slug', $slug)->value('id');

                if ($brandId === null || ! in_array((string) $brandId, $this->scope->enterableBrandIds(), true)) {
                    throw new ApiProblem(404, 'not_found', 'No such brand.');
                }

                $this->scope->activate((string) $brandId);
                $this->permissions->setPermissionsTeamId((string) $brandId);
                $user?->unsetRelation('roles');
                $user?->unsetRelation('permissions');
            }
        }

        return $next($request);
    }
}
