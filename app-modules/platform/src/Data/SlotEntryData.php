<?php

declare(strict_types=1);

namespace Konventix\Platform\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\LiteralTypeScriptType;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * One module's contribution to a UI slot on a page (ADR-0003 point 3): the
 * Vue component's name and its prop bag. The bag is the contributing module's
 * own and the page does not look inside it.
 */
#[TypeScript]
final class SlotEntryData extends Data
{
    public function __construct(
        public readonly string $module,
        public readonly string $component,
        /** @var array<string, mixed> */
        #[LiteralTypeScriptType('Record<string, unknown>')]
        public readonly array $props,
    ) {}

    /**
     * @param  iterable<array{module: string, component: string, props: array<string, mixed>}>  $entries  what `SlotRegistry::for()` returns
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
