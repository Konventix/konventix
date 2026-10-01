<?php

declare(strict_types=1);

namespace Konventix\Extensibility\Http\Problems;

use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * A refusal the token API answers as Problem Details (RFC 9457). Rendering
 * lives with the exception handler; the machine-readable code is
 * `problemCode` because `Exception::$code` is an int.
 */
final class ApiProblem extends HttpException
{
    /**
     * @param  array<string, list<string>>  $errors
     * @param  array<string, string>  $headers
     */
    public function __construct(
        int $status,
        public readonly string $problemCode,
        string $detail,
        public readonly array $errors = [],
        array $headers = [],
    ) {
        parent::__construct($status, $detail, null, $headers);
    }
}
