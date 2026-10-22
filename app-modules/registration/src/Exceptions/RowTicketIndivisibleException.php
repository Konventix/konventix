<?php

declare(strict_types=1);

namespace Konventix\Registration\Exceptions;

use RuntimeException;

/**
 * A row ticket is cancelled whole, never in part (#611, D-REG-30, ADR-0090):
 * "the row has the admissions in it". Thrown by `ReduceRegistrationQuantity`
 * and `AmendRegistration` for a registration of a row type; the console
 * shows the message on the dialog that asked. `REASON` is the stable key
 * (`row_ticket_indivisible`) for anything that must tell the case apart
 * without reading the sentence.
 */
final class RowTicketIndivisibleException extends RuntimeException
{
    public const string REASON = 'row_ticket_indivisible';

    public static function forReduction(string $registrationId): self
    {
        return new self(__(
            'Registration :id is a row ticket; it cannot be reduced — cancel it whole instead.',
            ['id' => $registrationId],
        ));
    }

    public static function forAmendment(string $registrationId): self
    {
        return new self(__(
            'Registration :id is a row ticket; it cannot be amended.',
            ['id' => $registrationId],
        ));
    }

    public function reason(): string
    {
        return self::REASON;
    }
}
