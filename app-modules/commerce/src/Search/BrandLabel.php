<?php

declare(strict_types=1);

namespace Konventix\Commerce\Search;

use Konventix\Platform\Operators\ConsoleScope;

/**
 * The brand a hit belongs to, named only when the person's reach holds more
 * than one brand, as the event source does. The console lists name the brand
 * in a column; a search row has a single subtitle.
 */
final class BrandLabel
{
    /**
     * @param  list<string|null>  $parts  the row's own subtitle parts, empty ones dropped
     */
    public static function subtitle(array $parts, string $brandId): ?string
    {
        $brands = app(ConsoleScope::class)->brandNames();

        if (count($brands) > 1 && isset($brands[$brandId])) {
            $parts[] = $brands[$brandId];
        }

        $joined = implode(' · ', array_filter($parts, static fn (?string $part): bool => $part !== null && $part !== ''));

        return $joined === '' ? null : $joined;
    }
}
