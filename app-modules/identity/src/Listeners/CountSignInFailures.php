<?php

declare(strict_types=1);

namespace Konventix\Identity\Listeners;

use Illuminate\Auth\Events\Failed;
use Illuminate\Auth\Events\Login;
use Konventix\Identity\Captcha\SignInFailures;
use Laravel\Fortify\Fortify;

/**
 * Feeds `SignInFailures` (#770) from Fortify's own events: `Failed` for a
 * password sign-in that did not match, `Login` for one that did.
 *
 * Only the password form counts (`login.store`): a registration or a social
 * sign-in also fires `Login`, and none of those says anything about whether
 * the person at this address typed the right password. The submitted address
 * is read from the request, never from the event's credentials, so there is
 * one place it is normalised. `SignInFailures` and the request are resolved
 * at call time: the dispatcher is a boot-time singleton (see
 * `RecordBrandMembership`).
 */
final class CountSignInFailures
{
    public function handle(Failed|Login $event): void
    {
        $request = request();

        if (! $request->routeIs('login.store')) {
            return;
        }

        $address = $request->input(Fortify::username());
        $failures = app(SignInFailures::class);

        if ($event instanceof Failed) {
            $failures->recordFailure($address, $request->ip());

            return;
        }

        $failures->clear($address, $request->ip());
    }
}
