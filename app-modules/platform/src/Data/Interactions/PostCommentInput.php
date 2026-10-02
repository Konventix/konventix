<?php

declare(strict_types=1);

namespace Konventix\Platform\Data\Interactions;

use Konventix\Platform\Actions\Interactions\PostComment;
use Spatie\LaravelData\Attributes\Validation\Max;
use Spatie\LaravelData\Attributes\Validation\Required;
use Spatie\LaravelData\Attributes\Validation\StringType;
use Spatie\LaravelData\Data;

/**
 * The body of a comment or reply; the action trims and checks the minimum.
 */
final class PostCommentInput extends Data
{
    public function __construct(
        #[Required, StringType, Max(PostComment::MAX_BODY)]
        public readonly string $body,
    ) {}
}
