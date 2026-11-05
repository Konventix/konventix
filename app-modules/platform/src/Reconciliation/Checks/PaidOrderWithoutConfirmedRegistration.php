<?php

declare(strict_types=1);

namespace Konventix\Platform\Reconciliation\Checks;

use Carbon\CarbonInterface;
use Konventix\Platform\Reconciliation\DriftCheck;
use Konventix\Platform\Reconciliation\DriftFinding;
use Konventix\Platform\Reconciliation\DriftSources;
use Konventix\Platform\Reconciliation\ScansInChunks;

/**
 * `OrderPaid` without a confirmed Registration (#172): Commerce took the
 * money for a registration that Registration does not hold as confirmed, or
 * does not know at all. Paid orders only: an abandoned or cancelled order
 * (`abandoned`, 0.37.0) never reached the money and is never examined.
 *
 * Both order shapes are examined (#678): the scan yields one row per
 * (order, registration), so a cart order is judged once for each registration
 * on its lines; the subject of a finding is the order either way.
 */
final class PaidOrderWithoutConfirmedRegistration implements DriftCheck
{
    use ScansInChunks;

    public function key(): string
    {
        return 'paid-order-without-confirmed-registration';
    }

    public function title(): string
    {
        return 'Paid order whose registration is not confirmed';
    }

    public function available(DriftSources $sources): bool
    {
        return $sources->has('commerce.paid-registration-orders') && $sources->has('registration.registrations');
    }

    public function findings(DriftSources $sources, CarbonInterface $settledBefore, ?string $brandId, int $chunk): iterable
    {
        foreach ($this->chunks($sources, 'commerce.paid-registration-orders', $settledBefore, $brandId, $chunk) as $orders) {
            $registrations = $sources->lookup('registration.registrations', array_values(array_unique(array_map(
                static fn (array $order): string => (string) $order['registration_id'],
                $orders,
            ))));

            foreach ($orders as $order) {
                $registration = $registrations[(string) $order['registration_id']] ?? null;

                if ($registration === null) {
                    yield new DriftFinding($this->key(), (string) $order['brand_id'], (string) $order['id'], "Order is paid, registration {$order['registration_id']} does not exist.");
                } elseif ($registration['status'] !== 'confirmed') {
                    yield new DriftFinding($this->key(), (string) $order['brand_id'], (string) $order['id'], "Order is paid, registration {$order['registration_id']} is {$registration['status']}.");
                }
            }
        }
    }
}
