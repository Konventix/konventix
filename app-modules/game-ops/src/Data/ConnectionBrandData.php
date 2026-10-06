<?php

declare(strict_types=1);

namespace Konventix\GameOps\Data;

use Spatie\LaravelData\Attributes\DataCollectionOf;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * A brand on the connections page with its two cards, Spawnpoint first.
 */
#[TypeScript]
final class ConnectionBrandData extends Data
{
    /**
     * @param  array<int, ConnectionCardData>  $cards
     */
    public function __construct(
        public readonly string $id,
        public readonly string $name,
        #[DataCollectionOf(ConnectionCardData::class)]
        public readonly array $cards,
    ) {}
}
