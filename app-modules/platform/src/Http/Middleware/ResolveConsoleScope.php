<?php

declare(strict_types=1);

namespace Konventix\Platform\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Konventix\Platform\Operators\ConsoleScope;
use Konventix\Platform\Operators\ConsoleSelection;
use Konventix\Platform\Operators\OperatorContext;
use Spatie\Permission\PermissionRegistrar;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Classifies the signed-in console user and pins the permission team id
 * (#163 option A, design §3). Runs after `auth` and before
 * `can:platform.access-admin` in the admin route group.
 *
 * A brand user's team id becomes the selected brand — coerced, when the
 * session's pick is empty or not one they may enter, to the first held
 * brand (by name) whose roles grant `platform.access-admin` — so the
 * capability gate that follows reads that brand's roles, and the scope is
 * activated on it. An operator user keeps the operator team `ResolveBrand`
 * set. Nobody in scope, or a brand user who may enter no brand: 403,
 * rendered as the console's own page by the exception handler (Task 8).
 */
class ResolveConsoleScope
{
    public function __construct(
        private readonly OperatorContext $operatorContext,
        private readonly ConsoleScope $scope,
        private readonly ConsoleSelection $selection,
        private readonly PermissionRegistrar $permissions,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        $operator = $this->operatorContext->current() ?? abort(404);

        $this->scope->resolve($operator, $request->user());

        if (! $this->scope->isResolved()) {
            // 'no-role' is a marker for the exception handler, not user copy.
            throw new HttpException(403, 'no-role');
        }

        if ($this->scope->kind() === ConsoleScope::KIND_BRAND) {
            $enterable = $this->scope->enterableBrandIds();

            // Roles on this operator's brands, but none that lets them into
            // the console: the same page as having no role at all.
            if ($enterable === []) {
                throw new HttpException(403, 'no-role');
            }

            $selected = $this->selection->brandId();

            if ($selected === null || ! in_array($selected, $enterable, true)) {
                $selected = $enterable[0];
                $this->selection->select($selected, null);
            }

            // Data reach is the selected brand only; the other held brands
            // exist for the selection bar (#163 ruling).
            $this->scope->activate($selected);
            $this->permissions->setPermissionsTeamId($selected);
            // The auth guard may have loaded roles under the operator team.
            $request->user()?->unsetRelation('roles');
            $request->user()?->unsetRelation('permissions');
        }

        return $next($request);
    }
}
