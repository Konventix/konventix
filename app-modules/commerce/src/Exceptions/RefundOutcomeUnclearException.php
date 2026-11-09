<?php

declare(strict_types=1);

namespace Konventix\Commerce\Exceptions;

use RuntimeException;
use Throwable;

/**
 * A refund may have moved money, and Konventix does not know (#744).
 *
 * Two ways in, one meaning, one answer for the person:
 *
 * - **`providerSilent`**: the provider did not answer (a connection that broke,
 *   a timeout, a server error). The refund may have been carried out before the
 *   answer was lost. This is **not** `ProviderRefusedRefundException`: a
 *   refusal is a definite "no", gives the token's money room back and allows a
 *   retry; this keeps the reservation and must never be retried blindly, because
 *   Mollie stamps a new idempotency key per request and would pay again.
 * - **`notRecorded`**: the provider was asked and a later step failed (the
 *   credit note, the database). The money may be gone and the books say nothing.
 *
 * The message is a fixed sentence for logs. It carries no provider text and no
 * SQL; a caller shows its own translated sentence, and the cause stays on
 * `getPrevious()`.
 */
final class RefundOutcomeUnclearException extends RuntimeException
{
    private function __construct(
        public readonly ?string $provider,
        public readonly bool $providerAnswered,
        string $message,
        ?Throwable $previous,
    ) {
        parent::__construct($message, previous: $previous);
    }

    public static function providerSilent(string $provider, Throwable $previous): self
    {
        return new self($provider, false, "The {$provider} refund got no answer from the provider; it may have been carried out.", $previous);
    }

    /**
     * #749: an earlier attempt at this very refund has no recorded outcome, so the provider is not asked again
     * (this call asked nothing). A person looks at the provider's dashboard and settles it first.
     */
    public static function heldForReview(): self
    {
        return new self(null, false, 'An earlier attempt at this refund has no recorded outcome; the provider was not asked again.', null);
    }

    public static function notRecorded(Throwable $previous): self
    {
        return new self(null, true, 'The refund was sent to the provider but could not be recorded; the money may have moved.', $previous);
    }
}
