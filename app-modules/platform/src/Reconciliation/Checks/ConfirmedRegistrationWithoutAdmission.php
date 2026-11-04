<?php

declare(strict_types=1);

namespace Konventix\Platform\Reconciliation\Checks;

use Carbon\CarbonInterface;
use Konventix\Platform\Reconciliation\DriftCheck;
use Konventix\Platform\Reconciliation\DriftFinding;
use Konventix\Platform\Reconciliation\DriftSources;
use Konventix\Platform\Reconciliation\ScansInChunks;

/**
 * A confirmed Registration whose type grants admissions but that has none, not
 * even a revoked one (#172): the `RegistrationConfirmed` listener run that
 * issues them was lost, and nobody knows until they stand at the door. A
 * revoked admission counts as "was issued": a cancelled quantity reduction is
 * not drift.
 */
final class ConfirmedRegistrationWithoutAdmission implements DriftCheck
{
    use ScansInChunks;

    public function key(): string
    {
        return 'confirmed-registration-without-admission';
    }

    public function title(): string
    {
        return 'Confirmed registration without any admission';
    }

    public function available(DriftSources $sources): bool
    {
        return $sources->has('registration.confirmed-admitting-registrations') && $sources->has('admission.counts-by-registration');
    }

    public function findings(DriftSources $sources, CarbonInterface $settledBefore, ?string $brandId, int $chunk): iterable
    {
        foreach ($this->chunks($sources, 'registration.confirmed-admitting-registrations', $settledBefore, $brandId, $chunk) as $page) {
            // The scan pages over every confirmed registration; only a type
            // that grants an admission is expected to have one.
            $registrations = array_values(array_filter($page, static fn (array $registration): bool => $registration['admits'] === true));
            $counts = $sources->lookup('admission.counts-by-registration', array_map(
                static fn (array $registration): string => (string) $registration['id'],
                $registrations,
            ));

            foreach ($registrations as $registration) {
                if ((int) ($counts[(string) $registration['id']]['count'] ?? 0) === 0) {
                    yield new DriftFinding($this->key(), (string) $registration['brand_id'], (string) $registration['id'], 'Registration is confirmed and its type grants admissions, but none was issued.');
                }
            }
        }
    }
}
