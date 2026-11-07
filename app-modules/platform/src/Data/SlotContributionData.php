<?php

declare(strict_types=1);

namespace Konventix\Platform\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * One module's contribution to a UI slot as a page receives it: the Vue
 * component to mount and its resolved props. The registry's ordering and
 * feature fields stay behind.
 */
#[TypeScript]
final class SlotContributionData extends Data
{
    /**
     * @param  array<string, mixed>  $props
     */
    public function __construct(
        public readonly string $module,
        public readonly string $component,
        public readonly array $props,
    ) {}

    /**
     * Keys are kept as the registry sorted them, so the wire shape does not
     * change.
     *
     * @param  iterable<int, array{module: string, component: string, props: array<string, mixed>}>  $entries  `SlotRegistry::for()`
     * @return array<int, array<string, mixed>>
     */
    public static function ofEntries(iterable $entries): array
    {
        $rows = [];

        foreach ($entries as $key => $entry) {
            $rows[$key] = (new self($entry['module'], $entry['component'], $entry['props']))->toArray();
        }

        return $rows;
    }
}
