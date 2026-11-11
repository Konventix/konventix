<?php

declare(strict_types=1);

namespace Konventix\Identity\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Konventix\Identity\Captcha\SignInFailures;
use Konventix\Platform\Captcha\AltchaChallenges;
use Laravel\Fortify\Fortify;
use Symfony\Component\HttpFoundation\Response;

/**
 * Asks for a solved ALTCHA challenge in front of the sign-up and sign-in
 * submissions (#770, operator decision 2026-11-11).
 *
 * `altcha:signup` — always, while `altcha.signup` is on.
 * `altcha:login` — only once `SignInFailures` says the submitted address or
 * the requester's IP has failed `altcha.login_failures` times, while
 * `altcha.login` is on.
 *
 * A refusal is a 422 on the `altcha` field, never a silent drop: a person
 * who failed or skipped the check is told (the same stance as Support's
 * `CaptchaVerifier`). Whether it was missing, wrong, expired or already
 * spent is not said — the reason is what a forger would probe. The check
 * runs before the credentials are looked at and does not depend on whether
 * the address exists, so it opens no enumeration channel (ADR-0016), and a
 * refused attempt is not counted as a failed sign-in, or the challenge
 * could never be cleared by a person who had to retry it.
 */
final class RequireAltchaChallenge
{
    public function __construct(
        private readonly AltchaChallenges $challenges,
        private readonly SignInFailures $failures,
    ) {}

    public function handle(Request $request, Closure $next, string $purpose): Response
    {
        if ($this->asks($request, $purpose) && ! $this->challenges->verify($request, $purpose)) {
            throw ValidationException::withMessages([
                AltchaChallenges::FIELD => [__('Please wait for the security check to finish, then try again.')],
            ]);
        }

        return $next($request);
    }

    private function asks(Request $request, string $purpose): bool
    {
        return match ($purpose) {
            'signup' => (bool) config('altcha.signup'),
            'login' => (bool) config('altcha.login')
                && $this->failures->due($request->input(Fortify::username()), $request->ip()),
            default => false,
        };
    }
}
