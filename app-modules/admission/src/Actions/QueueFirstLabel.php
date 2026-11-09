<?php

declare(strict_types=1);

namespace Konventix\Admission\Actions;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Konventix\Admission\Enums\BadgeMedium;
use Konventix\Admission\Enums\BadgeRoute;
use Konventix\Admission\Enums\CheckpointKind;
use Konventix\Admission\Enums\LabelJobKind;
use Konventix\Admission\Enums\LabelJobStatus;
use Konventix\Admission\Labels\BadgePolicy;
use Konventix\Admission\Models\Admission;
use Konventix\Admission\Models\BadgeIssuance;
use Konventix\Admission\Models\CheckIn;
use Konventix\Admission\Models\Checkpoint;
use Konventix\Admission\Models\EntranceDevice;
use Konventix\Admission\Models\LabelJob;
use Konventix\Admission\Models\LabelStation;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\SystemOnly;

/**
 * A visitor's FIRST check-in at the event creates one label job (and, where the
 * rules give the A6 the entrance route, one A6 job; #759, D-BDG-15, D-BDG-28) (#655,
 * D-BDG-01), routed by D-BDG-13. The scanner's lane comes from the check-in's
 * device (a console check-in has none). In order:
 *
 * 1. The scanner has a lane with active stations: pick from them; if none is
 *    online, an online station for all lanes of the checkpoint; else hold at
 *    the lane's least busy printer. Never another lane's printer.
 * 2. Else the checkpoint's stations for all lanes.
 * 3. Else the checkpoint's lane stations (a console check-in, an unassigned
 *    scanner, a scanner on a lane without a printer).
 * 4. Else the event-wide stations (the checkpoint has none, or there is none).
 * 5. Else none: logged, and the console's reprint is the way to make one.
 *
 * A console check-in (the console checkpoint, no scanner) has no door, so it
 * does not follow 1-5: it takes the event-wide stations that print on check-in;
 * with none, any enabled active station of the event by the usual pick (a
 * door-bound printer is better than no label). A station with the switch off
 * is never chosen for it.
 *
 * A set is never failed over to the next one: an event-wide printer may stand
 * at the info point, and a label there is worse than an open job at the door.
 * Picking from a set: if every station in it has `print_on_check_in` off, the
 * result is no label (D-BDG-12, an explicit off decides); otherwise the least
 * busy online enabled station (jobs pending or fetched, ties to the oldest
 * enrolled); with none online, the least busy enabled one gets the job and
 * holds it until it returns.
 *
 * Re-entries create nothing: "first" is the standing `in` check-in with the
 * least `(scanned_at, id)` (decided under a lock on the admission row), and
 * the admission has no live `first` job yet (a printed badge hangs around the
 * neck). A cancelled check-in is none, and its pending job is expired by
 * `ExpireFirstLabelOnCheckInCancelled`, so the next check-in prints.
 */
final class QueueFirstLabel implements AuthorizesRows, AuthorizingAction
{
    use SystemOnly;

    public function handle(string $brandId, string $eventId, string $admissionId, ?string $checkpointId, string $checkInId, BadgeMedium $medium = BadgeMedium::Label): ?LabelJob
    {
        try {
            return DB::transaction(fn (): ?LabelJob => $this->queue($brandId, $eventId, $admissionId, $checkpointId, $checkInId, $medium));
        } catch (UniqueConstraintViolationException) {
            // The partial unique index on live `first` jobs caught a second
            // worker: the label is already queued.
            return null;
        }
    }

