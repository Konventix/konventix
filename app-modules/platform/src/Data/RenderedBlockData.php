<?php

declare(strict_types=1);

namespace Konventix\Platform\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * One block of a public page as the page receives it: a key for the list, the
 * module-qualified Vue component to mount and its resolved props
 * (`BlockCompositionRenderer`).
 */
#[TypeScript]
final class RenderedBlockData extends Data
{
    /**
     * @param  array<string, mixed>  $props
     */
    public function __construct(
        public readonly string $key,
        public readonly string $component,
        public readonly array $props,
    ) {}

    /**
     * @param  list<array{key: string, component: string, props: array<string, mixed>}>  $blocks  `StaticPageRenderer::render()`
     * @return list<array<string, mixed>>
     */
    public static function ofRendered(array $blocks): array
    {
        $rows = [];

        foreach ($blocks as $block) {
            $rows[] = (new self($block['key'], $block['component'], $block['props']))->toArray();
        }

        return $rows;
    }
}
