<?php

declare(strict_types=1);

namespace Konventix\GameOps\Data;

use Illuminate\Support\Collection;
use Konventix\GameOps\Enums\ConnectionKind;
use Konventix\GameOps\Models\GameOpsConnection;
use Konventix\Platform\Models\Brand;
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

    /**
     * The brands of the page in the order given, each with a card per
     * connection kind: its stored connection, or an empty card.
     *
     * @param  iterable<Brand>  $brands
     * @param  Collection<string, GameOpsConnection>  $byBrandAndKind  keyed `<brand id>|<kind>`
     * @return list<self>
     */
    public static function ofBrands(iterable $brands, Collection $byBrandAndKind): array
    {
        $rows = [];

        foreach ($brands as $brand) {
            $brandId = (string) $brand->getKey();

            $rows[] = new self(
                id: $brandId,
                name: $brand->name,
                cards: array_map(
                    static fn (ConnectionKind $kind): ConnectionCardData => ConnectionCardData::ofConnection(
                        $brandId,
                        $brand->name,
                        $kind,
                        $byBrandAndKind->get($brandId.'|'.$kind->value),
                    ),
                    ConnectionKind::cases(),
                ),
            );
        }

        return $rows;
    }
}
