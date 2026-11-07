<?php

declare(strict_types=1);

namespace Konventix\Gallery\Data;

use Konventix\Gallery\Enums\GalleryState;
use Konventix\Gallery\Enums\GalleryVisibility;
use Konventix\Gallery\Models\Gallery;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * A gallery as the page editor's block pickers list it: name, and the state
 * and visibility the editor says a draft or a private one renders nothing for.
 */
#[TypeScript]
final class GalleryChoiceData extends Data
{
    public function __construct(
        public readonly string $id,
        public readonly string $name,
        public readonly GalleryState $state,
        public readonly GalleryVisibility $visibility,
    ) {}

    /**
     * @param  iterable<Gallery>  $galleries
     * @return list<self>
     */
    public static function ofGalleries(iterable $galleries): array
    {
        $choices = [];

        foreach ($galleries as $gallery) {
            $choices[] = new self($gallery->id, $gallery->name, $gallery->state, $gallery->visibility);
        }

        return $choices;
    }
}
