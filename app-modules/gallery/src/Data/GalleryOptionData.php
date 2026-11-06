<?php

declare(strict_types=1);

namespace Konventix\Gallery\Data;

use Konventix\Gallery\Models\EventSummary;
use Konventix\Gallery\Models\Gallery;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * A name to pick in the gallery editor: the brand the gallery belongs to, one
 * of its events (for the "event" visibility) or another gallery (the target
 * images are moved to).
 */
#[TypeScript]
final class GalleryOptionData extends Data
{
    public function __construct(
        public readonly string $id,
        public readonly string $name,
    ) {}

    /**
     * @param  iterable<EventSummary>  $events
     * @return list<self>
     */
    public static function ofEvents(iterable $events): array
    {
        $options = [];

        foreach ($events as $event) {
            $options[] = new self($event->event_id, $event->name ?? $event->event_id);
        }

        return $options;
    }

    /**
     * @param  iterable<Gallery>  $galleries
     * @return list<self>
     */
    public static function ofGalleries(iterable $galleries): array
    {
        $options = [];

        foreach ($galleries as $gallery) {
            $options[] = new self($gallery->id, $gallery->name);
        }

        return $options;
    }
}
