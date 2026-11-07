<?php

declare(strict_types=1);

namespace Konventix\Registration\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * What a registration entitles its holder to, in the words its type declared
 * them (ADR-0005): the kind, the role and the quantity. Admission tokens are
 * Admission's and not part of it.
 */
#[TypeScript]
final class MyRegistrationGrantData extends Data
{
    public function __construct(
        public readonly string $kind,
        public readonly string $role,
        public readonly int $quantity,
    ) {}

    /**
     * @param  iterable<GrantData>  $grants
     * @return list<self>
     */
    public static function ofGrants(iterable $grants): array
    {
        $rows = [];

        foreach ($grants as $grant) {
            $rows[] = new self($grant->kind->value, $grant->role, $grant->quantity);
        }

        return $rows;
    }
}
