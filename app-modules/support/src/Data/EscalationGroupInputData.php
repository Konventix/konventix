<?php

declare(strict_types=1);

namespace Konventix\Support\Data;

use Spatie\LaravelData\Attributes\Validation\ArrayType;
use Spatie\LaravelData\Attributes\Validation\Max;
use Spatie\LaravelData\Attributes\Validation\Present;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * The body of the group routes (#495). Only the shape is validated here; an
 * empty or taken name and whether the ids are accounts are
 * `SaveEscalationGroup`'s questions.
 */
#[TypeScript]
final class EscalationGroupInputData extends Data
{
    /**
     * @param  list<string>  $userIds
     */
    public function __construct(
        #[Max(100)]
        public readonly string $name,
        #[Present, ArrayType, Max(200)]
        public readonly array $userIds,
    ) {}

    /**
     * @return array<string, list<string>>
     */
    public static function rules(): array
    {
        return ['userIds.*' => ['string', 'ulid']];
    }
}
