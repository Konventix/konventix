<?php

declare(strict_types=1);

namespace Konventix\Platform\Data\Api;

use Spatie\LaravelData\Data;

/**
 * One row of the moderation queue as the token API lists it (#741), without
 * the console's rendering of the subject. A `pending` row is a comment waiting
 * for approval; a `report` row is a target (a comment or another module's
 * subject) with open reports. Personal data: a comment is a person's words.
 */
final class PlatformModerationRowData extends Data
{
    /** @param  list<string>  $reasons */
    public function __construct(
        public readonly string $kind,
        public readonly string $brandId,
        public readonly string $module,
        public readonly string $type,
        public readonly string $id,
        public readonly ?string $commentId,
        public readonly ?string $commentState,
        public readonly ?string $excerpt,
        public readonly array $reasons,
        public readonly int $reportCount,
        public readonly string $since,
    ) {}
}
