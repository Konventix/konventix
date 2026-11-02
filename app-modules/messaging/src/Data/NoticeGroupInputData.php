<?php

declare(strict_types=1);

namespace Konventix\Messaging\Data;

use Spatie\LaravelData\Attributes\Validation\ArrayType;
use Spatie\LaravelData\Attributes\Validation\Max;
use Spatie\LaravelData\Attributes\Validation\Present;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * The body of creating or saving a notice group: the name and the whole
 * member list. Only the shape is validated here; whether the ids are
 * accounts is the writer's question.
 */
#[TypeScript]
final class NoticeGroupInputData extends Data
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
