<?php

declare(strict_types=1);

namespace Konventix\Extensibility\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Konventix\Extensibility\Http\Problems\ApiProblem;
use Konventix\Extensibility\Models\ApiToken;
use Konventix\Platform\Operators\OperatorContext;
use Symfony\Component\HttpFoundation\Response;

/**
 * Bearer secret → ApiToken in one indexed query. Unknown, revoked, expired
 * and another operator's token all answer the same 401 (the entrance-device
 * rule: a leaked secret's finder learns nothing).
 */
final class AuthenticateApiToken
{
    public function handle(Request $request, Closure $next): Response
    {
        $secret = $request->bearerToken();
        $operator = app(OperatorContext::class)->current();

        $token = ($secret === null || $secret === '') ? null : ApiToken::query()
            ->where('token_hash', ApiToken::hashSecret($secret))
            ->where('operator_id', $operator?->getKey())
            ->first();

        if ($token === null || ! $token->isUsableAt(now())) {
            throw new ApiProblem(401, 'invalid_token', 'The token is missing, unknown, expired or revoked.', headers: [
                'WWW-Authenticate' => 'Bearer error="invalid_token"',
            ]);
        }

        if ($token->last_used_at === null || $token->last_used_at->lt(now()->subMinute())) {
            $token->forceFill(['last_used_at' => now()])->saveQuietly();
        }

        Auth::shouldUse('api');
        Auth::guard('api')->setUser($token);

        return $next($request);
    }
}
