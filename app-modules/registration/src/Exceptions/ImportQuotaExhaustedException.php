<?php

declare(strict_types=1);

namespace Konventix\Registration\Exceptions;

use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;

/**
 * An import item the type's quota has no room for. A 422 with the machine
 * code `quota_exhausted`, carried as `problemCode` (the property
 * `BatchRunner` reads; Registration may not name Extensibility's ApiProblem).
 */
final class ImportQuotaExhaustedException extends UnprocessableEntityHttpException
{
    public readonly string $problemCode;

    public function __construct(string $message)
    {
        parent::__construct($message);
        $this->problemCode = 'quota_exhausted';
    }
}
