<?php

declare(strict_types=1);

namespace Konventix\Messaging\Data;

use Spatie\LaravelData\Attributes\Validation\ArrayType;
use Spatie\LaravelData\Attributes\Validation\Max;
use Spatie\LaravelData\Attributes\Validation\Min;
use Spatie\LaravelData\Attributes\Validation\Present;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * One stage of `PUT /admin/notifications/chains/{type}`. Only the shape is
 * validated here; the delay range, the accounts, groups, roles and brands
 * are `SaveNoticeChain`'s questions.
 */
#[TypeScript]
final class ChainStageInputData extends Data
{
    /**
     * @param  list<string>  $userIds
     * @param  list<string>|null  $groupIds  omitted or null means none: an empty list would fail `required`
     * @param  list<string>|null  $roleKeys
     * @param  list<string>|null  $brandIds  null: every brand of the operator
     */
    public function __construct(
        #[Min(0), Max(1000000)]
        public readonly int $delayMinutes,
        public readonly bool $pauseAtNight,
        #[Present, ArrayType, Max(200)]
        public readonly array $userIds,
        #[ArrayType, Max(50)]
        public readonly ?array $groupIds = null,
        #[ArrayType, Max(50)]
        public readonly ?array $roleKeys = null,
        #[ArrayType, Max(100)]
        public readonly ?array $brandIds = null,
        public readonly bool $includesOnCall = false,
    ) {}

    /**
     * @return array<string, list<string>>
     */
    public static function rules(): array
    {
        return [
            'userIds.*' => ['string', 'ulid'],
            'groupIds.*' => ['string', 'ulid'],
            'roleKeys.*' => ['string', 'max:300', 'regex:/^(default|name):.+$/'],
            'brandIds.*' => ['string', 'ulid'],
        ];
    }
}
