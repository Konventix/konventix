<?php

declare(strict_types=1);

namespace Konventix\Platform\Blocks;

use Konventix\Platform\Brands\BrandConsoleReader;
use Konventix\Platform\Brands\BrandContext;
use Konventix\Platform\Data\Blocks\BlockEditorContextData;
use Konventix\Platform\Data\Blocks\BlockEditorEventData;
use Konventix\Platform\Enums\BlockEditorSurface;
use Konventix\Platform\Media\MediaLibrary;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Operators\ConsoleEventSources;
use Throwable;

/**
 * Builds the `context` the block composer hands its editors, on the static
 * page editor and on the footer column editor alike (D-PLT-15): the shared
 * keys (`brandId`, `media`, `events`) plus what each offered type
 * contributes through {@see ProvidesEditorContext}.
 *
 * The hook runs with the composition's brand in context, so a provider's
 * `BelongsToBrand` reads narrow to it on the operator console, where no
 * brand is resolved otherwise (ADR-0029). One provider's failure is
 * reported and costs its own options only — the editor page and every other
 * block's editor still work, the way one hub card's failure costs only that
 * card.
 */
final class BlockEditorContexts
{
    public function __construct(
        private readonly BrandConsoleReader $reader,
        private readonly MediaLibrary $library,
        private readonly ConsoleEventSources $events,
    ) {}

    /**
     * @param  iterable<BlockType>  $types  the types the page's composer offers
     */
    public function forPage(Brand $brand, iterable $types): BlockEditorContextData
    {
        return new BlockEditorContextData(
            brandId: $brand->getKey(),
            media: $this->reader->pickableMedia($brand, $this->library, libraryOnly: false),
            events: array_map(
                static fn (array $event): BlockEditorEventData => new BlockEditorEventData($event['id'], $event['name'], $event['brandId']),
                $this->events->hasAny() ? $this->events->eventsFor($brand->getKey()) : [],
            ),
            options: $this->optionsFor($brand, BlockEditorSurface::Page, $types),
        );
    }

    /**
     * @param  Brand|null  $brand  null for the operator-wide columns
     * @param  iterable<BlockType>  $types  the types the footer's composer offers
     */
    public function forFooterColumns(?Brand $brand, iterable $types): BlockEditorContextData
    {
        return new BlockEditorContextData(
            brandId: $brand?->getKey(),
            media: [],
            events: [],
            options: $this->optionsFor($brand, BlockEditorSurface::FooterColumn, $types),
        );
    }

    /**
     * @param  iterable<BlockType>  $types
     * @return array<string, array<string, mixed>>
     */
    public function optionsFor(?Brand $brand, BlockEditorSurface $surface, iterable $types): array
    {
        $target = new BlockEditorTarget($brand?->getKey(), $surface);

        $collect = static function () use ($types, $target): array {
            $options = [];

            foreach ($types as $type) {
                if (! $type instanceof ProvidesEditorContext) {
                    continue;
                }

                try {
                    $data = $type->editorContext($target);
                } catch (Throwable $exception) {
                    report($exception);

                    continue;
                }

                if ($data !== null) {
                    $options[$type->key()] = $data->toArray();
                }
            }

            return $options;
        };

        return $brand === null ? $collect() : app(BrandContext::class)->withBrand($brand, $collect);
    }
}
