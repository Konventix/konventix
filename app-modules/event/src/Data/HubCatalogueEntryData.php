<?php

declare(strict_types=1);

namespace Konventix\Event\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\LiteralTypeScriptType;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * One card or link a module offers the live hub, as the layout form lists it.
 */
#[TypeScript]
final class HubCatalogueEntryData extends Data
{
    public function __construct(
        public readonly string $key,
        public readonly string $label,
        #[LiteralTypeScriptType("'card' | 'link'")]
        public readonly string $kind,
        public readonly string $module,
    ) {}

    /**
     * @param  iterable<array{key: string, label: string, kind: string, module: string}>  $entries  what `HubCatalogue::entries()` returns
     * @return list<self>
     */
    public static function ofEntries(iterable $entries): array
    {
        $rows = [];

        foreach ($entries as $entry) {
            $rows[] = new self($entry['key'], $entry['label'], $entry['kind'], $entry['module']);
        }

        return $rows;
    }
}
