<?php

declare(strict_types=1);

namespace Konventix\Platform\Reconciliation;

use Carbon\CarbonInterface;
use Generator;

/**
 * Keyset paging over a {@see DriftSource} scan, one chunk at a time: the
 * generator holds a single page in memory and a page is a single short,
 * lock-free read, so a table of any size is walked without a long statement.
 */
trait ScansInChunks
{
    /**
     * @return Generator<int, list<array<string, scalar|null>>>
     */
    private function chunks(DriftSources $sources, string $scan, CarbonInterface $settledBefore, ?string $brandId, int $chunk): Generator
    {
        $after = null;

        while (true) {
            $rows = $sources->scan($scan, $after, $chunk, $settledBefore, $brandId);

            if ($rows === []) {
                return;
            }

            yield $rows;

            if (count($rows) < $chunk) {
                return;
            }

            $after = (string) $rows[array_key_last($rows)]['id'];
        }
    }
}
