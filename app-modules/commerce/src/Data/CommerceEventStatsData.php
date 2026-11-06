<?php

declare(strict_types=1);

namespace Konventix\Commerce\Data;

use Spatie\LaravelData\Attributes\DataCollectionOf;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * The money numbers of one event (#92, #744), per currency, never added across
 * currencies: what was paid and refunded, what is still owed by transfer or at
 * the door, and what a reversal took back. The console's revenue card and
 * `GET /v1/brands/{brand}/events/{event}/commerce-stats` read the same
 * `Orders\EventCommerceStats`.
 */
#[TypeScript]
final class CommerceEventStatsData extends Data
{
    public function __construct(
        /** @var list<CommerceEventPaidData> */
        #[DataCollectionOf(CommerceEventPaidData::class)]
        public readonly array $paid,
        /** @var list<CommerceEventOpenData> */
        #[DataCollectionOf(CommerceEventOpenData::class)]
        public readonly array $open,
        /** @var list<CommerceEventReversedData> */
        #[DataCollectionOf(CommerceEventReversedData::class)]
        public readonly array $reversed,
    ) {}
}
