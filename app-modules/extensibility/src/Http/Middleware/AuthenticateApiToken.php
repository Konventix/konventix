<?php

declare(strict_types=1);

namespace Konventix\Extensibility\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Konventix\Extensibility\Http\Problems\ApiProblem;
use Konventix\Extensibility\Models\ApiToken;
use Konventix\Platform\Operators\OperatorContext;
use Symfony\Component\HttpFoundation\Response;

/**
 * Bearer secret → ApiToken in one indexed query. Unknown, revoked, expired
 * and another operator's token all answer the same 401 (the entrance-device
 * rule: a leaked secret's finder learns nothing).
 *
 * Failures are counted per client address, and an address past its allowance is
 * refused with 429 BEFORE the lookup (#383): flooding with wrong tokens would
 * otherwise cost the database one query per request. Only failures count, so
 * a correct client, an import run of any size included, can never meet this
 * limit; the per-token throttle later in the group still governs those.
 */
final class AuthenticateApiToken
{
    public function handle(Request $request, Closure $next): Response
    {
        $failuresKey = 'api-auth-failures:'.$request->ip();
        $allowance = (int) config('extensibility.api.auth_failures_per_minute');

        if (RateLimiter::tooManyAttempts($failuresKey, $allowance)) {
            throw new ApiProblem(429, 'rate_limited', 'Too many requests.', headers: [
                'Retry-After' => (string) RateLimiter::availableIn($failuresKey),
            ]);
        }

        $secret = $request->bearerToken();
        $operator = app(OperatorContext::class)->current();

        $token = ($secret === null || $secret === '') ? null : ApiToken::query()
            ->where('token_hash', ApiToken::hashSecret($secret))
            ->where('operator_id', $operator?->getKey())
            ->first();

        if ($token === null || ! $token->isUsableAt(now())) {
            RateLimiter::hit($failuresKey, 60);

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
