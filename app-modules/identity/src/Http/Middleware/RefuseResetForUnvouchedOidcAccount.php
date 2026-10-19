<?php

declare(strict_types=1);

namespace Konventix\Identity\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Timebox;
use Illuminate\Validation\ValidationException;
use Konventix\Identity\ConsoleSso\OidcIdentity;
use Konventix\Identity\Http\Responses\GenericPasswordResetLinkResponse;
use Konventix\Identity\Models\User;
use Symfony\Component\HttpFoundation\Response;

/**
 * No password reset for an account console sign-in created on the identity
 * provider's say-so alone (#534, ADR-0083): it holds an `oidc` identity and
 * its address was never confirmed (`email_verified_at` is null). The
 * provider vouched for nothing about that address, so a reset link to it is
 * a way into the account for whoever controls the mailbox — the person signs
 * in through the identity provider, and the address is confirmed through the
 * normal verification flow, after which a reset works like for anyone.
 *
 * Added to `password.email` (surface `link`) and `password.update` (surface
 * `submit`) by `IdentityServiceProvider`'s route walk:
 * - `link` answers the usual generic "if an account exists" response and
 *   writes no token. It runs inside the password broker's `Timebox` duration,
 *   so the response time does not tell this account apart (as the
 *   SSO-only refusal does);
 * - `submit` refuses with the broker's own "invalid token" wording on the
 *   `email` field, whatever token was presented.
 */
final class RefuseResetForUnvouchedOidcAccount
{
    public function handle(Request $request, Closure $next, string $surface): Response
    {
        $email = $request->input('email');

        if (! is_string($email) || ! $this->unvouched($email)) {
            return $next($request);
        }

        if ($surface === 'link') {
            return app(Timebox::class)->call(
                fn (): Response => app(GenericPasswordResetLinkResponse::class)->toResponse($request),
                (int) config('auth.timebox_duration', 200000),
            );
        }

        throw ValidationException::withMessages(['email' => [__('passwords.token')]]);
    }

    private function unvouched(string $email): bool
    {
        return User::query()
            ->whereRaw('lower(email) = ?', [mb_strtolower(trim($email))])
            ->whereNull('email_verified_at')
            ->whereHas('socialIdentities', fn ($identities) => $identities->where('provider', OidcIdentity::PROVIDER))
            ->exists();
    }
}
