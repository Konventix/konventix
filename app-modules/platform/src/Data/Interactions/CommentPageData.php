<?php

declare(strict_types=1);

namespace Konventix\Platform\Data\Interactions;

use Konventix\Platform\Enums\CommentMode;
use Spatie\LaravelData\Attributes\DataCollectionOf;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * One page of a subject's thread: thread roots with their replies attached,
 * a cursor for the next page and what the viewer may do here.
 */
#[TypeScript]
final class CommentPageData extends Data
{
    /**
     * @param  list<CommentData>  $comments
     */
    public function __construct(
        #[DataCollectionOf(CommentData::class)]
        public readonly array $comments,
        public readonly ?string $nextCursor,
        public readonly CommentMode $mode,
        public readonly bool $canComment,
        public readonly bool $signedIn,
        public readonly int $total,
    ) {}
}
