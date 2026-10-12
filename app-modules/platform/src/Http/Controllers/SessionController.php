<?php

declare(strict_types=1);

namespace Konventix\Platform\Http\Controllers;

use Illuminate\Http\Response;

/**
 * Starts a session for a visitor who has none (spec 0.24.0 §4b).
 *
 * A page from the guest page cache reaches its guest without a session or an
 * `XSRF-TOKEN` cookie, and the shell on every page holds forms a guest may
 * post (the cookie settings, a support request). The client's session primer
 * (`resources/js/lib/sessionPrimer.ts`) asks this route first when it is
 * about to write without the token; the `web` group's StartSession and
 * VerifyCsrfToken set both cookies on the empty answer, and the write that
 * follows carries a token its session knows. Never cached, by anyone.
 */
final class SessionController
{
    public function __invoke(): Response
    {
        return response()->noContent()->header('Cache-Control', 'no-store, private');
    }
}
