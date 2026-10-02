<?php

declare(strict_types=1);

namespace Konventix\Gallery\Data;

use Konventix\Gallery\Enums\ImageProcessingState;
use Konventix\Gallery\Models\EventSummary;
use Konventix\Gallery\Models\Gallery;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * The heading of a public gallery page; the event comes from Gallery's own
 * event summary (ADR-0004).
 */
#[TypeScript]
final class GalleryHeaderData extends Data
{
    public function __construct(
        public readonly string $name,
        public readonly string $slug,
        public readonly ?string $description,
        public readonly ?string $eventName,
        public readonly ?string $eventUrl,
        public readonly int $imageCount,
    ) {}

    public static function ofModel(Gallery $gallery): self
    {
        $event = $gallery->event_id === null ? null : EventSummary::query()->where('event_id', $gallery->event_id)->first();

        return new self(
            name: $gallery->name,
            slug: $gallery->slug,
            description: $gallery->description,
            eventName: $event?->name,
            eventUrl: $event?->slug === null ? null : "/events/{$event->slug}",
            imageCount: $gallery->images()->where('processing_state', ImageProcessingState::Ready)->count(),
        );
    }
}
