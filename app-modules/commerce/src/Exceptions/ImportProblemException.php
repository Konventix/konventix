<?php

declare(strict_types=1);

namespace Konventix\Commerce\Exceptions;

use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * An order-import refusal with a machine code: the HTTP status plus a
 * `problemCode`, the property `BatchRunner` and Extensibility's
 * `ProblemRenderer` read by name (Commerce may not name ApiProblem).
 */
final class ImportProblemException extends HttpException
{
    public readonly string $problemCode;

    private function __construct(int $status, string $code, string $message)
    {
        parent::__construct($status, $message);
        $this->problemCode = $code;
    }

    public static function registrationNotImported(string $reference): self
    {
        return new self(422, 'registration_not_imported', "The registration [{$reference}] has not been imported yet.");
    }

    public static function grossMismatch(string $expected, string $computed): self
    {
        return new self(422, 'gross_mismatch', "The computed gross {$computed} differs from the expected gross {$expected}.");
    }

    public static function registrationAlreadySettled(string $reference): self
    {
        return new self(409, 'registration_already_settled', "The registration [{$reference}] already belongs to another imported order.");
    }
}
