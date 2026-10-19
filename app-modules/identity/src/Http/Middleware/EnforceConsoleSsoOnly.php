<?php

declare(strict_types=1);

namespace Konventix\Identity\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Timebox;
use Illuminate\Validation\ValidationException;
use Konventix\Identity\ConsoleSso\ConsoleOidcSettings;
use Konventix\Identity\Http\Responses\GenericPasswordResetLinkResponse;
use Konventix\Platform\Operators\OperatorContext;
use LogicException;
use Symfony\Component\HttpFoundation\Response;

/**
 * "SSO only" on the console host (#534, spec §6.2): with console sign-in on,
 * enforced and configured, the ways in that bypass the identity provider are
 * closed for everyone whose address is not on the configured break-glass
 * list. A brand host never resolves an operator, so it is untouched; whether
 * discovery resolves does not matter (R3) — a broken provider never opens
 * password login for everyone (the login page shows the notice). An enforced
 * console without a client secret is not SSO only (`ConsoleOidcSettings::
 * ssoOnly()`): nobody could get in.
 *
 * Added to Fortify's and the social routes by `IdentityServiceProvider`'s
 * route walk, with the surface as parameter:
 * - `password` (login.store) and `reset` (password.update) refuse with a
 *   validation error on `email`;
 * - `reset-link` (password.email) answers the usual generic "if an account
 *   exists" response and sends nothing (R5) — no enumeration of the list.
 *   The answer runs inside the same `Timebox` duration the password broker
 *   uses, so the response time does not tell a break-glass address apart;
 * - `social` (social.redirect/callback) sends back to the login page (R4).
 * The passkey arm is `configurePasskeys()`: the account is only known once
 * the assertion is verified.
 */
final class EnforceConsoleSsoOnly
{
    public const string REFUSAL = 'Password and passkey sign-in are switched off for this console. Sign in with single sign-on.';

    public function __construct(
        private readonly OperatorContext $operators,
        private readonly ConsoleOidcSettings $settings,
    ) {}

    public function handle(Request $request, Closure $next, string $surface): Response
    {
        if (! $this->operators->hasOperator() || ! $this->settings->ssoOnly()) {
            return $next($request);
        }

        $email = $request->input('email');
        $breakGlass = is_string($email) && $this->settings->isBreakGlass($email);

        return match ($surface) {
            'password', 'reset' => $breakGlass
                ? $next($request)
                : throw ValidationException::withMessages(['email' => [__(self::REFUSAL)]]),
            'reset-link' => $breakGlass
                ? $next($request)
                : $this->genericReset($request),
            'social' => redirect()->route('login')->withErrors(['sso' => __(self::REFUSAL)]),
            default => throw new LogicException("Unknown console SSO-only surface [{$surface}]."),
        };
    }

    /** The broker's own timebox duration (`auth.timebox_duration`), so the two paths take equally long. */
    private function genericReset(Request $request): Response
    {
        return app(Timebox::class)->call(
            fn (): Response => app(GenericPasswordResetLinkResponse::class)->toResponse($request),
            (int) config('auth.timebox_duration', 200000),
        );
    }
}
