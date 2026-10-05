<?php

declare(strict_types=1);

namespace Konventix\Messaging\Data;

use Spatie\LaravelData\Data;

/**
 * The typed payload behind `messaging.comment-reply` (#413). `url` is absolute
 * (the in-app channel makes it the notification's link, the mail prints it);
 * null when the subject has no page or the brand answers on no host.
 */
final class ReplyNoticeData extends Data
{
    public function __construct(
        public readonly string $replierHandle,
        public readonly string $subjectLabel,
        public readonly string $excerpt,
        public readonly ?string $url,
    ) {}
}
