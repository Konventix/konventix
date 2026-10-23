<?php

declare(strict_types=1);

namespace Konventix\Admission\Exceptions;

use RuntimeException;

/**
 * A self-service holder change refused because the event is over
 * (D-ADM-10, ADR-0092): thrown by `AssignHolder` and `UnassignHolder` for the
 * buyer, by `IssueAdmissionClaimLink` and by `ClaimAdmission`, through
 * `Support\EventClosing::refuseSelfService()`. The event is over once it was
 * concluded, archived or cancelled; the end date and the import marker do not
 * count.
 *
 * The ticket manager's controllers show the message as a form error, as for
 * `AdmissionLockedException`; the claim route answers its usual 410, which
 * tells the bearer of a forwarded link nothing about the booking
 * (`ClaimController`). The operator and system paths never raise it.
 */
final class EventClosedException extends RuntimeException
{
    public static function selfService(): self
    {
        return new self(__('This event is over, so its tickets can no longer change hands.'));
    }
}
