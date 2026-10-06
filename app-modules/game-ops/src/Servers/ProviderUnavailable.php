<?php

declare(strict_types=1);

namespace Konventix\GameOps\Servers;

use RuntimeException;

/**
 * The provider could not be asked: a timeout, a connection error, a 5xx or a
 * 503. Retryable; `retryAfterSeconds` carries a `Retry-After` when there was one.
 */
class ProviderUnavailable extends RuntimeException
{
    public ?int $retryAfterSeconds = null;
}
