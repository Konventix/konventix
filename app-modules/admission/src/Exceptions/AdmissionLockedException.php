<?php

declare(strict_types=1);

namespace Konventix\Admission\Exceptions;

use RuntimeException;

/**
 * A holder change refused because another module holds the ticket
 * (D-ADM-08, ADR-0085) — thrown by `AssignHolder`, `UnassignHolder`,
 * `ClaimAdmission` and `IssueAdmissionClaimLink` through
 * `Support\AdmissionLocks::refuseHolderChange()`. The message names what
 * holds it, in the origin's own words (`admission_locks.label`), so the
 * manager learns why without Admission knowing what a competition is.
 *
 * The ticket manager's controllers show the message as a form error; the
 * claim route answers its usual 410, which tells the bearer of a forwarded
 * link nothing about the booking (`ClaimController`).
 */
final class AdmissionLockedException extends RuntimeException
{
    /**
     * @param  list<string>  $labels  what holds the ticket, oldest lock first
     */
    public function __construct(string $message, public readonly array $labels)
    {
        parent::__construct($message);
    }

    /**
     * @param  list<string>  $labels
     */
    public static function holderChange(array $labels): self
    {
        return new self(
            __('This ticket is locked by :labels, so its holder cannot change.', ['labels' => implode(', ', $labels)]),
            $labels,
        );
    }
}
