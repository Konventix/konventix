<?php

declare(strict_types=1);

namespace Konventix\Platform\Events;

use Illuminate\Foundation\Events\Dispatchable;

/**
 * A participant reported a subject. The note never travels on a payload.
 * Dispatched after commit.
 */
final class ReportFiled
{
    use Dispatchable;

    public function __construct(
        public readonly string $reportId,
        public readonly string $brandId,
        public readonly string $module,
        public readonly string $subjectType,
        public readonly string $subjectId,
        public readonly string $reason,
    ) {}
}
