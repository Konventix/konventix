<?php

declare(strict_types=1);

namespace Konventix\GameOps\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * The answer of "Test connection" (spec §11). `outcome` is one of `ok`,
 * `misconfigured` (credentials, scope, template), `unreachable`
 * (network, 5xx, timeout) or `error` (an answer GameOps does not
 * understand). `message` is safe to show: it is built from status codes
 * and problem names only.
 */
#[TypeScript]
final class ConnectionTestData extends Data
{
    public function __construct(
        public readonly bool $ok,
        public readonly string $outcome,
        public readonly string $message,
        public readonly ?string $testedAt,
    ) {}
}
