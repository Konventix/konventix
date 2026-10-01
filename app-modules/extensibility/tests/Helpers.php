<?php

declare(strict_types=1);

use Konventix\Extensibility\Http\Middleware\RestrictApiHost;
use Konventix\Extensibility\Models\ApiToken;
use Konventix\Platform\Models\Operator;
use Konventix\Platform\Models\Permission as PermissionModel;
use Konventix\Platform\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * An operator with an API host and a token holding exactly $permissions.
 *
 * @param  list<string>  $permissions
 * @param  array<string, mixed>  $tokenAttributes
 * @return array{0: Operator, 1: ApiToken, 2: string} operator, token, plain secret
 */
function apiTokenFor(array $permissions, array $tokenAttributes = []): array
{
    $operator = instanceOperator();
    $operator->forceFill(['admin_host' => 'admin.api.test', 'api_host' => 'api.api.test', 'api_enabled' => true])->save();

    $registrar = app(PermissionRegistrar::class);
    $registrar->setPermissionsTeamId($operator->getKey());

    foreach ($permissions as $name) {
        PermissionModel::query()->firstOrCreate(['name' => $name, 'guard_name' => 'web']);
    }

    $role = Role::query()->create(['name' => 'API '.uniqid(), 'guard_name' => 'web', 'brand_id' => $operator->getKey()]);
    $role->givePermissionTo($permissions);

    $secret = ApiToken::newSecret();
    $token = ApiToken::factory()->withSecret($secret)->create(['operator_id' => $operator->getKey(), ...$tokenAttributes]);
    $token->assignRole($role);

    $registrar->setPermissionsTeamId(null);
    RestrictApiHost::flush();

    return [$operator, $token, $secret];
}

/**
 * @return array<string, string>
 */
function apiHeaders(string $secret): array
{
    return ['Authorization' => 'Bearer '.$secret, 'Accept' => 'application/json'];
}

function apiUrl(string $path): string
{
    return 'https://api.api.test/v1/'.ltrim($path, '/');
}
