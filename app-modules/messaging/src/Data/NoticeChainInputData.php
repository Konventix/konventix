<?php

declare(strict_types=1);

namespace Konventix\Messaging\Data;

use Konventix\Messaging\Notices\NoticeDelivery;
use Spatie\LaravelData\Attributes\DataCollectionOf;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * The body of saving one notice type's chain: the delivery mode (D-NTF-05)
 * and the stages as a whole list — the position is the order.
 */
#[TypeScript]
final class NoticeChainInputData extends Data
{
    /**
     * @param  list<ChainStageInputData>  $stages
     */
    public function __construct(
        public readonly NoticeDelivery $delivery,
        #[DataCollectionOf(ChainStageInputData::class)]
        public readonly array $stages,
    ) {}
}
