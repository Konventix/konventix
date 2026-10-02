<?php

declare(strict_types=1);

namespace Konventix\Admission\Health;

use Spatie\Health\Checks\Check;
use Spatie\Health\Checks\Result;

/**
 * ADR-0061, GitLab #283: warns while the ticket nonce pepper is still
 * derived from `APP_KEY`. `IssueAdmissionToken` and `VerifyAdmissionToken` both HMAC
 * the nonce with `config('admission.token_pepper')`; unpinned, that value
 * follows `APP_KEY`, so rotating the key would silently supersede every
 * ticket in circulation. A warning, not a failure: nothing is broken until
 * someone rotates, and the fix is a secret the operator sets once.
 *
 * Registered the same way `WaitingRoomCheck` is
 * (`App\Providers\ObservabilityServiceProvider::registerHealthChecks()`).
 * It reads `admission.token_pepper_from_app_key`, computed in the config
 * file, because `env()` returns null outside it once config is cached.
 */
final class AdmissionTokenPepperCheck extends Check
{
    public function run(): Result
    {
        if (config()->boolean('admission.token_pepper_from_app_key')) {
            return Result::make()->warning(
                'The admission token pepper is derived from APP_KEY. Set ADMISSION_TOKEN_PEPPER to its current value before any APP_KEY rotation, or every issued ticket will be superseded.'
            );
        }

        return Result::make()->ok('The admission token pepper is pinned independently of APP_KEY.');
    }
}
