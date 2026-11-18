<?php

declare(strict_types=1);

namespace Konventix\Identity\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * A role an account holds, with the name of the brand it holds it in.
 */
#[TypeScript]
final class UserRoleLineData extends Data
{
    public function __construct(
        public readonly string $name,
        public readonly string $brand,
        /** #800: the role's id, to take it away on the account page. */
        public readonly string $id,
    ) {}

    /**
     * @param  array<int, array{id: string, name: string, brandId: string}>  $roles  `UserConsoleReader::roles()`
     * @param  array<string, string>  $brandNames  brand names by id
     * @return list<array<string, mixed>>
     */
    public static function ofRoles(array $roles, array $brandNames): array
    {
        $rows = [];

        foreach ($roles as $role) {
            $rows[] = (new self($role['name'], $brandNames[$role['brandId']] ?? $role['brandId'], $role['id']))->toArray();
        }

        return $rows;
    }
}
