<?php

declare(strict_types=1);

namespace Konventix\Platform\Data\Interactions;

use Konventix\Platform\Enums\CommentState;
use Konventix\Platform\Enums\ReportReason;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * One line of the console's moderation queue: a reported target (comment or
 * subject) or a pending comment. `module`/`type`/`id` name the target the
 * decision addresses; `commentId`/`commentState` are set when it is a
 * comment. `subjectUrl` is absolute on the brand's origin, null when the
 * brand has no host or the subject's module is off.
 */
#[TypeScript]
final class ModerationRowData extends Data
{
    /**
     * @param  list<ReportReason>  $reasons
     * @param  array<string, string>  $resettableFields  field key => label a moderator may reset
     */
    public function __construct(
        public readonly string $key,
        public readonly string $kind,
        public readonly string $brandId,
        public readonly string $brandName,
        public readonly string $source,
        public readonly string $subjectLabel,
        public readonly ?string $subjectUrl,
        public readonly ?string $thumbnailUrl,
        public readonly ?string $excerpt,
        public readonly array $reasons,
        public readonly int $reportCount,
        public readonly string $since,
        public readonly string $module,
        public readonly string $type,
        public readonly string $id,
        public readonly ?string $commentId,
        public readonly ?CommentState $commentState,
        public readonly bool $removable,
        public readonly ?string $removeLabel,
        public readonly array $resettableFields,
    ) {}
}
