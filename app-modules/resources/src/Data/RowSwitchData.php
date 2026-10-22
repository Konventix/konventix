<?php

declare(strict_types=1);

namespace Konventix\Resources\Data;

use Spatie\LaravelData\Attributes\DataCollectionOf;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * The props of `seating/RowSwitch`, the buyer's "Change row" (ADR-0090 point
 * 6, design §7.3/§7.4, D-RES-10): the row the ticket holds, the completely
 * empty rows of the type's size range it may switch to, and the published
 * plans to show them on. `mayChange` is false — with `refusal` saying why —
 * before the registration is confirmed (its tickets exist) and once the event
 * has started; the organiser can still move the row then. The switch never
 * changes the price.
 */
#[TypeScript]
final class RowSwitchData extends Data
{
    /**
     * @param  list<RowTargetData>  $targets
     * @param  list<PlanViewData>  $plans
     * @param  list<CategoryData>  $categories
     */
    public function __construct(
        public readonly string $registrationId,
        public readonly SeatClaimData $claim,
        public readonly ?RowTargetData $currentRow,
        public readonly int $people,
        public readonly ?string $groupName,
        public readonly bool $mayChange,
        public readonly ?string $refusal,
        /** @var list<RowTargetData> */
        #[DataCollectionOf(RowTargetData::class)]
        public readonly array $targets,
        /** @var list<PlanViewData> */
        #[DataCollectionOf(PlanViewData::class)]
        public readonly array $plans,
        /** @var list<CategoryData> */
        #[DataCollectionOf(CategoryData::class)]
        public readonly array $categories,
    ) {}
}
