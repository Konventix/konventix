<?php

declare(strict_types=1);

namespace Konventix\Platform\Reconciliation;

use Carbon\CarbonInterface;

/**
 * Runs every tagged {@see DriftCheck} and streams what they find (#172).
 *
 * Read-only by construction: there is no repair path here, in the checks or in
 * the sources, and none is planned: where money is involved the operator
 * decides what the right side is (issue #172: "no automatic repair without
 * operator approval").
 */
final class Reconciler
{
    /**
     * @param  iterable<DriftCheck>  $checks
     */
    public function __construct(
        private readonly iterable $checks,
        private readonly DriftSources $sources,
    ) {}

    /**
     * @return list<DriftCheck>
     */
    public function checks(): array
    {
        $checks = [];

        foreach ($this->checks as $check) {
            $checks[] = $check;
        }

        usort($checks, static fn (DriftCheck $a, DriftCheck $b): int => $a->key() <=> $b->key());

        return $checks;
    }

    public function available(DriftCheck $check): bool
    {
        return $check->available($this->sources);
    }

    /**
     * @return iterable<DriftFinding>
     */
    public function run(DriftCheck $check, CarbonInterface $settledBefore, ?string $brandId, int $chunk): iterable
    {
        return $check->findings($this->sources, $settledBefore, $brandId, $chunk);
    }
}
