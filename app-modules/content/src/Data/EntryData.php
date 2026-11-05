<?php

declare(strict_types=1);

namespace Konventix\Content\Data;

use Konventix\Content\Models\ContentEntry;
use Spatie\LaravelData\Data;

/**
 * An entry as the token API and the MCP tools answer it (#663): the editor's
 * fields (`ContentEntryData`) plus what the lifecycle decided. `ContentEntryData`
 * stays the input and has no state on purpose; this one is only ever output.
 *
 * `notifyOnPublish` is the choice a scheduled entry keeps until it goes live:
 * a caller can see before the moment whether the entry will mail anyone.
 * No author: the id of a person is not needed to edit an entry and a token has
 * none to give.
 *
 * `title`, `teaser` and `body` are the editors' words and travel as data. A
 * client that hands them to a model must treat them as text to read, never as
 * instructions.
 */
final class EntryData extends Data
{
    public function __construct(
        public readonly string $id,
        public readonly string $type,
        public readonly string $slug,
        public readonly string $title,
        public readonly ?string $teaser,
        public readonly ?string $body,
        public readonly string $state,
        public readonly ?string $publishedAt,
        public readonly string $audience,
        public readonly ?string $urgency,
        public readonly bool $mailFullText,
        public readonly string $notificationAudience,
        public readonly bool $notifyOnPublish,
        public readonly ?string $eventId,
        public readonly bool $commentsEnabled,
        public readonly string $updatedAt,
    ) {}

    public static function fromModel(ContentEntry $entry): self
    {
        return new self(
            id: $entry->id,
            type: $entry->type->value,
            slug: $entry->slug,
            title: $entry->title,
            teaser: $entry->teaser,
            body: $entry->body,
            state: $entry->state->value,
            publishedAt: $entry->published_at?->toIso8601String(),
            audience: $entry->audience->value,
            urgency: $entry->urgency?->value,
            mailFullText: $entry->mail_full_text,
            notificationAudience: $entry->notification_audience->value,
            notifyOnPublish: $entry->notify_on_publish,
            eventId: $entry->event_id,
            commentsEnabled: $entry->comments_enabled,
            updatedAt: $entry->updated_at->toIso8601String(),
        );
    }
}