    private function queue(string $brandId, string $eventId, string $admissionId, ?string $checkpointId, string $checkInId, BadgeMedium $medium): ?LabelJob
    {
        // One admission at a time: two check-ins of it (two doors, two
        // workers) decide "first" one after the other, never both on a
        // snapshot that lacks the other.
        $admission = Admission::withoutBrandScope()
            ->where('brand_id', $brandId)
            ->whereKey($admissionId)
            ->lockForUpdate()
            ->first();

        if ($admission === null) {
            return null;
        }

        // The brand's, event's or ticket type's rule (#759, D-BDG-16): no
        // label for this ticket, no job; for the A6, only where the rule gives
        // the entrance route and a PDF is there, and the visitor has none yet
        // (a download counts, D-BDG-15). Unconfigured rules say yes for the
        // label (as before) and no for the A6.
        $policy = app(BadgePolicy::class);

        if ($medium === BadgeMedium::Label ? ! $policy->labelFor($admission) : ! $policy->a6Allows($admission, BadgeRoute::Entrance)) {
            return null;
        }

        if ($medium === BadgeMedium::A6 && BadgeIssuance::withoutBrandScope()
            ->where('brand_id', $brandId)
            ->where('admission_id', $admissionId)
            ->where('medium', BadgeMedium::A6->value)
            ->exists()) {
            return null;
        }

        $first = CheckIn::withoutBrandScope()
            ->where('brand_id', $brandId)
            ->where('admission_id', $admissionId)
            ->where('direction', 'in')
            ->standing()
            ->orderBy('scanned_at')
            ->orderBy('id')
            ->value('id');

        // "First" is the standing `in` check-in with the least
        // `(scanned_at, id)`; a cancelled check-in is none at all.
        if ($first !== $checkInId) {
            return null;
        }

        // A job that expired or failed never put a label on the visitor, so
        // it does not stop the next first check-in (after a cancel) from
        // printing; a pending, fetched or printed one does.
        $alreadyQueued = LabelJob::withoutBrandScope()
            ->where('brand_id', $brandId)
            ->where('admission_id', $admissionId)
            ->where('kind', LabelJobKind::First)
            ->where('medium', $medium->value)
            ->whereNotIn('status', [LabelJobStatus::Expired, LabelJobStatus::Failed])
            ->exists();

        if ($alreadyQueued) {
            return null;
        }

        $station = $this->stationFor($brandId, $eventId, $checkpointId, $this->laneOf($brandId, $checkInId), $medium);

        if ($station === null) {
            Log::info('No label station for the first check-in; no job queued.', [
                'medium' => $medium->value,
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
            'medium' => $medium,
            'status' => LabelJobStatus::Pending,
        ]);
        $job->forceFill(['brand_id' => $brandId])->save();

        return $job;
    }

    /**
     * The lane of the scanner that recorded the check-in; null for a console
     * check-in, an unassigned scanner, or a check-in that is gone.
     */
    private function laneOf(string $brandId, string $checkInId): ?string
    {
        $deviceId = CheckIn::withoutBrandScope()
            ->where('brand_id', $brandId)
            ->whereKey($checkInId)
            ->value('device_id');

        if (! is_string($deviceId)) {
            return null;
        }

        $laneId = EntranceDevice::withoutBrandScope()
            ->where('brand_id', $brandId)
            ->whereKey($deviceId)
            ->value('lane_id');

        return is_string($laneId) ? $laneId : null;
    }

    private function stationFor(string $brandId, string $eventId, ?string $checkpointId, ?string $laneId, BadgeMedium $medium): ?LabelStation
    {
        // Only stations whose client said it prints the medium: a station that
        // never said (clients up to 1.2.0) prints labels only (D-BDG-28).
        $active = fn (): Builder => LabelStation::withoutBrandScope()
            ->where('brand_id', $brandId)
            ->where('event_id', $eventId)
            ->where(fn ($prints) => $medium === BadgeMedium::Label
                ? $prints->whereNull('prints')->orWhereJsonContains('prints', 'label')
                : $prints->whereJsonContains('prints', 'a6'))
            ->whereNull('revoked_at')
            ->where(fn ($query) => $query->whereNull('expires_at')->orWhere('expires_at', '>', now()))
            ->orderBy('created_at')
            ->orderBy('id');
        $now = now();

        if ($checkpointId !== null && Checkpoint::withoutBrandScope()->whereKey($checkpointId)->value('kind') === CheckpointKind::Console) {
            $enabled = fn (Collection $set): Collection => $set->filter(fn (LabelStation $station): bool => $station->print_on_check_in);
            $wide = $enabled($active()->whereNull('checkpoint_id')->get());

            return $this->pick($wide->isNotEmpty() ? $wide : $enabled($active()->get()), $brandId, $now);
        }

        if ($checkpointId !== null) {
            if ($laneId !== null) {
                $lane = $active()->where('checkpoint_id', $checkpointId)->where('lane_id', $laneId)->get();

                if ($lane->isNotEmpty()) {
                    $enabled = $lane->filter(fn (LabelStation $station): bool => $station->print_on_check_in);

                    if ($enabled->isEmpty()) {
                        return null;
                    }

                    $busy = $this->openJobs($brandId, $enabled);

                    return $this->leastBusy($enabled->filter(fn (LabelStation $station): bool => $station->isOnlineAt($now)), $busy)
                        ?? $this->onlineAmong($active()->where('checkpoint_id', $checkpointId)->whereNull('lane_id')->get(), $brandId, $now)
                        ?? $this->leastBusy($enabled, $busy);
                }
            }

            $wide = $active()->where('checkpoint_id', $checkpointId)->whereNull('lane_id')->get();

            if ($wide->isNotEmpty()) {
                return $this->pick($wide, $brandId, $now);
            }

            $lanes = $active()->where('checkpoint_id', $checkpointId)->whereNotNull('lane_id')->get();

            if ($lanes->isNotEmpty()) {
                return $this->pick($lanes, $brandId, $now);
            }
        }

        return $this->pick($active()->whereNull('checkpoint_id')->get(), $brandId, $now);
    }

    /**
     * @param  Collection<int, LabelStation>  $set
     */
    private function pick(Collection $set, string $brandId, CarbonInterface $now): ?LabelStation
    {
        $enabled = $set->filter(fn (LabelStation $station): bool => $station->print_on_check_in);

        if ($enabled->isEmpty()) {
            return null;
        }

        $busy = $this->openJobs($brandId, $enabled);

        return $this->leastBusy($enabled->filter(fn (LabelStation $station): bool => $station->isOnlineAt($now)), $busy)
            ?? $this->leastBusy($enabled, $busy);
    }

    /**
     * The least busy online, enabled station of a set; no hold.
     *
     * @param  Collection<int, LabelStation>  $set
     */
    private function onlineAmong(Collection $set, string $brandId, CarbonInterface $now): ?LabelStation
    {
        $enabled = $set->filter(fn (LabelStation $station): bool => $station->print_on_check_in && $station->isOnlineAt($now));

        return $this->leastBusy($enabled, $this->openJobs($brandId, $enabled));
    }

    /**
     * @param  Collection<int, LabelStation>  $stations
     * @param  array<string, int>  $busy
     */
    private function leastBusy(Collection $stations, array $busy): ?LabelStation
    {
        // The input is ordered oldest enrolled first and `sortBy` is stable,
        // so a tie goes to the oldest.
        return $stations->sortBy(fn (LabelStation $station): int => $busy[$station->id] ?? 0)->first();
    }

    /**
     * Jobs waiting at or being fetched by each station.
     *
     * @param  Collection<int, LabelStation>  $stations
     * @return array<string, int>
     */
    private function openJobs(string $brandId, Collection $stations): array
    {
        $counts = LabelJob::withoutBrandScope()
            ->where('brand_id', $brandId)
            ->whereIn('label_station_id', $stations->pluck('id')->all())
            ->whereIn('status', [LabelJobStatus::Pending, LabelJobStatus::Fetched])
            ->selectRaw('label_station_id, count(*) as n')
            ->groupBy('label_station_id')
            ->pluck('n', 'label_station_id');

        $busy = [];

        foreach ($counts as $stationId => $count) {
            $busy[(string) $stationId] = (int) $count;
        }

        return $busy;
    }
}
