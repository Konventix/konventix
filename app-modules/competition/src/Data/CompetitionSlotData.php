<?php

declare(strict_types=1);

namespace Konventix\Competition\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * One contribution another module made to a competition slot (the editor's
 * header, the chat tab): the module that owns the component, the component's
 * name and the props the slot resolved for it. The page renders it without
 * knowing what it is (ADR-0003).
 */
#[TypeScript]
final class CompetitionSlotData extends Data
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
     * The registry's active contributions to a slot, in its order.
     *
     * @param  iterable<array{module: string, component: string, props: array<string, mixed>}>  $entries
     * @return list<self>
     */
    public static function ofEntries(iterable $entries): array
    {
        $slots = [];

        foreach ($entries as $entry) {
            $slots[] = new self($entry['module'], $entry['component'], $entry['props']);
        }

        return $slots;
    }
}
