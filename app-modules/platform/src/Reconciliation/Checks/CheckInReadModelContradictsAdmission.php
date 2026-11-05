<?php

declare(strict_types=1);

namespace Konventix\Platform\Reconciliation\Checks;

use Carbon\CarbonInterface;
use Konventix\Platform\Reconciliation\DriftCheck;
use Konventix\Platform\Reconciliation\DriftFinding;
use Konventix\Platform\Reconciliation\DriftSources;
use Konventix\Platform\Reconciliation\ScansInChunks;

/**
 * Commerce's check-in read model against Admission's check-ins (#172), both
 * ways. It decides whether a refund is blocked (ADR-0037, D-COM-15), so either
 * way round it is money:
 *
 * - Commerce says "checked in", Admission holds no standing check-in for that
 *   admission: a refund is blocked for nothing (a lost cancellation event);
 * - Admission holds a standing check-in of a registration's admission,
 *   Commerce does not know: a refund is allowed on a used ticket.
 *
 * A crew badge has no registration and is never projected, so it is not
 * scanned.
 */
final class CheckInReadModelContradictsAdmission implements DriftCheck
{
    use ScansInChunks;

    public function key(): string
    {
        return 'check-in-read-model-contradicts-admission';
    }

    public function title(): string
    {
        return 'Commerce check-in read model contradicts Admission';
    }

    public function available(DriftSources $sources): bool
    {
        return $sources->has('commerce.checked-in-admissions')
            && $sources->has('commerce.checked-in-by-admission')
            && $sources->has('admission.checked-in-registration-admissions')
            && $sources->has('admission.admissions');
    }

    public function findings(DriftSources $sources, CarbonInterface $settledBefore, ?string $brandId, int $chunk): iterable
    {
        foreach ($this->chunks($sources, 'commerce.checked-in-admissions', $settledBefore, $brandId, $chunk) as $rows) {
            $admissions = $sources->lookup('admission.admissions', array_map(
                static fn (array $row): string => (string) $row['admission_id'],
                $rows,
            ));

            foreach ($rows as $row) {
                $admission = $admissions[(string) $row['admission_id']] ?? null;

                if ($admission === null) {
                    yield new DriftFinding($this->key(), (string) $row['brand_id'], (string) $row['admission_id'], 'Commerce records a check-in for an admission that does not exist.');
                } elseif ($admission['checked_in'] !== true) {
                    yield new DriftFinding($this->key(), (string) $row['brand_id'], (string) $row['admission_id'], 'Commerce records a check-in, Admission holds no standing check-in.');
                }
            }
        }

        foreach ($this->chunks($sources, 'admission.checked-in-registration-admissions', $settledBefore, $brandId, $chunk) as $rows) {
            $known = $sources->lookup('commerce.checked-in-by-admission', array_map(
                static fn (array $row): string => (string) $row['id'],
                $rows,
            ));

            foreach ($rows as $row) {
                if (! isset($known[(string) $row['id']])) {
                    yield new DriftFinding($this->key(), (string) $row['brand_id'], (string) $row['id'], 'Admission holds a standing check-in, Commerce does not record it.');
                }
            }
        }
    }
}
