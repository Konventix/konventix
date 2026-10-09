<?php

declare(strict_types=1);

namespace Konventix\Platform\Features;

use Konventix\Platform\Models\Brand;

/**
 * The settings cards modules contribute to the brand edit page, registered
 * at boot through `ModuleServiceProvider::registerBrandSettingsCards()`.
 * The brand edit page is the only reader.
 */
final class BrandSettingsCardRegistry
{
    /** @var list<BrandSettingsCard> */
    private array $cards = [];

    public function register(BrandSettingsCard ...$cards): void
    {
        foreach ($cards as $card) {
            $this->cards[] = $card;
        }
    }

    /**
     * The cards this brand's viewer may see, as the page's props.
     *
     * @return list<array{component: string, props: array<string, mixed>}>
     */
    public function for(Brand $brand): array
    {
        $visible = [];

        foreach ($this->cards as $card) {
            $props = ($card->props)($brand);

            if ($props !== null) {
                $visible[] = ['component' => $card->component, 'props' => $props];
            }
        }

        return $visible;
    }
}
