<?php

declare(strict_types=1);

namespace Konventix\Commerce\Data;

use Konventix\Commerce\Orders\BulkCancelOutcome;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/** What a bulk "cancel unpaid orders" run did, flashed to the dialog that started it (#359). */
#[TypeScript]
final class BulkCancelOutcomeData extends Data
{
    /**
     * @param  list<BulkCancelItemData>  $items
     */
    public function __construct(
        public readonly int $cancelled,
        public readonly int $skipped,
        public readonly array $items,
    ) {}

    /** `of*`, never `from*` (.ai/rules/data.md). */
    public static function ofOutcome(BulkCancelOutcome $outcome): self
    {
        $items = [];

        foreach ($outcome->items as $item) {
            $items[] = new BulkCancelItemData($item['orderId'], $item['reference'], $item['cancelled'], $item['reason']);
        }

        return new self($outcome->cancelledCount(), $outcome->skippedCount(), $items);
    }
}
