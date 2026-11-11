<?php

declare(strict_types=1);

namespace Konventix\Platform\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Konventix\Platform\Captcha\AltchaChallenges;

/**
 * `GET /captcha/challenge?purpose=signup|login` (#770): a fresh signed
 * proof-of-work challenge for the ALTCHA widget.
 *
 * Registered outside the `web` group (bootstrap/app.php, like the CSP report
 * endpoint): no session, no cookie, no brand — a stranger on the sign-up
 * page has none of those yet, and the challenge must not mint any. Throttled
 * per IP (`altcha-challenge`). Never cached: every answer is a new nonce.
 */
final class AltchaChallengeController
{
    /** The forms that may ask; anything else is a 404, not a challenge. */
    public const array PURPOSES = ['signup', 'login'];

    public function __invoke(Request $request, AltchaChallenges $challenges): JsonResponse
    {
        $purpose = $request->query('purpose');

        abort_unless(is_string($purpose) && in_array($purpose, self::PURPOSES, true), 404);

        return response()
            ->json($challenges->issue($purpose))
            ->header('Cache-Control', 'no-store');
    }
}
