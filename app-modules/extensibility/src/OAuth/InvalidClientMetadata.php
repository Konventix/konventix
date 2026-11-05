<?php

declare(strict_types=1);

namespace Konventix\Extensibility\OAuth;

use RuntimeException;

/** A dynamic registration the server refuses, with its RFC 7591 error code. */
final class InvalidClientMetadata extends RuntimeException
{
    public function __construct(public readonly string $error, string $description, public readonly int $status = 400)
    {
        parent::__construct($description);
    }
}
