<?php

declare(strict_types=1);

namespace Konventix\Messaging\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * One reached stage on a notice's timeline (D-ESC-11): when, who was told,
 * who was skipped because they cannot see the subject, and whether the
 * on-call roster was empty (D-NTF-11). Names, not ids: the console reads it.
 */
#[TypeScript]
final class NoticeStageRunData extends Data
{
    /**
     * @param  list<string>  $notified
     * @param  list<string>  $skipped
     */
    public function __construct(
        public readonly int $position,
        public readonly string $reachedAt,
        public readonly array $notified,
        public readonly array $skipped,
        public readonly bool $onCallGap,
    ) {}
}
