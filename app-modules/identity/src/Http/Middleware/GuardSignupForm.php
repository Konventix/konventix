<?php

declare(strict_types=1);

namespace Konventix\Identity\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Konventix\Identity\BotGuard\SignupFormStamp;
use Konventix\Identity\BotGuard\TorExitList;
use Konventix\Platform\Observability\Metrics;
use Symfony\Component\HttpFoundation\Response;

/**
 * The invisible guard on both ways to create an account (#767, #768,
 * D-BOT-01, D-BOT-02): `POST /register` and `POST /auth/{provider}/complete`.
 *
 * Three checks, each behind its own switch (`config/identity.php`,
 * `bot_guard`):
 *
 * 1. Tor: the client address is an exit node of the Tor Project's list.
 *    Friendly message pointing to support. Registration only: sign-in over Tor
 *    is not touched, nothing here is on a login route.
 * 2. Honeypot: the hidden field has something in it.
 * 3. Stamp: the signed time stamp the form carried is missing, forged,
 *    replayed, expired or younger than the minimum fill time.
 *
 * A refusal creates nothing and sends nothing: it is a validation error under
 * `signup_guard`, which the form's own hidden-fields component shows. The
 * message is the same for 2 and 3 on purpose, a bot learns nothing about which
 * trap it stepped on. The record carries the reason and nothing about the
 * person: no address, no name, no IP (the limiter keys are the only place an IP
 * is kept).
 *
 * Runs after the throttle, so a flood of refused posts is still rate limited.
 */
final class GuardSignupForm
{
    public function __construct(
        private readonly SignupFormStamp $stamps,
        private readonly TorExitList $tor,
    ) {}

    /**
     * @param  string  $purpose  `register` or `social`: what the stamp was issued for
     */
    public function handle(Request $request, Closure $next, string $purpose = 'register'): Response
    {
        if (config('identity.bot_guard.tor.block') && $this->tor->contains($request->ip())) {
            $this->refuse('tor', __('Sign-ups are not possible over the Tor network. Please sign up from a regular connection, or contact support and we will help you.'));
        }

        if ($this->stamps->enabled()) {
            if ($this->filled($request->input(SignupFormStamp::HONEYPOT_FIELD))) {
                $this->refuse('honeypot');
            }

            $verdict = $this->stamps->spend($request->input(SignupFormStamp::STAMP_FIELD), $purpose);

            if ($verdict !== 'ok') {
                $this->refuse($verdict === 'too_fast' ? 'too_fast' : 'stamp_invalid');
            }
        }

        return $next($request);
    }

    private function filled(mixed $value): bool
    {
        return is_array($value) ? $value !== [] : trim((string) $value) !== '';
    }

    private function refuse(string $reason, ?string $message = null): never
    {
        app(Metrics::class)->increment('identity_signups_refused_total', ['reason' => $reason]);
        logger()->info('identity.signup_refused', ['reason' => $reason]);

        throw ValidationException::withMessages([
            SignupFormStamp::ERROR_KEY => [$message ?? __('We could not complete your sign-up. Please reload the page and try again.')],
        ]);
    }
}
