<?php

declare(strict_types=1);

namespace Konventix\Identity\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * A role the viewer may give the person on the account page (#800): the role's
 * id, its display name and the brand (or "Operator") it belongs to.
 */
#[TypeScript]
final class UserRoleOptionData extends Data
{
    public function __construct(
        public readonly string $id,
        public readonly string $name,
        public readonly string $brand,
    ) {}
}
