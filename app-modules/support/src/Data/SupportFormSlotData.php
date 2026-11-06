<?php

declare(strict_types=1);

namespace Konventix\Support\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * One contribution another module made to `support.form.before`, shown above
 * the report form: the component's name and the props the slot resolved for
 * it. The module that owns it stays out of the answer; the dialog renders it
 * without knowing what it is (ADR-0004).
 */
#[TypeScript]
final class SupportFormSlotData extends Data
{
    /**
     * @param  array<string, mixed>  $props
     */
    public function __construct(
        public readonly string $component,
        public readonly array $props,
    ) {}

    /**
     * @param  iterable<array{component: string, props: array<string, mixed>}>  $entries
     * @return list<self>
     */
    public static function ofEntries(iterable $entries): array
    {
        $slots = [];

        foreach ($entries as $entry) {
            $slots[] = new self($entry['component'], $entry['props']);
        }

        return $slots;
    }
}
