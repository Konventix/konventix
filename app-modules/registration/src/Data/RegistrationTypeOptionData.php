<?php

declare(strict_types=1);

namespace Konventix\Registration\Data;

use Konventix\Registration\Models\RegistrationType;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * A registration type by id and name, for the places that only list them.
 */
#[TypeScript]
final class RegistrationTypeOptionData extends Data
{
    public function __construct(
        public readonly string $id,
        public readonly string $name,
    ) {}

    /**
     * @param  iterable<RegistrationType>  $types
     * @return list<self>
     */
    public static function ofTypes(iterable $types): array
    {
        $rows = [];

        foreach ($types as $type) {
            $rows[] = new self((string) $type->getKey(), $type->name);
        }

        return $rows;
    }
}
