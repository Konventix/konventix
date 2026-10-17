<?php

declare(strict_types=1);

namespace Konventix\Support\Data;

use Spatie\LaravelData\Attributes\Validation\ArrayType;
use Spatie\LaravelData\Attributes\Validation\Max;
use Spatie\LaravelData\Attributes\Validation\Min;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * One stage of `PUT /admin/support/escalation` (#464). Only the shape is
 * validated here; the delay range and whether the ids are accounts are
 * `SaveEscalationStages`' questions: stage one's delay is a range too (0 up).
 */
#[TypeScript]
final class EscalationStageInputData extends Data
{
    /**
     * @param  list<string>  $userIds
     */
    public function __construct(
        #[Min(0), Max(1000000)]
        public readonly int $delayMinutes,
        public readonly bool $pauseAtNight,
        #[ArrayType, Max(200)]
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
