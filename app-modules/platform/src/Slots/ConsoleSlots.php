<?php

declare(strict_types=1);

namespace Konventix\Platform\Slots;

use Konventix\Platform\Brands\BrandContext;
use Konventix\Platform\Operators\ConsoleScope;

/**
 * A console page asks the UI slots of its host module for their
 * contributions (ADR-0003 enforcement point 3) with the brand of the row it
 * shows in context. The operator admin host resolves no ambient brand
 * (ADR-0029), and `SlotRegistry` gates a module on the ambient one — so every
 * gateable module's contribution would be hidden there whatever the brand
 * had switched on. This is the call the Registration and Competition pages
 * write by hand (`registration.admin.show`, `competition.admin.edit`),
 * once: the brand of the row, found in the console scope (a brand outside it
 * reads as no brand and so as no contribution), the registry asked inside it,
 * and each entry cut down to what the page receives — module, component,
 * props.
 *
 * **A contribution may withdraw for this viewer.** Props that say
 * `available: false` mean the contribution looked at who is asking and has
 * nothing to show them — Resources' seat locator for a desk account without
 * `view-resources` (F3c). Such an entry is dropped here, so a host that offers
 * an action only when a panel exists (a "Show seats" button) never offers a
 * dead one, and the page carries nothing that renders nothing. An entry whose
 * props do not say so is kept, whatever else they hold.
 *
 * Not a singleton: it holds the request's scoped `BrandContext`.
 */
final class ConsoleSlots
{
    public function __construct(
        private readonly SlotRegistry $slots,
        private readonly ConsoleScope $scope,
        private readonly BrandContext $brands,
    ) {}

    /**
     * @param  array<string, mixed>  $context  plain data (ids and scalars): the registry memoises on it
     * @return list<array{module: string, component: string, props: array<string, mixed>}>
     */
    public function for(string $slot, string $brandId, array $context = []): array
    {
        $brand = $this->scope->brand($brandId);

        if ($brand === null) {
            return [];
        }

        return array_values($this->brands->withBrand(
            $brand,
            fn (): array => $this->slots->for($slot, $context)
                ->reject(fn (array $entry): bool => ($entry['props']['available'] ?? true) === false)
                ->map(fn (array $entry): array => [
                    'module' => $entry['module'],
                    'component' => $entry['component'],
                    'props' => $entry['props'],
                ])
                ->all(),
        ));
    }
}
