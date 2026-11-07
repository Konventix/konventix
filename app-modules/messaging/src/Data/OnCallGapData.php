<?php

declare(strict_types=1);

namespace Konventix\Messaging\Data;

use Carbon\CarbonImmutable;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * A stretch of the coming days nobody is on call, on the roster's clock.
 */
#[TypeScript]
final class OnCallGapData extends Data
{
    public function __construct(
        public readonly string $startsAt,
        public readonly string $endsAt,
    ) {}

    /**
     * @param  list<array{0: CarbonImmutable, 1: CarbonImmutable}>  $gaps  `OnCallPlan::gaps()`
     * @return list<array<string, mixed>>
     */
    public static function ofGaps(array $gaps, string $zone): array
    {
        $rows = [];

        foreach ($gaps as $gap) {
            $rows[] = (new self($gap[0]->setTimezone($zone)->toIso8601String(), $gap[1]->setTimezone($zone)->toIso8601String()))->toArray();
        }

        return $rows;
    }
}
