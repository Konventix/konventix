<?php

declare(strict_types=1);

namespace Konventix\Messaging\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * One mail wave at a glance (#354, spec §3 decision 8): its mail-channel
 * rows counted by status, and when the quota will about have let the
 * pending ones through — an ISO 8601 instant with offset, null when
 * nothing is pending. Built by `Actions\SummariseMailWave`; the shape
 * Content's console reads, never a Messaging model.
 */
#[TypeScript]
final class MailWaveSummaryData extends Data
{
    public function __construct(
        public readonly int $sent,
        public readonly int $queued,
        public readonly int $held,
        public readonly int $failed,
        public readonly int $suppressed,
        public readonly int $skipped,
        public readonly int $withheld,
        public readonly int $total,
        public readonly ?string $expectedDoneAt,
    ) {}
}
