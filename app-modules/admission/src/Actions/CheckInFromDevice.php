<?php

declare(strict_types=1);

namespace Konventix\Admission\Actions;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Konventix\Admission\Exceptions\ConsoleCheckInRefusedException;
use Konventix\Admission\Models\Admission;
use Konventix\Admission\Models\CheckIn;
use Konventix\Admission\Models\Checkpoint;
use Konventix\Admission\Models\EntranceDevice;
use Konventix\Admission\Support\DoorCheckAnswers;
use Konventix\Admission\Support\OperatorAttribution;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\SystemOnly;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * Checks a guest in or out from a door device by admission id, after the
 * door found them by name (entrance PWA design §5.6). The device has no
 * token to scan, so the admission is re-read here, **scoped to the device's
 * own brand and the event of its checkpoint** and locked; anything else is a
 * `ModelNotFoundException` (a 404), which is also what an unknown id gets.
 *
 * Everything that decides is the shared core (`RecordCheckIn`): day,
 * validity, revocation and re-entry give the same reason codes as a scan, a
 * refusal is a recorded rejected row, and `AdmissionCheckedIn` goes out for
 * every consumer. The row is an ordinary device row — device, its
 * checkpoint, the caller's `client_scan_id` — so a replay is idempotent and
 * the Slice 5 undo treats it like any scan. The console's `in`/`out`
 * refusals are deliberately not repeated: the door has none, and the core is
 * the single rule set. The answers are checked against what the ticket owes
 * by the console's own `DoorCheckAnswers` (strict about `source`); a check-out
 * owes none, so any sent with one is refused. A replay of a known
 * `client_scan_id` skips that check, because what was owed at the first try
 * (a first-entry check) may no longer be, and the core answers the first row.
 * A `client_scan_id` already used for another admission or direction is a
 * 409 (`ConflictHttpException`) with nothing written: the stored row must
 * never be presented as the verdict of a different request. The caller reads
 * `wasRecentlyCreated` on the result to tell a replay from a first write.
 * The name tag goes through `OperatorAttribution::resolve` (Task 3.3), exactly as
 * on a scan: a user id that is not crew of this event is dropped with its
 * label.
 */
final class CheckInFromDevice implements AuthorizesRows, AuthorizingAction
{
    /** R7 + R6: dispatched only by the entrance API, as `admission:entrance-device`. */
    use SystemOnly;

    public function __construct(
        private readonly RecordCheckIn $recordCheckIn,
        private readonly DoorCheckAnswers $doorAnswers,
    ) {}

    /**
     * @param  list<array{key: string, outcome: string, source?: string|null}>  $conditionsChecked
     *
     * @throws ModelNotFoundException
     * @throws ConflictHttpException when the scan id belongs to another admission or direction
     * @throws ConsoleCheckInRefusedException when the answers do not match what the ticket owes
     */
    public function handle(
        EntranceDevice $device,
        Admission $admission,
        string $direction,
        array $conditionsChecked,
        string $clientScanId,
        ?string $operatorUserId,
        ?string $operatorLabel,
        CarbonInterface $at,
    ): CheckIn {
        if (! in_array($direction, ['in', 'out'], true)) {
            throw new InvalidArgumentException("A device check-in goes 'in' or 'out', not '{$direction}'.");
        }

        return DB::transaction(function () use ($device, $admission, $direction, $conditionsChecked, $clientScanId, $operatorUserId, $operatorLabel, $at): CheckIn {
            $checkpoint = Checkpoint::withoutBrandScope()
                ->where('brand_id', $device->brand_id)
                ->whereKey($device->checkpoint_id)
                ->firstOrFail();

            $locked = Admission::withoutBrandScope()
                ->where('brand_id', $device->brand_id)
                ->where('event_id', $checkpoint->event_id)
                ->whereKey($admission->id)
                ->lockForUpdate()
                ->firstOrFail();

            $operator = (new OperatorAttribution)->resolve($device->brand_id, $checkpoint->event_id, $operatorUserId, $operatorLabel);

            $answers = $this->answersFor($locked, $checkpoint->event_id, $direction, $conditionsChecked, $clientScanId, $at);

            return $this->recordCheckIn->handle(
                admission: $locked,
                eventId: $checkpoint->event_id,
                clientScanId: $clientScanId,
                at: $at,
                checkpoint: $checkpoint,
                device: $device,
                direction: $direction,
                conditionsChecked: $answers,
                operatorUserId: $operator['user_id'],
                operatorLabel: $operator['label'],
            );
        });
    }

    /**
     * @param  list<array{key: string, outcome: string, source?: string|null}>  $conditionsChecked
     * @return list<array{key: string, outcome: string, source?: 'type'|'event'}>
     */
    private function answersFor(Admission $admission, string $eventId, string $direction, array $conditionsChecked, string $clientScanId, CarbonInterface $at): array
    {
        $existing = CheckIn::withoutBrandScope()
            ->where('brand_id', $admission->brand_id)
            ->where('client_scan_id', $clientScanId)
            ->first();

        if ($existing !== null && ($existing->admission_id !== $admission->id || $existing->direction !== $direction)) {
            throw new ConflictHttpException('This scan id was already used for another check-in.');
        }

        if ($existing !== null) {
            return [];
        }

        return $this->doorAnswers->resolve($admission, $admission->brand_id, $eventId, $direction, $conditionsChecked, $at, strictSource: true);
    }
}
