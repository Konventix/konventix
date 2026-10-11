<?php

declare(strict_types=1);

namespace Konventix\Commerce\Data;

use Spatie\LaravelData\Attributes\DataCollectionOf;
use Spatie\LaravelData\Attributes\Validation\ArrayType;
use Spatie\LaravelData\Attributes\Validation\BooleanType;
use Spatie\LaravelData\Attributes\Validation\Max;
use Spatie\LaravelData\Attributes\Validation\Nullable;
use Spatie\LaravelData\Data;

/**
 * The console forms that only decide about product stock (#190): the manual
 * "cancel reversed order" dialog and the order page's "Return to stock".
 * `stockReleases` are the lines the operator says were not handed out yet;
 * `handedOut` (return-to-stock only) says the rest was handed out, which
 * clears the order's "stock not released" note.
 *
 * Inbound only, so no `#[TypeScript]`.
 */
final class StockReleaseRequestData extends Data
{
    public function __construct(
        /** @var list<StockReleaseSelectionData>|null */
        #[Nullable, ArrayType, Max(100), DataCollectionOf(StockReleaseSelectionData::class)]
        public readonly ?array $stockReleases = [],

        #[Nullable, BooleanType]
        public readonly ?bool $handedOut = false,
    ) {}

    /**
     * @return list<StockReleaseSelectionData>
     */
    public function selection(): array
    {
        return $this->stockReleases ?? [];
    }
}
