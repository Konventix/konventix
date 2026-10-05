<?php

declare(strict_types=1);

namespace Konventix\Platform\Interactions;

/**
 * What the moderation queue shows about a subject and where it lives
 * (spec §3 `describe()`): a label, a link, an optional thumbnail, the event
 * it belongs to (stamped onto comments and reports for the queue's event
 * filter) and whether "remove subject" is offered.
 *
 * `url` is a path on the brand's public origin (`/news/summer-lan`); the
 * console prefixes the brand's base (`Brands\BrandUrl`). `thumbnailUrl` is a
 * URL the operator console can load as it is — for protected media that is
 * a console route, never the public gallery route a moderator may not pass.
 * `excerpt` is what the console quotes for a reported subject that has no
 * comment text of its own (a profile's tagline and links). `removeLabel` is
 * the console's wording for "remove subject" when the generic "Remove
 * :subject" misleads — a profile is blocked, not removed. `resettable` names
 * the fields a moderator may empty instead (key => translated label), for a
 * type that implements {@see ResetsSubjectFields}.
 */
final readonly class SubjectDescription
{
    public function __construct(
        public string $label,
        public ?string $url,
        public ?string $thumbnailUrl = null,
        public ?string $eventId = null,
        public bool $removable = false,
        public ?string $excerpt = null,
        public ?string $removeLabel = null,
        /** @var array<string, string> key => label of what a moderator may reset */
        public array $resettable = [],
    ) {}
}
