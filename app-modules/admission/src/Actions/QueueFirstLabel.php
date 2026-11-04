<?php

declare(strict_types=1);

namespace Konventix\Admission\Actions;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Konventix\Admission\Enums\LabelJobKind;
use Konventix\Admission\Enums\LabelJobStatus;
use Konventix\Admission\Models\CheckIn;
use Konventix\Admission\Models\LabelJob;
use Konventix\Admission\Models\LabelStation;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\SystemOnly;

/**
 * A visitor's FIRST check-in at the event creates one label job (#655,
 * D-BDG-01). Routed to
 *
 * 1. an active station of the check-in's checkpoint,
 * 2. else an active event-wide station,
 * 3. else to none: logged, and the console's reprint is the way to make one.
 *
 * With several matches the oldest enrolled wins. Re-entries create nothing:
 * the admission has an earlier standing `in` check-in, or already a `first`
 * job (a printed badge hangs around the neck; an expired one is a reprint).
 */
final class QueueFirstLabel implements AuthorizesRows, AuthorizingAction
{
    use SystemOnly;

    public function handle(string $brandId, string $eventId, string $admissionId, ?string $checkpointId, string $checkInId): ?LabelJob
    {
        return DB::transaction(function () use ($brandId, $eventId, $admissionId, $checkpointId, $checkInId): ?LabelJob {
            $earlier = CheckIn::withoutBrandScope()
                ->where('brand_id', $brandId)
                ->where('admission_id', $admissionId)
                ->where('direction', 'in')
                ->standing()
                ->where('id', '!=', $checkInId)
                ->exists();

            $alreadyQueued = LabelJob::withoutBrandScope()
                ->where('brand_id', $brandId)
                ->where('admission_id', $admissionId)
                ->where('kind', LabelJobKind::First)
                ->exists();

            if ($earlier || $alreadyQueued) {
                return null;
            }

            $station = $this->stationFor($brandId, $eventId, $checkpointId);

            if ($station === null) {
                Log::info('No label station for the first check-in; no label queued.', [
                    'admission_id' => $admissionId,
                    'event_id' => $eventId,
                    'checkpoint_id' => $checkpointId,
                ]);

                return null;
            }

            $job = new LabelJob([
                'label_station_id' => $station->id,
                'event_id' => $eventId,
                'admission_id' => $admissionId,
                'kind' => LabelJobKind::First,
                'status' => LabelJobStatus::Pending,
            ]);
            $job->forceFill(['brand_id' => $brandId])->save();

            return $job;
        });
    }

    private function stationFor(string $brandId, string $eventId, ?string $checkpointId): ?LabelStation
    {
        $active = LabelStation::withoutBrandScope()
            ->where('brand_id', $brandId)
            ->where('event_id', $eventId)
            ->whereNull('revoked_at')
            ->where(fn ($query) => $query->whereNull('expires_at')->orWhere('expires_at', '>', now()))
            ->orderBy('created_at')
            ->orderBy('id');

        if ($checkpointId !== null) {
            $own = (clone $active)->where('checkpoint_id', $checkpointId)->get();

            // A door with a station of its own decides for itself (D-BDG-12):
            // switched off there means no label, not one from the event-wide
            // station at another door.
            if ($own->isNotEmpty()) {
                return $own->first(fn (LabelStation $station): bool => $station->print_on_check_in);
            }
        }

        return $active->whereNull('checkpoint_id')->where('print_on_check_in', true)->first();
    }
}
