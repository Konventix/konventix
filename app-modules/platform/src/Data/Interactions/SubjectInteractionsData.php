<?php

declare(strict_types=1);

namespace Konventix\Platform\Data\Interactions;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * Everything an interactions component needs for one subject: its like
 * state, what the viewer may do and, when comments are on or exist, the
 * first page of the thread.
 */
#[TypeScript]
final class SubjectInteractionsData extends Data
{
    public function __construct(
        public readonly string $module,
        public readonly string $type,
        public readonly string $id,
        public readonly int $reactionCount,
        public readonly bool $hasReacted,
        public readonly bool $canReact,
        public readonly bool $canReport,
        public readonly ?CommentPageData $comments,
    ) {}
}
