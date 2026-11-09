<?php

declare(strict_types=1);

namespace Konventix\Commerce\Settlement\Unzer;

use RuntimeException;
use UnzerSDK\Exceptions\UnzerApiException;

/**
 * Unzer answered a cancellation with a server-side failure (HTTP 5xx or 408,
 * #749). Whether the cancellation was carried out is unknown, so
 * `UnzerSettlementAdapter` reports it as an unclear outcome, never a refusal.
 */
final class UnzerServerFailure extends RuntimeException
{
    public function __construct(public readonly int $httpStatus, UnzerApiException $previous)
    {
        parent::__construct("Unzer answered the cancellation with HTTP {$httpStatus}.", previous: $previous);
    }
}
