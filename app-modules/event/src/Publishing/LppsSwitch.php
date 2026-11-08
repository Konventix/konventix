<?php

declare(strict_types=1);

namespace Konventix\Event\Publishing;

use Konventix\Event\Models\LppsBrandSettings;
use Konventix\Platform\Caching\BrandCache;

/**
 * Whether a brand publishes the LAN Party Publishing document (D-PUB-02,
 * #757). Asked on every page of a brand host (the discovery link in the
 * head), by the endpoint and by the event edit page, so the answer is held in
 * the brand's cache under a plain key (one read on a warm request, no scope
 * version of its own): `SaveLppsBrandSettings` moves the whole brand version,
 * which moves it with the switch.
 */
final class LppsSwitch
{
    public function __construct(private readonly BrandCache $cache) {}

    public function enabled(string $brandId): bool
    {
        /** @var array{enabled: bool} $entry */
        $entry = $this->cache->remember($brandId, 'lpps-switch', static fn (): array => [
            'enabled' => LppsBrandSettings::forBrand($brandId)->enabled,
        ], 300);

        return $entry['enabled'];
    }
}
