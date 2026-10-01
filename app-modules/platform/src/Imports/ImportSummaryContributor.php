<?php

declare(strict_types=1);

namespace Konventix\Platform\Imports;

use Carbon\CarbonInterface;

/**
 * A module's own counts for the import stop-checks (spec §5.9). Bound with
 * the tag `konventix.import-summary`, so Platform reads every module's
 * numbers without importing any of them.
 */
interface ImportSummaryContributor
{
    public function key(): string;

    /**
     * @return array<string, int|string|array<string, int>>
     */
    public function summarize(string $brandId, CarbonInterface $since): array;
}
