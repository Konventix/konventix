<?php

declare(strict_types=1);

namespace Konventix\Compliance\Http\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Inertia\Inertia;
use Inertia\Response;
use Konventix\Compliance\Actions\ConfirmSubjectRequestVerification;
use Konventix\Compliance\Actions\RequestSubjectRequestVerification;
use Konventix\Compliance\Data\PublicRequestOpenedData;
use Konventix\Compliance\Enums\DataSubjectRequestType;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Brands\BrandContext;

/**
 * The public Art. 15 / Art. 17 entry point (ADR-0050 §4): open to anyone, on
 * any brand's host, with or without an account behind the address they type.
 *
 * Three actions, three routes: the form, the submission, and the link a
 * mailed token opens. A submission never creates a `DataSubjectRequest` —
 * only `DataSubjectRequestVerification::issue()` — so the statutory clock
 * starts when the link is followed, not when the form is posted.
 *
 * The submission response is deliberately the same regardless of what the
 * address resolves to (ADR-0050 §5): anything else is an account-enumeration
 * oracle sitting on a public, unauthenticated URL.
 */
final class PublicDataRequestController
{
    /** Per address, on top of the per-IP `throttle:` middleware. */
    private const int PER_EMAIL_ATTEMPTS = 3;

    public function create(Request $request): Response
    {
        // `status` is a plain Laravel session flash, not Inertia's own
        // (`Inertia::flash()`) — the base Inertia middleware shares neither
        // automatically, so it is read and passed explicitly the same way
        // Fortify's own views do (see `IdentityServiceProvider::
        // configureFortifyViews()`).
        return Inertia::render('privacy/RequestData', [
            'status' => $request->session()->get('status'),
        ]);
    }

    public function store(Request $request, ActionDispatcher $dispatcher): RedirectResponse
    {
        $validated = $request->validate([
            'email' => ['required', 'email:rfc', 'max:255'],
            'type' => ['required', 'in:export,deletion'],
        ]);

        $email = mb_strtolower(trim($validated['email']));
        $key = 'dsr-public:'.sha1($email);

        if (RateLimiter::tooManyAttempts($key, self::PER_EMAIL_ATTEMPTS)) {
            abort(429);
        }

        RateLimiter::hit($key, 3600);

        // Best-effort mail, deliberately not reported: whether it was sent is
        // not something this response may reveal (ADR-0050 §5) — the Action
        // swallows and logs a failure.
        $dispatcher->as(Actor::system('compliance:public-request'))->dispatch(
            RequestSubjectRequestVerification::class,
            $email,
            DataSubjectRequestType::from($validated['type']),
            app(BrandContext::class)->current()?->getKey(),
        );

        // One response, always the same one.
        return to_route('data-requests.public.create')->with('status', 'verification-sent');
    }

    public function verify(#[\SensitiveParameter] string $token, ActionDispatcher $dispatcher): Response
    {
        // Confirming the link opens the request, or answers the one already
        // open (ADR-0050 §3, §5), and spends the token.
        $request = $dispatcher->as(Actor::system('compliance:public-request'))
            ->dispatch(ConfirmSubjectRequestVerification::class, $token);

        abort_if($request === null, 404);

        return Inertia::render('privacy/RequestData', [
            'opened' => new PublicRequestOpenedData($request->deadline_at->toDateString()),
        ]);
    }
}
