<?php

declare(strict_types=1);

namespace Konventix\Messaging\Data;

use Spatie\LaravelData\Attributes\Validation\ArrayType;
use Spatie\LaravelData\Attributes\Validation\Max;
use Spatie\LaravelData\Attributes\Validation\Present;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * One slot of `PUT /admin/notifications/on-call/pattern`. Only the shape is
 * validated here; the weekday range, the times and the accounts are
 * `SaveOnCallPattern`'s questions.
 */
#[TypeScript]
final class OnCallSlotInputData extends Data
{
    /**
     * @param  list<string>  $userIds
     */
    public function __construct(
        public readonly int $weekday,
        public readonly string $startsAt,
        public readonly string $endsAt,
        #[Present, ArrayType, Max(200)]
        public readonly array $userIds,
    ) {}

    /**
     * @return array<string, list<string>>
     */
    public static function rules(): array
    {
        return [
            'startsAt' => ['string', 'max:8'],
            'endsAt' => ['string', 'max:8'],
            'userIds.*' => ['string', 'ulid'],
        ];
    }
}
