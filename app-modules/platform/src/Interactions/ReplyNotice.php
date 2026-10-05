<?php

declare(strict_types=1);

namespace Konventix\Platform\Interactions;

/**
 * What Messaging may tell a comment's author about a reply (#413): ids, the
 * subject's label and path, and a short excerpt. The reply's full text never
 * leaves Platform's tables beyond these 200 characters.
 */
final readonly class ReplyNotice
{
    public function __construct(
        public string $recipientUserId,
        public string $replierUserId,
        public string $brandId,
        public string $subjectLabel,
        /** Subject path + `#comment-{id}`; null when the subject has no page. */
        public ?string $url,
        public string $excerpt,
    ) {}
}
