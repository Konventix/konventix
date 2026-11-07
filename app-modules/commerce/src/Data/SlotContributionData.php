<?php

declare(strict_types=1);

namespace Konventix\Commerce\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * What a page renders of another module's slot contribution (ADR-0003): the
 * module, the component to mount and its props. The registry's ordering and
 * activation bookkeeping (`order`, `feature`) stay behind.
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
     * @param  iterable<array{module: string, component: string, props: array<string, mixed>}>  $entries  `SlotRegistry::for()`'s answer
     * @return list<self>
     */
    public static function ofEntries(iterable $entries): array
    {
        $rows = [];

        foreach ($entries as $entry) {
            $rows[] = new self($entry['module'], $entry['component'], $entry['props']);
        }

        return $rows;
    }
}
