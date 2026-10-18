<?php

declare(strict_types=1);

namespace Konventix\Admission\Actions;

use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Konventix\Admission\Actions\Concerns\AnnouncesAfterCommit;
use Konventix\Admission\Enums\CancelRefusalReason;
use Konventix\Admission\Enums\CheckInResult;
use Konventix\Admission\Events\AdmissionCheckInCancelled;
use Konventix\Admission\Models\Admission;
use Konventix\Admission\Models\CheckIn;
use Konventix\Admission\Models\EntranceDeltaEntry;
use Konventix\Admission\Models\EntranceDevice;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\SystemOnly;

/**
 * Undo of a door check-in (entrance PWA design §5.4, D-ENT-06). The row stays,
 * marked; everything that reads "in" goes through `CheckIn::standing()` and
 * stops seeing it; presence follows the remaining rows through a listener of
 * `AdmissionCheckInCancelled` (`ProjectPresenceOnAdmissionCheckInCancelled`).
 *
 * The five minutes are `requested_at - scanned_at`, both device timestamps:
 * a tablet that was offline for an hour still gets its undo through, and a
 * client that lies about `requested_at` is refused `too_late`. A cancellation
 * for a scan the server has not seen is `not_found`; the client's ordering
 * (scan first, cancel behind it) makes that impossible for an honest device.
 *
 * Idempotent per `client_cancel_id`. Each item runs in its own transaction, so
 * a batch is partial-success by design.
 *
 * ADR-0015 step 2 (R7): reached only from inside another Action (`->handle()`) or
 * dispatched by a listener or command as its named system actor; nobody may
 * run it as an operation of their own (`SystemOnly`).
 */
final class CancelCheckIn implements AuthorizesRows, AuthorizingAction
{
    use AnnouncesAfterCommit;
    use SystemOnly;

    public const int WINDOW_SECONDS = 300;

    /**
     * @param  array{client_cancel_id: string, client_scan_id: string, requested_at: string, operator_user_id?: ?string, operator_label?: ?string}  $item
     * @return array{client_cancel_id: string, result: 'cancelled'|'refused', reason: ?string}
     */
    public function handle(EntranceDevice $device, array $item): array
    {
        $brandId = $device->brand_id;
        $cancelId = $item['client_cancel_id'];
        $scanId = $item['client_scan_id'];
        $requestedAt = Date::parse($item['requested_at']);

        return DB::transaction(function () use ($device, $item, $brandId, $cancelId, $scanId, $requestedAt): array {
            $replay = CheckIn::withoutBrandScope()
                ->where('brand_id', $brandId)
                ->where('client_cancel_id', $cancelId)
                ->first();

            if ($replay !== null) {
                // Only the device that cancelled hears the stored answer; a
                // used id from another device gets the refusal it would get
                // for any entry that is not its own.
                if ($replay->client_scan_id !== $scanId) {
                    return $this->answer($cancelId, CancelRefusalReason::NotFound);
                }

                return $replay->cancelled_by_device_id === $device->id
                    ? $this->answer($cancelId, null)
                    : $this->answer($cancelId, CancelRefusalReason::OtherDevice);
            }

            $checkIn = CheckIn::withoutBrandScope()
                ->where('brand_id', $brandId)
                ->where('client_scan_id', $scanId)
                ->lockForUpdate()
                ->first();

            // A concurrent retry of the same cancel id waited on the lock above
            // and now finds the first one's work: that is the original answer.
            if ($checkIn?->client_cancel_id === $cancelId && $checkIn->cancelled_by_device_id === $device->id) {
                return $this->answer($cancelId, null);
            }

            $refusal = $this->refusal($device, $checkIn, $requestedAt);

            if ($refusal !== null || $checkIn === null) {
                return $this->answer($cancelId, $refusal ?? CancelRefusalReason::NotFound);
            }

            $now = now();

            $checkIn->forceFill([
                'cancelled_at' => $now,
                'cancelled_by_device_id' => $device->id,
                'cancelled_by_operator_user_id' => $item['operator_user_id'] ?? null,
                'cancelled_by_operator_label' => $item['operator_label'] ?? null,
                'client_cancel_id' => $cancelId,
            ])->save();

            $admission = Admission::withoutBrandScope()->where('brand_id', $brandId)->findOrFail($checkIn->admission_id);

            $remains = CheckIn::withoutBrandScope()
                ->where('brand_id', $brandId)
                ->where('admission_id', $admission->id)
                ->where('direction', 'in')
                ->standing()
                ->exists();

            // Only when nothing else backs the entry: another device's row for
            // the same admission keeps the person inside, and telling the
            // devices to forget the entry would let them admit a second time.
            if (! $remains) {
                $entry = new EntranceDeltaEntry([
                    'event_id' => $admission->event_id,
                    'admission_id' => $admission->id,
                    'kind' => EntranceDeltaEntry::KIND_CHECK_IN_CANCELLED,
                ]);
                $entry->forceFill(['brand_id' => $brandId])->save();
            }

            $this->announce(new AdmissionCheckInCancelled(
                checkInId: $checkIn->id,
                admissionId: $admission->id,
                registrationId: $admission->registration_id,
                eventId: $admission->event_id,
                brandId: $brandId,
                deviceId: $device->id,
                operatorUserId: $item['operator_user_id'] ?? null,
                remainsCheckedIn: $remains,
                scannedAt: $checkIn->scanned_at->toIso8601String(),
                cancelledAt: $now->toIso8601String(),
            ));

            return $this->answer($cancelId, null);
        });
    }

    private function refusal(EntranceDevice $device, ?CheckIn $checkIn, CarbonInterface $requestedAt): ?CancelRefusalReason
    {
        return match (true) {
            $checkIn === null => CancelRefusalReason::NotFound,
            $checkIn->device_id !== $device->id => CancelRefusalReason::OtherDevice,
            $checkIn->result !== CheckInResult::Accepted || $checkIn->direction !== 'in' => CancelRefusalReason::NotAccepted,
            $checkIn->isCancelled() => CancelRefusalReason::AlreadyCancelled,
            $requestedAt->getTimestamp() - $checkIn->scanned_at->getTimestamp() > self::WINDOW_SECONDS => CancelRefusalReason::TooLate,
            default => null,
        };
    }

    /**
     * @return array{client_cancel_id: string, result: 'cancelled'|'refused', reason: ?string}
     */
    private function answer(string $cancelId, ?CancelRefusalReason $reason): array
    {
        return [
            'client_cancel_id' => $cancelId,
            'result' => $reason === null ? 'cancelled' : 'refused',
            'reason' => $reason?->value,
        ];
    }
}
