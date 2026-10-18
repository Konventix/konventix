<?php

declare(strict_types=1);

namespace Konventix\Admission\Actions;

use Konventix\Admission\Models\Checkpoint;
use Konventix\Admission\Models\EntranceDevice;
use Konventix\Admission\Support\OperatorAttribution;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\SystemOnly;

/**
 * Takes the undo requests a device buffered (D-ENT-06) and answers every one,
 * in order, `cancelled` or `refused` with a reason.
 *
 * Partial-success by design, like a scan batch: each item is its own
 * transaction inside `CancelCheckIn`, and a refusal is an answer, not an
 * error. A device replays a whole batch after a lost response and gets the
 * same verdicts, because `CancelCheckIn` is idempotent per `client_cancel_id`.
 */
final class SynchronizeCancellationBatch implements AuthorizesRows, AuthorizingAction
{
    /** R7 + R6: dispatched only by the entrance API, as `admission:entrance-device`. */
    use SystemOnly;

    public function __construct(
        private readonly CancelCheckIn $cancelCheckIn,
    ) {}

    /**
     * @param  list<array{client_cancel_id: string, client_scan_id: string, requested_at: string, operator_user_id?: ?string, operator_label?: ?string}>  $items
     * @return array{results: list<array{client_cancel_id: string, result: 'cancelled'|'refused', reason: ?string}>, cancelled: int, refused: int}
     */
    public function handle(EntranceDevice $device, array $items): array
    {
        $eventId = Checkpoint::withoutBrandScope()
            ->where('brand_id', $device->brand_id)
            ->findOrFail($device->checkpoint_id)
            ->event_id;
        $attribution = new OperatorAttribution;

        $results = [];
        $cancelled = 0;
        $refused = 0;

        foreach ($items as $item) {
            $operator = $attribution->resolve(
                $device->brand_id,
                $eventId,
                $item['operator_user_id'] ?? null,
                $item['operator_label'] ?? null,
            );
            $item['operator_user_id'] = $operator['user_id'];
            $item['operator_label'] = $operator['label'];

            $answer = $this->cancelCheckIn->handle($device, $item);
            $results[] = $answer;

            if ($answer['result'] === 'cancelled') {
                $cancelled++;
            } else {
                $refused++;
            }
        }

        return ['results' => $results, 'cancelled' => $cancelled, 'refused' => $refused];
    }
}
