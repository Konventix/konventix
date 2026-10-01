<?php

declare(strict_types=1);

namespace Konventix\Platform\Http\Controllers\Api;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Konventix\Platform\Actions\SyncBrandRoles;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Http\Api\Attributes\Endpoint;
use Konventix\Platform\Http\Api\Attributes\Returns;
use Konventix\Platform\Models\Role;

final class RoleSyncController
{
    #[Endpoint(summary: 'Sync the default roles of a brand')]
    #[Returns(shape: [['id' => 'string', 'name' => 'string', 'defaultKey' => '?string']])]
    public function __invoke(Request $request, ActionDispatcher $dispatcher): JsonResponse
    {
        $roles = $dispatcher->dispatch(SyncBrandRoles::class, $request->attributes->get('brand'));

        return response()->json(['data' => $roles->map(fn (Role $role): array => [
            'id' => $role->getKey(),
            'name' => $role->name,
            'defaultKey' => $role->default_key,
        ])->all()]);
    }
}
