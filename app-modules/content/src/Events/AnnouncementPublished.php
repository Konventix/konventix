<?php

declare(strict_types=1);

namespace Konventix\Content\Events;

/**
 * An announcement went live (D-CNT-08).
 *
 * **Content declares intent only.** `urgency` and `audience` say what this
 * announcement *is*; Messaging alone maps that to channels and timing, where
 * urgent bypasses digests and quiet hours. Content must never decide delivery
 * itself, or the same announcement would mean different things depending on
 * which module rendered it.
 *
 * Emitted alongside `ContentEntryPublished` rather than instead of it: an
 * announcement is still an entry, and a consumer listing content should not
 * have to know about notification semantics to see it.
 *
 * `slug` is the address of the entry, not a delivery instruction: Messaging
 * needs it to point the notification at `/news/{slug}`, and the entry's
 * public page is Content's own to name.
 *
 * `body` is the entry's plain text exactly as `/news/{slug}` shows it,
 * present only when the editor asked for the full text to travel with the
 * notification (#354) and the text is not blank — null otherwise. It is an
 * intent about *content*, not a channel: Messaging still decides where it
 * goes, and escapes it wherever it meets HTML.
 *
 * `notificationAudience` is `members|registered|admitted` — whom the
 * notification is for (#25, #102); `registered` and `admitted` are relative
 * to `eventId`. Intent, not delivery: Messaging resolves the set and decides
 * how it is reached. Distinct from `audience`, which is who may read the page
 * (D-CNT-07).
 *
 * Payload is scalars/ULIDs only (ADR-0004).
 */
final readonly class AnnouncementPublished
{
    public function __construct(
        public string $entryId,
        public string $brandId,
        public ?string $eventId,
        public string $slug,
        public string $title,
        public string $urgency,
        public string $audience,
        public string $publishedAt,
        public ?string $body = null,
        public string $notificationAudience = 'members',
    ) {}
}
