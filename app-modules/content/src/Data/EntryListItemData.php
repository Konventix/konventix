<?php

declare(strict_types=1);

namespace Konventix\Content\Data;

use Konventix\Content\Models\ContentEntry;
use Spatie\LaravelData\Data;

/**
 * One row of the token API's entry list (#663): what is needed to pick an
 * entry, without its text. A list of long bodies would be paid for on every
 * call, by an MCP client in its context; `GET entries/{id}` has them.
 */
final class EntryListItemData extends Data
{
    public function __construct(
        public readonly string $id,
        public readonly string $type,
        public readonly string $slug,
        public readonly string $title,
        public readonly string $state,
        public readonly ?string $publishedAt,
        public readonly bool $notifyOnPublish,
        public readonly ?string $eventId,
        public readonly string $updatedAt,
    ) {}

    public static function fromModel(ContentEntry $entry): self
    {
        return new self(
            id: $entry->id,
            type: $entry->type->value,
            slug: $entry->slug,
            title: $entry->title,
            state: $entry->state->value,
            publishedAt: $entry->published_at?->toIso8601String(),
            notifyOnPublish: $entry->notify_on_publish,
            eventId: $entry->event_id,
            updatedAt: $entry->updated_at->toIso8601String(),
        );
    }
}
