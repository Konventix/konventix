<?php

declare(strict_types=1);

namespace Konventix\Platform\Data;

use Konventix\Platform\Dashboard\DashboardCard;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * A dashboard card as the page renders it (#503): the registered component,
 * the zone, the data endpoint as a relative URL, and whether it refreshes
 * while an event runs.
 */
#[TypeScript]
final class DashboardCardData extends Data
{
    public function __construct(
        public readonly string $key,
        public readonly string $module,
        public readonly string $zone,
        public readonly string $component,
        public readonly string $url,
        public readonly bool $live,
    ) {}

    public static function ofCard(DashboardCard $card): self
    {
        return new self(
            key: $card->key,
            module: $card->module,
            zone: $card->zone,
            component: $card->component,
            url: route($card->endpoint, absolute: false),
            live: $card->isLive(),
        );
    }

    /**
     * @param  list<DashboardCard>  $cards
     * @return list<self>
     */
    public static function listOf(array $cards): array
    {
        return array_map(self::ofCard(...), $cards);
    }
}
