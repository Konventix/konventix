<?php

declare(strict_types=1);

namespace Konventix\Messaging\Data;

use Spatie\LaravelData\Attributes\DataCollectionOf;
use Spatie\LaravelData\Data;

/**
 * The payload of `messaging.notice-summary` (D-NTF-07): Messaging's own daily
 * summary for a notice type that brings no `NoticeSummary` of its own —
 * how many notices of the type were recorded, one line each with its link.
 * A type that wants more (D-NTF-08's checkout summary) ships a builder.
 */
final class NoticeSummaryData extends Data
{
    /**
     * @param  list<DigestItemData>  $items
     */
    public function __construct(
        public readonly string $typeLabel,
        public readonly int $count,
        #[DataCollectionOf(DigestItemData::class)]
        public readonly array $items,
    ) {}
}
