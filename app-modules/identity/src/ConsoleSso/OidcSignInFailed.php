<?php

declare(strict_types=1);

namespace Konventix\Identity\ConsoleSso;

use RuntimeException;

/**
 * A console OIDC sign-in that cannot go on (#534). `$reason` is a short code
 * for the log line and the metric, never shown: the person gets one generic
 * sentence (`ConsoleOidcOutcome`), because which check a forged answer
 * failed is nothing to tell whoever sent it.
 */
class OidcSignInFailed extends RuntimeException
{
    public function __construct(public readonly string $reason)
    {
        parent::__construct('Console OIDC sign-in failed: '.$reason);
    }
}
