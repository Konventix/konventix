<?php

declare(strict_types=1);

namespace Konventix\Extensibility\Mcp;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Konventix\Extensibility\Http\Middleware\AuthenticateMcpToken;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Operators\ConsoleScope;
use Konventix\Platform\Operators\OperatorContext;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Spatie\Permission\PermissionRegistrar;

/**
 * `whoami`: the MCP counterpart of `/v1/me`. The token API's endpoint describes
 * the API token presented; here the caller is a person acting through a
 * client, so it names the person, the client, and — per scope the person
 * holds roles in (the operator, or a brand) — the roles and capabilities
 * their calls are checked against. Read only; lists nothing the person
 * could not see in the console.
 */
final class WhoAmITool extends EndpointTool
{
    public function handle(Request $request): Response
    {
        $principal = request()->attributes->get(AuthenticateMcpToken::PRINCIPAL);
        $operator = app(OperatorContext::class)->current();
        $user = Auth::guard('mcp')->user();

        if (! $principal instanceof McpPrincipal || $operator === null || ! $user instanceof Model) {
            return Response::error('{"code":"invalid_token","detail":"Not authenticated."}');
        }

        $scope = app(ConsoleScope::class);
        $scope->resolve($operator, $user);
        $registrar = app(PermissionRegistrar::class);

        $teams = $scope->kind() === ConsoleScope::KIND_OPERATOR
            ? [(string) $operator->getKey() => 'operator']
            : array_fill_keys($scope->enterableBrandIds(), 'brand');

        $access = [];

        foreach ($teams as $teamId => $kind) {
            $registrar->setPermissionsTeamId($teamId);
            $user->unsetRelation('roles');
            $user->unsetRelation('permissions');

            $access[] = [
                'scope' => $kind,
                'brand' => $kind === 'brand' ? Brand::query()->whereKey($teamId)->value('slug') : null,
                'roles' => $user->getRoleNames()->values()->all(),
                'capabilities' => $user->getAllPermissions()->pluck('name')->sort()->values()->all(),
            ];
        }

        $registrar->setPermissionsTeamId($operator->getKey());
        $user->unsetRelation('roles');
        $user->unsetRelation('permissions');

        return Response::text((string) json_encode(['data' => [
            'person' => ['id' => $principal->userId(), 'name' => (string) $user->getAttribute('name')],
            'client' => ['id' => $principal->clientId, 'name' => $principal->clientName],
            'access' => $access,
        ]], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }
}
