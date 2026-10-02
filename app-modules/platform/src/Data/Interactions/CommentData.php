<?php

declare(strict_types=1);

namespace Konventix\Platform\Data\Interactions;

use Konventix\Platform\Enums\CommentState;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * One comment as a reader sees it (ADR-0009, ADR-0065): the author is a
 * handle, never a name or an account ULID. A root that is no longer shown
 * but carries visible replies arrives with `body` null and its state, so
 * the thread keeps its shape ("This comment is no longer available").
 * `isMine`, `canDelete` and `hasReacted` are viewer-relative and computed
 * on the server so no ids need comparing in the browser.
 */
#[TypeScript]
final class CommentData extends Data
{
    public function __construct(
        public readonly string $id,
        public readonly ?string $parentId,
        public readonly ?string $body,
        public readonly CommentState $state,
        public readonly ?string $authorHandle,
        public readonly ?string $authorProfileUrl,
        public readonly bool $authorDeleted,
        public readonly string $postedAt,
        public readonly bool $isMine,
        public readonly bool $canDelete,
        public readonly int $reactionCount,
        public readonly bool $hasReacted,
    ) {}
}
