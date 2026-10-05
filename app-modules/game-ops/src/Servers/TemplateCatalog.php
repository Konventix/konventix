<?php

declare(strict_types=1);

namespace Konventix\GameOps\Servers;

use Konventix\GameOps\Data\TemplateOptionData;
use Konventix\GameOps\Sessions\BrandConnections;
use RuntimeException;

/**
 * The templates the console shows for a brand (spec §11): the mode editor's
 * picker and the Spawnpoint connection card's list. The brand's Spawnpoint
 * connection's `templates()`, through the driver's ten-minute cache. Null
 * when the brand has no Spawnpoint connection or Spawnpoint does not
 * answer; the editor then keeps a free-text field and the card says so, so
 * a missing or failing connection never blocks the console (and never
 * becomes a 500).
 *
 * Template names are not secrets, so the capability that opened the page is
 * enough; the connection itself is never shown.
 */
final class TemplateCatalog
{
    public function __construct(private readonly ServerProviderResolver $providers) {}

    /**
     * @return list<TemplateOptionData>|null
     */
    public function forBrand(string $brandId): ?array
    {
        $connection = BrandConnections::spawnpoint($brandId);

        if ($connection === null) {
            return null;
        }

        try {
            return array_map(
                TemplateOptionData::ofInfo(...),
                $this->providers->for($connection)->templates($connection),
            );
        } catch (RuntimeException) {
            return null;
        }
    }
}
