<?php

declare(strict_types=1);

namespace Konventix\Messaging\Data;

use Spatie\LaravelData\Attributes\Validation\ArrayType;
use Spatie\LaravelData\Attributes\Validation\Max;
use Spatie\LaravelData\Attributes\Validation\Present;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * The body of adding an on-call exception. `startsAt` and `endsAt` are what
 * the operator typed, `YYYY-MM-DDTHH:MM` on the roster's clock; the
 * controller turns them into instants. No `userIds` is an explicit gap.
 */
#[TypeScript]
final class OnCallOverrideInputData extends Data
{
    /**
     * @param  list<string>  $userIds
     */
    public function __construct(
        public readonly string $startsAt,
        public readonly string $endsAt,
        #[Present, ArrayType, Max(200)]
        public readonly array $userIds,
        public readonly ?string $note = null,
    ) {}

    /**
     * @return array<string, list<string>>
     */
    public static function rules(): array
    {
        return [
            'startsAt' => ['required', 'date_format:Y-m-d\TH:i'],
            'endsAt' => ['required', 'date_format:Y-m-d\TH:i'],
            'userIds.*' => ['string', 'ulid'],
            'note' => ['nullable', 'string', 'max:255'],
        ];
    }
}
