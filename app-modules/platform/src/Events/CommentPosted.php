<?php

declare(strict_types=1);

namespace Konventix\Platform\Events;

use Illuminate\Foundation\Events\Dispatchable;

/**
 * A comment was written (ADR-0076). Ids and the subject triple only — the
 * body is user text and never travels on a payload. `state` is `visible`
 * or `pending`. Dispatched after commit.
 */
final class CommentPosted
{
    use Dispatchable;

    public function __construct(
        public readonly string $commentId,
        public readonly string $brandId,
        public readonly string $module,
        public readonly string $subjectType,
        public readonly string $subjectId,
        public readonly ?string $parentId,
        public readonly string $state,
    ) {}
}
