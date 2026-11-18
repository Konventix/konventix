<?php

declare(strict_types=1);

namespace Konventix\Admission\Actions;

use BackedEnum;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Konventix\Admission\Actions\Concerns\ChecksConsoleBrand;
use Konventix\Admission\Enums\Permission;
use Konventix\Admission\Events\AdmissionActionRecorded;
use Konventix\Admission\Labels\BadgePolicy;
use Konventix\Admission\Models\EventSummary;
use Konventix\Admission\Models\LabelStation;
use Konventix\Admission\Support\LabelBatchTargets;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\AfterCommit;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;

/**
 * The label batch of the attendee list (#801): one `reprint` job per ticket at
 * a chosen label station of the event, in the list's order, so the crew's
 * labels come out in the order the orga reads them. Every job goes through the
 * single reprint's own rules ({@see RequestLabelReprint}: same capability
 * `print-badge`, a station of the ticket's own event, valid tickets only), each
 * label is drawn from what that person chose to show, and the station's "print
 * on check-in" switch does not apply (a reprint is explicit, D-BDG-12). One
 * audit entry for the batch, with the count and the station, instead of one per
 * ticket. At most {@see LabelBatchTargets::LIMIT} per batch; open jobs expire
 * after 30 minutes, so the dialog tells the station must be online.
 *
 * `$onlyMissing` is the "missing labels" print: tickets with no label in the
 * ledger and none queued, whose rules give a label (D-BDG-32). Otherwise every
 * valid ticket of the list, the staff's own choice, audited when a rule says no
 * (D-BDG-26).
 */
final class RequestLabelBatch implements AuthorizesRows, AuthorizingAction
{
    use ChecksConsoleBrand;

    public static function capability(): BackedEnum
    {
        return Permission::PrintBadge;
    }

    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        return $this->mayActOnRows($actor, ...$arguments);
    }

    /**
     * @param  list<string>  $admissionIds  the list's ticket ids, in its order
     * @return array{count: int, limited: bool}
     *
     * @throws ValidationException
     */
    public function handle(EventSummary $event, LabelStation $station, array $admissionIds, bool $onlyMissing, string $requestedByUserId): array
    {
        $reprint = new RequestLabelReprint;
        $reprint->assertStationFits($event->brand_id, $event->event_id, $station);

        // A station that says it prints only A6 never fetches a label job.
        if ($station->prints !== null && ! in_array('label', $station->prints, true)) {
            throw ValidationException::withMessages([
                'stationId' => __('This station does not print labels.'),
            ]);
        }

        return DB::transaction(function () use ($event, $station, $admissionIds, $onlyMissing, $requestedByUserId, $reprint): array {
            // One more than the limit, to know whether the list was longer.
            $tickets = (new LabelBatchTargets)->select($event->brand_id, $event->event_id, $admissionIds, $onlyMissing, LabelBatchTargets::LIMIT + 1);
            $limited = $tickets->count() > LabelBatchTargets::LIMIT;
            $tickets = $tickets->take(LabelBatchTargets::LIMIT);

            if ($tickets->isEmpty()) {
                throw ValidationException::withMessages([
                    'scope' => __('There is no label to print for this list.'),
                ]);
            }

            $policy = app(BadgePolicy::class);
            $against = 0;

            // In the list's order: the station fetches by creation time, then id.
            foreach ($tickets as $admission) {
                $reprint->queue($admission, $station, $requestedByUserId);

                if (! $policy->labelFor($admission)) {
                    $against++;
                }
            }

            AfterCommit::dispatch(new AdmissionActionRecorded('admission.label-batch-requested', $event->event_id, $event->brand_id, [
                'count' => $tickets->count(),
                'station_id' => $station->id,
                'label' => $station->label,
                'only_missing' => $onlyMissing,
                'limited' => $limited,
                'against_rule' => $against,
            ]));

            return ['count' => $tickets->count(), 'limited' => $limited];
        });
    }
}
