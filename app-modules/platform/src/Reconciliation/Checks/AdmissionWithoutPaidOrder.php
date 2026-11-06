<?php

declare(strict_types=1);

namespace Konventix\Platform\Reconciliation\Checks;

use Carbon\CarbonInterface;
use Konventix\Platform\Reconciliation\DriftCheck;
use Konventix\Platform\Reconciliation\DriftFinding;
use Konventix\Platform\Reconciliation\DriftSources;
use Konventix\Platform\Reconciliation\ScansInChunks;

/**
 * A live admission of a registration whose ticket must be paid for, with no
 * paid order behind it (#172).
 *
 * "Must be paid for" is deliberately narrow, because admission and payment are
 * independent by design (ADR-0005): only a type that settles through Commerce
 * (`instant`, `invoice`) **and** confirms on payment (`on_payment`) issues
 * admissions only because money arrived. `free` and `external` types have no
 * order by definition, and a type that confirms on submit or approval admits
 * before it is paid. Not drift, never reported.
 *
 * An order counts as backing the admission when it is `paid`, or
 * `payment_reversed`: the confirmation deliberately stays when settled money
 * leaves again (ADR-0057 point 5), so that is the operator's call, not drift.
 * Pending, cancelled, abandoned and refunded orders do not back a ticket.
 *
 * "An order" is either shape (#678): a direct registration order, or a cart
 * order carrying the registration on one of its lines, which is how nearly
 * every ordinary purchase looks. The lookup returns both, and each finding
 * names the orders it saw. A cart order's lines live and die with the order
 * (there is no per-line state), so the order's status is the line's.
 */
final class AdmissionWithoutPaidOrder implements DriftCheck
{
    use ScansInChunks;

    private const array BACKING_STATUSES = ['paid', 'payment_reversed'];

    private const array SETTLING = ['instant', 'invoice'];

    public function key(): string
    {
        return 'admission-without-paid-order';
    }

    public function title(): string
    {
        return 'Live admission without a paid order';
    }

    public function available(DriftSources $sources): bool
    {
        return $sources->has('admission.live-registration-admissions')
            && $sources->has('registration.registrations')
            && $sources->has('commerce.order-statuses-by-registration');
    }

    public function findings(DriftSources $sources, CarbonInterface $settledBefore, ?string $brandId, int $chunk): iterable
    {
        foreach ($this->chunks($sources, 'admission.live-registration-admissions', $settledBefore, $brandId, $chunk) as $admissions) {
            $registrations = $sources->lookup('registration.registrations', array_values(array_unique(array_map(
                static fn (array $admission): string => (string) $admission['registration_id'],
                $admissions,
            ))));

            $mustBePaid = array_keys(array_filter(
                $registrations,
                static fn (array $registration): bool => $registration['confirmation_gate'] === 'on_payment'
                    && in_array($registration['settlement'], self::SETTLING, true),
            ));
            $orders = $sources->lookup('commerce.order-statuses-by-registration', $mustBePaid);

            foreach ($admissions as $admission) {
                $registrationId = (string) $admission['registration_id'];

                if (! in_array($registrationId, $mustBePaid, true)) {
                    continue;
                }

                $statuses = $orders[$registrationId]['statuses'] ?? [];

                if (array_intersect($statuses, self::BACKING_STATUSES) === []) {
                    $named = array_map(
                        static fn (array $order): string => "{$order['status']} {$order['id']}",
                        $orders[$registrationId]['orders'] ?? [],
                    );
                    $seen = $named === [] ? 'no order' : 'orders: '.implode(', ', $named);
                    yield new DriftFinding($this->key(), (string) $admission['brand_id'], (string) $admission['id'], "Admission is live, registration {$registrationId} must be paid for, and it has {$seen}.");
                }
            }
        }
    }
}
