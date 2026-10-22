<?php

declare(strict_types=1);

namespace Konventix\Platform\Data\Blocks;

use Konventix\Platform\Data\MediaItemData;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * What the block composer hands every block editor (`context` beside the
 * block's own payload): the brand the composition belongs to, so the image
 * picker can upload into it (#292), the brand's pickable images, the
 * console's events, and — under `options`, keyed by block type — what a
 * type contributed for its own editor through the editor-context hook
 * (`Blocks\ProvidesEditorContext`, D-PLT-15). The composer passes a type
 * its own entry as the editor's `options` prop.
 *
 * A footer column gets the brand (null for an operator-wide column) and the
 * hook's options, but no images and no events: no footer block uses them.
 */
#[TypeScript]
final class BlockEditorContextData extends Data
{
    /**
     * @param  array<int, MediaItemData>  $media
     * @param  array<int, BlockEditorEventData>  $events
     * @param  array<string, array<string, mixed>>  $options  per block key, each a type's own Data as an array
     */
    public function __construct(
        public readonly ?string $brandId,
        public readonly array $media,
        public readonly array $events,
        public readonly array $options,
    ) {}
}
