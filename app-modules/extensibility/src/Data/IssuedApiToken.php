<?php

declare(strict_types=1);

namespace Konventix\Extensibility\Data;

use Konventix\Extensibility\Models\ApiToken;
use SensitiveParameter;

/** The one moment the plain secret exists outside the caller's hands. */
final readonly class IssuedApiToken
{
    public function __construct(
        public ApiToken $token,
        #[SensitiveParameter] public string $secret,
    ) {}
}
