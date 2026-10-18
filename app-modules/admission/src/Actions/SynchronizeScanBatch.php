<?php

declare(strict_types=1);

namespace Konventix\Admission\Actions;

use Illuminate\Support\Facades\Date;
use Konventix\Admission\Enums\CheckInResult;
use Konventix\Admission\Events\CheckInBatchSynchronized;
use Konventix\Admission\Models\CheckIn;
use Konventix\Admission\Models\Checkpoint;
use Konventix\Admission\Models\EntranceDevice;
use Konventix\Admission\Support\OperatorAttribution;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\SystemOnly;

/**
 * Takes the buffer a device delivers when its uplink returns (ADR-0033) and
 * records each scan, reporting per-scan outcomes so the device can reconcile
 * what it provisionally admitted against what the server decided.
 *
 * Scans are processed one at a time rather than in one transaction: a batch
 * is a set of independent decisions, and one malformed token must not roll
 * back the fifty good scans delivered with it.
 *
 * Duplicates are counted, not rejected. A device that reconnects mid-upload
 * and resends is behaving correctly, and `RecordScan` is idempotent per
 * `client_scan_id`, so the honest report is "I already had these".
 */
final class SynchronizeScanBatch implements AuthorizesRows, AuthorizingAction
{
    /** R7 + R6: dispatched only by the entrance API, as `admission:entrance-device`. */
    use SystemOnly;

    public function __construct(
        private readonly RecordScan $recordScan,
    ) {}

    /**
     * `conditions_checked` rides with the scan that produced it (ADR-0066
     * §6.4): the door shows the check under an accepted scan, staff answer
     * it, and the buffered row is uploaded with the answer attached. A
     * replay is a no-op for the same reason every other replay is —
     * `RecordScan` is idempotent per `client_scan_id` and returns the
     * check-in it already wrote, so no second `AdmissionCheckedIn` goes out
     * and no assertion is stamped twice.
     *
     * The operator (D-ENT-02) is resolved once per scan by
     * `OperatorAttribution`; a replay is a no-op because `RecordScan` returns
     * the existing row before anything is written, so a later claim never
     * overwrites the first.
     *
     * @param  list<array{token: string, client_scan_id: string, scanned_at?: string|null, direction?: string|null, operator_user_id?: string|null, operator_label?: string|null, conditions_checked?: list<array{key: string, outcome: string, source?: 'type'|'event'}>|null}>  $scans
     * @return array{results: list<array{client_scan_id: string, result: string, reason_code: string|null, duplicate: bool}>, accepted: int, rejected: int, duplicates: int}
     */
    public function handle(EntranceDevice $device, Checkpoint $checkpoint, array $scans): array
    {
        $results = [];
        $accepted = 0;
        $rejected = 0;
        $duplicates = 0;
        $attribution = new OperatorAttribution;

        foreach ($scans as $scan) {
            $alreadyRecorded = CheckIn::withoutBrandScope()
                ->where('brand_id', $device->brand_id)
                ->where('client_scan_id', $scan['client_scan_id'])
                ->exists();

            $operator = $attribution->resolve(
                $device->brand_id,
                $checkpoint->event_id,
                $scan['operator_user_id'] ?? null,
                $scan['operator_label'] ?? null,
            );

            $checkIn = $this->recordScan->handle(
                token: $scan['token'],
                brandId: $device->brand_id,
                eventId: $checkpoint->event_id,
                clientScanId: $scan['client_scan_id'],
                // Date facade, not Carbon::parse: the app runs on
                // CarbonImmutable and the facade honours that binding.
                scannedAt: isset($scan['scanned_at'])
                    ? Date::parse($scan['scanned_at'])
                    : null,
                checkpoint: $checkpoint,
                device: $device,
                direction: $scan['direction'] ?? 'in',
                conditionsChecked: $scan['conditions_checked'] ?? [],
                operatorUserId: $operator['user_id'],
                operatorLabel: $operator['label'],
            );

            if ($alreadyRecorded) {
                $duplicates++;
            } elseif ($checkIn->result === CheckInResult::Accepted) {
                $accepted++;
            } else {
                $rejected++;
            }

            $results[] = [
                'client_scan_id' => $checkIn->client_scan_id,
                'result' => $checkIn->result->value,
                'reason_code' => $checkIn->reason_code,
                'duplicate' => $alreadyRecorded,
            ];
        }

        event(new CheckInBatchSynchronized(
            deviceId: $device->id,
            eventId: $checkpoint->event_id,
            brandId: $device->brand_id,
            accepted: $accepted,
            rejected: $rejected,
            duplicates: $duplicates,
            synchronizedAt: now()->toIso8601String(),
        ));

        return [
            'results' => $results,
            'accepted' => $accepted,
            'rejected' => $rejected,
            'duplicates' => $duplicates,
        ];
    }
}
