<?php

declare(strict_types=1);

namespace Konventix\Platform\Reconciliation;

use Carbon\CarbonInterface;

/**
 * One kind of drift (#172). A check scans one module's rows in chunks and
 * asks another's about each chunk; it reports, it never repairs.
 */
interface DriftCheck
{
    public const string TAG = 'konventix.drift-checks';

    /** Stable key, shown in the report and usable with `--only`. */
    public function key(): string;

    public function title(): string;

    /** Whether every source this check reads is installed. */
    public function available(DriftSources $sources): bool;

    /**
     * @return iterable<DriftFinding> lazily, chunk by chunk
     */
    public function findings(DriftSources $sources, CarbonInterface $settledBefore, ?string $brandId, int $chunk): iterable;
}
