<?php

declare(strict_types=1);

namespace Konventix\Extensibility\Http\Controllers\Api;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Konventix\Extensibility\Models\ApiToken;

/**
 * Who the presented token is and what it may do.
 */
final class MeController
{
    public function __invoke(Request $request): JsonResponse
    {
        /** @var ApiToken $token */
        $token = $request->user('api');

        return response()->json(['data' => [
            'id' => $token->id,
            'name' => $token->name,
            'roles' => $token->getRoleNames()->values()->all(),
            'capabilities' => $token->getAllPermissions()->pluck('name')->sort()->values()->all(),
            'expiresAt' => $token->expires_at?->utc()->toIso8601String(),
            'issuedBy' => $token->issued_by_user_id,
        ]]);
    }
}
