<?php

declare(strict_types=1);

namespace Konventix\Resources\Data;

use Spatie\LaravelData\Attributes\DataCollectionOf;
use Spatie\LaravelData\Data;

/**
 * The rows an organiser may move a row ticket to (#613, #739).
 */
final class RowTargetsData extends Data
{
    /**
     * @param  list<RowTargetData>  $rows
     */
    public function __construct(
        #[DataCollectionOf(RowTargetData::class)]
        public readonly array $rows,
    ) {}
}
