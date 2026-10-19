<?php

declare(strict_types=1);

namespace Konventix\Identity\Data;

use Konventix\Identity\Enums\ValueSource;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * One write-only credential field on a console settings page — whether, never
 * what (ADR-0058's rule): the field's name, whether it is a secret, and where
 * the value in force comes from. Shared by the sign-in providers (#533) and
 * the console OIDC settings (sub-project B).
 */
#[TypeScript]
final class CredentialFieldData extends Data
{
    public function __construct(
        public readonly string $field,
        public readonly bool $secret,
        public readonly ValueSource $source,
    ) {}
}
